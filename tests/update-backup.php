<?php
declare(strict_types=1);

/**
 * update-selftest's UB: the database backup and its way back (UPD Part 3),
 * in claude_bfm_pptest, the test database e1-selftest fills afresh at every
 * run (nothing else is in it): emptied here before and after. Putting a
 * backup back drops tables, so this never runs against the site's database:
 * it only reads that one. Shares the caller's $check.
 *
 *   - the whole site's database read, put into the test database, and read
 *     again: the same SQL both times
 *   - a table of every kind of column, with the values that go wrong
 *   - wrecked as a failed update would leave it, then put back: every table
 *     made the same and holding the same; another program's table untouched
 *   - one thing a step; and a small restore cut off before, and just after,
 *     each of its statements in turn, then gone on with
 *   - what is refused, and that nothing was changed then
 */

use Bfm\Core\Update\BackupFailed;
use Bfm\Core\Update\DatabaseBackup;
use Bfm\Core\Update\DatabaseRestore;
use Bfm\Core\Update\OurTables;

/** A connection that dies at its Nth statement: before doing it, or just after. */
final class UpdateTestPdo extends \PDO
	{
	public int $left = -1;
	public bool $after = false;
	public int $done = 0;

	private function tick(\Closure $do): mixed
		{
		$this->done++;

		if ($this->left >= 0 && $this->left-- === 0)
			{
			if ($this->after)
				{
				$do();
				}

			$this->left = 0;        // and it stays dead

			throw new \PDOException('MySQL server has gone away (a test)');
			}

		return $do();
		}

	public function exec(string $statement): int|false
		{
		return $this->tick(fn () => parent::exec($statement));
		}

	public function commit(): bool
		{
		return $this->tick(fn () => parent::commit());
		}
	}

