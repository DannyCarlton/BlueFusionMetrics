<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Db\TenantContext;
use Bfm\Core\Files\CsvWriter;
use Bfm\Core\Files\FileName;
use Bfm\Core\Files\ZipWriter;

/**
 * What a module holds for one account, and the download of it (M1 Part 17
 * step 27b; M1-P17-QUESTIONS-PROPOSED.md, P17-Q4 A, Q6 A, Q7 A). "Delete its
 * data" (step 27c) removes exactly what this finds, so the two read the same
 * tables the same way.
 *
 * ---------------------------------------------------------------------------
 * WHICH TABLES
 * ---------------------------------------------------------------------------
 * The module's own tables are read from the steps recorded for it in the
 * migrations table (ModuleTables::applied: a table's first declaration is
 * recorded as `note@1f2e3d4c5b6a`), not from its files, so a module whose
 * files no longer read, or that is off, is found the same; each is
 * m_<id>_<table> (SheetHostBfm::table) and only one that exists is used.
 * The site's link tables beside a table (m_<id>_<table>_comments, _files)
 * are found by name in the database, as ModuleThingPurger finds them. Every
 * name reaches SQL only after the module table pattern; every column name
 * only after the column pattern.
 *
 * ---------------------------------------------------------------------------
 * THE DOWNLOAD (P17-Q4 A)
 * ---------------------------------------------------------------------------
 * One zip, one folder <id>-data-<UTC time>/ holding:
 *
 *   README.txt                what each file is, the time it was made, the
 *                             formula guard and the byte-order mark
 *   tables/<table>.csv        every row of the table for this account, the
 *                             binned ones included (deleted_at set), every
 *                             column but account_id, in the table's order;
 *                             after each column naming a person (a key to
 *                             users) a <column>_name column with their
 *                             display name
 *   comments/<table>.csv      the comments on the table's rows, for a table
 *                             that takes comments; older versions of an
 *                             edited comment are not included
 *   files/<table>/<row>/<file>-<name>  each attached file, as stored now (its
 *                             current version), whether on the row or on a
 *                             comment on it
 *   files.csv                 one line per attached file, saying where it is
 *                             in the zip, or that it is missing on the server
 *   settings.csv              the account's stored values of the module's
 *                             settings, with each one's default
 *   summary.csv               rows, binned rows, comments, files and bytes
 *                             per table, written last
 *
 * Rows are read in pages of CHUNK by id, so a large table is never held in
 * memory, and written to the zip as they are read (ZipWriter streams to the
 * browser, P17-Q7 A). CSV cells go through CsvWriter, whose formula guard
 * (P17-Q6 A) is the only change made to any value.
 *
 * NOT TENANT-SCOPED by class: every query names the bound account itself;
 * a page never reaches this (ModuleAdminService checks the Owner first).
 * Machinery: never on Deps.
 */
