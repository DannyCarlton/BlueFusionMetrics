<?php
declare(strict_types=1);

namespace Bfm\Core\Log;

use Bfm\Core\Settings\Settings;
use PDO;

/**
 * Removing old log entries (C5 Q14 C, P-3 B; C5-BUILDPLAN.md section 10).
 * The only code that ever deletes an activity_log row: ActivityLog writes
 * and never changes one, and bin/c5-selftest.php fails on a DELETE, UPDATE
 * or TRUNCATE of that table anywhere else in core/ or bin/.
 *
 * "Keep the log for (days)" (setting log.keep_days): 0 keeps everything,
 * and is the default. Otherwise an entry older than that many days is
 * removed unless it is a security entry (Actions::isSecurity). What may go
 * is named one action at a time (Actions::removable()), so an action that
 * is not on the list (renamed since, or a module's that forgot to declare
 * it) is kept, never removed by mistake.
 *
 * When: the hourly cleanup (CleanupJob) calls runDue(), which prunes an
 * account at most once a day: when it has never been pruned, when the
 * last prune was made with another day count (the setting changed), when
 * the last prune stopped before the end, or when it was 23 hours ago or
 * more. bin/log-prune.php prunes now. Where the last prune got to is kept
 * in the account's settings row 'log.prune_state' (a value no page shows
 * or edits), so deciding costs one key lookup, not a search of the log.
 *
 * How: the account's entries older than the cut are read in pages of
 * BATCH through the index (account_id, created_at), which InnoDB extends
 * with id, keyset by (created_at, id); each page is deleted by entry
 * number in one statement. So a large first run never holds the table for
 * long, and a kept entry is stepped over once, not read again for every
 * page. A cleanup run removes at most RUN_BATCHES pages per account and
 * finishes next hour. One log.pruned entry records how many went, the
 * cut, and the day count; nothing is written when nothing went.
 *
 * The log sweeps come first (C7 P-6 A): an entry the search sweep or the
 * notify sweep has not read yet is never removed, whatever its age, so a
 * stalled BFM Cron cannot lose a change before search or notifications see
 * it (upTo()). The log then keeps more than the setting says until the
 * sweeps catch up.
 *
 * NOT TENANT-SCOPED, as CleanupJob: every query names the account itself,
 * nothing comes from a page, and it returns counts and dates only.
 * Machinery: pages never reach it. SettingsService asks it for preview()
 * only, after settings.manage is checked.
 *
 * C8 (P-1 A): forgetPerson() is the second change this class makes: Remove
 * personal details replaces the person's names and addresses written into
 * the log. Who did what stays, by number.
 *
 * M1 Part 17 step 27c (P17-Q1 A): forgetModuleRows() is the third and last:
 * "Delete its data" blanks the values a module's rows left in the log (the
 * row's name and every field value saved), keeping who, when, the action,
 * the kind of thing and the row's number. forgetModuleThings() (27c reading
 * 2, Danny 2026-11-10) is the same change reaching core's comment and file
 * lines about those rows: the row's name and the files' names. Nothing else
 * may change a log row.
 */
