<?php
declare(strict_types=1);

namespace Bfm\Core\Mail;

use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\TenantRepository;
use Bfm\Core\Error\Logger;
use InvalidArgumentException;
use PDO;

/**
 * mail_queue: every outgoing message (B2 plan sections 2 and 4).
 *
 * Messages are rendered before they are queued, so sending needs no account,
 * no template and no request: the cron sweep can send any account's mail.
 *
 *   queueAndSend()  mail someone is waiting for (P-1 B*): stored already
 *                   claimed ('sending', try 1), sent in this request. No
 *                   sweep can pick it up in between.
 *   queue()         everything else: 'waiting'; the next sweep sends it.
 *   sendDue()       the sweep (BFM Cron's MailJob, step 5).
 *
 * The recipient's name is kept with the address (to_name, migration 0013),
 * so mail sent by the sweep is addressed by name like mail sent at once.
 *
 * Tries (H3b): 3 over about 30 minutes. Try 1 at once, try 2 five minutes
 * after it fails, try 3 twenty-five minutes after that, then 'failed' and
 * logged as an error. A row stuck in 'sending' for over 10 minutes (the
 * process died mid-send) goes back to 'waiting', or to 'failed' if that was
 * its last try. Every time comes from the database clock.
 *
 * Cross-account (P-4*): sendDue()'s queries and the by-id updates below are
 * deliberately NOT tenant-scoped. Each is marked "NOT TENANT-SCOPED" and
 * takes no input from a visitor: ids come from the queue itself.
 */
