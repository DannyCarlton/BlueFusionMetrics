<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Blueprint;
use Bfm\Core\Db\Schema\Schema;

/**
 * M1: modules on the site. Design in M1-BUILDPLAN.md section 5, as changed
 * by M1-P5-QUESTIONS-PROPOSED.md (P5-Q1 to P5-Q7 all A).
 *
 *   modules          one row per module folder the site knows, site-wide
 *                    (not per account):
 *                      id           the folder's name and module.json's id,
 *                                   2-12 lower letters and digits (checked
 *                                   by the reader before any row is written)
 *                      version      the version of the files in modules/{id}
 *                      state        what the Modules page shows; worked out
 *                                   by ModuleRegistry from the files, the
 *                                   tables and the faults, kept here so a
 *                                   page load does not re-check every sheet.
 *                                   "Missing a module it needs" depends on
 *                                   other modules and is not stored.
 *                      faults       the faults in plain words, or NULL
 *                      fingerprint  SHA-256 of the folder's file names, sizes
 *                                   and times when last checked (P5 note 8):
 *                                   a folder is checked again only when this
 *                                   changes
 *                      tables_at    when its tables were last made or updated
 *                      uploaded_at  when the site last wrote the folder (the
 *                                   upload's confirm); NULL: copied by FTP.
 *                                   Removal deletes only a folder the site
 *                                   wrote (section 15)
 *   account_modules  On/Off per account (Q3 A). A module is on for an account
 *                    when its row has on_at set and off_at NULL: On sets
 *                    on_at and clears off_at; Off sets off_at. No row: never
 *                    turned on.
 *   module_cursors   per account and module, the last activity log entry its
 *                    {on} reactions have read (section 11). Keyed to
 *                    account_modules, so no cursor outlives its account row.
 *                    No key to activity_log: the log is pruned (C5), and a
 *                    cursor pointing at a pruned entry is still a position.
 *   projects         + kind  a project kind registered by a module, or NULL
 *                    for a plain project (Q7 A; section 13). Never a class.
 *                    (account_id, kind) for lists filtered by kind.
 *
 * Module tables themselves are m_{id}_{table} (P5-Q1 A), made by the host
 * from each module's install.cbs (P-2 A) and recorded in `migrations` under
 * the module's id. Blueprint refuses a core table whose name starts m_.
 *
 * module_id columns use the table collation. The reader allows only lower
 * ASCII letters and digits, where every collation Platform picks compares
 * as binary would.
 *
 * Keys: account_modules -> modules RESTRICT (removal marks a module removed,
 * it never deletes the row, so a delete reaching here is a fault);
 * module_cursors -> account_modules CASCADE (a cursor means nothing alone).
 *
 * Re-run after a failure (MySQL DDL cannot be rolled back): a new table left
 * empty is dropped and made again; one holding rows stops the run; the
 * projects column and key are added only when missing.
 */
