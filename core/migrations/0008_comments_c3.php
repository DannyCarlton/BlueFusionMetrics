<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Blueprint;
use Bfm\Core\Db\Schema\Schema;
use Bfm\Core\Permissions\StartingRoles;

/**
 * C3: comments and discussions. Design in C3-BUILDPLAN.md section 2.
 *
 *   comments             one table for every comment's text, author and
 *                        dates (D4); kind says which link table holds it
 *   item_comments        link: a comment on an item
 *   discussions          titled threads per project (Q1 C); the opening
 *                        post is itself a comment (opening_comment_id)
 *   discussion_comments  link: a comment in a discussion (the opening post
 *                        included)
 *   items                + comments_closed_at / _by_id (Q9 B)
 *   item_seen            "N new": when each person last opened an item
 *   discussion_seen      the same for discussions (Q13 B)
 *   comment_mentions     who a comment mentions, by person number (Q12 B)
 *   comment_versions     earlier text of changed comments (P-1 B)
 *   role_permissions     discussion.start to the starting Lead, Contributor
 *                        and Full Limit (Q2 B, P-2 B), one log row each
 *
 * "A comment belongs to exactly one thing", enforced by the database:
 *   - comments has UNIQUE (id, kind);
 *   - each link table holds kind with a CHECK naming its own kind, and a
 *     two-column key (comment_id, kind) -> comments (id, kind);
 *   - comment_id is the link table's primary key.
 * So a comment can sit in at most one link table, once, and only in its
 * own kind's. A comment with no link row at all is the one case the
 * database cannot refuse; the service writes both in one transaction and
 * c3-selftest checks every comment has its row. Modules copy this exactly.
 *
 * Keys: everything pointing at a thing (project, item, discussion, user)
 * is RESTRICT, so a purge that misses a step fails instead of leaving an
 * orphan. CASCADE only where the row means nothing alone: a link row,
 * mention or version goes with its comment; a seen row with its thing.
 *
 * Needs a server that enforces CHECK (Platform::checkProblem()); refuses
 * to run otherwise, before changing anything.
 *
 * Re-run after a failure (MySQL DDL cannot be rolled back): a new table
 * left empty is dropped and made again; one holding rows stops the run;
 * the items columns are added only when missing; the grant finds nothing
 * to do a second time.
 */
