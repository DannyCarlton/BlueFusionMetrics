<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Modules\Verbs\ForPerson;
use Bfm\Core\Modules\Verbs\Once;
use Bfm\Core\Modules\Verbs\OnceTaken;
use Bfm\Core\Modules\Verbs\SelfReported;
use Bfm\Core\Modules\Verbs\VerbContext;
use Bfm\Core\Modules\Verbs\VerbRefused;
use Bfm\Core\Modules\Verbs\VerbRun;
use PDO;

/**
 * The save of a module's form (M1 Part 10 step 19b; P10-Q3 A, P10-Q4 A,
 * P10-Q6 A and the "regardless" list in M1-P10-QUESTIONS-PROPOSED.md).
 *
 * ModulePages has made every check first (the module, the page, both
 * permissions, the row, every field, and that the page draws the posted
 * form now, P10-Q1 A); this writes.
 *
 * ---------------------------------------------------------------------------
 * ONE STEP
 * ---------------------------------------------------------------------------
 * The row and its log line are written in one Transaction::run(), or
 * neither is. The account, the created and updated times and the owner (an
 * `owned` table) are the site's, never the form's. A change, set or remove
 * reads its row again inside the step, locked, through the host's own read
 * condition (on an owned table OwnerRule's too, Part 10 step 19c): a row gone
 * or no longer seen since the checks is a 404 and nothing is written (a
 * link to its owner removed meanwhile, say); a `rows own` row that is no
 * longer the reader's, 403.
 * A change and a set write only the action's `fields` and its `with`
 * columns (step 21f: values the page function took from the page, never
 * from the form; P9-Q4 A), and its `beside` column (Part 15 step 25d,
 * P15-Q3 A: the id of the row the form sat beside, which ModulePages held to
 * the page as drawn now). An add writes them too.
 *
 *   add      a new row; the owner of an owned table's row is the reader (the
 *            person acted for, the page's $reader), and so is `added_by_id`
 *            on every table (Part 10b step 20a, P10b-Q9 A); "saved". An
 *            action saying `for <person column>` (M2 Part 2 step 2b,
 *            M2-Q13 A) makes the person chosen there the owner instead;
 *            `added_by_id` stays the reader, and the log line's details carry
 *            the owner (ForPerson::DETAIL). `for <person column> from
 *            <beside column>` (M2 Part 7 step 7b, P7-Q4 A): the same, the
 *            person being the owner of the row the form sat beside, which
 *            ModulePages read and put in $values. addedId() gives the new
 *            row's number, for `opens` (step 2a)
 *   change   the fields that differ from the row; none: nothing written,
 *   set      no log line, "same" (core's rule: Nothing had changed.)
 *   remove   a row with a project (its `project` column filled) goes to
 *            that project's bin: deleted when and by whom (the person
 *            typing, as core's bin); any other row is removed at once;
 *            "removed"
 *
 * ---------------------------------------------------------------------------
 * THE SITE'S WORDS (M1 Part 12 step 22d; Verbs\VerbRun)
 * ---------------------------------------------------------------------------
 * An action that says at_least, all_steps_seen or self_reported is judged
 * inside this step, the last check of all: a change or set after its row is
 * locked (with created_at, the link column and the mark already there read
 * with it), an add before its insert. A refusal (Verbs\VerbRefused) leaves
 * the step with nothing written; the page draws the form again with the
 * reasons. Otherwise the save adds the mark the words call for
 * (`self_reported` = 1, never back to 0), and its log line carries
 * `self_reported: true` (SelfReported::DETAIL), which the Site log, feeds
 * and notifications print as "(self-reported)". `self_reported` among an
 * action's values is the site's fault: no form, `with` or reaction writes it.
 *
 * `once <columns>` on an add (M2 Part 7 step 7a, P7-Q5 A; Verbs\Once) is
 * judged in the same step, after the owner is known and before the insert:
 * the module's own row for the account in `account_modules` is locked (FOR
 * UPDATE, held to the end of the transaction, the reaction job's own when it
 * runs the action), so two such saves of one module in one account are
 * judged one after the other whatever the isolation level; then any row of
 * the table with the same values in those columns, in the bin or not,
 * whoever's, refuses the save (OnceTaken, a VerbRefused). It needs no
 * VerbContext. Not the account's row in `accounts`: every new row of every
 * table checks that row (its foreign key), so locking it would hold up all
 * of the account's writes, sign-ins included (m2-once.php's race found it).
 * See lockModule() for why this row cannot deadlock with the reaction job.
 *
 * ---------------------------------------------------------------------------
 * THE LOG LINE (P10-Q3 A, P10-Q4 A)
 * ---------------------------------------------------------------------------
 * The action's own `log` name; the kind of thing `<id>_<table>` (finding 5);
 * the row's id; its project when the table has a `project` column; the
 * thing's name, the row's `shows` value (module.json `tables`), or #<id>
 * when the table shows none, so the log can name it after it is gone. Who
 * made it, and for whom, is ActivityLog's ("Pat, for Anna").
 *
 *   add      every field given (left empty: not recorded), as stored
 *   change   each changed column: from, to
 *   remove   nothing but the name
 *
 * Every value is cut at 250 characters; a `note` column is recorded only as
 * changed, never its text. A column whose name looks like a credential to
 * the log (ActivityLog::FORBIDDEN_KEY: "passage" does) cannot be a key
 * there, and its value must not reach the log: it is left out, and
 * `not_shown` counts the columns left out (a reading for Danny, P10-Q11).
 *
 * Machinery: holds the PDO, so it is never on Deps.
 */
