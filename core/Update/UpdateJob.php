<?php
declare(strict_types=1);

namespace Bfm\Core\Update;

use Bfm\Core\Cron\Job;

/**
 * Looks for a newer version once a day, while the first account's setting
 * updates.check is on (UPD Part 2). The job itself runs hourly: it looks
 * when the last look was a day ago, or failed RETRY ago, and otherwise only
 * reads one small file.
 *
 * A look that fails is a result, not a fault: a site whose server may not
 * open other addresses must not fill its log with it every day.
 *
 * With UpdateAuto (Part 6), each hour it also tells the Owners about an
 * update it began that has ended (first, whatever the switches say), and,
 * after looking, installs a small fix at night when updates.auto is on.
 */
final class UpdateJob implements Job
	{
	public const DAY   = 86400;
	public const RETRY = 21600;

	/**
	 * @param \Closure():bool $on     whether the site looks for updates
	 * @param ?\Closure():int $clock  a test's
	 */
	public function __construct(
		private readonly UpdateChecker $checker,
		private readonly \Closure $on,
		private readonly ?\Closure $clock = null,
		private readonly ?UpdateAuto $auto = null,
	)
		{
		}

	public function name(): string
		{
		return 'updates';
		}

	public function everySeconds(): int
		{
		return 3600;
		}

	public function run(int $budgetSeconds): string
		{
		$said = [];

		try
			{
			$said[] = $this->auto?->report();
			}
		catch (UpdateRefused $e)
			{
			$said[] = 'Could not tell the Owners: ' . $e->getMessage();
			}

		if (!($this->on)())
			{
			$said[] = 'Looking for updates is switched off.';
			}
		else
			{
			$said[] = $this->look($budgetSeconds);

			try
				{
				$said[] = $this->auto?->install();
				}
			catch (UpdateRefused $e)
				{
				$said[] = 'Could not install by itself: ' . $e->getMessage();
				}
			}

		return implode(' ', array_filter($said, static fn (?string $s): bool => $s !== null));
		}

	private function look(int $budgetSeconds): string
		{
		$last = $this->checker->lastCheck();
		$now  = $this->clock === null ? time() : ($this->clock)();

		// Started again from a clock set back, too. A minute's grace: the sweep is never exactly on the hour.
		if ($last['at'] !== null && $last['at'] <= $now && $now - $last['at'] < ($last['problem'] === null ? self::DAY : self::RETRY) - 60)
			{
			return 'Looked less than a day ago.';
			}

		try
			{
			return $this->checker->look($budgetSeconds);
			}
		catch (UpdateRefused $e)
			{
			return 'Could not look: ' . $e->getMessage();
			}
		}
	}
