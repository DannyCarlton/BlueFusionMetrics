<?php
declare(strict_types=1);

namespace Bfm\Core\Cron;

use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Comments\CommentPurger;
use Bfm\Core\Files\FilePurger;
use Bfm\Core\Files\PendingScans;
use Bfm\Core\Items\ItemPurger;
use Bfm\Core\Log\LogRetention;
use Bfm\Core\Projects\ProjectPurger;
use Bfm\Core\Settings\Settings;
use PDO;

/**
 * Hourly housekeeping, every account at once (B2 plan section 5; P-4*):
 *
 *   sessions            expired logins (SessionStore's own rule; C8: each
 *                       row carries the idle limit it started under, so
 *                       one rule serves every account)
 *   passkey_challenges  past their 5-minute life
 *   email_tokens        past their expiry (used ones are deleted on use)
 *   reset_requests      older than 24 hours (the daily limit's window)
 *   login_attempts      older than 2 days (C8: the longest window plus the
 *                       longest lock the Logins tab allows, 1,440 minutes
 *                       each, so no account's lock is cut short)
 *   resend_marks        (C8) older than a day (the "N an hour" limits)
 *   known_browsers      (C8 Q17 A) not seen for 90 days (a browser then
 *                       counts as new again)
 *   mail_queue          (C8 P-2 A) rows older than 30 days, for the Mail
 *                       tab; the message text of a sent mail is emptied
 *                       at the first run after it went (a failed one keeps
 *                       it, so "Send again" works, until the row goes)
 *   projects            (C1) in the bin longer than the account's day count
 *                       (setting projects.bin_days, default 30): removed for
 *                       good with everything beneath them, deepest first,
 *                       one transaction per project, up to 20 a run; one
 *                       log row per project removed ('cleanup job')
 *   items               (C2) the same for items: a binned item (the one
 *                       clicked, not inside another binned item or a
 *                       binned project) with everything beneath it,
 *                       deepest level first, one transaction each, up to
 *                       50 a run, one log row per item removed
 *   discussions         (C3) the same for binned discussions, with every
 *                       comment in them; up to 50 a run
 *   comments            (C3) comments deleted one by one whose own days
 *                       are up (the "deleted" mark goes with them, P-3 B);
 *                       up to 200 a run, one log row each
 *   files, folders      (C4) files and folders deleted one by one whose
 *                       own days are up; a folder with everything in it.
 *                       One transaction each, one log row each
 *   module rows         (M1 Part 10 step 19d, P10-Q6 A) rows of module
 *                       tables in a project's bin whose days are up, every
 *                       module table on the site with the bin's columns;
 *                       up to 200 a run, one transaction and one log row
 *                       (module.row_purged) each
 *   swept               (C4 section 6) stored_files rows nothing points
 *                       at, files on disk with no row, upload work
 *                       folders: each older than a day. A 24th of the
 *                       storage folders per run (by the hour), so each
 *                       about once a day; one log row per disk file
 *   scanned             (C4 step 14) versions stored while the virus
 *                       scanner was down, asked about again (PendingScans):
 *                       clean ones can be downloaded; an infected one is
 *                       removed, one 'file.infected' log row each. Up to
 *                       50 a run; none when no scanner is set up
 *   log                 (C5 Q14 C) each account's log entries older than
 *                       its "Keep the log for (days)", security entries
 *                       always kept; at most once a day per account, up to
 *                       100,000 entries a run (Log\LogRetention, the only
 *                       code that removes log rows; one log.pruned row)
 *   notifications       (C6 section 10) read lines older than 90 days, any
 *                       line older than a year. Per account, so each delete
 *                       walks idx_notifications_age; no log row (a line is
 *                       a copy of a log entry, not a record of its own)
 *   due notices         (C6 section 10) item_due_notices for items done
 *                       more than 30 days ago, or whose recorded due date
 *                       is more than 30 days past. DueJob never reminds
 *                       about an item that far overdue, so nothing is sent
 *                       twice; an item reopened within 30 days keeps its
 *                       records
 *
 * Files whose rows a purge removed are deleted from disk after each
 * commit (FilePurger::flush()), so "for good" means the bytes too.
 *
 * The same clearing also happens inside ordinary requests where it did
 * before (expired logins at login, passkey challenges on issue), as a
 * backstop for sites whose sweep never runs.
 *
 * Every query here is deliberately NOT TENANT-SCOPED (P-4*): it deletes by
 * age only, takes no input, and returns counts only. Each delete is capped
 * per run so a large backlog cannot hold a table lock for long; the rest
 * goes next hour.
 */
