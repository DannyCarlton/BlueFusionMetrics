<?php
declare(strict_types=1);

namespace Bfm\Core\Mail;

use InvalidArgumentException;

/**
 * One outgoing message (B2 plan section 4).
 *
 * Built by Mailer from rendered templates; turned into bytes by MimeBuilder.
 * Everything that becomes a header is checked here, when the message is made,
 * so a bad value fails where the caller can see it, never inside a transport.
 *
 * Header values (address, name, subject) are refused if they contain any
 * control character or Unicode line separator. A line break in a header value
 * is how form input adds headers of its own (Bcc: ...), so this is refused, not
 * cleaned: a value that has one is a bug upstream, and cleaning would hide it.
 *
 * Bodies are free text. Invalid UTF-8 in a body is replaced, not refused, so a
 * stray byte in stored data cannot stop a password reset from going out.
 *
 * Extra headers (C6 section 7): only the two that mail programs read for
 * their own Unsubscribe button, List-Unsubscribe and List-Unsubscribe-Post
 * (RFC 2369, RFC 8058). Any other name is refused: a message cannot be made
 * to carry a Bcc or a second From through this door.
 */
final class Message
	{
	/** mail_queue.to_address VARCHAR(190), same as users.contact_email. */
	public const MAX_ADDRESS = 190;

	/** mail_queue.subject VARCHAR(255). Longer subjects are cut, not refused. */
	public const MAX_SUBJECT = 255;

	/** mail_queue.kind VARCHAR(50). */
	public const MAX_KIND = 50;

	/** Display names longer than this are refused. */
	public const MAX_NAME = 100;

	/** The only extra headers a message may carry (C6 section 7). */
	public const EXTRA_HEADERS = ['List-Unsubscribe', 'List-Unsubscribe-Post'];

	/** An extra header's value is at most this long (a stop address is about 200). */
	public const MAX_HEADER = 900;

	public readonly string $kind;
	public readonly string $toAddress;
	public readonly string $toName;
	public readonly string $subject;
	public readonly string $html;
	public readonly string $text;

	/** @var array<string,string> name => value, names from EXTRA_HEADERS */
	public readonly array $headers;

	/** C8 (decision 2): the sender's name (the site's name); '' for MimeBuilder's own. */
	public readonly string $fromName;

	/**
	 * @param string $kind       what the message is, for the queue and the log:
	 *                           'reset', 'contact_confirm', 'notice.password_changed'
	 * @param string $html       '' for a text-only message
	 * @param string $text       required. Mailer fills it from HtmlToText when
	 *                           the theme has no text template (J3 C)
	 * @param string $toName     '' for none
	 * @param array<string,string> $headers  extra headers (EXTRA_HEADERS only)
	 * @param string $fromName   '' for the configured sender name
	 *
	 * @throws InvalidArgumentException naming the field, never echoing the value
	 */
	public function __construct(
		string $kind,
		string $toAddress,
		string $subject,
		string $html,
		string $text,
		string $toName = '',
		array $headers = [],
		string $fromName = ''
	)
		{
		self::checkHeaderText('sender name', $fromName);

		if (mb_strlen($fromName, 'UTF-8') > self::MAX_NAME)
			{
			throw new InvalidArgumentException('Mail sender name is longer than ' . self::MAX_NAME . ' characters.');
			}

		foreach ($headers as $name => $value)
			{
			if (!is_string($name) || !in_array($name, self::EXTRA_HEADERS, true))
				{
				throw new InvalidArgumentException('Mail header "' . (is_string($name) ? $name : '?') . '" is not one a message may carry.');
				}

			if (!is_string($value) || trim($value) === '' || strlen($value) > self::MAX_HEADER)
				{
				throw new InvalidArgumentException("Mail header {$name} is empty or too long.");
				}

			self::checkHeaderText("header {$name}", $value);
			}

		if (preg_match('/\A[a-z][a-z0-9_.]*\z/', $kind) !== 1 || strlen($kind) > self::MAX_KIND)
			{
			throw new InvalidArgumentException('Mail kind must be lowercase letters, digits, "_" or ".", at most ' . self::MAX_KIND . ' characters.');
			}

		self::checkAddress('recipient address', $toAddress);
		self::checkHeaderText('recipient name', $toName);
		self::checkHeaderText('subject', $subject);

		if (mb_strlen($toName, 'UTF-8') > self::MAX_NAME)
			{
			throw new InvalidArgumentException('Mail recipient name is longer than ' . self::MAX_NAME . ' characters.');
			}

		$subject = trim($subject);

		if ($subject === '')
			{
			throw new InvalidArgumentException('Mail subject is empty.');
			}

		if (mb_strlen($subject, 'UTF-8') > self::MAX_SUBJECT)
			{
			$subject = rtrim(mb_substr($subject, 0, self::MAX_SUBJECT - 1, 'UTF-8')) . "\u{2026}";
			}

		$text = self::cleanBody($text);

		if (trim($text) === '')
			{
			throw new InvalidArgumentException('Mail text copy is empty.');
			}

		$this->kind      = $kind;
		$this->toAddress = $toAddress;
		$this->toName    = trim($toName);
		$this->subject   = $subject;
		$this->html      = self::cleanBody($html);
		$this->text      = $text;
		$this->headers   = $headers;
		$this->fromName  = trim($fromName);
		}

	/**
	 * An address that may go into a header and an SMTP command.
	 *
	 * FILTER_VALIDATE_EMAIL (the rule the installer and account page use), at
	 * most MAX_ADDRESS characters, and none of the characters that end or
	 * restructure an address in a header or SMTP line. FILTER_VALIDATE_EMAIL
	 * alone accepts quoted local parts such as "a<b"@example.com.
	 *
	 * @throws InvalidArgumentException
	 */
	public static function checkAddress(string $field, string $address): void
		{
		self::checkHeaderText($field, $address);

		if ($address === ''
			|| strlen($address) > self::MAX_ADDRESS
			|| preg_match('/[\s"<>()\[\],;\\\\]/', $address) === 1
			|| filter_var($address, FILTER_VALIDATE_EMAIL) === false)
			{
			throw new InvalidArgumentException("Mail {$field} is not a usable email address.");
			}
		}

	/**
	 * Refuses control characters (CR and LF included), DEL, NEL and the Unicode
	 * line and paragraph separators, and invalid UTF-8.
	 *
	 * @throws InvalidArgumentException
	 */
	public static function checkHeaderText(string $field, string $value): void
		{
		if (!mb_check_encoding($value, 'UTF-8'))
			{
			throw new InvalidArgumentException("Mail {$field} is not valid UTF-8.");
			}

		if (preg_match('/[\x00-\x1F\x7F\x{0085}\x{2028}\x{2029}]/u', $value) === 1)
			{
			throw new InvalidArgumentException("Mail {$field} contains a line break or control character.");
			}
		}

	private static function cleanBody(string $body): string
		{
		if (mb_check_encoding($body, 'UTF-8'))
			{
			return $body;
			}

		$previous = mb_substitute_character();
		mb_substitute_character(0xFFFD);

		try
			{
			return (string) mb_convert_encoding($body, 'UTF-8', 'UTF-8');
			}
		finally
			{
			mb_substitute_character($previous);
			}
		}
	}
