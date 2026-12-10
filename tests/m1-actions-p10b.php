<?php
declare(strict_types=1);

/**
 * M1 self-test, section AK, Part 10b step 20a's cases (P10b-Q1 to Q10, all
 * A; findings 3, 4 and 7): module.json's `tables` keys page, search,
 * comments, tags and files, and `notify`, read and refused; ModuleCheck's
 * upload rules for them; the steps ModuleTables gives what a table takes
 * (no database: MA makes them on MariaDB). Required by tests/m1-actions.php
 * inside its try, with its $check, $has, $read, $perm, $run and $json;
 * never run on its own.
 */

use Bfm\Core\Modules\ModuleManifest;
use Bfm\Core\Modules\ModuleTables;
use Bfm\Core\Modules\SheetHostBfm;
use CodeBaseEngine\SheetParser;

if (!isset($check, $run, $read, $has))
	{
	exit("tests/m1-actions-p10b.php is part of tests/m1-actions.php.\n");
	}

// ================================================================ manifest
$takes = $read($perm + ['tables' => [
	'lesson' => ['shows' => 'title', 'page' => 'lesson/#', 'search' => ['body', 'summary'], 'comments' => true, 'tags' => true,
		'files' => false],
	'board'  => ['page' => '#', 'search' => []],
	]]);
$check('20a manifest: page, search, comments, tags, files read under `tables`', $takes['faults'] === []
	&& ($takes['manifest']['tables']['lesson'] ?? null) === ['shows' => 'title', 'fields' => [], 'see_all' => null, 'page' => 'lesson/#',
		'search' => ['body', 'summary'], 'comments' => true, 'tags' => true, 'files' => false, 'self_reported' => false,
		'label' => 'Lesson', 'plural' => 'Lessons', 'second_page' => null, 'names' => []]   // $read's labels (Part 14 step 24c); M2 steps 3g, 3i
	&& ($takes['manifest']['tables']['board'] ?? null) === ['shows' => null, 'fields' => [], 'see_all' => null, 'page' => '#',
		'search' => [], 'comments' => false, 'tags' => false, 'files' => false, 'self_reported' => false, 'label' => 'Board', 'plural' => 'Boards',
		'second_page' => null, 'names' => []],
	implode(' | ', $takes['faults']) . ' ' . json_encode($takes['manifest']['tables'] ?? null));

$tf = static fn (array $entry): string => implode(' | ', $read($perm + ['tables' => ['lesson' => $entry]])['faults']);

$check('20a manifest: a `page` not ending in # is refused (it is the row\'s own page)', str_contains($tf(['page' => 'lessons']),
	'`page` must be the path of the row\'s own page'));
$check('20a manifest: a `page` that is no path is refused', str_contains($tf(['page' => 'Lesson/#']), '`page` must be the path')
	&& str_contains($tf(['page' => 5]), '`page` must be the path'));
$check('20a manifest: `search` that is not a list is refused', str_contains($tf(['search' => 'body']), '`search` must be a list'));
$check('20a manifest: `search` of 21 columns is refused, 20 read', str_contains($tf(['search' => array_map(static fn (int $n): string =>
	'c' . $n, range(1, 21))]), 'at most 20') && $tf(['search' => array_map(static fn (int $n): string => 'c' . $n, range(1, 20))]) === '');
$check('20a manifest: `search` naming something that is not a column name is refused', str_contains($tf(['search' => ['Body']]),
	'`search` must list column names'));
$check('20a manifest: `search` naming a column twice is refused', str_contains($tf(['search' => ['body', 'body']]), 'names `body` twice'));
$check('20a manifest: `comments`, `tags`, `files` must be true or false', str_contains($tf(['comments' => 'yes']), '`comments` must be true or false')
	&& str_contains($tf(['tags' => 1]), '`tags` must be true or false') && str_contains($tf(['files' => null]), '`files` must be true or false'));
$check('20a manifest: a table entry\'s other keys are listed with the new ones', str_contains($tf(['thread' => true]),
	'It takes: shows, fields, see_all, page, second_page, search, comments, tags, files, self_reported, label, plural, names.'));

foreach (ModuleManifest::UNDER_TABLES as $key)
	{
	$said = implode(' | ', $read([$key => true])['faults']);
	$check('20a manifest: top-level `' . $key . '` is refused: put it under tables (P10b-Q3 A)', str_contains($said, '`' . $key
		. '` is said per table: put it under tables'), $said);
	}

