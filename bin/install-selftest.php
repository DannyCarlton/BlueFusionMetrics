<?php
declare(strict_types=1);

/**
 * B2 step 6 installer self-test. No database.
 *
 * Sections:
 *   Settings      Installer::settings(): install id and secret key (C6)
 *                 made once and kept; tenancy, theme, mail and cron
 *                 carried over
 *   config.php    Installer::configContents() written to a scratch file and
 *                 loaded back: every value exact (quotes, backslashes, "?>"
 *                 and a comment closer in values cannot break the file); the
 *                 result passes AuthCookies, MailConfig and CronConfig, the
 *                 checks the site runs at boot
 *   Mail form     MailSetup::fromForm(): what each field becomes, every
 *                 refusal, the held SMTP password, and that anything it
 *                 accepts MailConfig accepts too
 *   Test button   MailSetup::sendTest(): bad address; SMTP to a closed port
 *                 fails with a plain message and no fallback to mail(); a
 *                 real send to Mailpit on this machine when it is running
 *                 (skipped otherwise)
 *   Composer      MailComposer renders mail/test on its own (no queue)
 *   Database help DatabaseHelp: the host's control panel, what is tried when a connection fails, plain words
 *   Gate          InstallGuard's cookie made from the token
 *
 * The page itself (public/install.php) is checked through Apache on the
 * installtest copy, and in Danny's browser.
 *
 * Run:
 *   php -d opcache.enable_cli=0 bin\install-selftest.php
 * or as a "bin" task on the dev status page. Exit 0 all pass, 1 any fail.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("install-selftest is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Auth\AuthCookies;
use Bfm\Core\Cron\CronConfig;
use Bfm\Core\Db\ConnectionFailed;
use Bfm\Core\Db\Platform;
use Bfm\Core\Install\DatabaseHelp;
use Bfm\Core\Install\InstallGuard;
use Bfm\Core\Install\Installer;
use Bfm\Core\Install\MailSetup;
use Bfm\Core\Install\Requirements;
use Bfm\Core\Mail\MailComposer;
use Bfm\Core\Mail\MailConfig;
use Bfm\Core\Template\Compiler;
use Bfm\Core\Template\Engine;
use Bfm\Core\Template\ThemeResolver;

date_default_timezone_set('UTC');

$fail = [];
$ok   = 0;
$skip = [];

$check = static function (string $name, bool $cond, string $detail = '') use (&$fail, &$ok): void
	{
	if ($cond)
		{
		$ok++;
		return;
		}
	$fail[] = $name . ($detail !== '' ? ' -- ' . $detail : '');
	};

$db = [
	'host'     => 'localhost',
	'port'     => 3306,
	'database' => "bfm_'q\"uote\\",
	'username' => 'user?>',
	'password' => "p'a\"s\\s*/ ?> \$x {\$y}\nnext",
];

// ===========================================================================
// Settings
// ===========================================================================

$fresh = Installer::settings($db, 'https://pm.example.com', null);
$check('settings: new install id made when there is no config', AuthCookies::isValidInstallId($fresh['install_id']));
$check('settings: defaults single / Blue Fusion (LOOK Part 6b), which is there / no mail / no cron',
	$fresh['tenancy'] === 'single' && $fresh['theme'] === 'blue-fusion' && is_file(dirname(__DIR__) . '/themes/blue-fusion/theme.json') && $fresh['mail'] === null && $fresh['cron'] === null);

$again = Installer::settings($db, 'https://pm.example.com', null);
$check('settings: two fresh installs get different ids', $again['install_id'] !== $fresh['install_id']);
$check('settings: a secret key is made: 64 hex digits (C6)', Installer::isValidSecretKey($fresh['secret_key']));
$check('settings: two fresh installs get different secret keys', $again['secret_key'] !== $fresh['secret_key']);

$existing = [
	'db'      => $db,
	'tenancy' => ['mode' => 'subdomain'],
	'app'     => ['url' => 'https://old.example', 'theme' => 'dark', 'install_id' => 'keepme12', 'secret_key' => str_repeat('ab', 32)],
	'mail'    => ['transport' => 'mail', 'from' => 'a@example.com'],
	'cron'    => ['mode' => 'server'],
];
$kept = Installer::settings($db, 'https://pm.example.com', $existing);
$check('settings: existing install id kept', $kept['install_id'] === 'keepme12');
$check('settings: existing secret key kept', $kept['secret_key'] === str_repeat('ab', 32));
$badKey = $existing;
$badKey['app']['secret_key'] = 'ABCD';
$check('settings: an unusable secret key is replaced', Installer::isValidSecretKey(Installer::settings($db, 'https://x.example', $badKey)['secret_key'])
	&& Installer::settings($db, 'https://x.example', $badKey)['secret_key'] !== 'ABCD');
