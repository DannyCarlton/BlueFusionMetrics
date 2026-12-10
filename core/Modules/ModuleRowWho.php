<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\PermissionRegistry;
use PDO;

/**
 * "May this person see this module row?" for any person, not only the one
 * reading the page (M1 Part 10b step 20d; P10b-Q8 A: "each person told is
 * checked first, as themselves, to be able to see the row now, and again
 * when it is shown and mailed"). ModuleThing answers for the reader through
 * the host's read condition, which is built from the reader's own session;
 * BFM Cron's notify job has no session and asks about many people, so this
 * class works the same rule out from the database and one account's
 * PermissionEngine.
 *
 * ---------------------------------------------------------------------------
 * THE RULE (the host's read condition, SheetHostBfm::scope(), plus the row
 * page's permission, ModuleThing's header)
 * ---------------------------------------------------------------------------
 * Person U may see row R of a module table when:
 *   - the module is on for the account (a module that is off makes no
 *     notification, and its earlier ones are hidden while it is off);
 *   - R is in this account and not in the bin;
 *   - every `item` column that is filled names an item that is there, not in
 *     the bin, in a project where U holds project.view and item.view;
 *   - a `project` column that is filled names a project where U holds
 *     project.view;
 *   - U holds the permission of the row's page (`tables.<t>.page`): in R's
 *     project for a project page (a row with an empty `project` cannot be
 *     opened there, so nobody is told about it), site-wide for a site page;
 *   - an `owned` table's row (it has `person_id`, OwnerRule): U is its
 *     person, or responsible for its person (user_links), or holds the
 *     table's `see_all` (in R's project for a table with a `project`
 *     column, site-wide for one without).
 * PermissionEngine applies core's own rules on top: a deactivated person, a
 * project in the bin, an archived one (only the "see" permissions), a Limit.
 *
 * ---------------------------------------------------------------------------
 * WHERE THE FACTS COME FROM
 * ---------------------------------------------------------------------------
 * module.json (every ready module's, $manifests: no engine, no install.cbs)
 * gives the page, its permission and title, `shows` and `see_all`; the
 * database gives the table (information_schema: its columns, which are keys
 * to projects and items, whether it has person_id, whether its follows table
 * is there), as ModuleSearchKinds finds tables for the search sweep. A kind
 * whose table cannot be worked out is no kind here: nobody is told about it
 * and its lines show without a link.
 *
 * Rows are read when asked; forget() drops what was read (NotifyRules calls
 * it before each log entry, so a row changed since is read again).
 *
 * NOT TENANT-SCOPED, as the notify job: every query names the account, which
 * comes from the job or the session, never a page. Machinery: never on Deps.
 */
