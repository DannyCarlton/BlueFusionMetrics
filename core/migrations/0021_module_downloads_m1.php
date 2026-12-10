<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Blueprint;
use Bfm\Core\Db\Schema\Schema;

/**
 * M1 Part 17 step 27b (P17-Q5 A): the receipt of a module's data download.
 * "Delete its data" (step 27c) is refused unless the Owner asking has
 * downloaded that module's data for this account, in this login, within the
 * last hour; this is where that is written down.
 *
 *   module_data_downloads  one row per account, module and login:
 *                            module_id   the module (modules, RESTRICT: a
 *                                        removal marks a module removed and
 *                                        never deletes its row)
 *                            user_id     who downloaded (users, CASCADE)
 *                            session_id  the login it was made in (sessions,
 *                                        CASCADE): logging out, or the login
 *                                        expiring and being swept, takes the
 *                                        receipt with it
 *                            made_at     when the download finished (UTC)
 *                            row_count, file_count, zip_bytes  what it
 *                                        held: the module's rows, the attached
 *                                        files, the zip's size; the delete's
 *                                        confirm page says them (ROWS is a
 *                                        reserved word in MySQL 8)
 *                          A new download in the same login replaces the
 *                          receipt. Written only once the last byte has
 *                          gone out, so a download cut off part way leaves
 *                          none.
 *
 * Re-run after a failure (MySQL DDL cannot be rolled back): an empty table
 * is dropped and made again; one holding rows stops the run.
 */
return new class
	{
	public function up(Schema $schema): void
		{
		$n = $this->rowsIn($schema->pdo(), 'module_data_downloads');

		if ($n > 0)
			{
			throw new \RuntimeException("Table module_data_downloads already exists and holds {$n} row(s); migration 0021 will not replace it.");
			}

		$schema->drop('module_data_downloads');

		$schema->create('module_data_downloads', function (Blueprint $t): void
			{
			$t->tenant();
			$t->string('module_id', 12);
			$t->bigint('user_id');
			$t->bigint('session_id');
			$t->datetime('made_at', nullable: false);
			$t->bigint('row_count');
			$t->bigint('file_count');
			$t->bigint('zip_bytes');

			$t->primary(['account_id', 'module_id', 'session_id']);
			$t->index(['module_id']);
			$t->index(['user_id']);
			$t->index(['session_id']);

			$t->foreign('module_id', 'modules', onDelete: 'RESTRICT');
			$t->foreign('user_id', 'users', onDelete: 'CASCADE');
			$t->foreign('session_id', 'sessions', onDelete: 'CASCADE');
			});
		}

	/** Back to 0020's shape. A receipt is worth nothing once its hour is up, so it may be lost. */
	public function down(Schema $schema): void
		{
		$schema->drop('module_data_downloads');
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
	};
