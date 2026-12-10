<?php
declare(strict_types=1);

/**
 * C5 self-test, section RD: keeping the log (C5-BUILDPLAN.md section 10;
 * build step 12) against the real database, in two throwaway accounts
 * removed at the end. Included by bin/c5-selftest.php, which supplies
 * $check(name, ok, detail), $throws(fn, class) and $basePath.
 *
 *   preview   counts only what may go: this account, older than the cut,
 *             not a security entry, an action on the list
 *   prune     page by page; security entries, actions not on the list and
 *             recent entries kept; the other account untouched; one
 *             log.pruned entry per run that removed anything, as the label
 *             given; a run's page limit leaves "more", the next finishes
 *   due       once a day; at once when the day count changes or a run
 *             stopped short; never at 0
 *   cleanup   the cleanup job prunes a due account, as 'cleanup job'
 *   settings  lowering asks with the count (P-3 B) and saves nothing; a
 *             confirmation counts for its own value only; raising and 0
 *             never ask; without LogRetention it refuses to guess
 */

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Container;
use Bfm\Core\Cron\CleanupJob;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Items\ItemPurger;
use Bfm\Core\Log\Actions;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Log\LogRetention;
use Bfm\Core\Permissions\ToolAccess;
use Bfm\Core\Projects\ProjectPurger;
use Bfm\Core\Settings\SettingNeedsConfirm;
use Bfm\Core\Settings\Settings;
use Bfm\Core\Settings\SettingsService;
use Bfm\Core\Settings\SettingsStore;

require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';

