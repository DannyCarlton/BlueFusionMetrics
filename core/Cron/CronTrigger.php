<?php
declare(strict_types=1);

namespace Bfm\Core\Cron;

/**
 * What the /cron/run page gets, via Deps::cron(): whether pages trigger
 * the sweep, and "run what is due". Nothing the caller passes can choose
 * which job runs, for which account, or on which message; the answer is
 * an empty 204 either way, so it tells a caller nothing (P-4*).
 */
final class CronTrigger
	{
	public function __construct(
		private readonly CronConfig $config,
		private readonly Runner $runner
	)
		{
		}

	/** True in 'bfm' mode; in 'server' mode /cron/run is a 404. */
	public function pagesTrigger(): bool
		{
		return $this->config->pagesTrigger();
		}

	/** Runs the jobs that are due, if any, unless another sweep is running. */
	public function runDue(): void
		{
		$this->runner->runDue();
		}
	}
