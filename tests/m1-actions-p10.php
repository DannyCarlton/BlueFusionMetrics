<?php
declare(strict_types=1);

/**
 * M1 self-test, section AK, Part 10 step 19a's cases (P10-Q2, Q3, Q5, Q6,
 * Q7 A; findings 4 and 5). Required by tests/m1-actions.php inside its try,
 * with its $check, $has, $read, $perm, $entry, $faultOf, $run, $manifest,
 * $files, $with, $json and $tmp; never run on its own.
 */

use Bfm\Core\Log\Actions;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Modules\ModuleCheck;
use Bfm\Core\Modules\ModuleManifest;
use Bfm\Core\Modules\ModuleTables;
use CodeBaseEngine\SheetParser;

if (!isset($check, $run, $read))
	{
	exit("tests/m1-actions-p10.php is part of tests/m1-actions.php.\n");
	}

// ================================================================ manifest
$logPerm = $perm;
$logPerm['permissions'][] = ['name' => 'zqkm.answer.see_all', 'scope' => 'project', 'label' => 'See all', 'description' => 'All answers.'];
$logPerm['permissions'][] = ['name' => 'zqkm.note.view', 'scope' => 'project', 'label' => 'See notes', 'description' => 'Notes.'];

$ok = $read($logPerm + ['log' => [
	['name' => 'zqkm.note.added', 'says' => 'added the note {thing}'],
	['name' => 'zqkm.note.shown', 'says' => 'showed {thing} to the project', 'feed' => true, 'see' => 'zqkm.note.view'],
	['name' => 'zqkm.note.core', 'says' => 'filed a note', 'feed' => true, 'see' => 'project.view'],
	['name' => 'zqkm.note.off', 'says' => 'tidied the notes', 'feed' => false],
	]]);
$check('log: lines read, by name, with says, feed and see (feed false and see null when not given)', $ok['faults'] === []
	&& ($ok['manifest']['log'] ?? null) === [
		'zqkm.note.added' => ['says' => 'added the note {thing}', 'feed' => false, 'see' => null],
		'zqkm.note.shown' => ['says' => 'showed {thing} to the project', 'feed' => true, 'see' => 'zqkm.note.view'],
		'zqkm.note.core'  => ['says' => 'filed a note', 'feed' => true, 'see' => 'project.view'],
		'zqkm.note.off'   => ['says' => 'tidied the notes', 'feed' => false, 'see' => null],
	], implode(' | ', $ok['faults']) . ' ' . json_encode($ok['manifest']['log'] ?? null));
$check('log: a module without `log` has none', ($read([])['manifest']['log'] ?? null) === []);
$check('log: `log` is a field read today, no longer a later one', in_array('log', ModuleManifest::FIELDS, true)
	&& !in_array('log', ModuleManifest::LATER, true));

$logFault = static fn (array $lines): string => implode(' | ', $read($logPerm + ['log' => $lines])['faults']);
$line     = static fn (array $over): array => $over + ['name' => 'zqkm.note.added', 'says' => 'added a note'];

$check('log: an object rather than a list is refused', str_contains(implode(' | ', $read(['log' => ['a' => 1]])['faults']),
	'`log` must be a list'));
$check('log: 101 lines are refused, 100 read', str_contains($logFault(array_map(static fn (int $n): array =>
	['name' => 'zqkm.n.l' . $n, 'says' => 'x'], range(1, 101))), 'at most 100')
	&& $logFault(array_map(static fn (int $n): array => ['name' => 'zqkm.n.l' . $n, 'says' => 'x'], range(1, 100))) === '');
$check('log: an entry that is not an object is refused', str_contains($logFault(['zqkm.note.added']), '`log` entry 1 must be an object'));
$check('log: a name not of the form thing.verb is refused', str_contains($logFault([$line(['name' => 'zqkm'])]), 'must have a `name`')
	&& str_contains($logFault([$line(['name' => 'zqkm.Note.added'])]), 'must have a `name`'));
