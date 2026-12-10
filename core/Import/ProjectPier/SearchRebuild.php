<?php
declare(strict_types=1);

namespace Bfm\Core\Import\ProjectPier;

use Bfm\Core\Container;
use Bfm\Core\Search\SearchSweep;

/**
 * The search list rebuilt for one account at the end of --import (E1 Part
 * 8a; E1-BUILDPLAN.md's rules, C7 P-9 A). The import writes one log line a
 * project (project.imported), not one a thing, so the log sweep alone
 * would find none of the items, discussions, comments, folders and files it
 * made: the account's list is built again from the tables, the same work
 * as bin/search-reindex.php --account=<slug>. The account's search lock
 * keeps BFM Cron's sweep and the search page out meanwhile (waits up to
 * 30 seconds for it, as the tool does).
 *
 * Never throws: a failure is returned in 'error', and the import stands
 * (its projects are already made); the summary says to run the tool.
 */
final class SearchRebuild
	{
	/**
	 * @return array{things: int, rows: int, seconds: float, error: string}
	 */
	public static function account(Container $c, int $accountId): array
		{
		$out   = ['things' => 0, 'rows' => 0, 'seconds' => 0.0, 'error' => ''];
		$start = microtime(true);

		try
			{
			$sweep = $c->get(SearchSweep::class);

			if (!$sweep->startOver($accountId))
				{
				$out['error'] = 'its search lock was busy for 30 seconds';
				}
			else
				{
				$built = $sweep->buildNow($accountId);

				if ($built === null)
					{
					$out['error'] = 'its search lock was busy for 30 seconds';
					}
				else
					{
					$out['things'] = (int) $built['built'];
					$rows          = $c->get(\PDO::class)->prepare('SELECT COUNT(*) FROM search_docs WHERE account_id = :a');
					$rows->execute(['a' => $accountId]);
					$out['rows'] = (int) $rows->fetchColumn();
					}
				}
			}
		catch (\Throwable $e)
			{
			$out['error'] = $e->getMessage();
			}

		$out['seconds'] = microtime(true) - $start;

		return $out;
		}
	}
