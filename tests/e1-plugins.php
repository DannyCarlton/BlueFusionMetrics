<?php
declare(strict_types=1);

/**
 * E1 self-test, section RX (E1-BUILDPLAN.md Part 7): the plugins' data
 * (Q12 A). Included by bin/e1-selftest.php, which supplies $check, $pp (a
 * PDO on the test database), $ppDatabase, $upload, $basePath and
 * $e1DropBytes.
 *
 *   RX-A  --check names how many tickets, wiki pages and links; --import says
 *         what it made
 *   RX-B  tickets: items under one level-1 "Tickets" item after "Without a
 *         milestone", by id; type, priority, state, category and milestone
 *         in the notes; closed ones done with their date and who; who each
 *         is for; their comments and each change a comment, in order; a
 *         ticket in a project with no milestones, and one naming a milestone
 *         that is gone; the tags on tickets; through the site's own pages
 *   RX-C  the wiki: a "Wiki" folder of Markdown files, each revision a
 *         version with its writer and date and ProjectPier's text byte for
 *         byte; one name once in a place (a ProjectPier folder named wiki,
 *         two pages named Home); an empty page refused by the site's upload
 *         check, its text kept in the report's folder
 *   RX-D  links: one "Links" discussion a project, a comment a link, a web
 *         address as a link and anything else as plain text (never a
 *         javascript: link)
 *   RX-E  nothing sent; the log line counts tickets, wiki pages and links;
 *         the rest (time, reminders, forms, subscriptions, the log,
 *         companies, contacts) only in the check's report
 *   RX-F  a ticket comment or a wiki version that cannot be written fails its
 *         project: nothing of it is left, no byte on disk
 *   RX-G  the old_ variant (latin1, files in the database) gives the same
 *
 * Makes throwaway accounts (slug selftest-e1rx-...) and removes them, their
 * stored files on disk and the report folders it made, at the end.
 */

use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Cli\ToolContext;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Files\FilesConfig;
use Bfm\Core\Import\ProjectPier\FileMaker;
use Bfm\Core\Import\ProjectPier\Importer;
use Bfm\Core\Import\ProjectPier\Planner;
use Bfm\Core\Import\ProjectPier\SiteFacts;
use Bfm\Core\Import\ProjectPier\Source;
use Bfm\Core\Text\Markdown;

require_once dirname(__DIR__) . '/tests/E1PpFixture.php';
require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';

$rxCfg  = bfm_config();
$rxDb   = (array) ($rxCfg['db'] ?? []);
$rxUrl  = (string) ($rxCfg['app']['url'] ?? 'http://localhost');
$rxHost = strtolower((string) parse_url($rxUrl, PHP_URL_HOST));
$rxSite = new PDO('mysql:host=' . ($rxDb['host'] ?? '127.0.0.1') . ';port=' . (int) ($rxDb['port'] ?? 3306) . ';dbname=' . ($rxDb['database'] ?? '') . ';charset=utf8mb4',
	(string) ($rxDb['username'] ?? ''), (string) ($rxDb['password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$rxSite->exec("SET time_zone = '+00:00'");

$rxStore    = FilesConfig::fromConfig($rxCfg, $basePath)->storage;
$rxImports  = $basePath . '/storage/imports';
$rxHad      = is_dir($rxImports) ? (glob($rxImports . '/projectpier-*', GLOB_ONLYDIR) ?: []) : [];
$rxAccounts = [];
$rxIni      = $upload . '-rx-%s.ini';
$rxWiki     = E1PpFixture::wikiContents();

$rxRm = static function (string $dir) use (&$rxRm): void
	{
	foreach (scandir($dir) ?: [] as $f)
		{
		if ($f !== '.' && $f !== '..')
			{
			is_dir($dir . '/' . $f) ? $rxRm($dir . '/' . $f) : unlink($dir . '/' . $f);
			}
		}

	rmdir($dir);
	};

// A throwaway account with an Owner, anna@<host> and Olive (matched by email), as the sections before.
$rxAccount = static function (string $name) use ($rxSite, $rxHost, &$rxAccounts): array
	{
	$slug = 'selftest-e1rx-' . bin2hex(random_bytes(3));
	$rxSite->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')->execute(['n' => $name, 's' => $slug, 'z' => 'America/Chicago']);
	$id           = (int) $rxSite->lastInsertId();
	$rxAccounts[] = $id;
	$roles        = bfm_selftest_seed($rxSite, $id);
	$add          = static function (string $login, string $display, ?string $contact, bool $owner) use ($rxSite, $id, $roles): int
		{
		$rxSite->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, contact_email, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :c, :lim, :o, 1, NOW())')->execute(['a' => $id, 'l' => $login, 'd' => $display,
			'h' => PasswordHasher::hash('a long test password for e1'), 'c' => $contact, 'lim' => $roles['full'], 'o' => $owner ? 1 : 0]);

		return (int) $rxSite->lastInsertId();
		};

	return ['id' => $id, 'slug' => $slug, 'roles' => $roles, 'owner' => $add('owner@' . $rxHost, 'Test Owner', 'owner@' . $rxHost, true),
		'anna' => $add('anna@' . $rxHost, 'Anna Here', null, false), 'olive' => $add('olive.here@' . $rxHost, 'Olive Here', 'olive@pp.example', false)];
	};

