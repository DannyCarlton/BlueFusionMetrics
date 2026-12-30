<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Db\TenantContext;

/**
 * Project kinds (M1 Part 13 step 23b; M1-P13-QUESTIONS-PROPOSED.md, P13-Q1,
 * Q2, Q3, Q6 and Q7 A): what modules say about the kinds of project they
 * bring (module.json `kinds`, read by ModuleManifest), and what the database
 * says about the projects that carry them (projects.kind, migration 0016).
 *
 * Machinery: never on Deps. ProjectService asks it (on(), known(), rowsFor());
 * ModuleAdminService asks inUse() when an update or an accept would take a
 * kind back; Part 17's "Delete its data" and "Remove from the site" call
 * projectsOf(), clearAccount() and inUse() (P13-Q6 A; see below).
 *
 * ---------------------------------------------------------------------------
 * ON, OFF AND KNOWN (P13-Q6 A)
 * ---------------------------------------------------------------------------
 * on()     the kinds of the modules drawn for this account (ModuleRegistry::
 *          drawn(): on here, ready, files as checked, every module it needs
 *          drawn too), in drawn order, each module's in module.json's order.
 *          Only these make "New <kind>" buttons, fill the Setup page's
 *          select and the Projects page's filter, show in a project's row and
 *          header, and reach a sheet as $project.kind
 * known()  every kind of every ready module on the site, whether or not it is
 *          on here, with `on` saying which: the Setup page names an off one
 *          ("Course: Open Schoolhouse is off") and keeps it, so On brings it
 *          back. A project whose kind no ready module declares any more (a
 *          module faulty or not ready) shows the kind's own name the same way
 *
 * A kind's module is the part of its name before the first _: a module id
 * has no _ (ModuleManifest::MODULE_ID), and every kind name starts with its
 * module's id and _ (ModuleManifest::KIND_NAME).
 *
 * ---------------------------------------------------------------------------
 * A PROJECT'S ROWS OF A MODULE (P13-Q3 A)
 * ---------------------------------------------------------------------------
 * rowsFor() counts a module's rows that name a project, binned ones
 * included (a restore would bring them back to a project of another kind).
 * The tables are read from the database, as ModuleThingPurger finds them
 * (information_schema): every table m_<id>_<table> with a column that is a
 * key to projects. The site's link tables (comments, tags and the rest) are
 * left out: their rows hang on a row of the module's own tables, so they add
 * nothing a person would count. So a module that is off, or whose files no
 * longer read, is counted the same, and a name reaches SQL only after the
 * module table pattern.
 *
 * ---------------------------------------------------------------------------
 * PART 17 (P13-Q6 A)
 * ---------------------------------------------------------------------------
 * "Delete its data" sets this account's projects of the module's kinds back
 * to plain, listed by name on its confirm page: projectsOf() for the list,
 * clearAccount() inside its transaction (the caller logs each project as
 * project.kind_changed). clearAccount() also removes the account's words for
 * the module's kinds (account_words rows with the kind set, P14-Q6 A): they
 * are kept while the module is only off, and go with the rest of its data. "Remove from the site" is refused while any project
 * on the site has one of its kinds: inUse(), site-wide, with the count. Both
 * buttons are Part 17's; the rules are here so the two cannot drift.
 *
 * ---------------------------------------------------------------------------
 * PAGES AND TABS BY KIND (Part 13 step 23c, P13-Q5 A)
 * ---------------------------------------------------------------------------
 * opensOn() is the one rule for which projects a module's project page opens
 * on: one naming no `kinds` opens on every project; one naming some opens
 * only where the project's kind (as on() sees it, so null while the module is
 * off) is among them. ModulePages answers 404 by it, and tabs() lists by it,
 * so a tab is never drawn for a page that would answer 404. tabs() gives the
 * project pages with a `tab`, drawn modules in drawn order and each module's
 * pages in module.json's order; ProjectService::head() keeps those whose
 * permission the reader holds in the project. A manifest cached before step
 * 23c has neither key and reads as "every project, no tab".
 *
 * ---------------------------------------------------------------------------
 * A KIND'S WORDS (Part 14 step 24c, P14-Q5 A)
 * ---------------------------------------------------------------------------
 * Each entry carries `words`: key => [singular, plural] for the site's words
 * other than "project" that the kind's module.json gives (ModuleManifest::
 * kind()), [] for none. Core\Words\Words reads them through on() as the
 * module's word for the kind (P14-Q4 A's second step); the kind's word for
 * "project" is its label and plural. A manifest cached before step 24c has
 * no `words` and reads as [].
 *
 * NOT TENANT-SCOPED by class: on(), known() and inUse() read no account's
 * rows but projects.kind site-wide (inUse()); rowsFor(), projectsOf() and
 * clearAccount() name the bound account in every query.
 */
