<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Db\TenantContext;
use PDO;

/**
 * Copy project's files (C4-BUILDPLAN.md section 8; Q5 B, P-3 A; step 14).
 *
 * Copied: free-standing files with the folders they sit in, and files on
 * the items the copy made. Never copied: files on comments and discussion
 * posts (comments are not copied), anything in the bin, anything inside a
 * binned folder, and earlier versions.
 *
 * Each copy is a new files row with ONE version, number 1, made from the
 * original's current version and pointing at the SAME stored files (the
 * file people get, the untouched original, the thumbnail). No bytes are
 * copied, so the site total does not grow; FilePurger removes a stored
 * file only when no version anywhere points at it, so deleting either
 * project leaves the other's files whole.
 *
 * Authors stay as they were (the file is still Anna's worksheet); the
 * version keeps its uploader and scan state. Comments closed on the
 * original are not carried (the copy has no comments).
 *
 * Inside one account only: every query names this account. Called by
 * ProjectService::copy() inside its transaction, after the projects and
 * items exist. Machinery: never on Deps.
 */
final class FileCopier
	{
	/** @var array<int,int> copied item id => its project */
	private array $itemProjects = [];

	public function __construct(
		private readonly PDO $pdo,
		private readonly TenantContext $tenant,
	)
		{
		}

	/**
	 * How many files a copy of these projects and items would take: the
	 * Copy page's "Files (N)".
	 *
	 * @param list<int> $projectIds
	 * @param list<int> $itemIds
	 */
	public function count(array $projectIds, array $itemIds): int
		{
		$n = 0;

		foreach ($projectIds as $p)
			{
			$n += count($this->freeStanding((int) $p, $this->liveFolders((int) $p)));
			}

		foreach (array_chunk(array_values(array_unique(array_map('intval', $itemIds))), 500) as $chunk)
			{
			[$in, $params] = self::inList($chunk);
			$params['aid'] = $this->accountId();

			$stmt = $this->pdo->prepare(
				'SELECT COUNT(*) FROM files f JOIN item_files l ON l.file_id = f.id AND l.account_id = f.account_id'
				. " WHERE f.account_id = :aid AND l.item_id IN ({$in}) AND f.deleted_at IS NULL AND f.current_version_id IS NOT NULL"
			);
			$stmt->execute($params);
			$n += (int) $stmt->fetchColumn();
			}

		return $n;
		}

	/**
	 * The copy itself.
	 *
	 * @param array<int,int> $projectMap original project id => its copy
	 * @param array<int,int> $itemMap    original item id => its copy
	 * @return array{files:int, folders:int, map:array<int,int>} map: original file id => its copy (C5: tags follow)
	 */
	public function copy(array $projectMap, array $itemMap): array
		{
		$files   = 0;
		$folders = 0;
		$fileMap = [];

		foreach ($projectMap as $from => $to)
			{
			$live = $this->liveFolders((int) $from);
			$map  = [];

			// Depth order: a parent is always made before what is in it.
			foreach ($live as $id => $f)
				{
				$parent   = $f['parentId'] === null ? null : $map[$f['parentId']];
				$map[$id] = $this->makeFolder((int) $to, $parent, $f);
				$folders++;
				}

			foreach ($this->freeStanding((int) $from, $live) as $f)
				{
				$fileMap[$f['id']] = $this->copyFile($f, FileStore::FREE_STANDING, (int) $to, $f['folderId'] === null ? null : $map[$f['folderId']]);
				$files++;
				}
			}

		foreach (array_chunk(array_keys($itemMap), 500, false) as $chunk)
			{
			[$in, $params] = self::inList(array_map('intval', $chunk));
			$params['aid'] = $this->accountId();

			$stmt = $this->pdo->prepare(
				'SELECT f.id, f.name, f.author_id, f.written_by_id, f.current_version_id, l.item_id FROM files f'
				. ' JOIN item_files l ON l.file_id = f.id AND l.account_id = f.account_id'
				. " WHERE f.account_id = :aid AND l.item_id IN ({$in}) AND f.deleted_at IS NULL AND f.current_version_id IS NOT NULL ORDER BY f.id"
			);
			$stmt->execute($params);

			$link = $this->pdo->prepare(
				"INSERT INTO item_files (account_id, file_id, kind, item_id) VALUES (:aid, :fid, 'item', :iid)"
			);

			foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r)
				{
				$newItem = $itemMap[(int) $r['item_id']];
				$row     = self::fileRow($r);

				// The copied item is in its project already; the file follows it.
				$newFile = $this->copyFile($row, 'item', $this->itemProject($newItem), null);
				$link->execute(['aid' => $this->accountId(), 'fid' => $newFile, 'iid' => $newItem]);
				$fileMap[$row['id']] = $newFile;
				$files++;
				}
			}

		return ['files' => $files, 'folders' => $folders, 'map' => $fileMap];
		}

	// ============================================================ inside

	/**
	 * The project's folders that are not in the bin and not inside one
	 * that is, in depth order.
	 *
	 * @return array<int, array{parentId:?int, name:string, authorId:int}>
	 */
	private function liveFolders(int $projectId): array
		{
		$stmt = $this->pdo->prepare(
			'SELECT id, parent_id, name, author_id, deleted_at FROM folders WHERE account_id = :aid AND project_id = :p ORDER BY depth, id'
		);
		$stmt->execute(['aid' => $this->accountId(), 'p' => $projectId]);
		$live = [];

		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$parent = $r['parent_id'] === null ? null : (int) $r['parent_id'];

			if ($r['deleted_at'] !== null || ($parent !== null && !isset($live[$parent])))
				{
				continue;
				}

			$live[(int) $r['id']] = ['parentId' => $parent, 'name' => (string) $r['name'], 'authorId' => (int) $r['author_id']];
			}

		return $live;
		}

	/**
	 * Free-standing files not in the bin, at the top or in a live folder.
	 *
	 * @param array<int, mixed> $live
	 * @return list<array{id:int, folderId:?int, name:string, authorId:int, writtenBy:?int, versionId:int}>
	 */
	private function freeStanding(int $projectId, array $live): array
		{
		$stmt = $this->pdo->prepare(
			'SELECT id, folder_id, name, author_id, written_by_id, current_version_id FROM files'
			. " WHERE account_id = :aid AND project_id = :p AND kind = 'project' AND deleted_at IS NULL AND current_version_id IS NOT NULL ORDER BY id"
		);
		$stmt->execute(['aid' => $this->accountId(), 'p' => $projectId]);
		$out = [];

		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$row = self::fileRow($r);

			if ($row['folderId'] === null || isset($live[$row['folderId']]))
				{
				$out[] = $row;
				}
			}

		return $out;
		}

	/** @param array{parentId:?int, name:string, authorId:int} $f */
	private function makeFolder(int $projectId, ?int $parentId, array $f): int
		{
		$prefix = '/';
		$depth  = 1;

		if ($parentId !== null)
			{
			$stmt = $this->pdo->prepare('SELECT path, depth FROM folders WHERE account_id = :aid AND id = :id');
			$stmt->execute(['aid' => $this->accountId(), 'id' => $parentId]);
			$p      = $stmt->fetch(PDO::FETCH_ASSOC);
			$prefix = (string) $p['path'];
			$depth  = (int) $p['depth'] + 1;
			}

		$this->pdo->prepare(
			'INSERT INTO folders (account_id, project_id, parent_id, name, path, depth, author_id, created_at)'
			. ' VALUES (:aid, :p, :par, :n, :path, :d, :a, NOW())'
		)->execute([
			'aid'  => $this->accountId(),
			'p'    => $projectId,
			'par'  => $parentId,
			'n'    => $f['name'],
			'path' => $prefix,
			'd'    => $depth,
			'a'    => $f['authorId'],
			]);

		$id = (int) $this->pdo->lastInsertId();

		$this->pdo->prepare('UPDATE folders SET path = :path WHERE account_id = :aid AND id = :id')
			->execute(['path' => $prefix . $id . '/', 'aid' => $this->accountId(), 'id' => $id]);

		return $id;
		}

	/**
	 * A new files row and its one version, from the original's current one.
	 *
	 * @param array{id:int, folderId:?int, name:string, authorId:int, writtenBy:?int, versionId:int} $f
	 */
	private function copyFile(array $f, string $kind, int $projectId, ?int $folderId): int
		{
		$aid = $this->accountId();

		$this->pdo->prepare(
			'INSERT INTO files (account_id, kind, project_id, folder_id, name, author_id, written_by_id, created_at)'
			. ' VALUES (:aid, :k, :p, :fo, :n, :a, :w, NOW())'
		)->execute([
			'aid' => $aid,
			'k'   => $kind,
			'p'   => $projectId,
			'fo'  => $folderId,
			'n'   => $f['name'],
			'a'   => $f['authorId'],
			'w'   => $f['writtenBy'],
			]);

		$fileId = (int) $this->pdo->lastInsertId();

		$ins = $this->pdo->prepare(
			'INSERT INTO file_versions (account_id, file_id, number, stored_file_id, original_stored_file_id, thumb_stored_file_id,'
			. ' uploaded_name, ending, content_type, width, height, location_found, scan_state, uploaded_by_id, written_by_id, created_at)'
			. ' SELECT account_id, :nf, 1, stored_file_id, original_stored_file_id, thumb_stored_file_id,'
			. ' uploaded_name, ending, content_type, width, height, location_found, scan_state, uploaded_by_id, written_by_id, NOW()'
			. ' FROM file_versions WHERE account_id = :aid AND id = :v AND file_id = :of'
		);
		$ins->execute(['nf' => $fileId, 'aid' => $aid, 'v' => $f['versionId'], 'of' => $f['id']]);

		if ($ins->rowCount() !== 1)
			{
			throw new \LogicException("Copy: file {$f['id']}'s current version was not found.");
			}

		$this->pdo->prepare('UPDATE files SET current_version_id = :v WHERE account_id = :aid AND id = :id')
			->execute(['v' => (int) $this->pdo->lastInsertId(), 'aid' => $aid, 'id' => $fileId]);

		return $fileId;
		}

	private function itemProject(int $itemId): int
		{
		if (isset($this->itemProjects[$itemId]))
			{
			return $this->itemProjects[$itemId];
			}

		$stmt = $this->pdo->prepare('SELECT project_id FROM items WHERE account_id = :aid AND id = :id');
		$stmt->execute(['aid' => $this->accountId(), 'id' => $itemId]);
		$p = $stmt->fetchColumn();

		if ($p === false)
			{
			throw new \LogicException("Copy: item {$itemId} was not found.");
			}

		return $this->itemProjects[$itemId] = (int) $p;
		}

	/**
	 * @param array<string,mixed> $r
	 * @return array{id:int, folderId:?int, name:string, authorId:int, writtenBy:?int, versionId:int}
	 */
	private static function fileRow(array $r): array
		{
		return [
			'id'        => (int) $r['id'],
			'folderId'  => isset($r['folder_id']) ? (int) $r['folder_id'] : null,
			'name'      => (string) $r['name'],
			'authorId'  => (int) $r['author_id'],
			'writtenBy' => $r['written_by_id'] === null ? null : (int) $r['written_by_id'],
			'versionId' => (int) $r['current_version_id'],
			];
		}

	private function accountId(): int
		{
		return $this->tenant->accountId();
		}

	/**
	 * @param list<int> $ids
	 * @return array{0:string, 1:array<string,int>}
	 */
	private static function inList(array $ids): array
		{
		$names  = [];
		$params = [];

		foreach (array_values($ids) as $i => $id)
			{
			$names[]          = ':i' . $i;
			$params['i' . $i] = (int) $id;
			}

		return [implode(', ', $names), $params];
		}
	}