$check('20a manifest: `notify` is a field read today', in_array('notify', ModuleManifest::FIELDS, true)
	&& !in_array('notify', ModuleManifest::LATER, true) && ModuleManifest::LATER === []);   // `kinds` read since Part 13 step 23b; `words` per kind and table since Part 14 step 24c

$nlog  = ['log' => [['name' => 'zqkm.answer.added', 'says' => 'answered {thing}'], ['name' => 'zqkm.answer.marked', 'says' => 'marked'],
	['name' => 'zqkm.note.added', 'says' => 'added a note']]];
$kindA = ['name' => 'zqkm_finished', 'label' => 'A pupil finished', 'start' => 'now', 'lines' => ['zqkm.answer.added'],
	'who' => ['see_all', 'owner', 'responsible']];
$ok    = $read($perm + $nlog + ['notify' => [$kindA, ['name' => 'zqkm_noted', 'label' => 'New notes', 'start' => 'summary',
	'lines' => ['zqkm.note.added', 'zqkm.answer.marked'], 'who' => ['followers']]]]);
$check('20a notify: kinds read by name, `who` in the fixed order', $ok['faults'] === [] && ($ok['manifest']['notify'] ?? null) === [
	'zqkm_finished' => ['label' => 'A pupil finished', 'start' => 'now', 'lines' => ['zqkm.answer.added'],
		'who' => ['owner', 'responsible', 'see_all']],
	'zqkm_noted'    => ['label' => 'New notes', 'start' => 'summary', 'lines' => ['zqkm.note.added', 'zqkm.answer.marked'],
		'who' => ['followers']],
	], implode(' | ', $ok['faults']) . ' ' . json_encode($ok['manifest']['notify'] ?? null));
$check('20a notify: a module without `notify` has none', ($read([])['manifest']['notify'] ?? null) === []);

$nf = static fn (array $kinds): string => implode(' | ', $read($perm + $nlog + ['notify' => $kinds])['faults']);
$k  = static fn (array $over): array => $over + $kindA;

$check('20a notify: an object, not a list, is refused', str_contains(implode(' | ', $read(['notify' => ['a' => 1]])['faults']),
	'`notify` must be a list'));
$check('20a notify: 11 kinds are refused', str_contains($nf(array_map(static fn (int $n): array => ['name' => 'zqkm_k' . $n] + $kindA,
	range(1, 11))), 'at most 10'));
$check('20a notify: an entry that is not an object is refused', str_contains($nf(['zqkm_finished']), '`notify` entry 1 must be an object'));
$check('20a notify: a name not of the form <id>_words is refused', str_contains($nf([$k(['name' => 'zqkm.finished'])]), 'must have a `name`')
	&& str_contains($nf([$k(['name' => 'zqkm_' . str_repeat('a', 46)])]), 'at most 50 in all'));
$check('20a notify: a name of another module\'s id is refused', str_contains($nf([$k(['name' => 'other_finished'])]),
	'must start with this module\'s id and _ (zqkm_)'));
$coreKind = ModuleManifest::read($json(['id' => 'due', 'name' => 'D', 'version' => '1.0.0', 'core' => '0.14.0',
	'log' => [['name' => 'due.x.y', 'says' => 'did']], 'notify' => [['name' => 'due_changed', 'label' => 'L', 'start' => 'now',
	'lines' => ['due.x.y'], 'who' => ['project']]]]), 'due');
$check('20a notify: one of core\'s kinds by name is refused (module `due`, kind `due_changed`)', str_contains(implode(' | ',
	$coreKind['faults']), 'is one of BlueFusionMetrics\' own kinds of notification'), implode(' | ', $coreKind['faults']));
$check('20a notify: another key is refused, listing what it takes', str_contains($nf([$k(['to' => 'x'])]),
	'It takes: name, label, start, lines, who.'));
$check('20a notify: no label, or one of 101 characters, is refused', str_contains($nf([array_diff_key($kindA, ['label' => 1])]),
	'needs a `label` of 1 to 100') && str_contains($nf([$k(['label' => str_repeat('a', 101)])]), 'needs a `label` of 1 to 100'));
$check('20a notify: a `start` other than now, summary or off is refused', str_contains($nf([$k(['start' => 'daily'])]),
	'needs `start`, the starting choice: now (right away), summary (in the daily summary) or off'));
