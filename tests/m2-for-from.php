<?php
declare(strict_types=1);

/**
 * M2 self-test, part 1, section FF (M2 Part 7 step 7b, P7-Q4 A): the site
 * word's second shape, `for <person column> from <beside column>`, tried
 * with a throwaway module before Learning uses it. Check names start FF.
 *
 *   upload   (parent, ModuleCheck::check on zqfg) the base accepted, its
 *            review saying whose the row is; `once pupil` accepted (the site
 *            writes `pupil`); refused, each by its words: no `beside`, `from`
 *            naming another column than the beside one, beside a table that
 *            is not owned, a column that is not a `person` column, the person
 *            column also a field, also filled `with`, a shape of three words
 *            that is not `from`
 *   accept   (child) zqff accepted and switched on: `line` (owned, see all;
 *            pupil, course), `slot` (not owned), `mark` (owned, see all;
 *            line, pupil, points, course), `add_mark` (beside line, for pupil
 *            from line, once line)
 *   page     (child, Tess, the course's lead) a mark form beside each of
 *            the course's three lines, none beside Dan's line of another
 *            course, and no person list anywhere
 *   post     (child, Tess) beside Ann's line: 303, a mark Ann's (person_id
 *            and pupil), added by Tess, for that line; the log line by Tess
 *            "for" Ann; beside Bob's line with a crafted f_pupil naming Ann:
 *            the mark is Bob's
 *   again    (child, Tess) beside Ann's line again: 422, `once`'s words,
 *            nothing written; beside Dan's line (another course, which Tess
 *            may see): 404; beside a row that is not there: 404; no _beside:
 *            404
 *   pupil    (child, Ann) no form drawn; her page counts her own mark only;
 *            a crafted post beside her line: 403, nothing written
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "FF <passed> <failed>". Module ids zqff and zqfg. Everything is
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

const FF_MODULE   = 'zqff';
const FF_PASSWORD = 'Right-pass-m2p7s-ff';
const FF_ONCE     = 'Not saved: there is already one with this Line';

$stages = ['accept', 'page', 'post', 'again', 'pupil'];
$mode   = (string) ($argv[1] ?? 'main');

if ($mode !== 'main' && !in_array($mode, $stages, true))
	{
	echo 'usage: m2-for-from.php [' . implode('|', $stages) . " <context file>]\n";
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
	echo '  FAIL  FF ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-for-from');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

/**
 * The test module. $o: 'fields' add_mark's fields; 'with' its `with` lines;
 * 'words' its beside, for and once lines; 'blocks' the {field} blocks beside
 * mark.points'; 'walk' the table the page walks with the form inside; 'labels'
 * more of module.json's labels for `mark`.
 *
 * @param array{fields?:string, with?:string, words?:string, blocks?:string, walk?:string, labels?:array<string,array<string,string>>} $o
 * @return array<string, string|array<string,mixed>>
 */
$moduleOf = static function (string $id, array $o = []): array
	{
	$walk = $o['walk'] ?? 'line';

	return [
		'module.json' => [
			'id' => $id, 'name' => 'For from test', 'version' => '1.0.0', 'core' => '0.14.0',
			'permissions' => [
				['name' => $id . '.teach', 'scope' => 'project', 'label' => 'Teach', 'description' => 'Mark pupils\' work.',
					'roles' => ['lead', 'full']],
				['name' => $id . '.see', 'scope' => 'project', 'label' => 'See every pupil\'s work', 'description' => 'See every line and mark.',
					'roles' => ['lead', 'full']],
				],
			'pages' => [
				['path' => 'marks', 'sheet' => 'marks.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Marks'],
				],
			'tables' => [
				'line' => ['label' => 'Line', 'plural' => 'Lines', 'see_all' => $id . '.see'],
				'mark' => ['label' => 'Mark', 'plural' => 'Marks', 'see_all' => $id . '.see',
					'fields' => ['points' => ['label' => 'Points']] + ($o['labels'] ?? [])],
				],
			'log' => [
				['name' => $id . '.mark.added', 'says' => 'recorded a mark'],
				],
			],
		'install.cbs' => "{table line\n    owned\n    pupil     person\n    course    project\n}\n\n"
			. "{table slot\n    title     text 40\n    course    project\n}\n\n"
			. "{table mark\n    owned\n    line      id\n    slot      id\n    pupil     person\n    who       text 10\n    points    count\n"
			. "    course    project\n}\n",
		'actions.cbs' => "{action add_mark\n    kind    add\n    table   mark\n    fields  " . ($o['fields'] ?? 'points') . "\n"
			. ($o['with'] ?? "    with    course = \$project.id\n") . "    allow   {$id}.teach\n    log     {$id}.mark.added\n"
			. ($o['words'] ?? "    beside  line\n    for     pupil from line\n    once    line\n") . "}\n\n"
			. "{field mark.points\n    required\n    between 0 1000\n}\n\n"
			. ($o['blocks'] ?? "{field mark.line\n    one_of  line\n}\n"),
		'pages/marks.cbs' => "{data rows\n    from   {$walk}\n    where  course = \$project.id\n}\n\n"
			. "{data marks\n    from   mark\n    where  course = \$project.id\n    count  rows\n}\n\n"
			. "{page project}<h2>Marks</h2><p class=\"count\">{marks.count}</p>\n"
			. "{each r in rows}<p class=\"row\">{r.id}</p>{part form add_mark}{/each}\n{/page}\n",
		];
	};

