<?php
declare(strict_types=1);

namespace Bfm\Core\Notify;

use Bfm\Core\Cron\Job;
use Bfm\Core\Error\Logger;
use Bfm\Core\Log\Actions;
use Bfm\Core\Permissions\PermissionEngine;
use PDO;

/**
 * Makes notifications from the activity log (C6-BUILDPLAN.md section 3).
 * No service has to remember to notify: a change that is logged is
 * notified, and only then.
 *
 * Every minute, for each account: reads the log after notify_cursor's
 * last_log_id, oldest first, up to BATCH entries a batch, as many batches
 * as the sweep's time budget allows. For each entry NotifyRules keeps the
 * follows and says who is told; each notification is written with how it
 * will be mailed (the person's choice for that kind: waiting for 10
 * minutes, into the daily summary, or not at all; Part 3 sends). The
 * cursor moves forward in the same transaction, so a crash re-reads at
 * most one batch, and the unique key (user_id, log_id) refuses a second
 * line for the same person and change.
 *
 * The cursor is taken with SELECT ... FOR UPDATE, so two runs (a sweep and
 * the self-test) never read the same batch. An account with no cursor
 * yet (made after migration 0012) starts at its newest entry: nobody is
 * told about the past.
 *
 * An entry the rules cannot read (a coding or data error) is logged to the
 * error log and stepped over, so one bad entry never stops an account's
 * notifications for good. A database error rolls the batch back; the next
 * sweep tries again.
 *
 * NOT TENANT-SCOPED (P-4*, as MailJob and CleanupJob): it works across
 * accounts, every query names the account itself, and nothing comes from
 * a page. The permission engine for each batch is made for that account
 * alone ($engineFor), fresh, so a change in permissions is seen at the
 * next batch.
 */
