<?php
declare(strict_types=1);

/**
 * M1 self-test, section AO (M1 Part 10 step 19c): owner-only rows and the
 * Modules page's "in no role yet".
 *
 *   rule      OwnerRule::facts() from stand-in closures: nobody, the reader
 *             and the people they are responsible for (each once, sorted),
 *             a site "see all" held or not, a project "see all" by project,
 *             asked once a request; sees(); checked() refusing bad shapes
 *   host      SheetHostBfm::scope() on an owned table: the condition for
 *             each kind of facts, its values in order, the closure asked
 *             with the table's see_all and whether it has a `project`
 *             column, once a request; refusals (no closure, facts of the
 *             wrong shape, two `project` columns); a table not owned
 *             untouched
 *   database  the host's condition run on MariaDB against two TEMPORARY
 *             tables (a `project` column and none; another account's row, a
 *             binned row, a project the reader may not see): the rows each
 *             reader sees, and the same rows OwnerRule::sees() names, so the
 *             SQL and the rule cannot disagree
 *   wiring    OwnerRule from core/services.php before a session: nobody
 *   modules   ModuleAdminService::unroled(); heldByRoles() for the site's
 *             first account is exactly what its site and project roles hold
 *             (RoleStore), Limits left out
 *
 * Writes nothing that outlives the process (TEMPORARY tables only). Run by
 * bin/m1-selftest.php in a process of its own; prints FAIL lines and, last,
 * "AO <passed> <failed>".
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';
require_once $basePath . '/core/lib/cbs/SheetHost.php';

use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Modules\ModuleAdminService;
use Bfm\Core\Modules\OwnerRule;
use Bfm\Core\Modules\SheetHostBfm;
use Bfm\Core\Permissions\RoleStore;

$pass = 0;
$fail = 0;

$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void
	{
	if ($ok)
		{
		$pass++;
		return;
		}

	$fail++;
	echo '  FAIL  AO ' . $name . ($detail !== '' ? '  (' . substr($detail, 0, 600) . ')' : '') . "\n";
	};

$throws = static function (\Closure $fn, string $class = \LogicException::class): bool
	{
	try
		{
		$fn();
		}
	catch (\Throwable $e)
		{
		return $e instanceof $class;
		}

	return false;
	};

// ================================================================== rule

$calls = ['reader' => 0, 'links' => 0, 'site' => 0, 'projects' => 0];

$rule = static function (?int $reader, array $links = [], bool $site = false, array $projects = []) use (&$calls): OwnerRule
	{
	return new OwnerRule(
		static function () use ($reader, &$calls): ?int
			{
			$calls['reader']++;
			return $reader;
			},
		static function (int $id) use ($links, &$calls): array
			{
			$calls['links']++;
			return $links;
			},
		static function (string $p) use ($site, &$calls): bool
			{
			$calls['site']++;
			return $site && $p === 'zqoo.journal.see_all';
			},
		static function (string $p) use ($projects, &$calls): array
			{
			$calls['projects']++;
			return $p === 'zqoo.answer.see_all' ? $projects : [];
			},
		);
	};

$none = ['people' => [], 'all' => false, 'projects' => []];

$r = $rule(null, [6]);
$check('nobody: sees no one', $r->facts('zqoo.answer.see_all', true) === $none && $calls['links'] === 0 && $calls['projects'] === 0,
	json_encode($calls));

$calls = array_fill_keys(array_keys($calls), 0);
$r     = $rule(5, [9, 6, 6]);
$f     = $r->facts(null, true);
$check('the reader and those they are responsible for, each once, sorted', $f === ['people' => [5, 6, 9], 'all' => false,
	'projects' => []], json_encode($f));
$check('no "see all": neither permission asked', $calls['site'] === 0 && $calls['projects'] === 0, json_encode($calls));

$calls = array_fill_keys(array_keys($calls), 0);
$r     = $rule(5, [], true);
$check('a site "see all" held: every row', $r->facts('zqoo.journal.see_all', false) === ['people' => [5], 'all' => true,
	'projects' => []] && $calls['projects'] === 0, json_encode($calls));

$r = $rule(5, [], false);
$check('a site "see all" not held: own rows only', $r->facts('zqoo.journal.see_all', false) === ['people' => [5], 'all' => false,
	'projects' => []]);

$calls = array_fill_keys(array_keys($calls), 0);
$r     = $rule(5, [], true, [11, 3, 3]);
$f     = $r->facts('zqoo.answer.see_all', true);
$check('a project "see all": its projects, sorted, never every row', $f === ['people' => [5], 'all' => false, 'projects' => [3, 11]]
	&& $calls['site'] === 0, json_encode($f) . ' ' . json_encode($calls));

$r->facts('zqoo.answer.see_all', true);
$check('asked once a request', $calls['projects'] === 1 && $calls['reader'] === 1, json_encode($calls));

$facts = ['people' => [5, 6], 'all' => false, 'projects' => [11]];
$check('sees: their own', OwnerRule::sees($facts, 5, null));
$check('sees: someone they are responsible for', OwnerRule::sees($facts, 6, 10));
$check('sees: another person\'s row in a project where they see all', OwnerRule::sees($facts, 7, 11));
$check('sees not: another person\'s row in another project', !OwnerRule::sees($facts, 7, 10));
$check('sees not: another person\'s row with no project', !OwnerRule::sees($facts, 7, null));
$check('sees: every row with "all"', OwnerRule::sees(['people' => [], 'all' => true, 'projects' => []], 7, null));

foreach ([
	'a key missing'       => ['people' => [], 'all' => false],
	'all not true/false'  => ['people' => [], 'all' => 1, 'projects' => []],
	'an id of 0'          => ['people' => [0], 'all' => false, 'projects' => []],
	'an id as text'       => ['people' => ['5'], 'all' => false, 'projects' => []],
	'projects not a list' => ['people' => [], 'all' => false, 'projects' => [2 => 4]],
	'keys out of order'   => ['all' => false, 'people' => [], 'projects' => []],
	] as $what => $bad)
	{
	$check('checked refuses facts with ' . $what, $throws(static fn () => OwnerRule::checked($bad)));
	}

// ================================================================== host

const AO_ACCOUNT = 999999901;

$tables = [
	'note'    => ['shipped' => false, 'columns' => ['title' => 'text'], 'owned' => false],
	'answer'  => ['shipped' => false, 'columns' => ['course' => 'project', 'score' => 'count'], 'owned' => true,
		'see_all' => 'zqoo.answer.see_all'],
	'journal' => ['shipped' => false, 'columns' => ['words' => 'text'], 'owned' => true, 'see_all' => 'zqoo.journal.see_all'],
	'plain'   => ['shipped' => false, 'columns' => ['words' => 'text'], 'owned' => true],
	'twice'   => ['shipped' => false, 'columns' => ['a' => 'project', 'b' => 'project'], 'owned' => true],
	];

$asked = [];

$host = static function (mixed $facts, bool $closure = true) use ($tables, &$asked): SheetHostBfm
	{
	$asked = [];

	return new SheetHostBfm(
		static fn (): int => AO_ACCOUNT,
		static fn (): array => [10, 11],
		static fn (): array => [],
		static fn (string $m, string $t): ?array => $m === 'zqoo' ? ($tables[$t] ?? null) : null,
		static fn (): \DateTimeZone => new \DateTimeZone('UTC'),
		false,
		null,
		null,
		$closure ? static function (?string $seeAll, bool $project) use ($facts, &$asked): mixed
			{
			$asked[] = [$seeAll, $project];
			return $facts;
			} : null,
		);
	};

$h = $host(['people' => [5, 6], 'all' => false, 'projects' => []]);
$s = $h->scope('zqoo', 'note');
$check('a table not owned: no owner condition, the rule not asked', !str_contains($s['sql'], 'person_id') && $asked === [],
	$s['sql']);

$s = $h->scope('zqoo', 'answer');
$check('owned: the people, last, with their values last', str_ends_with($s['sql'], ' AND `person_id` IN (?, ?)')
	&& array_slice($s['params'], -2) === [5, 6], $s['sql'] . ' ' . json_encode($s['params']));
$check('owned with a project column: asked with its see_all, project scope', $asked === [['zqoo.answer.see_all', true]],
	json_encode($asked));

$h->scope('zqoo', 'answer');
$check('asked once a request', count($asked) === 1, json_encode($asked));

$h = $host(['people' => [5], 'all' => false, 'projects' => []]);
$h->scope('zqoo', 'journal');
$h->scope('zqoo', 'plain');
$check('owned with no project column: site scope; no see_all asked as null', $asked === [['zqoo.journal.see_all', false],
	[null, false]], json_encode($asked));

$s = $host(['people' => [5, 6], 'all' => false, 'projects' => [11]])->scope('zqoo', 'answer');
$check('a project "see all": own rows or the project\'s', str_ends_with($s['sql'], ' AND (`person_id` IN (?, ?) OR `course` IN (?))')
	&& array_slice($s['params'], -3) === [5, 6, 11], $s['sql'] . ' ' . json_encode($s['params']));

$s = $host(['people' => [5], 'all' => false, 'projects' => [11]])->scope('zqoo', 'journal');
$check('projects are ignored on a table with no project column', str_ends_with($s['sql'], ' AND `person_id` IN (?)'), $s['sql']);

$s = $host(['people' => [5], 'all' => true, 'projects' => []])->scope('zqoo', 'journal');
$check('"all": no owner condition', !str_contains($s['sql'], 'person_id'), $s['sql']);

$s = $host($none)->scope('zqoo', 'answer');
$check('nobody: 0 = 1', str_ends_with($s['sql'], ' AND 0 = 1'), $s['sql']);

$check('owned with no rule handed in: refused', $throws(static fn () => $host($none, false)->scope('zqoo', 'answer')));
$check('facts of the wrong shape: refused', $throws(static fn () => $host(['people' => ['5'], 'all' => false, 'projects' => []])
	->scope('zqoo', 'answer')));
$check('facts that are not facts: refused', $throws(static fn () => $host(null)->scope('zqoo', 'answer')));
$check('two project columns: refused', $throws(static fn () => $host($none)->scope('zqoo', 'twice')));

// ============================================================== database

$cfg = bfm_config();
$c   = new Container();
((require $basePath . '/core/services.php')($cfg))($c);
$pdo = $c->get(\PDO::class);

try
	{
	$pdo->exec('CREATE TEMPORARY TABLE `m_zqoo_answer` (`id` BIGINT UNSIGNED NOT NULL PRIMARY KEY, `account_id` BIGINT UNSIGNED NOT NULL,'
		. ' `person_id` BIGINT UNSIGNED NOT NULL, `course` BIGINT UNSIGNED NULL, `score` INT UNSIGNED NULL, `deleted_at` DATETIME NULL)');
	$pdo->exec('CREATE TEMPORARY TABLE `m_zqoo_journal` (`id` BIGINT UNSIGNED NOT NULL PRIMARY KEY, `account_id` BIGINT UNSIGNED NOT NULL,'
		. ' `person_id` BIGINT UNSIGNED NOT NULL, `words` VARCHAR(100) NULL, `deleted_at` DATETIME NULL)');

	// id => [account, person, course, binned]
	$answers = [
		1 => [AO_ACCOUNT, 5, 10, false],
		2 => [AO_ACCOUNT, 6, 10, false],
		3 => [AO_ACCOUNT, 7, 11, false],
		4 => [AO_ACCOUNT, 6, null, false],
		5 => [AO_ACCOUNT, 7, null, false],
		6 => [AO_ACCOUNT, 5, 12, false],
		7 => [AO_ACCOUNT, 6, 10, true],
		8 => [AO_ACCOUNT + 1, 5, 10, false],
		];
	$journal = [
		1 => [AO_ACCOUNT, 5, null, false],
		2 => [AO_ACCOUNT, 6, null, false],
		3 => [AO_ACCOUNT, 7, null, false],
		4 => [AO_ACCOUNT, 5, null, true],
		5 => [AO_ACCOUNT + 1, 5, null, false],
		];

	$ins = $pdo->prepare('INSERT INTO `m_zqoo_answer` (`id`, `account_id`, `person_id`, `course`, `deleted_at`) VALUES (?, ?, ?, ?, ?)');

	foreach ($answers as $id => [$a, $p, $course, $binned])
		{
		$ins->execute([$id, $a, $p, $course, $binned ? '2026-10-30 00:00:00' : null]);
		}

	$ins = $pdo->prepare('INSERT INTO `m_zqoo_journal` (`id`, `account_id`, `person_id`, `deleted_at`) VALUES (?, ?, ?, ?)');

	foreach ($journal as $id => [$a, $p, , $binned])
		{
		$ins->execute([$id, $a, $p, $binned ? '2026-10-30 00:00:00' : null]);
		}

	/** The ids the host's condition reads, and the ids OwnerRule::sees() names among the rows the rest of it lets through. */
	$both = static function (string $table, array $rows, array $facts, bool $project) use ($host, $pdo): array
		{
		$scope = $host($facts)->scope('zqoo', $table);
		$s     = $pdo->prepare('SELECT `id` FROM `m_zqoo_' . $table . '` WHERE ' . $scope['sql'] . ' ORDER BY `id`');
		$s->execute($scope['params']);
		$sql = array_map('intval', $s->fetchAll(\PDO::FETCH_COLUMN));

		$rule = [];

		foreach ($rows as $id => [$a, $p, $course, $binned])
			{
			if ($a !== AO_ACCOUNT || $binned || ($project && $course !== null && !in_array($course, [10, 11], true)))
				{
				continue;
				}

			if (OwnerRule::sees($facts, $p, $project ? $course : null))
				{
				$rule[] = $id;
				}
			}

		return [$sql, $rule];
		};

	foreach ([
		'answer: their own and a child\'s'               => ['answer', ['people' => [5, 6], 'all' => false, 'projects' => []], [1, 2, 4]],
		'answer: and all of a project where they see all' => ['answer', ['people' => [5, 6], 'all' => false, 'projects' => [11]], [1, 2, 3, 4]],
		'answer: another person\'s own'                  => ['answer', ['people' => [7], 'all' => false, 'projects' => []], [3, 5]],
		'answer: a stranger'                             => ['answer', ['people' => [8], 'all' => false, 'projects' => []], []],
		'answer: nobody'                                 => ['answer', $none, []],
		'answer: "all" (the bin and other projects still hidden)' => ['answer', ['people' => [5], 'all' => true, 'projects' => []],
			[1, 2, 3, 4, 5]],
		'answer: a row with no project is not in any project\'s "see all"' => ['answer', ['people' => [8], 'all' => false,
			'projects' => [10, 11]], [1, 2, 3]],
		'journal: their own and a child\'s'              => ['journal', ['people' => [5, 6], 'all' => false, 'projects' => []], [1, 2]],
		'journal: a site "see all"'                      => ['journal', ['people' => [5], 'all' => true, 'projects' => []], [1, 2, 3]],
		'journal: nobody'                                => ['journal', $none, []],
		] as $what => [$table, $facts, $want])
		{
		[$sql, $byRule] = $both($table, $table === 'answer' ? $answers : $journal, $facts, $table === 'answer');
		$check('database, ' . $what, $sql === $want, 'read ' . json_encode($sql) . ', want ' . json_encode($want));
		$check('database, ' . $what . ': the rule names the same rows', $byRule === $sql, 'rule ' . json_encode($byRule) . ', read '
			. json_encode($sql));
		}
	}
