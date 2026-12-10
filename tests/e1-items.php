<?php
declare(strict_types=1);

/**
 * E1 self-test, section RI (E1-BUILDPLAN.md Part 4): milestones, task lists
 * and tasks as items, and the comments on them (Q6 A, Q9 A). Included by
 * bin/e1-selftest.php, which supplies $check, $pp (a PDO on the test
 * database), $ppDatabase, $upload and $basePath.
 *
 *   RI-A  levels: "Milestone, Task list, Task" with "Without a milestone",
 *         or "Task list, Task" with no milestones; siblings in ProjectPier's
 *         order (milestones by due day, lists and tasks by their order;
 *         "Tickets" last, Part 7), read through the site's own item list
 *   RI-B  each item as ProjectPier had it: dates made and by whom, start
 *         and due days, notes (priority, score, goal; CR LF made LF; cut
 *         at 20,000), done with its date and who, each its own click, a
 *         done list with open work beneath it
 *   RI-C  who each is for: kept, by the Owner on the item's made date; one
 *         who was not a member shows as lost on the site's item list
 *   RI-D  comments on them: in order, their authors and dates, linked to
 *         their item; nothing sent, no log lines but the import's
 *   RI-E  strict levels on every row of the account
 *   RI-F  the site's own services work on what was imported: reopening a
 *         done milestone reopens that milestone only
 *   RI-G  an item that fails its row check fails its project: nothing of
 *         it is left, the projects under it are not made, the run goes on
 *   RI-H  the old_ variant (latin1, files in the database) gives the same
 *
 * Makes throwaway accounts (slug selftest-e1ri-...) and removes them, and the
 * report folders it made, at the end.
 */

use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Cli\ToolContext;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Import\ProjectPier\Importer;
use Bfm\Core\Import\ProjectPier\Planner;
use Bfm\Core\Import\ProjectPier\SiteFacts;
use Bfm\Core\Import\ProjectPier\Source;

require_once dirname(__DIR__) . '/tests/E1PpFixture.php';
require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';

$riCfg  = bfm_config();
$riDb   = (array) ($riCfg['db'] ?? []);
$riUrl  = (string) ($riCfg['app']['url'] ?? 'http://localhost');
$riHost = strtolower((string) parse_url($riUrl, PHP_URL_HOST));
$riSite = new PDO('mysql:host=' . ($riDb['host'] ?? '127.0.0.1') . ';port=' . (int) ($riDb['port'] ?? 3306) . ';dbname=' . ($riDb['database'] ?? '') . ';charset=utf8mb4',
	(string) ($riDb['username'] ?? ''), (string) ($riDb['password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$riSite->exec("SET time_zone = '+00:00'");

$riImports  = $basePath . '/storage/imports';
$riHad      = is_dir($riImports) ? (glob($riImports . '/projectpier-*', GLOB_ONLYDIR) ?: []) : [];
$riAccounts = [];
$riIni      = $upload . '-ri-%s.ini';

$riRm = static function (string $dir) use (&$riRm): void
	{
	foreach (scandir($dir) ?: [] as $f)
		{
		if ($f !== '.' && $f !== '..')
			{
			is_dir($dir . '/' . $f) ? $riRm($dir . '/' . $f) : unlink($dir . '/' . $f);
			}
		}

	rmdir($dir);
	};

// A throwaway account with an Owner, anna@<host> and Olive (matched by email), as section RP's.
$riAccount = static function (string $name) use ($riSite, $riHost, &$riAccounts): array
	{
	$slug = 'selftest-e1ri-' . bin2hex(random_bytes(3));
	$riSite->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')->execute(['n' => $name, 's' => $slug, 'z' => 'America/Chicago']);
	$id           = (int) $riSite->lastInsertId();
	$riAccounts[] = $id;
	$roles        = bfm_selftest_seed($riSite, $id);
	$add          = static function (string $login, string $display, ?string $contact, bool $owner) use ($riSite, $id, $roles): int
		{
		$riSite->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, contact_email, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :c, :lim, :o, 1, NOW())')->execute(['a' => $id, 'l' => $login, 'd' => $display,
			'h' => PasswordHasher::hash('a long test password for e1'), 'c' => $contact, 'lim' => $roles['full'], 'o' => $owner ? 1 : 0]);

		return (int) $riSite->lastInsertId();
		};

	return ['id' => $id, 'slug' => $slug, 'roles' => $roles, 'owner' => $add('owner@' . $riHost, 'Test Owner', 'owner@' . $riHost, true),
		'anna' => $add('anna@' . $riHost, 'Anna Here', null, false), 'olive' => $add('olive.here@' . $riHost, 'Olive Here', 'olive@pp.example', false)];
	};

