<?php
declare(strict_types=1);

/**
 * M2 self-test, section PJ (M2 Part 3 step 3d, 3d-Q1 A): the site's filter
 * `|project`, a project's name from its number, tried with throwaway modules
 * before Learning uses it, through the real Modules service and the real home
 * page (the project tree after login, where step 3d placed home.blocks). Check
 * names start PJ.
 *
 *   accept    (child) zqpj accepted and switched on: plugin.cbs's home block
 *             lists its `mark` rows, each printing `|project` of a count
 *             column (`ref`, never held to anything), of its `project` column
 *             (`course`) and of a text column (`note`)
 *   refused   (child) zqpk (`|project 3`) and zqpl (`|project format long`)
 *             refused at upload, naming the file and line
 *   pia       (child, Pia, in Arithmetic only) the home page: Arithmetic's
 *             name (escaped) from both columns; nothing for Geometry (not
 *             hers to see), for a project of another account, for an empty
 *             value and for a value that is not a number; Geometry's row not
 *             listed
 *   tess      (child, Tess, in Geometry only) Geometry's name; Arithmetic's
 *             row not listed and its number names nothing
 *   pat       (child, Pat, Pia's parent, in no project) no project named
 *   patfor    (child, Pat acting for Pia) exactly what Pia sees: the person
 *             acted for is the reader
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "PJ <passed> <failed>". The engine reads a {data} once a process and
 * holds one host, so each reader is a child: this file run again with the
 * child's name and a context file. Everything is removed at the end, and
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
use Bfm\Core\Http\Response;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Modules\ModuleAdminService;
use Bfm\Core\Modules\ModuleKinds;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;

const PJ_PASSWORD = 'Right-pass-m2p3d';

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'accept', 'refused', 'pia', 'tess', 'pat', 'patfor'], true))
	{
	echo "usage: m2-project-filter.php [accept|refused|pia|tess|pat|patfor <context file>]\n";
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
	echo '  FAIL  PJ ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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

/** A module folder: module.json, install.cbs and plugin.cbs, the home block printing $line for each row. */
$module = static function (string $mods, string $id, string $line): void
	{
	$dir = $mods . DIRECTORY_SEPARATOR . $id;
	mkdir($dir, 0775, true);
	file_put_contents($dir . '/module.json', json_encode(['id' => $id, 'name' => 'PJ ' . $id, 'version' => '1.0.0', 'core' => '0.14.0'],
		JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
	file_put_contents($dir . '/install.cbs', "{table mark\n    title   text 100\n    ref     count\n    note    text 20\n    course  project\n}\n");
	file_put_contents($dir . '/plugin.cbs', "{data marks\n    from   mark\n    order  title\n}\n\n{on home.blocks}\n<ul class=\"pj\">{each m in marks}"
		. $line . "{/each}</ul>\n{/on}\n");
	};

/** A container acting as $user in account $a (and for $for, if given), with the test's modules folder. */
$as = static function (int $a, int $user, string $mods, ?int $for = null) use ($services): Container
	{
	$c = $services();
	$c->value('modules.dir', $mods);
	$tenant = $c->get(TenantContext::class);
	$tenant->bind($a);
	$sessions = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
	$new      = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-project-filter');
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
		echo 'PJ-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owen'], $mods), $a)->accept('zqpj', PJ_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('zqpj, whose home block prints |project of a count, a project and a text column, is accepted', ($done['id'] ?? '') === 'zqpj',
				$why !== '' ? $why : json_encode($done));
			$check('... and switched on', $admin($as($a, (int) $ctx['owen'], $mods), $a)->switchOn('zqpj') === true);
			}
		elseif ($mode === 'refused')
			{
			foreach (['zqpk' => '|project 3', 'zqpl' => '|project format long'] as $id => $what)
				{
				$why = '';

				try
					{
					$admin($as($a, (int) $ctx['owen'], $mods), $a)->accept($id, PJ_PASSWORD, '192.0.2.10');
					}
				catch (\Throwable $e)
					{
					$why = $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
					}

				$check('refused: ' . $what . ' is refused at upload, naming ' . $id . '/plugin.cbs and its line',
					str_contains($why, $id . '/plugin.cbs') && preg_match('/line\s+7/', $why) === 1, $why);
				}
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/home.php';

			$user = (int) $ctx[$mode === 'patfor' ? 'pat' : $mode];
			$for  = $mode === 'patfor' ? (int) $ctx['pia'] : null;
			$c    = $as($a, $user, $mods, $for);
			$deps = $c->get(Deps::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$req  = new Request('GET', '/', [], [], ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-project-filter'],
				[], $app);

			$body = '';
			$why  = '';

			try
				{
				$r    = home_show($req, $deps);
				$body = $r->status === 200 ? $r->body() : 'status ' . $r->status;
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
				}

			$list = preg_match('~<ul class="pj">(.*?)</ul>~s', $body, $m) === 1 ? $m[1] : '(no block)';
			$arith = 'Arithmetic &amp; Co &lt;b&gt;';
			$expect = [
				'pia'    => ['<li>one: [' . $arith . '] [' . $arith . '] []</li>', '<li>three: [] [] []</li>', '<li>two: [] [] []</li>'],
				'patfor' => ['<li>one: [' . $arith . '] [' . $arith . '] []</li>', '<li>three: [] [] []</li>', '<li>two: [] [] []</li>'],
				'tess'   => ['<li>four: [] [Geometry] []</li>', '<li>three: [] [] []</li>', '<li>two: [Geometry] [] []</li>'],
				'pat'    => ['<li>three: [] [] []</li>', '<li>two: [] [] []</li>'],
				][$mode];
			preg_match_all('~<li>.*?</li>~s', $list, $items);

			$check('the logged-in home page (the project tree) draws the module\'s home block', $why === '' && $list !== '(no block)',
				$why !== '' ? $why : substr($body, 0, 900));
			$check('the rows and names are exactly ' . implode(' ', $expect), $items[0] === $expect, $list);

			if ($mode === 'pia')
				{
				$check('a project\'s name is printed escaped, never as markup', !str_contains($list, '<b>'), $list);
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'PJ-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-pj-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\APJ-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-project-filter.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqp_\\_%'")
		->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id IN ('zqpj', 'zqpk', 'zqpl')");
		}

	$pdo->exec("DELETE FROM modules WHERE id IN ('zqpj', 'zqpk', 'zqpl')");
	};

$accounts = [];

try
	{
	$clear();

	$module($mods, 'zqpj', '<li>{m.title}: [{m.ref|project}] [{m.course|project}] [{m.note|project}]</li>');
	$module($mods, 'zqpk', '<li>{m.ref|project 3}</li>');
	$module($mods, 'zqpl', '<li>{m.ref|project format long}</li>');

	$account = static function (string $name) use ($pdo, &$accounts): int
		{
		$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
			->execute(['n' => $name, 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
		$id         = (int) $pdo->lastInsertId();
		$accounts[] = $id;

		return $id;
		};
	$a     = $account('M2 project filter');
	$b     = $account('M2 project filter, another');
	$keys  = bfm_selftest_seed($pdo, $a);
	$keysB = bfm_selftest_seed($pdo, $b);

	$person = static function (int $acct, array $k, string $login, string $name, bool $owner) use ($pdo): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $acct, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(PJ_PASSWORD), 'lim' => $k['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $acct, 'u' => $id, 'r' => $k['basic']]);
			}

		return $id;
		};
	$owen  = $person($a, $keys, 'owen@pj.local', 'Owen Owner', true);
	$tess  = $person($a, $keys, 'tess@pj.local', 'Tess Teacher', false);
	$pia   = $person($a, $keys, 'pia@pj.local', 'Pia Pupil', false);
	$pat   = $person($a, $keys, 'pat@pj.local', 'Pat Parent', false);
	$ownB  = $person($b, $keysB, 'owen@pjb.local', 'Other Owner', true);

	$q('INSERT INTO user_links (account_id, user_id, for_user_id, created_by_id, created_at, copy_notices) VALUES (?, ?, ?, NULL, NOW(), 0)',
		[$a, $pat, $pia]);

	$ctx = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'tess' => $tess, 'pia' => $pia, 'pat' => $pat];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('zqpj was not accepted and switched on, so its home block cannot be tried');
		}

	$child('refused', $ctx);

	$project = static fn (int $acct, string $name, int $by): int => $ins('INSERT INTO projects (account_id, parent_id, name, description,'
		. ' created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, NOW())', [$acct, $name, '', $by]);
	$arith = $project($a, 'Arithmetic & Co <b>', $owen);
	$geo   = $project($a, 'Geometry', $owen);
	$far   = $project($b, 'Far away', $ownB);

	foreach ([[$arith, $pia], [$geo, $tess]] as [$p, $u])
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $p, $u, $keys['contributor']]);
		}

	foreach ([['one', $arith, 'abc', $arith], ['two', $geo, null, null], ['three', $far, null, null], ['four', null, null, $geo]]
		as [$title, $ref, $note, $course])
		{
		$ins('INSERT INTO m_zqpj_mark (account_id, title, ref, note, course, created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())',
			[$a, $title, $ref, $note, $course]);
		}

	$ctx += ['arith' => $arith, 'geo' => $geo, 'far' => $far];

	foreach (['pia', 'tess', 'pat', 'patfor'] as $who)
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

		foreach (array_reverse($accounts) as $acct)
			{
			bfm_selftest_purge($pdo, $acct);
			$pdo->prepare('DELETE FROM accounts WHERE id = ?')->execute([$acct]);
			}
		}
	catch (\Throwable $e)
		{
		$check('cleaned up', false, get_class($e) . ': ' . $e->getMessage());
		}

	$rmTree($tmp);
	$check('nothing left: no zqpj table, module row or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqp_\\_%'") === 0
		&& (int) $one("SELECT COUNT(*) FROM modules WHERE id IN ('zqpj', 'zqpk', 'zqpl')") === 0 && !is_dir($tmp));
	}

echo 'PJ ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
