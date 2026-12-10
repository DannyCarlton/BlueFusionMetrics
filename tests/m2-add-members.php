<?php
declare(strict_types=1);

/**
 * M2 self-test, part 1, section AM (M2 Part 7 step 7a, P7-Q3 A): the site
 * part `{part add_members}` and module.json's `add_members`, tried with a
 * throwaway module before Learning uses them. Check names start AM.
 *
 *   upload   (parent, ModuleCheck::check on zqan) the base accepted, its
 *            review saying who the part lists and what a press saves;
 *            refused, each by its words: the part with no `add_members`, an
 *            action with no `for`, `once pupil` and no `once` at all, a site
 *            permission and an unknown one as `holding`, the part twice, a
 *            button's words over 120 characters
 *   accept   (child) zqam accepted and switched on: `line` (owned, see all;
 *            pupil, course), `enroll` (add, for pupil, once course, pupil)
 *   pupil    (child, Ann, who takes courses) the roster shows no list and no
 *            button; a crafted press is refused (403), nothing written
 *   draw     (child, Tess, the course's lead) "Not listed yet ... (3): Ann
 *            Able, Bob Baker, Cy Cole" (Cy a member through the year above),
 *            the button with the module's words; Pat's line in the bin listed
 *            apart; not listed: Tess (no "Take courses"), Lee (a lead), Zed
 *            (no member), Ella (not active)
 *   press    (child, Tess) 303 to the page with "Saved."; one line each for
 *            Ann, Bob and Cy, theirs (person_id), added by Tess, this
 *            course's; three zqam.line.added lines by Tess "for" each
 *   after    (child, Tess) "Everyone holding ... is listed.", no button, Pat
 *            still listed apart; a second press is 404, nothing written
 *   late     (child, Tess, after Dan joins the course) only Dan listed; the
 *            press adds Dan's line alone
 *   own      (child, Ann) her roster counts her own line only (1)
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "AM <passed> <failed>". Module ids zqam and zqan. Everything is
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

const AM_MODULE   = 'zqam';
const AM_PASSWORD = 'Right-pass-m2p7a-am';
const AM_SAYS     = 'Add everyone who can take this';

$stages = ['accept', 'pupil', 'draw', 'press', 'after', 'late', 'own'];
$mode   = (string) ($argv[1] ?? 'main');

if ($mode !== 'main' && !in_array($mode, $stages, true))
	{
	echo 'usage: m2-add-members.php [' . implode('|', $stages) . " <context file>]\n";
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
	echo '  FAIL  AM ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-add-members');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

/**
 * The test module. $o: 'spec' module.json's add_members (null: none),
 * 'for' and 'once' the enroll action's lines, 'part' the roster's part line.
 *
 * @param array{spec?:?array<string,string>, for?:string, once?:string, part?:string} $o
 * @return array<string, string|array<string,mixed>>
 */
