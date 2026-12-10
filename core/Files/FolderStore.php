<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Db\TenantRepository;

/**
 * folders: a project's folders, inside each other to MAX_DEPTH levels
 * (C4 F1 C, §2).
 *
 * path holds the ids of the folder and every folder above it, top first:
 * '/12/45/' is folder 45 inside folder 12. A whole subtree is one LIKE
 * '/12/%' query, and a move rewrites path and depth for the folder and
 * everything under it in one UPDATE. Paths hold only digits and slashes,
 * so LIKE needs no escaping.
 *
 * Two folders of the same name side by side are refused by the database
 * (unique on parent_key, which is 0 at the top, so the top level counts
 * too). Names compare as the database compares them: letter case ignored.
 *
 * Storage only: the service checks depth and names first and refuses in
 * plain words; this class throws LogicException as the last line (with
 * the database's CHECK behind it). Machinery: never on Deps.
 */
final class FolderStore extends TenantRepository
	{
	public const MAX_DEPTH = 15;

	protected function table(): string
		{
		return 'folders';
		}

	/**
	 * A new folder in $parentId (null: the top of the Files page). The
	 * parent must be in the same project.
	 */
	public function create(int $projectId, ?int $parentId, string $name, int $authorId): int
		{
		$prefix = '/';
		$depth  = 1;

		if ($parentId !== null)
			{
			$parent = $this->find($parentId);

			if ($parent === null || $parent['projectId'] !== $projectId)
				{
				throw new \LogicException("Folder {$parentId} is not in project {$projectId}.");
				}

			$prefix = $parent['path'];
			$depth  = $parent['depth'] + 1;
			}

		if ($depth > self::MAX_DEPTH)
			{
			throw new \LogicException('Folders go ' . self::MAX_DEPTH . ' levels deep at most.');
			}

		$now = (string) $this->unscoped('SELECT NOW()')->fetchColumn();
		$id  = $this->insertScoped([
			'project_id' => $projectId,
			'parent_id'  => $parentId,
			'name'       => $name,
			'path'       => $prefix,
			'depth'      => $depth,
			'author_id'  => $authorId,
			'created_at' => $now,
			]);

		$this->scoped('UPDATE {T} SET path = :p WHERE {SCOPE} AND id = :id', ['p' => $prefix . $id . '/', 'id' => $id]);

		return $id;
		}

	/** @return array<string,mixed>|null */
	public function find(int $id): ?array
		{
		$r = $this->scoped('SELECT * FROM {T} WHERE {SCOPE} AND id = :id', ['id' => $id])->fetch();

		return $r === false ? null : self::shape($r);
		}

	/** Folders directly in $parentId (null: the top), not deleted, by name. @return list<array<string,mixed>> */
	public function children(int $projectId, ?int $parentId): array
		{
		return array_map(self::shape(...), $this->scoped(
			'SELECT * FROM {T} WHERE {SCOPE} AND project_id = :p AND parent_id <=> :par AND deleted_at IS NULL ORDER BY name, id',
			['p' => $projectId, 'par' => $parentId],
		)->fetchAll());
		}

	/**
	 * The folders above $id and $id itself, top first (the path across the
	 * top of a folder's page).
	 *
	 * @return list<array<string,mixed>>
	 */
	public function trail(int $id): array
		{
		$f = $this->find($id);

		if ($f === null)
			{
			return [];
			}

		$ids = self::idsIn($f['path']);
		[$in, $params] = self::inList($ids);
		$byId = [];

		foreach ($this->scoped("SELECT * FROM {T} WHERE {SCOPE} AND id IN ({$in})", $params)->fetchAll() as $r)
			{
			$byId[(int) $r['id']] = self::shape($r);
			}

		$out = [];

		foreach ($ids as $fid)
			{
			if (isset($byId[$fid]))
				{
				$out[] = $byId[$fid];
				}
			}

		return $out;
		}

	/** $id and every folder under it, deleted or not, shallowest first. @return list<int> */
	public function subtreeIds(int $id): array
		{
		$f = $this->find($id);

		if ($f === null)
			{
			return [];
			}

		return array_map('intval', $this->scoped(
			'SELECT id FROM {T} WHERE {SCOPE} AND project_id = :p AND path LIKE :like ORDER BY depth, id',
			['p' => $f['projectId'], 'like' => $f['path'] . '%'],
		)->fetchAll(\PDO::FETCH_COLUMN));
		}

	/** Levels from $id down to its deepest folder: 1 for a folder with none inside. */
	public function height(int $id): int
		{
		$f = $this->find($id);

		if ($f === null)
			{
			return 0;
			}

		$deepest = (int) $this->scoped(
			'SELECT MAX(depth) FROM {T} WHERE {SCOPE} AND project_id = :p AND path LIKE :like',
			['p' => $f['projectId'], 'like' => $f['path'] . '%'],
		)->fetchColumn();

		return $deepest - $f['depth'] + 1;
		}

	/**
	 * Why $id cannot move into $newParentId (null: the top), or ''.
	 * The plain words the service shows.
	 */
	public function moveProblem(int $id, ?int $newParentId, ?int $projectId = null): string
		{
		$f = $this->find($id);

		if ($f === null)
			{
			return 'That folder was not found.';
			}

		$projectId ??= $f['projectId'];
		$depth       = 1;

		if ($newParentId !== null)
			{
			$parent = $this->find($newParentId);

			if ($parent === null || $parent['projectId'] !== $projectId)
				{
				return 'That folder was not found.';
				}

			if (str_starts_with($parent['path'], $f['path']))
				{
				return $newParentId === $id
					? 'A folder cannot be moved into itself.'
					: 'A folder cannot be moved into a folder inside it.';
				}

			$depth = $parent['depth'] + 1;
			}

		if ($depth + $this->height($id) - 1 > self::MAX_DEPTH)
			{
			return 'Moved there, its folders would go more than ' . self::MAX_DEPTH . ' levels deep.';
			}

		return '';
		}

	/**
	 * Moves $id, and everything under it, into $newParentId (null: the
	 * top), in $projectId when given (between projects; the files in the
	 * moved folders follow through FileStore::setProjectInFolders). Inside
	 * the caller's transaction.
	 *
	 * @return list<int> the folders moved ($id first)
	 */
	public function move(int $id, ?int $newParentId, ?int $projectId = null): array
		{
		$problem = $this->moveProblem($id, $newParentId, $projectId);

		if ($problem !== '')
			{
			throw new \LogicException($problem);
			}

		$f          = (array) $this->find($id);
		$projectId ??= $f['projectId'];
		$prefix     = '/';
		$depth      = 1;

		if ($newParentId !== null)
			{
			$parent = (array) $this->find($newParentId);
			$prefix = $parent['path'];
			$depth  = $parent['depth'] + 1;
			}

		$moved   = $this->subtreeIds($id);
		$oldPath = $f['path'];
		$newPath = $prefix . $id . '/';

		// One statement: the moved folder's new parent and every row's new
		// path, depth and project change together, so no half-moved state
		// (a false name clash in the old project, say) is ever checked.
		[$in, $params] = self::inList($moved);

		$this->scoped(
			'UPDATE {T} SET parent_id = CASE WHEN id = :id THEN :par ELSE parent_id END,'
			. ' path = CONCAT(:np, SUBSTRING(path, :cut)), depth = CAST(depth AS SIGNED) + :delta,'
			. ' project_id = :p, updated_at = CASE WHEN id = :id2 THEN NOW() ELSE updated_at END'
			. " WHERE {SCOPE} AND id IN ({$in})",
			$params + [
				'id'    => $id,
				'par'   => $newParentId,
				'np'    => $newPath,
				'cut'   => strlen($oldPath) + 1,
				'delta' => $depth - $f['depth'],
				'p'     => $projectId,
				'id2'   => $id,
				],
		);

		return $moved;
		}

	/** A folder of this name already in $parentId (null: the top), not counting $except. */
	public function nameTaken(int $projectId, ?int $parentId, string $name, ?int $except = null): bool
		{
		return (int) $this->scoped(
			'SELECT COUNT(*) FROM {T} WHERE {SCOPE} AND project_id = :p AND parent_key = :pk AND name = :n AND id <> :ex',
			['p' => $projectId, 'pk' => $parentId ?? 0, 'n' => $name, 'ex' => $except ?? 0],
		)->fetchColumn() > 0;
		}

	/**
	 * The folder of this name in $parentId (null: the top), binned or not,
	 * or null: the database keeps a binned folder's name taken.
	 *
	 * @return array<string,mixed>|null
	 */
	public function named(int $projectId, ?int $parentId, string $name, ?int $except = null): ?array
		{
		$r = $this->scoped(
			'SELECT * FROM {T} WHERE {SCOPE} AND project_id = :p AND parent_key = :pk AND name = :n AND id <> :ex LIMIT 1',
			['p' => $projectId, 'pk' => $parentId ?? 0, 'n' => $name, 'ex' => $except ?? 0],
		)->fetch();

		return $r === false ? null : self::shape($r);
		}

	/** Folders in the bin in one project, newest first. @return list<array<string,mixed>> */
	public function binned(int $projectId): array
		{
		return array_map(self::shape(...), $this->scoped(
			'SELECT * FROM {T} WHERE {SCOPE} AND project_id = :p AND deleted_at IS NOT NULL ORDER BY deleted_at DESC, id DESC',
			['p' => $projectId],
		)->fetchAll());
		}

	/**
	 * Folders in one project, not deleted, every level (the "Move to"
	 * list). Folders under a deleted one are left out too.
	 *
	 * @return list<array<string,mixed>> by path
	 */
	public function liveIn(int $projectId): array
		{
		$all  = array_map(self::shape(...), $this->scoped(
			'SELECT * FROM {T} WHERE {SCOPE} AND project_id = :p ORDER BY depth, name, id',
			['p' => $projectId],
		)->fetchAll());
		$dead = [];

		foreach ($all as $f)
			{
			if ($f['deletedAt'] !== null)
				{
				$dead[] = $f['path'];
				}
			}

		return array_values(array_filter($all, static function (array $f) use ($dead): bool
			{
			foreach ($dead as $p)
				{
				if (str_starts_with($f['path'], $p))
					{
					return false;
					}
				}

			return true;
			}));
		}

	/** Folders under $id (not $id), not deleted, whose author is not $authorId. */
	public function othersUnder(int $id, ?int $authorId): int
		{
		$f = $this->find($id);

		if ($f === null)
			{
			return 0;
			}

		return (int) $this->scoped(
			'SELECT COUNT(*) FROM {T} WHERE {SCOPE} AND project_id = :p AND path LIKE :like AND id <> :id AND deleted_at IS NULL AND author_id <> :me',
			['p' => $f['projectId'], 'like' => $f['path'] . '%', 'id' => $id, 'me' => $authorId ?? 0],
		)->fetchColumn();
		}

	public function rename(int $id, string $name): bool
		{
		return $this->scoped(
			'UPDATE {T} SET name = :n, updated_at = NOW() WHERE {SCOPE} AND id = :id',
			['n' => $name, 'id' => $id],
		)->rowCount() === 1;
		}

	/** Marks one folder deleted; what is inside is hidden through it, not marked (§2). */
	public function bin(int $id, ?int $by): bool
		{
		return $this->scoped(
			'UPDATE {T} SET deleted_at = NOW(), deleted_by_id = :by, updated_at = NOW() WHERE {SCOPE} AND id = :id AND deleted_at IS NULL',
			['by' => $by, 'id' => $id],
		)->rowCount() === 1;
		}

	public function restore(int $id): bool
		{
		return $this->scoped(
			'UPDATE {T} SET deleted_at = NULL, deleted_by_id = NULL, updated_at = NOW() WHERE {SCOPE} AND id = :id AND deleted_at IS NOT NULL',
			['id' => $id],
		)->rowCount() === 1;
		}

	/**
	 * Folders whose path, depth or project disagrees with their parent's
	 * (§11: checked after every move). Empty when all is well.
	 *
	 * @return list<string>
	 */
	public function treeProblems(): array
		{
		$out = [];

		foreach ($this->scoped(
			'SELECT {T}.id, {T}.path, {T}.depth, {T}.project_id, p.path AS ppath, p.depth AS pdepth, p.project_id AS pproject'
			. ' FROM {T} LEFT JOIN folders p ON p.id = {T}.parent_id AND p.account_id = {T}.account_id WHERE {SCOPE}',
		)->fetchAll() as $r)
			{
			$id   = (int) $r['id'];
			$want = $r['ppath'] === null ? "/{$id}/" : $r['ppath'] . $id . '/';
			$wd   = $r['pdepth'] === null ? 1 : (int) $r['pdepth'] + 1;

			if ($r['path'] !== $want)
				{
				$out[] = "folder {$id}: path {$r['path']}, not {$want}";
				}

			if ((int) $r['depth'] !== $wd)
				{
				$out[] = "folder {$id}: depth {$r['depth']}, not {$wd}";
				}

			if ($r['pproject'] !== null && (int) $r['pproject'] !== (int) $r['project_id'])
				{
				$out[] = "folder {$id}: in project {$r['project_id']}, its parent in {$r['pproject']}";
				}
			}

		return $out;
		}

	// ------------------------------------------------------------ helpers

	/** '/12/45/' => [12, 45]. @return list<int> */
	public static function idsIn(string $path): array
		{
		return array_map('intval', array_values(array_filter(explode('/', $path), static fn (string $p): bool => $p !== '')));
		}

	/** @return array<string,mixed> */
	private static function shape(array $r): array
		{
		$int = static fn (mixed $v): ?int => $v === null ? null : (int) $v;
		$str = static fn (mixed $v): ?string => $v === null ? null : (string) $v;

		return [
			'id'        => (int) $r['id'],
			'projectId' => (int) $r['project_id'],
			'parentId'  => $int($r['parent_id']),
			'name'      => (string) $r['name'],
			'path'      => (string) $r['path'],
			'depth'     => (int) $r['depth'],
			'authorId'  => (int) $r['author_id'],
			'deletedAt' => $str($r['deleted_at']),
			'deletedBy' => $int($r['deleted_by_id']),
			'createdAt' => (string) $r['created_at'],
			'updatedAt' => $str($r['updated_at']),
			];
		}

	/**
	 * @param list<int> $ids
	 * @return array{0:string, 1:array<string,int>}
	 */
	private static function inList(array $ids): array
		{
		$marks  = [];
		$params = [];

		foreach (array_values($ids) as $n => $id)
			{
			$marks[]         = ":i{$n}";
			$params["i{$n}"] = (int) $id;
			}

		return [implode(',', $marks), $params];
		}
	}
