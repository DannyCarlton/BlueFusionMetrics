<?php
declare(strict_types=1);

namespace Bfm\Core\Permissions;

use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Projects\MembershipStore;
use Bfm\Core\Projects\ProjectStore;

/**
 * "What can this person do, and why" (B3-BUILDPLAN.md section 10), for the
 * /admin/access page, via Deps::access().
 *
 *   mayViewOthers()          roles.manage: any person's answers
 *   people()                 the person picker (just me without roles.manage)
 *   projects()               the project picker
 *   report($userId, $pid)    every permission, yes or no, with the steps
 *
 * Anyone may see their own answers; anyone else's needs roles.manage. The
 * answers come from PermissionEngine::decide(), the same code path as
 * Permissions::can(), so the page cannot disagree with the check.
 *
 * A report is about the person asked for, never "whom I act for": acting
 * for someone changes whose rights a check uses, not whose page this is.
 *
 * Project picker: with roles.manage, every project (an administrator needs
 * the names to join one, Q4 B); without it, only the projects the person
 * may see (rule 7: a hidden project's name never leaks).
 *
 * Read-only: it changes nothing. Changes on the page go through RoleService.
 *
 * MODULES (M1 Part 13 step 23d, P13-Q8 A and Q9 A): report() also carries
 * `modules`, one line per owned table of each module on here, worked out by
 * OwnerRule for the person the page is about (for the chosen project when
 * there is one; projects the reader may not see counted, not named), and
 * `notShown`, one line per module on the site not working here. Both come
 * from the $modules closure (ModuleWhy, core/services.php), which never
 * throws: a fault there is logged and read as `modulesFault`, and the rest
 * of the page still answers. Without the closure (a tool), both are [].
 */
