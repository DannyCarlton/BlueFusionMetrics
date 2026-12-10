<?php
declare(strict_types=1);

/**
 * Sets or clears a user's contact address from the command line (B2 step 8,
 * plan section 7; J1, H8, I4 step 5).
 *
 * The same change as the contact form on a person's People page. Needs
 * shell access to the server, which is the whole of its security: there is
 * no web path to this.
 *
 *   php bin\set-contact.php <login-name> <address> --confirmed           [--account=<slug>]
 *   php bin\set-contact.php <login-name> <address> --send-confirmation   [--account=<slug>]
 *   php bin\set-contact.php <login-name> --clear                         [--account=<slug>]
 *
 * Setting an address needs exactly one of the two flags, so the choice is
 * always deliberate:
 *
 *   --confirmed          used at once, confirmed (the owner vouches for it):
 *                        the page's "Mark it confirmed"
 *   --send-confirmation  a confirmation link sent to it now (the page's
 *                        "Send a confirmation link", B2's way): with no
 *                        confirmed address it is used at once, unconfirmed;
 *                        with a confirmed one it waits until the link is
 *                        clicked and the old one keeps working. Needs mail.
 *   --clear              removed (the page's "Remove the address")
 *
 * C8 step 14 (decision 31): PeopleService::setContact() does the change
 * (ToolContext::people()), so the tool and the page can never disagree.
 * With --confirmed and --clear: every confirmation and Undo link of the
 * user is canceled (an Undo link would let whoever holds the old mailbox
 * reverse the change and set the password), reset links too when a
 * confirmed address goes, and the old confirmed address is told, WITHOUT
 * Undo (decision 13 A). Logged as 'user.contact_set' by
 * 'bin/set-contact.php', in the same transaction. Addresses are stored as
 * the People pages store them (lower case).
 *
 * --account is needed only when the install has more than one account.
 *
 * Exit: 0 done; 1 refused (no such user, bad address, mail needed); 2 usage
 * or setup.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("set-contact is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Auth\ContactService;
use Bfm\Core\Auth\CredentialStore;
use Bfm\Core\Auth\LoginName;
use Bfm\Core\Cli\ToolContext;
use Bfm\Core\People\PeopleRefused;
use Bfm\Core\People\PeopleService;

$usage = "Usage:\n"
	. "  php bin\\set-contact.php <login-name> <address> --confirmed [--account=<slug>]\n"
	. "  php bin\\set-contact.php <login-name> <address> --send-confirmation [--account=<slug>]\n"
	. "  php bin\\set-contact.php <login-name> --clear [--account=<slug>]\n";

// ------------------------------------------------------------------ arguments

$positional = [];
$slug       = null;
$flags      = [];

foreach (array_slice($argv, 1) as $arg)
	{
	if (str_starts_with($arg, '--account='))
		{
		$slug = substr($arg, strlen('--account='));
		}
	elseif (in_array($arg, ['--confirmed', '--send-confirmation', '--clear'], true))
		{
		$flags[$arg] = true;
		}
	elseif ($arg === '--help' || $arg === '-h')
		{
		fwrite(STDOUT, $usage);
		exit(0);
		}
	elseif (!str_starts_with($arg, '--') && count($positional) < 2)
		{
		$positional[] = $arg;
		}
	else
		{
		fwrite(STDERR, "Unknown argument: {$arg}\n" . $usage);
		exit(2);
		}
	}

$clear = isset($flags['--clear']);
$modes = array_values(array_intersect(array_keys($flags), ['--confirmed', '--send-confirmation']));

if ($positional === [])
	{
	fwrite(STDERR, $usage);
	exit(2);
	}

if ($clear)
	{
	if (count($positional) !== 1 || $modes !== [])
		{
		fwrite(STDERR, "--clear takes the login name only, and no --confirmed or --send-confirmation.\n" . $usage);
		exit(2);
		}
	$address = null;
	}
else
	{
	if (count($positional) !== 2)
		{
		fwrite(STDERR, "Give the login name and the address (or --clear).\n" . $usage);
		exit(2);
		}
	if (count($modes) !== 1)
		{
		fwrite(STDERR, "Say exactly one of --confirmed or --send-confirmation.\n" . $usage);
		exit(2);
		}
	$address = trim($positional[1]);
	}

$loginName = LoginName::normalize($positional[0]);

if (!LoginName::isValid($loginName))
	{
	fwrite(STDERR, "\"{$positional[0]}\" is not a valid login name (it looks like an email address).\n");
	exit(2);
	}

if ($address !== null)
	{
	$problem = ContactService::addressProblem($address);
	if ($problem !== null)
		{
		fwrite(STDERR, $problem . " Nothing was changed.\n");
		exit(1);
		}
	}

// ------------------------------------------------------------------ database

try
	{
	$tool = ToolContext::open($basePath, 'bin/set-contact.php', $slug);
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

$users = new CredentialStore($tool->pdo, $tool->tenant);
$user  = $users->findForLogin($loginName);

if ($user === null)
	{
	fwrite(STDERR, "No user has the login name \"{$loginName}\" in that account.\n");
	exit(1);
	}

$people  = $tool->people();
$sending = !$clear && $modes[0] === '--send-confirmation';

if ($sending && !$people->mailIsSetUp())
	{
	fwrite(STDERR, "Mail is not set up on this site, so no confirmation can be sent. Use --confirmed instead. Nothing was changed.\n");
	exit(1);
	}

// ------------------------------------------------------------------ store

$links = static function () use ($tool, $user): int
	{
	$s = $tool->pdo->prepare("SELECT COUNT(*) FROM email_tokens WHERE account_id = :a AND user_id = :u AND purpose IN ('contact_confirm', 'contact_undo', 'reset')");
	$s->execute(['a' => $tool->accountId, 'u' => $user['id']]);

	return (int) $s->fetchColumn();
	};

$before    = $users->contactState($user['id']);
$linksWere = $links();

try
	{
	$code = $people->setContact($user['id'], $address, $clear ? 'remove' : ($sending ? 'send' : 'confirmed'), true);
	}
catch (PeopleRefused $e)
	{
	fwrite(STDERR, $e->getMessage() . " Nothing was changed.\n");
	exit(1);
	}

$after    = $users->contactState($user['id']);
$newLink  = $sending && in_array($code, [PeopleService::MAIL_SENT, PeopleService::MAIL_RETRYING], true) ? 1 : 0;
$canceled = max(0, $linksWere - ($links() - $newLink));

$was = $before === null || $before['email'] === null
	? 'none'
	: $before['email'] . ($before['verified'] ? ' (confirmed)' : ' (not confirmed)');

if ($before !== null && $before['pending'] !== null && ($after['pending'] ?? null) !== $before['pending'])
	{
	$was .= '; pending change to ' . $before['pending'] . ' dropped';
	}

if ($clear)
	{
	fwrite(STDOUT, "Contact address of {$loginName} removed (was: {$was}).");
	}
elseif (!$sending)
	{
	fwrite(STDOUT, "Contact address of {$loginName} set to " . ($after['email'] ?? $address) . ", confirmed (was: {$was}).");
	}
elseif (($after['pending'] ?? null) !== null)
	{
	fwrite(STDOUT, "Contact address of {$loginName}: {$after['pending']} is waiting, not confirmed yet; {$after['email']} keeps working until the link is clicked (was: {$was}).");
	}
else
	{
	fwrite(STDOUT, "Contact address of {$loginName} set to " . ($after['email'] ?? $address) . ", not confirmed yet (was: {$was}).");
	}

fwrite(STDOUT, $canceled > 0 ? " {$canceled} emailed link(s) canceled.\n" : "\n");

if ($sending)
	{
	$to = (string) ($after['pending'] ?? $after['email'] ?? $address);

	fwrite(STDOUT, match ($code)
		{
		PeopleService::MAIL_SENT     => "Confirmation link sent to {$to}. It works for " . $people->confirmFor() . ".\n",
		PeopleService::MAIL_RETRYING => "The confirmation link could not be sent just now; it stays queued and is tried again for 30 minutes.\n",
		'unchanged'                  => "That address is already the confirmed one; nothing was sent.\n",
		default                      => "The confirmation link could not be sent. Check the mail settings, then run this again.\n",
		});
	}

if ($user['active'] === false)
	{
	fwrite(STDOUT, "Note: this user is disabled.\n");
	}

exit(0);
