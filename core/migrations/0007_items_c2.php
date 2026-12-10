<?php
declare(strict_types=1);

use Bfm\Core\Db\Schema\Blueprint;
use Bfm\Core\Db\Schema\Schema;
use Bfm\Core\Permissions\StartingRoles;

/**
 * C2: levels and items. Design in C2-BUILDPLAN.md sections 2 and 3.
 *
 *   milestones, task_lists, tasks   dropped (0002's three kinds become one)
 *   items                           one table, strict levels 1-4 (Q1 A)
 *   item_assignees                  several people per item (Q3 D)
 *   role_permissions                milestone.*, tasklist.*, task.* become
 *                                   the five item.* permissions (Q7 C)
 *
 * Refuses to run while any of the three old tables holds a row: nothing
 * has ever written to them, and converting real milestones and tasks into
 * items is the ProjectPier importer's job (E1), not an upgrade's.
 *
 * Binning is copied down (unlike projects): deleting an item stamps
 * deleted_at on it and everything beneath it, with deleted_with_id = the
 * item clicked, so every list reads deleted_at IS NULL without walking up.
 *
 * Every key into items is RESTRICT or SET NULL, never CASCADE (except an
 * assignee row, which only ever goes with its item). A purge clears the
 * "with" links and removes the deepest level first; a missed step fails
 * loudly instead of leaving orphans.
 *
 * Permission conversion, per role and Limit row in every account (plan
 * section 3; P-3 A, an uneven row gains):
 *
 *   any of milestone/tasklist/task .view   -> item.view
 *   any of milestone/tasklist/task .own    -> item.own
 *   any of milestone/tasklist/task .any    -> item.any
 *   task.own or task.any                   -> item.done_assigned
 *   task.any                               -> item.done_any
 *
 * then the nine old names are deleted. One log row per row changed. A row
 * that held some but not all of a group is "uneven"; an uneven row is
 * marked "listed" unless it is a starting row that came out exactly as the
 * plan says (the starting Restricted Limit held task.own alone, so it is
 * always uneven, and gaining item.own is the plan's stated consequence).
 * Finally item.done_any goes to the starting Contributor (P-2 B).
 *
 * MySQL DDL cannot be rolled back. The order below is chosen so a failure
 * part-way can be re-run: the refusal check treats a missing old table as
 * empty, the drops are IF EXISTS, a new table left empty by a failed run is
 * dropped and made again, and the conversion is one transaction that finds
 * nothing to do on a second run.
 */
