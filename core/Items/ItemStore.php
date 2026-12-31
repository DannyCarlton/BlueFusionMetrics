<?php
declare(strict_types=1);

namespace Bfm\Core\Items;

use Bfm\Core\Db\TenantRepository;

/**
 * items (C2-BUILDPLAN.md section 2).
 *
 * Storage only: ItemService decides what may change, checks levels and
 * logs it. Machinery: never on Deps.
 *
 * Trees of items are walked in memory with ProjectTree (it needs only
 * id => ['parentId' => ...]), loading one project's items at a time.
 *
 * States, as stored:
 *   completed_at   done. completed_with_id is the item whose Complete click
 *                  did it (itself or one above it); completed_with_project_id
 *                  is set instead when the click was on a project (P-1 A).
 *                  A reopen reverses exactly one click.
 *   deleted_at     in the bin. Copied down the subtree (unlike projects),
 *                  with deleted_with_id = the item clicked, so every list
 *                  reads deleted_at IS NULL and nothing walks up.
 *
 * Times: completed_at, deleted_at, created_at and updated_at use the
 * database clock, as projects do (one clock, the B1 rule). due_at is the
 * one column held in UTC (Q4 B); the service converts it.
 */
final class ItemStore extends TenantRepository
	{
	/** Columns every reader gets (notes only from find()). */
	private const COLUMNS = 'id, project_id, parent_id, level, title, start_on, due_on, due_at, priority, position,'
		. ' completed_at, completed_by_id, completed_with_id, completed_with_project_id,'
		. ' deleted_at, deleted_by_id, deleted_with_id, created_by_id, created_at, updated_at,'
		. ' comments_closed_at, comments_closed_by_id';

	/** What update() may change; everything else has its own method. */
	private const EDITABLE = ['title', 'notes', 'start_on', 'due_on', 'due_at', 'priority'];

	protected function table(): string
		{
		return 'items';
		}

	/**
	 * One project's items, keyed by id, in reading order: level, then
	 * parent, then hand order. Binned items are left out unless asked for.
	 *
	 * @return array<int, array<string,mixed>> each as shape() returns
	 */
	public function forProject(int $projectId, bool $withBinned = false): array
		{
		$out = [];

		foreach ($this->scoped(
			'SELECT ' . self::COLUMNS . ' FROM {T} WHERE {SCOPE} AND project_id = :pid'
			. ($withBinned ? '' : ' AND deleted_at IS NULL')
			. ' ORDER BY level, parent_id, position, id',
			['pid' => $projectId],
		)->fetchAll() as $r)
			{
			$out[(int) $r['id']] = self::shape($r);
			}

		return $out;
		}

	/**
	 * One item with its notes, binned or not, or null.
	 *
	 * @return array<string,mixed>|null shape() plus 'notes'
	 */
	public function find(int $id): ?array
		{
		$r = $this->scoped(
			'SELECT ' . self::COLUMNS . ', notes FROM {T} WHERE {SCOPE} AND id = :id',
			['id' => $id],
		)->fetch();

		return $r === false ? null : self::shape($r) + ['notes' => $r['notes'] === null ? null : (string) $r['notes']];
		}

	/**
	 * A new item, last among its siblings. The caller has checked level,
	 * parent and fields.
	 *
	 * @param array<string,mixed> $fields any of EDITABLE except title
	 */
	public function create(int $projectId, ?int $parentId, int $level, string $title, ?int $createdBy, array $fields = []): int
		{
		$row = [
			'project_id'    => $projectId,
			'parent_id'     => $parentId,
			'level'         => $level,
			'title'         => $title,
			'priority'      => 2,
			'position'      => $this->nextPosition($projectId, $parentId),
			'created_by_id' => $createdBy,
			'created_at'    => $this->now(),
			];

		foreach (self::only($fields) as $k => $v)
			{
			if ($k !== 'title')
				{
				$row[$k] = $v;
				}
			}

		return $this->insertScoped($row);
		}

	/**
	 * Changes details. Only EDITABLE columns; anything else is a coding
	 * error.
	 *
	 * @param array<string,mixed> $fields
	 */
	public function update(int $id, array $fields): bool
		{
		$fields = self::only($fields);

		if ($fields === [])
			{
			return false;
			}

		$set    = [];
		$params = ['id' => $id];

		foreach ($fields as $k => $v)
			{
			$set[]            = "`{$k}` = :f_{$k}";
			$params["f_{$k}"] = $v;
			}

		return $this->scoped(
			'UPDATE {T} SET ' . implode(', ', $set) . ', updated_at = NOW() WHERE {SCOPE} AND id = :id',
			$params,
		)->rowCount() === 1;
		}

	/** Hand order: 10 past the last sibling (binned ones count, so a restore never collides). */
	public function nextPosition(int $projectId, ?int $parentId): int
		{
		$max = $this->scoped(
			'SELECT MAX(position) FROM {T} WHERE {SCOPE} AND project_id = :pid AND '
			. ($parentId === null ? 'parent_id IS NULL' : 'parent_id = :parent'),
			$parentId === null ? ['pid' => $projectId] : ['pid' => $projectId, 'parent' => $parentId],
		)->fetchColumn();

		return ($max === null || $max === false ? 0 : (int) $max) + 10;
		}

	/**
	 * Sets the hand order of one set of siblings to 10, 20, 30... in the
	 * order given. The caller has checked they are exactly the siblings.
	 *
	 * @param list<int> $orderedIds
	 */
	public function reorder(array $orderedIds): void
		{
		$position = 0;

		foreach ($orderedIds as $id)
			{
			$position += 10;
			$this->scoped(
				'UPDATE {T} SET position = :pos, updated_at = NOW() WHERE {SCOPE} AND id = :id',
				['pos' => $position, 'id' => $id],
			);
			}
		}

	/**
	 * Marks the given items done, those open and not binned, as one click
	 * on an item ($withItemId) or on a project ($withProjectId), never both.
	 * Returns how many changed.
	 *
	 * @param list<int> $ids
	 */
	public function complete(array $ids, ?int $by, ?int $withItemId, ?int $withProjectId = null): int
		{
		if ($ids === [])
			{
			return 0;
			}

		if (($withItemId === null) === ($withProjectId === null))
			{
			throw new \LogicException('A completion comes from exactly one click: an item or a project.');
			}

		[$in, $params] = self::inList($ids);

		return $this->scoped(
			'UPDATE {T} SET completed_at = NOW(), completed_by_id = :by, completed_with_id = :wi,'
			. ' completed_with_project_id = :wp, updated_at = NOW()'
			. " WHERE {SCOPE} AND completed_at IS NULL AND deleted_at IS NULL AND id IN ({$in})",
			$params + ['by' => $by, 'wi' => $withItemId, 'wp' => $withProjectId],
		)->rowCount();
		}

	/**
	 * Ids done by one click on item $itemId (itself included), not binned.
	 *
	 * @return list<int>
	 */
	public function completedWith(int $itemId): array
		{
		return array_map('intval', $this->scoped(
			'SELECT id FROM {T} WHERE {SCOPE} AND completed_with_id = :id AND deleted_at IS NULL',
			['id' => $itemId],
		)->fetchAll(\PDO::FETCH_COLUMN));
		}

	/**
	 * Ids done by one click on project $projectId (P-1 A), not binned.
	 *
	 * @return list<int>
	 */
	public function completedWithProject(int $projectId): array
		{
		return array_map('intval', $this->scoped(
			'SELECT id FROM {T} WHERE {SCOPE} AND completed_with_project_id = :pid AND deleted_at IS NULL',
			['pid' => $projectId],
		)->fetchAll(\PDO::FETCH_COLUMN));
		}

	/**
	 * Open, unbinned items in the given projects: what a project's Complete
	 * click reaches (P-1 A).
	 *
	 * @param list<int> $projectIds
	 * @return list<int>
	 */
	public function openIn(array $projectIds): array
		{
		if ($projectIds === [])
			{
			return [];
			}

		[$in, $params] = self::inList($projectIds);

		return array_map('intval', $this->scoped(
			"SELECT id FROM {T} WHERE {SCOPE} AND project_id IN ({$in}) AND completed_at IS NULL AND deleted_at IS NULL",
			$params,
		)->fetchAll(\PDO::FETCH_COLUMN));
		}

	/**
	 * Items in $projectIds that one of the project clicks in $clicks marked
	 * done: what a project's reopen reverses (P-1 A).
	 *
	 * @param list<int> $clicks project ids whose Complete click counts
	 * @param list<int> $projectIds the projects being reopened
	 * @return list<int>
	 */
	public function doneByProjectClicks(array $clicks, array $projectIds): array
		{
		if ($clicks === [] || $projectIds === [])
			{
			return [];
			}

		[$in, $params]   = self::inList($projectIds);
		[$in2, $params2] = self::inList($clicks, 'k');

		return array_map('intval', $this->scoped(
			"SELECT id FROM {T} WHERE {SCOPE} AND project_id IN ({$in}) AND completed_with_project_id IN ({$in2})",
			$params + $params2,
		)->fetchAll(\PDO::FETCH_COLUMN));
		}

	/**
	 * Items per project (the affected page's counts for actions that take a
	 * project's items with it), outside the bin unless asked for.
	 *
	 * @param list<int> $projectIds
	 * @return array<int,int> project id => count; none left out
	 */
	public function countIn(array $projectIds, bool $withBinned = false): array
		{
		if ($projectIds === [])
			{
			return [];
			}

		[$in, $params] = self::inList($projectIds);
		$out = [];

		foreach ($this->scoped(
			"SELECT project_id, COUNT(*) AS n FROM {T} WHERE {SCOPE} AND project_id IN ({$in})"
			. ($withBinned ? '' : ' AND deleted_at IS NULL') . ' GROUP BY project_id',
			$params,
		)->fetchAll() as $r)
			{
			$out[(int) $r['project_id']] = (int) $r['n'];
			}

		return $out;
		}

	/**
	 * Clears "done" on the given items. Returns how many changed.
	 *
	 * @param list<int> $ids
	 */
	public function reopen(array $ids): int
		{
		if ($ids === [])
			{
			return 0;
			}

		[$in, $params] = self::inList($ids);

		return $this->scoped(
			'UPDATE {T} SET completed_at = NULL, completed_by_id = NULL, completed_with_id = NULL,'
			. ' completed_with_project_id = NULL, updated_at = NOW()'
			. " WHERE {SCOPE} AND completed_at IS NOT NULL AND id IN ({$in})",
			$params,
		)->rowCount();
		}

	/**
	 * Puts the given items in the bin, those not there already, as one
	 * Delete click on $withId. Returns how many changed.
	 *
	 * @param list<int> $ids the item clicked and everything beneath it
	 */
	public function bin(array $ids, ?int $by, int $withId): int
		{
		if ($ids === [])
			{
			return 0;
			}

		[$in, $params] = self::inList($ids);

		return $this->scoped(
			'UPDATE {T} SET deleted_at = NOW(), deleted_by_id = :by, deleted_with_id = :with, updated_at = NOW()'
			. " WHERE {SCOPE} AND deleted_at IS NULL AND id IN ({$in})",
			$params + ['by' => $by, 'with' => $withId],
		)->rowCount();
		}

	/**
	 * Takes out of the bin exactly what one Delete click put there. An item
	 * binned on its own earlier keeps its own deleted_with_id and stays.
	 */
	public function restore(int $withId): int
		{
		return $this->scoped(
			'UPDATE {T} SET deleted_at = NULL, deleted_by_id = NULL, deleted_with_id = NULL, updated_at = NOW()'
			. ' WHERE {SCOPE} AND deleted_with_id = :with',
			['with' => $withId],
		)->rowCount();
		}

	/**
	 * Binned items that were clicked (deleted_with_id = id) in one project,
	 * oldest first: the project's bin page.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function binned(int $projectId): array
		{
		return array_map(self::shape(...), $this->scoped(
			'SELECT ' . self::COLUMNS . ' FROM {T} WHERE {SCOPE} AND project_id = :pid AND deleted_with_id = id'
			. ' ORDER BY deleted_at, id',
			['pid' => $projectId],
		)->fetchAll());
		}

	/**
	 * How many items were clicked into each project's bin (deleted_with_id
	 * = id): the site bin's line per project. One query.
	 *
	 * @param list<int> $projectIds
	 * @return array<int,int> project id => count; projects with none left out
	 */
	public function binnedCounts(array $projectIds): array
		{
		if ($projectIds === [])
			{
			return [];
			}

		[$in, $params] = self::inList($projectIds);
		$out = [];

		foreach ($this->scoped(
			"SELECT project_id, COUNT(*) AS n FROM {T} WHERE {SCOPE} AND project_id IN ({$in}) AND deleted_with_id = id GROUP BY project_id",
			$params,
		)->fetchAll() as $r)
			{
			$out[(int) $r['project_id']] = (int) $r['n'];
			}

		return $out;
		}

	/**
	 * Moves an item: a new parent (the caller checked it is one level up, or
	 * the top for level 1), last among its new siblings, and, with
	 * everything beneath it, a new project.
	 *
	 * C3: the comments on every moved item follow (comments.project_id is
	 * kept equal to its item's, C3-BUILDPLAN.md section 2). C4: so do the
	 * files on those items and on their comments ("files follow their
	 * thing"). Done here, the one place items.project_id changes, so no
	 * caller can move an item and leave its comments or files behind.
	 *
	 * @param list<int> $subtreeIds the item and everything beneath it
	 */
	public function move(int $id, array $subtreeIds, int $projectId, ?int $parentId): void
		{
		$this->scoped(
			'UPDATE {T} SET parent_id = :parent, position = :pos, updated_at = NOW() WHERE {SCOPE} AND id = :id',
			['parent' => $parentId, 'pos' => $this->nextPosition($projectId, $parentId), 'id' => $id],
		);

		if ($subtreeIds === [])
			{
			return;
			}

		[$in, $params] = self::inList($subtreeIds);

		$this->scoped(
			"UPDATE {T} SET project_id = :pid WHERE {SCOPE} AND id IN ({$in})",
			$params + ['pid' => $projectId],
		);

		$this->pdo->prepare(
			'UPDATE comments c JOIN item_comments l ON l.comment_id = c.id AND l.account_id = c.account_id'
			. " SET c.project_id = :pid WHERE c.account_id = :aid AND l.item_id IN ({$in})"
		)->execute($params + ['pid' => $projectId, 'aid' => $this->tenant->accountId()]);

		$this->pdo->prepare(
			'UPDATE files f JOIN item_files l ON l.file_id = f.id AND l.account_id = f.account_id'
			. " SET f.project_id = :pid, f.updated_at = NOW() WHERE f.account_id = :aid AND l.item_id IN ({$in})"
		)->execute($params + ['pid' => $projectId, 'aid' => $this->tenant->accountId()]);

		$this->pdo->prepare(
			'UPDATE files f JOIN comment_files cf ON cf.file_id = f.id AND cf.account_id = f.account_id'
			. ' JOIN item_comments l ON l.comment_id = cf.comment_id AND l.account_id = cf.account_id'
			. " SET f.project_id = :pid, f.updated_at = NOW() WHERE f.account_id = :aid AND l.item_id IN ({$in})"
		)->execute($params + ['pid' => $projectId, 'aid' => $this->tenant->accountId()]);
		}

	/**
	 * After a move: a completion that came from a click outside the moved
	 * items (an item above the old place, or a project) becomes the item's
	 * own, so reopening the old parent never reaches into the new place.
	 *
	 * @param list<int> $ids the moved item and everything beneath it
	 */
	public function ownCompletions(array $ids): int
		{
		if ($ids === [])
			{
			return 0;
			}

		[$in, $params]   = self::inList($ids);
		[$in2, $params2] = self::inList($ids, 'k');

		return $this->scoped(
			'UPDATE {T} SET completed_with_id = id, completed_with_project_id = NULL'
			. " WHERE {SCOPE} AND id IN ({$in}) AND completed_at IS NOT NULL"
			. " AND (completed_with_project_id IS NOT NULL OR completed_with_id NOT IN ({$in2}))",
			$params + $params2,
		)->rowCount();
		}

	/**
	 * After a project move (C1 Q6 A): items done by a Complete click on a
	 * project outside the moved ones count as done by their own project's
	 * click instead, so reopening the moved project reaches them and
	 * reopening the old parent never reaches into the new place.
	 *
	 * @param list<int> $projectIds the moved project and everything beneath it
	 */
	public function ownProjectCompletions(array $projectIds): int
		{
		if ($projectIds === [])
			{
			return 0;
			}

		[$in, $params]   = self::inList($projectIds);
		[$in2, $params2] = self::inList($projectIds, 'k');

		return $this->scoped(
			'UPDATE {T} SET completed_with_project_id = project_id'
			. " WHERE {SCOPE} AND project_id IN ({$in}) AND completed_with_project_id IS NOT NULL"
			. " AND completed_with_project_id NOT IN ({$in2})",
			$params + $params2,
		)->rowCount();
		}

	/** The account this store works in (for ItemPurger, which names it in every query). */
	public function accountId(): int
		{
		return $this->tenant->accountId();
		}

	/**
	 * How many items (bin included) each level of a project holds: what the
	 * setup page checks before a level name is removed (plan section 4).
	 *
	 * @return array<int,int> level => count, levels with none left out
	 */
	public function countByLevel(int $projectId): array
		{
		$out = [];

		foreach ($this->scoped(
			'SELECT level, COUNT(*) AS n FROM {T} WHERE {SCOPE} AND project_id = :pid GROUP BY level ORDER BY level',
			['pid' => $projectId],
		)->fetchAll() as $r)
			{
			$out[(int) $r['level']] = (int) $r['n'];
			}

		return $out;
		}

	/**
	 * Done / total over items with nothing beneath them, not binned, per
	 * project (Q11 B): the project tree's counts, one query for the page.
	 *
	 * @param list<int> $projectIds
	 * @return array<int, array{done:int, total:int}> projects with no items left out
	 */
	public function leafCountsByProject(array $projectIds): array
		{
		if ($projectIds === [])
			{
			return [];
			}

		[$in, $params] = self::inList($projectIds);

		$out = [];

		foreach ($this->scoped(
			'SELECT project_id, COUNT(*) AS total, SUM(completed_at IS NOT NULL) AS done FROM {T}'
			. " WHERE {SCOPE} AND project_id IN ({$in}) AND deleted_at IS NULL"
			. ' AND NOT EXISTS (SELECT 1 FROM `items` c WHERE c.parent_id = `items`.id'
			. ' AND c.account_id = `items`.account_id AND c.deleted_at IS NULL)'
			. ' GROUP BY project_id',
			$params,
		)->fetchAll() as $r)
			{
			$out[(int) $r['project_id']] = ['done' => (int) $r['done'], 'total' => (int) $r['total']];
			}

		return $out;
		}

	/**
	 * The due dates of one project's open items up to and including $lastDay,
	 * each different one once with how many share it: for the numbers beside
	 * the project's title (LOOK Part 5). ItemDates::when() sorts them out.
	 *
	 * @param string $before the moment $lastDay ends for the viewer, in UTC
	 * @return list<array{dueOn:?string, dueAt:?string, n:int}>
	 */
	public function openDueBy(int $projectId, string $lastDay, string $before): array
		{
		return array_map(static fn (array $r): array => [
			'dueOn' => $r['due_on'] === null ? null : (string) $r['due_on'],
			'dueAt' => $r['due_at'] === null ? null : (string) $r['due_at'],
			'n'     => (int) $r['n'],
			], $this->scoped(
			'SELECT due_on, due_at, COUNT(*) AS n FROM {T} WHERE {SCOPE}'
			. ' AND project_id = :pid AND completed_at IS NULL AND deleted_at IS NULL'
			. ' AND (due_on <= :last OR due_at < :before) GROUP BY due_on, due_at',
			['pid' => $projectId, 'last' => $lastDay, 'before' => $before],
		)->fetchAll());
		}

	/**
	 * Open, unbinned, dated items assigned to $userId in the given projects,
	 * whose start day is not after $today: "due for me" (plan section 9).
	 * One query per person, through item_assignees' (account_id, user_id)
	 * index. Undated items and items not started yet are left out here.
	 *
	 * @param list<int> $projectIds
	 * @return list<array<string,mixed>> each as shape() returns
	 */
	public function openAssignedTo(int $userId, array $projectIds, string $today): array
		{
		if ($projectIds === [])
			{
			return [];
			}

		[$in, $params] = self::inList($projectIds);

		return array_map(self::shape(...), $this->scoped(
			'SELECT ' . self::COLUMNS . ' FROM {T} WHERE {SCOPE}'
			. " AND project_id IN ({$in}) AND completed_at IS NULL AND deleted_at IS NULL"
			. ' AND (due_on IS NOT NULL OR due_at IS NOT NULL) AND (start_on IS NULL OR start_on <= :today)'
			. ' AND id IN (SELECT item_id FROM item_assignees WHERE account_id = :aid AND user_id = :uid)',
			$params + ['today' => $today, 'aid' => $this->tenant->accountId(), 'uid' => $userId],
		)->fetchAll());
		}

	/**
	 * The first of openAssignedTo() still to come (LOOK Part 6a): at most two,
	 * the first due on a day from $today on and the first due at a moment from
	 * $now (UTC) on. ItemService::nextDue() says which of the two is sooner.
	 *
	 * @param list<int> $projectIds
	 * @return list<array<string,mixed>> each as shape() returns
	 */
	public function nextAssignedTo(int $userId, array $projectIds, string $today, string $now): array
		{
		if ($projectIds === [])
			{
			return [];
			}

		[$in, $params] = self::inList($projectIds);
		$out           = [];

		foreach (['due_on' => $today, 'due_at' => $now] as $column => $from)
			{
			$row = $this->scoped(
				'SELECT ' . self::COLUMNS . ' FROM {T} WHERE {SCOPE}'
				. " AND project_id IN ({$in}) AND completed_at IS NULL AND deleted_at IS NULL"
				. " AND {$column} >= :from AND (start_on IS NULL OR start_on <= :today)"
				. ' AND id IN (SELECT item_id FROM item_assignees WHERE account_id = :aid AND user_id = :uid)'
				. " ORDER BY {$column}, priority, title, id LIMIT 1",
				$params + ['from' => $from, 'today' => $today, 'aid' => $this->tenant->accountId(), 'uid' => $userId],
			)->fetch();

			if ($row !== false)
				{
				$out[] = self::shape($row);
				}
			}

		return $out;
		}

	/**
	 * Every item's notes in one project (bin left out), for Copy project:
	 * forProject() leaves notes out.
	 *
	 * @return array<int,?string> item id => notes
	 */
	public function notesFor(int $projectId): array
		{
		$out = [];

		foreach ($this->scoped(
			'SELECT id, notes FROM {T} WHERE {SCOPE} AND project_id = :pid AND deleted_at IS NULL AND notes IS NOT NULL',
			['pid' => $projectId],
		)->fetchAll() as $r)
			{
			$out[(int) $r['id']] = (string) $r['notes'];
			}

		return $out;
		}

	/**
	 * One copied item (Copy project): open, outside the bin, at the position
	 * given. The caller has mapped project and parent to the copies and
	 * checked the level. $createdAt is the database time read once for the
	 * whole copy (one clock), so a large copy does not ask for it per item.
	 *
	 * @param array{project_id:int, parent_id:?int, level:int, title:string, notes:?string, start_on:?string, due_on:?string, due_at:?string, priority:int, position:int, created_by_id:?int} $row
	 */
	public function insertCopy(array $row, string $createdAt): int
		{
		$keys = ['project_id', 'parent_id', 'level', 'title', 'notes', 'start_on', 'due_on', 'due_at', 'priority', 'position', 'created_by_id'];
		$data = [];

		foreach ($keys as $k)
			{
			if (!array_key_exists($k, $row))
				{
				throw new \LogicException("insertCopy needs \"{$k}\".");
				}

			$data[$k] = $row[$k];
			}

		return $this->insertScoped($data + ['created_at' => $createdAt]);
		}

	/** The current database time (one clock for everything, B1 rule). */
	public function now(): string
		{
		return (string) $this->unscoped('SELECT NOW()')->fetchColumn();
		}

	// ------------------------------------------------------------ helpers

	/**
	 * @param array<string,mixed> $r
	 * @return array<string,mixed>
	 */
	private static function shape(array $r): array
		{
		$int = static fn (mixed $v): ?int => $v === null ? null : (int) $v;
		$str = static fn (mixed $v): ?string => $v === null ? null : (string) $v;

		return [
			'id'                     => (int) $r['id'],
			'projectId'              => (int) $r['project_id'],
			'parentId'               => $int($r['parent_id']),
			'level'                  => (int) $r['level'],
			'title'                  => (string) $r['title'],
			'startOn'                => $str($r['start_on']),
			'dueOn'                  => $str($r['due_on']),
			'dueAt'                  => $str($r['due_at']),
			'priority'               => (int) $r['priority'],
			'position'               => (int) $r['position'],
			'completedAt'            => $str($r['completed_at']),
			'completedBy'            => $int($r['completed_by_id']),
			'completedWithId'        => $int($r['completed_with_id']),
			'completedWithProjectId' => $int($r['completed_with_project_id']),
			'deletedAt'              => $str($r['deleted_at']),
			'deletedBy'              => $int($r['deleted_by_id']),
			'deletedWithId'          => $int($r['deleted_with_id']),
			'createdBy'              => $int($r['created_by_id']),
			'createdAt'              => (string) $r['created_at'],
			'updatedAt'              => $str($r['updated_at']),
			'commentsClosedAt'       => $str($r['comments_closed_at'] ?? null),
			'commentsClosedBy'       => $int($r['comments_closed_by_id'] ?? null),
			];
		}

	/**
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed>
	 */
	private static function only(array $fields): array
		{
		foreach (array_keys($fields) as $k)
			{
			if (!in_array($k, self::EDITABLE, true))
				{
				throw new \LogicException("ItemStore cannot set \"{$k}\" here.");
				}
			}

		return $fields;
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
