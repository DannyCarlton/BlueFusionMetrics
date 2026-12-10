<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Db\Schema\Blueprint;
use Bfm\Core\Db\Schema\SchemaViolation;

/**
 * A module's tables, made and changed by BlueFusionMetrics from its
 * install.cbs (M1 Part 5 step 12; P-2 A: the engine plans, the site
 * builds; P-3 A; P5-Q1 A; Part 10 step 19a: P10-Q6 A, P10-Q7 A, finding 4).
 *
 * ---------------------------------------------------------------------------
 * WHAT A MODULE TABLE IS
 * ---------------------------------------------------------------------------
 * `{table note ...}` in module osh becomes m_osh_note, built with Blueprint
 * so every A0 rule applies:
 *
 *     id             BIGINT UNSIGNED AUTO_INCREMENT, the key          (the site's)
 *     account_id     the account, with its foreign key and index      (the site's)
 *     person_id      only on a table marked `owned`: the person the   (the site's)
 *                    row belongs to, NOT NULL, a foreign key to users
 *                    ON DELETE CASCADE (people are switched off, never
 *                    removed, so the row goes only with them) and an
 *                    index (account_id, person_id) for the owner rule
 *     ...            the sheet's columns, in its order, each NULL
 *     deleted_at     when the row went to its project's bin, or NULL  (the site's)
 *     deleted_by_id  who sent it there; a foreign key to users ON     (the site's)
 *                    DELETE SET NULL, as core's binned things have;
 *                    an index (account_id, deleted_at) for the Bin page
 *                    and the purge
 *     added_by_id    who added the row: the person whose work it is   (the site's)
 *                    (the person acted for), set on add and never
 *                    changed; users ON DELETE SET NULL; an index
 *                    (account_id, added_by_id) for search's Person
 *                    filter (Part 10b step 20a, P10b-Q9 A)
 *     created_at, updated_at                                          (the site's)
 *
 * A column's SQL comes from SheetHostBfm::TYPES by its type's name, never
 * from the sheet. `project`, `item` and `person` columns get an index and a
 * foreign key to projects, items or users, ON DELETE CASCADE (P-3 A).
 * Constraint and index names are a hash of table and column, so a long
 * table name cannot push them past MySQL's 64 characters.
 *
 * Refused (ModuleCheck says so before anything runs): a column the site
 * adds itself (SheetHostBfm::HOST_COLUMNS), a `key` (the site gives every
 * table its own id), a table name longer than MAX_TABLE, a column name
 * Blueprint refuses (reserved words), `{load}` (no table is `shipped` yet).
 *
 * ---------------------------------------------------------------------------
 * STEPS AND HOW THEY ARE RECORDED
 * ---------------------------------------------------------------------------
 * A step is a table's first declaration (`note`) or one numbered change
 * (`note.2`), which may only add columns (the engine's rule). Each is
 * recorded in the migrations table under the module's id when it has run,
 * with a mark of what it does: `note@1f2e3d4c5b6a`. So:
 *
 *   - a step runs once, whatever folder the module's files come from;
 *   - an update that changes a step which has already run (a column added
 *     to the first declaration instead of in a numbered step, a type
 *     changed) is refused by name: the table on the site would not be the
 *     table the files describe;
 *   - an update that leaves out a step which has run is refused too: a
 *     module cannot drop a table or a column by forgetting it (removing a
 *     module's tables is Part 17's, on purpose).
 *
 * `owned` IS IN A FIRST DECLARATION'S MARK ONLY WHEN IT IS THERE (finding 4).
 * A table already made keeps the mark it was recorded with; marking it owned
 * afterwards, or taking the mark off, changes the mark and is refused by
 * name, as a changed column is: the site would read an owner column the
 * table does not have, or leave one nobody fills.
 *
 * ---------------------------------------------------------------------------
 * THE SITE'S OWN STEPS (Part 10 step 19a, P10-Q6 A)
 * ---------------------------------------------------------------------------
 * The bin columns are the site's, not the sheet's, so a table that was made
 * before the site added them must gain them by a step of the site's own:
 * `note+bin`, recorded under the module like any other (`+` is in no table
 * name, so it can never be a step a sheet declares). steps() lists one for
 * every table. A table made from now on is made with the columns already,
 * so its `+bin` step never runs: run() records it in the same moment as the
 * table's own step. A table made before has its `+bin` step pending until
 * an Owner updates its tables on the Modules page (Accept, or an upload),
 * and until then ModuleRegistry draws nothing of the module
 * (missingSiteSteps()), since nothing could save to it or read it as the
 * site now does.
 *
 * Part 10b step 20a adds a second step of the same kind, `note+added` (the
 * `added_by_id` column, P10b-Q9 A). Both are "every table" steps: made with
 * the table, pending for a table made before. missingSiteSteps() lists a
 * table lacking either.
 *
 * ---------------------------------------------------------------------------
 * WHAT A TABLE TAKES (Part 10b step 20a, P10b-Q5 A, Q7 A)
 * ---------------------------------------------------------------------------
 * A table whose rows take comments, tags or files (module.json `tables`), or
 * whose lines feed a notification kind, gains the site's own columns and
 * link tables, one step each, after its numbered changes (the tag key needs
 * the `project` column, which a numbered step may have added):
 *
 *   comments  note+closing   comments_closed_at, comments_closed_by_id
 *                            (users SET NULL): closing the thread (C3 Q9 B)
 *             note+comments  m_<id>_note_comments: account_id, comment_id
 *                            (the key), kind (CHECK = '<id>_note'), row_id;
 *                            (comment_id, kind) -> comments CASCADE; row_id
 *                            -> the table RESTRICT (a purge that misses the
 *                            comments fails, finding 8)
 *             note+seen      m_<id>_note_seen: account_id, user_id, row_id,
 *                            seen_at; key (user_id, row_id); the row
 *                            CASCADE, users RESTRICT ("N new")
 *   tags      note+tagkey    UNIQUE (id, <project column>) on the table
 *             note+tags      m_<id>_note_tags: as core's item_tags, row_id
 *                            for item_id; (tag_id, project_id) -> tags and
 *                            (row_id, project_id) -> the table (id, <project
 *                            column>), both CASCADE, so a tag of another
 *                            project, or a row moved, is refused
 *   files     note+files     m_<id>_note_files: as core's item_files
 *   follows   note+follows   m_<id>_note_follows: as core's item_follows;
 *                            for a table taking any of the three, or one
 *                            whose lines feed a notification kind
 *   self_reported  note+selfrep  self_reported TINYINT(1) NOT NULL DEFAULT 0
 *                            (Part 12 step 22c, P12-Q8 A): only the site
 *                            fills it; a table module.json marks
 *                            `self_reported`
 *
 * These run whenever not yet recorded, for a new table or one already
 * made. What a table takes cannot be taken back by an update: a recorded
 * step module.json no longer asks for is refused by name, as a dropped
 * column is (removing what hangs on rows is Part 17's "Delete its data").
 * Every name stays inside MySQL's 64: the table's kind is at most 40
 * (ModuleCheck), so m_<kind>_comments is at most 51.
 *
 * MySQL cannot undo a finished table change, so each step is recorded the
 * moment it finishes, and a failure stops the run and says which steps ran
 * (Migrator's rule).
 */
