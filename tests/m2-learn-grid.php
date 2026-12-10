<?php
declare(strict_types=1);

/**
 * M2 self-test, section LN (M2 Part 7 step 7c; P7-Q2 A, Q7 A, Q11 A, Q12 A):
 * the gradebook's two grids, the real files in modules-src/learn/ (1.0.0)
 * uploaded under the throwaway id zqlg (modules-src/learn.md), through the real
 * gradebook page, on engine 1.9.0's two-column sets and 1.10.0's tables. The
 * course's units, lessons, finished lessons, practices, graded work and marks
 * are written by the parent, as the pages that make them would. Check names
 * start LN.
 *
 *   accept   (child) the copy accepted and switched on
 *   teacher  (child, Tess, the course's lead) the gradebook draws both grids as
 *            tables (`list`): lessons in unit order, then position (a unit made
 *            second but placed first leads); each pupil's row by name, linked
 *            to their line's page; a cell finished, practice finished
 *            (self-reported, an unfinished practice not counted) or not yet;
 *            "lessons done of lessons, %"; the graded work's columns with
 *            "out of", each mark or "not yet marked", and "points of points
 *            possible, %" under a heading saying unmarked work counts as 0
 *            (Q7 A); the final-grade list and its forms as in 7b
 *   pupil    (child, Ann) her own row in each grid and nobody else's, no form
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "LN <passed> <failed>". One child is one stage: the site's sheet
 * engine keeps the rows it read for the whole process. Everything is removed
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
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Modules\ModuleAdminService;
use Bfm\Core\Modules\ModuleForms;
use Bfm\Core\Modules\ModuleKinds;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;

const LN_PASSWORD = 'Right-pass-m2p7c-ln';
const LN_ID       = 'zqlg';

$stages = ['accept', 'teacher', 'pupil'];
$mode   = (string) ($argv[1] ?? 'main');

if ($mode !== 'main' && !in_array($mode, $stages, true))
	{
	echo 'usage: m2-learn-grid.php [' . implode('|', $stages) . " <context file>]\n";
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
	echo '  FAIL  LN ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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

/** modules-src/learn/ copied to $dir with the id rewritten to zqlg, as section LA copies it. */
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
			$text = str_replace(['"learn"', 'learn.', 'learn_', '/learn/', 'help:learn/'], ['"' . LN_ID . '"', LN_ID . '.', LN_ID . '_', '/' . LN_ID . '/', 'help:' . LN_ID . '/'], $text);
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
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-learn-grid');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

