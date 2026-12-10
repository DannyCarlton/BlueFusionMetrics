<?php
declare(strict_types=1);

/**
 * Rebuilds the search list from the source tables now (C7-BUILDPLAN.md
 * section 5; Q13 A). The list is a copy of the projects, items,
 * discussions, comments, files and folders: rebuilding loses nothing.
 *
 *   php bin\search-reindex.php [--account=<slug>] [--status]
 *
 * Without --account, every account, one after another. Each account's
 * build starts over, its log is read, and the build runs to the end with
 * a count as it goes. BFM Cron's sweep may run meanwhile; the account's
 * lock keeps the two apart (this waits up to 30 seconds for it).
 *
 * --status changes nothing: for each account, the word rules its list was
 * built with, its place in the log and how many entries are unread, whether
 * it is being built (and where the build has got to), and its row count.
 *
 * Writes nothing to the activity log (a derived copy is not a change).
 * Exit: 0 done; 1 an account's lock could not be had; 2 usage or setup.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("search-reindex is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Cli\ToolContext;
use Bfm\Core\Container;
use Bfm\Core\Search\SearchSweep;
use Bfm\Core\Search\SearchWords;

$usage = "Usage: php bin\\search-reindex.php [--account=<slug>] [--status]\n";

[$opts, $words] = ToolContext::args($argv);

foreach (array_keys($opts) as $k)
	{
	if (!in_array($k, ['account', 'status', 'help'], true))
		{
		fwrite(STDERR, "Unknown option --{$k}\n" . $usage);
		exit(2);
		}
	}

if (isset($opts['help']) || $words !== [] || (isset($opts['status']) && $opts['status'] !== '') || (isset($opts['account']) && $opts['account'] === ''))
	{
	fwrite(isset($opts['help']) ? STDOUT : STDERR, $usage);
	exit(isset($opts['help']) ? 0 : 2);
	}

try
	{
	$c = new Container();
	((require $basePath . '/core/services.php')(bfm_config()))($c);
	$pdo   = $c->get(\PDO::class);
	$sweep = $c->get(SearchSweep::class);
	}
catch (\Throwable $e)
	{
	fwrite(STDERR, 'Could not start: ' . $e->getMessage() . "\n");
	exit(2);
	}

// Accounts are install-wide, so this lookup is not tenant-scoped.
if (isset($opts['account']))
	{
	$s = $pdo->prepare('SELECT id, slug FROM accounts WHERE slug = :s');
	$s->execute(['s' => $opts['account']]);
	$accounts = $s->fetchAll(\PDO::FETCH_ASSOC);

	if ($accounts === [])
		{
		fwrite(STDERR, "No account with slug \"{$opts['account']}\".\n");
		exit(2);
		}
	}
else
	{
	$accounts = $pdo->query('SELECT id, slug FROM accounts ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
	}

if ($accounts === [])
	{
	fwrite(STDOUT, "There are no accounts.\n");
	exit(0);
	}

// ----------------------------------------------------------------- status

if (isset($opts['status']))
	{
	fwrite(STDOUT, 'Word rules now: ' . SearchWords::RULES . "\n");

	foreach ($accounts as $a)
		{
		$id    = (int) $a['id'];
		$state = $sweep->state($id);
		$rows  = $pdo->prepare('SELECT COUNT(*) FROM search_docs WHERE account_id = :a');
		$rows->execute(['a' => $id]);
		$docs  = (int) $rows->fetchColumn();

		if ($state === null)
			{
			fwrite(STDOUT, "  {$a['slug']}: never built (the sweep builds it on its next run); " . number_format($docs) . " rows\n");
			continue;
			}

		$unread = $pdo->prepare('SELECT COUNT(*) FROM activity_log WHERE account_id = :a AND id > :p');
		$unread->execute(['a' => $id, 'p' => (int) $state['last_log_id']]);

		$line = "  {$a['slug']}: rules {$state['rules']}, log read to entry {$state['last_log_id']} ("
			. number_format((int) $unread->fetchColumn()) . ' unread), ';
		$line .= $state['building'] === 'yes'
			? 'being built (at ' . ($state['build_kind'] ?? 'the start') . ' after ' . (int) $state['build_after_id'] . '), '
			: 'ready, ';

		fwrite(STDOUT, $line . number_format($docs) . " rows\n");
		}

	exit(0);
	}

// ---------------------------------------------------------------- rebuild

$failed = 0;

foreach ($accounts as $a)
	{
	$id    = (int) $a['id'];
	$start = microtime(true);
	fwrite(STDOUT, "{$a['slug']}: starting over\n");

	if (!$sweep->startOver($id))
		{
		fwrite(STDERR, "  {$a['slug']}: its search lock was busy for 30 seconds; try again.\n");
		$failed++;
		continue;
		}

	$shown = 0;
	$out   = $sweep->buildNow($id, static function (string $kind, int $sofar) use (&$shown): void
		{
		if ($sofar - $shown >= 2000)
			{
			fwrite(STDOUT, '  ' . number_format($sofar) . " things so far ({$kind})\n");
			$shown = $sofar;
			}
		});

	if ($out === null)
		{
		fwrite(STDERR, "  {$a['slug']}: its search lock was busy for 30 seconds; try again.\n");
		$failed++;
		continue;
		}

	$rows = $pdo->prepare('SELECT COUNT(*) FROM search_docs WHERE account_id = :a');
	$rows->execute(['a' => $id]);

	fwrite(STDOUT, '  done: ' . number_format($out['built']) . ' things read, ' . number_format($out['entries']) . ' log entries, '
		. number_format((int) $rows->fetchColumn()) . ' rows, ' . number_format(microtime(true) - $start, 1) . " s\n");
	}

exit($failed === 0 ? 0 : 1);