return new class
	{
	private const OLD_TABLES = ['tasks', 'task_lists', 'milestones'];

	/** Old group => new permission. */
	private const GROUPS = [
		'view' => 'item.view',
		'own'  => 'item.own',
		'any'  => 'item.any',
	];

	private const OLD_PREFIXES = ['milestone', 'tasklist', 'task'];

	/**
	 * What each starting row is meant to come out with, before P-2 B's
	 * grant (plan section 3).
	 */
	private const EXPECTED = [
		'lead'        => ['item.view', 'item.own', 'item.any', 'item.done_assigned', 'item.done_any'],
		'full'        => ['item.view', 'item.own', 'item.any', 'item.done_assigned', 'item.done_any'],
		'contributor' => ['item.view', 'item.own', 'item.done_assigned'],
		'commenter'   => ['item.view'],
		'viewer'      => ['item.view'],
		'restricted'  => ['item.view', 'item.own', 'item.done_assigned'],
	];

	public function up(Schema $schema): void
		{
		$pdo = $schema->pdo();

		// ------------------------------------------------------- refuse
		foreach (self::OLD_TABLES as $table)
			{
			$n = $this->rowsIn($pdo, $table);

			if ($n > 0)
				{
				throw new \RuntimeException(
					"Table {$table} holds {$n} row(s). Migration 0007 replaces milestones, task lists and tasks with items "
					. 'and converts no data; nothing should have written to these tables. Move or remove the rows and run again.'
				);
				}
			}

		// ------------------------------------------- re-run after a failure
		foreach (['item_assignees', 'items'] as $table)
			{
			$n = $this->rowsIn($pdo, $table);

			if ($n > 0)
				{
				throw new \RuntimeException("Table {$table} already exists and holds {$n} row(s); migration 0007 will not replace it.");
				}
			}

		$schema->drop('item_assignees');
		$schema->drop('items');

		// ------------------------------------------------- old tables out
		// Foreign-key order: tasks -> task_lists -> milestones.
		foreach (self::OLD_TABLES as $table)
			{
			$schema->drop($table);
			}

		// ------------------------------------------------------- items
		$schema->create('items', function (Blueprint $t): void
			{
			$t->id();
			$t->tenant();
			$t->bigint('project_id');
			$t->bigint('parent_id', nullable: true);
			$t->tinyint('level');
			$t->string('title', 250);
			$t->text('notes', size: 'TEXT');
			$t->date('start_on');
			$t->date('due_on');
			$t->datetime('due_at');
			$t->tinyint('priority', default: 2);
			$t->int('position');
			$t->datetime('completed_at');
			$t->bigint('completed_by_id', nullable: true);
			$t->bigint('completed_with_id', nullable: true);
			$t->bigint('completed_with_project_id', nullable: true);
			$t->datetime('deleted_at');
			$t->bigint('deleted_by_id', nullable: true);
			$t->bigint('deleted_with_id', nullable: true);
			$t->bigint('created_by_id', nullable: true);
			$t->timestamps();

			$t->index(['account_id', 'project_id', 'parent_id', 'position']);
			$t->index(['account_id', 'project_id', 'deleted_at']);
			$t->index(['account_id', 'due_on']);
			$t->index(['account_id', 'due_at']);
			$t->index(['parent_id']);

			$t->foreign('project_id', 'projects', onDelete: 'RESTRICT');
			$t->foreign('parent_id', 'items', onDelete: 'RESTRICT');
			$t->foreign('completed_by_id', 'users', onDelete: 'SET NULL');
			$t->foreign('completed_with_id', 'items', onDelete: 'SET NULL');
			$t->foreign('completed_with_project_id', 'projects', onDelete: 'SET NULL');
			$t->foreign('deleted_by_id', 'users', onDelete: 'SET NULL');
			$t->foreign('deleted_with_id', 'items', onDelete: 'SET NULL');
			$t->foreign('created_by_id', 'users', onDelete: 'SET NULL');
			});

		// ---------------------------------------------- item_assignees
		$schema->create('item_assignees', function (Blueprint $t): void
			{
			$t->tenant();
			$t->bigint('item_id');
			$t->bigint('user_id');
			$t->bigint('assigned_by_id', nullable: true);
			$t->datetime('assigned_at', nullable: false);

			$t->primary(['item_id', 'user_id']);
			$t->index(['account_id', 'user_id']);

			$t->foreign('item_id', 'items');
			$t->foreign('user_id', 'users', onDelete: 'RESTRICT');
			$t->foreign('assigned_by_id', 'users', onDelete: 'SET NULL');
			});

		// -------------------------------------------------- permissions
		$pdo->beginTransaction();

		try
			{
			$this->convertPermissions($pdo);
			$pdo->commit();
			}
		catch (\Throwable $e)
			{
			$pdo->rollBack();
			throw $e;
			}
		}

	private function convertPermissions(\PDO $pdo): void
		{
		$old = [];

		foreach (self::OLD_PREFIXES as $prefix)
			{
			foreach (array_keys(self::GROUPS) as $group)
				{
				$old[] = "{$prefix}.{$group}";
				}
			}

		$marks = implode(',', array_fill(0, count($old), '?'));

		$find = $pdo->prepare(
			"SELECT r.`id`, r.`account_id`, r.`role_key`, r.`scope`, r.`name`, rp.`permission`
			 FROM `role_permissions` rp
			 JOIN `roles` r ON r.`id` = rp.`role_id` AND r.`account_id` = rp.`account_id`
			 WHERE rp.`permission` IN ({$marks})
			 ORDER BY r.`account_id`, r.`id`, rp.`permission`"
		);
		$find->execute($old);

		/** @var array<int, array{account_id:int, role_key:?string, scope:string, name:string, held:list<string>}> $rows */
		$rows = [];

		foreach ($find->fetchAll(\PDO::FETCH_ASSOC) as $r)
			{
			$id = (int) $r['id'];

			$rows[$id] ??= [
				'account_id' => (int) $r['account_id'],
				'role_key'   => $r['role_key'] === null ? null : (string) $r['role_key'],
				'scope'      => (string) $r['scope'],
				'name'       => (string) $r['name'],
				'held'       => [],
			];

			$rows[$id]['held'][] = (string) $r['permission'];
			}

		$grant = $pdo->prepare(
			'INSERT IGNORE INTO `role_permissions` (`account_id`, `role_id`, `permission`) VALUES (:aid, :rid, :perm)'
		);
		$current = $pdo->prepare(
			"SELECT `permission` FROM `role_permissions` WHERE `account_id` = :aid AND `role_id` = :rid AND `permission` LIKE 'item.%'"
		);
		$remove = $pdo->prepare(
			"DELETE FROM `role_permissions` WHERE `account_id` = ? AND `role_id` = ? AND `permission` IN ({$marks})"
		);
		$log = $pdo->prepare(
			"INSERT INTO `activity_log`
			   (`account_id`, `actor_label`, `action`, `target_type`, `target_id`, `project_id`, `details`, `created_at`)
			 VALUES (:aid, 'migration 0007', :act, 'role', :tid, NULL, :details, UTC_TIMESTAMP())"
		);

		foreach ($rows as $roleId => $row)
			{
			$held  = $row['held'];
			$gets  = [];
			$uneven = [];

			foreach (self::GROUPS as $group => $new)
				{
				$have = 0;

				foreach (self::OLD_PREFIXES as $prefix)
					{
					$have += in_array("{$prefix}.{$group}", $held, true) ? 1 : 0;
					}

				if ($have > 0)
					{
					$gets[] = $new;
					}

				if ($have > 0 && $have < count(self::OLD_PREFIXES))
					{
					$uneven[] = $group;
					}
				}

			if (in_array('task.own', $held, true) || in_array('task.any', $held, true))
				{
				$gets[] = 'item.done_assigned';
				}

			if (in_array('task.any', $held, true))
				{
				$gets[] = 'item.done_any';
				}

			foreach ($gets as $perm)
				{
				$grant->execute(['aid' => $row['account_id'], 'rid' => $roleId, 'perm' => $perm]);
				}

			$remove->execute(array_merge([$row['account_id'], $roleId], $old));

			$current->execute(['aid' => $row['account_id'], 'rid' => $roleId]);
			$after = $current->fetchAll(\PDO::FETCH_COLUMN);
			sort($after);

			$expected = $row['role_key'] !== null ? (self::EXPECTED[$row['role_key']] ?? null) : null;

			if ($expected !== null)
				{
				sort($expected);
				}

			$listed = $uneven !== [] && $after !== $expected;

			$log->execute([
				'aid'     => $row['account_id'],
				'act'     => 'role.permissions_converted',
				'tid'     => $roleId,
				'details' => json_encode([
					'role'     => $row['name'],
					'role_key' => $row['role_key'],
					'scope'    => $row['scope'],
					'removed'  => $held,
					'added'    => $gets,
					'uneven'   => $uneven,
					'listed'   => $listed,
				], JSON_UNESCAPED_SLASHES),
			]);
			}

		// P-2 B: Contributor may mark any item done.
		foreach (StartingRoles::grantNew($pdo, 'item.done_any', ['contributor']) as $g)
			{
			$log->execute([
				'aid'     => $g['account_id'],
				'act'     => 'role.permission_granted',
				'tid'     => $g['role_id'],
				'details' => json_encode(['permission' => 'item.done_any', 'role_key' => $g['role_key']], JSON_UNESCAPED_SLASHES),
			]);
			}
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

	/**
	 * Back to 0006's shape: the three old tables as 0004 left them (no
	 * is_private), so 0004's and 0002's own down() still work. The
	 * permission conversion cannot be undone exactly (one item permission
	 * was three); each item permission is given back as its three old
	 * ones. Refuses while items holds rows.
	 */
	public function down(Schema $schema): void
		{
		$pdo = $schema->pdo();
		$n   = $this->rowsIn($pdo, 'items');

		if ($n > 0)
			{
			throw new \RuntimeException("items holds {$n} row(s); rolling back 0007 would lose them.");
			}

		$back = [
			'item.view' => ['milestone.view', 'tasklist.view', 'task.view'],
			'item.own'  => ['milestone.own', 'tasklist.own', 'task.own'],
			'item.any'  => ['milestone.any', 'tasklist.any', 'task.any'],
		];

		$rows = $pdo->query(
			"SELECT `account_id`, `role_id`, `permission` FROM `role_permissions` WHERE `permission` LIKE 'item.%'"
		)->fetchAll(\PDO::FETCH_ASSOC);

		$grant = $pdo->prepare(
			'INSERT IGNORE INTO `role_permissions` (`account_id`, `role_id`, `permission`) VALUES (:aid, :rid, :perm)'
		);

		foreach ($rows as $r)
			{
			foreach ($back[$r['permission']] ?? [] as $perm)
				{
				$grant->execute(['aid' => $r['account_id'], 'rid' => $r['role_id'], 'perm' => $perm]);
				}
			}

		$pdo->exec("DELETE FROM `role_permissions` WHERE `permission` LIKE 'item.%'");

		$schema->drop('item_assignees');
		$schema->drop('items');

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
			$t->bigint('project_id');
			$t->text('body', nullable: false, size: 'TEXT');
			$t->int('position');
			$t->datetime('start_at');
			$t->datetime('due_at');
			$t->datetime('completed_at');
			$t->bigint('completed_by_id', nullable: true);
			$t->bigint('assigned_to_user_id', nullable: true);
			$t->bigint('created_by_id', nullable: true);
			$t->timestamps();

			$t->index(['account_id', 'project_id', 'completed_at', 'position']);
			$t->index(['account_id', 'assigned_to_user_id', 'completed_at']);
			$t->foreign('task_list_id', 'task_lists');
			$t->foreign('project_id', 'projects');
			$t->foreign('assigned_to_user_id', 'users', onDelete: 'SET NULL');
			$t->foreign('completed_by_id', 'users', onDelete: 'SET NULL');
			$t->foreign('created_by_id', 'users', onDelete: 'SET NULL');
			});
		}
	};
