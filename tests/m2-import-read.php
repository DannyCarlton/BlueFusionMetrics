<?php
declare(strict_types=1);

/**
 * M2 self-test, part 3, section IR (M2 Part 6 step 6b, P6-Q1 to Q5 A and the
 * "Done either way"): core's four question readers (core/Modules/Import/),
 * on a sample of each format written here, and on your real files where
 * L830 has them. No database, no module: QuestionReader alone. Check names
 * start IR.
 *
 *   JS  your quiz JSON: lines named "question N (line L)", the title kept,
 *       `correct` from 0, each refusal (3 options, out of range, the same
 *       choice twice), Unicode; all 71 SystematicTheology.us files with
 *       Learning's lengths (1,426 questions, none refused)
 *   CL  a CSV question list, comma, semicolon and tab: quoted cells with
 *       commas and line breaks (the line a question starts on), cells
 *       starting = + - @ kept exactly as written, a short line, the same
 *       choice twice, neither shape refused
 *   QJ  a QuizJS pair list: the question from the prompt, wrong choices drawn
 *       once from other lines' answers (fixed draws, then QuizJS's own
 *       StateCapitals.csv), fewer than four answers refused
 *   GF  Moodle GIFT: comments, two categories, titles, format marks, escapes,
 *       the missing-word form, weights, feedback counted, each other kind
 *       refused by line, a description skipped, pictures refused
 *   MX  Moodle XML: categories, HTML made plain, entities, feedback counted,
 *       each refusal, a description skipped; a DOCTYPE (external entity)
 *       refused, an undeclared entity refused, never read from disk; not
 *       <quiz>; broken XML by line; UTF-16 with encoding="UTF-16"
 *   EN  encodings: UTF-8 with a byte-order mark, UTF-16 LE and BE with one,
 *       UTF-16 without, an older 8-bit encoding, NUL bytes, an empty file
 *   SZ  limits: the size limit and its message, 5 MB by default, 200
 *       questions (a file without categories refused, a bank with several
 *       left to the review), Learning's field lengths
 *   FM  which reader a file goes to; the stored form read back the same
 *   ST  ImportStore in a folder of its own: kept under a random token, found
 *       only by its account and person within the hour, its bytes, removed,
 *       swept after the hour (and nothing else in the folder touched)
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "IR <passed> <failed>".
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Modules\Import\CsvQuizReader;
use Bfm\Core\Modules\Import\ImportRefused;
use Bfm\Core\Modules\Import\ImportStore;
use Bfm\Core\Modules\Import\QuestionReader;
use Bfm\Core\Modules\Import\ReadQuestions;

const IR_ST_QUIZZES = 'C:/home/systematictheology/systematictheology.us/public_html/data/quizzes/';
const IR_QUIZJS_CSV = 'C:/home/quizjs/quiz.js/StateCapitals.csv';

$pass = 0;
$fail = 0;

$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void
	{
	if ($ok)
		{
		$pass++;
		return;
		}

	$fail++;
	echo '  FAIL  IR ' . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
	};

/** The refusal's message, or '' when the file was read. */
$refusal = static function (\Closure $run): string
	{
	try
		{
		$run();

		return '';
		}
	catch (ImportRefused $e)
		{
		return $e->getMessage();
		}
	};

$learn  = new QuestionReader(QuestionReader::MAX_BYTES, [2, 500], [1, 500]);
$plain  = new QuestionReader();
$first  = new QuestionReader(QuestionReader::MAX_BYTES, null, null, static fn (int $max): int => 0);
$byLine = static function (ReadQuestions $r, string $list): array
	{
	$out = [];

	foreach ($r->{$list} as $one)
		{
		$out[$one['line']] = $one;
		}

	return $out;
	};
$texts   = static fn (array $q): array => array_column($q['choices'], 'text');
$rightOf = static function (array $q): string
	{
	foreach ($q['choices'] as $c)
		{
		if ($c['right'])
			{
			return $c['text'];
			}
		}

	return '';
	};
