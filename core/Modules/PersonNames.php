<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

/**
 * Whose names a reader may be shown where a module row names a person (M2
 * Part 7, P7-Q1 A and P7-Q10 A). One rule, asked by the sheet filter
 * `|person` (SheetHostBfm, through core/services.php) and, for a table whose
 * module.json `shows` is a `person` column, by the "Put this in the bin?" page
 * (ModulePages) and the Bin page (ModuleBin):
 *
 *   the reader                   the person whose project rights apply
 *                                (Permissions::projectSubjectId): the
 *                                person acted for while the switch is on
 *   those they are responsible   user_links; links do not chain (OwnerRule's
 *   for                          rule)
 *   on a drawing for a project   everyone with a membership row of it, their
 *   whose members the reader     own or from a project above, a removed one
 *   may see (members.view)       included, and anyone who left it or a
 *                                project above (P7-Q13 A): exactly whom the
 *                                project's members page lists
 *                                (MembershipService::members and ::left)
 *
 * Anyone else, someone of another account, and nobody (a visitor) are not
 * listed. Built from closures (core/services.php hands in Permissions,
 * UserLinkStore, PermissionEngine and UserAccessStore), so a self-test can
 * drive it with stand-ins. Answers are kept for the request, one list for
 * each project asked about: a request belongs to one reader.
 *
 * Machinery: never on Deps.
 */
final class PersonNames
	{
	/** @var array<int,array<int,string>> by project (0: none), then person */
	private array $known = [];

	/**
	 * @param \Closure():?int              $reader         the reader's id; null for nobody (a visitor)
	 * @param \Closure(int):list<int>      $responsibleFor the people a person is responsible for (UserLinkStore)
	 * @param \Closure(int):bool           $seesMembers    whether the reader may see this project and its members page
	 *                                                     (members.view there)
	 * @param \Closure(int,int):bool       $isMember       whether this person has a membership row of this project,
	 *                                                     their own or from a project above, removed or not
	 *                                                     (PermissionEngine::membership), or left it
	 *                                                     (PermissionEngine::leftFrom)
	 * @param \Closure():list<array{id:int,name:string}> $everyone everyone in the account (UserAccessStore::everyone)
	 */
	public function __construct(
		private readonly \Closure $reader,
		private readonly \Closure $responsibleFor,
		private readonly \Closure $seesMembers,
		private readonly \Closure $isMember,
		private readonly \Closure $everyone,
	)
		{
		}

	/**
	 * The names the reader may be shown on a drawing for $project (null: a
	 * drawing for no project), by person.
	 *
	 * @return array<int,string>
	 */
	public function forProject(?int $project): array
		{
		$project = $project !== null && $project > 0 ? $project : null;
		$key     = $project ?? 0;

		if (isset($this->known[$key]))
			{
			return $this->known[$key];
			}

		$who = ($this->reader)();

		if (!is_int($who) || $who < 1)
			{
			return $this->known[$key] = [];
			}

		$may = [$who => true];

		foreach (($this->responsibleFor)($who) as $id)
			{
			$may[(int) $id] = true;
			}

		$members = $project !== null && ($this->seesMembers)($project) === true;
		$out     = [];

		foreach (($this->everyone)() as $person)
			{
			$id = (int) $person['id'];

			if (isset($may[$id]) || ($members && ($this->isMember)($id, $project) === true))
				{
				$out[$id] = (string) $person['name'];
				}
			}

		return $this->known[$key] = $out;
		}

	/** The person's name when the reader may be shown it on a drawing for $project, else null. */
	public function name(int $person, ?int $project): ?string
		{
		return $person > 0 ? ($this->forProject($project)[$person] ?? null) : null;
		}
	}
