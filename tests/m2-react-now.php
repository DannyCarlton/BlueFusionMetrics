<?php
declare(strict_types=1);

/**
 * M2 self-test, part 1, section RN (M2 Part 4 step 4c, P4-Q2 A, the second
 * change): a reaction to a module's own line runs right after the save that
 * wrote the line, in the same request, tried with a throwaway module before
 * Learning uses it. Check names start RN.
 *
 *   accept   (child) zqrn accepted and switched on: attempts (a page form
 *            writes zqrn.attempt.added), steps (added by a reaction to that
 *            line, `with attempt = $event.row`)
 *   post     (child, Wes) the add's post answers 303; in the same process,
 *            before any sweep, its step is there, naming the new attempt, its
 *            line the module's automatic work for Wes; the module's cursor at
 *            the attempt's line; the sweep afterwards runs nothing
 *   json     (child, Wes) the same through a background post (behaviors.js's
 *            JSON answer)
 *   change   (child, Wes) a change writes zqrn.attempt.changed, which no
 *            reaction hears: nothing runs and the cursor stays where it was;
 *            the sweep later passes over it
 *   wait     (child, Wes) a save inside an open transaction: nothing runs
 *            in the request (the sweep's to take)
 *   catchup  (child, Wes) the next save runs the waiting entry's reaction
 *            first and its own after, in log order, one step each
 *   refuse   (child, Nia, without the reaction action's permission) the save
 *            stands (303); the reaction is refused in the same request:
 *            no step, one module.reaction_refused line with the reason, the
 *            cursor past it; the sweep does not try it again
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "RN <passed> <failed>". Module id zqrn. Everything is removed at the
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
use Bfm\Core\Cron\JobRegistry;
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
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;

const RN_MODULE   = 'zqrn';
const RN_PASSWORD = 'Right-pass-m2p4c';

$stages = ['accept', 'post', 'json', 'change', 'wait', 'catchup', 'refuse'];
$mode   = (string) ($argv[1] ?? 'main');

if ($mode !== 'main' && !in_array($mode, $stages, true))
	{
	echo 'usage: m2-react-now.php [' . implode('|', $stages) . " <context file>]\n";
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
	echo '  FAIL  RN ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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

$as = static function (int $a, int $user, string $mods) use ($services): Container
	{
	$c = $services();
	$c->value('modules.dir', $mods);
	$tenant = $c->get(TenantContext::class);
	$tenant->bind($a);
	$sessions  = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-react-now');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

/**
 * The test module: an attempt added from a page form; a step added by a
 * reaction to the attempt's line, naming it. `zqrn.mark` is the step
 * action's permission, which Nia lacks.
 *
 * @return array<string, string|array<string,mixed>>
 */
