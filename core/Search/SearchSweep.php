<?php
declare(strict_types=1);

namespace Bfm\Core\Search;

use Bfm\Core\Error\Logger;
use PDO;

/**
 * Keeps each account's search list up to date (C7-BUILDPLAN.md section 5).
 * Three callers, one piece of work:
 *
 *   SearchJob (BFM Cron, every minute): runAccount() for every account:
 *     reads the activity log after search_state.last_log_id, a batch at a
 *     time, and refreshes what the entries name (SearchActions); then,
 *     while the account is being built, carries the build on within the
 *     same time budget (P-2 A).
 *   The search page (Part 3): catchUp() for the searcher's account, up to
 *     CATCH_UP entries, before it searches (Q12 A). It waits up to
 *     CATCH_UP_WAIT seconds for the account's lock; if the sweep has it,
 *     the page searches anyway. It never does project-wide work (Copy
 *     project, Complete, Reopen): it stops before such an entry and leaves
 *     it to the sweep, so a search is never held up by one.
 *   bin/search-reindex.php: startOver() and buildNow().
 *
 * A batch: its entries' Work lists are merged, so a thing named by many
 * entries is refreshed once; trees are walked down; then each kind is
 * refreshed in chunks of CHUNK, each chunk its own short transaction;
 * then the place in the log moves on. Refreshing is idempotent, so a crash
 * part-way re-reads that batch and does the same work again: nothing is
 * missed and nothing doubled. (The plan had one transaction per batch; a
 * batch of 500 entries can name thousands of things, and holding the
 * words table that long gains nothing refresh() does not already give.)
 *
 * Building (a new account, or the word rules changed): every kind is
 * walked in id order, BUILD_STEP things at a time, and where it got to is
 * kept in search_state, so it stops anywhere and carries on. At the end,
 * rows made under older rules (or of kinds no longer registered) are
 * removed. The log sweep keeps running alongside.
 *
 * MARKED KINDS (M1 Part 10b step 20b). A module update that changes how a
 * module table is searched (its `shows`, `search` or `page`) marks that
 * kind with markKinds(): every account's build is set to start at it (or
 * left where it is when it has not reached it yet). Module kinds come after
 * core's, by name (SearchKinds' header), so only that kind and the module
 * kinds after it are read again, never core's. markKinds() runs on the
 * Modules page, outside any account's lock, so a build saves where it got
 * to only if nobody moved it meanwhile (saveBuild's condition); a build
 * that finds itself moved reads the state again and carries on from there.
 * forgetKinds() removes the rows of kinds no longer searched.
 *
 * An entry that cannot be read is logged and stepped over; a thing whose
 * reader fails is logged and left out (one bad thing never stops an
 * account); a database error stops the run and the next run tries again.
 *
 * Every write for an account happens under its lock (SearchIndexer::
 * withLock), so a sweep, a page and the tool never cross.
 *
 * NOT TENANT-SCOPED, as NotifyJob: every query names the account itself,
 * and nothing comes from a page. Machinery: never on Deps.
 */
