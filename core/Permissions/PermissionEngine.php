<?php
declare(strict_types=1);

namespace Bfm\Core\Permissions;

use Bfm\Core\Error\Logger;
use Bfm\Core\Projects\MembershipStore;
use Bfm\Core\Projects\ProjectStore;
use Bfm\Core\Projects\ProjectTree;

/**
 * The one place that decides "may person U do P, here?" and says why
 * (B3-BUILDPLAN.md section 5).
 *
 * decide() returns the answer and the steps that led to it. can() in
 * Permissions and the "why" page both call decide(), so the page can never
 * disagree with the check.
 *
 * Rules, in order:
 *   1  unknown permission -> no (logged as a bug); wrong scope -> LogicException
 *   2  no such person, or deactivated -> no
 *   3  (acting for: Permissions picks which person to ask about)
 *   4  site permission: Owner -> yes; else yes if any site role holds it
 *   5  membership: the project's own row for U, else its parent's, and so on
 *      up; the first row found decides. 'removed' -> not a member.
 *      A 'left' row (someone taken out of a project they joined directly,
 *      M2 P7-Q13 A) is passed over as if it were not there: it decides
 *      nothing (leftFrom() finds it, for naming only)
 *   6  member: yes if the project role holds P and (the row's Limit is lifted,
 *      or U's Limit allows P). Not a member: no project permission at all,
 *      Owner and Admin included (Q4 B, Q16 A)
 *   7  open projects: a non-member with projects.see_open gets the "see"
 *      permissions, within their Limit, when the project and every project
 *      above it is open. Someone 'removed' does not.
 *   8  (C1) in the bin, the project or one above it: every project
 *      permission is no, except project.delete, which then follows rules
 *      5-7 (so the right person can restore it)
 *   9  (C1) archived, the project or one above it: only the "see"
 *      permissions, project.edit (to unarchive) and project.delete (to
 *      delete or move) follow rules 5-7; everything else is no. Items in
 *      an archived project are read-only through this rule alone.
 *   Rules 8 and 9 are checked before membership, so they hold for
 *   everyone, Owner included.
 *
 * Everything is loaded once per request and answered from memory. Nothing
 * is kept between requests, so a change applies on the next page load.
 *
 * The steps are sentence patterns (M1 Part 14 step 24h): where one names
 * the site's words it holds placeholders ({project}, {projects}, {members}),
 * as the log's lines do, and whoever shows a step to a person fills it with
 * Words::fill() for the project asked about (AccessReport, the why page;
 * ModuleReactionJob's refusal). decide() runs on every permission check, so
 * it asks for no word itself.
 *
 * Machinery: it can answer about anyone, so it is never on Deps. Pages get
 * Permissions, which asks only about the person making the request.
 */
