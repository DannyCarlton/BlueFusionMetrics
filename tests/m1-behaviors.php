<?php
declare(strict_types=1);

/**
 * M1 self-test, section BB (M1 Part 15 step 25g; M1-P15-QUESTIONS-PROPOSED.md,
 * the Answers and the "regardless" list, items 3, 5 and 7): behavior verbs at
 * upload and on the page drawn for no script, with no database row and no
 * account.
 *
 *   upload    25d's probe (devstatus m1p25d-probe.php, 29 cases) made into
 *             checks on module folders (zqbh, folders only, in a temporary
 *             folder): a small hidden-answer quiz whose take page declares
 *             reveal, step, requeue and post, with a `beside` form in an
 *             {each} walk. The base passes with its review lines; each
 *             refusal is said once, with its file, line and words (ModuleCheck
 *             step 9e; the engine's own refusals of a selector, a field a verb
 *             does not take and a missing field; `beside` outside a walk,
 *             without `one_of`, and narrowing a `matching` list)
 *   config    25e's probe (m1p25e-probe.php, 30 cases): the page's four
 *             behaviors read from its file (ModuleBehaviors::ofSheet), the
 *             JSON configuration (version, each verb's fields, requeue's input
 *             name, a verb of the wrong shape left out, none: null), a value
 *             that cannot close the data block, hide() for the no-script page
 *             in ten cases, and module-page.tpl through the real Engine with
 *             and without behaviors (one wrapper, the block after the content
 *             inside it, behaviors.js once and deferred, no inline code, no
 *             style="")
 *
 * Posts on real pages (a `beside` form sent as behaviors.js sends it, a
 * refusal of the site's words as JSON, the one-press form) are section BC
 * (tests/m1-behaviors-pages.php).
 *
 * Run by bin/m1-selftest.php in a process of its own; prints FAIL lines and,
 * last, "BB <passed> <failed>". Writes only its temporary folder, removed at
 * the end.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Container;
use Bfm\Core\Db\Platform;
use Bfm\Core\Modules\ModuleBehaviors as B;
use Bfm\Core\Modules\ModuleCheck;
use Bfm\Core\Modules\ModulePoints;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Template\Engine;

foreach (ModulePoints::ENGINE as $class)
	{
	require_once $basePath . '/core/lib/cbs/' . $class . '.php';
	}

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
	echo '  FAIL  BB ' . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
	};

$rmTree = static function (string $dir): void
	{
	if (!is_dir($dir))
		{
		return;
		}

	$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
		\RecursiveIteratorIterator::CHILD_FIRST);

	foreach ($it as $f)
		{
		$f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
		}

	@rmdir($dir);
	};

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-bb-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);

try
	{
	$c = new Container();
	((require $basePath . '/core/services.php')(bfm_config()))($c);
	$registry = $c->get(ModuleRegistry::class);
	$options  = $c->get(Platform::class)->tableOptions();

	// ========================================================== upload
	// The probe module, line for line as m1p25d-probe.php writes it: the take
	// page's lines are 1 {data}, 2-5 the four verbs, 6 the page.
	$verbs = "{behavior reveal content \"answer\" control \"show-answer\" within \"card\"}\n"
		. "{behavior step items \"card\" progress \"count\" done \"finish\"}\n"
		. "{behavior requeue items \"card\" action report field knew values \"no\"}\n"
		. "{behavior post action report}\n";

	$page = "{data questions from question order position}\n"
		. "VERBS"
		. "{page site}<article><h1>Quiz</h1><p class=\"count\"></p><ol>{each q in questions}<li class=\"card\"><p>{q.title}</p>"
		. "<p class=\"answer\">The answer is held back.</p><p><span class=\"show-answer\">Show the answer</span></p>{part form report}</li>"
		. "{/each}</ol><div class=\"finish\"><p>That was the last one.</p></div></article>{/page}\n";

	$base = [
		'module.json' => [
			'id' => 'zqbh', 'name' => 'Behavior probe', 'version' => '1.0.0', 'core' => '0.14.0',
			'permissions' => [
				['name' => 'zqbh.take', 'scope' => 'site', 'label' => 'Take', 'description' => 'Take quizzes.'],
				['name' => 'zqbh.write', 'scope' => 'site', 'label' => 'Write', 'description' => 'Write quizzes.'],
				],
			'pages' => [
				['path' => 'take', 'sheet' => 'take.cbs', 'kind' => 'site', 'permission' => 'zqbh.take', 'title' => 'Take the quiz'],
				['path' => 'write', 'sheet' => 'write.cbs', 'kind' => 'site', 'permission' => 'zqbh.write', 'title' => 'Write the quiz'],
				],
			'tables' => [
				'question' => ['shows' => 'title', 'fields' => ['title' => ['label' => 'Question'], 'position' => ['label' => 'Position']]],
				'answer'   => ['fields' => ['knew' => ['label' => 'Did you know it?']]],
				],
			'log' => [
				['name' => 'zqbh.question.added', 'says' => 'added a question'],
				['name' => 'zqbh.answer.added', 'says' => 'answered'],
				],
			],
		'install.cbs' => "{table question\n    title     text 200\n    position  count\n}\n\n"
			. "{table answer\n    owned\n    question  id\n    knew      text 3\n}\n",
		'actions.cbs' => "{action add_question kind add table question fields title, position allow zqbh.write log zqbh.question.added}\n\n"
			. "{action report\n    kind    add\n    table   answer\n    fields  knew\n    beside  question\n    allow   zqbh.take\n"
			. "    log     zqbh.answer.added\n}\n\n"
			. "{field answer.question\n    one_of  question\n}\n\n"
			. "{field answer.knew\n    required\n    choices \"yes\" \"no\"\n}\n",
		'pages/take.cbs'  => str_replace('VERBS', $verbs, $page),
		'pages/write.cbs' => "{page site}<article><h1>Write</h1>{part form add_question}</article>{/page}\n",
		];

	$take = static function (array $m, string $from, string $to): array
		{
		$m['pages/take.cbs'] = str_replace($from, $to, $m['pages/take.cbs']);

		return $m;
		};

	$act = static function (array $m, string $from, string $to): array
		{
		$m['actions.cbs'] = str_replace($from, $to, $m['actions.cbs']);

		return $m;
		};

	$choices = static function (array $m, bool $beside) use ($take): array
		{
		$m['install.cbs'] .= "\n{table choice\n    question  id\n    title     text 100\n}\n\n{table pick\n    owned\n    question  id\n    choice    id\n}\n";
		$m['actions.cbs'] .= "\n{action pick kind add table pick fields choice" . ($beside ? ' beside question' : '')
			. " allow zqbh.take log zqbh.answer.added}\n\n"
			. "{action add_choice kind add table choice fields question, title allow zqbh.write log zqbh.question.added}\n\n"
			. "{field choice.question\n    one_of  question\n}\n\n"
			. ($beside ? "{field pick.question\n    one_of  question\n}\n\n" : '')
			. "{field pick.choice\n    required\n    one_of  choice matching question\n}\n";
		$m['module.json']['tables']['choice'] = ['shows' => 'title', 'fields' => ['question' => ['label' => 'Question'],
			'title' => ['label' => 'Choice']]];
		$m['pages/write.cbs'] = str_replace('{part form add_question}', '{part form add_question}{part form add_choice}', $m['pages/write.cbs']);
		$m['module.json']['tables']['pick'] = ['fields' => ['choice' => ['label' => 'Your answer']]];

		return $take($m, '{part form report}</li>', '{part form report}{part form pick}</li>');
		};

	// Each case: how the folder differs from the base, and the faults expected,
	// each as words its one fault must hold ([] for none).
	$cases = [
		'base: four verbs and a form beside its row' => [static fn (array $m): array => $m, []],
		'a page with no behavior at all' => [static fn (array $m): array => $take($m, $verbs, ''), []],
		'{behavior} in plugin.cbs' => [static function (array $m): array
			{
			$m['plugin.cbs'] = "{behavior post action report}\n{on home.blocks}<p>Quiz</p>{/on}\n";
			return $m;
			}, ['zqbh/plugin.cbs (line 1): {behavior post} goes only in one of the module\'s own pages (pages/*.cbs)',
			'plugin.cbs adds to core\'s pages']],
		'{behavior} in a mail' => [static function (array $m): array
			{
			$m['mail/done.cbs'] = "{behavior post action report}\n{page mail}<p>Done.</p>{/page}\n";
			return $m;
			}, ['zqbh/mail/done.cbs (line 1): {behavior post} goes only in one of the module\'s own pages', 'A mail runs no script.']],
		'{behavior} in install.cbs, said once (25e fix)' => [static function (array $m): array
			{
			$m['install.cbs'] .= "\n{behavior post action report}\n";
			return $m;
			}, ['zqbh/install.cbs, line 12: `{behavior}` does not belong in install.cbs.']],
		'{behavior} in actions.cbs' => [static fn (array $m): array => $act($m, "{field answer.question",
			"{behavior post action report}\n\n{field answer.question"),
			['zqbh/actions.cbs (line 12): actions.cbs holds {action}, {field}, {on <event>} and {cleanup} blocks only, and this is {behavior}.']],
		'the engine\'s tip, refused by name' => [static fn (array $m): array => $take($m, "{behavior post action report}\n",
			"{behavior post action report}\n{behavior tip anchor \".help\"}\n"),
			['zqbh/pages/take.cbs (line 6): {behavior tip}: `tip` is not performed on this site. The behaviors it performs are: reveal, step, requeue, post, check.']],
		'a class the page never writes' => [static fn (array $m): array => $take($m, 'content "answer"', 'content "answr"'),
			['(line 2): {behavior reveal} names the class "answr" for `content`, and nothing on the page is written with it.',
			'Write class="answr" on the elements it means, or check the spelling.']],
		'a class only touching a printed value does not count' => [static fn (array $m): array => $take($m, '<p class="answer">',
			'<p class="answer{q.id}">'), ['names the class "answer" for `content`, and nothing on the page is written with it.']],
		'a class beside a printed value counts' => [static fn (array $m): array => $take($m, '<p class="answer">', '<p class="answer {q.id}">'), []],
		'a single-quoted class counts' => [static fn (array $m): array => $take($m, '<p class="answer">', "<p class='answer'>"), []],
		'one class for two fields' => [static fn (array $m): array => $take($m, 'control "show-answer"', 'control "answer"'),
			['(line 2): {behavior reveal} names the class "answer" for both `content` and `control`.', 'give each its own class']],
		'a selector, not a class (engine)' => [static fn (array $m): array => $take($m, 'content "answer"', 'content ".answer"'),
			['zqbh/pages/take.cbs, line 2: `content` takes one class name', '".answer" is not one; a selector is not taken here.']],
		'a field a verb does not take (engine)' => [static fn (array $m): array => $take($m, 'within "card"}', 'within "card" anchor "x"}'),
			['`anchor` is not something a {behavior reveal} block can say. It can say: content, control, within.']],
		'a required field left out (engine)' => [static fn (array $m): array => $take($m, ' within "card"}', '}'),
			['zqbh/pages/take.cbs, line 2: `{behavior reveal}` needs `within`.']],
		'two steps' => [static fn (array $m): array => $take($m, "{behavior post action report}\n",
			"{behavior post action report}\n{behavior step items \"answer\"}\n"),
			['(line 6): {behavior step} is given a second time; the first is on line 3. A page steps through one list.']],
		'requeue with no step' => [static fn (array $m): array => $take($m,
			"{behavior step items \"card\" progress \"count\" done \"finish\"}\n", ''),
			['(line 3): {behavior requeue} puts an item back at the end of the line {behavior step} walks, and this page has no {behavior step}.']],
		'requeue over other items' => [static fn (array $m): array => $take($m, 'requeue items "card"', 'requeue items "answer"'),
			['(line 4): {behavior requeue} names the items "answer", and {behavior step} (line 3) walks "card".']],
		'requeue: an action the page does not place' => [static fn (array $m): array => $take($m, 'action report field',
			'action add_question field'), ['{behavior requeue} names the action `add_question`, and the page places no form for it',
			'It places: report.']],
		'requeue: an undeclared action' => [static fn (array $m): array => $take($m, 'action report field', 'action nothing field'),
			['{behavior requeue} names the action `nothing`, and the page places no form for it ({part form nothing}).']],
		'requeue: a field the form does not send' => [static fn (array $m): array => $take($m, 'field knew', 'field question'),
			['{behavior requeue} reads `question`, which the form for `report` does not send. It sends: knew.']],
		'requeue: a field with no choices' => [static fn (array $m): array => $act($m, "    required\n    choices \"yes\" \"no\"\n",
			"    required\n"), ['{behavior requeue} reads `knew`, a text field with no `choices`.']],
		'requeue: a value not among the choices' => [static fn (array $m): array => $take($m, 'values "no"', 'values "no" "maybe"'),
			['{behavior requeue} puts an item back when `knew` is "maybe", which is not one of its choices: "yes", "no".']],
		'post: an action the page does not place' => [static fn (array $m): array => $take($m, 'post action report', 'post action add_question'),
			['(line 5): {behavior post} names the action `add_question`, and the page places no form for it']],
		'step: progress the same class as items' => [static fn (array $m): array => $take($m, 'progress "count"', 'progress "card"'),
			['{behavior step} names the class "card" for both `items` and `progress`.']],
		'beside: a form outside every walk (engine)' => [static fn (array $m): array => $take($m, '</ol>', '</ol>{part form report}'),
			['zqbh/pages/take.cbs, line 6: {part form report} is for `report`, which fills `question` with the id of the `question` row its form sits beside']],
		'beside: no one_of on the column (engine)' => [static fn (array $m): array => $act($m, "{field answer.question\n    one_of  question\n}\n\n", ''),
			['zqbh/actions.cbs, line 3: The action `report` fills `question` from the row its form sits beside', 'No {field} block names it.']],
		'beside: it narrows a matching list' => [static fn (array $m): array => $choices($m, true), []],
		'beside: matching, the add filling it from nowhere' => [static fn (array $m): array => $choices($m, false),
			['zqbh/actions.cbs (line 21): the action `pick` says `one_of choice matching question` for `choice`',
			'Give it `with question = ...`.']],
		// Not one of 25d's: vocabulary.md section 17's no-script requeue order, as printed there.
		'the no-script requeue order of vocabulary.md section 17' => [static function (array $m) use ($verbs): array
			{
			$card = '<li class="card"><p>{q.title}</p><p class="answer">The answer is held back.</p>'
				. '<p><span class="show-answer">Show the answer</span></p>{part form report}</li>';
			$m['pages/take.cbs'] = "{data questions from question order position}\n"
				. "{data seen from answer index question}\n"
				. $verbs
				. "{page site}<article><h1>Quiz</h1><p class=\"count\"></p><ol>\n"
				. '{each q in questions}{unless seen[q.id]}' . $card . "{/unless}{/each}\n"
				. '{each q in questions}{if seen[q.id] and seen[q.id].knew = "no"}' . $card . "{/if}{/each}\n"
				. "</ol><div class=\"finish\"><p>That was the last one.</p></div></article>{/page}\n";
			return $m;
			}, []],
		];

	$n    = 0;
	$dirs = [];

	foreach ($cases as $name => [$make, $want])
		{
		$files = $make($base);
		$dir   = $tmp . DIRECTORY_SEPARATOR . 'c' . (++$n) . DIRECTORY_SEPARATOR . 'zqbh';
		$dirs[$n] = $dir;

		foreach ($files as $path => $content)
			{
			$file = $dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);

			if (!is_dir(dirname($file)))
				{
				mkdir(dirname($file), 0775, true);
				}

			file_put_contents($file, is_array($content)
				? json_encode($content, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : $content);
			}

		$out    = ModuleCheck::check($registry, $dir, 'zqbh', [], [], null, $options);
		$faults = $out['faults'];
		$label  = 'upload ' . $n . ' ' . $name;

		if ($want === [])
			{
			$check($label . ': accepted', $faults === [], implode(' | ', $faults));
			}
		else
			{
			$missing = array_values(array_filter($want, static fn (string $w): bool => !str_contains($faults[0] ?? '', $w)));
			$check($label . ': refused once, in its words', count($faults) === 1 && $missing === [],
				count($faults) . ' fault(s): ' . implode(' | ', $faults) . ($missing === [] ? '' : ' -- lacks: ' . implode(' | ', $missing)));
			}

		if ($n === 1)
			{
			$pages   = implode(' | ', $out['review']['pages'] ?? []);
			$actions = implode(' | ', $out['review']['actions'] ?? []);
			$check('upload 1: the review lists the take page\'s behaviors',
				str_contains($pages, '/zqbh/take: Take the quiz (needs zqbh.take; behaviors: reveal, step, requeue, post)')
				&& str_contains($pages, '/zqbh/write: Write the quiz (needs zqbh.write)') && !str_contains($pages, 'write (needs zqbh.write; behaviors'),
				$pages);
			$check('upload 1: ... and says what `beside` fills', str_contains($actions,
				'report: adds a row to m_zqbh_answer (needs zqbh.take); form on /zqbh/take; from the page: question = the question row its form sits beside'),
				$actions);
			}
		}

	$check('upload: all 29 of 25d\'s cases ran, and the documented order', $n === 30, (string) $n);

	// ========================================================== config
	$first = $tmp . '/c1/zqbh/pages/take.cbs';
	$text  = (string) @file_get_contents($first);
	$got   = $text === '' ? [] : B::ofSheet($text, 'zqbh/pages/take.cbs');

	$check('config: four behaviors read from the page file, in sheet order', array_column($got, 'verb') === ['reveal', 'step', 'requeue', 'post'],
		json_encode(array_column($got, 'verb')));
	$check('config: a page with no {behavior} gives none', B::ofSheet("{page site}<p>Hi</p>{/page}\n", 'x/pages/a.cbs') === []);

	$config = B::config($got);
	$json   = $config === null ? '' : B::json($config);

	$check('config: version 1', ($config['version'] ?? null) === 1, $json);
	$check('config: reveal\'s content, control and within', ($config['reveal'] ?? null)
		=== [['content' => 'answer', 'control' => 'show-answer', 'within' => 'card']], $json);
	$check('config: step\'s items, progress, done, and the fixed next', ($config['step'] ?? null)
		=== ['items' => 'card', 'progress' => 'count', 'done' => 'finish', 'next' => 'next'], $json);
	$check('config: requeue reads the form\'s input f_knew for "no"', ($config['requeue'][0]['input'] ?? null) === 'f_knew'
		&& ($config['requeue'][0]['values'] ?? null) === ['no'] && ($config['requeue'][0]['items'] ?? null) === 'card'
		&& ($config['requeue'][0]['action'] ?? null) === 'report', $json);
	$check('config: post names its action', ($config['post'] ?? null) === [['action' => 'report']], $json);
	$check('config: no performed behavior is null (no wrapper, no script)', B::config([]) === null
		&& B::config([['verb' => 'tip', 'fields' => ['anchor' => '.x'], 'line' => 1]]) === null);
	$check('config: a behavior with a field of the wrong shape is left out', B::config([['verb' => 'reveal',
		'fields' => ['content' => '.a', 'control' => 'b', 'within' => 'c'], 'line' => 1]]) === null);

	$evil = B::json(['version' => 1, 'requeue' => [['items' => 'card', 'action' => 'report', 'input' => 'f_knew',
		'values' => ['</script><b x="1">&\'']]]]);
	$check('config: no < > & or quote left raw in the data block', preg_match('~[<>&\']~', $evil) !== 1 && str_contains($evil, '\\u0022'), $evil);
	$check('config: ... and it reads back the same', (json_decode($evil, true)['requeue'][0]['values'][0] ?? null) === '</script><b x="1">&\'');

	// The page drawn for no script (P15-Q7 A, Q8 A): reveal's control and
	// step's `next` hidden by the site, nothing inside a form touched.
	$hidden = B::hiddenWithoutScript($config ?? []);
	$check('noscript: hidden without script, reveal\'s control and step\'s next', $hidden === ['show-answer', 'next'], json_encode($hidden));

	$html = '<article><p class="count"></p><ol><li class="card"><p>Q</p><p class="answer">A</p><p><span class="show-answer">Show</span></p>'
		. '<form method="post" action="/zqbh/take" class="form module-form" id="m-zqbh-report-1"><span class="show-answer">in a form</span>'
		. '<p class="form-actions"><button type="submit" class="btn-primary next">Add</button></p></form>'
		. '<p class=\'x show-answer\'>two</p><p class="show-answer-more">not it</p><br class="next"/><p class="next" hidden>already</p>'
		. '<p title="class=&quot;show-answer&quot;">a title</p></li></ol><div class="finish"><p>Done</p></div></article>';
	$out = B::hide($html, $hidden);

	$check('noscript: the control is drawn hidden', str_contains($out, '<span class="show-answer" hidden>Show</span>'), $out);
	$check('noscript: the answer is drawn shown', str_contains($out, '<p class="answer">A</p>'), $out);
	$check('noscript: nothing inside a form is touched', str_contains($out, '<span class="show-answer">in a form</span>')
		&& str_contains($out, 'class="btn-primary next">Add'), $out);
	$check('noscript: a single-quoted class among others', str_contains($out, '<p class=\'x show-answer\' hidden>two</p>'), $out);
	$check('noscript: a longer class that starts the same is not it', str_contains($out, '<p class="show-answer-more">not it</p>'), $out);
	$check('noscript: a self-closing tag', str_contains($out, '<br class="next" hidden/>'), $out);
	$check('noscript: a tag already hidden is left as it is', str_contains($out, '<p class="next" hidden>already</p>')
		&& !str_contains($out, 'hidden hidden'), $out);
	$check('noscript: a class word in another attribute is not a class', str_contains($out, '<p title="class=&quot;show-answer&quot;">a title</p>'),
		$out);
	$check('noscript: the items, progress and done are drawn shown', str_contains($out, '<li class="card">')
		&& str_contains($out, '<div class="finish">') && str_contains($out, '<p class="count"></p>'), $out);
	$check('noscript: no class asked, nothing changed', B::hide($html, []) === $html);

	// module-page.tpl through the real Engine (regardless items 1 and 2).
	$view = $c->get(Engine::class);
	$data = ['title' => 'Take', 'moduleName' => 'Behavior probe', 'html' => $out, 'head' => null, 'notice' => null, 'error' => null,
		'thingScripts' => false, 'follow' => null, 'mark' => null, 'tab' => 'module'];

	try
		{
		$with    = $view->render('module-page', $data + ['behaviors' => $json]);
		$without = $view->render('module-page', $data + ['behaviors' => null]);

		$check('template: with behaviors, one wrapper', substr_count($with, 'data-bfm-behaviors>') === 1);
		$check('template: ... the data block after the content, inside the wrapper',
			preg_match('~<div class="module-content" data-bfm-behaviors>.*</article>\s*<script type="application/json" data-bfm-behaviors-config>'
				. preg_quote($json, '~') . '</script>\s*</div>~s', $with) === 1);
		$check('template: ... behaviors.js loaded once, deferred', preg_match_all('~/themes/default/js/behaviors\.js(\?v=[0-9a-f]{8})?" defer></script>~', $with) === 1);
		$check('template: ... no inline script with code, no style=""', preg_match('~<script(?![^>]*(\bsrc=|\btype="application/json"))~', $with) !== 1
			&& !str_contains($with, ' style="'));
		$check('template: without behaviors, no wrapper, no block, no script', !str_contains($without, 'data-bfm-behaviors')
			&& !str_contains($without, 'behaviors.js'));
		}
	catch (\Throwable $e)
		{
		$check('template: module-page renders', false, get_class($e) . ': ' . $e->getMessage());
		}
	}
catch (\Throwable $e)
	{
	$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}
finally
	{
	$rmTree($tmp);
	}

echo 'BB ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