$check('20a notify: `lines` empty, or 21, is refused', str_contains($nf([$k(['lines' => []])]), 'needs `lines`')
	&& str_contains($nf([$k(['lines' => array_fill(0, 21, 'zqkm.note.added')])]), 'needs `lines`'));
$check('20a notify: a line the module\'s `log` lacks is refused, listing the lines', str_contains($nf([$k(['lines' => ['zqkm.answer.gone']])]),
	'`lines` names `zqkm.answer.gone`, which is not one of this module\'s `log` lines. It has: zqkm.answer.added, zqkm.answer.marked,'
	. ' zqkm.note.added.'));
$check('20a notify: a line named twice is refused', str_contains($nf([$k(['lines' => ['zqkm.answer.added', 'zqkm.answer.added']])]),
	'names `zqkm.answer.added` twice'));
$check('20a notify: `who` empty is refused', str_contains($nf([$k(['who' => []])]), 'needs `who`'));
$check('20a notify: `who` naming another word is refused, listing the five', str_contains($nf([$k(['who' => ['teacher']])]),
	'`who` names `teacher`. It may name: followers, project, owner, responsible, see_all.'));
$check('20a notify: `who` naming one twice is refused', str_contains($nf([$k(['who' => ['owner', 'owner']])]), '`who` names `owner` twice'));
$check('20a notify: a kind named twice is refused', str_contains($nf([$kindA, $k(['lines' => ['zqkm.note.added']])]),
	'`notify` names `zqkm_finished` twice'));
$check('20a notify: a line feeding two kinds is refused (a person is told once about each change)', str_contains($nf([$kindA,
	$k(['name' => 'zqkm_again'])]), '`notify` `zqkm_again` and `zqkm_finished` are both fed by `zqkm.answer.added`'));

// ================================================================ check()
$lm = [
	'permissions' => [
		['name' => 'zqka.see', 'scope' => 'site', 'label' => 'See', 'description' => 'See it.'],
		['name' => 'zqka.proj.see', 'scope' => 'project', 'label' => 'See here', 'description' => 'See lessons.'],
		['name' => 'zqka.lesson.add', 'scope' => 'project', 'label' => 'Write', 'description' => 'Write lessons.'],
		['name' => 'zqka.answer.all', 'scope' => 'project', 'label' => 'All answers', 'description' => 'See every answer.'],
		],
	'pages'  => [
		['path' => 'lessons', 'sheet' => 'lessons.cbs', 'kind' => 'project', 'permission' => 'zqka.proj.see', 'title' => 'Lessons'],
		['path' => 'lesson/#', 'sheet' => 'lesson.cbs', 'kind' => 'project', 'permission' => 'zqka.proj.see', 'title' => 'A lesson',
			'row' => 'lesson'],
		],
	'log'    => [
		['name' => 'zqka.lesson.added', 'says' => 'added the lesson {thing}'],
		['name' => 'zqka.lesson.changed', 'says' => 'changed the lesson {thing}'],
		],
	'tables' => [
		'lesson' => ['shows' => 'title', 'page' => 'lesson/#', 'search' => ['body'], 'comments' => true, 'tags' => true, 'files' => true,
			'fields' => ['title' => ['label' => 'Title'], 'body' => ['label' => 'Body'], 'course' => ['label' => 'Course']]],
		],
	];

$lf = [
	'install.cbs'      => "{table lesson\n    title  text 100\n    body   note\n    course project\n}\n",
	'actions.cbs'      => "{action add_lesson kind add table lesson fields title, body, course allow zqka.lesson.add log zqka.lesson.added}\n\n"
		. "{action edit_lesson kind change table lesson fields title, body allow zqka.lesson.add rows any log zqka.lesson.changed}\n",
	'pages/lessons.cbs' => "{page project}<article>{part form add_lesson}</article>{/page}\n",
	'pages/lesson.cbs'  => "{page project}<article>{part form edit_lesson}{part comments}{part tags}{part files}</article>{/page}\n",
	];

$swap = static fn (array $files, array $over): array => $over + $files;

[$f, $review, $out] = $run($lm, $lf);
$check('20a check: a table taking search, comments, tags and files, with its page and parts, passes', $f === [], implode(' | ', $f));
$check('20a check: ... its steps: the table, the every-table steps, then what it takes, in order', array_column($out['steps'], 'name') === [
	'lesson', 'lesson+bin', 'lesson+added', 'lesson+closing', 'lesson+comments', 'lesson+seen', 'lesson+tagkey', 'lesson+tags',
	'lesson+files', 'lesson+follows'], implode(',', array_column($out['steps'], 'name')));