$check('log: a name of 101 characters is refused', str_contains($logFault([$line(['name' => 'zqkm.' . str_repeat('a', 96)])]),
	'at most 100 in all'));
$check('log: a name without the module\'s id is refused', str_contains($logFault([$line(['name' => 'other.note.added'])]),
	'must start with this module\'s id and a dot (zqkm.)'));
$check('log: a name twice is refused', str_contains($logFault([$line([]), $line([])]), '`log` names `zqkm.note.added` twice'));
$check('log: another key is refused, listing what it takes', str_contains($logFault([$line(['label' => 'x'])]),
	'has label, which a log line does not take. It takes: name, says, feed, see.'));
$check('log: no `says` is refused', str_contains($logFault([['name' => 'zqkm.note.added']]), 'needs `says`'));
$check('log: `says` of 151 characters is refused, of 150 read', str_contains($logFault([$line(['says' => str_repeat('a', 151)])]),
	'needs `says`') && $logFault([$line(['says' => str_repeat('a', 150)])]) === '');
$check('log: `says` with a line break is refused', str_contains($logFault([$line(['says' => "added\na note"])]), 'needs `says`'));
$check('log: {thing} twice is refused', str_contains($logFault([$line(['says' => 'moved {thing} into {thing}'])]),
	'may hold {thing} (the row\'s name) once'));
$check('log: another {word} is refused', str_contains($logFault([$line(['says' => 'added {title}'])]), 'and no other { or }'));
$check('log: a lone } is refused', str_contains($logFault([$line(['says' => 'added a note }'])]), 'and no other { or }'));
$check('log: `feed` that is not true or false is refused', str_contains($logFault([$line(['feed' => 'yes'])]),
	'`feed` must be true or false'));
$check('log: `see` without feed is refused', str_contains($logFault([$line(['see' => 'project.view'])]), 'says `see` without'));
$check('log: feed without `see` is refused', str_contains($logFault([$line(['feed' => true])]), 'so it needs `see`'));
$check('log: `see` naming no permission of the module is refused', str_contains($logFault([$line(['feed' => true,
	'see' => 'zqkm.nope'])]), '`see` names `zqkm.nope`, which is not in this module\'s `permissions`'));
$check('log: `see` naming no permission at all is refused', str_contains($logFault([$line(['feed' => true, 'see' => 'nope.nope'])]),
	'neither one of this module\'s own permissions nor one of BlueFusionMetrics\' own'));
$check('log: `see` a site permission is refused', str_contains($logFault([$line(['feed' => true, 'see' => 'zqkm.see'])]),
	'`see` must be a project permission'));

// a page's after_remove, a table's see_all
$okPage = $read($perm + ['pages' => [$entry + ['row' => 'note', 'after_remove' => 'notes'], ['path' => 'notes'] + $entry]]);
$check('after_remove: read on the page that gives it, null on the other', $okPage['faults'] === []
	&& array_column($okPage['manifest']['pages'] ?? [], 'after_remove') === ['notes', null], implode(' | ', $okPage['faults']));
$check('after_remove: \"\" (the module\'s own address) is read', $faultOf(['pages' => [$entry + ['after_remove' => '']]]) === '');
$check('after_remove: a path with a number is refused', str_contains($faultOf(['pages' => [$entry + ['after_remove' => 'notes/#']]]),
	'`after_remove` must be the path of another page of this module with no number'));
$check('after_remove: something that is not a path is refused', str_contains($faultOf(['pages' => [$entry + ['after_remove' => 7]]]),
	'`after_remove` must be the path'));

