<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Verbs;

/**
 * The R1-R4 writing checks (M2 Part 5 step 5b; M2-Q10 A, LMS L13 A), core's
 * port of SystematicTheology.us tools/audit-quiz.py as it stood on 2026-11-19.
 * The patterns, word lists and limits below are copied from that file word
 * for word; M2-P5-QUESTIONS-PROPOSED.md's "Step 5a" says what each rule tests.
 * Change them only together with the Python, or the two stop agreeing.
 *
 *   R1 length       the right choice has more words than every wrong one;
 *                   over 25% fails; tied for longest over 30% warns only
 *   R2 hedge        the right choice has more hedges than the wrong ones'
 *                   average AND fewer absolutes than their average; over 25%
 *   R3 stem         a content word of the question is in the right choice
 *                   and in no wrong one; over 30%
 *   R4 specificity  the right choice has more capitalized words (not at a
 *                   sentence's start) plus digit runs than every wrong one;
 *                   over 30%
 *
 * Every limit is "more than". Also, as the Python prints them: a question
 * whose longest choice is over 2.5 times its shortest in characters, and the
 * average words of right and wrong choices.
 *
 * Danny's answers (P5-Q1 to Q3, all A, 2026-11-19 09:42):
 *   Q1  a question with fewer than two choices, or not exactly one right one,
 *       is listed apart and left out of every rule and of the count the rates
 *       are taken over (the Python skips it but counts it)
 *   Q2  words are the Python's: the letters A to Z only; html() says so
 *   Q3  verdicts from the first question; under 10 checkable questions
 *       html() adds a line saying a single tell moves a rate a lot
 *
 * WHERE THE PYTHON'S MEANING NEEDS CARE IN PHP
 *   - the word and capital patterns run without /u, so [A-Za-z] matches the
 *     ASCII letters only and an accented letter (two or more bytes) ends a
 *     word, exactly as Python's str patterns do
 *   - lengths for the ratio are characters (mb_strlen), as Python's len()
 *   - digits and the space after a sentence's end use (*UCP) under /u, as
 *     Python's \d and \s match any Unicode digit and space; on text that is
 *     not UTF-8 they fall back to ASCII
 *   - offsets from both patterns are bytes, so they compare with each other
 *   - every number shown is printed by fixed(), Python's rounding (half to
 *     even on the double), not by number_format() or round()
 * Checked 2026-11-19 against the Python on 20,000 random questions (accents,
 * no-break spaces, other scripts' digits, abbreviations, ties) and on all 71
 * SystematicTheology.us quiz files (devstatus/scripts/m2p5b-compare.php):
 * no difference.
 *
 * Nothing here reads the database: check() takes the questions in the quiz's
 * order, html() draws the result. ModulePoints reads the rows.
 */