$moduleOf = static function (string $id, array $o = []): array
	{
	$spec = array_key_exists('spec', $o) ? $o['spec'] : ['action' => 'enroll', 'holding' => $id . '.take', 'says' => AM_SAYS];
	$json = [
		'id' => $id, 'name' => 'Add members test', 'version' => '1.0.0', 'core' => '0.14.0',
		'permissions' => [
			['name' => $id . '.take', 'scope' => 'project', 'label' => 'Take courses', 'description' => 'Be listed on the roster.',
				'roles' => ['contributor', 'full']],
			['name' => $id . '.teach', 'scope' => 'project', 'label' => 'Teach', 'description' => 'Add pupils to the roster.',
				'roles' => ['lead', 'full']],
			['name' => $id . '.see_all', 'scope' => 'project', 'label' => 'See every line', 'description' => 'See every pupil\'s line.',
				'roles' => ['lead', 'full']],
			['name' => $id . '.site', 'scope' => 'site', 'label' => 'A site thing', 'description' => 'A site permission, for one upload case.'],
			],
		'pages' => [
			['path' => 'roster', 'sheet' => 'roster.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Roster'],
			],
		'tables' => [
			'line' => ['label' => 'Line', 'plural' => 'Lines', 'see_all' => $id . '.see_all', 'fields' => ['pupil' => ['label' => 'Pupil']]],
			],
		'log' => [
			['name' => $id . '.line.added', 'says' => 'added a line'],
			],
		];

	if ($spec !== null)
		{
		$json['add_members'] = $spec;
		}

	return [
		'module.json' => $json,
		'install.cbs' => "{table line\n    owned\n    pupil     person\n    course    project\n}\n",
		'actions.cbs' => "{action enroll\n    kind    add\n    table   line\n    fields  pupil\n    with    course = \$project.id\n"
			. "    allow   {$id}.teach\n    log     {$id}.line.added\n" . ($o['for'] ?? "    for     pupil\n")
			. ($o['once'] ?? "    once    course, pupil\n") . "}\n\n"
			. "{field line.pupil\n    required\n}\n",
		'pages/roster.cbs' => "{data lines\n    from   line\n    where  course = \$project.id\n    count  rows\n}\n\n"
			. "{page project}<h2>Roster</h2><p class=\"count\">{lines.count}</p>\n" . ($o['part'] ?? "{part add_members}\n") . "{/page}\n",
		];
	};

