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

if (basename(__DIR__) !== 'updating' || !is_dir(__DIR__ . '/engine'))
	{
	return;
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
