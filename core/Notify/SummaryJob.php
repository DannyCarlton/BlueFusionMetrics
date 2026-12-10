<?php
declare(strict_types=1);

namespace Bfm\Core\Notify;

use Bfm\Core\Cron\Job;
use Bfm\Core\Error\Logger;
use PDO;

/**
 * The daily summary (C6-BUILDPLAN.md section 7, Q10 A). Every 5 minutes,
 * for each person with lines waiting for a summary:
 *
 *   - their summary hour must have come today, in their own time zone,
 *     and they must not have had one today (users.last_summary_on, a date
 *     in their zone);
 *   - the summary holds the lines made before today's summary hour; lines
 *     made after it wait for tomorrow's, so the summary never arrives
 *     twice in a day or at an odd hour;
 *   - read lines are left out (you have seen them), and so are lines whose
 *     thing the person can no longer see (NotifyMail), and kinds turned to
 *     Don't email since;
 *   - one mail, grouped by project then thing, only when something is
 *     left. Every line it covered becomes 'summarized'.
 *
 * Without a confirmed address, for a disabled person, or on a site without
 * mail, the lines are dropped ('skipped'); the in-app list keeps them.
 *
 * On a site using BFM Cron a summary can be late when nobody has the site
 * open (P-1 A); the server cron setting fixes that.
 *
 * NOT TENANT-SCOPED, like the mail sender: every query names the account.
 */
final class SummaryJob implements Job
	{
	/** People looked at per run at most. */
	public const PEOPLE = 2000;

	/** Lines in one summary at most (the rest, next day). */
	public const LINES = 1000;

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
		return 'notify.summary';
		}

	public function everySeconds(): int
		{
		return 300;
		}

	public function run(int $budgetSeconds): string
		{
		$deadline = microtime(true) + max(1, $budgetSeconds);

		// NOT TENANT-SCOPED: everyone with lines for a summary (idx_notifications_mail).
		$people = $this->pdo->query(
			"SELECT DISTINCT account_id, user_id FROM notifications WHERE mail_state = 'summary' LIMIT " . self::PEOPLE
		)->fetchAll(PDO::FETCH_NUM);

		$accounts = [];
		$sent     = 0;
		$dropped  = 0;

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
				$this->logger->logThrowable('error', $e, 'Daily summary: person ' . (int) $uid . ' in account ' . $aid . ' could not be mailed.');
				continue;
				}

			$sent    += $r === 'sent' ? 1 : 0;
			$dropped += $r === 'skipped' ? 1 : 0;
			}

		return $sent === 0 && $dropped === 0 ? 'nothing due' : "{$sent} summary mail(s)" . ($dropped > 0 ? ", {$dropped} person(s) without mail" : '');
		}

	/**
	 * One person. $now (UTC) is for the self-test; default the database's.
	 *
	 * @return string 'sent', 'empty' (covered, nothing left to mail),
	 *                'not yet', or 'skipped' (nobody to mail)
	 */
	public function person(NotifyAccount $acct, int $userId, ?\DateTimeImmutable $now = null): string
		{
		$aid    = $acct->accountId;
		$now  ??= new \DateTimeImmutable((string) $this->pdo->query('SELECT NOW()')->fetchColumn(), new \DateTimeZone('UTC'));
		$person = NotifyMailJob::personRow($this->pdo, $aid, $userId);

		if ($person === null || !$acct->mail->isSetUp())
			{
			$s = $this->pdo->prepare(
				"UPDATE notifications SET mail_state = 'skipped' WHERE account_id = :a AND user_id = :u AND mail_state = 'summary'"
			);
			$s->execute(['a' => $aid, 'u' => $userId]);

			return 'skipped';
			}

		$zone  = new \DateTimeZone($person['timezone']);
		$local = $now->setTimezone($zone);
		$today = $local->format('Y-m-d');

		if ((int) $local->format('G') < $person['summaryHour'] || $person['lastSummaryOn'] === $today)
			{
			return 'not yet';
			}

		// Lines made before today's summary hour, in the person's zone.
		$cutoff = (new \DateTimeImmutable($today . ' ' . sprintf('%02d', $person['summaryHour']) . ':00:00', $zone))
			->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

		$s = $this->pdo->prepare(
			"SELECT * FROM notifications WHERE account_id = :a AND user_id = :u AND mail_state = 'summary' AND created_at < :c"
			. ' ORDER BY id LIMIT ' . self::LINES
		);
		$s->execute(['a' => $aid, 'u' => $userId, 'c' => $cutoff]);
		$rows = $s->fetchAll(PDO::FETCH_ASSOC);

		if ($rows === [])
			{
			return 'not yet';
			}

		$prefs  = NotifyMailJob::prefs($this->pdo, $aid, $userId);
		$off    = [];
		$read   = [];
		$unread = [];

		foreach ($rows as $r)
			{
			$kind = (string) $r['kind'];

			if ($this->kinds->has($kind) && $this->kinds->delivery($kind, $prefs[$kind] ?? null) === NotifyKinds::OFF)
				{
				$off[] = (int) $r['id'];
				}
			elseif ($r['read_at'] !== null)
				{
				$read[] = (int) $r['id'];
				}
			else
				{
				$unread[] = $r;
				}
			}

		$this->pdo->beginTransaction();

		try
			{
			$res = $unread === []
				? ['queued' => null, 'used' => [], 'unseen' => []]
				: $acct->mail->summary($person, array_map([NotificationStore::class, 'fromRow'], $unread));

			$this->mark($aid, $userId, $off, 'skipped');
			$this->mark($aid, $userId, array_merge($read, $res['used'], $res['unseen']), 'summarized');

			$u = $this->pdo->prepare('UPDATE users SET last_summary_on = :d WHERE account_id = :a AND id = :u');
			$u->execute(['d' => $today, 'a' => $aid, 'u' => $userId]);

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

		return $res['queued'] !== null ? 'sent' : 'empty';
		}

	/**
	 * NOT TENANT-SCOPED: names the account; ids come from the rows read.
	 *
	 * @param list<int> $ids
	 */
	private function mark(int $accountId, int $userId, array $ids, string $state): void
		{
		foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk)
			{
			$s = $this->pdo->prepare(
				'UPDATE notifications SET mail_state = :s WHERE account_id = :a AND user_id = :u'
				. " AND mail_state = 'summary' AND id IN (" . implode(',', array_map('intval', $chunk)) . ')'
			);
			$s->execute(['s' => $state, 'a' => $accountId, 'u' => $userId]);
			}
		}
	}
