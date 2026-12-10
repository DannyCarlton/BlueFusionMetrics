<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Schema;

/**
 * M3 Part 3 step 3d (M3-Q4 A, Danny 2026-11-26): each person's Light, Dark or
 * Same as my device.
 *
 *   users  + look  ENUM('light','dark') NULL
 *                  NULL = Same as my device (the default, and every person
 *                  already there): the page carries no data-bs-theme and
 *                  tokens.css follows the device's prefers-color-scheme.
 *                  'light' or 'dark': layout.tpl prints data-bs-theme with
 *                  it, which tokens.css's blocks and Bootstrap 5.3 both read.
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
		if (!$this->columnExists($schema->pdo(), 'users', 'look'))
			{
			$schema->statement("ALTER TABLE `users` ADD COLUMN `look` ENUM('light','dark') NULL DEFAULT NULL");
			}
		}

	public function down(Schema $schema): void
		{
		if ($this->columnExists($schema->pdo(), 'users', 'look'))
			{
			$schema->statement('ALTER TABLE `users` DROP COLUMN `look`');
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
