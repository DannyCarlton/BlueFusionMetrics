<?php
declare(strict_types=1);

namespace Bfm\Core\Search;

use Bfm\Core\Text\Markdown;
use PDO;

/**
 * Module tables as search kinds (M1 Part 10b step 20b; P10b-Q1 A to Q4 A,
 * the "regardless" list in M1-P10b-QUESTIONS-PROPOSED.md).
 *
 * A table whose module.json entry says `search` is found by search. Its
 * kind is `<id>_<table>`, as in the log, comments, files and tags (at most
 * 40 characters, held at upload). One doc per row that has a project:
 *
 *   title     its `shows` column, or #<id> when empty; its words are searched
 *   text      the `search` columns, in module.json's order: a `text` column
 *             as written, a `note` column through Markdown::toSearchText
 *   project   its `project` column (a row with none is not searched, Q1 A)
 *   needs     the row page's `permission` (Q4 A, Q6 A); item.view as well
 *             when an `item` column is filled (the host's read condition
 *             holds such a row to the item's project's items)
 *   author    `added_by_id` (Q9 A): the Person filter, as core's things
 *   done      never (done and archived projects are read at search time)
 *   in bin    its own `deleted_at`, or an `item` column naming an item in
 *             the bin (the host hides such a row from every read)
 *   changed   its updated time, else its created time
 *   under     the comments and files on it (its link tables, made in 20a
 *             when it takes them): the bin carries down to them
 *   place     its row's page, /projects/<project>/<id>/<page with the row>;
 *             "under" nothing (the page header says where)
 *   noun      its row page's `title` ("Lesson")
 *
 * Search decides who sees what at search time (section 7): the reader
 * must hold the page's permission in the row's project, which is never
 * registered for an account where the module is off, so its rows leave
 * every result while it is off and come back when it is on; nothing is
 * deleted. At the last check before showing, each module row on the page
 * is read again through the host's own read condition (ModuleThing::seen)
 * as the reader, so a result never shows a row its page would answer 404
 * for.
 *
 * WHERE THE FACTS COME FROM. The sweep runs for every account with no
 * reader and no sheet engine (BFM Cron), so nothing here reads install.cbs.
 * module.json gives the words (shows, search, page, its permission and
 * title), read for every ready module on the site (ModuleRegistry::
 * readyModules), whether or not it is on for an account. The database
 * gives the table: one information_schema read for every candidate table
 * at once, as the cleanup job finds module tables (19d). A kind is added
 * only when its table is there with every column the site adds (`added_by_id`
 * included: a module whose tables wait for "Update its tables" is not
 * searched until then), one `project` column (a key to projects), each
 * `search` column a `text` (VARCHAR) or `note` (MEDIUMTEXT) one, and `shows`
 * a `text` one. Anything else is left out and said once in the log, so one
 * module's fault never stops the sweep for an account.
 *
 * Kinds are added in byte order of their names, after core's (SearchKinds'
 * header: a marked build never passes over core's kinds).
 *
 * Machinery: never on Deps.
 */
