<?php
declare(strict_types=1);

namespace Bfm\Core\Notify;

use Bfm\Core\Cron\Job;
use Bfm\Core\Error\Logger;
use PDO;

/**
 * Due reminders (C6-BUILDPLAN.md section 8; Q7 A, P-5 A). Every 15
 * minutes, for each item that is not done and not in the bin, with a due
 * day or a due time, and each person assigned to it who can still see it:
 *
 *   "Due tomorrow"  once the person's local date is the day before the due
 *                   day and their summary hour has come (P-5 A);
 *   "Overdue"       once their local date is the day after the due day, at
 *                   the same hour; or later, up to OVERDUE_DAYS after it
 *                   (a quiet site that wakes up still says it once).
 *
 * A due time (due_at, UTC) is due on its day in the person's own zone.
 * Each is sent at most once per due date (item_due_notices, which keeps
 * the value it was sent for: a changed date no longer matches, so the
 * reminder is sent again for the new date). An item done before its
 * reminder gets none.
 *
 * Nothing is sent for an item that went overdue more than OVERDUE_DAYS
 * ago, so the first run on a site with old overdue work sends nothing
 * about it (decision while building, as the 1-hour late rule).
 *
 * Each reminder is a notification of kind "Due reminders" (why
 * 'assigned', no log entry), mailed by the person's choice for that kind:
 * right away (no 10-minute wait: there is nothing to merge), in the daily
 * summary, or not at all. People responsible for the assignee with copies
 * on (Q5 A) get a copy, if they can see the item.
 *
 * NOT TENANT-SCOPED, like the other jobs: every query names the account.
 */
