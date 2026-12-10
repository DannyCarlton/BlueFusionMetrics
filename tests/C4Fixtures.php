<?php
declare(strict_types=1);

/**
 * Builds small ZIP, old Office (compound file) and MP4 files in memory for
 * bin/c4-selftest.php, well formed or deliberately broken. Tests only.
 *
 * Real files (LibreOffice docx/xlsx/odt/doc/xls; ffmpeg mov/mp4/m4a with
 * locations) were checked against the readers when they were written
 * (build log 2026-10-08); these builders let the hostile cases be made
 * without any outside program.
 */
final class C4Fixtures
	{
	// --------------------------------------------------------------- ZIP

	/**
	 * $entries: list of [
	 *   'name' => string, 'data' => string, 'method' => 0|8 (default 8),
	 *   'localName' => string (default name), 'flags' => int,
	 *   'cdExtra' => string, 'localExtra' => string,
	 *   'size' => int (stated unpacked size), 'crc' => int, 'methodId' => int (stated method)
	 *   'rawData' => string (packed bytes as given),
	 *   'madeBy' => int (version made by; 0x0314 = Unix), 'attrs' => int (external attributes)
	 * ]
	 * $o: 'prefix' (bytes before), 'suffix' (bytes after), 'comment',
	 *     'count' (stated entries), 'cdSize' (stated), 'cdOffset' (stated),
	 *     'zip64' => true (ZIP64 end record and locator), 'offsets' => [i => stated header offset]
	 */
	public static function zip(array $entries, array $o = []): string
		{
		$body = $o['prefix'] ?? '';
		$cd   = '';
		$base = strlen($body);

		foreach ($entries as $i => $e)
			{
			$method = $e['method'] ?? 8;
			$data   = $e['data'] ?? '';
			$packed = $e['rawData'] ?? ($method === 8 ? gzdeflate($data) : $data);
			$crc    = $e['crc'] ?? (int) hexdec(hash('crc32b', $data));
			$size   = $e['size'] ?? strlen($data);
			$flags  = $e['flags'] ?? 0;
			$name   = $e['name'];
			$local  = $e['localName'] ?? $name;
			$lx     = $e['localExtra'] ?? '';
			$cx     = $e['cdExtra'] ?? '';
			$stated = $e['methodId'] ?? $method;
			$offset = strlen($body) - $base;

			$body .= pack('VvvvvvVVVvv', 0x04034b50, 20, $flags, $stated, 0, 0, $crc, strlen($packed), $size, strlen($local), strlen($lx)) . $local . $lx . $packed;
			$cd   .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, $e['madeBy'] ?? 20, 20, $flags, $stated, 0, 0, $crc, strlen($packed), $size, strlen($name), strlen($cx), 0, 0, 0, $e['attrs'] ?? 0, $o['offsets'][$i] ?? $offset) . $name . $cx;
			}

		$cdOffset = strlen($body) - $base;
		$body    .= $cd;
		$n        = $o['count'] ?? count($entries);
		$comment  = $o['comment'] ?? '';

		if ($o['zip64'] ?? false)
			{
			$z64At = strlen($body) - $base;
			$body .= pack('VPvvVVPPPP', 0x06064b50, 44, 45, 45, 0, 0, $n, $n, $o['cdSize'] ?? strlen($cd), $o['cdOffset'] ?? $cdOffset);
			$body .= pack('VVPV', 0x07064b50, 0, $z64At, 1);
			$body .= pack('VvvvvVVv', 0x06054b50, 0, 0, 0xFFFF, 0xFFFF, 0xFFFFFFFF, 0xFFFFFFFF, strlen($comment)) . $comment;
			}
		else
			{
			$body .= pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, $o['cdSize'] ?? strlen($cd), $o['cdOffset'] ?? $cdOffset, strlen($comment)) . $comment;
			}

		return $body . ($o['suffix'] ?? '');
		}

	/** A local header plus stored data, as found at the front of a ZIP entry. */
	public static function zipLocal(string $name, string $data): string
		{
		return pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, (int) hexdec(hash('crc32b', $data)), strlen($data), strlen($data), strlen($name), 0) . $name . $data;
		}

	/** Info-ZIP Unicode path extra field (0x7075). */
	public static function unicodePath(string $headerName, string $utf8): string
		{
		$d = "\x01" . pack('V', (int) hexdec(hash('crc32b', $headerName))) . $utf8;

		return pack('vv', 0x7075, strlen($d)) . $d;
		}

	// ----------------------------------------------------- compound file

	/**
	 * A version 3 compound file. $streams: path => content ("Macros/VBA/dir").
	 * Storages are made for every folder in a path, plus $storages.
	 * Streams under 4096 bytes go in the small-stream area, as Office does.
	 * $clsids: path ('' for the root) => class id as text
	 * ("0002CE02-0000-0000-C000-000000000046").
	 *
	 * @return array{bytes:string, ids:array<string,int>, first:array<string,int>, dirSector:int, fatSectors:int}
	 *   ids: path => directory entry number; first: stream path => first sector
	 *   (small sectors for small streams). The allocation table is sectors
	 *   0..fatSectors-1; the folder list starts at dirSector, contiguous.
	 */
	public static function cfb(array $streams, array $storages = [], array $clsids = []): array
		{
		$END = 0xFFFFFFFE;
		$NONE = 0xFFFFFFFF;

		// ---- the tree
		$nodes = ['' => ['type' => 5, 'children' => [], 'data' => '']];

		foreach (array_merge(array_keys($streams), $storages) as $path)
			{
			$parts = explode('/', $path);
			$isStream = array_key_exists($path, $streams);

			for ($k = 1; $k <= count($parts); $k++)
				{
				$p = implode('/', array_slice($parts, 0, $k));

				if (!isset($nodes[$p]))
					{
					$last = $k === count($parts) && $isStream;
					$nodes[$p] = ['type' => $last ? 2 : 1, 'children' => [], 'data' => $last ? $streams[$path] : ''];
					$parent = implode('/', array_slice($parts, 0, $k - 1));
					$nodes[$parent]['children'][] = $p;
					}
				}
			}

		$ids = [];

		foreach (array_keys($nodes) as $i => $p)
			{
			$ids[$p] = $i;
			}

		// ---- small and large streams
		$mini = '';
		$miniFat = [];
		$first = [];
		$big = [];

		foreach ($nodes as $p => $n)
			{
			if ($n['type'] !== 2)
				{
				continue;
				}

			$len = strlen($n['data']);

			if ($len === 0)
				{
				$first[$p] = $END;
				}
			elseif ($len < 4096)
				{
				$start = intdiv(strlen($mini), 64);
				$count = intdiv($len + 63, 64);
				$first[$p] = $start;

				for ($k = 0; $k < $count; $k++)
					{
					$miniFat[] = $k === $count - 1 ? $END : $start + $k + 1;
					}

				$mini .= str_pad($n['data'], $count * 64, "\0");
				}
			else
				{
				$big[$p] = $n['data'];
				}
			}

		$dirCount = count($nodes);
		$dirSectors = intdiv($dirCount * 128 + 511, 512);
		$miniFatSectors = intdiv(count($miniFat) * 4 + 511, 512);
		$miniSectors = intdiv(strlen($mini) + 511, 512);
		$bigSectors = 0;

		foreach ($big as $d)
			{
			$bigSectors += intdiv(strlen($d) + 511, 512);
			}

		$other = $dirSectors + $miniFatSectors + $miniSectors + $bigSectors;
		$f = 1;

		while ($f * 128 < $other + $f)
			{
			$f++;
			}

		// ---- allocation table
		$fat = array_fill(0, $f * 128, 0xFFFFFFFF);
		$next = 0;

		for ($k = 0; $k < $f; $k++)
			{
			$fat[$next++] = 0xFFFFFFFD;
			}

		$run = static function (int $count) use (&$fat, &$next, $END): int
			{
			if ($count === 0)
				{
				return $END;
				}

			$start = $next;

			for ($k = 0; $k < $count; $k++)
				{
				$fat[$next] = $k === $count - 1 ? $END : $next + 1;
				$next++;
				}

			return $start;
			};

		$dirStart = $run($dirSectors);
		$miniFatStart = $run($miniFatSectors);
		$miniStart = $run($miniSectors);

		foreach ($big as $p => $d)
			{
			$first[$p] = $run(intdiv(strlen($d) + 511, 512));
			}

		// ---- folder list
		$dir = '';

		foreach ($nodes as $p => $n)
			{
			$name = $p === '' ? 'Root Entry' : basename($p);
			$u16 = mb_convert_encoding($name, 'UTF-16LE', 'UTF-8');
			$right = $NONE;

			if ($p !== '')
				{
				$parent = $nodes[dirname($p) === '.' ? '' : dirname($p)];
				$sib = array_search($p, $parent['children'], true);
				$right = isset($parent['children'][$sib + 1]) ? $ids[$parent['children'][$sib + 1]] : $NONE;
				}

			$child = $n['children'] === [] ? $NONE : $ids[$n['children'][0]];
			$start = $p === '' ? ($mini === '' ? $END : $miniStart) : ($n['type'] === 2 ? $first[$p] : 0);
			$size = $p === '' ? strlen($mini) : strlen($n['data']);

			$dir .= str_pad($u16, 64, "\0") . pack('vCC', strlen($u16) + 2, $n['type'], 1)
				. pack('VVV', $NONE, $right, $child) . self::guidBytes($clsids[$p] ?? '') . str_repeat("\0", 4 + 16)
				. pack('VP', $start, $size);
			}

		while (strlen($dir) % 512 !== 0)
			{
			$dir .= str_repeat("\0", 64) . pack('vCC', 0, 0, 0) . pack('VVV', $NONE, $NONE, $NONE) . str_repeat("\0", 36) . pack('VP', 0, 0);
			}

		// ---- header
		$difat = [];

		for ($k = 0; $k < 109; $k++)
			{
			$difat[] = $k < $f ? $k : 0xFFFFFFFF;
			}

		$h = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 16)
			. pack('vvvvv', 0x3E, 3, 0xFFFE, 9, 6) . str_repeat("\0", 6)
			. pack('VVVVVVVVV', 0, $f, $dirStart, 0, 4096, $miniFat === [] ? $END : $miniFatStart, $miniFatSectors, $END, 0)
			. pack('V*', ...$difat);

		$bytes = $h . pack('V*', ...$fat) . $dir;

		if ($miniFat !== [])
			{
			$bytes .= str_pad(pack('V*', ...$miniFat), $miniFatSectors * 512, "\xFF");
			}

		$bytes .= str_pad($mini, $miniSectors * 512, "\0");

		foreach ($big as $d)
			{
			$bytes .= str_pad($d, intdiv(strlen($d) + 511, 512) * 512, "\0");
			}

		return ['bytes' => $bytes, 'ids' => $ids, 'first' => $first, 'dirSector' => $dirStart, 'fatSectors' => $f];
		}

	/** A class id from text to its 16 stored bytes; '' gives zeros. */
	public static function guidBytes(string $guid): string
		{
		if ($guid === '')
			{
			return str_repeat("\0", 16);
			}

		$h = str_replace('-', '', $guid);

		return pack('Vvv', hexdec(substr($h, 0, 8)), hexdec(substr($h, 8, 4)), hexdec(substr($h, 12, 4))) . hex2bin(substr($h, 16));
		}

	/** Byte offset of allocation table entry $sector in a cfb() file. */
	public static function fatAt(int $sector): int
		{
		return 512 + $sector * 4;
		}

	/** Byte offset of folder entry $id in a cfb() file. */
	public static function dirAt(array $cfb, int $id): int
		{
		return ($cfb['dirSector'] + 1) * 512 + $id * 128;
		}

	/** Start of a Word file's main stream: wIdent, nFib, flags. */
	public static function wordDocument(int $nFib = 0x00C1, bool $encrypted = false): string
		{
		return pack('vvvvvv', 0xA5EC, $nFib, 0, 0, 0, $encrypted ? 0x0100 : 0) . str_repeat("\0", 500);
		}

	/**
	 * An Excel workbook globals part. $sheets: list of sheet kinds (0 sheet,
	 * 1 Excel 4.0 macro sheet, 2 chart). $filler: records before the sheet
	 * list, to make the stream long.
	 */
	public static function workbook(array $sheets, bool $locked = false, int $filler = 0, bool $bof = true): string
		{
		$rec = static fn (int $type, string $data): string => pack('vv', $type, strlen($data)) . $data;
		$out = $bof ? $rec(0x0809, pack('vvvvVV', 0x0600, 0x0005, 0, 0, 0, 0)) : '';

		for ($k = 0; $k < $filler; $k++)
			{
			$out .= $rec(0x00E1, str_repeat('x', 40));
			}

		if ($locked)
			{
			$out .= $rec(0x002F, pack('vvv', 1, 1, 0) . str_repeat("\0", 48));
			}

		foreach ($sheets as $i => $dt)
			{
			$name = 'Sheet' . ($i + 1);
			$out .= $rec(0x0085, pack('VCC', 0, 0, $dt) . pack('CC', strlen($name), 0) . $name);
			}

		return $out . $rec(0x000A, '');
		}

	// --------------------------------------------------------------- MP4

	public static function box(string $type, string $payload): string
		{
		return pack('N', 8 + strlen($payload)) . $type . $payload;
		}

	public static function ftyp(string $major, array $compatible): string
		{
		return self::box('ftyp', $major . pack('N', 0) . implode('', $compatible));
		}

	/**
	 * A small movie: ftyp, moov (mvhd, one trak with $format samples, and
	 * $moovExtra boxes), mdat.
	 */
	public static function movie(string $moovExtra = '', string $format = 'avc1', string $major = 'isom'): string
		{
		$stsd = self::box('stsd', pack('NN', 0, 1) . self::box($format, str_repeat("\0", 70)));
		$trak = self::box('trak', self::box('tkhd', str_repeat("\0", 84)) . self::box('mdia', self::box('mdhd', str_repeat("\0", 24)) . self::box('minf', self::box('stbl', $stsd))));

		return self::ftyp($major, [$major, 'mp41'])
			. self::box('moov', self::box('mvhd', str_repeat("\0", 100)) . $trak . $moovExtra)
			. self::box('mdat', str_repeat("\x55", 256));
		}

	/** QuickTime metadata: meta(hdlr, keys, ilst) with key => value. */
	public static function qtMeta(array $items): string
		{
		$keys = pack('NN', 0, count($items));
		$ilst = '';
		$i = 1;

		foreach ($items as $k => $v)
			{
			$keys .= pack('N', 8 + strlen($k)) . 'mdta' . $k;
			$ilst .= self::box(pack('N', $i), self::box('data', pack('NN', 1, 0) . $v));
			$i++;
			}

		return self::box('meta', self::box('hdlr', pack('NN', 0, 0) . 'mdta' . str_repeat("\0", 13)) . self::box('keys', $keys) . self::box('ilst', $ilst));
		}

	public static function xmp(string $xml): string
		{
		return self::box('uuid', "\xBE\x7A\xCF\xCB\x97\xA9\x42\xE8\x9C\x71\x99\x94\x91\xE3\xAF\xAC" . $xml);
		}

	// ------------------------------------------------- Office documents

	/** Content types of a minimal docx/xlsx/pptx, with $main as the main part's type. */
	public static function contentTypes(string $main, string $extra = ''): string
		{
		return '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
			. '<Default Extension="xml" ContentType="application/xml"/>'
			. '<Override PartName="/main.xml" ContentType="' . $main . '"/>' . $extra . '</Types>';
		}

	/**
	 * A minimal Office Open XML file. $app 'word', 'excel', 'powerpoint';
	 * $macro: main type marked macro-enabled; $parts: more entries.
	 */
	public static function ooxml(string $app, bool $macro = false, array $parts = []): string
		{
		$main = [
			'word'       => $macro ? 'application/vnd.ms-word.document.macroEnabled.main+xml' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml',
			'excel'      => $macro ? 'application/vnd.ms-excel.sheet.macroEnabled.main+xml' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml',
			'powerpoint' => $macro ? 'application/vnd.ms-powerpoint.presentation.macroEnabled.main+xml' : 'application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml',
			][$app];

		$entries = [['name' => '[Content_Types].xml', 'data' => self::contentTypes($main)], ['name' => 'main.xml', 'data' => '<doc/>']];

		foreach ($parts as $name => $data)
			{
			$entries[] = ['name' => $name, 'data' => $data];
			}

		return self::zip($entries);
		}

	/** A minimal OpenDocument file of kind $what ('text', 'spreadsheet', 'presentation'). */
	public static function odf(string $what, array $parts = [], string $mimetype = ''): string
		{
		$entries = [
			['name' => 'mimetype', 'data' => $mimetype !== '' ? $mimetype : 'application/vnd.oasis.opendocument.' . $what, 'method' => 0],
			['name' => 'content.xml', 'data' => '<office:document-content/>'],
			['name' => 'META-INF/manifest.xml', 'data' => '<manifest:manifest/>'],
			];

		foreach ($parts as $name => $data)
			{
			$entries[] = ['name' => $name, 'data' => $data];
			}

		return self::zip($entries);
		}

	/** An embedded object as Office stores it: a compound file with a package in it. */
	public static function packageObject(): string
		{
		return self::cfb(["\x01Ole10Native" => "\x10\0\0\0game.exe\0MZ", "\x01CompObj" => 'Package'])['bytes'];
		}

	/** An embedded old equation object: marked by its class id. */
	public static function equationObject(): string
		{
		return self::cfb(['Equation Native' => str_repeat("\0", 40)], [], ['' => '0002CE02-0000-0000-C000-000000000046'])['bytes'];
		}

	/** An embedded Excel sheet: harmless. */
	public static function sheetObject(): string
		{
		return self::cfb(['Workbook' => self::workbook([0]), "\x01CompObj" => 'Excel.Sheet.8'], [], ['' => '00020820-0000-0000-C000-000000000046'])['bytes'];
		}

	/** RTF with one embedded object of OLE1 class $class (hex data split over lines, as Word writes it). */
	public static function rtfObject(string $class, string $scramble = ''): string
		{
		$ole = pack('VVV', 0x00000501, 2, strlen($class) + 1) . $class . "\0" . str_repeat("\0", 8) . 'object data';
		$hex = chunk_split(bin2hex($ole), 64, "\r\n");

		return "{\\rtf1\\ansi{\\object\\objemb{\\*\\objclass " . $class . "}{\\*\\objdata " . $scramble . $hex . "}}}";
		}

	// ---------------------------------------------------------- pictures

	/** A picture made with GD: $kind 'jpeg', 'png', 'gif', 'webp'. Left half red, right half blue. */
	public static function picture(string $kind, int $w, int $h, bool $alpha = false): string
		{
		$im = imagecreatetruecolor($w, $h);

		if ($alpha)
			{
			imagealphablending($im, false);
			imagesavealpha($im, true);
			imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
			imagefilledrectangle($im, intdiv($w, 4), intdiv($h, 4), intdiv(3 * $w, 4), intdiv(3 * $h, 4), imagecolorallocatealpha($im, 255, 0, 0, 0));
			}
		else
			{
			imagefilledrectangle($im, 0, 0, intdiv($w, 2) - 1, $h - 1, imagecolorallocate($im, 255, 0, 0));
			imagefilledrectangle($im, intdiv($w, 2), 0, $w - 1, $h - 1, imagecolorallocate($im, 0, 0, 255));
			}

		ob_start();

		match ($kind)
			{
			'jpeg' => imagejpeg($im, null, 95),
			'png'  => imagepng($im),
			'gif'  => imagegif($im),
			'webp' => imagewebp($im, null, 95),
			};

		return (string) ob_get_clean();
		}

	/**
	 * EXIF as a JPEG APP1 segment: orientation, and when $gps a GPS list
	 * with a latitude and longitude. Little-endian ("II").
	 */
	public static function exif(int $orientation, bool $gps): string
		{
		// IFD0 at 8: count, entries, next-IFD 0; GPS IFD after it.
		$entries = [pack('vvVvv', 0x0112, 3, 1, $orientation, 0)];
		$gpsAt   = 8 + 2 + 12 * ($gps ? 2 : 1) + 4;

		if ($gps)
			{
			$entries[] = pack('vvVV', 0x8825, 4, 1, $gpsAt);
			}

		$tiff = 'II' . pack('vV', 42, 8) . pack('v', count($entries)) . implode('', $entries) . pack('V', 0);

		if ($gps)
			{
			// GPSLatitudeRef 'N', GPSLatitude (3 rationals stored elsewhere: offset 0 is fine for a test)
			$tiff .= pack('v', 2) . pack('vvVa4', 1, 2, 2, "N\0") . pack('vvVV', 2, 5, 3, 0) . pack('V', 0);
			}

		$app1 = "Exif\0\0" . $tiff;

		return "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1;
		}

	/** $jpeg with an APP1 segment put straight after its start marker. */
	public static function withSegment(string $jpeg, string $segment): string
		{
		return substr($jpeg, 0, 2) . $segment . substr($jpeg, 2);
		}

	/**
	 * A small TIFF file (E2 6d, finding 25): one list with a width and a GPS
	 * pointer; the GPS list holds a latitude (tag 2) when $gps, else only a
	 * version (tag 0). Byte order 'II' or 'MM'.
	 */
	public static function tiff(bool $gps, bool $littleEndian = true): string
		{
		$p16 = static fn (int $v): string => pack($littleEndian ? 'v' : 'n', $v);
		$p32 = static fn (int $v): string => pack($littleEndian ? 'V' : 'N', $v);
		$ifd = $p16(2)
			. $p16(0x0100) . $p16(3) . $p32(1) . $p16(1) . $p16(0)
			. $p16(0x8825) . $p16(4) . $p32(1) . $p32(38)
			. $p32(0);
		$gpsList = $p16(1) . $p16($gps ? 2 : 0) . $p16(5) . $p32(3) . $p32(0) . $p32(0);

		return ($littleEndian ? 'II' : 'MM') . $p16(42) . $p32(8) . $ifd . $gpsList . str_repeat("\0", 64);
		}

	/**
	 * A small Photoshop file (finding 25) whose image resources hold one
	 * block: XMP (1060) naming a latitude when $gps, or (with $exif) EXIF
	 * (1058) holding tiff($gps).
	 */
	public static function psd(bool $gps, bool $exif = false): string
		{
		$data = $exif ? self::tiff($gps) : ($gps ? '<x:xmpmeta><exif:GPSLatitude>40,42N</exif:GPSLatitude></x:xmpmeta>' : '<x:xmpmeta/>');
		$len  = strlen($data);
		$blk  = '8BIM' . pack('n', $exif ? 1058 : 1060) . "\0\0" . pack('N', $len) . $data . ($len % 2 === 1 ? "\0" : '');

		return '8BPS' . pack('n', 1) . str_repeat("\0", 6) . pack('n', 3) . pack('N', 1) . pack('N', 1) . pack('n', 8) . pack('n', 3)
			. pack('N', 0) . pack('N', strlen($blk)) . $blk . pack('N', 0) . pack('n', 0) . str_repeat("\0", 3);
		}
	}
