<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Import;

/**
 * A CSV of questions (M2 Part 6 step 6b, P6-Q1 A): two shapes, told apart by
 * the file itself, separated by commas, semicolons or tabs.
 *
 *   A question list  the first line names five columns: question, right,
 *                    wrong, wrong, wrong ("wrong 1" and the like too, any
 *                    case); then one question a line. The right choice is
 *                    always the second column: the quiz shuffles choices.
 *   A QuizJS pair    line 1 the prompt ("What is the capital of...?"; a
 *   list             second prompt, QuizJS's reverse direction, is not used),
 *                    line 2 two column titles, then one pair a line. Each
 *                    pair is a question: the prompt with the line's first
 *                    column in place of "..." (or after it, when it has
 *                    none); its right choice the second column; three wrong
 *                    choices drawn ONCE, here, from other lines' answers
 *                    ($pick), marked `drawn` so the review can show them.
 *
 * The separator is the one under which line 1 names the five columns, or
 * else line 2 has two columns: tab, then semicolon, then comma. Quoted cells
 * (RFC 4180, "" for a quote) may hold the separator and line breaks; a
 * backslash is an ordinary letter. A cell starting =, +, - or @ is kept
 * exactly as written: nothing here works anything out from it, and the
 * module data download already guards such cells when they go back out.
 * Blank lines are skipped. A line's place is the line it starts on.
 */