$module = [
	'module.json' => [
		'id' => RN_MODULE, 'name' => 'Reaction now test', 'version' => '1.0.0', 'core' => '0.14.0',
		'permissions' => [
			['name' => 'zqrn.write', 'scope' => 'project', 'label' => 'Write attempts', 'description' => 'Add and change attempts.',
				'roles' => ['lead', 'contributor', 'full']],
			['name' => 'zqrn.mark', 'scope' => 'project', 'label' => 'Be given steps', 'description' => 'A step is added for each attempt.',
				'roles' => ['lead', 'full']],
			],
		'pages' => [
			['path' => 'attempts', 'sheet' => 'attempts.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Attempts'],
			['path' => 'attempt/#', 'sheet' => 'attempt.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Attempt',
				'row' => 'attempt'],
			],
		'tables' => [
			'attempt' => ['shows' => 'title', 'label' => 'Attempt', 'plural' => 'Attempts', 'fields' => ['title' => ['label' => 'Title']]],
			'step'    => ['label' => 'Step', 'plural' => 'Steps', 'fields' => ['attempt' => ['label' => 'Attempt'], 'course' => ['label' => 'Course']]],
			],
		'log' => [
			['name' => 'zqrn.attempt.added', 'says' => 'added the attempt {thing}'],
			['name' => 'zqrn.attempt.changed', 'says' => 'changed the attempt {thing}'],
			['name' => 'zqrn.step.added', 'says' => 'was given a step'],
			],
		],
	'install.cbs' => "{table attempt\n    title     text 100\n    course    project\n}\n\n"
		. "{table step\n    attempt   id\n    course    project\n}\n",
	'actions.cbs' => "{action add_attempt\n    kind    add\n    table   attempt\n    fields  title\n    with    course = \$project.id\n"
		. "    allow   zqrn.write\n    log     zqrn.attempt.added\n}\n\n"
		. "{action change_attempt\n    kind    change\n    table   attempt\n    fields  title\n    allow   zqrn.write\n    rows    any\n"
		. "    log     zqrn.attempt.changed\n}\n\n"
		. "{action add_step\n    kind    add\n    table   step\n    fields  attempt, course\n    allow   zqrn.mark\n    log     zqrn.step.added\n}\n\n"
		. "{field attempt.title\n    required\n    length  1 100\n}\n\n"
		. "{field step.attempt\n    required\n    one_of  attempt\n}\n\n"
		. "{on zqrn.attempt.added\n    run   add_step\n    with  attempt = \$event.row\n    with  course  = \$event.project\n}\n",
	'pages/attempts.cbs' => "{data attempts\n    from   attempt\n    where  course = \$project.id\n    count  rows\n}\n\n"
		. "{page project}<h2>Attempts</h2><p class=\"count\">{attempts.count}</p>\n{part form add_attempt}\n{/page}\n",
	'pages/attempt.cbs' => "{data this\n    from   attempt\n    where  id = \$at.id\n}\n\n"
		. "{page project}{each a in this}<h2>{a.title}</h2>{/each}\n{part form change_attempt}\n{/page}\n",
	];

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods'], $ctx['owen']))
		{
		echo 'RN-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owen'], $mods))->accept(RN_MODULE, RN_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts zqrn (a reaction to its own line zqrn.attempt.added, `with attempt = $event.row`)',
				($done['id'] ?? '') === RN_MODULE, $why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods))->switchOn(RN_MODULE) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';

			$user = (int) $ctx[$mode === 'refuse' ? 'nia' : 'wes'];
			// One child is one stage: the site's sheet engine keeps the rows it read for the whole process.
			$c    = $as($a, $user, $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['course'];

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-react-now'];
			$send   = static function (string $path, string $action, array $fields, bool $asJson = false) use ($app, $server, $P, $deps): array
				{
				$srv = ['REQUEST_METHOD' => 'POST'] + ($asJson ? ['HTTP_ACCEPT' => 'application/json'] : []) + $server;
				$req = (new Request('POST', '/projects/' . $P . '/' . RN_MODULE . '/' . $path, [], [ModuleForms::ACTION_FIELD => $action,
					ModuleForms::OCCURRENCE_FIELD => '1'] + $fields, $srv, [], $app))
					->withRouteParams(['id' => (string) $P, 'module' => RN_MODULE, 'path' => $path]);

				try
					{
					$r = module_post_project($req, $deps);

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
			$text  = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' '
				. substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($r['body']))), 0, 600);
			$rows  = static function (string $sql, array $p = []) use ($pdo): array
				{
				$s = $pdo->prepare($sql);
				$s->execute($p);

				return $s->fetchAll(\PDO::FETCH_ASSOC);
				};
			$steps    = static fn (): array => $rows('SELECT id, attempt, course, added_by_id FROM m_zqrn_step WHERE account_id = ? ORDER BY id', [$a]);
			$attempts = static fn (): array => array_map('intval', array_column($rows('SELECT id FROM m_zqrn_attempt WHERE account_id = ?'
				. ' ORDER BY id', [$a]), 'id'));
			$cursor   = static fn (): int => (int) ($rows("SELECT last_log_id FROM module_cursors WHERE account_id = ? AND module_id = 'zqrn'",
				[$a])[0]['last_log_id'] ?? 0);
			$lines    = static fn (string $action, int $after): array => $rows('SELECT id, action, actor_user_id, for_user_id, actor_label,'
				. ' target_type, target_id, project_id, details FROM activity_log WHERE account_id = ? AND action = ? AND id > ? ORDER BY id',
				[$a, $action, $after]);
			$sweep    = static function () use ($c, $a): array
				{
				foreach ($c->get(JobRegistry::class)->all() as $job)
					{
					if ($job->name() === 'modules.reactions')
						{
						return $job->runAccount($a);
						}
					}

				return ['ran' => -1];
				};
			$from = (int) ($rows('SELECT COALESCE(MAX(id), 0) AS m FROM activity_log WHERE account_id = ?', [$a])[0]['m'] ?? 0);
			$wes  = (int) $ctx['wes'];

			if ($mode === 'post' || $mode === 'json')
				{
				$before = count($steps());
				$r      = $send('attempts', 'add_attempt', ['f_title' => $mode === 'post' ? 'First' : 'Second'], $mode === 'json');
				$new    = (int) (array_slice($attempts(), -1)[0] ?? 0);
				$ok     = $mode === 'post' ? $r['status'] === 303 : ($r['status'] === 200 && (json_decode($r['body'], true)['ok'] ?? null) === true);
				$why    = $ok ? '' : ' | decide: ' . json_encode($c->get(PermissionEngine::class)->decide($wes, 'zqrn.write', $P));
				$check('the add is saved (' . ($mode === 'post' ? '303' : 'a JSON answer {ok: true}') . ')', $ok && $new > 0, $text($r) . $why);

				$got = $steps();
				$check('in the same request, before any sweep, the reaction\'s step is there: one more, naming the new attempt, its course the'
					. ' page\'s project, added for Wes', count($got) === $before + 1 && (int) end($got)['attempt'] === $new
					&& (int) end($got)['course'] === $P && (int) end($got)['added_by_id'] === $wes, json_encode($got));

				$att  = $lines('zqrn.attempt.added', $from);
				$step = $lines('zqrn.step.added', $from);
				$check('its line is the module\'s automatic work for Wes, written after the attempt\'s line', count($step) === 1
					&& $step[0]['actor_label'] === 'module zqrn' && ((int) $step[0]['for_user_id'] === $wes || (int) $step[0]['actor_user_id'] === $wes)
					&& count($att) === 1 && (int) $step[0]['id'] > (int) $att[0]['id'], json_encode([$att, $step]));
				$check('the module\'s cursor stands at the attempt\'s line or past it', $att !== [] && $cursor() >= (int) $att[0]['id'],
					$cursor() . ' ' . json_encode($att));

				$out = $sweep();
				$check('the sweep afterwards runs nothing: the entry was taken once', ($out['ran'] ?? -1) === 0 && ($out['refused'] ?? -1) === 0
					&& count($steps()) === $before + 1, json_encode($out));
				file_put_contents((string) $argv[2], json_encode($ctx + [$mode === 'post' ? 'first' : 'second' => $new]));
				}
			elseif ($mode === 'change')
				{
				$was = $cursor();
				$n   = count($steps());
				$r   = $send('attempt/' . (int) $ctx['first'], 'change_attempt', ['f_title' => 'First, changed']);
				$chg = $lines('zqrn.attempt.changed', $from);
				$check('the change is saved (303) and writes zqrn.attempt.changed', $r['status'] === 303 && count($chg) === 1, $text($r));
				$check('no reaction hears it: no step, and the cursor stays where it was (the sweep\'s to pass over)', count($steps()) === $n
					&& $cursor() === $was && $was < (int) ($chg[0]['id'] ?? 0), $was . ' ' . $cursor() . ' ' . json_encode($chg));
				$sweep();
				$check('... which the sweep does: the cursor at the change\'s line or past it, still no step', count($steps()) === $n
					&& $cursor() >= (int) ($chg[0]['id'] ?? PHP_INT_MAX), (string) $cursor());
				}
			elseif ($mode === 'wait')
				{
				$n = count($steps());
				$pdo->beginTransaction();
				$r = $send('attempts', 'add_attempt', ['f_title' => 'Waiting']);
				$pdo->commit();
				$check('a save inside an open transaction is saved (303)', $r['status'] === 303, $text($r));
				$check('... and nothing runs in the request: no step yet, the cursor behind its line', count($steps()) === $n
					&& $cursor() < (int) ($lines('zqrn.attempt.added', $from)[0]['id'] ?? 0), (string) $cursor());
				file_put_contents((string) $argv[2], json_encode($ctx + ['waiting' => (int) (array_slice($attempts(), -1)[0] ?? 0)]));
				}
			elseif ($mode === 'catchup')
				{
				$n = count($steps());
				$r = $send('attempts', 'add_attempt', ['f_title' => 'Third']);
				$third = (int) (array_slice($attempts(), -1)[0] ?? 0);
				$got   = array_slice($steps(), $n);
				$check('the next save runs the waiting entry\'s reaction first and its own after, in log order, one step each', $r['status'] === 303
					&& count($got) === 2 && (int) $got[0]['attempt'] === (int) $ctx['waiting'] && (int) $got[1]['attempt'] === $third,
					$text($r) . ' ' . json_encode($got));
				$out = $sweep();
				$check('... and the sweep finds nothing left', ($out['ran'] ?? -1) === 0 && count($steps()) === $n + 2, json_encode($out));
				}
			else
				{
				$n = count($steps());
				$r = $send('attempts', 'add_attempt', ['f_title' => 'Refused step']);
				$check('Nia\'s add is saved (303): the save stands whatever its reaction does', $r['status'] === 303, $text($r));
				$ref = $lines('module.reaction_refused', $from);
				$det = (array) json_decode((string) ($ref[0]['details'] ?? ''), true);
				$check('in the same request the reaction is refused: no step; one module.reaction_refused line naming the event, the action and'
					. ' the missing permission', count($steps()) === $n && count($ref) === 1 && ($det['event'] ?? '') === 'zqrn.attempt.added'
					&& ($det['action'] ?? '') === 'add_step' && str_contains((string) ($det['reason'] ?? ''), '`zqrn.mark`'), json_encode($ref));
				$att = $lines('zqrn.attempt.added', $from);
				$check('... the cursor past it, and the sweep does not try it again', $att !== [] && $cursor() >= (int) $att[0]['id']
					&& ($sweep()['refused'] ?? -1) === 0 && count($steps()) === $n && count($lines('module.reaction_refused', $from)) === 1,
					(string) $cursor());
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'RN-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-rn-' . bin2hex(random_bytes(4));
$mods = $tmp . DIRECTORY_SEPARATOR . 'modules';
mkdir($mods, 0775, true);

$child = static function (string $which, array $context) use ($tmp, $json, $check, &$pass, &$fail): bool
	{
	$file = $tmp . DIRECTORY_SEPARATOR . 'context-' . $which . '.json';
	file_put_contents($file, $json($context));

	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg(__FILE__) . ' ' . $which . ' ' . escapeshellarg($file) . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\ARN-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-react-now.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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
$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();

$clear = static function () use ($pdo): void
	{
	$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqrn\\_%'")
		->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id = 'zqrn'");
		}

	$pdo->exec("DELETE FROM modules WHERE id = 'zqrn'");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqrn.%'");
	};

try
	{
	$clear();
	$writeModule($mods . DIRECTORY_SEPARATOR . RN_MODULE, $module);

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Reaction now', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(RN_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@rn.local', 'Owen Owner', true);
	$wes  = $person('wes@rn.local', 'Wes Writer', false);
	$nia  = $person('nia@rn.local', 'Nia Nomark', false);
	$ctx  = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'wes' => $wes, 'nia' => $nia];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('zqrn was not accepted and switched on, so its reaction cannot be tried');
		}

	$pdo->prepare('INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, NOW())')
		->execute([$a, 'Attempts project', '', $owen]);
	$course = (int) $pdo->lastInsertId();

	foreach ([[$wes, 'lead'], [$nia, 'contributor']] as [$u, $role])
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $course, $u, $keys[$role]]);
		}

	// The Limit "Full" allows both; the project role decides (Nia's gives no `zqrn.mark`).
	foreach (['lead' => ['write', 'mark'], 'contributor' => ['write'], 'full' => ['write', 'mark']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], RN_MODULE . '.' . $perm]);
			}
		}

	$ctx += ['course' => $course];

	foreach (['post', 'json', 'change', 'wait', 'catchup', 'refuse'] as $stage)
		{
		$child($stage, $ctx);
		$back = json_decode((string) @file_get_contents($tmp . DIRECTORY_SEPARATOR . 'context-' . $stage . '.json'), true);
		$ctx  = is_array($back) ? $back + $ctx : $ctx;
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
	$check('nothing left: no zqrn table, module row or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqrn\\_%'") === 0
		&& (int) $one("SELECT COUNT(*) FROM modules WHERE id = 'zqrn'") === 0 && !is_dir($tmp));
	}

echo 'RN ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
