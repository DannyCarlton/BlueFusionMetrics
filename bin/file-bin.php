<?php
declare(strict_types=1);

/**
 * The Files bin from the command line (C4 plan section 10), for a server
 * owner: what is in it, restore, or remove for good now.
 *
 *   php bin\file-bin.php --list [--project=<id>] [--account=<slug>]
 *   php bin\file-bin.php --restore=<id> [--folder]   out of the bin
 *   php bin\file-bin.php --purge=<id> --name="exact name" [--folder]
 *                                                    removed for good, now:
 *                                                    rows, then the stored
 *                                                    bytes after the commit
 *
 * --folder means the id is a folder's (with everything in it); without
 * it, a file's. The same rules as the pages: only what was deleted itself
 * (a file deleted one by one, or the folder that was clicked into the bin)
 * can be restored or removed; --purge needs the name typed exactly. Files
 * on items and comments are listed too: they are restored and removed
 * here the same way. A binned project's files go with it
 * (project-bin.php); a binned item's or discussion's go with them.
 * Logged by 'bin/file-bin.php'. Exit: 0 done; 1 refused; 2 usage or setup.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("file-bin is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Cli\ToolContext;
use Bfm\Core\Files\FileRefused;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Projects\ProjectTree;

$usage = "Usage: php bin\\file-bin.php --list [--project=<id>] | --restore=<id> [--folder] | --purge=<id> --name=\"exact name\" [--folder]\n"
	. "       [--account=<slug>]\n";

[$opts, $words] = ToolContext::args($argv);

foreach (array_keys($opts) as $k)
	{
	if (!in_array($k, ['list', 'project', 'restore', 'purge', 'name', 'folder', 'account', 'help'], true))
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
	|| ($actions[0] === 'list' && isset($opts['folder']))
	|| (isset($opts['folder']) && $opts['folder'] !== '')
	|| ($actions[0] === 'purge' && trim($opts['name'] ?? '') === '')
)
	{
	fwrite(isset($opts['help']) ? STDOUT : STDERR, $usage);
	exit(isset($opts['help']) ? 0 : 2);
	}

try
	{
	$tool = ToolContext::open($basePath, 'bin/file-bin.php', $opts['account'] ?? null);
	}
catch (\RuntimeException $e)
	{
	fwrite(STDERR, $e->getMessage() . "\n");
	exit(2);
	}

$files  = $tool->files();
$action = $actions[0];
$what   = isset($opts['folder']) ? 'folder' : 'file';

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
					continue;      // a binned project's files go with it (project-bin.php)
					}

				$bin = $files->binList($pid);

				foreach ($bin['folders'] as $f)
					{
					$any = true;
					fwrite(STDOUT, sprintf(
						"folder #%d  %s  in %s  (%d file(s); binned %s by %s, removed for good after %s)\n",
						$f['id'], $f['name'], ProjectTree::path($tree, $pid), $f['files'], $f['deletedAt'], $f['deletedByName'], $f['removedOn'],
					));
					}

				foreach ($bin['files'] as $f)
					{
					$any = true;
					fwrite(STDOUT, sprintf(
						"file #%d  %s  in %s%s  (binned %s by %s, removed for good after %s)\n",
						$f['id'], $f['name'], ProjectTree::path($tree, $pid),
						$f['onTitle'] !== null ? ', on ' . $f['kind'] . ' "' . $f['onTitle'] . '"' : '',
						$f['deletedAt'], $f['deletedByName'], $f['removedOn'],
					));
					}
				}

			if (!$any)
				{
				fwrite(STDOUT, "The Files bin is empty.\n");
				}
			break;

		case 'restore':
			$what === 'folder' ? $files->restoreFolder((int) $opts['restore']) : $files->restoreFile((int) $opts['restore']);
			fwrite(STDOUT, ucfirst($what) . " #{$opts['restore']} is out of the bin.\n");
			break;

		case 'purge':
			$files->purgeNow($what, (int) $opts['purge'], $opts['name']);
			fwrite(STDOUT, 'Removed for good' . ($what === 'folder' ? ', with everything in it' : '') . ".\n");
			break;
		}
	}
catch (FileRefused $e)
	{
	fwrite(STDERR, ($e->fields !== [] ? implode(' ', $e->fields) : $e->getMessage()) . "\n");
	exit(1);
	}
catch (NotFound)
	{
	fwrite(STDERR, "No such {$what} in the bin of that account.\n");
	exit(1);
	}

exit(0);