$seeAll = static fn (mixed $value): string => implode(' | ', $read($logPerm + ['tables' => ['answer' => ['see_all' => $value]]])['faults']);
$okSee  = $read($logPerm + ['tables' => ['answer' => ['see_all' => 'zqkm.answer.see_all']]]);
$check('see_all: read, and an entry with only see_all says something', $okSee['faults'] === []
	&& ($okSee['manifest']['tables']['answer'] ?? null) === ['shows' => null, 'fields' => [], 'see_all' => 'zqkm.answer.see_all',
		'page' => null, 'search' => null, 'comments' => false, 'tags' => false, 'files' => false, 'self_reported' => false,
		'label' => 'Answer', 'plural' => 'Answers', 'second_page' => null, 'names' => []],   // $read's labels (Part 14 step 24c); M2 steps 3g, 3i
	implode(' | ', $okSee['faults']));
$check('see_all: not a permission name is refused', str_contains($seeAll('See all'), '`see_all` must name one of this module\'s'));
$check('see_all: core\'s permission is refused (the module\'s own only)', str_contains($seeAll('project.view'),
	'`see_all` names `project.view`, which is not in this module\'s `permissions`'));
$check('see_all: a permission the module does not declare is refused', str_contains($seeAll('zqkm.nope'), 'which is not in this'));

// ================================================================ check()
$p10 = $manifest;
$p10['permissions'][] = ['name' => 'zqka.proj.write', 'scope' => 'project', 'label' => 'Write here', 'description' => 'Write on the board.'];
$p10['permissions'][] = ['name' => 'zqka.answer.all', 'scope' => 'project', 'label' => 'All answers', 'description' => 'See them all.'];
$p10['permissions'][] = ['name' => 'zqka.mine.all', 'scope' => 'site', 'label' => 'All of them', 'description' => 'See them all.'];

[$f] = $run($p10, $files);
$check('check: the base module still passes with Part 10\'s permissions added', $f === [], implode(' | ', $f));

// after_remove (P10-Q2 A)
$m = $p10;
unset($m['pages'][1]['after_remove']);
[$f] = $run($m, $files);
$check('a page placing a remove form without `after_remove` is refused', $has($f, '`pages` `note/#` places the form for `drop_note`, which'
	. ' removes the page\'s own row, so the page needs `after_remove`'), implode(' | ', $f));

$m = $p10;
$m['pages'][0]['after_remove'] = 'notes';
[$f] = $run($m, $files);
$check('`after_remove` on a page placing no remove form is refused', $has($f, '`pages` `notes` says `after_remove`, and places no remove'
	. ' form'), implode(' | ', $f));

$m = $p10;
$m['pages'][1]['after_remove'] = 'lists';
[$f] = $run($m, $files);
$check('`after_remove` naming no page of the module is refused, listing the site pages with no number', $has($f, '`pages` `note/#` says'
	. ' `after_remove` `lists`, which is not a site page of this module with no number. It has: notes.'), implode(' | ', $f));

$m = $p10;
$m['pages'][1]['after_remove'] = 'board';
[$f] = $run($m, $files);
$check('`after_remove` naming a page of the other kind is refused', $has($f, 'says `after_remove` `board`, which is not a site page'),
	implode(' | ', $f));

$m = $p10;
$m['pages'][1]['after_remove'] = '';
$m['pages'][] = ['path' => '', 'sheet' => 'notes.cbs', 'kind' => 'site', 'permission' => 'zqka.see', 'title' => 'Home'];
[$f] = $run($m, $files);
$check('`after_remove` \"\" naming the module\'s own address passes', $f === [], implode(' | ', $f));

// log lines (P10-Q3 A, P10-Q5 A)
$m = $p10;
$m['log'][] = ['name' => 'zqka.note.forgot', 'says' => 'forgot a note'];
[$f] = $run($m, $files);
$check('a log line no action names is refused (a typo)', $has($f, '`log` `zqka.note.forgot` is named by no action'), implode(' | ', $f));