$check('settings: secret keys are lower-case hex only', !Installer::isValidSecretKey(str_repeat('AB', 32)) && !Installer::isValidSecretKey(str_repeat('a', 63)));
$check('settings: tenancy, theme, mail and cron kept',
	$kept['tenancy'] === 'subdomain' && $kept['theme'] === 'dark'
	&& $kept['mail'] === $existing['mail'] && $kept['cron'] === 'server');
$noTheme = $existing;
unset($noTheme['app']['theme']);
$check('settings: a site set up again whose config.php names no theme stays on the standard look', Installer::settings($db, 'https://x.example', $noTheme)['theme'] === 'default');
$check('settings: new app url used, not the old one', $kept['app_url'] === 'https://pm.example.com');

$badId = $existing;
$badId['app']['install_id'] = 'BAD ID';
$check('settings: an unusable id is replaced', Installer::settings($db, 'https://x.example', $badId)['install_id'] !== 'BAD ID'
	&& AuthCookies::isValidInstallId(Installer::settings($db, 'https://x.example', $badId)['install_id']));

// ===========================================================================
// The server's warning (E2 Part 1d: MariaDB only, MySQL warned about, never refused)
// ===========================================================================

$check('server: MariaDB 10.11 has no warning', Platform::warningFor('10.11.13-MariaDB-0ubuntu0.24.04.1') === null);
$check('server: MariaDB 10.2.1 has no warning', Platform::warningFor('10.2.1-MariaDB') === null);
$mysqlWarn = Platform::warningFor('8.0.46-0ubuntu0.24.04.1');
$check('server: MySQL 8 is warned about as untested, and the install goes on',
	$mysqlWarn !== null && str_contains($mysqlWarn, 'MySQL has not been tested') && str_contains($mysqlWarn, 'The install goes on')
	&& !str_contains($mysqlWarn, 'older than'), (string) $mysqlWarn);
$oldWarn = Platform::warningFor('9.5.1-MariaDB');
$check('server: an old MariaDB gets the old-server warning only',
	$oldWarn !== null && str_contains($oldWarn, 'older than') && !str_contains($oldWarn, 'MySQL has not been tested'), (string) $oldWarn);
$check('server: an old MySQL gets both', str_contains((string) Platform::warningFor('5.5.62'), 'MySQL has not been tested')
	&& str_contains((string) Platform::warningFor('5.5.62'), 'older than'));

// ===========================================================================
// The Database step's help (1.3.0): which panel, what is tried, what a refusal means
// ===========================================================================

$dirs = static fn (string ...$there): \Closure => static fn (string $p): bool => in_array($p, $there, true);
$cp   = $dirs('/home/yourname/.cpanel');
$check('database help: cPanel, and the account\'s name', DatabaseHelp::host('/home/yourname/bfm', $cp) === ['panel' => 'cpanel', 'account' => 'yourname']
	&& DatabaseHelp::host('/home2/x/y/bfm', $dirs('/home2/x/.cpanel')) === ['panel' => 'cpanel', 'account' => 'x']);
$check('database help: Plesk', DatabaseHelp::host('/var/www/vhosts/example.com/bfm', $dirs())['panel'] === 'plesk');
$check('database help: Hestia and DirectAdmin', DatabaseHelp::host('/home/danny/web/a.com/bfm', $dirs('/home/danny/web', '/usr/local/hestia')) === ['panel' => 'hestia', 'account' => 'danny']
	&& DatabaseHelp::host('/home/u/bfm', $dirs('/home/u/domains', '/usr/local/directadmin')) === ['panel' => 'directadmin', 'account' => 'u']);
$check('database help: Hestia by its path alone, since it shuts PHP out of everything else', DatabaseHelp::host('/home/danny/web/a.com/private/bfm', $dirs()) === ['panel' => 'hestia', 'account' => 'danny']);
$check('database help: /home/u/domains: whose, but not which panel', DatabaseHelp::host('/home/u1/domains/a.com/bfm', $dirs()) === ['panel' => null, 'account' => 'u1']);
$check('database help: nothing known, Windows too', DatabaseHelp::host('/srv/bfm', $dirs()) === ['panel' => null, 'account' => null]
	&& DatabaseHelp::host('C:\\home\\bfm', $dirs()) === ['panel' => null, 'account' => null]);

$typed = ['host' => 'localhost', 'port' => 3306, 'database' => 'bfm', 'username' => 'bfm', 'password' => 'p'];
$seen  = [];
$only  = static function (string $host, string $database, string $username, string $else) use (&$seen): \Closure
	{
	return static function (array $t) use (&$seen, $host, $database, $username, $else): void
		{
		$seen[] = $t['host'] . '|' . $t['database'] . '|' . $t['username'];

		if ($t['host'] === 'localhost' && $host !== 'localhost')
			{
			throw new ConnectionFailed("Could not connect to the database server.\n  Driver said: SQLSTATE[HY000] [2002] No such file or directory\n  more");
			}

		if ($t['host'] !== $host || $t['database'] !== $database || $t['username'] !== $username)
			{
			throw new ConnectionFailed("Could not connect to the database server.\n  Driver said: {$else} ({$t['database']})\n  more");
			}
		};
	};