final class ModuleSearchKinds
	{
	/** Columns the site gives every module table, which a searched table must have. */
	public const SITE_COLUMNS = ['id', 'account_id', 'deleted_at', 'added_by_id', 'created_at', 'updated_at'];

	/** A kind: module id, _, table (the log's form, ModuleBin::kind). */
	private const KIND = '/\A[a-z][a-z0-9]{1,11}_[a-z][a-z0-9_]*\z/';

	/**
	 * Adds every searchable module table to $kinds. Never throws: a kind
	 * that cannot be worked out is left out and logged through $log.
	 *
	 * @param array<string,array<string,mixed>> $manifests module id => its checked module.json
	 * @param \Closure(string):void              $log       one line for the error log
	 */
	public static function register(SearchKinds $kinds, PDO $pdo, array $manifests, \Closure $log): void
		{
		try
			{
			$wanted = self::wanted($manifests);
			}
		catch (\Throwable $e)
			{
			$log('Search: the modules\' search kinds could not be worked out (' . $e->getMessage() . '); no module row is searched.');

			return;
			}

		if ($wanted === [])
			{
			return;
			}

		try
			{
			[$columns, $refs] = self::tables($pdo, $wanted);
			}
		catch (\Throwable $e)
			{
			$log('Search: the module tables could not be looked up (' . $e->getMessage() . '); no module row is searched.');

			return;
			}

		foreach ($wanted as $kind => $w)
			{
			$fault = null;
			$facts = self::facts($w, $columns, $refs, $fault);

			if ($facts === null)
				{
				$log('Search: `' . $kind . '` is not searched: ' . $fault);
				continue;
				}

			try
				{
				$kinds->add($kind, $w['noun'], self::reader($facts), self::after($facts), self::under($facts), $facts['table'],
					$facts['project'], self::place($facts));
				$kinds->addModule($kind, [
					'module'   => $w['module'],
					'table'    => $facts['table'],
					'title'    => $w['shows'],
					'needs'    => $facts['needs'],
					'comments' => $facts['comments'],
					'files'    => $facts['files'],
					'href'     => $facts['href'],
					]);
				}
			catch (\Throwable $e)
				{
				$log('Search: `' . $kind . '` is not searched: ' . $e->getMessage());
				}
			}
		}

	/**
	 * The searchable tables module.json describes: kind => module, table,
	 * shows, search columns, page path, its permission and its title (the
	 * noun). A table whose page is not one of the module's project pages for
	 * its rows (held at upload) is left out. In byte order of kind.
	 *
	 * @param array<string,array<string,mixed>> $manifests
	 * @return array<string, array{module:string, table:string, shows:string, search:list<string>, page:string, permission:string, noun:string, comments:bool, files:bool}>
	 */
	public static function wanted(array $manifests): array
		{
		$out = [];

		foreach ($manifests as $id => $m)
			{
			$id = (string) $id;

			foreach ((array) ($m['tables'] ?? []) as $table => $t)
				{
				$table = (string) $table;
				$kind  = $id . '_' . $table;

				if (!is_array($t) || !is_array($t['search'] ?? null) || !is_string($t['page'] ?? null) || !is_string($t['shows'] ?? null)
					|| strlen($kind) > 40 || preg_match(self::KIND, $kind) !== 1)
					{
					continue;
					}

				$page = null;

				foreach ((array) ($m['pages'] ?? []) as $p)
					{
					if (is_array($p) && ($p['kind'] ?? null) === 'project' && ($p['path'] ?? null) === $t['page'] && ($p['row'] ?? null) === $table)
						{
						$page = $p;
						}
					}

				if ($page === null || !is_string($page['permission'] ?? null) || !is_string($page['title'] ?? null))
					{
					continue;
					}

				$out[$kind] = [
					'module'     => $id,
					'table'      => $table,
					'shows'      => $t['shows'],
					'search'     => array_values(array_map('strval', $t['search'])),
					'page'       => $t['page'],
					'permission' => $page['permission'],
					'noun'       => \Bfm\Core\Modules\ModuleManifest::tableWord($m, (string) $table), // P14-Q11 A
					'comments'   => ($t['comments'] ?? false) === true,
					'files'      => ($t['files'] ?? false) === true,
					];
				}
			}

		ksort($out, SORT_STRING);

		return $out;
		}

	/**
	 * What decides whether a kind must be read again for every account
	 * (M1 Part 10b step 20b: a module update that changes a table's `shows`,
	 * `search` or `page` marks it): kind => [shows, search, page, page's
	 * permission]. The page's address is read at search time, but its
	 * permission is in every stored row's `needs`.
	 *
	 * @param array<string,array<string,mixed>> $manifests
	 * @return array<string, list<mixed>>
	 */
	public static function signatures(array $manifests): array
		{
		$out = [];

		foreach (self::wanted($manifests) as $kind => $w)
			{
			$out[$kind] = [$w['shows'], $w['search'], $w['page'], $w['permission']];
			}

		return $out;
		}

	/**
	 * One module's kinds whose stored rows an update leaves out of date:
	 * 'mark' (searched now, and new or changed: read again everywhere) and
	 * 'gone' (searched before, not now: their rows are removed). $old null:
	 * not known (a folder accepted after FTP, a new module), so every kind
	 * it has now is marked.
	 *
	 * @param array<string,mixed>|null $old the module's module.json before
	 * @param array<string,mixed>|null $new after
	 * @return array{mark:list<string>, gone:list<string>}
	 */
	public static function changed(string $id, ?array $old, ?array $new): array
		{
		$before = $old === null ? null : self::signatures([$id => $old]);
		$after  = $new === null ? [] : self::signatures([$id => $new]);
		$mark   = [];

		foreach ($after as $kind => $sig)
			{
			if ($before === null || !isset($before[$kind]) || $before[$kind] !== $sig)
				{
				$mark[] = (string) $kind;
				}
			}

		$gone = $before === null ? [] : array_values(array_map('strval', array_keys(array_diff_key($before, $after))));

		return ['mark' => $mark, 'gone' => $gone];
		}

	// ----------------------------------------------------------- internals

	/**
	 * The candidate tables as the database has them: their columns and
	 * types, and which columns are keys to projects or items. Two queries.
	 *
	 * @param array<string,array{module:string, table:string, comments:bool, files:bool}> $wanted
	 * @return array{0:array<string,array<string,string>>, 1:array<string,array<string,string>>}
	 */
	private static function tables(PDO $pdo, array $wanted): array
		{
		$names = [];

		foreach ($wanted as $kind => $w)
			{
			$table          = 'm_' . $kind;
			$names[$table]  = true;
			$names[$table . '_comments'] = true;
			$names[$table . '_files']    = true;
			}

		$names = array_keys($names);
		$marks = implode(', ', array_fill(0, count($names), '?'));

		$s = $pdo->prepare('SELECT TABLE_NAME AS t, COLUMN_NAME AS c, DATA_TYPE AS d FROM information_schema.COLUMNS'
			. " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$marks})");
		$s->execute($names);
		$columns = [];

		foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$columns[(string) $r['t']][(string) $r['c']] = strtolower((string) $r['d']);
			}

		$s = $pdo->prepare('SELECT TABLE_NAME AS t, COLUMN_NAME AS c, REFERENCED_TABLE_NAME AS r FROM information_schema.KEY_COLUMN_USAGE'
			. " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$marks}) AND REFERENCED_TABLE_SCHEMA = DATABASE()"
			. " AND REFERENCED_TABLE_NAME IN ('projects', 'items')");
		$s->execute($names);
		$refs = [];

		foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$refs[(string) $r['t']][(string) $r['c']] = (string) $r['r'];
			}

		return [$columns, $refs];
		}

	/**
	 * One kind's table facts, or null with $fault saying why.
	 *
	 * @param array{module:string, table:string, shows:string, search:list<string>, page:string, permission:string, comments:bool, files:bool} $w
	 * @param array<string,array<string,string>> $columns
	 * @param array<string,array<string,string>> $refs
	 * @return array{kind:string, table:string, project:string, items:list<string>, shows:string, search:array<string,bool>, needs:list<string>, comments:?string, files:?string, href:\Closure}|null
	 */
	private static function facts(array $w, array $columns, array $refs, ?string &$fault): ?array
		{
		$table = 'm_' . $w['module'] . '_' . $w['table'];
		$have  = $columns[$table] ?? null;

		if ($have === null)
			{
			$fault = 'its table ' . $table . ' is not on the site.';

			return null;
			}

		foreach (self::SITE_COLUMNS as $c)
			{
			if (!isset($have[$c]))
				{
				$fault = 'its table has no `' . $c . '` column (its tables wait for "Update its tables" on the Modules page).';

				return null;
				}
			}

		$projects = array_keys(array_filter($refs[$table] ?? [], static fn (string $r): bool => $r === 'projects'));
		$items    = array_values(array_map('strval', array_keys(array_filter($refs[$table] ?? [], static fn (string $r): bool => $r === 'items'))));

		if (count($projects) !== 1)
			{
			$fault = 'its table has ' . count($projects) . ' `project` columns; a searched table has one.'; // word: a module's fault, for its author

			return null;
			}

		if (($have[$w['shows']] ?? null) !== 'varchar')
			{
			$fault = 'its `shows` column `' . $w['shows'] . '` is not a `text` column.';

			return null;
			}

		$search = [];

		foreach ($w['search'] as $c)
			{
			$type = $have[$c] ?? null;

			if ($type !== 'varchar' && $type !== 'mediumtext')
				{
				$fault = 'its `search` column `' . $c . '` is not a `text` or `note` column.';

				return null;
				}

			$search[$c] = $type === 'mediumtext';
			}

		foreach (array_merge([(string) $projects[0], $w['shows']], $items, array_keys($search)) as $c)
			{
			if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', (string) $c) !== 1)
				{
				$fault = '`' . $c . '` is not a column name.';

				return null;
				}
			}

		$link = static function (string $suffix, bool $takes) use ($table, $columns): ?string
			{
			$name = $table . $suffix;

			return $takes && isset($columns[$name]['row_id']) && strlen($name) <= 64 ? $name : null;
			};

		return [
			'kind'     => $w['module'] . '_' . $w['table'],
			'table'    => $table,
			'project'  => (string) $projects[0],
			'items'    => $items,
			'shows'    => $w['shows'],
			'search'   => $search,
			'needs'    => $w['permission'] === 'project.view' ? [] : [$w['permission']],
			'comments' => $link('_comments', $w['comments']),
			'files'    => $link('_files', $w['files']),
			'href'     => self::href($w['module'], $w['page']),
			];
		}

	/**
	 * The kind's reader (SearchKinds' doc).
	 *
	 * @param array{table:string, project:string, items:list<string>, shows:string, search:array<string,bool>, needs:list<string>} $f
	 */
	private static function reader(array $f): \Closure
		{
		return static function (PDO $pdo, int $accountId, array $ids) use ($f): array
			{
			$cols = ['t.`id`', 't.`' . $f['project'] . '` AS `bfm_project`', 't.`' . $f['shows'] . '` AS `bfm_title`', 't.`added_by_id`',
				't.`deleted_at`', 'COALESCE(t.`updated_at`, t.`created_at`) AS `bfm_changed`'];
			$joins = '';

			foreach (array_keys($f['search']) as $n => $c)
				{
				$cols[] = 't.`' . $c . '` AS `bfm_s' . $n . '`';
				}

			foreach ($f['items'] as $n => $c)
				{
				$cols[]  = 't.`' . $c . '` AS `bfm_i' . $n . '`';
				$cols[]  = "(i{$n}.`id` IS NULL OR i{$n}.`deleted_at` IS NOT NULL) AS `bfm_ib{$n}`";
				$joins  .= " LEFT JOIN `items` i{$n} ON i{$n}.`id` = t.`{$c}` AND i{$n}.`account_id` = t.`account_id`";
				}

			$out = [];

			foreach (self::rows($pdo, 'SELECT ' . implode(', ', $cols) . ' FROM `' . $f['table'] . '` t' . $joins
				. ' WHERE t.`account_id` = ? AND t.`id` IN (%s) AND t.`' . $f['project'] . '` IS NOT NULL', $accountId, $ids) as $r)
				{
				$id    = (int) $r['id'];
				$needs = $f['needs'];
				$inBin = $r['deleted_at'] !== null;

				foreach (array_keys($f['items']) as $n)
					{
					if ($r['bfm_i' . $n] !== null)
						{
						$needs[] = 'item.view';
						$inBin   = $inBin || (int) $r['bfm_ib' . $n] === 1;
						}
					}

				$text = [];

				foreach (array_values($f['search']) as $n => $note)
					{
					$value = (string) ($r['bfm_s' . $n] ?? '');

					if ($value !== '')
						{
						$text[] = $note ? Markdown::toSearchText($value) : $value;
						}
					}

				$title = $r['bfm_title'] === null || (string) $r['bfm_title'] === '' ? '#' . $id : (string) $r['bfm_title'];

				$out[$id] = [
					'groupKind'  => $f['kind'],
					'groupId'    => $id,
					'projectId'  => (int) $r['bfm_project'],
					'needs'      => array_values(array_unique($needs)),
					'authorId'   => $r['added_by_id'] === null ? null : (int) $r['added_by_id'],
					'title'      => $title,
					'titleWords' => true,
					'text'       => implode("\n\n", $text),
					'done'       => false,
					'inBin'      => $inBin,
					'changedAt'  => (string) $r['bfm_changed'],
					];
				}

			return $out;
			};
		}

	/** The rebuild's next ids: rows with a project, in id order. */
	private static function after(array $f): \Closure
		{
		return static function (PDO $pdo, int $accountId, int $afterId, int $limit) use ($f): array
			{
			$s = $pdo->prepare('SELECT `id` FROM `' . $f['table'] . '` WHERE `account_id` = ? AND `id` > ? AND `' . $f['project']
				. '` IS NOT NULL ORDER BY `id` LIMIT ' . max(1, min(5000, $limit)));
			$s->execute([$accountId, $afterId]);

			return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
			};
		}

	/** The comments and files on these rows, through the kind's link tables. */
	private static function under(array $f): ?\Closure
		{
		if ($f['comments'] === null && $f['files'] === null)
			{
			return null;
			}

		return static function (PDO $pdo, int $accountId, array $ids) use ($f): array
			{
			$out = [];

			foreach (['comment' => [$f['comments'], 'comment_id'], 'file' => [$f['files'], 'file_id']] as $kind => [$link, $own])
				{
				if ($link !== null)
					{
					$out[$kind] = array_map(static fn (array $r): int => (int) $r['own'],
						self::rows($pdo, "SELECT `{$own}` AS own FROM `{$link}` WHERE `account_id` = ? AND `row_id` IN (%s)", $accountId, $ids));
					}
				}

			return $out;
			};
		}

	/** Where each row opens: its row page in its project. */
	private static function place(array $f): \Closure
		{
		return static function (PDO $pdo, int $accountId, array $ids) use ($f): array
			{
			$out = [];

			foreach (self::rows($pdo, 'SELECT `id`, `' . $f['project'] . '` AS `p` FROM `' . $f['table'] . '` WHERE `account_id` = ? AND `id` IN (%s)'
				. ' AND `' . $f['project'] . '` IS NOT NULL', $accountId, $ids) as $r)
				{
				$out[(int) $r['id']] = ['url' => ($f['href'])((int) $r['p'], (int) $r['id']), 'under' => null];
				}

			return $out;
			};
		}

	/**
	 * A row's page: /projects/<project>/<id>/<page>, its # the row's number.
	 *
	 * @return \Closure(int, int): string
	 */
	public static function href(string $module, string $page): \Closure
		{
		return static fn (int $projectId, int $rowId): string
			=> '/projects/' . $projectId . '/' . $module . '/' . str_replace('#', (string) $rowId, $page);
		}

	/**
	 * $sql with the account and an IN list of ids (%s). No ids: no query.
	 *
	 * @param list<int> $ids
	 * @return list<array<string,mixed>>
	 */
	private static function rows(PDO $pdo, string $sql, int $accountId, array $ids): array
		{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));

		if ($ids === [])
			{
			return [];
			}

		$s = $pdo->prepare(str_replace('%s', implode(',', array_fill(0, count($ids), '?')), $sql));
		$s->execute(array_merge([$accountId], $ids));

		return $s->fetchAll(PDO::FETCH_ASSOC);
		}
	}