[$f] = $run($p10, $with(['actions.cbs' => str_replace('log     zqka.note.added', 'log     zqka.note.adder', $files['actions.cbs'])]));
$check('an action naming a line module.json lacks is refused, listing them (the engine\'s check with the site\'s list)',
	$has($f, 'names the log entry `zqka.note.adder`, which is not on the site\'s list for these sheets. The list: zqka.note.added,'),
	implode(' | ', $f));

[$f] = $run($p10, $with(['actions.cbs' => str_replace('log     zqka.note.added', 'log     item.created', $files['actions.cbs'])]));
$check('... and one naming core\'s own line is refused the same way', $has($f, 'names the log entry `item.created`'), implode(' | ', $f));

$feedInstall = str_replace("    done   flag\n}", "    done   flag\n    proj   project\n}", $files['install.cbs']);
$feedWords   = $p10;
$feedWords['log'][3] = ['name' => 'zqka.task.assigned', 'says' => 'gave someone a task', 'feed' => true, 'see' => 'zqka.proj.see'];

[$f] = $run($feedWords, $with(['install.cbs' => $feedInstall]));
$check('a feed line for a table with a `project` column, not owned, passes', $f === [], implode(' | ', $f));

[$f] = $run($feedWords, $files);
$check('a feed line for a table with no `project` column is refused', $has($f, '`log` `zqka.task.assigned` says "feed": true, and the'
	. ' action `assign` names it for `task`, which has no `project` column'), implode(' | ', $f));

[$f] = $run($feedWords, $with(['install.cbs' => str_replace("{table task\n", "{table task\n    owned\n", $feedInstall)]));
$check('a feed line for an owned table is refused: owned rows stay out of feeds', $has($f, 'names it for `task`, whose rows belong to one'
	. ' person each (`owned`)'), implode(' | ', $f));

// owned (P8-Q2 A, finding 4)
$ownInstall = str_replace("{table task\n", "{table task\n    owned\n", $files['install.cbs']);
[$f, , $out] = $run($p10, $with(['install.cbs' => $ownInstall]));
$check('a table marked `owned` in its first declaration is accepted now (Part 10)', $f === [], implode(' | ', $f));
$task = array_values(array_filter($out['steps'], static fn (array $s): bool => $s['name'] === 'task'))[0] ?? [];
$check('... its step is owned, and its SQL gives it person_id, NOT NULL, keyed to users ON DELETE CASCADE, indexed with the account',
	($task['owned'] ?? false) === true && str_contains($out['sql']['task'] ?? '', '`person_id` BIGINT UNSIGNED NOT NULL')
	&& preg_match('/KEY `ix_[0-9a-f]{20}` \(`account_id`,`person_id`\)/', $out['sql']['task'] ?? '') === 1
	&& preg_match('/FOREIGN KEY \(`person_id`\) REFERENCES `users` \(`id`\) ON DELETE CASCADE/', $out['sql']['task'] ?? '') === 1,
	$out['sql']['task'] ?? '');
$check('... and `rows own` on it passes the engine\'s check', $run($p10, $with(['install.cbs' => $ownInstall,
	'actions.cbs' => $files['actions.cbs'] . "{action tick kind set table task fields done allow zqka.proj.see rows own log zqka.task.assigned}\n"]))[0]
	=== [], '');

[$f] = $run($p10, $with(['install.cbs' => $files['install.cbs'] . "\n{table task version 2\n    owned\n    add memo text 50\n}\n"]));
$check('`owned` on a numbered step is refused (whether rows are one person\'s is said when the table is made)',
	$has($f, 'step 2 of `task` says `owned`') || $has($f, 'zqka/install.cbs'), implode(' | ', $f));

[$f] = $run($p10, $with(['install.cbs' => str_replace("    done   flag\n}", "    done   flag\n    home   project\n    away   project\n}",
	$files['install.cbs'])]));
$check('a table with two `project` columns is refused (the row\'s project decides its bin, feed and \"see all\")',
	$has($f, '`task` has 2 `project` columns (home, away). A table has at most one'), implode(' | ', $f));

