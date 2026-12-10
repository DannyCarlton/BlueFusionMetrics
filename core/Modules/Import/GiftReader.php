<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Import;

/**
 * Moodle GIFT (M2 Part 6 step 6b; P6-Q3 A, Q4 A and the "Done either way").
 *
 *   // a comment                    a line starting // (after spaces) is skipped
 *   $CATEGORY: $course$/top/Unit 1  the questions after it are in "Unit 1"
 *   ::Title::[html]Question text {=right ~wrong ~wrong ~wrong}
 *
 * Questions are separated by blank lines. The title is dropped; a format mark
 * ([html], [moodle], [plain], [markdown]) after it says how the text is
 * written. Escapes \~ \= \# \{ \} \: are the letters themselves, \n a line
 * break. Text before and after the answers is the "missing word" form: the
 * question reads with "_____" where the answers were.
 *
 * Only multiple choice comes in: "=" marks the right choice, "~" a wrong one;
 * "~%100%" is right too, "~%-50%" and "~%0%" wrong, any other weight a part
 * mark (refused). Refused by kind, each by its line: true/false {T}, short
 * answer (only "=" answers), matching ("=a -> b"), numbers {#...}, essays {}.
 * Text with no answers at all is a description: skipped and counted. Feedback
 * (#... after a choice, #### for the question) is dropped and counted. Text
 * in [html] or [moodle] (Moodle's default) is made plain (QuestionText::
 * plain); [plain] and [markdown] text is kept as written, spaces made one.
 * A picture anywhere in a question refuses it.
 */
