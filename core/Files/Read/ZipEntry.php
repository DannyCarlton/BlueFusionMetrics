<?php
declare(strict_types=1);

namespace Bfm\Core\Files\Read;

/**
 * One entry of a ZIP, as ZipReader found it in both places a ZIP names it
 * (the table of contents and the header in front of the data), which
 * agreed.
 */
final class ZipEntry
	{
	public function __construct(
		/** UTF-8. Decoded as CP437 when the ZIP did not say UTF-8 and the bytes are not UTF-8. */
		public readonly string $name,
		/**
		 * The Unicode path some ZIP programs show and unpack under instead of
		 * $name (Info-ZIP extra field 0x7075), or ''. Judge both.
		 */
		public readonly string $altName,
		/** 0 stored, 8 deflated; anything else cannot be read here. */
		public readonly int $method,
		public readonly int $flags,
		public readonly int $crc,
		public readonly int $packedSize,
		public readonly int $size,
		public readonly int $headerOffset,
		public readonly int $dataOffset,
		public readonly bool $isFolder,
		public readonly bool $encrypted,
		/** Unix permission and type bits, when the ZIP was made on Unix or macOS; else 0. */
		public readonly int $unixMode = 0,
	)
		{
		}

	/**
	 * Marked as a runnable file. On a Mac, a runnable file with no ending
	 * runs as a program when double-clicked after unzipping (C4 P-8).
	 */
	public function runnable(): bool
		{
		return ($this->unixMode & 0170000) === 0100000 && ($this->unixMode & 0111) !== 0;
		}

	/** Every name a ZIP program might use for this entry. */
	public function names(): array
		{
		return $this->altName === '' || $this->altName === $this->name ? [$this->name] : [$this->name, $this->altName];
		}
	}
