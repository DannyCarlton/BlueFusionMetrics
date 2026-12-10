<?php
declare(strict_types=1);

namespace Bfm\Core\Comments;

use Bfm\Core\Db\TenantRepository;

/**
 * comment_mentions: who each comment mentions, by person number (Q12 B).
 * Rewritten on every change of the comment, in the same transaction. C6
 * reads it to decide whom to tell; until then nobody is told anything.
 *
 * Storage only. Machinery: never on Deps.
 */
final class MentionStore extends TenantRepository
	{
	protected function table(): string
		{
		return 'comment_mentions';
		}

	/**
	 * Makes the comment's mentions exactly $userIds.
	 *
	 * @param list<int> $userIds
	 */
	public function set(int $commentId, array $userIds): void
		{
		$this->scoped('DELETE FROM {T} WHERE {SCOPE} AND comment_id = :cid', ['cid' => $commentId]);

		$add = $this->pdo->prepare('INSERT INTO comment_mentions (account_id, comment_id, user_id) VALUES (:aid, :cid, :uid)');

		foreach (array_values(array_unique(array_map('intval', $userIds))) as $uid)
			{
			$add->execute(['aid' => $this->tenant->accountId(), 'cid' => $commentId, 'uid' => $uid]);
			}
		}

	/** @return list<int> */
	public function forComment(int $commentId): array
		{
		return array_map('intval', $this->scoped(
			'SELECT user_id FROM {T} WHERE {SCOPE} AND comment_id = :cid ORDER BY user_id',
			['cid' => $commentId],
		)->fetchAll(\PDO::FETCH_COLUMN));
		}
	}
