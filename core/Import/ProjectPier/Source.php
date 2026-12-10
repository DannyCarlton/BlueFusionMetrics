<?php
declare(strict_types=1);

namespace Bfm\Core\Import\ProjectPier;

use PDO;

/**
 * A ProjectPier database, read and never written (E1 Part 2, Q1 A, Q15 A).
 *
 * Opened with its own PDO connection, never the site's. Every table name
 * carries the prefix given; the tables and columns are found first, and a
 * column is read only if it is there (an older 0.8.x database lacks some:
 * those read as empty and are listed in the report). What this reader
 * cannot use is refused with a plain SourceRefused, before anything else.
 *
 * Text. The connection reads bytes as stored (SET NAMES binary), so a utf8
 * table and a latin1 table holding UTF-8 bytes (as PHP's old mysql_*
 * functions wrote them) both come back as UTF-8. A value that is not UTF-8
 * is read as Windows-1252 if its column is latin1, else its bad bytes are
 * replaced with U+FFFD; either way it is noted (textNotes()) for the report.
 *
 * Versions (Q15 A): 0.8.6 keeps people's names, companies and time zones in
 * users; 0.8.8 and later (0.9.0-dev) moved them to contacts. Anything with
 * neither is refused.
 *
 * Only ProjectPier's schema was read to write this (AGPL); no code is used.
 */
