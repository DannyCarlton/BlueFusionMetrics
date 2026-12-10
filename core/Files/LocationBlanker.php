<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Files\Read\BoxReader;
use Bfm\Core\Files\Read\ByteSource;
use Bfm\Core\Files\Read\ReadError;

/**
 * Removes the place a phone video was recorded from an MP4, M4V, MOV or
 * M4A file, in place, without changing its size or touching picture or
 * sound (C4 F7 B, §4 step 8). BoxReader finds where; this writes.
 *
 * Runs on the upload's temporary file, before it is stored. Afterwards the
 * file is read again; if any location is still found, the result says so.
 */
final class LocationBlanker
	{
	/**
	 * @return array{blanked:int, remaining:int, tracks:list<string>}
	 *   blanked    spans blanked
	 *   remaining  spans still found after blanking (0 unless something failed)
	 *   tracks     GPS data tracks, which cannot be blanked here
	 */
	public static function blank(string $path): array
		{
		$src    = ByteSource::file($path);
		$reader = BoxReader::open($src);
		$spans  = $reader->locationSpans();
		$tracks = $reader->locationTracks();
		$size   = $src->size();
		$src->close();

		if ($spans !== [])
			{
			$h = @fopen($path, 'r+b');

			if ($h === false)
				{
				throw new \RuntimeException('Cannot open ' . $path . ' to blank its location.');
				}

			try
				{
				foreach ($spans as $s)
					{
					if ($s['mode'] === 'free')
						{
						// keep the size field (and a large size), relabel, zero the rest
						$head = self::readAt($h, $s['offset'], 8);
						$hdr  = unpack('N', $head, 0)[1] === 1 ? 16 : 8;
						self::writeAt($h, $s['offset'] + 4, 'free');
						self::zero($h, $s['offset'] + $hdr, $s['length'] - $hdr);
						}
					else
						{
						self::zero($h, $s['offset'], $s['length']);
						}
					}

				fflush($h);
				}
			finally
				{
				fclose($h);
				}

			clearstatcache(true, $path);

			if (filesize($path) !== $size)
				{
				throw new \RuntimeException('Blanking changed the file\'s size.');
				}
			}

		$after = BoxReader::open(ByteSource::file($path));

		return ['blanked' => count($spans), 'remaining' => count($after->locationSpans()), 'tracks' => $tracks];
		}

	/** @param resource $h */
	private static function readAt($h, int $at, int $n): string
		{
		if (fseek($h, $at) !== 0)
			{
			throw new ReadError('truncated', "Cannot seek to {$at}.");
			}

		$s = (string) fread($h, $n);

		if (strlen($s) !== $n)
			{
			throw new ReadError('truncated', "Short read at {$at}.");
			}

		return $s;
		}

	/** @param resource $h */
	private static function writeAt($h, int $at, string $bytes): void
		{
		if (fseek($h, $at) !== 0 || fwrite($h, $bytes) !== strlen($bytes))
			{
			throw new \RuntimeException("Cannot write at {$at}.");
			}
		}

	/** @param resource $h */
	private static function zero($h, int $at, int $n): void
		{
		$block = str_repeat("\0", 65536);

		while ($n > 0)
			{
			$k = min($n, 65536);
			self::writeAt($h, $at, $k === 65536 ? $block : substr($block, 0, $k));
			$at += $k;
			$n  -= $k;
			}
		}
	}
