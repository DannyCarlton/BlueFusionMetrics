<?php
declare(strict_types=1);

/**
 * M2 self-test, section LD (M2 Part 3 step 3d): progress, "lessons done of
 * lessons, %", on a course's Lessons tab and in Learning's home block (the
 * project tree after login), the real files in modules-src/learn/ uploaded
 * under the throwaway id zqln (modules-src/learn.md). Check names start LD.
 *
 *   accept    (child) the copy accepted and switched on
 *   pupil1    (child, Pia, Take, in Arithmetic and Geometry) the tab: "0 of 3
 *             lessons done, 0%"; the home block: each course named and
 *             linked to its tab, 0 of 3 and 0 of 1, none for a course with
 *             no lessons; then "I've finished this lesson" on Counting through
 *             the real post
 *   pupil2    (child, Pia again: the engine reads {data} once a process) the
 *             tab "1 of 3 lessons done, 33%", the home block the same for
 *             Arithmetic and still 0 of 1 for Geometry; Cara's three never
 *             counted
 *   classmate (child, Cara, who finished all three) "3 of 3 lessons done,
 *             100%" on her tab and her home block, nothing of Pia's
 *   parent    (child, Pat, Pia's parent, in no course) no home block; the tab
 *             refused
 *   parentfor (child, Pat acting for Pia) exactly Pia's: the tab and the home
 *             block say 1 of 3, 33%
 *   teacher   (child, Tess, Teach and not Take) her own 0 of 3 on the tab;
 *             "No lessons yet." on a course with none
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "LD <passed> <failed>". Everything is removed at the end, and anything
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

const LD_PASSWORD = 'Right-pass-m2p3d';
const LD_ID       = 'zqln';

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'accept', 'pupil1', 'pupil2', 'classmate', 'parent', 'parentfor', 'teacher'], true))
	{
	echo "usage: m2-learn-progress.php [accept|pupil1|pupil2|classmate|parent|parentfor|teacher <context file>]\n";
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
	echo '  FAIL  LD ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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

/** modules-src/learn/ copied to $dir with the id rewritten to zqln, as section LA copies it. */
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
			$text = str_replace(['"learn"', 'learn.', 'learn_', '/learn/', 'help:learn/'], ['"' . LD_ID . '"', LD_ID . '.', LD_ID . '_', '/' . LD_ID . '/', 'help:' . LD_ID . '/'], $text);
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

