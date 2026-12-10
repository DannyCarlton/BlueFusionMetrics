<?php
declare(strict_types=1);

/**
 * M1 self-test, section AL (M1 Part 9 step 18b): the form part.
 *
 *   draw     ModuleForms::draw() on its own: every control by type, labels,
 *            help and "(optional)", the rules as the box's limits, the lists
 *            (project, item, person, one_of) and the 500 limit, ids by
 *            occurrence (and no column making another's id), the hidden
 *            fields, the buttons, what a post brings back, escaping, and
 *            every refusal
 *   engine   a module's page through the sheet engine and ModulePoints, with
 *            stand-ins for the site (no database): two placements of one
 *            form, a project page, a `one_of` list read through the host's
 *            own table name and scope (a plan handed in directly: engine
 *            1.2.0 refuses `one_of` on `id` at upload until Part 11,
 *            P9-Q11 A), a list too long, a form with no address or no such
 *            action, and form() outside a page
 *
 * Run by bin/m1-selftest.php in a process of its own: the engine allows one
 * host a process. Prints FAIL lines and, last, "AL <passed> <failed>".
 *
 * Module ids: zqf* only, in a temporary folder removed at the end.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Error\Logger;
use Bfm\Core\Modules\ModuleForms;
use Bfm\Core\Modules\ModulePoints;
use Bfm\Core\Modules\SheetHostBfm;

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
	echo '  FAIL  AL ' . $name . ($detail !== '' ? "  ({$detail})" : '') . "\n";
	};

$throws = static function (callable $fn, string $class, string $words = ''): bool
	{
	try
		{
		$fn();
		}
	catch (\Throwable $e)
		{
		return $e instanceof $class && ($words === '' || str_contains($e->getMessage(), $words));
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

	foreach ($it as $item)
		{
		$item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
		}

	@rmdir($dir);
	};

/** Every id="..." in some markup. */
$ids = static function (string $html): array
	{
	preg_match_all('/\sid="([^"]*)"/', $html, $m);

	return $m[1];
	};

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-al-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);

