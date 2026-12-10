<?php
declare(strict_types=1);

namespace Bfm\Core\Tags;

use Bfm\Core\Db\Transaction;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\ToolAccess;
use Bfm\Core\Projects\Presets;
use Bfm\Core\Projects\ProjectTree;

/**
 * Tags (C5-BUILDPLAN.md sections 4 and 5). What pages get as Deps::tags();
 * ItemService, DiscussionService, FileService and ProjectService hold it
 * for moves and copies.
 *
 * Each project has its own list (Q2 C). A tag is a name and one of the 12
 * project colors, or none (Q4 B). Items, discussions and files carry them
 * (Q1 B).
 *
 * Who (Q3 A, as B3 set it):
 *   - see tags: tag.view in the project, and the thing itself;
 *   - make, rename, recolor, delete tags, and put them on or take them off
 *     anything you can see: tag.manage. Tagging is not tied to the right
 *     to change the thing.
 *   - never in an archived project, or one in the bin (C1 rule 9).
 * A project the person may not see answers 404; seen without the
 * permission, 403. A thing they may not see, or one in the bin, 404 (its
 * own service decides, through TagKinds).
 *
 * Who did it: the person whose work it is (the acted-for person) in
 * created_by_id / added_by_id; written_by_id only when someone else did it
 * for them ("Pat, for Anna", as files).
 *
 * Every change is one transaction with its log row(s). Putting tags on or
 * taking them off writes one entry per thing (<kind>.tags_changed, with the
 * names added and removed), which the feed leaves out (Q7 B).
 *
 * Tags follow their thing (section 5): the bin and restore leave links
 * alone; removing for good takes them with the thing (CASCADE); a move
 * keeps, makes or drops each (carry()); Copy project copies the list and
 * the links of what it copies (copyInto()).
 */
