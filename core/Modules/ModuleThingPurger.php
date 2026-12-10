<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Comments\CommentPurger;
use PDO;

/**
 * What hangs on module rows, removed before the rows go for good (M1 Part 10b
 * step 20c; finding 8 of M1-P10b-QUESTIONS-PROPOSED.md, P10b-Q7 A).
 *
 * A module table that takes comments or files has link tables the site made
 * (ModuleTables): m_<kind>_comments and m_<kind>_files, whose `row_id` points
 * at the row ON DELETE RESTRICT, as core's item_comments and item_files point
 * at items. So the database refuses to remove a row while anything hangs on
 * it: every way a row goes for good must remove its comments (with the files
 * on them) and its files first, in the same step. The "N new" marks
 * (m_<kind>_seen), follows and tag links point at the row ON DELETE CASCADE
 * and go with it.
 *
 * A row goes for good in four ways, and each calls this first:
 *
 *   one row      "Delete for good" on the Bin page (ModuleBin::purgeNow) and
 *                the cleanup job when its days are up (CleanupJob::
 *                purgeModuleRows): purgeRows()
 *   its project  removed for good (ProjectPurger): the row's `project` column
 *                is ON DELETE CASCADE (P-3 A): purgeForProjects()
 *   its item     removed for good (ItemPurger, which ProjectPurger also runs):
 *                a row's `item` column is ON DELETE CASCADE, and the item may
 *                be in another project than the row: purgeForItems()
 *
 * Without the last two, removing a project or an item that a commented row
 * points at would be refused by the database, and the cleanup job would stop
 * on it every hour.
 *
 * Comments and files go through core's own purgers (CommentPurger, its
 * FilePurger), so a file's bytes are removed after the commit as every other
 * purge's are.
 *
 * WHICH TABLES. Read from the database, as the cleanup job finds module tables
 * (information_schema): a module table m_<id>_<table> whose m_<id>_<table>_comments
 * has `comment_id` -> comments and `row_id` -> the table, or whose
 * m_<id>_<table>_files has `file_id` -> files and `row_id` -> the table; its
 * `project` and `item` columns are its keys to projects and items. So a module
 * switched off, or whose files no longer read, is handled the same, and a name
 * reaches SQL only after the module table pattern. Read once per object.
 *
 * NOT TENANT-SCOPED by class (P-4* pattern, as the core purgers): every query
 * names the account itself. Callers run these inside their transaction.
 * Machinery: never on Deps.
 */
