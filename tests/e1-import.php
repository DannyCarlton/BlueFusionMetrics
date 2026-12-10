<?php
declare(strict_types=1);

/**
 * E1 self-test, section RP (E1-BUILDPLAN.md Part 3): --import's frame,
 * people and projects. Included by bin/e1-selftest.php, which supplies
 * $check, $pp (a PDO on the test database), $ppDatabase, $upload and
 * $basePath.
 *
 *   RP-A  the frame: no check, a check over a day old, a database changed
 *         since, a stop, the site changed since, another account's check:
 *         each refused with nothing written
 *   RP-B  people (Q4 A): matched by email and left as they are; the rest
 *         made invited with no password and no invitation, Admin or Member,
 *         the Full Limit, the account's time zone; logins numbered; no
 *         address for no email or a shared one; nothing sent
 *   RP-C  projects (Q3 A, Q5 A): parents, dates, who made them, done; level
 *         names and status labels; members with their roles, the parent's
 *         members kept out of a sub-project they were not in, checked
 *         through the site's own permission engine; one log line each, not
 *         work; where each came from
 *   RP-D  a project that fails is rolled back and named, the projects under
 *         it are not made, and the run goes on
 *   RP-E  a second run refused (Q13 A), in the bin too; after the bin is
 *         emptied it runs again, finding the people the first made
 *   RP-F  the old_ variant (latin1, files in the database) imports the same,
 *         with names holding "::" made into parent projects (Danny 12-05)
 *   RP-G  the end of the run (Part 8a): the account's search list built
 *         (every project, item, discussion, folder, file and comment in it,
 *         found by its words), the summary printed and at the top of
 *         import.md word for word; a search list that could not be built
 *         said so, with the tool to run
 *
 * Makes throwaway accounts (slug selftest-...) and removes them, and the
 * report folders it made, at the end.
 */

use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Cli\ToolContext;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Import\ProjectPier\Importer;
use Bfm\Core\Import\ProjectPier\Planner;
use Bfm\Core\Import\ProjectPier\SiteFacts;
use Bfm\Core\Import\ProjectPier\Source;
use Bfm\Core\Log\Actions;

require_once dirname(__DIR__) . '/tests/E1PpFixture.php';
require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';

$rpCfg  = bfm_config();
$rpDb   = (array) ($rpCfg['db'] ?? []);
$rpUrl  = (string) ($rpCfg['app']['url'] ?? 'http://localhost');
$rpHost = strtolower((string) parse_url($rpUrl, PHP_URL_HOST));
$rpSite = new PDO('mysql:host=' . ($rpDb['host'] ?? '127.0.0.1') . ';port=' . (int) ($rpDb['port'] ?? 3306) . ';dbname=' . ($rpDb['database'] ?? '') . ';charset=utf8mb4',
	(string) ($rpDb['username'] ?? ''), (string) ($rpDb['password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$rpSite->exec("SET time_zone = '+00:00'");

$rpImports = $basePath . '/storage/imports';
$rpHad     = is_dir($rpImports) ? (glob($rpImports . '/projectpier-*', GLOB_ONLYDIR) ?: []) : [];
$rpAccounts = [];
$rpIni      = $upload . '-rp-%s.ini';

$rpRm = static function (string $dir) use (&$rpRm): void
	{
	foreach (scandir($dir) ?: [] as $f)
		{
		if ($f !== '.' && $f !== '..')
			{
			is_dir($dir . '/' . $f) ? $rpRm($dir . '/' . $f) : unlink($dir . '/' . $f);
			}
		}

	rmdir($dir);
	};

// A throwaway account with an Owner, anna@<host> (whose login a ProjectPier
// user wants) and Olive (whose address a ProjectPier user has).
$rpAccount = static function (string $name) use ($rpSite, $rpHost, &$rpAccounts): array
	{
	$slug = 'selftest-e1rp-' . bin2hex(random_bytes(3));
	$rpSite->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')->execute(['n' => $name, 's' => $slug, 'z' => 'America/Chicago']);
	$id           = (int) $rpSite->lastInsertId();
	$rpAccounts[] = $id;
	$roles        = bfm_selftest_seed($rpSite, $id);
	$add          = static function (string $login, string $display, ?string $contact, bool $owner) use ($rpSite, $id, $roles): int
		{
		$rpSite->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, contact_email, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :c, :lim, :o, 1, NOW())')->execute(['a' => $id, 'l' => $login, 'd' => $display,
			'h' => PasswordHasher::hash('a long test password for e1'), 'c' => $contact, 'lim' => $roles['full'], 'o' => $owner ? 1 : 0]);

		return (int) $rpSite->lastInsertId();
		};

	return ['id' => $id, 'slug' => $slug, 'roles' => $roles, 'owner' => $add('owner@' . $rpHost, 'Test Owner', 'owner@' . $rpHost, true),
		'anna' => $add('anna@' . $rpHost, 'Anna Here', null, false), 'olive' => $add('olive.here@' . $rpHost, 'Olive Here', 'olive@pp.example', false)];
	};

