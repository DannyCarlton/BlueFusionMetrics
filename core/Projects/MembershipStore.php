<?php
declare(strict_types=1);

namespace Bfm\Core\Projects;

use Bfm\Core\Db\TenantRepository;

/**
 * project_users: who is in which project, with what project role
 * (B3-BUILDPLAN.md sections 2 and 5).
 *
 * A row on a project is that project's own say about a person:
 *   state 'member'   in, with role_id; a lifted Limit if limit_lifted_by_id;
 *                    via 'lift' (E2 6d, migration 0027): made only so a
 *                    Limit could be lifted where the person inherited, and
 *                    removed with them from the project above
 *   state 'removed'  out, even though a project above includes them (Q9 C)
 *   state 'left'     taken out of a project they joined directly (M2 P7-Q13
 *                    A, migration 0024): gives nothing and decides nothing,
 *                    exactly as no row; kept so the project's pages can
 *                    still name them and the members page lists them under
 *                    "Left" with "Add back"
 * No row means "whatever the project above says" (inheritance is worked out
 * by Permissions, not here; PermissionEngine passes over a 'left' row the
 * same way). clear() deletes a row, so the person goes back to inheriting.
 *
 * Storage only: MembershipService decides what may change and logs it.
 * Machinery: never on Deps.
 */
