<?php
declare(strict_types=1);

/**
 * M1 self-test, section MP (M1 Part 6 step 14): a module's own pages, the
 * named points placed in the default theme, the template check's reader and
 * "Additions nobody can see", against the database, through the real
 * services, routes and page functions, in throwaway accounts.
 *
 *   manifest  module.json's `pages`: what it holds, every refusal (path,
 *             `do`, sheet, kind, title, permission: missing, not this
 *             module's, the wrong scope, unknown), duplicates; the address
 *             shown on the review page; ModulePages::match (words, the
 *             number, leading zeros, too long)
 *   routes    the four fallback addresses: never without the accept
 *             closure; only for an accepted module; core's addresses, a
 *             405 and an unknown word unchanged; inside RequireLogin
 *   checks    404 for a module off, another account, a project the reader
 *             cannot see, a page module.json does not name; 403 without the
 *             page's permission (site and project)
 *   drawing   (one request, one engine host) the site pages and a project
 *             page in its frame, with $reader, $account, $at, $project and
 *             $setting; escaping; a page whose sheet breaks the rule shows
 *             the frame, 500, and says why; every named point on the real
 *             project, item, person and account pages, with its records
 *   module    ModuleCheck: a page entry's sheet missing, the wrong kind, the
 *             review's addresses; TemplatePoints; "Additions nobody can
 *             see" on the Modules page
 *
 * Run by bin/m1-selftest.php in a process of its own (as MA and MS). Prints
 * FAIL lines and, last, "MP <passed> <failed>".
 *
 * Module ids: zqm* only. Everything it makes is removed at the end, and
 * anything a crashed run left is removed first.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';
require_once $basePath . '/tests/throwaway-accounts.php';
require_once $basePath . '/core/pages/module-pages.php';
require_once $basePath . '/core/pages/projects.php';
require_once $basePath . '/core/pages/items.php';
require_once $basePath . '/core/pages/people.php';
require_once $basePath . '/core/pages/account.php';

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\CredentialStore;
use Bfm\Core\Auth\LoginThrottle;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\Platform;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Error\Logger;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\MethodNotAllowed;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Router;
use Bfm\Core\Items\ItemService;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Modules\ModuleAdminService;
use Bfm\Core\Modules\ModuleCheck;
use Bfm\Core\Modules\ModuleFolder;
use Bfm\Core\Modules\ModuleManifest;
use Bfm\Core\Modules\ModulePages;
use Bfm\Core\Modules\ModulePoints;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Projects\MembershipService;
use Bfm\Core\Projects\ProjectService;
use Bfm\Core\Template\TemplatePoints;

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
	echo '  FAIL  MP ' . $name . ($detail !== '' ? "  ({$detail})" : '') . "\n";
	};

$throws = static function (callable $fn, string $class): bool
	{
	try
		{
		$fn();
		}
	catch (\Throwable $e)
		{
		return $e instanceof $class;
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

/** module.json's text read, with these fields over a valid base. */
$read = static function (array $over) use ($json): array
	{
	return ModuleManifest::read($json($over + ['id' => 'zqmx', 'name' => 'X', 'version' => '1.0.0', 'core' => '0.14.0']), 'zqmx');
	};

$tmp    = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-mp-' . bin2hex(random_bytes(4));
$mods   = $tmp . DIRECTORY_SEPARATOR . 'modules';
$checks = $tmp . DIRECTORY_SEPARATOR . 'checks';
mkdir($mods, 0775, true);
mkdir($checks, 0775, true);

$cfg    = bfm_config();
$appUrl = (string) ($cfg['app']['url'] ?? '');

$req = static function (string $method, string $path, array $route = []) use ($appUrl): Request
	{
	return (new Request($method, $path, [], [], ['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '192.0.2.10',
		'HTTP_USER_AGENT' => 'm1-pages'], [], $appUrl))->withRouteParams($route);
	};

// ============================================================== manifest
$perm = ['permissions' => [
	['name' => 'zqmx.site.see', 'scope' => 'site', 'label' => 'See', 'description' => 'See it.'],
	['name' => 'zqmx.proj.see', 'scope' => 'project', 'label' => 'See here', 'description' => 'See it here.'],
	]];
$page = static fn (array $p): array => $p + ['path' => 'quiz/#', 'sheet' => 'quiz.cbs', 'kind' => 'site', 'permission' => 'zqmx.site.see',
	'title' => 'Quiz'];

$ok = $read($perm + ['pages' => [$page([]), $page(['path' => '', 'sheet' => 'home.cbs', 'title' => 'Home']),
	$page(['path' => 'board', 'kind' => 'project', 'permission' => 'zqmx.proj.see', 'title' => 'Board']),
	$page(['path' => 'quiz/#', 'kind' => 'project', 'permission' => 'project.view'])]]);
