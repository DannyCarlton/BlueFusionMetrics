<?php
declare(strict_types=1);

/**
 * E1 self-test, section RM (Danny 2026-12-07, E1-DECISIONS-TO-CHECK.md item
 * 1 A): --me=<ProjectPier login>, the ProjectPier user who is the person
 * running the import. Included by bin/e1-selftest.php (part 3), which
 * supplies $check, $pp, $ppDatabase, $upload, $basePath and $e1DropBytes.
 *
 *   RM-A  --me with no login is a usage error; a login no ProjectPier user
 *         has stops the import, naming the logins there are; letter case
 *         aside, one match is found
 *   RM-B  --check without --me says no one is you, and how to be; with
 *         --me, says who, in its output, report.md, people.csv and
 *         check.json
 *   RM-C  an import must name the same --me as its check (with, without,
 *         another): each refused, nothing written
 *   RM-D  --import --me=danny: no person made for danny; the Owner takes
 *         danny's memberships with danny's roles, the projects danny made
 *         and finished, and danny's comments; the rest as without --me
 *
 * Makes a throwaway account (slug selftest-e1rm-...) and removes it, and the
 * report folders it made, at the end.
 */

use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Cli\ToolContext;
use Bfm\Core\Import\ProjectPier\SiteFacts;

require_once dirname(__DIR__) . '/tests/E1PpFixture.php';
require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';

