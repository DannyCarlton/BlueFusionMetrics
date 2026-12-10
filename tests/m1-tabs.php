<?php
declare(strict_types=1);

/**
 * M1 self-test, section AW (M1 Part 13 step 23c; M1-P13-QUESTIONS-PROPOSED.md,
 * P13-Q5 A): a project page's `kinds` and `tab`.
 *
 *   manifest  module.json: both read; every refusal (on a site page, a tab on
 *             a numbered path, an empty or malformed list, another module's
 *             kind, a kind twice, a kind the module does not declare, a tab
 *             too long, two tabs with one name that can meet on one project);
 *             one name on two tabs that never meet is allowed; a faulty
 *             `kinds` is said once, not again for each page
 *   pages     (one account, module zqtb: two kinds, five project pages) the
 *             header's tabs by kind, in module.json's order, after core's,
 *             only with the page's permission (a Contributor without
 *             project.edit), escaped; the same tabs on the overview page;
 *             404 on a project of another kind, before the permission (GET and
 *             post); 403 on the right kind without the permission; the shown
 *             page's own tab current, no other; a page without a tab marks
 *             none; module off: no tabs, the page 404
 *   check     ModuleCheck: the review says each page's kinds and tab; an
 *             `after_remove` that opens on fewer projects than its page is
 *             refused; an add form on a page opening where its table's row
 *             page does not is refused
 *
 * One process, as MP: the checks that need no engine first, the drawing as
 * the Owner, ModuleCheck last (it starts the engine's checking host only if
 * none is there). Run by bin/m1-selftest.php in a process of its own; prints
 * FAIL lines and, last, "AW <passed> <failed>". Module ids zqt* only;
 * everything is removed at the end, and anything a crashed run left first.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';
require_once $basePath . '/tests/throwaway-accounts.php';
require_once $basePath . '/core/Template/helpers.php';
require_once $basePath . '/core/pages/module-pages.php';
require_once $basePath . '/core/pages/projects.php';
require_once $basePath . '/core/pages/items.php';

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\Platform;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Modules\ModuleCheck;
use Bfm\Core\Modules\ModuleFolder;
use Bfm\Core\Modules\ModuleManifest;
use Bfm\Core\Modules\ModulePages;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Projects\MembershipService;
use Bfm\Core\Projects\ProjectService;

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
	echo '  FAIL  AW ' . $name . ($detail !== '' ? '  (' . substr($detail, 0, 700) . ')' : '') . "\n";
	};

/** What a call threw: 404, 403, 0 for nothing, or the class and message. */
$thrown = static function (callable $fn): string
	{
	try
		{
		$fn();
		}
	catch (NotFound)
		{
		return '404';
		}
	catch (Forbidden)
		{
		return '403';
		}
	catch (\Throwable $e)
		{
		return get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
		}

	return '0';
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

// ============================================================== manifest
$kinds = ['kinds' => [
	['name' => 'zqtx_course', 'label' => 'Course', 'plural' => 'Courses', 'levels' => [['name' => 'Unit']]],
	['name' => 'zqtx_club', 'label' => 'Club', 'plural' => 'Clubs', 'levels' => [['name' => 'Meeting']]],
	]];

$read = static function (array $over) use ($json): array
	{
	return ModuleManifest::read($json($over + ['id' => 'zqtx', 'name' => 'X', 'version' => '1.0.0', 'core' => '0.14.0']), 'zqtx');
	};

$pg = static fn (array $p): array => $p + ['path' => 'grades', 'sheet' => 'grades.cbs', 'kind' => 'project', 'permission' => 'project.view',
	'title' => 'Grades'];

$faultOf = static function (array $pages, ?array $k = null) use ($read, $kinds): string
	{
	return implode(' | ', $read(($k ?? $kinds) + ['pages' => $pages])['faults']);
	};

$ok = $read($kinds + ['pages' => [$pg(['kinds' => ['zqtx_course'], 'tab' => 'Grades']), $pg(['path' => 'board', 'title' => 'Board'])]]);
$check('manifest: `kinds` and `tab` read on a project page; left out, [] and null', $ok['faults'] === []
	&& ($ok['manifest']['pages'][0]['kinds'] ?? null) === ['zqtx_course'] && ($ok['manifest']['pages'][0]['tab'] ?? '') === 'Grades'
	&& ($ok['manifest']['pages'][1]['kinds'] ?? null) === [] && array_key_exists('tab', $ok['manifest']['pages'][1] ?? [])
	&& $ok['manifest']['pages'][1]['tab'] === null, implode(' | ', $ok['faults']));

$site = ['kind' => 'site', 'permission' => 'settings.manage'];
$check('manifest: `kinds` on a site page refused', str_contains($faultOf([$pg($site + ['kinds' => ['zqtx_course']])]),
	'says `kinds`, and it is a site page'));
$check('manifest: `tab` on a site page refused', str_contains($faultOf([$pg($site + ['tab' => 'X'])]), 'says `tab`, and it is a site page'));
$check('manifest: `tab` on a numbered path refused', str_contains($faultOf([$pg(['path' => 'grade/#', 'tab' => 'Grade'])]),
	'says `tab`, and its path has a number'));
$check('manifest: `kinds` [] or not a list refused', str_contains($faultOf([$pg(['kinds' => []])]), '`kinds` must be a list of 1 to 10')
	&& str_contains($faultOf([$pg(['kinds' => 'zqtx_course'])]), '`kinds` must be a list of 1 to 10'));
$check('manifest: a name that is no kind name refused', str_contains($faultOf([$pg(['kinds' => ['Course']])]), '`kinds` must list kind names')
	&& str_contains($faultOf([$pg(['kinds' => [7]])]), '`kinds` must list kind names'));
$check('manifest: another module\'s kind refused', str_contains($faultOf([$pg(['kinds' => ['osh_course']])]), '`osh_course`, another module\'s kind'));
$check('manifest: a kind named twice refused', str_contains($faultOf([$pg(['kinds' => ['zqtx_course', 'zqtx_course']])]),
	'names `zqtx_course` twice'));
$check('manifest: a kind this module does not declare refused, naming those it has', str_contains($faultOf([$pg(['kinds' => ['zqtx_camp']])]),
	'`kinds` names `zqtx_camp`, which is not in this module\'s `kinds`. It has: zqtx_course, zqtx_club.'));
$check('manifest: ... "It has: none" without `kinds`', str_contains($faultOf([$pg(['kinds' => ['zqtx_camp']])], []), 'It has: none.'));
$check('manifest: a tab too long or blank refused', str_contains($faultOf([$pg(['tab' => str_repeat('x', 31)])]), '`tab` must be 1 to 30')
	&& str_contains($faultOf([$pg(['tab' => ''])]), '`tab` must be 1 to 30') && $faultOf([$pg(['tab' => str_repeat('x', 30)])]) === '');
$check('manifest: two tabs named alike (case aside) on pages that open everywhere refused', str_contains($faultOf([$pg(['tab' => 'Grades']),
	$pg(['path' => 'more', 'tab' => 'grades'])]), 'both have the tab "Grades" and can open on the same project'));
$check('manifest: ... on one page for every project and one for Courses refused too', str_contains($faultOf([$pg(['tab' => 'Grades']),
	$pg(['path' => 'more', 'tab' => 'Grades', 'kinds' => ['zqtx_course']])]), 'both have the tab'));
$check('manifest: ... on pages whose kinds overlap refused', str_contains($faultOf([$pg(['tab' => 'Grades', 'kinds' => ['zqtx_course', 'zqtx_club']]),
	$pg(['path' => 'more', 'tab' => 'Grades', 'kinds' => ['zqtx_club']])]), 'both have the tab'));
$check('manifest: one name on a Courses tab and a Clubs tab (never on one project) allowed', $faultOf([$pg(['tab' => 'Grades',
	'kinds' => ['zqtx_course']]), $pg(['path' => 'more', 'tab' => 'Grades', 'kinds' => ['zqtx_club']])]) === '');
$badKinds = ['kinds' => [['name' => 'zqtx_course', 'label' => 'Course', 'plural' => 'Courses']]];
$said     = $faultOf([$pg(['kinds' => ['zqtx_course']])], $badKinds);
$check('manifest: a faulty `kinds` is said once, not again for the page naming it', str_contains($said, 'needs `levels`')
	&& !str_contains($said, 'not in this module\'s `kinds`'), $said);
$check('manifest: a kind\'s `tabs` is still refused, pointing at pages', str_contains($faultOf([], ['kinds' => [
	['name' => 'zqtx_course', 'label' => 'Course', 'plural' => 'Courses', 'levels' => [['name' => 'Unit']], 'tabs' => ['grades']]]]),
	'each project page in `pages` says the kinds it opens on and its tab'));

// ============================================================ the database
$cfg    = bfm_config();
$appUrl = (string) ($cfg['app']['url'] ?? '');
$tmp    = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-aw-' . bin2hex(random_bytes(4));
$mods   = $tmp . DIRECTORY_SEPARATOR . 'modules';
$checks = $tmp . DIRECTORY_SEPARATOR . 'checks';
mkdir($mods, 0775, true);
mkdir($checks, 0775, true);

$services = static function () use ($basePath, $cfg): Container
	{
	$c = new Container();
	((require $basePath . '/core/services.php')($cfg))($c);

	return $c;
	};

$boot = $services();
$pdo  = $boot->get(\PDO::class);

$clear = static function (\PDO $pdo): void
	{
	$pdo->exec("DELETE FROM module_cursors WHERE module_id LIKE 'zqt%'");
	$pdo->exec("DELETE FROM account_modules WHERE module_id LIKE 'zqt%'");
	$pdo->exec("DELETE FROM modules WHERE id LIKE 'zqt%'");
	$pdo->exec("UPDATE projects SET kind = NULL WHERE kind LIKE 'zqt%'");
	};

$req = static function (string $method, string $path, array $route = [], array $post = []) use ($appUrl): Request
	{
	return (new Request($method, $path, [], $post, ['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '192.0.2.10',
		'HTTP_USER_AGENT' => 'm1-tabs'], [], $appUrl))->withRouteParams($route);
	};

$accountIds = [];

try
	{
	$clear($pdo);

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M1 Tabs', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$accountId    = (int) $pdo->lastInsertId();
	$accountIds[] = $accountId;
	$keys         = bfm_selftest_seed($pdo, $accountId);

	$addUser = static function (string $login, string $name, bool $owner) use ($pdo, $accountId, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $accountId, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash('Right-pass-23c'), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $accountId, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};

	$owner = $addUser('owner@aw.local', 'Olive Owner', true);
	$mel   = $addUser('mel@aw.local', 'Mel Member', false);

	// zqtb: Grades (Courses, a tab), Board & Co (every project, a tab), Setup ZQ
	// (Courses and Clubs, a tab, project.edit), Roster (Clubs, no tab), Club
	// admin (Clubs, project.edit, no tab).
	$dir = $mods . '/zqtb';
	mkdir($dir . '/pages', 0775, true);
	$sheet = static fn (string $class): string => '{page project}<article class="' . $class . '"><h2>' . $class . ' {$project.name}</h2></article>{/page}'
		. "\n";
	file_put_contents($dir . '/module.json', $json([
		'id' => 'zqtb', 'name' => 'Module ZQTB', 'version' => '1.0.0', 'core' => '0.14.0',
		'kinds' => [
			['name' => 'zqtb_course', 'label' => 'Course', 'plural' => 'Courses', 'levels' => [['name' => 'Unit']]],
			['name' => 'zqtb_club', 'label' => 'Club', 'plural' => 'Clubs', 'levels' => [['name' => 'Meeting']]],
			],
		'pages' => [
			['path' => 'grades', 'sheet' => 'grades.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Grades',
				'kinds' => ['zqtb_course'], 'tab' => 'Grades'],
			['path' => 'board', 'sheet' => 'board.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Board',
				'tab' => 'Board & Co'],
			['path' => 'admin', 'sheet' => 'admin.cbs', 'kind' => 'project', 'permission' => 'project.edit', 'title' => 'ZQ setup',
				'kinds' => ['zqtb_course', 'zqtb_club'], 'tab' => 'Setup ZQ'],
			['path' => 'roster', 'sheet' => 'roster.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Roster',
				'kinds' => ['zqtb_club']],
			['path' => 'club-admin', 'sheet' => 'roster.cbs', 'kind' => 'project', 'permission' => 'project.edit', 'title' => 'Club admin',
				'kinds' => ['zqtb_club']],
			],
		]));

	foreach (['grades', 'board', 'admin', 'roster'] as $p)
		{
		file_put_contents($dir . '/pages/' . $p . '.cbs', $sheet('zqtb-' . $p));
		}

	$pdo->prepare('INSERT INTO modules (id, version, state, fingerprint, created_at) VALUES (:i, :v, :s, :f, UTC_TIMESTAMP())')
		->execute(['i' => 'zqtb', 'v' => '1.0.0', 's' => 'ready', 'f' => ModuleFolder::walk($dir)['fingerprint']]);
	$pdo->prepare('INSERT INTO account_modules (account_id, module_id, on_at, off_at) VALUES (:a, :m, UTC_TIMESTAMP(), NULL)')
		->execute(['a' => $accountId, 'm' => 'zqtb']);

	$switch = static function (bool $on) use ($pdo, $accountId): void
		{
		$pdo->prepare('UPDATE account_modules SET off_at = ' . ($on ? 'NULL' : 'UTC_TIMESTAMP()') . " WHERE account_id = :a AND module_id = 'zqtb'")
			->execute(['a' => $accountId]);
		};

	$as = static function (int $user) use ($services, $mods, $accountId): Container
		{
		$c = $services();
		$c->value('modules.dir', $mods);
		$tenant = $c->get(TenantContext::class);
		$tenant->bind($accountId);
		$sessions  = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
		$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm1-tabs');
		[$rec, $u] = $sessions->find($new->token);
		$c->get(SessionContext::class)->bind($rec, $u);

		return $c;
		};

	$setup  = $as($owner);
	$ps     = $setup->get(ProjectService::class);
	$course = $ps->create(['name' => 'Algebra & 1', 'kind' => 'zqtb_course'], null);
	$club   = $ps->create(['name' => 'Chess', 'kind' => 'zqtb_club'], null);
	$plain  = $ps->create(['name' => 'Garden', 'kind' => ''], null);
	$setup->get(MembershipService::class)->add($course, $mel, $keys['contributor']);

	$labels = static fn (array $head): array => array_column($head['tabs'] ?? [], 'label');

	// =================================================== the header's tabs
	$O = $as($owner)->get(ProjectService::class);
	$check('tabs: a Course has Grades, Board & Co and Setup ZQ, in module.json\'s order', $labels($O->head($course))
		=== ['Grades', 'Board & Co', 'Setup ZQ'], json_encode($O->head($course)['tabs'] ?? null));
	$check('tabs: ... each with its address and key', ($O->head($course)['tabs'][0] ?? null) === ['label' => 'Grades',
		'href' => '/projects/' . $course . '/zqtb/grades', 'key' => 'zqtb/grades'], json_encode($O->head($course)['tabs'][0] ?? null));
	$check('tabs: a Club has Board & Co and Setup ZQ (Roster has no tab)', $labels($O->head($club)) === ['Board & Co', 'Setup ZQ'],
		json_encode($labels($O->head($club))));
	$check('tabs: a plain project has only Board & Co', $labels($O->head($plain)) === ['Board & Co'], json_encode($labels($O->head($plain))));
	$check('tabs: show() gives the overview the same tabs as head()', ($O->show($course)['tabs'] ?? null) === $O->head($course)['tabs']);

	$M       = $as($mel);
	$melCan  = $M->get(Permissions::class)->can('project.edit', $course);
	$check('setup: Mel, a Contributor in the Course, lacks project.edit there', $melCan === false);
	$check('tabs: without Setup ZQ\'s permission, Mel sees Grades and Board & Co only', $labels($M->get(ProjectService::class)->head($course))
		=== ['Grades', 'Board & Co'], json_encode($labels($M->get(ProjectService::class)->head($course))));

	// ======================================================= 404 and 403
	$MP = static fn (int $user): ModulePages => $as($user)->get(ModulePages::class);
	$check('404: Grades (Courses only) on a plain project and on a Club', $thrown(static fn () => $MP($owner)->project($plain, 'zqtb', 'grades')) === '404'
		&& $thrown(static fn () => $MP($owner)->project($club, 'zqtb', 'grades')) === '404');
	$check('404: Roster (Clubs only) on the Course', $thrown(static fn () => $MP($owner)->project($course, 'zqtb', 'roster')) === '404');
	$check('404 before 403: Club admin (Clubs, project.edit) on the Course for Mel, who lacks the permission, is 404',
		$thrown(static fn () => $MP($mel)->project($course, 'zqtb', 'club-admin')) === '404');
	$check('403: Setup ZQ on the Course for Mel (right kind, no project.edit)', $thrown(static fn () => $MP($mel)->project($course, 'zqtb', 'admin'))
		=== '403');
	$noInput = static fn (string $name): ?string => null;
	$check('post: to Grades on a plain project is 404, before anything about the action', $thrown(static fn () => $MP($owner)->post('project', $plain,
		'zqtb', 'grades', 'add_x', '1', false, $noInput)) === '404');
	$check('post: to Club admin on the Course for Mel is 404, not 403', $thrown(static fn () => $MP($mel)->post('project', $course, 'zqtb',
		'club-admin', 'add_x', '1', false, $noInput)) === '404');
	$check('post: to Setup ZQ on the Course for Mel is 403', $thrown(static fn () => $MP($mel)->post('project', $course, 'zqtb', 'admin', 'add_x',
		'1', false, $noInput)) === '403');

	// ============================================== drawing (the Owner's)
	$deps = $as($owner)->get(Deps::class);
	$nav  = static function (string $body): string
		{
		// The tabs' icons (M3 Part 5d) taken out: these checks read the links and words.
		return preg_match('~<nav class="nav nav-underline"[^>]*>(.*?)</nav>~s', $body, $m) === 1
			? (string) preg_replace('~<svg class="bi"[^>]*><use[^>]*></use></svg>~', '', $m[1]) : '';
		};
	$addr = static fn (int $p, string $path): string => '/projects/' . $p . '/zqtb/' . $path;

	$r = module_page_project($req('GET', $addr($course, 'grades'), ['id' => (string) $course, 'module' => 'zqtb', 'path' => 'grades']), $deps);
	$n = $nav($r->body());
	$check('drawing: Grades on the Course draws, inside the header', $r->status === 200 && str_contains($r->body(), 'class="zqtb-grades"'),
		substr(strip_tags($r->body()), 0, 300));
	$check('drawing: a module\'s tab carries the module icon (M3 Part 5d)', preg_match('~' . preg_quote($addr($course, 'grades'), '~')
		. '" aria-current=page><svg class="bi"[^>]*><use href="[^"]*#puzzle"></use></svg>Grades</a>~', $r->body()) === 1);
	$check('drawing: its own tab is the one current tab', preg_match('~' . preg_quote($addr($course, 'grades'), '~') . '" aria-current=page>Grades</a>~', $n)
		=== 1 && substr_count($n, 'aria-current') === 1, $n);
	$check('drawing: the module tabs come after core\'s Setup, in order, the label escaped', preg_match('~>Setup</a>\s*<a class="nav-link[^"]*" href="[^"]*'
		. preg_quote($addr($course, 'grades'), '~') . '"[^>]*>Grades</a>\s*<a class="nav-link" href="[^"]*' . preg_quote($addr($course, 'board'), '~')
		. '"\s*>Board &amp; Co</a>\s*<a class="nav-link" href="[^"]*' . preg_quote($addr($course, 'admin'), '~') . '"\s*>Setup ZQ</a>\s*$~', $n) === 1, $n);

	$r = module_page_project($req('GET', $addr($club, 'roster'), ['id' => (string) $club, 'module' => 'zqtb', 'path' => 'roster']), $deps);
	$n = $nav($r->body());
	$check('drawing: Roster (no tab) on the Club draws, and no tab is current', $r->status === 200 && str_contains($r->body(), 'class="zqtb-roster"')
		&& !str_contains($n, 'aria-current') && str_contains($n, '>Setup ZQ</a>') && !str_contains($n, '>Grades</a>'), $n);

	$r = project_show($req('GET', '/projects/' . $course, ['id' => (string) $course]), $deps);
	$n = $nav($r->body());
	$check('drawing: the Course\'s overview has the three module tabs, none current but Overview', $r->status === 200
		&& str_contains($n, '>Grades</a>') && str_contains($n, '>Board &amp; Co</a>') && str_contains($n, '>Setup ZQ</a>')
		&& substr_count($n, 'aria-current') === 1 && str_contains($n, 'aria-current=page>Overview</a>'), $n);
	$r = project_show($req('GET', '/projects/' . $plain, ['id' => (string) $plain]), $deps);
	$n = $nav($r->body());
	$check('drawing: a plain project\'s overview has Board & Co, not Grades or Setup ZQ', $r->status === 200 && str_contains($n, '>Board &amp; Co</a>')
		&& !str_contains($n, '>Grades</a>') && !str_contains($n, '>Setup ZQ</a>'), $n);

	// ============================================================== off
	$switch(false);
	$check('off: no module tabs on the Course', $as($owner)->get(ProjectService::class)->head($course)['tabs'] === []);
	$check('off: Grades is 404 on the Course', $thrown(static fn () => $MP($owner)->project($course, 'zqtb', 'grades')) === '404');
	$switch(true);
	$check('on again: the tabs are back', $labels($as($owner)->get(ProjectService::class)->head($course)) === ['Grades', 'Board & Co', 'Setup ZQ']);

	// ========================================================= ModuleCheck
	$writeModule = static function (string $id, array $manifest, array $files) use ($checks, $json): string
		{
		$d = $checks . '/' . $id;
		mkdir($d . '/pages', 0775, true);
		file_put_contents($d . '/module.json', $json($manifest + ['id' => $id, 'name' => 'Module ' . strtoupper($id), 'version' => '1.0.0',
			'core' => '0.14.0']));

		foreach ($files as $path => $text)
			{
			file_put_contents($d . '/' . $path, $text);
			}

		return $d;
		};

	$C        = $as($owner);
	$registry = $C->get(ModuleRegistry::class);
	$options  = $C->get(Platform::class)->tableOptions();

	/** A notes module: an add on `notes`, a remove on `note/#`, the table found by search; $notes and $note: what each page adds. */
	$notesModule = static function (string $id, array $notes, array $note) use ($writeModule): string
		{
		return $writeModule($id, [
			'kinds'  => [['name' => $id . '_course', 'label' => 'Course', 'plural' => 'Courses', 'levels' => [['name' => 'Unit']]]],
			'pages'  => [
				['path' => 'notes', 'sheet' => 'notes.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Notes'] + $notes,
				['path' => 'note/#', 'sheet' => 'note.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'A note',
					'row' => 'note', 'after_remove' => 'notes'] + $note,
				],
			'log'    => [['name' => $id . '.note.added', 'says' => 'added {thing}'], ['name' => $id . '.note.removed', 'says' => 'removed {thing}']],
			'tables' => ['note' => ['shows' => 'words', 'fields' => ['words' => ['label' => 'Words']], 'page' => 'note/#', 'search' => [],
				'label' => 'Note', 'plural' => 'Notes']],
			], [
			'install.cbs'     => "{table note\n    words  text 100\n    proj   project\n}\n",
			'actions.cbs'     => "{action add_note\n    kind    add\n    table   note\n    fields  words\n    with    proj = \$project.id\n"
				. "    allow   project.view\n    log     " . $id . ".note.added\n}\n\n"
				. "{action drop_note kind remove table note allow project.view rows any log " . $id . ".note.removed}\n",
			'pages/notes.cbs' => "{page project}<article><h2>Notes</h2>{part form add_note}</article>{/page}\n",
			'pages/note.cbs'  => "{page project}<article><h2>Note {\$at.id}</h2>{part form drop_note}</article>{/page}\n",
			]);
		};

	$courses = ['kinds' => ['zqtd_course']];
	$good    = ModuleCheck::check($registry, $notesModule('zqtd', $courses + ['tab' => 'Notes'], $courses), 'zqtd', [], [], null, $options);
	$check('check: a module whose add and row pages open on Courses passes', $good['faults'] === [], implode(' | ', $good['faults']));
	$check('check: the review says each page\'s kinds and tab', ($good['review']['pages'] ?? null) === [
		'/projects/{number}/zqtd/notes: Notes (needs project.view; on Courses only; tab "Notes")',
		'/projects/{number}/zqtd/note/{number}: A note (needs project.view; on Courses only)',
		], json_encode($good['review']['pages'] ?? null));

	$bad = implode(' | ', ModuleCheck::check($registry, $notesModule('zqte', [], ['kinds' => ['zqte_course']]), 'zqte', [], [], null,
		$options)['faults']);
	$check('check: an add form on a page for every project, while the row page opens on Courses only, is refused', str_contains($bad,
		'`pages` `notes` places the form for `add_note`, which adds a row of `note`, and opens on every project. `note`\'s own page `note/#`'
		. ' opens only on Courses, so a row added here would link to a page that answers 404'), $bad);

	$after = implode(' | ', ModuleCheck::check($registry, $notesModule('zqtf', ['kinds' => ['zqtf_course']], []), 'zqtf', [], [], null,
		$options)['faults']);
	$check('check: `after_remove` naming a page for Courses only, from a page for every project, is refused', str_contains($after,
		'`pages` `note/#` says `after_remove` `notes`, which opens only on Courses, and this page opens on every project. After a removal the'
		. ' browser would land on a page that answers 404.'), $after);
	$check('check: ... and that is its only fault (its add and row pages open everywhere)', substr_count($after, ' | ') === 0, $after);
	}
catch (\Throwable $e)
	{
	$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}
finally
	{
	$clear($pdo);

	foreach ($accountIds as $id)
		{
		bfm_selftest_purge($pdo, $id);
		$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $id]);
		}

	foreach (['zqtb', 'zqtd', 'zqte', 'zqtf'] as $id)
		{
		@unlink($basePath . '/storage/cache/modules/' . $id . '.json');
		$rmTree($basePath . '/storage/cache/sheets/' . $id);
		}

	$rmTree($tmp);
	}

echo 'AW ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
