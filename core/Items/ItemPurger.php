<?php
declare(strict_types=1);

namespace Bfm\Core\Items;

use Bfm\Core\Comments\CommentPurger;
use Bfm\Core\Modules\ModuleThingPurger;
use Bfm\Core\Projects\ProjectTree;
use Bfm\Core\Settings\Settings;
use PDO;

/**
 * Removes items for good (C2-BUILDPLAN.md section 7): the cleanup job when
 * a binned item's days are up, "Delete for good" (settings.manage) through
 * ItemService, and ProjectPurger before it removes a project.
 *
 * NOT TENANT-SCOPED by class (P-4* pattern, as ProjectPurger): the cleanup
 * job works across every account. Every query here names account_id
 * itself, and nothing here takes input from a page except through
 * ItemService, which has checked the account and the permission first.
 *
 * Order matters: the parent key is RESTRICT, so items go deepest level
 * first. Before the deletes, every "done with" and "binned with" link into
 * or out of the items going is cleared, so no delete has to change another
 * row in the same table, and a missed step fails on the key instead of
 * leaving an orphan.
 *
 * C3: each item's comments go first (item_comments.item_id is RESTRICT),
 * deleted ones included; their seen marks go with the item (CASCADE).
 * The CommentPurger is made here from the same connection when not given,
 * as ProjectPurger makes its ItemPurger.
 *
 * C4: before the comments, the files on the items (FilePurger, through
 * the CommentPurger's, so one purger books every name for after the
 * commit); files on the items' comments go with the comments.
 *
 * M1 Part 10b step 20c: before anything else, the comments and files on
 * module rows whose `item` column names an item going (ModuleThingPurger):
 * those rows go with the item (ON DELETE CASCADE), and their comment and
 * file links would refuse it (RESTRICT). Made here from the same connection
 * and CommentPurger when not given.
 *
 * Callers run these inside a transaction and log what they return.
 * Machinery: never on Deps.
 */
final class ItemPurger
	{
	/** Binned items (with what is beneath them) removed per cleanup run, at most. */
	public const PER_RUN = 50;

	private readonly CommentPurger $comments;

	private readonly ModuleThingPurger $modules;

	public function __construct(private readonly PDO $pdo, ?CommentPurger $comments = null, ?ModuleThingPurger $modules = null)
		{
		$this->comments = $comments ?? new CommentPurger($pdo);
		$this->modules  = $modules ?? new ModuleThingPurger($pdo, $this->comments);
		}

	/**
	 * Removes $rootId and everything beneath it (whatever their state).
	 *
	 * @return list<array{id:int, title:string, projectId:int, parentId:?int, level:int}> what was removed, deepest first
	 */
	public function purgeTree(int $accountId, int $rootId): array
		{
		$stmt = $this->pdo->prepare(
			'SELECT i.id, i.parent_id, i.level, i.title, i.project_id FROM items i'
			. ' JOIN items r ON r.project_id = i.project_id AND r.account_id = i.account_id'
			. ' WHERE i.account_id = :aid AND r.id = :root'
		);
		$stmt->execute(['aid' => $accountId, 'root' => $rootId]);

		$all = [];

		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$all[(int) $r['id']] = [
				'id'        => (int) $r['id'],
				'parentId'  => $r['parent_id'] === null ? null : (int) $r['parent_id'],
				'level'     => (int) $r['level'],
				'title'     => (string) $r['title'],
				'projectId' => (int) $r['project_id'],
				];
			}

		if (!isset($all[$rootId]))
			{
			return [];
			}

		$ids = array_merge([$rootId], ProjectTree::beneath($all, $rootId));
		usort($ids, static fn (int $a, int $b): int => $all[$b]['level'] <=> $all[$a]['level'] ?: $b <=> $a);

		$this->remove($accountId, $ids);

		return array_map(static fn (int $id): array => $all[$id], $ids);
		}

	/**
	 * Every item in the given projects, bin included: what ProjectPurger
	 * removes before the projects themselves. Links from items elsewhere to
	 * these projects' Complete clicks are cleared too.
	 *
	 * @param list<int> $projectIds
	 * @return int items removed
	 */
	public function purgeInProjects(int $accountId, array $projectIds): int
		{
		if ($projectIds === [])
			{
			return 0;
			}

		[$in, $params] = self::inList($projectIds, 'p');

		$this->pdo->prepare(
			"UPDATE items SET completed_with_project_id = NULL WHERE account_id = :aid AND completed_with_project_id IN ({$in})"
		)->execute($params + ['aid' => $accountId]);

		$stmt = $this->pdo->prepare("SELECT id FROM items WHERE account_id = :aid AND project_id IN ({$in})");
		$stmt->execute($params + ['aid' => $accountId]);
		$ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

		return $this->remove($accountId, $ids);
		}

	/**
	 * Binned items whose days are up, in every account: only ones that were
	 * clicked (deleted_with_id = id) and are not inside another binned item
	 * or a binned project (those go with what is above them). Each
	 * account's own day count, as projects (projects.bin_days).
	 *
	 * @return list<array{accountId:int, id:int}>
	 */
	public function due(int $limit = self::PER_RUN): array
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

		foreach ($this->pdo->query(
			'SELECT i.account_id, i.id, i.deleted_at FROM items i'
			. ' LEFT JOIN items p ON p.id = i.parent_id'
			. ' JOIN projects pr ON pr.id = i.project_id'
			. ' WHERE i.deleted_with_id = i.id AND (p.id IS NULL OR p.deleted_at IS NULL) AND pr.deleted_at IS NULL'
			. ' ORDER BY i.deleted_at, i.id'
		)->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$aid  = (int) $r['account_id'];
			$keep = $days[$aid] ?? $default;

			if (strtotime((string) $r['deleted_at'] . ' UTC') > strtotime($now . ' UTC') - $keep * 86400)
				{
				continue;
				}

			$out[] = ['accountId' => $aid, 'id' => (int) $r['id']];

			if (count($out) >= $limit)
				{
				break;
				}
			}

		return $out;
		}

	/**
	 * Clears every link into or out of $ids, then deletes them, deepest
	 * level first.
	 *
	 * @param list<int> $ids
	 */
	private function remove(int $accountId, array $ids): int
		{
		if ($ids === [])
			{
			return 0;
			}

		[$in, $params] = self::inList($ids);
		$params['aid'] = $accountId;

		$this->pdo->prepare(
			"UPDATE items SET completed_with_id = NULL, deleted_with_id = NULL WHERE account_id = :aid AND id IN ({$in})"
		)->execute($params);

		$this->pdo->prepare(
			"UPDATE items SET completed_with_id = NULL WHERE account_id = :aid AND completed_with_id IN ({$in})"
		)->execute($params);

		$this->pdo->prepare(
			"UPDATE items SET deleted_with_id = NULL WHERE account_id = :aid AND deleted_with_id IN ({$in})"
		)->execute($params);

		$this->pdo->prepare("DELETE FROM item_assignees WHERE account_id = :aid AND item_id IN ({$in})")->execute($params);
		$this->modules->purgeForItems($accountId, $ids);
		$this->comments->files()->purgeOnThings($accountId, 'item_files', 'item_id', $ids);
		$this->comments->purgeOnThings($accountId, 'item_comments', 'item_id', $ids);

		$n = 0;

		for ($level = 4; $level >= 1; $level--)
			{
			$stmt = $this->pdo->prepare("DELETE FROM items WHERE account_id = :aid AND level = :lvl AND id IN ({$in})");
			$stmt->execute($params + ['lvl' => $level]);
			$n += $stmt->rowCount();
			}

		return $n;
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
