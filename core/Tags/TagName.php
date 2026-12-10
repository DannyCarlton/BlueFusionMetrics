<?php
declare(strict_types=1);

namespace Bfm\Core\Tags;

use Bfm\Core\Text\Nfc;

/**
 * A tag's name (C5 "stated": 1-40 characters, cleaned like other names,
 * letter case ignored).
 *
 * clean(): bytes that are not UTF-8 become U+FFFD; control characters and
 * characters that reverse or hide text are removed (as FileName); the
 * composed Unicode form, so "é" typed two ways is one name; any run of
 * space-like characters becomes one space; trimmed.
 *
 * key(): what "the same name" means: the cleaned name, case-folded
 * (MB_CASE_FOLD, Unicode's full folding: "Urgent" = "URGENT", "Straße" =
 * "STRASSE"). Accents count ("Resume" and "Résumé" are two tags). Stored as
 * tags.name_key, compared byte for byte by the database (migration 0011).
 */
final class TagName
	{
	public const MAX = 40;

	/** Bidirectional controls, invisible joiners and marks, byte-order mark, soft hyphen (as FileName). */
	private const INVISIBLE = '/[\x{00AD}\x{061C}\x{115F}\x{1160}\x{180E}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{206F}\x{3164}\x{FE00}-\x{FE0F}\x{FEFF}\x{FFA0}\x{FFF9}-\x{FFFB}]/u';

	public static function clean(string $raw): string
		{
		$name = mb_scrub($raw, 'UTF-8');

		// Line breaks and tabs read as spaces; every other control goes.
		$name = (string) preg_replace('/[\r\n\t]+/u', ' ', $name);
		$name = (string) preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', '', $name);
		$name = (string) preg_replace(self::INVISIBLE, '', $name);

		// Composed form, with or without intl (E2 decisions 7 A).
		$name = Nfc::compose($name);

		return trim((string) preg_replace('/\p{Z}+/u', ' ', $name));
		}

	public static function key(string $cleaned): string
		{
		return mb_convert_case($cleaned, MB_CASE_FOLD, 'UTF-8');
		}

	/** Null when the cleaned name is usable; else why not, in plain words. */
	public static function problem(string $cleaned): ?string
		{
		if ($cleaned === '')
			{
			return 'Give the tag a name.';
			}

		if (mb_strlen($cleaned, 'UTF-8') > self::MAX)
			{
			return 'At most ' . self::MAX . ' characters.';
			}

		return null;
		}
	}
