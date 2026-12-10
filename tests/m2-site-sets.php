<?php
declare(strict_types=1);

/**
 * M2 self-test, section ST (M2 Part 8 step 8a2, P8-Q3 A and Q5 A): the set
 * `projects` and the variable `$today` on a module's pages, tried first with a
 * throwaway module (zqpt, written here) before Homeschool Records uses them.
 * Check names start ST, then the stage.
 *
 * One account: Pat (a member of Garden, a plain project, and of the School
 * year, a project of zqpt's kind, with Math, a plain project, inside it),
 * Kim (a member of Math only), and Secret, a project neither is in. zqpt's
 * project page lists `projects` as walked, the School years with the projects
 * inside each (a walk inside a walk), `$today`, and its own `day` rows read
 * with `where on between $today.week_start and $today.week_end`.
 *
 *   accept  zqpt accepted and switched on; a sheet naming a {data projects}
 *           refused at upload, naming the set the page kind supplies
 *   pat     (Pat, on Garden) the set: Garden, Math (parent the School year),
 *           School year (its kind), ordered by name, not Secret; the walk
 *           inside a walk; $today as ModulePoints::today() gives it for her
 *           zone; this week's two day rows, not the ones a day either side
 *   kim     (Kim, on Math) the set is Math alone, with no parent (she may not
 *           see the School year)
 *
 * Run by bin/m2-selftest.php (part 4) in a process of its own; prints FAIL
 * lines and, last, "ST <passed> <failed>". Everything is removed at the end.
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
use Bfm\Core\Modules\ModuleKinds;
use Bfm\Core\Modules\ModulePoints;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;

const ST_PASSWORD = 'Right-pass-m2p8a2-st';
const ST_ID       = 'zqpt';
const ST_BAD      = 'zqpu';

$stages = ['accept', 'pat', 'kim'];
$mode   = (string) ($argv[1] ?? 'main');

if ($mode !== 'main' && !in_array($mode, $stages, true))
	{
	echo 'usage: m2-site-sets.php [' . implode('|', $stages) . " <context file>]\n";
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
	echo '  FAIL  ST ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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

/** The throwaway module's files: a kind, one table, one project page. $bad names a {data projects}. */
$write = static function (string $dir, string $id, bool $bad): void
	{
	@mkdir($dir . DIRECTORY_SEPARATOR . 'pages', 0775, true);
	file_put_contents($dir . DIRECTORY_SEPARATOR . 'module.json', json_encode([
		'id' => $id, 'name' => 'Site sets test ' . $id, 'version' => '0.1.0', 'core' => '0.14.0',
		'kinds' => [['name' => $id . '_year', 'label' => 'Test year', 'plural' => 'Test years', 'levels' => [['name' => 'Task', 'plural' => 'Tasks']]]],
		'pages' => [['path' => 'tree', 'sheet' => 'tree.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Tree']],
		], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
	file_put_contents($dir . DIRECTORY_SEPARATOR . 'install.cbs', "{table day\n    on    day\n    place project\n}\n");
	file_put_contents($dir . DIRECTORY_SEPARATOR . 'pages' . DIRECTORY_SEPARATOR . 'tree.cbs', ($bad
		? "{data projects\n    from   day\n}\n\n"
		: "{data days\n    from   day\n    where  on between \$today.week_start and \$today.week_end\n    order  on\n}\n\n")
		. "{page project}\n"
		. "<p class=\"today\">{\$today.day}|{\$today.week_start}|{\$today.week_end}</p>\n"
		. "<ul class=\"set\">{each p in projects}<li>{p.id}|{p.name}|{p.kind}|{p.parent}</li>{/each}</ul>\n"
		. "<ul class=\"nested\">{each y in projects}{if y.kind = \"" . $id . "_year\"}<li>{y.name}:{each c in projects}{if c.parent = y.id} {c.name}{/if}{/each}</li>{/if}{/each}</ul>\n"
		. ($bad ? '' : "<ul class=\"week\">{each d in days}<li>{d.on}</li>{/each}</ul>\n")
		. "{/page}\n");
	};

/** A container acting as $user in account $a, with the test's modules folder. */
$as = static function (int $a, int $user, string $mods) use ($services): Container
	{
	$c = $services();
	$c->value('modules.dir', $mods);
	$tenant = $c->get(TenantContext::class);
	$tenant->bind($a);
	$sessions = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
	$new      = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-site-sets');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

$admin = static fn (Container $c, int $a): ModuleAdminService => new ModuleAdminService(
	$c->get(ModuleRegistry::class), static fn (): \PDO => $c->get(\PDO::class), $c->get(TenantContext::class),
	$c->get(Permissions::class), $c->get(PermissionEngine::class), $c->get(SessionContext::class), $c->get(LoginThrottle::class),
	$c->get(CredentialStore::class), $c->get(ActivityLog::class), $c->get(Logger::class), $c->get(Platform::class), dirname(__DIR__),
	bfm_core_version(), static fn (): int => $a, null, null, static fn (string $id): array => $c->get(ModuleKinds::class)->inUse($id));

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['mods'], $ctx['run']['account'], $ctx['run']['user']))
		{
		echo 'ST-' . $mode . " 0 1\n";
		exit(1);
		}

	$mods = (string) $ctx['mods'];
	$run  = (array) $ctx['run'];
	$a    = (int) $run['account'];

	try
		{
		if ($mode === 'accept')
			{
			$why  = '';
			$done = null;
			$on   = false;

			try
				{
				$done = $admin($as($a, (int) $run['user'], $mods), $a)->accept(ST_ID, ST_PASSWORD, '192.0.2.10');
				$on   = $admin($as($a, (int) $run['user'], $mods), $a)->switchOn(ST_ID);
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('accept: ' . ST_ID . ' (the set `projects`, $today in a `where`) accepted and switched on', ($done['id'] ?? '') === ST_ID
				&& $on === true, $why !== '' ? $why : json_encode($done));

			$why = '';

			try
				{
				$admin($as($a, (int) $run['user'], $mods), $a)->accept(ST_BAD, ST_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('accept: a sheet naming {data projects} refused at upload, naming the set the page kind supplies',
				str_contains($why, 'supplies a set of that name'), $why);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';

			$c    = $as($a, (int) $run['user'], $mods);
			$deps = $c->get(Deps::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $run['project'];

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-site-sets'];
			$r      = ['status' => 0, 'body' => '', 'thrown' => ''];

			try
				{
				$resp = module_page_project((new Request('GET', '/projects/' . $P . '/' . ST_ID . '/tree', [], [], ['REQUEST_METHOD' => 'GET'] + $server, [], $app))
					->withRouteParams(['id' => (string) $P, 'module' => ST_ID, 'path' => 'tree']), $deps);
				$r    = ['status' => $resp->status, 'body' => $resp->body(), 'thrown' => ''];
				}
			catch (NotFound | Forbidden $e)
				{
				$r['thrown'] = get_class($e);
				}

			$list = static function (string $class) use ($r): array
				{
				$m = [];
				preg_match('~<ul class="' . $class . '">(.*?)</ul>~s', $r['body'], $m);
				preg_match_all('~<li>(.*?)</li>~s', $m[1] ?? '', $li);

				return array_map(static fn (string $s): string => trim(html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8')), $li[1]);
				};
			$today = [];
			preg_match('~<p class="today">(.*?)</p>~', $r['body'], $today);
			$want  = ModulePoints::today('America/Chicago');
			$show  = static fn (mixed $v): string => json_encode($v, JSON_UNESCAPED_UNICODE) . ' ' . $r['thrown'] . ' ' . $r['status'];
			$p     = (array) $ctx['projects'];

			if ($mode === 'pat')
				{
				$check('pat: the set is Garden, Math (inside the School year), School year (its kind), by name; not Secret', $list('set') === [
					$p['garden'] . '|Garden||', $p['math'] . '|Math||' . $p['year'], $p['year'] . '|School year|' . ST_ID . '_year|'], $show($list('set')));
				$check('pat: a walk inside a walk: each School year with the projects inside it', $list('nested') === ['School year: Math'],
					$show($list('nested')));
				$check('pat: $today is her day and its week, Monday to Sunday', ($today[1] ?? '') === $want['day'] . '|' . $want['week_start']
					. '|' . $want['week_end'] && $want['week_start'] <= $want['day'] && $want['day'] <= $want['week_end'], $show([$today[1] ?? null, $want]));
				$check('pat: `where on between $today.week_start and $today.week_end` reads this week\'s two rows only', $list('week')
					=== [$want['week_start'], $want['week_end']], $show($list('week')));
				}
			else
				{
				$check('kim: the set is Math alone, with no parent (she may not see the School year)', $list('set') === [$p['math'] . '|Math||'],
					$show($list('set')));
				$check('kim: ... and no School year to walk', $list('nested') === [], $show($list('nested')));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'ST-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-st-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\AST-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-site-sets.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

	foreach ([ST_ID, ST_BAD] as $id)
		{
		foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_" . $id . "\\_%'")
			->fetchAll(\PDO::FETCH_COLUMN) as $t)
			{
			$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
			}
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach ([ST_ID, ST_BAD] as $id)
		{
		foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
			{
			$pdo->exec("DELETE FROM `{$t}` WHERE module_id = '{$id}'");
			}

		$pdo->exec("DELETE FROM modules WHERE id = '{$id}'");
		$pdo->exec("UPDATE projects SET kind = NULL WHERE kind LIKE '{$id}\\_%'");
		}
	};

$accounts = [];

try
	{
	$clear();
	$write($mods . DIRECTORY_SEPARATOR . ST_ID, ST_ID, false);
	$write($mods . DIRECTORY_SEPARATOR . ST_BAD, ST_BAD, true);

	$hash = PasswordHasher::hash(ST_PASSWORD);
	$a    = $ins('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (?, ?, ?, NOW())',
		['M2 site sets', 'selftest-' . bin2hex(random_bytes(4)), 'America/Chicago']);
	$accounts[] = $a;
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $hash, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name, 'h' => $hash,
			'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$U = ['owen' => $person('owen@st.local', 'Owen Owner', true), 'pat' => $person('pat@st.local', 'Pat Parent', false),
		'kim' => $person('kim@st.local', 'Kim Kid', false)];

	$base = ['mods' => $mods];

	if (!$child('accept', $base + ['run' => ['account' => $a, 'user' => $U['owen']]]))
		{
		throw new \RuntimeException('the throwaway module was not accepted and switched on');
		}

	$project = static fn (?int $parent, string $name, ?string $kind): int => $ins('INSERT INTO projects (account_id, parent_id, name, description, kind,'
		. ' created_by_id, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())', [$a, $parent, $name, '', $kind, $U['owen']]);
	$member  = static fn (int $p, int $u, string $role) => $q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via,"
		. " added_by_id, created_at) VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $p, $u, $keys[$role]]);

	$P = ['year' => $project(null, 'School year', ST_ID . '_year'), 'garden' => $project(null, 'Garden', null), 'secret' => $project(null, 'Secret', null)];
	$P['math'] = $project($P['year'], 'Math', null);
	$member($P['year'], $U['pat'], 'lead');
	$member($P['garden'], $U['pat'], 'lead');
	$member($P['math'], $U['kim'], 'contributor');

	// Day rows: this week's Monday and Sunday, and a day either side.
	$w = ModulePoints::today('America/Chicago');
	foreach ([(new \DateTimeImmutable($w['week_start']))->modify('-1 day')->format('Y-m-d'), $w['week_start'], $w['week_end'],
		(new \DateTimeImmutable($w['week_end']))->modify('+1 day')->format('Y-m-d')] as $day)
		{
		$ins('INSERT INTO m_' . ST_ID . '_day (account_id, `on`, place, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())', [$a, $day, $P['garden']]);
		}

	$child('pat', $base + ['run' => ['account' => $a, 'user' => $U['pat'], 'project' => $P['garden']], 'projects' => $P]);
	$child('kim', $base + ['run' => ['account' => $a, 'user' => $U['kim'], 'project' => $P['math']], 'projects' => $P]);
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

		foreach ($accounts as $acct)
			{
			bfm_selftest_purge($pdo, (int) $acct);
			$pdo->prepare('DELETE FROM accounts WHERE id = ?')->execute([(int) $acct]);
			}
		}
	catch (\Throwable $e)
		{
		$check('cleaned up', false, get_class($e) . ': ' . $e->getMessage());
		}

	$rmTree($tmp);
	$check('nothing left: no zqpt table, module row, account or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND (table_name LIKE 'm\\_zqpt\\_%' OR table_name LIKE 'm\\_zqpu\\_%')") === 0
		&& (int) $one("SELECT COUNT(*) FROM modules WHERE id IN ('zqpt', 'zqpu')") === 0 && !is_dir($tmp)
		&& ($accounts === [] || (int) $one('SELECT COUNT(*) FROM accounts WHERE id IN (' . implode(',', array_map('intval', $accounts)) . ')') === 0));
	}

echo 'ST ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
