<?php
declare(strict_types=1);

/**
 * E1 self-test, section RD (E1-BUILDPLAN.md Part 5): messages as
 * discussions with their comments, and tags (Q7 A, Q9 A; private marks
 * ignored, Danny 12-05). Included by bin/e1-selftest.php, which supplies
 * $check, $pp (a PDO on the test database), $ppDatabase, $upload and
 * $basePath.
 *
 *   RD-A  --check and --import say what they make; the site's own
 *         discussions list reads them, latest activity first
 *   RD-B  each message as ProjectPier had it: title, made date and writer,
 *         the opening post with the additional text and the milestone line,
 *         its comments oldest first (anonymous and private-marked ones too),
 *         last activity, closed when its comments were off; one by someone
 *         ProjectPier no longer has; one with no title or text
 *   RD-C  tags: one per name in a project whatever the case, on items and
 *         discussions, who put each on and when; "Important" on a message
 *         marked important, put on once; 20 at most on one thing, 200 at
 *         most in one project (the earliest kept, the rest reported); a tag
 *         on a file waits for the files
 *   RD-D  nothing sent and nothing new to read; the log holds only the
 *         import's lines, each project's saying what it made
 *   RD-E  the site's own services work on what was imported: a closed
 *         discussion refuses a comment until reopened
 *   RD-F  a discussion or tag that cannot be written fails its project:
 *         nothing of it is left, the run goes on
 *   RD-G  the old_ variant (latin1, a comment with bad bytes) gives the same
 *
 * Makes throwaway accounts (slug selftest-e1rd-...) and removes them, and
 * the report folders it made, at the end.
 */

use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Cli\ToolContext;
use Bfm\Core\Comments\CommentRefused;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Import\ProjectPier\Importer;
use Bfm\Core\Import\ProjectPier\Planner;
use Bfm\Core\Import\ProjectPier\SiteFacts;
use Bfm\Core\Import\ProjectPier\Source;

require_once dirname(__DIR__) . '/tests/E1PpFixture.php';
require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';

$rdCfg  = bfm_config();
$rdDb   = (array) ($rdCfg['db'] ?? []);
$rdUrl  = (string) ($rdCfg['app']['url'] ?? 'http://localhost');
$rdHost = strtolower((string) parse_url($rdUrl, PHP_URL_HOST));
$rdSite = new PDO('mysql:host=' . ($rdDb['host'] ?? '127.0.0.1') . ';port=' . (int) ($rdDb['port'] ?? 3306) . ';dbname=' . ($rdDb['database'] ?? '') . ';charset=utf8mb4',
	(string) ($rdDb['username'] ?? ''), (string) ($rdDb['password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$rdSite->exec("SET time_zone = '+00:00'");

$rdImports  = $basePath . '/storage/imports';
$rdHad      = is_dir($rdImports) ? (glob($rdImports . '/projectpier-*', GLOB_ONLYDIR) ?: []) : [];
$rdAccounts = [];
$rdIni      = $upload . '-rd-%s.ini';

$rdRm = static function (string $dir) use (&$rdRm): void
	{
	foreach (scandir($dir) ?: [] as $f)
		{
		if ($f !== '.' && $f !== '..')
			{
			is_dir($dir . '/' . $f) ? $rdRm($dir . '/' . $f) : unlink($dir . '/' . $f);
			}
		}

	rmdir($dir);
	};

// A throwaway account with an Owner, anna@<host> and Olive (matched by email), as sections RP and RI.
$rdAccount = static function (string $name) use ($rdSite, $rdHost, &$rdAccounts): array
	{
	$slug = 'selftest-e1rd-' . bin2hex(random_bytes(3));
	$rdSite->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')->execute(['n' => $name, 's' => $slug, 'z' => 'America/Chicago']);
	$id           = (int) $rdSite->lastInsertId();
	$rdAccounts[] = $id;
	$roles        = bfm_selftest_seed($rdSite, $id);
	$add          = static function (string $login, string $display, ?string $contact, bool $owner) use ($rdSite, $id, $roles): int
		{
		$rdSite->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, contact_email, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :c, :lim, :o, 1, NOW())')->execute(['a' => $id, 'l' => $login, 'd' => $display,
			'h' => PasswordHasher::hash('a long test password for e1'), 'c' => $contact, 'lim' => $roles['full'], 'o' => $owner ? 1 : 0]);

		return (int) $rdSite->lastInsertId();
		};

	return ['id' => $id, 'slug' => $slug, 'roles' => $roles, 'owner' => $add('owner@' . $rdHost, 'Test Owner', 'owner@' . $rdHost, true),
		'anna' => $add('anna@' . $rdHost, 'Anna Here', null, false), 'olive' => $add('olive.here@' . $rdHost, 'Olive Here', 'olive@pp.example', false)];
	};

