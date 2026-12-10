<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Blueprint;
use Bfm\Core\Db\Schema\Schema;

/**
 * C8: settings and admin. Design in C8-BUILDPLAN.md section 2.
 *
 *   users            + invited_at            set while an invitation waits;
 *                                            cleared when the person joins
 *                    + must_change_password  "choose your own password at
 *                                            first login" (Q3 A)
 *                    + details_removed_at    Remove personal details (Q10 A);
 *                                            such a person stays switched off
 *   email_tokens     purpose gains 'invite' (Q1 A, Q2 A)
 *   sessions         + idle_minutes          the idle limit in force when the
 *                                            login started, so lowering the
 *                                            setting does not end running
 *                                            logins (Q16 A). NULL for "7 days"
 *                                            logins (they keep expires_at)
 *   known_browsers   the new-browser warning (Q17 A): the SHA-256 of a
 *                    browser cookie per person, never the cookie itself
 *   resend_marks     "N an hour" limits (the regardless list's resend limit)
 *   mail_queue       + from_name             the site's name when the mail was
 *                                            queued (General tab, Q19 A), so the
 *                                            sweep sends it under that name;
 *                                            NULL: mail.from_name as before
 *
 * The login values in config.php's 'auth' block move to settings (Q16 A):
 * for every account, each value there that differs from the built-in
 * default becomes a settings row, with one setting.changed log row
 * ('migration 0015'). A value outside what the Logins tab allows is brought
 * to the nearest end of its range, and the log row says what config.php
 * had. After this, config.php's block is ignored.
 *
 * The ranges and defaults are written out here, not read from
 * Settings::DEFINITIONS: a migration must do the same thing whenever it
 * runs, whatever later code says.
 *
 * Re-run after a failure (MySQL DDL cannot be rolled back): columns are
 * added only when missing; an empty new table is made again; settings rows
 * already present are left as they are and not logged again.
 */
