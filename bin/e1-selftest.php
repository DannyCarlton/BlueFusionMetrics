<?php
declare(strict_types=1);

/**
 * E1 self-test (E1-BUILDPLAN.md): the ProjectPier importer. Built up through
 * the Parts; sections so far:
 *
 *   PF  the made-up ProjectPier database itself (tests/e1-fixture.php,
 *       Part 1): both variants built, every table, count and fault there
 *   RC  the reader and --check (tests/e1-check.php, Part 2): every refusal,
 *       each fault handled as the answers say, the report, and nothing
 *       written to the site (a throwaway account, removed after)
 *   RP  --import's frame, people and projects (tests/e1-import.php, Part
 *       3): each refusal, people matched and made, projects with their
 *       members and roles, a failed project, a second run (throwaway
 *       accounts, removed after)
 *   RI  milestones, task lists and tasks as items, and their comments
 *       (tests/e1-items.php, Part 4): levels and order, each item's
 *       details, who each is for, comments, strict levels on every row, the
 *       site's own services on them, a failed item, the old_ variant
 *   RD  messages as discussions with their comments, and tags
 *       (tests/e1-discussions.php, Part 5): each message case, closed
 *       ones, tags once per name, the 20 and 200 limits, the site's own
 *       services on them, a failed discussion or tag, the old_ variant
 *   RF  folders, files with every revision, attachments and the tags on
 *       files (tests/e1-files.php, Part 6): the site's upload checks and
 *       their refusals kept in the report's folder, folders 15 deep, one
 *       name once in a place, the bytes the site sends ProjectPier's, a
 *       failed file leaving no row or byte, the old_ variant
 *   RX  the plugins' data (tests/e1-plugins.php, Part 7): tickets as items
 *       under "Tickets" with their comments and changes, the wiki as a
 *       "Wiki" folder of Markdown files, links as one "Links" discussion,
 *       the rest only in the report; failures, the old_ variant
 *   RM  --me=<ProjectPier login> (tests/e1-me.php, Danny 12-07, decisions
 *       item 1 A): that ProjectPier user is the Owner running the import;
 *       the option's refusals, what --check says, an import's --me matched
 *       to its check's, and the import itself
 *
 * A run stopped part-way (the queue's time limit) leaves its throwaway
 * accounts (slug selftest-e1...) and the report folders of the test
 * database behind; each run removes any it finds first, and says so.
 *
 * The made-up ProjectPier database goes in a database of its own on the
 * same server, reached with the site's database account: by default
 * claude_bfm_pptest, or the one named with --pp-database=<name>. Its tables
 * are dropped and made again on every run; nothing else is in it.
 *
 * Two parts, so a queue run stays well inside its 300 s (12-05: the whole
 * took 206 s on L830 once Part 6 judged every file): --part=1 runs PF, RC
 * and RP, --part=2 RI, RD and RF, --part=3 RX and RM (Part 7, 12-05: its own
 * part so part 2 stays well inside the limit; RM since 12-07); with none,
 * all eight. Each
 * section builds the made-up database afresh, so a part needs nothing from
 * another.
 *
 *   php bin/e1-selftest.php [--pp-database=<name>] [--part=1|2|3]
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("e1-selftest is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

$ppDatabase = 'claude_bfm_pptest';
$e1Part     = 0;

foreach (array_slice($argv, 1) as $arg)
	{
	if (preg_match('/\A--pp-database=([A-Za-z0-9_]{1,64})\z/', $arg, $m) === 1)
		{
		$ppDatabase = $m[1];
		continue;
		}

	if (preg_match('/\A--part=([123])\z/', $arg, $m) === 1)
		{
		$e1Part = (int) $m[1];
		continue;
		}

	fwrite(STDERR, "Unknown argument: {$arg}\nUsage: php bin/e1-selftest.php [--pp-database=<name>] [--part=1|2|3]\n");
	exit(2);
	}

$pass  = 0;
$fail  = 0;
$start = microtime(true);

$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void
	{
	if ($ok)
		{
		$pass++;
		return;
		}

	$fail++;
	echo '  FAIL  ' . $name . ($detail !== '' ? "  ({$detail})" : '') . "\n";
	};

$db = (array) (bfm_config()['db'] ?? []);

try
	{
	$pp = new PDO('mysql:host=' . ($db['host'] ?? '127.0.0.1') . ';port=' . (int) ($db['port'] ?? 3306) . ';dbname=' . $ppDatabase . ';charset=utf8mb4',
		(string) ($db['username'] ?? ''), (string) ($db['password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	}
catch (\PDOException $e)
	{
	echo "e1-selftest: cannot reach the test database {$ppDatabase} with the site's database account: " . $e->getMessage() . "\n";
	echo "It needs a database of its own (CREATE DATABASE {$ppDatabase}, and ALL on it for the site's account).\n";
	exit(1);
	}

$upload = rtrim(sys_get_temp_dir(), '/\\') . '/bfm-e1-upload-' . getmypid();

// Left by a stopped run: throwaway accounts, and report folders whose check
// or import names the test database (never a real database's).
require_once $basePath . '/tests/throwaway-accounts.php';
$site = new PDO('mysql:host=' . ($db['host'] ?? '127.0.0.1') . ';port=' . (int) ($db['port'] ?? 3306) . ';dbname=' . ($db['database'] ?? '') . ';charset=utf8mb4',
	(string) ($db['username'] ?? ''), (string) ($db['password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$left = $site->query("SELECT id FROM accounts WHERE slug LIKE 'selftest-e1%'")->fetchAll(PDO::FETCH_COLUMN);

// A throwaway account's stored files on disk (Part 6: the import stores
// ProjectPier's files): its folder under the files storage, removed with it.
$e1Store = Bfm\Core\Files\FilesConfig::fromConfig(bfm_config(), $basePath)->storage;
$e1DropBytes = static function (int $accountId) use ($e1Store): void
	{
	$dir = $e1Store . DIRECTORY_SEPARATOR . $accountId;

	if ($accountId < 1 || !is_dir($dir))
		{
		return;
		}

	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

	foreach ($it as $f)
		{
		$f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
		}

	rmdir($dir);
	};

foreach ($left as $id)
	{
	$site->prepare('DELETE FROM settings WHERE account_id = ?')->execute([(int) $id]);
	bfm_selftest_purge($site, (int) $id);
	$site->prepare('DELETE FROM accounts WHERE id = ?')->execute([(int) $id]);
	$e1DropBytes((int) $id);
	}

$gone = 0;
$rmDir = static function (string $dir) use (&$rmDir): void
	{
	foreach (scandir($dir) ?: [] as $f)
		{
		if ($f !== '.' && $f !== '..')
			{
			is_dir($dir . '/' . $f) ? $rmDir($dir . '/' . $f) : unlink($dir . '/' . $f);
			}
		}

	rmdir($dir);
	};

foreach (glob($basePath . '/storage/imports/projectpier-*', GLOB_ONLYDIR) ?: [] as $dir)
	{
	$cj = is_file($dir . '/check.json') ? json_decode((string) file_get_contents($dir . '/check.json'), true) : null;
	$im = is_file($dir . '/import.md') ? (string) file_get_contents($dir . '/import.md') : '';

	if ((is_array($cj) && ($cj['source']['database'] ?? null) === $ppDatabase) || str_contains($im, 'from **' . $ppDatabase . '**'))
		{
		$rmDir($dir);
		$gone++;
		}
	}

if ($left !== [] || $gone > 0)
	{
	printf("  Removed what a stopped run left: %d throwaway account(s), %d report folder(s) of %s.\n", count($left), $gone, $ppDatabase);
	}

$sections = ['PF' => $basePath . '/tests/e1-fixture.php', 'RC' => $basePath . '/tests/e1-check.php', 'RP' => $basePath . '/tests/e1-import.php',
	'RI' => $basePath . '/tests/e1-items.php', 'RD' => $basePath . '/tests/e1-discussions.php', 'RF' => $basePath . '/tests/e1-files.php',
	'RX' => $basePath . '/tests/e1-plugins.php', 'RM' => $basePath . '/tests/e1-me.php'];

if ($e1Part !== 0)
	{
	$sections = array_slice($sections, [1 => 0, 2 => 3, 3 => 6][$e1Part], $e1Part === 3 ? 2 : 3, true);
	}

try
	{
	foreach ($sections as $name => $file)
		{
		$before = $pass + $fail;
		$began  = microtime(true);
		require $file;
		printf("  %s: %d checks, %.1f s\n", $name, $pass + $fail - $before, microtime(true) - $began);
		}
	}
finally
	{
	if (is_dir($upload))
		{
		$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($upload, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

		foreach ($it as $f)
			{
			$f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
			}

		rmdir($upload);
		}
	}

printf("e1-selftest%s (PHP %s): %d passed, %d failed, %.1f s\n", $e1Part === 0 ? '' : ' part ' . $e1Part, PHP_VERSION, $pass, $fail, microtime(true) - $start);
exit($fail === 0 ? 0 : 1);
