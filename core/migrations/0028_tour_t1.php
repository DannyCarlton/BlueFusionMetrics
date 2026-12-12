<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Schema;

/**
 * T1 (the beginner's tour; T1-QUESTIONS-PROPOSED.md, Q10 C, Q13 A, and
 * Danny 12-12 12:24: "There needs to be an obvious notice of the available
 * tutorial", box until dismissed, built ahead of the tour itself):
 *
 *   users  + tour_closed_at  DATETIME NULL
 *                  NULL: the Projects page shows the box offering the tour
 *                  (every person already there, and every new one). Set
 *                  when the person clicks No thanks, or finishes the tour
 *                  (Part 4); the box is then gone for good, on any device.
 *
 * A display choice only: nothing decides what anyone may do by it, and it is
 * never shown to anyone else.
 *
 * Re-run after a failure (MySQL DDL cannot be rolled back): the column is
 * added only when missing.
 */
return new class
	{
	public function up(Schema $schema): void
		{
		if (!$this->columnExists($schema->pdo(), 'users', 'tour_closed_at'))
			{
			$schema->statement('ALTER TABLE `users` ADD COLUMN `tour_closed_at` DATETIME NULL DEFAULT NULL');
			}
		}

	public function down(Schema $schema): void
		{
		if ($this->columnExists($schema->pdo(), 'users', 'tour_closed_at'))
			{
			$schema->statement('ALTER TABLE `users` DROP COLUMN `tour_closed_at`');
			}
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
