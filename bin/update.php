<?php
declare(strict_types=1);

/**
 * Updates the site from the command line (UPD Part 5): for a server where
 * the site may not change its own files, and for an update that was cut off
 * and cannot be gone on with in a browser. The same work, steps and backups
 * as Access > Updates (core/Update/UpdateRun.php).
 *
 *   php bin/update.php              which version this is, whether there is a
 *                                   newer one, and whether it can be installed
 *   php bin/update.php --install    installs it, after you type its number
 *   php bin/update.php --back       puts back the backup the last update made,
 *                                   after you type that version's number:
 *                                   everything changed since is lost
 *   php bin/update.php --continue   goes on with an update that was begun,
 *                                   here or in a browser, to its end
 *
 * On Linux, run it as root when the package's files belong to someone other
 * than the web server's user (sudo php bin/update.php --install): each new
 * file is given to whoever had the old one. With the PHP the site uses.
 *
 * Exit: 0 done, or nothing to do; 1 not installed, with why; 2 usage.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("bin/update.php is CLI only.\n");
	}

$basePath = dirname(__DIR__);
$engine   = $basePath . '/updating/run.php';
$do       = $argv[1] ?? '';

if (count($argv) > 2 || !in_array($do, ['', '--install', '--back', '--continue', '--step'], true))
	{
	fwrite(STDERR, "Usage: php bin/update.php [--install | --back | --continue]\n");
	exit(2);
	}

// Run as root, what is written under storage would be root's (the backups, and the pages the trial draws), and the site could
// not write there later. After every step, since the site opens at the end of the last.
register_shutdown_function(static function () use ($basePath): void
	{
	if (!function_exists('posix_geteuid') || posix_geteuid() !== 0)
		{
		return;
		}

	$user  = (int) fileowner($basePath . '/storage');
	$group = (int) filegroup($basePath . '/storage');

	// The site writes this one again whenever it starts.
	if (is_file($basePath . '/storage/files/.htaccess') && fileowner($basePath . '/storage/files/.htaccess') === 0)
		{
		@chown($basePath . '/storage/files/.htaccess', $user);
		@chgrp($basePath . '/storage/files/.htaccess', $group);
		}

	foreach (['updates', 'cache', 'logs', 'mail'] as $part)
		{
		$dir = $basePath . '/storage/' . $part;

		if (!is_dir($dir) || is_link($dir))
			{
			continue;
			}

		@chown($dir, $user);
		@chgrp($dir, $group);

		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f)
			{
			if (!$f->isLink() && $f->getOwner() === 0)
				{
				@chown($f->getPathname(), $user);
				@chgrp($f->getPathname(), $group);
				}
			}
		}
	});

// One step, in a process of its own: the new version's code must not meet this one's.
if ($do === '--step')
	{
	if (!is_file($engine))
		{
		exit(0);
		}

	$run = require $engine;
	$j   = $run->step(30);
	echo json_encode($j === null ? ['busy' => true] : ['phase' => $j['phase'], 'problem' => $j['problem'], 'trouble' => $j['trouble']], JSON_INVALID_UTF8_SUBSTITUTE), "\n";
	exit(0);
	}

/** Runs the update to its end. Returns the exit code. */
$finish = static function () use ($engine, $basePath): int
	{
	$said   = null;
	$failed = 0;

	while (true)
		{
		clearstatcache();

		if (!is_file($engine))
			{
			break;
			}

		$out = [];
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --step 2>&1', $out);
		$j = json_decode((string) end($out), true);

		if (!is_array($j))
			{
			// It died part way; the next step sees that and deals with it.
			echo "  a step stopped without a word; going on\n";
			$failed++;
			}
		elseif ($j['busy'] ?? false)
			{
			echo "  a step is running already, perhaps in a browser; waiting\n";
			sleep(5);
			$failed++;
			}
		else
			{
			if (($j['problem'] ?? null) !== null && $said !== $j['problem'])
				{
				echo '  ', $said = $j['problem'], "\n  The site opens again as it was before.\n";
				}

			echo '  ', $j['phase'] === 'done' ? 'done' : 'next: ' . $j['phase'], "\n";

			if (($j['trouble'] ?? null) !== null)
				{
				echo '  ', $j['trouble'], " Trying again.\n";
				sleep(5);
				$failed++;
				}
			else
				{
				$failed = 0;
				}
			}

		if ($failed >= 24)
			{
			fwrite(STDERR, "\nIt does not get any further. The site stays closed. Put right what is named above, then run: php bin/update.php --continue\n");

			return 1;
			}
		}

	$last = json_decode((string) @file_get_contents($basePath . '/storage/updates/last.json'), true);

	if (!is_array($last))
		{
		echo "The site is open.\n";

		return 0;
		}

	echo $last['ok'] ? "\nThe site is on {$last['to']}.\n" : "\n" . (($last['undo'] ?? false) ? 'The site did not go back to ' . $last['to'] : $last['to'] . ' was not installed') . ": {$last['problem']}\nThe site is as it was, on {$last['from']}.\n";

	if ($last['ok'])
		{
		echo "If the web server's PHP never looks for changed files (opcache.validate_timestamps = 0), restart it now.\n";
		}

	return $last['ok'] ? 0 : 1;
	};