$rxRun = static function (array $args) use ($basePath): array
	{
	$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($basePath . '/bin/projectpier-import.php');

	foreach ($args as $a)
		{
		$cmd .= ' ' . escapeshellarg($a);
		}

	exec($cmd . ' 2>&1', $out, $code);

	return [$code, implode("\n", $out)];
	};

$rxSettings = static function (string $px) use ($rxDb, $ppDatabase, $upload, $rxIni): string
	{
	$f = sprintf($rxIni, $px);
	file_put_contents($f, 'host = ' . ($rxDb['host'] ?? '127.0.0.1') . "\nport = " . (int) ($rxDb['port'] ?? 3306) . "\ndatabase = {$ppDatabase}\nuser = "
		. ($rxDb['username'] ?? '') . "\npassword = \"" . ($rxDb['password'] ?? '') . "\"\nprefix = {$px}\n" . ($px === 'pp_' ? "upload = {$upload}\n" : ''));

	return $f;
	};

$rxSource = static function (string $px) use ($rxDb, $ppDatabase, $upload): Source
	{
	return Source::open(['host' => (string) ($rxDb['host'] ?? '127.0.0.1'), 'port' => (int) ($rxDb['port'] ?? 3306), 'database' => $ppDatabase,
		'user' => (string) ($rxDb['username'] ?? ''), 'password' => (string) ($rxDb['password'] ?? ''), 'prefix' => $px, 'upload' => $px === 'pp_' ? $upload : null]);
	};

$rxOne = static function (string $sql, array $args = []) use ($rxSite): mixed
	{
	$st = $rxSite->prepare($sql);
	$st->execute($args);

	return $st->fetchColumn();
	};

// Imported project ids by plan key, and imported people by ProjectPier id.
$rxIds = static function (int $a) use ($rxSite): array
	{
	$pid = [];
	$who = [];

	foreach ($rxSite->query("SELECT setting_key, setting_value FROM settings WHERE account_id = {$a} AND setting_key LIKE 'import.projectpier.%'")->fetchAll() as $s)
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

// The account's items under "Tickets": title => row (with its project).
$rxTickets = static function (int $a) use ($rxSite): array
	{
	$out = [];

	foreach ($rxSite->query("SELECT i.* FROM items i JOIN items g ON g.id = i.parent_id WHERE i.account_id = {$a} AND g.title = 'Tickets' AND g.level = 1 ORDER BY i.id")->fetchAll() as $r)
		{
		$out[(string) $r['title']] = $r;
		}

	return $out;
	};

// One wiki page's versions by number: the text stored, who uploaded it and when.
$rxPage = static function (int $a, string $folder, string $name, int $project) use ($rxSite, $rxStore): array
	{
	$st = $rxSite->prepare('SELECT v.number, v.uploaded_by_id, v.created_at, v.uploaded_name, m.storage_name, f.id AS file_id, f.author_id, f.created_at AS made'
		. ' FROM files f JOIN folders d ON d.id = f.folder_id JOIN file_versions v ON v.file_id = f.id JOIN stored_files m ON m.id = v.stored_file_id'
		. ' WHERE f.account_id = ? AND f.project_id = ? AND d.name = ? AND f.name = ? ORDER BY v.number');
	$st->execute([$a, $project, $folder, $name]);
	$out = [];

	foreach ($st->fetchAll() as $r)
		{
		$r['text'] = (string) @file_get_contents((new \Bfm\Core\Files\FileStorage($rxStore, $rxStore))->path($a, (string) $r['storage_name']));
		$out[(int) $r['number']] = $r;
		}

	return $out;
	};

// Stored files on disk for an account (names), and how many stored_files rows it has.
$rxDisk = static function (int $a) use ($rxStore, $rxOne): array
	{
	$names = [];
	$dir   = $rxStore . DIRECTORY_SEPARATOR . $a;

	if (is_dir($dir))
		{
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f)
			{
			$names[] = $f->getFilename();
			}
		}

	return [$names, (int) $rxOne('SELECT COUNT(*) FROM stored_files WHERE account_id = ?', [$a])];
	};

