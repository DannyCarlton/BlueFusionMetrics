<?php
declare(strict_types=1);

/**
 * M2 self-test, section LA (M2 Part 3 step 3a): Learning's frame, the real
 * files in modules-src/learn/, uploaded under the throwaway id zqln (see
 * modules-src/learn.md: the id is rewritten in module.json and every .cbs, so
 * this test never installs or clears a real `learn`). Check names start LA.
 *
 *   accept  (child) the copy accepted and switched on through the Modules
 *           page's service
 *   frame   (child, as the Owner) the Course kind is on, labelled Course and
 *           Courses; a new Course starts with the one level Assignment; a
 *           Course's page calls its members Students, a plain project's page
 *           still says Members (no account-wide word, M2-Q18 A); the three
 *           tables are made with the columns the site adds: `done` owned
 *           (person_id, and its `finished` flag since step 3c), `unit` and
 *           `lesson` not; `lesson` takes comments since step 3c (its page
 *           lesson/#), so it has the comment-closing pair and `unit` not;
 *           `enrollment` (M2 Part 7, 0.14.0) owned, with pupil and course; the
 *           module ready at its version (its setting and permissions were
 *           read at upload: an upload with any fault is refused)
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "LA <passed> <failed>". Everything is removed at the end, and anything
 * a crashed run left is removed first.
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
use Bfm\Core\Projects\ProjectService;

const LA_PASSWORD = 'Right-pass-m2p3a';
const LA_ID       = 'zqln';

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'accept', 'frame'], true))
	{
	echo "usage: m2-learn-frame.php [accept|frame <context file>]\n";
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
	echo '  FAIL  LA ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 700) . ')' : '') . "\n";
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

/**
 * modules-src/learn/ copied to $dir with the id rewritten to zqln in module.json and every .cbs ("learn", learn.,
 * learn_, and /learn/ in an address, since 3d's home block links to a course's tab); any other file byte for byte. Returns how many files were copied.
 */
$copyAs = static function (string $dir) use ($basePath): int
	{
	$src = $basePath . DIRECTORY_SEPARATOR . 'modules-src' . DIRECTORY_SEPARATOR . 'learn';
	$n   = 0;
	$it  = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));

	foreach ($it as $f)
		{
		$rel  = substr($f->getPathname(), strlen($src) + 1);
		$to   = $dir . DIRECTORY_SEPARATOR . $rel;
		$text = (string) file_get_contents($f->getPathname());

		if (preg_match('/\.(json|cbs|md)\z/', $rel) === 1)
			{
			$text = str_replace(['"learn"', 'learn.', 'learn_', '/learn/', 'help:learn/'], ['"' . LA_ID . '"', LA_ID . '.', LA_ID . '_', '/' . LA_ID . '/', 'help:' . LA_ID . '/'], $text);
			}

		if (!is_dir(dirname($to)))
			{
			mkdir(dirname($to), 0775, true);
			}

		file_put_contents($to, $text);
		$n++;
		}

	return $n;
	};

