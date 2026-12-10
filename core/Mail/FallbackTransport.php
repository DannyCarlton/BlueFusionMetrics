<?php
declare(strict_types=1);

namespace Bfm\Core\Mail;

use Bfm\Core\Error\Logger;

/**
 * SMTP first; PHP's mail() if SMTP fails (decision I1 A).
 *
 * Returns whichever delivered, so mail_queue.transport records it. The first
 * failure is logged as a warning (an owner whose SMTP settings broke would
 * otherwise never know, since mail still goes out). When both fail, the
 * MailFailed names both reasons and carries the first one's SMTP code.
 */
final class FallbackTransport implements Transport
	{
	public function __construct(
		private readonly Transport $first,
		private readonly Transport $second,
		private readonly ?Logger $logger = null,
		private readonly string $firstName = 'SMTP',
		private readonly string $secondName = 'mail()'
	)
		{
		}

	public function send(MimeMessage $message): string
		{
		try
			{
			return $this->first->send($message);
			}
		catch (MailFailed $first)
			{
			$this->logger?->log('warning', "Mail: {$this->firstName} failed; trying {$this->secondName}.", [
				'reason' => $first->getMessage(),
			]);

			try
				{
				return $this->second->send($message);
				}
			catch (MailFailed $second)
				{
				// Each reason cut to fit, so the second is never lost off the end
				// of mail_queue.last_error.
				throw new MailFailed(
					"{$this->firstName}: " . self::cut($first->getMessage()) . " | {$this->secondName}: " . self::cut($second->getMessage()),
					$first->getCode()
				);
				}
			}
		}

	private static function cut(string $reason): string
		{
		return mb_strlen($reason, 'UTF-8') > 110 ? rtrim(mb_substr($reason, 0, 109, 'UTF-8')) . "\u{2026}" : $reason;
		}
	}