try
	{
	foreach (E1PpFixture::variants() as $px => $v)
		{
		E1PpFixture::build($pp, $px, $v['storage'] === 'fs' ? $upload : null);
		}

	// --------------------------------------------------- A: the run
	$A   = $rxAccount('E1 plugins test');
	$ini = $rxSettings('pp_');
	$acc = '--account=' . $A['id'];

	$logFrom = (int) $rxOne('SELECT COALESCE(MAX(id), 0) FROM activity_log');
	[$code, $out]   = $rxRun(['--check', $acc, '--settings=' . $ini]);
	[$code2, $out2] = $rxRun(['--import', $acc, '--settings=' . $ini]);
	$check('RX-A --check names the tickets, wiki pages and links; --import says what it made', $code === 0 && $code2 === 0
		&& str_contains($out, 'Of these: 4 tickets (items under "Tickets"), 4 wiki pages (Markdown files in "Wiki"), 3 links (comments on one "Links" discussion).')
		&& str_contains($out2, 'Projects: 4 of 4 made') && str_contains($out2, '4 tickets under "Tickets"') && str_contains($out2, '"Links" with 3 links')
		&& str_contains($out2, '(4 wiki pages)'), $out . "\n" . $out2);
	$repDir = preg_match('~The report: (.+)/report\.md~', $out, $m) === 1 ? $m[1] : '';
	$impDir = preg_match('~What was done: (.+)/import\.md~', $out2, $m) === 1 ? $m[1] : '';
	$impMd  = $impDir === '' ? '' : (string) @file_get_contents($impDir . '/import.md');
	$check('RX-A the import\'s record says what Part 7 made and what is only in the report', str_contains($impMd, ' tickets under a "Tickets" item')
		&& str_contains($impMd, '3 links, a comment each') && str_contains($impMd, '4 of the files are wiki pages')
		&& str_contains($impMd, 'Not imported, only in the check\'s report: time records') && !str_contains($impMd, 'not made yet'), $impMd);

	[$pid, $P] = $rxIds($A['id']);
	$P[2]      = $A['olive'];
	$p1        = $pid['project:1'];
	$ctx       = ToolContext::open($basePath, 'e1-selftest', $A['slug']);

	// ---------------------------------------------------- B: tickets
	$tree = array_map(static fn (array $r): string => $r['depth'] . ':' . $r['title'], $ctx->items()->tree($p1)['items']);
	$from = array_search('0:Tickets', $tree, true);
	$check('RX-B project 1: "Tickets" last at the top, after "Without a milestone"; its tickets under it by id', $from !== false
		&& array_slice($tree, (int) $from) === ['0:Tickets', '1:Login broken', '1:Add a search box', '1:Owner-only ticket']
		&& array_search('0:Without a milestone', $tree, true) < $from, json_encode($tree));
	$G = $rxSite->query("SELECT * FROM items WHERE account_id = {$A['id']} AND project_id = {$p1} AND title = 'Tickets'")->fetch();
	$check('RX-B "Tickets": level 1, by no one, on the project\'s made date, saying what it holds, open', (int) $G['level'] === 1 && $G['parent_id'] === null
		&& $G['created_by_id'] === null && $G['created_at'] === '2010-01-04 09:00:00' && $G['notes'] === 'Tickets from ProjectPier.' && $G['completed_at'] === null);
	$T = $rxTickets($A['id']);
	$L = $T['Login broken'] ?? [];
	$check('RX-B a ticket: made when and by whom, its description, then type, priority, state, category and milestone in its notes', ($L['created_at'] ?? '') === '2010-03-01 09:00:00'
		&& (int) $L['created_by_id'] === $P[3] && (int) $L['level'] === 2
		&& $L['notes'] === "Ticket 1 details.\n\nType: defect\nPriority: critical\nState: fixed\nCategory: Bugs\nMilestone: Launch", json_encode($L));
	$check('RX-B ... closed in ProjectPier: done here on its closed date, by who closed it, its own click', $L['completed_at'] === '2010-03-02 10:00:00'
		&& (int) $L['completed_by_id'] === $A['olive'] && (int) $L['completed_with_id'] === (int) $L['id']);
	$check('RX-B open tickets stay open; no due day where ProjectPier had none', $T['Add a search box']['completed_at'] === null && $T['Owner-only ticket']['completed_at'] === null
		&& $T['Add a search box']['due_on'] === null && $T['Add a search box']['notes'] === "Ticket 2 details.\n\nType: feature request\nPriority: minor\nState: opened");
	$as = $rxSite->query("SELECT i.title, a.user_id FROM item_assignees a JOIN items i ON i.id = a.item_id WHERE a.account_id = {$A['id']}"
		. " AND i.title IN ('Login broken', 'Add a search box', 'Owner-only ticket', 'Shelf is loose') ORDER BY i.title")->fetchAll();
	$check('RX-B who each ticket is for, as in ProjectPier', array_map(static fn (array $r): string => $r['title'] . ':' . $r['user_id'], $as)
		=== ['Login broken:' . $A['olive'], 'Owner-only ticket:' . $P[1]], json_encode($as));
	$check('RX-B a private-marked ticket is in its own project like the rest, and listed in private.csv', (int) $T['Owner-only ticket']['project_id'] === $p1
		&& str_contains((string) @file_get_contents($repDir . '/private.csv'), 'Owner-only ticket'));

	$thread = $ctx->comments()->thread('item', (int) $L['id']);
	$C      = $rxSite->query('SELECT c.body, c.author_id, c.created_at FROM comments c JOIN item_comments ic ON ic.comment_id = c.id WHERE ic.item_id = ' . (int) $L['id']
		. ' ORDER BY c.id')->fetchAll();
	$check('RX-B its comment and each change a comment, oldest first, by who made it and when; the site\'s own thread reads them', array_map(static fn (array $r): string =>
		$r['created_at'] . ' ' . $r['author_id'] . ' ' . $r['body'], $C) === [
			'2010-03-01 12:00:00 ' . $A['olive'] . ' Changed the priority from "major" to "critical".',
			'2010-03-02 10:00:00 ' . $A['olive'] . ' Changed the status from "opened" to "fixed".',
			'2010-03-02 10:00:00 ' . $A['olive'] . ' Fixed in the new build.']
		&& count($thread['rows'] ?? $thread['comments'] ?? []) === 3, json_encode($C));

	$p4   = $pid['project:4'];
	$tr4  = array_map(static fn (array $r): string => $r['depth'] . ':' . $r['title'], $ctx->items()->tree($p4)['items']);
	$lv4  = $rxSite->query("SELECT name FROM project_levels WHERE account_id = {$A['id']} AND project_id = {$p4} ORDER BY depth")->fetchAll(PDO::FETCH_COLUMN);
	$S    = $T['Shelf is loose'] ?? [];
	$check('RX-B a ticket in a project with no milestones: "Tickets" at its first level (Task list), the ticket a Task; no milestone line for one that is gone',
		array_slice($tr4, -2) === ['0:Tickets', '1:Shelf is loose'] && array_slice($lv4, 0, 2) === ['Task list', 'Task'] && (int) ($S['level'] ?? 0) === 2
		&& !str_contains((string) ($S['notes'] ?? ''), 'Milestone') && (int) ($S['project_id'] ?? 0) === $p4
		&& str_contains((string) @file_get_contents($repDir . '/orphans.csv'), 'milestone 77'), json_encode([$tr4, $lv4, $S]));
	$check('RX-B a change on a ticket that is not there: not made, reported', str_contains((string) @file_get_contents($repDir . '/orphans.csv'), 'project_ticket_changes,3,')
		&& (int) $rxOne("SELECT COUNT(*) FROM comments WHERE account_id = ? AND body LIKE '%to \"closed\"%'", [$A['id']]) === 0);
	$tl = $rxSite->query('SELECT t.name, l.added_by_id, l.added_at FROM item_tags l JOIN tags t ON t.id = l.tag_id WHERE l.item_id = ' . (int) $L['id'])->fetchAll();
	$check('RX-B a tag on a ticket: on its item, by who put it on and when', array_map(static fn (array $r): string => $r['name'] . ' ' . $r['added_by_id'] . ' ' . $r['added_at'], $tl)
		=== ['login ' . $A['olive'] . ' 2010-03-01 10:00:00'], json_encode($tl));
	$n = $ctx->items()->reopen((int) $L['id']);
	$check('RX-B the site\'s own services work on a ticket: reopening it reopens it alone', $n === 1 && $rxOne('SELECT completed_at FROM items WHERE id = ?', [$L['id']]) === null
		&& $rxOne('SELECT completed_at FROM items WHERE id = ?', [$G['id']]) === null);

	// ------------------------------------------------------- C: the wiki
	$svc = $ctx->files();
	$top = $svc->place($p1, null);
	$wf  = null;

	foreach ($top['folders'] as $f)
		{
		if ($f['name'] === 'Wiki')
			{
			$wf = (int) $f['id'];
			}
		}

	$in = $wf === null ? ['files' => []] : $svc->place($p1, $wf);
	$check('RX-C project 1\'s "Wiki" folder at the top of its Files, read by the site, holds its pages as Markdown files, "home" beside "Home" named "home (2)"',
		$wf !== null && array_column($in['files'], 'name') === ['home (2).md', 'Home.md', 'How we work.md'], json_encode(array_column($in['files'], 'name')));
	$W = $rxSite->query("SELECT * FROM folders WHERE account_id = {$A['id']} AND project_id = {$p1} AND name = 'Wiki'")->fetch();
	$check('RX-C the "Wiki" folder: by the Owner on the project\'s made date, at depth 1', (int) $W['author_id'] === $A['owner'] && $W['created_at'] === '2010-01-04 09:00:00'
		&& (int) $W['depth'] === 1 && $W['parent_id'] === null);
	$H = $rxPage($A['id'], 'Wiki', 'Home.md', $p1);
	$check('RX-C a page with two revisions: two versions in order, each with its writer and date, ProjectPier\'s text byte for byte, the second current',
		count($H) === 2 && $H[1]['text'] === $rxWiki[1] && $H[2]['text'] === $rxWiki[2] && (int) $H[1]['uploaded_by_id'] === $A['olive']
		&& $H[1]['created_at'] === '2010-02-11 09:00:00' && (int) $H[2]['uploaded_by_id'] === $P[1] && $H[2]['created_at'] === '2010-02-12 09:00:00'
		&& $H[1]['uploaded_name'] === 'Home.md' && (int) $H[1]['author_id'] === $A['olive'] && $H[1]['made'] === '2010-02-11 09:00:00'
		&& (int) $rxOne('SELECT current_version_id FROM files WHERE id = ?', [$H[1]['file_id']]) === (int) $rxOne('SELECT id FROM file_versions WHERE file_id = ? AND number = 2', [$H[1]['file_id']]),
		json_encode(array_map(static fn (array $r): array => array_diff_key($r, ['storage_name' => 1]), $H)));
	$sent = static fn (\Bfm\Core\Files\FileSend $s): string => (string) file_get_contents($s->path);
	$check('RX-C the site sends a page\'s text: the current version, the first by its number', $sent($svc->download((int) $H[1]['file_id'])) === $rxWiki[2]
		&& $sent($svc->download((int) $H[1]['file_id'], 1)) === $rxWiki[1]);
	$H2 = $rxPage($A['id'], 'Wiki', 'home (2).md', $p1);
	$check('RX-C the second "home": its text, uploaded under its own name', count($H2) === 1 && $H2[1]['text'] === $rxWiki[5] && $H2[1]['uploaded_name'] === 'home (2).md'
		&& (int) $H2[1]['uploaded_by_id'] === $P[3]);
	$p3  = $pid['project:3'];
	$f3  = array_column($svc->place($p3, null)['folders'], 'name');
	$A3  = $rxPage($A['id'], 'Wiki (2)', 'Archive notes.md', $p3);
	$check('RX-C beside ProjectPier\'s own folder "wiki", the wiki\'s folder is "Wiki (2)" (one name once in a place); its page by its writer',
		$f3 === ['Archive', 'wiki', 'Wiki (2)'] && count($A3) === 1 && $A3[1]['text'] === $rxWiki[4] && (int) $A3[1]['uploaded_by_id'] === $P[5]
		&& $A3[1]['created_at'] === '2009-05-01 09:00:00', json_encode([$f3, $A3]));
	$refCsv = (string) @file_get_contents($repDir . '/refused.csv');
	$check('RX-C an empty page is refused as an empty upload is: not made, in refused.csv, its (empty) text kept in refused/', (int) $rxOne(
		"SELECT COUNT(*) FROM files WHERE account_id = ? AND name LIKE 'Empty page%'", [$A['id']]) === 0 && str_contains($refCsv, 'wiki_revisions,6,')
		&& str_contains($refCsv, 'refused/wiki-page-5-1-Empty page.md') && is_file($repDir . '/refused/wiki-page-5-1-Empty page.md')
		&& str_contains((string) @file_get_contents($repDir . '/left-out.csv'), 'wiki_pages,5,'), $refCsv);
	$check('RX-C only projects with wiki pages get a "Wiki" folder', (int) $rxOne("SELECT COUNT(*) FROM folders WHERE account_id = ? AND BINARY name IN ('Wiki', 'Wiki (2)')", [$A['id']]) === 2);

	// ------------------------------------------------------- D: links
	$D = $rxSite->query("SELECT * FROM discussions WHERE account_id = {$A['id']} AND title = 'Links'")->fetchAll();
	$K = $D[0] ?? [];
	$check('RX-D one "Links" discussion, in project 1 only: by the Owner on the project\'s made date, active when its last link was added, open', count($D) === 1
		&& (int) $K['project_id'] === $p1 && $K['created_at'] === '2010-01-04 09:00:00' && $K['last_activity_at'] === '2010-02-15 09:00:00'
		&& $K['comments_closed_at'] === null && (int) $rxOne('SELECT author_id FROM comments WHERE id = ?', [$K['opening_comment_id']]) === $A['owner']
		&& $rxOne('SELECT body FROM comments WHERE id = ?', [$K['opening_comment_id']]) === 'The links kept in ProjectPier, one comment each.', json_encode($D));
	$LC = $rxSite->query('SELECT c.body, c.author_id, c.created_at FROM comments c JOIN discussion_comments dc ON dc.comment_id = c.id WHERE dc.discussion_id = ' . (int) $K['id']
		. ' AND c.id <> ' . (int) $K['opening_comment_id'] . ' ORDER BY c.id')->fetchAll();
	$check('RX-D a comment a link, oldest first, by who added it and when: a web address as a link with its description; anything else as plain text',
		array_map(static fn (array $r): string => $r['created_at'] . ' ' . $r['author_id'] . ' ' . $r['body'], $LC) === [
			'2010-02-13 09:00:00 ' . $A['olive'] . " [Staging site](http://staging.acme.example/)\n\nWhere we test.",
			'2010-02-14 09:00:00 ' . $P[3] . ' [Style guide](http://acme.example/style)',
			'2010-02-15 09:00:00 ' . $A['olive'] . ' Click me: javascript:alert(1)'], json_encode($LC));
	$h1 = Markdown::toHtml((string) ($LC[0]['body'] ?? ''));
	$h3 = Markdown::toHtml((string) ($LC[2]['body'] ?? ''));
	$check('RX-D drawn by the site: the web address a link; the javascript: address never one', str_contains($h1, 'href="http://staging.acme.example/"')
		&& stripos($h3, 'href') === false && str_contains($h3, 'javascript:alert(1)'), $h1 . ' | ' . $h3);
	$list = $ctx->discussions()->list($p1);
	$check('RX-D the site\'s discussions list shows "Links" with its three comments', count(array_filter($list, static fn (array $d): bool => $d['title'] === 'Links'
		&& (int) $d['comments'] === 3)) === 1, json_encode($list));

	// ------------------------------------------- E: nothing sent; the log; the report
	$check('RX-E nothing sent and nothing new to read: no notifications, follows, seen marks or mail', (int) $rxOne('SELECT COUNT(*) FROM notifications WHERE account_id = ?', [$A['id']]) === 0
		&& (int) $rxOne('SELECT COUNT(*) FROM item_follows WHERE account_id = ?', [$A['id']]) === 0
		&& (int) $rxOne('SELECT COUNT(*) FROM discussion_follows WHERE account_id = ?', [$A['id']]) === 0
		&& (int) $rxOne('SELECT COUNT(*) FROM file_follows WHERE account_id = ?', [$A['id']]) === 0
		&& (int) $rxOne('SELECT COUNT(*) FROM item_seen WHERE account_id = ?', [$A['id']]) === 0
		&& (int) $rxOne('SELECT COUNT(*) FROM mail_queue WHERE account_id = ?', [$A['id']]) === 0);
	$acts = $rxSite->query("SELECT action, target_id, details FROM activity_log WHERE id > {$logFrom} AND account_id = {$A['id']} AND action = 'project.imported'")->fetchAll();
	$by   = [];

	foreach ($acts as $l)
		{
		$d = json_decode((string) $l['details'], true);
		$by[(int) $l['target_id']] = ($d['tickets'] ?? '-') . '/' . ($d['wiki_pages'] ?? '-') . '/' . ($d['links'] ?? '-');
		}

	$check('RX-E each project\'s log line counts its tickets, wiki pages and links', ($by[$p1] ?? '') === '3/3/3' && ($by[$pid['project:2']] ?? '') === '0/0/0'
		&& ($by[$p3] ?? '') === '0/1/0' && ($by[$p4] ?? '') === '1/0/0', json_encode($by));
	$lines = static fn (string $f): int => count(file($repDir . '/' . $f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
	$check('RX-E the rest only in the check\'s report: time records, reminders, forms, subscriptions (to a ticket too), companies, contacts and the log',
		$lines('time.csv') === 3 && $lines('reminders.csv') === 2 && $lines('forms.csv') === 2 && $lines('companies.csv') === 4 && $lines('contacts.csv') >= 2
		&& is_file($repDir . '/log.csv') && str_contains((string) @file_get_contents($repDir . '/subscriptions.csv'), 'ticket')
		&& (int) $rxOne('SELECT COUNT(*) FROM items WHERE account_id = ? AND title IN (\'Budget meeting\', \'Feedback\')', [$A['id']]) === 0);

	// --------------------------------------------------- F: ones that fail
	$src = $rxSource('pp_');
	$B   = $rxAccount('E1 plugins test, a ticket fails');
	$fB  = SiteFacts::read($rxSite, (string) $B['id'], $rxUrl);
	$tB  = new TenantContext();
	$tB->bind($B['id']);
	$plan = (new Planner($src, $fB, gmdate('Y-m-d H:i:s'), FileMaker::open($rxSite, $tB)))->build();
	$plan->things['ticketchange:2']['created_by'] = 'new:404';
	$res = (new Importer($rxSite, $tB, $plan, $fB, $src, FileMaker::open($rxSite, $tB)))->run();
	[$names, $rows] = $rxDisk($B['id']);
	$check('RX-F a ticket change that cannot be written fails its project, named with why; the project under it is not made; the others are',
		str_contains($res['failed']['project:1'] ?? '', 'no one here for new:404') && isset($res['failed']['project:2'])
		&& array_keys($res['projects']) === ['project:3', 'project:4'], json_encode($res['failed']));
	$check('RX-F ... nothing of project 1 is left: no ticket, wiki page, link or byte; project 4\'s ticket and project 3\'s wiki page are made',
		(int) $rxOne("SELECT COUNT(*) FROM items WHERE account_id = ? AND title IN ('Login broken', 'Add a search box', 'Owner-only ticket')", [$B['id']]) === 0
		&& (int) $rxOne("SELECT COUNT(*) FROM items WHERE account_id = ? AND title = 'Shelf is loose'", [$B['id']]) === 1
		&& (int) $rxOne("SELECT COUNT(*) FROM discussions WHERE account_id = ? AND title = 'Links'", [$B['id']]) === 0
		&& (int) $rxOne("SELECT COUNT(*) FROM files WHERE account_id = ? AND name LIKE '%.md'", [$B['id']]) === 1
		&& $rows === 2 && count($names) === 2, $rows . '/' . count($names));

	$Cw  = $rxAccount('E1 plugins test, a wiki version fails');
	$fC  = SiteFacts::read($rxSite, (string) $Cw['id'], $rxUrl);
	$tC  = new TenantContext();
	$tC->bind($Cw['id']);
	$plan = (new Planner($src, $fC, gmdate('Y-m-d H:i:s'), FileMaker::open($rxSite, $tC)))->build();
	$plan->things['wikirevision:4']['created_by'] = 'new:404';
	$res = (new Importer($rxSite, $tC, $plan, $fC, $src, FileMaker::open($rxSite, $tC)))->run();
	[$names, $rows] = $rxDisk($Cw['id']);
	// On disk: one stored file a version, and one more for logo.png's original beside its redrawn picture.
	$check('RX-F a wiki version that cannot be written fails its project (3): no folder, file or byte of it is left; the others are made',
		str_contains($res['failed']['project:3'] ?? '', 'no one here for new:404') && array_keys($res['projects']) === ['project:1', 'project:2', 'project:4']
		&& (int) $rxOne('SELECT COUNT(*) FROM folders f JOIN projects p ON p.id = f.project_id WHERE f.account_id = ? AND p.name = \'Old Archive\'', [$Cw['id']]) === 0
		&& (int) $rxOne("SELECT COUNT(*) FROM files WHERE account_id = ? AND name IN ('Archive notes.md', 'Home.txt')", [$Cw['id']]) === 0
		&& $rows === count($names) && $rows === (int) $rxOne('SELECT COUNT(*) FROM file_versions v JOIN files f ON f.id = v.file_id WHERE f.account_id = ?', [$Cw['id']]) + 1,
		json_encode($res['failed']) . ' ' . $rows . '/' . count($names));

	// ----------------------------------------------------- G: the old_ variant
	$O    = $rxAccount('E1 plugins test, old_');
	$iniO = $rxSettings('old_');
	[$code, $out]   = $rxRun(['--check', '--account=' . $O['id'], '--settings=' . $iniO]);
	[$code2, $out2] = $rxRun(['--import', '--account=' . $O['id'], '--settings=' . $iniO]);
	[$pidO, $PO]    = $rxIds($O['id']);
	$TO  = $rxTickets($O['id']);
	$HO  = $rxPage($O['id'], 'Wiki', 'Home.md', $pidO['project:1'] ?? 0);
	$LO  = $rxSite->query("SELECT c.body FROM discussions d JOIN discussion_comments dc ON dc.discussion_id = d.id JOIN comments c ON c.id = dc.comment_id"
		. " WHERE d.account_id = {$O['id']} AND d.title = 'Links' AND c.id <> d.opening_comment_id ORDER BY c.id")->fetchAll(PDO::FETCH_COLUMN);
	$check('RX-G the old_ variant: the same tickets with their notes, the same wiki text byte for byte, the same links', $code === 0 && $code2 === 0
		&& array_keys($TO) === array_keys($T) && ($TO['Login broken']['notes'] ?? '') === $L['notes'] && count($HO) === 2 && $HO[2]['text'] === $rxWiki[2]
		&& $LO === array_column($LC, 'body'), $out . "\n" . $out2);
	}
finally
	{
	foreach (array_reverse($rxAccounts) as $id)
		{
		$rxSite->prepare('DELETE FROM settings WHERE account_id = ?')->execute([$id]);
		bfm_selftest_purge($rxSite, $id);
		$e1DropBytes((int) $id);
		$rxSite->prepare('DELETE FROM accounts WHERE id = ?')->execute([$id]);
		}

	E1PpFixture::drop($pp, 'pp_');
	E1PpFixture::drop($pp, 'old_');

	foreach (['pp_', 'old_'] as $px)
		{
		if (is_file(sprintf($rxIni, $px)))
			{
			unlink(sprintf($rxIni, $px));
			}
		}

	foreach (is_dir($rxImports) ? (glob($rxImports . '/projectpier-*', GLOB_ONLYDIR) ?: []) : [] as $d)
		{
		if (!in_array($d, $rxHad, true))
			{
			$rxRm($d);
			}
		}
	}
