<?php
declare(strict_types=1);

/**
 * M2 self-test, part 1, section NL (M2 Part 3 step 3h, P3-Q3 A): the site's
 * word `no_loop` in a {field}, tried with a throwaway module before Learning
 * uses it, at upload and through the real page functions. Check names start
 * NL.
 *
 *   upload  refused: `no_loop` on a column that is not an `id` column `one_of`
 *           its own table, and `no_loop` with anything after it
 *   tess    (child, a Lead holding the module's edit permission) steps A, B
 *           after A, C after B: A set to come after A, and A after C (A, C,
 *           B, A), each refused (422) naming the loop in its rows' titles,
 *           the new title when the save changes it, nothing saved; C after A
 *           and B after nothing saved (303); an add is never held (a new
 *           row cannot be in a loop)
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "NL <passed> <failed>". Module ids: zqgm (folders only) and zqgn (on
 * the site). Everything is removed at the end, and anything a crashed run
 * left is removed first.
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
use Bfm\Core\Modules\ModuleCheck;
use Bfm\Core\Modules\ModuleForms;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;

const NL_MODULE   = 'zqgn';
const NL_PASSWORD = 'Right-pass-m2p3h';

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'accept', 'tess'], true))
	{
	echo "usage: m2-no-loop.php [accept|tess <context file>]\n";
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
	echo '  FAIL  NL ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 700) . ')' : '') . "\n";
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

/** Write a module folder: path => text (module.json as an array). */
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
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-no-loop');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

/**
 * The test module, as module $id: steps (title, the step it comes after, the
 * project), changed and added on project pages; `prev` says no_loop. $after
 * is the {field step.prev} block's rules.
 *
 * @return array<string, string|array<string,mixed>>
 */
