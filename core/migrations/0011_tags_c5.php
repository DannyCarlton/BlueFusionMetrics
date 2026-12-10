<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Blueprint;
use Bfm\Core\Db\Schema\Schema;
use Bfm\Core\Permissions\StartingRoles;

/**
 * C5: tags, and the activity log's additions for the feed. Design in
 * C5-BUILDPLAN.md section 2.
 *
 *   tags              one list per project (Q2 C): a name and one of the
 *                     12 project colors (Q4 B)
 *   item_tags         link: a tag on an item
 *   discussion_tags   link: a tag on a discussion
 *   file_tags         link: a tag on a file (free-standing or attached)
 *   items, discussions, files
 *                     + UNIQUE (id, project_id), the target of the link
 *                     tables' second key
 *   activity_log      + target_name (the thing's name at the time, written
 *                     from C5 Part 3 on); + (account_id, actor_user_id, id)
 *                     for the person filter; (account_id, project_id,
 *                     created_at) becomes (account_id, project_id, id),
 *                     since the feed pages by entry number
 *   role_permissions  log.view to the starting Admin (Q8 B), one log row
 *                     each (B3 P-4 A)
 *
 * A tag and what it is on are always in the same project, held by the
 * database: each link table carries project_id, and two keys,
 *   (tag_id, project_id)   -> tags (id, project_id)
 *   (<thing>_id, project_id) -> <things> (id, project_id)
 * ON UPDATE is left at its default (RESTRICT), so a thing cannot change
 * project while it still has links: TagService removes them first and
 * writes them again after (section 5). ON DELETE CASCADE on both: deleting
 * a tag takes it off everything (stated), and a link means nothing without
 * its thing (removing for good deletes the thing's row).
 *
 * name_key is the name case-folded in PHP (TagName::key). Its column is
 * utf8mb4_bin, not the table's collation: every collation Platform picks
 * is accent-insensitive, so under it "Resume" and "Résumé" would collide in
 * the unique key while PHP calls them different tags. Binary, the rule is
 * PHP's alone. 120 characters: case folding can lengthen a name ("ß" folds
 * to "ss"), at most threefold for 40 characters.
 *
 * Re-run after a failure (MySQL DDL cannot be rolled back): a new table
 * left empty is dropped and made again; one holding rows stops the run;
 * keys and columns on existing tables are added only when missing; the
 * grant finds nothing to do a second time.
 */