$riRun = static function (array $args) use ($basePath): array
	{
	$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($basePath . '/bin/projectpier-import.php');

	foreach ($args as $a)
		{
		$cmd .= ' ' . escapeshellarg($a);
		}

	exec($cmd . ' 2>&1', $out, $code);

	return [$code, implode("\n", $out)];
	};

$riSettings = static function (string $px) use ($riDb, $ppDatabase, $upload, $riIni): string
	{
	$f = sprintf($riIni, $px);
	file_put_contents($f, 'host = ' . ($riDb['host'] ?? '127.0.0.1') . "\nport = " . (int) ($riDb['port'] ?? 3306) . "\ndatabase = {$ppDatabase}\nuser = "
		. ($riDb['username'] ?? '') . "\npassword = \"" . ($riDb['password'] ?? '') . "\"\nprefix = {$px}\n" . ($px === 'pp_' ? "upload = {$upload}\n" : ''));

	return $f;
	};

$riOne = static function (string $sql, array $args = []) use ($riSite): mixed
	{
	$st = $riSite->prepare($sql);
	$st->execute($args);

	return $st->fetchColumn();
	};

// Imported project ids by plan key, and imported people by ProjectPier id.
$riIds = static function (int $a) use ($riSite): array
	{
	$pid = [];
	$who = [];

	foreach ($riSite->query("SELECT setting_key, setting_value FROM settings WHERE account_id = {$a} AND setting_key LIKE 'import.projectpier.%'")->fetchAll() as $s)
		{
		$v = json_decode((string) $s['setting_value'], true);

		if (str_starts_with((string) $s['setting_key'], SiteFacts::KEY_PROJECT))
			{
			$pid[(string) $v['key']] = (int) substr((string) $s['setting_key'], strlen(SiteFacts::KEY_PROJECT));
			}
		else
			{
			$who[(int) $v['pp']] = (int) substr((string) $s['setting_key'], strlen(SiteFacts::KEY_PERSON));
			}
		}

	return [$pid, $who];
	};

// One project's items in reading order, as the site's own item list draws them: "depth:title".
$riTree = static function (ToolContext $ctx, int $projectId): array
	{
	return array_map(static fn (array $r): string => $r['depth'] . ':' . mb_substr($r['title'], 0, 24, 'UTF-8'), $ctx->items()->tree($projectId)['items']);
	};

$riWant = [
	'project:1' => ['0:Budget review', '1:Salaries', '2:Agree the rates', '0:Launch', '1:Design', '2:Wireframes', '2:Pick colours', '0:Content freeze', '1:Build',
		'2:Build the templates', '2:Long task text that goes', '0:Without a milestone', '1:Loose ends', '2:Fix the favicon', '1:Private list', '2:Private task',
		'0:Tickets', '1:Login broken', '1:Add a search box', '1:Owner-only ticket'],
	'project:2' => ['0:Phase 2 start', '1:Phase 2 tasks', '2:Plan phase 2'],
	'project:3' => ['0:Archive list', '1:Box the papers'],
	'project:4' => ['0:Groceries', '1:Milk', '1:Bread', '0:Chores', '1:Sweep', '0:Tickets', '1:Shelf is loose'],
	];