$check('manifest: `pages` reads, each entry with its five fields, in order', $ok['faults'] === []
	&& array_column($ok['manifest']['pages'] ?? [], 'path') === ['quiz/#', '', 'board', 'quiz/#']
	&& ($ok['manifest']['pages'][0] ?? null) === ['path' => 'quiz/#', 'sheet' => 'quiz.cbs', 'kind' => 'site', 'permission' => 'zqmx.site.see',
		'title' => 'Quiz', 'row' => null, 'after_remove' => null, 'kinds' => [], 'tab' => null, 'link' => null], json_encode($ok['faults']));
$check('manifest: a module without `pages` has none', $read([])['manifest']['pages'] === []);
$check('manifest: `pages` is no longer refused as a later field', !in_array('pages', ModuleManifest::LATER, true)
	&& in_array('pages', ModuleManifest::FIELDS, true));

$one = static function (array $entry, array $extra = []) use ($read, $perm): string
	{
	$r = $read($perm + $extra + ['pages' => [$entry]]);

	return implode(' | ', $r['faults']);
	};

foreach (['Quiz', 'quiz/#/x', '1quiz', 'a/b/c/d/e', 'quiz/', '/quiz', 'qu_iz', 'quiz//x', 'quiz-', '##', 'quiz/40'] as $bad)
	{
	$check('manifest: path `' . $bad . '` refused', str_contains($one($page(['path' => $bad])), 'needs a `path`'));
	}

foreach (['', '#', 'quiz', 'quiz/#', 'a/b/c/d', 'a/b/c/d/#', 'my-quiz/x2'] as $good)
	{
	$check('manifest: path `' . $good . '` allowed', $one($page(['path' => $good])) === '');
	}

$check('manifest: a path starting `do` refused (kept for actions)', str_contains($one($page(['path' => 'do/x'])), 'may not start with `do`')
	&& str_contains($one($page(['path' => 'do'])), 'may not start with `do`') && $one($page(['path' => 'done'])) === '');
$check('manifest: a sheet that is not a .cbs name refused', str_contains($one($page(['sheet' => 'Quiz.cbs'])), 'needs a `sheet`')
	&& str_contains($one($page(['sheet' => 'quiz.php'])), 'needs a `sheet`') && str_contains($one($page(['sheet' => '../x.cbs'])), 'needs a `sheet`'));
$check('manifest: a kind other than site or project refused', str_contains($one($page(['kind' => 'mail'])), 'needs a `kind`'));
$check('manifest: no title, or one too long, refused', str_contains($one(array_diff_key($page([]), ['title' => 1])), 'needs a `title`')
	&& str_contains($one($page(['title' => str_repeat('x', 101)])), 'needs a `title`'));
$check('manifest: no permission refused (every page needs one, P6-Q3 A)',
	str_contains($one(array_diff_key($page([]), ['permission' => 1])), 'every module page needs one'));
$check('manifest: an own permission not declared refused', str_contains($one($page(['permission' => 'zqmx.other.see'])),
	'not in this module\'s `permissions`'));
$check('manifest: an own permission of the wrong scope refused', str_contains($one($page(['permission' => 'zqmx.proj.see'])),
	'a site page, so its permission must be a site permission'));
$check('manifest: a core permission of the wrong scope refused', str_contains($one($page(['permission' => 'project.view'])),
	'a site page, so its permission must be a site permission')
	&& $one($page(['permission' => 'settings.manage'])) === '');
$check('manifest: another module\'s or an unknown permission refused', str_contains($one($page(['permission' => 'zqmy.site.see'])),
	'neither one of this module\'s own permissions nor one of BlueFusionMetrics\' own'));
$check('manifest: a key a page does not take refused', str_contains($one($page(['public' => true])), 'which a page does not take'));
$check('manifest: two pages of one kind at one path refused', str_contains(implode(' | ', $read($perm + ['pages' => [$page([]),
	$page(['sheet' => 'other.cbs'])]])['faults']), 'names the site page `quiz/#` twice'));
$check('manifest: more than 50 pages refused', str_contains(implode(' | ', $read($perm + ['pages' => array_fill(0, 51, $page([]))])['faults']),
	'at most 50'));
$check('manifest: the review\'s address', ModuleManifest::pageAddress('osh', ['path' => 'quiz/#', 'kind' => 'site']) === '/osh/quiz/{number}'
	&& ModuleManifest::pageAddress('osh', ['path' => '', 'kind' => 'project']) === '/projects/{number}/osh'
	&& ModuleManifest::pageAddress('osh', ['path' => '#', 'kind' => 'site']) === '/osh/{number}');