$denied = "SQLSTATE[HY000] [1045] Access denied for user 'x'@'localhost' (using password: YES)";
$check('database help: what was typed is tried first, and is enough', DatabaseHelp::connect($typed, '/home/yourname/bfm', $only('localhost', 'bfm', 'bfm', $denied), $cp) === $typed && $seen === ['localhost|bfm|bfm'], implode(' ', $seen));
$seen = [];
$got  = DatabaseHelp::connect($typed, '/home/yourname/bfm', $only('localhost', 'yourname_bfm', 'yourname_bfm', $denied), $cp);
$check('database help: then with the account\'s name in front', $got['database'] === 'yourname_bfm' && $got['username'] === 'yourname_bfm' && $got['password'] === 'p' && count($seen) === 2, implode(' ', $seen));
$seen = [];
$got  = DatabaseHelp::connect(['database' => 'Yourname_school'] + $typed, '/home/yourname/bfm', $only('localhost', 'Yourname_school', 'yourname_bfm', $denied), $cp);
$check('database help: a front part already there is not doubled', $got['database'] === 'Yourname_school' && $got['username'] === 'yourname_bfm' && count($seen) === 2, implode(' ', $seen));
$seen = [];
$said = '';

try
	{
	DatabaseHelp::connect($typed, '/home/yourname/bfm', $only('127.0.0.1', 'bfm', 'bfm', $denied), $cp);
	}
catch (ConnectionFailed $e)
	{
	$said = $e->getMessage();
	}

$check('database help: no socket file: never another host by itself, which could be another customer\'s (review L8)', $seen === ['localhost|bfm|bfm'] && str_contains($said, 'No such file'), implode(' ', $seen));
$seen = [];
$said = '';

try
	{
	DatabaseHelp::connect($typed, '/srv/bfm', $only('localhost', 'other', 'other', $denied), $dirs());
	}
catch (ConnectionFailed $e)
	{
	$said = $e->getMessage();
	}

$check('database help: no panel known: one try, and its refusal', count($seen) === 1 && str_contains($said, '(bfm)'), implode(' ', $seen) . ' ' . $said);

try
	{
	DatabaseHelp::connect($typed, '/home/yourname/bfm', $only('localhost', 'other', 'other', $denied), $cp);
	}
catch (ConnectionFailed $e)
	{
	$said = $e->getMessage();
	}

$check('database help: all refused: the refusal of what was typed', str_contains($said, '(bfm)'), $said);

foreach ([
	"SQLSTATE[HY000] [1044] Access denied for user 'bfm'@'localhost' to database 'school'" => 'cannot open a database called bfm',
	$denied                                                  => 'do not belong together',
	"SQLSTATE[HY000] [1049] Unknown database 'bfm'"          => 'no database called bfm',
	'SQLSTATE[HY000] [2002] php_network_getaddresses: getaddrinfo for x failed' => 'no database server called localhost. Under More settings',
	'SQLSTATE[HY000] [2002] Connection refused'              => 'did not answer. Under More settings',
	'SQLSTATE[HY000] [2002] No such file or directory'       => 'not at localhost on this host',
	] as $driver => $want)
	{
	$p = DatabaseHelp::plain("Could not connect to the database server at localhost:3306.\n  Driver said: {$driver}\n  A hint", $typed);
	$check("database help: plain words for {$driver}", str_contains($p, $want) && str_ends_with($p, "For a technical helper: {$driver}"), $p);
	}

$steps = DatabaseHelp::steps(['panel' => 'cpanel', 'account' => 'yourname']);
$check('database help: this host\'s panel is open, the others folded away', substr_count($steps, '<details class="block" open>') === 1 && strpos($steps, 'cPanel (your host has this one)') < strpos($steps, 'My control panel looks different')
	&& str_contains($steps, '<strong>yourname_bfm</strong>') && substr_count($steps, 'your host has this one') === 1);
$check('database help: every panel is there, whichever it is', array_filter(DatabaseHelp::PANELS, static fn (string $n): bool => !str_contains($steps, $n)) === []
	&& substr_count(DatabaseHelp::steps(['panel' => null, 'account' => null]), '<details') === count(DatabaseHelp::PANELS) + 1 && !str_contains(DatabaseHelp::steps(['panel' => null, 'account' => null]), ' open>'));

// ===========================================================================
// The installer's gate (1.3.0): the cookie made from the token
// ===========================================================================

