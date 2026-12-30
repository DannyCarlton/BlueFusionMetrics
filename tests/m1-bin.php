<?php
declare(strict_types=1);

/**
 * M1 self-test, section AP (M1 Part 10 step 19d): the bin for module rows
 * and module lines in feeds, the parts that can be tried without a module
 * on the site. The rest (a row binned, listed, restored and deleted for
 * good through real pages, and module lines in the feeds) is 19e's, in AM.
 *
 *   host      SheetHostBfm::binScope(): scope()'s condition with the row in
 *             the bin instead of out of it, every other part the same (the
 *             account, a `project` column, an owned table's owner rule); a
 *             `shipped` table has no bin
 *   rows      ModuleRows on TEMPORARY tables with the bin condition:
 *             binned() lists only the project's binned rows the condition
 *             reaches, latest first; lock() finds a binned row, never a live
 *             one; restore() takes one out, and the live condition then sees
 *             it; another account's row is never reached
 *   lines     Actions::addModule(): a `feed` line is work, any other is not;
 *             NotifyRules tells nobody about a module line, even a feed one
 *   confirm   ModuleForms::confirm(): "goes to the project's bin for N days"
 *             for a row with a project, "removed at once" for one without
 *   cleanup   CleanupJob's module rows on a real table made for the test
 *             (dropped after): a row whose days are up goes, with one log
 *             row named as the log last named it (#<id> when it has none); a
 *             row binned an hour ago and a live row stay
 *
 * Writes only rows it removes again (the cleanup table, a project for its
 * rows to point at, and their log rows).
 * Run by bin/m1-selftest.php in a process of its own; prints FAIL lines
 * and, last, "AP <passed> <failed>".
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
use Bfm\Core\Cron\CleanupJob;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Log\Actions;
use Bfm\Core\Modules\ModuleForms;
use Bfm\Core\Modules\ModuleRows;
use Bfm\Core\Modules\SheetHostBfm;
use Bfm\Core\Notify\NotifyKinds;
use Bfm\Core\Notify\NotifyRules;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Projects\ProjectPurger;
use Bfm\Core\Items\ItemPurger;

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
	echo '  FAIL  AP ' . $name . ($detail !== '' ? '  (' . substr($detail, 0, 600) . ')' : '') . "\n";
	};

// ================================================================== host

const AP_ACCOUNT = 999999902;

$tables = [
	'note'   => ['shipped' => false, 'columns' => ['title' => 'text', 'course' => 'project'], 'owned' => false],
	'answer' => ['shipped' => false, 'columns' => ['course' => 'project'], 'owned' => true, 'see_all' => null],
	'ref'    => ['shipped' => true, 'columns' => ['title' => 'text']],
	];

$host = new SheetHostBfm(
	static fn (): int => AP_ACCOUNT,
	static fn (): array => [10, 11],
	static fn (): array => [],
	static fn (string $m, string $t): ?array => $m === 'zqbn' ? ($tables[$t] ?? null) : null,
	static fn (): \DateTimeZone => new \DateTimeZone('UTC'),
	false,
	null,
	null,
	static fn (?string $seeAll, bool $project): array => ['people' => [5, 6], 'all' => false, 'projects' => []],
	);

$live = $host->scope('zqbn', 'note');
$bin  = $host->binScope('zqbn', 'note');

$check('host: scope() hides binned rows', str_contains($live['sql'], '`deleted_at` IS NULL'), $live['sql']);
$check('host: binScope() reaches only binned rows', str_contains($bin['sql'], '`deleted_at` IS NOT NULL') && !str_contains($bin['sql'], '`deleted_at` IS NULL'),
	$bin['sql']);
$check('host: binScope() is scope() with the bin turned round, nothing else',
	str_replace('`deleted_at` IS NOT NULL', '`deleted_at` IS NULL', $bin['sql']) === $live['sql'] && $bin['params'] === $live['params'],
	json_encode([$live, $bin]));
$check('host: the account and the project column are in the bin condition', $bin['params'] === [AP_ACCOUNT, 10, 11]
	&& str_contains($bin['sql'], '`account_id` = ?') && str_contains($bin['sql'], '`course` IN (?, ?)'), json_encode($bin));

$ownLive = $host->scope('zqbn', 'answer');
$ownBin  = $host->binScope('zqbn', 'answer');
$check('host: an owned table\'s bin keeps the owner rule', str_contains($ownBin['sql'], '`person_id` IN')
	&& str_replace('`deleted_at` IS NOT NULL', '`deleted_at` IS NULL', $ownBin['sql']) === $ownLive['sql'] && $ownBin['params'] === $ownLive['params'],
	json_encode([$ownLive, $ownBin]));
$check('host: a shipped table has no bin', $host->binScope('zqbn', 'ref') === ['sql' => '0 = 1', 'params' => []]
	&& $host->scope('zqbn', 'ref') === ['sql' => '1 = 1', 'params' => []]);

// ================================================================== rows

$cfg = bfm_config();
$c   = new Container();
((require $basePath . '/core/services.php')($cfg))($c);
$pdo = $c->get(\PDO::class);

try
	{
	$pdo->exec('CREATE TEMPORARY TABLE `m_zqbn_note` (`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `account_id` BIGINT UNSIGNED NOT NULL,'
		. ' `title` VARCHAR(100) NULL, `course` BIGINT UNSIGNED NULL, `deleted_at` DATETIME NULL, `deleted_by_id` BIGINT UNSIGNED NULL,'
		. ' `created_at` DATETIME NOT NULL, `updated_at` DATETIME NOT NULL)');

	// id => [account, title, course, binned minutes ago or null]
	$notes = [
		1 => [AP_ACCOUNT, 'Live in 10', 10, null],
		2 => [AP_ACCOUNT, 'Binned in 10, older', 10, 120],
		3 => [AP_ACCOUNT, 'Binned in 10, newer', 10, 5],
		4 => [AP_ACCOUNT, 'Binned in 11', 11, 5],
		5 => [AP_ACCOUNT, 'Binned in 12 (not seen)', 12, 5],
		6 => [AP_ACCOUNT + 1, 'Another account, binned in 10', 10, 5],
		];
	$ins = $pdo->prepare('INSERT INTO `m_zqbn_note` (`id`, `account_id`, `title`, `course`, `deleted_at`, `deleted_by_id`, `created_at`, `updated_at`)'
		. ' VALUES (?, ?, ?, ?, IF(? IS NULL, NULL, NOW() - INTERVAL ? MINUTE), ?, NOW(), NOW())');

	foreach ($notes as $id => [$aid, $title, $course, $ago])
		{
		$ins->execute([$id, $aid, $title, $course, $ago, $ago, $ago === null ? null : 77]);
		}

	$tenant = new TenantContext();
	$tenant->bind(AP_ACCOUNT);
	$columns = $tables['note']['columns'];
	$binRows = new ModuleRows($pdo, $tenant, 'm_zqbn_note', $columns, $bin);
	$liveRows = new ModuleRows($pdo, $tenant, 'm_zqbn_note', $columns, $live);

	$listed = $binRows->binned('course', 10, ['title'], 50);
	$check('rows: binned() lists the project\'s binned rows, latest first', array_map('intval', array_column($listed, 'id')) === [3, 2],
		json_encode($listed));
	$check('rows: binned() gives who binned it and when', ($listed[0]['deleted_by_id'] ?? null) !== null && (int) $listed[0]['deleted_by_id'] === 77
		&& is_string($listed[0]['deleted_at'] ?? null) && ($listed[0]['title'] ?? '') === 'Binned in 10, newer');
	$check('rows: a project the condition does not reach lists nothing', $binRows->binned('course', 12, [], 50) === []);
	$check('rows: another project lists its own', array_map('intval', array_column($binRows->binned('course', 11, [], 50), 'id')) === [4]);

	$pdo->beginTransaction();
	$check('rows: lock() through the bin finds a binned row', is_array($binRows->lock(3, ['course'])));
	$check('rows: ... never a live one', $binRows->lock(1, ['course']) === null);
	$check('rows: ... nor another account\'s', $binRows->lock(6, ['course']) === null);
	$check('rows: the live condition does not reach a binned row', $liveRows->lock(3, ['course']) === null);
	$binRows->restore(3);
	$pdo->commit();

	$after = $pdo->query('SELECT `deleted_at`, `deleted_by_id` FROM `m_zqbn_note` WHERE `id` = 3')->fetch(\PDO::FETCH_ASSOC);
	$check('rows: restore() empties both bin columns', $after === ['deleted_at' => null, 'deleted_by_id' => null], json_encode($after));
	$check('rows: a restored row is read again, and leaves the bin', is_array($liveRows->lock(3, ['course']))
		&& array_map('intval', array_column($binRows->binned('course', 10, [], 50), 'id')) === [2]);

	$binRows->restore(6);
	$check('rows: restore() never reaches another account\'s row',
		$pdo->query('SELECT `deleted_at` IS NOT NULL FROM `m_zqbn_note` WHERE `id` = 6')->fetchColumn() == 1);
	}
catch (\Throwable $e)
	{
	$check('rows ran', false, get_class($e) . ': ' . $e->getMessage());
	}

// ================================================================= lines

$actions = new Actions(null, static function (Actions $a): void
	{
	$a->addModule('zqbn', 'zqbn.note.added', 'added a note {thing}', true, 'zqbn.note.view');
	$a->addModule('zqbn', 'zqbn.note.removed', 'removed a note {thing}', false, null);
	});

$check('lines: a feed line is work', $actions->isWork('zqbn.note.added') && $actions->module('zqbn.note.added')['feed'] === true);
$check('lines: any other module line is not', !$actions->isWork('zqbn.note.removed'));
$check('lines: neither is a security line', !$actions->isSecurity('zqbn.note.added') && !$actions->isSecurity('zqbn.note.removed'));
$check('lines: core\'s bin lines for module rows are on the list, not work, not security',
	$actions->known('module.row_restored') && $actions->known('module.row_purged')
	&& !$actions->isWork('module.row_restored') && !$actions->isWork('module.row_purged')
	&& !$actions->isSecurity('module.row_restored') && !$actions->isSecurity('module.row_purged'));

try
	{
	$rules = new NotifyRules($pdo, AP_ACCOUNT, $c->get(PermissionEngine::class), new NotifyKinds(), $actions);
	$told  = $rules->entry(['id' => 1, 'actor' => 5, 'for' => 6, 'action' => 'zqbn.note.added', 'targetType' => 'zqbn_note', 'targetId' => 3,
		'name' => 'A note', 'projectId' => 10, 'details' => [], 'at' => '2026-10-30 12:00:00']);
	$check('lines: a module line tells nobody, even acted for someone (Part 10b)', $told === [], json_encode($told));
	}
catch (\Throwable $e)
	{
	$check('lines: NotifyRules ran', false, get_class($e) . ': ' . $e->getMessage());
	}

// =============================================================== confirm

$forms = new ModuleForms(static fn (): string => 'sekret', static fn (): array => [], static fn (int $p): array => [], static fn (int $p): array => []);
$plan  = ['name' => 'drop', 'kind' => 'remove', 'table' => 'note'];
$inBin = $forms->confirm('zqbn', $plan, 'project', 1, '/projects/10/zqbn/note/3', 'A <note>', 30);
$once  = $forms->confirm('zqbn', $plan, 'site', 1, '/zqbn/note/3', 'A note', null);
$one   = $forms->confirm('zqbn', $plan, 'project', 1, '/projects/10/zqbn/note/3', 'A note', 1);

$check('confirm: a row with a project goes to its bin for the bin days', str_contains($inBin, 'bin for 30 days') && !str_contains($inBin, 'cannot be undone'),
	$inBin);
$check('confirm: one day is "1 day"', str_contains($one, 'bin for 1 day,'), $one);
$check('confirm: a row with no project is removed at once', str_contains($once, 'removed at once. This cannot be undone.') && !str_contains($once, 'bin'),
	$once);
$check('confirm: the name is escaped', str_contains($inBin, 'A &lt;note&gt;') && !str_contains($inBin, 'A <note>'));

// =============================================================== cleanup

$table   = 'm_zqbn_cleanup';
$madePid = null;

try
	{
	// A project of the site's first account for the rows to point at, made
	// here and removed at the end (the dev site may have none).
	$aid = (int) $pdo->query('SELECT MIN(`id`) FROM `accounts`')->fetchColumn();
	$by  = $pdo->prepare('SELECT MIN(`id`) FROM `users` WHERE `account_id` = ?');
	$by->execute([$aid]);
	$pdo->prepare('INSERT INTO `projects` (`account_id`, `parent_id`, `name`, `description`, `created_by_id`, `created_at`)'
		. ' VALUES (?, NULL, ?, ?, ?, NOW())')->execute([$aid, 'm1 self-test bin (removed at the end)', '', $by->fetchColumn() ?: null]);
	$madePid = (int) $pdo->lastInsertId();
	$pid     = $madePid;
	$days = $pdo->prepare("SELECT `setting_value` FROM `settings` WHERE `account_id` = ? AND `setting_key` = 'projects.bin_days'");
	$days->execute([$aid]);
	$keep = $days->fetchColumn();
	$keep = $keep === false ? 30 : (int) $keep;

	$pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
	$pdo->exec('CREATE TABLE `' . $table . '` (`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `account_id` BIGINT UNSIGNED NOT NULL,'
		. ' `course` BIGINT UNSIGNED NULL, `deleted_at` DATETIME NULL, `deleted_by_id` BIGINT UNSIGNED NULL,'
		. ' CONSTRAINT `fk_m_zqbn_cleanup_course` FOREIGN KEY (`course`) REFERENCES `projects` (`id`) ON DELETE CASCADE,'
		. ' KEY `idx_m_zqbn_cleanup_bin` (`account_id`, `deleted_at`)) ENGINE=InnoDB');

	$ins = $pdo->prepare('INSERT INTO `' . $table . '` (`id`, `account_id`, `course`, `deleted_at`) VALUES (?, ?, ?, ?)');
	$old = (string) $pdo->query('SELECT NOW() - INTERVAL ' . ($keep + 1) . ' DAY')->fetchColumn();
	$new = (string) $pdo->query('SELECT NOW() - INTERVAL 1 HOUR')->fetchColumn();
	$ins->execute([1, $aid, $pid, $old]);
	$ins->execute([2, $aid, $pid, $old]);
	$ins->execute([3, $aid, $pid, $new]);
	$ins->execute([4, $aid, $pid, null]);

	// The remove line the cleanup names row 1 after; row 2 has none.
	$pdo->prepare("INSERT INTO `activity_log` (`account_id`, `actor_label`, `action`, `target_type`, `target_id`, `target_name`, `project_id`, `created_at`)"
		. " VALUES (?, 'm1 self-test', 'module.row_restored', 'zqbn_cleanup', 1, 'Old note', ?, NOW())")->execute([$aid, $pid]);

	$job = new CleanupJob($pdo, new ProjectPurger($pdo), new ItemPurger($pdo));
	$run = new \ReflectionMethod($job, 'purgeModuleRows');
	$n   = (int) $run->invoke($job);

	$left = array_map('intval', $pdo->query('SELECT `id` FROM `' . $table . '` ORDER BY `id`')->fetchAll(\PDO::FETCH_COLUMN));
	$check('cleanup: rows whose days are up go; a fresh binned row and a live one stay', $left === [3, 4], json_encode($left));
	$check('cleanup: it counts what it removed', $n >= 2, (string) $n);

	$logged = $pdo->prepare("SELECT `target_id`, `target_name`, `project_id`, `actor_label`, `details` FROM `activity_log`"
		. " WHERE `account_id` = ? AND `target_type` = 'zqbn_cleanup' AND `action` = 'module.row_purged' ORDER BY `target_id`");
	$logged->execute([$aid]);
	$lines = $logged->fetchAll(\PDO::FETCH_ASSOC);

	$check('cleanup: one log row each, by the cleanup job, in the row\'s project', count($lines) === 2
		&& array_map('intval', array_column($lines, 'target_id')) === [1, 2]
		&& array_unique(array_column($lines, 'actor_label')) === ['cleanup job']
		&& array_map('intval', array_column($lines, 'project_id')) === [$pid, $pid], json_encode($lines));
	$check('cleanup: named as the log last named it, else #<id>', ($lines[0]['target_name'] ?? null) === 'Old note'
		&& ($lines[1]['target_name'] ?? null) === '#2', json_encode($lines));
	$check('cleanup: says why', str_contains((string) ($lines[0]['details'] ?? ''), 'days in the bin were up'));

	$n2 = (int) $run->invoke($job);
	$check('cleanup: a second run finds nothing more of it', $pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn() == 2);
	}
catch (\Throwable $e)
	{
	$check('cleanup ran', false, get_class($e) . ': ' . $e->getMessage());
	}
finally
	{
	try
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
		$pdo->exec("DELETE FROM `activity_log` WHERE `target_type` = 'zqbn_cleanup'");

		if ($madePid !== null)
			{
			$pdo->prepare('DELETE FROM `projects` WHERE `id` = ?')->execute([$madePid]);
			}
		}
	catch (\Throwable $e)
		{
		$check('cleanup: the test table and its log rows were removed', false, $e->getMessage());
		}
	}

// information_schema's tables are never joined or nested (12-30): MariaDB then opens every table of every database on the
// server, and the hourly cleanup ran past 60 seconds. A statement ends at its ; or at the next PHP call that runs it.
$joined = [];

foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__) . '/core', \FilesystemIterator::SKIP_DOTS)) as $f)
	{
	if ($f->isFile() && $f->getExtension() === 'php')
		{
		foreach (preg_split('~;|->fetch~', (string) file_get_contents($f->getPathname())) ?: [] as $part)
			{
			if (preg_match_all('~\b(?:FROM|JOIN)\s+information_schema\.~i', $part) > 1)
				{
				$joined[] = $f->getFilename();
				}
			}
		}
	}
$check('information_schema: no statement reads two of its tables together', $joined === [], implode(', ', $joined));

echo 'AP ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