/** A container acting as $user in account $a, with the test's modules folder. */
$as = static function (int $a, int $user, string $mods) use ($services): Container
	{
	$c = $services();
	$c->value('modules.dir', $mods);
	$tenant = $c->get(TenantContext::class);
	$tenant->bind($a);
	$sessions  = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-learn-frame');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

/** The Modules page's service, as section AV makes it. */
$admin = static fn (Container $c, int $a): ModuleAdminService => new ModuleAdminService(
	$c->get(ModuleRegistry::class), static fn (): \PDO => $c->get(\PDO::class), $c->get(TenantContext::class),
	$c->get(Permissions::class), $c->get(PermissionEngine::class), $c->get(SessionContext::class), $c->get(LoginThrottle::class),
	$c->get(CredentialStore::class), $c->get(ActivityLog::class), $c->get(Logger::class), $c->get(Platform::class), dirname(__DIR__),
	bfm_core_version(), static fn (): int => $a, null, null, static fn (string $id): array => $c->get(ModuleKinds::class)->inUse($id));

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods'], $ctx['owner']))
		{
		echo 'LA-' . $mode . " 0 1\n";
		exit(1);
		}

	$a     = (int) $ctx['account'];
	$mods  = (string) $ctx['mods'];
	$owner = (int) $ctx['owner'];

	try
		{
		if ($mode === 'accept')
			{
			$done = null;
			$why  = '';

			try
				{
				$done = $admin($as($a, $owner, $mods), $a)->accept(LA_ID, LA_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts modules-src/learn (as ' . LA_ID . ')', ($done['id'] ?? '') === LA_ID,
				$why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, $owner, $mods), $a)->switchOn(LA_ID) === true);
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

			$req  = static fn (string $path, array $route): Request => (new Request('GET', $path, [], [], ['REQUEST_METHOD' => 'GET',
				'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-learn-frame'], [], $app))->withRouteParams($route);
			$show = static function (int $id) use ($req, $deps): array
				{
				try
					{
					$r = project_show($req('/projects/' . $id, ['id' => (string) $id]), $deps);

					return ['status' => $r->status, 'body' => $r->body(), 'thrown' => ''];
					}
				catch (\Throwable $e)
					{
					return ['status' => 0, 'body' => '', 'thrown' => get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':'
						. $e->getLine()];
					}
				};
			$columns = static function (string $table) use ($pdo): array
				{
				$s = $pdo->prepare('SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?');
				$s->execute(['m_' . LA_ID . '_' . $table]);

				return array_map('strtolower', $s->fetchAll(\PDO::FETCH_COLUMN));
				};

			$kind = $ps->kinds()[LA_ID . '_course'] ?? null;
			$check('frame: the Course kind is on, labelled Course and Courses, starting with one level, Assignment',
				is_array($kind) && $kind['label'] === 'Course' && $kind['plural'] === 'Courses'
				&& array_column($kind['levels'], 'name') === ['Assignment'] && array_column($kind['levels'], 'plural') === ['Assignments'],
				json_encode($kind));

			$course = $ps->create(['name' => 'Algebra 1', 'kind' => LA_ID . '_course'], null);
			$levels = array_column($c->get(\Bfm\Core\Projects\ProjectLevelStore::class)->forProject($course), 'name');
			$check('frame: a new Course starts with Assignment as its level (M2-Q3 A)', $levels === ['Assignment'], json_encode($levels));

			$r = $show($course);
			$check('frame: a Course\'s page calls its members Students (M2-Q18 A)', $r['status'] === 200 && str_contains($r['body'], '<h2>Students</h2>'),
				$r['thrown'] ?: substr((string) strstr($r['body'], '<h2'), 0, 300));

			$plain = $ps->create(['name' => 'Garden', 'kind' => ''], null);
			$r = $show($plain);
			$check('frame: a plain project\'s page still says Members: no account-wide word', $r['status'] === 200
				&& str_contains($r['body'], '<h2>Members</h2>') && !str_contains($r['body'], 'Students'), $r['thrown']);

			$unit   = $columns('unit');
			$lesson = $columns('lesson');
			$done   = $columns('done');
			$check('frame: unit is made with its own columns and the site\'s, not owned, taking no comments',
				array_diff(['id', 'account_id', 'title', 'position', 'course', 'created_at', 'updated_at', 'deleted_at'], $unit) === []
				&& !in_array('person_id', $unit, true) && !in_array('comments_closed_at', $unit, true), json_encode($unit));
			$check('frame: lesson is made with its own columns, not owned, taking comments (its page lesson/#, step 3c)',
				array_diff(['id', 'account_id', 'title', 'body', 'position', 'unit', 'opens_after', 'course', 'comments_closed_at',
				'comments_closed_by_id'], $lesson) === [] && !in_array('person_id', $lesson, true), json_encode($lesson));
			$check('frame: done is owned (person_id) with lesson, pupil, course and finished', array_diff(['person_id', 'lesson', 'pupil', 'course',
				'finished'], $done) === [], json_encode($done));
			$quiz     = $columns('quiz');
			$question = $columns('question');
			$choice   = $columns('choice');
			$check('frame: quiz, question and choice are made with their own columns (step 4a), none owned, none taking comments',
				array_diff(['lesson', 'title', 'course', 'deleted_at'], $quiz) === [] && array_diff(['quiz', 'title', 'position', 'course'], $question) === []
				&& array_diff(['question', 'text', 'correct', 'course'], $choice) === [] && !in_array('person_id', array_merge($quiz, $question, $choice), true)
				&& !in_array('comments_closed_at', array_merge($quiz, $question, $choice), true), json_encode([$quiz, $question, $choice]));

			// M2 Part 7 step 7b (0.15.0): graded work, marks and final grades.
			[$work, $mark, $result] = [$columns('work'), $columns('mark'), $columns('result')];
			$check('frame: work (title, out of, position, item, course) is not owned; mark (enrollment, work, pupil, points, comment) and'
				. ' result (enrollment, pupil, grade, credits) are owned; none takes comments',
				array_diff(['title', 'out_of', 'position', 'item', 'course', 'deleted_at'], $work) === [] && !in_array('person_id', $work, true)
				&& array_diff(['person_id', 'enrollment', 'work', 'pupil', 'points', 'comment', 'course'], $mark) === []
				&& array_diff(['person_id', 'enrollment', 'pupil', 'grade', 'credits', 'course'], $result) === []
				&& !in_array('comments_closed_at', array_merge($work, $mark, $result), true), json_encode([$work, $mark, $result]));

			$enrollment = $columns('enrollment');
			$check('frame: enrollment (the gradebook\'s lines, M2 Part 7) is owned (person_id) with pupil and course, taking no comments',
				array_diff(['person_id', 'pupil', 'course', 'deleted_at'], $enrollment) === [] && !in_array('comments_closed_at', $enrollment, true),
				json_encode($enrollment));

			$s = $pdo->prepare('SELECT state, version FROM modules WHERE id = ?');
			$s->execute([LA_ID]);
			$m = $s->fetch(\PDO::FETCH_ASSOC) ?: [];
			$check('frame: the module is on the site, ready, at version 1.0.0', ($m['state'] ?? '') === 'ready' && ($m['version'] ?? '') === '1.0.0',
				json_encode($m));
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'LA-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-la-' . bin2hex(random_bytes(4));
$mods = $tmp . DIRECTORY_SEPARATOR . 'modules';
mkdir($mods, 0775, true);

/** Run this file again as a child: its checks are counted here. */
$child = static function (string $which, array $context) use ($tmp, $json, $check, &$pass, &$fail): bool
	{
	$file = $tmp . DIRECTORY_SEPARATOR . 'context-' . $which . '.json';
	file_put_contents($file, $json($context));

	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg(__FILE__) . ' ' . $which . ' ' . escapeshellarg($file) . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\ALA-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-learn-frame.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return false;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];

	return (int) $m[2] === 0;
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

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqln\\_%'")
		->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id = 'zqln'");
		}

	$pdo->exec("DELETE FROM modules WHERE id = 'zqln'");
	$pdo->exec("UPDATE projects SET kind = NULL WHERE kind LIKE 'zqln\\_%'");
	};

