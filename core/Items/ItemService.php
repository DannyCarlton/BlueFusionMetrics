<?php
declare(strict_types=1);

namespace Bfm\Core\Items;

use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Comments\CommentThing;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Files\FileThing;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\ToolAccess;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Permissions\UserLinkStore;
use Bfm\Core\Projects\ProjectLevelStore;
use Bfm\Core\Projects\ProjectTree;
use Bfm\Core\Settings\Settings;
use Bfm\Core\Tags\TagService;
use Bfm\Core\Tags\TagThing;
use Bfm\Core\Text\Markdown;

/**
 * Items: adding, changing, assigning, completing, ordering, binning,
 * moving (C2-BUILDPLAN.md section 5). What pages get as Deps::items(); bin
 * tools build their own with ToolAccess (core/Cli/ToolContext.php).
 *
 * Every call: checked on the server. Items the person may not see answer
 * 404, never 403: the project unseen, the project seen without item.view,
 * or an item in the bin (except on the bin's own actions). A rule saying
 * no is ItemRefused, in plain words. Each change is one transaction with
 * its log row(s); "X, for Y" when acting for someone (ActivityLog does it).
 *
 * The rules of section 3:
 *   - "own" = you made it (created_by is the acted-for person, as projects).
 *   - item.own does not reach other people's work beneath yours: deleting
 *     or moving with item.own alone is refused if anything beneath was made
 *     by someone else.
 *   - item.done_assigned marks done and reopens only items assigned to
 *     you, and is refused if anything it would reach beneath is not also
 *     assigned to you.
 *   - item.any also marks any item done (section 3's table).
 *
 * Levels (Q1 A): an item's level is its distance from the project: the
 * parent's level + 1, or 1 at the top. Items are added only at levels the
 * project names. A move keeps the level and the depth of everything beneath.
 *
 * "No longer a member" (Q8 B) is never stored: an assignee who cannot see
 * the project's items now is flagged when a page is drawn.
 */