final class AccessReport
	{
	public function __construct(
		private readonly Permissions $permissions,
		private readonly PermissionEngine $engine,
		private readonly RoleStore $roles,
		private readonly UserAccessStore $access,
		private readonly UserLinkStore $links,
		private readonly MembershipStore $members,
		private readonly ProjectStore $projects,
		private readonly SessionContext $session,
		/** @var (\Closure(int, ?int, int, \Closure(int):string): array{modules:list<array<string,string>>, notShown:list<array<string,string>>, fault:bool})|null */
		private readonly ?\Closure $modules = null,
	)
		{
		}

	public function me(): int
		{
		$user = $this->session->user();

		if ($user === null)
			{
			throw new \LogicException('The access page needs a logged-in user: is the route inside RequireLogin?');
			}

		return $user->id;
		}

	public function mayViewOthers(): bool
		{
		return $this->permissions->can('roles.manage');
		}

	/** @return list<array{id:int, login:string, name:string, active:bool, owner:bool, limitId:?int}> */
	public function people(): array
		{
		$everyone = $this->access->everyone();

		if ($this->mayViewOthers())
			{
			return $everyone;
			}

		$me = $this->me();

		return array_values(array_filter($everyone, static fn (array $p): bool => $p['id'] === $me));
		}

	/** @return list<array{id:int, parentId:?int, name:string, visibility:string, depth:int}> */
	public function projects(): array
		{
		$tree = $this->projects->tree();

		if ($this->mayViewOthers())
			{
			return ProjectStore::inOrder($tree);
			}

		return ProjectStore::inOrder($tree, $this->engine->visibleProjectIds($this->me()));
		}

	/**
	 * @return array{
	 *   person: array{id:int, name:string, login:string, active:bool, owner:bool},
	 *   siteRoleIds: list<int>, siteRoles: list<string>, limitId: ?int, limit: ?string,
	 *   site: list<array{name:string, label:string, allowed:bool, steps:list<string>}>,
	 *   project: ?array{id:int, name:string, rows: list<array{name:string, label:string, allowed:bool, steps:list<string>}>},
	 *   responsibleFor: list<string>, responsiblePeople: list<string>,
	 *   lifts: list<array{project:string, by:string, at:?string}>,
	 *   siteChoices: list<array{id:int, name:string}>, limitChoices: list<array{id:int, name:string}>,
	 *   modules: list<array{module:string, moduleName:string, table:string, label:string, text:string}>,
	 *   notShown: list<array{module:string, name:string, why:string, text:string}>, modulesFault: bool
	 * }
	 */
	public function report(int $userId, ?int $projectId): array
		{
		if ($userId !== $this->me() && !$this->mayViewOthers())
			{
			throw new Forbidden('You can see only your own answers here.');
			}

		$people = [];

		foreach ($this->access->everyone() as $p)
			{
			$people[$p['id']] = $p;
			}

		if (!isset($people[$userId]))
			{
			throw new RoleRefused('No such person on this site.');
			}

		if ($projectId !== null && !in_array($projectId, array_column($this->projects(), 'id'), true))
			{
			// One the reader may not pick: the account's word, never its kind's.
			throw new RoleRefused('No such ' . bfm_label('project', false, true, \Bfm\Core\Words\Words::ACCOUNT) . '.');
			}

		$facts    = $this->engine->facts($userId);
		$roles    = $this->roles->all();
		$registry = $this->engine->registry();
		$nameOf   = static fn (int $id): string => $people[$id]['name'] ?? ('#' . $id);

		$rows = function (string $scope, ?int $pid) use ($registry, $userId): array
			{
			$out = [];

			foreach ($registry->names($scope) as $name)
				{
				$d = $this->engine->decide($userId, $name, $pid);

				// The engine's steps are patterns (M1 Part 14 step 24h): filled for the chosen
				// project's kind, or with the account's own word for site permissions.
				$out[] = [
					'name'    => $name,
					'label'   => (string) ($registry->get($name)['label'] ?? $name),
					'allowed' => $d['allowed'],
					'steps'   => array_map(static fn (string $s): string => \Bfm\Core\Words\Words::fill($s, $pid ?? \Bfm\Core\Words\Words::ACCOUNT),
						$d['steps']),
					];
				}

			return $out;
			};

		$lifts = [];

		foreach ($this->members->forUser($userId) as $pid => $row)
			{
			if ($row['lifted'])
				{
				$lifts[] = [
					'project' => $this->engine->project($pid)['name'] ?? ('#' . $pid),
					'by'      => $row['liftedBy'] === null ? 'a command-line tool' : $nameOf($row['liftedBy']),
					'at'      => $row['liftedAt'],
					];
				}
			}

		$choices = static function (string $scope) use ($roles): array
			{
			$out = [];

			foreach ($roles as $r)
				{
				if ($r['scope'] === $scope)
					{
					$out[] = ['id' => $r['id'], 'name' => $r['name']];
					}
				}

			return $out;
			};

		$p    = $people[$userId];
		$mods = $this->modules === null ? ['modules' => [], 'notShown' => [], 'fault' => false]
			: ($this->modules)($userId, $projectId, $this->me(), $nameOf);

		return [
			'person'            => ['id' => $p['id'], 'name' => $p['name'], 'login' => $p['login'], 'active' => $p['active'], 'owner' => $p['owner']],
			'siteRoleIds'       => $facts['siteRoleIds'] ?? [],
			'siteRoles'         => array_map(static fn (int $id): string => $roles[$id]['name'] ?? ('#' . $id), $facts['siteRoleIds'] ?? []),
			'limitId'           => $facts['limitId'] ?? null,
			'limit'             => ($facts['limitId'] ?? null) === null ? null : ($roles[$facts['limitId']]['name'] ?? null),
			'site'              => $rows(PermissionRegistry::SITE, null),
			'project'           => $projectId === null ? null : [
				'id'   => $projectId,
				'name' => $this->engine->project($projectId)['name'] ?? ('#' . $projectId),
				'rows' => $rows(PermissionRegistry::PROJECT, $projectId),
				],
			'responsibleFor'    => array_map($nameOf, $this->links->responsibleFor($userId)),
			'responsiblePeople' => array_map($nameOf, $this->links->responsiblePeople($userId)),
			'lifts'             => $lifts,
			'siteChoices'       => $choices('site'),
			'limitChoices'      => $choices('limit'),
			'modules'           => $mods['modules'],
			'notShown'          => $mods['notShown'],
			'modulesFault'      => $mods['fault'],
			];
		}
	}
