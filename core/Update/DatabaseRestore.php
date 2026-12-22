<?php
declare(strict_types=1);

namespace Bfm\Core\Update;

/**
 * Puts a DatabaseBackup back, in steps (UPD Part 3; UPD-Q4 A).
 *
 *   1 check   every file is there and is the one that was written. Until
 *             this has passed, nothing is changed.
 *   2 drop    the site's tables (OurTables and no others), the ones the newer
 *             version made too. All first, then made again: a newer version
 *             may have moved a key's name from one table to another.
 *   3 make    the tables as they were
 *   4 rows    one file at a time, each in one transaction
 *   5 count   every table holds the rows it held
 *
 * How far it got is kept in the database, in OurTables::PROGRESS, and for
 * the rows in the same transaction as the rows themselves: cut off at any
 * moment, the next step neither misses a row nor adds one twice. The table
 * goes at the end.
 *
 * Nothing else may use the database meanwhile, and from the first drop to
 * the last count the site has no whole database: the updater keeps it closed
 * until done (Part 4).
 *
 * Uses nothing of core's but OurTables, BackupFailed and
 * DatabaseBackup::readState(), and only PDO.
 */
final class DatabaseRestore
	{
	private const PROGRESS = OurTables::PROGRESS;

	/** @var array<string,mixed>|null */
	private ?array $backup = null;

	/** @var ?list<string> the modules the site has, asked once a request (the list of modules is dropped last) */
	private ?array $modules = null;

	/** @param list<string> $alsoDrop tables of the newer version's own, by its OurTables::CORE (that version's names may not be in this one's list) */
	public function __construct(private readonly \PDO $pdo, private readonly string $folder, private readonly array $alsoDrop = [])
		{
		}

	/**
	 * Goes on for about $seconds; always at least one thing further. True
	 * when everything is back.
	 *
	 * @throws BackupFailed
	 */
	public function step(int $seconds): bool
		{
		$b = $this->backup ??= DatabaseBackup::readState($this->folder);

		if (($b['finished'] ?? null) === null)
			{
			throw new BackupFailed('This backup was never finished, so it cannot be put back.');
			}

		$until = microtime(true) + $seconds;

		return $this->settled(function () use ($b, $until): bool
			{
			[$phase, $n] = $this->reached($b['id']) ?? $this->start($b);

			while (true)
				{
				[$phase, $n] = match ($phase)
					{
					'drop'  => $this->drop($b, $n),
					'make'  => $this->make($b, $n),
					'rows'  => $this->rows($b, $n),
					'count' => $this->count($b),
					default => throw new BackupFailed('The restore lost its place (' . $phase . ').'),
					};

				if ($phase === 'done')
					{
					return true;
					}

				if (microtime(true) >= $until)
					{
					return false;
					}
				}
			});
		}

	/** @return array{phase:string, done:int, of:int}|null for the page that shows it running, over all its phases; null before it has begun, or once it is done */
	public function progress(): ?array
		{
		$b  = $this->backup ??= DatabaseBackup::readState($this->folder);
		$at = $this->reached($b['id']);

		if ($at === null)
			{
			return null;
			}

		// Every table dropped, every table made, every file of rows. A newer version may have tables the backup has not.
		$t = count($b['tables']);
		$f = count($b['files']) - 1;

		return ['phase' => $at[0], 'done' => match ($at[0])
			{
			'drop'  => min($at[1], $t),
			'make'  => $t + $at[1],
			'rows'  => 2 * $t + $at[1],
			default => 2 * $t + $f,
			}, 'of' => 2 * $t + $f];
		}

	// ---------------------------------------------------------------- phases

	/**
	 * That the backup is finished, every file of it is the one that was
	 * written, and it names only this site's tables. Changes nothing.
	 *
	 * @throws BackupFailed
	 */
	public function check(): void
		{
		$b = $this->backup ??= DatabaseBackup::readState($this->folder);

		if (($b['finished'] ?? null) === null)
			{
			throw new BackupFailed('This backup was never finished, so it cannot be put back.');
			}

		foreach ($b['files'] as $f)
			{
			$path = $this->folder . '/' . $f['name'];

			if (preg_match('/\A\d{4,}-(?:tables|rows)\.sql\.gz\z/', (string) $f['name']) !== 1 || !is_file($path) || hash_file('sha256', $path) !== $f['sha256'])
				{
				throw new BackupFailed("The backup's file {$f['name']} is missing or damaged. Nothing was changed.");
				}
			}

		foreach ($b['tables'] as $t)
			{
			if (!OurTables::isOurs((string) $t['name']))
				{
				throw new BackupFailed("The backup names a table that is not this site's ({$t['name']}). Nothing was changed.");
				}
			}
		}

	/** @return array{0:string,1:int} */
	private function start(array $b): array
		{
		$this->check();

		$this->pdo->exec('DROP TABLE IF EXISTS `' . self::PROGRESS . '`');
		$this->pdo->exec('CREATE TABLE `' . self::PROGRESS . '` (`backup` CHAR(32) NOT NULL PRIMARY KEY, `phase` VARCHAR(10) NOT NULL, `n` INT UNSIGNED NOT NULL) ENGINE=InnoDB');
		$this->pdo->prepare('INSERT INTO `' . self::PROGRESS . "` (`backup`, `phase`, `n`) VALUES (:b, 'drop', 0)")->execute(['b' => $b['id']]);

		return ['drop', 0];
		}

	/** @return array{0:string,1:int} */
	private function drop(array $b, int $n): array
		{
		$now = $this->pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'")->fetchAll(\PDO::FETCH_COLUMN);

		// A module's tables only for the modules the site has now or had then (UPD Part 8c, finding 13); the list of
		// modules itself goes last, so it is there to be asked while the others go.
		$backup = array_map(static fn (array $t): string => (string) $t['name'], $b['tables']);
		$mods   = $this->modules ??= OurTables::modules($this->pdo);

		foreach ($backup as $t)
			{
			if (preg_match('/\Am_([a-z][a-z0-9]{1,11})_/', $t, $m) === 1)
				{
				$mods[] = $m[1];
				}
			}

		usort($now, static fn (string $a, string $b): int => ($a === 'modules') <=> ($b === 'modules'));

		foreach ($now as $t)
			{
			if ($t !== self::PROGRESS && (OurTables::isOurs((string) $t, $mods) || in_array($t, $backup, true) || in_array($t, $this->alsoDrop, true)))
				{
				$this->pdo->exec('DROP TABLE IF EXISTS ' . self::name((string) $t));

				return $this->keep($b, 'drop', $n + 1);
				}
			}

		return $this->keep($b, 'make', 0);
		}

	/** @return array{0:string,1:int} */
	private function make(array $b, int $n): array
		{
		static $sql = [];

		$sql[$b['id']] ??= array_values(array_filter(iterator_to_array($this->statements($b['files'][0]['name']), false),
			static fn (string $s): bool => str_starts_with($s, 'CREATE TABLE ')));

		if (count($sql[$b['id']]) !== count($b['tables']))
			{
			throw new BackupFailed('The backup does not hold every table it names.');
			}

		if ($n >= count($b['tables']))
			{
			return $this->keep($b, 'rows', 0);
			}

		// Made, but cut off before that was kept: made again, still empty.
		$this->pdo->exec('DROP TABLE IF EXISTS ' . self::name((string) $b['tables'][$n]['name']));
		$this->pdo->exec($sql[$b['id']][$n]);

		return $this->keep($b, 'make', $n + 1);
		}

	/** @return array{0:string,1:int} */
	private function rows(array $b, int $n): array
		{
		if ($n >= count($b['files']) - 1)
			{
			return $this->keep($b, 'count', 0);
			}

		$this->pdo->beginTransaction();

		try
			{
			foreach ($this->statements($b['files'][$n + 1]['name']) as $s)
				{
				if (str_starts_with($s, 'INSERT INTO '))
					{
					$this->pdo->exec($s);
					}
				}

			$next = $this->keep($b, 'rows', $n + 1);
			$this->pdo->commit();

			return $next;
			}
		catch (\Throwable $e)
			{
			try
				{
				$this->pdo->rollBack();
				}
			catch (\PDOException)
				{
				// The connection is gone, and the transaction with it.
				}

			throw $e;
			}
		}

	/** @return array{0:string,1:int} */
	private function count(array $b): array
		{
		foreach ($b['tables'] as $t)
			{
			$is = (int) $this->pdo->query('SELECT COUNT(*) FROM ' . self::name((string) $t['name']))->fetchColumn();

			if ($is !== (int) $t['rows'])
				{
				throw new BackupFailed("The table {$t['name']} holds {$is} rows and should hold {$t['rows']}.");
				}
			}

		$this->pdo->exec('DROP TABLE `' . self::PROGRESS . '`');

		return ['done', 0];
		}

	// ---------------------------------------------------------------- small parts

	/** @return array{0:string,1:int} */
	private function keep(array $b, string $phase, int $n): array
		{
		$this->pdo->prepare('UPDATE `' . self::PROGRESS . '` SET `phase` = :p, `n` = :n WHERE `backup` = :b')->execute(['p' => $phase, 'n' => $n, 'b' => $b['id']]);

		return [$phase, $n];
		}

	/** How far this backup's restore got, or null when none has begun. @return array{0:string,1:int}|null */
	private function reached(string $id): ?array
		{
		if ((int) $this->pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . self::PROGRESS . "'")->fetchColumn() === 0)
			{
			return null;
			}

		$s = $this->pdo->prepare('SELECT `phase`, `n` FROM `' . self::PROGRESS . '` WHERE `backup` = :b');
		$s->execute(['b' => $id]);
		$r = $s->fetch(\PDO::FETCH_NUM);

		return $r === false ? null : [(string) $r[0], (int) $r[1]];
		}

	/**
	 * The statements of one file. Each ends with a semicolon at the end of a
	 * line, and no value holds a line end (the backup writes them as \n).
	 *
	 * @return \Generator<int,string>
	 */
	private function statements(string $file): \Generator
		{
		$in = @gzopen($this->folder . '/' . $file, 'rb');

		if ($in === false)
			{
			throw new BackupFailed("The backup's file {$file} cannot be opened.");
			}

		try
			{
			$s = '';

			while (($line = gzgets($in)) !== false)
				{
				if ($s === '' && str_starts_with($line, '-- '))
					{
					continue;
					}

				$s .= $line;

				if (str_ends_with($line, ";\n"))
					{
					yield substr($s, 0, -2);
					$s = '';
					}
				}

			if ($s !== '')
				{
				throw new BackupFailed("The backup's file {$file} ends in the middle.");
				}
			}
		finally
			{
			gzclose($in);
			}
		}

	private static function name(string $n): string
		{
		return '`' . str_replace('`', '``', $n) . '`';
		}

	private function settled(\Closure $do): bool
		{
		$lock = "CONCAT('bfm_update_', LEFT(SHA1(DATABASE()), 24))";

		// Ten seconds: a step that was cut off leaves its lock until the server notices.
		if ((int) $this->pdo->query("SELECT GET_LOCK({$lock}, 10)")->fetchColumn() !== 1)
			{
			throw new BackupFailed('A step of this is running already. Wait a moment and try again.');
			}

		$was = $this->pdo->query('SELECT @@SESSION.sql_mode, @@SESSION.time_zone, @@SESSION.foreign_key_checks, @@SESSION.check_constraint_checks, @@SESSION.lock_wait_timeout')->fetch(\PDO::FETCH_NUM);

		try
			{
			// What was in the database goes back as it was, whatever a check would say of it now.
			$this->pdo->exec("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO', time_zone = '+00:00', foreign_key_checks = 0, check_constraint_checks = 0, lock_wait_timeout = 15");

			return $do();
			}
		catch (\PDOException $e)
			{
			throw new BackupFailed('The database stopped the restore: ' . substr($e->getMessage(), 0, 500), 0, $e);
			}
		finally
			{
			try
				{
				$this->pdo->exec('SET SESSION sql_mode = ' . $this->pdo->quote((string) $was[0]) . ', time_zone = ' . $this->pdo->quote((string) $was[1])
					. ', foreign_key_checks = ' . (int) $was[2] . ', check_constraint_checks = ' . (int) $was[3] . ', lock_wait_timeout = ' . (int) $was[4]);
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
