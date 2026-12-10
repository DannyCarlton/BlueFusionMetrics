<?php
declare(strict_types=1);

namespace Bfm\Core\Search;

/**
 * What was typed in a search box, read by the same word rules the index
 * uses (SearchWords), so typed words and stored words can never differ
 * (C7-BUILDPLAN.md section 6).
 *
 *   - Every word must be found (Q6 A). A word of 1 or 2 letters must equal
 *     a word; 3 or more matches any word starting with it ("photo" finds
 *     "photograph").
 *   - Text in double quotes ("..." or the curly pair) is a phrase: its
 *     words must also stand in that order, side by side. A quote left open
 *     runs to the end. A quoted single word is an ordinary word.
 *   - At most MAX_WORDS different words. Past that, the first MAX_WORDS are
 *     used and cut() says so (the page tells the person). A phrase holding
 *     a word that was cut keeps only its words before it.
 *   - What was typed is cut to MAX_TYPED characters before it is read.
 *
 * The words are only letters, digits and marks by then, so nothing typed
 * can reach a LIKE pattern as % or _ (SearchFinder escapes them anyway).
 *
 * Pure: no state beyond what was typed, no database.
 */
final class SearchQuery
	{
	public const MAX_WORDS   = 10;
	public const MAX_TYPED   = 500;
	public const PREFIX_FROM = 3;

	/** Letters, digits and marks: what a word is made of (SearchWords step 5). */
	private const WORD_CHAR = '[\p{L}\p{N}\p{M}]';

	/**
	 * @param list<array{word:string, prefix:bool}> $terms   every different word, in the order typed
	 * @param list<list<string>>                    $phrases quoted runs of two or more words
	 */
	private function __construct(
		public readonly string $typed,
		public readonly array $terms,
		public readonly array $phrases,
		private readonly bool $cut,
	)
		{
		}

	public static function parse(string $typed): self
		{
		$typed = trim(mb_substr(mb_scrub($typed, 'UTF-8'), 0, self::MAX_TYPED, 'UTF-8'));

		// Even pieces are outside quotes, odd pieces inside.
		$pieces  = preg_split('/["\x{201C}\x{201D}\x{201E}]/u', $typed) ?: [];
		$seen    = [];
		$terms   = [];
		$phrases = [];
		$cut     = false;

		foreach ($pieces as $n => $piece)
			{
			$kept = [];

			foreach (SearchWords::words($piece) as $w)
				{
				if (!isset($seen[$w]))
					{
					if (count($seen) >= self::MAX_WORDS)
						{
						$cut = true;
						// The phrase stops at the first word that was cut.
						break;
						}

					$seen[$w] = true;
					$terms[]  = ['word' => $w, 'prefix' => mb_strlen($w, 'UTF-8') >= self::PREFIX_FROM];
					}

				$kept[] = $w;
				}

			if ($n % 2 === 1 && count($kept) >= 2)
				{
				$phrases[] = $kept;
				}

			if ($cut)
				{
				// Count the words left over, only to know there were more.
				break;
				}
			}

		return new self($typed, $terms, $phrases, $cut);
		}

	public function isEmpty(): bool
		{
		return $this->terms === [];
		}

	/** True when more than MAX_WORDS different words were typed. */
	public function cut(): bool
		{
		return $this->cut;
		}

	public function hasPhrases(): bool
		{
		return $this->phrases !== [];
		}

	/** Whether a folded word (as SearchWords gives it) matches one typed term. */
	public static function termMatches(array $term, string $word): bool
		{
		return $term['prefix'] ? str_starts_with($word, $term['word']) : $word === $term['word'];
		}

	/** Whether a folded word matches any typed term. */
	public function matchesWord(string $word): bool
		{
		foreach ($this->terms as $t)
			{
			if (self::termMatches($t, $word))
				{
				return true;
				}
			}

		return false;
		}

	/**
	 * Whether every phrase stands, in order and side by side, in at least
	 * one of $texts (a piece's title and its text, each on its own: a
	 * phrase never runs from the title into the text). Each phrase word
	 * follows the same rule as a typed word (3 letters or more: starts
	 * with). True when there are no phrases.
	 *
	 * @param list<string> $texts
	 */
	public function phrasesIn(array $texts): bool
		{
		if ($this->phrases === [])
			{
			return true;
			}

		$folded = array_map(static fn (string $t): string => SearchWords::fold($t), $texts);

		foreach ($this->phraseRegexes() as $re)
			{
			$found = false;

			foreach ($folded as $t)
				{
				if (preg_match($re, $t) === 1)
					{
					$found = true;
					break;
					}
				}

			if (!$found)
				{
				return false;
				}
			}

		return true;
		}

	/** @return list<string> */
	private function phraseRegexes(): array
		{
		$out = [];

		foreach ($this->phrases as $phrase)
			{
			$parts = [];

			foreach ($phrase as $w)
				{
				$parts[] = preg_quote($w, '/') . (mb_strlen($w, 'UTF-8') >= self::PREFIX_FROM ? self::WORD_CHAR . '*' : '');
				}

			$out[] = '/(?<!' . self::WORD_CHAR . ')' . implode('[^\p{L}\p{N}\p{M}]+', $parts) . '(?!' . self::WORD_CHAR . ')/u';
			}

		return $out;
		}
	}
