<?php
declare(strict_types=1);

namespace Bfm\Core\Permissions;

use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Log\ActivityLog;

/**
 * Changing roles, Limits and who holds them (B3-BUILDPLAN.md sections 2-4,
 * 6, 7, 9, 12). Used by the role editor and "why" page (Part 2, via Deps)
 * and by the bin tools.
 *
 *   createRole / updateRole / deleteRole        roles.manage
 *   addGrants (a module's suggested roles)      roles.manage
 *   giveSiteRole / takeSiteRole / setLimit      roles.manage
 *   setOwner                                    an Owner only
 *   addLink / removeLink ("responsible for")    users.manage
 *
 * Every refusal is a RoleRefused with a plain message; a missing
 * permission is a 403. Every change is logged in the same transaction.
 *
 * Rules kept here, not in the pages:
 *   - permission names must be registered, and in the right scope: site
 *     roles hold site permissions; project roles and Limits hold project
 *     permissions (P-2a C)
 *   - names 1-100 characters, unique within their scope
 *   - a row someone holds is deleted only by moving its holders to another
 *     row of the same scope (P-5); otherwise refused
 *   - the last active Owner cannot stop being Owner (plan section 6)
 *   - nobody is linked to themselves or to an Owner (plan section 7)
 *
 * $guard is Permissions for a web request (each change checked against
 * the logged-in person) or ToolAccess for a bin tool (trusted; logged
 * under the tool's name). Machinery: RoleService is placed on Deps only in
 * Part 2, with Permissions as its guard.
 */
