<?php
declare(strict_types=1);

/**
 * M2 self-test, part 1, section ON (M2 Part 7 step 7a, P7-Q5 A): the site's
 * word `once <column>, <column>` on an add action, tried with a throwaway
 * module before Learning uses it. Check names start ON.
 *
 *   upload   (parent, ModuleCheck::check on zqom) the base accepted, its
 *            review saying the rule; refused, each by its words: a column the
 *            table lacks, a column the action does not write, a `note`
 *            column, a column twice, a dotted name, six columns
 *   accept   (child) zqon accepted and switched on: `entry` (owned; once
 *            course, topic), `trigger`, `mark` (owned; once course, added by
 *            a reaction to zqon.trigger.added)
 *   post     (child, Wes) Alpha saved (303); Alpha again refused (422) with
 *            "Not saved: there is already one with this Course and Topic (it
 *            may be in the bin).", nothing written, no log line; Beta saved
 *   other    (child, Una) Alpha refused though Wes's row is not hers to see
 *            (whoever's); Delta saved
 *   bin      (child, Wes) Beta, put in the bin by the parent, still refuses
 *            a second Beta
 *   react    (child, Wes) a trigger saved; its reaction adds Wes's mark in
 *            the same request
 *   quiet    (child, Una) a trigger saved; its reaction finds the course's
 *            mark there: skipped quietly (no mark, no module.reaction_refused
 *            line, the cursor past it, the sweep finds nothing)
 *   race     (child, Wes, started while the parent holds zqon's row in
 *            account_modules, the lock ModuleSave takes)
 *            the child says when its post is sent; the post waits (still
 *            running a second and a half later, the post a second or more);
 *            the parent writes Gamma and commits; the save then sees it and
 *            is refused (422): one Gamma
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "ON <passed> <failed>". Module ids zqon and zqom. Everything is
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
use Bfm\Core\Modules\ModuleCheck;
use Bfm\Core\Modules\ModuleForms;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;

const ON_MODULE   = 'zqon';
const ON_PASSWORD = 'Right-pass-m2p7a';
const ON_REFUSED  = 'Not saved: there is already one with this Course and Topic (it may be in the bin).';

$stages = ['accept', 'post', 'other', 'bin', 'react', 'quiet', 'race'];
$mode   = (string) ($argv[1] ?? 'main');

if ($mode !== 'main' && !in_array($mode, $stages, true))
	{
	echo 'usage: m2-once.php [' . implode('|', $stages) . " <context file>]\n";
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
	echo '  FAIL  ON ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-once');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

/**
 * The test module, its id and the `once` line of add_entry given. `extra`
 * (written by nothing) and `body` (a note) are there for the upload cases.
 *
 * @return array<string, string|array<string,mixed>>
 */