$check('20a check: ... a new module runs the table and each of them (the every-table steps come with the table)', $out['pending'] === [
	'lesson', 'lesson+closing', 'lesson+comments', 'lesson+seen', 'lesson+tagkey', 'lesson+tags', 'lesson+files', 'lesson+follows'],
	implode(',', $out['pending']));
$check('20a check: ... the review lists the five link tables as made, with their columns', array_column($review['tables'] ?? [], 'name') === [
	'm_zqka_lesson', 'm_zqka_lesson_comments', 'm_zqka_lesson_seen', 'm_zqka_lesson_tags', 'm_zqka_lesson_files', 'm_zqka_lesson_follows']
	&& array_column($review['tables'], 'new') === [true, true, true, true, true, true]
	&& ($review['tables'][1]['columns'] ?? null) === ['comment_id', 'kind', 'row_id'], json_encode($review['tables'] ?? null));

// ------------------------------------------------- Q1, Q2: project, owned
$noProject = $lm;
unset($noProject['tables']['lesson']['fields']['course']);
[$f] = $run($noProject, $swap($lf, ['install.cbs' => "{table lesson\n    title  text 100\n    body   note\n}\n",
	'actions.cbs' => str_replace('fields title, body, course', 'fields title, body', $lf['actions.cbs'])]));
$check('20a Q1: a table with no `project` column taking search, comments, tags, files is refused',
	$has($f, 'zqka/module.json: `tables` `lesson` takes search, comments, tags, files, and the table has no `project` column'),
	implode(' | ', $f));
$check('20a Q1: ... and its page must then be a site page', $has($f, 'says `page` `lesson/#`, which is not a site page of this module'),
	implode(' | ', $f));

[$f] = $run($lm, $swap($lf, ['install.cbs' => "{table lesson\n    owned\n    title  text 100\n    body   note\n    course project\n}\n"]));
$check('20a Q2: an `owned` table taking any of them is refused', $has($f, '`tables` `lesson` takes search, comments, tags, files, and its'
	. ' rows belong to one person each (`owned`)'), implode(' | ', $f));

$noShows = $lm;
unset($noShows['tables']['lesson']['shows']);
[$f] = $run($noShows, $lf);
$check('20a: a table taking them needs `shows` (the row\'s name in results, tag pages, file lists)',
	$has($f, '`tables` `lesson` takes search, comments, tags, files, so it needs `shows`'), implode(' | ', $f));

// ------------------------------------------------- finding 3: kind of 40
$long = static function (int $length) use ($lm, $lf, $run): array
	{
	$name = 'lesson' . str_repeat('x', $length - 6);
	$m    = json_decode(str_replace(['lesson/#', '"lesson"', 'zqka.lesson.', 'lesson.cbs'], [$name . '/#', '"' . $name . '"',
		'zqka.' . $name . '.', $name . '.cbs'], (string) json_encode($lm, JSON_UNESCAPED_SLASHES)), true);
	$m['tables'] = [$name => $lm['tables']['lesson'] + []];
	$m['tables'][$name]['page'] = $name . '/#';
	$files = [];

	foreach ($lf as $path => $text)
		{
		$files[str_replace('lesson.cbs', $name . '.cbs', $path)] = str_replace(['{table lesson', 'table lesson ', 'zqka.lesson.'],
			['{table ' . $name, 'table ' . $name . ' ', 'zqka.' . $name . '.'], $text);
		}

	return $run($m, $files);
	};

// The test's module ids are five characters (zqkaa), so a table of 34 makes a kind of 40.
[$f] = $long(34);
$check('20a finding 3: a table whose kind <id>_<table> is 40 characters takes them', $f === [], implode(' | ', $f));
[$f] = $long(35);
$check('20a finding 3: ... one of 41 is refused, naming the limit', $has($f, 'characters. A table that takes any of these may have a kind'
	. ' (the module\'s id, _ and the table\'s name) of at most 40'), implode(' | ', $f));

// ------------------------------------------------- Q4: page
$m = $lm;
unset($m['tables']['lesson']['page']);
[$f] = $run($m, $lf);
$check('20a Q4: a table taking them with no `page` is refused, saying what it is', $has($f, 'so it needs `page`: the path of the row\'s'
	. ' own project page'), implode(' | ', $f));