final class MailQueue extends TenantRepository
	{
	/** Seconds before try 2 and before try 3. */
	public const RETRY_DELAYS = [300, 1500];

	public const MAX_ATTEMPTS = 3;

	public const STUCK_MINUTES = 10;

	public function __construct(
		PDO $pdo,
		TenantContext $tenant,
		private readonly ?Transport $transport,
		private readonly MimeBuilder $builder,
		private readonly Logger $logger
	)
		{
		parent::__construct($pdo, $tenant);
		}

	protected function table(): string
		{
		return 'mail_queue';
		}

	/** Stores a message for the next sweep. Returns its id. */
	public function queue(Message $message): int
		{
		return $this->insert($message, false);
		}

	/** Stores a message already claimed, then sends it now. */
	public function queueAndSend(Message $message): SendResult
		{
		$id = $this->insert($message, true);

		return $this->attempt($id, 1, $message);
		}

	/**
	 * The sweep: recovers stuck rows, then sends up to $limit due messages
	 * from every account, oldest first, stopping early when $budgetSeconds
	 * (if > 0) runs out. Returns how many were tried.
	 */
	public function sendDue(int $limit, float $budgetSeconds = 0.0): int
		{
		$deadline = $budgetSeconds > 0 ? microtime(true) + $budgetSeconds : null;

		$this->recoverStuck();

		// NOT TENANT-SCOPED (P-4*): the sweep serves every account.
		$ids = $this->unscoped(
			"SELECT id FROM {T} WHERE state = 'waiting' AND next_attempt_at <= NOW()"
			. ' ORDER BY next_attempt_at, id LIMIT ' . max(1, $limit)
		)->fetchAll(PDO::FETCH_COLUMN);

		$tried = 0;

		foreach ($ids as $id)
			{
			if ($deadline !== null && microtime(true) >= $deadline)
				{
				break;
				}

			// NOT TENANT-SCOPED (P-4*): claim by id; the state test makes the
			// claim safe when two sweeps overlap (only one UPDATE matches).
			$claim = $this->unscoped(
				"UPDATE {T} SET state = 'sending', attempts = attempts + 1, next_attempt_at = NOW()"
				. " WHERE id = :id AND state = 'waiting'",
				['id' => (int) $id]
			);

			if ($claim->rowCount() !== 1)
				{
				continue;
				}

			// NOT TENANT-SCOPED (P-4*): the row just claimed.
			$row = $this->unscoped('SELECT * FROM {T} WHERE id = :id', ['id' => (int) $id])->fetch(PDO::FETCH_ASSOC);

			if ($row === false)
				{
				continue;
				}

			$tried++;

			try
				{
				$extra = isset($row['headers']) && $row['headers'] !== null && $row['headers'] !== ''
					? json_decode((string) $row['headers'], true)
					: [];

				if (!is_array($extra))
					{
					throw new InvalidArgumentException('Stored extra headers are not readable.');
					}

				$message = new Message(
					(string) $row['kind'],
					(string) $row['to_address'],
					(string) $row['subject'],
					(string) $row['body_html'],
					(string) $row['body_text'],
					(string) ($row['to_name'] ?? ''),
					$extra,
					// C8 (decision 2, migration 0015): the sender's name kept
					// with the row, as the account's site name was when queued.
					(string) ($row['from_name'] ?? ''),
				);
				}
			catch (InvalidArgumentException $e)
				{
				// Only possible if a row was edited by hand: no retry can fix it.
				$this->finish((int) $id, 'failed', 'Stored message is unusable: ' . $e->getMessage(), null);
				$this->logger->log('error', 'Mail: stored message unusable; marked failed.', ['queue_id' => (int) $id]);
				continue;
				}

			$this->attempt((int) $id, (int) $row['attempts'], $message);
			}

		return $tried;
		}

	/** Rows in 'sending' longer than STUCK_MINUTES go back to 'waiting' (or 'failed'). */
	public function recoverStuck(): int
		{
		// NOT TENANT-SCOPED (P-4*): a stuck row may belong to any account.
		return $this->unscoped(
			'UPDATE {T} SET'
			. " state = CASE WHEN attempts >= :max THEN 'failed' ELSE 'waiting' END,"
			. " last_error = 'Sending was interrupted (the process stopped mid-send).'"
			. " WHERE state = 'sending' AND next_attempt_at < NOW() - INTERVAL " . self::STUCK_MINUTES . ' MINUTE',
			['max' => self::MAX_ATTEMPTS]
		)->rowCount();
		}

	private function insert(Message $message, bool $claimed): int
		{
		$now = (string) $this->pdo->query('SELECT NOW()')->fetchColumn();

		$row = [
			'kind'            => $message->kind,
			'to_address'      => $message->toAddress,
			'subject'         => $message->subject,
			'body_html'       => $message->html,
			'body_text'       => $message->text,
			'state'           => $claimed ? 'sending' : 'waiting',
			'attempts'        => $claimed ? 1 : 0,
			'next_attempt_at' => $now,
			'created_at'      => $now,
		];

		// C6 (migration 0012): only a message with extra headers names the
		// column, so this still runs against a database before 0012.
		if ($message->headers !== [])
			{
			$row['headers'] = json_encode($message->headers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
			}

		// C6 close-out (migration 0013, Q-A A): the name goes with the
		// message, so the sweep's mail is addressed by name too. Named only
		// when there is one, as above.
		if ($message->toName !== '')
			{
			$row['to_name'] = $message->toName;
			}

		// C8 (decision 2, migration 0015): so the background sender, which
		// sends for every account, uses the site's name too.
		if ($message->fromName !== '')
			{
			$row['from_name'] = $message->fromName;
			}

		return $this->insertScoped($row);
		}

	/** One try of a claimed row. $attempt is this try's number (1-3). */
	private function attempt(int $id, int $attempt, Message $message): SendResult
		{
		try
			{
			if ($this->transport === null)
				{
				throw new MailFailed('Mail is not set up on this site.');
				}

			$via = $this->transport->send($this->builder->build($message));
			$this->finish($id, 'sent', null, $via);

			return SendResult::sent($id, $via);
			}
		catch (MailFailed $e)
			{
			$reason = $e->getMessage();

			if ($this->transport === null || $attempt >= self::MAX_ATTEMPTS)
				{
				$this->finish($id, 'failed', $reason, null);
				$this->logger->log('error', 'Mail: gave up.', [
					'queue_id' => $id,
					'kind'     => $message->kind,
					'attempt'  => $attempt,
					'reason'   => $reason,
				]);

				return SendResult::failed($id, $reason);
				}

			$delay = self::RETRY_DELAYS[$attempt - 1] ?? self::RETRY_DELAYS[count(self::RETRY_DELAYS) - 1];

			// NOT TENANT-SCOPED (P-4*): by id, a row this process claimed.
			$this->unscoped(
				"UPDATE {T} SET state = 'waiting', last_error = :err,"
				. ' next_attempt_at = NOW() + INTERVAL ' . (int) $delay . ' SECOND WHERE id = :id',
				['err' => $reason, 'id' => $id]
			);

			$this->logger->log('warning', 'Mail: try failed; will retry.', [
				'queue_id'    => $id,
				'kind'        => $message->kind,
				'attempt'     => $attempt,
				'retry_in_s'  => (int) $delay,
				'reason'      => $reason,
			]);

			return SendResult::retrying($id, $reason);
			}
		}

	private function finish(int $id, string $state, ?string $error, ?string $transport): void
		{
		// NOT TENANT-SCOPED (P-4*): by id, a row this process claimed.
		$this->unscoped(
			'UPDATE {T} SET state = :state, last_error = :err, transport = :via,'
			. " sent_at = CASE WHEN :state2 = 'sent' THEN NOW() ELSE sent_at END WHERE id = :id",
			['state' => $state, 'state2' => $state, 'err' => $error, 'via' => $transport, 'id' => $id]
		);
		}
	}
