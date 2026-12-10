<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Verbs;

/**
 * self_reported (M1 Part 12 step 22d; P12-Q8 A, Q9 A): the mark that a row
 * rests on the person's own report rather than on an answer the server
 * checked.
 *
 *   on an action    every row the action saves is marked (`self_reported` on
 *                   an add, change or set; never on one a reaction runs:
 *                   ModuleCheck step 9d)
 *   on a finish     an all_steps_seen save that counted any step only by a
 *                   self-reported answer marks the row too (P12-Q9 A)
 *
 * The mark is the site's `self_reported` column (0 or 1), added to a table
 * module.json marks "self_reported": true (ModuleTables, `+selfrep`). No
 * form, `with` or reaction can write it: install.cbs cannot declare it
 * (SheetHostBfm::HOST_COLUMNS) and ModuleSave refuses it among an action's
 * values. A mark once set stays: nothing in M1 turns a self-reported row
 * into a checked one (the regardless list).
 *
 * The site shows it, not the sheet (P12-Q8 A): WORD beside the row on its
 * own page (ModulePages), and in its log, feed and notification lines, which
 * read DETAIL from the line's details (note()).
 *
 * Nothing here reads or writes the database.
 */
final class SelfReported
	{
	public const NAME = 'self_reported';

	/** The site's column. */
	public const COLUMN = 'self_reported';

	/** The key a log line carries when its save was self-reported. */
	public const DETAIL = 'self_reported';

	/** What the site prints beside such a row or line. */
	public const WORD = 'self-reported';

	/** Whether the action says `self_reported`. */
	public static function says(array $action): bool
		{
		return isset($action['words'][self::NAME]);
		}

	/**
	 * What the save writes for the mark: [COLUMN => 1], or [] for nothing.
	 * Never 0: a mark is not taken back.
	 *
	 * @throws \LogicException a mark for a table module.json does not mark (refused at upload)
	 */
	public static function mark(bool $says, bool $rests, bool $tableMarked): array
		{
		if (!$says && !$rests)
			{
			return [];
			}

		if (!$tableMarked)
			{
			throw new \LogicException('A save marked self-reported on a table module.json does not mark "self_reported" (refused at upload).');
			}

		return [self::COLUMN => 1];
		}

	/**
	 * " (self-reported)" for a module log line whose details say so, else
	 * '': what the Site log, the feeds and the notifications add to its
	 * sentence. Only a module line can carry it (ModuleSave writes it).
	 *
	 * @param array<string,mixed> $details the line's details
	 */
	public static function note(array $details, bool $moduleLine): string
		{
		return $moduleLine && ($details[self::DETAIL] ?? null) === true ? ' (' . self::WORD . ')' : '';
		}
	}