$pages = $ok['manifest']['pages'];
$m     = static fn (string $kind, string $path): ?array => ModulePages::match($pages, $kind, $path);
$check('match: the module\'s own address', ($m('site', '')[0]['sheet'] ?? null) === 'home.cbs' && $m('site', '')[1] === null);
$check('match: a number read as $at.id', ($m('site', 'quiz/40')[0]['sheet'] ?? null) === 'quiz.cbs' && $m('site', 'quiz/40')[1] === 40);
$check('match: kinds kept apart', ($m('project', 'quiz/7')[0]['permission'] ?? null) === 'project.view'
	&& $m('site', 'board') === null && ($m('project', 'board')[0]['title'] ?? null) === 'Board');
$check('match: no leading zero, no 0, no word for a number, no extra or missing part', $m('site', 'quiz/040') === null
	&& $m('site', 'quiz/0') === null && $m('site', 'quiz/x') === null && $m('site', 'quiz') === null && $m('site', 'quiz/4/5') === null
	&& $m('site', 'quiz/' . str_repeat('9', 19)) === null && $m('site', 'quiz/' . str_repeat('9', 18)) !== null);

// ================================================================ routes
$router = new Router($appUrl);
((require $basePath . '/core/routes.php')())($router);
$names = array_column($router->all(), 'name');
$check('routes: the four module addresses are registered last, as GET then POST (Part 9 step 18c)', array_slice($names, -8)
	=== ['module.project', 'module.project.path', 'module.site', 'module.site.path', 'module.project.post', 'module.project.path.post',
	'module.site.post', 'module.site.path.post']
	&& array_column(array_slice($router->all(), -8), 'method') === ['GET', 'GET', 'GET', 'GET', 'POST', 'POST', 'POST', 'POST']);
$check('routes: with no accept closure no module address ever matches', $throws(static fn () => $router->match($req('GET', '/zqma')), NotFound::class));

$router->acceptFallback(static fn (array $p): bool => ($p['module'] ?? '') === 'zqma' || ($p['module'] ?? '') === 'logout');
$hit = static fn (string $method, string $path) => $router->match($req($method, $path));

$r = $hit('GET', '/zqma');
$check('routes: /zqma is the module\'s own site page', $r->routeName === 'module.site' && $r->params === ['module' => 'zqma']
	&& in_array(\Bfm\Core\Auth\RequireLogin::class, $r->middleware, true));
$r = $hit('GET', '/zqma/quiz/40');
$check('routes: /zqma/quiz/40', $r->routeName === 'module.site.path' && $r->params === ['module' => 'zqma', 'path' => 'quiz/40']);
$r = $hit('GET', '/projects/12/zqma/board');
$check('routes: /projects/12/zqma/board', $r->routeName === 'module.project.path' && $r->params === ['id' => '12', 'module' => 'zqma',
	'path' => 'board'] && in_array(\Bfm\Core\Auth\RequireLogin::class, $r->middleware, true));
$check('routes: /projects/12/zqma', $hit('GET', '/projects/12/zqma')->routeName === 'module.project');
$check('routes: HEAD reaches a module page too', $hit('HEAD', '/zqma')->routeName === 'module.site');
$check('routes: a module not accepted answers 404', $throws(static fn () => $hit('GET', '/zqmb'), NotFound::class)
	&& $throws(static fn () => $hit('GET', '/projects/12/zqmb/x'), NotFound::class));
$check('routes: core\'s addresses win', $hit('GET', '/projects')->routeName === 'projects'
	&& $hit('GET', '/projects/12/files')->routeName === 'files' && $hit('GET', '/projects/12/activity')->routeName === 'project.activity');
$check('routes: a core address with another method is still 405, even for an accepted word', $throws(static fn () => $hit('GET', '/logout'),
	MethodNotAllowed::class));
// Part 9 step 18c turns this round: a module's form posts to its own page.
$r = $hit('POST', '/zqma/quiz/40');
$check('routes: POST to a module address reaches its post handler (P9-Q1 A)', $hit('POST', '/zqma')->routeName === 'module.site.post'
	&& $r->routeName === 'module.site.path.post' && $r->params === ['module' => 'zqma', 'path' => 'quiz/40']
	&& $r->handler === ['module-pages.php', 'module_post_site'] && in_array(\Bfm\Core\Auth\RequireLogin::class, $r->middleware, true));
$r = $hit('POST', '/projects/12/zqma/board');
$check('routes: POST to a project module address', $r->routeName === 'module.project.path.post'
	&& $r->params === ['id' => '12', 'module' => 'zqma', 'path' => 'board'] && $r->handler === ['module-pages.php', 'module_post_project']
	&& $hit('POST', '/projects/12/zqma')->routeName === 'module.project.post');
