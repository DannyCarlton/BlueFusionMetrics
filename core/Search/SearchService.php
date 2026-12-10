<?php
declare(strict_types=1);

namespace Bfm\Core\Search;

use Bfm\Core\Db\TenantContext;
use Bfm\Core\Error\Logger;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Projects\ProjectTree;
use Bfm\Core\Tags\TagName;
use Bfm\Core\Words\Words;

/**
 * Search, for the pages (C7-BUILDPLAN.md sections 6-8). What pages get as
 * Deps::search().
 *
 * Who may search (Q14 A): anyone logged in. Acting for Anna, you search as
 * Anna (B3): every permission below is asked about the person whose
 * project rights apply now.
 *
 * What may be found is worked out fresh for every search, never stored
 * (section 7):
 *   - the projects the searcher may see now (Permissions: a project in the
 *     bin, or under one, is not among them: rule 8; so search leaves them
 *     and everything in them out, as Part 2's item 16 requires);
 *   - in each, which "see" permissions they hold there; a stored doc is a
 *     candidate only where every permission its needs names is held. The
 *     projects are grouped by what is held, and each group's allowed needs
 *     values (every combination of what is held) go to SearchFinder as one
 *     project list: a few lists, whatever the number of projects;
 *   - open projects they have not joined are included (Q4 A) and marked;
 *   - filters (Q10 A) narrow that: a project and its sub-projects (or that
 *     project only), a kind, a person, a tag (only where tag.view is held,
 *     so the filter never says what an unseen tag is on), Hide done (P-4 A:
 *     done items and what is on them, and every done or archived project).
 * No query ever names another account.
 *
 * Before searching, the account's search list catches up with the log
 * (Q12 A, SearchSweep::catchUp); a failure there is logged and the search
 * goes on with the list as it is.
 *
 * The last check before showing (stated): each result on the page, and
 * each comment shown under it, is read again from its own table and
 * checked again: gone, in the bin, moved out of reach or out of the
 * filters' projects, or no longer visible: dropped from the page, and its
 * stored row refreshed (when the account's lock is free at that moment).
 *
 * MODULE ROWS (M1 Part 10b step 20b). A module row needs its page's
 * permission in its project (ModuleSearchKinds). Those permissions are not
 * "see" permissions, so each is asked on its own and added to every
 * combination of the core's (combinationsWith()): a few more values, never
 * every combination of every module's. A module that is off for the
 * account registers no permission, so the reader holds none of its, and its
 * rows are left out. At the last check each module row on the page is also
 * read again through the host's own read condition, as the reader
 * ($moduleSeen: ModuleThing::seen), so a result never shows a row whose
 * page would answer 404 (an item column the reader may not see, an owner
 * rule, a module turned off since). Such a row is dropped from the page and
 * its stored row left as it is: it is right, only not for this reader.
 *
 * WORDS (M1 Part 14 step 24g; P14-Q4 A; 24e reading 1). Each result carries
 * its project's id (`projectId`: for a project, itself), so the page words
 * the result's kind and its comment lines for that project; the page's
 * projects' kinds are read once (Words::prime).
 *
 * Nothing of a search is kept (stated): no log entry, no table, no
 * setting. The page is sent no-store (Response::html); the error log
 * leaves the words out of a /search address (Logger).
 *
 * A deliberate addition to Deps: it only reads (the refreshes are of the
 * search list, a copy), answers only about the person making the request,
 * and returns words, numbers and addresses inside the site.
 */
