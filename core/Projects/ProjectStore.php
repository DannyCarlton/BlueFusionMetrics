<?php
declare(strict_types=1);

namespace Bfm\Core\Projects;

use Bfm\Core\Db\TenantRepository;

/**
 * projects (B3 slice, grown in C1: C1-BUILDPLAN.md sections 2 and 5).
 *
 * Storage only: ProjectService decides what may change, what follows
 * beneath (ProjectTree), and logs it. Machinery: never on Deps.
 *
 * States, as stored:
 *   completed_at       done; completed_with_id says which Complete click did
 *                      it (the project itself, or one above), so a reopen
 *                      reverses exactly that click
 *   archived_at        archived, with everything beneath (inherited, not
 *                      copied down: ProjectTree::firstWith)
 *   deleted_at         in the bin, the same way
 */
final class ProjectStore extends TenantRepository
	{
	/**
	 * Columns every reader gets (description only from find()). kind (M1,
	 * migration 0016): a module's project kind, or NULL; written by create()
	 * and setKind() (Part 13 step 23b), which ProjectService decides, and set
	 * back to NULL by ModuleKinds::clearAccount() (Part 17).
	 */
	private const COLUMNS = 'id, parent_id, name, visibility, priority, color, status_id, status_set_by_id,'
		. ' status_set_at, start_on, due_on, completed_at, completed_by_id, completed_with_id, archived_at,'
		. ' archived_by_id, deleted_at, deleted_by_id, created_by_id, created_at, updated_at, kind';

	/** What update() may change; everything else has its own method. */
	private const EDITABLE = ['name', 'description', 'start_on', 'due_on', 'priority', 'color'];

	protected function table(): string
		{
		return 'projects';
		}

	/**
	 * Every project in the account, binned and archived ones included,
	 * keyed by id, ordered by priority then name. A small site has a few
	 * hundred at most; the permission check loads this once per request.
	 *
	 * @return array<int, array<string,mixed>> each as shape() returns
	 */
	public function tree(): array
		{
		$out = [];

		foreach ($this->scoped(
			'SELECT ' . self::COLUMNS . ' FROM {T} WHERE {SCOPE} ORDER BY priority, name, id'
		)->fetchAll() as $r)
			{
			$out[(int) $r['id']] = self::shape($r);
			}

		return $out;
		}

	/**
	 * One project with its description, or null.
	 *
	 * @return array<string,mixed>|null shape() plus 'description'
	 */
	public function find(int $id): ?array
		{
		$r = $this->scoped(
			'SELECT ' . self::COLUMNS . ', description FROM {T} WHERE {SCOPE} AND id = :id',
			['id' => $id],
		)->fetch();

		return $r === false ? null : self::shape($r) + ['description' => (string) ($r['description'] ?? '')];
		}

	/**
	 * A tree from tree() in reading order: each project followed by the
	 * projects inside it, with how deep it sits (0 = top level). Only the
	 * ids in $keep are returned when it is given; a kept project whose parent
	 * is not kept is shown at the depth it has in the full tree.
	 *
	 * @param array<int, array<string,mixed>> $tree
	 * @param list<int>|null $keep
	 * @return list<array<string,mixed>> tree entries plus 'depth'
	 */
	public static function inOrder(array $tree, ?array $keep = null): array
		{
		$children = ProjectTree::children($tree);
		$keepSet  = $keep === null ? null : array_flip($keep);
		$out      = [];
		$seen     = [];

		$walk = static function (int $parent, int $depth) use (&$walk, &$out, &$seen, $children, $tree, $keepSet): void
			{
			foreach ($children[$parent] ?? [] as $id)
				{
				if (isset($seen[$id]))
					{
					continue;
					}

				$seen[$id] = true;

				if ($keepSet === null || isset($keepSet[$id]))
					{
					$out[] = $tree[$id] + ['depth' => $depth];
					}

				$walk($id, $depth + 1);
				}
			};

		$walk(0, 0);

		return $out;
		}

	/**
	 * A new project. $fields may hold any of EDITABLE except name. $kind: a
	 * module's kind (the caller has checked it is one), or null for a plain
	 * project.
	 *
	 * @param array<string,mixed> $fields
	 */
	public function create(string $name, ?int $parentId, ?int $createdBy, string $visibility = 'members', array $fields = [],
		?string $kind = null): int
		{
		if (!in_array($visibility, ['members', 'open'], true))
			{
			throw new \InvalidArgumentException('Visibility is members or open.');
			}

		self::mustBeKind($kind);

		$row = [
			'parent_id'     => $parentId,
			'name'          => $name,
			'description'   => null,
			'priority'      => 2,
			'visibility'    => $visibility,
			'created_by_id' => $createdBy,
			'created_at'    => $this->now(),
			'kind'          => $kind,
			];

		foreach (self::only($fields) as $k => $v)
			{
			if ($k !== 'name')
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
			$set[]       = "`{$k}` = :f_{$k}";
			$params["f_{$k}"] = $v;
			}

		return $this->scoped(
			'UPDATE {T} SET ' . implode(', ', $set) . ', updated_at = NOW() WHERE {SCOPE} AND id = :id',
			$params,
		)->rowCount() === 1;
		}

	public function setVisibility(int $projectId, string $visibility): bool
		{
		if (!in_array($visibility, ['members', 'open'], true))
			{
			throw new \InvalidArgumentException('Visibility is members or open.');
			}

		return $this->scoped(
			'UPDATE {T} SET visibility = :v, updated_at = NOW() WHERE {SCOPE} AND id = :id',
			['v' => $visibility, 'id' => $projectId],
		)->rowCount() === 1;
		}

	/**
	 * Locks the project's row until the caller's transaction ends (setKind's
	 * count of a module's rows naming it, Part 13 step 23b). Inside a
	 * transaction only.
	 */
	public function lockRow(int $id): void
		{
		$this->scoped('SELECT id FROM {T} WHERE {SCOPE} AND id = :id FOR UPDATE', ['id' => $id])->fetchAll();
		}

	/** A module's kind, or null for a plain project (the caller decides whether the change is allowed). */
	public function setKind(int $id, ?string $kind): bool
		{
		self::mustBeKind($kind);

		return $this->scoped(
			'UPDATE {T} SET kind = :k, updated_at = NOW() WHERE {SCOPE} AND id = :id',
			['k' => $kind, 'id' => $id],
		)->rowCount() === 1;
		}

	/** A status from this project's own labels, or none (the caller checks the label belongs here). */
	public function setStatus(int $id, ?int $statusId, ?int $by): bool
		{
		return $this->scoped(
			'UPDATE {T} SET status_id = :sid, status_set_by_id = :by, status_set_at = '
			. ($statusId === null ? 'NULL' : 'NOW()') . ', updated_at = NOW() WHERE {SCOPE} AND id = :id',
			['sid' => $statusId, 'by' => $statusId === null ? null : $by, 'id' => $id],
		)->rowCount() === 1;
		}

	/**
	 * Marks the given projects done, those not done already, as one click
	 * on $withId. Returns how many changed.
	 *
	 * @param list<int> $ids
	 */
	public function complete(array $ids, ?int $by, int $withId): int
		{
		if ($ids === [])
			{
			return 0;
			}

		[$in, $params] = self::inList($ids);

		return $this->scoped(
			"UPDATE {T} SET completed_at = NOW(), completed_by_id = :by, completed_with_id = :with, updated_at = NOW()"
			. " WHERE {SCOPE} AND completed_at IS NULL AND id IN ({$in})",
			$params + ['by' => $by, 'with' => $withId],
		)->rowCount();
		}

	/**
	 * Clears "done" on the given projects. Returns how many changed.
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
			"UPDATE {T} SET completed_at = NULL, completed_by_id = NULL, completed_with_id = NULL, updated_at = NOW()"
			. " WHERE {SCOPE} AND completed_at IS NOT NULL AND id IN ({$in})",
			$params,
		)->rowCount();
		}

	public function setArchived(int $id, bool $archived, ?int $by): bool
		{
		return $this->scoped(
			'UPDATE {T} SET archived_at = ' . ($archived ? 'NOW()' : 'NULL') . ', archived_by_id = :by, updated_at = NOW()'
			. ' WHERE {SCOPE} AND id = :id AND archived_at IS ' . ($archived ? 'NULL' : 'NOT NULL'),
			['by' => $archived ? $by : null, 'id' => $id],
		)->rowCount() === 1;
		}

	public function setDeleted(int $id, bool $deleted, ?int $by): bool
		{
		return $this->scoped(
			'UPDATE {T} SET deleted_at = ' . ($deleted ? 'NOW()' : 'NULL') . ', deleted_by_id = :by, updated_at = NOW()'
			. ' WHERE {SCOPE} AND id = :id AND deleted_at IS ' . ($deleted ? 'NULL' : 'NOT NULL'),
			['by' => $deleted ? $by : null, 'id' => $id],
		)->rowCount() === 1;
		}

	/** The caller has checked the new parent is not $id or beneath it. */
	public function setParent(int $id, ?int $parentId): bool
		{
		return $this->scoped(
			'UPDATE {T} SET parent_id = :p, updated_at = NOW() WHERE {SCOPE} AND id = :id',
			['p' => $parentId, 'id' => $id],
		)->rowCount() === 1;
		}

	/**
	 * After a move: a completion that came from a click on a project outside
	 * the moved ones becomes the project's own, so reopening the old parent
	 * never reaches into the place it moved to.
	 *
	 * @param list<int> $ids the moved project and everything beneath it
	 */
	public function ownCompletions(array $ids): int
		{
		if ($ids === [])
			{
			return 0;
			}

		[$in, $params] = self::inList($ids);
		[$in2, $params2] = self::inList($ids, 'k');

		return $this->scoped(
			"UPDATE {T} SET completed_with_id = id WHERE {SCOPE} AND id IN ({$in})"
			. " AND completed_with_id IS NOT NULL AND completed_with_id NOT IN ({$in2})",
			$params + $params2,
		)->rowCount();
		}

	/** The account this store works in (for ProjectPurger, which names it in every query). */
	public function accountId(): int
		{
		return $this->tenant->accountId();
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
			'id'              => (int) $r['id'],
			'parentId'        => $int($r['parent_id']),
			'name'            => (string) $r['name'],
			'visibility'      => (string) $r['visibility'],
			'priority'        => (int) $r['priority'],
			'color'           => $str($r['color']),
			'statusId'        => $int($r['status_id']),
			'statusSetBy'     => $int($r['status_set_by_id']),
			'statusSetAt'     => $str($r['status_set_at']),
			'startOn'         => $str($r['start_on']),
			'dueOn'           => $str($r['due_on']),
			'completedAt'     => $str($r['completed_at']),
			'completedBy'     => $int($r['completed_by_id']),
			'completedWithId' => $int($r['completed_with_id']),
			'archivedAt'      => $str($r['archived_at']),
			'archivedBy'      => $int($r['archived_by_id']),
			'deletedAt'       => $str($r['deleted_at']),
			'deletedBy'       => $int($r['deleted_by_id']),
			'createdBy'       => $int($r['created_by_id']),
			'createdAt'       => (string) $r['created_at'],
			'updatedAt'       => $str($r['updated_at']),
			'kind'            => $str($r['kind'] ?? null),
			];
		}

	/** A kind name in the form module.json's are (ModuleManifest::KIND_NAME), or null; anything else is a coding error. */
	private static function mustBeKind(?string $kind): void
		{
		if ($kind !== null && (strlen($kind) > \Bfm\Core\Modules\ModuleManifest::KIND_MAX
			|| preg_match(\Bfm\Core\Modules\ModuleManifest::KIND_NAME, $kind) !== 1))
			{
			throw new \LogicException('"' . $kind . '" is not a project kind\'s name.');
			}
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
				throw new \LogicException("ProjectStore::update cannot change \"{$k}\".");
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
			$marks[]               = ":{$prefix}{$n}";
			$params["{$prefix}{$n}"] = (int) $id;
			}

		return [implode(',', $marks), $params];
		}
	}
