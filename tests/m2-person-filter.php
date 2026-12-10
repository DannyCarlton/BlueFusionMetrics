<?php
declare(strict_types=1);

/**
 * M2 self-test, section PN (M2 Part 7, P7-Q1 A): the site's filter `|person`,
 * a person's name from their number, tried with throwaway modules before
 * Learning uses it, through the real Modules service and the real
 * ModulePoints (its home.blocks and project.after points, drawn as the site
 * draws them). Check names start PN.
 *
 *   accept    (child) zqpn accepted and switched on: plugin.cbs's home block
 *             lists its `mark` rows, each printing `|person` of a person
 *             column (`who`), of a count column (`ref`, never held to
 *             anything) and of a text column (`note`); its project.after
 *             block prints `|person` of `who`
 *   refused   (child) zqpo (`|person 3`) and zqpq (`|person format long`)
 *             refused at upload, naming the file and line
 *   pia       (child, Pia, in Course inside School) on the home block, her
 *             own name only (escaped); on Course, every member of Course:
 *             Tess and her own row, Kim from School above, Rob removed from
 *             Course (the members page lists him); never Oscar (in another
 *             project), Pat (in none), Bea (another account)
 *   pat       (child, Pat, Pia's parent, in no project) his own name and
 *             Pia's, on the home block and on Course (not his to see)
 *   patfor    (child, Pat acting for Pia) exactly what Pia sees: the person
 *             acted for is the reader
 *   tess      (child, Tess, in Course) her own name on the home block; on
 *             Course, what Pia sees there
 *   oscar     (child, Oscar, in Other only) his own name, on both
 *   shows     (parent, ModuleCheck::check; P7-Q10 A) a `person` column as a
 *             table's `shows`: accepted on an owned table a remove action
 *             puts in the bin (zqpr); refused as the target of a `one_of`
 *             list (zqpt) and on a table taking comments (zqpu), each by its
 *             words
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "PN <passed> <failed>". The engine reads a {data} once a process and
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
use Bfm\Core\Error\Logger;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Modules\ModuleAdminService;
use Bfm\Core\Modules\ModuleCheck;
use Bfm\Core\Modules\ModuleKinds;
use Bfm\Core\Modules\ModulePoints;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;

const PN_PASSWORD = 'Right-pass-m2p7p';

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'accept', 'refused', 'pia', 'pat', 'patfor', 'tess', 'oscar'], true))
	{
	echo "usage: m2-person-filter.php [accept|refused|pia|pat|patfor|tess|oscar <context file>]\n";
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
	echo '  FAIL  PN ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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

/**
 * A module folder: module.json, install.cbs and plugin.cbs; the home block prints $line for each row (line 7 of
 * plugin.cbs), and, when given, the project.after block prints $projectLine for each row.
 */