if ($do === '--continue' || is_file($engine))
	{
	if (!is_file($engine))
		{
		echo "No update is under way.\n";
		exit(0);
		}

	if ($do !== '--continue')
		{
		echo "An update is under way, and the site is closed. To go on with it to its end: php bin/update.php --continue\n";
		exit(1);
		}

	exit($finish());
	}

require $basePath . '/core/bootstrap.php';

use Bfm\Core\Cli\ToolContext;
use Bfm\Core\Db\Connection;
use Bfm\Core\Db\Platform;
use Bfm\Core\Update\DatabaseBackup;
use Bfm\Core\Update\HttpsReader;
use Bfm\Core\Update\ReleaseKeys;
use Bfm\Core\Update\UpdateChecker;
use Bfm\Core\Update\UpdateRefused;
use Bfm\Core\Update\UpdateStarter;
use Bfm\Core\Update\UpdateStore;

date_default_timezone_set('UTC');
$here = bfm_core_version();
echo "BlueFusionMetrics {$here}\n";

try
	{
	$db  = bfm_config()['db'];
	$pdo = (new Connection(host: $db['host'], database: $db['database'], username: $db['username'], password: $db['password'], port: (int) $db['port']))->pdo();

	if ($do === '--back')
		{
		$starter = new UpdateStarter($basePath);
		$b       = $starter->wayBack($here);

		if ($b === null)
			{
			echo "There is no backup to go back to.\n";
			exit(1);
			}

		if (($why = $starter->whyNot(0, (new DatabaseBackup($pdo, ''))->size())) !== [])
			{
			echo "It cannot be done from here:\n  - ", implode("\n  - ", $why), "\n";
			exit(1);
			}

		echo "The site was backed up on ", gmdate('M j, Y H:i', $b['when']), " UTC, before {$here} was installed, when it was on {$b['from']}.\n",
			"Everything added or changed since then is lost. Type {$b['from']} to put it back: ";

		if (trim((string) fgets(STDIN)) !== $b['from'])
			{
			echo "Nothing was done.\n";
			exit(1);
			}

		$starter->back($here);
		exit($finish());
		}

	$checker = new UpdateChecker(new HttpsReader(), UpdateStore::forPackage($basePath), ReleaseKeys::shipped(), $here);
	echo $checker->look(), "\n";
	$new = $checker->offered();

	if ($new === null)
		{
		exit(0);
		}

	$starter = new UpdateStarter($basePath);
	$why     = $new->whyNot($here, PHP_VERSION, (new Platform($pdo))->version) ?: $starter->whyNot($new->zipBytes, (new DatabaseBackup($pdo, ''))->size());

	if ($why !== [])
		{
		echo "It cannot be installed from here:\n  - ", implode("\n  - ", $why), "\n";
		exit(1);
		}

	echo "\n", $new->notes, "\n\n";

	if (($changed = $starter->changedByHand()) !== [])
		{
		echo "Files changed on this server, which the new version replaces (the changed ones are kept in the backup):\n  ", implode("\n  ", $changed), "\n\n";
		}

	if ($do !== '--install')
		{
		echo "To install it: php bin/update.php --install\n";
		exit(0);
		}

	echo "The site is closed while it runs, and opens by itself. Type {$new->version} to install it: ";

	if (trim((string) fgets(STDIN)) !== $new->version)
		{
		echo "Nothing was done.\n";
		exit(1);
		}

	$tool = ToolContext::open($basePath, 'bin/update.php', null);
	$tool->log()->record('site.update_begun', 'setting', null, null, ['from' => $here, 'to' => $new->version], name: $new->version);
	$starter->start($new, $here);
	}
catch (\Throwable $e)
	{
	fwrite(STDERR, $e->getMessage() . "\n");
	exit(1);
	}

exit($finish());
