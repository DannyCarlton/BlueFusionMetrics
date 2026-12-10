<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Import;

/**
 * What QuestionReader read from one file (M2 Part 6 step 6b): what the
 * review (step 6c) shows and the save takes. Kept as JSON beside the upload
 * between the two (toArray, fromArray), so the drawn wrong choices of a
 * QuizJS pair list are the ones shown and saved.
 *
 *   $questions  in the file's order, each with exactly four choices and one
 *               right: line, where ("line 12", or "question 3 (line 14)" in
 *               JSON), category ('' for none), text, choices (text, right),
 *               drawn (its wrong choices drawn from other lines' answers),
 *               feedback (it had feedback, not kept)
 *   $refused    line, where, category, text (what could be read, maybe ''),
 *               reason in plain words ("6 choices; a question needs
 *               exactly four")
 *   $skipped    line, where, category, text, skipped (what it was:
 *               "a description (text with no answers)")
 */
final class ReadQuestions
	{
	/** format => how the review names it. */
	public const FORMATS = [
		'json'   => 'your quiz JSON',
		'csv'    => 'a CSV of questions',
		'quizjs' => 'a QuizJS pair list',
		'gift'   => 'Moodle GIFT',
		'xml'    => 'Moodle XML',
		];

	/**
	 * @param list<array{line:int, where:string, category:string, text:string, choices:list<array{text:string,right:bool}>, drawn:bool, feedback:bool}> $questions
	 * @param list<array{line:int, where:string, category:string, text:string, reason:string}> $refused
	 * @param list<array{line:int, where:string, category:string, text:string, skipped:string}> $skipped
	 */
	public function __construct(
		public readonly string $format,
		public readonly string $title,
		public readonly array $questions,
		public readonly array $refused,
		public readonly array $skipped,
	)
		{
		}

	public function formatName(): string
		{
		return self::FORMATS[$this->format] ?? $this->format;
		}

	/** How many questions that come in had feedback, which is not kept (P6-Q3 A). */
	public function feedback(): int
		{
		return count(array_filter($this->questions, static fn (array $q): bool => $q['feedback']));
		}

	/** Whether any wrong choice was drawn from other lines' answers (a QuizJS pair list). */
	public function drawn(): bool
		{
		return in_array(true, array_column($this->questions, 'drawn'), true);
		}

	/**
	 * The file's categories in the order they first appear, with how many
	 * questions each brings, refuses and skips. '' is "no category" (questions
	 * before the first, or a file without any).
	 *
	 * @return array<string, array{questions:int, refused:int, skipped:int}>
	 */
	public function categories(): array
		{
		$out = [];

		foreach (['questions' => $this->questions, 'refused' => $this->refused, 'skipped' => $this->skipped] as $key => $list)
			{
			foreach ($list as $one)
				{
				$out[$one['category']] ??= ['questions' => 0, 'refused' => 0, 'skipped' => 0, 'line' => $one['line']];
				$out[$one['category']][$key]++;
				$out[$one['category']]['line'] = min($out[$one['category']]['line'], $one['line']);
				}
			}

		uasort($out, static fn (array $a, array $b): int => $a['line'] <=> $b['line']);

		return array_map(static fn (array $c): array => ['questions' => $c['questions'], 'refused' => $c['refused'], 'skipped' => $c['skipped']],
			$out);
		}

	/**
	 * P6-Q5 A, before the review: more than $max questions come in and the
	 * file has no categories to choose among (a bank with several is held to
	 * $max on the review, by the ticked ones). The refusal, or null.
	 */
	public function overLimit(int $max): ?string
		{
		if (count($this->questions) <= $max || count($this->categories()) > 1)
			{
			return null;
			}

		return 'The file holds ' . count($this->questions) . ' questions that could come in; at most ' . $max . ' can be imported at once.'
			. ' Split the file and import each part.';
		}

	/** @return array<string,mixed> */
	public function toArray(): array
		{
		return ['format' => $this->format, 'title' => $this->title, 'questions' => $this->questions, 'refused' => $this->refused,
			'skipped' => $this->skipped];
		}

	/** @param array<string,mixed> $a what toArray() gave */
	public static function fromArray(array $a): self
		{
		return new self((string) ($a['format'] ?? ''), (string) ($a['title'] ?? ''), array_values((array) ($a['questions'] ?? [])),
			array_values((array) ($a['refused'] ?? [])), array_values((array) ($a['skipped'] ?? [])));
		}
	}
