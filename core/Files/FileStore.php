<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Db\TenantRepository;

/**
 * files and the link tables item_files and comment_files (C4 §2; the
 * comment pattern, D4). One row per file a person sees; kind says where it
 * lives: 'project' (free-standing, on the Files page: its project_id and
 * folder_id are its place, no link row), 'item', 'comment', later module
 * kinds (one link row each).
 *
 * Storage only: FileService (step 7) decides what may change and logs it.
 * Machinery: never on Deps. Link tables and columns come from FileKinds
 * (lower_snake names from code), never a request; ident() checks them
 * again before they go into SQL. Times use the database clock.
 */
final class FileStore extends TenantRepository
	{
	public const FREE_STANDING = 'project';

	protected function table(): string
		{
		return 'files';
		}

	/**
	 * A new file with no version yet. FileSaver adds version 1 and points
	 * current_version_id at it in the same transaction.
	 */
	public function insert(string $kind, int $projectId, ?int $folderId, string $name, int $authorId, ?int $writtenBy): int
		{
		self::kind($kind);

		if ($folderId !== null && $kind !== self::FREE_STANDING)
			{
			throw new \LogicException('Only a free-standing file is in a folder.');
			}

		return $this->insertScoped([
			'kind'          => $kind,
			'project_id'    => $projectId,
			'folder_id'     => $folderId,
			'name'          => $name,
			'author_id'     => $authorId,
			'written_by_id' => $writtenBy,
			'created_at'    => $this->now(),
			]);
		}

	/** The version people get. The database refuses a version of another file. */
	public function setCurrentVersion(int $fileId, int $versionId): bool
		{
		return $this->scoped(
			'UPDATE {T} SET current_version_id = :v, updated_at = NOW() WHERE {SCOPE} AND id = :id',
			['v' => $versionId, 'id' => $fileId],
		)->rowCount() === 1;
		}

	/** One file, deleted or not, or null. @return array<string,mixed>|null */
	public function find(int $id): ?array
		{
		$r = $this->scoped('SELECT * FROM {T} WHERE {SCOPE} AND id = :id', ['id' => $id])->fetch();

		return $r === false ? null : self::shape($r);
		}

	/**
	 * Files by id, not deleted, by name (C5: a tag's page and the Files
	 * page's tag filter). In chunks of 500.
	 *
	 * @param list<int> $ids
	 * @return list<array<string,mixed>>
	 */
	public function findMany(array $ids): array
		{
		$out = [];

		foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 500) as $chunk)
			{
			[$in, $params] = self::inList($chunk);

			foreach ($this->scoped("SELECT * FROM {T} WHERE {SCOPE} AND id IN ({$in}) AND deleted_at IS NULL", $params)->fetchAll() as $r)
				{
				$out[] = self::shape($r);
				}
			}

		usort($out, static fn (array $a, array $b): int => [$a['name'], $a['id']] <=> [$b['name'], $b['id']]);

		return $out;
		}

	/** The link row: the file belongs to this thing (D4). */
	public function link(string $link, string $column, int $fileId, string $kind, int $thingId): void
		{
		$link   = self::ident($link);
		$column = self::ident($column);

		$this->pdo->prepare(
			"INSERT INTO `{$link}` (account_id, file_id, kind, `{$column}`) VALUES (:aid, :fid, :kind, :tid)"
		)->execute(['aid' => $this->tenant->accountId(), 'fid' => $fileId, 'kind' => $kind, 'tid' => $thingId]);
		}

	/** The thing a file is linked to, or null. */
	public function thingId(string $link, string $column, int $fileId): ?int
		{
		$link   = self::ident($link);
		$column = self::ident($column);

		$id = $this->scoped(
			"SELECT l.`{$column}` FROM {T} JOIN `{$link}` l ON l.file_id = {T}.id AND l.account_id = {T}.account_id"
			. ' WHERE {SCOPE} AND {T}.id = :id',
			['id' => $fileId],
		)->fetchColumn();

		return $id === false ? null : (int) $id;
		}

	/**
	 * Files on some things, not deleted, by name; grouped by thing.
	 *
	 * @param list<int> $thingIds
	 * @return array<int, list<array<string,mixed>>> thing id => files
	 */
	public function forThings(string $link, string $column, array $thingIds): array
		{
		if ($thingIds === [])
			{
			return [];
			}

		$link   = self::ident($link);
		$column = self::ident($column);
		[$in, $params] = self::inList($thingIds);
		$out = [];

		foreach ($this->scoped(
			"SELECT {T}.*, l.`{$column}` AS thing_id FROM {T} JOIN `{$link}` l ON l.file_id = {T}.id AND l.account_id = {T}.account_id"
			. " WHERE {SCOPE} AND l.`{$column}` IN ({$in}) AND {T}.deleted_at IS NULL ORDER BY {T}.name, {T}.id",
			$params,
		)->fetchAll() as $r)
			{
			$out[(int) $r['thing_id']][] = self::shape($r);
			}

		return $out;
		}

	/**
	 * Files on every comment of one thing (a thread), not deleted, by name,
	 * grouped by comment: one query however long the thread. Files on a
	 * deleted comment are left out (hidden with it). $commentLink and
	 * $commentColumn are the thread's kind's (CommentKinds): item_comments,
	 * item_id.
	 *
	 * @return array<int, list<array<string,mixed>>> comment id => files
	 */
	public function forCommentsOn(string $commentLink, string $commentColumn, int $thingId): array
		{
		$link   = self::ident($commentLink);
		$column = self::ident($commentColumn);
		$out    = [];

		foreach ($this->scoped(
			'SELECT {T}.*, cf.comment_id AS thing_id FROM {T}'
			. ' JOIN comment_files cf ON cf.file_id = {T}.id AND cf.account_id = {T}.account_id'
			. ' JOIN comments c ON c.id = cf.comment_id AND c.account_id = cf.account_id'
			. " JOIN `{$link}` l ON l.comment_id = c.id AND l.account_id = c.account_id"
			. " WHERE {SCOPE} AND l.`{$column}` = :tid AND c.deleted_at IS NULL AND {T}.deleted_at IS NULL"
			. ' ORDER BY {T}.name, {T}.id',
			['tid' => $thingId],
		)->fetchAll() as $r)
			{
			$out[(int) $r['thing_id']][] = self::shape($r);
			}

		return $out;
		}

	/**
	 * Free-standing files in one folder (null: the top of the Files page),
	 * not deleted, by name.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function inFolder(int $projectId, ?int $folderId): array
		{
		return array_map(self::shape(...), $this->scoped(
			'SELECT * FROM {T} WHERE {SCOPE} AND project_id = :p AND kind = :k AND folder_id <=> :f AND deleted_at IS NULL ORDER BY name, id',
			['p' => $projectId, 'k' => self::FREE_STANDING, 'f' => $folderId],
		)->fetchAll());
		}

	/**
	 * A free-standing file of this name in this place, not deleted, or null
	 * (Q3 B: "new version or separate file?"). Compared as the database
	 * compares names: letter case ignored.
	 *
	 * @return array<string,mixed>|null
	 */
	public function named(int $projectId, ?int $folderId, string $name): ?array
		{
		$r = $this->scoped(
			'SELECT * FROM {T} WHERE {SCOPE} AND project_id = :p AND kind = :k AND folder_id <=> :f AND name = :n AND deleted_at IS NULL ORDER BY id LIMIT 1',
			['p' => $projectId, 'k' => self::FREE_STANDING, 'f' => $folderId, 'n' => $name],
		)->fetch();

		return $r === false ? null : self::shape($r);
		}

	public function rename(int $id, string $name): bool
		{
		return $this->scoped(
			'UPDATE {T} SET name = :n, updated_at = NOW() WHERE {SCOPE} AND id = :id',
			['n' => $name, 'id' => $id],
		)->rowCount() === 1;
		}

	/** A free-standing file to another folder, or another project's (null: the top). */
	public function moveTo(int $id, int $projectId, ?int $folderId): bool
		{
		return $this->scoped(
			'UPDATE {T} SET project_id = :p, folder_id = :f, updated_at = NOW() WHERE {SCOPE} AND id = :id AND kind = :k',
			['p' => $projectId, 'f' => $folderId, 'id' => $id, 'k' => self::FREE_STANDING],
		)->rowCount() === 1;
		}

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
	 * "Files follow their thing" (stated): keeps files.project_id equal to
	 * the thing's project, in the same transaction as the thing's move.
	 *
	 * @param list<int> $thingIds
	 * @return int files changed
	 */
	public function setProjectFor(string $link, string $column, array $thingIds, int $projectId): int
		{
		if ($thingIds === [])
			{
			return 0;
			}

		$link   = self::ident($link);
		$column = self::ident($column);
		[$in, $params] = self::inList($thingIds);

		return $this->scoped(
			"UPDATE {T} JOIN `{$link}` l ON l.file_id = {T}.id AND l.account_id = {T}.account_id"
			. " SET {T}.project_id = :pid, {T}.updated_at = NOW() WHERE {SCOPE} AND l.`{$column}` IN ({$in})",
			$params + ['pid' => $projectId],
		)->rowCount();
		}

	/**
	 * The free-standing files in these folders to another project, with a
	 * folder tree moved there (FolderStore::move), in the same transaction.
	 *
	 * @param list<int> $folderIds
	 */
	public function setProjectInFolders(array $folderIds, int $projectId): int
		{
		if ($folderIds === [])
			{
			return 0;
			}

		[$in, $params] = self::inList($folderIds);

		return $this->scoped(
			"UPDATE {T} SET project_id = :pid, updated_at = NOW() WHERE {SCOPE} AND folder_id IN ({$in})",
			$params + ['pid' => $projectId],
		)->rowCount();
		}

	/**
	 * How many files each thing has, not deleted (the "Files (3)" marks).
	 *
	 * @param list<int> $thingIds
	 * @return array<int,int> things with none left out
	 */
	public function counts(string $link, string $column, array $thingIds): array
		{
		if ($thingIds === [])
			{
			return [];
			}

		$link   = self::ident($link);
		$column = self::ident($column);
		[$in, $params] = self::inList($thingIds);
		$out = [];

		foreach ($this->scoped(
			"SELECT l.`{$column}` AS tid, COUNT(*) AS n FROM {T} JOIN `{$link}` l ON l.file_id = {T}.id AND l.account_id = {T}.account_id"
			. " WHERE {SCOPE} AND l.`{$column}` IN ({$in}) AND {T}.deleted_at IS NULL GROUP BY l.`{$column}`",
			$params,
		)->fetchAll() as $r)
			{
			$out[(int) $r['tid']] = (int) $r['n'];
			}

		return $out;
		}

	/**
	 * Files whose link rows disagree with their kind (§2: an 'item' or
	 * 'comment' file has exactly one, a 'project' file none), or whose
	 * project differs from their thing's. Empty when all is well; the
	 * self-test and file-check report anything else.
	 *
	 * @param array<string, array{link:string, column:string, table:string, project?:string}> $kinds kind => its link table, column,
	 *        thing table and that table's project column (project_id when not given; a module table's own, M1 Part 10b step 20c)
	 * @return list<string>
	 */
	public function linkProblems(array $kinds): array
		{
		$out    = [];
		$counts = [];
		$joins  = [];

		foreach ($kinds as $kind => $k)
			{
			$link   = self::ident($k['link']);
			$column = self::ident($k['column']);
			$table  = self::ident($k['table']);
			$tpid   = self::ident($k['project'] ?? 'project_id');
			$joins[] = "(SELECT COUNT(*) FROM `{$link}` l WHERE l.file_id = {T}.id AND l.account_id = {T}.account_id)";

			foreach ($this->scoped(
				"SELECT {T}.id FROM {T} JOIN `{$link}` l ON l.file_id = {T}.id AND l.account_id = {T}.account_id"
				. " JOIN `{$table}` t ON t.id = l.`{$column}` AND t.account_id = l.account_id"
				. " WHERE {SCOPE} AND t.`{$tpid}` <> {T}.project_id",
			)->fetchAll(\PDO::FETCH_COLUMN) as $id)
				{
				$out[] = "file {$id}: its project differs from its {$kind}'s";
				}

			$counts[$kind] = true;
			}

		$sum = $joins === [] ? '0' : implode(' + ', $joins);

		foreach ($this->scoped("SELECT {T}.id, {T}.kind, ({$sum}) AS links FROM {T} WHERE {SCOPE}")->fetchAll() as $r)
			{
			$want = $r['kind'] === self::FREE_STANDING ? 0 : 1;

			if ((int) $r['links'] !== $want || ($want === 1 && !isset($counts[$r['kind']])))
				{
				$out[] = "file {$r['id']} ({$r['kind']}) has {$r['links']} link row(s), not {$want}";
				}
			}

		return $out;
		}

	/**
	 * The thing a file (or a comment) hangs on, found through its link
	 * table, as no-login links need it (FileLinkService, step 10): there is
	 * no person to ask, so this reads the row itself. $key is the link
	 * table's column naming what hangs ('file_id', or 'comment_id' for a
	 * comment's own thing); $table, $link, $column come from FileKinds or
	 * CommentKinds. kind is the thing's own kind column when it has one
	 * (comments.kind), else null. Null when there is no link row. $project is
	 * the thing table's project column (a module table names its own, M1
	 * Part 10b step 20c).
	 *
	 * @return array{id:int, projectId:int, deletedAt:?string, kind:?string}|null
	 */
	public function stateOf(string $table, string $link, string $column, string $key, int $keyId, string $project = 'project_id'): ?array
		{
		$project = self::ident($project);
		$table  = self::ident($table);
		$link   = self::ident($link);
		$column = self::ident($column);
		$key    = self::ident($key);

		$s = $this->pdo->prepare(
			"SELECT t.* FROM `{$link}` l JOIN `{$table}` t ON t.id = l.`{$column}` AND t.account_id = l.account_id"
			. " WHERE l.account_id = :a AND l.`{$key}` = :k LIMIT 1"
		);
		$s->execute(['a' => $this->tenant->accountId(), 'k' => $keyId]);
		$r = $s->fetch(\PDO::FETCH_ASSOC);

		if ($r === false)
			{
			return null;
			}

		return [
			'id'        => (int) $r['id'],
			'projectId' => (int) ($r[$project] ?? 0),
			'deletedAt' => $r['deleted_at'] === null ? null : (string) $r['deleted_at'],
			'kind'      => isset($r['kind']) ? (string) $r['kind'] : null,
			];
		}

	/**
	 * Files in the bin in one project, any kind, newest first (the Files
	 * bin page; FileService filters what the person may see).
	 *
	 * @return list<array<string,mixed>>
	 */
	public function binned(int $projectId): array
		{
		return array_map(self::shape(...), $this->scoped(
			'SELECT * FROM {T} WHERE {SCOPE} AND project_id = :p AND deleted_at IS NOT NULL ORDER BY deleted_at DESC, id DESC',
			['p' => $projectId],
		)->fetchAll());
		}

	/**
	 * Files on things in one project (not free-standing), not deleted,
	 * newest first, at most $limit (the Files page's "Attached
	 * elsewhere").
	 *
	 * @return list<array<string,mixed>>
	 */
	public function attached(int $projectId, int $limit): array
		{
		return array_map(self::shape(...), $this->scoped(
			'SELECT * FROM {T} WHERE {SCOPE} AND project_id = :p AND kind <> :k AND deleted_at IS NULL ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(2000, $limit)),
			['p' => $projectId, 'k' => self::FREE_STANDING],
		)->fetchAll());
		}

	/**
	 * The thing each of these files hangs on, through one link table.
	 *
	 * @param list<int> $fileIds
	 * @return array<int,int> file id => thing id
	 */
	public function thingIdsOf(string $link, string $column, array $fileIds): array
		{
		if ($fileIds === [])
			{
			return [];
			}

		$link   = self::ident($link);
		$column = self::ident($column);
		[$in, $params] = self::inList($fileIds);
		$s = $this->pdo->prepare("SELECT file_id, `{$column}` FROM `{$link}` WHERE account_id = :a AND file_id IN ({$in})");
		$s->execute($params + ['a' => $this->tenant->accountId()]);
		$out = [];

		foreach ($s->fetchAll(\PDO::FETCH_NUM) as $r)
			{
			$out[(int) $r[0]] = (int) $r[1];
			}

		return $out;
		}

	/**
	 * Free-standing files directly in each of these folders, not deleted
	 * (the "3 files" beside a folder).
	 *
	 * @param list<int> $folderIds
	 * @return array<int,int> folders with none left out
	 */
	public function countInFolders(array $folderIds): array
		{
		if ($folderIds === [])
			{
			return [];
			}

		[$in, $params] = self::inList($folderIds);
		$out = [];

		foreach ($this->scoped(
			"SELECT folder_id, COUNT(*) AS n FROM {T} WHERE {SCOPE} AND folder_id IN ({$in}) AND deleted_at IS NULL GROUP BY folder_id",
			$params,
		)->fetchAll() as $r)
			{
			$out[(int) $r['folder_id']] = (int) $r['n'];
			}

		return $out;
		}

	/**
	 * Files in these folders, not deleted: how many in all, and how many
	 * not $authorId's ("own stops at other people's", C2 rule).
	 *
	 * @param list<int> $folderIds
	 * @return array{all:int, others:int}
	 */
	public function tallyInFolders(array $folderIds, ?int $authorId): array
		{
		if ($folderIds === [])
			{
			return ['all' => 0, 'others' => 0];
			}

		[$in, $params] = self::inList($folderIds);
		$r = $this->scoped(
			"SELECT COUNT(*) AS n, COALESCE(SUM(author_id <> :me), 0) AS o FROM {T} WHERE {SCOPE} AND folder_id IN ({$in}) AND deleted_at IS NULL",
			$params + ['me' => $authorId ?? 0],
		)->fetch();

		return ['all' => (int) ($r['n'] ?? 0), 'others' => (int) ($r['o'] ?? 0)];
		}

	/**
	 * Free-standing files in a project, not deleted, newest first, with
	 * their folder (the project page's Files block). The caller leaves out
	 * those in binned folders.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function latestFree(int $projectId, int $limit): array
		{
		return array_map(self::shape(...), $this->scoped(
			'SELECT * FROM {T} WHERE {SCOPE} AND project_id = :p AND kind = :k AND deleted_at IS NULL ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(2000, $limit)),
			['p' => $projectId, 'k' => self::FREE_STANDING],
		)->fetchAll());
		}

	/**
	 * How many free-standing files, not deleted, each folder of a project
	 * holds directly (key 0: the top).
	 *
	 * @return array<int,int>
	 */
	public function countByFolder(int $projectId): array
		{
		$out = [];

		foreach ($this->scoped(
			'SELECT COALESCE(folder_id, 0) AS f, COUNT(*) AS n FROM {T} WHERE {SCOPE} AND project_id = :p AND kind = :k AND deleted_at IS NULL GROUP BY COALESCE(folder_id, 0)',
			['p' => $projectId, 'k' => self::FREE_STANDING],
		)->fetchAll() as $r)
			{
			$out[(int) $r['f']] = (int) $r['n'];
			}

		return $out;
		}

	/**
	 * Every file in these folders, deleted or not.
	 *
	 * @param list<int> $folderIds
	 * @return list<int>
	 */
	public function idsInFolders(array $folderIds): array
		{
		if ($folderIds === [])
			{
			return [];
			}

		[$in, $params] = self::inList($folderIds);

		return array_map('intval', $this->scoped("SELECT id FROM {T} WHERE {SCOPE} AND folder_id IN ({$in})", $params)->fetchAll(\PDO::FETCH_COLUMN));
		}

	/**
	 * Comments on these free-standing files (C4 step 13), and the files on
	 * those comments, take the files' project: what a move between projects
	 * calls inside its transaction (as items' comments follow them).
	 * Returns the comments changed.
	 *
	 * @param list<int> $fileIds
	 */
	public function commentsFollow(array $fileIds): int
		{
		if ($fileIds === [])
			{
			return 0;
			}

		$aid = $this->tenant->accountId();
		[$in, $params] = self::inList($fileIds);
		$params['a'] = $aid;

		$s = $this->pdo->prepare(
			"SELECT fc.comment_id, f.project_id FROM file_comments fc JOIN files f ON f.id = fc.file_id AND f.account_id = fc.account_id"
			. " WHERE fc.account_id = :a AND fc.file_id IN ({$in})"
		);
		$s->execute($params);
		$byProject = [];

		foreach ($s->fetchAll(\PDO::FETCH_NUM) as $r)
			{
			$byProject[(int) $r[1]][] = (int) $r[0];
			}

		$n = 0;

		foreach ($byProject as $pid => $commentIds)
			{
			foreach (array_chunk($commentIds, 500) as $chunk)
				{
				[$cin, $cp] = self::inList($chunk);
				$cp += ['a' => $aid, 'p' => $pid];

				$u = $this->pdo->prepare("UPDATE comments SET project_id = :p WHERE account_id = :a AND id IN ({$cin})");
				$u->execute($cp);
				$n += $u->rowCount();

				$this->pdo->prepare(
					"UPDATE files f JOIN comment_files cf ON cf.file_id = f.id AND cf.account_id = f.account_id"
					. " SET f.project_id = :p, f.updated_at = NOW() WHERE f.account_id = :a AND cf.comment_id IN ({$cin})"
				)->execute($cp);
				}
			}

		return $n;
		}

	/** The current database time (one clock). */
	public function now(): string
		{
		return (string) $this->unscoped('SELECT NOW()')->fetchColumn();
		}

	// ------------------------------------------------------------ helpers

	/** @return array<string,mixed> */
	private static function shape(array $r): array
		{
		$int = static fn (mixed $v): ?int => $v === null ? null : (int) $v;
		$str = static fn (mixed $v): ?string => $v === null ? null : (string) $v;

		return [
			'id'               => (int) $r['id'],
			'kind'             => (string) $r['kind'],
			'projectId'        => (int) $r['project_id'],
			'folderId'         => $int($r['folder_id']),
			'name'             => (string) $r['name'],
			'currentVersionId' => $int($r['current_version_id']),
			'authorId'         => (int) $r['author_id'],
			'writtenBy'        => $int($r['written_by_id']),
			'commentsClosedAt' => $str($r['comments_closed_at']),
			'commentsClosedBy' => $int($r['comments_closed_by_id']),
			'deletedAt'        => $str($r['deleted_at']),
			'deletedBy'        => $int($r['deleted_by_id']),
			'createdAt'        => (string) $r['created_at'],
			'updatedAt'        => $str($r['updated_at']),
			];
		}

	/** A kind: lower_snake, 1-40, as module kinds will be. */
	private static function kind(string $kind): void
		{
		if (preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $kind) !== 1)
			{
			throw new \LogicException("\"{$kind}\" is not a file kind.");
			}
		}

	public static function ident(string $name): string
		{
		// MySQL's 64: a module table's link tables reach 51 (M1 Part 10b step 20a).
		if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $name) !== 1)
			{
			throw new \LogicException("\"{$name}\" is not a plain table or column name.");
			}

		return $name;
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
