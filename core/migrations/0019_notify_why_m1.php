<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Schema;

/**
 * M1 Part 10b step 20e (found in the browser check; P10b-Q8 A's who-words):
 * notifications.why gains `owner`, `responsible` and `see_all`, the reasons
 * a module's own kind of notification gives (NotifyRules::moduleEntry, "This
 * is yours", "You are responsible for Kid", "You can see everyone's work").
 * Without them the notify job's write is refused ("Data truncated for column
 * 'why'"), the batch rolls back, and the account's notifications stop at
 * that log entry until it is fixed.
 *
 * Kept an ENUM, core's values first in their order, so every existing row
 * keeps its value. Re-run after a failure (MySQL DDL cannot be rolled back):
 * the column changes only while it lacks one of the three.
 */
return new class
	{
	private const CORE = "'assigned','mentioned','member','involved','following','project','for_you','copy'";
	private const MODULE = ['owner', 'responsible', 'see_all'];

	public function up(Schema $schema): void
		{
		$type = $this->type($schema->pdo());

		foreach (self::MODULE as $why)
			{
			if (!str_contains($type, "'" . $why . "'"))
				{
				$schema->statement('ALTER TABLE `notifications` MODIFY `why` ENUM(' . self::CORE . ",'owner','responsible','see_all') NOT NULL");

				return;
				}
			}
		}

	/** Back to core's eight only when no row gives one of the three. */
	public function down(Schema $schema): void
		{
		$pdo = $schema->pdo();

		if (!str_contains($this->type($pdo), "'see_all'"))
			{
			return;
			}

		if ((int) $pdo->query("SELECT COUNT(*) FROM `notifications` WHERE `why` IN ('owner','responsible','see_all')")->fetchColumn() > 0)
			{
			throw new \RuntimeException('notifications holds module reasons (owner, responsible, see_all); `why` cannot go back to core\'s eight.');
			}

		$schema->statement('ALTER TABLE `notifications` MODIFY `why` ENUM(' . self::CORE . ') NOT NULL');
		}

	private function type(\PDO $pdo): string
		{
		$stmt = $pdo->prepare(
			'SELECT COLUMN_TYPE FROM information_schema.COLUMNS'
			. " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications' AND COLUMN_NAME = 'why'"
		);
		$stmt->execute();

		return (string) $stmt->fetchColumn();
		}
	};
