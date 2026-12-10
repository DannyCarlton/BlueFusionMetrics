<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Cron\Job;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Error\Logger;
use PDO;

/**
 * Runs modules' clean-ups (M1 Part 11 step 21d; P11-Q6 A, P11-Q7 A, the
 * "regardless" list in M1-P11-QUESTIONS-PROPOSED.md, vocabulary.md section
 * 14). Hourly, for each account and each module drawn for it (an off
 * module's clean-ups skip the account, M1 section 6), each `{cleanup}` of its
 * actions.cbs removes the table's rows made more than its days ago that its
 * `where` picks.
 *
 *   inside the site's scope  the account's own rows only (ModuleRows, a
 *                            TenantRepository), the clean-up's `where` added
 *                            to that, never in place of it; values bound
 *   not the bin's            a row in its project's bin is left to the bin,
 *                            whose own days remove it (CleanupJob)
 *   in batches of 500        each batch one step: the rows locked, removed,
 *                            and their search entries with them (a row of a
 *                            searched table would otherwise stay findable
 *                            until a rebuild); follows, "N new" marks and tag
 *                            links go with the rows (their keys cascade)
 *   nothing people wrote     a table whose rows take comments, tags or files
 *                            has no clean-up (refused at upload, P11-Q6 A);
 *                            one that has the link tables anyway (an upload
 *                            check missed) is passed over and logged, never
 *                            cleaned
 *   one line per table       a Site log line (module.cleaned_up) per table
 *                            per run that removed anything, with the count,
 *                            the days and whether a `where` narrowed it
 *                            (P11-Q7 A); no feed line, no notification. A run
 *                            that removed nothing writes nothing
 *   and the rows naming them (M2 Part 4 step 4b, P4-Q5 A) the rows of the
 *                            module's own tables whose module.json `names`
 *                            column names a row removed, and on down the
 *                            chain (an answer names its sitting), in the
 *                            same step, binned or not, with their search
 *                            entries; one line per such table too, its
 *                            details saying `with` the clean-up's table. A
 *                            table on the chain that takes comments, tags or
 *                            files stops the whole clean-up (refused at
 *                            upload too)
 *
 * Within the sweep's time budget: what a run does not reach is removed next
 * hour. A batch that fails rolls back alone; the line still counts what the
 * batches before it removed.
 *
 * NOT TENANT-SCOPED (P-4*, as CleanupJob): it works across accounts; each
 * account's parts (ModuleCronAccount) are bound to it alone, and the one
 * unscoped query (the search entries) names the account itself.
 */
