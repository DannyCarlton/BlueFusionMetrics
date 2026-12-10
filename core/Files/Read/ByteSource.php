<?php
declare(strict_types=1);

namespace Bfm\Core\Files\Read;

/**
 * Read-only access to one file by offset and length, for the readers.
 *
 * Every read is checked against the file's size before it happens, so a
 * length or offset taken from the file itself can never read past its end
 * or allocate more than the file holds. Two budgets stop a reader that has
 * been sent round in circles by a crafted file: total bytes read, and the
 * number of reads. Either running out is a ReadError ('too-large').
 *
 * Never writes. LocationBlanker is the one place that changes a file.
 */
final class ByteSource
	{
	public const BYTES_BUDGET = 268435456;   // 256 MB
	public const READS_BUDGET = 1000000;

	/** @var resource */
	private $handle;

	private int $bytesLeft;
	private int $readsLeft;

	/** @param resource $handle */
	private function __construct($handle, private readonly int $size, int $bytesBudget, int $readsBudget)
		{
		$this->handle    = $handle;
		$this->bytesLeft = $bytesBudget;
		$this->readsLeft = $readsBudget;
		}

	public static function file(string $path, int $bytesBudget = self::BYTES_BUDGET, int $readsBudget = self::READS_BUDGET): self
		{
		$h = @fopen($path, 'rb');

		if ($h === false)
			{
			throw new \RuntimeException('Cannot open ' . $path . ' for reading.');
			}

		$stat = fstat($h);

		return new self($h, (int) ($stat['size'] ?? 0), $bytesBudget, $readsBudget);
		}

	/** For tests and for small pieces already in memory. */
	public static function bytes(string $data, int $bytesBudget = self::BYTES_BUDGET, int $readsBudget = self::READS_BUDGET): self
		{
		$h = fopen('php://temp/maxmemory:8388608', 'w+b');

		if ($h === false)
			{
			throw new \RuntimeException('Cannot open a temporary stream.');
			}

		fwrite($h, $data);
		rewind($h);

		return new self($h, strlen($data), $bytesBudget, $readsBudget);
		}

	public function size(): int
		{
		return $this->size;
		}

	/** Exactly $length bytes at $offset, or a ReadError. */
	public function read(int $offset, int $length): string
		{
		if ($offset < 0 || $length < 0 || $offset > $this->size || $length > $this->size - $offset)
			{
			throw new ReadError('truncated', "Read of {$length} bytes at {$offset} passes the end of the file ({$this->size} bytes).");
			}

		if ($length === 0)
			{
			return '';
			}

		$this->bytesLeft -= $length;
		$this->readsLeft--;

		if ($this->bytesLeft < 0 || $this->readsLeft < 0)
			{
			throw new ReadError('too-large', 'Reading this file needs more work than any well-formed file of its kind.');
			}

		if (fseek($this->handle, $offset) !== 0)
			{
			throw new ReadError('truncated', "Cannot seek to {$offset}.");
			}

		$out = '';

		while (strlen($out) < $length)
			{
			$chunk = fread($this->handle, $length - strlen($out));

			if ($chunk === false || $chunk === '')
				{
				throw new ReadError('truncated', "The file ended while reading at {$offset}.");
				}

			$out .= $chunk;
			}

		return $out;
		}

	public function close(): void
		{
		if (is_resource($this->handle))
			{
			fclose($this->handle);
			}
		}

	public function __destruct()
		{
		$this->close();
		}
	}
