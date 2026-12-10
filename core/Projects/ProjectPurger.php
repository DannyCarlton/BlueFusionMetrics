<?php
declare(strict_types=1);

namespace Bfm\Core\Projects;

use Bfm\Core\Comments\CommentPurger;
use Bfm\Core\Items\ItemPurger;
use Bfm\Core\Modules\ModuleThingPurger;
use Bfm\Core\Settings\Settings;
use PDO;

/**
 * Removes projects in the bin for good (C1-BUILDPLAN.md section 7): the
 * cleanup job when a project's days are up, and "Delete for good"
 * (settings.manage, P-2 A) through ProjectService.
 *
 * NOT TENANT-SCOPED by class (P-4* pattern): the cleanup job works across
 * every account. Every query here names account_id itself, and nothing
 * here takes input from a page except through ProjectService, which has
 * checked the account and the permission first.
 *
 * Order matters: the parent key is RESTRICT, so a tree goes deepest first.
 * Before the deletes, links into the tree that would set another column
 * while the database is already deleting (status_id to the project's own
 * labels, completed_with_id from anywhere) are cleared, so no delete ever
 * has to change a row in the table it is deleting from.
 *
 * C2: each project's items go first (ItemPurger, deepest level first),
 * since items.project_id is RESTRICT. The ItemPurger is made here from the
 * same connection when not given, so the many places that build a
 * ProjectPurger did not all have to change.
 *
 * C3: before its items, each project's discussions (with their comments)
 * and the comments on its items go (CommentPurger), since comments,
 * discussions and the link tables are RESTRICT on what they point at.
 *
 * C4: first of all, each project's files of every kind and its folders
 * (FilePurger, through the CommentPurger's): files carry their project,
 * and comments, items and the project are RESTRICT targets of theirs.
 *
 * C5: last before the project row, its tag list (tags.project_id is
 * RESTRICT). Links on its things have gone with the things already
 * (CASCADE); any left go with their tag.
 *
 * M1 Part 10b step 20c: first of all, the comments and files on module rows
 * whose `project` column names the project (ModuleThingPurger): those rows
 * go with the project (ON DELETE CASCADE), and their comment and file links
 * would refuse it (RESTRICT). Rows pointing at its items through an `item`
 * column are handled by ItemPurger.
 *
 * Callers run purgeTree() inside a transaction and log what it returns.
 * Machinery: never on Deps.
 */
final class ProjectPurger
	{
	/** Trees removed per cleanup run, at most (the rest go next hour). */
	public const PER_RUN = 20;

	private readonly ItemPurger $items;

	private readonly CommentPurger $comments;

	private readonly ModuleThingPurger $modules;

	public function __construct(private readonly PDO $pdo, ?ItemPurger $items = null, ?CommentPurger $comments = null,
		?ModuleThingPurger $modules = null)
		{
		$this->comments = $comments ?? new CommentPurger($pdo);
		$this->modules  = $modules ?? new ModuleThingPurger($pdo, $this->comments);
		$this->items    = $items ?? new ItemPurger($pdo, $this->comments, $this->modules);
		}

	/**
	 * Removes $rootId and everything beneath it, deepest first.
	 *
	 * @return list<array{id:int, name:string, parentId:?int, items:int}> what was removed, deepest first, with how many items each took
	 */
	public function purgeTree(int $accountId, int $rootId): array
		{
		$tree = $this->tree($accountId);

		if (!isset($tree[$rootId]))
			{
			return [];
			}

		$ids = ProjectTree::deepestFirst($tree, $rootId);
		[$in, $params] = self::inList($ids);
		$params['aid'] = $accountId;

		$this->pdo->prepare(
			"UPDATE projects SET status_id = NULL, completed_with_id = NULL WHERE account_id = :aid AND id IN ({$in})"
		)->execute($params);

		$this->pdo->prepare(
			"UPDATE projects SET completed_with_id = NULL WHERE account_id = :aid AND completed_with_id IN ({$in})"
		)->execute($params);

		$delete  = $this->pdo->prepare('DELETE FROM projects WHERE account_id = :aid AND id = :id');
		$tags    = $this->pdo->prepare('DELETE FROM tags WHERE account_id = :aid AND project_id = :id');
		$removed = [];

		foreach ($ids as $id)
			{
			$this->modules->purgeForProjects($accountId, [$id]);
			$this->comments->files()->purgeInProjects($accountId, [$id]);
			$this->comments->purgeInProjects($accountId, [$id]);
			$items = $this->items->purgeInProjects($accountId, [$id]);
			$tags->execute(['aid' => $accountId, 'id' => $id]);
			$delete->execute(['aid' => $accountId, 'id' => $id]);

			if ($delete->rowCount() === 1)
				{
				$removed[] = ['id' => $id, 'name' => (string) $tree[$id]['name'], 'parentId' => $tree[$id]['parentId'], 'items' => $items];
				}
			}

		return $removed;
		}

	/**
	 * Projects whose days in the bin are up, in every account: only ones
	 * binned themselves (not those binned with a parent above them), each
	 * account's own day count (a bad stored value counts as the default).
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
		$trees   = [];

		foreach ($this->pdo->query(
			'SELECT account_id, id, deleted_at FROM projects WHERE deleted_at IS NOT NULL ORDER BY deleted_at, id'
		)->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$aid  = (int) $r['account_id'];
			$id   = (int) $r['id'];
			$keep = $days[$aid] ?? $default;

			if (strtotime((string) $r['deleted_at'] . ' UTC') > strtotime($now . ' UTC') - $keep * 86400)
				{
				continue;
				}

			$trees[$aid] ??= $this->tree($aid);
			$parent = $trees[$aid][$id]['parentId'] ?? null;

			if ($parent !== null && ProjectTree::firstWith($trees[$aid], $parent, 'deletedAt') !== null)
				{
				continue;     // goes with the project above it
				}

			$out[] = ['accountId' => $aid, 'id' => $id];

			if (count($out) >= $limit)
				{
				break;
				}
			}

		return $out;
		}

	/**
	 * The account's whole tree, as ProjectTree needs it.
	 *
	 * @return array<int, array{id:int, parentId:?int, name:string, deletedAt:?string}>
	 */
	private function tree(int $accountId): array
		{
		$stmt = $this->pdo->prepare('SELECT id, parent_id, name, deleted_at FROM projects WHERE account_id = :aid');
		$stmt->execute(['aid' => $accountId]);

		$out = [];

		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$out[(int) $r['id']] = [
				'id'        => (int) $r['id'],
				'parentId'  => $r['parent_id'] === null ? null : (int) $r['parent_id'],
				'name'      => (string) $r['name'],
				'deletedAt' => $r['deleted_at'] === null ? null : (string) $r['deleted_at'],
				];
			}

		return $out;
		}

	/**
	 * @param list<int> $ids
	 * @return array{0:string, 1:array<string,int>}
	 */
	private static function inList(array $ids): array
		{
		$marks  = [];
		$params = [];

		foreach (array_values($ids) as $n => $id)
			{
			$marks[]        = ":i{$n}";
			$params["i{$n}"] = (int) $id;
			}

		return [implode(',', $marks), $params];
		}
	}
