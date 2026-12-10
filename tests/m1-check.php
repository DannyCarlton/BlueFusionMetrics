<?php
declare(strict_types=1);

/**
 * M1 self-test, section BD (M1 Part 16 step 26a; P15-Q12 A in
 * M1-P15-QUESTIONS-PROPOSED.md): `{behavior check}` at upload, the sitting's
 * key and the hashes (ModuleCheckKeys), and check in the configuration the
 * script reads (ModuleBehaviors::config), with no database row and no account.
 *
 *   upload  a small quiz module (zqbk, folders only, in a temporary folder):
 *           its sitting page sit/# declares step, post and check over a
 *           one-field answer form beside each question. The base passes with
 *           its review line; each refusal of ModuleCheck step 9e's check rules
 *           is said once, in its words
 *   keys    the key is 64 hex digits, the same for the same sitting and
 *           different when any of account, module, page, sitting or reader
 *           differs; each hash is HMAC-SHA-256 of "<question>:<choice>" under
 *           the key's bytes; hashes() keys by question as text, sorts, and
 *           gives a question with no right choice an empty list; a site
 *           without a usable secret is refused
 *   config  check's block: items, action, input, key, right; empty right an
 *           object; a malformed key, input or hash leaves check out
 *
 * The page drawn with real rows (the hashes of the reader's own sitting) is
 * Part 16's next step (26b), with the script's own hashing.
 *
 * Run by bin/m1-selftest.php in a process of its own; prints FAIL lines and,
 * last, "BD <passed> <failed>". Writes only its temporary folder.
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
use Bfm\Core\Modules\ModuleCheckKeys as K;
use Bfm\Core\Modules\ModulePoints;
use Bfm\Core\Modules\ModuleRegistry;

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
	echo '  FAIL  BD ' . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
	};

$throws = static function (callable $f): bool
	{
	try
		{
		$f();
		}
	catch (\LogicException)
		{
		return true;
		}

	return false;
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

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-bd-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);

try
	{
	$c = new Container();
	((require $basePath . '/core/services.php')(bfm_config()))($c);
	$registry = $c->get(ModuleRegistry::class);
	$options  = $c->get(Platform::class)->tableOptions();

	// ========================================================== upload
	// The sitting page's lines: 1 {data}, 2 step, 3 post, 4 check, 5 the page.
	$verbs = "{behavior step items \"card\" progress \"count\"}\n"
		. "{behavior post action answer}\n"
		. "{behavior check items \"card\" action answer right choice.correct}\n";

	$base = [
		'module.json' => [
			'id' => 'zqbk', 'name' => 'Check probe', 'version' => '1.0.0', 'core' => '0.14.0',
			'permissions' => [['name' => 'zqbk.take', 'scope' => 'site', 'label' => 'Take', 'description' => 'Take quizzes.']],
			'pages' => [['path' => 'sit/#', 'sheet' => 'sit.cbs', 'kind' => 'site', 'permission' => 'zqbk.take', 'title' => 'A sitting']],
			'tables' => [
				'question' => ['shows' => 'title'],
				'choice'   => ['shows' => 'title'],
				'answer'   => ['fields' => ['choice' => ['label' => 'Your answer']]],
				],
			'log' => [['name' => 'zqbk.answer.added', 'says' => 'answered']],
			],
		'install.cbs' => "{table question\n    title     text 200\n    position  count\n}\n\n"
			. "{table choice\n    question  id\n    title     text 100\n    correct   flag\n}\n\n"
			. "{table answer\n    owned\n    question  id\n    choice    id\n    note      text 50\n}\n",
		'actions.cbs' => "{action answer\n    kind    add\n    table   answer\n    fields  choice\n    beside  question\n    allow   zqbk.take\n"
			. "    log     zqbk.answer.added\n}\n\n"
			. "{field answer.question\n    one_of  question\n}\n\n"
			. "{field answer.choice\n    required\n    one_of  choice matching question\n}\n",
		'pages/sit.cbs' => "{data questions from question order position}\n"
			. $verbs
			. "{page site}<article><p class=\"count\"></p><ol>{each q in questions}<li class=\"card\"><p>{q.title}</p>"
			. "{part form answer}</li>{/each}</ol></article>{/page}\n",
		];

	$sit = static function (array $m, string $from, string $to): array
		{
		$m['pages/sit.cbs'] = str_replace($from, $to, $m['pages/sit.cbs']);

		return $m;
		};

	$act = static function (array $m, string $from, string $to): array
		{
		$m['actions.cbs'] = str_replace($from, $to, $m['actions.cbs']);

		return $m;
		};

	$cases = [
		'base: step, post and check over a one-field answer beside each question' => [static fn (array $m): array => $m, []],
		'check without post' => [static fn (array $m): array => $sit($m, "{behavior post action answer}\n", ''),
			['zqbk/pages/sit.cbs (line 3): {behavior check} compares answers in the browser',
			'Add {behavior post action answer}.']],
		'check without step' => [static fn (array $m): array => $sit($m, "{behavior step items \"card\" progress \"count\"}\n", ''),
			['(line 3): {behavior check} puts an item back at the end of the line {behavior step} walks, and this page has no {behavior step}.']],
		'check over other items than step' => [static function (array $m) use ($sit): array
			{
			return $sit($sit($m, 'check items "card"', 'check items "answer-box"'), '<li class="card">', '<li class="card answer-box">');
			}, ['(line 4): {behavior check} names the items "answer-box", and {behavior step} (line 2) walks "card".']],
		'a page drawn at an address with no number' => [static function (array $m): array
			{
			$m['module.json']['pages'][0]['path'] = 'sit';
			return $m;
			}, ['(line 4): {behavior check} keys its hidden answers to the sitting', 'draws this page at sit, which has no number.',
			'End the path in /#.']],
		'two checks' => [static fn (array $m): array => $sit($m, "{page site}", "{behavior check items \"card\" action answer right choice.correct}\n{page site}"),
			['(line 5): {behavior check} is given a second time; the first is on line 4. A page checks the answers of one list.']],
		'an action the page does not place' => [static fn (array $m): array => $sit($m, 'check items "card" action answer', 'check items "card" action nothing'),
			['{behavior check} names the action `nothing`, and the page places no form for it ({part form nothing}).']],
		'an action not beside its question' => [static function (array $m) use ($act, $sit): array
			{
			$m = $act($act($m, "    beside  question\n", ''), "{field answer.question\n    one_of  question\n}\n\n", '');
			$m = $act($m, "{field answer.choice\n    required\n    one_of  choice matching question\n}\n", "{field answer.choice\n    required\n    one_of  choice\n}\n");
			return $sit($m, '{part form answer}</li>{/each}</ol>', '</li>{/each}</ol>{part form answer}');
			}, ['(line 4): {behavior check} compares each question\'s answer, so `answer` must add an answer beside its question (kind add, `beside <column>`).']],
		'a form sending two fields' => [static function (array $m) use ($act): array
			{
			$m['module.json']['tables']['answer']['fields']['note'] = ['label' => 'Note'];
			return $act($m, '    fields  choice', '    fields  choice, note');
			}, ['{behavior check} compares the one choice an answer sends, and the form for `answer` sends choice, note.']],
		'a field that is not a row of a table' => [static function (array $m) use ($act): array
			{
			$m['module.json']['tables']['answer']['fields'] = ['note' => ['label' => 'Note']];
			return $act($act($m, '    fields  choice', '    fields  note'), "{field answer.choice\n    required\n    one_of  choice matching question\n}\n", '');
			}, ['{behavior check} compares a choice, and `note`, the field the form for `answer` sends, is not one of a table\'s rows.']],
		'a choice list not narrowed to the question' => [static fn (array $m): array => $act($m, 'one_of  choice matching question', 'one_of  choice'),
			['{behavior check} hashes each question\'s own choices, and `choice` lists every `choice` row.',
			'`one_of choice matching question`']],
		'right names another table' => [static fn (array $m): array => $sit($m, 'right choice.correct', 'right question.title'),
			['{behavior check} says `right question.title`, and the choices are rows of `choice`. Name its flag: `right choice.<flag>`.']],
		'right names a text column' => [static fn (array $m): array => $sit($m, 'right choice.correct', 'right choice.title'),
			['{behavior check} says `right choice.title`, and `title` is a text column. Name a `flag` column, set on each right choice.']],
		'right names no column' => [static fn (array $m): array => $sit($m, 'right choice.correct', 'right choice.nope'),
			['{behavior check} says `right choice.nope`, and `nope` is not a column of `choice`.']],
		];

	$n = 0;

	foreach ($cases as $name => [$make, $want])
		{
		$files = $make($base);
		$dir   = $tmp . DIRECTORY_SEPARATOR . 'c' . (++$n) . DIRECTORY_SEPARATOR . 'zqbk';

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

		$out    = ModuleCheck::check($registry, $dir, 'zqbk', [], [], null, $options);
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
			$pages = implode(' | ', $out['review']['pages'] ?? []);
			$check('upload 1: the review lists the sitting page\'s behaviors',
				str_contains($pages, 'A sitting (needs zqbk.take; behaviors: step, post, check)'), $pages);
			}
		}

	$check('upload: every case ran', $n === count($cases), (string) $n);

	// ============================================================ keys
	$secret = str_repeat('ab', 32);
	$keys   = new K($secret);
	$key    = $keys->key(5, 'zqbk', 'sit/#', 40, 7);

	$check('keys: a key is 64 lower-case hex digits', preg_match('/\A[0-9a-f]{64}\z/', $key) === 1, $key);
	$check('keys: ... HMAC-SHA-256 of the labelled sitting under the secret\'s bytes',
		$key === hash_hmac('sha256', "bfm-check-v1\n5\nzqbk\nsit/#\n40\n7", (string) hex2bin($secret)));
	$check('keys: the same sitting, the same key', $keys->key(5, 'zqbk', 'sit/#', 40, 7) === $key);
	$check('keys: another account, module, page, sitting or reader: another key',
		count(array_unique([$key, $keys->key(6, 'zqbk', 'sit/#', 40, 7), $keys->key(5, 'zqbj', 'sit/#', 40, 7),
		$keys->key(5, 'zqbk', 'quiz/#', 40, 7), $keys->key(5, 'zqbk', 'sit/#', 41, 7), $keys->key(5, 'zqbk', 'sit/#', 40, 8)])) === 6);
	$check('keys: another secret, another key', (new K(str_repeat('cd', 32)))->key(5, 'zqbk', 'sit/#', 40, 7) !== $key);
	$check('keys: a site without a usable secret is refused', $throws(static fn () => new K('short'))
		&& $throws(static fn () => new K(str_repeat('AB', 32))));
	$check('keys: a malformed module, sitting or reader is refused', $throws(static fn () => $keys->key(5, 'ZQ', 'sit/#', 40, 7))
		&& $throws(static fn () => $keys->key(5, 'zqbk', 'sit/#', 0, 7)) && $throws(static fn () => $keys->key(5, 'zqbk', 'sit/#', 40, 0))
		&& $throws(static fn () => $keys->key(5, 'zqbk', "sit\n#", 40, 7)));

	$h = K::hash($key, 12, 34);
	$check('keys: a hash is HMAC-SHA-256 of "<question>:<choice>" under the key\'s bytes',
		$h === hash_hmac('sha256', '12:34', (string) hex2bin($key)) && preg_match('/\A[0-9a-f]{64}\z/', $h) === 1, $h);
	$check('keys: another question or choice, another hash', count(array_unique([$h, K::hash($key, 12, 35), K::hash($key, 13, 34),
		K::hash($key, 1, 234)])) === 4);
	$check('keys: "1:234" and "12:34" differ (the colon keeps them apart)', K::hash($key, 1, 234) !== K::hash($key, 12, 34));
	$check('keys: a malformed key or id is refused', $throws(static fn () => K::hash('xyz', 1, 2)) && $throws(static fn () => K::hash($key, 0, 2)));

	$map = K::hashes($key, [12, 13, 14], [12 => [36, 34], 14 => [50]]);
	$check('keys: hashes() by question as text, sorted by choice', array_keys($map) === [12, 13, 14]
		&& $map['12'] === [K::hash($key, 12, 34), K::hash($key, 12, 36)] && $map['14'] === [K::hash($key, 14, 50)], json_encode($map));
	$check('keys: ... a question with no right choice gets an empty list', $map['13'] === []);
	$check('keys: ... a choice of a question not drawn is not hashed', !isset(K::hashes($key, [12], [14 => [50]])['14']));

	// ========================================================== config
	$beh = [
		['verb' => 'step', 'fields' => ['items' => 'card', 'progress' => 'count'], 'line' => 2],
		['verb' => 'post', 'fields' => ['action' => 'answer'], 'line' => 3],
		['verb' => 'check', 'fields' => ['items' => 'card', 'action' => 'answer', 'right' => 'choice.correct'], 'line' => 4],
		];
	$data   = ['key' => $key, 'input' => 'f_choice', 'right' => $map];
	$config = B::config($beh, $data);
	$json   = $config === null ? '' : B::json($config);
	$read   = json_decode($json, true);

	$check('config: check\'s items, action, input and key', ($read['check']['items'] ?? null) === 'card'
		&& ($read['check']['action'] ?? null) === 'answer' && ($read['check']['input'] ?? null) === 'f_choice'
		&& ($read['check']['key'] ?? null) === $key, $json);
	$check('config: ... right as an object by question', str_contains($json, '"right":{"12":[') && ($read['check']['right']['13'] ?? null) === [],
		$json);
	$check('config: ... the other verbs as before', ($read['post'] ?? null) === [['action' => 'answer']] && isset($read['step']), $json);
	$check('config: no hashes drawn (no question on the page): right is {}', str_contains(B::json((array) B::config($beh,
		['key' => $key, 'input' => 'f_choice', 'right' => []])), '"right":{}'));
	$check('config: no drawing data (no key): check left out, the rest kept', !isset(B::config($beh)['check'])
		&& isset(B::config($beh)['post']));
	$check('config: a malformed key, input or hash: check left out',
		!isset(B::config($beh, ['key' => 'XYZ'] + $data)['check'])
		&& !isset(B::config($beh, ['input' => 'choice'] + $data)['check'])
		&& !isset(B::config($beh, ['input' => 'f_x"y'] + $data)['check'])
		&& !isset(B::config($beh, ['right' => ['12' => ['not-a-hash']]] + $data)['check'])
		&& !isset(B::config($beh, ['right' => ['x' => []]] + $data)['check']));
	$check('config: a check with a selector for items: left out', !isset(B::config([['verb' => 'check',
		'fields' => ['items' => '.card', 'action' => 'answer', 'right' => 'choice.correct'], 'line' => 1]], $data)['check']));
	$check('config: check is never hidden for no script', B::hiddenWithoutScript((array) $config) === ['next'],
		json_encode(B::hiddenWithoutScript((array) $config)));

	// ============================================================ pick
	// P16-Q1 A: a form sending one `one_of` field of at most 10 rows is one
	// button per row; more than 10, or none, the drop-down and Save.
	$forms = new \Bfm\Core\Modules\ModuleForms(static fn (): string => str_repeat('a', 64), static fn (): array => [],
		static fn (int $p): array => [], static fn (int $p): array => []);
	$plan  = ['name' => 'answer', 'table' => 'answer', 'kind' => 'add', 'beside' => ['column' => 'question', 'table' => 'question'],
		'fields' => ['choice' => ['type' => 'id', 'rules' => ['required' => true, 'one_of' => 'choice', 'matching' => 'question']]]];
	$words = ['choice' => ['shows' => 'title', 'fields' => []], 'answer' => ['shows' => null, 'fields' => ['choice' => ['label' => 'Your answer']]]];
	$asked = [];
	$rowsOf = static function (int $n) use (&$asked): \Closure
		{
		return static function (string $t, string $c, int $limit, ?string $m = null) use ($n, &$asked): array
			{
			$asked[] = [$t, $c, $limit, $m];
			$out = [];

			for ($i = 1; $i <= min($n, $limit); $i++)
				{
				$out[] = ['id' => 100 + $i, 'name' => 'Choice <' . $i . '>'];
				}

			return $out;
			};
		};

	$three = $forms->draw('zqbk', $plan, $words, 'site', [], 1, '/zqbk/sit/40', $rowsOf(3), [], 12)['html'];
	$check('pick: three rows, three buttons sending each row\'s id as f_choice', substr_count($three, '<button type="submit"') === 3
		&& str_contains($three, 'name="f_choice" value="101">Choice &lt;1&gt;</button>')
		&& str_contains($three, 'id="m-zqbk-answer-1-choice-3" name="f_choice" value="103"'), $three);
	$check('pick: ... in a fieldset with the label as legend, no drop-down, no Save, the row it sits beside carried',
		str_contains($three, '<legend>Your answer</legend>') && !str_contains($three, '<select') && !str_contains($three, '>Add</button>')
		&& str_contains($three, 'name="_beside" value="12"'), $three);
	$check('pick: the list asked for once, as the drop-down asks (501 at most), narrowed by `matching`',
		$asked === [['choice', 'title', 501, 'question']], json_encode($asked));
	$ten = $forms->draw('zqbk', $plan, $words, 'site', [], 1, '/zqbk/sit/40', $rowsOf(10), [], 12)['html'];
	$check('pick: ten rows, ten buttons', substr_count($ten, '<button type="submit"') === 10 && !str_contains($ten, '<select'));
	$asked = [];
	$many  = $forms->draw('zqbk', $plan, $words, 'site', [], 1, '/zqbk/sit/40', $rowsOf(11), [], 12)['html'];
	$check('pick: eleven rows, the drop-down and Save as before', str_contains($many, '<select') && str_contains($many, '>Add</button>')
		&& substr_count($many, '<button') === 1 && substr_count($many, '<option value="1') === 11, $many);
	$check('pick: ... from the one list already read, not a second query', count($asked) === 1, json_encode($asked));
	$none = $forms->draw('zqbk', $plan, $words, 'site', [], 1, '/zqbk/sit/40', $rowsOf(0), [], 12)['html'];
	$check('pick: no rows, the drop-down saying so, as before', str_contains($none, '<select') && str_contains($none, 'nothing to choose from'),
		$none);
	$set   = ['kind' => 'set'] + $plan;
	unset($set['beside']);
	$set['fields']['choice']['rules'] = ['one_of' => 'choice'];
	$marks = $forms->draw('zqbk', $set, $words, 'site', [], 1, '/zqbk/sit/40', $rowsOf(3), ['values' => ['f_choice' => '102']])['html'];
	$check('pick: a set form marks the row\'s value now (aria-pressed)', str_contains($marks, 'value="102" aria-pressed="true"')
		&& str_contains($marks, 'value="101" aria-pressed="false"'), $marks);
	$two   = $plan;
	$two['fields']['note'] = ['type' => 'text', 'length' => 50, 'rules' => []];
	$words['answer']['fields']['note'] = ['label' => 'Note'];
	$both  = $forms->draw('zqbk', $two, $words, 'site', [], 1, '/zqbk/sit/40', $rowsOf(3), [], 12)['html'];
	$check('pick: two fields, the drop-down and Save as before', str_contains($both, '<select') && str_contains($both, '>Add</button>'), $both);
	}
catch (\Throwable $e)
	{
	$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}
finally
	{
	$rmTree($tmp);
	}

echo 'BD ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
