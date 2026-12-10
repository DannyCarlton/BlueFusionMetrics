<?php
declare(strict_types=1);

/**
 * M2 self-test, part 1, section CN (M2 Part 4 step 4b, P4-Q5 A): a clean-up
 * also removes the rows of the module's own tables that name a row it
 * removes (module.json `names`), down the chain, one Site log line a table;
 * tried with a throwaway module before Learning uses it. Check names start
 * CN.
 *
 *   upload  the base accepted, its review naming the tables down the chain;
 *           refused: a table down the chain that takes comments (named by
 *           the clean-up's line and the `names` that reaches it)
 *   accept  (child) zqcn accepted and switched on
 *   clean   (child) ModuleCleanupJob::runAccount: the old unfinished attempt
 *           gone, and its steps (one of them in the bin) and the mark on a
 *           step, down the chain; the old finished attempt, today's
 *           unfinished one, the old one in the bin, their steps and marks
 *           kept; a row of a table with no `names` (`other`) naming the
 *           removed attempt kept; another account's step holding the same
 *           number kept; one Site log line per table that lost rows, the
 *           chain's saying `with` attempt; a second run removes nothing and
 *           writes nothing
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "CN <passed> <failed>". Module ids: zqcm (folders only) and zqcn (on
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
use Bfm\Core\Cron\JobRegistry;
use Bfm\Core\Db\Platform;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Error\Logger;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Modules\ModuleAdminService;
use Bfm\Core\Modules\ModuleCheck;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;

const CN_MODULE   = 'zqcn';
const CN_PASSWORD = 'Right-pass-m2p4b';

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'accept', 'clean'], true))
	{
	echo "usage: m2-cleanup-names.php [accept|clean <context file>]\n";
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
	echo '  FAIL  CN ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-cleanup-names');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

/**
 * The test module: attempts (cleaned up after 30 days while unfinished),
 * steps naming an attempt, marks naming a step, and `other`, which holds an
 * attempt's number with no `names`. $tables is merged into module.json's
 * `tables` (to give the mark table comments, say).
 *
 * @return array<string, string|array<string,mixed>>
 */
