<?php
declare(strict_types=1);

/**
 * Migration CLI.
 *
 *   php bin/migrate.php            run pending migrations
 *   php bin/migrate.php --status   show what is applied and pending
 *   php bin/migrate.php --rollback roll back all core migrations (destructive)
 *
 * Module migrations get wired in once the ModuleRegistry exists; for now this
 * runs core only.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("bin/migrate.php is CLI only.\n");
	}

require dirname(__DIR__) . '/core/bootstrap.php';

use Bfm\Core\Db\Connection;
use Bfm\Core\Db\ConnectionFailed;
use Bfm\Core\Db\Migrator;
use Bfm\Core\Db\Platform;
use Bfm\Core\Db\Schema\SchemaViolation;

$coreDir = dirname(__DIR__) . '/core/migrations';
$arg = $argv[1] ?? '';
$debug = false;

// Everything that can fail is inside the handler, including config loading and
// the connection itself. An uncaught fatal here would print a stack trace, and
// stack traces are exactly what we do not want near database credentials.
try
	{
	$config = bfm_config();
	$debug = (bool) ($config['app']['debug'] ?? false);

	$pdo = (new Connection(
		host:     $config['db']['host'],
		database: $config['db']['database'],
		username: $config['db']['username'],
		password: $config['db']['password'],
		port:     (int) $config['db']['port'],
	))->pdo();

	$migrator = new Migrator($pdo, $platform = new Platform($pdo));

	// Print what we are actually talking to. Assuming the server version is how
	// the hardcoded utf8mb4_0900_ai_ci collation got in here in the first place.
	echo "  server: " . $platform->describe() . "\n";
	echo "  php:    " . PHP_VERSION . "\n\n";

	if (($warning = $platform->versionWarning()) !== null)
		{
		fwrite(STDERR, "  WARNING: {$warning}\n\n");
		}

	if ($arg === '--status')
		{
		$migrator->ensureMigrationsTable();

		$rows = $pdo->query(
			'SELECT `module_id`, `migration`, `ran_at` FROM `migrations` ORDER BY `module_id`, `migration`'
		)->fetchAll();

		foreach ($rows as $row)
			{
			printf("  applied  %-8s %-40s %s\n", $row['module_id'], $row['migration'], $row['ran_at']);
			}

		$applied = array_column(
			array_filter($rows, static fn (array $r): bool => $r['module_id'] === 'core'),
			'migration'
		);

		$pending = 0;
		foreach (glob($coreDir . '/*.php') ?: [] as $file)
			{
			$name = basename($file, '.php');
			if (!in_array($name, $applied, true))
				{
				printf("  PENDING  %-8s %s\n", 'core', $name);
				$pending++;
				}
			}

		if ($rows === [] && $pending === 0)
			{
			echo "No migrations found.\n";
			}
		exit(0);
		}

	if ($arg === '--rollback')
		{
		echo "This drops all core tables and their data. Type 'yes' to continue: ";
		if (trim((string) fgets(STDIN)) !== 'yes')
			{
			exit("Aborted.\n");
			}
		foreach ($migrator->rollbackAll('core', $coreDir) as $name)
			{
			echo "  rolled back  {$name}\n";
			}
		exit(0);
		}

	$ran = $migrator->run('core', $coreDir);

	if ($ran === [])
		{
		echo "Nothing to migrate.\n";
		}
	else
		{
		foreach ($ran as $name)
			{
			echo "  migrated  {$name}\n";
			}
		echo "\nDone. " . count($ran) . " migration(s) applied.\n";
		}
	}
catch (ConnectionFailed $e)
	{
	// Message is pre-sanitized by Connection::explain(). No trace: it would
	// contain the PDO constructor arguments.
	fwrite(STDERR, "\nCONNECTION FAILED\n  " . $e->getMessage() . "\n\n");
	exit(1);
	}
catch (SchemaViolation $e)
	{
	// A convention was broken. This is the enforcement working, not a crash.
	fwrite(STDERR, "\nSCHEMA VIOLATION\n  " . $e->getMessage() . "\n\n");
	exit(1);
	}
catch (Throwable $e)
	{
	fwrite(STDERR, "\nMIGRATION FAILED\n  " . $e->getMessage() . "\n");
	fwrite(STDERR, '  at ' . $e->getFile() . ':' . $e->getLine() . "\n\n");
	if ($debug)
		{
		// Argument-free trace only. getTraceAsString() embeds call arguments,
		// and on 2026-07-20 that is how a database-password fragment reached the
		// terminal. Logger::formatTrace() rebuilds the trace without arguments.
		$logger = new \Bfm\Core\Error\Logger(dirname(__DIR__) . '/storage/logs');
		foreach ($logger->formatTrace($e) as $frame)
			{
			fwrite(STDERR, '  ' . $frame . "\n");
			}
		fwrite(STDERR, "\n");
		}
	exit(1);
	}
