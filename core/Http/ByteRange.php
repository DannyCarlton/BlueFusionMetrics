<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

/**
 * Reads a Range header (C4 §7, Q13 B): one byte range per request, so
 * audio and video players can jump ahead.
 *
 *   bytes=0-499     the first 500 bytes
 *   bytes=500-      from byte 500 to the end
 *   bytes=-500      the last 500 bytes
 *
 * Several ranges in one header ("bytes=0-1,5-9") get the whole file (200):
 * every player accepts that, and it spares a multipart answer. Anything not
 * understood is ignored the same way, as the standard says to.
 *
 * Pure: no request, no file. Tested in bin/c4-selftest.php (section Y).
 */
final class ByteRange
	{
	/**
	 * @return array{0:int, 1:int}|null|false
	 *   [first, last] (inclusive) to send that part (206);
	 *   null to send the whole file (200);
	 *   false when the range starts past the end (416)
	 */
	public static function parse(?string $header, int $size): array|null|false
		{
		if ($header === null)
			{
			return null;
			}

		$header = trim($header);

		if (preg_match('/\Abytes\s*=\s*(\d{0,18})\s*-\s*(\d{0,18})\z/i', $header, $m) !== 1)
			{
			return null;
			}

		[, $a, $b] = $m;

		if ($a === '' && $b === '')
			{
			return null;
			}

		if ($a === '')
			{
			// The last $b bytes.
			$n = (int) $b;

			if ($n === 0 || $size === 0)
				{
				return false;
				}

			return [max(0, $size - $n), $size - 1];
			}

		$first = (int) $a;
		$last  = $b === '' ? $size - 1 : (int) $b;

		if ($b !== '' && $last < $first)
			{
			return null;
			}

		if ($first >= $size)
			{
			return false;
			}

		return [$first, min($last, $size - 1)];
		}
	}
