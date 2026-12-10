<?php
declare(strict_types=1);

namespace Bfm\Core\Import\ProjectPier;

use Bfm\Core\Auth\LoginName;
use Bfm\Core\Files\FileName;
use Bfm\Core\Tags\TagName;
use Bfm\Core\Tags\TagService;
use Bfm\Core\Text\Markdown;

/**
 * Reads a whole ProjectPier database into a Plan (E1 Part 2): every row
 * becomes something to make, something left out with why, or a report line.
 * Writes nothing anywhere. The rules are E1-QUESTIONS-PROPOSED.md's answers
 * (all A): people Q4, roles Q5, items Q6, messages Q7, private things Q8,
 * anonymous comments Q9, the log Q10, files Q11, the plugins Q12.
 */
final class Planner
	{
	/** The site's limits (the stores' columns and the services' checks). */
	public const PROJECT_NAME_MAX = 150;
	public const TITLE_MAX        = 250;
	public const FOLDER_NAME_MAX  = 100;
	public const FOLDER_DEPTH_MAX = 15;
	public const PERSON_NAME_MAX  = 100;
	public const TEXT_MAX         = Markdown::MAX_LENGTH;

	/** Characters kept free in a thing's text for each attachment line (Importer::attachLine() stays within it). */
	public const ATTACH_ROOM      = 700;

	/** ProjectPier's kinds of thing (rel_object_manager) the import knows. */
	private const MANAGERS = [
		'ProjectMessages'   => 'message',
		'ProjectMilestones' => 'milestone',
		'ProjectTaskLists'  => 'tasklist',
		'ProjectTasks'      => 'task',
		'ProjectFiles'      => 'file',
		'ProjectTickets'    => 'ticket',
		];

	/** Roles from strongest down (Q5 A). */
	private const ROLE_RANK = ['lead' => 4, 'contributor' => 3, 'commenter' => 2, 'viewer' => 1];

	private Plan $plan;

	/** @var array<int, array<string, ?string>> ProjectPier rows by id, per table */
	private array $byId = [];

	/** @var array<int, string> ProjectPier user id => person ref ("user:<site id>" or "new:<pp id>") */
	private array $refOf = [];

	/** @var array<string, string> person ref => name shown */
	private array $refName = [];

	/** @var array<int, true> users of the owner company */
	private array $ownerStaff = [];

	/** @var array<string, string> made thing key => its project key */
	private array $placed = [];

	/** Items for someone who was not a member of the item's project (Part 4). */
	private int $outsideAssignees = 0;

	/** @var array<string, true> "<project key>|<parent key>|<name's fold>" => taken: folder and file names in one place (Q3 B: unique there, letter case and accents aside) */
	private array $taken = [];

	/**
	 * @param ?FileMaker $files the site's upload checks for this account
	 *        (E1 Part 6): each file version is judged as an upload would be,
	 *        and one the site would refuse is left out (with why) in the plan
	 *        itself, so --check and --import agree. Null: not judged (a plan
	 *        read without the site's file rules; --import then fails a project
	 *        whose file the site refuses)
	 * @param ?string $me --me (Danny 12-07, E1 decisions item 1 A): the login
	 *        of the ProjectPier user who is the person running the import,
	 *        the account's first Owner. That user joins as the Owner, so
	 *        their memberships, roles and everything they wrote are the
	 *        Owner's, and no second person is made for them. A login no
	 *        ProjectPier user has stops the import. Null: no one is
	 */
	public function __construct(
		private readonly Source $src,
		private readonly SiteFacts $site,
		private readonly string $now,
		private readonly ?FileMaker $files = null,
		private readonly ?string $me = null,
	)
		{
		}

	public function build(): Plan
		{
		$this->plan        = new Plan();
		$this->plan->stops = $this->site->stops;

		foreach ($this->src->tables() as $t)
			{
			$this->plan->read[$t] = $this->src->count($t);
			}

		$this->about();
		$this->earlierImport();
		$this->people();
		$this->projects();
		$this->items();
		$this->messages();
		$this->tickets();
		$this->files();
		$this->wiki();
		$this->links();
		$this->comments();
		$this->tags();
		$this->attachments();
		$this->reportOnly();
		$this->levels();
		$this->keptOut();

		$this->ownerRef();
		$this->plan->text  = $this->src->textNotes();
		$this->plan->names = $this->refName;

		return $this->plan;
		}

	// ------------------------------------------------------------ the source

	private function about(): void
		{
		$charsets = [];

		foreach ($this->src->tableCharsets() as $cs)
			{
			$charsets[$cs] = ($charsets[$cs] ?? 0) + 1;
			}

		$owners = [];

		foreach ($this->rowsById('companies') as $id => $c)
			{
			if ((int) ($c['client_of_id'] ?? 0) === 0)
				{
				$owners[] = $id;
				}
			}

		sort($owners);
		$ownerCompany = $owners[0] ?? null;

		if (count($owners) > 1)
			{
			$this->plan->attention[] = 'ProjectPier has ' . count($owners) . ' companies that are no one\'s client (ids ' . implode(', ', $owners)
				. '); the first, ' . $this->companyName($ownerCompany) . ', is taken as the owner company (people.csv).';
			}

		$this->plan->about = [
			'source'        => $this->src->identity(),
			'version'       => $this->src->version() === '0.8.6' ? '0.8.6 (people\'s names in users)' : '0.8.8 to 0.9.0-dev (people\'s names in contacts)',
			'storage'       => $this->src->storage(),
			'upload'        => $this->src->uploadDir(),
			'charsets'      => $charsets,
			'missing'       => $this->src->missingColumns(),
			'plugins'       => array_values(array_intersect(Source::PLUGIN_TABLES, $this->src->tables())),
			'owner_company' => $ownerCompany === null ? null : ['id' => $ownerCompany, 'name' => $this->companyName($ownerCompany)],
			'account'       => $this->site->account,
			'owner'         => $this->site->owner,
			'host'          => $this->site->host,
			'checked_at'    => $this->now,
			];
		}

	/**
	 * Q13 A: refused while the account holds projects from an earlier import
	 * of the same database, the bin included. Listed by name, so the Owner
	 * knows what to put in the bin and empty.
	 */
	private function earlierImport(): void
		{
		$here = [];

		foreach ($this->site->imported['projects'] as $id => $from)
			{
			if (SiteFacts::sameSource($from, $this->src->identity()))
				{
				$here[] = $from['name'] . ' (#' . $id . ($from['binned'] ? ', in the bin' : '') . ')';
				}
			}

		if ($here !== [])
			{
			$this->plan->stops[] = count($here) . ' ' . (count($here) === 1 ? 'project' : 'projects') . ' from an earlier import of this ProjectPier database '
				. (count($here) === 1 ? 'is' : 'are') . ' still here: ' . implode(', ', $here) . '. Importing again would make every project twice.'
				. ' To import again, delete each top-level one (its sub-projects go with it), then on the Bin page "Delete for good..." each, or wait for the bin to empty itself; then run --check again.';
			}
		}

	// ---------------------------------------------------------------- people

	private function people(): void
		{
		$contacts = [];

		if ($this->src->version() === '0.8.8')
			{
			foreach ($this->src->rows('contacts') as $c)
				{
				$uid = (int) ($c['user_id'] ?? 0);

				if ($uid > 0 && !isset($contacts[$uid]))
					{
					$contacts[$uid] = $c;
					}
				}
			}

		$ownerCompany = $this->plan->about['owner_company']['id'] ?? null;

		// The site's people, to match by email (Q4 A) and keep logins apart.
		$byMail = [];
		$taken  = [];

		foreach ($this->site->people as $p)
			{
			$taken[$p['login']] = true;

			if ($p['contact'] !== null && $p['contact'] !== '')
				{
				$byMail[mb_strtolower(trim($p['contact']), 'UTF-8')][] = $p;
				}
			}

		foreach ($this->site->people as $p)
			{
			// A login shaped like the address also matches, after any contact.
			$byMail[$p['login']][] = $p;
			}

		$madeMail = [];

		// People an earlier import of this database made (and still here).
		$earlier = [];

		foreach ($this->site->imported['people'] as $siteId => $from)
			{
			if (SiteFacts::sameSource($from, $this->src->identity()))
				{
				$earlier[$from['pp']] = $siteId;
				}
			}

		$siteById = [];

		foreach ($this->site->people as $p)
			{
			$siteById[$p['id']] = $p;
			}

		$meId = $this->meUser($siteById);

		foreach ($this->src->rows('users') as $u)
			{
			$id      = (int) $u['id'];
			$info    = $this->src->version() === '0.8.8' ? ($contacts[$id] ?? []) : $u;
			$company = (int) ($info['company_id'] ?? 0);
			$name    = $this->personName($u, $info);
			$email   = mb_strtolower(trim((string) ($u['email'] ?? '')), 'UTF-8');
			$tz      = isset($info['timezone']) && $info['timezone'] !== null ? (float) $info['timezone'] : null;
			$notes   = [];

			if ($ownerCompany !== null && $company === $ownerCompany)
				{
				$this->ownerStaff[$id] = true;
				}

			$row = [
				'pp_id'        => $id,
				'pp_login'     => (string) $u['username'],
				'email'        => $email,
				'name'         => $name,
				'company'      => $company === 0 ? '' : $this->companyName($company),
				'owner_staff'  => isset($this->ownerStaff[$id]),
				'admin'        => (int) ($u['is_admin'] ?? 0) === 1,
				'pp_timezone'  => $tz,
				'site_role'    => (int) ($u['is_admin'] ?? 0) === 1 ? 'admin' : 'member',
				];

			$match = $email === '' ? [] : ($byMail[$email] ?? []);

			// One an earlier import of this database made is that person
			// again, whatever their address is now (Q13 A: an import put in
			// the bin and emptied runs again without making people twice).
			if (isset($earlier[$id], $siteById[$earlier[$id]]))
				{
				$match   = [$siteById[$earlier[$id]]];
				$notes[] = 'made by an earlier import of this database';
				}

			// --me: this ProjectPier user is the Owner running the import,
			// whatever the addresses say (decisions item 1 A).
			if ($id === $meId)
				{
				$owner   = $this->site->owner;
				$match   = [$siteById[$owner['id']] ?? ['id' => $owner['id'], 'login' => $owner['login'], 'name' => $owner['name'], 'contact' => null, 'active' => true]];
				$notes   = array_values(array_filter($notes, static fn (string $n): bool => !str_starts_with($n, 'made by an earlier import')));
				$notes[] = 'you (--me): the account\'s first Owner, who runs the import';

				if (isset($earlier[$id]) && $earlier[$id] !== $owner['id'])
					{
					$notes[] = 'an earlier import made #' . $earlier[$id] . ' for this ProjectPier user; this import uses you instead';
					}
				}

			if ($match !== [])
				{
				$p = $match[0];

				if (count(array_unique(array_column($match, 'id'))) > 1)
					{
					$notes[] = 'the address belongs to ' . count(array_unique(array_column($match, 'id'))) . ' people here; the first (#' . $p['id'] . ') is used';
					}

				if (!$p['active'])
					{
					$notes[] = 'that person is switched off here';
					}

				$ref                 = 'user:' . $p['id'];
				$this->refOf[$id]    = $ref;
				$this->refName[$ref] = $p['name'];
				$this->plan->people[$id] = $row + ['action' => 'join', 'ref' => $ref, 'site_id' => $p['id'], 'login' => $p['login'], 'site_name' => $p['name'],
					'contact' => $p['contact'], 'zone' => '', 'notes' => $notes, 'me' => $id === $meId];
				continue;
				}

			[$login, $numbered] = $this->newLogin((string) $u['username'], $taken);
			$taken[$login] = true;
			$contact = $email;

			if ($email === '')
				{
				$notes[] = 'no email in ProjectPier: give a contact address on People before sending the invitation';
				$this->plan->attention[] = 'ProjectPier user ' . $u['username'] . ' (' . $name . ') has no email: on People, give a contact address before sending the invitation.';
				}
			elseif (isset($madeMail[$email]))
				{
				$notes[]  = 'shares the email ' . $email . ' with ProjectPier user ' . $madeMail[$email] . ', who gets it: made with no contact address';
				$contact  = '';
				$this->plan->attention[] = 'ProjectPier users ' . $madeMail[$email] . ' and ' . $u['username'] . ' share the email ' . $email
					. ': ' . $u['username'] . ' is made with no contact address; give one on People before sending the invitation.';
				}
			elseif (!str_contains($email, '@'))
				{
				$notes[] = 'its email "' . $email . '" is not an address: made with no contact address';
				$contact = '';
				}
			else
				{
				$madeMail[$email] = (string) $u['username'];
				}

			if ($numbered)
				{
				$notes[] = 'the login ' . $this->loginLocal((string) $u['username']) . '@' . $this->loginHost() . ' is taken here: numbered';
				}

			$zone = $this->zoneNote($tz);

			$ref                 = 'new:' . $id;
			$this->refOf[$id]    = $ref;
			$this->refName[$ref] = $name;
			$this->plan->people[$id] = $row + ['action' => 'make', 'ref' => $ref, 'site_id' => null, 'login' => $login, 'site_name' => $name,
				'contact' => $contact === '' ? null : $contact, 'zone' => $zone, 'notes' => $notes, 'me' => false];
			}

		$zones = array_filter($this->plan->people, static fn (array $p): bool => $p['action'] === 'make' && str_starts_with($p['zone'], 'set'));

		if ($zones !== [])
			{
			$this->plan->attention[] = count($zones) . ' imported ' . (count($zones) === 1 ? 'person was' : 'people were')
				. ' in a time zone other than the account\'s (' . $this->site->account['timezone'] . '): ' . (count($zones) === 1 ? 'they' : 'each')
				. ' can set their own on Your account (people.csv says who).';
			}

		$this->plan->reportOnly['companies'] = array_values($this->rowsById('companies'));

		$cs = [];

		foreach ($this->src->version() === '0.8.8' ? $this->src->rows('contacts') : [] as $c)
			{
			$cs[] = $c + ['company' => $this->companyName((int) ($c['company_id'] ?? 0)), 'has_login' => (int) ($c['user_id'] ?? 0) > 0 ? 'yes' : 'no'];
			}

		$this->plan->reportOnly['contacts'] = $cs;
		}

	/**
	 * The ProjectPier user --me names, or null (none given, or none found:
	 * then a stop). Logins are matched exactly, else ignoring letter case
	 * when only one matches that way. Records --me in the plan's about, so
	 * --import can tell a check made with another --me (CheckRecord).
	 *
	 * @param array<int, array<string, mixed>> $siteById
	 */
	private function meUser(array $siteById): ?int
		{
		$this->plan->about['me']          = $this->me ?? '';
		$this->plan->about['me_owner_id'] = $this->site->owner['id'];

		if ($this->me === null)
			{
			return null;
			}

		$exact = [];
		$fold  = [];
		$all   = [];

		foreach ($this->src->rows('users') as $u)
			{
			$login = (string) $u['username'];
			$all[] = $login;

			if ($login === $this->me)
				{
				$exact[] = (int) $u['id'];
				}
			elseif (mb_strtolower($login, 'UTF-8') === mb_strtolower($this->me, 'UTF-8'))
				{
				$fold[] = (int) $u['id'];
				}
			}

		$found = $exact !== [] ? $exact[0] : (count($fold) === 1 ? $fold[0] : null);

		if ($found === null)
			{
			sort($all);
			$this->plan->stops[] = '--me=' . $this->me . ' names no ProjectPier user' . (count($fold) > 1 ? ' (several differ from it only in letter case)' : '')
				. '. ProjectPier\'s logins: ' . implode(', ', array_slice($all, 0, 20)) . (count($all) > 20 ? ' and ' . (count($all) - 20) . ' more' : '') . '.';

			return null;
			}

		return $found;
		}

	/** @param array<string, ?string> $u @param array<string, ?string> $info */
	private function personName(array $u, array $info): string
		{
		$name = trim((string) ($info['display_name'] ?? ''));

		if ($name === '')
			{
			$name = trim(trim((string) ($info['first_name'] ?? '')) . ' ' . trim((string) ($info['last_name'] ?? '')));
			}

		if ($name === '')
			{
			$name = (string) $u['username'];
			}

		$name = trim((string) preg_replace('/[\s\x00-\x1f\x7f]+/u', ' ', $name));

		return $this->cut('users', (string) $u['id'], 'name', $name === '' ? 'ProjectPier user ' . $u['id'] : $name, self::PERSON_NAME_MAX);
		}

	/**
	 * A login name for someone made (Q4 A): ProjectPier's login, then @ and
	 * the site's host name (site logins are shaped like an email address);
	 * one already shaped like an address is kept. A taken one is numbered.
	 *
	 * @param array<string, true> $taken
	 * @return array{0:string, 1:bool} the login, and whether it was numbered
	 */
	private function newLogin(string $ppLogin, array $taken): array
		{
		$whole = LoginName::normalize($ppLogin);

		if (str_contains($whole, '@') && LoginName::isValid($whole) && !isset($taken[$whole]))
			{
			return [$whole, false];
			}

		$local = $this->loginLocal($ppLogin);
		$host  = $this->loginHost();

		for ($n = 1; ; $n++)
			{
			$try = ($n === 1 ? $local : mb_substr($local, 0, 60, 'UTF-8') . $n) . '@' . $host;

			if (!isset($taken[$try]))
				{
				return [$try, $n > 1];
				}
			}
		}

	private function loginLocal(string $ppLogin): string
		{
		$local = LoginName::normalize($ppLogin);
		$local = (string) preg_replace('/[\s@<>"\'\\\\]+/u', '-', $local);
		$local = trim($local, '-.');

		return mb_substr($local === '' ? 'person' : $local, 0, 64, 'UTF-8');
		}

	private function loginHost(): string
		{
		$h = $this->site->host;

		return LoginName::isValid('a@' . $h) ? $h : 'projectpier.import';
		}

	/**
	 * Q4 A: a time zone where one is clear. Every imported person inherits
	 * the account's zone; one whose ProjectPier offset matches neither its
	 * winter nor its summer offset is listed to set their own.
	 */
	private function zoneNote(?float $hours): string
		{
		// 0 is also ProjectPier's "never set".
		if ($hours === null || abs($hours) < 0.001)
			{
			return 'the account\'s';
			}

		try
			{
			$zone = new \DateTimeZone($this->site->account['timezone']);
			}
		catch (\Exception)
			{
			$zone = new \DateTimeZone('UTC');
			}

		$year = (int) gmdate('Y');
		$offs = [];

		foreach (['-01-15', '-07-15'] as $md)
			{
			$offs[] = $zone->getOffset(new \DateTimeImmutable($year . $md . ' 12:00:00', new \DateTimeZone('UTC'))) / 3600;
			}

		foreach ($offs as $o)
			{
			if (abs($hours - $o) < 0.001)
				{
				return 'the account\'s';
				}
			}

		return 'set their own: ProjectPier had UTC' . ($hours >= 0 ? '+' : '') . rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.');
		}

	// -------------------------------------------------------------- projects

	private function projects(): void
		{
		$projects = $this->rowsById('projects');

		// Parents before children; a parent that is not there (or a circle)
		// makes the project a top-level one.
		$order = [];
		$seen  = [];
		$visit = function (int $id, array $path) use (&$visit, &$order, &$seen, $projects): void
			{
			if (isset($seen[$id]))
				{
				return;
				}

			$parent = (int) ($projects[$id]['parent_id'] ?? 0);

			if ($parent !== 0 && isset($projects[$parent]) && !isset($path[$parent]))
				{
				$visit($parent, $path + [$id => true]);
				}

			$seen[$id] = true;
			$order[]   = $id;
			};

		foreach (array_keys($projects) as $id)
			{
			$visit($id, []);
			}

		$perms   = $this->permissions();
		$members = [];

		foreach ($this->src->rows('project_users') as $m)
			{
			$p = (int) $m['project_id'];
			$u = (int) $m['user_id'];

			if (!isset($projects[$p]))
				{
				$this->plan->orphan('project_users', $p . '/' . $u, 'membership of user ' . $u, 'project ' . $p . ', which is not there');
				continue;
				}

			if (!isset($this->refOf[$u]))
				{
				$this->plan->orphan('project_users', $p . '/' . $u, 'membership in ' . $this->name($projects[$p]['name']), 'user ' . $u . ', who is not there');
				continue;
				}

			$held = $perms[$p][$u] ?? [];
			$role = $this->roleFor($held);
			$ref  = $this->refOf[$u];

			if (!isset($members[$p][$ref]) || self::ROLE_RANK[$role] > self::ROLE_RANK[$members[$p][$ref]])
				{
				$members[$p][$ref] = $role;
				}

			$this->plan->roles[] = ['project' => $this->name($projects[$p]['name']), 'person' => $this->plan->people[$u]['name'] . ' (' . $this->plan->people[$u]['pp_login'] . ')',
				'permissions' => $held === [] ? '(none)' : implode(', ', $held), 'role' => ucfirst($role), 'pp_user' => $u, 'pp_project' => $p];
			}

		foreach ($order as $id)
			{
			$p      = $projects[$id];
			$parent = (int) ($p['parent_id'] ?? 0);

			if ($parent !== 0 && !isset($projects[$parent]))
				{
				$this->plan->orphan('projects', $id, $this->name($p['name']), 'parent project ' . $parent . ', which is not there: made at the top');
				$parent = 0;
				}
			elseif ($parent !== 0 && !isset($this->plan->projects['project:' . $parent]))
				{
				$this->plan->orphan('projects', $id, $this->name($p['name']), 'parent project ' . $parent . ', in a circle of parents: made at the top');
				$parent = 0;
				}

			$made  = $this->madeDate('projects', $id, $p['created_on'] ?? null, null, 'the import\'s time');
			$above = $parent === 0 ? null : 'project:' . $parent;

			// Danny 12-05: a name with "::" ("Fiction::Sci Fi::The Talisman")
			// is a path: each part before the last a parent project (made
			// once, shared by every name that starts the same, under the
			// ProjectPier parent if any), the last part the project's name.
			$parts = array_values(array_filter(array_map(fn (string $x): string => $this->name($x), explode('::', (string) $p['name'])),
				static fn (string $x): bool => $x !== ''));

			if (count($parts) > 1)
				{
				$under = $above;

				foreach (array_slice($parts, 0, -1) as $n => $part)
					{
					$above = $this->group($under, $above, array_slice($parts, 0, $n + 1), $made, (string) $id);
					}

				$whole = end($parts);
				}
			else
				{
				// One part (a name like "Quick Lists::"), or none.
				$whole = $parts[0] ?? $this->name($p['name']);
				}

			$name = $this->cut('projects', (string) $id, 'name', $whole ?: 'Project ' . $id, self::PROJECT_NAME_MAX);

			$this->plan->project('project:' . $id, [
				'pp_id'            => $id,
				'name'             => $name,
				'pp_name'          => (string) $p['name'],
				'parent'           => $above,
				'private'          => false,
				'description'      => (string) ($p['description'] ?? ''),
				'show_description' => (int) ($p['show_description_in_overview'] ?? 0) === 1,
				'priority'         => (int) ($p['priority'] ?? 0),
				'done_on'          => $this->date('projects', $id, 'completed_on', $p['completed_on'] ?? null),
				'done_by'          => $this->ref($p['completed_by_id'] ?? null),
				'created_on'       => $made,
				'created_by'       => $this->ref($p['created_by_id'] ?? null),
				'members'          => $members[$id] ?? [],
				'levels'           => [],
				]);
			}
		}

	/**
	 * A parent project made from the start of "::" names (Danny 12-05): one
	 * per path under one parent, no members of its own (Owners see it; its
	 * sub-projects keep their own members), made when its first project was.
	 *
	 * Keyed by the ProjectPier parent ($under) and the whole path in small
	 * letters: "group:>fiction::sci fi", "group:project:1>phases".
	 *
	 * @param list<string> $path the parts so far
	 */
	private function group(?string $under, ?string $parent, array $path, string $made, string $forId): string
		{
		$key = 'group:' . ($under ?? '') . '>' . mb_strtolower(implode('::', $path), 'UTF-8');

		if (!isset($this->plan->projects[$key]))
			{
			$this->plan->project($key, [
				'pp_id'            => null,
				'name'             => $this->cut('projects', $forId, 'name (a part before "::")', (string) end($path), self::PROJECT_NAME_MAX),
				'pp_name'          => implode('::', $path),
				'parent'           => $parent,
				'private'          => false,
				'group'            => true,
				'description'      => '',
				'show_description' => false,
				'priority'         => 0,
				'done_on'          => null,
				'done_by'          => null,
				'created_on'       => $made,
				'created_by'       => null,
				'members'          => [],
				'levels'           => [],
				]);
			}

		return $key;
		}

	/**
	 * Who holds what in each project: [project][user] => list of
	 * "source permission", from project_user_permissions or, on older
	 * databases, project_users' can_ columns.
	 *
	 * @return array<int, array<int, list<string>>>
	 */
	private function permissions(): array
		{
		$out = [];

		if ($this->src->has('project_user_permissions'))
			{
			$names = [];

			foreach ($this->src->rows('permissions') as $p)
				{
				$names[(int) $p['id']] = trim((string) $p['source'] . ' ' . (string) $p['permission']);
				}

			foreach ($this->src->rows('project_user_permissions') as $r)
				{
				$out[(int) $r['project_id']][(int) $r['user_id']][] = $names[(int) $r['permission_id']] ?? 'permission ' . $r['permission_id'];
				}
			}

		$cols = $this->src->permissionColumns();

		if ($cols !== [])
			{
			foreach ($this->src->rows('project_users') as $r)
				{
				foreach ($cols as $c => [$source, $perm])
					{
					if ((int) ($r[$c] ?? 0) === 1)
						{
						$out[(int) $r['project_id']][(int) $r['user_id']][] = $source . ' ' . $perm;
						}
					}
				}
			}

		foreach ($out as &$users)
			{
			foreach ($users as &$held)
				{
				$held = array_values(array_unique($held));
				sort($held);
				}
			}

		return $out;
		}

	/**
	 * Q5 A: manage on milestones, task lists, messages or the project: Lead;
	 * any other manage, or upload: Contributor; anything else held:
	 * Commenter; nothing held: Viewer.
	 *
	 * @param list<string> $held
	 */
	private function roleFor(array $held): string
		{
		$role = $held === [] ? 'viewer' : 'commenter';

		foreach ($held as $h)
			{
			[$source, $perm] = array_pad(explode(' ', $h, 2), 2, '');

			if ($perm === 'manage' && in_array($source, ['milestones', 'tasks', 'messages', 'projects', 'project'], true))
				{
				return 'lead';
				}

			if ($perm === 'manage' || $perm === 'upload')
				{
				$role = 'contributor';
				}
			}

		return $role;
		}

	/**
	 * Where a thing of ProjectPier project $p goes: always the project
	 * itself. Danny 12-05 (in place of Q8 A, after the first real databases
	 * marked every task list private on sites with no clients): private
	 * marks are ignored; a thing marked private is imported like the rest
	 * and listed in private.csv.
	 */
	private function place(int $p, bool $private): string
		{
		return 'project:' . $p;
		}

	/** Lists a thing ProjectPier marked private, imported like the rest (private.csv). */
	private function markedPrivate(array $row, string $table, int|string $id, string $pk, string $what): void
		{
		if ((int) ($row['is_private'] ?? 0) === 1)
			{
			$this->plan->private[] = ['table' => $table, 'id' => (string) $id, 'project' => $this->plan->projects[$pk]['name'], 'what' => $what, 'text' => ''];
			}
		}

	// ----------------------------------------------------------------- items

	private function items(): void
		{
		$projects   = $this->rowsById('projects');
		$milestones = $this->rowsById('project_milestones');
		$lists      = $this->rowsById('project_task_lists');

		foreach ($milestones as $id => $m)
			{
			$p = (int) $m['project_id'];

			if (!isset($projects[$p]))
				{
				$this->plan->orphan('project_milestones', $id, $this->name($m['name']), 'project ' . $p . ', which is not there');
				continue;
				}

			$pk    = $this->place($p, (int) $m['is_private'] === 1);
			$notes = trim((string) ($m['description'] ?? ''));

			if ((int) ($m['goal'] ?? 0) > 0)
				{
				$notes .= ($notes === '' ? '' : "\n\n") . 'Goal: ' . (int) $m['goal'] . '%';
				}

			$this->markedPrivate($m, 'project_milestones', $id, $pk, 'milestone "' . $this->name($m['name']) . '"');
			$this->item('milestone:' . $id, $pk, null, 'project_milestones', $id, (string) $m['name'], $notes, $m, [
				'due'      => $this->date('project_milestones', $id, 'due_date', $m['due_date'] ?? null),
				'assignee' => $this->assignee('project_milestones', $id, $m['assigned_to_user_id'] ?? null),
				]);
			}

		foreach ($lists as $id => $l)
			{
			$p = (int) $l['project_id'];

			if (!isset($projects[$p]))
				{
				$this->plan->orphan('project_task_lists', $id, $this->name($l['name']), 'project ' . $p . ', which is not there');
				continue;
				}

			$mid   = (int) ($l['milestone_id'] ?? 0);
			$notes = trim((string) ($l['description'] ?? ''));

			if ($mid !== 0 && !isset($this->plan->things['milestone:' . $mid]))
				{
				$this->plan->orphan('project_task_lists', $id, $this->name($l['name']), 'milestone ' . $mid . ', which is not there: put under "Without a milestone"');
				$mid = 0;
				}

			$pk = $this->place($p, false);

			foreach ([['Priority', 'priority'], ['Score', 'score']] as [$label, $col])
				{
				if ((int) ($l[$col] ?? 0) > 0)
					{
					$notes .= ($notes === '' ? '' : "\n\n") . $label . ': ' . (int) $l[$col];
					}
				}

			$this->markedPrivate($l, 'project_task_lists', $id, $pk, 'task list "' . $this->name($l['name']) . '"');
			$this->item('tasklist:' . $id, $pk, $mid === 0 ? '?nomilestone' : 'milestone:' . $mid, 'project_task_lists', $id, (string) $l['name'], $notes, $l, [
				'start' => $this->date('project_task_lists', $id, 'start_date', $l['start_date'] ?? null),
				'due'   => $this->date('project_task_lists', $id, 'due_date', $l['due_date'] ?? null),
				'order' => (int) ($l['order'] ?? 0),
				]);
			}

		$tasks = $this->src->rows('project_tasks');
		usort($tasks, static fn (array $a, array $b): int => [(int) $a['task_list_id'], (int) ($a['order'] ?? 0), (int) $a['id']]
			<=> [(int) $b['task_list_id'], (int) ($b['order'] ?? 0), (int) $b['id']]);

		foreach ($tasks as $t)
			{
			$id   = (int) $t['id'];
			$list = (int) ($t['task_list_id'] ?? 0);
			$text = trim((string) ($t['text'] ?? ''));

			if (!isset($lists[$list]))
				{
				$this->plan->orphan('project_tasks', $id, $this->short($text), 'task list ' . $list . ', which is not there');
				continue;
				}

			if (!isset($this->plan->things['tasklist:' . $list]))
				{
				$this->plan->leave('project_tasks', $id, $this->short($text), 'its task list (' . $list . ') is not imported');
				continue;
				}

			// The first line is the title; the whole text goes in the notes
			// when it is longer than that.
			$first = trim((string) strtok($text, "\n"));
			$title = $first === '' ? 'Task ' . $id : $first;
			$notes = $text !== $title || mb_strlen($title, 'UTF-8') > self::TITLE_MAX ? $text : '';

			$this->item('task:' . $id, $this->placed['tasklist:' . $list], 'tasklist:' . $list, 'project_tasks', $id, $title, $notes, $t, [
				'start'    => $this->date('project_tasks', $id, 'start_date', $t['start_date'] ?? null),
				'due'      => $this->date('project_tasks', $id, 'due_date', $t['due_date'] ?? null),
				'assignee' => $this->assignee('project_tasks', $id, $t['assigned_to_user_id'] ?? null),
				'order'    => (int) ($t['order'] ?? 0),
				]);
			}

		if ($this->outsideAssignees > 0)
			{
			$this->plan->attention[] = $this->outsideAssignees . ' ' . ($this->outsideAssignees === 1 ? 'item is' : 'items are') . ' for someone who was not a member'
				. ' of its project in ProjectPier: kept as it was. The project\'s items page shows "(no longer a member)" after the name and lists each under'
				. ' "Needs a new assignee" (made.csv, "not a member").';
			}
		}

	/**
	 * One item. $parent '?nomilestone' means "the project's 'Without a
	 * milestone' item, if the project has milestones" (settled in levels()).
	 *
	 * @param array<string, ?string> $row
	 * @param array<string, mixed> $more
	 */
	private function item(string $key, string $pk, ?string $parent, string $table, int $id, string $title, string $notes, array $row, array $more): void
		{
		$title = trim((string) preg_replace('/\s+/u', ' ', $title));
		$title = $this->cut($table, (string) $id, 'title', $title === '' ? 'Untitled ' . $id : $title, self::TITLE_MAX);
		$notes = $this->text($table, (string) $id, 'notes', $notes);
		$fall  = $parent !== null && isset($this->plan->things[$parent]) ? $this->plan->things[$parent]['created_on'] : $this->plan->projects[$pk]['created_on'];

		// The site holds a start day and a due day (no time) and refuses a due
		// day before the start day: the start is then left empty, reported.
		if (($more['start'] ?? null) !== null && ($more['due'] ?? null) !== null && substr($more['due'], 0, 10) < substr($more['start'], 0, 10))
			{
			$this->plan->badDates[] = ['table' => $table, 'id' => (string) $id, 'column' => 'start_date', 'value' => $more['start'],
				'done' => 'after its due date (' . substr($more['due'], 0, 10) . '), which this site refuses: the start left empty'];
			$more['start'] = null;
			}

		if (($more['assignee'] ?? null) !== null && !isset($this->plan->projects[$pk]['members'][$more['assignee']]))
			{
			$more['assignee_outside'] = true;
			$this->outsideAssignees++;
			}

		$this->plan->thing($key, 'item', $pk, $parent, $title, [
			'pp'         => $table . ':' . $id,
			'level'      => 0,
			'notes'      => $notes,
			'done_on'    => $this->date($table, $id, 'completed_on', $row['completed_on'] ?? null),
			'done_by'    => $this->ref($row['completed_by_id'] ?? null),
			'created_on' => $this->madeDate($table, $id, $row['created_on'] ?? null, $fall, 'the date of what it is in'),
			'created_by' => $this->ref($row['created_by_id'] ?? null),
			] + $more);
		$this->placed[$key] = $pk;
		}

	/**
	 * Levels (Q6 A): a project with milestones is "Milestone, Task list,
	 * Task"; without, "Task list, Task" with its lists at level 1. Lists
	 * with no milestone in a project with milestones go under one
	 * "Without a milestone" item.
	 */
	private function levels(): void
		{
		$hasMilestones = [];

		foreach ($this->plan->things as $t)
			{
			if ($t['kind'] === 'item' && str_starts_with($t['key'], 'milestone:'))
				{
				$hasMilestones[$t['project']] = true;
				}
			}

		foreach ($this->plan->projects as $pk => $p)
			{
			$this->plan->projects[$pk]['levels'] = isset($hasMilestones[$pk])
				? ['Milestone', 'Task list', 'Task', 'Sub-task'] : ['Task list', 'Task', 'Sub-task'];
			}

		$made = [];
		$out  = [];

		foreach ($this->plan->things as $key => $t)
			{
			if ($t['kind'] === 'item' && $t['parent'] === '?nomilestone')
				{
				if (isset($hasMilestones[$t['project']]))
					{
					$nm = 'nomilestone:' . $t['project'];

					if (!isset($made[$nm]))
						{
						$made[$nm] = true;
						$out[$nm]  = ['key' => $nm, 'kind' => 'item', 'project' => $t['project'], 'parent' => null, 'title' => 'Without a milestone',
							'pp' => '', 'level' => 1, 'notes' => 'Task lists that had no milestone in ProjectPier.', 'done_on' => null, 'done_by' => null,
							'created_on' => $this->plan->projects[$t['project']]['created_on'], 'created_by' => null];
						}

					$t['parent'] = $nm;
					}
				else
					{
					$t['parent'] = null;
					}
				}

			$out[$key] = $t;
			}

		// Levels from the parents, now every parent is known.
		foreach ($out as $key => $t)
			{
			if ($t['kind'] === 'item')
				{
				$out[$key]['level'] = $t['parent'] === null ? 1 : $out[$t['parent']]['level'] + 1;
				}
			}

		$this->plan->things = $out;
		}

	/**
	 * Here a sub-project's members include its parent's (MembershipStore:
	 * the first row found walking up decides); in ProjectPier each project
	 * had its own. So everyone in the parent who was not in the sub-project
	 * in ProjectPier is kept out of it ('removed', as "Remove" on a
	 * sub-project's Members tab does), and each imported project has exactly
	 * its ProjectPier members.
	 */
	private function keptOut(): void
		{
		foreach ($this->plan->projects as $key => $p)
			{
			$out = [];

			if ($p['parent'] !== null)
				{
				foreach (array_keys($this->plan->projects[$p['parent']]['members']) as $ref)
					{
					if (!isset($p['members'][$ref]))
						{
						$out[] = $ref;
						}
					}
				}

			$this->plan->projects[$key]['kept_out'] = $out;

			foreach ($out as $ref)
				{
				$ppId = array_search($ref, $this->refOf, true);
				$this->plan->roles[] = ['project' => $p['name'] . ($p['private'] ? ' (in ' . $this->plan->projects[$p['parent']]['name'] . ')' : ''),
					'person' => $this->refName[$ref] . ($ppId === false ? '' : ' (' . $this->plan->people[$ppId]['pp_login'] . ')'),
					'permissions' => $p['private'] ? '(not of the owner company)' : '(not a member here in ProjectPier)',
					'role' => 'Kept out (a member of ' . $this->plan->projects[$p['parent']]['name'] . ' above it)',
					'pp_user' => $ppId === false ? 0 : $ppId, 'pp_project' => $p['pp_id'] ?? 0];
				}
			}
		}

	// -------------------------------------------------------------- messages

	private function messages(): void
		{
		$projects = $this->rowsById('projects');

		foreach ($this->src->rows('project_messages') as $m)
			{
			$id = (int) $m['id'];
			$p  = (int) ($m['project_id'] ?? 0);

			if (!isset($projects[$p]))
				{
				$this->plan->orphan('project_messages', $id, $this->name($m['title']), 'project ' . $p . ', which is not there');
				continue;
				}

			$pk   = $this->place($p, (int) $m['is_private'] === 1);
			$this->markedPrivate($m, 'project_messages', $id, $pk, 'message "' . $this->name($m['title'] ?? '') . '"');
			$body = trim((string) ($m['text'] ?? ''));
			$more = trim((string) ($m['additional_text'] ?? ''));

			if ($more !== '')
				{
				$body .= "\n\nAdditional text\n\n" . $more;
				}

			$mid = (int) ($m['milestone_id'] ?? 0);

			if ($mid !== 0)
				{
				if (!isset($this->plan->things['milestone:' . $mid]))
					{
					$this->plan->orphan('project_messages', $id, $this->name($m['title']), 'milestone ' . $mid . ', which is not there: no milestone line');
					}
				else
					{
					$body .= "\n\nMilestone: " . $this->plan->things['milestone:' . $mid]['title'];
					}
				}

			$title = trim((string) preg_replace('/\s+/u', ' ', (string) ($m['title'] ?? '')));
			$by    = $this->ref($m['created_by_id'] ?? null);
			$body  = $body === '' ? '(no text)' : $body;

			// As for comments (Part 2's rule): a writer ProjectPier no longer
			// has is named first, and the Owner is the author (E1 Part 5).
			if ($by === null && (int) ($m['created_by_id'] ?? 0) > 0)
				{
				$body = 'From ProjectPier user ' . (int) $m['created_by_id'] . " (no longer there):\n\n" . $body;
				}

			$made = $this->madeDate('project_messages', $id, $m['created_on'] ?? null, $this->plan->projects[$pk]['created_on'], 'its project\'s date');

			$this->plan->thing('message:' . $id, 'discussion', $pk, null, $this->cut('project_messages', (string) $id, 'title', $title === '' ? 'Message ' . $id : $title, self::TITLE_MAX), [
				'pp'         => 'project_messages:' . $id,
				'body'       => $this->text('project_messages', (string) $id, 'text', $body),
				'closed'     => $this->src->hasColumn('project_messages', 'comments_enabled') && (int) $m['comments_enabled'] === 0,
				'created_on' => $made,
				'created_by' => $by ?? $this->ownerRef(),
				]);
			$this->placed['message:' . $id] = $pk;

			if ((int) ($m['is_important'] ?? 0) === 1)
				{
				$this->tagOn($pk, 'Important', 'message:' . $id, 'project_messages', $id, $made, $by ?? $this->ownerRef());
				}
			}
		}

	// -------------------------------------------------------------- comments

	private function comments(): void
		{
		$exists = [];

		foreach (['message' => 'project_messages', 'milestone' => 'project_milestones', 'tasklist' => 'project_task_lists',
			'task' => 'project_tasks', 'file' => 'project_files', 'ticket' => 'project_tickets'] as $kind => $table)
			{
			$exists[$kind] = $this->rowsById($table);
			}

		foreach ($this->src->rows('comments') as $c)
			{
			$id      = (int) $c['id'];
			$manager = (string) $c['rel_object_manager'];
			$kind    = self::MANAGERS[$manager] ?? null;
			$obj     = (int) $c['rel_object_id'];
			$text    = trim((string) ($c['text'] ?? ''));

			if ($kind === null)
				{
				$this->plan->leave('comments', $id, $this->short($text), 'on a "' . $manager . '", a kind of thing this importer does not know');
				continue;
				}

			if (!isset($exists[$kind][$obj]))
				{
				$this->plan->orphan('comments', $id, $this->short($text), $kind . ' ' . $obj . ', which is not there');
				continue;
				}

			$target = $kind . ':' . $obj;

			if (!isset($this->plan->things[$target]))
				{
				$this->plan->leave('comments', $id, $this->short($text), 'its ' . $kind . ' (' . $obj . ') is not imported');
				continue;
				}

			$pk = $this->plan->things[$target]['project'];

			$this->markedPrivate($c, 'comments', $id, $pk, 'a comment on ' . $kind . ' "' . $this->plan->things[$target]['title'] . '"');

			if ($text === '')
				{
				$this->plan->leave('comments', $id, '(empty)', 'it has no text');
				continue;
				}

			$by   = null;
			$anon = (int) ($c['is_anonymous'] ?? 0) === 1 || ((int) ($c['created_by_id'] ?? 0) === 0 && trim((string) ($c['author_name'] ?? '')) !== '');

			if ($anon)
				{
				// Q9 A: written by the Owner, the writer's name first.
				$who  = trim((string) ($c['author_name'] ?? ''));
				$text = 'From ' . ($who === '' ? 'someone' : $who) . " (anonymous in ProjectPier):\n\n" . $text;
				}
			else
				{
				$by = $this->ref($c['created_by_id'] ?? null);

				if ($by === null)
					{
					$text = 'From ProjectPier user ' . (int) ($c['created_by_id'] ?? 0) . " (no longer there):\n\n" . $text;
					}
				}

			$text = $this->text('comments', (string) $id, 'text', $text);

			$this->plan->thing('comment:' . $id, 'comment', $pk, $target, $this->short($text), [
				'pp'         => 'comments:' . $id,
				'body'       => $text,
				'anonymous'  => $anon,
				'created_on' => $this->madeDate('comments', $id, $c['created_on'] ?? null, $this->plan->things[$target]['created_on'], 'the date of what it is on'),
				'created_by' => $by ?? $this->ownerRef(),
				]);
			}

		// Ticket changes, each a comment on its ticket (Q12 A).
		foreach ($this->src->rows('project_ticket_changes') as $ch)
			{
			$id = (int) $ch['id'];
			$t  = 'ticket:' . (int) $ch['ticket_id'];

			if (!isset($this->plan->things[$t]))
				{
				$this->plan->orphan('project_ticket_changes', $id, (string) ($ch['type'] ?? 'change'), 'ticket ' . (int) $ch['ticket_id'] . ', which is not imported or not there');
				continue;
				}

			$type = trim((string) ($ch['type'] ?? ''));
			$body = $type === 'comment' || $type === 'attachment'
				? 'Ticket ' . $type . ($ch['to_data'] !== '' ? ': ' . $ch['to_data'] : '') . '.'
				: 'Changed ' . ($type === '' ? 'the ticket' : 'the ' . $type) . ' from "' . $ch['from_data'] . '" to "' . $ch['to_data'] . '".';

			$this->plan->thing('ticketchange:' . $id, 'comment', $this->plan->things[$t]['project'], $t, $this->short($body), [
				'pp'         => 'project_ticket_changes:' . $id,
				'body'       => $this->text('project_ticket_changes', (string) $id, 'text', $body),
				'anonymous'  => false,
				'created_on' => $this->madeDate('project_ticket_changes', $id, $ch['created_on'] ?? null, $this->plan->things[$t]['created_on'], 'its ticket\'s date'),
				'created_by' => $this->ref($ch['created_by_id'] ?? null) ?? $this->ownerRef(),
				]);
			}
		}

	// --------------------------------------------------------------- tickets

	private function tickets(): void
		{
		$projects   = $this->rowsById('projects');
		$categories = $this->rowsById('project_categories');

		foreach ($this->src->rows('project_tickets') as $t)
			{
			$id = (int) $t['id'];
			$p  = (int) $t['project_id'];

			if (!isset($projects[$p]))
				{
				$this->plan->orphan('project_tickets', $id, (string) $t['summary'], 'project ' . $p . ', which is not there');
				continue;
				}

			$pk    = $this->place($p, (int) $t['is_private'] === 1);
			$this->markedPrivate($t, 'project_tickets', $id, $pk, 'ticket "' . $this->name($t['summary'] ?? '') . '"');
			$group = 'tickets:' . $pk;

			if (!isset($this->plan->things[$group]))
				{
				$this->plan->thing($group, 'item', $pk, null, 'Tickets', ['pp' => '', 'level' => 0, 'notes' => 'Tickets from ProjectPier.', 'done_on' => null,
					'done_by' => null, 'created_on' => $this->plan->projects[$pk]['created_on'], 'created_by' => null]);
				$this->placed[$group] = $pk;
				}

			$notes = trim((string) ($t['description'] ?? ''));
			$facts = [];

			foreach (['type' => 'Type', 'priority' => 'Priority', 'state' => 'State'] as $col => $label)
				{
				if (trim((string) ($t[$col] ?? '')) !== '')
					{
					$facts[] = $label . ': ' . $t[$col];
					}
				}

			$cat = (int) ($t['category_id'] ?? 0);

			if ($cat !== 0)
				{
				$facts[] = 'Category: ' . (isset($categories[$cat]) ? $categories[$cat]['name'] : '(category ' . $cat . ', not there)');
				}

			$mid = (int) ($t['milestone_id'] ?? 0);

			if ($mid !== 0 && isset($this->plan->things['milestone:' . $mid]))
				{
				$facts[] = 'Milestone: ' . $this->plan->things['milestone:' . $mid]['title'];
				}
			elseif ($mid !== 0)
				{
				// As for a message (Part 5): reported, no milestone line.
				$this->plan->orphan('project_tickets', $id, $this->name($t['summary'] ?? ''), 'milestone ' . $mid . ', which is not there: no milestone line');
				}

			if ($facts !== [])
				{
				$notes .= ($notes === '' ? '' : "\n\n") . implode("\n", $facts);
				}

			$closed = $this->date('project_tickets', $id, 'closed_on', $t['closed_on'] ?? null);
			$state  = strtolower((string) ($t['state'] ?? ''));

			if ($closed === null && ($state === 'closed' || $state === 'fixed'))
				{
				$closed = $this->madeDate('project_tickets', $id, $t['updated_on'] ?? null, $this->madeDate('project_tickets', $id, $t['created_on'] ?? null, null, 'the import\'s time'), 'its made date');
				}

			$row = ['completed_on' => $closed, 'completed_by_id' => $t['closed_by_id'] ?? null, 'created_on' => $t['created_on'] ?? null, 'created_by_id' => $t['created_by_id'] ?? null];

			$this->item('ticket:' . $id, $pk, $group, 'project_tickets', $id, (string) $t['summary'], $notes, $row, [
				'due'      => $this->date('project_tickets', $id, 'due_date', $t['due_date'] ?? null),
				'assignee' => $this->assignee('project_tickets', $id, $t['assigned_to_user_id'] ?? null),
				]);
			}
		}

	// ----------------------------------------------------------------- files

	private function files(): void
		{
		$projects = $this->rowsById('projects');
		$folders  = $this->rowsById('project_folders');
		$stored   = $this->src->storedFiles();
		$paths    = [];

		// Each folder's path of names from the top of its project.
		$pathOf = function (int $id) use ($folders, &$paths): array
			{
			if (isset($paths[$id]))
				{
				return $paths[$id];
				}

			$out  = [];
			$at   = $id;
			$seen = [];

			while ($at !== 0 && isset($folders[$at]) && !isset($seen[$at]))
				{
				$seen[$at] = true;
				array_unshift($out, $at);
				$at = (int) ($folders[$at]['parent_id'] ?? 0);
				}

			return $paths[$id] = $out;
			};

		foreach ($folders as $id => $f)
			{
			$p = (int) $f['project_id'];

			if (!isset($projects[$p]))
				{
				$this->plan->orphan('project_folders', $id, (string) $f['name'], 'project ' . $p . ', which is not there');
				continue;
				}

			$parent = (int) ($f['parent_id'] ?? 0);

			if ($parent !== 0 && !isset($folders[$parent]))
				{
				$this->plan->orphan('project_folders', $id, (string) $f['name'], 'parent folder ' . $parent . ', which is not there: made at the top');
				}
			}

		$folderKey = [];

		// Parents first: a folder past depth 15 is made at depth 15 under its
		// depth-14 ancestor, named with the rest of its path (Q11 A).
		$ids = array_keys($folders);
		usort($ids, static fn (int $a, int $b): int => [count($pathOf($a)), $a] <=> [count($pathOf($b)), $b]);

		foreach ($ids as $id)
			{
			$f = $folders[$id];
			$p = (int) $f['project_id'];

			if (!isset($projects[$p]))
				{
				continue;
				}

			$path  = $pathOf($id);
			$depth = count($path);
			$names = array_map(fn (int $x): string => $this->folderName((string) $folders[$x]['name'], $x), $path);

			if ($depth <= self::FOLDER_DEPTH_MAX)
				{
				$name   = end($names);
				$parent = $depth === 1 ? null : 'folder:' . $path[$depth - 2];
				}
			else
				{
				$name   = implode(' / ', array_slice($names, self::FOLDER_DEPTH_MAX - 1));
				$parent = 'folder:' . $path[self::FOLDER_DEPTH_MAX - 2];

				if (mb_strlen($name, 'UTF-8') > self::FOLDER_NAME_MAX)
					{
					$was  = mb_strlen($name, 'UTF-8');
					$name = '... ' . mb_substr($name, -(self::FOLDER_NAME_MAX - 4), null, 'UTF-8');
					$this->plan->shortened[] = ['table' => 'project_folders', 'id' => (string) $id, 'column' => 'name (its path)', 'was' => $was, 'now' => mb_strlen($name, 'UTF-8')];
					}
				}

			if ($parent !== null && !isset($this->plan->things[$parent]))
				{
				$parent = null;
				}

			// Q3 B: one name once in a place (letter case and accents aside).
			$was  = $name;
			$name = $this->freeName('project:' . $p, $parent, $name, self::FOLDER_NAME_MAX);
			$note = $depth > self::FOLDER_DEPTH_MAX ? 'was ' . $depth . ' deep: the rest of its path is in its name' : '';

			if ($name !== $was)
				{
				$note = trim($note . ($note === '' ? '' : '; ') . 'named "' . $name . '": another folder there is named "' . $was . '"');
				}

			$this->plan->thing('folder:' . $id, 'folder', 'project:' . $p, $parent, $name, [
				'pp'         => 'project_folders:' . $id,
				'depth'      => min($depth, self::FOLDER_DEPTH_MAX),
				'note'       => $note,
				'created_on' => $this->plan->projects['project:' . $p]['created_on'],
				'created_by' => $this->ownerRef(),
				]);
			$folderKey[$id] = 'folder:' . $id;
			}

		$revisions = [];

		foreach ($this->src->rows('project_file_revisions') as $r)
			{
			$revisions[(int) $r['file_id']][] = $r;
			}

		$closable = $this->src->hasColumn('project_files', 'comments_enabled');

		foreach ($this->src->rows('project_files') as $f)
			{
			$id   = (int) $f['id'];
			$p    = (int) $f['project_id'];
			$name = FileName::clean((string) $f['filename']);
			$name = $name === '' ? 'file-' . $id : $name;
			$revs = $revisions[$id] ?? [];
			usort($revs, static fn (array $a, array $b): int => [(int) $a['revision_number'], (int) $a['id']] <=> [(int) $b['revision_number'], (int) $b['id']]);

			if (!isset($projects[$p]))
				{
				$this->plan->orphan('project_files', $id, $name, 'project ' . $p . ', which is not there');
				continue;
				}

			$this->markedPrivate($f, 'project_files', $id, 'project:' . $p, 'file "' . $name . '"');

			if ($revs === [])
				{
				$this->plan->leave('project_files', $id, $name, 'it has no revision (no content at all)');
				continue;
				}

			$folder = (int) ($f['folder_id'] ?? 0);
			$parent = null;

			if ($folder !== 0)
				{
				if (isset($folderKey[$folder]) && $this->plan->things[$folderKey[$folder]]['project'] === 'project:' . $p)
					{
					$parent = $folderKey[$folder];
					}
				else
					{
					$this->plan->orphan('project_files', $id, $name, 'folder ' . $folder . ', which is not there or in another project: put at the top of Files');
					}
				}

			$kept = [];

			foreach ($revs as $r)
				{
				$rid  = (int) $r['id'];
				$repo = (string) $r['repository_id'];
				$have = $stored[$repo] ?? null;
				$what = $name . ' revision ' . (int) $r['revision_number'];

				if ($have === null)
					{
					$this->plan->leave('project_file_revisions', $rid, $what, $this->src->storage() === 'fs'
						? 'its content (' . $repo . ') is not in the upload folder' : 'its content (' . $repo . ') is not in file_repo');
					continue;
					}

				if ($have['gaps'])
					{
					$this->plan->leave('project_file_revisions', $rid, $what, 'pieces of its content are missing from file_repo');
					continue;
					}

				// Checked as any upload is (Q11 A), under the file's own name:
				// every version of a file here is of the file's kind (a new
				// version must keep its ending: FileService::sameKind), so a
				// revision of another kind fails the content check and is
				// refused, as it would be on the file's page.
				$uploaded = $name;
				$why      = $this->files === null ? '' : $this->files->judge($this->src, $repo, $uploaded);

				if ($why !== '')
					{
					$this->plan->leave('project_file_revisions', $rid, $what, 'this site does not take it: ' . $why);
					$this->plan->refused[] = ['table' => 'project_file_revisions', 'id' => (string) $rid, 'file' => $id, 'number' => (int) $r['revision_number'],
						'name' => $uploaded, 'project' => $this->plan->projects['project:' . $p]['name'], 'repository' => $repo, 'bytes' => $have['bytes'], 'why' => $why];
					continue;
					}

				$kept[] = [$rid, $r, $have, $uploaded];
				}

			if ($kept === [])
				{
				$this->plan->leave('project_files', $id, $name, 'none of its revisions can be imported (no content, or this site does not take it)');
				continue;
				}

			$was   = $name;
			$name  = $this->freeName('project:' . $p, $parent, $name, FileName::MAX);
			$made  = $this->madeDate('project_files', $id, $f['created_on'] ?? null, $this->plan->projects['project:' . $p]['created_on'], 'its project\'s date');
			$maker = $this->ref($f['created_by_id'] ?? null) ?? $this->ownerRef();

			$this->plan->thing('file:' . $id, 'file', 'project:' . $p, $parent, $name, [
				'pp'          => 'project_files:' . $id,
				'description' => (string) ($f['description'] ?? ''),
				'note'        => $name === $was ? '' : 'named "' . $name . '": another file there is named "' . $was . '"',
				'closed'      => $closable && (int) $f['comments_enabled'] === 0,
				'created_on'  => $made,
				'created_by'  => $maker,
				]);
			$this->placed['file:' . $id] = 'project:' . $p;
			$n = 0;

			foreach ($kept as [$rid, $r, $have, $uploaded])
				{
				$n++;
				$this->plan->thing('revision:' . $rid, 'version', 'project:' . $p, 'file:' . $id, $name . ' (' . $n . ')', [
					'pp'         => 'project_file_revisions:' . $rid,
					'number'     => $n,
					'pp_number'  => (int) $r['revision_number'],
					'repository' => (string) $r['repository_id'],
					'uploaded'   => $uploaded,
					'bytes'      => $have['bytes'],
					'type'       => (string) ($r['type_string'] ?? ''),
					'comment'    => (string) ($r['comment'] ?? ''),
					'created_on' => $this->madeDate('project_file_revisions', $rid, $r['created_on'] ?? null, $made, 'its file\'s date'),
					'created_by' => $this->ref($r['created_by_id'] ?? null) ?? $maker,
					]);

				if ($have['also'] > 0)
					{
					$this->plan->attention[] = 'The upload folder holds ' . ($have['also'] + 1) . ' files named ' . $r['repository_id'] . '; the first by path is used for ' . $name . '.';
					}
				}

			// Q7 A's Important mark, on files as on messages.
			if ((int) ($f['is_important'] ?? 0) === 1)
				{
				$this->tagOn('project:' . $p, 'Important', 'file:' . $id, 'project_files', $id, $made, $maker);
				}
			}
		}

	/**
	 * $name if no folder or file in the place has it yet (as the site
	 * compares names: letter case and accents aside), else "Name (2).ext",
	 * "(3)"... as the Files page names a second upload of one name. Taken.
	 */
	private function freeName(string $project, ?string $parent, string $name, int $max): string
		{
		$place = $project . '|' . (string) $parent . '|';
		$try   = $name;
		$dot   = strrpos($name, '.');
		$base  = $dot === false || $dot === 0 || $max !== FileName::MAX ? $name : substr($name, 0, $dot);
		$tail  = $dot === false || $dot === 0 || $max !== FileName::MAX ? '' : substr($name, $dot);

		for ($n = 2; isset($this->taken[$place . $this->site->nameKey($try)]); $n++)
			{
			$end = ' (' . $n . ')' . $tail;
			$try = rtrim(mb_substr($base, 0, $max - mb_strlen($end, 'UTF-8'), 'UTF-8')) . $end;
			}

		$this->taken[$place . $this->site->nameKey($try)] = true;

		return $try;
		}

	private function folderName(string $name, int $id): string
		{
		// As the Files page cleans a folder's name (FileService::folderName).
		$name = trim((string) preg_replace('/[\s\x00-\x1f\x7f]+/u', ' ', $name));
		$name = $name === '' ? '' : FileName::clean(str_replace(['/', '\\'], '-', $name));

		return $this->cut('project_folders', (string) $id, 'name', $name === '' ? 'Folder ' . $id : $name, self::FOLDER_NAME_MAX);
		}

	private function attachments(): void
		{
		$lines = [];

		foreach ($this->src->rows('attached_files') as $a)
			{
			$manager = (string) $a['rel_object_manager'];
			$kind    = self::MANAGERS[$manager] ?? null;
			$obj     = (int) $a['rel_object_id'];
			$file    = (int) $a['file_id'];
			$id      = $manager . '/' . $obj . '/' . $file;

			if ($kind === null || $kind === 'file')
				{
				$this->plan->leave('attached_files', $id, 'file ' . $file . ' attached to ' . $manager . ' ' . $obj, 'on a "' . $manager . '", a kind of thing this importer does not attach to');
				continue;
				}

			if (!isset($this->plan->things['file:' . $file]))
				{
				$this->plan->leave('attached_files', $id, 'file ' . $file . ' attached to ' . $kind . ' ' . $obj, 'the file is not imported (private, not there or no content)');
				continue;
				}

			if (!isset($this->plan->things[$kind . ':' . $obj]))
				{
				$this->plan->orphan('attached_files', $id, 'file ' . $file . ' attached to ' . $kind . ' ' . $obj, $kind . ' ' . $obj . ', which is not imported or not there');
				continue;
				}

			$on = $this->plan->things[$kind . ':' . $obj];

			if ($on['project'] !== $this->plan->things['file:' . $file]['project'])
				{
				$this->plan->leave('attached_files', $id, 'file ' . $file . ' attached to ' . $kind . ' ' . $obj, 'the file is in another project ('
					. $this->plan->projects[$this->plan->things['file:' . $file]['project']]['name'] . '): no line linking to it is written');
				continue;
				}

			// Q11 A: a closing line on the thing, linking to the file in its folder.
			$this->plan->thing('attach:' . $id, 'attachment', $on['project'], $kind . ':' . $obj, $this->plan->things['file:' . $file]['title'], [
				'pp'   => 'attached_files:' . $id,
				'file' => 'file:' . $file,
				]);
			$lines[$kind . ':' . $obj] = ($lines[$kind . ':' . $obj] ?? 0) + 1;
			}

		// Room for the lines (Importer::attachLines(), at most ATTACH_ROOM
		// characters each) inside the site's 20,000: the text before them is
		// cut further where it must be, reported.
		foreach ($lines as $target => $n)
			{
			$t     = $this->plan->things[$target];
			$field = $t['kind'] === 'discussion' ? 'body' : 'notes';
			$room  = self::TEXT_MAX - $n * self::ATTACH_ROOM;
			$text  = (string) ($t[$field] ?? '');
			[$table, $ppId] = array_pad(explode(':', (string) $t['pp'], 2), 2, '');

			if (mb_strlen($text, 'UTF-8') > $room)
				{
				$this->plan->things[$target][$field] = $this->cut($table, $ppId, $field === 'body' ? 'text (room for its attachment lines)' : 'description (room for its attachment lines)', $text, $room);
				}
			}
		}

	// ------------------------------------------------------------------ wiki

	private function wiki(): void
		{
		$projects = $this->rowsById('projects');
		$revs     = [];

		foreach ($this->src->rows('wiki_revisions') as $r)
			{
			$revs[(int) $r['page_id']][] = $r;
			}

		$pages = $this->src->rows('wiki_pages');
		usort($pages, static fn (array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);

		foreach ($pages as $w)
			{
			$id = (int) $w['id'];
			$p  = (int) ($w['project_id'] ?? 0);
			$rs = $revs[$id] ?? [];
			usort($rs, static fn (array $a, array $b): int => [(int) $a['revision'], (int) $a['id']] <=> [(int) $b['revision'], (int) $b['id']]);

			if (!isset($projects[$p]))
				{
				$this->plan->orphan('wiki_pages', $id, 'wiki page ' . $id, 'project ' . $p . ', which is not there');
				continue;
				}

			if ($rs === [])
				{
				$this->plan->leave('wiki_pages', $id, 'wiki page ' . $id, 'it has no revision');
				continue;
				}

			$pk    = 'project:' . $p;
			$title = FileName::clean(trim((string) preg_replace('/\s+/u', ' ', (string) end($rs)['name'])));
			$file  = ($title === '' ? 'Page ' . $id : mb_substr($title, 0, FileName::MAX - 13, 'UTF-8')) . '.md';
			$first = $this->madeDate('wiki_revisions', (int) $rs[0]['id'], $rs[0]['created_on'] ?? null, $this->plan->projects[$pk]['created_on'], 'its project\'s date');
			$maker = $this->ref($rs[0]['created_by_id'] ?? null) ?? $this->ownerRef();

			// Every revision is checked as an upload of the page's Markdown
			// file would be (Part 6's rule, Q11 A); one the site refuses is
			// left out, its text kept in the check's folder refused/.
			$kept = [];

			foreach ($rs as $r)
				{
				$rid  = (int) $r['id'];
				$repo = 'wiki:' . $rid;
				$what = $file . ' revision ' . (int) $r['revision'];
				$why  = $this->files === null ? '' : $this->files->judge($this->src, $repo, $file);

				if ($why !== '')
					{
					$this->plan->leave('wiki_revisions', $rid, $what, 'this site does not take it: ' . $why);
					$this->plan->refused[] = ['table' => 'wiki_revisions', 'id' => (string) $rid, 'file' => 'wiki-page-' . $id, 'number' => (int) $r['revision'],
						'name' => $file, 'project' => $this->plan->projects[$pk]['name'], 'repository' => $repo, 'bytes' => strlen((string) $r['content']), 'why' => $why];
					continue;
					}

				$kept[] = $r;
				}

			if ($kept === [])
				{
				$this->plan->leave('wiki_pages', $id, $file, 'none of its revisions can be imported (this site does not take them)');
				continue;
				}

			// One "Wiki" folder a project, at the top of its Files, named as
			// any folder there is (one name once in a place: a ProjectPier
			// folder named Wiki keeps its name, this one is "Wiki (2)").
			$folder = 'wiki:' . $pk;

			if (!isset($this->plan->things[$folder]))
				{
				$name = $this->freeName($pk, null, 'Wiki', self::FOLDER_NAME_MAX);

				$this->plan->thing($folder, 'folder', $pk, null, $name, [
					'pp'         => '',
					'depth'      => 1,
					'note'       => 'ProjectPier\'s wiki pages' . ($name === 'Wiki' ? '' : '; named "' . $name . '": another folder there is named "Wiki"'),
					'created_on' => $this->plan->projects[$pk]['created_on'],
					'created_by' => $this->ownerRef(),
					]);
				}

			$was  = $file;
			$file = $this->freeName($pk, $folder, $file, FileName::MAX);

			$this->plan->thing('wikipage:' . $id, 'file', $pk, $folder, $file, [
				'pp'          => 'wiki_pages:' . $id,
				'description' => 'A ProjectPier wiki page.',
				'note'        => $file === $was ? '' : 'named "' . $file . '": another wiki page there is named "' . $was . '"',
				'closed'      => false,
				'created_on'  => $first,
				'created_by'  => $maker,
				]);
			$this->placed['wikipage:' . $id] = $pk;
			$n = 0;

			foreach ($kept as $r)
				{
				$n++;
				$rid = (int) $r['id'];
				$this->plan->thing('wikirevision:' . $rid, 'version', $pk, 'wikipage:' . $id, $file . ' (' . $n . ')', [
					'pp'         => 'wiki_revisions:' . $rid,
					'number'     => $n,
					'pp_number'  => (int) $r['revision'],
					'repository' => 'wiki:' . $rid,
					'uploaded'   => $file,
					'bytes'      => strlen((string) $r['content']),
					'type'       => 'text/markdown',
					'comment'    => (string) ($r['log_message'] ?? ''),
					'created_on' => $this->madeDate('wiki_revisions', $rid, $r['created_on'] ?? null, $first, 'its page\'s date'),
					'created_by' => $this->ref($r['created_by_id'] ?? null) ?? $maker,
					]);
				}
			}
		}

	// ----------------------------------------------------------------- links

	private function links(): void
		{
		$projects = $this->rowsById('projects');

		foreach ($this->src->rows('project_links') as $l)
			{
			$id = (int) $l['id'];
			$p  = (int) $l['project_id'];

			if (!isset($projects[$p]))
				{
				$this->plan->orphan('project_links', $id, (string) $l['title'], 'project ' . $p . ', which is not there');
				continue;
				}

			$d = 'links:project:' . $p;

			if (!isset($this->plan->things[$d]))
				{
				$this->plan->thing($d, 'discussion', 'project:' . $p, null, 'Links', [
					'pp'         => '',
					'body'       => 'The links kept in ProjectPier, one comment each.',
					'closed'     => false,
					'created_on' => $this->plan->projects['project:' . $p]['created_on'],
					'created_by' => $this->ownerRef(),
					]);
				}

			$title = trim((string) preg_replace('/\s+/u', ' ', (string) $l['title']));
			$url   = trim((string) ($l['url'] ?? ''));
			$body  = preg_match('~\Ahttps?://\S+\z~i', $url) === 1 && !str_contains($url, ')')
				? '[' . str_replace(['[', ']'], ['(', ')'], $title === '' ? $url : $title) . '](' . $url . ')'
				: ($title === '' ? '' : $title . ': ') . $url;
			$desc = trim((string) ($l['description'] ?? ''));

			if ($desc !== '')
				{
				$body .= "\n\n" . $desc;
				}

			$this->plan->thing('link:' . $id, 'comment', 'project:' . $p, $d, $this->short($title === '' ? $url : $title), [
				'pp'         => 'project_links:' . $id,
				'body'       => $this->text('project_links', (string) $id, 'text', trim($body) === '' ? '(no address)' : $body),
				'anonymous'  => false,
				'created_on' => $this->madeDate('project_links', $id, $l['created_on'] ?? null, $this->plan->things[$d]['created_on'], 'its project\'s date'),
				'created_by' => $this->ref($l['created_by_id'] ?? null) ?? $this->ownerRef(),
				]);
			}
		}

	// ------------------------------------------------------------------ tags

	private function tags(): void
		{
		foreach ($this->src->rows('tags') as $t)
			{
			$id      = (int) $t['id'];
			$manager = (string) $t['rel_object_manager'];
			$kind    = self::MANAGERS[$manager] ?? null;
			$obj     = (int) $t['rel_object_id'];

			if ($kind === null)
				{
				$this->plan->leave('tags', $id, (string) $t['tag'], 'on a "' . $manager . '", a kind of thing this importer does not know');
				continue;
				}

			$target = $kind . ':' . $obj;

			if (!isset($this->plan->things[$target]))
				{
				$this->plan->orphan('tags', $id, (string) $t['tag'], $kind . ' ' . $obj . ', which is not imported or not there');
				continue;
				}

			$pk = $this->plan->things[$target]['project'];

			$this->markedPrivate($t, 'tags', $id, $pk, 'the tag "' . $t['tag'] . '" on ' . $kind . ' "' . $this->plan->things[$target]['title'] . '"');

			$on = $this->madeDate('tags', $id, $t['created_on'] ?? null, $this->plan->things[$target]['created_on'], 'the date of what it is on');

			$this->tagOn($pk, (string) $t['tag'], $target, 'tags', $id, $on, $this->ref($t['created_by_id'] ?? null) ?? $this->ownerRef());
			}

		$this->tagLimits();
		}

	/**
	 * One tag (made once per name in a project, C5) put on one thing, on
	 * $on by $by. The tag itself is put down as made by whoever first used
	 * the name in that project, on that date (E1 Part 5).
	 */
	private function tagOn(string $pk, string $raw, string $target, string $table, int $id, string $on, string $by): void
		{
		$name = TagName::clean($raw);

		if ($name === '')
			{
			$this->plan->leave($table, $id, $raw, 'the tag has no name');
			return;
			}

		$name = $this->cut($table, (string) $id, 'tag', $name, TagName::MAX);
		$key  = 'tag:' . $pk . ':' . TagName::key($name);

		if (!isset($this->plan->things[$key]))
			{
			$this->plan->thing($key, 'tag', $pk, null, $name, ['pp' => '', 'created_on' => $on, 'created_by' => $by]);
			}
		elseif ($on < $this->plan->things[$key]['created_on'])
			{
			$this->plan->things[$key]['created_on'] = $on;
			$this->plan->things[$key]['created_by'] = $by;
			}

		if (isset($this->plan->things['tagging:' . $key . '>' . $target]))
			{
			$this->plan->leave($table, $id, $raw, 'the same tag (letter case aside) is already on that ' . strtok($target, ':') . ': put on once');
			return;
			}

		$this->plan->thing('tagging:' . $key . '>' . $target, 'tagging', $pk, $key, $name, ['pp' => $table . ':' . $id, 'on' => $target, 'created_on' => $on, 'created_by' => $by]);
		}

	/**
	 * The site's limits (TagService): at most 20 tags on one thing and 200
	 * in one project. The earliest put on are kept; the rest are left out,
	 * each reported. A tag left on nothing is not made.
	 */
	private function tagLimits(): void
		{
		$order = static fn (array $t): array => [(string) $t['created_on'], (string) $t['pp'], (string) $t['key']];
		$drop  = function (string $k, string $why): void
			{
			$t = $this->plan->things[$k];
			[$table, $id] = array_pad(explode(':', (string) $t['pp'], 2), 2, '');
			$this->plan->leave($table, $id, (string) $t['title'], $why);
			unset($this->plan->things[$k]);
			};

		$on = [];

		foreach ($this->plan->things as $k => $t)
			{
			if ($t['kind'] === 'tagging')
				{
				$on[$t['on']][$k] = $order($t);
				}
			}

		foreach ($on as $target => $list)
			{
			if (count($list) > TagService::MAX_PER_THING)
				{
				asort($list);

				foreach (array_slice(array_keys($list), TagService::MAX_PER_THING) as $k)
					{
					$drop($k, 'its ' . strtok($target, ':') . ' already has ' . TagService::MAX_PER_THING . ' tags, the most this site allows on one thing');
					}
				}
			}

		$used = [];

		foreach ($this->plan->things as $t)
			{
			if ($t['kind'] === 'tagging')
				{
				$used[$t['parent']] = true;
				}
			}

		$byProject = [];

		foreach ($this->plan->things as $k => $t)
			{
			if ($t['kind'] === 'tag')
				{
				if (!isset($used[$k]))
					{
					unset($this->plan->things[$k]);
					continue;
					}

				$byProject[$t['project']][$k] = [(string) $t['created_on'], $k];
				}
			}

		foreach ($byProject as $pk => $list)
			{
			if (count($list) <= TagService::MAX_TAGS)
				{
				continue;
				}

			asort($list);
			$gone = array_flip(array_slice(array_keys($list), TagService::MAX_TAGS));

			foreach ($this->plan->things as $k => $t)
				{
				if ($t['kind'] === 'tagging' && isset($gone[$t['parent']]))
					{
					$drop($k, 'its project already has ' . TagService::MAX_TAGS . ' tags, the most this site allows in one');
					}
				}

			foreach (array_keys($gone) as $k)
				{
				unset($this->plan->things[$k]);
				}
			}
		}

	// ----------------------------------------------------------- report only

	private function reportOnly(): void
		{
		$names = function (array $rows, array $cols): array
			{
			foreach ($rows as &$r)
				{
				foreach ($cols as $c)
					{
					if (array_key_exists($c, $r))
						{
						$u = (int) $r[$c];
						$r[$c . '_name'] = isset($this->plan->people[$u]) ? $this->plan->people[$u]['name'] : ($u === 0 ? '' : 'user ' . $u);
						}
					}
				}

			return $rows;
			};

		$projects = function (array $rows): array
			{
			foreach ($rows as &$r)
				{
				$p = (int) ($r['project_id'] ?? 0);
				$r = ['project' => isset($this->plan->projects['project:' . $p]) ? $this->plan->projects['project:' . $p]['name'] : ($p === 0 ? '' : 'project ' . $p)] + $r;
				}

			return $rows;
			};

		$this->plan->reportOnly['time'] = $projects($names($this->src->rows('project_times'), ['assigned_to_user_id', 'created_by_id']));
		$this->plan->reportOnly['reminders'] = $names($this->src->rows('reminders'), ['user_id']);
		$this->plan->reportOnly['forms'] = $projects($this->src->rows('project_forms'));
		$this->plan->reportOnly['pinned'] = $projects($this->src->rows('page_attachments'));
		$this->plan->reportOnly['chat-addresses'] = $names($this->src->rows('user_im_values'), ['user_id']);

		$subs = [];

		foreach ($names($this->src->rows('message_subscriptions'), ['user_id']) as $r)
			{
			$subs[] = ['to' => 'message', 'id' => $r['message_id'], 'user_id' => $r['user_id'], 'user' => $r['user_id_name']];
			}

		foreach ($names($this->src->rows('project_ticket_subscriptions'), ['user_id']) as $r)
			{
			$subs[] = ['to' => 'ticket', 'id' => $r['ticket_id'], 'user_id' => $r['user_id'], 'user' => $r['user_id_name']];
			}

		$this->plan->reportOnly['subscriptions'] = $subs;
		}

	// --------------------------------------------------------------- helpers

	/** @return array<int, array<string, ?string>> */
	private function rowsById(string $table): array
		{
		if (!isset($this->byId[$table]))
			{
			$this->byId[$table] = [];

			foreach ($this->src->rows($table) as $r)
				{
				$this->byId[$table][(int) $r['id']] = $r;
				}
			}

		return $this->byId[$table];
		}

	private function companyName(?int $id): string
		{
		if ($id === null || $id === 0)
			{
			return '';
			}

		$c = $this->rowsById('companies')[$id] ?? null;

		return $c === null ? '(company ' . $id . ', not there)' : (string) $c['name'];
		}

	/** The acting Owner (Q3 A): the author of what has no other. */
	private function ownerRef(): string
		{
		$ref = 'user:' . $this->site->owner['id'];
		$this->refName[$ref] ??= $this->site->owner['name'];

		return $ref;
		}

	/** The person ref for a ProjectPier user id, or null for none / not there. */
	private function ref(mixed $userId): ?string
		{
		$u = (int) $userId;

		return $u > 0 ? ($this->refOf[$u] ?? null) : null;
		}

	private function assignee(string $table, int $id, mixed $userId): ?string
		{
		$u = (int) $userId;

		if ($u === 0)
			{
			return null;
			}

		if (!isset($this->refOf[$u]))
			{
			$this->plan->orphan($table, $id, 'who it is for', 'user ' . $u . ', who is not there: for no one');
			return null;
			}

		return $this->refOf[$u];
		}

	/**
	 * A ProjectPier date as the site stores it (UTC; ProjectPier wrote GMT).
	 * Zero or empty: null. One that cannot be a real date: null, reported.
	 */
	private function date(string $table, int|string $id, string $column, mixed $value): ?string
		{
		$v = trim((string) $value);

		if ($v === '' || str_starts_with($v, '0000-00-00'))
			{
			return null;
			}

		$d = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', strlen($v) === 10 ? $v . ' 00:00:00' : $v, new \DateTimeZone('UTC'));
		$e = \DateTimeImmutable::getLastErrors();

		if ($d === false || ($e !== false && ($e['warning_count'] > 0 || $e['error_count'] > 0)) || (int) $d->format('Y') < 1970 || (int) $d->format('Y') > 2100)
			{
			$this->plan->badDates[] = ['table' => $table, 'id' => (string) $id, 'column' => $column, 'value' => $v, 'done' => 'not a date this site can hold: left empty'];
			return null;
			}

		return $d->format('Y-m-d H:i:s');
		}

	/** A made date: never empty. A missing one takes $fallback, reported. */
	private function madeDate(string $table, int|string $id, mixed $value, ?string $fallback, string $what): string
		{
		$d = $this->date($table, $id, 'created_on', $value);

		if ($d !== null)
			{
			return $d;
			}

		$this->plan->badDates[] = ['table' => $table, 'id' => (string) $id, 'column' => 'created_on', 'value' => trim((string) $value),
			'done' => 'no date it was made: given ' . $what];

		return $fallback ?? $this->now;
		}

	/**
	 * Text kept as Markdown (notes, comments): lines broken with LF alone, as
	 * the site saves them, and cut to the site's 20,000 characters, reported.
	 */
	private function text(string $table, string $id, string $column, string $text): string
		{
		return $this->cut($table, $id, $column, str_replace(["\r\n", "\r"], "\n", $text), self::TEXT_MAX);
		}

	private function cut(string $table, string $id, string $column, string $text, int $max): string
		{
		$n = mb_strlen($text, 'UTF-8');

		if ($n <= $max)
			{
			return $text;
			}

		$out = rtrim(mb_substr($text, 0, $max - 3, 'UTF-8')) . '...';
		$this->plan->shortened[] = ['table' => $table, 'id' => $id, 'column' => $column, 'was' => $n, 'now' => mb_strlen($out, 'UTF-8')];

		return $out;
		}

	private function name(mixed $v): string
		{
		return trim((string) preg_replace('/\s+/u', ' ', (string) $v));
		}

	/** A short label for a line of text, for the report. */
	private function short(string $text): string
		{
		$t = trim((string) preg_replace('/\s+/u', ' ', $text));

		return mb_strlen($t, 'UTF-8') > 60 ? mb_substr($t, 0, 57, 'UTF-8') . '...' : $t;
		}
	}