$m = $lm;
$m['tables']['lesson']['page'] = 'lessons/#';
[$f] = $run($m, $lf);
$check('20a Q4: a `page` that is not one of the module\'s pages is refused', $has($f, 'says `page` `lessons/#`, which is not a project page'),
	implode(' | ', $f));

$m = $lm;
$m['pages'][] = ['path' => 'other/#', 'sheet' => 'lessons.cbs', 'kind' => 'project', 'permission' => 'zqka.proj.see', 'title' => 'Other'];
$m['tables']['lesson']['page'] = 'other/#';
[$f] = $run($m, $lf);
$check('20a Q4: a `page` whose `row` is not the table is refused', $has($f, 'says `page` `other/#`, whose `row` is not given. The row\'s'
	. ' own page says "row": "lesson"'), implode(' | ', $f));

$m = $lm;
$m['tables']['lesson'] = ['shows' => 'title', 'page' => 'lesson/#'] + array_intersect_key($lm['tables']['lesson'], ['fields' => 1]);
[$f] = $run($m, $swap($lf, ['pages/lesson.cbs' => "{page project}<article>{part form edit_lesson}</article>{/page}\n"]));
$check('20a Q4: `page` on a table taking none is refused', $has($f, '`tables` `lesson` says `page`, and its rows take none of search,'
	. ' comments, tags, files or notifications'), implode(' | ', $f));
$m['tables']['lesson'] = array_diff_key($m['tables']['lesson'], ['page' => 1]);
[$f, , $o] = $run($m, $swap($lf, ['pages/lesson.cbs' => "{page project}<article>{part form edit_lesson}</article>{/page}\n"]));
$check('20a: ... and without it, the table takes nothing: only its own and the every-table steps', $f === []
	&& array_column($o['steps'], 'name') === ['lesson', 'lesson+bin', 'lesson+added'], implode(' | ', $f));

// ------------------------------------------------- search columns
$m = $lm;
$m['tables']['lesson']['search'] = ['bodies'];
[$f] = $run($m, $lf);
$check('20a search: a column the table lacks is refused', $has($f, '`search` names `bodies`, which is not a column of the table'), implode(' | ', $f));
$m['tables']['lesson']['search'] = ['course'];
[$f] = $run($m, $lf);
$check('20a search: a column that is not text or note is refused', $has($f, '`search` names `course`, a project column. Search reads words'),
	implode(' | ', $f));
$m['tables']['lesson']['search'] = ['title'];
[$f] = $run($m, $lf);
$check('20a search: `shows` itself is refused (always the title)', $has($f, '`search` names `title`, the table\'s `shows`, which is always'
	. ' searched'), implode(' | ', $f));

// ------------------------------------------------- Q5: the parts
[$f] = $run($lm, $swap($lf, ['pages/lesson.cbs' => "{page project}<article>{part form edit_lesson}{part comments}{part files}</article>{/page}\n"]));
$check('20a Q5: a part the table takes, missing from its page, is refused', $has($f, '`tables` `lesson` takes tags, and its page'
	. ' `lesson/#` places no {part tags}'), implode(' | ', $f));

[$f] = $run($lm, $swap($lf, ['pages/lessons.cbs' => "{page project}<article>{part form add_lesson}{part comments}</article>{/page}\n"]));
$check('20a Q5: a part on another page is refused', $has($f, '`pages` `lessons` places {part comments}. It goes only on the row\'s own'
	. ' page of a table that takes comments'), implode(' | ', $f));

[$f] = $run($lm, $swap($lf, ['pages/lesson.cbs' => str_replace('{part comments}', '{part comments}{part comments}', $lf['pages/lesson.cbs'])]));
$check('20a Q5: a part placed twice is refused', $has($f, '`pages` `lesson/#` places {part comments} 2 times; once is the most'), implode(' | ', $f));

$m = $lm;
$m['tables']['lesson']['files'] = false;
[$f] = $run($m, $lf);
$check('20a Q5: {part files} on the page of a table that takes no files is refused', $has($f, '`pages` `lesson/#` places {part files}'),
	implode(' | ', $f));

$m = $lm;
$m['pages'][] = ['path' => 'about', 'sheet' => 'about.cbs', 'kind' => 'site', 'permission' => 'zqka.see', 'title' => 'About'];
[$f] = $run($m, $swap($lf, ['pages/about.cbs' => "{page site}<article>{part comments}</article>{/page}\n"]));
$check('20a Q5: a part on a site page is refused when read (project pages only)', $has($f, 'zqka/pages/about.cbs')
	&& $has($f, '`comments` is not a part of {page site}'), implode(' | ', $f));