$gate = sys_get_temp_dir() . '/bfm-gate-' . bin2hex(random_bytes(6));
mkdir($gate . '/storage', 0700, true);
mkdir($gate . '/config', 0700, true);
$_SESSION = [];
$_COOKIE  = [];
$guard    = new InstallGuard($gate);
$check('gate: no token, no cookie value, and none lets anyone in', $guard->cookieValue() === null && !$guard->isAuthorized());
$_COOKIE = [$guard->cookie() => ''];
$check('gate: an empty cookie with no token is nobody', !$guard->isAuthorized());
$guard->ensureToken();
$token = trim((string) file_get_contents($gate . '/storage/install-token.txt'));
$value = (string) $guard->cookieValue();
$check('gate: the cookie is not the token', strlen($value) === 64 && !str_contains($value, $token) && $guard->verify($token) && !$guard->verify($value));

foreach (['', 'x', $token, ['a'], strrev($value)] as $wrong)
	{
	$_COOKIE  = [$guard->cookie() => $wrong];
	$_SESSION = [];
	$check('gate: a wrong cookie is nobody (' . (is_array($wrong) ? 'a list' : substr($wrong, 0, 6)) . ')', !$guard->isAuthorized());
	}

$_COOKIE = [$guard->cookie() => $value];
$check('gate: the right cookie is the owner, and the session remembers it', $guard->isAuthorized() && $_SESSION !== []);
$check('gate: another package folder has another cookie', (new InstallGuard($gate . 'x'))->cookie() !== $guard->cookie());
$_SESSION = [];
unlink($gate . '/storage/install-token.txt');
$check('gate: with the token gone the cookie is worth nothing', !$guard->isAuthorized());
$guard->ensureToken();
$check('gate: nor with a new token', !$guard->isAuthorized());
$_COOKIE = [];
$guard->lock();
$check('gate: locked, the token is gone', $guard->isInstalled() && !is_file($gate . '/storage/install-token.txt'));

// review M2: while the token is being written, nobody else may read it
$check('gate: the token is made closed, not closed afterwards', preg_match('~umask\(0077\);.{0,120}file_put_contents\(\$path, \$token~s', (string) file_get_contents($basePath . '/core/Install/InstallGuard.php')) === 1);
$open = new InstallGuard($gate . '/nowhere');
$check('gate: a lock that cannot be written is not called locked (review N9)', !$open->lock() && !$open->isInstalled());
array_map('unlink', glob($gate . '/config/*') ?: []);
rmdir($gate . '/config');
rmdir($gate . '/storage');
rmdir($gate);

// 12-24: Apache reads the package's own .htaccess on the way to public/ wherever the server allows .htaccess files above
// the site's folder (cPanel's does): a "Require all denied" there shut the whole site.
$top = (string) file_get_contents($basePath . '/.htaccess');
$with = (string) preg_replace('~<IfModule !mod_rewrite\.c>.*\z~s', '', preg_replace('~^\s*#.*$~m', '', $top));
$check('the package\'s .htaccess refuses everything but public/, and by a rule public/ can replace', str_contains($with, 'RewriteRule !^public(/|$) - [F,L]')
	&& preg_match('~Require|Deny~i', $with) === 0 && str_contains($top, 'Require all denied') && str_contains((string) file_get_contents($basePath . '/public/.htaccess'), 'RewriteEngine On'));

$check('requirements: PHP 8.2 is looked after to the end of 2026, then warned about by itself', Requirements::supportEnded('8.2', '2026-12-31') === null
	&& Requirements::supportEnded('8.2', '2027-01-01') === ['on' => '2026-12-31', 'use' => '8.3']);
$check('requirements: the branch to move to is one still looked after', Requirements::supportEnded('8.1', '2029-01-01')['use'] === '8.5' && Requirements::supportEnded('8.1', '2031-01-01')['use'] === '8.5' && Requirements::supportEnded('9.9', '2031-01-01') === null);

// E2 Part 4: modules/ and public/modules/ on the requirements page, not fatal. intl not listed (E2 decisions 7 A).
$req = [];
foreach (\Bfm\Core\Install\Requirements::check($basePath) as $r)
	{
	$req[$r['label']] = $r;
	}
$check('requirements: modules and public/modules are listed, never fatal',
	isset($req['Writable: /modules'], $req['Writable: /public/modules'])
	&& $req['Writable: /modules']['fatal'] === false && $req['Writable: /public/modules']['fatal'] === false);
$check('requirements: config and storage stay fatal', ($req['Writable: /config']['fatal'] ?? null) === true
	&& ($req['Writable: /storage']['fatal'] ?? null) === true);
$check('requirements: intl is not listed (not needed: E2 decisions 7 A)', !isset($req['Extension: intl']));

// ===========================================================================
// config.php round trip
// ===========================================================================

$scratch = $basePath . '/storage/cache/install-selftest-' . bin2hex(random_bytes(4)) . '.php';

