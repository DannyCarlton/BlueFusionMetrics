<?php
declare(strict_types=1);

/**
 * M2 self-test, section SK (M2 Part 2 step 2g, P-1 A): a project of one
 * module's kind inside a project of another's, through the real page
 * functions, in a throwaway account. Check names start SK.
 *
 * P-1 A asks that a project page offer "Add a <kind> inside it" for every
 * kind on here, beside the plain one. That was built in M1 Part 13 step 23b
 * (P13-Q2 A: the plain button keeps the parent's kind; one button per other
 * kind on here; "plain" when the project has a kind), in both copies of
 * projects/show.tpl, and ProjectService::create() takes any kind on here for
 * a sub-project; section AV tested only a sub-project taking its parent's
 * kind. This section proves the nesting P-1 is about, across two modules, as
 * Learning's Course and Records' School year will be (M2 Parts 3 and 8):
 *
 *   accept  (child) modules zqny (kind School year: Task) and zqnc (kind
 *           Course: Unit, Lesson), accepted and switched on through the
 *           Modules page's service
 *   pages   (child, as the Owner) a School year's page offers "New School
 *           year inside it" (no kind sent: the parent's), "New Course inside
 *           it" and "New plain project inside it", and no second School year
 *           button; the form ?parent=<year>&kind=<course> is "New Course",
 *           inside the year, sending the kind, with Course's level names
 *           first; its post makes a Course inside the School year with
 *           Course's level names; the Course's own page offers the School year
 *           the other way round; a sub-project of the Course with no kind is
 *           a Course; a plain project's page offers both kinds and no "plain"
 *           button; a kind not on here, under a parent, answers 404 on the
 *           form and is refused by the service
 *   off     (child, zqnc switched off here) the School year's page no longer
 *           offers Course, still offers School year and plain; the form
 *           ?kind=<course> under it answers 404; the service refuses it
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "SK <passed> <failed>". Module ids zqny, zqnc. Everything is removed
 * at the end, and anything a crashed run left is removed first.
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

const SK_PASSWORD = 'Right-pass-m2p2g';
const SK_MODULES  = ['zqny', 'zqnc'];

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'accept', 'pages', 'off'], true))
	{
	echo "usage: m2-sub-kinds.php [accept|pages|off <context file>]\n";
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
	echo '  FAIL  SK ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 700) . ')' : '') . "\n";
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
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-sub-kinds');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

/** The Modules page's service, with the kinds rule as services.php wires it (as section AV makes it). */
$admin = static fn (Container $c, int $a): ModuleAdminService => new ModuleAdminService(
	$c->get(ModuleRegistry::class), static fn (): \PDO => $c->get(\PDO::class), $c->get(TenantContext::class),
	$c->get(Permissions::class), $c->get(PermissionEngine::class), $c->get(SessionContext::class), $c->get(LoginThrottle::class),
	$c->get(CredentialStore::class), $c->get(ActivityLog::class), $c->get(Logger::class), $c->get(Platform::class), dirname(__DIR__),
	bfm_core_version(), static fn (): int => $a, null, null, static fn (string $id): array => $c->get(ModuleKinds::class)->inUse($id));