// see_all (P10-Q7 A)
$saWords = $p10;
$saWords['tables']['task']['see_all'] = 'zqka.mine.all';
[$f] = $run($saWords, $with(['install.cbs' => $ownInstall]));
$check('see_all on an owned table with no `project` column, a site permission, passes', $f === [], implode(' | ', $f));

[$f] = $run($saWords, $files);
$check('see_all on a table that is not owned is refused', $has($f, '`tables` `task` says `see_all`, and the table is not marked `owned`'),
	implode(' | ', $f));

[$f] = $run($saWords, $with(['install.cbs' => str_replace("{table task\n", "{table task\n    owned\n", $feedInstall)]));
$check('see_all a site permission on an owned table with a `project` column is refused: it must be a project one',
	$has($f, 'says `see_all` `zqka.mine.all`, a site permission. The table has a `project` column'), implode(' | ', $f));

$saWords['tables']['task']['see_all'] = 'zqka.answer.all';
[$f] = $run($saWords, $with(['install.cbs' => str_replace("{table task\n", "{table task\n    owned\n", $feedInstall)]));
$check('... a project permission there passes', $f === [], implode(' | ', $f));

[$f] = $run($saWords, $with(['install.cbs' => $ownInstall]));
$check('see_all a project permission on an owned table with no `project` column is refused: it must be a site one',
	$has($f, 'a project permission. The table has no `project` column'), implode(' | ', $f));

// finding 5: the log kind <id>_<table> is never one of core's
$dir = $tmp . DIRECTORY_SEPARATOR . 'stored';
mkdir($dir, 0775, true);
file_put_contents($dir . '/module.json', $json(['id' => 'stored', 'name' => 'Stored', 'version' => '1.0.0', 'core' => '0.14.0']));
file_put_contents($dir . '/install.cbs', "{table file\n    name  text 40\n}\n");
$out = ModuleCheck::check($registry, $dir, 'stored', [], [], null, $options);
$check('a table whose log kind would be one of core\'s (stored + file = stored_file) is refused',
	$has($out['faults'], 'the table `file` would be recorded in the site\'s log as `stored_file`'), implode(' | ', $out['faults']));
$check('... core\'s own kinds are listed (finding 5)', in_array('stored_file', ActivityLog::CORE_TYPES, true)
	&& in_array('login_name', ActivityLog::CORE_TYPES, true) && in_array('file_kind', ActivityLog::CORE_TYPES, true));

// ================================================================ the steps
$blocks = SheetParser::parse("{table note\n    title  text 100\n}\n\n{table task\n    owned\n    done  flag\n}\n\n{table note version 2\n"
	. "    add body note\n}\n", 'zqkx/install.cbs');
$steps  = ModuleTables::steps($blocks);
$byName = array_column($steps, null, 'name');

$check('steps: first declarations, then the site\'s bin and added steps per table, then numbered changes (20a: +added)',
	array_column($steps, 'name') === ['note', 'task', 'note+bin', 'note+added', 'task+bin', 'task+added', 'note.2'],
	implode(',', array_column($steps, 'name')));
$check('steps: a table not owned keeps the mark it had before Part 10 (finding 4: every recorded table keeps its mark)',
	($byName['note']['mark'] ?? '') === substr(hash('sha256', (string) json_encode(['note', 1, [['name' => 'title', 'type' => 'text',
		'size' => 100]]])), 0, 12), $byName['note']['mark'] ?? '');
$check('steps: `owned` is in the mark only when there', ($byName['task']['mark'] ?? '') !== ($byName['task']['other'] ?? '')
	&& ($byName['task']['other'] ?? '') === substr(hash('sha256', (string) json_encode(['task', 1, [['name' => 'done', 'type' => 'flag',
		'size' => 0]]])), 0, 12));

$p = ModuleTables::pending($steps, []);
$check('pending: on a new module the tables and the change run; the bin steps come with their tables', $p['pending'] === ['note', 'task',
	'note.2'] && $p['faults'] === [], json_encode($p));