$module = $moduleOf(AM_MODULE);

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods'], $ctx['owen']))
		{
		echo 'AM-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owen'], $mods))->accept(AM_MODULE, AM_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts zqam (`add_members`, {part add_members})', ($done['id'] ?? '') === AM_MODULE,
				$why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods))->switchOn(AM_MODULE) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';

			$user = (int) $ctx[in_array($mode, ['pupil', 'own'], true) ? 'ann' : 'tess'];
			// One child is one stage: the site's sheet engine keeps the rows it read for the whole process.
			$c    = $as($a, $user, $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['course'];
			$path = '/projects/' . $P . '/' . AM_MODULE . '/roster';

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-add-members'];
			$route  = ['id' => (string) $P, 'module' => AM_MODULE, 'path' => 'roster'];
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
			$get   = static fn (): array => $answer(static fn () => module_page_project((new Request('GET', $path, [], [],
				['REQUEST_METHOD' => 'GET'] + $server, [], $app))->withRouteParams($route), $deps));
			$press = static fn (): array => $answer(static fn () => module_post_project((new Request('POST', $path, [],
				[ModuleForms::PART_FIELD => 'add_members'], ['REQUEST_METHOD' => 'POST'] + $server, [], $app))->withRouteParams($route), $deps));
			$plain = static fn (array $r): string => trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($r['body']),
				ENT_QUOTES | ENT_HTML5, 'UTF-8')));
			$text  = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' ' . substr($plain($r), 0, 700);
			$rows  = static function (string $sql, array $p = []) use ($pdo): array
				{
				$s = $pdo->prepare($sql);
				$s->execute($p);

				return $s->fetchAll(\PDO::FETCH_ASSOC);
				};
			$lines = static fn (): array => $rows('SELECT id, pupil, course, person_id, added_by_id, deleted_at FROM m_zqam_line'
				. ' WHERE account_id = ? ORDER BY id', [$a]);
			$live  = static fn (): array => array_values(array_filter($lines(), static fn (array $l): bool => $l['deleted_at'] === null));
			$logs  = static fn (): array => $rows("SELECT actor_user_id, details FROM activity_log WHERE account_id = ? AND action = 'zqam.line.added'"
				. ' ORDER BY id', [$a]);
			$want  = 'Not listed yet, each holding ' . "\u{201C}" . 'Take courses' . "\u{201D}" . ' here';

			if ($mode === 'pupil')
				{
				$r = $get();
				$check('Ann\'s roster is drawn (200), with no list and no button', $r['status'] === 200 && !str_contains($plain($r), 'Not listed yet')
					&& !str_contains($plain($r), AM_SAYS) && !str_contains($r['body'], 'name="_part"'), $text($r));
				$before = count($lines());
				$r      = $press();
				$check('Ann\'s crafted press is refused (403), nothing written', $r['status'] === 403 && count($lines()) === $before, $text($r));
				}
			elseif ($mode === 'draw')
				{
				$r = $get();
				$p = $plain($r);
				$check('Tess\'s roster (200) lists the three, by name, with Cy from the year above', $r['status'] === 200
					&& str_contains($p, $want . ' (3): Ann Able, Bob Baker, Cy Cole.'), $text($r));
				$check('... and draws the button with the module\'s words, posting _part=add_members', str_contains($r['body'], 'name="_part"'
					. ' value="add_members"') && str_contains($p, AM_SAYS), substr($r['body'], 0, 900));
				$check('... and lists Pat apart, his line in the bin', str_contains($p, 'Listed, but in the bin (1): Pat Pine. Restore them from'
					. ' the Bin page to list them again.'), $text($r));

				// Only the part's own words: the page's header names the reader.
				$at   = strpos($r['body'], '<div class="module-add-members">');
				$part = $at === false ? '' : html_entity_decode(strip_tags(substr($r['body'], $at, 3000)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

				foreach (['Tess Teacher', 'Lee Lead', 'Zed Zero', 'Ella Gone'] as $who)
					{
					$check('... and does not list ' . $who, $part !== '' && !str_contains($part, $who), $part);
					}

				$check('... nothing written by drawing it', count($live()) === 0, json_encode($lines()));
				}
			elseif ($mode === 'press')
				{
				$r = $press();
				$check('Tess\'s press answers 303 back to the roster with "Saved."', $r['status'] === 303
					&& str_ends_with($r['location'], '/projects/' . $P . '/zqam/roster?done=saved'), $text($r));

				$got = $live();
				$by  = [];

				foreach ($got as $l)
					{
					$by[(int) $l['pupil']][] = $l;
					}

				foreach (['ann', 'bob', 'cy'] as $who)
					{
					$mine = $by[(int) $ctx[$who]] ?? [];
					$check('... one line for ' . $who . ', theirs, added by Tess, of this course', count($mine) === 1
						&& (int) $mine[0]['person_id'] === (int) $ctx[$who] && (int) $mine[0]['added_by_id'] === (int) $ctx['tess']
						&& (int) $mine[0]['course'] === $P, json_encode($mine));
					}

				$check('... and no other line', count($got) === 3, json_encode($got));
				$fors = [];

				foreach ($logs() as $l)
					{
					$d = json_decode((string) $l['details'], true);
					$fors[] = (int) $l['actor_user_id'] === (int) $ctx['tess'] ? (int) ($d['for_person'] ?? 0) : -1;
					}

				sort($fors);
				$want3 = [(int) $ctx['ann'], (int) $ctx['bob'], (int) $ctx['cy']];
				sort($want3);
				$check('... three zqam.line.added lines by Tess, one for each', $fors === $want3, json_encode($logs()));
				}
			elseif ($mode === 'after')
				{
				$r = $get();
				$p = $plain($r);
				$check('the roster now says everyone holding "Take courses" is listed, with no button', $r['status'] === 200
					&& str_contains($p, 'Everyone holding ' . "\u{201C}" . 'Take courses' . "\u{201D}" . ' here is listed.')
					&& !str_contains($r['body'], 'name="_part"'), $text($r));
				$check('... Pat still listed apart', str_contains($p, 'Listed, but in the bin (1): Pat Pine.'), $text($r));
				$check('... the count is 3 for Tess, who sees every line', str_contains($r['body'], '<p class="count">3</p>'), $text($r));
				$before = count($lines());
				$r      = $press();
				$check('a second press is 404 (no button drawn), nothing written', $r['status'] === 404 && count($lines()) === $before, $text($r));
				}
			elseif ($mode === 'late')
				{
				$r = $get();
				$check('after Dan joins, only Dan is listed', $r['status'] === 200 && str_contains($plain($r), $want . ' (1): Dan Dunn.'), $text($r));
				$r    = $press();
				$dans = array_values(array_filter($live(), static fn (array $l): bool => (int) $l['pupil'] === (int) $ctx['dan']));
				$check('... the press adds Dan\'s line alone (303; 4 lines)', $r['status'] === 303 && count($dans) === 1 && count($live()) === 4
					&& (int) $dans[0]['person_id'] === (int) $ctx['dan'], $text($r) . ' ' . json_encode($live()));
				}
			else
				{
				$r = $get();
				$check('Ann\'s roster counts her own line only (1)', $r['status'] === 200 && str_contains($r['body'], '<p class="count">1</p>'),
					$text($r));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'AM-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-am-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\AAM-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-add-members.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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
		. " AND (table_name LIKE 'm\\_zqam\\_%' OR table_name LIKE 'm\\_zqan\\_%')")->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id IN ('zqam', 'zqan')");
		}

	$pdo->exec("DELETE FROM modules WHERE id IN ('zqam', 'zqan')");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqam.%' OR permission LIKE 'zqan.%'");
	};