final class ModuleData
	{
	/** Rows, comments or files read per query. */
	public const CHUNK = 500;

	/** What may be packed: ZipWriter's limit less room for the CSV files and the zip's own records. */
	public const MAX_FILE_BYTES = 3_500_000_000;

	/** Entries the zip may hold besides the attached files (each table's two CSV files and the four others). */
	private const OWN_ENTRIES = 8;

	/** A module table's full name (SheetHostBfm::table). */
	private const TABLE = '/\Am_[a-z][a-z0-9]{1,11}_[a-z][a-z0-9_]*\z/';

	/** A column name. */
	private const COLUMN = '/\A[a-z][a-z0-9_]*\z/';

	/** A recorded first declaration: a table name and its mark, no `.` (a numbered step) and no `+` (a site step). */
	private const FIRST_STEP = '/\A([a-z][a-z0-9_]*)@[0-9a-f]+\z/';

	/**
	 * @param \Closure():\PDO            $db       the connection, asked for only when a query runs
	 * @param \Closure(int,string):string $filePath a stored file's path: the account and its storage
	 *                                             name (FileStorage::path)
	 */
	public function __construct(
		private readonly \Closure $db,
		private readonly TenantContext $tenant,
		private readonly \Closure $filePath,
	)
		{
		}

	/**
	 * The module's own tables that exist: their name in module.json and
	 * install.cbs => their full name, in name order.
	 *
	 * @return array<string,string>
	 */
	public function tables(string $id): array
		{
		self::id($id);

		$pdo   = ($this->db)();
		$names = [];

		foreach (ModuleTables::applied($pdo, $id) as $step)
			{
			if (preg_match(self::FIRST_STEP, $step, $m) === 1)
				{
				$names[$m[1]] = 'm_' . $id . '_' . $m[1];
				}
			}

		if ($names === [])
			{
			return [];
			}

		$s = $pdo->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('
			. implode(', ', array_fill(0, count($names), '?')) . ')');
		$s->execute(array_values($names));
		$exist = array_flip(array_map('strval', $s->fetchAll(\PDO::FETCH_COLUMN)));

		$out = [];

		foreach ($names as $name => $full)
			{
			if (isset($exist[$full]) && preg_match(self::TABLE, $full) === 1)
				{
				$out[$name] = $full;
				}
			}

		ksort($out);

		return $out;
		}

	/**
	 * What the module holds for this account, per table and in all, and
	 * whether one download can carry it (`fault`, a sentence, or null).
	 *
	 * @return array{tables:array<string,array{rows:int,binned:int,comments:int,files:int,bytes:int}>,rows:int,binned:int,comments:int,files:int,bytes:int,settings:int,fault:?string}
	 */
	public function plan(string $id): array
		{
		$pdo     = ($this->db)();
		$account = $this->tenant->accountId();
		$out     = ['tables' => [], 'rows' => 0, 'binned' => 0, 'comments' => 0, 'files' => 0, 'bytes' => 0, 'settings' => 0,
			'fault' => null];

		foreach ($this->tables($id) as $name => $full)
			{
			$columns = $this->columns($full);
			$binned  = in_array('deleted_at', $columns, true) ? 'COALESCE(SUM(`deleted_at` IS NOT NULL), 0)' : '0';
			$s       = $pdo->prepare('SELECT COUNT(*), ' . $binned . ' FROM `' . $full . '` WHERE `account_id` = :a');
			$s->execute(['a' => $account]);
			[$rows, $bin] = array_map('intval', $s->fetch(\PDO::FETCH_NUM));

			$comments = 0;
			$links    = $this->links($full);

			if ($links['comments'] !== null)
				{
				$c = $pdo->prepare('SELECT COUNT(*) FROM `' . $links['comments'] . '` WHERE `account_id` = :a');
				$c->execute(['a' => $account]);
				$comments = (int) $c->fetchColumn();
				}

			$files = 0;
			$bytes = 0;

			foreach ($this->fileQueries($links, true) as $sql)
				{
				$f = $pdo->prepare($sql);
				$f->execute(['a' => $account]);
				[$n, $b] = array_map('intval', $f->fetch(\PDO::FETCH_NUM));
				$files += $n;
				$bytes += $b;
				}

			$out['tables'][$name] = ['rows' => $rows, 'binned' => $bin, 'comments' => $comments, 'files' => $files, 'bytes' => $bytes];
			$out['rows']     += $rows;
			$out['binned']   += $bin;
			$out['comments'] += $comments;
			$out['files']    += $files;
			$out['bytes']    += $bytes;
			}

		$out['settings'] = count($this->storedSettings($id));

		if ($out['bytes'] > self::MAX_FILE_BYTES)
			{
			$out['fault'] = 'The files attached to this module\'s rows come to ' . self::size($out['bytes']) . ', more than one download'
				. ' can carry (' . self::size(self::MAX_FILE_BYTES) . '). Ask whoever runs the server to copy the module\'s data and'
				. ' the storage folder instead.';
			}
		elseif ($out['files'] + count($out['tables']) * 2 + self::OWN_ENTRIES > ZipWriter::MAX_ENTRIES)
			{
			$out['fault'] = 'This module\'s rows have ' . number_format($out['files']) . ' files attached, more than one download can'
				. ' list (' . number_format(ZipWriter::MAX_ENTRIES - self::OWN_ENTRIES) . ' in all).';
			}

		return $out;
		}

	/**
	 * Writes everything plan() counts into $zip, under one folder (see the
	 * header). The caller finishes the zip. Returns what went in: rows,
	 * comments, files (attached files written), missing (attached files not
	 * found on the server) and bytes (of those files).
	 *
	 * @param array{name:string,version:string,account:string,by:string,made:int,settings:array<string,array<string,mixed>>|null} $about
	 *        the module's name and version, the account's name, who asked, when (a Unix time), and module.json's
	 *        settings when it reads (null: defaults are not known)
	 * @return array{folder:string,rows:int,comments:int,files:int,missing:int,bytes:int}
	 */
	public function write(string $id, array $about, ZipWriter $zip): array
		{
		self::id($id);

		$pdo     = ($this->db)();
		$account = $this->tenant->accountId();
		$made    = $about['made'];
		$folder  = $id . '-data-' . gmdate('Ymd-His', $made) . '/';
		$tables  = $this->tables($id);
		$out     = ['folder' => $folder, 'rows' => 0, 'comments' => 0, 'files' => 0, 'missing' => 0, 'bytes' => 0];
		$summary = [];
		$index   = CsvWriter::BOM . CsvWriter::line(['table', 'row', 'comment', 'file', 'name', 'size', 'uploaded_by', 'uploaded_by_name',
			'uploaded_at', 'deleted_at', 'in_zip']);

		$zip->addString($folder . 'README.txt', self::readme($id, $about, array_keys($tables)), $made);

		foreach ($tables as $name => $full)
			{
			$rows = $this->writeTable($zip, $folder . 'tables/' . $name . '.csv', $full, $account, $made);
			$out['rows'] += $rows['rows'];

			$links    = $this->links($full);
			$comments = 0;

			if ($links['comments'] !== null)
				{
				$comments = $this->writeComments($zip, $folder . 'comments/' . $name . '.csv', $links['comments'], $account, $made);
				$out['comments'] += $comments;
				}

			$files = 0;
			$bytes = 0;

			foreach ($this->fileQueries($links, false) as $sql)
				{
				$after = 0;

				do
					{
					$s = $pdo->prepare($sql);
					$s->execute(['a' => $account, 'after' => $after]);
					$page = $s->fetchAll(\PDO::FETCH_ASSOC);
					$names = $this->names(array_column($page, 'uploaded_by_id'), $account);

					foreach ($page as $f)
						{
						$after  = (int) $f['id'];
						$row    = (int) $f['row_id'];
						$clean  = FileName::clean((string) $f['name']);
						$inZip  = 'files/' . $name . '/' . $row . '/' . $f['id'] . '-' . $clean;
						$inZip  = ZipWriter::nameFault($folder . $inZip) === null ? $inZip : 'files/' . $name . '/' . $row . '/' . $f['id'];
						$path   = ($this->filePath)($account, (string) $f['storage_name']);
						$said   = $inZip;

						if (is_file($path))
							{
							$bytes += $zip->addFile($folder . $inZip, $path, self::time($f['uploaded_at']) ?? $made);
							$files++;
							}
						else
							{
							$said = 'missing on the server';
							$out['missing']++;
							}

						$index .= CsvWriter::line([$name, $row, $f['comment_id'] === null ? null : (int) $f['comment_id'], (int) $f['id'],
							(string) $f['name'], (int) $f['size'], $f['uploaded_by_id'] === null ? null : (int) $f['uploaded_by_id'],
							$names[(int) $f['uploaded_by_id']] ?? null, $f['uploaded_at'], $f['deleted_at'], $said]);
						}
					}
				while (count($page) === self::CHUNK);
				}

			$out['files'] += $files;
			$out['bytes'] += $bytes;

			$summary[] = [$name, $rows['rows'], $rows['binned'], $comments, $files, $bytes];
			}

		$zip->addString($folder . 'files.csv', $index, $made);
		$zip->addString($folder . 'settings.csv', $this->settingsCsv($id, $about['settings']), $made);

		$sum = CsvWriter::BOM . CsvWriter::line(['table', 'rows', 'binned_rows', 'comments', 'files', 'file_bytes']);

		foreach ($summary as $line)
			{
			$sum .= CsvWriter::line($line);
			}

		$zip->addString($folder . 'summary.csv', $sum, $made);

		return $out;
		}

	// ----------------------------------------------------------- internals

	/**
	 * One table's rows for the account, a page at a time, into one CSV entry.
	 *
	 * @return array{rows:int,binned:int}
	 */
	private function writeTable(ZipWriter $zip, string $entry, string $full, int $account, int $made): array
		{
		$pdo     = ($this->db)();
		$columns = array_values(array_filter($this->columns($full), static fn (string $c): bool => $c !== 'account_id'));
		$people  = array_flip($this->peopleColumns($full));
		$head    = [];

		foreach ($columns as $c)
			{
			$head[] = $c;

			if (isset($people[$c]))
				{
				$head[] = $c . '_name';
				}
			}

		$zip->begin($entry, $made);
		$zip->write(CsvWriter::BOM . CsvWriter::line($head));

		$select = implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', $columns));
		$after  = 0;
		$rows   = 0;
		$binned = 0;

		do
			{
			$s = $pdo->prepare('SELECT ' . $select . ' FROM `' . $full . '` WHERE `account_id` = :a AND `id` > :after ORDER BY `id`'
				. ' LIMIT ' . self::CHUNK);
			$s->execute(['a' => $account, 'after' => $after]);
			$page = $s->fetchAll(\PDO::FETCH_ASSOC);

			$ids = [];

			foreach ($page as $r)
				{
				foreach (array_keys($people) as $c)
					{
					$ids[] = $r[$c] ?? null;
					}
				}

			$names = $this->names($ids, $account);
			$lines = '';

			foreach ($page as $r)
				{
				$cells = [];

				foreach ($columns as $c)
					{
					$cells[] = self::cell($r[$c]);

					if (isset($people[$c]))
						{
						$cells[] = $r[$c] === null ? null : ($names[(int) $r[$c]] ?? null);
						}
					}

				$lines .= CsvWriter::line($cells);
				$after  = (int) $r['id'];
				$rows++;

				if (($r['deleted_at'] ?? null) !== null)
					{
					$binned++;
					}
				}

			$zip->write($lines);
			}
		while (count($page) === self::CHUNK);

		$zip->end();

		return ['rows' => $rows, 'binned' => $binned];
		}

	/** One table's comments for the account, into one CSV entry. How many. */
	private function writeComments(ZipWriter $zip, string $entry, string $link, int $account, int $made): int
		{
		$pdo = ($this->db)();

		$zip->begin($entry, $made);
		$zip->write(CsvWriter::BOM . CsvWriter::line(['comment', 'row', 'body', 'author', 'author_name', 'written_by', 'written_by_name',
			'created_at', 'edited_at', 'deleted_at']));

		$after = 0;
		$count = 0;

		do
			{
			$s = $pdo->prepare('SELECT c.`id`, l.`row_id`, c.`body`, c.`author_id`, c.`written_by_id`, c.`created_at`, c.`edited_at`,'
				. ' c.`deleted_at` FROM `' . $link . '` l JOIN `comments` c ON c.`id` = l.`comment_id` AND c.`account_id` = l.`account_id`'
				. ' WHERE l.`account_id` = :a AND c.`id` > :after ORDER BY c.`id` LIMIT ' . self::CHUNK);
			$s->execute(['a' => $account, 'after' => $after]);
			$page  = $s->fetchAll(\PDO::FETCH_ASSOC);
			$names = $this->names(array_merge(array_column($page, 'author_id'), array_column($page, 'written_by_id')), $account);
			$lines = '';

			foreach ($page as $c)
				{
				$by     = $c['written_by_id'] === null ? null : (int) $c['written_by_id'];
				$lines .= CsvWriter::line([(int) $c['id'], (int) $c['row_id'], (string) $c['body'], (int) $c['author_id'],
					$names[(int) $c['author_id']] ?? null, $by, $by === null ? null : ($names[$by] ?? null), $c['created_at'],
					$c['edited_at'], $c['deleted_at']]);
				$after  = (int) $c['id'];
				$count++;
				}

			$zip->write($lines);
			}
		while (count($page) === self::CHUNK);

		$zip->end();

		return $count;
		}

	/**
	 * The queries for the files on a table's rows and on the comments on
	 * them: counts (file count and stored bytes, bound :a), or pages (bound
	 * :a and :after). Their current version, as a download from the site
	 * gives; deleted files included.
	 *
	 * @param array{comments:?string,files:?string} $links
	 * @return list<string>
	 */
	private function fileQueries(array $links, bool $count): array
		{
		$pick = $count
			? 'SELECT COUNT(*), COALESCE(SUM(s.`size`), 0)'
			: 'SELECT f.`id`, %s AS `row_id`, %s AS `comment_id`, f.`name`, f.`deleted_at`, v.`uploaded_by_id`, v.`created_at` AS'
				. ' `uploaded_at`, s.`storage_name`, s.`size`';
		$tail = ' JOIN `file_versions` v ON v.`id` = f.`current_version_id` JOIN `stored_files` s ON s.`id` = v.`stored_file_id`';
		$page = $count ? '' : ' AND f.`id` > :after ORDER BY f.`id` LIMIT ' . self::CHUNK;
		$out  = [];

		if ($links['files'] !== null)
			{
			$out[] = sprintf($pick, 'l.`row_id`', 'NULL') . ' FROM `' . $links['files'] . '` l JOIN `files` f ON f.`id` = l.`file_id`'
				. ' AND f.`account_id` = l.`account_id`' . $tail . ' WHERE l.`account_id` = :a' . $page;
			}

		if ($links['comments'] !== null)
			{
			$out[] = sprintf($pick, 'l.`row_id`', 'l.`comment_id`') . ' FROM `' . $links['comments'] . '` l JOIN `comment_files` cf'
				. ' ON cf.`comment_id` = l.`comment_id` AND cf.`account_id` = l.`account_id` JOIN `files` f ON f.`id` = cf.`file_id`'
				. ' AND f.`account_id` = cf.`account_id`' . $tail . ' WHERE l.`account_id` = :a' . $page;
			}

		return $out;
		}

	/**
	 * The site's comments and files link tables beside a module table, or
	 * null where the table takes none.
	 *
	 * @return array{comments:?string,files:?string}
	 */
	private function links(string $full): array
		{
		$want = ['comments' => $full . '_comments', 'files' => $full . '_files'];
		$s    = ($this->db)()->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
			. ' AND TABLE_NAME IN (?, ?)');
		$s->execute(array_values($want));
		$have = array_flip(array_map('strval', $s->fetchAll(\PDO::FETCH_COLUMN)));

		return [
			'comments' => isset($have[$want['comments']]) && preg_match(self::TABLE, $want['comments']) === 1 ? $want['comments'] : null,
			'files'    => isset($have[$want['files']]) && preg_match(self::TABLE, $want['files']) === 1 ? $want['files'] : null,
			];
		}

	/** @return list<string> a table's columns, in its order */
	private function columns(string $full): array
		{
		$s = ($this->db)()->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
			. ' AND TABLE_NAME = :t ORDER BY ORDINAL_POSITION');
		$s->execute(['t' => $full]);

		return array_values(array_filter(array_map('strval', $s->fetchAll(\PDO::FETCH_COLUMN)),
			static fn (string $c): bool => preg_match(self::COLUMN, $c) === 1));
		}

	/** @return list<string> a table's columns that are keys to users */
	private function peopleColumns(string $full): array
		{
		$s = ($this->db)()->prepare('SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE()'
			. ' AND TABLE_NAME = :t AND REFERENCED_TABLE_NAME = \'users\'');
		$s->execute(['t' => $full]);

		return array_values(array_unique(array_filter(array_map('strval', $s->fetchAll(\PDO::FETCH_COLUMN)),
			static fn (string $c): bool => preg_match(self::COLUMN, $c) === 1)));
		}

	/**
	 * Display names of this account's people.
	 *
	 * @param array<mixed> $ids
	 * @return array<int,string>
	 */
	private function names(array $ids, int $account): array
		{
		$ids = array_values(array_unique(array_filter(array_map(static fn (mixed $v): int => is_numeric($v) ? (int) $v : 0, $ids),
			static fn (int $v): bool => $v > 0)));

		if ($ids === [])
			{
			return [];
			}

		$s = ($this->db)()->prepare('SELECT `id`, `display_name` FROM `users` WHERE `account_id` = ? AND `id` IN ('
			. implode(', ', array_fill(0, count($ids), '?')) . ')');
		$s->execute(array_merge([$account], $ids));

		$out = [];

		foreach ($s->fetchAll(\PDO::FETCH_ASSOC) as $r)
			{
			$out[(int) $r['id']] = (string) $r['display_name'];
			}

		return $out;
		}

	/**
	 * The account's stored settings of the module: name => value. A module's
	 * setting names all start with its id and _ (ModuleManifest), so they are
	 * found without module.json.
	 *
	 * @return array<string,?string>
	 */
	private function storedSettings(string $id): array
		{
		self::id($id);

		$s = ($this->db)()->prepare('SELECT `setting_key`, `setting_value` FROM `settings` WHERE `account_id` = :a'
			. ' AND `setting_key` LIKE :k ORDER BY `setting_key`');
		$s->execute(['a' => $this->tenant->accountId(), 'k' => $id . '\\_%']);

		$out = [];

		foreach ($s->fetchAll(\PDO::FETCH_ASSOC) as $r)
			{
			$out[(string) $r['setting_key']] = $r['setting_value'] === null ? null : (string) $r['setting_value'];
			}

		return $out;
		}

	/**
	 * settings.csv: each setting module.json names (with its default) and
	 * each stored one, by name.
	 *
	 * @param array<string,array<string,mixed>>|null $declared module.json's settings, by name; null when it does not read
	 */
	private function settingsCsv(string $id, ?array $declared): string
		{
		$stored = $this->storedSettings($id);
		$names  = array_unique(array_merge(array_keys($declared ?? []), array_keys($stored)));
		sort($names, SORT_STRING);

		$csv = CsvWriter::BOM . CsvWriter::line(['setting', 'stored_value', 'default']);

		foreach ($names as $name)
			{
			$default = isset($declared[$name]) ? (string) ModuleManifest::value($declared[$name]) : null;
			$csv    .= CsvWriter::line([$name, array_key_exists($name, $stored) ? $stored[$name] : null, $default]);
			}

		return $csv;
		}

	/**
	 * README.txt, CR LF line ends so Notepad shows its lines.
	 *
	 * @param array{name:string,version:string,account:string,by:string,made:int} $about
	 * @param list<string> $tables
	 */
	private static function readme(string $id, array $about, array $tables): string
		{
		$lines = [
			$about['name'] . ' (' . $id . ', version ' . $about['version'] . '): everything it holds for ' . $about['account'] . '.',
			'Downloaded by ' . $about['by'] . ' on ' . gmdate('Y-m-d H:i:s', $about['made']) . ' UTC.',
			'',
			'tables/       one file per table of the module: every row, binned ones',
			'              included (their deleted_at is set). Tables: '
				. ($tables === [] ? 'none.' : implode(', ', $tables) . '.'),
			'              After each column that names a person, a <column>_name',
			'              column gives their name as it was when downloaded.',
			'comments/     one file per table whose rows take comments: each comment',
			'              as it reads now (earlier versions of an edited comment',
			'              are not included).',
			'files/        the files attached to rows and to comments on them, as',
			'              they are now, in files/<table>/<row>/<file number>-<name>.',
			'files.csv     one line per attached file and where it is in this zip,',
			'              or "missing on the server" when it could not be found.',
			'settings.csv  the module\'s settings: the value stored for this account',
			'              (empty: never changed) and the module\'s default.',
			'summary.csv   rows, binned rows, comments, files and bytes per table.',
			'',
			'Every date and time is UTC, as the site stores it.',
			'',
			'The .csv files are UTF-8 with a byte-order mark, so spreadsheets read',
			'accented letters correctly. A cell that starts with =, +, -, @, a tab',
			'or a carriage return, and is not a plain number, has a \' added in',
			'front, so a spreadsheet shows it as text instead of running it as a',
			'formula. Nothing else is changed.',
			];

		return implode("\r\n", $lines) . "\r\n";
		}

	/** A value as the CSV gets it: strings and numbers as they came, binary as hex. */
	private static function cell(mixed $v): string|int|float|bool|null
		{
		if ($v === null || is_int($v) || is_float($v) || is_bool($v))
			{
			return $v;
			}

		$v = (string) $v;

		return mb_check_encoding($v, 'UTF-8') ? $v : bin2hex($v);
		}

	/** A stored UTC date and time as a Unix time, or null. */
	private static function time(mixed $when): ?int
		{
		if (!is_string($when) || $when === '')
			{
			return null;
			}

		$t = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', substr($when, 0, 19), new \DateTimeZone('UTC'));

		return $t === false ? null : $t->getTimestamp();
		}

	/** Bytes as a person reads them. */
	public static function size(int $bytes): string
		{
		return match (true)
			{
			$bytes >= 1_000_000_000 => number_format($bytes / 1_000_000_000, 1) . ' GB',
			$bytes >= 1_000_000     => number_format($bytes / 1_000_000, 1) . ' MB',
			$bytes >= 1_000         => number_format($bytes / 1_000, 1) . ' KB',
			default                 => number_format($bytes) . ' bytes',
			};
		}

	private static function id(string $id): void
		{
		if (preg_match(ModuleManifest::MODULE_ID, $id) !== 1)
			{
			throw new \InvalidArgumentException('"' . $id . '" is not a module id.');
			}
		}
	}
