<?php
declare(strict_types=1);

/**
 * Sets a user's password from the command line (B1 plan section 6).
 *
 * The way back in for an admin who has forgotten their own password, and
 * the same change as "Set a password" on a person's People page. Needs
 * shell access to the server, which is the whole of its security: there is
 * no web path to this.
 *
 *   php bin\set-password.php <login-name> [--account=<slug>]
 *
 * --account is needed only when the install has more than one account.
 *
 * The new password is read from standard input:
 *   - typed at a terminal: asked for twice. Windows has no portable way to
 *     hide typing, so the characters ARE shown; clear the screen afterwards.
 *   - piped in: the first line is the password (no second copy).
 * It must pass the same PasswordPolicy as the web form.
 *
 * C8 step 14: the change is PeopleService::setPassword() (ToolContext::
 * people()), the code the People page uses, so the two can never disagree:
 * the hash is stored and password_changed_at stamped, EVERY login of that
 * user is ended, any lockout on the name is cleared, any reset or
 * invitation link is canceled, and it is logged as 'user.password_set' by
 * 'bin/set-password.php', in the same transaction. Then "Your password was
 * changed", saying an administrator did it, is queued to the user's
 * confirmed contact address, if any (always sent; C6 Q15 A). A person whose
 * details were removed is refused.
 *
 * Exit: 0 set; 1 refused (no such user, policy, mismatch); 2 usage or setup.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("set-password is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Auth\CredentialStore;
use Bfm\Core\Auth\LoginName;
use Bfm\Core\Auth\PasswordPolicy;
use Bfm\Core\Cli\ToolContext;
use Bfm\Core\People\PeopleRefused;

$usage = "Usage: php bin\\set-password.php <login-name> [--account=<slug>]\n"
	. "The new password is read from standard input.\n";

// ------------------------------------------------------------------ arguments

$loginArg = null;
$slug     = null;

foreach (array_slice($argv, 1) as $arg)
	{
	if (str_starts_with($arg, '--account='))
		{
		$slug = substr($arg, strlen('--account='));
		}
	elseif ($arg === '--help' || $arg === '-h')
		{
		fwrite(STDOUT, $usage);
		exit(0);
		}
	elseif (!str_starts_with($arg, '--') && $loginArg === null)
		{
		$loginArg = $arg;
		}
	else
		{
		fwrite(STDERR, "Unknown argument: {$arg}\n" . $usage);
		exit(2);
		}
	}

if ($loginArg === null)
	{
	fwrite(STDERR, $usage);
	exit(2);
	}

$loginName = LoginName::normalize($loginArg);

if (!LoginName::isValid($loginName))
	{
	fwrite(STDERR, "\"{$loginArg}\" is not a valid login name (it looks like an email address).\n");
	exit(2);
	}

// ------------------------------------------------------------------ database

try
	{
	$tool = ToolContext::open($basePath, 'bin/set-password.php', $slug);
	}
catch (\RuntimeException $e)
	{
	fwrite(STDERR, $e->getMessage() . "\n");
	exit(2);
	}
catch (\Throwable $e)
	{
	fwrite(STDERR, "Cannot reach the database: " . $e->getMessage() . "\n");
	exit(2);
	}

$config = bfm_config();
$users  = new CredentialStore($tool->pdo, $tool->tenant);
$user   = $users->findForLogin($loginName);

if ($user === null)
	{
	fwrite(STDERR, "No user has the login name \"{$loginName}\" in that account.\n");
	exit(1);
	}

$profile = $users->profile($user['id']);

// ------------------------------------------------------------------ password

$readLine = static function (): ?string
	{
	$line = fgets(STDIN);
	return $line === false ? null : rtrim($line, "\r\n");
	};

$interactive = function_exists('stream_isatty') && stream_isatty(STDIN);

if ($interactive)
	{
	fwrite(STDOUT, "New password for {$loginName} (what you type IS shown on screen): ");
	$password = $readLine();
	fwrite(STDOUT, "Type it again: ");
	$again = $readLine();

	if ($password !== $again)
		{
		fwrite(STDERR, "The two passwords do not match. Nothing was changed.\n");
		exit(1);
		}
	}
else
	{
	$password = $readLine();
	}

if ($password === null || $password === '')
	{
	fwrite(STDERR, "No password was given. Nothing was changed.\n");
	exit(1);
	}

$problems = (new PasswordPolicy())->validate($password, [
	'login'   => $loginName,
	'contact' => (string) ($profile['contactEmail'] ?? ''),
	'name'    => (string) ($profile['displayName'] ?? ''),
	'host'    => (string) parse_url((string) ($config['app']['url'] ?? ''), PHP_URL_HOST),
]);

if ($problems !== [])
	{
	fwrite(STDERR, "Password refused. Nothing was changed.\n  " . implode("\n  ", $problems) . "\n");
	exit(1);
	}

// ------------------------------------------------------------------ store

// Whether a lockout record is cleared, for the message (setPassword clears it).
$attempts = $tool->pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE account_id = :a AND login_name = :l');
$attempts->execute(['a' => $tool->accountId, 'l' => $loginName]);
$cleared = (int) $attempts->fetchColumn();

try
	{
	$ended = $tool->people()->setPassword($user['id'], $password, false);
	}
catch (PeopleRefused $e)
	{
	fwrite(STDERR, $e->getMessage() . " Nothing was changed.\n");
	exit(1);
	}

$noticed = $profile !== null && $profile['contactEmail'] !== null && $profile['contactVerified']
	&& $tool->people()->mailIsSetUp();

fwrite(STDOUT, "Password set for {$loginName}. "
	. $ended . ($ended === 1 ? ' login' : ' logins') . ' ended'
	. ($cleared > 0 ? '; lockout cleared' : '')
	. ($noticed ? '; the user was mailed that an administrator changed it' : '; no notice mailed (no confirmed address, or no mail on this site)')
	. ".\n");

if ($user['active'] === false)
	{
	fwrite(STDOUT, "Note: this user is disabled, so the new password will not let them log in.\n");
	}

exit(0);
