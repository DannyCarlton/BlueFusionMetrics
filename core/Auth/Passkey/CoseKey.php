<?php
declare(strict_types=1);

namespace Bfm\Core\Auth\Passkey;

/**
 * A passkey's public key: converted from the COSE form a device sends at
 * registration (RFC 9052/9053) into what the passkeys table stores, and
 * used to check login signatures.
 *
 * Three algorithms, matching the pubKeyCredParams PasskeyService offers:
 *
 *   -7    ES256  EC2 key, curve P-256    stored as PEM   checked by openssl
 *   -257  RS256  RSA key, 2048-8192 bit  stored as PEM   checked by openssl
 *   -8    EdDSA  OKP key, Ed25519        stored raw,     checked by sodium
 *                                        base64url
 *
 * Every COSE field is checked against the algorithm it claims: an ES256 key
 * must be kty 2 on crv 1 with 32-byte x and y, and so on. The key is then
 * loaded once by the library that will verify with it, so a key that
 * library would reject (an EC point not on the curve, say) is refused at
 * registration rather than failing every login afterwards.
 */
final class CoseKey
	{
	public const ES256 = -7;
	public const RS256 = -257;
	public const EDDSA = -8;

	// COSE labels (RFC 9052 section 7.1, RFC 9053 section 7).
	private const KTY = 1;
	private const ALG = 3;
	private const CRV = -1;    // EC2, OKP
	private const X   = -2;    // EC2, OKP
	private const Y   = -3;    // EC2
	private const N   = -1;    // RSA
	private const E   = -2;    // RSA

	private const KTY_OKP = 1;
	private const KTY_EC2 = 2;
	private const KTY_RSA = 3;
	private const CRV_P256    = 1;
	private const CRV_ED25519 = 6;

	/** SubjectPublicKeyInfo header for an uncompressed P-256 point (0x04 || x || y follows). */
	private const EC_P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

	/** AlgorithmIdentifier for rsaEncryption with NULL parameters. */
	private const RSA_ALGORITHM_ID = '300d06092a864886f70d0101010500';

	private function __construct(
		public readonly int $algorithm,
		public readonly string $stored,
	)
		{
		}

	/** True when this PHP can check Ed25519 signatures. */
	public static function eddsaAvailable(): bool
		{
		return \function_exists('sodium_crypto_sign_verify_detached');
		}

	/**
	 * From the COSE map in a registration's authenticator data.
	 * Throws UnexpectedValueException naming what is wrong.
	 */
	public static function fromCose(CborMap $key): self
		{
		$alg = $key->int(self::ALG);
		$kty = $key->int(self::KTY);

		return match ($alg)
			{
			self::ES256 => self::fromEc2($key, $kty),
			self::RS256 => self::fromRsa($key, $kty),
			self::EDDSA => self::fromOkp($key, $kty),
			null        => throw new \UnexpectedValueException('COSE key has no algorithm.'),
			default     => throw new \UnexpectedValueException('COSE algorithm ' . $alg . ' is not supported.'),
			};
		}

	/** From the passkeys table's algorithm and public_key columns. */
	public static function fromStored(int $algorithm, string $stored): self
		{
		if (!\in_array($algorithm, [self::ES256, self::RS256, self::EDDSA], true))
			{
			throw new \UnexpectedValueException('Stored passkey algorithm ' . $algorithm . ' is not supported.');
			}

		return new self($algorithm, $stored);
		}

	/**
	 * Whether $signature is a valid signature of $data by this key.
	 * False for anything malformed; never throws for bad input.
	 */
	public function verify(string $data, string $signature): bool
		{
		if ($this->algorithm === self::EDDSA)
			{
			if (!self::eddsaAvailable())
				{
				return false;
				}

			$raw = Base64Url::decode($this->stored);

			// sodium throws on wrong lengths; check them first.
			if ($raw === null || \strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
				|| \strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
			)
				{
				return false;
				}

			return sodium_crypto_sign_verify_detached($signature, $data, $raw);
			}

		$key = openssl_pkey_get_public($this->stored);

		if ($key === false)
			{
			return false;
			}

		// ES256 signatures arrive DER-encoded, which openssl_verify() takes
		// as is. RS256 is PKCS#1 v1.5, openssl_verify()'s default padding.
		return openssl_verify($data, $signature, $key, OPENSSL_ALGO_SHA256) === 1;
		}

	// ------------------------------------------------------------ per type

	private static function fromEc2(CborMap $key, ?int $kty): self
		{
		if ($kty !== self::KTY_EC2 || $key->int(self::CRV) !== self::CRV_P256)
			{
			throw new \UnexpectedValueException('ES256 key is not an EC2 key on curve P-256.');
			}

		$x = $key->bytes(self::X);
		$y = $key->bytes(self::Y);

		if ($x === null || $y === null || \strlen($x) !== 32 || \strlen($y) !== 32)
			{
			throw new \UnexpectedValueException('ES256 key coordinates are not 32 bytes each.');
			}

		$pem = self::pem(hex2bin(self::EC_P256_SPKI_PREFIX) . "\x04" . $x . $y);

		// OpenSSL checks the point is on the curve when it loads the key.
		$loaded  = openssl_pkey_get_public($pem);
		$details = $loaded === false ? false : openssl_pkey_get_details($loaded);

		if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_EC
			|| ($details['ec']['curve_name'] ?? '') !== 'prime256v1'
		)
			{
			throw new \UnexpectedValueException('ES256 key is not a valid P-256 point.');
			}

		return new self(self::ES256, $pem);
		}

	private static function fromRsa(CborMap $key, ?int $kty): self
		{
		if ($kty !== self::KTY_RSA)
			{
			throw new \UnexpectedValueException('RS256 key is not an RSA key.');
			}

		$n = $key->bytes(self::N);
		$e = $key->bytes(self::E);

		if ($n === null || $e === null)
			{
			throw new \UnexpectedValueException('RS256 key is missing its modulus or exponent.');
			}

		$n = ltrim($n, "\x00");
		$e = ltrim($e, "\x00");

		// An exponent of 1 makes every signature trivially forgeable; even
		// exponents are not valid RSA. 3 and 65537 are what devices use.
		if ($e === '' || \strlen($e) > 8 || (\ord($e[\strlen($e) - 1]) & 1) === 0 || $e === "\x01")
			{
			throw new \UnexpectedValueException('RS256 key exponent is not acceptable.');
			}

		if ($n === '')
			{
			throw new \UnexpectedValueException('RS256 key modulus is zero.');
			}

		// Whole bytes, less the unused high bits of the first byte.
		$bits = \strlen($n) * 8 - (8 - \strlen(decbin(\ord($n[0]))));

		if ($bits < 2048 || $bits > 8192)
			{
			throw new \UnexpectedValueException('RS256 key is ' . max(0, $bits) . ' bits; 2048 to 8192 are accepted.');
			}

		$rsaPublicKey = self::der(0x30, self::derInteger($n) . self::derInteger($e));
		$spki = self::der(
			0x30,
			hex2bin(self::RSA_ALGORITHM_ID) . self::der(0x03, "\x00" . $rsaPublicKey),
		);

		$pem     = self::pem($spki);
		$loaded  = openssl_pkey_get_public($pem);
		$details = $loaded === false ? false : openssl_pkey_get_details($loaded);

		if ($details === false || $details['type'] !== OPENSSL_KEYTYPE_RSA)
			{
			throw new \UnexpectedValueException('RS256 key could not be loaded.');
			}

		return new self(self::RS256, $pem);
		}

	private static function fromOkp(CborMap $key, ?int $kty): self
		{
		if ($kty !== self::KTY_OKP || $key->int(self::CRV) !== self::CRV_ED25519)
			{
			throw new \UnexpectedValueException('EdDSA key is not an Ed25519 OKP key.');
			}

		if (!self::eddsaAvailable())
			{
			throw new \UnexpectedValueException('Ed25519 passkeys need PHP\'s sodium extension, which is not loaded.');
			}

		$x = $key->bytes(self::X);

		if ($x === null || \strlen($x) !== 32)
			{
			throw new \UnexpectedValueException('Ed25519 public key is not 32 bytes.');
			}

		return new self(self::EDDSA, Base64Url::encode($x));
		}

	// ------------------------------------------------------------- encoding

	/** One DER element: tag, length, content. */
	private static function der(int $tag, string $content): string
		{
		$length = \strlen($content);

		if ($length < 0x80)
			{
			return \chr($tag) . \chr($length) . $content;
			}

		$lengthBytes = ltrim(pack('N', $length), "\x00");

		return \chr($tag) . \chr(0x80 | \strlen($lengthBytes)) . $lengthBytes . $content;
		}

	/** A DER INTEGER from unsigned big-endian bytes (leading zeros already removed). */
	private static function derInteger(string $unsigned): string
		{
		// A set top bit would read as negative; a leading 0x00 keeps it positive.
		if ((\ord($unsigned[0]) & 0x80) !== 0)
			{
			$unsigned = "\x00" . $unsigned;
			}

		return self::der(0x02, $unsigned);
		}

	private static function pem(string $der): string
		{
		return "-----BEGIN PUBLIC KEY-----\n"
			. chunk_split(base64_encode($der), 64, "\n")
			. "-----END PUBLIC KEY-----\n";
		}
	}