return new class
	{
	/**
	 * config.php 'auth' key => [setting key, kind, min, max, default]
	 * (the Logins tab's ranges, C8-BUILDPLAN.md section 3).
	 */
	private const AUTH = [
		'browser_idle_hours'     => ['auth.browser_idle_hours', 'int', 1, 72, 8],
		'fixed_days'             => ['auth.fixed_days', 'int', 1, 90, 7],
		'allow_indefinite'       => ['auth.allow_indefinite', 'bool', 0, 1, 1],
		'idle_days'              => ['auth.idle_days', 'int', 1, 90, 7],
		'lockout_attempts'       => ['auth.lockout_attempts', 'int', 3, 20, 5],
		'lockout_window_min'     => ['auth.lockout_window_min', 'int', 5, 1440, 15],
		'lockout_minutes'        => ['auth.lockout_minutes', 'int', 3, 1440, 15],
		'reset_link_minutes'     => ['auth.reset_link_minutes', 'int', 15, 1440, 60],
		'reset_requests_per_day' => ['auth.reset_requests_per_day', 'int', 1, 20, 5],
		'contact_confirm_hours'  => ['auth.contact_confirm_hours', 'int', 1, 336, 24],
		'contact_undo_days'      => ['auth.contact_undo_days', 'int', 1, 30, 7],
		];

	public function up(Schema $schema): void
		{
		$pdo = $schema->pdo();

		// ----------------------------------------------------------- users
		foreach ([
			'invited_at'           => 'ALTER TABLE `users` ADD COLUMN `invited_at` DATETIME NULL',
			'must_change_password' => 'ALTER TABLE `users` ADD COLUMN `must_change_password` TINYINT(1) NOT NULL DEFAULT 0',
			'details_removed_at'   => 'ALTER TABLE `users` ADD COLUMN `details_removed_at` DATETIME NULL',
			] as $col => $sql)
			{
			if (!$this->columnExists($pdo, 'users', $col))
				{
				$schema->statement($sql);
				}
			}

		// ---------------------------------------------------- email_tokens
		$schema->statement(
			"ALTER TABLE `email_tokens` MODIFY `purpose` ENUM('reset','contact_confirm','contact_undo','invite') NOT NULL"
		);

		// ------------------------------------------------------- mail_queue
		if (!$this->columnExists($pdo, 'mail_queue', 'from_name'))
			{
			$schema->statement('ALTER TABLE `mail_queue` ADD COLUMN `from_name` VARCHAR(100) NULL AFTER `to_name`');
			}

		// --------------------------------------------------------- sessions
		if (!$this->columnExists($pdo, 'sessions', 'idle_minutes'))
			{
			$schema->statement('ALTER TABLE `sessions` ADD COLUMN `idle_minutes` INT UNSIGNED NULL AFTER `last_seen_at`');
			}

		// Logins already running keep the limit they started under: today's
		// value from config.php, else the built-in one.
		$auth  = $this->configAuth();
		$hours = is_int($auth['browser_idle_hours'] ?? null) && $auth['browser_idle_hours'] >= 1 ? $auth['browser_idle_hours'] : 8;
		$days  = is_int($auth['idle_days'] ?? null) && $auth['idle_days'] >= 1 ? $auth['idle_days'] : 7;

		$fill = $pdo->prepare('UPDATE `sessions` SET `idle_minutes` = :m WHERE `length_kind` = :k AND `idle_minutes` IS NULL');
		$fill->execute(['m' => $hours * 60, 'k' => 'browser']);
		$fill->execute(['m' => $days * 1440, 'k' => 'idle']);

		// ------------------------------------------------------ new tables
		foreach (['known_browsers', 'resend_marks'] as $table)
			{
			$n = $this->rowsIn($pdo, $table);

			if ($n > 0)
				{
				throw new \RuntimeException("Table {$table} already exists and holds {$n} row(s); migration 0015 will not replace it.");
				}

			$schema->drop($table);
			}

		$schema->create('known_browsers', function (Blueprint $t): void
			{
			$t->tenant();
			$t->bigint('user_id');
			$t->string('browser_hash', 64);          // SHA-256 of the cookie's value, as hex
			$t->datetime('first_seen_at', nullable: false);
			$t->datetime('last_seen_at', nullable: false);

			$t->primary(['user_id', 'browser_hash']);
			$t->index(['account_id', 'last_seen_at']);  // the 90-day cleanup

			$t->foreign('user_id', 'users', onDelete: 'CASCADE');
			});

		$schema->create('resend_marks', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->bigint('user_id');
			$t->string('kind', 30);
			$t->datetime('created_at', nullable: false);

			$t->index(['account_id', 'user_id', 'kind', 'created_at']);
			$t->index(['created_at']);                  // the daily cleanup, every account

			$t->foreign('user_id', 'users', onDelete: 'CASCADE');
			});

		// ----------------------------------- config.php 'auth' into settings
		$this->copyAuth($pdo, $auth);
		}

	/**
	 * Back to 0014's shape. Refuses while an invitation waits or anyone's
	 * details have been removed: both would be lost. Settings rows copied
	 * from config.php stay (unread without this migration's code).
	 */
	public function down(Schema $schema): void
		{
		$pdo = $schema->pdo();

		if ($this->columnExists($pdo, 'users', 'invited_at'))
			{
			$n = (int) $pdo->query('SELECT COUNT(*) FROM `users` WHERE `invited_at` IS NOT NULL')->fetchColumn();

			if ($n > 0)
				{
				throw new \RuntimeException("{$n} invitation(s) are waiting; rolling back 0015 would lose them.");
				}
			}

		if ($this->columnExists($pdo, 'users', 'details_removed_at'))
			{
			$n = (int) $pdo->query('SELECT COUNT(*) FROM `users` WHERE `details_removed_at` IS NOT NULL')->fetchColumn();

			if ($n > 0)
				{
				throw new \RuntimeException("{$n} person(s) had their details removed; rolling back 0015 would let them be switched on again.");
				}
			}

		$schema->drop('resend_marks');
		$schema->drop('known_browsers');

		$pdo->exec("DELETE FROM `email_tokens` WHERE `purpose` = 'invite'");
		$schema->statement(
			"ALTER TABLE `email_tokens` MODIFY `purpose` ENUM('reset','contact_confirm','contact_undo') NOT NULL"
		);

		foreach ([['mail_queue', 'from_name'], ['sessions', 'idle_minutes'], ['users', 'invited_at'], ['users', 'must_change_password'], ['users', 'details_removed_at']] as [$table, $col])
			{
			if ($this->columnExists($pdo, $table, $col))
				{
				$schema->statement("ALTER TABLE `{$table}` DROP COLUMN `{$col}`");
				}
			}
		}

	/**
	 * Each account gets a settings row for every config.php value that
	 * differs from the built-in default, logged once. A row already there
	 * (a re-run, or someone's own setting) is left alone.
	 *
	 * @param array<string,mixed> $auth
	 */
	private function copyAuth(\PDO $pdo, array $auth): void
		{
		$wanted = [];

		foreach (self::AUTH as $cfgKey => [$key, $kind, $min, $max, $default])
			{
			if (!array_key_exists($cfgKey, $auth))
				{
				continue;
				}

			$raw = $auth[$cfgKey];

			if ($kind === 'bool')
				{
				if (!is_bool($raw))
					{
					continue;
					}

				$value = $raw ? 1 : 0;
				}
			else
				{
				if (!is_int($raw) || $raw < 1)
					{
					continue;
					}

				$value = max($min, min($max, $raw));
				}

			if ($value === $default)
				{
				continue;
				}

			$details = ['setting' => $key, 'from' => $default, 'to' => $value, 'source' => 'config.php'];

			if ($kind === 'int' && $value !== $raw)
				{
				$details['config_had'] = $raw;
				$details['note']       = "config.php had {$raw}; the Logins tab allows {$min} to {$max}.";
				}

			$wanted[$key] = [$value, $details];
			}

		if ($wanted === [])
			{
			return;
			}

		$accounts = array_map('intval', $pdo->query('SELECT `id` FROM `accounts` ORDER BY `id`')->fetchAll(\PDO::FETCH_COLUMN));

		$insert = $pdo->prepare(
			'INSERT IGNORE INTO `settings` (`account_id`, `setting_key`, `setting_value`, `updated_by_id`, `updated_at`)
			 VALUES (:a, :k, :v, NULL, NOW())'
		);
		$log = $pdo->prepare(
			"INSERT INTO `activity_log` (`account_id`, `actor_label`, `action`, `target_type`, `target_id`, `project_id`, `details`, `created_at`)
			 VALUES (:a, 'migration 0015', 'setting.changed', 'setting', NULL, NULL, :d, NOW())"
		);

		foreach ($accounts as $aid)
			{
			foreach ($wanted as $key => [$value, $details])
				{
				$insert->execute(['a' => $aid, 'k' => $key, 'v' => (string) $value]);

				if ($insert->rowCount() === 1)
					{
					$log->execute(['a' => $aid, 'd' => json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
					}
				}
			}
		}

	/**
	 * config.php's 'auth' block, or [] when there is none (or no config.php
	 * yet: the installer runs migrations before an account exists).
	 *
	 * @return array<string,mixed>
	 */
	private function configAuth(): array
		{
		$file = dirname(__DIR__, 2) . '/config/config.php';

		if (!is_file($file))
			{
			return [];
			}

		$config = (static fn (string $f): mixed => require $f)($file);
		$auth   = is_array($config) ? ($config['auth'] ?? []) : [];

		return is_array($auth) ? $auth : [];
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