final class ItemService
	{
	public const TITLE_MAX = 250;

	/** "Add several" (plan section 10): at most this many lines at once. */
	public const SEVERAL_MAX = 200;

	/** @var array<int,string>|null user id => display name, per request */
	private ?array $people = null;

	public function __construct(
		private readonly Permissions|ToolAccess $guard,
		private readonly ItemStore $items,
		private readonly AssigneeStore $assignees,
		private readonly ProjectLevelStore $levels,
		private readonly UserAccessStore $access,
		private readonly PermissionEngine $engine,
		private readonly ItemPurger $purger,
		private readonly Settings $settings,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
		private readonly ?SessionContext $session,
		// "Due for me" sections for the people one is responsible for (B3
		// links, plan section 9). Without it, only one's own section.
		private readonly ?UserLinkStore $links = null,
		// C5 (section 5): tags move with the item. Without it, an item with
		// tags cannot change project (the database refuses).
		private readonly ?TagService $tags = null,
	)
		{
		}

	// ============================================================== reads

	/**
	 * Everything the project page's item list needs: the items in reading
	 * order (each followed by what is beneath it), with depth, due date in
	 * the viewer's zone, assignees (flagged when they can no longer see the
	 * items), counts on parents (Q11 B) and what the person may do.
	 *
	 * Per row also (C2 Part 2, for the page): path (the titles above it, for
	 * the flat "by due date" and filtered views), hasChildren, openBeneath
	 * (anything open beneath it, so a done parent with open work stays in
	 * view), mine (assigned to the person), first / last among its siblings,
	 * and can.reorder (item.any, or item.own with every sibling their own:
	 * the rule reorder() applies).
	 *
	 * @return array{levels:list<array{depth:int, name:string, plural:string}>, items:list<array<string,mixed>>}
	 */
	public function tree(int $projectId): array
		{
		$this->requireItems('item.view', $projectId);

		$all     = $this->items->forProject($projectId);
		$assign  = $this->assignees->forItems(array_keys($all));
		$zone    = $this->zone();
		$now     = time();
		$today   = ItemDates::today($zone, $now);
		$counts  = self::leafCounts($all);
		$kids    = ProjectTree::children($all);
		$subject = $this->subjectId();
		$tool    = $this->guard instanceof ToolAccess;
		$canAny  = $this->can('item.any', $projectId);
		$canOwn  = $this->can('item.own', $projectId);
		$doneAny = $canAny || $this->can('item.done_any', $projectId);
		$doneMy  = $this->can('item.done_assigned', $projectId);
		$out     = [];
		$reorder = [];

		foreach ($kids as $parent => $ids)
			{
			$ok = $tool || $canAny;

			if (!$ok && $canOwn && $subject !== null)
				{
				$ok = true;

				foreach ($ids as $k)
					{
					if ($all[$k]['createdBy'] !== $subject)
						{
						$ok = false;
						break;
						}
					}
				}

			$reorder[$parent] = $ok;
			}

		$walk = function (int $parent, int $depth, array $trail) use (&$walk, &$out, $all, $assign, $zone, $now, $today, $counts, $kids, $projectId, $subject, $tool, $canAny, $canOwn, $doneAny, $doneMy, $reorder): void
			{
			$siblings = $kids[$parent] ?? [];
			$last     = count($siblings) - 1;

			foreach ($siblings as $n => $id)
				{
				$i        = $all[$id];
				$people   = $this->assigneeList($assign[$id] ?? [], $projectId);
				$assigned = $subject !== null && in_array($subject, array_column($people, 'id'), true);
				$due      = ItemDates::view($i['dueOn'], $i['dueAt'], $zone, $now);

				$out[] = [
					'id'          => $id,
					'parentId'    => $i['parentId'],
					'level'       => $i['level'],
					'depth'       => $depth,
					'title'       => $i['title'],
					'path'        => $trail,
					'priority'    => $i['priority'],
					'startOn'     => $i['startOn'],
					'due'         => $due,
					'when'        => $due === null ? null : ItemDates::when($due, $today),
					'done'        => $i['completedAt'] !== null,
					'assignees'   => $people,
					'mine'        => $assigned,
					'lost'        => in_array(true, array_column($people, 'lost'), true),
					'count'       => $counts[$id] ?? null,
					'hasChildren' => isset($kids[$id]),
					'openBeneath' => false,
					'first'       => $n === 0,
					'last'        => $n === $last,
					'can'         => [
						'change'  => $tool || $canAny || ($canOwn && $i['createdBy'] !== null && $i['createdBy'] === $subject),
						'done'    => $tool || $doneAny || ($doneMy && $assigned),
						'reorder' => $reorder[$parent] ?? false,
						],
					];

				$walk($id, $depth + 1, array_merge($trail, [$i['title']]));
				}
			};

		$walk(0, 0, []);

		// Reading order puts each item before everything beneath it, so one
		// pass from the end carries "something open beneath" upward.
		$open = [];

		for ($n = count($out) - 1; $n >= 0; $n--)
			{
			$id                      = $out[$n]['id'];
			$out[$n]['openBeneath'] = $open[$id] ?? false;

			if ($out[$n]['parentId'] !== null && (!$out[$n]['done'] || $out[$n]['openBeneath']))
				{
				$open[$out[$n]['parentId']] = true;
				}
			}

		return ['levels' => $this->levels->forProject($projectId), 'items' => $out];
		}

	/**
	 * What the person may do with a project's items, for showing controls
	 * (a courtesy: every change checks again). Never throws: view false
	 * means the page shows no items.
	 *
	 * names / plurals: the project's level names, level => name (level 1
	 * is the top), for headings such as "Add a Lesson". zone: the time
	 * zone due times are typed and shown in (section 6).
	 *
	 * @return array{view:bool, add:bool, any:bool, purge:bool, workable:bool, levels:int, names:array<int,string>, plurals:array<int,string>, zone:string}
	 */
	public function abilities(int $projectId): array
		{
		$tree     = $this->engine->projects();
		$tool     = $this->guard instanceof ToolAccess;
		$exists   = isset($tree[$projectId]);
		$view     = $exists && ($tool || ($this->guard->can('project.view', $projectId) && $this->guard->can('item.view', $projectId)));
		$workable = $exists
			&& ProjectTree::firstWith($tree, $projectId, 'archivedAt') === null
			&& ProjectTree::firstWith($tree, $projectId, 'deletedAt') === null;
		$levels   = $exists ? $this->levels->forProject($projectId) : [];
		$named    = count($levels);

		return [
			'view'     => $view,
			'add'      => $view && $workable && $named > 0 && ($this->can('item.own', $projectId) || $this->can('item.any', $projectId)),
			'any'      => $view && $this->can('item.any', $projectId),
			'purge'    => $view && ($tool || $this->guard->can('settings.manage')),
			'workable' => $workable,
			'levels'   => $named,
			'names'    => array_map('strval', array_column($levels, 'name', 'depth')),
			'plurals'  => array_map('strval', array_column($levels, 'plural', 'depth')),
			'zone'     => $this->zone()->getName(),
			];
		}

	/**
	 * Who may be assigned in this project now: active people who can see
	 * its items (stated item, plan section 5), by name.
	 *
	 * @return list<array{id:int, name:string}>
	 */
	public function assignable(int $projectId): array
		{
		$this->requireItems('item.view', $projectId);

		$out      = [];
		$everyone = $this->access->everyone();

		// E2 Part 5 (12-07): one load for everyone, not three queries a person.
		$this->engine->prime(array_map(static fn (array $p): int => (int) $p['id'], array_filter($everyone, static fn (array $p): bool => $p['active'])));

		foreach ($everyone as $person)
			{
			if ($person['active'] && $this->engine->allows($person['id'], 'item.view', $projectId))
				{
				$out[] = ['id' => (int) $person['id'], 'name' => (string) $person['name']];
				}
			}

		usort($out, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']) ?: $a['id'] <=> $b['id']);

		return $out;
		}

	/**
	 * The project an item the person may see is in (404 otherwise): for
	 * pages whose address names the project, to check it matches. With
	 * $binned, the item must be in the bin instead (restore, purge).
	 */
	public function projectOf(int $itemId, bool $binned = false): int
		{
		if (!$binned)
			{
			return (int) $this->loadSeen($itemId)['projectId'];
			}

		$i = $this->items->find($itemId);

		if ($i === null || $i['deletedAt'] === null)
			{
			throw new NotFound();
			}

		$this->requireItems('item.view', $i['projectId']);

		return (int) $i['projectId'];
		}

	/**
	 * A binned item for the "delete for good" page: 404 unless it is in the
	 * bin and the person may see the project's items.
	 *
	 * @return array{id:int, projectId:int, title:string, clicked:bool, deletedAt:string, removedOn:string, count:int}
	 */
	public function binnedItem(int $itemId): array
		{
		$projectId = $this->projectOf($itemId, true);
		$i         = $this->items->find($itemId) ?? throw new NotFound();
		$days      = $this->settings->int('projects.bin_days');
		$with      = array_filter($this->items->forProject($projectId, true), static fn (array $x): bool => $x['deletedWithId'] === $itemId);

		return [
			'id'        => $itemId,
			'projectId' => $projectId,
			'title'     => (string) $i['title'],
			'clicked'   => $i['deletedWithId'] === $itemId,
			'deletedAt' => (string) $i['deletedAt'],
			'removedOn' => (new \DateTimeImmutable((string) $i['deletedAt']))->modify("+{$days} days")->format('Y-m-d'),
			'count'     => count($with),
			];
		}

	/**
	 * Done / total over items with nothing beneath them (Q11 B), for the
	 * project tree: one query for every project given where the person may
	 * see items. Others are left out, as are projects with no items.
	 *
	 * @param list<int> $projectIds
	 * @return array<int, array{done:int, total:int}>
	 */
	public function projectCounts(array $projectIds): array
		{
		$ids = array_values(array_filter($projectIds, fn (int $p): bool => $this->can('item.view', $p)));

		return $this->items->leafCountsByProject($ids);
		}

	/**
	 * The numbers beside a project's title (LOOK Part 5, LOOK-Q8 A): its own
	 * open items overdue, and due today or in the seven days after; done and
	 * total over its items with nothing beneath them, as on the Projects page.
	 * Null when the person may not see its items. Archived, nothing is due.
	 * Two queries, however large the project.
	 *
	 * @return array{overdue:int, week:int, done:int, total:int}|null
	 */
	public function titleNumbers(int $projectId): ?array
		{
		$tree = $this->engine->projects();

		if (!isset($tree[$projectId]) || !$this->can('item.view', $projectId))
			{
			return null;
			}

		$out = ['overdue' => 0, 'week' => 0] + ($this->items->leafCountsByProject([$projectId])[$projectId] ?? ['done' => 0, 'total' => 0]);

		if (ProjectTree::firstWith($tree, $projectId, 'archivedAt') !== null || ProjectTree::firstWith($tree, $projectId, 'deletedAt') !== null)
			{
			return $out;
			}

		$zone   = $this->zone();
		$now    = time();
		$today  = ItemDates::today($zone, $now);
		$last   = ItemDates::weekEnd($today);
		$before = (new \DateTimeImmutable($last, $zone))->modify('+1 day')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');

		foreach ($this->items->openDueBy($projectId, $last, $before) as $r)
			{
			$due = ItemDates::view($r['dueOn'], $r['dueAt'], $zone, $now);

			if ($due !== null)
				{
				$out[ItemDates::when($due, $today) === 'overdue' ? 'overdue' : 'week'] += $r['n'];
				}
			}

		return $out;
		}

	/**
	 * The person's next item due, for the foot of the side menu (LOOK Part
	 * 6a): the first of "Due for you" (dueForMe()) that is not overdue, or
	 * null. While acting for someone, that person's. Two small queries, on every
	 * page of that arrangement.
	 *
	 * @return array{id:int, projectId:int, title:string, projectName:string, due:array{day:string, time:?string, moment:int, overdue:bool}, today:string}|null
	 */
	public function nextDue(): ?array
		{
		$me = $this->subjectId();

		if ($me === null)
			{
			return null;
			}

		$zone  = $this->zone();
		$now   = time();
		$today = ItemDates::today($zone, $now);
		$best  = null;

		foreach ($this->items->nextAssignedTo($me, $this->dueProjectIds(), $today, gmdate('Y-m-d H:i:s', $now)) as $i)
			{
			$due = ItemDates::view($i['dueOn'], $i['dueAt'], $zone, $now);

			if ($due !== null && !$due['overdue']
				&& ($best === null || [$due['moment'], $i['priority']] < [$best['due']['moment'], $best['priority']]))
				{
				$best = ['id' => $i['id'], 'projectId' => $i['projectId'], 'title' => $i['title'], 'priority' => $i['priority'], 'due' => $due];
				}
			}

		if ($best === null)
			{
			return null;
			}

		unset($best['priority']);

		return $best + ['projectName' => (string) ($this->engine->projects()[$best['projectId']]['name'] ?? ''), 'today' => $today];
		}

	/**
	 * Items in each project's bin (the ones clicked), for the site bin's
	 * line per project (plan section 7): projects where the person may see
	 * items and add or change them. The project's own bin page shows exactly
	 * which ones they may restore.
	 *
	 * @param list<int> $projectIds
	 * @return array<int,int> project id => count; projects with none left out
	 */
	public function binCounts(array $projectIds): array
		{
		$ids = array_values(array_filter(
			$projectIds,
			fn (int $p): bool => $this->can('item.view', $p) && ($this->can('item.own', $p) || $this->can('item.any', $p)),
		));

		return $this->items->binnedCounts($ids);
		}

	/**
	 * "Due for me" on the home page (plan section 9; Q12 B, P-4 A).
	 *
	 * The person's own section: open items assigned to them, in projects
	 * where they may see items, outside the bin and not archived, with a due
	 * date, and started (a start day after today is left out). Grouped in
	 * their zone: Overdue, Today, Next 7 days (the seven days after today),
	 * Later. Then one section per person they are responsible for (B3
	 * link), showing that person's items only in projects both of them may
	 * see items in. While acting for someone it is that person's page.
	 *
	 * One query per person shown. Null for a tool (no person).
	 *
	 * @return array{zone:string, today:string, sections:list<array{id:int, name:string, self:bool, count:int, groups:list<array{key:string, label:string, items:list<array{id:int, projectId:int, title:string, projectPath:string, priority:int, due:array{day:string, time:?string, moment:int, overdue:bool}}>}>}>}|null
	 */
	public function dueForMe(): ?array
		{
		$me = $this->subjectId();

		if ($me === null)
			{
			return null;
			}

		$zone  = $this->zone();
		$now   = time();
		$today = ItemDates::today($zone, $now);
		$tree  = $this->engine->projects();
		$set   = array_flip($this->visibleProjectIds());
		$mine  = $this->dueProjectIds();

		$sections = [$this->dueSection($me, true, $mine, $tree, $set, $zone, $today, $now)];

		$for = $this->links?->responsibleFor($me) ?? [];

		// E2 Part 5 (12-07): a parent of many children: one load, not three queries a child.
		$this->engine->prime(array_map('intval', $for));

		foreach ($for as $uid)
			{
			$facts = $this->engine->facts($uid);

			if ($facts === null || !$facts['active'])
				{
				continue;
				}

			$both       = array_values(array_filter($mine, fn (int $p): bool => $this->engine->allows($uid, 'item.view', $p)));
			$sections[] = $this->dueSection($uid, false, $both, $tree, $set, $zone, $today, $now);
			}

		return ['zone' => $zone->getName(), 'today' => $today, 'sections' => $sections];
		}

	/**
	 * Everything the item page shows. 404 for an item the person may not
	 * see, or one in the bin.
	 *
	 * @return array<string,mixed>
	 */
	public function show(int $itemId): array
		{
		$i = $this->loadSeen($itemId);

		$all    = $this->items->forProject($i['projectId']);
		$zone   = $this->zone();
		$levels = $this->levels->forProject($i['projectId']);
		$names  = array_column($levels, 'name', 'depth');
		$path   = [];

		foreach (array_reverse(ProjectTree::upward($all, $itemId)) as $up)
			{
			if ($up !== $itemId)
				{
				$path[] = ['id' => $up, 'title' => $all[$up]['title'], 'level' => $names[$all[$up]['level']] ?? ''];
				}
			}

		$people = [];

		foreach ($this->assignees->forItems([$itemId])[$itemId] ?? [] as $a)
			{
			$people[] = [
				'id'         => $a['userId'],
				'name'       => $this->personName($a['userId']),
				'lost'       => !$this->engine->allows($a['userId'], 'item.view', $i['projectId']),
				'assignedBy' => $this->personName($a['assignedBy']),
				'assignedAt' => $a['assignedAt'],
				];
			}

		$dueDay = ItemDates::dueDay($i['dueOn'], $i['dueAt'], $zone);
		$view   = ItemDates::view($i['dueOn'], $i['dueAt'], $zone, time());

		return $i + [
			'notesHtml'       => Markdown::toHtml((string) ($i['notes'] ?? '')),
			'levelName'       => $names[$i['level']] ?? '',
			'childLevelName'  => $names[$i['level'] + 1] ?? null,
			'path'            => $path,
			'assignees'       => $people,
			'createdByName'   => $this->personName($i['createdBy']),
			'completedByName' => $this->personName($i['completedBy']),
			'due'             => $view,
			'form'            => ['due_on' => $dueDay ?? '', 'due_time' => $view['time'] ?? ''],
			'zone'            => $zone->getName(),
			'can'             => [
				'change' => $this->mayChange($i),
				'done'   => $this->guard instanceof ToolAccess
					|| $this->can('item.any', $i['projectId']) || $this->can('item.done_any', $i['projectId'])
					|| ($this->can('item.done_assigned', $i['projectId']) && in_array($this->subjectId(), array_column($people, 'id'), true)),
				'add'    => isset($names[$i['level'] + 1]) && ($this->can('item.own', $i['projectId']) || $this->can('item.any', $i['projectId'])),
				],
			];
		}

	/**
	 * The item as a commentable thing (C3 section 5), for CommentKinds
	 * ('item'). 404 for an item the person may not see, or one in the bin
	 * (its comments are hidden with it). Closing its comments (Q9 B) is for
	 * whoever may change the item; an archived project locks them (rule 9).
	 */
	public function commentThing(int $itemId): CommentThing
		{
		$i = $this->loadSeen($itemId);

		return new CommentThing(
			kind:         'item', // word: a key
			id:           $i['id'],
			projectId:    $i['projectId'],
			title:        $i['title'],
			closedAt:     $i['commentsClosedAt'],
			mayClose:     $this->mayChange($i),
			lockedReason: $this->archivedReason($i['projectId'], 'comment here'), // word: "comment" the verb
			);
		}

	/**
	 * The item as a thing files hang on (C4 section 5), for FileKinds
	 * ('item'). 404 for an item the person may not see, or one in the bin
	 * (its files are hidden with it). An archived project locks its files
	 * (rule 9). Anyone who sees the item may upload to it with "Upload
	 * files" (stated: Anna hands in work on an item she did not make);
	 * FileService checks that.
	 */
	public function fileThing(int $itemId): FileThing
		{
		$i = $this->loadSeen($itemId);

		return new FileThing(
			kind:         'item', // word: a key
			id:           $i['id'],
			projectId:    $i['projectId'],
			title:        $i['title'],
			lockedReason: $this->archivedReason($i['projectId'], 'change its ' . bfm_label('file', true, true)),
			);
		}

	/**
	 * The item as a thing that carries tags (C5 section 4), for TagKinds
	 * ('item'). 404 for an item the person may not see, or one in the bin
	 * (its tags are hidden with it). An archived project locks its tags
	 * (rule 9). Who may tag is TagService's (tag.manage, Q3 A).
	 */
	public function tagThing(int $itemId): TagThing
		{
		$i = $this->loadSeen($itemId);

		return new TagThing(
			kind:         'item', // word: a key
			id:           $i['id'],
			projectId:    $i['projectId'],
			title:        $i['title'],
			lockedReason: $this->archivedReason($i['projectId'], 'change its tags'),
			);
		}

	/**
	 * The items a Complete, Reopen or Delete click on $itemId would reach,
	 * for the page shown before it (Q5 A).
	 *
	 * @return list<array{id:int, title:string, level:int}>
	 */
	public function affected(int $itemId, string $action): array
		{
		$i   = $this->loadSeen($itemId);
		$all = $this->items->forProject($i['projectId']);

		$ids = match ($action)
			{
			'complete' => $this->completeTargets($all, $itemId),
			'reopen'   => $this->reopenTargets($all, $itemId),
			'delete'   => array_merge([$itemId], ProjectTree::beneath($all, $itemId)),
			default    => throw new \LogicException("No action \"{$action}\"."),
			};

		return array_map(static fn (int $id): array => ['id' => $id, 'title' => $all[$id]['title'], 'level' => $all[$id]['level']], $ids);
		}

	/**
	 * The project's bin (plan section 7): the binned items that were
	 * clicked, with the day each is removed for good, those the person could
	 * restore only.
	 *
	 * @return list<array{id:int, title:string, level:int, deletedAt:string, deletedByName:?string, removedOn:string, count:int}>
	 */
	public function binList(int $projectId): array
		{
		$this->requireItems('item.view', $projectId);

		$days = $this->settings->int('projects.bin_days');
		$all  = $this->items->forProject($projectId, true);
		$out  = [];

		foreach ($this->items->binned($projectId) as $b)
			{
			$with = array_values(array_filter($all, static fn (array $x): bool => $x['deletedWithId'] === $b['id']));

			if (!$this->mayRestoreSet($b, $with))
				{
				continue;
				}

			$out[] = [
				'id'            => $b['id'],
				'title'         => $b['title'],
				'level'         => $b['level'],
				'deletedAt'     => (string) $b['deletedAt'],
				'deletedByName' => $this->personName($b['deletedBy']),
				'removedOn'     => (new \DateTimeImmutable((string) $b['deletedAt']))->modify("+{$days} days")->format('Y-m-d'),
				'count'         => count($with),
				];
			}

		return $out;
		}

	/**
	 * Where an item may go (step 10's picker): every place one level above
	 * it (or the top of a project, for level 1) in projects where the person
	 * may move it, except inside itself. Its current place is marked.
	 *
	 * @return list<array{projectId:int, projectName:string, parentId:?int, title:string, current:bool}>
	 */
	public function moveTargets(int $itemId): array
		{
		$i       = $this->loadSeen($itemId);
		$all     = $this->items->forProject($i['projectId']);
		$subtree = array_merge([$itemId], ProjectTree::beneath($all, $itemId));
		$deepest = max(array_map(static fn (int $id): int => $all[$id]['level'], $subtree));
		$tree    = $this->engine->projects();
		$seen    = $this->visibleProjectIds();
		$set     = array_flip($seen);
		$out     = [];

		foreach ($seen as $pid)
			{
			if (ProjectTree::firstWith($tree, $pid, 'archivedAt') !== null || ProjectTree::firstWith($tree, $pid, 'deletedAt') !== null)
				{
				continue;
				}

			if ($pid === $i['projectId'] ? !$this->mayChange($i) : !($this->can('item.any', $pid) && $this->can('item.any', $i['projectId'])))
				{
				continue;
				}

			if (count($this->levels->forProject($pid)) < $deepest || !$this->can('item.view', $pid))
				{
				continue;
				}

			$name = self::pathAmong($tree, $pid, $set);

			if ($i['level'] === 1)
				{
				$out[] = ['projectId' => $pid, 'projectName' => $name, 'parentId' => null, 'title' => '(top of the ' . bfm_label('project', false, true) . ')', 'current' => $pid === $i['projectId']];
				continue;
				}

			$there = $pid === $i['projectId'] ? $all : $this->items->forProject($pid);

			foreach ($there as $p)
				{
				if ($p['level'] === $i['level'] - 1 && !in_array($p['id'], $subtree, true))
					{
					$out[] = ['projectId' => $pid, 'projectName' => $name, 'parentId' => $p['id'], 'title' => $p['title'], 'current' => $p['id'] === $i['parentId']];
					}
				}
			}

		return $out;
		}

	// ============================================================ changes

	/**
	 * Adds an item at the top of a project ($parentId null) or beneath an
	 * item. $input: title, notes, start_on, due_on, due_time, priority.
	 * With several assignees and $oneEach, one item per person (Q3 D).
	 *
	 * @param array<string,mixed> $input
	 * @param list<int> $assigneeIds
	 * @return list<int> the ids made
	 */
	public function create(int $projectId, ?int $parentId, array $input, array $assigneeIds = [], bool $oneEach = false): array
		{
		$this->requireItems('item.view', $projectId);
		$this->mustBeWorkable($projectId, 'add ' . bfm_label('item', true, true) . ' to');
		$this->requireAny(['item.own', 'item.any'], $projectId);

		$level  = $this->levelFor($projectId, $parentId);
		$fields = $this->fields($input, true, null);
		$people = $this->checkAssignees($projectId, $assigneeIds);
		$title  = (string) $fields['title'];
		unset($fields['title']);

		$batches = ($oneEach && count($people) > 1) ? array_map(static fn (int $u): array => [$u], $people) : [$people];

		return $this->change(function () use ($projectId, $parentId, $level, $title, $fields, $batches): array
			{
			$made = [];

			foreach ($batches as $who)
				{
				$id = $this->items->create($projectId, $parentId, $level, $title, $this->subjectId(), $fields);
				$this->assignees->set($id, $who, $this->subjectId());
				$made[] = $id;

				// assignee_ids (C6): the log keeps names for display; the notify
				// job tells people by number.
				$details = ['title' => $title, 'level' => $level, 'parent' => $parentId, 'assignees' => $this->namesOf($who), 'assignee_ids' => array_values($who)];

				if (count($batches) > 1)
					{
					$details['one_each'] = count($batches);
					}

				$this->log()->record('item.created', 'item', $id, $projectId, $details, $title);
				}

			return $made;
			});
		}

	/**
	 * "Add several" (plan section 10; Q13 B): one item per line, beneath
	 * $parentId (the project's top when null). A line indented one step
	 * further than the line above (a tab, or two spaces) becomes its child;
	 * blank lines are ignored. Titles only: dates and assignees are set
	 * afterwards.
	 *
	 * Every line comes back for the preview with its level, or what is wrong
	 * with it (Q1 A: deeper than the levels the project names, or two steps
	 * at once). Nothing is saved unless $save and no line is wrong; then
	 * every item is made in one transaction, with one log row listing them.
	 *
	 * @return array{rows:list<array{line:int, depth:int, level:int, levelName:string, title:string, error:?string}>, errors:int, made:list<int>}
	 */
	public function addSeveral(int $projectId, ?int $parentId, string $text, bool $save): array
		{
		$this->requireItems('item.view', $projectId);
		$this->mustBeWorkable($projectId, 'add ' . bfm_label('item', true, true) . ' to');
		$this->requireAny(['item.own', 'item.any'], $projectId);

		$base   = $this->levelFor($projectId, $parentId);
		$levels = $this->levels->forProject($projectId);
		$names  = array_column($levels, 'name', 'depth');
		$rows   = self::parseSeveral($text, $base, count($levels));
		$errors = 0;

		foreach ($rows as $n => $r)
			{
			$rows[$n]['levelName'] = (string) ($names[$r['level']] ?? '');
			$errors += $r['error'] === null ? 0 : 1;
			}

		if (!$save || $errors > 0)
			{
			return ['rows' => $rows, 'errors' => $errors, 'made' => []];
			}

		$parentTitle = $parentId === null ? null : ($this->items->find($parentId)['title'] ?? null);

		$made = $this->change(function () use ($projectId, $parentId, $parentTitle, $rows): array
			{
			$made  = [];
			$stack = [];

			foreach ($rows as $r)
				{
				// The parent of a line one step in is the latest line one step
				// out: lines are read in order, so that is the one above it.
				$parent = $r['depth'] === 0 ? $parentId : $stack[$r['depth'] - 1];
				$id     = $this->items->create($projectId, $parent, $r['level'], $r['title'], $this->subjectId());

				$stack[$r['depth']] = $id;
				$made[]             = $id;
				}

			// item_ids (C6): who added them follows each one. At most
			// SEVERAL_MAX (200) numbers.
			$this->log()->record('item.added_several', 'item', $parentId, $projectId, [
				'parent'   => $parentTitle,
				'count'    => count($made),
				'items'    => array_slice(array_column($rows, 'title'), 0, 50),
				'item_ids' => $made,
				], $parentTitle);

			return $made;
			});

		return ['rows' => $rows, 'errors' => 0, 'made' => $made];
		}

	/**
	 * Reads "Add several" text (plan section 10). Pure, so the self-test can
	 * try it directly. $baseLevel is the level an unindented line gets;
	 * $named how many levels the project names.
	 *
	 * Indent steps: each tab is one, every two spaces are one (a single
	 * leftover space counts for nothing). A wrong line is marked, not
	 * refused, so the preview can show every problem at once; text with no
	 * lines, too many lines, or bytes that are not UTF-8 is refused.
	 *
	 * @return list<array{line:int, depth:int, level:int, title:string, error:?string}>
	 */
	public static function parseSeveral(string $text, int $baseLevel, int $named): array
		{
		if (strlen($text) > self::SEVERAL_MAX * (self::TITLE_MAX + 20) * 4)
			{
			throw new ItemRefused('That is too long to add at once.', ['text' => 'At most ' . self::SEVERAL_MAX . ' lines of up to ' . self::TITLE_MAX . ' characters.']);
			}

		if (!mb_check_encoding($text, 'UTF-8'))
			{
			throw new ItemRefused('The text could not be read.', ['text' => 'The text has characters that could not be read.']);
			}

		$rows = [];
		$prev = null;

		foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $n => $raw)
			{
			if (trim($raw) === '')
				{
				continue;
				}

			$lead  = preg_match('/\A[ \t]*/', $raw, $m) === 1 ? $m[0] : '';
			$steps = substr_count($lead, "\t") + intdiv(substr_count($lead, ' '), 2);
			$title = trim(preg_replace('/\s+/u', ' ', $raw) ?? '');
			$level = $baseLevel + $steps;
			$error = null;

			if ($prev === null && $steps > 0)
				{
				$error = 'The first line is indented. Start it at the left edge.';
				}
			elseif ($prev !== null && $steps > $prev + 1)
				{
				$error = 'Indented two steps at once. A line can go only one step further in than the line above it.';
				}
			elseif ($level > $named)
				{
				$error = 'Too deep: this ' . bfm_label('project', false, true) . " names {$named} " . ($named === 1 ? 'level' : 'levels') . '.';
				}
			elseif (mb_strlen($title, 'UTF-8') > self::TITLE_MAX)
				{
				$error = 'Longer than ' . self::TITLE_MAX . ' characters.';
				}

			$rows[] = ['line' => $n + 1, 'depth' => $steps, 'level' => $level, 'title' => $title, 'error' => $error];
			$prev   = $steps;
			}

		if ($rows === [])
			{
			throw new ItemRefused('Type at least one line.', ['text' => 'Type at least one line.']);
			}

		if (count($rows) > self::SEVERAL_MAX)
			{
			$n = count($rows);
			throw new ItemRefused("At most " . self::SEVERAL_MAX . " lines at once; this has {$n}.", ['text' => 'At most ' . self::SEVERAL_MAX . " lines at once; this has {$n}."]);
			}

		return $rows;
		}

	/**
	 * Changes details. Only what $input holds changes.
	 *
	 * @param array<string,mixed> $input
	 * @return bool false when nothing changed
	 */
	public function update(int $itemId, array $input): bool
		{
		$i = $this->loadSeen($itemId);
		$this->mustBeWorkable($i['projectId'], 'change ' . bfm_label('item', true, true) . ' in');
		$this->requireChange($i);

		$fields  = $this->fields($input, false, $i);
		$changed = [];
		$diff    = [];
		$map     = ['title' => 'title', 'notes' => 'notes', 'start_on' => 'startOn', 'due_on' => 'dueOn', 'due_at' => 'dueAt', 'priority' => 'priority'];

		foreach ($fields as $k => $v)
			{
			$old = $i[$map[$k]];

			if ($old === $v)
				{
				continue;
				}

			$changed[$k] = $v;
			$diff[$k]    = $k === 'notes'
				? ['changed' => true, 'from_length' => mb_strlen((string) $old, 'UTF-8'), 'to_length' => mb_strlen((string) $v, 'UTF-8')]
				: ['from' => $old, 'to' => $v];
			}

		if ($changed === [])
			{
			return false;
			}

		return $this->change(function () use ($i, $changed, $diff): bool
			{
			$this->items->update($i['id'], $changed);
			$this->log()->record('item.updated', 'item', $i['id'], $i['projectId'], $diff, (string) ($changed['title'] ?? $i['title']));

			return true;
			});
		}

	/**
	 * Makes the item's assignees exactly $userIds. Each new one must be
	 * able to see the project's items now; those kept are kept even if
	 * they no longer can (Q8 B).
	 *
	 * @param list<int> $userIds
	 * @return array{added:list<int>, removed:list<int>}
	 */
	public function assign(int $itemId, array $userIds): array
		{
		$i = $this->loadSeen($itemId);
		$this->mustBeWorkable($i['projectId'], 'change ' . bfm_label('item', true, true) . ' in');
		$this->requireChange($i);

		$current = $this->assignees->userIds($itemId);
		$want    = array_values(array_unique(array_map('intval', $userIds)));
		$this->checkAssignees($i['projectId'], array_values(array_diff($want, $current)));

		if (array_diff($want, $current) === [] && array_diff($current, $want) === [])
			{
			return ['added' => [], 'removed' => []];
			}

		return $this->change(function () use ($i, $want): array
			{
			$set = $this->assignees->set($i['id'], $want, $this->subjectId());
			// added_ids, removed_ids (C6): the notify job tells people by
			// number; the names stay for display.
			$this->log()->record('item.assigned', 'item', $i['id'], $i['projectId'], [
				'title'       => $i['title'],
				'added'       => $this->namesOf($set['added']),
				'removed'     => $this->namesOf($set['removed']),
				'added_ids'   => array_values(array_map('intval', $set['added'])),
				'removed_ids' => array_values(array_map('intval', $set['removed'])),
				], $i['title']);

			return $set;
			});
		}

	/**
	 * Marks the item done, with every open item beneath it (Q5 A). A parent
	 * never completes itself when its children are all done.
	 */
	public function complete(int $itemId): int
		{
		$i = $this->loadSeen($itemId);
		$this->mustBeWorkable($i['projectId'], 'mark ' . bfm_label('item', true, true) . ' done in');

		if ($i['completedAt'] !== null)
			{
			throw new ItemRefused('This is already done.');
			}

		$all = $this->items->forProject($i['projectId']);
		$ids = $this->completeTargets($all, $itemId);
		$this->requireDone($i, $ids);

		return $this->change(function () use ($i, $ids, $all): int
			{
			$n = $this->items->complete($ids, $this->subjectId(), $i['id']);
			$this->log()->record('item.completed', 'item', $i['id'], $i['projectId'], [
				'title'    => $i['title'],
				'followed' => self::titles($all, array_values(array_diff($ids, [$i['id']]))),
				], $i['title']);

			return $n;
			});
		}

	/**
	 * Reopens the item and exactly what the same click marked done beneath
	 * it. An item done on its own stays done.
	 */
	public function reopen(int $itemId): int
		{
		$i = $this->loadSeen($itemId);
		$this->mustBeWorkable($i['projectId'], 'reopen ' . bfm_label('item', true, true) . ' in');

		if ($i['completedAt'] === null)
			{
			throw new ItemRefused('This is not marked done.');
			}

		$all = $this->items->forProject($i['projectId']);
		$ids = $this->reopenTargets($all, $itemId);
		$this->requireDone($i, $ids);

		return $this->change(function () use ($i, $ids, $all): int
			{
			$n = $this->items->reopen($ids);
			$this->log()->record('item.reopened', 'item', $i['id'], $i['projectId'], [
				'title'    => $i['title'],
				'followed' => self::titles($all, array_values(array_diff($ids, [$i['id']]))),
				], $i['title']);

			return $n;
			});
		}

	/**
	 * Puts one set of siblings in the order given (Q9: hand order). The
	 * list holds the siblings outside the bin, each once; finished ones the
	 * list on the page leaves out (hiddenWhenDone()) may be missing, and each
	 * stays under the one it was under (12-30: until then dragging was
	 * refused while one was hidden). An open one missing: refused, the page
	 * is out of date.
	 *
	 * @param list<int> $orderedIds
	 */
	public function reorder(int $projectId, ?int $parentId, array $orderedIds): void
		{
		$this->requireItems('item.view', $projectId);
		$this->mustBeWorkable($projectId, 'reorder ' . bfm_label('item', true, true) . ' in');

		$all      = $this->items->forProject($projectId);
		$siblings = array_values(array_filter($all, static fn (array $x): bool => $x['parentId'] === $parentId));
		$ids      = array_map('intval', $orderedIds);
		$have     = array_column($siblings, 'id');

		if ($parentId !== null && !isset($all[$parentId]))
			{
			throw new NotFound();
			}

		$missing = array_values(array_diff($have, $ids));

		if (array_diff($ids, $have) !== [] || count($ids) !== count(array_unique($ids)) || array_diff($missing, self::hiddenWhenDone($all)) !== [])
			{
			throw new ItemRefused('The list has changed since this page was loaded. Reload it and try again.');
			}

		if (!$this->guard instanceof ToolAccess && !$this->can('item.any', $projectId))
			{
			$this->requireAny(['item.own'], $projectId);

			foreach ($siblings as $s)
				{
				if ($s['createdBy'] === null || $s['createdBy'] !== $this->subjectId())
					{
					throw new ItemRefused('Some of these were added by others; ask someone who can change any ' . bfm_label('item', false, true) . ' to reorder them.');
					}
				}
			}

		$ids = self::withHidden($have, $ids);

		if ($ids === $have)
			{
			return;
			}

		$this->change(function () use ($projectId, $parentId, $ids, $all): void
			{
			$this->items->reorder($ids);
			$this->log()->record('item.reordered', 'item', $parentId, $projectId, [
				'parent' => $parentId === null ? null : $all[$parentId]['title'],
				'order'  => self::titles($all, $ids),
				]);
			});
		}

	/**
	 * Moves an item one place up ($direction < 0) or down among its
	 * siblings: the Up and Down buttons, which work without script. Same
	 * rules as reorder(). $doneShown: whether the list the button is in shows
	 * finished items too; without them it moves past the next one shown, not
	 * past one nobody sees.
	 */
	public function step(int $itemId, int $direction, bool $doneShown = true): void
		{
		$i        = $this->loadSeen($itemId);
		$all      = $this->items->forProject($i['projectId']);
		$hidden   = $doneShown ? [] : array_flip(self::hiddenWhenDone($all));
		$siblings = [];

		foreach ($all as $x)
			{
			if ($x['parentId'] === $i['parentId'] && ($x['id'] === $itemId || !isset($hidden[$x['id']])))
				{
				$siblings[] = $x['id'];
				}
			}

		$at = array_search($itemId, $siblings, true);
		$to = (int) $at + ($direction < 0 ? -1 : 1);

		if ($at === false || $to < 0 || $to >= count($siblings))
			{
			throw new ItemRefused($direction < 0 ? 'It is already first.' : 'It is already last.');
			}

		[$siblings[$at], $siblings[$to]] = [$siblings[$to], $siblings[$at]];

		$this->reorder($i['projectId'], $i['parentId'], $siblings);
		}

	/**
	 * The items a list without finished ones leaves out: done, with nothing
	 * open beneath (tree()'s openBeneath, the rule the page applies).
	 *
	 * @param array<int,array<string,mixed>> $all forProject()
	 * @return list<int>
	 */
	private static function hiddenWhenDone(array $all): array
		{
		$keep = [];

		foreach ($all as $x)
			{
			if ($x['completedAt'] !== null)
				{
				continue;
				}

			for ($id = $x['id']; $id !== null && !isset($keep[$id]); $id = $all[$id]['parentId'] ?? null)
				{
				$keep[$id] = true;
				}
			}

		return array_values(array_filter(array_column($all, 'id'), static fn (int $id): bool => !isset($keep[$id])));
		}

	/**
	 * The new order with the siblings it leaves out put back: each under the
	 * one it was under, and those that were first still first.
	 *
	 * @param list<int> $have the order now, all of them
	 * @param list<int> $ids  the new order of those shown
	 * @return list<int>
	 */
	private static function withHidden(array $have, array $ids): array
		{
		$shown = array_flip($ids);
		$under = [0 => []];
		$at    = 0;

		foreach ($have as $id)
			{
			if (isset($shown[$id]))
				{
				$at = $id;
				}
			else
				{
				$under[$at][] = $id;
				}
			}

		$out = $under[0];

		foreach ($ids as $id)
			{
			$out = array_merge($out, [$id], $under[$id] ?? []);
			}

		return $out;
		}

	/**
	 * Puts the item and everything beneath it in the bin (Q6 A), marked as
	 * this one click so restoring it brings back exactly that.
	 */
	public function delete(int $itemId): int
		{
		$i = $this->loadSeen($itemId);
		$this->mustBeWorkable($i['projectId'], 'delete ' . bfm_label('item', true, true) . ' in');
		$this->requireChange($i);

		$all = $this->items->forProject($i['projectId']);
		$ids = array_merge([$itemId], ProjectTree::beneath($all, $itemId));
		$this->mustOwnAll($i['projectId'], $all, $ids, 'delete');

		return $this->change(function () use ($i, $ids, $all): int
			{
			$n = $this->items->bin($ids, $this->subjectId(), $i['id']);
			$this->log()->record('item.deleted', 'item', $i['id'], $i['projectId'], [
				'title' => $i['title'],
				'with'  => self::titles($all, array_values(array_diff($ids, [$i['id']]))),
				], $i['title']);

			return $n;
			});
		}

	/**
	 * Takes an item out of the bin, with what went in with it. Only the item
	 * clicked can be restored (C1 P-3 A, applied to items).
	 */
	public function restore(int $itemId): int
		{
		$i = $this->items->find($itemId) ?? throw new NotFound();
		$this->requireItems('item.view', $i['projectId']);
		$this->mustBeWorkable($i['projectId'], 'restore ' . bfm_label('item', true, true) . ' in');

		if ($i['deletedAt'] === null)
			{
			throw new ItemRefused('This is not in the bin.');
			}

		$all = $this->items->forProject($i['projectId'], true);

		if ($i['deletedWithId'] !== $itemId)
			{
			$with = $all[$i['deletedWithId']]['title'] ?? 'another ' . bfm_label('item', false, true);
			throw new ItemRefused("This went into the bin with \"{$with}\". Restore that instead.");
			}

		if ($i['parentId'] !== null && ($all[$i['parentId']]['deletedAt'] ?? null) !== null)
			{
			throw new ItemRefused('It is inside "' . $all[$i['parentId']]['title'] . '", which is in the bin too. Restore that first.');
			}

		$with = array_values(array_filter($all, static fn (array $x): bool => $x['deletedWithId'] === $itemId));

		if (!$this->mayRestoreSet($i, $with))
			{
			throw $this->mayChange($i)
				? new ItemRefused('Some of what went into the bin with it was added by others; ask someone who can change any ' . bfm_label('item', false, true) . '.')
				: new Forbidden('You do not have permission to do that here.');
			}

		return $this->change(function () use ($i, $with): int
			{
			$n = $this->items->restore($i['id']);
			$this->log()->record('item.restored', 'item', $i['id'], $i['projectId'], [
				'title' => $i['title'],
				'with'  => array_values(array_diff(array_column($with, 'title'), [$i['title']])),
				], $i['title']);

			return $n;
			});
		}

	/**
	 * Removes a binned item for good, now, with everything beneath it
	 * (settings.manage; the title typed exactly, as projects). Only the item
	 * that was clicked into the bin. One log row per item removed.
	 */
	public function purgeNow(int $itemId, string $typedTitle): int
		{
		$i = $this->items->find($itemId) ?? throw new NotFound();
		$this->requireItems('item.view', $i['projectId']);

		if ($this->guard instanceof Permissions)
			{
			$this->guard->require('settings.manage');
			}

		if ($i['deletedAt'] === null)
			{
			throw new ItemRefused('Only ' . bfm_label('item', true, true) . ' in the bin can be deleted for good.');
			}

		if ($i['deletedWithId'] !== $itemId)
			{
			throw new ItemRefused('This went into the bin with another ' . bfm_label('item', false, true) . '. Delete that for good instead.');
			}

		if (trim($typedTitle) !== $i['title'])
			{
			throw new ItemRefused('Type the ' . bfm_label('item', false, true) . '\'s title exactly to confirm.', ['confirm_title' => 'The title does not match.']);
			}

		$accountId = $this->items->accountId();

		return $this->change(function () use ($itemId, $accountId): int
			{
			$removed = $this->purger->purgeTree($accountId, $itemId);

			foreach ($removed as $r)
				{
				$this->log()->record('item.purged', 'item', $r['id'], $r['projectId'], ['title' => $r['title'], 'parent' => $r['parentId'], 'how' => 'deleted for good'], $r['title']);
				}

			return count($removed);
			});
		}

	/**
	 * Who gains and who loses sight of the item if it moves (Q10 B): every
	 * active person's item.view on the old project and the new one. Within
	 * one project, nobody. Nothing is saved.
	 *
	 * @return array{gains:list<string>, losses:list<string>, from:string, to:string, fingerprint:string}
	 */
	public function moveReview(int $itemId, int $newProjectId, ?int $newParentId): array
		{
		$i = $this->loadSeen($itemId);
		$this->checkMove($i, $newProjectId, $newParentId);

		$gains  = [];
		$losses = [];

		if ($newProjectId !== $i['projectId'])
			{
			foreach ($this->access->everyone() as $person)
				{
				if (!$person['active'])
					{
					continue;
					}

				$was = $this->engine->allows($person['id'], 'item.view', $i['projectId']);
				$now = $this->engine->allows($person['id'], 'item.view', $newProjectId);

				if (!$was && $now)
					{
					$gains[] = $person['name'];
					}
				elseif ($was && !$now)
					{
					$losses[] = $person['name'];
					}
				}
			}

		// C5 (Q6 B): the tags on what moves, kept, made or dropped.
		$tags = null;

		if ($newProjectId !== $i['projectId'] && $this->tags !== null)
			{
			$tags = $this->tags->moveReview(['item' => $this->subtreeOf($i)], $i['projectId'], $newProjectId);
			}

		$review = [
			'gains'  => $gains,
			'losses' => $losses,
			'from'   => $this->placeName($i['projectId'], $i['parentId']),
			'to'     => $this->placeName($newProjectId, $newParentId),
			'tags'   => $tags,
			];

		$review['fingerprint'] = hash('sha256', json_encode([$itemId, $newProjectId, $newParentId, $gains, $losses, $tags], JSON_THROW_ON_ERROR));

		return $review;
		}

	/**
	 * Moves the item, with everything beneath it, to a place one level above
	 * its own (Q10 B, Q1 A). Saving re-checks inside the transaction; if who
	 * gains or loses sight of it changed since the review, it is refused.
	 */
	public function move(int $itemId, int $newProjectId, ?int $newParentId, ?string $fingerprint): void
		{
		$this->change(function () use ($itemId, $newProjectId, $newParentId, $fingerprint): void
			{
			$review = $this->moveReview($itemId, $newProjectId, $newParentId);

			if ($fingerprint === null || !hash_equals($review['fingerprint'], $fingerprint))
				{
				throw new ItemRefused('Who can see this ' . bfm_label('item', false, true) . ' has changed since the review. Check the review again.');
				}

			$i       = $this->items->find($itemId) ?? throw new NotFound();
			$subtree = $this->subtreeOf($i);
			$moveIt  = function () use ($itemId, $subtree, $newProjectId, $newParentId): void
				{
				$this->items->move($itemId, $subtree, $newProjectId, $newParentId);
				};

			// C5 (section 5): tags come off before the project changes and go
			// back on after, kept, made or dropped.
			$tags = null;

			if ($newProjectId !== $i['projectId'] && $this->tags !== null)
				{
				$tags = $this->tags->carry(['item' => $subtree], $i['projectId'], $newProjectId, $moveIt, 'item', $itemId);
				}
			else
				{
				$moveIt();
				}

			$this->items->ownCompletions($subtree);
			$this->log()->record('item.moved', 'item', $itemId, $newProjectId, [
				'title'        => $i['title'],
				'from'         => $review['from'],
				'to'           => $review['to'],
				'from_project' => $i['projectId'],
				'items'        => count($subtree),
				'gains'        => $review['gains'],
				'losses'       => $review['losses'],
				] + ($tags === null ? [] : ['tags' => $tags]), $i['title']);
			});
		}

	// ============================================================ helpers

	/**
	 * The item and everything beneath it outside the bin: what a move
	 * changes the project of (ItemStore::move).
	 *
	 * @param array<string,mixed> $i
	 * @return list<int>
	 */
	private function subtreeOf(array $i): array
		{
		return array_merge([(int) $i['id']], ProjectTree::beneath($this->items->forProject((int) $i['projectId']), (int) $i['id']));
		}

	/**
	 * The projects whose items may be "due" for the person: those they may
	 * see items in, not archived and not in the bin.
	 *
	 * @return list<int>
	 */
	private function dueProjectIds(): array
		{
		$tree = $this->engine->projects();

		return array_values(array_filter($this->visibleProjectIds(), fn (int $p): bool => ProjectTree::firstWith($tree, $p, 'archivedAt') === null
			&& ProjectTree::firstWith($tree, $p, 'deletedAt') === null
			&& $this->can('item.view', $p)));
		}

	/**
	 * One person's "due for me" section: their open assigned items in
	 * $projectIds, grouped and sorted in the viewer's zone (plan section 9).
	 * Project paths name only projects the viewer may see ($set).
	 *
	 * @param list<int> $projectIds
	 * @param array<int, array<string,mixed>> $tree
	 * @param array<int, int> $set projects the viewer may see
	 * @return array{id:int, name:string, self:bool, count:int, groups:list<array{key:string, label:string, items:list<array<string,mixed>>}>}
	 */
	private function dueSection(int $userId, bool $self, array $projectIds, array $tree, array $set, \DateTimeZone $zone, string $today, int $now): array
		{
		$groups = ['overdue' => [], 'today' => [], 'week' => [], 'later' => []];

		foreach ($this->items->openAssignedTo($userId, $projectIds, $today) as $i)
			{
			$due = ItemDates::view($i['dueOn'], $i['dueAt'], $zone, $now);

			if ($due === null)
				{
				continue;
				}

			$groups[ItemDates::when($due, $today)][] = [
				'id'          => $i['id'],
				'projectId'   => $i['projectId'],
				'title'       => $i['title'],
				'projectPath' => self::pathAmong($tree, $i['projectId'], $set),
				'priority'    => $i['priority'],
				'due'         => $due,
				];
			}

		$labels = ['overdue' => 'Overdue', 'today' => 'Today', 'week' => 'Next 7 days', 'later' => 'Later'];
		$out    = [];
		$count  = 0;

		foreach ($groups as $key => $rows)
			{
			if ($rows === [])
				{
				continue;
				}

			usort($rows, static fn (array $a, array $b): int => $a['due']['moment'] <=> $b['due']['moment']
				?: $a['priority'] <=> $b['priority']
				?: strcasecmp($a['title'], $b['title'])
				?: $a['id'] <=> $b['id']);

			$out[]  = ['key' => $key, 'label' => $labels[$key], 'items' => $rows];
			$count += count($rows);
			}

		return ['id' => $userId, 'name' => (string) $this->personName($userId), 'self' => $self, 'count' => $count, 'groups' => $out];
		}

	/**
	 * "Year 2026 › Math" using only the projects in $set (and $id itself), as
	 * ProjectService does: a path never names a project the person could not
	 * open (C1 rule).
	 *
	 * @param array<int, array<string,mixed>> $tree
	 * @param array<int, mixed> $set project id => anything
	 */
	private static function pathAmong(array $tree, int $id, array $set): string
		{
		$names = [];

		foreach (array_reverse(ProjectTree::upward($tree, $id)) as $p)
			{
			if ($p === $id || isset($set[$p]))
				{
				$names[] = (string) $tree[$p]['name'];
				}
			}

		return implode(' › ', $names);
		}

	/**
	 * $id and every open item beneath it. Binned items are not in $all.
	 *
	 * @param array<int, array<string,mixed>> $all
	 * @return list<int>
	 */
	private function completeTargets(array $all, int $id): array
		{
		$out = [$id];

		foreach (ProjectTree::beneath($all, $id) as $x)
			{
			if ($all[$x]['completedAt'] === null)
				{
				$out[] = $x;
				}
			}

		return $out;
		}

	/**
	 * $id and every item beneath it the same click marked done: a click on
	 * $id, on the item above that completed $id too, or on the same project.
	 *
	 * @param array<int, array<string,mixed>> $all
	 * @return list<int>
	 */
	private function reopenTargets(array $all, int $id): array
		{
		$clicks  = array_values(array_filter([$id, $all[$id]['completedWithId']], static fn ($v): bool => $v !== null));
		$project = $all[$id]['completedWithProjectId'];
		$out     = [$id];

		foreach (ProjectTree::beneath($all, $id) as $x)
			{
			if ($all[$x]['completedAt'] === null)
				{
				continue;
				}

			if (in_array($all[$x]['completedWithId'], $clicks, true)
				|| ($project !== null && $all[$x]['completedWithProjectId'] === $project))
				{
				$out[] = $x;
				}
			}

		return $out;
		}

	/**
	 * Done / total over items with nothing beneath them, for every item
	 * that has something beneath it (Q11 B).
	 *
	 * @param array<int, array<string,mixed>> $all
	 * @return array<int, array{done:int, total:int}>
	 */
	private static function leafCounts(array $all): array
		{
		$kids = ProjectTree::children($all);
		$out  = [];

		foreach ($all as $id => $i)
			{
			if (isset($kids[$id]))
				{
				continue;
				}

			foreach (ProjectTree::upward($all, $id) as $up)
				{
				if ($up === $id)
					{
					continue;
					}

				$out[$up] ??= ['done' => 0, 'total' => 0];
				$out[$up]['total']++;
				$out[$up]['done'] += $i['completedAt'] !== null ? 1 : 0;
				}
			}

		return $out;
		}

	/** The level a new item gets beneath $parentId, checked against the project's level names. */
	private function levelFor(int $projectId, ?int $parentId): int
		{
		$named = count($this->levels->forProject($projectId));
		$level = 1;

		if ($parentId !== null)
			{
			$parent = $this->items->find($parentId);

			if ($parent === null || $parent['projectId'] !== $projectId || $parent['deletedAt'] !== null)
				{
				throw new NotFound();
				}

			$level = $parent['level'] + 1;
			}

		if ($level > $named)
			{
			throw new ItemRefused('This ' . bfm_label('project', false, true) . " names {$named} " . ($named === 1 ? 'level' : 'levels') . ', so nothing can be added beneath this.');
			}

		return $level;
		}

	/**
	 * Checks a move; throws otherwise (shared by the review and the move).
	 *
	 * @param array<string,mixed> $i
	 */
	private function checkMove(array $i, int $newProjectId, ?int $newParentId): void
		{
		$this->mustBeWorkable($i['projectId'], 'move ' . bfm_label('item', true, true) . ' out of');

		if ($newProjectId !== $i['projectId'])
			{
			$this->requireItems('item.view', $newProjectId);
			}

		$this->mustBeWorkable($newProjectId, 'move ' . bfm_label('item', true, true) . ' into');

		if ($newProjectId === $i['projectId'] && $newParentId === $i['parentId'])
			{
			throw new ItemRefused('It is already there.');
			}

		$all     = $this->items->forProject($i['projectId']);
		$subtree = array_merge([$i['id']], ProjectTree::beneath($all, $i['id']));

		if ($i['level'] === 1 && $newParentId !== null)
			{
			throw new ItemRefused('A top-level ' . bfm_label('item', false, true) . ' stays at the top of its ' . bfm_label('project', false, true) . '.');
			}

		if ($i['level'] > 1)
			{
			$parent = $newParentId === null ? null : $this->items->find($newParentId);

			if ($parent === null || $parent['projectId'] !== $newProjectId || $parent['deletedAt'] !== null)
				{
				throw new ItemRefused('Choose where it goes: beneath one of the ' . bfm_label('item', true, true) . ' one level above it.');
				}

			if (in_array($parent['id'], $subtree, true))
				{
				throw new ItemRefused('It cannot be moved inside itself.');
				}

			if ($parent['level'] !== $i['level'] - 1)
				{
				throw new ItemRefused('It keeps its level, so it can only go beneath ' . bfm_label('item', true, true) . ' one level above it.');
				}
			}

		$deepest = max(array_map(static fn (int $id): int => $all[$id]['level'], $subtree));
		$named   = count($this->levels->forProject($newProjectId));

		if ($named < $deepest)
			{
			$name = $this->engine->project($newProjectId)['name'] ?? 'that ' . bfm_label('project', false, true);
			throw new ItemRefused("This goes {$deepest} levels deep; \"{$name}\" names {$named}.");
			}

		if ($newProjectId === $i['projectId'])
			{
			$this->requireChange($i);
			$this->mustOwnAll($i['projectId'], $all, $subtree, 'move');

			return;
			}

		if (!$this->guard instanceof ToolAccess && !($this->can('item.any', $i['projectId']) && $this->can('item.any', $newProjectId)))
			{
			throw new Forbidden('Moving this ' . bfm_label('item', false, true) . ' to another ' . bfm_label('project', false, true) . ' needs "Change any ' . bfm_label('item', false, true, 0) . '" in both.');
			}
		}

	/**
	 * With item.own alone, every item in $ids must be your own (section 3:
	 * "own" does not reach other people's work beneath yours).
	 *
	 * @param array<int, array<string,mixed>> $all
	 * @param list<int> $ids
	 */
	private function mustOwnAll(int $projectId, array $all, array $ids, string $verb): void
		{
		if ($this->guard instanceof ToolAccess || $this->can('item.any', $projectId))
			{
			return;
			}

		$others = 0;

		foreach ($ids as $id)
			{
			if ($all[$id]['createdBy'] === null || $all[$id]['createdBy'] !== $this->subjectId())
				{
				$others++;
				}
			}

		if ($others > 0)
			{
			throw new ItemRefused($others . ' ' . bfm_label('item', $others !== 1, true) . " beneath this " . ($others === 1 ? 'was' : 'were')
				. ' added by others; ask someone who can change any ' . bfm_label('item', false, true) . " to {$verb} it.");
			}
		}

	/**
	 * Restore: item.any, or item.own with the item and everything that went
	 * into the bin with it your own.
	 *
	 * @param array<string,mixed> $item
	 * @param list<array<string,mixed>> $with
	 */
	private function mayRestoreSet(array $item, array $with): bool
		{
		if ($this->guard instanceof ToolAccess || $this->can('item.any', $item['projectId']))
			{
			return true;
			}

		if (!$this->can('item.own', $item['projectId']))
			{
			return false;
			}

		foreach ($with as $w)
			{
			if ($w['createdBy'] === null || $w['createdBy'] !== $this->subjectId())
				{
				return false;
				}
			}

		return true;
		}

	/** May the person change this item's details: item.any, or item.own on one they made. */
	private function mayChange(array $i): bool
		{
		if ($this->guard instanceof ToolAccess || $this->can('item.any', $i['projectId']))
			{
			return true;
			}

		return $this->can('item.own', $i['projectId']) && $i['createdBy'] !== null && $i['createdBy'] === $this->subjectId();
		}

	/** @param array<string,mixed> $i */
	private function requireChange(array $i): void
		{
		if (!$this->mayChange($i))
			{
			throw new Forbidden('You do not have permission to do that here.');
			}
		}

	/**
	 * Done and reopen (section 3): item.any or item.done_any; or
	 * item.done_assigned when the item and every other item the click
	 * reaches are assigned to you.
	 *
	 * @param array<string,mixed> $i
	 * @param list<int> $ids every item the click reaches, $i included
	 */
	private function requireDone(array $i, array $ids): void
		{
		$pid = $i['projectId'];

		if ($this->guard instanceof ToolAccess || $this->can('item.any', $pid) || $this->can('item.done_any', $pid))
			{
			return;
			}

		$me = $this->subjectId();

		if ($me === null || !$this->can('item.done_assigned', $pid) || $this->assignees->notAssignedTo($me, [$i['id']]) !== [])
			{
			throw new Forbidden('You do not have permission to do that here.');
			}

		$others = count($this->assignees->notAssignedTo($me, array_values(array_diff($ids, [$i['id']]))));

		if ($others > 0)
			{
			throw new ItemRefused($others . ' ' . bfm_label('item', $others !== 1, true) . ' beneath this ' . ($others === 1 ? 'is' : 'are')
				. ' not assigned to you; ask someone who can mark any ' . bfm_label('item', false, true) . ' done.');
			}
		}

	/**
	 * Every person given must be able to see the project's items now.
	 *
	 * @param list<int> $userIds
	 * @return list<int>
	 */
	private function checkAssignees(int $projectId, array $userIds): array
		{
		$out = [];

		foreach (array_values(array_unique(array_map('intval', $userIds))) as $uid)
			{
			$facts = $this->engine->facts($uid);

			if ($facts === null || !$facts['active'] || !$this->engine->allows($uid, 'item.view', $projectId))
				{
				$who = $facts === null ? 'Someone chosen' : $this->personName($uid);
				throw new ItemRefused("{$who} cannot see this " . bfm_label('project', false, true) . "'s " . bfm_label('item', true, true) . ', so cannot be assigned.', ['assignees' => "{$who} cannot see this " . bfm_label('project', false, true) . "'s " . bfm_label('item', true, true) . '.']);
				}

			$out[] = $uid;
			}

		return $out;
		}

	/**
	 * Form fields, checked. On create, title is required; on update, only
	 * what $input holds is checked and returned. Dates: due_on (a day) and
	 * due_time (optional, the editor's zone) become due_on or due_at.
	 *
	 * @param array<string,mixed> $input
	 * @param array<string,mixed>|null $current the item, on update
	 * @return array<string,mixed> column => value
	 */
	private function fields(array $input, bool $create, ?array $current): array
		{
		$out    = [];
		$errors = [];
		$has    = static fn (string $k): bool => $create || array_key_exists($k, $input);
		$zone   = $this->zone();

		if ($has('title'))
			{
			$t = trim(preg_replace('/\s+/u', ' ', (string) ($input['title'] ?? '')) ?? '');

			if ($t === '')
				{
				$errors['title'] = 'Give it a title.';
				}
			elseif (mb_strlen($t, 'UTF-8') > self::TITLE_MAX)
				{
				$errors['title'] = 'At most ' . self::TITLE_MAX . ' characters.';
				}

			$out['title'] = $t;
			}

		if ($has('notes'))
			{
			$n = str_replace(["\r\n", "\r"], "\n", (string) ($input['notes'] ?? ''));
			$l = mb_strlen($n, 'UTF-8');

			if ($l > Markdown::MAX_LENGTH)
				{
				$errors['notes'] = 'At most ' . number_format(Markdown::MAX_LENGTH) . ' characters (this is ' . number_format($l) . ').';
				}

			$out['notes'] = trim($n) === '' ? null : $n;
			}

		if ($has('start_on'))
			{
			$s = trim((string) ($input['start_on'] ?? ''));

			if ($s !== '' && !ItemDates::isDay($s))
				{
				$errors['start_on'] = 'Start date: use a real date (year-month-day).';
				}

			$out['start_on'] = $s === '' ? null : $s;
			}

		if ($has('due_on') || array_key_exists('due_time', $input))
			{
			try
				{
				$due = ItemDates::fromForm(
					isset($input['due_on']) ? (string) $input['due_on'] : null,
					isset($input['due_time']) ? (string) $input['due_time'] : null,
					$zone,
				);
				$out['due_on'] = $due['due_on'];
				$out['due_at'] = $due['due_at'];
				}
			catch (ItemRefused $e)
				{
				$errors += $e->fields;
				}
			}

		if ($has('priority'))
			{
			$p = (string) ($input['priority'] ?? '2');

			if (!in_array($p, ['1', '2', '3'], true))
				{
				$errors['priority'] = 'Choose High, Normal or Low.';
				}

			$out['priority'] = (int) $p;
			}

		$start = array_key_exists('start_on', $out) ? $out['start_on'] : ($current['startOn'] ?? null);
		$dueOn = array_key_exists('due_on', $out) ? $out['due_on'] : ($current['dueOn'] ?? null);
		$dueAt = array_key_exists('due_at', $out) ? $out['due_at'] : ($current['dueAt'] ?? null);
		$day   = ItemDates::dueDay($dueOn, $dueAt, $zone);

		if ($start !== null && $day !== null && !isset($errors['start_on']) && !isset($errors['due_on']) && $day < $start)
			{
			$errors['due_on'] = 'Due date is before the start date.';
			}

		if ($errors !== [])
			{
			throw new ItemRefused('Please correct the marked fields.', $errors);
			}

		return $out;
		}

	/** Why the project is locked (archived, or archived with one above it), ending "Unarchive it to {$what}."; null when not. */
	private function archivedReason(int $projectId, string $what): ?string
		{
		$tree = $this->engine->projects();
		$arch = ProjectTree::firstWith($tree, $projectId, 'archivedAt');

		if ($arch === null)
			{
			return null;
			}

		return $arch === $projectId
			? 'This ' . bfm_label('project', false, true) . " is archived. Unarchive it to {$what}."
			: 'This ' . bfm_label('project', false, true) . " is archived with \"{$tree[$arch]['name']}\". Unarchive that to {$what}.";
		}

	/** Refuses when the project or one above it is archived or in the bin. */
	private function mustBeWorkable(int $projectId, string $verb): void
		{
		$tree = $this->engine->projects();

		if (ProjectTree::firstWith($tree, $projectId, 'deletedAt') !== null)
			{
			throw new NotFound();
			}

		$arch = ProjectTree::firstWith($tree, $projectId, 'archivedAt');

		if ($arch !== null)
			{
			throw new ItemRefused($arch === $projectId
				? 'This ' . bfm_label('project', false, true) . " is archived. Unarchive it to {$verb} it."
				: 'This ' . bfm_label('project', false, true) . " is archived with \"{$tree[$arch]['name']}\". Unarchive that to {$verb} it.");
			}
		}

	/**
	 * An item the person may see, not in the bin; 404 otherwise.
	 *
	 * @return array<string,mixed>
	 */
	private function loadSeen(int $itemId): array
		{
		$i = $this->items->find($itemId);

		if ($i === null || $i['deletedAt'] !== null)
			{
			throw new NotFound();
			}

		$this->requireItems('item.view', $i['projectId']);

		return $i;
		}

	/**
	 * 404 unless the person may see the project and its items; 403 when
	 * they may, but not $permission.
	 */
	private function requireItems(string $permission, int $projectId): void
		{
		if ($this->engine->project($projectId) === null)
			{
			throw new NotFound();
			}

		if ($this->guard instanceof ToolAccess)
			{
			return;
			}

		if (!$this->guard->can('project.view', $projectId) || !$this->guard->can('item.view', $projectId))
			{
			throw new NotFound();
			}

		if ($permission !== 'item.view' && !$this->guard->can($permission, $projectId))
			{
			throw new Forbidden('You do not have permission to do that here.');
			}
		}

	/** @param list<string> $permissions 403 unless the person holds one of them */
	private function requireAny(array $permissions, int $projectId): void
		{
		foreach ($permissions as $p)
			{
			if ($this->can($p, $projectId))
				{
				return;
				}
			}

		throw new Forbidden('You do not have permission to do that here.');
		}

	/**
	 * @param list<array{userId:int, assignedBy:?int, assignedAt:string}> $rows
	 * @return list<array{id:int, name:string, lost:bool}>
	 */
	private function assigneeList(array $rows, int $projectId): array
		{
		return array_map(fn (array $a): array => [
			'id'   => $a['userId'],
			'name' => (string) $this->personName($a['userId']),
			'lost' => !$this->engine->allows($a['userId'], 'item.view', $projectId),
			], $rows);
		}

	/** "Math › Unit 1" for a place an item may sit. */
	private function placeName(int $projectId, ?int $parentId): string
		{
		$tree = $this->engine->projects();
		$name = isset($tree[$projectId]) ? self::pathAmong($tree, $projectId, array_flip($this->visibleProjectIds())) : '#' . $projectId;

		if ($parentId === null)
			{
			return $name;
			}

		$all   = $this->items->forProject($projectId);
		$items = array_map(static fn (int $id): string => $all[$id]['title'], array_reverse(ProjectTree::upward($all, $parentId)));

		return $name . ' › ' . implode(' › ', $items);
		}

	/** @return list<int> */
	private function visibleProjectIds(): array
		{
		if ($this->guard instanceof Permissions)
			{
			return $this->guard->visibleProjectIds();
			}

		return array_keys($this->engine->projects());
		}

	/**
	 * @param array<int, array<string,mixed>> $all
	 * @param list<int> $ids
	 * @return list<string>
	 */
	private static function titles(array $all, array $ids): array
		{
		return array_values(array_map(static fn (int $id): string => (string) ($all[$id]['title'] ?? '#' . $id), $ids));
		}

	/**
	 * @param list<int> $ids
	 * @return list<string>
	 */
	private function namesOf(array $ids): array
		{
		return array_map(fn (int $id): string => (string) $this->personName($id), $ids);
		}

	private function personName(?int $userId): ?string
		{
		if ($userId === null)
			{
			return null;
			}

		$this->people ??= array_column($this->access->everyone(), 'name', 'id');

		return $this->people[$userId] ?? ('#' . $userId);
		}

	/** The viewer's zone: theirs, else the account's (section 6). Tools use UTC. */
	private function zone(): \DateTimeZone
		{
		$me = $this->subjectId();

		return new \DateTimeZone($me === null ? 'UTC' : $this->access->timezone($me));
		}

	private function can(string $permission, int $projectId): bool
		{
		return $this->guard instanceof ToolAccess || $this->guard->can($permission, $projectId);
		}

	/** The person whose work this is: the acted-for person, or the one logged in. */
	private function subjectId(): ?int
		{
		return $this->guard instanceof Permissions ? $this->guard->projectSubjectId() : null;
		}

	private function log(): ActivityLog
		{
		return $this->guard instanceof ToolAccess ? $this->log->withLabel($this->guard->label) : $this->log;
		}

	/**
	 * @template T
	 * @param callable(): T $work
	 * @return T
	 */
	private function change(callable $work): mixed
		{
		$result = $this->transaction->run($work);
		$this->engine->forget();

		return $result;
		}
	}
