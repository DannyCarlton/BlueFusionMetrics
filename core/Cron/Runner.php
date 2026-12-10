<?php
declare(strict_types=1);

namespace Bfm\Core\Cron;

use Bfm\Core\Error\Logger;
use PDO;
use Throwable;

/**
 * Runs the jobs that are due (B2 plan section 5).
 *
 * Cheap when nothing is due: one small SELECT on cron_jobs and nothing else,
 * so a page polling /cron/run costs almost nothing between sweeps.
 *
 * When something is due:
 *   - takes a database lock (GET_LOCK, which shared hosting allows) so two
 *     triggers never run a sweep at the same time; a trigger that finds the
 *     lock taken just ends. The lock is named from the database, so two
 *     installs on one MySQL server (the installtest copy) never block each
 *     other. The database drops it if the process dies.
 *   - checks again under the lock (a sweep may have finished meanwhile);
 *   - runs each due job, in registry order, within a total time budget
 *     (default 10 seconds); a job that throws is logged and the next one
 *     still runs;
 *   - records start, finish and a one-line result per job in cron_jobs.
 *
 * cron_jobs is global (one set per install); the jobs themselves decide
 * whether their queries cross accounts (P-4*).
 */
final class Runner
	{
	public const BUDGET_SECONDS = 10;

	private const LOCK = "CONCAT('bfm_cron_', LEFT(SHA1(DATABASE()), 24))";

	public function __construct(
		private readonly PDO $pdo,
		private readonly JobRegistry $jobs,
		private readonly Logger $logger,
		private readonly int $budgetSeconds = self::BUDGET_SECONDS
	)
		{
		}

	/**
	 * Names of the jobs due now: never run, or last started at least
	 * everySeconds() ago, by the database clock.
	 *
	 * @return list<string>
	 */
	public function dueJobs(): array
		{
		$ages = [];

		foreach ($this->pdo->query('SELECT name, TIMESTAMPDIFF(SECOND, last_started_at, NOW()) AS age FROM cron_jobs')->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$ages[(string) $r['name']] = $r['age'] === null ? null : (int) $r['age'];
			}

		$due = [];

		foreach ($this->jobs->all() as $job)
			{
			$age = $ages[$job->name()] ?? null;

			if ($age === null || $age >= $job->everySeconds())
				{
				$due[] = $job->name();
				}
			}

		return $due;
		}

	/**
	 * Runs what is due. Returns job name => result for the jobs that ran
	 * ([] when nothing was due), or null when another sweep holds the lock.
	 *
	 * @return array<string,string>|null
	 */
	public function runDue(): ?array
		{
		if ($this->dueJobs() === [])
			{
			return [];
			}

		if ((int) $this->pdo->query('SELECT GET_LOCK(' . self::LOCK . ', 0)')->fetchColumn() !== 1)
			{
			return null;
			}

		try
			{
			$due      = $this->dueJobs();
			$deadline = microtime(true) + $this->budgetSeconds;
			$results  = [];

			foreach ($this->jobs->all() as $job)
				{
				if (!in_array($job->name(), $due, true))
					{
					continue;
					}

				$left = $deadline - microtime(true);

				// Starts a job only while some budget is left; the job is told
				// what remains (at least 1 second).
				if ($left <= 0)
					{
					break;
					}

				$this->pdo->prepare(
					'INSERT INTO cron_jobs (name, last_started_at) VALUES (:name, NOW())'
					. ' ON DUPLICATE KEY UPDATE last_started_at = NOW()'
				)->execute(['name' => $job->name()]);

				try
					{
					$result = $job->run(max(1, (int) floor($left)));
					}
				catch (Throwable $e)
					{
					$ref    = $this->logger->logThrowable('error', $e, 'Cron job "' . $job->name() . '" failed.');
					$result = 'failed (' . get_class($e) . ', log ref ' . $ref . ')';
					}

				$result = self::oneLine($result);

				$this->pdo->prepare(
					'UPDATE cron_jobs SET last_finished_at = NOW(), last_result = :result WHERE name = :name'
				)->execute(['result' => $result, 'name' => $job->name()]);

				$results[$job->name()] = $result;
				}

			return $results;
			}
		finally
			{
			$this->pdo->query('SELECT RELEASE_LOCK(' . self::LOCK . ')');
			}
		}

	private static function oneLine(string $text): string
		{
		$text = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x00-\x1F\x7F]/', ' ', $text)));

		return mb_strlen($text, 'UTF-8') > 255 ? mb_substr($text, 0, 254, 'UTF-8') . "\u{2026}" : $text;
		}
	}