final class ModuleSave
	{
	/** The most of one value a log line keeps. */
	public const CUT = 250;

	/** The last row save() added, or null (M2 Part 2 step 2a: `opens`). */
	private ?int $added = null;

	public function __construct(
		private readonly PDO $pdo,
		private readonly TenantContext $tenant,
		private readonly Transaction $transaction,
		private readonly ActivityLog $log,
	)
		{
		}

	/**
	 * M2 Part 7 step 7a (P7-Q5 A): the module's row for the account in
	 * `account_modules` (made when it is switched on), locked until the open
	 * transaction ends, so `once` saves of one module in one account are
	 * judged one after the other. Only module_cursors names that row by a
	 * foreign key, so only a new cursor for the module waits for it (the
	 * reaction job makes one when it first meets the module); moving a cursor
	 * does not. No deadlock: a page's step that takes this lock never touches
	 * the cursor (runNow runs after its commit), and a reaction's step takes
	 * the cursor first (claim) and this second, holding nothing on this row
	 * before. Only ever inside the save's step.
	 */
	private function lockModule(string $module): void
		{
		if (!$this->pdo->inTransaction())
			{
			throw new \LogicException('`once` is judged inside the save\'s step.');
			}

		$s = $this->pdo->prepare('SELECT module_id FROM account_modules WHERE account_id = :a AND module_id = :m FOR UPDATE');
		$s->execute(['a' => $this->tenant->accountId(), 'm' => $module]);

		if ($s->fetchColumn() === false)
			{
			throw new \LogicException('Module `' . $module . '` has no row in account_modules for this account to lock.');
			}
		}

	/**
	 * Writes one checked post. 'saved', 'same' or 'removed'.
	 *
	 * @param string               $module the module's id
	 * @param array<string,mixed>  $plan   the action's plan (SheetActions)
	 * @param array{name:string,scope:array{sql:string,params:list<mixed>},columns:array<string,string>,owned:bool} $target
	 *                                     the table as the host reads it (ModulePoints::target)
	 * @param ?string              $shows  module.json's `shows` column for the table, or null
	 * @param ?int                 $rowId  the page's row (change, set, remove); null for add
	 * @param array<string,mixed>  $values column => value, as ModuleActions::check() stored them, with the action's `with`
	 *                                     columns from ModuleActions::pageValues() (step 21f)
	 * @param int                  $reader the page's $reader (the person acted for)
	 * @param ?int                 $actor  the person typing (a binned row's deleted_by)
	 * @param ?VerbContext         $verbs  what the action's site words read (Part 12 step 22d); required when it says any
	 * @throws NotFound    the row is gone, or no longer one the reader may see
	 * @throws Forbidden   a `rows own` row that is no longer the reader's
	 * @throws VerbRefused the action's site words refuse this save; nothing was written
	 */
	public function save(string $module, array $plan, array $target, ?string $shows, ?int $rowId, array $values, int $reader,
		?int $actor, ?VerbContext $verbs = null): string
		{
		$verb        = (string) ($plan['kind'] ?? '');
		$table       = (string) ($plan['table'] ?? '');
		$line        = $plan['log'] ?? null;
		$this->added = null;

		if (!is_string($line) || $line === '')
			{
			throw new \LogicException('The action `' . ($plan['name'] ?? '') . '` names no log line (refused at upload since 19a).');
			}

		if (!in_array($verb, ['add', 'change', 'set', 'remove'], true))
			{
			throw new \LogicException('`' . $verb . '` is not a kind of action.');
			}

		$columns = $target['columns'];
		$project = self::projectColumn($columns);
		$kind    = $module . '_' . $table;
		// M2 Part 7 (P7-Q10 A): a table named by a `person` column is named in the log by number, never by a
		// person's number or name: the log is read by people the row's person may not be shown to.
		$shows   = is_string($shows) && isset($columns[$shows]) && $columns[$shows] !== 'person' ? $shows : null;

		// M2 Part 7 step 7b (P7-Q4 A): `for <person> from <beside>`'s person column, which ModulePages filled from the row beside.
		$fromFilled = ForPerson::from($plan) !== null ? ForPerson::column($plan) : null;

		foreach (array_keys($values) as $column)
			{
			if (!isset($plan['fields'][$column]) && !isset($plan['with'][$column]) && ($plan['beside']['column'] ?? null) !== $column
				&& $fromFilled !== $column)
				{
				// The words are pinned by m1-selftest AU; a `beside` column is let through above.
				throw new \LogicException('`' . $column . '` is neither a field nor a `with` column of the action `' . ($plan['name'] ?? '')
					. '`.');
				}
			}

		if (array_key_exists(SelfReported::COLUMN, $values))
			{
			throw new \LogicException('`' . SelfReported::COLUMN . '` is the site\'s mark; no form, `with` or reaction writes it.');
			}

		$says = $verb !== 'remove' && VerbRun::says($plan);

		if ($says && $verbs === null)
			{
			throw new \LogicException('The action `' . ($plan['name'] ?? '') . '` says the site\'s words, and the save was given nothing to judge'
				. ' them with.');
			}

		$rows   = new ModuleRows($this->pdo, $this->tenant, $target['name'], $columns, $target['scope']);
		$rowsOf = function (string $other) use ($rows, $table, $verbs): ModuleRows
			{
			if ($other === $table)
				{
				return $rows;
				}

			$t = $verbs?->targets[$other] ?? null;

			if (!is_array($t))
				{
				throw new \LogicException('The site\'s words read `' . $other . '`, which the page function did not work out.');
				}

			return new ModuleRows($this->pdo, $this->tenant, $t['name'], $t['columns'], $t['scope']);
			};

		return $this->transaction->run(function () use ($module, $rows, $rowsOf, $says, $verbs, $verb, $plan, $target, $columns, $project, $kind,
			$shows, $line, $rowId, $values, $reader, $actor): string
			{
			if ($verb === 'add')
				{
				$mark = $says && $verbs !== null ? VerbRun::judge($plan, $verbs, null, null, $rowsOf) : [];
				$data = $values + $mark;

				// M2 Part 2 step 2b: `for <person column>`, the person chosen owns the row.
				$forColumn = ForPerson::column($plan);
				$owner     = $reader;

				if ($forColumn !== null)
					{
					$owner = is_int($values[$forColumn] ?? null) ? (int) $values[$forColumn] : 0;

					if (!$target['owned'] || $owner < 1)
						{
						throw new \LogicException('`for ' . $forColumn . '` needs an owned table and a person chosen (refused at upload'
							. ' otherwise; the field is required).');
						}
					}

				if ($target['owned'])
					{
					if ($owner < 1)
						{
						throw new \LogicException('A row of an owned table needs a person to belong to.');
						}

					$data['person_id'] = $owner;
					}

				// M2 Part 7 step 7a (P7-Q5 A): `once`, with the module's row for the account locked.
				$once = Once::columns($plan);

				if ($once !== null)
					{
					$this->lockModule($module);
					$match = [];

					foreach ($once as $column)
						{
						$match[$column] = $data[$column] ?? null;
						}

					if ($rows->taken($match))
						{
						throw new OnceTaken((string) ($plan['table'] ?? ''), $once);
						}
					}

				// P10b-Q9 A: who added it, the person whose work it is (the person
				// acted for, as core records an item's creator); never changed.
				$data['added_by_id'] = $reader > 0 ? $reader : null;

				$id          = $rows->insert($data);
				$this->added = $id;
				$details     = self::added($values, $columns);

				if ($forColumn !== null)
					{
					$details[ForPerson::DETAIL] = $owner;
					}

				if ($mark !== [])
					{
					$details[SelfReported::DETAIL] = true;
					}

				$this->log->record($line, $kind, $id, self::projectOf($project, $values), $details, self::name($shows, $values, $id));

				return 'saved';
				}

			if ($rowId === null || $rowId < 1)
				{
				throw new \LogicException('A ' . $verb . ' acts on the page\'s row, and there is none.');
				}

			$want = array_keys($values);

			if ($project !== null)
				{
				$want[] = $project;
				}

			if ($shows !== null)
				{
				$want[] = $shows;
				}

			if (($plan['rows'] ?? null) === 'own')
				{
				$want[] = 'person_id';
				}

			if ($says && $verbs !== null)
				{
				array_push($want, ...VerbRun::lockColumns($plan, $verbs));
				}

			$row = $rows->lock($rowId, $want);

			if ($row === null)
				{
				throw new NotFound();
				}

			if (($plan['rows'] ?? null) === 'own' && (int) ($row['person_id'] ?? 0) !== $reader)
				{
				throw new Forbidden();
				}

			if ($verb === 'remove')
				{
				$where = $project !== null && $row[$project] !== null ? (int) $row[$project] : null;

				if ($where !== null)
					{
					$rows->bin($rowId, $actor);
					}
				else
					{
					$rows->delete($rowId);
					}

				$this->log->record($line, $kind, $rowId, $where, [], self::name($shows, $row, $rowId));

				return 'removed';
				}

			// Part 12 step 22d: the site's words, the last check, with the row locked.
			$mark = $says && $verbs !== null ? VerbRun::judge($plan, $verbs, $rowId, $row, $rowsOf) : [];

			$changed = [];
			$diff    = [];
			$hidden  = 0;

			foreach ($values as $column => $value)
				{
				$old = self::stored((string) ($columns[$column] ?? ''), $row[$column] ?? null);

				if ($old === $value)
					{
					continue;
					}

				$changed[$column] = $value;

				if (self::hidden($column))
					{
					$hidden++;
					continue;
					}

				$diff[$column] = ($columns[$column] ?? '') === 'note'
					? ['changed' => true]
					: ['from' => self::cut($old), 'to' => self::cut($value)];
				}

			if ($changed === [])
				{
				return 'same';
				}

			if ($hidden > 0)
				{
				$diff['not_shown'] = $hidden;
				}

			// The mark goes with a save that changes something; it is never taken back.
			if ($mark !== [])
				{
				if ((int) ($row[SelfReported::COLUMN] ?? 0) !== 1)
					{
					$changed += $mark;
					}

				$diff[SelfReported::DETAIL] = true;
				}

			$rows->update($rowId, $changed);

			$now = $changed + $row;
			$this->log->record($line, $kind, $rowId, self::projectOf($project, $now), $diff, self::name($shows, $now, $rowId));

			return 'saved';
			});
		}

	/**
	 * Who already holds a row of a module table where $match's columns hold
	 * its values (M2 Part 7 step 7a, P7-Q3 A, {part add_members}): every row
	 * of the account, in the bin or not, whoever's, as `once` reads them
	 * (ModuleRows::heldBy). person id => true while one of their rows is out of
	 * the bin.
	 *
	 * @param array{name:string, columns:array<string,string>, scope:array{sql:string,params:list<mixed>}, owned:bool} $target
	 * @param array<string,mixed> $match
	 * @return array<int,bool>
	 */
	public function heldBy(array $target, string $column, array $match): array
		{
		return (new ModuleRows($this->pdo, $this->tenant, $target['name'], $target['columns'], $target['scope']))->heldBy($column, $match);
		}

	/**
	 * Runs $work in one step (M2 Part 6 step 6c, P6-Q5 A): an import saves
	 * every question and choice through save(), whose own steps join this one,
	 * so all of them are written or none. A throw leaves nothing written.
	 *
	 * @template T
	 * @param callable(): T $work
	 * @return T
	 */
	public function together(callable $work): mixed
		{
		return $this->transaction->run($work);
		}

	/** The number of the row the last save() added, or null when it added none (M2 Part 2 step 2a). */
	public function addedId(): ?int
		{
		return $this->added;
		}

	/**
	 * A stored value as ModuleActions::check() gives one of its type, so the
	 * two can be compared: whole numbers as int, a number without padding.
	 */
	public static function stored(string $type, mixed $value): mixed
		{
		if ($value === null)
			{
			return null;
			}

		switch ($type)
			{
			case 'count':
			case 'flag':
			case 'project':
			case 'item':
			case 'person':
			case 'id':
				return (int) $value;

			case 'number':
				$text = (string) $value;

				if (preg_match('/\A(-?)([0-9]+)(?:\.([0-9]+))?\z/', $text, $m) !== 1)
					{
					return $text;
					}

				$whole = ltrim($m[2], '0');
				$part  = rtrim($m[3] ?? '', '0');
				$out   = ($whole === '' ? '0' : $whole) . ($part === '' ? '' : '.' . $part);

				return $m[1] === '-' && $out !== '0' ? '-' . $out : $out;

			default:
				return (string) $value;
			}
		}

	// ----------------------------------------------------------- internals

	/** The table's `project` column (at most one, P10-Q10 A), or null. */
	private static function projectColumn(array $columns): ?string
		{
		foreach ($columns as $name => $type)
			{
			if ($type === 'project')
				{
				return (string) $name;
				}
			}

		return null;
		}

	/** The row's project, or null. */
	private static function projectOf(?string $column, array $row): ?int
		{
		if ($column === null || !isset($row[$column]) || $row[$column] === null)
			{
			return null;
			}

		$id = (int) $row[$column];

		return $id > 0 ? $id : null;
		}

	/** The thing's name: its `shows` value, or #<id>. */
	private static function name(?string $shows, array $row, int $id): string
		{
		$value = $shows === null ? null : ($row[$shows] ?? null);

		return $value === null || (string) $value === '' ? '#' . $id : (string) $value;
		}

	/**
	 * An add's details: every field given, as stored.
	 *
	 * @param array<string,mixed>  $values
	 * @param array<string,string> $columns
	 * @return array<string,mixed>
	 */
	private static function added(array $values, array $columns): array
		{
		$out    = [];
		$hidden = 0;

		foreach ($values as $column => $value)
			{
			if ($value === null)
				{
				continue;
				}

			if (self::hidden((string) $column))
				{
				$hidden++;
				continue;
				}

			$out[$column] = ($columns[$column] ?? '') === 'note' ? ['changed' => true] : self::cut($value);
			}

		if ($hidden > 0)
			{
			$out['not_shown'] = $hidden;
			}

		return $out;
		}

	/** Whether the log refuses this column's name as a key (it looks like a credential). */
	private static function hidden(string $column): bool
		{
		return preg_match(ActivityLog::FORBIDDEN_KEY, $column) === 1;
		}

	/** A value for the log: text cut at 250 characters. */
	private static function cut(mixed $value): mixed
		{
		if (!is_string($value))
			{
			return $value;
			}

		return mb_strlen($value, 'UTF-8') > self::CUT ? mb_substr($value, 0, self::CUT, 'UTF-8') : $value;
		}
	}
