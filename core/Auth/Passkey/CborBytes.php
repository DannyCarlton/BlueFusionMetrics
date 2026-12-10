<?php
declare(strict_types=1);

namespace Bfm\Core\Auth\Passkey;

/**
 * A CBOR byte string (major type 2).
 *
 * Kept apart from text strings (major type 3, decoded as plain PHP strings)
 * because both would otherwise be PHP strings, and WebAuthn cares which one
 * it got: authData must be bytes, fmt must be text. Mixing them up is exactly
 * the kind of slack a forged response would use.
 */
final class CborBytes
	{
	public function __construct(public readonly string $bytes)
		{
		}
	}
