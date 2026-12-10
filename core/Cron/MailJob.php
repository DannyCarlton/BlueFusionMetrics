<?php
declare(strict_types=1);

namespace Bfm\Core\Cron;

use Bfm\Core\Mail\MailQueue;

/**
 * Sends queued mail that is due (B2 plan section 5): up to 10 messages per
 * sweep, from every account (P-4*), within the sweep's time budget. Also
 * recovers messages stuck mid-send (MailQueue::sendDue does that first).
 */
final class MailJob implements Job
	{
	public const PER_SWEEP = 10;

	public function __construct(private readonly MailQueue $queue)
		{
		}

	public function name(): string
		{
		return 'mail';
		}

	public function everySeconds(): int
		{
		return 60;
		}

	public function run(int $budgetSeconds): string
		{
		$tried = $this->queue->sendDue(self::PER_SWEEP, (float) $budgetSeconds);

		return $tried === 0 ? 'nothing due' : "tried {$tried}";
		}
	}
