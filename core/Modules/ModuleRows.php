<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\TenantRepository;
use PDO;

/**
 * One module table, written (M1 Part 10 step 19b; P10-Q1 to Q4 A and the
 * "regardless" list). A TenantRepository like every core table, so the
 * account a row belongs to is set by the site on every insert and every
 * write is held to {SCOPE}, never by a value the form sent.
 *
 * ModuleSave decides what is written; this only writes it. The table's name
 * and the read condition come from the sheet host (SheetHostBfm::table(),
 * scope()), handed in, so a row this writes or locks is always one a sheet
 * of the same reader could read. The host's condition is written with ?
 * marks; they are named here (:s0, :s1 ...) because {SCOPE} binds by name
 * and PDO does not take both kinds in one statement.
 *
 * Column names reach SQL only after a check against the table's own
 * columns (install.cbs) and the site's (SheetHostBfm::HOST_COLUMNS), and
 * the name pattern; every value is bound.
 *
 * Machinery: holds the PDO, so it is never on Deps.
 */
final class ModuleRows extends TenantRepository
	{
	private const NAME = '/\A[a-z][a-z0-9_]*\z/';

	/**
	 * @param string             $name    the table's full name (SheetHostBfm::table)
	 * @param array<string,string> $columns install.cbs's columns, name => type
	 * @param array{sql:string,params:list<mixed>} $scope the host's read condition (SheetHostBfm::scope)
	 */
	public function __construct(
		PDO $pdo,
		TenantContext $tenant,
		private readonly string $name,
		private readonly array $columns,
		private readonly array $scope,
	)
		{
		parent::__construct($pdo, $tenant);

		if (preg_match('/\Am_[a-z][a-z0-9]{1,11}_[a-z][a-z0-9_]*\z/', $name) !== 1 || strlen($name) > 64)
			{
			throw new \LogicException('`' . $name . '` is not a module table name.');
			}

		if (substr_count($scope['sql'], '?') !== count($scope['params']))
			{
			throw new \LogicException('The read condition for `' . $name . '` has ' . substr_count($scope['sql'], '?') . ' marks and '
				. count($scope['params']) . ' values.');
			}
		}

	protected function table(): string
		{
		return $this->name;
		}

	/**
	 * The row, read again and locked until the transaction ends (the
	 * "regardless" list: two people saving at once cannot reach a row the
	 * checks did not), if the reader may still see it; null if not.
	 *
	 * @param list<string> $columns
	 * @return array<string,mixed>|null
	 */
	public function lock(int $id, array $columns): ?array
		{
		$list = '`id`';

		foreach (array_values(array_unique($columns)) as $column)
			{
			if ($column !== 'id')
				{
				$list .= ', `' . $this->column($column) . '`';
				}
			}

		[$sql, $params] = $this->named();
		$row = $this->scoped('SELECT ' . $list . ' FROM {T} WHERE {SCOPE} AND `id` = :__id AND (' . $sql . ') LIMIT 1 FOR UPDATE',
			$params + ['__id' => $id])->fetch(PDO::FETCH_ASSOC);

		return is_array($row) && (int) $row['id'] === $id ? $row : null;
		}

	/**
	 * Rows of this table the reader may see (the host's condition) and not in
	 * the bin, by $where, in id order, at most $limit (M1 Part 12 step 22d:
	 * what the site's words on an action read, Verbs\AllStepsSeen). Each
	 * condition is [column, '=' | '<=' | 'in', value]; 'in' takes a list, and
	 * an empty list matches nothing. Every value is bound.
	 *
	 * @param list<string>                          $columns
	 * @param list<array{0:string,1:string,2:mixed}> $where
	 * @return list<array<string,mixed>>
	 */
	public function select(array $columns, array $where, int $limit): array
		{
		$list = [];

		foreach (array_values(array_unique($columns)) as $column)
			{
			$list[] = '`' . $this->column((string) $column) . '`';
			}

		if ($list === [])
			{
			throw new \LogicException('A select of `' . $this->name . '` with no columns.');
			}

		[$sql, $params] = $this->named();
		$cond           = [];
		$n              = 0;

		foreach ($where as $w)
			{
			[$column, $op, $value] = $w;
			$c                      = '`' . $this->column((string) $column) . '`';

			if ($op === '=' || $op === '<=')
				{
				$cond[]             = $c . ' ' . $op . ' :__w' . $n;
				$params['__w' . $n] = $value;
				$n++;
				continue;
				}

			if ($op !== 'in')
				{
				throw new \LogicException('`' . $op . '` is not a comparison a select of `' . $this->name . '` makes.');
				}

			$values = array_values((array) $value);

			if ($values === [])
				{
				return [];
				}

			$marks = [];

			foreach ($values as $v)
				{
				$marks[]            = ':__w' . $n;
				$params['__w' . $n] = $v;
				$n++;
				}

			$cond[] = $c . ' IN (' . implode(', ', $marks) . ')';
			}

		return $this->scoped('SELECT ' . implode(', ', $list) . ' FROM {T} WHERE {SCOPE} AND `deleted_at` IS NULL AND (' . $sql . ')'
			. ($cond === [] ? '' : ' AND ' . implode(' AND ', $cond)) . ' ORDER BY `id` LIMIT ' . max(1, min(100000, $limit)),
			$params)->fetchAll(PDO::FETCH_ASSOC);
		}

	/**
	 * Whole seconds since the row was made, by the database's own clock (the
	 * one that wrote created_at; M1 Part 12 step 22d, Verbs\AtLeast), or null
	 * when the reader may not see it.
	 */
	public function age(int $id): ?int
		{
		[$sql, $params] = $this->named();
		$got            = $this->scoped('SELECT TIMESTAMPDIFF(SECOND, `created_at`, NOW()) FROM {T} WHERE {SCOPE} AND `id` = :__id AND (' . $sql
			. ') LIMIT 1', $params + ['__id' => $id])->fetchColumn();

		return $got === false || $got === null ? null : max(0, (int) $got);
		}

	/**
	 * Whether any row of this account's table holds $match's values (M2 Part 7
	 * step 7a, P7-Q5 A: an action's `once`, Verbs\Once): every row, in the bin
	 * or not, whoever it belongs to, so not the host's read condition; null
	 * matches null (`<=>`). The caller holds the module's lock for the account
	 * (ModuleSave), so this is asked once at a time. A locking read, so it
	 * sees the newest committed rows even in a transaction that read the
	 * table before the lock (a reaction's step reads the event's row first).
	 *
	 * @param array<string,mixed> $match column => value, at least one
	 */
	public function taken(array $match): bool
		{
		if ($match === [])
			{
			throw new \LogicException('A `once` read of `' . $this->name . '` with no columns.');
			}

		$cond   = [];
		$params = [];
		$n      = 0;

		foreach ($match as $column => $value)
			{
			$cond[]             = '`' . $this->column((string) $column) . '` <=> :__o' . $n;
			$params['__o' . $n] = is_bool($value) ? (int) $value : $value;
			$n++;
			}

		return $this->scoped('SELECT 1 FROM {T} WHERE {SCOPE} AND ' . implode(' AND ', $cond) . ' LIMIT 1 FOR UPDATE', $params)
			->fetchColumn() !== false;
		}

	/**
	 * The values $column holds among this account's rows holding $match's
	 * values (M2 Part 7 step 7a, P7-Q3 A: who already has a line, for {part
	 * add_members}), as taken() sees rows: every row, in the bin or not,
	 * whoever it belongs to. value => true while at least one such row is out
	 * of the bin, false when every one is in it. Whole numbers only (a person
	 * column); not a locking read: the save's own `once` judges again.
	 *
	 * @param array<string,mixed> $match column => value, at least one
	 * @return array<int,bool>
	 */
	public function heldBy(string $column, array $match): array
		{
		if ($match === [])
			{
			throw new \LogicException('A read of who holds a row of `' . $this->name . '` with nothing to match.');
			}

		$cond   = [];
		$params = [];
		$n      = 0;

		foreach ($match as $c => $value)
			{
			$cond[]             = '`' . $this->column((string) $c) . '` <=> :__h' . $n;
			$params['__h' . $n] = is_bool($value) ? (int) $value : $value;
			$n++;
			}

		$col = $this->column($column);
		$out = [];

		foreach ($this->scoped('SELECT `' . $col . '` AS v, MAX(`deleted_at` IS NULL) AS live FROM {T} WHERE {SCOPE} AND ' . implode(' AND ', $cond)
			. ' AND `' . $col . '` IS NOT NULL GROUP BY `' . $col . '`', $params)->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$out[(int) $r['v']] = (int) $r['live'] === 1;
			}

		return $out;
		}

	/**
	 * A new row: $data by column, the account, created and updated times set
	 * here. Its id.
	 *
	 * @param array<string,mixed> $data
	 */
	public function insert(array $data): int
		{
		$now = $this->now();
		$row = [];

		foreach ($data as $column => $value)
			{
			$row[$this->column((string) $column)] = $value;
			}

		foreach (['account_id', 'created_at', 'updated_at', 'deleted_at', 'deleted_by_id', 'comments_closed_at', 'comments_closed_by_id'] as $own)
			{
			if (array_key_exists($own, $row))
				{
				throw new \LogicException('`' . $own . '` is set by the site, never handed in.');
				}
			}

		return $this->insertScoped($row + ['created_at' => $now, 'updated_at' => $now]);
		}

	/**
	 * Changes $data on one row of this account and its updated time.
	 *
	 * @param array<string,mixed> $data
	 */
	public function update(int $id, array $data): void
		{
		if ($data === [])
			{
			throw new \LogicException('An update with nothing to change.');
			}

		$set    = [];
		$params = ['__id' => $id];
		$n      = 0;

		foreach ($data as $column => $value)
			{
			$column = $this->column((string) $column);

			if (in_array($column, ['id', 'account_id', 'person_id', 'created_at', 'updated_at', 'deleted_at', 'deleted_by_id', 'added_by_id',
				'comments_closed_at', 'comments_closed_by_id'], true))
				{
				throw new \LogicException('`' . $column . '` is the site\'s, never changed by an action.');
				}

			$set[]            = '`' . $column . '` = :v' . $n;
			$params['v' . $n] = $value;
			$n++;
			}

		$this->scoped('UPDATE {T} SET ' . implode(', ', $set) . ', `updated_at` = :__now WHERE {SCOPE} AND `id` = :__id',
			$params + ['__now' => $this->now()]);
		}

	/** Sends one row to its project's bin (P10-Q6 A): when and by whom. */
	public function bin(int $id, ?int $by): void
		{
		$now = $this->now();
		$this->scoped('UPDATE {T} SET `deleted_at` = :__now, `deleted_by_id` = :__by, `updated_at` = :__now2 WHERE {SCOPE} AND `id` = :__id'
			. ' AND `deleted_at` IS NULL', ['__now' => $now, '__now2' => $now, '__by' => $by, '__id' => $id]);
		}

	/**
	 * A project's binned rows of this table (Part 10 step 19d, P10-Q6 A),
	 * latest first, at most $limit: id, deleted_at, deleted_by_id and
	 * $columns. Built with the host's bin condition (SheetHostBfm::binScope),
	 * so only rows the reader could read were they not binned.
	 *
	 * @param list<string> $columns
	 * @return list<array<string,mixed>>
	 */
	public function binned(string $projectColumn, int $projectId, array $columns, int $limit): array
		{
		$list = '`id`, `deleted_at`, `deleted_by_id`';

		foreach (array_values(array_unique($columns)) as $column)
			{
			if (!in_array($column, ['id', 'deleted_at', 'deleted_by_id'], true))
				{
				$list .= ', `' . $this->column($column) . '`';
				}
			}

		[$sql, $params] = $this->named();

		return $this->scoped('SELECT ' . $list . ' FROM {T} WHERE {SCOPE} AND `deleted_at` IS NOT NULL AND `' . $this->column($projectColumn)
			. '` = :__pid AND (' . $sql . ') ORDER BY `deleted_at` DESC, `id` DESC LIMIT ' . max(1, min(1000, $limit)),
			$params + ['__pid' => $projectId])->fetchAll(PDO::FETCH_ASSOC);
		}

	/** Takes one row out of its project's bin (P10-Q6 A). */
	public function restore(int $id): void
		{
		$this->scoped('UPDATE {T} SET `deleted_at` = NULL, `deleted_by_id` = NULL, `updated_at` = :__now WHERE {SCOPE} AND `id` = :__id'
			. ' AND `deleted_at` IS NOT NULL', ['__now' => $this->now(), '__id' => $id]);
		}

	/** Removes one row at once (a row with no project, P10-Q6 A). */
	public function delete(int $id): void
		{
		$this->scoped('DELETE FROM {T} WHERE {SCOPE} AND `id` = :__id', ['__id' => $id]);
		}

	/**
	 * Whether a row of this account is there and not in the bin (M1 Part 11
	 * step 21d: the row a reaction's event is about). No reader: BFM Cron asks.
	 */
	public function present(int $id): bool
		{
		return $id > 0 && $this->scoped('SELECT 1 FROM {T} WHERE {SCOPE} AND `id` = :__id AND `deleted_at` IS NULL LIMIT 1',
			['__id' => $id])->fetchColumn() !== false;
		}

	/**
	 * A {cleanup}'s rows (M1 Part 11 step 21d, ModuleCleanupJob): this
	 * account's rows made more than $days days ago (`created_at`, the site's)
	 * that the clean-up's `where` picks, oldest first, at most $limit, locked
	 * until the transaction ends; their ids. A row in its project's bin is
	 * left to the bin, whose own days remove it. $query is SheetQuery::where()
	 * of the `where` (null: none): its marks are `?`, its values literals only,
	 * since a clean-up has no page and no reader (the engine refuses a `$`
	 * path there; anything else here is the site's fault).
	 *
	 * @param array{sql:string,params:list<array<string,mixed>>}|null $query
	 * @return list<int>
	 */
	public function oldIds(int $days, ?array $query, int $limit): array
		{
		if ($days < 1 || $days > 3650)
			{
			throw new \LogicException('A clean-up removes rows older than 1 to 3,650 days.');
			}

		$sql    = '';
		$params = ['__days' => $days];

		if ($query !== null)
			{
			$values = [];

			foreach ($query['params'] as $p)
				{
				if (!is_array($p) || ($p['kind'] ?? null) !== 'literal')
					{
					throw new \LogicException('A clean-up\'s `where` on `' . $this->name . '` names something other than a fixed value.');
					}

				$values[] = $p['value'];
				}

			if (substr_count($query['sql'], '?') !== count($values))
				{
				throw new \LogicException('A clean-up\'s `where` on `' . $this->name . '` has ' . substr_count($query['sql'], '?') . ' marks and '
					. count($values) . ' values.');
				}

			$n   = 0;
			$sql = ' AND (' . preg_replace_callback('/\?/', static function () use (&$n): string
				{
				return ':w' . $n++;
				}, $query['sql']) . ')';

			foreach ($values as $i => $value)
				{
				$params['w' . $i] = $value;
				}
			}

		return array_map('intval', $this->scoped(
			'SELECT `id` FROM {T} WHERE {SCOPE} AND `deleted_at` IS NULL AND `created_at` < NOW() - INTERVAL :__days DAY' . $sql
			. ' ORDER BY `id` LIMIT ' . max(1, min(5000, $limit)) . ' FOR UPDATE',
			$params,
		)->fetchAll(PDO::FETCH_COLUMN));
		}

	/**
	 * The rows of this account whose $column names one of $ids (M2 Part 4
	 * step 4b, P4-Q5 A: a clean-up also removes the module's rows that name a
	 * row it removes, module.json `names`), locked until the transaction
	 * ends; their ids. A row in its project's bin is counted too: the row it
	 * names is going for good, so nothing could ever show it again. $column
	 * must be an `id` column of this table; anything else is the site's own
	 * wiring fault.
	 *
	 * @param list<int> $ids
	 * @return list<int>
	 */
	public function idsNaming(string $column, array $ids): array
		{
		$column = $this->column($column);

		if (($this->columns[$column] ?? '') !== 'id')
			{
			throw new \LogicException('`' . $this->name . '`.`' . $column . '` is not an `id` column, so it names no row.');
			}

		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
		$out = [];

		foreach (array_chunk($ids, 1000) as $chunk)
			{
			$marks  = [];
			$params = [];

			foreach ($chunk as $i => $id)
				{
				$marks[]            = ':__n' . $i;
				$params['__n' . $i] = $id;
				}

			$out = array_merge($out, array_map('intval', $this->scoped('SELECT `id` FROM {T} WHERE {SCOPE} AND `' . $column . '` IN ('
				. implode(', ', $marks) . ') ORDER BY `id` FOR UPDATE', $params)->fetchAll(PDO::FETCH_COLUMN)));
			}

		return array_values(array_unique($out));
		}

	/**
	 * Removes these rows of this account at once (ModuleCleanupJob, after
	 * oldIds() or idsNaming() locked them). How many went.
	 *
	 * @param list<int> $ids
	 */
	public function deleteIds(array $ids): int
		{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));

		if ($ids === [])
			{
			return 0;
			}

		$marks  = [];
		$params = [];

		foreach ($ids as $i => $id)
			{
			$marks[]             = ':__i' . $i;
			$params['__i' . $i] = $id;
			}

		return $this->scoped('DELETE FROM {T} WHERE {SCOPE} AND `id` IN (' . implode(', ', $marks) . ')', $params)->rowCount();
		}

	// ----------------------------------------------------------- internals

	/** A column this table has, by name; anything else is the site's own wiring fault. */
	private function column(string $column): string
		{
		if (preg_match(self::NAME, $column) !== 1 || (!isset($this->columns[$column]) && !in_array($column, SheetHostBfm::HOST_COLUMNS, true)))
			{
			throw new \LogicException('`' . $this->name . '` has no column `' . $column . '`.');
			}

		return $column;
		}

	/**
	 * The host's condition with named marks.
	 *
	 * @return array{0:string,1:array<string,mixed>}
	 */
	private function named(): array
		{
		$params = [];
		$n      = 0;
		$sql    = (string) preg_replace_callback('/\?/', static function () use (&$n): string
			{
			return ':s' . $n++;
			}, $this->scope['sql']);

		foreach (array_values($this->scope['params']) as $i => $value)
			{
			$params['s' . $i] = $value;
			}

		return [$sql, $params];
		}

	/** The database's own time, as core writes every time (UTC on this connection). */
	private function now(): string
		{
		return (string) $this->unscoped('SELECT NOW()')->fetchColumn();
		}
	}
