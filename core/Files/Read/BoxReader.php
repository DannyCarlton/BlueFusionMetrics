<?php
declare(strict_types=1);

namespace Bfm\Core\Files\Read;

/**
 * Reads the box structure of MP4, M4V, M4A, MOV and HEIC files (ISO base
 * media format and QuickTime): a chain of labelled blocks ("boxes"), some
 * holding more boxes. Used for the content check (§4 step 6), and to find
 * where the place a video was recorded is written (F7 B), which
 * LocationBlanker then blanks.
 *
 * open() refuses, rather than guessing, when:
 *   - the top-level boxes do not cover the file exactly (data added before,
 *     between or after them: how a file is made to be two kinds at once);
 *   - the first box is not one a movie or picture file starts with;
 *   - a box's size is smaller than its header or reaches past its parent;
 *   - more than MAX_BOXES boxes, or nesting deeper than MAX_DEPTH.
 * Only the boxes that hold other boxes or metadata are read; the picture
 * and sound data (mdat) is never read.
 *
 * Where a location is written:
 *   udta/©xyz, udta/loci    a whole box: relabelled 'free' and zeroed
 *   meta/keys + meta/ilst   Apple's com.apple.quicktime.location.* keys:
 *                           the value bytes of each matching ilst item are
 *                           zeroed (the item stays, empty)
 *   ilst/©xyz               iTunes-style: its value bytes zeroed
 *   uuid (XMP)              Adobe's XMP block, when it holds GPS fields:
 *                           relabelled 'free' and zeroed
 * Not blankable here: GPS kept as a data track (GoPro 'gpmd', Google
 * 'camm'); those are listed by locationTracks().
 */