final class ModuleKinds
	{
	/** A module table's full name (SheetHostBfm::table, ModuleThingPurger). */
	private const TABLE = '/\Am_[a-z][a-z0-9]{1,11}_[a-z][a-z0-9_]*\z/';

	/** A column name. */
	private const COLUMN = '/\A[a-z][a-z0-9_]*\z/';

	/** @var array<string, array{name:string,label:string,plural:string,levels:list<array{name:string,plural:string}>,words:array<string,array{0:string,1:string}>,module:string,moduleName:string}>|null */
	private ?array $on = null;

	/** @var array<string, array{name:string,label:string,plural:string,levels:list<array{name:string,plural:string}>,words:array<string,array{0:string,1:string}>,module:string,moduleName:string,on:bool}>|null */
	private ?array $known = null;

	/** @var array<string, list<array{table:string,column:string}>>|null module id => its tables' keys to projects */
	private ?array $tables = null;

	/**
	 * @param \Closure():\PDO $db the connection, asked for only when a query runs
	 */
	public function __construct(
		private readonly ModuleRegistry $registry,
		private readonly \Closure $db,
		private readonly TenantContext $tenant,
	)
		{
		}

	/**
	 * Whether a module's project page opens on a project of $kind (see the
	 * header): $kind as on() sees it, null for a plain project or one whose
	 * module is off.
	 *
	 * @param array<string,mixed> $page one entry of a manifest's `pages`
	 */
	public static function opensOn(array $page, ?string $kind): bool
		{
		$kinds = (array) ($page['kinds'] ?? []);

		return $kinds === [] || ($kind !== null && in_array($kind, $kinds, true));
		}

	/**
	 * The project pages drawn as tabs on a project of $kind (see the header),
	 * before any permission is asked: module, path, tab and permission each.
	 *
	 * @return list<array{module:string,path:string,tab:string,permission:string}>
	 */
	public function tabs(?string $kind): array
		{
		$out = [];

		foreach ($this->registry->drawnManifests() as $id => $manifest)
			{
			foreach ($manifest['pages'] ?? [] as $page)
				{
				$tab = $page['tab'] ?? null;

				if ($page['kind'] !== 'project' || !is_string($tab) || $tab === '' || str_contains((string) $page['path'], '#')
					|| !self::opensOn($page, $kind))
					{
					continue;
					}

				$out[] = ['module' => (string) $id, 'path' => (string) $page['path'], 'tab' => $tab,
					'permission' => (string) $page['permission']];
				}
			}

		return $out;
		}

	/** The module a kind name belongs to: the part before its first _. */
	public static function moduleOf(string $kind): string
		{
		$at = strpos($kind, '_');

		return $at === false ? $kind : substr($kind, 0, $at);
		}

	/**
	 * The kinds of the modules drawn for this account, by name (see the
	 * header). [] before an account is bound and while modules are not loaded.
	 *
	 * @return array<string, array{name:string,label:string,plural:string,levels:list<array{name:string,plural:string}>,module:string,moduleName:string}>
	 */
	public function on(): array
		{
		if ($this->on !== null)
			{
			return $this->on;
			}

		$this->on = [];

		foreach ($this->registry->drawnManifests() as $id => $manifest)
			{
			foreach ($manifest['kinds'] ?? [] as $name => $k)
				{
				$this->on[(string) $name] = self::entry((string) $name, $k, (string) $id, (string) $manifest['name']);
				}
			}

		return $this->on;
		}

	/**
	 * Every kind of every ready module on the site, by name, `on` saying
	 * whether it is on for this account (see the header).
	 *
	 * @return array<string, array{name:string,label:string,plural:string,levels:list<array{name:string,plural:string}>,module:string,moduleName:string,on:bool}>
	 */
	public function known(): array
		{
		if ($this->known !== null)
			{
			return $this->known;
			}

		$on          = $this->on();
		$this->known = [];

		foreach ($this->registry->readyModules() as $id => $manifest)
			{
			foreach ($manifest['kinds'] ?? [] as $name => $k)
				{
				$this->known[(string) $name] = self::entry((string) $name, $k, (string) $id, (string) $manifest['name'])
					+ ['on' => isset($on[(string) $name])];
				}
			}

		// A drawn module is ready, so on() is inside known(); kept in case the
		// two reads disagree (a folder changed between them).
		foreach ($on as $name => $k)
			{
			$this->known[$name] ??= $k + ['on' => true];
			}

		return $this->known;
		}

	/**
	 * What a stored kind is, for a page: the kind as known(), or, for a kind
	 * no ready module declares, its own name standing in for its words and
	 * its module's id for the module's name. Null for a plain project.
	 *
	 * @return array{name:string,label:string,plural:string,levels:list<array{name:string,plural:string}>,module:string,moduleName:string,on:bool}|null
	 */
	public function info(?string $kind): ?array
		{
		if ($kind === null || $kind === '')
			{
			return null;
			}

		$module = self::moduleOf($kind);

		return $this->known()[$kind] ?? [
			'name'       => $kind,
			'label'      => $kind,
			'plural'     => $kind,
			'levels'     => [],
			'words'      => [],
			'module'     => $module,
			'moduleName' => $module,
			'on'         => false,
			];
		}

	/**
	 * How many rows of the module's tables name the project, binned ones
	 * included (see the header). 0 for a module with no table that has a
	 * project column.
	 */
	public function rowsFor(string $module, int $projectId): int
		{
		$pdo   = ($this->db)();
		$count = 0;

		foreach ($this->tables()[$module] ?? [] as $t)
			{
			$s = $pdo->prepare('SELECT COUNT(*) FROM `' . $t['table'] . '` WHERE account_id = :a AND `' . $t['column'] . '` = :p');
			$s->execute(['a' => $this->tenant->accountId(), 'p' => $projectId]);
			$count += (int) $s->fetchColumn();
			}

		return $count;
		}

	/**
	 * This account's projects whose kind is one of the module's, binned and
	 * archived ones included, by name (Part 17's "Delete its data" lists them
	 * on its confirm page).
	 *
	 * @return list<array{id:int,name:string,kind:string}>
	 */
	public function projectsOf(string $module): array
		{
		$s = ($this->db)()->prepare(
			"SELECT id, name, kind FROM projects WHERE account_id = :a AND kind LIKE :k ORDER BY name, id"
		);
		$s->execute(['a' => $this->tenant->accountId(), 'k' => self::like($module)]);

		return array_map(
			static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'kind' => (string) $r['kind']],
			$s->fetchAll(\PDO::FETCH_ASSOC),
		);
		}

	/**
	 * Sets this account's projects of the module's kinds back to plain
	 * (P13-Q6 A, Part 17's "Delete its data"). Run inside the caller's
	 * transaction, which logs each. The projects changed, as projectsOf()
	 * listed them just before.
	 *
	 * @return list<array{id:int,name:string,kind:string}>
	 */
	public function clearAccount(string $module): array
		{
		$was = $this->projectsOf($module);

		if ($was !== [])
			{
			($this->db)()->prepare('UPDATE projects SET kind = NULL, updated_at = NOW() WHERE account_id = :a AND kind LIKE :k')
				->execute(['a' => $this->tenant->accountId(), 'k' => self::like($module)]);
			}

		// P14-Q6 A: the account's words for the module's kinds go with its data.
		($this->db)()->prepare('DELETE FROM account_words WHERE account_id = :a AND kind LIKE :k')
			->execute(['a' => $this->tenant->accountId(), 'k' => self::like($module)]);

		return $was;
		}

	/**
	 * How many projects on the whole site have each of the module's kinds,
	 * binned and archived ones included: kind => count, only kinds in use.
	 * "Remove from the site" is refused while this is not [] (P13-Q6 A), and so
	 * is an update or an accept that takes back a kind named here.
	 *
	 * @return array<string,int>
	 */
	public function inUse(string $module): array
		{
		$s = ($this->db)()->prepare('SELECT kind, COUNT(*) AS n FROM projects WHERE kind LIKE :k GROUP BY kind ORDER BY kind');
		$s->execute(['k' => self::like($module)]);

		$out = [];

		foreach ($s->fetchAll(\PDO::FETCH_ASSOC) as $r)
			{
			$out[(string) $r['kind']] = (int) $r['n'];
			}

		return $out;
		}

	/** Forgets this request's answers (after a module is switched on or off, or updated). */
	public function forget(): void
		{
		$this->on     = null;
		$this->known  = null;
		$this->tables = null;
		}

	// ----------------------------------------------------------- internals

	/**
	 * @param array{label:string,plural:string,levels:list<array{name:string,plural:string}>,words?:array<string,array{0:string,1:string}>} $k
	 * @return array{name:string,label:string,plural:string,levels:list<array{name:string,plural:string}>,words:array<string,array{0:string,1:string}>,module:string,moduleName:string}
	 */
	private static function entry(string $name, array $k, string $module, string $moduleName): array
		{
		$words = [];

		foreach ((array) ($k['words'] ?? []) as $key => $w)
			{
			if (is_array($w) && is_string($w[0] ?? null) && is_string($w[1] ?? null))
				{
				$words[(string) $key] = [$w[0], $w[1]];
				}
			}

		return [
			'name'       => $name,
			'label'      => (string) $k['label'],
			'plural'     => (string) $k['plural'],
			'levels'     => array_map(static fn (array $l): array => ['name' => (string) $l['name'], 'plural' => (string) $l['plural']],
				array_values((array) $k['levels'])),
			'words'      => $words,
			'module'     => $module,
			'moduleName' => $moduleName,
			];
		}

	/** A LIKE pattern for the module's kinds: its id and a literal _. */
	private static function like(string $module): string
		{
		if (preg_match(ModuleManifest::MODULE_ID, $module) !== 1)
			{
			throw new \InvalidArgumentException('"' . $module . '" is not a module id.');
			}

		return $module . '\\_%';
		}

	/**
	 * Every module table's keys to projects, by module id, read once (see
	 * the header). A table with a `row_id` column is one of the site's link
	 * tables and is left out.
	 *
	 * @return array<string, list<array{table:string,column:string}>>
	 */
	private function tables(): array
		{
		if ($this->tables !== null)
			{
			return $this->tables;
			}

		$this->tables = [];

		// Two reads, not a join: a join of information_schema's tables scans every database on the server (12-30).
		$keys  = ($this->db)()->query(
			"SELECT TABLE_NAME AS t, COLUMN_NAME AS c
			 FROM information_schema.KEY_COLUMN_USAGE
			 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'm\\_%' AND REFERENCED_TABLE_NAME = 'projects'
			 ORDER BY TABLE_NAME, COLUMN_NAME"
		)->fetchAll(\PDO::FETCH_ASSOC);
		$links = $keys === [] ? [] : array_flip(array_map('strval', ($this->db)()->query(
			"SELECT TABLE_NAME FROM information_schema.COLUMNS
			 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'm\\_%' AND COLUMN_NAME = 'row_id'"
		)->fetchAll(\PDO::FETCH_COLUMN)));

		foreach ($keys as $r)
			{
			$table  = (string) $r['t'];
			$column = (string) $r['c'];

			if (isset($links[$table]))
				{
				continue;
				}

			if (strlen($table) > 64 || preg_match(self::TABLE, $table) !== 1 || preg_match(self::COLUMN, $column) !== 1)
				{
				continue;
				}

			$module = substr($table, 2, (int) strpos($table, '_', 2) - 2);

			$this->tables[$module][] = ['table' => $table, 'column' => $column];
			}

		return $this->tables;
		}
	}