/** The two modules: a School year kind (as Records' will be) and a Course kind (as Learning's will be). */
$module = static fn (string $id): array => [
	'module.json' => ['id' => $id, 'name' => $id === 'zqny' ? 'Years test' : 'Courses test', 'version' => '1.0.0', 'core' => '0.14.0',
		'kinds' => [$id === 'zqny'
			? ['name' => 'zqny_year', 'label' => 'School year', 'plural' => 'School years', 'levels' => [['name' => 'Task', 'plural' => 'Tasks']]]
			: ['name' => 'zqnc_course', 'label' => 'Course', 'plural' => 'Courses',
				'levels' => [['name' => 'Unit', 'plural' => 'Units'], ['name' => 'Lesson', 'plural' => 'Lessons']]]]],
	'install.cbs' => "{table note\n    words  text 100\n}\n",
	];

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods'], $ctx['owner']))
		{
		echo 'SK-' . $mode . " 0 1\n";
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
			foreach (SK_MODULES as $id)
				{
				$done = null;
				$why  = '';

				try
					{
					$done = $admin($as($a, $owner, $mods), $a)->accept($id, SK_PASSWORD, '192.0.2.10');
					}
				catch (\Throwable $e)
					{
					$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
					}

				$check('the Modules page\'s service accepts ' . $id . ' with its kind', ($done['id'] ?? '') === $id, $why !== '' ? $why : json_encode($done));
				$check('... and switches it on', $admin($as($a, $owner, $mods), $a)->switchOn($id) === true);
				}
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/items.php';
			require_once $basePath . '/core/pages/discussions.php';
			require_once $basePath . '/core/pages/projects.php';

			$c    = $as($a, $owner, $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$ps   = $c->get(ProjectService::class);
			$app  = (string) ($cfg['app']['url'] ?? '');

			$req  = static fn (string $method, string $path, array $query = [], array $post = [], array $route = []): Request => (new Request($method,
				$path, $query, $post, ['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-sub-kinds'], [], $app))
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
			$show = static fn (int $id): array => $page(static fn () => project_show($req('GET', '/projects/' . $id, [], [], ['id' => (string) $id]), $deps));
			$levels = static fn (int $id): array => array_column($c->get(\Bfm\Core\Projects\ProjectLevelStore::class)->forProject($id), 'name');
			$row = static function (int $id) use ($pdo, $a): array
				{
				$s = $pdo->prepare('SELECT kind, parent_id FROM projects WHERE account_id = ? AND id = ?');
				$s->execute([$a, $id]);
				$r = $s->fetch(\PDO::FETCH_ASSOC) ?: [];

				return ['kind' => $r['kind'] ?? null, 'parent' => isset($r['parent_id']) ? (int) $r['parent_id'] : null];
				};
			/** The "inside it" buttons of a project page, each "<query> => <label>", in the page's order. */
			$buttons = static function (string $body, int $id): array
				{
				preg_match_all('~/projects/new\?parent=' . $id . '((?:&amp;kind=[a-z0-9_]+)?)">(?:<svg class="bi"[^>]*><use[^>]*></use></svg>)?New ([^<]+) inside it</a>~', $body, $m, PREG_SET_ORDER);

				return array_map(static fn (array $x): string => ($x[1] === '' ? '(none)' : substr($x[1], strlen('&amp;kind='))) . ' => ' . $x[2], $m);
				};

			if ($mode === 'pages')
				{
				$kinds = array_keys($ps->kinds());
				sort($kinds);
				$check('pages: both modules\' kinds are on here', $kinds === ['zqnc_course', 'zqny_year'], json_encode($kinds));

				$year = $ps->create(['name' => '2026-27', 'kind' => 'zqny_year'], null);
				$check('pages: a new School year is one, with its level names', $row($year)['kind'] === 'zqny_year' && $levels($year) === ['Task'],
					json_encode([$row($year), $levels($year)]));

				// ------------------------------------- the School year's page (P-1 A)
				$r = $show($year);
				$b = $buttons($r['body'], $year);
				$check('pages: a School year\'s page offers a School year (the parent\'s kind, none sent), a Course and a plain project inside it',
					$r['status'] === 200 && $b === ['(none) => School year', 'zqnc_course => Course', 'plain => plain project'],
					$r['thrown'] ?: json_encode($b));
				$check('pages: ... and no second School year button', !str_contains($r['body'], 'kind=zqny_year"'));

				// ---------------------------------------------------------- the form
				$r = $page(static fn () => project_new_form($req('GET', '/projects/new', ['parent' => (string) $year, 'kind' => 'zqnc_course']), $deps));
				$check('pages: "New Course inside it" opens "New Course" inside the School year, sending the kind', $r['status'] === 200
					&& str_contains($r['body'], '<h1>New Course</h1>') && str_contains($r['body'], 'Inside "2026-27"')
					&& str_contains($r['body'], 'name="parent" value="' . $year . '"') && str_contains($r['body'], 'name="kind" value="zqnc_course"'),
					$r['thrown'] ?: substr($r['body'], 0, 400));
				$check('pages: ... with Course\'s own level names offered first', str_contains($r['body'], 's own (Unit, Lesson)</option>'),
					substr((string) strstr($r['body'], 'level_preset'), 0, 400));

				// What the form posts with its defaults (projects_blank_values for a sub-project), the kind and Course's level names chosen.
				$r = $page(static fn () => project_create($req('POST', '/projects/new', [], ['parent' => (string) $year, 'name' => 'Algebra 1',
					'description' => '', 'start_on' => '', 'due_on' => '', 'priority' => '2', 'color' => '', 'visibility' => 'members',
					'kind' => 'zqnc_course', 'level_preset' => ProjectService::KIND_LEVELS . 'zqnc_course', 'status_preset' => '', 'tag_preset' => '']),
					$deps));
				$s = $pdo->prepare('SELECT id FROM projects WHERE account_id = ? AND parent_id = ? AND name = ?');
				$s->execute([$a, $year, 'Algebra 1']);
				$course = (int) $s->fetchColumn();
				$said   = preg_match('~class="alert alert-danger"[^>]*>\s*<p>(.*?)</p>~s', $r['body'], $em) === 1 ? 'refused: ' . $em[1] : '';
				$check('pages: its post makes a Course inside the School year', $r['thrown'] === '' && $course > 0
					&& $row($course) === ['kind' => 'zqnc_course', 'parent' => $year], $r['thrown'] ?: ($said ?: json_encode($row($course))));

				if ($course === 0)
					{
					throw new \RuntimeException('no Course was made inside the School year, so the rest cannot be checked');
					}
				$check('pages: ... with Course\'s level names, not the School year\'s', $levels($course) === ['Unit', 'Lesson'], json_encode($levels($course)));
				$check('pages: ... and the answer sends the browser on (a redirect, to the new Course\'s page)', $r['status'] >= 300 && $r['status'] < 400,
					json_encode(['status' => $r['status']]));

				// ----------------------------------------- the Course's page, the other way
				$r = $show($course);
				$b = $buttons($r['body'], $course);
				$check('pages: the Course\'s page offers a Course (none sent), a School year and a plain project inside it',
					$r['status'] === 200 && $b === ['(none) => Course', 'zqny_year => School year', 'plain => plain project'],
					$r['thrown'] ?: json_encode($b));

				$unit = $ps->create(['name' => 'Unit 1'], $course);
				$check('pages: a sub-project of the Course, no kind sent, is a Course (P13-Q2 A), not its grandparent\'s School year',
					$row($unit) === ['kind' => 'zqnc_course', 'parent' => $course] && $levels($unit) === ['Unit', 'Lesson'],
					json_encode([$row($unit), $levels($unit)]));

				$term = $ps->create(['name' => 'Summer term', 'kind' => 'zqny_year'], $course);
				$check('pages: the service makes a School year inside a Course too, with its own level names', $row($term)['kind'] === 'zqny_year'
					&& $levels($term) === ['Task'], json_encode([$row($term), $levels($term)]));

				// ------------------------------------------------- a plain project's page
				$plain = $ps->create(['name' => 'Garden', 'kind' => ''], null);
				$r = $show($plain);
				$b = $buttons($r['body'], $plain);
				$offered = array_slice($b, 1);
				sort($offered);
				$check('pages: a plain project\'s page offers a plain one (none sent) and both kinds inside it, and no "plain" button',
					$r['status'] === 200 && ($b[0] ?? '') === '(none) => project' && $offered === ['zqnc_course => Course', 'zqny_year => School year']
					&& !str_contains($r['body'], 'kind=plain"'), $r['thrown'] ?: json_encode($b));

				// ------------------------------------------------------- refusals
				$r = $page(static fn () => project_new_form($req('GET', '/projects/new', ['parent' => (string) $year, 'kind' => 'zqzz_nope']), $deps));
				$check('pages: ?kind= of a kind not on here, under a parent, answers 404', str_contains($r['thrown'], 'NotFound'), $r['thrown']);
				$why = $refused(static fn () => $ps->create(['name' => 'Nope', 'kind' => 'zqzz_nope'], $year));
				$check('pages: ... and the service refuses it', str_contains($why, 'is not available'), $why);

				$back = ['year' => $year, 'course' => $course];
				}
			else
				{
				// off: zqnc was switched off here by the parent.
				$year = (int) $ctx['year'];

				$r = $show($year);
				$b = $buttons($r['body'], $year);
				$check('off: the School year\'s page no longer offers a Course; School year and plain stay',
					$r['status'] === 200 && $b === ['(none) => School year', 'plain => plain project'], $r['thrown'] ?: json_encode($b));

				$r = $page(static fn () => project_new_form($req('GET', '/projects/new', ['parent' => (string) $year, 'kind' => 'zqnc_course']), $deps));
				$check('off: the form ?kind=<the Course> under it answers 404', str_contains($r['thrown'], 'NotFound'), $r['thrown']);

				$why = $refused(static fn () => $ps->create(['name' => 'Off course', 'kind' => 'zqnc_course'], $year));
				$check('off: the service refuses a Course inside it', str_contains($why, 'is not available'), $why);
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

	echo 'SK-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-sk-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\ASK-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-sub-kinds.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()"
		. " AND (table_name LIKE 'm\\_zqny\\_%' OR table_name LIKE 'm\\_zqnc\\_%')")->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id IN ('zqny', 'zqnc')");
		}

	$pdo->exec("DELETE FROM modules WHERE id IN ('zqny', 'zqnc')");
	$pdo->exec("UPDATE projects SET kind = NULL WHERE kind LIKE 'zqny\\_%' OR kind LIKE 'zqnc\\_%'");
	};

