<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Comments\CommentThing;
use Bfm\Core\Files\FileThing;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Projects\ProjectTree;
use Bfm\Core\Tags\TagThing;

/**
 * The handle core's comments, tags, files and search ask about a module row
 * (M1 Part 10b step 20b; finding 9 of M1-P10b-QUESTIONS-PROPOSED.md, P6-Q1 A
 * moved it here). One object a request, for every module kind drawn for the
 * account: "may this person see this row, is it locked, what is its name,
 * where does it open".
 *
 * A module kind is `<id>_<table>` (finding 3), for a table of a module drawn
 * for this account whose module.json entry takes search, comments, tags or
 * files and names its row's own page (`page`, P10b-Q4 A): a project page of
 * the module whose `row` is that table. The upload check holds every such
 * table to having a `project` column and not being `owned` (Q1 A, Q2 A).
 *
 * WHO SEES A ROW (P10b-Q6 A): the reader may open the row's own page. So:
 *   - the module is drawn for this account (on, ready, files as checked);
 *   - the row is one the reader may see: read through the host's own read
 *     condition (ModulePoints::row, ::rowsByIds), as every sheet reads it,
 *     so a row in the bin, another account's, one whose project the reader
 *     may not see or whose `item` column names an item they may not see, is
 *     never reached;
 *   - it has a project (Q1 A), and the reader holds the page's permission
 *     there.
 * Anything else is a 404, as core's things answer for one a person may not
 * see. A sheet that cannot be read is a fault (\RuntimeException), not a
 * 404: the page shows its notice.
 *
 * The reader is the person whose project rights apply (the person acted for
 * while the switch is on), as on every module page.
 *
 * WHAT ELSE IT SAYS
 *   locked    why comments, tags and files cannot change here, or null: the
 *             project, or one above it, is archived (core's words, C1 rule 9)
 *   mayClose  whether the reader may close and reopen the row's comments: a
 *             holder, in the row's project, of the `allow` of one of the
 *             table's change or remove actions (P10b-Q6 A)
 *   href      the row's page: /projects/<project>/<id>/<page, # the row>
 *
 * commentThing(), fileThing() and tagThing() make core's handles from it;
 * CommentKinds, FileKinds and TagKinds reach them through their add paths
 * in steps 20c and 20d, each kind registered from registrations(). The
 * search page's last check and the feed's rule for comments and files on
 * module rows use seen() (20b, 20c); a tag's pages use shown() and label()
 * (20d).
 *
 * FOLLOWS (step 20d, P10b-Q7 A, Q8 A). A table that takes comments, tags or
 * files, or whose rows a module's `notify` kind is fed by (a line one of its
 * actions on the table writes), has a follows table (m_<kind>_follows, made
 * by the site); facts()['follows'] says so, and such a table is a module
 * thing even when it takes nothing else (an owned table feeding "A pupil
 * finished"), so its row's page shows the Follow button.
 *
 * Machinery, built from closures (services.php): no database handle, no
 * engine of its own, so a self-test can stand each part in.
 */
