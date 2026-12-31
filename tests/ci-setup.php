<?php
declare(strict_types=1);

/**
 * Makes a test site from a fresh copy of the repository, as the web installer
 * would, with no browser (E2 Part 7c): the folders the site writes into,
 * config/config.php, the tables, the first account and its Owner, the lock;
 * and the empty database e1-selftest builds its made-up ProjectPier copy in.
 * For CI (.github/workflows/ci.yml) and a developer's own test copy. In the
 * repository only; it never ships.
 *
 *   BFM_DB_PASSWORD=... php tests/ci-setup.php --host=127.0.0.1 --port=3306
 *       --user=root --database=bfm --pp-database=claude_bfm_pptest
 *       --url=http://bfm.example.test
 *
 * The password comes from the environment, so it is not on the command line.
 * The user must be able to make both databases (CI's MariaDB root). The
 * Owner's password is random and printed nowhere: the self-tests make their
 * own people and log in as them.
 *
 * Refuses when config/config.php already exists: it never touches a real site.
 */

$base = dirname(__DIR__);

$opt = ['host' => '127.0.0.1', 'port' => '3306', 'user' => '', 'database' => '', 'pp-database' => 'claude_bfm_pptest', 'url' => 'http://bfm.example.test'];

foreach (array_slice($argv, 1) as $a)
	{
	if (preg_match('/\A--(host|port|user|database|pp-database|url)=(\S+)\z/', $a, $m) !== 1)
		{
		echo "usage: BFM_DB_PASSWORD=... php tests/ci-setup.php --user=<name> --database=<name> [--host=] [--port=] [--pp-database=] [--url=]\n";
		exit(2);
		}

	$opt[$m[1]] = $m[2];
	}

foreach (['database', 'pp-database'] as $k)
	{
	if (preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $opt[$k]) !== 1)
		{
		echo "refused: --{$k} must be letters, digits and _ only\n";
		exit(2);
		}
	}

if ($opt['user'] === '' || $opt['database'] === '' || preg_match('/\A\d{1,5}\z/', $opt['port']) !== 1)
	{
	echo "refused: --user and --database are needed, and --port is a number\n";
	exit(2);
	}

if (is_file($base . '/config/config.php') || is_file($base . '/config/installed.lock'))
	{
	echo "refused: config/config.php or config/installed.lock is already here; ci-setup makes a new test site only\n";
	exit(1);
	}

require $base . '/core/bootstrap.php';

use Bfm\Core\Auth\LoginName;
use Bfm\Core\Install\InstallGuard;
use Bfm\Core\Install\Installer;

$t0 = microtime(true);

// The folders the release zip carries empty (e2-package.php's EMPTY_FOLDERS):
// a repository holds only storage's .htaccess files.
foreach (['modules', 'public/modules', 'storage/cache', 'storage/files', 'storage/imports', 'storage/logs', 'storage/mail',
	'storage/modules-incoming', 'storage/modules-removed'] as $dir)
	{
	if (!is_dir($base . '/' . $dir) && !mkdir($base . '/' . $dir, 0775, true))
		{
		echo "FAIL: could not make {$dir}\n";
		exit(1);
		}
	}

$password = (string) getenv('BFM_DB_PASSWORD');
$server   = new PDO('mysql:host=' . $opt['host'] . ';port=' . $opt['port'] . ';charset=utf8mb4', $opt['user'], $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

foreach ([$opt['database'], $opt['pp-database']] as $db)
	{
	$server->exec("CREATE DATABASE IF NOT EXISTS `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci");
	}

echo 'server: ' . $server->query('SELECT VERSION()')->fetchColumn() . ', PHP ' . PHP_VERSION . "\n";
$server = null;

$installer = new Installer($base);
$db = ['host' => $opt['host'], 'port' => (int) $opt['port'], 'database' => $opt['database'], 'username' => $opt['user'], 'password' => $password];

$settings = Installer::settings($db, $opt['url'], null);
// The standard look, not a new site's Blue Fusion: auth-selftest and help-selftest look for the top bar (LOOK Part 6b; Part 8).
$settings['theme'] = 'default';
// Mail saved under storage/mail/ (sends nothing); the server's cron, as the
// Linux trial's install chose (E2 Part 4), so no page starts background work.
$settings['mail'] = ['transport' => 'file', 'from' => 'noreply@bfm.example.test', 'from_name' => 'BlueFusionMetrics CI'];
$settings['cron'] = 'server';

if (!$installer->writeConfig($settings))
	{
	echo "FAIL: could not write config/config.php\n";
	exit(1);
	}

$pdo = $installer->testConnection($db);
$ran = $installer->migrate($pdo)['ran'];
echo count($ran) . " migrations run\n";

if ($installer->hasAccounts($pdo))
	{
	echo "FAIL: the database already holds an account; use an empty one\n";
	exit(1);
	}

$login = LoginName::normalize('owner@bfm.example.test');
$id = $installer->createAccountAndAdmin($pdo, 'CI School', 'America/Chicago', $login, 'CI Owner', bin2hex(random_bytes(16)), $login);
(new InstallGuard($base))->lock();

printf("account %d made, its Owner %s; installer locked (%.1f s)\n", $id, $login, microtime(true) - $t0);
