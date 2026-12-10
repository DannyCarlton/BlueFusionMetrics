<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Blueprint;
use Bfm\Core\Db\Schema\Schema;

/**
 * C6: notifications. Design in C6-BUILDPLAN.md section 2.
 *
 *   item_follows, discussion_follows, file_follows
 *                     who is told about a thing (D4: one table per kind).
 *                     state 'stopped' is how "Stop following" sticks (Q2 A);
 *                     reason is why it started, for the "why am I told?"
 *                     line. Removing the thing for good takes its rows.
 *   project_follows   "Follow this project" (Q2 A); unfollowing deletes
 *                     the row, so there is no 'stopped'
 *   notifications     one line per person per change (unique user_id,
 *                     log_id). Copies what it needs from the log entry, so
 *                     it outlives the entry (C5's keep-setting) and the
 *                     thing. log_id is NULL for notices that come from no
 *                     log entry (due reminders, Part 3); a unique key lets
 *                     any number of NULLs through
 *   notify_prefs      only the kinds a person changed from the starting
 *                     choice in code (Q8 A)
 *   notify_cursor     where the notify job has read each account's log to
 *   item_due_notices  "Due tomorrow" and "Overdue", each once per due date
 *   users             + summary_hour (7 AM to start, Q10 A), last_summary_on
 *   user_links        + copy_notices ("Send me copies", Q5 A: off)
 *   mail_queue        + headers (the two unsubscribe headers, Part 3)
 *
 * No foreign key on notifications.log_id, project_id or thing_id: the log
 * can be pruned and things removed for good, and the line stays, under its
 * recorded name (section 6). A person's lines go with the person.
 *
 * notifications.why has one value the plan's list lacked: 'member' (told
 * because they were added to or removed from a project, Q6 A).
 *
 * The cursor starts at each account's newest log entry, so nobody is told
 * about anything that happened before C6 (section 3). An account made
 * later gets its cursor from the notify job, the same way.
 *
 * Re-run after a failure (MySQL DDL cannot be rolled back): a new table
 * left empty is dropped and made again; one holding rows stops the run;
 * columns are added only when missing; cursors already set are kept.
 */