$moduleOf = static function (string $id, array $tables = []): array
	{
	$base = [
		'attempt' => ['label' => 'Attempt', 'plural' => 'Attempts'],
		'step'    => ['label' => 'Step', 'plural' => 'Steps', 'names' => ['attempt' => 'attempt']],
		'mark'    => ['label' => 'Mark', 'plural' => 'Marks', 'names' => ['step' => 'step']],
		'other'   => ['label' => 'Other', 'plural' => 'Others'],
		];

	foreach ($tables as $t => $entry)
		{
		$base[$t] = $entry + ($base[$t] ?? []);
		}

	return [
		'module.json' => [
			'id' => $id, 'name' => 'Clean-up chain test', 'version' => '1.0.0', 'core' => '0.14.0',
			'pages' => [
				['path' => 'attempts', 'sheet' => 'attempts.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Attempts'],
				],
			'tables' => $base,
			],
		'install.cbs' => "{table attempt\n    title     text 100\n    finished  flag\n    course    project\n}\n\n"
			. "{table step\n    attempt   id\n    course    project\n}\n\n"
			. "{table mark\n    step      id\n    course    project\n}\n\n"
			. "{table other\n    attempt   id\n    course    project\n}\n",
		'actions.cbs' => "{cleanup attempt\n    older  30 days\n    where  finished = 0\n}\n",
		'pages/attempts.cbs' => "{data attempts\n    from   attempt\n    where  course = \$project.id\n    count  rows\n}\n\n"
			. "{page project}<h2>Attempts</h2><p class=\"count\">{attempts.count}</p>{/page}\n",
		];
	};

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods'], $ctx['owen']))
		{
		echo 'CN-' . $mode . " 0 1\n";
		exit(1);
		}

	$a    = (int) $ctx['account'];
	$mods = (string) $ctx['mods'];

	try
		{
		$c = $as($a, (int) $ctx['owen'], $mods);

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
				$done = $admin($c)->accept(CN_MODULE, CN_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts zqcn (a clean-up of attempt; step names attempt, mark names step)',
				($done['id'] ?? '') === CN_MODULE, $why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods))->switchOn(CN_MODULE) === true);
			}
		else
			{
			$pdo  = $c->get(\PDO::class);
			$jobs = [];

			foreach ($c->get(JobRegistry::class)->all() as $job)
				{
				$jobs[$job->name()] = $job;
				}

			$ids = static function (string $table, int $account) use ($pdo): array
				{
				$s = $pdo->prepare('SELECT id FROM m_zqcn_' . $table . ' WHERE account_id = ? ORDER BY id');
				$s->execute([$account]);

				return array_map('intval', $s->fetchAll(\PDO::FETCH_COLUMN));
				};
			$from = (int) $ctx['from'];

			$out = $jobs['modules.cleanups']->runAccount($a);
			$check('clean: one clean-up looked at, one attempt removed (the count is the clean-up\'s own table), no fault', $out['tables'] === 1
				&& $out['removed'] === 1 && $out['more'] === false && $out['fault'] === null, json_encode($out));

			$check('clean: the old unfinished attempt gone; the old finished one, today\'s unfinished one and the old one in the bin kept',
				$ids('attempt', $a) === [(int) $ctx['a2'], (int) $ctx['a3'], (int) $ctx['a4']], json_encode($ids('attempt', $a)));
			$check('clean: its three steps gone, the one in the bin too (it names a row going for good); the steps of the kept attempts kept',
				$ids('step', $a) === [(int) $ctx['s3'], (int) $ctx['s4'], (int) $ctx['s6']], json_encode($ids('step', $a)));
			$check('clean: down the chain, the mark on a removed step gone; the mark on a kept step kept', $ids('mark', $a) === [(int) $ctx['m2']],
				json_encode($ids('mark', $a)));
			$check('clean: `other`, which holds the removed attempt\'s number with no `names`, keeps its row', $ids('other', $a) === [(int) $ctx['o1']],
				json_encode($ids('other', $a)));
			$check('clean: another account\'s step holding the same attempt number is not touched', $ids('step', (int) $ctx['b'])
				=== [(int) $ctx['sb']], json_encode($ids('step', (int) $ctx['b'])));

			$s = $pdo->prepare("SELECT actor_user_id, for_user_id, actor_label, project_id, details FROM activity_log WHERE account_id = ? AND id > ?"
				. " AND action = 'module.cleaned_up' ORDER BY id");
			$s->execute([$a, $from]);
			$cl  = $s->fetchAll(\PDO::FETCH_ASSOC);
			$det = array_map(static fn (array $l): array => (array) json_decode((string) $l['details'], true), $cl);
			$check('clean: one Site log line per table that lost rows, three, the module\'s label, nobody, no project', count($cl) === 3
				&& array_filter($cl, static fn (array $l): bool => $l['actor_user_id'] !== null || $l['for_user_id'] !== null
				|| $l['actor_label'] !== 'module zqcn' || $l['project_id'] !== null) === [], json_encode($cl));
			$check('clean: ... the attempt\'s line as before; the step\'s and mark\'s with their counts and `with` attempt', $det === [
				['module' => 'zqcn', 'table' => 'attempt', 'removed' => 1, 'older_than_days' => 30, 'where' => true],
				['module' => 'zqcn', 'table' => 'step', 'removed' => 3, 'older_than_days' => 30, 'where' => true, 'with' => 'attempt'],
				['module' => 'zqcn', 'table' => 'mark', 'removed' => 1, 'older_than_days' => 30, 'where' => true, 'with' => 'attempt'],
				], json_encode($det));

			$out2 = $jobs['modules.cleanups']->runAccount($a);
			$s->execute([$a, $from]);
			$check('clean: a second run removes nothing and writes no line', $out2['removed'] === 0 && $out2['lines'] === []
				&& count($s->fetchAll()) === 3, json_encode($out2));
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'CN-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-cn-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\ACN-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-cleanup-names.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqcn\\_%'")
		->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id IN ('zqcn', 'zqcm')");
		}

	$pdo->exec("DELETE FROM modules WHERE id IN ('zqcn', 'zqcm')");
	};

