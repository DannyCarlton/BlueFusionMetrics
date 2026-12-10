<?php
declare(strict_types=1);

namespace Bfm\Core\Auth\Passkey;

/**
 * A CBOR map (major type 5) with integer or text keys.
 *
 * Not a PHP array, because a PHP array turns the text key "3" into the
 * integer key 3. COSE keys use integer labels (3 = algorithm) and the
 * attestation object uses text keys ("fmt"), so a forged map with a text
 * "3" must never be read as the algorithm. Here the two kinds of key are
 * stored apart and every lookup matches the kind exactly.
 *
 * Duplicate keys are refused when the map is built (Cbor::decode), so a
 * value can never be "whichever copy the reader happened to look at".
 *
 * The typed getters return null when the key is absent and throw when it is
 * present with the wrong type: a wrong type is a malformed response, not a
 * missing optional field.
 */
final class CborMap
	{
	/** @var array<int, mixed> */
	private array $ints = [];

	/** @var array<string, mixed> text keys, stored as "s:" . key */
	private array $texts = [];

	public function add(int|string $key, mixed $value): void
		{
		if (\is_int($key))
			{
			if (\array_key_exists($key, $this->ints))
				{
				throw new \UnexpectedValueException('CBOR: duplicate map key ' . $key . '.');
				}
			$this->ints[$key] = $value;
			return;
			}

		$k = 's:' . $key;

		if (\array_key_exists($k, $this->texts))
			{
			throw new \UnexpectedValueException('CBOR: duplicate map key "' . $key . '".');
			}

		$this->texts[$k] = $value;
		}

	public function has(int|string $key): bool
		{
		return \is_int($key)
			? \array_key_exists($key, $this->ints)
			: \array_key_exists('s:' . $key, $this->texts);
		}

	/** The raw decoded value, or null when absent (or stored as CBOR null). */
	public function get(int|string $key): mixed
		{
		return \is_int($key)
			? ($this->ints[$key] ?? null)
			: ($this->texts['s:' . $key] ?? null);
		}

	public function count(): int
		{
		return \count($this->ints) + \count($this->texts);
		}

	public function int(int|string $key): ?int
		{
		$v = $this->get($key);

		if ($v !== null && !\is_int($v))
			{
			throw new \UnexpectedValueException('CBOR: ' . self::label($key) . ' is not an integer.');
			}

		return $v;
		}

	public function text(int|string $key): ?string
		{
		$v = $this->get($key);

		if ($v !== null && !\is_string($v))
			{
			throw new \UnexpectedValueException('CBOR: ' . self::label($key) . ' is not a text string.');
			}

		return $v;
		}

	public function bytes(int|string $key): ?string
		{
		$v = $this->get($key);

		if ($v === null)
			{
			return null;
			}

		if (!$v instanceof CborBytes)
			{
			throw new \UnexpectedValueException('CBOR: ' . self::label($key) . ' is not a byte string.');
			}

		return $v->bytes;
		}

	public function map(int|string $key): ?self
		{
		$v = $this->get($key);

		if ($v !== null && !$v instanceof self)
			{
			throw new \UnexpectedValueException('CBOR: ' . self::label($key) . ' is not a map.');
			}

		return $v;
		}

	private static function label(int|string $key): string
		{
		return \is_int($key) ? 'key ' . $key : 'key "' . $key . '"';
		}
	}