$rpRun = static function (array $args) use ($basePath): array
	{
	$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($basePath . '/bin/projectpier-import.php');

	foreach ($args as $a)
		{
		$cmd .= ' ' . escapeshellarg($a);
		}

	exec($cmd . ' 2>&1', $out, $code);

	return [$code, implode("\n", $out)];
	};

$rpSettings = static function (string $px) use ($rpDb, $ppDatabase, $upload, $rpIni): string
	{
	$f = sprintf($rpIni, $px);
	file_put_contents($f, 'host = ' . ($rpDb['host'] ?? '127.0.0.1') . "\nport = " . (int) ($rpDb['port'] ?? 3306) . "\ndatabase = {$ppDatabase}\nuser = "
		. ($rpDb['username'] ?? '') . "\npassword = \"" . ($rpDb['password'] ?? '') . "\"\nprefix = {$px}\n" . ($px === 'pp_' ? "upload = {$upload}\n" : ''));

	return $f;
	};

// What an account holds, to show a refused run wrote nothing.
$rpHolds = static function (int $a) use ($rpSite): string
	{
	$out = [];

	foreach (['users', 'projects', 'project_users', 'project_levels', 'project_statuses', 'user_site_roles', 'settings', 'activity_log', 'email_tokens',
		'mail_queue', 'notifications', 'project_follows'] as $t)
		{
		$st = $rpSite->prepare('SELECT COUNT(*) FROM `' . $t . '` WHERE account_id = ?');
		$st->execute([$a]);
		$out[] = $t . '=' . $st->fetchColumn();
		}

	return implode(' ', $out);
	};

$rpOne = static function (string $sql, array $args = []) use ($rpSite): mixed
	{
	$st = $rpSite->prepare($sql);
	$st->execute($args);

	return $st->fetchColumn();
	};

