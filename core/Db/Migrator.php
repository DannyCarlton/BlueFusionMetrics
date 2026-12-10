<?php
declare(strict_types=1);

namespace Bfm\Core\Db;

use Bfm\Core\Db\Schema\Schema;
use PDO;

/**
 * Migration runner.
 *
 * Core migrations always run first. Module migrations run after, in the order
 * the ModuleRegistry supplies (topologically sorted by declared dependencies).
 *
 * Each migration file returns an object with up(Schema) and down(Schema).
 * Applied migrations are recorded per module, so two modules may each have a
 * migration named 0001_initial without colliding.
 */
final class Migrator
	{
	public function __construct(
		private readonly PDO $pdo,
		private readonly Platform $platform,
	)
		{
		}

	public function ensureMigrationsTable(): void
		{
		$this->pdo->exec(
			'CREATE TABLE IF NOT EXISTS `migrations` (
               `module_id` VARCHAR(50) NOT NULL,
               `migration` VARCHAR(191) NOT NULL,
               `ran_at` DATETIME NOT NULL,
               PRIMARY KEY (`module_id`, `migration`)
             ) ' . $this->platform->tableOptions()
		);
		}

	/**
	 * @return list<string> names of migrations applied in this run
	 */
	public function run(string $moduleId, string $directory, string $tablePrefix = ''): array
		{
		$this->ensureMigrationsTable();

		$applied = $this->appliedFor($moduleId);
		$pending = [];

		foreach ($this->filesIn($directory) as $name => $path)
			{
			if (!in_array($name, $applied, true))
				{
				$pending[$name] = $path;
				}
			}

		$ran = [];
		$schema = new Schema($this->pdo, $this->platform, $tablePrefix);

		foreach ($pending as $name => $path)
			{
			$migration = require $path;

			if (!is_object($migration) || !method_exists($migration, 'up'))
				{
				throw new \RuntimeException(
					"Migration {$path} must return an object with an up(Schema) method."
				);
				}

			// MySQL DDL is not transactional -- a failed CREATE TABLE cannot be
			// rolled back. So each migration is recorded only after it completes,
			// and a failure stops the run so the next one does not compound it.
			$migration->up($schema);

			$this->record($moduleId, $name);
			$ran[] = $name;
			}

		return $ran;
		}

	public function rollbackAll(string $moduleId, string $directory, string $tablePrefix = ''): array
		{
		$this->ensureMigrationsTable();

		$applied = $this->appliedFor($moduleId);
		$files = $this->filesIn($directory);
		$schema = new Schema($this->pdo, $this->platform, $tablePrefix);
		$rolled = [];

		foreach (array_reverse($applied) as $name)
			{
			if (!isset($files[$name]))
				{
				continue;
				}
			$migration = require $files[$name];
			if (method_exists($migration, 'down'))
				{
				$migration->down($schema);
				}
			$this->forget($moduleId, $name);
			$rolled[] = $name;
			}

		return $rolled;
		}

	/** @return array<string,string> migration name => absolute path */
	private function filesIn(string $directory): array
		{
		if (!is_dir($directory))
			{
			return [];
			}

		$files = glob(rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . '*.php') ?: [];
		sort($files, SORT_STRING);

		$out = [];
		foreach ($files as $file)
			{
			$out[basename($file, '.php')] = $file;
			}

		return $out;
		}

	/** @return list<string> */
	private function appliedFor(string $moduleId): array
		{
		$stmt = $this->pdo->prepare(
			'SELECT `migration` FROM `migrations` WHERE `module_id` = :m ORDER BY `migration`'
		);
		$stmt->execute(['m' => $moduleId]);

		return array_map(static fn (array $r): string => $r['migration'], $stmt->fetchAll());
		}

	private function record(string $moduleId, string $name): void
		{
		$this->pdo->prepare(
			'INSERT INTO `migrations` (`module_id`, `migration`, `ran_at`) VALUES (:m, :n, NOW())'
		)->execute(['m' => $moduleId, 'n' => $name]);
		}

	private function forget(string $moduleId, string $name): void
		{
		$this->pdo->prepare(
			'DELETE FROM `migrations` WHERE `module_id` = :m AND `migration` = :n'
		)->execute(['m' => $moduleId, 'n' => $name]);
		}
	}
