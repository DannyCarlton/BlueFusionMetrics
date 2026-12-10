<?php
declare(strict_types=1);

/**
 * The item bin from the command line (C2 plan section 12), for a server
 * owner: what is in it, restore, or remove for good now.
 *
 *   php bin\item-bin.php --list [--project=<id>] [--account=<slug>]
 *   php bin\item-bin.php --restore=<id>       out of the bin
 *   php bin\item-bin.php --purge=<id> --title="exact item title"
 *                                             removed for good, now
 *
 * --list also shows comments deleted one by one on items (C3), and files
 * deleted one by one from items (C4 step 16), each with the day it goes
 * for good. Those files are restored and removed with file-bin.php.
 *
 * The same rules as the pages (only the item that was clicked into the bin
 * can be restored or removed; --purge needs the title typed exactly).
 * Projects in the bin are project-bin.php's. Logged by 'bin/item-bin.php'.
 * Exit: 0 done; 1 refused; 2 usage or setup.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("item-bin is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Cli\ToolContext;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Items\ItemRefused;
use Bfm\Core\Projects\ProjectTree;

$usage = "Usage: php bin\\item-bin.php --list [--project=<id>] | --restore=<id> | --purge=<id> --title=\"exact title\"\n"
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
	$tool = ToolContext::open($basePath, 'bin/item-bin.php', $opts['account'] ?? null);
	}
catch (\RuntimeException $e)
	{
	fwrite(STDERR, $e->getMessage() . "\n");
	exit(2);
	}

$items  = $tool->items();
$action = $actions[0];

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
					continue;      // a binned project's items go with it (project-bin.php)
					}

				foreach ($items->binList($pid) as $r)
					{
					$any = true;
					fwrite(STDOUT, sprintf(
						"#%d  %s  in %s  (binned %s, removed for good after %s; %d item(s))\n",
						$r['id'], $r['title'], ProjectTree::path($tree, $pid), $r['deletedAt'], $r['removedOn'], $r['count'],
					));
					}

				foreach ($tool->comments()->binList($pid) as $c)
					{
					if ($c['kind'] !== 'item')
						{
						continue;
						}

					$any = true;
					fwrite(STDOUT, sprintf(
						"  comment #%d by %s on item #%d %s  (deleted %s, removed for good after %s): %s\n",
						$c['id'], $c['authorName'], $c['thingId'], $c['thingTitle'], $c['deletedAt'], $c['removedOn'], $c['excerpt'],
					));
					}

				foreach ($tool->files()->binList($pid)['files'] as $f)
					{
					if ($f['kind'] !== 'item')
						{
						continue;
						}

					$any = true;
					fwrite(STDOUT, sprintf(
						"  file #%d %s on item \"%s\"  (deleted %s, removed for good after %s; file-bin.php restores it)\n",
						$f['id'], $f['name'], (string) $f['onTitle'], $f['deletedAt'], $f['removedOn'],
					));
					}
				}

			if (!$any)
				{
				fwrite(STDOUT, "The item bin is empty.\n");
				}
			break;

		case 'restore':
			$n = $items->restore((int) $opts['restore']);
			fwrite(STDOUT, "Item #{$opts['restore']} is out of the bin: {$n} item(s).\n");
			break;

		case 'purge':
			$n = $items->purgeNow((int) $opts['purge'], $opts['title']);
			fwrite(STDOUT, "Removed for good: {$n} item(s).\n");
			break;
		}
	}
catch (ItemRefused $e)
	{
	fwrite(STDERR, $e->getMessage() . "\n");
	exit(1);
	}
catch (NotFound)
	{
	fwrite(STDERR, "No such item in that account.\n");
	exit(1);
	}

exit(0);
