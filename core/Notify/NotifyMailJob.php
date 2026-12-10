<?php
declare(strict_types=1);

namespace Bfm\Core\Notify;

use Bfm\Core\Cron\Job;
use Bfm\Core\Error\Logger;
use PDO;

/**
 * Right-away mail (C6-BUILDPLAN.md section 7, Q9 A). Every minute:
 *
 *   1. Late: a waiting line more than LATE_MINUTES past its send time goes
 *      into the person's next daily summary instead (Danny, 2026-10-15,
 *      A), so a site whose jobs stopped for a while never sends a burst.
 *      Security notices are sent however late (they never go into a
 *      summary).
 *   2. For each person with a waiting line that is due (oldest first):
 *      their waiting lines are taken by thing. A thing is mailed when its
 *      oldest line is due; the later waiting lines about it go in the same
 *      mail ("3 new comments on “Essay”"), so a burst is one mail.
 *        - read lines are dropped ('skipped'): opening the thing (or Mark
 *          all read) stops its mail;
 *        - lines the person can no longer see are dropped (NotifyMail);
 *        - the person's current choice is asked again: a kind changed to
 *          Don't email (on the page or by a stop link) is dropped, one
 *          changed to the daily summary moves there;
 *        - the hourly limit: after HOURLY_LIMIT notification mails to the
 *          person in the last hour, the rest go into the next summary
 *          (security notices are never held);
 *        - no confirmed address, a disabled person, or a site without
 *          mail: dropped. The in-app list still has every line.
 *      Each mail is queued (B2: rendered now, three tries) and its lines
 *      marked 'sent' in one transaction.
 *
 * Works across accounts, like the mail sender: every query below is NOT
 * TENANT-SCOPED and names the account itself; nothing comes from a page.
 * Each account's lines are drawn with that account's own NotifyAccount
 * ($accountFor), made fresh for each run.
 */
