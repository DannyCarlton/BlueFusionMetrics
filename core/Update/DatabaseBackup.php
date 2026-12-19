<?php
declare(strict_types=1);

namespace Bfm\Core\Update;

/**
 * Writes the site's tables to a folder, in steps short enough for shared
 * hosting (UPD Part 3; UPD-Q4 A). DatabaseRestore reads them back.
 *
 *   backup.json        what this backup is and how far it got: the tables,
 *                      their rows, each file's SHA-256, and while it is being
 *                      written the last row taken
 *   0000-tables.sql.gz DROP and CREATE for every table
 *   0001-rows.sql.gz … the rows, about CHUNK bytes of SQL a file
 *
 * Plain SQL, so someone whose site is past helping itself can read the files
 * in, in order, with phpMyAdmin or the mysql program.
 *
 * NOTHING MAY CHANGE THE DATABASE WHILE THIS RUNS. The steps are separate
 * requests, so no transaction can hold one moment of it still: the updater
 * closes the site first (Part 4). Cut off at any point, the next step goes on
 * from the last whole file.
 *
 * Uses nothing of core's but OurTables and BackupFailed, and only PDO: the
 * restore must be able to run while core's files are being replaced, and the
 * two are kept alike.
 *
 * A step changes the connection's session settings and puts them back.
 */