return new class
	{
	/** New tables, children first (the order they are dropped in). */
	private const TABLES = [
		'comment_versions', 'comment_mentions', 'discussion_seen', 'item_seen',
		'discussion_comments', 'item_comments', 'discussions', 'comments',
	];

	public function up(Schema $schema): void
		{
		$pdo = $schema->pdo();

		$problem = $schema->platform()->checkProblem();

		if ($problem !== null)
			{
			throw new \RuntimeException($problem);
			}

		// ------------------------------------------- re-run after a failure
		foreach (self::TABLES as $table)
			{
			$n = $this->rowsIn($pdo, $table);

			if ($n > 0)
				{
				throw new \RuntimeException("Table {$table} already exists and holds {$n} row(s); migration 0008 will not replace it.");
				}
			}

		if ($this->columnExists($pdo, 'discussions', 'opening_comment_id'))
			{
			// discussions -> comments must go before comments can.
			$schema->statement('ALTER TABLE `discussions` DROP FOREIGN KEY `fk_discussions_opening_comment_id`');
			}

		foreach (self::TABLES as $table)
			{
			$schema->drop($table);
			}

		// ----------------------------------------------------- comments
		$schema->create('comments', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->string('kind', 40);
			$t->bigint('project_id');
			$t->text('body', nullable: false);
			$t->bigint('author_id');
			$t->bigint('written_by_id', nullable: true);
			$t->datetime('edited_at');
			$t->bigint('edited_by_id', nullable: true);
			$t->datetime('deleted_at');
			$t->bigint('deleted_by_id', nullable: true);
			$t->timestamps();

			$t->unique(['id', 'kind']);
			$t->index(['account_id', 'project_id', 'created_at']);
			$t->index(['account_id', 'author_id']);
			$t->index(['account_id', 'deleted_at']);
			$t->index(['project_id']);

			$t->foreign('project_id', 'projects', onDelete: 'RESTRICT');
			$t->foreign('author_id', 'users', onDelete: 'RESTRICT');
			$t->foreign('written_by_id', 'users', onDelete: 'RESTRICT');
			$t->foreign('edited_by_id', 'users', onDelete: 'SET NULL');
			$t->foreign('deleted_by_id', 'users', onDelete: 'SET NULL');
			});

		// ------------------------------------------------- item_comments
		$schema->create('item_comments', function (Blueprint $t): void
			{
			$t->tenant();
			$t->bigint('comment_id');
			$t->string('kind', 40);
			$t->bigint('item_id');

			$t->primary(['comment_id']);
			$t->index(['account_id', 'item_id', 'comment_id']);
			$t->index(['comment_id', 'kind']);
			$t->index(['item_id']);

			$t->foreignMany(['comment_id', 'kind'], 'comments', ['id', 'kind'], 'CASCADE', 'fk_item_comments_comment');
			$t->foreign('item_id', 'items', onDelete: 'RESTRICT');
			$t->check('chk_item_comments_kind', "`kind` = 'item'");
			});

		// --------------------------------------------------- discussions
		$schema->create('discussions', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->bigint('project_id');
			$t->string('title', 250);
			$t->bigint('opening_comment_id', nullable: true);
			$t->datetime('last_activity_at', nullable: false);
			$t->datetime('comments_closed_at');
			$t->bigint('comments_closed_by_id', nullable: true);
			$t->datetime('deleted_at');
			$t->bigint('deleted_by_id', nullable: true);
			$t->timestamps();

			$t->unique(['opening_comment_id']);
			$t->index(['account_id', 'project_id', 'deleted_at', 'last_activity_at'], 'idx_discussions_list');
			$t->index(['project_id']);

			$t->foreign('project_id', 'projects', onDelete: 'RESTRICT');
			$t->foreign('opening_comment_id', 'comments', onDelete: 'RESTRICT');
			$t->foreign('comments_closed_by_id', 'users', onDelete: 'SET NULL');
			$t->foreign('deleted_by_id', 'users', onDelete: 'SET NULL');
			});

		// ------------------------------------------- discussion_comments
		$schema->create('discussion_comments', function (Blueprint $t): void
			{
			$t->tenant();
			$t->bigint('comment_id');
			$t->string('kind', 40);
			$t->bigint('discussion_id');

			$t->primary(['comment_id']);
			$t->index(['account_id', 'discussion_id', 'comment_id']);
			$t->index(['comment_id', 'kind']);
			$t->index(['discussion_id']);

			$t->foreignMany(['comment_id', 'kind'], 'comments', ['id', 'kind'], 'CASCADE', 'fk_discussion_comments_comment');
			$t->foreign('discussion_id', 'discussions', onDelete: 'RESTRICT');
			$t->check('chk_discussion_comments_kind', "`kind` = 'discussion'");
			});

		// ------------------------------------------------ items: closing
		if (!$this->columnExists($pdo, 'items', 'comments_closed_at'))
			{
			$schema->statement(
				'ALTER TABLE `items`
				   ADD COLUMN `comments_closed_at` DATETIME NULL AFTER `deleted_with_id`,
				   ADD COLUMN `comments_closed_by_id` BIGINT UNSIGNED NULL AFTER `comments_closed_at`,
				   ADD CONSTRAINT `fk_items_comments_closed_by_id` FOREIGN KEY (`comments_closed_by_id`) REFERENCES `users` (`id`) ON DELETE SET NULL'
			);
			}

		// ---------------------------------------------------- seen marks
		foreach (['item_seen' => ['item_id', 'items'], 'discussion_seen' => ['discussion_id', 'discussions']] as $table => [$col, $ref])
			{
			$schema->create($table, function (Blueprint $t) use ($col, $ref): void
				{
				$t->tenant();
				$t->bigint('user_id');
				$t->bigint($col);
				$t->datetime('seen_at', nullable: false);

				$t->primary(['user_id', $col]);
				$t->index(['account_id', 'user_id']);
				$t->index([$col]);

				$t->foreign($col, $ref, onDelete: 'CASCADE');
				$t->foreign('user_id', 'users', onDelete: 'RESTRICT');
				});
			}

		// ------------------------------------------------------ mentions
		$schema->create('comment_mentions', function (Blueprint $t): void
			{
			$t->tenant();
			$t->bigint('comment_id');
			$t->bigint('user_id');

			$t->primary(['comment_id', 'user_id']);
			$t->index(['account_id', 'user_id']);

			$t->foreign('comment_id', 'comments', onDelete: 'CASCADE');
			$t->foreign('user_id', 'users', onDelete: 'RESTRICT');
			});

		// ------------------------------------------------------ versions
		$schema->create('comment_versions', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->bigint('comment_id');
			$t->text('body', nullable: false);
			$t->datetime('written_at', nullable: false);
			$t->datetime('replaced_at', nullable: false);
			$t->bigint('replaced_by_id', nullable: true);

			$t->index(['comment_id', 'written_at']);

			$t->foreign('comment_id', 'comments', onDelete: 'CASCADE');
			$t->foreign('replaced_by_id', 'users', onDelete: 'SET NULL');
			});

		// --------------------------------------------------- permission
		$log = $pdo->prepare(
			"INSERT INTO `activity_log`
			   (`account_id`, `actor_label`, `action`, `target_type`, `target_id`, `project_id`, `details`, `created_at`)
			 VALUES (:aid, 'migration 0008', 'role.permission_granted', 'role', :tid, NULL, :details, UTC_TIMESTAMP())"
		);

		$pdo->beginTransaction();

		try
			{
			foreach (StartingRoles::grantNew($pdo, 'discussion.start', ['lead', 'contributor', 'full']) as $g)
				{
				$log->execute([
					'aid'     => $g['account_id'],
					'tid'     => $g['role_id'],
					'details' => json_encode(['permission' => 'discussion.start', 'role_key' => $g['role_key']], JSON_UNESCAPED_SLASHES),
					]);
				}

			$pdo->commit();
			}
		catch (\Throwable $e)
			{
			$pdo->rollBack();
			throw $e;
			}
		}

	/**
	 * Back to 0007's shape. Refuses while any comment or discussion exists.
	 */
	public function down(Schema $schema): void
		{
		$pdo = $schema->pdo();

		foreach (['comments', 'discussions'] as $table)
			{
			$n = $this->rowsIn($pdo, $table);

			if ($n > 0)
				{
				throw new \RuntimeException("{$table} holds {$n} row(s); rolling back 0008 would lose them.");
				}
			}

		if ($this->columnExists($pdo, 'discussions', 'opening_comment_id'))
			{
			$schema->statement('ALTER TABLE `discussions` DROP FOREIGN KEY `fk_discussions_opening_comment_id`');
			}

		foreach (self::TABLES as $table)
			{
			$schema->drop($table);
			}

		if ($this->columnExists($pdo, 'items', 'comments_closed_at'))
			{
			$schema->statement('ALTER TABLE `items` DROP FOREIGN KEY `fk_items_comments_closed_by_id`');
			$schema->statement('ALTER TABLE `items` DROP COLUMN `comments_closed_by_id`, DROP COLUMN `comments_closed_at`');
			}

		$schema->statement("DELETE FROM `role_permissions` WHERE `permission` = 'discussion.start'");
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
	};
