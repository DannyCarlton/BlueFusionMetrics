<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Import;

/**
 * Reads one uploaded file of questions (M2 Part 6 step 6b, P6-Q1 to Q5 A):
 * your quiz JSON, a CSV (a question list or a QuizJS pair list), Moodle GIFT
 * or Moodle XML. Nothing here touches the database or a module: what comes
 * out is plain questions with exactly four choices and one right, the ones
 * that cannot come in each with its line and reason, and the categories.
 *
 *   read($bytes, $name)   the whole file, or ImportRefused (plain words)
 *
 * The whole file is refused when it is over $maxBytes (5 MB, or the site's
 * largest file if lower: the caller's), empty, not UTF-8 (a byte-order mark
 * allowed) or UTF-16 with its mark, or not a shape a reader knows. Which
 * reader: XML when the text starts with "<"; GIFT for a .gift name; JSON
 * when it starts with "{" or "[" (not for .csv or .tsv) or is named .json;
 * CSV for .csv and .tsv; otherwise GIFT when it looks like GIFT (a ::title::,
 * a $CATEGORY: line, or answers in { } with = or ~), else CSV.
 *
 * Every question a reader gives is then held to the accepted shape (L12 A):
 * text not empty; exactly four choices; exactly one right; no choice empty;
 * no two choices the same (letter case and spaces aside); no control
 * character (a one-line field refuses them); and, when the
 * caller gives them, the module's own field lengths for a question and a
 * choice (Learning: 2 to 500 and 1 to 500), so nothing reaches the review
 * that the add forms would refuse for its length.
 */