final class Source
	{
	/** The plugins' tables: a missing one means the plugin was not installed. */
	public const PLUGIN_TABLES = [
		'project_files', 'project_file_revisions', 'project_folders', 'project_times', 'reminders', 'wiki_pages',
		'wiki_revisions', 'project_links', 'project_categories', 'project_tickets', 'project_ticket_changes',
		'project_ticket_subscriptions', 'project_forms', 'tags',
		];

	/**
	 * The columns the reader cannot do without, by table. A core table here
	 * must exist; a plugin table need not, but if it does it must have these.
	 * Every other column is optional (read as empty when missing).
	 */
	private const REQUIRED = [
		'users'              => ['id', 'username', 'email', 'is_admin'],
		'companies'          => ['id', 'client_of_id', 'name'],
		'config_options'     => ['name', 'value'],
		'projects'           => ['id', 'name', 'description', 'completed_on', 'created_on'],
		'project_users'      => ['project_id', 'user_id'],
		'project_milestones' => ['id', 'project_id', 'name', 'due_date', 'is_private', 'completed_on', 'created_on'],
		'project_task_lists' => ['id', 'project_id', 'milestone_id', 'name', 'is_private', 'completed_on'],
		'project_tasks'      => ['id', 'task_list_id', 'text', 'completed_on', 'created_on'],
		'project_messages'   => ['id', 'project_id', 'milestone_id', 'title', 'text', 'is_private', 'created_on'],
		'comments'           => ['id', 'rel_object_id', 'rel_object_manager', 'text', 'is_private', 'created_on', 'created_by_id'],
		// plugins
		'project_files'          => ['id', 'project_id', 'folder_id', 'filename', 'is_private'],
		'project_file_revisions' => ['id', 'file_id', 'repository_id', 'revision_number', 'created_on'],
		'project_folders'        => ['id', 'project_id', 'name'],
		'project_tickets'        => ['id', 'project_id', 'summary', 'is_private', 'created_on'],
		'project_ticket_changes' => ['id', 'ticket_id', 'type', 'from_data', 'to_data', 'created_on'],
		'wiki_pages'             => ['id', 'project_id'],
		'wiki_revisions'         => ['id', 'page_id', 'name', 'content', 'created_on'],
		'project_links'          => ['id', 'project_id', 'title', 'url'],
		'tags'                   => ['id', 'project_id', 'tag', 'rel_object_id', 'rel_object_manager'],
		];

	private const CORE_TABLES = ['users', 'companies', 'config_options', 'projects', 'project_users', 'project_milestones',
		'project_task_lists', 'project_tasks', 'project_messages', 'comments'];

	/** @var array<string, array<string, array{type:string, charset:?string}>> table (no prefix) => column => facts */
	private array $columns = [];

	/** @var array<string, string> table => its default character set */
	private array $tableCharsets = [];

	/** @var list<array{table:string, id:string, column:string, done:string}> */
	private array $textNotes = [];

	/** @var ?array<string, list<string>> file name => paths, built once */
	private ?array $uploadIndex = null;

	private string $version;

	private string $storage;

	private function __construct(
		private readonly PDO $pdo,
		private readonly string $prefix,
		private readonly ?string $uploadDir,
		private readonly array $identity,
	)
		{
		}

	/**
	 * Connects and reads the schema.
	 *
	 * @param array{host?:string, port?:int|string, database?:string, user?:string, password?:string, prefix?:string, upload?:?string} $s
	 * @throws SourceRefused
	 */
	public static function open(array $s): self
		{
		$host   = trim((string) ($s['host'] ?? '127.0.0.1'));
		$port   = (int) ($s['port'] ?? 3306);
		$name   = trim((string) ($s['database'] ?? ''));
		$prefix = (string) ($s['prefix'] ?? '');
		$upload = isset($s['upload']) && trim((string) $s['upload']) !== '' ? rtrim(trim((string) $s['upload']), '/\\') : null;

		if ($name === '')
			{
			throw new SourceRefused('No ProjectPier database named (database=).');
			}

		if (preg_match('/\A[A-Za-z0-9_]{0,40}\z/', $prefix) !== 1)
			{
			throw new SourceRefused('The table prefix may hold only letters, digits and _ (prefix=' . $prefix . ').');
			}

		try
			{
			$pdo = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $name, (string) ($s['user'] ?? ''), (string) ($s['password'] ?? ''), [
				PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
				PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
				PDO::ATTR_TIMEOUT            => 15,
				]);
			}
		catch (\PDOException $e)
			{
			throw new SourceRefused('Cannot connect to the ProjectPier database ' . $name . ' on ' . $host . ':' . $port . ': ' . $e->getMessage());
			}

		return self::fromPdo($pdo, $prefix, $upload, ['host' => $host, 'port' => $port, 'database' => $name, 'prefix' => $prefix]);
		}

	/**
	 * Reads the schema through a connection already made (the self-test's).
	 * The connection is switched to reading bytes as stored.
	 *
	 * @param array{host:string, port:int, database:string, prefix:string} $identity
	 * @throws SourceRefused
	 */
	public static function fromPdo(PDO $pdo, string $prefix, ?string $uploadDir, array $identity): self
		{
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
		$pdo->exec('SET NAMES binary');

		$src = new self($pdo, $prefix, $uploadDir, $identity);
		$src->readSchema();

		return $src;
		}

	/** @return array{host:string, port:int, database:string, prefix:string} */
	public function identity(): array
		{
		return $this->identity;
		}

	public function prefix(): string
		{
		return $this->prefix;
		}

	/** '0.8.6' (people in users) or '0.8.8' (people in contacts; 0.8.8 to 0.9.0-dev). */
	public function version(): string
		{
		return $this->version;
		}

	/** 'fs' (files in the upload folder) or 'mysql' (files in file_repo). */
	public function storage(): string
		{
		return $this->storage;
		}

	public function uploadDir(): ?string
		{
		return $this->uploadDir;
		}

	public function has(string $table): bool
		{
		return isset($this->columns[$table]);
		}

	public function hasColumn(string $table, string $column): bool
		{
		return isset($this->columns[$table][$column]);
		}

	/** @return list<string> the tables found (no prefix), in name order */
	public function tables(): array
		{
		$t = array_keys($this->columns);
		sort($t);

		return $t;
		}

	/** @return array<string, string> table => character set, for the tables found */
	public function tableCharsets(): array
		{
		return $this->tableCharsets;
		}

	/**
	 * The columns a ProjectPier 0.9.0-dev table has that this one lacks
	 * (read as empty), for the report. Only for columns the importer reads.
	 *
	 * @return list<string> "table.column"
	 */
	public function missingColumns(): array
		{
		$out = [];

		foreach (self::OPTIONAL as $table => $cols)
			{
			if (!$this->has($table))
				{
				continue;
				}

			foreach ($cols as $c)
				{
				if (!$this->hasColumn($table, $c))
					{
					$out[] = $table . '.' . $c;
					}
				}
			}

		return $out;
		}

	/** Optional columns the importer reads, by table (missingColumns()). */
	private const OPTIONAL = [
		'users'              => ['created_on', 'last_login'],
		'projects'           => ['parent_id', 'priority', 'show_description_in_overview', 'completed_by_id', 'created_by_id'],
		'project_milestones' => ['description', 'goal', 'assigned_to_user_id', 'completed_by_id', 'created_by_id'],
		'project_task_lists' => ['description', 'priority', 'score', 'start_date', 'due_date', 'completed_by_id', 'created_on', 'created_by_id', 'order'],
		'project_tasks'      => ['start_date', 'due_date', 'assigned_to_user_id', 'completed_by_id', 'created_by_id', 'order'],
		'project_messages'   => ['additional_text', 'is_important', 'comments_enabled', 'created_by_id'],
		'comments'           => ['is_anonymous', 'author_name'],
		'project_folders'    => ['parent_id'],
		'project_tickets'    => ['milestone_id', 'category_id', 'assigned_to_user_id', 'type', 'description', 'priority', 'state', 'due_date', 'closed_on', 'created_by_id'],
		];

	/**
	 * Every row of a table (decoded), in id order where it has an id. A
	 * table that is not there gives none.
	 *
	 * @return list<array<string, ?string>>
	 */
	public function rows(string $table): array
		{
		$out = [];
		$this->each($table, static function (array $r) use (&$out): void
			{
			$out[] = $r;
			});

		return $out;
		}

	/**
	 * Calls $fn with each row of a table (decoded), one at a time, for the
	 * tables too big to hold (the log). BLOB columns are never selected.
	 *
	 * @param callable(array<string, ?string>):void $fn
	 */
	public function each(string $table, callable $fn): void
		{
		if (!$this->has($table))
			{
			return;
			}

		$cols  = [];
		$order = isset($this->columns[$table]['id']) ? ' ORDER BY `id`' : '';

		foreach ($this->columns[$table] as $c => $facts)
			{
			if (!str_contains($facts['type'], 'blob') && $facts['type'] !== 'binary' && $facts['type'] !== 'varbinary')
				{
				$cols[] = '`' . $c . '`';
				}
			}

		$st = $this->pdo->query('SELECT ' . implode(', ', $cols) . ' FROM `' . $this->prefix . $table . '`' . $order);

		while (($r = $st->fetch(PDO::FETCH_ASSOC)) !== false)
			{
			$id = isset($r['id']) ? (string) $r['id'] : '';

			foreach ($r as $c => $v)
				{
				if ($v !== null && $this->columns[$table][$c]['charset'] !== null)
					{
					$r[$c] = $this->text((string) $v, $this->columns[$table][$c]['charset'], $table, $id, $c);
					}
				}

			$fn($r);
			}
		}

	public function count(string $table): int
		{
		return $this->has($table) ? (int) $this->pdo->query('SELECT COUNT(*) FROM `' . $this->prefix . $table . '`')->fetchColumn() : 0;
		}

	/**
	 * Rows and the highest id of every table found: what --import compares
	 * with the check's to know the database has not changed since.
	 *
	 * @return array<string, array{0:int, 1:?string}>
	 */
	public function fingerprint(): array
		{
		$out = [];

		foreach ($this->tables() as $t)
			{
			$max     = isset($this->columns[$t]['id']) ? ', MAX(`id`)' : ', NULL';
			$r       = $this->pdo->query('SELECT COUNT(*)' . $max . ' FROM `' . $this->prefix . $t . '`')->fetch(PDO::FETCH_NUM);
			$out[$t] = [(int) $r[0], $r[1] === null ? null : (string) $r[1]];
			}

		return $out;
		}

	/** @return list<array{table:string, id:string, column:string, done:string}> */
	public function textNotes(): array
		{
		return $this->textNotes;
		}

	/**
	 * Where each stored file's bytes are and how many there are, without
	 * reading them: for "mysql" from file_repo's pieces, for "fs" from the
	 * upload folder (a file is found by its name anywhere under it).
	 *
	 * @return array<string, array{bytes:int, pieces:int, gaps:bool, path:?string, also:int}> repository id => facts
	 */
	public function storedFiles(): array
		{
		$out = [];

		if ($this->storage === 'mysql')
			{
			if (!$this->has('file_repo'))
				{
				return [];
				}

			// 0.8.8 on keeps a file in pieces numbered by seq; 0.8.6 keeps
			// it whole in one row (id, content, order; seen 12-05 on a real
			// 0.8.6 database), counted as one piece.
			$seq = $this->hasColumn('file_repo', 'seq') ? '`seq`' : '0';
			$st  = $this->pdo->query('SELECT `id`, COUNT(*) AS n, SUM(LENGTH(`content`)) AS b, MIN(' . $seq . ') AS lo, MAX(' . $seq . ') AS hi FROM `'
				. $this->prefix . 'file_repo` GROUP BY `id`');

			while (($r = $st->fetch(PDO::FETCH_ASSOC)) !== false)
				{
				$n = (int) $r['n'];
				$out[(string) $r['id']] = ['bytes' => (int) $r['b'], 'pieces' => $n, 'gaps' => (int) $r['lo'] !== 0 || (int) $r['hi'] !== $n - 1, 'path' => null, 'also' => 0];
				}

			return $out;
			}

		foreach ($this->uploadIndex() as $name => $paths)
			{
			$out[$name] = ['bytes' => (int) filesize($paths[0]), 'pieces' => 1, 'gaps' => false, 'path' => $paths[0], 'also' => count($paths) - 1];
			}

		return $out;
		}

	/**
	 * One stored file's bytes (null if it is not there): file_repo's pieces
	 * put together in seq order (0.8.6: its one row), or the file found
	 * under the upload folder.
	 */
	public function content(string $repositoryId): ?string
		{
		// A wiki revision (E1 Part 7): its text, kept in wiki_revisions, is
		// the content of a Markdown file. ProjectPier's repository ids are
		// hex, never "wiki:<id>".
		if (preg_match('/\Awiki:([0-9]+)\z/', $repositoryId, $m) === 1)
			{
			return $this->wikiContent((int) $m[1]);
			}

		if ($this->storage === 'mysql')
			{
			if (!$this->has('file_repo'))
				{
				return null;
				}

			$st = $this->pdo->prepare('SELECT `content` FROM `' . $this->prefix . 'file_repo` WHERE `id` = ?'
				. ($this->hasColumn('file_repo', 'seq') ? ' ORDER BY `seq`' : ''));
			$st->execute([$repositoryId]);
			$parts = $st->fetchAll(PDO::FETCH_COLUMN);

			return $parts === [] ? null : implode('', $parts);
			}

		$paths = $this->uploadIndex()[$repositoryId] ?? null;

		if ($paths === null)
			{
			return null;
			}

		$b = file_get_contents($paths[0]);

		return $b === false ? null : $b;
		}

	/**
	 * One wiki revision's text, decoded as rows() decodes it (null if the
	 * row or the table is not there). Its notes on text that was not UTF-8
	 * were made when rows() read it.
	 */
	private function wikiContent(int $revisionId): ?string
		{
		if (!$this->hasColumn('wiki_revisions', 'content'))
			{
			return null;
			}

		$st = $this->pdo->prepare('SELECT `content` FROM `' . $this->prefix . 'wiki_revisions` WHERE `id` = ?');
		$st->execute([$revisionId]);
		$v = $st->fetchColumn();

		if ($v === false)
			{
			return null;
			}

		$charset = $this->columns['wiki_revisions']['content']['charset'];

		return $v === null ? '' : ($charset === null ? (string) $v : $this->decode((string) $v, $charset));
		}

	// ----------------------------------------------------------------- inside

	/** @throws SourceRefused */
	private function readSchema(): void
		{
		$like = str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $this->prefix) . '%';
		$st   = $this->pdo->prepare('SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, CHARACTER_SET_NAME FROM information_schema.COLUMNS'
			. ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ? ORDER BY TABLE_NAME, ORDINAL_POSITION');
		$st->execute([$like]);
		$len = strlen($this->prefix);

		foreach ($st->fetchAll(PDO::FETCH_NUM) as [$t, $c, $type, $cs])
			{
			$name = substr((string) $t, $len);

			if ($name === '')
				{
				continue;
				}

			$this->columns[$name][(string) $c] = ['type' => strtolower((string) $type), 'charset' => $cs === null ? null : strtolower((string) $cs)];
			}

		$st = $this->pdo->prepare('SELECT TABLE_NAME, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ?');
		$st->execute([$like]);

		foreach ($st->fetchAll(PDO::FETCH_NUM) as [$t, $coll])
			{
			$name = substr((string) $t, $len);

			if (isset($this->columns[$name]))
				{
				$this->tableCharsets[$name] = strtolower((string) strtok((string) $coll, '_'));
				}
			}

		if (!$this->has('users') || !$this->has('projects'))
			{
			throw new SourceRefused('No ProjectPier tables with the prefix "' . $this->prefix . '" in ' . $this->identity['database'] . '.'
				. $this->otherPrefixes());
			}

		$missing = [];

		foreach (self::REQUIRED as $table => $cols)
			{
			if (!$this->has($table))
				{
				if (in_array($table, self::CORE_TABLES, true))
					{
					$missing[] = 'the table ' . $this->prefix . $table;
					}

				continue;
				}

			foreach ($cols as $c)
				{
				if (!$this->hasColumn($table, $c))
					{
					$missing[] = $this->prefix . $table . '.' . $c;
					}
				}
			}

		if ($missing !== [])
			{
			throw new SourceRefused('This is not a ProjectPier database this importer reads (0.8.6 to 0.9.0-dev): it lacks '
				. implode(', ', $missing) . '.');
			}

		if ($this->has('contacts') && $this->hasColumn('contacts', 'user_id'))
			{
			$this->version = '0.8.8';
			}
		elseif ($this->hasColumn('users', 'display_name'))
			{
			$this->version = '0.8.6';
			}
		else
			{
			throw new SourceRefused('People\'s names are in neither ' . $this->prefix . 'contacts nor ' . $this->prefix
				. 'users: not a ProjectPier version this importer reads (0.8.6 to 0.9.0-dev).');
			}

		if (!$this->has('project_user_permissions') && $this->permissionColumns() === [])
			{
			throw new SourceRefused('Neither ' . $this->prefix . 'project_user_permissions nor permission columns (can_...) in '
				. $this->prefix . 'project_users: who may do what in each project cannot be read.');
			}

		$st = $this->pdo->prepare('SELECT `value` FROM `' . $this->prefix . "config_options` WHERE `name` = 'file_storage_adapter'");
		$st->execute();
		$adapter = $st->fetchColumn();
		$adapter = $adapter === false ? 'fs' : strtolower(trim((string) $adapter));

		if ($adapter !== 'fs' && $adapter !== 'mysql')
			{
			throw new SourceRefused('The file storage setting (file_storage_adapter) is "' . $adapter . '"; this importer reads "fs" and "mysql".');
			}

		$this->storage = $adapter;

		if ($adapter === 'fs' && $this->count('project_file_revisions') > 0)
			{
			if ($this->uploadDir === null)
				{
				throw new SourceRefused('This ProjectPier site keeps its files on disk ("fs" storage): give a copy of its upload folder (upload=).');
				}

			if (!is_dir($this->uploadDir) || !is_readable($this->uploadDir))
				{
				throw new SourceRefused('The upload folder ' . $this->uploadDir . ' is not there or cannot be read.');
				}
			}
		}

	/**
	 * The permission columns of an older project_users (can_manage_messages
	 * and the like), if it has them: column => [source, permission].
	 *
	 * @return array<string, array{0:string, 1:string}>
	 */
	public function permissionColumns(): array
		{
		$out = [];

		foreach (array_keys($this->columns['project_users'] ?? []) as $c)
			{
			if (preg_match('/\Acan_(manage|upload|assign_to|access|change)_?(.*)\z/', $c, $m) === 1)
				{
				$out[$c] = [$m[2] === '' ? 'project' : $m[2], $m[1]];
				}
			}

		return $out;
		}

	private function otherPrefixes(): string
		{
		$found = [];

		foreach ($this->pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '%project\\_milestones'")
			->fetchAll(PDO::FETCH_COLUMN) as $t)
			{
			$found[] = '"' . substr((string) $t, 0, -strlen('project_milestones')) . '"';
			}

		return $found === [] ? ' No ProjectPier tables are in it at all.' : ' Prefixes found there: ' . implode(', ', $found) . '.';
		}

	private function text(string $raw, string $charset, string $table, string $id, string $column): string
		{
		if (!mb_check_encoding($raw, 'UTF-8'))
			{
			$this->textNotes[] = ['table' => $table, 'id' => $id, 'column' => $column, 'done' => $charset === 'latin1'
				? 'not UTF-8: read as Windows-1252 (latin1)' : 'not UTF-8: its bad bytes replaced with the replacement mark'];
			}

		return $this->decode($raw, $charset);
		}

	/** text() without its note. */
	private function decode(string $raw, string $charset): string
		{
		if (mb_check_encoding($raw, 'UTF-8'))
			{
			return $raw;
			}

		if ($charset === 'latin1')
			{
			return (string) mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
			}

		$was = mb_substitute_character();
		mb_substitute_character(0xFFFD);
		$out = mb_scrub($raw, 'UTF-8');
		mb_substitute_character($was);

		return $out;
		}

	/** @return array<string, list<string>> */
	private function uploadIndex(): array
		{
		if ($this->uploadIndex !== null)
			{
			return $this->uploadIndex;
			}

		$this->uploadIndex = [];

		if ($this->uploadDir === null || !is_dir($this->uploadDir))
			{
			return [];
			}

		$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->uploadDir, \FilesystemIterator::SKIP_DOTS));

		foreach ($it as $f)
			{
			if ($f->isFile())
				{
				$this->uploadIndex[$f->getFilename()][] = $f->getPathname();
				}
			}

		foreach ($this->uploadIndex as &$paths)
			{
			sort($paths);
			}

		unset($paths);

		return $this->uploadIndex;
		}
	}
