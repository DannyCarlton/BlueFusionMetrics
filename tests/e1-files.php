<?php
declare(strict_types=1);

/**
 * E1 self-test, section RF (E1-BUILDPLAN.md Part 6): ProjectPier's folders
 * and files, every revision a version, attachments and the tags on files
 * (Q11 A). Included by bin/e1-selftest.php, which supplies $check, $pp (a
 * PDO on the test database), $ppDatabase, $upload, $basePath and
 * $e1DropBytes.
 *
 *   RF-A  --check says which versions the site would refuse and keeps their
 *         content in the report's folder; --import says what it made
 *   RF-B  folders: in their places, 15 deep at most (the rest of a path in
 *         the name), one name once in a place, through the site's own Files
 *         pages
 *   RF-C  files and versions: every revision kept in order with its uploader
 *         and date; the bytes the site sends are ProjectPier's (SHA-256), a
 *         picture's original kept beside its redrawn copy; a refused kind,
 *         a revision of another kind, a file with no revision and one whose
 *         content is missing; a file whose comments were off, closed
 *   RF-D  comments on files; an attached file a line linking to it on its
 *         item and its discussion; the tags on files
 *   RF-E  nothing sent and nothing new to read; the log line counts them
 *   RF-F  a file that cannot be written fails its project: no row of it and
 *         no byte of it on disk is left; a refusal at the import (a plan
 *         that did not judge the files) fails it the same way; names are
 *         compared as the database compares them (SiteFacts::nameKey)
 *   RF-G  the old_ variant (files inside the database, one in four pieces
 *         stored out of order) gives the same files and bytes
 *
 * Makes throwaway accounts (slug selftest-e1rf-...) and removes them, their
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

require_once dirname(__DIR__) . '/tests/E1PpFixture.php';
require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';

$rfCfg  = bfm_config();
$rfDb   = (array) ($rfCfg['db'] ?? []);
$rfUrl  = (string) ($rfCfg['app']['url'] ?? 'http://localhost');
$rfHost = strtolower((string) parse_url($rfUrl, PHP_URL_HOST));
$rfSite = new PDO('mysql:host=' . ($rfDb['host'] ?? '127.0.0.1') . ';port=' . (int) ($rfDb['port'] ?? 3306) . ';dbname=' . ($rfDb['database'] ?? '') . ';charset=utf8mb4',
	(string) ($rfDb['username'] ?? ''), (string) ($rfDb['password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$rfSite->exec("SET time_zone = '+00:00'");

$rfStore    = FilesConfig::fromConfig($rfCfg, $basePath)->storage;
$rfImports  = $basePath . '/storage/imports';
$rfHad      = is_dir($rfImports) ? (glob($rfImports . '/projectpier-*', GLOB_ONLYDIR) ?: []) : [];
$rfAccounts = [];
$rfIni      = $upload . '-rf-%s.ini';
$rfBytes    = E1PpFixture::fileContents();

$rfRm = static function (string $dir) use (&$rfRm): void
	{
	foreach (scandir($dir) ?: [] as $f)
		{
		if ($f !== '.' && $f !== '..')
			{
			is_dir($dir . '/' . $f) ? $rfRm($dir . '/' . $f) : unlink($dir . '/' . $f);
			}
		}

	rmdir($dir);
	};

// A throwaway account with an Owner, anna@<host> and Olive (matched by email), as the sections before.
$rfAccount = static function (string $name) use ($rfSite, $rfHost, &$rfAccounts): array
	{
	$slug = 'selftest-e1rf-' . bin2hex(random_bytes(3));
	$rfSite->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')->execute(['n' => $name, 's' => $slug, 'z' => 'America/Chicago']);
	$id           = (int) $rfSite->lastInsertId();
	$rfAccounts[] = $id;
	$roles        = bfm_selftest_seed($rfSite, $id);
	$add          = static function (string $login, string $display, ?string $contact, bool $owner) use ($rfSite, $id, $roles): int
		{
		$rfSite->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, contact_email, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :c, :lim, :o, 1, NOW())')->execute(['a' => $id, 'l' => $login, 'd' => $display,
			'h' => PasswordHasher::hash('a long test password for e1'), 'c' => $contact, 'lim' => $roles['full'], 'o' => $owner ? 1 : 0]);

		return (int) $rfSite->lastInsertId();
		};

	return ['id' => $id, 'slug' => $slug, 'roles' => $roles, 'owner' => $add('owner@' . $rfHost, 'Test Owner', 'owner@' . $rfHost, true),
		'anna' => $add('anna@' . $rfHost, 'Anna Here', null, false), 'olive' => $add('olive.here@' . $rfHost, 'Olive Here', 'olive@pp.example', false)];
	};

$rfRun = static function (array $args) use ($basePath): array
	{
	$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($basePath . '/bin/projectpier-import.php');

	foreach ($args as $a)
		{
		$cmd .= ' ' . escapeshellarg($a);
		}

	exec($cmd . ' 2>&1', $out, $code);

	return [$code, implode("\n", $out)];
	};

$rfSettings = static function (string $px) use ($rfDb, $ppDatabase, $upload, $rfIni): string
	{
	$f = sprintf($rfIni, $px);
	file_put_contents($f, 'host = ' . ($rfDb['host'] ?? '127.0.0.1') . "\nport = " . (int) ($rfDb['port'] ?? 3306) . "\ndatabase = {$ppDatabase}\nuser = "
		. ($rfDb['username'] ?? '') . "\npassword = \"" . ($rfDb['password'] ?? '') . "\"\nprefix = {$px}\n" . ($px === 'pp_' ? "upload = {$upload}\n" : ''));

	return $f;
	};

$rfSource = static function (string $px) use ($rfDb, $ppDatabase, $upload): Source
	{
	return Source::open(['host' => (string) ($rfDb['host'] ?? '127.0.0.1'), 'port' => (int) ($rfDb['port'] ?? 3306), 'database' => $ppDatabase,
		'user' => (string) ($rfDb['username'] ?? ''), 'password' => (string) ($rfDb['password'] ?? ''), 'prefix' => $px, 'upload' => $px === 'pp_' ? $upload : null]);
	};

$rfOne = static function (string $sql, array $args = []) use ($rfSite): mixed
	{
	$st = $rfSite->prepare($sql);
	$st->execute($args);

	return $st->fetchColumn();
	};

// Imported project ids by plan key, and imported people by ProjectPier id.
$rfIds = static function (int $a) use ($rfSite): array
	{
	$pid = [];
	$who = [];

	foreach ($rfSite->query("SELECT setting_key, setting_value FROM settings WHERE account_id = {$a} AND setting_key LIKE 'import.projectpier.%'")->fetchAll() as $s)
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

// Each file of an account by "<project id>/<folder path>/<name>": its row and its versions (number => row with both stored files' facts).
$rfFiles = static function (int $a) use ($rfSite): array
	{
	$paths = [];

	foreach ($rfSite->query("SELECT id, parent_id, name FROM folders WHERE account_id = {$a} ORDER BY depth")->fetchAll() as $f)
		{
		$paths[(int) $f['id']] = ($f['parent_id'] === null ? '' : $paths[(int) $f['parent_id']] . '/') . $f['name'];
		}

	$out = [];

	foreach ($rfSite->query("SELECT * FROM files WHERE account_id = {$a} ORDER BY id")->fetchAll() as $f)
		{
		$f['versions'] = [];

		foreach ($rfSite->query('SELECT v.*, m.sha256 AS m_sha, m.size AS m_size, m.storage_name AS m_name, o.sha256 AS o_sha, o.storage_name AS o_name'
			. ' FROM file_versions v JOIN stored_files m ON m.id = v.stored_file_id LEFT JOIN stored_files o ON o.id = v.original_stored_file_id'
			. ' WHERE v.file_id = ' . (int) $f['id'] . ' ORDER BY v.number')->fetchAll() as $v)
			{
			$f['versions'][(int) $v['number']] = $v;
			}

		$out[$f['project_id'] . '/' . ($f['folder_id'] === null ? '' : $paths[(int) $f['folder_id']]) . '/' . $f['name']] = $f;
		}

	ksort($out);

	return $out;
	};

// Stored files on disk for an account (names), and how many stored_files rows it has.
$rfDisk = static function (int $a) use ($rfStore, $rfOne): array
	{
	$names = [];
	$dir   = $rfStore . DIRECTORY_SEPARATOR . $a;

	if (is_dir($dir))
		{
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f)
			{
			$names[] = $f->getFilename();
			}
		}

	sort($names);

	return [$names, (int) $rfOne('SELECT COUNT(*) FROM stored_files WHERE account_id = ?', [$a])];
	};

try
	{
	foreach (E1PpFixture::variants() as $px => $v)
		{
		E1PpFixture::build($pp, $px, $v['storage'] === 'fs' ? $upload : null);
		}

	// -------------------------------------- A: the run, what it says, refusals
	$A   = $rfAccount('E1 files test');
	$ini = $rfSettings('pp_');
	$acc = '--account=' . $A['id'];

	$logFrom = (int) $rfOne('SELECT COALESCE(MAX(id), 0) FROM activity_log');
	[$code, $out]   = $rfRun(['--check', $acc, '--settings=' . $ini]);
	[$code2, $out2] = $rfRun(['--import', $acc, '--settings=' . $ini]);
	$check('RF-A --check counts the files and the versions the site would refuse; --import says what it made', $code === 0 && $code2 === 0
		&& str_contains($out, '23 folders, 10 files (12 versions)') && str_contains($out, 'File versions this site would refuse: 3')
		&& str_contains($out2, 'Projects: 4 of 4 made') && str_contains($out2, 'Files: 10 in 23 folders (4 wiki pages), with 12 versions and 1 comment on them; 2 attachment lines.'),
		$out . "\n" . $out2);

	$repDir = preg_match('~The report: (.+)/report\.md~', $out, $m) === 1 ? $m[1] : '';
	$refCsv = $repDir === '' ? '' : (string) @file_get_contents($repDir . '/refused.csv');
	$check('RF-A the check\'s refused.csv names each refused version and why; the report lists it under "Needs a look"', substr_count($refCsv, "\n") === 4
		&& str_contains($refCsv, 'script.php') && str_contains($refCsv, '.php') && str_contains($refCsv, 'Home.txt') && str_contains($refCsv, 'refused/8-2-Home.txt')
		&& str_contains((string) @file_get_contents($repDir . '/report.md'), 'file versions this site would refuse'), $refCsv);
	// E1 Part 9b (the report read by hand): counts agree with their words.
	$rfMd = $repDir === '' ? '' : (string) @file_get_contents($repDir . '/report.md');
	$rfIm = (string) @file_get_contents(preg_match('~What was done: (.+)/import\.md~', $out2, $m) === 1 ? $m[1] . '/import.md' : '/nonexistent');
	$check('RF-A the report and the record say a count with its own word ("3 file versions this site would refuse", "1 comment on them")',
		str_contains($rfMd, '- 3 file versions this site would refuse (their content kept in refused/): refused.csv.') && !str_contains($rfMd, 'rows file versions')
		&& str_contains($rfIm, 'and 1 comment on them;') && !str_contains($rfIm . $out2, '1 comments')
		&& \Bfm\Core\Import\ProjectPier\ImportRecord::n(1, 'value was', 'values were') === '1 value was'
		&& \Bfm\Core\Import\ProjectPier\ImportRecord::n(0, 'row', 'rows') === '0 rows', $rfIm);
	$check('RF-A ... and keeps each one\'s content, byte for byte, in the report\'s folder (refused/)', $repDir !== ''
		&& @file_get_contents($repDir . '/refused/7-1-script.php') === $rfBytes[sha1('rev7')] && @file_get_contents($repDir . '/refused/8-2-Home.txt') === $rfBytes[sha1('rev10')]
		&& @file_get_contents($repDir . '/refused/wiki-page-5-1-Empty page.md') === '');
	$impDir = preg_match('~What was done: (.+)/import\.md~', $out2, $m) === 1 ? $m[1] : '';
	$made   = $impDir === '' ? '' : (string) @file_get_contents($impDir . '/made.csv');
	$check('RF-A the import\'s record lists folders, files, versions and the attachment lines', str_contains($made, 'file version 2') && str_contains($made, 'DOCS (2)')
		&& str_contains($made, 'attachment line on message: Kickoff') && str_contains($made, 'closed (comments were off in ProjectPier)')
		&& str_contains((string) @file_get_contents($impDir . '/import.md'), '- Files: 10 in 23 folders, with 12 versions'), $made);

	[$pid, $P] = $rfIds($A['id']);
	$P[2]      = $A['olive'];
	$ctx       = ToolContext::open($basePath, 'e1-selftest', $A['slug']);
	$svc       = $ctx->files();

	// ----------------------------------------------------------- B: folders
	$top = $svc->place($pid['project:1'], null);
	$check('RF-B the top of project 1\'s Files, read by the site: its folders, one name once (DOCS second), the wiki\'s (Part 7), and logo.png', array_column($top['folders'], 'name')
		=== ['Docs', 'DOCS (2)', 'Level 1', 'Wiki'] && array_column($top['files'], 'name') === ['logo.png'], json_encode([array_column($top['folders'], 'name'), array_column($top['files'], 'name')]));

	$at    = null;
	$trail = [];

	foreach ($top['folders'] as $f)
		{
		if ($f['name'] === 'Level 1')
			{
			$at = (int) $f['id'];
			}
		}

	for ($d = 2; $d <= 14 && $at !== null; $d++)
		{
		$here    = $svc->place($pid['project:1'], $at);
		$trail[] = count($here['folders']);
		$at      = null;

		foreach ($here['folders'] as $f)
			{
			if ($f['name'] === 'Level ' . $d)
				{
				$at = (int) $f['id'];
				}
			}
		}

	$bottom = $at === null ? null : $svc->place($pid['project:1'], $at);
	$check('RF-B Level 1 to 14 one inside the next; inside Level 14, at depth 15: Level 15 and the deeper two with the rest of their paths in their names',
		$bottom !== null && array_column($bottom['folders'], 'name') === ['Level 15', 'Level 15 / Level 16', 'Level 15 / Level 16 / Level 17']
		&& $trail === array_fill(0, 13, 1) && (int) $bottom['folder']['depth'] === 14, json_encode($bottom['folders'] ?? null));
	$deepest = null;

	foreach ($bottom['folders'] ?? [] as $f)
		{
		if ($f['name'] === 'Level 15 / Level 16 / Level 17')
			{
			$deepest = $svc->place($pid['project:1'], (int) $f['id']);
			}
		}

	$check('RF-B deep.txt in the deepest, which is 15 deep and holds no folder (the site\'s limit)', $deepest !== null && array_column($deepest['files'], 'name') === ['deep.txt']
		&& (int) $deepest['folder']['depth'] === 15 && $deepest['folders'] === [] && $deepest['can']['addFolder'] === false);
	$check('RF-B every folder: its path its parent\'s and its own id, one below its parent, by the Owner on its project\'s made date, not changed', (int) $rfOne(
		'SELECT COUNT(*) FROM folders f LEFT JOIN folders p ON p.id = f.parent_id JOIN projects pr ON pr.id = f.project_id WHERE f.account_id = ?'
		. ' AND (f.path <> CONCAT(IFNULL(p.path, \'/\'), f.id, \'/\') OR f.depth <> IFNULL(p.depth, 0) + 1 OR f.depth > 15 OR f.author_id <> ? OR f.created_at <> pr.created_at'
		. ' OR f.updated_at IS NOT NULL OR (p.id IS NOT NULL AND p.project_id <> f.project_id))', [$A['id'], $A['owner']]) === 0
		&& (int) $rfOne('SELECT COUNT(*) FROM folders WHERE account_id = ?', [$A['id']]) === 23);

	// ---------------------------------------------------- C: files, versions
	$F    = $rfFiles($A['id']);
	$p1   = $pid['project:1'];
	$spec = $F[$p1 . '/Docs/spec.txt'] ?? [];
	$check('RF-C ten files (four of them wiki pages, Part 7), each in its place; none of the refused kind, with no revision or with its content missing', array_keys($F) === [
		$p1 . '//logo.png', $p1 . '/Docs/Spec (2).txt', $p1 . '/Docs/salaries.csv', $p1 . '/Docs/spec.txt',
		$p1 . '/Level 1/Level 2/Level 3/Level 4/Level 5/Level 6/Level 7/Level 8/Level 9/Level 10/Level 11/Level 12/Level 13/Level 14/Level 15 / Level 16 / Level 17/deep.txt',
		$p1 . '/Wiki/Home.md', $p1 . '/Wiki/How we work.md', $p1 . '/Wiki/home (2).md',
		$pid['project:3'] . '/Archive/Home.txt', $pid['project:3'] . '/Wiki (2)/Archive notes.md'], json_encode(array_keys($F)));
	$check('RF-C spec.txt: made when and by whom ProjectPier says, both revisions in order with their uploaders and dates, the second current', $spec !== []
		&& $spec['created_at'] === '2010-02-01 09:00:00' && (int) $spec['author_id'] === $P[2] && count($spec['versions']) === 2
		&& $spec['versions'][1]['created_at'] === '2010-02-01 10:00:00' && (int) $spec['versions'][1]['uploaded_by_id'] === $P[2]
		&& $spec['versions'][2]['created_at'] === '2010-02-08 11:30:00' && (int) $spec['versions'][2]['uploaded_by_id'] === $P[1]
		&& (int) $spec['current_version_id'] === (int) $spec['versions'][2]['id'] && $spec['updated_at'] === null && $spec['written_by_id'] === null);

	$sent = static function (\Bfm\Core\Files\FileSend $s): string
		{
		return (string) file_get_contents($s->path);
		};
	$check('RF-C the site sends ProjectPier\'s bytes: the current version, the first by its number', $sent($svc->download((int) $spec['id'])) === $rfBytes[sha1('rev2')]
		&& $sent($svc->download((int) $spec['id'], 1)) === $rfBytes[sha1('rev1')]);
	$want = [];

	foreach ([1, 2, 3, 4, 5, 8, 9] as $rid)
		{
		$want[] = hash('sha256', (string) $rfBytes[sha1('rev' . $rid)], true);
		}

	foreach ([1, 2, 3, 4, 5] as $rid)
		{
		$want[] = hash('sha256', E1PpFixture::wikiContents()[$rid], true);
		}

	$have = [];

	foreach ($F as $f)
		{
		foreach ($f['versions'] as $v)
			{
			$have[] = (string) ($v['o_sha'] ?? $v['m_sha']);
			}
		}

	sort($want);
	sort($have);
	$check('RF-C every version\'s stored bytes have ProjectPier\'s SHA-256 (the original\'s, beside a redrawn picture): twelve versions, five of them wiki revisions',
		$want === $have, count($have) . '');
	$logo = $F[$p1 . '//logo.png'] ?? [];
	$check('RF-C logo.png at the top of Files: a picture redrawn as any upload, its original kept and sent as ProjectPier had it', isset($logo['versions'][1])
		&& $logo['versions'][1]['o_name'] !== null && (int) $logo['versions'][1]['width'] === 2 && $sent($svc->download((int) $logo['id'], null, true)) === $rfBytes[sha1('rev3')]);
	[$names, $rows] = $rfDisk($A['id']);
	$check('RF-C the stored bytes are on disk under the account: one file for each stored_files row, each a version\'s', count($names) === $rows && $rows >= 8
		&& (int) $rfOne('SELECT COUNT(*) FROM stored_files s WHERE s.account_id = ? AND NOT EXISTS (SELECT 1 FROM file_versions v WHERE s.id IN (v.stored_file_id,'
		. ' v.original_stored_file_id, v.thumb_stored_file_id))', [$A['id']]) === 0, count($names) . '/' . $rows);
	$home = $F[$pid['project:3'] . '/Archive/Home.txt'] ?? [];
	$check('RF-C Home.txt keeps its first revision; the second, a picture under a .txt name, was refused (the site keeps a file\'s versions of its kind)',
		count($home['versions'] ?? []) === 1 && $sent($svc->download((int) $home['id'])) === $rfBytes[sha1('rev8')] && (int) $home['author_id'] === $P[2]);
	$twin = $F[$p1 . '/Docs/Spec (2).txt'] ?? [];
	$check('RF-C "Spec.txt" beside "spec.txt" is "Spec (2).txt" (one name once in a place), uploaded as Spec.txt; its comments were off: closed at its last activity, by the Owner',
		($twin['versions'][1]['uploaded_name'] ?? '') === 'Spec.txt' && $twin['comments_closed_at'] === '2010-02-07 09:00:00' && (int) $twin['comments_closed_by_id'] === $A['owner']
		&& $spec['comments_closed_at'] === null);
	$vs = $svc->versions((int) $spec['id']);
	$check('RF-C the site\'s own versions list reads them, newest first', array_column($vs['list'], 'number') === [2, 1] && $vs['list'][0]['current'] === true
		&& $vs['list'][1]['uploadedById'] === $P[2] && $vs['list'][1]['createdAt'] === '2010-02-01 10:00:00' && $vs['list'][0]['uploadedById'] === $P[1], json_encode($vs['list']));

	// ------------------------------------- D: comments, attachments, tags
	$thread = $ctx->comments()->thread('file', (int) $spec['id']);
	$rows   = $thread['rows'] ?? $thread['comments'] ?? [];
	$check('RF-D the comment on spec.txt: on its file, by its writer, on its date, read by the site\'s own thread', count($rows) === 1
		&& $rfOne('SELECT CONCAT(c.author_id, "|", c.created_at, "|", c.body, "|", c.kind) FROM file_comments fc JOIN comments c ON c.id = fc.comment_id WHERE fc.file_id = ?', [$spec['id']])
		=== $P[3] . '|2010-02-09 10:00:00|Second draft is better.|file', json_encode($thread));
	$wire = (string) $rfOne('SELECT notes FROM items WHERE account_id = ? AND project_id = ? AND title = \'Wireframes\'', [$A['id'], $p1]);
	$check('RF-D the task a file was attached to ends with a line linking to it (logo.png, at the top of Files)', $wire
		=== "Attached in ProjectPier:\n\n- [logo.png](" . rtrim($rfUrl, '/') . '/projects/' . $p1 . '/files/' . $logo['id'] . ')', $wire);
	$kick = (string) $rfOne('SELECT c.body FROM discussions d JOIN comments c ON c.id = d.opening_comment_id WHERE d.account_id = ? AND d.title = \'Kickoff\'', [$A['id']]);
	$check('RF-D the message a file was attached to: its opening post ends with the line, naming the folder', str_ends_with($kick,
		"\n\nAttached in ProjectPier:\n\n- [spec.txt](" . rtrim($rfUrl, '/') . '/projects/' . $p1 . '/files/' . $spec['id'] . '), in Docs'), $kick);
	$check('RF-D an attachment on a kind of thing the importer does not know is left out (the check said so)', str_contains($made, 'attachment line on task: Wireframes')
		&& !str_contains($made, 'Widgets'));
	$ftags = $rfSite->query('SELECT f.name AS file, t.name, l.added_by_id, l.added_at, l.project_id FROM file_tags l JOIN tags t ON t.id = l.tag_id JOIN files f ON f.id = l.file_id'
		. ' WHERE l.account_id = ' . $A['id'] . ' ORDER BY t.name')->fetchAll();
	$check('RF-D tags on files: "docs" by its writer on its date, and "Important" (ProjectPier\'s mark) by the file\'s maker on its made date', array_map(static fn (array $r): string =>
		$r['file'] . ':' . $r['name'] . ':' . $r['added_by_id'] . ':' . $r['added_at'], $ftags) === ['spec.txt:docs:' . $P[2] . ':2010-02-10 09:00:00',
		'spec.txt:Important:' . $P[2] . ':2010-02-01 09:00:00'] && (int) $ftags[0]['project_id'] === $p1, json_encode($ftags));

	// ----------------------------------------------------- E: nothing sent
	$check('RF-E nothing sent and nothing new to read: no file seen marks, follows, notifications or mail', (int) $rfOne('SELECT COUNT(*) FROM file_seen WHERE account_id = ?', [$A['id']]) === 0
		&& (int) $rfOne('SELECT COUNT(*) FROM file_follows WHERE account_id = ?', [$A['id']]) === 0
		&& (int) $rfOne('SELECT COUNT(*) FROM notifications WHERE account_id = ?', [$A['id']]) === 0
		&& (int) $rfOne('SELECT COUNT(*) FROM mail_queue WHERE account_id = ?', [$A['id']]) === 0
		&& (int) $rfOne('SELECT COUNT(*) FROM file_links WHERE account_id = ?', [$A['id']]) === 0);
	$acts = $rfSite->query("SELECT action, details FROM activity_log WHERE id > {$logFrom} AND account_id = {$A['id']}")->fetchAll();
	$check('RF-E the log holds only the import\'s lines; project 1\'s counts 20 folders, 8 files (3 wiki pages) and 10 versions', count(array_filter($acts, static fn (array $l): bool =>
		!in_array($l['action'], ['user.created', 'project.imported'], true))) === 0
		&& count(array_filter($acts, static fn (array $l): bool => $l['action'] === 'project.imported' && str_contains((string) $l['details'], '"folders":20')
		&& str_contains((string) $l['details'], '"files":8') && str_contains((string) $l['details'], '"versions":10')
		&& str_contains((string) $l['details'], '"wiki_pages":3'))) === 1, json_encode(array_column($acts, 'details')));

	// ------------------------------------------------- F: one that fails
	$B     = $rfAccount('E1 files test, failing');
	$src   = $rfSource('pp_');
	$facts = SiteFacts::read($rfSite, (string) $B['id'], $rfUrl);
	// E2 decisions 7 A (12-10): names are compared by the database, not intl's Collator.
	$check('RF-F the import compares names as the database does (no intl needed): Résumé, resume and a split accent are one name, Resumes another',
		$facts->nameKey("R\u{00E9}sum\u{00E9}.pdf") === $facts->nameKey('resume.PDF') && $facts->nameKey("Re\u{0301}sume\u{0301}.pdf") === $facts->nameKey('RESUME.pdf')
		&& $facts->nameKey('Resumes.pdf') !== $facts->nameKey('resume.pdf') && str_starts_with($facts->nameKey('x'), 'w:'), $facts->nameKey('x'));
	$tenB  = new TenantContext();
	$tenB->bind($B['id']);
	$plan  = (new Planner($src, $facts, gmdate('Y-m-d H:i:s'), FileMaker::open($rfSite, $tenB)))->build();
	$plan->things['revision:2']['created_by'] = 'new:404';
	$res = (new Importer($rfSite, $tenB, $plan, $facts, $src, FileMaker::open($rfSite, $tenB)))->run();
	[$names, $rows] = $rfDisk($B['id']);
	$check('RF-F a version that cannot be written fails its project, named with why; the project under it is not made', str_contains($res['failed']['project:1'] ?? '', 'no one here for new:404')
		&& isset($res['failed']['project:2']) && array_keys($res['projects']) === ['project:3', 'project:4'], json_encode($res['failed']));
	// Project 3 holds Archive, its "wiki" and the "Wiki (2)" made for its wiki page: two files, each one version.
	$check('RF-F ... nothing of it is left: no folder, file, version, comment or tag of project 1, and on disk only project 3\'s two files',
		(int) $rfOne('SELECT COUNT(*) FROM folders WHERE account_id = ?', [$B['id']]) === 3 && (int) $rfOne('SELECT COUNT(*) FROM files WHERE account_id = ?', [$B['id']]) === 2
		&& (int) $rfOne('SELECT COUNT(*) FROM file_versions WHERE account_id = ?', [$B['id']]) === 2 && (int) $rfOne('SELECT COUNT(*) FROM file_tags WHERE account_id = ?', [$B['id']]) === 0
		&& (int) $rfOne("SELECT COUNT(*) FROM comments WHERE account_id = ? AND kind = 'file'", [$B['id']]) === 0 && $rows === 2 && count($names) === 2, $rows . '/' . count($names));

	$C     = $rfAccount('E1 files test, unjudged plan');
	$factsC = SiteFacts::read($rfSite, (string) $C['id'], $rfUrl);
	$tenC  = new TenantContext();
	$tenC->bind($C['id']);
	$planC = (new Planner($src, $factsC, gmdate('Y-m-d H:i:s')))->build();
	$resC  = (new Importer($rfSite, $tenC, $planC, $factsC, $src, FileMaker::open($rfSite, $tenC)))->run();
	[$namesC, $rowsC] = $rfDisk($C['id']);
	$check('RF-F a plan that did not judge the files: the refusal at the import fails the project, saying to run --check again; its bytes are gone too',
		str_contains($resC['failed']['project:1'] ?? '', 'this site refused Empty page.md (version 1)') && str_contains($resC['failed']['project:1'] ?? '', 'Run --check again')
		&& str_contains($resC['failed']['project:3'] ?? '', 'this site refused Home.txt (version 2)') && $rowsC === 0 && $namesC === [], json_encode($resC['failed']));

	// ----------------------------------------------------- G: the old_ variant
	$O    = $rfAccount('E1 files test, old_');
	$iniO = $rfSettings('old_');
	[$code, $out]   = $rfRun(['--check', '--account=' . $O['id'], '--settings=' . $iniO]);
	[$code2, $out2] = $rfRun(['--import', '--account=' . $O['id'], '--settings=' . $iniO]);
	[$pidO]         = $rfIds($O['id']);
	$FO   = $rfFiles($O['id']);
	$same = static function (array $files, array $ids): array
		{
		$out = [];

		foreach ($files as $k => $f)
			{
			$k = str_replace([$ids['project:1'] . '/', $ids['project:3'] . '/'], ['P1/', 'P3/'], $k);

			foreach ($f['versions'] as $n => $v)
				{
				$out[$k][$n] = bin2hex((string) ($v['o_sha'] ?? $v['m_sha'])) . ' ' . $v['created_at'];
				}
			}

		return $out;
		};
	$check('RF-G the old_ variant: the same files, versions and bytes (spec.txt\'s first revision put together from its four pieces in order)', $code === 0 && $code2 === 0
		&& $same($FO, $pidO) === $same($F, $pid) && str_contains($out2, 'Files: 10 in 23 folders (4 wiki pages), with 12 versions'), $out . "\n" . $out2);
	}
finally
	{
	foreach (array_reverse($rfAccounts) as $id)
		{
		$rfSite->prepare('DELETE FROM settings WHERE account_id = ?')->execute([$id]);
		bfm_selftest_purge($rfSite, $id);
		$e1DropBytes((int) $id);
		$rfSite->prepare('DELETE FROM accounts WHERE id = ?')->execute([$id]);
		}

	E1PpFixture::drop($pp, 'pp_');
	E1PpFixture::drop($pp, 'old_');

	foreach (['pp_', 'old_'] as $px)
		{
		if (is_file(sprintf($rfIni, $px)))
			{
			unlink(sprintf($rfIni, $px));
			}
		}

	foreach (is_dir($rfImports) ? (glob($rfImports . '/projectpier-*', GLOB_ONLYDIR) ?: []) : [] as $d)
		{
		if (!in_array($d, $rfHad, true))
			{
			$rfRm($d);
			}
		}
	}
