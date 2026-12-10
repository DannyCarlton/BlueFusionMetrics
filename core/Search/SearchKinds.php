<?php
declare(strict_types=1);

namespace Bfm\Core\Search;

use PDO;

/**
 * Every kind of searchable thing (C7-BUILDPLAN.md section 4), registered
 * in code as CommentKinds and TagKinds are; a module adds its own in M1.
 *
 *   kind   the word stored in search_docs.kind ('item'); lower_snake, at
 *          most 40 characters
 *   noun   for the page ("item", "comment")
 *   read   fn (PDO $pdo, int $accountId, list<int> $ids): array<int, doc>
 *          reads those things from their own tables, keyed by id. An id
 *          left out is gone (or not searchable), and its row is removed.
 *   after  fn (PDO $pdo, int $accountId, int $afterId, int $limit): list<int>
 *          the next ids in order, for the rebuild (section 5)
 *   under  (Part 2) fn (PDO $pdo, int $accountId, list<int> $ids): array<kind, list<int>>
 *          what sits directly under or inside these things (an item's
 *          sub-items, comments and attached files; a folder's folders and
 *          files; a comment's files), so a change that carries down (the
 *          bin, done, a move) refreshes them too. Things in the bin count:
 *          their marks change with the place. Optional: none means nothing.
 *   table, projectColumn  (Part 2) the kind's own table and the column
 *          naming its project ('id' for projects themselves). Used to find
 *          rows of things removed for good, and every thing in a project
 *          (Copy project). Optional: a kind with no table is skipped there.
 *   place  (Part 3) fn (PDO $pdo, int $accountId, list<int> $ids): array<int, place>
 *          where each thing is opened and what it sits in, for the results
 *          page: url (an address inside the site, without the install's
 *          folder: '/projects/4/items/9') and under (words such as
 *          'under “Unit 3”', 'on “Essay draft”', 'in “Photos”', or null).
 *          Optional: a kind without one is shown without a link.
 *
 * A doc (what read returns per thing):
 *   groupKind, groupId  the thing a result is shown as (Q9 A): a comment's
 *                       item, discussion or file; anything else itself
 *   projectId           the project it is in
 *   needs               what a reader must hold in that project to see it
 *                       (project.view is always required and need not be
 *                       listed)
 *   authorId            who wrote or added it (the Person filter, P-5 A:
 *                       the person it belongs to, not who typed it for them)
 *   title               the name shown in results
 *   titleWords          whether the title's words are searched as a title
 *                       (false for a comment, whose title is its thing's)
 *   text                plain text (Markdown::toSearchText), uncapped
 *   done                a done item, or something on one (Hide done, P-4 A;
 *                       done and archived projects are read at search time)
 *   inBin               in the bin, itself or through what it sits in
 *   changedAt           its last change, 'Y-m-d H:i:s'
 *
 * Readers read the tables directly, never through the services: they see
 * everything, and who may see what is decided at search time (section 7).
 *
 * MODULE KINDS (M1 Part 10b step 20b, P10b-Q1 A to Q4 A). A module table
 * whose module.json says `search` is a kind of its own, `<id>_<table>`,
 * added by ModuleSearchKinds through add() like any other, and described
 * by addModule(): its module, its table, the column it shows, what a
 * reader must hold to open its row's page, its comment and file link
 * tables, and where its rows open. Core's comment and file readers use
 * that to read comments and files on module rows (CoreSearchKinds), the
 * search page to hold module rows to the host's own read condition at the
 * last check (SearchService), and the sweep to know a module's log lines
 * (SearchActions). Module kinds come after core's, by name (byte order),
 * so a build marked from one module kind (SearchSweep::markKinds) never
 * passes over core's.
 *
 * They are added the first time the list is asked (later()), not when it
 * is made: every page builds this registry (Deps holds SearchService), and
 * only a search, the sweep or a rebuild needs the module tables looked up.
 *
 * Machinery: never on Deps.
 */
