<?php
declare(strict_types=1);

namespace Bfm\Core\Comments;

use Bfm\Core\Db\TenantRepository;

/**
 * comments and the link tables (C3-BUILDPLAN.md section 2; decision D4).
 *
 * Storage only: CommentService decides what may change, checks the text
 * and logs it. Machinery: never on Deps.
 *
 * Link tables, thing tables and seen tables are named by CommentKinds
 * (checked lower_snake names from code), never by a request; ident()
 * checks them again before they go into SQL.
 *
 * Times use the database clock (one clock, the B1 rule), as items do.
 */
final class CommentStore extends TenantRepository
	{
	private const COLUMNS = 'id, kind, project_id, author_id, written_by_id, edited_at, edited_by_id,'
		. ' deleted_at, deleted_by_id, created_at, updated_at';

	protected function table(): string
		{
		return 'comments';
		}

	/**
	 * One comment with its text, deleted or not, or null.
	 *
	 * @return array<string,mixed>|null shape() plus 'body'
	 */
	public function find(int $id): ?array
		{
		$r = $this->scoped('SELECT ' . self::COLUMNS . ', body FROM {T} WHERE {SCOPE} AND id = :id', ['id' => $id])->fetch();

		return $r === false ? null : self::shape($r);
		}

	/** The thing a comment is linked to, or null (no link row: never written by the service). */
	public function thingId(string $link, string $column, int $commentId): ?int
		{
		$link   = self::ident($link);
		$column = self::ident($column);

		$id = $this->scoped(
			"SELECT l.`{$column}` FROM {T} JOIN `{$link}` l ON l.comment_id = {T}.id AND l.account_id = {T}.account_id"
			. ' WHERE {SCOPE} AND {T}.id = :id',
			['id' => $commentId],
		)->fetchColumn();

		return $id === false ? null : (int) $id;
		}

	/** A new comment row. The caller links it in the same transaction. */
	public function insert(string $kind, int $projectId, string $body, int $authorId, ?int $writtenBy): int
		{
		$now = $this->now();

		return $this->insertScoped([
			'kind'          => $kind,
			'project_id'    => $projectId,
			'body'          => $body,
			'author_id'     => $authorId,
			'written_by_id' => $writtenBy,
			'created_at'    => $now,
			]);
		}

	/** The link row: the comment belongs to this thing (D4). */
	public function link(string $link, string $column, int $commentId, string $kind, int $thingId): void
		{
		$link   = self::ident($link);
		$column = self::ident($column);

		$this->pdo->prepare(
			"INSERT INTO `{$link}` (account_id, comment_id, kind, `{$column}`) VALUES (:aid, :cid, :kind, :tid)"
		)->execute(['aid' => $this->tenant->accountId(), 'cid' => $commentId, 'kind' => $kind, 'tid' => $thingId]);
		}

	/**
	 * One thing's comments, oldest first: the latest $limit (before
	 * comment $before when given), deleted ones included (the thread shows
	 * their mark, Q8 B). $exclude leaves out a discussion's opening post.
	 *
	 * @return array{rows:list<array<string,mixed>>, earlier:int} earlier = how many older ones were left out
	 */
	public function thread(string $link, string $column, int $thingId, ?int $exclude, ?int $before, int $limit): array
		{
		$link   = self::ident($link);
		$column = self::ident($column);
		$where  = "WHERE {SCOPE} AND l.`{$column}` = :tid";
		$params = ['tid' => $thingId];

		if ($exclude !== null)
			{
			$where           .= ' AND {T}.id <> :ex';
			$params['ex']     = $exclude;
			}

		if ($before !== null)
			{
			$where             .= ' AND {T}.id < :before';
			$params['before']   = $before;
			}

		$join = "JOIN `{$link}` l ON l.comment_id = {T}.id AND l.account_id = {T}.account_id";
		$rows = $this->scoped(
			'SELECT {T}.' . str_replace(', ', ', {T}.', self::COLUMNS) . ", {T}.body FROM {T} {$join} {$where}"
			. ' ORDER BY {T}.id DESC LIMIT ' . max(1, min(500, $limit)),
			$params,
		)->fetchAll();

		$rows = array_reverse(array_map(self::shape(...), $rows));

		if ($rows === [])
			{
			return ['rows' => [], 'earlier' => 0];
			}

		$earlier = (int) $this->scoped(
			"SELECT COUNT(*) FROM {T} {$join} {$where} AND {T}.id < :oldest",
			$params + ['oldest' => $rows[0]['id']],
		)->fetchColumn();

		return ['rows' => $rows, 'earlier' => $earlier];
		}

	/** New text; edited_at and edited_by_id mark it (Q7 A). */
	public function updateBody(int $id, string $body, ?int $by): bool
		{
		return $this->scoped(
			'UPDATE {T} SET body = :body, edited_at = NOW(), edited_by_id = :by, updated_at = NOW() WHERE {SCOPE} AND id = :id',
			['body' => $body, 'by' => $by, 'id' => $id],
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
	 * Keeps comments.project_id equal to their thing's project (plan section
	 * 2, "Why project_id"): called in the same transaction as any move. C4:
	 * the files on those comments follow too ("files follow their thing"),
	 * here, so no move can leave them behind.
	 *
	 * @param list<int> $thingIds
	 * @return int comments changed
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

		$changed = $this->scoped(
			"UPDATE {T} JOIN `{$link}` l ON l.comment_id = {T}.id AND l.account_id = {T}.account_id"
			. " SET {T}.project_id = :pid WHERE {SCOPE} AND l.`{$column}` IN ({$in})",
			$params + ['pid' => $projectId],
		)->rowCount();

		$this->pdo->prepare(
			'UPDATE files f JOIN comment_files cf ON cf.file_id = f.id AND cf.account_id = f.account_id'
			. " JOIN `{$link}` l ON l.comment_id = cf.comment_id AND l.account_id = cf.account_id"
			. " SET f.project_id = :pid, f.updated_at = NOW() WHERE f.account_id = :aid AND l.`{$column}` IN ({$in})"
		)->execute($params + ['pid' => $projectId, 'aid' => $this->tenant->accountId()]);

		return $changed;
		}

	/** Comments on one thing by anyone but $authorId, not deleted (the "own stops at others' words" rule). */
	public function countByOthers(string $link, string $column, int $thingId, int $authorId): int
		{
		$link   = self::ident($link);
		$column = self::ident($column);

		return (int) $this->scoped(
			"SELECT COUNT(*) FROM {T} JOIN `{$link}` l ON l.comment_id = {T}.id AND l.account_id = {T}.account_id"
			. " WHERE {SCOPE} AND l.`{$column}` = :tid AND {T}.author_id <> :a AND {T}.deleted_at IS NULL",
			['tid' => $thingId, 'a' => $authorId],
		)->fetchColumn();
		}

	/**
	 * Comment counts per thing (Q13 B), in one grouped query: total (not
	 * deleted, opening post left out) and new for $me (not deleted, not by
	 * $me, written after $me last opened the thing; for a thing never
	 * opened, after $baselines[project] or $default). $me null: new is 0.
	 *
	 * @param array{link:string, column:string, table:string, seen:string, opening:?array{0:string,1:string}} $kind
	 * @param list<int> $thingIds
	 * @param array<int,string> $baselines project id => datetime
	 * @return array<int, array{total:int, new:int}> things with no comments left out
	 */
	public function counts(array $kind, array $thingIds, ?int $me, array $baselines, string $default): array
		{
		if ($thingIds === [])
			{
			return [];
			}

		$link   = self::ident($kind['link']);
		$column = self::ident($kind['column']);
		$seen   = self::ident($kind['seen']);
		[$in, $params] = self::inList($thingIds);

		$case = ':bdef';
		$params['bdef'] = $default;

		if ($baselines !== [])
			{
			$case = 'CASE {T}.project_id';
			$n    = 0;

			foreach ($baselines as $pid => $at)
				{
				$case                .= " WHEN :bp{$n} THEN :bt{$n}";
				$params["bp{$n}"]     = (int) $pid;
				$params["bt{$n}"]     = $at;
				$n++;
				}

			$case .= ' ELSE :bdef END';
			}

		$join  = '';
		$where = '';

		if ($kind['opening'] !== null)
			{
			$table   = self::ident($kind['table']);
			$opening = self::ident($kind['opening'][0]);
			$join    = " JOIN `{$table}` t ON t.id = l.`{$column}` AND t.account_id = l.account_id";
			$where   = " AND (t.`{$opening}` IS NULL OR {T}.id <> t.`{$opening}`)";
			}

		$params['me1'] = $me ?? 0;
		$params['me2'] = $me ?? 0;

		$out = [];

		foreach ($this->scoped(
			"SELECT l.`{$column}` AS tid, SUM({T}.deleted_at IS NULL) AS total,"
			. " SUM({T}.deleted_at IS NULL AND {T}.author_id <> :me1 AND {T}.created_at > COALESCE(s.seen_at, {$case})) AS fresh"
			. " FROM `{$link}` l JOIN {T} ON {T}.id = l.comment_id AND {T}.account_id = l.account_id{$join}"
			. " LEFT JOIN `{$seen}` s ON s.`{$column}` = l.`{$column}` AND s.user_id = :me2 AND s.account_id = l.account_id"
			. " WHERE {SCOPE} AND l.`{$column}` IN ({$in}){$where}"
			. " GROUP BY l.`{$column}`",
			$params,
		)->fetchAll() as $r)
			{
			$out[(int) $r['tid']] = ['total' => (int) $r['total'], 'new' => $me === null ? 0 : (int) $r['fresh']];
			}

		return $out;
		}

	/**
	 * Comments deleted one by one (Q8 B) in the given projects, whose thing
	 * is not in the bin itself (those go with it): the project bin's list.
	 *
	 * @param array{link:string, column:string, table:string} $kind
	 * @param list<int> $projectIds
	 * @return list<array<string,mixed>> shape() plus 'body' and 'thingId'
	 */
	public function binnedIn(array $kind, array $projectIds): array
		{
		if ($projectIds === [])
			{
			return [];
			}

		$link   = self::ident($kind['link']);
		$column = self::ident($kind['column']);
		$table  = self::ident($kind['table']);
		[$in, $params] = self::inList($projectIds);

		return array_map(
			static fn (array $r): array => self::shape($r) + ['thingId' => (int) $r['thing_id']],
			$this->scoped(
				'SELECT {T}.' . str_replace(', ', ', {T}.', self::COLUMNS) . ", {T}.body, l.`{$column}` AS thing_id FROM {T}"
				. " JOIN `{$link}` l ON l.comment_id = {T}.id AND l.account_id = {T}.account_id"
				. " JOIN `{$table}` t ON t.id = l.`{$column}` AND t.account_id = l.account_id"
				. " WHERE {SCOPE} AND {T}.project_id IN ({$in}) AND {T}.deleted_at IS NOT NULL AND t.deleted_at IS NULL"
				. ' ORDER BY {T}.deleted_at, {T}.id',
				$params,
			)->fetchAll(),
		);
		}

	/**
	 * Closes or reopens comments on one thing (Q9 B): its own table's
	 * comments_closed_at / comments_closed_by_id.
	 */
	public function setClosed(string $table, int $thingId, bool $closed, ?int $by): bool
		{
		$table = self::ident($table);
		$stmt  = $this->pdo->prepare(
			"UPDATE `{$table}` SET comments_closed_at = " . ($closed ? 'NOW()' : 'NULL') . ', comments_closed_by_id = :by'
			. ' WHERE account_id = :aid AND id = :id AND comments_closed_at IS ' . ($closed ? 'NULL' : 'NOT NULL')
		);
		$stmt->execute(['by' => $closed ? $by : null, 'aid' => $this->tenant->accountId(), 'id' => $thingId]);

		return $stmt->rowCount() === 1;
		}

	/**
	 * Sets a thing's opening post (discussions), only while it has none.
	 */
	public function setOpening(string $table, string $column, int $thingId, int $commentId): bool
		{
		$table  = self::ident($table);
		$column = self::ident($column);
		$stmt   = $this->pdo->prepare(
			"UPDATE `{$table}` SET `{$column}` = :cid WHERE account_id = :aid AND id = :id AND `{$column}` IS NULL"
		);
		$stmt->execute(['cid' => $commentId, 'aid' => $this->tenant->accountId(), 'id' => $thingId]);

		return $stmt->rowCount() === 1;
		}

	/**
	 * Each thing's project (for counts on a list), things in this account
	 * only. $project is the thing table's project column (a module table
	 * names its own, M1 Part 10b step 20c); a thing with none is left out.
	 *
	 * @param list<int> $ids
	 * @return array<int,int> thing id => project id
	 */
	public function projectsOf(string $table, array $ids, string $project = 'project_id'): array
		{
		if ($ids === [])
			{
			return [];
			}

		$table   = self::ident($table);
		$project = self::ident($project);
		[$in, $params] = self::inList($ids);
		$stmt = $this->pdo->prepare("SELECT id, `{$project}` AS project_id FROM `{$table}` WHERE account_id = :aid AND id IN ({$in})"
			. " AND `{$project}` IS NOT NULL");
		$stmt->execute($params + ['aid' => $this->tenant->accountId()]);

		$out = [];

		foreach ($stmt->fetchAll() as $r)
			{
			$out[(int) $r['id']] = (int) $r['project_id'];
			}

		return $out;
		}

	/** The current database time (one clock). */
	public function now(): string
		{
		return (string) $this->unscoped('SELECT NOW()')->fetchColumn();
		}

	public function accountId(): int
		{
		return $this->tenant->accountId();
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
			'id'         => (int) $r['id'],
			'kind'       => (string) $r['kind'],
			'projectId'  => (int) $r['project_id'],
			'body'       => (string) ($r['body'] ?? ''),
			'authorId'   => (int) $r['author_id'],
			'writtenBy'  => $int($r['written_by_id']),
			'editedAt'   => $str($r['edited_at']),
			'editedBy'   => $int($r['edited_by_id']),
			'deletedAt'  => $str($r['deleted_at']),
			'deletedBy'  => $int($r['deleted_by_id']),
			'createdAt'  => (string) $r['created_at'],
			'updatedAt'  => $str($r['updated_at']),
			];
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