$moduleOf = static function (string $id, string $onceLine): array
	{
	return [
		'module.json' => [
			'id' => $id, 'name' => 'Once test', 'version' => '1.0.0', 'core' => '0.14.0',
			'permissions' => [
				['name' => $id . '.write', 'scope' => 'project', 'label' => 'Write entries', 'description' => 'Add entries and triggers.',
					'roles' => ['lead', 'contributor', 'full']],
				['name' => $id . '.mark', 'scope' => 'project', 'label' => 'Be given marks', 'description' => 'A mark for a course.',
					'roles' => ['lead', 'full']],
				],
			'pages' => [
				['path' => 'entries', 'sheet' => 'entries.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Entries'],
				],
			'tables' => [
				'entry'   => ['shows' => 'topic', 'label' => 'Entry', 'plural' => 'Entries',
					'fields' => ['topic' => ['label' => 'Topic']]],
				'trigger' => ['shows' => 'title', 'label' => 'Trigger', 'plural' => 'Triggers', 'fields' => ['title' => ['label' => 'Title']]],
				'mark'    => ['label' => 'Mark', 'plural' => 'Marks', 'fields' => ['course' => ['label' => 'Course']]],
				],
			'log' => [
				['name' => $id . '.entry.added', 'says' => 'added the entry {thing}'],
				['name' => $id . '.trigger.added', 'says' => 'added the trigger {thing}'],
				['name' => $id . '.mark.added', 'says' => 'was given a mark'],
				],
			],
		'install.cbs' => "{table entry\n    owned\n    topic     text 40\n    extra     text 10\n    body      note\n    course    project\n}\n\n"
			. "{table trigger\n    title     text 40\n    course    project\n}\n\n"
			. "{table mark\n    owned\n    course    project\n}\n",
		'actions.cbs' => "{action add_entry\n    kind    add\n    table   entry\n    fields  topic\n    with    course = \$project.id\n"
			. "    allow   {$id}.write\n    log     {$id}.entry.added\n" . $onceLine . "}\n\n"
			. "{action add_trigger\n    kind    add\n    table   trigger\n    fields  title\n    with    course = \$project.id\n"
			. "    allow   {$id}.write\n    log     {$id}.trigger.added\n}\n\n"
			. "{action add_mark\n    kind    add\n    table   mark\n    fields  course\n    allow   {$id}.mark\n    log     {$id}.mark.added\n"
			. "    once    course\n}\n\n"
			. "{field entry.topic\n    required\n    length  1 40\n}\n\n"
			. "{field trigger.title\n    required\n    length  1 40\n}\n\n"
			. "{on {$id}.trigger.added\n    run   add_mark\n    with  course = \$event.project\n}\n",
		'pages/entries.cbs' => "{data entries\n    from   entry\n    where  course = \$project.id\n    count  rows\n}\n\n"
			. "{page project}<h2>Entries</h2><p class=\"count\">{entries.count}</p>\n{part form add_entry}\n{part form add_trigger}\n{/page}\n",
		];
	};

