<?php
declare(strict_types=1);

/**
 * M2 self-test, part 1, section NB (M2 Part 3 step 3i, P3-Q4 A): module.json
 * `tables.<t>.names`, a column naming a row of another of the module's own
 * tables, tried with a throwaway module before Learning uses it, at upload
 * and through the real page functions. Check names start NB.
 *
 *   upload  the base reads; refused: `names` not an object of 1 to 10, a
 *           column the table has not, a column that is not `id`, the
 *           table's own table, a table install.cbs has not, a table with no
 *           `project` column (its rows never go to a bin), a {field} whose
 *           `one_of` names another table, and a loop of `names`
 *   before  (child, Tess, a Lead holding the module's edit permission) the
 *           Topics page counts every mark and note; "Put in the bin" on topic
 *           T1 through the real post, confirmed (303 to `after_remove`)
 *   binned  (child) T1's two marks are hidden from the count, and the note
 *           on one of them too (a chain: note names mark, mark names topic);
 *           T2's mark and the mark naming no topic still count; nothing was
 *           written to the marks or the note; T1 is on the Bin page; T1
 *           restored through the real post (303 to the Bin page)
 *   restored (child) every mark and note counts again
 *   gone    (child) after T2's row is removed from the database by hand,
 *           T2's mark is hidden too (a row naming a row that is gone), and
 *           the note on it
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "NB <passed> <failed>". Module ids: zqnm (folders only) and zqnb (on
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

const NB_MODULE   = 'zqnb';
const NB_PASSWORD = 'Right-pass-m2p3i';

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'accept', 'before', 'binned', 'restored', 'gone'], true))
	{
	echo "usage: m2-names.php [accept|before|binned|restored|gone <context file>]\n";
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
	echo '  FAIL  NB ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 700) . ')' : '') . "\n";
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
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-names');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

/**
 * The test module, as module $id: topics (binned through a row page), marks
 * naming a topic, notes naming a mark. $names replaces the `names` of each
 * table given ([] leaves a table without); $install is added to install.cbs;
 * $oneOf is `{field mark.topic}`'s table.
 *
 * @return array<string, string|array<string,mixed>>
 */