$moduleOf = static function (string $id, string $after = "    one_of  step\n    no_loop\n", string $title = "    required\n    length  1 100\n"): array
	{
	return [
		'module.json' => [
			'id' => $id, 'name' => 'No loop test', 'version' => '1.0.0', 'core' => '0.14.0',
			'permissions' => [
				['name' => $id . '.edit', 'scope' => 'project', 'label' => 'Edit steps', 'description' => 'Add and change steps.'],
				],
			'pages' => [
				['path' => 'steps', 'sheet' => 'steps.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Steps'],
				['path' => 'step/#', 'sheet' => 'step.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Step', 'row' => 'step'],
				],
			'log' => [
				['name' => $id . '.step.added', 'says' => 'added the step {thing}'],
				['name' => $id . '.step.changed', 'says' => 'changed the step {thing}'],
				],
			'tables' => [
				'step' => ['shows' => 'title', 'fields' => ['title' => ['label' => 'Title'], 'prev' => ['label' => 'Comes after']]],
				],
			],
		'install.cbs' => "{table step\n    title   text 100\n    prev    id\n    course  project\n}\n",
		'actions.cbs' => "{action add_step\n    kind    add\n    table   step\n    fields  title, prev\n    with    course = \$project.id\n"
			. "    allow   {$id}.edit\n    log     {$id}.step.added\n}\n\n"
			. "{action change_step\n    kind    change\n    table   step\n    fields  title, prev\n    allow   {$id}.edit\n    rows    any\n"
			. "    log     {$id}.step.changed\n}\n\n"
			. "{field step.title\n" . $title . "}\n\n{field step.prev\n" . $after . "}\n",
		'pages/steps.cbs' => "{page project}<h2>Steps</h2>{part form add_step}{/page}\n",
		'pages/step.cbs'  => "{page project}<h2>Step {\$at.id}</h2>{part form change_step}{/page}\n",
		];
	};

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods']))
		{
		echo 'NL-' . $mode . " 0 1\n";
		exit(1);
		}

	$a    = (int) $ctx['account'];
	$mods = (string) $ctx['mods'];

	try
		{
		if ($mode === 'accept')
			{
			$admin = static fn (Container $c): ModuleAdminService => new ModuleAdminService(
				$c->get(ModuleRegistry::class), static fn (): \PDO => $c->get(\PDO::class), $c->get(TenantContext::class),
				$c->get(Permissions::class), $c->get(PermissionEngine::class), $c->get(SessionContext::class), $c->get(LoginThrottle::class),
				$c->get(CredentialStore::class), $c->get(ActivityLog::class), $c->get(Logger::class), $c->get(Platform::class), $basePath,
				bfm_core_version(), static fn (): int => $a, null);

			$done = null;
			$why  = '';

			try
				{
				$done = $admin($as($a, (int) $ctx['owen'], $mods))->accept(NL_MODULE, NL_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts zqgn (no_loop on `prev`)', ($done['id'] ?? '') === NL_MODULE, $why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods))->switchOn(NL_MODULE) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';

			$c    = $as($a, (int) $ctx['tess'], $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['project'];
			[$A, $B, $C] = [(int) $ctx['steps']['A'], (int) $ctx['steps']['B'], (int) $ctx['steps']['C']];

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-no-loop'];
			$hit    = static function (callable $fn): array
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
			$send = static function (string $path, string $action, array $fields) use ($hit, $app, $server, $P, $deps): array
				{
				$post = [ModuleForms::ACTION_FIELD => $action, ModuleForms::OCCURRENCE_FIELD => '1'] + $fields;
				$req  = (new Request('POST', '/projects/' . $P . '/' . NL_MODULE . '/' . $path, [], $post, ['REQUEST_METHOD' => 'POST'] + $server, [],
					$app))->withRouteParams(['id' => (string) $P, 'module' => NL_MODULE, 'path' => $path]);

				return $hit(static fn (): Response => module_post_project($req, $deps));
				};
			$plain = static fn (array $r): string => html_entity_decode(trim((string) preg_replace('/\s+/', ' ', strip_tags($r['body']))),
				ENT_QUOTES | ENT_HTML5, 'UTF-8');
			$text  = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' ' . substr($plain($r), 0, 500);
			$after = static function (int $id) use ($pdo): ?int
				{
				$s = $pdo->prepare('SELECT prev FROM m_zqgn_step WHERE id = ?');
				$s->execute([$id]);
				$v = $s->fetchColumn();

				return $v === null || $v === false ? null : (int) $v;
				};
			$titleOf = static function (int $id) use ($pdo): string
				{
				$s = $pdo->prepare('SELECT title FROM m_zqgn_step WHERE id = ?');
				$s->execute([$id]);

				return (string) $s->fetchColumn();
				};
			$base = '/projects/' . $P . '/' . NL_MODULE . '/';

			$r = $send('step/' . $A, 'change_step', ['f_title' => 'A', 'f_prev' => (string) $A]);
			$check('NL tess: A set to come after itself is refused (422), naming the loop "A, A"', $r['status'] === 422
				&& str_contains($plain($r), 'Comes after would make a loop: A, A.') && $after($A) === null, $text($r));

			$r = $send('step/' . $A, 'change_step', ['f_title' => 'A', 'f_prev' => (string) $C]);
			$check('NL tess: A set to come after C (C after B, B after A) is refused (422): "A, C, B, A"', $r['status'] === 422
				&& str_contains($plain($r), 'Comes after would make a loop: A, C, B, A.') && $after($A) === null, $text($r));

			$r = $send('step/' . $A, 'change_step', ['f_title' => 'Alpha', 'f_prev' => (string) $B]);
			$check('NL tess: ... with its title changed in the same save, the loop names the new title: "Alpha, B, Alpha"', $r['status'] === 422
				&& str_contains($plain($r), 'Comes after would make a loop: Alpha, B, Alpha.') && $titleOf($A) === 'A' && $after($A) === null, $text($r));

			$r = $send('step/' . $C, 'change_step', ['f_title' => 'C', 'f_prev' => (string) $A]);
			$check('NL tess: C set to come after A (A after nothing) is saved (303)', $r['status'] === 303
				&& $r['location'] === $base . 'step/' . $C . '?done=saved' && $after($C) === $A, $text($r));

			$r = $send('step/' . $B, 'change_step', ['f_title' => 'B', 'f_prev' => '']);
			$check('NL tess: B set to come after nothing is saved (303)', $r['status'] === 303 && $after($B) === null, $text($r));

			$r = $send('steps', 'add_step', ['f_title' => 'D', 'f_prev' => (string) $C]);
			$n = (int) $pdo->query("SELECT COUNT(*) FROM m_zqgn_step WHERE title = 'D' AND prev = " . $C)->fetchColumn();
			$check('NL tess: a new step D after C is added (an add cannot make a loop)', $r['status'] === 303 && $n === 1, $text($r));
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'NL-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-nl-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\ANL-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-no-loop.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqgn\\_%'")
		->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id IN ('zqgn', 'zqgm')");
		}

	$pdo->exec("DELETE FROM modules WHERE id IN ('zqgn', 'zqgm')");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqgn.%'");
	};

// [name, $after rules, $title rules, how many faults, words the fault list must hold]
$cases = [
	['the base: no_loop on `prev`, an `id` column one_of step', "    one_of  step\n    no_loop\n", "    required\n    length  1 100\n", 0, []],
	['no_loop on a text column', "    one_of  step\n", "    required\n    length  1 100\n    no_loop\n", 1,
		['`{field step.title}` says `no_loop`, and `title` is not an `id` column `one_of step`']],
	['no_loop with something after it', "    one_of  step\n    no_loop 3\n", "    required\n    length  1 100\n", 1, ['no_loop']],
	];

try
	{
	$clear();

	$registry = $c->get(ModuleRegistry::class);
	$options  = $c->get(Platform::class)->tableOptions();
	$n        = 0;

	foreach ($cases as [$name, $afterRules, $titleRules, $count, $words])
		{
		$dir = $tmp . DIRECTORY_SEPARATOR . 'upload' . DIRECTORY_SEPARATOR . 'c' . (++$n) . DIRECTORY_SEPARATOR . 'zqgm';
		$writeModule($dir, $moduleOf('zqgm', $afterRules, $titleRules));

		$out    = ModuleCheck::check($registry, $dir, 'zqgm', [], [], null, $options, [], []);
		$faults = (array) $out['faults'];
		$ok     = count($faults) === $count;

		foreach ($words as $w)
			{
			$ok = $ok && array_filter($faults, static fn (string $f): bool => str_contains($f, $w)) !== [];
			}

		$check('NL upload ' . $n . ': ' . $name . ': ' . $count . ' fault(s)', $ok, implode(' | ', $faults));
		}

	// ============================================================== the site
	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 No loop', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(NL_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@nl.local', 'Owen Owner', true);
	$tess = $person('tess@nl.local', 'Tess Teacher', false);

	$P = $ins('INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, NOW())',
		[$a, 'Steps project', '', $owen]);

	foreach ([[$owen, 'lead'], [$tess, 'lead']] as [$u, $role])
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $P, $u, $keys[$role]]);
		}

	foreach (['full', 'lead'] as $role)
		{
		$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], NL_MODULE . '.edit']);
		}

	$writeModule($mods . DIRECTORY_SEPARATOR . NL_MODULE, $moduleOf(NL_MODULE));

	if (!$child('accept', ['account' => $a, 'owen' => $owen, 'mods' => $mods]))
		{
		throw new \RuntimeException('zqgn was not accepted and switched on, so its forms cannot be tried');
		}

	$step = static fn (string $title, ?int $after): int => $ins('INSERT INTO m_zqgn_step (account_id, title, prev, course, added_by_id,'
		. ' created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())', [$a, $title, $after, $P, $tess]);
	$A = $step('A', null);
	$B = $step('B', $A);
	$C = $step('C', $B);

	$child('tess', ['account' => $a, 'mods' => $mods, 'tess' => $tess, 'project' => $P, 'steps' => ['A' => $A, 'B' => $B, 'C' => $C]]);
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
			bfm_selftest_purge($pdo, $a);
			$pdo->prepare('DELETE FROM accounts WHERE id = ?')->execute([$a]);
			}
		}
	catch (\Throwable $e)
		{
		$check('cleaned up', false, get_class($e) . ': ' . $e->getMessage());
		}

	$rmTree($tmp);
	$check('nothing left: no zqgn table, module row or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqgn\\_%'") === 0
		&& (int) $one("SELECT COUNT(*) FROM modules WHERE id IN ('zqgn', 'zqgm')") === 0 && !is_dir($tmp));
	}

echo 'NL ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
