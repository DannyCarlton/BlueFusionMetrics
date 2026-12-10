<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Blueprint;
use Bfm\Core\Db\Schema\Schema;

/**
 * C7: search. Design in C7-BUILDPLAN.md section 2. Replaces decision D7's
 * single search_index table with a FULLTEXT key (Q5 A); D7's rule stands:
 * these tables are a copy, never the record, and can be emptied and
 * rebuilt from the source tables at any time.
 *
 *   search_docs    one row per searchable piece of text: a project, an
 *                  item, a discussion with its opening post, a comment, a
 *                  file or folder name. group_kind/group_id is the thing a
 *                  result is shown as (a comment's item, discussion or
 *                  file; anything else itself, Q9 A). needs is what a
 *                  reader must hold in the project besides project.view
 *                  ("comment.view,item.view"), sorted, so search can
 *                  check every kind with a few project lists (section 7).
 *                  words_hash is SHA-256 of the rules number, title and
 *                  text: a refresh that changes neither leaves the words
 *                  alone (a move changes only project_id).
 *   search_words   one row per different word per piece and field. word
 *                  is VARBINARY: folded by SearchWords, compared byte for
 *                  byte (Q5 A, Q7 A). The key leads with account and word,
 *                  so "words starting with photo in this account" is one
 *                  range read and never touches another account's rows.
 *   search_state   per account: where the search sweep has read the log
 *                  to, which word rules built the list, and where a
 *                  rebuild has got to (Part 2). No row: the account has
 *                  never been built.
 *
 * Every key here CASCADEs (unlike the source tables, which RESTRICT): a
 * row in these tables means nothing without its account, project or
 * piece, and a purge must never be held back by its own copy.
 *
 * search_words does not use tenant(): tenant() adds an index on
 * account_id alone, which the primary key already leads with; on a table
 * of a million rows that index is pure cost. The column and its key to
 * accounts are written out instead.
 *
 * Nothing is filled here. The search sweep (Part 2) builds every account
 * that has no search_state row, in the background.
 *
 * Re-run after a failure (MySQL DDL cannot be rolled back): the tables
 * are dropped and made again. They are a copy, so nothing is lost.
 */
return new class
	{
	/** Children first (the order they are dropped in). */
	private const TABLES = ['search_words', 'search_docs', 'search_state'];

	public function up(Schema $schema): void
		{
		foreach (self::TABLES as $table)
			{
			$schema->drop($table);
			}

		$schema->create('search_docs', function (Blueprint $t): void
			{
			$t->id();
			$t->bigint('account_id');
			$t->string('kind', 40);
			$t->bigint('thing_id');
			$t->string('group_kind', 40);
			$t->bigint('group_id');
			$t->bigint('project_id');
			$t->string('needs', 200);
			$t->bigint('author_id', nullable: true);
			$t->string('title', 250);
			$t->text('body', nullable: false, size: 'TEXT');
			$t->bool('done');
			$t->bool('in_bin');
			$t->datetime('changed_at', nullable: false);
			$t->int('rules');
			$t->binary('words_hash', 32);

			$t->unique(['account_id', 'kind', 'thing_id'], 'uq_search_docs_thing');
			$t->index(['account_id', 'group_kind', 'group_id'], 'idx_search_docs_group');
			$t->index(['account_id', 'project_id', 'kind'], 'idx_search_docs_project');
			$t->index(['account_id', 'rules'], 'idx_search_docs_rules');
			$t->index(['project_id']);

			$t->foreign('account_id', 'accounts', onDelete: 'CASCADE', name: 'fk_search_docs_account');
			$t->foreign('project_id', 'projects', onDelete: 'CASCADE');
			});

		$schema->create('search_words', function (Blueprint $t): void
			{
			$t->bigint('account_id');
			$t->varbinary('word', 160);
			$t->bigint('doc_id');
			$t->bool('in_title');
			$t->tinyint('uses');

			$t->primary(['account_id', 'word', 'doc_id', 'in_title']);
			$t->index(['doc_id']);

			$t->foreign('account_id', 'accounts', onDelete: 'CASCADE', name: 'fk_search_words_account');
			$t->foreign('doc_id', 'search_docs', onDelete: 'CASCADE');
			});

		$schema->create('search_state', function (Blueprint $t): void
			{
			$t->bigint('account_id');
			$t->bigint('last_log_id');
			$t->int('rules');
			$t->enum('building', ['no', 'yes'], 'yes');
			$t->string('build_kind', 40, nullable: true);
			$t->bigint('build_after_id', nullable: true);
			$t->datetime('updated_at', nullable: false);

			$t->primary(['account_id']);
			$t->foreign('account_id', 'accounts', onDelete: 'CASCADE');
			});
		}

	/** The tables are a copy; dropping them loses nothing. */
	public function down(Schema $schema): void
		{
		foreach (self::TABLES as $table)
			{
			$schema->drop($table);
			}
		}
	};
