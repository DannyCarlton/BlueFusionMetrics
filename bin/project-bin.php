<?php
declare(strict_types=1);

/**
 * The project bin from the command line (C1 plan section 12), for a server
 * owner: what is in it, restore, put in, or remove for good now.
 *
 *   php bin\project-bin.php --list [--account=<slug>]
 *   php bin\project-bin.php --delete=<id>       into the bin
 *   php bin\project-bin.php --restore=<id>      out of the bin
 *   php bin\project-bin.php --purge=<id> --name="exact project name"
 *                                               removed for good, now
 *
 * The same rules as the pages (only the project that was binned can be
 * restored, P-3 A; --purge only for a project in the bin, and the name
 * must match). Logged by 'bin/project-bin.php'.
 * Exit: 0 done; 1 refused; 2 usage or setup.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("project-bin is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Cli\ToolContext;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Projects\ProjectRefused;

$usage = "Usage: php bin\\project-bin.php --list | --delete=<id> | --restore=<id> | --purge=<id> --name=\"exact name\"\n"
	. "       [--account=<slug>]\n";

[$opts, $words] = ToolContext::args($argv);

foreach (array_keys($opts) as $k)
	{
	if (!in_array($k, ['list', 'delete', 'restore', 'purge', 'name', 'account', 'help'], true))
		{
		fwrite(STDERR, "Unknown option --{$k}\n" . $usage);
		exit(2);
		}
	}

$actions = array_values(array_intersect(['list', 'delete', 'restore', 'purge'], array_keys($opts)));

if (isset($opts['help']) || $words !== [] || count($actions) !== 1
	|| ($actions[0] !== 'list' && preg_match('/\A[1-9][0-9]*\z/', $opts[$actions[0]]) !== 1)
	|| ($actions[0] === 'purge' && trim($opts['name'] ?? '') === '')
)
	{
	fwrite(isset($opts['help']) ? STDOUT : STDERR, $usage);
	exit(isset($opts['help']) ? 0 : 2);
	}

try
	{
	$tool = ToolContext::open($basePath, 'bin/project-bin.php', $opts['account'] ?? null);
	}
catch (\RuntimeException $e)
	{
	fwrite(STDERR, $e->getMessage() . "\n");
	exit(2);
	}

$projects = $tool->projects();
$action   = $actions[0];

try
	{
	switch ($action)
		{
		case 'list':
			$rows = $projects->binList();

			if ($rows === [])
				{
				fwrite(STDOUT, "The bin is empty.\n");
				}

			foreach ($rows as $r)
				{
				fwrite(STDOUT, sprintf(
					"#%d  %s  (binned %s UTC, removed for good after %s UTC)%s\n",
					$r['id'], $r['path'], $r['deletedAt'], $r['removedOn'],
					$r['withParent'] ? '  [inside another binned project]' : '',
				));
				}
			break;

		case 'delete':
			$projects->delete((int) $opts['delete']);
			fwrite(STDOUT, "Project #{$opts['delete']} is in the bin, with everything inside it.\n");
			break;

		case 'restore':
			$projects->restore((int) $opts['restore']);
			fwrite(STDOUT, "Project #{$opts['restore']} is out of the bin, with everything that went in with it.\n");
			break;

		case 'purge':
			$n = $projects->purgeNow((int) $opts['purge'], $opts['name']);
			fwrite(STDOUT, "Removed for good: {$n} project(s).\n");
			break;
		}
	}
catch (ProjectRefused $e)
	{
	fwrite(STDERR, $e->getMessage() . "\n");
	exit(1);
	}
catch (NotFound)
	{
	fwrite(STDERR, "No such project in that account.\n");
	exit(1);
	}

exit(0);
