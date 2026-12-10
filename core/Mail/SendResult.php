<?php
declare(strict_types=1);

namespace Bfm\Core\Mail;

/**
 * What happened to one send attempt, for the page that is waiting on it
 * (P-1 B*: the form is replaced by this result).
 *
 *   sent       handed over; $transport says how
 *   retrying   failed now; queued for another try (3 tries over ~30 min)
 *   failed     failed for good (third try, or mail is not set up)
 *
 * $error is safe to show and store (MailFailed text).
 */
final class SendResult
	{
	public const SENT     = 'sent';
	public const RETRYING = 'retrying';
	public const FAILED   = 'failed';

	private function __construct(
		public readonly string $state,
		public readonly int $queueId,
		public readonly ?string $transport,
		public readonly ?string $error
	)
		{
		}

	public static function sent(int $queueId, string $transport): self
		{
		return new self(self::SENT, $queueId, $transport, null);
		}

	public static function retrying(int $queueId, string $error): self
		{
		return new self(self::RETRYING, $queueId, null, $error);
		}

	public static function failed(int $queueId, string $error): self
		{
		return new self(self::FAILED, $queueId, null, $error);
		}

	public function isSent(): bool
		{
		return $this->state === self::SENT;
		}
	}
