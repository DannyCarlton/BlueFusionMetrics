<?php
declare(strict_types=1);

namespace Bfm\Core\Comments;

use Bfm\Core\Db\TenantRepository;

/**
 * comment_versions: the earlier text of a changed comment or discussion
 * post (P-1 B). Each change saves the text it replaces. Removing one (P-4
 * A: "Change any comment", at once, logged, no bin) deletes the row.
 *
 * Storage only. Machinery: never on Deps.
 */
final class VersionStore extends TenantRepository
	{
	protected function table(): string
		{
		return 'comment_versions';
		}

	/**
	 * @param string $writtenAt when $body was saved (the comment's created_at, or its previous edited_at)
	 */
	public function add(int $commentId, string $body, string $writtenAt, ?int $replacedBy): int
		{
		return $this->insertScoped([
			'comment_id'     => $commentId,
			'body'           => $body,
			'written_at'     => $writtenAt,
			'replaced_at'    => (string) $this->unscoped('SELECT NOW()')->fetchColumn(),
			'replaced_by_id' => $replacedBy,
			]);
		}

	/**
	 * Oldest first.
	 *
	 * @return list<array{id:int, commentId:int, body:string, writtenAt:string, replacedAt:string, replacedBy:?int}>
	 */
	public function forComment(int $commentId): array
		{
		return array_map(self::shape(...), $this->scoped(
			'SELECT * FROM {T} WHERE {SCOPE} AND comment_id = :cid ORDER BY written_at, id',
			['cid' => $commentId],
		)->fetchAll());
		}

	/** @return array{id:int, commentId:int, body:string, writtenAt:string, replacedAt:string, replacedBy:?int}|null */
	public function find(int $id): ?array
		{
		$r = $this->scoped('SELECT * FROM {T} WHERE {SCOPE} AND id = :id', ['id' => $id])->fetch();

		return $r === false ? null : self::shape($r);
		}

	public function remove(int $id): bool
		{
		return $this->scoped('DELETE FROM {T} WHERE {SCOPE} AND id = :id', ['id' => $id])->rowCount() === 1;
		}

	/**
	 * How many earlier versions each comment has (the "edited" link).
	 *
	 * @param list<int> $commentIds
	 * @return array<int,int> comments with none left out
	 */
	public function counts(array $commentIds): array
		{
		if ($commentIds === [])
			{
			return [];
			}

		$marks  = [];
		$params = [];

		foreach (array_values($commentIds) as $n => $id)
			{
			$marks[]        = ":c{$n}";
			$params["c{$n}"] = (int) $id;
			}

		$out = [];

		foreach ($this->scoped(
			'SELECT comment_id, COUNT(*) AS n FROM {T} WHERE {SCOPE} AND comment_id IN (' . implode(',', $marks) . ') GROUP BY comment_id',
			$params,
		)->fetchAll() as $r)
			{
			$out[(int) $r['comment_id']] = (int) $r['n'];
			}

		return $out;
		}

	/**
	 * @param array<string,mixed> $r
	 * @return array{id:int, commentId:int, body:string, writtenAt:string, replacedAt:string, replacedBy:?int}
	 */
	private static function shape(array $r): array
		{
		return [
			'id'         => (int) $r['id'],
			'commentId'  => (int) $r['comment_id'],
			'body'       => (string) $r['body'],
			'writtenAt'  => (string) $r['written_at'],
			'replacedAt' => (string) $r['replaced_at'],
			'replacedBy' => $r['replaced_by_id'] === null ? null : (int) $r['replaced_by_id'],
			];
		}
	}