$long = str_repeat('Add them ', 15);

// [name, $moduleOf options, how many faults, words the fault list must hold]
$cases = [
	['the base', [], 0, []],
	['the part with no `add_members`', ['spec' => null], 1, ['places {part add_members}, and module.json says no `add_members`']],
	['an action with no `for`', ['for' => ''], 1, ['which says no `for <person column>`']],
	['`once pupil`', ['once' => "    once    pupil\n"], 1, ['which must say `once course, pupil` (it says `once pupil`)']],
	['no `once`', ['once' => ''], 1, ['which must say `once course, pupil`.']],
	['a site permission as `holding`', ['spec' => ['action' => 'enroll', 'holding' => 'zqan.site', 'says' => AM_SAYS]], 1,
		['`holding` is `zqan.site`, a site permission']],
	['an unknown permission as `holding`', ['spec' => ['action' => 'enroll', 'holding' => 'zqan.nothing', 'says' => AM_SAYS]], 1,
		['`holding` must be one of this module\'s own `permissions`']],
	['the part twice', ['part' => "{part add_members}\n{part add_members}\n"], 1, ['places {part add_members} 2 times; once is the most.']],
	['button words over 120 characters', ['spec' => ['action' => 'enroll', 'holding' => 'zqan.take', 'says' => $long]], 1,
		['`says` is the button\'s words: 1 to 120 characters']],
	// M2 Part 8 step 8b2 (P8-Q9 A): `add_members` as a list, each entry for some kinds.
	['a list of one entry with no `kinds`', ['spec' => [['action' => 'enroll', 'holding' => 'zqan.take', 'says' => AM_SAYS]]], 0, []],
	['`kinds` on the one object', ['spec' => ['action' => 'enroll', 'holding' => 'zqan.take', 'says' => AM_SAYS, 'kinds' => ['zqan_x']]], 1,
		['`kinds` is for a list of entries']],
	['two entries with no `kinds`', ['spec' => [['action' => 'enroll', 'holding' => 'zqan.take', 'says' => AM_SAYS],
		['action' => 'enroll', 'holding' => 'zqan.take', 'says' => AM_SAYS]]], 1, ['has 2 entries with no `kinds`']],
	['an entry naming a kind of a module not needed', ['spec' => [['action' => 'enroll', 'holding' => 'zqan.take', 'says' => AM_SAYS,
		'kinds' => ['zqxx_course']]]], 1, ['names `zqxx_course`, a kind of a module this one does not need']],
	['an entry naming an own kind the module does not bring', ['spec' => [['action' => 'enroll', 'holding' => 'zqan.take', 'says' => AM_SAYS,
		'kinds' => ['zqan_club']]]], 1, ['names `zqan_club`, which is not in this module\'s `kinds`']],
	['six entries', ['spec' => array_fill(0, 6, ['action' => 'enroll', 'holding' => 'zqan.take', 'says' => AM_SAYS])], 1,
		['`add_members` as a list holds 1 to 5 objects']],
	];