/** A container acting as $user in account $a (and for $for, if given), with the test's modules folder. */
$as = static function (int $a, int $user, string $mods, ?int $for = null) use ($services): Container
	{
	$c = $services();
	$c->value('modules.dir', $mods);
	$tenant = $c->get(TenantContext::class);
	$tenant->bind($a);
	$sessions = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
	$new      = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-learn-progress');
	[$rec]    = $sessions->find($new->token);

	if ($for !== null)
		{
		$sessions->setActingFor($rec->id, $user, $for);
		}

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
		echo 'LD-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owen'], $mods), $a)->accept(LD_ID, LD_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts modules-src/learn (as ' . LD_ID . ') with its progress line and home block',
				($done['id'] ?? '') === LD_ID, $why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods), $a)->switchOn(LD_ID) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';
			require_once $basePath . '/core/pages/home.php';

			$user = (int) $ctx[['pupil1' => 'pia', 'pupil2' => 'pia', 'classmate' => 'cara', 'parent' => 'pat', 'parentfor' => 'pat',
				'teacher' => 'tess'][$mode]];
			$c    = $as($a, $user, $mods, $mode === 'parentfor' ? (int) $ctx['pia'] : null);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['course'];
			$G    = (int) $ctx['other'];
			$E    = (int) $ctx['empty'];

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-learn-progress'];
			$req    = static function (string $method, int $project, string $path, array $post = []) use ($app, $server): Request
				{
				return (new Request($method, '/projects/' . $project . '/' . LD_ID . '/' . $path, [], $post, ['REQUEST_METHOD' => $method] + $server,
					[], $app))->withRouteParams(['id' => (string) $project, 'module' => LD_ID, 'path' => $path]);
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
			$tab  = static fn (int $project = 0): array => $hit(static fn (): Response => module_page_project($req('GET', $project ?: $P, 'lessons'),
				$deps));
			$home = static fn (): array => $hit(static fn (): Response => home_show(new Request('GET', '/', [], [], ['REQUEST_METHOD' => 'GET']
				+ $server, [], $app), $deps));
			$text = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' '
				. substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($r['body']))), 0, 600);

			/** The progress line on a tab: its text, or "(none)". */
			$line = static fn (array $r): string => preg_match('~<p class="progress">(.*?)</p>~s', $r['body'], $m) === 1 ? $m[1] : '(none)';

			/** The home block's lines, or null when it is not drawn. */
			$block = static function (array $r): ?array
				{
				if (preg_match('~<div class="learn-progress">(.*?)</div>~s', $r['body'], $m) !== 1)
					{
					return null;
					}

				preg_match_all('~<li>(.*?)</li>~s', $m[1], $li);

				return $li[1];
				};
			$item = static fn (int $project, string $name, string $says): string => '<a href="./projects/' . $project . '/' . LD_ID . '/lessons">'
				. $name . '</a>: ' . $says;

			$one3  = '1 of 3 lessons done, 33%';
			$pias  = [$item($P, 'Arithmetic', $one3), $item($G, 'Geometry', '0 of 1 lessons done, 0%')];

			if ($mode === 'pupil1')
				{
				$r = $tab();
				$check('pupil1: the Lessons tab says "0 of 3 lessons done, 0%" before any is finished', $r['status'] === 200
					&& $line($r) === '0 of 3 lessons done, 0%', $text($r));
				$r = $home();
				$check('pupil1: the home block names each of her courses with lessons, linked to its tab, 0 done; none for a course with no'
					. ' lessons', $block($r) === [$item($P, 'Arithmetic', '0 of 3 lessons done, 0%'), $item($G, 'Geometry', '0 of 1 lessons done, 0%')],
					json_encode($block($r)) . ' ' . $text($r));
				$r = $hit(static fn (): Response => module_post_project($req('POST', $P, 'lesson/' . (int) $ctx['l1'],
					[ModuleForms::ACTION_FIELD => 'finish', ModuleForms::OCCURRENCE_FIELD => '1', 'f_finished' => '1']), $deps));
				$check('pupil1: "I\'ve finished this lesson" on Counting saves through the real post', $r['status'] === 303, $text($r));
				}
			elseif ($mode === 'pupil2')
				{
				$r = $tab();
				$check('pupil2: the tab says "1 of 3 lessons done, 33%" (Cara\'s three finished lessons not counted)', $r['status'] === 200
					&& $line($r) === $one3, $text($r));
				$r = $home();
				$check('pupil2: the home block says 1 of 3, 33% for Arithmetic and still 0 of 1 for Geometry', $block($r) === $pias,
					json_encode($block($r)));
				$check('pupil2: nothing of Cara\'s shows anywhere', !str_contains($tab()['body'] . $r['body'], '3 of 3'));
				}
			elseif ($mode === 'classmate')
				{
				$r = $tab();
				$check('classmate: Cara\'s tab says "3 of 3 lessons done, 100%"', $r['status'] === 200 && $line($r) === '3 of 3 lessons done, 100%',
					$text($r));
				$r = $home();
				$check('classmate: her home block says the same, and nothing of Pia\'s', $block($r) === [$item($P, 'Arithmetic',
					'3 of 3 lessons done, 100%')], json_encode($block($r)));
				}
			elseif ($mode === 'parent')
				{
				$r = $home();
				$check('parent: Pat, in no course and not acting for anyone, gets no home block', $r['status'] === 200 && $block($r) === null,
					json_encode($block($r)) . ' ' . $text($r));
				$r = $tab();
				$check('parent: ... and the tab is refused', in_array($r['status'], [403, 404], true), $text($r));
				}
			elseif ($mode === 'parentfor')
				{
				$r = $tab();
				$check('parentfor: Pat acting for Pia sees her progress on the tab: "1 of 3 lessons done, 33%"', $r['status'] === 200
					&& $line($r) === $one3, $text($r));
				$r = $home();
				$check('parentfor: ... and her home block, each course as she sees it', $block($r) === $pias, json_encode($block($r)) . ' ' . $text($r));
				}
			else
				{
				$r = $tab();
				$check('teacher: Tess (Teach, not Take) sees her own progress, none: "0 of 3 lessons done, 0%"', $r['status'] === 200
					&& $line($r) === '0 of 3 lessons done, 0%', $text($r));
				$r = $tab($E);
				$check('teacher: a course with no lessons says "No lessons yet."', $r['status'] === 200 && $line($r) === 'No lessons yet.', $text($r));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'LD-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-ld-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\ALD-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-learn-progress.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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
	$pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'zqln%'");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqln.%'");
	$pdo->exec("UPDATE projects SET kind = NULL WHERE kind LIKE 'zqln\\_%'");
	};

