<?php
declare(strict_types=1);

/**
 * M2 self-test, section LF (M2 Part 3 step 3i, P3-Q4 A, 3i-Q1 A): lessons and
 * units in the bin, the real files in modules-src/learn/ uploaded under the
 * throwaway id zqln (modules-src/learn.md). Check names start LF.
 *
 *   accept   (child) the copy accepted and switched on (`done` names
 *            `lesson`, `lesson` names `unit`)
 *   teach1   (child, Tess, Teach) a unit holding lessons has no "Put in the
 *            bin" form and names its lessons; a crafted post of it is 404,
 *            nothing binned; an empty unit's form bins it (303 to the Teach
 *            tab); a lesson's Teach page bins Adding (303)
 *   pupil1   (child, Pia, who finished Counting and Adding) the tab and the
 *            home block: "1 of 2 lessons done, 50%", Adding's finished mark
 *            hidden with it; Taking away (opens after Adding) is open, with
 *            no lock on the tab (3i-Q1 A)
 *   cara1    (child, Cara, who finished only Counting) Taking away is open
 *            for her too: its text and "I've finished this lesson"
 *   teach2   (child, Tess) the Teach tab and Taking away's Teach page say it
 *            opens after a lesson in the bin, open to pupils now; the Bin
 *            page lists Adding and the empty unit; Adding restored (303)
 *   pupil2   (child, Pia) "2 of 3 lessons done, 67%" again, on the tab and
 *            the home block
 *   cara2    (child, Cara) Taking away is locked again: "Opens after Adding"
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "LF <passed> <failed>". Everything is removed at the end, and anything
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

const LF_PASSWORD = 'Right-pass-m2p3i';
const LF_ID       = 'zqln';

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'accept', 'teach1', 'pupil1', 'cara1', 'teach2', 'pupil2', 'cara2'], true))
	{
	echo "usage: m2-learn-bin.php [accept|teach1|pupil1|cara1|teach2|pupil2|cara2 <context file>]\n";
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
	echo '  FAIL  LF ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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
			$text = str_replace(['"learn"', 'learn.', 'learn_', '/learn/', 'help:learn/'], ['"' . LF_ID . '"', LF_ID . '.', LF_ID . '_', '/' . LF_ID . '/', 'help:' . LF_ID . '/'], $text);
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
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-learn-bin');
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
		echo 'LF-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owen'], $mods), $a)->accept(LF_ID, LF_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts modules-src/learn (as ' . LF_ID . ') with its bin forms and `names`',
				($done['id'] ?? '') === LF_ID, $why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods), $a)->switchOn(LF_ID) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';
			require_once $basePath . '/core/pages/home.php';
			require_once $basePath . '/core/pages/items.php';

			$user = (int) $ctx[['teach1' => 'tess', 'teach2' => 'tess', 'pupil1' => 'pia', 'pupil2' => 'pia', 'cara1' => 'cara',
				'cara2' => 'cara'][$mode]];
			$c    = $as($a, $user, $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['course'];
			[$u1, $u2, $l1, $l2, $l3] = [(int) $ctx['u1'], (int) $ctx['u2'], (int) $ctx['l1'], (int) $ctx['l2'], (int) $ctx['l3']];

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-learn-bin'];
			$req    = static function (string $method, string $path, array $post = []) use ($app, $server, $P): Request
				{
				return (new Request($method, '/projects/' . $P . '/' . LF_ID . '/' . $path, [], $post, ['REQUEST_METHOD' => $method] + $server,
					[], $app))->withRouteParams(['id' => (string) $P, 'module' => LF_ID, 'path' => $path]);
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
			$get  = static fn (string $path): array => $hit(static fn (): Response => module_page_project($req('GET', $path), $deps));
			// An occurrence counts every form on the page. A unit's bin form is its second, after the change form; a lesson's its third
			// (step 4a: "Add a quiz" comes first while the lesson has none).
			$bin  = static fn (string $path, string $action): array => $hit(static fn (): Response => module_post_project($req('POST', $path,
				[ModuleForms::ACTION_FIELD => $action, ModuleForms::OCCURRENCE_FIELD => $action === 'remove_lesson' ? '3' : '2',
				ModuleForms::CONFIRM_FIELD => '1']), $deps));
			$home = static fn (): array => $hit(static fn (): Response => home_show(new Request('GET', '/', [], [], ['REQUEST_METHOD' => 'GET']
				+ $server, [], $app), $deps));
			$text = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' '
				. substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($r['body']))), 0, 700);
			$line = static fn (array $r): string => preg_match('~<p class="progress">(.*?)</p>~s', $r['body'], $m) === 1 ? $m[1] : '(none)';
			$block = static function (array $r): ?array
				{
				if (preg_match('~<div class="learn-progress">(.*?)</div>~s', $r['body'], $m) !== 1)
					{
					return null;
					}

				preg_match_all('~<li>(.*?)</li>~s', $m[1], $li);

				return $li[1];
				};
			$binned = static function (string $table, int $id) use ($pdo): bool
				{
				$s = $pdo->prepare('SELECT deleted_at FROM m_zqln_' . $table . ' WHERE id = ?');
				$s->execute([$id]);
				$v = $s->fetchColumn();

				return $v !== null && $v !== false;
				};
			/** The Lessons tab's line for one lesson. */
			$entry = static fn (array $r, int $lesson): string => preg_match('~<li class="lesson"><a href="\./lesson/' . $lesson . '">.*?</li>~s',
				$r['body'], $m) === 1 ? $m[0] : '(none)';
			$base  = '/projects/' . $P . '/' . LF_ID . '/';
			$item  = static fn (string $says): string => '<a href="./projects/' . $P . '/' . LF_ID . '/lessons">Arithmetic</a>: ' . $says;

			if ($mode === 'teach1')
				{
				$r = $get('teach/unit/' . $u1);
				$check('teach1: a unit holding lessons draws no "Put in the bin" form, and names its three lessons', $r['status'] === 200
					&& !str_contains($r['body'], 'value="remove_unit"') && str_contains($r['body'], 'This unit still holds these lessons')
					&& str_contains($r['body'], '<li><a href="../lesson/' . $l2 . '">Adding</a></li>'), $text($r));

				$r = $bin('teach/unit/' . $u1, 'remove_unit');
				$check('teach1: a crafted "Put in the bin" post for that unit is 404, and the unit stays out of the bin', $r['status'] === 404
					&& !$binned('unit', $u1), $text($r));

				$r = $get('teach/unit/' . $u2);
				$check('teach1: an empty unit draws the form', $r['status'] === 200 && str_contains($r['body'], 'value="remove_unit"')
					&& str_contains($r['body'], 'id="m-zqln-remove_unit-2"') && !str_contains($r['body'], 'This unit still holds'), $text($r));
				$r = $bin('teach/unit/' . $u2, 'remove_unit');
				$check('teach1: ... and is put in the bin through it: 303 to the Teach tab, the unit in the bin', $r['status'] === 303
					&& $r['location'] === $base . 'teach?done=removed' && $binned('unit', $u2), $text($r));

				$r = $get('teach/lesson/' . $l2);
				$check('teach1: a lesson\'s Teach page draws "Put this lesson in the bin"', $r['status'] === 200
					&& str_contains($r['body'], 'Put this lesson in the bin') && str_contains($r['body'], 'id="m-zqln-remove_lesson-3"'), $text($r));
				$r = $bin('teach/lesson/' . $l2, 'remove_lesson');
				$check('teach1: Adding put in the bin through it: 303 to the Teach tab, the lesson in the bin, Pia\'s finished mark for it'
					. ' left as it was', $r['status'] === 303 && $r['location'] === $base . 'teach?done=removed' && $binned('lesson', $l2)
					&& (int) $pdo->query('SELECT COUNT(*) FROM m_zqln_done WHERE deleted_at IS NULL AND lesson = ' . $l2)->fetchColumn() === 1,
					$text($r));
				}
			elseif ($mode === 'pupil1')
				{
				$r = $get('lessons');
				$check('pupil1: with Adding in the bin, Pia\'s tab says "1 of 2 lessons done, 50%" (her mark for Adding hidden with it)',
					$r['status'] === 200 && $line($r) === '1 of 2 lessons done, 50%', $line($r) . ' ' . $text($r));
				$check('pupil1: Adding is not listed; Taking away is, with no lock', !str_contains($r['body'], '>Adding</a>')
					&& $entry($r, $l3) !== '(none)' && !str_contains($entry($r, $l3), 'opens after'), $entry($r, $l3));
				$h = $home();
				$check('pupil1: her home block says the same', $block($h) === [$item('1 of 2 lessons done, 50%')], json_encode($block($h)));
				}
			elseif ($mode === 'cara1')
				{
				$r = $get('lesson/' . $l3);
				$check('cara1: Taking away, opening after a lesson in the bin, is open for Cara (who never finished Adding): its text and'
					. ' "I\'ve finished this lesson"', $r['status'] === 200 && str_contains($r['body'], 'Take one away.')
					&& str_contains($r['body'], 'value="finish"') && !str_contains($r['body'], 'class="lock"'), $text($r));
				$r = $get('lesson/' . $l2);
				$check('cara1: Adding\'s own page is 404 while it is in the bin', $r['status'] === 404, $text($r));
				}
			elseif ($mode === 'teach2')
				{
				$r = $get('teach');
				$check('teach2: the Teach tab says Taking away opens after a lesson in the bin, so open to pupils now', $r['status'] === 200
					&& str_contains($r['body'], '(opens after a lesson in the bin, so open to pupils now)')
					&& !str_contains($r['body'], '>Adding</a>'), $text($r));
				$r = $get('teach/lesson/' . $l3);
				$check('teach2: ... and so does its Teach page', $r['status'] === 200
					&& str_contains($r['body'], 'It opens after a lesson that is in the bin, so pupils can open it now.'), $text($r));

				$list = $deps->moduleBin()->list($P);
				$rows = [];

				foreach ($list[0]['rows'] ?? [] as $row)
					{
					$rows[$row['table'] . ':' . $row['id']] = $row['title'];
					}

				ksort($rows);
				$want = ['lesson:' . $l2 => 'Adding', 'unit:' . $u2 => 'Spare'];
				ksort($want);
				$check('teach2: the course\'s Bin page lists Adding and the empty unit, by title', $rows === $want, json_encode($list));

				$restore = (new Request('POST', '/projects/' . $P . '/bin/' . LF_ID . '/lesson/' . $l2 . '/restore', [], [],
					['REQUEST_METHOD' => 'POST'] + $server, [], $app))->withRouteParams(['id' => (string) $P, 'module' => LF_ID,
					'table' => 'lesson', 'row' => (string) $l2]);
				$r = $hit(static fn (): Response => module_row_restore($restore, $deps));
				$check('teach2: Adding restored from the Bin page (303 back to it)', $r['status'] === 303
					&& $r['location'] === '/projects/' . $P . '/bin?done=row-restored' && !$binned('lesson', $l2), $text($r));
				}
			elseif ($mode === 'pupil2')
				{
				$r = $get('lessons');
				$check('pupil2: with Adding restored, Pia\'s tab says "2 of 3 lessons done, 67%" again', $r['status'] === 200
					&& $line($r) === '2 of 3 lessons done, 67%', $line($r) . ' ' . $text($r));
				$h = $home();
				$check('pupil2: ... and so does her home block', $block($h) === [$item('2 of 3 lessons done, 67%')], json_encode($block($h)));
				}
			else
				{
				$r = $get('lesson/' . $l3);
				$check('cara2: with Adding restored, Taking away is locked for Cara again: only "Opens after Adding"', $r['status'] === 200
					&& str_contains($r['body'], 'Opens after <a href="./' . $l2 . '">Adding</a>.') && !str_contains($r['body'], 'Take one away.'),
					$text($r));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'LF-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-lf-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\ALF-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-learn-bin.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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
	$copyAs($mods . DIRECTORY_SEPARATOR . LF_ID);

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Learning bin', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(LF_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@lf.local', 'Owen Owner', true);
	$tess = $person('tess@lf.local', 'Tess Teacher', false);
	$pia  = $person('pia@lf.local', 'Pia Pupil', false);
	$cara = $person('cara@lf.local', 'Cara Classmate', false);
	$ctx  = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'tess' => $tess, 'pia' => $pia, 'cara' => $cara];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('the copy of modules-src/learn was not accepted and switched on, so its pages cannot be tried');
		}

	$course = $ins('INSERT INTO projects (account_id, parent_id, name, description, kind, created_by_id, created_at)'
		. ' VALUES (?, NULL, ?, ?, ?, ?, NOW())', [$a, 'Arithmetic', '', LF_ID . '_course', $owen]);

	foreach ([[$owen, 'lead'], [$tess, 'lead'], [$pia, 'contributor'], [$cara, 'contributor']] as [$u, $role])
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $course, $u, $keys[$role]]);
		}

	// The grants the module suggests (module.json `roles`), as "Add suggested roles" would add them.
	foreach (['lead' => ['teach', 'see_all'], 'full' => ['take', 'teach', 'see_all'], 'contributor' => ['take']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], LF_ID . '.' . $perm]);
			}
		}

	$unit   = static fn (string $title, int $pos): int => $ins('INSERT INTO m_zqln_unit (account_id, title, position, course, added_by_id,'
		. ' created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())', [$a, $title, $pos, $course, $tess]);
	$lesson = static fn (int $u, string $title, string $body, int $pos, ?int $after): int => $ins('INSERT INTO m_zqln_lesson (account_id,'
		. ' title, body, position, unit, opens_after, course, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
		[$a, $title, $body, $pos, $u, $after, $course, $tess]);
	$u1 = $unit('Numbers', 1);
	$u2 = $unit('Spare', 2);
	$l1 = $lesson($u1, 'Counting', 'Count to ten.', 1, null);
	$l2 = $lesson($u1, 'Adding', 'Two and two.', 2, $l1);
	$l3 = $lesson($u1, 'Taking away', 'Take one away.', 3, $l2);

	// Finished lessons, written as the finish action writes them: Pia Counting and Adding, Cara Counting.
	foreach ([[$pia, $l1], [$pia, $l2], [$cara, $l1]] as [$who, $l])
		{
		$ins('INSERT INTO m_zqln_done (account_id, person_id, lesson, pupil, course, finished, added_by_id, created_at, updated_at)'
			. ' VALUES (?, ?, ?, ?, ?, 1, ?, NOW(), NOW())', [$a, $who, $l, $who, $course, $who]);
		}

	$ctx += ['course' => $course, 'u1' => $u1, 'u2' => $u2, 'l1' => $l1, 'l2' => $l2, 'l3' => $l3];

	foreach (['teach1', 'pupil1', 'cara1', 'teach2', 'pupil2', 'cara2'] as $who)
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

echo 'LF ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