return new class
	{
	/** New tables, children first (the order they are dropped in). */
	private const TABLES = ['file_tags', 'discussion_tags', 'item_tags', 'tags'];

	/** link table => [thing column, thing table] */
	private const LINKS = [
		'item_tags'       => ['item_id', 'items'],
		'discussion_tags' => ['discussion_id', 'discussions'],
		'file_tags'       => ['file_id', 'files'],
	];

	public function up(Schema $schema): void
		{
		$pdo = $schema->pdo();

		// ------------------------------------------- re-run after a failure
		foreach (self::TABLES as $table)
			{
			$n = $this->rowsIn($pdo, $table);

			if ($n > 0)
				{
				throw new \RuntimeException("Table {$table} already exists and holds {$n} row(s); migration 0011 will not replace it.");
				}
			}

		foreach (self::TABLES as $table)
			{
			$schema->drop($table);
			}

		// ----------------------- (id, project_id) on the things that carry tags
		foreach (self::LINKS as [, $thingTable])
			{
			if (!$this->keyExists($pdo, $thingTable, "uq_{$thingTable}_id_project"))
				{
				$schema->statement("ALTER TABLE `{$thingTable}` ADD UNIQUE KEY `uq_{$thingTable}_id_project` (`id`, `project_id`)");
				}
			}

		// ---------------------------------------------------------- tags
		$schema->create('tags', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->bigint('project_id');
			$t->string('name', 40);
			$t->string('name_key', 120);
			$t->string('color', 20, nullable: true);
			$t->bigint('created_by_id');
			$t->timestamps();

			$t->unique(['account_id', 'project_id', 'name_key'], 'uq_tags_name');
			$t->unique(['id', 'project_id'], 'uq_tags_id_project');
			$t->index(['project_id']);

			$t->foreign('project_id', 'projects', onDelete: 'RESTRICT');
			$t->foreign('created_by_id', 'users', onDelete: 'RESTRICT');
			});

		// Binary comparison for the key; see the note above.
		$charset = $schema->platform()->charset();
		$schema->statement(
			"ALTER TABLE `tags` MODIFY `name_key` VARCHAR(120) CHARACTER SET {$charset} COLLATE {$charset}_bin NOT NULL"
		);

		// ------------------------------------------------- link tables (D4)
		foreach (self::LINKS as $table => [$col, $ref])
			{
			$schema->create($table, function (Blueprint $t) use ($table, $col, $ref): void
				{
				$t->tenant();
				$t->bigint('tag_id');
				$t->bigint($col);
				$t->bigint('project_id');
				$t->bigint('added_by_id');
				$t->bigint('written_by_id', nullable: true);
				$t->datetime('added_at', nullable: false);

				$t->primary([$col, 'tag_id']);
				$t->index(['account_id', 'tag_id', $col], "idx_{$table}_tag");
				$t->index(['tag_id', 'project_id'], "idx_{$table}_tag_project");
				$t->index([$col, 'project_id'], "idx_{$table}_thing_project");

				$t->foreignMany(['tag_id', 'project_id'], 'tags', ['id', 'project_id'], 'CASCADE', "fk_{$table}_tag");
				$t->foreignMany([$col, 'project_id'], $ref, ['id', 'project_id'], 'CASCADE', "fk_{$table}_thing");
				$t->foreign('added_by_id', 'users', onDelete: 'RESTRICT');
				$t->foreign('written_by_id', 'users', onDelete: 'RESTRICT');
				});
			}

		// -------------------------------------------------- activity_log
		if (!$this->columnExists($pdo, 'activity_log', 'target_name'))
			{
			$schema->statement('ALTER TABLE `activity_log` ADD COLUMN `target_name` VARCHAR(250) NULL AFTER `target_id`');
			}

		if (!$this->keyExists($pdo, 'activity_log', 'idx_activity_log_actor'))
			{
			$schema->statement('ALTER TABLE `activity_log` ADD KEY `idx_activity_log_actor` (`account_id`, `actor_user_id`, `id`)');
			}

		if (!$this->keyExists($pdo, 'activity_log', 'idx_activity_log_project'))
			{
			$schema->statement('ALTER TABLE `activity_log` ADD KEY `idx_activity_log_project` (`account_id`, `project_id`, `id`)');
			}

		if ($this->keyExists($pdo, 'activity_log', 'idx_activity_log_account_id_project_id_created_at'))
			{
			$schema->statement('ALTER TABLE `activity_log` DROP KEY `idx_activity_log_account_id_project_id_created_at`');
			}

		// --------------------------------------------------- permission
		$log = $pdo->prepare(
			"INSERT INTO `activity_log`
			   (`account_id`, `actor_label`, `action`, `target_type`, `target_id`, `project_id`, `details`, `created_at`)
			 VALUES (:aid, 'migration 0011', 'role.permission_granted', 'role', :tid, NULL, :details, UTC_TIMESTAMP())"
		);

		$pdo->beginTransaction();

		try
			{
			foreach (StartingRoles::grantNew($pdo, 'log.view', ['admin']) as $g)
				{
				$log->execute([
					'aid'     => $g['account_id'],
					'tid'     => $g['role_id'],
					'details' => json_encode(['permission' => 'log.view', 'role_key' => $g['role_key']], JSON_UNESCAPED_SLASHES),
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
	 * Back to 0010's shape. Refuses while any tag exists.
	 */
	public function down(Schema $schema): void
		{
		$pdo = $schema->pdo();
		$n   = $this->rowsIn($pdo, 'tags');

		if ($n > 0)
			{
			throw new \RuntimeException("tags holds {$n} row(s); rolling back 0011 would lose them.");
			}

		foreach (self::TABLES as $table)
			{
			$schema->drop($table);
			}

		foreach (self::LINKS as [, $thingTable])
			{
			if ($this->keyExists($pdo, $thingTable, "uq_{$thingTable}_id_project"))
				{
				$schema->statement("ALTER TABLE `{$thingTable}` DROP KEY `uq_{$thingTable}_id_project`");
				}
			}

		if (!$this->keyExists($pdo, 'activity_log', 'idx_activity_log_account_id_project_id_created_at'))
			{
			$schema->statement('ALTER TABLE `activity_log` ADD KEY `idx_activity_log_account_id_project_id_created_at` (`account_id`, `project_id`, `created_at`)');
			}

		foreach (['idx_activity_log_project', 'idx_activity_log_actor'] as $key)
			{
			if ($this->keyExists($pdo, 'activity_log', $key))
				{
				$schema->statement("ALTER TABLE `activity_log` DROP KEY `{$key}`");
				}
			}

		if ($this->columnExists($pdo, 'activity_log', 'target_name'))
			{
			$schema->statement('ALTER TABLE `activity_log` DROP COLUMN `target_name`');
			}

		$schema->statement("DELETE FROM `role_permissions` WHERE `permission` = 'log.view'");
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