try
	{
	foreach (E1PpFixture::variants() as $px => $v)
		{
		E1PpFixture::build($pp, $px, $v['storage'] === 'fs' ? $upload : null);
		}

	$A   = $riAccount('E1 items test');
	$ini = $riSettings('pp_');
	$acc = '--account=' . $A['id'];

	$logFrom = (int) $riOne('SELECT COALESCE(MAX(id), 0) FROM activity_log');
	[$code, $out]   = $riRun(['--check', $acc, '--settings=' . $ini]);
	[$code2, $out2] = $riRun(['--import', $acc, '--settings=' . $ini]);
	$check('RI-A --check and --import run; the import says how many items and comments it made', $code === 0 && $code2 === 0
		&& str_contains($out2, 'Projects: 4 of 4 made') && str_contains($out2, 'Items: 32 made (milestones, task lists, tasks; 4 tickets under "Tickets"), with 6 comments on them.')
		&& str_contains($out2, 'Only in the check\'s report: time records'), $out . "\n" . $out2);
	$check('RI-A the check\'s report lists the assignee who was not a member, and the start date it left empty', preg_match('~The report: (.+)/report\.md~', $out, $m) === 1 && str_contains((string) file_get_contents($m[1] . '/report.md'), 'Needs a new assignee')
		&& str_contains((string) file_get_contents($m[1] . '/dates.csv'), 'the start left empty')
		&& str_contains((string) file_get_contents($m[1] . '/made.csv'), 'for Carl Client (not a member)'), $out);

	[$pid, $P] = $riIds($A['id']);
	$P[2]      = $A['olive'];
	$ctx       = ToolContext::open($basePath, 'e1-selftest', $A['slug']);
	$trees     = [];

	foreach ($riWant as $k => $want)
		{
		$trees[$k] = isset($pid[$k]) ? $riTree($ctx, $pid[$k]) : [];
		}

	$check('RI-A project 1: milestones by due day (none last), then "Without a milestone", then "Tickets"; lists and tasks in ProjectPier\'s order, tickets by id', $trees['project:1'] === $riWant['project:1'],
		json_encode($trees['project:1']));
	$check('RI-A the sub-project, the done project and the project with no milestones (lists at the top)', $trees['project:2'] === $riWant['project:2']
		&& $trees['project:3'] === $riWant['project:3'] && $trees['project:4'] === $riWant['project:4'], json_encode([$trees['project:2'], $trees['project:3'], $trees['project:4']]));

	$I   = [];
	$all = $riSite->query('SELECT * FROM items WHERE account_id = ' . $A['id'])->fetchAll();

	foreach ($all as $r)
		{
		$I[(string) $r['title']] = $r;
		}

	// Two "Tickets" items (projects 1 and 4) share a title: counted from the rows.
	$check('RI-A 32 items (6 of them "Tickets" and tickets), three levels at most, every one at priority Normal with no due time', count($all) === 32
		&& max(array_map('intval', array_column($all, 'level'))) === 3
		&& count(array_filter($all, static fn (array $r): bool => (int) $r['priority'] === 2 && $r['due_at'] === null)) === 32, (string) count($all));

	// ------------------------------------------------------- B: each item
	$L = $I['Launch'];
	$check('RI-B a milestone: made when and by whom, its due day, goal in the notes, done with its date and who, its own click', $L['created_at'] === '2010-01-05 09:00:00'
		&& (int) $L['created_by_id'] === $P[1] && $L['due_on'] === '2010-05-01' && $L['start_on'] === null && $L['notes'] === "The new site goes live.\n\nGoal: 80%"
		&& $L['completed_at'] === '2010-05-02 15:00:00' && (int) $L['completed_by_id'] === $A['olive'] && (int) $L['completed_with_id'] === (int) $L['id']
		&& $L['completed_with_project_id'] === null && $L['deleted_at'] === null, json_encode($L));
	$D = $I['Design'];
	$check('RI-B a task list: start and due days, priority and score in the notes, CR LF made LF, done', $D['start_on'] === '2010-01-10' && $D['due_on'] === '2010-04-15'
		&& $D['notes'] === "Look and feel.\nColours too.\n\nPriority: 2\n\nScore: 5" && $D['completed_at'] === '2010-04-20 10:00:00' && (int) $D['completed_with_id'] === (int) $D['id']
		&& (int) $D['parent_id'] === (int) $L['id'] && (int) $D['level'] === 2, json_encode($D));
	$check('RI-B a task: done with its date and who, its due day; the open one beside it stays open under the done list', $I['Wireframes']['completed_at'] === '2010-02-01 16:00:00'
		&& (int) $I['Wireframes']['completed_by_id'] === $A['olive'] && $I['Wireframes']['due_on'] === '2010-01-31' && $I['Pick colours']['completed_at'] === null
		&& (int) $I['Pick colours']['parent_id'] === (int) $D['id']);
	$row = static fn (string $title) => array_values(array_filter($ctx->items()->tree($pid['project:1'])['items'], static fn (array $r): bool => $r['title'] === $title))[0] ?? [];
	$check('RI-B ... and the site\'s item list keeps the done list in view, with its open work beneath it', ($row('Design')['done'] ?? false) === true
		&& ($row('Design')['openBeneath'] ?? false) === true && ($row('Launch')['openBeneath'] ?? false) === true && ($row('Wireframes')['done'] ?? false) === true);
	$check('RI-B a task due before it starts keeps its due day; the start is left empty', $I['Build the templates']['start_on'] === null
		&& $I['Build the templates']['due_on'] === '2010-02-01');
	$check('RI-B a task with no made date takes its list\'s; one with a long text: title cut, the whole text in its notes', $I['Fix the favicon']['created_at'] === '2010-01-08 09:00:00'
		&& count(array_filter($I, static fn (array $r): bool => str_starts_with((string) $r['title'], 'Long task text') && mb_strlen((string) $r['title'], 'UTF-8') <= Planner::TITLE_MAX
		&& mb_strlen((string) $r['notes'], 'UTF-8') === 294)) === 1);
	$check('RI-B "Without a milestone": by no one, on the project\'s made date, saying what it holds', $I['Without a milestone']['created_by_id'] === null
		&& $I['Without a milestone']['created_at'] === '2010-01-04 09:00:00' && $I['Without a milestone']['notes'] === 'Task lists that had no milestone in ProjectPier.'
		&& (int) $I['Without a milestone']['level'] === 1);
	$check('RI-B notes longer than the site holds are cut to 20,000 characters', mb_strlen((string) $I['Phase 2 start']['notes'], 'UTF-8') === Planner::TEXT_MAX);
	$check('RI-B a list in a done project: done on its own date; the project\'s done mark is not copied to it', $I['Archive list']['completed_at'] === '2009-12-30 10:00:00'
		&& $I['Box the papers']['completed_at'] === '2009-12-29 10:00:00' && (int) $I['Box the papers']['completed_by_id'] === $P[5]);
	$check('RI-B no item is put down as made by the Owner: only by whom ProjectPier says', count(array_filter($I, static fn (array $r): bool =>
		$r['created_by_id'] !== null && (int) $r['created_by_id'] === $A['owner'])) === 0);

	// --------------------------------------------------- C: who it is for
	$as = [];

	foreach ($riSite->query('SELECT i.title, a.user_id, a.assigned_by_id, a.assigned_at, i.created_at FROM item_assignees a JOIN items i ON i.id = a.item_id WHERE a.account_id = '
		. $A['id'])->fetchAll() as $r)
		{
		$as[(string) $r['title']] = $r;
		}

	ksort($as);
	$check('RI-C who each is for, as in ProjectPier', array_keys($as) === ['Agree the rates', 'Box the papers', 'Build the templates', 'Launch', 'Login broken', 'Owner-only ticket',
		'Pick colours', 'Plan phase 2', 'Private task', 'Sweep', 'Wireframes'] && (int) $as['Launch']['user_id'] === $A['olive'] && (int) $as['Pick colours']['user_id'] === $P[3] && (int) $as['Agree the rates']['user_id'] === $P[1]
		&& (int) $as['Sweep']['user_id'] === $P[3], json_encode(array_keys($as)));
	$check('RI-C ... assigned by the Owner on the item\'s made date', count(array_filter($as, static fn (array $r): bool => (int) $r['assigned_by_id'] === $A['owner']
		&& $r['assigned_at'] === $r['created_at'])) === count($as));
	$lost = array_values(array_map(static fn (array $r): string => $r['title'], array_filter($ctx->items()->tree($pid['project:4'])['items'], static fn (array $r): bool => $r['lost'])));
	$check('RI-C one who was not a member of the project: kept, and the site\'s item list marks the item as needing a new assignee', $lost === ['Sweep']
		&& array_filter($ctx->items()->tree($pid['project:1'])['items'], static fn (array $r): bool => $r['lost']) === [], json_encode($lost));

	// ---------------------------------------------------------- D: comments
	$C = $riSite->query('SELECT c.*, ic.item_id, i.title AS on_title FROM comments c LEFT JOIN item_comments ic ON ic.comment_id = c.id LEFT JOIN items i ON i.id = ic.item_id'
		. ' WHERE c.account_id = ' . $A['id'] . " AND c.kind = 'item' ORDER BY c.id")->fetchAll();
	// Part 7: a ticket's comment and its two changes (each change a comment, Q12 A) are item comments too.
	$check('RI-D six comments, each on its item, oldest first', array_map(static fn (array $r): string => $r['on_title'] . ': ' . $r['body'], $C)
		=== ['Design: Design list done.', 'Wireframes: First pass attached.', 'Login broken: Changed the priority from "major" to "critical".',
		'Login broken: Changed the status from "opened" to "fixed".', 'Login broken: Fixed in the new build.', "Launch: Launch went well.\nThanks, all."],
		json_encode(array_column($C, 'body')));
	$check('RI-D ... their authors and dates; one with no made date takes its item\'s; kind item, in the item\'s project, not "typed for" anyone',
		$C[1]['created_at'] === '2010-01-20 12:00:00' && (int) $C[1]['author_id'] === $A['olive'] && $C[0]['created_at'] === '2010-01-08 09:00:00'
		&& count(array_filter($C, static fn (array $r): bool => $r['kind'] === 'item' && (int) $r['project_id'] === $pid['project:1'] && $r['written_by_id'] === null
		&& $r['edited_at'] === null && $r['deleted_at'] === null)) === 6);
	$thread = $ctx->comments()->thread('item', (int) $I['Launch']['id']);
	$check('RI-D the site\'s own comment thread reads it', count($thread['rows'] ?? $thread['comments'] ?? []) === 1, json_encode(array_keys($thread)));
	$check('RI-D nothing sent and nothing new to read: no mentions, seen marks, notifications, follows or mail', (int) $riOne('SELECT COUNT(*) FROM comment_mentions WHERE account_id = ?', [$A['id']]) === 0
		&& (int) $riOne('SELECT COUNT(*) FROM item_seen WHERE account_id = ?', [$A['id']]) === 0
		&& (int) $riOne('SELECT COUNT(*) FROM notifications WHERE account_id = ?', [$A['id']]) === 0
		&& (int) $riOne('SELECT COUNT(*) FROM item_follows WHERE account_id = ?', [$A['id']]) === 0
		&& (int) $riOne('SELECT COUNT(*) FROM mail_queue WHERE account_id = ?', [$A['id']]) === 0);
	$acts = $riSite->query("SELECT action, details FROM activity_log WHERE id > {$logFrom} AND account_id = {$A['id']}")->fetchAll();
	$check('RI-D the log holds only the import\'s lines; each project\'s says how many items and comments (on items and in discussions)', count(array_filter($acts, static fn (array $l): bool =>
		!in_array($l['action'], ['user.created', 'project.imported'], true))) === 0
		&& count(array_filter($acts, static fn (array $l): bool => $l['action'] === 'project.imported' && str_contains((string) $l['details'], '"items":20')
		&& str_contains((string) $l['details'], '"comments":15') && str_contains((string) $l['details'], '"files":8'))) === 1, json_encode(array_column($acts, 'details')));

	// ------------------------------------------------------ E: strict levels
	$bad = (int) $riOne('SELECT COUNT(*) FROM items i LEFT JOIN items p ON p.id = i.parent_id'
		. ' WHERE i.account_id = ? AND ((i.parent_id IS NULL AND i.level <> 1) OR (i.parent_id IS NOT NULL AND (p.id IS NULL OR p.level <> i.level - 1 OR p.project_id <> i.project_id))'
		. ' OR i.level > (SELECT COUNT(*) FROM project_levels l WHERE l.project_id = i.project_id))', [$A['id']]);
	$dupe = (int) $riOne('SELECT COUNT(*) FROM (SELECT project_id, parent_id, position FROM items WHERE account_id = ? GROUP BY project_id, parent_id, position HAVING COUNT(*) > 1) x', [$A['id']]);
	$check('RI-E strict levels on every row: 1 at the top, else the parent\'s + 1 in the same project, within the project\'s levels; no two siblings in one place', $bad === 0 && $dupe === 0,
		$bad . '/' . $dupe);

	// ------------------------------------------- F: the site's own services
	$n = $ctx->items()->reopen((int) $L['id']);
	$check('RI-F reopening the done milestone reopens it alone (each item was its own click)', $n === 1
		&& $riOne('SELECT completed_at FROM items WHERE id = ?', [$D['id']]) === '2010-04-20 10:00:00'
		&& $riOne('SELECT completed_at FROM items WHERE id = ?', [$L['id']]) === null);
	$n = $ctx->items()->complete((int) $I['Loose ends']['id']);
	$check('RI-F marking a list done here marks its open task with it', $n === 2 && (int) $riOne('SELECT completed_with_id FROM items WHERE id = ?', [$I['Fix the favicon']['id']])
		=== (int) $I['Loose ends']['id'], (string) $n);

	// -------------------------------------------- G: an item that fails
	$B     = $riAccount('E1 items test, failing');
	$src   = Source::open(['host' => (string) ($riDb['host'] ?? '127.0.0.1'), 'port' => (int) ($riDb['port'] ?? 3306), 'database' => $ppDatabase,
		'user' => (string) ($riDb['username'] ?? ''), 'password' => (string) ($riDb['password'] ?? ''), 'prefix' => 'pp_', 'upload' => $upload]);
	$facts = SiteFacts::read($riSite, (string) $B['id'], $riUrl);
	$plan  = (new Planner($src, $facts, gmdate('Y-m-d H:i:s'), \Bfm\Core\Import\ProjectPier\FileMaker::forAccount($riSite, $facts->account['id'])))->build();
	$plan->things['task:2']['level'] = 4;
	$tenant = new TenantContext();
	$tenant->bind($B['id']);
	$res = (new Importer($riSite, $tenant, $plan, $facts, $src))->run();
	$check('RI-G an item off its level fails its project, named with why', str_contains($res['failed']['project:1'] ?? '', 'the check after writing the items of project:1')
		&& str_contains($res['failed']['project:1'] ?? '', 'an item\'s level'), json_encode($res['failed']));
	$check('RI-G ... the project under it is not made; the other two are, with their items', isset($res['failed']['project:2']) && array_keys($res['projects']) === ['project:3', 'project:4']
		&& count(array_filter(array_keys($res['things']), static fn (string $k): bool => preg_match('/\A(milestone|nomilestone|tasklist|task):/', $k) === 1)) === 7);
	$check('RI-G nothing of the failed project is left: no item, assignee or comment', (int) $riOne('SELECT COUNT(*) FROM items WHERE account_id = ?', [$B['id']]) === 9
		&& (int) $riOne('SELECT COUNT(*) FROM item_assignees WHERE account_id = ?', [$B['id']]) === 2
		&& (int) $riOne("SELECT COUNT(*) FROM comments WHERE account_id = ? AND kind = 'item'", [$B['id']]) === 0
		&& (int) $riOne('SELECT COUNT(*) FROM item_comments WHERE account_id = ?', [$B['id']]) === 0);

	// ----------------------------------------------------- H: the old_ variant
	$O    = $riAccount('E1 items test, old_');
	$iniO = $riSettings('old_');
	[$code, $out]   = $riRun(['--check', '--account=' . $O['id'], '--settings=' . $iniO]);
	[$code2, $out2] = $riRun(['--import', '--account=' . $O['id'], '--settings=' . $iniO]);
	[$pidO]         = $riIds($O['id']);
	$ctxO           = ToolContext::open($basePath, 'e1-selftest', $O['slug']);
	$same           = true;

	foreach ($riWant as $k => $want)
		{
		$same = $same && isset($pidO[$k]) && $riTree($ctxO, $pidO[$k]) === $want;
		}

	$check('RI-H the old_ variant: the same 32 items in the same places, the same 6 comments', $code === 0 && $code2 === 0 && $same
		&& str_contains($out2, 'Items: 32 made (milestones, task lists, tasks; 4 tickets under "Tickets"), with 6 comments on them.'), $out . "\n" . $out2);
	}
finally
	{
	foreach (array_reverse($riAccounts) as $id)
		{
		$riSite->prepare('DELETE FROM settings WHERE account_id = ?')->execute([$id]);
		bfm_selftest_purge($riSite, $id);
		$e1DropBytes((int) $id);
		$riSite->prepare('DELETE FROM accounts WHERE id = ?')->execute([$id]);
		}

	E1PpFixture::drop($pp, 'pp_');
	E1PpFixture::drop($pp, 'old_');

	foreach (['pp_', 'old_'] as $px)
		{
		if (is_file(sprintf($riIni, $px)))
			{
			unlink(sprintf($riIni, $px));
			}
		}

	foreach (is_dir($riImports) ? (glob($riImports . '/projectpier-*', GLOB_ONLYDIR) ?: []) : [] as $d)
		{
		if (!in_array($d, $riHad, true))
			{
			$riRm($d);
			}
		}
	}
