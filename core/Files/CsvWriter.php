<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

/**
 * CSV lines for files people open in a spreadsheet (M1 Part 17 step 27b;
 * P17-Q4 A, P17-Q6 A): a module's data download.
 *
 * SHAPE. RFC 4180: cells separated by commas, lines ended by CR LF, a cell
 * quoted when it holds a comma, a double quote, CR or LF, or starts or ends
 * with a space, with each double quote inside doubled. null is an empty
 * cell, true and false are 1 and 0. A file starts with the UTF-8 byte-order
 * mark (BOM), without which Excel on Windows reads UTF-8 as the computer's
 * old code page and garbles every accent.
 *
 * THE FORMULA GUARD (P17-Q6 A, OWASP's "CSV injection"). Excel, LibreOffice
 * and Google Sheets run a cell as a formula when it starts with =, +, -, or
 * @, and some also when it starts with a tab or a carriage return, which they
 * drop before looking. Anyone who can type into a module's form could put
 * one in an Owner's download, to run on the Owner's computer when the file
 * is opened (a formula can fetch a web address with the sheet's data in it).
 * So such a cell is written with a ' in front, which the spreadsheet shows
 * as text and does not run, unless it is a plain number (-5, +3.25, -1e3),
 * which stays a number. guarded() says whether a value was changed, so a
 * README can say the rule; the stored data is never changed.
 *
 * Text that is not valid UTF-8 has its bad bytes replaced (mb_scrub), so
 * one stray byte cannot make the whole file unreadable. Machinery: never on
 * Deps.
 */
final class CsvWriter
	{
	/** The UTF-8 byte-order mark, first in every file. */
	public const BOM = "\xEF\xBB\xBF";

	/** A line's end. */
	public const EOL = "\r\n";

	/** What a cell may start with that a spreadsheet runs (see the header). */
	private const RISKY = ['=', '+', '-', '@', "\t", "\r"];

	/** A plain number: an optional sign, digits with at most one point, an optional exponent. */
	private const NUMBER = '/\A[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?\z/';

	/**
	 * One line: the cells, guarded and quoted, ended by CR LF.
	 *
	 * @param list<string|int|float|bool|null> $cells
	 */
	public static function line(array $cells): string
		{
		return implode(',', array_map(static fn (mixed $c): string => self::cell($c), $cells)) . self::EOL;
		}

	/** One cell, guarded and quoted as needed. */
	public static function cell(mixed $value): string
		{
		$text = match (true)
			{
			$value === null    => '',
			$value === true    => '1',
			$value === false   => '0',
			is_int($value)     => (string) $value,
			is_float($value)   => self::float($value),
			is_string($value)  => $value,
			default            => throw new \InvalidArgumentException('A CSV cell is text, a number, true, false or null.'),
			};

		if (!is_string($value))
			{
			return $text;
			}

		$text = self::guarded($text);

		if ($text !== '' && (strpbrk($text, ",\"\r\n") !== false || $text[0] === ' ' || str_ends_with($text, ' ')))
			{
			return '"' . str_replace('"', '""', $text) . '"';
			}

		return $text;
		}

	/**
	 * The text as it goes into the file: valid UTF-8, and with a ' in front
	 * when a spreadsheet would run it (see the header).
	 */
	public static function guarded(string $text): string
		{
		if (!mb_check_encoding($text, 'UTF-8'))
			{
			$text = mb_scrub($text, 'UTF-8');
			}

		if ($text !== '' && in_array($text[0], self::RISKY, true) && preg_match(self::NUMBER, $text) !== 1)
			{
			return "'" . $text;
			}

		return $text;
		}

	/** Whether guarded() would put a ' in front of this text. */
	public static function isGuarded(string $text): bool
		{
		return $text !== '' && in_array($text[0], self::RISKY, true) && preg_match(self::NUMBER, $text) !== 1;
		}

	/** A float as a plain number, never in PHP's 1.0E+25 form, never INF or NAN. */
	private static function float(float $value): string
		{
		if (!is_finite($value))
			{
			return '';
			}

		$text = rtrim(rtrim(number_format($value, 14, '.', ''), '0'), '.');

		return $text === '-0' ? '0' : $text;
		}
	}
