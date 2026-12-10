<?php
declare(strict_types=1);

/**
 * Removes old log entries now (C5 plan section 10), as the daily cleanup
 * does, by the account's "Keep the log for (days)" setting. Security
 * entries (roles, permissions, sign-in lockouts, settings, people) are
 * always kept. There is no bin for the log: what goes cannot be brought
 * back.
 *
 *   php bin\log-prune.php [--dry-run] [--account=<slug>]
 *
 * --dry-run prints how many entries would go, and their dates, and changes
 * nothing. With the setting at 0 (keep everything) it does nothing. The
 * setting is changed on the Settings page, which asks before lowering it;
 * this tool takes no day count of its own, so it can never remove more
 * than the page agreed to.
 *
 * Runs every batch to the end (the cleanup stops at 100,000 a run).
 * Logged by 'bin/log-prune.php': one log.pruned entry when anything went.
 * Exit: 0 done; 2 usage or setup.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("log-prune is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Cli\ToolContext;

$usage = "Usage: php bin\\log-prune.php [--dry-run] [--account=<slug>]\n";

[$opts, $words] = ToolContext::args($argv);

foreach (array_keys($opts) as $k)
	{
	if (!in_array($k, ['dry-run', 'account', 'help'], true))
		{
		fwrite(STDERR, "Unknown option --{$k}\n" . $usage);
		exit(2);
		}
	}

if (isset($opts['help']) || $words !== [] || (isset($opts['dry-run']) && $opts['dry-run'] !== ''))
	{
	fwrite(isset($opts['help']) ? STDOUT : STDERR, $usage);
	exit(isset($opts['help']) ? 0 : 2);
	}

try
	{
	$tool = ToolContext::open($basePath, 'bin/log-prune.php', $opts['account'] ?? null);
	}
catch (\RuntimeException $e)
	{
	fwrite(STDERR, $e->getMessage() . "\n");
	exit(2);
	}

$days      = $tool->setting('log.keep_days');
$retention = $tool->logRetention();

if ($days === 0)
	{
	fwrite(STDOUT, "Keep the log for: 0 (keep everything). Nothing to remove.\n");
	exit(0);
	}

fwrite(STDOUT, "Keep the log for: {$days} " . ($days === 1 ? 'day' : 'days') . ". Security entries are always kept.\n");

if (isset($opts['dry-run']))
	{
	$p = $retention->preview($tool->accountId, $days);

	fwrite(STDOUT, $p['count'] === 0
		? "Would remove nothing: no entry older than {$p['cut']} UTC may go.\n"
		: 'Would remove ' . number_format($p['count']) . ' ' . ($p['count'] === 1 ? 'entry' : 'entries')
			. ", from {$p['oldest']} to {$p['newest']} UTC (older than {$p['cut']} UTC).\n");
	exit(0);
	}

$out = $retention->prune($tool->accountId, $days, 'bin/log-prune.php', PHP_INT_MAX, static function (int $sofar): void
	{
	fwrite(STDOUT, '  removed ' . number_format($sofar) . " so far\n");
	});

fwrite(STDOUT, $out['removed'] === 0
	? "Removed nothing: no entry older than {$out['cut']} UTC may go.\n"
	: 'Removed ' . number_format($out['removed']) . ' ' . ($out['removed'] === 1 ? 'entry' : 'entries')
		. ", from {$out['oldest']} to {$out['newest']} UTC. One log.pruned entry records it.\n");

exit(0);