final class ModuleTables
	{
	/**
	 * A module table's name at most: Blueprint names the account key
	 * idx_<table>_account (12 more), and MySQL allows 64.
	 */
	public const MAX_TABLE = 52;

	/** The site's step that adds the bin columns: `<table>+bin`. */
	public const BIN_STEP = '+bin';

	/** The columns the bin step adds, in order. */
	public const BIN_COLUMNS = ['deleted_at', 'deleted_by_id'];

	/** The site's step that adds who added the row (Part 10b step 20a, P10b-Q9 A). */
	public const ADDED_STEP = '+added';

	/** The column the added step adds. */
	public const ADDED_COLUMNS = ['added_by_id'];

	/** The site's steps every table has, made with it: site name => step suffix. */
	public const EVERY_TABLE = ['bin' => self::BIN_STEP, 'added' => self::ADDED_STEP];

	/**
	 * What a table may take, and the site's steps for each, in the order
	 * they run (P10b-Q7 A; see the header).
	 */
	public const USES = [
		'comments' => ['closing', 'comments', 'seen'],
		'tags'     => ['tagkey', 'tags'],
		'files'    => ['files'],
		'follows'  => ['follows'],
		'self_reported' => ['selfrep'],
		];

	/** The link tables: site step => the suffix after the table's own name. */
	public const LINKS = ['comments' => '_comments', 'seen' => '_seen', 'tags' => '_tags', 'files' => '_files', 'follows' => '_follows'];

	/** The columns the closing step adds, in order. */
	public const CLOSING_COLUMNS = ['comments_closed_at', 'comments_closed_by_id'];

	/** Characters of the step mark kept in its recorded name. */
	private const MARK = 12;

	/**
	 * The steps install.cbs describes, in the order they run: every table's
	 * first declaration in file order, then the site's every-table steps
	 * (`+bin`, `+added`) for each table, then numbered changes by table and
	 * number (SheetInstaller::plan's order), then what each table takes
	 * ($uses), table by table in file order. Checked by plan() first.
	 *
	 * Each step: name, table, version (0 for a site step), columns, owned (a
	 * first declaration marked `owned`), site (null, or a site step's name:
	 * bin, added, or one of USES'), project (the table's `project` column,
	 * for the tag steps), mark, and other: for a first declaration, the
	 * mark it would have with `owned` the other way round (pending() names
	 * that change), else null.
	 *
	 * $uses comes from module.json and actions.cbs (ModuleCheck): table =>
	 * [comments, tags, files, follows => bool]. Tags need the table's
	 * `project` column; a table asking for them without one is a caller's
	 * fault (ModuleCheck refuses it first).
	 *
	 * @param array<int,array<string,mixed>>    $blocks install.cbs, parsed
	 * @param array<string,array<string,bool>> $uses
	 * @return list<array{name:string,table:string,version:int,columns:list<array{name:string,type:string,size:int}>,owned:bool,site:?string,project:?string,mark:string,other:?string}>
	 */
	public static function steps(array $blocks, array $uses = []): array
		{
		$creates  = [];
		$sites    = [];
		$adds     = [];
		$projects = [];

		foreach ($blocks as $block)
			{
			if (($block['kind'] ?? '') !== 'table')
				{
				continue;
				}

			$version = ($block['version'] ?? null) === null ? 1 : (int) $block['version'];
			$source  = $version === 1 ? (array) ($block['columns'] ?? []) : (array) ($block['add'] ?? []);
			$columns = [];

			foreach ($source as $column)
				{
				$columns[] = [
					'name' => (string) $column['name'],
					'type' => (string) $column['type'],
					'size' => (int) ($column['size'] ?? 0),
					];
				}

			$table = (string) $block['name'];
			$owned = $version === 1 && !empty($block['owned']);
			$fact  = [$table, $version, $columns];

			foreach ($columns as $column)
				{
				if ($column['type'] === 'project')
					{
					$projects[$table] ??= $column['name'];
					}
				}

			$step = [
				'name'    => $table . ($version === 1 ? '' : '.' . $version),
				'table'   => $table,
				'version' => $version,
				'columns' => $columns,
				'owned'   => $owned,
				'site'    => null,
				'project' => null,
				'mark'    => self::mark($owned ? array_merge($fact, ['owned']) : $fact),
				'other'   => $version === 1 ? self::mark($owned ? $fact : array_merge($fact, ['owned'])) : null,
				];

			if ($version === 1)
				{
				$creates[] = $step;
				$sites[]   = self::binStep($table);
				$sites[]   = self::addedStep($table);
				}
			else
				{
				$adds[] = $step;
				}
			}

		usort($adds, static fn (array $a, array $b): int => [$a['table'], $a['version']] <=> [$b['table'], $b['version']]);

		$taken = [];

		foreach ($creates as $create)
			{
			$table = $create['table'];

			foreach (self::USES as $use => $names)
				{
				if (empty($uses[$table][$use]))
					{
					continue;
					}

				foreach ($names as $site)
					{
					$project = $site === 'tagkey' || $site === 'tags' ? ($projects[$table] ?? null) : null;

					if (($site === 'tagkey' || $site === 'tags') && $project === null)
						{
						throw new \InvalidArgumentException('`' . $table . '` takes tags and has no `project` column.');
						}

					$taken[] = self::useStep($table, $site, $project);
					}
				}
			}

		return array_merge($creates, $sites, $adds, $taken);
		}

	/**
	 * Which steps still have to run, given what the migrations table says
	 * has run for this module; or the reasons the files and the site
	 * disagree (see the header). A site step is pending only for a table
	 * already made: a table still to be made gets its columns when it is made.
	 *
	 * @param list<array{name:string,table:string,site?:?string,mark:string,other?:?string}> $steps
	 * @param list<string>                                                                   $applied recorded names, `step@mark`
	 * @return array{pending:list<string>,faults:list<string>}
	 */
	public static function pending(array $steps, array $applied): array
		{
		$ran = self::recorded($applied);

		$pending = [];
		$faults  = [];
		$named   = [];

		foreach ($steps as $step)
			{
			$named[$step['name']] = true;

			if (($step['site'] ?? null) !== null && isset(self::EVERY_TABLE[$step['site']]))
				{
				if (isset($ran[$step['table']]) && !isset($ran[$step['name']]))
					{
					$pending[] = $step['name'];
					}

				continue;
				}

			if (($step['site'] ?? null) !== null)
				{
				if (!isset($ran[$step['name']]))
					{
					$pending[] = $step['name'];
					}
				elseif ($ran[$step['name']] !== $step['mark'])
					{
					$faults[] = 'install.cbs and module.json change ' . self::said($step['name']) . ', which has already been made on this'
						. ' site.';
					}

				continue;
				}

			if (!isset($ran[$step['name']]))
				{
				$pending[] = $step['name'];
				continue;
				}

			if ($ran[$step['name']] === $step['mark'])
				{
				continue;
				}

			if (($step['other'] ?? null) !== null && $ran[$step['name']] === $step['other'])
				{
				$faults[] = 'install.cbs ' . (!empty($step['owned']) ? 'marks' : 'no longer marks') . ' the table `' . $step['table']
					. '` `owned`, and it has already been made on this site ' . (!empty($step['owned']) ? 'without' : 'with')
					. ' an owner for each row. Whether a table\'s rows belong to one person is decided when the table is first'
					. ' made and cannot change.';
				continue;
				}

			$faults[] = 'install.cbs changes ' . self::said($step['name']) . ', which has already been made on this site. A table'
				. ' that exists changes only by a new numbered step (version N) that adds columns.';
			}

		$words   = ['comments' => 'comments', 'tags' => 'tags', 'files' => 'files',
			'follows' => 'follows (comments, tags, files or notifications)', 'self_reported' => 'self-reported marks'];
		$dropped = [];

		foreach (array_keys($ran) as $name)
			{
			$name = (string) $name;

			if (isset($named[$name]))
				{
				continue;
				}

			if (!str_contains($name, '+'))
				{
				$faults[] = 'install.cbs no longer has ' . self::said($name) . ', which has already been made on this site.'
					. ' A module cannot remove a table or a column by leaving it out.';
				continue;
				}

			// An every-table step goes with its table, whose own fault says so;
			// a use step of a table still declared is a use taken back.
			[$table, $site] = explode('+', $name, 2);

			foreach (self::USES as $use => $sites)
				{
				if (in_array($site, $sites, true) && isset($named[$table]) && !isset($dropped[$table . '+' . $use]))
					{
					$dropped[$table . '+' . $use] = true;
					$faults[] = 'module.json no longer says that `' . $table . '` takes ' . $words[$use] . ', and this site has already'
						. ' made ' . self::said($name) . '. What a table takes cannot be taken back by an update: what is attached to'
						. ' its rows would be left with nothing to show it (a module\'s data is removed with "Delete its data").';
					}
				}
			}

		return ['pending' => $pending, 'faults' => $faults];
		}

	/**
	 * The tables made on the site without a step the site now adds to every
	 * table (`note` recorded, `note+bin` or `note+added` not): what
	 * ModuleRegistry leaves a module out for, and the Modules page offers to
	 * update. Needs only the recorded names, no sheet.
	 *
	 * @param list<string> $applied recorded names, `step@mark`
	 * @return list<string> table names, sorted
	 */
	public static function missingSiteSteps(array $applied): array
		{
		$ran     = self::recorded($applied);
		$missing = [];

		foreach (array_keys($ran) as $name)
			{
			$name = (string) $name;

			if (preg_match('/\A[a-z][a-z0-9_]*\z/', $name) !== 1)
				{
				continue;
				}

			foreach (self::EVERY_TABLE as $suffix)
				{
				if (!isset($ran[$name . $suffix]))
					{
					$missing[] = $name;
					break;
					}
				}
			}

		sort($missing, SORT_STRING);

		return $missing;
		}

	/**
	 * The SQL for each step, without running any: Blueprint's rules are
	 * applied here, so a fault (a reserved word for a column) is found
	 * before the first statement runs.
	 *
	 * @param list<array{name:string,table:string,version:int,columns:list<array{name:string,type:string,size:int}>,owned?:bool,site?:?string,project?:?string}> $steps
	 * @return array<string,string> step name => SQL, one statement each
	 * @throws SchemaViolation
	 */
	public static function sql(string $id, array $steps, string $tableOptions): array
		{
		$prefix = 'm_' . $id . '_';
		$out    = [];

		foreach ($steps as $step)
			{
			$table = $prefix . $step['table'];
			$site  = $step['site'] ?? null;

			if ($site !== null && isset(self::LINKS[$site]))
				{
				$out[$step['name']] = self::linkTable($site, $table, $id . '_' . $step['table'], $prefix, $tableOptions,
					$step['project'] ?? null)->toSql();
				continue;
				}

			$b = new Blueprint($table, $prefix, $tableOptions);

			if ($site !== null)
				{
				match ($site)
					{
					'bin'     => self::binColumns($b, $table),
					'added'   => self::addedColumns($b, $table),
					'closing' => self::closingColumns($b, $table),
					'selfrep' => $b->bool('self_reported'),
					'tagkey'  => $b->unique(['id', (string) $step['project']], 'uq_' . self::hash($table, 'id.' . $step['project'])),
					};

				$out[$step['name']] = $b->alterSql();
				continue;
				}

			if ($step['version'] === 1)
				{
				$b->id();
				$b->tenant();

				if (!empty($step['owned']))
					{
					$hash = self::hash($table, 'person_id');
					$b->bigint('person_id');
					$b->index(['account_id', 'person_id'], 'ix_' . $hash);
					$b->foreign('person_id', 'users', 'id', 'CASCADE', 'fk_' . $hash);
					}
				}

			foreach ($step['columns'] as $column)
				{
				// M2 Part 4 step 4b (4b-Q1 A): a yes/no that nothing writes is no, never empty,
				// so `finished = 0` finds it in a {data} and a {cleanup}. Tables made before keep theirs.
				$column['type'] === 'flag'
					? $b->bool($column['name'])
					: $b->column($column['name'], self::sqlType($column['type'], $column['size'], $table));

				$refers = SheetHostBfm::TYPES[$column['type']][1]['refers'] ?? null;

				if ($refers !== null)
					{
					$hash = self::hash($table, $column['name']);
					$b->index([$column['name']], 'ix_' . $hash);
					$b->foreign($column['name'], $refers, 'id', 'CASCADE', 'fk_' . $hash);
					}
				}

			if ($step['version'] === 1)
				{
				self::binColumns($b, $table);
				self::addedColumns($b, $table);
				$b->timestamps();
				}

			$out[$step['name']] = $step['version'] === 1 ? $b->toSql() : $b->alterSql();
			}

		return $out;
		}

	/**
	 * Run the pending steps, in order, recording each as it finishes. A
	 * table's first step also records the site's every-table steps for that
	 * table ($marks names them), since the table is made with their columns.
	 *
	 * @param array<string,string> $sql     every step's SQL (sql())
	 * @param list<string>         $pending the names to run
	 * @param array<string,string> $marks   step name => mark, the site's steps included
	 * @return list<string> the steps that ran (a site step recorded with its table is not one)
	 * @throws ModuleRefused naming the step that failed and the steps that ran before it
	 */
	public static function run(\PDO $pdo, string $id, array $sql, array $pending, array $marks): array
		{
		$ran    = [];
		$record = $pdo->prepare('INSERT INTO `migrations` (`module_id`, `migration`, `ran_at`) VALUES (:m, :n, NOW())');

		foreach ($pending as $name)
			{
			try
				{
				$pdo->exec($sql[$name]);
				}
			catch (\PDOException $e)
				{
				throw ModuleRefused::one('Making ' . self::said($name) . ' failed (' . self::dbMessage($e) . ').'
					. ($ran === [] ? ' No table step had run before it.' : ' These steps ran before it and stay done: '
					. implode(', ', $ran) . '.'));
				}

			$record->execute(['m' => $id, 'n' => $name . '@' . $marks[$name]]);

			if (preg_match('/\A[a-z][a-z0-9_]*\z/', $name) === 1)
				{
				foreach (self::EVERY_TABLE as $suffix)
					{
					if (isset($marks[$name . $suffix]))
						{
						$record->execute(['m' => $id, 'n' => $name . $suffix . '@' . $marks[$name . $suffix]]);
						}
					}
				}

			$ran[] = $name;
			}

		return $ran;
		}

	/**
	 * The recorded steps of one module.
	 *
	 * @return list<string>
	 */
	public static function applied(\PDO $pdo, string $id): array
		{
		$s = $pdo->prepare('SELECT `migration` FROM `migrations` WHERE `module_id` = :m ORDER BY `migration`');
		$s->execute(['m' => $id]);

		return array_map('strval', $s->fetchAll(\PDO::FETCH_COLUMN));
		}

	// ----------------------------------------------------------- internals

	/** The site's bin step for one table: no columns of the sheet's, a mark of its own. */
	private static function binStep(string $table): array
		{
		return [
			'name'    => $table . self::BIN_STEP,
			'table'   => $table,
			'version' => 0,
			'columns' => [],
			'owned'   => false,
			'site'    => 'bin',
			'project' => null,
			'mark'    => self::mark(['site', 'bin', 1, self::BIN_COLUMNS, 'users SET NULL', 'account_id deleted_at']),
			'other'   => null,
			];
		}

	/** The site's added step for one table (P10b-Q9 A). */
	private static function addedStep(string $table): array
		{
		return [
			'name'    => $table . self::ADDED_STEP,
			'table'   => $table,
			'version' => 0,
			'columns' => [],
			'owned'   => false,
			'site'    => 'added',
			'project' => null,
			'mark'    => self::mark(['site', 'added', 1, self::ADDED_COLUMNS, 'users SET NULL', 'account_id added_by_id']),
			'other'   => null,
			];
		}

	/** One step of what a table takes (P10b-Q7 A): `note+comments`. */
	private static function useStep(string $table, string $site, ?string $project): array
		{
		return [
			'name'    => $table . '+' . $site,
			'table'   => $table,
			'version' => 0,
			'columns' => [],
			'owned'   => false,
			'site'    => $site,
			'project' => $project,
			'mark'    => self::mark(['site', $site, 1, $project]),
			'other'   => null,
			];
		}

	/** Who added the row, its index and its key (P10b-Q9 A). */
	private static function addedColumns(Blueprint $b, string $table): void
		{
		$b->bigint('added_by_id', nullable: true);
		$b->index(['account_id', 'added_by_id'], 'ix_' . self::hash($table, 'added_by_id'));
		$b->foreign('added_by_id', 'users', 'id', 'SET NULL', 'fk_' . self::hash($table, 'added_by_id'));
		}

	/** Closing a row's comments (C3 Q9 B), as core's things have. */
	private static function closingColumns(Blueprint $b, string $table): void
		{
		$b->datetime('comments_closed_at');
		$b->bigint('comments_closed_by_id', nullable: true);
		$b->foreign('comments_closed_by_id', 'users', 'id', 'SET NULL', 'fk_' . self::hash($table, 'comments_closed_by_id'));
		}

	/**
	 * One link table of a module table, as core's own (0008, 0009, 0011,
	 * 0012) with `row_id` for the thing: see the header. Every key and index
	 * name is a hash of the link table, so none passes 64 characters.
	 */
	private static function linkTable(string $site, string $table, string $kind, string $prefix, string $tableOptions,
		?string $project): Blueprint
		{
		$link = $table . self::LINKS[$site];
		$b    = new Blueprint($link, $prefix, $tableOptions);
		$h    = static fn (string $what): string => self::hash($link, $what);

		$b->tenant();

		switch ($site)
			{
			case 'comments':
			case 'files':
				$own = $site === 'comments' ? 'comment_id' : 'file_id';
				$b->bigint($own);
				$b->string('kind', 40);
				$b->bigint('row_id');
				$b->primary([$own]);
				$b->index(['account_id', 'row_id', $own], 'ix_' . $h('account_row'));
				$b->index([$own, 'kind'], 'ix_' . $h('own_kind'));
				$b->index(['row_id'], 'ix_' . $h('row'));
				$b->foreignMany([$own, 'kind'], $site === 'comments' ? 'comments' : 'files', ['id', 'kind'], 'CASCADE', 'fk_' . $h('own'));
				$b->foreign('row_id', $table, 'id', 'RESTRICT', 'fk_' . $h('row'));
				$b->check('ck_' . $h('kind'), "`kind` = '" . $kind . "'");
				break;

			case 'seen':
				$b->bigint('user_id');
				$b->bigint('row_id');
				$b->datetime('seen_at', nullable: false);
				$b->primary(['user_id', 'row_id']);
				$b->index(['account_id', 'user_id'], 'ix_' . $h('account_user'));
				$b->index(['row_id'], 'ix_' . $h('row'));
				$b->foreign('row_id', $table, 'id', 'CASCADE', 'fk_' . $h('row'));
				$b->foreign('user_id', 'users', 'id', 'RESTRICT', 'fk_' . $h('user'));
				break;

			case 'tags':
				$b->bigint('tag_id');
				$b->bigint('row_id');
				$b->bigint('project_id');
				$b->bigint('added_by_id');
				$b->bigint('written_by_id', nullable: true);
				$b->datetime('added_at', nullable: false);
				$b->primary(['row_id', 'tag_id']);
				$b->index(['account_id', 'tag_id', 'row_id'], 'ix_' . $h('tag'));
				$b->index(['tag_id', 'project_id'], 'ix_' . $h('tag_project'));
				$b->index(['row_id', 'project_id'], 'ix_' . $h('row_project'));
				$b->foreignMany(['tag_id', 'project_id'], 'tags', ['id', 'project_id'], 'CASCADE', 'fk_' . $h('tag'));
				$b->foreignMany(['row_id', 'project_id'], $table, ['id', (string) $project], 'CASCADE', 'fk_' . $h('row'));
				$b->foreign('added_by_id', 'users', 'id', 'RESTRICT', 'fk_' . $h('added_by'));
				$b->foreign('written_by_id', 'users', 'id', 'RESTRICT', 'fk_' . $h('written_by'));
				break;

			case 'follows':
				$b->bigint('row_id');
				$b->bigint('user_id');
				$b->enum('state', ['following', 'stopped']);
				$b->enum('reason', ['added', 'assigned', 'commented', 'mentioned', 'chose']);
				$b->datetime('changed_at', nullable: false);
				$b->primary(['row_id', 'user_id']);
				$b->index(['account_id', 'user_id'], 'ix_' . $h('account_user'));
				$b->foreign('row_id', $table, 'id', 'CASCADE', 'fk_' . $h('row'));
				$b->foreign('user_id', 'users', 'id', 'CASCADE', 'fk_' . $h('user'));
				break;
			}

		return $b;
		}

	/** The bin columns, their index and their key, on a table being made or changed. */
	private static function binColumns(Blueprint $b, string $table): void
		{
		$b->datetime('deleted_at');
		$b->bigint('deleted_by_id', nullable: true);
		$b->index(['account_id', 'deleted_at'], 'ix_' . self::hash($table, 'deleted_at'));
		$b->foreign('deleted_by_id', 'users', 'id', 'SET NULL', 'fk_' . self::hash($table, 'deleted_by_id'));
		}

	/** A constraint or index name's hash part: 20 characters of the table and column. */
	private static function hash(string $table, string $column): string
		{
		return substr(hash('sha256', $table . '.' . $column), 0, 20);
		}

	/** @param list<mixed> $fact */
	private static function mark(array $fact): string
		{
		return substr(hash('sha256', (string) json_encode($fact)), 0, self::MARK);
		}

	/**
	 * Recorded names by step: `note@abc` gives note => abc; a name without a
	 * mark gives ''.
	 *
	 * @param list<string> $applied
	 * @return array<string,string>
	 */
	private static function recorded(array $applied): array
		{
		$ran = [];

		foreach ($applied as $record)
			{
			$at = strrpos($record, '@');

			if ($at === false)
				{
				$ran[$record] = '';
				continue;
				}

			$ran[substr($record, 0, $at)] = substr($record, $at + 1);
			}

		return $ran;
		}

	/** A host type's SQL, with its length where it has one (the engine's rule). */
	private static function sqlType(string $type, int $size, string $table): string
		{
		$spec = SheetHostBfm::TYPES[$type] ?? null;

		if ($spec === null)
			{
			throw new SchemaViolation('`' . $table . '`: `' . $type . '` is not a column type this site has.');
			}

		[$sql, $options] = $spec;

		return isset($options['length']) ? sprintf($sql, max(1, min((int) $options['length'], $size))) : $sql;
		}

	/** A step as a sentence says it: "the table `note`", "step 2 of `note`", "the site's bin columns on `note`". */
	public static function said(string $name): string
		{
		if (str_contains($name, '+'))
			{
			[$table, $site] = explode('+', $name, 2);
			$words = [
				'bin'      => 'the site\'s bin columns on',
				'added'    => 'the site\'s `added_by_id` column on',
				'closing'  => 'the site\'s comment-closing columns on',
				'comments' => 'the site\'s comment links for',
				'seen'     => 'the site\'s "N new" marks for',
				'tagkey'   => 'the site\'s key for tags on',
				'tags'     => 'the site\'s tag links for',
				'files'    => 'the site\'s file links for',
				'follows'  => 'the site\'s follows for',
				'selfrep'  => 'the site\'s `self_reported` column on',
				];

			return ($words[$site] ?? 'the site\'s step `' . $site . '` on') . ' `' . $table . '`';
			}

		$dot = strpos($name, '.');

		return $dot === false ? 'the table `' . $name . '`' : 'step ' . substr($name, $dot + 1) . ' of `' . substr($name, 0, $dot) . '`';
		}

	/** The database's own words, without the SQLSTATE code. */
	private static function dbMessage(\PDOException $e): string
		{
		$text = $e->errorInfo[2] ?? $e->getMessage();

		return mb_substr((string) $text, 0, 300, 'UTF-8');
		}
	}