final class PermissionEngine
	{
	/** @var array<int, array{id:int, scope:string, key:?string, name:string, description:?string, position:int, permissions:list<string>}>|null */
	private ?array $roles = null;

	/** @var array<int, array{id:int, parentId:?int, name:string, visibility:string}>|null */
	private ?array $tree = null;

	/** @var array<int, array{id:int, active:bool, owner:bool, limitId:?int, siteRoleIds:list<int>}|null> */
	private array $facts = [];

	/** @var array<int, array<int, array{projectId:int, state:string, roleId:?int, lifted:bool, liftedBy:?int, liftedAt:?string, via:string}>> */
	private array $rows = [];

	public function __construct(
		private readonly PermissionRegistry $registry,
		private readonly RoleStore $roleStore,
		private readonly UserAccessStore $access,
		private readonly ProjectStore $projects,
		private readonly MembershipStore $members,
		private readonly Logger $logger,
	)
		{
		}

	public function registry(): PermissionRegistry
		{
		return $this->registry;
		}

	/**
	 * A copy that answers as if the project tree were $tree: the move
	 * review's "after" (C1 Q6 A). Never saved; roles, people and memberships
	 * are the same as this one's.
	 *
	 * @param array<int, array<string,mixed>> $tree as ProjectStore::tree() returns
	 */
	public function withTree(array $tree): self
		{
		$copy       = clone $this;
		$copy->tree = $tree;

		return $copy;
		}

	/**
	 * The whole tree this engine answers from (binned and archived projects
	 * included).
	 *
	 * @return array<int, array<string,mixed>>
	 */
	public function projects(): array
		{
		return $this->tree();
		}

	/**
	 * The answer, and the steps that decided it, in plain words.
	 *
	 * @return array{allowed:bool, steps:list<string>}
	 */
	public function decide(int $userId, string $permission, ?int $projectId = null): array
		{
		// ---------------------------------------------------------- rule 1
		$scope = $this->registry->scopeOf($permission);

		if ($scope === null)
			{
			$this->logger->log('warning', 'Permission check for an unregistered name (answered no).', ['permission' => $permission]);

			return self::no(["\"{$permission}\" is not a permission anything has registered, so the answer is no."]); // word: a permission's name, for developers
			}

		if ($scope === PermissionRegistry::SITE && $projectId !== null)
			{
			throw new \LogicException("{$permission} is site-wide; ask without a project."); // word: for developers
			}

		if ($scope === PermissionRegistry::PROJECT && $projectId === null)
			{
			throw new \LogicException("{$permission} is a project permission; ask with a project."); // word: for developers
			}

		// ---------------------------------------------------------- rule 2
		$facts = $this->facts($userId);

		if ($facts === null)
			{
			return self::no(['No such person on this site.']);
			}

		if (!$facts['active'])
			{
			return self::no(['This person is deactivated.']);
			}

		// ---------------------------------------------------------- rule 4
		if ($scope === PermissionRegistry::SITE)
			{
			return $this->decideSite($facts, $permission);
			}

		return $this->decideProject($facts, $permission, (int) $projectId);
		}

	public function allows(int $userId, string $permission, ?int $projectId = null): bool
		{
		return $this->decide($userId, $permission, $projectId)['allowed'];
		}

	/**
	 * Projects a person may see (project.view), in tree order. Every list of
	 * projects or sub-projects goes through this (Q9 C + Q11 C: it is the
	 * only thing keeping hidden work hidden).
	 *
	 * @return list<int>
	 */
	public function visibleProjectIds(int $userId): array
		{
		$out = [];

		foreach ($this->tree() as $id => $project)
			{
			if ($this->allows($userId, 'project.view', $id))
				{
				$out[] = $id;
				}
			}

		return $out;
		}

	/**
	 * A person's effective membership of a project: the row that decides
	 * (rule 5) and where it sits, or null when no project in the chain has
	 * a row for them.
	 *
	 * @return array{row:array{projectId:int, state:string, roleId:?int, lifted:bool, liftedBy:?int, liftedAt:?string, via:string}, fromProjectId:int, inherited:bool}|null
	 */
	public function membership(int $userId, int $projectId): ?array
		{
		$rows = $this->rowsFor($userId);
		$tree = $this->tree();
		$seen = [];
		$at   = $projectId;

		while ($at !== null && isset($tree[$at]) && !isset($seen[$at]))
			{
			$seen[$at] = true;

			if (isset($rows[$at]) && $rows[$at]['state'] !== 'left')
				{
				return ['row' => $rows[$at], 'fromProjectId' => $at, 'inherited' => $at !== $projectId];
				}

			$at = $tree[$at]['parentId'];
			}

		return null;
		}

	/**
	 * Where a person who is no member of a project left it (P7-Q13 A): the
	 * nearest project, this one or one above, holding their 'left' row, or
	 * null. Only when membership() finds nothing: someone who is a member, or
	 * removed, is named by that. For names and the members page's "Left"
	 * list; never a permission.
	 */
	public function leftFrom(int $userId, int $projectId): ?int
		{
		if ($this->membership($userId, $projectId) !== null)
			{
			return null;
			}

		$rows = $this->rowsFor($userId);
		$tree = $this->tree();
		$seen = [];
		$at   = $projectId;

		while ($at !== null && isset($tree[$at]) && !isset($seen[$at]))
			{
			$seen[$at] = true;

			if (isset($rows[$at]))
				{
				return $at;
				}

			$at = $tree[$at]['parentId'];
			}

		return null;
		}

	/** @return array{id:int, scope:string, key:?string, name:string, description:?string, position:int, permissions:list<string>}|null */
	public function role(int $roleId): ?array
		{
		return $this->roles()[$roleId] ?? null;
		}

	/** @return array{id:int, parentId:?int, name:string, visibility:string}|null */
	public function project(int $projectId): ?array
		{
		return $this->tree()[$projectId] ?? null;
		}

	/** @return array{id:int, active:bool, owner:bool, limitId:?int, siteRoleIds:list<int>}|null */
	public function facts(int $userId): ?array
		{
		if (!array_key_exists($userId, $this->facts))
			{
			$this->facts[$userId] = $this->access->facts($userId);
			}

		return $this->facts[$userId];
		}

	/**
	 * Loads what decide() reads about each of these people in three queries, so a
	 * page that asks about a list of people (a gradebook's "add everyone", 30 pupils)
	 * does not ask three queries a person (E2 Part 5, 12-07). Answers are the same
	 * as without it; people already loaded are left as they are.
	 *
	 * @param list<int> $userIds
	 */
	public function prime(array $userIds): void
		{
		$facts = array_values(array_filter(array_map('intval', $userIds), fn (int $id): bool => $id > 0 && !array_key_exists($id, $this->facts)));
		$rows  = array_values(array_filter(array_map('intval', $userIds), fn (int $id): bool => $id > 0 && !isset($this->rows[$id])));

		if (count($facts) > 1)
			{
			$this->facts = $this->access->factsMany($facts) + $this->facts;
			}

		if (count($rows) > 1)
			{
			$this->rows = $this->members->forUsers($rows) + $this->rows;
			}
		}

	/**
	 * Drops what this request has loaded, so the next answer reads the
	 * database again. For services that have just changed something and
	 * answer again in the same request, and for self-tests.
	 */
	public function forget(): void
		{
		$this->roles = null;
		$this->tree  = null;
		$this->facts = [];
		$this->rows  = [];
		}

	// ---------------------------------------------------------- site rule

	/**
	 * @param array{id:int, active:bool, owner:bool, limitId:?int, siteRoleIds:list<int>} $facts
	 * @return array{allowed:bool, steps:list<string>}
	 */
	private function decideSite(array $facts, string $permission): array
		{
		if ($facts['owner'])
			{
			return self::yes(['Owner: passes every site-wide check.']);
			}

		$giving = [];
		$held   = [];

		foreach ($facts['siteRoleIds'] as $roleId)
			{
			$role = $this->role($roleId);

			if ($role === null)
				{
				continue;
				}

			$held[] = $role['name'];

			if (in_array($permission, $role['permissions'], true))
				{
				$giving[] = $role['name'];
				}
			}

		if ($giving !== [])
			{
			return self::yes([self::names('Site role', $giving) . ' gives it.']);
			}

		return self::no([
			$held === []
				? 'They have no site roles.'
				: 'None of their site roles (' . implode(', ', $held) . ') gives it.',
			]);
		}

	// ------------------------------------------------------- project rule

	/**
	 * @param array{id:int, active:bool, owner:bool, limitId:?int, siteRoleIds:list<int>} $facts
	 * @return array{allowed:bool, steps:list<string>}
	 */
	private function decideProject(array $facts, string $permission, int $projectId): array
		{
		$project = $this->project($projectId);

		if ($project === null)
			{
			return self::no(['No such {project} on this site.']);
			}

		// ---------------------------------------------------- rules 8 and 9
		$note   = null;
		$binned = ProjectTree::firstWith($this->tree(), $projectId, 'deletedAt');

		if ($binned !== null)
			{
			// The {project} above is not named (E2 security review 6c, R-P4): the why page may be read by someone who cannot see it.
			$where = $binned === $projectId ? 'In the bin' : 'In the bin with the {project} above it';

			if ($permission !== 'project.delete')
				{
				return self::no(["{$where}: nothing is allowed there except restoring it."]);
				}

			$note = "{$where}: only restoring is allowed.";
			}
		else
			{
			$archived = ProjectTree::firstWith($this->tree(), $projectId, 'archivedAt');

			if ($archived !== null)
				{
				$where = $archived === $projectId ? 'Archived' : 'Archived (inside an archived {project} above it)';
				$open  = array_merge($this->registry->viewNames(), ['project.edit', 'project.delete']);

				if (!in_array($permission, $open, true))
					{
					return self::no(["{$where}: only seeing, unarchiving, deleting and moving are allowed."]);
					}

				$note = "{$where}: only seeing, unarchiving, deleting and moving are allowed.";
				}
			}

		$result = $this->decideMembership($facts, $permission, $projectId);

		if ($note !== null)
			{
			array_unshift($result['steps'], $note);
			}

		return $result;
		}

	/**
	 * Rules 5-7.
	 *
	 * @param array{id:int, active:bool, owner:bool, limitId:?int, siteRoleIds:list<int>} $facts
	 * @return array{allowed:bool, steps:list<string>}
	 */
	private function decideMembership(array $facts, string $permission, int $projectId): array
		{
		$membership = $this->membership($facts['id'], $projectId);

		// ---------------------------------------------------- rule 5 and 6
		if ($membership !== null && $membership['row']['state'] === 'member')
			{
			$row   = $membership['row'];
			$role  = $row['roleId'] === null ? null : $this->role($row['roleId']);
			// Patterns (see the header); no "a" or "an" before a placeholder (P14-Q3 A).
			$where = $membership['inherited']
				? 'of "' . $this->projectName($membership['fromProjectId']) . '", which this {project} is inside'
				: 'of this {project}';

			if ($role === null)
				{
				return self::no(["One of the {members} {$where}, but with no {project} role."]);
				}

			$steps = ["One of the {members} {$where}, with the {project} role \"{$role['name']}\"."];

			if (!in_array($permission, $role['permissions'], true))
				{
				$steps[] = "The {project} role \"{$role['name']}\" does not give it.";
				return self::no($steps);
				}

			$steps[] = "The {project} role \"{$role['name']}\" gives it.";

			if ($row['lifted'])
				{
				$steps[] = 'Their Limit is lifted on "' . $this->projectName($membership['fromProjectId']) . '"'
					. ($row['liftedAt'] !== null ? ' (since ' . $row['liftedAt'] . ' UTC)' : '') . ', so it does not apply.';

				return self::yes($steps);
				}

			return $this->withinLimit($facts, $permission, $steps);
			}

		if ($membership !== null)
			{
			// 'removed': excluded here, open or not.
			return self::no([
				'Removed from "' . $this->projectName($membership['fromProjectId']) . '"'
				. ($membership['inherited'] ? ', which this {project} is inside.' : '.'),
				]);
			}

		// --------------------------------------------------------- rule 7
		$steps = ['Not among the {members} of this {project} or any {project} above it.'];

		if (!in_array($permission, $this->registry->viewNames(), true))
			{
			if ($facts['owner'] || $this->siteGives($facts, 'projects.join_any'))
				{
				$steps[] = 'Administrators join the {project} to work in it; joining is shown to its {members}.';
				}

			return self::no($steps);
			}

		$closed = $this->firstMembersOnly($projectId);

		if ($closed !== null)
			{
			$steps[] = $closed === $projectId
				? 'The {project} is open only to its {members}.'
				: 'It sits inside the {project} above it that is open only to its {members}.';

			return self::no($steps);
			}

		if (!$facts['owner'] && !$this->siteGives($facts, 'projects.see_open'))
			{
			$steps[] = 'The {project} is open, but none of their site roles gives "'
				. (string) ($this->registry->get('projects.see_open')['label'] ?? 'projects.see_open') . '".'; // word: a permission's name, when it has no label
			return self::no($steps);
			}

		$steps[] = 'The {project} and every {project} above it are open, and they may see open {projects}.';

		return $this->withinLimit($facts, $permission, $steps);
		}

	/**
	 * @param array{id:int, active:bool, owner:bool, limitId:?int, siteRoleIds:list<int>} $facts
	 * @param list<string> $steps
	 * @return array{allowed:bool, steps:list<string>}
	 */
	private function withinLimit(array $facts, string $permission, array $steps): array
		{
		// "An Owner's Limit is always Full" (plan section 2), made
		// unbreakable: no Limit applies to an Owner at all, so renaming,
		// editing or deleting the Full row can never narrow an Owner.
		if ($facts['owner'])
			{
			$steps[] = 'Owner: no Limit applies.';
			return self::yes($steps);
			}

		$limit = $facts['limitId'] === null ? null : $this->role($facts['limitId']);

		if ($limit === null || $limit['scope'] !== 'limit')
			{
			$steps[] = 'They have no Limit set, so nothing inside any {project} is allowed.';
			return self::no($steps);
			}

		if (in_array($permission, $limit['permissions'], true))
			{
			$steps[] = "Their Limit \"{$limit['name']}\" allows it.";
			return self::yes($steps);
			}

		$steps[] = "Their Limit \"{$limit['name']}\" does not allow it.";

		return self::no($steps);
		}

	/**
	 * @param array{id:int, active:bool, owner:bool, limitId:?int, siteRoleIds:list<int>} $facts
	 */
	private function siteGives(array $facts, string $permission): bool
		{
		return $this->decideSite($facts, $permission)['allowed'];
		}

	/** The nearest project at or above $projectId that is members-only, or null. */
	private function firstMembersOnly(int $projectId): ?int
		{
		$tree = $this->tree();
		$seen = [];
		$at   = $projectId;

		while ($at !== null && isset($tree[$at]) && !isset($seen[$at]))
			{
			$seen[$at] = true;

			if ($tree[$at]['visibility'] !== 'open')
				{
				return $at;
				}

			$at = $tree[$at]['parentId'];
			}

		return null;
		}

	// ------------------------------------------------------------ loading

	/** @return array<int, array{id:int, scope:string, key:?string, name:string, description:?string, position:int, permissions:list<string>}> */
	private function roles(): array
		{
		return $this->roles ??= $this->roleStore->all();
		}

	/** @return array<int, array{id:int, parentId:?int, name:string, visibility:string}> */
	private function tree(): array
		{
		return $this->tree ??= $this->projects->tree();
		}

	/** @return array<int, array{projectId:int, state:string, roleId:?int, lifted:bool, liftedBy:?int, liftedAt:?string, via:string}> */
	private function rowsFor(int $userId): array
		{
		return $this->rows[$userId] ??= $this->members->forUser($userId);
		}

	private function projectName(int $projectId): string
		{
		return $this->tree()[$projectId]['name'] ?? ('#' . $projectId);
		}

	/** @param list<string> $names */
	private static function names(string $what, array $names): string
		{
		$quoted = array_map(static fn (string $n): string => '"' . $n . '"', $names);

		return count($names) === 1
			? "{$what} {$quoted[0]}"
			: "{$what}s " . implode(' and ', $quoted);
		}

	/**
	 * @param list<string> $steps
	 * @return array{allowed:bool, steps:list<string>}
	 */
	private static function yes(array $steps): array
		{
		return ['allowed' => true, 'steps' => $steps];
		}

	/**
	 * @param list<string> $steps
	 * @return array{allowed:bool, steps:list<string>}
	 */
	private static function no(array $steps): array
		{
		return ['allowed' => false, 'steps' => $steps];
		}
	}
