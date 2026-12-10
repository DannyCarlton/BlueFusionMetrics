<?php
declare(strict_types=1);

namespace Bfm\Core\Permissions;

use Bfm\Core\Db\TenantRepository;

/**
 * Each person's site-wide standing: Owner (Q3 C), site roles (several,
 * P-2a C) and their one Limit (P-1 A, P-2a C). Reads users and
 * user_site_roles.
 *
 * Storage only: RoleService and the bin tools decide what may change (the
 * last Owner, an Owner's Limit) and log it. Machinery: never on Deps.
 */
final class UserAccessStore extends TenantRepository
	{
	protected function table(): string
		{
		return 'users';
		}

	/**
	 * What the permission check needs about one person, or null if there is
	 * no such user in this account.
	 *
	 * @return array{id:int, active:bool, owner:bool, limitId:?int, siteRoleIds:list<int>}|null
	 */
	public function facts(int $userId): ?array
		{
		$row = $this->scoped(
			'SELECT id, is_active, is_owner, limit_id FROM {T} WHERE {SCOPE} AND id = :id',
			['id' => $userId],
		)->fetch();

		if ($row === false)
			{
			return null;
			}

		return [
			'id'          => (int) $row['id'],
			'active'      => (bool) $row['is_active'],
			'owner'       => (bool) $row['is_owner'],
			'limitId'     => $row['limit_id'] === null ? null : (int) $row['limit_id'],
			'siteRoleIds' => $this->siteRoleIds($userId),
		];
		}

	/**
	 * facts() for many people at once, in two queries (E2 Part 5, 12-07: a page
	 * listing 30 pupils asked three queries a pupil). Keyed by id; an id with no
	 * such user in this account maps to null, as facts() answers.
	 *
	 * @param list<int> $userIds
	 * @return array<int, array{id:int, active:bool, owner:bool, limitId:?int, siteRoleIds:list<int>}|null>
	 */
	public function factsMany(array $userIds): array
		{
		$ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $i): bool => $i > 0)));
		$out = array_fill_keys($ids, null);

		if ($ids === [])
			{
			return $out;
			}

		$in = implode(',', $ids);

		foreach ($this->scoped('SELECT id, is_active, is_owner, limit_id FROM {T} WHERE {SCOPE} AND id IN (' . $in . ')')->fetchAll() as $row)
			{
			$out[(int) $row['id']] = [
				'id'          => (int) $row['id'],
				'active'      => (bool) $row['is_active'],
				'owner'       => (bool) $row['is_owner'],
				'limitId'     => $row['limit_id'] === null ? null : (int) $row['limit_id'],
				'siteRoleIds' => [],
				];
			}

		foreach ($this->scoped(
			'SELECT s.user_id, s.role_id FROM user_site_roles s JOIN {T} ON {T}.id = s.user_id AND {T}.account_id = s.account_id'
			. ' WHERE {SCOPE} AND {T}.id IN (' . $in . ') ORDER BY s.user_id, s.role_id'
		)->fetchAll() as $r)
			{
			if (isset($out[(int) $r['user_id']]))
				{
				$out[(int) $r['user_id']]['siteRoleIds'][] = (int) $r['role_id'];
				}
			}

		return $out;
		}

	/** @return list<int> */
	public function siteRoleIds(int $userId): array
		{
		return array_map('intval', $this->scoped(
			'SELECT s.role_id FROM user_site_roles s JOIN {T} ON {T}.id = s.user_id AND {T}.account_id = s.account_id'
			. ' WHERE {SCOPE} AND {T}.id = :id ORDER BY s.role_id',
			['id' => $userId],
		)->fetchAll(\PDO::FETCH_COLUMN));
		}

	/**
	 * Everyone in the account, for pickers and the "why" page.
	 *
	 * @return list<array{id:int, login:string, name:string, active:bool, owner:bool, limitId:?int}>
	 */
	public function everyone(): array
		{
		return array_map(
			static fn (array $r): array => [
				'id'      => (int) $r['id'],
				'login'   => (string) $r['login_name'],
				'name'    => (string) $r['display_name'],
				'active'  => (bool) $r['is_active'],
				'owner'   => (bool) $r['is_owner'],
				'limitId' => $r['limit_id'] === null ? null : (int) $r['limit_id'],
			],
			$this->scoped(
				'SELECT id, login_name, display_name, is_active, is_owner, limit_id FROM {T} WHERE {SCOPE}'
				. ' ORDER BY display_name, login_name'
			)->fetchAll()
		);
		}

	/**
	 * The person's time zone: their own, else the account's, else UTC
	 * (C2 section 6). An IANA name; a stored name PHP does not know reads
	 * as UTC rather than failing a page.
	 */
	public function timezone(int $userId): string
		{
		$zone = $this->scoped(
			'SELECT COALESCE({T}.timezone, a.timezone) FROM {T} JOIN accounts a ON a.id = {T}.account_id'
			. ' WHERE {SCOPE} AND {T}.id = :id',
			['id' => $userId],
		)->fetchColumn();

		$zone = is_string($zone) ? $zone : 'UTC';

		return in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC';
		}

	/** When the person was added to the site, or null (C3 "N new" fallback). */
	public function createdAt(int $userId): ?string
		{
		$at = $this->scoped('SELECT created_at FROM {T} WHERE {SCOPE} AND id = :id', ['id' => $userId])->fetchColumn();

		return $at === false || $at === null ? null : (string) $at;
		}

	/**
	 * Active Owners in this account (the last one is protected). $forUpdate,
	 * inside the transaction that would unmake or switch off an Owner, locks
	 * those rows, so two such changes made at once cannot both count two and
	 * leave none (E2 security review 6c, R-P7).
	 */
	public function activeOwnerCount(bool $forUpdate = false): int
		{
		if ($forUpdate)
			{
			return \count($this->scoped(
				'SELECT id FROM {T} WHERE {SCOPE} AND is_owner = 1 AND is_active = 1 FOR UPDATE'
			)->fetchAll());
			}

		return (int) $this->scoped(
			'SELECT COUNT(*) FROM {T} WHERE {SCOPE} AND is_owner = 1 AND is_active = 1'
		)->fetchColumn();
		}

	public function setOwner(int $userId, bool $owner): bool
		{
		return $this->scoped(
			'UPDATE {T} SET is_owner = :o, updated_at = NOW() WHERE {SCOPE} AND id = :id',
			['o' => $owner ? 1 : 0, 'id' => $userId],
		)->rowCount() === 1;
		}

	public function setLimit(int $userId, int $limitId): bool
		{
		return $this->scoped(
			'UPDATE {T} SET limit_id = :lim, updated_at = NOW() WHERE {SCOPE} AND id = :id',
			['lim' => $limitId, 'id' => $userId],
		)->rowCount() === 1;
		}

	/**
	 * The caller (RoleService) has checked that the user and the role are
	 * both in this account and that the role is a site role.
	 *
	 * @return bool false when they already held it
	 */
	public function addSiteRole(int $userId, int $roleId): bool
		{
		$stmt = $this->pdo->prepare(
			'INSERT IGNORE INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:aid, :uid, :rid, NOW())'
		);
		$stmt->execute(['aid' => $this->tenant->accountId(), 'uid' => $userId, 'rid' => $roleId]);

		return $stmt->rowCount() > 0;
		}

	/** @return bool false when they did not hold it */
	public function removeSiteRole(int $userId, int $roleId): bool
		{
		return $this->scoped(
			'DELETE s FROM user_site_roles s JOIN {T} ON {T}.id = s.user_id AND {T}.account_id = s.account_id'
			. ' WHERE {SCOPE} AND {T}.id = :uid AND s.role_id = :rid',
			['uid' => $userId, 'rid' => $roleId],
		)->rowCount() === 1;
		}
	}
