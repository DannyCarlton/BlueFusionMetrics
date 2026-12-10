<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

/**
 * The checks on what a module's form posted (M1 Part 9 step 18c; P9-Q1 to
 * Q11 and the "regardless" list in M1-P9-QUESTIONS-PROPOSED.md).
 *
 * ModulePages makes the checks about the page and the person, in order
 * (module on, project, page, permission, action placed on this page, the
 * action's `allow`, the page's row). This class makes the last one: every
 * field of the action, all at once, so every message shows together.
 *
 * ---------------------------------------------------------------------------
 * WHAT IS READ
 * ---------------------------------------------------------------------------
 * Only ModuleForms::inputNames() of the action: f_<column>, and t_<column>
 * for a `when`. Nothing else the browser sent reaches a value, so a column
 * not in the action's `fields` (the account a row belongs to, its owner)
 * can never be filled from a form. The values come through a closure the
 * page function hands in, which reads the request (Request::post: a list
 * where one value belongs is a 400, as on every core form).
 *
 * ---------------------------------------------------------------------------
 * EACH TYPE, AS THE SERVER CHECKS IT (the "regardless" list)
 * ---------------------------------------------------------------------------
 *   text N    one line, no control characters, trimmed; at most N
 *             characters (or the rule's most), at least the rule's least
 *   note      line breaks kept (\r\n read as \n), no other control
 *             character but tab, trimmed; at most 20,000 characters or the
 *             rule's most
 *   count     a whole number, 0 to 4,294,967,295; `between`
 *   number    up to 8 digits, a point and up to 4 more, either sign;
 *             `between`
 *   flag      '1' ticked, nothing or '' not; stored as 1 or 0
 *   day       YYYY-MM-DD, a real date
 *   when      a day and a time (HH:MM, or HH:MM:SS) in the reader's zone,
 *             both or neither; stored in UTC as Y-m-d H:i:s
 *   choices   exactly one of the choices
 *   project   one of ModuleForms::options('project'), the same list drawn
 *   item      one of options('item', the page's project)
 *   person    one of options('person', the page's project)
 *   one_of    a row of the named table the reader may see (the $listed
 *             closure: ModulePoints::row, through the host's own scope;
 *             of an `owned` table, OwnerRule's rows only, Part 10 step
 *             19c). Not cut at 500: P9-Q7 A, saving checks the full rule.
 *             `matching` is checked after, by matching() (step 21f)
 *
 * Characters are counted as characters (UTF-8), not bytes. Text that is
 * not UTF-8 is refused. A field left empty and not `required` stores
 * nothing (NULL), except a flag (0).
 *
 * ---------------------------------------------------------------------------
 * VALUES FROM THE PAGE, AND `matching` (M1 Part 11 step 21f; P9-Q4 A, Q8 A)
 * ---------------------------------------------------------------------------
 *   with      `with <column> = $at.id | $project.id | $reader.id` fills a
 *             column that is not on the form from the page it was posted
 *             to: pageValues(). The page function hands in its own values
 *             (the row its address names, once seen; its project; the
 *             reader), never anything posted, so no form can change them
 *   matching  `one_of <table> matching <column>`: the chosen row's <column>
 *             equals the value this row has for it: matching(). That value
 *             is the page's (`with`) or, on a change or set form that does
 *             not write the column, the row's own (matchValue()). The upload
 *             check refuses a matching column the form itself fills, and an
 *             add that fills it from nowhere
 *
 *   beside    `beside <column>` (M1 Part 15 step 25d; engine 1.5.0; P15-Q3
 *             A): a form placed beside a {data} row fills <column> with that
 *             row's id: besideValues(). ModulePages takes the id the form
 *             carried only once the row is one the reader may see and the
 *             page, drawn again, places that action's form beside that same
 *             row (ModulePoints::form), so no post can choose another row.
 *             A `matching` list may be narrowed by it, as by a `with`
 *
 * ---------------------------------------------------------------------------
 * THE SITE'S WORDS (M1 Part 12 step 22d)
 * ---------------------------------------------------------------------------
 *   at_least, all_steps_seen and self_reported come after every check here
 *   and are judged by Verbs\VerbRun inside ModuleSave's step: at_least and
 *   all_steps_seen must read the row as it is once locked, so two posts at
 *   once cannot both pass on what each saw before the other wrote. A
 *   refusal (Verbs\VerbRefused) is drawn like these messages, above the
 *   form, with nothing saved
 *
 * ---------------------------------------------------------------------------
 * MESSAGES
 * ---------------------------------------------------------------------------
 * Each names the field by its label from module.json and says the rule in
 * plain words: "Your answer: pick one of the listed choices."
 *
 * Nothing here touches the database or writes anything: Part 10 saves;
 * the closures handed in read.
 */
