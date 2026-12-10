<?php
declare(strict_types=1);

namespace Bfm\Core\Tenancy;

use Bfm\Core\Db\TenantContext;
use PDO;

/**
 * Works out which account (tenant) a request belongs to, and binds it into the
 * TenantContext for the rest of the request.
 *
 * This was inline in the scaffolding public/index.php; it moves here so the
 * front controller stays thin and so the resolution logic is testable on its
 * own.
 *
 * Two modes (config app.tenancy.mode):
 *   'single'    -- the self-hosted default. Exactly one accounts row; bind it.
 *                  The single-tenant and hosted paths run the same code, so a
 *                  tenant bug cannot hide in a branch only the hosted build runs.
 *   'subdomain' -- resolve from the host name. Not needed until OpenSchoolhouse
 *                  (M2); a clear exception until then, not a silent default.
 *
 * The TenantContext throws if something later tries to bind it twice or read it
 * unbound, so a resolution failure is loud, never a query that quietly returns
 * everyone's data.
 */
final class AccountResolver
	{
	public function __construct(
		private readonly PDO $pdo,
		private readonly TenantContext $tenant,
		private readonly string $mode,
	)
		{
		}

	/**
	 * Resolves and binds. Returns the account row so the caller can use its
	 * name/timezone without a second query.
	 *
	 * @return array{id:int, name:string, timezone:string}
	 */
	public function resolve(): array
		{
		$account = match ($this->mode)
			{
			'single' => $this->single(),
			default  => throw new \RuntimeException(
				"Unsupported tenancy mode: \"{$this->mode}\"."
			),
			};

		$this->tenant->bind($account['id']);

		return $account;
		}

	/**
	 * @return array{id:int, name:string, timezone:string}
	 */
	private function single(): array
		{
		$row = $this->pdo
			->query('SELECT `id`, `name`, `timezone` FROM `accounts` ORDER BY `id` LIMIT 1')
			->fetch();

		if ($row === false)
			{
			throw new \RuntimeException(
				'No account exists. The installation did not complete.'
			);
			}

		return [
			'id'       => (int) $row['id'],
			'name'     => (string) $row['name'],
			'timezone' => (string) $row['timezone'],
		];
		}
	}
