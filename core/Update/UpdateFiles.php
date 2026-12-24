<?php
declare(strict_types=1);

namespace Bfm\Core\Update;

/**
 * The file work of an update (UPD Part 4): can the site write its own files,
 * putting one file in place of another, and clearing a folder of its own.
 * Uses nothing of core's but UpdateRefused.
 */
final class UpdateFiles
	{
	/** Windows refuses to replace a file while a web server still has it open: tried again for about two seconds. */
	private const TRIES = 20;
	private const PAUSE = 100000;

	/** The ending of a file being written beside its place. */
	public const PART = '.bfm-part';

	/**
	 * The folders of the site it cannot write in, of those that hold the
	 * files given: a small file is really made, renamed and removed in each,
	 * since what a server says about permissions is not always so.
	 *
	 * @param list<string> $files paths from the site's folder
	 * @return list<string>
	 */
	public static function notWritable(string $base, array $files): array
		{
		$folders = ['' => true];

		foreach ($files as $f)
			{
			for ($d = dirname($f); $d !== '.' && !isset($folders[$d]); $d = dirname($d))
				{
				$folders[$d] = true;
				}
			}

		$bad = [];

		foreach (array_keys($folders) as $d)
			{
			$dir = $base . ($d === '' ? '' : '/' . $d);

			if (!is_dir($dir))
				{
				continue;        // made when it is needed, in a folder that is tried
				}

			$try = $dir . '/try-' . bin2hex(random_bytes(6)) . self::PART;
			$ok  = @file_put_contents($try, 'x') === 1 && @rename($try, $try . '2');
			@unlink($try);
			@unlink($try . '2');

			if (!$ok)
				{
				$bad[] = $d === '' ? '.' : (string) $d;
				}
			}

		foreach ($files as $f)
			{
			if (is_file($base . '/' . $f) && !is_writable($base . '/' . $f))
				{
				$bad[] = $f;
				}
			}

		return $bad;
		}

	/** Moves a file onto a place in the site, in one go: whoever opens it sees the old one or the new one. */
	public static function move(string $from, string $to): void
		{
		self::folder(dirname($to));

		if (is_link($from))
			{
			throw new UpdateRefused('A file of the site could not be replaced: ' . basename($to) . '.');
			}

		$mode = is_file($to) && !is_link($to) ? (int) @fileperms($to) & 0777 : 0644;
		@chmod($from, $mode);

		for ($i = 0; $i < self::TRIES; $i++)
			{
			if (@rename($from, $to))
				{
				clearstatcache(true, $to);
				self::forget($to);

				return;
				}

			usleep(self::PAUSE);
			}

		throw new UpdateRefused('A file of the site could not be replaced: ' . basename($to) . '. Something has it open, or it may not be changed.');
		}

	/** Copies a file, proven by its SHA-256, and puts it in place in one go. */
	public static function copy(string $from, string $to, string $sha256): void
		{
		self::folder(dirname($to));
		$part = $to . self::PART;
		self::clearPart($part);

		if (is_link($from) || !@copy($from, $part) || hash_file('sha256', $part) !== $sha256)
			{
			@unlink($part);

			throw new UpdateRefused('A file could not be copied as it is: ' . basename($to) . '. The disk may be full.');
			}

		self::move($part, $to);
		}

	public static function write(string $path, string $text, int $mode = 0644): void
		{
		self::folder(dirname($path));
		self::clearPart($path . self::PART);

		if (@file_put_contents($path . self::PART, $text) !== strlen($text))
			{
			@unlink($path . self::PART);

			throw new UpdateRefused('A file could not be written: ' . basename($path) . '. The disk may be full.');
			}

		self::move($path . self::PART, $path);
		@chmod($path, $mode);
		}

	public static function remove(string $path): void
		{
		for ($i = 0; $i < self::TRIES && is_file($path); $i++)
			{
			if (@unlink($path))
				{
				clearstatcache(true, $path);
				self::forget($path);

				return;
				}

			usleep(self::PAUSE);
			clearstatcache(true, $path);
			}

		if (is_file($path))
			{
			throw new UpdateRefused('A file could not be removed: ' . basename($path) . '. Something has it open, or it may not be changed.');
			}
		}

	public static function folder(string $dir): void
		{
		if (is_dir($dir))
			{
			return;
			}

		self::folder(dirname($dir));

		if (!@mkdir($dir, 0755) && !is_dir($dir))
			{
			throw new UpdateRefused('A part of the site could not be made: ' . basename($dir) . '.');
			}
		}

	/** Empties and removes a folder of the updater's own. What cannot go stays, and is tried again at the next update. */
	public static function clear(string $dir): void
		{
		if (!is_dir($dir) || is_link($dir))
			{
			return;
			}

		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST,
			\RecursiveIteratorIterator::CATCH_GET_CHILD) as $f)
			{
			$f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
			}

		@rmdir($dir);
		}

	/**
	 * A half-written file left by a cut-off goes before a new one is written: and so does anything else under that name,
	 * a link above all, which copy() and file_put_contents() would write through (UPD Part 8c, finding 1).
	 */
	private static function clearPart(string $part): void
		{
		if (is_link($part) || file_exists($part))
			{
			@unlink($part);
			clearstatcache(true, $part);

			if (is_link($part) || file_exists($part))
				{
				throw new UpdateRefused('A file could not be written: ' . basename($part) . '.');
				}
			}
		}

	/** PHP keeps compiled files in memory, on some hosts without ever looking at the disk again. */
	private static function forget(string $path): void
		{
		if (str_ends_with($path, '.php') && function_exists('opcache_invalidate'))
			{
			@opcache_invalidate($path, true);
			}
		}
	}