try
	{
	$clear();

	$registry = $c->get(ModuleRegistry::class);
	$options  = $c->get(Platform::class)->tableOptions();

	// ============================================================ upload
	$dir = $tmp . DIRECTORY_SEPARATOR . 'upload' . DIRECTORY_SEPARATOR . 'base' . DIRECTORY_SEPARATOR . 'zqcm';
	$writeModule($dir, $moduleOf('zqcm'));
	$out    = ModuleCheck::check($registry, $dir, 'zqcm', [], [], null, $options, [], []);
	$faults = (array) $out['faults'];
	$review = json_encode($out['review'] ?? null, JSON_UNESCAPED_SLASHES);
	$check('CN upload 1: the base is accepted (0 faults)', $faults === [], implode(' | ', $faults));
	$check('CN upload 1: its review says the clean-up takes the rows down the chain with it', str_contains((string) $review,
		'clean-up: removes rows of m_zqcm_attempt older than 30 days that match its condition, and with them the rows of m_zqcm_step, m_zqcm_mark'
		. ' that name them'), (string) $review);

	$dir = $tmp . DIRECTORY_SEPARATOR . 'upload' . DIRECTORY_SEPARATOR . 'comments' . DIRECTORY_SEPARATOR . 'zqcm';
	$writeModule($dir, $moduleOf('zqcm', ['mark' => ['comments' => true]]));
	$faults = (array) ModuleCheck::check($registry, $dir, 'zqcm', [], [], null, $options, [], [])['faults'];
	$check('CN upload 2: a table down the chain that takes comments is refused at the clean-up\'s line, naming the `names` that reaches it',
		array_filter($faults, static fn (string $f): bool => str_contains($f, 'zqcm/actions.cbs (line 1): {cleanup attempt} also removes the rows'
		. ' of `mark` that name the rows it removes (module.json `tables` `mark` `names` `step` is `step`), and `mark` takes comments.')) !== [],
		implode(' | ', $faults));

	// ============================================================== the site
	$account = static function (string $name) use ($pdo): int
		{
		$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
			->execute(['n' => $name, 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);

		return (int) $pdo->lastInsertId();
		};
	$a    = $account('M2 Clean-up chain');
	$keys = bfm_selftest_seed($pdo, $a);
	$b    = $account('M2 Clean-up chain, another');
	bfm_selftest_seed($pdo, $b);

	$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
		. ' VALUES (:a, :l, :d, :h, :lim, 1, 1, NOW())')->execute(['a' => $a, 'l' => 'owen@cn.local', 'd' => 'Owen Owner',
		'h' => PasswordHasher::hash(CN_PASSWORD), 'lim' => $keys['full']]);
	$owen = (int) $pdo->lastInsertId();
	$P    = $ins('INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, NOW())',
		[$a, 'Attempts project', '', $owen]);

	$writeModule($mods . DIRECTORY_SEPARATOR . CN_MODULE, $moduleOf(CN_MODULE));
	$ctx = ['account' => $a, 'mods' => $mods, 'owen' => $owen];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('zqcn was not accepted and switched on, so its clean-up cannot be tried');
		}

	$old = 'UTC_TIMESTAMP() - INTERVAL 40 DAY';
	$attempt = static fn (string $title, int $finished, bool $aged, bool $binned = false): int => $ins('INSERT INTO m_zqcn_attempt'
		. ' (account_id, title, finished, course, added_by_id, created_at, updated_at, deleted_at) VALUES (?, ?, ?, ?, ?, '
		. ($aged ? $old : 'UTC_TIMESTAMP()') . ', UTC_TIMESTAMP(), ' . ($binned ? 'UTC_TIMESTAMP()' : 'NULL') . ')', [$a, $title, $finished, $P, $owen]);
	$row = static fn (string $table, string $column, int $named, bool $binned = false, ?int $account = null): int => $ins('INSERT INTO m_zqcn_'
		. $table . ' (account_id, ' . $column . ', course, added_by_id, created_at, updated_at, deleted_at) VALUES (?, ?, ?, ?, ' . $old
		. ', UTC_TIMESTAMP(), ' . ($binned ? 'UTC_TIMESTAMP()' : 'NULL') . ')', [$account ?? $a, $named, $P, $owen]);

	$a1 = $attempt('Old, unfinished', 0, true);
	$a2 = $attempt('Old, finished', 1, true);
	$a3 = $attempt('Today, unfinished', 0, false);
	$a4 = $attempt('Old, unfinished, in the bin', 0, true, true);
	$s1 = $row('step', 'attempt', $a1);
	$s2 = $row('step', 'attempt', $a1);
	$row('step', 'attempt', $a1, true);
	$s3 = $row('step', 'attempt', $a2);
	$s4 = $row('step', 'attempt', $a3);
	$s6 = $row('step', 'attempt', $a4);
	$row('mark', 'step', $s1);
	$m2 = $row('mark', 'step', $s3);
	$o1 = $row('other', 'attempt', $a1);
	$sb = $row('step', 'attempt', $a1, false, $b);

	$ctx += ['b' => $b, 'a2' => $a2, 'a3' => $a3, 'a4' => $a4, 's3' => $s3, 's4' => $s4, 's6' => $s6, 'm2' => $m2, 'o1' => $o1, 'sb' => $sb,
		'from' => (int) $one('SELECT COALESCE(MAX(id), 0) FROM activity_log WHERE account_id = ?', [$a])];
	unset($s2);

	$child('clean', $ctx);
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

		foreach ([$a ?? null, $b ?? null] as $acct)
			{
			if ($acct !== null)
				{
				bfm_selftest_purge($pdo, (int) $acct);
				$pdo->prepare('DELETE FROM accounts WHERE id = ?')->execute([(int) $acct]);
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('cleaned up', false, get_class($e) . ': ' . $e->getMessage());
		}

	$rmTree($tmp);
	$check('nothing left: no zqcn table, module row or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqcn\\_%'") === 0
		&& (int) $one("SELECT COUNT(*) FROM modules WHERE id IN ('zqcn', 'zqcm')") === 0 && !is_dir($tmp));
	}

echo 'CN ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
