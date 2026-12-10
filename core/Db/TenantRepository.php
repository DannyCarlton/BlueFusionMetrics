<?php
declare(strict_types=1);

namespace Bfm\Core\Db;

use PDO;
use PDOStatement;

/**
 * Base class for all data access.
 *
 * The tenant filter is injected here rather than written by hand in each query.
 * A forgotten WHERE account_id = ? is a cross-tenant data leak, so it must not
 * be possible to forget it.
 *
 * Two tokens are available in SQL passed to scoped():
 *   {T}      -> this repository's table, backticked
 *   {SCOPE}  -> the tenant predicate for this table
 *
 * A query without {SCOPE} will fail before it reaches the database.
 */
abstract class TenantRepository
	{
	public function __construct(
		protected readonly PDO $pdo,
		protected readonly TenantContext $tenant,
	)
		{
		}

	abstract protected function table(): string;

	/**
	 * @param array<string,mixed> $params
	 */
	protected function scoped(string $sql, array $params = []): PDOStatement
		{
		if (!str_contains($sql, '{SCOPE}'))
			{
			throw new \LogicException(sprintf(
				'Query in %s has no {SCOPE} token. Every tenant-scoped query must '
				. 'include it. If this query is genuinely install-wide, use '
				. 'unscoped() and document why.',
				static::class,
			));
			}

		$table = $this->table();

		$sql = str_replace(
			['{T}', '{SCOPE}'],
			["`{$table}`", "`{$table}`.`account_id` = :__account_id"],
			$sql,
		);

		$params['__account_id'] = $this->tenant->accountId();

		$stmt = $this->pdo->prepare($sql);
		$stmt->execute($params);

		return $stmt;
		}

	/**
	 * Deliberate escape hatch for install-wide queries (lookup tables, the
	 * accounts table itself). Named so that it stands out in review and in the
	 * CI scan.
	 *
	 * @param array<string,mixed> $params
	 */
	protected function unscoped(string $sql, array $params = []): PDOStatement
		{
		$sql = str_replace('{T}', "`{$this->table()}`", $sql);
		$stmt = $this->pdo->prepare($sql);
		$stmt->execute($params);
		return $stmt;
		}

	/**
	 * Sets account_id on insert so callers cannot write a row into the wrong
	 * tenant -- or forget the column entirely.
	 *
	 * @param array<string,mixed> $data
	 */
	protected function insertScoped(array $data): int
		{
		$data['account_id'] = $this->tenant->accountId();

		$cols = array_keys($data);
		$sql = sprintf(
			'INSERT INTO `%s` (`%s`) VALUES (%s)',
			$this->table(),
			implode('`,`', $cols),
			implode(',', array_map(static fn (string $c): string => ':' . $c, $cols)),
		);

		$this->pdo->prepare($sql)->execute($data);

		return (int) $this->pdo->lastInsertId();
		}
	}
