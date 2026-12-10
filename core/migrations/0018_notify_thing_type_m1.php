<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Schema;

/**
 * M1 Part 10b step 20d (P10b-Q11 A): notifications.thing_type from 30 to 40
 * characters, so a notification can record a module row's kind
 * (`<id>_<table>`, at most 40: finding 3 of M1-P10b-QUESTIONS-PROPOSED.md),
 * the same limit as every other kind column in core.
 *
 * One ALTER on the largest per-person table; it rewrites the table
 * (seconds on a small site). The column keeps its NOT NULL, the table's
 * character set and collation, and its place in idx_notifications_thing.
 *
 * Re-run after a failure (MySQL DDL cannot be rolled back): the column is
 * widened only while it is narrower than 40.
 */
return new class
	{
	public function up(Schema $schema): void
		{
		if ($this->length($schema->pdo()) < 40)
			{
			$schema->statement('ALTER TABLE `notifications` MODIFY `thing_type` VARCHAR(40) NOT NULL');
			}
		}

	/**
	 * Back to 30 only when no row holds a longer kind: a module row's
	 * notification would otherwise be cut short or refused.
	 */
	public function down(Schema $schema): void
		{
		$pdo = $schema->pdo();

		if ($this->length($pdo) <= 30)
			{
			return;
			}

		if ((int) $pdo->query('SELECT COUNT(*) FROM `notifications` WHERE CHAR_LENGTH(`thing_type`) > 30')->fetchColumn() > 0)
			{
			throw new \RuntimeException('notifications holds kinds longer than 30 characters (module rows); it cannot go back to 30.');
			}

		$schema->statement('ALTER TABLE `notifications` MODIFY `thing_type` VARCHAR(30) NOT NULL');
		}

	private function length(\PDO $pdo): int
		{
		$stmt = $pdo->prepare(
			'SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS'
			. " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications' AND COLUMN_NAME = 'thing_type'"
		);
		$stmt->execute();

		return (int) $stmt->fetchColumn();
		}
	};