try
	{
	// ================================================================ draw
	$field = static fn (string $type, ?int $length = null, array $rules = []): array => ['type' => $type, 'length' => $length,
		'number' => in_array($type, ['count', 'number'], true), 'rules' => $rules];
	$act = static fn (string $kind, array $fields, string $name = 'add_note', string $table = 'note'): array => ['name' => $name,
		'kind' => $kind, 'table' => $table, 'line' => 1, 'allow' => 'zqfa.write', 'rows' => $kind === 'add' ? null : 'any', 'log' => null,
		'fields' => $fields];

	$labels = [];

	foreach (['title', 'body', 'size', 'score', 'done', 'due', 'opens', 'mood', 'proj', 'about', 'who', 'pick', 'topic', 'a_time', 'a_help']
		as $c)
		{
		$labels[$c] = ['label' => ucfirst($c), 'help' => ''];
		}

	$labels['title'] = ['label' => 'Title & <b>name</b>', 'help' => 'A few words, "short".'];
	$labels['a']     = ['label' => 'A', 'help' => 'Its help.'];
	$words = ['note' => ['shows' => 'title', 'fields' => $labels], 'choice' => ['shows' => 'text', 'fields' => []],
		'topic' => ['shows' => null, 'fields' => []]];

	$asked    = [];
	$projects = [['id' => 3, 'name' => 'Alpha <3>'], ['id' => 4, 'name' => '- Beta']];
	$forms    = new ModuleForms(
		static fn (): string => 'sek"ret<',
		static function () use (&$projects, &$asked): array
			{
			$asked[] = 'projects';

			return $projects;
			},
		static function (int $p) use (&$asked): array
			{
			$asked[] = 'items ' . $p;

			return [['id' => 21, 'name' => 'First item'], ['id' => 22, 'name' => '- Beneath (done)']];
			},
		static function (int $p) use (&$asked): array
			{
			$asked[] = 'people ' . $p;

			return [['id' => 5, 'name' => 'Anna'], ['id' => 6, 'name' => 'Ben']];
			},
		);

	$rowsAsked = [];
	$rowCount  = 2;
	$rows = static function (string $table, string $column, int $limit) use (&$rowsAsked, &$rowCount): array
		{
		$rowsAsked[] = [$table, $column, $limit];
		$out = [];

		for ($n = 1; $n <= min($rowCount, $limit); $n++)
			{
			$out[] = ['id' => 100 + $n, 'name' => 'Choice ' . $n];
			}

		return $out;
		};

	$site    = ['reader' => ['id' => 1, 'name' => 'R', 'zone' => 'America/Chicago'], 'account' => ['name' => 'A'], 'at' => ['id' => null]];
	$project = $site + ['project' => ['id' => 12, 'name' => 'P', 'kind' => null, 'archived' => 0]];
	$draw = static fn (array $action, string $kind = 'site', int $occ = 1, array $posted = [], string $url = '/zqfa/notes')
		=> $forms->draw('zqfa', $action, $words, $kind, $kind === 'site' ? $site : $project, $occ, $url, $rows, $posted);
	$one = static fn (string $column, array $f, string $kind = 'site', array $posted = []) => $draw($act('add', [$column => $f]), $kind, 1,
		$posted)['html'];
	// Step 25f (P15-Q11 A): a form for one choices or flag field is drawn as
	// buttons, so those controls are checked in a form with a second field.
	$two = static fn (string $column, array $f, string $kind = 'site', array $posted = []) => $draw($act('add', [$column => $f,
		'title' => $field('text', 9)]), $kind, 1, $posted)['html'];

	// --- the form itself
	$out  = $draw($act('add', ['title' => $field('text', 100, ['required' => true, 'length' => [2, 80]])]));
	$html = $out['html'];
	$check('form: posts to the page\'s own address', str_starts_with($html, '<form method="post" action="/zqfa/notes"'
		. ' class="module-form" id="m-zqfa-add_note-1">'), substr($html, 0, 140));
	$check('form: the request secret, escaped, as core\'s _csrf field', str_contains($html, '<input type="hidden" name="_csrf"'
		. ' value="sek&quot;ret&lt;">'));
	$check('form: the hidden action and occurrence', str_contains($html, '<input type="hidden" name="_action" value="add_note">')
		&& str_contains($html, '<input type="hidden" name="_occurrence" value="1">'));
	$check('form: no fault for an ordinary form', $out['faults'] === []);
	$check('form: an add form\'s button says Add', str_ends_with($html, '<p class="form-actions"><button type="submit" class="btn btn-primary">'
		. 'Add</button></p></form>'));

	// --- text
	$check('text: the label, escaped, for the box; no "(optional)" when required',
		str_contains($html, '<label class="form-label" for="m-zqfa-add_note-1-title">Title &amp; &lt;b&gt;name&lt;/b&gt;</label>'));
	$check('text: a one-line box named f_<column>, the rule\'s lengths, required, pointing at its help',
		str_contains($html, '<input class="form-control" id="m-zqfa-add_note-1-title" name="f_title" type="text" maxlength="80" minlength="2" value=""'
			. ' required aria-describedby="m-zqfa-add_note-1-title-help">'), $html);
	$check('text: the help line, escaped', str_contains($html, '<p class="form-text" id="m-zqfa-add_note-1-title-help">A few words,'
		. ' &quot;short&quot;.</p>'));
	$t = $one('title', $field('text', 100));
	$check('text: with no rule, at most the column\'s length, and "(optional)"', str_contains($t, 'maxlength="100"')
		&& !str_contains($t, 'minlength') && !str_contains($t, ' required') && str_contains($t, '<span class="optional">(optional)</span>'));

	// --- note
	$t = $one('body', $field('note'));
	$check('note: several lines, at most 20,000 characters', str_contains($t, '<textarea class="form-control" id="m-zqfa-add_note-1-body" name="f_body" rows="6"'
		. ' maxlength="20000">'));
	$check('note: a lower rule wins', str_contains($one('body', $field('note', null, ['length' => [1, 500]])), 'maxlength="500" minlength="1"'));

	// --- count, number
	$t = $one('size', $field('count'));
	$check('count: a whole number, 0 to INT UNSIGNED\'s most', str_contains($t, 'type="number" inputmode="numeric" step="1" min="0"'
		. ' max="4294967295"'));
	$check('count: `between` gives the box its limits', str_contains($one('size', $field('count', null, ['between' => [1, 10]])),
		'min="1" max="10"'));
	$t = $one('score', $field('number'));
	$check('number: four decimal places, within DECIMAL(12,4)', str_contains($t, 'step="0.0001" min="-99999999.9999" max="99999999.9999"'));

	// --- flag, day, when
	$t = $two('done', $field('flag'));
	$check('flag: a tick box with value 1, its label beside it', str_contains($t, '<label class="form-check" for="m-zqfa-add_note-1-done">'
		. '<input class="form-check-input" type="checkbox" id="m-zqfa-add_note-1-done" name="f_done" value="1"><span>Done</span></label>'), $t);
	$check('flag: ticked when posted as 1', str_contains($two('done', $field('flag'), 'site', ['values' => ['f_done' => '1']]),
		'value="1" checked'));
	$check('day: a date box', str_contains($one('due', $field('day')), 'name="f_due" type="date" value=""'));
	$t = $one('opens', $field('when'), 'site', ['values' => ['f_opens' => '2026-11-02', 't_opens' => '09:30']]);
	$check('when: a date box and a time box, f_ and t_, with what was posted', str_contains($t, '<input class="form-control" type="date"'
		. ' id="m-zqfa-add_note-1-opens" name="f_opens" value="2026-11-02"') && str_contains($t, '<input class="form-control" type="time"'
		. ' id="m-zqfa-add_note-1-opens-time" name="t_opens" value="09:30" aria-label="Opens: time"'), $t);
	$check('when: says the time is in the reader\'s zone', str_contains($t, '<p class="form-text" id="m-zqfa-add_note-1-opens-zone">The time is in'
		. ' America/Chicago.</p>'));
	$check('inputNames: f_ for each field, and t_ too for a when', ModuleForms::inputNames($act('add', ['title' => $field('text', 9),
		'opens' => $field('when')])) === ['title' => ['f_title'], 'opens' => ['f_opens', 't_opens']]);

	// --- choices
	$t = $two('mood', $field('text', 20, ['required' => true, 'choices' => ['good', 'not "bad"']]), 'site',
		['values' => ['f_mood' => 'not "bad"']]);
	$check('choices: radio buttons in a fieldset with the label as its legend', str_contains($t, '<fieldset class="choices group"'
		. ' id="m-zqfa-add_note-1-mood"><legend class="form-label">Mood</legend>'), $t);
	$check('choices: each its own id, the text as the value, escaped, the posted one checked', str_contains($t, 'id="m-zqfa-add_note-1-mood-1"'
		. ' name="f_mood" value="good" required>') && str_contains($t, 'id="m-zqfa-add_note-1-mood-2" name="f_mood"'
		. ' value="not &quot;bad&quot;" checked required>'), $t);

	// --- one press (step 25f, P15-Q11 A)
	$knew = $field('text', 10, ['required' => true, 'choices' => ['Knew it', 'Didn\'t <know>']]);
	$t    = $one('mood', $knew);
	$check('one press: one choices field is a fieldset with its label as the legend, no "(optional)"',
		str_contains($t, '<fieldset class="choices group answer" id="m-zqfa-add_note-1-mood"><legend>Mood</legend>'), $t);
	$check('one press: one submit button per choice, each sending its own value, escaped', str_contains($t, '<p class="button-row'
		. ' answer-buttons"><button type="submit" class="btn-secondary" id="m-zqfa-add_note-1-mood-1" name="f_mood" value="Knew it">Knew'
		. ' it</button><button type="submit" class="btn-secondary" id="m-zqfa-add_note-1-mood-2" name="f_mood"'
		. ' value="Didn&apos;t &lt;know&gt;">Didn&apos;t &lt;know&gt;</button></p></fieldset></form>'), $t);
	$check('one press: no radio buttons, no Add button, no aria-pressed on an add form', !str_contains($t, 'type="radio"')
		&& !str_contains($t, '>Add</button>') && !str_contains($t, 'aria-pressed'));
	$check('one press: the hidden fields stay', str_contains($t, '<input type="hidden" name="_action" value="add_note">')
		&& str_contains($t, '<input type="hidden" name="_occurrence" value="1">'));
	$t = $draw($act('add', ['mood' => $knew]), 'site', 1, ['values' => ['f_mood' => 'Knew it'], 'errors' => ['mood' => 'Mood: pick one'
		. ' of the listed choices.'], 'error' => 'Nothing was saved.'])['html'];
	$check('one press: a refusal above, the field\'s message below the buttons, named by the fieldset', str_contains($t, '<div'
		. ' class="alert alert-danger" role="alert"><p>Nothing was saved.</p></div><fieldset class="choices group answer"'
		. ' id="m-zqfa-add_note-1-mood" aria-describedby="m-zqfa-add_note-1-mood-error">') && str_contains($t, '</p><p class="field-error"'
		. ' id="m-zqfa-add_note-1-mood-error">Mood: pick one of the listed choices.</p></fieldset></form>'), $t);
	$t = $draw($act('change', ['mood' => $knew], 'set_mood'), 'site', 1, ['values' => ['f_mood' => 'Knew it']])['html'];
	$check('one press: on a change form the row\'s value now is pressed, the others not', str_contains($t, 'value="Knew it"'
		. ' aria-pressed="true">') && str_contains($t, 'value="Didn&apos;t &lt;know&gt;" aria-pressed="false">'), $t);
	$t = $one('done', $field('flag'));
	$check('one press: one flag is one button with its label, sending 1', str_contains($t, '<div class="mb-3 answer"><p class="button-row'
		. ' answer-buttons"><button type="submit" class="btn-secondary" id="m-zqfa-add_note-1-done" name="f_done" value="1">Done</button>'
		. '</p></div></form>') && !str_contains($t, 'checkbox'), $t);
	$t = $draw($act('set', ['done' => $field('flag')], 'mark'), 'site', 1, ['values' => ['f_done' => '1']])['html'];
	$check('one press: a set form\'s flag that is on is pressed and turns it off (sends nothing)', str_contains($t, 'name="f_done"'
		. ' value="" aria-pressed="true">Done</button>'), $t);
	$t = $draw($act('set', ['done' => $field('flag')], 'mark'), 'site', 1, ['values' => ['f_done' => '']])['html'];
	$check('one press: ... and one that is off is not pressed and sends 1', str_contains($t, 'name="f_done" value="1"'
		. ' aria-pressed="false">Done</button>'), $t);
	$check('oneAnswer: one choices field, one flag; not two fields, a text field, or a choices list that is empty',
		ModuleForms::oneAnswer(['mood' => $knew]) === ['mood', $knew] && ModuleForms::oneAnswer(['done' => $field('flag')]) !== null
		&& ModuleForms::oneAnswer(['mood' => $knew, 'done' => $field('flag')]) === null
		&& ModuleForms::oneAnswer(['title' => $field('text', 9)]) === null
		&& ModuleForms::oneAnswer(['mood' => $field('text', 9, ['choices' => []])]) === null
		&& ModuleForms::oneAnswer([]) === null);

	// --- the lists
	$asked = [];
	$t     = $one('proj', $field('project'));
	$check('project: the reader\'s open projects, escaped, "(none)" first when not required', str_contains($t, '<select class="form-select"'
		. ' id="m-zqfa-add_note-1-proj" name="f_proj"><option value="">(none)</option><option value="3">Alpha &lt;3&gt;</option>'
		. '<option value="4">- Beta</option></select>') && $asked === ['projects'], $t);
	$check('project: "Choose one" first when required, and the posted one selected', str_contains($one('proj', $field('project', null,
		['required' => true]), 'site', ['values' => ['f_proj' => '4']]), '<option value="">Choose one</option><option value="3">Alpha'
		. ' &lt;3&gt;</option><option value="4" selected>'));

	$projects = [];
	$check('project: none to choose says so', str_contains($one('proj', $field('project')), 'There is no open project you can see.'));
	$projects = array_map(static fn (int $n): array => ['id' => $n, 'name' => 'P' . $n], range(1, 500));
	$check('project: 500 are listed', substr_count($one('proj', $field('project')), '<option value="') === 501);
	$projects[] = ['id' => 501, 'name' => 'P501'];
	$out = $draw($act('add', ['proj' => $field('project'), 'title' => $field('text', 9)]));
	$check('project: 501 is too many: no list, "Too many to list here.", the rest of the form drawn',
		!str_contains($out['html'], 'name="f_proj"') && str_contains($out['html'], 'Too many to list here.')
		&& str_contains($out['html'], 'name="f_title"'));
	$check('project: ... and a fault naming the form and the field', $out['faults'] === ['The form for `add_note`: `proj` has more than 500'
		. ' to choose from, so it is not listed and cannot be filled. Narrow the list.'], json_encode($out['faults']));

	$asked = [];
	$t = $one('about', $field('item'), 'project');
	$check('item: the page\'s project\'s items, asked by its number', $asked === ['items 12'] && str_contains($t, '<option value="21">First'
		. ' item</option><option value="22">- Beneath (done)</option>'));
	$asked = [];
	$t = $one('who', $field('person'), 'project');
	$check('person: whom core offers for assigning there (P9-Q6 A)', $asked === ['people 12'] && str_contains($t, '<option value="5">Anna'
		. '</option><option value="6">Ben</option>'));
	$check('item and person on a site page are refused (the upload check\'s rule)', $throws(static fn () => $one('about', $field('item')),
		\LogicException::class, 'drawn only on a project page') && $throws(static fn () => $one('who', $field('person')),
		\LogicException::class, 'drawn only on a project page'));

	// Step 26a (P16-Q1 A): a form for one `one_of` field of 1 to 10 rows is
	// drawn as buttons, so the drop-down is checked in a form with a second
	// field (and in BD, past 10 rows).
	$rowsAsked = [];
	$t = $two('pick', $field('id', null, ['required' => true, 'one_of' => 'choice']));
	$check('one_of: the table and its shows column asked for, one over the limit', $rowsAsked === [['choice', 'text', 501]],
		json_encode($rowsAsked));
	$check('one_of: its rows listed', str_contains($t, '<option value="">Choose one</option><option value="101">Choice 1</option>'
		. '<option value="102">Choice 2</option>'), $t);
	$rowsAsked = [];
	$t = $one('pick', $field('id', null, ['required' => true, 'one_of' => 'choice']));
	$check('one_of alone: one press, a button per row sending its id, read once', $rowsAsked === [['choice', 'text', 501]]
		&& str_contains($t, '<legend>Pick</legend><p class="button-row answer-buttons"><button type="submit" class="btn-secondary"'
		. ' id="m-zqfa-add_note-1-pick-1" name="f_pick" value="101">Choice 1</button>') && !str_contains($t, '<select'),
		json_encode($rowsAsked) . ' ' . $t);
	$rowCount = 0;
	$check('one_of: none says so', str_contains($one('pick', $field('id', null, ['one_of' => 'choice'])), 'There is nothing to choose from'
		. ' yet.'));
	$rowCount = 2;
	$check('one_of: a target with no `shows` is refused', $throws(static fn () => $one('topic', $field('id', null, ['one_of' => 'topic'])),
		\LogicException::class, 'to show (`shows`)'));
	$check('an id column with no one_of is refused', $throws(static fn () => $one('pick', $field('id')), \LogicException::class,
		'can fill it only from a list'));

	// --- ids by occurrence
	$every = ['title' => $field('text', 9, ['required' => true]), 'body' => $field('note'), 'mood' => $field('text', 9, ['choices' => ['a', 'b']]),
		'opens' => $field('when'), 'done' => $field('flag'), 'proj' => $field('project'), 'who' => $field('person')];
	$projects = [['id' => 3, 'name' => 'Alpha']];
	$a = $draw($act('add', $every), 'project', 1)['html'];
	$b = $draw($act('add', $every), 'project', 2)['html'];
	$check('ids: none repeats within one form', count($ids($a)) === count(array_unique($ids($a))), json_encode($ids($a)));
	$check('ids: two placements share none', array_intersect($ids($a), $ids($b)) === []);
	$check('ids: the second placement says so in its ids and its hidden field', str_contains($b, 'id="m-zqfa-add_note-2"')
		&& str_contains($b, 'name="_occurrence" value="2"') && str_contains($b, 'id="m-zqfa-add_note-2-title"'));
	$c = $draw($act('add', ['a' => $field('when'), 'a_time' => $field('text', 9), 'a_help' => $field('text', 9)]))['html'];
	$check('ids: no column makes another\'s (a\'s time box and help line beside columns a_time and a_help)',
		count($ids($c)) === count(array_unique($ids($c))) && in_array('m-zqfa-add_note-1-a-time', $ids($c), true)
		&& in_array('m-zqfa-add_note-1-a_time', $ids($c), true) && in_array('m-zqfa-add_note-1-a-help', $ids($c), true)
		&& in_array('m-zqfa-add_note-1-a_help', $ids($c), true), json_encode($ids($c)));

	// --- the kinds of action
	$check('change: "Save changes"', str_contains($draw($act('change', ['title' => $field('text', 9)], 'edit_note'))['html'],
		'class="btn btn-primary">Save changes</button>'));
	$check('set: "Save"', str_contains($draw($act('set', ['done' => $field('flag'), 'title' => $field('text', 9)], 'mark'))['html'],
		'class="btn btn-primary">Save</button>'));
	$r = $draw($act('remove', [], 'drop_note'))['html'];
	$check('remove: a button only, red, "Remove"', str_contains($r, '<button type="submit" class="btn btn-danger">Remove</button>')
		&& !str_contains($r, 'name="f_') && str_contains($r, 'name="_action" value="drop_note"'));

	// --- what a post brings back
	$t = $draw($act('add', ['title' => $field('text', 100, ['required' => true])]), 'site', 1,
		['values' => ['f_title' => 'Hi "there"', 'f_other' => 'x'], 'errors' => ['title' => 'Title: at least 2 <characters>.'],
		'error' => 'Nothing was saved & here is why.'])['html'];
	$check('posted: the general message first, escaped, as core\'s error notice', str_contains($t, '<div class="alert alert-danger" role="alert"><p>'
		. 'Nothing was saved &amp; here is why.</p></div>'));
	$check('posted: the value shown again, escaped', str_contains($t, 'value="Hi &quot;there&quot;"'));
	$check('posted: the field\'s message, escaped, marked invalid and pointed at', str_contains($t, ' aria-invalid="true"'
		. ' aria-describedby="m-zqfa-add_note-1-title-help m-zqfa-add_note-1-title-error"') && str_contains($t, '<p class="field-error"'
		. ' id="m-zqfa-add_note-1-title-error">Title: at least 2 &lt;characters&gt;.</p>'), $t);
	$check('posted: a value for a column not in fields is not drawn', !str_contains($t, 'f_other'));
	$check('posted: a list sent where one value belongs is shown as empty', str_contains($draw($act('add', ['title' => $field('text', 9)]),
		'site', 1, ['values' => ['f_title' => ['x', 'y']]])['html'], 'name="f_title" type="text" maxlength="9" value=""'));

	// --- refusals
	$check('refused: a column module.json gives no label for', $throws(static fn () => $one('nolabel', $field('text', 9)),
		\LogicException::class, 'gives no label for `note.nolabel`'));
	$check('refused: a type no control draws', $throws(static fn () => $one('title', $field('colour')), \LogicException::class,
		'which no form control draws'));
	foreach (['https://other.example/x', '//other.example/x', 'zqfa/notes', '/zqfa/"x', "/zqfa/\nx", '/zqfa\\x'] as $bad)
		{
		$check('refused: the address ' . json_encode($bad), $throws(static fn () => $draw($act('add', []), 'site', 1, [], $bad),
			\LogicException::class, 'page\'s own address'));
		}
	$check('refused: occurrence 0, a mail page, a project page with no project', $throws(static fn () => $draw($act('add', []), 'site', 0),
		\LogicException::class) && $throws(static fn () => $forms->draw('zqfa', $act('add', []), $words, 'mail', $site, 1, '/x', $rows),
		\LogicException::class, '`mail` page') && $throws(static fn () => $forms->draw('zqfa', $act('add', []), $words, 'project', $site, 1,
		'/x', $rows), \LogicException::class, 'needs the page\'s project'));
	$check('refused: an action of no kind', $throws(static fn () => $draw($act('rename', [])), \LogicException::class, 'of no kind'));

	// ============================================================== engine
	$mod = $tmp . DIRECTORY_SEPARATOR . 'zqfa';
	mkdir($mod . DIRECTORY_SEPARATOR . 'pages', 0775, true);
	file_put_contents($mod . '/pages/notes.cbs', "{page site}<article><h2>Notes</h2>{part form add_note}<p>Between</p>{part form add_note}"
		. "</article>{/page}\n");
	file_put_contents($mod . '/pages/stray.cbs', "{page site}<article>{part form nope}</article>{/page}\n");
	file_put_contents($mod . '/pages/pick.cbs', "{page site}<article>{part form pick}</article>{/page}\n");
	file_put_contents($mod . '/pages/board.cbs', "{page project}<article>{part form assign}</article>{/page}\n");

	$plan = [
		'add_note' => $act('add', ['title' => $field('text', 100, ['required' => true])]),
		'pick'     => $act('add', ['pick' => $field('id', null, ['required' => true, 'one_of' => 'choice'])], 'pick'),
		'assign'   => $act('add', ['who' => $field('person'), 'about' => $field('item')], 'assign'),
		];

	$sql      = [];
	$selected = 2;
	$points   = new ModulePoints(
		static fn (): array => [['id' => 'zqfa', 'dir' => $mod, 'version' => '1.0.0', 'settings' => []]],
		static fn (string $id, string $dir, string $suffix): ?array => $suffix === 'choice'
			? ['shipped' => false, 'columns' => ['text' => 'text']]
			: ($suffix === 'note' ? ['shipped' => false, 'columns' => ['title' => 'text', 'pick' => 'id']] : null),
		static fn (): array => ['reader' => ['id' => 1, 'name' => 'R', 'zone' => 'America/Chicago'], 'account' => ['name' => 'A']],
		static fn (\Closure $tableInfo, \Closure $zone, ?\Closure $form = null): SheetHostBfm => new SheetHostBfm(
			static fn (): int => 7, static fn (): array => [12], static fn (): array => [12], $tableInfo, $zone, false, null, $form),
		'',
		static function (string $q, array $params) use (&$sql, &$selected): array
			{
			$sql[] = [$q, $params];

			return array_map(static fn (int $n): array => ['id' => 200 + $n, 'shown' => $n === 2 ? null : 'Row <' . $n . '>'],
				$selected === 0 ? [] : range(1, $selected));
			},
		new Logger($tmp . DIRECTORY_SEPARATOR . 'logs'),
		null,
		$forms,
		static fn (string $id, string $dir): array => ['plan' => $plan, 'words' => $words],
		);

	$check('engine: form() outside a page is refused (a form never appears in a named point)', $throws(static fn () => $points->form('site',
		[], 1, 'add_note'), \RuntimeException::class, 'only on a module\'s own page'));

	$html = (string) $points->page('zqfa', 'notes.cbs', 'site', ['at' => ['id' => null]], ['url' => '/zqfa/notes',
		'posted' => ['action' => 'add_note', 'occurrence' => 2, 'values' => ['f_title' => 'Again'], 'errors' => ['title' => 'Too short.']]]);
	$check('engine: the page draws both placements, printed as the site drew them', substr_count($html, '<form method="post"'
		. ' action="/zqfa/notes"') === 2 && str_contains($html, 'id="m-zqfa-add_note-1"') && str_contains($html, 'id="m-zqfa-add_note-2"')
		&& str_contains($html, '<p>Between</p>'), $html . ' | ' . implode(' | ', $points->faults()));
	$check('engine: what was posted goes to the posted placement only', substr_count($html, 'value="Again"') === 1
		&& strpos($html, 'value="Again"') > strpos($html, 'id="m-zqfa-add_note-2"') && substr_count($html, 'Too short.') === 1);
	$check('engine: no fault', $points->faults() === [], implode(' | ', $points->faults()));

	$html = (string) $points->page('zqfa', 'pick.cbs', 'site', ['at' => ['id' => null]], ['url' => '/zqfa/pick']);
	[$q, $params] = $sql[0] ?? ['', []];
	$check('engine: a one_of list is read through the host: its table, the account\'s condition, by the shown column, one over 500',
		$q === 'SELECT `id`, `text` AS `shown` FROM `m_zqfa_choice` WHERE (`account_id` = ? AND `deleted_at` IS NULL) ORDER BY `text`, `id` LIMIT 501'
		&& $params === [7] && count($sql) === 1, $q . ' ' . json_encode($params) . ' ' . count($sql));
	$check('engine: ... its rows drawn as one press (P16-Q1 A), escaped, an empty one by its number', str_contains($html,
		'name="f_pick" value="201">Row &lt;1&gt;</button>') && str_contains($html, 'name="f_pick" value="202">#202</button>')
		&& !str_contains($html, '<select'), $html);

	$selected = 501;
	$html = (string) $points->page('zqfa', 'pick.cbs', 'site', ['at' => ['id' => null]], ['url' => '/zqfa/pick']);
	$check('engine: 501 rows: "Too many to list here." and a fault saying where', str_contains($html, 'Too many to list here.')
		&& in_array('zqfa/pages/pick.cbs: The form for `pick`: `pick` has more than 500 to choose from, so it is not listed and cannot be'
			. ' filled. Narrow the list.', $points->faults(), true), implode(' | ', $points->faults()));

	$asked = [];
	$html  = (string) $points->page('zqfa', 'board.cbs', 'project', ['project' => ['id' => 12, 'name' => 'P', 'kind' => null, 'archived' => 0],
		'at' => ['id' => null]], ['url' => '/projects/12/zqfa/board']);
	$check('engine: a project page\'s form lists the project\'s people and items', in_array('people 12', $asked, true)
		&& in_array('items 12', $asked, true) && str_contains($html, 'action="/projects/12/zqfa/board"')
		&& str_contains($html, 'name="f_who"') && str_contains($html, 'name="f_about"'), $html);

	$before = count($points->faults());
	$html   = (string) $points->page('zqfa', 'stray.cbs', 'site', ['at' => ['id' => null]], ['url' => '/zqfa/stray']);
	$new    = array_slice($points->faults(), $before);
	$check('engine: a form naming an action the plan lacks prints nothing, and is a fault', !str_contains($html, '<form')
		&& str_contains(implode(' | ', $new), 'nope'), implode(' | ', $new));

	$before = count($points->faults());
	$html   = (string) $points->page('zqfa', 'pick.cbs', 'site', ['at' => ['id' => null]]);
	$new    = array_slice($points->faults(), $before);
	$check('engine: a page drawn with no address prints no form, and is a fault', !str_contains($html, '<form')
		&& str_contains(implode(' | ', $new), 'post nowhere'), implode(' | ', $new));
	$check('engine: after a page, form() is refused again', $throws(static fn () => $points->form('site', [], 1, 'add_note'),
		\RuntimeException::class, 'only on a module\'s own page'));
	}
catch (\Throwable $e)
	{
	$check('the section ran to its end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}
finally
	{
	$rmTree($tmp);
	}

echo 'AL ' . $pass . ' ' . $fail . "\n";
