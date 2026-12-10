<?php
declare(strict_types=1);

namespace Bfm\Core\Projects;

use Bfm\Core\Auth\LoginName;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\RoleRefused;
use Bfm\Core\Permissions\RoleStore;
use Bfm\Core\Permissions\ToolAccess;
use Bfm\Core\Permissions\UserAccessStore;

/**
 * Who is in a project, with what project role (B3-BUILDPLAN.md sections 5
 * and 11). Used by the temporary members page (Part 2) and bin tools; C1's
 * project pages use it too.
 *
 *   members($projectId)          effective members: own rows, inherited
 *                                ones, removed ones (members.view)
 *   add / setRole / remove       members.manage in that project
 *   restore                      undo a removal: inherit again
 *   left / addBack               who left this project (or one above),
 *                                and adding someone back where they left
 *                                (members.view / members.manage; P7-Q13 A)
 *   liftLimit / restoreLimit     roles.manage (Q7 C: an admin lifts it for
 *                                one person on one project)
 *   setVisibility                project.edit (Q8 B)
 *   join                         projects.join_any; recorded as an admin
 *                                join, which members see (Q4 B, Q16 A)
 *   create (bin tools only)      a project with its creator as Lead
 *
 * "remove" on a sub-project where the person comes from a parent writes a
 * 'removed' row (Q9 C); on a project where nothing above includes them it
 * keeps their row as 'left' (M2 P7-Q13 A; before 0024 it was deleted), which
 * gives nothing but keeps their name on the project's pages. A lower or
 * higher role on a sub-project is just that sub-project's own row (Q18 A).
 *
 * Every change is logged with the project's id (C5's per-project feed) in
 * the same transaction. $guard: Permissions for a web request, ToolAccess
 * for a bin tool.
 */