final class LogRetention
	{
	public const BATCH       = 5000;
	public const RUN_BATCHES = 20;
	public const EVERY_HOURS = 23;
	public const STATE_KEY   = 'log.prune_state';

	/** @var list<string> */
	private array $removable;

	public function __construct(
		private readonly PDO $pdo,
		Actions $actions,
		private readonly int $batch = self::BATCH,
	)
		{
		if ($batch < 1 || $batch > 50000)
			{
			throw new \InvalidArgumentException('LogRetention: a batch is 1 to 50,000 entries.');
			}

		$this->removable = $actions->removable();

		if ($this->removable === [])
			{
			throw new \LogicException('LogRetention: the action list names nothing that may be removed.');
			}
		}

	/**
	 * What keeping $days would remove now: how many entries, and the dates of
	 * the oldest and newest of them, for the settings page's confirmation
	 * (P-3 B) and --dry-run. Reads every entry older than the cut once
	 * (the index range, then each row's action): seconds on a log of
	 * millions, which is why only the settings page and the tool ask.
	 *
	 * @return array{count:int, oldest:?string, newest:?string, cut:?string}
	 */
	public function preview(int $accountId, int $days): array
		{
		if ($days <= 0)
			{
			return ['count' => 0, 'oldest' => null, 'newest' => null, 'cut' => null];
			}

		$cut      = $this->cut($days);
		[$in, $p] = $this->actionsIn();
		[$up, $u] = $this->guard($accountId);

		$s = $this->pdo->prepare(
			"SELECT COUNT(*), MIN(created_at), MAX(created_at) FROM activity_log
			 WHERE account_id = :aid AND created_at < :cut AND action IN ({$in}){$up}"
		);
		$s->execute(['aid' => $accountId, 'cut' => $cut] + $p + $u);
		$r = $s->fetch(PDO::FETCH_NUM);

		return [
			'count'  => (int) ($r[0] ?? 0),
			'oldest' => isset($r[1]) ? (string) $r[1] : null,
			'newest' => isset($r[2]) ? (string) $r[2] : null,
			'cut'    => $cut,
			];
		}

	/**
	 * Removes what keeping $days allows, now, up to $maxBatches pages.
	 * Writes one log.pruned entry (as $label) when anything went, and the
	 * account's prune state either way.
	 *
	 * @param ?callable(int):void $progress told the running total after each page
	 * @return array{removed:int, oldest:?string, newest:?string, cut:?string, more:bool}
	 */
	public function prune(int $accountId, int $days, string $label, int $maxBatches = PHP_INT_MAX, ?callable $progress = null): array
		{
		if ($days <= 0)
			{
			return ['removed' => 0, 'oldest' => null, 'newest' => null, 'cut' => null, 'more' => false];
			}

		$cut      = $this->cut($days);
		[$in, $p] = $this->actionsIn();
		[$up, $u] = $this->guard($accountId);
		$p       += $u;
		$limit    = $this->batch;

		$first = $this->pdo->prepare(
			"SELECT id, created_at FROM activity_log
			 WHERE account_id = :aid AND created_at < :cut AND action IN ({$in}){$up}
			 ORDER BY created_at, id LIMIT {$limit}"
		);
		$next = $this->pdo->prepare(
			"SELECT id, created_at FROM activity_log
			 WHERE account_id = :aid AND created_at < :cut
			   AND (created_at > :at OR (created_at = :at2 AND id > :id))
			   AND action IN ({$in}){$up}
			 ORDER BY created_at, id LIMIT {$limit}"
		);

		$removed = 0;
		$oldest  = null;
		$newest  = null;
		$at      = null;
		$lastId  = null;
		$pages   = 0;
		$more    = false;

		while (true)
			{
			$args = ['aid' => $accountId, 'cut' => $cut] + $p;
			$stmt = $at === null ? $first : $next;

			if ($at !== null)
				{
				$args += ['at' => $at, 'at2' => $at, 'id' => $lastId];
				}

			if ($pages >= $maxBatches)
				{
				// Stopped by the run's limit: is anything left?
				$stmt->execute($args);
				$more = $stmt->fetch(PDO::FETCH_NUM) !== false;
				$stmt->closeCursor();
				break;
				}

			$stmt->execute($args);
			$rows = $stmt->fetchAll(PDO::FETCH_NUM);

			if ($rows === [])
				{
				break;
				}

			$ids = array_map(static fn (array $r): int => (int) $r[0], $rows);
			$oldest ??= (string) $rows[0][1];
			$last     = $rows[count($rows) - 1];
			$at       = (string) $last[1];
			$lastId   = (int) $last[0];
			$newest   = $at;

			// Entry numbers from the query above, never from outside.
			$del = $this->pdo->prepare('DELETE FROM activity_log WHERE account_id = :aid AND id IN (' . implode(',', $ids) . ')');
			$del->execute(['aid' => $accountId]);
			$removed += $del->rowCount();
			$pages++;

			if ($progress !== null)
				{
				$progress($removed);
				}

			if (count($rows) < $limit)
				{
				break;
				}
			}

		if ($removed > 0)
			{
			$log = $this->pdo->prepare(
				"INSERT INTO activity_log (account_id, actor_label, action, target_type, target_id, project_id, details, created_at)
				 VALUES (:aid, :label, :act, 'log', NULL, NULL, :details, NOW())"
			);
			$log->execute([
				'aid'     => $accountId,
				'label'   => mb_substr($label, 0, 50, 'UTF-8'),
				'act'     => 'log.pruned',
				'details' => json_encode([
					'removed'    => $removed,
					'older_than' => $cut,
					'oldest'     => $oldest,
					'newest'     => $newest,
					'keep_days'  => $days,
					'more'       => $more,
					], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
				]);
			}

		$this->saveState($accountId, $days, $more);

		return ['removed' => $removed, 'oldest' => $oldest, 'newest' => $newest, 'cut' => $cut, 'more' => $more];
		}

	/**
	 * Names written next to people's numbers in work entries: action =>
	 * list of [names key, ids key], the two lists in the same order (C6
	 * added the ids beside C2's names).
	 */
	private const PAIRED_NAMES = [
		'item.created'  => [['assignees', 'assignee_ids']],
		'item.assigned' => [['added', 'added_ids'], ['removed', 'removed_ids']],
		'comment.added' => [['mentions', 'mention_ids']],
		];

	/**
	 * Remove personal details (C8 section 7, P-1 A): the person's written
	 * names and addresses leave the log; who did what stays, by number.
	 *
	 *   - Entries about the person (target 'user', their id): the name kept
	 *     with the entry becomes $replacement; in their details, every name
	 *     they have had (from $names and from these entries themselves) and
	 *     every value holding an "@" (login names, contact addresses, masked
	 *     addresses) becomes $replacement.
	 *   - Work entries that list people by name beside their numbers
	 *     (PAIRED_NAMES): their name, at their number's place only, so
	 *     someone else with the same name is untouched.
	 *
	 * Inside the caller's transaction (PeopleService). Text people wrote is
	 * not in the log and is not touched (section 7).
	 *
	 * @param list<string> $names display names the person has had
	 * @return int entries changed
	 */
	public function forgetPerson(int $accountId, int $userId, array $names, string $replacement): int
		{
		$replacement = mb_substr($replacement, 0, 250, 'UTF-8');
		$changed     = 0;
		$known       = [];

		foreach ($names as $n)
			{
			if ($n !== '')
				{
				$known[$n] = true;
				}
			}

		$about = $this->pdo->prepare(
			"SELECT id, action, target_name, details FROM activity_log
			 WHERE account_id = :aid AND target_type = 'user' AND target_id = :uid"
		);
		$about->execute(['aid' => $accountId, 'uid' => $userId]);
		$rows = $about->fetchAll(PDO::FETCH_ASSOC);

		// Names they have had, from the entries about them.
		foreach ($rows as $r)
			{
			if ($r['target_name'] !== null && $r['target_name'] !== '')
				{
				$known[(string) $r['target_name']] = true;
				}

			$d = $r['details'] === null ? null : json_decode((string) $r['details'], true);

			if ($r['action'] === 'user.changed' && is_array($d) && is_array($d['name'] ?? null))
				{
				foreach (['from', 'to'] as $k)
					{
					if (is_string($d['name'][$k] ?? null) && $d['name'][$k] !== '')
						{
						$known[$d['name'][$k]] = true;
						}
					}
				}
			}

		$update = $this->pdo->prepare('UPDATE activity_log SET target_name = :n, details = :d WHERE account_id = :aid AND id = :id');

		foreach ($rows as $r)
			{
			$d    = $r['details'] === null ? null : json_decode((string) $r['details'], true);
			$newD = is_array($d) ? self::scrub($d, $known, $replacement) : null;
			$newN = $r['target_name'] === null ? null : $replacement;
			$json = $newD === null ? $r['details'] : json_encode($newD, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

			if ($newN === $r['target_name'] && $json === $r['details'])
				{
				continue;
				}

			$update->execute(['n' => $newN, 'd' => $json, 'aid' => $accountId, 'id' => (int) $r['id']]);
			$changed += $update->rowCount();
			}

		// Work entries naming them beside their number.
		$uid   = (string) $userId;
		$paths = [];
		$p     = ['aid' => $accountId];
		$acts  = [];
		$n     = 0;

		foreach (self::PAIRED_NAMES as $action => $pairs)
			{
			$acts[]        = ':act' . $n;
			$p['act' . $n] = $action;
			$n++;

			foreach ($pairs as [, $idsKey])
				{
				$paths[$idsKey] = true;
				}
			}

		$or = [];
		$n  = 0;

		foreach (array_keys($paths) as $idsKey)
			{
			$or[]          = 'JSON_CONTAINS(details, :uid' . $n . ", '\$." . $idsKey . "')";
			$p['uid' . $n] = $uid;
			$n++;
			}

		$work = $this->pdo->prepare(
			'SELECT id, action, details FROM activity_log WHERE account_id = :aid AND action IN (' . implode(',', $acts) . ')'
			. ' AND details IS NOT NULL AND (' . implode(' OR ', $or) . ')'
		);
		$work->execute($p);

		$updateD = $this->pdo->prepare('UPDATE activity_log SET details = :d WHERE account_id = :aid AND id = :id');

		foreach ($work->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$d = json_decode((string) $r['details'], true);

			if (!is_array($d))
				{
				continue;
				}

			$was = $d;

			foreach (self::PAIRED_NAMES[$r['action']] ?? [] as [$namesKey, $idsKey])
				{
				if (!is_array($d[$namesKey] ?? null) || !is_array($d[$idsKey] ?? null))
					{
					continue;
					}

				foreach (array_values($d[$idsKey]) as $pos => $id)
					{
					if ((int) $id === $userId && array_key_exists($pos, $d[$namesKey]))
						{
						$d[$namesKey][$pos] = $replacement;
						}
					}
				}

			if ($d !== $was)
				{
				$updateD->execute([
					'd'   => json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
					'aid' => $accountId,
					'id'  => (int) $r['id'],
					]);
				$changed += $updateD->rowCount();
				}
			}

		// Entries about their comments that name them as the author (C3: an
		// edit or deletion by someone else writes 'author').
		$comments = $this->pdo->prepare(
			"SELECT l.id, l.details FROM activity_log l
			 JOIN comments c ON c.id = l.target_id AND c.account_id = l.account_id
			 WHERE l.account_id = :aid AND l.target_type = 'comment' AND c.author_id = :uid AND l.details IS NOT NULL"
		);
		$comments->execute(['aid' => $accountId, 'uid' => $userId]);

		foreach ($comments->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$d = json_decode((string) $r['details'], true);

			if (!is_array($d) || !is_string($d['author'] ?? null) || !isset($known[$d['author']]))
				{
				continue;
				}

			$d['author'] = $replacement;
			$updateD->execute([
				'd'   => json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
				'aid' => $accountId,
				'id'  => (int) $r['id'],
				]);
			$changed += $updateD->rowCount();
			}

		return $changed;
		}

	/** What forgetModuleRows() writes in place of a module row's name and values (P17-Q1 A). */
	public const MODULE_DATA_GONE = '(deleted with the module\'s data)';

	/**
	 * "Delete its data" (M1 Part 17 step 27c, P17-Q1 A): one page of the
	 * account's entries about rows of these module kinds (target_type
	 * `<id>_<table>`: the module's own lines, its reactions' and the bin's
	 * restore and purge lines), with numbers above $after and at most $upTo,
	 * oldest first. Each keeps who, when, the action, the kind of thing and
	 * the row's number; its recorded name becomes MODULE_DATA_GONE, and so does
	 * every value in its details except true/false, empty values and the
	 * site's own `self_reported` and `not_shown` marks. Keys stay, so the line
	 * still says which fields a change touched. A line already blank is
	 * written again unchanged and not counted.
	 *
	 * Lines about comments and files on those rows are core's (target comment
	 * or file) and are not changed here: their text is not in the log.
	 *
	 * Inside the caller's transaction, or none; each page is small (at most
	 * $limit rows), so a cut-off run loses at most one page's work.
	 *
	 * @param list<string> $kinds module kinds, each <id>_<table>
	 * @return array{changed:int, last:?int, read:int} entries changed, the last entry read (null: none), entries read
	 */
	public function forgetModuleRows(int $accountId, array $kinds, int $after, int $upTo, int $limit = 500): array
		{
		$kinds = array_values(array_unique($kinds));

		foreach ($kinds as $kind)
			{
			if (!is_string($kind) || strlen($kind) > 40 || preg_match('/\A[a-z][a-z0-9]{1,11}_[a-z][a-z0-9_]*\z/', $kind) !== 1)
				{
				throw new \InvalidArgumentException('LogRetention: "' . (string) $kind . '" is not a module kind.');
				}
			}

		if ($kinds === [] || $upTo <= $after)
			{
			return ['changed' => 0, 'last' => null, 'read' => 0];
			}

		$limit = max(1, min(5000, $limit));
		$in    = implode(',', array_fill(0, count($kinds), '?'));
		$read  = $this->pdo->prepare(
			'SELECT id, target_name, details FROM activity_log WHERE account_id = ? AND target_type IN (' . $in . ')'
			. ' AND id > ? AND id <= ? ORDER BY id LIMIT ' . $limit
		);
		$read->execute(array_merge([$accountId], $kinds, [$after, $upTo]));
		$rows = $read->fetchAll(PDO::FETCH_ASSOC);

		$update  = $this->pdo->prepare('UPDATE activity_log SET target_name = :n, details = :d WHERE account_id = :aid AND id = :id');
		$changed = 0;
		$last    = null;

		foreach ($rows as $r)
			{
			$last = (int) $r['id'];
			$d    = $r['details'] === null ? null : json_decode((string) $r['details'], true);
			$json = is_array($d)
				? json_encode(self::blankModuleValues($d, true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
				: ($r['details'] === null ? null : json_encode(['value' => self::MODULE_DATA_GONE], JSON_UNESCAPED_SLASHES));
			$name = $r['target_name'] === null ? null : self::MODULE_DATA_GONE;

			if ($name === $r['target_name'] && $json === $r['details'])
				{
				continue;
				}

			$update->execute(['n' => $name, 'd' => $json, 'aid' => $accountId, 'id' => $last]);
			$changed += $update->rowCount();
			}

		return ['changed' => $changed, 'last' => $last, 'read' => count($rows)];
		}

	/**
	 * The keys of core's comment and file lines that hold a module row's name
	 * or a file's name (forgetModuleThings). Everything else stays: people's
	 * names (author, mentions) are theirs, not the module's, and numbers,
	 * sizes and endings are no one's data.
	 */
	private const THING_NAME_KEYS = ['title', 'name', 'from', 'to', 'uploaded', 'files'];

	/**
	 * "Delete its data" and removal (M1 Part 17, 27c reading 2): one page of
	 * the account's core lines about comments and files ON rows of these
	 * module kinds: target comment or file whose details say `"on":"<kind>"`
	 * (comment.added, comment.changed, comment.deleted, comment.restored,
	 * comment.version_removed, files.added, file.added, file.version_added,
	 * file.moved, file.deleted, file.restored, file.purged, file.renamed).
	 * Numbers above $after and at most $upTo, oldest first. The recorded name
	 * (the row's title, or the file's name) becomes MODULE_DATA_GONE, and so do
	 * the THING_NAME_KEYS values in the details; a list (files.added's
	 * `files`) has each name blanked. A line already blank is not counted.
	 *
	 * Not reached: lines about a file on a COMMENT on such a row once the
	 * comment's own line is gone, since those say `"on":"comment"`; their
	 * names were first written in the files.added line, which is reached.
	 *
	 * @param list<string> $kinds module kinds, each <id>_<table>
	 * @return array{changed:int, last:?int, read:int} as forgetModuleRows
	 */
	public function forgetModuleThings(int $accountId, array $kinds, int $after, int $upTo, int $limit = 500): array
		{
		$kinds = self::moduleKinds($kinds);

		if ($kinds === [] || $upTo <= $after)
			{
			return ['changed' => 0, 'last' => null, 'read' => 0];
			}

		[$like, $args] = self::onKinds($kinds);
		$limit         = max(1, min(5000, $limit));
		$read          = $this->pdo->prepare(
			"SELECT id, target_name, details FROM activity_log WHERE account_id = ? AND target_type IN ('comment', 'file')"
			. ' AND id > ? AND id <= ? AND (' . $like . ') ORDER BY id LIMIT ' . $limit
		);
		$read->execute(array_merge([$accountId, $after, $upTo], $args));
		$rows = $read->fetchAll(PDO::FETCH_ASSOC);

		$update  = $this->pdo->prepare('UPDATE activity_log SET target_name = :n, details = :d WHERE account_id = :aid AND id = :id');
		$changed = 0;
		$last    = null;

		foreach ($rows as $r)
			{
			$last = (int) $r['id'];
			$d    = json_decode((string) $r['details'], true);

			// The LIKE only narrows; the decoded "on" decides.
			if (!is_array($d) || !in_array($d['on'] ?? null, $kinds, true))
				{
				continue;
				}

			foreach (self::THING_NAME_KEYS as $k)
				{
				if (is_array($d[$k] ?? null))
					{
					$d[$k] = array_map(static fn (mixed $v): mixed => is_string($v) && $v !== '' ? self::MODULE_DATA_GONE : $v, $d[$k]);
					}
				elseif (is_string($d[$k] ?? null) && $d[$k] !== '')
					{
					$d[$k] = self::MODULE_DATA_GONE;
					}
				}

			$json = json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
			$name = $r['target_name'] === null ? null : self::MODULE_DATA_GONE;

			if ($name === $r['target_name'] && $json === $r['details'])
				{
				continue;
				}

			$update->execute(['n' => $name, 'd' => $json, 'aid' => $accountId, 'id' => $last]);
			$changed += $update->rowCount();
			}

		return ['changed' => $changed, 'last' => $last, 'read' => count($rows)];
		}

	/**
	 * Every account holding core comment or file lines about rows of these
	 * kinds, with its newest such line: account => newest id (ModuleRemover's
	 * sweep, which works across accounts).
	 *
	 * @param list<string> $kinds
	 * @return array<int,int>
	 */
	public function accountsWithModuleThings(array $kinds): array
		{
		$kinds = self::moduleKinds($kinds);

		if ($kinds === [])
			{
			return [];
			}

		[$like, $args] = self::onKinds($kinds);
		$s             = $this->pdo->prepare(
			"SELECT account_id, MAX(id) FROM activity_log WHERE target_type IN ('comment', 'file') AND (" . $like . ')'
			. ' GROUP BY account_id ORDER BY account_id'
		);
		$s->execute($args);
		$out = [];

		foreach ($s->fetchAll(PDO::FETCH_NUM) as [$aid, $max])
			{
			$out[(int) $aid] = (int) $max;
			}

		return $out;
		}

	/**
	 * Checked module kinds, each once (forgetModuleRows, forgetModuleThings).
	 *
	 * @param array<mixed> $kinds
	 * @return list<string>
	 */
	private static function moduleKinds(array $kinds): array
		{
		$kinds = array_values(array_unique($kinds));

		foreach ($kinds as $kind)
			{
			if (!is_string($kind) || strlen($kind) > 40 || preg_match('/\A[a-z][a-z0-9]{1,11}_[a-z][a-z0-9_]*\z/', $kind) !== 1)
				{
				throw new \InvalidArgumentException('LogRetention: "' . (string) $kind . '" is not a module kind.');
				}
			}

		return $kinds;
		}

	/**
	 * One `details LIKE ?` per kind, matching ActivityLog's encoding of
	 * `"on":"<kind>"` (no spaces). `_` is LIKE's one-character wildcard and
	 * every kind holds one, so it is escaped; the kind pattern allows no other
	 * LIKE or JSON character.
	 *
	 * @param list<string> $kinds
	 * @return array{0:string, 1:list<string>}
	 */
	private static function onKinds(array $kinds): array
		{
		$sql  = [];
		$args = [];

		foreach ($kinds as $kind)
			{
			$sql[]  = 'details LIKE ?';
			$args[] = '%"on":"' . str_replace('_', '\\_', $kind) . '"%';
			}

		return [implode(' OR ', $sql), $args];
		}

	/**
	 * Every value in $d becomes MODULE_DATA_GONE but true/false and empty
	 * ones, and at the top level the site's own marks (forgetModuleRows).
	 *
	 * @param array<mixed> $d
	 * @return array<mixed>
	 */
	private static function blankModuleValues(array $d, bool $top): array
		{
		foreach ($d as $k => $v)
			{
			if ($top && in_array($k, ['self_reported', 'not_shown'], true))
				{
				continue;
				}

			if (is_array($v))
				{
				$d[$k] = self::blankModuleValues($v, false);
				}
			elseif ($v !== null && !is_bool($v) && $v !== '')
				{
				$d[$k] = self::MODULE_DATA_GONE;
				}
			}

		return $d;
		}

	/**
	 * Every string in $d that is one of $known, or holds an "@", becomes
	 * $replacement (forgetPerson: entries about the person only).
	 *
	 * @param array<mixed> $d
	 * @param array<string,true> $known
	 * @return array<mixed>
	 */
	private static function scrub(array $d, array $known, string $replacement): array
		{
		foreach ($d as $k => $v)
			{
			if (is_array($v))
				{
				$d[$k] = self::scrub($v, $known, $replacement);
				}
			elseif (is_string($v) && (isset($known[$v]) || str_contains($v, '@')))
				{
				$d[$k] = $replacement;
				}
			}

		return $d;
		}

	/** Whether the cleanup should prune this account now (see the class comment). */
	public function due(int $accountId, int $days): bool
		{
		if ($days <= 0)
			{
			return false;
			}

		$state = $this->state($accountId);

		return $state === null
			|| $state['days'] !== $days
			|| $state['more']
			|| time() - $state['at'] >= self::EVERY_HOURS * 3600;
		}

	/**
	 * The cleanup's step: every account whose setting keeps less than
	 * forever and is due, up to RUN_BATCHES pages each. Returns how many
	 * entries went in all.
	 *
	 * @param list<int>|null $only these accounts only (the self-test); null: all
	 */
	public function runDue(?array $only = null): int
		{
		$rows = $this->pdo->query("SELECT account_id, setting_value FROM settings WHERE setting_key = 'log.keep_days'")->fetchAll(PDO::FETCH_NUM);
		$keep = $only === null ? null : array_flip(array_map('intval', $only));
		$sum  = 0;

		foreach ($rows as [$aid, $raw])
			{
			$aid  = (int) $aid;
			// A stored value that breaks the rule counts as 0 (keep all), as
			// Settings reads it.
			$days = Settings::check('log.keep_days', (string) $raw) ?? 0;

			if (($keep !== null && !isset($keep[$aid])) || !$this->due($aid, $days))
				{
				continue;
				}

			$sum += $this->prune($aid, $days, 'cleanup job', self::RUN_BATCHES)['removed'];
			}

		return $sum;
		}

	/** @return array{at:int, days:int, more:bool}|null */
	private function state(int $accountId): ?array
		{
		$s = $this->pdo->prepare('SELECT setting_value FROM settings WHERE account_id = :aid AND setting_key = :k');
		$s->execute(['aid' => $accountId, 'k' => self::STATE_KEY]);
		$v = $s->fetchColumn();

		if (!is_string($v) || preg_match('/\A(\d{1,12})\|(\d{1,9})\|([01])\z/', $v, $m) !== 1)
			{
			return null;
			}

		return ['at' => (int) $m[1], 'days' => (int) $m[2], 'more' => $m[3] === '1'];
		}

	private function saveState(int $accountId, int $days, bool $more): void
		{
		$this->pdo->prepare(
			'INSERT INTO settings (account_id, setting_key, setting_value, updated_by_id, updated_at)
			 VALUES (:aid, :k, :v, NULL, NOW())
			 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at)'
		)->execute(['aid' => $accountId, 'k' => self::STATE_KEY, 'v' => time() . '|' . $days . '|' . ($more ? '1' : '0')]);
		}

	/**
	 * The newest entry that may be removed for this account: the lower of
	 * the search sweep's and the notify sweep's places (C7 P-6 A). Null when
	 * neither has a place yet: an account the search sweep has never seen
	 * is built from its tables, not its log, and one the notify sweep has
	 * never seen starts at its newest entry, so neither needs the past.
	 */
	public function upTo(int $accountId): ?int
		{
		$places = [];

		foreach (['search_state', 'notify_cursor'] as $table)
			{
			$s = $this->pdo->prepare("SELECT last_log_id FROM `{$table}` WHERE account_id = :aid");
			$s->execute(['aid' => $accountId]);
			$v = $s->fetchColumn();

			if ($v !== false && $v !== null)
				{
				$places[] = (int) $v;
				}
			}

		return $places === [] ? null : min($places);
		}

	/** @return array{0:string, 1:array<string,int>} the SQL to add and its value */
	private function guard(int $accountId): array
		{
		$upTo = $this->upTo($accountId);

		return $upTo === null ? ['', []] : [' AND id <= :upto', ['upto' => $upTo]];
		}

	/** The moment $days ago, by the database's clock (the one created_at is written by). */
	private function cut(int $days): string
		{
		$s = $this->pdo->prepare('SELECT NOW() - INTERVAL :d DAY');
		$s->execute(['d' => $days]);

		return (string) $s->fetchColumn();
		}

	/** @return array{0:string, 1:array<string,string>} placeholders and their values */
	private function actionsIn(): array
		{
		$names = [];
		$p     = [];

		foreach ($this->removable as $n => $action)
			{
			$names[]     = ':a' . $n;
			$p['a' . $n] = $action;
			}

		return [implode(',', $names), $p];
		}
	}
