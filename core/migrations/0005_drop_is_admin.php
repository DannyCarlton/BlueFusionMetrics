<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Schema;

/**
 * B3 step 5: finishes what 0004 started, now that no code reads is_admin
 * and every place that makes a user sets limit_id.
 *
 *   users.is_admin   dropped (replaced by is_owner and site roles, 0004)
 *   users.limit_id   NOT NULL: everyone has exactly one Limit (P-2a C)
 *
 * Refuses to run if any user still has no Limit: that would mean 0004's
 * conversion missed someone, and making the column NOT NULL would fail
 * half-way (MySQL DDL cannot be rolled back).
 */
return new class
	{
	public function up(Schema $schema): void
		{
		$missing = (int) $schema->pdo()->query('SELECT COUNT(*) FROM `users` WHERE `limit_id` IS NULL')->fetchColumn();

		if ($missing > 0)
			{
			throw new \RuntimeException("{$missing} user(s) have no Limit. Give each one (bin/set-role.php --limit=) and run again.");
			}

		$schema->statement(
			'ALTER TABLE `users`
			   DROP COLUMN `is_admin`,
			   MODIFY COLUMN `limit_id` BIGINT UNSIGNED NOT NULL'
		);
		}

	public function down(Schema $schema): void
		{
		$schema->statement(
			'ALTER TABLE `users`
			   MODIFY COLUMN `limit_id` BIGINT UNSIGNED NULL,
			   ADD COLUMN `is_admin` TINYINT(1) NOT NULL DEFAULT 0 AFTER `contact_verified_at`'
		);
		$schema->statement('UPDATE `users` SET `is_admin` = `is_owner`');
		}
	};