final class MembershipService
	{
	public function __construct(
		private readonly Permissions|ToolAccess $guard,
		private readonly MembershipStore $members,
		private readonly ProjectStore $projects,
		private readonly RoleStore $roles,
		private readonly UserAccessStore $access,
		private readonly PermissionEngine $engine,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
		private readonly ?SessionContext $session,
	)
		{
		}

	/**
	 * Everyone with a say in this project: own rows first, then inherited
	 * ones, each with where it comes from.
	 *
	 * @return list<array{userId:int, name:string, login:string, state:string, roleId:?int, role:?string, lifted:bool, via:string, inherited:bool, fromProjectId:int, fromProject:string}>
	 */
	public function members(int $projectId): array
		{
		$this->mustBeProject($projectId);
		$this->authorize('members.view', $projectId);

		$out = [];

		foreach ($this->access->everyone() as $person)
			{
			$m = $this->engine->membership($person['id'], $projectId);

			if ($m === null)
				{
				continue;
				}

			$role = $m['row']['roleId'] === null ? null : $this->engine->role($m['row']['roleId']);

			$out[] = [
				'userId'        => $person['id'],
				'name'          => $person['name'],
				'login'         => $person['login'],
				'state'         => $m['row']['state'],
				'roleId'        => $m['row']['roleId'],
				'role'          => $role['name'] ?? null,
				'lifted'        => $m['row']['lifted'],
				'via'           => $m['row']['via'],
				'inherited'     => $m['inherited'],
				'fromProjectId' => $m['fromProjectId'],
				'fromProject'   => $this->engine->project($m['fromProjectId'])['name'] ?? '',
			];
			}

		usort($out, static fn (array $a, array $b): int
			=> [(int) $a['inherited'], $a['name']] <=> [(int) $b['inherited'], $b['name']]);

		return $out;
		}

	/**
	 * People who left this project, or a project above it, and are no member
	 * here now (P7-Q13 A): the members page's "Left" list. `own` is true when
	 * the 'left' row is this project's (only those can be added back here).
	 * By name.
	 *
	 * @return list<array{userId:int, name:string, login:string, own:bool, fromProjectId:int, fromProject:string}>
	 */
	public function left(int $projectId): array
		{
		$this->mustBeProject($projectId);
		$this->authorize('members.view', $projectId);

		$out = [];

		foreach ($this->access->everyone() as $person)
			{
			$from = $this->engine->leftFrom($person['id'], $projectId);

			if ($from === null)
				{
				continue;
				}

			$out[] = [
				'userId'        => $person['id'],
				'name'          => $person['name'],
				'login'         => $person['login'],
				'own'           => $from === $projectId,
				'fromProjectId' => $from,
				'fromProject'   => $this->engine->project($from)['name'] ?? '',
				];
			}

		usort($out, static fn (array $a, array $b): int => [(int) !$a['own'], $a['name']] <=> [(int) !$b['own'], $b['name']]);

		return $out;
		}

	/**
	 * A project's name and place, for a page header: needs project.view here,
	 * or projects.join_any (an administrator must see what they may join).
	 *
	 * @return array{id:int, parentId:?int, name:string, visibility:string, parent:?string}
	 */
	public function summary(int $projectId): array
		{
		$project = $this->mustBeProject($projectId);

		if ($this->guard instanceof Permissions
			&& !$this->guard->can('project.view', $projectId)
			&& !$this->guard->can('projects.join_any'))
			{
			throw new Forbidden('You do not have permission to do that here.');
			}

		return $project + [
			'parent' => $project['parentId'] === null ? null : ($this->engine->project($project['parentId'])['name'] ?? null),
			];
		}

	/**
	 * The projects list for the temporary pages (replaced in C1): every
	 * project the person may see, and, for projects.join_any holders, every
	 * other project too, marked as joinable. In reading order.
	 *
	 * @return list<array{id:int, name:string, depth:int, visibility:string, visible:bool}>
	 */
	public function projectList(): array
		{
		if (!$this->guard instanceof Permissions)
			{
			throw new \LogicException('projectList() answers for the person making the request.');
			}

		$tree    = $this->projects->tree();
		$visible = array_flip($this->guard->visibleProjectIds());
		$all     = $this->guard->can('projects.join_any');
		$out     = [];

		foreach (ProjectStore::inOrder($tree, $all ? null : array_keys($visible)) as $p)
			{
			// C1: projects in the bin are listed only in the bin.
			if (ProjectTree::firstWith($tree, $p['id'], 'deletedAt') !== null)
				{
				continue;
				}

			$out[] = [
				'id'         => $p['id'],
				'name'       => $p['name'],
				'depth'      => $p['depth'],
				'visibility' => $p['visibility'],
				'visible'    => isset($visible[$p['id']]),
				];
			}

		return $out;
		}

	/**
	 * Whether the person logged in (not whom they act for) is a member of
	 * this project, directly or from a project above it. Decides whether
	 * "Join this project" is offered.
	 */
	public function isMember(int $projectId): bool
		{
		$me = $this->actorId();

		if ($me === null)
			{
			return false;
			}

		$m = $this->engine->membership($me, $projectId);

		return $m !== null && $m['row']['state'] === 'member';
		}

	/**
	 * The project roles, for the add and change-role controls. Names only;
	 * what each role allows is on the role editor (roles.manage).
	 *
	 * @return list<array{id:int, name:string}>
	 */
	public function projectRoles(): array
		{
		$out = [];

		foreach ($this->roles->all() as $r)
			{
			if ($r['scope'] === 'project')
				{
				$out[] = ['id' => $r['id'], 'name' => $r['name']];
				}
			}

		return $out;
		}

	/**
	 * Who the Add control lists (C1 Q8 C): active people who are not
	 * members here now and who already share a project with the person
	 * adding (as a member, directly or from a project above). users.manage
	 * holders see everyone. Anyone else is added by exact login name
	 * (addByLogin), so nobody browses strangers: in a team with clients, a
	 * Lead is never shown the other clients.
	 *
	 * "The person adding" is the one whose project rights apply: while
	 * acting for someone, the people that person shares projects with.
	 *
	 * @return list<array{id:int, name:string, login:string}>
	 */
	public function candidates(int $projectId): array
		{
		$this->mustBeProject($projectId);
		$this->authorize('members.manage', $projectId);

		$everyone = $this->guard instanceof ToolAccess || $this->guard->can('users.manage');
		$shared   = $everyone ? [] : $this->sharedWith($this->guard->projectSubjectId());
		$out      = [];
		$people   = $this->access->everyone();

		// E2 Part 5 (12-07): one load for everyone, not a query a person.
		$this->engine->prime(array_map(static fn (array $p): int => (int) $p['id'], array_filter($people, static fn (array $p): bool => $p['active'])));

		foreach ($people as $person)
			{
			if (!$person['active'] || (!$everyone && !isset($shared[$person['id']])))
				{
				continue;
				}

			$m = $this->engine->membership($person['id'], $projectId);

			if ($m === null || $m['row']['state'] !== 'member')
				{
				$out[] = ['id' => $person['id'], 'name' => $person['name'], 'login' => $person['login']];
				}
			}

		return $out;
		}

	/**
	 * Adds someone typed by exact login name (C1 Q8 C), with a role. An
	 * unknown name and an inactive one get the same answer. Every failed
	 * lookup is logged (member.lookup_failed), so repeated guessing shows up
	 * in the project's feed (C5). Known cost, recorded in the plan: this
	 * tells someone with members.manage whether a login name exists.
	 */
	public function addByLogin(int $projectId, string $login, int $roleId): void
		{
		$this->mustBeProject($projectId);
		$this->authorize('members.manage', $projectId);

		$want = LoginName::normalize($login);
		$id   = null;

		foreach ($this->access->everyone() as $person)
			{
			if ($person['active'] && $person['login'] === $want)
				{
				$id = $person['id'];
				}
			}

		if ($id === null)
			{
			$this->log()->record('member.lookup_failed', 'project', $projectId, $projectId, ['typed_length' => mb_strlen($login, 'UTF-8')]);

			throw new RoleRefused('No active person has that login name.');
			}

		$this->addChecked($projectId, $id, $roleId);
		}

	/**
	 * What members are shown about people who came in from outside (Q4 B,
	 * Q16 A, Q19a A): administrator joins, and entries by someone acting for
	 * another person who is not a member here. Newest first. C1 shows this on
	 * the project pages; B3 on the temporary members page.
	 *
	 * @return list<array{what:string, who:string, for:?string, at:string}>
	 */
	public function notices(int $projectId, int $limit = 20): array
		{
		$this->mustBeProject($projectId);
		$this->authorize('members.view', $projectId);

		$names = [];

		foreach ($this->access->everyone() as $p)
			{
			$names[$p['id']] = $p['name'];
			}

		$out = [];

		foreach ($this->log->forProject($projectId, 200) as $e)
			{
			if (!in_array($e['action'], ['member.admin_joined', 'acting_for.entered_project'], true))
				{
				continue;
				}

			$out[] = [
				'what' => $e['action'] === 'member.admin_joined' ? 'joined as administrator' : 'opened this ' . bfm_label('project', false, true) . ' while acting for someone',
				'who'  => $e['actor'] === null ? (string) $e['label'] : ($names[$e['actor']] ?? ('#' . $e['actor'])),
				'for'  => $e['for'] === null ? null : ($names[$e['for']] ?? ('#' . $e['for'])),
				'at'   => $e['at'],
				];

			if (count($out) >= $limit)
				{
				break;
				}
			}

		return $out;
		}

	// ============================================================ changes

	/**
	 * Adds someone from the Add control's list (or gives them a role here,
	 * replacing an inherited one). Only people candidates() lists: a forged
	 * id for anyone else is refused the same way as an unknown one, so
	 * trying ids cannot reveal who exists.
	 */
	public function add(int $projectId, int $userId, int $roleId): void
		{
		$this->mustBeProject($projectId);
		$this->authorize('members.manage', $projectId);

		if (!in_array($userId, array_column($this->candidates($projectId), 'id'), true))
			{
			throw new RoleRefused('No such active person on this site.');
			}

		$this->addChecked($projectId, $userId, $roleId);
		}

	private function addChecked(int $projectId, int $userId, int $roleId): void
		{
		$project = $this->mustBeProject($projectId);
		$this->mustBeActiveUser($userId);
		$role = $this->mustBeProjectRole($roleId);

		$this->change(function () use ($projectId, $userId, $roleId, $role, $project): void
			{
			$this->members->setMember($projectId, $userId, $roleId, 'added', $this->actorId());
			$this->log()->record('member.added', 'user', $userId, $projectId, ['project' => $project['name'], 'role' => $role['name']]);
			});
		}

	/** Changes the project role on the person's own row here, raising or lowering (Q18 A). */
	public function setRole(int $projectId, int $userId, int $roleId): void
		{
		$project = $this->mustBeProject($projectId);
		$this->authorize('members.manage', $projectId);
		$role = $this->mustBeProjectRole($roleId);
		$m    = $this->engine->membership($userId, $projectId);

		if ($m === null || $m['row']['state'] !== 'member')
			{
			throw new RoleRefused('That person has not joined this ' . bfm_label('project', false, true) . '.');
			}

		$from = $m['row']['roleId'] === null ? null : ($this->engine->role($m['row']['roleId'])['name'] ?? null);

		// E2 6d (finding 18, Danny's A): a lifted Limit was judged against
		// the role it was lifted on, by someone with roles.manage. A change
		// of role by anyone else brings the Limit back (logged), and an
		// Admin may lift it again; an Admin's own change keeps the lift.
		$keepLift = $this->mayLift();
		$lifted   = $m['row']['lifted'];

		$this->change(function () use ($projectId, $userId, $roleId, $role, $m, $from, $project, $keepLift, $lifted): void
			{
			if ($m['inherited'])
				{
				// A role of its own here, on top of what the parent gives.
				$this->members->setMember($projectId, $userId, $roleId, 'added', $this->actorId());

				if ($lifted && $keepLift)
					{
					$this->members->setLift($projectId, $userId, true, $m['row']['liftedBy']);
					}
				}
			else
				{
				$this->members->setRole($projectId, $userId, $roleId);

				if ($lifted && !$keepLift)
					{
					$this->members->setLift($projectId, $userId, false, null);
					}
				}

			$this->log()->record('member.role_changed', 'user', $userId, $projectId, [
				'project' => $project['name'],
				'from'    => $from,
				'to'      => $role['name'],
			]);

			if ($lifted && !$keepLift)
				{
				$this->log()->record('member.limit_restored', 'user', $userId, $projectId, [
					'project' => $project['name'],
					'because' => 'role_changed',
				]);
				}
			});
		}

	/** Whether this actor may lift a Limit (roles.manage, site-wide); a bin tool may. */
	private function mayLift(): bool
		{
		return !$this->guard instanceof Permissions || $this->guard->can('roles.manage');
		}

	/**
	 * Takes someone out of this project (and so its sub-projects, unless
	 * they were added to one directly). A row in a sub-project made only
	 * for a lift (via 'lift', finding 20, Danny's A) goes too, logged as a
	 * removal there. Returns how many sub-projects they stay in because
	 * they were added there on purpose (the page names them: keptBelow()).
	 */
	public function remove(int $projectId, int $userId): int
		{
		$project = $this->mustBeProject($projectId);
		$this->authorize('members.manage', $projectId);
		$m = $this->engine->membership($userId, $projectId);

		if ($m === null || $m['row']['state'] !== 'member')
			{
			throw new RoleRefused('That person has not joined this ' . bfm_label('project', false, true) . '.');
			}

		// Would they still come in from a project above if this one said nothing?
		$above = $project['parentId'] === null ? null : $this->engine->membership($userId, $project['parentId']);
		$fromAbove = $above !== null && $above['row']['state'] === 'member';

		$this->change(function () use ($projectId, $userId, $fromAbove, $project): void
			{
			if ($fromAbove)
				{
				$this->members->setRemoved($projectId, $userId, $this->actorId());
				}
			else
				{
				$this->members->setLeft($projectId, $userId, $this->actorId());
				}

			$this->log()->record('member.removed', 'user', $userId, $projectId, ['project' => $project['name'], 'excluded_from_parent' => $fromAbove]);

			$tree = $this->engine->projects();
			$rows = $this->members->forUser($userId);

			foreach ($rows as $pid => $row)
				{
				// Only where the lift rested on this membership: not below a
				// project where they were added on purpose (that one stays).
				if ($row['state'] === 'member' && $row['via'] === 'lift' && $this->isBelow($tree, $pid, $projectId)
					&& !$this->ownRowBetween($tree, $rows, $pid, $projectId))
					{
					$this->members->clear($pid, $userId);
					$this->log()->record('member.removed', 'user', $userId, $pid, [
						'project'   => $tree[$pid]['name'] ?? '',
						'lift_only' => true,
						'with'      => $project['name'],
					]);
					}
				}
			});

		return count($this->keptRows($projectId, $userId));
		}

	/**
	 * The sub-projects of $projectId where $userId is still a member by a
	 * row of their own added on purpose (after remove()): the names the
	 * reader may see, and how many others (finding 20's notice).
	 *
	 * @return array{names:list<string>, others:int}
	 */
	public function keptBelow(int $projectId, int $userId): array
		{
		$this->mustBeProject($projectId);
		$this->authorize('members.manage', $projectId);
		$tree   = $this->engine->projects();
		$names  = [];
		$others = 0;

		foreach ($this->keptRows($projectId, $userId) as $pid)
			{
			if (!$this->guard instanceof Permissions || $this->guard->can('project.view', $pid))
				{
				$names[] = (string) ($tree[$pid]['name'] ?? '');
				}
			else
				{
				$others++;
				}
			}

		return ['names' => $names, 'others' => $others];
		}

	/** @return list<int> sub-projects of $projectId holding a member row of $userId's own */
	private function keptRows(int $projectId, int $userId): array
		{
		$tree = $this->engine->projects();
		$out  = [];

		foreach ($this->members->forUser($userId) as $pid => $row)
			{
			if ($row['state'] === 'member' && $row['via'] !== 'lift' && $this->isBelow($tree, $pid, $projectId))
				{
				$out[] = $pid;
				}
			}

		return $out;
		}

	/**
	 * Whether a project strictly between $pid and its ancestor $top holds a
	 * row of the person's own other than a lift's.
	 *
	 * @param array<int, array<string,mixed>> $tree
	 * @param array<int, array{state:string, via:string}> $rows
	 */
	private function ownRowBetween(array $tree, array $rows, int $pid, int $top): bool
		{
		$seen = 0;

		for ($at = $tree[$pid]['parentId'] ?? null; $at !== null && $at !== $top && $seen < 64; $at = $tree[$at]['parentId'] ?? null, $seen++)
			{
			if (isset($rows[$at]) && $rows[$at]['via'] !== 'lift')
				{
				return true;
				}
			}

		return false;
		}

	/** @param array<int, array<string,mixed>> $tree */
	private function isBelow(array $tree, int $pid, int $ancestor): bool
		{
		$seen = 0;

		for ($at = $tree[$pid]['parentId'] ?? null; $at !== null && $seen < 64; $at = $tree[$at]['parentId'] ?? null, $seen++)
			{
			if ($at === $ancestor)
				{
				return true;
				}
			}

		return false;
		}

	/**
	 * Adds back someone who left this very project (P7-Q13 A), with the role
	 * chosen on the members page. Anyone without a 'left' row here (never
	 * here, back already, or left a project above) is refused the same way as
	 * an unknown person. Logged as an addition.
	 */
	public function addBack(int $projectId, int $userId, int $roleId): void
		{
		$this->mustBeProject($projectId);
		$this->authorize('members.manage', $projectId);
		$own = $this->members->forProject($projectId)[$userId] ?? null;

		if ($own === null || $own['state'] !== 'left' || $this->engine->membership($userId, $projectId) !== null)
			{
			throw new RoleRefused('No such active person on this site.');
			}

		$this->addChecked($projectId, $userId, $roleId);
		}

	/** Undoes a removal here: the person inherits from above again. */
	public function restore(int $projectId, int $userId): bool
		{
		$project = $this->mustBeProject($projectId);
		$this->authorize('members.manage', $projectId);
		$own = $this->members->forProject($projectId)[$userId] ?? null;

		if ($own === null || $own['state'] !== 'removed')
			{
			return false;
			}

		return $this->change(function () use ($projectId, $userId, $project): bool
			{
			$this->members->clear($projectId, $userId);
			$this->log()->record('member.restored', 'user', $userId, $projectId, ['project' => $project['name']]);

			return true;
			});
		}

	/**
	 * Lifts the person's Limit on this project (Q7 C). The page shows the
	 * warning before calling this. An inherited member gets a row of their
	 * own here first, with the same role, so the lift stays on this project
	 * and the ones inside it.
	 */
	public function liftLimit(int $projectId, int $userId): void
		{
		$project = $this->mustBeProject($projectId);
		$this->authorizeSite('roles.manage');
		$m = $this->engine->membership($userId, $projectId);

		if ($m === null || $m['row']['state'] !== 'member' || $m['row']['roleId'] === null)
			{
			throw new RoleRefused('A Limit can only be lifted for someone who has joined this ' . bfm_label('project', false, true) . '.');
			}

		if ($m['row']['lifted'] && !$m['inherited'])
			{
			return;
			}

		$this->change(function () use ($projectId, $userId, $m, $project): void
			{
			if ($m['inherited'])
				{
				// 'lift' (finding 20): a row only for the lift, which goes
				// when the person is removed from the project above.
				$this->members->setMember($projectId, $userId, (int) $m['row']['roleId'], 'lift', $this->actorId());
				}

			$this->members->setLift($projectId, $userId, true, $this->actorId());
			$this->log()->record('member.limit_lifted', 'user', $userId, $projectId, ['project' => $project['name']]);
			});
		}

	public function restoreLimit(int $projectId, int $userId): bool
		{
		$project = $this->mustBeProject($projectId);
		$this->authorizeSite('roles.manage');
		$own = $this->members->forProject($projectId)[$userId] ?? null;

		if ($own === null || !$own['lifted'])
			{
			return false;
			}

		return $this->change(function () use ($projectId, $userId, $project, $own): bool
			{
			if ($own['via'] === 'lift')
				{
				// The row was only for the lift: they inherit again.
				$this->members->clear($projectId, $userId);
				}
			else
				{
				$this->members->setLift($projectId, $userId, false, null);
				}

			$this->log()->record('member.limit_restored', 'user', $userId, $projectId, ['project' => $project['name']]);

			return true;
			});
		}

	public function setVisibility(int $projectId, string $visibility): bool
		{
		$project = $this->mustBeProject($projectId);
		$this->authorize('project.edit', $projectId);

		if (!in_array($visibility, ['members', 'open'], true))
			{
			throw new RoleRefused('Choose who can see it: ' . bfm_label('member', true, true) . ' only, or open.');
			}

		// C1 rule 9: project.edit stays on while archived (to unarchive), but
		// nothing else about an archived project changes.
		if (ProjectTree::firstWith($this->engine->projects(), $projectId, 'archivedAt') !== null)
			{
			throw new RoleRefused('This ' . bfm_label('project', false, true) . ' is archived. Unarchive it to change who can see it.');
			}

		if ($project['visibility'] === $visibility)
			{
			return false;
			}

		return $this->change(function () use ($projectId, $visibility, $project): bool
			{
			$this->projects->setVisibility($projectId, $visibility);
			$this->log()->record('project.visibility_changed', 'project', $projectId, $projectId, [
				'from' => $project['visibility'],
				'to'   => $visibility,
			]);

			return true;
			});
		}

	/**
	 * An administrator adds themselves (Q4 B; the Owner too, Q16 A). Shown
	 * to the project's members as an admin join.
	 */
	public function join(int $projectId, int $roleId): void
		{
		$project = $this->mustBeProject($projectId);
		$this->authorizeSite('projects.join_any');

		// Joining is an administrator adding themselves. While acting for
		// someone it would be logged "for" them, which is not what happened.
		if ($this->guard instanceof Permissions && $this->guard->actingFor() !== null)
			{
			throw new RoleRefused('Stop acting for someone before joining any ' . bfm_label('project', false, true) . ' yourself.');
			}

		$me = $this->actorId();

		if ($me === null)
			{
			throw new RoleRefused('Joining needs a logged-in person.');
			}

		$m = $this->engine->membership($me, $projectId);

		if ($m !== null && $m['row']['state'] === 'member')
			{
			throw new RoleRefused('You have already joined this ' . bfm_label('project', false, true) . '.');
			}

		$role = $this->mustBeProjectRole($roleId);

		$this->change(function () use ($projectId, $me, $roleId, $role, $project): void
			{
			$this->members->setMember($projectId, $me, $roleId, 'admin_join', $me);
			$this->log()->record('member.admin_joined', 'user', $me, $projectId, ['project' => $project['name'], 'role' => $role['name']]);
			});
		}

	/**
	 * A project, for bin/add-project.php only (project pages are C1). The
	 * creator becomes its Lead (the starting 'lead' role).
	 */
	public function create(string $name, ?int $parentId, int $creatorId, string $visibility = 'members'): int
		{
		if (!$this->guard instanceof ToolAccess)
			{
			throw new \LogicException('Projects are created by pages from C1; in B3 only bin/add-project.php makes them.'); // word: for developers
			}

		$name = trim($name);

		if ($name === '' || mb_strlen($name, 'UTF-8') > 150)
			{
			throw new RoleRefused('The ' . bfm_label('project', false, true) . '\'s name is 1 to 150 characters.');
			}

		if ($parentId !== null)
			{
			$this->mustBeProject($parentId);
			}

		$this->mustBeActiveUser($creatorId);
		$lead = $this->roles->idForKey('lead');

		if ($lead === null)
			{
			throw new RoleRefused('The starting Lead role has been deleted; add the creator by hand.');
			}

		return $this->change(function () use ($name, $parentId, $creatorId, $visibility, $lead): int
			{
			$id = $this->projects->create($name, $parentId, $creatorId, $visibility);
			$this->members->setMember($id, $creatorId, $lead, 'added', null);
			$this->log()->record('project.created', 'project', $id, $id, ['name' => $name, 'parent' => $parentId, 'visibility' => $visibility], $name);
			$this->log()->record('member.added', 'user', $creatorId, $id, ['project' => $name, 'role' => 'Lead']);

			return $id;
			});
		}

	// ============================================================ helpers

	/**
	 * People who are members, directly or from above, of any project $userId
	 * is a member of (projects in the bin do not count). Keyed by user id.
	 *
	 * @return array<int, true>
	 */
	private function sharedWith(?int $userId): array
		{
		if ($userId === null)
			{
			return [];
			}

		$tree = $this->engine->projects();
		$mine = [];

		foreach (array_keys($tree) as $pid)
			{
			if (ProjectTree::firstWith($tree, $pid, 'deletedAt') !== null)
				{
				continue;
				}

			$m = $this->engine->membership($userId, $pid);

			if ($m !== null && $m['row']['state'] === 'member')
				{
				$mine[] = $pid;
				}
			}

		$out = [];

		foreach ($this->access->everyone() as $person)
			{
			foreach ($mine as $pid)
				{
				$m = $this->engine->membership($person['id'], $pid);

				if ($m !== null && $m['row']['state'] === 'member')
					{
					$out[$person['id']] = true;
					break;
					}
				}
			}

		return $out;
		}

	private function authorize(string $permission, int $projectId): void
		{
		if ($this->guard instanceof Permissions)
			{
			$this->guard->require($permission, $projectId);
			}
		}

	private function authorizeSite(string $permission): void
		{
		if ($this->guard instanceof Permissions)
			{
			$this->guard->require($permission);
			}
		}

	private function log(): ActivityLog
		{
		return $this->guard instanceof ToolAccess ? $this->log->withLabel($this->guard->label) : $this->log;
		}

	private function actorId(): ?int
		{
		if ($this->guard instanceof ToolAccess || $this->session === null || !$this->session->isResolved())
			{
			return null;
			}

		return $this->session->user()?->id;
		}

	/**
	 * @template T
	 * @param callable(): T $work
	 * @return T
	 */
	private function change(callable $work): mixed
		{
		$result = $this->transaction->run($work);
		$this->engine->forget();

		return $result;
		}

	/** @return array{id:int, parentId:?int, name:string, visibility:string} */
	private function mustBeProject(int $projectId): array
		{
		$project = $this->engine->project($projectId);

		if ($project === null)
			{
			throw new RoleRefused('No such ' . bfm_label('project', false, true) . '.');
			}

		return $project;
		}

	private function mustBeActiveUser(int $userId): void
		{
		$facts = $this->access->facts($userId);

		if ($facts === null || !$facts['active'])
			{
			throw new RoleRefused('No such active person on this site.');
			}
		}

	/** @return array{id:int, scope:string, key:?string, name:string, description:?string, position:int, permissions:list<string>} */
	private function mustBeProjectRole(int $roleId): array
		{
		$role = $this->roles->find($roleId);

		if ($role === null || $role['scope'] !== 'project')
			{
			throw new RoleRefused('No such ' . bfm_label('project', false, true) . ' role.');
			}

		return $role;
		}
	}
