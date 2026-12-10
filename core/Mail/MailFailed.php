<?php
declare(strict_types=1);

namespace Bfm\Core\Mail;

use RuntimeException;

/**
 * A transport could not deliver a message.
 *
 * The message is always safe to store in mail_queue.last_error, to log and to
 * show the site owner: it never contains a password, and never the server's
 * reply to a login attempt. getCode() is the SMTP reply code when there was
 * one (0 otherwise), so the installer's test button can show it.
 */
final class MailFailed extends RuntimeException
	{
	/** mail_queue.last_error VARCHAR(255). */
	public const MAX_LENGTH = 255;

	public function __construct(string $message, int $smtpCode = 0)
		{
		parent::__construct(self::safe($message), $smtpCode);
		}

	/** 4xx: the server said "try later". 5xx: it refused outright. */
	public function isPermanent(): bool
		{
		return $this->getCode() >= 500 && $this->getCode() < 600;
		}

	/**
	 * Control characters removed, whitespace collapsed, cut to MAX_LENGTH.
	 * Server replies are text from another machine; they go through here
	 * before they reach a log line or a page.
	 */
	public static function safe(string $text): string
		{
		if (!mb_check_encoding($text, 'UTF-8'))
			{
			$text = (string) mb_convert_encoding($text, 'UTF-8', 'UTF-8');
			}

		$text = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text);
		$text = trim((string) preg_replace('/ {2,}/', ' ', $text));

		if (mb_strlen($text, 'UTF-8') > self::MAX_LENGTH)
			{
			$text = rtrim(mb_substr($text, 0, self::MAX_LENGTH - 1, 'UTF-8')) . "\u{2026}";
			}

		return $text;
		}
	}
