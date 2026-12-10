<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Text\Nfc;

/**
 * Cleans the name a person's computer sent with an upload (C4 §4 step 4).
 * The result is only ever shown as text and used as the download's name;
 * the file itself is stored under a random name.
 *
 * Removed: folder parts (some browsers send "C:\Users\anna\homework.pdf"),
 * control characters, characters that reverse or hide text (they can make
 * "invoice[reverse]fdp.exe" display as "invoiceexe.pdf"), and dots and
 * spaces at the end (Windows drops them, so "game.exe." would save as
 * "game.exe"). Unicode is put in its composed form, so "é" typed two ways
 * compares the same. At most 255 characters, keeping the ending.
 */
final class FileName
	{
	public const MAX = 255;

	/** Bidirectional controls, invisible joiners and marks, byte-order mark, soft hyphen. */
	private const INVISIBLE = '/[\x{00AD}\x{061C}\x{115F}\x{1160}\x{180E}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{206F}\x{3164}\x{FE00}-\x{FE0F}\x{FEFF}\x{FFA0}\x{FFF9}-\x{FFFB}]/u';

	public static function clean(string $raw): string
		{
		// Bytes that are not UTF-8 become U+FFFD, so nothing below can fail.
		$name = mb_scrub($raw, 'UTF-8');

		// Folder parts, either kind of slash.
		$cut = max((int) strrpos($name, '/'), (int) strrpos($name, '\\'));
		if (str_contains($name, '/') || str_contains($name, '\\'))
			{
			$name = substr($name, $cut + 1);
			}

		// C0 and C1 controls and DEL.
		$name = (string) preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', '', $name);
		$name = (string) preg_replace(self::INVISIBLE, '', $name);

		// Composed form, with or without intl (E2 decisions 7 A).
		$name = Nfc::compose($name);

		// Any space-like character becomes a plain space; runs become one.
		$name = (string) preg_replace('/[\p{Z}\t]+/u', ' ', $name);
		$name = rtrim(trim($name), '. ');
		$name = ltrim($name, ' ');

		if (mb_strlen($name, 'UTF-8') > self::MAX)
			{
			$name = self::shorten($name);
			}

		return $name === '' || $name === '.' ? 'file' : $name;
		}

	/** Cuts the part before the ending, so ".pdf" survives. */
	private static function shorten(string $name): string
		{
		$dot  = mb_strrpos($name, '.', 0, 'UTF-8');
		$tail = $dot !== false && mb_strlen($name, 'UTF-8') - $dot <= 21 ? mb_substr($name, $dot, null, 'UTF-8') : '';
		$head = mb_substr($name, 0, self::MAX - mb_strlen($tail, 'UTF-8'), 'UTF-8');

		return rtrim($head, '. ') . $tail;
		}
	}