final class DatabaseBackup
	{
	public const FORMAT = 1;
	public const STATE  = 'backup.json';

	/** SQL text in one file of rows, before it is compressed. */
	private const CHUNK = 2097152;

	/** Rows asked for at once, and bytes: whichever comes first. */
	private const ROWS  = 1000;
	private const BYTES = 2097152;

	/** A column that can hold more bytes than this is measured before its rows are asked for. */
	private const LONG = 4096;

	private const NUMBERS = ['tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'year'];
	private const BYTES_KINDS = ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob'];
	private const TEXT_KINDS  = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'json', 'enum', 'set', 'date', 'datetime', 'timestamp',
		'time', 'uuid', 'inet4', 'inet6'];

	/** @var array<string,mixed>|null */
	private ?array $state = null;

	public function __construct(private readonly \PDO $pdo, private readonly string $folder)
		{
		}

	/** The bytes the site's tables take now: the room a backup needs at the very most (it is compressed). */
	public function size(): int
		{
		$n = 0;

		foreach ($this->pdo->query('SELECT TABLE_NAME AS t, DATA_LENGTH AS b FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchAll(\PDO::FETCH_NUM) as [$t, $b])
			{
			$n += OurTables::isOurs((string) $t) ? (int) $b : 0;
			}

		return $n;
		}

	/**
	 * Starts a backup in the folder, which must be new or empty but for an
	 * .htaccess.
	 *
	 * @throws BackupFailed
	 */
	public function begin(string $version): void
		{
		if (!is_dir($this->folder) && !@mkdir($this->folder, 0700, true) && !is_dir($this->folder))
			{
			throw new BackupFailed('The folder for the backup could not be made.');
			}

		if (is_file($this->folder . '/' . self::STATE))
			{
			throw new BackupFailed('There is a backup in this folder already.');
			}

		$tables = [];

		foreach (OurTables::in($this->pdo) as $t)
			{
			$tables[] = ['name' => $t, 'rows' => 0];
			}

		if ($tables === [])
			{
			throw new BackupFailed('This database holds no tables of BlueFusionMetrics.');
			}

		$this->state = [
			'format'   => self::FORMAT,
			'id'       => bin2hex(random_bytes(16)),
			'version'  => $version,
			'begun'    => gmdate('Y-m-d\TH:i:s\Z'),
			'finished' => null,
			'server'   => (string) $this->pdo->query('SELECT VERSION()')->fetchColumn(),
			'tables'   => $tables,
			'files'    => [],
			'at'       => 0,
			'after'    => null,
			];
		$this->save();
		}

	/**
	 * Goes on for about $seconds; always at least one file further. True when
	 * the backup is whole.
	 *
	 * @throws BackupFailed
	 */
	public function step(int $seconds): bool
		{
		$s = $this->state();

		if ($s['finished'] !== null)
			{
			return true;
			}

		$until = microtime(true) + $seconds;

		return $this->settled(function () use ($until): bool
			{
			if ($this->state['files'] === [])
				{
				$this->writeTables();
				}

			// One file of rows always, however little time there is: a step that wrote nothing would never end.
			while ($this->state['at'] < count($this->state['tables']))
				{
				$this->writeRows($until);

				if (microtime(true) >= $until && $this->state['at'] < count($this->state['tables']))
					{
					return false;
					}
				}

			$this->state['finished'] = gmdate('Y-m-d\TH:i:s\Z');
			$this->save();

			return true;
			});
		}

	/** @return array{tables:int, of:int, rows:int, finished:bool} for the page that shows it running */
	public function progress(): array
		{
		$s = $this->state();

		return ['tables' => $s['at'], 'of' => count($s['tables']), 'rows' => array_sum(array_column($s['tables'], 'rows')), 'finished' => $s['finished'] !== null];
		}

	// ---------------------------------------------------------------- files

	private function writeTables(): void
		{
		$sql = '';

		foreach ($this->state['tables'] as ['name' => $t])
			{
			$make = (string) ($this->pdo->query('SHOW CREATE TABLE ' . self::name($t))->fetch(\PDO::FETCH_NUM)[1] ?? '');

			if (!str_starts_with($make, 'CREATE TABLE '))
				{
				throw new BackupFailed("The table {$t} could not be read.");
				}

			$sql .= 'DROP TABLE IF EXISTS ' . self::name($t) . ";\n" . $make . ";\n";
			}

		$none = 0;
		$this->file('0000-tables.sql.gz', static function (\Closure $put) use ($sql): void
			{
			$put($sql);
			}, $none);
		$this->save();
		}

	/** One more file of rows: from where the last one ended, until CHUNK bytes, the time or the last table is reached. */
	private function writeRows(float $until): void
		{
		$at     = $this->state['at'];
		$after  = $this->state['after'];
		$tables = $this->state['tables'];
		$rows   = 0;

		$this->file(sprintf('%04d-rows.sql.gz', count($this->state['files'])), function (\Closure $put) use (&$at, &$after, &$tables, &$rows, $until): void
			{
			$written = 0;

			while ($at < count($tables))
				{
				$got = $this->batch($tables[$at]['name'], $after, $put, $written);

				$tables[$at]['rows'] += $got['rows'];
				$rows                += $got['rows'];
				$after                = $got['after'];

				if ($after === null)
					{
					$at++;
					}

				if ($written >= self::CHUNK || ($rows > 0 && microtime(true) >= $until))
					{
					return;
					}
				}
			}, $rows);

		$this->state['at']     = $at;
		$this->state['after']  = $after;
		$this->state['tables'] = $tables;
		$this->save();
		}

	/**
	 * The next rows of one table, written as INSERTs.
	 *
	 * @param ?list<string> $after the last row's key, as SQL values; null for the table's start
	 * @return array{rows:int, after:?list<string>} after is null when the table has no more
	 */
	private function batch(string $table, ?array $after, \Closure $put, int &$written): array
		{
		$c     = $this->columns($table);
		$where = $after === null ? '' : ' WHERE ' . self::past($c['key'], $after);
		$order = $c['key'] === [] ? '' : ' ORDER BY ' . implode(', ', $c['key']);
		$limit = self::ROWS;

		// How many rows come to about BYTES: asked first when the table can hold long ones, so one request never holds them all.
		if ($c['long'] !== [] && $c['key'] !== [])
			{
			$n   = 0;
			$sum = 0;

			foreach ($this->pdo->query('SELECT ' . implode(' + ', array_map(static fn (string $l): string => "COALESCE(LENGTH({$l}), 0)", $c['long']))
				. ' FROM ' . self::name($table) . $where . $order . ' LIMIT ' . self::ROWS)->fetchAll(\PDO::FETCH_COLUMN) as $bytes)
				{
				$sum += (int) $bytes;

				if ($n > 0 && $sum > self::BYTES)
					{
					break;
					}

				$n++;
				}

			$limit = max(1, $n);
			}

		// Without a key there is no "after": the whole table at once.
		$got  = $this->pdo->query('SELECT ' . implode(', ', array_merge($c['select'], $c['key'])) . ' FROM ' . self::name($table) . $where . $order
			. ($c['key'] === [] ? '' : ' LIMIT ' . $limit))->fetchAll(\PDO::FETCH_NUM);
		$head = 'INSERT INTO ' . self::name($table) . ' (' . implode(', ', $c['into']) . ') VALUES ';
		$line = '';
		$last = null;
		$wide = count($c['select']);

		foreach ($got as $row)
			{
			$v = [];

			for ($i = 0; $i < $wide; $i++)
				{
				$v[] = $this->literal($row[$i], $c['kinds'][$i]);
				}

			$one = '(' . implode(',', $v) . ')';

			if (strlen($one) + strlen($head) + 16 > $c['most'])
				{
				throw new BackupFailed("A row of the table {$table} is too long for the database to take back (its max_allowed_packet setting).");
				}

			if ($line !== '' && strlen($line) + strlen($one) + 8 > min($c['most'], 1048576))
				{
				$put($line . ";\n");
				$written += strlen($line) + 2;
				$line     = '';
				}

			$line .= $line === '' ? $head . $one : ',' . $one;
			$last  = $row;
			}

		if ($line !== '')
			{
			$put($line . ";\n");
			$written += strlen($line) + 2;
			}

		$more = $c['key'] !== [] && count($got) >= $limit;

		return ['rows' => count($got), 'after' => !$more ? null
			: array_map($this->literal(...), array_slice($last, $wide), $c['keyKinds'])];
		}

	/** @var array<string,array{select:list<string>,into:list<string>,kinds:list<string>,long:list<string>,key:list<string>,keyKinds:list<string>,most:int}> */
	private array $columns = [];

	/** @return array{select:list<string>,into:list<string>,kinds:list<string>,long:list<string>,key:list<string>,keyKinds:list<string>,most:int} */
	private function columns(string $table): array
		{
		if (isset($this->columns[$table]))
			{
			return $this->columns[$table];
			}

		$s = $this->pdo->prepare('SELECT COLUMN_NAME, DATA_TYPE, GENERATION_EXPRESSION, CHARACTER_OCTET_LENGTH FROM information_schema.COLUMNS'
			. ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t ORDER BY ORDINAL_POSITION');
		$s->execute(['t' => $table]);
		$out  = ['select' => [], 'into' => [], 'kinds' => [], 'long' => [], 'key' => [], 'keyKinds' => []];
		$kind = [];

		foreach ($s->fetchAll(\PDO::FETCH_NUM) as [$name, $type, $made, $room])
			{
			$type        = strtolower((string) $type);
			$kind[$name] = match (true)
				{
				in_array($type, self::NUMBERS, true)           => 'number',
				in_array($type, ['float', 'double', 'bit'], true) => $type,
				in_array($type, self::BYTES_KINDS, true)       => 'bytes',
				in_array($type, self::TEXT_KINDS, true)        => 'text',
				default => throw new BackupFailed("The table {$table} has a kind of column the backup does not know ({$type})."),
				};

			if ((float) $room > self::LONG)
				{
				$out['long'][] = self::name((string) $name);
				}

			if ((string) $made !== '')
				{
				continue;        // the database works it out again
				}

			$out['into'][]   = self::name((string) $name);
			$out['select'][] = self::asked((string) $name, $type);
			$out['kinds'][]  = $kind[$name];
			$kind[$name]     = $type === 'enum' || $type === 'set' ? 'number' : $kind[$name];
			}

		$s = $this->pdo->prepare("SELECT s.COLUMN_NAME, c.DATA_TYPE FROM information_schema.STATISTICS s JOIN information_schema.COLUMNS c"
			. ' ON c.TABLE_SCHEMA = s.TABLE_SCHEMA AND c.TABLE_NAME = s.TABLE_NAME AND c.COLUMN_NAME = s.COLUMN_NAME'
			. " WHERE s.TABLE_SCHEMA = DATABASE() AND s.TABLE_NAME = :t AND s.INDEX_NAME = 'PRIMARY' ORDER BY s.SEQ_IN_INDEX");
		$s->execute(['t' => $table]);

		foreach ($s->fetchAll(\PDO::FETCH_NUM) as [$name, $type])
			{
			// An enum sorts by its number and compares by its word: the number for both.
			$out['key'][]      = in_array(strtolower((string) $type), ['enum', 'set'], true) ? '(' . self::name((string) $name) . ' + 0)' : self::asked((string) $name, strtolower((string) $type));
			$out['keyKinds'][] = $kind[$name];
			}

		// Room for the packet's own head.
		$out['most'] = max(65536, (int) $this->pdo->query('SELECT @@max_allowed_packet')->fetchColumn() - 4096);

		return $this->columns[$table] = $out;
		}

	/** A column as it is asked for: a float as a double, or it would come back rounded to six figures. */
	private static function asked(string $name, string $type): string
		{
		return match ($type)
			{
			'float', 'bit' => '(' . self::name($name) . ' + ' . ($type === 'float' ? '0E0' : '0') . ')',
			default        => self::name($name),
			};
		}

	/** The rows after this key: a > 1 OR (a = 1 AND b > 2), which the database answers from its index. */
	private static function past(array $key, array $after): string
		{
		$or = [];

		foreach ($key as $i => $k)
			{
			$and = [];

			for ($j = 0; $j < $i; $j++)
				{
				$and[] = "{$key[$j]} = {$after[$j]}";
				}

			$and[] = "{$k} > {$after[$i]}";
			$or[]  = '(' . implode(' AND ', $and) . ')';
			}

		return implode(' OR ', $or);
		}

	private function literal(mixed $v, string $kind): string
		{
		if ($v === null)
			{
			return 'NULL';
			}

		switch ($kind)
			{
			case 'number':
			case 'bit':
				return (string) $v;
			case 'float':
			case 'double':
				return is_float($v) ? var_export($v, true) : (string) $v;        // var_export: every figure it has
			case 'bytes':
				return $v === '' ? "''" : '0x' . bin2hex((string) $v);
			default:
				return $this->pdo->quote((string) $v);
			}
		}

	private static function name(string $n): string
		{
		return '`' . str_replace('`', '``', $n) . '`';
		}

	/**
	 * One compressed file, written beside and renamed once its bytes on the
	 * disk are the ones that were meant.
	 *
	 * @param \Closure(\Closure(string):void):void $fill
	 */
	private function file(string $name, \Closure $fill, int &$rows): void
		{
		$path = $this->folder . '/' . $name;
		$out  = @fopen($path . '.part', 'wb');

		if ($out === false)
			{
			throw new BackupFailed('The backup could not be written: its folder cannot be written to.');
			}

		@chmod($path . '.part', 0600);
		$gz    = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 5]);
		$hash  = hash_init('sha256');
		$store = static function (string $bytes) use ($out, $hash): void
			{
			if ($bytes !== '' && @fwrite($out, $bytes) !== strlen($bytes))
				{
				throw new BackupFailed('The backup could not be written: the disk is full, or the space this site may use is.');
				}

			hash_update($hash, $bytes);
			};

		try
			{
			$put = static function (string $sql) use ($gz, $store): void
				{
				$store((string) deflate_add($gz, $sql, ZLIB_NO_FLUSH));
				};
			$put("-- BlueFusionMetrics {$this->state['version']}, {$name}. Read the files in by number.\n"
				. "SET NAMES utf8mb4;\nSET time_zone = '+00:00';\nSET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\nSET foreign_key_checks = 0;\nSET check_constraint_checks = 0;\n");
			$fill($put);
			$store((string) deflate_add($gz, '', ZLIB_FINISH));

			if (!fflush($out) || !fclose($out))
				{
				throw new BackupFailed('The backup could not be written: the disk is full, or the space this site may use is.');
				}

			$out = null;
			$sha = hash_final($hash);

			if (hash_file('sha256', $path . '.part') !== $sha || !@rename($path . '.part', $path))
				{
				throw new BackupFailed('The backup was not written as it should be: what is on the disk is not what was sent to it.');
				}
			}
		catch (\Throwable $e)
			{
			if ($out !== null)
				{
				@fclose($out);
				}

			@unlink($path . '.part');

			throw $e;
			}

		$this->state['files'][] = ['name' => $name, 'sha256' => $sha, 'bytes' => (int) filesize($path), 'rows' => $rows];
		}

	// ---------------------------------------------------------------- state

	/** @return array<string,mixed> */
	private function state(): array
		{
		return $this->state ??= self::readState($this->folder);
		}

	/**
	 * @return array<string,mixed>
	 * @throws BackupFailed
	 */
	public static function readState(string $folder): array
		{
		$s = json_decode((string) @file_get_contents($folder . '/' . self::STATE), true);

		if (!is_array($s) || ($s['format'] ?? null) !== self::FORMAT || !is_array($s['tables'] ?? null) || !is_array($s['files'] ?? null) || !is_string($s['id'] ?? null))
			{
			throw new BackupFailed('There is no backup in this folder, or its backup.json cannot be read.');
			}

		return $s;
		}

	private function save(): void
		{
		$text = json_encode($this->state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
		$path = $this->folder . '/' . self::STATE;

		if (@file_put_contents($path . '.part', $text) !== strlen($text) || !@rename($path . '.part', $path))
			{
			throw new BackupFailed('The backup could not be written: the disk is full, or its folder cannot be written to.');
			}

		@chmod($path, 0600);
		}

	/** Runs $do with the session settings a backup needs, one step at a time on the whole server, and puts them back. */
	private function settled(\Closure $do): bool
		{
		$lock = "CONCAT('bfm_update_', LEFT(SHA1(DATABASE()), 24))";

		// Ten seconds: a step that was cut off leaves its lock until the server notices.
		if ((int) $this->pdo->query("SELECT GET_LOCK({$lock}, 10)")->fetchColumn() !== 1)
			{
			throw new BackupFailed('A step of this is running already. Wait a moment and try again.');
			}

		$was = $this->pdo->query('SELECT @@SESSION.sql_mode, @@SESSION.time_zone, @@SESSION.sql_quote_show_create')->fetch(\PDO::FETCH_NUM);

		try
			{
			$this->pdo->exec("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO', time_zone = '+00:00', sql_quote_show_create = 1");

			return $do();
			}
		catch (\PDOException $e)
			{
			throw new BackupFailed('The database stopped the backup: ' . $e->getMessage(), 0, $e);
			}
		finally
			{
			try
				{
				$this->pdo->exec('SET SESSION sql_mode = ' . $this->pdo->quote((string) $was[0]) . ', time_zone = ' . $this->pdo->quote((string) $was[1]) . ', sql_quote_show_create = ' . (int) $was[2]);
				}
			catch (\PDOException)
				{
				// The connection is gone, and its settings with it.
				}

			try
				{
				$this->pdo->query("SELECT RELEASE_LOCK({$lock})")->fetchColumn();
				}
			catch (\PDOException)
				{
				// And its lock.
				}
			}
		}
	}
