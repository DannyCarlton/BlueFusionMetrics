<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Blueprint;
use Bfm\Core\Db\Schema\Schema;

/**
 * Projects, milestones, task lists, tasks.
 *
 * Notes on decisions visible here:
 *
 * - `parent_id` keeps ProjectPier's nestable projects. Adjacency list; revisit
 *   only if deep-tree queries actually show up.
 * - `position` rather than `order` -- `order` is a MySQL reserved word and
 *   Blueprint rejects it outright.
 * - `completed_at NULL` means "not completed". ProjectPier used
 *   '0000-00-00 00:00:00' as that flag, which pushed zero-date comparisons
 *   through the entire codebase and fails on modern MySQL.
 */
return new class
	{
	public function up(Schema $schema): void
		{
		$schema->create('projects', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->bigint('parent_id', nullable: true);
			$t->string('name', 150);
			$t->text('description');
			$t->int('priority');
			$t->bool('show_description', false);
			$t->datetime('completed_at');
			$t->bigint('completed_by_id', nullable: true);
			$t->bigint('created_by_id', nullable: true);
			$t->timestamps();

			$t->index(['account_id', 'completed_at']);
			$t->index(['parent_id']);
			$t->foreign('parent_id', 'projects', onDelete: 'SET NULL');
			$t->foreign('created_by_id', 'users', onDelete: 'SET NULL');
			$t->foreign('completed_by_id', 'users', onDelete: 'SET NULL');
			});

		$schema->create('milestones', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->bigint('project_id');
			$t->string('name', 150);
			$t->text('description');
			$t->datetime('due_at');
			$t->datetime('completed_at');
			$t->bigint('completed_by_id', nullable: true);
			$t->bigint('assigned_to_user_id', nullable: true);
			$t->bool('is_private', false);
			$t->bigint('created_by_id', nullable: true);
			$t->timestamps();

			$t->index(['account_id', 'project_id', 'due_at']);
			$t->foreign('project_id', 'projects');
			$t->foreign('assigned_to_user_id', 'users', onDelete: 'SET NULL');
			$t->foreign('completed_by_id', 'users', onDelete: 'SET NULL');
			$t->foreign('created_by_id', 'users', onDelete: 'SET NULL');
			});

		$schema->create('task_lists', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->bigint('project_id');
			$t->bigint('milestone_id', nullable: true);
			$t->string('name', 150);
			$t->text('description');
			$t->int('position');
			$t->datetime('start_at');
			$t->datetime('due_at');
			$t->datetime('completed_at');
			$t->bigint('completed_by_id', nullable: true);
			$t->bool('is_private', false);
			$t->bigint('created_by_id', nullable: true);
			$t->timestamps();

			$t->index(['account_id', 'project_id', 'position']);
			$t->foreign('project_id', 'projects');
			$t->foreign('milestone_id', 'milestones', onDelete: 'SET NULL');
			$t->foreign('completed_by_id', 'users', onDelete: 'SET NULL');
			$t->foreign('created_by_id', 'users', onDelete: 'SET NULL');
			});

		$schema->create('tasks', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->bigint('task_list_id');
			$t->bigint('project_id');          // denormalized: see note below
			$t->text('body', nullable: false, size: 'TEXT');
			$t->int('position');
			$t->datetime('start_at');
			$t->datetime('due_at');
			$t->datetime('completed_at');
			$t->bigint('completed_by_id', nullable: true);
			$t->bigint('assigned_to_user_id', nullable: true);
			$t->bigint('created_by_id', nullable: true);
			$t->timestamps();

			// project_id is reachable through task_list_id, but carrying it here
			// lets the common "open tasks in project X" query be covered by one
			// index without a join. ProjectPier reached the same conclusion late
			// and bolted project_id onto its log and search tables.
			$t->index(['account_id', 'project_id', 'completed_at', 'position']);
			$t->index(['account_id', 'assigned_to_user_id', 'completed_at']);
			$t->foreign('task_list_id', 'task_lists');
			$t->foreign('project_id', 'projects');
			$t->foreign('assigned_to_user_id', 'users', onDelete: 'SET NULL');
			$t->foreign('completed_by_id', 'users', onDelete: 'SET NULL');
			$t->foreign('created_by_id', 'users', onDelete: 'SET NULL');
			});

		$schema->create('project_users', function (Blueprint $t): void
			{
			$t->tenant();
			$t->bigint('project_id');
			$t->bigint('user_id');
			$t->datetime('created_at', nullable: false);
			$t->primary(['account_id', 'project_id', 'user_id']);
			$t->index(['user_id']);
			$t->foreign('project_id', 'projects');
			$t->foreign('user_id', 'users');
			});
		}

	public function down(Schema $schema): void
		{
		$schema->drop('project_users');
		$schema->drop('tasks');
		$schema->drop('task_lists');
		$schema->drop('milestones');
		$schema->drop('projects');
		}
	};
