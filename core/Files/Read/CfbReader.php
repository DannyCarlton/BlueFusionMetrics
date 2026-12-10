<?php
declare(strict_types=1);

namespace Bfm\Core\Files\Read;

/**
 * Reads the container old Office files are kept in (Compound File Binary,
 * MS-CFB): a small file system packed into one file. Used for doc and xls
 * (C4 F4b): the list of what is inside, and one stream's content on
 * request. OldOffice decides what the list means.
 *
 * open() refuses, rather than guessing, when:
 *   - the header is not a version 3 or 4 compound file;
 *   - any chain of sectors (allocation table, its extension, the folder
 *     list, a stream) points outside the file or comes back on itself;
 *   - the folder tree points outside its list or reaches an entry twice;
 *   - more than MAX_ENTRIES entries, or an allocation table larger than
 *     the file needs.
 * Streams are read by mapping offsets onto their sectors, a run of
 * neighbouring sectors at a time, never the whole file at once.
 */
final class CfbReader
	{
	public const MAX_ENTRIES = 65536;
	public const MAX_READ    = 8388608;     // default cap for read()

	private const SIGNATURE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";
	private const END       = 0xFFFFFFFE;
	private const MAX_SECT  = 0xFFFFFFFA;
	private const NONE      = 0xFFFFFFFF;
	private const MINI      = 64;
	private const CUTOFF    = 4096;

	private int $sectorSize;
	private int $sectors;
	private string $fat = '';
	private string $miniFat = '';
	/** @var list<int> */
	private array $miniStream = [];
	private int $miniStreamSize = 0;

	/** @var array<string,array{path:string, name:string, type:string, start:int, size:int, clsid:string}> upper-case path => entry */
	private array $entries = [];

	private string $rootClsid = '';

	private function __construct(private readonly ByteSource $src)
		{
		}

	public static function open(ByteSource $src): self
		{
		$r = new self($src);
		$r->load();

		return $r;
		}

	/**
	 * Everything inside, storages (folders) and streams (files), with paths
	 * such as "Macros/VBA/dir", sorted by path.
	 *
	 * @return list<array{path:string, name:string, type:string, start:int, size:int, clsid:string}>
	 */
	public function entries(): array
		{
		return array_values($this->entries);
		}

	/**
	 * The class id written on the root entry ("000C1084-0000-0000-C000-
	 * 000000000046" for a Windows installer), upper case; '' when none.
	 */
	public function rootClsid(): string
		{
		return $this->rootClsid;
		}

	/** Names compare without letter case, as in Office. */
	public function find(string $path): ?array
		{
		return $this->entries[self::key($path)] ?? null;
		}

	public function has(string $path): bool
		{
		return isset($this->entries[self::key($path)]);
		}

	/** A whole stream, at most $max bytes. */
	public function read(string $path, int $max = self::MAX_READ): string
		{
		$e = $this->stream($path);

		if ($e['size'] > $max)
			{
			throw new ReadError('too-large', $path . ' is larger than ' . $max . ' bytes.');
			}

		return $this->readPart($path, 0, $e['size']);
		}

	/** $length bytes of a stream from $offset. */
	public function readPart(string $path, int $offset, int $length): string
		{
		$e = $this->stream($path);

		if ($offset < 0 || $length < 0 || $offset > $e['size'] || $length > $e['size'] - $offset)
			{
			throw new ReadError('truncated', "Read past the end of {$path}.");
			}

		if ($length === 0)
			{
			return '';
			}

		if ($e['size'] < self::CUTOFF)
			{
			return $this->readMini($e, $offset, $length);
			}

		$chain = $this->chain($this->fat, $e['start'], $this->sectors);

		if (count($chain) * $this->sectorSize < $e['size'])
			{
			throw new ReadError('truncated', $path . ' is longer than its sectors.');
			}

		return $this->readChain($chain, $offset, $length);
		}

	public function size(string $path): int
		{
		return $this->stream($path)['size'];
		}

	// ------------------------------------------------------------ loading

	private function load(): void
		{
		$size = $this->src->size();

		if ($size < 512)
			{
			throw new ReadError('truncated', 'Too short to be an old Office file.');
			}

		$h = $this->src->read(0, 512);

		if (substr($h, 0, 8) !== self::SIGNATURE)
			{
			throw new ReadError('malformed', 'Not an old Office file (no compound file signature).');
			}

		$major = self::u16($h, 0x1A);
		$shift = self::u16($h, 0x1E);

		if (self::u16($h, 0x1C) !== 0xFFFE || !(($major === 3 && $shift === 9) || ($major === 4 && $shift === 12)) || self::u16($h, 0x20) !== 6)
			{
			throw new ReadError('unsupported', 'An old Office container of an unknown version.');
			}

		if (self::u32($h, 0x38) !== self::CUTOFF)
			{
			throw new ReadError('malformed', 'Unusual small-stream size.');
			}

		$this->sectorSize = 1 << $shift;

		if ($size < $this->sectorSize * 2)
			{
			throw new ReadError('truncated', 'Too short for its own header.');
			}

		// Sector n starts at (n + 1) * sector size. A last sector cut short
		// still counts; reads check the real end.
		$this->sectors = intdiv($size - 1, $this->sectorSize);

		$fatCount   = self::u32($h, 0x2C);
		$firstDir   = self::u32($h, 0x30);
		$firstMini  = self::u32($h, 0x3C);
		$miniCount  = self::u32($h, 0x40);
		$firstDifat = self::u32($h, 0x44);
		$difatCount = self::u32($h, 0x48);
		$perSector  = intdiv($this->sectorSize, 4);

		// The table needs one entry per sector; more sectors than that is a lie.
		if ($fatCount === 0 || $fatCount > intdiv($this->sectors, $perSector) + 1 || $fatCount > $this->sectors)
			{
			throw new ReadError('malformed', 'Allocation table size does not fit the file.');
			}

		// ---- where the allocation table lives: 109 in the header, then a chain
		$fatSectors = array_slice(array_values(unpack('V109', $h, 0x4C)), 0, min(109, $fatCount));
		$seen       = [];
		$d          = $firstDifat;

		for ($k = 0; count($fatSectors) < $fatCount; $k++)
			{
			if ($k >= $difatCount || $d >= $this->sectors || $d > self::MAX_SECT)
				{
				throw new ReadError('malformed', 'Allocation table list ends early.');
				}

			if (isset($seen[$d]))
				{
				throw new ReadError('loop', 'Allocation table list comes back on itself.');
				}

			$seen[$d] = true;
			$vals     = array_values(unpack('V' . $perSector, $this->sectorBytes($d)));
			$next     = array_pop($vals);

			foreach ($vals as $v)
				{
				if (count($fatSectors) < $fatCount)
					{
					$fatSectors[] = $v;
					}
				}

			$d = $next;
			}

		foreach ($fatSectors as $s)
			{
			if ($s >= $this->sectors)
				{
				throw new ReadError('malformed', 'Allocation table sector outside the file.');
				}
			}

		$this->fat = $this->readSectorList($fatSectors);

		// ---- the folder list
		$dirChain = $this->chain($this->fat, $firstDir, intdiv(self::MAX_ENTRIES * 128, $this->sectorSize));
		$dir      = $this->readSectorList($dirChain);
		$raw      = [];

		for ($p = 0, $n = intdiv(strlen($dir), 128); $p < $n; $p++)
			{
			$raw[] = substr($dir, $p * 128, 128);
			}

		if ($raw === [] || ord($raw[0][0x42]) !== 5)
			{
			throw new ReadError('malformed', 'No root entry.');
			}

		$root            = $this->entry($raw[0], $major, 0);
		$this->rootClsid = $root['clsid'];

		// ---- the small-stream area (inside the root entry's stream)
		if ($miniCount > 0)
			{
			$miniFatChain = $this->chain($this->fat, $firstMini, $miniCount);

			if (count($miniFatChain) !== $miniCount)
				{
				throw new ReadError('malformed', 'Small-stream table is shorter than the header says.');
				}

			$this->miniFat = $this->readSectorList($miniFatChain);
			}

		if ($root['size'] > 0)
			{
			$this->miniStream     = $this->chain($this->fat, $root['start'], $this->sectors);
			$this->miniStreamSize = $root['size'];

			if (count($this->miniStream) * $this->sectorSize < $root['size'])
				{
				throw new ReadError('truncated', 'Small-stream area is longer than its sectors.');
				}
			}

		// ---- the tree: each storage's children are a tree of siblings
		$visited = [0 => true];
		$stack   = [[self::u32($raw[0], 0x4C), '']];

		while ($stack !== [])
			{
			[$id, $parent] = array_pop($stack);

			if ($id === self::NONE)
				{
				continue;
				}

			if ($id >= count($raw))
				{
				throw new ReadError('malformed', 'Folder tree points outside its list.');
				}

			if (isset($visited[$id]))
				{
				throw new ReadError('loop', 'Folder tree reaches an entry twice.');
				}

			$visited[$id] = true;
			$e            = $this->entry($raw[$id], $major, $id);

			if ($e['type'] === 'unused')
				{
				throw new ReadError('malformed', 'Folder tree points at an unused entry.');
				}

			$e['path'] = $parent === '' ? $e['name'] : $parent . '/' . $e['name'];
			$key       = self::key($e['path']);

			if (isset($this->entries[$key]))
				{
				throw new ReadError('malformed', 'Two entries named ' . $e['path'] . '.');
				}

			if (count($this->entries) >= self::MAX_ENTRIES)
				{
				throw new ReadError('too-large', 'More than ' . self::MAX_ENTRIES . ' entries.');
				}

			$this->entries[$key] = $e;

			$stack[] = [self::u32($raw[$id], 0x44), $parent];
			$stack[] = [self::u32($raw[$id], 0x48), $parent];

			if ($e['type'] === 'storage')
				{
				$stack[] = [self::u32($raw[$id], 0x4C), $e['path']];
				}
			}

		ksort($this->entries, SORT_STRING);
		}

	/** @return array{path:string, name:string, type:string, start:int, size:int, clsid:string} */
	private function entry(string $raw, int $major, int $id): array
		{
		$type    = ord($raw[0x42]);
		$nameLen = self::u16($raw, 0x40);

		if ($type === 0)
			{
			return ['path' => '', 'name' => '', 'type' => 'unused', 'start' => 0, 'size' => 0, 'clsid' => ''];
			}

		if (!in_array($type, [1, 2, 5], true) || $nameLen < 2 || $nameLen > 64 || $nameLen % 2 !== 0)
			{
			throw new ReadError('malformed', "Entry {$id} is not well formed.");
			}

		$name = mb_convert_encoding(substr($raw, 0, $nameLen - 2), 'UTF-8', 'UTF-16LE');

		if ($name === '' || str_contains($name, '/') || str_contains($name, "\0"))
			{
			throw new ReadError('malformed', "Entry {$id} has an unusable name.");
			}

		$size = $major === 3 ? self::u32($raw, 0x78) : self::u64($raw, 0x78);

		return [
			'path'  => $name,
			'name'  => $name,
			'type'  => $type === 2 ? 'stream' : ($type === 1 ? 'storage' : 'root'),
			'start' => self::u32($raw, 0x74),
			'size'  => $type === 1 ? 0 : $size,
			'clsid' => self::guid(substr($raw, 0x50, 16)),
			];
		}

	/** A class id as text, or '' when it is all zeros. */
	private static function guid(string $b): string
		{
		if ($b === str_repeat("\0", 16))
			{
			return '';
			}

		$p = unpack('Va/vb/vc', $b);

		return sprintf('%08X-%04X-%04X-%s-%s', $p['a'], $p['b'], $p['c'], strtoupper(bin2hex(substr($b, 8, 2))), strtoupper(bin2hex(substr($b, 10, 6))));
		}

	// ------------------------------------------------------------ chains

	/**
	 * Follows a chain through $table from $start: sector numbers in order.
	 * $limit is the most a well-formed chain could hold. $mini: $table is
	 * the small-stream table, whose sectors are not file sectors.
	 *
	 * @return list<int>
	 */
	private function chain(string $table, int $start, int $limit, bool $mini = false): array
		{
		$out     = [];
		$seen    = [];
		$entries = intdiv(strlen($table), 4);
		$s       = $start;

		while ($s !== self::END)
			{
			if ($s > self::MAX_SECT || $s >= $entries || (!$mini && $s >= $this->sectors))
				{
				throw new ReadError('malformed', 'A sector chain points outside the file.');
				}

			if (isset($seen[$s]))
				{
				throw new ReadError('loop', 'A sector chain comes back on itself.');
				}

			if (count($out) >= $limit)
				{
				throw new ReadError('too-large', 'A sector chain is longer than its stream could need.');
				}

			$seen[$s] = true;
			$out[]    = $s;
			$s        = self::u32($table, $s * 4);
			}

		return $out;
		}

	/** @param list<int> $sectors */
	private function readSectorList(array $sectors): string
		{
		return $sectors === [] ? '' : $this->readChain($sectors, 0, count($sectors) * $this->sectorSize, true);
		}

	/**
	 * $length bytes from $offset of the stream made of $chain, reading
	 * neighbouring sectors in one go. $tolerateShortEnd: a last sector cut
	 * short by the end of the file reads as zeros (table sectors only).
	 *
	 * @param list<int> $chain
	 */
	private function readChain(array $chain, int $offset, int $length, bool $tolerateShortEnd = false): string
		{
		$ss    = $this->sectorSize;
		$out   = '';
		$i     = intdiv($offset, $ss);
		$inner = $offset % $ss;
		$n     = count($chain);

		while ($length > 0)
			{
			if ($i >= $n)
				{
				throw new ReadError('truncated', 'A stream is longer than its sectors.');
				}

			// a run of neighbouring sectors
			$j = $i;

			while ($j + 1 < $n && $chain[$j + 1] === $chain[$j] + 1 && ($j - $i + 1) * $ss - $inner < $length)
				{
				$j++;
				}

			$take  = min($length, ($j - $i + 1) * $ss - $inner);
			$at    = ($chain[$i] + 1) * $ss + $inner;
			$avail = $this->src->size() - $at;

			if ($tolerateShortEnd && $avail < $take && $avail >= 0)
				{
				$out .= $this->src->read($at, $avail) . str_repeat("\0", $take - $avail);
				}
			else
				{
				$out .= $this->src->read($at, $take);
				}

			$length -= $take;
			$inner   = 0;
			$i       = $j + 1;
			}

		return $out;
		}

	/** @param array{path:string, start:int, size:int} $e */
	private function readMini(array $e, int $offset, int $length): string
		{
		$chain = $this->chain($this->miniFat, $e['start'], intdiv(self::CUTOFF, self::MINI), true);

		if (count($chain) * self::MINI < $e['size'])
			{
			throw new ReadError('truncated', $e['path'] . ' is longer than its small sectors.');
			}

		$out = '';
		$i   = intdiv($offset, self::MINI);
		$in  = $offset % self::MINI;

		while ($length > 0)
			{
			$take = min($length, self::MINI - $in);
			$at   = $chain[$i] * self::MINI + $in;

			if ($at + $take > $this->miniStreamSize)
				{
				throw new ReadError('malformed', $e['path'] . ' points outside the small-stream area.');
				}

			$out    .= $this->readChain($this->miniStream, $at, $take);
			$length -= $take;
			$in      = 0;
			$i++;
			}

		return $out;
		}

	private function sectorBytes(int $s): string
		{
		return $this->readChain([$s], 0, $this->sectorSize, true);
		}

	/** @return array{path:string, name:string, type:string, start:int, size:int} */
	private function stream(string $path): array
		{
		$e = $this->find($path);

		if ($e === null || $e['type'] !== 'stream')
			{
			throw new ReadError('malformed', 'No stream named ' . $path . '.');
			}

		return $e;
		}

	private static function key(string $path): string
		{
		return mb_strtoupper($path, 'UTF-8');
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