(static function () use ($check, $basePath, $ubPart): void
	{
	$cfg  = (array) (bfm_config()['db'] ?? []);
	$name = 'claude_bfm_pptest';
	$open = static function (string $database) use ($cfg): UpdateTestPdo
		{
		$pdo = new UpdateTestPdo('mysql:host=' . ($cfg['host'] ?? '127.0.0.1') . ';port=' . (int) ($cfg['port'] ?? 3306) . ';dbname=' . $database . ';charset=utf8mb4',
			(string) ($cfg['username'] ?? ''), (string) ($cfg['password'] ?? ''), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]);
		$pdo->exec("SET time_zone = '+00:00'");
		$pdo->done = 0;

		return $pdo;
		};

	$site = $open((string) $cfg['database']);

	try
		{
		$t = $open($name);
		}
	catch (\PDOException $e)
		{
		$check("the test database {$name} can be reached (the site's database account needs ALL on it)", false, $e->getMessage());

		return;
		}

	if ((string) $t->query('SELECT DATABASE()')->fetchColumn() !== $name || $name === $cfg['database'])
		{
		$check('the test database is not the site\'s', false);

		return;
		}

	$base  = sys_get_temp_dir() . '/bfm-dbbackup-' . bin2hex(random_bytes(6));
	$wipe  = static function (string $dir): void
		{
		foreach (glob($dir . '/*') ?: [] as $f)
			{
			unlink($f);
			}

		if (is_dir($dir))
			{
			rmdir($dir);
			}
		};
	$empty = static function () use ($t): void
		{
		$t->exec('SET foreign_key_checks = 0');

		foreach ($t->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $x)
			{
			$t->exec("DROP TABLE `{$x}`");
			}

		$t->exec('SET foreign_key_checks = 1');
		};
	$whole = static function (\PDO $pdo, string $dir, int $seconds = 20): int
		{
		$b = new DatabaseBackup($pdo, $dir);
		$b->begin('1.2.0');

		for ($n = 1; !$b->step($seconds); $n++)
			{
			}

		return $n;
		};
	$back  = static function (\PDO $pdo, string $dir, array $also = []): void
		{
		$r = new DatabaseRestore($pdo, $dir, $also);

		while (!$r->step(20))
			{
			}
		};
	// What a backup says, whatever its files were cut into: the SQL itself.
	$said  = static function (string $dir): string
		{
		$h = hash_init('sha256');

		foreach (DatabaseBackup::readState($dir)['files'] as $f)
			{
			hash_update($h, (string) preg_replace('/^(?:-- |SET ).*\n/m', '', (string) gzdecode((string) file_get_contents($dir . '/' . $f['name']))));
			}

		return hash_final($h);
		};
	// Every table's own description and checksum, by the server itself.
	$seen  = static function () use ($t): array
		{
		$out = [];

		foreach ($t->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $x)
			{
			$out[$x] = [$t->query("SHOW CREATE TABLE `{$x}`")->fetch(\PDO::FETCH_NUM)[1], $t->query("CHECKSUM TABLE `{$x}` EXTENDED")->fetch(\PDO::FETCH_NUM)[1]];
			}

		ksort($out);

		return $out;
		};
	$refuses = static function (string $what, string $part, \Closure $do) use ($check): void
		{
		$said = 'it was taken';

		try
			{
			$do();
			}
		catch (BackupFailed $e)
			{
			$said = $e->getMessage();
			}

		$check($what, str_contains($said, $part), $said);
		};

	try
		{
		$empty();

		$mkKinds = static function () use ($t): void
			{
			// --- every kind of column
			$t->exec("CREATE TABLE m_upd_kinds (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, ti TINYINT, big BIGINT UNSIGNED, de DECIMAL(30,10), fl FLOAT, db DOUBLE,
				bi BIT(12), ch CHAR(5), vc VARCHAR(300), tx MEDIUMTEXT, js JSON, en ENUM('b','a','','c''d'), se SET('x','y','z'), bn BINARY(8), vb VARBINARY(300), bl MEDIUMBLOB,
				da DATE, dt DATETIME(6), ts TIMESTAMP NULL, tm TIME(3), yr YEAR, ge BIGINT GENERATED ALWAYS AS (ti * 2) STORED, gv VARCHAR(10) GENERATED ALWAYS AS (LEFT(ch, 2)) VIRTUAL,
				KEY k_en (en)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci COMMENT='it''s; a \"comment\"'");
			$ins = $t->prepare('INSERT INTO m_upd_kinds (ti, big, de, fl, db, bi, ch, vc, tx, js, en, se, bn, vb, bl, da, dt, ts, tm, yr) VALUES (?,?,?,?,?,CAST(? AS UNSIGNED),?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
			$bytes = implode('', array_map('chr', range(0, 255)));
			$ins->execute([-128, '18446744073709551615', '-12345678901234567890.0123456789', 0.1, 0.1 + 0.2, 4095, "a'b\\c", "\\ ' \" ` \0 \x1a % _ \r\n;\n-- x\nINSERT INTO", "line;\n-- not a comment\n\u{1F600} é ß 漢;\n", '{"a":"\\"q\\" ;\\n"}',
				"c'd", 'x,z', "\0\1\2\3\4\5\6\xff", $bytes, $bytes . $bytes, '2026-12-19', '2026-12-19 23:59:59.123456', '2026-03-08 08:30:00', '-838:59:59.000', 2155]);
			$ins->execute([0, '0', '0', 16777216, 1.7976931348623157e308, 0, '', '', '', '[]', '', '', "\0\0\0\0\0\0\0\0", '', '', '1000-01-01', '1000-01-01 00:00:00', '1970-01-01 00:00:01', '00:00:00', 1901]);
			$ins->execute(array_fill(0, 20, null));
			$ins->execute([1, '9007199254740993', '0.0000000001', 1.17549435e-38, 2.2250738585072014e-308, 1, '0', '0', '0', '0', 'b', 'y', 'ABCDEFGH', '0', '0x41', '9999-12-31', '9999-12-31 23:59:59', '2038-01-19 03:14:07', '838:59:59', 2000]);
			$t->exec("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
			$t->exec("INSERT INTO m_upd_kinds (id, da, dt, vc) VALUES (0, '0000-00-00', '0000-00-00 00:00:00', 'id zero')");
			$t->exec("SET SESSION sql_mode = DEFAULT");

			// Keys that are hard to go on from, in more rows than one request takes.
			$t->exec("CREATE TABLE m_upd_keys (a ENUM('z','y','x') NOT NULL, b VARCHAR(20) NOT NULL, c VARBINARY(4) NOT NULL, d DATE NOT NULL, n INT, PRIMARY KEY (a, b, c, d)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci");
			$t->exec("INSERT INTO m_upd_keys SELECT ELT(1 + seq % 3, 'z', 'y', 'x'), CONCAT(ELT(1 + seq % 4, 'é', 'E', 'f''', '\\\\'), seq DIV 40), UNHEX(LPAD(HEX(seq), 8, '0')), '2026-01-01' + INTERVAL seq % 50 DAY, seq FROM seq_1_to_4321");
			};

		// Part 2 is the round trip of the site's own database; part 3 the restores of a failed update, from the site's tables made
		// by its migrations when it runs alone; part 4 the cut-offs and refusals, from a few tables of its own (UPD Part 8: on
		// L830 these came within 5 s of the queue's 300 s as one part).
		if ($ubPart === 0 || $ubPart === 2)
			{
			// --- the site's own database, read only
			$all  = array_map('strval', $site->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'")->fetchAll(\PDO::FETCH_COLUMN));
			$odd  = array_values(array_filter($all, static fn (string $x): bool => !OurTables::isOurs($x)));
			$gone = array_values(array_diff(OurTables::CORE, $all));
			$check("every table this site has is in OurTables", $odd === [], implode(', ', $odd));
			$check('and every table named there is in it', $gone === [], implode(', ', $gone));

			$took = microtime(true);
			$whole($site, $base . '-site');
			$s = DatabaseBackup::readState($base . '-site');
			$back($t, $base . '-site');
			$whole($t, $base . '-copy');
			printf("        (the site's database: %d tables, %d rows, %d files, %s KB; there, back and again in %.1f s)\n", count($s['tables']),
				array_sum(array_column($s['tables'], 'rows')), count($s['files']), number_format(array_sum(array_column($s['files'], 'bytes')) / 1024), microtime(true) - $took);
			$check("the whole site's database, put into another and read again: the same", $said($base . '-site') === $said($base . '-copy'));
			$check('and the restore\'s own table is gone', !in_array(OurTables::PROGRESS, $t->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN), true));
			}

		if ($ubPart === 0 || $ubPart === 3)
			{
			if ($ubPart === 3)
				{
				(new \Bfm\Core\Db\Migrator($t, new \Bfm\Core\Db\Platform($t)))->run('core', $basePath . '/core/migrations');
				}

			$mkKinds();
			$t->exec('CREATE TABLE m_upd_nokey (a INT, b TEXT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
			$t->exec("INSERT INTO m_upd_nokey SELECT seq, REPEAT('n', 20) FROM seq_1_to_1500");
			// Long rows: more than one file, and more than one request.
			$t->exec('CREATE TABLE m_upd_long (id INT PRIMARY KEY, x MEDIUMTEXT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
			$t->exec("INSERT INTO m_upd_long SELECT seq, REPEAT(CONCAT(seq, 'é\\'\\n'), IF(seq % 7 = 0, 220000, 9000)) FROM seq_1_to_30");
			// Another program's table in the same database.
			$t->exec('CREATE TABLE wp_posts (id INT PRIMARY KEY, x INT) ENGINE=InnoDB');
			$t->exec('INSERT INTO wp_posts VALUES (1, 1)');
			// The m_upd_ tables above are a module's this site has; m_zz_ looks like one, but no module zz is here (Part 8c, finding 13).
			$t->exec("INSERT IGNORE INTO modules (id, version, state, created_at) VALUES ('upd', '1.0.0', 'ready', NOW())");
			$t->exec("DELETE FROM modules WHERE id = 'zz'");
			$t->exec('CREATE TABLE m_zz_other (id INT PRIMARY KEY, x INT) ENGINE=InnoDB');
			$t->exec('INSERT INTO m_zz_other VALUES (1, 1)');

			$was = $seen();
			$whole($t, $base . '-a');
			$st  = DatabaseBackup::readState($base . '-a');
			$check('several files, and no word of the other program\'s table', count($st['files']) > 3 && !in_array('wp_posts', array_column($st['tables'], 'name'), true), (string) count($st['files']));
			$check('nor of a module\'s table for a module this site does not have', !in_array('m_zz_other', array_column($st['tables'], 'name'), true));
			$row = array_column($st['tables'], 'rows', 'name');
			$check('the rows counted: keys 4,321, no key 1,500, long 30', [$row['m_upd_keys'], $row['m_upd_nokey'], $row['m_upd_long']] === [4321, 1500, 30]);

			// --- a failed update
			$wreck = static function () use ($t): void
				{
				$t->exec('SET foreign_key_checks = 0');

				foreach (['DROP TABLE IF EXISTS users', 'DROP TABLE IF EXISTS m_upd_keys', 'DELETE FROM m_upd_long WHERE id > 3', "UPDATE m_upd_kinds SET vc = 'changed'",
					'ALTER TABLE settings ADD COLUMN newer INT', 'ALTER TABLE folders DROP CONSTRAINT IF EXISTS fk_folders_project_id',
					'CREATE TABLE IF NOT EXISTS newer_things (id BIGINT UNSIGNED PRIMARY KEY, CONSTRAINT fk_folders_project_id FOREIGN KEY (id) REFERENCES projects (id)) ENGINE=InnoDB',
					'CREATE TABLE IF NOT EXISTS m_upd_newer (id INT PRIMARY KEY) ENGINE=InnoDB', 'UPDATE wp_posts SET x = 2', 'UPDATE m_zz_other SET x = 2'] as $sql)
					{
					$t->exec($sql);
					}

				$t->exec('SET foreign_key_checks = 1');
				};
			$same = static function (array $now) use ($was): string
				{
				$wp = isset($now['wp_posts'], $now['m_zz_other']) ? $now['wp_posts'][1] : null;
				unset($now['wp_posts'], $was['wp_posts'], $now['m_zz_other'], $was['m_zz_other']);

				return $wp === null ? 'wp_posts is gone' : implode(', ', array_keys(array_filter($was + $now, static fn ($v, $k): bool => ($was[$k] ?? null) !== ($now[$k] ?? null), ARRAY_FILTER_USE_BOTH)));
				};

			$wreck();
			$modes = $t->query('SELECT @@sql_mode, @@time_zone, @@foreign_key_checks, @@check_constraint_checks, @@lock_wait_timeout')->fetch(\PDO::FETCH_NUM);
			$back($t, $base . '-a', ['newer_things']);
			$d = $same($seen());
			$check('wrecked, then put back: every table made the same and holding the same, the newer version\'s gone', $d === '', $d);
			$check('the other program\'s table kept what it was given since', (int) $t->query('SELECT x FROM wp_posts')->fetchColumn() === 2);
			$check('and so did the one that only looks like a module\'s', (int) $t->query('SELECT x FROM m_zz_other')->fetchColumn() === 2);
			$check('the connection\'s settings are as they were', $t->query('SELECT @@sql_mode, @@time_zone, @@foreign_key_checks, @@check_constraint_checks, @@lock_wait_timeout')->fetch(\PDO::FETCH_NUM) === $modes);

			// --- one thing a step, each in a "request" of its own
			$b = new DatabaseBackup($t, $base . '-b');
			$b->begin('1.2.0');
			for ($n = 1; !(new DatabaseBackup($open($name), $base . '-b'))->step(0); $n++)
				{
				}
			$check('written a file at a time, by a new connection each time: the same SQL', $n > 3 && $said($base . '-b') === $said($base . '-a'), "{$n} steps");
			$p = (new DatabaseBackup($t, $base . '-b'))->progress();
			$check('its progress says it is whole', $p['finished'] && $p['tables'] === $p['of'] && $p['rows'] === array_sum($row));
			$wreck();
			$far = [];
			for ($n = 1; !($r = new DatabaseRestore($open($name), $base . '-a', ['newer_things']))->step(0); $n++)
				{
				$g     = $r->progress();
				$far[] = $g['done'] / $g['of'];
				}
			$d = $same($seen());
			$check('put back one thing at a time, the same way', $d === '' && $n > 100, "{$n} steps; {$d}");
			$up = $far;
			sort($up);
			$check('and it says how far it is, over all its parts: only ever up, to the end', $up === $far && $far[0] < 0.1 && end($far) === 1, json_encode([$far[0], end($far), count($far)]));
			$check('the backup never joins the server\'s own lists: that opens every table of every database there', preg_match('/JOIN\s+information_schema/i', (string) file_get_contents(dirname(__DIR__) . '/core/Update/DatabaseBackup.php')) === 0);
			}

		if ($ubPart === 4)
			{
			$t->exec('CREATE TABLE accounts (id INT PRIMARY KEY, name VARCHAR(20)) ENGINE=InnoDB');
			$t->exec("INSERT INTO accounts VALUES (1, 'one')");
			$t->exec('CREATE TABLE modules (id VARCHAR(12) PRIMARY KEY) ENGINE=InnoDB');
			$t->exec("INSERT INTO modules VALUES ('upd')");
			$t->exec('CREATE TABLE wp_posts (id INT PRIMARY KEY, x INT) ENGINE=InnoDB');
			$t->exec('INSERT INTO wp_posts VALUES (1, 1)');
			$mkKinds();
			}

		if ($ubPart === 0 || $ubPart === 4)
			{
			// --- cut off at each statement in turn: a small restore, or this takes minutes
			$t->exec('SET foreign_key_checks = 0');

			foreach ($t->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $x)
				{
				if (!in_array($x, ['accounts', 'modules', 'm_upd_kinds', 'm_upd_keys', 'wp_posts'], true))
					{
					$t->exec("DROP TABLE `{$x}`");
					}
				}

			$t->exec('SET foreign_key_checks = 1');
			$t->exec('DELETE FROM m_upd_keys WHERE n > 300');
			$was = $seen();
			$whole($t, $base . '-c');
			$c = $open($name);
			$back($c, $base . '-c');
			$all = $c->done;
			$c   = null;
			$bad = [];

			for ($k = 1; $k <= $all; $k++)
				{
				foreach ([false, true] as $after)
					{
					$t->exec("UPDATE m_upd_kinds SET vc = 'changed'");
					$t->exec('DELETE FROM m_upd_keys LIMIT 100');
					$c = $open($name);
					$c->after = $after;
					$c->left  = $k - 1;
					$cut = false;

					try
						{
						(new DatabaseRestore($c, $base . '-c'))->step(60);
						}
					catch (BackupFailed $e)
						{
						$cut = str_contains($e->getMessage(), 'gone away');
						}

					unset($e);
					$c = null;
					$back($t, $base . '-c');

					// The last of all puts the settings back: nothing is left to cut, and the restore says so by not failing.
					if ((!$cut && $k < $all) || $seen() !== $was)
						{
						$bad[] = $k . ($after ? ' after' : ' before');
						}
					}
				}

			$check("cut off before, and just after, each of its {$all} statements, then gone on with: whole every time, no row missing or twice", $all > 15 && $bad === [], implode(', ', $bad));

			$dir = $base . '-d';
			(new DatabaseBackup($t, $dir))->begin('1.2.0');
			file_put_contents($dir . '/0001-rows.sql.gz.part', 'half');
			while (!(new DatabaseBackup($t, $dir))->step(0))
				{
				}
			$check('a half-written file left by a cut-off is written again', $said($dir) === $said($base . '-c'));

			// --- what is refused
			$was = $seen();
			$refuses('a second backup in the same folder', 'already', static fn () => (new DatabaseBackup($t, $dir))->begin('1.2.0'));
			$refuses('an empty folder is no backup', 'no backup', static fn () => (new DatabaseRestore($t, $base . '-none'))->step(1));
			$bytes = (string) file_get_contents($dir . '/0001-rows.sql.gz');
			file_put_contents($dir . '/0001-rows.sql.gz', substr($bytes, 0, -1) . 'x');
			$refuses('a damaged file', 'missing or damaged. Nothing was changed', static fn () => (new DatabaseRestore($t, $dir))->step(1));
			unlink($dir . '/0001-rows.sql.gz');
			$refuses('a missing file', 'missing or damaged. Nothing was changed', static fn () => (new DatabaseRestore($t, $dir))->step(1));
			file_put_contents($dir . '/0001-rows.sql.gz', $bytes);
			$json = (string) file_get_contents($dir . '/backup.json');
			file_put_contents($dir . '/backup.json', str_replace('"m_upd_keys"', '"wp_posts"', $json));
			$refuses("a backup naming another program's table", "not this site's", static fn () => (new DatabaseRestore($t, $dir))->step(1));
			file_put_contents($dir . '/backup.json', (string) preg_replace('/"finished": "[^"]+"/', '"finished": null', $json));
			$refuses('an unfinished one', 'never finished', static fn () => (new DatabaseRestore($t, $dir))->step(1));
			file_put_contents($dir . '/backup.json', $json);
			$check('and nothing was changed by any of them', $seen() === $was);

			$other = $open($name);
			$other->query("SELECT GET_LOCK(CONCAT('bfm_update_', LEFT(SHA1(DATABASE()), 24)), 0)")->fetchColumn();
			$refuses('two at once', 'running already', static fn () => (new DatabaseRestore($t, $dir))->step(1));
			$other = null;

			$t->exec('CREATE TABLE m_upd_point (id INT PRIMARY KEY, p POINT) ENGINE=InnoDB');
			$refuses('a kind of column it does not know: no backup rather than a wrong one', 'does not know (point)', static function () use ($t, $base): void
				{
				$b = new DatabaseBackup($t, $base . '-e');
				$b->begin('1.2.0');
				$b->step(20);
				});
			$t->exec('DROP TABLE m_upd_point');

			if (PHP_OS_FAMILY === 'Linux' && file_exists('/dev/full'))
				{
				$b = new DatabaseBackup($t, $base . '-f');
				$b->begin('1.2.0');
				symlink('/dev/full', $base . '-f/0000-tables.sql.gz.part');
				$refuses('a full disk says so', 'the disk is full', static fn () => $b->step(20));
				$check('and leaves no half file', glob($base . '-f/*.gz*') === []);
				}
			}
			}
	catch (\Throwable $e)
		{
		$check('update-backup ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}
	finally
		{
		$t = $open($name);
		$t->exec('SET foreign_key_checks = 0');

		foreach ($t->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $x)
			{
			$t->exec("DROP TABLE `{$x}`");
			}

		foreach (glob($base . '-*') ?: [] as $d)
			{
			$wipe($d);
			}
		}
	})();