final class TagService
	{
	/** At most this many tags in one project's list (stated). */
	public const MAX_TAGS = 200;

	/** At most this many tags on one thing (stated). */
	public const MAX_PER_THING = 20;

	public function __construct(
		private readonly Permissions|ToolAccess $guard,
		private readonly TagKinds $kinds,
		private readonly TagStore $tags,
		private readonly PermissionEngine $engine,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
	)
		{
		}

	// ============================================================== reads

	/**
	 * Every kind of thing that carries tags here: core's three, then the
	 * module tables drawn for this account that take tags (M1 Part 10b step
	 * 20d), for a tag's pages. Nothing about any one project.
	 *
	 * @return list<string>
	 */
	public function kinds(): array
		{
		return $this->kinds->kinds();
		}

	/**
	 * A project's list, by name. 404 when the project is not theirs to see,
	 * 403 without tag.view.
	 *
	 * @return list<array{id:int, name:string, color:?string}>
	 */
	public function list(int $projectId): array
		{
		$this->requireProject('tag.view', $projectId);

		return array_map(self::shown(...), $this->tags->forProject($projectId));
		}

	/**
	 * One tag, for its pages and forms. 404 when its project is not theirs
	 * to see, or they lack tag.view there.
	 *
	 * @return array{id:int, projectId:int, name:string, color:?string}
	 */
	public function find(int $tagId): array
		{
		$t = $this->tags->find($tagId) ?? throw new NotFound();

		if (!$this->may('project.view', $t['projectId']) || !$this->may('tag.view', $t['projectId']))
			{
			throw new NotFound();
			}

		return ['projectId' => $t['projectId']] + self::shown($t);
		}

	/**
	 * The tags on one thing, by name. 404 for a thing the person may not
	 * see; [] when they see it but not its project's tags.
	 *
	 * @return list<array{id:int, name:string, color:?string}>
	 */
	public function on(string $kind, int $thingId): array
		{
		$t = $this->kinds->resolve($kind, $thingId);

		if (!$this->may('tag.view', $t->projectId))
			{
			return [];
			}

		$k    = $this->kinds->get($kind);
		$rows = $this->tags->findMany($this->tags->tagIdsOn($k['link'], $k['column'], $thingId));

		usort($rows, static fn (array $a, array $b): int => [$a['key'], $a['id']] <=> [$b['key'], $b['id']]);

		return array_map(self::shown(...), $rows);
		}

	/**
	 * What deleting a tag would take it off, per kind (binned things
	 * included: they carry it too), for the confirm page. tag.manage.
	 *
	 * @return array{tag:array{id:int, projectId:int, name:string, color:?string}, counts:array<string,int>, total:int}
	 */
	public function deletePlan(int $tagId): array
		{
		$t = $this->manageable($tagId);

		$counts = [];

		foreach ($this->kinds->kinds() as $kind)
			{
			$k             = $this->kinds->get($kind);
			$counts[$kind] = $this->tags->linkCount($k['link'], $k['column'], $tagId);
			}

		return ['tag' => ['projectId' => $t['projectId']] + self::shown($t), 'counts' => $counts, 'total' => array_sum($counts)];
		}

	/**
	 * What the person may do with a project's tags, for showing controls (a
	 * courtesy: every change checks again). Never throws: view false means
	 * the page shows no tags. locked: why nothing may change now (archived,
	 * in the bin), or null.
	 *
	 * @return array{view:bool, manage:bool, locked:?string}
	 */
	public function abilities(int $projectId): array
		{
		$view   = $this->may('project.view', $projectId) && $this->may('tag.view', $projectId);
		$locked = $view ? $this->lockedReason($projectId) : null;

		return [
			'view'   => $view,
			'manage' => $view && $locked === null && $this->may('tag.manage', $projectId),
			'locked' => $locked,
			];
		}

	/**
	 * The tags on these things, for badges on list lines (Part 2): thing id
	 * => its tags by name, in one query per 500 things. The caller passes
	 * only things it has shown (their own service checked them); things in
	 * a project where the person may not see tags get none.
	 *
	 * @param list<int> $thingIds
	 * @return array<int, list<array{id:int, name:string, color:?string}>>
	 */
	public function tagsFor(string $kind, array $thingIds): array
		{
		if ($thingIds === [])
			{
			return [];
			}

		$k    = $this->kinds->get($kind);
		$seen = [];
		$out  = [];

		foreach ($this->tags->tagsOn($k['link'], $k['column'], $thingIds) as $r)
			{
			$pid          = $r['projectId'];
			$seen[$pid] ??= $this->may('project.view', $pid) && $this->may('tag.view', $pid);

			if ($seen[$pid])
				{
				$out[$r['thingId']][] = self::shown($r);
				}
			}

		return $out;
		}

	/**
	 * The things of one kind carrying a tag, in the bin or not, for the tag
	 * filters and a tag's page: the caller keeps only what its own list
	 * shows. 404 as find().
	 *
	 * @return list<int>
	 */
	public function idsWith(string $kind, int $tagId): array
		{
		$this->find($tagId);
		$k = $this->kinds->get($kind);

		return $this->tags->thingIdsWith($k['link'], $k['column'], $tagId);
		}

	/**
	 * Every link to a project's tags, per kind (the Tags page's counts; the
	 * page keeps only what the reader sees). 404 / 403 as list().
	 *
	 * @return array<string, list<array{thingId:int, tagId:int}>>
	 */
	public function links(int $projectId): array
		{
		$this->requireProject('tag.view', $projectId);

		$ids = array_column($this->tags->forProject($projectId), 'id');
		$out = [];

		foreach ($this->kinds->kinds() as $kind)
			{
			$k          = $this->kinds->get($kind);
			$out[$kind] = $ids === [] ? [] : $this->tags->linksForTags($k['link'], $k['column'], $ids);
			}

		return $out;
		}

	// ============================================================ changes

	/**
	 * A new project's starting list (Q2 C, P-2 A), inside
	 * ProjectService::create()'s transaction: a ready-made set ($set, a
	 * Presets::tagSets() key), or a copy of the parent's list ($set null).
	 * No permission check of its own: making the project is the permission,
	 * as for its level names. The parent's list is copied only when the
	 * person may see its tags (as copyInto()); otherwise the new list starts
	 * empty. Not logged here: the project's own log entry names the tags.
	 *
	 * @return list<string> the names made
	 */
	public function startList(int $projectId, ?string $set, ?int $parentId, int $creator): array
		{
		if (!$this->transaction->isOpen())
			{
			throw new \LogicException('TagService::startList() runs inside the new project\'s own transaction.'); // word: for developers
			}

		$rows = [];

		if ($set === null)
			{
			if ($parentId === null || !$this->may('tag.view', $parentId))
				{
				return [];
				}

			foreach ($this->tags->forProject($parentId) as $t)
				{
				$rows[] = ['name' => $t['name'], 'key' => $t['key'], 'color' => $t['color']];
				}
			}
		else
			{
			foreach (Presets::tags($set) ?? throw new \LogicException("No tag set \"{$set}\".") as $t)
				{
				$name   = TagName::clean($t['name']);
				$rows[] = ['name' => $name, 'key' => TagName::key($name), 'color' => $t['color']];
				}
			}

		$made = [];

		foreach (array_slice($rows, 0, self::MAX_TAGS) as $r)
			{
			if ($this->tags->create($projectId, $r['name'], $r['key'], $r['color'], $creator) !== null)
				{
				$made[] = $r['name'];
				}
			}

		return $made;
		}

	/**
	 * A new tag in a project's list. Returns its id.
	 *
	 * @throws TagRefused name empty, too long or taken; a color not on the
	 *         list; the list full
	 */
	public function create(int $projectId, string $name, ?string $color): int
		{
		// Seen first, then the archive named, then the permission: the
		// engine already takes changes away in an archived project, and
		// "archived" says why where a bare 403 would not.
		$this->requireProject('tag.view', $projectId);
		$this->mustBeWorkable($projectId);
		$this->requireProject('tag.manage', $projectId);

		[$name, $key, $color] = $this->checked($name, $color);

		return $this->transaction->run(function () use ($projectId, $name, $key, $color): int
			{
			if ($this->tags->countIn($projectId) >= self::MAX_TAGS)
				{
				throw new TagRefused('This ' . bfm_label('project', false, true) . ' already has ' . self::MAX_TAGS . ' tags, the most allowed.');
				}

			$id = $this->tags->create($projectId, $name, $key, $color, $this->subject())
				?? throw self::taken($this->tags->byKeys($projectId, [$key])[$key]['name'] ?? $name);

			$this->log->record('tag.created', 'tag', $id, $projectId, ['name' => $name, 'color' => $color]);

			return $id;
			});
		}

	/**
	 * Renames or recolors a tag. False when nothing changed.
	 *
	 * @throws TagRefused as create()
	 */
	public function update(int $tagId, string $name, ?string $color): bool
		{
		$t = $this->manageable($tagId);

		[$name, $key, $color] = $this->checked($name, $color);

		if ($name === $t['name'] && $color === $t['color'])
			{
			return false;
			}

		return $this->transaction->run(function () use ($t, $name, $key, $color): bool
			{
			if (!$this->tags->update($t['id'], $name, $key, $color))
				{
				throw self::taken($this->tags->byKeys($t['projectId'], [$key])[$key]['name'] ?? $name);
				}

			$details = [];

			if ($name !== $t['name'])
				{
				$details['name'] = ['from' => $t['name'], 'to' => $name];
				}

			if ($color !== $t['color'])
				{
				$details['color'] = ['from' => $t['color'], 'to' => $color];
				}

			$this->log->record('tag.changed', 'tag', $t['id'], $t['projectId'], $details);

			return true;
			});
		}

	/**
	 * Deletes a tag, taking it off everything that carries it (stated: no
	 * bin). One log entry with the counts.
	 */
	public function delete(int $tagId): void
		{
		$t = $this->manageable($tagId);

		$this->transaction->run(function () use ($t): void
			{
			$counts = [];

			foreach ($this->kinds->kinds() as $kind)
				{
				$k             = $this->kinds->get($kind);
				$counts[$kind] = $this->tags->linkCount($k['link'], $k['column'], $t['id']);
				}

			$this->tags->delete($t['id']);

			$this->log->record('tag.deleted', 'tag', $t['id'], $t['projectId'], [
				'name'   => $t['name'],
				'color'  => $t['color'],
				'counts' => $counts,
				]);
			});
		}

	/**
	 * Sets the tags on one thing to exactly $tagIds (a form posts every
	 * tick box at once). One log entry when anything changed.
	 *
	 * @param list<int> $tagIds
	 * @return array{added:list<string>, removed:list<string>}
	 * @throws TagRefused more than 20; a tag not in the thing's project
	 */
	public function set(string $kind, int $thingId, array $tagIds): array
		{
		$t = $this->kinds->resolve($kind, $thingId);

		if ($t->lockedReason !== null)
			{
			throw new TagRefused($t->lockedReason);
			}

		$this->requireProject('tag.manage', $t->projectId);

		$want = array_values(array_unique(array_map('intval', $tagIds)));

		if (count($want) > self::MAX_PER_THING)
			{
			throw new TagRefused('At most ' . self::MAX_PER_THING . ' tags on one ' . $this->kinds->get($kind)['noun'] . '.');
			}

		return $this->transaction->run(function () use ($t, $kind, $want): array
			{
			$found = $this->tags->findMany($want);

			foreach ($want as $id)
				{
				if (!isset($found[$id]) || $found[$id]['projectId'] !== $t->projectId)
					{
					throw new TagRefused('One of those tags is not in this ' . bfm_label('project', false, true) . '\'s list. Reload the page and try again.');
					}
				}

			$k       = $this->kinds->get($kind);
			$have    = $this->tags->tagIdsOn($k['link'], $k['column'], $t->id);
			$add     = array_values(array_diff($want, $have));
			$remove  = array_values(array_diff($have, $want));

			if ($add === [] && $remove === [])
				{
				return ['added' => [], 'removed' => []];
				}

			$names = $this->tags->findMany(array_merge($add, $remove));

			$this->tags->removeLinks($k['link'], $k['column'], $t->id, $remove);

			foreach ($add as $id)
				{
				$this->tags->addLink($k['link'], $k['column'], $t->id, $id, $t->projectId, $this->subject(), $this->writtenBy());
				}

			$out = [
				'added'   => self::sortedNames($names, $add),
				'removed' => self::sortedNames($names, $remove),
				];

			$this->log->record($kind . '.tags_changed', $kind, $t->id, $t->projectId, ['title' => $t->title] + $out);

			return $out;
			});
		}

	// ======================================================= moves (Q6 B)

	/**
	 * What a move would do to the tags on what moves, for the move review
	 * pages: each tag is kept (a tag of the same name, case ignored, in the
	 * new project), made there (the mover holds tag.manage there, and the
	 * list has room), or dropped. Names only when the mover may see the old
	 * project's tags; otherwise just how many ('hidden').
	 *
	 * $things: kind => ids of what the caller moves (an item and everything
	 * beneath it; a discussion; a free-standing file), or 'folder' => the
	 * folders that move (a folder and every folder in it). What moves with
	 * them is added here: files on the items and on their comments, files on
	 * a discussion's comments, the files in the folders, files on the
	 * comments on moved files.
	 *
	 * @param array<string, list<int>> $things
	 * @return array{kept:list<string>, made:list<string>, dropped:list<array{name:string, reason:string}>, links:int, hidden:bool}
	 */
	public function moveReview(array $things, int $fromProjectId, int $toProjectId): array
		{
		$plan   = $this->movePlan($this->followers($things), $fromProjectId, $toProjectId);
		$hidden = !$this->may('tag.view', $fromProjectId);

		return [
			'kept'    => $hidden ? [] : array_values(array_map(static fn (array $p): string => $p['name'], $plan['kept'])),
			'made'    => $hidden ? [] : array_values(array_map(static fn (array $p): string => $p['name'], $plan['made'])),
			'dropped' => $hidden ? [] : array_values(array_map(static fn (array $p): array => ['name' => $p['name'], 'reason' => $p['reason']], $plan['dropped'])),
			'links'   => count($plan['links']),
			'hidden'  => $hidden,
			];
		}

	/**
	 * Moves the tags with their things, around the caller's own move, inside
	 * the caller's transaction: takes every link off what moves (the
	 * database refuses a project change while links remain), runs $move,
	 * makes the tags to be made, and puts the links back on with the new
	 * project's tags. Each tag made is logged (tag.created, naming the
	 * move). Returns what happened, for the move's own log entry.
	 *
	 * @param array<string, list<int>> $things as moveReview()
	 * @param callable(): void $move the caller's change of project
	 * @return array{kept:list<string>, made:list<string>, dropped:list<string>}
	 */
	public function carry(array $things, int $fromProjectId, int $toProjectId, callable $move, string $movedKind, int $movedId): array
		{
		if (!$this->transaction->isOpen())
			{
			throw new \LogicException('TagService::carry() runs inside the move\'s own transaction.');
			}

		$all  = $this->followers($things);
		$plan = $this->movePlan($all, $fromProjectId, $toProjectId);

		foreach ($all as $kind => $ids)
			{
			$k = $this->kinds->get($kind);
			$this->tags->removeAllOn($k['link'], $k['column'], $ids);
			}

		$move();

		$map = [];

		foreach ($plan['kept'] as $old => $p)
			{
			$map[$old] = $p['to'];
			}

		foreach ($plan['made'] as $old => $p)
			{
			$by = $this->guard instanceof ToolAccess ? $p['createdById'] : $this->subject();
			$id = $this->tags->create($toProjectId, $p['name'], $p['key'], $p['color'], $by)
				?? throw new TagRefused('A tag called "' . $p['name'] . '" was added to the other ' . bfm_label('project', false, true) . ' just now. Try the move again.');

			$this->log->record('tag.created', 'tag', $id, $toProjectId, [
				'name'  => $p['name'],
				'color' => $p['color'],
				'move'  => ['kind' => $movedKind, 'id' => $movedId, 'from_project' => $fromProjectId],
				]);

			$map[$old] = $id;
			}

		// Each link goes back on where its thing now is. Something taken off
		// that did not move after all (the caller's set is wider than its
		// move) gets its own tag back; something that moved and was not
		// taken off has already been refused by the database.
		$where = [];

		foreach ($all as $kind => $ids)
			{
			$k            = $this->kinds->get($kind);
			$where[$kind] = $this->tags->projectsOf($k['table'], $ids, $k['project']);
			}

		foreach ($plan['links'] as $l)
			{
			$k    = $this->kinds->get($l['kind']);
			$now  = $where[$l['kind']][$l['thingId']] ?? null;
			$tag  = match ($now)
				{
				$fromProjectId => $l['tagId'],
				$toProjectId   => $map[$l['tagId']] ?? null,
				default        => throw new \LogicException("Move: {$l['kind']} {$l['thingId']} ended up outside both projects."), // word: for developers
				};

			if ($tag !== null)
				{
				$this->tags->addLink($k['link'], $k['column'], $l['thingId'], $tag, $now, $l['addedById'], $l['writtenById'], $l['addedAt']);
				}
			}

		return [
			'kept'    => array_values(array_map(static fn (array $p): string => $p['name'], $plan['kept'])),
			'made'    => array_values(array_map(static fn (array $p): string => $p['name'], $plan['made'])),
			'dropped' => array_values(array_map(static fn (array $p): string => $p['name'], $plan['dropped'])),
			];
		}

	// =================================================== copy (Q2 C, §5)

	/**
	 * Copy project: each copied project gets its source's list (names and
	 * colors) when the person may see that project's tags; copied items and
	 * files keep their tags, mapped to the new lists. Runs inside
	 * ProjectService::copy()'s transaction; the copy's own log entry carries
	 * the counts. No log entry per tag: the copy is one change.
	 *
	 * @param array<int,int> $projectMap original project id => its copy
	 * @param array<int,int> $itemMap    original item id => its copy
	 * @param array<int,int> $fileMap    original file id => its copy
	 * @return array{tags:int, links:int}
	 */
	public function copyInto(array $projectMap, array $itemMap, array $fileMap, ?int $creator): array
		{
		if (!$this->transaction->isOpen())
			{
			throw new \LogicException('TagService::copyInto() runs inside the copy\'s own transaction.');
			}

		$tagMap = [];
		$tags   = 0;
		$links  = 0;

		foreach ($projectMap as $from => $to)
			{
			if (!$this->may('tag.view', (int) $from))
				{
				continue;
				}

			foreach ($this->tags->forProject((int) $from) as $t)
				{
				$id = $this->tags->create((int) $to, $t['name'], $t['key'], $t['color'], $creator ?? $t['createdById'])
					?? throw new \LogicException("Copy: tag \"{$t['name']}\" is already in project {$to}."); // word: for developers

				$tagMap[$t['id']] = ['id' => $id, 'projectId' => (int) $to];
				$tags++;
				}
			}

		$now = $this->tags->now();

		foreach (['item' => $itemMap, 'file' => $fileMap] as $kind => $map)
			{
			if ($map === [])
				{
				continue;
				}

			$k = $this->kinds->get($kind);

			foreach ($this->tags->linksOn($k['link'], $k['column'], array_keys($map)) as $l)
				{
				$new = $tagMap[$l['tagId']] ?? null;

				if ($new === null || !isset($map[$l['thingId']]))
					{
					continue;
					}

				$this->tags->addLink($k['link'], $k['column'], $map[$l['thingId']], $new['id'], $new['projectId'], $l['addedById'], $l['writtenById'], $now);
				$links++;
				}
			}

		return ['tags' => $tags, 'links' => $links];
		}

	// ============================================================ helpers

	/**
	 * Adds what moves with $things (see moveReview()).
	 *
	 * @param array<string, list<int>> $things
	 * @return array<string, list<int>>
	 */
	private function followers(array $things): array
		{
		$out     = [];
		$folders = [];

		foreach ($things as $kind => $ids)
			{
			if ($kind === 'folder')
				{
				// Not a kind that carries tags: the files in these folders.
				$folders = array_map('intval', $ids);
				continue;
				}

			$this->kinds->get($kind);
			$out[$kind] = array_values(array_unique(array_map('intval', $ids)));
			}

		$files = $out['file'] ?? [];

		if ($folders !== [])
			{
			$files = array_merge($files, $this->tags->filesInFolders($folders));
			}

		if (($out['item'] ?? []) !== [])
			{
			$files = array_merge($files, $this->tags->filesWithItems($out['item']));
			}

		if (($out['discussion'] ?? []) !== [])
			{
			$files = array_merge($files, $this->tags->filesWithDiscussions($out['discussion']));
			}

		if ($files !== [])
			{
			$files = array_merge($files, $this->tags->filesWithFiles($files));
			}

		$out['file'] = array_values(array_unique(array_map('intval', $files)));

		return array_filter($out, static fn (array $ids): bool => $ids !== []);
		}

	/**
	 * @param array<string, list<int>> $all
	 * @return array{
	 *   kept: array<int, array{name:string, to:int}>,
	 *   made: array<int, array{name:string, key:string, color:?string, createdById:int}>,
	 *   dropped: array<int, array{name:string, reason:string}>,
	 *   links: list<array{kind:string, thingId:int, tagId:int, addedById:int, writtenById:?int, addedAt:string}>
	 * }
	 */
	private function movePlan(array $all, int $fromProjectId, int $toProjectId): array
		{
		$links = [];

		foreach ($all as $kind => $ids)
			{
			$k = $this->kinds->get($kind);

			foreach ($this->tags->linksOn($k['link'], $k['column'], $ids) as $l)
				{
				if ($l['projectId'] !== $fromProjectId)
					{
					// The database keeps a link in its thing's project, so this
					// is a caller naming something from elsewhere.
					throw new \LogicException("Move: {$kind} {$l['thingId']} is not in project {$fromProjectId}."); // word: for developers
					}

				$links[] = ['kind' => $kind] + $l;
				}
			}

		$source = $this->tags->findMany(array_column($links, 'tagId'));
		uasort($source, static fn (array $a, array $b): int => [$a['key'], $a['id']] <=> [$b['key'], $b['id']]);

		$there   = $this->tags->byKeys($toProjectId, array_column($source, 'key'));
		$mayMake = $this->may('tag.manage', $toProjectId);
		$room    = self::MAX_TAGS - $this->tags->countIn($toProjectId);

		$kept    = [];
		$made    = [];
		$dropped = [];

		foreach ($source as $id => $t)
			{
			if (isset($there[$t['key']]))
				{
				$kept[$id] = ['name' => $t['name'], 'to' => $there[$t['key']]['id']];
				}
			elseif (!$mayMake)
				{
				$dropped[$id] = ['name' => $t['name'], 'reason' => 'not in the other ' . bfm_label('project', false, true) . '\'s list, and you cannot add tags there'];
				}
			elseif ($room <= 0)
				{
				$dropped[$id] = ['name' => $t['name'], 'reason' => 'the other ' . bfm_label('project', false, true) . ' already has ' . self::MAX_TAGS . ' tags'];
				}
			else
				{
				$made[$id] = ['name' => $t['name'], 'key' => $t['key'], 'color' => $t['color'], 'createdById' => $t['createdById']];
				$room--;
				}
			}

		return ['kept' => $kept, 'made' => $made, 'dropped' => $dropped, 'links' => $links];
		}

	/** @return array{id:int, projectId:int, name:string, key:string, color:?string, createdById:int, createdAt:string} */
	private function manageable(int $tagId): array
		{
		$t = $this->tags->find($tagId) ?? throw new NotFound();

		if (!$this->may('project.view', $t['projectId']) || !$this->may('tag.view', $t['projectId']))
			{
			throw new NotFound();
			}

		// The archive named before the permission, as create().
		$this->mustBeWorkable($t['projectId']);

		if (!$this->may('tag.manage', $t['projectId']))
			{
			throw new Forbidden('Changing tags needs "Manage tags" in this ' . bfm_label('project', false, true) . '.');
			}

		return $t;
		}

	/**
	 * @return array{0:string, 1:string, 2:?string} name, key, color
	 * @throws TagRefused
	 */
	private function checked(string $name, ?string $color): array
		{
		$name   = TagName::clean($name);
		$color  = $color === null || trim($color) === '' ? null : trim($color);
		$errors = [];

		$problem = TagName::problem($name);

		if ($problem !== null)
			{
			$errors['name'] = $problem;
			}

		if (!Presets::isColor($color))
			{
			$errors['color'] = 'Choose one of the colors shown, or none.';
			}

		if ($errors !== [])
			{
			throw new TagRefused('Please correct the marked fields.', $errors);
			}

		return [$name, TagName::key($name), $color];
		}

	private static function taken(string $existing): TagRefused
		{
		$message = 'There is already a tag called "' . $existing . '" in this ' . bfm_label('project', false, true) . '.';

		return new TagRefused($message, ['name' => $message]);
		}

	private function requireProject(string $permission, int $projectId): void
		{
		if ($this->guard instanceof ToolAccess)
			{
			if (!isset($this->engine->projects()[$projectId]))
				{
				throw new NotFound();
				}

			return;
			}

		$this->guard->requireProject($permission, $projectId);
		}

	private function may(string $permission, int $projectId): bool
		{
		return $this->guard instanceof ToolAccess
			? isset($this->engine->projects()[$projectId])
			: $this->guard->can($permission, $projectId);
		}

	/** Refuses in an archived project or one in the bin (C1 rule 9). */
	private function mustBeWorkable(int $projectId): void
		{
		$reason = $this->lockedReason($projectId);

		if ($reason !== null)
			{
			throw new TagRefused($reason);
			}
		}

	/** Why a project's tags may not change now (rule 9), in plain words; null when they may. */
	private function lockedReason(int $projectId): ?string
		{
		$tree = $this->engine->projects();

		if (!isset($tree[$projectId]))
			{
			return null;
			}

		if (ProjectTree::firstWith($tree, $projectId, 'deletedAt') !== null)
			{
			return 'This ' . bfm_label('project', false, true) . ' is in the bin.';
			}

		$arch = ProjectTree::firstWith($tree, $projectId, 'archivedAt');

		if ($arch === null)
			{
			return null;
			}

		return $arch === $projectId
			? 'This ' . bfm_label('project', false, true) . ' is archived. Unarchive it to change its tags.'
			: 'This ' . bfm_label('project', false, true) . ' is archived with "' . $tree[$arch]['name'] . '". Unarchive that to change its tags.';
		}

	/** The person whose work it is: the acted-for person, else the one logged in. */
	private function subject(): int
		{
		if ($this->guard instanceof ToolAccess)
			{
			throw new \LogicException('A command-line tool cannot tag things: there is no person to record.');
			}

		return $this->guard->projectSubjectId() ?? throw new Forbidden('Log in to change tags.');
		}

	/** Who actually did it, when they did it for someone else; else null. */
	private function writtenBy(): ?int
		{
		if ($this->guard instanceof ToolAccess || $this->guard->actingFor() === null)
			{
			return null;
			}

		return $this->guard->actorId();
		}

	/**
	 * @param array{id:int, name:string, color:?string} $t
	 * @return array{id:int, name:string, color:?string}
	 */
	private static function shown(array $t): array
		{
		return ['id' => $t['id'], 'name' => $t['name'], 'color' => $t['color']];
		}

	/**
	 * @param array<int, array{name:string, key:string}> $tags
	 * @param list<int> $ids
	 * @return list<string>
	 */
	private static function sortedNames(array $tags, array $ids): array
		{
		$rows = array_values(array_intersect_key($tags, array_flip($ids)));
		usort($rows, static fn (array $a, array $b): int => $a['key'] <=> $b['key']);

		return array_column($rows, 'name');
		}
	}
