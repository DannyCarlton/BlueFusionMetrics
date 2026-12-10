<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Verbs;

use Bfm\Core\Modules\ModuleRows;

/**
 * The site's words on an action, judged in a save (M1 Part 12 step 22d; the
 * "regardless" list of M1-P12-QUESTIONS-PROPOSED.md).
 *
 * Where they run: after every check ModulePages makes (the module on, the
 * page and action permissions, the page's row, every field, `with` and
 * `matching`, the form drawn now), as the last check, inside ModuleSave's
 * own step: for a change or set after the row is read again and locked, so
 * two posts at once are judged one after the other and the second sees what
 * the first wrote. A refusal throws VerbRefused before anything is written.
 *
 * In what order:
 *   1. all_steps_seen counts the steps and their right answers (AllStepsSeen)
 *   2. at_least compares the row's age with its minimum, per step from 1's
 *      count (AtLeast)
 *   3. when neither refuses, self_reported says what mark the save adds
 *      (SelfReported), from the action's own word and 1's count
 * Every refusal is reported at once, the minimum's first.
 *
 * An action that says none of these needs nothing here, and a save of one
 * that says any is refused unless a VerbContext is handed in (a reaction
 * never runs such an action: the engine and the upload check rule out
 * at_least and all_steps_seen on an add and self_reported on a reaction).
 */
final class VerbRun
	{
	/** Every word the site judges (SheetHostBfm::WORDS). */
	public const WORDS = [AllStepsSeen::NAME, AtLeast::NAME, SelfReported::NAME];

	/**
	 * The site's other words on actions (M2 Part 2), which judge nothing:
	 * `opens` is where the browser goes after the save (ModulePages), `for`
	 * whose row it is (ModuleSave); and `once` (M2 Part 7 step 7a), judged by
	 * ModuleSave itself with the account locked. says() lets them through and
	 * does not count them, so a save of an action saying only these takes no
	 * context.
	 */
	public const ELSEWHERE = [Opens::NAME, ForPerson::NAME, Once::NAME];

	/**
	 * Whether the action says any of the site's words.
	 *
	 * @param array<string,mixed> $action the action's plan
	 * @throws \LogicException a word the site does not know (refused at parse)
	 */
	public static function says(array $action): bool
		{
		$words  = (array) ($action['words'] ?? []);
		$judged = false;

		foreach (array_keys($words) as $word)
			{
			if (in_array((string) $word, self::WORDS, true))
				{
				$judged = true;
				}
			elseif (!in_array((string) $word, self::ELSEWHERE, true))
				{
				throw new \LogicException('The action `' . ($action['name'] ?? '') . '` says `' . $word . '`, which this site does not know.');
				}
			}

		return $judged;
		}

	/**
	 * The module tables the words read, besides the action's own: the steps,
	 * answers and choices of an all_steps_seen.
	 *
	 * @param array<string,mixed>               $action
	 * @param array<string,array<string,mixed>> $actions every action of the module
	 * @return list<string>
	 */
	public static function tables(array $action, array $actions): array
		{
		$spec = AllStepsSeen::spec($action, $actions);

		// M2 Part 2 step 2d: `right <column> <value>` reads no choices table.
		return $spec === null ? [] : array_values(array_unique(array_filter([$spec['steps'], $spec['answers'], $spec['choices']],
			static fn (?string $t): bool => $t !== null)));
		}

	/**
	 * The columns the save must read with the locked row: created_at for
	 * at_least and all_steps_seen, the link column for all_steps_seen, and
	 * the mark already there on a marked table.
	 *
	 * @param array<string,mixed> $action
	 * @return list<string>
	 */
	public static function lockColumns(array $action, VerbContext $c): array
		{
		$out  = [];
		$spec = AllStepsSeen::spec($action, $c->actions);

		if ($spec !== null || isset($action['words'][AtLeast::NAME]))
			{
			$out[] = 'created_at';
			}

		if ($spec !== null)
			{
			$out[] = $spec['link'];
			}

		if ($c->marked((string) ($action['table'] ?? '')))
			{
			$out[] = SelfReported::COLUMN;
			}

		return $out;
		}

	/**
	 * Judges the action's words on one save; what the save writes besides the
	 * action's values (the mark), or VerbRefused with every reason.
	 *
	 * @param array<string,mixed>        $action the action's plan
	 * @param ?int                       $rowId  the row (change, set); null for an add
	 * @param ?array<string,mixed>       $row    the row as locked, with lockColumns(); null for an add
	 * @param \Closure(string):ModuleRows $rows  a table of the module, as the host reads it for this reader
	 * @return array<string,int>
	 * @throws VerbRefused
	 * @throws \LogicException a word on the wrong kind of action, or a shape the upload check refuses
	 */
	public static function judge(array $action, VerbContext $c, ?int $rowId, ?array $row, \Closure $rows): array
		{
		self::says($action);

		$table = (string) ($action['table'] ?? '');
		$spec  = AllStepsSeen::spec($action, $c->actions);
		$wait  = AtLeast::spec($action, $c->settings);

		if (($spec !== null || $wait !== null) && ($rowId === null || $row === null))
			{
			throw new \LogicException('at_least and all_steps_seen measure a row that is there (a change or set), and `' . ($action['name'] ?? '')
				. '` has none.');
			}

		$reasons = [];
		$steps   = 0;
		$rests   = false;
		$counted = null;

		if ($spec !== null)
			{
			$counted = AllStepsSeen::count($spec, (int) $rowId, (array) $row, $rows, $c->marked($spec['answers']));
			$steps   = $counted['steps'];
			$rests   = $counted['self_reported'];
			}

		if ($wait !== null)
			{
			$age = $rows($table)->age((int) $rowId);

			if ($age === null)
				{
				throw new \LogicException('The row was locked and then could not be read.');
				}

			$why = AtLeast::refusal($wait, $age, $steps);

			if ($why !== null)
				{
				$reasons[] = $why;
				}
			}

		if ($counted !== null)
			{
			$why = AllStepsSeen::refusal($counted);

			if ($why !== null)
				{
				$reasons[] = $why;
				}
			}

		if ($reasons !== [])
			{
			throw new VerbRefused($reasons);
			}

		return SelfReported::mark(SelfReported::says($action), $rests, $c->marked($table));
		}
	}
