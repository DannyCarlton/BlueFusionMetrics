<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Auth\CsrfMiddleware;

/**
 * What `{part form <action>}` draws on a module's own page (M1 Part 9 step
 * 18b; P9-Q1 to Q11 and the "regardless" list in
 * M1-P9-QUESTIONS-PROPOSED.md).
 *
 * One action's form, from its plan (SheetActions::plan(), saved by
 * ModuleRegistry::actions()) and module.json's `tables` (labels, help, the
 * column a list shows). ModulePoints calls draw() while the engine draws the
 * page; the engine prints what comes back exactly as given, so EVERY VALUE
 * PRINTED HERE IS ESCAPED HERE (cbs-site-contract.md 3.7).
 *
 * ---------------------------------------------------------------------------
 * THE FORM
 * ---------------------------------------------------------------------------
 *   <form method="post" action="<the page's own address>">  P9-Q1 A
 *     _csrf          the reader's request secret (core's, CsrfMiddleware)
 *     _action        the action's name
 *     _occurrence    which placement of this part on the page, from 1
 *     _beside        for an action that says `beside <column>` (Part 15 step
 *                    25d, P15-Q3 A): the id of the {data} row the form sits
 *                    beside, which the save puts in <column> once the page,
 *                    drawn again, places the form beside that row
 *     f_<column>     one per field; a `when` also sends t_<column> (the time)
 *
 * The f_ and t_ prefixes keep a module's column names (lower-case letters,
 * digits and _) apart from the site's own fields, which start with _, and
 * from each other: no column name can make another's input name.
 *
 * Ids carry the module, the action and the occurrence
 * (m-osh-add_note-2-title), so two forms on one page never share one. Only
 * `-` separates the parts and a column name never holds one, so no column
 * can make another's id (`a_time` is m-...-a_time, `a`'s time box
 * m-...-a-time; a help line is -help, a message -error).
 *
 * Markup uses the classes core's own forms use (form, field, hint,
 * field-error, form-error, choice, form-actions, btn-*), so every theme that
 * styles core's forms styles these. A theme cannot change this markup: a
 * part is the site's (the sheet chooses where, never what).
 *
 * ---------------------------------------------------------------------------
 * CONTROLS BY TYPE (the "regardless" list)
 * ---------------------------------------------------------------------------
 *   text N     one-line box, at most N characters (or the rule's most)
 *   note       several lines, at most 20,000 characters (core's limit for
 *              notes and comments) or the rule's most when lower
 *   count      a whole number, 0 to 4,294,967,295 (INT UNSIGNED)
 *   number     up to 4 decimal places, within DECIMAL(12,4)
 *   flag       a tick box, value 1 (unticked sends nothing: stored as 0)
 *   day        a date box
 *   when       a date box and a time box, in the reader's time zone
 *   project    the projects the reader may see, open ones only
 *   item       the items of the page's project the reader may see
 *   person     whom core offers for assigning an item in that project
 *   choices    radio buttons, whatever the column's type
 *   one_of     a list of the named table's rows, by its `shows` column
 *
 * ONE PRESS (M1 Part 15 step 25f, P15-Q11 A): a form whose action writes
 * exactly one field from the form, and that field a `choices` column or a
 * `flag`, has no Save button. It is drawn as one submit button per choice,
 * each sending its own value as f_<column> ("Knew it", "Didn't know"), in a
 * fieldset whose legend is the field's label; a flag is one button with its
 * label, sending 1. On a change or set form the buttons say which is the
 * row's value now (aria-pressed): a choice's button is pressed when the row
 * holds it, and a flag's button turns the flag off when it is on (it sends
 * nothing then, which is 0). `with` and `beside` columns come from the page,
 * not the form, so they do not count. With no script each button sends the
 * form as any submit button does; with behaviors.js's `post`, in the
 * background. answer() draws it.
 *
 * ONE PRESS FOR A ROW (M1 Part 16 step 26a, P16-Q1 A): a form whose action
 * writes exactly one field from the form, and that field a `one_of` list of
 * at most PICK_MAX rows as this reader sees it (narrowed by `matching` as
 * the drop-down would be), has no Save button either: one submit button per
 * row, labeled by the table's `shows` column, each sending the row's id as
 * f_<column>, in the list's own order, in a fieldset whose legend is the
 * field's label. A change or set form marks the row's value now
 * (aria-pressed). An empty list or more than PICK_MAX rows: the drop-down
 * and Save, as before. This is how a quiz question's choices are drawn, and
 * what `check` hashes, marks and shuffles (behaviors.js). pick() draws it.
 *
 * `required`, `length` and `between` become the box's own limits, for the
 * browser only: the server checks them again on a post (step 18c), where
 * they count.
 *
 * ---------------------------------------------------------------------------
 * LISTS (P9-Q3, Q6, Q7 A)
 * ---------------------------------------------------------------------------
 * At most 500 options in one list. Past that the field says "Too many to
 * list here.", draws no control, and draw() returns a fault naming the
 * field, which ModulePoints counts on the module's row. `item` and `person`
 * are drawn only on a project page (refused at upload on a site page; here
 * a site wiring fault). A `one_of` list is every row the reader may see
 * (SheetHostBfm::scope()); with `matching` (Part 11 step 21f, P9-Q8 A)
 * only those whose column equals this row's: the $rows closure is then
 * asked with the column as a fourth argument and knows this row's value
 * (ModulePoints), and a post is held to the same rows (ModuleActions).
 * A column filled with `with` is not a field, so it never appears here.
 *
 * ---------------------------------------------------------------------------
 * WHAT A POST BRINGS BACK (step 18c)
 * ---------------------------------------------------------------------------
 * draw() takes the values to show (by input name, as the browser sent
 * them) and the messages (by column, plus one for the whole form). Step 18c
 * hands them in for the form that was posted, and a change or set form's
 * current values (current(): a `when` in the reader's zone). Nothing here
 * reads the request.
 *
 * options() is the one list of projects, items or people, for drawing and
 * for checking a post (ModuleActions), so the two can never disagree.
 * confirm() is the remove confirm page's markup (P9-Q10 A): the row's shown
 * column, where the row goes (P10-Q6 A, step 19d), a red Remove button
 * posting the same action with _confirm=1, and Cancel back to the page.
 *
 * Nothing here touches the database: the lists come from the closures the
 * site hands in, each already held to what the reader may see.
 */