final class ModuleActions
	{
	/** The most a count holds (INT UNSIGNED). */
	private const COUNT_MAX = 4294967295;

	/** The most either side of 0 a number holds (DECIMAL(12,4)). */
	private const NUMBER_MAX = 99999999.9999;

	public function __construct(
		private readonly ModuleForms $forms,
	)
		{
		}

	/**
	 * Every field of $action, checked.
	 *
	 *   values  column => what Part 10 stores (null for nothing)
	 *   shown   input name => what was posted, for the form drawn again
	 *   errors  column => message, for every field that broke its rule
	 *
	 * @param array<string,mixed> $action one action of the plan
	 * @param array<string,mixed> $words  module.json's `tables`
	 * @param \Closure(string):?string $input  one posted value by input name, null when not sent
	 * @param \Closure(string,int):bool $listed whether a row of this module's table is one the reader may see
	 * @param (\Closure(int):bool)|null $mayActIn on a project page, whether the reader holds the action's `allow` in a
	 *        project a `project` field names (E2 security review 6c, R-U4): a listed project the reader may only see is refused
	 * @return array{values:array<string,mixed>,shown:array<string,string>,errors:array<string,string>}
	 * @throws \LogicException for a plan of the wrong shape (the upload check's rules)
	 */
	public function check(array $action, array $words, string $kind, ?int $project, string $zone, \Closure $input, \Closure $listed,
		?\Closure $mayActIn = null): array
		{
		$table  = (string) ($action['table'] ?? '');
		$values = [];
		$shown  = [];
		$errors = [];

		foreach (ModuleForms::inputNames($action) as $column => $names)
			{
			$field = $action['fields'][$column] ?? null;

			if (!is_array($field))
				{
				throw new \LogicException('The action `' . ($action['name'] ?? '') . '` has a field that is not a column.');
				}

			$label = $words[$table]['fields'][$column]['label'] ?? null;

			if (!is_string($label) || $label === '')
				{
				throw new \LogicException('module.json gives no label for `' . $table . '.' . $column . '`.');
				}

			$raw = [];

			foreach ($names as $name)
				{
				$got          = $input($name);
				$raw[]        = $got ?? '';
				$shown[$name] = $got ?? '';
				}

			$result = $this->one($column, $field, $label, $raw, $kind, $project, $zone, $listed, $mayActIn);

			if (is_string($result['error']))
				{
				$errors[$column] = $result['error'];
				continue;
				}

			$values[$column] = $result['value'];
			}

		return ['values' => $values, 'shown' => $shown, 'errors' => $errors];
		}

	/**
	 * A reaction's fields, from its event (M1 Part 11 step 21d): what the page
	 * check above does for a form, for values no person typed. Every column of
	 * the action's `fields` is filled by the reaction's `with` (the upload
	 * check and the engine make sure of that and of each value's type), so
	 * what is left to check is the event itself:
	 *
	 *   empty     a value the event does not carry this time (a module line
	 *             about a row with no project): nothing stored, or refused
	 *             when the field is `required`
	 *   a number  a whole number above 0 (anything else is the site's fault:
	 *             the log's columns are numbers)
	 *   row       an `id` column's `one_of` table: the row the event's line
	 *             is about must be a row of that table ($rowTable) and still
	 *             there, not in the bin ($exists)
	 *
	 * A person, project or item the event names is the log's own record of
	 * something that happened on this account; one removed since is refused by
	 * the database's own keys when the row is saved (the job counts that as a
	 * refusal too), and the permission check has already asked about the
	 * person in the project. The messages name the field by its label, as the
	 * page check's do.
	 *
	 * A COLUMN OF THE LINE'S ROW (engine 1.8.0, M2 Part 4 step 4c, 4c-Q1 A):
	 * a `with` value `row.<column>` (`$event.row.<column>`) fills the field
	 * from that column of the row the event's line is about, read once through
	 * $rowOf (the account's own row, out of the bin; null when it is not). The
	 * engine has checked that the column is of the field's type; this site
	 * reads only id, person, project and item columns (the upload check
	 * refuses any other). An empty value is nothing stored, or refused when
	 * the field is `required`; an `id` value must be a row of the field's
	 * `one_of` table that is still there ($exists), as `row` must.
	 *
	 * @param array<string,mixed>   $action one action of the plan (an `add`)
	 * @param array<string,mixed>   $words  module.json's `tables`
	 * @param array<string,string>  $with   column => the event's value that fills it (SheetActions::reactions)
	 * @param array<string,?int>    $event  person, project, item, row: what the event carries
	 * @param ?string               $rowTable the module table the event's line is about (its own lines), else null
	 * @param \Closure(string,int):bool $exists whether a row of this module's table is there and not in the bin
	 * @param (\Closure(string,int):?array<string,mixed>)|null $rowOf the event's row, by table and id, in the
	 *                              account and out of the bin, or null; needed only for `row.<column>`
	 * @return array{values:array<string,mixed>,errors:array<string,string>}
	 * @throws \LogicException for a plan or a reaction of the wrong shape (the upload check's rules)
	 */
	public static function eventValues(array $action, array $words, array $with, array $event, ?string $rowTable, \Closure $exists,
		?\Closure $rowOf = null): array
		{
		$table  = (string) ($action['table'] ?? '');
		$values = [];
		$errors = [];
		$row    = false;   // the event's row, read once when a `row.<column>` needs it

		if (($action['kind'] ?? '') !== 'add')
			{
			throw new \LogicException('A reaction runs only an `add` action, and `' . ($action['name'] ?? '') . '` is not one.');
			}

		foreach ((array) ($action['fields'] ?? []) as $column => $field)
			{
			$source = $with[$column] ?? null;
			$sub    = is_string($source) && str_starts_with($source, 'row.') ? substr($source, 4) : null;

			if (!is_string($source) || ($sub === null && !array_key_exists($source, $event))
				|| ($sub !== null && preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $sub) !== 1))
				{
				throw new \LogicException('The reaction leaves `' . $column . '` of `' . ($action['name'] ?? '') . '` without an event value.');
				}

			$label = $words[$table]['fields'][$column]['label'] ?? null;

			if (!is_string($label) || $label === '')
				{
				throw new \LogicException('module.json gives no label for `' . $table . '.' . $column . '`.');
				}

			$type  = (string) ($field['type'] ?? '');
			$rules = (array) ($field['rules'] ?? []);

			if ($sub !== null)
				{
				if (!in_array($type, ['id', 'project', 'item', 'person'], true))
					{
					throw new \LogicException('`' . $column . '` is of the type `' . $type . '`, and this site reads only an id, person,'
						. ' project or item column of the event\'s row.');
					}

				if (!isset($event['row']) || !is_int($event['row']) || $event['row'] < 1 || $rowTable === null)
					{
					$errors[$column] = $label . ': the event is about no row of this module this time.';
					continue;
					}

				if ($rowOf === null)
					{
					throw new \LogicException('The reaction fills `' . $column . '` from `$event.row.' . $sub . '`, and nothing reads the row.');
					}

				if ($row === false)
					{
					$row = $rowOf($rowTable, $event['row']);
					}

				if (!is_array($row))
					{
					$errors[$column] = $label . ': the row the event is about is gone, or in the bin.';
					continue;
					}

				if (!array_key_exists($sub, $row))
					{
					throw new \LogicException('`' . $rowTable . '` has no column `' . $sub . '`.');
					}

				$raw = $row[$sub];

				if ($raw === null || $raw === '')
					{
					if (!empty($rules['required']))
						{
						$errors[$column] = $label . ': the row the event is about has no ' . $sub . ', and it is required.';
						continue;
						}

					$values[$column] = null;
					continue;
					}

				if (!(is_int($raw) || (is_string($raw) && ctype_digit($raw))) || (int) $raw < 1)
					{
					throw new \LogicException('`' . $rowTable . '.' . $sub . '` does not hold a number above 0.');
					}

				$id = (int) $raw;

				if ($type === 'id')
					{
					$target = $rules['one_of'] ?? null;

					if (!is_string($target) || $target === '')
						{
						throw new \LogicException('`' . $column . '` is an id column with no `one_of`.');
						}

					if ($exists($target, $id) !== true)
						{
						$errors[$column] = $label . ': the ' . $sub . ' the row names is gone, or in the bin.';
						continue;
						}
					}

				$values[$column] = $id;
				continue;
				}

			$id = $event[$source];

			if ($id === null)
				{
				if (!empty($rules['required']))
					{
					$errors[$column] = $label . ': the event carries no ' . ($source === 'row' ? 'row' : $source) . ' this time, and it is'
						. ' required.';
					continue;
					}

				$values[$column] = null;
				continue;
				}

			if (!is_int($id) || $id < 1)
				{
				throw new \LogicException('The event\'s `' . $source . '` is not a number above 0.');
				}

			if ($type === 'id')
				{
				$target = $rules['one_of'] ?? null;

				if (!is_string($target) || $target === '')
					{
					throw new \LogicException('`' . $column . '` is an id column with no `one_of`.');
					}

				if ($source !== 'row' || $rowTable !== $target)
					{
					$errors[$column] = $label . ': the row the event is about is not one of `' . $target . '`.';
					continue;
					}

				if ($exists($target, $id) !== true)
					{
					$errors[$column] = $label . ': the row the event is about is gone, or in the bin.';
					continue;
					}
				}
			elseif (!in_array($type, ['project', 'item', 'person'], true) || $type !== $source)
				{
				throw new \LogicException('`' . $column . '` is of the type `' . $type . '`, which `$event.' . $source . '` does not fill.');
				}

			$values[$column] = $id;
			}

		foreach (array_keys($with) as $column)
			{
			if (!isset($action['fields'][$column]))
				{
				throw new \LogicException('The reaction fills `' . $column . '`, which is not a field of `' . ($action['name'] ?? '') . '`.');
				}
			}

		return ['values' => $values, 'errors' => $errors];
		}

	/**
	 * An action's `with` columns, filled from the page (step 21f, P9-Q4 A):
	 * column => the page's value. $page holds the page's own values, by the
	 * name a sheet writes ('$at.id' the row its address names, '$project.id'
	 * its project, '$reader.id' the person acted for), each null when the page
	 * has none. [] for an action with no `with`.
	 *
	 * @param array<string,mixed> $action one action of the plan
	 * @param array<string,?int>  $page
	 * @return array<string,int>
	 * @throws \LogicException a value the page does not have, or a `with` column also in `fields`: the upload check and the engine
	 *                         rule both out, so either is the site's fault
	 */
	public static function pageValues(array $action, array $page): array
		{
		$out = [];

		foreach ((array) ($action['with'] ?? []) as $column => $path)
			{
			$column = (string) $column;
			$path   = (string) $path;

			if (isset($action['fields'][$column]))
				{
				throw new \LogicException('The action `' . ($action['name'] ?? '') . '` has `' . $column . '` both in `fields` and in `with`.');
				}

			$value = $page[$path] ?? null;

			if (!array_key_exists($path, $page) || !is_int($value) || $value < 1)
				{
				throw new \LogicException('The action `' . ($action['name'] ?? '') . '` fills `' . $column . '` from ' . $path
					. ', and this page has no such value (the upload check places such a form only where it has one).');
				}

			$out[$column] = $value;
			}

		return $out;
		}

	/**
	 * An action's `beside` column, filled with the id of the {data} row its
	 * form sits beside (Part 15 step 25d): [column => id], or [] for an action
	 * with no `beside`. The id has been held to the page by the caller (see the
	 * header); here it must only be there.
	 *
	 * @param array<string,mixed> $action one action of the plan
	 * @return array<string,int>
	 * @throws \LogicException an action with `beside` and no row, or a `beside` column also in `fields` or a `with` (both refused
	 *                         by the engine), so either is the site's fault
	 */
	public static function besideValues(array $action, ?int $rowId): array
		{
		$beside = $action['beside'] ?? null;

		if ($beside === null)
			{
			return [];
			}

		$column = (string) ($beside['column'] ?? '');

		if ($column === '' || isset($action['fields'][$column]) || isset($action['with'][$column]))
			{
			throw new \LogicException('The action `' . ($action['name'] ?? '') . '` says `beside` with no column, or one it also fills'
				. ' another way.');
			}

		if ($rowId === null || $rowId < 1)
			{
			throw new \LogicException('The action `' . ($action['name'] ?? '') . '` fills `' . $column . '` from the row its form sits'
				. ' beside, and no row was given.');
			}

		return [$column => $rowId];
		}

	/**
	 * The value this row has for a `matching` column (step 21f): from the
	 * page when the action fills it with `with` ($values holds those), or the
	 * row its form sits beside for its `beside` column (Part 15 step 25d), else,
	 * on a change or set form, the row's own ($row, as stored). Null when the
	 * row has none (a change of a row whose column is empty): nothing matches.
	 *
	 * @param array<string,mixed> $action one action of the plan
	 * @param array<string,mixed> $values column => value: at least the action's `with` values
	 * @param array<string,mixed> $row    the page's row as stored, [] when there is none
	 * @throws \LogicException a column the form itself fills, or an add that fills it from nowhere (refused at upload)
	 */
	public static function matchValue(array $action, string $match, array $values, array $row): mixed
		{
		if (isset($action['fields'][$match]))
			{
			throw new \LogicException('The action `' . ($action['name'] ?? '') . '` narrows a list by `' . $match . '`, which its own form'
				. ' fills (refused at upload).');
			}

		if (isset($action['with'][$match]) || ($action['beside']['column'] ?? null) === $match)
			{
			return $values[$match] ?? null;
			}

		if (($action['kind'] ?? '') === 'add')
			{
			throw new \LogicException('The action `' . ($action['name'] ?? '') . '` adds a row and narrows a list by `' . $match
				. '`, which it fills from nowhere (refused at upload).');
			}

		$value = $row[$match] ?? null;

		return $value === '' ? null : $value;
		}

	/**
	 * `one_of <table> matching <column>` on a post (step 21f, P9-Q8 A): for
	 * each such field the person filled, whether the chosen row's <column>
	 * equals this row's (matchValue()). column => message, for every field
	 * whose choice belongs with another row; the same words as a choice not
	 * on the list, since such a choice is not on it. A field check() has
	 * already refused, or left empty, is not looked at again.
	 *
	 * $matches asks the database, with the same condition as the drawn list
	 * (ModulePoints::row with a match), so the list and the check compare in
	 * the same way (a text column's collation included).
	 *
	 * @param array<string,mixed>  $action one action of the plan
	 * @param array<string,mixed>  $words  module.json's `tables`
	 * @param array<string,mixed>  $values column => value to store: check()'s values and pageValues()
	 * @param array<string,mixed>  $row    the page's row as stored (its matching columns), [] when there is none
	 * @param array<string,string> $errors check()'s messages
	 * @param \Closure(string,int,string,mixed):bool $matches whether row $id of $table, one the reader may see, has $column equal to the value
	 * @return array<string,string>
	 */
	public static function matching(array $action, array $words, array $values, array $row, array $errors, \Closure $matches): array
		{
		$table = (string) ($action['table'] ?? '');
		$out   = [];

		foreach ((array) ($action['fields'] ?? []) as $column => $field)
			{
			$column = (string) $column;
			$rules  = (array) ($field['rules'] ?? []);
			$match  = $rules['matching'] ?? null;

			if (!is_string($match) || $match === '' || isset($errors[$column]) || ($values[$column] ?? null) === null)
				{
				continue;
				}

			$target = $rules['one_of'] ?? null;
			$label  = $words[$table]['fields'][$column]['label'] ?? null;

			if (!is_string($target) || $target === '' || !is_string($label) || $label === '')
				{
				throw new \LogicException('`' . $table . '.' . $column . '` says `matching` with no `one_of` or no label.');
				}

			$mine = self::matchValue($action, $match, $values, $row);

			if ($mine === null || $matches($target, (int) $values[$column], $match, $mine) !== true)
				{
				$out[$column] = $label . ': pick one of the listed choices.';
				}
			}

		return $out;
		}

	// ----------------------------------------------------------- internals

	/**
	 * One field: its stored value, or why not.
	 *
	 * @param array<string,mixed> $field type, length, rules
	 * @param list<string>        $raw   what was posted under its input names
	 * @return array{value:mixed,error:?string}
	 */
	private function one(string $column, array $field, string $label, array $raw, string $kind, ?int $project, string $zone,
		\Closure $listed, ?\Closure $mayActIn = null): array
		{
		$type     = (string) ($field['type'] ?? '');
		$rules    = (array) ($field['rules'] ?? []);
		$required = !empty($rules['required']);
		$say      = static fn (string $text): array => ['value' => null, 'error' => $label . ': ' . $text];
		$ok       = static fn (mixed $value): array => ['value' => $value, 'error' => null];

		foreach ($raw as $text)
			{
			if (!mb_check_encoding($text, 'UTF-8'))
				{
				return $say('this could not be read as text. Type it again.');
				}
			}

		// A `when` with no `choices` is the only field with two inputs.
		if (count($raw) === 2)
			{
			return $this->when($raw[0], $raw[1], $required, $zone, $say, $ok);
			}

		$text = $raw[0];

		if (isset($rules['choices']))
			{
			if ($text === '')
				{
				return $required ? $say('pick one of the listed choices.') : $ok(null);
				}

			foreach ((array) $rules['choices'] as $choice)
				{
				if ((string) $choice === $text)
					{
					return $ok($text);
					}
				}

			return $say('pick one of the listed choices.');
			}

		if ($type === 'flag')
			{
			if ($text !== '' && $text !== '1')
				{
				return $say('tick the box or leave it empty.');
				}

			if ($required && $text !== '1')
				{
				return $say('tick this box.');
				}

			return $ok($text === '1' ? 1 : 0);
			}

		$text = trim($type === 'note' ? str_replace(["\r\n", "\r"], "\n", $text) : $text);

		if ($text === '')
			{
			if (!$required)
				{
				return $ok(null);
				}

			return in_array($type, ['project', 'item', 'person', 'id'], true) ? $say('choose one.') : $say('fill this in.');
			}

		switch ($type)
			{
			case 'text':
				if (preg_match('/[\p{Cc}\x{2028}\x{2029}]/u', $text) === 1)
					{
					return $say('one line, with no line breaks or control characters.');
					}

				return $this->length($text, $rules, (int) ($field['length'] ?? 0), $say, $ok);

			case 'note':
				if (preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $text) === 1)
					{
					return $say('no control characters other than line breaks and tabs.');
					}

				return $this->length($text, $rules, ModuleForms::NOTE_MAX, $say, $ok);

			case 'count':
				if (preg_match('/\A[0-9]{1,10}\z/', $text) !== 1 || (int) $text > self::COUNT_MAX)
					{
					return $say('a whole number from 0 to ' . number_format(self::COUNT_MAX) . '.');
					}

				$n = (int) $text;

				if (isset($rules['between']) && ($n < (int) $rules['between'][0] || $n > (int) $rules['between'][1]))
					{
					return $say('a whole number from ' . number_format((int) $rules['between'][0]) . ' to '
						. number_format((int) $rules['between'][1]) . '.');
					}

				return $ok($n);

			case 'number':
				if (preg_match('/\A(-?)([0-9]{1,8})(?:\.([0-9]{1,4}))?\z/', $text, $m) !== 1)
					{
					return $say('a number with at most 8 digits before the point and 4 after it.');
					}

				$whole = ltrim($m[2], '0');
				$part  = rtrim($m[3] ?? '', '0');
				$value = ($whole === '' ? '0' : $whole) . ($part === '' ? '' : '.' . $part);
				$value = $m[1] === '-' && $value !== '0' ? '-' . $value : $value;
				$n     = (float) $value;

				if (abs($n) > self::NUMBER_MAX)
					{
					return $say('a number from -99,999,999.9999 to 99,999,999.9999.');
					}

				if (isset($rules['between']) && ($n < (float) $rules['between'][0] || $n > (float) $rules['between'][1]))
					{
					return $say('a number from ' . $rules['between'][0] . ' to ' . $rules['between'][1] . '.');
					}

				return $ok($value);

			case 'day':
				$day = \DateTimeImmutable::createFromFormat('!Y-m-d', $text, new \DateTimeZone('UTC'));

				if ($day === false || $day->format('Y-m-d') !== $text)
					{
					return $say('a date, such as 2026-11-02.');
					}

				return $ok($text);

			case 'project':
			case 'item':
			case 'person':
				if (preg_match('/\A[1-9][0-9]{0,17}\z/', $text) !== 1)
					{
					return $say('pick one of the listed ' . self::plural($type) . '.');
					}

				if ($type !== 'project' && ($kind !== 'project' || $project === null))
					{
					throw new \LogicException('`' . $column . '` is ' . ($type === 'item' ? 'an item' : 'a person')
						. ', and those are taken only on a project page.');
					}

				$id = (int) $text;

				foreach ($this->forms->options($type, $type === 'project' ? null : $project) as $option)
					{
					if ((int) ($option['id'] ?? 0) === $id)
						{
						if ($type === 'project' && $mayActIn !== null && !$mayActIn($id))
							{
							return $say('you cannot do this in that one. Pick another.');
							}

						return $ok($id);
						}
					}

				return $say('pick one of the listed ' . self::plural($type) . '.');

			case 'id':
				$target = $rules['one_of'] ?? null;

				if (!is_string($target) || $target === '')
					{
					throw new \LogicException('`' . $column . '` is an id column with no `one_of`: a person can fill it only from a list.');
					}

				if (preg_match('/\A[1-9][0-9]{0,17}\z/', $text) !== 1 || $listed($target, (int) $text) !== true)
					{
					return $say('pick one of the listed choices.');
					}

				return $ok((int) $text);

			default:
				throw new \LogicException('`' . $column . '` is of the type `' . $type . '`, which no form fills.');
			}
		}

	/**
	 * `length` and the column's own most, in characters.
	 *
	 * @param array<string,mixed> $rules
	 * @return array{value:mixed,error:?string}
	 */
	private function length(string $text, array $rules, int $size, \Closure $say, \Closure $ok): array
		{
		$count = mb_strlen($text, 'UTF-8');
		$most  = $size > 0 ? $size : PHP_INT_MAX;
		$least = 0;

		if (isset($rules['length']))
			{
			$least = (int) $rules['length'][0];
			$most  = min($most, (int) $rules['length'][1]);
			}

		if ($count > $most)
			{
			return $say('at most ' . number_format($most) . ' characters (this is ' . number_format($count) . ').');
			}

		if ($count < $least)
			{
			return $say('at least ' . number_format($least) . ' characters (this is ' . number_format($count) . ').');
			}

		return $ok($text);
		}

	/**
	 * A `when`: the reader's day and time, both or neither, to UTC.
	 *
	 * @return array{value:mixed,error:?string}
	 */
	private function when(string $day, string $time, bool $required, string $zone, \Closure $say, \Closure $ok): array
		{
		$day  = trim($day);
		$time = trim($time);

		if ($day === '' && $time === '')
			{
			return $required ? $say('give a date and a time.') : $ok(null);
			}

		if ($day === '' || $time === '')
			{
			return $say('give both the date and the time.');
			}

		if (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $day) !== 1 || preg_match('/\A([01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?\z/', $time) !== 1)
			{
			return $say('a date and a time, such as 2026-11-02 and 09:30.');
			}

		$tz     = new \DateTimeZone($zone);
		$format = strlen($time) === 5 ? '!Y-m-d H:i' : '!Y-m-d H:i:s';
		$local  = \DateTimeImmutable::createFromFormat($format, $day . ' ' . $time, $tz);

		if ($local === false || $local->format('Y-m-d') !== $day)
			{
			return $say('a date and a time, such as 2026-11-02 and 09:30.');
			}

		return $ok($local->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
		}

	/** "projects", "items", "people". */
	private static function plural(string $type): string
		{
		return $type === 'person' ? 'people' : $type . 's';
		}
	}
