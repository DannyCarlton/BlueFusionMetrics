<?php
declare(strict_types=1);

/**
 * Makes a login (B3 plan section 12). For trying roles out before C8's
 * user pages; needs shell access to the server, like set-password.php.
 *
 *   php bin\add-user.php <login-name> --name="Display Name"
 *       [--role=<site role>] (default Member; "none" for no site role)
 *       [--limit=<Limit>]    (default Full)
 *       [--account=<slug>]
 *
 * The password is read from standard input, as set-password.php does, and
 * must pass the same PasswordPolicy. C8 step 14: made by PeopleService::
 * add() (ToolContext::people()), as the People page's "Type a starting
 * password" is; logged as 'user.created' by 'bin/add-user.php'.
 *
 * Exit: 0 made; 1 refused; 2 usage or setup.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("add-user is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Auth\LoginName;
use Bfm\Core\Auth\PasswordPolicy;
use Bfm\Core\Cli\ToolContext;
use Bfm\Core\People\PeopleRefused;
use Bfm\Core\Permissions\RoleRefused;

$usage = "Usage: php bin\\add-user.php <login-name> --name=\"Display Name\" [--role=Member|none] [--limit=Full] [--account=<slug>]\n"
	. "The password is read from standard input.\n";

[$opts, $words] = ToolContext::args($argv);

foreach (array_keys($opts) as $k)
	{
	if (!in_array($k, ['name', 'role', 'limit', 'account', 'help'], true))
		{
		fwrite(STDERR, "Unknown option --{$k}\n" . $usage);
		exit(2);
		}
	}

if (isset($opts['help']) || count($words) !== 1 || trim($opts['name'] ?? '') === '')
	{
	fwrite(isset($opts['help']) ? STDOUT : STDERR, $usage);
	exit(isset($opts['help']) ? 0 : 2);
	}

$login = LoginName::normalize($words[0]);

if (!LoginName::isValid($login))
	{
	fwrite(STDERR, "\"{$words[0]}\" is not a valid login name (it looks like an email address).\n");
	exit(2);
	}

try
	{
	$tool = ToolContext::open($basePath, 'bin/add-user.php', $opts['account'] ?? null);
	}
catch (\RuntimeException $e)
	{
	fwrite(STDERR, $e->getMessage() . "\n");
	exit(2);
	}

if ($tool->userId($login) !== null)
	{
	fwrite(STDERR, "A login named \"{$login}\" already exists in that account.\n");
	exit(1);
	}

$roleName  = $opts['role'] ?? 'Member';
$limitName = $opts['limit'] ?? 'Full';
$roleId    = strtolower($roleName) === 'none' ? null : $tool->roleId('site', $roleName);
$limitId   = $tool->roleId('limit', $limitName);

if ($roleId === null && strtolower($roleName) !== 'none')
	{
	fwrite(STDERR, "No site role called \"{$roleName}\".\n");
	exit(1);
	}

if ($limitId === null)
	{
	fwrite(STDERR, "No Limit called \"{$limitName}\".\n");
	exit(1);
	}

// ------------------------------------------------------------------ password
$line = fgets(STDIN);
$pw   = $line === false ? '' : rtrim($line, "\r\n");

$name     = trim($opts['name']);
$problems = (new PasswordPolicy())->validate($pw, [
	'login' => $login,
	'name'  => $name,
	'host'  => (string) parse_url((string) (bfm_config()['app']['url'] ?? ''), PHP_URL_HOST),
]);

if ($pw === '' || $problems !== [])
	{
	fwrite(STDERR, "Password refused. Nothing was made.\n  " . implode("\n  ", $problems ?: ['No password was given.']) . "\n");
	exit(1);
	}

// ------------------------------------------------------------------ make
// C8 step 14: PeopleService::add(), the code the People page's "Type a
// starting password" uses, so the two can never disagree.
try
	{
	$userId = $tool->people()->add($name, $login, null, $pw, false, $roleId === null ? [] : [$roleId], $limitId);
	}
catch (PeopleRefused | RoleRefused $e)
	{
	fwrite(STDERR, $e->getMessage() . "\n");
	exit(1);
	}

fwrite(STDOUT, "Made {$login} (#{$userId}): site role " . ($roleId === null ? 'none' : $roleName) . ", Limit {$limitName}.\n");
exit(0);
