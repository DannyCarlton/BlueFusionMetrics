<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

/**
 * Whose rows of an `owned` module table a reader sees (M1 Part 10 step 19c;
 * LMS L4a A, P10-Q7 A, P10-Q8 A and the "regardless" list in
 * M1-P10-QUESTIONS-PROPOSED.md). The one rule in core: SheetHostBfm::scope()
 * turns its facts into the read condition every read of such a table meets,
 * and the "why" page says it in words (ModuleWhy, Part 13 step 23d), built
 * for the person the page is about from the same facts() and seesEvery().
 *
 * ---------------------------------------------------------------------------
 * THE RULE
 * ---------------------------------------------------------------------------
 * A row of an owned table belongs to one person (person_id, set by the site
 * on add, never changed). The reader sees:
 *
 *   their own rows;
 *   rows of people they are responsible for (user_links; links do not
 *     chain), in their own view too, not only while acting for them;
 *   every row, when they hold the table's "see all" (module.json
 *     tables.<t>.see_all), a module permission:
 *       a table with a `project` column: a project permission, held in the
 *         row's project. A row whose project is empty is seen only by its
 *         owner and those responsible for them (P10-Q7 A's con, accepted)
 *       a table with no `project` column: a site permission
 *     Left out, nobody sees another person's rows but those responsible.
 *
 * The reader is the person whose project rights apply (Permissions::
 * projectSubjectId, $reader in every sheet): the person acted for while the
 * switch is on. A site "see all" follows core's rule for site permissions,
 * asked about the person logged in (Permissions::can), so someone holding it
 * keeps it while acting for another.
 *
 * Everything else a read must meet (the account, the bin, the projects and
 * items the reader may see) is the host's own and comes on top: this rule
 * only ever narrows.
 *
 * WHAT A CHANGE REACHES (P10-Q8 A): exactly what this lets the reader see.
 * `rows any` on an owned table reaches any row the reader may see; `rows own`
 * only the reader's own (ModulePages check 5 and ModuleSave hold the owner).
 * The action's `allow` is the gate on top.
 *
 * ---------------------------------------------------------------------------
 * FACTS, NOT SQL
 * ---------------------------------------------------------------------------
 * facts() answers who: ['people' => the reader and those they are
 * responsible for, 'all' => every row (a site see_all held), 'projects' =>
 * the projects whose rows they all see (a project see_all held there)]. The
 * host writes the SQL from them and sees() answers one row from the same
 * facts, so the two cannot disagree (section AO runs both on one table).
 *
 * Built from closures (core/services.php hands in Permissions and
 * UserLinkStore), so the self-test can drive it with stand-ins. Answers are
 * kept for the request: a request belongs to one reader.
 *
 * Machinery: never on Deps.
 */
final class OwnerRule
	{
	/** @var array<string,array{people:list<int>,all:bool,projects:list<int>}> */
	private array $known = [];

	/**
	 * @param \Closure():?int             $reader         the reader's id; null for nobody (a visitor)
	 * @param \Closure(int):list<int>     $responsibleFor the people a person is responsible for (UserLinkStore)
	 * @param \Closure(string):bool       $canSite        whether the reader holds a site permission (Permissions::can)
	 * @param \Closure(string):list<int>  $projectsWith   of the projects the reader may see, those where they hold a
	 *                                                    project permission
	 */
	public function __construct(
		private readonly \Closure $reader,
		private readonly \Closure $responsibleFor,
		private readonly \Closure $canSite,
		private readonly \Closure $projectsWith,
	)
		{
		}

	/**
	 * Whose rows the reader sees in one owned table: its "see all"
	 * permission (null for none) and whether the table has a `project`
	 * column (which makes "see all" a project permission).
	 *
	 * @return array{people:list<int>,all:bool,projects:list<int>}
	 */
	public function facts(?string $seeAll, bool $project): array
		{
		$key = ($seeAll ?? '') . '|' . ($project ? 'p' : 's');

		if (isset($this->known[$key]))
			{
			return $this->known[$key];
			}

		$reader = ($this->reader)();

		if ($reader === null || $reader < 1)
			{
			return $this->known[$key] = ['people' => [], 'all' => false, 'projects' => []];
			}

		$people = self::ids(array_merge([$reader], ($this->responsibleFor)($reader)));
		$all    = false;
		$where  = [];

		if ($seeAll !== null && $seeAll !== '')
			{
			if ($project)
				{
				$where = self::ids(($this->projectsWith)($seeAll));
				}
			else
				{
				$all = ($this->canSite)($seeAll) === true;
				}
			}

		return $this->known[$key] = ['people' => $people, 'all' => $all, 'projects' => $where];
		}

	/**
	 * Whether facts() lets the reader see a row of this owner, in this
	 * project (null: the row has none, or the table has no project column).
	 * The host's SQL says the same (SheetHostBfm::scope()).
	 *
	 * @param array{people:list<int>,all:bool,projects:list<int>} $facts
	 */
	public static function sees(array $facts, int $owner, ?int $project): bool
		{
		$facts = self::checked($facts);

		return in_array($owner, $facts['people'], true) || self::seesEvery($facts, $project);
		}

	/**
	 * Whether facts() lets the reader see every row, whoever owns it, in
	 * this project (null: rows with no project, or a table with no project
	 * column): the "see all" half of sees(), which uses it, so the why page
	 * (Part 13 step 23d, P13-Q8 A) answers with the same rule as the reads.
	 *
	 * @param array{people:list<int>,all:bool,projects:list<int>} $facts
	 */
	public static function seesEvery(array $facts, ?int $project): bool
		{
		$facts = self::checked($facts);

		return $facts['all'] || ($project !== null && in_array($project, $facts['projects'], true));
		}

	/**
	 * Facts as facts() gives them, or a LogicException: a host handed
	 * anything else refuses the read rather than guess (a read condition
	 * that cannot be worked out never widens).
	 *
	 * @return array{people:list<int>,all:bool,projects:list<int>}
	 */
	public static function checked(mixed $facts): array
		{
		if (!is_array($facts) || array_keys($facts) !== ['people', 'all', 'projects'] || !is_bool($facts['all']))
			{
			throw new \LogicException('The owner rule gave back something other than people, all and projects.');
			}

		foreach (['people', 'projects'] as $list)
			{
			if (!is_array($facts[$list]) || !array_is_list($facts[$list]))
				{
				throw new \LogicException('The owner rule\'s `' . $list . '` is not a list.');
				}

			foreach ($facts[$list] as $id)
				{
				if (!is_int($id) || $id < 1)
					{
					throw new \LogicException('The owner rule\'s `' . $list . '` holds something other than an id.');
					}
				}
			}

		return $facts;
		}

	/**
	 * Whole, positive, each once, sorted.
	 *
	 * @param array<mixed> $ids
	 * @return list<int>
	 */
	private static function ids(array $ids): array
		{
		$out = [];

		foreach ($ids as $id)
			{
			$n = is_int($id) ? $id : (is_string($id) && preg_match('/\A[1-9][0-9]{0,18}\z/', $id) === 1 ? (int) $id : 0);

			if ($n > 0)
				{
				$out[$n] = $n;
				}
			}

		ksort($out);

		return array_values($out);
		}
	}
