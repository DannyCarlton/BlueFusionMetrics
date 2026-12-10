<?php
declare(strict_types=1);

namespace Bfm\Core\Import\ProjectPier;

/**
 * What an import would do (E1 Part 2): every ProjectPier row read becomes
 * something made, something left out (and why) or a line in the report.
 * Built by Planner; written out by Report (--check) and, from Part 3, carried
 * out by --import, so the two can never disagree.
 *
 * Keys name what would be made: "project:1", "group:<parent key>><path>"
 * (a parent project made from a "::" name, Danny 12-05), "milestone:3", "nomilestone:<project
 * key>" (Q6 A), "tasklist:4", "task:6", "message:1", "comment:5",
 * "folder:2", "file:1", "revision:1", "tag:<project key>:<name>",
 * "tickets:<project key>", "ticket:1", "ticketchange:1", "wiki:<project
 * key>", "wikipage:1", "wikirevision:1", "links:<project key>", "link:1".
 */
final class Plan
	{
	/** @var array<string, mixed> the source, the account, the acting Owner */
	public array $about = [];

	/** @var list<string> why --import would refuse (renamed roles and the like) */
	public array $stops = [];

	/** @var list<string> what needs someone's attention afterwards */
	public array $attention = [];

	/**
	 * People (Q4 A): one row per ProjectPier user.
	 *
	 * @var array<int, array<string, mixed>> ProjectPier user id => person
	 */
	public array $people = [];

	/**
	 * Projects to make, parents before children.
	 *
	 * @var array<string, array<string, mixed>> key => project
	 */
	public array $projects = [];

	/**
	 * Everything else to make, in the order it would be made.
	 *
	 * @var array<string, array<string, mixed>> key => thing
	 */
	public array $things = [];

	/** @var list<array{table:string, id:string, what:string, why:string}> */
	public array $leftOut = [];

	/** @var list<array{table:string, id:string, what:string, points:string}> rows pointing at something that is not there */
	public array $orphans = [];

	/** @var list<array{table:string, id:string, column:string, value:string, done:string}> */
	public array $badDates = [];

	/** @var list<array{table:string, id:string, project:string, what:string, text:string}> private things that cannot move (Q8 A) */
	public array $private = [];

	/** @var list<array{table:string, id:string, file:int, number:int, name:string, project:string, repository:string, bytes:int, why:string}> file versions the site's upload checks refuse (Q11 A; Part 6): also in leftOut */
	public array $refused = [];

	/** @var list<array{project:string, person:string, permissions:string, role:string}> (Q5 A) */
	public array $roles = [];

	/** @var list<array{table:string, id:string, column:string, done:string}> */
	public array $text = [];

	/** @var list<array{table:string, id:string, column:string, was:int, now:int}> text cut to the site's limits */
	public array $shortened = [];

	/** @var array<string, string> person ref ("user:<site id>", "new:<ProjectPier id>") => name shown */
	public array $names = [];

	/** @var array<string, int> table => rows read */
	public array $read = [];

	/** @var array<string, list<array<string, mixed>>> report-only tables (companies, log, time ...) => rows, written as CSVs */
	public array $reportOnly = [];

	/** @param array<string, mixed> $p */
	public function project(string $key, array $p): void
		{
		$this->projects[$key] = ['key' => $key] + $p;
		}

	/** @param array<string, mixed> $t */
	public function thing(string $key, string $kind, string $project, ?string $parent, string $title, array $t = []): void
		{
		$this->things[$key] = ['key' => $key, 'kind' => $kind, 'project' => $project, 'parent' => $parent, 'title' => $title] + $t;
		}

	public function leave(string $table, int|string $id, string $what, string $why): void
		{
		$this->leftOut[] = ['table' => $table, 'id' => (string) $id, 'what' => $what, 'why' => $why];
		}

	public function orphan(string $table, int|string $id, string $what, string $points): void
		{
		$this->orphans[] = ['table' => $table, 'id' => (string) $id, 'what' => $what, 'points' => $points];
		}

	/** @return array<string, int> kind => how many would be made (projects counted under 'project' and 'private project') */
	public function madeCounts(): array
		{
		$out = [];

		foreach ($this->projects as $p)
			{
			$k       = !empty($p['group']) ? 'group project' : ($p['private'] ? 'private project' : ($p['parent'] === null ? 'project' : 'sub-project'));
			$out[$k] = ($out[$k] ?? 0) + 1;
			}

		foreach ($this->things as $t)
			{
			$out[$t['kind']] = ($out[$t['kind']] ?? 0) + 1;
			}

		return $out;
		}

	/** @return list<array<string, mixed>> the things of one kind */
	public function ofKind(string $kind): array
		{
		return array_values(array_filter($this->things, static fn (array $t): bool => $t['kind'] === $kind));
		}
	}
