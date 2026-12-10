<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Import;

/**
 * Your quiz JSON (M2 Part 6 step 6b): SystematicTheology.us's data/quizzes/
 * format, as its README has it.
 *
 *   {"title": "...", "questions": [{"question": "...", "options": ["...", ...], "correct": 1}, ...]}
 *
 * `correct` counts from 0. `part`, `section` and `chapter` at the top are
 * ignored; `title` is shown on the review, not applied to the quiz. A
 * question is named "question N (line L)": L is where its "question" key
 * stands, when every question has exactly one (else the number alone).
 * The shape (four choices, one right, none empty or the same) is
 * QuestionReader's, after this.
 */
final class JsonQuizReader
	{
	/** @return array{format:string, title:string, items:list<array<string,mixed>>} */
	public static function read(string $text): array
		{
		try
			{
			$data = json_decode($text, true, 64, JSON_THROW_ON_ERROR);
			}
		catch (\JsonException $e)
			{
			throw new ImportRefused('The file could not be read as JSON (' . $e->getMessage() . '). A JSON checker will show where it goes wrong.');
			}

		if (!is_array($data) || array_is_list($data) || !array_key_exists('questions', $data))
			{
			throw new ImportRefused('The JSON has no "questions" list. Your quiz JSON is an object holding a "title" and a "questions" list.');
			}

		if (!is_array($data['questions']) || !array_is_list($data['questions']))
			{
			throw new ImportRefused('The JSON\'s "questions" is not a list. It holds the questions in [ ], each with "question", "options" and'
				. ' "correct".');
			}

		$qs    = $data['questions'];
		$lines = [];

		if (preg_match_all('/(?<!\\\\)"question"\s*:/', $text, $m, PREG_OFFSET_CAPTURE) !== false && count($m[0]) === count($qs))
			{
			foreach ($m[0] as [, $offset])
				{
				$lines[] = QuestionText::lineAt($text, (int) $offset);
				}
			}

		$items = [];

		foreach ($qs as $i => $q)
			{
			$line  = $lines[$i] ?? 0;
			$where = 'question ' . ($i + 1) . ($line > 0 ? ' (line ' . $line . ')' : '');
			$base  = ['line' => $line, 'where' => $where, 'category' => ''];

			if (!is_array($q) || array_is_list($q))
				{
				$items[] = $base + ['text' => '', 'reason' => 'it is not a question: each holds "question", "options" and "correct"'];
				continue;
				}

			if (!is_string($q['question'] ?? null))
				{
				$items[] = $base + ['text' => '', 'reason' => 'it has no "question" text'];
				continue;
				}

			$text1 = QuestionText::squash($q['question']);
			$opts  = $q['options'] ?? null;

			if (!is_array($opts) || !array_is_list($opts))
				{
				$items[] = $base + ['text' => $text1, 'reason' => 'it has no "options" list'];
				continue;
				}

			$choices = [];
			$bad     = 0;

			foreach ($opts as $k => $o)
				{
				if (!is_string($o) && !is_int($o) && !is_float($o))
					{
					$bad = $k + 1;
					break;
					}

				$choices[] = ['text' => QuestionText::squash((string) $o), 'right' => false];
				}

			if ($bad > 0)
				{
				$items[] = $base + ['text' => $text1, 'reason' => 'option ' . $bad . ' is not text'];
				continue;
				}

			$right = $q['correct'] ?? null;

			if (!is_int($right))
				{
				$items[] = $base + ['text' => $text1, 'reason' => 'its "correct" is not a whole number (the right option, counting from 0)'];
				continue;
				}

			if ($right < 0 || $right >= count($choices))
				{
				$items[] = $base + ['text' => $text1, 'reason' => 'its "correct" is ' . $right . ', but its options count from 0 to '
					. max(0, count($choices) - 1)];
				continue;
				}

			$choices[$right]['right'] = true;
			$items[] = $base + ['text' => $text1, 'choices' => $choices, 'drawn' => false, 'feedback' => false];
			}

		return [
			'format' => 'json',
			'title'  => is_string($data['title'] ?? null) ? QuestionText::squash($data['title']) : '',
			'items'  => $items,
			];
		}
	}
