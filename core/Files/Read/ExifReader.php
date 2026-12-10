<?php
declare(strict_types=1);

namespace Bfm\Core\Files\Read;

/**
 * Reads the two things C4 needs from a picture's EXIF and XMP data (§4
 * step 7): which way up the camera held it (redrawing drops EXIF, so the
 * turn must be applied to the pixels), and whether a location is written
 * in it (the version's location_found). JPEG, PNG and WebP; and, for the
 * location only, TIFF and Photoshop (PSD) files (E2 6d, finding 25: such
 * a file is never redrawn, so one carrying a location follows the
 * originals rule, as HEIC does). No exif extension needed.
 *
 * Best effort: anything it cannot read counts as "upright, no location".
 * Redrawing removes all of this data whatever this finds.
 */
final class ExifReader
	{
	private const MAX_SEGMENTS = 2000;
	private const MAX_DATA     = 4194304;    // largest EXIF or XMP block read
	private const XMP_JPEG     = "http://ns.adobe.com/xap/1.0/\0";

	/** @return array{orientation:int, gps:bool} orientation 1-8 (1 = upright) */
	public static function read(ByteSource $src): array
		{
		$out = ['orientation' => 1, 'gps' => false];

		try
			{
			$sig = $src->size() >= 12 ? $src->read(0, 12) : '';

			if (str_starts_with($sig, "\xFF\xD8"))
				{
				self::jpeg($src, $out);
				}
			elseif (str_starts_with($sig, "\x89PNG\r\n\x1A\n"))
				{
				self::png($src, $out);
				}
			elseif (substr($sig, 0, 4) === 'RIFF' && substr($sig, 8, 4) === 'WEBP')
				{
				self::webp($src, $out);
				}
			elseif (substr($sig, 0, 4) === "II*\0" || substr($sig, 0, 4) === "MM\0*")
				{
				self::tiffFile($src, $out);
				}
			elseif (substr($sig, 0, 4) === '8BPS')
				{
				self::psd($src, $out);
				}
			}
		catch (ReadError)
			{
			// what was found before the damage stands
			}

		return $out;
		}

	/** @param array{orientation:int, gps:bool} $out */
	private static function jpeg(ByteSource $src, array &$out): void
		{
		$pos  = 2;
		$size = $src->size();

		for ($k = 0; $k < self::MAX_SEGMENTS && $pos + 4 <= $size; $k++)
			{
			$h = $src->read($pos, 4);

			if ($h[0] !== "\xFF")
				{
				return;
				}

			$marker = ord($h[1]);

			if ($marker === 0xFF)
				{
				$pos++;
				continue;
				}

			if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7))
				{
				$pos += 2;
				continue;
				}

			if ($marker === 0xDA || $marker === 0xD9)
				{
				return;
				}

			$len = unpack('n', $h, 2)[1];

			if ($len < 2 || $pos + 2 + $len > $size)
				{
				return;
				}

			if ($marker === 0xE1 && $len - 2 <= self::MAX_DATA)
				{
				$data = $src->read($pos + 4, $len - 2);

				if (str_starts_with($data, "Exif\0\0"))
					{
					self::tiff(substr($data, 6), $out);
					}
				elseif (str_starts_with($data, self::XMP_JPEG))
					{
					$out['gps'] = $out['gps'] || self::xmpGps($data);
					}
				}

			$pos += 2 + $len;
			}
		}

	/** @param array{orientation:int, gps:bool} $out */
	private static function png(ByteSource $src, array &$out): void
		{
		$pos  = 8;
		$size = $src->size();

		for ($k = 0; $k < self::MAX_SEGMENTS && $pos + 8 <= $size; $k++)
			{
			$h    = $src->read($pos, 8);
			$len  = unpack('N', $h, 0)[1];
			$type = substr($h, 4, 4);

			if ($type === 'IEND' || $pos + 12 + $len > $size)
				{
				return;
				}

			if (in_array($type, ['eXIf', 'iTXt', 'tEXt'], true) && $len <= self::MAX_DATA)
				{
				$data = $src->read($pos + 8, $len);

				if ($type === 'eXIf')
					{
					self::tiff($data, $out);
					}
				elseif (str_starts_with($data, "XML:com.adobe.xmp\0"))
					{
					$out['gps'] = $out['gps'] || self::xmpGps($data);
					}
				}

			$pos += 12 + $len;
			}
		}

	/** @param array{orientation:int, gps:bool} $out */
	private static function webp(ByteSource $src, array &$out): void
		{
		$pos  = 12;
		$size = $src->size();

		for ($k = 0; $k < self::MAX_SEGMENTS && $pos + 8 <= $size; $k++)
			{
			$h    = $src->read($pos, 8);
			$type = substr($h, 0, 4);
			$len  = unpack('V', $h, 4)[1];

			if ($pos + 8 + $len > $size)
				{
				return;
				}

			if (($type === 'EXIF' || $type === 'XMP ') && $len <= self::MAX_DATA)
				{
				$data = $src->read($pos + 8, $len);

				if ($type === 'EXIF')
					{
					self::tiff(str_starts_with($data, "Exif\0\0") ? substr($data, 6) : $data, $out);
					}
				else
					{
					$out['gps'] = $out['gps'] || self::xmpGps($data);
					}
				}

			$pos += 8 + $len + ($len % 2);
			}
		}

	/**
	 * EXIF is a small TIFF file: a byte order, then lists ("IFDs") of
	 * 12-byte entries. Orientation is tag 0x0112 in the first list; tag
	 * 0x8825 points at the GPS list, which holds a location when it has a
	 * latitude (2) or longitude (4).
	 *
	 * @param array{orientation:int, gps:bool} $out
	 */
	private static function tiff(string $t, array &$out): void
		{
		$len = strlen($t);

		if ($len < 8)
			{
			return;
			}

		$le = substr($t, 0, 2) === 'II';

		if (!$le && substr($t, 0, 2) !== 'MM')
			{
			return;
			}

		$u16 = static fn (int $at): int => unpack($le ? 'v' : 'n', $t, $at)[1];
		$u32 = static fn (int $at): int => unpack($le ? 'V' : 'N', $t, $at)[1];

		if ($u16(2) !== 42)
			{
			return;
			}

		$entries = static function (int $at) use ($len, $u16): array
			{
			if ($at < 8 || $at + 2 > $len)
				{
				return [];
				}

			$n   = min($u16($at), 1000);
			$out = [];

			for ($i = 0; $i < $n && $at + 2 + 12 * ($i + 1) <= $len; $i++)
				{
				$out[] = $at + 2 + 12 * $i;
				}

			return $out;
			};

		foreach ($entries($u32(4)) as $e)
			{
			$tag = $u16($e);

			if ($tag === 0x0112 && $u16($e + 2) === 3)
				{
				$o = $u16($e + 8);
				$out['orientation'] = $o >= 1 && $o <= 8 ? $o : 1;
				}
			elseif ($tag === 0x8825)
				{
				foreach ($entries($u32($e + 8)) as $g)
					{
					if (in_array($u16($g), [2, 4], true))
						{
						$out['gps'] = true;
						}
					}
				}
			}
		}

	/**
	 * A TIFF file (finding 25): its first list's GPS pointer (0x8825), read
	 * where it lies in the file, and its XMP (tag 700). Only the location is
	 * looked for; the orientation of a picture never redrawn is not needed.
	 *
	 * @param array{orientation:int, gps:bool} $out
	 */
	private static function tiffFile(ByteSource $src, array &$out): void
		{
		$size = $src->size();
		$head = $src->read(0, 8);
		$le   = substr($head, 0, 2) === 'II';
		$u16  = static fn (string $b, int $at): int => unpack($le ? 'v' : 'n', $b, $at)[1];
		$u32  = static fn (string $b, int $at): int => unpack($le ? 'V' : 'N', $b, $at)[1];

		/** @return list<string> the 12-byte entries of the list at $at */
		$entries = static function (int $at) use ($src, $size, $u16): array
			{
			if ($at < 8 || $at + 2 > $size)
				{
				return [];
				}

			$n    = min($u16($src->read($at, 2), 0), 1000);
			$n    = (int) min($n, intdiv($size - $at - 2, 12));
			$list = $n > 0 ? $src->read($at + 2, 12 * $n) : '';

			return $list === '' ? [] : str_split($list, 12);
			};

		foreach ($entries($u32($head, 4)) as $e)
			{
			$tag = $u16($e, 0);

			if ($tag === 0x8825)
				{
				foreach ($entries($u32($e, 8)) as $g)
					{
					if (in_array($u16($g, 0), [2, 4], true))
						{
						$out['gps'] = true;
						}
					}
				}
			elseif ($tag === 0x02BC)
				{
				// XMP: bytes (type 1 or 7), count, then where they lie (or in place, up to 4).
				$count = $u32($e, 4);

				if ($count > 4 && $count <= self::MAX_DATA)
					{
					$at = $u32($e, 8);

					if ($at + $count <= $size)
						{
						$out['gps'] = $out['gps'] || self::xmpGps($src->read($at, $count));
						}
					}
				}
			}
		}

	/**
	 * A Photoshop file (finding 25): its image resources, where block 1058
	 * holds EXIF (a small TIFF) and block 1060 XMP.
	 *
	 * @param array{orientation:int, gps:bool} $out
	 */
	private static function psd(ByteSource $src, array &$out): void
		{
		$size = $src->size();

		if ($size < 34)
			{
			return;
			}

		$colorLen = unpack('N', $src->read(26, 4))[1];
		$resAt    = 30 + $colorLen;

		if ($resAt + 4 > $size)
			{
			return;
			}

		$resLen = unpack('N', $src->read($resAt, 4))[1];
		$pos    = $resAt + 4;
		$end    = min($size, $pos + $resLen);

		for ($k = 0; $k < self::MAX_SEGMENTS && $pos + 12 <= $end; $k++)
			{
			$h = $src->read($pos, 7);

			if (substr($h, 0, 4) !== '8BIM')
				{
				return;
				}

			$id      = unpack('n', $h, 4)[1];
			$nameLen = ord($h[6]);
			$nameAll = 1 + $nameLen + ((1 + $nameLen) % 2);
			$lenAt   = $pos + 6 + $nameAll;

			if ($lenAt + 4 > $end)
				{
				return;
				}

			$len    = unpack('N', $src->read($lenAt, 4))[1];
			$dataAt = $lenAt + 4;

			if ($dataAt + $len > $end)
				{
				return;
				}

			if (($id === 1058 || $id === 1060) && $len > 0 && $len <= self::MAX_DATA)
				{
				$data = $src->read($dataAt, $len);

				if ($id === 1058)
					{
					self::tiff(str_starts_with($data, "Exif\0\0") ? substr($data, 6) : $data, $out);
					}
				else
					{
					$out['gps'] = $out['gps'] || self::xmpGps($data);
					}
				}

			$pos = $dataAt + $len + ($len % 2);
			}
		}

	private static function xmpGps(string $xml): bool
		{
		return preg_match('/GPS(Latitude|Longitude)|Iptc4xmpExt:LocationCreated/i', $xml) === 1;
		}
	}
