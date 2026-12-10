<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Blueprint;
use Bfm\Core\Db\Schema\Schema;

/**
 * M2 Part 6 step 6c (P6-Q4 A and the "Done either way" of
 * M2-P6-QUESTIONS-PROPOSED.md): core's record of each question import, so
 * the same file brought into the same quiz again asks first and names what
 * was taken last time.
 *
 *   question_imports  one row per confirmed import:
 *                       module_id       the module (modules, RESTRICT: a
 *                                       removal marks a module removed and
 *                                       never deletes its row)
 *                       quiz_id         the quiz row's number in the module's
 *                                       quiz table (no key: a module table)
 *                       file_sha256     the uploaded file's SHA-256, in hex
 *                       file_name       its cleaned name, as the review showed
 *                       user_id         who imported (users, SET NULL: the
 *                                       record outlives the person)
 *                       imported_at     when (UTC)
 *                       question_count, choice_count, refused_count,
 *                       skipped_count   what came in and what did not
 *                       categories      the categories taken, as a JSON list
 *                                       of names ('' for "no category");
 *                                       [] for a file without any
 *                     Looked up by account, module, quiz and hash. Written in
 *                     the same step as the questions, so a failed import
 *                     leaves none.
 *
 * Re-run after a failure (MySQL DDL cannot be rolled back): an empty table
 * is dropped and made again; one holding rows stops the run.
 */
return new class
	{
	public function up(Schema $schema): void
		{
		$n = $this->rowsIn($schema->pdo(), 'question_imports');

		if ($n > 0)
			{
			throw new \RuntimeException("Table question_imports already exists and holds {$n} row(s); migration 0023 will not replace it.");
			}

		$schema->drop('question_imports');

		$schema->create('question_imports', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->string('module_id', 12);
			$t->bigint('quiz_id');
			$t->string('file_sha256', 64);
			$t->string('file_name', 255);
			$t->bigint('user_id', nullable: true);
			$t->datetime('imported_at', nullable: false);
			$t->int('question_count');
			$t->int('choice_count');
			$t->int('refused_count');
			$t->int('skipped_count');
			$t->text('categories', nullable: false, size: 'TEXT');

			$t->index(['account_id', 'module_id', 'quiz_id', 'file_sha256'], 'idx_question_imports_file');
			$t->index(['module_id']);
			$t->index(['user_id']);

			$t->foreign('module_id', 'modules', onDelete: 'RESTRICT');
			$t->foreign('user_id', 'users', onDelete: 'SET NULL');
			});
		}

	/** Back to 0022's shape. Only the "imported before" question is lost. */
	public function down(Schema $schema): void
		{
		$schema->drop('question_imports');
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
