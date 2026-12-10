<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Verbs;

/**
 * `once <column>, <column> ...` (M2 Part 7 step 7a; P7-Q5 A): an add
 * action's site word. The save is refused when a row of the action's table
 * already holds the same values in those columns: any row of the account,
 * in the bin or not, whoever it belongs to. So a pupil is in a gradebook
 * once, a piece of work has one mark for a pupil, and a reaction and a press
 * together cannot double a line.
 *
 *   at upload (ModuleCheck, opensAndFor())  1 to MOST columns, a comma
 *            between each, each a column of the table that the action writes
 *            (a field, a `with` column or its `beside` column), not a `note`,
 *            none twice; an add action only (the engine, SheetHostBfm::WORDS)
 *   the save (ModuleSave)  inside the save's own step, after the owner is
 *            known and before the insert: the module's row for the account
 *            is locked (account_modules, FOR UPDATE) so two saves of one
 *            module in one account that say `once` are judged one after the
 *            other, whatever the database's isolation level, and the second
 *            sees what the first wrote (a locking read); then
 *            any row with the same values (an empty value matches an empty
 *            one) refuses the save with OnceTaken. The lock ends with the
 *            transaction, which for a reaction is the reaction job's own
 *   a page   OnceTaken is a VerbRefused: the form is drawn again (422) with
 *            reason(), the columns named by their labels in module.json
 *   a reaction  skipped quietly: the cursor moves past the entry, no Site log
 *            line, nothing counted on the Modules page (ModuleReactionJob)
 *
 * What it tells the person saving: only that such a row is there, never
 * which row or whose, and only for values the action itself wrote.
 *
 * Nothing here reads the database.
 */
final class Once
	{
	public const NAME = 'once';

	/** The most columns one `once` names. */
	public const MOST = 5;

	/**
	 * The columns an action's `once` names, in order, or null when it says
	 * none.
	 *
	 * @param array<string,mixed> $action the action's plan
	 * @return list<string>|null
	 * @throws \LogicException a shape the upload check refuses
	 */
	public static function columns(array $action): ?array
		{
		$said = $action['words'][self::NAME] ?? null;

		if ($said === null)
			{
			return null;
			}

		$out = [];

		foreach (array_values((array) ($said['args'] ?? [])) as $group)
			{
			$group = array_values((array) $group);

			if (count($group) !== 1 || !is_string($group[0]) || preg_match('/\A[a-z][a-z0-9_]*\z/', $group[0]) !== 1
				|| in_array($group[0], $out, true))
				{
				throw new \LogicException('`' . self::NAME . '` on `' . ($action['name'] ?? '') . '` is not of the shape the upload check'
					. ' accepts.');
				}

			$out[] = $group[0];
			}

		if ($out === [] || count($out) > self::MOST)
			{
			throw new \LogicException('`' . self::NAME . '` on `' . ($action['name'] ?? '') . '` names ' . count($out) . ' columns.');
			}

		return $out;
		}

	/**
	 * The refusal in plain words: "Not saved: there is already one with this
	 * Course and Pupil (it may be in the bin)." $labels are the columns'
	 * labels in order (module.json `tables.<t>.fields`, else the column name).
	 *
	 * @param list<string> $labels
	 */
	public static function reason(array $labels): string
		{
		$labels = array_values(array_filter(array_map('strval', $labels), static fn (string $l): bool => $l !== ''));

		if ($labels === [])
			{
			return 'Not saved: there is already one like it (it may be in the bin).';
			}

		$last = array_pop($labels);
		$list = $labels === [] ? $last : implode(', ', $labels) . ' and ' . $last;

		return 'Not saved: there is already one with this ' . $list . ' (it may be in the bin).';
		}

	/**
	 * The labels of $columns for $table, from module.json's `tables` as
	 * ModuleManifest reads it: the field's label, else the column's name with
	 * spaces for underscores and a capital first (a `with` column has no
	 * label: module.json labels only what a form asks for).
	 *
	 * @param array<string,mixed> $tables module.json's `tables`
	 * @param list<string>        $columns
	 * @return list<string>
	 */
	public static function labels(array $tables, string $table, array $columns): array
		{
		$out = [];

		foreach ($columns as $column)
			{
			$label = $tables[$table]['fields'][$column]['label'] ?? null;
			$out[] = is_string($label) && trim($label) !== '' ? trim($label) : ucfirst(str_replace('_', ' ', $column));
			}

		return $out;
		}
	}