$module = static function (string $mods, string $id, string $line, string $projectLine = ''): void
	{
	$dir = $mods . DIRECTORY_SEPARATOR . $id;
	mkdir($dir, 0775, true);
	file_put_contents($dir . '/module.json', json_encode(['id' => $id, 'name' => 'PN ' . $id, 'version' => '1.0.0', 'core' => '0.14.0'],
		JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
	file_put_contents($dir . '/install.cbs', "{table mark\n    title   text 100\n    who     person\n    ref     count\n    note    text 20\n}\n");
	file_put_contents($dir . '/plugin.cbs', "{data marks\n    from   mark\n    order  title\n}\n\n{on home.blocks}\n<ul class=\"pn\">{each m in marks}"
		. $line . "{/each}</ul>\n{/on}\n"
		. ($projectLine === '' ? '' : "\n{on project.after}\n<ul class=\"pn-course\">{each m in marks}" . $projectLine . "{/each}</ul>\n{/on}\n"));
	};

/** A container acting as $user in account $a (and for $for, if given), with the test's modules folder. */
$as = static function (int $a, int $user, string $mods, ?int $for = null) use ($services): Container
	{
	$c = $services();
	$c->value('modules.dir', $mods);
	$tenant = $c->get(TenantContext::class);
	$tenant->bind($a);
	$sessions = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
	$new      = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-person-filter');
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
		echo 'PN-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owen'], $mods), $a)->accept('zqpn', PN_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('zqpn, whose blocks print |person of a person, a count and a text column, is accepted', ($done['id'] ?? '') === 'zqpn',
				$why !== '' ? $why : json_encode($done));
			$check('... and switched on', $admin($as($a, (int) $ctx['owen'], $mods), $a)->switchOn('zqpn') === true);
			}
		elseif ($mode === 'refused')
			{
			foreach (['zqpo' => '|person 3', 'zqpq' => '|person format long'] as $id => $what)
				{
				$why = '';

				try
					{
					$admin($as($a, (int) $ctx['owen'], $mods), $a)->accept($id, PN_PASSWORD, '192.0.2.10');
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
			$user   = (int) $ctx[$mode === 'patfor' ? 'pat' : $mode];
			$for    = $mode === 'patfor' ? (int) $ctx['pia'] : null;
			$c      = $as($a, $user, $mods, $for);
			$points = $c->get(ModulePoints::class);

			$home   = '';
			$course = '';
			$why    = '';

			try
				{
				$home   = $points->fire('home.blocks', []);
				$course = $points->fire('project.after', ['project' => ['id' => (int) $ctx['course'], 'name' => 'Course', 'kind' => null,
					'archived' => false]]);
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
				}

			$homeList   = preg_match('~<ul class="pn">(.*?)</ul>~s', $home, $m) === 1 ? $m[1] : '(no block)';
			$courseList = preg_match('~<ul class="pn-course">(.*?)</ul>~s', $course, $m) === 1 ? $m[1] : '(no block)';

			$pia   = 'Pia &lt;b&gt;Pupil&lt;/b&gt; &amp; Co';
			$names = ['a-tess' => 'Tess Teacher', 'b-pia' => $pia, 'c-kim' => 'Kim Kinsman', 'd-rob' => 'Rob Removed',
				'e-oscar' => 'Oscar Outside', 'f-pat' => 'Pat Parent', 'g-bea' => 'Bea Elsewhere', 'h-none' => ''];

			/** The home block's lines, printing who, ref and note for the titles $shown; the rest print nothing. */
			$homeWant = static function (array $shown, bool $ref) use ($names, $pia): array
				{
				$out = [];

				foreach ($names as $title => $name)
					{
					$who   = in_array($title, $shown, true) ? $name : '';
					$out[] = '<li>' . $title . ': [' . $who . '] [' . ($title === 'b-pia' && $ref ? $pia : '') . '] []</li>';
					}

				return $out;
				};

			/** The course block's lines, printing who for the titles $shown. */
			$courseWant = static function (array $shown) use ($names): array
				{
				$out = [];

				foreach ($names as $title => $name)
					{
					$out[] = '<li>' . $title . ': [' . (in_array($title, $shown, true) ? $name : '') . ']</li>';
					}

				return $out;
				};

			$members = ['a-tess', 'b-pia', 'c-kim', 'd-rob'];
			[$wantHome, $wantCourse] = [
				'pia'    => [$homeWant(['b-pia'], true), $courseWant($members)],
				'patfor' => [$homeWant(['b-pia'], true), $courseWant($members)],
				'pat'    => [$homeWant(['b-pia', 'f-pat'], true), $courseWant(['b-pia', 'f-pat'])],
				'tess'   => [$homeWant(['a-tess'], false), $courseWant($members)],
				'oscar'  => [$homeWant(['e-oscar'], false), $courseWant(['e-oscar'])],
				][$mode];

			preg_match_all('~<li>.*?</li>~s', $homeList, $hi);
			preg_match_all('~<li>.*?</li>~s', $courseList, $ci);

			$check('the home block and the project point are drawn', $why === '' && $homeList !== '(no block)' && $courseList !== '(no block)',
				$why !== '' ? $why : substr($home . ' | ' . $course, 0, 900));
			$check('home (no project): the names are exactly ' . implode(' ', $wantHome), $hi[0] === $wantHome, $homeList);
			$check('Course: the names are exactly ' . implode(' ', $wantCourse), $ci[0] === $wantCourse, $courseList);
			$check('a person\'s name is printed escaped, never as markup', !str_contains($home . $course, '<b>'), $home . $course);
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'PN-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-pn-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\APN-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-person-filter.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

$ids   = ['zqpn', 'zqpo', 'zqpq'];
$clear = static function () use ($pdo, $ids): void
	{
	$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

	foreach ($ids as $id)
		{
		foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_"
			. $id . "\\_%'")->fetchAll(\PDO::FETCH_COLUMN) as $t)
			{
			$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
			}
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id IN ('zqpn', 'zqpo', 'zqpq')");
		}

	$pdo->exec("DELETE FROM modules WHERE id IN ('zqpn', 'zqpo', 'zqpq')");
	};

$accounts = [];

/** A module for the `shows` upload cases (P7-Q10 A): $o 'mark' adds a table picking a line (`one_of line`), 'comments' makes `line` take comments. */
$showsModule = static function (string $dir, string $id, array $o = []) use ($json): void
	{
	$comments = ($o['comments'] ?? false) === true;
	$mark     = ($o['mark'] ?? false) === true;
	$tables   = ['line' => ['shows' => 'pupil', 'label' => 'Line', 'plural' => 'Lines', 'fields' => ['pupil' => ['label' => 'Pupil']]]];

	if ($comments)
		{
		$tables['line'] += ['page' => 'line/#', 'comments' => true];
		}
	else
		{
		$tables['line']['see_all'] = $id . '.see_all';
		}

	if ($mark)
		{
		$tables['mark'] = ['label' => 'Mark', 'plural' => 'Marks', 'fields' => ['line' => ['label' => 'Line']]];
		}

	$files = [
		'module.json' => ['id' => $id, 'name' => 'PN shows ' . $id, 'version' => '1.0.0', 'core' => '0.14.0',
			'permissions' => [
				['name' => $id . '.teach', 'scope' => 'project', 'label' => 'Teach', 'description' => 'Keep the lines.', 'roles' => ['lead']],
				['name' => $id . '.see_all', 'scope' => 'project', 'label' => 'See every line', 'description' => 'See every line.',
					'roles' => ['lead']],
				],
			'pages' => [
				['path' => 'lines', 'sheet' => 'lines.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Lines'],
				['path' => 'line/#', 'sheet' => 'line.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Line',
					'row' => 'line', 'after_remove' => 'lines'],
				],
			'tables' => $tables,
			'log' => array_merge([['name' => $id . '.line.added', 'says' => 'added a line'], ['name' => $id . '.line.removed', 'says' => 'took a line off']],
				$mark ? [['name' => $id . '.mark.added', 'says' => 'added a mark']] : []),
			],
		'install.cbs' => "{table line\n" . ($comments ? '' : "    owned\n") . "    pupil     person\n    course    project\n}\n"
			. ($mark ? "\n{table mark\n    line      id\n    course    project\n}\n" : ''),
		'actions.cbs' => "{action add_line\n    kind    add\n    table   line\n    fields  pupil\n    with    course = \$project.id\n"
			. "    allow   {$id}.teach\n    log     {$id}.line.added\n}\n\n"
			. "{action remove_line\n    kind    remove\n    table   line\n    allow   {$id}.teach\n    rows    any\n    log     {$id}.line.removed\n}\n"
			. ($mark ? "\n{action add_mark\n    kind    add\n    table   mark\n    fields  line\n    with    course = \$project.id\n"
				. "    allow   {$id}.teach\n    log     {$id}.mark.added\n}\n\n{field mark.line\n    required\n    one_of  line\n}\n" : ''),
		'pages/lines.cbs' => "{page project}<h2>Lines</h2>{part form add_line}" . ($mark ? '{part form add_mark}' : '') . "{/page}\n",
		'pages/line.cbs' => "{page project}<h2>Line</h2>{part form remove_line}" . ($comments ? '{part comments}' : '') . "{/page}\n",
		];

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

try
	{
	$clear();

	// ---------------------------------------------- a person column as `shows`
	$registry = $c->get(ModuleRegistry::class);
	$options  = $c->get(Platform::class)->tableOptions();

	foreach ([
		['zqpr', [], null, 'an owned table a remove action puts in the bin, named by its `pupil`: accepted'],
		['zqpt', ['mark' => true], 'names its rows by a person (`shows` `pupil`), and `mark.line` is `one_of line`: a list names each row by'
			. ' a text column.', 'the target of a `one_of` list: refused'],
		['zqpu', ['comments' => true], 'takes comments, and its `shows` `pupil` is a person column', 'a table taking comments: refused'],
		] as [$id, $o, $words, $what])
		{
		$dir = $tmp . DIRECTORY_SEPARATOR . 'shows' . DIRECTORY_SEPARATOR . $id;
		$showsModule($dir, $id, $o);
		$out    = ModuleCheck::check($registry, $dir, $id, [], [], null, $options, [], []);
		$faults = (array) $out['faults'];
		$ok     = $words === null ? $faults === []
			: array_filter($faults, static fn (string $f): bool => str_contains($f, $words)) !== [];
		$check('shows: a `person` column as `shows`, on ' . $what, $ok, implode(' | ', $faults));
		}

	$module($mods, 'zqpn', '<li>{m.title}: [{m.who|person}] [{m.ref|person}] [{m.note|person}]</li>', '<li>{m.title}: [{m.who|person}]</li>');
	$module($mods, 'zqpo', '<li>{m.who|person 3}</li>');
	$module($mods, 'zqpq', '<li>{m.who|person format long}</li>');

	$account = static function (string $name) use ($pdo, &$accounts): int
		{
		$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
			->execute(['n' => $name, 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
		$id         = (int) $pdo->lastInsertId();
		$accounts[] = $id;

		return $id;
		};
	$a     = $account('M2 person filter');
	$b     = $account('M2 person filter, another');
	$keys  = bfm_selftest_seed($pdo, $a);
	$keysB = bfm_selftest_seed($pdo, $b);

	$person = static function (int $acct, array $k, string $login, string $name, bool $owner) use ($pdo): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $acct, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(PN_PASSWORD), 'lim' => $k['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $acct, 'u' => $id, 'r' => $k['basic']]);
			}

		return $id;
		};
	$owen  = $person($a, $keys, 'owen@pn.local', 'Owen Owner', true);
	$tess  = $person($a, $keys, 'tess@pn.local', 'Tess Teacher', false);
	$pia   = $person($a, $keys, 'pia@pn.local', 'Pia <b>Pupil</b> & Co', false);
	$kim   = $person($a, $keys, 'kim@pn.local', 'Kim Kinsman', false);
	$rob   = $person($a, $keys, 'rob@pn.local', 'Rob Removed', false);
	$oscar = $person($a, $keys, 'oscar@pn.local', 'Oscar Outside', false);
	$pat   = $person($a, $keys, 'pat@pn.local', 'Pat Parent', false);
	$ownB  = $person($b, $keysB, 'owen@pnb.local', 'Other Owner', true);
	$bea   = $person($b, $keysB, 'bea@pnb.local', 'Bea Elsewhere', false);

	$q('INSERT INTO user_links (account_id, user_id, for_user_id, created_by_id, created_at, copy_notices) VALUES (?, ?, ?, NULL, NOW(), 0)',
		[$a, $pat, $pia]);

	$ctx = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'tess' => $tess, 'pia' => $pia, 'pat' => $pat, 'oscar' => $oscar];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('zqpn was not accepted and switched on, so its blocks cannot be tried');
		}

	$child('refused', $ctx);

	$project = static fn (int $acct, ?int $parent, string $name, int $by): int => $ins('INSERT INTO projects (account_id, parent_id, name,'
		. ' description, created_by_id, created_at) VALUES (?, ?, ?, ?, ?, NOW())', [$acct, $parent, $name, '', $by]);
	$school = $project($a, null, 'School', $owen);
	$course = $project($a, $school, 'Course', $owen);
	$other  = $project($a, null, 'Other', $owen);

	$member = static function (int $p, int $u, string $state) use ($q, $a, $keys): void
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, ?, ?, 'added', NULL, NOW())", [$a, $p, $u, $state, $state === 'member' ? $keys['contributor'] : null]);
		};
	$member($course, $tess, 'member');
	$member($course, $pia, 'member');
	$member($school, $kim, 'member');
	$member($school, $rob, 'member');
	$member($course, $rob, 'removed');
	$member($other, $oscar, 'member');

	foreach ([['a-tess', $tess, null, null], ['b-pia', $pia, $pia, 'abc'], ['c-kim', $kim, null, null], ['d-rob', $rob, null, null],
		['e-oscar', $oscar, null, null], ['f-pat', $pat, null, null], ['g-bea', $bea, null, null], ['h-none', null, null, null]]
		as [$title, $who, $ref, $note])
		{
		$ins('INSERT INTO m_zqpn_mark (account_id, title, who, ref, note, created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())',
			[$a, $title, $who, $ref, $note]);
		}

	$ctx += ['school' => $school, 'course' => $course, 'other' => $other];

	foreach (['pia', 'pat', 'patfor', 'tess', 'oscar'] as $who)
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
	$check('nothing left: no zqpn table, module row or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqp_\\_%'") === 0
		&& (int) $one("SELECT COUNT(*) FROM modules WHERE id IN ('zqpn', 'zqpo', 'zqpq')") === 0 && !is_dir($tmp));
	}

echo 'PN ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
