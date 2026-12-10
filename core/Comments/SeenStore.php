<?php
declare(strict_types=1);

namespace Bfm\Core\Comments;

use Bfm\Core\Db\TenantRepository;

/**
 * The "N new" marks (Q13 B): one row per person per thing, in each kind's
 * own seen table (item_seen, discussion_seen), named by CommentKinds.
 *
 * Looking is not a change, so nothing here is logged. A mark is written at
 * most once a minute per person and thing: a reload within the minute runs
 * the statement but changes nothing (as project_visits).
 *
 * Storage only. Machinery: never on Deps.
 */
final class SeenStore extends TenantRepository
	{
	protected function table(): string
		{
		return 'item_seen';
		}

	public function touch(string $table, string $column, int $userId, int $thingId): void
		{
		$table  = CommentStore::ident($table);
		$column = CommentStore::ident($column);

		$this->pdo->prepare(
			"INSERT INTO `{$table}` (account_id, user_id, `{$column}`, seen_at) VALUES (:aid, :uid, :tid, NOW())
			 ON DUPLICATE KEY UPDATE seen_at = IF(seen_at < NOW() - INTERVAL 1 MINUTE, NOW(), seen_at)"
		)->execute(['aid' => $this->tenant->accountId(), 'uid' => $userId, 'tid' => $thingId]);
		}

	/** When the person last opened the thing, or null. */
	public function seenAt(string $table, string $column, int $userId, int $thingId): ?string
		{
		$table  = CommentStore::ident($table);
		$column = CommentStore::ident($column);

		$stmt = $this->pdo->prepare(
			"SELECT seen_at FROM `{$table}` WHERE account_id = :aid AND user_id = :uid AND `{$column}` = :tid"
		);
		$stmt->execute(['aid' => $this->tenant->accountId(), 'uid' => $userId, 'tid' => $thingId]);
		$at = $stmt->fetchColumn();

		return $at === false ? null : (string) $at;
		}
	}
