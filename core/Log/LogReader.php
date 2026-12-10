<?php
declare(strict_types=1);

namespace Bfm\Core\Log;

use Bfm\Core\Db\TenantRepository;

/**
 * Reads activity_log in pages for the feeds and the Site log
 * (C5-BUILDPLAN.md section 8). Never writes: ActivityLog writes, and
 * LogRetention (Part 4) is the only code that removes.
 *
 * Paging is by entry number, never OFFSET: batch() returns up to $limit
 * rows older than $before (or newer than $after), so a page costs the same
 * however deep it is. Which index answers depends on the scope:
 *   one person          (account_id, actor_user_id, id)
 *   up to 10 projects   (account_id, project_id, id), one query each,
 *                       merged here (each is a bounded index range)
 *   more, or all        the primary key walked backwards from $before
 * FeedService caps how many rows one page load may examine (2,000), so
 * the cost of the home feed is fixed however large the log grows.
 *
 * Machinery: answers about every entry in the account; pages never get it.
 */
final class LogReader extends TenantRepository
	{
	/** Above this many projects one walk of the whole log is cheaper than a query each. */
	public const PER_PROJECT_MAX = 10;

	protected function table(): string
		{
		return 'activity_log';
		}

	/**
	 * Up to $limit rows, newest first when walking back ($after null), oldest
	 * first when walking forward. Rows the scope cannot match are left out by
	 * the query where an index allows it; FeedService checks the rest.
	 *
	 * @param list<int>|null $projects null: every project and none
	 * @return list<array{id:int, actor:?int, for:?int, label:?string, action:string, targetType:string, targetId:?int, name:?string, projectId:?int, details:array<string,mixed>, at:string}>
	 */
	public function batch(?array $projects, ?int $actor, ?int $before, ?int $after, int $limit, ?int $minId = null, ?int $maxId = null): array
		{
		$limit = max(1, min(1000, $limit));
		$back  = $after === null;
		$where = '{SCOPE}';
		$p     = [];

		if ($back && $before !== null)
			{
			$where .= ' AND id < :cur';
			$p['cur'] = $before;
			}
		elseif (!$back)
			{
			$where .= ' AND id > :cur';
			$p['cur'] = $after;
			}

		if ($minId !== null)
			{
			$where .= ' AND id >= :minid';
			$p['minid'] = $minId;
			}

		if ($maxId !== null)
			{
			$where .= ' AND id <= :maxid';
			$p['maxid'] = $maxId;
			}

		$order = $back ? 'DESC' : 'ASC';

		if ($projects === [])
			{
			return [];
			}

		if ($actor !== null)
			{
			$rows = $this->scoped(
				"SELECT * FROM {T} WHERE {$where} AND actor_user_id = :actor ORDER BY id {$order} LIMIT {$limit}",
				$p + ['actor' => $actor],
			)->fetchAll();

			return $this->rows($rows, $projects);
			}

		if ($projects !== null && count($projects) <= self::PER_PROJECT_MAX)
			{
			$all = [];

			foreach ($projects as $pid)
				{
				foreach ($this->scoped(
					"SELECT * FROM {T} WHERE {$where} AND project_id = :pid ORDER BY id {$order} LIMIT {$limit}",
					$p + ['pid' => $pid],
				)->fetchAll() as $r)
					{
					$all[] = $r;
					}
				}

			usort($all, static fn (array $a, array $b): int => $back ? (int) $b['id'] <=> (int) $a['id'] : (int) $a['id'] <=> (int) $b['id']);

			return $this->rows(array_slice($all, 0, $limit), null);
			}

		$rows = $this->scoped("SELECT * FROM {T} WHERE {$where} ORDER BY id {$order} LIMIT {$limit}", $p)->fetchAll();

		return $this->rows($rows, $projects);
		}

	/**
	 * The first entry on or after a moment (UTC), or the last one before it:
	 * a date filter turns into entry numbers once, through
	 * (account_id, created_at).
	 */
	public function idAt(string $utc, bool $onOrAfter): ?int
		{
		$id = $onOrAfter
			? $this->scoped('SELECT MIN(id) FROM {T} WHERE {SCOPE} AND created_at >= :d', ['d' => $utc])->fetchColumn()
			: $this->scoped('SELECT MAX(id) FROM {T} WHERE {SCOPE} AND created_at < :d', ['d' => $utc])->fetchColumn();

		return $id === null || $id === false ? null : (int) $id;
		}

	/** Whether any entry lies beyond $id in that direction (for the Newer link). */
	public function anyBeyond(int $id, bool $newer): bool
		{
		return $this->scoped(
			'SELECT 1 FROM {T} WHERE {SCOPE} AND id ' . ($newer ? '>' : '<') . ' :id LIMIT 1',
			['id' => $id],
		)->fetchColumn() !== false;
		}

	/**
	 * The recorded names of projects removed for good, from their
	 * project.purged entries (the Site log names them; nothing else can).
	 *
	 * @param list<int> $ids
	 * @return array<int, string>
	 */
	public function purgedProjectNames(array $ids): array
		{
		$ids = array_values(array_unique(array_map('intval', $ids)));

		if ($ids === [])
			{
			return [];
			}

		$in  = implode(',', $ids);
		$out = [];

		foreach ($this->scoped(
			"SELECT target_id, target_name, details FROM {T} WHERE {SCOPE} AND action = 'project.purged' AND target_id IN ({$in})"
		)->fetchAll() as $r)
			{
			$d    = json_decode((string) ($r['details'] ?? ''), true);
			$name = $r['target_name'] ?? (is_array($d) ? ($d['name'] ?? null) : null);

			if (is_string($name) && $name !== '')
				{
				$out[(int) $r['target_id']] = $name;
				}
			}

		return $out;
		}

	/**
	 * @param list<array<string,mixed>> $rows
	 * @param list<int>|null $projects keep only these (null: all)
	 * @return list<array{id:int, actor:?int, for:?int, label:?string, action:string, targetType:string, targetId:?int, name:?string, projectId:?int, details:array<string,mixed>, at:string}>
	 */
	private function rows(array $rows, ?array $projects): array
		{
		$keep = $projects === null ? null : array_flip($projects);
		$out  = [];

		foreach ($rows as $r)
			{
			$pid = $r['project_id'] === null ? null : (int) $r['project_id'];

			$d = $r['details'] === null ? [] : json_decode((string) $r['details'], true);

			$out[] = [
				'id'         => (int) $r['id'],
				'actor'      => $r['actor_user_id'] === null ? null : (int) $r['actor_user_id'],
				'for'        => $r['for_user_id'] === null ? null : (int) $r['for_user_id'],
				'label'      => $r['actor_label'] === null ? null : (string) $r['actor_label'],
				'action'     => (string) $r['action'],
				'targetType' => (string) $r['target_type'],
				'targetId'   => $r['target_id'] === null ? null : (int) $r['target_id'],
				'name'       => isset($r['target_name']) ? (string) $r['target_name'] : null,
				'projectId'  => $pid,
				'details'    => is_array($d) ? $d : [],
				'at'         => (string) $r['created_at'],
				// Rows outside the scope still count as examined: the caller
				// needs the cursor to move past them.
				'inScope'    => $keep === null || ($pid !== null && isset($keep[$pid])),
				];
			}

		return $out;
		}
	}