$moduleOf = static function (string $id, ?array $names = null, string $install = '', string $oneOf = 'topic'): array
	{
	$names ??= ['mark' => ['topic' => 'topic'], 'note' => ['mark' => 'mark']];
	$tables = [
		'topic' => ['shows' => 'title', 'label' => 'Topic', 'plural' => 'Topics'],
		'mark'  => ['fields' => ['topic' => ['label' => 'Topic'], 'score' => ['label' => 'Score']]],
		'note'  => ['label' => 'Note', 'plural' => 'Notes'],
		];

	foreach ($names as $table => $n)
		{
		$tables[$table] ??= ['label' => ucfirst($table), 'plural' => ucfirst($table) . 's'];

		if ($n !== [])
			{
			$tables[$table]['names'] = $n;
			}
		}

	return [
		'module.json' => [
			'id' => $id, 'name' => 'Names test', 'version' => '1.0.0', 'core' => '0.14.0',
			'permissions' => [
				['name' => $id . '.edit', 'scope' => 'project', 'label' => 'Edit topics', 'description' => 'Add marks and bin topics.'],
				],
			'pages' => [
				['path' => 'topics', 'sheet' => 'topics.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Topics'],
				['path' => 'topic/#', 'sheet' => 'topic.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Topic',
					'row' => 'topic', 'after_remove' => 'topics'],
				],
			'log' => [
				['name' => $id . '.mark.added', 'says' => 'added a mark'],
				['name' => $id . '.topic.removed', 'says' => 'put the topic {thing} in the bin'],
				],
			'tables' => $tables,
			],
		'install.cbs' => "{table topic\n    title   text 100\n    course  project\n}\n\n"
			. "{table mark\n    topic   id\n    score   count\n    course  project\n}\n\n"
			. "{table note\n    mark    id\n    course  project\n}\n" . $install,
		'actions.cbs' => "{action add_mark\n    kind    add\n    table   mark\n    fields  topic, score\n    with    course = \$project.id\n"
			. "    allow   {$id}.edit\n    log     {$id}.mark.added\n}\n\n"
			. "{action drop_topic\n    kind    remove\n    table   topic\n    allow   {$id}.edit\n    rows    any\n"
			. "    log     {$id}.topic.removed\n}\n\n"
			. "{field mark.topic\n    one_of  {$oneOf}\n}\n",
		'pages/topics.cbs' => "{data marks\n    from   mark\n    where  course = \$project.id\n    count  rows\n}\n\n"
			. "{data notes\n    from   note\n    where  course = \$project.id\n    count  rows\n}\n\n"
			. "{page project}<h2>Topics</h2><p class=\"marks\">{marks.count}</p><p class=\"notes\">{notes.count}</p>{part form add_mark}{/page}\n",
		'pages/topic.cbs'  => "{page project}<h2>Topic {\$at.id}</h2>{part form drop_topic}{/page}\n",
		];
	};

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods']))
		{
		echo 'NB-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owen'], $mods))->accept(NB_MODULE, NB_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts zqnb (mark names topic, note names mark)', ($done['id'] ?? '') === NB_MODULE,
				$why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods))->switchOn(NB_MODULE) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';
			require_once $basePath . '/core/pages/items.php';

			$c    = $as($a, (int) $ctx['tess'], $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['project'];
			$T1   = (int) $ctx['t1'];

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-names'];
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
			$req = static function (string $method, string $path, array $post = []) use ($app, $server, $P): Request
				{
				return (new Request($method, '/projects/' . $P . '/' . NB_MODULE . '/' . $path, [], $post, ['REQUEST_METHOD' => $method] + $server,
					[], $app))->withRouteParams(['id' => (string) $P, 'module' => NB_MODULE, 'path' => $path]);
				};
			$text   = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' '
				. substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($r['body']))), 0, 500);
			$counts = static function () use ($hit, $req, $deps): array
				{
				$r = $hit(static fn (): Response => module_page_project($req('GET', 'topics'), $deps));
				$m = preg_match('~<p class="marks">(\d+)</p>~', $r['body'], $mm) === 1 ? (int) $mm[1] : -1;
				$n = preg_match('~<p class="notes">(\d+)</p>~', $r['body'], $nn) === 1 ? (int) $nn[1] : -1;

				return [$r['status'], $m, $n, $r];
				};
			$base = '/projects/' . $P . '/' . NB_MODULE . '/';

			[$status, $marks, $notes, $r] = $counts();

			if ($mode === 'before')
				{
				$check('before: the Topics page counts all four marks and both notes', $status === 200 && $marks === 4 && $notes === 2,
					$marks . ' ' . $notes . ' ' . $text($r));

				$r = $hit(static fn (): Response => module_post_project($req('POST', 'topic/' . $T1, [ModuleForms::ACTION_FIELD => 'drop_topic',
					ModuleForms::OCCURRENCE_FIELD => '1', ModuleForms::CONFIRM_FIELD => '1']), $deps));
				$gone = $pdo->query('SELECT deleted_at FROM m_zqnb_topic WHERE id = ' . $T1)->fetchColumn();
				$check('before: "Put in the bin" on T1, confirmed: 303 to `after_remove`, T1 in the bin', $r['status'] === 303
					&& $r['location'] === $base . 'topics?done=removed' && $gone !== null && $gone !== false, $text($r));
				}
			elseif ($mode === 'binned')
				{
				$check('binned: T1\'s two marks are hidden; T2\'s and the mark naming no topic still count (2)', $status === 200 && $marks === 2,
					$marks . ' ' . $text($r));
				$check('binned: the note on a mark of T1 is hidden too (note names mark, mark names topic); the other note counts (1)',
					$notes === 1, (string) $notes);
				$check('binned: nothing was written to the marks or notes (all four marks and both notes out of the bin in the database)',
					(int) $pdo->query('SELECT COUNT(*) FROM m_zqnb_mark WHERE deleted_at IS NULL')->fetchColumn() === 4
					&& (int) $pdo->query('SELECT COUNT(*) FROM m_zqnb_note WHERE deleted_at IS NULL')->fetchColumn() === 2);

				$list = $deps->moduleBin()->list($P);
				$check('binned: T1 is on the project\'s Bin page, named by its title', array_column($list[0]['rows'] ?? [], 'id') === [$T1]
					&& ($list[0]['rows'][0]['title'] ?? '') === 'Topic one', json_encode($list));

				$restore = (new Request('POST', '/projects/' . $P . '/bin/' . NB_MODULE . '/topic/' . $T1 . '/restore', [], [],
					['REQUEST_METHOD' => 'POST'] + $server, [], $app))->withRouteParams(['id' => (string) $P, 'module' => NB_MODULE,
					'table' => 'topic', 'row' => (string) $T1]);
				$r = $hit(static fn (): Response => module_row_restore($restore, $deps));
				$check('binned: T1 restored from the Bin page (303 back to it)', $r['status'] === 303
					&& $r['location'] === '/projects/' . $P . '/bin?done=row-restored', $text($r));
				}
			elseif ($mode === 'restored')
				{
				$check('restored: all four marks and both notes count again', $status === 200 && $marks === 4 && $notes === 2,
					$marks . ' ' . $notes . ' ' . $text($r));
				}
			else
				{
				$check('gone: with T2\'s row removed from the database, T2\'s mark is hidden too, and the note on it (3 marks, 1 note)',
					$status === 200 && $marks === 3 && $notes === 1, $marks . ' ' . $notes . ' ' . $text($r));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'NB-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-nb-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\ANB-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-names.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqnb\\_%'")
		->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id IN ('zqnb', 'zqnm')");
		}

	$pdo->exec("DELETE FROM modules WHERE id IN ('zqnb', 'zqnm')");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqnb.%'");
	};

