<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Verbs;

/**
 * `for <person column>` (M2 Part 2 step 2b; M2-Q13 A): an add action's site
 * word on an `owned` table. The new row belongs to the person chosen in that
 * field, not to the person saving it, so a teacher enters a pupil's mark and
 * a parent a child's day, and the owner rule (OwnerRule) keeps working
 * unchanged after the save: the pupil sees it as their own, the people
 * responsible for the pupil see it, holders of the table's "see all" see it,
 * a classmate does not.
 *
 *   at upload (ModuleCheck, opensAndFor())  one name, a `person` field of the
 *            action that is `required`; the action an add (the engine) that no
 *            reaction runs; the table `owned` and saying `see_all`
 *   the form (ModulePoints::form)  drawn only for a reader holding the
 *            table's "see all" where the row will be; the person list is the
 *            field's own (core's list for the project: people the reader may
 *            see as members, each of whom could see a row of their own there)
 *   the post (ModulePages::post)  a reader without "see all" is refused,
 *            403, before any field is read
 *   the save (ModuleSave)  person_id is the chosen person; added_by_id stays
 *            the person saving (P10b-Q9 A: whose work the entry is); the log
 *            line carries DETAIL, the owner's id, and is printed "Pat recorded
 *            a mark for Anna" (note())
 *
 * The second shape, `for <person column> from <beside column>` (M2 Part 7
 * step 7b, P7-Q4 A): on an add that says `beside <beside column>`, the new
 * row's person is the owner of the row its form sits beside, never one picked
 * in the form, so a teacher marks 25 pupils on one page with nothing to pick
 * wrong. The person column is no field: the site fills it.
 *
 *   at upload (ModuleCheck, step 9f)  the beside column is the action's own
 *            `beside` column; its table is `owned`; the person column is a
 *            `person` column of the table that no field and no `with` fills;
 *            the rest as above (owned, see_all, no reaction)
 *   the post (ModulePages::post, 5b)  the beside row is read with its
 *            person_id as the reader may see it (404 otherwise, as every
 *            `beside` post); that person fills the column
 *   the save (ModuleSave)  as above: that person owns the row
 *
 * Nothing here reads the database.
 */
final class ForPerson
	{
	public const NAME = 'for';

	/** The log line's detail naming the row's owner (an id). */
	public const DETAIL = 'for_person';

	/**
	 * The person column an action's `for` names, or null when it says none.
	 *
	 * @param array<string,mixed> $action the action's plan
	 * @throws \LogicException a shape the upload check refuses
	 */
	public static function column(array $action): ?string
		{
		$said = self::said($action);

		return $said === null ? null : $said[0];
		}

	/**
	 * The beside column `for <person column> from <beside column>` names (M2
	 * Part 7 step 7b, P7-Q4 A), or null for `for <person column>` alone and for
	 * an action that says no `for`.
	 *
	 * @param array<string,mixed> $action the action's plan
	 * @throws \LogicException a shape the upload check refuses
	 */
	public static function from(array $action): ?string
		{
		$said = self::said($action);

		return $said === null ? null : $said[1];
		}

	/**
	 * Whether $words, one group of a `for` line's words, is of an accepted
	 * shape: [column] or [column, 'from', beside column], each a bare name.
	 *
	 * @param list<mixed> $words
	 */
	public static function shapeOk(array $words): bool
		{
		$name = static fn (mixed $w): bool => is_string($w) && preg_match('/\A[a-z][a-z0-9_]*\z/', $w) === 1;

		return (count($words) === 1 && $name($words[0]))
			|| (count($words) === 3 && $name($words[0]) && $words[1] === 'from' && $name($words[2]));
		}

	/**
	 * [person column, beside column or null], or null when the action says no
	 * `for`.
	 *
	 * @param array<string,mixed> $action
	 * @return array{0:string,1:?string}|null
	 * @throws \LogicException
	 */
	private static function said(array $action): ?array
		{
		$said = $action['words'][self::NAME] ?? null;

		if ($said === null)
			{
			return null;
			}

		$groups = array_values((array) ($said['args'] ?? []));
		$only   = array_values((array) ($groups[0] ?? []));

		if (count($groups) !== 1 || !self::shapeOk($only))
			{
			throw new \LogicException('`' . self::NAME . '` on `' . ($action['name'] ?? '') . '` is not of the shape the upload check accepts.');
			}

		return [(string) $only[0], count($only) === 3 ? (string) $only[2] : null];
		}

	/**
	 * " for <name>" for a module log line whose details name an owner, else
	 * '': what the Site log, the feeds and the notifications add before
	 * " (self-reported)". $name gives a person's name as the reader should
	 * read it ("you" for the reader).
	 *
	 * @param array<string,mixed>   $details the line's details
	 * @param \Closure(int):string  $name
	 */
	public static function note(array $details, bool $moduleLine, \Closure $name): string
		{
		$owner = $details[self::DETAIL] ?? null;

		return $moduleLine && is_int($owner) && $owner > 0 ? ' for ' . $name($owner) : '';
		}
	}
