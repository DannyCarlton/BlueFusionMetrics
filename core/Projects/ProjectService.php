<?php
declare(strict_types=1);

namespace Bfm\Core\Projects;

use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Files\FileCopier;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Items\AssigneeStore;
use Bfm\Core\Items\ItemDates;
use Bfm\Core\Items\ItemStore;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Modules\ModuleKinds;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\RoleStore;
use Bfm\Core\Permissions\ToolAccess;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Settings\Settings;
use Bfm\Core\Tags\TagService;
use Bfm\Core\Text\Markdown;

/**
 * Projects: making, changing, ending, moving (C1-BUILDPLAN.md section 5).
 * What pages get as Deps::projects(); bin tools build their own with
 * ToolAccess (core/Cli/ToolContext.php).
 *
 * Every change: checked on the server (a project the person may not see
 * answers 404, never 403), refused with plain words where a rule says no
 * (ProjectRefused), and saved in one transaction with its log entry.
 *
 * What reaches the projects beneath (Q5 A):
 *   complete   copied down to open sub-projects, marked with the project
 *              clicked; reopen reverses exactly that click
 *   archive,   not copied: a project counts as archived (or in the bin)
 *   delete     when it or one above it is (ProjectTree::firstWith), so
 *              restoring the top brings the whole tree back as it was
 *
 * Acting for someone: project rights are the acted-for person's
 * (Permissions); created_by is that person, as their own work. Starting a
 * top-level project while acting for someone is refused (it would make
 * them Lead of something they never asked for, under a site permission
 * that is yours, not theirs).
 *
 * Project kinds (M1 Part 13 step 23b; P13-Q1 to Q4, Q6, Q7 A). A project is
 * plain or of a module's kind (a Course), stored in projects.kind. Only the
 * kinds of modules on and working for this account count (ModuleKinds::on()):
 * a project of a module that is off acts as a plain one everywhere (no
 * label in lists or its header, nothing for $project.kind, "Plain" to the
 * Projects page's filter) and keeps its kind, so On brings it back; only
 * show() says what it is, for the Setup page. Made by "New <kind>" (the
 * same permission as "New project"); a new sub-project starts with its
 * parent's kind, as with its level names. setKind() changes it (project.edit,
 * on the Setup page), refused while any of the old kind's module's tables
 * holds a row naming the project, the bin included; the level names are
 * kept unless asked (Q4 A). Copy project copies each project's kind, as it
 * copies its level names. Bin tools have no ModuleKinds: every project they
 * make is plain, and setKind() refuses.
 */