final class QuestionReader
	{
	/** P6-Q5 A: at most 5 MB a file (or the site's largest file, if lower). */
	public const MAX_BYTES = 5242880;

	/**
	 * P6-Q5 A: at most 200 questions an import, lowered to what saves in 10
	 * seconds on L830 (step 6c, 2026-11-20: 200 questions with their 800
	 * choices took 13.3 s on PHP 8.1 and 12.6 s on 8.5, about 65 ms a
	 * question, every row with its own log line; 140 is about 9.3 s).
	 */
	public const MAX_QUESTIONS = 140;

	/** @var \Closure(int):int */
	private readonly \Closure $pick;

	/**
	 * @param array{0:int,1:int}|null $questionLength the question's field rule (characters), or none
	 * @param array{0:int,1:int}|null $choiceLength   a choice's field rule, or none
	 * @param (\Closure(int):int)|null $pick          a number from 0 to the argument: which other line's answer a QuizJS
	 *                                                 pair list draws (random_int when null; the tests pass their own)
	 */
	public function __construct(
		private readonly int $maxBytes = self::MAX_BYTES,
		private readonly ?array $questionLength = null,
		private readonly ?array $choiceLength = null,
		?\Closure $pick = null,
	)
		{
		$this->pick = $pick ?? static fn (int $max): int => random_int(0, max(0, $max));
		}

	public function read(string $bytes, string $name): ReadQuestions
		{
		if (strlen($bytes) > $this->maxBytes)
			{
			throw new ImportRefused(self::tooLarge($this->maxBytes));
			}

		$text = QuestionText::decode($bytes);

		if (trim($text) === '')
			{
			throw new ImportRefused('The file is empty.');
			}

		$read = match (self::formatOf($text, $name))
			{
			'xml'  => MoodleXmlReader::read($text),
			'gift' => GiftReader::read($text),
			'json' => JsonQuizReader::read($text),
			default => CsvQuizReader::read($text, $this->pick),
			};

		$questions = [];
		$refused   = [];
		$skipped   = [];

		foreach ($read['items'] as $item)
			{
			$item += ['text' => ''];

			if (isset($item['skipped']))
				{
				$skipped[] = ['line' => $item['line'], 'where' => $item['where'], 'category' => $item['category'], 'text' => $item['text'],
					'skipped' => $item['skipped']];
				continue;
				}

			$reason = $item['reason'] ?? $this->shape($item['text'], $item['choices']);

			if ($reason !== null)
				{
				$refused[] = ['line' => $item['line'], 'where' => $item['where'], 'category' => $item['category'], 'text' => $item['text'],
					'reason' => $reason];
				continue;
				}

			$questions[] = ['line' => $item['line'], 'where' => $item['where'], 'category' => $item['category'], 'text' => $item['text'],
				'choices' => $item['choices'], 'drawn' => (bool) $item['drawn'], 'feedback' => (bool) $item['feedback']];
			}

		if ($questions === [] && $refused === [] && $skipped === [])
			{
			throw new ImportRefused('No questions were found in the file.');
			}

		return new ReadQuestions($read['format'], $read['title'], $questions, $refused, $skipped);
		}

	/** Which reader: 'xml', 'gift', 'json' or 'csv' (see the class comment). */
	public static function formatOf(string $text, string $name): string
		{
		$ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		$head = ltrim($text);

		if (str_starts_with($head, '<'))
			{
			return 'xml';
			}

		if ($ext === 'gift')
			{
			return 'gift';
			}

		if ($ext === 'json' || (!in_array($ext, ['csv', 'tsv'], true) && (str_starts_with($head, '{') || str_starts_with($head, '['))))
			{
			return 'json';
			}

		if (in_array($ext, ['csv', 'tsv'], true))
			{
			return 'csv';
			}

		return preg_match('/(?:\A|\n)[ \t]*(?:::|\$CATEGORY:)|(?<!\\\\)\{[^}]*(?<!\\\\)[=~]/i', $text) === 1 ? 'gift' : 'csv';
		}

	/**
	 * Why a question cannot come in, or null when it can.
	 *
	 * @param list<array{text:string,right:bool}> $choices
	 */
	private function shape(string $text, array $choices): ?string
		{
		if ($text === '')
			{
			return 'the question is empty';
			}

		// A one-line text field refuses these (ModuleActions); the readers make line breaks spaces.
		if (preg_match('/[\p{Cc}\x{2028}\x{2029}]/u', $text) === 1)
			{
			return 'the question holds a control character';
			}

		$why = self::length('the question', $text, $this->questionLength);

		if ($why !== null)
			{
			return $why;
			}

		$n = count($choices);

		if ($n !== 4)
			{
			return ($n === 0 ? 'no choices' : ($n === 1 ? '1 choice' : $n . ' choices')) . '; a question needs exactly four';
			}

		$right = count(array_filter($choices, static fn (array $c): bool => $c['right']));

		if ($right === 0)
			{
			return 'no choice is marked right; exactly one must be';
			}

		if ($right > 1)
			{
			return $right . ' choices are marked right; exactly one may be';
			}

		$seen = [];

		foreach ($choices as $k => $c)
			{
			if ($c['text'] === '')
				{
				return 'choice ' . ($k + 1) . ' is empty';
				}

			if (preg_match('/[\p{Cc}\x{2028}\x{2029}]/u', $c['text']) === 1)
				{
				return 'choice ' . ($k + 1) . ' holds a control character';
				}

			$why = self::length('choice ' . ($k + 1), $c['text'], $this->choiceLength);

			if ($why !== null)
				{
				return $why;
				}

			$key = mb_strtolower(QuestionText::squash($c['text']), 'UTF-8');

			if (isset($seen[$key]))
				{
				return 'choices ' . $seen[$key] . ' and ' . ($k + 1) . ' are the same';
				}

			$seen[$key] = $k + 1;
			}

		return null;
		}

	/** @param array{0:int,1:int}|null $rule */
	private static function length(string $what, string $text, ?array $rule): ?string
		{
		if ($rule === null)
			{
			return null;
			}

		$len = mb_strlen($text, 'UTF-8');

		if ($len > $rule[1])
			{
			return $what . ' is ' . $len . ' characters; at most ' . $rule[1];
			}

		if ($len < $rule[0])
			{
			return $what . ' is ' . $len . ($len === 1 ? ' character' : ' characters') . '; at least ' . $rule[0];
			}

		return null;
		}

	/** The refusal for a file over $max bytes (the page says it too, before reading). */
	public static function tooLarge(int $max): string
		{
		return 'The file is larger than ' . self::size($max) . ', the most that can be imported at once. Split it into smaller files.';
		}

	/** "5 MB", "300 KB": for messages. */
	private static function size(int $bytes): string
		{
		return $bytes >= 1048576 ? rtrim(rtrim(number_format($bytes / 1048576, 1, '.', ''), '0'), '.') . ' MB'
			: max(1, (int) ceil($bytes / 1024)) . ' KB';
		}
	}
