<?php
declare(strict_types=1);

namespace Bfm\Core\Permissions;

use Bfm\Core\Db\TenantRepository;

/**
 * user_links: "responsible for" (Q2 C, Q19a A; plan section 7).
 *
 * A link from A to B lets A act for B. Links do not chain. Storage only:
 * RoleService refuses links to oneself and to an Owner and logs changes.
 * Machinery: never on Deps.
 */
final class UserLinkStore extends TenantRepository
	{
	protected function table(): string
		{
		return 'user_links';
		}

	public function exists(int $userId, int $forUserId): bool
		{
		return (int) $this->scoped(
			'SELECT COUNT(*) FROM {T} WHERE {SCOPE} AND user_id = :uid AND for_user_id = :fid',
			['uid' => $userId, 'fid' => $forUserId],
		)->fetchColumn() > 0;
		}

	/** @return list<int> the people $userId is responsible for */
	public function responsibleFor(int $userId): array
		{
		return array_map('intval', $this->scoped(
			'SELECT for_user_id FROM {T} WHERE {SCOPE} AND user_id = :uid ORDER BY for_user_id',
			['uid' => $userId],
		)->fetchAll(\PDO::FETCH_COLUMN));
		}

	/** @return list<int> the people responsible for $userId */
	public function responsiblePeople(int $userId): array
		{
		return array_map('intval', $this->scoped(
			'SELECT user_id FROM {T} WHERE {SCOPE} AND for_user_id = :fid ORDER BY user_id',
			['fid' => $userId],
		)->fetchAll(\PDO::FETCH_COLUMN));
		}

	/** @return bool false when the link already existed */
	public function add(int $userId, int $forUserId, ?int $createdBy): bool
		{
		if ($this->exists($userId, $forUserId))
			{
			return false;
			}

		$this->insertScoped([
			'user_id'       => $userId,
			'for_user_id'   => $forUserId,
			'created_by_id' => $createdBy,
			'created_at'    => (string) $this->unscoped('SELECT NOW()')->fetchColumn(),
		]);

		return true;
		}

	/** @return bool false when there was no such link */
	public function remove(int $userId, int $forUserId): bool
		{
		return $this->scoped(
			'DELETE FROM {T} WHERE {SCOPE} AND user_id = :uid AND for_user_id = :fid',
			['uid' => $userId, 'fid' => $forUserId],
		)->rowCount() === 1;
		}
	}
