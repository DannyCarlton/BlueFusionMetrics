<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Blueprint;
use Bfm\Core\Db\Schema\Schema;
use Bfm\Core\Permissions\StartingRoles;

/**
 * C1: projects. Design in C1-BUILDPLAN.md section 2.
 *
 *   projects          dates, color, status, completion "with", archive, bin;
 *                     show_description dropped; priority 1-3 (P-5 A);
 *                     parent_id key SET NULL -> RESTRICT
 *   project_statuses  each project's own status labels with a tone (P-1, P-1a A)
 *   project_levels    each project's level names (Q12 B, LMS L5a-2 A)
 *   settings          one value per account and setting name (P-2 B)
 *   project_visits    recent projects for the switcher (P-7 A)
 *
 * The parent key: with SET NULL, deleting a parent row moved its
 * sub-projects to the top level, which changes who can see them. With
 * RESTRICT the database refuses, so the bin's cleanup removes a tree
 * deepest first.
 *
 * project.delete (Q7 B) goes to the starting Lead role and the Full Limit
 * that still exist (P-4 A here, B3's P-4 A rule), one log row each.
 * Existing projects get the Project level names and the General status
 * labels, so every project has both.
 */
return new class
	{
	public function up(Schema $schema): void
		{
		$schema->create('project_statuses', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->bigint('project_id');
			$t->string('label', 50);
			$t->enum('tone', ['good', 'watch', 'problem', 'paused']);
			$t->int('position');
			$t->timestamps();
			$t->unique(['project_id', 'label']);
			$t->index(['account_id', 'project_id']);
			$t->foreign('project_id', 'projects');
			});

		$schema->create('project_levels', function (Blueprint $t): void
			{
			$t->tenant();
			$t->bigint('project_id');
			$t->int('depth');
			$t->string('name', 50);
			$t->string('name_plural', 50);
			$t->primary(['project_id', 'depth']);
			$t->foreign('project_id', 'projects');
			});

		// "value" and "key" are on Blueprint's reserved list.
		$schema->create('settings', function (Blueprint $t): void
			{
			$t->tenant();
			$t->string('setting_key', 100);
			$t->text('setting_value');
			$t->bigint('updated_by_id', nullable: true);
			$t->datetime('updated_at');
			$t->primary(['account_id', 'setting_key']);
			$t->foreign('updated_by_id', 'users', onDelete: 'SET NULL');
			});

		$schema->create('project_visits', function (Blueprint $t): void
			{
			$t->tenant();
			$t->bigint('user_id');
			$t->bigint('project_id');
			$t->datetime('visited_at', nullable: false);
			$t->primary(['user_id', 'project_id']);
			$t->index(['account_id', 'user_id', 'visited_at']);
			$t->foreign('user_id', 'users');
			$t->foreign('project_id', 'projects');
			});

		$schema->statement('UPDATE `projects` SET `priority` = 2 WHERE `priority` NOT IN (1, 2, 3)');

		$schema->statement(
			"ALTER TABLE `projects`
			   DROP COLUMN `show_description`,
			   MODIFY COLUMN `priority` INT UNSIGNED NOT NULL DEFAULT 2,
			   ADD COLUMN `start_on` DATE NULL AFTER `description`,
			   ADD COLUMN `due_on` DATE NULL AFTER `start_on`,
			   ADD COLUMN `color` VARCHAR(20) NULL AFTER `priority`,
			   ADD COLUMN `status_id` BIGINT UNSIGNED NULL AFTER `color`,
			   ADD COLUMN `status_set_by_id` BIGINT UNSIGNED NULL AFTER `status_id`,
			   ADD COLUMN `status_set_at` DATETIME NULL AFTER `status_set_by_id`,
			   ADD COLUMN `completed_with_id` BIGINT UNSIGNED NULL AFTER `completed_by_id`,
			   ADD COLUMN `archived_at` DATETIME NULL AFTER `completed_with_id`,
			   ADD COLUMN `archived_by_id` BIGINT UNSIGNED NULL AFTER `archived_at`,
			   ADD COLUMN `deleted_at` DATETIME NULL AFTER `archived_by_id`,
			   ADD COLUMN `deleted_by_id` BIGINT UNSIGNED NULL AFTER `deleted_at`,
			   ADD KEY `idx_projects_account_id_deleted_at` (`account_id`, `deleted_at`),
			   ADD KEY `idx_projects_account_id_archived_at` (`account_id`, `archived_at`),
			   ADD CONSTRAINT `fk_projects_status_id` FOREIGN KEY (`status_id`) REFERENCES `project_statuses` (`id`) ON DELETE SET NULL,
			   ADD CONSTRAINT `fk_projects_status_set_by_id` FOREIGN KEY (`status_set_by_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
			   ADD CONSTRAINT `fk_projects_completed_with_id` FOREIGN KEY (`completed_with_id`) REFERENCES `projects` (`id`) ON DELETE SET NULL,
			   ADD CONSTRAINT `fk_projects_archived_by_id` FOREIGN KEY (`archived_by_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
			   ADD CONSTRAINT `fk_projects_deleted_by_id` FOREIGN KEY (`deleted_by_id`) REFERENCES `users` (`id`) ON DELETE SET NULL"
		);

		// Dropped and added in two statements: MariaDB refuses a drop and an
		// add of the same constraint name in one ALTER.
		$schema->statement('ALTER TABLE `projects` DROP FOREIGN KEY `fk_projects_parent_id`');
		$schema->statement(
			'ALTER TABLE `projects`
			   ADD CONSTRAINT `fk_projects_parent_id` FOREIGN KEY (`parent_id`) REFERENCES `projects` (`id`) ON DELETE RESTRICT'
		);

		$this->grantAndFill($schema->pdo());
		}

	private function grantAndFill(\PDO $pdo): void
		{
		$log = $pdo->prepare(
			"INSERT INTO `activity_log`
			   (`account_id`, `actor_label`, `action`, `target_type`, `target_id`, `project_id`, `details`, `created_at`)
			 VALUES (:aid, 'migration 0006', :act, :ttype, :tid, :pid, :details, UTC_TIMESTAMP())"
		);

		foreach (StartingRoles::grantNew($pdo, 'project.delete', ['lead', 'full']) as $g)
			{
			$log->execute([
				'aid'     => $g['account_id'],
				'act'     => 'role.permission_granted',
				'ttype'   => 'role',
				'tid'     => $g['role_id'],
				'pid'     => null,
				'details' => json_encode(['permission' => 'project.delete', 'role_key' => $g['role_key']], JSON_UNESCAPED_SLASHES),
			]);
			}

		/** @var array{levels: array<string, array{0:string, 1:list<array{0:string,1:string}>}>, statuses: array<string, array{0:string, 1:list<array{0:string,1:string}>}>} $presets */
		$presets  = require dirname(__DIR__) . '/Projects/preset-sets.php';
		$levels   = $presets['levels']['project'][1];
		$statuses = $presets['statuses']['general'][1];

		$addLevel = $pdo->prepare(
			'INSERT INTO `project_levels` (`account_id`, `project_id`, `depth`, `name`, `name_plural`)
			 VALUES (:aid, :pid, :depth, :name, :plural)'
		);
		$addStatus = $pdo->prepare(
			'INSERT INTO `project_statuses` (`account_id`, `project_id`, `label`, `tone`, `position`, `created_at`)
			 VALUES (:aid, :pid, :label, :tone, :pos, UTC_TIMESTAMP())'
		);

		$projects = $pdo->query('SELECT `id`, `account_id` FROM `projects` ORDER BY `id`')->fetchAll(\PDO::FETCH_ASSOC);

		foreach ($projects as $p)
			{
			$aid = (int) $p['account_id'];
			$pid = (int) $p['id'];

			foreach ($levels as $i => [$name, $plural])
				{
				$addLevel->execute(['aid' => $aid, 'pid' => $pid, 'depth' => $i + 1, 'name' => $name, 'plural' => $plural]);
				}

			foreach ($statuses as $i => [$label, $tone])
				{
				$addStatus->execute(['aid' => $aid, 'pid' => $pid, 'label' => $label, 'tone' => $tone, 'pos' => ($i + 1) * 10]);
				}

			$log->execute([
				'aid'     => $aid,
				'act'     => 'project.setup_filled',
				'ttype'   => 'project',
				'tid'     => $pid,
				'pid'     => $pid,
				'details' => json_encode(['levels' => 'project', 'statuses' => 'general'], JSON_UNESCAPED_SLASHES),
			]);
			}
		}

	public function down(Schema $schema): void
		{
		$schema->statement('ALTER TABLE `projects` DROP FOREIGN KEY `fk_projects_parent_id`');
		$schema->statement(
			'ALTER TABLE `projects`
			   ADD CONSTRAINT `fk_projects_parent_id` FOREIGN KEY (`parent_id`) REFERENCES `projects` (`id`) ON DELETE SET NULL'
		);
		$schema->statement(
			'ALTER TABLE `projects`
			   DROP FOREIGN KEY `fk_projects_status_id`,
			   DROP FOREIGN KEY `fk_projects_status_set_by_id`,
			   DROP FOREIGN KEY `fk_projects_completed_with_id`,
			   DROP FOREIGN KEY `fk_projects_archived_by_id`,
			   DROP FOREIGN KEY `fk_projects_deleted_by_id`,
			   DROP KEY `idx_projects_account_id_deleted_at`,
			   DROP KEY `idx_projects_account_id_archived_at`,
			   DROP COLUMN `start_on`, DROP COLUMN `due_on`, DROP COLUMN `color`,
			   DROP COLUMN `status_id`, DROP COLUMN `status_set_by_id`, DROP COLUMN `status_set_at`,
			   DROP COLUMN `completed_with_id`, DROP COLUMN `archived_at`, DROP COLUMN `archived_by_id`,
			   DROP COLUMN `deleted_at`, DROP COLUMN `deleted_by_id`,
			   MODIFY COLUMN `priority` INT UNSIGNED NOT NULL,
			   ADD COLUMN `show_description` TINYINT(1) NOT NULL DEFAULT 0 AFTER `priority`'
		);
		$schema->statement("DELETE FROM `role_permissions` WHERE `permission` = 'project.delete'");
		$schema->drop('project_visits');
		$schema->drop('settings');
		$schema->drop('project_levels');
		$schema->drop('project_statuses');
		}
	};
