<?php
declare(strict_types=1);

namespace Bfm\Core\People;

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\ContactMail;
use Bfm\Core\Auth\ContactService;
use Bfm\Core\Auth\CredentialStore;
use Bfm\Core\Auth\EmailTokens;
use Bfm\Core\Auth\LoginName;
use Bfm\Core\Auth\LoginService;
use Bfm\Core\Auth\LoginThrottle;
use Bfm\Core\Auth\Passkey\PasskeyStore;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\PasswordPolicy;
use Bfm\Core\Auth\PasswordResetService;
use Bfm\Core\Auth\ResetRequests;
use Bfm\Core\Auth\SecurityNotices;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Auth\UserAgentLabel;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Error\Logger;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\Request;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Log\LogRetention;
use Bfm\Core\Mail\Mailer;
use Bfm\Core\Mail\SendResult;
use Bfm\Core\Notify\NotificationStore;
use Bfm\Core\Notify\NotifyKinds;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\PermissionRegistry;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\RoleRefused;
use Bfm\Core\Permissions\RoleService;
use Bfm\Core\Permissions\RoleStore;
use Bfm\Core\Permissions\ToolAccess;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Permissions\UserLinkStore;
use Bfm\Core\Projects\MembershipService;
use Bfm\Core\Projects\ProjectTree;

/**
 * Every change to a person (C8-BUILDPLAN.md section 4), for the People
 * pages (Deps::people(), Permissions as the guard) and the command-line
 * tools (ToolAccess) alike, as RoleService is for roles, so a tool and a
 * page can never disagree.
 *
 * Part 1:
 *   add()             a person with a typed password (Q1 A, second way)
 *   change()          display name and login name
 *   switchOff/On()    logins ended, emailed links deleted (Q9 A); undone
 * Part 2:
 *   invite()          a person with no password, mailed a link (Q1 A, Q2 A)
 *   resendInvite()    a new link; the old one stops working
 *   list() person()   the People list and a person's page (Q6 A)
 *   setPassword()     typed, with the Q3 tick box (Q11 A); also the person
 *                     responsible for them (Q8 A)
 *   sendReset()       the "Forgot your password" link and mail (Q11 A)
 *   endLogins()       every login ended; also the person responsible (Q8 A)
 *   removePasskey()   one passkey, with C6's notice
 *   setContact()      send a confirmation link, mark it confirmed (with the
 *                     tick), or remove it (Q12 A)
 *   setOwner()        Make / Remove Owner, the Owner's own password typed
 *                     again (Q14 A)
 *   addLink() removeLink() setCopies()   "Responsible for" (Q13 A)
 *   emailChoices()    C6's "Email me about", read-only
 * Part 3:
 *   removeDetails()   Remove personal details (Q10 A, P-1 A): a switched-off
 *                     person becomes "Former member {id}" everywhere, the
 *                     log's written names and addresses included
 *
 * The Q7 rule, in one place (mayChange()), for a web request:
 *   - users.manage, checked against the logged-in person;
 *   - not while acting for someone (decision 1 in C8-DECISIONS-TO-CHECK.md);
 *   - a change to an Owner only by an Owner;
 *   - nobody does to themselves here what would lock them out mid-click or
 *     belongs on their own account pages.
 * The person-responsible path (helpPath()): someone with a "responsible
 * for" link to an active, non-Owner person may set that person's password
 * and end their logins, and nothing else; not while acting for anyone.
 *
 * Every refusal is a PeopleRefused with plain words; a missing permission
 * is a 403. Every change is logged in the same transaction, as a security
 * entry (core/Log/action-list.php). Mail goes after the commit.
 */
