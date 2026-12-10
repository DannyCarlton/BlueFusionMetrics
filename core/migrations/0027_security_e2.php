<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Schema;

/**
 * E2 Part 6d (2026-12-08), from the second security reviewers' findings:
 *
 *   sessions  + passkey_id  BIGINT UNSIGNED NULL, index (account_id, passkey_id)
 *             The passkey a login was made with (finding 16, Danny's A):
 *             removing that passkey ends those logins. NULL for a password
 *             login, and for every login made before this migration. No
 *             foreign key: the row of a removed passkey goes, and the
 *             logins it made are ended by the same change.
 *
 *   passkeys  credential_id  utf8mb4_bin (the account's charset, binary)
 *             Credential ids are base64url, where case matters (finding 17):
 *             under the table's _ci collation a second id differing only in
 *             case was refused as already registered, and a lookup could
 *             find the wrong row. As 0011 did for tags.name_key. The unique
 *             key stays; rows that differ only in case cannot exist yet
 *             (the old collation refused them).
 *
 *   project_users  via  + 'lift'
 *             A member row made only so a Limit could be lifted on a
 *             sub-project the person inherited (finding 20, Danny's A).
 *             Removing them from the project above also removes such a row;
 *             a row added on purpose ('added', 'admin_join') stays.
 *
 * Re-run after a failure (MySQL DDL cannot be rolled back): each change is
 * made only when it is missing.
 */
return new class
	{
	public function up(Schema $schema): void
		{
		$pdo = $schema->pdo();

		if (!$this->columnExists($pdo, 'sessions', 'passkey_id'))
			{
			$schema->statement('ALTER TABLE `sessions` ADD COLUMN `passkey_id` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `login_method`');
			}

		if (!$this->indexExists($pdo, 'sessions', 'idx_sessions_passkey'))
			{
			$schema->statement('ALTER TABLE `sessions` ADD INDEX `idx_sessions_passkey` (`account_id`, `passkey_id`)');
			}

		$charset = $schema->platform()->charset();

		if (!str_ends_with($this->collation($pdo, 'passkeys', 'credential_id'), '_bin'))
			{
			$schema->statement(
				"ALTER TABLE `passkeys` MODIFY `credential_id` VARCHAR(255) CHARACTER SET {$charset} COLLATE {$charset}_bin NOT NULL"
			);
			}

		if (!str_contains($this->columnType($pdo, 'project_users', 'via'), "'lift'"))
			{
			$schema->statement(
				"ALTER TABLE `project_users` MODIFY `via` ENUM('added','admin_join','lift') NOT NULL DEFAULT 'added'"
			);
			}
		}

	public function down(Schema $schema): void
		{
		$pdo = $schema->pdo();

		if (str_contains($this->columnType($pdo, 'project_users', 'via'), "'lift'"))
			{
			$schema->statement("UPDATE `project_users` SET `via` = 'added' WHERE `via` = 'lift'");
			$schema->statement(
				"ALTER TABLE `project_users` MODIFY `via` ENUM('added','admin_join') NOT NULL DEFAULT 'added'"
			);
			}

		if (str_ends_with($this->collation($pdo, 'passkeys', 'credential_id'), '_bin'))
			{
			$schema->statement('ALTER TABLE `passkeys` MODIFY `credential_id` VARCHAR(255) NOT NULL');
			}

		if ($this->indexExists($pdo, 'sessions', 'idx_sessions_passkey'))
			{
			$schema->statement('ALTER TABLE `sessions` DROP INDEX `idx_sessions_passkey`');
			}

		if ($this->columnExists($pdo, 'sessions', 'passkey_id'))
			{
			$schema->statement('ALTER TABLE `sessions` DROP COLUMN `passkey_id`');
			}
		}

	private function columnExists(\PDO $pdo, string $table, string $column): bool
		{
		return $this->columnType($pdo, $table, $column) !== '';
		}

	private function columnType(\PDO $pdo, string $table, string $column): string
		{
		$stmt = $pdo->prepare(
			'SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
		);
		$stmt->execute(['t' => $table, 'c' => $column]);
		$type = $stmt->fetchColumn();

		return $type === false ? '' : (string) $type;
		}

	private function collation(\PDO $pdo, string $table, string $column): string
		{
		$stmt = $pdo->prepare(
			'SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
		);
		$stmt->execute(['t' => $table, 'c' => $column]);
		$name = $stmt->fetchColumn();

		return $name === false || $name === null ? '' : (string) $name;
		}

	private function indexExists(\PDO $pdo, string $table, string $index): bool
		{
		$stmt = $pdo->prepare(
			'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :i'
		);
		$stmt->execute(['t' => $table, 'i' => $index]);

		return (int) $stmt->fetchColumn() > 0;
		}
	};