final class RoleService
	{
	public function __construct(
		private readonly Permissions|ToolAccess $guard,
		private readonly RoleStore $roles,
		private readonly UserAccessStore $access,
		private readonly UserLinkStore $links,
		private readonly PermissionEngine $engine,
		private readonly PermissionRegistry $registry,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
		private readonly ?SessionContext $session,
		// M1 Part 6 step 13: every ready module's permissions on the site,
		// name => [label, module], so a grant of a module that is off for
		// this account is named as that. Null: none known (bin tools, tests).
		private readonly ?\Closure $modulePermissions = null,
	)
		{
		}

	// ================================================================ read

	/** @return array<int, array{id:int, scope:string, key:?string, name:string, description:?string, position:int, permissions:list<string>}> */
	public function roles(): array
		{
		$this->authorize('roles.manage');

		return $this->roles->all();
		}

	/** @return list<int>|list<array{0:int,1:int}> */
	public function holders(int $roleId): array
		{
		$this->authorize('roles.manage');

		return $this->roles->holders($roleId);
		}

	/**
	 * Who holds a row, in words, for the delete page (P-5: the confirm step
	 * lists who moves). Project roles name the project too.
	 *
	 * @return list<array{userId:int, name:string, login:string, project:?string}>
	 */
	public function holderList(int $roleId): array
		{
		$this->authorize('roles.manage');

		$people = [];

		foreach ($this->access->everyone() as $p)
			{
			$people[$p['id']] = $p;
			}

		$out = [];

		foreach ($this->roles->holders($roleId) as $holder)
			{
			[$projectId, $userId] = is_array($holder) ? $holder : [null, $holder];

			$out[] = [
				'userId'  => $userId,
				'name'    => $people[$userId]['name'] ?? ('#' . $userId),
				'login'   => $people[$userId]['login'] ?? '',
				'project' => $projectId === null ? null : ($this->engine->project($projectId)['name'] ?? ('#' . $projectId)),
				];
			}

		return $out;
		}

	/**
	 * How many hold each row (the role list). Project roles count member
	 * rows, so one person in three projects counts three.
	 *
	 * @return array<int,int> role id => holders
	 */
	public function holderCounts(): array
		{
		$this->authorize('roles.manage');

		$out = [];

		foreach (array_keys($this->roles->all()) as $id)
			{
			$out[$id] = count($this->roles->holders($id));
			}

		return $out;
		}

	/**
	 * The permissions a row of this scope can hold, grouped for the editor's
	 * tick boxes: site roles hold site permissions; project roles and Limits
	 * hold project permissions. "nobody" marks a permission no role or Limit
	 * holds yet (plan section 4: "new, given to nobody yet").
	 *
	 * @return array<string, list<array{name:string, label:string, description:string, nobody:bool}>>
	 */
	public function catalog(string $scope): array
		{
		$this->authorize('roles.manage');

		if (!in_array($scope, RoleStore::SCOPES, true))
			{
			throw new RoleRefused('A role is one of: site-wide, ' . bfm_label('project', false, true) . ' role, or Limit.');
			}

		$held = [];

		foreach ($this->roles->all() as $role)
			{
			foreach ($role['permissions'] as $p)
				{
				$held[$p] = true;
				}
			}

		$want = $scope === 'site' ? PermissionRegistry::SITE : PermissionRegistry::PROJECT;
		$out  = [];

		foreach ($this->registry->grouped($want) as $group => $names)
			{
			foreach ($names as $name)
				{
				$def = $this->registry->get($name);

				$out[$group][] = [
					'name'        => $name,
					'label'       => (string) ($def['label'] ?? $name),
					'description' => (string) ($def['description'] ?? ''),
					'nobody'      => !isset($held[$name]),
					];
				}
			}

		return $out;
		}

	/**
	 * A permission's label, or the name itself when nothing registers it any
	 * more (shown as "no longer provided").
	 */
	public function label(string $permission): string
		{
		return (string) ($this->registry->get($permission)['label'] ?? $permission);
		}

	public function isRegistered(string $permission): bool
		{
		return $this->registry->has($permission);
		}

	/**
	 * For a held permission nothing registers here: the module that provides
	 * it on this site and its label, when that module is switched off for
	 * this account ([label, module]), or null (nothing on the site provides
	 * it: a removed module). Such grants are kept on save (planUpdate()) and
	 * allow nothing until the module is on again (M1 Q4 A).
	 *
	 * @return array{label:string,module:string}|null
	 */
	public function offModule(string $permission): ?array
		{
		if ($this->registry->has($permission) || $this->modulePermissions === null)
			{
			return null;
			}

		return ($this->modulePermissions)()[$permission] ?? null;
		}

	/**
	 * A module's permission group heading ("Open Schoolhouse: Quizzes"), or
	 * null for one of core's groups (the page names those).
	 */
	public function groupTitle(string $group): ?string
		{
		return $this->registry->groupTitle($group);
		}

	/**
	 * Everyone in the account, for the "why" page's person picker.
	 *
	 * @return list<array{id:int, login:string, name:string, active:bool, owner:bool, limitId:?int}>
	 */
	public function people(): array
		{
		$this->authorize('roles.manage');

		return $this->access->everyone();
		}

	/**
	 * What saving would change, without saving (the editor's confirm step:
	 * "Saving shows what changed before the confirm button"). Refuses exactly
	 * what updateRole() would refuse.
	 *
	 * @param list<string> $permissions
	 * @return array{name:string, description:?string, nameFrom:?string, descriptionChanged:bool, added:list<string>, removed:list<string>, permissions:list<string>, changed:bool}
	 */
	public function planUpdate(int $roleId, string $name, ?string $description, array $permissions): array
		{
		$this->authorize('roles.manage');

		$role        = $this->mustFind($roleId);
		$name        = $this->cleanName($role['scope'], $name, $roleId);
		$description = self::cleanDescription($description);
		$permissions = $this->cleanPermissions($role['scope'], $permissions);

		// Names nobody registers any more are kept as they are: the editor
		// cannot tick them, so saving must not silently drop them either.
		$orphans     = array_values(array_filter($role['permissions'], fn (string $p): bool => !$this->registry->has($p)));
		$permissions = array_values(array_unique(array_merge($permissions, $orphans)));

		$added   = array_values(array_diff($permissions, $role['permissions']));
		$removed = array_values(array_diff($role['permissions'], $permissions));
		$descChg = $description !== $role['description'];
		$nameChg = $name !== $role['name'];

		return [
			'name'               => $name,
			'description'        => $description,
			'nameFrom'           => $nameChg ? $role['name'] : null,
			'descriptionChanged' => $descChg,
			'added'              => $added,
			'removed'            => $removed,
			'permissions'        => $permissions,
			'changed'            => $nameChg || $descChg || $added !== [] || $removed !== [],
			];
		}

	// =============================================================== roles

	/** @param list<string> $permissions */
	public function createRole(string $scope, string $name, ?string $description, array $permissions): int
		{
		$this->authorize('roles.manage');

		if (!in_array($scope, RoleStore::SCOPES, true))
			{
			throw new RoleRefused('A role is one of: site-wide, ' . bfm_label('project', false, true) . ' role, or Limit.');
			}

		$name        = $this->cleanName($scope, $name, null);
		$description = self::cleanDescription($description);
		$permissions = $this->cleanPermissions($scope, $permissions);

		return $this->change(function () use ($scope, $name, $description, $permissions): int
			{
			$id = $this->roles->create($scope, $name, $description, $permissions);
			$this->log()->record('role.created', 'role', $id, null, [
				'scope'       => $scope,
				'name'        => $name,
				'permissions' => $permissions,
			]);

			return $id;
			});
		}

	/**
	 * @param list<string> $permissions
	 * @return array{renamed:bool, added:list<string>, removed:list<string>} what changed
	 */
	public function updateRole(int $roleId, string $name, ?string $description, array $permissions): array
		{
		$plan        = $this->planUpdate($roleId, $name, $description, $permissions);
		$role        = $this->mustFind($roleId);
		$name        = $plan['name'];
		$description = $plan['description'];
		$permissions = $plan['permissions'];
		$added       = $plan['added'];
		$removed     = $plan['removed'];
		$renamed     = $plan['nameFrom'] !== null || $plan['descriptionChanged'];

		if (!$plan['changed'])
			{
			return ['renamed' => false, 'added' => [], 'removed' => []];
			}

		$this->change(function () use ($roleId, $role, $name, $description, $permissions, $added, $removed, $renamed): void
			{
			if ($renamed)
				{
				$this->roles->rename($roleId, $name, $description);
				}

			if ($added !== [] || $removed !== [])
				{
				$this->roles->setPermissions($roleId, $permissions);
				}

			$this->log()->record('role.updated', 'role', $roleId, null, array_filter([
				'name'    => $name !== $role['name'] ? [$role['name'], $name] : null,
				'added'   => $added,
				'removed' => $removed,
			], static fn ($v): bool => $v !== null && $v !== []));
			});

		return ['renamed' => $renamed, 'added' => $added, 'removed' => $removed];
		}

	/**
	 * Adds permissions to several rows at once, never removing any (M1 Part 13
	 * step 23e, P13-Q12 A: a module's suggested roles, after the review page).
	 * Every row and name is checked as updateRole() checks them, before
	 * anything is written; then one transaction, and one role.updated entry
	 * per row that gained something, as the role editor logs a change, with
	 * `suggested` naming the module. A name a row already holds is skipped,
	 * so a second confirm adds nothing.
	 *
	 * @param array<int,list<string>> $grants role id => permission names
	 * @return array<int,list<string>> role id => what it gained
	 */
	public function addGrants(array $grants, string $suggestedBy): array
		{
		$this->authorize('roles.manage');

		$clean = [];

		foreach ($grants as $roleId => $permissions)
			{
			$role                 = $this->mustFind((int) $roleId);
			$clean[(int) $roleId] = $this->cleanPermissions($role['scope'], array_map('strval', $permissions));
			}

		return $this->change(function () use ($clean, $suggestedBy): array
			{
			$out = [];

			foreach ($clean as $roleId => $permissions)
				{
				$added = $this->roles->addPermissions($roleId, $permissions);

				if ($added === [])
					{
					continue;
					}

				$this->log()->record('role.updated', 'role', $roleId, null, ['added' => $added, 'suggested' => $suggestedBy]);
				$out[$roleId] = $added;
				}

			return $out;
			});
		}

	/**
	 * Deletes a role or Limit. Someone holds it: refused unless $moveTo
	 * names another row of the same scope, and then every holder is moved
	 * there first, one log entry each (P-5).
	 *
	 * @return int holders moved
	 */
	public function deleteRole(int $roleId, ?int $moveTo = null): int
		{
		$this->authorize('roles.manage');

		$role    = $this->mustFind($roleId);
		$holders = $this->roles->holders($roleId);

		if ($holders !== [] && $moveTo === null)
			{
			throw new RoleRefused(count($holders) . ' ' . (count($holders) === 1 ? 'person holds' : 'people hold')
				. " \"{$role['name']}\". Choose where they move before deleting it.");
			}

		if ($moveTo !== null)
			{
			$target = $this->mustFind($moveTo);

			if ($target['scope'] !== $role['scope'] || $moveTo === $roleId)
				{
				throw new RoleRefused('Holders can only move to another ' . self::scopeWord($role['scope']) . '.');
				}
			}

		return $this->change(function () use ($roleId, $role, $holders, $moveTo): int
			{
			$moved = 0;

			if ($holders !== [])
				{
				$moved = $this->roles->moveHolders($roleId, (int) $moveTo);

				foreach ($holders as $holder)
					{
					[$projectId, $userId] = is_array($holder) ? $holder : [null, $holder];

					$this->log()->record('role.holder_moved', 'user', $userId, $projectId, [
						'from' => $role['name'],
						'to'   => $this->roles->find((int) $moveTo)['name'] ?? '#' . $moveTo,
					]);
					}
				}

			$this->roles->delete($roleId);
			$this->log()->record('role.deleted', 'role', $roleId, null, [
				'scope'       => $role['scope'],
				'name'        => $role['name'],
				'permissions' => $role['permissions'],
			]);

			return $moved;
			});
		}

	// ============================================================ holders

	/** @return bool false when they already held it */
	public function giveSiteRole(int $userId, int $roleId): bool
		{
		$this->authorize('roles.manage');
		$this->mustBeUser($userId);
		$role = $this->mustFind($roleId, 'site');

		return $this->change(function () use ($userId, $roleId, $role): bool
			{
			if (!$this->access->addSiteRole($userId, $roleId))
				{
				return false;
				}

			$this->log()->record('site_role.given', 'user', $userId, null, ['role' => $role['name']]);

			return true;
			});
		}

	/** @return bool false when they did not hold it */
	public function takeSiteRole(int $userId, int $roleId): bool
		{
		$this->authorize('roles.manage');
		$this->mustBeUser($userId);
		$role = $this->mustFind($roleId, 'site');

		return $this->change(function () use ($userId, $roleId, $role): bool
			{
			if (!$this->access->removeSiteRole($userId, $roleId))
				{
				return false;
				}

			$this->log()->record('site_role.taken', 'user', $userId, null, ['role' => $role['name']]);

			return true;
			});
		}

	/** @return bool false when it was already their Limit */
	public function setLimit(int $userId, int $limitId): bool
		{
		$this->authorize('roles.manage');
		$facts = $this->mustBeUser($userId);
		$limit = $this->mustFind($limitId, 'limit');

		if ($facts['limitId'] === $limitId)
			{
			return false;
			}

		$from = $facts['limitId'] === null ? null : ($this->roles->find($facts['limitId'])['name'] ?? null);

		return $this->change(function () use ($userId, $limitId, $limit, $from): bool
			{
			$this->access->setLimit($userId, $limitId);
			$this->log()->record('limit.set', 'user', $userId, null, ['from' => $from, 'to' => $limit['name']]);

			return true;
			});
		}

	/**
	 * Makes someone an Owner or not. Only an Owner (or a bin tool) may; the
	 * last active Owner stays one.
	 *
	 * @return bool false when nothing changed
	 */
	public function setOwner(int $userId, bool $owner): bool
		{
		if ($this->guard instanceof Permissions)
			{
			$me = $this->session?->user()?->id;

			if ($me === null || !($this->engine->facts($me)['owner'] ?? false))
				{
				throw new Forbidden('Only an Owner can make or unmake an Owner.');
				}
			}

		$facts = $this->mustBeUser($userId);

		if ($facts['owner'] === $owner)
			{
			return false;
			}

		return $this->change(function () use ($userId, $owner, $facts): bool
			{
			if (!$owner && $facts['active'] && $this->access->activeOwnerCount(true) <= 1)
				{
				throw new RoleRefused('This is the last active Owner. Make someone else an Owner first.');
				}

			$this->access->setOwner($userId, $owner);
			$this->log()->record($owner ? 'owner.set' : 'owner.unset', 'user', $userId);

			return true;
			});
		}

	// ============================================================== links

	/** @return bool false when the link already existed */
	public function addLink(int $userId, int $forUserId): bool
		{
		$this->authorize('users.manage');

		if ($userId === $forUserId)
			{
			throw new RoleRefused('Nobody can be responsible for themselves.');
			}

		$this->mustBeUser($userId);
		$for = $this->mustBeUser($forUserId);

		if ($for['owner'])
			{
			throw new RoleRefused('Nobody can act for an Owner, so nobody can be responsible for one.');
			}

		// E2 6d (finding 19, Danny's A, narrowed): the person responsible
		// may set the other's password, so nobody is made responsible for
		// someone who may do something site-wide that they may not (a
		// Member for an Admin). The same test as PeopleService's for any
		// change to a login; a parent and child both Members still link.
		foreach ($this->engine->registry()->names(PermissionRegistry::SITE) as $perm)
			{
			if ($this->engine->allows($forUserId, $perm) && !$this->engine->allows($userId, $perm))
				{
				throw new RoleRefused('Nobody can be made responsible for someone who may "'
					. ($this->engine->registry()->get($perm)['label'] ?? $perm) . '" across the site when they may not.');
				}
			}

		$by = $this->guard instanceof Permissions ? $this->session?->user()?->id : null;

		return $this->change(function () use ($userId, $forUserId, $by): bool
			{
			if (!$this->links->add($userId, $forUserId, $by))
				{
				return false;
				}

			$this->log()->record('user_link.added', 'user', $forUserId, null, ['responsible' => $userId]);

			return true;
			});
		}

	/** @return bool false when there was no such link */
	public function removeLink(int $userId, int $forUserId): bool
		{
		$this->authorize('users.manage');

		return $this->change(function () use ($userId, $forUserId): bool
			{
			if (!$this->links->remove($userId, $forUserId))
				{
				return false;
				}

			$this->log()->record('user_link.removed', 'user', $forUserId, null, ['responsible' => $userId]);

			return true;
			});
		}

	// ============================================================ helpers

	private function authorize(string $permission): void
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

	/**
	 * Runs a change in one transaction, then drops what the permission
	 * check loaded, so the next answer in this request sees it.
	 *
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

	/** @return array{id:int, scope:string, key:?string, name:string, description:?string, position:int, permissions:list<string>} */
	private function mustFind(int $roleId, ?string $scope = null): array
		{
		$role = $this->roles->find($roleId);

		if ($role === null || ($scope !== null && $role['scope'] !== $scope))
			{
			throw new RoleRefused($scope === null ? 'No such role.' : 'No such ' . self::scopeWord($scope) . '.');
			}

		return $role;
		}

	/** @return array{id:int, active:bool, owner:bool, limitId:?int, siteRoleIds:list<int>} */
	private function mustBeUser(int $userId): array
		{
		$facts = $this->access->facts($userId);

		if ($facts === null)
			{
			throw new RoleRefused('No such person on this site.');
			}

		return $facts;
		}

	private function cleanName(string $scope, string $name, ?int $exceptId): string
		{
		$name = trim((string) preg_replace('/\s+/u', ' ', $name));

		if ($name === '' || mb_strlen($name, 'UTF-8') > 100)
			{
			throw new RoleRefused('A name is 1 to 100 characters.');
			}

		if ($this->roles->nameTaken($scope, $name, $exceptId))
			{
			throw new RoleRefused('Another ' . self::scopeWord($scope) . " is already called \"{$name}\".");
			}

		return $name;
		}

	private static function cleanDescription(?string $description): ?string
		{
		$description = trim((string) preg_replace('/\s+/u', ' ', (string) $description));

		if ($description === '')
			{
			return null;
			}

		if (mb_strlen($description, 'UTF-8') > 255)
			{
			throw new RoleRefused('A description is 255 characters at most.');
			}

		return $description;
		}

	/**
	 * @param list<string> $permissions
	 * @return list<string>
	 */
	private function cleanPermissions(string $scope, array $permissions): array
		{
		$want = $scope === 'site' ? PermissionRegistry::SITE : PermissionRegistry::PROJECT;
		$out  = [];

		foreach ($permissions as $perm)
			{
			$perm = (string) $perm;

			if ($this->registry->scopeOf($perm) !== $want)
				{
				throw new RoleRefused("\"{$perm}\" is not one of the " . ($want === 'site' ? 'site-wide' : bfm_label('project', false, true)) . ' permissions.');
				}

			$out[$perm] = true;
			}

		return array_keys($out);
		}

	private static function scopeWord(string $scope): string
		{
		return match ($scope)
			{
			'site'    => 'site role',
			'project' => bfm_label('project', false, true) . ' role',
			default   => 'Limit',
			};
		}
	}