/** @return array<string,mixed>|string the loaded array, or the error */
$load = static function (string $php) use ($scratch): array|string
	{
	file_put_contents($scratch, $php);

	if (function_exists('opcache_invalidate'))
		{
		@opcache_invalidate($scratch, true);
		}

	$lint = shell_exec('"' . PHP_BINARY . '" -l ' . escapeshellarg($scratch) . ' 2>&1');

	if (!is_string($lint) || !str_contains($lint, 'No syntax errors'))
		{
		return 'lint: ' . trim((string) $lint);
		}

	try
		{
		$v = require $scratch;
		return is_array($v) ? $v : 'not an array';
		}
	catch (\Throwable $e)
		{
		return $e->getMessage();
		}
	};

try
	{
	$first = $load(Installer::configContents($fresh));
	$check('config: database-step file is valid PHP returning an array', is_array($first), is_string($first) ? $first : '');

	if (is_array($first))
		{
		$check('config: every db value exact (quotes, backslash, "?>", "*/", "$", newline)', $first['db'] === $db, json_encode($first['db']));
		// Not json_encode($first['app']) on failure: it would print the key.
		$check('config: app url, theme, debug off, install id, secret key',
			$first['app'] === ['url' => 'https://pm.example.com', 'theme' => 'blue-fusion', 'debug' => false, 'install_id' => $fresh['install_id'], 'secret_key' => $fresh['secret_key']],
			implode(', ', array_keys($first['app'])));
		$check('config: no mail or cron block before the mail step', !isset($first['mail']) && !isset($first['cron']));
		$check('config: tenancy single', ($first['tenancy']['mode'] ?? '') === 'single');

		$threw = null;
		try
			{
			AuthCookies::configure($first);
			}
		catch (\Throwable $e)
			{
			$threw = $e->getMessage();
			}
		$check('config: AuthCookies accepts the written install id', $threw === null, (string) $threw);
		$check('config: cookie names use it', AuthCookies::sessionName(false) === 'bfm_session_' . $fresh['install_id']);
		}

	// The mail step's write: the same settings plus mail and cron.
	$withMail = $fresh;
	$withMail['mail'] = [
		'transport' => 'smtp',
		'from'      => 'noreply@pm.example.com',
		'from_name' => "O'Brien \"PM\"",
		'smtp'      => [
			'host'        => 'smtp.example.com',
			'port'        => 465,
			'encryption'  => 'ssl',
			'username'    => 'me@example.com',
			'password'    => "s3cr'et\\?>",
			'timeout'     => 15,
			'cafile'      => '',
			'verify_peer' => true,
		],
	];
	$withMail['cron'] = 'server';

	$second = $load(Installer::configContents($withMail));
	$check('config: mail-step file is valid PHP', is_array($second), is_string($second) ? $second : '');

	if (is_array($second))
		{
		$check('config: mail block exact, nested smtp included', ($second['mail'] ?? null) === $withMail['mail'], json_encode($second['mail'] ?? null));
		$check('config: cron block', ($second['cron'] ?? null) === ['mode' => 'server']);
		$check('config: install id unchanged by the second write', ($second['app']['install_id'] ?? '') === $fresh['install_id']);
		$check('config: secret key unchanged by the second write', ($second['app']['secret_key'] ?? '') === $fresh['secret_key']);
		$check('config: db unchanged by the second write', ($second['db'] ?? null) === $db);

		$threw = null;
		try
			{
			$mc = MailConfig::fromConfig($second);
			CronConfig::fromConfig($second);
			$check('config: MailConfig reads it back', $mc->transport === 'smtp' && $mc->smtpPort === 465 && $mc->fromName === "O'Brien \"PM\"");
			}
		catch (\Throwable $e)
			{
			$threw = $e->getMessage();
			}
		$check('config: MailConfig and CronConfig accept it', $threw === null, (string) $threw);

		$check('config: re-reading keeps mail and cron (a third write changes nothing)',
			Installer::settings($db, 'https://pm.example.com', $second)['mail'] === $withMail['mail']
			&& Installer::settings($db, 'https://pm.example.com', $second)['cron'] === 'server');
		}

	// U1 decisions item 3: what the installer does not manage is written back as it was; the old auth block is not.
	$other = [
		'db'      => $db,
		'app'     => ['url' => 'https://old.example', 'theme' => 'default', 'install_id' => 'keepme12', 'secret_key' => str_repeat('cd', 32),
			'error_pages' => 'plain', 'debug' => true, 'extra_origins' => ['http://localhost:8085']],
		'files'   => ['storage' => '/srv/bfm-files', 'clamav' => '127.0.0.1:3310'],
		'modules' => ['load' => false],
		'auth'    => ['fixed_days' => 9],
		'mail'    => ['transport' => 'none'],
		'cron'    => ['mode' => 'bfm'],
	];
	$fourth = $load(Installer::configContents(Installer::settings($db, 'https://pm.example.com', $other)));
	$check('config: files, modules, error_pages, debug and extra_origins written back as they were (U1 decisions item 3)',
		is_array($fourth) && ($fourth['files'] ?? null) === $other['files'] && ($fourth['modules'] ?? null) === $other['modules']
		&& ($fourth['app']['error_pages'] ?? null) === 'plain' && ($fourth['app']['debug'] ?? null) === true
		&& ($fourth['app']['extra_origins'] ?? null) === ['http://localhost:8085'], is_array($fourth) ? json_encode($fourth) : (string) $fourth);
	$check('config: ... and the old auth block is not', is_array($fourth) && !array_key_exists('auth', $fourth));
	$check('config: a fresh install writes no files or modules block and debug false', is_array($first)
		&& !array_key_exists('files', $first) && !array_key_exists('modules', $first) && ($first['app']['debug'] ?? null) === false);

	$skipped = $fresh;
	$skipped['mail'] = MailSetup::skipped();
	$skipped['cron'] = 'bfm';
	$third = $load(Installer::configContents($skipped));
	$check('config: skipped mail writes transport none, which boots',
		is_array($third) && ($third['mail'] ?? null) === ['transport' => 'none']
		&& !MailConfig::fromConfig($third)->isSetUp());
	}
