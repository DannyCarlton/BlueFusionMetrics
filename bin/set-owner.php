<?php
declare(strict_types=1);

/**
 * Makes someone an Owner, or stops them being one (B3 plan sections 6, 12).
 * The last active Owner cannot stop being one. On the web only an Owner may
 * do this; here, shell access to the server is the proof, as for
 * set-password.php.
 *
 *   php bin\set-owner.php <login-name> --owner=yes|no [--account=<slug>]
 *
 * Logged by 'bin/set-owner.php'.
 * Exit: 0 done (or already so); 1 refused; 2 usage or setup.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("set-owner is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Cli\ToolContext;
use Bfm\Core\Permissions\RoleRefused;

$usage = "Usage: php bin\\set-owner.php <login-name> --owner=yes|no [--account=<slug>]\n";

[$opts, $words] = ToolContext::args($argv);

foreach (array_keys($opts) as $k)
	{
	if (!in_array($k, ['owner', 'account', 'help'], true))
		{
		fwrite(STDERR, "Unknown option --{$k}\n" . $usage);
		exit(2);
		}
	}

if (isset($opts['help']) || count($words) !== 1 || !in_array($opts['owner'] ?? '', ['yes', 'no'], true))
	{
	fwrite(isset($opts['help']) ? STDOUT : STDERR, $usage);
	exit(isset($opts['help']) ? 0 : 2);
	}

try
	{
	$tool = ToolContext::open($basePath, 'bin/set-owner.php', $opts['account'] ?? null);
	}
catch (\RuntimeException $e)
	{
	fwrite(STDERR, $e->getMessage() . "\n");
	exit(2);
	}

$userId = $tool->userId($words[0]);

if ($userId === null)
	{
	fwrite(STDERR, "No user has the login name \"{$words[0]}\" in that account.\n");
	exit(1);
	}

$owner = $opts['owner'] === 'yes';

try
	{
	$changed = $tool->roles()->setOwner($userId, $owner);
	}
catch (RoleRefused $e)
	{
	fwrite(STDERR, $e->getMessage() . "\n");
	exit(1);
	}

fwrite(STDOUT, $words[0] . ($changed ? ($owner ? ' is now an Owner.' : ' is no longer an Owner.') : ($owner ? ' was already an Owner.' : ' was not an Owner.')) . "\n");
exit(0);
