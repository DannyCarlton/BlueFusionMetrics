<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Schema;

/**
 * M1 Part 17 step 27c (P17-Q2 A, Q7 A): "Delete its data" on the account's
 * module row. P17-Q2 A named this "migration 0021"; step 27b used 0021 for
 * the download receipt, so it is 0022.
 *
 *   account_modules  + feed_from_log_id  the newest activity_log entry of the
 *                                        account when its data was deleted:
 *                                        the module's feed lines up to it stay
 *                                        out of every feed when the module is
 *                                        switched on again (FeedService); the
 *                                        Site log still lists them. NULL: never
 *                                        deleted. No key to activity_log: the
 *                                        log is pruned, and a number past a
 *                                        pruned entry is still a position
 *                   + deleting_at        set while a delete is under way; a
 *                                        delete cut off part way leaves it set,
 *                                        so the module cannot be switched on
 *                                        and the Modules page offers "Finish
 *                                        deleting" (P17-Q7 A). NULL otherwise
 *                   + deleting_by_id     who started it (users SET NULL)
 *                   + delete_progress    how far it got, as JSON: rows removed
 *                                        per table, comments and files, search
 *                                        entries, log lines blanked and where
 *                                        that reached; the last delete's
 *                                        Site-log line carries the totals
 *
 * Re-run after a failure (MySQL DDL cannot be rolled back): each column and
 * the key are added only when missing.
 */
return new class
	{
	private const COLUMNS = [
		'feed_from_log_id' => 'BIGINT UNSIGNED NULL',
		'deleting_at'      => 'DATETIME NULL',
		'deleting_by_id'   => 'BIGINT UNSIGNED NULL',
		'delete_progress'  => 'TEXT NULL',
		];

	private const KEY = 'fk_account_modules_deleting_by';

	public function up(Schema $schema): void
		{
		$pdo = $schema->pdo();

		foreach (self::COLUMNS as $column => $sql)
			{
			if (!$this->columnExists($pdo, $column))
				{
				$schema->statement('ALTER TABLE `account_modules` ADD COLUMN `' . $column . '` ' . $sql);
				}
			}

		if (!$this->keyExists($pdo))
			{
			$schema->statement('ALTER TABLE `account_modules` ADD CONSTRAINT `' . self::KEY . '` FOREIGN KEY (`deleting_by_id`)'
				. ' REFERENCES `users` (`id`) ON DELETE SET NULL');
			}
		}

	/**
	 * Back to 0021's shape. Refused while a delete is under way or any account
	 * has had a module's data deleted: switching it on again would bring back
	 * feed lines about rows that are gone.
	 */
	public function down(Schema $schema): void
		{
		$pdo = $schema->pdo();

		if ($this->columnExists($pdo, 'feed_from_log_id'))
			{
			$n = (int) $pdo->query('SELECT COUNT(*) FROM `account_modules` WHERE `feed_from_log_id` IS NOT NULL OR `deleting_at` IS NOT NULL')
				->fetchColumn();

			if ($n > 0)
				{
				throw new \RuntimeException("{$n} account module row(s) record a deleted module's data; rolling back 0022 would lose it.");
				}
			}

		if ($this->keyExists($pdo))
			{
			$schema->statement('ALTER TABLE `account_modules` DROP FOREIGN KEY `' . self::KEY . '`');
			}

		foreach (array_reverse(array_keys(self::COLUMNS)) as $column)
			{
			if ($this->columnExists($pdo, $column))
				{
				$schema->statement('ALTER TABLE `account_modules` DROP COLUMN `' . $column . '`');
				}
			}
		}

	private function columnExists(\PDO $pdo, string $column): bool
		{
		$s = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
			. " AND TABLE_NAME = 'account_modules' AND COLUMN_NAME = :c");
		$s->execute(['c' => $column]);

		return (int) $s->fetchColumn() > 0;
		}

	private function keyExists(\PDO $pdo): bool
		{
		$s = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE()'
			. " AND TABLE_NAME = 'account_modules' AND CONSTRAINT_NAME = :k");
		$s->execute(['k' => self::KEY]);

		return (int) $s->fetchColumn() > 0;
		}
	};
