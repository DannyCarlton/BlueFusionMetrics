<?php
declare(strict_types=1);

/**
 * M2 self-test, part 1, section RR (M2 Part 4 step 4c, P4-Q2 A's first
 * change, 4c-Q1 A, engine 1.8.0): a reaction to a module's own line fills a
 * column from a column of the line's row, `with <column> = $event.row.<column>`,
 * tried with a throwaway module before Learning uses it. Check names start RR.
 *
 *   accept   (child) zqrr accepted and switched on: topics and attempts
 *            (a page form writes zqrr.attempt.added, the attempt naming a
 *            topic), steps (added by a reaction to that line, `with topic =
 *            $event.row.topic`, `with attempt = $event.row`); zqrx refused at
 *            upload, by its file and line, for reading a text column of the
 *            line's row (this site reads only id, person, project and item)
 *   post     (child, Wes) a topic, then an attempt naming it: in the same
 *            request the step names the attempt and the attempt's topic
 *   empty    (child, Wes) an attempt naming no topic: the step's topic is
 *            empty (the field is not required), the step still added
 *   wait     (child, Wes) two saves inside open transactions (nothing runs
 *            in the request); then the first one's topic and the second
 *            attempt itself are put in the bin
 *   sweep    (child, Wes) the sweep refuses both: one module.reaction_refused
 *            line each, the first naming the topic gone or in the bin, the
 *            second the row the event is about; no step added
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "RR <passed> <failed>". Module ids zqrr and zqrx. Everything is
 * removed at the end, and anything a crashed run left is removed first.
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
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Modules\ModuleAdminService;
use Bfm\Core\Modules\ModuleForms;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;

const RR_MODULE   = 'zqrr';
const RR_REFUSED  = 'zqrx';
const RR_PASSWORD = 'Right-pass-m2p4c-row';

$stages = ['accept', 'post', 'empty', 'wait', 'sweep'];
$mode   = (string) ($argv[1] ?? 'main');

if ($mode !== 'main' && !in_array($mode, $stages, true))
	{
	echo 'usage: m2-react-row.php [' . implode('|', $stages) . " <context file>]\n";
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
	echo '  FAIL  RR ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-react-row');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

/**
 * The test module: a topic and an attempt naming it, added from page forms;
 * a step added by a reaction to the attempt's line, naming the attempt and
 * the attempt's topic.
 *
 * @return array<string, string|array<string,mixed>>
 */
