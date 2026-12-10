<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Verbs;

use Bfm\Core\Modules\ModuleRows;

/**
 * all_steps_seen (M1 Part 12 step 22d; P12-Q1 A, Q6 A, Q7 A, Q9 A): a change
 * or set of a row is refused until every step that belongs with the row has
 * a right answer pointing at it, as the server judges at the save.
 *
 *   all_steps_seen <steps> by <link>, <answers> by <back>, right <pick>.<flag>
 *   all_steps_seen <steps> by <link>, <answers> by <back>, right <column> <value>
 *
 * The second form (M2 Part 2 step 2d, M2-Q9 A: hidden-answer mode, where the
 * pupil says whether they knew it and picks no choice): an answer is right
 * when its own <column>, a `choices` field of the answers, holds <value>, one
 * of its choices (`right knew yes`); the answers' one `id` column written
 * `one_of <steps>` says which step it answers. Everything else is the same.
 *
 *   the steps    rows of <steps> whose <link> is the row's own <link>, made
 *                at or before the row was (created_at, P12-Q6 A: a step
 *                added later was not on the page that was answered), not in
 *                the bin
 *   the answers  rows of <answers> whose <back> is the row
 *   right        an answer whose <pick> is a row of the choices table with
 *                its <flag> set; that choice's own column `one_of <steps>`
 *                says which step it answers. Judged now, against the flags
 *                as they are now (P12-Q7 A); a page never sends "right"
 *
 * The choices table and its column naming the step are what the module's
 * actions write with `one_of` (ModuleCheck step 9d holds both to exactly
 * one), so spec() reads them from the module's plan. Since M2 Part 4 step 4c
 * a `beside` column counts as written `one_of` its table, as it is: a
 * choice added beside its question's row names that question.
 *
 * Every read goes through the host's condition for its table (the account,
 * the bin, OwnerRule on an owned table: a learner's answers are their own),
 * inside the save's step with the row locked (ModuleSave), so two finishes
 * at once are judged one after the other.
 *
 * Self-reported answers (P12-Q9 A): when module.json marks the answers'
 * table, an answer whose `self_reported` is 1 counts for its step only when
 * the step has no checked right answer; a step counted that way makes the
 * finish self-reported (SelfReported).
 *
 * Nothing here writes.
 */
