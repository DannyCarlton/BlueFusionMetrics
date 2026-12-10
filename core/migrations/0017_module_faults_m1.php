<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Schema;

/**
 * M1 Part 6 step 15 (P6-Q4 A): faults while drawing, counted on the
 * module's row until an Owner clears them or accepts the module again.
 *
 *   modules  + draw_faults        how many since the last clear (a count,
 *                                 never more than INT UNSIGNED holds)
 *            + draw_fault_text    the latest fault, in plain words
 *            + draw_fault_first   when the first since the last clear
 *                                 happened (UTC)
 *            + draw_fault_latest  when the latest happened (UTC)
 *
 * Written by ModuleFaults at most once a request per module; cleared by
 * ModuleAdminService (Clear, Accept, an update). The site's own error log
 * keeps every fault as well.
 *
 * Re-run after a failure (MySQL DDL cannot be rolled back): each column is
 * added only when missing.
 */
return new class
	{
	/** @var array<string,string> column => its definition, in order */
	private const COLUMNS = [
		'draw_faults'       => 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER `faults`',
		'draw_fault_text'   => 'TEXT NULL AFTER `draw_faults`',
		'draw_fault_first'  => 'DATETIME NULL AFTER `draw_fault_text`',
		'draw_fault_latest' => 'DATETIME NULL AFTER `draw_fault_first`',
		];

	public function up(Schema $schema): void
		{
		$pdo = $schema->pdo();

		foreach (self::COLUMNS as $column => $definition)
			{
			if (!$this->columnExists($pdo, 'modules', $column))
				{
				$schema->statement('ALTER TABLE `modules` ADD COLUMN `' . $column . '` ' . $definition);
				}
			}
		}

	/** Back to 0016's shape. The counts are only a reminder; the error log keeps every fault. */
	public function down(Schema $schema): void
		{
		$pdo = $schema->pdo();

		foreach (array_reverse(array_keys(self::COLUMNS)) as $column)
			{
			if ($this->columnExists($pdo, 'modules', $column))
				{
				$schema->statement('ALTER TABLE `modules` DROP COLUMN `' . $column . '`');
				}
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