final class ModuleThing
	{
	/** What a table may take that makes its rows module things. */
	public const USES = ['search', 'comments', 'tags', 'files'];

	/** Rows seen() reads at once. */
	private const CHUNK = 500;

	/** @var array<string,array<string,mixed>|null> kind => facts, once a request */
	private array $facts = [];

	/** @var array<string,string> kind => its `project` column, once a request */
	private array $projectColumns = [];

	/** partShown()'s answers this request, by "kind:id:part". @var array<string,bool> */
	private array $shownNow = [];

	/**
	 * @param \Closure():array<string,array<string,mixed>> $manifests the drawn modules' module.json, by id
	 *        (ModuleRegistry::drawnManifests)
	 * @param \Closure(string,string):array<string,string> $columns a module table's columns and types
	 *        (ModulePoints::target); throws \RuntimeException when they cannot be worked out
	 * @param \Closure(string,string,list<int>,list<string>):(array<int,array<string,mixed>>|false) $rows
	 *        those of the rows the reader may see, by id, through the host's read condition
	 *        (ModulePoints::rowsByIds); false when they could not be read
	 * @param \Closure(string,int):bool $can a permission held: in the project for a project
	 *        permission, site-wide for a site one
	 * @param \Closure():array<int,array<string,mixed>> $projects the account's project tree
	 *        (PermissionEngine::projects)
	 * @param \Closure(string):array<string,array<string,mixed>> $plan a drawn module's action
	 *        plan (ModuleRegistry::actions()['plan'])
	 * @param (\Closure(string,string,int,string):bool)|null $drawn M2 Part 2 step 2f (M2-Q6 A): whether
	 *        the row's own page, drawn now for the reader, places a part (module, table, row,
	 *        'files' or 'comments'; ModulePages::partDrawn). Asked only when a file is sent
	 *        (FileThing::$mayBeSent); null: the files of a row the reader may see are sent
	 */
	public function __construct(
		private readonly \Closure $manifests,
		private readonly \Closure $columns,
		private readonly \Closure $rows,
		private readonly \Closure $can,
		private readonly \Closure $projects,
		private readonly \Closure $plan,
		private readonly ?\Closure $drawn = null,
	)
		{
		}

	/**
	 * The module kinds drawn for this account, sorted; with $use, only those
	 * whose table takes it (search, comments, tags or files).
	 *
	 * @return list<string>
	 */
	public function kinds(?string $use = null): array
		{
		if ($use !== null && !in_array($use, self::USES, true))
			{
			throw new \InvalidArgumentException('A module table takes ' . implode(', ', self::USES) . ', not `' . $use . '`.');
			}

		$out = [];

		foreach (($this->manifests)() as $id => $m)
			{
			foreach (array_keys((array) ($m['tables'] ?? [])) as $table)
				{
				$kind  = $id . '_' . $table;
				$facts = $this->facts($kind);

				if ($facts !== null && ($use === null || in_array($use, $facts['takes'], true)))
					{
					$out[] = $kind;
					}
				}
			}

		sort($out, SORT_STRING);

		return $out;
		}

	/**
	 * What module.json says of a module kind drawn for this account, or null
	 * when it is not one: module, table, page (its path), permission (the
	 * page's), noun (the page's title), shows (or null), takes (of USES) and
	 * follows (it has a follows table: see the header).
	 *
	 * @return array{module:string, table:string, page:string, permission:string, noun:string, shows:?string, takes:list<string>, follows:bool}|null
	 */
	public function facts(string $kind): ?array
		{
		if (array_key_exists($kind, $this->facts))
			{
			return $this->facts[$kind];
			}

		$this->facts[$kind] = null;

		if (preg_match('/\A([a-z][a-z0-9]{1,11})_([a-z][a-z0-9_]*)\z/', $kind, $k) !== 1 || strlen($kind) > 40)
			{
			return null;
			}

		$m = ($this->manifests)()[$k[1]] ?? null;
		$t = is_array($m) ? ($m['tables'][$k[2]] ?? null) : null;

		if (!is_array($t) || !is_string($t['page'] ?? null))
			{
			return null;
			}

		$takes = [];

		foreach (self::USES as $use)
			{
			if ($use === 'search' ? is_array($t['search'] ?? null) : ($t[$use] ?? false) === true)
				{
				$takes[] = $use;
				}
			}

		$follows = array_intersect(['comments', 'tags', 'files'], $takes) !== [] || $this->notifies($k[1], $k[2], $m);

		if ($takes === [] && !$follows)
			{
			return null;
			}

		foreach ((array) ($m['pages'] ?? []) as $p)
			{
			if (is_array($p) && ($p['kind'] ?? null) === 'project' && ($p['path'] ?? null) === $t['page'] && ($p['row'] ?? null) === $k[2]
				&& is_string($p['permission'] ?? null))
				{
				return $this->facts[$kind] = [
					'module'     => $k[1],
					'table'      => $k[2],
					'page'       => $t['page'],
					'permission' => $p['permission'],
					'noun'       => ModuleManifest::tableWord($m, $k[2]), // P14-Q11 A
					'shows'      => is_string($t['shows'] ?? null) ? $t['shows'] : null,
					'takes'      => $takes,
					'follows'    => $follows,
					];
				}
			}

		return null;
		}

	/**
	 * One row as the reader may see it: kind, id, its project, its title
	 * (its `shows`, or #<id>), when its comments were closed (a table taking
	 * comments) and its page.
	 *
	 * @return array{kind:string, id:int, projectId:int, title:string, closedAt:?string, url:string}
	 * @throws NotFound for a row the reader may not see (see the header)
	 * @throws \RuntimeException when the module's sheets or table cannot be read
	 */
	public function see(string $kind, int $id): array
		{
		$f = $this->facts($kind);

		if ($f === null || $id < 1)
			{
			throw new NotFound();
			}

		$project = $this->projectColumn($kind, $f);
		$want    = [$project];

		if ($f['shows'] !== null)
			{
			$want[] = $f['shows'];
			}

		if (in_array('comments', $f['takes'], true))
			{
			$want[] = 'comments_closed_at';
			}

		$got = ($this->rows)($f['module'], $f['table'], [$id], $want);

		if ($got === false)
			{
			throw new \RuntimeException('`' . $kind . '`: the row could not be read.');
			}

		$row = $got[$id] ?? null;
		$pid = is_array($row) && $row[$project] !== null ? (int) $row[$project] : 0;

		if ($pid < 1 || !($this->can)($f['permission'], $pid))
			{
			throw new NotFound();
			}

		$title = $f['shows'] === null ? null : ($row[$f['shows']] ?? null);

		return [
			'kind'      => $kind,
			'id'        => $id,
			'projectId' => $pid,
			'title'     => $title === null || (string) $title === '' ? '#' . $id : (string) $title,
			'closedAt'  => isset($row['comments_closed_at']) ? (string) $row['comments_closed_at'] : null,
			'url'       => self::href($f['module'], $f['page'], $pid, $id),
			];
		}

	/**
	 * Of these rows, the ones the reader may open now (see the header), in
	 * the order given. [] for a kind that is not drawn here.
	 *
	 * @param list<int> $ids
	 * @return list<int>
	 * @throws \RuntimeException when the module's sheets or table cannot be read
	 */
	public function seen(string $kind, array $ids): array
		{
		return array_keys($this->shown($kind, $ids));
		}

	/**
	 * Of these rows, the ones the reader may open now (see the header), in
	 * the order given, each with its project, title (its `shows`, or #<id>)
	 * and page (step 20d: a tag's page lists them). [] for a kind that is not
	 * drawn here.
	 *
	 * @param list<int> $ids
	 * @return array<int, array{projectId:int, title:string, url:string}>
	 * @throws \RuntimeException when the module's sheets or table cannot be read
	 */
	public function shown(string $kind, array $ids): array
		{
		$f = $this->facts($kind);

		if ($f === null)
			{
			return [];
			}

		$ids     = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
		$project = $ids === [] ? '' : $this->projectColumn($kind, $f);
		$want    = $f['shows'] === null ? [$project] : [$project, $f['shows']];
		$ok      = [];

		foreach (array_chunk($ids, self::CHUNK) as $chunk)
			{
			$got = ($this->rows)($f['module'], $f['table'], $chunk, $want);

			if ($got === false)
				{
				throw new \RuntimeException('`' . $kind . '`: rows could not be read.');
				}

			foreach ($got as $id => $row)
				{
				$pid = $row[$project] === null ? 0 : (int) $row[$project];

				if ($pid > 0 && ($this->can)($f['permission'], $pid))
					{
					$title = $f['shows'] === null ? null : ($row[$f['shows']] ?? null);

					$ok[(int) $id] = [
						'projectId' => $pid,
						'title'     => $title === null || (string) $title === '' ? '#' . $id : (string) $title,
						'url'       => self::href($f['module'], $f['page'], $pid, (int) $id),
						];
					}
				}
			}

		$out = [];

		foreach ($ids as $id)
			{
			if (isset($ok[$id]))
				{
				$out[$id] = $ok[$id];
				}
			}

		return $out;
		}

	/**
	 * A kind's words for a list of things (step 20d, a tag's pages): the
	 * module's name (module.json `name`) and the row page's title ("Lesson").
	 * Null for a kind not drawn here.
	 *
	 * @return array{module:string, noun:string}|null
	 */
	public function label(string $kind): ?array
		{
		$f = $this->facts($kind);

		if ($f === null)
			{
			return null;
			}

		$m    = ($this->manifests)()[$f['module']] ?? [];
		$name = is_string($m['name'] ?? null) && trim((string) $m['name']) !== '' ? (string) $m['name'] : $f['module'];

		return ['module' => $name, 'noun' => $f['noun']];
		}

	/**
	 * Why nothing may be changed on the project's rows (comments, tags,
	 * files), ending "Unarchive it to {$what}."; null when they may. The
	 * project is named in its own word (bfm_label, M1 Part 14 step 24g).
	 */
	public function lockedReason(int $projectId, string $what): ?string
		{
		$tree = ($this->projects)();
		$arch = ProjectTree::firstWith($tree, $projectId, 'archivedAt');

		if ($arch === null)
			{
			return null;
			}

		$word = bfm_label('project', false, true, $projectId);

		return $arch === $projectId
			? 'This ' . $word . " is archived. Unarchive it to {$what}."
			: 'This ' . $word . ' is archived with "' . $tree[$arch]['name'] . "\". Unarchive that to {$what}.";
		}

	/**
	 * Whether the reader may close and reopen the comments of the kind's
	 * rows in this project: they hold the `allow` of one of its table's
	 * change or remove actions there (P10b-Q6 A).
	 */
	public function mayClose(string $kind, int $projectId): bool
		{
		$f = $this->facts($kind);

		if ($f === null)
			{
			return false;
			}

		foreach (($this->plan)($f['module']) as $p)
			{
			if (is_array($p) && ($p['table'] ?? null) === $f['table'] && in_array($p['kind'] ?? null, ['change', 'remove'], true)
				&& is_string($p['allow'] ?? null) && $p['allow'] !== '' && ($this->can)($p['allow'], $projectId))
				{
				return true;
				}
			}

		return false;
		}

	/**
	 * What CommentKinds, FileKinds or TagKinds register for each module kind
	 * drawn here whose table takes $use (comments or files, step 20c; tags,
	 * step 20d): noun (for messages,
	 * "Ben can't see this lesson": the row page's title in lower case), view
	 * (the row page's permission, beside core's project.view and comment.view
	 * or file.view, so a mention or a link needs it) and project (the table's
	 * `project` column). A kind whose table cannot be read is left out: its
	 * module's fault is said and counted (ModulePoints), and its rows' comments
	 * and files answer 404 until it is fixed.
	 *
	 * @return array<string, array{noun:string, view:list<string>, project:string}>
	 */
	public function registrations(string $use): array
		{
		if ($use !== 'comments' && $use !== 'files' && $use !== 'tags')
			{
			throw new \InvalidArgumentException('Module kinds are registered for comments, files or tags here, not `' . $use . '`.'); // word: for developers
			}

		$out = [];

		foreach ($this->kinds($use) as $kind)
			{
			$f = $this->facts($kind);

			if ($f === null)
				{
				continue;
				}

			try
				{
				$project = $this->projectColumn($kind, $f);
				}
			catch (\RuntimeException)
				{
				continue;
				}

			$noun = mb_strtolower(trim($f['noun']), 'UTF-8');

			$out[$kind] = [
				'noun'    => $noun === '' ? str_replace('_', ' ', $f['table']) : $noun,
				'view'    => $f['permission'] === 'project.view' ? [] : [$f['permission']],
				'project' => $project,
				];
			}

		return $out;
		}

	/**
	 * Core's comment handle (CommentKinds, step 20c). Files on its comments
	 * are sent only while the row's page draws {part comments} for the reader
	 * (M2 Part 2 step 2f). @throws NotFound|\RuntimeException
	 */
	public function commentThing(string $kind, int $id): CommentThing
		{
		$r = $this->see($kind, $id);

		return new CommentThing($kind, $id, $r['projectId'], $r['title'], $r['closedAt'], $this->mayClose($kind, $r['projectId']),
			$this->lockedReason($r['projectId'], 'comment on it'), // word: the verb
			null, $this->drawnNow($kind, $id, 'comments'));
		}

	/**
	 * Core's file handle (FileKinds, step 20c). Its files are sent only while
	 * the row's page draws {part files} for the reader (M2 Part 2 step 2f).
	 * @throws NotFound|\RuntimeException
	 */
	public function fileThing(string $kind, int $id): FileThing
		{
		$r = $this->see($kind, $id);

		return new FileThing($kind, $id, $r['projectId'], $r['title'],
			$this->lockedReason($r['projectId'], 'change its ' . bfm_label('file', true, true, $r['projectId'])),
			null, null, $this->drawnNow($kind, $id, 'files'));
		}

	/**
	 * The question FileThing::$mayBeSent asks (M2 Part 2 step 2f): the row's
	 * page, drawn when a file is sent, places the part. Null without $drawn.
	 *
	 * @return (\Closure():bool)|null
	 */
	private function drawnNow(string $kind, int $id, string $part): ?\Closure
		{
		if ($this->drawn === null || $this->facts($kind) === null)
			{
			return null;
			}

		return fn (): bool => $this->partShown($kind, $id, $part);
		}

	/**
	 * M2 Part 3 step 3f (P3-Q1 A): whether the row's own page, drawn now for
	 * the reader, places `{part $part}` ('comments', 'files' or 'tags'), so
	 * that what hangs on the row may be shown to them anywhere: the file's
	 * own pages, the comment's own pages, search results, feed lines and the
	 * notifications list ask this, as sending a file does (step 2f). Asked
	 * once a request for each row and part (a page is drawn each time).
	 * True without $drawn (nothing more to ask); false for a kind not drawn
	 * here.
	 */
	public function partShown(string $kind, int $id, string $part): bool
		{
		$key = $kind . ':' . $id . ':' . $part;

		if (isset($this->shownNow[$key]))
			{
			return $this->shownNow[$key];
			}

		$f = $this->facts($kind);

		return $this->shownNow[$key] = $f !== null
			&& ($this->drawn === null || ($this->drawn)($f['module'], $f['table'], $id, $part) === true);
		}

	/** Core's tag handle (TagKinds, step 20d). @throws NotFound|\RuntimeException */
	public function tagThing(string $kind, int $id): TagThing
		{
		$r = $this->see($kind, $id);

		return new TagThing($kind, $id, $r['projectId'], $r['title'], $this->lockedReason($r['projectId'], 'change its tags'));
		}

	/**
	 * Whether one of the module's `notify` kinds is fed by a line that one of
	 * its actions on this table writes (the rule ModuleCheck holds the table
	 * to when it makes the follows table). The plan's actions say which
	 * table each writes and which line it logs.
	 *
	 * @param array<string,mixed> $m the module's module.json
	 */
	private function notifies(string $module, string $table, array $m): bool
		{
		$lines = [];

		foreach ((array) ($m['notify'] ?? []) as $n)
			{
			foreach ((array) (is_array($n) ? ($n['lines'] ?? []) : []) as $line)
				{
				$lines[(string) $line] = true;
				}
			}

		if ($lines === [])
			{
			return false;
			}

		foreach (($this->plan)($module) as $p)
			{
			if (is_array($p) && ($p['table'] ?? null) === $table && is_string($p['log'] ?? null) && isset($lines[$p['log']]))
				{
				return true;
				}
			}

		return false;
		}

	/** A row's page: /projects/<project>/<id>/<page, its # the row's number>. */
	public static function href(string $module, string $page, int $projectId, int $rowId): string
		{
		return '/projects/' . $projectId . '/' . $module . '/' . str_replace('#', (string) $rowId, $page);
		}

	/**
	 * The kind's `project` column (one; held at upload).
	 *
	 * @param array{module:string, table:string} $f
	 * @throws \RuntimeException when the table's columns cannot be read or it has none
	 */
	private function projectColumn(string $kind, array $f): string
		{
		if (isset($this->projectColumns[$kind]))
			{
			return $this->projectColumns[$kind];
			}

		$found = array_keys(array_filter(($this->columns)($f['module'], $f['table']), static fn (string $t): bool => $t === 'project'));

		if (count($found) !== 1 || preg_match('/\A[a-z][a-z0-9_]*\z/', (string) $found[0]) !== 1)
			{
			throw new \RuntimeException('`' . $kind . '` has ' . count($found) . ' `project` columns; a module thing has one.'); // word: for developers
			}

		return $this->projectColumns[$kind] = (string) $found[0];
		}
	}
