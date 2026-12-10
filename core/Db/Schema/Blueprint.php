<?php
declare(strict_types=1);

namespace Bfm\Core\Db\Schema;

/**
 * Table definition builder.
 *
 * This class exists to make the schema conventions unbreakable rather than
 * documented. Every rule enforced here maps to a specific defect found in the
 * ProjectPier schema analysis (see ProjectPier-Analysis.md).
 */
final class Blueprint
	{
	/**
	 * Identifiers that are reserved words in MySQL 8.0 and would require
	 * permanent backticking. ProjectPier used `order` in five tables.
	 * This is not the complete reserved list -- it is the subset that realistically
	 * gets reached for when naming columns.
	 */
	private const RESERVED = [
		'order', 'key', 'group', 'index', 'desc', 'asc', 'primary', 'range',
		'rank', 'system', 'lead', 'first', 'last', 'over', 'window', 'rows',
		'read', 'write', 'usage', 'match', 'left', 'right', 'natural', 'using',
		'range', 'partition', 'interval', 'signal', 'resignal', 'call', 'condition',
		'default', 'check', 'option', 'status', 'value', 'values', 'table', 'column',
	];

	/**
	 * The column types a module table may hold (M1 Part 5 step 12): the SQL
	 * of SheetHostBfm::TYPES, so nothing an author typed reaches a statement.
	 */
	private const MODULE_TYPES = '/\A(BIGINT UNSIGNED|INT UNSIGNED|DATETIME|DATE|VARCHAR\((?:[1-9][0-9]{0,2}|1000)\)|MEDIUMTEXT|DECIMAL\(12,4\)|TINYINT\(1\))\z/';

	/** @var array<string,string> column name => SQL fragment */
	private array $columns = [];

	/** @var list<string> */
	private array $primary = [];

	/** @var list<array{name:string,cols:list<string>,unique:bool,fulltext:bool}> */
	private array $keys = [];

	/** @var list<string> */
	private array $foreigns = [];

	/** @var list<string> */
	private array $checks = [];

	private bool $isGlobal = false;

	public function __construct(
		public readonly string $table,
		private readonly string $modulePrefix = '',
		private readonly string $tableOptions = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
	)
		{
		}

	// ---------------------------------------------------------------- flags

	/**
	 * Marks this table as not tenant-scoped.
	 *
	 * Only legitimate for tables that are genuinely install-wide:
	 * `accounts` itself, `migrations`, lookup tables like `file_types`.
	 * Everything else must carry account_id.
	 */
	public function isGlobal(): static
		{
		$this->isGlobal = true;
		return $this;
		}

	// -------------------------------------------------------------- columns

	public function id(string $name = 'id'): static
		{
		$this->guardName($name);
		$this->columns[$name] = "`{$name}` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT";
		$this->primary = [$name];
		return $this;
		}

	/**
	 * The tenant column. Adds the FK to accounts and the leading index in one call
	 * so it is impossible to add the column but forget the index.
	 */
	public function tenant(): static
		{
		$this->columns['account_id'] = '`account_id` BIGINT UNSIGNED NOT NULL';
		$this->foreigns[] = "CONSTRAINT `fk_{$this->table}_account` "
			. 'FOREIGN KEY (`account_id`) REFERENCES `accounts` (`id`)';
		$this->index(['account_id'], "idx_{$this->table}_account");
		return $this;
		}

	public function bigint(string $name, bool $nullable = false, bool $unsigned = true): static
		{
		$this->guardName($name);
		$u = $unsigned ? ' UNSIGNED' : '';
		$n = $nullable ? 'NULL' : 'NOT NULL';
		$this->columns[$name] = "`{$name}` BIGINT{$u} {$n}";
		return $this;
		}

	public function int(string $name, bool $nullable = false, bool $unsigned = true, ?int $default = null): static
		{
		$this->guardName($name);
		$u = $unsigned ? ' UNSIGNED' : '';
		$n = $nullable ? 'NULL' : 'NOT NULL';
		$d = $default !== null ? ' DEFAULT ' . $default : '';
		$this->columns[$name] = "`{$name}` INT{$u} {$n}{$d}";
		return $this;
		}

	/**
	 * Fixed-length bytes (C4): SHA-256 digests are BINARY(32). Compared byte
	 * for byte; no character set or collation applies.
	 */
	public function binary(string $name, int $length, bool $nullable = false): static
		{
		$this->guardName($name);

		if ($length < 1 || $length > 255)
			{
			throw new SchemaViolation("Column `{$name}` on `{$this->table}`: BINARY length must be 1 to 255.");
			}

		$n = $nullable ? 'NULL' : 'NOT NULL';
		$this->columns[$name] = "`{$name}` BINARY({$length}) {$n}";
		return $this;
		}

	/**
	 * Variable-length bytes (C7): search words, folded to lower case
	 * without accents by our own code (SearchWords), so the database
	 * compares bytes and no collation applies. That is what keeps search
	 * results the same on MySQL and MariaDB, every version.
	 */
	public function varbinary(string $name, int $length, bool $nullable = false): static
		{
		$this->guardName($name);

		if ($length < 1 || $length > 3072)
			{
			throw new SchemaViolation("Column `{$name}` on `{$this->table}`: VARBINARY length must be 1 to 3072.");
			}

		$n = $nullable ? 'NULL' : 'NOT NULL';
		$this->columns[$name] = "`{$name}` VARBINARY({$length}) {$n}";
		return $this;
		}

	/**
	 * A stored generated column (C4). First use: folders.parent_key =
	 * IFNULL(parent_id, 0), so a UNIQUE key treats "top level" as one value
	 * (a UNIQUE key lets any number of NULLs through).
	 *
	 * $type and $expression are SQL written in a migration, never input.
	 * No NOT NULL: MariaDB refuses it on generated columns; write an
	 * expression that cannot be NULL instead. A foreign key on a column the
	 * expression reads may not CASCADE or SET NULL (MySQL and MariaDB rule).
	 */
	public function generated(string $name, string $type, string $expression): static
		{
		$this->guardName($name);

		if (preg_match('/\A[A-Z]+(\(\d{1,3}\))?( UNSIGNED)?\z/', $type) !== 1)
			{
			throw new SchemaViolation("Generated column `{$name}` on `{$this->table}`: give a plain SQL type, e.g. BIGINT UNSIGNED.");
			}

		if (trim($expression) === '' || str_contains($expression, ';'))
			{
			throw new SchemaViolation("Generated column `{$name}` on `{$this->table}`: give one expression.");
			}

		$this->columns[$name] = "`{$name}` {$type} GENERATED ALWAYS AS ({$expression}) STORED";
		return $this;
		}

	/**
	 * Small whole numbers (0-255 unsigned): levels, priorities. C2 (items)
	 * is the first table to use it.
	 */
	public function tinyint(string $name, bool $nullable = false, ?int $default = null, bool $unsigned = true): static
		{
		$this->guardName($name);
		$u = $unsigned ? ' UNSIGNED' : '';
		$n = $nullable ? 'NULL' : 'NOT NULL';
		$d = $default !== null ? ' DEFAULT ' . $default : '';
		$this->columns[$name] = "`{$name}` TINYINT{$u} {$n}{$d}";
		return $this;
		}

	public function string(string $name, int $length = 255, bool $nullable = false, ?string $default = null): static
		{
		$this->guardName($name);
		$n = $nullable ? 'NULL' : 'NOT NULL';
		$d = $default !== null ? " DEFAULT " . $this->quote($default) : '';
		$this->columns[$name] = "`{$name}` VARCHAR({$length}) {$n}{$d}";
		return $this;
		}

	public function text(string $name, bool $nullable = true, string $size = 'MEDIUMTEXT'): static
		{
		$this->guardName($name);
		$n = $nullable ? 'NULL' : 'NOT NULL';
		$this->columns[$name] = "`{$name}` {$size} {$n}";
		return $this;
		}

	/**
	 * Datetimes are ALWAYS nullable and never carry a zero default.
	 *
	 * ProjectPier used `DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00'` as a
	 * null sentinel on nearly every table. That fails outright under MySQL 5.7+
	 * default sql_mode (NO_ZERO_DATE, STRICT_TRANS_TABLES), and it pushed zero-date
	 * comparisons into business logic across the whole application.
	 */
	public function datetime(string $name, bool $nullable = true): static
		{
		$this->guardName($name);
		$n = $nullable ? 'NULL' : 'NOT NULL';
		$this->columns[$name] = "`{$name}` DATETIME {$n}";
		return $this;
		}

	public function date(string $name, bool $nullable = true): static
		{
		$this->guardName($name);
		$n = $nullable ? 'NULL' : 'NOT NULL';
		$this->columns[$name] = "`{$name}` DATE {$n}";
		return $this;
		}

	public function bool(string $name, bool $default = false): static
		{
		$this->guardName($name);
		$d = $default ? 1 : 0;
		$this->columns[$name] = "`{$name}` TINYINT(1) NOT NULL DEFAULT {$d}";
		return $this;
		}

	/** @param list<string> $values */
	public function enum(string $name, array $values, ?string $default = null, bool $nullable = false): static
		{
		$this->guardName($name);
		$list = implode(',', array_map($this->quote(...), $values));
		$n = $nullable ? 'NULL' : 'NOT NULL';
		$d = $default !== null ? ' DEFAULT ' . $this->quote($default) : '';
		$this->columns[$name] = "`{$name}` ENUM({$list}) {$n}{$d}";
		return $this;
		}

	/**
	 * A module table's column (M1 Part 5 step 12), by the SQL type its
	 * host type stands for (SheetHostBfm::TYPES). Only those types are
	 * accepted, so a module's install.cbs can never put its own SQL here.
	 * Nullable by default: the engine's rule that only key columns are NOT
	 * NULL (SheetInstaller::definition).
	 */
	public function column(string $name, string $sqlType, bool $nullable = true): static
		{
		$this->guardName($name);

		if (preg_match(self::MODULE_TYPES, $sqlType) !== 1)
			{
			throw new SchemaViolation("Column `{$name}` on `{$this->table}`: `{$sqlType}` is not a module column type.");
			}

		$this->columns[$name] = "`{$name}` {$sqlType} " . ($nullable ? 'NULL' : 'NOT NULL');
		return $this;
		}

	/** Standard audit columns. created_at is the only non-null datetime we allow. */
	public function timestamps(): static
		{
		$this->columns['created_at'] = '`created_at` DATETIME NOT NULL';
		$this->columns['updated_at'] = '`updated_at` DATETIME NULL';
		return $this;
		}

	// ------------------------------------------------------------------ keys

	/** @param list<string> $cols */
	public function primary(array $cols): static
		{
		$this->primary = $cols;
		return $this;
		}

	/** @param list<string> $cols */
	public function index(array $cols, ?string $name = null): static
		{
		$name ??= 'idx_' . $this->table . '_' . implode('_', $cols);
		$this->keys[] = ['name' => $name, 'cols' => $cols, 'unique' => false, 'fulltext' => false];
		return $this;
		}

	/** @param list<string> $cols */
	public function unique(array $cols, ?string $name = null): static
		{
		$name ??= 'uq_' . $this->table . '_' . implode('_', $cols);
		$this->keys[] = ['name' => $name, 'cols' => $cols, 'unique' => true, 'fulltext' => false];
		return $this;
		}

	/**
	 * @param list<string> $cols
	 *
	 * InnoDB has supported FULLTEXT since MySQL 5.6. ProjectPier pinned its
	 * search index to MyISAM for this, which left the index non-transactional
	 * alongside transactional data.
	 */
	public function fulltext(array $cols, ?string $name = null): static
		{
		$name ??= 'ft_' . $this->table . '_' . implode('_', $cols);
		$this->keys[] = ['name' => $name, 'cols' => $cols, 'unique' => false, 'fulltext' => true];
		return $this;
		}

	public function foreign(
		string $column,
		string $refTable,
		string $refColumn = 'id',
		string $onDelete = 'CASCADE',
		?string $name = null,
	): static
		{
		$name ??= "fk_{$this->table}_{$column}";
		$this->foreigns[] = "CONSTRAINT `{$name}` FOREIGN KEY (`{$column}`) "
			. "REFERENCES `{$refTable}` (`{$refColumn}`) ON DELETE {$onDelete}";
		return $this;
		}

	/**
	 * A foreign key over several columns (C3): a link table's
	 * (comment_id, kind) -> comments (id, kind), so the database itself
	 * refuses a comment of one kind in another kind's link table.
	 *
	 * @param list<string> $columns
	 * @param list<string> $refColumns same count and order as $columns
	 */
	public function foreignMany(
		array $columns,
		string $refTable,
		array $refColumns,
		string $onDelete = 'CASCADE',
		?string $name = null,
	): static
		{
		if ($columns === [] || count($columns) !== count($refColumns))
			{
			throw new SchemaViolation("Foreign key on `{$this->table}`: give the same number of columns on both sides.");
			}

		if (!in_array($onDelete, ['CASCADE', 'RESTRICT', 'SET NULL', 'NO ACTION'], true))
			{
			throw new SchemaViolation("Foreign key on `{$this->table}`: ON DELETE {$onDelete} is not one this schema uses.");
			}

		foreach (array_merge($columns, $refColumns, [$refTable]) as $ident)
			{
			self::guardIdentifier($ident, $this->table);
			}

		$name ??= 'fk_' . $this->table . '_' . implode('_', $columns);
		self::guardIdentifier($name, $this->table);

		$this->foreigns[] = 'CONSTRAINT `' . $name . '` FOREIGN KEY (`' . implode('`,`', $columns) . '`) '
			. 'REFERENCES `' . $refTable . '` (`' . implode('`,`', $refColumns) . '`) ON DELETE ' . $onDelete;

		return $this;
		}

	/**
	 * A CHECK constraint (C3). $expression is SQL written in a migration,
	 * never input. Only enforced by MariaDB 10.2.1+ and MySQL 8.0.16+
	 * (older MySQL parses it and ignores it silently): a migration that
	 * relies on one refuses to run on a server that would ignore it
	 * (Platform::checkProblem()).
	 */
	public function check(string $name, string $expression): static
		{
		self::guardIdentifier($name, $this->table);

		if (trim($expression) === '' || str_contains($expression, ';'))
			{
			throw new SchemaViolation("CHECK `{$name}` on `{$this->table}`: give one expression.");
			}

		$this->checks[] = "CONSTRAINT `{$name}` CHECK ({$expression})";

		return $this;
		}

	// ------------------------------------------------------------- compile

	/**
	 * @throws SchemaViolation when a convention is broken.
	 */
	public function toSql(): string
		{
		$this->validate();

		$parts = array_values($this->columns);

		if ($this->primary !== [])
			{
			$cols = implode('`,`', $this->primary);
			$parts[] = "PRIMARY KEY (`{$cols}`)";
			}

		foreach ($this->keys as $key)
			{
			$cols = implode('`,`', $key['cols']);
			$type = $key['fulltext'] ? 'FULLTEXT KEY' : ($key['unique'] ? 'UNIQUE KEY' : 'KEY');
			$parts[] = "{$type} `{$key['name']}` (`{$cols}`)";
			}

		foreach ($this->foreigns as $fk)
			{
			$parts[] = $fk;
			}

		foreach ($this->checks as $check)
			{
			$parts[] = $check;
			}

		return "CREATE TABLE `{$this->table}` (\n  "
			. implode(",\n  ", $parts)
			. "\n) {$this->tableOptions}";
		}

	/**
	 * Columns, keys and foreign keys added to a table that exists (M1 Part 5
	 * step 12: a module's numbered install.cbs step). Only additions: no
	 * primary key, CHECK or global flag, and at least one column, key or
	 * foreign key (M1 Part 10b step 20a: the site's tag key adds a key
	 * alone). The same prefix rules as toSql().
	 *
	 * @throws SchemaViolation
	 */
	public function alterSql(): string
		{
		self::guardPrefix($this->table, $this->modulePrefix);

		if ($this->modulePrefix !== '' && !str_starts_with($this->table, $this->modulePrefix))
			{
			throw new SchemaViolation("Table `{$this->table}` must start with this module's prefix `{$this->modulePrefix}`.");
			}

		if ($this->primary !== [] || $this->checks !== [] || $this->isGlobal)
			{
			throw new SchemaViolation("Table `{$this->table}`: a change adds columns, keys and foreign keys only.");
			}

		if ($this->columns === [] && $this->keys === [] && $this->foreigns === [])
			{
			throw new SchemaViolation("Table `{$this->table}`: a change must add at least one column, key or foreign key.");
			}

		$parts = [];

		foreach ($this->columns as $sql)
			{
			$parts[] = 'ADD COLUMN ' . $sql;
			}

		foreach ($this->keys as $key)
			{
			$cols    = implode('`,`', $key['cols']);
			$type    = $key['fulltext'] ? 'FULLTEXT KEY' : ($key['unique'] ? 'UNIQUE KEY' : 'KEY');
			$parts[] = "ADD {$type} `{$key['name']}` (`{$cols}`)";
			}

		foreach ($this->foreigns as $fk)
			{
			$parts[] = 'ADD ' . $fk;
			}

		return "ALTER TABLE `{$this->table}` " . implode(', ', $parts);
		}

	private function validate(): void
		{
		self::guardPrefix($this->table, $this->modulePrefix);

		if ($this->modulePrefix !== '' && !str_starts_with($this->table, $this->modulePrefix))
			{
			throw new SchemaViolation(sprintf(
				'Table `%s` must start with this module\'s prefix `%s`.',
				$this->table,
				$this->modulePrefix,
			));
			}

		if ($this->primary === [])
			{
			throw new SchemaViolation("Table `{$this->table}` has no primary key.");
			}

		if ($this->isGlobal)
			{
			return;
			}

		if (!isset($this->columns['account_id']))
			{
			throw new SchemaViolation(sprintf(
				'Table `%s` is missing account_id. Call $table->tenant(), or '
				. '$table->isGlobal() if it genuinely is not tenant-scoped.',
				$this->table,
			));
			}

		// account_id must lead the PK or some index, otherwise every tenant-scoped
		// query does a full scan and the filter is useless for performance.
		$leads = ($this->primary[0] ?? null) === 'account_id';
		foreach ($this->keys as $key)
			{
			if (($key['cols'][0] ?? null) === 'account_id')
				{
				$leads = true;
				break;
				}
			}
		if (!$leads)
			{
			throw new SchemaViolation(
				"Table `{$this->table}` has account_id but no index leading with it."
			);
			}
		}

	private function guardName(string $name): void
		{
		if (in_array(strtolower($name), self::RESERVED, true))
			{
			throw new SchemaViolation(sprintf(
				'Column `%s` on table `%s` is a MySQL reserved word. Pick another name '
				. '(e.g. `order` -> `position`).',
				$name,
				$this->table,
			));
			}

		if (!preg_match('/^[a-z][a-z0-9_]*$/', $name))
			{
			throw new SchemaViolation(
				"Column `{$name}` on `{$this->table}`: use lower_snake_case."
			);
			}
		}

	/**
	 * Module tables are m_{id}_{table} (M1 P5-Q1 A), so no module can name a
	 * core table whatever core adds later: a core table (no prefix) may not
	 * start with m_, and a module's prefix must be m_, its id (2-12 lower
	 * letters and digits), then _. Schema::drop() uses the same rule.
	 *
	 * @throws SchemaViolation
	 */
	public static function guardPrefix(string $table, string $modulePrefix): void
		{
		if ($modulePrefix === '')
			{
			if (str_starts_with($table, 'm_'))
				{
				throw new SchemaViolation("Table `{$table}`: names starting m_ are kept for module tables.");
				}

			return;
			}

		if (preg_match('/\Am_[a-z0-9]{2,12}_\z/', $modulePrefix) !== 1)
			{
			throw new SchemaViolation("Module prefix `{$modulePrefix}`: must be m_, the module's id (2-12 lower letters and digits), then _.");
			}
		}

	/** Table, column and constraint names: lower_snake, at most 64 characters (MySQL's limit). */
	private static function guardIdentifier(string $name, string $table): void
		{
		if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $name) !== 1)
			{
			throw new SchemaViolation("Name `{$name}` on `{$table}`: use lower_snake_case, at most 64 characters.");
			}
		}

	private function quote(string $v): string
		{
		return "'" . str_replace("'", "''", $v) . "'";
		}
	}
