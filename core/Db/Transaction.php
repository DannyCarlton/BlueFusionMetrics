<?php
declare(strict_types=1);

namespace Bfm\Core\Db;

use PDO;

/**
 * Runs a piece of work in one database transaction.
 *
 * B3 rule (plan section 8): a change and its activity_log entry are saved
 * together or not at all. Services wrap each change in run(). A call made
 * while a transaction is already open joins it instead of nesting, so a
 * service may call another service's method freely.
 *
 * C4 (section 6): afterCommit() books work for after the commit of the
 * run() that opened the transaction (deleting purged files from disk);
 * a rollback forgets it. Booked work that fails is not reported: the
 * change itself is saved by then, and what the work missed is the sweep's.
 *
 * Machinery: it holds the PDO, so it is never placed on Deps.
 */
final class Transaction
	{
	/** True while a run() of this object holds the transaction open. */
	private bool $owning = false;

	/** @var list<callable(): void> */
	private array $after = [];

	public function __construct(private readonly PDO $pdo)
		{
		}

	/**
	 * True while a transaction is open on this connection. Work that must
	 * own its commit (C4: files moved onto disk are removed again if the
	 * rows are not saved) refuses to run inside someone else's.
	 */
	public function isOpen(): bool
		{
		return $this->pdo->inTransaction();
		}

	/**
	 * @template T
	 * @param callable(): T $work
	 * @return T
	 */
	public function run(callable $work): mixed
		{
		if ($this->pdo->inTransaction())
			{
			return $work();
			}

		$this->pdo->beginTransaction();
		$this->owning = true;
		$this->after  = [];

		try
			{
			$result = $work();
			$this->pdo->commit();
			}
		catch (\Throwable $e)
			{
			$this->owning = false;
			$this->after  = [];

			if ($this->pdo->inTransaction())
				{
				$this->pdo->rollBack();
				}

			throw $e;
			}

		$this->owning = false;
		$after        = $this->after;
		$this->after  = [];

		foreach ($after as $f)
			{
			try
				{
				$f();
				}
			catch (\Throwable)
				{
				// Saved already; the sweep picks up what this missed.
				}
			}

		return $result;
		}

	/**
	 * Books $f for after the commit of the run() now open. False when no
	 * run() of this object holds a transaction open (none at all, or one
	 * opened elsewhere): the caller then does the work itself after its
	 * own commit.
	 */
	public function afterCommit(callable $f): bool
		{
		if (!$this->owning || !$this->pdo->inTransaction())
			{
			return false;
			}

		$this->after[] = $f;

		return true;
		}
	}