$tooMany = [];

foreach (range(1, 11) as $n)
	{
	$tooMany['c' . $n] = 'topic';
	}

// [name, names (null: the base), extra install.cbs, one_of, how many faults, words the fault list must hold]
$cases = [
	['the base: mark names topic, note names mark', null, '', 'topic', 0, []],
	['`names` empty', ['mark' => (object) []], '', 'topic', 1, ['`names` must be an object of 1 to 10 columns']],
	['`names` of 11 columns', ['mark' => $tooMany], '', 'topic', 1, ['`names` must be an object of 1 to 10 columns']],
	['`names` naming a column the table has not', ['mark' => ['subject' => 'topic']], '', 'topic', 1,
		['`tables` `mark` says `names` `subject` is `topic`, and `mark` has no column `subject` in install.cbs']],
	['`names` on a column that is not `id`', ['mark' => ['score' => 'topic']], '', 'topic', 1,
		['`names` `score` is `topic`, and `score` is a `count` column']],
	['`names` naming its own table', ['note' => ['mark' => 'note']], '', 'topic', 1, ['`names` `mark` is `note`: its own table']],
	['`names` naming a table install.cbs has not', ['mark' => ['topic' => 'subject']], '', 'topic', 1,
		['install.cbs has no table `subject`']],
	['`names` naming a table with no `project` column', ['mark' => ['topic' => 'ref']], "\n{table ref\n    title   text 100\n}\n", 'topic', 1,
		['`ref` has no `project` column, so its rows never go to a bin']],
	['`names` from a table with no `project` column of its own (E2 6c, R-U1)', ['loose' => ['topic' => 'topic']],
		"\n{table loose\n    topic   id\n}\n", 'topic', 1, ['`loose` has no `project` column of its own']],
	['`names` and a {field}\'s one_of naming different tables', ['mark' => ['topic' => 'other']], "\n{table other\n    course  project\n}\n",
		'topic', 1,
		['`{field mark.topic}` says `one_of topic`']],
	];

