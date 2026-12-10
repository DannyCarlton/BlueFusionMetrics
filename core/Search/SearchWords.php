<?php
declare(strict_types=1);

namespace Bfm\Core\Search;

/**
 * How text becomes search words (C7-BUILDPLAN.md section 3). Used both to
 * index and to read what was typed, so the two can never differ.
 *
 *   1. Bad bytes become U+FFFD; control, invisible and text-reversing
 *      characters go (as TagName and FileName).
 *   2. Case-folded (Unicode's full folding: "Straße" = "strasse").
 *   3. Accents out (Q7 A) by our own table (core/Search/fold-table.php,
 *      made by bin/search-fold-table.php), the same on every host (P-3 A);
 *      then any combining accent left over (text typed in decomposed form)
 *      is removed. Only the accent blocks: marks that are part of other
 *      scripts' letters (Indic vowel signs, Hebrew and Arabic points) are
 *      kept, so those words are found when typed the same way.
 *   4. An apostrophe between two letters or digits is dropped: "Anna's"
 *      is "annas", "don't" is "dont" (so "anna" finds "Anna's" by Q6's
 *      starts-of-words rule).
 *   5. Split on anything that is not a letter, digit or kept mark:
 *      "field-trip" is two words; "3.14" is "3" and "14".
 *   6. A word longer than MAX_WORD characters is cut to MAX_WORD.
 *
 * Every word counts, from one letter up (Q5 A). Changing any of this
 * changes which words match: raise RULES, and every account's search list
 * is rebuilt (section 5).
 *
 * Machinery: no state, no database.
 */
final class SearchWords
	{
	/** The rules number stored with every search_docs row and search_state. */
	public const RULES = 1;

	/** Characters kept of a long word (search_words.word is VARBINARY(160): 40 x 4 bytes). */
	public const MAX_WORD = 40;

	/** Bytes of a piece's text kept for search (search_docs.body is TEXT). */
	public const MAX_TEXT = 65000;

	/** Bidirectional controls, invisible joiners and marks, byte-order mark, soft hyphen (as TagName). */
	private const INVISIBLE = '/[\x{00AD}\x{061C}\x{115F}\x{1160}\x{180E}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{206F}\x{3164}\x{FE00}-\x{FE0F}\x{FEFF}\x{FFA0}\x{FFF9}-\x{FFFB}]/u';

	/** Combining accents: the accent blocks only (step 3). */
	private const ACCENTS = '/[\x{0300}-\x{036F}\x{1AB0}-\x{1AFF}\x{1DC0}-\x{1DFF}\x{20D0}-\x{20FF}\x{FE20}-\x{FE2F}]+/u';

	/** An apostrophe (straight, right single quote, modifier letter) inside a word. */
	private const APOSTROPHE = "/(?<=[\\p{L}\\p{N}])['\\x{2019}\\x{02BC}](?=[\\p{L}\\p{N}])/u";

	/** Anything that is not part of a word. */
	private const SPLIT = '/[^\p{L}\p{N}\p{M}]+/u';

	/** @var array<string,string>|null */
	private static ?array $table = null;

	/**
	 * Steps 1-4: the text as search compares it, still in one piece (for
	 * checking quoted phrases against a piece's stored text).
	 */
	public static function fold(string $text): string
		{
		$t = mb_scrub($text, 'UTF-8');
		$t = (string) preg_replace('/[\x{0000}-\x{0008}\x{000B}-\x{001F}\x{007F}-\x{009F}]/u', '', $t);
		$t = (string) preg_replace(self::INVISIBLE, '', $t);
		$t = mb_convert_case($t, MB_CASE_FOLD, 'UTF-8');
		$t = strtr($t, self::table());
		$t = (string) preg_replace(self::ACCENTS, '', $t);

		return (string) preg_replace(self::APOSTROPHE, '', $t);
		}

	/**
	 * Steps 1-6: the words, in order, repeats kept.
	 *
	 * @return list<string>
	 */
	public static function words(string $text): array
		{
		$out = [];

		foreach (preg_split(self::SPLIT, self::fold($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w)
			{
			// A run of marks alone (no letter before it) is not a word.
			if (preg_match('/\A\p{M}+\z/u', $w) === 1)
				{
				continue;
				}

			$out[] = mb_strlen($w, 'UTF-8') > self::MAX_WORD ? mb_substr($w, 0, self::MAX_WORD, 'UTF-8') : $w;
			}

		return $out;
		}

	/**
	 * Each different word and how many times it occurs, capped at 255
	 * (search_words.uses is TINYINT UNSIGNED).
	 *
	 * @return array<string,int>
	 */
	public static function counts(string $text): array
		{
		$counts = [];

		foreach (self::words($text) as $w)
			{
			$counts[$w] = min(255, ($counts[$w] ?? 0) + 1);
			}

		return $counts;
		}

	/** A piece's text cut to MAX_TEXT bytes, never inside a character. */
	public static function cap(string $text): string
		{
		return strlen($text) <= self::MAX_TEXT ? $text : mb_strcut($text, 0, self::MAX_TEXT, 'UTF-8');
		}

	/** @return array<string,string> */
	private static function table(): array
		{
		if (self::$table === null)
			{
			$path = __DIR__ . '/fold-table.php';
			$t    = is_file($path) ? require $path : null;

			if (!is_array($t))
				{
				throw new \LogicException('core/Search/fold-table.php is missing: run bin/search-fold-table.php.');
				}

			self::$table = $t;
			}

		return self::$table;
		}
	}
