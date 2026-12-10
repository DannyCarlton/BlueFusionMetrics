<?php
declare(strict_types=1);

namespace Bfm\Core\Search;

/**
 * The pieces of a result's text shown under it, with the typed words
 * marked (C7-BUILDPLAN.md section 6: "up to two pieces of about 160
 * characters of its text with the typed words in bold").
 *
 * A piece is a list of parts, {text, bold}; the template prints each part
 * escaped and wraps the bold ones, so nothing here is HTML and nothing
 * typed or stored can reach the page unescaped.
 *
 * Each word of the text is read by the same rules as the index
 * (SearchWords), so a part is bold exactly when that word would have
 * matched a typed word: "Résumé" is bold for "resume", "photographs" for
 * "photo", "pi" only for "pi".
 *
 * The first piece starts a little before the first matching word; the
 * second piece, a little before the first match past the first piece.
 * A text with no matching word (the title matched, not the text) gives its
 * beginning, so the result still says what it is about. Cut ends get "…".
 *
 * Pure: no database.
 */
final class SearchExcerpt
	{
	public const LENGTH = 160;

	/** Characters shown before the first match of a piece. */
	private const LEAD = 40;

	/** At most this many matches are placed (a long text repeating the word). */
	private const MAX_MATCHES = 200;

	/** A run of letters, digits, marks and inner apostrophes: one or more words to SearchWords. */
	private const TOKEN = "/[\\p{L}\\p{N}\\p{M}'\\x{2019}\\x{02BC}]+/u";

	/**
	 * @return list<list<array{text:string, bold:bool}>> at most $pieces
	 */
	public static function pieces(string $text, SearchQuery $q, int $pieces = 2, int $length = self::LENGTH): array
		{
		$text = trim((string) preg_replace('/\s+/u', ' ', mb_scrub($text, 'UTF-8')));

		if ($text === '' || $pieces < 1)
			{
			return [];
			}

		$total   = mb_strlen($text, 'UTF-8');
		$matches = self::matches($text, $q);

		if ($matches === [])
			{
			return [self::piece($text, $total, 0, $length, [])];
			}

		$out = [];
		$end = 0;

		foreach ($matches as [$at, $len])
			{
			if (count($out) >= $pieces)
				{
				break;
				}

			if ($out !== [] && $at < $end)
				{
				continue;
				}

			$start = max($end, $at - self::LEAD);
			$start = self::snapStart($text, $start, $at);
			$out[] = self::piece($text, $total, $start, $length, $matches);
			$end   = min($total, $start + $length);
			}

		return $out;
		}

	/**
	 * Where the typed words are in $text: [character offset, character
	 * length], in order.
	 *
	 * @return list<array{0:int, 1:int}>
	 */
	public static function matches(string $text, SearchQuery $q): array
		{
		if ($q->isEmpty() || preg_match_all(self::TOKEN, $text, $m, PREG_OFFSET_CAPTURE) === false)
			{
			return [];
			}

		$out      = [];
		$lastByte = 0;
		$lastChar = 0;

		foreach ($m[0] as [$token, $byte])
			{
			$hit = false;

			foreach (SearchWords::words($token) as $w)
				{
				if ($q->matchesWord($w))
					{
					$hit = true;
					break;
					}
				}

			if (!$hit)
				{
				continue;
				}

			// Byte offsets to character offsets, counting only the gap since
			// the last match (one pass over the text in all).
			$lastChar += mb_strlen(substr($text, $lastByte, $byte - $lastByte), 'UTF-8');
			$lastByte  = $byte;
			$out[]     = [$lastChar, mb_strlen($token, 'UTF-8')];

			if (count($out) >= self::MAX_MATCHES)
				{
				break;
				}
			}

		return $out;
		}

	/**
	 * Moves a piece's start forward to just after a space, so it begins on
	 * a whole word, unless that would pass the match it is for.
	 */
	private static function snapStart(string $text, int $start, int $limit): int
		{
		if ($start <= 0)
			{
			return 0;
			}

		$window = mb_substr($text, $start, max(0, $limit - $start), 'UTF-8');
		$space  = mb_strpos($window, ' ', 0, 'UTF-8');

		return $space === false ? $start : $start + $space + 1;
		}

	/**
	 * One piece: [$start, $start + $length) of $text, its matches bold.
	 *
	 * @param list<array{0:int, 1:int}> $matches
	 * @return list<array{text:string, bold:bool}>
	 */
	private static function piece(string $text, int $total, int $start, int $length, array $matches): array
		{
		$end = min($total, $start + $length);

		// End on a whole word when the text goes on.
		if ($end < $total)
			{
			$tail  = mb_substr($text, $start, $end - $start, 'UTF-8');
			$space = mb_strrpos($tail, ' ', 0, 'UTF-8');

			if ($space !== false && $space > $length / 2)
				{
				$end = $start + $space;
				}
			}

		$parts = [];
		$at    = $start;

		foreach ($matches as [$m, $len])
			{
			if ($m + $len <= $start || $m >= $end)
				{
				continue;
				}

			$from = max($m, $start);
			$to   = min($m + $len, $end);

			if ($from > $at)
				{
				$parts[] = ['text' => mb_substr($text, $at, $from - $at, 'UTF-8'), 'bold' => false];
				}

			$parts[] = ['text' => mb_substr($text, $from, $to - $from, 'UTF-8'), 'bold' => true];
			$at      = $to;
			}

		if ($at < $end)
			{
			$parts[] = ['text' => mb_substr($text, $at, $end - $at, 'UTF-8'), 'bold' => false];
			}

		if ($start > 0)
			{
			array_unshift($parts, ['text' => '…', 'bold' => false]);
			}

		if ($end < $total)
			{
			$last = count($parts) - 1;

			if (!$parts[$last]['bold'])
				{
				$parts[$last]['text'] = rtrim($parts[$last]['text'], " ,.;:-") . '…';
				}
			else
				{
				$parts[] = ['text' => '…', 'bold' => false];
				}
			}

		return $parts;
		}
	}
