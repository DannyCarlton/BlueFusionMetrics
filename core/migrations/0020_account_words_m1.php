<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Blueprint;
use Bfm\Core\Db\Schema\Schema;

/**
 * M1 Part 14 step 24b (P14-Q7 A): the words an account puts in place of
 * core's, and in place of a module kind's (P14-Q6 A, filled by step 24c).
 *
 *   account_words  one row per word the account has changed:
 *                    kind      '' for the account's own word (every page
 *                              not about a project of a kind, and every
 *                              project of a kind the account gave no word
 *                              for); else a project kind, as projects.kind
 *                              holds it (VARCHAR(40), migration 0016).
 *                              '' and not NULL: a primary key column cannot
 *                              be NULL, and a UNIQUE key would let any
 *                              number of NULL rows through
 *                    word_key  one of P14-Q1 A's seven (`key` is a reserved
 *                              word). An ENUM, so a typo in code cannot
 *                              store a word nothing reads
 *                    singular  and plural, as a heading writes them
 *                              (P14-Q2 A), 1 to 50 characters each; both
 *                              always set: a word left empty on the Words
 *                              tab is a row deleted, never an empty one
 *                    updated_by_id  who last saved it (users, SET NULL)
 *
 * Read once a request for the whole account, every kind at once (Words).
 * No row: core's word, or the module's for a kind. "Delete its data" (Part
 * 17) deletes a module's kinds' rows; nothing here cascades from modules,
 * since a kind is not a row of any table.
 *
 * Re-run after a failure (MySQL DDL cannot be rolled back): an empty table
 * is dropped and made again; one holding rows stops the run.
 */
return new class
	{
	public const KEYS = ['project', 'item', 'member', 'discussion', 'file', 'folder', 'comment'];

	public function up(Schema $schema): void
		{
		$n = $this->rowsIn($schema->pdo(), 'account_words');

		if ($n > 0)
			{
			throw new \RuntimeException("Table account_words already exists and holds {$n} row(s); migration 0020 will not replace it.");
			}

		$schema->drop('account_words');

		$schema->create('account_words', function (Blueprint $t): void
			{
			$t->tenant();
			$t->string('kind', 40, default: '');
			$t->enum('word_key', self::KEYS);
			$t->string('singular', 50);
			$t->string('plural', 50);
			$t->bigint('updated_by_id', nullable: true);
			$t->timestamps();

			$t->primary(['account_id', 'kind', 'word_key']);
			$t->index(['updated_by_id']);

			$t->foreign('updated_by_id', 'users', onDelete: 'SET NULL');
			});
		}

	/** Back to 0019's shape. Refuses while any account has a word: it would be lost. */
	public function down(Schema $schema): void
		{
		$n = $this->rowsIn($schema->pdo(), 'account_words');

		if ($n > 0)
			{
			throw new \RuntimeException("account_words holds {$n} word(s); rolling back 0020 would lose them.");
			}

		$schema->drop('account_words');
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