final class NotifyMailJob implements Job
	{
	public const LATE_MINUTES = 60;

	public const HOURLY_LIMIT = 30;

	/** People handled per run at most; the rest next minute. */
	public const PEOPLE = 100;

	/** A person's waiting lines read per run at most. */
	public const LINES = 500;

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
		return 'notify.mail';
		}

	public function everySeconds(): int
		{
		return 60;
		}

	public function run(int $budgetSeconds): string
		{
		$deadline = microtime(true) + max(1, $budgetSeconds);
		$late     = $this->moveLate();

		// NOT TENANT-SCOPED: every account's due lines (idx_notifications_mail).
		$people = $this->pdo->query(
			"SELECT account_id, user_id FROM notifications WHERE mail_state = 'waiting' AND mail_due_at <= NOW()"
			. ' GROUP BY account_id, user_id ORDER BY MIN(mail_due_at) LIMIT ' . self::PEOPLE
		)->fetchAll(PDO::FETCH_NUM);

		$accounts = [];
		$t        = ['mails' => 0, 'skipped' => 0, 'held' => 0];

		foreach ($people as [$aid, $uid])
			{
			if (microtime(true) >= $deadline)
				{
				break;
				}

			$aid = (int) $aid;

			try
				{
				$accounts[$aid] ??= ($this->accountFor)($aid);
				$r = $this->person($accounts[$aid], (int) $uid);
				}
			catch (\PDOException $e)
				{
				throw $e;
				}
			catch (\Throwable $e)
				{
				// One person's bad line must not stop everyone's mail. Their
				// due lines stay waiting; past the hour they go to the summary.
				$this->logger->logThrowable('error', $e, 'Notification mail: person ' . (int) $uid . ' in account ' . $aid . ' could not be mailed.');
				continue;
				}

			foreach ($t as $k => $v)
				{
				$t[$k] = $v + $r[$k];
				}
			}

		if ($people === [] && $late === 0)
			{
			return 'nothing due';
			}

		return "{$t['mails']} mail(s), {$t['skipped']} line(s) dropped, {$t['held']} to the summary"
			. ($late > 0 ? ", {$late} late to the summary" : '');
		}

	/**
	 * Lines more than LATE_MINUTES past their send time go to the summary
	 * (security kinds excepted). Returns how many moved.
	 */
	public function moveLate(): int
		{
		$secure = array_values(array_filter($this->kinds->all(), fn (string $k): bool => $this->kinds->isSecurity($k)));
		$marks  = [];
		$p      = [];

		foreach ($secure as $i => $k)
			{
			$marks[]   = ':k' . $i;
			$p['k' . $i] = $k;
			}

		// NOT TENANT-SCOPED: by age only, across every account.
		$s = $this->pdo->prepare(
			"UPDATE notifications SET mail_state = 'summary', mail_due_at = NULL"
			. " WHERE mail_state = 'waiting' AND mail_due_at < NOW() - INTERVAL " . self::LATE_MINUTES . ' MINUTE'
			. ($marks === [] ? '' : ' AND kind NOT IN (' . implode(',', $marks) . ')')
			. ' LIMIT 5000'
		);
		$s->execute($p);

		return $s->rowCount();
		}

	/**
	 * One person's due mail. The self-test calls this.
	 *
	 * @return array{mails:int, skipped:int, held:int}
	 */
	public function person(NotifyAccount $acct, int $userId): array
		{
		$aid    = $acct->accountId;
		$out    = ['mails' => 0, 'skipped' => 0, 'held' => 0];
		$now    = (string) $this->pdo->query('SELECT NOW()')->fetchColumn();
		$person = self::personRow($this->pdo, $aid, $userId);

		$s = $this->pdo->prepare(
			"SELECT * FROM notifications WHERE account_id = :a AND user_id = :u AND mail_state = 'waiting'"
			. ' ORDER BY id LIMIT ' . self::LINES
		);
		$s->execute(['a' => $aid, 'u' => $userId]);
		$rows = $s->fetchAll(PDO::FETCH_ASSOC);

		if ($rows === [])
			{
			return $out;
			}

		$due = array_values(array_filter($rows, static fn (array $r): bool => $r['mail_due_at'] !== null && (string) $r['mail_due_at'] <= $now));

		if ($person === null || !$acct->mail->isSetUp())
			{
			$out['skipped'] += $this->mark($aid, $userId, array_column($due, 'id'), 'skipped');

			return $out;
			}

		// The person's choices now, not when the lines were made.
		$prefs = self::prefs($this->pdo, $aid, $userId);
		$keep  = [];
		$drop  = [];
		$move  = [];

		foreach ($rows as $r)
			{
			$kind = (string) $r['kind'];
			$d    = $this->kinds->has($kind) ? $this->kinds->delivery($kind, $prefs[$kind] ?? null) : NotifyKinds::NOW;

			if ($d === NotifyKinds::OFF)
				{
				$drop[] = (int) $r['id'];
				}
			elseif ($d === NotifyKinds::SUMMARY)
				{
				$move[] = (int) $r['id'];
				}
			else
				{
				$keep[] = $r;
				}
			}

		$out['skipped'] += $this->mark($aid, $userId, $drop, 'skipped');
		$out['held']    += $this->mark($aid, $userId, $move, 'summary');

		// By thing; a thing is due when its oldest waiting line is.
		$things = [];

		foreach ($keep as $r)
			{
			$key = $r['thing_type'] . ':' . ($r['thing_id'] ?? 'n' . $r['id']);
			$things[$key][] = $r;
			}

		$sent = self::sentLastHour($this->pdo, $aid, $person['email']);

		foreach ($things as $group)
			{
			if ((string) $group[0]['mail_due_at'] > $now)
				{
				continue;
				}

			$read   = array_values(array_filter($group, static fn (array $r): bool => $r['read_at'] !== null));
			$unread = array_values(array_filter($group, static fn (array $r): bool => $r['read_at'] === null));

			$out['skipped'] += $this->mark($aid, $userId, array_column($read, 'id'), 'skipped');

			if ($unread === [])
				{
				continue;
				}

			$security = $this->kinds->has((string) $unread[0]['kind']) && $this->kinds->isSecurity((string) $unread[0]['kind']);

			if (!$security && $sent >= self::HOURLY_LIMIT)
				{
				$out['held'] += $this->mark($aid, $userId, array_column($unread, 'id'), 'summary');
				continue;
				}

			$this->pdo->beginTransaction();

			try
				{
				$res = $acct->mail->rightAway($person, array_map([NotificationStore::class, 'fromRow'], $unread));

				$this->mark($aid, $userId, $res['used'], $res['queued'] === null ? 'skipped' : 'sent');
				$out['skipped'] += $this->mark($aid, $userId, $res['unseen'], 'skipped');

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

			if ($res['queued'] !== null)
				{
				$out['mails']++;
				$sent++;
				}
			}

		return $out;
		}

	// ===================================================== shared by jobs

	/**
	 * Who a mail goes to, or null when nothing may be mailed to them: no
	 * confirmed contact address, or disabled. Their zone: their own, else
	 * the account's, else UTC. NOT TENANT-SCOPED: names the account.
	 *
	 * @return array{id:int, name:string, email:string, timezone:string, summaryHour:int, lastSummaryOn:?string}|null
	 */
	public static function personRow(PDO $pdo, int $accountId, int $userId): ?array
		{
		$s = $pdo->prepare(
			'SELECT u.id, u.display_name, u.contact_email, u.contact_verified_at, u.is_active, u.summary_hour, u.last_summary_on,'
			. ' COALESCE(u.timezone, a.timezone) AS tz'
			. ' FROM users u JOIN accounts a ON a.id = u.account_id WHERE u.account_id = :a AND u.id = :u'
		);
		$s->execute(['a' => $accountId, 'u' => $userId]);
		$r = $s->fetch(PDO::FETCH_ASSOC);

		if ($r === false || (int) $r['is_active'] !== 1 || $r['contact_email'] === null || $r['contact_email'] === ''
			|| $r['contact_verified_at'] === null)
			{
			return null;
			}

		$zone = is_string($r['tz']) && in_array($r['tz'], \DateTimeZone::listIdentifiers(), true) ? $r['tz'] : 'UTC';

		return [
			'id'            => (int) $r['id'],
			'name'          => (string) $r['display_name'],
			'email'         => (string) $r['contact_email'],
			'timezone'      => $zone,
			'summaryHour'   => (int) $r['summary_hour'],
			'lastSummaryOn' => $r['last_summary_on'] === null ? null : (string) $r['last_summary_on'],
			];
		}

	/**
	 * A person's stored choices. NOT TENANT-SCOPED: names the account.
	 *
	 * @return array<string,string>
	 */
	public static function prefs(PDO $pdo, int $accountId, int $userId): array
		{
		$s = $pdo->prepare('SELECT kind, delivery FROM notify_prefs WHERE account_id = :a AND user_id = :u');
		$s->execute(['a' => $accountId, 'u' => $userId]);

		return array_map('strval', $s->fetchAll(PDO::FETCH_KEY_PAIR));
		}

	/** Right-away notification mails queued to this address in the last hour. */
	private static function sentLastHour(PDO $pdo, int $accountId, string $address): int
		{
		$s = $pdo->prepare(
			'SELECT COUNT(*) FROM mail_queue WHERE account_id = :a AND to_address = :t AND kind = :k'
			. ' AND created_at > NOW() - INTERVAL 1 HOUR'
		);
		$s->execute(['a' => $accountId, 't' => $address, 'k' => NotifyMail::NOW]);

		return (int) $s->fetchColumn();
		}

	/**
	 * Sets lines' mail state, only those still waiting. NOT TENANT-SCOPED:
	 * names the account; ids come from the rows read above.
	 *
	 * @param list<int|string> $ids
	 */
	private function mark(int $accountId, int $userId, array $ids, string $state): int
		{
		$ids = array_values(array_unique(array_map('intval', $ids)));

		if ($ids === [])
			{
			return 0;
			}

		$n = 0;

		foreach (array_chunk($ids, 500) as $chunk)
			{
			$s = $this->pdo->prepare(
				'UPDATE notifications SET mail_state = :s, mail_due_at = NULL'
				. ' WHERE account_id = :a AND user_id = :u AND mail_state = \'waiting\' AND id IN (' . implode(',', $chunk) . ')'
			);
			$s->execute(['s' => $state, 'a' => $accountId, 'u' => $userId]);
			$n += $s->rowCount();
			}

		return $n;
		}
	}
