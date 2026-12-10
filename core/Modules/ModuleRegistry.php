<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use CodeBaseEngine\SheetInstaller;
use CodeBaseEngine\SheetParser;
use CodeBaseEngine\SheetRegistry;

use Bfm\Core\Db\TenantContext;
use Bfm\Core\Error\Logger;

/**
 * Which modules the site has, which are drawn for this account, and in what
 * order (M1-BUILDPLAN.md section 5; M1 Part 5 step 11, with P5 notes 7 and
 * 8, P5-Q1, P5-Q4 and P5-Q7 A).
 *
 * Machinery: never on Deps. ModulePoints reads drawn(), tableInfo() and
 * (through SheetHostBfm) settingNames(); the Modules page (step 12) reads
 * read(), folders() and reservedIds().
 *
 * ---------------------------------------------------------------------------
 * WHAT "DRAWN" MEANS
 * ---------------------------------------------------------------------------
 * A module is drawn for this account when ALL of these hold, worked out
 * once a request from one query (P5 note 7):
 *
 *   1. its account_modules row says On (on_at set, off_at NULL; Q3 A);
 *   2. its modules row says ready (the Modules page sets that only after
 *      every check, step 12);
 *   3. its folder's fingerprint is the one the row was checked at (P5 note
 *      8). A folder changed by FTP since its check is not drawn until the
 *      Modules page checks it again: nothing unchecked ever reaches a page;
 *   4. its module.json reads, and its version is the row's;
 *   5. core is new enough for it (P5-Q7 A);
 *   6. every module it needs is drawn too, at the version it needs or later
 *      (D6). Worked out until nothing changes, so a module needing one that
 *      needs a missing one drops too;
 *   7. every table it has on the site has the columns the site adds to every
 *      module table (Part 10 step 19a: the bin's, `<table>+bin` recorded;
 *      Part 10b step 20a: `added_by_id`, `<table>+added`;
 *      ModuleTables::missingSiteSteps). A table made before the site added
 *      them waits for an Owner to update its tables on the Modules page.
 *      One query for all the modules that are on.
 *
 * A module that fails one is left out and the reason is in faults(), for
 * Part 6's count on the Modules page. Only the two that mean the files
 * changed under a checked module (3 and 4) are logged: the rest are states
 * the Modules page already shows (7 as "Needs updating").
 *
 * ORDER: modules a module needs come before it; otherwise by id, so the
 * order never depends on the database's. Modules that need each other in a
 * circle are all left out.
 *
 * ---------------------------------------------------------------------------
 * SETTINGS (P-8 A, P5 note 6)
 * ---------------------------------------------------------------------------
 * Each drawn entry carries its module's settings by name, each the value
 * this account stored on Access > Module settings (Part 6 step 13, P6-Q2
 * A), read for every drawn module in one query and checked against
 * module.json's rule (ModuleManifest::check); no row, or a row that breaks
 * the rule (logged), reads the default. settingNames()
 * is every setting of every ready module on the site, not this account's:
 * it is in the engine's seal, and a seal that changed with the account
 * would read every saved tree again on every switch (M2's hosted sites).
 *
 * ---------------------------------------------------------------------------
 * TABLE FACTS (P5 note 7)
 * ---------------------------------------------------------------------------
 * SheetHostBfm::scope() needs each module table's columns and types. They
 * come from install.cbs, planned by the engine (P-2 A: the engine plans,
 * BlueFusionMetrics builds) and saved under storage/cache/sheets/<id>/ in
 * the same stamped way as a sheet's tree, so a page parses install.cbs only
 * when it or the engine's words change. tableInfo() is asked only while a
 * sheet is being drawn, so the host is registered and the lists sealed by
 * then; asked earlier it refuses, since parsing would seal the lists before
 * the host could add its words.
 *
 * ---------------------------------------------------------------------------
 * PERMISSIONS (Part 6 step 13)
 * ---------------------------------------------------------------------------
 * addPermissions() adds every drawn module's permissions to a registry: the
 * add path for core's permission list. Only drawn modules, so a module that
 * is off for this account adds none (Q4 A) and the grants held for it match
 * nothing until it is on again. readyPermissions() names, for the role
 * editor, the permissions of every ready module on the site, so a grant of
 * a module that is merely off here is shown as that, not as "provided by
 * nothing".
 *
 * NO TABLE IS `shipped` YET. P-2 A's `shipped` (a module's own reference
 * data, no account column) needs a word in install.cbs that the engine does
 * not have; until it does, every module table is the account's, and the
 * Modules page refuses a {load} (step 12).
 *
 * ---------------------------------------------------------------------------
 * THE CONFIG SWITCH (Part 6 step 15; correction 10)
 * ---------------------------------------------------------------------------
 * config.php 'modules' => ['load' => false] loads no module at all, for a
 * fault that takes down every page, the Modules page included: drawn() is
 * empty for every account, so no point draws, every module address answers
 * 404 (index.php's accept closure reads drawn()), no module permission is
 * registered (grants are kept, as for a module switched off) and the Module
 * settings tab lists nothing. The Modules page still opens and says so at
 * the top (loads()), so an Owner can see and fix the fault. Nothing is
 * written and nothing is deleted. loadSwitch() reads the value; anything but
 * true or false stops the site with a message naming the key.
 *
 * ---------------------------------------------------------------------------
 * NAMES CORE ALREADY USES (P5-Q1 A)
 * ---------------------------------------------------------------------------
 * reservedIds() reads core's own lists each time it is asked, so it cannot
 * fall out of date: the first word of every permission, log action,
 * notification kind and setting; the first part of every core address, and
 * the part after /projects/{id}/; the folders in public/; and `core` (the
 * migrations table's own name for core), `m` (the start of every module
 * table) and `modules` (public/modules/ holds module assets). Asked by the
 * Modules page, never by a page drawing a module.
 */
