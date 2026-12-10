<?php
declare(strict_types=1);

namespace Bfm\Core\Files\Read;

/**
 * Reads a ZIP's table of contents and, on request, one small entry (C4 §4,
 * F3b). Nothing is unpacked to disk and nothing is written.
 *
 * Office, OpenDocument, EPUB, iWork, Scratch, GeoGebra and MuseScore files
 * are ZIPs, so this is also how their content is checked.
 *
 * open() refuses, rather than guessing, when:
 *   - the end record is not where a ZIP ends (data added after it), the
 *     first entry is not at the start of the file (data added before it,
 *     as in a self-unpacking program), or the table of contents does not
 *     end where the end record starts (a second ZIP hidden inside);
 *   - the ZIP is split over several disks, or its table of contents is
 *     encrypted;
 *   - more than MAX_ENTRIES entries, or a table larger than MAX_TABLE;
 *   - an entry's name differs between the table and the header in front of
 *     its data (the table/header trick), including the Unicode path field;
 *   - two entries' data overlap (the overlapping-entry bomb), or two
 *     entries share a name, ignoring letter case;
 *   - any length or offset points outside the file.
 * Each entry costs one read of about 30 bytes plus its name (two if its
 * header carries extra fields), so 10,000 entries read well under 1 MB.
 */