final class ModuleThingPurger
	{
	/** Rows handled per query. */
	private const CHUNK = 500;

	/** A module table's full name (SheetHostBfm::table). */
	private const TABLE = '/\Am_[a-z][a-z0-9]{1,11}_[a-z][a-z0-9_]*\z/';

	/** A column name. */
	private const COLUMN = '/\A[a-z][a-z0-9_]*\z/';

	/** @var array<string, array{comments:?string, files:?string, projects:list<string>, items:list<string>}>|null */
	private ?array $tables = null;

	public function __construct(private readonly PDO $pdo, private readonly CommentPurger $comments)
		{
		}

	/**
	 * Every comment and file on these rows of one module table (its full
	 * name, m_<id>_<table>), deleted ones included. 0 for a table nothing
	 * hangs on.
	 *
	 * @param list<int> $rowIds
	 * @return int comments and files removed
	 */
	public function purgeRows(int $accountId, string $table, array $rowIds): int
		{
		$t   = $this->tables()[$table] ?? null;
		$ids = array_values(array_unique(array_filter(array_map('intval', $rowIds), static fn (int $i): bool => $i > 0)));

		if ($t === null || $ids === [])
			{
			return 0;
			}

		$n = 0;

		foreach (array_chunk($ids, self::CHUNK) as $chunk)
			{
			if ($t['files'] !== null)
				{
				$n += $this->comments->files()->purgeOnThings($accountId, $t['files'], 'row_id', $chunk);
				}

			if ($t['comments'] !== null)
				{
				$n += $this->comments->purgeOnThings($accountId, $t['comments'], 'row_id', $chunk);
				}
			}

		return $n;
		}

	/**
	 * What hangs on every module row whose `project` column names one of
	 * these projects, in the bin or not (before ProjectPurger removes them).
	 *
	 * @param list<int> $projectIds
	 * @return int comments and files removed
	 */
	public function purgeForProjects(int $accountId, array $projectIds): int
		{
		return $this->purgeWhere($accountId, 'projects', $projectIds);
		}

	/**
	 * What hangs on every module row whose `item` column names one of these
	 * items, in the bin or not, in whatever project (before ItemPurger
	 * removes them).
	 *
	 * @param list<int> $itemIds
	 * @return int comments and files removed
	 */
	public function purgeForItems(int $accountId, array $itemIds): int
		{
		return $this->purgeWhere($accountId, 'items', $itemIds);
		}

	/**
	 * The module tables things hang on, by full name: their comment and file
	 * link tables (null when they take none) and their keys to projects and
	 * items. Read once.
	 *
	 * @return array<string, array{comments:?string, files:?string, projects:list<string>, items:list<string>}>
	 */
	public function tables(): array
		{
		if ($this->tables !== null)
			{
			return $this->tables;
			}

		/** @var array<string, array<string,string>> $refs table => column => referenced table */
		$refs = [];

		foreach ($this->pdo->query(
			"SELECT TABLE_NAME AS t, COLUMN_NAME AS c, REFERENCED_TABLE_NAME AS r
			 FROM information_schema.KEY_COLUMN_USAGE
			 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'm\\_%' AND REFERENCED_TABLE_NAME IS NOT NULL
			 ORDER BY TABLE_NAME, COLUMN_NAME"
		)->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$refs[(string) $r['t']][(string) $r['c']] = (string) $r['r'];
			}

		$out = [];

		foreach ($refs as $table => $columns)
			{
			if (strlen($table) > 64 || preg_match(self::TABLE, $table) !== 1)
				{
				continue;
				}

			$link = static function (string $suffix, string $key, string $core) use ($refs, $table): ?string
				{
				$name = $table . $suffix;

				return strlen($name) <= 64 && ($refs[$name][$key] ?? null) === $core && ($refs[$name]['row_id'] ?? null) === $table
					? $name
					: null;
				};

			$comments = $link('_comments', 'comment_id', 'comments');
			$files    = $link('_files', 'file_id', 'files');

			if ($comments === null && $files === null)
				{
				continue;
				}

			$keys = static fn (string $to): array => array_values(array_filter(
				array_keys(array_filter($columns, static fn (string $r): bool => $r === $to)),
				static fn (string $c): bool => preg_match(self::COLUMN, $c) === 1,
				));

			$out[$table] = ['comments' => $comments, 'files' => $files, 'projects' => $keys('projects'), 'items' => $keys('items')];
			}

		return $this->tables = $out;
		}

	/** Forgets the tables read (a test that makes or drops module tables). */
	public function forget(): void
		{
		$this->tables = null;
		}

	/**
	 * What hangs on every row of every such table whose key to $to
	 * (projects or items) is one of $ids.
	 *
	 * @param list<int> $ids
	 */
	private function purgeWhere(int $accountId, string $to, array $ids): int
		{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));

		if ($ids === [])
			{
			return 0;
			}

		$n = 0;

		foreach ($this->tables() as $table => $t)
			{
			$columns = $t[$to];

			if ($columns === [])
				{
				continue;
				}

			foreach (array_chunk($ids, self::CHUNK) as $chunk)
				{
				$marks = implode(',', array_fill(0, count($chunk), '?'));
				$where = implode(' OR ', array_map(static fn (string $c): string => '`' . $c . '` IN (' . $marks . ')', $columns));
				$args  = [$accountId];

				foreach ($columns as $unused)
					{
					array_push($args, ...$chunk);
					}

				$s = $this->pdo->prepare('SELECT `id` FROM `' . $table . '` WHERE `account_id` = ? AND (' . $where . ')');
				$s->execute($args);

				$n += $this->purgeRows($accountId, $table, array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN)));
				}
			}

		return $n;
		}
	}
