<?php
declare(strict_types=1);

namespace Bfm\Core\Db;

/**
 * Holds the account (tenant) for the current request.
 *
 * Resolved once at boot. Nothing downstream may change it -- a request belongs
 * to exactly one account for its whole lifetime.
 *
 * Single-tenant installs still go through this; they simply always resolve to
 * account 1. That means the self-hosted path and the hosted path exercise the
 * same code, so tenant bugs cannot hide in a branch only OpenSchoolhouse runs.
 */
final class TenantContext
	{
	private ?int $accountId = null;

	public function bind(int $accountId): void
		{
		if ($this->accountId !== null)
			{
			throw new \LogicException('Tenant already bound for this request.');
			}
		$this->accountId = $accountId;
		}

	public function accountId(): int
		{
		if ($this->accountId === null)
			{
			// Failing loudly is the point. A repository query that ran without a
			// bound tenant would either return nothing or, worse, everything.
			throw new \LogicException(
				'No tenant bound. TenantContext::bind() must run during boot.'
			);
			}
		return $this->accountId;
		}

	public function isBound(): bool
		{
		return $this->accountId !== null;
		}
	}