$rmCfg  = bfm_config();
$rmDb   = (array) ($rmCfg['db'] ?? []);
$rmHost = strtolower((string) parse_url((string) ($rmCfg['app']['url'] ?? 'http://localhost'), PHP_URL_HOST));
$rmSite = new PDO('mysql:host=' . ($rmDb['host'] ?? '127.0.0.1') . ';port=' . (int) ($rmDb['port'] ?? 3306) . ';dbname=' . ($rmDb['database'] ?? '') . ';charset=utf8mb4',
	(string) ($rmDb['username'] ?? ''), (string) ($rmDb['password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$rmSite->exec("SET time_zone = '+00:00'");

$rmImports = $basePath . '/storage/imports';
$rmHad     = is_dir($rmImports) ? (glob($rmImports . '/projectpier-*', GLOB_ONLYDIR) ?: []) : [];
$rmIni     = $upload . '-rm.ini';
$rmAcct    = null;

$rmRm = static function (string $dir) use (&$rmRm): void
	{
	foreach (scandir($dir) ?: [] as $f)
		{
		if ($f !== '.' && $f !== '..')
			{
			is_dir($dir . '/' . $f) ? $rmRm($dir . '/' . $f) : unlink($dir . '/' . $f);
			}
		}

	rmdir($dir);
	};

$rmRun = static function (array $args) use ($basePath): array
	{
	$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($basePath . '/bin/projectpier-import.php');

	foreach ($args as $a)
		{
		$cmd .= ' ' . escapeshellarg($a);
		}

	exec($cmd . ' 2>&1', $out, $code);

	return [$code, implode("\n", $out)];
	};

$rmOne = static function (string $sql, array $args = []) use ($rmSite): mixed
	{
	$st = $rmSite->prepare($sql);
	$st->execute($args);

	return $st->fetchColumn();
	};

// What the account holds, to show a refused run wrote nothing.
$rmHolds = static function (int $a) use ($rmOne): string
	{
	$out = [];

	foreach (['users', 'projects', 'project_users', 'settings', 'activity_log', 'comments'] as $t)
		{
		$out[] = $t . '=' . $rmOne('SELECT COUNT(*) FROM `' . $t . '` WHERE account_id = ?', [$a]);
		}

	return implode(' ', $out);
	};

try
	{
	E1PpFixture::build($pp, 'pp_', $upload);
	file_put_contents($rmIni, 'host = ' . ($rmDb['host'] ?? '127.0.0.1') . "\nport = " . (int) ($rmDb['port'] ?? 3306) . "\ndatabase = {$ppDatabase}\nuser = "
		. ($rmDb['username'] ?? '') . "\npassword = \"" . ($rmDb['password'] ?? '') . "\"\nprefix = pp_\nupload = {$upload}\n");

	// A throwaway account whose Owner no ProjectPier address matches.
	$slug = 'selftest-e1rm-' . bin2hex(random_bytes(3));
	$rmSite->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')->execute(['n' => 'E1 --me test', 's' => $slug, 'z' => 'America/Chicago']);
	$rmAcct = (int) $rmSite->lastInsertId();
	$rmRoles = bfm_selftest_seed($rmSite, $rmAcct);
	$rmSite->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, contact_email, limit_id, is_owner, is_active, created_at)'
		. ' VALUES (:a, :l, :d, :h, :c, :lim, 1, 1, NOW())')->execute(['a' => $rmAcct, 'l' => 'me.owner@' . $rmHost, 'd' => 'Me Owner',
		'h' => PasswordHasher::hash('a long test password for e1 me'), 'c' => 'me.owner@' . $rmHost, 'lim' => $rmRoles['full']]);
	$owner = (int) $rmSite->lastInsertId();
	$acc   = '--account=' . $rmAcct;
	$ini   = '--settings=' . $rmIni;

	// --------------------------------------------------------- A: the option
	[$code, $out] = $rmRun(['--check', $acc, '--me=', $ini]);
	$check('RM-A --me with no login is a usage error (exit 2)', $code === 2 && str_contains($out, '--me needs a ProjectPier login'), $code . ': ' . $out);

	[$code, $out] = $rmRun(['--check', $acc, '--me=nobody', $ini]);
	$check('RM-A a login no ProjectPier user has stops the import, naming the logins there are', $code === 1
		&& str_contains($out, 'STOPS THE IMPORT: --me=nobody names no ProjectPier user. ProjectPier\'s logins: anna, carl, danny, nomail, olive, twin1, twin2.'), $out);

	[$code, $out] = $rmRun(['--check', $acc, '--me=DANNY', $ini]);
	$check('RM-A letter case aside, one match is found', $code === 0 && str_contains($out, 'You: with --me=DANNY, ProjectPier user danny (Danny Admin) is you here, #' . $owner . ' Me Owner'), $out);

	// ------------------------------------------------------ B: what --check says
	[$code, $out] = $rmRun(['--check', $acc, $ini]);
	$check('RM-B without --me, --check says no one is you here, and how to be', $code === 0
		&& str_contains($out, 'You: no ProjectPier user is you here, so you join no imported project') && str_contains($out, '--me=<their ProjectPier login>'), $out);

	[$code, $out] = $rmRun(['--check', $acc, '--me=danny', $ini]);
	$check('RM-B with --me=danny, --check passes and says danny is you', $code === 0 && preg_match('~The report: (.+)/report\.md~', $out, $m) === 1
		&& str_contains($out, 'People: 7 (1 is you (--me), 0 matched by email, 6 to be made as invited)') && str_contains($out, 'ProjectPier user danny (Danny Admin) is you here'), $out);
	$dir = $m[1] ?? '';
	$check('RM-B ... report.md says so', str_contains((string) @file_get_contents($dir . '/report.md'), 'You: with --me=danny, ProjectPier user danny (Danny Admin) is you here'));
	$check('RM-B ... people.csv: danny becomes you', str_contains((string) @file_get_contents($dir . '/people.csv'), 'you (--me): #' . $owner . ' Me Owner'));
	$cj = json_decode((string) @file_get_contents($dir . '/check.json'), true);
	$check('RM-B ... check.json records --me and the counts', is_array($cj) && ($cj['me'] ?? null) === 'danny' && ($cj['people'] ?? null) === ['join' => 1, 'make' => 6],
		json_encode($cj['people'] ?? null));

	// ----------------------------------------- C: the import's --me must match
	$rmBefore = $rmHolds($rmAcct);
	[$code, $out] = $rmRun(['--import', $acc, $ini]);
	$check('RM-C a check with --me, an import without: refused, nothing written', $code === 1
		&& str_contains($out, 'was run with --me=danny, this import without it') && $rmHolds($rmAcct) === $rmBefore, $out);
	[$code, $out] = $rmRun(['--import', $acc, '--me=olive', $ini]);
	$check('RM-C ... with another --me: refused, nothing written', $code === 1 && str_contains($out, 'this import with --me=olive') && $rmHolds($rmAcct) === $rmBefore, $out);

	// --------------------------------------------------------- D: the import
	[$code, $out] = $rmRun(['--import', $acc, '--me=danny', $ini]);
	$check('RM-D --import --me=danny runs: 6 people made, 1 matched (you)', $code === 0 && str_contains($out, 'People: 6 made as invited (invitation not sent), 1 matched'), $out);
	$check('RM-D ... no person made for danny, and no record of one', (int) $rmOne("SELECT COUNT(*) FROM users WHERE account_id = ? AND display_name = 'Danny Admin'", [$rmAcct]) === 0
		&& (int) $rmOne("SELECT COUNT(*) FROM users WHERE account_id = ?", [$rmAcct]) === 7
		&& (int) $rmOne("SELECT COUNT(*) FROM settings WHERE account_id = ? AND setting_key LIKE 'import.projectpier.person.%'", [$rmAcct]) === 6);
	$check('RM-D ... the Owner is left as they were: still the Owner, their name and login', (int) $rmOne('SELECT is_owner FROM users WHERE id = ?', [$owner]) === 1
		&& $rmOne('SELECT display_name FROM users WHERE id = ?', [$owner]) === 'Me Owner');

	$pid = [];

	foreach ($rmSite->query("SELECT setting_key, setting_value FROM settings WHERE account_id = {$rmAcct} AND setting_key LIKE 'import.projectpier.project.%'")->fetchAll() as $s)
		{
		$v                       = json_decode((string) $s['setting_value'], true);
		$pid[(string) $v['key']] = (int) substr((string) $s['setting_key'], strlen(SiteFacts::KEY_PROJECT));
		}

	$ctx    = ToolContext::open($basePath, 'e1-selftest', $slug);
	$engine = $ctx->engine();
	$roleIn = static function (int $user, string $k) use ($engine, $pid): string
		{
		if (!isset($pid[$k]))
			{
			return 'no project';
			}

		$m = $engine->membership($user, $pid[$k]);

		if ($m === null || $m['row']['state'] !== 'member')
			{
			return $m === null ? '-' : $m['row']['state'];
			}

		return (string) ($engine->role((int) $m['row']['roleId'])['name'] ?? '?') . ($m['inherited'] ? ' (from above)' : '');
		};
	$check('RM-D ... the Owner is a member of the four projects danny was in, Lead in 1 and 2 (as danny was without --me)', $roleIn($owner, 'project:1') === 'Lead'
		&& $roleIn($owner, 'project:2') === 'Lead' && !in_array($roleIn($owner, 'project:3'), ['-', 'no project', 'removed'], true)
		&& !in_array($roleIn($owner, 'project:4'), ['-', 'no project', 'removed'], true),
		$roleIn($owner, 'project:1') . ' ' . $roleIn($owner, 'project:2') . ' ' . $roleIn($owner, 'project:3') . ' ' . $roleIn($owner, 'project:4'));
	$check('RM-D ... and the site\'s own permission check lets the Owner open them as a member', isset($pid['project:2']) && $engine->allows($owner, 'project.view', $pid['project:2']));
	$check('RM-D ... the projects danny made and finished are the Owner\'s', isset($pid['project:1'], $pid['project:3'])
		&& (int) $rmOne('SELECT created_by_id FROM projects WHERE id = ?', [$pid['project:1']]) === $owner
		&& (int) $rmOne('SELECT completed_by_id FROM projects WHERE id = ?', [$pid['project:3']]) === $owner);
	$check('RM-D ... and danny\'s comment is the Owner\'s, as written (no "From ProjectPier user" line)',
		(int) $rmOne("SELECT COUNT(*) FROM comments WHERE account_id = ? AND author_id = ? AND body = 'Between us: the budget is tight.'", [$rmAcct, $owner]) === 1);
	}
finally
	{
	if ($rmAcct !== null)
		{
		$rmSite->prepare('DELETE FROM settings WHERE account_id = ?')->execute([$rmAcct]);
		bfm_selftest_purge($rmSite, $rmAcct);
		$e1DropBytes($rmAcct);
		$rmSite->prepare('DELETE FROM accounts WHERE id = ?')->execute([$rmAcct]);
		}

	E1PpFixture::drop($pp, 'pp_');

	if (is_file($rmIni))
		{
		unlink($rmIni);
		}

	foreach (is_dir($rmImports) ? (glob($rmImports . '/projectpier-*', GLOB_ONLYDIR) ?: []) : [] as $d)
		{
		if (!in_array($d, $rmHad, true))
			{
			$rmRm($d);
			}
		}
	}
