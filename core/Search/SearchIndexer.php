<?php
declare(strict_types=1);

namespace Bfm\Core\Search;

use PDO;

/**
 * The only code that writes search_docs and search_words (C7-BUILDPLAN.md
 * section 4). The search sweep, the catch-up before a search and the
 * rebuild all call refresh(), so updating and rebuilding are the same code
 * (Q12 A).
 *
 * refresh(account, kind, ids) reads those things from their own tables
 * (SearchKinds) and makes their rows match: a thing that is gone, or that
 * its kind no longer offers, has its row (and with it its words) removed;
 * the rest are written. A row whose rules number, title and text are
 * unchanged keeps its words (words_hash), so a move or a bin mark costs
 * one row, not hundreds. Doing it twice gives the same rows.
 *
 * Runs inside the caller's transaction when there is one (the sweep moves
 * its place in the log in the same transaction), else in its own.
 *
 * Two writers for one account must not cross (an older read written after
 * a newer one): callers hold the account's lock (withLock) around a run.
 * MySQL's named locks are server-wide, so the name carries a hash of the
 * database name: installtest and the dev site share a server.
 *
 * NOT TENANT-SCOPED, as NotifyJob: every query names the account itself,
 * and nothing comes from a page.
 */
final class SearchIndexer
	{
	/** Rows per INSERT of words. */
	private const WORDS_PER_INSERT = 400;

	public function __construct(
		private readonly PDO $pdo,
		private readonly SearchKinds $kinds,
	)
		{
		}

	public function kinds(): SearchKinds
		{
		return $this->kinds;
		}

	/**
	 * Makes the rows of these things match their own tables.
	 *
	 * @param list<int> $ids
	 * @return array{written:int, removed:int, words:int} rows written (new
	 *         or changed), rows removed, pieces whose words were rewritten
	 */
	public function refresh(int $accountId, string $kind, array $ids): array
		{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
		$out = ['written' => 0, 'removed' => 0, 'words' => 0];

		if ($ids === [])
			{
			return $out;
			}

		$docs = $this->kinds->has($kind) ? $this->kinds->read($kind, $this->pdo, $accountId, $ids) : [];
		$own  = !$this->pdo->inTransaction();

		if ($own)
			{
			$this->pdo->beginTransaction();
			}

		try
			{
			$current = $this->current($accountId, $kind, $ids);

			foreach ($ids as $id)
				{
				if (!isset($docs[$id]))
					{
					if (isset($current[$id]))
						{
						$this->pdo->prepare('DELETE FROM search_docs WHERE id = ?')->execute([$current[$id]['id']]);
						$out['removed']++;
						}

					continue;
					}

				$r = $this->write($accountId, $kind, $id, self::checked($kind, $id, $docs[$id]), $current[$id] ?? null);
				$out['written'] += $r['written'];
				$out['words']   += $r['words'];
				}

			if ($own)
				{
				$this->pdo->commit();
				}
			}
		catch (\Throwable $e)
			{
			if ($own && $this->pdo->inTransaction())
				{
				$this->pdo->rollBack();
				}

			throw $e;
			}

		return $out;
		}

	/**
	 * After something is removed for good (Part 2): removes every row in
	 * these projects whose thing is no longer in its kind's table. What sat
	 * under a purged item (its comments, attached files and the files on
	 * those comments) can no longer be found through the item, but each row
	 * still names its own thing. One statement per kind with a table, on
	 * the (account, project, kind) index; words go with their rows
	 * (CASCADE). Returns how many rows went.
	 *
	 * @param list<int> $projectIds
	 */
	public function removeGone(int $accountId, array $projectIds): int
		{
		$projectIds = array_values(array_unique(array_filter(array_map('intval', $projectIds), static fn (int $i): bool => $i > 0)));

		if ($projectIds === [])
			{
			return 0;
			}

		$removed = 0;

		foreach ($this->kinds->kinds() as $kind)
			{
			$table = $this->kinds->table($kind);

			if ($table === null)
				{
				continue;
				}

			foreach (array_chunk($projectIds, 500) as $chunk)
				{
				$del = $this->pdo->prepare(
					"DELETE d FROM search_docs d
					   LEFT JOIN `{$table}` t ON t.id = d.thing_id AND t.account_id = d.account_id
					  WHERE d.account_id = ? AND d.kind = ? AND d.project_id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')
					    AND t.id IS NULL'
				);
				$del->execute(array_merge([$accountId, $kind], $chunk));
				$removed += $del->rowCount();
				}
			}

		return $removed;
		}

	/**
	 * The end of a build (Part 2): every existing thing has just been
	 * refreshed under the current rules, so a row made under older rules,
	 * or of a kind no longer registered, is of a thing that is gone.
	 * Removed in slices. Returns how many rows went.
	 */
	public function removeStale(int $accountId): int
		{
		$known   = $this->kinds->kinds();
		$in      = implode(',', array_fill(0, count($known), '?'));
		$removed = 0;

		do
			{
			$del = $this->pdo->prepare("DELETE FROM search_docs WHERE account_id = ? AND (rules <> ? OR kind NOT IN ({$in})) LIMIT 2000");
			$del->execute(array_merge([$accountId, SearchWords::RULES], $known));
			$removed += $del->rowCount();
			}
		while ($del->rowCount() > 0);

		return $removed;
		}

	/**
	 * Runs $fn holding the account's lock, waiting up to $waitSeconds for
	 * it (0: don't wait). Returns false, without running $fn, when the lock
	 * could not be had; otherwise true.
	 */
	public function withLock(int $accountId, int $waitSeconds, callable $fn): bool
		{
		$name = $this->lockName($accountId);
		$got  = $this->pdo->prepare('SELECT GET_LOCK(?, ?)');
		$got->execute([$name, max(0, $waitSeconds)]);

		if ((int) $got->fetchColumn() !== 1)
			{
			return false;
			}

		try
			{
			$fn();
			}
		finally
			{
			$this->pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
			}

		return true;
		}

	public function lockName(int $accountId): string
		{
		$db = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();

		return 'bfm_search_' . substr(hash('sha256', $db), 0, 16) . '_' . $accountId;
		}

	// ------------------------------------------------------------ writing

	/**
	 * @param list<int> $ids
	 * @return array<int, array{id:int, hash:string}>
	 */
	private function current(int $accountId, string $kind, array $ids): array
		{
		$s = $this->pdo->prepare(
			'SELECT id, thing_id, words_hash FROM search_docs WHERE account_id = ? AND kind = ? AND thing_id IN ('
			. implode(',', array_fill(0, count($ids), '?')) . ') FOR UPDATE'
		);
		$s->execute(array_merge([$accountId, $kind], $ids));

		$out = [];

		foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$out[(int) $r['thing_id']] = ['id' => (int) $r['id'], 'hash' => (string) $r['words_hash']];
			}

		return $out;
		}

	/**
	 * @param array<string,mixed> $d a checked doc
	 * @param array{id:int, hash:string}|null $was
	 * @return array{written:int, words:int}
	 */
	private function write(int $accountId, string $kind, int $id, array $d, ?array $was): array
		{
		$text  = SearchWords::cap($d['text']);
		$title = mb_substr($d['title'], 0, 250, 'UTF-8');
		$hash  = hash('sha256', SearchWords::RULES . "\0" . ($d['titleWords'] ? '1' : '0') . "\0" . $title . "\0" . $text, true);

		$cols = [
			'group_kind' => $d['groupKind'],
			'group_id'   => $d['groupId'],
			'project_id' => $d['projectId'],
			'needs'      => $d['needs'],
			'author_id'  => $d['authorId'],
			'title'      => $title,
			'body'       => $text,
			'done'       => $d['done'] ? 1 : 0,
			'in_bin'     => $d['inBin'] ? 1 : 0,
			'changed_at' => $d['changedAt'],
			'rules'      => SearchWords::RULES,
			'words_hash' => $hash,
			];

		if ($was === null)
			{
			$this->pdo->prepare(
				'INSERT INTO search_docs (account_id, kind, thing_id, ' . implode(', ', array_keys($cols)) . ')
				 VALUES (?, ?, ?, ' . implode(', ', array_fill(0, count($cols), '?')) . ')'
			)->execute(array_merge([$accountId, $kind, $id], array_values($cols)));

			$docId = (int) $this->pdo->lastInsertId();
			}
		else
			{
			$docId = $was['id'];

			$this->pdo->prepare(
				'UPDATE search_docs SET ' . implode(', ', array_map(static fn (string $c): string => "{$c} = ?", array_keys($cols))) . ' WHERE id = ?'
			)->execute(array_merge(array_values($cols), [$docId]));

			if (hash_equals($was['hash'], $hash))
				{
				return ['written' => 1, 'words' => 0];
				}

			$this->pdo->prepare('DELETE FROM search_words WHERE doc_id = ?')->execute([$docId]);
			}

		$this->writeWords($accountId, $docId, $d['titleWords'] ? $title : '', $text);

		return ['written' => 1, 'words' => 1];
		}

	private function writeWords(int $accountId, int $docId, string $title, string $text): void
		{
		$rows = [];

		foreach ([1 => $title, 0 => $text] as $inTitle => $field)
			{
			foreach (SearchWords::counts($field) as $word => $uses)
				{
				$rows[] = [$accountId, (string) $word, $docId, $inTitle, $uses];
				}
			}

		foreach (array_chunk($rows, self::WORDS_PER_INSERT) as $chunk)
			{
			$this->pdo->prepare(
				'INSERT INTO search_words (account_id, word, doc_id, in_title, uses) VALUES '
				. implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?)'))
			)->execute(array_merge(...$chunk));
			}
		}

	/**
	 * A reader's doc, checked and normalised. A bad doc is a coding error
	 * in the reader, never data: it throws.
	 *
	 * @param mixed $d
	 * @return array{groupKind:string, groupId:int, projectId:int, needs:string, authorId:?int, title:string, titleWords:bool, text:string, done:bool, inBin:bool, changedAt:string}
	 */
	public static function checked(string $kind, int $id, mixed $d): array
		{
		$bad = static fn (string $what): \LogicException => new \LogicException("Search kind \"{$kind}\", thing {$id}: {$what}.");

		if (!is_array($d))
			{
			throw $bad('the doc is not an array');
			}

		foreach (['groupKind' => 'is_string', 'groupId' => 'is_int', 'projectId' => 'is_int', 'needs' => 'is_array', 'title' => 'is_string',
			'titleWords' => 'is_bool', 'text' => 'is_string', 'done' => 'is_bool', 'inBin' => 'is_bool', 'changedAt' => 'is_string'] as $key => $test)
			{
			if (!array_key_exists($key, $d) || !$test($d[$key]))
				{
				throw $bad("\"{$key}\" is missing or of the wrong type");
				}
			}

		if (!array_key_exists('authorId', $d) || ($d['authorId'] !== null && !is_int($d['authorId'])))
			{
			throw $bad('"authorId" is missing or of the wrong type');
			}

		if (preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $d['groupKind']) !== 1 || $d['groupId'] < 1 || $d['projectId'] < 1)
			{
			throw $bad('its group or project is not valid');
			}

		if (preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $d['changedAt']) !== 1)
			{
			throw $bad('"changedAt" is not a date and time');
			}

		$needs = [];

		foreach ($d['needs'] as $p)
			{
			if (!is_string($p) || preg_match('/\A[a-z][a-z0-9_]*\.[a-z][a-z0-9_.]*\z/', $p) !== 1)
				{
				throw $bad('a permission in "needs" is not a permission name');
				}

			if ($p !== 'project.view')
				{
				$needs[$p] = true;
				}
			}

		$needs = array_keys($needs);
		sort($needs);

		$d['needs'] = implode(',', $needs);

		if (strlen($d['needs']) > 200)
			{
			throw $bad('"needs" is longer than 200 characters');
			}

		return $d;
		}
	}