final class SearchSweep
	{
	public const BATCH         = 500;
	public const CATCH_UP      = 300;
	public const CATCH_UP_WAIT = 2;
	public const BUILD_STEP    = 500;

	/** Things per refresh() call, and so per transaction. */
	private const CHUNK = 200;

	/**
	 * Things per refresh() call while building against a deadline (BFM
	 * Cron): the place is saved after each, and the deadline checked, so a
	 * run overruns its budget by at most one of these (Part 4: a whole step
	 * of 500 took ~40 s on L830, past a 10-second budget and past the 30
	 * seconds some hosts allow a request).
	 */
	private const BUILD_CHUNK = 50;

	/** Ids per IN list when walking down. */
	private const IN_MAX = 1000;

	public function __construct(
		private readonly PDO $pdo,
		private readonly SearchIndexer $indexer,
		private readonly SearchActions $actions,
		private readonly Logger $logger,
		private readonly int $batch = self::BATCH,
		private readonly int $buildStep = self::BUILD_STEP,
	)
		{
		if ($batch < 1 || $batch > 5000 || $buildStep < 1 || $buildStep > 5000)
			{
			throw new \InvalidArgumentException('SearchSweep: a batch and a build step are 1 to 5,000.');
			}
		}

	// =========================================================== the sweep

	/**
	 * The sweep's work for one account, until $deadline (a microtime; null:
	 * to the end), building at most $maxBuildSteps steps. Skipped when
	 * someone else holds the account's lock for $waitSeconds (the job waits
	 * 0: that account is left for next time).
	 *
	 * @return array{entries:int, refreshed:int, removed:int, built:int, more:bool, building:bool, locked:bool}
	 */
	public function runAccount(int $accountId, ?float $deadline = null, bool $build = true, int $waitSeconds = 0, int $maxBuildSteps = PHP_INT_MAX): array
		{
		$out = ['entries' => 0, 'refreshed' => 0, 'removed' => 0, 'built' => 0, 'more' => false, 'building' => false, 'locked' => false];
		$late = static fn (): bool => $deadline !== null && microtime(true) >= $deadline;

		$ran = $this->indexer->withLock($accountId, $waitSeconds, function () use ($accountId, $deadline, $build, $late, $maxBuildSteps, &$out): void
			{
			$this->ensureState($accountId);

			while (!$late())
				{
				$r = $this->sweepBatch($accountId, $this->batch, false);

				if ($r === null)
					{
					break;
					}

				$out['entries']   += $r['entries'];
				$out['refreshed'] += $r['refreshed'];
				$out['removed']   += $r['removed'];

				if ($r['entries'] < $this->batch)
					{
					break;
					}
				}

			$steps = 0;

			while ($build && $steps < $maxBuildSteps && !$late() && $this->isBuilding($accountId))
				{
				$n = $this->buildStep($accountId, $deadline);
				$steps++;

				if ($n === null)
					{
					break;
					}

				$out['built'] += $n;
				}

			$out['more']     = $this->hasNew($accountId);
			$out['building'] = $this->isBuilding($accountId);
			});

		if (!$ran)
			{
			$out['locked']   = true;
			$out['more']     = $this->hasNew($accountId);
			$out['building'] = $this->isBuilding($accountId);
			}

		return $out;
		}

	/**
	 * Before a search (Q12 A): reads up to $maxEntries of the account's new
	 * entries, waiting up to $waitSeconds for the lock. Never builds.
	 *
	 * ran: false when the lock could not be had (the sweep is on it; search
	 * anyway). behind: entries are still unread (more than $maxEntries, or
	 * a project-wide one left to the sweep). building: the list is still
	 * being prepared (the page's notice).
	 *
	 * @return array{ran:bool, entries:int, behind:bool, building:bool}
	 */
	public function catchUp(int $accountId, int $maxEntries = self::CATCH_UP, int $waitSeconds = self::CATCH_UP_WAIT): array
		{
		$out = ['ran' => false, 'entries' => 0, 'behind' => false, 'building' => false];

		$out['ran'] = $this->indexer->withLock($accountId, $waitSeconds, function () use ($accountId, $maxEntries, &$out): void
			{
			$this->ensureState($accountId);
			$left = max(0, $maxEntries);

			while ($left > 0)
				{
				$ask = min($left, $this->batch);
				$r   = $this->sweepBatch($accountId, $ask, true);

				if ($r === null)
					{
					break;
					}

				$out['entries'] += $r['entries'];
				$left           -= $r['entries'];

				if ($r['stopped'] || $r['entries'] < $ask)
					{
					break;
					}
				}
			});

		$out['behind']   = $this->hasNew($accountId);
		$out['building'] = $this->isBuilding($accountId);

		return $out;
		}

	/**
	 * One batch: up to $limit entries after the account's place. Null when
	 * there were none. With $stopAtWide, stops before the first entry that
	 * asks for project-wide work (stopped: true), leaving it unread.
	 *
	 * @return array{entries:int, refreshed:int, removed:int, stopped:bool}|null
	 */
	private function sweepBatch(int $accountId, int $limit, bool $stopAtWide): ?array
		{
		$from = $this->place($accountId);

		$read = $this->pdo->prepare(
			'SELECT id, action, target_type, target_id, project_id, details FROM activity_log
			  WHERE account_id = :a AND id > :from ORDER BY id LIMIT ' . max(1, $limit)
		);
		$read->execute(['a' => $accountId, 'from' => $from]);
		$rows = $read->fetchAll(PDO::FETCH_ASSOC);

		if ($rows === [])
			{
			return null;
			}

		$kinds   = $this->indexer->kinds();
		$work    = SearchActions::emptyWork();
		$last    = $from;
		$count   = 0;
		$stopped = false;

		foreach ($rows as $r)
			{
			$e = self::entryOf($r);

			try
				{
				$w = $this->actions->work($e, $kinds);
				}
			catch (\Throwable $bad)
				{
				$this->logger->logThrowable('error', $bad, 'Search sweep: log entry ' . $e['id'] . ' (' . $e['action'] . ') could not be read; search may miss that change.');
				$w = SearchActions::emptyWork();
				}

			if ($stopAtWide && $w['projects'] !== [])
				{
				$stopped = true;
				break;
				}

			$work = SearchActions::merge($work, $w);
			$last = $e['id'];
			$count++;
			}

		if ($count === 0)
			{
			return ['entries' => 0, 'refreshed' => 0, 'removed' => 0, 'stopped' => $stopped];
			}

		$done = $this->apply($accountId, $work);

		$this->pdo->prepare('UPDATE search_state SET last_log_id = :to, updated_at = NOW() WHERE account_id = :a AND last_log_id = :from')
			->execute(['to' => $last, 'a' => $accountId, 'from' => $from]);

		return ['entries' => $count, 'refreshed' => $done['refreshed'], 'removed' => $done['removed'], 'stopped' => $stopped];
		}

	/**
	 * Carries out a merged Work list.
	 *
	 * @param array{thing:array<string,list<int>>, named:array<string,list<int>>, tree:array<string,list<int>>, gone:list<int>, projects:list<int>} $work
	 * @return array{refreshed:int, removed:int}
	 */
	public function apply(int $accountId, array $work): array
		{
		$kinds = $this->indexer->kinds();

		/** @var array<string, array<int,int>> $set */
		$set = [];
		$add = static function (string $kind, array $ids) use (&$set): void
			{
			foreach ($ids as $id)
				{
				$set[$kind][$id] = $id;
				}
			};

		foreach ($work['thing'] as $kind => $ids)
			{
			$add($kind, $ids);
			}

		// named: the thing and the comments directly on it.
		foreach ($work['named'] as $kind => $ids)
			{
			$add($kind, $ids);

			foreach (array_chunk($ids, self::IN_MAX) as $chunk)
				{
				$add('comment', $kinds->under($kind, $this->pdo, $accountId, $chunk)['comment'] ?? []);
				}
			}

		// tree: everything under, all the way down, each thing once.
		$seen     = [];
		$frontier = $work['tree'];

		while ($frontier !== [])
			{
			$next = [];

			foreach ($frontier as $kind => $ids)
				{
				$new = [];

				foreach ($ids as $id)
					{
					if (!isset($seen[$kind][$id]))
						{
						$seen[$kind][$id] = true;
						$new[]            = $id;
						}
					}

				$add($kind, $new);

				foreach (array_chunk($new, self::IN_MAX) as $chunk)
					{
					foreach ($kinds->under($kind, $this->pdo, $accountId, $chunk) as $k => $list)
						{
						$next[$k] = array_merge($next[$k] ?? [], $list);
						}
					}
				}

			$frontier = $next;
			}

		foreach ($this->inProjects($accountId, $work['projects']) as $kind => $ids)
			{
			$add($kind, $ids);
			}

		$out = ['refreshed' => 0, 'removed' => 0];

		foreach ($set as $kind => $ids)
			{
			foreach (array_chunk(array_values($ids), self::CHUNK) as $chunk)
				{
				$r = $this->refreshSafe($accountId, $kind, $chunk);
				$out['refreshed'] += $r['written'];
				$out['removed']   += $r['removed'];
				}
			}

		if ($work['gone'] !== [])
			{
			$out['removed'] += $this->indexer->removeGone($accountId, $work['gone']);
			}

		return $out;
		}

	/**
	 * Every thing in these projects and the projects beneath them, by kind,
	 * for the kinds that name their table.
	 *
	 * @param list<int> $roots
	 * @return array<string, list<int>>
	 */
	private function inProjects(int $accountId, array $roots): array
		{
		if ($roots === [])
			{
			return [];
			}

		$all      = [];
		$frontier = array_values(array_unique(array_map('intval', $roots)));

		while ($frontier !== [])
			{
			$next = [];

			foreach ($frontier as $p)
				{
				$all[$p] = true;
				}

			foreach (array_chunk($frontier, self::IN_MAX) as $chunk)
				{
				$s = $this->pdo->prepare('SELECT id FROM projects WHERE account_id = ? AND parent_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
				$s->execute(array_merge([$accountId], $chunk));

				foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $id)
					{
					if (!isset($all[(int) $id]))
						{
						$next[] = (int) $id;
						}
					}
				}

			$frontier = array_values(array_unique($next));
			}

		$projects = array_keys($all);
		$kinds    = $this->indexer->kinds();
		$out      = [];

		foreach ($kinds->kinds() as $kind)
			{
			$table = $kinds->table($kind);

			if ($table === null)
				{
				continue;
				}

			$col = $kinds->projectColumn($kind);

			foreach (array_chunk($projects, self::IN_MAX) as $chunk)
				{
				$after = 0;

				while (true)
					{
					$s = $this->pdo->prepare(
						"SELECT id FROM `{$table}` WHERE account_id = ? AND `{$col}` IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')'
						. ' AND id > ? ORDER BY id LIMIT ' . self::IN_MAX
					);
					$s->execute(array_merge([$accountId], $chunk, [$after]));
					$ids = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));

					if ($ids === [])
						{
						break;
						}

					$out[$kind] = array_merge($out[$kind] ?? [], $ids);
					$after      = $ids[count($ids) - 1];

					if (count($ids) < self::IN_MAX)
						{
						break;
						}
					}
				}
			}

		return $out;
		}

	/**
	 * refresh(), with a reader's failure confined to the thing it failed on:
	 * a chunk that throws is tried one thing at a time, and a thing that
	 * still throws is logged and left out. A database error is not a bad
	 * thing: it goes up, and the run stops.
	 *
	 * @param list<int> $ids
	 * @return array{written:int, removed:int, words:int}
	 */
	private function refreshSafe(int $accountId, string $kind, array $ids): array
		{
		try
			{
			return $this->indexer->refresh($accountId, $kind, $ids);
			}
		catch (\PDOException $e)
			{
			throw $e;
			}
		catch (\Throwable $e)
			{
			if (count($ids) === 1)
				{
				$this->logger->logThrowable('error', $e, "Search: {$kind} {$ids[0]} could not be read; it is left out of search.");

				return ['written' => 0, 'removed' => 0, 'words' => 0];
				}

			$sum = ['written' => 0, 'removed' => 0, 'words' => 0];

			foreach ($ids as $id)
				{
				$r = $this->refreshSafe($accountId, $kind, [$id]);

				foreach ($sum as $k => $v)
					{
					$sum[$k] = $v + $r[$k];
					}
				}

			return $sum;
			}
		}

	// =========================================================== building

	/**
	 * Starts the account's build over from the first kind (the tool; a
	 * rules change does this by itself). Waits up to $waitSeconds for the
	 * lock; false when it could not be had.
	 */
	public function startOver(int $accountId, int $waitSeconds = 30): bool
		{
		return $this->indexer->withLock($accountId, $waitSeconds, function () use ($accountId): void
			{
			$this->ensureState($accountId);
			$this->pdo->prepare(
				"UPDATE search_state SET rules = :r, building = 'yes', build_kind = NULL, build_after_id = 0, updated_at = NOW() WHERE account_id = :a"
			)->execute(['r' => SearchWords::RULES, 'a' => $accountId]);
			});
		}

	/**
	 * Reads the log and finishes any build, now, to the end (the tool).
	 * $progress is told after each step: kind, things so far.
	 *
	 * @param ?callable(string,int):void $progress
	 * @return array{entries:int, built:int}|null null when the lock could not be had
	 */
	public function buildNow(int $accountId, ?callable $progress = null, int $waitSeconds = 30): ?array
		{
		$out = ['entries' => 0, 'built' => 0];

		$ran = $this->indexer->withLock($accountId, $waitSeconds, function () use ($accountId, $progress, &$out): void
			{
			$this->ensureState($accountId);

			while (($r = $this->sweepBatch($accountId, $this->batch, false)) !== null)
				{
				$out['entries'] += $r['entries'];

				if ($r['entries'] < $this->batch)
					{
					break;
					}
				}

			while ($this->isBuilding($accountId))
				{
				$n = $this->buildStep($accountId);

				if ($n === null)
					{
					break;
					}

				$out['built'] += $n;

				if ($progress !== null && $n > 0)
					{
					$progress((string) ($this->state($accountId)['build_kind'] ?? ''), $out['built']);
					}
				}
			});

		return $ran ? $out : null;
		}

	/**
	 * One step of the build: the next BUILD_STEP things of the current kind.
	 * Returns how many were refreshed (0 when it moved to the next kind), or
	 * null when it finished just now. With a deadline, the step goes
	 * BUILD_CHUNK things at a time, saving its place after each, and stops
	 * early once the deadline has passed (the next run carries on there).
	 */
	private function buildStep(int $accountId, ?float $deadline = null): ?int
		{
		$s     = $this->state($accountId) ?? throw new \LogicException('Search: building an account with no state row.');
		$kinds = $this->indexer->kinds();
		$all   = $kinds->kinds();
		$kind  = $s['build_kind'] === null ? $all[0] : (string) $s['build_kind'];
		$at    = array_search($kind, $all, true);
		$after = $s['build_after_id'] === null ? 0 : (int) $s['build_after_id'];

		if ($at === false)
			{
			// A kind no longer registered: start over from the first.
			$at    = 0;
			$kind  = $all[0];
			$after = 0;
			}

		$ids = $kinds->after($kind, $this->pdo, $accountId, $after, $this->buildStep);

		// Where the state says the build is, for saveBuild's condition.
		$was = [$s['build_kind'] === null ? null : (string) $s['build_kind'], $s['build_after_id'] === null ? 0 : (int) $s['build_after_id']];

		if ($ids === [])
			{
			if ($at + 1 >= count($all))
				{
				return $this->finishBuild($accountId, $was) ? null : 0;
				}

			$this->saveBuild($accountId, $all[$at + 1], 0, $was);

			return 0;
			}

		$n = 0;

		foreach (array_chunk($ids, $deadline === null ? self::CHUNK : self::BUILD_CHUNK) as $chunk)
			{
			$this->refreshSafe($accountId, $kind, $chunk);
			$n += count($chunk);

			// Ids come in order, so the chunk's last is how far the build got.
			// Moved meanwhile (a marked kind): the next step starts there.
			if (!$this->saveBuild($accountId, $kind, max($chunk), $was))
				{
				break;
				}

			$was = [$kind, max($chunk)];

			if ($deadline !== null && microtime(true) >= $deadline)
				{
				break;
				}
			}

		return $n;
		}

	/**
	 * Saves where the build got to, only if the state is still where this
	 * step read it ($was: kind or null, after id), so a mark made meanwhile
	 * (markKinds) is never written over. Whether it was saved.
	 *
	 * @param array{0:?string, 1:int} $was
	 */
	private function saveBuild(int $accountId, string $kind, int $afterId, array $was): bool
		{
		$s = $this->pdo->prepare(
			"UPDATE search_state SET build_kind = :k, build_after_id = :id, updated_at = NOW()
			  WHERE account_id = :a AND building = 'yes' AND BINARY COALESCE(build_kind, '') = BINARY :wk AND COALESCE(build_after_id, 0) = :wa"
		);
		$s->execute(['k' => $kind, 'id' => $afterId, 'a' => $accountId, 'wk' => $was[0] ?? '', 'wa' => $was[1]]);

		return $s->rowCount() > 0;
		}

	/**
	 * The end of a build: stale rows out, the account ready; unless a mark
	 * moved the build meanwhile (saveBuild's condition), when it goes on.
	 * Whether it finished.
	 *
	 * @param array{0:?string, 1:int} $was
	 */
	private function finishBuild(int $accountId, array $was): bool
		{
		$this->indexer->removeStale($accountId);

		$s = $this->pdo->prepare(
			"UPDATE search_state SET building = 'no', build_kind = NULL, build_after_id = NULL, updated_at = NOW()
			  WHERE account_id = :a AND building = 'yes' AND BINARY COALESCE(build_kind, '') = BINARY :wk AND COALESCE(build_after_id, 0) = :wa"
		);
		$s->execute(['a' => $accountId, 'wk' => $was[0] ?? '', 'wa' => $was[1]]);

		return $s->rowCount() > 0;
		}

	/**
	 * Marks module kinds to be read again for every account (see the
	 * header): an account not building builds from the first of them; one
	 * building at a module kind at or after it goes back to it; one that has
	 * not reached it yet (building from the start, or at a core kind or an
	 * earlier module kind) is left as it is. Only module kinds: a core kind
	 * is refused. How many accounts were moved. $accounts: only these (the
	 * self-test's own); null: every account.
	 *
	 * @param list<string>   $kinds
	 * @param list<int>|null $accounts
	 */
	public function markKinds(array $kinds, ?array $accounts = null): int
		{
		$kinds = array_values(array_unique(array_map('strval', $kinds)));

		if ($kinds === [])
			{
			return 0;
			}

		foreach ($kinds as $k)
			{
			if (in_array($k, CoreSearchKinds::KINDS, true) || preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $k) !== 1)
				{
				throw new \InvalidArgumentException("Search: \"{$k}\" is not a module kind to mark.");
				}
			}

		// The earliest in byte order: where every marked account starts.
		sort($kinds, SORT_STRING);
		$first = $kinds[0];
		$core  = implode(', ', array_fill(0, count(CoreSearchKinds::KINDS), '?'));

		$only = '';
		$args = [];

		if ($accounts !== null)
			{
			$args = array_values(array_unique(array_map('intval', $accounts)));

			if ($args === [])
				{
				return 0;
				}

			$only = ' AND account_id IN (' . implode(', ', array_fill(0, count($args), '?')) . ')';
			}

		$s = $this->pdo->prepare(
			"UPDATE search_state SET building = 'yes', build_kind = ?, build_after_id = 0, updated_at = NOW()
			  WHERE (building = 'no'
			     OR (build_kind IS NOT NULL AND build_kind NOT IN ({$core}) AND BINARY build_kind >= BINARY ?)){$only}"
		);
		$s->execute(array_merge([$first], CoreSearchKinds::KINDS, [$first], $args));

		return $s->rowCount();
		}

	/**
	 * Removes every account's rows of kinds no longer searched (a module
	 * update that took a table's `search` away). In slices. How many went.
	 *
	 * @param list<string> $kinds module kinds
	 */
	public function forgetKinds(array $kinds): int
		{
		$gone = 0;

		foreach (array_values(array_unique(array_map('strval', $kinds))) as $k)
			{
			if (in_array($k, CoreSearchKinds::KINDS, true))
				{
				throw new \InvalidArgumentException("Search: \"{$k}\" is one of core's kinds.");
				}

			$del = $this->pdo->prepare('DELETE FROM search_docs WHERE kind = ? LIMIT 2000');

			do
				{
				$del->execute([$k]);
				$gone += $del->rowCount();
				}
			while ($del->rowCount() > 0);
			}

		return $gone;
		}

	// =========================================================== state

	/**
	 * The account's row, made when missing: its place is the newest entry
	 * (the build covers everything before it) and it starts building. A row
	 * built under other word rules starts building again (Q13 A).
	 *
	 * @return array<string,mixed>
	 */
	private function ensureState(int $accountId): array
		{
		$s = $this->state($accountId);

		if ($s === null)
			{
			$this->pdo->prepare(
				"INSERT INTO search_state (account_id, last_log_id, rules, building, build_kind, build_after_id, updated_at)
				 SELECT :a, COALESCE((SELECT MAX(id) FROM activity_log WHERE account_id = :a2), 0), :r, 'yes', NULL, 0, NOW()
				 ON DUPLICATE KEY UPDATE account_id = account_id"
			)->execute(['a' => $accountId, 'a2' => $accountId, 'r' => SearchWords::RULES]);
			}
		elseif ((int) $s['rules'] !== SearchWords::RULES)
			{
			$this->pdo->prepare(
				"UPDATE search_state SET rules = :r, building = 'yes', build_kind = NULL, build_after_id = 0, updated_at = NOW() WHERE account_id = :a"
			)->execute(['r' => SearchWords::RULES, 'a' => $accountId]);
			}
		else
			{
			return $s;
			}

		return $this->state($accountId) ?? throw new \LogicException('Search: the state row could not be made.');
		}

	/**
	 * The Search tab (C8 Q21 A): how many log entries the sweep has not read
	 * yet, and how many pieces the list holds. Counts only.
	 *
	 * @return array{unread:int, docs:int}
	 */
	public function counts(int $accountId): array
		{
		$u = $this->pdo->prepare(
			'SELECT COUNT(*) FROM activity_log WHERE account_id = :a
			   AND id > COALESCE((SELECT last_log_id FROM search_state WHERE account_id = :a2), 0)'
		);
		$u->execute(['a' => $accountId, 'a2' => $accountId]);
		$d = $this->pdo->prepare('SELECT COUNT(*) FROM search_docs WHERE account_id = :a');
		$d->execute(['a' => $accountId]);

		return ['unread' => (int) $u->fetchColumn(), 'docs' => (int) $d->fetchColumn()];
		}

	/** @return array<string,mixed>|null */
	public function state(int $accountId): ?array
		{
		$s = $this->pdo->prepare('SELECT * FROM search_state WHERE account_id = :a');
		$s->execute(['a' => $accountId]);
		$r = $s->fetch(PDO::FETCH_ASSOC);

		return $r === false ? null : $r;
		}

	/**
	 * Whether the account's list is still being prepared: being built, or
	 * never built (no row yet), or built under other word rules.
	 */
	public function isBuilding(int $accountId): bool
		{
		$s = $this->state($accountId);

		return $s === null || $s['building'] === 'yes' || (int) $s['rules'] !== SearchWords::RULES;
		}

	/** Whether the account has log entries the sweep has not read. */
	public function hasNew(int $accountId): bool
		{
		$s = $this->pdo->prepare(
			'SELECT 1 FROM activity_log WHERE account_id = :a
			   AND id > COALESCE((SELECT last_log_id FROM search_state WHERE account_id = :a2), 0) LIMIT 1'
		);
		$s->execute(['a' => $accountId, 'a2' => $accountId]);

		return $s->fetchColumn() !== false;
		}

	private function place(int $accountId): int
		{
		return (int) ($this->state($accountId)['last_log_id'] ?? 0);
		}

	/**
	 * @param array<string,mixed> $r an activity_log row
	 * @return array{id:int, action:string, targetType:string, targetId:?int, projectId:?int, details:array<string,mixed>}
	 */
	public static function entryOf(array $r): array
		{
		$d = $r['details'] === null ? [] : json_decode((string) $r['details'], true);

		return [
			'id'         => (int) $r['id'],
			'action'     => (string) $r['action'],
			'targetType' => (string) $r['target_type'],
			'targetId'   => $r['target_id'] === null ? null : (int) $r['target_id'],
			'projectId'  => $r['project_id'] === null ? null : (int) $r['project_id'],
			'details'    => is_array($d) ? $d : [],
			];
		}
	}
