<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Verbs;

/**
 * An add refused by its action's `once` (M2 Part 7 step 7a; P7-Q5 A; see
 * Once): a row of the table already holds the same values in those columns.
 * Nothing was written. A VerbRefused, so a page draws the form again (422)
 * with the reason, and an import's step is rolled back whole; the reaction
 * job catches this one first and skips the entry quietly (ModuleReactionJob).
 */
final class OnceTaken extends VerbRefused
	{
	/**
	 * @param string       $table   the action's table
	 * @param list<string> $columns the columns `once` names, in order
	 */
	public function __construct(public readonly string $table, public readonly array $columns)
		{
		parent::__construct([Once::reason($columns)]);
		}
	}