try
	{
	foreach (E1PpFixture::variants() as $px => $v)
		{
		E1PpFixture::build($pp, $px, $v['storage'] === 'fs' ? $upload : null);
		}

	$A   = $rpAccount('E1 import test');
	$ini = $rpSettings('pp_');
	$acc = '--account=' . $A['id'];

	// ------------------------------------------------------------ A: frame
	$rpBefore = $rpHolds($A['id']);
	[$code, $out] = $rpRun(['--import', $acc, '--settings=' . $ini]);
	$check('RP-A --import with no check is refused (exit 1), nothing written', $code === 1 && str_contains($out, 'Run --check first') && str_contains($out, 'Nothing was written')
		&& $rpHolds($A['id']) === $rpBefore, $code . ': ' . $out);

	[$code, $out] = $rpRun(['--check', $acc, '--settings=' . $ini]);
	$check('RP-A --check passes', $code === 0 && preg_match('~The report: (.+)/report\.md~', $out, $m) === 1, $out);
	$checkDir = $m[1] ?? '';
	$cj       = (string) @file_get_contents($checkDir . '/check.json');
	$check('RP-A check.json says how many people would join and be made', str_contains($cj, '"people": {') && str_contains($cj, '"join": 1') && str_contains($cj, '"make": 6'));

	file_put_contents($checkDir . '/check.json', str_replace('"checked_at": "' . date('Y'), '"checked_at": "' . (date('Y') - 1), $cj));
	[$code, $out] = $rpRun(['--import', $acc, '--settings=' . $ini]);
	$check('RP-A a check over a day old is refused', $code === 1 && str_contains($out, 'more than a day ago') && $rpHolds($A['id']) === $rpBefore, $out);
	file_put_contents($checkDir . '/check.json', $cj);

	$pp->exec("INSERT INTO `pp_tags` (`project_id`, `tag`, `rel_object_manager`, `rel_object_id`, `created_on`, `created_by_id`) VALUES (1, 'late', 'ProjectTasks', 1, NOW(), 1)");
	[$code, $out] = $rpRun(['--import', $acc, '--settings=' . $ini]);
	$check('RP-A a database changed since the check is refused, naming the table', $code === 1 && str_contains($out, 'has changed since the check') && str_contains($out, 'tags')
		&& $rpHolds($A['id']) === $rpBefore, $out);
	$pp->exec("DELETE FROM `pp_tags` WHERE `tag` = 'late'");

	$rpSite->prepare('UPDATE roles SET name = ? WHERE account_id = ? AND role_key = ?')->execute(['Talker', $A['id'], 'commenter']);
	[$code, $out] = $rpRun(['--import', $acc, '--settings=' . $ini]);
	$check('RP-A a starting role renamed since the check is refused', $code === 1 && str_contains($out, 'REFUSED: The starting project role Commenter has been renamed')
		&& $rpHolds($A['id']) === $rpBefore, $out);
	$rpSite->prepare('UPDATE roles SET name = ? WHERE account_id = ? AND role_key = ?')->execute(['Commenter', $A['id'], 'commenter']);

	$rpSite->prepare('UPDATE users SET contact_email = ? WHERE id = ?')->execute(['carl@pp.example', $A['anna']]);
	[$code, $out] = $rpRun(['--import', $acc, '--settings=' . $ini]);
	$check('RP-A the site\'s people changed since the check: refused', $code === 1 && str_contains($out, 'is not what the check at') && $rpHolds($A['id']) === $rpBefore, $out);
	$rpSite->prepare('UPDATE users SET contact_email = NULL WHERE id = ?')->execute([$A['anna']]);

	$B = $rpAccount('E1 import test, second');
	[$code, $out] = $rpRun(['--import', '--account=' . $B['slug'], '--settings=' . $ini]);
	$check('RP-A another account\'s check does not count (and --account takes a slug)', $code === 1 && str_contains($out, 'for account ' . $B['id']), $out);

	// ------------------------------------------------- the import itself
	$olive = $rpSite->query('SELECT * FROM users WHERE id = ' . $A['olive'])->fetch();
	$logFrom = (int) $rpOne('SELECT COALESCE(MAX(id), 0) FROM activity_log');
	[$code, $out] = $rpRun(['--import', $acc, '--settings=' . $ini]);
	$check('RP-A --import runs (exit 0) and names what it did', $code === 0 && str_contains($out, 'People: 6 made as invited (invitation not sent), 1 matched')
		&& str_contains($out, 'Projects: 4 of 4 made') && preg_match('~What was done: (.+)/import\.md~', $out, $m) === 1, $out);
	$impDir = $m[1] ?? '';
	// Part 7 added two "Tickets" items with four tickets, three ticket comments (one comment, two changes), one "Links" discussion
	// with three links, a ProjectPier folder and two "Wiki" folders, four wiki pages with five versions, and one tag on a ticket.
	$check('RP-A its record: import.md, made.csv (6 people, 4 projects, 32 items, 6 comments; 6 discussions, 9 comments; 23 folders, 10 files, 12 versions, 1 comment,'
		. ' 2 attachment lines; 26 tags, 28 tag links) and not-made.csv', is_file($impDir . '/import.md')
		&& count(file($impDir . '/made.csv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) === 166
		&& count(file($impDir . '/not-made.csv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) === 1
		&& str_contains((string) file_get_contents($impDir . '/import.md'), $checkDir . '/report.md'));

	// Part 8a: the search list built at the end, the summary printed and in import.md word for word.
	$rpPrinted = array_values(array_filter(explode("\n", $out), static fn (string $l): bool => $l !== '' && !str_starts_with($l, 'What was done:')));
	$rpMd      = (string) @file_get_contents($impDir . '/import.md');
	$check('RP-G --import ends by building the search list, and says so', preg_match('~^Search: the account\'s search list built again, (\d+) things read, (\d+) rows~m', $out, $sm) === 1
		&& (int) $sm[2] > 0, $out);
	$check('RP-G ... the summary is at the top of import.md, word for word as printed', count($rpPrinted) >= 7
		&& str_contains($rpMd, "## Summary\n\nAs the run printed it:\n\n```text\n" . implode("\n", $rpPrinted) . "\n```\n"), json_encode($rpPrinted));
	$rpState = $rpSite->query('SELECT building, rules FROM search_state WHERE account_id = ' . $A['id'])->fetch();
	$check('RP-G ... the build is finished, under the word rules now', is_array($rpState) && $rpState['building'] === 'no'
		&& (int) $rpState['rules'] === \Bfm\Core\Search\SearchWords::RULES, json_encode($rpState));
	$rpKinds = [];

	foreach (['project' => 'projects', 'item' => 'items', 'discussion' => 'discussions', 'folder' => 'folders', 'file' => 'files'] as $kind => $table)
		{
		$rpKinds[$kind] = [(int) $rpOne('SELECT COUNT(*) FROM `' . $table . '` WHERE account_id = ?', [$A['id']]),
			(int) $rpOne('SELECT COUNT(*) FROM search_docs WHERE account_id = ? AND kind = ?', [$A['id'], $kind])];
		}

	$check('RP-G ... every project, item, discussion, folder and file made is in it', count(array_filter($rpKinds, static fn (array $k): bool => $k[0] > 0 && $k[0] === $k[1])) === 5,
		json_encode($rpKinds));
	$rpCom = static fn (string $sql): int => (int) $rpOne($sql . ' WHERE c.account_id = ? AND c.deleted_at IS NULL AND NOT EXISTS (SELECT 1 FROM discussions d'
		. ' WHERE d.opening_comment_id = c.id)', [$A['id']]);
	$check('RP-G ... and the comments on them (a discussion\'s opening post is in its discussion\'s entry)', (int) $rpOne("SELECT COUNT(*) FROM search_docs WHERE"
		. " account_id = ? AND kind = 'comment'", [$A['id']]) === $rpCom('SELECT COUNT(*) FROM comments c') && $rpCom('SELECT COUNT(*) FROM comments c') > 10);
	$check('RP-G ... found by its words: "redesign" in a title leads to the imported project Website Redesign', (int) $rpOne('SELECT COUNT(*) FROM search_words w'
		. " JOIN search_docs d ON d.id = w.doc_id WHERE w.account_id = ? AND w.word = 'redesign' AND w.in_title = 1 AND d.kind = 'project' AND d.thing_id = ?",
		[$A['id'], (int) $rpOne("SELECT id FROM projects WHERE account_id = ? AND name = 'Website Redesign'", [$A['id']])]) === 1);

	// ------------------------------------------------------------ B: people
	$P = [];

	foreach ($rpSite->query('SELECT u.*, (SELECT GROUP_CONCAT(r.role_key) FROM user_site_roles s JOIN roles r ON r.id = s.role_id WHERE s.user_id = u.id) AS site_roles'
		. ' FROM users u WHERE u.account_id = ' . $A['id'] . ' AND u.id > ' . $A['olive'] . ' ORDER BY u.id')->fetchAll() as $u)
		{
		$from = json_decode((string) $rpOne('SELECT setting_value FROM settings WHERE account_id = ? AND setting_key = ?', [$A['id'], SiteFacts::KEY_PERSON . $u['id']]), true);
		$P[(int) ($from['pp'] ?? 0)] = $u;
		}

	$check('RP-B six people made, each with a record of where they came from', count($P) === 6 && array_keys($P) === [1, 3, 4, 5, 6, 7], json_encode(array_keys($P)));
	$check('RP-B Olive, matched by email, is left exactly as she was', $rpSite->query('SELECT * FROM users WHERE id = ' . $A['olive'])->fetch() === $olive
		&& (int) $rpOne('SELECT COUNT(*) FROM user_site_roles WHERE user_id = ?', [$A['olive']]) === 0);
	$check('RP-B made people are invited: no password, active, not asked to change one, the Full Limit, the account\'s zone', count(array_filter($P, static fn (array $u): bool =>
		$u['password_hash'] === null && $u['invited_at'] !== null && (int) $u['is_active'] === 1 && (int) $u['must_change_password'] === 0
		&& (int) $u['limit_id'] === $A['roles']['full'] && $u['timezone'] === null && (int) $u['is_owner'] === 0)) === 6);
	$check('RP-B ... and no invitation: no link, no mail, no notification', (int) $rpOne('SELECT COUNT(*) FROM email_tokens WHERE account_id = ?', [$A['id']]) === 0
		&& (int) $rpOne('SELECT COUNT(*) FROM mail_queue WHERE account_id = ?', [$A['id']]) === 0
		&& (int) $rpOne('SELECT COUNT(*) FROM notifications WHERE account_id = ?', [$A['id']]) === 0);
	$check('RP-B a ProjectPier administrator is Admin, everyone else Member', $P[1]['site_roles'] === 'admin'
		&& count(array_filter($P, static fn (array $u): bool => $u['site_roles'] === 'member')) === 5);
	$check('RP-B logins: name@site; a taken one numbered', $P[3]['login_name'] === 'carl@' . $rpHost && $P[7]['login_name'] === 'anna2@' . $rpHost
		&& $P[1]['login_name'] === 'danny@' . $rpHost, $P[7]['login_name']);
	$check('RP-B names and addresses: no email, and the second of a shared one, get none', $P[3]['display_name'] === 'Carl Client' && $P[3]['contact_email'] === 'carl@pp.example'
		&& $P[4]['contact_email'] === null && $P[5]['contact_email'] === 'twin@pp.example' && $P[6]['contact_email'] === null && $P[5]['display_name'] === "J\u{00FC}rgen Twin");
	$created = $rpSite->query("SELECT target_id, actor_user_id, actor_label, target_name, details FROM activity_log WHERE id > {$logFrom} AND action = 'user.created'")->fetchAll();
	$check('RP-B one "user.created" line each, by the Owner, named, saying it was the import', count($created) === 6
		&& count(array_filter($created, static fn (array $l): bool => (int) $l['actor_user_id'] === $A['owner'] && $l['actor_label'] === null && $l['target_name'] !== null
		&& str_contains((string) $l['details'], '"how":"import"'))) === 6);

	// ---------------------------------------------------------- C: projects
	$pid = [];

	foreach ($rpSite->query("SELECT setting_key, setting_value FROM settings WHERE account_id = {$A['id']} AND setting_key LIKE 'import.projectpier.project.%'")->fetchAll() as $s)
		{
		$v                   = json_decode((string) $s['setting_value'], true);
		$pid[(string) $v['key']] = (int) substr((string) $s['setting_key'], strlen(SiteFacts::KEY_PROJECT));
		}

	ksort($pid);
	$check('RP-C four projects (no "Private" one), each with a record naming the database, prefix and plan key', array_keys($pid) === ['project:1', 'project:2', 'project:3', 'project:4']
		&& str_contains((string) $rpOne('SELECT setting_value FROM settings WHERE account_id = ? AND setting_key = ?', [$A['id'], SiteFacts::KEY_PROJECT . $pid['project:3']]),
		'"database":"' . $ppDatabase . '","prefix":"pp_","pp":3'), json_encode($pid));
	$row = static fn (string $k): array => $rpSite->query('SELECT * FROM projects WHERE id = ' . (int) ($pid[$k] ?? 0))->fetch() ?: [];
	$check('RP-C parents: the sub-project under its project', (int) $row('project:2')['parent_id'] === $pid['project:1'] && $row('project:1')['parent_id'] === null);
	$check('RP-C made when and by whom ProjectPier says (UTC)', $row('project:1')['created_at'] === '2010-01-04 09:00:00' && (int) $row('project:1')['created_by_id'] === (int) $P[1]['id']
		&& (int) $row('project:2')['created_by_id'] === $A['olive']);
	$check('RP-C a done project keeps its date and who; the rest are not done', $row('project:3')['completed_at'] === '2009-12-31 17:00:00'
		&& (int) $row('project:3')['completed_by_id'] === (int) $P[1]['id'] && (int) $row('project:3')['completed_with_id'] === $pid['project:3']
		&& $row('project:1')['completed_at'] === null && $row('project:4')['completed_at'] === null);
	$check('RP-C members only, plain, Normal priority, the description kept', count($pid) === 4
		&& (int) $rpOne("SELECT COUNT(*) FROM projects WHERE account_id = ? AND visibility = 'members' AND kind IS NULL AND priority = 2", [$A['id']]) === 4
		&& $row('project:1')['description'] === 'The new site for Acme.' && $row('project:4')['description'] === null);
	$levels = static fn (string $k): string => (string) $rpOne('SELECT GROUP_CONCAT(name, "/", name_plural ORDER BY depth) FROM project_levels WHERE project_id = ?', [$pid[$k]]);
	$check('RP-C level names: Milestone, Task list, Task, Sub-task; Task list first with no milestones', $levels('project:1') === 'Milestone/Milestones,Task list/Task lists,Task/Tasks,Sub-task/Sub-tasks'
		&& $levels('project:4') === 'Task list/Task lists,Task/Tasks,Sub-task/Sub-tasks', $levels('project:4'));
	$check('RP-C each project has the starting status labels', (int) $rpOne('SELECT COUNT(DISTINCT project_id) FROM project_statuses WHERE account_id = ?', [$A['id']]) === 4);

	$ctx    = ToolContext::open($basePath, 'e1-selftest', $A['slug']);
	$engine = $ctx->engine();
	$roleIn = static function (int $user, string $k) use ($engine, $pid): string
		{
		$m = $engine->membership($user, $pid[$k]);

		if ($m === null || $m['row']['state'] !== 'member')
			{
			return $m === null ? '-' : $m['row']['state'];
			}

		return (string) ($engine->role((int) $m['row']['roleId'])['name'] ?? '?') . ($m['inherited'] ? ' (from above)' : '');
		};
	$check('RP-C roles from permissions (project 1): Lead, Lead, Contributor, Commenter', $roleIn((int) $P[1]['id'], 'project:1') === 'Lead' && $roleIn($A['olive'], 'project:1') === 'Lead'
		&& $roleIn((int) $P[3]['id'], 'project:1') === 'Contributor' && $roleIn((int) $P[7]['id'], 'project:1') === 'Commenter');
	$check('RP-C roles (project 3): no permissions Viewer, files Contributor; a deleted user\'s row left out', $roleIn((int) $P[4]['id'], 'project:3') === 'Viewer'
		&& $roleIn((int) $P[5]['id'], 'project:3') === 'Contributor' && $roleIn((int) $P[6]['id'], 'project:3') === 'Commenter'
		&& (int) $rpOne('SELECT COUNT(*) FROM project_users WHERE project_id = ?', [$pid['project:3']]) === 4);
	$check('RP-C the sub-project: its own members, the parent\'s others kept out', $roleIn((int) $P[1]['id'], 'project:2') === 'Lead' && $roleIn($A['olive'], 'project:2') === 'Lead'
		&& $roleIn((int) $P[3]['id'], 'project:2') === 'removed' && $roleIn((int) $P[7]['id'], 'project:2') === 'removed');
	$check('RP-C ... and the site\'s own permission check agrees: the client cannot open the sub-project; its members can', $engine->allows((int) $P[1]['id'], 'project.view', $pid['project:2'])
		&& !$engine->allows((int) $P[3]['id'], 'project.view', $pid['project:2']) && $engine->allows((int) $P[3]['id'], 'project.view', $pid['project:1'])
		&& !$engine->allows((int) $P[7]['id'], 'project.view', $pid['project:2']) && $engine->allows($A['olive'], 'project.view', $pid['project:2']));
	$check('RP-C members are added by the Owner', (int) $rpOne("SELECT COUNT(*) FROM project_users WHERE account_id = ? AND added_by_id <> ?", [$A['id'], $A['owner']]) === 0);

	$lines = $rpSite->query("SELECT action, target_id, project_id, actor_user_id, target_name FROM activity_log WHERE id > {$logFrom} AND action <> 'user.created'")->fetchAll();
	$check('RP-C one "project.imported" line a project, by the Owner, named, and nothing else', count($lines) === 4
		&& count(array_filter($lines, static fn (array $l): bool => $l['action'] === 'project.imported' && (int) $l['target_id'] === (int) $l['project_id']
		&& (int) $l['actor_user_id'] === $A['owner'] && $l['target_name'] !== null)) === 4, json_encode(array_column($lines, 'action')));
	$check('RP-C the line is not work: no feed, no notification', (new Actions())->known('project.imported') && (new Actions())->isWork('project.imported') === false
		&& (int) $rpOne('SELECT COUNT(*) FROM project_follows WHERE account_id = ?', [$A['id']]) === 0);

	// --------------------------------------------- D: a project that fails
	$src   = Source::open(['host' => (string) ($rpDb['host'] ?? '127.0.0.1'), 'port' => (int) ($rpDb['port'] ?? 3306), 'database' => $ppDatabase,
		'user' => (string) ($rpDb['username'] ?? ''), 'password' => (string) ($rpDb['password'] ?? ''), 'prefix' => 'pp_', 'upload' => $upload]);
	$facts = SiteFacts::read($rpSite, (string) $B['id'], $rpUrl);
	$plan  = (new Planner($src, $facts, gmdate('Y-m-d H:i:s'), \Bfm\Core\Import\ProjectPier\FileMaker::forAccount($rpSite, $facts->account['id'])))->build();
	$plan->projects['project:1']['levels'] = ['One', 'Two', 'Three', 'Four', 'Five'];
	$tenant = new TenantContext();
	$tenant->bind($B['id']);
	$res = (new Importer($rpSite, $tenant, $plan, $facts, $src))->run();
	$check('RP-D a project that fails is named, with why', isset($res['failed']['project:1']) && str_contains($res['failed']['project:1'], 'At most 4 levels'), json_encode($res['failed']));
	$check('RP-D ... the projects under it are not made, and say so', str_contains($res['failed']['project:2'] ?? '', 'the project above it, Website Redesign, was not made'));
	$check('RP-D ... and the run goes on: the other two made', array_keys($res['projects']) === ['project:3', 'project:4']);
	$check('RP-D nothing of the failed project is left: no row, no levels, no members, no record, no log line',
		(int) $rpOne("SELECT COUNT(*) FROM projects WHERE account_id = ? AND name LIKE 'Website Redesign%'", [$B['id']]) === 0
		&& (int) $rpOne('SELECT COUNT(*) FROM project_levels WHERE account_id = ?', [$B['id']]) === 6
		&& (int) $rpOne("SELECT COUNT(*) FROM settings WHERE account_id = ? AND setting_key LIKE 'import.projectpier.project.%'", [$B['id']]) === 2
		&& (int) $rpOne("SELECT COUNT(*) FROM activity_log WHERE account_id = ? AND action = 'project.imported'", [$B['id']]) === 2);

	$rpNo = \Bfm\Core\Import\ProjectPier\ImportRecord::summary($plan, $res, ['things' => 0, 'rows' => 0, 'seconds' => 30.0, 'error' => 'its search lock was busy for 30 seconds']);
	$check('RP-G a search list that could not be built is said so in the summary, with the tool to run, and a failed project named',
		in_array('SEARCH NOT BUILT: its search lock was busy for 30 seconds. The import stands; run php bin/search-reindex.php --account=' . $B['slug'] . ' to build it.', $rpNo, true)
		&& count(preg_grep('~^NOT MADE: Website Redesign \(project:1\): .*At most 4 levels~', $rpNo) ?: []) === 1 && str_contains($rpNo[1], 'Projects: 2 of 4 made'), json_encode($rpNo));

	// ----------------------------------------------- E: a second run, the bin
	$rpBefore = $rpHolds($A['id']);
	[$code, $out] = $rpRun(['--check', $acc, '--settings=' . $ini]);
	$check('RP-E a second --check stops, naming the earlier projects', $code === 1 && str_contains($out, 'STOPS THE IMPORT: 4 projects from an earlier import')
		&& str_contains($out, 'Website Redesign (#' . $pid['project:1'] . ')'), $out);
	[$code, $out] = $rpRun(['--import', $acc, '--settings=' . $ini]);
	$check('RP-E a second --import is refused, nothing written', $code === 1 && str_contains($out, 'REFUSED') && $rpHolds($A['id']) === $rpBefore, $out);

	$projects = $ctx->projects();

	foreach (['project:1', 'project:3', 'project:4'] as $k)
		{
		$projects->delete($pid[$k]);
		}

	[$code, $out] = $rpRun(['--check', $acc, '--settings=' . $ini]);
	$check('RP-E in the bin they still stop it, said so', $code === 1 && str_contains($out, 'Old Archive (#' . $pid['project:3'] . ', in the bin)'), $out);

	$purger = new \Bfm\Core\Projects\ProjectPurger($rpSite);

	foreach (['project:1', 'project:3', 'project:4'] as $k)
		{
		$purger->purgeTree($A['id'], $pid[$k]);
		}

	[$code, $out] = $rpRun(['--check', $acc, '--settings=' . $ini]);
	$check('RP-E with the bin emptied, --check passes, the people found again', $code === 0 && str_contains($out, 'People: 7 (7 matched by email, 0 to be made'), $out);
	$users = (int) $rpOne('SELECT COUNT(*) FROM users WHERE account_id = ?', [$A['id']]);
	[$code, $out] = $rpRun(['--import', $acc, '--settings=' . $ini]);
	$check('RP-E ... and --import runs again: no one made twice, every project made', $code === 0 && str_contains($out, 'People: 0 made') && str_contains($out, 'Projects: 4 of 4 made')
		&& (int) $rpOne('SELECT COUNT(*) FROM users WHERE account_id = ?', [$A['id']]) === $users, $out);
	$check('RP-E the earlier import\'s records of removed projects are cleared, none doubled',
		(int) $rpOne("SELECT COUNT(*) FROM settings WHERE account_id = ? AND setting_key LIKE 'import.projectpier.project.%'", [$A['id']]) === 4
		&& (int) $rpOne("SELECT COUNT(*) FROM settings WHERE account_id = ? AND setting_key LIKE 'import.projectpier.person.%'", [$A['id']]) === 6);
	$check('RP-E a person the first import made with no email is found again by the record, not made twice',
		(int) $rpOne("SELECT COUNT(*) FROM users WHERE account_id = ? AND display_name = 'No Mail Nate'", [$A['id']]) === 1);

	// --------------------------------------------- F: the old_ variant
	$C    = $rpAccount('E1 import test, old_');
	$iniO = $rpSettings('old_');
	$pp->exec("UPDATE `old_projects` SET `name` = CASE `id` WHEN 1 THEN 'Clients::Acme::Website Redesign' WHEN 3 THEN 'Clients::Old Archive' ELSE `name` END");
	[$code, $out] = $rpRun(['--check', '--account=' . $C['id'], '--settings=' . $iniO]);
	[$code2, $out2] = $rpRun(['--import', '--account=' . $C['id'], '--settings=' . $iniO]);
	$check('RP-F the old_ variant (latin1, files in the database, two names with "::") imports: 6 people, 6 projects', $code === 0 && $code2 === 0
		&& str_contains($out2, 'People: 6 made') && str_contains($out2, 'Projects: 6 of 6 made'), $out . "\n" . $out2);
	$byName = [];

	foreach ($rpSite->query('SELECT id, parent_id, name FROM projects WHERE account_id = ' . $C['id'])->fetchAll() as $r)
		{
		$byName[(string) $r['name']] = [(int) $r['id'], $r['parent_id'] === null ? null : (int) $r['parent_id']];
		}

	$check('RP-F ... Clients > Acme > Website Redesign > its sub-project; Old Archive under the same Clients', isset($byName['Clients'], $byName['Acme'], $byName['Website Redesign'])
		&& $byName['Clients'][1] === null && $byName['Acme'][1] === $byName['Clients'][0] && $byName['Website Redesign'][1] === $byName['Acme'][0]
		&& ($byName['Old Archive'][1] ?? 0) === $byName['Clients'][0] && ($byName['Website Redesign: Phase 2'][1] ?? 0) === $byName['Website Redesign'][0], json_encode($byName));
	$check('RP-F ... the parent projects have no members; Website Redesign keeps its own', isset($byName['Clients'], $byName['Acme'])
		&& (int) $rpOne('SELECT COUNT(*) FROM project_users WHERE project_id IN (?, ?)', [$byName['Clients'][0], $byName['Acme'][0]]) === 0
		&& (int) $rpOne("SELECT COUNT(*) FROM project_users WHERE project_id = ? AND state = 'member'", [$byName['Website Redesign'][0] ?? 0]) === 4);
	$check('RP-F ... its latin1 names read right', (int) $rpOne("SELECT COUNT(*) FROM users WHERE account_id = ? AND display_name = ?", [$C['id'], "J\u{00FC}rgen Twin"]) === 1);
	}
finally
	{
	foreach (array_reverse($rpAccounts) as $id)
		{
		$rpSite->prepare('DELETE FROM settings WHERE account_id = ?')->execute([$id]);
		bfm_selftest_purge($rpSite, $id);
		$e1DropBytes((int) $id);
		$rpSite->prepare('DELETE FROM accounts WHERE id = ?')->execute([$id]);
		}

	E1PpFixture::drop($pp, 'pp_');
	E1PpFixture::drop($pp, 'old_');

	foreach (['pp_', 'old_'] as $px)
		{
		if (is_file(sprintf($rpIni, $px)))
			{
			unlink(sprintf($rpIni, $px));
			}
		}

	foreach (is_dir($rpImports) ? (glob($rpImports . '/projectpier-*', GLOB_ONLYDIR) ?: []) : [] as $d)
		{
		if (!in_array($d, $rpHad, true))
			{
			$rpRm($d);
			}
		}
	}
