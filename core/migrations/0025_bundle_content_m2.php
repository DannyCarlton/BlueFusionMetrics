<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Blueprint;
use Bfm\Core\Db\Schema\Schema;

/**
 * M2 Part 9 step 9b (P9-Q3 A, M2-P9-QUESTIONS-PROPOSED.md): core's record of
 * each project a bundle's starting content made, so applying the bundle again
 * makes nothing twice.
 *
 *   bundle_content  one row per project made:
 *                     bundle_name   bundle.json's `name`
 *                     file_name     the content file inside the zip
 *                                   (content/<name>.json, without content/)
 *                     project_name  the name the file gave the project
 *                     project_id    the project made (projects, SET NULL:
 *                                   purging it from the bin keeps the row
 *                                   with no project, so its line comes back
 *                                   unticked at first)
 *                     user_id       who applied it (users, SET NULL)
 *                     made_at       when (UTC)
 *                   Looked up by account, bundle and file. Written in the
 *                   same step as the project and its rows, so a refused
 *                   project leaves none.
 *
 * Re-run after a failure (MySQL DDL cannot be rolled back): an empty table
 * is dropped and made again; one holding rows stops the run.
 */
return new class
	{
	public function up(Schema $schema): void
		{
		$n = $this->rowsIn($schema->pdo(), 'bundle_content');

		if ($n > 0)
			{
			throw new \RuntimeException("Table bundle_content already exists and holds {$n} row(s); migration 0025 will not replace it.");
			}

		$schema->drop('bundle_content');

		$schema->create('bundle_content', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->string('bundle_name', 100);
			$t->string('file_name', 80);
			$t->string('project_name', 255);
			$t->bigint('project_id', nullable: true);
			$t->bigint('user_id', nullable: true);
			$t->datetime('made_at', nullable: false);

			$t->index(['account_id', 'bundle_name', 'file_name'], 'idx_bundle_content_file');
			$t->index(['project_id']);
			$t->index(['user_id']);

			$t->foreign('project_id', 'projects', onDelete: 'SET NULL');
			$t->foreign('user_id', 'users', onDelete: 'SET NULL');
			});
		}

	/** Back to 0024's shape. Only "made before" is lost: applying a bundle again would make its projects again. */
	public function down(Schema $schema): void
		{
		$schema->drop('bundle_content');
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