$moduleOf = static function (string $id, bool $readsText): array
	{
	return [
		'module.json' => [
			'id' => $id, 'name' => 'Reaction row test', 'version' => '1.0.0', 'core' => '0.14.0',
			'permissions' => [
				['name' => $id . '.write', 'scope' => 'project', 'label' => 'Write attempts', 'description' => 'Add topics and attempts.',
					'roles' => ['lead', 'contributor', 'full']],
				],
			'pages' => [
				['path' => 'topics', 'sheet' => 'topics.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Topics'],
				['path' => 'attempts', 'sheet' => 'attempts.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Attempts'],
				],
			'tables' => [
				'topic'   => ['shows' => 'title', 'label' => 'Topic', 'plural' => 'Topics', 'fields' => ['title' => ['label' => 'Title']]],
				'attempt' => ['shows' => 'title', 'label' => 'Attempt', 'plural' => 'Attempts',
					'fields' => ['title' => ['label' => 'Title'], 'topic' => ['label' => 'Topic']]],
				'step'    => ['label' => 'Step', 'plural' => 'Steps', 'fields' => ['topic' => ['label' => 'Topic'],
					'attempt' => ['label' => 'Attempt'], 'course' => ['label' => 'Course']] + ($readsText ? ['note' => ['label' => 'Note']] : [])],
				],
			'log' => [
				['name' => $id . '.topic.added', 'says' => 'added the topic {thing}'],
				['name' => $id . '.attempt.added', 'says' => 'added the attempt {thing}'],
				['name' => $id . '.step.added', 'says' => 'was given a step'],
				],
			],
		'install.cbs' => "{table topic\n    title     text 100\n    course    project\n}\n\n"
			. "{table attempt\n    title     text 100\n    topic     id\n    course    project\n}\n\n"
			. "{table step\n    topic     id\n    attempt   id\n    course    project\n" . ($readsText ? "    note      text 100\n" : '') . "}\n",
		'actions.cbs' => "{action add_topic\n    kind    add\n    table   topic\n    fields  title\n    with    course = \$project.id\n"
			. "    allow   {$id}.write\n    log     {$id}.topic.added\n}\n\n"
			. "{action add_attempt\n    kind    add\n    table   attempt\n    fields  title, topic\n    with    course = \$project.id\n"
			. "    allow   {$id}.write\n    log     {$id}.attempt.added\n}\n\n"
			. "{action add_step\n    kind    add\n    table   step\n    fields  topic, attempt, course" . ($readsText ? ', note' : '') . "\n"
			. "    allow   {$id}.write\n    log     {$id}.step.added\n}\n\n"
			. "{field topic.title\n    required\n    length  1 100\n}\n\n"
			. "{field attempt.title\n    required\n    length  1 100\n}\n\n"
			. "{field attempt.topic\n    one_of  topic\n}\n\n"
			. "{field step.topic\n    one_of  topic\n}\n\n"
			. "{field step.attempt\n    required\n    one_of  attempt\n}\n\n"
			. "{on {$id}.attempt.added\n    run   add_step\n    with  topic   = \$event.row.topic\n    with  attempt = \$event.row\n"
			. "    with  course  = \$event.project\n" . ($readsText ? "    with  note    = \$event.row.title\n" : '') . "}\n",
		'pages/topics.cbs' => "{page project}<h2>Topics</h2>\n{part form add_topic}\n{/page}\n",
		'pages/attempts.cbs' => "{page project}<h2>Attempts</h2>\n{part form add_attempt}\n{/page}\n",
		];
	};

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods'], $ctx['owen']))
		{
		echo 'RR-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owen'], $mods))->accept(RR_MODULE, RR_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts zqrr (`with topic = $event.row.topic` in a reaction to its own line)',
				($done['id'] ?? '') === RR_MODULE, $why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods))->switchOn(RR_MODULE) === true);

			$said = '';

			try
				{
				$admin($as($a, (int) $ctx['owen'], $mods))->accept(RR_REFUSED, RR_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$said = $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('zqrx is refused at upload, by its file and line, for reading a text column of the line\'s row (`$event.row.title`)',
				str_contains($said, 'zqrx/actions.cbs line ') && str_contains($said, '`$event.row.title`')
				&& str_contains($said, 'A reaction reads only an id, person, project or item column of the row its line is about.'), $said);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';

			$wes  = (int) $ctx['wes'];
			// One child is one stage: the site's sheet engine keeps the rows it read for the whole process.
			$c    = $as($a, $wes, $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['course'];

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-react-row'];
			$send   = static function (string $path, string $action, array $fields) use ($app, $server, $P, $deps): array
				{
				$req = (new Request('POST', '/projects/' . $P . '/' . RR_MODULE . '/' . $path, [], [ModuleForms::ACTION_FIELD => $action,
					ModuleForms::OCCURRENCE_FIELD => '1'] + $fields, ['REQUEST_METHOD' => 'POST'] + $server, [], $app))
					->withRouteParams(['id' => (string) $P, 'module' => RR_MODULE, 'path' => $path]);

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
			$steps  = static fn (): array => $rows('SELECT id, topic, attempt, course, added_by_id FROM m_zqrr_step WHERE account_id = ? ORDER BY id',
				[$a]);
			$newest = static fn (string $table): int => (int) ($rows('SELECT COALESCE(MAX(id), 0) AS m FROM m_zqrr_' . $table
				. ' WHERE account_id = ?', [$a])[0]['m'] ?? 0);
			$lines  = static fn (string $action, int $after): array => $rows('SELECT id, action, details FROM activity_log WHERE account_id = ?'
				. ' AND action = ? AND id > ? ORDER BY id', [$a, $action, $after]);
			$sweep  = static function () use ($c, $a): array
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
			$topic = static function (string $title) use ($send, $newest, $text, $check): int
				{
				$r = $send('topics', 'add_topic', ['f_title' => $title]);
				$id = $newest('topic');
				$check('the topic ' . $title . ' is added (303)', $r['status'] === 303 && $id > 0, $text($r));

				return $id;
				};

			if ($mode === 'post')
				{
				$t1     = $topic('Fractions');
				$before = count($steps());
				$r      = $send('attempts', 'add_attempt', ['f_title' => 'First', 'f_topic' => (string) $t1]);
				$new    = $newest('attempt');
				$check('an attempt naming the topic is saved (303)', $r['status'] === 303 && $new > 0, $text($r));
				$got = $steps();
				$check('in the same request the reaction\'s step names the attempt ($event.row) and the attempt\'s topic'
					. ' ($event.row.topic), its course the page\'s project, added for Wes', count($got) === $before + 1
					&& (int) end($got)['attempt'] === $new && (int) end($got)['topic'] === $t1 && (int) end($got)['course'] === $P
					&& (int) end($got)['added_by_id'] === $wes, json_encode($got));
				$check('no refusal written', $lines('module.reaction_refused', $from) === []);
				file_put_contents((string) $argv[2], json_encode($ctx + ['t1' => $t1]));
				}
			elseif ($mode === 'empty')
				{
				$before = count($steps());
				$r      = $send('attempts', 'add_attempt', ['f_title' => 'No topic', 'f_topic' => '']);
				$new    = $newest('attempt');
				$got    = $steps();
				$check('an attempt naming no topic: its step is still added, its topic empty (not required)', $r['status'] === 303
					&& count($got) === $before + 1 && (int) end($got)['attempt'] === $new && end($got)['topic'] === null,
					$text($r) . ' ' . json_encode($got));
				}
			elseif ($mode === 'wait')
				{
				$t2 = $topic('Decimals');
				$n  = count($steps());

				$pdo->beginTransaction();
				$r1 = $send('attempts', 'add_attempt', ['f_title' => 'Topic binned', 'f_topic' => (string) $t2]);
				$pdo->commit();
				$a1 = $newest('attempt');

				$pdo->beginTransaction();
				$r2 = $send('attempts', 'add_attempt', ['f_title' => 'Attempt binned', 'f_topic' => (string) $ctx['t1']]);
				$pdo->commit();
				$a2 = $newest('attempt');

				$check('two saves inside open transactions are saved (303), and nothing runs in the request', $r1['status'] === 303
					&& $r2['status'] === 303 && $a2 > $a1 && count($steps()) === $n, $text($r1) . ' | ' . $text($r2));

				$pdo->prepare('UPDATE m_zqrr_topic SET deleted_at = NOW() WHERE account_id = ? AND id = ?')->execute([$a, $t2]);
				$pdo->prepare('UPDATE m_zqrr_attempt SET deleted_at = NOW() WHERE account_id = ? AND id = ?')->execute([$a, $a2]);
				file_put_contents((string) $argv[2], json_encode($ctx + ['from' => $from, 'steps' => $n]));
				}
			else
				{
				$out = $sweep();
				$ref = $lines('module.reaction_refused', (int) $ctx['from']);
				$why = array_map(static fn (array $l): string => (string) (json_decode((string) $l['details'], true)['reason'] ?? ''), $ref);
				$check('the sweep refuses both, adding no step', ($out['refused'] ?? -1) === 2 && ($out['ran'] ?? -1) === 0
					&& count($steps()) === (int) $ctx['steps'], json_encode($out));
				$check('the first: its topic is in the bin ("Topic: the topic the row names is gone, or in the bin.")', count($why) === 2
					&& str_contains($why[0], 'Topic: the topic the row names is gone, or in the bin.'), json_encode($why));
				$check('the second: the attempt itself is in the bin ("the row the event is about is gone, or in the bin")', count($why) === 2
					&& str_contains($why[1], 'Topic: the row the event is about is gone, or in the bin.'), json_encode($why));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'RR-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-rr-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\ARR-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-react-row.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()"
		. " AND (table_name LIKE 'm\\_zqrr\\_%' OR table_name LIKE 'm\\_zqrx\\_%')")->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id IN ('zqrr', 'zqrx')");
		}

	$pdo->exec("DELETE FROM modules WHERE id IN ('zqrr', 'zqrx')");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqrr.%' OR permission LIKE 'zqrx.%'");
	};

try
	{
	$clear();
	$writeModule($mods . DIRECTORY_SEPARATOR . RR_MODULE, $moduleOf(RR_MODULE, false));
	$writeModule($mods . DIRECTORY_SEPARATOR . RR_REFUSED, $moduleOf(RR_REFUSED, true));

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Reaction row', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(RR_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@rr.local', 'Owen Owner', true);
	$wes  = $person('wes@rr.local', 'Wes Writer', false);
	$ctx  = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'wes' => $wes];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('zqrr was not accepted and switched on (or zqrx was not refused), so its reaction cannot be tried');
		}

	$pdo->prepare('INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, NOW())')
		->execute([$a, 'Topics project', '', $owen]);
	$course = (int) $pdo->lastInsertId();

	$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
		. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $course, $wes, $keys['lead']]);

	foreach (['lead', 'full'] as $role)
		{
		$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], RR_MODULE . '.write']);
		}

	$ctx += ['course' => $course];

	foreach (['post', 'empty', 'wait', 'sweep'] as $stage)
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
	$check('nothing left: no zqrr or zqrx table, module row or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND (table_name LIKE 'm\\_zqrr\\_%' OR table_name LIKE 'm\\_zqrx\\_%')") === 0
		&& (int) $one("SELECT COUNT(*) FROM modules WHERE id IN ('zqrr', 'zqrx')") === 0 && !is_dir($tmp));
	}

echo 'RR ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
