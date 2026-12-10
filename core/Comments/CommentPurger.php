<?php
declare(strict_types=1);

namespace Bfm\Core\Comments;

use Bfm\Core\Files\FilePurger;
use Bfm\Core\Settings\Settings;
use PDO;

/**
 * Removes comments and discussions for good (C3-BUILDPLAN.md section 6):
 * the cleanup job when their days in the bin are up, "Delete for good"
 * through DiscussionService, and ItemPurger / ProjectPurger before they
 * remove what the comments are on.
 *
 * NOT TENANT-SCOPED by class (P-4* pattern, as ItemPurger): the cleanup
 * job works across every account. Every query here names account_id
 * itself; nothing here takes input from a page except through a service
 * that has checked the account and the permission first.
 *
 * Order (every key RESTRICT unless noted, so a missed step fails):
 *   a comment      its row; link, mention and version rows go with it
 *                  (CASCADE); the "deleted" mark with it (P-3 B)
 *   an item        its comments first, then the item (ItemPurger)
 *   a discussion   opening_comment_id cleared, its comments, then it
 *   a project      its discussions with their comments, then the comments
 *                  left (on items), then items, then the project
 *
 * Comments are found first and deleted by id: a DELETE joined to the link
 * table would read the rows its own CASCADE is removing.
 *
 * C4 (section 6): files on the comments go first (FilePurger), since
 * comment_files.comment_id is RESTRICT. The FilePurger is made here from
 * the same connection when not given; ItemPurger and ProjectPurger reach
 * it through files(), so one purger books every name for after the
 * commit.
 *
 * Callers run these inside a transaction and log what they return.
 * Machinery: never on Deps.
 */
