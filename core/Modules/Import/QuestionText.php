<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Import;

/**
 * Text handling the four question readers share (M2 Part 6 step 6b).
 *
 *   decode()   the file's bytes as UTF-8 with LF line ends: UTF-8 (a
 *              byte-order mark allowed and dropped) or UTF-16 with its mark;
 *              anything else, or a NUL byte, refused in plain words
 *   plain()    Moodle's formatted text as plain text (P6-Q3 A): tags removed,
 *              <br> and paragraph breaks become spaces, entities decoded,
 *              runs of spaces made one; TeX ($$x^2$$) kept as typed
 *   squash()   runs of white space (line breaks and no-break spaces too) made
 *              one space, trimmed
 *   picture()  whether formatted text holds a picture (an <img>, a Moodle
 *              file reference, a Markdown image)
 *   lineAt()   the line a byte offset falls on
 */
final class QuestionText
	{
	/** What decode() refuses with, after the reason: how to fix it. */
	public const SAVE_AS = 'Save it as UTF-8 and try again (in Excel: Save As, "CSV UTF-8"; in other programs, choose UTF-8 as the encoding).';

	public static function decode(string $bytes): string
		{
		if (str_starts_with($bytes, "\xFF\xFE\x00\x00") || str_starts_with($bytes, "\x00\x00\xFE\xFF"))
			{
			throw new ImportRefused('The file is in UTF-32, which is not read here. ' . self::SAVE_AS);
			}

		if (str_starts_with($bytes, "\xFF\xFE") || str_starts_with($bytes, "\xFE\xFF"))
			{
			$from = str_starts_with($bytes, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE';
			$body = substr($bytes, 2);

			if (strlen($body) % 2 !== 0 || !mb_check_encoding($body, $from))
				{
				throw new ImportRefused('The file starts as UTF-16 but is not whole UTF-16 text. ' . self::SAVE_AS);
				}

			$text = (string) mb_convert_encoding($body, 'UTF-8', $from);
			}
		else
			{
			$text = str_starts_with($bytes, "\xEF\xBB\xBF") ? substr($bytes, 3) : $bytes;

			// UTF-16 without its mark is mostly NUL bytes: say that, not "an older encoding".
			if (str_contains($text, "\0"))
				{
				throw new ImportRefused('The file holds NUL bytes, so it is not plain text (a UTF-16 file needs its byte-order mark). '
					. self::SAVE_AS);
				}

			if (!mb_check_encoding($text, 'UTF-8'))
				{
				throw new ImportRefused('The file is not UTF-8 text: it was probably saved in an older encoding. ' . self::SAVE_AS);
				}
			}

		if (str_contains($text, "\0"))
			{
			throw new ImportRefused('The file holds NUL bytes, so it is not plain text (a UTF-16 file needs its byte-order mark). '
				. self::SAVE_AS);
			}

		return str_replace(["\r\n", "\r"], "\n", $text);
		}

	public static function squash(string $text): string
		{
		return trim((string) preg_replace('/[\s\x{00A0}\x{2028}\x{2029}]+/u', ' ', $text));
		}

	public static function plain(string $html): string
		{
		$s = (string) preg_replace('~<(script|style)\b[^>]*>.*?</\1\s*>~is', ' ', $html);
		$s = (string) preg_replace('~<br\b[^>]*>|</?(?:p|div|li|ul|ol|tr|td|th|h[1-6]|blockquote|pre|table|tbody|thead)\b[^>]*>~i', ' ', $s);
		$s = strip_tags($s);
		$s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');

		return self::squash($s);
		}

	public static function picture(string $text): bool
		{
		return preg_match('~<img\b|@@PLUGINFILE@@|!\[[^\]\n]*\]\(~i', $text) === 1;
		}

	public static function lineAt(string $text, int $offset): int
		{
		return substr_count(substr($text, 0, max(0, $offset)), "\n") + 1;
		}

	/**
	 * A Moodle category path as a name: "$course$/top/Unit 1" is "Unit 1",
	 * "$course$/top" alone "Top". A slash inside a name is written "//".
	 */
	public static function category(string $path): string
		{
		$p = trim($path);
		$p = (string) preg_replace('~\A\$[a-z]+\$/?~i', '', $p);
		$p = (string) preg_replace('~\Atop(?:/|\z)~i', '', $p);
		$parts = array_map(static fn (string $s): string => self::squash(str_replace("\x01", '/', $s)),
			explode('/', str_replace('//', "\x01", $p)));
		$parts = array_values(array_filter($parts, static fn (string $s): bool => $s !== ''));

		return $parts === [] ? 'Top' : implode(' / ', $parts);
		}
	}