$check('routes: POST for a module not accepted, or with a trailing slash, is 404', $throws(static fn () => $hit('POST', '/zqmb'), NotFound::class)
	&& $throws(static fn () => $hit('POST', '/zqma/'), NotFound::class));
$check('routes: a core GET-only address posted to is still 405, never a module post', $throws(static fn () => $hit('POST', '/projects/12/files'),
	MethodNotAllowed::class) && $throws(static fn () => $hit('POST', '/projects'), MethodNotAllowed::class));
$check('routes: capitals, a trailing slash, a dot or too many parts are 404', $throws(static fn () => $hit('GET', '/zqma/Quiz'), NotFound::class)
	&& $throws(static fn () => $hit('GET', '/zqma/'), NotFound::class) && $throws(static fn () => $hit('GET', '/zqma/a.b'), NotFound::class)
	&& $throws(static fn () => $hit('GET', '/zqma/a/b/c/d/e/f'), NotFound::class));

// ============================================================ the database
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
	$pdo->exec("DELETE FROM module_cursors WHERE module_id LIKE 'zqm%'");
	$pdo->exec("DELETE FROM account_modules WHERE module_id LIKE 'zqm%'");
	$pdo->exec("DELETE FROM modules WHERE id LIKE 'zqm%'");
	$pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'zqm%'");
	};

$cacheFile = $basePath . '/storage/cache/modules/zqma.json';
$accountIds = [];

