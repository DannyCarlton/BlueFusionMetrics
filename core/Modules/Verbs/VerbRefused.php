<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Verbs;

/**
 * A save the site's words on an action refused (M1 Part 12 step 22d; the
 * "regardless" list of M1-P12-QUESTIONS-PROPOSED.md): nothing was written,
 * and the page is drawn again with every reason, in plain words, above the
 * form. Thrown inside the save's own step (ModuleSave), so the transaction
 * is rolled back with nothing in it.
 *
 * Not final since M2 Part 7 step 7a: OnceTaken is one, which the reaction
 * job tells apart (a reaction stopped by `once` is skipped quietly).
 */
class VerbRefused extends \RuntimeException
	{
	/** @param list<string> $reasons every reason, in the order the page shows them */
	public function __construct(public readonly array $reasons)
		{
		parent::__construct(implode(' ', $reasons));
		}
	}