final class CsvQuizReader
	{
	private const SEPARATORS = ["\t", ';', ','];

	/**
	 * @param \Closure(int):int $pick a number from 0 to the argument, inclusive
	 * @return array{format:string, title:string, items:list<array<string,mixed>>}
	 */
	public static function read(string $text, \Closure $pick): array
		{
		$lines = explode("\n", $text, 3);
		$first = $lines[0];

		foreach (self::SEPARATORS as $sep)
			{
			if (self::isListHead(str_getcsv($first, $sep, '"', '')))
				{
				return self::questionList($text, $sep);
				}
			}

		$second = $lines[1] ?? '';

		foreach (self::SEPARATORS as $sep)
			{
			$two = str_getcsv($second, $sep, '"', '');
			$one = str_getcsv($first, $sep, '"', '');

			if (count($two) === 2 && count($one) <= 2 && trim((string) $two[0]) !== '' && trim((string) $two[1]) !== '')
				{
				return self::pairList($text, $sep, $pick);
				}
			}

		throw new ImportRefused('This CSV is neither shape read here. A question list starts with a line naming five columns: question,'
			. ' right, wrong, wrong, wrong. A QuizJS pair list starts with a prompt line, then a line of two column titles.');
		}

	/** @param list<string|null> $cells */
	private static function isListHead(array $cells): bool
		{
		if (count($cells) !== 5)
			{
			return false;
			}

		$c = array_map(static fn (?string $s): string => strtolower(QuestionText::squash((string) $s)), $cells);

		return $c[0] === 'question' && $c[1] === 'right' && preg_match('/\Awrong(?: ?\d)?\z/', $c[2]) === 1
			&& preg_match('/\Awrong(?: ?\d)?\z/', $c[3]) === 1 && preg_match('/\Awrong(?: ?\d)?\z/', $c[4]) === 1;
		}

	/**
	 * Every record with the line it starts on; blank lines left out.
	 *
	 * @return list<array{line:int, cells:list<string>}>
	 */
	private static function records(string $text, string $sep): array
		{
		$h = fopen('php://memory', 'w+b');

		if ($h === false)
			{
			throw new \RuntimeException('Cannot open a memory stream.'); // word: for developers
			}

		fwrite($h, $text);
		rewind($h);
		$out  = [];
		$line = 1;

		try
			{
			while (true)
				{
				$at    = (int) ftell($h);
				$cells = fgetcsv($h, 0, $sep, '"', '');

				if ($cells === false)
					{
					break;
					}

				$start = $line;
				$line += substr_count($text, "\n", $at, max(0, (int) ftell($h) - $at));
				$cells = array_map(static fn (?string $s): string => (string) $s, $cells);

				if (implode('', array_map('trim', $cells)) === '')
					{
					continue;
					}

				$out[] = ['line' => $start, 'cells' => $cells];
				}
			}
		finally
			{
			fclose($h);
			}

		return $out;
		}

	/** @return array{format:string, title:string, items:list<array<string,mixed>>} */
	private static function questionList(string $text, string $sep): array
		{
		$items = [];

		foreach (array_slice(self::records($text, $sep), 1) as $r)
			{
			$base = ['line' => $r['line'], 'where' => 'line ' . $r['line'], 'category' => ''];
			$c    = array_map([QuestionText::class, 'squash'], $r['cells']);

			if (count($c) !== 5)
				{
				$items[] = $base + ['text' => $c[0] ?? '', 'reason' => count($c) . (count($c) === 1 ? ' column' : ' columns')
					. '; a question line has 5: the question, the right choice and three wrong ones'];
				continue;
				}

			$items[] = $base + [
				'text'     => $c[0],
				'choices'  => [['text' => $c[1], 'right' => true], ['text' => $c[2], 'right' => false], ['text' => $c[3], 'right' => false],
					['text' => $c[4], 'right' => false]],
				'drawn'    => false,
				'feedback' => false,
				];
			}

		return ['format' => 'csv', 'title' => '', 'items' => $items];
		}

	/**
	 * @param \Closure(int):int $pick
	 * @return array{format:string, title:string, items:list<array<string,mixed>>}
	 */
	private static function pairList(string $text, string $sep, \Closure $pick): array
		{
		$records = self::records($text, $sep);
		$head    = array_shift($records);

		if ($head === null || $head['line'] !== 1)
			{
			throw new ImportRefused('A QuizJS pair list starts with its prompt on line 1 ("What is the capital of...?").');
			}

		$prompt = QuestionText::squash($head['cells'][0]);
		$titles = array_shift($records);

		if ($prompt === '')
			{
			throw new ImportRefused('Line 1, the prompt each question is made from, is empty.');
			}

		$pairs   = [];
		$items   = [];
		$answers = [];

		foreach ($records as $r)
			{
			$base = ['line' => $r['line'], 'where' => 'line ' . $r['line'], 'category' => ''];
			$c    = array_map([QuestionText::class, 'squash'], $r['cells']);

			if (count($c) !== 2)
				{
				$items[] = $base + ['text' => $c[0] ?? '', 'reason' => count($c) . (count($c) === 1 ? ' column' : ' columns')
					. '; a pair line has 2'];
				continue;
				}

			if ($c[0] === '' || $c[1] === '')
				{
				$items[] = $base + ['text' => $c[0], 'reason' => ($c[0] === '' ? 'the first' : 'the second') . ' column is empty'];
				continue;
				}

			$pairs[] = $base + ['subject' => $c[0], 'answer' => $c[1], 'at' => count($items)];
			$items[] = null;
			$answers[mb_strtolower($c[1], 'UTF-8')] ??= $c[1];
			}

		if ($pairs !== [] && count($answers) < 4)
			{
			throw new ImportRefused('A QuizJS pair list needs at least four different answers, to draw three wrong choices for each line;'
				. ' this one has ' . count($answers) . '.');
			}

		foreach ($pairs as $p)
			{
			$key    = mb_strtolower($p['answer'], 'UTF-8');
			$others = array_values(array_diff_key($answers, [$key => true]));
			$wrong  = [];

			for ($k = 0; $k < 3; $k++)
				{
				$n       = (int) $pick(count($others) - 1);
				$n       = max(0, min(count($others) - 1, $n));
				$wrong[] = $others[$n];
				array_splice($others, $n, 1);
				}

			$items[$p['at']] = ['line' => $p['line'], 'where' => $p['where'], 'category' => '',
				'text'     => self::ask($prompt, $p['subject']),
				'choices'  => [['text' => $p['answer'], 'right' => true], ['text' => $wrong[0], 'right' => false],
					['text' => $wrong[1], 'right' => false], ['text' => $wrong[2], 'right' => false]],
				'drawn'    => true,
				'feedback' => false,
				];
			}

		$t = $titles === null ? [] : array_map([QuestionText::class, 'squash'], $titles['cells']);

		return ['format' => 'quizjs', 'title' => $prompt . ($t !== [] ? ' (' . implode(', ', $t) . ')' : ''),
			'items' => array_values(array_filter($items, static fn (?array $i): bool => $i !== null))];
		}

	/** The prompt with the subject in place of its "..." (or "…"), or after it when it has none. */
	public static function ask(string $prompt, string $subject): string
		{
		foreach (['...', "\u{2026}"] as $dots)
			{
			$p = strpos($prompt, $dots);

			if ($p !== false)
				{
				$before = substr($prompt, 0, $p);
				$gap    = $before !== '' && preg_match('/\s\z/u', $before) !== 1 ? ' ' : '';

				return QuestionText::squash($before . $gap . $subject . substr($prompt, $p + strlen($dots)));
				}
			}

		return $prompt . ' ' . $subject;
		}
	}
