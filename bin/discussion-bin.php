<?php
declare(strict_types=1);

/**
 * The discussion bin from the command line (C3 plan section 10), for a
 * server owner: what is in it, restore, or remove for good now.
 *
 *   php bin\discussion-bin.php --list [--project=<id>] [--account=<slug>]
 *   php bin\discussion-bin.php --restore=<id>      out of the bin
 *   php bin\discussion-bin.php --purge=<id> --title="exact title"
 *                                                 removed for good, now,
 *                                                 with every comment in it
 *
 * --list also shows files deleted one by one from comments (C4 step 16),
 * each with the day it goes for good; file-bin.php restores and removes
 * them.
 *
 * The same rules as the pages (--purge needs the title typed exactly).
 * A binned project's discussions go with it (project-bin.php). Logged by
 * 'bin/discussion-bin.php'. Exit: 0 done; 1 refused; 2 usage or setup.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("discussion-bin is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Cli\ToolContext;
use Bfm\Core\Comments\CommentRefused;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Projects\ProjectTree;

$usage = "Usage: php bin\\discussion-bin.php --list [--project=<id>] | --restore=<id> | --purge=<id> --title=\"exact title\"\n"
	. "       [--account=<slug>]\n";

[$opts, $words] = ToolContext::args($argv);

foreach (array_keys($opts) as $k)
	{
	if (!in_array($k, ['list', 'project', 'restore', 'purge', 'title', 'account', 'help'], true))
		{
		fwrite(STDERR, "Unknown option --{$k}\n" . $usage);
		exit(2);
		}
	}

$actions = array_values(array_intersect(['list', 'restore', 'purge'], array_keys($opts)));
$isId    = static fn (string $v): bool => preg_match('/\A[1-9][0-9]*\z/', $v) === 1;

if (isset($opts['help']) || $words !== [] || count($actions) !== 1
	|| ($actions[0] !== 'list' && !$isId($opts[$actions[0]]))
	|| ($actions[0] === 'list' && isset($opts['project']) && !$isId($opts['project']))
	|| ($actions[0] === 'purge' && trim($opts['title'] ?? '') === '')
)
	{
	fwrite(isset($opts['help']) ? STDOUT : STDERR, $usage);
	exit(isset($opts['help']) ? 0 : 2);
	}

try
	{
	$tool = ToolContext::open($basePath, 'bin/discussion-bin.php', $opts['account'] ?? null);
	}
catch (\RuntimeException $e)
	{
	fwrite(STDERR, $e->getMessage() . "\n");
	exit(2);
	}

$discussions = $tool->discussions();
$action      = $actions[0];

try
	{
	switch ($action)
		{
		case 'list':
			$tree     = $tool->engine()->projects();
			$projects = isset($opts['project']) ? [(int) $opts['project']] : array_keys($tree);
			$any      = false;

			foreach ($projects as $pid)
				{
				if (!isset($tree[$pid]) || ProjectTree::firstWith($tree, $pid, 'deletedAt') !== null)
					{
					continue;
					}

				foreach ($discussions->binList($pid) as $r)
					{
					$any = true;
					fwrite(STDOUT, sprintf(
						"#%d  %s  in %s  (binned %s, removed for good after %s)\n",
						$r['id'], $r['title'], ProjectTree::path($tree, $pid), $r['deletedAt'], $r['removedOn'],
					));
					}

				foreach ($tool->files()->binList($pid)['files'] as $f)
					{
					if ($f['kind'] !== 'comment')
						{
						continue;
						}

					$any = true;
					fwrite(STDOUT, sprintf(
						"  file #%d %s on a comment in \"%s\"  (deleted %s, removed for good after %s; file-bin.php restores it)\n",
						$f['id'], $f['name'], (string) $f['onTitle'], $f['deletedAt'], $f['removedOn'],
					));
					}
				}

			if (!$any)
				{
				fwrite(STDOUT, "The discussion bin is empty.\n");
				}
			break;

		case 'restore':
			$discussions->restore((int) $opts['restore']);
			fwrite(STDOUT, "Discussion #{$opts['restore']} is out of the bin.\n");
			break;

		case 'purge':
			$n = $discussions->purgeNow((int) $opts['purge'], $opts['title']);
			fwrite(STDOUT, "Removed for good, with {$n} comment(s).\n");
			break;
		}
	}
catch (CommentRefused $e)
	{
	fwrite(STDERR, $e->getMessage() . "\n");
	exit(1);
	}
catch (NotFound)
	{
	fwrite(STDERR, "No such discussion in that account.\n");
	exit(1);
	}

exit(0);