try
	{
	$clear();

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Sub-kinds', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
		. ' VALUES (:a, :l, :d, :h, :lim, 1, 1, NOW())')->execute(['a' => $a, 'l' => 'owen@sk.local', 'd' => 'Owen Owner',
		'h' => PasswordHasher::hash(SK_PASSWORD), 'lim' => $keys['full']]);
	$owner = (int) $pdo->lastInsertId();
	$ctx   = ['account' => $a, 'mods' => $mods, 'owner' => $owner];

	foreach (SK_MODULES as $id)
		{
		$writeModule($mods . DIRECTORY_SEPARATOR . $id, $module($id));
		}

	if ($child('accept', $ctx) === null)
		{
		throw new \RuntimeException('zqny and zqnc were not accepted and switched on, so their kinds cannot be checked');
		}

	$made = $child('pages', $ctx);

	if ($made === null || !isset($made['year']))
		{
		throw new \RuntimeException('the pages child handed back no School year');
		}

	// ---------------------------------------------------------------- off
	$pdo->prepare("UPDATE account_modules SET off_at = NOW() WHERE account_id = ? AND module_id = 'zqnc'")->execute([$a]);
	$child('off', $ctx + $made);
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

		if (isset($a))
			{
			bfm_selftest_purge($pdo, (int) $a);
			$pdo->prepare('DELETE FROM accounts WHERE id = ?')->execute([(int) $a]);
			}
		}
	catch (\Throwable $e)
		{
		$check('cleaned up', false, get_class($e) . ': ' . $e->getMessage());
		}

	$rmTree($tmp);
	$check('nothing left: no zqny or zqnc table, module row, project of their kinds or folder', (int) $one("SELECT COUNT(*) FROM"
		. " information_schema.tables WHERE table_schema = DATABASE() AND (table_name LIKE 'm\\_zqny\\_%' OR table_name LIKE 'm\\_zqnc\\_%')") === 0
		&& (int) $one("SELECT COUNT(*) FROM modules WHERE id IN ('zqny', 'zqnc')") === 0
		&& (int) $one("SELECT COUNT(*) FROM projects WHERE kind LIKE 'zqny\\_%' OR kind LIKE 'zqnc\\_%'") === 0 && !is_dir($tmp));
	}

echo 'SK ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