final class SearchService
	{
	/** The Kind filter's choices: key => the kinds of things shown (folders with files). */
	public const KIND_FILTERS = [
		'project'    => ['project'],
		'item'       => ['item'],
		'discussion' => ['discussion'],
		'comment'    => null,
		'file'       => ['file', 'folder'],
		];

	public const MAX_PAGES = SearchFinder::COUNT_CAP / SearchFinder::PAGE;

	/**
	 * @param (\Closure(string, list<int>):list<int>)|null $moduleSeen of these rows of a module kind, the
	 *        ones the reader may open now (ModuleThing::seen); null: no module row is ever shown
	 * @param (\Closure(string, int, string):bool)|null $partShown M2 Part 3 step 3f (P3-Q1 A): whether a
	 *        module row's page, drawn now for the reader, places a part (ModuleThing::partShown); its
	 *        comments are listed under it only then. Null: nothing more to ask
	 * @param (\Closure(int):bool)|null $fileHeld step 3f: whether the reader may reach a file now at
	 *        its own page (FileService::held: a module row's files only while its page shows them).
	 *        Null: nothing more to ask
	 */
	public function __construct(
		private readonly Permissions $permissions,
		private readonly PermissionEngine $engine,
		private readonly TenantContext $tenant,
		private readonly SearchFinder $finder,
		private readonly SearchSweep $sweep,
		private readonly SearchIndexer $indexer,
		private readonly UserAccessStore $access,
		private readonly Logger $logger,
		private readonly ?\Closure $moduleSeen = null,
		private readonly ?\Closure $partShown = null,
		private readonly ?\Closure $fileHeld = null,
	)
		{
		}

	/**
	 * The project a page's address is under (/projects/{id} and anything
	 * below it), or null. $base is the install's folder ('' at a host's
	 * root). Pure: the box's project is decided by boxProject().
	 */
	public static function projectInPath(string $requestUri, string $base): ?int
		{
		$path = (string) strtok($requestUri, '?#');

		if ($base !== '')
			{
			if (!str_starts_with($path, $base . '/'))
				{
				return null;
				}

			$path = substr($path, strlen($base));
			}

		return preg_match('#\A/projects/([1-9]\d{0,17})(?:/|\z)#', $path, $m) === 1 ? (int) $m[1] : null;
		}

	/**
	 * The top bar's box on a project's pages (Q11 A): the project, when the
	 * person may see it, so the box searches it and its sub-projects.
	 *
	 * @return array{id:int, name:string}|null
	 */
	public function boxProject(int $projectId): ?array
		{
		if ($projectId < 1 || !$this->permissions->can('project.view', $projectId))
			{
			return null;
			}

		$p = $this->engine->project($projectId);

		return $p === null ? null : ['id' => $projectId, 'name' => (string) $p['name']];
		}

	/**
	 * One page of results, and everything the page shows around them.
	 *
	 * $q (all optional): q (what was typed), kind (a KIND_FILTERS key),
	 * project (id), only (bool), person (user id), tag (a tag name),
	 * hideDone (bool), newest (bool), page (1-25).
	 *
	 * @param array<string,mixed> $q
	 * @return array<string,mixed>
	 * @throws NotFound for a project the person may not see
	 */
	public function search(array $q): array
		{
		$accountId = $this->tenant->accountId();
		$subject   = $this->permissions->projectSubjectId() ?? throw new \LogicException('Search needs a logged-in person: is the route inside RequireLogin?');
		$query     = SearchQuery::parse(is_string($q['q'] ?? null) ? $q['q'] : '');
		$tree      = $this->engine->projects();
		$visible   = array_flip($this->permissions->visibleProjectIds());
		$hideDone  = !empty($q['hideDone']);
		$page      = max(1, min((int) self::MAX_PAGES, (int) ($q['page'] ?? 1)));
		$kindKey   = is_string($q['kind'] ?? null) && array_key_exists($q['kind'], self::KIND_FILTERS) ? $q['kind'] : null;
		$tagName   = is_string($q['tag'] ?? null) ? TagName::clean($q['tag']) : '';
		$tagKey    = $tagName === '' || TagName::problem($tagName) !== null ? null : TagName::key($tagName);
		$person    = isset($q['person']) && is_int($q['person']) && $q['person'] > 0 ? $q['person'] : null;

		// ------------------------------------------------ which projects
		$project = null;
		$only    = !empty($q['only']);

		if (isset($q['project']) && is_int($q['project']))
			{
			if (!isset($visible[$q['project']]))
				{
				throw new NotFound();
				}

			$project = $q['project'];
			}

		if ($project !== null)
			{
			$subs = array_values(array_filter(ProjectTree::beneath($tree, $project), static fn (int $p): bool => isset($visible[$p])));
			$ids  = $only ? [$project] : array_merge([$project], $subs);
			}
		else
			{
			$subs = [];
			$ids  = array_keys($visible);
			}

		// ---------------------------------------- what is held, and where
		[$scope, $allowed, $tagProjects] = $this->scope($ids, $tree, $tagKey !== null, $hideDone);

		$out = [
			'typed'    => $query->typed,
			'empty'    => $query->isEmpty(),
			'cut'      => $query->cut(),
			'building' => false,
			'count'    => 0,
			'more'     => false,
			'page'     => $page,
			'pages'    => 0,
			'hasNext'  => false,
			'results'  => [],
			'dropped'  => 0,
			'filters'  => [
				'kind'     => $kindKey,
				'project'  => $project,
				'only'     => $only,
				'person'   => $person,
				'tag'      => $tagKey === null ? null : $tagName,
				'hideDone' => $hideDone,
				'newest'   => !empty($q['newest']),
				],
			'scope'    => [
				'project'     => $project === null ? null : ['id' => $project, 'name' => (string) $tree[$project]['name']],
				'hasSubs'     => $subs !== [],
				'projectIds'  => $ids,
				],
			'kinds'    => array_keys(self::KIND_FILTERS),
			'tags'     => $this->finder->tagNames($accountId, $tagProjects),
			];

		if ($query->isEmpty())
			{
			$out['building'] = $this->sweep->isBuilding($accountId);

			return $out;
			}

		// ------------------------------------- the list catches up first
		try
			{
			$out['building'] = $this->sweep->catchUp($accountId)['building'];
			}
		catch (\Throwable $e)
			{
			$this->logger->logThrowable('error', $e, 'Search: catching up before a search failed; searched the list as it was.');
			$out['building'] = $this->sweep->isBuilding($accountId);
			}

		// ------------------------------------------------------- finding
		$found = $this->finder->find($accountId, $query, $scope, [
			'docKinds'   => $kindKey === 'comment' ? ['comment'] : null,
			'groupKinds' => $kindKey === null ? null : self::KIND_FILTERS[$kindKey],
			'person'     => $person,
			'tagKey'     => $tagKey,
			'hideDone'   => $hideDone,
			], $page, !empty($q['newest']));

		$out['page']    = $found['page'];
		$out['count']   = $found['count'];
		$out['more']    = $found['more'];
		$out['hasNext'] = $found['hasNext'];
		$out['pages']   = (int) min(self::MAX_PAGES, (int) ceil($found['count'] / SearchFinder::PAGE));

		[$out['results'], $out['dropped'], $hidden] = $this->show($accountId, $subject, $query, $found['groups'], $allowed, $tree, $visible, $hideDone, $tagKey !== null && $tagKey !== '');

		// E2 6d (finding 22, Danny's A): a result the last check hides from
		// this reader (a module row or file whose page they may not open, a
		// locked lesson's comments) is not in the count or the "left off"
		// line: only rows that really changed are. Counted from this page's
		// rows: one hidden on a page not shown still counts until that page
		// is shown (its words never are).
		if ($hidden > 0)
			{
			$out['count'] = max(0, $out['count'] - $hidden);
			$out['pages'] = (int) min(self::MAX_PAGES, (int) ceil($out['count'] / SearchFinder::PAGE));
			}

		return $out;
		}

	// ================================================================ scope

	/**
	 * The scope for SearchFinder, the allowed needs values per project (for
	 * the last check), and the projects whose tags the Tag filter may name.
	 *
	 * @param list<int> $ids projects searched, all visible
	 * @param array<int, array<string,mixed>> $tree
	 * @return array{0:list<array{needs:list<string>, projects:list<int>}>, 1:array<int, array<string,true>>, 2:list<int>}
	 */
	private function scope(array $ids, array $tree, bool $tagFilter, bool $hideDone): array
		{
		$registry = $this->engine->registry();

		// Core's "see" permissions only: a module's .view names nothing
		// searched but its pages' (asked below, one at a time).
		$views = array_values(array_filter($registry->viewNames(),
			static fn (string $v): bool => $v !== 'project.view' && ($registry->get($v)['source'] ?? '') === 'core'));
		sort($views);

		// M1 Part 10b step 20b: what module rows need (their pages'
		// permissions), project permissions registered for this account.
		$extra = array_values(array_filter($this->finder->kinds()->moduleNeeds(),
			static fn (string $p): bool => $p !== 'project.view' && !in_array($p, $views, true) && $registry->scopeOf($p) === 'project'));

		$groups  = [];
		$allowed = [];
		$tags    = [];

		foreach ($ids as $p)
			{
			if ($hideDone && self::doneOrArchived($tree, $p))
				{
				continue;
				}

			$held = [];

			foreach ($views as $v)
				{
				if ($this->permissions->can($v, $p))
					{
					$held[] = $v;
					}
				}

			if (in_array('tag.view', $held, true))
				{
				$tags[] = $p;
				}
			elseif ($tagFilter)
				{
				// The Tag filter never looks where tags cannot be seen.
				continue;
				}

			$alone = [];

			foreach ($extra as $m)
				{
				if ($this->permissions->can($m, $p))
					{
					$alone[] = $m;
					}
				}

			$key = implode(',', $held) . '|' . implode(',', $alone);
			$groups[$key][] = $p;
			}

		$scope = [];

		foreach ($groups as $key => $projects)
			{
			[$core, $alone] = explode('|', $key, 2);
			$needs = self::combinationsWith($core === '' ? [] : explode(',', $core), $alone === '' ? [] : explode(',', $alone));
			$scope[] = ['needs' => $needs, 'projects' => $projects];

			$flip = array_fill_keys($needs, true);

			foreach ($projects as $p)
				{
				$allowed[$p] = $flip;
				}
			}

		return [$scope, $allowed, $tags];
		}

	/**
	 * Every needs value a holder of $held may see: each combination of
	 * them, written as SearchIndexer::checked() writes needs (sorted,
	 * joined by commas; "" for none).
	 *
	 * @param list<string> $held
	 * @return list<string>
	 */
	public static function combinations(array $held): array
		{
		sort($held);
		$out = [''];

		foreach ($held as $perm)
			{
			foreach ($out as $existing)
				{
				$parts = $existing === '' ? [] : explode(',', $existing);
				$parts[] = $perm;
				sort($parts);
				$out[] = implode(',', $parts);
				}
			}

		$out = array_values(array_unique($out));
		sort($out);

		return $out;
		}

	/**
	 * combinations($held), and each of them with one of $alone added (M1 Part
	 * 10b step 20b): a module row needs its page's permission and, for a
	 * comment or file on it, comment.view or file.view, never two module
	 * permissions at once. Written as SearchIndexer::checked() writes needs.
	 *
	 * @param list<string> $held  core "see" permissions held
	 * @param list<string> $alone module rows' permissions held
	 * @return list<string>
	 */
	public static function combinationsWith(array $held, array $alone): array
		{
		$base = self::combinations($held);
		$out  = $base;

		foreach (array_unique($alone) as $m)
			{
			foreach ($base as $existing)
				{
				$parts = $existing === '' ? [] : explode(',', $existing);

				if (in_array($m, $parts, true))
					{
					continue;
					}

				$parts[] = $m;
				sort($parts);
				$out[] = implode(',', $parts);
				}
			}

		$out = array_values(array_unique($out));
		sort($out);

		return $out;
		}

	/** @param array<int, array<string,mixed>> $tree */
	private static function doneOrArchived(array $tree, int $p): bool
		{
		return ($tree[$p]['completedAt'] ?? null) !== null || ProjectTree::firstWith($tree, $p, 'archivedAt') !== null;
		}

	// ========================================== the last check, and words

	/**
	 * The page's results, each read again from its own table and checked
	 * again (stated), with what the page shows.
	 *
	 * @param list<array{kind:string, id:int, ownDoc:?int, comments:int, commentDocs:list<int>}> $groups
	 * @param array<int, array<string,true>> $allowed
	 * @param array<int, array<string,mixed>> $tree
	 * @param array<int,int> $visible
	 * @return array{0:list<array<string,mixed>>, 1:int, 2:int} results, dropped (changed), hidden (not for this reader)
	 */
	private function show(int $accountId, int $subject, SearchQuery $query, array $groups, array $allowed, array $tree, array $visible, bool $hideDone, bool $byTag = false): array
		{
		if ($groups === [])
			{
			return [[], 0, 0];
			}

		// Stored rows of the comments shown, for their things' ids.
		$commentDocIds = [];

		foreach ($groups as $g)
			{
			foreach ($g['commentDocs'] as $d)
				{
				$commentDocIds[] = $d;
				}
			}

		$stored = $this->finder->docs($accountId, $commentDocIds);

		// What to read again: each group's thing, each comment shown.
		$want = [];

		foreach ($groups as $g)
			{
			$want[$g['kind']][] = $g['id'];
			}

		foreach ($stored as $s)
			{
			$want[$s['kind']][] = $s['thingId'];
			}

		$fresh  = [];
		$places = [];

		foreach ($want as $kind => $ids)
			{
			try
				{
				$fresh[$kind]  = $this->finder->fresh($accountId, $kind, $ids);
				$places[$kind] = $this->finder->places($accountId, $kind, $ids);
				}
			catch (\PDOException $e)
				{
				throw $e;
				}
			catch (\Throwable $e)
				{
				$this->logger->logThrowable('error', $e, "Search: {$kind} could not be read again; left off the results page.");
				$fresh[$kind]  = [];
				$places[$kind] = [];
				}
			}

		$ok = static function (?array $d) use ($allowed, $tree, $hideDone): bool
			{
			return $d !== null
				&& !$d['inBin']
				&& isset($allowed[$d['projectId']][$d['needs']])
				&& (!$hideDone || (!$d['done'] && !self::doneOrArchived($tree, $d['projectId'])));
			};

		// M1 Part 10b step 20b: module rows the reader may open now, read
		// through the host's own condition (see the header).
		$opens = $this->moduleRowsSeen($groups);

		$names   = $this->names();
		$stale   = [];
		$results = [];
		$dropped = 0;   // changed since the list was made (finding 22: counted)
		$hidden  = 0;   // right, but not for this reader (finding 22: not counted)

		foreach ($groups as $g)
			{
			$thing = $fresh[$g['kind']][$g['id']] ?? null;

			if (!$ok($thing))
				{
				$stale[$g['kind']][] = $g['id'];
				$dropped++;
				continue;
				}

			if ($opens !== null && isset($opens[$g['kind']]) && !isset($opens[$g['kind']][$g['id']]))
				{
				$hidden++;
				continue;
				}

			// M2 Part 3 step 3f (P3-Q1 A): a file reached only where its page lets it
			// be (a module row's, while the row's page shows its files).
			if ($g['kind'] === 'file' && $this->fileHeld !== null && ($this->fileHeld)((int) $g['id']) !== true)
				{
				$hidden++;
				continue;
				}

			// E2 6d (finding 23): with the Tag filter, a module row is listed as
			// carrying the tag only while its page shows its tags to the reader.
			if ($byTag && $this->partShown !== null && $this->finder->kinds()->moduleOf($g['kind']) !== null
				&& ($this->partShown)($g['kind'], (int) $g['id'], 'tags') !== true)
				{
				$hidden++;
				continue;
				}

			// ... and a module row's comments listed under it only while its page shows them.
			$commentsShown = $this->partShown === null || $this->finder->kinds()->moduleOf($g['kind']) === null
				|| $g['commentDocs'] === [] || ($this->partShown)($g['kind'], (int) $g['id'], 'comments') === true;
			$comments      = [];

			foreach ($commentsShown ? $g['commentDocs'] : [] as $docId)
				{
				$s = $stored[$docId] ?? null;
				$c = $s === null ? null : ($fresh[$s['kind']][$s['thingId']] ?? null);

				if ($s === null || !$ok($c) || $c['groupKind'] !== $g['kind'] || $c['groupId'] !== $g['id'])
					{
					if ($s !== null)
						{
						$stale[$s['kind']][] = $s['thingId'];
						}

					continue;
					}

				$comments[] = [
					'url'    => $places[$s['kind']][$s['thingId']]['url'] ?? null,
					'author' => $c['authorId'] === null ? null : ($names[$c['authorId']] ?? 'Someone'),
					'at'     => $c['changedAt'],
					'pieces' => SearchExcerpt::pieces(SearchWords::cap($c['text']), $query, 1),
					];
				}

			if ($g['ownDoc'] === null && $comments === [])
				{
				// Its comments are hidden from this reader, or they changed.
				$commentsShown ? $dropped++ : $hidden++;
				continue;
				}

			$pid   = $thing['projectId'];
			$place = $places[$g['kind']][$g['id']] ?? null;

			$results[] = [
				'kind'         => $g['kind'],
				'projectId'    => (int) $pid,
				'noun'         => $this->finder->kinds()->noun($g['kind']),
				'title'        => $thing['title'],
				'url'          => $place['url'] ?? null,
				'under'        => $place['under'] ?? null,
				'path'         => $this->path($tree, $visible, $g['kind'] === 'project' ? ($tree[$pid]['parentId'] ?? null) : $pid),
				'done'         => $thing['done'] || ($tree[$pid]['completedAt'] ?? null) !== null,
				'archived'     => ProjectTree::firstWith($tree, $pid, 'archivedAt') !== null,
				'notMember'    => !$this->isMember($subject, $pid),
				'pieces'       => $g['ownDoc'] === null ? [] : SearchExcerpt::pieces(SearchWords::cap($thing['text']), $query, 2),
				'comments'     => $comments,
				'moreComments' => $commentsShown ? max(0, $g['comments'] - count($comments)) : 0,
				];
			}

		$this->refreshStale($accountId, $stale);

		Words::active()?->prime(array_column($results, 'projectId'));

		return [$results, $dropped, $hidden];
		}

	/**
	 * Of the page's module rows, by kind, the ones the reader may open now
	 * (id => true); a kind none of whose rows may be opened maps to []. Null
	 * when the page holds no module row. Without $moduleSeen, or when it
	 * fails (logged), none may be opened.
	 *
	 * @param list<array{kind:string, id:int}> $groups
	 * @return array<string, array<int,true>>|null
	 */
	private function moduleRowsSeen(array $groups): ?array
		{
		$kinds = $this->finder->kinds();
		$want  = [];

		foreach ($groups as $g)
			{
			if ($kinds->moduleOf($g['kind']) !== null)
				{
				$want[$g['kind']][] = $g['id'];
				}
			}

		if ($want === [])
			{
			return null;
			}

		$out = [];

		foreach ($want as $kind => $ids)
			{
			$out[$kind] = [];

			if ($this->moduleSeen === null)
				{
				continue;
				}

			try
				{
				foreach (($this->moduleSeen)($kind, array_values(array_unique($ids))) as $id)
					{
					$out[$kind][(int) $id] = true;
					}
				}
			catch (\Throwable $e)
				{
				$this->logger->logThrowable('error', $e, "Search: rows of {$kind} could not be read as the reader; left off the results page.");
				}
			}

		return $out;
		}

	/**
	 * The stored rows the last check found out of date are refreshed, if
	 * the account's lock is free now (the sweep would do it within a
	 * minute anyway). Never stops the page.
	 *
	 * @param array<string, list<int>> $stale
	 */
	private function refreshStale(int $accountId, array $stale): void
		{
		if ($stale === [])
			{
			return;
			}

		try
			{
			$this->indexer->withLock($accountId, 0, function () use ($accountId, $stale): void
				{
				foreach ($stale as $kind => $ids)
					{
					$this->indexer->refresh($accountId, $kind, array_values(array_unique($ids)));
					}
				});
			}
		catch (\Throwable $e)
			{
			$this->logger->logThrowable('error', $e, 'Search: refreshing rows the last check found out of date failed.');
			}
		}

	/**
	 * "Year 2026 › English": the projects at and above $pid that the person
	 * may see, from the top down. Null for none.
	 *
	 * @param array<int, array<string,mixed>> $tree
	 * @param array<int,int> $visible
	 */
	private function path(array $tree, array $visible, ?int $pid): ?string
		{
		if ($pid === null)
			{
			return null;
			}

		$names = [];

		foreach (array_reverse(ProjectTree::upward($tree, $pid)) as $p)
			{
			if (isset($visible[$p]))
				{
				$names[] = (string) $tree[$p]['name'];
				}
			}

		return $names === [] ? null : implode(' › ', $names);
		}

	private function isMember(int $subject, int $projectId): bool
		{
		$m = $this->engine->membership($subject, $projectId);

		return $m !== null && $m['row']['state'] === 'member';
		}

	/** @return array<int,string> */
	private function names(): array
		{
		$out = [];

		foreach ($this->access->everyone() as $p)
			{
			$out[(int) $p['id']] = (string) $p['name'];
			}

		return $out;
		}
	}
