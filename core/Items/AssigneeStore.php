<?php
declare(strict_types=1);

namespace Bfm\Core\Items;

use Bfm\Core\Db\TenantRepository;

/**
 * item_assignees: who an item is assigned to, and who assigned them
 * (C2-BUILDPLAN.md sections 2 and 5; Q3 D, several people, done once).
 *
 * Storage only. Whether an assignee may still see the item ("no longer a
 * member", Q8 B) is never stored: ItemService works it out from item.view
 * when a page is drawn.
 *
 * Machinery: never on Deps.
 */
final class AssigneeStore extends TenantRepository
	{
	protected function table(): string
		{
		return 'item_assignees';
		}

	/**
	 * Assignees of the given items, in the order they were assigned.
	 *
	 * @param list<int> $itemIds
	 * @return array<int, list<array{userId:int, assignedBy:?int, assignedAt:string}>> item id => assignees; items with none left out
	 */
	public function forItems(array $itemIds): array
		{
		if ($itemIds === [])
			{
			return [];
			}

		[$in, $params] = self::inList($itemIds);

		$out = [];

		foreach ($this->scoped(
			'SELECT item_id, user_id, assigned_by_id, assigned_at FROM {T}'
			. " WHERE {SCOPE} AND item_id IN ({$in}) ORDER BY assigned_at, user_id",
			$params,
		)->fetchAll() as $r)
			{
			$out[(int) $r['item_id']][] = [
				'userId'     => (int) $r['user_id'],
				'assignedBy' => $r['assigned_by_id'] === null ? null : (int) $r['assigned_by_id'],
				'assignedAt' => (string) $r['assigned_at'],
				];
			}

		return $out;
		}

	/** @return list<int> */
	public function userIds(int $itemId): array
		{
		return array_map('intval', $this->scoped(
			'SELECT user_id FROM {T} WHERE {SCOPE} AND item_id = :id ORDER BY assigned_at, user_id',
			['id' => $itemId],
		)->fetchAll(\PDO::FETCH_COLUMN));
		}

	/**
	 * Makes an item's assignees exactly $userIds. Those kept keep who
	 * assigned them and when. The caller has checked every new one may see
	 * the project's items.
	 *
	 * @param list<int> $userIds
	 * @return array{added:list<int>, removed:list<int>}
	 */
	public function set(int $itemId, array $userIds, ?int $by): array
		{
		$current = $this->userIds($itemId);
		$want    = array_values(array_unique(array_map('intval', $userIds)));
		$added   = array_values(array_diff($want, $current));
		$removed = array_values(array_diff($current, $want));

		foreach ($removed as $uid)
			{
			$this->scoped(
				'DELETE FROM {T} WHERE {SCOPE} AND item_id = :id AND user_id = :uid',
				['id' => $itemId, 'uid' => $uid],
			);
			}

		if ($added !== [])
			{
			$now = (string) $this->unscoped('SELECT NOW()')->fetchColumn();

			foreach ($added as $uid)
				{
				$this->insertScoped([
					'item_id'        => $itemId,
					'user_id'        => $uid,
					'assigned_by_id' => $by,
					'assigned_at'    => $now,
					]);
				}
			}

		return ['added' => $added, 'removed' => $removed];
		}

	/**
	 * Assignees for a new item (Copy project): no rows to compare against,
	 * so no read first. $at is the copy's one database time.
	 *
	 * @param list<int> $userIds
	 */
	public function addToNew(int $itemId, array $userIds, ?int $by, string $at): void
		{
		foreach (array_values(array_unique(array_map('intval', $userIds))) as $uid)
			{
			$this->insertScoped([
				'item_id'        => $itemId,
				'user_id'        => $uid,
				'assigned_by_id' => $by,
				'assigned_at'    => $at,
				]);
			}
		}

	/**
	 * Is $userId assigned to every one of $itemIds? (The done_assigned
	 * rule, plan section 3: completing with that right alone is refused if
	 * anything open beneath is not also yours.)
	 *
	 * @param list<int> $itemIds
	 * @return list<int> the ones not assigned to $userId
	 */
	public function notAssignedTo(int $userId, array $itemIds): array
		{
		if ($itemIds === [])
			{
			return [];
			}

		[$in, $params] = self::inList($itemIds);

		$mine = array_map('intval', $this->scoped(
			"SELECT item_id FROM {T} WHERE {SCOPE} AND user_id = :uid AND item_id IN ({$in})",
			$params + ['uid' => $userId],
		)->fetchAll(\PDO::FETCH_COLUMN));

		return array_values(array_diff(array_map('intval', $itemIds), $mine));
		}

	/**
	 * @param list<int> $ids
	 * @return array{0:string, 1:array<string,int>}
	 */
	private static function inList(array $ids, string $prefix = 'i'): array
		{
		$marks  = [];
		$params = [];

		foreach (array_values($ids) as $n => $id)
			{
			$marks[]                 = ":{$prefix}{$n}";
			$params["{$prefix}{$n}"] = (int) $id;
			}

		return [implode(',', $marks), $params];
		}
	}