// M2 Part 3 step 3g: `link` on both kinds since, not a thing part. M2 Part 5 step 5b: `quiz_check` on project pages, not a thing part.
// M2 Part 6 step 6a: `import`, and Part 7 step 7a: `add_members`, project pages only, not thing parts.
$check('20a Q5: the three parts are the host\'s, on project pages only', SheetHostBfm::THING_PARTS === ['comments', 'tags', 'files']
	&& array_keys(SheetHostBfm::PAGES['project']['parts']) === ['form', 'comments', 'tags', 'files', 'link', 'quiz_check', 'import',
	'add_members']
	&& array_keys(SheetHostBfm::PAGES['site']['parts']) === ['form', 'link']);

// ------------------------------------------------- Q10: no project change
$m = $lm;
[$f] = $run($m, $swap($lf, ['actions.cbs' => str_replace('kind change table lesson fields title, body', 'kind change table lesson fields'
	. ' title, body, course', $lf['actions.cbs'])]));
$check('20a Q10: a change action writing the project of a table taking comments, tags or files is refused',
	$has($f, 'zqka/actions.cbs (line 3): the action `edit_lesson` writes `course`, the project of a row that takes comments, tags, files'),
	implode(' | ', $f));

$m = $lm;
$m['tables']['lesson'] = array_diff_key($lm['tables']['lesson'], ['comments' => 1, 'tags' => 1, 'files' => 1]);
[$f] = $run($m, $swap($lf, ['actions.cbs' => str_replace('kind change table lesson fields title, body', 'kind change table lesson fields'
	. ' title, body, course', $lf['actions.cbs']), 'pages/lesson.cbs' => "{page project}<article>{part form edit_lesson}</article>{/page}\n"]));
$check('20a Q10: ... a table taking search alone may move its rows', $f === [], implode(' | ', $f));

// ------------------------------------------------- the site's link tables' names
[$f] = $run($lm, $swap($lf, ['install.cbs' => $lf['install.cbs'] . "\n{table lesson_tags\n    name  text 20\n}\n"]));
$check('20a: a declared table named as one of the site\'s link tables is refused', $has($f, 'the table `lesson_tags` has the name of the'
	. ' site\'s own table for `lesson`, which takes tags'), implode(' | ', $f));

// ------------------------------------------------- Q8: notify, who
$nm = $lm;
$nm['log'][] = ['name' => 'zqka.answer.added', 'says' => 'answered'];
$nm['pages'][] = ['path' => 'answer/#', 'sheet' => 'answer.cbs', 'kind' => 'project', 'permission' => 'zqka.proj.see', 'title' => 'An answer',
	'row' => 'answer'];
$nm['tables']['answer'] = ['fields' => ['score' => ['label' => 'Score']], 'see_all' => 'zqka.answer.all', 'page' => 'answer/#'];
$nm['notify'] = [
	['name' => 'zqka_lessons', 'label' => 'New lessons', 'start' => 'summary', 'lines' => ['zqka.lesson.added'], 'who' => ['followers', 'project']],
	['name' => 'zqka_answered', 'label' => 'A pupil answered', 'start' => 'now', 'lines' => ['zqka.answer.added'],
		'who' => ['owner', 'responsible', 'see_all', 'followers']],
	];
$nf2 = $swap($lf, [
	'install.cbs'     => $lf['install.cbs'] . "\n{table answer\n    owned\n    course project\n    score  count\n}\n",
	'actions.cbs'     => $lf['actions.cbs'] . "\n{action answer kind add table answer fields score allow zqka.proj.see log zqka.answer.added}\n",
	'pages/answer.cbs' => "{page project}<article>An answer</article>{/page}\n",
	]);

[$f, , $o] = $run($nm, $nf2);
$check('20a Q8: notify kinds whose `who` suits their tables pass (an owned table: owner, responsible, see_all)', $f === [], implode(' | ', $f));
$check('20a Q8: ... a table whose lines feed a kind gets follows, and nothing else it does not take', in_array('answer+follows',
	array_column($o['steps'], 'name'), true) && !in_array('answer+comments', array_column($o['steps'], 'name'), true), implode(',',
	array_column($o['steps'], 'name')));