final class CleanupJob implements Job
	{
	public const BATCH = 5000;

	/** Failed-password rows are kept this long (C8: 1,440 + 1,440 minutes). */
	public const ATTEMPTS_KEPT_MINUTES = 2880;

	/** Mail rows are kept this long for the Mail tab (C8 P-2 A; B2 kept 7). */
	public const MAIL_KEPT_DAYS = 30;

	/**
	 * C8 P-2 A: a sent mail's text is not kept (the Mail tab shows when, to
	 * whom, what kind, the subject and the state). Up to BATCH a run.
	 */
	private function emptySentMail(): int
		{
		return (int) $this->pdo->exec(
			"UPDATE mail_queue SET body_html = '', body_text = '' WHERE state = 'sent' AND (body_html <> '' OR body_text <> '') LIMIT " . self::BATCH
		);
		}

	public function __construct(
		private readonly PDO $pdo,
		private readonly ProjectPurger $purger,
		private readonly ItemPurger $itemPurger,
		?CommentPurger $commentPurger = null,
		?FilePurger $filePurger = null,
		private readonly ?PendingScans $scans = null,
		private readonly ?LogRetention $retention = null,
		?\Bfm\Core\Modules\ModuleThingPurger $moduleThings = null,
	)
		{
		$this->commentPurger = $commentPurger ?? new CommentPurger($pdo, $filePurger);
		$this->filePurger    = $filePurger ?? $this->commentPurger->files();
		$this->moduleThings  = $moduleThings ?? new \Bfm\Core\Modules\ModuleThingPurger($pdo, $this->commentPurger);
		}

	/** M1 Part 10b step 20c: what hangs on a module row goes before the row. */
	private readonly \Bfm\Core\Modules\ModuleThingPurger $moduleThings;

	private readonly CommentPurger $commentPurger;

	private readonly FilePurger $filePurger;

	public function name(): string
		{
		return 'cleanup';
		}

	public function everySeconds(): int
		{
		return 3600;
		}

	public function run(int $budgetSeconds): string
		{
		$counts = [
			'sessions'   => $this->delete('DELETE FROM sessions WHERE ' . SessionStore::EXPIRED_WHERE),
			'challenges' => $this->delete('DELETE FROM passkey_challenges WHERE expires_at <= NOW()'),
			'tokens'     => $this->delete('DELETE FROM email_tokens WHERE expires_at <= NOW()'),
			'resets'     => $this->delete('DELETE FROM reset_requests WHERE created_at < NOW() - INTERVAL 24 HOUR'),
			'attempts'   => $this->delete('DELETE FROM login_attempts WHERE created_at < NOW() - INTERVAL ' . self::ATTEMPTS_KEPT_MINUTES . ' MINUTE'),
			'resend marks' => $this->delete('DELETE FROM resend_marks WHERE created_at < NOW() - INTERVAL 1 DAY'),
			'browsers'   => $this->delete('DELETE FROM known_browsers WHERE last_seen_at < NOW() - INTERVAL ' . \Bfm\Core\Auth\KnownBrowsers::DAYS . ' DAY'),
			'mail'       => $this->delete('DELETE FROM mail_queue WHERE created_at < NOW() - INTERVAL ' . self::MAIL_KEPT_DAYS . ' DAY'),
			'mail text'  => $this->emptySentMail(),
			'projects'   => $this->purgeProjects(),
			'items'      => $this->purgeItems(),
			'discussions' => $this->purgeDiscussions(),
			'comments'   => $this->purgeComments(),
			'files'      => $this->purgeFiles(),
			'folders'    => $this->purgeFolders(),
			'module rows' => $this->purgeModuleRows(),
			'swept'      => $this->sweep((int) floor(time() / 3600) % 24),
			'scanned'    => $this->rescan(),
			'log'        => $this->retention === null ? 0 : $this->retention->runDue(),
			'notifications' => $this->pruneNotifications(),
			'due notices' => $this->pruneDueNotices(),
		];

		// What the purgers above removed from the database, from disk too.
		$this->filePurger->flush();
		$this->commentPurger->files()->flush();

		$parts = [];

		foreach ($counts as $what => $n)
			{
			$parts[] = "{$what} {$n}";
			}

		return 'removed: ' . implode(', ', $parts);
		}

	/**
	 * Projects whose days in the bin are up (C1 section 7). Each tree in its
	 * own transaction with its log rows, so one failure leaves the others
	 * done and itself whole. NOT TENANT-SCOPED (P-4*): every query names the
	 * account itself.
	 */
	private function purgeProjects(): int
		{
		$log = $this->pdo->prepare(
			"INSERT INTO activity_log (account_id, actor_label, action, target_type, target_id, project_id, details, created_at)
			 VALUES (:aid, 'cleanup job', 'project.purged', 'project', :id, :id2, :details, NOW())"
		);

		$count = 0;

		foreach ($this->purger->due() as $due)
			{
			$this->pdo->beginTransaction();

			try
				{
				foreach ($this->purger->purgeTree($due['accountId'], $due['id']) as $r)
					{
					$log->execute([
						'aid'     => $due['accountId'],
						'id'      => $r['id'],
						'id2'     => $r['id'],
						'details' => json_encode(['name' => $r['name'], 'parent' => $r['parentId'], 'items' => $r['items'], 'how' => 'days in the bin were up'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
						]);
					$count++;
					}

				$this->pdo->commit();
				}
			catch (\Throwable $e)
				{
				$this->pdo->rollBack();

				throw $e;
				}
			}

		return $count;
		}

	/**
	 * Binned items whose days are up (C2 section 7), as purgeProjects(). NOT
	 * TENANT-SCOPED (P-4*): every query names the account itself.
	 */
	private function purgeItems(): int
		{
		$log = $this->pdo->prepare(
			"INSERT INTO activity_log (account_id, actor_label, action, target_type, target_id, project_id, details, created_at)
			 VALUES (:aid, 'cleanup job', 'item.purged', 'item', :id, :pid, :details, NOW())"
		);

		$count = 0;

		foreach ($this->itemPurger->due() as $due)
			{
			$this->pdo->beginTransaction();

			try
				{
				foreach ($this->itemPurger->purgeTree($due['accountId'], $due['id']) as $r)
					{
					$log->execute([
						'aid'     => $due['accountId'],
						'id'      => $r['id'],
						'pid'     => $r['projectId'],
						'details' => json_encode(['title' => $r['title'], 'parent' => $r['parentId'], 'how' => 'days in the bin were up'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
						]);
					$count++;
					}

				$this->pdo->commit();
				}
			catch (\Throwable $e)
				{
				$this->pdo->rollBack();

				throw $e;
				}
			}

		return $count;
		}

	/**
	 * Binned discussions whose days are up (C3 section 6), each with its
	 * comments in its own transaction, one log row each. NOT TENANT-SCOPED
	 * (P-4*): every query names the account itself.
	 */
	private function purgeDiscussions(): int
		{
		$log = $this->pdo->prepare(
			"INSERT INTO activity_log (account_id, actor_label, action, target_type, target_id, project_id, details, created_at)
			 VALUES (:aid, 'cleanup job', 'discussion.purged', 'discussion', :id, :pid, :details, NOW())"
		);

		$count = 0;

		foreach ($this->commentPurger->dueDiscussions() as $due)
			{
			$this->pdo->beginTransaction();

			try
				{
				foreach ($this->commentPurger->purgeDiscussions($due['accountId'], [$due['id']]) as $r)
					{
					$log->execute([
						'aid'     => $due['accountId'],
						'id'      => $r['id'],
						'pid'     => $r['projectId'],
						'details' => json_encode(['title' => $r['title'], 'comments' => $r['comments'], 'how' => 'days in the bin were up'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
						]);
					$count++;
					}

				$this->pdo->commit();
				}
			catch (\Throwable $e)
				{
				$this->pdo->rollBack();

				throw $e;
				}
			}

		return $count;
		}

	/**
	 * Comments deleted one by one whose days are up (C3 section 7, P-3 B).
	 * One transaction for the run's batch, one log row per comment. NOT
	 * TENANT-SCOPED (P-4*): every query names the account itself.
	 */
	private function purgeComments(): int
		{
		$due = $this->commentPurger->dueComments();

		if ($due === [])
			{
			return 0;
			}

		$log = $this->pdo->prepare(
			"INSERT INTO activity_log (account_id, actor_label, action, target_type, target_id, project_id, details, created_at)
			 VALUES (:aid, 'cleanup job', 'comment.purged', 'comment', :id, :pid, :details, NOW())"
		);

		$count = 0;
		$this->pdo->beginTransaction();

		try
			{
			foreach ($due as $d)
				{
				if ($this->commentPurger->purgeComments($d['accountId'], [$d['id']]) === 1)
					{
					$log->execute([
						'aid'     => $d['accountId'],
						'id'      => $d['id'],
						'pid'     => $d['projectId'],
						'details' => json_encode(['on' => $d['kind'], 'how' => 'days in the bin were up'], JSON_UNESCAPED_SLASHES),
						]);
					$count++;
					}
				}

			$this->pdo->commit();
			}
		catch (\Throwable $e)
			{
			$this->pdo->rollBack();

			throw $e;
			}

		return $count;
		}

	/**
	 * Files deleted one by one whose days are up (C4 section 6), each in
	 * its own transaction with one log row, deleted from disk after its
	 * commit. NOT TENANT-SCOPED (P-4*): every query names the account.
	 */
	private function purgeFiles(): int
		{
		$log = $this->pdo->prepare(
			"INSERT INTO activity_log (account_id, actor_label, action, target_type, target_id, project_id, details, created_at)
			 VALUES (:aid, 'cleanup job', 'file.purged', 'file', :id, :pid, :details, NOW())"
		);

		$count = 0;

		foreach ($this->filePurger->dueFiles() as $due)
			{
			$this->pdo->beginTransaction();

			try
				{
				if ($this->filePurger->purgeFiles($due['accountId'], [$due['id']]) === 1)
					{
					$log->execute([
						'aid'     => $due['accountId'],
						'id'      => $due['id'],
						'pid'     => $due['projectId'],
						'details' => json_encode(['name' => $due['name'], 'on' => $due['kind'], 'how' => 'days in the bin were up'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
						]);
					$count++;
					}

				$this->pdo->commit();
				}
			catch (\Throwable $e)
				{
				$this->pdo->rollBack();

				throw $e;
				}

			$this->filePurger->flush();
			}

		return $count;
		}

	/**
	 * Binned folders whose days are up, each with everything in it, one
	 * transaction and one log row each (the files in it are counted in its
	 * row). A folder already removed with one above it is skipped. NOT
	 * TENANT-SCOPED (P-4*): every query names the account.
	 */
	private function purgeFolders(): int
		{
		$log = $this->pdo->prepare(
			"INSERT INTO activity_log (account_id, actor_label, action, target_type, target_id, project_id, details, created_at)
			 VALUES (:aid, 'cleanup job', 'folder.purged', 'folder', :id, :pid, :details, NOW())"
		);

		$count = 0;

		foreach ($this->filePurger->dueFolders() as $due)
			{
			$this->pdo->beginTransaction();

			try
				{
				$gone = $this->filePurger->purgeFolders($due['accountId'], [$due['id']]);

				if ($gone['folders'] !== [])
					{
					$log->execute([
						'aid'     => $due['accountId'],
						'id'      => $due['id'],
						'pid'     => $due['projectId'],
						'details' => json_encode(['name' => $due['name'], 'folders' => count($gone['folders']), 'files' => $gone['files'], 'how' => 'days in the bin were up'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
						]);
					$count++;
					}

				$this->pdo->commit();
				}
			catch (\Throwable $e)
				{
				$this->pdo->rollBack();

				throw $e;
				}

			$this->filePurger->flush();
			}

		return $count;
		}

	/** Binned module rows one run removes at most (M1 Part 10 step 19d). */
	public const MODULE_ROWS_PER_RUN = 200;

	/**
	 * Module rows whose days in their project's bin are up (M1 Part 10 step
	 * 19d, P10-Q6 A). The tables come from the database itself: every
	 * module table (m_<id>_<table>) with the bin's `deleted_at` column and a
	 * foreign key to projects (its `project` column; at most one, P10-Q10
	 * A). So a module switched off, or whose files no longer read, is purged
	 * on the day shown when its row was binned, as core's things are; a
	 * table still waiting for an Owner to update it (no bin columns) is not
	 * listed. Each row in its own transaction with its log row
	 * (module.row_purged, 'cleanup job'), named as the log last named it
	 * (#<id> when the log no longer has it). Up to MODULE_ROWS_PER_RUN a run.
	 * Its comments (with their files) and its files go first, in the same
	 * transaction (M1 Part 10b step 20c, ModuleThingPurger): their links are
	 * RESTRICT on the row.
	 *
	 * NOT TENANT-SCOPED (P-4*): every query names the account itself; a
	 * table or column name reaches SQL only after the module table pattern.
	 */
	private function purgeModuleRows(): int
		{
		// Two reads, never one that joins information_schema's tables: MariaDB answers a join by opening every table of
		// every database on the server (over 60 seconds on a server with many, 2026-12-30), and most sites have no
		// module table at all, so the second is rarely needed.
		$binned = $this->pdo->query(
			"SELECT TABLE_NAME FROM information_schema.COLUMNS
			 WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'deleted_at' AND TABLE_NAME LIKE 'm\\_%'"
		)->fetchAll(PDO::FETCH_COLUMN);

		if ($binned === [])
			{
			return 0;
			}

		$tables = array_values(array_filter($this->pdo->query(
			"SELECT TABLE_NAME AS t, COLUMN_NAME AS p FROM information_schema.KEY_COLUMN_USAGE
			 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'm\\_%'
			   AND REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'projects'
			 ORDER BY TABLE_NAME, COLUMN_NAME"
		)->fetchAll(PDO::FETCH_ASSOC), static fn (array $r): bool => in_array($r['t'], $binned, true)));

		if ($tables === [])
			{
			return 0;
			}

		$default = (int) Settings::definition('projects.bin_days')[3];
		$days    = [];

		foreach ($this->pdo->query("SELECT account_id, setting_value FROM settings WHERE setting_key = 'projects.bin_days'")
			->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$days[(int) $r['account_id']] = (int) Settings::check('projects.bin_days', (string) $r['setting_value']);
			}

		$name = $this->pdo->prepare(
			'SELECT target_name FROM activity_log WHERE account_id = :aid AND target_type = :type AND target_id = :id'
			. ' AND target_name IS NOT NULL ORDER BY id DESC LIMIT 1'
		);
		$log = $this->pdo->prepare(
			"INSERT INTO activity_log (account_id, actor_label, action, target_type, target_id, target_name, project_id, details, created_at)
			 VALUES (:aid, 'cleanup job', 'module.row_purged', :type, :id, :name, :pid, :details, NOW())"
		);

		$count = 0;
		$done  = [];

		foreach ($tables as $t)
			{
			$table   = (string) $t['t'];
			$project = (string) $t['p'];

			if (isset($done[$table]) || strlen($table) > 64 || preg_match('/\Am_[a-z][a-z0-9]{1,11}_[a-z][a-z0-9_]*\z/', $table) !== 1
				|| preg_match('/\A[a-z][a-z0-9_]*\z/', $project) !== 1)
				{
				continue;
				}

			$done[$table] = true;
			$kind         = substr($table, 2);

			foreach ($this->pdo->query("SELECT DISTINCT account_id FROM `{$table}` WHERE deleted_at IS NOT NULL ORDER BY account_id")
				->fetchAll(PDO::FETCH_COLUMN) as $aid)
				{
				$aid  = (int) $aid;
				$keep = $days[$aid] ?? $default;
				$left = self::MODULE_ROWS_PER_RUN - $count;

				if ($left <= 0)
					{
					return $count;
					}

				$due = $this->pdo->prepare(
					"SELECT id, `{$project}` AS pid FROM `{$table}` WHERE account_id = :aid AND deleted_at IS NOT NULL"
					. " AND deleted_at <= NOW() - INTERVAL {$keep} DAY ORDER BY deleted_at, id LIMIT {$left}"
				);
				$due->execute(['aid' => $aid]);

				foreach ($due->fetchAll(PDO::FETCH_ASSOC) as $r)
					{
					$id = (int) $r['id'];
					$this->pdo->beginTransaction();

					try
						{
						$this->moduleThings->purgeRows($aid, $table, [$id]);
						$gone = $this->pdo->prepare("DELETE FROM `{$table}` WHERE account_id = :aid AND id = :id AND deleted_at IS NOT NULL");
						$gone->execute(['aid' => $aid, 'id' => $id]);

						if ($gone->rowCount() === 1)
							{
							$name->execute(['aid' => $aid, 'type' => $kind, 'id' => $id]);
							$named = $name->fetchColumn();

							$log->execute([
								'aid'     => $aid,
								'type'    => $kind,
								'id'      => $id,
								'name'    => is_string($named) && $named !== '' ? $named : '#' . $id,
								'pid'     => $r['pid'] === null ? null : (int) $r['pid'],
								'details' => json_encode(['how' => 'days in the bin were up'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
								]);
							$count++;
							}

						$this->pdo->commit();
						}
					catch (\Throwable $e)
						{
						$this->pdo->rollBack();

						throw $e;
						}
					}
				}
			}

		return $count;
		}

	/**
	 * The sweep (C4 section 6). One log row per file deleted from disk
	 * (target_id 0: it had no row). Returns how many things went.
	 */
	private function sweep(int $slice): int
		{
		$out = $this->filePurger->sweep($slice);

		if ($out['disk'] !== [])
			{
			// Only for an account that still exists: a file left on disk by an account since
			// removed is still swept, but has no account to log to, and a plain INSERT would
			// break activity_log's account key and stop the job (found 2026-11-20, c6-selftest
			// on 8.1 in M2 Part 6's regressions: a throwaway account's leftover file).
			$log = $this->pdo->prepare(
				"INSERT INTO activity_log (account_id, actor_label, action, target_type, target_id, project_id, details, created_at)
				 SELECT id, 'cleanup job', 'file.swept', 'stored_file', 0, NULL, :details, NOW() FROM accounts WHERE id = :aid"
			);

			foreach ($out['disk'] as $d)
				{
				$log->execute([
					'aid'     => $d['accountId'],
					'details' => json_encode(['name' => $d['name'], 'how' => 'on disk with no record, older than a day'], JSON_UNESCAPED_SLASHES),
					]);
				}
			}

		return $out['rows'] + count($out['disk']) + $out['work'];
		}

	/**
	 * Pending versions asked about again (PendingScans, which removes an
	 * infected one with its log row). Returns how many were settled.
	 */
	private function rescan(): int
		{
		if ($this->scans === null)
			{
			return 0;
			}

		$out = $this->scans->run();

		return $out['clean'] + count($out['infected']);
		}

	/**
	 * Notification lines past their keeping (C6 section 10): any line older
	 * than a year, then read ones older than 90 days. One account at a time
	 * (idx_notifications_age leads with account_id), BATCH per delete per
	 * account; the rest next hour. Public for the self-test. NOT
	 * TENANT-SCOPED (P-4*): every query names the account itself.
	 */
	public function pruneNotifications(): int
		{
		$old  = $this->pdo->prepare(
			'DELETE FROM notifications WHERE account_id = :a AND created_at < NOW() - INTERVAL 1 YEAR LIMIT ' . self::BATCH
		);
		$read = $this->pdo->prepare(
			'DELETE FROM notifications WHERE account_id = :a AND created_at < NOW() - INTERVAL 90 DAY'
			. ' AND read_at IS NOT NULL LIMIT ' . self::BATCH
		);

		$count = 0;

		foreach ($this->accountIds() as $aid)
			{
			$old->execute(['a' => $aid]);
			$read->execute(['a' => $aid]);
			$count += $old->rowCount() + $read->rowCount();
			}

		return $count;
		}

	/**
	 * Due-reminder records no longer needed (C6 section 10): items done more
	 * than 30 days ago, and records whose due date is more than 30 days
	 * past. due_value is "YYYY-MM-DD" or a UTC "YYYY-MM-DD HH:MM:SS"; both
	 * compare as text against a date. Public for the self-test. NOT
	 * TENANT-SCOPED (P-4*): every query names the account itself.
	 */
	public function pruneDueNotices(): int
		{
		$past = $this->pdo->prepare(
			"DELETE FROM item_due_notices WHERE account_id = :a"
			. " AND due_value < DATE_FORMAT(NOW() - INTERVAL 30 DAY, '%Y-%m-%d') LIMIT " . self::BATCH
		);
		$done = $this->pdo->prepare(
			'DELETE FROM item_due_notices WHERE account_id = :a AND item_id IN'
			. ' (SELECT i.id FROM items i WHERE i.account_id = :a2 AND i.completed_at < NOW() - INTERVAL 30 DAY)'
			. ' LIMIT ' . self::BATCH
		);

		$count = 0;

		foreach ($this->accountIds() as $aid)
			{
			$past->execute(['a' => $aid]);
			$done->execute(['a' => $aid, 'a2' => $aid]);
			$count += $past->rowCount() + $done->rowCount();
			}

		return $count;
		}

	/** @return list<int> */
	private function accountIds(): array
		{
		return array_map('intval', $this->pdo->query('SELECT id FROM accounts ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
		}

	/**
	 * NOT TENANT-SCOPED (P-4*): age-based delete across every account.
	 *
	 * @param array<string,int> $params
	 */
	private function delete(string $sql, array $params = []): int
		{
		$stmt = $this->pdo->prepare($sql . ' LIMIT ' . self::BATCH);
		$stmt->execute($params);

		return $stmt->rowCount();
		}
	}