try
	{
	$clear();

	$registry = $c->get(ModuleRegistry::class);
	$options  = $c->get(Platform::class)->tableOptions();
	$n        = 0;

	foreach ($cases as [$name, $opts, $count, $words])
		{
		$dir = $tmp . DIRECTORY_SEPARATOR . 'upload' . DIRECTORY_SEPARATOR . 'c' . (++$n) . DIRECTORY_SEPARATOR . 'zqan';
		$writeModule($dir, $moduleOf('zqan', $opts));

		$out    = ModuleCheck::check($registry, $dir, 'zqan', [], [], null, $options, [], []);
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
			$check('upload 1: the review says who the part lists and what a press saves', is_string($all)
				&& str_contains($all, 'add members: {part add_members} lists the members holding zqan.take in the project (their own row or from'
				. ' a project above) with no row of m_zqan_line there yet, and one press saves a row for each through enroll, each row theirs'
				. ' (needs zqan.teach and zqan.see_all)'), substr((string) $all, 0, 900));
			}
		}

	// ============================================================== the site
	$writeModule($mods . DIRECTORY_SEPARATOR . AM_MODULE, $module);

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Add members', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner, bool $active = true) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, :act, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(AM_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0, 'act' => $active ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@am.local', 'Owen Owner', true);
	$tess = $person('tess@am.local', 'Tess Teacher', false);
	$ann  = $person('ann@am.local', 'Ann Able', false);
	$bob  = $person('bob@am.local', 'Bob Baker', false);
	$cy   = $person('cy@am.local', 'Cy Cole', false);
	$pat  = $person('pat@am.local', 'Pat Pine', false);
	$lee  = $person('lee@am.local', 'Lee Lead', false);
	$zed  = $person('zed@am.local', 'Zed Zero', false);
	$ella = $person('ella@am.local', 'Ella Gone', false, false);
	$dan  = $person('dan@am.local', 'Dan Dunn', false);
	$ctx  = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'tess' => $tess, 'ann' => $ann, 'bob' => $bob, 'cy' => $cy, 'pat' => $pat,
		'dan' => $dan];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('zqam was not accepted and switched on, so the part cannot be tried');
		}

	$project = static function (string $name, ?int $parent) use ($pdo, $a, $owen): int
		{
		$pdo->prepare('INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, ?, ?, ?, ?, NOW())')
			->execute([$a, $parent, $name, '', $owen]);

		return (int) $pdo->lastInsertId();
		};
	$year   = $project('AM year', null);
	$course = $project('AM course', $year);
	$member = static function (int $project, int $user, string $role) use ($q, $a, $keys): void
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $project, $user, $keys[$role]]);
		};

	$member($course, $tess, 'lead');
	$member($course, $lee, 'lead');
	$member($course, $ann, 'contributor');
	$member($course, $bob, 'contributor');
	$member($year, $cy, 'contributor');
	$member($course, $pat, 'contributor');
	$member($course, $ella, 'contributor');

	foreach (['lead' => ['teach', 'see_all'], 'contributor' => ['take'], 'full' => ['take', 'teach', 'see_all']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], AM_MODULE . '.' . $perm]);
			}
		}

	// Pat's line, in the bin: he is listed apart, never added again.
	$q('INSERT INTO m_zqam_line (account_id, pupil, course, person_id, added_by_id, created_at, updated_at, deleted_at, deleted_by_id)'
		. ' VALUES (?, ?, ?, ?, ?, NOW(), NOW(), NOW(), ?)', [$a, $pat, $course, $pat, $tess, $tess]);

	$ctx += ['course' => $course];

	foreach (['pupil', 'draw', 'press', 'after', 'late', 'own'] as $stage)
		{
		if ($stage === 'late')
			{
			$member($course, $dan, 'contributor');
			}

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
	$check('nothing left: no zqam or zqan table, module row or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND (table_name LIKE 'm\\_zqam\\_%' OR table_name LIKE 'm\\_zqan\\_%')") === 0
		&& (int) $one("SELECT COUNT(*) FROM modules WHERE id IN ('zqam', 'zqan')") === 0 && !is_dir($tmp));
	}

echo 'AM ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
