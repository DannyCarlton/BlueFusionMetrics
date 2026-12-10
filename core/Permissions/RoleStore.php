<?php
declare(strict_types=1);

namespace Bfm\Core\Permissions;

use Bfm\Core\Db\TenantRepository;

/**
 * roles and role_permissions: site roles, project roles and Limits
 * (B3-BUILDPLAN.md section 2; Q5 A, Q17 A, P-2a C).
 *
 * Storage only: no permission rules and no logging here. RoleService
 * decides what may change and records it; Permissions reads through
 * PermissionData. Every query is account-scoped through {SCOPE}; joins to
 * the other tables match on account_id as well as the id.
 *
 * Machinery: never on Deps.
 */
final class RoleStore extends TenantRepository
	{
	public const SCOPES = ['site', 'project', 'limit'];

	protected function table(): string
		{
		return 'roles';
		}

	/**
	 * Every row with its permissions, in editor order (scope, position).
	 *
	 * @return array<int, array{id:int, scope:string, key:?string, name:string, description:?string, position:int, permissions:list<string>}>
	 */
	public function all(): array
		{
		$out = [];

		foreach ($this->scoped(
			'SELECT id, scope, role_key, name, description, position FROM {T} WHERE {SCOPE}'
			. " ORDER BY FIELD(scope, 'site', 'project', 'limit'), position, id"
		)->fetchAll() as $r)
			{
			$out[(int) $r['id']] = [
				'id'          => (int) $r['id'],
				'scope'       => (string) $r['scope'],
				'key'         => $r['role_key'] === null ? null : (string) $r['role_key'],
				'name'        => (string) $r['name'],
				'description' => $r['description'] === null ? null : (string) $r['description'],
				'position'    => (int) $r['position'],
				'permissions' => [],
			];
			}

		foreach ($this->scoped(
			'SELECT p.role_id, p.permission FROM role_permissions p'
			. ' JOIN {T} ON {T}.id = p.role_id AND {T}.account_id = p.account_id'
			. ' WHERE {SCOPE} ORDER BY p.role_id, p.permission'
		)->fetchAll() as $p)
			{
			$id = (int) $p['role_id'];

			if (isset($out[$id]))
				{
				$out[$id]['permissions'][] = (string) $p['permission'];
				}
			}

		return $out;
		}

	/** @return array{id:int, scope:string, key:?string, name:string, description:?string, position:int, permissions:list<string>}|null */
	public function find(int $roleId): ?array
		{
		return $this->all()[$roleId] ?? null;
		}

	/** A row's id by its starting key ('admin', 'full'), or null if deleted. */
	public function idForKey(string $key): ?int
		{
		$id = $this->scoped(
			'SELECT id FROM {T} WHERE {SCOPE} AND role_key = :rkey',
			['rkey' => $key],
		)->fetchColumn();

		return $id === false ? null : (int) $id;
		}

	/** True when another row in the same scope already has this name. */
	public function nameTaken(string $scope, string $name, ?int $exceptId = null): bool
		{
		return (int) $this->scoped(
			'SELECT COUNT(*) FROM {T} WHERE {SCOPE} AND scope = :scope AND name = :name AND id <> :except',
			['scope' => $scope, 'name' => $name, 'except' => $exceptId ?? 0],
		)->fetchColumn() > 0;
		}

	/** @param list<string> $permissions */
	public function create(string $scope, string $name, ?string $description, array $permissions): int
		{
		$this->guardScope($scope);

		$position = (int) $this->scoped(
			'SELECT COALESCE(MAX(position), 0) + 10 FROM {T} WHERE {SCOPE} AND scope = :scope',
			['scope' => $scope],
		)->fetchColumn();

		$id = $this->insertScoped([
			'scope'       => $scope,
			'role_key'    => null,
			'name'        => $name,
			'description' => $description,
			'position'    => $position,
			'created_at'  => (string) $this->unscoped('SELECT NOW()')->fetchColumn(),
		]);

		$this->setPermissions($id, $permissions);

		return $id;
		}

	public function rename(int $roleId, string $name, ?string $description): void
		{
		$this->scoped(
			'UPDATE {T} SET name = :name, description = :descr, updated_at = NOW() WHERE {SCOPE} AND id = :id',
			['name' => $name, 'descr' => $description, 'id' => $roleId],
		);
		}

	/**
	 * Replaces a row's permissions. Names are stored as given; the caller
	 * (RoleService) has already checked each is registered and in the right
	 * scope.
	 *
	 * @param list<string> $permissions
	 */
	public function setPermissions(int $roleId, array $permissions): void
		{
		$this->scoped(
			'DELETE p FROM role_permissions p JOIN {T} ON {T}.id = p.role_id AND {T}.account_id = p.account_id'
			. ' WHERE {SCOPE} AND {T}.id = :id',
			['id' => $roleId],
		);

		$permissions = array_values(array_unique($permissions));

		if ($permissions === [])
			{
			return;
			}

		$insert = $this->pdo->prepare(
			'INSERT INTO role_permissions (account_id, role_id, permission) VALUES (:aid, :rid, :perm)'
		);

		foreach ($permissions as $perm)
			{
			$insert->execute(['aid' => $this->tenant->accountId(), 'rid' => $roleId, 'perm' => $perm]);
			}
		}

	/**
	 * Adds permissions to a row, keeping what it holds (M1 Part 13 step 23e:
	 * suggested roles never remove a grant, and a grant made meanwhile by the
	 * role editor is not lost, as setPermissions() would lose it). Only for a
	 * row of this account. The names the row did not hold before, in the
	 * order given; checked by the caller (RoleService), as setPermissions().
	 *
	 * @param list<string> $permissions
	 * @return list<string>
	 */
	public function addPermissions(int $roleId, array $permissions): array
		{
		$insert = $this->pdo->prepare(
			'INSERT IGNORE INTO role_permissions (account_id, role_id, permission)'
			. ' SELECT r.account_id, r.id, :perm FROM roles r WHERE r.account_id = :aid AND r.id = :rid'
		);

		$added = [];

		foreach (array_values(array_unique($permissions)) as $perm)
			{
			$insert->execute(['perm' => $perm, 'aid' => $this->tenant->accountId(), 'rid' => $roleId]);

			if ($insert->rowCount() > 0)
				{
				$added[] = $perm;
				}
			}

		return $added;
		}

	/**
	 * Who holds a row: user ids for site roles and Limits; for project
	 * roles, [project id, user id] pairs.
	 *
	 * @return list<int>|list<array{0:int,1:int}>
	 */
	public function holders(int $roleId): array
		{
		$role = $this->find($roleId);

		if ($role === null)
			{
			return [];
			}

		if ($role['scope'] === 'site')
			{
			return array_map('intval', $this->scoped(
				'SELECT s.user_id FROM user_site_roles s JOIN {T} ON {T}.id = s.role_id AND {T}.account_id = s.account_id'
				. ' WHERE {SCOPE} AND {T}.id = :id ORDER BY s.user_id',
				['id' => $roleId],
			)->fetchAll(\PDO::FETCH_COLUMN));
			}

		if ($role['scope'] === 'limit')
			{
			return array_map('intval', $this->scoped(
				'SELECT u.id FROM users u JOIN {T} ON {T}.id = u.limit_id AND {T}.account_id = u.account_id'
				. ' WHERE {SCOPE} AND {T}.id = :id ORDER BY u.id',
				['id' => $roleId],
			)->fetchAll(\PDO::FETCH_COLUMN));
			}

		return array_map(
			static fn (array $r): array => [(int) $r['project_id'], (int) $r['user_id']],
			$this->scoped(
				'SELECT m.project_id, m.user_id FROM project_users m JOIN {T} ON {T}.id = m.role_id AND {T}.account_id = m.account_id'
				. ' WHERE {SCOPE} AND {T}.id = :id ORDER BY m.project_id, m.user_id',
				['id' => $roleId],
			)->fetchAll()
		);
		}

	/**
	 * Moves every holder of one row to another of the same scope (P-5).
	 * For site roles, someone who already holds the target keeps one row.
	 *
	 * @return int holders moved
	 */
	public function moveHolders(int $fromId, int $toId): int
		{
		$from = $this->find($fromId);
		$to   = $this->find($toId);

		if ($from === null || $to === null || $from['scope'] !== $to['scope'] || $fromId === $toId)
			{
			throw new \InvalidArgumentException('Holders move only between two different rows of the same scope.');
			}

		$params = ['from' => $fromId, 'to' => $toId];

		if ($from['scope'] === 'site')
			{
			$holders = $this->holders($fromId);

			// Give the target to each holder (kept once if they already have
			// it), then take the old row away from all of them.
			$this->scoped(
				'INSERT IGNORE INTO user_site_roles (account_id, user_id, role_id, created_at)'
				. ' SELECT s.account_id, s.user_id, :to, NOW() FROM user_site_roles s'
				. ' JOIN {T} ON {T}.id = s.role_id AND {T}.account_id = s.account_id'
				. ' WHERE {SCOPE} AND {T}.id = :from',
				$params,
			);

			$this->scoped(
				'DELETE s FROM user_site_roles s JOIN {T} ON {T}.id = s.role_id AND {T}.account_id = s.account_id'
				. ' WHERE {SCOPE} AND {T}.id = :from',
				['from' => $fromId],
			);

			return count($holders);
			}

		return match ($from['scope'])
			{
			'limit' => $this->scoped(
				'UPDATE users u JOIN {T} ON {T}.id = u.limit_id AND {T}.account_id = u.account_id'
				. ' SET u.limit_id = :to WHERE {SCOPE} AND {T}.id = :from',
				$params,
			)->rowCount(),
			default => $this->scoped(
				'UPDATE project_users m JOIN {T} ON {T}.id = m.role_id AND {T}.account_id = m.account_id'
				. ' SET m.role_id = :to WHERE {SCOPE} AND {T}.id = :from',
				$params,
			)->rowCount(),
			};
		}

	/** Deletes a row nobody holds (the foreign keys refuse it otherwise). */
	public function delete(int $roleId): bool
		{
		return $this->scoped('DELETE FROM {T} WHERE {SCOPE} AND id = :id', ['id' => $roleId])->rowCount() === 1;
		}

	private function guardScope(string $scope): void
		{
		if (!in_array($scope, self::SCOPES, true))
			{
			throw new \InvalidArgumentException("Role scope must be site, project or limit, not \"{$scope}\".");
			}
		}
	}
