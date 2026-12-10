<?php
declare(strict_types=1);

namespace Bfm\Core\Mail;

/**
 * A message as bytes, made by MimeBuilder. What the transports send.
 *
 * Headers are kept as a list, not one string, because the transports need
 * them differently: SMTP and the file transport send every header; PHP's
 * mail() takes To and Subject as separate arguments and adds them itself.
 *
 * Every header value is already encoded and folded (continuation lines start
 * with a space). Line endings are CRLF throughout.
 */
final class MimeMessage
	{
	/**
	 * @param list<array{0:string, 1:string}> $headers  [name, value] in order
	 */
	public function __construct(
		public readonly array $headers,
		public readonly string $body,
		public readonly string $messageId,
		public readonly string $envelopeFrom,
		public readonly string $envelopeTo
	)
		{
		}

	/** The value of the first header with this name (any case), or null. */
	public function header(string $name): ?string
		{
		foreach ($this->headers as [$n, $v])
			{
			if (strcasecmp($n, $name) === 0)
				{
				return $v;
				}
			}

		return null;
		}

	/**
	 * "Name: value\r\n" for every header except those named in $except
	 * (any case). Ends with CRLF when not empty.
	 *
	 * @param list<string> $except
	 */
	public function headerBlock(array $except = []): string
		{
		$skip = array_map('strtolower', $except);
		$out  = '';

		foreach ($this->headers as [$n, $v])
			{
			if (!in_array(strtolower($n), $skip, true))
				{
				$out .= $n . ': ' . $v . "\r\n";
				}
			}

		return $out;
		}

	/** The whole message: headers, a blank line, the body. */
	public function toBytes(): string
		{
		return $this->headerBlock() . "\r\n" . $this->body;
		}
	}