final class SearchKinds
	{
	/** @var array<string, array{kind:string, noun:string, read:\Closure, after:\Closure, under:?\Closure, table:?string, projectColumn:string, place:?\Closure}> */
	private array $kinds = [];

	/** @var array<string, array{module:string, table:string, title:?string, needs:list<string>, comments:?string, files:?string, href:\Closure}> module kinds' facts */
	private array $modules = [];

	/** @var list<\Closure(self):void> adders run the first time the list is asked (later()) */
	private array $later = [];

	/** The core's six kinds (Q1 A). */
	public static function core(): self
		{
		$kinds = new self();
		CoreSearchKinds::register($kinds);

		return $kinds;
		}

	public function add(
		string $kind,
		string $noun,
		\Closure $read,
		\Closure $after,
		?\Closure $under = null,
		?string $table = null,
		string $projectColumn = 'project_id',
		?\Closure $place = null,
	): void
		{
		if (preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $kind) !== 1)
			{
			throw new \InvalidArgumentException("Search kind \"{$kind}\" is not a plain lower_snake name of at most 40 characters.");
			}

		if (isset($this->kinds[$kind]))
			{
			throw new \InvalidArgumentException("Search kind \"{$kind}\" is registered twice.");
			}

		if (trim($noun) === '')
			{
			throw new \InvalidArgumentException("Search kind \"{$kind}\" has no noun.");
			}

		// Named into SQL: plain lower_snake only.
		foreach (['table' => $table, 'project column' => $projectColumn] as $what => $name)
			{
			if ($name !== null && preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $name) !== 1)
				{
				throw new \InvalidArgumentException("Search kind \"{$kind}\": its {$what} is not a plain lower_snake name.");
				}
			}

		$this->kinds[$kind] = [
			'kind'          => $kind,
			'noun'          => $noun,
			'read'          => $read,
			'after'         => $after,
			'under'         => $under,
			'table'         => $table,
			'projectColumn' => $projectColumn,
			'place'         => $place,
			];
		}

	/**
	 * Kinds to add the first time the list is asked (module kinds; see the
	 * header). The adder calls add() and addModule() on this registry.
	 *
	 * @param \Closure(self):void $adder
	 */
	public function later(\Closure $adder): void
		{
		$this->later[] = $adder;
		}

	/**
	 * A module kind's facts (M1 Part 10b step 20b), after add():
	 *
	 *   module    the module's id
	 *   table     the table's full name (m_<id>_<table>)
	 *   title     the column a row is named by (module.json `shows`), or null: #<id>
	 *   needs     what a reader must hold in the row's project to open its page
	 *             (the page's `permission`), besides project.view
	 *   comments  its comment link table, or null when its rows take none
	 *   files     its file link table, or null
	 *   href      fn (int $projectId, int $rowId): string, the row's page
	 *
	 * @param array{module:string, table:string, title:?string, needs:list<string>, comments:?string, files:?string, href:\Closure} $facts
	 */
	public function addModule(string $kind, array $facts): void
		{
		if (!isset($this->kinds[$kind]))
			{
			throw new \LogicException("Search kind \"{$kind}\" is described as a module's before it is added.");
			}

		foreach (['table' => $facts['table'], 'title' => $facts['title'], 'comments' => $facts['comments'], 'files' => $facts['files']] as $what => $name)
			{
			if ($name !== null && preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $name) !== 1)
				{
				throw new \InvalidArgumentException("Search kind \"{$kind}\": its {$what} is not a plain lower_snake name.");
				}
			}

		$this->modules[$kind] = $facts;
		}

	/**
	 * A module kind's facts (addModule()), or null for one of core's or a
	 * kind not registered.
	 *
	 * @return array{module:string, table:string, title:?string, needs:list<string>, comments:?string, files:?string, href:\Closure}|null
	 */
	public function moduleOf(string $kind): ?array
		{
		$this->load();

		return $this->modules[$kind] ?? null;
		}

	/** @return list<string> the module kinds, in the order registered */
	public function moduleKinds(): array
		{
		$this->load();

		return array_keys($this->modules);
		}

	/**
	 * Every permission a module kind's rows need (their pages'), sorted:
	 * the search page asks which of them the reader holds in each project.
	 *
	 * @return list<string>
	 */
	public function moduleNeeds(): array
		{
		$this->load();
		$out = [];

		foreach ($this->modules as $m)
			{
			foreach ($m['needs'] as $p)
				{
				$out[$p] = true;
				}
			}

		$out = array_keys($out);
		sort($out, SORT_STRING);

		return $out;
		}

	public function has(string $kind): bool
		{
		$this->load();

		return isset($this->kinds[$kind]);
		}

	/** @return list<string> in the order registered (the rebuild's order) */
	public function kinds(): array
		{
		$this->load();

		return array_keys($this->kinds);
		}

	public function noun(string $kind): string
		{
		return $this->get($kind)['noun'];
		}

	/**
	 * @param list<int> $ids
	 * @return array<int, array<string,mixed>>
	 */
	public function read(string $kind, PDO $pdo, int $accountId, array $ids): array
		{
		if ($ids === [])
			{
			return [];
			}

		$docs = ($this->get($kind)['read'])($pdo, $accountId, $ids);

		if (!is_array($docs))
			{
			throw new \LogicException("The reader for search kind \"{$kind}\" did not return a list.");
			}

		return $docs;
		}

	/** @return list<int> */
	public function after(string $kind, PDO $pdo, int $accountId, int $afterId, int $limit): array
		{
		return array_map('intval', ($this->get($kind)['after'])($pdo, $accountId, $afterId, $limit));
		}

	/**
	 * What sits directly under or inside these things, by kind. Only
	 * registered kinds, ids above 0, each once; never the things asked about.
	 *
	 * @param list<int> $ids
	 * @return array<string, list<int>>
	 */
	public function under(string $kind, PDO $pdo, int $accountId, array $ids): array
		{
		$fn = $this->get($kind)['under'];

		if ($fn === null || $ids === [])
			{
			return [];
			}

		$got = $fn($pdo, $accountId, $ids);

		if (!is_array($got))
			{
			throw new \LogicException("The \"under\" reader for search kind \"{$kind}\" did not return a list.");
			}

		$out = [];

		foreach ($got as $k => $list)
			{
			if (!is_string($k) || !isset($this->kinds[$k]) || !is_array($list))
				{
				continue;
				}

			$clean = [];

			foreach ($list as $id)
				{
				$id = (int) $id;

				if ($id > 0 && !($k === $kind && in_array($id, $ids, true)))
					{
					$clean[$id] = $id;
					}
				}

			if ($clean !== [])
				{
				$out[$k] = array_values($clean);
				}
			}

		return $out;
		}

	/**
	 * Where these things are opened, and what they sit in (Part 3). Only
	 * well-formed answers are kept: a url must be a site address starting
	 * with one "/", and under plain text or null. A thing left out, or a
	 * kind with no place reader, is shown without a link.
	 *
	 * @param list<int> $ids
	 * @return array<int, array{url:string, under:?string}>
	 */
	public function places(string $kind, PDO $pdo, int $accountId, array $ids): array
		{
		$fn = $this->get($kind)['place'];

		if ($fn === null || $ids === [])
			{
			return [];
			}

		$got = $fn($pdo, $accountId, $ids);
		$out = [];

		foreach (is_array($got) ? $got : [] as $id => $p)
			{
			if (!is_array($p) || !isset($p['url']) || !is_string($p['url']) || preg_match('#\A/[^/\\\\]#', $p['url']) !== 1
				|| preg_match('/[\x00-\x20\x7f"<>]/', $p['url']) === 1)
				{
				continue;
				}

			$under = $p['under'] ?? null;
			$out[(int) $id] = ['url' => $p['url'], 'under' => is_string($under) && $under !== '' ? $under : null];
			}

		return $out;
		}

	/** The kind's own table, or null when it gave none. */
	public function table(string $kind): ?string
		{
		return $this->get($kind)['table'];
		}

	/** The column of the kind's table that names its project. */
	public function projectColumn(string $kind): string
		{
		return $this->get($kind)['projectColumn'];
		}

	/** @return array{kind:string, noun:string, read:\Closure, after:\Closure, under:?\Closure, table:?string, projectColumn:string, place:?\Closure} */
	private function get(string $kind): array
		{
		$this->load();

		return $this->kinds[$kind] ?? throw new \LogicException("No search kind \"{$kind}\" is registered.");
		}

	/** Runs the adders later() was given, once, in order. */
	private function load(): void
		{
		while ($this->later !== [])
			{
			$adder = array_shift($this->later);
			$adder($this);
			}
		}
	}
