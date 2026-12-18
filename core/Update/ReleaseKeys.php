<?php
declare(strict_types=1);

namespace Bfm\Core\Update;

/**
 * The public keys a release may be signed with (UPD Part 1). Each is RSA of
 * at least 3072 bits: openssl is required already, and RSA with SHA-256 is
 * in every openssl PHP 8.1 to 8.5 runs on.
 */
final class ReleaseKeys
	{
	public const MIN_BITS = 3072;

	/** @param array<string,\OpenSSLAsymmetricKey> $keys id => key */
	private function __construct(private readonly array $keys)
		{
		}

	/** The keys this copy ships with (core/Update/release-keys.php). */
	public static function shipped(): self
		{
		return self::fromPems(require __DIR__ . '/release-keys.php');
		}

	/**
	 * @param array<string,string> $pems
	 * @throws \RuntimeException for a key that is not one: a fault in this copy, never in an update
	 */
	public static function fromPems(array $pems): self
		{
		$keys = [];

		foreach ($pems as $name => $pem)
			{
			$key = openssl_pkey_get_public($pem);
			$is  = $key === false ? false : openssl_pkey_get_details($key);

			if ($key === false || $is === false || $is['type'] !== OPENSSL_KEYTYPE_RSA || $is['bits'] < self::MIN_BITS)
				{
				throw new \RuntimeException("core/Update/release-keys.php: \"{$name}\" is not an RSA public key of " . self::MIN_BITS . ' bits or more.');
				}

			$keys[self::id($key)] = $key;
			}

		return new self($keys);
		}

	/** A key's id: the first 16 hex digits of the SHA-256 of its public half. */
	public static function id(\OpenSSLAsymmetricKey $key): string
		{
		$pem = (string) (openssl_pkey_get_details($key)['key'] ?? '');
		$der = base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $pem), true);

		return substr(hash('sha256', (string) $der), 0, 16);
		}

	public function isEmpty(): bool
		{
		return $this->keys === [];
		}

	/** @return list<string> */
	public function ids(): array
		{
		return array_map('strval', array_keys($this->keys));
		}

	/** True only when the key of that id is one of ours and it made this signature. */
	public function fits(string $id, string $message, string $signature): bool
		{
		return isset($this->keys[$id]) && openssl_verify($message, $signature, $this->keys[$id], OPENSSL_ALGO_SHA256) === 1;
		}
	}
