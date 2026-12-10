<?php
declare(strict_types=1);

namespace Bfm\Core\Mail;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Message -> the exact bytes sent (B2 plan section 4).
 *
 * Headers: Date, From, To, Subject, Message-ID, MIME-Version, Auto-Submitted,
 * the message's extra headers (C6: List-Unsubscribe and
 * List-Unsubscribe-Post, already checked by Message), Content-Type.
 * Auto-Submitted: auto-generated (RFC 3834) tells vacation responders not
 * to answer, so an out-of-office reply never loops back to the noreply
 * address.
 *
 * With an HTML copy: multipart/alternative, text part first and HTML second
 * (mail programs show the last part they understand). Without one: a single
 * text/plain part. Both bodies quoted-printable, UTF-8, lines at most 76
 * characters, CRLF throughout.
 *
 * The boundary starts "=_", which quoted-printable output can never contain
 * ("=" is always followed by two hex digits or a line end), so it cannot
 * appear inside a part.
 *
 * No third-party code. mb_encode_mimeheader() and quoted_printable_encode()
 * are not used: the first depends on mbstring's internal settings and has
 * changed behavior between versions; the second leaves a "." at the start
 * of a line, which a mail() setup without sendmail's -i option reads as the
 * end of the message.
 */
final class MimeBuilder
	{
	/** Physical line limit for header lines we fold (RFC 5322 "SHOULD"). */
	private const HEADER_LINE = 78;

	/**
	 * Bytes of text per encoded word. 39 bytes -> 52 base64 characters -> a
	 * 64-character word, so "Subject: " plus one word stays within 78.
	 */
	private const WORD_BYTES = 39;

	/** Quoted-printable: characters per line before the soft-break "=". */
	private const QP_LINE = 75;

	public function __construct(
		private readonly string $fromAddress,
		private readonly string $fromName = ''
	)
		{
		Message::checkAddress('From address', $fromAddress);
		Message::checkHeaderText('From name', $fromName);
		}

	/**
	 * @param DateTimeImmutable|null $date    for tests; default now
	 * @param string|null            $unique  32 lowercase hex characters used
	 *                                        in the Message-ID and boundary;
	 *                                        for tests; default random
	 */
	public function build(Message $message, ?DateTimeImmutable $date = null, ?string $unique = null): MimeMessage
		{
		$unique ??= bin2hex(random_bytes(16));

		if (preg_match('/\A[0-9a-f]{32}\z/', $unique) !== 1)
			{
			throw new InvalidArgumentException('MimeBuilder unique value must be 32 lowercase hex characters.');
			}

		$date ??= new DateTimeImmutable('now');
		$date = $date->setTimezone(new DateTimeZone('UTC'));

		$domain    = substr($this->fromAddress, strrpos($this->fromAddress, '@') + 1);
		$messageId = '<' . $unique . '@' . $domain . '>';

		$headers = [
			['Date', $date->format('D, d M Y H:i:s O')],
			// C8 (decision 2): the message's own sender name (the site's name)
			// when it has one; the address is always the configured one.
			['From', self::address('From', $message->fromName !== '' ? $message->fromName : $this->fromName, $this->fromAddress)],
			['To', self::address('To', $message->toName, $message->toAddress)],
			['Subject', self::unstructured('Subject', $message->subject)],
			['Message-ID', $messageId],
			['MIME-Version', '1.0'],
			['Auto-Submitted', 'auto-generated'],
		];

		// Not folded: a List-Unsubscribe address must stay whole, and RFC
		// 5322's hard limit (998) is far above MAX_HEADER.
		foreach ($message->headers as $name => $value)
			{
			$headers[] = [$name, $value];
			}

		if ($message->html === '')
			{
			$headers[] = ['Content-Type', 'text/plain; charset=UTF-8'];
			$headers[] = ['Content-Transfer-Encoding', 'quoted-printable'];
			$body      = self::quotedPrintable($message->text) . "\r\n";
			}
		else
			{
			$boundary  = '=_bfm_' . $unique;
			// Folded: on one line this header is 86 characters.
			$headers[] = ['Content-Type', "multipart/alternative;\r\n boundary=\"" . $boundary . '"'];
			$body      = '--' . $boundary . "\r\n"
				. "Content-Type: text/plain; charset=UTF-8\r\n"
				. "Content-Transfer-Encoding: quoted-printable\r\n"
				. "\r\n"
				. self::quotedPrintable($message->text) . "\r\n"
				. '--' . $boundary . "\r\n"
				. "Content-Type: text/html; charset=UTF-8\r\n"
				. "Content-Transfer-Encoding: quoted-printable\r\n"
				. "\r\n"
				. self::quotedPrintable($message->html) . "\r\n"
				. '--' . $boundary . "--\r\n";
			}

		return new MimeMessage($headers, $body, $messageId, $this->fromAddress, $message->toAddress);
		}

	/**
	 * Quoted-printable (RFC 2045 6.7) of UTF-8 text. Any line ending in the
	 * input becomes CRLF. Encoded: "=", every byte outside printable ASCII,
	 * tabs, a space at the end of a line, and a "." at the start of any
	 * physical line (so no transport can mistake it for end-of-data). Physical
	 * lines are at most 76 characters; an "=XX" is never split.
	 */
	public static function quotedPrintable(string $text): string
		{
		$text  = str_replace(["\r\n", "\r"], "\n", $text);
		$lines = [];

		foreach (explode("\n", $text) as $line)
			{
			$lines[] = self::qpLine($line);
			}

		return implode("\r\n", $lines);
		}

	private static function qpLine(string $line): string
		{
		$len      = strlen($line);
		$physical = [];
		$current  = '';

		for ($i = 0; $i < $len; $i++)
			{
			$c = $line[$i];
			$o = ord($c);

			if (($o >= 33 && $o <= 126 && $c !== '=') || ($c === ' ' && $i < $len - 1))
				{
				$token = $c;
				}
			else
				{
				$token = sprintf('=%02X', $o);
				}

			if (strlen($current) + strlen($token) > self::QP_LINE)
				{
				$physical[] = $current . '=';
				$current    = '';
				}

			if ($current === '' && $token === '.')
				{
				$token = '=2E';
				}

			$current .= $token;
			}

		$physical[] = $current;

		return implode("\r\n", $physical);
		}

	/**
	 * An unstructured header value (Subject). Printable ASCII is folded at
	 * spaces; anything else, or text that looks like an encoded word, becomes
	 * RFC 2047 encoded words, one per line.
	 */
	private static function unstructured(string $name, string $text): string
		{
		if (self::isPlainAscii($text))
			{
			return self::foldAtSpaces($text, strlen($name) + 2);
			}

		return implode("\r\n ", self::encodedWords($text));
		}

	/**
	 * "Name" <address>, or just the address when there is no name. A plain
	 * ASCII name is a quoted string; any other name is encoded words. The
	 * <address> moves to its own line when it would push the line past 78.
	 */
	private static function address(string $header, string $name, string $address): string
		{
		if ($name === '')
			{
			return $address;
			}

		if (self::isPlainAscii($name))
			{
			$phrase = '"' . addcslashes($name, '"\\') . '"';
			}
		else
			{
			$phrase = implode("\r\n ", self::encodedWords($name));
			}

		$lastBreak = strrpos($phrase, "\n");
		$lineUsed  = $lastBreak === false
			? strlen($header) + 2 + strlen($phrase)
			: strlen($phrase) - $lastBreak - 1;

		$separator = ($lineUsed + 1 + strlen($address) + 2 > self::HEADER_LINE) ? "\r\n " : ' ';

		return $phrase . $separator . '<' . $address . '>';
		}

	/** Printable ASCII that does not contain "=?" (which would read as an encoded word). */
	private static function isPlainAscii(string $text): bool
		{
		return preg_match('/\A[\x20-\x7E]*\z/', $text) === 1 && !str_contains($text, '=?');
		}

	/**
	 * Base64 encoded words, each holding whole characters only, so every word
	 * decodes to valid UTF-8 on its own.
	 *
	 * @return list<string>
	 */
	private static function encodedWords(string $text): array
		{
		$words = [];
		$chunk = '';

		foreach (mb_str_split($text, 1, 'UTF-8') as $char)
			{
			if ($chunk !== '' && strlen($chunk) + strlen($char) > self::WORD_BYTES)
				{
				$words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
				$chunk   = '';
				}

			$chunk .= $char;
			}

		if ($chunk !== '')
			{
			$words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
			}

		return $words;
		}

	/**
	 * Folds printable ASCII by putting CRLF in front of a space, so lines stay
	 * within 78 where the words allow. Unfolding (removing the CRLFs) gives
	 * back the original exactly.
	 */
	private static function foldAtSpaces(string $text, int $firstLineUsed): string
		{
		$words = explode(' ', $text);
		$out   = array_shift($words);
		$used  = $firstLineUsed + strlen($out);

		foreach ($words as $word)
			{
			if ($word !== '' && $used + 1 + strlen($word) > self::HEADER_LINE)
				{
				$out .= "\r\n " . $word;
				$used = 1 + strlen($word);
				}
			else
				{
				$out  .= ' ' . $word;
				$used += 1 + strlen($word);
				}
			}

		return $out;
		}
	}