(static function () use ($check, $throws, $basePath): void
	{
	$boot = new Container();
	((require $basePath . '/core/services.php')(bfm_config()))($boot);
	$pdo = $boot->get(\PDO::class);

	$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
		{
		$s = $pdo->prepare($sql);
		$s->execute($p);
		return $s;
		};
	$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();

	$accounts = [];

	try
		{
		foreach (['A', 'B'] as $n)
			{
			$q('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())', ['n' => 'c5-log-' . $n, 's' => 'selftest-' . bin2hex(random_bytes(4))]);
			$accounts[$n] = (int) $pdo->lastInsertId();
			}

		$A = $accounts['A'];
		$B = $accounts['B'];

		$add = static function (int $account, string $action, int $daysAgo, int $times = 1) use ($q): void
			{
			for ($n = 0; $n < $times; $n++)
				{
				$q(
					"INSERT INTO activity_log (account_id, actor_label, action, target_type, target_id, project_id, created_at)
					 VALUES (:a, 'selftest', :act, 'item', NULL, NULL, NOW() - INTERVAL :d DAY - INTERVAL :s SECOND)",
					['a' => $account, 'act' => $action, 'd' => $daysAgo, 's' => $n],
				);
				}
			};

		$count = static fn (int $account, string $where = '1 = 1', array $p = []): int
			=> (int) $one("SELECT COUNT(*) FROM activity_log WHERE account_id = :a AND {$where}", ['a' => $account] + $p);
		$old = static fn (int $account, string $action): int
			=> (int) $one('SELECT COUNT(*) FROM activity_log WHERE account_id = :a AND action = :act AND created_at < NOW() - INTERVAL 30 DAY', ['a' => $account, 'act' => $action]);

		// Old: 7 work entries, 1 admin (tag change), 2 role changes and a
		// setting change (security), one action not on the list. Recent: 2.
		$add($A, 'item.created', 40, 6);
		$add($A, 'comment.added', 45);
		$add($A, 'item.tags_changed', 50);
		$add($A, 'role.updated', 60, 2);
		$add($A, 'setting.changed', 41);
		$add($A, 'thing.renamed_since', 42);
		$add($A, 'item.created', 5, 2);
		$add($B, 'item.created', 40, 3);

		$ret = new LogRetention($pdo, new Actions(), 3);

		// ------------------------------------------------------- preview
		$p = $ret->preview($A, 30);
		$check('RD preview: the 8 that may go (work and admin), not security, not off the list, not recent', $p['count'] === 8, json_encode($p));
		$check('RD preview: oldest and newest dates, and the cut', $p['oldest'] !== null && $p['newest'] !== null && $p['oldest'] < $p['newest'] && $p['cut'] !== null && $p['newest'] < $p['cut']);
		$check('RD preview at 0: nothing', $ret->preview($A, 0)['count'] === 0);
		$check('RD preview at 100: nothing that old', $ret->preview($A, 100)['count'] === 0);
		$check('RD preview changes nothing', $count($A) === 14);

		// ------------------------------------------------------- due
		$check('RD due: never pruned', $ret->due($A, 30));
		$check('RD due: never at 0', !$ret->due($A, 0));

		// ------------------------------------------------------- prune
		$r1 = $ret->prune($A, 30, 'selftest prune', 2);
		$check('RD a run of 2 pages of 3: 6 removed, more left', $r1['removed'] === 6 && $r1['more'], json_encode($r1));
		$check('RD due again at once: the last run stopped short', $ret->due($A, 30));
		$r2 = $ret->prune($A, 30, 'selftest prune', 2);
		$check('RD the next run finishes: 2 more, nothing left', $r2['removed'] === 2 && !$r2['more'], json_encode($r2));
		$check('RD old work and admin entries gone', $old($A, 'item.created') === 0 && $old($A, 'comment.added') === 0 && $old($A, 'item.tags_changed') === 0);
		$check('RD security entries kept', $old($A, 'role.updated') === 2 && $old($A, 'setting.changed') === 1);
		$check('RD an action not on the list kept', $old($A, 'thing.renamed_since') === 1);
		$check('RD recent entries kept', $count($A, "action = 'item.created'") === 2);
		$check('RD the other account untouched', $count($B) === 3);

		$pruned = $q("SELECT actor_user_id, actor_label, target_type, project_id, details FROM activity_log WHERE account_id = :a AND action = 'log.pruned' ORDER BY id", ['a' => $A])->fetchAll(\PDO::FETCH_ASSOC);
		$d1 = json_decode((string) ($pruned[0]['details'] ?? ''), true);
		$d2 = json_decode((string) ($pruned[1]['details'] ?? ''), true);
		$check('RD one log.pruned entry per run, as the label given, no person, no project', count($pruned) === 2 && $pruned[0]['actor_user_id'] === null
			&& $pruned[0]['actor_label'] === 'selftest prune' && $pruned[0]['project_id'] === null, json_encode($pruned));
		$check('RD it says how many, the cut, the day count, and whether more was left', ($d1['removed'] ?? null) === 6 && ($d1['more'] ?? null) === true
			&& ($d2['removed'] ?? null) === 2 && ($d2['more'] ?? null) === false && ($d1['keep_days'] ?? null) === 30 && is_string($d1['older_than'] ?? null), json_encode([$d1, $d2]));
		$check('RD log.pruned is itself a security entry (never pruned)', (new Actions())->isSecurity('log.pruned'));

		$check('RD not due again the same day, same count', !$ret->due($A, 30));
		$check('RD due at once when the day count changes', $ret->due($A, 20));
		$before = $count($A);
		$r3 = $ret->prune($A, 30, 'selftest prune');
		$check('RD a run with nothing to remove writes nothing', $r3['removed'] === 0 && $count($A) === $before);
		$check('RD prune at 0 removes nothing', $ret->prune($A, 0, 'selftest prune')['removed'] === 0 && $count($A) === $before);

		// Not due for 23 hours, then due.
		$q('UPDATE settings SET setting_value = :v WHERE account_id = :a AND setting_key = :k', ['v' => (time() - 22 * 3600) . '|30|0', 'a' => $A, 'k' => LogRetention::STATE_KEY]);
		$check('RD 22 hours after the last run: not due', !$ret->due($A, 30));
		$q('UPDATE settings SET setting_value = :v WHERE account_id = :a AND setting_key = :k', ['v' => (time() - 23 * 3600) . '|30|0', 'a' => $A, 'k' => LogRetention::STATE_KEY]);
		$check('RD 23 hours after: due', $ret->due($A, 30));
		$q('UPDATE settings SET setting_value = :v WHERE account_id = :a AND setting_key = :k', ['v' => 'not a state', 'a' => $A, 'k' => LogRetention::STATE_KEY]);
		$check('RD a state it cannot read counts as never pruned', $ret->due($A, 30));

		// ------------------------------------------------------- runDue
		$q("INSERT INTO settings (account_id, setting_key, setting_value, updated_by_id, updated_at) VALUES (:a, 'log.keep_days', '30', NULL, NOW())", ['a' => $A]);
		$q("INSERT INTO settings (account_id, setting_key, setting_value, updated_by_id, updated_at) VALUES (:a, 'log.keep_days', '0', NULL, NOW())", ['a' => $B]);
		$add($A, 'item.created', 35, 2);
		$check('RD runDue: the due account at its own setting; 0 is left alone', $ret->runDue([$A, $B]) === 2 && $old($A, 'item.created') === 0 && $count($B) === 3);
		$add($A, 'item.created', 35);
		$check('RD runDue: not again the same day', $ret->runDue([$A, $B]) === 0 && $old($A, 'item.created') === 1);
		$q("UPDATE settings SET setting_value = 'x9' WHERE account_id = :a AND setting_key = 'log.keep_days'", ['a' => $B]);
		$check('RD runDue: a broken stored value counts as 0 (keep all)', $ret->runDue([$B]) === 0 && $count($B) === 3);

		// ------------------------------------------------------- the cleanup job
		$q('DELETE FROM settings WHERE account_id = :a AND setting_key = :k', ['a' => $A, 'k' => LogRetention::STATE_KEY]);
		$job  = new CleanupJob($pdo, new ProjectPurger($pdo), new ItemPurger($pdo), null, null, null, new LogRetention($pdo, new Actions()));
		$said = $job->run(10);
		$labels = $q("SELECT actor_label FROM activity_log WHERE account_id = :a AND action = 'log.pruned' ORDER BY id DESC LIMIT 1", ['a' => $A])->fetchColumn();
		$check('RD the cleanup job prunes a due account, as the cleanup job', $old($A, 'item.created') === 0 && $labels === 'cleanup job' && preg_match('/\blog [1-9]\d*\b/', $said) === 1, $said);
		$check('RD the cleanup job\'s line says how many', str_contains($said, ', log '), $said);

		// ------------------------------------------------------- SettingsService (P-3 B)
		$tenant = new TenantContext();
		$tenant->bind($A);
		$logger = $boot->get(\Bfm\Core\Error\Logger::class);
		$store  = new SettingsStore($pdo, $tenant);
		$build  = static fn (?LogRetention $r): SettingsService => new SettingsService(
			new ToolAccess('selftest'),
			new Settings($store, $logger),
			$store,
			(new ActivityLog($pdo, $tenant, null))->withLabel('selftest'),
			new Transaction($pdo),
			$r,
			$r === null ? null : $tenant,
			);
		$svc     = $build(new LogRetention($pdo, new Actions()));
		$setting = static fn (): string => (string) $one("SELECT setting_value FROM settings WHERE account_id = :a AND setting_key = 'log.keep_days'", ['a' => $A]);

		$check('RD from 30 to 0 (keep everything): no question', $svc->set('log.keep_days', '0') && $setting() === '0');
		$add($A, 'item.created', 12, 3);
		$asked = null;
		try
			{
			$svc->set('log.keep_days', '10');
			}
		catch (SettingNeedsConfirm $e)
			{
			$asked = $e;
			}
		$check('RD from 0 to 10, with 3 entries older: asks, with the count and dates', $asked !== null && $asked->count === 3 && $asked->value === 10 && $asked->oldest !== null);
		$check('RD ... and saves nothing', $setting() === '0');
		$check('RD a confirmation for another value does not count', $throws(fn () => $svc->set('log.keep_days', '10', 11), SettingNeedsConfirm::class) && $setting() === '0');
		$check('RD confirmed: saved, and logged as a setting change from 0 to 10', $svc->set('log.keep_days', '10', 10) && $setting() === '10'
			&& json_decode((string) $one("SELECT details FROM activity_log WHERE account_id = :a AND action = 'setting.changed' ORDER BY id DESC LIMIT 1", ['a' => $A]), true)
				=== ['setting' => 'log.keep_days', 'from' => 0, 'to' => 10]);
		$check('RD raising (10 to 60): no question', $svc->set('log.keep_days', '60') && $setting() === '60');
		$check('RD lowering when nothing is that old (60 to 50): no question', $svc->set('log.keep_days', '50') && $setting() === '50');
		$check('RD lowering past old entries (50 to 10): asks again', $throws(fn () => $svc->set('log.keep_days', '10'), SettingNeedsConfirm::class) && $setting() === '50');
		$check('RD built without LogRetention: refuses to lower without counting', $throws(fn () => $build(null)->set('log.keep_days', '10'), \LogicException::class) && $setting() === '50');
		$check('RD a value below 0 is refused by the rule', $throws(fn () => $svc->set('log.keep_days', '-5'), \Bfm\Core\Permissions\RoleRefused::class));
		}
	finally
		{
		foreach ($accounts as $id)
			{
			bfm_selftest_purge($pdo, $id);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $id]);
			}
		}
	})();
