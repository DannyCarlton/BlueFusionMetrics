<?php
declare(strict_types=1);

namespace Bfm\Core\Cron;

/**
 * One piece of scheduled work (B2 plan section 5, I2b A: a general job
 * runner; mail is its first job). Core registers its jobs in services.php;
 * modules register theirs in M1.
 */
interface Job
	{
	/** Unique: lowercase letters, digits, "_" or ".", at most 50 characters (cron_jobs.name). */
	public function name(): string;

	/** The least time between two runs. */
	public function everySeconds(): int;

	/**
	 * Does the work, within about $budgetSeconds. Returns one line saying
	 * what happened, kept in cron_jobs.last_result (safe text: it is shown
	 * on the dev status page and, from C8, to admins).
	 */
	public function run(int $budgetSeconds): string;
	}