final class ProjectService
	{
	public const NAME_MAX = 150;

	/** Copy project (C2 plan section 11): refused above this many items, a guard for shared hosting limits. */
	public const COPY_MAX_ITEMS = 5000;

	/** A level_preset naming a kind's own level names (M1 Part 13 step 23b): 'kind:osh_course'. */
	public const KIND_LEVELS = 'kind:';

	public function __construct(
		private readonly Permissions|ToolAccess $guard,
		private readonly ProjectStore $projects,
		private readonly ProjectStatusStore $statuses,
		private readonly ProjectLevelStore $levels,
		private readonly ItemStore $items,
		private readonly ProjectVisitStore $visits,
		private readonly MembershipStore $members,
		private readonly RoleStore $roles,
		private readonly UserAccessStore $access,
		private readonly PermissionEngine $engine,
		private readonly ProjectPurger $purger,
		private readonly Settings $settings,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
		private readonly ?SessionContext $session,
		// Copy project (C2) copies assignees; without it copy() refuses.
		private readonly ?AssigneeStore $assignees = null,
		// C4 step 14 (Q5 B): Copy project's "Files". Without it (bin tools),
		// the Copy page offers no Files box and copy() copies none.
		private readonly ?FileCopier $files = null,
		// C5 (Q2 C): Copy project copies each project's tag list and the
		// tags on what it copies. Without it (bin tools), no tags are copied.
		private readonly ?TagService $tags = null,
		// M1 Part 13 step 23b: the kinds of modules on here. Without it (bin
		// tools, older tests), every new project is plain.
		private readonly ?ModuleKinds $kinds = null,
	)
		{
		}

	// ============================================================== reads

	/**
	 * The projects the person may see, in reading order, without archived
	 * ones: the page after login (Q10 C) and /projects. Binned ones are
	 * never visible (rule 8).
	 *
	 * $kind (M1 Part 13 step 23b, P13-Q7 A): null for every project, '' for
	 * plain ones only (a project of a module that is off counts as plain), or a
	 * kind's name for that kind's projects only. Depth then counts only the
	 * projects shown, as it does for parents the person cannot see.
	 *
	 * @return list<array{id:int, name:string, depth:int, parentId:?int, color:?string, priority:int, dueOn:?string, completed:bool, status:?array{label:string, tone:string}, kind:?string, kindLabel:?string}>
	 */
	public function tree(?string $kind = null): array
		{
		$tree     = $this->engine->projects();
		$visible  = $this->visibleIds();
		$labels   = $this->statuses->all();
		$on       = $this->kinds();
		$out      = [];

		$keep = array_values(array_filter(
			$visible,
			static fn (int $id): bool => ProjectTree::firstWith($tree, $id, 'archivedAt') === null
				&& ($kind === null || self::kindOn($tree[$id]['kind'] ?? null, $on) === ($kind === '' ? null : $kind)),
		));
		$keepSet = array_flip($keep);

		foreach (ProjectStore::inOrder($tree, $keep) as $p)
			{
			// Depth among the projects shown: one inside a parent the person
			// cannot see sits at the top, not indented under a gap.
			$p['depth'] = self::depthAmong($tree, $p['id'], $keepSet);
			$out[]      = self::row($p, $labels, $on);
			}

		return $out;
		}

	/**
	 * Archived projects the person may see: the ones archived themselves
	 * (not everything beneath them), in reading order.
	 *
	 * @return list<array{id:int, name:string, path:string, archivedAt:string}>
	 */
	public function archivedList(): array
		{
		$tree    = $this->engine->projects();
		$visible = $this->visibleIds();
		$set     = array_flip($visible);
		$out     = [];

		foreach (ProjectStore::inOrder($tree, $visible) as $p)
			{
			if ($p['archivedAt'] !== null)
				{
				$out[] = ['id' => $p['id'], 'name' => $p['name'], 'path' => self::pathAmong($tree, $p['id'], $set), 'archivedAt' => $p['archivedAt']];
				}
			}

		return $out;
		}

	/**
	 * The bin (plan section 7): projects binned themselves, where the person
	 * may restore them; settings.manage holders see every one. Each with the
	 * day it is removed for good.
	 *
	 * @return list<array{id:int, name:string, path:string, deletedAt:string, removedOn:string, canRestore:bool, withParent:bool}>
	 */
	public function binList(): array
		{
		$tree    = $this->engine->projects();
		$all     = $this->siteCan('settings.manage');
		$days    = $this->settings->int('projects.bin_days');
		$delSet  = $all ? [] : $this->deletableSet($tree);
		$out     = [];

		foreach (ProjectStore::inOrder($tree) as $p)
			{
			if ($p['deletedAt'] === null)
				{
				continue;
				}

			$canRestore = $this->can('project.delete', $p['id']);

			if (!$canRestore && !$all)
				{
				continue;
				}

			$above = $p['parentId'] === null ? null : ProjectTree::firstWith($tree, $p['parentId'], 'deletedAt');

			$out[] = [
				'id'         => $p['id'],
				'name'       => $p['name'],
				'path'       => $all ? ProjectTree::path($tree, $p['id']) : self::pathAmong($tree, $p['id'], $delSet),
				'deletedAt'  => $p['deletedAt'],
				'removedOn'  => gmdate('Y-m-d H:i:s', (int) strtotime($p['deletedAt'] . ' UTC') + $days * 86400),
				'canRestore' => $canRestore && $above === null,
				'withParent' => $above !== null,
				];
			}

		return $out;
		}

	/**
	 * Everything the project page shows. 404 for a project the person may
	 * not see. Opening it counts as a visit for the switcher (P-7 A), except
	 * while acting for someone.
	 *
	 * @return array<string,mixed>
	 */
	public function show(int $id): array
		{
		$this->requireProject('project.view', $id);

		$p = $this->projects->find($id);

		if ($p === null)
			{
			throw new NotFound();
			}

		$tree     = $this->engine->projects();
		$labels   = $this->statuses->forProject($id);
		$visible  = array_flip($this->visibleIds());
		$children = [];
		$allLabels = $this->statuses->all();

		foreach (ProjectTree::children($tree)[$id] ?? [] as $c)
			{
			if (isset($visible[$c]))
				{
				$children[] = self::row($tree[$c] + ['depth' => 0], $allLabels, $this->kinds());
				}
			}

		$status = null;

		foreach ($labels as $l)
			{
			if ($l['id'] === $p['statusId'])
				{
				$status = ['label' => $l['label'], 'tone' => $l['tone'], 'setBy' => $this->personName($p['statusSetBy']), 'setAt' => $p['statusSetAt']];
				}
			}

		$archivedIn = ProjectTree::firstWith($tree, $id, 'archivedAt');
		$binnedIn   = ProjectTree::firstWith($tree, $id, 'deletedAt');
		$parentSeen = $p['parentId'] !== null && isset($visible[$p['parentId']]);

		$this->visit($id);

		return $p + [
			'descriptionHtml' => Markdown::toHtml($p['description']),
			'path'            => self::pathAmong($tree, $id, $visible),
			'parentName'      => $parentSeen ? $tree[$p['parentId']]['name'] : null,
			'status'          => $status,
			'statuses'        => $labels,
			'levels'          => $this->levels->forProject($id),
			// M1 Part 13 step 23b: what its stored kind is, on here or not (null: plain).
			'kindInfo'        => $this->kindInfo($p['kind']),
			// M1 Part 13 step 23c: the header's module tabs, as head() gives them.
			'tabs'            => $this->moduleTabs($id, self::kindOn($p['kind'], $this->kinds())),
			'children'        => $children,
			'archivedIn'      => $archivedIn,
			'archivedInName'  => self::nameAmong($tree, $archivedIn, $visible),
			'binnedIn'        => $binnedIn,
			'binnedInName'    => self::nameAmong($tree, $binnedIn, $visible),
			'completedByName' => $this->personName($p['completedBy']),
			'can'             => $this->abilities($id),
			];
		}

	/**
	 * The few facts every project page's header shows: name, place, color,
	 * whether it is archived, and what the person may do. 404 for a project
	 * they may not see. Records no visit (the overview does that). kind is
	 * the project's kind when its module is on here (M1 Part 13 step 23b,
	 * P13-Q6 A: the named points' $project.kind, and module pages'), or null;
	 * kindLabel its words ("Course"), shown in the header. tabs (M1 Part 13
	 * step 23c, P13-Q5 A): the module pages drawn as tabs after core's, each
	 * with its words, its address without the install's folder, and its key
	 * (<module>/<path>, the module page's $tab when it is the one shown); only
	 * pages that open on this project's kind and whose permission the person
	 * holds here (ModuleKinds::tabs). [] for bin tools.
	 *
	 * @return array{id:int, name:string, path:string, color:?string, archived:bool, kind:?string, kindLabel:?string, can:array<string,bool>, tabs:list<array{label:string, href:string, key:string}>}
	 */
	public function head(int $id): array
		{
		$this->requireProject('project.view', $id);

		$tree    = $this->engine->projects();
		$visible = array_flip($this->visibleIds());
		$on      = $this->kinds();
		$kind    = self::kindOn($tree[$id]['kind'] ?? null, $on);

		// M1 Part 14 step 24b (P14-Q4 A): this page is about this project, so
		// bfm_label() with no project uses its kind's words.
		\Bfm\Core\Words\Words::active()?->setPage($id, $kind);

		return [
			'id'        => $id,
			'name'      => (string) $tree[$id]['name'],
			'path'      => self::pathAmong($tree, $id, $visible),
			'color'     => $tree[$id]['color'],
			'archived'  => ProjectTree::firstWith($tree, $id, 'archivedAt') !== null,
			'kind'      => $kind,
			'kindLabel' => $kind === null ? null : $on[$kind]['label'],
			'can'       => $this->abilities($id),
			'tabs'      => $this->moduleTabs($id, $kind),
			];
		}

	/**
	 * The header's module tabs (see head()): ModuleKinds::tabs() for the
	 * project's kind, kept where the person holds the page's permission here,
	 * the same check the page itself makes.
	 *
	 * @return list<array{label:string, href:string, key:string}>
	 */
	private function moduleTabs(int $id, ?string $kind): array
		{
		$out = [];

		foreach ($this->kinds?->tabs($kind) ?? [] as $t)
			{
			if ($t['permission'] === '' || !$this->can($t['permission'], $id))
				{
				continue;
				}

			$out[] = [
				'label' => $t['tab'],
				'href'  => '/projects/' . $id . '/' . $t['module'] . ($t['path'] === '' ? '' : '/' . $t['path']),
				'key'   => $t['module'] . '/' . $t['path'],
				];
			}

		return $out;
		}

	// ============================================================== kinds

	/**
	 * The kinds of the modules on and working for this account, by name, in
	 * the order their modules are drawn (M1 Part 13 step 23b): the "New
	 * <kind>" buttons, the Setup page's select, the Projects page's filter.
	 * [] when none is (and for bin tools).
	 *
	 * @return array<string, array{name:string,label:string,plural:string,levels:list<array{name:string,plural:string}>,module:string,moduleName:string}>
	 */
	public function kinds(): array
		{
		return $this->kinds?->on() ?? [];
		}

	/**
	 * What a stored kind is, whether or not its module is on here (`on`
	 * says), for the Setup page's "Course: Open Schoolhouse is off". Null for
	 * a plain project.
	 *
	 * @return array{name:string,label:string,plural:string,levels:list<array{name:string,plural:string}>,module:string,moduleName:string,on:bool}|null
	 */
	public function kindInfo(?string $kind): ?array
		{
		if ($kind === null)
			{
			return null;
			}

		if ($this->kinds === null)
			{
			$module = ModuleKinds::moduleOf($kind);

			return ['name' => $kind, 'label' => $kind, 'plural' => $kind, 'levels' => [], 'module' => $module, 'moduleName' => $module,
				'on' => false];
			}

		return $this->kinds->info($kind);
		}

	/**
	 * Makes the project a module's kind, or plain again ($kind null or ''),
	 * on its Setup page (P13-Q3 A, Q4 A). Needs project.edit there, as its
	 * details do. $kind must be the kind of a module on here; keeping the
	 * project's current kind is no change, even while its module is off.
	 *
	 * Leaving a kind is refused while any of that kind's module's tables
	 * holds a row naming the project, the bin included, with the module and
	 * the count (ModuleKinds::rowsFor), whether or not the module is on: its
	 * rows would be left in a project their pages no longer open on. Counted
	 * inside the change's transaction, with the project's row locked.
	 *
	 * $useLevels (Q4 A, the unticked box): also make the project's level
	 * names the new kind's, by the Setup page's own rule (a level cannot go
	 * while items are at it). Otherwise they are kept. Logged
	 * project.kind_changed (from, to, and the level names when changed).
	 *
	 * @return bool false when nothing changed
	 */
	public function setKind(int $id, ?string $kind, bool $useLevels = false): bool
		{
		$this->requireProject('project.edit', $id);
		$this->mustBeWorkable($id, 'change the kind of');

		$kind = $kind === '' ? null : $kind;
		$p    = $this->mustFind($id);
		$from = $p['kind'];
		$on   = $this->kinds();

		if ($kind === $from)
			{
			return false;
			}

		if ($kind !== null && !isset($on[$kind]))
			{
			throw new ProjectRefused('That kind of ' . bfm_label('project', false, true, 0) . ' is not available: its module is not on for this account.',
				['kind' => 'Choose one of the listed kinds.']);
			}

		$levels = $useLevels && $kind !== null ? $on[$kind]['levels'] : null;

		return $this->change(function () use ($id, $kind, $from, $levels): bool
			{
			if ($from !== null)
				{
				$this->projects->lockRow($id);

				$module = ModuleKinds::moduleOf($from);
				$rows   = $this->kinds === null ? 0 : $this->kinds->rowsFor($module, $id);

				if ($this->kinds === null || $rows > 0)
					{
					$info = $this->kindInfo($from);
					$why  = $this->kinds === null
						? 'A tool cannot change the kind of this ' . bfm_label('project', false, true) . '.'
						: 'This ' . bfm_label('project', false, true) . ' holds ' . number_format($rows) . ' ' . ($rows === 1 ? 'row' : 'rows') . ' of '
							. $info['moduleName'] . '\'s (the bin counts), so it stays a ' . $info['label'] . ' while '
							. ($rows === 1 ? 'it is' : 'they are') . ' there.';

					throw new ProjectRefused($why, ['kind' => $why]);
					}
				}

			$before = null;

			if ($levels !== null)
				{
				$before = array_column($this->levels->forProject($id), 'name');
				$this->mustKeepUsedLevels($id, $levels);
				$this->levels->replace($id, $levels);
				}

			$this->projects->setKind($id, $kind);
			$this->log()->record('project.kind_changed', 'project', $id, $id, [
				'from'        => $from,
				'to'          => $kind,
				'levels_from' => $before,
				'levels_to'   => $levels === null ? null : array_column($levels, 'name'),
				], $this->nameFor($id));

			return true;
			});
		}

	/**
	 * What the page of a project in the bin shows to someone who may
	 * restore it, or delete it for good (settings.manage sees the whole bin,
	 * P-2 A): when it went in, when it goes for good, and whether it can be
	 * restored itself or went in with a project above (P-3 A). Null for
	 * anyone else, and for a project not in the bin: the page then answers
	 * 404 as for any project the person may not see.
	 *
	 * @return array{id:int, name:string, deletedAt:string, removedOn:string, withParent:bool, binnedInName:?string, blockedByName:?string, canRestore:bool, canPurge:bool}|null
	 */
	public function binnedView(int $id): ?array
		{
		$tree = $this->engine->projects();

		if (!isset($tree[$id]))
			{
			return null;
			}

		$in         = ProjectTree::firstWith($tree, $id, 'deletedAt');
		$mayRestore = $this->can('project.delete', $id);
		$mayPurge   = $this->siteCan('settings.manage');

		if ($in === null || (!$mayRestore && !$mayPurge))
			{
			return null;
			}

		$above  = $tree[$in]['parentId'] === null ? null : ProjectTree::firstWith($tree, $tree[$in]['parentId'], 'deletedAt');
		$days   = $this->settings->int('projects.bin_days');
		$set    = $mayPurge ? $tree : $this->deletableSet($tree);
		$own    = $in === $id && $above === null;

		return [
			'id'            => $id,
			'name'          => (string) $tree[$id]['name'],
			'deletedAt'     => (string) $tree[$in]['deletedAt'],
			'removedOn'     => gmdate('Y-m-d H:i:s', (int) strtotime($tree[$in]['deletedAt'] . ' UTC') + $days * 86400),
			'withParent'    => $in !== $id,
			'binnedInName'  => $in === $id ? null : self::nameAmong($tree, $in, $set),
			'blockedByName' => $above === null ? null : self::nameAmong($tree, $above, $set),
			'canRestore'    => $own && $mayRestore,
			'canPurge'      => $own && $mayPurge,
			];
		}

	/**
	 * What a projects.join_any holder who is not a member sees at the
	 * project's address (B3 Q4 B): its name and place, and Join. Null for
	 * anyone else and for a project in the bin; the page then answers 404.
	 * An administrator with join_any sees every project's name (B3 rule), so
	 * the full path is given.
	 *
	 * @return array{id:int, name:string, path:string, visibility:string, archived:bool}|null
	 */
	public function joinView(int $id): ?array
		{
		if (!$this->guard instanceof Permissions || !$this->guard->can('projects.join_any'))
			{
			return null;
			}

		$tree = $this->engine->projects();

		if (!isset($tree[$id]) || ProjectTree::firstWith($tree, $id, 'deletedAt') !== null)
			{
			return null;
			}

		return [
			'id'         => $id,
			'name'       => (string) $tree[$id]['name'],
			'path'       => ProjectTree::path($tree, $id),
			'visibility' => (string) $tree[$id]['visibility'],
			'archived'   => ProjectTree::firstWith($tree, $id, 'archivedAt') !== null,
			];
		}

	/** How many days a project stays in the bin (P-2 B), for the delete page's wording. */
	public function binDays(): int
		{
		return $this->settings->int('projects.bin_days');
		}

	/**
	 * What the person may do here, for showing buttons. A courtesy only:
	 * every change checks again.
	 *
	 * @return array<string,bool>
	 */
	public function abilities(int $id): array
		{
		$out = [];

		// tag.view / tag.manage (C5): the header's Tags tab.
		foreach (['project.view', 'project.edit', 'project.delete', 'members.view', 'members.manage', 'tag.view', 'tag.manage'] as $perm)
			{
			$out[$perm] = $this->can($perm, $id);
			}

		$out['projects.create']  = $this->siteCan('projects.create');
		$out['settings.manage']  = $this->siteCan('settings.manage');

		return $out;
		}

	/**
	 * The projects that an action would affect, for the confirm page (Q5 A).
	 *
	 * @return list<array{id:int, name:string, path:string, note:string}>
	 */
	public function affected(int $id, string $action): array
		{
		$perm = match ($action)
			{
			'complete', 'reopen', 'archive', 'unarchive' => 'project.edit',
			'delete', 'restore', 'purge'                 => 'project.delete',
			default => throw new \LogicException("No action \"{$action}\"."),
			};

		$this->requireProject($perm, $id);

		$tree = $this->engine->projects();
		$ids  = match ($action)
			{
			'complete' => $this->completeTargets($tree, $id),
			'reopen'   => $this->reopenTargets($tree, $id),
			default    => array_merge([$id], ProjectTree::beneath($tree, $id)),
			};

		$out = [];
		// What the person may name: what they see, and (for the bin actions)
		// what they may restore. Anything else beneath is counted, not named.
		$set = $perm === 'project.delete' ? $this->deletableSet($tree) : array_flip($this->visibleIds());

		foreach ($ids as $p)
			{
			$note = '';

			if ($tree[$p]['completedAt'] !== null && $action !== 'reopen')
				{
				$note = 'already done';
				}

			if ($p !== $id && $tree[$p]['archivedAt'] !== null)
				{
				$note = 'archived on its own';
				}

			if ($p !== $id && $tree[$p]['deletedAt'] !== null)
				{
				$note = 'in the bin on its own';
				}

			$named = $p === $id || isset($set[$p]);

			$out[] = [
				'id'   => $p,
				'name' => $named ? (string) $tree[$p]['name'] : '',
				'path' => $named ? self::pathAmong($tree, $p, $set) : '(one inside it that you cannot see)',
				'note' => $note,
				];
			}

		return $out;
		}

	/**
	 * How many items an action on the project takes with it, for the confirm
	 * page (C2 P-1 A): open items for complete, the items its click marked
	 * done for reopen, every item for purge (the bin's go too), every item
	 * outside the bin for the rest.
	 */
	public function affectedItems(int $id, string $action): int
		{
		$this->affected($id, $action);

		$tree = $this->engine->projects();

		return match ($action)
			{
			'complete' => count($this->items->openIn($this->completeTargets($tree, $id))),
			'reopen'   => count($this->items->doneByProjectClicks(
				array_values(array_filter([$id, $tree[$id]['completedWithId']], static fn ($v): bool => $v !== null)),
				$this->reopenTargets($tree, $id),
				)),
			'purge'    => array_sum($this->items->countIn(array_merge([$id], ProjectTree::beneath($tree, $id)), true)),
			default    => array_sum($this->items->countIn(array_merge([$id], ProjectTree::beneath($tree, $id)))),
			};
		}

	/**
	 * The places a project may be moved to: every project where the person
	 * may add sub-projects (not the project itself or anything beneath it,
	 * nothing archived or binned), and the top level when they may create
	 * top-level projects. Its current place is marked.
	 *
	 * @return list<array{id:?int, name:string, depth:int, current:bool}>
	 */
	public function moveTargets(int $id): array
		{
		$this->requireProject('project.delete', $id);

		$tree = $this->engine->projects();
		$out  = [];

		if ($this->siteCan('projects.create'))
			{
			$out[] = ['id' => null, 'name' => '(top level)', 'depth' => 0, 'current' => $tree[$id]['parentId'] === null];
			}

		foreach (ProjectStore::inOrder($tree, $this->visibleIds()) as $p)
			{
			if (ProjectTree::isSelfOrBeneath($tree, $id, $p['id'])
				|| ProjectTree::firstWith($tree, $p['id'], 'archivedAt') !== null
				|| !$this->can('project.edit', $p['id']))
				{
				continue;
				}

			$out[] = ['id' => $p['id'], 'name' => $p['name'], 'depth' => $p['depth'] + 1, 'current' => $tree[$id]['parentId'] === $p['id']];
			}

		return $out;
		}

	/**
	 * Who gains and who loses access if the project moves (Q6 A). Every
	 * active person, over the project and everything beneath it: what they
	 * may see now, and after (the engine answering from a copy of the tree
	 * with the new parent; nothing saved).
	 *
	 * @return array{gains:list<array{person:string, projects:list<string>}>, losses:list<array{person:string, projects:list<string>}>, roles:list<array{person:string, from:?string, to:?string}>, fingerprint:string, from:string, to:string}
	 */
	public function moveReview(int $id, ?int $newParentId): array
		{
		$this->checkMove($id, $newParentId);

		$before = $this->engine;
		$tree   = $before->projects();
		$after  = $tree;
		$after[$id]['parentId'] = $newParentId;
		$after  = $before->withTree($after);
		$scope  = array_merge([$id], ProjectTree::beneath($tree, $id));

		$gains  = [];
		$losses = [];
		$roles  = [];
		$set    = array_flip($this->visibleIds());
		// A sub-project the person moving cannot see is counted, not named.
		$label  = static fn (int $p): string => isset($set[$p]) ? self::pathAmong($tree, $p, $set) : '(one inside it that you cannot see)';

		foreach ($this->access->everyone() as $person)
			{
			if (!$person['active'])
				{
				continue;
				}

			$g = [];
			$l = [];

			foreach ($scope as $p)
				{
				$was = $before->allows($person['id'], 'project.view', $p);
				$now = $after->allows($person['id'], 'project.view', $p);

				if (!$was && $now)
					{
					$g[] = $label($p);
					}
				elseif ($was && !$now)
					{
					$l[] = $label($p);
					}
				}

			if ($g !== [])
				{
				$gains[] = ['person' => $person['name'], 'projects' => $g];
				}

			if ($l !== [])
				{
				$losses[] = ['person' => $person['name'], 'projects' => $l];
				}

			$roleBefore = $this->roleName($before, $person['id'], $id);
			$roleAfter  = $this->roleName($after, $person['id'], $id);

			if ($roleBefore !== $roleAfter)
				{
				$roles[] = ['person' => $person['name'], 'from' => $roleBefore, 'to' => $roleAfter];
				}
			}

		$review = [
			'gains'  => $gains,
			'losses' => $losses,
			'roles'  => $roles,
			'from'   => $tree[$id]['parentId'] === null ? '(top level)' : self::pathAmong($tree, $tree[$id]['parentId'], $set),
			'to'     => $newParentId === null ? '(top level)' : self::pathAmong($tree, $newParentId, $set),
			];

		$review['fingerprint'] = hash('sha256', json_encode([$id, $newParentId, $gains, $losses, $roles], JSON_THROW_ON_ERROR));

		return $review;
		}

	/**
	 * For the switcher (Q11 A, P-7 A): every visible, unarchived project
	 * with its path and color, the person's recent ones first.
	 *
	 * @return list<array{id:int, path:string, color:?string, recent:bool}>
	 */
	public function switcher(): array
		{
		$tree    = $this->engine->projects();
		$set     = array_flip($this->visibleIds());
		$recent  = [];
		$subject = $this->subjectId();

		if ($subject !== null)
			{
			$recent = array_flip($this->visits->recent($subject));
			}

		$first = [];
		$rest  = [];

		foreach ($this->tree() as $p)
			{
			$entry = ['id' => $p['id'], 'path' => self::pathAmong($tree, $p['id'], $set), 'color' => $p['color'], 'recent' => isset($recent[$p['id']])];

			if (isset($recent[$p['id']]))
				{
				$first[$recent[$p['id']]] = $entry;
				}
			else
				{
				$rest[] = $entry;
				}
			}

		ksort($first);
		usort($rest, static fn (array $a, array $b): int => strcasecmp($a['path'], $b['path']));

		return array_merge(array_values($first), $rest);
		}

	/**
	 * For the side menu (LOOK Part 3): the projects the person opened last,
	 * newest first, at most ProjectVisitStore::RECENT, leaving out any they
	 * can no longer see and any archived. On every page of that arrangement:
	 * one small query beside the tree the permission check already holds.
	 *
	 * @return list<array{id:int, name:string, color:?string}>
	 */
	public function openedLast(): array
		{
		$subject = $this->subjectId();
		$recent  = $subject === null ? [] : $this->visits->recent($subject, 50);

		if ($recent === [])
			{
			return [];
			}

		$tree = $this->engine->projects();
		$set  = array_flip($this->visibleIds());
		$out  = [];

		foreach ($recent as $id)
			{
			if (!isset($set[$id], $tree[$id]) || ProjectTree::firstWith($tree, $id, 'archivedAt') !== null)
				{
				continue;
				}

			$out[] = ['id' => $id, 'name' => (string) $tree[$id]['name'], 'color' => $tree[$id]['color']];

			if (count($out) === ProjectVisitStore::RECENT)
				{
				break;
				}
			}

		return $out;
		}

	/**
	 * How many projects tree() lists: the count beside {Projects} in the side
	 * menu (LOOK Part 6a). No query: the permission check already holds the tree.
	 */
	public function shownCount(): int
		{
		$tree = $this->engine->projects();

		return count(array_filter($this->visibleIds(), static fn (int $id): bool => ProjectTree::firstWith($tree, $id, 'archivedAt') === null));
		}

	/**
	 * Ready-made sets for the create and setup forms; a sub-project's form
	 * starts from its parent's own names and labels.
	 *
	 * @return array{levels:list<array{name:string, plural:string}>, statuses:list<array{id:?int, label:string, tone:string}>}
	 */
	public function startingSetup(?int $parentId): array
		{
		$levels   = [];
		$statuses = [];

		if ($parentId !== null)
			{
			$this->requireProject('project.view', $parentId);

			$levels   = array_map(static fn (array $l): array => ['name' => $l['name'], 'plural' => $l['plural']], $this->levels->forProject($parentId));
			$statuses = array_map(static fn (array $s): array => ['id' => null, 'label' => $s['label'], 'tone' => $s['tone']], $this->statuses->forProject($parentId));
			}

		// A parent with none (made by B3's tool, before C1) falls back to the
		// defaults, so every new project has both.
		return [
			'levels'   => $levels !== [] ? $levels : (array) Presets::levels(Presets::DEFAULT_LEVELS),
			'statuses' => $statuses !== [] ? $statuses : array_map(static fn (array $s): array => ['id' => null] + $s, (array) Presets::statuses(Presets::DEFAULT_STATUSES)),
			];
		}

	/**
	 * Where a copy of the project may go (C2 plan section 11): the top level
	 * when the person may start projects there (not while acting for
	 * someone, as create()), and every project they may add sub-projects to
	 * that is not archived. The original's own place is marked. 404 for a
	 * project the person may not see; archived ones may be copied (as
	 * templates).
	 *
	 * @return list<array{id:?int, name:string, depth:int, current:bool}>
	 */
	public function copyTargets(int $id): array
		{
		$this->requireProject('project.view', $id);

		$tree = $this->engine->projects();
		$out  = [];

		if ($this->siteCan('projects.create') && $this->actingFor() === null)
			{
			$out[] = ['id' => null, 'name' => '(top level)', 'depth' => 0, 'current' => $tree[$id]['parentId'] === null];
			}

		foreach (ProjectStore::inOrder($tree, $this->visibleIds()) as $p)
			{
			if (ProjectTree::firstWith($tree, $p['id'], 'archivedAt') !== null || !$this->can('project.edit', $p['id']))
				{
				continue;
				}

			$out[] = ['id' => $p['id'], 'name' => $p['name'], 'depth' => $p['depth'] + 1, 'current' => $tree[$id]['parentId'] === $p['id']];
			}

		return $out;
		}

	/**
	 * What the Copy page offers (C2 plan section 11; Q15 C): where it may
	 * go, how many sub-projects and items come along with everything ticked,
	 * whether members may be copied, and the day a date shift starts from:
	 * the project's start date, else the earliest date in what is copied.
	 *
	 * @return array{name:string, archived:bool, targets:list<array{id:?int, name:string, depth:int, current:bool}>, subprojects:int, items:int, files:?int, canMembers:bool, anchor:?string, anchorFrom:?string, max:int}
	 */
	public function copyOptions(int $id): array
		{
		$targets = $this->copyTargets($id);
		$plan    = $this->copyPlan($id, true, true, $this->zone());

		return [
			'name'        => (string) $plan['tree'][$id]['name'],
			'archived'    => ProjectTree::firstWith($plan['tree'], $id, 'archivedAt') !== null,
			'targets'     => $targets,
			'subprojects' => count($plan['projects']) - 1,
			'items'       => $plan['itemCount'],
			// C4: how many files come along with everything ticked; null: no Files box.
			'files'       => $this->files === null ? null : $this->files->count(...self::fileSources($this->fileProjects($plan['projects']), $plan['items'])),
			'canMembers'  => $this->can('members.view', $id),
			'anchor'      => $plan['anchor'],
			'anchorFrom'  => $plan['anchorFrom'],
			'max'         => self::COPY_MAX_ITEMS,
			];
		}

	// ============================================================ changes

	/**
	 * A new project. $input: name, description, start_on, due_on, priority,
	 * color, visibility; levels (list of {name, plural}) and statuses (list
	 * of {label, tone}), or level_preset / status_preset keys. Missing
	 * levels and statuses come from the parent (a copy) or the defaults.
	 *
	 * tag_preset (C5, P-2 A): a Presets::tagSets() key, 'none', or '' for a
	 * copy of the parent's list (a sub-project only; also what a sub-project
	 * gets when the field is missing). A top-level project with no choice
	 * starts with none.
	 *
	 * $toolCreatorId: for bin tools only (a page's creator is the person
	 * making the request); the creator of a top-level project becomes Lead.
	 *
	 * kind (M1 Part 13 step 23b; P13-Q2 A, Q3 A): a kind of a module on here
	 * ("New Course", the same permission as "New project"), '' for a plain
	 * project, or left out: then a sub-project starts with its parent's kind
	 * and a top-level one is plain. The parent's own kind is always allowed,
	 * even while its module is off. With a kind other than the parent's and
	 * no level names given, the project starts with the kind's; a
	 * level_preset of 'kind:<name>' picks them on the form.
	 *
	 * @param array<string,mixed> $input
	 */
	public function create(array $input, ?int $parentId, ?int $toolCreatorId = null): int
		{
		if ($toolCreatorId !== null && !$this->guard instanceof ToolAccess)
			{
			throw new \LogicException('Only a bin tool names the creator; a page creates as the person making the request.');
			}

		if ($parentId === null)
			{
			$this->siteRequire('projects.create');

			if ($this->actingFor() !== null)
				{
				throw new ProjectRefused('Stop acting for someone before starting a top-level ' . bfm_label('project', false, true) . '.');
				}
			}
		else
			{
			$this->requireProject('project.edit', $parentId);
			$this->mustBeWorkable($parentId, 'add sub-' . bfm_label('project', true, true) . ' to');
			}

		$fields     = $this->fields($input, true);
		$visibility = (string) ($input['visibility'] ?? 'members');

		if (!in_array($visibility, ['members', 'open'], true))
			{
			throw new ProjectRefused('Choose who can see it: ' . bfm_label('member', true, true) . ' only, or open.', ['visibility' => 'Choose ' . bfm_label('member', true, true) . ' only, or open.']);
			}

		$parentKind = $parentId === null ? null : ($this->engine->projects()[$parentId]['kind'] ?? null);
		$kind       = $this->kindInput($input, $parentKind);
		$setup      = $this->startingSetup($parentId);
		$levels     = $this->levelInput($input)
			?? ($kind !== null && $kind !== $parentKind ? $this->kinds()[$kind]['levels'] : $setup['levels']);
		$labels  = $this->statusInput($input) ?? $setup['statuses'];
		$tagSet  = $this->tagInput($input, $parentId);
		$creator = $toolCreatorId ?? $this->subjectId();
		// The creator becomes Lead of a top-level project (nobody else is in
		// it). On a page, a sub-project's members come from its parent; a bin
		// tool's named creator is made Lead there too, as B3's add-project did.
		$lead    = ($parentId === null || $toolCreatorId !== null) ? $this->roles->idForKey('lead') : null;

		if ($parentId === null && $lead === null && $creator !== null)
			{
			throw new ProjectRefused('The starting Lead role has been deleted, so the new ' . bfm_label('project', false, true) . ' would have no one in it. Ask an administrator.');
			}

		return $this->change(function () use ($fields, $parentId, $visibility, $levels, $labels, $tagSet, $creator, $lead, $kind): int
			{
			$name = (string) $fields['name'];
			unset($fields['name']);

			$id = $this->projects->create($name, $parentId, $creator, $visibility, $fields, $kind);
			$this->levels->replace($id, $levels);
			$this->statuses->replace($id, array_map(static fn (array $s): array => ['id' => null, 'label' => $s['label'], 'tone' => $s['tone']], $labels));

			// C5 (Q2 C, P-2 A): the starting tag list. Without a creator (a
			// bin tool naming none) or TagService (bin tools), none.
			$tags = [];

			if ($tagSet !== Presets::NO_TAGS && $this->tags !== null && $creator !== null)
				{
				$tags = $this->tags->startList($id, $tagSet === '' ? null : $tagSet, $parentId, $creator);
				}

			$this->log()->record('project.created', 'project', $id, $id, [
				'name'       => $name,
				'parent'     => $parentId,
				'visibility' => $visibility,
				'levels'     => array_column($levels, 'name'),
				'statuses'   => array_column($labels, 'label'),
				'tags'       => $tags,
				'kind'       => $kind,
				], $name);

			if ($creator !== null && $lead !== null)
				{
				$this->members->setMember($id, $creator, $lead, 'added', $this->actorId());
				$this->log()->record('member.added', 'user', $creator, $id, ['project' => $name, 'role' => 'Lead']);
				}

			return $id;
			});
		}

	/**
	 * Changes details (name, description, dates, priority, color).
	 *
	 * @param array<string,mixed> $input
	 * @return bool false when nothing changed
	 */
	public function update(int $id, array $input): bool
		{
		$this->requireProject('project.edit', $id);
		$this->mustBeWorkable($id, 'change');

		$p      = $this->mustFind($id);
		$fields = $this->fields($input, false);
		$diff   = [];

		foreach ($fields as $k => $v)
			{
			$old = match ($k)
				{
				'start_on'    => $p['startOn'],
				'due_on'      => $p['dueOn'],
				default       => $p[$k] ?? null,
				};

			if ($old !== $v)
				{
				$diff[$k] = $k === 'description'
					? ['changed' => true, 'from_length' => mb_strlen((string) $old, 'UTF-8'), 'to_length' => mb_strlen((string) $v, 'UTF-8')]
					: ['from' => $old, 'to' => $v];
				}
			}

		$start = array_key_exists('start_on', $fields) ? $fields['start_on'] : $p['startOn'];
		$due   = array_key_exists('due_on', $fields) ? $fields['due_on'] : $p['dueOn'];

		if ($start !== null && $due !== null && $due < $start)
			{
			throw new ProjectRefused('The due date is before the start date.', ['due_on' => 'Due date is before the start date.']);
			}

		if ($diff === [])
			{
			return false;
			}

		$changed = array_intersect_key($fields, $diff);

		return $this->change(function () use ($id, $changed, $diff): bool
			{
			$this->projects->update($id, $changed);
			$this->log()->record('project.updated', 'project', $id, $id, $diff);

			return true;
			});
		}

	/** Sets the status to one of the project's own labels, or none. */
	public function setStatus(int $id, ?int $statusId): bool
		{
		$this->requireProject('project.edit', $id);
		$this->mustBeWorkable($id, 'change the status of');

		$p     = $this->mustFind($id);
		$label = null;

		if ($statusId !== null)
			{
			foreach ($this->statuses->forProject($id) as $s)
				{
				if ($s['id'] === $statusId)
					{
					$label = $s['label'];
					}
				}

			if ($label === null)
				{
				throw new ProjectRefused('That status is not one of this ' . bfm_label('project', false, true) . '\'s.');
				}
			}

		if ($p['statusId'] === $statusId)
			{
			return false;
			}

		return $this->change(function () use ($id, $statusId, $label): bool
			{
			$this->projects->setStatus($id, $statusId, $this->subjectId());
			$this->log()->record('project.status_set', 'project', $id, $id, ['status' => $label], $this->nameFor($id));

			return true;
			});
		}

	/**
	 * Level names and status labels together (the setup page). A status
	 * label keeps its id when kept or renamed; one removed clears the
	 * status of this project if it was the one in use.
	 *
	 * C2 (plan section 4): a level name cannot be removed while items are at
	 * that level, the bin included (a restore would bring back items at a
	 * level the project no longer names). Renaming is labels only.
	 *
	 * @param array<string,mixed> $input levels, statuses (with id)
	 */
	public function setSetup(int $id, array $input): void
		{
		$this->requireProject('project.edit', $id);
		$this->mustBeWorkable($id, 'change the setup of');

		$levels = $this->levelInput($input) ?? throw new ProjectRefused('Give at least one level name.', ['levels' => 'Give at least one level name.']);
		$labels = $this->statusInput($input, true) ?? throw new ProjectRefused('Give at least one status label.', ['statuses' => 'Give at least one status label.']);

		$this->change(function () use ($id, $levels, $labels): void
			{
			$before = array_column($this->levels->forProject($id), 'name');

			$this->mustKeepUsedLevels($id, $levels);
			$this->levels->replace($id, $levels);
			$changes = $this->statuses->replace($id, $labels);

			$this->log()->record('project.setup_changed', 'project', $id, $id, [
				'levels_from'     => $before,
				'levels_to'       => array_column($levels, 'name'),
				'statuses_added'  => $changes['added'],
				'statuses_renamed'=> $changes['renamed'],
				'statuses_removed'=> $changes['removed'],
				]);
			});
		}

	/**
	 * C2 (plan section 4): a level name cannot be removed while items are at
	 * that level, the bin included. Refuses, naming each, when $levels would
	 * drop one (setSetup(), and setKind() with the kind's level names).
	 *
	 * @param list<array{name:string, plural:string}> $levels
	 */
	private function mustKeepUsedLevels(int $id, array $levels): void
		{
		$inUse   = $this->items->countByLevel($id);
		$blocked = [];

		foreach ($this->levels->forProject($id) as $l)
			{
			if ($l['depth'] > count($levels) && ($inUse[$l['depth']] ?? 0) > 0)
				{
				$n         = $inUse[$l['depth']];
				$blocked[] = "Level {$l['depth']}, {$l['name']}, has {$n} " . bfm_label('item', $n !== 1, true);
				}
			}

		if ($blocked !== [])
			{
			$why = implode('; ', $blocked) . ' (the bin counts). Move or delete them for good first.';
			throw new ProjectRefused($why, ['levels' => $why]);
			}
		}

	/**
	 * Marks the project done, with every open project beneath it (Q5 A), and
	 * every open item in each of them (C2 P-1 A), recorded as this project's
	 * click so reopen() reverses exactly that.
	 */
	public function complete(int $id): int
		{
		$this->requireProject('project.edit', $id);
		$this->mustBeWorkable($id, 'complete');

		if ($this->mustFind($id)['completedAt'] !== null)
			{
			throw new ProjectRefused('This ' . bfm_label('project', false, true) . ' is already done.');
			}

		$tree = $this->engine->projects();
		$ids  = $this->completeTargets($tree, $id);

		return $this->change(function () use ($id, $ids, $tree): int
			{
			$n     = $this->projects->complete($ids, $this->subjectId(), $id);
			$items = $this->items->complete($this->items->openIn($ids), $this->subjectId(), null, $id);
			$this->log()->record('project.completed', 'project', $id, $id, ['projects' => $this->names($tree, $ids), 'items' => $items], $this->nameFor($id));

			return $n;
			});
		}

	/**
	 * Reopens the project and what the same Complete click completed beneath
	 * it. A sub-project completed on its own stays done.
	 */
	public function reopen(int $id): int
		{
		$this->requireProject('project.edit', $id);
		$this->mustBeWorkable($id, 'reopen');

		if ($this->mustFind($id)['completedAt'] === null)
			{
			throw new ProjectRefused('This ' . bfm_label('project', false, true) . ' is not marked done.');
			}

		$tree = $this->engine->projects();
		$ids  = $this->reopenTargets($tree, $id);

		$clicks = array_values(array_filter([$id, $tree[$id]['completedWithId']], static fn ($v): bool => $v !== null));

		return $this->change(function () use ($id, $ids, $tree, $clicks): int
			{
			$n     = $this->projects->reopen($ids);
			$items = $this->items->reopen($this->items->doneByProjectClicks($clicks, $ids));
			$this->log()->record('project.reopened', 'project', $id, $id, ['projects' => $this->names($tree, $ids), 'items' => $items], $this->nameFor($id));

			return $n;
			});
		}

	public function archive(int $id): void
		{
		$this->requireProject('project.edit', $id);

		$tree = $this->engine->projects();
		$in   = ProjectTree::firstWith($tree, $id, 'archivedAt');

		if ($in !== null)
			{
			throw new ProjectRefused($in === $id
				? 'This ' . bfm_label('project', false, true) . ' is already archived.'
				: 'This ' . bfm_label('project', false, true) . ' is already archived, with "' . $tree[$in]['name'] . '".');
			}

		$beneath = ProjectTree::beneath($tree, $id);

		$this->change(function () use ($id, $tree, $beneath): void
			{
			$this->projects->setArchived($id, true, $this->subjectId());
			$this->log()->record('project.archived', 'project', $id, $id, ['with' => $this->names($tree, $beneath)], $this->nameFor($id));
			});
		}

	public function unarchive(int $id): void
		{
		$this->requireProject('project.edit', $id);

		$tree = $this->engine->projects();

		if ($tree[$id]['archivedAt'] === null)
			{
			$in = ProjectTree::firstWith($tree, $id, 'archivedAt');

			throw new ProjectRefused($in === null
				? 'This ' . bfm_label('project', false, true) . ' is not archived.'
				: 'This ' . bfm_label('project', false, true) . ' is archived with "' . $tree[$in]['name'] . '". Unarchive that to bring both back.');
			}

		$above = $tree[$id]['parentId'] === null ? null : ProjectTree::firstWith($tree, $tree[$id]['parentId'], 'archivedAt');

		if ($above !== null)
			{
			throw new ProjectRefused('It is inside "' . $tree[$above]['name'] . '", which is archived too. Unarchive that first.');
			}

		$this->change(function () use ($id): void
			{
			$this->projects->setArchived($id, false, null);
			$this->log()->record('project.unarchived', 'project', $id, $id, [], $this->nameFor($id));
			});
		}

	/** Into the bin, with everything beneath it (Q4 B, Q5 A). */
	public function delete(int $id): void
		{
		$this->requireProject('project.delete', $id);

		$tree = $this->engine->projects();

		if (ProjectTree::firstWith($tree, $id, 'deletedAt') !== null)
			{
			throw new ProjectRefused('This ' . bfm_label('project', false, true) . ' is already in the bin.');
			}

		$beneath = ProjectTree::beneath($tree, $id);

		$this->change(function () use ($id, $tree, $beneath): void
			{
			$this->projects->setDeleted($id, true, $this->subjectId());
			$this->log()->record('project.deleted', 'project', $id, $id, [
				'name' => $tree[$id]['name'],
				'with' => $this->names($tree, $beneath),
				]);
			});
		}

	/**
	 * Out of the bin, with everything that went in with it. Only the
	 * project that was binned can be restored (P-3 A).
	 */
	public function restore(int $id): void
		{
		$this->requireProject('project.delete', $id);

		$tree = $this->engine->projects();

		if ($tree[$id]['deletedAt'] === null)
			{
			$in = ProjectTree::firstWith($tree, $id, 'deletedAt');

			throw new ProjectRefused($in === null
				? 'This ' . bfm_label('project', false, true) . ' is not in the bin.'
				: 'It went to the bin with "' . $tree[$in]['name'] . '". Restore that to bring it back.');
			}

		$above = $tree[$id]['parentId'] === null ? null : ProjectTree::firstWith($tree, $tree[$id]['parentId'], 'deletedAt');

		if ($above !== null)
			{
			throw new ProjectRefused('It is inside "' . $tree[$above]['name'] . '", which is in the bin too. Restore that first.');
			}

		$this->change(function () use ($id, $tree): void
			{
			$this->projects->setDeleted($id, false, null);
			$this->log()->record('project.restored', 'project', $id, $id, ['with' => $this->names($tree, ProjectTree::beneath($tree, $id))]);
			});
		}

	/**
	 * Removes a binned project for good, now (P-2 A: settings.manage only).
	 * $typedName must match the project's name, as the confirm page asks.
	 *
	 * @return int projects removed
	 */
	public function purgeNow(int $id, string $typedName): int
		{
		$this->siteRequire('settings.manage');

		$tree = $this->engine->projects();

		if (!isset($tree[$id]))
			{
			throw new NotFound();
			}

		if ($tree[$id]['deletedAt'] === null)
			{
			throw new ProjectRefused('Only ' . bfm_label('project', true, true) . ' in the bin can be deleted for good.');
			}

		$above = $tree[$id]['parentId'] === null ? null : ProjectTree::firstWith($tree, $tree[$id]['parentId'], 'deletedAt');

		if ($above !== null)
			{
			throw new ProjectRefused('It is inside "' . $tree[$above]['name'] . '", which is in the bin too. Delete that for good instead.');
			}

		if (trim($typedName) !== $tree[$id]['name'])
			{
			throw new ProjectRefused('Type the ' . bfm_label('project', false, true) . '\'s name exactly to confirm.', ['confirm_name' => 'The name does not match.']);
			}

		$accountId = $this->accountId();

		return $this->change(function () use ($id, $accountId): int
			{
			$removed = $this->purger->purgeTree($accountId, $id);

			foreach ($removed as $r)
				{
				$this->log()->record('project.purged', 'project', $r['id'], $r['id'], ['name' => $r['name'], 'parent' => $r['parentId'], 'items' => $r['items'], 'how' => 'deleted for good']);
				}

			return count($removed);
			});
		}

	/**
	 * Moves the project (Q6 A). $fingerprint is the review's: when who can
	 * see what has changed since the review, the move is refused and the
	 * page shows the review again. Tools pass null to skip the review.
	 */
	public function move(int $id, ?int $newParentId, ?string $fingerprint): void
		{
		$review = $this->moveReview($id, $newParentId);

		if ($fingerprint !== null && !hash_equals($review['fingerprint'], $fingerprint))
			{
			throw new ProjectRefused('Who can see this ' . bfm_label('project', false, true) . ' has changed since the review. Check the review again.');
			}

		$tree    = $this->engine->projects();
		$subtree = array_merge([$id], ProjectTree::beneath($tree, $id));

		$this->change(function () use ($id, $newParentId, $subtree, $review): void
			{
			$this->projects->setParent($id, $newParentId);
			$this->projects->ownCompletions($subtree);
			$this->items->ownProjectCompletions($subtree);
			$this->log()->record('project.moved', 'project', $id, $id, [
				'from'   => $review['from'],
				'to'     => $review['to'],
				'gains'  => $review['gains'],
				'losses' => $review['losses'],
				]);
			});
		}

	/**
	 * Copies a project (C2 plan section 11; C1 Q13 B, Q15 C) into $parentId
	 * (null: the top level). $input: name; subprojects, items, members
	 * (true to take them); dates 'shift', 'clear' or 'keep'; new_start (a
	 * day, for shift).
	 *
	 * Always copied: details (description, priority, color, visibility),
	 * level names and status labels. Never: the status chosen, done marks,
	 * "archived", comments (C3), files (C4), the bin, the log. Sub-projects
	 * and items only where the person may see them. An assignee is kept only
	 * when they can see the new project's items: with members off, at the top
	 * level that is only the person copying. Members: each copied project's
	 * own rows (member with its role, or removed), never a lifted Limit.
	 *
	 * A shift moves every date by the days between the start day (see
	 * copyOptions) and new_start; a due moment moves on the person's clock.
	 * With nothing dated, a shift changes nothing.
	 *
	 * One transaction, one project.copied log row. Returns the copy's id.
	 *
	 * @param array<string,mixed> $input
	 */
	public function copy(int $id, ?int $parentId, array $input): int
		{
		$this->requireProject('project.view', $id);

		if ($this->assignees === null)
			{
			throw new \LogicException('Copy project needs the AssigneeStore.'); // word: for developers
			}

		$withSub     = ($input['subprojects'] ?? false) === true;
		$withItems   = ($input['items'] ?? false) === true;
		$withMembers = ($input['members'] ?? false) === true;
		$withFiles   = ($input['files'] ?? false) === true && $this->files !== null;
		$mode        = (string) ($input['dates'] ?? 'shift');
		$name        = trim(preg_replace('/\s+/u', ' ', (string) ($input['name'] ?? '')) ?? '');
		$errors      = [];

		if ($name === '')
			{
			$errors['name'] = 'Give the copy a name.';
			}
		elseif (mb_strlen($name, 'UTF-8') > self::NAME_MAX)
			{
			$errors['name'] = 'At most ' . self::NAME_MAX . ' characters.';
			}

		if (!in_array($mode, ['shift', 'clear', 'keep'], true))
			{
			$errors['dates'] = 'Choose what happens to the dates.';
			}

		// Where it goes: the rights making a project there needs (create()).
		if ($parentId === null)
			{
			$this->siteRequire('projects.create');

			if ($this->actingFor() !== null)
				{
				throw new ProjectRefused('Stop acting for someone before starting a top-level ' . bfm_label('project', false, true) . '.');
				}
			}
		else
			{
			$this->requireProject('project.edit', $parentId);
			$this->mustBeWorkable($parentId, 'add a copy to');
			}

		if ($withMembers && !$this->can('members.view', $id))
			{
			$errors['members'] = 'You cannot see this ' . bfm_label('project', false, true) . '\'s ' . bfm_label('member', true, true) . ', so they cannot be copied.';
			}
		elseif ($withMembers && $parentId !== null && !$this->can('members.manage', $parentId))
			{
			$errors['members'] = 'Copying ' . bfm_label('member', true, true) . ' into "' . $this->engine->projects()[$parentId]['name'] . '" needs "Manage ' . bfm_label('member', true, true, 0) . '" there.';
			}

		$zone = $this->zone();
		$plan = $this->copyPlan($id, $withSub, $withItems, $zone);

		if ($plan['itemCount'] > self::COPY_MAX_ITEMS)
			{
			throw new ProjectRefused('This would copy ' . number_format($plan['itemCount']) . ' ' . bfm_label('item', true, true) . '; at most ' . number_format(self::COPY_MAX_ITEMS)
				. ' can be copied at once. Copy it without its ' . bfm_label('item', true, true) . ', or its sub-' . bfm_label('project', true, true) . ' one at a time.');
			}

		$shift = 0;

		if ($mode === 'shift' && $plan['anchor'] !== null)
			{
			$new = trim((string) ($input['new_start'] ?? ''));
			$to  = \DateTimeImmutable::createFromFormat('!Y-m-d', $new, new \DateTimeZone('UTC'));

			if ($to === false || $to->format('Y-m-d') !== $new)
				{
				$errors['new_start'] = 'Pick the new start date.';
				}
			else
				{
				$shift = (int) (new \DateTimeImmutable($plan['anchor'], new \DateTimeZone('UTC')))->diff($to)->format('%r%a');
				}
			}

		if ($errors !== [])
			{
			throw new ProjectRefused('Please correct the marked fields.', $errors);
			}

		$creator = $this->subjectId();
		$lead    = $parentId === null ? $this->roles->idForKey('lead') : null;

		if ($parentId === null && $lead === null && $creator !== null)
			{
			throw new ProjectRefused('The starting Lead role has been deleted, so the copy would have no one in it. Ask an administrator.');
			}

		$source = (string) $plan['tree'][$id]['name'];

		return $this->change(function () use ($plan, $id, $parentId, $name, $withMembers, $withFiles, $mode, $shift, $zone, $creator, $lead, $source): int
			{
			$done = $this->copyRun($plan, $id, $parentId, $name, $withMembers, $mode, $shift, $zone, $creator, $lead, $withFiles);

			$this->log()->record('project.copied', 'project', $done['id'], $done['id'], [
				'from'              => $source,
				'from_id'           => $id,
				'name'              => $name,
				'parent'            => $parentId,
				'projects'          => $done['projects'],
				'items'             => $done['items'],
				'assignees_kept'    => $done['kept'],
				'assignees_dropped' => $done['dropped'],
				'members'           => $done['members'],
				'files'             => $done['files'],
				'folders'           => $done['folders'],
				'tags'              => $done['tags'],
				'tag_links'         => $done['tagLinks'],
				'dates'             => $mode,
				'shift_days'        => $shift,
				]);

			return $done['id'];
			});
		}

	// ============================================================ helpers

	/**
	 * What a copy takes (C2 plan section 11): the project and, with
	 * $withSub, every project beneath it the person may see whose parent is
	 * taken too (reading order, so parents come first); with $withItems,
	 * the items outside the bin of each one where the person may see items.
	 * And the day a shift starts from: the project's start date, else the
	 * earliest date in what is taken (a due moment counts as its day in
	 * $zone), else none.
	 *
	 * @return array{tree:array<int, array<string,mixed>>, projects:list<int>, items:array<int, array<int, array<string,mixed>>>, itemCount:int, anchor:?string, anchorFrom:?string}
	 */
	private function copyPlan(int $id, bool $withSub, bool $withItems, \DateTimeZone $zone): array
		{
		$tree    = $this->engine->projects();
		$visible = array_flip($this->visibleIds());
		$ids     = [$id];
		$taken   = [$id => true];

		if ($withSub)
			{
			foreach (ProjectStore::inOrder($tree) as $p)
				{
				if ($p['id'] !== $id && $p['parentId'] !== null && isset($taken[$p['parentId']]) && isset($visible[$p['id']]))
					{
					$taken[$p['id']] = true;
					$ids[]           = $p['id'];
					}
				}
			}

		$items = [];
		$count = 0;

		if ($withItems)
			{
			foreach ($ids as $p)
				{
				if (!$this->can('item.view', $p))
					{
					continue;
					}

				$rows = $this->items->forProject($p);

				if ($rows !== [])
					{
					$items[$p] = $rows;
					$count    += count($rows);
					}
				}
			}

		$anchor = $tree[$id]['startOn'];
		$from   = $anchor === null ? null : 'start';

		if ($anchor === null)
			{
			$days = [];

			foreach ($ids as $p)
				{
				$days[] = $tree[$p]['startOn'];
				$days[] = $tree[$p]['dueOn'];
				}

			foreach ($items as $rows)
				{
				foreach ($rows as $i)
					{
					$days[] = $i['startOn'];
					$days[] = ItemDates::dueDay($i['dueOn'], $i['dueAt'], $zone);
					}
				}

			$days = array_values(array_filter($days, static fn (?string $d): bool => $d !== null));

			if ($days !== [])
				{
				$anchor = min($days);
				$from   = 'earliest';
				}
			}

		return ['tree' => $tree, 'projects' => $ids, 'items' => $items, 'itemCount' => $count, 'anchor' => $anchor, 'anchorFrom' => $from];
		}

	/**
	 * Writes a copy planned by copyPlan(), inside copy()'s transaction.
	 *
	 * @param array<string,mixed> $plan
	 * @return array{id:int, projects:int, items:int, kept:int, dropped:int, members:int, files:int, folders:int, tags:int, tagLinks:int}
	 */
	private function copyRun(array $plan, int $sourceId, ?int $parentId, string $name, bool $withMembers, string $mode, int $shift, \DateTimeZone $zone, ?int $creator, ?int $lead, bool $withFiles = false): array
		{
		$utc  = new \DateTimeZone('UTC');
		$step = sprintf('%+d days', $shift);

		$day = static function (?string $d) use ($mode, $utc, $step): ?string
			{
			if ($d === null || $mode === 'clear')
				{
				return null;
				}

			return $mode === 'keep' ? $d : (new \DateTimeImmutable($d, $utc))->modify($step)->format('Y-m-d');
			};

		// A due moment moves by whole days on the person's own clock, so
		// 11:59 PM stays 11:59 PM across a change of daylight saving time.
		$moment = static function (?string $d) use ($mode, $utc, $step, $zone): ?string
			{
			if ($d === null || $mode === 'clear')
				{
				return null;
				}

			return $mode === 'keep' ? $d
				: (new \DateTimeImmutable($d, $utc))->setTimezone($zone)->modify($step)->setTimezone($utc)->format('Y-m-d H:i:s');
			};

		$actor    = $this->actorId();
		$now      = $this->projects->now();
		$defaults = $this->startingSetup(null);
		$map      = [];

		foreach ($plan['projects'] as $p)
			{
			$src = $this->mustFind($p);
			$top = $p === $sourceId;
			// M1 Part 13 step 23b: each copy keeps its original's kind, as its
			// level names (a Course copied is a Course; the module's rows are not
			// copied, so it starts empty).
			$new = $this->projects->create($top ? $name : $src['name'], $top ? $parentId : $map[$src['parentId']], $creator, $src['visibility'], [
				'description' => $src['description'] === '' ? null : $src['description'],
				'start_on'    => $day($src['startOn']),
				'due_on'      => $day($src['dueOn']),
				'priority'    => $src['priority'],
				'color'       => $src['color'],
				], $src['kind']);

			$levels = array_map(static fn (array $l): array => ['name' => $l['name'], 'plural' => $l['plural']], $this->levels->forProject($p));
			$labels = array_map(static fn (array $s): array => ['id' => null, 'label' => $s['label'], 'tone' => $s['tone']], $this->statuses->forProject($p));

			// A project made before C1 may have none: the defaults, as create().
			$this->levels->replace($new, $levels !== [] ? $levels : $defaults['levels']);
			$this->statuses->replace($new, $labels !== [] ? $labels : $defaults['statuses']);

			$map[$p] = $new;
			}

		$copy    = $map[$sourceId];
		$members = 0;

		if ($parentId === null && $creator !== null && $lead !== null)
			{
			$this->members->setMember($copy, $creator, $lead, 'added', $actor);
			}

		if ($withMembers)
			{
			foreach ($plan['projects'] as $p)
				{
				foreach ($this->members->forProject($p) as $uid => $m)
					{
					// The person copying stays Lead of a top-level copy.
					if ($parentId === null && $p === $sourceId && $uid === $creator)
						{
						continue;
						}

					$facts = $this->engine->facts($uid);

					if ($facts === null || !$facts['active'])
						{
						continue;
						}

					if ($m['state'] === 'member' && $m['roleId'] !== null)
						{
						$this->members->setMember($map[$p], $uid, $m['roleId'], 'added', $actor);
						}
					elseif ($m['state'] === 'removed')
						{
						$this->members->setRemoved($map[$p], $uid, $actor);
						}
					else
						{
						continue;
						}

					$members++;
					}
				}
			}

		// Who may be assigned is read from the copies as they now stand.
		$this->engine->forget();

		$itemMap = [];
		$items   = 0;
		$kept    = 0;
		$dropped = 0;

		foreach ($plan['items'] as $p => $rows)
			{
			$notes  = $this->items->notesFor($p);
			$assign = $this->assignees?->forItems(array_keys($rows)) ?? [];

			// forProject() is in level order, so a parent is always made first.
			foreach ($rows as $iid => $i)
				{
				$parent = $i['parentId'] === null ? null
					: ($itemMap[$i['parentId']] ?? throw new \LogicException("Copy: item {$iid}'s parent was not copied first.")); // word: for developers

				$newId = $this->items->insertCopy([
					'project_id'    => $map[$p],
					'parent_id'     => $parent,
					'level'         => $i['level'],
					'title'         => $i['title'],
					'notes'         => $notes[$iid] ?? null,
					'start_on'      => $day($i['startOn']),
					'due_on'        => $day($i['dueOn']),
					'due_at'        => $moment($i['dueAt']),
					'priority'      => $i['priority'],
					'position'      => $i['position'],
					'created_by_id' => $creator,
					], $now);

				$itemMap[$iid] = $newId;
				$items++;

				$who = [];

				foreach ($assign[$iid] ?? [] as $a)
					{
					if ($this->engine->allows($a['userId'], 'item.view', $map[$p]))
						{
						$who[] = $a['userId'];
						}
					else
						{
						$dropped++;
						}
					}

				if ($who !== [])
					{
					$this->assignees?->addToNew($newId, $who, $creator, $now);
					$kept += count($who);
					}
				}
			}

		// C4 (Q5 B): files, from the projects where the person sees files;
		// files on items only for the items copied above.
		$files = ['files' => 0, 'folders' => 0, 'map' => []];

		if ($withFiles && $this->files !== null)
			{
			[$fromProjects, $fromItems] = self::fileSources($this->fileProjects($plan['projects']), $plan['items']);
			$files = $this->files->copy(
				array_intersect_key($map, array_flip($fromProjects)),
				array_intersect_key($itemMap, array_flip($fromItems)),
				);
			}

		// C5 (Q2 C): every copied project gets its source's tag list (where
		// the person may see tags); copied items and files keep their tags.
		$tags = $this->tags?->copyInto($map, $itemMap, $files['map'], $creator) ?? ['tags' => 0, 'links' => 0];

		return ['id' => $copy, 'projects' => count($map), 'items' => $items, 'kept' => $kept, 'dropped' => $dropped, 'members' => $members,
			'files' => $files['files'], 'folders' => $files['folders'], 'tags' => $tags['tags'], 'tagLinks' => $tags['links']];
		}

	/**
	 * Of the projects a copy takes, those where the person may see files
	 * (file.view): only their files are copied.
	 *
	 * @param list<int> $projects
	 * @return list<int>
	 */
	private function fileProjects(array $projects): array
		{
		return array_values(array_filter($projects, fn (int $p): bool => $this->can('file.view', $p)));
		}

	/**
	 * What FileCopier takes: those projects, and the items in them that the
	 * plan copies.
	 *
	 * @param list<int>                                  $projects
	 * @param array<int, array<int, array<string,mixed>>> $items    copyPlan()'s items
	 * @return array{0:list<int>, 1:list<int>}
	 */
	private static function fileSources(array $projects, array $items): array
		{
		$ids = [];

		foreach ($projects as $p)
			{
			foreach (array_keys($items[$p] ?? []) as $iid)
				{
				$ids[] = (int) $iid;
				}
			}

		return [$projects, $ids];
		}

	/** The person's zone, else the account's; UTC for a tool (as ItemService). */
	private function zone(): \DateTimeZone
		{
		$me = $this->subjectId();

		return new \DateTimeZone($me === null ? 'UTC' : $this->access->timezone($me));
		}

	/**
	 * The open projects a Complete click on $id reaches: $id, and every
	 * project beneath it not done yet, skipping anything archived or binned
	 * on its own (and what is beneath that).
	 *
	 * @param array<int, array<string,mixed>> $tree
	 * @return list<int>
	 */
	private function completeTargets(array $tree, int $id): array
		{
		$out = [$id];

		foreach (ProjectTree::beneath($tree, $id) as $p)
			{
			$stop = false;

			foreach (ProjectTree::upward($tree, $p) as $up)
				{
				if ($up === $id)
					{
					break;
					}

				if ($tree[$up]['archivedAt'] !== null || $tree[$up]['deletedAt'] !== null)
					{
					$stop = true;
					break;
					}
				}

			if (!$stop && $tree[$p]['completedAt'] === null)
				{
				$out[] = $p;
				}
			}

		return $out;
		}

	/**
	 * What a reopen of $id reaches: $id, and every project beneath it that
	 * the same click completed (the click on $id, or the one above that
	 * completed $id too).
	 *
	 * @param array<int, array<string,mixed>> $tree
	 * @return list<int>
	 */
	private function reopenTargets(array $tree, int $id): array
		{
		$clicks = array_values(array_filter([$id, $tree[$id]['completedWithId']], static fn ($v): bool => $v !== null));
		$out    = [$id];

		foreach (ProjectTree::beneath($tree, $id) as $p)
			{
			if ($tree[$p]['completedAt'] !== null && in_array($tree[$p]['completedWithId'], $clicks, true))
				{
				$out[] = $p;
				}
			}

		return $out;
		}

	/** Refuses when the project or one above it is archived or in the bin. */
	private function mustBeWorkable(int $id, string $verb): void
		{
		$tree = $this->engine->projects();
		$bin  = ProjectTree::firstWith($tree, $id, 'deletedAt');

		if ($bin !== null)
			{
			throw new ProjectRefused("You cannot {$verb} " . bfm_label('project', true, true) . ' in the bin.');
			}

		$arch = ProjectTree::firstWith($tree, $id, 'archivedAt');

		if ($arch !== null)
			{
			throw new ProjectRefused($arch === $id
				? 'This ' . bfm_label('project', false, true) . " is archived. Unarchive it to {$verb} it."
				: 'This ' . bfm_label('project', false, true) . " is archived with \"{$tree[$arch]['name']}\". Unarchive that to {$verb} it.");
			}
		}

	/** Checks a move is allowed; throws otherwise (shared by review and move). */
	private function checkMove(int $id, ?int $newParentId): void
		{
		$this->requireProject('project.delete', $id);

		$tree = $this->engine->projects();

		if (ProjectTree::firstWith($tree, $id, 'deletedAt') !== null)
			{
			throw new ProjectRefused('Restore the ' . bfm_label('project', false, true) . ' from the bin before moving it.');
			}

		$old = $tree[$id]['parentId'];

		if ($old === $newParentId)
			{
			throw new ProjectRefused('The ' . bfm_label('project', false, true) . ' is already there.');
			}

		if ($old === null)
			{
			$this->siteRequire('projects.create');
			}
		elseif (!$this->can('project.edit', $old))
			{
			throw new Forbidden('You need to be able to change the ' . bfm_label('project', false, true) . ' it is in now.');
			}

		if ($newParentId === null)
			{
			$this->siteRequire('projects.create');
			return;
			}

		$this->requireProject('project.edit', $newParentId);

		if (ProjectTree::isSelfOrBeneath($tree, $id, $newParentId))
			{
			throw new ProjectRefused('It cannot be moved inside itself.');
			}

		$this->mustBeWorkable($newParentId, 'move ' . bfm_label('project', true, true) . ' into');
		}

	/**
	 * Checked details from a form. On create every field is read (name
	 * required); on update only the fields present.
	 *
	 * @param array<string,mixed> $input
	 * @return array<string,mixed> column => value
	 */
	private function fields(array $input, bool $create): array
		{
		$out    = [];
		$errors = [];
		$has    = static fn (string $k): bool => $create || array_key_exists($k, $input);

		if ($has('name'))
			{
			$name = trim(preg_replace('/\s+/u', ' ', (string) ($input['name'] ?? '')) ?? '');

			if ($name === '')
				{
				$errors['name'] = 'Give the ' . bfm_label('project', false, true) . ' a name.';
				}
			elseif (mb_strlen($name, 'UTF-8') > self::NAME_MAX)
				{
				$errors['name'] = 'At most ' . self::NAME_MAX . ' characters.';
				}

			$out['name'] = $name;
			}

		if ($has('description'))
			{
			$d = str_replace(["\r\n", "\r"], "\n", (string) ($input['description'] ?? ''));
			$n = mb_strlen($d, 'UTF-8');

			if ($n > Markdown::MAX_LENGTH)
				{
				$errors['description'] = 'At most ' . number_format(Markdown::MAX_LENGTH) . ' characters (this is ' . number_format($n) . ').';
				}

			$out['description'] = trim($d) === '' ? null : $d;
			}

		foreach (['start_on' => 'Start date', 'due_on' => 'Due date'] as $k => $label)
			{
			if (!$has($k))
				{
				continue;
				}

			$v = trim((string) ($input[$k] ?? ''));

			if ($v === '')
				{
				$out[$k] = null;
				continue;
				}

			$d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v, new \DateTimeZone('UTC'));

			if ($d === false || $d->format('Y-m-d') !== $v)
				{
				$errors[$k] = "{$label}: use a real date (year-month-day).";
				continue;
				}

			$out[$k] = $v;
			}

		if (($out['start_on'] ?? null) !== null && ($out['due_on'] ?? null) !== null && $out['due_on'] < $out['start_on'])
			{
			$errors['due_on'] = 'Due date is before the start date.';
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

		if ($has('color'))
			{
			$c = trim((string) ($input['color'] ?? ''));
			$c = $c === '' ? null : $c;

			if (!Presets::isColor($c))
				{
				$errors['color'] = 'Choose one of the listed colors.';
				}

			$out['color'] = $c;
			}

		if ($errors !== [])
			{
			throw new ProjectRefused('Please correct the marked fields.', $errors);
			}

		return $out;
		}

	/**
	 * "Start tags from" (C5 P-2 A): a Presets::tagSets() key, NO_TAGS, or
	 * '' for a copy of the parent's list. Missing: a sub-project copies its
	 * parent's, a top-level project starts with none. '' at the top level
	 * has no parent to copy, so it is none too.
	 *
	 * @param array<string,mixed> $input
	 */
	private function tagInput(array $input, ?int $parentId): string
		{
		$raw = isset($input['tag_preset']) && is_string($input['tag_preset']) ? $input['tag_preset'] : null;

		if ($raw === null || $raw === '')
			{
			return $parentId === null ? Presets::NO_TAGS : '';
			}

		if ($raw === Presets::NO_TAGS || Presets::tags($raw) !== null)
			{
			return $raw;
			}

		throw new ProjectRefused('Please correct the marked fields.', ['tag_preset' => 'Choose one of the choices shown.']);
		}

	/**
	 * Level names from a form: either level_preset (a key) or levels (up to
	 * four {name, plural}; blank rows dropped; a gap closes up). Null when
	 * neither is given.
	 *
	 * @param array<string,mixed> $input
	 * @return list<array{name:string, plural:string}>|null
	 */
	private function levelInput(array $input): ?array
		{
		if (isset($input['levels']) && is_array($input['levels']))
			{
			$out    = [];
			$errors = [];

			foreach ($input['levels'] as $row)
				{
				$name   = trim((string) (is_array($row) ? ($row['name'] ?? '') : ''));
				$plural = trim((string) (is_array($row) ? ($row['plural'] ?? '') : ''));

				if ($name === '')
					{
					continue;
					}

				$plural = $plural === '' ? $name . 's' : $plural;

				if (mb_strlen($name, 'UTF-8') > 50 || mb_strlen($plural, 'UTF-8') > 50)
					{
					$errors['levels'] = 'Level names are at most 50 characters.';
					}

				$out[] = ['name' => $name, 'plural' => $plural];
				}

			if (count($out) > ProjectLevelStore::MAX_DEPTH)
				{
				$errors['levels'] = 'At most ' . ProjectLevelStore::MAX_DEPTH . ' levels.';
				}

			if ($errors !== [])
				{
				throw new ProjectRefused('Please correct the level names.', $errors);
				}

			if ($out !== [])
				{
				return $out;
				}
			}

		if (isset($input['level_preset']) && (string) $input['level_preset'] !== '')
			{
			$key = (string) $input['level_preset'];

			// M1 Part 13 step 23b: a kind's own level names, for a kind on here.
			if (str_starts_with($key, self::KIND_LEVELS))
				{
				return $this->kinds()[substr($key, strlen(self::KIND_LEVELS))]['levels']
					?? throw new ProjectRefused('No such level set.', ['level_preset' => 'Choose one of the listed sets.']);
				}

			return Presets::levels($key)
				?? throw new ProjectRefused('No such level set.', ['level_preset' => 'Choose one of the listed sets.']);
			}

		return null;
		}

	/**
	 * The kind a new project is made with (see create()): its parent's when
	 * the form says nothing, null for '', otherwise a kind on here or the
	 * parent's own.
	 *
	 * @param array<string,mixed> $input
	 */
	private function kindInput(array $input, ?string $parentKind): ?string
		{
		if (!array_key_exists('kind', $input))
			{
			return $parentKind;
			}

		$kind = trim((string) $input['kind']);

		if ($kind === '')
			{
			return null;
			}

		if ($kind === $parentKind || isset($this->kinds()[$kind]))
			{
			return $kind;
			}

		throw new ProjectRefused('That kind of ' . bfm_label('project', false, true, 0) . ' is not available: its module is not on for this account.',
			['kind' => 'Choose one of the listed kinds.']);
		}

	/**
	 * Status labels from a form: status_preset (a key) or statuses (rows of
	 * {id?, label, tone}; blank labels dropped). Null when neither is given.
	 *
	 * @param array<string,mixed> $input
	 * @return list<array{id:?int, label:string, tone:string}>|null
	 */
	private function statusInput(array $input, bool $keepIds = false): ?array
		{
		if (isset($input['statuses']) && is_array($input['statuses']))
			{
			$out    = [];
			$seen   = [];
			$errors = [];

			foreach ($input['statuses'] as $row)
				{
				if (!is_array($row))
					{
					continue;
					}

				$label = trim(preg_replace('/\s+/u', ' ', (string) ($row['label'] ?? '')) ?? '');
				$tone  = (string) ($row['tone'] ?? '');
				$id    = $keepIds && isset($row['id']) && ctype_digit((string) $row['id']) ? (int) $row['id'] : null;

				if ($label === '')
					{
					continue;
					}

				if (mb_strlen($label, 'UTF-8') > 50)
					{
					$errors['statuses'] = 'Status labels are at most 50 characters.';
					}

				if (!Presets::isTone($tone))
					{
					$errors['statuses'] = 'Choose a tone for every label.';
					}

				$key = mb_strtolower($label, 'UTF-8');

				if (isset($seen[$key]))
					{
					$errors['statuses'] = "\"{$label}\" is listed twice.";
					}

				$seen[$key] = true;
				$out[]      = ['id' => $id, 'label' => $label, 'tone' => $tone];
				}

			if (count($out) > 12)
				{
				$errors['statuses'] = 'At most 12 status labels.';
				}

			if ($errors !== [])
				{
				throw new ProjectRefused('Please correct the status labels.', $errors);
				}

			if ($out !== [])
				{
				return $out;
				}
			}

		if (isset($input['status_preset']) && (string) $input['status_preset'] !== '')
			{
			$set = Presets::statuses((string) $input['status_preset'])
				?? throw new ProjectRefused('No such status set.', ['status_preset' => 'Choose one of the listed sets.']);

			return array_map(static fn (array $s): array => ['id' => null] + $s, $set);
			}

		return null;
		}

	/**
	 * @param array<string,mixed> $p a tree entry with depth
	 * @param array<int, array{id:int, projectId:int, label:string, tone:string, position:int}> $labels
	 * @param array<string, array{label:string}> $on the kinds on here (kinds())
	 * @return array{id:int, name:string, depth:int, parentId:?int, color:?string, priority:int, dueOn:?string, completed:bool, status:?array{label:string, tone:string}, kind:?string, kindLabel:?string}
	 */
	private static function row(array $p, array $labels, array $on = []): array
		{
		$s    = $p['statusId'] !== null && isset($labels[$p['statusId']]) ? $labels[$p['statusId']] : null;
		$kind = self::kindOn($p['kind'] ?? null, $on);

		return [
			'id'        => $p['id'],
			'name'      => $p['name'],
			'depth'     => (int) ($p['depth'] ?? 0),
			'parentId'  => $p['parentId'],
			'color'     => $p['color'],
			'priority'  => $p['priority'],
			'dueOn'     => $p['dueOn'],
			'completed' => $p['completedAt'] !== null,
			'status'    => $s === null ? null : ['label' => $s['label'], 'tone' => $s['tone']],
			'kind'      => $kind,
			'kindLabel' => $kind === null ? null : (string) $on[$kind]['label'],
			];
		}

	/**
	 * A stored kind as the person sees it (P13-Q6 A): the kind while its
	 * module is on here, null otherwise (a plain project, or one whose module
	 * is off).
	 *
	 * @param array<string,mixed> $on the kinds on here (kinds())
	 */
	private static function kindOn(?string $kind, array $on): ?string
		{
		return $kind !== null && isset($on[$kind]) ? $kind : null;
		}

	/**
	 * "Year 2026 › Math" using only the projects in $set (and $id itself):
	 * a parent the person may not see is left out, so a path never names a
	 * project they could not open. Someone added only to "Math" sees "Math".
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
	 * A project's name when it is in $set, else a phrase that names nothing.
	 *
	 * @param array<int, array<string,mixed>> $tree
	 * @param array<int, mixed> $set
	 */
	private static function nameAmong(array $tree, ?int $id, array $set): ?string
		{
		if ($id === null)
			{
			return null;
			}

		return isset($set[$id]) ? (string) $tree[$id]['name'] : 'the ' . bfm_label('project', false, true) . ' above it';
		}

	/**
	 * How many of $id's ancestors are in $set: its indent in a list that
	 * shows only those projects.
	 *
	 * @param array<int, array<string,mixed>> $tree
	 * @param array<int, mixed> $set
	 */
	private static function depthAmong(array $tree, int $id, array $set): int
		{
		$n = 0;

		foreach (ProjectTree::upward($tree, $id) as $p)
			{
			if ($p !== $id && isset($set[$p]))
				{
				$n++;
				}
			}

		return $n;
		}

	/**
	 * Projects whose names the bin pages may show this person: the ones they
	 * may see, and the ones in the bin they may restore.
	 *
	 * @param array<int, array<string,mixed>> $tree
	 * @return array<int, true>
	 */
	private function deletableSet(array $tree): array
		{
		$set = array_fill_keys($this->visibleIds(), true);

		foreach (array_keys($tree) as $p)
			{
			if (!isset($set[$p]) && $tree[$p]['deletedAt'] !== null && $this->can('project.delete', $p))
				{
				$set[$p] = true;
				}
			}

		return $set;
		}

	/**
	 * @param array<int, array<string,mixed>> $tree
	 * @param list<int> $ids
	 * @return list<string>
	 */
	private function names(array $tree, array $ids): array
		{
		return array_slice(array_map(static fn (int $p): string => (string) $tree[$p]['name'], $ids), 0, 50);
		}

	private function roleName(PermissionEngine $engine, int $userId, int $projectId): ?string
		{
		$m = $engine->membership($userId, $projectId);

		if ($m === null || $m['row']['state'] !== 'member' || $m['row']['roleId'] === null)
			{
			return null;
			}

		return $engine->role($m['row']['roleId'])['name'] ?? null;
		}

	private function personName(?int $userId): ?string
		{
		if ($userId === null)
			{
			return null;
			}

		foreach ($this->access->everyone() as $p)
			{
			if ($p['id'] === $userId)
				{
				return $p['name'];
				}
			}

		return null;
		}

	/** @return array<string,mixed> */
	private function mustFind(int $id): array
		{
		return $this->projects->find($id) ?? throw new NotFound();
		}

	/** Records a visit for the switcher, never while acting for someone. */
	private function visit(int $id): void
		{
		if ($this->guard instanceof Permissions && $this->actingFor() === null && ($me = $this->actorId()) !== null)
			{
			$this->visits->touch($me, $id);
			}
		}

	/** @return list<int> */
	private function visibleIds(): array
		{
		if ($this->guard instanceof Permissions)
			{
			return $this->guard->visibleProjectIds();
			}

		$tree = $this->engine->projects();

		return array_values(array_filter(
			array_keys($tree),
			static fn (int $id): bool => ProjectTree::firstWith($tree, $id, 'deletedAt') === null,
		));
		}

	private function requireProject(string $permission, int $id): void
		{
		if ($this->engine->project($id) === null)
			{
			throw new NotFound();
			}

		if ($this->guard instanceof Permissions)
			{
			$this->guard->requireProject($permission, $id);
			}
		}

	private function can(string $permission, int $id): bool
		{
		return $this->guard instanceof ToolAccess || $this->guard->can($permission, $id);
		}

	private function siteCan(string $permission): bool
		{
		return $this->guard instanceof ToolAccess || $this->guard->can($permission);
		}

	private function siteRequire(string $permission): void
		{
		if ($this->guard instanceof Permissions)
			{
			$this->guard->require($permission);
			}
		}

	private function actingFor(): ?int
		{
		return $this->guard instanceof Permissions ? $this->guard->actingFor() : null;
		}

	/** The person whose work this is: the acted-for person, or the one logged in. */
	private function subjectId(): ?int
		{
		return $this->guard instanceof Permissions ? $this->guard->projectSubjectId() : null;
		}

	private function actorId(): ?int
		{
		if ($this->guard instanceof ToolAccess || $this->session === null || !$this->session->isResolved())
			{
			return null;
			}

		return $this->session->user()?->id;
		}

	private function accountId(): int
		{
		return $this->projects->accountId();
		}

	/** A project's name as it is now (C5: the name recorded in the log). */
	private function nameFor(int $id): ?string
		{
		$p = $this->engine->project($id);

		return $p === null ? null : (string) $p['name'];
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