final class ModuleForms
	{
	/** The most options one list draws (P9-Q7 A). */
	public const LIST_MAX = 500;

	/** The most rows a one-field `one_of` form draws as buttons (P16-Q1 A). */
	public const PICK_MAX = 10;

	/** The most characters a note box takes (core's limit for notes and comments). */
	public const NOTE_MAX = 20000;

	/** INT UNSIGNED's most. */
	public const COUNT_MAX = '4294967295';

	/** DECIMAL(12,4)'s most, either side of 0. */
	public const NUMBER_MAX = '99999999.9999';

	/** Input names: f_<column>, and t_<column> for a `when`'s time. */
	public const FIELD_PREFIX = 'f_';
	public const TIME_PREFIX  = 't_';

	/** The hidden fields that say which form was posted. */
	public const ACTION_FIELD     = '_action';
	public const OCCURRENCE_FIELD = '_occurrence';

	/** The row a `beside` form sits beside (Part 15 step 25d). */
	public const BESIDE_FIELD = '_beside';

	/** Sent only by the remove confirm page's button (P9-Q10 A). */
	public const CONFIRM_FIELD = '_confirm';

	/** Which site part's own button was pressed (M2 Part 7 step 7a: {part add_members}); never sent with _action. */
	public const PART_FIELD = '_part';

	/**
	 * A site part's one-button form (M2 Part 7 step 7a, P7-Q3 A: {part
	 * add_members}): posted to the page's own address with the form secret and
	 * PART_FIELD naming the part, nothing else. $button is the module's own
	 * words (module.json), escaped here.
	 */
	public function partForm(string $url, string $part, string $button): string
		{
		if (preg_match(self::NAME, $part) !== 1)
			{
			throw new \LogicException('`' . $part . '` is not a part name.'); // word: for developers
			}

		return '<form method="post" action="' . self::e($url) . '" class="module-form module-part-form">'
			. '<input type="hidden" name="' . CsrfMiddleware::FIELD . '" value="' . self::e(($this->secret)()) . '">'
			. '<input type="hidden" name="' . self::PART_FIELD . '" value="' . $part . '">'
			. '<button type="submit" class="btn btn-primary">' . self::e($button) . '</button></form>';
		}

	/** What each kind of action's button says. */
	public const BUTTONS = ['add' => 'Add', 'change' => 'Save changes', 'set' => 'Save', 'remove' => 'Remove'];

	/** A module id, an action or a column name. */
	private const MODULE_ID = '/\A[a-z][a-z0-9]{1,11}\z/';
	private const NAME      = '/\A[a-z][a-z0-9_]*\z/';

	/**
	 * @param \Closure():string                                $secret   the reader's form secret (SessionContext::formSecret)
	 * @param \Closure():list<array{id:int,name:string}>       $projects the open projects the reader may see, in reading order
	 * @param \Closure(int):list<array{id:int,name:string}>    $items    the items of that project the reader may see; [] for none
	 * @param \Closure(int):list<array{id:int,name:string}>    $people   whom core offers for assigning an item in that project
	 */
	public function __construct(
		private readonly \Closure $secret,
		private readonly \Closure $projects,
		private readonly \Closure $items,
		private readonly \Closure $people,
	)
		{
		}

	/**
	 * One action's form.
	 *
	 * @param array<string,mixed> $action one action of SheetActions::plan()
	 * @param array<string,array{shows:?string,fields:array<string,array{label:string,help:string}>}> $words module.json's `tables`
	 * @param array<string,mixed> $vars   the page's values: reader (its zone), project (its id) on a project page
	 * @param \Closure(string,string,int,?string):list<array{id:int,name:string}> $rows a table of this module, its shows column,
	 *        how many at most and, for `one_of ... matching`, the matching column: the rows the reader may see, by that column
	 * @param array{values?:array<string,string>,errors?:array<string,string>,error?:?string} $posted
	 * @param ?int $beside the {data} row a `beside` action's form sits beside (Part 15 step 25d); null for any other action
	 * @return array{html:string,faults:list<string>} faults: fields that could not be drawn (a list too long)
	 * @throws \LogicException for anything the upload checks rule out (the site's wiring, or a plan of the wrong shape)
	 */
	public function draw(string $module, array $action, array $words, string $kind, array $vars, int $occurrence, string $url,
		\Closure $rows, array $posted = [], ?int $beside = null): array
		{
		$name  = (string) ($action['name'] ?? '');
		$table = (string) ($action['table'] ?? '');
		$verb  = (string) ($action['kind'] ?? '');

		if (preg_match(self::MODULE_ID, $module) !== 1 || preg_match(self::NAME, $name) !== 1 || preg_match(self::NAME, $table) !== 1)
			{
			throw new \LogicException('A form needs a module id, an action name and a table name.');
			}

		if (!isset(self::BUTTONS[$verb]))
			{
			throw new \LogicException('The action `' . $name . '` is of no kind a form draws (' . $verb . ').');
			}

		if ($kind !== 'site' && $kind !== 'project')
			{
			throw new \LogicException('A form is drawn on a site or a project page, not on a `' . $kind . '` page.'); // word: for developers
			}

		if ($occurrence < 1)
			{
			throw new \LogicException('A form\'s occurrence counts from 1.');
			}

		if (isset($action['beside']) !== ($beside !== null) || ($beside !== null && $beside < 1))
			{
			throw new \LogicException('The form for `' . $name . '` ' . (isset($action['beside'])
				? 'sits beside a row, and none was given.' : 'sits beside no row, and one was given.'));
			}

		if (!str_starts_with($url, '/') || str_starts_with($url, '//') || preg_match('/[\x00-\x20\x7f\\\\"\'<>]/', $url) === 1)
			{
			throw new \LogicException('A form posts to the page\'s own address on this site, and `' . $url . '` is not one.');
			}

		$project = null;

		if ($kind === 'project')
			{
			$project = $vars['project']['id'] ?? null;

			if (!is_int($project) && !(is_string($project) && preg_match('/\A[1-9][0-9]{0,17}\z/', $project) === 1))
				{
				throw new \LogicException('A form on a project page needs the page\'s project.'); // word: for developers
				}

			$project = (int) $project;
			}

		// A browser can send a list where one value belongs (name="f_x[]"): shown as empty.
		$text   = static fn (mixed $v): string => is_scalar($v) ? (string) $v : '';
		$values = array_map($text, (array) ($posted['values'] ?? []));
		$errors = array_map($text, (array) ($posted['errors'] ?? []));
		$error  = isset($posted['error']) && $posted['error'] !== '' ? (string) $posted['error'] : null;
		$zone   = (string) ($vars['reader']['zone'] ?? 'UTC');
		$base   = 'm-' . $module . '-' . $name . '-' . $occurrence;
		$faults = [];

		$html = '<form method="post" action="' . self::e($url) . '" class="module-form" id="' . $base . '">'
			. '<input type="hidden" name="' . CsrfMiddleware::FIELD . '" value="' . self::e(($this->secret)()) . '">'
			. '<input type="hidden" name="' . self::ACTION_FIELD . '" value="' . $name . '">'
			. '<input type="hidden" name="' . self::OCCURRENCE_FIELD . '" value="' . $occurrence . '">'
			. ($beside === null ? '' : '<input type="hidden" name="' . self::BESIDE_FIELD . '" value="' . $beside . '">');

		if ($error !== null)
			{
			$html .= '<div class="alert alert-danger" role="alert"><p>' . self::e($error) . '</p></div>';
			}

		// One press (P15-Q11 A): one `choices` or `flag` field, drawn as buttons.
		$only = self::oneAnswer((array) ($action['fields'] ?? []));

		if ($only !== null)
			{
			[$column, $field] = $only;
			$label = $words[$table]['fields'][$column]['label'] ?? null;

			if (!is_string($label) || $label === '')
				{
				throw new \LogicException('module.json gives no label for `' . $table . '.' . $column . '`, which the action `' . $name
					. '` writes.');
				}

			return ['html' => $html . self::answer($base . '-' . $column, $column, $field, $label,
				(string) ($words[$table]['fields'][$column]['help'] ?? ''), $values, $errors[$column] ?? null, $verb !== 'add') . '</form>',
				'faults' => []];
			}

		// One press for a row (P16-Q1 A): one `one_of` field of at most PICK_MAX
		// rows. The list is read once, as the drop-down reads it (LIST_MAX + 1),
		// and handed to control() when it is too long for buttons.
		$fields  = (array) ($action['fields'] ?? []);
		$fetched = [];

		if (count($fields) === 1)
			{
			$column = (string) array_key_first($fields);
			$field  = $fields[$column];
			$target = is_array($field) ? ($field['rules']['one_of'] ?? null) : null;
			$shows  = is_string($target) ? ($words[$target]['shows'] ?? null) : null;
			$label  = $words[$table]['fields'][$column]['label'] ?? null;

			if (preg_match(self::NAME, $column) === 1 && is_string($target) && preg_match(self::NAME, $target) === 1 && is_string($shows)
				&& preg_match(self::NAME, $shows) === 1 && is_string($label) && $label !== '')
				{
				$list             = $this->oneOf($rows, $target, $shows, $field['rules']['matching'] ?? null);
				$fetched[$column] = $list;

				if ($list !== [] && count($list) <= self::PICK_MAX)
					{
					return ['html' => $html . self::pick($base . '-' . $column, $column, $list, $label,
						(string) ($words[$table]['fields'][$column]['help'] ?? ''), $values, $errors[$column] ?? null, $verb !== 'add') . '</form>',
						'faults' => []];
					}
				}
			}

		foreach ((array) ($action['fields'] ?? []) as $column => $field)
			{
			$column = (string) $column;

			if (preg_match(self::NAME, $column) !== 1 || !is_array($field))
				{
				throw new \LogicException('The action `' . $name . '` has a field that is not a column name.');
				}

			$label = $words[$table]['fields'][$column]['label'] ?? null;

			if (!is_string($label) || $label === '')
				{
				throw new \LogicException('module.json gives no label for `' . $table . '.' . $column . '`, which the action `' . $name
					. '` writes.');
				}

			$drawn = $this->control($base . '-' . $column, $column, $field, $label,
				(string) ($words[$table]['fields'][$column]['help'] ?? ''), $values, $errors[$column] ?? null, $words, $kind,
				$project, $zone, $rows, $fetched[$column] ?? null);

			$html .= $drawn['html'];

			if ($drawn['fault'] !== null)
				{
				$faults[] = 'The form for `' . $name . '`: ' . $drawn['fault'];
				}
			}

		$html .= '<p class="form-actions"><button type="submit" class="btn ' . ($verb === 'remove' ? 'btn-danger' : 'btn-primary') . '">'
			. self::BUTTONS[$verb] . '</button></p></form>';

		return ['html' => $html, 'faults' => $faults];
		}

	/**
	 * The projects, items or people a field of that type may hold, as drawn
	 * and as checked: [['id' => ..., 'name' => ...], ...], not cut at 500.
	 *
	 *   project  the open projects the reader may see
	 *   item     the items of $project the reader may see
	 *   person   whom core offers for assigning an item in $project
	 *
	 * @return list<array{id:int,name:string}>
	 * @throws \LogicException for another type, or item or person with no project
	 */
	public function options(string $type, ?int $project): array
		{
		if ($type === 'project')
			{
			return ($this->projects)();
			}

		if ($type !== 'item' && $type !== 'person')
			{
			throw new \LogicException('`' . $type . '` is not a type whose choices the site lists.');
			}

		if ($project === null)
			{
			throw new \LogicException('A list of ' . ($type === 'item' ? 'items' : 'people') . ' is drawn only on a project page.'); // word: for developers
			}

		return $type === 'item' ? ($this->items)($project) : ($this->people)($project);
		}

	/**
	 * A change or set form's current values, by input name, from the stored
	 * row: what draw() shows before anything is posted. A `when` (UTC in the
	 * table) is split into the reader's day and time; a number loses the
	 * zeros DECIMAL(12,4) pads it with; a flag is '1' or ''; nothing stored
	 * is ''.
	 *
	 * @param array<string,mixed> $action one action of the plan
	 * @param array<string,mixed> $row    the row, by column
	 * @return array<string,string>
	 */
	public static function current(array $action, array $row, string $zone): array
		{
		$out  = [];
		$tz   = new \DateTimeZone($zone);
		$utc  = new \DateTimeZone('UTC');

		foreach (self::inputNames($action) as $column => $names)
			{
			$value = $row[$column] ?? null;
			$type  = (string) ($action['fields'][$column]['type'] ?? '');

			if ($value === null || $value === '')
				{
				foreach ($names as $name)
					{
					$out[$name] = '';
					}

				continue;
				}

			$text = is_scalar($value) ? (string) $value : '';

			if (count($names) === 2)
				{
				$moment = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $text, $utc);

				if ($moment === false)
					{
					$out[$names[0]] = '';
					$out[$names[1]] = '';

					continue;
					}

				$local          = $moment->setTimezone($tz);
				$out[$names[0]] = $local->format('Y-m-d');
				$out[$names[1]] = $local->format('H:i');

				continue;
				}

			if ($type === 'flag')
				{
				$text = (int) $text === 1 ? '1' : '';
				}
			elseif ($type === 'number' && str_contains($text, '.'))
				{
				$text = rtrim(rtrim($text, '0'), '.');
				$text = $text === '' || $text === '-' ? '0' : $text;
				}

			$out[$names[0]] = $text;
			}

		return $out;
		}

	/**
	 * The remove confirm page's markup (P9-Q10 A): "Remove '<name>'?", a red
	 * Remove button posting the action again with _confirm=1, and Cancel back
	 * to the page. Every value escaped. Its heading is the page's: <h1> on a
	 * site page, <h2> under a project's header. Where the row goes (P10-Q6
	 * A, step 19d): a row with a project to that project's bin for $binDays
	 * days; any other ($binDays null) removed at once, which cannot be undone.
	 *
	 * @param array<string,mixed> $action one action of the plan, of kind remove
	 * @param ?int $binDays days the row's project bin keeps it; null: it has no project, so it is removed at once
	 */
	public function confirm(string $module, array $action, string $kind, int $occurrence, string $url, string $name, ?int $binDays): string
		{
		$verb = (string) ($action['name'] ?? '');

		if (preg_match(self::MODULE_ID, $module) !== 1 || preg_match(self::NAME, $verb) !== 1 || ($action['kind'] ?? null) !== 'remove')
			{
			throw new \LogicException('A remove confirm page needs a module id and a remove action.');
			}

		if ($occurrence < 1 || !str_starts_with($url, '/') || str_starts_with($url, '//')
			|| preg_match('/[\x00-\x20\x7f\\\\"\'<>]/', $url) === 1)
			{
			throw new \LogicException('A remove confirm page posts to the page\'s own address on this site.');
			}

		$h = $kind === 'project' ? 'h2' : 'h1';

		return '<article class="module-confirm"><' . $h . '>Remove "' . self::e($name) . '"?</' . $h . '>'
			. '<p>' . ($binDays === null
				? 'It is removed at once. This cannot be undone.'
				: 'It goes to the ' . self::e(bfm_label('project', false, true)) . '\'s bin for ' . $binDays . ' ' . ($binDays === 1 ? 'day' : 'days')
					. ', and can be restored from there until then.')
			. ' Only the button below removes it.</p>'
			. '<form method="post" action="' . self::e($url) . '" class="button-row" id="m-' . $module . '-' . $verb . '-'
			. $occurrence . '-confirm">'
			. '<input type="hidden" name="' . CsrfMiddleware::FIELD . '" value="' . self::e(($this->secret)()) . '">'
			. '<input type="hidden" name="' . self::ACTION_FIELD . '" value="' . $verb . '">'
			. '<input type="hidden" name="' . self::OCCURRENCE_FIELD . '" value="' . $occurrence . '">'
			. '<input type="hidden" name="' . self::CONFIRM_FIELD . '" value="1">'
			. '<button type="submit" class="btn btn-danger">Remove</button>'
			. '<a class="btn-link-plain" href="' . self::e($url) . '">Cancel</a>'
			. '</form></article>';
		}


	/**
	 * The input names a form for this action sends, beyond the hidden ones:
	 * column => [f_<column>] or, for a `when`, [f_<column>, t_<column>].
	 * For step 18c, which reads exactly these and ignores everything else.
	 *
	 * @param array<string,mixed> $action
	 * @return array<string,list<string>>
	 */
	public static function inputNames(array $action): array
		{
		$out = [];

		foreach ((array) ($action['fields'] ?? []) as $column => $field)
			{
			$out[(string) $column] = ($field['type'] ?? null) === 'when' && !isset($field['rules']['choices'])
				? [self::FIELD_PREFIX . $column, self::TIME_PREFIX . $column]
				: [self::FIELD_PREFIX . $column];
			}

		return $out;
		}

	/**
	 * The one field of a one-press form (P15-Q11 A): [column, field] when the
	 * action writes exactly one field from the form and it is a `choices`
	 * column (at least one choice) or a `flag`; null for any other form.
	 *
	 * @param array<string,mixed> $fields the action's `fields`
	 * @return array{0:string,1:array<string,mixed>}|null
	 */
	public static function oneAnswer(array $fields): ?array
		{
		if (count($fields) !== 1)
			{
			return null;
			}

		$column = (string) array_key_first($fields);
		$field  = $fields[$column];

		if (preg_match(self::NAME, $column) !== 1 || !is_array($field))
			{
			return null;
			}

		$choices = $field['rules']['choices'] ?? null;

		if (is_array($choices) && $choices !== [])
			{
			return [$column, $field];
			}

		return ($field['type'] ?? null) === 'flag' && $choices === null ? [$column, $field] : null;
		}

	// ----------------------------------------------------------- internals

	/**
	 * A one-press form's buttons (see the header): one per choice in a
	 * fieldset, or one for a flag. $current: a change or set form, whose
	 * buttons say the row's value now (aria-pressed).
	 *
	 * @param array<string,mixed>  $field
	 * @param array<string,string> $values by input name, as draw() has them
	 */
	private static function answer(string $id, string $column, array $field, string $label, string $help, array $values, ?string $error,
		bool $current): string
		{
		$input = self::FIELD_PREFIX . $column;
		$value = $values[$input] ?? '';
		$hints = $help !== '' ? [$id . '-help' => $help] : [];
		$rules = (array) ($field['rules'] ?? []);

		if (isset($rules['choices']))
			{
			$html = '<fieldset class="choices group answer" id="' . $id . '"' . self::described($id, $hints, $error) . '>'
				. '<legend>' . self::e($label) . '</legend><p class="button-row answer-buttons">';

			foreach (array_values((array) $rules['choices']) as $n => $choice)
				{
				$text  = (string) $choice;
				$html .= '<button type="submit" class="btn-secondary" id="' . $id . '-' . ($n + 1) . '" name="' . $input . '" value="'
					. self::e($text) . '"' . ($current ? ' aria-pressed="' . ($text === $value ? 'true' : 'false') . '"' : '') . '>'
					. self::e($text) . '</button>';
				}

			return $html . '</p>' . self::below($hints, $id, $error) . '</fieldset>';
			}

		// A flag: one button. On a change or set form it turns the flag the
		// other way: on sends 1, off sends nothing (stored as 0).
		$on = $current && $value === '1';

		return '<div class="mb-3 answer"><p class="button-row answer-buttons"><button type="submit" class="btn-secondary" id="' . $id
			. '" name="' . $input . '" value="' . ($on ? '' : '1') . '"' . ($current ? ' aria-pressed="' . ($on ? 'true' : 'false') . '"' : '')
			. self::described($id, $hints, $error) . '>' . self::e($label) . '</button></p>' . self::below($hints, $id, $error) . '</div>';
		}

	/**
	 * A one-press form's buttons for a `one_of` field (P16-Q1 A; see the
	 * header): one per row, in a fieldset, each sending the row's id.
	 *
	 * @param list<array{id:int,name:string}> $list
	 * @param array<string,string>            $values by input name, as draw() has them
	 */
	private static function pick(string $id, string $column, array $list, string $label, string $help, array $values, ?string $error,
		bool $current): string
		{
		$input = self::FIELD_PREFIX . $column;
		$value = $values[$input] ?? '';
		$hints = $help !== '' ? [$id . '-help' => $help] : [];
		$html  = '<fieldset class="choices group answer" id="' . $id . '"' . self::described($id, $hints, $error) . '>'
			. '<legend>' . self::e($label) . '</legend><p class="button-row answer-buttons">';

		foreach ($list as $n => $option)
			{
			if (!is_array($option) || !isset($option['id'], $option['name']))
				{
				throw new \LogicException('A list for `' . $column . '` gave an option that is not an id and a name.');
				}

			$key   = (string) (int) $option['id'];
			$html .= '<button type="submit" class="btn-secondary" id="' . $id . '-' . ($n + 1) . '" name="' . $input . '" value="' . $key . '"'
				. ($current ? ' aria-pressed="' . ($key === $value ? 'true' : 'false') . '"' : '') . '>' . self::e((string) $option['name'])
				. '</button>';
			}

		return $html . '</p>' . self::below($hints, $id, $error) . '</fieldset>';
		}

	/**
	 * One field: its label, help, control and message.
	 *
	 * @param array<string,mixed>  $field  type, length, rules
	 * @param array<string,string> $values
	 * @param array<string,array{shows:?string,fields:array<string,mixed>}> $words
	 * @param ?list<array{id:int,name:string}> $fetched a `one_of` list draw() has already read for this field, or null
	 * @return array{html:string,fault:?string}
	 */
	private function control(string $id, string $column, array $field, string $label, string $help, array $values, ?string $error,
		array $words, string $kind, ?int $project, string $zone, \Closure $rows, ?array $fetched = null): array
		{
		$type     = (string) ($field['type'] ?? '');
		$rules    = (array) ($field['rules'] ?? []);
		$required = !empty($rules['required']);
		$input    = self::FIELD_PREFIX . $column;
		$value    = $values[$input] ?? '';
		$hints    = [];

		if ($help !== '')
			{
			$hints[$id . '-help'] = $help;
			}

		// choices: radio buttons, in a fieldset of their own.
		if (isset($rules['choices']))
			{
			return ['html' => self::radios($id, $input, $label, $required, (array) $rules['choices'], $value, $hints, $error), 'fault' => null];
			}

		// The lists.
		$list = null;
		$none = '';

		if (isset($rules['one_of']))
			{
			$target = (string) $rules['one_of'];
			$shows  = $words[$target]['shows'] ?? null;

			if (preg_match(self::NAME, $target) !== 1 || !is_string($shows) || preg_match(self::NAME, $shows) !== 1)
				{
				throw new \LogicException('`' . $column . '` is `one_of ' . $target . '`, and module.json says no column of `' . $target
					. '` to show (`shows`).');
				}

			$list = $fetched ?? $this->oneOf($rows, $target, $shows, $rules['matching'] ?? null);
			$none = 'There is nothing to choose from yet.';
			}
		elseif ($type === 'id')
			{
			throw new \LogicException('`' . $column . '` is an id column with no `one_of`: a person can fill it only from a list.');
			}
		elseif ($type === 'project')
			{
			$list = $this->options('project', null);
			$none = 'There is no open ' . bfm_label('project', false, true) . ' you can see.';
			}
		elseif ($type === 'item' || $type === 'person')
			{
			if ($project === null)
				{
				throw new \LogicException('`' . $column . '` asks for ' . ($type === 'item' ? 'an item' : 'a person') // word: for developers
					. ', and a list of those is drawn only on a project page.'); // word: for developers
				}

			$list = $this->options($type, $project);
			$none = $type === 'item' ? 'This ' . bfm_label('project', false, true) . ' has no ' . bfm_label('item', true, true) . ' you can see.' : 'Nobody can see this ' . bfm_label('project', false, true) . '\'s ' . bfm_label('item', true, true) . ' yet.';
			}

		if ($list !== null)
			{
			return self::select($id, $input, $column, $label, $required, $list, $value, $hints, $error, $none);
			}

		$attrs = '';

		switch ($type)
			{
			case 'text':
				$size  = (int) ($field['length'] ?? 0);
				$most  = isset($rules['length']) ? min((int) $rules['length'][1], $size > 0 ? $size : PHP_INT_MAX) : $size;
				$least = isset($rules['length']) ? (int) $rules['length'][0] : 0;
				$attrs = ' type="text"' . ($most > 0 ? ' maxlength="' . $most . '"' : '') . ($least > 0 ? ' minlength="' . $least . '"' : '')
					. ' value="' . self::e($value) . '"';
				break;

			case 'note':
				$most  = isset($rules['length']) ? min((int) $rules['length'][1], self::NOTE_MAX) : self::NOTE_MAX;
				$least = isset($rules['length']) ? (int) $rules['length'][0] : 0;
				$body  = '<textarea class="form-control" id="' . $id . '" name="' . $input . '" rows="6" maxlength="' . $most . '"'
					. ($least > 0 ? ' minlength="' . $least . '"' : '') . self::flags($id, $required, $hints, $error) . '>'
					. self::e($value) . '</textarea>';

				return ['html' => self::wrap($id, $label, $required, $body, $hints, $error), 'fault' => null];

			case 'count':
				[$min, $max] = isset($rules['between']) ? [(string) $rules['between'][0], (string) $rules['between'][1]] : ['0', self::COUNT_MAX];
				$attrs = ' type="number" inputmode="numeric" step="1" min="' . self::e($min) . '" max="' . self::e($max) . '"'
					. ' value="' . self::e($value) . '"';
				break;

			case 'number':
				[$min, $max] = isset($rules['between'])
					? [(string) $rules['between'][0], (string) $rules['between'][1]]
					: ['-' . self::NUMBER_MAX, self::NUMBER_MAX];
				$attrs = ' type="number" inputmode="decimal" step="0.0001" min="' . self::e($min) . '" max="' . self::e($max) . '"'
					. ' value="' . self::e($value) . '"';
				break;

			case 'flag':
				$body = '<label class="form-check" for="' . $id . '"><input class="form-check-input" type="checkbox" id="' . $id . '" name="' . $input . '" value="1"'
					. ($value === '1' ? ' checked' : '') . self::flags($id, $required, $hints, $error) . '><span>' . self::e($label)
					. '</span></label>';

				return ['html' => '<div class="mb-3">' . $body . self::below($hints, $id, $error, true) . '</div>', 'fault' => null];

			case 'day':
				$attrs = ' type="date" value="' . self::e($value) . '"';
				break;

			case 'when':
				$hints[$id . '-zone'] = 'The time is in ' . $zone . '.';
				$time = $values[self::TIME_PREFIX . $column] ?? '';
				$body = '<div class="field-row">'
					. '<input class="form-control" type="date" id="' . $id . '" name="' . $input . '" value="' . self::e($value) . '"'
					. self::flags($id, $required, $hints, $error) . '>'
					. '<input class="form-control" type="time" id="' . $id . '-time" name="' . self::TIME_PREFIX . $column . '" value="' . self::e($time) . '"'
					. ' aria-label="' . self::e($label) . ': time"' . self::flags($id, $required, $hints, $error) . '>'
					. '</div>';

				return ['html' => self::wrap($id, $label, $required, $body, $hints, $error), 'fault' => null];

			default:
				throw new \LogicException('`' . $column . '` is of the type `' . $type . '`, which no form control draws.');
			}

		$body = '<input class="form-control" id="' . $id . '" name="' . $input . '"' . $attrs . self::flags($id, $required, $hints, $error) . '>';

		return ['html' => self::wrap($id, $label, $required, $body, $hints, $error), 'fault' => null];
		}

	/**
	 * A `one_of` list as the reader may see it, at most LIST_MAX + 1 rows (one
	 * over, so a list too long is known). `matching` (Part 11 step 21f, P9-Q8
	 * A): only the rows whose column equals this row's; the closure knows this
	 * row's value.
	 *
	 * @return list<array{id:int,name:string}>
	 */
	private function oneOf(\Closure $rows, string $target, string $shows, mixed $match): array
		{
		return is_string($match) && $match !== ''
			? $rows($target, $shows, self::LIST_MAX + 1, $match)
			: $rows($target, $shows, self::LIST_MAX + 1);
		}

	/**
	 * A drop-down list, or "Too many to list here." with a fault past 500.
	 *
	 * @param list<array{id:int,name:string}> $list
	 * @param array<string,string>            $hints
	 * @return array{html:string,fault:?string}
	 */
	private static function select(string $id, string $input, string $column, string $label, bool $required, array $list, string $value,
		array $hints, ?string $error, string $none): array
		{
		if (count($list) > self::LIST_MAX)
			{
			$hints[$id . '-many'] = 'Too many to list here.';

			return [
				'html'  => '<div class="mb-3"><p class="form-label field-label">' . self::e($label) . self::optional($required) . '</p>'
					. self::below($hints, $id, $error, true) . '</div>',
				'fault' => '`' . $column . '` has more than ' . self::LIST_MAX . ' to choose from, so it is not listed and cannot be'
					. ' filled. Narrow the list.',
				];
			}

		if ($list === [])
			{
			$hints[$id . '-none'] = $none;
			}

		$body = '<select class="form-select" id="' . $id . '" name="' . $input . '"' . self::flags($id, $required, $hints, $error) . '>'
			. '<option value="">' . ($required ? 'Choose one' : '(none)') . '</option>';

		foreach ($list as $option)
			{
			if (!is_array($option) || !isset($option['id'], $option['name']))
				{
				throw new \LogicException('A list for `' . $column . '` gave an option that is not an id and a name.');
				}

			$key   = (string) (int) $option['id'];
			$body .= '<option value="' . $key . '"' . ($key === $value ? ' selected' : '') . '>' . self::e((string) $option['name'])
				. '</option>';
			}

		$body .= '</select>';

		return ['html' => self::wrap($id, $label, $required, $body, $hints, $error), 'fault' => null];
		}

	/**
	 * Radio buttons for `choices`. The value sent is the choice's own text.
	 *
	 * @param list<mixed>          $choices
	 * @param array<string,string> $hints
	 */
	private static function radios(string $id, string $input, string $label, bool $required, array $choices, string $value, array $hints,
		?string $error): string
		{
		$html = '<fieldset class="choices group" id="' . $id . '"' . self::described($id, $hints, $error) . '>'
			. '<legend class="form-label">' . self::e($label) . self::optional($required) . '</legend>';

		foreach (array_values($choices) as $n => $choice)
			{
			$text  = (string) $choice;
			$html .= '<label class="form-check"><input class="form-check-input" type="radio" id="' . $id . '-' . ($n + 1) . '" name="' . $input . '" value="'
				. self::e($text) . '"' . ($text === $value ? ' checked' : '') . ($required ? ' required' : '')
				. ($error !== null ? ' aria-invalid="true"' : '') . '><span>' . self::e($text) . '</span></label>';
			}

		return $html . self::below($hints, $id, $error) . '</fieldset>';
		}

	/** A field: its label, the control, then its hints and message. */
	private static function wrap(string $id, string $label, bool $required, string $control, array $hints, ?string $error): string
		{
		return '<div class="mb-3"><label class="form-label" for="' . $id . '">' . self::e($label) . self::optional($required) . '</label>' . $control
			. self::below($hints, $id, $error, true) . '</div>';
		}

	/**
	 * The hints and the message under a control, each with the id the control
	 * points at. Inside a field (mb-3) a hint is Bootstrap's form-text; in a
	 * fieldset of choices it stays the site's hint, as in core's templates
	 * (M3 Part 4c).
	 */
	private static function below(array $hints, string $id, ?string $error, bool $inField = false): string
		{
		$html = '';

		foreach ($hints as $hintId => $text)
			{
			$html .= '<p class="' . ($inField ? 'form-text' : 'hint') . '" id="' . $hintId . '">' . self::e($text) . '</p>';
			}

		if ($error !== null)
			{
			$html .= '<p class="field-error" id="' . $id . '-error">' . self::e($error) . '</p>';
			}

		return $html;
		}

	/** required, aria-invalid and aria-describedby for one control. */
	private static function flags(string $id, bool $required, array $hints, ?string $error): string
		{
		return ($required ? ' required' : '') . ($error !== null ? ' aria-invalid="true"' : '') . self::described($id, $hints, $error);
		}

	/** aria-describedby naming the hints and the message, or nothing. */
	private static function described(string $id, array $hints, ?string $error): string
		{
		$ids = array_keys($hints);

		if ($error !== null)
			{
			$ids[] = $id . '-error';
			}

		return $ids === [] ? '' : ' aria-describedby="' . implode(' ', $ids) . '"';
		}

	/** core's "(optional)" after a label that need not be filled. */
	private static function optional(bool $required): string
		{
		return $required ? '' : ' <span class="optional">(optional)</span>';
		}

	/** Escaped for HTML text and quoted attributes. */
	private static function e(string $text): string
		{
		return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
		}
	}