try
	{
	$clear($pdo);

	$newAccount = static function (string $name) use ($pdo, &$accountIds): int
		{
		$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
			->execute(['n' => $name, 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);

		return $accountIds[] = (int) $pdo->lastInsertId();
		};

	$accountId = $newAccount('M1 Pages & Co');
	$otherId   = $newAccount('m1-pages-other');
	$keys      = bfm_selftest_seed($pdo, $accountId);
	bfm_selftest_seed($pdo, $otherId);

	$addUser = static function (string $login, string $name, bool $owner, ?int $siteRole) use ($pdo, $accountId, $keys): int
		{
		$pdo->prepare(
			'INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())'
		)->execute(['a' => $accountId, 'l' => $login, 'd' => $name, 'h' => PasswordHasher::hash('Right-pass-77x'),
			'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if ($siteRole !== null)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $accountId, 'u' => $id, 'r' => $siteRole]);
			}

		return $id;
		};

	$owner = $addUser('owner@mp.local', 'Olive Owner', true, null);
	$mel   = $addUser('mel@mp.local', 'Mel Member', false, $keys['basic']);
	$ole   = $addUser('ole@mp.local', 'Ole Outside', false, $keys['basic']);

	// zqma: a site page at its own address and one with a number, a project
	// page needing project.view, one needing its own project permission, a
	// site page whose sheet draws the wrong kind; a plugin.cbs adding to all
	// eight points; a text setting.
	$dir = $mods . '/zqma';
	mkdir($dir . '/pages', 0775, true);
	file_put_contents($dir . '/module.json', $json([
		'id' => 'zqma', 'name' => 'Module ZQMA', 'version' => '1.0.0', 'core' => '0.14.0',
		'settings'    => [['name' => 'zqma_word', 'type' => 'text', 'label' => 'Word', 'max' => 50, 'default' => 'hello <b>']],
		'permissions' => [
			['name' => 'zqma.site.see', 'scope' => 'site', 'label' => 'See ZQ', 'description' => 'See ZQ pages.'],
			['name' => 'zqma.board.see', 'scope' => 'project', 'label' => 'See the board', 'description' => 'See the board.'],
			],
		'pages'       => [
			['path' => '', 'sheet' => 'home.cbs', 'kind' => 'site', 'permission' => 'zqma.site.see', 'title' => 'ZQ home'],
			['path' => 'thing/#', 'sheet' => 'thing.cbs', 'kind' => 'site', 'permission' => 'zqma.site.see', 'title' => 'A thing'],
			['path' => 'open', 'sheet' => 'open.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Open page'],
			['path' => 'board', 'sheet' => 'board.cbs', 'kind' => 'project', 'permission' => 'zqma.board.see', 'title' => 'Board'],
			['path' => 'broken', 'sheet' => 'bad.cbs', 'kind' => 'site', 'permission' => 'zqma.site.see', 'title' => 'Broken'],
			],
		]));
	file_put_contents($dir . '/plugin.cbs', implode("\n", [
		'{on home.blocks}<p class="zqma-home">home</p>{/on}',
		'{on project.tabs}<a href="/zqma" class="zqma-tab">ZQ {$project.name} {$project.archived}</a>{/on}',
		'{on project.sidebar}<p class="zqma-side">side {$project.id} for {$reader.name}</p>{/on}',
		'{on project.after}<p class="zqma-after">after {$project.name}</p>{/on}',
		'{on item.sidebar}<p class="zqma-iside">iside {$item.title} [{$item.level}] {$item.due_on} {$item.done}</p>{/on}',
		'{on item.after}<p class="zqma-iafter">iafter {$item.id} in {$project.id}</p>{/on}',
		'{on person.details}<p class="zqma-person">person {$person.name}</p>{/on}',
		'{on account.tabs}<a href="/zqma" class="zqma-acct">ZQ for {$account.name}</a>{/on}',
		'',
		]));
	file_put_contents($dir . '/pages/home.cbs', '{page site}<article class="zqma-page"><h1>ZQ home</h1><p>for {$reader.name} at {$account.name},'
		. ' at [{$at.id}]</p></article>{/page}' . "\n");
	file_put_contents($dir . '/pages/thing.cbs', '{page site}<article class="zqma-thing"><h1>Thing {$at.id}</h1></article>{/page}' . "\n");
	file_put_contents($dir . '/pages/open.cbs', '{page project}<article class="zqma-open"><h2>Open {$project.name}</h2>'
		. '<p>{$setting.zqma_word}</p></article>{/page}' . "\n");
	file_put_contents($dir . '/pages/board.cbs', '{page project}<article><h2>Board</h2></article>{/page}' . "\n");
	file_put_contents($dir . '/pages/bad.cbs', '{page project}<article><h2>Wrong kind</h2></article>{/page}' . "\n");

	$pdo->prepare('INSERT INTO modules (id, version, state, fingerprint, created_at) VALUES (:i, :v, :s, :f, UTC_TIMESTAMP())')
		->execute(['i' => 'zqma', 'v' => '1.0.0', 's' => 'ready', 'f' => ModuleFolder::walk($dir)['fingerprint']]);
	$pdo->prepare('INSERT INTO account_modules (account_id, module_id, on_at, off_at) VALUES (:a, :m, UTC_TIMESTAMP(), NULL)')
		->execute(['a' => $accountId, 'm' => 'zqma']);

	$switch = static function (bool $on) use ($pdo, $accountId): void
		{
		$pdo->prepare('UPDATE account_modules SET off_at = ' . ($on ? 'NULL' : 'UTC_TIMESTAMP()') . ' WHERE account_id = :a AND module_id = :m')
			->execute(['a' => $accountId, 'm' => 'zqma']);
		};

	/** One request: a fresh container, the account bound, $user logged in. */
	$as = static function (?int $user, ?int $account = null) use ($services, $mods, $accountId): Container
		{
		$c = $services();
		$c->value('modules.dir', $mods);
		$tenant = $c->get(TenantContext::class);
		$tenant->bind($account ?? $accountId);

		if ($user !== null)
			{
			$sessions = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
			$new      = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm1-pages');
			[$rec, $u] = $sessions->find($new->token);
			$c->get(SessionContext::class)->bind($rec, $u);
			}

		return $c;
		};

	// Projects: P1 (Olive's, Mel a Contributor), P2 (Olive's alone).
	$setup  = $as($owner);
	$levels = [['name' => 'Unit', 'plural' => 'Units'], ['name' => 'Lesson', 'plural' => 'Lessons']];
	$p1     = $setup->get(ProjectService::class)->create(['name' => 'P1 & Co', 'levels' => $levels], null);
	$p2     = $setup->get(ProjectService::class)->create(['name' => 'P2', 'levels' => $levels], null);
	$setup->get(MembershipService::class)->add($p1, $mel, $keys['contributor']);
	$item   = $setup->get(ItemService::class)->create($p1, null, ['title' => 'Essay <one>'], [])[0];
	$pdo->prepare('UPDATE items SET due_on = :d, due_at = NULL WHERE id = :i AND account_id = :a')
		->execute(['d' => '2026-11-02', 'i' => $item, 'a' => $accountId]);

	// ===================================================== checks (no drawing)
	$MP = static fn (?int $user, ?int $account = null): ModulePages => $as($user, $account)->get(ModulePages::class);

	$check('checks: a page module.json does not name is 404', $throws(static fn () => $MP($owner)->site('zqma', 'nope'), NotFound::class)
		&& $throws(static fn () => $MP($owner)->site('zqma', 'thing/040'), NotFound::class)
		&& $throws(static fn () => $MP($owner)->site('zqma', 'open'), NotFound::class));
	$check('checks: a module nobody has is 404', $throws(static fn () => $MP($owner)->site('zqmz', ''), NotFound::class));
	$check('checks: another account (zqma not on there) is 404', $throws(static fn () => $MP(null, $otherId)->site('zqma', ''), NotFound::class));
	$check('checks: a site page without its permission is 403', $throws(static fn () => $MP($mel)->site('zqma', ''), Forbidden::class));
	$check('checks: a project the reader cannot see is 404, before the module is looked at',
		$throws(static fn () => $MP($ole)->project($p1, 'zqma', 'open'), NotFound::class)
		&& $throws(static fn () => $MP($mel)->project($p2, 'zqma', 'open'), NotFound::class)
		&& $throws(static fn () => $MP($mel)->project($p2, 'zqmz', 'x'), NotFound::class));
	$check('checks: a project page without the module\'s own project permission is 403',
		$throws(static fn () => $MP($mel)->project($p1, 'zqma', 'board'), Forbidden::class));
	$check('checks: a site page asked for as a project page is 404', $throws(static fn () => $MP($owner)->project($p1, 'zqma', ''), NotFound::class));

	$switch(false);
	$check('checks: switched off, its pages are 404', $throws(static fn () => $MP($owner)->site('zqma', ''), NotFound::class)
		&& $throws(static fn () => $MP($owner)->project($p1, 'zqma', 'open'), NotFound::class));
	$check('checks: ... and index.php\'s accept closure says no', !in_array('zqma', array_column($as($owner)->get('modules.drawn'), 'id'), true));
	$switch(true);
	$check('checks: on again, the accept closure says yes', in_array('zqma', array_column($as($owner)->get('modules.drawn'), 'id'), true));

	// ============================================== drawing (one request)
	$D    = $as($owner);
	$deps = $D->get(Deps::class);
	$pts  = $D->get(ModulePoints::class);

	$r = module_page_site($req('GET', '/zqma', ['module' => 'zqma']), $deps);
	$b = $r->body();
	$check('drawing: the module\'s own site page, inside the site\'s frame, no project header', $r->status === 200
		&& str_contains($b, '<article class="zqma-page">') && preg_match('~<title>[^<]*ZQ home~', $b) === 1 && str_contains($b, '</html>')
		&& !str_contains($b, 'class="project-head"'), substr(strip_tags($b), 0, 300));
	$check('drawing: $reader, $account (escaped) and an empty $at', str_contains($b, 'for Olive Owner at M1 Pages &amp; Co, at []'), $b);

	$r = module_page_site($req('GET', '/zqma/thing/40', ['module' => 'zqma', 'path' => 'thing/40']), $deps);
	$check('drawing: $at.id from the address', $r->status === 200 && str_contains($r->body(), '<h1>Thing 40</h1>'));

	$r = module_page_project($req('GET', '/projects/' . $p1 . '/zqma/open', ['id' => (string) $p1, 'module' => 'zqma', 'path' => 'open']), $deps);
	$b = $r->body();
	$check('drawing: a project page inside the project\'s header and tabs', $r->status === 200 && str_contains($b, 'class="project-head"')
		&& str_contains($b, '<h2>Open P1 &amp; Co</h2>'), substr(strip_tags($b), 0, 300));
	$check('drawing: ... $setting, escaped', str_contains($b, '<p>hello &lt;b&gt;</p>'));
	$check('drawing: ... with what the module adds to project.tabs in the tab bar', preg_match('~<nav class="nav nav-underline"[^>]*>.*?<a href="/zqma" class="zqma-tab">ZQ P1 &amp; Co 0</a>\s*</nav>~s', $b) === 1);
	$check('drawing: ... no core tab is current', !str_contains($b, 'aria-current'));

	$faultsBefore = count($pts->faults());
	$r = module_page_site($req('GET', '/zqma/broken', ['module' => 'zqma', 'path' => 'broken']), $deps);
	$check('drawing: a page whose sheet draws the wrong kind: the frame, 500, and a plain notice', $r->status === 500
		&& str_contains($r->body(), 'This page of Module ZQMA could not be shown') && str_contains($r->body(), '<h1>Broken</h1>'));
	$check('drawing: ... and the reason, naming the file', str_contains(implode(' | ', array_slice($pts->faults(), $faultsBefore)),
		'zqma/pages/bad.cbs'), implode(' | ', $pts->faults()));

	$r = project_show($req('GET', '/projects/' . $p1, ['id' => (string) $p1]), $deps);
	$b = $r->body();
	$check('drawing: the project page draws project.sidebar and project.after with the project', $r->status === 200
		&& str_contains($b, '<p class="zqma-side">side ' . $p1 . ' for Olive Owner</p>') && str_contains($b, '<p class="zqma-after">after P1 &amp; Co</p>')
		&& strpos($b, 'zqma-side') < strpos($b, 'zqma-after'), substr(strip_tags($b), 0, 300));
	$check('drawing: ... and project.tabs', str_contains($b, 'class="zqma-tab"'));

	$r = item_show($req('GET', '/projects/' . $p1 . '/items/' . $item, ['id' => (string) $p1, 'item' => (string) $item]), $deps);
	$b = $r->body();
	$check('drawing: the item page draws item.sidebar with the item (title escaped, level\'s name, due day, not done)', $r->status === 200
		&& str_contains($b, '<p class="zqma-iside">iside Essay &lt;one&gt; [Unit] 2026-11-02 0</p>'), substr(strip_tags($b), 0, 400));
	$check('drawing: ... item.after with the item and the project', str_contains($b, '<p class="zqma-iafter">iafter ' . $item . ' in ' . $p1 . '</p>'));

	$r = person_profile($req('GET', '/people/' . $mel, ['id' => (string) $mel]), $deps);
	$check('drawing: the person\'s page draws person.details', $r->status === 200 && str_contains($r->body(), '<p class="zqma-person">person Mel Member</p>'));

	$r = account_password_form($req('GET', '/account/password'), $deps);
	$check('drawing: the account pages\' tab bar draws account.tabs', $r->status === 200
		&& preg_match('~<a href="/zqma" class="zqma-acct">ZQ for M1 Pages &amp; Co</a>\s*</nav>~', $r->body()) === 1);

	$other = array_values(array_filter($pts->faults(), static fn (string $f): bool => !str_contains($f, 'bad.cbs')));
	$check('drawing: no fault but the broken page\'s', $other === [], implode(' | ', $other));

	// ======================================================= module, checks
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

	$registry = $D->get(ModuleRegistry::class);
	$options  = $D->get(Platform::class)->tableOptions();
	$quiz     = ['path' => 'quiz/#', 'sheet' => 'quiz.cbs', 'kind' => 'site', 'permission' => 'zqmb.quiz.take', 'title' => 'Quiz'];

	$good = $writeModule('zqmb', [
		'permissions' => [['name' => 'zqmb.quiz.take', 'scope' => 'site', 'label' => 'Take', 'description' => 'Take quizzes.']],
		'pages'       => [$quiz],
		], ['pages/quiz.cbs' => '{page site}<article><h1>Quiz {$at.id}</h1></article>{/page}' . "\n"]);
	$c1 = ModuleCheck::check($registry, $good, 'zqmb', [], [], null, $options);
	$check('module: a page entry whose sheet is there and of its kind passes', $c1['faults'] === [], implode(' | ', $c1['faults']));
	$check('module: the review lists the page by its address', ($c1['review']['pages'] ?? null)
		=== ['/zqmb/quiz/{number}: Quiz (needs zqmb.quiz.take)'], json_encode($c1['review']['pages'] ?? null));

	$bad = $writeModule('zqmc', [
		'pages' => [
			['path' => 'gone', 'sheet' => 'gone.cbs', 'kind' => 'site', 'permission' => 'settings.manage', 'title' => 'Gone'],
			['path' => 'here', 'sheet' => 'here.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Here'],
			],
		], ['pages/here.cbs' => '{page site}<article><h1>Here</h1></article>{/page}' . "\n"]);
	$c2 = implode(' | ', ModuleCheck::check($registry, $bad, 'zqmc', [], [], null, $options)['faults']);
	$check('module: a page entry naming a sheet that is not there is refused', str_contains($c2, '`pages` `gone` names pages/gone.cbs, which is not in the module'), $c2);
	$check('module: a page entry of another kind than its sheet is refused', str_contains($c2, '`pages` `here` is a project page, and zqmc/pages/here.cbs draws {page site}'), $c2);

	$c3 = implode(' | ', ModuleCheck::check($registry, $dir, 'zqma', [], [], null, $options)['faults']);
	$check('module: zqma\'s broken page is caught by the check too', str_contains($c3, '`pages` `broken` is a site page, and zqma/pages/bad.cbs draws {page project}'), $c3);

	// TemplatePoints and the template check's rule 9.
	$src = "{{-- @plugins('home.blocks') in a comment --}}\n@plugins('project.after', ['x' => 1])\n@@plugins('item.after')\nme@plugins('x.y')\n"
		. "@plugins (\"account.tabs\")\n@plugins(\$name)\n";
	$check('TemplatePoints: names and lines; comments, @@ and words before @ ignored; a name not written out has none',
		TemplatePoints::inSource($src) === [['name' => 'project.after', 'line' => 2], ['name' => 'account.tabs', 'line' => 5], ['name' => null, 'line' => 6]],
		json_encode(TemplatePoints::inSource($src)));

	$all = ModulePoints::points();
	sort($all);
	$fired = TemplatePoints::fired($basePath, 'default');
	$check('TemplatePoints: the default theme fires every point', array_keys($fired) === $all, json_encode(array_keys($fired)));
	$check('TemplatePoints: ... from the templates step 14 placed them in', ($fired['project.tabs'] ?? []) === ['projects/head']
		&& ($fired['project.sidebar'] ?? []) === ['projects/show'] && ($fired['project.after'] ?? []) === ['projects/show']
		&& ($fired['item.after'] ?? []) === ['items/show'] && ($fired['item.sidebar'] ?? []) === ['items/show']
		&& ($fired['person.details'] ?? []) === ['person-page'] && ($fired['account.tabs'] ?? []) === ['account/nav']
		&& ($fired['home.blocks'] ?? []) === ['home', 'projects/index'], json_encode($fired));
	$check('TemplatePoints: core/templates, the one copy (M3 Part 2), fires every point', array_keys(TemplatePoints::firedIn($basePath . '/core/templates')) === $all);

	// A theme of its own: its home.tpl hides core's; nothing else fires.
	$fake = $tmp . '/site';
	mkdir($fake . '/themes/zz/templates', 0775, true);
	file_put_contents($fake . '/themes/zz/templates/home.tpl', "@plugins('home.blocks')\n");
	mkdir($fake . '/core/templates/projects', 0775, true);
	file_put_contents($fake . '/core/templates/projects/head.tpl', "@plugins('project.tabs', [])\n");
	file_put_contents($fake . '/core/templates/home.tpl', "@plugins('project.after', [])\n");
	// M3 Part 2: a folder themes/default/templates is never read.
	mkdir($fake . '/themes/default/templates', 0775, true);
	file_put_contents($fake . '/themes/default/templates/home.tpl', "@plugins('item.after', [])\n");
	$check('TemplatePoints: a theme\'s own file hides the same name below it; core/templates fills in',
		TemplatePoints::fired($fake, 'zz') === ['home.blocks' => ['home'], 'project.tabs' => ['projects/head']], json_encode(TemplatePoints::fired($fake, 'zz')));

	// "Additions nobody can see" on the Modules page.
	$admin = static fn (Container $c, ?\Closure $fired): ModuleAdminService => new ModuleAdminService(
		$c->get(ModuleRegistry::class), static fn (): \PDO => $c->get(\PDO::class), $c->get(TenantContext::class),
		$c->get(Permissions::class), $c->get(PermissionEngine::class), $c->get(SessionContext::class), $c->get(LoginThrottle::class),
		$c->get(CredentialStore::class), $c->get(ActivityLog::class), $c->get(Logger::class), $c->get(Platform::class), $basePath,
		bfm_core_version(), static fn (): int => $accountId, $fired);

	$ov = $admin($D, static fn (): array => ['home.blocks', 'project.tabs'])->overview();
	$check('unseen: a module adding to points the theme lacks is listed with those points', $ov['unseen'] === [['id' => 'zqma',
		'name' => 'Module ZQMA', 'points' => ['account.tabs', 'item.after', 'item.sidebar', 'person.details', 'project.after', 'project.sidebar']]],
		json_encode($ov['unseen']));
	// The container's own service answers only for the site's first account,
	// so the real closure (services.php's) is given to one made here.
	$check('unseen: with the real default theme nothing is listed', $admin($D, static fn (): array => array_keys(TemplatePoints::fired(
		$basePath, $D->get(\Bfm\Core\Template\ThemeResolver::class)->activeTheme())))->overview()['unseen'] === []);
	$check('unseen: without the theme\'s list, nothing is listed', $admin($D, null)->overview()['unseen'] === []);

	$page = modules_list_page_for_test($D, $admin($D, static fn (): array => ['home.blocks']));
	$check('unseen: the Modules page shows the section', str_contains($page, 'Additions nobody can see')
		&& str_contains($page, 'Module ZQMA') && str_contains($page, 'project.sidebar'));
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

	@unlink($cacheFile);

	foreach (['zqma', 'zqmb', 'zqmc'] as $id)
		{
		$rmTree($basePath . '/storage/cache/sheets/' . $id);
		}

	$rmTree($tmp);
	}

/** The Modules page's HTML through its own template, for a given service. */
function modules_list_page_for_test(Container $c, ModuleAdminService $svc): string
	{
	$overview = $svc->overview();

	return $c->get(\Bfm\Core\Template\Engine::class)->render('admin/modules', [
		'tab'    => 'modules',
		'notice' => null,
		'errors' => [],
		'core'   => $overview['core'],
		'rows'   => $overview['rows'],
		'unseen' => $overview['unseen'],
		'maxZip' => 20,
		]);
	}

echo 'MP ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