final class PeopleService
	{
	/** users.display_name is VARCHAR(100). */
	public const NAME_MAX = 100;

	/** The People list's page size (Q6 A). */
	public const PAGE_SIZE = 50;

	/**
	 * Where a "Set a password" or "End all logins" request came from, so
	 * each place uses only its own rule (helpPath()).
	 */
	public const AREA_ANY     = 'any';
	public const AREA_ADMIN   = 'admin';
	public const AREA_ACCOUNT = 'account';

	/** Mail outcomes the pages turn into words. */
	public const MAIL_SENT     = 'sent';
	public const MAIL_RETRYING = 'retrying';
	public const MAIL_FAILED   = 'failed';

	public function __construct(
		private readonly Permissions|ToolAccess $guard,
		private readonly PeopleStore $people,
		private readonly UserAccessStore $access,
		private readonly RoleStore $roles,
		private readonly SessionStore $sessions,
		private readonly PermissionEngine $engine,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
		private readonly PasswordPolicy $policy,
		private readonly string $siteHost,
		private readonly RoleService $roleService,
		private readonly MembershipService $members,
		private readonly UserLinkStore $links,
		private readonly CredentialStore $users,
		private readonly EmailTokens $tokens,
		private readonly ContactMail $contactMail,
		private readonly ResetRequests $resetRequests,
		private readonly LoginThrottle $throttle,
		private readonly PasskeyStore $passkeys,
		private readonly SecurityNotices $notices,
		private readonly NotificationStore $notify,
		private readonly NotifyKinds $kinds,
		private readonly Mailer $mailer,
		private readonly AuthConfig $auth,
		private readonly Logger $logger,
		// Part 3: Remove personal details changes the log's written names
		// through the one class allowed to change log rows (P-1 A). Without
		// it removeDetails() refuses.
		private readonly ?LogRetention $logRetention = null,
		// M1 Part 10b step 20d: the modules on for the account, so a person's
		// mail choices list only their kinds (NotifyKinds::onlyFor). Without
		// it, every kind on the site's list.
		private readonly ?\Closure $modulesOn = null,
	)
		{
		}

	// ================================================================ add

	/**
	 * Makes a person with a password the administrator typed (Q1 A). The
	 * contact address, when given, is stored unconfirmed (the page then
	 * offers its confirmation). Site roles and the Limit are given only by
	 * someone who holds "Manage roles" (B3); anyone else's new person gets
	 * site role Member and Limit Full (P-3 A), as bin/add-user.php does.
	 * $projects (Q4 A): project id => project role id, each added through
	 * MembershipService in the same transaction (members.manage there).
	 *
	 * @param ?list<int> $siteRoleIds null: the starting choice (P-3 A)
	 * @param array<int,int> $projects
	 * @return int the new person's id
	 * @throws PeopleRefused
	 */
	public function add(
		string $displayName,
		string $loginName,
		?string $contact,
		string $password,
		bool $mustChange,
		?array $siteRoleIds = null,
		?int $limitId = null,
		array $projects = [],
	): int
		{
		return $this->create('typed', $displayName, $loginName, $contact, $password, $mustChange, $siteRoleIds, $limitId, $projects)['id'];
		}

	/**
	 * Makes an invited person (Q1 A, Q2 A): no password; a link to choose one
	 * is mailed to $contact and works auth.invite_days. Needs mail set up.
	 *
	 * @param ?list<int> $siteRoleIds
	 * @param array<int,int> $projects
	 * @return array{id:int, mail:string} mail: self::MAIL_*
	 * @throws PeopleRefused
	 */
	public function invite(
		string $displayName,
		string $loginName,
		string $contact,
		?array $siteRoleIds = null,
		?int $limitId = null,
		array $projects = [],
	): array
		{
		return $this->create('invite', $displayName, $loginName, $contact, '', false, $siteRoleIds, $limitId, $projects);
		}

	/**
	 * @param ?list<int> $siteRoleIds
	 * @param array<int,int> $projects
	 * @return array{id:int, mail:string}
	 */
	private function create(
		string $how,
		string $displayName,
		string $loginName,
		?string $contact,
		string $password,
		bool $mustChange,
		?array $siteRoleIds,
		?int $limitId,
		array $projects,
	): array
		{
		$this->authorizeManage();

		$fields = [];
		$name   = self::cleanName($displayName, $fields);
		$login  = $this->cleanLogin($loginName, null, $fields);
		$addr   = $this->cleanContact($contact, $fields);

		if ($how === 'invite')
			{
			if ($addr === null && !isset($fields['contact']))
				{
				$fields['contact'] = 'An invitation needs a contact address to go to.';
				}

			if (!$this->mailer->isSetUp())
				{
				$fields['how'] = 'Mail is not set up on this site, so no invitation can be sent. Type a starting password instead.';
				}
			}
		elseif ($password === '')
			{
			$fields['password'] = 'Type a starting password.';
			}
		else
			{
			$problems = $this->policy->validate($password, [
				'login'   => $login,
				'name'    => $name,
				'contact' => (string) $addr,
				'host'    => $this->siteHost,
				]);

			if ($problems !== [])
				{
				$fields['password'] = implode(' ', $problems);
				}
			}

		if (($siteRoleIds !== null || $limitId !== null) && !$this->mayGiveRoles())
			{
			throw new Forbidden('Giving roles needs "Manage roles".');
			}

		[$roleIds, $limit] = $this->startingAccess($siteRoleIds, $limitId, $fields);
		$projects          = self::cleanProjects($projects, $fields);

		if ($fields !== [])
			{
			throw new PeopleRefused(self::fieldsMessage($fields), $fields);
			}

		$hash = $how === 'typed' ? PasswordHasher::hash($password) : null;

		[$id, $token] = $this->inTransaction(function () use ($how, $login, $name, $addr, $hash, $mustChange, $roleIds, $limit, $projects): array
			{
			// Checked again inside the transaction: the unique key would
			// refuse a race anyway, with a less helpful message.
			if ($this->people->loginTaken($login))
				{
				throw new PeopleRefused("Someone already has the login name {$login}.", ['login' => 'That login name is taken.']);
				}

			$id = $how === 'invite'
				? $this->people->createInvited($login, $name, (string) $addr, $limit['id'])
				: $this->people->create($login, $name, $addr, (string) $hash, $mustChange, $limit['id']);

			foreach ($roleIds as $rid)
				{
				$this->access->addSiteRole($id, $rid);
				}

			$this->logger()->record('user.created', 'user', $id, null, [
				'login'       => $login,
				'site_roles'  => array_values(array_map(fn (int $rid): string => $this->roles->find($rid)['name'] ?? '#' . $rid, $roleIds)),
				'limit'       => $limit['name'],
				'how'         => $how,
				'must_change' => $mustChange,
				'contact'     => $addr !== null,
				], $name);

			// Q4 A: each project through the members code, which checks
			// members.manage there; a refusal undoes the whole add.
			// Deepest first (E2 Part 5, 12-07): a sub-project takes in its
			// parent's members, so after the parent the person is already a
			// member of the child and MembershipService::add() refuses them
			// ("No such active person"). Child first gives the child its own
			// role, then the parent its own, as the form asked.
			foreach ($this->deepestFirst($projects) as $pid => $rid)
				{
				try
					{
					$this->members->add($pid, $id, $rid);
					}
				catch (RoleRefused $e)
					{
					throw new PeopleRefused($e->getMessage(), ['projects' => $e->getMessage()]);
					}
				}

			$token = null;

			if ($how === 'invite')
				{
				$token = $this->issueInvite($id, (string) $addr);
				$this->logger()->record('user.invited', 'user', $id, null, ['to' => $addr, 'days' => $this->auth->inviteDays], $name);
				}

			return [$id, $token];
			});

		$mail = $token === null ? '' : $this->sendInvite($id, $name, $login, (string) $addr, $token);

		return ['id' => $id, 'mail' => $mail];
		}

	/**
	 * "Send again" (Q2 A): a new link; the old one stops working.
	 *
	 * @return string self::MAIL_*
	 * @throws PeopleRefused
	 */
	public function resendInvite(int $userId): string
		{
		$p = $this->target($userId);
		$this->mayChange($p, null);

		if (!$p['invited'] || $p['hasPassword'])
			{
			throw new PeopleRefused('This person has already joined: there is no invitation to send again.');
			}

		if (!$p['active'] || $p['removed'])
			{
			throw new PeopleRefused('This person is switched off. Switch them on first.');
			}

		if ($p['contact'] === null)
			{
			throw new PeopleRefused('This person has no contact address to send the invitation to. Set one, or set a password instead.');
			}

		if (!$this->mailer->isSetUp())
			{
			throw new PeopleRefused('Mail is not set up on this site. Set a password for them instead.');
			}

		$token = $this->inTransaction(function () use ($p): string
			{
			$token = $this->issueInvite($p['id'], (string) $p['contact']);
			$this->logger()->record('user.invite_resent', 'user', $p['id'], null, ['to' => $p['contact'], 'days' => $this->auth->inviteDays], $p['name']);

			return $token;
			});

		return $this->sendInvite($p['id'], $p['name'], $p['login'], (string) $p['contact'], $token);
		}

	// ============================================================== read

	/**
	 * The People list (Q6 A). $filters: state, text, role, page.
	 *
	 * @param array{state?:string, text?:string, role?:?int, page?:int} $filters
	 * @return array{rows:list<array<string,mixed>>, total:int, page:int, pages:int, siteRoles:list<array{id:int,name:string}>, zone:string}
	 */
	public function list(array $filters): array
		{
		$this->authorizeManage();

		$all   = $this->roles->all();
		$state = in_array($filters['state'] ?? '', ['active', 'off', 'invited', 'removed'], true) ? (string) $filters['state'] : '';
		$text  = mb_substr(trim((string) ($filters['text'] ?? '')), 0, 100, 'UTF-8');
		$role  = $filters['role'] ?? null;
		$role  = ($role !== null && ($all[$role]['scope'] ?? null) === 'site') ? $role : null;
		$page  = max(1, (int) ($filters['page'] ?? 1));

		$found = $this->people->listPage($state, $text, $role, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
		$held  = $this->people->siteRolesOf(array_column($found['rows'], 'id'));
		$rows  = [];

		foreach ($found['rows'] as $r)
			{
			$rows[] = $r + [
				'state'     => self::stateOf($r['removed'], $r['active'], $r['invited'] !== null),
				'siteRoles' => array_values(array_map(static fn (int $rid): string => $all[$rid]['name'] ?? ('#' . $rid), $held[$r['id']] ?? [])),
				'limit'     => $r['limitId'] === null ? null : ($all[$r['limitId']]['name'] ?? null),
				];
			}

		$siteRoles = [];

		foreach ($all as $r)
			{
			if ($r['scope'] === 'site')
				{
				$siteRoles[] = ['id' => $r['id'], 'name' => $r['name']];
				}
			}

		return [
			'rows'      => $rows,
			'total'     => $found['total'],
			'page'      => $page,
			'pages'     => max(1, (int) ceil($found['total'] / self::PAGE_SIZE)),
			'siteRoles' => $siteRoles,
			'zone'      => $this->viewerZone(),
			];
		}

	/**
	 * Everything on a person's page (section 6). Times are Unix seconds;
	 * 'zone' is the reader's.
	 *
	 * @return array<string,mixed>
	 */
	public function person(int $userId): array
		{
		$p   = $this->target($userId);
		$me  = $this->guard instanceof Permissions ? (int) $this->guard->actorId() : 0;
		$all = $this->roles->all();
		$d   = $this->people->details($userId) ?? [];

		$names = [];

		foreach ($this->access->everyone() as $x)
			{
			$names[$x['id']] = $x;
			}

		// Projects they belong to; one the reader may not see is counted, not named.
		$projects = [];
		$hidden   = 0;
		$tree     = $this->engine->projects();
		$seeAll   = $this->guard instanceof ToolAccess || $this->guard->can('projects.join_any');

		foreach (array_keys($tree) as $pid)
			{
			if (ProjectTree::firstWith($tree, $pid, 'deletedAt') !== null)
				{
				continue;
				}

			$m = $this->engine->membership($userId, $pid);

			if ($m === null || $m['row']['state'] !== 'member')
				{
				continue;
				}

			// Joining any project lets the reader see it named; its Members page still needs "view".
			$open = $this->guard instanceof ToolAccess || $this->guard->can('project.view', $pid);

			if (!$seeAll && !$open)
				{
				$hidden++;
				continue;
				}

			$role       = $m['row']['roleId'] === null ? null : $this->engine->role($m['row']['roleId']);
			$projects[] = [
				'id'        => $pid,
				'name'      => (string) ($this->engine->project($pid)['name'] ?? ''),
				'role'      => $role['name'] ?? null,
				'inherited' => $m['inherited'],
				'open'      => $open,
				];
			}

		usort($projects, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

		$copiesOwn = $this->notify->copies($userId);
		$forList   = [];

		foreach ($this->links->responsibleFor($userId) as $fid)
			{
			$forList[] = ['id' => $fid, 'name' => $names[$fid]['name'] ?? ('#' . $fid), 'copies' => $copiesOwn[$fid] ?? false];
			}

		$byList = [];

		foreach ($this->links->responsiblePeople($userId) as $rid)
			{
			$byList[] = ['id' => $rid, 'name' => $names[$rid]['name'] ?? ('#' . $rid), 'copies' => $this->notify->copies($rid)[$userId] ?? false];
			}

		$logins = [];

		foreach ($this->sessions->listForUser($userId) as $s)
			{
			$logins[] = [
				'device'  => UserAgentLabel::describe($s['agent']),
				'ip'      => (string) $s['ip'],
				'method'  => $s['method'] === 'passkey' ? 'Passkey' : 'Password',
				'started' => $s['createdUnix'],
				'seen'    => $s['seenUnix'],
				];
			}

		$viewerOwner = $this->guard instanceof ToolAccess || (bool) ($this->engine->facts($me)['owner'] ?? false);
		$siteRoleIds = $this->access->siteRoleIds($userId);

		return [
			'person'      => $p,
			'state'       => self::stateOf($p['removed'], $p['active'], $p['invited'] && !$p['hasPassword']),
			'details'     => $d,
			'inviteEnds'  => $this->people->inviteExpires($userId),
			'inviteMade'  => $this->people->inviteEverMade($userId),
			'siteRoles'   => array_values(array_map(static fn (int $rid): string => $all[$rid]['name'] ?? ('#' . $rid), $siteRoleIds)),
			'limit'       => $p['limitId'] === null ? null : ($all[$p['limitId']]['name'] ?? null),
			'projects'    => $projects,
			'hidden'      => $hidden,
			'logins'      => $logins,
			'passkeys'    => $this->passkeys->listFor($userId),
			'responsibleFor'    => $forList,
			'responsiblePeople' => $byList,
			'linkChoices' => array_values(array_filter(
				array_map(static fn (array $x): array => ['id' => $x['id'], 'name' => $x['name'], 'login' => $x['login'], 'owner' => $x['owner'], 'active' => $x['active']], $names),
				static fn (array $x): bool => $x['active'] && $x['id'] !== $userId,
				)),
			'self'        => $p['id'] === $me,
			'viewerOwner' => $viewerOwner,
			'mayChange'   => !$p['owner'] || $viewerOwner,
			'canRoles'    => $this->mayGiveRoles(),
			'mailOn'      => $this->mailer->isSetUp(),
			'email'       => $this->emailChoicesOf($userId),
			'zone'        => $this->viewerZone(),
			];
		}

	/**
	 * C6's "Email me about" for one person, read-only, and whether mail can
	 * reach them at all.
	 *
	 * @return array{rows:list<array{name:string, choice:string, security:bool}>, reachable:bool, why:string, summaryHour:int}
	 */
	private function emailChoicesOf(int $userId): array
		{
		$prefs  = $this->notify->prefs($userId);
		$person = $this->notify->person($userId);
		$rows   = [];

		foreach ($this->modulesOn === null ? $this->kinds->all() : $this->kinds->onlyFor(($this->modulesOn)()) as $k)
			{
			$rows[] = [
				'name'     => $this->kinds->name($k),
				'choice'   => self::choiceWords($this->kinds->delivery($k, $prefs[$k] ?? null)),
				'security' => $this->kinds->isSecurity($k),
				];
			}

		$why = '';

		if (!$this->mailer->isSetUp())
			{
			$why = 'Mail is not set up on this site.';
			}
		elseif ($person === null || $person['email'] === null)
			{
			$why = 'They have no contact address.';
			}
		elseif (!$person['confirmed'])
			{
			$why = 'Their contact address is not confirmed.';
			}

		return ['rows' => $rows, 'reachable' => $why === '', 'why' => $why, 'summaryHour' => (int) ($person['summaryHour'] ?? 0)];
		}

	/**
	 * The add form's "Add to projects" list (Q4 A): projects where the adder
	 * may manage members, and the project roles.
	 *
	 * 'member' is the project role shown chosen at the start: the starting
	 * Contributor (keyed 'contributor'), else the first in the list.
	 *
	 * @return array{projects:list<array{id:int, name:string, depth:int}>, roles:list<array{id:int, name:string}>, member:?int}
	 */
	public function addChoices(): array
		{
		$this->authorizeManage();

		$roles  = $this->members->projectRoles();
		$member = null;

		foreach ($this->roles->all() as $r)
			{
			if ($r['scope'] === 'project' && $r['key'] === 'contributor')
				{
				$member = $r['id'];
				}
			}

		$member ??= $roles[0]['id'] ?? null;

		if (!$this->guard instanceof Permissions)
			{
			return ['projects' => [], 'roles' => $roles, 'member' => $member];
			}

		$out = [];

		foreach ($this->members->projectList() as $pr)
			{
			if ($pr['visible'] && $this->guard->can('members.manage', $pr['id']))
				{
				$out[] = ['id' => $pr['id'], 'name' => $pr['name'], 'depth' => $pr['depth']];
				}
			}

		return ['projects' => $out, 'roles' => $roles, 'member' => $member];
		}

	/**
	 * The site roles and Limits, for the add form (only to someone who may
	 * give roles).
	 *
	 * @return array{siteRoles:list<array{id:int,name:string,key:?string}>, limits:list<array{id:int,name:string,key:?string}>}
	 */
	public function roleChoices(): array
		{
		$this->authorizeManage();

		$out = ['siteRoles' => [], 'limits' => []];

		if (!$this->mayGiveRoles())
			{
			return $out;
			}

		foreach ($this->roles->all() as $r)
			{
			if ($r['scope'] === 'site')
				{
				$out['siteRoles'][] = ['id' => $r['id'], 'name' => $r['name'], 'key' => $r['key']];
				}
			elseif ($r['scope'] === 'limit')
				{
				$out['limits'][] = ['id' => $r['id'], 'name' => $r['name'], 'key' => $r['key']];
				}
			}

		return $out;
		}

	/** Whether this request may give site roles and Limits (B3: roles.manage). */
	public function mayGiveRoles(): bool
		{
		return $this->guard instanceof ToolAccess || $this->guard->can('roles.manage');
		}

	/**
	 * Who a "Set a password" page is about, for its heading: the People
	 * page's rule, or the person-responsible rule (Q8 A).
	 *
	 * @return array{id:int, name:string, login:string, how:string}
	 */
	public function helpTarget(int $userId, string $area = self::AREA_ANY): array
		{
		[$p, $how] = $this->helpPath($userId, 'set your own password', $area);

		return ['id' => $p['id'], 'name' => $p['name'], 'login' => $p['login'], 'how' => $how];
		}

	// ============================================================= change

	/**
	 * Changes a person's display name and login name.
	 *
	 * @return bool false when nothing changed
	 * @throws PeopleRefused
	 */
	public function change(int $userId, string $displayName, string $loginName): bool
		{
		$p      = $this->target($userId);
		$fields = [];
		$name   = self::cleanName($displayName, $fields);
		$login  = $this->cleanLogin($loginName, $userId, $fields);

		if ($fields !== [])
			{
			throw new PeopleRefused(self::fieldsMessage($fields), $fields);
			}

		$this->mayChange($p, $login !== $p['login'] ? 'change your own login name' : null);

		if ($p['removed'])
			{
			throw new PeopleRefused('This person\'s details were removed; they cannot be given new ones.');
			}

		if ($name === $p['name'] && $login === $p['login'])
			{
			return false;
			}

		return $this->inTransaction(function () use ($p, $name, $login): bool
			{
			if ($login !== $p['login'] && $this->people->loginTaken($login, $p['id']))
				{
				throw new PeopleRefused("Someone already has the login name {$login}.", ['login' => 'That login name is taken.']);
				}

			$this->people->rename($p['id'], $name, $login);

			$this->logger()->record('user.changed', 'user', $p['id'], null, array_filter([
				'name'  => $name !== $p['name'] ? ['from' => $p['name'], 'to' => $name] : null,
				'login' => $login !== $p['login'] ? ['from' => $p['login'], 'to' => $login] : null,
				]), $name);

			return true;
			});
		}

	// ======================================================= switch off/on

	/**
	 * Switches a person off (Q9 A): they cannot log in, every login of
	 * theirs ends, every emailed link of theirs is deleted. Kept as they
	 * are: memberships, roles, assignments, follows, "responsible for"
	 * links. What already stops for an inactive person, and the self-test
	 * checks: acting for them (SessionStore::find), their no-login file
	 * links (C4), notifications and mail (the permission engine and the
	 * mail jobs skip them).
	 *
	 * @return bool false when they were already off
	 * @throws PeopleRefused
	 */
	public function switchOff(int $userId): bool
		{
		$p = $this->target($userId);
		$this->mayChange($p, 'switch yourself off');

		if (!$p['active'])
			{
			return false;
			}

		return $this->inTransaction(function () use ($p): bool
			{
			if ($p['owner'] && $this->access->activeOwnerCount(true) <= 1)
				{
				throw new PeopleRefused('This is the last active Owner. Make someone else an Owner first.');
				}

			$this->people->setActive($p['id'], false);
			$ended = $this->sessions->endAllForUser($p['id']);
			$links = $this->people->deleteLinks($p['id']);

			$this->logger()->record('user.switched_off', 'user', $p['id'], null, [
				'logins_ended'  => $ended,
				'links_deleted' => $links,
				], $p['name']);

			return true;
			});
		}

	/**
	 * Switches a person back on. Ended logins stay ended. Never after
	 * Remove personal details.
	 *
	 * @return bool false when they were already on
	 * @throws PeopleRefused
	 */
	public function switchOn(int $userId): bool
		{
		$p = $this->target($userId);
		$this->mayChange($p, null);

		if ($p['removed'])
			{
			throw new PeopleRefused('This person\'s details were removed, so they cannot be switched on again.');
			}

		if ($p['active'])
			{
			return false;
			}

		return $this->inTransaction(function () use ($p): bool
			{
			$this->people->setActive($p['id'], true);
			$this->logger()->record('user.switched_on', 'user', $p['id'], null, [], $p['name']);

			return true;
			});
		}

	// =============================================== remove personal details

	/**
	 * Remove personal details (Q10 A, section 7): only for a switched-off
	 * person, never an Owner, never yourself; $typedName must be their
	 * display name as it is now (the page's confirmation). One transaction:
	 * PeopleStore::removeDetails(), then the log's written names and
	 * addresses (LogRetention::forgetPerson(), P-1 A), then one
	 * user.details_removed entry naming no one. Cannot be undone; such a
	 * person can never be switched on again.
	 *
	 * @return array{rows:array<string,int>, log:int}
	 * @throws PeopleRefused
	 */
	public function removeDetails(int $userId, string $typedName): array
		{
		$p = $this->target($userId);
		$this->mayChange($p, 'remove your own details');

		if ($this->logRetention === null)
			{
			throw new \LogicException('PeopleService: Remove personal details needs LogRetention.');
			}

		if ($p['removed'])
			{
			throw new PeopleRefused('This person\'s details were already removed.');
			}

		if ($p['owner'])
			{
			throw new PeopleRefused('An Owner\'s details cannot be removed. Remove them as an Owner first.');
			}

		if ($p['active'])
			{
			throw new PeopleRefused('Switch this person off first. Their details can be removed only once they are switched off.');
			}

		$typed = trim((string) preg_replace('/[\s\x00-\x1f\x7f]+/u', ' ', $typedName));

		if ($typed !== $p['name'])
			{
			throw new PeopleRefused('Type their name exactly as it is shown to confirm.', ['confirm' => 'Type ' . $p['name'] . ' exactly, to confirm.']);
			}

		$was = [
			'login'   => $p['login'],
			'name'    => $p['name'],
			'contact' => $p['contact'],
			'pending' => $this->people->pendingContact($p['id']),
			];

		$out = $this->inTransaction(function () use ($p, $was): array
			{
			$rows = $this->people->removeDetails($p['id'], $was);
			$log  = $this->logRetention->forgetPerson($this->people->accountId(), $p['id'], [$was['name']], PeopleStore::removedName($p['id']));

			// The id only: the name it replaced is written nowhere.
			$this->logger()->record('user.details_removed', 'user', $p['id'], null, [
				'log_entries_changed' => $log,
				'logins_ended'        => $rows['sessions'] ?? 0,
				], PeopleStore::removedName($p['id']));

			return ['rows' => $rows, 'log' => $log];
			});

		return $out;
		}

	// =========================================================== logging in

	/**
	 * Sets a password for someone (Q11 A; Q8 A for the person responsible).
	 * Their logins end, any lockout on the name and any reset or invitation
	 * link is cleared, and C6's notice goes out (always sent). $mustChange:
	 * the Q3 tick box.
	 *
	 * @return int logins ended
	 * @throws PeopleRefused
	 */
	public function setPassword(int $userId, string $password, bool $mustChange, string $area = self::AREA_ANY): int
		{
		[$p, $how] = $this->helpPath($userId, 'set your own password', $area);

		if ($p['removed'])
			{
			throw new PeopleRefused('This person\'s details were removed.');
			}

		if ($password === '')
			{
			throw new PeopleRefused('Type the new password.', ['password' => 'Type the new password.']);
			}

		$problems = $this->policy->validate($password, [
			'login'   => $p['login'],
			'name'    => $p['name'],
			'contact' => (string) $p['contact'],
			'host'    => $this->siteHost,
			]);

		if ($problems !== [])
			{
			throw new PeopleRefused(implode(' ', $problems), ['password' => implode(' ', $problems)]);
			}

		$hash = PasswordHasher::hash($password);

		$ended = $this->inTransaction(function () use ($p, $hash, $mustChange, $how): int
			{
			$this->people->setPasswordFor($p['id'], $hash, $mustChange);
			$ended   = $this->sessions->endAllForUser($p['id']);
			$cleared = $this->throttle->clear($p['login']);
			$this->tokens->deleteForUser($p['id'], 'reset');
			$invite  = $this->tokens->deleteForUser($p['id'], 'invite');

			$this->logger()->record('user.password_set', 'user', $p['id'], null, [
				'by'              => $how,
				'logins_ended'    => $ended,
				'must_change'     => $mustChange,
				'lockout_cleared' => $cleared > 0,
				'invitation_ended'=> $p['invited'] && !$p['hasPassword'] ? true : ($invite > 0),
				], $p['name']);
			// Finding 13: a contact change asked for with the old password ends.
			$this->users->endPendingContact($p['id'], $this->tokens, function (string $dropped) use ($p): void
				{
				$this->logger()->record('contact.change_canceled', 'user', $p['id'], null, ['dropped' => $dropped, 'by' => 'user.password_set'], $p['name']);
				});

			return $ended;
			});

		$this->notices->passwordSetByAdmin($p['id'], $ended, $how === 'parent' ? 'parent' : ($how === 'tool' ? 'tool' : 'page'), $mustChange);

		return $ended;
		}

	/**
	 * Ends every login of a person (the regardless list; Q8 A for the person
	 * responsible). They get C6's "your logins were ended" notice, by their
	 * choice.
	 *
	 * @return int logins ended
	 * @throws PeopleRefused
	 */
	public function endLogins(int $userId, ?Request $request = null, string $area = self::AREA_ANY): int
		{
		[$p, $how] = $this->helpPath($userId, 'end your own logins (use your Logins page)', $area);

		$ended = $this->inTransaction(function () use ($p, $how): int
			{
			$ended = $this->sessions->endAllForUser($p['id']);
			$this->logger()->record('user.logins_ended', 'user', $p['id'], null, ['by' => $how, 'count' => $ended], $p['name']);

			return $ended;
			});

		$this->notices->loginsEnded($p['id'], $ended, true, $request?->clientIp(), $request?->header('User-Agent'));

		return $ended;
		}

	/**
	 * "Send a reset link" (Q11 A): the "Forgot your password" link and mail,
	 * to a confirmed contact address only; counts toward the name's daily
	 * limit.
	 *
	 * @return string self::MAIL_*
	 * @throws PeopleRefused
	 */
	public function sendReset(int $userId, ?Request $request = null): string
		{
		$p = $this->target($userId);
		$this->mayChange($p, 'send yourself a reset link here (use the "Forgot your password" page)');

		if (!$p['active'] || $p['removed'])
			{
			throw new PeopleRefused('This person is switched off.');
			}

		if (!$p['hasPassword'])
			{
			throw new PeopleRefused('This person has not joined yet. Send the invitation again instead.');
			}

		if (!$this->mailer->isSetUp())
			{
			throw new PeopleRefused(PasswordResetService::notSetUpMessage());
			}

		$state = $this->users->contactState($p['id']);

		if ($state === null || $state['email'] === null || !$state['verified'])
			{
			throw new PeopleRefused('A reset link goes only to a confirmed contact address, and this person has none. Set a password instead.');
			}

		if ($this->resetRequests->isOverLimit($p['login'], $request?->clientIp(), $this->auth->resetRequestsPerDay))
			{
			throw new PeopleRefused('This login has had ' . $this->auth->resetRequestsPerDay . ' reset links today, the most allowed. Set a password instead, or clear the count on the Locked-out users page.');
			}

		$to    = (string) $state['email'];
		$token = $this->inTransaction(function () use ($p, $to, $request): string
			{
			$this->resetRequests->record($p['login'], $request?->clientIp());
			$this->tokens->deleteForUser($p['id'], 'reset');
			$token = $this->tokens->issue($p['id'], 'reset', null, $this->auth->resetLinkMinutes * 60);
			$this->logger()->record('user.reset_sent', 'user', $p['id'], null, ['to' => PasswordResetService::maskAddress($to)], $p['name']);

			return $token;
			});

		try
			{
			$result = $this->mailer->sendNow('reset', $to, 'mail/password-reset', [
				'displayName' => $p['name'],
				'loginName'   => $p['login'],
				'token'       => $token,
				'validFor'    => PasswordResetService::duration($this->auth->resetLinkMinutes),
				], $p['name']);
			}
		catch (\InvalidArgumentException $e)
			{
			$this->tokens->deleteForUser($p['id'], 'reset');
			$this->logger->log('error', 'Reset link from the People page: address refused by the mailer.', ['user_id' => $p['id'], 'reason' => $e->getMessage()]);

			return self::MAIL_FAILED;
			}

		return match ($result->state)
			{
			SendResult::SENT     => self::MAIL_SENT,
			SendResult::RETRYING => self::MAIL_RETRYING,
			default              => self::MAIL_FAILED,
			};
		}

	/** How long a reset link works, in words, for the page. */
	public function resetFor(): string
		{
		return PasswordResetService::duration($this->auth->resetLinkMinutes);
		}

	/** How long an invitation link works, in words, for the page. */
	public function inviteFor(): string
		{
		$days = $this->auth->inviteDays;

		return $days . ($days === 1 ? ' day' : ' days');
		}

	/**
	 * Removes one of a person's passkeys, with C6's "A passkey was removed"
	 * notice (by their choice).
	 *
	 * @return bool false when they had no such passkey
	 * @throws PeopleRefused
	 */
	public function removePasskey(int $userId, int $passkeyId, ?Request $request = null): bool
		{
		$p = $this->target($userId);
		$this->mayChange($p, 'remove your own passkeys here (use your Passkeys page)');

		$label = null;

		foreach ($this->passkeys->listFor($p['id']) as $k)
			{
			if ($k['id'] === $passkeyId)
				{
				$label = $k['label'];
				}
			}

		if ($label === null)
			{
			return false;
			}

		$removed = $this->inTransaction(function () use ($p, $passkeyId, $label): bool
			{
			if (!$this->passkeys->remove($p['id'], $passkeyId))
				{
				return false;
				}

			// Finding 16 (Danny's A): every login it made ends with it.
			$ended = $this->sessions->endForPasskey($p['id'], $passkeyId);
			$this->logger()->record('passkey.removed', 'user', $p['id'], null, ['label' => $label, 'by_admin' => true, 'logins_ended' => $ended], $p['name']);

			return true;
			});

		if ($removed)
			{
			$this->notices->passkeyRemoved($p['id'], (string) $label, $request?->clientIp(), $request?->header('User-Agent'));
			}

		return $removed;
		}

	// ==================================================== contact address

	/**
	 * An administrator changes someone's contact address (Q12 A).
	 *
	 *   $how 'send'       stored as waiting (or, with nothing confirmed to
	 *                     protect, at once, unconfirmed) and a confirmation
	 *                     link sent to it, as B2; the confirmed address keeps
	 *                     working until the link is used, and then gets B2's
	 *                     "changed" notice with Undo
	 *   $how 'confirmed'  used at once, confirmed; needs $vouched (the tick
	 *                     box "I have checked this address belongs to them");
	 *                     the old confirmed address is told, WITHOUT Undo
	 *                     (decision 13 A, Danny 2026-10-20)
	 *   $how 'remove'     no address; reset links can no longer reach them;
	 *                     the old confirmed address is told, without Undo
	 *
	 * Returns a code for the page: 'sent', 'retrying', 'failed', 'confirmed',
	 * 'removed', 'unchanged'.
	 *
	 * @throws PeopleRefused
	 */
	public function setContact(int $userId, ?string $address, string $how, bool $vouched = false): string
		{
		$p = $this->target($userId);
		$this->mayChange($p, 'change your own contact address here (use your Contact address page)');

		if ($p['removed'])
			{
			throw new PeopleRefused('This person\'s details were removed.');
			}

		if (!in_array($how, ['send', 'confirmed', 'remove'], true))
			{
			throw new PeopleRefused('Choose how the address is checked.', ['how' => 'Choose how the address is checked.']);
			}

		$before = $this->users->contactState($p['id']) ?? ['email' => null, 'verified' => false, 'pending' => null];
		$old    = $before['email'];
		$oldOk  = $old !== null && $before['verified'];

		if ($how === 'remove')
			{
			if ($old === null && $before['pending'] === null)
				{
				return 'unchanged';
				}

			$this->inTransaction(function () use ($p, $old): void
				{
				$this->users->replaceContact($p['id'], null, false);
				$this->tokens->deleteForUser($p['id'], 'contact_confirm');
				$this->tokens->deleteForUser($p['id'], 'reset');
				// C8 Part 3 (decision 31): an Undo link from an earlier change
				// would let whoever holds it reverse this one and set the
				// password, as bin/set-contact.php always said.
				$this->tokens->deleteForUser($p['id'], 'contact_undo');
				$this->logger()->record('user.contact_set', 'user', $p['id'], null, ['from' => $old, 'to' => null], $p['name']);
				});

			if ($oldOk)
				{
				$this->contactMail->queueAdminChangedNotice($p['id'], (string) $old, null, $p['name'], $p['login']);
				}

			return 'removed';
			}

		$fields = [];
		$addr   = $this->cleanContact($address, $fields);

		if ($addr === null && $fields === [])
			{
			$fields['contact'] = 'Type the new address. To take it away, use "Remove the address".';
			}

		if ($how === 'confirmed' && !$vouched)
			{
			$fields['vouched'] = 'Tick the box to say you have checked this address belongs to them.';
			}

		if ($how === 'send' && !$this->mailer->isSetUp())
			{
			$fields['how'] = 'Mail is not set up on this site, so no confirmation link can be sent. Mark it confirmed instead.';
			}

		if ($fields !== [])
			{
			throw new PeopleRefused(self::fieldsMessage($fields), $fields);
			}

		$addr = (string) $addr;

		if ($how === 'confirmed')
			{
			if ($addr === $old && $before['verified'] && $before['pending'] === null)
				{
				return 'unchanged';
				}

			$this->inTransaction(function () use ($p, $addr, $old, $oldOk): void
				{
				$this->users->replaceContact($p['id'], $addr, true);
				$this->tokens->deleteForUser($p['id'], 'contact_confirm');
				// Decision 31: no earlier Undo link may reverse this change.
				$this->tokens->deleteForUser($p['id'], 'contact_undo');

				if ($oldOk && $old !== $addr)
					{
					// Reset links sent to the old address stop working.
					$this->tokens->deleteForUser($p['id'], 'reset');
					}

				$this->logger()->record('user.contact_set', 'user', $p['id'], null, ['from' => $old, 'to' => $addr, 'confirmed' => true], $p['name']);
				});

			if ($oldOk && $old !== $addr)
				{
				$this->contactMail->queueAdminChangedNotice($p['id'], (string) $old, $addr, $p['name'], $p['login']);
				}

			return 'confirmed';
			}

		// 'send': B2's way.
		if ($addr === $old && $before['verified'])
			{
			if ($before['pending'] !== null)
				{
				// Going back to the confirmed one: drop the waiting change.
				$this->inTransaction(function () use ($p, $before): void
					{
					$this->users->setPendingContact($p['id'], null);
					$this->tokens->deleteForUser($p['id'], 'contact_confirm');
					$this->logger()->record('user.contact_set', 'user', $p['id'], null, ['dropped' => $before['pending']], $p['name']);
					});
				}

			return 'unchanged';
			}

		$waiting = $oldOk && $old !== $addr;

		if ($addr !== $before['pending'] && !($addr === $old && !$before['verified']))
			{
			$this->inTransaction(function () use ($p, $addr, $old, $waiting): void
				{
				if ($waiting)
					{
					$this->users->setPendingContact($p['id'], $addr);
					}
				else
					{
					$this->users->replaceContact($p['id'], $addr, false);
					}

				$this->tokens->deleteForUser($p['id'], 'contact_confirm');
				$this->logger()->record('user.contact_set', 'user', $p['id'], null, ['from' => $old, 'to' => $addr, 'confirmed' => false, 'waiting' => $waiting], $p['name']);
				});
			}

		return match ($this->contactMail->sendConfirmation($p['id'], $addr, $p['name'], $p['login']))
			{
			ContactMail::SENT     => self::MAIL_SENT,
			ContactMail::RETRYING => self::MAIL_RETRYING,
			default               => self::MAIL_FAILED,
			};
		}

	/** How long a confirmation link works, in words, for the page. */
	public function confirmFor(): string
		{
		return $this->contactMail->confirmFor();
		}

	/** Whether mail is set up on this site (the tools' messages; C8 step 14). */
	public function mailIsSetUp(): bool
		{
		return $this->mailer->isSetUp();
		}

	// ============================================================== Owner

	/**
	 * Make or remove an Owner (Q14 A). Owners only; the Owner's own current
	 * password typed again, under the login lockout (as the account pages).
	 * The last active Owner stays one (RoleService).
	 *
	 * @return bool false when nothing changed
	 * @throws PeopleRefused
	 */
	public function setOwner(int $userId, bool $owner, string $currentPassword, ?Request $request = null): bool
		{
		$p  = $this->target($userId);
		$me = $this->guard instanceof Permissions ? (int) $this->guard->actorId() : 0;

		if ($this->guard instanceof Permissions && !($this->engine->facts($me)['owner'] ?? false))
			{
			throw new Forbidden('Only an Owner can make or remove an Owner.');
			}

		if ($owner && (!$p['active'] || $p['removed'] || !$p['hasPassword']))
			{
			throw new PeopleRefused('Only an active person who has joined can be made an Owner.');
			}

		if ($this->guard instanceof Permissions)
			{
			$problem = $this->checkOwnPassword($me, $currentPassword, $request);

			if ($problem !== null)
				{
				throw new PeopleRefused($problem, ['password' => $problem]);
				}
			}

		try
			{
			return $this->roleService->setOwner($p['id'], $owner);
			}
		catch (RoleRefused $e)
			{
			throw new PeopleRefused($e->getMessage());
			}
		}

	// ==================================================== responsible for

	/**
	 * $responsibleId becomes responsible for $forUserId (Q13 A), through
	 * RoleService (users.manage; nobody for themselves or for an Owner).
	 *
	 * @return bool false when the link already existed
	 * @throws PeopleRefused
	 */
	public function addLink(int $responsibleId, int $forUserId): bool
		{
		$this->authorizeManage();

		$for = $this->people->find($forUserId);
		$by  = $this->people->find($responsibleId);

		if ($for === null || $by === null)
			{
			throw new PeopleRefused('No such person on this site.');
			}

		if (!$by['active'] || $by['removed'])
			{
			throw new PeopleRefused($by['name'] . ' is switched off, so cannot be made responsible for anyone.');
			}

		try
			{
			return $this->roleService->addLink($responsibleId, $forUserId);
			}
		catch (RoleRefused $e)
			{
			throw new PeopleRefused($e->getMessage());
			}
		}

	/** @throws PeopleRefused */
	public function removeLink(int $responsibleId, int $forUserId): bool
		{
		$this->authorizeManage();

		try
			{
			return $this->roleService->removeLink($responsibleId, $forUserId);
			}
		catch (RoleRefused $e)
			{
			throw new PeopleRefused($e->getMessage());
			}
		}

	/**
	 * The "copies of their notifications" choice on one link (C6 stores it
	 * in user_links.copy_notices).
	 *
	 * @return bool false when it was already so
	 * @throws PeopleRefused
	 */
	public function setCopies(int $responsibleId, int $forUserId, bool $on): bool
		{
		$this->authorizeManage();

		$now = $this->notify->copies($responsibleId);

		if (!array_key_exists($forUserId, $now))
			{
			throw new PeopleRefused('There is no such "responsible for" link.');
			}

		if ($now[$forUserId] === $on)
			{
			return false;
			}

		return $this->inTransaction(function () use ($responsibleId, $forUserId, $on): bool
			{
			$this->notify->setCopies($responsibleId, $forUserId, $on);
			$this->logger()->record('user_link.copies_set', 'user', $forUserId, null, ['responsible' => $responsibleId, 'copies' => $on]);

			return true;
			});
		}

	// ============================================================= rules

	/**
	 * The Q7 rule. $selfRefusal: words for what nobody may do to themselves
	 * here ("switch yourself off"), or null when doing it to yourself is
	 * allowed. A tool (ToolAccess) is trusted and skips the person checks;
	 * the last-Owner rule still applies to it, in switchOff().
	 *
	 * @param array{id:int, owner:bool} $p
	 */
	private function mayChange(array $p, ?string $selfRefusal): void
		{
		if ($this->guard instanceof ToolAccess)
			{
			return;
			}

		$this->authorizeManage();

		$me = (int) $this->guard->actorId();

		if ($p['owner'] && !($this->engine->facts($me)['owner'] ?? false))
			{
			throw new Forbidden('Only an Owner can change an Owner.');
			}

		if ($selfRefusal !== null && $p['id'] === $me)
			{
			throw new PeopleRefused("You cannot {$selfRefusal} here.");
			}

		$this->mustNotOutrankMe($me, $p);
		}

	/**
	 * E2 6d (finding 19, Danny's A): no change to someone's login, password,
	 * contact address, passkeys or state by a person who lacks one of their
	 * site permissions (users.manage without roles.manage could otherwise
	 * set an Admin's password and log in as them). A 403 naming the
	 * permission.
	 *
	 * @param array{id:int, name:string} $p
	 * @throws Forbidden
	 */
	private function mustNotOutrankMe(int $me, array $p): void
		{
		if ($p['id'] === $me)
			{
			return;
			}

		$registry = $this->engine->registry();

		foreach ($registry->names(PermissionRegistry::SITE) as $perm)
			{
			if ($this->engine->allows($p['id'], $perm) && !$this->engine->allows($me, $perm))
				{
				throw new Forbidden($p['name'] . ' may "' . ($registry->get($perm)['label'] ?? $perm)
					. '" across the site and you may not, so only someone who may do that too can change their login.');
				}
			}
		}

	/**
	 * Who may help with someone's login (setPassword, endLogins): a tool;
	 * "Manage people" under the Q7 rule ('page'); or the person responsible
	 * for them (Q8 A, 'parent'): a link from me to them, they active and not
	 * an Owner. Never while acting for someone. Anyone else gets a 403 that
	 * says nothing about whether the person exists.
	 *
	 * $area (C8 Part 4, found by c8-pages-check): the People pages pass
	 * AREA_ADMIN, so only the 'page' rule applies there (someone without
	 * "Manage people" gets 403, even for a person they are responsible
	 * for); /account/acting-for passes AREA_ACCOUNT, so only the 'parent'
	 * rule applies there (plan section 6: refused for anyone the person is
	 * not responsible for, administrators included). AREA_ANY, either rule,
	 * is for in-process callers that are not a page.
	 *
	 * @return array{0: array{id:int, login:string, name:string, active:bool, owner:bool, limitId:?int, contact:?string, invited:bool, removed:bool, hasPassword:bool}, 1: string}
	 */
	private function helpPath(int $userId, string $selfWords, string $area = self::AREA_ANY): array
		{
		if (!\in_array($area, [self::AREA_ANY, self::AREA_ADMIN, self::AREA_ACCOUNT], true))
			{
			throw new \InvalidArgumentException('PeopleService: unknown area "' . $area . '".');
			}

		if ($this->guard instanceof ToolAccess)
			{
			return [$this->people->find($userId) ?? throw new PeopleRefused('No such person on this site.'), 'tool'];
			}

		$me = $this->guard->actorId();

		if ($me === null)
			{
			throw new Forbidden('Log in first.');
			}

		if ($this->guard->actingFor() !== null)
			{
			throw new Forbidden('Stop acting for someone first.');
			}

		if ($area === self::AREA_ADMIN)
			{
			// The People pages: "Manage people" or nothing (403, as every
			// other page of the area).
			$this->authorizeManage();
			}

		$p = $this->people->find($userId);

		if ($area !== self::AREA_ACCOUNT && $this->guard->can('users.manage'))
			{
			if ($p === null)
				{
				throw new PeopleRefused('No such person on this site.');
				}

			$this->mayChange($p, $selfWords);

			return [$p, 'page'];
			}

		if ($p !== null && $p['id'] !== $me && !$p['owner'] && $this->links->exists($me, $p['id']))
			{
			if (!$p['active'] || $p['removed'])
				{
				throw new PeopleRefused($p['name'] . ' is switched off.');
				}

			// Finding 19: a link made before 6d, or a site role given since,
			// never lets the person responsible take over a wider login.
			$this->mustNotOutrankMe($me, $p);

			return [$p, 'parent'];
			}

		throw new Forbidden('You are not responsible for that person.');
		}

	/**
	 * users.manage, as the logged-in person, and not while acting for
	 * someone (decision 1).
	 */
	private function authorizeManage(): void
		{
		if ($this->guard instanceof ToolAccess)
			{
			return;
			}

		$this->guard->require('users.manage');

		if ($this->guard->actingFor() !== null)
			{
			throw new Forbidden('Stop acting for someone to manage people.');
			}
		}

	/**
	 * The Owner's own current password, for Make / Remove Owner. A wrong one
	 * counts toward the login lockout, as on the account pages (Q-P2 A).
	 */
	private function checkOwnPassword(int $me, string $password, ?Request $request): ?string
		{
		$mine = $this->people->find($me);

		if ($mine === null)
			{
			return 'Log in again.';
			}

		// One rule for every "your own password again" (M1 Part 5 step 12).
		return \Bfm\Core\Auth\OwnPassword::problem($this->throttle, $this->users, $me, $mine['login'], $password, $request?->clientIp());
		}

	/**
	 * A person in this account, or a refusal that says nothing about other
	 * accounts. users.manage is checked first, so someone without it gets
	 * a 403, not a hint whether the id exists.
	 *
	 * @return array{id:int, login:string, name:string, active:bool, owner:bool, limitId:?int, contact:?string, invited:bool, removed:bool, hasPassword:bool}
	 */
	private function target(int $userId): array
		{
		$this->authorizeManage();

		return $this->people->find($userId) ?? throw new PeopleRefused('No such person on this site.');
		}

	/**
	 * The site roles and Limit a new person starts with. Given ones are
	 * checked against this account's roles; otherwise Member and Full
	 * (P-3 A), or no site role when Member has been deleted.
	 *
	 * @param ?list<int> $siteRoleIds
	 * @param array<string,string> $fields
	 * @return array{0: list<int>, 1: array{id:int, name:string}}
	 */
	private function startingAccess(?array $siteRoleIds, ?int $limitId, array &$fields): array
		{
		$all = $this->roles->all();
		$ids = [];

		if ($siteRoleIds === null)
			{
			foreach ($all as $r)
				{
				if ($r['scope'] === 'site' && $r['key'] === 'member')
					{
					$ids[] = $r['id'];
					}
				}
			}
		else
			{
			foreach ($siteRoleIds as $rid)
				{
				if (($all[$rid]['scope'] ?? null) !== 'site')
					{
					$fields['site_roles'] = 'Choose site roles from the list.';
					continue;
					}

				$ids[$rid] = $rid;
				}

			$ids = array_values($ids);
			}

		$limit = null;

		if ($limitId !== null)
			{
			if (($all[$limitId]['scope'] ?? null) === 'limit')
				{
				$limit = ['id' => $limitId, 'name' => $all[$limitId]['name']];
				}
			else
				{
				$fields['limit'] = 'Choose a Limit from the list.';
				}
			}
		else
			{
			foreach ($all as $r)
				{
				if ($r['scope'] === 'limit' && $r['key'] === 'full')
					{
					$limit = ['id' => $r['id'], 'name' => $r['name']];
					}
				}

			if ($limit === null)
				{
				// No "Full" Limit (renamed keys cannot happen; deleted can).
				$fields['limit'] = 'This site has no "Full" Limit to start new people with. Someone who can manage roles can choose one.';
				}
			}

		return [$ids, $limit ?? ['id' => 0, 'name' => '']];
		}

	/**
	 * Projects to add a new person to: project id => project role id, both
	 * positive whole numbers. Whether the adder may, and whether the role is
	 * a project role, is MembershipService's to say.
	 *
	 * @param array<mixed,mixed> $projects
	 * @param array<string,string> $fields
	 * @return array<int,int>
	 */
	private static function cleanProjects(array $projects, array &$fields): array
		{
		$out = [];

		foreach ($projects as $pid => $rid)
			{
			if (!is_int($pid) || $pid < 1 || !is_int($rid) || $rid < 1)
				{
				$fields['projects'] = 'Choose a role for each ticked ' . bfm_label('project', false, true) . '.';
				continue;
				}

			$out[$pid] = $rid;
			}

		return $out;
		}

	/**
	 * The ticked projects, a sub-project before any project above it (E2 Part 5,
	 * 12-07); otherwise in the order given. An unknown id keeps its place at depth 0:
	 * MembershipService refuses it as before.
	 *
	 * @param array<int,int> $projects project id => project role id
	 * @return array<int,int>
	 */
	private function deepestFirst(array $projects): array
		{
		if (count($projects) < 2)
			{
			return $projects;
			}

		$tree  = $this->engine->projects();
		$depth = static function (int $pid) use ($tree): int
			{
			$d    = 0;
			$seen = [];

			while (isset($tree[$pid]['parentId']) && $tree[$pid]['parentId'] !== null && !isset($seen[$pid]))
				{
				$seen[$pid] = true;
				$pid        = (int) $tree[$pid]['parentId'];
				$d++;
				}

			return $d;
			};

		$order = [];
		$i     = 0;

		foreach ($projects as $pid => $rid)
			{
			$order[] = [$depth($pid), $i++, $pid, $rid];
			}

		usort($order, static fn (array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);

		$out = [];

		foreach ($order as [, , $pid, $rid])
			{
			$out[$pid] = $rid;
			}

		return $out;
		}

	/** @param array<string,string> $fields */
	private static function cleanName(string $name, array &$fields): string
		{
		$name = trim((string) preg_replace('/[\s\x00-\x1f\x7f]+/u', ' ', $name));

		if ($name === '' || mb_strlen($name, 'UTF-8') > self::NAME_MAX)
			{
			$fields['name'] = 'A name is 1 to ' . self::NAME_MAX . ' characters.';
			}

		return $name;
		}

	/** @param array<string,string> $fields */
	private function cleanLogin(string $login, ?int $exceptId, array &$fields): string
		{
		$login = LoginName::normalize($login);

		if (!LoginName::isValid($login))
			{
			$fields['login'] = 'A login name looks like an email address (it need not be a real mailbox): name@family.home.';
			}
		elseif ($this->people->loginTaken($login, $exceptId))
			{
			$fields['login'] = 'That login name is taken.';
			}

		return $login;
		}

	/** @param array<string,string> $fields */
	private function cleanContact(?string $contact, array &$fields): ?string
		{
		$contact = trim((string) $contact);

		if ($contact === '')
			{
			return null;
			}

		$contact = mb_strtolower($contact, 'UTF-8');
		$problem = ContactService::addressProblem($contact);

		if ($problem !== null)
			{
			$fields['contact'] = $problem;
			}

		return $contact;
		}

	/** @param array<string,string> $fields */
	private static function fieldsMessage(array $fields): string
		{
		return count($fields) === 1 ? (string) reset($fields) : count($fields) . ' things need fixing. Nothing was saved.';
		}

	/** The state word for the list and the page. */
	private static function stateOf(bool $removed, bool $active, bool $invited): string
		{
		return $removed ? 'removed' : (!$active ? 'off' : ($invited ? 'invited' : 'active'));
		}

	private static function choiceWords(string $delivery): string
		{
		return match ($delivery)
			{
			NotifyKinds::NOW     => 'Right away',
			NotifyKinds::SUMMARY => 'In the daily summary',
			default              => 'Don\'t email',
			};
		}

	private function viewerZone(): string
		{
		$me = $this->guard instanceof Permissions ? $this->guard->actorId() : null;

		return $me === null ? 'UTC' : $this->access->timezone($me);
		}

	/**
	 * Makes a new invitation link for $address (earlier ones deleted: one
	 * live link at a time, Q2 A). Inside the caller's transaction.
	 */
	private function issueInvite(int $userId, string $address): string
		{
		$this->tokens->deleteForUser($userId, 'invite');

		return $this->tokens->issue($userId, 'invite', $address, $this->auth->inviteDays * 86400);
		}

	/**
	 * Sends the invitation now (the administrator is waiting to hear whether
	 * it went). A stored address the mailer refuses removes the link.
	 *
	 * @return string self::MAIL_*
	 */
	private function sendInvite(int $userId, string $name, string $login, string $to, string $token): string
		{
		$days    = $this->auth->inviteDays;
		$inviter = 'The site\'s administrator';

		if ($this->guard instanceof Permissions && $this->guard->actorId() !== null)
			{
			$inviter = $this->people->find((int) $this->guard->actorId())['name'] ?? $inviter;
			}

		try
			{
			$result = $this->mailer->sendNow('invite', $to, 'mail/invite', [
				'displayName' => $name,
				'loginName'   => $login,
				'inviter'     => $inviter,
				'siteTitle'   => $this->people->siteTitle(),
				'token'       => $token,
				'validFor'    => $days . ($days === 1 ? ' day' : ' days'),
				], $name);
			}
		catch (\InvalidArgumentException $e)
			{
			$this->tokens->deleteForUser($userId, 'invite');
			$this->logger->log('error', 'Invitation not sent: address refused by the mailer.', ['user_id' => $userId, 'reason' => $e->getMessage()]);

			return self::MAIL_FAILED;
			}

		return match ($result->state)
			{
			SendResult::SENT     => self::MAIL_SENT,
			SendResult::RETRYING => self::MAIL_RETRYING,
			default              => self::MAIL_FAILED,
			};
		}

	private function logger(): ActivityLog
		{
		return $this->guard instanceof ToolAccess ? $this->log->withLabel($this->guard->label) : $this->log;
		}

	/**
	 * Runs a change in one transaction, then drops what the permission
	 * check loaded, so the next answer in this request sees it.
	 *
	 * @template T
	 * @param callable(): T $work
	 * @return T
	 */
	private function inTransaction(callable $work): mixed
		{
		$result = $this->transaction->run($work);
		$this->engine->forget();

		return $result;
		}
	}