final class BoxReader
	{
	public const MAX_BOXES = 100000;
	public const MAX_DEPTH = 16;
	public const MAX_META  = 4194304;    // largest metadata box read whole

	private const XMP_UUID = "\xBE\x7A\xCF\xCB\x97\xA9\x42\xE8\x9C\x71\x99\x94\x91\xE3\xAF\xAC";

	/** First boxes a file of these kinds starts with (old QuickTime has no ftyp). */
	private const FIRST = ['ftyp', 'moov', 'mdat', 'wide', 'free', 'skip', 'pnot'];

	/** Boxes whose content is more boxes. */
	private const CONTAINERS = ['moov', 'trak', 'mdia', 'minf', 'stbl', 'udta', 'edts', 'dinf', 'mvex', 'moof', 'traf', 'iprp', 'ipco', 'ilst'];

	private const HEIF_BRANDS = ['heic', 'heix', 'heim', 'heis', 'hevc', 'hevx', 'mif1', 'msf1'];

	/** @var list<array{type:string, path:string, offset:int, size:int, header:int}> */
	private array $boxes = [];

	/** @var list<array{offset:int, length:int, mode:string, what:string}> */
	private array $spans = [];

	/** @var list<string> */
	private array $tracks = [];

	/** @var list<string> */
	private array $brands = [];

	private function __construct(private readonly ByteSource $src)
		{
		}

	public static function open(ByteSource $src): self
		{
		$r = new self($src);
		$r->walk(0, $src->size(), 0, '', true);
		$r->itemLocations();

		if ($r->boxes === [] || !in_array($r->boxes[0]['type'], self::FIRST, true))
			{
			throw new ReadError('malformed', 'Not a movie or HEIC picture (unexpected first box).');
			}

		$ftyp = $r->first('ftyp');

		if ($ftyp !== null)
			{
			if ($ftyp['size'] - $ftyp['header'] < 8 || ($ftyp['size'] - $ftyp['header']) % 4 !== 0 || $ftyp['size'] > 4096)
				{
				throw new ReadError('malformed', 'The file type box is not well formed.');
				}

			$raw = $src->read($ftyp['offset'] + $ftyp['header'], $ftyp['size'] - $ftyp['header']);
			$r->brands[] = substr($raw, 0, 4);

			for ($p = 8; $p + 4 <= strlen($raw); $p += 4)
				{
				$r->brands[] = substr($raw, $p, 4);
				}
			}

		return $r;
		}

	/** @return list<array{type:string, path:string, offset:int, size:int, header:int}> */
	public function boxes(): array
		{
		return $this->boxes;
		}

	/** Major brand first, then compatible brands; [] without ftyp. */
	public function brands(): array
		{
		return $this->brands;
		}

	/** The first box at $path ("moov", "moov/udta"), or null. */
	public function first(string $path): ?array
		{
		foreach ($this->boxes as $b)
			{
			if (($b['path'] === '' ? $b['type'] : $b['path'] . '/' . $b['type']) === $path)
				{
				return $b;
				}
			}

		return null;
		}

	/** A movie: has moov with at least one track. */
	public function isMovie(): bool
		{
		return $this->first('moov') !== null && $this->first('moov/trak') !== null;
		}

	/** A HEIF picture: an ftyp naming a HEIF brand, and a top-level meta box. */
	public function isHeif(): bool
		{
		return array_intersect($this->brands, self::HEIF_BRANDS) !== [] && $this->first('meta') !== null;
		}

	/**
	 * Where a location is written and not yet blanked.
	 *
	 * @return list<array{offset:int, length:int, mode:string, what:string}>
	 *   mode 'free': relabel the box at offset as 'free' and zero its content
	 *   mode 'zero': zero length bytes at offset
	 */
	public function locationSpans(): array
		{
		return $this->spans;
		}

	/** Sample formats of tracks that carry GPS as data ('gpmd', 'camm'). */
	public function locationTracks(): array
		{
		return $this->tracks;
		}

	// ------------------------------------------------------------ walking

	private function walk(int $start, int $end, int $depth, string $path, bool $top = false): void
		{
		if ($depth > self::MAX_DEPTH)
			{
			throw new ReadError('too-large', 'Boxes nested deeper than any real file.');
			}

		$pos = $start;

		while ($pos < $end)
			{
			if ($end - $pos < 8)
				{
				throw new ReadError('malformed', "Stray bytes at {$pos}.");
				}

			$h      = $this->src->read($pos, 8);
			$size   = unpack('N', $h, 0)[1];
			$type   = substr($h, 4, 4);
			$header = 8;

			if ($size === 1)
				{
				if ($end - $pos < 16)
					{
					throw new ReadError('malformed', "A large box header at {$pos} is cut short.");
					}

				$size   = unpack('J', $this->src->read($pos + 8, 8), 0)[1];
				$header = 16;

				if ($size < 0)
					{
					throw new ReadError('too-large', 'A box size beyond what can be stored.');
					}
				}
			elseif ($size === 0)
				{
				if (!$top)
					{
					throw new ReadError('malformed', 'A box "to the end of the file" inside another box.');
					}

				$size = $end - $pos;
				}

			if ($type === 'uuid')
				{
				$header += 16;
				}

			if ($size < $header || $size > $end - $pos)
				{
				throw new ReadError('malformed', 'Box ' . self::show($type) . " at {$pos} has a size that does not fit.");
				}

			if (count($this->boxes) >= self::MAX_BOXES)
				{
				throw new ReadError('too-large', 'More boxes than any real file.');
				}

			$box = ['type' => $type, 'path' => $path, 'offset' => $pos, 'size' => $size, 'header' => $header];
			$this->boxes[] = $box;
			$here = $path === '' ? $type : $path . '/' . $type;
			$body = $pos + $header;
			$stop = $pos + $size;

			if (in_array($type, self::CONTAINERS, true) || $path === 'ilst' || str_ends_with($path, '/ilst'))
				{
				$this->walk($body, $stop, $depth + 1, $here);
				}
			elseif ($type === 'meta')
				{
				// ISO meta has 4 bytes of version and flags before its boxes;
				// QuickTime meta does not and starts with hdlr.
				$peek = $stop - $body >= 8 ? $this->src->read($body, 8) : '';
				$skip = substr($peek, 4, 4) === 'hdlr' ? 0 : 4;

				if ($stop - $body < $skip)
					{
					throw new ReadError('malformed', 'An empty meta box.');
					}

				$this->walk($body + $skip, $stop, $depth + 1, $here);
				}
			elseif ($type === 'stsd')
				{
				$this->sampleFormats($body, $stop);
				}
			elseif (($type === "\xA9xyz" || $type === 'loci') && str_ends_with($path, 'udta'))
				{
				$this->spans[] = ['offset' => $pos, 'length' => $size, 'mode' => 'free', 'what' => self::show($type)];
				}
			elseif ($type === 'uuid' && $this->src->read($pos + $header - 16, 16) === self::XMP_UUID)
				{
				$this->xmp($pos, $size, $header);
				}

			$pos = $stop;
			}
		}

	/**
	 * After the walk: location values inside ilst items. Each item is a box
	 * whose type is a 4-letter tag (iTunes style) or a 1-based index into
	 * the keys box beside the ilst (QuickTime style), holding 'data' boxes:
	 * type(4) locale(4) value. Values already all zeros are skipped, so a
	 * blanked file reports none.
	 *
	 * The box list is in file order, a box's contents straight after it, so
	 * each ilst and item is scanned once from its own place in the list.
	 */
	private function itemLocations(): void
		{
		$keysBox = [];

		foreach ($this->boxes as $b)
			{
			if ($b['type'] === 'keys')
				{
				$keysBox[$b['path']] = $b;
				}
			}

		$n = count($this->boxes);

		for ($i = 0; $i < $n; $i++)
			{
			$ilst = $this->boxes[$i];

			if ($ilst['type'] !== 'ilst')
				{
				continue;
				}

			$ilstPath = $ilst['path'] === '' ? 'ilst' : $ilst['path'] . '/ilst';
			$ilstEnd  = $ilst['offset'] + $ilst['size'];
			$keys     = isset($keysBox[$ilst['path']]) ? $this->keys($keysBox[$ilst['path']]) : [];

			for ($j = $i + 1; $j < $n && $this->boxes[$j]['offset'] < $ilstEnd; $j++)
				{
				$item = $this->boxes[$j];

				if ($item['path'] !== $ilstPath)
					{
					continue;
					}

				$name = $keys[unpack('N', $item['type'], 0)[1]] ?? '';

				if ($item['type'] !== "\xA9xyz" && !str_starts_with($name, 'com.apple.quicktime.location'))
					{
					continue;
					}

				$itemEnd = $item['offset'] + $item['size'];

				for ($k = $j + 1; $k < $n && $this->boxes[$k]['offset'] < $itemEnd; $k++)
					{
					$data = $this->boxes[$k];

					if ($data['type'] !== 'data')
						{
						continue;
						}

					$at  = $data['offset'] + $data['header'] + 8;
					$len = $data['offset'] + $data['size'] - $at;

					if ($len > 0 && ($len > self::MAX_META || trim($this->src->read($at, $len), "\0") !== ''))
						{
						$this->spans[] = ['offset' => $at, 'length' => $len, 'mode' => 'zero', 'what' => $name !== '' ? $name : self::show($item['type'])];
						}
					}
				}
			}
		}

	/**
	 * @param array{type:string, path:string, offset:int, size:int, header:int} $keys
	 * @return array<int,string> 1-based key index => key name
	 */
	private function keys(array $keys): array
		{
		$len = $keys['size'] - $keys['header'];

		if ($len < 8 || $len > self::MAX_META)
			{
			throw new ReadError('malformed', 'The metadata keys box is not well formed.');
			}

		$raw   = $this->src->read($keys['offset'] + $keys['header'], $len);
		$count = unpack('N', $raw, 4)[1];
		$out   = [];
		$p     = 8;

		for ($i = 1; $i <= $count; $i++)
			{
			if ($p + 8 > $len)
				{
				throw new ReadError('malformed', 'The metadata keys box is cut short.');
				}

			$n = unpack('N', $raw, $p)[1];

			if ($n < 8 || $p + $n > $len)
				{
				throw new ReadError('malformed', 'A metadata key does not fit its box.');
				}

			$out[$i] = substr($raw, $p + 8, $n - 8);
			$p      += $n;
			}

		return $out;
		}

	private function sampleFormats(int $start, int $end): void
		{
		if ($end - $start < 8)
			{
			throw new ReadError('malformed', 'A sample description box is cut short.');
			}

		$count = unpack('N', $this->src->read($start + 4, 4), 0)[1];
		$pos   = $start + 8;

		for ($i = 0; $i < $count; $i++)
			{
			if ($end - $pos < 8)
				{
				throw new ReadError('malformed', 'A sample description is cut short.');
				}

			$h    = $this->src->read($pos, 8);
			$size = unpack('N', $h, 0)[1];
			$fmt  = substr($h, 4, 4);

			if ($size < 8 || $size > $end - $pos)
				{
				throw new ReadError('malformed', 'A sample description does not fit.');
				}

			if (in_array($fmt, ['gpmd', 'camm'], true) && !in_array($fmt, $this->tracks, true))
				{
				$this->tracks[] = $fmt;
				}

			$pos += $size;
			}
		}

	private function xmp(int $pos, int $size, int $header): void
		{
		$len = $size - $header;

		if ($len > self::MAX_META)
			{
			// Too large to read whole; blank it rather than miss a location.
			$this->spans[] = ['offset' => $pos, 'length' => $size, 'mode' => 'free', 'what' => 'XMP'];
			return;
			}

		$xml = $this->src->read($pos + $header, $len);

		if (preg_match('/GPS(Latitude|Longitude|Altitude|Position)|exif:GPS|Iptc4xmpExt:LocationCreated/i', $xml) === 1)
			{
			$this->spans[] = ['offset' => $pos, 'length' => $size, 'mode' => 'free', 'what' => 'XMP'];
			}
		}

	private static function show(string $type): string
		{
		return preg_replace_callback('/[^\x20-\x7E]/', static fn (array $m): string => $m[0] === "\xA9" ? '©' : '?', $type);
		}
	}