final class ModuleCleanupJob implements Job
	{
	/** Rows one step removes at most. */
	public const BATCH = 500;

	/**
	 * @param \Closure(int):ModuleCronAccount $accountFor  one account's parts, made fresh (services.php 'modules.cronFor')
	 * @param \Closure():?string              $startEngine as ModuleReactionJob's
	 */
	public function __construct(
		private readonly PDO $pdo,
		private readonly \Closure $accountFor,
		private readonly \Closure $startEngine,
		private readonly Logger $logger,
		private readonly ModuleThingPurger $things,
		private readonly int $batch = self::BATCH,
	)
		{
		if ($batch < 1 || $batch > 5000)
			{
			throw new \InvalidArgumentException('ModuleCleanupJob: a batch is 1 to 5,000 rows.');
			}
		}

	public function name(): string
		{
		return 'modules.cleanups';
		}

	public function everySeconds(): int
		{
		return 3600;
		}

	public function run(int $budgetSeconds): string
		{
		$deadline = microtime(true) + max(1, $budgetSeconds);
		$removed  = 0;
		$tables   = 0;
		$behind   = 0;
		$fault    = null;

		foreach ($this->accountIds() as $aid)
			{
			if (microtime(true) >= $deadline)
				{
				$behind++;
				continue;
				}

			$r = $this->runAccount($aid, $deadline);
			$removed += $r['removed'];
			$tables  += $r['tables'];
			$behind  += $r['more'] ? 1 : 0;
			$fault  ??= $r['fault'];
			}

		if ($fault !== null)
			{
			return 'clean-ups wait: ' . $fault;
			}

		if ($tables === 0 && $behind === 0)
			{
			return 'no module clean-ups';
			}

		return "removed {$removed} module row(s) from {$tables} table(s)" . ($behind > 0 ? ", {$behind} account(s) to finish next hour" : '');
		}

	/**
	 * One account's clean-ups, within $deadline (a microtime). The self-test
	 * calls this. `tables` counts the clean-ups looked at.
	 *
	 * @return array{removed:int, tables:int, more:bool, fault:?string, lines:list<array{module:string,table:string,removed:int}>}
	 */
	public function runAccount(int $accountId, ?float $deadline = null): array
		{
		$out  = ['removed' => 0, 'tables' => 0, 'more' => false, 'fault' => null, 'lines' => []];
		$acct = ($this->accountFor)($accountId);

		if (!$acct instanceof ModuleCronAccount || $acct->accountId !== $accountId)
			{
			throw new \LogicException('ModuleCleanupJob: the account parts are not for account ' . $accountId . '.');
			}

		$drawn = $acct->registry->drawn();

		if ($drawn === [])
			{
			return $out;
			}

		$fault = ($this->startEngine)();

		if ($fault !== null)
			{
			$this->logger->log('warning', 'Module clean-ups wait: the sheet engine could not start in BFM Cron.', ['why' => $fault]);
			$out['fault'] = $fault;

			return $out;
			}

		foreach ($drawn as $module)
			{
			$id = (string) $module['id'];

			try
				{
				$cleanups = $acct->registry->actions($id, (string) $module['dir'])['cleanups'];
				}
			catch (\Throwable $e)
				{
				$this->logger->logThrowable('warning', $e, 'Module `' . $id . '`: its clean-ups could not be read; none ran.');
				continue;
				}

			foreach ($cleanups as $table => $cleanup)
				{
				if ($deadline !== null && microtime(true) >= $deadline)
					{
					$out['more'] = true;

					return $out;
					}

				$out['tables']++;
				$r = $this->table($acct, $module, (string) $table, $cleanup, $deadline);

				$out['removed'] += $r['removed'];
				$out['more']     = $out['more'] || $r['more'];

				if ($r['removed'] > 0)
					{
					$out['lines'][] = ['module' => $id, 'table' => (string) $table, 'removed' => $r['removed']];
					}
				}
			}

		return $out;
		}

	/**
	 * One {cleanup}: batches until nothing is left or the time is up, then
	 * its one line.
	 *
	 * @param array{id:string,dir:string,version:string,settings:array<string,int|string>} $module
	 * @param array<string,mixed> $cleanup SheetActions::cleanups() of it
	 * @return array{removed:int, more:bool}
	 */
	private function table(ModuleCronAccount $acct, array $module, string $table, array $cleanup, ?float $deadline): array
		{
		$id   = (string) $module['id'];
		$name = 'm_' . $id . '_' . $table;
		$info = $acct->registry->tableInfo($id, (string) $module['dir'], $table);

		if ($info === null)
			{
			$this->logger->log('warning', 'Module `' . $id . '`: its clean-up names `' . $table . '`, which install.cbs does not declare; none ran.');

			return ['removed' => 0, 'more' => false];
			}

		// P11-Q6 A, again: a timer never removes what a person wrote or attached.
		if (isset($this->things->tables()[$name]))
			{
			$this->logger->log('warning', 'Module `' . $id . '`: `' . $table . '` takes comments or files, so its clean-up was not run'
				. ' (the upload check refuses it; the module should be checked again on the Modules page).');

			return ['removed' => 0, 'more' => false];
			}

		// P4-Q5 A: the module's own rows that name a row removed, down the chain.
		$chain = ModuleManifest::namedBy((array) ($acct->registry->drawnManifests()[$id]['tables'] ?? []), $table);
		$named = [];

		foreach ($chain as $link)
			{
			$t = $link['table'];

			if (isset($named[$t]))
				{
				continue;
				}

			$tInfo = $acct->registry->tableInfo($id, (string) $module['dir'], $t);

			if ($tInfo === null || isset($this->things->tables()['m_' . $id . '_' . $t]))
				{
				$this->logger->log('warning', 'Module `' . $id . '`: the clean-up of `' . $table . '` would also remove rows of `' . $t
					. '`, which name them, and `' . $t . '` ' . ($tInfo === null ? 'is not declared in install.cbs' : 'takes comments or files')
					. '; none ran (the upload check refuses it; the module should be checked again on the Modules page).');

				return ['removed' => 0, 'more' => false];
				}

			$named[$t] = new ModuleRows($this->pdo, $acct->tenant, 'm_' . $id . '_' . $t, $tInfo['columns'], ['sql' => '1 = 1', 'params' => []]);
			}

		$days    = (int) $cleanup['days'];
		$query   = is_array($cleanup['query'] ?? null) ? $cleanup['query'] : null;
		$rows    = new ModuleRows($this->pdo, $acct->tenant, $name, $info['columns'], ['sql' => '1 = 1', 'params' => []]);
		$kind    = $id . '_' . $table;
		$tx      = new Transaction($this->pdo);
		$removed = 0;
		$more    = false;
		$also    = array_fill_keys(array_keys($named), 0);

		try
			{
			while (true)
				{
				if ($deadline !== null && microtime(true) >= $deadline)
					{
					$more = true;
					break;
					}

				$batchAlso = [];
				$gone      = $tx->run(function () use ($rows, $days, $query, $kind, $acct, $id, $table, $chain, $named, &$batchAlso): int
					{
					$batchAlso = [];
					$ids       = $rows->oldIds($days, $query, $this->batch);

					if ($ids === [])
						{
						return 0;
						}

					// The rows naming them, found before anything goes. Repeated until
					// nothing new is found, so a table reached by two columns gets
					// every row (a loop of `names` is refused at upload; ten rounds
					// at most, the longest chain the site allows being five).
					$found = [$table => $ids];

					for ($round = 0; $round < 10; $round++)
						{
						$grew = false;

						foreach ($chain as $link)
							{
							$parents = $found[$link['names']] ?? [];

							if ($parents === [])
								{
								continue;
								}

							$had  = $found[$link['table']] ?? [];
							$next = array_values(array_unique(array_merge($had, $named[$link['table']]->idsNaming($link['column'], $parents))));

							if (count($next) !== count($had))
								{
								$found[$link['table']] = $next;
								$grew                  = true;
								}
							}

						if (!$grew)
							{
							break;
							}
						}

					$n = $rows->deleteIds($ids);
					$this->forgetSearch($acct, $kind, $ids);

					foreach ($found as $t => $tIds)
						{
						if ($t === $table)
							{
							continue;
							}

						$batchAlso[$t] = 0;

						foreach (array_chunk($tIds, 1000) as $chunk)
							{
							$batchAlso[$t] += $named[$t]->deleteIds($chunk);
							$this->forgetSearch($acct, $id . '_' . $t, $chunk);
							}
						}

					return $n;
					});

				$removed += $gone;

				foreach ($batchAlso as $t => $n)
					{
					$also[$t] += $n;
					}

				if ($gone < $this->batch)
					{
					break;
					}
				}
			}
		catch (\Throwable $e)
			{
			$this->lines($acct, $id, $table, $removed, $also, $days, $query !== null);

			throw $e;
			}

		$this->lines($acct, $id, $table, $removed, $also, $days, $query !== null);

		return ['removed' => $removed, 'more' => $more];
		}

	/**
	 * A clean-up's lines: its own table's, then one for each table whose rows
	 * went with them (P4-Q5 A).
	 *
	 * @param array<string,int> $also table => rows removed because they named a removed row
	 */
	private function lines(ModuleCronAccount $acct, string $id, string $table, int $removed, array $also, int $days, bool $where): void
		{
		$this->line($acct, $id, $table, $removed, $days, $where);

		foreach ($also as $t => $n)
			{
			$this->line($acct, $id, (string) $t, $n, $days, $where, $table);
			}
		}

	/** Search entries of removed rows (the words cascade). NOT TENANT-SCOPED by class: the account is named here. */
	private function forgetSearch(ModuleCronAccount $acct, string $kind, array $ids): void
		{
		if ($ids === [])
			{
			return;
			}

		$this->pdo->prepare('DELETE FROM search_docs WHERE account_id = ? AND kind = ? AND thing_id IN ('
			. implode(',', array_fill(0, count($ids), '?')) . ')')->execute(array_merge([$acct->accountId, $kind], array_values($ids)));
		}

	/**
	 * The run's one Site log line for a table (P11-Q7 A); none when nothing
	 * went. $with: the clean-up's own table, when these rows went because
	 * they named its rows (P4-Q5 A).
	 */
	private function line(ModuleCronAccount $acct, string $id, string $table, int $removed, int $days, bool $where, ?string $with = null): void
		{
		if ($removed < 1)
			{
			return;
			}

		try
			{
			$acct->log->withLabel(ModuleReactionJob::LABEL . $id)->record('module.cleaned_up', 'module', null, null, [
				'module'  => $id,
				'table'   => $table,
				'removed' => $removed,
				'older_than_days' => $days,
				'where'   => $where,
				] + ($with !== null ? ['with' => $with] : []), (string) ($acct->registry->drawnManifests()[$id]['name'] ?? $id));
			}
		catch (\Throwable $e)
			{
			$this->logger->logThrowable('warning', $e, 'Module `' . $id . '`: ' . $removed . ' old row(s) of `' . $table
				. '` were removed and the Site log line saying so was not written.');
			}
		}

	/**
	 * Accounts with a module switched on. NOT TENANT-SCOPED (P-4*).
	 *
	 * @return list<int>
	 */
	private function accountIds(): array
		{
		return array_map('intval', $this->pdo->query(
			'SELECT DISTINCT account_id FROM account_modules WHERE on_at IS NOT NULL AND off_at IS NULL ORDER BY account_id'
		)->fetchAll(PDO::FETCH_COLUMN));
		}
	}
