<?php
declare(strict_types=1);

/**
 * M1 self-test, section AK (M1 Part 9 step 18a): declared actions at upload.
 * What ModuleManifest reads of module.json's `tables` and a page's `row`, and
 * what ModuleCheck::check() refuses in actions.cbs, the forms the pages place
 * and what module.json says about both (ModuleCheck's header, step 9;
 * P9-Q2 to Q10, all A).
 *
 * Part 10 step 19a adds (P10-Q2, Q3, Q5, Q6, Q7 A; findings 4 and 5):
 * module.json's `log`, a page's `after_remove`, a table's `see_all`, read
 * and refused; every action names a log line; `owned` accepted on a first
 * declaration and refused on a numbered step; one `project` column a table;
 * a table whose log kind is core's; the steps an owned table and the site's
 * bin step make (ModuleTables, no database); core's list of log actions
 * gaining module lines through its add path (Log\Actions).
 *
 * Folders only: no table is made, no account touched. Run by
 * bin/m1-selftest.php in a process of its own, because checking a module
 * registers the engine's checking host and the engine allows one host a
 * process. Prints FAIL lines and, last, "AK <passed> <failed>".
 *
 * Module ids: zqk* only, in a temporary folder removed at the end.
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
use Bfm\Core\Modules\ModuleCheck;
use Bfm\Core\Modules\ModuleManifest;
use Bfm\Core\Modules\ModuleRegistry;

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
	echo '  FAIL  AK ' . $name . ($detail !== '' ? "  ({$detail})" : '') . "\n";
	};

$has = static function (array $faults, string $words): bool
	{
	foreach ($faults as $f)
		{
		if (str_contains($f, $words))
			{
			return true;
			}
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

$json = static fn (array $d): string => json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-ak-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);

try
	{
	$c = new Container();
	((require $basePath . '/core/services.php')(bfm_config()))($c);

	$registry = $c->get(ModuleRegistry::class);
	$options  = $c->get(Platform::class)->tableOptions();

	// Part 14 step 24c (P14-Q11 A): a table people meet by name (a page,
	// search, comments, tags, files or see_all) needs `label` and `plural`.
	// AK's cases are about other rules, so a table of theirs that says
	// neither gets both here; m1-words.php (AZ) checks the rule itself.
	$labelled = static function (array $m): array
		{
		foreach ((array) ($m['tables'] ?? []) as $t => $e)
			{
			if (is_array($e) && !array_key_exists('label', $e) && !array_key_exists('plural', $e)
				&& array_intersect(['page', 'search', 'comments', 'tags', 'files', 'see_all'], array_keys($e)) !== [])
				{
				$w               = ucfirst(str_replace('_', ' ', (string) $t));
				$m['tables'][$t] = $e + ['label' => $w, 'plural' => $w . 's'];
				}
			}

		return $m;
		};

	// ============================================================ manifest
	$read = static function (array $over) use ($json, $labelled): array
		{
		return ModuleManifest::read($json($labelled($over) + ['id' => 'zqkm', 'name' => 'M', 'version' => '1.0.0', 'core' => '0.14.0']), 'zqkm');
		};

	$perm  = ['permissions' => [['name' => 'zqkm.see', 'scope' => 'site', 'label' => 'See', 'description' => 'See it.']]];
	$entry = ['path' => 'note/#', 'sheet' => 'note.cbs', 'kind' => 'site', 'permission' => 'zqkm.see', 'title' => 'A note'];

	$ok = $read($perm + [
		'pages'  => [$entry + ['row' => 'note'], ['path' => 'notes'] + $entry],
		'tables' => ['note' => ['shows' => 'title', 'fields' => ['title' => ['label' => 'Title', 'help' => 'A few words.'],
			'body' => ['label' => 'Body']]], 'topic' => ['shows' => 'name']],
		]);
	$check('manifest: `tables` and a page\'s `row` read', $ok['faults'] === [], implode(' | ', $ok['faults']));
	$none = ['page' => null, 'search' => null, 'comments' => false, 'tags' => false, 'files' => false, 'self_reported' => false,
		'label' => null, 'plural' => null, 'second_page' => null, 'names' => []];
	$check('manifest: ... `tables` as read: shows, fields with label and help ("" when not given), see_all null, takes nothing', ($ok['manifest']['tables'] ?? null) === [
		'note'  => ['shows' => 'title', 'fields' => ['title' => ['label' => 'Title', 'help' => 'A few words.'],
			'body' => ['label' => 'Body', 'help' => '']], 'see_all' => null] + $none,
		'topic' => ['shows' => 'name', 'fields' => [], 'see_all' => null] + $none,
		], json_encode($ok['manifest']['tables'] ?? null));
	$check('manifest: ... `row` on the page that gives it, null on the one that does not',
		array_column($ok['manifest']['pages'] ?? [], 'row') === ['note', null], json_encode($ok['manifest']['pages'] ?? null));
	$check('manifest: a module without `tables` has none', ($read([])['manifest']['tables'] ?? null) === []);
	$check('manifest: `tables` is a field read today', in_array('tables', ModuleManifest::FIELDS, true));

	$faultOf = static fn (array $over): string => implode(' | ', $read($perm + $over)['faults']);

	$check('manifest: `row` on a path with no number is refused, saying how to end it',
		str_contains($faultOf(['pages' => [['path' => 'notes', 'row' => 'note'] + $entry]]), 'its path has no number')
		&& str_contains($faultOf(['pages' => [['path' => 'notes', 'row' => 'note'] + $entry]]), '"notes/#"'));
	$check('manifest: `row` that is not a table name is refused', str_contains($faultOf(['pages' => [$entry + ['row' => 'No te']]]),
		'`row` must name one of the module\'s tables'));
	$check('manifest: a page with another key is refused, listing row, after_remove, kinds, tab and link among what it takes (Part 13 step 23c;'
		. ' M2 Part 3 step 3g)',
		str_contains($faultOf(['pages' => [$entry + ['rows' => 'note']]]), 'It takes: path, sheet, kind, permission, title, row, after_remove, kinds, tab, link.'));
	$check('manifest: a `do` path is still refused (P9-Q1 A)', str_contains($faultOf(['pages' => [['path' => 'do/x'] + $entry]]),
		'which the site keeps for itself'));
	$check('manifest: `tables` that is a list is refused', str_contains($faultOf(['tables' => [['shows' => 'x']]]), '`tables` must be an object'));
	$check('manifest: a table name that is not one is refused', str_contains($faultOf(['tables' => ['Note' => ['shows' => 'x']]]),
		'`tables` names `Note`, which is not a table name'));
	$check('manifest: a table entry with another key is refused', str_contains($faultOf(['tables' => ['note' => ['shown' => 'x']]]),
		'has shown, which a table entry does not take'));
	$check('manifest: an empty table entry is refused', str_contains($faultOf(['tables' => ['note' => new \stdClass()]]), 'says nothing'));
	$check('manifest: `shows` that is not a column name is refused', str_contains($faultOf(['tables' => ['note' => ['shows' => 5]]]),
		'`shows` must name one of the table\'s columns'));
	$check('manifest: `fields` empty is refused', str_contains($faultOf(['tables' => ['note' => ['fields' => new \stdClass()]]]),
		'with at least one column'));
	$check('manifest: a label of 101 characters is refused, and one of 100 read',
		str_contains($faultOf(['tables' => ['note' => ['fields' => ['t' => ['label' => str_repeat('a', 101)]]]]]), 'needs a `label` of 1 to 100')
		&& $faultOf(['tables' => ['note' => ['fields' => ['t' => ['label' => str_repeat('a', 100)]]]]]) === '');
	$check('manifest: help of 301 characters is refused, and of 300 read',
		str_contains($faultOf(['tables' => ['note' => ['fields' => ['t' => ['label' => 'T', 'help' => str_repeat('h', 301)]]]]]),
			'`help` must be 1 to 300 characters')
		&& $faultOf(['tables' => ['note' => ['fields' => ['t' => ['label' => 'T', 'help' => str_repeat('h', 300)]]]]]) === '');
	$check('manifest: a label with a line break is refused', str_contains($faultOf(['tables' => ['note' => ['fields' => ['t' =>
		['label' => "Ti\ntle"]]]]]), 'needs a `label`'));
	$check('manifest: a field entry with another key is refused', str_contains($faultOf(['tables' => ['note' => ['fields' => ['t' =>
		['label' => 'T', 'hint' => 'x']]]]]), 'has hint, which a field does not take'));

	// ============================================================ check()
	$n = 0;

	/** Write a module folder and check it: [faults, review]. */
	$run = static function (array $manifest, array $files) use ($tmp, $json, $labelled, $registry, $options, &$n): array
		{
		$id = 'zqk' . chr(97 + intdiv($n, 26)) . chr(97 + $n % 26);
		$n++;
		$d = $tmp . DIRECTORY_SEPARATOR . $id;

		foreach ($files as $path => $text)
			{
			$full = $d . '/' . $path;

			if (!is_dir(dirname($full)))
				{
				mkdir(dirname($full), 0775, true);
				}

			file_put_contents($full, str_replace('zqka', $id, $text));
			}

		if (!is_dir($d))
			{
			mkdir($d, 0775, true);
			}

		$m = json_decode(str_replace('zqka', $id, $json($labelled($manifest))), true);
		file_put_contents($d . '/module.json', $json($m + ['id' => $id, 'name' => 'Module ' . $id, 'version' => '1.0.0', 'core' => '0.14.0']));

		$out = ModuleCheck::check($registry, $d, $id, [], [], null, $options);

		return [array_map(static fn (string $f): string => str_replace($id, 'zqka', $f), $out['faults']),
			json_decode(str_replace($id, 'zqka', (string) json_encode($out['review'])), true), $out];
		};

	$manifest = [
		'permissions' => [
			['name' => 'zqka.see', 'scope' => 'site', 'label' => 'See', 'description' => 'See notes.'],
			['name' => 'zqka.note.add', 'scope' => 'site', 'label' => 'Write', 'description' => 'Write notes.'],
			['name' => 'zqka.proj.see', 'scope' => 'project', 'label' => 'See here', 'description' => 'See the board.'],
			],
		'pages'  => [
			['path' => 'notes', 'sheet' => 'notes.cbs', 'kind' => 'site', 'permission' => 'zqka.see', 'title' => 'Notes'],
			['path' => 'note/#', 'sheet' => 'note.cbs', 'kind' => 'site', 'permission' => 'zqka.see', 'title' => 'A note', 'row' => 'note',
				'after_remove' => 'notes'],
			['path' => 'board', 'sheet' => 'board.cbs', 'kind' => 'project', 'permission' => 'zqka.proj.see', 'title' => 'Board'],
			],
		'log'    => [
			['name' => 'zqka.note.added', 'says' => 'added the note {thing}'],
			['name' => 'zqka.note.changed', 'says' => 'changed the note {thing}'],
			['name' => 'zqka.note.removed', 'says' => 'removed the note {thing}'],
			['name' => 'zqka.task.assigned', 'says' => 'gave someone a task'],
			],
		'tables' => [
			'note' => ['shows' => 'title', 'fields' => [
				'title' => ['label' => 'Title'],
				'body'  => ['label' => 'Body', 'help' => 'Markdown is fine.'],
				'kind'  => ['label' => 'Kind'],
				]],
			'task' => ['fields' => ['who' => ['label' => 'Who'], 'done' => ['label' => 'Done']]],
			],
		];

	$files = [
		'install.cbs' => "{table note\n    title  text 100\n    body   note\n    kind   text 20\n}\n\n"
			. "{table task\n    who    person\n    done   flag\n}\n",
		'actions.cbs' => "{action add_note\n    kind    add\n    table   note\n    fields  title, body, kind\n    allow   zqka.note.add\n    log     zqka.note.added\n}\n\n"
			. "{action edit_note\n    kind    change\n    table   note\n    fields  title, body\n    allow   zqka.note.add\n    rows    any\n    log     zqka.note.changed\n}\n\n"
			. "{action drop_note kind remove table note allow zqka.note.add rows any log zqka.note.removed}\n\n"
			. "{action assign\n    kind    add\n    table   task\n    fields  who, done\n    allow   project.view\n    log     zqka.task.assigned\n}\n\n"
			. "{field note.title\n    required\n    length  1 100\n}\n\n"
			. "{field note.kind choices \"idea\" \"todo\"}\n",
		'pages/notes.cbs' => "{page site}<article><h1>Notes</h1>{part form add_note}</article>{/page}\n",
		'pages/note.cbs'  => "{page site}<article><h1>Note {\$at.id}</h1>{part form edit_note}{part form drop_note}</article>{/page}\n",
		'pages/board.cbs' => "{page project}<article>{part form assign}{part form assign}</article>{/page}\n",
		];

	[$f, $review] = $run($manifest, $files);
	$check('check: a module whose actions, forms and words agree passes', $f === [], implode(' | ', $f));
	$check('check: ... the review lists each action: what it changes, its permission, where its form is', ($review['actions'] ?? null) === [
		'add_note: adds a row to m_zqka_note (needs zqka.note.add); form on /zqka/notes; recorded as zqka.note.added',
		'edit_note: changes a row of m_zqka_note (needs zqka.note.add); form on /zqka/note/{number}; recorded as zqka.note.changed',
		'drop_note: removes a row of m_zqka_note (needs zqka.note.add); form on /zqka/note/{number}; recorded as zqka.note.removed',
		'assign: adds a row to m_zqka_task (needs project.view); form on /projects/{number}/zqka/board; recorded as zqka.task.assigned',
		], json_encode($review['actions'] ?? null));
	$check('check: ... a core permission (project.view) is one `allow` may name', !$has($f, 'project.view'));

	[$f, $review] = $run(['pages' => []], []);
	$check('check: a module with no actions.cbs and no forms passes, and lists no action', $f === [] && ($review['actions'] ?? null) === [],
		implode(' | ', $f));

	// --------------------------------------------------- actions.cbs itself
	$with = static fn (array $over) => $over + $files;

	[$f] = $run($manifest, $with(['actions.cbs' => $files['actions.cbs'] . "\n{on home.blocks}\n<p>x</p>\n{/on}\n"]));
	// Part 11 step 21c: a point {on} in actions.cbs says where it belongs and lists the events.
	$check('actions.cbs: a point {on} is refused, saying it belongs in plugin.cbs and naming the events (Part 11)',
		$has($f, 'zqka/actions.cbs (line 35): {on home.blocks} adds to a named point, which belongs in plugin.cbs.')
		&& $has($f, 'core.member.added') && $has($f, 'zqka.note.added'), implode(' | ', $f));

	[$f] = $run($manifest, $with(['actions.cbs' => str_replace("    log     zqka.note.added\n", '', $files['actions.cbs'])]));
	$check('actions.cbs: an action naming no log line is refused, listing the lines module.json has (P10-Q3 A)',
		$has($f, 'zqka/actions.cbs (line 1): the action `add_note` names no log line. Every change a module makes is recorded')
		&& $has($f, '(zqka.note.added, zqka.note.changed, zqka.note.removed, zqka.task.assigned)'), implode(' | ', $f));

	[$f] = $run($manifest, $with(['actions.cbs' => str_replace('allow   project.view', 'allow   zqka.nope', $files['actions.cbs'])]));
	$check('actions.cbs: an `allow` that is neither the module\'s permission nor core\'s is refused (the engine\'s check)',
		$has($f, 'names the permission `zqka.nope`, which is not on the site\'s list'), implode(' | ', $f));

	[$f] = $run($manifest, $with(['actions.cbs' => str_replace('fields  title, body, kind', 'fields  title, body, kind, colour',
		$files['actions.cbs'])]));
	$check('actions.cbs: a column the table lacks is refused (the engine\'s check against install.cbs)',
		$has($f, 'names `colour` in `fields`, which is not a column of `note`'), implode(' | ', $f));

	[$f] = $run($manifest, $with(['actions.cbs' => $files['actions.cbs'] . "{field note.colour required}\n"]));
	$check('actions.cbs: ... and every fault is said with its file', $f !== [] && array_filter($f, static fn (string $x): bool =>
		!str_starts_with($x, 'zqka/')) === [], implode(' | ', $f));

	// An id column: a person fills it only from a list, and `one_of` needs a
	// number type in engine 1.2.0, which BlueFusionMetrics' `id` is not.
	$idInstall = $files['install.cbs'] . "\n{table topic\n    name  text 60\n}\n";
	$idInstall = str_replace("    kind   text 20\n}", "    kind   text 20\n    topic  id\n}", $idInstall);
	$idWords   = $manifest;
	$idWords['tables']['note']['fields']['topic'] = ['label' => 'Topic'];
	$idWords['tables']['topic'] = ['shows' => 'name'];

	[$f] = $run($idWords, $with(['install.cbs' => $idInstall,
		'actions.cbs' => str_replace('fields  title, body, kind', 'fields  title, body, kind, topic', $files['actions.cbs'])]));
	$check('an id column written with no `one_of` is refused: a person can fill it only from a list',
		$has($f, 'writes `topic`, an id column, which a person can fill only by picking from a list'), implode(' | ', $f));

	[$f] = $run($idWords, $with(['install.cbs' => $idInstall,
		'actions.cbs' => str_replace('fields  title, body, kind', 'fields  title, body, kind, topic', $files['actions.cbs'])
			. "{field note.topic one_of topic}\n"]));
	// Part 11 (P9-Q11 A, engine 1.3.0): `id` is the row type, so this turns round.
	$check('`one_of` on an id column passes (engine 1.3.0, `id` the row type; P9-Q11 A)',
		$f === [], implode(' | ', $f));

	// --------------------------------------------------- labels and shows
	$words = $manifest;
	unset($words['tables']['note']['fields']['body']);
	[$f] = $run($words, $files);
	$check('a written column with no label is refused, saying how to give one (P9-Q2 A)',
		$has($f, 'zqka/module.json: `tables` `note` has no label for `body`, which the action `add_note` writes')
		&& $has($f, '"fields": {"body": {"label": "..."}}'), implode(' | ', $f));

	$words = $manifest;
	$words['tables']['note']['fields']['titel'] = ['label' => 'Title'];
	[$f] = $run($words, $files);
	$check('a label for a column no action writes is refused (a typo)', $has($f, '`tables` `note` labels `titel`, which no action writes'),
		implode(' | ', $f));

	$words = $manifest;
	$words['tables']['notes'] = ['shows' => 'title'];
	[$f] = $run($words, $files);
	$check('`tables` naming a table install.cbs does not declare is refused, listing those it does',
		$has($f, '`tables` `notes` names a table install.cbs does not declare. It declares: note, task.'), implode(' | ', $f));

	$words = $manifest;
	$words['tables']['note']['shows'] = 'body';
	[$f] = $run($words, $files);
	$check('`shows` naming a column that is not text is refused (P9-Q3 A)', $has($f, 'says `shows` `body`, a note column. It must be a text'),
		implode(' | ', $f));

	$words['tables']['note']['shows'] = 'heading';
	[$f] = $run($words, $files);
	$check('`shows` naming no column of the table is refused, listing them', $has($f, 'says `shows` `heading`, which is not a column of the'
		. ' table. It has: title, body, kind.'), implode(' | ', $f));

	$words = $manifest;
	unset($words['tables']['note']['shows']);
	[$f] = $run($words, $files);
	$check('a table a remove acts on, with no `shows`, is refused: the confirm page names the row (P9-Q10 A)',
		$has($f, '`tables` `note` needs `shows`: the action `drop_note` removes its rows'), implode(' | ', $f));

	// --------------------------------------------------- where forms go
	[$f] = $run($manifest, $with(['pages/notes.cbs' => "{page site}<article>{part form edit_note}</article>{/page}\n"]));
	$check('a change form on a page with no `row` is refused (P9-Q5 A)', $has($f, '`pages` `notes` places the form for `edit_note`, which'
		. ' changes one row of `note`. Such a form goes on that row\'s own page'), implode(' | ', $f));

	$rowWrong = $manifest;
	$rowWrong['pages'][1]['row'] = 'task';
	[$f] = $run($rowWrong, $files);
	$check('... and on a page whose `row` is another table', $has($f, '`pages` `note/#` places the form for `drop_note`, which removes one'
		. ' row of `note`'), implode(' | ', $f));

	$rowWrong['pages'][1]['row'] = 'nope';
	[$f] = $run($rowWrong, $files);
	$check('a page whose `row` is not a declared table is refused', $has($f, '`pages` `note/#` says `row` `nope`, a table install.cbs does'
		. ' not declare'), implode(' | ', $f));

	[$f] = $run($manifest, $with(['pages/notes.cbs' => "{page site}<article>{part form assign}</article>{/page}\n"]));
	$check('a form on a site page whose permission is a project permission is refused', $has($f, '`pages` `notes` places the form for'
		. ' `assign`, whose permission `project.view` is held only in a project'), implode(' | ', $f));
	$check('... and one asking for a person on a site page (P9-Q6 A)', $has($f, 'which asks for `who` (person). A list of people is drawn'
		. ' only on a project page'), implode(' | ', $f));

	$itemInstall = str_replace("    who    person\n", "    who    person\n    about  item\n", $files['install.cbs']);
	$itemWords   = $manifest;
	$itemWords['tables']['task']['fields']['about'] = ['label' => 'About'];
	$itemWords['permissions'][] = ['name' => 'zqka.task.add', 'scope' => 'site', 'label' => 'Add', 'description' => 'Add tasks.'];
	[$f] = $run($itemWords, $with(['install.cbs' => $itemInstall,
		'actions.cbs' => $files['actions.cbs'] . "{action note_task kind add table task fields about allow zqka.task.add log zqka.task.assigned}\n",
		'pages/notes.cbs' => "{page site}<article>{part form note_task}</article>{/page}\n"]));
	$check('an item field on a site page is refused (items come from the page\'s project)', $has($f, 'which asks for `about` (item). A list'
		. ' of items is drawn only on a project page'), implode(' | ', $f));
	$check('... a site permission is accepted there', !$has($f, 'held only in a project'), implode(' | ', $f));

	[$f] = $run($manifest, $with(['pages/notes.cbs' => "{page site}<article>{part form add_notes}</article>{/page}\n"]));
	$check('a form naming an action actions.cbs does not declare is refused, listing them (SheetActions::forms())',
		$has($f, 'zqka/pages/notes.cbs') && $has($f, 'names the action `add_notes`, which the actions do not declare. The actions are:'
		. ' add_note, edit_note, drop_note, assign.'), implode(' | ', $f));

	$noActions = $files;
	unset($noActions['actions.cbs']);
	$noTables = $manifest;
	unset($noTables['tables']);
	[$f] = $run($noTables, $noActions);
	$check('a form with no actions.cbs at all is refused: "No action is declared."', $has($f, 'No action is declared.'), implode(' | ', $f));

	[$f] = $run($manifest, $with(['mail/hello.cbs' => "{page mail}<p>{part form add_note}</p>{/page}\n"]));
	$check('a form in a mail page is refused when read (the mail kind places no part)', $has($f, 'zqka/mail/hello.cbs'), implode(' | ', $f));

	[$f] = $run($manifest, $with(['plugin.cbs' => "{on home.blocks}<p>{part form add_note}</p>{/on}\n"]));
	$check('a form in plugin.cbs is refused when read (a named point places no part)', $has($f, 'zqka/plugin.cbs'), implode(' | ', $f));

	// --------------------------------------------------- elsewhere
	[$f] = $run($manifest, $with(['plugin.cbs' => "{action stray kind add table note fields title allow zqka.note.add}\n"]));
	$check('{action} in plugin.cbs is refused: actions go in actions.cbs', $has($f, 'zqka/plugin.cbs (line 1): {action} blocks go in'
		. ' actions.cbs'), implode(' | ', $f));

	[$f] = $run($manifest, $with(['install.cbs' => $files['install.cbs'] . "\n{field note.title required}\n"]));
	$check('{field} in install.cbs is refused', $has($f, 'zqka/install.cbs (line 12): {field} blocks go in actions.cbs'), implode(' | ', $f));

	// ===================================================== Part 10 step 19a
	require __DIR__ . '/m1-actions-p10.php';

	// ==================================================== Part 10b step 20a
	require __DIR__ . '/m1-actions-p10b.php';
	}
catch (\Throwable $e)
	{
	$check('the section ran to its end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}
finally
	{
	$rmTree($tmp);
	}

echo 'AK ' . $pass . ' ' . $fail . "\n";
