<?php
declare(strict_types=1);

namespace Bfm\Core\Projects;

use Bfm\Core\Db\TenantRepository;

/**
 * project_visits: which projects a person opened lately, for the
 * switcher's "recent first" (P-7 A; C1-BUILDPLAN.md sections 2 and 10).
 *
 * Looking is not a change, so nothing here is logged. A visit is written
 * at most once a minute per person and project: a reload within the minute
 * runs the statement but changes nothing.
 *
 * Storage only. Machinery: never on Deps.
 */
final class ProjectVisitStore extends TenantRepository
	{
	public const RECENT = 10;

	protected function table(): string
		{
		return 'project_visits';
		}

	public function touch(int $userId, int $projectId): void
		{
		$stmt = $this->pdo->prepare(
			'INSERT INTO project_visits (account_id, user_id, project_id, visited_at) VALUES (:aid, :uid, :pid, NOW())
			 ON DUPLICATE KEY UPDATE visited_at = IF(visited_at < NOW() - INTERVAL 1 MINUTE, NOW(), visited_at)'
		);

		$stmt->execute(['aid' => $this->tenant->accountId(), 'uid' => $userId, 'pid' => $projectId]);
		}

	/**
	 * The person's most recently opened projects, newest first.
	 *
	 * @return list<int>
	 */
	public function recent(int $userId, int $limit = self::RECENT): array
		{
		return array_map('intval', $this->scoped(
			'SELECT project_id FROM {T} WHERE {SCOPE} AND user_id = :uid ORDER BY visited_at DESC, project_id DESC LIMIT '
			. max(1, min(50, $limit)),
			['uid' => $userId],
		)->fetchAll(\PDO::FETCH_COLUMN));
		}
	}
