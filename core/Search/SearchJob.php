<?php
declare(strict_types=1);

namespace Bfm\Core\Search;

use Bfm\Core\Cron\Job;
use PDO;

/**
 * BFM Cron's search sweep, every minute (C7-BUILDPLAN.md sections 5 and
 * 9): for each account, SearchSweep::runAccount() within the run's time
 * budget: the log first, then any build (P-2 A). An account whose lock is
 * held (a search page catching up) is left for next time.
 *
 * NOT TENANT-SCOPED, as NotifyJob: it works across accounts; every query
 * names the account itself.
 */
final class SearchJob implements Job
	{
	public function __construct(
		private readonly PDO $pdo,
		private readonly SearchSweep $sweep,
	)
		{
		}

	public function name(): string
		{
		return 'search';
		}

	public function everySeconds(): int
		{
		return 60;
		}

	public function run(int $budgetSeconds): string
		{
		$deadline  = microtime(true) + max(1, $budgetSeconds);
		$entries   = 0;
		$refreshed = 0;
		$built     = 0;
		$behind    = 0;
		$building  = 0;

		foreach ($this->pdo->query('SELECT id FROM accounts ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $aid)
			{
			if (microtime(true) >= $deadline)
				{
				$behind++;
				continue;
				}

			$r = $this->sweep->runAccount((int) $aid, $deadline);
			$entries   += $r['entries'];
			$refreshed += $r['refreshed'] + $r['removed'];
			$built     += $r['built'];
			$behind    += ($r['more'] || $r['locked']) ? 1 : 0;
			$building  += $r['building'] ? 1 : 0;
			}

		if ($entries === 0 && $built === 0 && $behind === 0 && $building === 0)
			{
			return 'nothing new';
			}

		return "read {$entries} log entries, {$refreshed} search rows changed, {$built} things built"
			. ($building > 0 ? ", {$building} account(s) still being prepared" : '')
			. ($behind > 0 ? ", {$behind} account(s) to finish next time" : '');
		}
	}