try
	{
	$clear();

	$registry = $c->get(ModuleRegistry::class);
	$options  = $c->get(Platform::class)->tableOptions();
	$n        = 0;

	foreach ($cases as [$name, $names, $install, $oneOf, $count, $words])
		{
		$dir   = $tmp . DIRECTORY_SEPARATOR . 'upload' . DIRECTORY_SEPARATOR . 'c' . (++$n) . DIRECTORY_SEPARATOR . 'zqnm';
		$files = $moduleOf('zqnm', $names === null ? null : $names + ['mark' => ['topic' => 'topic'], 'note' => ['mark' => 'mark']], $install, $oneOf);
		$writeModule($dir, $files);

		$out    = ModuleCheck::check($registry, $dir, 'zqnm', [], [], null, $options, [], []);
		$faults = (array) $out['faults'];
		$ok     = count($faults) === $count;

		foreach ($words as $w)
			{
			$ok = $ok && array_filter($faults, static fn (string $f): bool => str_contains($f, $w)) !== [];
			}

		$check('NB upload ' . $n . ': ' . $name . ': ' . $count . ' fault(s)', $ok, implode(' | ', $faults));
		}

	// The loop, with a column for it: topic gets `note` (id) naming note; note names mark; mark names topic.
	$dir   = $tmp . DIRECTORY_SEPARATOR . 'upload' . DIRECTORY_SEPARATOR . 'loop' . DIRECTORY_SEPARATOR . 'zqnm';
	$files = $moduleOf('zqnm', ['topic' => ['note' => 'note'], 'mark' => ['topic' => 'topic'], 'note' => ['mark' => 'mark']]);
	$files['install.cbs'] = str_replace("{table topic\n    title   text 100\n", "{table topic\n    title   text 100\n    note    id\n",
		(string) $files['install.cbs']);
	$writeModule($dir, $files);
	$faults = (array) ModuleCheck::check($registry, $dir, 'zqnm', [], [], null, $options, [], [])['faults'];
	$check('NB upload: a loop of `names` (topic, note, mark, topic) is refused once, naming the tables in order', count($faults) === 1
		&& str_contains($faults[0], '`tables` `names` go round in a loop: topic, note, mark, topic.'), implode(' | ', $faults));

	// ============================================================== the site
	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Names', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(NB_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@nb.local', 'Owen Owner', true);
	$tess = $person('tess@nb.local', 'Tess Teacher', false);

	$P = $ins('INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, NOW())',
		[$a, 'Topics project', '', $owen]);

	foreach ([$owen, $tess] as $u)
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $P, $u, $keys['lead']]);
		}

	foreach (['full', 'lead'] as $role)
		{
		$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], NB_MODULE . '.edit']);
		}

	$writeModule($mods . DIRECTORY_SEPARATOR . NB_MODULE, $moduleOf(NB_MODULE));

	if (!$child('accept', ['account' => $a, 'owen' => $owen, 'mods' => $mods]))
		{
		throw new \RuntimeException('zqnb was not accepted and switched on, so its pages cannot be tried');
		}

	$topic = static fn (string $title): int => $ins('INSERT INTO m_zqnb_topic (account_id, title, course, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, ?, ?, NOW(), NOW())', [$a, $title, $P, $tess]);
	$mark  = static fn (?int $t): int => $ins('INSERT INTO m_zqnb_mark (account_id, topic, score, course, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, 1, ?, ?, NOW(), NOW())', [$a, $t, $P, $tess]);
	$note  = static fn (int $m): int => $ins('INSERT INTO m_zqnb_note (account_id, mark, course, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, ?, ?, NOW(), NOW())', [$a, $m, $P, $tess]);
	$T1 = $topic('Topic one');
	$T2 = $topic('Topic two');
	$m1 = $mark($T1);
	$mark($T1);
	$m3 = $mark($T2);
	$mark(null);
	$note($m1);
	$note($m3);

	$ctx = ['account' => $a, 'mods' => $mods, 'tess' => $tess, 'project' => $P, 't1' => $T1];

	foreach (['before', 'binned', 'restored'] as $who)
		{
		$child($who, $ctx);
		}

	$q('DELETE FROM m_zqnb_topic WHERE id = ?', [$T2]);
	$child('gone', $ctx);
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
	$check('nothing left: no zqnb table, module row or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqnb\\_%'") === 0
		&& (int) $one("SELECT COUNT(*) FROM modules WHERE id IN ('zqnb', 'zqnm')") === 0 && !is_dir($tmp));
	}

echo 'NB ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