final class AllStepsSeen
	{
	public const NAME = 'all_steps_seen';

	/** The most steps, answers or right choices read for one save. */
	public const MOST = 10000;

	/**
	 * The action's all_steps_seen, worked out: steps, link, answers, back,
	 * pick, flag, choices (the table <pick> picks from) and step (its column
	 * naming the step). Null when the action does not say it.
	 *
	 * @param array<string,mixed>               $action  the action's plan
	 * @param array<string,array<string,mixed>> $actions every action of the module
	 * by is 'choice' (the first form) or 'value' (the second: flag and choices
	 * null, pick the answers' <column>, step the answers' column naming the step,
	 * value the text a right answer holds).
	 *
	 * @return array{steps:string,link:string,answers:string,back:string,pick:string,flag:?string,choices:?string,step:string,by:string,value:?string}|null
	 * @throws \LogicException a shape the engine and the upload check refuse
	 */
	public static function spec(array $action, array $actions): ?array
		{
		$said = $action['words'][self::NAME] ?? null;

		if ($said === null)
			{
			return null;
			}

		$groups = array_values((array) ($said['args'] ?? []));
		$first  = array_values((array) ($groups[0] ?? []));
		$second = array_values((array) ($groups[1] ?? []));
		$right  = array_values((array) ($groups[2] ?? []));

		$byValue = count($right) === 3 && ($right[0] ?? null) === 'right' && is_string($right[1] ?? null)
			&& !str_contains((string) $right[1], '.') && (is_string($right[2] ?? null) || is_int($right[2] ?? null));

		if (count($groups) !== 3 || count($first) !== 3 || count($second) !== 3 || !($byValue || (count($right) === 2
			&& ($right[0] ?? null) === 'right' && is_string($right[1] ?? null) && substr_count((string) $right[1], '.') === 1)))
			{
			throw new \LogicException('`' . self::NAME . '` on `' . ($action['name'] ?? '') . '` is not of the shape the upload check accepts.');
			}

		[$pick, $flag] = $byValue ? [(string) $right[1], null] : explode('.', (string) $right[1], 2);

		$oneOf = [];

		foreach ($actions as $other)
			{
			foreach ((array) ($other['fields'] ?? []) as $column => $field)
				{
				$target = $field['rules']['one_of'] ?? null;

				if (is_string($target) && $target !== '')
					{
					$oneOf[(string) ($other['table'] ?? '')][(string) $column][$target] = true;
					}
				}

			// M2 Part 4 step 4c: a `beside` column is written too, `one_of` its table
			// (the row its form sits beside; the engine holds it to an `id` column with
			// `one_of`), so a choice added beside its question names its step.
			$beside = $other['beside'] ?? null;

			if (is_array($beside) && is_string($beside['column'] ?? null) && is_string($beside['table'] ?? null) && $beside['table'] !== '')
				{
				$oneOf[(string) ($other['table'] ?? '')][$beside['column']][$beside['table']] = true;
				}
			}

		$steps   = (string) $first[0];
		$answers = (string) $second[0];

		// The second form: the answers' own column naming the step.
		if ($byValue)
			{
			$toStep = [];

			foreach ($oneOf[$answers] ?? [] as $column => $targets)
				{
				if (isset($targets[$steps]))
					{
					$toStep[] = (string) $column;
					}
				}

			if (count($toStep) !== 1)
				{
				throw new \LogicException('`' . $answers . '` has no single column written `one_of ' . $steps . '` (refused at upload).');
				}

			return [
				'steps'   => $steps,
				'link'    => (string) $first[2],
				'answers' => $answers,
				'back'    => (string) $second[2],
				'pick'    => $pick,
				'flag'    => null,
				'choices' => null,
				'step'    => $toStep[0],
				'by'      => 'value',
				'value'   => (string) $right[2],
				];
			}

		$choices = array_keys($oneOf[$answers][$pick] ?? []);

		if (count($choices) !== 1)
			{
			throw new \LogicException('`' . $answers . '.' . $pick . '` is not written `one_of` one table (refused at upload).');
			}

		$toStep = [];

		foreach ($oneOf[$choices[0]] ?? [] as $column => $targets)
			{
			if (isset($targets[$steps]))
				{
				$toStep[] = (string) $column;
				}
			}

		if (count($toStep) !== 1)
			{
			throw new \LogicException('`' . $choices[0] . '` has no single column written `one_of ' . $steps . '` (refused at upload).');
			}

		return [
			'steps'   => $steps,
			'link'    => (string) $first[2],
			'answers' => $answers,
			'back'    => (string) $second[2],
			'pick'    => $pick,
			'flag'    => $flag,
			'choices' => $choices[0],
			'step'    => $toStep[0],
			'by'      => 'choice',
			'value'   => null,
			];
		}

	/**
	 * The steps and how many still need a right answer.
	 *
	 *   steps          how many steps belong with the row
	 *   missing        how many have no right answer
	 *   self_reported  whether any step is counted only by a self-reported
	 *                  answer (P12-Q9 A: a checked one is counted first)
	 *
	 * @param array{steps:string,link:string,answers:string,back:string,pick:string,flag:string,choices:string,step:string} $spec
	 * @param array<string,mixed>          $row  the row, locked: its <link> and created_at
	 * @param \Closure(string):ModuleRows $rows a table of the module, as the host reads it for this reader
	 * @return array{steps:int,missing:int,self_reported:bool}
	 * @throws VerbRefused more than MOST of anything to read
	 */
	public static function count(array $spec, int $rowId, array $row, \Closure $rows, bool $answersMarked): array
		{
		$link = $row[$spec['link']] ?? null;
		$made = $row['created_at'] ?? null;

		if (!is_string($made) || $made === '')
			{
			throw new \LogicException('The row was locked without its created_at.');
			}

		if ($link === null || (int) $link < 1)
			{
			return ['steps' => 0, 'missing' => 0, 'self_reported' => false];
			}

		$stepRows = $rows($spec['steps'])->select(['id'], [[$spec['link'], '=', (int) $link], ['created_at', '<=', $made]], self::MOST + 1);
		self::most(count($stepRows), 'steps');
		$stepIds = array_map(static fn (array $r): int => (int) $r['id'], $stepRows);

		$byValue = ($spec['by'] ?? 'choice') === 'value';
		$columns = $byValue ? [$spec['pick'], $spec['step']] : [$spec['pick']];

		if ($answersMarked)
			{
			$columns[] = SelfReported::COLUMN;
			}

		$answerRows = $rows($spec['answers'])->select($columns, [[$spec['back'], '=', $rowId]], self::MOST + 1);
		self::most(count($answerRows), 'answers');

		// The second form (M2 Part 2 step 2d): an answer names its step itself,
		// and is right when its <column> holds <value>. Judged now, as the first.
		if ($byValue)
			{
			$want    = (string) $spec['value'];
			$checked = [];
			$self    = [];

			foreach ($answerRows as $a)
				{
				$held = $a[$spec['pick']] ?? null;
				$s    = (int) ($a[$spec['step']] ?? 0);

				if ($s < 1 || $held === null || (string) $held !== $want)
					{
					continue;
					}

				if ($answersMarked && (int) ($a[SelfReported::COLUMN] ?? 0) === 1)
					{
					$self[$s] = true;
					}
				else
					{
					$checked[$s] = true;
					}
				}

			return self::tally($stepIds, $checked, $self);
			}

		$picked = [];

		foreach ($answerRows as $a)
			{
			$p = (int) ($a[$spec['pick']] ?? 0);

			if ($p > 0)
				{
				$picked[$p] = true;
				}
			}

		// Which picked choices are right, and the step each belongs to.
		$stepOf = [];

		if ($picked !== [] && $stepIds !== [])
			{
			$rightRows = $rows($spec['choices'])->select(['id', $spec['step']], [[$spec['flag'], '=', 1], ['id', 'in', array_keys($picked)]],
				self::MOST + 1);

			foreach ($rightRows as $c)
				{
				$stepOf[(int) $c['id']] = (int) ($c[$spec['step']] ?? 0);
				}
			}

		$checked = [];
		$self    = [];

		foreach ($answerRows as $a)
			{
			$s = $stepOf[(int) ($a[$spec['pick']] ?? 0)] ?? 0;

			if ($s < 1)
				{
				continue;
				}

			if ($answersMarked && (int) ($a[SelfReported::COLUMN] ?? 0) === 1)
				{
				$self[$s] = true;
				}
			else
				{
				$checked[$s] = true;
				}
			}

		return self::tally($stepIds, $checked, $self);
		}

	/**
	 * Steps without a right answer, a checked right answer counted before a
	 * self-reported one (P12-Q9 A).
	 *
	 * @param list<int>        $stepIds
	 * @param array<int,bool>  $checked step => a checked right answer
	 * @param array<int,bool>  $self    step => a self-reported right answer
	 * @return array{steps:int,missing:int,self_reported:bool}
	 */
	private static function tally(array $stepIds, array $checked, array $self): array
		{
		$missing = 0;
		$rests   = false;

		foreach ($stepIds as $s)
			{
			if (isset($checked[$s]))
				{
				continue;
				}

			if (isset($self[$s]))
				{
				$rests = true;
				continue;
				}

			$missing++;
			}

		return ['steps' => count($stepIds), 'missing' => $missing, 'self_reported' => $rests];
		}

	/**
	 * The plain message for a count that refuses, or null. A row with no
	 * steps at all is refused too: there was nothing to answer.
	 *
	 * @param array{steps:int,missing:int,self_reported:bool} $counted
	 */
	public static function refusal(array $counted): ?string
		{
		if ($counted['steps'] === 0)
			{
			return 'There is nothing to answer here yet, so this cannot be done.';
			}

		if ($counted['missing'] === 0)
			{
			return null;
			}

		return $counted['missing'] === 1
			? '1 step still needs a right answer.'
			: number_format($counted['missing']) . ' steps still need a right answer.';
		}

	/** @throws VerbRefused past MOST */
	private static function most(int $n, string $what): void
		{
		if ($n > self::MOST)
			{
			throw new VerbRefused(['This has more than ' . number_format(self::MOST) . ' ' . $what . ' to count, more than the site checks'
				. ' in one save.']);
			}
		}
	}