final class ZipReader
	{
	public const MAX_ENTRIES = 10000;
	public const MAX_TABLE   = 2097152;      // 2 MB
	public const MAX_NAME    = 1024;         // bytes
	public const MAX_READ    = 1048576;      // default cap for read()

	private const END      = "PK\x05\x06";
	private const END64    = "PK\x06\x06";
	private const LOCATOR  = "PK\x06\x07";
	private const CENTRAL  = "PK\x01\x02";
	private const LOCAL    = "PK\x03\x04";
	private const MARK16   = 0xFFFF;
	private const MARK32   = 0xFFFFFFFF;

	private const CP437 = "\u{00C7}\u{00FC}\u{00E9}\u{00E2}\u{00E4}\u{00E0}\u{00E5}\u{00E7}\u{00EA}\u{00EB}\u{00E8}\u{00EF}"
		. "\u{00EE}\u{00EC}\u{00C4}\u{00C5}\u{00C9}\u{00E6}\u{00C6}\u{00F4}\u{00F6}\u{00F2}\u{00FB}\u{00F9}"
		. "\u{00FF}\u{00D6}\u{00DC}\u{00A2}\u{00A3}\u{00A5}\u{20A7}\u{0192}\u{00E1}\u{00ED}\u{00F3}\u{00FA}"
		. "\u{00F1}\u{00D1}\u{00AA}\u{00BA}\u{00BF}\u{2310}\u{00AC}\u{00BD}\u{00BC}\u{00A1}\u{00AB}\u{00BB}"
		. "\u{2591}\u{2592}\u{2593}\u{2502}\u{2524}\u{2561}\u{2562}\u{2556}\u{2555}\u{2563}\u{2551}\u{2557}"
		. "\u{255D}\u{255C}\u{255B}\u{2510}\u{2514}\u{2534}\u{252C}\u{251C}\u{2500}\u{253C}\u{255E}\u{255F}"
		. "\u{255A}\u{2554}\u{2569}\u{2566}\u{2560}\u{2550}\u{256C}\u{2567}\u{2568}\u{2564}\u{2565}\u{2559}"
		. "\u{2558}\u{2552}\u{2553}\u{256B}\u{256A}\u{2518}\u{250C}\u{2588}\u{2584}\u{258C}\u{2590}\u{2580}"
		. "\u{03B1}\u{00DF}\u{0393}\u{03C0}\u{03A3}\u{03C3}\u{00B5}\u{03C4}\u{03A6}\u{0398}\u{03A9}\u{03B4}"
		. "\u{221E}\u{03C6}\u{03B5}\u{2229}\u{2261}\u{00B1}\u{2265}\u{2264}\u{2320}\u{2321}\u{00F7}\u{2248}"
		. "\u{00B0}\u{2219}\u{00B7}\u{221A}\u{207F}\u{00B2}\u{25A0}\u{00A0}";

	/** @param list<ZipEntry> $entries */
	private function __construct(private readonly ByteSource $src, private readonly array $entries)
		{
		}

	public static function open(ByteSource $src, int $maxEntries = self::MAX_ENTRIES, int $maxTable = self::MAX_TABLE): self
		{
		$size = $src->size();

		if ($size < 22)
			{
			throw new ReadError('truncated', 'Too short to be a ZIP.');
			}

		// ---- the end record: last 22 bytes plus a comment of up to 64 KB
		$tailLen = min($size, 22 + 65535);
		$tailAt  = $size - $tailLen;
		$tail    = $src->read($tailAt, $tailLen);
		$at      = -1;

		for ($p = $tailLen - 22; $p >= 0; $p--)
			{
			if (substr_compare($tail, self::END, $p, 4) === 0 && $p + 22 + self::u16($tail, $p + 20) === $tailLen)
				{
				$at = $p;
				break;
				}
			}

		if ($at < 0)
			{
			throw new ReadError('malformed', 'No ZIP end record where a ZIP ends.');
			}

		$endPos   = $tailAt + $at;
		$disk     = self::u16($tail, $at + 4);
		$cdDisk   = self::u16($tail, $at + 6);
		$onDisk   = self::u16($tail, $at + 8);
		$count    = self::u16($tail, $at + 10);
		$cdSize   = self::u32($tail, $at + 12);
		$cdOffset = self::u32($tail, $at + 16);
		$tableEnd = $endPos;

		// ---- ZIP64: a locator just before the end record
		if ($endPos >= 20 && $src->read($endPos - 20, 4) === self::LOCATOR)
			{
			$loc   = $src->read($endPos - 20, 20);
			$z64At = self::u64($loc, 8);

			if (self::u32($loc, 4) !== 0 || self::u32($loc, 16) > 1 || $z64At > $endPos - 20 - 56)
				{
				throw new ReadError('malformed', 'ZIP64 locator points outside the file.');
				}

			$rec = $src->read($z64At, 56);

			if (substr($rec, 0, 4) !== self::END64 || $z64At + 12 + self::u64($rec, 4) !== $endPos - 20)
				{
				throw new ReadError('malformed', 'ZIP64 end record is not where its locator says.');
				}

			$disk     = self::u32($rec, 16);
			$cdDisk   = self::u32($rec, 20);
			$onDisk   = self::u64($rec, 24);
			$count    = self::u64($rec, 32);
			$cdSize   = self::u64($rec, 40);
			$cdOffset = self::u64($rec, 48);
			$tableEnd = $z64At;
			}
		elseif ($count === self::MARK16 || $cdSize === self::MARK32 || $cdOffset === self::MARK32)
			{
			throw new ReadError('malformed', 'ZIP64 values without a ZIP64 end record.');
			}

		if ($disk !== 0 || $cdDisk !== 0 || $onDisk !== $count)
			{
			throw new ReadError('unsupported', 'ZIP split over several disks.');
			}

		if ($count > $maxEntries)
			{
			throw new ReadError('too-large', "More than {$maxEntries} entries.");
			}

		if ($cdSize > $maxTable)
			{
			throw new ReadError('too-large', 'Table of contents larger than ' . $maxTable . ' bytes.');
			}

		if ($cdOffset + $cdSize !== $tableEnd)
			{
			throw new ReadError('malformed', 'The table of contents does not end where the end record starts.');
			}

		if ($count * 46 > $cdSize)
			{
			throw new ReadError('malformed', 'Table of contents too small for its entries.');
			}

		$table = $src->read($cdOffset, $cdSize);

		// ---- the table of contents
		$pos     = 0;
		$entries = [];
		$seen    = [];
		$spans   = [];

		for ($i = 0; $i < $count; $i++)
			{
			if ($pos + 46 > $cdSize || substr_compare($table, self::CENTRAL, $pos, 4) !== 0)
				{
				throw new ReadError('malformed', "Table entry {$i} is not where the table says.");
				}

			$madeBy   = self::u16($table, $pos + 4) >> 8;
			$flags    = self::u16($table, $pos + 8);
			$method   = self::u16($table, $pos + 10);
			$crc      = self::u32($table, $pos + 16);
			$packed   = self::u32($table, $pos + 20);
			$unpacked = self::u32($table, $pos + 24);
			$nameLen  = self::u16($table, $pos + 28);
			$extraLen = self::u16($table, $pos + 30);
			$noteLen  = self::u16($table, $pos + 32);
			$diskNo   = self::u16($table, $pos + 34);
			$attrs    = self::u32($table, $pos + 38);
			$offset   = self::u32($table, $pos + 42);
			$recLen   = 46 + $nameLen + $extraLen + $noteLen;

			if ($nameLen === 0 || $nameLen > self::MAX_NAME)
				{
				throw new ReadError('malformed', "Entry {$i} has a name of {$nameLen} bytes.");
				}

			if ($pos + $recLen > $cdSize)
				{
				throw new ReadError('malformed', "Table entry {$i} runs past the table.");
				}

			if (($flags & 0x2000) !== 0 || ($flags & 0x0040) !== 0)
				{
				throw new ReadError('encrypted', 'The ZIP\'s table of contents is encrypted.');
				}

			$rawName = substr($table, $pos + 46, $nameLen);
			$extra   = self::extras(substr($table, $pos + 46 + $nameLen, $extraLen), $i);

			// ZIP64 sizes and offset, in this order, only for fields marked
			if (isset($extra[0x0001]))
				{
				$z = $extra[0x0001];
				$k = 0;

				$take = static function () use ($z, &$k, $i): int
					{
					if (strlen($z) < $k + 8)
						{
						throw new ReadError('malformed', "Entry {$i}'s ZIP64 field is short.");
						}

					$k += 8;

					return self::u64($z, $k - 8);
					};

				if ($unpacked === self::MARK32)
					{
					$unpacked = $take();
					}

				if ($packed === self::MARK32)
					{
					$packed = $take();
					}

				if ($offset === self::MARK32)
					{
					$offset = $take();
					}

				if ($diskNo === self::MARK16 && strlen($z) >= $k + 4)
					{
					$diskNo = self::u32($z, $k);
					}
				}

			if ($unpacked === self::MARK32 || $packed === self::MARK32 || $offset === self::MARK32)
				{
				throw new ReadError('malformed', "Entry {$i} needs a ZIP64 field it lacks.");
				}

			if ($diskNo !== 0)
				{
				throw new ReadError('unsupported', 'ZIP split over several disks.');
				}

			$name    = self::decodeName($rawName, ($flags & 0x0800) !== 0, $i);
			$altName = isset($extra[0x7075]) ? self::unicodePath($extra[0x7075], $i) : '';

			foreach (array_unique([$name, $altName]) as $n)
				{
				if ($n === '')
					{
					continue;
					}

				$key = mb_strtolower(str_replace('\\', '/', $n), 'UTF-8');

				if (isset($seen[$key]))
					{
					throw new ReadError('malformed', 'Two entries named ' . $n . '.');
					}

				$seen[$key] = true;
				}

			// ---- the header in front of the data must agree
			if ($offset + 30 + $nameLen > $cdOffset)
				{
				throw new ReadError('malformed', "Entry {$i}'s data header is outside the data area.");
				}

			$head = $src->read($offset, 30 + $nameLen);

			if (substr($head, 0, 4) !== self::LOCAL)
				{
				throw new ReadError('malformed', "Entry {$i} has no data header where the table says.");
				}

			if (self::u16($head, 26) !== $nameLen || substr($head, 30) !== $rawName)
				{
				throw new ReadError('mismatch', "Entry {$i} has one name in the table of contents and another in front of its data.");
				}

			if (self::u16($head, 8) !== $method || (self::u16($head, 6) & 0x0001) !== ($flags & 0x0001))
				{
				throw new ReadError('mismatch', "Entry {$i}'s data header disagrees with the table of contents.");
				}

			$localExtraLen = self::u16($head, 28);
			$localAlt      = '';

			if ($localExtraLen > 0)
				{
				if ($offset + 30 + $nameLen + $localExtraLen > $cdOffset)
					{
					throw new ReadError('malformed', "Entry {$i}'s data header runs past the data area.");
					}

				$localExtra = self::extras($src->read($offset + 30 + $nameLen, $localExtraLen), $i);
				$localAlt   = isset($localExtra[0x7075]) ? self::unicodePath($localExtra[0x7075], $i) : '';
				}

			if ($localAlt !== $altName)
				{
				throw new ReadError('mismatch', "Entry {$i} has one Unicode name in the table of contents and another in front of its data.");
				}

			$dataAt = $offset + 30 + $nameLen + $localExtraLen;

			if ($packed > $cdOffset - $dataAt)
				{
				throw new ReadError('malformed', "Entry {$i}'s data runs past the data area.");
				}

			$isFolder = str_ends_with($name, '/');

			if ($isFolder && $unpacked !== 0)
				{
				throw new ReadError('malformed', "Folder entry {$i} has content.");
				}

			$spans[]   = [$offset, $dataAt + $packed];
			$entries[] = new ZipEntry($name, $altName, $method, $flags, $crc, $packed, $unpacked, $offset, $dataAt, $isFolder, ($flags & 0x0001) !== 0, in_array($madeBy, [3, 19], true) ? $attrs >> 16 : 0);
			$pos      += $recLen;
			}

		if ($pos !== $cdSize)
			{
			throw new ReadError('malformed', 'The table of contents is larger than its entries.');
			}

		// ---- the first entry starts the file: nothing is hidden in front
		// (a program with a ZIP on its end is a self-unpacking program)
		usort($spans, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

		if (($spans === [] ? $cdOffset : $spans[0][0]) !== 0)
			{
			throw new ReadError('malformed', 'Something other than the ZIP comes before it.');
			}

		// ---- no two entries' data may overlap
		for ($i = 1, $n = count($spans); $i < $n; $i++)
			{
			if ($spans[$i][0] < $spans[$i - 1][1])
				{
				throw new ReadError('malformed', 'Two entries share the same data.');
				}
			}

		return new self($src, $entries);
		}

	/** @return list<ZipEntry> */
	public function entries(): array
		{
		return $this->entries;
		}

	public function count(): int
		{
		return count($this->entries);
		}

	/** Exact name, or with $anyCase, ignoring letter case. */
	public function find(string $name, bool $anyCase = false): ?ZipEntry
		{
		foreach ($this->entries as $e)
			{
			if ($e->name === $name || ($anyCase && strcasecmp($e->name, $name) === 0))
				{
				return $e;
				}
			}

		return null;
		}

	/** Sum of every entry's unpacked size. */
	public function unpackedTotal(): int
		{
		$t = 0;

		foreach ($this->entries as $e)
			{
			$t += $e->size;
			}

		return $t;
		}

	/**
	 * One entry's content, in memory, at most $max bytes unpacked. Checks
	 * the unpacked size and the checksum the ZIP states.
	 */
	public function read(ZipEntry $e, int $max = self::MAX_READ): string
		{
		if ($e->isFolder)
			{
			return '';
			}

		if ($e->encrypted)
			{
			throw new ReadError('encrypted', $e->name . ' is locked with a password.');
			}

		if ($e->size > $max)
			{
			throw new ReadError('too-large', $e->name . ' is larger than ' . $max . ' bytes unpacked.');
			}

		if ($e->method === 0)
			{
			if ($e->packedSize !== $e->size)
				{
				throw new ReadError('malformed', $e->name . ' is stored with two different sizes.');
				}

			$data = $this->src->read($e->dataOffset, $e->size);
			}
		elseif ($e->method === 8)
			{
			// Deflate never needs much more room than the data itself.
			if ($e->packedSize > $max + intdiv($max, 100) + 1024)
				{
				throw new ReadError('too-large', $e->name . ' is too large packed.');
				}

			$packed = $this->src->read($e->dataOffset, $e->packedSize);

			set_error_handler(static fn (): bool => true);

			try
				{
				$data = gzinflate($packed, max(1, $e->size));
				}
			finally
				{
				restore_error_handler();
				}

			if ($data === false)
				{
				throw new ReadError('malformed', $e->name . ' does not unpack to the size the ZIP states.');
				}
			}
		else
			{
			throw new ReadError('unsupported', $e->name . " is packed with method {$e->method}.");
			}

		if (strlen($data) !== $e->size)
			{
			throw new ReadError('mismatch', $e->name . ' unpacks to a different size than the ZIP states.');
			}

		if ((int) hexdec(hash('crc32b', $data)) !== $e->crc)
			{
			throw new ReadError('mismatch', $e->name . ' does not match its checksum.');
			}

		return $data;
		}

	// ---------------------------------------------------------- helpers

	/** @return array<int,string> extra field id => data (first of each id) */
	private static function extras(string $raw, int $i): array
		{
		$out = [];
		$pos = 0;
		$len = strlen($raw);

		while ($pos < $len)
			{
			if ($pos + 4 > $len)
				{
				throw new ReadError('malformed', "Entry {$i} has a broken extra field.");
				}

			$id = self::u16($raw, $pos);
			$n  = self::u16($raw, $pos + 2);

			if ($pos + 4 + $n > $len)
				{
				throw new ReadError('malformed', "Entry {$i} has an extra field longer than its space.");
				}

			if (isset($out[$id]))
				{
				throw new ReadError('malformed', "Entry {$i} has the same extra field twice.");
				}

			$out[$id] = substr($raw, $pos + 4, $n);
			$pos     += 4 + $n;
			}

		return $out;
		}

	private static function unicodePath(string $field, int $i): string
		{
		if (strlen($field) < 6 || ord($field[0]) !== 1)
			{
			throw new ReadError('malformed', "Entry {$i} has a broken Unicode name.");
			}

		$name = substr($field, 5);

		if (!mb_check_encoding($name, 'UTF-8') || str_contains($name, "\0"))
			{
			throw new ReadError('malformed', "Entry {$i}'s Unicode name is not UTF-8.");
			}

		return $name;
		}

	private static function decodeName(string $raw, bool $utf8, int $i): string
		{
		if (str_contains($raw, "\0"))
			{
			throw new ReadError('malformed', "Entry {$i}'s name holds a NUL byte.");
			}

		if (mb_check_encoding($raw, 'UTF-8'))
			{
			return $raw;
			}

		if ($utf8)
			{
			throw new ReadError('malformed', "Entry {$i}'s name says UTF-8 but is not.");
			}

		static $table = null;
		$table ??= mb_str_split(self::CP437, 1, 'UTF-8');
		$out = '';

		for ($k = 0, $n = strlen($raw); $k < $n; $k++)
			{
			$b    = ord($raw[$k]);
			$out .= $b < 128 ? $raw[$k] : $table[$b - 128];
			}

		return $out;
		}

	private static function u16(string $s, int $at): int
		{
		return unpack('v', $s, $at)[1];
		}

	private static function u32(string $s, int $at): int
		{
		return unpack('V', $s, $at)[1];
		}

	private static function u64(string $s, int $at): int
		{
		$v = unpack('P', $s, $at)[1];

		if ($v < 0)
			{
			throw new ReadError('too-large', 'A 64-bit size beyond what can be stored.');
			}

		return $v;
		}
	}
