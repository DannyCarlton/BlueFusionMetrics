<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Schema;

/**
 * M2 Part 7 step 7e (P7-Q13 A, Danny 2026-11-23): project_users.state gains
 * `left`. Someone taken out of a project they joined directly keeps a row
 * there, state 'left', instead of losing it, so their name can still be shown
 * on that project's pages (|person, the Bin page, a gradebook line) and the
 * members page can list them under "Left" with "Add back".
 *
 * A 'left' row gives nothing and decides nothing: PermissionEngine passes
 * over it as if no row were there (what the deleted row meant before), so a
 * person later added to a project above still comes in as they did.
 *
 * Kept an ENUM, the old values first in their order, so every row keeps its
 * value. Re-run after a failure (MySQL DDL cannot be rolled back): the column
 * changes only while it lacks 'left'.
 */
return new class
	{
	public function up(Schema $schema): void
		{
		if (!str_contains($this->type($schema->pdo()), "'left'"))
			{
			$schema->statement("ALTER TABLE `project_users` MODIFY `state` ENUM('member','removed','left') NOT NULL DEFAULT 'member'");
			}
		}

	/** Back to two values: 'left' rows are deleted first (before 0024 nobody who left kept a row). */
	public function down(Schema $schema): void
		{
		$pdo = $schema->pdo();

		if (!str_contains($this->type($pdo), "'left'"))
			{
			return;
			}

		$pdo->exec("DELETE FROM `project_users` WHERE `state` = 'left'");
		$schema->statement("ALTER TABLE `project_users` MODIFY `state` ENUM('member','removed') NOT NULL DEFAULT 'member'");
		}

	private function type(\PDO $pdo): string
		{
		$stmt = $pdo->prepare(
			'SELECT COLUMN_TYPE FROM information_schema.COLUMNS'
			. " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'project_users' AND COLUMN_NAME = 'state'"
		);
		$stmt->execute();

		return (string) $stmt->fetchColumn();
		}
	};
