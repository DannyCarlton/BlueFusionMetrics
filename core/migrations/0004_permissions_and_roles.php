<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Blueprint;
use Bfm\Core\Db\Schema\Schema;
use Bfm\Core\Permissions\PermissionRegistry;
use Bfm\Core\Permissions\StartingRoles;

/**
 * B3: permissions and roles. Design in B3-BUILDPLAN.md section 2.
 *
 * Additive only, plus the conversion of today's users. users.is_admin stays
 * until migration 0005 (B3 step 5), which drops it once no code reads it,
 * and makes users.limit_id NOT NULL once every insert sets it. Splitting it
 * this way keeps the site working between the two steps.
 *
 * Conversion (plan section 6): is_admin = 1 -> Owner + site role Admin;
 * everyone else -> site role Member; everyone -> Limit Full. One log entry
 * per user, actor_label 'migration 0004'.
 */
return new class
	{
	public function up(Schema $schema): void
		{
		// Roles, project roles and Limits, one table told apart by scope
		// (Q5 A, Q17 A, P-2a C). role_key marks the starting rows so an
		// upgrade can find them after renaming (P-4 A); never shown.
		$schema->create('roles', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->enum('scope', ['site', 'project', 'limit']);
			$t->string('role_key', 50, nullable: true);
			$t->string('name', 100);
			$t->string('description', 255, nullable: true);
			$t->int('position');
			$t->timestamps();
			$t->unique(['account_id', 'scope', 'name']);
			$t->unique(['account_id', 'role_key']);
			});

		// Plain-text names, never class names. A name nobody registers any
		// more is kept but never matched.
		$schema->create('role_permissions', function (Blueprint $t): void
			{
			$t->tenant();
			$t->bigint('role_id');
			$t->string('permission', 100);
			$t->primary(['role_id', 'permission']);
			$t->foreign('role_id', 'roles');
			});

		// Several site roles per person; they add together (P-2a C).
		// RESTRICT: a role cannot vanish under its holders (P-5).
		$schema->create('user_site_roles', function (Blueprint $t): void
			{
			$t->tenant();
			$t->bigint('user_id');
			$t->bigint('role_id');
			$t->datetime('created_at', nullable: false);
			$t->primary(['user_id', 'role_id']);
			$t->index(['role_id']);
			$t->foreign('user_id', 'users');
			$t->foreign('role_id', 'roles', onDelete: 'RESTRICT');
			});

		// Owner (Q3 C) and each person's one Limit (P-2a C). limit_id is
		// nullable here only until 0005; after the conversion below every
		// row has one.
		$schema->statement(
			'ALTER TABLE `users`
			   ADD COLUMN `is_owner` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_admin`,
			   ADD COLUMN `limit_id` BIGINT UNSIGNED NULL AFTER `is_owner`,
			   ADD CONSTRAINT `fk_users_limit_id` FOREIGN KEY (`limit_id`) REFERENCES `roles` (`id`) ON DELETE RESTRICT'
		);

		// Members-only or open (Q8 B).
		$schema->statement(
			"ALTER TABLE `projects`
			   ADD COLUMN `visibility` ENUM('members','open') NOT NULL DEFAULT 'members' AFTER `show_description`"
		);

		// Membership with a project role; 'removed' excludes someone a parent
		// includes (Q9 C); a lifted Limit (Q7 C); admin joins shown (Q4 B).
		$schema->statement(
			"ALTER TABLE `project_users`
			   ADD COLUMN `state` ENUM('member','removed') NOT NULL DEFAULT 'member' AFTER `user_id`,
			   ADD COLUMN `role_id` BIGINT UNSIGNED NULL AFTER `state`,
			   ADD COLUMN `limit_lifted_by_id` BIGINT UNSIGNED NULL AFTER `role_id`,
			   ADD COLUMN `limit_lifted_at` DATETIME NULL AFTER `limit_lifted_by_id`,
			   ADD COLUMN `via` ENUM('added','admin_join') NOT NULL DEFAULT 'added' AFTER `limit_lifted_at`,
			   ADD COLUMN `added_by_id` BIGINT UNSIGNED NULL AFTER `via`,
			   ADD KEY `idx_project_users_role_id` (`role_id`),
			   ADD CONSTRAINT `fk_project_users_role_id` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE RESTRICT,
			   ADD CONSTRAINT `fk_project_users_limit_lifted_by_id` FOREIGN KEY (`limit_lifted_by_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
			   ADD CONSTRAINT `fk_project_users_added_by_id` FOREIGN KEY (`added_by_id`) REFERENCES `users` (`id`) ON DELETE SET NULL"
		);

		// No "private" in core (Q11 C). Both tables are empty everywhere
		// this has run (no project pages before C1).
		$schema->statement('ALTER TABLE `milestones` DROP COLUMN `is_private`');
		$schema->statement('ALTER TABLE `task_lists` DROP COLUMN `is_private`');

		// "Responsible for" (Q2 C). Links do not chain.
		$schema->create('user_links', function (Blueprint $t): void
			{
			$t->tenant();
			$t->bigint('user_id');                          // the responsible person
			$t->bigint('for_user_id');
			$t->bigint('created_by_id', nullable: true);
			$t->datetime('created_at', nullable: false);
			$t->primary(['user_id', 'for_user_id']);
			$t->index(['for_user_id']);
			$t->foreign('user_id', 'users');
			$t->foreign('for_user_id', 'users');
			$t->foreign('created_by_id', 'users', onDelete: 'SET NULL');
			});

		// Acting for someone lives with the login, never in a cookie or form
		// field (plan section 7, P-3 A).
		$schema->statement(
			'ALTER TABLE `sessions`
			   ADD COLUMN `acting_for_user_id` BIGINT UNSIGNED NULL AFTER `user_id`,
			   ADD CONSTRAINT `fk_sessions_acting_for_user_id` FOREIGN KEY (`acting_for_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL'
		);

		// Every change, with who made it (the Q19 rule). No foreign keys to
		// users or projects on purpose: the record must outlive what it
		// describes, and deleting a user must neither be blocked by nor
		// erase their history. Nothing updates or deletes a row in B3.
		$schema->create('activity_log', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->bigint('actor_user_id', nullable: true);
			$t->bigint('for_user_id', nullable: true);
			$t->string('actor_label', 50, nullable: true);
			$t->string('action', 100);
			$t->string('target_type', 50);
			$t->bigint('target_id', nullable: true);
			$t->bigint('project_id', nullable: true);
			$t->text('details', size: 'TEXT');
			$t->datetime('created_at', nullable: false);
			$t->index(['account_id', 'created_at']);
			$t->index(['account_id', 'project_id', 'created_at']);
			$t->index(['account_id', 'target_type', 'target_id']);
			});

		$this->seedAndConvert($schema->pdo());
		}

	/**
	 * Starting roles for every existing account, then today's users.
	 */
	private function seedAndConvert(\PDO $pdo): void
		{
		$registry = PermissionRegistry::core();
		$accounts = $pdo->query('SELECT `id` FROM `accounts` ORDER BY `id`')->fetchAll(\PDO::FETCH_COLUMN);

		$users = $pdo->prepare(
			'SELECT `id`, `is_admin` FROM `users` WHERE `account_id` = :aid ORDER BY `id`'
		);
		$setUser = $pdo->prepare(
			'UPDATE `users` SET `is_owner` = :owner, `limit_id` = :lim WHERE `id` = :id AND `account_id` = :aid'
		);
		$giveRole = $pdo->prepare(
			'INSERT INTO `user_site_roles` (`account_id`, `user_id`, `role_id`, `created_at`)
			 VALUES (:aid, :uid, :rid, UTC_TIMESTAMP())'
		);
		$log = $pdo->prepare(
			"INSERT INTO `activity_log`
			   (`account_id`, `actor_label`, `action`, `target_type`, `target_id`, `details`, `created_at`)
			 VALUES (:aid, 'migration 0004', :act, :ttype, :tid, :details, UTC_TIMESTAMP())"
		);

		foreach ($accounts as $accountId)
			{
			$accountId = (int) $accountId;
			$ids       = StartingRoles::seed($pdo, $accountId, $registry);

			$log->execute([
				'aid'     => $accountId,
				'act'     => 'roles.seeded',
				'ttype'   => 'account',
				'tid'     => $accountId,
				'details' => json_encode(['roles' => array_keys($ids)], JSON_UNESCAPED_SLASHES),
			]);

			$users->execute(['aid' => $accountId]);

			foreach ($users->fetchAll(\PDO::FETCH_ASSOC) as $row)
				{
				$userId = (int) $row['id'];
				$admin  = (int) $row['is_admin'] === 1;
				$role   = $admin ? 'admin' : 'member';

				$setUser->execute([
					'owner' => $admin ? 1 : 0,
					'lim'   => $ids[StartingRoles::FULL_LIMIT],
					'id'    => $userId,
					'aid'   => $accountId,
				]);

				$giveRole->execute(['aid' => $accountId, 'uid' => $userId, 'rid' => $ids[$role]]);

				$log->execute([
					'aid'     => $accountId,
					'act'     => 'user.converted',
					'ttype'   => 'user',
					'tid'     => $userId,
					'details' => json_encode(
						['was_admin' => $admin, 'owner' => $admin, 'site_roles' => [$role], 'limit' => StartingRoles::FULL_LIMIT],
						JSON_UNESCAPED_SLASHES
					),
				]);
				}
			}
		}

	public function down(Schema $schema): void
		{
		$schema->drop('activity_log');
		$schema->statement('ALTER TABLE `sessions` DROP FOREIGN KEY `fk_sessions_acting_for_user_id`, DROP COLUMN `acting_for_user_id`');
		$schema->drop('user_links');
		$schema->statement("ALTER TABLE `task_lists` ADD COLUMN `is_private` TINYINT(1) NOT NULL DEFAULT 0");
		$schema->statement("ALTER TABLE `milestones` ADD COLUMN `is_private` TINYINT(1) NOT NULL DEFAULT 0");
		$schema->statement(
			'ALTER TABLE `project_users`
			   DROP FOREIGN KEY `fk_project_users_role_id`,
			   DROP FOREIGN KEY `fk_project_users_limit_lifted_by_id`,
			   DROP FOREIGN KEY `fk_project_users_added_by_id`,
			   DROP KEY `idx_project_users_role_id`,
			   DROP COLUMN `state`, DROP COLUMN `role_id`, DROP COLUMN `limit_lifted_by_id`,
			   DROP COLUMN `limit_lifted_at`, DROP COLUMN `via`, DROP COLUMN `added_by_id`'
		);
		$schema->statement('ALTER TABLE `projects` DROP COLUMN `visibility`');
		$schema->statement('ALTER TABLE `users` DROP FOREIGN KEY `fk_users_limit_id`, DROP COLUMN `limit_id`, DROP COLUMN `is_owner`');
		$schema->drop('user_site_roles');
		$schema->drop('role_permissions');
		$schema->drop('roles');
		}
	};
