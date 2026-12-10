<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

/**
 * The sizes this server can take (C4 Q10, Q11 A, Q8): PHP's own upload
 * limits, which no setting can raise, and the largest picture that can be
 * redrawn in the memory PHP allows. Read from php.ini each time; cheap.
 */
final class FileLimits
	{
	/** Bytes a redraw needs per pixel: the picture, and a turned copy of it. */
	public const BYTES_PER_PIXEL = 9;

	/** Kept free for everything else the request holds. */
	public const MEMORY_MARGIN = 16777216;   // 16 MB

	/** Largest picture redrawn when memory is unlimited. */
	public const PIXELS_CAP = 100000000;     // 100 megapixels

	/** A php.ini size ("8M", "2G", "512K", "0", "-1") in bytes; -1 for none. */
	public static function iniBytes(string $value): int
		{
		$value = trim($value);

		if ($value === '' || $value === '-1')
			{
			return -1;
			}

		if (preg_match('/\A(\d+)\s*([kmg]?)\z/i', $value, $m) !== 1)
			{
			return -1;
			}

		$n = (int) $m[1];

		return match (strtolower($m[2]))
			{
			'k'     => $n * 1024,
			'm'     => $n * 1048576,
			'g'     => $n * 1073741824,
			default => $n,
			};
		}

	/**
	 * The most PHP accepts in one upload: the lower of upload_max_filesize
	 * and post_max_size (a form carries more than the file, but not much).
	 * 0 when uploads are switched off. PHP_INT_MAX when neither is set.
	 */
	public static function phpMaxBytes(): int
		{
		if (!filter_var(ini_get('file_uploads'), FILTER_VALIDATE_BOOL))
			{
			return 0;
			}

		$limits = array_filter(
			[self::iniBytes((string) ini_get('upload_max_filesize')), self::postMaxBytes()],
			static fn (int $n): bool => $n > 0,
			);

		return $limits === [] ? PHP_INT_MAX : min($limits);
		}

	/** post_max_size in bytes; -1 when none. */
	public static function postMaxBytes(): int
		{
		$n = self::iniBytes((string) ini_get('post_max_size'));

		return $n === 0 ? -1 : $n;
		}

	/** The largest file accepted: the setting (MB), capped by PHP. */
	public static function maxBytes(int $settingMb): int
		{
		return min($settingMb * 1048576, self::phpMaxBytes());
		}

	/**
	 * The most pixels a picture can have and still be redrawn here, from
	 * memory_limit. A 12-megapixel phone photo needs about 108 MB.
	 */
	public static function maxPixels(): int
		{
		$limit = self::iniBytes((string) ini_get('memory_limit'));

		if ($limit <= 0)
			{
			return self::PIXELS_CAP;
			}

		$free = $limit - memory_get_usage(true) - self::MEMORY_MARGIN;

		return max(0, min(self::PIXELS_CAP, intdiv($free, self::BYTES_PER_PIXEL)));
		}

	/** "8 MB", "512 KB", "1.5 GB": for messages. */
	public static function words(int $bytes): string
		{
		if ($bytes >= 1073741824)
			{
			return self::trim($bytes / 1073741824) . ' GB';
			}

		if ($bytes >= 1048576)
			{
			return self::trim($bytes / 1048576) . ' MB';
			}

		return max(1, (int) ceil($bytes / 1024)) . ' KB';
		}

	private static function trim(float $n): string
		{
		return rtrim(rtrim(number_format($n, 1, '.', ''), '0'), '.');
		}
	}