/** The Modules page's service, as section LA makes it. */
$admin = static fn (Container $c, int $a): ModuleAdminService => new ModuleAdminService(
	$c->get(ModuleRegistry::class), static fn (): \PDO => $c->get(\PDO::class), $c->get(TenantContext::class),
	$c->get(Permissions::class), $c->get(PermissionEngine::class), $c->get(SessionContext::class), $c->get(LoginThrottle::class),
	$c->get(CredentialStore::class), $c->get(ActivityLog::class), $c->get(Logger::class), $c->get(Platform::class), dirname(__DIR__),
	bfm_core_version(), static fn (): int => $a, null, null, static fn (string $id): array => $c->get(ModuleKinds::class)->inUse($id));

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods'], $ctx['owen']))
		{
		echo 'LN-' . $mode . " 0 1\n";
		exit(1);
		}

	$a    = (int) $ctx['account'];
	$mods = (string) $ctx['mods'];

	try
		{
		if ($mode === 'accept')
			{
			$done = null;
			$why  = '';

			try
				{
				$done = $admin($as($a, (int) $ctx['owen'], $mods), $a)->accept(LN_ID, LN_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts modules-src/learn 1.0.0 (as ' . LN_ID . ') with the gradebook\'s grids',
				($done['id'] ?? '') === LN_ID, $why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods), $a)->switchOn(LN_ID) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';

			$c    = $as($a, (int) $ctx[$mode === 'pupil' ? 'ann' : 'tess'], $mods);
			$deps = $c->get(Deps::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['course'];
			$base = '/projects/' . $P . '/' . LN_ID . '/';

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-learn-grid'];
			$req    = static function (string $method, string $path, array $post = []) use ($app, $server, $P, $base): Request
				{
				return (new Request($method, $base . $path, [], $post, ['REQUEST_METHOD' => $method] + $server, [], $app))
					->withRouteParams(['id' => (string) $P, 'module' => LN_ID, 'path' => $path]);
				};
			$hit = static function (callable $fn): array
				{
				try
					{
					$r = $fn();

					return ['status' => $r->status, 'body' => $r->body(), 'location' => (string) $r->header('Location'), 'thrown' => ''];
					}
				catch (NotFound)
					{
					return ['status' => 404, 'body' => '', 'location' => '', 'thrown' => '404'];
					}
				catch (Forbidden)
					{
					return ['status' => 403, 'body' => '', 'location' => '', 'thrown' => '403'];
					}
				catch (\Throwable $e)
					{
					return ['status' => 0, 'body' => '', 'location' => '', 'thrown' => get_class($e) . ': ' . $e->getMessage() . ' at '
						. basename($e->getFile()) . ':' . $e->getLine()];
					}
				};
			$get   = static fn (string $path): array => $hit(static fn (): Response => module_page_project($req('GET', $path), $deps));
			$plain = static fn (array $r): string => trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($r['body']),
				ENT_QUOTES | ENT_HTML5, 'UTF-8')));
			$text  = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' ' . substr($plain($r), 0, 700);
			$besides = static function (string $html): array
				{
				$ids = [];
				$m   = [];
				preg_match_all('/<input[^>]*>/', $html, $m);

				foreach ($m[0] ?? [] as $tag)
					{
					if (str_contains($tag, 'name="' . ModuleForms::BESIDE_FIELD . '"') && preg_match('/value="(\d+)"/', $tag, $v) === 1)
						{
						$ids[] = (int) $v[1];
						}
					}

				return $ids;
				};
			/** One grid's rows by its class: each row's cells as plain text, header first. */
			$grid = static function (string $html, string $class): array
				{
				$m = [];

				if (preg_match('~<table class="table gradebook-grid ' . preg_quote($class, '~') . '">(.*?)</table>~s', $html, $m) !== 1)
					{
					return [];
					}

				$rows = [];
				preg_match_all('~<tr>(.*?)</tr>~s', $m[1], $tr);

				foreach ($tr[1] as $row)
					{
					preg_match_all('~<t[hd][^>]*>(.*?)</t[hd]>~s', $row, $cells);
					$rows[] = array_map(static fn (string $c): string => trim((string) preg_replace('/\s+/', ' ',
						html_entity_decode(strip_tags($c), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), $cells[1]);
					}

				return $rows;
				};
			$L = static fn (string $who): int => (int) $ctx['lines'][$who];

			$r       = $get('gradebook');
			$lessons = $grid($r['body'], 'lessons-grid');
			$work    = $grid($r['body'], 'work-grid');
			$show    = static fn (array $g): string => json_encode($g, JSON_UNESCAPED_UNICODE);

			if ($mode === 'teacher')
				{
				$check('teacher: the gradebook (200) draws both grids as tables in Bootstrap\'s `table` style (M3 Part 7b)', $r['status'] === 200
					&& $lessons !== [] && $work !== [], $text($r));
				$check('teacher: the lessons grid\'s heading: the pupil, the lessons in unit order then position, lessons done',
					($lessons[0] ?? []) === ['Pupil', 'Counting', 'Adding', 'Squares', 'Lessons done'], $show($lessons));
				$check('teacher: Ann: finished, finished, not yet; 2 of 3, 67%',
					($lessons[1] ?? []) === ['Ann Able', 'finished', 'finished', 'not yet', '2 of 3, 67%'], $show($lessons));
				$check('teacher: Bob: finished, not yet (a practice only started), not yet; 1 of 3, 33%',
					($lessons[2] ?? []) === ['Bob Baker', 'finished', 'not yet', 'not yet', '1 of 3, 33%'], $show($lessons));
				$check('teacher: Cy: not yet, practice finished (self-reported, not a finished lesson), not yet; 0 of 3, 0%',
					($lessons[3] ?? []) === ['Cy Cole', 'not yet', 'practice finished (self-reported)', 'not yet', '0 of 3, 0%']
					&& count($lessons) === 4, $show($lessons));
				$check('teacher: the graded work grid\'s heading: the work in position order with "out of", and the points column saying unmarked work counts as 0',
					($work[0] ?? []) === ['Pupil', 'Week 1 essay (out of 10)', 'Week 2 quiz (out of 20)', 'Points so far (work not yet marked counts as 0)'],
					$show($work));
				$check('teacher: Ann: 9, 18; 27 of 30, 90%', ($work[1] ?? []) === ['Ann Able', '9', '18', '27 of 30, 90%'], $show($work));
				$check('teacher: Bob: 7.5, not yet marked; 7.5 of 30, 25%', ($work[2] ?? []) === ['Bob Baker', '7.5', 'not yet marked', '7.5 of 30, 25%'],
					$show($work));
				$check('teacher: Cy: not yet marked twice; 0 of 30, 0%', ($work[3] ?? []) === ['Cy Cole', 'not yet marked', 'not yet marked', '0 of 30, 0%']
					&& count($work) === 4, $show($work));

				foreach (['ann', 'bob', 'cy'] as $who)
					{
					$check('teacher: ' . $who . '\'s name in each grid links to their line\'s page',
						substr_count($r['body'], '<th><a href="./gradebook/line/' . $L($who) . '">') === 2, $text($r));
					}

				$check('teacher: the final grades are listed as in 7b, a form beside each line and no other form', $besides($r['body'])
					=== [$L('ann'), $L('bob'), $L('cy')] && substr_count($r['body'], '<li class="gradebook-line">') === 3, $text($r));
				}
			else
				{
				$check('pupil: Ann\'s gradebook (200): her own row in the lessons grid and nobody else\'s', $r['status'] === 200
					&& $lessons === [['Pupil', 'Counting', 'Adding', 'Squares', 'Lessons done'], ['Ann Able', 'finished', 'finished', 'not yet', '2 of 3, 67%']],
					$show($lessons) . ' ' . $text($r));
				$check('pupil: ... and in the graded work grid, the points possible the course\'s',
					($work[1] ?? []) === ['Ann Able', '9', '18', '27 of 30, 90%'] && count($work) === 2, $show($work));
				$check('pupil: no classmate\'s name or mark anywhere, and no form', !str_contains($plain($r), 'Bob Baker')
					&& !str_contains($plain($r), 'Cy Cole') && !str_contains($plain($r), '7.5') && $besides($r['body']) === [], $text($r));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'LN-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-ln-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\ALN-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-learn-grid.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
	{
	$s = $pdo->prepare($sql);
	$s->execute($p);
	return $s;
	};
$ins = static function (string $sql, array $p) use ($pdo): int
	{
	$pdo->prepare($sql)->execute($p);
	return (int) $pdo->lastInsertId();
	};
$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();

$clear = static function () use ($pdo): void
	{
	$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqlg\\_%'")
		->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id = 'zqlg'");
		}

	$pdo->exec("DELETE FROM modules WHERE id = 'zqlg'");
	$pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'zqlg%'");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqlg.%'");
	$pdo->exec("UPDATE projects SET kind = NULL WHERE kind LIKE 'zqlg\\_%'");
	};

try
	{
	$clear();
	$copyAs($mods . DIRECTORY_SEPARATOR . LN_ID);

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Learning grid', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(LN_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@ln.local', 'Owen Owner', true);
	$tess = $person('tess@ln.local', 'Tess Teacher', false);
	$ann  = $person('ann@ln.local', 'Ann Able', false);
	$bob  = $person('bob@ln.local', 'Bob Baker', false);
	$cy   = $person('cy@ln.local', 'Cy Cole', false);
	$ctx  = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'tess' => $tess, 'ann' => $ann, 'bob' => $bob, 'cy' => $cy];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('the copy of modules-src/learn was not accepted and switched on, so its gradebook cannot be tried');
		}

	$course = $ins('INSERT INTO projects (account_id, parent_id, name, description, kind, created_by_id, created_at)'
		. ' VALUES (?, NULL, ?, ?, ?, ?, NOW())', [$a, 'Arithmetic', '', LN_ID . '_course', $owen]);

	foreach ([[$tess, 'lead'], [$ann, 'contributor'], [$bob, 'contributor'], [$cy, 'contributor']] as [$u, $role])
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $course, $u, $keys[$role]]);
		}

	// The grants the module suggests (module.json `roles`), as "Add suggested roles" would add them.
	foreach (['lead' => ['teach', 'see_all'], 'full' => ['take', 'teach', 'see_all'], 'contributor' => ['take']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], LN_ID . '.' . $perm]);
			}
		}

	// Each pupil's gradebook line, theirs, added by Tess (section LL tries how lines are made).
	$lines = [];

	foreach (['ann' => $ann, 'bob' => $bob, 'cy' => $cy] as $who => $u)
		{
		$lines[$who] = $ins('INSERT INTO m_zqlg_enrollment (account_id, pupil, course, person_id, added_by_id, created_at, updated_at)'
			. ' VALUES (?, ?, ?, ?, ?, NOW(), NOW())', [$a, $u, $course, $u, $tess]);
		}

	// The course as its pages would have made it. "Shapes" is made first and placed second, so the grid's
	// order is the units' positions, not their numbers.
	$unit   = static fn (string $title, int $pos): int => $ins('INSERT INTO m_zqlg_unit (account_id, title, position, course, added_by_id,'
		. ' created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())', [$a, $title, $pos, $course, $tess]);
	$lesson = static fn (int $u, string $title, int $pos): int => $ins('INSERT INTO m_zqlg_lesson (account_id, title, body, position, unit,'
		. ' opens_after, course, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, NULL, ?, ?, NOW(), NOW())',
		[$a, $title, 'Text of ' . $title . '.', $pos, $u, $course, $tess]);
	$u2 = $unit('Shapes', 2);
	$u1 = $unit('Numbers', 1);
	$l3 = $lesson($u2, 'Squares', 1);
	$l2 = $lesson($u1, 'Adding', 2);
	$l1 = $lesson($u1, 'Counting', 1);
	$z2 = $ins('INSERT INTO m_zqlg_quiz (account_id, lesson, title, course, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, ?, ?, ?, NOW(), NOW())', [$a, $l2, 'Adding check', $course, $tess]);

	// Finished lessons: Ann two, Bob one, Cy none (the row is what "finished" means, as on the Lessons tab).
	foreach ([[$ann, $l1], [$ann, $l2], [$bob, $l1]] as [$who, $l])
		{
		$ins('INSERT INTO m_zqlg_done (account_id, person_id, lesson, pupil, course, finished, added_by_id, created_at, updated_at)'
			. ' VALUES (?, ?, ?, ?, ?, 1, ?, NOW(), NOW())', [$a, $who, $l, $who, $course, $who]);
		}

	// Practices of Adding's quiz: Cy's finished (self-reported), Bob's only started.
	foreach ([[$cy, 1], [$bob, 0]] as [$who, $finished])
		{
		$ins('INSERT INTO m_zqlg_drill (account_id, person_id, quiz, lesson, pupil, course, finished, self_reported, added_by_id,'
			. ' created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, NOW(), NOW())', [$a, $who, $z2, $l2, $who, $course, $finished, $who]);
		}

	// Graded work (Week 2 made first, placed second) and marks: Ann 9 and 18, Bob 7.5 and none, Cy none.
	$work = static fn (string $title, int $outOf, int $pos): int => $ins('INSERT INTO m_zqlg_work (account_id, title, out_of, position,'
		. ' course, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())', [$a, $title, $outOf, $pos, $course, $tess]);
	$w2 = $work('Week 2 quiz', 20, 2);
	$w1 = $work('Week 1 essay', 10, 1);

	foreach ([['ann', $ann, $w1, '9'], ['ann', $ann, $w2, '18'], ['bob', $bob, $w1, '7.5']] as [$who, $u, $w, $points])
		{
		$ins('INSERT INTO m_zqlg_mark (account_id, person_id, enrollment, work, pupil, points, comment, course, added_by_id, created_at,'
			. ' updated_at) VALUES (?, ?, ?, ?, ?, ?, NULL, ?, ?, NOW(), NOW())', [$a, $u, $lines[$who], $w, $u, $points, $course, $tess]);
		}

	$ctx += ['course' => $course, 'lines' => $lines];

	foreach (['teacher', 'pupil'] as $stage)
		{
		$child($stage, $ctx);
		}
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
	$check('nothing left: no zqlg table, module row, project of its kind or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqlg\\_%'") === 0 && (int) $one("SELECT COUNT(*) FROM modules WHERE id = 'zqlg'") === 0
		&& (int) $one("SELECT COUNT(*) FROM projects WHERE kind LIKE 'zqlg\\_%'") === 0 && !is_dir($tmp));
	}

echo 'LN ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