final class QuizCheck
	{
	/** The part's name: `{part quiz_check}`. */
	public const NAME = 'quiz_check';

	public const FAIL_STRICT_LONGEST_RATE = 0.25;
	public const WARN_TIED_LONGEST_RATE   = 0.30;
	public const FAIL_HEDGE_TELL_RATE     = 0.25;
	public const FAIL_STEM_TELL_RATE      = 0.30;
	public const FAIL_SPEC_TELL_RATE      = 0.30;
	public const WARN_OPTION_RATIO        = 2.5;

	/** Under this many checkable questions html() adds P5-Q3's line. */
	public const FEW = 10;

	public const HEDGES = ['usually', 'often', 'generally', 'typically', 'may', 'might', 'can', 'could', 'tend', 'tends', 'tended',
		'sometimes', 'primarily', 'largely', 'mostly', 'partly', 'partially', 'somewhat', 'normally', 'perhaps', 'rather', 'relatively',
		'frequently', 'occasionally'];

	public const ABSOLUTES = ['always', 'never', 'all', 'none', 'every', 'everyone', 'everything', 'nothing', 'exclusively', 'only',
		'totally', 'entirely', 'wholly', 'solely', 'purely', 'completely', 'utterly', 'absolutely', 'must', 'cannot', 'impossible',
		'invariably', 'uniformly'];

	public const STOPWORDS = ['a', 'an', 'the', 'and', 'or', 'but', 'of', 'in', 'on', 'at', 'to', 'for', 'with', 'by', 'from', 'as', 'is',
		'are', 'was', 'were', 'be', 'been', 'being', 'have', 'has', 'had', 'do', 'does', 'did', 'will', 'would', 'should', 'could', 'may',
		'might', 'can', 'this', 'that', 'these', 'those', 'it', 'its', 'his', 'her', 'their', 'our', 'your', 'what', 'which', 'who', 'whom',
		'whose', 'how', 'why', 'when', 'where', 'if', 'then', 'than', 'so', 'such', 'not', 'no', 'all', 'any', 'some', 'each', 'every',
		'both', 'either', 'neither', 'one', 'two', 'three', 'into', 'upon', 'between', 'through', 'about', 'above', 'below', 'they', 'them',
		'he', 'she', 'him', 'we', 'us', 'i', 'me', 'my', 'you', 'yours', 'ours', 'theirs', 'himself', 'herself', 'themselves', 'itself',
		'ourselves', 'yourselves'];

	/** The rules in the order they are shown: key => [code, the plain name, the limit]. */
	public const RULES = [
		'length'      => ['R1', 'The right answer is the longest', self::FAIL_STRICT_LONGEST_RATE],
		'hedge'       => ['R2', 'The right answer hedges while the wrong ones are absolute', self::FAIL_HEDGE_TELL_RATE],
		'stem'        => ['R3', 'The right answer repeats the question\'s words', self::FAIL_STEM_TELL_RATE],
		'specificity' => ['R4', 'The right answer has more names or numbers', self::FAIL_SPEC_TELL_RATE],
	];

	private const WORD  = '/[A-Za-z]+(?:[-\'][A-Za-z]+)*/';
	private const CAP   = '/[A-Z][a-z]+(?:[-\'][A-Za-z]+)*/';

	/** @var array<string,true>|null */
	private static ?array $hedges = null;

	/** @var array<string,true>|null */
	private static ?array $absolutes = null;

	/** @var array<string,true>|null */
	private static ?array $stop = null;

	/**
	 * Checks a quiz.
	 *
	 * @param list<array{title:string,choices:list<array{text:string,correct:bool}>}> $questions in the quiz's order
	 * @return array{
	 *   all:int, n:int,
	 *   unreadable:list<array{number:int,title:string,why:string}>,
	 *   tells:array<string,list<array{number:int,title:string}>>,
	 *   rates:array<string,float>, fails:list<string>,
	 *   strict:int, tied:int, shorter:int, rate_tied:float, warn_tied:bool,
	 *   ratios:list<array{number:int,title:string,ratio:float}>,
	 *   avg_right:float, avg_wrong:float
	 * }
	 */
	public static function check(array $questions): array
		{
		$out = ['all' => count($questions), 'n' => 0, 'unreadable' => [], 'tells' => ['length' => [], 'hedge' => [], 'stem' => [],
			'specificity' => []], 'rates' => [], 'fails' => [], 'strict' => 0, 'tied' => 0, 'shorter' => 0, 'rate_tied' => 0.0,
			'warn_tied' => false, 'ratios' => [], 'avg_right' => 0.0, 'avg_wrong' => 0.0];
		$rightWords = 0;
		$wrongWords = 0;
		$wrongN     = 0;

		foreach (array_values($questions) as $i => $q)
			{
			$number  = $i + 1;
			$title   = (string) ($q['title'] ?? '');
			$choices = array_values($q['choices'] ?? []);
			$rights  = array_keys(array_filter($choices, static fn (array $c): bool => (bool) ($c['correct'] ?? false)));

			if (count($choices) < 2)
				{
				$out['unreadable'][] = ['number' => $number, 'title' => $title, 'why' => count($choices) === 0 ? 'no choices'
					: 'only one choice'];
				continue;
				}

			if (count($rights) !== 1)
				{
				$out['unreadable'][] = ['number' => $number, 'title' => $title, 'why' => $rights === [] ? 'no right choice'
					: count($rights) . ' right choices'];
				continue;
				}

			$texts = array_map(static fn (array $c): string => (string) ($c['text'] ?? ''), $choices);
			$r     = self::question($title, $texts, $rights[0]);
			$at    = ['number' => $number, 'title' => $title];
			$out['n']++;
			$out[$r['length']]++;

			foreach (['hedge', 'stem', 'specificity'] as $rule)
				{
				if ($r[$rule])
					{
					$out['tells'][$rule][] = $at;
					}
				}

			if ($r['length'] === 'strict')
				{
				$out['tells']['length'][] = $at;
				}

			if ($r['ratio'] > self::WARN_OPTION_RATIO)
				{
				$out['ratios'][] = $at + ['ratio' => $r['ratio']];
				}

			foreach ($r['words'] as $j => $w)
				{
				if ($j === $rights[0])
					{
					$rightWords += $w;
					}
				else
					{
					$wrongWords += $w;
					$wrongN++;
					}
				}
			}

		$n = $out['n'];

		if ($n === 0)
			{
			return $out;
			}

		foreach (self::RULES as $rule => [, , $limit])
			{
			$out['rates'][$rule] = count($out['tells'][$rule]) / $n;

			if ($out['rates'][$rule] > $limit)
				{
				$out['fails'][] = $rule;
				}
			}

		$out['rate_tied'] = $out['tied'] / $n;
		$out['warn_tied'] = $out['rate_tied'] > self::WARN_TIED_LONGEST_RATE;
		$out['avg_right'] = $rightWords / $n;
		$out['avg_wrong'] = $wrongN > 0 ? $wrongWords / $wrongN : 0.0;

		return $out;
		}

	/**
	 * One question with exactly one right choice (audit-quiz.py's eval_question()).
	 *
	 * @param list<string> $choices
	 * @return array{length:string,hedge:bool,stem:bool,specificity:bool,ratio:float,words:list<int>}
	 */
	public static function question(string $stem, array $choices, int $right): array
		{
		self::lists();
		$words = array_map(static fn (string $c): int => count(self::tokens($c)), $choices);
		$max   = max($words);
		$ties  = count(array_filter($words, static fn (int $w): bool => $w === $max));
		$wrong = array_values(array_diff_key($choices, [$right => true]));

		// R1
		$length = $words[$right] < $max ? 'shorter' : ($ties > 1 ? 'tied' : 'strict');

		// R2
		$hedgeR = self::countIn($choices[$right], self::$hedges);
		$absolR = self::countIn($choices[$right], self::$absolutes);
		$hedgeW = array_sum(array_map(static fn (string $c): int => self::countIn($c, self::$hedges), $wrong)) / count($wrong);
		$absolW = array_sum(array_map(static fn (string $c): int => self::countIn($c, self::$absolutes), $wrong)) / count($wrong);
		$hedge  = $hedgeR > $hedgeW && $absolR < $absolW;

		// R3
		$stemSet  = self::contentWords($stem);
		$rightSet = self::contentWords($choices[$right]);
		$union    = [];

		foreach ($wrong as $c)
			{
			$union += self::contentWords($c);
			}

		$unique = array_diff_key(array_intersect_key($stemSet, $rightSet), $union);

		// R4
		$specR = self::specificity($choices[$right]);
		$specW = max(array_map(static fn (string $c): int => self::specificity($c), $wrong));

		// The length ratio, in characters.
		$chars = array_map(static fn (string $c): int => mb_strlen($c, 'UTF-8'), $choices);
		$ratio = min($chars) > 0 ? max($chars) / min($chars) : 0.0;

		return ['length' => $length, 'hedge' => $hedge, 'stem' => $unique !== [], 'specificity' => $specR > $specW,
			'ratio' => (float) $ratio, 'words' => $words];
		}

	/**
	 * The words of a text as the Python finds them.
	 *
	 * @return list<string>
	 */
	public static function tokens(string $text): array
		{
		preg_match_all(self::WORD, $text, $m);

		return $m[0];
		}

	/**
	 * Capitalized words not at the text's start or just after a sentence's
	 * end, plus runs of digits (audit-quiz.py's specificity()).
	 */
	public static function specificity(string $text): int
		{
		$utf     = preg_match('//u', $text) === 1;
		$initial = [0 => true];

		if (preg_match_all($utf ? '/(*UCP)[.!?]\s+/u' : '/[.!?]\s+/', $text, $m, PREG_OFFSET_CAPTURE) > 0)
			{
			foreach ($m[0] as [$s, $at])
				{
				$initial[$at + strlen($s)] = true;
				}
			}

		$caps = 0;

		if (preg_match_all(self::CAP, $text, $m, PREG_OFFSET_CAPTURE) > 0)
			{
			foreach ($m[0] as [, $at])
				{
				if (!isset($initial[$at]))
					{
					$caps++;
					}
				}
			}

		return $caps + (int) preg_match_all($utf ? '/(*UCP)\d+/u' : '/\d+/', $text);
		}

	/**
	 * Python's format(x, '.Nf'): the double rounded half to even at $places.
	 * The double's exact decimal is read to 40 places first, so a value just
	 * under a half stays under, as in Python (23.95 is 23.9499... and prints
	 * 23.9; PHP's number_format() and round() print 24.0); a negative value
	 * keeps its sign ("-0").
	 */
	public static function fixed(float $x, int $places): string
		{
		[$whole, $frac] = explode('.', sprintf('%.40F', abs($x)));
		$keep = $whole . substr($frac, 0, $places);
		$rest = substr($frac, $places);
		$last = (int) substr($keep, -1);
		$up   = $rest[0] > '5' || ($rest[0] === '5' && (rtrim(substr($rest, 1), '0') !== '' || $last % 2 === 1));

		if ($up)
			{
			$digits = str_split($keep);

			for ($i = count($digits) - 1; $i >= 0; $i--)
				{
				if ($digits[$i] !== '9')
					{
					$digits[$i] = (string) ((int) $digits[$i] + 1);
					break;
					}

				$digits[$i] = '0';
				}

			$keep = ($i < 0 ? '1' : '') . implode('', $digits);
			}

		$int = ltrim(substr($keep, 0, strlen($keep) - $places), '0');
		$out = ($int === '' ? '0' : $int) . ($places > 0 ? '.' . substr($keep, -$places) : '');

		return ($x < 0 ? '-' : '') . $out;
		}

	/** A rate as Python prints f"{rate*100:.0f}". */
	public static function pct(float $rate): string
		{
		return self::fixed($rate * 100, 0);
		}

	/** The result drawn for a quiz's teacher page. */
	public static function html(array $r): string
		{
		$e   = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$q   = static fn (array $at): string => 'question ' . $at['number'] . ' (' . $e($at['title']) . ')';
		$n   = $r['n'];
		$out = '<section class="quiz-check">' . "\n" . '<h3>Writing checks</h3>' . "\n";

		if ($r['unreadable'] !== [])
			{
			$out .= '<p class="quiz-check-unreadable">Not checked, each needing two or more choices and exactly one right:</p>' . "\n<ul>\n";

			foreach ($r['unreadable'] as $u)
				{
				$out .= '<li>' . ucfirst($q($u)) . ': ' . $e($u['why']) . '</li>' . "\n";
				}

			$out .= "</ul>\n";
			}

		if ($n === 0)
			{
			$out .= '<p class="quiz-check-none">No questions that can be checked yet.</p>' . "\n";
			}
		else
			{
			if ($n < self::FEW)
				{
				$out .= '<p class="quiz-check-few">With fewer than ' . self::FEW . ' questions a single tell moves a rate a lot; read the'
					. ' questions listed.</p>' . "\n";
				}

			$out .= '<p class="quiz-check-verdict">' . ($r['fails'] === [] ? 'Every rule is within its limit.'
				: count($r['fails']) . ' of 4 rules over the limit.') . ' Out of ' . $n . ' question' . ($n === 1 ? '' : 's')
				. ' that can be checked.</p>' . "\n<ul class=\"quiz-check-rules\">\n";

			foreach (self::RULES as $rule => [$code, $says, $limit])
				{
				$k    = count($r['tells'][$rule]);
				$over = in_array($rule, $r['fails'], true);
				$out .= '<li class="' . ($over ? 'quiz-check-over' : 'quiz-check-ok') . '"><strong>' . $code . ' ' . ($over ? 'over the limit'
					: 'within the limit') . ':</strong> ' . $e($says) . ': ' . $k . ' of ' . $n . ' (' . self::pct($r['rates'][$rule])
					. '%; the limit is ' . self::pct($limit) . '%).';

				if ($k > 0)
					{
					$out .= ' ' . ucfirst(implode(', ', array_map($q, $r['tells'][$rule]))) . '.';
					}

				if ($rule === 'length')
					{
					$out .= ' Tied for longest: ' . $r['tied'] . ' of ' . $n . ' (' . self::pct($r['rate_tied']) . '%'
						. ($r['warn_tied'] ? ', over ' . self::pct(self::WARN_TIED_LONGEST_RATE) . '%: a warning only' : '') . ').';
					}

				$out .= "</li>\n";
				}

			$out .= "</ul>\n";
			$delta = $r['avg_wrong'] > 0 ? ($r['avg_right'] - $r['avg_wrong']) / $r['avg_wrong'] : 0.0;
			$out  .= '<p class="quiz-check-words">Average words: right answers ' . self::fixed($r['avg_right'], 1) . ', wrong answers '
				. self::fixed($r['avg_wrong'], 1) . ' (' . ($delta >= 0 ? '+' : '') . self::pct($delta) . '%).</p>' . "\n";

			if ($r['ratios'] !== [])
				{
				$out .= '<p class="quiz-check-ratios">Longest choice over ' . self::WARN_OPTION_RATIO . ' times the shortest:</p>' . "\n<ul>\n";

				foreach ($r['ratios'] as $at)
					{
					$out .= '<li>' . ucfirst($q($at)) . ': ' . self::fixed($at['ratio'], 2) . ' times</li>' . "\n";
					}

				$out .= "</ul>\n";
				}
			}

		return $out . '<p class="quiz-check-note">These checks are for English; a letter with an accent splits a word.</p>' . "\n"
			. "</section>\n";
		}

	/** @param array<string,true> $lex */
	private static function countIn(string $text, array $lex): int
		{
		$n = 0;

		foreach (self::tokens($text) as $t)
			{
			if (isset($lex[strtolower($t)]))
				{
				$n++;
				}
			}

		return $n;
		}

	/** @return array<string,true> */
	private static function contentWords(string $text): array
		{
		self::lists();
		$out = [];

		foreach (self::tokens($text) as $t)
			{
			$l = strtolower($t);

			if (!isset(self::$stop[$l]) && strlen($t) > 2)
				{
				$out[$l] = true;
				}
			}

		return $out;
		}

	private static function lists(): void
		{
		if (self::$stop === null)
			{
			self::$hedges    = array_fill_keys(self::HEDGES, true);
			self::$absolutes = array_fill_keys(self::ABSOLUTES, true);
			self::$stop      = array_fill_keys(self::STOPWORDS, true);
			}
		}
	}