$bad = $nm;
$bad['notify'][0]['who'] = ['owner', 'see_all'];
[$f] = $run($bad, $nf2);
$check('20a Q8: owner on a table that is not owned is refused', $has($f, '`notify` `zqka_lessons` tells `owner`, and its line'
	. ' `zqka.lesson.added` is written for `lesson`, whose rows are not one person\'s'), implode(' | ', $f));
$check('20a Q8: ... and see_all', $has($f, '`notify` `zqka_lessons` tells `see_all`, and its line'), implode(' | ', $f));

$bad = $nm;
unset($bad['tables']['answer']['see_all']);
[$f] = $run($bad, $nf2);
$check('20a Q8: see_all on an owned table that says no `see_all` is refused', $has($f, 'tells `see_all`, and its line `zqka.answer.added`'
	. ' is written for `answer`, which says no `see_all`'), implode(' | ', $f));

$bad = $nm;
$bad['pages'][2]['kind'] = 'site';
$bad['pages'][2]['permission'] = 'zqka.see';
unset($bad['tables']['answer']['see_all']);
$bad['notify'][1]['who'] = ['owner', 'project'];
[$f] = $run($bad, $swap($nf2, ['install.cbs' => $lf['install.cbs'] . "\n{table answer\n    owned\n    score  count\n}\n",
	'pages/answer.cbs' => "{page site}<article>An answer</article>{/page}\n"]));
$check('20a Q8: project on a table with no `project` column is refused', $has($f, 'tells `project`, and its line `zqka.answer.added` is'
	. ' written for `answer`, which has no `project` column'), implode(' | ', $f));
$check('20a Q4: ... whose page is then a site page (no project to open it in)', !$has($f, 'which is not a site page'), implode(' | ', $f));

$bad = $nm;
unset($bad['tables']['answer']['page']);
[$f] = $run($bad, $nf2);
$check('20a Q4: a table whose lines feed a kind needs `page`', $has($f, '`tables` `answer` takes notifications, so it needs `page`'),
	implode(' | ', $f));

// ================================================================ the steps (no database)
$blocks = SheetParser::parse("{table lesson\n    title  text 100\n}\n\n{table lesson version 2\n    add course project\n}\n",
	'zqkx/install.cbs');
$all    = ['lesson' => ['comments' => true, 'tags' => true, 'files' => true, 'follows' => true]];
$steps  = ModuleTables::steps($blocks, $all);
$byName = array_column($steps, null, 'name');

$check('20a steps: what a table takes runs after its numbered changes (the tag key needs a `project` column step 2 adds)',
	array_column($steps, 'name') === ['lesson', 'lesson+bin', 'lesson+added', 'lesson.2', 'lesson+closing', 'lesson+comments', 'lesson+seen',
	'lesson+tagkey', 'lesson+tags', 'lesson+files', 'lesson+follows'], implode(',', array_column($steps, 'name')));
$check('20a steps: the tag steps carry the project column', ($byName['lesson+tags']['project'] ?? null) === 'course'
	&& ($byName['lesson+tagkey']['project'] ?? null) === 'course' && array_key_exists('project', $byName['lesson+files'] ?? [])
	&& $byName['lesson+files']['project'] === null);

$threw = false;

try
	{
	ModuleTables::steps(SheetParser::parse("{table lesson\n    title  text 100\n}\n", 'zqkx/install.cbs'), ['lesson' => ['tags' => true]]);
	}
catch (\InvalidArgumentException)
	{
	$threw = true;
	}

$check('20a steps: tags on a table with no `project` column is the caller\'s fault (ModuleCheck refuses it first)', $threw);

$made = ['lesson@' . $byName['lesson']['mark'], 'lesson+bin@' . $byName['lesson+bin']['mark'], 'lesson+added@' . $byName['lesson+added']['mark'],
	'lesson.2@' . $byName['lesson.2']['mark']];
$p = ModuleTables::pending($steps, $made);
$check('20a pending: a table already made gains what it now takes', $p['pending'] === ['lesson+closing', 'lesson+comments', 'lesson+seen',
	'lesson+tagkey', 'lesson+tags', 'lesson+files', 'lesson+follows'] && $p['faults'] === [], json_encode($p));

$taken = array_merge($made, array_map(static fn (string $n): string => $n . '@' . $byName[$n]['mark'], ['lesson+closing',
	'lesson+comments', 'lesson+seen', 'lesson+tagkey', 'lesson+tags', 'lesson+files', 'lesson+follows']));
