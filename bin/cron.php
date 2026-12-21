<?php
declare(strict_types=1);

/**
 * BFM Cron from the command line (B2 plan section 5).
 *
 * For 'cron' => ['mode' => 'server']: the server's cron runs this every
 * minute, e.g.
 *
 *   * * * * * php /path/to/BlueFusionMetrics.com/bin/cron.php
 *
 * It also works in 'bfm' mode (the pages trigger sweeps too; the database
 * lock stops two sweeps overlapping, and each job keeps its own interval),
 * which makes it handy for running a sweep by hand.
 *
 * Prints what ran. Exit 0, or 1 when the database cannot be reached.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("cron.php is CLI only.\n");
	}

$basePath = dirname(__DIR__);

// While an update runs (updating/run.php is there), every other command waits (core/bootstrap.php), but the server's cron moves
// the update on: one the nightly job began (UPD Part 6), or one nobody has moved for 45 seconds (UpdateScreen::mayGoOn's rule),
// a step a minute, each in this fresh process. FIRST, and these lines stay as they are from version to version, as
// public/index.php's: during an update this file may be the old one or the new one.
if (is_file($basePath . '/updating/run.php'))
	{
	$run = require $basePath . '/updating/run.php';
	$j   = \Bfm\Core\Update\UpdateRun::journal($basePath);

	if ($j !== null && (($j['auto'] ?? false) === true || time() - (int) $j['last'] >= 45))
		{
		try
			{
			$now = $run->step(50);
			$say = $now === null ? 'a step is running already' : ($now['phase'] === 'done' ? 'done, the site is open' : 'next: ' . $now['phase']);
			}
		catch (\Throwable $e)
			{
			$say = 'this step stopped: ' . ($e instanceof \Bfm\Core\Update\UpdateRefused ? $e->getMessage() : get_class($e)) . '; the next minute tries again';
			}
		}
	else
		{
		$say = 'whoever began it is moving it on';
		}

	echo gmdate('Y-m-d H:i:s'), ' UTC, the site is being updated', $j === null ? '' : ' to ' . $j['to'], ': ', $say, "\n";
	exit(0);
	}

require $basePath . '/core/bootstrap.php';

use Bfm\Core\Container;
use Bfm\Core\Cron\CronConfig;
use Bfm\Core\Cron\Runner;

date_default_timezone_set('UTC');

$container = new Container();
((require $basePath . '/core/services.php')(bfm_config()))($container);

try
	{
	$runner = $container->get(Runner::class);
	$mode   = $container->get(CronConfig::class)->mode;
	$result = $runner->runDue();
	}
catch (\Throwable $e)
	{
	// The message only: never a trace (it can carry connection details).
	fwrite(STDERR, 'cron: ' . get_class($e) . ': ' . $e->getMessage() . "\n");
	exit(1);
	}

echo gmdate('Y-m-d H:i:s') . " UTC, cron mode '{$mode}'\n";

if ($result === null)
	{
	echo "another sweep is running; nothing done\n";
	}
elseif ($result === [])
	{
	echo "nothing due\n";
	}
else
	{
	foreach ($result as $name => $line)
		{
		echo "  {$name}: {$line}\n";
		}
	}

exit(0);