catch (\Throwable $e)
	{
	$check('database part ran', false, get_class($e) . ': ' . $e->getMessage());
	}

// ================================================================ wiring

try
	{
	$check('wiring: before a session, nobody', $c->get(OwnerRule::class)->facts('zqoo.answer.see_all', true) === $none);
	}
catch (\Throwable $e)
	{
	$check('wiring: OwnerRule builds', false, get_class($e) . ': ' . $e->getMessage());
	}

// =============================================================== modules

$check('unroled: those no role holds, in order', ModuleAdminService::unroled(['zqoo.a', 'zqoo.b', 'zqoo.c'], ['zqoo.b' => true])
	=== ['zqoo.a', 'zqoo.c']);
$check('unroled: none when all are held', ModuleAdminService::unroled(['zqoo.a'], ['zqoo.a' => true]) === []);

try
	{
	$first = (int) $pdo->query('SELECT MIN(`id`) FROM `accounts`')->fetchColumn();
	$held  = ModuleAdminService::heldByRoles($pdo, $first);

	$tenant = new TenantContext();
	$tenant->bind($first);
	$want = [];
	$any  = false;

	foreach ((new RoleStore($pdo, $tenant))->all() as $role)
		{
		foreach ($role['permissions'] as $p)
			{
			if ($role['scope'] === 'limit')
				{
				$any = true;
				continue;
				}

			$want[$p] = true;
			}
		}

	ksort($want);
	ksort($held);

	$check('heldByRoles: the first account\'s site and project roles, Limits left out', $held === $want && $held !== [],
		count($held) . ' held, ' . count($want) . ' wanted');
	$check('heldByRoles: the first account has Limits to leave out', $any);
	$check('heldByRoles: another account\'s roles are not read', ModuleAdminService::heldByRoles($pdo, 0) === []);
	}
catch (\Throwable $e)
	{
	$check('modules part ran', false, get_class($e) . ': ' . $e->getMessage());
	}

echo 'AO ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