$p = ModuleTables::pending($steps, ['note@' . $byName['note']['mark'], 'task@' . $byName['task']['mark']]);
$check('pending: tables made before Part 10 have their bin and added steps pending, and the change', $p['pending'] === ['note+bin',
	'note+added', 'task+bin', 'task+added', 'note.2'] && $p['faults'] === [], json_encode($p));

$p = ModuleTables::pending($steps, ['note@' . $byName['note']['mark'], 'note+bin@' . $byName['note+bin']['mark'],
	'task@' . $byName['task']['mark'], 'task+bin@' . $byName['task+bin']['mark']]);
$check('pending: tables made before Part 10b have only their added step pending (20a)', $p['pending'] === ['note+added',
	'task+added', 'note.2'] && $p['faults'] === [], json_encode($p));

$p = ModuleTables::pending($steps, ['note@' . $byName['note']['mark'], 'note+bin@' . $byName['note+bin']['mark'],
	'task@' . $byName['task']['other'], 'task+bin@' . $byName['task+bin']['mark']]);
$check('pending: a made table marked owned afterwards is refused by name', $p['faults'] !== [] && str_contains($p['faults'][0],
	'install.cbs marks the table `task` `owned`, and it has already been made on this site without an owner'), json_encode($p));

$plain = ModuleTables::steps(SheetParser::parse("{table task\n    done  flag\n}\n", 'zqkx/install.cbs'));
$p     = ModuleTables::pending($plain, ['task@' . $byName['task']['mark'], 'task+bin@' . $byName['task+bin']['mark']]);
$check('pending: ... and an owned table unmarked', $p['faults'] !== [] && str_contains($p['faults'][0],
	'no longer marks the table `task` `owned`, and it has already been made on this site with an owner'), json_encode($p));

$p = ModuleTables::pending($plain, ['task@' . $plain[0]['mark'], 'task+bin@' . $plain[1]['mark'], 'gone@abc', 'gone+bin@def']);
$check('pending: a table left out is refused once, not again for its bin step', count($p['faults']) === 1
	&& str_contains($p['faults'][0], 'no longer has the table `gone`'), json_encode($p));

$check('missingSiteSteps: the tables recorded without their bin step, sorted', ModuleTables::missingSiteSteps(['task@a', 'note@b',
	'note.2@c', 'task+bin@d', 'task+added@f', 'zed@e']) === ['note', 'zed']);
$check('missingSiteSteps: ... or without their added step (20a)', ModuleTables::missingSiteSteps(['task@a', 'task+bin@d', 'note@b',
	'note+bin@c', 'note+added@g']) === ['task']);
$check('missingSiteSteps: none for a module with no tables', ModuleTables::missingSiteSteps([]) === []);

$sql = ModuleTables::sql('zqkx', $steps, $options);
$check('sql: a table made now has deleted_at, deleted_by_id (users, SET NULL) and the (account, deleted_at) index, then added_by_id, before its times',
	preg_match('/`title` VARCHAR\(100\) NULL,\s+`deleted_at` DATETIME NULL,\s+`deleted_by_id` BIGINT UNSIGNED NULL,\s+`added_by_id` BIGINT UNSIGNED NULL,\s+`created_at`/',
		$sql['note'] ?? '') === 1
	&& preg_match('/FOREIGN KEY \(`deleted_by_id`\) REFERENCES `users` \(`id`\) ON DELETE SET NULL/', $sql['note'] ?? '') === 1
	&& preg_match('/KEY `ix_[0-9a-f]{20}` \(`account_id`,`deleted_at`\)/', $sql['note'] ?? '') === 1, $sql['note'] ?? '');
