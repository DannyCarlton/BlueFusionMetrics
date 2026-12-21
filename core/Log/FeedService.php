<?php
declare(strict_types=1);

namespace Bfm\Core\Log;

use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Modules\Verbs\ForPerson;
use Bfm\Core\Modules\Verbs\SelfReported;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Projects\ProjectTree;
use Bfm\Core\Words\Words;

/**
 * The activity feeds and the Site log (C5-BUILDPLAN.md sections 7-9). What
 * pages get as Deps::feed().
 *
 * Built from activity_log when a page is shown, checked against the person
 * reading it; nothing is worked out ahead of time, so a feed can never show
 * what its reader may no longer see.
 *
 *   project($id, $q)   the Activity tab and Recent activity: this project
 *                      and the sub-projects the reader sees (Q10 B), or
 *                      "This project only"
 *   home($q)           every project the reader sees (Q9 B)
 *   site($q)           the Site log (Q8 B): every entry, log.view only;
 *                      projects the reader cannot see are shown without
 *                      thing names or details, except membership, role and
 *                      project-level entries (P-4 B)
 *
 * $q (all optional): before, after (entry numbers), person (user id), kind
 * (an Actions::FILTERS key; on the Site log an action group such as "item"),
 * project (Site log only), fromUtc / toUtc ('Y-m-d H:i:s', toUtc not
 * included), only (bool), all ("Show everything", log.view), lines.
 *
 * Each page load examines at most ROW_CAP log rows (plus GROUP_FINISH to
 * finish a group cut at the edge). When that finds fewer lines than asked,
 * the page shows what it found and Older continues from where it stopped.
 *
 * What a reader sees of each entry (plan section 7):
 *   1. its project is one they may see (visibleProjectIds);
 *   2. they hold the kind's "see" permission there (Actions::SEE), and for
 *      a comment, the "see" permission of what it is on;
 *   3. a thing removed for good, in a project that still exists, keeps its
 *      entries under the recorded name, with no link; a project removed for
 *      good fails rule 1, so its entries leave every feed (Q15);
 *   4. a thing in the bin: its recorded name, no link;
 *   5. names: a person by their current name; a thing by its title now when
 *      it exists and the reader may see where it is, else the recorded name,
 *      else "the item"; a move names the other project only if the reader
 *      may see it;
 *   6. "Pat, for Anna" as on comments.
 *
 * WORDS (M1 Part 14 step 24g; P14-Q4 A). Each line is worded for its own
 * project (bfm_label(..., $projectId); the sentence patterns' placeholders
 * through Words::fill), so a feed mixing a Course and a plain project says
 * "course" on the one and "project" on the other; a Site log line with no
 * project, and "another project" (one the reader may not see), take the
 * account's own word. The projects' kinds are read once a page
 * (Words::prime).
 *
 * A module's line (M1 Part 10 step 19d, P10-Q5 A) follows its own rule in
 * place of 1 and 2: the line says `feed` in module.json, its module is on
 * for this account ($moduleOn; an off module's lines leave every feed, and
 * come back with it), its project is one the reader may see, and the reader
 * holds the line's `see` permission there. Lines about owned tables never
 * say `feed` (refused at upload), so no one's own rows reach a feed. Its
 * thing is named as the line recorded it (the row's `shows` value), with no
 * link. A module line is never in a feed without $moduleOn.
 *
 * After "Delete its data" (M1 Part 17 step 27c, P17-Q2 A) the module's lines
 * recorded up to the delete stay out of every feed when it is switched on
 * again: $moduleFrom gives each such module's mark (account_modules.
 * feed_from_log_id), and only its lines with a higher entry number are
 * shown. The Site log still lists them all.
 *
 * A comment or file ON a module row (M1 Part 10b step 20c, P10b-Q6 A) is one
 * of core's lines (comment.added, file.added...) and keeps rules 1 and 2;
 * besides, the reader must be able to open the row's page now ($moduleSeen:
 * ModuleThing::seen, the host's own read condition and the page's
 * permission). So such a line leaves every feed while its module is off, its
 * row is in the bin, or the reader may not open the row, and comes back with
 * it. Without $moduleSeen none is shown. Its link is core's (a comment's
 * /comments/<c>, a file's own page), which leads to the row. Since M2 Part 3
 * step 3f (P3-Q1 A) the row's page, drawn now for the reader, must also
 * place the part the line is about ($partShown: {part files} for a file's
 * line, {part comments} for a comment's), so a lesson locked for the reader
 * keeps its comments and files out of the feed too, and they come back when
 * it opens.
 */
