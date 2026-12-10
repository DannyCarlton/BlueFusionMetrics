<?php
declare(strict_types=1);

/**
 * B3 self-test (B3-BUILDPLAN.md section 13): permissions and roles against
 * the real database, in a throwaway account removed at the end.
 *
 * Builds the three setups from B3-QUESTIONS-PROPOSED.md and checks a table
 * of expected answers, then the edges:
 *
 *   1  Solo with a helper: the helper sees only their one sub-project;
 *      taken out of it, she keeps a 'left' row that gives nothing, is
 *      passed over for a project above, is listed under Left, and is
 *      added back there (M2 P7-Q13 A)
 *   2  Homeschool: parents Admin + Lead; children Basic + Restricted;
 *      subjects inherit; a grades sub-project removes the siblings; a
 *      raised role on the science fair stays limited until the Limit is
 *      lifted there (and only there); lower and remove at depth; a paid
 *      level changes no project answer (P-2a C)
 *   3  Team with a client: Lead on A, Contributor on B; the client
 *      comments on A, sees nothing else, not even an open project
 *   E  unknown and wrong-scope permissions; inactive people; the Owner
 *      needs to join (Q16 A); admin join recorded; the last Owner kept;
 *      links refused to self and to an Owner; acting for someone (project
 *      checks as them, site checks as me, logged "for", switched off when
 *      the link goes); a module permission reaches only the Owner; a role
 *      in use moves its holders before it goes; one log row per change,
 *      with the right actor; the log refuses credentials; visitors get no;
 *      wiring through services.php
 *
 *   php bin\b3-selftest.php
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("b3-selftest is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';
require_once $basePath . '/tests/throwaway-accounts.php';

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Deps;
use Bfm\Core\Error\Logger;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\AccessReport;
use Bfm\Core\Permissions\ActingForService;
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
use Bfm\Core\Projects\MembershipStore;
use Bfm\Core\Projects\ProjectStore;

$ok   = 0;
$fail = [];

$check = static function (string $label, bool $pass, string $detail = '') use (&$ok, &$fail): void
	{
	if ($pass)
		{
		$ok++;
		return;
		}
	$fail[] = $label . ($detail !== '' ? '  [' . $detail . ']' : '');
	};

$throws = static function (callable $fn, string $class): bool
	{
	try
		{
		$fn();
		}
	catch (\Throwable $e)
		{
		return $e instanceof $class;
		}
	return false;
	};

$container = new Container();
((require $basePath . '/core/services.php')(bfm_config()))($container);
$pdo = $container->get(\PDO::class);

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'b3-selftest-' . bin2hex(random_bytes(4));
@mkdir($tmp, 0775, true);

$slug      = 'selftest-' . bin2hex(random_bytes(4));
$accountId = 0;

try
	{
	// =======================================================================
	// Account, services
	// =======================================================================
	$pdo->prepare('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())')->execute(['n' => 'b3-selftest', 's' => $slug]);
	$accountId = (int) $pdo->lastInsertId();
	$keys      = bfm_selftest_seed($pdo, $accountId);

	$tenant = new TenantContext();
	$tenant->bind($accountId);

	$logger   = new Logger($tmp);
	$registry = PermissionRegistry::core();
	$auth     = AuthConfig::fromConfig([]);
	$sessions = new SessionStore($pdo, $tenant, $auth);
	$tool     = new ToolAccess('b3-selftest');
	$toolLog  = new ActivityLog($pdo, $tenant, null);

	$mkEngine = static fn (?PermissionRegistry $r = null): PermissionEngine => new PermissionEngine(
		$r ?? $registry,
		new RoleStore($pdo, $tenant),
		new UserAccessStore($pdo, $tenant),
		new ProjectStore($pdo, $tenant),
		new MembershipStore($pdo, $tenant),
		$logger,
	);

	$toolEngine = $mkEngine();

	$mkRoles = static fn (Permissions|ToolAccess $guard, ActivityLog $log, PermissionEngine $e, ?SessionContext $ctx) => new RoleService(
		$guard, new RoleStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), new UserLinkStore($pdo, $tenant),
		$e, $registry, $log, new Transaction($pdo), $ctx,
	);

	$mkMembers = static fn (Permissions|ToolAccess $guard, ActivityLog $log, PermissionEngine $e, ?SessionContext $ctx) => new MembershipService(
		$guard, new MembershipStore($pdo, $tenant), new ProjectStore($pdo, $tenant), new RoleStore($pdo, $tenant),
		new UserAccessStore($pdo, $tenant), $e, $log, new Transaction($pdo), $ctx,
	);

	$roles   = $mkRoles($tool, $toolLog, $toolEngine, null);
	$members = $mkMembers($tool, $toolLog, $toolEngine, null);

	/**
	 * A logged-in person: a real session, and the web versions of the
	 * services, checked against that person.
	 */
	$as = static function (int $uid) use ($pdo, $tenant, $sessions, $mkEngine, $mkRoles, $mkMembers): array
		{
		$new = $sessions->create($uid, 'browser', 'password', '192.0.2.1', 'b3-selftest');
		[$rec, $user] = $sessions->find($new->token);
		$ctx = new SessionContext();
		$ctx->bind($rec, $user);
		$eng  = $mkEngine();
		$perm = new Permissions($eng, $ctx);
		$log  = new ActivityLog($pdo, $tenant, $ctx);

		return [
			'token'   => $new->token,
			'ctx'     => $ctx,
			'perm'    => $perm,
			'log'     => $log,
			'roles'   => $mkRoles($perm, $log, $eng, $ctx),
			'members' => $mkMembers($perm, $log, $eng, $ctx),
			'acting'  => new ActingForService($ctx, $sessions, new UserLinkStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), $eng, $log, new Transaction($pdo)),
		];
		};

	$fullId       = $keys['full'];
	$restrictedId = $keys['restricted'];

	/** @param list<string> $siteRoles role keys */
	$mkUser = static function (string $login, array $siteRoles, string $limitKey) use ($pdo, $accountId, $keys, $roles): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_active, created_at) VALUES (:a, :l, :d, :h, :lim, 1, NOW())')
			->execute(['a' => $accountId, 'l' => $login, 'd' => ucfirst(strtok($login, '@')), 'h' => PasswordHasher::hash('Unused-pass-9x'), 'lim' => $keys[$limitKey]]);
		$id = (int) $pdo->lastInsertId();

		foreach ($siteRoles as $k)
			{
			$roles->giveSiteRole($id, $keys[$k]);
			}

		return $id;
		};

	$role = static fn (string $key): int => $keys[$key];

	/**
	 * Checks a table of [label, user, permission, project|null, expected] on a
	 * fresh engine, and that decide() always gives steps.
	 *
	 * @param list<array{0:string,1:int,2:string,3:?int,4:bool}> $rows
	 */
	$table = static function (string $group, array $rows) use ($mkEngine, $check): void
		{
		$e = $mkEngine();

		foreach ($rows as [$label, $uid, $perm, $pid, $want])
			{
			$d = $e->decide($uid, $perm, $pid);
			$check("{$group}: {$label}", $d['allowed'] === $want, implode(' | ', $d['steps']));
			$check("{$group}: {$label} (explained)", $d['steps'] !== []);
			}
		};

	// =======================================================================
	// People
	// =======================================================================
	$owner = $mkUser('owner@st.local', ['admin'], 'full');
	$roles->setOwner($owner, true);

	$solo  = $mkUser('solo@st.local', ['member'], 'full');
	$helen = $mkUser('helen@st.local', ['basic'], 'full');

	$pa = $mkUser('pa@st.local', ['admin'], 'full');
	$pb = $mkUser('pb@st.local', ['admin'], 'full');
	$k1 = $mkUser('k1@st.local', ['basic'], 'restricted');
	$k2 = $mkUser('k2@st.local', ['basic'], 'restricted');
	$k3 = $mkUser('k3@st.local', ['basic'], 'restricted');

	$s1 = $mkUser('s1@st.local', ['member'], 'full');
	$s2 = $mkUser('s2@st.local', ['member'], 'full');
	$cl = $mkUser('client@st.local', ['basic'], 'restricted');

	$check('people: made with their site roles', $mkEngine()->facts($k1)['siteRoleIds'] === [$role('basic')] && $mkEngine()->facts($pa)['siteRoleIds'] === [$role('admin')]);

	// =======================================================================
	// Setup 1: solo with a helper
	// =======================================================================
	$book  = $members->create('Book', null, $solo);
	$draft = $members->create('Draft', $book, $solo);
	$cover = $members->create('Cover', $book, $solo);
	$other = $members->create('Other', null, $solo);
	$members->add($draft, $helen, $role('contributor'));

	$table('solo', [
		['helen sees Draft',               $helen, 'project.view',   $draft, true],
		['helen does not see Book',        $helen, 'project.view',   $book,  false],
		['helen does not see Cover',       $helen, 'project.view',   $cover, false],
		['helen does not see Other',       $helen, 'project.view',   $other, false],
		['helen adds own items on Draft',  $helen, 'item.own',       $draft, true],
		['helen cannot change any item',   $helen, 'item.any',       $draft, false],
		['helen cannot manage members',    $helen, 'members.manage', $draft, false],
		['solo leads Other',               $solo,  'item.any',       $other, true],
		['solo inherits Lead into Cover',  $solo,  'members.manage', $cover, true],
		['Owner not in Book: no view',     $owner, 'project.view',   $book,  false],
	]);
	$check('solo: helen\'s project list is Draft only', $mkEngine()->visibleProjectIds($helen) === [$draft], json_encode($mkEngine()->visibleProjectIds($helen)));

	// =======================================================================
	// Setup 2: homeschool
	// =======================================================================
	$year = $members->create('Year 2026-27', null, $pa);
	$members->add($year, $pb, $role('lead'));
	foreach ([$k1, $k2, $k3] as $k)
		{
		$members->add($year, $k, $role('contributor'));
		}
	$math   = $members->create('Math', $year, $pa);
	$sci    = $members->create('Science', $year, $pa);
	$grades = $members->create('K1 grades', $year, $pa);
	$fair   = $members->create('Science fair', $year, $pa);
	$unit1  = $members->create('Math unit 1', $math, $pa);
	$members->remove($grades, $k2);
	$members->remove($grades, $k3);

	$table('homeschool', [
		['k1 sees Math (inherited)',         $k1, 'project.view',   $math,   true],
		['k1 sees Math unit 1 (depth 2)',    $k1, 'project.view',   $unit1,  true],
		['k1 sees own grades',               $k1, 'project.view',   $grades, true],
		['k2 does not see k1 grades',        $k2, 'project.view',   $grades, false],
		['k3 does not see k1 grades',        $k3, 'project.view',   $grades, false],
		['k2 still sees Math',               $k2, 'project.view',   $math,   true],
		['k1 adds own items',                $k1, 'item.own',       $math,   true],
		['k1 marks assigned items done',     $k1, 'item.done_assigned', $math, true],
		['k1 comments',                      $k1, 'comment.own',    $math,   true],
		['k1 cannot change any item',        $k1, 'item.any',       $math,   false],
		['k1 cannot mark any item done (Limit)', $k1, 'item.done_any', $math, false],
		['k1 cannot manage members',         $k1, 'members.manage', $math,   false],
		['k1 cannot change the project',     $k1, 'project.edit',   $math,   false],
		['pb (Lead) changes any item',       $pb, 'item.any',       $unit1,  true],
		['pa manages k1 grades members',     $pa, 'members.manage', $grades, true],
	]);

	// A raised role stays limited; lifting applies there and below only.
	$members->setRole($fair, $k1, $role('lead'));
	$table('fair', [
		['k1 Lead on fair, still Restricted: no members.manage', $k1, 'members.manage', $fair, false],
		['k1 Lead on fair, still Restricted: no item.any',       $k1, 'item.any',       $fair, false],
	]);
	$members->liftLimit($fair, $k1);
	$fair1 = $members->create('Fair poster', $fair, $pa);
	$table('fair lifted', [
		['k1 manages fair members',             $k1, 'members.manage', $fair,  true],
		['k1 changes any fair item',            $k1, 'item.any',       $fair,  true],
		['lift inherited by a fair sub-project', $k1, 'members.manage', $fair1, true],
		['lift does not reach Math',            $k1, 'members.manage', $math,  false],
	]);
	$check('fair: explain names the lift', str_contains(implode(' ', $mkEngine()->decide($k1, 'item.any', $fair)['steps']), 'Limit is lifted'));
	// E2 security review 6c (R-P4): the why page never names a {project} above that stops the answer (the reader may not see it).
	$whyTree = $mkEngine()->projects();
	$whyTree[$fair]['name'] = 'Zq hidden above';
	$whyTree[$fair]['archivedAt'] = '2026-01-01 00:00:00';
	$whySteps = implode(' | ', $mkEngine()->withTree($whyTree)->decide($k1, 'item.any', $fair1)['steps']);
	$check('why: an archived {project} above is not named', str_contains($whySteps, 'Archived (inside an archived {project} above it)')
		&& !str_contains($whySteps, 'Zq hidden'), $whySteps);
	$whyTree[$fair]['archivedAt'] = null;
	$whyTree[$fair]['deletedAt'] = '2026-01-01 00:00:00';
	$whySteps = implode(' | ', $mkEngine()->withTree($whyTree)->decide($k1, 'item.any', $fair1)['steps']);
	$check('why: a binned {project} above is not named', str_contains($whySteps, 'In the bin with the {project} above it')
		&& !str_contains($whySteps, 'Zq hidden'), $whySteps);
	$check('fair: restore the Limit', $members->restoreLimit($fair, $k1));
	$table('fair restored', [['k1 limited again on fair', $k1, 'members.manage', $fair, false]]);

	// E2 6d finding 18 (Danny's A): a lift does not ride a role change made by someone without roles.manage.
	$lead6 = $mkUser('lead6@st.local', ['member'], 'full');
	$members->add($fair, $lead6, $role('lead'));
	$members->setRole($fair, $k1, $role('contributor'));
	$members->liftLimit($fair, $k1);
	$L6     = $as($lead6);
	$PA6    = $as($pa);
	$ownRow = static fn (int $pid): ?array => (new MembershipStore($pdo, $tenant))->forProject($pid)[$k1] ?? null;
	$lastId = static fn (): int => (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM activity_log')->fetchColumn();
	$since  = static fn (int $after): array => array_column($pdo->query('SELECT action, details FROM activity_log WHERE id > ' . $after . ' ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC), 'details', 'action');
	$check('lift (18): the Lead has no roles.manage, the Admin has', !$L6['perm']->can('roles.manage') && $PA6['perm']->can('roles.manage'));
	$b18 = $lastId();
	$L6['members']->setRole($fair, $k1, $role('lead'));
	$t18 = $since($b18);
	$check('lift (18): a Lead raising the role brings the Limit back', ($ownRow($fair)['lifted'] ?? true) === false
		&& !$mkEngine()->allows($k1, 'members.manage', $fair) && !$mkEngine()->allows($k1, 'project.delete', $fair));
	$check('lift (18): ...logged member.limit_restored, because of the role change', isset($t18['member.role_changed'])
		&& (json_decode((string) ($t18['member.limit_restored'] ?? ''), true)['because'] ?? '') === 'role_changed', json_encode($t18));
	$members->liftLimit($fair, $k1);
	$b18 = $lastId();
	$PA6['members']->setRole($fair, $k1, $role('contributor'));
	$check('lift (18): an Admin\'s own change keeps the lift, nothing restored', ($ownRow($fair)['lifted'] ?? false) === true
		&& !isset($since($b18)['member.limit_restored']));
	$b18 = $lastId();
	$L6['members']->setRole($fair1, $k1, $role('lead'));
	$check('lift (18): on a sub-project the lift reached, a Lead\'s change gives a row with the Limit, logged',
		($ownRow($fair1)['lifted'] ?? true) === false && !$mkEngine()->allows($k1, 'members.manage', $fair1)
		&& isset($since($b18)['member.limit_restored']));
	(new MembershipStore($pdo, $tenant))->clear($fair1, $k1);
	$members->restoreLimit($fair, $k1);
	$members->setRole($fair, $k1, $role('lead'));
	$members->remove($fair, $lead6);
	$table('fair restored again', [['k1 limited again on fair (18)', $k1, 'members.manage', $fair, false]]);

	// E2 6d finding 20 (Danny's A): a row made only for a lift goes with a removal from above; one added on purpose stays.
	$k8  = $mkUser('k8@st.local', ['basic'], 'restricted');
	$p8  = $members->create('Year 8', null, $pa);
	$s8a = $members->create('Sub 8a', $p8, $pa);
	$s8b = $members->create('Sub 8b', $p8, $pa);
	$s8c = $members->create('Sub 8c', $s8b, $pa);
	$members->add($p8, $k8, $role('contributor'));
	$members->setRole($s8b, $k8, $role('contributor'));   // a row of their own, on purpose
	$rows8 = static fn (): array => (new MembershipStore($pdo, $tenant))->forUser($k8);
	$members->liftLimit($s8a, $k8);
	$check('lift (20): a lift where they inherit makes a row marked lift', ($rows8()[$s8a]['via'] ?? '') === 'lift' && ($rows8()[$s8a]['lifted'] ?? false));
	$check('lift (20): Apply Limit again on such a row clears it (they inherit again)', $members->restoreLimit($s8a, $k8) && !isset($rows8()[$s8a])
		&& $mkEngine()->allows($k8, 'project.view', $s8a) && !$mkEngine()->allows($k8, 'item.done_any', $s8a));
	$members->liftLimit($s8a, $k8);
	$members->liftLimit($s8c, $k8);
	$b20 = $lastId();
	$kept8 = $members->remove($p8, $k8);
	$r8 = $rows8();
	$check('lift (20): removal from above takes the lift-only row, keeps the one added on purpose', $kept8 === 1 && !isset($r8[$s8a])
		&& ($r8[$s8b]['via'] ?? '') === 'added' && !$mkEngine()->allows($k8, 'project.view', $s8a) && $mkEngine()->allows($k8, 'project.view', $s8b), json_encode($r8));
	$check('lift (20): a lift row under a membership added on purpose stays', ($r8[$s8c]['via'] ?? '') === 'lift' && $mkEngine()->allows($k8, 'item.done_any', $s8c) && !$mkEngine()->allows($k8, 'item.done_any', $s8b));
	$rm8 = array_values(array_filter($pdo->query("SELECT project_id, details FROM activity_log WHERE id > {$b20} AND action = 'member.removed' ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC),
		static fn (array $r): bool => (json_decode((string) $r['details'], true)['lift_only'] ?? false) === true));
	$check('lift (20): the lift-only row\'s removal is logged there', count($rm8) === 1 && (int) $rm8[0]['project_id'] === $s8a, json_encode($rm8));
	$PA8 = $as($pa);
	$check('lift (20): the notice names where they stay', $PA8['members']->keptBelow($p8, $k8) === ['names' => ['Sub 8b'], 'others' => 0], json_encode($PA8['members']->keptBelow($p8, $k8)));
	$members->setRole($s8c, $k8, $role('viewer'));
	$check('lift (20): a role chosen on a lift row makes it a row added on purpose', ($rows8()[$s8c]['via'] ?? '') === 'added');

	// Lower at depth 2 (Q18 A); remove and restore at depth 1 (Q9 C).
	$members->setRole($unit1, $pb, $role('viewer'));
	$members->remove($math, $k3);
	$table('depth', [
		['pb lowered to Viewer on unit 1',   $pb, 'item.any',     $unit1, false],
		['pb still sees unit 1',             $pb, 'project.view', $unit1, true],
		['pb still Lead on Math',            $pb, 'item.any',     $math,  true],
		['k3 removed from Math',             $k3, 'project.view', $math,  false],
		['k3 removal reaches unit 1',        $k3, 'project.view', $unit1, false],
		['k3 still in Science',              $k3, 'project.view', $sci,   true],
	]);
	$check('depth: restore k3 to Math', $members->restore($math, $k3));
	$table('depth restored', [['k3 sees Math again', $k3, 'project.view', $math, true]]);

	// Someone taken out of a project they joined directly keeps a 'left' row
	// (M2 P7-Q13 A, migration 0024): it gives nothing, decides nothing, and
	// names them on the members page's Left list.
	$own = static function (int $p, int $u) use ($pdo, $accountId): ?array
		{
		$s = $pdo->prepare('SELECT state, role_id FROM project_users WHERE account_id = :a AND project_id = :p AND user_id = :u');
		$s->execute(['a' => $accountId, 'p' => $p, 'u' => $u]);
		$r = $s->fetch(\PDO::FETCH_ASSOC);

		return $r === false ? null : ['state' => (string) $r['state'], 'role_id' => $r['role_id'] === null ? null : (int) $r['role_id']];
		};
	$members->remove($draft, $helen);
	$check('left: helen out of Draft keeps a row, state left, no role', $own($draft, $helen) === ['state' => 'left', 'role_id' => null],
		json_encode($own($draft, $helen)));
	$table('left', [
		['helen no longer sees Draft',           $helen, 'project.view', $draft, false],
		['helen adds nothing on Draft',          $helen, 'item.own',     $draft, false],
	]);
	$eL = $mkEngine();
	$check('left: no membership, leftFrom names Draft; nothing for Book', $eL->membership($helen, $draft) === null
		&& $eL->leftFrom($helen, $draft) === $draft && $eL->leftFrom($helen, $book) === null && $eL->visibleProjectIds($helen) === []);
	$check('left: explained as no member, not "Removed"', str_contains(implode(' ', $eL->decide($helen, 'project.view', $draft)['steps']), 'Not among'),
		implode(' | ', $eL->decide($helen, 'project.view', $draft)['steps']));
	$check('left: members() does not list her; left() does, as Draft\'s own',
		!in_array($helen, array_column($members->members($draft), 'userId'), true)
		&& array_map(static fn (array $l): array => [$l['userId'], $l['own'], $l['fromProjectId']], $members->left($draft)) === [[$helen, true, $draft]],
		json_encode($members->left($draft)));
	$ch1 = $members->create('Draft ch1', $draft, $solo);
	$check('left: a project inside Draft lists her as left "Draft", not its own',
		array_map(static fn (array $l): array => [$l['userId'], $l['own'], $l['fromProject']], $members->left($ch1)) === [[$helen, false, 'Draft']]
		&& $mkEngine()->leftFrom($helen, $ch1) === $draft, json_encode($members->left($ch1)));
	$check('left: Add back refused where she did not leave (Draft ch1) and for someone never in Draft',
		$throws(static fn () => $members->addBack($ch1, $helen, $role('contributor')), RoleRefused::class)
		&& $throws(static fn () => $members->addBack($draft, $k1, $role('contributor')), RoleRefused::class));
	$check('left: a candidate on the Add list again', in_array($helen, array_column($members->candidates($draft), 'id'), true));

	// A left row is passed over: added to Book, she comes into Draft from above.
	$members->add($book, $helen, $role('viewer'));
	$table('left, then in Book', [
		['helen sees Draft from Book',           $helen, 'project.view', $draft, true],
		['helen adds nothing on Draft (Viewer)', $helen, 'item.own',     $draft, false],
	]);
	$check('left, then in Book: not on Draft\'s Left list', $members->left($draft) === [] && $mkEngine()->leftFrom($helen, $draft) === null);
	$members->remove($book, $helen);
	$check('left Book too: both rows left; Draft\'s own named first', $own($book, $helen)['state'] === 'left'
		&& $mkEngine()->leftFrom($helen, $draft) === $draft && $mkEngine()->visibleProjectIds($helen) === []);

	// Add back, where she left.
	$members->addBack($draft, $helen, $role('contributor'));
	$table('added back', [['helen adds own items on Draft again', $helen, 'item.own', $draft, true]]);
	$check('added back: a member row with the role chosen; off the Left list', $own($draft, $helen) === ['state' => 'member', 'role_id' => $role('contributor')]
		&& $members->left($draft) === [], json_encode($own($draft, $helen)));
	$check('added back: a second Add back refused', $throws(static fn () => $members->addBack($draft, $helen, $role('contributor')), RoleRefused::class));
	$lastLog = $pdo->prepare("SELECT action FROM activity_log WHERE account_id = :a AND project_id = :p AND target_type = 'user' AND target_id = :u"
		. ' ORDER BY id DESC LIMIT 2');
	$lastLog->execute(['a' => $accountId, 'p' => $draft, 'u' => $helen]);
	$check('added back: logged as member.added after member.removed', $lastLog->fetchAll(\PDO::FETCH_COLUMN) === ['member.added', 'member.removed']);

	// A paid level changes no project answer (P-2a C).
	$premium = $roles->createRole('site', 'Premium', 'Paid level', ['projects.see_open']);
	$snapshot = static function () use ($mkEngine, $registry, $k1, $year, $math, $unit1, $grades, $fair, $book): array
		{
		$e   = $mkEngine();
		$out = [];
		foreach ([$year, $math, $unit1, $grades, $fair, $book] as $p)
			{
			foreach ($registry->names(PermissionRegistry::PROJECT) as $perm)
				{
				$out[$p . ' ' . $perm] = $e->allows($k1, $perm, $p);
				}
			}
		return $out;
		};
	$before = $snapshot();
	$roles->giveSiteRole($k1, $premium);
	$check('paid level: no project answer changed', $snapshot() === $before);
	$check('paid level: the site power it gives', $mkEngine()->allows($k1, 'projects.see_open'));

	// Open projects (Q8 B), and an open one inside a members-only parent.
	$open    = $members->create('Open club', null, $pa, 'open');
	$yearOpn = $members->create('Year notices', $year, $pa, 'open');
	$table('open', [
		['k1 (Premium) sees the open club',          $k1, 'project.view', $open,    true],
		['k1 sees its items',                        $k1, 'item.view',    $open,    true],
		['but not to comment (not a see permission)', $k1, 'comment.own',  $open,    false],
		['k2 (Basic) does not see it',               $k2, 'project.view', $open,    false],
		['pb (Admin) sees it',                       $pb, 'project.view', $open,    true],
		['s1 not in Year: open child hidden',        $s1, 'project.view', $yearOpn, false],
		['k1 is in Year: sees the open child',       $k1, 'project.view', $yearOpn, true],
	]);

	// =======================================================================
	// Setup 3: team with a client
	// =======================================================================
	$pA = $members->create('Project A', null, $s1);
	$pB = $members->create('Project B', null, $s2);
	$pC = $members->create('Project C', null, $s2, 'open');
	$members->add($pB, $s1, $role('contributor'));
	$members->add($pA, $cl, $role('commenter'));

	$table('team', [
		['s1 leads A',                         $s1, 'item.any',     $pA, true],
		['s1 only helps on B',                 $s1, 'item.any',     $pB, false],
		['s1 adds own items on B',             $s1, 'item.own',     $pB, true],
		['s1 marks any item done on B (P-2 B)', $s1, 'item.done_any', $pB, true],
		['client comments on A',               $cl, 'comment.own',  $pA, true],
		['client adds no items on A',          $cl, 'item.own',     $pA, false],
		['client marks nothing done on A',     $cl, 'item.done_assigned', $pA, false],
		['client cannot see B',                $cl, 'project.view', $pB, false],
		['client cannot see open C',           $cl, 'project.view', $pC, false],
		['s1 sees open C',                     $s1, 'project.view', $pC, true],
		['s1 only looks at open C',            $s1, 'item.own',     $pC, false],
	]);
	$check('team: s1\'s list has A, B and C', count(array_intersect([$pA, $pB, $pC], $mkEngine()->visibleProjectIds($s1))) === 3);
	$check('team: client\'s list is A only', $mkEngine()->visibleProjectIds($cl) === [$pA]);

	// =======================================================================
	// Edges
	// =======================================================================
	$e = $mkEngine();
	$check('unknown permission: no', !$e->allows($pa, 'nope.thing', null));
	$check('unknown permission: logged as a bug', str_contains(implode('', array_map('file_get_contents', (array) glob($tmp . DIRECTORY_SEPARATOR . '*.log'))), 'nope.thing'));
	$check('site permission asked with a project: LogicException', $throws(static fn () => $e->allows($pa, 'roles.manage', $year), \LogicException::class));
	$check('project permission asked without one: LogicException', $throws(static fn () => $e->allows($pa, 'item.any', null), \LogicException::class));
	$check('owner passes site checks', $e->allows($owner, 'users.manage') && $e->allows($owner, 'settings.manage'));
	$check('Member lacks roles.manage', !$e->allows($s1, 'roles.manage'));
	$check('no such project: no', !$e->allows($pa, 'project.view', 99999999));

	$pdo->prepare('UPDATE users SET is_active = 0 WHERE id = :id')->execute(['id' => $k3]);
	$check('deactivated: no', !$mkEngine()->allows($k3, 'project.view', $sci));
	$pdo->prepare('UPDATE users SET is_active = 1 WHERE id = :id')->execute(['id' => $k3]);

	// The Owner joins like any admin (Q16 A); joins are recorded (Q4 B).
	$asOwner = $as($owner);
	$lastLog = $toolLog->lastId();
	$asOwner['members']->join($year, $role('lead'));
	$rows = $toolLog->since($lastLog);
	$check('owner join: one log row, by the owner', count($rows) === 1 && $rows[0]['action'] === 'member.admin_joined' && $rows[0]['actor'] === $owner && $rows[0]['projectId'] === $year, json_encode($rows));
	$check('owner join: marked admin_join', ((new MembershipStore($pdo, $tenant))->forProject($year)[$owner]['via'] ?? '') === 'admin_join');
	$check('owner join: now sees Year', $mkEngine()->allows($owner, 'project.view', $year));
	$check('owner join: twice refused', $throws(static fn () => $asOwner['members']->join($year, $role('lead')), RoleRefused::class));

	$asS1 = $as($s1);
	$check('Member cannot join others\' projects (403)', $throws(static fn () => $asS1['members']->join($year, $role('viewer')), Forbidden::class));
	$check('Member cannot manage B\'s members (403)', $throws(static fn () => $asS1['members']->add($pB, $cl, $role('viewer')), Forbidden::class));
	$check('Member cannot edit roles (403)', $throws(static fn () => $asS1['roles']->createRole('site', 'X', null, []), Forbidden::class));

	$asPb = $as($pb);
	$lastLog = $toolLog->lastId();
	$asPb['members']->add($math, $s2, $role('viewer'));
	$rows = $toolLog->since($lastLog);
	$check('web add: one row, actor pb, project Math', count($rows) === 1 && $rows[0]['actor'] === $pb && $rows[0]['label'] === null && $rows[0]['projectId'] === $math, json_encode($rows));

	// The last Owner stays one.
	$check('last Owner cannot be unset', $throws(static fn () => $roles->setOwner($owner, false), RoleRefused::class));
	$check('non-Owner cannot make an Owner (403)', $throws(static fn () => $asPb['roles']->setOwner($pb, true), Forbidden::class));
	$check('Owner makes pa an Owner', $asOwner['roles']->setOwner($pa, true));
	$check('now the first Owner can be unset', $roles->setOwner($owner, false));
	$check('and pa is the last one', $throws(static fn () => $roles->setOwner($pa, false), RoleRefused::class));
	$roles->setOwner($owner, true);
	$roles->setOwner($pa, false);

	// E2 security review 6c (R-P7): the last-Owner count locks the Owner rows inside the change's transaction, so two
	// unmakings at once cannot both count two. A second connection holding them makes the first wait (1 s here).
	$c2 = new Container();
	((require $basePath . '/core/services.php')(bfm_config()))($c2);
	$pdo2 = $c2->get(\PDO::class);
	$pdo2->beginTransaction();
	$held = (new UserAccessStore($pdo2, $tenant))->activeOwnerCount(true);
	$pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
	$check('owner count: unlocked read does not wait on the held rows', (new UserAccessStore($pdo, $tenant))->activeOwnerCount() === $held);
	$waited = false;
	$pdo->beginTransaction();
	try
		{
		(new UserAccessStore($pdo, $tenant))->activeOwnerCount(true);
		}
	catch (\PDOException)
		{
		$waited = true;
		}
	$pdo->rollBack();
	$check('owner count: the locking read waits while another change holds the Owner rows', $waited && $held >= 1);
	$pdo2->rollBack();
	$pdo->exec('SET SESSION innodb_lock_wait_timeout = DEFAULT');
	unset($pdo2, $c2);

	// Roles: names, scopes, deleting one in use (P-5).
	$check('role: wrong-scope permission refused', $throws(static fn () => $roles->createRole('site', 'Bad', null, ['item.any']), RoleRefused::class));
	$check('role: Limit with a site permission refused', $throws(static fn () => $roles->createRole('limit', 'Bad', null, ['users.manage']), RoleRefused::class));
	$check('role: unknown permission refused', $throws(static fn () => $roles->createRole('project', 'Bad', null, ['nope.thing']), RoleRefused::class));
	$check('role: taken name refused', $throws(static fn () => $roles->createRole('site', 'Member', null, []), RoleRefused::class));
	$reviewer = $roles->createRole('project', 'Reviewer', null, ['project.view', 'item.view', 'comment.view', 'comment.own']);
	$diff = $roles->updateRole($reviewer, 'Reviewer', null, ['project.view', 'item.view', 'comment.view']);
	$check('role: update reports what changed', $diff['removed'] === ['comment.own'] && $diff['added'] === [] && !$diff['renamed'], json_encode($diff));
	$members->add($pA, $s2, $reviewer);
	$check('role: in use, delete refused', $throws(static fn () => $roles->deleteRole($reviewer), RoleRefused::class));
	$check('role: move to another scope refused', $throws(static fn () => $roles->deleteRole($reviewer, $role('member')), RoleRefused::class));
	$lastLog = $toolLog->lastId();
	$check('role: delete moving holders to Viewer', $roles->deleteRole($reviewer, $role('viewer')) === 1);
	$rows = $toolLog->since($lastLog);
	$check('role: logged one move and the delete', array_column($rows, 'action') === ['role.holder_moved', 'role.deleted'], json_encode(array_column($rows, 'action')));
	$check('role: holder now Viewer on A', ((new MembershipStore($pdo, $tenant))->forProject($pA)[$s2]['roleId'] ?? 0) === $role('viewer'));
	$check('role: unused one deletes plainly', $roles->deleteRole($roles->createRole('limit', 'Spare', null, ['project.view'])) === 0);

	// Links (Q2 C).
	$check('link: to oneself refused', $throws(static fn () => $roles->addLink($pa, $pa), RoleRefused::class));
	$check('link: to an Owner refused', $throws(static fn () => $roles->addLink($pa, $owner), RoleRefused::class));
	$check('link: to someone with site powers the other lacks refused (finding 19)', $throws(static fn () => $roles->addLink($s1, $pa), RoleRefused::class)
		&& $roles->addLink($pa, $s1) && $roles->removeLink($pa, $s1));
	$check('link: pa responsible for k1', $roles->addLink($pa, $k1));
	$check('link: needs users.manage (403 for a Member)', $throws(static fn () => $asS1['roles']->addLink($s1, $k2), Forbidden::class));

	// Acting for (P-3 A, Q19a A).
	$club = $members->create('K1 club', null, $k1);
	$asPa = $as($pa);
	$check('acting: choices list k1', array_column($asPa['acting']->choices(), 'id') === [$k1]);
	$check('acting: not linked to k2', $asPa['acting']->start($k2) !== null);
	$check('acting: never for an Owner', $asPa['acting']->start($owner) !== null);
	$check('acting: start for k1', $asPa['acting']->start($k1) === null);

	[$rec, $user] = $sessions->find($asPa['token']);
	$check('acting: the login now carries k1', $rec->actingForUserId === $k1);
	$ctx = new SessionContext();
	$ctx->bind($rec, $user);
	$eng    = $mkEngine();
	$pAct   = new Permissions($eng, $ctx);
	$logAct = new ActivityLog($pdo, $tenant, $ctx);
	$acting = new ActingForService($ctx, $sessions, new UserLinkStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), $eng, $logAct, new Transaction($pdo));

	$check('acting: project checks are k1\'s (item.own yes)', $pAct->can('item.own', $math));
	$check('acting: project checks are k1\'s (item.any no, though pa leads)', !$pAct->can('item.any', $math));
	$check('acting: k1\'s club visible', $pAct->can('project.view', $club));
	$check('acting: site checks stay pa\'s (roles.manage)', $pAct->can('roles.manage'));
	$check('acting: visible projects are k1\'s', $pAct->visibleProjectIds() === $mkEngine()->visibleProjectIds($k1));
	$webAct = $mkMembers($pAct, $logAct, $eng, $ctx);
	$check('acting: cannot exceed k1 (members.manage on the club, 403)', $throws(static fn () => $webAct->add($club, $k2, $role('viewer')), Forbidden::class));

	$lastLog = $toolLog->lastId();
	$check('acting: entering the club noted', $acting->noteProject($club));
	$check('acting: only once', !$acting->noteProject($club));
	$check('acting: not noted where pa is a member', !$acting->noteProject($math));
	$rows = $toolLog->since($lastLog);
	$check('acting: noted as pa, for k1, on the club', count($rows) === 1 && $rows[0]['actor'] === $pa && $rows[0]['for'] === $k1 && $rows[0]['projectId'] === $club, json_encode($rows));

	$roles->removeLink($pa, $k1);
	[$rec2] = $sessions->find($asPa['token']);
	$check('acting: link removed, switched off', $rec2->actingForUserId === null);
	$check('acting: and cleared in the database', $pdo->query('SELECT acting_for_user_id FROM sessions WHERE token_hash = ' . $pdo->quote(hash('sha256', $asPa['token'])))->fetchColumn() === null);

	$roles->addLink($pa, $k1);
	$asPa['acting']->start($k1);
	$roles->setOwner($k1, true);
	[$rec3] = $sessions->find($asPa['token']);
	$check('acting: dropped when the other person becomes an Owner', $rec3->actingForUserId === null);
	$roles->setOwner($k1, false);

	// A module's permission reaches only the Owner (Q12 C, Q15 C).
	$reg2 = PermissionRegistry::core();
	$reg2->register('osh.settings', 'site', 'osh', 'School settings', '', 'openschoolhouse', 'osh.');
	$e2 = $mkEngine($reg2);
	$check('module: Owner has it', $e2->allows($owner, 'osh.settings'));
	$check('module: Admin does not until ticked', !$e2->allows($pa, 'osh.settings'));
	$check('module: name outside its prefix refused', $throws(static fn () => $reg2->register('grade.edit', 'project', 'osh', 'x', '', 'openschoolhouse', 'osh.'), \InvalidArgumentException::class));
	$check('module: an Admin role cannot hold an unregistered name', $throws(static fn () => $roles->updateRole($role('admin'), 'Admin', null, ['osh.settings']), RoleRefused::class));

	// The log itself.
	$check('log: credentials refused', $throws(static fn () => $toolLog->withLabel('x')->record('test.probe', 'user', $k1, null, ['password' => 'x']), \LogicException::class));
	$check('log: nested credentials refused', $throws(static fn () => $toolLog->withLabel('x')->record('test.probe', 'user', $k1, null, ['a' => ['token' => 'x']]), \LogicException::class));
	$check('log: class names refused as targets', $throws(static fn () => $toolLog->withLabel('x')->record('test.probe', 'Bfm\\Core\\Thing', 1), \InvalidArgumentException::class));
	$check('log: nobody to record against refused', $throws(static fn () => $toolLog->record('test.probe', 'user', $k1), \LogicException::class));
	$lastLog = $toolLog->lastId();
	$toolLog->withLabel('bin/x.php')->record('test.probe', 'user', $k1, null, ['n' => 1]);
	$rows = $toolLog->since($lastLog);
	$check('log: tool rows carry the label and no actor', count($rows) === 1 && $rows[0]['label'] === 'bin/x.php' && $rows[0]['actor'] === null && $rows[0]['details'] === ['n' => 1]);

	// Every tool change so far wrote its rows with the tool's label.
	$unlabelled = (int) $pdo->query("SELECT COUNT(*) FROM activity_log WHERE account_id = {$accountId} AND actor_user_id IS NULL AND actor_label IS NULL")->fetchColumn();
	$check('log: no row without an actor or a label', $unlabelled === 0);

	// Part 2: what the pages use (plan sections 9-11).
	$asPaWeb = $as($pa);
	// C2: Viewer holds six "see" permissions (item.view replaced three).
	$plan = $asPaWeb['roles']->planUpdate($role('viewer'), 'Viewer', null, ['project.view', 'item.view']);
	$check('pages: planUpdate names the removals and saves nothing',
		$plan['changed'] && $plan['added'] === [] && count($plan['removed']) === 4
		&& count((new RoleStore($pdo, $tenant))->find($role('viewer'))['permissions']) === 6, json_encode($plan));
	$check('pages: planUpdate refuses what updateRole refuses', $throws(static fn () => $asPaWeb['roles']->planUpdate($role('viewer'), 'Lead', null, []), RoleRefused::class));
	$check('pages: planUpdate needs roles.manage (403 for a Member)', $throws(static fn () => $asS1['roles']->planUpdate($role('viewer'), 'Viewer', null, []), Forbidden::class));
	$holders = $asPaWeb['roles']->holderList($role('contributor'));
	$check('pages: holderList names project-role holders with their project', in_array('Year 2026-27', array_column($holders, 'project'), true) && in_array('K1', array_column($holders, 'name'), true), json_encode($holders));
	$cat = $asPaWeb['roles']->catalog('limit');
	$flat = array_merge(...array_values($cat));
	$check('pages: a Limit\'s catalog is project permissions only', count($flat) === count($registry->names(PermissionRegistry::PROJECT)) && !in_array('users.manage', array_column($flat, 'name'), true));
	$check('pages: holderCounts counts Admin holders', ($asPaWeb['roles']->holderCounts()[$role('admin')] ?? 0) >= 3);

	$mkReport = static fn (array $who) => new AccessReport(
		$who['perm'], $mkEngine(), new RoleStore($pdo, $tenant), new UserAccessStore($pdo, $tenant),
		new UserLinkStore($pdo, $tenant), new MembershipStore($pdo, $tenant), new ProjectStore($pdo, $tenant), $who['ctx'],
	);
	$repK1 = $mkReport($as($k1));
	$check('why: anyone sees their own answers', $repK1->report($k1, $math)['person']['id'] === $k1);
	$check('why: someone else\'s needs roles.manage (403)', $throws(static fn () => $repK1->report($k2, null), Forbidden::class));
	$check('why: k1\'s project picker holds only what k1 may see', !in_array($pB, array_column($repK1->projects(), 'id'), true) && in_array($math, array_column($repK1->projects(), 'id'), true));
	$check('why: asking about a project k1 cannot see is refused', $throws(static fn () => $repK1->report($k1, $pB), RoleRefused::class));
	$repPa = $mkReport($asPaWeb);
	$rk1   = $repPa->report($k1, $math);
	$byName = array_column($rk1['project']['rows'], null, 'name');
	$check('why: rows agree with the engine', $byName['item.any']['allowed'] === $mkEngine()->allows($k1, 'item.any', $math) && $byName['item.own']['allowed'] === true);
	$check('why: steps name the Limit (Contributor gives item.done_any; Restricted stops it)',
		$byName['item.done_any']['allowed'] === false && str_contains(implode(' ', $byName['item.done_any']['steps']), 'Limit "Restricted" does not allow it'),
		implode(' | ', $byName['item.done_any']['steps']));
	$check('why: responsible person listed', $rk1['responsiblePeople'] === ['Pa'], json_encode($rk1['responsiblePeople']));

	$check('members page: summary for a non-member without join_any is 403', $throws(static fn () => $asS1['members']->summary($year), Forbidden::class));
	$check('members page: summary for an admin who may join', $asPb['members']->summary($pB)['name'] === 'Project B');
	$check('members page: s1\'s project list is what s1 may see',
		array_column($asS1['members']->projectList(), 'id') === array_column(ProjectStore::inOrder((new ProjectStore($pdo, $tenant))->tree(), $mkEngine()->visibleProjectIds($s1)), 'id'));
	$check('members page: an admin\'s list holds every project', count($asPb['members']->projectList()) === count((new ProjectStore($pdo, $tenant))->tree()));
	$candA = array_column($asS1['members']->candidates($pA), 'id');
	// C1 Q8 C changed this: a Lead is offered only people they already
	// share a project with (k1 shares none with s1), never strangers.
	$check('members page: candidates exclude members and strangers (C1 Q8 C)', !in_array($s1, $candA, true) && !in_array($s2, $candA, true) && !in_array($k1, $candA, true), json_encode($candA));
	$check('members page: notices show the Owner\'s join', in_array('joined as administrator', array_column($asPb['members']->notices($year), 'what'), true));

	$tree = [1 => ['id' => 1, 'parentId' => null, 'name' => 'A', 'visibility' => 'members'], 2 => ['id' => 2, 'parentId' => 1, 'name' => 'A1', 'visibility' => 'members'], 3 => ['id' => 3, 'parentId' => null, 'name' => 'B', 'visibility' => 'members'], 4 => ['id' => 4, 'parentId' => 2, 'name' => 'A1x', 'visibility' => 'members']];
	$check('inOrder: parent, then what is inside, with depth', array_map(static fn (array $p): string => $p['name'] . $p['depth'], ProjectStore::inOrder($tree)) === ['A0', 'A11', 'A1x2', 'B0']);
	$check('inOrder: keep keeps depth', array_map(static fn (array $p): string => $p['name'] . $p['depth'], ProjectStore::inOrder($tree, [4, 3])) === ['A1x2', 'B0']);

	// Joining while acting for someone is refused (it would be logged "for" them).
	$roles->addLink($pb, $k2);
	$asPbAct = $as($pb);
	$asPbAct['acting']->start($k2);
	[$recB, $userB] = $sessions->find($asPbAct['token']);
	$ctxB = new SessionContext();
	$ctxB->bind($recB, $userB);
	$engB = $mkEngine();
	$webB = $mkMembers(new Permissions($engB, $ctxB), new ActivityLog($pdo, $tenant, $ctxB), $engB, $ctxB);
	$check('join while acting: refused', $throws(static fn () => $webB->join($pC, $role('viewer')), RoleRefused::class));
	$check('isMember: about me, not whom I act for (pb in K1 grades, k2 removed from it)', $webB->isMember($grades));

	// Visitors and require().
	$guest = new SessionContext();
	$guest->bindGuest();
	$pGuest = new Permissions($mkEngine(), $guest);
	$check('visitor: no', !$pGuest->can('project.view', $open) && !$pGuest->can('users.manage') && $pGuest->visibleProjectIds() === []);
	$check('require: 403 when no', $throws(static fn () => $asS1['perm']->require('roles.manage'), Forbidden::class));
	$asS1['perm']->require('projects.create');
	$check('require: passes when yes', true);

	// Wiring.
	$deps = $container->get(Deps::class);
	$check('services: Deps::permissions() is Permissions', $deps->permissions() === $container->get(Permissions::class));
	$check('services: Deps::actingFor() is ActingForService', $deps->actingFor() === $container->get(ActingForService::class));
	// =======================================================================
	// prime() (E2 Part 5, 12-07): loading many people at once answers exactly
	// as loading them one at a time, for everyone here, in every project.
	// =======================================================================
	$pUsers    = array_map('intval', $pdo->query('SELECT id FROM users WHERE account_id = ' . (int) $accountId . ' ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
	$pProjects = array_map('intval', $pdo->query('SELECT id FROM projects WHERE account_id = ' . (int) $accountId . ' ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
	$plain     = $mkEngine();
	$primed    = $mkEngine();
	$primed->prime(array_merge($pUsers, [999999999]));
	$same      = true;
	$where     = '';

	foreach ($pUsers as $u)
		{
		if ($plain->facts($u) !== $primed->facts($u))
			{
			$same  = false;
			$where = "facts {$u}";
			}

		foreach ($pProjects as $pid)
			{
			foreach (['project.view', 'item.view', 'item.any', 'members.manage'] as $perm)
				{
				if ($plain->decide($u, $perm, $pid) !== $primed->decide($u, $perm, $pid))
					{
					$same  = false;
					$where = "{$u} {$perm} {$pid}";
					}
				}
			}
		}

	$check('prime: every answer the same as one at a time (' . count($pUsers) . ' people, ' . count($pProjects) . ' projects)', $same && count($pUsers) > 5 && count($pProjects) > 2, $where);
	$check('prime: an unknown person is still no one', $primed->facts(999999999) === null && $primed->decide(999999999, 'project.view', $pProjects[0] ?? 0)['allowed'] === false);

	$check('services: PermissionEngine is not on Deps', !method_exists($deps, 'permissionEngine') && !method_exists($deps, 'engine'));
	$check('services: Deps::roles() is the web RoleService', $deps->roles() === $container->get(RoleService::class));
	$check('services: Deps::members() is the web MembershipService', $deps->members() === $container->get(MembershipService::class));
	$check('services: Deps::access() is AccessReport', $deps->access() === $container->get(AccessReport::class));
	$guardOf = static function (object $svc): mixed
		{
		// No setAccessible(): not needed since 8.1, deprecated in 8.5.
		return (new \ReflectionProperty($svc, 'guard'))->getValue($svc);
		};
	$check('services: the web services are guarded by Permissions, never ToolAccess',
		$guardOf($deps->roles()) instanceof Permissions && $guardOf($deps->members()) instanceof Permissions);
	}
catch (\Throwable $e)
	{
	$fail[] = 'unexpected ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
	}
finally
	{
	if ($accountId > 0)
		{
		foreach (['sessions', 'login_attempts'] as $t)
			{
			$pdo->prepare("DELETE FROM {$t} WHERE account_id = :a")->execute(['a' => $accountId]);
			}
		bfm_selftest_purge($pdo, $accountId);
		$pdo->prepare("DELETE FROM accounts WHERE id = :a AND slug LIKE 'selftest-%'")->execute(['a' => $accountId]);
		$left = (int) $pdo->query("SELECT COUNT(*) FROM accounts WHERE slug LIKE 'selftest-%'")->fetchColumn();
		$check('cleanup: no throwaway accounts left', $left === 0);
		}

	foreach ((array) glob($tmp . DIRECTORY_SEPARATOR . '*') as $f)
		{
		@unlink((string) $f);
		}
	@rmdir($tmp);
	}

echo 'b3-selftest (PHP ' . PHP_VERSION . "): {$ok} passed, " . count($fail) . " failed\n";
foreach ($fail as $f)
	{
	echo "  FAIL: {$f}\n";
	}
exit($fail === [] ? 0 : 1);