$check('sql: a table not owned has no person_id', !str_contains($sql['note'] ?? '', 'person_id'));
$check('sql: the bin step is an ALTER adding the same columns, index and key', str_starts_with($sql['note+bin'] ?? '',
	'ALTER TABLE `m_zqkx_note` ADD COLUMN `deleted_at` DATETIME NULL, ADD COLUMN `deleted_by_id` BIGINT UNSIGNED NULL')
	&& str_contains($sql['note+bin'] ?? '', 'ON DELETE SET NULL'), $sql['note+bin'] ?? '');
$check('sql: the owned table\'s person_id comes right after the account', preg_match('/`account_id` BIGINT UNSIGNED NOT NULL,\s+`person_id`/',
	$sql['task'] ?? '') === 1, $sql['task'] ?? '');

// ===================================================== core's list of log lines
$calls = 0;
$acts  = new Actions(null, static function (Actions $a) use (&$calls): void
	{
	$calls++;
	$a->addModule('zqkl', 'zqkl.note.added', 'added the note {thing}', false, null);
	$a->addModule('zqkl', 'zqkl.note.shown', 'showed {thing}', true, 'zqkl.note.view');
	});

$check('Actions: a core action is answered without asking for module lines', $acts->known('item.created') && $calls === 0);
$check('Actions: a module line is known, asked once', $acts->known('zqkl.note.added') && $acts->known('zqkl.note.shown') && $calls === 1);
// Step 19d turned this round: a `feed` line is work (FeedService holds it to
// its own rule), any other is not.
$check('Actions: ... kind module, work only when it asks for feeds (19d), not security, says with {actor} first',
	$acts->kind('zqkl.note.added') === Actions::MODULE_KIND && $acts->isWork('zqkl.note.shown') && !$acts->isWork('zqkl.note.added')
	&& !$acts->isSecurity('zqkl.note.added')
	&& $acts->says('zqkl.note.added') === '{actor} added the note {thing}');
$check('Actions: ... module() gives its module, feed and see; null for core\'s', $acts->module('zqkl.note.shown') === ['module' => 'zqkl',
	'feed' => true, 'see' => 'zqkl.note.view'] && $acts->module('item.created') === null);
$check('Actions: ... the keep-the-log setting may remove them (removable), as core\'s work lines',
	in_array('zqkl.note.added', $acts->removable(), true) && in_array('item.created', $acts->removable(), true)
	&& !in_array('password.changed', $acts->removable(), true));

$refused = static function (callable $fn): string
	{
	try
		{
		$fn();
		}
	catch (\InvalidArgumentException $e)
		{
		return $e->getMessage();
		}

	return '';
	};

$check('Actions: the add path refuses a line not the module\'s', str_contains($refused(static fn () => $acts->addModule('zqkl',
	'item.made', 'x', false, null)), 'must start with "zqkl."'));
$check('Actions: ... one already on the list', str_contains($refused(static fn () => $acts->addModule('zqkl', 'zqkl.note.added', 'x',
	false, null)), 'twice'));
$check('Actions: ... words over two lines', str_contains($refused(static fn () => $acts->addModule('zqkl', 'zqkl.note.x', "a\nb", false,
	null)), 'one line'));
$check('Actions: ... a feed line without see, or see without feed', $refused(static fn () => $acts->addModule('zqkl', 'zqkl.note.y', 'y',
	true, null)) !== '' && $refused(static fn () => $acts->addModule('zqkl', 'zqkl.note.z', 'z', false, 'zqkl.note.view')) !== '');

$broken = new Actions(null, static function (Actions $a): void
	{
	$a->addModule('zqkl', 'zqkl.note.added', 'added a note', false, null);
	throw new \RuntimeException('no database');
	});
$check('Actions: module lines that cannot be read leave none, never half; core\'s still known', !$broken->known('zqkl.note.added')
	&& $broken->known('item.created') && !in_array('zqkl.note.added', $broken->all(), true));
$check('Actions: built with no closure (reservedIds) it holds core\'s lines only', !in_array('zqkl.note.added', (new Actions())->all(), true));
