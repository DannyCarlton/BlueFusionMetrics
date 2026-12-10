<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

/**
 * Writes a zip file to a stream as it is built, never holding the whole of
 * it (M1 Part 17 step 27b; P17-Q4 A, Q7 A: a module's data is downloaded
 * straight to the browser and no copy is left on the server).
 *
 * No ZipArchive (it is not on every host). Entries are compressed with
 * PHP's own deflate, which zlib gives and the installer requires
 * (Requirements: zlib is fatal when missing), so this needs nothing the
 * site does not already need. section 15 of M1-BUILDPLAN.md asked for a
 * stored-only writer for the same reason; deflate costs nothing more.
 *
 *   $zip = new ZipWriter($out);                  any writable stream
 *   $zip->addString('README.txt', $text);        known bytes: CRC and sizes
 *                                                go in the local header
 *   $zip->begin('tables/note.csv');              bytes as they come:
 *   $zip->write($line); ...                      sizes follow the data in a
 *   $zip->end();                                 data descriptor (flag bit 3)
 *   $zip->addFile('files/1/photo.jpg', $path);   a file on disk, in pieces
 *   $zip->finish();                              the central directory
 *
 * NAMES are checked before anything is written for an entry: UTF-8 (flag
 * bit 11 says so), forward slashes, no empty, "." or ".." part, no leading
 * slash, no backslash, no control character, no ':' (a drive letter or an
 * alternate stream on Windows), each name once. A caller builds names from
 * table and file names; the check is what keeps one from writing outside
 * the folder it is unpacked into.
 *
 * LIMITS. No Zip64: at most 65,535 entries and 4 GB less one byte for any
 * entry, packed or not, and for the whole file. A caller that can say the
 * size ahead (the download page adds up the files) refuses before it
 * starts; this class refuses (ZipTooLarge) at the moment a limit would be
 * passed, as the last guard, and the file is then short and unreadable
 * rather than wrong.
 *
 * Times are written as given (a Unix time, shown in UTC), to the two
 * seconds a zip can hold. Entries are not encrypted. Machinery: never on
 * Deps; knows nothing of modules.
 */