final class GiftReader
	{
	/** @return array{format:string, title:string, items:list<array<string,mixed>>} */
	public static function read(string $text): array
		{
		$items    = [];
		$category = '';
		$block    = [];
		$start    = 0;

		$flush = static function () use (&$block, &$start, &$items, &$category): void
			{
			while ($block !== [] && preg_match('/\A\s*\$CATEGORY:(.*)\z/i', $block[0], $m) === 1)
				{
				$category = QuestionText::category($m[1]);
				array_shift($block);
				$start++;
				}

			if ($block !== [])
				{
				$items[] = self::question(implode("\n", $block), $start, $category);
				}

			$block = [];
			};

		foreach (explode("\n", $text) as $i => $raw)
			{
			if (str_starts_with(ltrim($raw), '//'))
				{
				continue;
				}

			if (trim($raw) === '')
				{
				$flush();
				continue;
				}

			if ($block === [])
				{
				$start = $i + 1;
				}

			$block[] = $raw;
			}

		$flush();

		return ['format' => 'gift', 'title' => '', 'items' => $items];
		}

	/** @return array<string,mixed> */
	private static function question(string $text, int $line, string $category): array
		{
		$base = ['line' => $line, 'where' => 'line ' . $line, 'category' => $category];
		$s    = ltrim($text);

		if (str_starts_with($s, '::'))
			{
			$end = self::find($s, '::', 2);

			if ($end === null)
				{
				return $base + ['text' => '', 'reason' => 'its title has no closing ::'];
				}

			$s = substr($s, $end + 2);
			}

		$format = 'moodle';

		if (preg_match('/\A\s*\[(html|moodle|plain|markdown)\]/i', $s, $m) === 1)
			{
			$format = strtolower($m[1]);
			$s      = substr($s, strlen($m[0]));
			}

		$open = self::find($s, '{', 0);

		if ($open === null)
			{
			return $base + ['text' => self::clean($s, $format), 'skipped' => 'a description (text with no answers)'];
			}

		$close = self::find($s, '}', $open + 1);

		if ($close === null)
			{
			return $base + ['text' => self::clean(substr($s, 0, $open), $format), 'reason' => 'its answers have no closing }'];
			}

		$before  = substr($s, 0, $open);
		$answers = substr($s, $open + 1, $close - $open - 1);
		$after   = substr($s, $close + 1);
		$shown   = trim($after) !== '' ? $before . '_____' . $after : $before;
		$qtext   = self::clean($shown, $format);
		$base   += ['text' => $qtext];

		if (self::find($after, '{', 0) !== null)
			{
			return $base + ['reason' => 'it has more than one set of answers { }'];
			}

		if (self::picture($shown, $format) || self::picture($answers, $format))
			{
			return $base + ['reason' => 'it has a picture'];
			}

		$a = trim($answers);

		if ($a === '')
			{
			return $base + ['reason' => 'it is an essay question'];
			}

		if ($a[0] === '#')
			{
			return $base + ['reason' => 'it is a number question'];
			}

		if (preg_match('/\A(?:T|TRUE|F|FALSE)\s*(?:#|\z)/i', $a) === 1)
			{
			return $base + ['reason' => 'it is a true/false question'];
			}

		$feedback = false;
		$general  = self::find($a, '####', 0);

		if ($general !== null)
			{
			$feedback = trim(substr($a, $general + 4)) !== '';
			$a        = substr($a, 0, $general);
			}

		$marks = [];

		for ($i = 0, $n = strlen($a); $i < $n; $i++)
			{
			if (($a[$i] === '=' || $a[$i] === '~') && !self::escaped($a, $i))
				{
				$marks[] = $i;
				}
			}

		if ($marks === [] || trim(substr($a, 0, $marks[0])) !== '')
			{
			return $base + ['reason' => 'its answers do not start with = (right) or ~ (wrong)'];
			}

		$choices = [];
		$tilde   = false;

		foreach ($marks as $k => $at)
			{
			$mark = $a[$at];
			$body = substr($a, $at + 1, ($marks[$k + 1] ?? strlen($a)) - $at - 1);
			$tilde = $tilde || $mark === '~';

			if ($mark === '=' && self::find($body, '->', 0) !== null)
				{
				return $base + ['reason' => 'it is a matching question'];
				}

			$weight = null;

			if (preg_match('/\A\s*%(-?\d+(?:\.\d+)?)%/', $body, $w) === 1)
				{
				$weight = (float) $w[1];
				$body   = substr($body, strlen($w[0]));
				}

			$hash = self::find($body, '#', 0);

			if ($hash !== null)
				{
				$feedback = $feedback || trim(substr($body, $hash + 1)) !== '';
				$body     = substr($body, 0, $hash);
				}

			if ($weight !== null && $weight > 0 && $weight !== 100.0)
				{
				return $base + ['reason' => 'choice ' . ($k + 1) . ' is worth ' . self::percent($weight) . ' (part marks)'];
				}

			$right     = $weight === null ? $mark === '=' : $weight === 100.0;
			$choices[] = ['text' => self::clean($body, $format), 'right' => $right];
			}

		if (!$tilde)
			{
			return $base + ['reason' => 'it is a short-answer question (its answers are typed, not chosen)'];
			}

		return $base + ['choices' => $choices, 'drawn' => false, 'feedback' => $feedback];
		}

	/** The first unescaped $needle at or after $from, or null. */
	private static function find(string $s, string $needle, int $from): ?int
		{
		while (($p = strpos($s, $needle, $from)) !== false)
			{
			if (!self::escaped($s, $p))
				{
				return $p;
				}

			$from = $p + 1;
			}

		return null;
		}

	/** Whether the letter at $i follows an odd run of backslashes. */
	private static function escaped(string $s, int $i): bool
		{
		$n = 0;

		while ($i - $n - 1 >= 0 && $s[$i - $n - 1] === '\\')
			{
			$n++;
			}

		return $n % 2 === 1;
		}

	private static function picture(string $s, string $format): bool
		{
		return $format === 'plain' ? false : QuestionText::picture($s);
		}

	/** GIFT's escapes undone, then the text plain by its format. */
	private static function clean(string $s, string $format): string
		{
		$s = (string) preg_replace_callback('/\\\\([~=#{}:n\\\\])/', static fn (array $m): string => $m[1] === 'n' ? "\n" : $m[1], $s);

		return $format === 'html' || $format === 'moodle' ? QuestionText::plain($s) : QuestionText::squash($s);
		}

	private static function percent(float $w): string
		{
		return rtrim(rtrim(number_format($w, 5, '.', ''), '0'), '.') . '%';
		}
	}
