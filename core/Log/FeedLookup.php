<?php
declare(strict_types=1);

namespace Bfm\Core\Log;

use Bfm\Core\Db\TenantRepository;

/**
 * What the feed needs to know about the things a page of entries names,
 * read in one query per kind per page (C5-BUILDPLAN.md section 7): whether
 * each still exists, its title now, whether it is in the bin, and where it
 * sits (for grouping); and comments' text for the excerpts.
 *
 * Read-only, account-scoped like every repository: {SCOPE} is applied to
 * whichever of its fixed tables a query names. No table name ever comes
 * from a caller.
 *
 * Machinery: it answers without checking who is asking. FeedService checks
 * the reader before it shows anything this returns.
 */
final class FeedLookup extends TenantRepository
	{
	/** table => [title column, place column or null] */
	private const TABLES = [
		'items'       => ['title', 'parent_id'],
		'discussions' => ['title', null],
		'files'       => ['name', 'folder_id'],
		'folders'     => ['name', 'parent_id'],
		'projects'    => ['name', 'parent_id'],
		];

	private string $current = 'items';

	protected function table(): string
		{
		return $this->current;
		}

	/**
	 * @param list<int> $ids
	 * @return array<int, array{title:string, place:?int, projectId:?int, binned:bool}>
	 */
	public function things(string $table, array $ids): array
		{
		if (!isset(self::TABLES[$table]))
			{
			throw new \InvalidArgumentException("FeedLookup has no table \"{$table}\".");
			}

		$ids = self::ints($ids);

		if ($ids === [])
			{
			return [];
			}

		[$title, $place] = self::TABLES[$table];
		$this->current   = $table;
		$project         = $table === 'projects' ? 'NULL' : 'project_id';
		$out             = [];

		foreach ($this->scoped(
			"SELECT id, {$title} AS title, " . ($place === null ? 'NULL' : $place) . " AS place, {$project} AS project_id, deleted_at"
			. ' FROM {T} WHERE {SCOPE} AND id IN (' . implode(',', $ids) . ')'
		)->fetchAll() as $r)
			{
			$out[(int) $r['id']] = [
				'title'     => (string) $r['title'],
				'place'     => $r['place'] === null ? null : (int) $r['place'],
				'projectId' => $r['project_id'] === null ? null : (int) $r['project_id'],
				'binned'    => $r['deleted_at'] !== null,
				];
			}

		return $out;
		}

	/**
	 * Comments as they read now, for the excerpts (Q13 B): text and whether
	 * each is in the bin. A comment removed for good is simply absent.
	 *
	 * @param list<int> $ids
	 * @return array<int, array{body:string, binned:bool, projectId:int}>
	 */
	public function comments(array $ids): array
		{
		$ids = self::ints($ids);

		if ($ids === [])
			{
			return [];
			}

		$this->current = 'comments';
		$out           = [];

		foreach ($this->scoped(
			'SELECT id, body, deleted_at, project_id FROM {T} WHERE {SCOPE} AND id IN (' . implode(',', $ids) . ')'
		)->fetchAll() as $r)
			{
			$out[(int) $r['id']] = [
				'body'      => (string) $r['body'],
				'binned'    => $r['deleted_at'] !== null,
				'projectId' => (int) $r['project_id'],
				];
			}

		return $out;
		}

	/**
	 * @param list<mixed> $ids
	 * @return list<int>
	 */
	private static function ints(array $ids): array
		{
		$out = [];

		foreach ($ids as $id)
			{
			if (is_int($id) && $id > 0)
				{
				$out[$id] = $id;
				}
			}

		return array_values($out);
		}
	}