$rdRun = static function (array $args) use ($basePath): array
	{
	$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($basePath . '/bin/projectpier-import.php');

	foreach ($args as $a)
		{
		$cmd .= ' ' . escapeshellarg($a);
		}

	exec($cmd . ' 2>&1', $out, $code);

	return [$code, implode("\n", $out)];
	};

$rdSettings = static function (string $px) use ($rdDb, $ppDatabase, $upload, $rdIni): string
	{
	$f = sprintf($rdIni, $px);
	file_put_contents($f, 'host = ' . ($rdDb['host'] ?? '127.0.0.1') . "\nport = " . (int) ($rdDb['port'] ?? 3306) . "\ndatabase = {$ppDatabase}\nuser = "
		. ($rdDb['username'] ?? '') . "\npassword = \"" . ($rdDb['password'] ?? '') . "\"\nprefix = {$px}\n" . ($px === 'pp_' ? "upload = {$upload}\n" : ''));

	return $f;
	};

$rdOne = static function (string $sql, array $args = []) use ($rdSite): mixed
	{
	$st = $rdSite->prepare($sql);
	$st->execute($args);

	return $st->fetchColumn();
	};

// Imported project ids by plan key, and imported people by ProjectPier id.
$rdIds = static function (int $a) use ($rdSite): array
	{
	$pid = [];
	$who = [];

	foreach ($rdSite->query("SELECT setting_key, setting_value FROM settings WHERE account_id = {$a} AND setting_key LIKE 'import.projectpier.%'")->fetchAll() as $s)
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

// Each discussion of an account by title: its row, its opening post and its comments (oldest first).
$rdTalks = static function (int $a) use ($rdSite): array
	{
	$out = [];

	foreach ($rdSite->query('SELECT d.*, c.body AS post, c.author_id AS post_by, c.created_at AS post_at FROM discussions d'
		. ' JOIN comments c ON c.id = d.opening_comment_id WHERE d.account_id = ' . $a)->fetchAll() as $d)
		{
		$d['comments'] = $rdSite->query('SELECT c.* FROM discussion_comments dc JOIN comments c ON c.id = dc.comment_id WHERE dc.discussion_id = ' . (int) $d['id']
			. ' AND c.id <> ' . (int) $d['opening_comment_id'] . ' ORDER BY c.id')->fetchAll();
		$out[(string) $d['title']] = $d;
		}

	return $out;
	};

// Tag names on each thing of an account: "item:<title>" or "discussion:<title>" => sorted names.
$rdTags = static function (int $a) use ($rdSite): array
	{
	$out = [];

	foreach (['item' => ['item_tags', 'item_id', 'items'], 'discussion' => ['discussion_tags', 'discussion_id', 'discussions']] as $kind => [$link, $col, $table])
		{
		foreach ($rdSite->query("SELECT x.title, t.name FROM `{$link}` l JOIN tags t ON t.id = l.tag_id JOIN `{$table}` x ON x.id = l.`{$col}`"
			. " WHERE l.account_id = {$a} ORDER BY t.name")->fetchAll() as $r)
			{
			$out[$kind . ':' . $r['title']][] = (string) $r['name'];
			}
		}

	ksort($out);

	return $out;
	};

try
	{
	foreach (E1PpFixture::variants() as $px => $v)
		{
		E1PpFixture::build($pp, $px, $v['storage'] === 'fs' ? $upload : null);
		}

	// ------------------------------------------------- A: the run, the list
	$A   = $rdAccount('E1 discussions test');
	$ini = $rdSettings('pp_');
	$acc = '--account=' . $A['id'];

	$logFrom = (int) $rdOne('SELECT COALESCE(MAX(id), 0) FROM activity_log');
	[$code, $out]   = $rdRun(['--check', $acc, '--settings=' . $ini]);
	[$code2, $out2] = $rdRun(['--import', $acc, '--settings=' . $ini]);
	$check('RD-A --check and --import run; the import says how many discussions, comments and tags it made', $code === 0 && $code2 === 0
		&& str_contains($out2, 'Projects: 4 of 4 made')
		&& str_contains($out2, 'Discussions: 6 made (messages, and "Links" with 3 links), with 9 comments on them. Tags: 26 made, put on 28 things.'),
		$out . "\n" . $out2);
	$check('RD-A the import\'s record lists them', preg_match('~What was done: (.+)/import\.md~', $out2, $m) === 1
		&& str_contains((string) file_get_contents($m[1] . '/import.md'), '- Discussions: 6 (made from messages')
		&& str_contains((string) file_get_contents($m[1] . '/made.csv'), 'closed (comments were off in ProjectPier)')
		&& str_contains((string) file_get_contents($m[1] . '/made.csv'), 'tag put on message: Kickoff'));

	[$pid, $P] = $rdIds($A['id']);
	$P[2]      = $A['olive'];
	$ctx       = ToolContext::open($basePath, 'e1-selftest', $A['slug']);
	$list      = $ctx->discussions()->list($pid['project:1']);
	// Part 7: project 1's links are one "Links" discussion, active when its last link was added.
	$check('RD-A the site\'s discussions list: project 1\'s four, latest activity first, with their comment counts', array_map(static fn (array $d): string =>
		$d['title'] . '/' . $d['comments'] . '/' . ($d['closed'] ? 'closed' : 'open'), $list) === ['Links/3/open', 'Salary talk/1/open', 'Kickoff/4/open', 'Closed thread/0/closed'],
		json_encode($list));

	$T = $rdTalks($A['id']);
	$check('RD-A six discussions in the account (five messages and "Links"), each in its own project', count($T) === 6
		&& (int) $T['Kickoff']['project_id'] === $pid['project:1'] && (int) $T['Links']['project_id'] === $pid['project:1'] && (int) $T["Archiv f\u{00FC}r J\u{00FC}rgen"]['project_id'] === $pid['project:3']
		&& (int) ($T['Message 5']['project_id'] ?? 0) === $pid['project:4'], json_encode(array_keys($T)));

	// --------------------------------------------------- B: each discussion
	$K = $T['Kickoff'];
	$check('RD-B a message: made when and by whom, its opening post with the additional text and the milestone line', $K['created_at'] === '2010-01-05 10:00:00'
		&& $K['post_at'] === '2010-01-05 10:00:00' && (int) $K['post_by'] === $P[1]
		&& $K['post'] === "Welcome to the project.\n\nFirst meeting Monday.\n\nAdditional text\n\nAgenda: scope, budget, dates.\n\nMilestone: Launch"
		. "\n\nAttached in ProjectPier:\n\n- [spec.txt](" . rtrim($rdUrl, '/') . '/projects/' . $pid['project:1'] . '/files/'
		. (int) $rdOne("SELECT id FROM files WHERE account_id = ? AND name = 'spec.txt'", [$A['id']]) . '), in Docs', json_encode($K));
	$check('RD-B its comments oldest first, with their writers and dates: an anonymous one in the Owner\'s name, a private-marked one like the rest',
		array_map(static fn (array $c): string => $c['created_at'] . ' ' . $c['author_id'] . ' ' . $c['body'], $K['comments']) === [
			'2010-01-05 11:00:00 ' . $A['olive'] . ' Monday works for me.', '2010-01-05 12:00:00 ' . $P[3] . ' Can we start at ten?',
			'2010-01-06 12:00:00 ' . $A['owner'] . " From Visitor Vera (anonymous in ProjectPier):\n\nLovely project!",
			'2010-01-06 13:00:00 ' . $P[1] . ' Between us: the budget is tight.'], json_encode(array_column($K['comments'], 'body')));
	$check('RD-B last activity at its newest comment; open; not changed, not binned', $K['last_activity_at'] === '2010-01-06 13:00:00' && $K['comments_closed_at'] === null
		&& $K['updated_at'] === null && $K['deleted_at'] === null);
	$C = $T['Closed thread'];
	$check('RD-B a message whose comments were off: closed at its last activity, by the Owner', $C['comments_closed_at'] === '2010-01-06 10:00:00'
		&& (int) $C['comments_closed_by_id'] === $A['owner'] && $C['last_activity_at'] === '2010-01-06 10:00:00' && (int) $C['post_by'] === $A['olive'] && $C['comments'] === []);
	$check('RD-B a private-marked message is in its own project, with its comment', (int) $T['Salary talk']['project_id'] === $pid['project:1']
		&& array_column($T['Salary talk']['comments'], 'body') === ['Agreed.']);
	$M5 = $T['Message 5'] ?? [];
	$check('RD-B a message with no title or text, by someone ProjectPier no longer has: "Message 5", in the Owner\'s name, the writer named first, closed',
		($M5['post'] ?? '') === "From ProjectPier user 99 (no longer there):\n\n(no text)" && (int) ($M5['post_by'] ?? 0) === $A['owner']
		&& ($M5['comments_closed_at'] ?? '') === '2011-05-10 10:00:00', json_encode($M5));
	$check('RD-B a message in the done project keeps its title\'s letters and its comment', array_column($T["Archiv f\u{00FC}r J\u{00FC}rgen"]['comments'], 'body')
		=== ['Bad bytes only in the old variant.']);
	$show = $ctx->discussions()->show((int) $K['id']);
	$thr  = $ctx->comments()->thread('discussion', (int) $K['id']);
	$check('RD-B the site\'s own discussion page reads it: the post, then four comments in order', ($show['post']['body'] ?? $show['post']['text'] ?? null) !== null
		&& (int) $show['authorId'] === $P[1] && array_map(static fn (array $c): string => mb_substr((string) ($c['body'] ?? ''), 0, 12, 'UTF-8'), $thr['comments'])
		=== ['Monday works', 'Can we start', 'From Visitor', 'Between us: '], json_encode([array_keys($show['post'] ?? []), array_column($thr['comments'], 'body')]));
	$check('RD-B every discussion comment is of its discussion\'s kind and project, typed by its author', (int) $rdOne('SELECT COUNT(*) FROM comments c'
		. ' JOIN discussion_comments dc ON dc.comment_id = c.id JOIN discussions d ON d.id = dc.discussion_id'
		. " WHERE c.account_id = ? AND (c.kind <> 'discussion' OR c.project_id <> d.project_id OR c.written_by_id IS NOT NULL OR c.edited_at IS NOT NULL)", [$A['id']]) === 0
		&& (int) $rdOne("SELECT COUNT(*) FROM comments WHERE account_id = ? AND kind = 'discussion'", [$A['id']]) === 15);

	// ---------------------------------------------------------- C: tags
	$G = $rdTags($A['id']);
	$labels = array_map(static fn (int $n): string => sprintf('label %02d', $n), range(1, 20));
	$check('RD-C tags on items (a ticket too, Part 7) and discussions, one name per project whatever the case', ($G['discussion:Kickoff'] ?? []) === ['Important', 'urgent']
		&& ($G['item:Wireframes'] ?? []) === ['design'] && ($G['item:Pick colours'] ?? []) === ['design'] && ($G['item:Budget review'] ?? []) === ['money']
		&& ($G['discussion:Closed thread'] ?? []) === $labels && ($G['item:Login broken'] ?? []) === ['login'] && count($G) === 6, json_encode($G));
	$tags = [];

	foreach ($rdSite->query('SELECT * FROM tags WHERE account_id = ' . $A['id'])->fetchAll() as $r)
		{
		$tags[(string) $r['name']] = $r;
		}

	$check('RD-C 26 tags, all in project 1, no colors; "docs" made with its file (Part 6), "login" with its ticket (Part 7)', count($tags) === 26 && isset($tags['docs'])
		&& isset($tags['login']) && !isset($tags['Design'])
		&& count(array_filter($tags, static fn (array $r): bool => (int) $r['project_id'] === $pid['project:1'] && $r['color'] === null)) === 26, json_encode(array_keys($tags)));
	$check('RD-C a tag is made by whoever first used the name, when; "Important" by the message\'s writer on its date', $tags['Important']['created_at'] === '2010-01-05 10:00:00'
		&& (int) $tags['Important']['created_by_id'] === $P[1] && $tags['urgent']['created_at'] === '2010-02-10 09:00:00' && (int) $tags['urgent']['created_by_id'] === $A['olive']
		&& $tags['label 01']['created_at'] === '2010-02-11 09:01:00' && (int) $tags['label 01']['created_by_id'] === $P[3]);
	$links = $rdSite->query('SELECT l.added_by_id, l.added_at, l.written_by_id, t.name FROM discussion_tags l JOIN tags t ON t.id = l.tag_id'
		. ' WHERE l.discussion_id = ' . (int) $K['id'] . ' ORDER BY t.name')->fetchAll();
	$check('RD-C each tag link by who put it on and when; "IMPORTANT" on a message already marked important put on once', array_map(static fn (array $r): string =>
		$r['name'] . ' ' . $r['added_by_id'] . ' ' . $r['added_at'] . ' ' . ($r['written_by_id'] ?? '-'), $links) === ['Important ' . $P[1] . ' 2010-01-05 10:00:00 -',
		'urgent ' . $A['olive'] . ' 2010-02-10 09:00:00 -'], json_encode($links));
	$check('RD-C no thing over 20 tags, no project over 200', (int) $rdOne('SELECT COALESCE(MAX(n), 0) FROM (SELECT COUNT(*) AS n FROM discussion_tags WHERE account_id = ?'
		. ' GROUP BY discussion_id UNION ALL SELECT COUNT(*) FROM item_tags WHERE account_id = ? GROUP BY item_id) x', [$A['id'], $A['id']]) === 20
		&& (int) $rdOne('SELECT COALESCE(MAX(n), 0) FROM (SELECT COUNT(*) AS n FROM tags WHERE account_id = ? GROUP BY project_id) x', [$A['id']]) <= 200);

	// The 200 a project: 190 more names on project 1's items (at most 19 on one), planned only.
	$things = [['ProjectTasks', 1], ['ProjectTasks', 2], ['ProjectTasks', 3], ['ProjectTasks', 30], ['ProjectTaskLists', 1], ['ProjectTaskLists', 2],
		['ProjectTaskLists', 3], ['ProjectTaskLists', 4], ['ProjectTaskLists', 5], ['ProjectMilestones', 1], ['ProjectMilestones', 3]];
	$ins = $pp->prepare('INSERT INTO `pp_tags` (`project_id`, `tag`, `rel_object_id`, `rel_object_manager`, `created_on`, `created_by_id`) VALUES (1, ?, ?, ?, ?, 2)');

	for ($n = 0; $n < 190; $n++)
		{
		[$man, $obj] = $things[$n % 11];
		$ins->execute([sprintf('extra %03d', $n), $obj, $man, gmdate('Y-m-d H:i:s', gmmktime(0, 0, $n, 1, 1, 2011))]);
		}

	$src   = Source::open(['host' => (string) ($rdDb['host'] ?? '127.0.0.1'), 'port' => (int) ($rdDb['port'] ?? 3306), 'database' => $ppDatabase,
		'user' => (string) ($rdDb['username'] ?? ''), 'password' => (string) ($rdDb['password'] ?? ''), 'prefix' => 'pp_', 'upload' => $upload]);
	$B     = $rdAccount('E1 discussions test, planned');
	$facts = SiteFacts::read($rdSite, (string) $B['id'], $rdUrl);
	$plan  = (new Planner($src, $facts, gmdate('Y-m-d H:i:s'), \Bfm\Core\Import\ProjectPier\FileMaker::forAccount($rdSite, $facts->account['id'])))->build();
	$in1   = array_filter($plan->things, static fn (array $t): bool => $t['kind'] === 'tag' && $t['project'] === 'project:1');
	$over  = array_filter($plan->leftOut, static fn (array $r): bool => $r['table'] === 'tags' && str_contains($r['why'], 'already has 200 tags'));
	$check('RD-C 200 tags at most in one project: the earliest kept, the 16 latest left out and reported', count($in1) === 200 && count($over) === 16
		&& isset($plan->things['tag:project:1:extra 173']) && !isset($plan->things['tag:project:1:extra 174']) && isset($plan->things['tag:project:1:docs'])
		&& array_column($over, 'what') === array_map(static fn (int $n): string => sprintf('extra %03d', $n), range(174, 189)), count($in1) . '/' . count($over));
	$pp->exec("DELETE FROM `pp_tags` WHERE `tag` LIKE 'extra %'");

	// ------------------------------------------- D: nothing sent, the log
	$check('RD-D nothing sent and nothing new to read: no mentions, seen marks, notifications, follows or mail', (int) $rdOne('SELECT COUNT(*) FROM comment_mentions WHERE account_id = ?', [$A['id']]) === 0
		&& (int) $rdOne('SELECT COUNT(*) FROM discussion_seen WHERE account_id = ?', [$A['id']]) === 0
		&& (int) $rdOne('SELECT COUNT(*) FROM notifications WHERE account_id = ?', [$A['id']]) === 0
		&& (int) $rdOne('SELECT COUNT(*) FROM discussion_follows WHERE account_id = ?', [$A['id']]) === 0
		&& (int) $rdOne('SELECT COUNT(*) FROM mail_queue WHERE account_id = ?', [$A['id']]) === 0);
	$acts = $rdSite->query("SELECT action, details FROM activity_log WHERE id > {$logFrom} AND account_id = {$A['id']}")->fetchAll();
	$check('RD-D the log holds only the import\'s lines; project 1\'s says 4 discussions, 3 links, 26 tags on 28 things', count(array_filter($acts, static fn (array $l): bool =>
		!in_array($l['action'], ['user.created', 'project.imported'], true))) === 0
		&& count(array_filter($acts, static fn (array $l): bool => $l['action'] === 'project.imported' && str_contains((string) $l['details'], '"discussions":4')
		&& str_contains((string) $l['details'], '"links":3') && str_contains((string) $l['details'], '"tags":26') && str_contains((string) $l['details'], '"tagged":28'))) === 1,
		json_encode(array_column($acts, 'details')));

	// ------------------------------------------- E: the site's own services
	$refused = false;

	try
		{
		$ctx->comments()->add('discussion', (int) $C['id'], 'One more.');
		}
	catch (CommentRefused)
		{
		$refused = true;
		}
	catch (\Throwable)
		{
		}

	$ctx->comments()->reopen('discussion', (int) $C['id']);
	$open = false;

	try
		{
		$ctx->comments()->add('discussion', (int) $C['id'], 'One more.');
		}
	catch (CommentRefused)
		{
		}
	catch (\LogicException)
		{
		$open = true; // past the closed check: a tool has no person to write as
		}

	$check('RD-E the closed discussion refuses a comment; reopened by the site, it takes one', $refused && $open
		&& $rdOne('SELECT comments_closed_at FROM discussions WHERE id = ?', [$C['id']]) === null);

	// ------------------------------------------------- F: one that fails
	$plan = (new Planner($src, $facts, gmdate('Y-m-d H:i:s'), \Bfm\Core\Import\ProjectPier\FileMaker::forAccount($rdSite, $facts->account['id'])))->build();
	$plan->things['comment:1']['parent'] = 'message:4';
	$tenant = new TenantContext();
	$tenant->bind($B['id']);
	$res = (new Importer($rdSite, $tenant, $plan, $facts, $src))->run();
	$check('RD-F a comment whose discussion is not in its project fails that project, named with why', str_contains($res['failed']['project:1'] ?? '', 'the discussion for comment:1')
		&& isset($res['failed']['project:2']) && array_keys($res['projects']) === ['project:3', 'project:4'], json_encode($res['failed']));
	$check('RD-F ... nothing of it is left: no discussion, comment, tag or tag link of project 1; the other two made with theirs',
		(int) $rdOne('SELECT COUNT(*) FROM discussions WHERE account_id = ?', [$B['id']]) === 2
		&& (int) $rdOne("SELECT COUNT(*) FROM comments WHERE account_id = ? AND kind = 'discussion'", [$B['id']]) === 3
		&& (int) $rdOne('SELECT COUNT(*) FROM tags WHERE account_id = ?', [$B['id']]) === 0
		&& (int) $rdOne('SELECT COUNT(*) FROM discussion_tags WHERE account_id = ?', [$B['id']]) + (int) $rdOne('SELECT COUNT(*) FROM item_tags WHERE account_id = ?', [$B['id']]) === 0);

	$D = $rdAccount('E1 discussions test, a tag fails');
	$factsD = SiteFacts::read($rdSite, (string) $D['id'], $rdUrl);
	$plan   = (new Planner($src, $factsD, gmdate('Y-m-d H:i:s'), \Bfm\Core\Import\ProjectPier\FileMaker::forAccount($rdSite, $factsD->account['id'])))->build();
	$plan->things['tag:project:1:urgent']['created_by'] = 'new:404';
	$tenantD = new TenantContext();
	$tenantD->bind($D['id']);
	$res = (new Importer($rdSite, $tenantD, $plan, $factsD, $src))->run();
	$check('RD-F a tag that cannot be written fails its project too; its items and discussions go with it', str_contains($res['failed']['project:1'] ?? '', 'no one here for new:404')
		&& (int) $rdOne('SELECT COUNT(*) FROM tags WHERE account_id = ?', [$D['id']]) === 0
		&& (int) $rdOne('SELECT COUNT(*) FROM items WHERE account_id = ?', [$D['id']]) === 9
		&& (int) $rdOne('SELECT COUNT(*) FROM discussions WHERE account_id = ?', [$D['id']]) === 2, json_encode($res['failed']));

	// ----------------------------------------------------- G: the old_ variant
	$O    = $rdAccount('E1 discussions test, old_');
	$iniO = $rdSettings('old_');
	[$code, $out]   = $rdRun(['--check', '--account=' . $O['id'], '--settings=' . $iniO]);
	[$code2, $out2] = $rdRun(['--import', '--account=' . $O['id'], '--settings=' . $iniO]);
	$TO = $rdTalks($O['id']);
	$check('RD-G the old_ variant: the same discussions, comments and tags', $code === 0 && $code2 === 0
		&& str_contains($out2, 'Discussions: 6 made (messages, and "Links" with 3 links), with 9 comments on them. Tags: 26 made, put on 28 things.')
		&& array_keys($TO) == array_keys($T) && $rdTags($O['id']) === $G, $out . "\n" . $out2);
	$check('RD-G ... its comment with bad bytes kept readable, the umlauts in its title kept', array_column($TO["Archiv f\u{00FC}r J\u{00FC}rgen"]['comments'] ?? [], 'body')
		=== ["Bad bytes: \u{00C3}( end."]);
	}
finally
	{
	foreach (array_reverse($rdAccounts) as $id)
		{
		$rdSite->prepare('DELETE FROM settings WHERE account_id = ?')->execute([$id]);
		bfm_selftest_purge($rdSite, $id);
		$e1DropBytes((int) $id);
		$rdSite->prepare('DELETE FROM accounts WHERE id = ?')->execute([$id]);
		}

	E1PpFixture::drop($pp, 'pp_');
	E1PpFixture::drop($pp, 'old_');

	foreach (['pp_', 'old_'] as $px)
		{
		if (is_file(sprintf($rdIni, $px)))
			{
			unlink(sprintf($rdIni, $px));
			}
		}

	foreach (is_dir($rdImports) ? (glob($rdImports . '/projectpier-*', GLOB_ONLYDIR) ?: []) : [] as $d)
		{
		if (!in_array($d, $rdHad, true))
			{
			$rdRm($d);
			}
		}
	}
