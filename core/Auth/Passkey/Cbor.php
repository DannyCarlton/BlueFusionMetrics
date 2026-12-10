<?php
declare(strict_types=1);

namespace Bfm\Core\Auth\Passkey;

/**
 * CBOR decoder (RFC 8949) for the subset WebAuthn uses, and nothing more.
 *
 * Accepted, with what each becomes:
 *   0  unsigned integer        int
 *   1  negative integer        int
 *   2  byte string             CborBytes
 *   3  text string (UTF-8)     string
 *   4  array                   list<mixed>
 *   5  map (int or text keys)  CborMap
 *   7  false / true / null     bool / null
 *
 * Refused, each with an UnexpectedValueException naming the problem:
 * tags (major type 6), floats, "undefined" and other simple values,
 * indefinite lengths, reserved length codes, integers beyond PHP's int,
 * invalid UTF-8 in text, map keys that are not int or text, duplicate map
 * keys, nesting deeper than MAX_DEPTH, containers with more than MAX_ITEMS
 * entries, and any length running past the end of the input.
 *
 * Every refusal is an exception, never a guess: this reads bytes a browser
 * (or anyone pretending to be one) sent, and a lenient reader is where
 * forged passkey responses get in.
 *
 * Non-minimal length encodings (a small number written in 8 bytes) are
 * accepted. WebAuthn does not need canonical form from us: nothing here
 * re-encodes and compares, and the signature covers the raw bytes.
 */
final class Cbor
	{
	public const MAX_DEPTH = 16;
	public const MAX_ITEMS = 1024;

	/**
	 * Decodes exactly one item that fills all of $data. Bytes left over
	 * after it are an error.
	 */
	public static function decode(string $data): mixed
		{
		$offset = 0;
		$value  = self::item($data, $offset, 0);

		if ($offset !== \strlen($data))
			{
			throw new \UnexpectedValueException(
				'CBOR: ' . (\strlen($data) - $offset) . ' byte(s) left after the item.'
			);
			}

		return $value;
		}

	/**
	 * Decodes one item starting at $offset and moves $offset past it. For
	 * data where more follows the item (authenticator data: the credential
	 * key, then the extensions).
	 */
	public static function decodeAt(string $data, int &$offset): mixed
		{
		if ($offset < 0 || $offset > \strlen($data))
			{
			throw new \UnexpectedValueException('CBOR: start offset outside the data.');
			}

		return self::item($data, $offset, 0);
		}

	private static function item(string $data, int &$offset, int $depth): mixed
		{
		if ($depth > self::MAX_DEPTH)
			{
			throw new \UnexpectedValueException('CBOR: nested deeper than ' . self::MAX_DEPTH . '.');
			}

		$initial = self::byte($data, $offset);
		$major   = $initial >> 5;
		$info    = $initial & 0x1f;

		if ($major === 7)
			{
			return match ($info)
				{
				20      => false,
				21      => true,
				22      => null,
				default => throw new \UnexpectedValueException(
					'CBOR: simple value or float (code ' . $info . ') not accepted.'
				),
				};
			}

		if ($major === 6)
			{
			throw new \UnexpectedValueException('CBOR: tags are not accepted.');
			}

		$arg = self::argument($data, $offset, $info);

		switch ($major)
			{
			case 0:
				return $arg;

			case 1:
				// $arg <= PHP_INT_MAX, so -1 - $arg >= PHP_INT_MIN: no overflow.
				return -1 - $arg;

			case 2:
				return new CborBytes(self::take($data, $offset, $arg));

			case 3:
				$text = self::take($data, $offset, $arg);
				if (!mb_check_encoding($text, 'UTF-8'))
					{
					throw new \UnexpectedValueException('CBOR: text string is not valid UTF-8.');
					}
				return $text;

			case 4:
				self::guardCount($arg);
				$list = [];
				for ($i = 0; $i < $arg; $i++)
					{
					$list[] = self::item($data, $offset, $depth + 1);
					}
				return $list;

			case 5:
				self::guardCount($arg);
				$map = new CborMap();
				for ($i = 0; $i < $arg; $i++)
					{
					$key = self::item($data, $offset, $depth + 1);
					if (!\is_int($key) && !\is_string($key))
						{
						throw new \UnexpectedValueException('CBOR: map key is not an integer or text.');
						}
					$map->add($key, self::item($data, $offset, $depth + 1));
					}
				return $map;
			}

		// Unreachable: majors 0-7 are all handled above.
		throw new \UnexpectedValueException('CBOR: unknown major type ' . $major . '.');
		}

	/**
	 * The item's number: the value itself for integers, the length for
	 * strings, the entry count for arrays and maps.
	 */
	private static function argument(string $data, int &$offset, int $info): int
		{
		if ($info < 24)
			{
			return $info;
			}

		switch ($info)
			{
			case 24:
				return self::byte($data, $offset);

			case 25:
				return (int) unpack('n', self::take($data, $offset, 2))[1];

			case 26:
				return (int) unpack('N', self::take($data, $offset, 4))[1];

			case 27:
				$v = (int) unpack('J', self::take($data, $offset, 8))[1];
				// 'J' reads unsigned 64-bit into a signed PHP int: a value of
				// 2^63 or more comes out negative. Too big for PHP either way.
				if ($v < 0)
					{
					throw new \UnexpectedValueException('CBOR: integer or length too large.');
					}
				return $v;

			case 31:
				throw new \UnexpectedValueException('CBOR: indefinite lengths are not accepted.');
			}

		throw new \UnexpectedValueException('CBOR: reserved length code ' . $info . '.');
		}

	private static function byte(string $data, int &$offset): int
		{
		if ($offset >= \strlen($data))
			{
			throw new \UnexpectedValueException('CBOR: data ended early.');
			}

		return \ord($data[$offset++]);
		}

	private static function take(string $data, int &$offset, int $length): string
		{
		// Compared before substr(): a declared length of 2^62 must fail
		// here, not allocate.
		if ($length > \strlen($data) - $offset)
			{
			throw new \UnexpectedValueException('CBOR: length runs past the end of the data.');
			}

		$piece   = substr($data, $offset, $length);
		$offset += $length;

		return $piece;
		}

	private static function guardCount(int $count): void
		{
		if ($count > self::MAX_ITEMS)
			{
			throw new \UnexpectedValueException('CBOR: more than ' . self::MAX_ITEMS . ' entries.');
			}
		}
	}
