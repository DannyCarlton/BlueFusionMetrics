<?php
declare(strict_types=1);

namespace Bfm\Core\Tags;

use Bfm\Core\Db\TenantRepository;

/**
 * tags and the three link tables (migration 0011). Every query names this
 * account. Link table and column names come from TagKinds (code), never a
 * request.
 *
 * Machinery: never on Deps. TagService decides who may do what; this only
 * reads and writes.
 */
final class TagStore extends TenantRepository
	{
	protected function table(): string
		{
		return 'tags';
		}

	// ============================================================== tags

	/** @return array{id:int, projectId:int, name:string, key:string, color:?string, createdById:int, createdAt:string}|null */
	public function find(int $id): ?array
		{
		$r = $this->scoped('SELECT * FROM {T} WHERE {SCOPE} AND id = :id', ['id' => $id])->fetch(\PDO::FETCH_ASSOC);

		return $r === false ? null : self::row($r);
		}

	/**
	 * A project's list, by name (case ignored).
	 *
	 * @return list<array{id:int, projectId:int, name:string, key:string, color:?string, createdById:int, createdAt:string}>
	 */
	public function forProject(int $projectId): array
		{
		return array_map(self::row(...), $this->scoped(
			'SELECT * FROM {T} WHERE {SCOPE} AND project_id = :p ORDER BY name_key, id',
			['p' => $projectId],
		)->fetchAll(\PDO::FETCH_ASSOC));
		}

	/**
	 * @param list<int> $ids
	 * @return array<int, array{id:int, projectId:int, name:string, key:string, color:?string, createdById:int, createdAt:string}>
	 */
	public function findMany(array $ids): array
		{
		$out = [];

		foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 500) as $chunk)
			{
			[$in, $params] = self::inList($chunk);

			foreach ($this->scoped("SELECT * FROM {T} WHERE {SCOPE} AND id IN ({$in})", $params)->fetchAll(\PDO::FETCH_ASSOC) as $r)
				{
				$out[(int) $r['id']] = self::row($r);
				}
			}

		return $out;
		}

	/**
	 * The tags in a project with these keys.
	 *
	 * @param list<string> $keys
	 * @return array<string, array{id:int, projectId:int, name:string, key:string, color:?string, createdById:int, createdAt:string}> key => tag
	 */
	public function byKeys(int $projectId, array $keys): array
		{
		$out = [];

		foreach (array_chunk(array_values(array_unique($keys)), 500) as $chunk)
			{
			$params = ['p' => $projectId];
			$marks  = [];

			foreach ($chunk as $n => $k)
				{
				$marks[]          = ':k' . $n;
				$params['k' . $n] = $k;
				}

			foreach ($this->scoped(
				'SELECT * FROM {T} WHERE {SCOPE} AND project_id = :p AND name_key IN (' . implode(',', $marks) . ')',
				$params,
			)->fetchAll(\PDO::FETCH_ASSOC) as $r)
				{
				$out[(string) $r['name_key']] = self::row($r);
				}
			}

		return $out;
		}

	public function countIn(int $projectId): int
		{
		return (int) $this->scoped('SELECT COUNT(*) FROM {T} WHERE {SCOPE} AND project_id = :p', ['p' => $projectId])->fetchColumn();
		}

	/**
	 * A new tag; null when the name is taken in that list (the unique key
	 * said so, which also covers two people adding it at once).
	 */
	public function create(int $projectId, string $name, string $key, ?string $color, int $by): ?int
		{
		try
			{
			return $this->insertScoped([
				'project_id'    => $projectId,
				'name'          => $name,
				'name_key'      => $key,
				'color'         => $color,
				'created_by_id' => $by,
				'created_at'    => $this->now(),
				]);
			}
		catch (\PDOException $e)
			{
			if (self::isDuplicate($e))
				{
				return null;
				}

			throw $e;
			}
		}

	/** False when the new name is taken in that list. */
	public function update(int $id, string $name, string $key, ?string $color): bool
		{
		try
			{
			$this->scoped(
				'UPDATE {T} SET name = :n, name_key = :k, color = :c, updated_at = NOW() WHERE {SCOPE} AND id = :id',
				['n' => $name, 'k' => $key, 'c' => $color, 'id' => $id],
			);

			return true;
			}
		catch (\PDOException $e)
			{
			if (self::isDuplicate($e))
				{
				return false;
				}

			throw $e;
			}
		}

	/** Deletes the tag; the database takes it off everything (CASCADE). */
	public function delete(int $id): bool
		{
		return $this->scoped('DELETE FROM {T} WHERE {SCOPE} AND id = :id', ['id' => $id])->rowCount() === 1;
		}

	// ============================================================== links

	/** How many things of one kind carry the tag, binned ones included. */
	public function linkCount(string $link, string $column, int $tagId): int
		{
		$stmt = $this->pdo->prepare("SELECT COUNT(*) FROM `{$link}` WHERE account_id = :aid AND tag_id = :t");
		$stmt->execute(['aid' => $this->accountId(), 't' => $tagId]);

		return (int) $stmt->fetchColumn();
		}

	/**
	 * The link rows on these things.
	 *
	 * @param list<int> $thingIds
	 * @return list<array{thingId:int, tagId:int, projectId:int, addedById:int, writtenById:?int, addedAt:string}>
	 */
	public function linksOn(string $link, string $column, array $thingIds): array
		{
		$out = [];

		foreach (array_chunk(array_values(array_unique(array_map('intval', $thingIds))), 500) as $chunk)
			{
			[$in, $params] = self::inList($chunk);
			$params['aid'] = $this->accountId();

			$stmt = $this->pdo->prepare(
				"SELECT `{$column}` AS thing_id, tag_id, project_id, added_by_id, written_by_id, added_at FROM `{$link}`"
				. " WHERE account_id = :aid AND `{$column}` IN ({$in}) ORDER BY `{$column}`, tag_id"
			);
			$stmt->execute($params);

			foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r)
				{
				$out[] = [
					'thingId'     => (int) $r['thing_id'],
					'tagId'       => (int) $r['tag_id'],
					'projectId'   => (int) $r['project_id'],
					'addedById'   => (int) $r['added_by_id'],
					'writtenById' => $r['written_by_id'] === null ? null : (int) $r['written_by_id'],
					'addedAt'     => (string) $r['added_at'],
					];
				}
			}

		return $out;
		}

	/**
	 * The tags on these things, with each link's project (Part 2: badges on
	 * list lines). One query per 500 things.
	 *
	 * @param list<int> $thingIds
	 * @return list<array{thingId:int, projectId:int, id:int, name:string, key:string, color:?string}>
	 */
	public function tagsOn(string $link, string $column, array $thingIds): array
		{
		$out = [];

		foreach (array_chunk(array_values(array_unique(array_map('intval', $thingIds))), 500) as $chunk)
			{
			[$in, $params] = self::inList($chunk);
			$params['aid'] = $this->accountId();

			$stmt = $this->pdo->prepare(
				"SELECT l.`{$column}` AS thing_id, l.project_id, t.id, t.name, t.name_key, t.color FROM `{$link}` l"
				. ' JOIN tags t ON t.id = l.tag_id AND t.account_id = l.account_id'
				. " WHERE l.account_id = :aid AND l.`{$column}` IN ({$in}) ORDER BY t.name_key, t.id"
			);
			$stmt->execute($params);

			foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r)
				{
				$out[] = [
					'thingId'   => (int) $r['thing_id'],
					'projectId' => (int) $r['project_id'],
					'id'        => (int) $r['id'],
					'name'      => (string) $r['name'],
					'key'       => (string) $r['name_key'],
					'color'     => $r['color'] === null ? null : (string) $r['color'],
					];
				}
			}

		return $out;
		}

	/**
	 * The things of one kind carrying a tag, binned ones included (callers
	 * intersect with what the reader sees). Uses (account_id, tag_id, thing).
	 *
	 * @return list<int>
	 */
	public function thingIdsWith(string $link, string $column, int $tagId): array
		{
		$stmt = $this->pdo->prepare("SELECT `{$column}` FROM `{$link}` WHERE account_id = :aid AND tag_id = :t");
		$stmt->execute(['aid' => $this->accountId(), 't' => $tagId]);

		return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
		}

	/**
	 * Every link of one kind to these tags (the Tags page's counts: a
	 * project's whole list, at most 200). By tag, not by project, so the
	 * (account_id, tag_id, thing) index answers it; no index starts with
	 * project_id.
	 *
	 * @param list<int> $tagIds
	 * @return list<array{thingId:int, tagId:int}>
	 */
	public function linksForTags(string $link, string $column, array $tagIds): array
		{
		$out = [];

		foreach (array_chunk(array_values(array_unique(array_map('intval', $tagIds))), 500) as $chunk)
			{
			[$in, $params] = self::inList($chunk);
			$params['aid'] = $this->accountId();

			$stmt = $this->pdo->prepare("SELECT `{$column}` AS thing_id, tag_id FROM `{$link}` WHERE account_id = :aid AND tag_id IN ({$in})");
			$stmt->execute($params);

			foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r)
				{
				$out[] = ['thingId' => (int) $r['thing_id'], 'tagId' => (int) $r['tag_id']];
				}
			}

		return $out;
		}

	/** @return list<int> the tag ids on one thing */
	public function tagIdsOn(string $link, string $column, int $thingId): array
		{
		return array_column($this->linksOn($link, $column, [$thingId]), 'tagId');
		}

	public function addLink(string $link, string $column, int $thingId, int $tagId, int $projectId, int $by, ?int $writtenBy, ?string $at = null): void
		{
		$this->pdo->prepare(
			"INSERT INTO `{$link}` (account_id, tag_id, `{$column}`, project_id, added_by_id, written_by_id, added_at)"
			. ' VALUES (:aid, :t, :thing, :p, :by, :w, ' . ($at === null ? 'NOW()' : ':at') . ')'
		)->execute([
			'aid'   => $this->accountId(),
			't'     => $tagId,
			'thing' => $thingId,
			'p'     => $projectId,
			'by'    => $by,
			'w'     => $writtenBy,
			] + ($at === null ? [] : ['at' => $at]));
		}

	/** @param list<int> $tagIds */
	public function removeLinks(string $link, string $column, int $thingId, array $tagIds): int
		{
		if ($tagIds === [])
			{
			return 0;
			}

		[$in, $params] = self::inList($tagIds);
		$params += ['aid' => $this->accountId(), 'thing' => $thingId];

		$stmt = $this->pdo->prepare("DELETE FROM `{$link}` WHERE account_id = :aid AND `{$column}` = :thing AND tag_id IN ({$in})");
		$stmt->execute($params);

		return $stmt->rowCount();
		}

	/**
	 * Every link on these things (a move takes them off before the thing's
	 * project changes; section 5).
	 *
	 * @param list<int> $thingIds
	 */
	public function removeAllOn(string $link, string $column, array $thingIds): int
		{
		$n = 0;

		foreach (array_chunk(array_values(array_unique(array_map('intval', $thingIds))), 500) as $chunk)
			{
			[$in, $params] = self::inList($chunk);
			$params['aid'] = $this->accountId();

			$stmt = $this->pdo->prepare("DELETE FROM `{$link}` WHERE account_id = :aid AND `{$column}` IN ({$in})");
			$stmt->execute($params);
			$n += $stmt->rowCount();
			}

		return $n;
		}

	// ============================================= what moves with a thing

	/**
	 * Files that change project when these items do (ItemStore::move):
	 * files on the items and files on the items' comments, in the bin or
	 * not.
	 *
	 * @param list<int> $itemIds
	 * @return list<int>
	 */
	public function filesWithItems(array $itemIds): array
		{
		return $this->ids(
			'SELECT l.file_id FROM item_files l WHERE l.account_id = :aid AND l.item_id IN ({IN})'
			. ' UNION SELECT cf.file_id FROM comment_files cf'
			. ' JOIN item_comments ic ON ic.comment_id = cf.comment_id AND ic.account_id = cf.account_id'
			. ' WHERE cf.account_id = :aid AND ic.item_id IN ({IN})',
			$itemIds,
		);
		}

	/**
	 * Files on these discussions' comments (the opening post included).
	 *
	 * @param list<int> $discussionIds
	 * @return list<int>
	 */
	public function filesWithDiscussions(array $discussionIds): array
		{
		return $this->ids(
			'SELECT cf.file_id FROM comment_files cf'
			. ' JOIN discussion_comments dc ON dc.comment_id = cf.comment_id AND dc.account_id = cf.account_id'
			. ' WHERE cf.account_id = :aid AND dc.discussion_id IN ({IN})',
			$discussionIds,
		);
		}

	/**
	 * Files on the comments on these files (free-standing files carry
	 * comments, Q4 B of C4).
	 *
	 * @param list<int> $fileIds
	 * @return list<int>
	 */
	public function filesWithFiles(array $fileIds): array
		{
		return $this->ids(
			'SELECT cf.file_id FROM comment_files cf'
			. ' JOIN file_comments fc ON fc.comment_id = cf.comment_id AND fc.account_id = cf.account_id'
			. ' WHERE cf.account_id = :aid AND fc.file_id IN ({IN})',
			$fileIds,
		);
		}

	/**
	 * Every file in these folders, in the bin or not (FileStore's
	 * setProjectInFolders moves them all).
	 *
	 * @param list<int> $folderIds
	 * @return list<int>
	 */
	public function filesInFolders(array $folderIds): array
		{
		return $this->ids('SELECT id FROM files WHERE account_id = :aid AND folder_id IN ({IN})', $folderIds);
		}

	/**
	 * Where each thing is now: id => project id. $table and $project (its
	 * project column; a module table names its own, M1 Part 10b step 20d)
	 * come from TagKinds.
	 *
	 * @param list<int> $ids
	 * @return array<int,int>
	 */
	public function projectsOf(string $table, array $ids, string $project = 'project_id'): array
		{
		$out = [];

		foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 500) as $chunk)
			{
			[$in, $params] = self::inList($chunk);
			$params['aid'] = $this->accountId();

			$stmt = $this->pdo->prepare("SELECT id, `{$project}` AS project_id FROM `{$table}` WHERE account_id = :aid AND id IN ({$in})");
			$stmt->execute($params);

			foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r)
				{
				$out[(int) $r['id']] = (int) $r['project_id'];
				}
			}

		return $out;
		}

	// ============================================================ helpers

	public function now(): string
		{
		return (string) $this->unscoped('SELECT NOW()')->fetchColumn();
		}

	public function accountId(): int
		{
		return $this->tenant->accountId();
		}

	/**
	 * Runs $sql once per chunk of $ids ({IN} is the list, every time it
	 * appears) and returns the distinct first column.
	 *
	 * @param list<int> $ids
	 * @return list<int>
	 */
	private function ids(string $sql, array $ids): array
		{
		$out = [];

		foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 500) as $chunk)
			{
			// A named parameter may not repeat in a native prepared statement,
			// so each {IN} gets its own names.
			$params = ['aid' => $this->accountId()];
			$use    = 0;
			$query  = preg_replace_callback('/\{IN\}/', static function () use (&$params, &$use, $chunk): string
				{
				$names = [];

				foreach ($chunk as $n => $id)
					{
					$names[]                      = ":u{$use}_{$n}";
					$params["u{$use}_{$n}"] = $id;
					}

				$use++;

				return implode(',', $names);
				}, $sql);

			// :aid may also appear more than once.
			$aidUse = 0;
			$query  = preg_replace_callback('/:aid\b/', static function () use (&$params, &$aidUse): string
				{
				$name          = 'aid' . $aidUse++;
				$params[$name] = $params['aid'];

				return ':' . $name;
				}, (string) $query);
			unset($params['aid']);

			$stmt = $this->pdo->prepare((string) $query);
			$stmt->execute($params);

			foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $id)
				{
				$out[(int) $id] = true;
				}
			}

		return array_keys($out);
		}

	/**
	 * @param array<string,mixed> $r
	 * @return array{id:int, projectId:int, name:string, key:string, color:?string, createdById:int, createdAt:string}
	 */
	private static function row(array $r): array
		{
		return [
			'id'          => (int) $r['id'],
			'projectId'   => (int) $r['project_id'],
			'name'        => (string) $r['name'],
			'key'         => (string) $r['name_key'],
			'color'       => $r['color'] === null ? null : (string) $r['color'],
			'createdById' => (int) $r['created_by_id'],
			'createdAt'   => (string) $r['created_at'],
			];
		}

	private static function isDuplicate(\PDOException $e): bool
		{
		return (string) $e->getCode() === '23000' && str_contains($e->getMessage(), '1062');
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
