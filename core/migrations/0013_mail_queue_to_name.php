<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Schema;

/**
 * C6 close-out (Q-A A, Danny 2026-10-15): mail_queue keeps the recipient's
 * name, so mail sent by the sweep says "To: Anna <anna@...>" like mail
 * sent at once. Before this the queue kept only the address, so every
 * queued mail (notifications above all) went out to a bare address.
 *
 *   mail_queue.to_name   VARCHAR(100) NULL (Message::MAX_NAME); NULL or ''
 *                        for none. Rows queued before this stay NULL and
 *                        go out as before.
 *
 * Re-run after a failure: the column is added only when missing.
 */
return new class
	{
	public function up(Schema $schema): void
		{
		if (!$this->hasColumn($schema->pdo()))
			{
			$schema->statement('ALTER TABLE `mail_queue` ADD COLUMN `to_name` VARCHAR(100) NULL AFTER `to_address`');
			}
		}

	public function down(Schema $schema): void
		{
		if ($this->hasColumn($schema->pdo()))
			{
			$schema->statement('ALTER TABLE `mail_queue` DROP COLUMN `to_name`');
			}
		}

	private function hasColumn(\PDO $pdo): bool
		{
		$s = $pdo->prepare(
			"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mail_queue' AND COLUMN_NAME = 'to_name'"
		);
		$s->execute();

		return (int) $s->fetchColumn() > 0;
		}
	};
