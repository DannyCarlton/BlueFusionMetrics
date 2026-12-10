<?php
declare(strict_types=1);

/**
 * Gives or takes a site role, sets a person's Limit, or shows what they
 * hold (B3 plan section 12). The "why" page (Part 2) does the same in a
 * browser; C8 brings the user pages.
 *
 *   php bin\set-role.php <login-name> [--give=<site role>] [--take=<site role>]
 *       [--limit=<Limit>] [--account=<slug>]
 *   php bin\set-role.php <login-name>            shows site roles and Limit
 *
 * Each change is logged by 'bin/set-role.php'.
 * Exit: 0 done (or nothing to change); 1 refused; 2 usage or setup.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("set-role is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Cli\ToolContext;
use Bfm\Core\Permissions\RoleRefused;

$usage = "Usage: php bin\\set-role.php <login-name> [--give=<site role>] [--take=<site role>] [--limit=<Limit>] [--account=<slug>]\n";

[$opts, $words] = ToolContext::args($argv);

foreach (array_keys($opts) as $k)
	{
	if (!in_array($k, ['give', 'take', 'limit', 'account', 'help'], true))
		{
		fwrite(STDERR, "Unknown option --{$k}\n" . $usage);
		exit(2);
		}
	}

if (isset($opts['help']) || count($words) !== 1)
	{
	fwrite(isset($opts['help']) ? STDOUT : STDERR, $usage);
	exit(isset($opts['help']) ? 0 : 2);
	}

try
	{
	$tool = ToolContext::open($basePath, 'bin/set-role.php', $opts['account'] ?? null);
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

$roles = $tool->roles();
$said  = [];

try
	{
	foreach (['give' => 'site', 'take' => 'site', 'limit' => 'limit'] as $opt => $scope)
		{
		if (!isset($opts[$opt]))
			{
			continue;
			}

		$id = $tool->roleId($scope, $opts[$opt]);

		if ($id === null)
			{
			throw new RoleRefused('No ' . ($scope === 'site' ? 'site role' : 'Limit') . " called \"{$opts[$opt]}\".");
			}

		$changed = match ($opt)
			{
			'give'  => $roles->giveSiteRole($userId, $id),
			'take'  => $roles->takeSiteRole($userId, $id),
			default => $roles->setLimit($userId, $id),
			};

		$said[] = match ($opt)
			{
			'give'  => $changed ? "gave {$opts[$opt]}" : "already had {$opts[$opt]}",
			'take'  => $changed ? "took {$opts[$opt]}" : "did not have {$opts[$opt]}",
			default => $changed ? "Limit now {$opts[$opt]}" : "Limit was already {$opts[$opt]}",
			};
		}
	}
catch (RoleRefused $e)
	{
	fwrite(STDERR, $e->getMessage() . "\n");
	exit(1);
	}

// What they hold now.
$facts = $tool->engine()->facts($userId);
$names = [];
foreach ($facts['siteRoleIds'] ?? [] as $rid)
	{
	$names[] = $tool->engine()->role($rid)['name'] ?? ('#' . $rid);
	}
$limit = $facts['limitId'] === null ? 'none' : ($tool->engine()->role($facts['limitId'])['name'] ?? '#' . $facts['limitId']);

if ($said !== [])
	{
	fwrite(STDOUT, ucfirst(implode('; ', $said)) . ".\n");
	}

fwrite(STDOUT, "{$words[0]}: " . ($facts['owner'] ? 'Owner; ' : '')
	. 'site roles ' . ($names === [] ? 'none' : implode(', ', $names)) . "; Limit {$limit}.\n");
exit(0);