final class DueJob implements Job
	{
	public const OVERDUE_DAYS = 3;

	/**
	 * @param \Closure(int):NotifyAccount $accountFor
	 */
	public function __construct(
		private readonly PDO $pdo,
		private readonly \Closure $accountFor,
		private readonly NotifyKinds $kinds,
		private readonly Logger $logger,
	)
		{
		}

	public function name(): string
		{
		return 'notify.due';
		}

	public function everySeconds(): int
		{
		return 900;
		}

	public function run(int $budgetSeconds): string
		{
		$deadline = microtime(true) + max(1, $budgetSeconds);
		$made     = 0;
		$behind   = 0;

		foreach ($this->pdo->query('SELECT id FROM accounts ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $aid)
			{
			if (microtime(true) >= $deadline)
				{
				$behind++;
				continue;
				}

			try
				{
				$made += $this->runAccount(($this->accountFor)((int) $aid));
				}
			catch (\PDOException $e)
				{
				throw $e;
				}
			catch (\Throwable $e)
				{
				$this->logger->logThrowable('error', $e, 'Due reminders: account ' . (int) $aid . ' could not be checked.');
				}
			}

		if ($made === 0 && $behind === 0)
			{
			return 'nothing due';
			}

		return "{$made} reminder(s)" . ($behind > 0 ? ", {$behind} account(s) next time" : '');
		}

	/**
	 * One account. $now (UTC) is for the self-test; default the database's.
	 * Returns how many reminders were made (copies not counted).
	 */
	public function runAccount(NotifyAccount $acct, ?\DateTimeImmutable $now = null): int
		{
		$aid  = $acct->accountId;
		$utc  = new \DateTimeZone('UTC');
		$now ??= new \DateTimeImmutable((string) $this->pdo->query('SELECT NOW()')->fetchColumn(), $utc);

		// Every zone is within a day of UTC, so this window holds every
		// item that can be due tomorrow or recently overdue anywhere.
		$from = $now->modify('-' . (self::OVERDUE_DAYS + 2) . ' days');
		$to   = $now->modify('+2 days');

		$s = $this->pdo->prepare(
			'SELECT i.id, i.project_id, i.title, i.due_on, i.due_at, ia.user_id, u.summary_hour, COALESCE(u.timezone, a.timezone) AS tz'
			. ' FROM items i'
			. ' JOIN item_assignees ia ON ia.item_id = i.id'
			. ' JOIN users u ON u.id = ia.user_id AND u.account_id = i.account_id AND u.is_active = 1'
			. ' JOIN accounts a ON a.id = i.account_id'
			. ' WHERE i.account_id = :a AND i.completed_at IS NULL AND i.deleted_at IS NULL'
			. ' AND ((i.due_on IS NOT NULL AND i.due_on BETWEEN :d1 AND :d2)'
			. ' OR (i.due_on IS NULL AND i.due_at IS NOT NULL AND i.due_at BETWEEN :t1 AND :t2))'
			. ' ORDER BY i.id, ia.user_id'
		);
		$s->execute([
			'a'  => $aid,
			'd1' => $from->format('Y-m-d'),
			'd2' => $to->format('Y-m-d'),
			't1' => $from->format('Y-m-d H:i:s'),
			't2' => $to->format('Y-m-d H:i:s'),
			]);
		$rows = $s->fetchAll(PDO::FETCH_ASSOC);

		if ($rows === [])
			{
			return 0;
			}

		$sent = [];
		$ids  = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['id'], $rows)));

		foreach (array_chunk($ids, 500) as $chunk)
			{
			$q = $this->pdo->prepare(
				'SELECT item_id, user_id, which, due_value FROM item_due_notices WHERE account_id = :a AND item_id IN (' . implode(',', $chunk) . ')'
			);
			$q->execute(['a' => $aid]);

			foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $n)
				{
				$sent[(int) $n['item_id']][(int) $n['user_id']][(string) $n['which']] = (string) $n['due_value'];
				}
			}

		$made = 0;

		foreach ($rows as $r)
			{
			$itemId = (int) $r['id'];
			$userId = (int) $r['user_id'];
			$zone   = is_string($r['tz']) && in_array($r['tz'], \DateTimeZone::listIdentifiers(), true) ? new \DateTimeZone($r['tz']) : $utc;
			$which  = self::which($r['due_on'], $r['due_at'], $now, $zone, (int) $r['summary_hour']);

			if ($which === null)
				{
				continue;
				}

			$value = $r['due_on'] !== null ? (string) $r['due_on'] : (string) $r['due_at'];

			if (($sent[$itemId][$userId][$which] ?? null) === $value)
				{
				continue;
				}

			if (!$acct->sees($userId, NotifyLines::SEE['item'], (int) $r['project_id']))
				{
				continue;
				}

			$this->remind($acct, $r, $userId, $which, $value);
			$sent[$itemId][$userId][$which] = $value;
			$made++;
			}

		return $made;
		}

	/**
	 * Which reminder is due now for one person, or null. Pure, for the
	 * self-test.
	 */
	public static function which(?string $dueOn, ?string $dueAt, \DateTimeImmutable $now, \DateTimeZone $zone, int $hour): ?string
		{
		if ($dueOn !== null && $dueOn !== '')
			{
			$day = substr($dueOn, 0, 10);
			}
		elseif ($dueAt !== null && $dueAt !== '')
			{
			$t = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', substr($dueAt, 0, 19), new \DateTimeZone('UTC'));

			if ($t === false)
				{
				return null;
				}

			$day = $t->setTimezone($zone)->format('Y-m-d');
			}
		else
			{
			return null;
			}

		// Calendar days compared as UTC midnights, so a daylight-saving
		// change in the person's zone cannot make a day 23 hours long.
		$local = $now->setTimezone($zone);
		$utc   = new \DateTimeZone('UTC');
		$today = \DateTimeImmutable::createFromFormat('!Y-m-d', $local->format('Y-m-d'), $utc);
		$due   = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, $utc);

		if ($due === false || $today === false)
			{
			return null;
			}

		$days   = (int) $today->diff($due)->format('%r%a'); // due minus today
		$atHour = (int) $local->format('G') >= $hour;

		if ($days === 1 && $atHour)
			{
			return 'tomorrow';
			}

		if ($days <= -1 && $days >= -self::OVERDUE_DAYS && ($days < -1 || $atHour))
			{
			return 'overdue';
			}

		return null;
		}

	/**
	 * Records the reminder and makes its notifications (the assignee's and
	 * any copies) in one transaction.
	 *
	 * @param array<string,mixed> $r
	 */
	private function remind(NotifyAccount $acct, array $r, int $userId, string $which, string $value): void
		{
		$aid     = $acct->accountId;
		$details = ['which' => $which, 'due' => $value];

		$this->pdo->beginTransaction();

		try
			{
			$this->pdo->prepare(
				'INSERT INTO item_due_notices (account_id, item_id, user_id, which, due_value, sent_at)'
				. ' VALUES (:a, :i, :u, :w, :v, NOW())'
				. ' ON DUPLICATE KEY UPDATE due_value = :v2, sent_at = NOW()'
			)->execute(['a' => $aid, 'i' => (int) $r['id'], 'u' => $userId, 'w' => $which, 'v' => $value, 'v2' => $value]);

			$this->insert($aid, $userId, null, 'assigned', $r, $details);

			$c = $this->pdo->prepare('SELECT user_id FROM user_links WHERE account_id = :a AND for_user_id = :f AND copy_notices = 1');
			$c->execute(['a' => $aid, 'f' => $userId]);

			foreach ($c->fetchAll(PDO::FETCH_COLUMN) as $parent)
				{
				$parent = (int) $parent;

				if ($parent !== $userId && $acct->sees($parent, NotifyLines::SEE['item'], (int) $r['project_id']))
					{
					$this->insert($aid, $parent, $userId, 'copy', $r, $details);
					}
				}

			$this->pdo->commit();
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
	 * @param array<string,mixed> $r
	 * @param array<string,string> $details
	 */
	private function insert(int $accountId, int $userId, ?int $copyOf, string $why, array $r, array $details): void
		{
		$prefs    = NotifyMailJob::prefs($this->pdo, $accountId, $userId);
		$delivery = $this->kinds->delivery('due', $prefs['due'] ?? null);
		$state    = match ($delivery)
			{
			NotifyKinds::NOW     => 'waiting',
			NotifyKinds::SUMMARY => 'summary',
			default              => 'none',
			};

		$this->pdo->prepare(
			'INSERT INTO notifications'
			. ' (account_id, user_id, log_id, action, kind, why, copy_of_user_id, actor_user_id, for_user_id, project_id,'
			. '  thing_type, thing_id, comment_id, thing_name, details, created_at, read_at, mail_state, mail_due_at)'
			. " VALUES (:a, :u, NULL, 'item.due', 'due', :why, :copy, NULL, NULL, :pid,"
			. "  'item', :tid, NULL, :tname, :details, NOW(), NULL, :state, " . ($state === 'waiting' ? 'NOW()' : 'NULL') . ')' // word: SQL values
		)->execute([
			'a'       => $accountId,
			'u'       => $userId,
			'why'     => $why,
			'copy'    => $copyOf,
			'pid'     => (int) $r['project_id'],
			'tid'     => (int) $r['id'],
			'tname'   => mb_substr((string) $r['title'], 0, 250, 'UTF-8'),
			'details' => json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
			'state'   => $state,
			]);
		}
	}