return new class
	{
	/** New tables, children first (the order they are dropped in). */
	private const TABLES = ['module_cursors', 'account_modules', 'modules'];

	public function up(Schema $schema): void
		{
		$pdo = $schema->pdo();

		// ------------------------------------------- re-run after a failure
		foreach (self::TABLES as $table)
			{
			$n = $this->rowsIn($pdo, $table);

			if ($n > 0)
				{
				throw new \RuntimeException("Table {$table} already exists and holds {$n} row(s); migration 0016 will not replace it.");
				}
			}

		foreach (self::TABLES as $table)
			{
			$schema->drop($table);
			}

		// -------------------------------------------------------- modules
		$schema->create('modules', function (Blueprint $t): void
			{
			$t->isGlobal();
			$t->string('id', 12);
			$t->string('version', 20);
			$t->enum('state', ['needs_tables', 'needs_update', 'ready', 'faulty', 'removed']);
			$t->text('faults', nullable: true, size: 'TEXT');
			$t->binary('fingerprint', 32, nullable: true);
			$t->datetime('tables_at');
			$t->datetime('uploaded_at');
			$t->timestamps();

			$t->primary(['id']);
			});

		// ------------------------------------------------ account_modules
		$schema->create('account_modules', function (Blueprint $t): void
			{
			$t->tenant();
			$t->string('module_id', 12);
			$t->datetime('on_at');
			$t->datetime('off_at');

			$t->primary(['account_id', 'module_id']);
			$t->index(['module_id']);

			$t->foreign('module_id', 'modules', onDelete: 'RESTRICT');
			});

		// ------------------------------------------------- module_cursors
		$schema->create('module_cursors', function (Blueprint $t): void
			{
			$t->tenant();
			$t->string('module_id', 12);
			$t->bigint('last_log_id');

			$t->primary(['account_id', 'module_id']);

			$t->foreignMany(['account_id', 'module_id'], 'account_modules', ['account_id', 'module_id'], 'CASCADE', 'fk_module_cursors_account_module');
			});

		// ------------------------------------------------- projects.kind
		if (!$this->columnExists($pdo, 'projects', 'kind'))
			{
			$schema->statement('ALTER TABLE `projects` ADD COLUMN `kind` VARCHAR(40) NULL AFTER `parent_id`');
			}

		if (!$this->keyExists($pdo, 'projects', 'idx_projects_account_id_kind'))
			{
			$schema->statement('ALTER TABLE `projects` ADD KEY `idx_projects_account_id_kind` (`account_id`, `kind`)');
			}
		}

	/**
	 * Back to 0015's shape. Refuses while any module has tables (their
	 * migrations would be left recorded against tables nobody tracks), while
	 * any account has a module row, or while any project has a kind: each
	 * would be lost. Every refusal is checked before anything changes.
	 */
	public function down(Schema $schema): void
		{
		$pdo = $schema->pdo();

		$n = (int) $pdo->query("SELECT COUNT(DISTINCT `module_id`) FROM `migrations` WHERE `module_id` <> 'core'")->fetchColumn();

		if ($n > 0)
			{
			throw new \RuntimeException("{$n} module(s) have tables; rolling back 0016 would lose track of them. Remove the modules first.");
			}

		foreach (['account_modules', 'module_cursors'] as $table)
			{
			$n = $this->rowsIn($pdo, $table);

			if ($n > 0)
				{
				throw new \RuntimeException("{$table} holds {$n} row(s); rolling back 0016 would lose them.");
				}
			}

		if ($this->columnExists($pdo, 'projects', 'kind'))
			{
			$n = (int) $pdo->query('SELECT COUNT(*) FROM `projects` WHERE `kind` IS NOT NULL')->fetchColumn();

			if ($n > 0)
				{
				throw new \RuntimeException("{$n} project(s) have a kind; rolling back 0016 would lose it.");
				}
			}

		foreach (self::TABLES as $table)
			{
			$schema->drop($table);
			}

		if ($this->keyExists($pdo, 'projects', 'idx_projects_account_id_kind'))
			{
			$schema->statement('ALTER TABLE `projects` DROP KEY `idx_projects_account_id_kind`');
			}

		if ($this->columnExists($pdo, 'projects', 'kind'))
			{
			$schema->statement('ALTER TABLE `projects` DROP COLUMN `kind`');
			}
		}

	/** Rows in $table; 0 when the table does not exist. */
	private function rowsIn(\PDO $pdo, string $table): int
		{
		$exists = $pdo->prepare(
			'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t'
		);
		$exists->execute(['t' => $table]);

		if ((int) $exists->fetchColumn() === 0)
			{
			return 0;
			}

		return (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
		}

	private function columnExists(\PDO $pdo, string $table, string $column): bool
		{
		$stmt = $pdo->prepare(
			'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
		);
		$stmt->execute(['t' => $table, 'c' => $column]);

		return (int) $stmt->fetchColumn() > 0;
		}

	private function keyExists(\PDO $pdo, string $table, string $key): bool
		{
		$stmt = $pdo->prepare(
			'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :k'
		);
		$stmt->execute(['t' => $table, 'k' => $key]);

		return (int) $stmt->fetchColumn() > 0;
		}
	};