try
	{
	$clear();

	$copied = $copyAs($mods . DIRECTORY_SEPARATOR . LD_ID);
	$check('the copy holds plugin.cbs, its home block\'s link to the tab rewritten to the throwaway id', $copied >= 9
		&& str_contains((string) @file_get_contents($mods . '/' . LD_ID . '/plugin.cbs'), '/' . LD_ID . '/lessons'), $copied . ' files');

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Learning progress', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(LD_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@ld.local', 'Owen Owner', true);
	$tess = $person('tess@ld.local', 'Tess Teacher', false);
	$pia  = $person('pia@ld.local', 'Pia Pupil', false);
	$cara = $person('cara@ld.local', 'Cara Classmate', false);
	$pat  = $person('pat@ld.local', 'Pat Parent', false);
	$ctx  = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'tess' => $tess, 'pia' => $pia, 'cara' => $cara, 'pat' => $pat];

	$q('INSERT INTO user_links (account_id, user_id, for_user_id, created_by_id, created_at, copy_notices) VALUES (?, ?, ?, NULL, NOW(), 0)',
		[$a, $pat, $pia]);

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('the copy of modules-src/learn was not accepted and switched on, so its pages cannot be tried');
		}

	$project = static fn (string $name): int => $ins('INSERT INTO projects (account_id, parent_id, name, description, kind,'
		. ' created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, ?, NOW())', [$a, $name, '', LD_ID . '_course', $owen]);
	$course = $project('Arithmetic');
	$other  = $project('Geometry');
	$empty  = $project('Spelling');

	$member = static fn (int $p, int $u, string $role) => $q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via,"
		. " added_by_id, created_at) VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $p, $u, $keys[$role]]);

	foreach ([$course, $other, $empty] as $p)
		{
		$member($p, $owen, 'lead');
		$member($p, $tess, 'lead');
		$member($p, $pia, 'contributor');
		}

	$member($course, $cara, 'contributor');

	// The grants the module suggests (module.json `roles`), as "Add suggested roles" would add them.
	foreach (['lead' => ['teach', 'see_all'], 'full' => ['take', 'teach', 'see_all'], 'contributor' => ['take']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], LD_ID . '.' . $perm]);
			}
		}

	$unit   = static fn (int $p, string $title): int => $ins('INSERT INTO m_zqln_unit (account_id, title, position, course, added_by_id,'
		. ' created_at, updated_at) VALUES (?, ?, 1, ?, ?, NOW(), NOW())', [$a, $title, $p, $tess]);
	$lesson = static fn (int $p, int $u, string $title, int $pos, ?int $after): int => $ins('INSERT INTO m_zqln_lesson (account_id, title,'
		. ' body, position, unit, opens_after, course, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
		[$a, $title, 'Text.', $pos, $u, $after, $p, $tess]);
	$u1 = $unit($course, 'Numbers');
	$l1 = $lesson($course, $u1, 'Counting', 1, null);
	$l2 = $lesson($course, $u1, 'Adding', 2, $l1);
	$l3 = $lesson($course, $u1, 'Taking away', 3, $l2);
	$lesson($other, $unit($other, 'Shapes'), 'Angles', 1, null);

	// Cara has finished all three, written by hand as the finish action writes them.
	foreach ([$l1, $l2, $l3] as $l)
		{
		$ins('INSERT INTO m_zqln_done (account_id, person_id, lesson, pupil, course, finished, added_by_id, created_at, updated_at)'
			. ' VALUES (?, ?, ?, ?, ?, 1, ?, NOW(), NOW())', [$a, $cara, $l, $cara, $course, $cara]);
		}

	$ctx += ['course' => $course, 'other' => $other, 'empty' => $empty, 'l1' => $l1, 'l2' => $l2, 'l3' => $l3];

	foreach (['pupil1', 'pupil2', 'classmate', 'parent', 'parentfor', 'teacher'] as $who)
		{
		$child($who, $ctx);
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
	$check('nothing left: no zqln table, module row, project of its kind or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqln\\_%'") === 0 && (int) $one("SELECT COUNT(*) FROM modules WHERE id = 'zqln'") === 0
		&& (int) $one("SELECT COUNT(*) FROM projects WHERE kind LIKE 'zqln\\_%'") === 0 && !is_dir($tmp));
	}

echo 'LD ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
