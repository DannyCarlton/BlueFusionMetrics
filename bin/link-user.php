<?php
declare(strict_types=1);

/**
 * Makes or removes a "responsible for" link (Q2 C; B3 plan sections 7, 12):
 * the first person may then act for the second. Nobody is linked to
 * themselves or to an Owner. C8 brings the page.
 *
 *   php bin\link-user.php <responsible-login> <for-login> [--remove] [--account=<slug>]
 *
 * Logged by 'bin/link-user.php'. Removing a link switches off acting-for
 * at once for any login using it (checked on every request).
 * Exit: 0 done (or already so); 1 refused; 2 usage or setup.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("link-user is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Cli\ToolContext;
use Bfm\Core\Permissions\RoleRefused;

$usage = "Usage: php bin\\link-user.php <responsible-login> <for-login> [--remove] [--account=<slug>]\n";

[$opts, $words] = ToolContext::args($argv);

foreach (array_keys($opts) as $k)
	{
	if (!in_array($k, ['remove', 'account', 'help'], true))
		{
		fwrite(STDERR, "Unknown option --{$k}\n" . $usage);
		exit(2);
		}
	}

if (isset($opts['help']) || count($words) !== 2)
	{
	fwrite(isset($opts['help']) ? STDOUT : STDERR, $usage);
	exit(isset($opts['help']) ? 0 : 2);
	}

try
	{
	$tool = ToolContext::open($basePath, 'bin/link-user.php', $opts['account'] ?? null);
	}
catch (\RuntimeException $e)
	{
	fwrite(STDERR, $e->getMessage() . "\n");
	exit(2);
	}

$ids = [];
foreach ($words as $w)
	{
	$ids[] = $tool->userId($w);

	if (end($ids) === null)
		{
		fwrite(STDERR, "No user has the login name \"{$w}\" in that account.\n");
		exit(1);
		}
	}

try
	{
	$changed = isset($opts['remove'])
		? $tool->roles()->removeLink((int) $ids[0], (int) $ids[1])
		: $tool->roles()->addLink((int) $ids[0], (int) $ids[1]);
	}
catch (RoleRefused $e)
	{
	fwrite(STDERR, $e->getMessage() . "\n");
	exit(1);
	}

fwrite(STDOUT, isset($opts['remove'])
	? ($changed ? "{$words[0]} is no longer responsible for {$words[1]}.\n" : "There was no such link.\n")
	: ($changed ? "{$words[0]} is now responsible for {$words[1]}.\n" : "That link already existed.\n"));
exit(0);