final class ModuleRegistry
	{
	/** Saved table facts: a name SheetLoader::uncache() also deletes. */
	private const TABLES_FILE = 'install.cbs#tables';

	/** Bumped whenever the saved table facts change shape (2: `owned`, M1 Part 10 step 19b). */
	private const TABLES_VERSION = 2;

	/** Saved action plans (Part 9 step 18b): a name SheetLoader::uncache() also deletes. */
	private const ACTIONS_FILE = 'actions.cbs#plan';

	/** Bumped whenever the saved action plan changes shape (2: reactions and clean-ups beside it, Part 11 step 21c). */
	private const ACTIONS_VERSION = 2;

	/** Ids no module may take, whatever core's lists say. */
	private const FIXED = ['core', 'm', 'modules'];

	/** @var list<array{id:string,dir:string,version:string,settings:array<string,int|string>}>|null */
	private ?array $drawn = null;

	/** @var array<string,array<string,mixed>> the drawn modules' module.json, by id, in drawn order */
	private array $manifests = [];

	/** @var array<string,array<string,mixed>>|null every ready module's module.json that reads, by id */
	private ?array $ready = null;

	/** @var list<string>|null */
	private ?array $settingNames = null;

	/** @var list<string>|null */
	private ?array $eventLines = null;

	/** @var array<string,array<string,array{shipped:bool,columns:array<string,string>}>> */
	private array $tables = [];

	/** @var array<string,array{plan:array<string,mixed>,reactions:array<string,mixed>,cleanups:array<string,mixed>}> module id => planActions(), once a request */
	private array $actions = [];

	/** @var list<string> */
	private array $faults = [];

	/** @var array<string,array{why:string,other:?string,version:?string}> each left-out module's first reason, as a code (notWorking()) */
	private array $why = [];

	/**
	 * @param \Closure():\PDO $db the connection, asked for only when a query runs, so a
	 *                           request with no account bound (an error page while the
	 *                           database is down) never opens one here
	 */
	public function __construct(
		private readonly string $modulesDir,
		private readonly \Closure $db,
		private readonly TenantContext $tenant,
		private readonly Logger $logger,
		private readonly string $coreVersion,
		private readonly string $savedDir,
		private readonly string $basePath,
		private readonly bool $load = true,
	)
		{
		}

	/**
	 * config.php's 'modules' => ['load' => ...] (correction 10): true when the
	 * block or the key is missing.
	 *
	 * @param array<string,mixed> $config
	 * @throws \InvalidArgumentException for any value but true or false
	 */
	public static function loadSwitch(array $config): bool
		{
		if (!array_key_exists('modules', $config))
			{
			return true;
			}

		if (!is_array($config['modules']))
			{
			throw new \InvalidArgumentException("config.php: 'modules' must be a list such as ['load' => true].");
			}

		$load = $config['modules']['load'] ?? true;

		if (!is_bool($load))
			{
			throw new \InvalidArgumentException("config.php: 'modules' => 'load' must be true or false (without quotes).");
			}

		return $load;
		}

	/** Whether modules are loaded at all (config.php; correction 10). */
	public function loads(): bool
		{
		return $this->load;
		}

	/** Where a module's folder is (whether or not it is there). */
	public function dir(string $id): string
		{
		return rtrim($this->modulesDir, '/\\') . DIRECTORY_SEPARATOR . $id;
		}

	// ------------------------------------------------------------ drawing

	/**
	 * The modules drawn for this account, in the order they need each other.
	 * [] before an account is bound (error pages, the installer) and when
	 * none is on. One query; then, for each module that is on, one walk of
	 * its folder and one read of its module.json.
	 *
	 * @return list<array{id:string,dir:string,version:string,settings:array<string,int|string>}>
	 */
	public function drawn(): array
		{
		if ($this->drawn !== null)
			{
			return $this->drawn;
			}

		// The config switch: no module at all, and no query (correction 10).
		if (!$this->load || !$this->tenant->isBound())
			{
			return $this->drawn = [];
			}

		$s = ($this->db)()->prepare(
			'SELECT m.id, m.version, m.state, m.fingerprint FROM account_modules am'
			. ' JOIN modules m ON m.id = am.module_id'
			. ' WHERE am.account_id = :a AND am.on_at IS NOT NULL AND am.off_at IS NULL ORDER BY m.id'
		);
		$s->execute(['a' => $this->tenant->accountId()]);

		/** @var array<string,array{id:string,dir:string,version:string,manifest:array<string,mixed>}> $on */
		$on = [];

		foreach ($s->fetchAll(\PDO::FETCH_ASSOC) as $row)
			{
			$entry = $this->checkOn($row);

			if ($entry !== null)
				{
				$on[$entry['id']] = $entry;
				}
			}

		$on    = $this->withNeeds($this->withSiteSteps($on));
		$order = $this->order($on);
		$names = [];

		foreach ($order as $id)
			{
			array_push($names, ...array_map('strval', array_keys($on[$id]['manifest']['settings'])));
			}

		$stored = $this->storedSettings($names);

		$this->drawn     = [];
		$this->manifests = [];

		foreach ($order as $id)
			{
			$settings = [];

			foreach ($on[$id]['manifest']['settings'] as $name => $setting)
				{
				$value = isset($stored[$name]) ? ModuleManifest::check($setting, $stored[$name]) : null;

				if ($value === null && isset($stored[$name]))
					{
					$this->logger->log('warning', 'Stored module setting breaks its rule; the default is used.', ['setting' => $name]);
					}

				$settings[$name] = $value ?? ModuleManifest::value($setting);
				}

			$this->drawn[]        = ['id' => $id, 'dir' => $on[$id]['dir'], 'version' => $on[$id]['version'], 'settings' => $settings];
			$this->manifests[$id] = $on[$id]['manifest'];
			}

		return $this->drawn;
		}

	/**
	 * The module.json of each drawn module, by id, in drawn order (Part 6
	 * step 13: the settings page and the permission add path read the
	 * declarations; drawn() gives the values).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function drawnManifests(): array
		{
		$this->drawn();

		return $this->manifests;
		}

	/**
	 * Adds every drawn module's permissions to $registry (Part 6 step 13).
	 * One module whose permissions cannot be added (a name the registry
	 * refuses, which ModuleManifest already rules out) adds none, and the
	 * reason is logged and kept in faults(); the others are added.
	 */
	public function addPermissions(\Bfm\Core\Permissions\PermissionRegistry $registry): void
		{
		foreach ($this->drawnManifests() as $id => $manifest)
			{
			if ($manifest['permissions'] === [])
				{
				continue;
				}

			try
				{
				$registry->registerModule($id, (string) $manifest['name'], $manifest['permissions']);
				}
			catch (\InvalidArgumentException $e)
				{
				$this->fault($id, 'its permissions were not added: ' . $e->getMessage(), true);
				}
			}
		}

	/**
	 * Adds every ready module's log lines (module.json `log`) to core's list
	 * of log actions, through its add path (Part 10 step 19a, P10-Q3 A).
	 * Site-wide, not this account's drawn modules: a module switched off for
	 * one account still has lines in its log, and those are still pruned and
	 * still named on the Site log. ModuleManifest has checked every line, so a
	 * refusal here means the two checks disagree, a fault of the site's: it
	 * is logged and thrown, and Actions then holds no module line this request
	 * (its rule: never half of them).
	 */
	public function addLogLines(\Bfm\Core\Log\Actions $actions): void
		{
		foreach ($this->readyManifests() as $id => $manifest)
			{
			$added = [];

			try
				{
				foreach ($manifest['log'] ?? [] as $name => $line)
					{
					$actions->addModule((string) $id, (string) $name, (string) $line['says'], (bool) $line['feed'],
						$line['see'] === null ? null : (string) $line['see']);
					$added[] = (string) $name;
					}
				}
			catch (\InvalidArgumentException $e)
				{
				$this->logger->log('warning', 'Module `' . $id . '`: its log lines were not added: ' . $e->getMessage(),
					['added before the fault' => $added]);

				throw $e;
				}
			}
		}

	/**
	 * Every ready module's module.json that reads, by id, site-wide: whether
	 * or not it is on for any account (M1 Part 10b step 20b: search keeps
	 * every ready module's rows, and the reader's permissions decide at
	 * search time; ModuleSearchKinds). Needs no account and no sheet engine,
	 * so BFM Cron's search sweep may ask it.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function readyModules(): array
		{
		return $this->readyManifests();
		}

	/**
	 * Every permission of every ready module on the site, whether or not it
	 * is on for this account: name => [label, module (its name)]. For the
	 * role editor, to name a grant of a module that is off here.
	 *
	 * @return array<string,array{label:string,module:string}>
	 */
	public function readyPermissions(): array
		{
		$out = [];

		foreach ($this->readyManifests() as $manifest)
			{
			foreach ($manifest['permissions'] as $name => $p)
				{
				$out[(string) $name] = ['label' => (string) $p['label'], 'module' => (string) $manifest['name']];
				}
			}

		return $out;
		}

	/**
	 * Forgets this request's answers, so the next drawn() reads again (after
	 * the settings page saves).
	 */
	public function forget(): void
		{
		$this->drawn     = null;
		$this->manifests = [];
		$this->actions   = [];
		$this->faults    = [];
		$this->why       = [];
		}

	/**
	 * Every setting of every ready module on the site, sorted: the fields of
	 * $setting (P-8 A). A module whose module.json does not read adds none.
	 *
	 * @return list<string>
	 */
	public function settingNames(): array
		{
		if ($this->settingNames !== null)
			{
			return $this->settingNames;
			}

		$names = [];

		foreach ($this->readyManifests() as $manifest)
			{
			array_push($names, ...array_map('strval', array_keys($manifest['settings'])));
			}

		$names = array_values(array_unique($names));
		sort($names, SORT_STRING);

		return $this->settingNames = $names;
		}

	/**
	 * Every log line of every ready module on the site, sorted: the module
	 * events a reaction may name (M1 Part 11 step 21c, P11-Q1 A; SheetHostBfm
	 * registers them). Site-wide for the reason settingNames() is: they are in
	 * the engine's seal. Which of them a module may react to (its own) is
	 * ModuleCheck's rule.
	 *
	 * @return list<string>
	 */
	public function eventLines(): array
		{
		if ($this->eventLines !== null)
			{
			return $this->eventLines;
			}

		$names = [];

		foreach ($this->readyManifests() as $manifest)
			{
			array_push($names, ...array_map('strval', array_keys((array) ($manifest['log'] ?? []))));
			}

		$names = array_values(array_unique($names));
		sort($names, SORT_STRING);

		return $this->eventLines = $names;
		}

	/**
	 * What the site knows of one module table, for SheetHostBfm::scope():
	 * ['shipped' => false, 'columns' => [name => type], 'owned' => bool], or
	 * null when install.cbs declares no such table. From install.cbs, planned
	 * by the engine and saved (see the header). An owned table also carries
	 * 'see_all': module.json's tables.<t>.see_all, or null (Part 10 step 19c,
	 * P10-Q7 A; OwnerRule), read from the module.json of the module as drawn
	 * for this account (none when it is not drawn: then only owners and the
	 * people responsible for them see a row). A table whose module.json says
	 * `names` (M2 Part 3 step 3i, P3-Q4 A) carries 'names', column => table,
	 * read from the ready module's module.json (site-wide, as install.cbs
	 * is), so a row whose named row is in the bin is hidden whether or not
	 * the module is drawn for this account.
	 *
	 * @return array{shipped:bool,columns:array<string,string>,owned:bool,see_all?:?string,names?:array<string,string>}|null
	 * @throws \LogicException before the host is registered
	 * @throws \Throwable when install.cbs does not read (the caller reports it)
	 */
	public function tableInfo(string $id, string $dir, string $suffix): ?array
		{
		if (!isset($this->tables[$id]))
			{
			$this->tables[$id] = $this->planTables($id, rtrim($dir, '/\\'));
			}

		$info = $this->tables[$id][$suffix] ?? null;

		if ($info === null)
			{
			return null;
			}

		$names = $this->readyManifests()[$id]['tables'][$suffix]['names'] ?? [];

		if (is_array($names) && $names !== [])
			{
			$info += ['names' => $names];
			}

		if (($info['owned'] ?? false) !== true)
			{
			return $info;
			}

		$seeAll = $this->drawnManifests()[$id]['tables'][$suffix]['see_all'] ?? null;

		return $info + ['see_all' => is_string($seeAll) ? $seeAll : null];
		}

	/**
	 * Every table of a module's install.cbs as tableInfo() reads it (the saved
	 * facts, without a table's see_all): table => ['shipped', 'columns',
	 * 'owned']; [] when it has no install.cbs. For the upload check (M2 Part 2
	 * step 2c), which reads a needed module's tables as installed on the site,
	 * whether or not that module is drawn for this account.
	 *
	 * @return array<string,array{shipped:bool,columns:array<string,string>,owned:bool}>
	 * @throws \LogicException before the host is registered
	 * @throws \Throwable when install.cbs does not read
	 */
	public function tablesOf(string $id, string $dir): array
		{
		return $this->tables[$id] ??= $this->planTables($id, rtrim($dir, '/\\'));
		}

	/**
	 * A drawn module's declared actions and the words its forms use (Part 9
	 * step 18b): ['plan' => SheetActions::plan() of its actions.cbs against its
	 * install.cbs, 'words' => module.json's `tables`]. The plan is [] when the
	 * module has no actions.cbs. Planned with the same names the upload check
	 * used (ModuleCheck::actionNames) and saved as the table facts are, so a
	 * page parses the two sheets only when one of them, the engine's words or
	 * the names change.
	 *
	 * Since Part 11 step 21c, also 'reactions' and 'cleanups' (SheetActions::
	 * reactions() and cleanups() of the same sheets, saved with the plan), for
	 * BFM Cron's jobs (step 21d). [] when there are none.
	 *
	 * @return array{plan:array<string,array<string,mixed>>,words:array<string,mixed>,reactions:array<string,array<string,mixed>>,cleanups:array<string,array<string,mixed>>}
	 * @throws \LogicException for a module not drawn for this account, or before the host is registered
	 * @throws \Throwable when a sheet does not read (the caller reports it)
	 */
	public function actions(string $id, string $dir): array
		{
		$manifest = $this->drawnManifests()[$id] ?? null;

		if ($manifest === null)
			{
			throw new \LogicException('`' . $id . '` is not drawn for this account, so it has no forms to draw.');
			}

		if (!isset($this->actions[$id]))
			{
			$this->actions[$id] = $this->planActions($id, rtrim($dir, '/\\'), $manifest);
			}

		return ['plan' => $this->actions[$id]['plan'], 'words' => (array) ($manifest['tables'] ?? []),
			'reactions' => $this->actions[$id]['reactions'], 'cleanups' => $this->actions[$id]['cleanups']];
		}

	/**
	 * Why modules on for this account were left out this request. Each starts
	 * with the module's id.
	 *
	 * @return list<string>
	 */
	public function faults(): array
		{
		$this->drawn();

		return $this->faults;
		}

	/**
	 * Every module on the site (a modules row not marked removed) that draws
	 * nothing for this account, by id, with why as a code (M1 Part 13 step 23d,
	 * P13-Q9 A: the why page's "Not shown" lines, since such a module's
	 * permissions are not offered here). In this order, the first that holds:
	 *
	 *   site_off       config.php loads no module at all (correction 10)
	 *   faulty, needs_tables, needs_update
	 *                  its row's state, which is the whole site's
	 *   off            not on for this account
	 *   the reason drawn() gave: needs_update (rule 7), core (core too old),
	 *                  needs (another module, `other`, is not drawn here:
	 *                  `otherState` off, missing (no ready row on the site) or
	 *                  not_working), needs_version (`other` at `version` or
	 *                  later), faulty (anything else: files changed since the
	 *                  check, module.json, a circle)
	 *
	 * name and permissions come from module.json when it reads (the ready
	 * module's as read once a request, else the folder's); otherwise the id and
	 * null. [] before an account is bound.
	 *
	 * @return list<array{id:string,name:string,why:string,other:?string,otherName:?string,otherState:?string,version:?string,permissions:?int}>
	 */
	public function notWorking(): array
		{
		if (!$this->tenant->isBound())
			{
			return [];
			}

		$drawn = array_flip(array_column($this->drawn(), 'id'));
		$s     = ($this->db)()->prepare(
			'SELECT m.id, m.state, (am.on_at IS NOT NULL AND am.off_at IS NULL) AS on_here FROM modules m'
			. ' LEFT JOIN account_modules am ON am.module_id = m.id AND am.account_id = :a'
			. " WHERE m.state <> 'removed' ORDER BY m.id"
		);
		$s->execute(['a' => $this->tenant->accountId()]);

		$rows = [];

		foreach ($s->fetchAll(\PDO::FETCH_ASSOC) as $r)
			{
			if (preg_match(ModuleManifest::MODULE_ID, (string) $r['id']) === 1)
				{
				$rows[(string) $r['id']] = ['state' => (string) $r['state'], 'on' => (int) $r['on_here'] === 1];
				}
			}

		$ready = $this->readyManifests();
		$named = function (string $id) use ($ready): ?array
			{
			return $ready[$id] ?? (is_dir($this->dir($id)) ? $this->manifest($id)['manifest'] : null);
			};

		$out = [];

		foreach ($rows as $id => $r)
			{
			if (isset($drawn[$id]))
				{
				continue;
				}

			$why = match (true)
				{
				!$this->load                                                         => ['why' => 'site_off'],
				in_array($r['state'], ['faulty', 'needs_tables', 'needs_update'], true) => ['why' => $r['state']],
				$r['state'] !== 'ready'                                              => ['why' => 'faulty'],
				!$r['on']                                                            => ['why' => 'off'],
				default                                                              => $this->why[$id] ?? ['why' => 'faulty'],
				};

			$other      = isset($why['other']) ? (string) $why['other'] : null;
			$otherState = null;

			if ($other !== null)
				{
				$otherState = !isset($rows[$other]) || $rows[$other]['state'] !== 'ready' ? 'missing'
					: (!$rows[$other]['on'] ? 'off' : 'not_working');
				}

			$manifest = $named($id);
			$theirs   = $other === null ? null : $named($other);

			$out[] = [
				'id'          => $id,
				'name'        => is_array($manifest) ? (string) $manifest['name'] : $id,
				'why'         => (string) $why['why'],
				'other'       => $other,
				'otherName'   => $other === null ? null : (is_array($theirs) ? (string) $theirs['name'] : $other),
				'otherState'  => $otherState,
				'version'     => isset($why['version']) ? (string) $why['version'] : null,
				'permissions' => is_array($manifest) ? count((array) $manifest['permissions']) : null,
				];
			}

		return $out;
		}

	// ----------------------------------------------- for the Modules page

	/**
	 * The folders in modules/, by name, sorted. Names starting with . are
	 * the site's own (.osh-previous while an update runs, step 12) and are
	 * left out.
	 *
	 * @return list<string>
	 */
	public function folders(): array
		{
		$out = [];

		foreach (@scandir($this->modulesDir) ?: [] as $name)
			{
			if ($name === '.' || $name === '..' || str_starts_with($name, '.'))
				{
				continue;
				}

			if (is_dir($this->dir($name)))
				{
				$out[] = $name;
				}
			}

		sort($out, SORT_STRING);

		return $out;
		}

	/**
	 * One folder, checked as far as can be without reading a sheet: the
	 * walk, module.json, the id against core's words, and core's version.
	 * The Modules page adds the sheet checks (step 12).
	 *
	 * @return array{walk:array{files:array<string,int>,bytes:int,fingerprint:?string,faults:list<string>},manifest:?array<string,mixed>,faults:list<string>}
	 */
	public function read(string $folder): array
		{
		return $this->readAt($this->dir($folder), $folder);
		}

	/**
	 * As read(), for a module folder anywhere: an upload being reviewed sits
	 * in storage/modules-incoming/ until it is confirmed (step 12). $id is the
	 * folder's own name.
	 *
	 * @return array{walk:array{files:array<string,int>,bytes:int,fingerprint:?string,faults:list<string>},manifest:?array<string,mixed>,faults:list<string>}
	 */
	public function readAt(string $dir, string $folder): array
		{
		if (preg_match(ModuleManifest::MODULE_ID, $folder) !== 1)
			{
			return [
				'walk'     => ['files' => [], 'bytes' => 0, 'fingerprint' => null, 'faults' => []],
				'manifest' => null,
				'faults'   => ['A module\'s folder is named with its id: 2 to 12 lower-case letters and digits, starting with a letter.'],
				];
			}

		$walk   = ModuleFolder::walk($dir);
		$faults = $walk['faults'];
		$read   = isset($walk['files']['module.json']) ? $this->manifestAt($dir, $folder) : ['manifest' => null, 'faults' => []];

		array_push($faults, ...$read['faults']);

		$idFault = $this->idFault($folder);

		if ($idFault !== null)
			{
			$faults[] = $idFault;
			}

		if ($read['manifest'] !== null)
			{
			$coreFault = ModuleManifest::coreFault($read['manifest'], $this->coreVersion);

			if ($coreFault !== null)
				{
				$faults[] = $coreFault;
				}
			}

		return ['walk' => $walk, 'manifest' => $read['manifest'], 'faults' => $faults];
		}

	/**
	 * Why a module may not have this id because core uses the word, or null.
	 */
	public function idFault(string $id): ?string
		{
		if (!in_array($id, $this->reservedIds(), true))
			{
			return null;
			}

		return '`' . $id . '` is a word BlueFusionMetrics itself uses (in a permission, log entry, notification, setting'
			. ' or address), so a module cannot take it as its id.';
		}

	/**
	 * Every id a module may not take (P5-Q1 A), read from core's own lists.
	 *
	 * @return list<string>
	 */
	public function reservedIds(): array
		{
		$words = self::FIXED;

		$first = static function (string $name) use (&$words): void
			{
			$part = strtolower((string) preg_split('/[._]/', $name, 2)[0]);

			if ($part !== '')
				{
				$words[] = $part;
				}
			};

		$permissions = \Bfm\Core\Permissions\PermissionRegistry::core();

		foreach ([\Bfm\Core\Permissions\PermissionRegistry::SITE, \Bfm\Core\Permissions\PermissionRegistry::PROJECT] as $scope)
			{
			foreach ($permissions->names($scope) as $name)
				{
				$first($name);
				}
			}

		foreach ((new \Bfm\Core\Log\Actions())->all() as $name)
			{
			$first($name);
			}

		foreach ((new \Bfm\Core\Notify\NotifyKinds())->all() as $name)
			{
			$first($name);
			}

		foreach (array_keys(\Bfm\Core\Settings\Settings::DEFINITIONS) as $name)
			{
			$first($name);
			}

		$router = new \Bfm\Core\Http\Router();
		((require $this->basePath . '/core/routes.php')())($router);

		foreach ($router->all() as $route)
			{
			$parts = array_values(array_filter(explode('/', (string) $route['pattern']), static fn (string $p): bool => $p !== ''));

			if (isset($parts[0]) && !str_starts_with($parts[0], '{'))
				{
				$words[] = strtolower($parts[0]);
				}

			if (($parts[0] ?? '') === 'projects' && isset($parts[1], $parts[2]) && str_starts_with($parts[1], '{')
				&& !str_starts_with($parts[2], '{'))
				{
				$words[] = strtolower($parts[2]);
				}
			}

		foreach (@scandir($this->basePath . DIRECTORY_SEPARATOR . 'public') ?: [] as $name)
			{
			if ($name !== '.' && $name !== '..' && is_dir($this->basePath . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . $name))
				{
				$words[] = strtolower($name);
				}
			}

		$words = array_values(array_unique($words));
		sort($words, SORT_STRING);

		return $words;
		}

	// ----------------------------------------------------------- internals

	/**
	 * Every ready module's module.json that reads, by id (site-wide; once a
	 * request). A module.json that does not read adds nothing.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function readyManifests(): array
		{
		if ($this->ready !== null)
			{
			return $this->ready;
			}

		$this->ready = [];

		foreach (($this->db)()->query("SELECT id FROM modules WHERE state = 'ready' ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN) as $id)
			{
			$id = (string) $id;

			if (preg_match(ModuleManifest::MODULE_ID, $id) !== 1)
				{
				continue;
				}

			$read = $this->manifest($id);

			if ($read['manifest'] !== null)
				{
				$this->ready[$id] = $read['manifest'];
				}
			}

		return $this->ready;
		}

	/**
	 * This account's stored values for these setting names, name => the
	 * stored text: one query, none when there are no names. Module setting
	 * names have no dot, so none can be one of core's.
	 *
	 * @param list<string> $names
	 * @return array<string,string>
	 */
	private function storedSettings(array $names): array
		{
		if ($names === [])
			{
			return [];
			}

		$s = ($this->db)()->prepare(
			'SELECT setting_key, setting_value FROM settings WHERE account_id = ? AND setting_key IN ('
			. implode(', ', array_fill(0, count($names), '?')) . ')'
		);
		$s->execute(array_merge([$this->tenant->accountId()], $names));

		$out = [];

		foreach ($s->fetchAll(\PDO::FETCH_ASSOC) as $row)
			{
			if ($row['setting_value'] !== null)
				{
				$out[(string) $row['setting_key']] = (string) $row['setting_value'];
				}
			}

		return $out;
		}

	/**
	 * One module that is on: rules 2 to 5 of the header. The entry, or null
	 * with the reason kept.
	 *
	 * @param array<string,mixed> $row
	 * @return array{id:string,dir:string,version:string,manifest:array<string,mixed>}|null
	 */
	private function checkOn(array $row): ?array
		{
		$id = (string) $row['id'];

		if (preg_match(ModuleManifest::MODULE_ID, $id) !== 1)
			{
			$this->fault($id, 'its row names no module id the site could use.', true);

			return null;
			}

		if ($row['state'] !== 'ready')
			{
			$this->fault($id, 'it is on for this account and not ready (' . str_replace('_', ' ', (string) $row['state']) . ').', false,
				in_array($row['state'], ['needs_tables', 'needs_update'], true) ? (string) $row['state'] : 'faulty');

			return null;
			}

		$dir  = $this->dir($id);
		$walk = ModuleFolder::walk($dir);

		if ($walk['fingerprint'] === null || !is_string($row['fingerprint']) || !hash_equals($row['fingerprint'], $walk['fingerprint']))
			{
			$this->fault($id, 'its files have changed since the Modules page checked them, so it is not drawn until they are'
				. ' checked again.', true);

			return null;
			}

		if ($walk['faults'] !== [])
			{
			$this->fault($id, $walk['faults'][0], true);

			return null;
			}

		$read = $this->manifest($id);

		if ($read['manifest'] === null)
			{
			$this->fault($id, 'module.json: ' . ($read['faults'][0] ?? 'it does not read.'), true);

			return null;
			}

		if ($read['manifest']['version'] !== (string) $row['version'])
			{
			$this->fault($id, 'its files are version ' . $read['manifest']['version'] . ' and the site checked version '
				. $row['version'] . '.', true);

			return null;
			}

		$coreFault = ModuleManifest::coreFault($read['manifest'], $this->coreVersion);

		if ($coreFault !== null)
			{
			$this->fault($id, $coreFault, false, 'core');

			return null;
			}

		return ['id' => $id, 'dir' => $dir, 'version' => $read['manifest']['version'], 'manifest' => $read['manifest']];
		}

	/**
	 * Rule 7: the modules whose tables have every step the site adds. One
	 * query for all of them.
	 *
	 * @param array<string,array{id:string,dir:string,version:string,manifest:array<string,mixed>}> $on
	 * @return array<string,array{id:string,dir:string,version:string,manifest:array<string,mixed>}>
	 */
	private function withSiteSteps(array $on): array
		{
		if ($on === [])
			{
			return $on;
			}

		$ids = array_keys($on);
		$s   = ($this->db)()->prepare('SELECT `module_id`, `migration` FROM `migrations` WHERE `module_id` IN ('
			. implode(', ', array_fill(0, count($ids), '?')) . ')');
		$s->execute(array_map('strval', $ids));

		$applied = [];

		foreach ($s->fetchAll(\PDO::FETCH_ASSOC) as $row)
			{
			$applied[(string) $row['module_id']][] = (string) $row['migration'];
			}

		foreach ($ids as $id)
			{
			$missing = ModuleTables::missingSiteSteps($applied[$id] ?? []);

			if ($missing !== [])
				{
				$this->fault((string) $id, 'its tables (' . implode(', ', $missing) . ') were made before this version of'
					. ' BlueFusionMetrics added its own columns to every module table, so it is not drawn until an Owner of the'
					. ' first account updates its tables on the Modules page.', false, 'needs_update');
				unset($on[$id]);
				}
			}

		return $on;
		}

	/**
	 * Rule 6: every module a module needs is drawn too, at a version new
	 * enough. Repeated until nothing more drops.
	 *
	 * @param array<string,array{id:string,dir:string,version:string,manifest:array<string,mixed>}> $on
	 * @return array<string,array{id:string,dir:string,version:string,manifest:array<string,mixed>}>
	 */
	private function withNeeds(array $on): array
		{
		do
			{
			$dropped = false;

			foreach ($on as $id => $entry)
				{
				foreach ($entry['manifest']['needs'] as $other => $version)
					{
					if (!isset($on[$other]))
						{
						$this->fault($id, 'it needs `' . $other . '`, which is not drawn for this account (not on, not ready, or'
							. ' left out itself).', false, 'needs', (string) $other);
						unset($on[$id]);
						$dropped = true;

						continue 2;
						}

					if (ModuleManifest::compare($on[$other]['version'], $version) < 0)
						{
						$this->fault($id, 'it needs `' . $other . '` ' . $version . ' or later, and ' . $on[$other]['version'] . ' is on.',
							false, 'needs_version', (string) $other, (string) $version);
						unset($on[$id]);
						$dropped = true;

						continue 2;
						}
					}
				}
			}
		while ($dropped);

		return $on;
		}

	/**
	 * Needs first, then by id. Modules left in a circle are dropped.
	 *
	 * @param array<string,array{manifest:array<string,mixed>}> $on
	 * @return list<string>
	 */
	private function order(array $on): array
		{
		$waiting = [];

		foreach ($on as $id => $entry)
			{
			$waiting[$id] = array_keys($entry['manifest']['needs']);
			}

		$out = [];

		while ($waiting !== [])
			{
			$free = [];

			foreach ($waiting as $id => $needs)
				{
				if (array_diff($needs, $out) === [])
					{
					$free[] = $id;
					}
				}

			if ($free === [])
				{
				foreach (array_keys($waiting) as $id)
					{
					$this->fault($id, 'it and ' . implode(', ', array_diff(array_keys($waiting), [$id]))
						. ' need each other in a circle, so none of them is drawn.');
					}

				break;
				}

			sort($free, SORT_STRING);
			$out[] = $free[0];
			unset($waiting[$free[0]]);
			}

		return $out;
		}

	/**
	 * A module's module.json, read and checked (ModuleManifest).
	 *
	 * @return array{manifest:?array<string,mixed>,faults:list<string>}
	 */
	private function manifest(string $id): array
		{
		return $this->manifestAt($this->dir($id), $id);
		}

	/**
	 * The module.json in a folder anywhere, checked against the folder's name.
	 *
	 * @return array{manifest:?array<string,mixed>,faults:list<string>}
	 */
	private function manifestAt(string $dir, string $id): array
		{
		$file = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'module.json';

		if (!is_file($file) || is_link($file))
			{
			return ['manifest' => null, 'faults' => ['There is no module.json at the top of the folder.']];
			}

		if ((int) @filesize($file) > ModuleManifest::MAX_BYTES)
			{
			return ['manifest' => null, 'faults' => ['module.json is larger than 256 KB.']];
			}

		$text = @file_get_contents($file);

		if ($text === false)
			{
			return ['manifest' => null, 'faults' => ['module.json could not be read.']];
			}

		return ModuleManifest::read($text, $id);
		}

	/**
	 * install.cbs's tables, from the saved facts when their stamp matches,
	 * else planned and saved. `owned` (step 19b): the site keeps the table's
	 * person_id and sets it on every add.
	 *
	 * @return array<string,array{shipped:bool,columns:array<string,string>,owned:bool}>
	 */
	private function planTables(string $id, string $dir): array
		{
		if (!class_exists(SheetRegistry::class, false) || !SheetRegistry::hasHost())
			{
			throw new \LogicException('Module tables are worked out only while a sheet is drawn, once the host is registered:'
				. ' reading install.cbs earlier would close the engine\'s word lists before the host added its own.');
			}

		$install = $dir . DIRECTORY_SEPARATOR . 'install.cbs';
		clearstatcache(true, $install);

		if (!is_file($install))
			{
			return [];
			}

		$stamp = self::TABLES_VERSION . '|' . SheetRegistry::seal() . '|' . substr(sha1($dir), 0, 8) . '|'
			. filemtime($install) . ':' . filesize($install);
		$file  = $this->savedDir . DIRECTORY_SEPARATOR . $id . DIRECTORY_SEPARATOR . substr(sha1(self::TABLES_FILE), 0, 16) . '.php';

		if (is_file($file))
			{
			$saved = require $file;

			if (is_array($saved) && ($saved['stamp'] ?? null) === $stamp && is_array($saved['tables'] ?? null))
				{
				return $saved['tables'];
				}
			}

		$text = @file_get_contents($install);

		if ($text === false)
			{
			throw new \RuntimeException($id . '/install.cbs could not be read.');
			}

		$where  = $id . '/install.cbs';
		$tables = self::tableFacts(SheetInstaller::plan(SheetParser::parse($text, $where), $where));

		$this->save($id, $file, ['stamp' => $stamp, 'tables' => $tables]);

		return $tables;
		}

	/**
	 * The table facts of a planned install.cbs (SheetInstaller::plan()):
	 * table => ['shipped' => false, 'columns' => [name => type], 'owned' =>
	 * bool]. planTables() saves them; the upload check (ModuleCheck, M2 Part 2
	 * step 2c) works them out the same way for a module folder that is not on
	 * the site yet (a bundle's carried copy) and for an upload's new copy.
	 *
	 * @param array<string,mixed> $plan
	 * @return array<string,array{shipped:bool,columns:array<string,string>,owned:bool}>
	 */
	public static function tableFacts(array $plan): array
		{
		$tables = [];

		foreach ((array) ($plan['tables'] ?? []) as $suffix => $table)
			{
			$columns = [];

			foreach ((array) ($table['columns'] ?? []) as $name => $column)
				{
				$columns[(string) $name] = (string) $column['type'];
				}

			$tables[(string) $suffix] = ['shipped' => false, 'columns' => $columns, 'owned' => !empty($table['owned'])];
			}

		return $tables;
		}

	/**
	 * actions.cbs's plan, reactions and clean-ups, from the saved plan when
	 * its stamp matches, else planned and saved. The stamp holds both sheets'
	 * times and sizes, the engine's seal and the names the plan was checked
	 * against.
	 *
	 * @param array<string,mixed> $manifest
	 * @return array{plan:array<string,array<string,mixed>>,reactions:array<string,array<string,mixed>>,cleanups:array<string,array<string,mixed>>}
	 */
	private function planActions(string $id, string $dir, array $manifest): array
		{
		if (!class_exists(SheetRegistry::class, false) || !SheetRegistry::hasHost())
			{
			throw new \LogicException('A module\'s actions are planned only while a sheet is drawn, once the host is registered.');
			}

		require_once dirname(__DIR__) . '/lib/cbs/SheetActions.php';

		$actions = $dir . DIRECTORY_SEPARATOR . 'actions.cbs';
		$install = $dir . DIRECTORY_SEPARATOR . 'install.cbs';
		clearstatcache(true, $actions);
		clearstatcache(true, $install);

		if (!is_file($actions))
			{
			return ['plan' => [], 'reactions' => [], 'cleanups' => []];
			}

		$names = ModuleCheck::actionNames($manifest);
		$state = static fn (string $f): string => is_file($f) ? filemtime($f) . ':' . filesize($f) : 'absent';
		$stamp = self::ACTIONS_VERSION . '|' . SheetRegistry::seal() . '|' . substr(sha1($dir), 0, 8) . '|' . $state($actions) . '|'
			. $state($install) . '|' . sha1((string) json_encode($names));
		$file  = $this->savedDir . DIRECTORY_SEPARATOR . $id . DIRECTORY_SEPARATOR . substr(sha1(self::ACTIONS_FILE), 0, 16) . '.php';

		if (is_file($file))
			{
			$saved = require $file;

			if (is_array($saved) && ($saved['stamp'] ?? null) === $stamp && is_array($saved['plan'] ?? null)
				&& is_array($saved['reactions'] ?? null) && is_array($saved['cleanups'] ?? null))
				{
				return ['plan' => $saved['plan'], 'reactions' => $saved['reactions'], 'cleanups' => $saved['cleanups']];
				}
			}

		$text = @file_get_contents($actions);
		$base = is_file($install) ? @file_get_contents($install) : '';

		if ($text === false || $base === false)
			{
			throw new \RuntimeException($id . '/actions.cbs or its install.cbs could not be read.');
			}

		$installTree = SheetParser::parse($base, $id . '/install.cbs');
		$actionTree  = SheetParser::parse($text, $id . '/actions.cbs');
		$where       = $id . '/actions.cbs';

		$out = [
			'plan'      => \CodeBaseEngine\SheetActions::plan($installTree, $actionTree, $where, $names),
			'reactions' => \CodeBaseEngine\SheetActions::reactions($installTree, $actionTree, $where, $names),
			'cleanups'  => \CodeBaseEngine\SheetActions::cleanups($installTree, $actionTree, $where),
			];

		$this->save($id, $file, ['stamp' => $stamp] + $out, 'actions.cbs', 'action plan');

		return $out;
		}

	/**
	 * Saved as SheetLoader saves a tree: written whole, published by rename,
	 * OPcache told. A save that fails is not a fault: the facts are planned
	 * again next request, and the log says why once.
	 *
	 * @param array<string,mixed> $data
	 */
	private function save(string $id, string $file, array $data, string $sheet = 'install.cbs', string $what = 'table facts'): void
		{
		$folder = dirname($file);

		if (!is_dir($folder) && !@mkdir($folder, 0775, true) && !is_dir($folder))
			{
			$this->logger->log('notice', 'Module: ' . $id . '/' . $sheet . ': its ' . $what . ' was not saved (' . $folder . ' could not be made).');

			return;
			}

		$php = "<?php\n\n// BlueFusionMetrics - the " . $what . ' of module `' . $id . '`, from its ' . $sheet . ". GENERATED; DO NOT EDIT.\n\n"
			. 'return ' . var_export($data, true) . ";\n";
		$tmp = $file . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';

		if (@file_put_contents($tmp, $php, LOCK_EX) !== strlen($php) || !@rename($tmp, $file))
			{
			@unlink($tmp);
			$this->logger->log('notice', 'Module: ' . $id . '/' . $sheet . ': its ' . $what . ' was not saved (' . $folder . ' is not writable).');

			return;
			}

		clearstatcache(true, $file);

		if (function_exists('opcache_invalidate'))
			{
			@opcache_invalidate($file, true);
			}
		}

	/**
	 * One reason a module was left out. Logged when $log (the files changed under
	 * a checked module). $why is the reason as a code for notWorking(): faulty,
	 * needs_tables, needs_update, core, needs (another module, $other) or
	 * needs_version ($other at $version or later). The first one a module gets
	 * is kept.
	 */
	private function fault(string $id, string $text, bool $log = false, string $why = 'faulty', ?string $other = null,
		?string $version = null): void
		{
		$line = 'Module `' . $id . '`: ' . $text;

		$this->why[$id] ??= ['why' => $why, 'other' => $other, 'version' => $version];

		if (in_array($line, $this->faults, true))
			{
			return;
			}

		$this->faults[] = $line;

		if ($log)
			{
			$this->logger->log('warning', $line);
			}
		}
	}