final class MembershipStore extends TenantRepository
	{
	protected function table(): string
		{
		return 'project_users';
		}

	/**
	 * One person's rows on every project, keyed by project id.
	 *
	 * @return array<int, array{projectId:int, state:string, roleId:?int, lifted:bool, liftedBy:?int, liftedAt:?string, via:string}>
	 */
	public function forUser(int $userId): array
		{
		$out = [];

		foreach ($this->scoped(
			'SELECT project_id, state, role_id, limit_lifted_by_id, limit_lifted_at, via FROM {T}'
			. ' WHERE {SCOPE} AND user_id = :uid',
			['uid' => $userId],
		)->fetchAll() as $r)
			{
			$out[(int) $r['project_id']] = $this->shape($r);
			}

		return $out;
		}

	/**
	 * forUser() for many people at once, in one query (E2 Part 5, 12-07). Keyed by
	 * user id; someone with no rows maps to [].
	 *
	 * @param list<int> $userIds
	 * @return array<int, array<int, array{projectId:int, state:string, roleId:?int, lifted:bool, liftedBy:?int, liftedAt:?string, via:string}>>
	 */
	public function forUsers(array $userIds): array
		{
		$ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $i): bool => $i > 0)));
		$out = array_fill_keys($ids, []);

		if ($ids === [])
			{
			return $out;
			}

		foreach ($this->scoped(
			'SELECT user_id, project_id, state, role_id, limit_lifted_by_id, limit_lifted_at, via FROM {T}'
			. ' WHERE {SCOPE} AND user_id IN (' . implode(',', $ids) . ')'
		)->fetchAll() as $r)
			{
			$out[(int) $r['user_id']][(int) $r['project_id']] = $this->shape($r);
			}

		return $out;
		}

	/**
	 * One project's own rows (not inherited ones), keyed by user id.
	 *
	 * @return array<int, array{projectId:int, userId:int, state:string, roleId:?int, lifted:bool, liftedBy:?int, liftedAt:?string, via:string, addedBy:?int, addedAt:string}>
	 */
	public function forProject(int $projectId): array
		{
		$out = [];

		foreach ($this->scoped(
			'SELECT project_id, user_id, state, role_id, limit_lifted_by_id, limit_lifted_at, via, added_by_id, created_at FROM {T}'
			. ' WHERE {SCOPE} AND project_id = :pid ORDER BY created_at, user_id',
			['pid' => $projectId],
		)->fetchAll() as $r)
			{
			$out[(int) $r['user_id']] = $this->shape($r) + [
				'userId'  => (int) $r['user_id'],
				'addedBy' => $r['added_by_id'] === null ? null : (int) $r['added_by_id'],
				'addedAt' => (string) $r['created_at'],
			];
			}

		return $out;
		}

	/**
	 * When the person's own row on this project was made (C3 "N new": a
	 * thing never opened counts comments since then), or null.
	 */
	public function addedAt(int $projectId, int $userId): ?string
		{
		$at = $this->scoped(
			'SELECT created_at FROM {T} WHERE {SCOPE} AND project_id = :pid AND user_id = :uid',
			['pid' => $projectId, 'uid' => $userId],
		)->fetchColumn();

		return $at === false || $at === null ? null : (string) $at;
		}

	/**
	 * Every row in the account, for the permission check's per-request load
	 * when it must answer for several people (the members page).
	 *
	 * @return list<array{projectId:int, userId:int, state:string, roleId:?int, lifted:bool}>
	 */
	public function all(): array
		{
		return array_map(
			fn (array $r): array => [
				'projectId' => (int) $r['project_id'],
				'userId'    => (int) $r['user_id'],
				'state'     => (string) $r['state'],
				'roleId'    => $r['role_id'] === null ? null : (int) $r['role_id'],
				'lifted'    => $r['limit_lifted_at'] !== null,
			],
			$this->scoped(
				'SELECT project_id, user_id, state, role_id, limit_lifted_by_id, limit_lifted_at FROM {T} WHERE {SCOPE}'
			)->fetchAll()
		);
		}

	/**
	 * Makes a person a member of a project with a role, replacing any row
	 * they had there. A lift is kept only when $keepLift is true. Over a
	 * 'left' row the joining time starts again (before 0024 that row was
	 * deleted, and a new one made): "N new" counts from the return.
	 */
	public function setMember(int $projectId, int $userId, int $roleId, string $via, ?int $addedBy, bool $keepLift = false): void
		{
		if (!in_array($via, ['added', 'admin_join', 'lift'], true))
			{
			throw new \InvalidArgumentException('via is added, admin_join or lift.');
			}

		$stmt = $this->pdo->prepare(
			"INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)
			 VALUES (:aid, :pid, :uid, 'member', :rid, :via, :by, NOW())
			 ON DUPLICATE KEY UPDATE created_at = IF(state = 'left', NOW(), created_at),
			   state = 'member', role_id = VALUES(role_id), via = VALUES(via),
			   added_by_id = VALUES(added_by_id)"
			. ($keepLift ? '' : ', limit_lifted_by_id = NULL, limit_lifted_at = NULL')
		);

		$stmt->execute([
			'aid' => $this->tenant->accountId(),
			'pid' => $projectId,
			'uid' => $userId,
			'rid' => $roleId,
			'via' => $via,
			'by'  => $addedBy,
		]);
		}

	/**
	 * Changes only the role on an existing member row. A row a lift made
	 * ('lift') becomes one added on purpose: someone chose this role here.
	 */
	public function setRole(int $projectId, int $userId, int $roleId): bool
		{
		return $this->scoped(
			"UPDATE {T} SET role_id = :rid, via = IF(via = 'lift', 'added', via) WHERE {SCOPE} AND project_id = :pid AND user_id = :uid AND state = 'member'",
			['rid' => $roleId, 'pid' => $projectId, 'uid' => $userId],
		)->rowCount() === 1;
		}

	/** Excludes a person from a project a parent includes them in (Q9 C). */
	public function setRemoved(int $projectId, int $userId, ?int $by): void
		{
		$stmt = $this->pdo->prepare(
			"INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)
			 VALUES (:aid, :pid, :uid, 'removed', NULL, 'added', :by, NOW())
			 ON DUPLICATE KEY UPDATE state = 'removed', role_id = NULL, limit_lifted_by_id = NULL,
			   limit_lifted_at = NULL, added_by_id = VALUES(added_by_id)"
		);

		$stmt->execute(['aid' => $this->tenant->accountId(), 'pid' => $projectId, 'uid' => $userId, 'by' => $by]);
		}

	/**
	 * Someone taken out of a project they joined directly (P7-Q13 A): their
	 * row stays, state 'left', with no role and no lift. $by is who took them
	 * out (null for a bin tool).
	 */
	public function setLeft(int $projectId, int $userId, ?int $by): void
		{
		$stmt = $this->pdo->prepare(
			"INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)
			 VALUES (:aid, :pid, :uid, 'left', NULL, 'added', :by, NOW())
			 ON DUPLICATE KEY UPDATE state = 'left', role_id = NULL, limit_lifted_by_id = NULL,
			   limit_lifted_at = NULL, added_by_id = VALUES(added_by_id)"
		);

		$stmt->execute(['aid' => $this->tenant->accountId(), 'pid' => $projectId, 'uid' => $userId, 'by' => $by]);
		}

	/** Deletes a person's own row on a project: they inherit again. */
	public function clear(int $projectId, int $userId): bool
		{
		return $this->scoped(
			'DELETE FROM {T} WHERE {SCOPE} AND project_id = :pid AND user_id = :uid',
			['pid' => $projectId, 'uid' => $userId],
		)->rowCount() === 1;
		}

	/**
	 * Lifts or restores the Limit on one member row (Q7 C). limit_lifted_at
	 * is what marks a lift; $by is who did it (null for a bin tool).
	 */
	public function setLift(int $projectId, int $userId, bool $lifted, ?int $by): bool
		{
		return $this->scoped(
			'UPDATE {T} SET limit_lifted_by_id = :by, limit_lifted_at = ' . ($lifted ? 'NOW()' : 'NULL')
			. " WHERE {SCOPE} AND project_id = :pid AND user_id = :uid AND state = 'member'",
			['by' => $lifted ? $by : null, 'pid' => $projectId, 'uid' => $userId],
		)->rowCount() === 1;
		}

	/**
	 * @param array<string,mixed> $r
	 * @return array{projectId:int, state:string, roleId:?int, lifted:bool, liftedBy:?int, liftedAt:?string, via:string}
	 */
	private function shape(array $r): array
		{
		return [
			'projectId' => (int) $r['project_id'],
			'state'     => (string) $r['state'],
			'roleId'    => $r['role_id'] === null ? null : (int) $r['role_id'],
			'lifted'    => $r['limit_lifted_at'] !== null,
			'liftedBy'  => $r['limit_lifted_by_id'] === null ? null : (int) $r['limit_lifted_by_id'],
			'liftedAt'  => $r['limit_lifted_at'] === null ? null : (string) $r['limit_lifted_at'],
			'via'       => (string) $r['via'],
		];
		}
	}