final class FeedService
	{
	public const ROW_CAP      = 2000;
	public const GROUP_FINISH = 200;
	public const BATCH        = 500;
	public const PAGE_LINES   = 50;
	public const GROUP_SECONDS = 1800;
	public const EXCERPT      = 140;

	/** @var array<string, bool> */
	private array $canCache = [];

	/** @var array<string, bool> module id => on for this account, asked once a request */
	private array $moduleCache = [];

	/** @var array<string, int>|null module id => its feed mark (P17-Q2 A), asked once a request */
	private ?array $moduleMarks = null;

	/** @var array<int, string>|null */
	private ?array $people = null;

	public function __construct(
		private readonly LogReader $reader,
		private readonly FeedLookup $lookup,
		private readonly Actions $actions,
		private readonly Permissions $permissions,
		private readonly PermissionEngine $engine,
		private readonly UserAccessStore $access,
		// C8 (Q22 A): person id => '/people/{id}' when the reader may open
		// that page, else null (People\PersonPages). The person doing
		// something in a line is then a link; without it, plain text.
		private readonly ?\Closure $personHref = null,
		// M1 Part 10 step 19d: module id => whether it is on (drawn) for this
		// account. Without it, no module line is in any feed.
		private readonly ?\Closure $moduleOn = null,
		// M1 Part 10b step 20c: a module kind and row ids => those the reader
		// may open now (ModuleThing::seen). Without it, no comment or file on a
		// module row is in any feed.
		private readonly ?\Closure $moduleSeen = null,
		// M1 Part 17 step 27c (P17-Q2 A): module id => the entry number up to
		// which its lines stay out of feeds (its data was deleted then), for
		// this account; asked once a request. Without it, no mark applies.
		private readonly ?\Closure $moduleFrom = null,
		// M2 Part 3 step 3f (P3-Q1 A): a module kind, a row id and a part
		// ('comments' or 'files') => whether the row's page, drawn now for the
		// reader, places it (ModuleThing::partShown). Without it, nothing more
		// is asked.
		private readonly ?\Closure $partShown = null,
		)
		{
		}

	// ============================================================ feeds

	/**
	 * @param array<string,mixed> $q
	 * @return array<string,mixed> see page()
	 */
	public function project(int $projectId, array $q = []): array
		{
		$this->permissions->requireProject('project.view', $projectId);

		$visible = array_flip($this->permissions->visibleProjectIds());
		$ids     = [$projectId];

		if (empty($q['only']))
			{
			foreach (ProjectTree::beneath($this->engine->projects(), $projectId) as $sub)
				{
				if (isset($visible[$sub]))
					{
					$ids[] = $sub;
					}
				}
			}

		$all = !empty($q['all']) && $this->permissions->can('log.view');

		return $this->page($ids, $q, $all, $projectId) + ['showAll' => $all, 'mayShowAll' => $this->permissions->can('log.view')];
		}

	/**
	 * @param array<string,mixed> $q
	 * @return array<string,mixed> see page()
	 */
	public function home(array $q = []): array
		{
		return $this->page($this->permissions->visibleProjectIds(), $q, false, null);
		}

	/**
	 * Who the Person filter offers: members of the projects in scope, where
	 * the reader may see the members. Never anyone the reader could not
	 * already find on a Members page.
	 *
	 * @param list<int>|null $projectIds null: every project the reader sees
	 * @return list<array{id:int, name:string}>
	 */
	public function people(?array $projectIds = null): array
		{
		$ids = $projectIds ?? $this->permissions->visibleProjectIds();
		$ids = array_values(array_filter($ids, fn (int $p): bool => $this->can('members.view', $p)));
		$out = [];

		foreach ($this->access->everyone() as $person)
			{
			foreach ($ids as $pid)
				{
				$m = $this->engine->membership($person['id'], $pid);

				if ($m !== null && $m['row']['state'] === 'member')
					{
					$out[] = ['id' => $person['id'], 'name' => $person['name']];
					break;
					}
				}
			}

		usort($out, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

		return $out;
		}

	// ========================================================= Site log

	/**
	 * The Site log (Q8 B, P-4 B). Every entry, newest first, paged and
	 * capped like the feeds.
	 *
	 * @param array<string,mixed> $q
	 * @return array<string,mixed>
	 */
	public function site(array $q = []): array
		{
		if (!$this->permissions->can('log.view'))
			{
			throw new Forbidden('You do not have permission to see the site log.');
			}

		$visible = array_flip($this->permissions->visibleProjectIds());
		$tree    = $this->engine->projects();
		$want    = (int) ($q['lines'] ?? self::PAGE_LINES);
		$person  = isset($q['person']) ? (int) $q['person'] : null;
		$project = isset($q['project']) ? (int) $q['project'] : null;
		$group   = isset($q['kind']) && is_string($q['kind']) ? $q['kind'] : null;
		[$min, $max] = $this->bounds($q);

		$walk = $this->walk(
			$project === null ? null : [$project],
			$person,
			$q,
			$min,
			$max,
			static fn (array $r): bool => $group === null || explode('.', $r['action'])[0] === $group,
			$want,
			);

		$gone = [];

		foreach ($walk['rows'] as $r)
			{
			if ($r['projectId'] !== null && !isset($tree[$r['projectId']]))
				{
				$gone[] = $r['projectId'];
				}
			}

		$goneNames = $this->reader->purgedProjectNames($gone);
		$lines     = [];

		Words::active()?->prime(array_values(array_filter(array_column($walk['rows'], 'projectId'), static fn ($p): bool => $p !== null)));

		foreach ($walk['rows'] as $r)
			{
			$pid   = $r['projectId'];
			$kind  = $this->actions->kind($r['action']) ?? 'site';
			$full  = $pid === null || isset($visible[$pid]) || in_array($kind, ['member', 'project'], true);
			$pname = $pid === null ? null : ($tree[$pid]['name'] ?? $goneNames[$pid] ?? null);

			$lines[] = [
				'id'       => $r['id'],
				'at'       => $r['at'],
				'actor'    => $this->actorName($r),
				'for'      => $r['for'] === null ? null : $this->personName($r['for']),
				'action'   => $r['action'],
				'text'     => $this->plainSentence($r, $full),
				'project'  => $pid === null ? null : [
					'id'   => $pid,
					'name' => $pname ?? ('#' . $pid),
					'gone' => !isset($tree[$pid]),
					'seen' => isset($visible[$pid]),
					],
				'details'  => $full ? self::flatDetails($r['details']) : null,
				'redacted' => !$full,
				'security' => $this->actions->isSecurity($r['action']),
				];
			}

		return [
			'lines'    => $lines,
			'older'    => $walk['older'],
			'newer'    => $walk['newer'],
			'examined' => $walk['examined'],
			'capped'   => $walk['capped'],
			];
		}

	/**
	 * The Site log's Person and Project choices: everyone, and every project
	 * (P-4 B shows project names even where the reader is not a member).
	 *
	 * @return array{people:list<array{id:int, name:string}>, projects:list<array{id:int, name:string}>, groups:array<string,string>}
	 */
	public function siteChoices(): array
		{
		if (!$this->permissions->can('log.view'))
			{
			throw new Forbidden('You do not have permission to see the site log.');
			}

		$people = [];

		foreach ($this->access->everyone() as $p)
			{
			$people[] = ['id' => $p['id'], 'name' => $p['name']];
			}

		usort($people, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

		$projects = [];

		foreach ($this->engine->projects() as $id => $p)
			{
			$projects[] = ['id' => (int) $id, 'name' => (string) $p['name']];
			}

		usort($projects, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

		// The Kind filter: action groups (the part before the dot).
		$groups = [];

		foreach ($this->actions->all() as $a)
			{
			$g          = explode('.', $a)[0];
			$groups[$g] = self::groupLabel($g);
			}

		ksort($groups);

		return ['people' => $people, 'projects' => $projects, 'groups' => $groups];
		}

	// ======================================================== the work

	/**
	 * One page of a feed over $ids.
	 *
	 * @param list<int> $ids
	 * @param array<string,mixed> $q
	 * @return array{lines:list<array<string,mixed>>, older:?int, newer:?int, examined:int, capped:bool, scope:list<int>}
	 */
	private function page(array $ids, array $q, bool $all, ?int $home): array
		{
		$want   = max(1, min(200, (int) ($q['lines'] ?? self::PAGE_LINES)));
		$person = isset($q['person']) ? (int) $q['person'] : null;
		$kinds  = isset($q['kind'], Actions::FILTERS[$q['kind']]) ? Actions::FILTERS[$q['kind']][1] : null;
		[$min, $max] = $this->bounds($q);

		$candidate = function (array $r) use ($all, $kinds): bool
			{
			$kind = $this->actions->kind($r['action']);

			if ($kind === null || ($kinds !== null && !in_array($kind, $kinds, true)))
				{
				return false;
				}

			return $this->actions->isWork($r['action']) || $all;
			};

		$walk  = $this->walk($ids, $person, $q, $min, $max, $candidate, $want, true);
		$lines = $walk['lines'];

		foreach ($lines as $n => $line)
			{
			$lines[$n]['where'] = ($home === null || $line['projectId'] !== $home) ? $line['projectName'] : null;
			}

		return [
			'lines'    => $lines,
			'older'    => $walk['older'],
			'newer'    => $walk['newer'],
			'examined' => $walk['examined'],
			'capped'   => $walk['capped'],
			'scope'    => $ids,
			];
		}

	/**
	 * Walks the log from the cursor in $q until $want lines (feeds: grouped
	 * lines; Site log: rows), the row cap, or the end.
	 *
	 * @param list<int>|null $ids
	 * @param array<string,mixed> $q
	 * @param callable(array<string,mixed>):bool $candidate
	 * @return array{rows:list<array<string,mixed>>, lines:list<array<string,mixed>>, older:?int, newer:?int, examined:int, capped:bool}
	 */
	private function walk(?array $ids, ?int $person, array $q, ?int $min, ?int $max, callable $candidate, int $want, bool $feed = false): array
		{
		$before  = isset($q['before']) && (int) $q['before'] > 0 ? (int) $q['before'] : null;
		$after   = $before === null && isset($q['after']) ? max(0, (int) $q['after']) : null;
		$forward = $after !== null;
		$cursor  = $forward ? $after : $before;
		$cap     = self::ROW_CAP;
		$seen    = 0;
		$end     = false;
		$finish  = false;
		$rows    = [];
		$entries = [];

		while (true)
			{
			$have = $feed ? count(self::group($entries)) : count($rows);

			if ($have > $want)
				{
				break;
				}

			$budget = $cap - $seen;

			if ($budget <= 0)
				{
				if ($feed && !$finish && $entries !== [])
					{
					// Finish a group cut at the edge from up to 200 more rows.
					$finish = true;
					$cap   += self::GROUP_FINISH;
					continue;
					}

				break;
				}

			$ask   = min(self::BATCH, $budget);
			$batch = $this->reader->batch($ids, $person, $forward ? null : $cursor, $forward ? $cursor : null, $ask, $min, $max);

			foreach ($batch as $r)
				{
				$seen++;
				$cursor = $r['id'];

				if ($r['inScope'] && $candidate($r))
					{
					$rows[] = $r;
					}
				}

			if (count($batch) < $ask)
				{
				$end = true;
				}

			if ($feed)
				{
				$entries = $this->visible($rows);
				}

			if ($end || ($finish && $have >= $want))
				{
				break;
				}
			}

		$capped = !$end && $seen >= self::ROW_CAP;

		if (!$feed)
			{
			$kept  = array_slice($rows, 0, $want);
			$more  = count($rows) > $want || !$end;
			$edge  = count($rows) > $want ? $kept[count($kept) - 1]['id'] : ($end ? null : $cursor);

			return $this->cursors($kept, [], $forward, $more, $edge, $before, $after, $seen, $capped);
			}

		$lines = self::group($entries);
		$kept  = array_slice($lines, 0, $want);
		$more  = count($lines) > $want || !$end;
		$edge  = null;

		if (count($lines) > $want)
			{
			$last = $kept[count($kept) - 1];
			$edge = $last['entries'][count($last['entries']) - 1]['id'];
			}
		elseif (!$end)
			{
			$edge = $cursor;
			}

		if ($forward)
			{
			// Read oldest first; shown newest first, inside each group too.
			$kept = array_map(static fn (array $l): array => ['entries' => array_reverse($l['entries']), 'ids' => array_reverse($l['ids'])], array_reverse($kept));
			}

		$kept = array_map([$this, 'render'], $kept);

		return $this->cursors([], $kept, $forward, $more, $edge, $before, $after, $seen, $capped);
		}

	/**
	 * Older and Newer as entry numbers. Walking back, Older continues from
	 * the edge; Newer exists when the page did not start at the top. Walking
	 * forward (a Newer page), the page is read oldest first and shown newest
	 * first.
	 *
	 * @param list<array<string,mixed>> $rows
	 * @param list<array<string,mixed>> $lines
	 * @return array{rows:list<array<string,mixed>>, lines:list<array<string,mixed>>, older:?int, newer:?int, examined:int, capped:bool}
	 */
	private function cursors(array $rows, array $lines, bool $forward, bool $more, ?int $edge, ?int $before, ?int $after, int $seen, bool $capped): array
		{
		$ids = [];

		foreach ($rows as $r)
			{
			$ids[] = $r['id'];
			}

		foreach ($lines as $l)
			{
			foreach ($l['ids'] as $id)
				{
				$ids[] = $id;
				}
			}

		$newest = $ids === [] ? null : max($ids);
		$oldest = $ids === [] ? null : min($ids);

		if ($forward)
			{
			return [
				'rows'     => array_reverse($rows),
				'lines'    => $lines,
				'older'    => $oldest ?? ($after !== null ? $after + 1 : null),
				'newer'    => $more ? ($edge ?? $newest) : null,
				'examined' => $seen,
				'capped'   => $capped,
				];
			}

		return [
			'rows'     => $rows,
			'lines'    => $lines,
			'older'    => $more ? $edge : null,
			'newer'    => $before === null ? null : ($newest ?? $before - 1),
			'examined' => $seen,
			'capped'   => $capped,
			];
		}

	/**
	 * The entries this reader may see, with what the lines need: names,
	 * links, places for grouping, comment excerpts. One query per kind for
	 * the whole set.
	 *
	 * @param list<array<string,mixed>> $rows
	 * @return list<array<string,mixed>>
	 */
	private function visible(array $rows): array
		{
		$visible = array_flip($this->permissions->visibleProjectIds());
		$tree    = $this->engine->projects();
		$want    = ['items' => [], 'discussions' => [], 'files' => []];
		$cids    = [];
		$keep    = [];
		$onRows  = [];

		foreach ($rows as $r)
			{
			$pid  = $r['projectId'];
			$kind = (string) $this->actions->kind($r['action']);

			// A module's line: its own rule (see the header), never Actions::SEE.
			if ($kind === Actions::MODULE_KIND)
				{
				if ($this->moduleLine($r, $visible))
					{
					$keep[] = $r;
					}

				continue;
				}

			// Rule 1 (a project removed for good is never visible), rule 2.
			if ($pid === null || !isset($visible[$pid]) || !$this->can(Actions::SEE[$kind] ?? 'project.view', $pid))
				{
				continue;
				}

			// M1 Part 10b step 20c: a comment or file on a module row; whether
			// the reader may open the row is asked for all of them at once below.
			$onRow = self::onModuleRow($r);

			if ($onRow !== null)
				{
				if ($this->moduleSeen === null || $onRow[1] < 1)
					{
					continue;
					}

				$onRows[$onRow[0]][$onRow[1]] = true;
				}

			if ($r['targetType'] === 'comment')
				{
				// A comment also needs sight of what it is on.
				$on = (string) ($r['details']['on'] ?? '');

				if (isset(['item' => 1, 'file' => 1][$on]) && !$this->can($on . '.view', $pid))
					{
					continue;
					}

				if ($r['targetId'] !== null)
					{
					$cids[] = $r['targetId'];
					}
				}

			$table = match ($r['targetType'])
				{
				'item'       => 'items',
				'discussion' => 'discussions',
				'file'       => 'files',
				default      => null,
				};

			if ($table !== null && $r['targetId'] !== null)
				{
				$want[$table][] = $r['targetId'];
				}

			$keep[] = $r;
			}

		if ($onRows !== [] && $this->moduleSeen !== null)
			{
			$seen = [];

			foreach ($onRows as $rowKind => $ids)
				{
				try
					{
					$seen[$rowKind] = array_flip(array_map('intval', ($this->moduleSeen)((string) $rowKind, array_map('intval', array_keys($ids)))));
					}
				catch (\RuntimeException)
					{
					// The module's sheets or table cannot be read (said and counted
					// by ModulePoints): its rows' lines are left out until fixed.
					$seen[$rowKind] = [];
					}
				}

			$shown = $this->partShown;
			$keep  = array_values(array_filter($keep, static function (array $r) use ($seen, $shown): bool
				{
				$onRow = self::onModuleRow($r);

				if ($onRow === null)
					{
					return true;
					}

				return isset($seen[$onRow[0]][$onRow[1]])
					&& ($shown === null || $shown($onRow[0], $onRow[1], $r['targetType'] === 'file' ? 'files' : 'comments') === true); // word: a page's part names (ModulePages::partDrawn), keys
				}));
			}

		$things = [];

		foreach ($want as $table => $ids)
			{
			$things[$table] = $this->lookup->things($table, $ids);
			}

		// Places: parents of items, for grouping and "under ...".
		$parents = [];

		foreach ($things['items'] as $row)
			{
			if ($row['place'] !== null && !isset($things['items'][$row['place']]))
				{
				$parents[] = $row['place'];
				}
			}

		foreach ($this->lookup->things('items', $parents) as $id => $row)
			{
			$things['items'][$id] = $row;
			}

		$comments = $this->lookup->comments($cids);
		$out      = [];

		Words::active()?->prime(array_map('intval', array_column($keep, 'projectId')));

		foreach ($keep as $r)
			{
			$out[] = $this->entry($r, $things, $comments, $visible, $tree);
			}

		return $out;
		}

	/**
	 * The module row a core line is about (a comment or file on it, M1 Part
	 * 10b step 20c): [its kind, its id], or null for a line on anything else.
	 * The line's `on` names the kind of thing (core's item, discussion, file,
	 * comment or project, else a module kind `<id>_<table>`) and `thing` the
	 * row; a module kind with no row reads as row 0, which no reader sees.
	 *
	 * @param array<string,mixed> $r
	 * @return array{0:string, 1:int}|null
	 */
	private static function onModuleRow(array $r): ?array
		{
		$d  = is_array($r['details'] ?? null) ? $r['details'] : [];
		$on = $d['on'] ?? null;

		if (!is_string($on) || in_array($on, ['item', 'discussion', 'file', 'comment', 'project'], true)
			|| strlen($on) > 40 || preg_match('/\A[a-z][a-z0-9]{1,11}_[a-z][a-z0-9_]*\z/', $on) !== 1)
			{
			return null;
			}

		$thing = $d['thing'] ?? null;

		return [$on, is_int($thing) || (is_string($thing) && ctype_digit($thing)) ? (int) $thing : 0];
		}

	/**
	 * Whether a module's line is shown to this reader (P10-Q5 A; the header).
	 *
	 * @param array<string,mixed> $r
	 * @param array<int,int>      $visible
	 */
	private function moduleLine(array $r, array $visible): bool
		{
		$m   = $this->actions->module((string) $r['action']);
		$pid = $r['projectId'];

		if ($m === null || !$m['feed'] || !is_string($m['see']) || $pid === null || !isset($visible[$pid]) || $this->moduleOn === null)
			{
			return false;
			}

		if (!isset($this->moduleCache[$m['module']]))
			{
			$this->moduleCache[$m['module']] = ($this->moduleOn)($m['module']) === true;
			}

		// P17-Q2 A: lines recorded before its data was deleted stay out.
		if ($this->moduleFrom !== null)
			{
			$this->moduleMarks ??= array_map('intval', (array) ($this->moduleFrom)());

			if ((int) $r['id'] <= ($this->moduleMarks[$m['module']] ?? 0))
				{
				return false;
				}
			}

		return $this->moduleCache[$m['module']] && $this->can($m['see'], (int) $pid);
		}

	/**
	 * @param array<string,mixed> $r
	 * @param array<string, array<int, array{title:string, place:?int, projectId:?int, binned:bool}>> $things
	 * @param array<int, array{body:string, binned:bool, projectId:int}> $comments
	 * @param array<int,int> $visible
	 * @param array<int, array<string,mixed>> $tree
	 * @return array<string,mixed>
	 */
	private function entry(array $r, array $things, array $comments, array $visible, array $tree): array
		{
		$d     = $r['details'];
		$pid   = (int) $r['projectId'];
		$title = $r['name'] ?? (isset($d['title']) && is_string($d['title']) ? $d['title'] : (isset($d['name']) && is_string($d['name']) ? $d['name'] : null));
		$href  = null;
		$place = 't:' . ($r['targetId'] ?? 0);
		$under = null;

		$table = match ($r['targetType'])
			{
			'item'       => 'items',
			'discussion' => 'discussions',
			'file'       => 'files',
			default      => null,
			};

		if ($table !== null && $r['targetId'] !== null)
			{
			$now = $things[$table][$r['targetId']] ?? null;

			if ($now !== null && $now['projectId'] !== null && isset($visible[$now['projectId']]) && !$now['binned'])
				{
				$title = $now['title'];
				$href  = '/projects/' . $now['projectId'] . '/' . $table . '/' . $r['targetId'];
				}

			$placeId = $now['place'] ?? (isset($d['parent']) && is_int($d['parent']) ? $d['parent'] : (isset($d['folder']) && is_int($d['folder']) ? $d['folder'] : null));
			$place   = $r['targetType'] . ':' . ($placeId ?? 'top');

			if ($r['targetType'] === 'item' && $placeId !== null && isset($things['items'][$placeId]) && !$things['items'][$placeId]['binned'])
				{
				$under = $things['items'][$placeId]['title'];
				}
			}
		elseif ($r['targetType'] === 'project' && $r['targetId'] !== null)
			{
			if (isset($tree[$r['targetId']], $visible[$r['targetId']]))
				{
				$title = (string) $tree[$r['targetId']]['name'];
				$href  = '/projects/' . $r['targetId'];
				}
			}
		elseif ($r['targetType'] === 'user' && $r['targetId'] !== null)
			{
			$title = $this->personName($r['targetId']);
			}

		$excerpt = null;

		if ($r['targetType'] === 'comment')
			{
			$place = 'c:' . ($d['on'] ?? '') . ':' . ($d['thing'] ?? 0);
			$c     = $comments[$r['targetId'] ?? 0] ?? null;

			if ($c !== null && !$c['binned'])
				{
				$href = '/projects/' . $c['projectId'] . '/comments/' . $r['targetId'];

				if (in_array($r['action'], ['comment.added', 'comment.changed'], true))
					{
					$excerpt = self::excerpt($c['body']);
					}
				}
			}

		// A place is always inside one project: two top-level items in
		// different projects are never one group.
		$place = $pid . '|' . $place;

		return [
			'id'          => $r['id'],
			'at'          => $r['at'],
			'ts'          => strtotime($r['at'] . ' UTC') ?: 0,
			'actorKey'    => ($r['actor'] ?? 'l:' . $r['label']) . '|' . ($r['for'] ?? ''),
			'actor'       => $this->actorName($r),
			'actorHref'   => $r['actor'] !== null && $this->personHref !== null ? ($this->personHref)((int) $r['actor']) : null,
			'for'         => $r['for'] === null ? null : $this->personName($r['for']),
			'action'      => $r['action'],
			'targetId'    => $r['targetId'],
			'title'       => $title,
			'href'        => $href,
			'place'       => $place,
			'under'       => $under,
			'excerpt'     => $excerpt,
			'extra'       => $this->extra($r, $visible, $tree),
			'projectId'   => $pid,
			'projectName' => (string) ($tree[$pid]['name'] ?? ''),
			'details'     => $d,
			];
		}

	/** Words some actions add after their sentence: where a move came from, the status set, how many. */
	private function extra(array $r, array $visible, array $tree): string
		{
		$d = $r['details'];

		switch ($r['action'])
			{
			case 'item.moved':
			case 'discussion.moved':
			case 'file.moved':
				$from = isset($d['from_project']) && is_int($d['from_project']) ? $d['from_project'] : null;

				if ($from === null || $from === $r['projectId'])
					{
					return '';
					}

				// Not one the reader may see: the account's word, never its kind's.
				return isset($visible[$from], $tree[$from])
					? ' here from “' . $tree[$from]['name'] . '”'
					: ' here from another ' . bfm_label('project', false, true, Words::ACCOUNT);

			case 'project.status_set':
				return isset($d['status']) && is_string($d['status']) ? ' to “' . $d['status'] . '”' : ' to no status';

			case 'files.added':
				$n = is_array($d['files'] ?? null) ? count($d['files']) : 0;

				// The sentence ends "adding {files}": the count follows it.
				return $n > 0 ? ' (' . $n . ')' : '';
			}

		return '';
		}

	// ======================================================== grouping

	/**
	 * Consecutive entries with the same person, the same "for", the same
	 * kind of change and the same place, within 30 minutes of the group's
	 * first entry, become one line that opens (Q12 B). Pure, so the
	 * self-test can try its edges.
	 *
	 * @param list<array<string,mixed>> $entries in reading order
	 * @return list<array{entries:list<array<string,mixed>>, ids:list<int>}>
	 */
	public static function group(array $entries): array
		{
		$lines = [];
		$cur   = null;

		foreach ($entries as $e)
			{
			if ($cur !== null)
				{
				$first = $cur['entries'][0];

				if ($first['actorKey'] === $e['actorKey'] && $first['action'] === $e['action'] && $first['place'] === $e['place']
					&& abs($e['ts'] - $first['ts']) <= self::GROUP_SECONDS)
					{
					$cur['entries'][] = $e;
					$cur['ids'][]     = $e['id'];
					continue;
					}

				$lines[] = $cur;
				}

			$cur = ['entries' => [$e], 'ids' => [$e['id']]];
			}

		if ($cur !== null)
			{
			$lines[] = $cur;
			}

		return $lines;
		}

	/**
	 * A grouped line as the templates draw it: the sentence as parts (text,
	 * and a link where there is one), the excerpt, and for a group, its
	 * entries drawn the same way.
	 *
	 * @param array{entries:list<array<string,mixed>>, ids:list<int>} $line
	 * @return array<string,mixed>
	 */
	private function render(array $line): array
		{
		$entries = $line['entries'];
		$first   = $entries[0];
		$n       = count($entries);

		$out = [
			'id'          => $first['id'],
			'ids'         => $line['ids'],
			'at'          => $first['at'],
			'lastAt'      => $entries[$n - 1]['at'],
			'actor'       => $first['actor'],
			'for'         => $first['for'],
			'action'      => $first['action'],
			'projectId'   => $first['projectId'],
			'projectName' => $first['projectName'],
			'count'       => $n,
			'parts'       => $n === 1 ? $this->parts($first) : $this->groupParts($entries),
			'excerpt'     => $n === 1 ? $first['excerpt'] : null,
			'children'    => [],
			];

		if ($n > 1)
			{
			foreach ($entries as $e)
				{
				$out['children'][] = ['id' => $e['id'], 'at' => $e['at'], 'parts' => $this->parts($e), 'excerpt' => $e['excerpt']];
				}
			}

		return $out;
		}

	/**
	 * The sentence for one entry, split at {thing} so the page can link it.
	 *
	 * @param array<string,mixed> $e
	 * @return list<array{text:string, href:?string}>
	 */
	private function parts(array $e): array
		{
		$pid   = (int) $e['projectId'];
		$says  = (string) ($this->actions->says($e['action']) ?? '{actor}: ' . $e['action']);
		$actor = $e['actor'] . ($e['for'] !== null ? ', for ' . $e['for'] : '');
		$says  = str_replace('{actor}', $actor, Words::fill($says, $pid));

		if ($e['action'] === 'item.added_several')
			{
			$count = (int) ($e['details']['count'] ?? 0);
			$says  = $actor . ' added ' . $count . ' ' . bfm_label('item', $count !== 1, true, $pid) . ($e['title'] !== null ? ' under {thing}' : '');
			}

		$thing = $e['title'] !== null ? '“' . $e['title'] . '”'
			: ($e['action'] === 'member.admin_joined' ? '' : 'the ' . bfm_label('item', false, true, $pid));
		$out   = [];
		$bits  = explode('{thing}', $says, 2);

		$out[] = ['text' => $bits[0], 'href' => null];

		if (count($bits) === 2)
			{
			$out[] = ['text' => $thing, 'href' => $e['title'] !== null ? $e['href'] : null];
			$out[] = ['text' => $bits[1] . $e['extra'], 'href' => null];
			}
		else
			{
			$out[0]['text'] .= $e['extra'];
			}

		// M2 Part 2 step 2b (M2-Q13 A): a row made for another person names them; then M1 Part 12 step
		// 22d (P12-Q8 A): a module line whose save was self-reported says so.
		$isModule = $this->actions->module((string) $e['action']) !== null;
		$out[]    = ['text' => ForPerson::note((array) ($e['details'] ?? []), $isModule, fn (int $id): string => $this->personName($id))
			. SelfReported::note((array) ($e['details'] ?? []), $isModule), 'href' => null];

		return self::linkActor(array_values(array_filter($out, static fn (array $p): bool => $p['text'] !== '')), $e);
		}

	/**
	 * C8 (Q22 A): the person's name at the start of a sentence becomes its
	 * own part, linked to their page, when the reader may open it. Pure.
	 *
	 * @param list<array{text:string, href:?string}> $parts
	 * @param array<string,mixed> $e
	 * @return list<array{text:string, href:?string}>
	 */
	public static function linkActor(array $parts, array $e): array
		{
		$href  = $e['actorHref'] ?? null;
		$actor = (string) ($e['actor'] ?? '');

		if ($href === null || $actor === '' || $parts === [] || $parts[0]['href'] !== null || !str_starts_with($parts[0]['text'], $actor))
			{
			return $parts;
			}

		$rest = substr($parts[0]['text'], strlen($actor));
		$lead = [['text' => $actor, 'href' => $href]];

		if ($rest !== '')
			{
			$lead[] = ['text' => $rest, 'href' => null];
			}

		return array_merge($lead, array_slice($parts, 1));
		}

	/**
	 * One line for a group: "Pat added 12 items under “Unit 3”".
	 *
	 * @param list<array<string,mixed>> $entries
	 * @return list<array{text:string, href:?string}>
	 */
	private function groupParts(array $entries): array
		{
		$first = $entries[0];
		$n     = count($entries);
		$actor = $first['actor'] . ($first['for'] !== null ? ', for ' . $first['for'] : '');
		$same  = count(array_unique(array_map(static fn (array $e): string => (string) $e['targetId'], $entries))) === 1;

		if ($same && $first['action'] !== 'comment.added')
			{
			// parts() links the person already.
			$parts   = $this->parts($first);
			$parts[] = ['text' => ' (' . $n . ' times)', 'href' => null];

			return $parts;
			}

		$pid   = (int) $first['projectId'];
		$itemW = $n . ' ' . bfm_label('item', true, true, $pid);
		$fileW = $n . ' ' . bfm_label('file', true, true, $pid);
		$items = static fn (string $verb): string => $verb . ' ' . $itemW;
		$files = static fn (string $verb): string => $verb . ' ' . $fileW;

		$what = match ($first['action'])
			{
			'item.created'    => $items('added'),
			'item.updated'    => $items('changed'),
			'item.assigned'   => 'changed who is assigned to ' . $itemW,
			'item.completed'  => 'marked ' . $itemW . ' done',
			'item.reopened'   => $items('reopened'),
			'item.moved'      => $items('moved'),
			'item.deleted'    => 'moved ' . $itemW . ' to the bin',
			'item.restored'   => $items('restored'),
			'item.purged'     => 'removed ' . $itemW . ' for good',
			'file.added'      => $files('uploaded'),
			'file.version_added' => 'uploaded new versions of ' . $fileW,
			'file.moved'      => $files('moved'),
			'file.deleted'    => 'moved ' . $fileW . ' to the bin',
			'file.restored'   => $files('restored'),
			'file.purged'     => 'removed ' . $fileW . ' for good',
			'comment.added'   => 'commented ' . $n . ' times on',
			default           => 'made ' . $n . ' changes like this',
			};

		if ($first['action'] === 'comment.added')
			{
			return self::linkActor([
				['text' => $actor . ' ' . $what . ' ', 'href' => null],
				['text' => $first['title'] !== null ? '“' . $first['title'] . '”' : 'the ' . bfm_label('item', false, true, $pid), 'href' => $first['href']],
				], $first);
			}

		$out = [['text' => $actor . ' ' . $what, 'href' => null]];

		if ($first['under'] !== null)
			{
			$out[0]['text'] .= ' under ';
			$out[]           = ['text' => '“' . $first['under'] . '”', 'href' => null];
			}

		return self::linkActor($out, $first);
		}

	// ========================================================== pieces

	/**
	 * The first 140 characters of a comment as it reads now, Markdown
	 * turned to plain text, cut on a word boundary (Q13 B). Pure; printed
	 * escaped by the template.
	 */
	public static function excerpt(string $body): string
		{
		$t = (string) preg_replace('/!\[[^\]]*\]\([^)]*\)/u', '', $body);
		$t = (string) preg_replace('/\[([^\]]*)\]\([^)]*\)/u', '$1', $t);
		$t = (string) preg_replace('/^\s{0,3}(#{1,6}|>|[-*+]|\d+[.)])\s+/mu', '', $t);
		$t = (string) preg_replace('/(\*\*|__|\*|_|~~|`)/u', '', $t);
		$t = trim((string) preg_replace('/\s+/u', ' ', $t));

		if (mb_strlen($t, 'UTF-8') <= self::EXCERPT)
			{
			return $t;
			}

		$cut   = mb_substr($t, 0, self::EXCERPT + 1, 'UTF-8');
		$space = mb_strrpos($cut, ' ', 0, 'UTF-8');

		if ($space !== false && $space > self::EXCERPT / 2)
			{
			$cut = mb_substr($cut, 0, $space, 'UTF-8');
			}
		else
			{
			$cut = mb_substr($cut, 0, self::EXCERPT, 'UTF-8');
			}

		return rtrim($cut, " ,.;:-") . '…';
		}

	/**
	 * The Site log's sentence, without links: thing names left out where the
	 * reader may not see the project (P-4 B).
	 *
	 * @param array<string,mixed> $r
	 */
	private function plainSentence(array $r, bool $full): string
		{
		$says  = $this->actions->says($r['action']) ?? '{actor}: ' . $r['action'];
		$d     = $r['details'];
		$thing = null;

		if ($full)
			{
			$thing = $r['name'] ?? (isset($d['title']) && is_string($d['title']) ? $d['title'] : (isset($d['name']) && is_string($d['name']) ? $d['name'] : null));

			if ($r['targetType'] === 'user' && $r['targetId'] !== null)
				{
				$thing = $this->personName($r['targetId']);
				}
			}

		$actor = $this->actorName($r) . ($r['for'] !== null ? ', for ' . $this->personName($r['for']) : '');

		return str_replace(
			['{actor}', '{thing}'],
			[$actor, $thing !== null ? '“' . $thing . '”' : 'something'],
			Words::fill($says, $r['projectId'] === null ? Words::ACCOUNT : (int) $r['projectId']),
			) . ForPerson::note(is_array($d) ? $d : [], $this->actions->module((string) $r['action']) !== null,
				fn (int $id): string => $this->personName($id))
			. SelfReported::note(is_array($d) ? $d : [], $this->actions->module((string) $r['action']) !== null);
		}

	/**
	 * Details as key and value text, nested values joined (the Site log
	 * prints both escaped). Nothing secret is ever stored there: ActivityLog
	 * refuses it.
	 *
	 * @param array<string,mixed> $d
	 * @return list<array{key:string, value:string}>
	 */
	public static function flatDetails(array $d): array
		{
		$out = [];

		foreach ($d as $k => $v)
			{
			$out[] = ['key' => str_replace('_', ' ', (string) $k), 'value' => self::valueText($v)];
			}

		return $out;
		}

	private static function valueText(mixed $v): string
		{
		if ($v === null)
			{
			return '(none)';
			}

		if (is_bool($v))
			{
			return $v ? 'yes' : 'no';
			}

		if (is_array($v))
			{
			$bits = [];

			foreach ($v as $k => $x)
				{
				$bits[] = (is_string($k) ? str_replace('_', ' ', $k) . ': ' : '') . self::valueText($x);
				}

			return $bits === [] ? '(none)' : implode(', ', $bits);
			}

		$s = (string) $v;

		return mb_strlen($s, 'UTF-8') > 300 ? mb_substr($s, 0, 300, 'UTF-8') . '…' : $s;
		}

	/**
	 * Date filters to entry numbers, once each (plan section 8).
	 *
	 * @param array<string,mixed> $q
	 * @return array{0:?int, 1:?int}
	 */
	private function bounds(array $q): array
		{
		$min = null;
		$max = null;

		if (isset($q['fromUtc']) && is_string($q['fromUtc']))
			{
			// Nothing on or after the start: no entry can match.
			$min = $this->reader->idAt($q['fromUtc'], true) ?? PHP_INT_MAX;
			}

		if (isset($q['toUtc']) && is_string($q['toUtc']))
			{
			$max = $this->reader->idAt($q['toUtc'], false) ?? 0;
			}

		return [$min, $max];
		}

	/**
	 * A Kind filter choice on the Site log: an action group ("item",
	 * "comments", "user_link") as words; one of the site's words is the
	 * account's own (the Site log is about every project).
	 */
	private static function groupLabel(string $group): string
		{
		$key = str_ends_with($group, 's') ? substr($group, 0, -1) : $group;

		if (in_array($key, Words::KEYS, true))
			{
			return bfm_label($key, $key !== $group, false, Words::ACCOUNT);
			}

		return ucfirst(str_replace('_', ' ', $group));
		}

	private function can(string $permission, int $projectId): bool
		{
		$key = $permission . '|' . $projectId;

		return $this->canCache[$key] ??= $this->permissions->can($permission, $projectId);
		}

	/** @param array<string,mixed> $r */
	private function actorName(array $r): string
		{
		if ($r['actor'] !== null)
			{
			return $this->personName($r['actor']);
			}

		$label = (string) $r['label'];

		return match (true)
			{
			$label === 'cleanup job'              => 'The nightly cleanup',
			$label === 'visitor'                  => 'A visitor',
			$label === 'install'                  => 'The installer',
			$label === \Bfm\Core\Update\UpdateAuto::LABEL => 'The nightly update',
			str_starts_with($label, 'migration ') => 'An upgrade (' . $label . ')',
			str_starts_with($label, 'bin/')       => 'A command-line tool (' . $label . ')',
			// M1 Part 11 step 21d: a module's reaction or clean-up ('module osh').
			str_starts_with($label, \Bfm\Core\Modules\ModuleReactionJob::LABEL) => 'The '
				. substr($label, strlen(\Bfm\Core\Modules\ModuleReactionJob::LABEL)) . ' module, automatically',
			default                               => ucfirst($label),
			};
		}

	private function personName(int $id): string
		{
		if ($this->people === null)
			{
			$this->people = [];

			foreach ($this->access->everyone() as $p)
				{
				$this->people[$p['id']] = $p['name'];
				}
			}

		return $this->people[$id] ?? 'Someone';
		}
	}
