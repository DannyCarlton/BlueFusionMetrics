<?php
declare(strict_types=1);

/**
 * M1 self-test, section AV (M1 Part 13 step 23b): project kinds, end to end
 * in a throwaway account (M1-P13-QUESTIONS-PROPOSED.md, P13-Q1 to Q4, Q6, Q7
 * A). module.json's own refusals are section MJ's.
 *
 *   accept   (child) module zqkd, a note table with a `project` column and two
 *            kinds (Course: Unit, Lesson; Club: Meeting), accepted and
 *            switched on through the Modules page's service; the review lists
 *            both kinds
 *   kinds    (child, as the Owner) ProjectService: the kinds on here in
 *            module.json's order; a new Course starts with Course's level
 *            names; a sub-project takes its parent's kind and level names
 *            (Q2 A); '' makes a plain one; a kind not on here is refused; a
 *            plain project can take a kind's level names by its level_preset;
 *            the Projects page's filter (all, plain, one kind) and each row's
 *            label (Q7 A); the header's kind and label; leaving a kind refused
 *            while a module row (a binned one) names the project, with the
 *            module and the count (Q3 A); allowed once it is gone, logged
 *            project.kind_changed, the level names kept unless asked and
 *            taken when asked (Q4 A); keeping the kind is no change; the real
 *            pages: "New Course" on the Projects page, the form's heading and
 *            hidden kind, the Kind filter, the Setup page's kind form and the
 *            refusal drawn there
 *   off      (child, the module switched off here) the project acts as plain:
 *            no kinds offered, no kind in its header, "Plain" to the filter;
 *            show() still names the kind and the module (Q6 A) and the Setup
 *            page says it is off; keeping it is no change; another kind is
 *            refused; a sub-project still takes the parent's kind
 *   update   (child) a newer zqkd without Club, while a project is a Club:
 *            refused, naming the kind and the count; and the review says so
 *   clear    (parent) ModuleKinds' rules for Part 17: inUse() site-wide,
 *            projectsOf() and clearAccount() for this account only
 *
 * Run by bin/m1-selftest.php in a process of its own; prints FAIL lines and,
 * last, "AV <passed> <failed>". Module id zqkd. Everything is removed at the
 * end, and anything a crashed run left is removed first.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';
require_once $basePath . '/tests/throwaway-accounts.php';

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
use Bfm\Core\Http\Request;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Modules\ModuleAdminService;
use Bfm\Core\Modules\ModuleKinds;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Projects\ProjectRefused;
use Bfm\Core\Projects\ProjectService;

const AV_MODULE   = 'zqkd';
const AV_PASSWORD = 'Right-pass-23b';

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'accept', 'kinds', 'off', 'update'], true))
	{
	echo "usage: m1-kinds.php [accept|kinds|off|update <context file>]\n";
	exit(2);
	}

$pass = 0;
$fail = 0;

$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail, $mode): void
	{
	if ($ok)
		{
		$pass++;
		return;
		}

	$fail++;
	echo '  FAIL  AV ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 700) . ')' : '') . "\n";
	};

$refused = static function (callable $fn): string
	{
	try
		{
		$fn();
		}
	catch (ProjectRefused $e)
		{
		return $e->getMessage();
		}
	catch (\Throwable $e)
		{
		return 'NOT A REFUSAL: ' . get_class($e) . ': ' . $e->getMessage();
		}

	return '';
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

$cfg = bfm_config();

$services = static function () use ($basePath, $cfg): Container
	{
	$c = new Container();
	((require $basePath . '/core/services.php')($cfg))($c);

	return $c;
	};

$writeModule = static function (string $dir, array $files) use ($json): void
	{
	foreach ($files as $path => $content)
		{
		$file = $dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);

		if (!is_dir(dirname($file)))
			{
			mkdir(dirname($file), 0775, true);
			}

		file_put_contents($file, is_array($content) ? $json($content) : $content);
		}
	};

/** A container acting as $user in account $a, with the test's modules folder. */
$as = static function (int $a, int $user, string $mods) use ($services): Container
	{
	$c = $services();
	$c->value('modules.dir', $mods);
	$tenant = $c->get(TenantContext::class);
	$tenant->bind($a);
	$sessions  = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm1-kinds');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

/** The Modules page's service, with the kinds rule (Part 13 step 23b) as services.php wires it. */
$admin = static fn (Container $c, int $a): ModuleAdminService => new ModuleAdminService(
	$c->get(ModuleRegistry::class), static fn (): \PDO => $c->get(\PDO::class), $c->get(TenantContext::class),
	$c->get(Permissions::class), $c->get(PermissionEngine::class), $c->get(SessionContext::class), $c->get(LoginThrottle::class),
	$c->get(CredentialStore::class), $c->get(ActivityLog::class), $c->get(Logger::class), $c->get(Platform::class), dirname(__DIR__),
	bfm_core_version(), static fn (): int => $a, null, null, static fn (string $id): array => $c->get(ModuleKinds::class)->inUse($id));

/** Module zqkd: notes on a project, and two kinds. $club false: version 1.1.0 without Club. */
$zqkd = static function (bool $club = true): array
	{
	$kinds = [['name' => 'zqkd_course', 'label' => 'Course', 'plural' => 'Courses',
		'levels' => [['name' => 'Unit', 'plural' => 'Units'], ['name' => 'Lesson', 'plural' => 'Lessons']]]];

	if ($club)
		{
		$kinds[] = ['name' => 'zqkd_club', 'label' => 'Club', 'plural' => 'Clubs', 'levels' => [['name' => 'Meeting']]];
		}

	return [
		'module.json' => ['id' => AV_MODULE, 'name' => 'Kinds test', 'version' => $club ? '1.0.0' : '1.1.0', 'core' => '0.14.0',
			'kinds' => $kinds],
		'install.cbs' => "{table note\n    words  text 100\n    proj   project\n}\n",
		];
	};

$notes = static function (\PDO $pdo, int $a, int $p): int
	{
	$s = $pdo->prepare('SELECT COUNT(*) FROM m_zqkd_note WHERE account_id = ? AND proj = ?');
	$s->execute([$a, $p]);

	return (int) $s->fetchColumn();
	};

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods'], $ctx['owner']))
		{
		echo 'AV-' . $mode . " 0 1\n";
		exit(1);
		}

	$a     = (int) $ctx['account'];
	$mods  = (string) $ctx['mods'];
	$owner = (int) $ctx['owner'];
	$back  = [];

	try
		{
		if ($mode === 'accept')
			{
			$c    = $as($a, $owner, $mods);
			$done = null;
			$why  = '';

			try
				{
				$done = $admin($c, $a)->accept(AV_MODULE, AV_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts zqkd with its two kinds', ($done['id'] ?? '') === AV_MODULE, $why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, $owner, $mods), $a)->switchOn(AV_MODULE) === true);
			}
		elseif ($mode === 'update')
			{
			$c   = $as($a, $owner, $mods);
			$why = '';

			try
				{
				$admin($c, $a)->accept(AV_MODULE, AV_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('update: files that take back Club while a project is a Club are refused, naming it and the count (P13-Q6 A)',
				str_contains($why, '`kinds` no longer has `zqkd_club`, and 1 project on the site is of that kind'), $why);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/items.php';
			require_once $basePath . '/core/pages/projects.php';

			$c    = $as($a, $owner, $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$ps   = $c->get(ProjectService::class);
			$app  = (string) ($cfg['app']['url'] ?? '');

			$req  = static fn (string $method, string $path, array $query = [], array $post = [], array $route = []): Request => (new Request($method,
				$path, $query, $post, ['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm1-kinds'], [], $app))
				->withRouteParams($route);
			$page = static function (callable $fn): array
				{
				try
					{
					$r = $fn();

					return ['status' => $r->status, 'body' => $r->body(), 'thrown' => ''];
					}
				catch (\Throwable $e)
					{
					return ['status' => 0, 'body' => '', 'thrown' => get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':'
						. $e->getLine()];
					}
				};
			$levels = static fn (int $id): array => array_column($c->get(\Bfm\Core\Projects\ProjectLevelStore::class)->forProject($id), 'name');
			$kindOf = static function (int $id) use ($pdo, $a): ?string
				{
				$s = $pdo->prepare('SELECT kind FROM projects WHERE account_id = ? AND id = ?');
				$s->execute([$a, $id]);
				$k = $s->fetchColumn();

				return $k === false || $k === null ? null : (string) $k;
				};

			if ($mode === 'kinds')
				{
				$check('kinds: the kinds on here, in module.json\'s order', array_keys($ps->kinds()) === ['zqkd_course', 'zqkd_club'],
					json_encode(array_keys($ps->kinds())));

				$course = $ps->create(['name' => 'Algebra 1', 'kind' => 'zqkd_course'], null);
				$check('kinds: a new Course is a Course and starts with Course\'s level names', $kindOf($course) === 'zqkd_course'
					&& $levels($course) === ['Unit', 'Lesson'], json_encode([$kindOf($course), $levels($course)]));

				$unit = $ps->create(['name' => 'Unit one'], $course);
				$check('kinds: a sub-project takes its parent\'s kind and level names (P13-Q2 A)', $kindOf($unit) === 'zqkd_course'
					&& $levels($unit) === ['Unit', 'Lesson'], json_encode([$kindOf($unit), $levels($unit)]));

				$aside = $ps->create(['name' => 'Staff notes', 'kind' => ''], $course);
				$check('kinds: \'\' makes a plain one, inside a Course too', $kindOf($aside) === null);

				$why = $refused(static fn () => $ps->create(['name' => 'Nope', 'kind' => 'zqkd_nope'], null));
				$check('kinds: a kind not on here is refused', str_contains($why, 'That kind of project is not available'), $why);

				$plain = $ps->create(['name' => 'Garden', 'kind' => '', 'level_preset' => ProjectService::KIND_LEVELS . 'zqkd_club'], null);
				$check('kinds: a plain project can start from a kind\'s level names', $kindOf($plain) === null && $levels($plain) === ['Meeting'],
					json_encode($levels($plain)));

				$club = $ps->create(['name' => 'Chess', 'kind' => 'zqkd_club'], null);

				$ids = static fn (?string $k): array => array_column($ps->tree($k), 'id');
				$check('kinds: the filter: one kind shows only its projects (P13-Q7 A)', $ids('zqkd_course') === [$course, $unit],
					json_encode($ids('zqkd_course')));
				$check('kinds: ... plain ones only', !in_array($course, $ids(''), true) && in_array($aside, $ids(''), true)
					&& in_array($plain, $ids(''), true) && !in_array($club, $ids(''), true));
				$check('kinds: ... all of them', array_diff([$course, $unit, $aside, $plain, $club], $ids(null)) === []);

				$rows = array_column($ps->tree(null), 'kindLabel', 'id');
				$check('kinds: each row says its kind\'s label', ($rows[$course] ?? '') === 'Course' && ($rows[$club] ?? '') === 'Club'
					&& array_key_exists($plain, $rows) && $rows[$plain] === null, json_encode($rows));

				$head = $ps->head($course);
				$check('kinds: the header has the kind and its label', $head['kind'] === 'zqkd_course' && $head['kindLabel'] === 'Course');

				// A binned note names the Course: leaving the kind is refused (P13-Q3 A).
				$pdo->prepare('INSERT INTO m_zqkd_note (account_id, words, proj, added_by_id, created_at, updated_at, deleted_at)'
					. ' VALUES (?, ?, ?, ?, NOW(), NOW(), NOW())')->execute([$a, 'In the bin', $course, $owner]);
				$why = $refused(static fn () => $ps->setKind($course, 'zqkd_club'));
				// Step 24g worded the reason for the project's kind: "course" on a Course (P14-Q4 A).
				$check('kinds: leaving a kind is refused while a module row names the project, binned ones too, with the module and the count',
					$why === 'This course holds 1 row of Kinds test\'s (the bin counts), so it stays a Course while it is there.', $why);
				$why = $refused(static fn () => $ps->setKind($course, ''));
				$check('kinds: ... to plain too', str_contains($why, 'holds 1 row of Kinds test\'s'), $why);
				$check('kinds: ... and nothing changed', $kindOf($course) === 'zqkd_course');

				$pdo->prepare('DELETE FROM m_zqkd_note WHERE account_id = ? AND proj = ?')->execute([$a, $course]);
				$check('kinds: with the row gone it changes, keeping its level names (P13-Q4 A)', $ps->setKind($course, 'zqkd_club') === true
					&& $kindOf($course) === 'zqkd_club' && $levels($course) === ['Unit', 'Lesson']);

				$s = $pdo->prepare("SELECT details FROM activity_log WHERE account_id = ? AND action = 'project.kind_changed' AND target_id = ? ORDER BY id");
				$s->execute([$a, $course]);
				$line = (array) json_decode((string) ($s->fetchAll(\PDO::FETCH_COLUMN)[0] ?? '{}'), true);
				$check('kinds: ... logged project.kind_changed, from and to', ($line['from'] ?? '') === 'zqkd_course' && ($line['to'] ?? '') === 'zqkd_club'
					&& array_key_exists('levels_to', $line) && $line['levels_to'] === null, json_encode($line));

				$check('kinds: back to Course, taking its level names when asked', $ps->setKind($course, 'zqkd_course', true) === true
					&& $levels($course) === ['Unit', 'Lesson'] && $ps->setKind($plain, 'zqkd_course', true) === true && $levels($plain) === ['Unit', 'Lesson'],
					json_encode([$levels($course), $levels($plain)]));
				$check('kinds: keeping the kind is no change', $ps->setKind($course, 'zqkd_course') === false);
				$why = $refused(static fn () => $ps->setKind($course, 'zqkd_nope'));
				$check('kinds: a kind not on here is refused on the Setup page too', str_contains($why, 'not available'), $why);
				$check('kinds: plain again, while nothing of the module is in it', $ps->setKind($plain, '') === true && $kindOf($plain) === null);

				// ------------------------------------------------------ the pages
				$r = $page(static fn () => projects_index($req('GET', '/projects'), $deps));
				$check('pages: the Projects page has "New Course" and "New Club" beside "New project", and the Kind filter', $r['status'] === 200
					&& preg_match('~/projects/new\?kind=zqkd_course">(?:<svg class="bi"[^>]*><use[^>]*></use></svg>)?New Course</a>~', $r['body']) === 1 && preg_match('~>(?:<svg class="bi"[^>]*><use[^>]*></use></svg>)?New Club</a>~', $r['body']) === 1
					&& str_contains($r['body'], 'name="kind"') && str_contains($r['body'], '>Courses</option>'), $r['thrown']);

				$r = $page(static fn () => projects_index($req('GET', '/projects', ['kind' => 'zqkd_club']), $deps));
				$tree = (string) strstr((string) strstr($r['body'], '<ul class="ptree">'), '</ul>', true);
				$check('pages: ?kind=zqkd_club lists the Club, not the Course, and keeps Clubs chosen', $r['status'] === 200 && str_contains($tree, 'Chess')
					&& !str_contains($tree, 'Algebra 1') && str_contains($r['body'], 'value="zqkd_club" selected'), $r['thrown'] ?: $tree);

				$r = $page(static fn () => project_new_form($req('GET', '/projects/new', ['kind' => 'zqkd_course']), $deps));
				$check('pages: "New Course" is the form\'s heading, with the kind and Course\'s level names first', $r['status'] === 200
					&& str_contains($r['body'], '<h1>New Course</h1>') && str_contains($r['body'], 'name="kind" value="zqkd_course"')
					&& str_contains($r['body'], 's own (Unit, Lesson)</option>'), $r['thrown'] ?: substr($r['body'], 0, 300));

				$r = $page(static fn () => project_new_form($req('GET', '/projects/new', ['kind' => 'zqkd_nope']), $deps));
				$check('pages: ?kind= of a kind not on here answers 404', str_contains($r['thrown'], 'NotFound'), $r['thrown']);

				$r = $page(static fn () => project_new_form($req('GET', '/projects/new', ['parent' => (string) $course]), $deps));
				$check('pages: a sub-project\'s form inside a Course says "New Course" and sends no kind (it takes the parent\'s)',
					$r['status'] === 200 && str_contains($r['body'], '<h1>New Course</h1>') && !str_contains($r['body'], 'name="kind"'), $r['thrown']);

				$r = $page(static fn () => project_setup_form($req('GET', '/projects/' . $course . '/setup', [], [], ['id' => (string) $course]), $deps));
				$check('pages: the Setup page has the kind form, Course chosen, and the level box', $r['status'] === 200
					&& str_contains($r['body'], '<legend>Kind</legend>') && str_contains($r['body'], 'value="zqkd_course" selected')
					&& str_contains($r['body'], 'name="use_levels"'), $r['thrown']);

				$pdo->prepare('INSERT INTO m_zqkd_note (account_id, words, proj, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())')
					->execute([$a, 'Two', $course, $owner]);
				$pdo->prepare('INSERT INTO m_zqkd_note (account_id, words, proj, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())')
					->execute([$a, 'Three', $course, $owner]);
				$r = $page(static fn () => project_setup($req('POST', '/projects/' . $course . '/setup', [], ['part' => 'kind', 'kind' => ''],
					['id' => (string) $course]), $deps));
				$check('pages: the kind form\'s refusal is drawn on the Setup page, the count in it', $r['status'] === 200
					&& str_contains($r['body'], 'holds 2 rows of Kinds test') && str_contains($r['body'], 'value="" selected'), $r['thrown']);
				$check('pages: ... nothing changed', $kindOf($course) === 'zqkd_course');

				// P13-Q4 A through the Setup page's own post (23f): the box left
				// unticked keeps the level names, ticked takes the kind's. Garden
				// ends plain again, so the clear section's counts stand.
				$setupPost = static fn (array $post) => $page(static fn () => project_setup($req('POST', '/projects/' . $plain . '/setup', [],
					['part' => 'kind'] + $post, ['id' => (string) $plain]), $deps));
				$before = $levels($plain);
				$r = $setupPost(['kind' => 'zqkd_club']);
				$check('pages: the Setup page\'s kind form, box unticked: Garden is a Club and keeps its level names (P13-Q4 A)',
					$r['thrown'] === '' && $kindOf($plain) === 'zqkd_club' && $levels($plain) === $before && $before !== ['Meeting'],
					$r['thrown'] ?: json_encode([$kindOf($plain), $levels($plain)]));
				$r = $setupPost(['kind' => '']);
				$r = $setupPost(['kind' => 'zqkd_club', 'use_levels' => '1']);
				$check('pages: ... box ticked: it takes Club\'s level names', $r['thrown'] === '' && $kindOf($plain) === 'zqkd_club'
					&& $levels($plain) === ['Meeting'], $r['thrown'] ?: json_encode([$kindOf($plain), $levels($plain)]));
				$r = $setupPost(['kind' => '']);
				$check('pages: ... and back to plain, keeping them', $r['thrown'] === '' && $kindOf($plain) === null && $levels($plain) === ['Meeting'],
					$r['thrown'] ?: json_encode([$kindOf($plain), $levels($plain)]));

				$back = ['course' => $course, 'unit' => $unit, 'club' => $club, 'plain' => $plain];
				}
			else
				{
				// off: the module was switched off here by the parent.
				$course = (int) $ctx['course'];
				$club   = (int) $ctx['club'];

				$check('off: no kind is offered', $ps->kinds() === []);
				$head = $ps->head($course);
				$check('off: the header has no kind (a sheet reads nothing)', $head['kind'] === null && $head['kindLabel'] === null);
				$labels = array_column($ps->tree(null), 'kindLabel', 'id');
				$check('off: the Course counts as plain to the filter, with no label', in_array($course, array_column($ps->tree(''), 'id'), true)
					&& array_key_exists($course, $labels) && $labels[$course] === null, json_encode($labels));
				$info = $ps->show($course)['kindInfo'];
				$check('off: show() still names the kind and its module, off (P13-Q6 A)', ($info['label'] ?? '') === 'Course'
					&& ($info['moduleName'] ?? '') === 'Kinds test' && ($info['on'] ?? true) === false, json_encode($info));
				$check('off: the stored kind is kept', $kindOf($course) === 'zqkd_course');
				$check('off: keeping it is no change', $ps->setKind($course, 'zqkd_course') === false);
				$why = $refused(static fn () => $ps->setKind($club, 'zqkd_course'));
				$check('off: another of its kinds is refused', str_contains($why, 'not available'), $why);
				$sub = $ps->create(['name' => 'Unit two'], $course);
				$check('off: a sub-project still takes its parent\'s kind', $kindOf($sub) === 'zqkd_course');

				$r = $page(static fn () => project_setup_form($req('GET', '/projects/' . $course . '/setup', [], [], ['id' => (string) $course]), $deps));
				$check('off: the Setup page says "Course: Kinds test is off" and keeps it chosen', $r['status'] === 200
					&& str_contains($r['body'], 'Course: Kinds test is off for this account') && str_contains($r['body'], 'value="zqkd_course" selected')
					&& str_contains($r['body'], '(its module is off)'), $r['thrown']);
				$r = $page(static fn () => projects_index($req('GET', '/projects'), $deps));
				$check('off: the Projects page has no "New Course" and no Kind filter', $r['status'] === 200
					&& !str_contains($r['body'], 'New Course') && !str_contains($r['body'], 'id="kind-filter"'), $r['thrown']);
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	if ($back !== [])
		{
		echo 'CTX ' . json_encode($back) . "\n";
		}

	echo 'AV-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-av-' . bin2hex(random_bytes(4));
$mods = $tmp . DIRECTORY_SEPARATOR . 'modules';
mkdir($mods, 0775, true);

/** Run this file again as a child: its checks are counted here. A line starting CTX is handed back, not printed. */
$child = static function (string $which, array $context) use ($tmp, $json, $check, &$pass, &$fail): ?array
	{
	$file = $tmp . DIRECTORY_SEPARATOR . 'context-' . $which . '.json';
	file_put_contents($file, $json($context));

	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg(__FILE__) . ' ' . $which . ' ' . escapeshellarg($file) . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AAV-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m1-kinds.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return null;
		}

	$back = [];

	foreach (array_slice($out, 0, -1) as $line)
		{
		if (str_starts_with($line, 'CTX '))
			{
			$back = (array) json_decode(substr($line, 4), true);
			continue;
			}

		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];

	return $back;
	};

$c   = $services();
$pdo = $c->get(\PDO::class);

$one = static function (string $sql, array $p = []) use ($pdo): mixed
	{
	$s = $pdo->prepare($sql);
	$s->execute($p);

	return $s->fetchColumn();
	};

$clear = static function () use ($pdo): void
	{
	$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqkd\\_%'")
		->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id = 'zqkd'");
		}

	$pdo->exec("DELETE FROM modules WHERE id = 'zqkd'");
	$pdo->exec("UPDATE projects SET kind = NULL WHERE kind LIKE 'zqkd\\_%'");
	};

try
	{
	$clear();

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M1 Kinds', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
		. ' VALUES (:a, :l, :d, :h, :lim, 1, 1, NOW())')->execute(['a' => $a, 'l' => 'owen@av.local', 'd' => 'Owen Owner',
		'h' => PasswordHasher::hash(AV_PASSWORD), 'lim' => $keys['full']]);
	$owner = (int) $pdo->lastInsertId();
	$ctx   = ['account' => $a, 'mods' => $mods, 'owner' => $owner];

	$writeModule($mods . DIRECTORY_SEPARATOR . AV_MODULE, $zqkd());

	if ($child('accept', $ctx) === null)
		{
		throw new \RuntimeException('zqkd was not accepted and switched on, so its kinds cannot be checked');
		}

	$made = $child('kinds', $ctx);

	if ($made === null || !isset($made['course'], $made['club']))
		{
		throw new \RuntimeException('the kinds child handed back no projects');
		}

	$c->get(TenantContext::class)->bind($a);

	// ------------------------------------------------------------- update
	// Club is in use (the Chess project), so a version without it is refused.
	$rmTree($mods . DIRECTORY_SEPARATOR . AV_MODULE);
	$writeModule($mods . DIRECTORY_SEPARATOR . AV_MODULE, $zqkd(false));
	$child('update', $ctx);
	$rmTree($mods . DIRECTORY_SEPARATOR . AV_MODULE);
	$writeModule($mods . DIRECTORY_SEPARATOR . AV_MODULE, $zqkd());

	// ---------------------------------------------------------------- off
	$pdo->prepare("UPDATE account_modules SET off_at = NOW() WHERE account_id = ? AND module_id = 'zqkd'")->execute([$a]);
	$child('off', $ctx + $made);
	$pdo->prepare("UPDATE account_modules SET off_at = NULL WHERE account_id = ? AND module_id = 'zqkd'")->execute([$a]);

	// -------------------------------------------------------------- clear
	// Part 17's rules (P13-Q6 A), on ModuleKinds itself: another account's
	// project of a kind counts for removal, and is left alone by this
	// account's "Delete its data".
	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M1 Kinds other', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$b = (int) $pdo->lastInsertId();
	bfm_selftest_seed($pdo, $b);
	$pdo->prepare("INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at, kind) VALUES (?, NULL, 'Elsewhere', '', NULL,"
		. " NOW(), 'zqkd_course')")->execute([$b]);

	$k   = $c->get(ModuleKinds::class);
	$use = $k->inUse('zqkd');
	$check('clear: inUse() counts every account\'s projects, by kind (removal is refused while it is not [])', ($use['zqkd_course'] ?? 0) === 4
		&& ($use['zqkd_club'] ?? 0) === 1, json_encode($use));
	$list = array_column($k->projectsOf('zqkd'), 'name');
	sort($list);
	$check('clear: projectsOf() lists this account\'s only, by name', $list === ['Algebra 1', 'Chess', 'Unit one', 'Unit two'], json_encode($list));
	$gone = $k->clearAccount('zqkd');
	$check('clear: clearAccount() makes them plain and says which', count($gone) === 4
		&& (int) $one("SELECT COUNT(*) FROM projects WHERE account_id = ? AND kind IS NOT NULL", [$a]) === 0
		&& (int) $one("SELECT COUNT(*) FROM projects WHERE account_id = ? AND kind = 'zqkd_course'", [$b]) === 1);
	$check('clear: the module\'s own rows are not its business (Part 17 deletes them)', $notes($pdo, $a, (int) $made['course']) === 2);
	$check('clear: inUse() after: only the other account\'s', $k->inUse('zqkd') === ['zqkd_course' => 1], json_encode($k->inUse('zqkd')));
	$check('clear: a module id is checked before it reaches SQL', (static function () use ($k): bool
		{
		try
			{
			$k->inUse("zq'kd");
			}
		catch (\InvalidArgumentException)
			{
			return true;
			}

		return false;
		})());
	}
catch (\Throwable $e)
	{
	if ($pdo->inTransaction())
		{
		$pdo->rollBack();
		}

	$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}
finally
	{
	try
		{
		$clear();

		foreach (array_filter([$a ?? null, $b ?? null]) as $id)
			{
			bfm_selftest_purge($pdo, (int) $id);
			$pdo->prepare('DELETE FROM accounts WHERE id = ?')->execute([(int) $id]);
			}
		}
	catch (\Throwable $e)
		{
		$check('cleaned up', false, get_class($e) . ': ' . $e->getMessage());
		}

	$rmTree($tmp);
	$check('nothing left: no zqkd table, module row, project of its kinds or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqkd\\_%'") === 0 && (int) $one("SELECT COUNT(*) FROM modules WHERE id = 'zqkd'") === 0
		&& (int) $one("SELECT COUNT(*) FROM projects WHERE kind LIKE 'zqkd\\_%'") === 0 && !is_dir($tmp));
	}

echo 'AV ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