finally
	{
	@unlink($scratch);
	}

// ===========================================================================
// config.php's rights (E2 6b finding 1): readable by the web server's user only
// ===========================================================================

$rightsBase = $basePath . '/storage/cache/install-selftest-rights-' . bin2hex(random_bytes(4));
$rightsFile = $rightsBase . '/config/config.php';

try
	{
	@mkdir($rightsBase . '/config', 0777, true);
	$maskBefore = umask();
	$rightsOk = (new Installer($rightsBase))->writeConfig($fresh);
	$check('rights: the umask is put back', umask() === $maskBefore);
	$check('rights: writeConfig writes config.php', $rightsOk && is_file($rightsFile));

	if (DIRECTORY_SEPARATOR === '\\')
		{
		$skip[] = 'rights: config.php mode 0600 (Windows has no such modes)';
		}
	else
		{
		clearstatcache();
		$check('rights: a new config.php is 0600', (fileperms($rightsFile) & 0777) === 0600,
			sprintf('%o', fileperms($rightsFile) & 0777));
		@chmod($rightsFile, 0644);
		(new Installer($rightsBase))->writeConfig($fresh);
		clearstatcache();
		$check('rights: rewriting one left 0644 makes it 0600', (fileperms($rightsFile) & 0777) === 0600,
			sprintf('%o', fileperms($rightsFile) & 0777));
		}
	}
finally
	{
	@unlink($rightsFile);
	@rmdir($rightsBase . '/config');
	@rmdir($rightsBase);
	}

// ===========================================================================
// InstallGuard (E2 6b, area 8.1): the token gate and the lock
// ===========================================================================

$guardBase = $basePath . '/storage/cache/install-selftest-guard-' . bin2hex(random_bytes(4));

try
	{
	@mkdir($guardBase . '/storage', 0777, true);
	@mkdir($guardBase . '/config', 0777, true);
	$guard     = new InstallGuard($guardBase);
	$guard->ensureToken();
	$tokenFile = $guardBase . '/storage/install-token.txt';
	$token     = trim((string) @file_get_contents($tokenFile));
	$check('guard: the token is 48 hex digits', preg_match('/\A[0-9a-f]{48}\z/', $token) === 1, $token);

	if (DIRECTORY_SEPARATOR === '\\')
		{
		$skip[] = 'guard: install-token.txt mode 0600 (Windows has no such modes)';
		}
	else
		{
		clearstatcache();
		$check('guard: install-token.txt is 0600', (fileperms($tokenFile) & 0777) === 0600, sprintf('%o', fileperms($tokenFile) & 0777));
		}

	$guard->ensureToken();
	$check('guard: a second visit keeps the same token', trim((string) @file_get_contents($tokenFile)) === $token);
	$check('guard: the exact token passes', $guard->verify($token));
	$check('guard: spaces and a line break around it pass', $guard->verify("  {$token}\n"));
	$check('guard: a wrong token fails', !$guard->verify(str_repeat('0', 48)));
	$check('guard: the token with more after it fails', !$guard->verify($token . 'x'));
	$check('guard: half the token fails', !$guard->verify(substr($token, 0, 24)));
	$check('guard: an empty answer fails', !$guard->verify('') && !$guard->verify("  \n"));
	$check('guard: not installed before the lock', !$guard->isInstalled());

	$guard->lock();
	$check('guard: locked means installed', $guard->isInstalled());
	$check('guard: the lock deletes the token', !is_file($tokenFile));
	$check('guard: after the lock the old token fails', !$guard->verify($token));
	}
finally
	{
	@unlink($guardBase . '/storage/install-token.txt');
	@unlink($guardBase . '/config/installed.lock');
	@rmdir($guardBase . '/storage');
	@rmdir($guardBase . '/config');
	@rmdir($guardBase);
	}

// ===========================================================================
// Mail form
// ===========================================================================

$url = 'https://pm.example.com';