final class CommentPurger
	{
	/** Comments removed per cleanup run, at most (the rest go next hour). */
	public const PER_RUN = 200;

	/** Discussions removed per cleanup run, at most. */
	public const DISCUSSIONS_PER_RUN = 50;

	private readonly FilePurger $files;

	public function __construct(private readonly PDO $pdo, ?FilePurger $files = null)
		{
		$this->files = $files ?? new FilePurger($pdo);
		}

	/** The file purger this one uses (ItemPurger and ProjectPurger share it). */
	public function files(): FilePurger
		{
		return $this->files;
		}

	/**
	 * Every comment on the given things (an item about to be removed for
	 * good), deleted or not.
	 *
	 * @param list<int> $thingIds
	 * @return int comments removed
	 */
	public function purgeOnThings(int $accountId, string $link, string $column, array $thingIds): int
		{
		if ($thingIds === [])
			{
			return 0;
			}

		$link   = CommentStore::ident($link);
		$column = CommentStore::ident($column);
		[$in, $params] = self::inList($thingIds);

		$stmt = $this->pdo->prepare("SELECT comment_id FROM `{$link}` WHERE account_id = :aid AND `{$column}` IN ({$in})");
		$stmt->execute($params + ['aid' => $accountId]);

		return $this->purgeComments($accountId, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
		}

	/**
	 * @param list<int> $ids
	 * @return int comments removed
	 */
	public function purgeComments(int $accountId, array $ids): int
		{
		$n = 0;

		foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk)
			{
			$this->files->purgeOnComments($accountId, $chunk);

			[$in, $params] = self::inList($chunk);
			$stmt = $this->pdo->prepare("DELETE FROM comments WHERE account_id = :aid AND id IN ({$in})");
			$stmt->execute($params + ['aid' => $accountId]);
			$n += $stmt->rowCount();
			}

		return $n;
		}

	/**
	 * Discussions with every comment in them, binned or not.
	 *
	 * @param list<int> $ids
	 * @return list<array{id:int, title:string, projectId:int, comments:int}>
	 */
	public function purgeDiscussions(int $accountId, array $ids): array
		{
		if ($ids === [])
			{
			return [];
			}

		[$in, $params] = self::inList($ids);
		$params['aid'] = $accountId;

		$stmt = $this->pdo->prepare("SELECT id, title, project_id FROM discussions WHERE account_id = :aid AND id IN ({$in}) ORDER BY id");
		$stmt->execute($params);
		$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

		if ($rows === [])
			{
			return [];
			}

		$found = array_map(static fn (array $r): int => (int) $r['id'], $rows);
		[$in, $params] = self::inList($found);
		$params['aid'] = $accountId;

		$this->pdo->prepare("UPDATE discussions SET opening_comment_id = NULL WHERE account_id = :aid AND id IN ({$in})")->execute($params);

		$out = [];

		foreach ($rows as $r)
			{
			$out[] = [
				'id'        => (int) $r['id'],
				'title'     => (string) $r['title'],
				'projectId' => (int) $r['project_id'],
				'comments'  => $this->purgeOnThings($accountId, 'discussion_comments', 'discussion_id', [(int) $r['id']]),
				];
			}

		$this->pdo->prepare("DELETE FROM discussions WHERE account_id = :aid AND id IN ({$in})")->execute($params);

		return $out;
		}

	/**
	 * Everything comment-shaped in the given projects (ProjectPurger, before
	 * the items and the project): their discussions, then every comment left
	 * (those on items; kinds added later too, as each comment carries its
	 * project).
	 *
	 * @param list<int> $projectIds
	 * @return array{discussions:int, comments:int}
	 */
	public function purgeInProjects(int $accountId, array $projectIds): array
		{
		if ($projectIds === [])
			{
			return ['discussions' => 0, 'comments' => 0];
			}

		[$in, $params] = self::inList($projectIds, 'p');
		$params['aid'] = $accountId;

		$stmt = $this->pdo->prepare("SELECT id FROM discussions WHERE account_id = :aid AND project_id IN ({$in})");
		$stmt->execute($params);
		$gone = $this->purgeDiscussions($accountId, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));

		$stmt = $this->pdo->prepare("SELECT id FROM comments WHERE account_id = :aid AND project_id IN ({$in})");
		$stmt->execute($params);
		$n = $this->purgeComments($accountId, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));

		return [
			'discussions' => count($gone),
			'comments'    => $n + array_sum(array_column($gone, 'comments')),
			];
		}

	/**
	 * Comments deleted one by one whose days in the bin are up, in every
	 * account (each account's projects.bin_days). Whatever the thing is
	 * doing: if it is in the bin too, the comment's own days still count.
	 *
	 * @return list<array{accountId:int, id:int, projectId:int, kind:string}>
	 */
	public function dueComments(int $limit = self::PER_RUN): array
		{
		return $this->due(
			'SELECT account_id, id, project_id, kind, deleted_at FROM comments WHERE deleted_at IS NOT NULL ORDER BY deleted_at, id',
			$limit,
			static fn (array $r): array => ['projectId' => (int) $r['project_id'], 'kind' => (string) $r['kind']],
		);
		}

	/**
	 * Binned discussions whose days are up, in every account.
	 *
	 * @return list<array{accountId:int, id:int}>
	 */
	public function dueDiscussions(int $limit = self::DISCUSSIONS_PER_RUN): array
		{
		return $this->due(
			'SELECT account_id, id, deleted_at FROM discussions WHERE deleted_at IS NOT NULL ORDER BY deleted_at, id',
			$limit,
			static fn (array $r): array => [],
		);
		}

	/**
	 * @param callable(array<string,mixed>): array<string,mixed> $extra
	 * @return list<array<string,mixed>>
	 */
	private function due(string $sql, int $limit, callable $extra): array
		{
		$days = [];

		foreach ($this->pdo->query(
			"SELECT account_id, setting_value FROM settings WHERE setting_key = 'projects.bin_days'"
		)->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$days[(int) $r['account_id']] = Settings::check('projects.bin_days', (string) $r['setting_value']);
			}

		$default = Settings::definition('projects.bin_days')[3];
		$now     = (string) $this->pdo->query('SELECT NOW()')->fetchColumn();
		$out     = [];

		foreach ($this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$aid  = (int) $r['account_id'];
			$keep = $days[$aid] ?? $default;

			if (strtotime((string) $r['deleted_at'] . ' UTC') > strtotime($now . ' UTC') - $keep * 86400)
				{
				continue;
				}

			$out[] = ['accountId' => $aid, 'id' => (int) $r['id']] + $extra($r);

			if (count($out) >= $limit)
				{
				break;
				}
			}

		return $out;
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
