<?php
declare(strict_types=1);

namespace Bfm\Core\Mail;

/**
 * PHP's mail() (B2 plan section 4, decision H1).
 *
 * mail() returning false is the only failure it can see: once the message is
 * handed to the server's mail program, anything that goes wrong later (spam
 * folder, bounce) never reaches this site.
 *
 * - To is passed as the bare address. mail() writes the To header itself, and
 *   PHP's Windows mail client reads recipients from that argument; a display
 *   name there is not handled the same way on every system.
 * - Subject is passed already encoded and folded; mail() keeps folding.
 * - "-f<from>" sets the bounce address (sendmail), on non-Windows servers
 *   only (Windows ignores it), and only when the address holds nothing a
 *   shell treats specially. Some hosts forbid -f: if mail() fails with it,
 *   it is tried once without.
 * - CRLF line endings throughout, as PHP 8 expects.
 */
final class PhpMailTransport implements Transport
	{
	public function __construct(private readonly bool $windows = PHP_OS_FAMILY === 'Windows')
		{
		}

	public function send(MimeMessage $message): string
		{
		if (!function_exists('mail'))
			{
			throw new MailFailed("PHP's mail() function is switched off on this server.");
			}

		$subject = (string) $message->header('Subject');
		$headers = rtrim($message->headerBlock(['To', 'Subject']), "\r\n");
		$params  = (!$this->windows && self::isShellSafe($message->envelopeFrom)) ? '-f' . $message->envelopeFrom : '';

		[$ok, $error] = self::call($message->envelopeTo, $subject, $message->body, $headers, $params);

		if (!$ok && $params !== '')
			{
			[$ok, $error] = self::call($message->envelopeTo, $subject, $message->body, $headers, '');
			}

		if (!$ok)
			{
			throw new MailFailed("PHP's mail() could not hand the message over" . ($error !== '' ? ': ' . $error : '.'));
			}

		return 'mail';
		}

	/** Letters, digits and . _ + - only, not starting with "-". */
	public static function isShellSafe(string $address): bool
		{
		return preg_match('/\A[A-Za-z0-9._+][A-Za-z0-9._+-]*@[A-Za-z0-9.-]+\z/', $address) === 1;
		}

	/**
	 * @return array{0:bool, 1:string} delivered?, PHP's warning if any
	 */
	private static function call(string $to, string $subject, string $body, string $headers, string $params): array
		{
		$warning = '';

		set_error_handler(static function (int $no, string $msg) use (&$warning): bool
			{
			$warning = $msg;
			return true;
			});

		try
			{
			$ok = mail($to, $subject, $body, $headers, $params);
			}
		finally
			{
			restore_error_handler();
			}

		return [$ok, MailFailed::safe((string) preg_replace('/\A\w+\(\):\s*/', '', $warning))];
		}
	}