final class NotifyJob implements Job
	{
	public const BATCH = 500;

	/** Right-away mail waits this long, so a burst of changes is one mail (Q9 A). */
	public const WAIT_MINUTES = 10;

	/**
	 * @param \Closure(int):PermissionEngine $engineFor a fresh engine for one account
	 * @param (\Closure(int, PermissionEngine):\Bfm\Core\Modules\ModuleRowWho)|null $modulesFor who may see a module
	 *        row, for one account with that batch's engine (M1 Part 10b step 20d); null: module rows tell nobody
	 */
	public function __construct(
		private readonly PDO $pdo,
		private readonly \Closure $engineFor,
		private readonly NotifyKinds $kinds,
		private readonly Actions $actions,
		private readonly Logger $logger,
		private readonly int $batch = self::BATCH,
		private readonly ?\Closure $modulesFor = null,
	)
		{
		if ($batch < 1 || $batch > 5000)
			{
			throw new \InvalidArgumentException('NotifyJob: a batch is 1 to 5,000 entries.');
			}
		}

	public function name(): string
		{
		return 'notify';
		}

	public function everySeconds(): int
		{
		return 60;
		}

	public function run(int $budgetSeconds): string
		{
		$deadline = microtime(true) + max(1, $budgetSeconds);
		$entries  = 0;
		$told     = 0;
		$behind   = 0;

		foreach ($this->pdo->query('SELECT id FROM accounts ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $aid)
			{
			if (microtime(true) >= $deadline)
				{
				$behind++;
				continue;
				}

			$r = $this->runAccount((int) $aid, PHP_INT_MAX, $deadline);
			$entries += $r['entries'];
			$told    += $r['told'];
			$behind  += $r['more'] ? 1 : 0;
			}

		if ($entries === 0 && $behind === 0)
			{
			return 'nothing new';
			}

		return "read {$entries} log entries, {$told} notifications"
			. ($behind > 0 ? ", {$behind} account(s) to finish next time" : '');
		}

	/**
	 * Works through one account's new entries: up to $maxBatches batches,
	 * stopping at $deadline (a microtime). The self-test calls this.
	 *
	 * @return array{entries:int, told:int, more:bool}
	 */
	public function runAccount(int $accountId, int $maxBatches = PHP_INT_MAX, ?float $deadline = null): array
		{
		$entries = 0;
		$told    = 0;
		$batches = 0;

		while (true)
			{
			if ($batches >= $maxBatches || ($deadline !== null && microtime(true) >= $deadline))
				{
				return ['entries' => $entries, 'told' => $told, 'more' => $this->hasNew($accountId)];
				}

			$r = $this->runBatch($accountId);

			if ($r === null)
				{
				return ['entries' => $entries, 'told' => $told, 'more' => false];
				}

			$entries += $r['entries'];
			$told    += $r['told'];
			$batches++;

			if ($r['entries'] < $this->batch)
				{
				return ['entries' => $entries, 'told' => $told, 'more' => false];
				}
			}
		}

	/**
	 * One batch in one transaction. Null when there was nothing to read.
	 *
	 * @return array{entries:int, told:int}|null
	 */
	private function runBatch(int $accountId): ?array
		{
		if (!$this->hasNew($accountId))
			{
			return null;
			}

		$this->pdo->beginTransaction();

		try
			{
			$cur = $this->pdo->prepare('SELECT last_log_id FROM notify_cursor WHERE account_id = :a FOR UPDATE');
			$cur->execute(['a' => $accountId]);
			$from = $cur->fetchColumn();

			if ($from === false)
				{
				$this->pdo->commit();
				return null;
				}

			$read = $this->pdo->prepare(
				'SELECT * FROM activity_log WHERE account_id = :a AND id > :from ORDER BY id LIMIT ' . $this->batch
			);
			$read->execute(['a' => $accountId, 'from' => (int) $from]);
			$rows = $read->fetchAll(PDO::FETCH_ASSOC);

			if ($rows === [])
				{
				$this->pdo->commit();
				return null;
				}

			$engine = ($this->engineFor)($accountId);
			$rules  = new NotifyRules($this->pdo, $accountId, $engine, $this->kinds, $this->actions,
				$this->modulesFor === null ? null : ($this->modulesFor)($accountId, $engine));
			$told  = 0;

			foreach ($rows as $r)
				{
				$e = self::entryOf($r);

				try
					{
					$out = $rules->entry($e);
					}
				catch (\PDOException $pe)
					{
					throw $pe;
					}
				catch (\Throwable $bad)
					{
					$this->logger->logThrowable('error', $bad, 'Notify job: log entry ' . $e['id'] . ' (' . $e['action'] . ') could not be read; nobody was told about it.');
					continue;
					}

				foreach ($out as $n)
					{
					$told += $this->write($accountId, $e, $n, $rules->delivery($n['user'], $n['kind']));
					}
				}

			$last = (int) $rows[count($rows) - 1]['id'];

			$this->pdo->prepare('UPDATE notify_cursor SET last_log_id = :id, updated_at = NOW() WHERE account_id = :a')
				->execute(['id' => $last, 'a' => $accountId]);

			$this->pdo->commit();

			return ['entries' => count($rows), 'told' => $told];
			}
		catch (\Throwable $e)
			{
			if ($this->pdo->inTransaction())
				{
				$this->pdo->rollBack();
				}

			throw $e;
			}
		}

	/**
	 * Whether the account has log entries the job has not read. Makes the
	 * cursor, at the newest entry, for an account that has none.
	 */
	private function hasNew(int $accountId): bool
		{
		$cur = $this->pdo->prepare('SELECT last_log_id FROM notify_cursor WHERE account_id = :a');
		$cur->execute(['a' => $accountId]);
		$from = $cur->fetchColumn();

		if ($from === false)
			{
			$this->pdo->prepare(
				'INSERT INTO notify_cursor (account_id, last_log_id, updated_at)
				 SELECT :a, COALESCE((SELECT MAX(id) FROM activity_log WHERE account_id = :a2), 0), NOW()
				 ON DUPLICATE KEY UPDATE account_id = account_id'
			)->execute(['a' => $accountId, 'a2' => $accountId]);

			return false;
			}

		$next = $this->pdo->prepare('SELECT 1 FROM activity_log WHERE account_id = :a AND id > :from LIMIT 1');
		$next->execute(['a' => $accountId, 'from' => (int) $from]);

		return $next->fetchColumn() !== false;
		}

	/**
	 * One notification. Returns 1 when written, 0 when this person already
	 * has a line for this change.
	 *
	 * @param array<string,mixed> $e
	 * @param array{user:int, kind:string, why:string, copyOf:?int, thingType:string, thingId:?int, commentId:?int, thingName:?string, details:array<string,mixed>} $n
	 */
	private function write(int $accountId, array $e, array $n, string $delivery): int
		{
		$state = match ($delivery)
			{
			NotifyKinds::NOW     => 'waiting',
			NotifyKinds::SUMMARY => 'summary',
			default              => 'none',
			};

		$name = $n['thingName'] === null ? null : mb_substr($n['thingName'], 0, 250, 'UTF-8');

		$s = $this->pdo->prepare(
			'INSERT INTO notifications
			   (account_id, user_id, log_id, action, kind, why, copy_of_user_id, actor_user_id, for_user_id, project_id,
			    thing_type, thing_id, comment_id, thing_name, details, created_at, read_at, mail_state, mail_due_at)
			 VALUES
			   (:a, :u, :log, :act, :kind, :why, :copy, :actor, :for, :pid,
			    :tt, :tid, :cid, :tname, :details, :at, NULL, :state, ' . ($state === 'waiting' ? 'DATE_ADD(:at2, INTERVAL ' . self::WAIT_MINUTES . ' MINUTE)' : 'NULL') . ')
			 ON DUPLICATE KEY UPDATE id = id'
		);

		$p = [
			'a'       => $accountId,
			'u'       => $n['user'],
			'log'     => $e['id'],
			'act'     => $e['action'],
			'kind'    => $n['kind'],
			'why'     => $n['why'],
			'copy'    => $n['copyOf'],
			'actor'   => $e['actor'],
			'for'     => $e['for'],
			'pid'     => $e['projectId'],
			'tt'      => $n['thingType'],
			'tid'     => $n['thingId'],
			'cid'     => $n['commentId'],
			'tname'   => $name,
			'details' => $n['details'] === [] ? null : json_encode($n['details'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
			'at'      => $e['at'],
			'state'   => $state,
			];

		if ($state === 'waiting')
			{
			$p['at2'] = $e['at'];
			}

		$s->execute($p);

		// 1 inserted; 0 (or 2 on some servers' count of a no-op update) when
		// the row was there already.
		return $s->rowCount() === 1 ? 1 : 0;
		}

	/**
	 * @param array<string,mixed> $r an activity_log row
	 * label: the actor's label when no person is the actor ('cleanup job', 'module osh'; M1 Part 11 step 21d), else null.
	 *
	 * @return array{id:int, actor:?int, for:?int, label:?string, action:string, targetType:string, targetId:?int, name:?string, projectId:?int, details:array<string,mixed>, at:string}
	 */
	public static function entryOf(array $r): array
		{
		$d = $r['details'] === null ? [] : json_decode((string) $r['details'], true);

		return [
			'id'         => (int) $r['id'],
			'actor'      => $r['actor_user_id'] === null ? null : (int) $r['actor_user_id'],
			'for'        => $r['for_user_id'] === null ? null : (int) $r['for_user_id'],
			'label'      => isset($r['actor_label']) ? (string) $r['actor_label'] : null,
			'action'     => (string) $r['action'],
			'targetType' => (string) $r['target_type'],
			'targetId'   => $r['target_id'] === null ? null : (int) $r['target_id'],
			'name'       => isset($r['target_name']) ? (string) $r['target_name'] : null,
			'projectId'  => $r['project_id'] === null ? null : (int) $r['project_id'],
			'details'    => is_array($d) ? $d : [],
			'at'         => (string) $r['created_at'],
			];
		}
	}