$module = $moduleOf(ON_MODULE, "    once    course, topic\n");

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods'], $ctx['owen']))
		{
		echo 'ON-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owen'], $mods))->accept(ON_MODULE, ON_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts zqon (`once course, topic` on an add, `once course` on an add a reaction runs)',
				($done['id'] ?? '') === ON_MODULE, $why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods))->switchOn(ON_MODULE) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';

			$user = (int) $ctx[in_array($mode, ['other', 'quiet'], true) ? 'una' : 'wes'];
			// One child is one stage: the site's sheet engine keeps the rows it read for the whole process.
			$c    = $as($a, $user, $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['course'];

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-once'];
			$send   = static function (string $action, array $fields) use ($app, $server, $P, $deps): array
				{
				// The page places add_entry's form first and add_trigger's second.
				$req = (new Request('POST', '/projects/' . $P . '/' . ON_MODULE . '/entries', [], [ModuleForms::ACTION_FIELD => $action,
					ModuleForms::OCCURRENCE_FIELD => $action === 'add_trigger' ? '2' : '1'] + $fields, ['REQUEST_METHOD' => 'POST'] + $server, [], $app))
					->withRouteParams(['id' => (string) $P, 'module' => ON_MODULE, 'path' => 'entries']);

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
			$says  = static fn (array $r, string $words): bool => str_contains(html_entity_decode(strip_tags($r['body']), ENT_QUOTES | ENT_HTML5,
				'UTF-8'), $words);
			$rows  = static function (string $sql, array $p = []) use ($pdo): array
				{
				$s = $pdo->prepare($sql);
				$s->execute($p);

				return $s->fetchAll(\PDO::FETCH_ASSOC);
				};
			$entries = static fn (string $topic): array => $rows('SELECT id, person_id, deleted_at FROM m_zqon_entry WHERE account_id = ?'
				. ' AND topic = ? ORDER BY id', [$a, $topic]);
			$marks   = static fn (): array => $rows('SELECT id, person_id, course FROM m_zqon_mark WHERE account_id = ? ORDER BY id', [$a]);
			$cursor  = static fn (): int => (int) ($rows("SELECT last_log_id FROM module_cursors WHERE account_id = ? AND module_id = 'zqon'",
				[$a])[0]['last_log_id'] ?? 0);
			$lines   = static fn (string $action, int $after): array => $rows('SELECT id, action, actor_user_id, for_user_id, actor_label,'
				. ' details FROM activity_log WHERE account_id = ? AND action = ? AND id > ? ORDER BY id', [$a, $action, $after]);
			$sweep   = static function () use ($c, $a): array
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
			$from    = (int) ($rows('SELECT COALESCE(MAX(id), 0) AS m FROM activity_log WHERE account_id = ?', [$a])[0]['m'] ?? 0);
			$refused = static function (string $name, array $r, string $topic, int $count) use ($check, $text, $says, $entries, $lines, &$from): void
				{
				$check($name . ': refused (422) with "' . ON_REFUSED . '"', $r['status'] === 422 && $says($r, ON_REFUSED), $text($r));
				$check($name . ': nothing written: still ' . $count . ' ' . $topic . ', no zqon.entry.added line', count($entries($topic)) === $count
					&& $lines('zqon.entry.added', $from) === [], json_encode([$entries($topic), $lines('zqon.entry.added', $from)]));
				};

			if ($mode === 'post')
				{
				$r = $send('add_entry', ['f_topic' => 'Alpha']);
				$check('Alpha is saved (303), one row, Wes\'s', $r['status'] === 303 && count($entries('Alpha')) === 1
					&& (int) $entries('Alpha')[0]['person_id'] === (int) $ctx['wes'], $text($r));
				$from = (int) ($rows('SELECT COALESCE(MAX(id), 0) AS m FROM activity_log WHERE account_id = ?', [$a])[0]['m'] ?? 0);
				$refused('Alpha again', $send('add_entry', ['f_topic' => 'Alpha']), 'Alpha', 1);
				$r = $send('add_entry', ['f_topic' => 'Beta']);
				$check('Beta, another topic in the same course, is saved (303)', $r['status'] === 303 && count($entries('Beta')) === 1, $text($r));
				}
			elseif ($mode === 'other')
				{
				$refused('Una\'s Alpha (Wes\'s row, which Una cannot see)', $send('add_entry', ['f_topic' => 'Alpha']), 'Alpha', 1);
				$r = $send('add_entry', ['f_topic' => 'Delta']);
				$check('Una\'s Delta is saved (303), hers', $r['status'] === 303 && count($entries('Delta')) === 1
					&& (int) $entries('Delta')[0]['person_id'] === (int) $ctx['una'], $text($r));
				}
			elseif ($mode === 'bin')
				{
				$check('Beta is in the bin (the parent put it there)', ($entries('Beta')[0]['deleted_at'] ?? null) !== null, json_encode($entries('Beta')));
				$refused('Beta while the first is in the bin', $send('add_entry', ['f_topic' => 'Beta']), 'Beta', 1);
				}
			elseif ($mode === 'react')
				{
				$r = $send('add_trigger', ['f_title' => 'First']);
				$got = $marks();
				$check('Wes\'s trigger is saved (303); in the same request its reaction adds the course\'s mark, Wes\'s', $r['status'] === 303
					&& count($got) === 1 && (int) $got[0]['person_id'] === (int) $ctx['wes'] && (int) $got[0]['course'] === $P,
					$text($r) . ' ' . json_encode($got));
				}
			elseif ($mode === 'quiet')
				{
				$r   = $send('add_trigger', ['f_title' => 'Second']);
				$trg = $lines('zqon.trigger.added', $from);
				$check('Una\'s trigger is saved (303)', $r['status'] === 303 && count($trg) === 1, $text($r));
				$check('its reaction finds the course\'s mark there (Wes\'s): no second mark', count($marks()) === 1, json_encode($marks()));
				$check('... skipped quietly: no module.reaction_refused line, no zqon.mark.added line', $lines('module.reaction_refused', $from) === []
					&& $lines('zqon.mark.added', $from) === [], json_encode($lines('module.reaction_refused', $from)));
				$check('... the cursor past the trigger\'s line', $trg !== [] && $cursor() >= (int) $trg[0]['id'], $cursor() . ' ' . json_encode($trg));
				$out = $sweep();
				$check('... and the sweep finds nothing to run or refuse', ($out['ran'] ?? -1) === 0 && ($out['refused'] ?? -1) === 0
					&& count($marks()) === 1, json_encode($out));
				}
			else
				{
				// Tell the parent the post is about to be sent; it holds the lock a second and a half more.
				file_put_contents((string) $argv[2] . '.ready', '1');
				$t0 = microtime(true);
				$r  = $send('add_entry', ['f_topic' => 'Gamma']);
				$check('the save waited for the account\'s lock (a second or more)', microtime(true) - $t0 >= 1.0,
					sprintf('%.2f s', microtime(true) - $t0));
				$check('... then saw the Gamma written meanwhile and is refused (422) with "' . ON_REFUSED . '"', $r['status'] === 422
					&& $says($r, ON_REFUSED), $text($r));
				$check('... one Gamma, the parent\'s', count($entries('Gamma')) === 1, json_encode($entries('Gamma')));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'ON-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-on-' . bin2hex(random_bytes(4));
$mods = $tmp . DIRECTORY_SEPARATOR . 'modules';
mkdir($mods, 0775, true);

$command = static fn (string $which, string $file): string => '"' . PHP_BINARY . '" ' . escapeshellarg(__FILE__) . ' ' . $which . ' '
	. escapeshellarg($file);

$tally = static function (string $which, array $out, int $code) use ($check, &$pass, &$fail): bool
	{
	$last = (string) end($out);

	if (preg_match('/\AON-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-once.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

$child = static function (string $which, array $context) use ($tmp, $json, $command, $tally): bool
	{
	$file = $tmp . DIRECTORY_SEPARATOR . 'context-' . $which . '.json';
	file_put_contents($file, $json($context));

	$out  = [];
	$code = 0;
	exec($command($which, $file) . ' 2>&1', $out, $code);

	return $tally($which, $out, $code);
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
		. " AND (table_name LIKE 'm\\_zqon\\_%' OR table_name LIKE 'm\\_zqom\\_%')")->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id IN ('zqon', 'zqom')");
		}

	$pdo->exec("DELETE FROM modules WHERE id IN ('zqon', 'zqom')");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqon.%' OR permission LIKE 'zqom.%'");
	};

// [name, add_entry's `once` line, how many faults, words the fault list must hold]
$cases = [
	['the base: once course, topic', "    once    course, topic\n", 0, []],
	['a column the table lacks', "    once    course, nothing\n", 1, ['`entry` has no column `nothing`']],
	['a column the action does not write', "    once    course, extra\n", 1, ['the action does not write `extra`']],
	['a note column', "    once    body\n", 1, ['`body` is a `note` column']],
	['a column twice', "    once    topic, topic\n", 1, ['names `topic` twice']],
	['a dotted name', "    once    entry.topic\n", 1, ['which is written `once <column>, <column>`']],
	['six columns', "    once    a, b, c, d, e, f\n", 1, ['1 to 5 columns of `entry`']],
	];

try
	{
	$clear();

	$registry = $c->get(ModuleRegistry::class);
	$options  = $c->get(Platform::class)->tableOptions();
	$n        = 0;

	foreach ($cases as [$name, $line, $count, $words])
		{
		$dir = $tmp . DIRECTORY_SEPARATOR . 'upload' . DIRECTORY_SEPARATOR . 'c' . (++$n) . DIRECTORY_SEPARATOR . 'zqom';
		$writeModule($dir, $moduleOf('zqom', $line));

		$out    = ModuleCheck::check($registry, $dir, 'zqom', [], [], null, $options, [], []);
		$faults = (array) $out['faults'];
		$ok     = count($faults) === $count;

		foreach ($words as $w)
			{
			$ok = $ok && array_filter($faults, static fn (string $f): bool => str_contains($f, $w)) !== [];
			}

		$check('upload ' . $n . ': ' . $name . ': ' . $count . ' fault(s)', $ok, implode(' | ', $faults));

		if ($n === 1)
			{
			$all = print_r($out, true);
			$check('upload 1: the review says the rule (`entry` with the same `course` and `topic`; `mark` with the same `course`)',
				is_string($all) && str_contains($all, 'refused when a row of `entry`, in the bin or not and whoever\'s, already holds the same'
				. ' `course` and `topic`') && str_contains($all, 'already holds the same `course`; a reaction it stops is skipped quietly'),
				substr((string) $all, 0, 900));
			}
		}

	// ============================================================== the site
	$writeModule($mods . DIRECTORY_SEPARATOR . ON_MODULE, $module);

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Once', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(ON_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@on.local', 'Owen Owner', true);
	$wes  = $person('wes@on.local', 'Wes Writer', false);
	$una  = $person('una@on.local', 'Una Other', false);
	$ctx  = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'wes' => $wes, 'una' => $una];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('zqon was not accepted and switched on, so `once` cannot be tried');
		}

	$pdo->prepare('INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, NOW())')
		->execute([$a, 'Once course', '', $owen]);
	$course = (int) $pdo->lastInsertId();

	foreach ([$wes, $una] as $u)
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $course, $u, $keys['lead']]);
		}

	foreach (['lead' => ['write', 'mark'], 'contributor' => ['write'], 'full' => ['write', 'mark']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], ON_MODULE . '.' . $perm]);
			}
		}

	$ctx += ['course' => $course];

	foreach (['post', 'other', 'bin', 'react', 'quiet'] as $stage)
		{
		if ($stage === 'bin')
			{
			$q("UPDATE m_zqon_entry SET deleted_at = NOW(), deleted_by_id = ? WHERE account_id = ? AND topic = 'Beta'", [$wes, $a]);
			}

		$child($stage, $ctx);
		}

	// The race: the parent holds zqon's row for the account (ModuleSave's lock) while the child's save starts.
	$file = $tmp . DIRECTORY_SEPARATOR . 'context-race.json';
	file_put_contents($file, $json($ctx));
	$pdo->beginTransaction();
	$q("SELECT module_id FROM account_modules WHERE account_id = ? AND module_id = 'zqon' FOR UPDATE", [$a]);

	$pipes = [];
	$proc  = proc_open($command('race', $file), [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);

	if (!is_resource($proc))
		{
		$pdo->rollBack();
		throw new \RuntimeException('the race child could not be started');
		}

	// The child writes <context>.ready just before its post; then the lock is held 1.5 s more.
	$ready = $file . '.ready';
	$until = microtime(true) + 60;

	while (!is_file($ready) && microtime(true) < $until && (proc_get_status($proc)['running'] ?? false))
		{
		usleep(100000);
		}

	$check('race: the child reached its post while the parent holds the account\'s lock', is_file($ready));
	usleep(1500000);
	$st = proc_get_status($proc);
	$check('race: a second and a half later the child is still waiting', ($st['running'] ?? false) === true, json_encode($st));

	$q('INSERT INTO m_zqon_entry (account_id, topic, course, person_id, added_by_id, created_at, updated_at)'
		. " VALUES (?, 'Gamma', ?, ?, ?, NOW(), NOW())", [$a, $course, $owen, $owen]);
	$pdo->commit();

	$got = (string) stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	$code = proc_close($proc);
	$tally('race', array_values(array_filter(preg_split('/\R/', trim($got)) ?: [], static fn (string $l): bool => $l !== '')), $code);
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
	$check('nothing left: no zqon or zqom table, module row or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND (table_name LIKE 'm\\_zqon\\_%' OR table_name LIKE 'm\\_zqom\\_%')") === 0
		&& (int) $one("SELECT COUNT(*) FROM modules WHERE id IN ('zqon', 'zqom')") === 0 && !is_dir($tmp));
	}

echo 'ON ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
