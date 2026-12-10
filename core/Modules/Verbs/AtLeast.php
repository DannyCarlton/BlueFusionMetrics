<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Verbs;

/**
 * at_least (M1 Part 12 step 22d; P12-Q4 A, Q5 A): a change or set of a row is
 * refused until enough seconds have passed since the row was made.
 *
 *   at_least <N> seconds [per step]
 *   at_least <setting> seconds [per step]
 *
 *   from     the row's created_at, which the site sets when the row is added
 *            and no form, `with` or reaction can write (P12-Q4 A)
 *   N        a whole number of seconds, or the value in use of one of the
 *            module's int settings (an account's choice on Settings ->
 *            Modules, else module.json's default; P12-Q5 A)
 *   per step N times the steps all_steps_seen counts on the same action
 *
 * The time passed is the database's own (TIMESTAMPDIFF from created_at to
 * NOW(), ModuleRows::age), the clock that wrote created_at, so PHP's zone and
 * the database's can never disagree about it. The minimum is not a secret:
 * anyone who reads the module can wait it out; it stops an instant finish,
 * nothing more (the regardless list).
 *
 * Nothing here reads or writes the database.
 */
final class AtLeast
	{
	public const NAME = 'at_least';

	/**
	 * The action's at_least: the seconds (a setting read now) and whether
	 * they are per step. Null when the action does not say it.
	 *
	 * @param array<string,mixed>      $action   the action's plan
	 * @param array<string,int|string> $settings the module's settings in use
	 * @return array{seconds:int,per_step:bool}|null
	 * @throws \LogicException a shape or a setting the upload check refuses
	 */
	public static function spec(array $action, array $settings): ?array
		{
		$said = $action['words'][self::NAME] ?? null;

		if ($said === null)
			{
			return null;
			}

		$groups = array_values((array) ($said['args'] ?? []));
		$g      = array_values((array) ($groups[0] ?? []));
		$per    = count($g) === 4 && ($g[2] ?? null) === 'per' && ($g[3] ?? null) === 'step';

		if (count($groups) !== 1 || !(count($g) === 2 || $per) || ($g[1] ?? null) !== 'seconds')
			{
			throw new \LogicException('`' . self::NAME . '` on `' . ($action['name'] ?? '') . '` is not of the shape the upload check accepts.');
			}

		if (is_int($g[0]))
			{
			$seconds = $g[0];
			}
		else
			{
			$name = (string) $g[0];

			if (!array_key_exists($name, $settings))
				{
				throw new \LogicException('`' . self::NAME . '` names the setting `' . $name . '`, which the module does not have in use.');
				}

			$seconds = (int) $settings[$name];
			}

		return ['seconds' => max(0, $seconds), 'per_step' => $per];
		}

	/**
	 * The plain message when $age seconds is too soon, or null.
	 *
	 * @param array{seconds:int,per_step:bool} $spec
	 * @param int $steps the steps all_steps_seen counted (for `per step`)
	 */
	public static function refusal(array $spec, int $age, int $steps): ?string
		{
		$need = $spec['per_step'] ? $spec['seconds'] * max(0, $steps) : $spec['seconds'];

		if ($age >= $need)
			{
			return null;
			}

		$left = $need - $age;

		return 'Too soon: this can be done ' . number_format($need) . ' ' . ($need === 1 ? 'second' : 'seconds')
			. ' after it was started. Wait ' . number_format($left) . ' more ' . ($left === 1 ? 'second' : 'seconds') . ', then try again.';
		}
	}
