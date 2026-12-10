<?php
declare(strict_types=1);

/**
 * Makes a project from the command line (B3 plan section 12; C1 plan
 * section 12). The named creator becomes its Lead.
 *
 *   php bin\add-project.php --name="Project name" --creator=<login-name>
 *       [--parent=<project id>] [--open] [--levels=<set>] [--statuses=<set>]
 *       [--account=<slug>]
 *
 * --levels / --statuses name a ready-made set (core/Projects/preset-sets.php:
 * levels project, course; statuses general, school, client). Without them
 * a sub-project copies its parent's, a top-level project gets Project and
 * General.
 *
 * Prints the new project's id. Logged by 'bin/add-project.php'.
 * Exit: 0 made; 1 refused; 2 usage or setup.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("add-project is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Cli\ToolContext;
use Bfm\Core\Permissions\RoleRefused;
use Bfm\Core\Projects\ProjectRefused;

$usage = "Usage: php bin\\add-project.php --name=\"Project name\" --creator=<login-name> [--parent=<id>] [--open]\n"
	. "       [--levels=<set>] [--statuses=<set>] [--account=<slug>]\n";

[$opts, $words] = ToolContext::args($argv);

foreach (array_keys($opts) as $k)
	{
	if (!in_array($k, ['name', 'creator', 'parent', 'open', 'levels', 'statuses', 'account', 'help'], true))
		{
		fwrite(STDERR, "Unknown option --{$k}\n" . $usage);
		exit(2);
		}
	}

if (isset($opts['help']) || $words !== [] || trim($opts['name'] ?? '') === '' || ($opts['creator'] ?? '') === ''
	|| (isset($opts['parent']) && preg_match('/\A[1-9][0-9]*\z/', $opts['parent']) !== 1)
)
	{
	fwrite(isset($opts['help']) ? STDOUT : STDERR, $usage);
	exit(isset($opts['help']) ? 0 : 2);
	}

try
	{
	$tool = ToolContext::open($basePath, 'bin/add-project.php', $opts['account'] ?? null);
	}
catch (\RuntimeException $e)
	{
	fwrite(STDERR, $e->getMessage() . "\n");
	exit(2);
	}

$creator = $tool->userId($opts['creator']);

if ($creator === null)
	{
	fwrite(STDERR, "No user has the login name \"{$opts['creator']}\" in that account.\n");
	exit(1);
	}

$input = [
	'name'       => $opts['name'],
	'visibility' => isset($opts['open']) ? 'open' : 'members',
	];

if (isset($opts['levels']))
	{
	$input['level_preset'] = $opts['levels'];
	}

if (isset($opts['statuses']))
	{
	$input['status_preset'] = $opts['statuses'];
	}

try
	{
	$id = $tool->projects()->create($input, isset($opts['parent']) ? (int) $opts['parent'] : null, $creator);
	}
catch (ProjectRefused | RoleRefused $e)
	{
	$fields = $e instanceof ProjectRefused && $e->fields !== [] ? "\n  " . implode("\n  ", $e->fields) : '';
	fwrite(STDERR, $e->getMessage() . $fields . "\n");
	exit(1);
	}

fwrite(STDOUT, "Made project #{$id} \"" . trim($opts['name']) . "\"" . (isset($opts['parent']) ? " inside #{$opts['parent']}" : '')
	. (isset($opts['open']) ? ', open' : ', members-only') . "; {$opts['creator']} is its Lead.\n");
exit(0);