$p = ModuleTables::pending(ModuleTables::steps($blocks, ['lesson' => ['comments' => true, 'follows' => true]]), $taken);
$check('20a pending: taking tags or files back is refused once each, by name', $p['pending'] === [] && count($p['faults']) === 2
	&& str_contains($p['faults'][0], 'module.json no longer says that `lesson` takes tags, and this site has already made the site\'s key for'
	. ' tags on `lesson`') && str_contains($p['faults'][1], 'takes files'), json_encode($p));

$p = ModuleTables::pending(ModuleTables::steps(SheetParser::parse("{table other\n    title  text 9\n}\n", 'zqkx/install.cbs')), $taken);
$check('20a pending: a table left out is refused for the table only, not again for what it took', count($p['faults']) === 2
	&& str_contains($p['faults'][0], 'no longer has the table `lesson`') && str_contains($p['faults'][1], 'no longer has step 2 of `lesson`'),
	json_encode($p));

$check('20a missingSiteSteps: use steps are not every-table steps', ModuleTables::missingSiteSteps($taken) === []);

$sql = ModuleTables::sql('zqkx', $steps, $options);
$check('20a sql: the added step adds the column, its index and its key (users, SET NULL)', str_starts_with($sql['lesson+added'] ?? '',
	'ALTER TABLE `m_zqkx_lesson` ADD COLUMN `added_by_id` BIGINT UNSIGNED NULL, ADD KEY `ix_')
	&& str_contains($sql['lesson+added'] ?? '', 'FOREIGN KEY (`added_by_id`) REFERENCES `users` (`id`) ON DELETE SET NULL'), $sql['lesson+added'] ?? '');
$check('20a sql: the closing step adds the two columns and the key', str_starts_with($sql['lesson+closing'] ?? '', 'ALTER TABLE'
	. ' `m_zqkx_lesson` ADD COLUMN `comments_closed_at` DATETIME NULL, ADD COLUMN `comments_closed_by_id` BIGINT UNSIGNED NULL, ADD CONSTRAINT')
	&& str_contains($sql['lesson+closing'] ?? '', 'ON DELETE SET NULL'), $sql['lesson+closing'] ?? '');
$check('20a sql: the tag key is a unique key on (id, the project column) alone', preg_match('/\AALTER TABLE `m_zqkx_lesson` ADD UNIQUE KEY'
	. ' `uq_[0-9a-f]{20}` \(`id`,`course`\)\z/', $sql['lesson+tagkey'] ?? '') === 1, $sql['lesson+tagkey'] ?? '');
$check('20a sql: the comment links: kind held by a CHECK, (comment_id, kind) to comments, the row RESTRICT',
	str_starts_with($sql['lesson+comments'] ?? '', 'CREATE TABLE `m_zqkx_lesson_comments`')
	&& str_contains($sql['lesson+comments'] ?? '', "CHECK (`kind` = 'zqkx_lesson')")
	&& str_contains($sql['lesson+comments'] ?? '', 'FOREIGN KEY (`comment_id`,`kind`) REFERENCES `comments` (`id`,`kind`) ON DELETE CASCADE')
	&& str_contains($sql['lesson+comments'] ?? '', 'FOREIGN KEY (`row_id`) REFERENCES `m_zqkx_lesson` (`id`) ON DELETE RESTRICT'),
	$sql['lesson+comments'] ?? '');
$check('20a sql: the tag links: the row and its project to the table (id, course)', str_contains($sql['lesson+tags'] ?? '',
	'FOREIGN KEY (`row_id`,`project_id`) REFERENCES `m_zqkx_lesson` (`id`,`course`) ON DELETE CASCADE'), $sql['lesson+tags'] ?? '');

// Every name in every statement within MySQL's 64, at the longest table a
// kind of 40 allows (m_ + 40 characters).
$longest = SheetParser::parse('{table ' . str_repeat('t', 35) . "\n    title  text 9\n    course project\n}\n", 'zqkx/install.cbs');
$tooLong = [];

foreach (ModuleTables::sql('zqkx', ModuleTables::steps($longest, [str_repeat('t', 35) => $all['lesson']]), $options) as $statement)
	{
	preg_match_all('/`([^`]+)`/', $statement, $names);

	foreach ($names[1] as $name)
		{
		if (strlen($name) > 64)
			{
			$tooLong[] = $name;
			}
		}
	}

$check('20a sql: every table, key and index name stays within 64 at the longest kind allowed', $tooLong === [], implode(', ', $tooLong));
