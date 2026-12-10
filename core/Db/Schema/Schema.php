<?php
declare(strict_types=1);

namespace Bfm\Core\Db\Schema;

use Bfm\Core\Db\Platform;
use PDO;

/**
 * The API a migration is handed.
 *
 * Migrations never write raw CREATE TABLE. They describe tables through
 * Blueprint so the conventions can be enforced before any SQL reaches MySQL,
 * and so the engine/charset/collation clause comes from the detected Platform
 * rather than being hardcoded per migration.
 *
 * Raw SQL is still available via statement() for what a builder cannot express
 * (triggers, data backfills), but it is deliberately the awkward path.
 */
final class Schema
	{
	public function __construct(
		private readonly PDO $pdo,
		private readonly Platform $platform,
		private readonly string $modulePrefix = '',
	)
		{
		}

	/**
	 * @param callable(Blueprint):void $definition
	 */
	public function create(string $table, callable $definition): void
		{
		$blueprint = new Blueprint($table, $this->modulePrefix, $this->platform->tableOptions());
		$definition($blueprint);
		$this->pdo->exec($blueprint->toSql());
		}

	/**
	 * A module's Schema drops only that module's tables; core's Schema never
	 * drops a module table (Blueprint::guardPrefix, M1 P5-Q1 A).
	 */
	public function drop(string $table): void
		{
		Blueprint::guardPrefix($table, $this->modulePrefix);

		if ($this->modulePrefix !== '' && !str_starts_with($table, $this->modulePrefix))
			{
			throw new SchemaViolation("Table `{$table}` is not one of this module's (prefix `{$this->modulePrefix}`).");
			}

		$this->pdo->exec("DROP TABLE IF EXISTS `{$table}`");
		}

	/**
	 * Escape hatch for what Blueprint cannot express.
	 * Conventions are NOT enforced here -- use sparingly and comment why.
	 *
	 * @param array<string,mixed> $params
	 */
	public function statement(string $sql, array $params = []): void
		{
		if ($params === [])
			{
			$this->pdo->exec($sql);
			return;
			}
		$this->pdo->prepare($sql)->execute($params);
		}

	public function platform(): Platform
		{
		return $this->platform;
		}

	public function pdo(): PDO
		{
		return $this->pdo;
		}
	}