return new class
	{
	/** New tables, children first (the order they are dropped in). */
	private const TABLES = [
		'notifications', 'notify_prefs', 'notify_cursor', 'item_due_notices',
		'project_follows', 'file_follows', 'discussion_follows', 'item_follows',
		];

	/** follow table => [thing column, thing table] */
	private const FOLLOWS = [
		'item_follows'       => ['item_id', 'items'],
		'discussion_follows' => ['discussion_id', 'discussions'],
		'file_follows'       => ['file_id', 'files'],
		];

	public function up(Schema $schema): void
		{
		$pdo = $schema->pdo();

		// ------------------------------------------- re-run after a failure
		foreach (self::TABLES as $table)
			{
			// The cursor is safe to keep: re-seeding below leaves a set one.
			if ($table === 'notify_cursor')
				{
				continue;
				}

			$n = $this->rowsIn($pdo, $table);

			if ($n > 0)
				{
				throw new \RuntimeException("Table {$table} already exists and holds {$n} row(s); migration 0012 will not replace it.");
				}
			}

		foreach (self::TABLES as $table)
			{
			if ($table !== 'notify_cursor')
				{
				$schema->drop($table);
				}
			}

		// ------------------------------------------------ follows, per kind
		foreach (self::FOLLOWS as $table => [$col, $ref])
			{
			$schema->create($table, function (Blueprint $t) use ($col, $ref): void
				{
				$t->tenant();
				$t->bigint($col);
				$t->bigint('user_id');
				$t->enum('state', ['following', 'stopped']);
				$t->enum('reason', ['added', 'assigned', 'commented', 'mentioned', 'chose']);
				$t->datetime('changed_at', nullable: false);

				$t->primary([$col, 'user_id']);
				$t->index(['account_id', 'user_id']);

				$t->foreign($col, $ref, onDelete: 'CASCADE');
				$t->foreign('user_id', 'users', onDelete: 'CASCADE');
				});
			}

		$schema->create('project_follows', function (Blueprint $t): void
			{
			$t->tenant();
			$t->bigint('project_id');
			$t->bigint('user_id');
			$t->datetime('created_at', nullable: false);

			$t->primary(['project_id', 'user_id']);
			$t->index(['account_id', 'user_id']);

			$t->foreign('project_id', 'projects', onDelete: 'CASCADE');
			$t->foreign('user_id', 'users', onDelete: 'CASCADE');
			});

		// ---------------------------------------------------- notifications
		$schema->create('notifications', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->bigint('user_id');
			$t->bigint('log_id', nullable: true);
			$t->string('action', 100);
			$t->string('kind', 50);
			$t->enum('why', ['assigned', 'mentioned', 'member', 'involved', 'following', 'project', 'for_you', 'copy']);
			$t->bigint('copy_of_user_id', nullable: true);
			$t->bigint('actor_user_id', nullable: true);
			$t->bigint('for_user_id', nullable: true);
			$t->bigint('project_id', nullable: true);
			$t->string('thing_type', 30);
			$t->bigint('thing_id', nullable: true);
			$t->bigint('comment_id', nullable: true);
			$t->string('thing_name', 250, nullable: true);
			$t->text('details', true, 'TEXT');
			$t->datetime('created_at', nullable: false);
			$t->datetime('read_at');
			$t->enum('mail_state', ['none', 'waiting', 'sent', 'skipped', 'summary', 'summarized'], 'none');
			$t->datetime('mail_due_at');

			$t->unique(['user_id', 'log_id'], 'uq_notifications_once');
			$t->index(['account_id', 'user_id', 'read_at', 'id'], 'idx_notifications_list');
			$t->index(['mail_state', 'mail_due_at'], 'idx_notifications_mail');
			$t->index(['account_id', 'created_at'], 'idx_notifications_age');
			$t->index(['account_id', 'user_id', 'thing_type', 'thing_id'], 'idx_notifications_thing');

			$t->foreign('user_id', 'users', onDelete: 'CASCADE');
			$t->foreign('copy_of_user_id', 'users', onDelete: 'CASCADE');
			});

		$schema->create('notify_prefs', function (Blueprint $t): void
			{
			$t->tenant();
			$t->bigint('user_id');
			$t->string('kind', 50);
			$t->enum('delivery', ['now', 'summary', 'off']);
			$t->datetime('updated_at', nullable: false);

			$t->primary(['user_id', 'kind']);
			$t->index(['account_id', 'user_id']);

			$t->foreign('user_id', 'users', onDelete: 'CASCADE');
			});

		if (!$this->tableExists($pdo, 'notify_cursor'))
			{
			// Not tenant(): its foreign key would hold the account back. The
			// job makes a cursor for any account it finds without one, so a
			// cursor must never stop an account (a self-test's) being deleted.
			$schema->create('notify_cursor', function (Blueprint $t): void
				{
				$t->bigint('account_id');
				$t->bigint('last_log_id');
				$t->datetime('updated_at', nullable: false);

				$t->primary(['account_id']);
				$t->foreign('account_id', 'accounts', onDelete: 'CASCADE');
				});
			}

		$schema->create('item_due_notices', function (Blueprint $t): void
			{
			$t->tenant();
			$t->bigint('item_id');
			$t->bigint('user_id');
			$t->enum('which', ['tomorrow', 'overdue']);
			// The due date it was sent for ("2026-10-20" or a UTC moment):
			// a changed date no longer matches, so the reminder goes again.
			$t->string('due_value', 40);
			$t->datetime('sent_at', nullable: false);

			$t->primary(['item_id', 'user_id', 'which']);
			$t->index(['account_id', 'sent_at']);

			$t->foreign('item_id', 'items', onDelete: 'CASCADE');
			$t->foreign('user_id', 'users', onDelete: 'CASCADE');
			});

		// ------------------------------------------- columns on old tables
		if (!$this->columnExists($pdo, 'users', 'summary_hour'))
			{
			$schema->statement('ALTER TABLE `users` ADD COLUMN `summary_hour` TINYINT UNSIGNED NOT NULL DEFAULT 7');
			}

		if (!$this->columnExists($pdo, 'users', 'last_summary_on'))
			{
			$schema->statement('ALTER TABLE `users` ADD COLUMN `last_summary_on` DATE NULL');
			}

		if (!$this->columnExists($pdo, 'user_links', 'copy_notices'))
			{
			$schema->statement('ALTER TABLE `user_links` ADD COLUMN `copy_notices` TINYINT(1) NOT NULL DEFAULT 0');
			}

		if (!$this->columnExists($pdo, 'mail_queue', 'headers'))
			{
			$schema->statement('ALTER TABLE `mail_queue` ADD COLUMN `headers` TEXT NULL');
			}

		// ------------------------------------- cursors: nobody told the past
		$schema->statement(
			'INSERT INTO `notify_cursor` (`account_id`, `last_log_id`, `updated_at`)
			 SELECT a.`id`, COALESCE((SELECT MAX(l.`id`) FROM `activity_log` l WHERE l.`account_id` = a.`id`), 0), UTC_TIMESTAMP()
			   FROM `accounts` a
			  WHERE NOT EXISTS (SELECT 1 FROM `notify_cursor` c WHERE c.`account_id` = a.`id`)'
		);
		}

	/**
	 * Back to 0011's shape. Refuses while any notification or follow exists.
	 */
	public function down(Schema $schema): void
		{
		$pdo = $schema->pdo();

		foreach (['notifications', 'project_follows', 'item_follows', 'discussion_follows', 'file_follows'] as $table)
			{
			$n = $this->rowsIn($pdo, $table);

			if ($n > 0)
				{
				throw new \RuntimeException("{$table} holds {$n} row(s); rolling back 0012 would lose them.");
				}
			}

		foreach (self::TABLES as $table)
			{
			$schema->drop($table);
			}

		foreach ([['users', 'summary_hour'], ['users', 'last_summary_on'], ['user_links', 'copy_notices'], ['mail_queue', 'headers']] as [$table, $col])
			{
			if ($this->columnExists($pdo, $table, $col))
				{
				$schema->statement("ALTER TABLE `{$table}` DROP COLUMN `{$col}`");
				}
			}
		}

	private function tableExists(\PDO $pdo, string $table): bool
		{
		$stmt = $pdo->prepare(
			'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t'
		);
		$stmt->execute(['t' => $table]);

		return (int) $stmt->fetchColumn() > 0;
		}

	/** Rows in $table; 0 when the table does not exist. */
	private function rowsIn(\PDO $pdo, string $table): int
		{
		if (!$this->tableExists($pdo, $table))
			{
			return 0;
			}

		return (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
		}

	private function columnExists(\PDO $pdo, string $table, string $column): bool
		{
		$stmt = $pdo->prepare(
			'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
		);
		$stmt->execute(['t' => $table, 'c' => $column]);

		return (int) $stmt->fetchColumn() > 0;
		}
	};