try
	{
	$clear();

	$copied = $copyAs($mods . DIRECTORY_SEPARATOR . LA_ID);
	$mj     = (string) @file_get_contents($mods . DIRECTORY_SEPARATOR . LA_ID . DIRECTORY_SEPARATOR . 'module.json');
	$check('the copy holds modules-src/learn\'s files, the id rewritten, no "learn" left in module.json or install.cbs', $copied >= 2
		&& str_contains($mj, '"id": "zqln"') && !str_contains($mj, 'learn.') && !str_contains($mj, 'learn_') && !str_contains($mj, '"learn"'),
		$copied . ' files');

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Learning frame', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
		. ' VALUES (:a, :l, :d, :h, :lim, 1, 1, NOW())')->execute(['a' => $a, 'l' => 'owen@la.local', 'd' => 'Owen Owner',
		'h' => PasswordHasher::hash(LA_PASSWORD), 'lim' => $keys['full']]);
	$owner = (int) $pdo->lastInsertId();
	$ctx   = ['account' => $a, 'mods' => $mods, 'owner' => $owner];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('the copy of modules-src/learn was not accepted and switched on, so its frame cannot be checked');
		}

	$child('frame', $ctx);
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
	$check('nothing left: no zqln table, module row, project of its kind or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqln\\_%'") === 0 && (int) $one("SELECT COUNT(*) FROM modules WHERE id = 'zqln'") === 0
		&& (int) $one("SELECT COUNT(*) FROM projects WHERE kind LIKE 'zqln\\_%'") === 0 && !is_dir($tmp));
	}

echo 'LA ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
