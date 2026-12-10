<?php
declare(strict_types=1);

namespace Bfm\Core\Auth\Passkey;

/**
 * The authenticator data a passkey device returns and signs (WebAuthn
 * section 6.1). Layout:
 *
 *   32 bytes  SHA-256 of the RP ID (the site's host name)
 *    1 byte   flags
 *    4 bytes  sign count, big-endian
 *   then, only when flag AT is set (registration):
 *     16 bytes  AAGUID (device model; not used: attestation is "none")
 *      2 bytes  credential id length L, big-endian
 *      L bytes  credential id
 *      CBOR     the credential's public key (COSE)
 *   then, only when flag ED is set:
 *      CBOR     extension outputs (read to find the end; not used)
 *
 * Anything after that is an error. parse() checks structure only; whether
 * the hash, flags and count are acceptable is PasskeyService's decision.
 */
final class AuthenticatorData
	{
	public const FLAG_UP = 0x01;   // user present (touched / confirmed)
	public const FLAG_UV = 0x04;   // user verified (fingerprint, face, PIN)
	public const FLAG_BE = 0x08;   // may be backed up (synced passkey)
	public const FLAG_BS = 0x10;   // is backed up
	public const FLAG_AT = 0x40;   // credential data included
	public const FLAG_ED = 0x80;   // extension data included

	/** WebAuthn's own ceiling on a credential id. */
	public const MAX_CREDENTIAL_ID = 1023;

	private function __construct(
		public readonly string $raw,
		public readonly string $rpIdHash,
		public readonly int $flags,
		public readonly int $signCount,
		public readonly ?string $credentialId,
		public readonly ?CborMap $credentialKey,
	)
		{
		}

	public static function parse(string $raw): self
		{
		$length = \strlen($raw);

		if ($length < 37)
			{
			throw new \UnexpectedValueException('Authenticator data is shorter than 37 bytes.');
			}

		$rpIdHash  = substr($raw, 0, 32);
		$flags     = \ord($raw[32]);
		$signCount = (int) unpack('N', substr($raw, 33, 4))[1];
		$offset    = 37;

		$credentialId  = null;
		$credentialKey = null;

		if ($flags & self::FLAG_AT)
			{
			if ($length - $offset < 18)
				{
				throw new \UnexpectedValueException('Authenticator data: credential data cut short.');
				}

			$offset += 16;   // AAGUID
			$idLength = (int) unpack('n', substr($raw, $offset, 2))[1];
			$offset  += 2;

			if ($idLength < 1 || $idLength > self::MAX_CREDENTIAL_ID)
				{
				throw new \UnexpectedValueException('Authenticator data: credential id length ' . $idLength . '.');
				}

			if ($length - $offset < $idLength)
				{
				throw new \UnexpectedValueException('Authenticator data: credential id cut short.');
				}

			$credentialId = substr($raw, $offset, $idLength);
			$offset      += $idLength;

			$key = Cbor::decodeAt($raw, $offset);

			if (!$key instanceof CborMap)
				{
				throw new \UnexpectedValueException('Authenticator data: credential key is not a CBOR map.');
				}

			$credentialKey = $key;
			}

		if ($flags & self::FLAG_ED)
			{
			if (!Cbor::decodeAt($raw, $offset) instanceof CborMap)
				{
				throw new \UnexpectedValueException('Authenticator data: extensions are not a CBOR map.');
				}
			}

		if ($offset !== $length)
			{
			throw new \UnexpectedValueException(
				'Authenticator data: ' . ($length - $offset) . ' unexpected byte(s) at the end.'
			);
			}

		return new self($raw, $rpIdHash, $flags, $signCount, $credentialId, $credentialKey);
		}

	public function userPresent(): bool
		{
		return ($this->flags & self::FLAG_UP) !== 0;
		}

	public function userVerified(): bool
		{
		return ($this->flags & self::FLAG_UV) !== 0;
		}

	public function hasCredential(): bool
		{
		return $this->credentialId !== null;
		}
	}