final class ZipWriter
	{
	/** The most of anything a zip without Zip64 can say. */
	public const MAX_BYTES = 0xFFFFFFFF;

	/** The most entries a zip without Zip64 can list. */
	public const MAX_ENTRIES = 0xFFFF;

	/** Bytes read from a file, or deflated, at a time. */
	private const PIECE = 65536;

	/** zlib's level: a little slower than the default, much smaller CSV. */
	private const LEVEL = 6;

	/** Endings of files that are already packed: stored, not deflated again. */
	private const PACKED = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'mp3', 'm4a', 'aac', 'ogg', 'oga', 'opus', 'mp4',
		'm4v', 'mov', 'webm', 'mkv', 'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp',
		'epub', 'jar', 'woff', 'woff2', 'pdf'];

	private const DEFLATE = 8;
	private const STORE   = 0;

	/** Flag bit 3: sizes and CRC follow the data. Bit 11: the name is UTF-8. */
	private const FLAG_LATER = 0x0008;
	private const FLAG_UTF8  = 0x0800;

	/** @var resource */
	private $out;

	/** Bytes written so far: where the next record starts. */
	private int $offset = 0;

	/** @var list<array{name:string,method:int,flags:int,time:int,date:int,crc:int,packed:int,size:int,at:int}> */
	private array $entries = [];

	/** @var array<string,true> names written, folded to lower case (Windows would merge them) */
	private array $names = [];

	/** The entry being written by begin()/write()/end(), or null. */
	private ?array $open = null;

	private ?\DeflateContext $deflate = null;

	private ?\HashContext $crc = null;

	private bool $finished = false;

	/**
	 * @param resource $out a stream opened for writing (php://output, a
	 *                      file, php://memory); written in order, never sought
	 */
	public function __construct($out)
		{
		if (!is_resource($out))
			{
			throw new \InvalidArgumentException('A zip is written to an open stream.');
			}

		$this->out = $out;
		}

	/** Bytes written so far. */
	public function written(): int
		{
		return $this->offset;
		}

	/** Entries written so far. */
	public function count(): int
		{
		return count($this->entries);
		}

	/**
	 * One entry whose bytes are all known now. Deflated when that makes it
	 * smaller, stored otherwise.
	 *
	 * @param int|null $time a Unix time; null: now
	 */
	public function addString(string $name, string $bytes, ?int $time = null): void
		{
		$this->ready($name);

		if (strlen($bytes) > self::MAX_BYTES)
			{
			throw new ZipTooLarge('"' . $name . '" is larger than a zip without Zip64 can hold (4 GB).');
			}

		$crc    = (int) hexdec(hash('crc32b', $bytes));
		$packed = $bytes === '' ? '' : gzdeflate($bytes, self::LEVEL);

		if (!is_string($packed))
			{
			throw new \RuntimeException('zlib could not deflate "' . $name . '".');
			}

		$method = $bytes !== '' && strlen($packed) < strlen($bytes) ? self::DEFLATE : self::STORE;
		$data   = $method === self::DEFLATE ? $packed : $bytes;

		[$dosTime, $dosDate] = self::dos($time ?? time());

		$entry = ['name' => $name, 'method' => $method, 'flags' => self::FLAG_UTF8, 'time' => $dosTime, 'date' => $dosDate,
			'crc' => $crc, 'packed' => strlen($data), 'size' => strlen($bytes), 'at' => $this->offset];

		$this->room(30 + strlen($name) + strlen($data));
		$this->emit($this->localHeader($entry));
		$this->emit($data);
		$this->entries[] = $entry;
		}

	/**
	 * Starts an entry whose bytes come in pieces (write()), ended by end().
	 * Deflated unless $store.
	 *
	 * @param int|null $time a Unix time; null: now
	 */
	public function begin(string $name, ?int $time = null, bool $store = false): void
		{
		$this->ready($name);

		[$dosTime, $dosDate] = self::dos($time ?? time());

		$entry = ['name' => $name, 'method' => $store ? self::STORE : self::DEFLATE, 'flags' => self::FLAG_UTF8 | self::FLAG_LATER,
			'time' => $dosTime, 'date' => $dosDate, 'crc' => 0, 'packed' => 0, 'size' => 0, 'at' => $this->offset];

		$this->room(30 + strlen($name));
		$this->emit($this->localHeader($entry));

		$deflate = $store ? null : deflate_init(ZLIB_ENCODING_RAW, ['level' => self::LEVEL]);

		if ($deflate === false)
			{
			throw new \RuntimeException('zlib could not start deflating "' . $name . '".');
			}

		$this->open    = $entry;
		$this->crc     = hash_init('crc32b');
		$this->deflate = $deflate;
		}

	/** More bytes of the entry begin() started. */
	public function write(string $bytes): void
		{
		if ($this->open === null)
			{
			throw new \LogicException('write() comes between begin() and end().');
			}

		if ($bytes === '')
			{
			return;
			}

		if ($this->open['size'] + strlen($bytes) > self::MAX_BYTES)
			{
			throw new ZipTooLarge('"' . $this->open['name'] . '" is larger than a zip without Zip64 can hold (4 GB).');
			}

		hash_update($this->crc, $bytes);
		$this->open['size'] += strlen($bytes);

		$data = $this->deflate === null ? $bytes : deflate_add($this->deflate, $bytes, ZLIB_NO_FLUSH);
		$this->packedOut($data);
		}

	/** Ends the entry begin() started: the rest of the packed bytes, then its sizes. */
	public function end(): void
		{
		if ($this->open === null)
			{
			throw new \LogicException('end() follows begin().');
			}

		if ($this->deflate !== null)
			{
			$this->packedOut(deflate_add($this->deflate, '', ZLIB_FINISH));
			}

		$this->open['crc'] = (int) hexdec(hash_final($this->crc));

		$this->room(16);
		$this->emit(pack('VVVV', 0x08074b50, $this->open['crc'], $this->open['packed'], $this->open['size']));

		$this->entries[] = $this->open;
		$this->open      = null;
		$this->deflate   = null;
		$this->crc       = null;
		}

	/**
	 * A file on disk, read in pieces. Stored when its ending says it is
	 * already packed (a photo, a video, an office file), deflated otherwise.
	 *
	 * @param int|null $time a Unix time; null: the file's own
	 * @return int the file's size
	 */
	public function addFile(string $name, string $path, ?int $time = null): int
		{
		$fh = @fopen($path, 'rb');

		if ($fh === false)
			{
			throw new \RuntimeException('The file for "' . $name . '" could not be opened.');
			}

		try
			{
			$ending = strtolower(pathinfo($name, PATHINFO_EXTENSION));
			$this->begin($name, $time ?? ((int) @filemtime($path) ?: null), in_array($ending, self::PACKED, true));

			while (!feof($fh))
				{
				$piece = fread($fh, self::PIECE);

				if ($piece === false)
					{
					throw new \RuntimeException('The file for "' . $name . '" could not be read to its end.');
					}

				$this->write($piece);
				}

			$size = $this->open['size'];
			$this->end();

			return $size;
			}
		finally
			{
			fclose($fh);
			}
		}

	/** The central directory and its end record. Nothing may be added after. */
	public function finish(): void
		{
		if ($this->open !== null)
			{
			throw new \LogicException('"' . $this->open['name'] . '" was begun and not ended.');
			}

		if ($this->finished)
			{
			throw new \LogicException('The zip is already finished.');
			}

		$start = $this->offset;

		foreach ($this->entries as $e)
			{
			$this->room(46 + strlen($e['name']));
			$this->emit(pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, $e['flags'], $e['method'], $e['time'], $e['date'], $e['crc'],
				$e['packed'], $e['size'], strlen($e['name']), 0, 0, 0, 0, 0, $e['at']) . $e['name']);
			}

		$size = $this->offset - $start;

		$this->room(22);
		$this->emit(pack('VvvvvVVv', 0x06054b50, 0, 0, count($this->entries), count($this->entries), $size, $start, 0));
		$this->finished = true;
		}

	/**
	 * Why a name cannot be an entry's, or null when it can (see the header).
	 * Public so a caller can clean a name before it is too late.
	 */
	public static function nameFault(string $name): ?string
		{
		if ($name === '')
			{
			return 'An entry needs a name.';
			}

		if (strlen($name) > 1024)
			{
			return 'An entry\'s name is at most 1,024 bytes.';
			}

		if (!mb_check_encoding($name, 'UTF-8'))
			{
			return 'An entry\'s name is UTF-8.';
			}

		if (preg_match('/[\x00-\x1F\x7F\\\\:]/', $name) === 1)
			{
			return '"' . $name . '": a name holds no control character, backslash or colon.';
			}

		$folder = str_ends_with($name, '/');

		foreach (explode('/', $folder ? substr($name, 0, -1) : $name) as $part)
			{
			if ($part === '' || $part === '.' || $part === '..')
				{
				return '"' . $name . '": a name has no empty, "." or ".." part and does not start with "/".';
				}
			}

		return null;
		}

	// ----------------------------------------------------------- internals

	/** Checks a new entry may start: nothing open, not finished, a good and new name, room for one more. */
	private function ready(string $name): void
		{
		if ($this->finished)
			{
			throw new \LogicException('The zip is already finished.');
			}

		if ($this->open !== null)
			{
			throw new \LogicException('"' . $this->open['name'] . '" is still being written; end() it first.');
			}

		$fault = self::nameFault($name);

		if ($fault !== null)
			{
			throw new \InvalidArgumentException($fault);
			}

		$key = mb_strtolower($name, 'UTF-8');

		if (isset($this->names[$key]))
			{
			throw new \InvalidArgumentException('"' . $name . '" is already in the zip.');
			}

		if (count($this->entries) >= self::MAX_ENTRIES)
			{
			throw new ZipTooLarge('A zip without Zip64 holds at most 65,535 entries.');
			}

		$this->names[$key] = true;
		}

	/** Packed bytes of the open entry, counted and written. */
	private function packedOut(string|false $data): void
		{
		if ($data === false)
			{
			throw new \RuntimeException('zlib could not deflate "' . $this->open['name'] . '".');
			}

		if ($data === '')
			{
			return;
			}

		if ($this->open['packed'] + strlen($data) > self::MAX_BYTES)
			{
			throw new ZipTooLarge('"' . $this->open['name'] . '" packs to more than a zip without Zip64 can hold (4 GB).');
			}

		$this->room(strlen($data));
		$this->open['packed'] += strlen($data);
		$this->emit($data);
		}

	/** Refuses when $bytes more would pass what an offset can say. */
	private function room(int $bytes): void
		{
		if ($this->offset + $bytes > self::MAX_BYTES)
			{
			throw new ZipTooLarge('The zip would pass 4 GB, more than a zip without Zip64 can hold.');
			}
		}

	private function emit(string $bytes): void
		{
		$left = $bytes;

		while ($left !== '')
			{
			$n = @fwrite($this->out, $left);

			if ($n === false || $n === 0)
				{
				throw new \RuntimeException('The zip could not be written (the stream refused it).');
				}

			$left = (string) substr($left, $n);
			}

		$this->offset += strlen($bytes);
		}

	/** @param array{name:string,method:int,flags:int,time:int,date:int,crc:int,packed:int,size:int} $e */
	private function localHeader(array $e): string
		{
		return pack('VvvvvvVVVvv', 0x04034b50, 20, $e['flags'], $e['method'], $e['time'], $e['date'], $e['crc'], $e['packed'],
			$e['size'], strlen($e['name']), 0) . $e['name'];
		}

	/**
	 * A Unix time as a zip's MS-DOS time and date, in UTC, to two seconds;
	 * before 1980 (the earliest a zip can say) reads as 1980-01-01.
	 *
	 * @return array{0:int,1:int}
	 */
	private static function dos(int $time): array
		{
		$t = max($time, 315532800);

		[$y, $mo, $d, $h, $mi, $s] = array_map('intval', explode(' ', gmdate('Y n j G i s', $t)));

		if ($y > 2107)
			{
			[$y, $mo, $d, $h, $mi, $s] = [2107, 12, 31, 23, 59, 58];
			}

		return [($h << 11) | ($mi << 5) | intdiv($s, 2), (($y - 1980) << 9) | ($mo << 5) | $d];
		}
	}