final class ModuleRowWho
	{
	/** A module kind: id, _, table (the log's form). */
	private const KIND = '/\A([a-z][a-z0-9]{1,11})_([a-z][a-z0-9_]*)\z/';

	/** A column name as the site writes it. */
	private const NAME = '/\A[a-z][a-z0-9_]{0,63}\z/';

	/** @var list<string>|null modules on for the account */
	private ?array $on = null;

	/** @var array<string,array<string,mixed>|null> kind => facts */
	private array $facts = [];

	/** @var array<string,array<int,array<string,mixed>|null>> kind => id => row (null: not there) */
	private array $rows = [];

	/** @var array<int,list<int>> person => the people responsible for them */
	private array $responsible = [];

	/** @var list<int>|null every person in the account */
	private ?array $people = null;

	/** @var array<string,array{0:array<string,string>, 1:array<string,string>, 2:bool}> module table => its facts */
	private array $tables = [];

	/**
	 * @param int|\Closure():int $accountId the account, or how to find it when first needed (a page's
	 *        TenantContext, bound after the services are built)
	 * @param \Closure():array<string,array<string,mixed>> $manifests every ready module's module.json, by id
	 *        (ModuleRegistry::readyModules)
	 */
	public function __construct(
		private readonly PDO $pdo,
		private readonly int|\Closure $accountId,
		private readonly PermissionEngine $engine,
		private readonly \Closure $manifests,
	)
		{
		}

	private function account(): int
		{
		return is_int($this->accountId) ? $this->accountId : (int) ($this->accountId)();
		}

	/** Drops the rows read so far (see the header). */
	public function forget(): void
		{
		$this->rows = [];
		}

	/** Whether a string is shaped like a module kind (`<id>_<table>`, at most 40). */
	public static function looksLikeKind(string $kind): bool
		{
		return strlen($kind) <= 40 && preg_match(self::KIND, $kind) === 1 && !in_array($kind, ['item', 'discussion', 'file', 'project'], true);
		}

	/** Whether the kind's module is on for the account (a kind of no module: false). */
	public function isOn(string $kind): bool
		{
		return preg_match(self::KIND, $kind, $k) === 1 && in_array($k[1], $this->onModules(), true);
		}

	/**
	 * What the site knows of a module kind on for this account, or null:
	 * module, table (its m_ name), page (its path), pageKind (project or
	 * site), permission, noun (the page's title), shows (or null), project
	 * (its `project` column, or null), items (its `item` columns), owned,
	 * seeAll (or null), follows (its follows table, or null).
	 *
	 * @return array{module:string, table:string, page:string, pageKind:string, permission:string, noun:string, shows:?string, project:?string, items:list<string>, owned:bool, seeAll:?string, follows:?string}|null
	 */
	public function facts(string $kind): ?array
		{
		if (array_key_exists($kind, $this->facts))
			{
			return $this->facts[$kind];
			}

		$this->facts[$kind] = null;

		if (!self::looksLikeKind($kind) || !$this->isOn($kind))
			{
			return null;
			}

		preg_match(self::KIND, $kind, $k);
		$m = ($this->manifests)()[$k[1]] ?? null;
		$t = is_array($m) ? ($m['tables'][$k[2]] ?? null) : null;

		if (!is_array($t) || !is_string($t['page'] ?? null))
			{
			return null;
			}

		$page = null;

		foreach ((array) ($m['pages'] ?? []) as $p)
			{
			if (is_array($p) && ($p['path'] ?? null) === $t['page'] && ($p['row'] ?? null) === $k[2] && is_string($p['permission'] ?? null)
				&& in_array($p['kind'] ?? null, ['project', 'site'], true))
				{
				$page = $p;
				}
			}

		if ($page === null)
			{
			return null;
			}

		$table = 'm_' . $kind;

		try
			{
			[$columns, $refs, $follows] = $this->table($table);
			}
		catch (\PDOException)
			{
			return null;
			}

		if ($columns === [] || !isset($columns['id'], $columns['account_id']))
			{
			return null;
			}

		$projects = array_keys(array_filter($refs, static fn (string $r): bool => $r === 'projects'));
		$items    = array_values(array_map('strval', array_keys(array_filter($refs, static fn (string $r): bool => $r === 'items'))));
		// M2 Part 7 (P7-Q10 A): a `person` column as `shows` (it refers to users) names nothing here: a notice
		// names such a row by number, as the Site log does (ModuleSave).
		$shows    = is_string($t['shows'] ?? null) && isset($columns[$t['shows']]) && ($refs[$t['shows']] ?? null) !== 'users'
			? (string) $t['shows'] : null;
		$seeAll   = is_string($t['see_all'] ?? null) && $t['see_all'] !== '' ? (string) $t['see_all'] : null;

		if (count($projects) > 1)
			{
			return null;
			}

		foreach (array_merge($projects, $items, $shows === null ? [] : [$shows]) as $c)
			{
			if (preg_match(self::NAME, (string) $c) !== 1)
				{
				return null;
				}
			}

		return $this->facts[$kind] = [
			'module'     => $k[1],
			'table'      => $table,
			'page'       => (string) $t['page'],
			'pageKind'   => (string) $page['kind'],
			'permission' => (string) $page['permission'],
			'noun'       => ModuleManifest::tableWord($m, $k[2]), // P14-Q11 A
			'shows'      => $shows,
			'project'    => $projects === [] ? null : (string) $projects[0],
			'items'      => $items,
			'owned'      => isset($columns['person_id']),
			'seeAll'     => $seeAll,
			'follows'    => $follows ? $table . '_follows' : null,
			];
		}

	/** Whether this person may see the row now (the header's rule). */
	public function sees(int $userId, string $kind, int $rowId): bool
		{
		return isset($this->shownTo($userId, $kind, [$rowId])[$rowId]);
		}

	/**
	 * Of these rows, those the person may see now, in the order given, with
	 * where each is (its project, or null), its title (`shows`, or #<id>)
	 * and its page's address inside the site.
	 *
	 * @param list<int> $ids
	 * @return array<int, array{projectId:?int, title:string, url:string}>
	 */
	public function shownTo(int $userId, string $kind, array $ids): array
		{
		$f = $this->facts($kind);

		if ($f === null || $userId < 1)
			{
			return [];
			}

		$out = [];

		foreach ($this->read($kind, $f, $ids) as $id => $r)
			{
			if ($r !== null && $this->rowSeen($userId, $f, $r))
				{
				$out[$id] = [
					'projectId' => $r['project'],
					'title'     => $r['title'],
					'url'       => self::url($f, $id, $r['project']),
					];
				}
			}

		return $out;
		}

	/**
	 * What the notify rules need of one row: its project, person (owned
	 * tables), who added it, and its title. Null when it is not there or is
	 * in the bin, or the kind is none here.
	 *
	 * @return array{project:?int, person:?int, addedBy:?int, title:string}|null
	 */
	public function row(string $kind, int $rowId): ?array
		{
		$f = $this->facts($kind);

		if ($f === null)
			{
			return null;
			}

		$r = $this->read($kind, $f, [$rowId])[$rowId] ?? null;

		if ($r === null || $r['deleted'])
			{
			return null;
			}

		return ['project' => $r['project'], 'person' => $r['person'], 'addedBy' => $r['addedBy'], 'title' => $r['title']];
		}

	/**
	 * The people responsible for a person (user_links), who see that
	 * person's rows of an owned table (OwnerRule).
	 *
	 * @return list<int>
	 */
	public function responsibleFor(int $personId): array
		{
		if (!isset($this->responsible[$personId]))
			{
			$s = $this->pdo->prepare('SELECT user_id FROM user_links WHERE account_id = :a AND for_user_id = :p ORDER BY user_id');
			$s->execute(['a' => $this->account(), 'p' => $personId]);
			$this->responsible[$personId] = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
			}

		return $this->responsible[$personId];
		}

	/**
	 * Everyone holding the table's `see_all` where the row is (its project,
	 * or site-wide for a table without a `project` column). [] for a table
	 * without one.
	 *
	 * @return list<int>
	 */
	public function seeAllHolders(string $kind, ?int $projectId): array
		{
		$f = $this->facts($kind);

		if ($f === null || $f['seeAll'] === null)
			{
			return [];
			}

		$out = [];

		foreach ($this->everyone() as $uid)
			{
			if ($this->holds($uid, $f['seeAll'], $f['project'] === null ? null : $projectId))
				{
				$out[] = $uid;
				}
			}

		return $out;
		}

	/** The address of a row's page inside the site (no install folder). */
	public static function url(array $f, int $rowId, ?int $projectId): string
		{
		$path = str_replace('#', (string) $rowId, $f['page']);

		return $f['pageKind'] === 'project'
			? ModuleThing::href($f['module'], $f['page'], (int) $projectId, $rowId)
			: '/' . $f['module'] . ($path === '' ? '' : '/' . $path);
		}

	// ----------------------------------------------------------- internals

	/**
	 * @param array{project:?int, items:list<array{missing:bool, deleted:bool, project:?int}>, person:?int, deleted:bool} $r
	 * @param array<string,mixed> $f
	 */
	private function rowSeen(int $u, array $f, array $r): bool
		{
		if ($r['deleted'])
			{
			return false;
			}

		foreach ($r['items'] as $it)
			{
			if ($it['missing'] || $it['deleted'] || $it['project'] === null
				|| !$this->holds($u, 'project.view', $it['project']) || !$this->holds($u, 'item.view', $it['project']))
				{
				return false;
				}
			}

		$pid = $r['project'];

		if ($pid !== null && !$this->holds($u, 'project.view', $pid))
			{
			return false;
			}

		if ($f['pageKind'] === 'project')
			{
			if ($pid === null || !$this->holds($u, $f['permission'], $pid))
				{
				return false;
				}
			}
		elseif (!$this->holds($u, $f['permission'], null))
			{
			return false;
			}

		if (!$f['owned'])
			{
			return true;
			}

		$owner = $r['person'];

		if ($owner !== null && ($owner === $u || in_array($u, $this->responsibleFor($owner), true)))
			{
			return true;
			}

		if ($f['seeAll'] === null)
			{
			return false;
			}

		if ($f['project'] !== null)
			{
			return $pid !== null && $this->holds($u, $f['seeAll'], $pid);
			}

		return $this->holds($u, $f['seeAll'], null);
		}

	/**
	 * A permission held, asked in the scope it has: in $projectId for a
	 * project permission (no project: no), site-wide for a site one. An
	 * unknown name is no, and never reaches the engine's warning: a module
	 * that is off here has none registered, and is filtered before.
	 */
	private function holds(int $userId, string $permission, ?int $projectId): bool
		{
		$scope = $this->engine->registry()->scopeOf($permission);

		if ($scope === PermissionRegistry::PROJECT)
			{
			return $projectId !== null && $this->engine->allows($userId, $permission, $projectId);
			}

		if ($scope === PermissionRegistry::SITE)
			{
			return $this->engine->allows($userId, $permission);
			}

		return false;
		}

	/**
	 * The rows asked for, read once (see forget()): id => row or null.
	 *
	 * @param array<string,mixed> $f
	 * @param list<int> $ids
	 * @return array<int, array{project:?int, items:list<array{missing:bool, deleted:bool, project:?int}>, person:?int, addedBy:?int, deleted:bool, title:string}|null>
	 */
	private function read(string $kind, array $f, array $ids): array
		{
		$ids  = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
		$want = array_values(array_filter($ids, fn (int $id): bool => !array_key_exists($id, $this->rows[$kind] ?? [])));

		foreach (array_chunk($want, 500) as $chunk)
			{
			foreach ($chunk as $id)
				{
				$this->rows[$kind][$id] = null;
				}

			[$columns] = $this->table($f['table']);
			$cols  = ['t.`id`'];
			$joins = '';

			$cols[] = $f['project'] === null ? 'NULL AS `bfm_project`' : 't.`' . $f['project'] . '` AS `bfm_project`';
			$cols[] = $f['shows'] === null ? 'NULL AS `bfm_title`' : 't.`' . $f['shows'] . '` AS `bfm_title`';
			$cols[] = $f['owned'] ? 't.`person_id` AS `bfm_person`' : 'NULL AS `bfm_person`';
			$cols[] = isset($columns['added_by_id']) ? 't.`added_by_id` AS `bfm_added`' : 'NULL AS `bfm_added`';
			$cols[] = isset($columns['deleted_at']) ? '(t.`deleted_at` IS NOT NULL) AS `bfm_binned`' : '0 AS `bfm_binned`';

			foreach ($f['items'] as $n => $c)
				{
				$cols[]  = 't.`' . $c . '` AS `bfm_i' . $n . '`';
				$cols[]  = "i{$n}.`id` AS `bfm_ii{$n}`";
				$cols[]  = "i{$n}.`project_id` AS `bfm_ip{$n}`";
				$cols[]  = "(i{$n}.`deleted_at` IS NOT NULL) AS `bfm_ib{$n}`";
				$joins  .= " LEFT JOIN `items` i{$n} ON i{$n}.`id` = t.`{$c}` AND i{$n}.`account_id` = t.`account_id`";
				}

			$s = $this->pdo->prepare('SELECT ' . implode(', ', $cols) . ' FROM `' . $f['table'] . '` t' . $joins
				. ' WHERE t.`account_id` = ? AND t.`id` IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')');
			$s->execute(array_merge([$this->account()], $chunk));

			foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r)
				{
				$id    = (int) $r['id'];
				$items = [];

				foreach (array_keys($f['items']) as $n)
					{
					if ($r['bfm_i' . $n] !== null)
						{
						$items[] = [
							'missing' => $r['bfm_ii' . $n] === null,
							'deleted' => (int) $r['bfm_ib' . $n] === 1,
							'project' => $r['bfm_ip' . $n] === null ? null : (int) $r['bfm_ip' . $n],
							];
						}
					}

				$title = $r['bfm_title'] === null || (string) $r['bfm_title'] === '' ? '#' . $id : (string) $r['bfm_title'];

				$this->rows[$kind][$id] = [
					'project' => $r['bfm_project'] === null ? null : (int) $r['bfm_project'],
					'items'   => $items,
					'person'  => $r['bfm_person'] === null ? null : (int) $r['bfm_person'],
					'addedBy' => $r['bfm_added'] === null ? null : (int) $r['bfm_added'],
					'deleted' => (int) $r['bfm_binned'] === 1,
					'title'   => $title,
					];
				}
			}

		$out = [];

		foreach ($ids as $id)
			{
			$out[$id] = $this->rows[$kind][$id] ?? null;
			}

		return $out;
		}

	/**
	 * A module table as the database has it: its columns (name => type), its
	 * columns that are keys to projects, items or users (name => that table),
	 * and whether its follows table is there. Kept for the object's life.
	 *
	 * @return array{0:array<string,string>, 1:array<string,string>, 2:bool}
	 */
	private function table(string $table): array
		{
		static $none = [[], [], false];

		if (isset($this->tables[$table]))
			{
			return $this->tables[$table];
			}

		$s = $this->pdo->prepare('SELECT TABLE_NAME AS t, COLUMN_NAME AS c, DATA_TYPE AS d FROM information_schema.COLUMNS'
			. ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?)');
		$s->execute([$table, $table . '_follows']);
		$columns = [];
		$follows = false;

		foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			if ((string) $r['t'] === $table)
				{
				$columns[(string) $r['c']] = strtolower((string) $r['d']);
				}
			elseif ((string) $r['c'] === 'row_id')
				{
				$follows = true;
				}
			}

		if ($columns === [])
			{
			return $this->tables[$table] = $none;
			}

		$s = $this->pdo->prepare('SELECT COLUMN_NAME AS c, REFERENCED_TABLE_NAME AS r FROM information_schema.KEY_COLUMN_USAGE'
			. ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND REFERENCED_TABLE_SCHEMA = DATABASE()'
			. " AND REFERENCED_TABLE_NAME IN ('projects', 'items') AND REFERENCED_COLUMN_NAME = 'id'");
		$s->execute([$table]);
		$refs = [];

		foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$refs[(string) $r['c']] = (string) $r['r'];
			}

		return $this->tables[$table] = [$columns, $refs, $follows];
		}

	/** @return list<string> the modules on for this account that are ready on the site */
	public function onModules(): array
		{
		if ($this->on === null)
			{
			$s = $this->pdo->prepare('SELECT module_id FROM account_modules WHERE account_id = :a AND on_at IS NOT NULL AND off_at IS NULL');
			$s->execute(['a' => $this->account()]);
			$ready    = ($this->manifests)();
			$this->on = array_values(array_filter(array_map('strval', $s->fetchAll(PDO::FETCH_COLUMN)), static fn (string $id): bool => isset($ready[$id])));
			}

		return $this->on;
		}

	/** @return list<int> every person in the account (deactivated ones are refused by the engine) */
	private function everyone(): array
		{
		if ($this->people === null)
			{
			$s = $this->pdo->prepare('SELECT id FROM users WHERE account_id = :a ORDER BY id');
			$s->execute(['a' => $this->account()]);
			$this->people = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
			}

		return $this->people;
		}
	}
