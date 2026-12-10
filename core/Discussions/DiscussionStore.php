<?php
declare(strict_types=1);

namespace Bfm\Core\Discussions;

use Bfm\Core\Db\TenantRepository;

/**
 * discussions (C3-BUILDPLAN.md section 2; Q1 C): titled threads per
 * project. The opening post is a comment (opening_comment_id), so this
 * table holds only the title, the project and the states.
 *
 * Storage only: DiscussionService decides what may change and logs it.
 * Machinery: never on Deps. Times use the database clock.
 */
final class DiscussionStore extends TenantRepository
	{
	/** Every reader gets these, with the opening post's author (whose discussion it is). */
	private const SELECT = 'SELECT {T}.id, {T}.project_id, {T}.title, {T}.opening_comment_id, {T}.last_activity_at,'
		. ' {T}.comments_closed_at, {T}.comments_closed_by_id, {T}.deleted_at, {T}.deleted_by_id, {T}.created_at,'
		. ' {T}.updated_at, c.author_id'
		. ' FROM {T} LEFT JOIN comments c ON c.id = {T}.opening_comment_id AND c.account_id = {T}.account_id';

	protected function table(): string
		{
		return 'discussions';
		}

	/** @return array<string,mixed>|null binned or not */
	public function find(int $id): ?array
		{
		$r = $this->scoped(self::SELECT . ' WHERE {SCOPE} AND {T}.id = :id', ['id' => $id])->fetch();

		return $r === false ? null : self::shape($r);
		}

	/**
	 * One project's discussions, latest activity first; the bin left out.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function forProject(int $projectId): array
		{
		return array_map(self::shape(...), $this->scoped(
			self::SELECT . ' WHERE {SCOPE} AND {T}.project_id = :pid AND {T}.deleted_at IS NULL'
			. ' ORDER BY {T}.last_activity_at DESC, {T}.id DESC',
			['pid' => $projectId],
		)->fetchAll());
		}

	/**
	 * One project's binned discussions, oldest first.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function binned(int $projectId): array
		{
		return array_map(self::shape(...), $this->scoped(
			self::SELECT . ' WHERE {SCOPE} AND {T}.project_id = :pid AND {T}.deleted_at IS NOT NULL'
			. ' ORDER BY {T}.deleted_at, {T}.id',
			['pid' => $projectId],
		)->fetchAll());
		}

	/** A new discussion; its opening post is set next, in the same transaction. */
	public function create(int $projectId, string $title): int
		{
		$now = (string) $this->unscoped('SELECT NOW()')->fetchColumn();

		return $this->insertScoped([
			'project_id'       => $projectId,
			'title'            => $title,
			'last_activity_at' => $now,
			'created_at'       => $now,
			]);
		}

	public function setTitle(int $id, string $title): bool
		{
		return $this->scoped(
			'UPDATE {T} SET title = :t, updated_at = NOW() WHERE {SCOPE} AND id = :id',
			['t' => $title, 'id' => $id],
		)->rowCount() === 1;
		}

	/** A new comment: the list's order. */
	public function touch(int $id): void
		{
		$this->scoped('UPDATE {T} SET last_activity_at = NOW() WHERE {SCOPE} AND id = :id', ['id' => $id]);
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

	/** To another project; the caller moves its comments' project_id in the same transaction. */
	public function move(int $id, int $projectId): bool
		{
		return $this->scoped(
			'UPDATE {T} SET project_id = :pid, updated_at = NOW() WHERE {SCOPE} AND id = :id',
			['pid' => $projectId, 'id' => $id],
		)->rowCount() === 1;
		}

	/**
	 * Binned discussions per project (the site bin's line per project).
	 *
	 * @param list<int> $projectIds
	 * @return array<int,int>
	 */
	public function binnedCounts(array $projectIds): array
		{
		if ($projectIds === [])
			{
			return [];
			}

		$marks  = [];
		$params = [];

		foreach (array_values($projectIds) as $n => $id)
			{
			$marks[]         = ":p{$n}";
			$params["p{$n}"] = (int) $id;
			}

		$out = [];

		foreach ($this->scoped(
			'SELECT project_id, COUNT(*) AS n FROM {T} WHERE {SCOPE} AND deleted_at IS NOT NULL AND project_id IN ('
			. implode(',', $marks) . ') GROUP BY project_id',
			$params,
		)->fetchAll() as $r)
			{
			$out[(int) $r['project_id']] = (int) $r['n'];
			}

		return $out;
		}

	public function accountId(): int
		{
		return $this->tenant->accountId();
		}

	/**
	 * @param array<string,mixed> $r
	 * @return array<string,mixed>
	 */
	private static function shape(array $r): array
		{
		$int = static fn (mixed $v): ?int => $v === null ? null : (int) $v;
		$str = static fn (mixed $v): ?string => $v === null ? null : (string) $v;

		return [
			'id'               => (int) $r['id'],
			'projectId'        => (int) $r['project_id'],
			'title'            => (string) $r['title'],
			'openingCommentId' => $int($r['opening_comment_id']),
			'authorId'         => $int($r['author_id'] ?? null),
			'lastActivityAt'   => (string) $r['last_activity_at'],
			'closedAt'         => $str($r['comments_closed_at']),
			'closedBy'         => $int($r['comments_closed_by_id']),
			'deletedAt'        => $str($r['deleted_at']),
			'deletedBy'        => $int($r['deleted_by_id']),
			'createdAt'        => (string) $r['created_at'],
			'updatedAt'        => $str($r['updated_at']),
			];
		}
	}