$form = static fn (array $over = []): array => array_replace([
	'mail_from'       => 'noreply@pm.example.com',
	'mail_from_name'  => 'Team PM',
	'smtp_host'       => '',
	'smtp_port'       => '587',
	'smtp_encryption' => 'tls',
	'smtp_username'   => '',
	'smtp_password'   => '',
	'smtp_cafile'     => '',
	'cron_mode'       => 'bfm',
], $over);

$has = static fn (array $r, string $needle): bool
	=> array_filter($r['errors'], static fn (string $e): bool => stripos($e, $needle) !== false) !== [];

$r = MailSetup::fromForm($form(), '', $url, true);
$check('form: no SMTP host -> transport mail, no smtp block',
	$r['errors'] === [] && $r['mail'] === ['transport' => 'mail', 'from' => 'noreply@pm.example.com', 'from_name' => 'Team PM'],
	json_encode($r));
$check('form: accepted -> MailConfig made', $r['config'] instanceof MailConfig && $r['config']->transport === 'mail');
$check('form: cron mode kept', $r['cron'] === 'bfm');

$r = MailSetup::fromForm($form(['smtp_host' => 'SMTP.Example.COM', 'smtp_username' => 'me@example.com', 'smtp_password' => 'pw1']), '', $url, true);
$check('form: SMTP host -> transport smtp, host lower-cased, timeout 15, checking on',
	$r['errors'] === [] && $r['mail']['transport'] === 'smtp'
	&& $r['mail']['smtp'] === ['host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'tls', 'username' => 'me@example.com',
		'password' => 'pw1', 'timeout' => 15, 'cafile' => '', 'verify_peer' => true],
	json_encode($r['mail']));
$check('form: SMTP accepted -> MailConfig with the fallback transport', ($r['config']?->transport ?? '') === 'smtp');

$r = MailSetup::fromForm($form(['smtp_host' => 'smtp.example.com', 'smtp_username' => 'me@example.com']), 'held-pw', $url, true);
$check('form: blank password field uses the one held from before', $r['errors'] === [] && $r['mail']['smtp']['password'] === 'held-pw' && $r['password'] === 'held-pw');

$r = MailSetup::fromForm($form(['smtp_host' => 'smtp.example.com', 'smtp_username' => 'me@example.com', 'smtp_password' => 'typed']), 'held-pw', $url, true);
$check('form: a typed password wins over the held one', $r['mail']['smtp']['password'] === 'typed');

$r = MailSetup::fromForm($form(['smtp_host' => 'smtp.example.com', 'smtp_password' => 'ignored']), 'held', $url, true);
$check('form: no user name -> no password stored', $r['errors'] === [] && $r['mail']['smtp']['password'] === '');

$r = MailSetup::fromForm($form(['smtp_host' => '127.0.0.1', 'smtp_port' => '1025', 'smtp_encryption' => 'none']), '', $url, true);
$check('form: no encryption to this machine accepted (Q-S1a)', $r['errors'] === [], json_encode($r['errors']));

$r = MailSetup::fromForm($form(['smtp_host' => 'smtp.example.com', 'smtp_no_verify' => '1']), '', $url, true);
$check('form: "do not check" -> verify_peer false, and MailConfig says so',
	$r['errors'] === [] && $r['mail']['smtp']['verify_peer'] === false && ($r['config']?->certificateCheckOff() ?? false));

foreach ([
	['from: not an address',          ['mail_from' => 'not-an-address'],                       'From address'],
	['from: empty',                   ['mail_from' => ''],                                     'From address'],
	['from: header injection',        ['mail_from' => "a@example.com\r\nBcc: x@evil.test"],    'From address'],
	['from name: line break',         ['mail_from_name' => "PM\nBcc: x@evil.test"],             'From name'],
	['from name: too long',           ['mail_from_name' => str_repeat('n', 101)],              'longer than'],
	['host: with ssl://',             ['smtp_host' => 'ssl://smtp.example.com'],               'host name or IP'],
	['host: with a port',             ['smtp_host' => 'smtp.example.com:587'],                 'host name or IP'],
	['port: zero',                    ['smtp_host' => 'smtp.example.com', 'smtp_port' => '0'],     'port'],
	['port: too big',                 ['smtp_host' => 'smtp.example.com', 'smtp_port' => '70000'], 'port'],
	['port: not a number',            ['smtp_host' => 'smtp.example.com', 'smtp_port' => '58x'],   'port'],
	['encryption: unknown',           ['smtp_host' => 'smtp.example.com', 'smtp_encryption' => 'starttls'], 'encrypted'],
	['encryption: none to another machine (Q-S1)', ['smtp_host' => 'smtp.example.com', 'smtp_encryption' => 'none'], 'same machine'],
	['user name: control character',  ['smtp_host' => 'smtp.example.com', 'smtp_username' => "me\x01"], 'user name'],
	['user name without a password',  ['smtp_host' => 'smtp.example.com', 'smtp_username' => 'me@example.com'], 'password'],
	['certificate list: missing file', ['smtp_host' => 'smtp.example.com', 'smtp_cafile' => $basePath . '/no-such-cacert.pem'], 'certificate list'],
	['cron: unknown mode',            ['cron_mode' => 'hourly'],                               'scheduled work'],
] as [$why, $over, $needle])
	{
	$r = MailSetup::fromForm($form($over), '', $url, true);
	$check('form refused: ' . $why, $has($r, $needle) && $r['config'] === null, json_encode($r['errors']));
	}

