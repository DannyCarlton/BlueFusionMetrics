<?php
declare(strict_types=1);

namespace Bfm\Core\Auth\Passkey;

/**
 * base64url without padding (RFC 4648 section 5), the form WebAuthn uses for
 * every binary value that travels as JSON: challenges, user handles,
 * credential ids, and the browser's responses.
 */
final class Base64Url
	{
	public static function encode(string $bytes): string
		{
		return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
		}

	/**
	 * The bytes, or null when $text is not strict unpadded base64url: any
	 * character outside A-Z a-z 0-9 - _ (including "=", "+", "/" and
	 * whitespace) is refused, as is a length no encoding can have.
	 */
	public static function decode(string $text): ?string
		{
		if (!preg_match('/\A[A-Za-z0-9_-]*\z/', $text) || \strlen($text) % 4 === 1)
			{
			return null;
			}

		$padded = str_pad(strtr($text, '-_', '+/'), (int) (ceil(\strlen($text) / 4) * 4), '=');
		$bytes  = base64_decode($padded, true);

		return $bytes === false ? null : $bytes;
		}
	}