$dump = static fn (ReadQuestions $r): string => json_encode($r->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

try
	{
	// ============================================================== JS
	$json = <<<'JSON'
{
    "title": "Creeds & Councils",
    "part": 1,
    "questions": [
        {
            "question": "Which council met in 325?",
            "options": ["Nicaea", "Chalcedon", "Ephesus", "Trent"],
            "correct": 0
        },
        {
            "question": "Only three options here",
            "options": ["a", "b", "c"],
            "correct": 1
        },
        {
            "question": "Out of range",
            "options": ["a", "b", "c", "d"],
            "correct": 4
        },
        {
            "question": "Same twice",
            "options": ["Grace", "Faith", " grace ", "Works"],
            "correct": 1
        },
        {
            "question": "Ünïcode and \"quotes\"",
            "options": ["α", "β", "γ", "δ"],
            "correct": 3
        }
    ]
}
JSON;
	$r  = $learn->read($json, 'p1s1c1.json');
	$q  = $byLine($r, 'questions');
	$rf = $byLine($r, 'refused');
	$check('JS your quiz JSON: format json, its title kept for the review ("Creeds & Councils"), `part` ignored', $r->format === 'json'
		&& $r->formatName() === 'your quiz JSON' && $r->title === 'Creeds & Councils', $dump($r));
	$check('JS two questions come in, at their "question" lines (6 and 26), named "question N (line L)"', array_keys($q) === [6, 26]
		&& $q[6]['where'] === 'question 1 (line 6)' && $q[26]['where'] === 'question 5 (line 26)', $dump($r));
	$check('JS `correct` counts from 0: 0 is the first option, 3 the fourth', $rightOf($q[6]) === 'Nicaea' && $rightOf($q[26]) === 'δ'
		&& $texts($q[6]) === ['Nicaea', 'Chalcedon', 'Ephesus', 'Trent'], $dump($r));
	$check('JS Unicode and escaped quotes read as written', $q[26]['text'] === 'Ünïcode and "quotes"', $q[26]['text'] ?? '');
	$check('JS three options refused: "question 2 (line 11): 3 choices; a question needs exactly four"',
		($rf[11]['where'] ?? '') === 'question 2 (line 11)' && ($rf[11]['reason'] ?? '') === '3 choices; a question needs exactly four', $dump($r));
	$check('JS `correct` past the options refused, saying they count from 0 to 3',
		($rf[16]['reason'] ?? '') === 'its "correct" is 4, but its options count from 0 to 3', $dump($r));
	$check('JS the same choice twice (case and spaces aside) refused: "choices 1 and 3 are the same"',
		($rf[21]['reason'] ?? '') === 'choices 1 and 3 are the same' && ($rf[21]['text'] ?? '') === 'Same twice', $dump($r));
	$check('JS no categories, no feedback, nothing drawn', array_keys($r->categories()) === [''] && $r->feedback() === 0 && !$r->drawn());
	$check('JS not JSON refused in plain words', str_starts_with($refusal(static fn () => $plain->read('{"questions": [', 'q.json')),
		'The file could not be read as JSON ('));
	$check('JS JSON without "questions" refused', str_contains($refusal(static fn () => $plain->read('{"title": "x"}', 'q.json')),
		'The JSON has no "questions" list.'));
	$x = $plain->read('{"questions": [3, {"question": "No options"}, {"question": "Fine one", "options": ["a","b","c","d"], "correct": 2}]}',
		'q.json');
	$check('JS a question that is not an object, and one without options, refused by number (no lines when the "question" keys do not'
		. ' match the list); the third comes in', array_map(static fn (array $o): string => $o['where'] . ': ' . $o['reason'], $x->refused)
		=== ['question 1: it is not a question: each holds "question", "options" and "correct"', 'question 2: it has no "options" list']
		&& count($x->questions) === 1 && $x->questions[0]['where'] === 'question 3' && $rightOf($x->questions[0]) === 'c', $dump($x));

	if (is_dir(IR_ST_QUIZZES))
		{
		$files = glob(IR_ST_QUIZZES . 'p*.json') ?: [];
		$in    = 0;
		$out   = 0;
		$want  = 0;
		$long  = 0;

		foreach ($files as $f)
			{
			$raw   = (string) file_get_contents($f);
			$want += count((array) (json_decode($raw, true)['questions'] ?? []));
			$got   = $learn->read($raw, basename($f));
			$in   += count($got->questions);
			$out  += count($got->refused) + count($got->skipped);

			foreach ($got->questions as $one)
				{
				foreach ($one['choices'] as $c)
					{
					$long += mb_strlen($c['text'], 'UTF-8') > 200 ? 1 : 0;
					}
				}
			}

		$check('JS all 71 of your quiz files with Learning\'s lengths: 1,426 questions in, none refused, the 77 choices over 200'
			. ' characters among them', count($files) === 71 && $in === 1426 && $want === 1426 && $out === 0 && $long === 77,
			count($files) . ' files, ' . $in . ' in of ' . $want . ', ' . $out . ' refused or skipped, ' . $long . ' long');
		}
	else
		{
		// On L830 only (E2 Part 4): elsewhere said and skipped, not failed.
		echo '  SKIP  IR JS: SystematicTheology.us\'s quiz files are at ' . IR_ST_QUIZZES . " on L830 only\n";
		}

	// ============================================================== CL
	$csv = "question,right,wrong,wrong,wrong\n"
		. "Who wrote Romans?,Paul,Peter,John,James\n"
		. "\"Which, with a comma?\",\"Yes, this\",No,Maybe,Never\n"
		. "\n"
		. "\"A question\non two lines\",right,w1,w2,w3\n"
		. "Formula cells,=SUM(A1:A2),+1,-2,@cmd\n"
		. "Too few,a,b,c\n"
		. "Dupes,x,y,X,z\n";
	$r  = $plain->read($csv, 'questions.csv');
	$q  = $byLine($r, 'questions');
	$rf = $byLine($r, 'refused');
	$check('CL a comma question list: format csv, four questions at lines 2, 3, 5 and 7', $r->format === 'csv'
		&& $r->formatName() === 'a CSV of questions' && array_keys($q) === [2, 3, 5, 7], $dump($r));
	$check('CL the right choice is the second column, the three wrong ones after it', $texts($q[2]) === ['Paul', 'Peter', 'John', 'James']
		&& $q[2]['choices'][0]['right'] && !$q[2]['choices'][1]['right'] && $rightOf($q[2]) === 'Paul', $dump($r));
	$check('CL a quoted cell keeps its comma', $q[3]['text'] === 'Which, with a comma?' && $rightOf($q[3]) === 'Yes, this', $dump($r));
	$check('CL a quoted cell over two lines is one question, at the line it starts on, its line break a space',
		$q[5]['text'] === 'A question on two lines', $dump($r));
	$check('CL cells starting = + - @ are kept exactly as written text', $texts($q[7]) === ['=SUM(A1:A2)', '+1', '-2', '@cmd'], $dump($r));
	$check('CL a line of four columns refused: "line 8: 4 columns; a question line has 5: ..."',
		($rf[8]['where'] ?? '') === 'line 8' && ($rf[8]['reason'] ?? '') === '4 columns; a question line has 5: the question, the right choice'
		. ' and three wrong ones', $dump($r));
	$check('CL the same choice twice refused (line 9, choices 1 and 3)', ($rf[9]['reason'] ?? '') === 'choices 1 and 3 are the same', $dump($r));
	$r = $plain->read("question,right,wrong,wrong,wrong\nA bell\x07 rings?,a,b,c,d\nFine?,a,b\x1B[0m,c,d\n", 'cc.csv');
	$check('CL a control character refused, as a one-line field would (the question; choice 2)', array_map(static fn (array $x): string
		=> $x['reason'], $byLine($r, 'refused')) === [2 => 'the question holds a control character', 3 => 'choice 2 holds a control character'],
		$dump($r));

	$r = $plain->read("Question;Right;Wrong 1;Wrong 2;Wrong 3\nWhat is 1,5 + 1,5?;3;2,5;3,5;4\n", 'semi.csv');
	$check('CL semicolons (Excel in many countries), "Wrong 1" headings: commas inside cells are ordinary letters',
		count($r->questions) === 1 && $r->questions[0]['text'] === 'What is 1,5 + 1,5?' && $texts($r->questions[0]) === ['3', '2,5', '3,5', '4'],
		$dump($r));
	$r = $plain->read("question\tright\twrong\twrong\twrong\nTab, with a comma\tR\tA\tB\tC\n", 'tabs.tsv');
	$check('CL tabs', count($r->questions) === 1 && $r->questions[0]['text'] === 'Tab, with a comma' && $rightOf($r->questions[0]) === 'R',
		$dump($r));
	$check('CL a CSV of neither shape refused, naming both', str_contains($refusal(static fn () => $plain->read("a,b,c\n1,2,3\n", 'x.csv')),
		'A question list starts with a line naming five columns: question, right, wrong, wrong, wrong. A QuizJS pair list starts with'));

	// ============================================================== QJ
	$pairs = "What is the capital of...?,This is the capital of what state?\nState,Capital\nArizona,Phoenix\nArkansas,Little Rock\n"
		. "California,Sacramento\nColorado,Denver\nBad line\n";
	$r  = $first->read($pairs, 'StateCapitals.csv');
	$q  = $byLine($r, 'questions');
	$rf = $byLine($r, 'refused');
	$check('QJ a QuizJS pair list: format quizjs, four questions, the prompt and titles shown as its title', $r->format === 'quizjs'
		&& count($q) === 4 && $r->title === 'What is the capital of...? (State, Capital)', $dump($r));
	$check('QJ the question is the prompt with the first column in place of "..." ("What is the capital of Arizona?")',
		$q[3]['text'] === 'What is the capital of Arizona?' && $q[6]['text'] === 'What is the capital of Colorado?', $dump($r));
	$check('QJ the right choice is the second column; three wrong ones drawn from other lines\' answers (the draws given), marked drawn',
		$texts($q[3]) === ['Phoenix', 'Little Rock', 'Sacramento', 'Denver'] && $texts($q[4]) === ['Little Rock', 'Phoenix', 'Sacramento', 'Denver']
		&& $q[3]['drawn'] && $r->drawn(), $dump($r));
	$check('QJ a line of one column refused by line', ($rf[7]['reason'] ?? '') === '1 column; a pair line has 2', $dump($r));
	$check('QJ a prompt without "..." is followed by the line\'s text; "…" counts as "..."', CsvQuizReader::ask('Name the capital of', 'Utah')
		=== 'Name the capital of Utah' && CsvQuizReader::ask('Where is … found?', 'gold') === 'Where is gold found?');
	$check('QJ fewer than four different answers refused, saying how many',
		str_contains($refusal(static fn () => $plain->read("Capital of...?\nA,B\nx,1\ny,2\nz,1\n", 'p.csv')),
		'needs at least four different answers, to draw three wrong choices for each line; this one has 2.'));

	if (is_file(IR_QUIZJS_CSV))
		{
		$r     = $plain->read((string) file_get_contents(IR_QUIZJS_CSV), 'StateCapitals.csv');
		$all   = array_map(static fn (array $one): string => $one['choices'][0]['text'], $r->questions);
		$sound = true;

		foreach ($r->questions as $one)
			{
			$t = $texts($one);
			$sound = $sound && count(array_unique($t)) === 4 && $one['choices'][0]['right'] && $one['drawn']
				&& array_diff(array_slice($t, 1), $all) === [] && !in_array($t[0], array_slice($t, 1), true);
			}

		$check('QJ QuizJS\'s StateCapitals.csv: 48 questions, each with its capital right and three other capitals drawn, all different',
			count($r->questions) === 48 && $r->refused === [] && $sound && $r->questions[0]['text'] === 'What is the capital of Arizona?', $dump($r));
		}
	else
		{
		echo '  SKIP  IR QJ: QuizJS\'s StateCapitals.csv is at ' . IR_QUIZJS_CSV . " on L830 only\n";
		}

	// ============================================================== GF
	$gift = <<<'GIFT'
// A sample bank: comments, categories, titles, format marks, escapes.
$CATEGORY: $course$/top/Unit 1

::Q1::[html]What is <b>2 + 2</b> &amp; why?{
=Four#Right, it is 4.
~Three#No.
~Five
~Twenty-two
####Basic sums.}

::Q2::Escapes\: a \{brace\} and an equals \= sign {=a \= b ~a \~ b ~c \# d ~e}

Moodle costs {~lots of money =nothing ~a small amount ~a donation} to download.

::Weighted:: Pick the prime {~%100%Seven ~%-50%Eight ~%0%Nine ~Ten}

::Part:: Two halves {~%50%One ~%50%Two ~Three ~Four}

$CATEGORY: $course$/top/Unit 2

The sun rises in the east.{T}

Who's buried in Grant's tomb?{=Grant =Ulysses S. Grant}

Match these {=cat -> meow =dog -> woof =cow -> moo}

What is 2+2? {#4}

Write an essay. {}

This is only a description with no answers.

[html]Which picture? <img src="@@PLUGINFILE@@/a.png"> {=A ~B ~C ~D}

Only three {=x ~y ~z}

Two right {=x =y ~z ~w}

[plain]Keep <b>this</b> as typed {=one ~two ~three ~four}

[markdown]See ![map](map.png) {=N ~S ~E ~W}
GIFT;
	$r  = $plain->read($gift, 'bank.gift');
	$q  = $byLine($r, 'questions');
	$rf = $byLine($r, 'refused');
	$sk = $byLine($r, 'skipped');
	$check('GF Moodle GIFT: five questions come in, at lines 4, 11, 13, 15 and 39', $r->format === 'gift' && $r->formatName() === 'Moodle GIFT'
		&& array_keys($q) === [4, 11, 13, 15, 39], $dump($r));
	$check('GF [html]: tags removed, entities decoded, the title dropped, the answers over several lines',
		$q[4]['text'] === 'What is 2 + 2 & why?' && $texts($q[4]) === ['Four', 'Three', 'Five', 'Twenty-two'] && $rightOf($q[4]) === 'Four', $dump($r));
	$check('GF feedback after a choice (#) and for the question (####) dropped and counted (1 question)', $q[4]['feedback']
		&& !$q[11]['feedback'] && $r->feedback() === 1, $dump($r));
	$check('GF escapes \\: \\{ \\} \\= \\~ \\# read as the letters themselves',
		$q[11]['text'] === 'Escapes: a {brace} and an equals = sign' && $texts($q[11]) === ['a = b', 'a ~ b', 'c # d', 'e'], $dump($r));
	$check('GF the missing-word form reads with "_____" where the answers were', $q[13]['text'] === 'Moodle costs _____ to download.'
		&& $rightOf($q[13]) === 'nothing', $dump($r));
	$check('GF ~%100% is right; ~%-50% and ~%0% are wrong', $rightOf($q[15]) === 'Seven' && $texts($q[15]) === ['Seven', 'Eight', 'Nine', 'Ten'],
		$dump($r));
	$check('GF [plain] text kept as written, a tag included', $q[39]['text'] === 'Keep <b>this</b> as typed', $dump($r));
	$want = [
		17 => 'choice 1 is worth 50% (part marks)',
		21 => 'it is a true/false question',
		23 => 'it is a short-answer question (its answers are typed, not chosen)',
		25 => 'it is a matching question',
		27 => 'it is a number question',
		29 => 'it is an essay question',
		33 => 'it has a picture',
		35 => '3 choices; a question needs exactly four',
		37 => '2 choices are marked right; exactly one may be',
		41 => 'it has a picture',
		];
	$check('GF each other kind refused by its line and in plain words (part marks, true/false, short answer, matching, number, essay,'
		. ' two pictures, three choices, two right)', array_map(static fn (array $x): string => $x['reason'], $rf) === $want, $dump($r));
	$check('GF text with no answers is a description: skipped and counted, not refused', array_keys($sk) === [31]
		&& $sk[31]['skipped'] === 'a description (text with no answers)', $dump($r));
	$check('GF $CATEGORY kept with each question: "Unit 1" 4 in and 1 refused; "Unit 2" 1 in, 9 refused, 1 skipped; comments skipped',
		$r->categories() === ['Unit 1' => ['questions' => 4, 'refused' => 1, 'skipped' => 0], 'Unit 2' => ['questions' => 1, 'refused' => 9,
		'skipped' => 1]] && $q[4]['category'] === 'Unit 1' && $rf[21]['category'] === 'Unit 2', json_encode($r->categories()));

	// ============================================================== MX
	$xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<quiz>
  <question type="category">
    <category><text>$course$/top/Creeds</text></category>
  </question>
  <question type="multichoice">
    <name><text>Nicaea</text></name>
    <questiontext format="html"><text><![CDATA[<p>Which council met in <strong>325</strong>&nbsp;AD?</p>]]></text></questiontext>
    <generalfeedback format="html"><text></text></generalfeedback>
    <single>true</single>
    <answer fraction="100" format="html"><text>Nicaea</text><feedback format="html"><text>Yes.</text></feedback></answer>
    <answer fraction="0" format="html"><text>Chalcedon</text></answer>
    <answer fraction="-33.33333" format="html"><text>Ephesus</text></answer>
    <answer fraction="0" format="html"><text>Caf&#233; &amp; Trent</text></answer>
  </question>
  <question type="truefalse">
    <questiontext format="html"><text>The earth is flat.</text></questiontext>
  </question>
  <question type="description">
    <questiontext format="html"><text>Read this first.</text></questiontext>
  </question>
  <question type="multichoice">
    <questiontext format="html"><text><![CDATA[<p>Which shape?</p>]]></text><file name="s.png" path="/" encoding="base64">iVBORw0KGgo=</file></questiontext>
    <answer fraction="100"><text>A</text></answer><answer fraction="0"><text>B</text></answer><answer fraction="0"><text>C</text></answer><answer fraction="0"><text>D</text></answer>
  </question>
  <question type="category">
    <category><text>$course$/top/Councils</text></category>
  </question>
  <question type="multichoice">
    <questiontext format="plain_text"><text>Pick two of these</text></questiontext>
    <answer fraction="50"><text>A</text></answer><answer fraction="50"><text>B</text></answer><answer fraction="0"><text>C</text></answer><answer fraction="0"><text>D</text></answer>
  </question>
  <question type="multichoice">
    <questiontext format="plain_text"><text>Keep &lt;b&gt; as typed</text></questiontext>
    <answer fraction="100"><text>one</text></answer><answer fraction="0"><text>two</text></answer><answer fraction="0"><text>three</text></answer><answer fraction="0"><text>four</text></answer>
  </question>
  <question type="essay">
    <questiontext format="html"><text>Discuss.</text></questiontext>
  </question>
</quiz>
XML;
	$r  = $plain->read($xml, 'bank.xml');
	$q  = $byLine($r, 'questions');
	$rf = $byLine($r, 'refused');
	$sk = $byLine($r, 'skipped');
	$check('MX Moodle XML: two questions come in, at the lines of their <question> (6 and 33)', $r->format === 'xml'
		&& $r->formatName() === 'Moodle XML' && array_keys($q) === [6, 33], $dump($r));
	$check('MX HTML made plain (tags gone, a no-break space a space); entities and numbered characters decoded',
		$q[6]['text'] === 'Which council met in 325 AD?' && $texts($q[6]) === ['Nicaea', 'Chalcedon', 'Ephesus', 'Café & Trent'], $dump($r));
	$check('MX fraction 100 right, 0 and -33.33333 wrong', $rightOf($q[6]) === 'Nicaea' && $rightOf($q[33]) === 'one', $dump($r));
	$check('MX a choice\'s feedback counted; plain_text kept as written', $q[6]['feedback'] && !$q[33]['feedback'] && $r->feedback() === 1
		&& $q[33]['text'] === 'Keep <b> as typed', $dump($r));
	$check('MX refused by line: true/false, a picture (a <file>), part marks (fraction 50), an essay',
		array_map(static fn (array $x): string => $x['reason'], $rf) === [16 => 'it is a true/false question', 22 => 'it has a picture',
		29 => 'choice 1 is worth 50% (part marks)', 37 => 'it is an essay question'], $dump($r));
	$check('MX a description skipped and counted', array_keys($sk) === [19], $dump($r));
	$check('MX categories kept with each question ("Creeds", "Councils")', $r->categories() === ['Creeds' => ['questions' => 1, 'refused' => 2,
		'skipped' => 1], 'Councils' => ['questions' => 1, 'refused' => 2, 'skipped' => 0]], json_encode($r->categories()));

	$secret = 'C:/Windows/win.ini';
	$xxe    = "<?xml version=\"1.0\"?>\n<!DOCTYPE quiz [<!ENTITY xxe SYSTEM \"file:///" . $secret . "\">]>\n<quiz><question type=\"multichoice\">"
		. "<questiontext><text>&xxe;</text></questiontext></question></quiz>\n";
	$said   = $refusal(static fn () => $plain->read($xxe, 'evil.xml'));
	$check('MX a DOCTYPE (an external entity) refused before anything is parsed', str_starts_with($said, 'The XML file declares a DOCTYPE,'
		. ' which Moodle never writes, so it is not read.'), $said);
	$check('MX ... lower-case "<!doctype" and a billion-laughs file too',
		str_contains($refusal(static fn () => $plain->read("<!doctype quiz>\n<quiz/>", 'a.xml')), 'DOCTYPE')
		&& str_contains($refusal(static fn () => $plain->read("<?xml version=\"1.0\"?>\n<!DOCTYPE lolz [<!ENTITY lol \"lol\"><!ENTITY lol2 \"&lol;&lol;\">]>"
		. "<quiz>&lol2;</quiz>", 'b.xml')), 'DOCTYPE'));
	$said = $refusal(static fn () => $plain->read("<quiz>\n<question type=\"multichoice\"><questiontext><text>&xxe;</text></questiontext>"
		. "</question></quiz>", 'c.xml'));
	$check('MX an entity never declared is refused by line, not read from anywhere', str_starts_with($said, 'The XML could not be read: line 2,')
		&& str_contains($said, 'xxe'), $said);
	$check('MX not a Moodle file (<html>) refused', str_contains($refusal(static fn () => $plain->read('<html><body/></html>', 'x.xml')),
		'it starts with <html>, not <quiz>'));
	$check('MX broken XML refused with its line', str_starts_with($refusal(static fn () => $plain->read("<quiz>\n<question>\n</quiz>", 'x.xml')),
		'The XML could not be read: line 3,'));
	$utf16 = "\xFF\xFE" . mb_convert_encoding(str_replace('encoding="UTF-8"', 'encoding="UTF-16"', $xml), 'UTF-16LE', 'UTF-8');
	$r16   = $plain->read($utf16, 'bank16.xml');
	$check('MX the same bank as UTF-16 with its mark and encoding="UTF-16" reads the same', $dump($r16) === $dump($r), $dump($r16));

	// ============================================================== EN
	$small = '{"questions": [{"question": "Café?", "options": ["a", "b", "c", "d"], "correct": 0}]}';
	$same  = $dump($plain->read($small, 'q.json'));
	$check('EN UTF-8 with a byte-order mark reads the same as without', $dump($plain->read("\xEF\xBB\xBF" . $small, 'q.json')) === $same);
	$check('EN UTF-16 little-endian with its mark', $dump($plain->read("\xFF\xFE" . mb_convert_encoding($small, 'UTF-16LE', 'UTF-8'), 'q.json'))
		=== $same);
	$check('EN UTF-16 big-endian with its mark', $dump($plain->read("\xFE\xFF" . mb_convert_encoding($small, 'UTF-16BE', 'UTF-8'), 'q.json'))
		=== $same);
	$said = $refusal(static fn () => $plain->read(mb_convert_encoding($small, 'UTF-16LE', 'UTF-8'), 'q.json'));
	$check('EN UTF-16 without its mark refused (NUL bytes), saying how to save it', str_contains($said, 'NUL bytes')
		&& str_contains($said, 'a UTF-16 file needs its byte-order mark') && str_contains($said, '"CSV UTF-8"'), $said);
	$said = $refusal(static fn () => $plain->read("question,right,wrong,wrong,wrong\nCaf\xE9?,a,b,c,d\n", 'old.csv'));
	$check('EN an older 8-bit encoding (Windows-1252) refused: "in Excel: Save As, "CSV UTF-8""', str_starts_with($said,
		'The file is not UTF-8 text: it was probably saved in an older encoding. Save it as UTF-8 and try again (in Excel: Save As, "CSV UTF-8";'),
		$said);
	$check('EN half a UTF-16 letter refused', str_contains($refusal(static fn () => $plain->read("\xFF\xFEa", 'q.csv')), 'not whole UTF-16'));
	$check('EN an empty file, and one holding only a byte-order mark, refused', $refusal(static fn () => $plain->read('', 'q.csv'))
		=== 'The file is empty.' && $refusal(static fn () => $plain->read("\xEF\xBB\xBF \n", 'q.csv')) === 'The file is empty.');

	// ============================================================== SZ
	$check('SZ 5 MB a file by default (P6-Q5 A); 140 questions (200 lowered by step 6c\'s timing on L830)', QuestionReader::MAX_BYTES === 5242880
		&& QuestionReader::MAX_QUESTIONS === 140);
	$tiny = new QuestionReader(1024);
	$fits = str_pad($small, 1024, ' ');
	$check('SZ a file of exactly the limit is read; one byte more refused: "The file is larger than 1 KB, the most ..."',
		count($tiny->read($fits, 'q.json')->questions) === 1 && $refusal(static fn () => $tiny->read($fits . ' ', 'q.json'))
		=== 'The file is larger than 1 KB, the most that can be imported at once. Split it into smaller files.'
		&& QuestionReader::tooLarge(QuestionReader::MAX_BYTES) === 'The file is larger than 5 MB, the most that can be imported at once.'
		. ' Split it into smaller files.');
	$many = static function (int $n, string $category = ''): string
		{
		$out = '';

		for ($i = 1; $i <= $n; $i++)
			{
			$out .= ($category !== '' && $i === 1 ? '$CATEGORY: ' . $category . "\n\n" : '') . 'Question number ' . $i . ' {=right ~w1 ~w2 ~w3}' . "\n\n";
			}

		return $out;
		};
	$r = $plain->read($many(201), 'm.gift');
	$check('SZ 201 questions and no categories: refused before the review, "split the file"', count($r->questions) === 201
		&& $r->overLimit(200) === 'The file holds 201 questions that could come in; at most 200 can be imported at once. Split the file and'
		. ' import each part.', (string) $r->overLimit(200));
	$check('SZ 200 questions pass', $plain->read($many(200), 'm.gift')->overLimit(200) === null);
	$r = $plain->read($many(150, 'A') . $many(51, 'B'), 'm.gift');
	$check('SZ 201 questions in two categories go to the review, which holds the ticked ones to 200', count($r->questions) === 201
		&& $r->overLimit(200) === null && array_keys($r->categories()) === ['A', 'B']);
	$long = str_repeat('x', 501);
	$r    = $learn->read("question,right,wrong,wrong,wrong\n{$long},a,b,c,d\nQ,a,b,c,d\nFine?,a,{$long},c,d\nFine too?," . str_repeat('y', 267)
		. ",b,c,d\n", 'len.csv');
	$rf   = $byLine($r, 'refused');
	$check('SZ Learning\'s lengths: a question of 501 characters, one of 1, a choice of 501 refused; a choice of 267 comes in',
		array_map(static fn (array $x): string => $x['reason'], $rf) === [2 => 'the question is 501 characters; at most 500',
		3 => 'the question is 1 character; at least 2', 4 => 'choice 2 is 501 characters; at most 500'] && count($r->questions) === 1, $dump($r));

	// ============================================================== FM
	$check('FM which reader: "<" XML, .gift GIFT, "{" JSON (not for .csv), .csv and .tsv CSV, else GIFT when it looks like GIFT',
		QuestionReader::formatOf("\n <quiz/>", 'a.txt') === 'xml' && QuestionReader::formatOf('Q {=a ~b}', 'a.gift') === 'gift'
		&& QuestionReader::formatOf('{"questions": []}', 'a.txt') === 'json' && QuestionReader::formatOf('{"a": 1}', 'a.csv') === 'csv'
		&& QuestionReader::formatOf("x,y\n", 'a.json') === 'json' && QuestionReader::formatOf("::T:: Q? {=a ~b}\n", 'a.txt') === 'gift'
		&& QuestionReader::formatOf("\$CATEGORY: x\n", 'a.txt') === 'gift' && QuestionReader::formatOf("question,right\n", 'a.txt') === 'csv');
	// ============================================================== ST
	$dir   = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-ir-' . bin2hex(random_bytes(4));
	$store = new ImportStore($dir);
	$read  = $first->read($pairs, 'p.csv');
	$meta  = ['account' => 7, 'user' => 11, 'project' => 3, 'module' => 'learn', 'quiz' => 5, 'name' => 'p.csv'];
	$t0    = time();
	$token = $store->keep($pairs, $meta, $read, $t0);
	$rec   = $store->find($token, 7, 11, $t0);
	$check('ST kept under a random 32-letter token in its own folder (made for it), the bytes and the record side by side',
		preg_match('/\A[0-9a-f]{32}\z/', $token) === 1 && is_file($dir . DIRECTORY_SEPARATOR . $token . '.upload')
		&& is_file($dir . DIRECTORY_SEPARATOR . $token . '.json') && $store->bytes($token) === $pairs, $token);
	$check('ST the record: who and where, the name, size and SHA-256, when, and what was read (the drawn choices as shown)', is_array($rec)
		&& array_intersect_key($rec, $meta) === $meta && $rec['bytes'] === strlen($pairs) && $rec['sha256'] === hash('sha256', $pairs)
		&& $rec['kept_at'] === $t0 && $rec['token'] === $token && $dump(ReadQuestions::fromArray($rec['read'])) === $dump($read), json_encode($rec));
	$check('ST found by nobody else: another person, another account, a made-up token, a path', $store->find($token, 7, 12, $t0) === null
		&& $store->find($token, 8, 11, $t0) === null && $store->find(str_repeat('a', 32), 7, 11, $t0) === null
		&& $store->find('../' . $token, 7, 11, $t0) === null && $store->bytes('..\\x') === null);
	$check('ST found within the hour, not after it', $store->find($token, 7, 11, $t0 + ImportStore::MAX_AGE) !== null
		&& $store->find($token, 7, 11, $t0 + ImportStore::MAX_AGE + 1) === null);
	$other = $store->keep($pairs, $meta, $read, $t0);
	$store->remove($other);
	$check('ST removed: both files gone, the other kept', !is_file($dir . DIRECTORY_SEPARATOR . $other . '.upload')
		&& !is_file($dir . DIRECTORY_SEPARATOR . $other . '.json') && $store->find($token, 7, 11, $t0) !== null);
	file_put_contents($dir . DIRECTORY_SEPARATOR . 'keep-me.txt', 'not ours');
	$check('ST swept: nothing within the hour; both files after it; a file not named by a token left alone',
		$store->sweep($t0 + 10) === 0 && $store->sweep(time() + ImportStore::MAX_AGE + 5) === 2 && $store->find($token, 7, 11, $t0) === null
		&& is_file($dir . DIRECTORY_SEPARATOR . 'keep-me.txt'));
	@unlink($dir . DIRECTORY_SEPARATOR . 'keep-me.txt');
	@rmdir($dir);

	$r = $first->read($pairs, 'p.csv');
	$check('FM the stored form reads back the same (the drawn choices kept)', $dump(ReadQuestions::fromArray(json_decode(json_encode($r->toArray()),
		true))) === $dump($r));
	}
catch (\Throwable $e)
	{
	$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}

echo 'IR ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