$r = MailSetup::fromForm($form(), '', $url, false);
$check('form refused: mail() switched off and no SMTP', $has($r, 'switched off') && $r['config'] === null);

$r = MailSetup::fromForm($form(['smtp_host' => 'smtp.example.com']), '', $url, false);
$check('form: mail() switched off is fine with SMTP', $r['errors'] === []);

$r = MailSetup::fromForm($form(['mail_from_name' => '']), '', $url, true);
$check('form: blank From name becomes BlueFusionMetrics', $r['mail']['from_name'] === 'BlueFusionMetrics');

$r = MailSetup::fromForm(['mail_from' => ['a@b.c'], 'cron_mode' => 'bfm'], '', $url, true);
$check('form: a list where text belongs is treated as blank, not a crash', $has($r, 'From address'));

$check('defaultFrom: noreply@ + app.url host', MailSetup::defaultFrom('https://PM.Example.com/sub') === 'noreply@pm.example.com');
$check('defaultFrom: nothing for a dotless host', MailSetup::defaultFrom('http://localhost') === '');
$check('cronLine: names bin/cron.php', str_starts_with(MailSetup::cronLine($basePath), '* * * * * php ') && str_contains(MailSetup::cronLine($basePath), 'cron.php'));
$check('skipped(): transport none only', MailSetup::skipped() === ['transport' => 'none']);

// ===========================================================================
// Composer and test button
// ===========================================================================

$engine   = new Engine(new ThemeResolver($basePath, 'default'), new Compiler(), $basePath . '/storage/cache/templates');
$composer = new MailComposer($engine, 'Install Test', 'https://pm.example.com/');

$m = $composer->compose('test', 'j@example.com', 'mail/test');
$check('composer: subject from the template with the site name', $m->subject === 'Test message from Install Test', $m->subject);
$check('composer: site link from app.url, trailing slash removed', str_contains($m->html, 'href="https://pm.example.com"'));
$check('composer: automatic text copy', str_contains($m->text, 'It works'));

$okForm = MailSetup::fromForm($form(), '', $url, true)['config'];
$bad    = MailSetup::sendTest($okForm, $composer, 'not an address');
$check('test: bad address refused in plain words', !$bad['ok'] && str_contains($bad['text'], 'not a usable'));

// A closed port on this machine: SMTP fails fast and the test says so. No
// fallback to mail() is tried (that would report "sent").
$closed = MailSetup::fromForm($form(['smtp_host' => '127.0.0.1', 'smtp_port' => '1', 'smtp_encryption' => 'none']), '', $url, true)['config'];
$t0     = microtime(true);
$res    = MailSetup::sendTest($closed, $composer, 'j@example.com');
$check('test: SMTP to a closed port -> "Not sent." with the reason', !$res['ok'] && str_starts_with($res['text'], 'Not sent.'), $res['text']);
$check('test: no fallback to mail() (it would have said "accepted")', !str_contains($res['text'], 'accepted'));
$check('test: fails quickly (connection refused, not a timeout)', microtime(true) - $t0 < 10);

// Mailpit on this machine (L830): a real send through the test button's path.
$probe = @fsockopen('127.0.0.1', 1025, $en, $es, 1.0);

if ($probe === false)
	{
	$skip[] = 'Mailpit not running on 127.0.0.1:1025 -- real test send skipped';
	}
else
	{
	fclose($probe);
	$pit = MailSetup::fromForm($form(['smtp_host' => '127.0.0.1', 'smtp_port' => '1025', 'smtp_encryption' => 'none']), '', $url, true)['config'];
	$res = MailSetup::sendTest($pit, $composer, 'install-selftest@example.test');
	$check('test: real SMTP send to Mailpit accepted, in plain words', $res['ok'] && str_contains($res['text'], 'accepted the test message'), $res['text']);
	}

// ===========================================================================
// Report
// ===========================================================================

echo 'install-selftest (PHP ' . PHP_VERSION . "): {$ok} passed, " . count($fail) . ' failed';
echo $skip === [] ? "\n" : ', ' . count($skip) . " skipped\n";

foreach ($skip as $s)
	{
	echo "  SKIP: {$s}\n";
	}
foreach ($fail as $f)
	{
	echo "  FAIL: {$f}\n";
	}

exit($fail === [] ? 0 : 1);
