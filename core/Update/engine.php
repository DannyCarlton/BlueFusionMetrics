<?php
declare(strict_types=1);

/**
 * Copied to updating/run.php while an update runs (UpdateStarter; UPD Part
 * 4). public/index.php hands every request to it, and core/bootstrap.php
 * every command, for as long as that copy is there. It uses the copies in
 * updating/engine/ beside it, never core's files: those are being replaced.
 *
 * In core/Update/ this file does nothing.
 */

if (basename(__DIR__) !== 'updating')
	{
	return;
	}

// Here, but not whole (only a start cut off part way could leave it so): closed, plainly, rather than every page an error
// (UPD Part 8c, finding 11). Deleting the folder updating opens the site.
if (!is_dir(__DIR__ . '/engine'))
	{
	if (PHP_SAPI === 'cli')
		{
		fwrite(STDERR, "An update was begun but is not whole. Delete the folder updating to open the site.\n");
		exit(75);
		}

	http_response_code(503);
	header('Retry-After: 300');
	header('Content-Type: text/plain; charset=utf-8');
	exit("This site is being updated. Try again in a few minutes.\n");
	}

// Never as root: a server's cron set up as root would run PHP the web server's user may change (UPD Part 8c, Q1 A).
if (PHP_SAPI === 'cli' && function_exists('posix_geteuid') && posix_geteuid() === 0)
	{
	fwrite(STDERR, "An update is never moved on as root. Run the cron, or bin/update.php, as the user that owns the site's files.\n");
	exit(77);
	}

if (!defined('BFM_UPDATING'))
	{
	define('BFM_UPDATING', true);
	}

spl_autoload_register(static function (string $class): void
	{
	$path = __DIR__ . '/engine/' . str_replace('\\', '/', substr($class, strlen('Bfm\\Core\\'))) . '.php';

	if (str_starts_with($class, 'Bfm\\Core\\') && is_file($path))
		{
		require $path;
		}
	});

return (static function (): \Bfm\Core\Update\UpdateRun
	{
	$base = dirname(__DIR__);

	return new \Bfm\Core\Update\UpdateRun(
		$base,
		new \Bfm\Core\Update\HttpsReader(),
		static function () use ($base): \PDO
			{
			$db = (array) ((require $base . '/config/config.php')['db'] ?? []);

			try
				{
				$pdo = new \PDO('mysql:host=' . $db['host'] . ';port=' . (int) ($db['port'] ?? 3306) . ';dbname=' . $db['database'] . ';charset=utf8mb4',
					(string) $db['username'], (string) $db['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]);
				$pdo->exec("SET time_zone = '+00:00'");

				return $pdo;
				}
			catch (\PDOException)
				{
				// Never its message: it can hold the password.
				throw new \Bfm\Core\Update\BackupFailed('The database cannot be reached.');
				}
			},
		\Bfm\Core\Update\UpdateNewVersion::migrate(...),
		\Bfm\Core\Update\UpdateNewVersion::trial(...),
		);
	})();