$module = $moduleOf(FF_MODULE);

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods'], $ctx['owen']))
		{
		echo 'FF-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owen'], $mods))->accept(FF_MODULE, FF_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts zqff (`beside line`, `for pupil from line`, `once line`)', ($done['id'] ?? '') === FF_MODULE,
				$why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods))->switchOn(FF_MODULE) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';

			$user = (int) $ctx[$mode === 'pupil' ? 'ann' : 'tess'];
			// One child is one stage: the site's sheet engine keeps the rows it read for the whole process.
			$c    = $as($a, $user, $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['course'];
			$path = '/projects/' . $P . '/' . FF_MODULE . '/marks';

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-for-from'];
			$route  = ['id' => (string) $P, 'module' => FF_MODULE, 'path' => 'marks'];
			$answer = static function (\Closure $run): array
				{
				try
					{
					$r = $run();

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
			$get  = static fn (): array => $answer(static fn () => module_page_project((new Request('GET', $path, [], [],
				['REQUEST_METHOD' => 'GET'] + $server, [], $app))->withRouteParams($route), $deps));
			$send = static fn (?int $beside, array $fields): array => $answer(static fn () => module_post_project((new Request('POST', $path, [],
				[ModuleForms::ACTION_FIELD => 'add_mark', ModuleForms::OCCURRENCE_FIELD => '1']
				+ ($beside === null ? [] : [ModuleForms::BESIDE_FIELD => (string) $beside]) + $fields,
				['REQUEST_METHOD' => 'POST'] + $server, [], $app))->withRouteParams($route), $deps));
			$plain = static fn (array $r): string => trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($r['body']),
				ENT_QUOTES | ENT_HTML5, 'UTF-8')));
			$text  = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' ' . substr($plain($r), 0, 700);
			$rows  = static function (string $sql, array $p = []) use ($pdo): array
				{
				$s = $pdo->prepare($sql);
				$s->execute($p);

				return $s->fetchAll(\PDO::FETCH_ASSOC);
				};
			$marks  = static fn (): array => $rows('SELECT id, line, pupil, points, course, person_id, added_by_id FROM m_zqff_mark'
				. ' WHERE account_id = ? ORDER BY id', [$a]);
			$logs   = static fn (): array => $rows("SELECT actor_user_id, details FROM activity_log WHERE account_id = ? AND action = 'zqff.mark.added'"
				. ' ORDER BY id', [$a]);
			// The rows each form sits beside, in the order drawn.
			$besides = static function (string $html): array
				{
				$ids = [];
				$m   = [];
				preg_match_all('/<input[^>]*>/', $html, $m);

				foreach ($m[0] ?? [] as $tag)
					{
					if (str_contains($tag, 'name="' . ModuleForms::BESIDE_FIELD . '"') && preg_match('/value="(\d+)"/', $tag, $v) === 1)
						{
						$ids[] = (int) $v[1];
						}
					}

				return $ids;
				};
			$L = static fn (string $who): int => (int) $ctx['lines'][$who];

			if ($mode === 'page')
				{
				$r = $get();
				$check('Tess\'s page (200) draws a mark form beside each of the course\'s three lines, in order', $r['status'] === 200
					&& $besides($r['body']) === [$L('ann'), $L('bob'), $L('cy')], $text($r) . ' ' . json_encode($besides($r['body'])));
				$check('... none beside Dan\'s line of another course', !in_array($L('dan'), $besides($r['body']), true));
				$check('... and no person list anywhere (no f_pupil, no <select>)', !str_contains($r['body'], 'name="f_pupil"')
					&& !str_contains($r['body'], '<select'), substr($r['body'], 0, 900));
				$check('... each form asks for Points only', substr_count($r['body'], 'name="f_points"') === 3, substr($r['body'], 0, 900));
				}
			elseif ($mode === 'post')
				{
				$r   = $send($L('ann'), ['f_points' => '9']);
				$got = $marks();
				$check('beside Ann\'s line: 303, one mark', $r['status'] === 303 && count($got) === 1, $text($r) . ' ' . json_encode($got));
				$m = $got[0] ?? [];
				$check('... Ann\'s (person_id and pupil), added by Tess, for Ann\'s line, this course, 9 points',
					(int) ($m['person_id'] ?? 0) === (int) $ctx['ann'] && (int) ($m['pupil'] ?? 0) === (int) $ctx['ann']
					&& (int) ($m['added_by_id'] ?? 0) === (int) $ctx['tess'] && (int) ($m['line'] ?? 0) === $L('ann')
					&& (int) ($m['course'] ?? 0) === $P && (int) ($m['points'] ?? -1) === 9, json_encode($m));
				$log = $logs();
				$d   = json_decode((string) ($log[0]['details'] ?? ''), true);
				$check('... its log line by Tess, "for" Ann', count($log) === 1 && (int) $log[0]['actor_user_id'] === (int) $ctx['tess']
					&& (int) ($d['for_person'] ?? 0) === (int) $ctx['ann'], json_encode($log));

				$r   = $send($L('bob'), ['f_points' => '7', 'f_pupil' => (string) $ctx['ann']]);
				$bob = array_values(array_filter($marks(), static fn (array $x): bool => (int) $x['line'] === $L('bob')));
				$check('beside Bob\'s line with a crafted f_pupil naming Ann: 303, the mark is Bob\'s', $r['status'] === 303 && count($bob) === 1
					&& (int) $bob[0]['person_id'] === (int) $ctx['bob'] && (int) $bob[0]['pupil'] === (int) $ctx['bob'],
					$text($r) . ' ' . json_encode($marks()));
				}
			elseif ($mode === 'again')
				{
				$before = count($marks());
				$r      = $send($L('ann'), ['f_points' => '5']);
				$check('beside Ann\'s line again: 422 with `once`\'s words, nothing written', $r['status'] === 422
					&& str_contains($plain($r), FF_ONCE) && count($marks()) === $before, $text($r));
				$r = $send($L('dan'), ['f_points' => '5']);
				$check('beside Dan\'s line (another course, which Tess may see): 404, nothing written', $r['status'] === 404
					&& count($marks()) === $before, $text($r));
				$r = $send(987654321, ['f_points' => '5']);
				$check('beside a row that is not there: 404', $r['status'] === 404 && count($marks()) === $before, $text($r));
				$r = $send(null, ['f_points' => '5']);
				$check('with no _beside: 404', $r['status'] === 404 && count($marks()) === $before, $text($r));
				}
			else
				{
				$r = $get();
				$check('Ann\'s page (200) draws no mark form and counts her own mark only (1)', $r['status'] === 200
					&& $besides($r['body']) === [] && str_contains($r['body'], '<p class="count">1</p>'), $text($r));
				$before = count($marks());
				$r      = $send($L('ann'), ['f_points' => '100']);
				$check('Ann\'s crafted post beside her own line: 403, nothing written', $r['status'] === 403 && count($marks()) === $before,
					$text($r));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'FF-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-ff-' . bin2hex(random_bytes(4));
$mods = $tmp . DIRECTORY_SEPARATOR . 'modules';
mkdir($mods, 0775, true);

$command = static fn (string $which, string $file): string => '"' . PHP_BINARY . '" ' . escapeshellarg(__FILE__) . ' ' . $which . ' '
	. escapeshellarg($file);

$child = static function (string $which, array $context) use ($tmp, $json, $command, $check, &$pass, &$fail): bool
	{
	$file = $tmp . DIRECTORY_SEPARATOR . 'context-' . $which . '.json';
	file_put_contents($file, $json($context));

	$out  = [];
	$code = 0;
	exec($command($which, $file) . ' 2>&1', $out, $code);
	$last = (string) end($out);

	if (preg_match('/\AFF-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-for-from.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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
		. " AND (table_name LIKE 'm\\_zqff\\_%' OR table_name LIKE 'm\\_zqfg\\_%')")->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id IN ('zqff', 'zqfg')");
		}

	$pdo->exec("DELETE FROM modules WHERE id IN ('zqff', 'zqfg')");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqff.%' OR permission LIKE 'zqfg.%'");
	};

$std = "    beside  line\n    for     pupil from line\n    once    line\n";

// [name, $moduleOf options, how many faults, words the fault list must hold]
$cases = [
	['the base: beside line, for pupil from line, once line', [], 0, []],
	['`once pupil` (the site writes pupil)', ['words' => "    beside  line\n    for     pupil from line\n    once    pupil\n"], 0, []],
	['no `beside`', ['words' => "    for     pupil from line\n", 'blocks' => ''], 1, ['and the action says no `beside`']],
	['`from` another column than the beside one', ['words' => "    beside  line\n    for     pupil from slot\n    once    line\n"], 1,
		['and the action sits `beside line`. `from` names the action\'s own `beside` column.']],
	['beside a table that is not owned', ['words' => "    beside  slot\n    for     pupil from slot\n    once    slot\n",
		'blocks' => "{field mark.slot\n    one_of  slot\n}\n", 'walk' => 'slot'], 1,
		['`slot`, the table the form sits beside, is not marked `owned`']],
	['a column that is not a person column', ['words' => "    beside  line\n    for     who from line\n    once    line\n"], 1,
		['`who` is a text column']],
	['the person column also a field', ['fields' => 'points, pupil', 'labels' => ['pupil' => ['label' => 'Pupil']]], 1,
		['`pupil` is one of the action\'s `fields`']],
	['the person column also filled `with`', ['with' => "    with    course = \$project.id\n    with    pupil = \$reader.id\n"], 1,
		['`pupil` is filled `with` a page value too']],
	['three words that are not `from`', ['words' => "    beside  line\n    for     pupil by line\n    once    line\n"], 1,
		['or `for <column> from <beside column>`']],
	];

try
	{
	$clear();

	$registry = $c->get(ModuleRegistry::class);
	$options  = $c->get(Platform::class)->tableOptions();
	$n        = 0;

	foreach ($cases as [$name, $opts, $count, $words])
		{
		$dir = $tmp . DIRECTORY_SEPARATOR . 'upload' . DIRECTORY_SEPARATOR . 'c' . (++$n) . DIRECTORY_SEPARATOR . 'zqfg';
		$writeModule($dir, $moduleOf('zqfg', $opts));

		$out    = ModuleCheck::check($registry, $dir, 'zqfg', [], [], null, $options, [], []);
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
			$check('upload 1: the review says whose the row is', is_string($all) && str_contains($all, 'each row belongs to the person whose'
				. ' `line` row the form sits beside, filled into `pupil` by the site, never picked in the form'), substr((string) $all, 0, 900));
			}
		}

	// ============================================================== the site
	$writeModule($mods . DIRECTORY_SEPARATOR . FF_MODULE, $module);

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 For from', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(FF_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@ff.local', 'Owen Owner', true);
	$tess = $person('tess@ff.local', 'Tess Teacher', false);
	$ann  = $person('ann@ff.local', 'Ann Able', false);
	$bob  = $person('bob@ff.local', 'Bob Baker', false);
	$cy   = $person('cy@ff.local', 'Cy Cole', false);
	$dan  = $person('dan@ff.local', 'Dan Dunn', false);
	$ctx  = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'tess' => $tess, 'ann' => $ann, 'bob' => $bob, 'cy' => $cy, 'dan' => $dan];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('zqff was not accepted and switched on, so `for ... from` cannot be tried');
		}

	$project = static function (string $name) use ($pdo, $a, $owen): int
		{
		$pdo->prepare('INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, NOW())')
			->execute([$a, $name, '', $owen]);

		return (int) $pdo->lastInsertId();
		};
	$course = $project('FF course');
	$other  = $project('FF other course');
	$member = static function (int $project, int $user, string $role) use ($q, $a, $keys): void
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $project, $user, $keys[$role]]);
		};

	$member($course, $tess, 'lead');
	$member($other, $tess, 'lead');
	$member($course, $ann, 'contributor');
	$member($course, $bob, 'contributor');
	$member($course, $cy, 'contributor');
	$member($other, $dan, 'contributor');

	foreach (['lead' => ['teach', 'see'], 'full' => ['teach', 'see']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], FF_MODULE . '.' . $perm]);
			}
		}

	// Each pupil's line, theirs, as Learning's enrollment would be.
	$lines = [];

	foreach (['ann' => $course, 'bob' => $course, 'cy' => $course, 'dan' => $other] as $who => $where)
		{
		$q('INSERT INTO m_zqff_line (account_id, pupil, course, person_id, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())',
			[$a, $ctx[$who], $where, $ctx[$who], $tess]);
		$lines[$who] = (int) $pdo->lastInsertId();
		}

	$ctx += ['course' => $course, 'lines' => $lines];

	foreach (['page', 'post', 'again', 'pupil'] as $stage)
		{
		$child($stage, $ctx);
		}
	}
catch (\Throwable $e)
	{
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
	$check('nothing left: no zqff or zqfg table, module row or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND (table_name LIKE 'm\\_zqff\\_%' OR table_name LIKE 'm\\_zqfg\\_%')") === 0
		&& (int) $one("SELECT COUNT(*) FROM modules WHERE id IN ('zqff', 'zqfg')") === 0 && !is_dir($tmp));
	}

echo 'FF ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
