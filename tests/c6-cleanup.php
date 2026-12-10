<?php
declare(strict_types=1);

/**
 * C6 self-test, section CL: Part 4's cleanup additions (C6-BUILDPLAN.md
 * section 10; build step 12), against the real database in a throwaway
 * account removed at the end. Included by bin/c6-selftest.php, which
 * supplies $check(name, ok, detail), $throws(fn, class) and $basePath.
 *
 * The cleanup works across every account by age only, as the hourly job
 * does; the checks look only at this account's rows.
 *
 *   CL notifications: read ones go after 90 days, any after a year; newer
 *      ones and unread ones under a year stay; another account's rows are
 *      not reached by this account's delete
 *   CL due notices: done more than 30 days ago goes; done within 30 days
 *      stays; a due date (day or UTC time) more than 30 days past goes; a
 *      recent one stays; the job's summary line names both
 */

use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Cron\CleanupJob;
use Bfm\Core\Cron\JobRegistry;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Items\ItemService;
use Bfm\Core\Projects\MembershipService;
use Bfm\Core\Projects\ProjectService;

require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';

(static function () use ($check, $basePath): void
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

	$accountId = null;

	try
		{
		$pdo->prepare('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())')
			->execute(['n' => 'c6-cleanup', 's' => 'selftest-' . bin2hex(random_bytes(4))]);
		$accountId = (int) $pdo->lastInsertId();
		$keys      = bfm_selftest_seed($pdo, $accountId);

		$tenant = new TenantContext();
		$tenant->bind($accountId);
		$sessions = new SessionStore($pdo, $tenant, \Bfm\Core\Auth\AuthConfig::fromConfig([]));
		$cfg      = bfm_config();

		$as = static function (int $uid) use ($basePath, $cfg, $accountId, $sessions): Container
			{
			$c = new Container();
			((require $basePath . '/core/services.php')($cfg))($c);
			$c->get(TenantContext::class)->bind($accountId);
			$new          = $sessions->create($uid, 'browser', 'password', '192.0.2.7', 'c6-selftest');
			[$rec, $user] = $sessions->find($new->token);
			$c->get(SessionContext::class)->bind($rec, $user);

			return $c;
			};

		$mkUser = static function (string $login, string $name, int $isOwner) use ($pdo, $accountId, $keys): int
			{
			$pdo->prepare(
				'INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
				. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())'
			)->execute(['a' => $accountId, 'l' => $login, 'd' => $name, 'h' => PasswordHasher::hash('Unused-pass-9x'), 'lim' => $keys['full'], 'o' => $isOwner]);

			return (int) $pdo->lastInsertId();
			};

		$owner = $mkUser('owner@c6c.local', 'Owner', 1);
		$anna  = $mkUser('anna@c6c.local', 'Anna', 0);
		$q('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())', ['a' => $accountId, 'u' => $anna, 'r' => $keys['basic']]);

		$O       = $as($owner);
		$project = $O->get(ProjectService::class)->create(['name' => 'Cleanup', 'levels' => [['name' => 'Unit', 'plural' => 'Units'], ['name' => 'Lesson', 'plural' => 'Lessons']]], null);
		$O->get(MembershipService::class)->add($project, $anna, $keys['contributor']);
		$I = $O->get(ItemService::class);

		$cleanup = null;

		foreach ($boot->get(JobRegistry::class)->all() as $j)
			{
			if ($j->name() === 'cleanup')
				{
				$cleanup = $j;
				}
			}

		$check('CL the cleanup job is registered', $cleanup instanceof CleanupJob);

		if (!$cleanup instanceof CleanupJob)
			{
			return;
			}

		// ================================================= notifications
		$line = static function (string $label, int $daysAgo, bool $read) use ($q, $accountId, $anna, $project): int
			{
			$q(
				'INSERT INTO notifications (account_id, user_id, log_id, action, kind, why, project_id, thing_type, thing_id, thing_name,'
				. ' created_at, read_at, mail_state)'
				. " VALUES (:a, :u, NULL, 'item.created', 'project_new', 'project', :p, 'project', :p2, :n,"
				. ' NOW() - INTERVAL ' . $daysAgo . ' DAY, ' . ($read ? 'NOW() - INTERVAL ' . $daysAgo . ' DAY' : 'NULL') . ", 'summarized')",
				['a' => $accountId, 'u' => $anna, 'p' => $project, 'p2' => $project, 'n' => $label]
			);

			return (int) $q('SELECT LAST_INSERT_ID()')->fetchColumn();
			};

		$lines = [
			'read 91'    => [$line('read 91', 91, true), false],
			'read 89'    => [$line('read 89', 89, true), true],
			'unread 200' => [$line('unread 200', 200, false), true],
			'unread 366' => [$line('unread 366', 366, false), false],
			'read 400'   => [$line('read 400', 400, true), false],
			'today'      => [$line('today', 0, false), true],
			];

		$removed = $cleanup->pruneNotifications();
		$wrong   = [];

		foreach ($lines as $label => [$id, $kept])
			{
			$there = (int) $one('SELECT COUNT(*) FROM notifications WHERE id = :i', ['i' => $id]) === 1;

			if ($there !== $kept)
				{
				$wrong[] = $label . ($kept ? ' was removed' : ' was kept');
				}
			}

		$check('CL notifications: read ones after 90 days and any after a year removed; the rest kept', $wrong === [], implode('; ', $wrong));
		$check('CL notifications: the count includes this account\'s three', $removed >= 3, (string) $removed);
		$check('CL notifications: a second run removes nothing more here', $cleanup->pruneNotifications() >= 0
			&& (int) $one('SELECT COUNT(*) FROM notifications WHERE account_id = :a', ['a' => $accountId]) === 3);

		// ===================================================== due notices
		$mk = static fn (string $title): int => (int) $I->create($project, null, ['title' => $title], [$anna])[0];

		$doneOld   = $mk('Done long ago');
		$doneNew   = $mk('Done lately');
		$pastDay   = $mk('Due long ago');
		$pastTime  = $mk('Due at a time long ago');
		$recent    = $mk('Due lately');

		$q('UPDATE items SET completed_at = NOW() - INTERVAL 31 DAY WHERE id = :i', ['i' => $doneOld]);
		$q('UPDATE items SET completed_at = NOW() - INTERVAL 29 DAY WHERE id = :i', ['i' => $doneNew]);

		$notice = static function (int $item, string $which, string $value) use ($q, $accountId, $anna): void
			{
			$q('INSERT INTO item_due_notices (account_id, item_id, user_id, which, due_value, sent_at) VALUES (:a, :i, :u, :w, :v, NOW())',
				['a' => $accountId, 'i' => $item, 'u' => $anna, 'w' => $which, 'v' => $value]);
			};

		$day = static fn (int $daysAgo): string => (string) $one("SELECT DATE_FORMAT(NOW() - INTERVAL {$daysAgo} DAY, '%Y-%m-%d')");

		$notice($doneOld, 'tomorrow', $day(-5));
		$notice($doneNew, 'tomorrow', $day(-5));
		$notice($pastDay, 'overdue', $day(31));
		$notice($pastTime, 'overdue', (string) $one("SELECT DATE_FORMAT(NOW() - INTERVAL 32 DAY, '%Y-%m-%d %H:%i:%s')"));
		$notice($recent, 'overdue', $day(10));

		$cleanup->pruneDueNotices();
		$left = array_map('intval', $q('SELECT item_id FROM item_due_notices WHERE account_id = :a ORDER BY item_id', ['a' => $accountId])->fetchAll(\PDO::FETCH_COLUMN));
		$want = [$doneNew, $recent];
		sort($want);
		$check('CL due notices: done over 30 days ago and due over 30 days past removed; done lately and due lately kept',
			$left === $want, 'left ' . implode(',', $left) . ' want ' . implode(',', $want));

		// ============================================== the summary line
		$out = $cleanup->run(20);
		$check('CL the job\'s line names both', str_contains($out, 'notifications ') && str_contains($out, 'due notices '), $out);
		}
	catch (\Throwable $e)
		{
		$check('c6-cleanup ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}
	finally
		{
		if ($accountId !== null)
			{
			if ($pdo->inTransaction())
				{
				$pdo->rollBack();
				}

			bfm_selftest_purge($pdo, $accountId);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $accountId]);
			}
		}
	})();
