<?php
declare(strict_types=1);

/**
 * C2 self-test (C2-BUILDPLAN.md section 13): items against the real
 * database, in a throwaway account removed at the end.
 *
 * Built up through Part 1, one section per build step:
 *
 *   S  storage (step 2): ItemStore and AssigneeStore on their own: hand
 *      order, done "with" one click (item or project, never both), the
 *      bin copied down and restored by one click only, moves keep what
 *      they own, counts over items with nothing beneath, the keys refuse
 *      a stray delete, another account sees nothing
 *   L  level names (step 2): removing a level name is refused while items
 *      use it (the bin counts); renaming is fine; removing an unused one
 *      is fine
 *   1  Solo with a helper (step 4): the helper sees items only in their
 *      project; anywhere else answers not found, never forbidden
 *   2  Homeschool (step 4): "one each"; a child marks hers done and not
 *      her sibling's; a child cannot edit a parent's item; a Lesson done
 *      takes its Assignments and reopening brings back exactly those; a
 *      child cannot complete a Lesson with a sibling's open work beneath;
 *      "own" stops at other people's work beneath; a project's Complete
 *      takes its items (P-1 A)
 *   3  Team with a client (step 4): the client sees no other project's
 *      items through any call; a move shows who gains and loses sight,
 *      refuses a stale review, keeps a flagged assignee; a Contributor
 *      cannot delete a list holding someone else's items
 *   R  rules (step 4): strict levels on every row, levels the project does
 *      not name, archived projects, form checks, due day vs due moment
 *      across zones, the bin, reorder, one log row per change, explain()
 *      agrees with can() on the item permissions
 *   P  purge (step 5): "Delete for good" (settings.manage, title typed,
 *      only the item clicked); the cleanup job by the bin's day count;
 *      removing a project for good takes its items first; a project move
 *      keeps its items' completions reversible
 *   D  "due for me" (Part 3, step 11): groups in the person's zone, what is
 *      left out, a section per person one is responsible for showing only
 *      projects both may see
 *   A  "Add several" (step 12): indents, the marked lines, preview saves
 *      nothing, one log row, beneath an item, who may
 *   C  Copy project (step 13): shift / clear, done marks and the bin left
 *      behind, assignees kept only where they can see the copy, members,
 *      a due moment keeping its local time across a clock change, refusals
 *   M  migration 0007's conversion (step 6) on admin-made rows that hold
 *      the old permissions: an uneven row gains and is listed (P-3 A); an
 *      even one converts plainly. Neither L830 nor installtest has such a
 *      row, so this is the only place it runs.
 *
 *   php bin\c2-selftest.php
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("c2-selftest is CLI only.\n");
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
use Bfm\Core\Http\NotFound;
use Bfm\Core\Items\AssigneeStore;
use Bfm\Core\Cron\CleanupJob;
use Bfm\Core\Items\ItemDates;
use Bfm\Core\Items\ItemPurger;
use Bfm\Core\Items\ItemRefused;
use Bfm\Core\Items\ItemService;
use Bfm\Core\Items\ItemStore;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\PermissionRegistry;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\RoleService;
use Bfm\Core\Permissions\RoleStore;
use Bfm\Core\Permissions\ToolAccess;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Permissions\UserLinkStore;
use Bfm\Core\Projects\MembershipService;
use Bfm\Core\Projects\MembershipStore;
use Bfm\Core\Projects\ProjectLevelStore;
use Bfm\Core\Projects\ProjectPurger;
use Bfm\Core\Projects\ProjectRefused;
use Bfm\Core\Projects\ProjectService;
use Bfm\Core\Projects\ProjectStatusStore;
use Bfm\Core\Projects\ProjectStore;
use Bfm\Core\Projects\ProjectTree;
use Bfm\Core\Projects\ProjectVisitStore;
use Bfm\Core\Settings\Settings;
use Bfm\Core\Settings\SettingsStore;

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

/** True when $fn throws $class (and, for ProjectRefused or ItemRefused, names $field when given). */
$throws = static function (callable $fn, string $class, ?string $field = null): bool
	{
	try
		{
		$fn();
		}
	catch (\Throwable $e)
		{
		if (!$e instanceof $class)
			{
			return false;
			}

		return $field === null || (($e instanceof ProjectRefused || $e instanceof ItemRefused) && isset($e->fields[$field]));
		}

	return false;
	};

/** The message $fn is refused with, or '' when it is not refused. */
$refusal = static function (callable $fn): string
	{
	try
		{
		$fn();
		}
	catch (ItemRefused|ProjectRefused $e)
		{
		return $e->getMessage();
		}

	return '';
	};

$container = new Container();
((require $basePath . '/core/services.php')(bfm_config()))($container);
$pdo = $container->get(\PDO::class);

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'c2-selftest-' . bin2hex(random_bytes(4));
@mkdir($tmp, 0775, true);

$accountIds = [];

try
	{
	// =======================================================================
	// Accounts, services
	// =======================================================================
	$mkAccount = static function (string $name) use ($pdo, &$accountIds): int
		{
		$pdo->prepare('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())')
			->execute(['n' => $name, 's' => 'selftest-' . bin2hex(random_bytes(4))]);
		$id           = (int) $pdo->lastInsertId();
		$accountIds[] = $id;

		return $id;
		};

	$accountId = $mkAccount('c2-selftest');
	$otherId   = $mkAccount('c2-selftest other');
	$keys      = bfm_selftest_seed($pdo, $accountId);
	bfm_selftest_seed($pdo, $otherId);

	$tenant = new TenantContext();
	$tenant->bind($accountId);
	$otherTenant = new TenantContext();
	$otherTenant->bind($otherId);

	$logger   = new Logger($tmp);
	$registry = PermissionRegistry::core();
	$tool     = new ToolAccess('c2-selftest');
	$toolLog  = new ActivityLog($pdo, $tenant, null);
	$q        = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
		{
		$s = $pdo->prepare($sql);
		$s->execute($p);
		return $s;
		};

	$mkEngine = static fn (): PermissionEngine => new PermissionEngine(
		$registry, new RoleStore($pdo, $tenant), new UserAccessStore($pdo, $tenant),
		new ProjectStore($pdo, $tenant), new MembershipStore($pdo, $tenant), $logger,
	);

	$items     = new ItemStore($pdo, $tenant);
	$assignees = new AssigneeStore($pdo, $tenant);

	$settings = new Settings(new SettingsStore($pdo, $tenant), $logger);

	$mkProjects = static fn (Permissions|ToolAccess $g, ActivityLog $log, PermissionEngine $e, ?SessionContext $ctx): ProjectService => new ProjectService(
		$g, new ProjectStore($pdo, $tenant), new ProjectStatusStore($pdo, $tenant), new ProjectLevelStore($pdo, $tenant),
		new ItemStore($pdo, $tenant), new ProjectVisitStore($pdo, $tenant), new MembershipStore($pdo, $tenant), new RoleStore($pdo, $tenant),
		new UserAccessStore($pdo, $tenant), $e, new ProjectPurger($pdo), $settings, $log, new Transaction($pdo), $ctx,
		new AssigneeStore($pdo, $tenant),
	);

	$mkItems = static fn (Permissions|ToolAccess $g, ActivityLog $log, PermissionEngine $e, ?SessionContext $ctx): ItemService => new ItemService(
		$g, new ItemStore($pdo, $tenant), new AssigneeStore($pdo, $tenant), new ProjectLevelStore($pdo, $tenant),
		new UserAccessStore($pdo, $tenant), $e, new ItemPurger($pdo), $settings, $log, new Transaction($pdo), $ctx,
		new UserLinkStore($pdo, $tenant),
	);

	$toolEngine = $mkEngine();
	$roles      = new RoleService($tool, new RoleStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), new UserLinkStore($pdo, $tenant), $toolEngine, $registry, $toolLog, new Transaction($pdo), null);
	$tProjects  = $mkProjects($tool, $toolLog, $toolEngine, null);
	$tMembers   = new MembershipService(
		$tool, new MembershipStore($pdo, $tenant), new ProjectStore($pdo, $tenant), new RoleStore($pdo, $tenant),
		new UserAccessStore($pdo, $tenant), $toolEngine, $toolLog, new Transaction($pdo), null,
	);
	$sessions = new SessionStore($pdo, $tenant, AuthConfig::fromConfig([]));

	/** A logged-in person with the web services, checked against them. */
	$as = static function (int $uid) use ($pdo, $tenant, $sessions, $mkEngine, $mkProjects, $mkItems): array
		{
		$new = $sessions->create($uid, 'browser', 'password', '192.0.2.1', 'c2-selftest');
		[$rec, $user] = $sessions->find($new->token);
		$ctx = new SessionContext();
		$ctx->bind($rec, $user);
		$eng  = $mkEngine();
		$perm = new Permissions($eng, $ctx);
		$log  = new ActivityLog($pdo, $tenant, $ctx);

		return [
			'perm'     => $perm,
			'engine'   => $eng,
			'items'    => $mkItems($perm, $log, $eng, $ctx),
			'projects' => $mkProjects($perm, $log, $eng, $ctx),
			];
		};

	$lastLog = static fn (): int => (new ActivityLog($pdo, $tenant, null))->lastId();
	$logged  = static fn (int $after): array => array_column((new ActivityLog($pdo, $tenant, null))->since($after), 'action');
	$role    = static fn (string $key): int => $keys[$key];

	/** @param list<string> $siteRoles */
	$mkUser = static function (string $login, array $siteRoles, string $limitKey) use ($pdo, $accountId, $keys, $roles): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_active, created_at) VALUES (:a, :l, :d, :h, :lim, 1, NOW())')
			->execute(['a' => $accountId, 'l' => $login, 'd' => ucfirst((string) strtok($login, '@')), 'h' => PasswordHasher::hash('Unused-pass-9x'), 'lim' => $keys[$limitKey]]);
		$id = (int) $pdo->lastInsertId();

		foreach ($siteRoles as $k)
			{
			$roles->giveSiteRole($id, $keys[$k]);
			}

		return $id;
		};

	$row = static fn (int $id): array => (array) $q('SELECT * FROM items WHERE id = :id', ['id' => $id])->fetch(\PDO::FETCH_ASSOC);

	$course = [
		['name' => 'Unit', 'plural' => 'Units'],
		['name' => 'Lesson', 'plural' => 'Lessons'],
		['name' => 'Assignment', 'plural' => 'Assignments'],
		];

	$pa = $mkUser('pa@st.local', ['admin'], 'full');
	$k1 = $mkUser('k1@st.local', ['basic'], 'restricted');
	$k2 = $mkUser('k2@st.local', ['basic'], 'restricted');

	$math    = $tProjects->create(['name' => 'Math', 'levels' => $course], null, $pa);
	$science = $tProjects->create(['name' => 'Science', 'levels' => $course], null, $pa);

	// =======================================================================
	// S  Storage (step 2)
	// =======================================================================
	$unit1   = $items->create($math, null, 1, 'Unit 1', $pa, ['notes' => 'Fractions', 'priority' => 1]);
	$unit2   = $items->create($math, null, 1, 'Unit 2', $pa);
	$lesson1 = $items->create($math, $unit1, 2, 'Lesson 1', $pa, ['due_on' => '2026-10-09']);
	$lesson2 = $items->create($math, $unit1, 2, 'Lesson 2', $pa, ['due_at' => '2026-10-10 04:59:00']);
	$a1      = $items->create($math, $lesson1, 3, 'Worksheet A', $k1);
	$a2      = $items->create($math, $lesson1, 3, 'Worksheet B', $k2);

	$check('store: siblings numbered 10, 20 in the order made', $row($unit1)['position'] == 10 && $row($unit2)['position'] == 20);
	$check('store: children numbered from 10 under their own parent', $row($lesson1)['position'] == 10 && $row($lesson2)['position'] == 20 && $row($a1)['position'] == 10);
	$check('store: priority defaults to Normal', $row($unit2)['priority'] == 2 && $row($unit1)['priority'] == 1);

	$found = $items->find($unit1);
	$check('store: find gives the notes', ($found['notes'] ?? null) === 'Fractions' && $found['level'] === 1 && $found['parentId'] === null);
	$check('store: due day and due moment kept apart', $items->find($lesson1)['dueOn'] === '2026-10-09' && $items->find($lesson1)['dueAt'] === null
		&& $items->find($lesson2)['dueAt'] === '2026-10-10 04:59:00' && $items->find($lesson2)['dueOn'] === null);

	$tree = $items->forProject($math);
	$check('store: one project\'s items in reading order', array_keys($tree) === [$unit1, $unit2, $lesson1, $lesson2, $a1, $a2], json_encode(array_keys($tree)));
	$check('store: ProjectTree walks items (beneath Unit 1)', ProjectTree::beneath($tree, $unit1) === [$lesson1, $lesson2, $a1, $a2], json_encode(ProjectTree::beneath($tree, $unit1)));
	$check('store: deepest first for a purge', ProjectTree::deepestFirst($tree, $lesson1)[2] === $lesson1);

	$check('store: update changes only what it is given', $items->update($unit2, ['title' => 'Unit Two']) && $items->find($unit2)['title'] === 'Unit Two');
	$check('store: update refuses a column it does not own', $throws(fn () => $items->update($unit2, ['level' => 3]), \LogicException::class));
	$check('store: create refuses a column it does not own', $throws(fn () => $items->create($math, null, 1, 'X', $pa, ['completed_at' => 'now']), \LogicException::class));

	$items->reorder([$lesson2, $lesson1]);
	$check('store: reorder renumbers 10, 20', $row($lesson2)['position'] == 10 && $row($lesson1)['position'] == 20);
	$items->reorder([$lesson1, $lesson2]);

	// Done with one click.
	$check('store: a completion needs exactly one click', $throws(fn () => $items->complete([$a1], $pa, null, null), \LogicException::class)
		&& $throws(fn () => $items->complete([$a1], $pa, $lesson1, $math), \LogicException::class));
	$items->complete([$a1], $k1, $a1);
	$n = $items->complete([$lesson1, $a1, $a2], $pa, $lesson1);
	$check('store: a click reaches only what was open', $n === 2, (string) $n);
	$with = $items->completedWith($lesson1);
	sort($with);
	$check('store: completedWith lists that click\'s items', $with === [$lesson1, $a2], json_encode($with));
	$items->reopen($items->completedWith($lesson1));
	$check('store: reopening one click leaves the item done on its own', $row($lesson1)['completed_at'] === null && $row($a2)['completed_at'] === null && $row($a1)['completed_at'] !== null);
	$items->reopen([$a1]);

	$items->complete([$unit2], $pa, null, $math);
	$check('store: a project\'s click is recorded as the project', $items->completedWithProject($math) === [$unit2] && $row($unit2)['completed_with_id'] === null);
	$items->reopen($items->completedWithProject($math));

	// The bin, copied down (plan section 2).
	$items->bin([$a2], $pa, $a2);
	$n = $items->bin([$lesson1, $a1, $a2], $pa, $lesson1);
	$check('store: bin copies down, skipping what is already in it', $n === 2 && (int) $row($a1)['deleted_with_id'] === $lesson1 && (int) $row($a2)['deleted_with_id'] === $a2);
	$check('store: binned items leave the list', !isset($items->forProject($math)[$a1]) && isset($items->forProject($math, true)[$a1]));
	$clicked = array_column($items->binned($math), 'id');
	sort($clicked);
	$check('store: the bin lists only what was clicked', $clicked === [$lesson1, $a2], json_encode($clicked));
	$check('store: a binned item is not marked done', $items->complete([$a1], $pa, $a1) === 0);
	$items->restore($lesson1);
	$check('store: restore brings back one click only', $row($lesson1)['deleted_at'] === null && $row($a1)['deleted_at'] === null && $row($a2)['deleted_at'] !== null);
	$items->restore($a2);

	// Counts over items with nothing beneath (Q11 B).
	$items->complete([$a1], $pa, $a1);
	$counts = $items->leafCountsByProject([$math, $science]);
	// Leaves in Math: Unit Two, Lesson 2, Worksheet A, Worksheet B = 4; done: Worksheet A.
	$check('store: counts only items with nothing beneath', ($counts[$math] ?? null) === ['done' => 1, 'total' => 4], json_encode($counts));
	$check('store: a project with no items has no count', !isset($counts[$science]));
	$items->bin([$a2], $pa, $a2);
	$counts = $items->leafCountsByProject([$math]);
	$check('store: a binned item leaves the count', ($counts[$math] ?? null) === ['done' => 1, 'total' => 3], json_encode($counts));
	$items->restore($a2);
	$items->reopen([$a1]);

	$check('store: count by level, bin included', $items->countByLevel($math) === [1 => 2, 2 => 2, 3 => 2], json_encode($items->countByLevel($math)));

	// Moving: a Lesson to Science's Unit, its Worksheets with it.
	$sUnit = $items->create($science, null, 1, 'Science Unit', $pa);
	$items->complete([$a1], $pa, $unit1);
	$moved = array_merge([$lesson1], ProjectTree::beneath($items->forProject($math), $lesson1));
	$items->move($lesson1, $moved, $science, $sUnit);
	$items->ownCompletions($moved);
	$check('store: a move takes the subtree to the new project', (int) $row($lesson1)['project_id'] === $science && (int) $row($a1)['project_id'] === $science && (int) $row($a1)['parent_id'] === $lesson1);
	$check('store: the moved item goes under its new parent, last', (int) $row($lesson1)['parent_id'] === $sUnit && $row($lesson1)['position'] == 10);
	$check('store: a completion from above the old place becomes its own', (int) $row($a1)['completed_with_id'] === $a1);
	$items->reopen([$a1]);

	// Assignees.
	$set = $assignees->set($a1, [$k1, $k2, $k1], $pa);
	$check('assignees: set adds each person once', $set === ['added' => [$k1, $k2], 'removed' => []], json_encode($set));
	$before = $assignees->forItems([$a1])[$a1];
	$set = $assignees->set($a1, [$k2], $k1);
	$check('assignees: set removes who is no longer listed', $set === ['added' => [], 'removed' => [$k1]] && $assignees->userIds($a1) === [$k2]);
	$check('assignees: a kept assignee keeps who assigned them', ($assignees->forItems([$a1])[$a1][0]['assignedBy'] ?? 0) === $pa && $before[1]['userId'] === $k2);
	$assignees->set($a2, [$k1], $pa);
	$grouped = array_keys($assignees->forItems([$a1, $a2, $lesson2]));
	sort($grouped);
	$check('assignees: forItems groups by item, none left out', $grouped === [$a1, $a2], json_encode($grouped));
	$check('assignees: notAssignedTo names the others', $assignees->notAssignedTo($k1, [$a1, $a2]) === [$a1]);

	// Keys and tenancy.
	$check('keys: a parent cannot be deleted under its children', $throws(fn () => $q('DELETE FROM items WHERE id = :id', ['id' => $unit1]), \PDOException::class));
	$check('keys: a project cannot be deleted under its items', $throws(fn () => $q('DELETE FROM projects WHERE id = :id', ['id' => $math]), \PDOException::class));
	$check('keys: an assigned person cannot be deleted', $throws(fn () => $q('DELETE FROM users WHERE id = :id', ['id' => $k2]), \PDOException::class));
	$otherItems = new ItemStore($pdo, $otherTenant);
	$check('tenancy: another account finds nothing', $otherItems->find($unit1) === null && $otherItems->forProject($math) === [] && $otherItems->countByLevel($math) === []);
	$check('tenancy: another account changes nothing', !$otherItems->update($unit1, ['title' => 'Stolen']) && $items->find($unit1)['title'] === 'Unit 1');
	$check('tenancy: another account sees no assignees', (new AssigneeStore($pdo, $otherTenant))->forItems([$a1]) === []);

	// =======================================================================
	// L  Level names (step 2, plan section 4)
	// =======================================================================
	$labels = static fn (int $pid): array => array_map(
		static fn (array $s): array => ['id' => $s['id'], 'label' => $s['label'], 'tone' => $s['tone']],
		(new ProjectStatusStore($pdo, $tenant))->forProject($pid),
	);
	$levelNames = static fn (int $pid): array => array_column((new ProjectLevelStore($pdo, $tenant))->forProject($pid), 'name');

	// Math still has Unit 1 > Lesson 2 at levels 1-2; Worksheets moved out.
	$mathCounts = $items->countByLevel($math);
	$check('levels: Math now has items at levels 1 and 2 only', $mathCounts === [1 => 2, 2 => 1], json_encode($mathCounts));
	$check('levels: removing Lesson (level 2, in use) is refused', $throws(fn () => $tProjects->setSetup($math, [
		'levels' => [['name' => 'Unit', 'plural' => 'Units']], 'statuses' => $labels($math)]), ProjectRefused::class, 'levels'));
	$check('levels: refused, nothing changed', $levelNames($math) === ['Unit', 'Lesson', 'Assignment']);

	$tProjects->setSetup($math, ['levels' => [['name' => 'Unit', 'plural' => 'Units'], ['name' => 'Lesson', 'plural' => 'Lessons']], 'statuses' => $labels($math)]);
	$check('levels: removing Assignment (level 3, unused) is fine', $levelNames($math) === ['Unit', 'Lesson']);

	$tProjects->setSetup($math, ['levels' => [['name' => 'Topic', 'plural' => 'Topics'], ['name' => 'Class', 'plural' => 'Classes']], 'statuses' => $labels($math)]);
	$check('levels: renaming levels in use is fine', $levelNames($math) === ['Topic', 'Class']);

	$items->bin([$lesson2], $pa, $lesson2);
	$why = '';
	try
		{
		$tProjects->setSetup($math, ['levels' => [['name' => 'Topic', 'plural' => 'Topics']], 'statuses' => $labels($math)]);
		}
	catch (ProjectRefused $e)
		{
		$why = $e->getMessage();
		}
	$check('levels: an item in the bin still blocks removal, and says so', str_contains($why, 'Level 2, Class, has 1 item') && str_contains($why, 'bin'), $why);
	$items->restore($lesson2);

	$check('levels: science keeps its three (Worksheets at level 3)', $throws(fn () => $tProjects->setSetup($science, [
		'levels' => [['name' => 'Unit', 'plural' => 'Units'], ['name' => 'Lesson', 'plural' => 'Lessons']], 'statuses' => $labels($science)]), ProjectRefused::class, 'levels'));

	// =======================================================================
	// 1  Solo with a helper (step 4)
	// =======================================================================
	$toolEngine->forget();
	$helen    = $mkUser('helen@st.local', ['basic'], 'full');
	$chapters = [['name' => 'Chapter', 'plural' => 'Chapters'], ['name' => 'Scene', 'plural' => 'Scenes']];
	$book     = $tProjects->create(['name' => 'Book', 'levels' => $chapters], null, $pa);
	$draft    = $tProjects->create(['name' => 'Draft'], $book);
	$cover    = $tProjects->create(['name' => 'Cover'], $book);
	$tMembers->add($draft, $helen, $role('contributor'));

	$asPa    = $as($pa);
	$bookCh  = $asPa['items']->create($book, null, ['title' => 'Chapter 1'])[0];
	$coverCh = $asPa['items']->create($cover, null, ['title' => 'Front'])[0];
	$draftCh = $asPa['items']->create($draft, null, ['title' => 'Draft chapter'])[0];

	$H = $as($helen)['items'];
	$check('solo: the helper sees Draft\'s items', array_column($H->tree($draft)['items'], 'id') === [$draftCh]);
	$check('solo: the parent\'s items answer not found', $throws(fn () => $H->tree($book), NotFound::class));
	$check('solo: a sibling\'s item answers not found', $throws(fn () => $H->show($coverCh), NotFound::class));
	$check('solo: an item in another project answers not found, not forbidden', $throws(fn () => $H->update($bookCh, ['title' => 'X']), NotFound::class));
	$check('solo: a missing id answers not found', $throws(fn () => $H->show(999999999), NotFound::class));

	$mine = $H->create($draft, $draftCh, ['title' => 'Helen scene'])[0];
	$check('solo: the helper adds beneath an item in Draft', $items->find($mine)['level'] === 2 && $items->find($mine)['createdBy'] === $helen);
	$check('solo: and changes her own', $as($helen)['items']->update($mine, ['title' => 'Helen\'s scene']));
	$check('solo: but not the parent\'s item (403: she can see it)', $throws(fn () => $as($helen)['items']->update($draftCh, ['title' => 'X']), Forbidden::class));
	$why = $refusal(fn () => $as($helen)['items']->create($draft, $mine, ['title' => 'Too deep']));
	$check('solo: nothing beneath the deepest level the project names', str_contains($why, 'names 2 levels'), $why);
	$shown = $as($helen)['items']->show($mine);
	$check('solo: the item page names its level and path', $shown['levelName'] === 'Scene' && ($shown['path'][0]['title'] ?? '') === 'Draft chapter' && $shown['can']['add'] === false);

	// =======================================================================
	// 2  Homeschool (step 4)
	// =======================================================================
	$toolEngine->forget();
	$year  = $tProjects->create(['name' => 'Year', 'levels' => $course], null, $pa);
	$tMembers->add($year, $k1, $role('contributor'));
	$tMembers->add($year, $k2, $role('contributor'));
	$mathH = $tProjects->create(['name' => 'Math H'], $year);

	$P  = $as($pa)['items'];
	$hu = $P->create($mathH, null, ['title' => 'Unit 1'])[0];
	$hl = $P->create($mathH, $hu, ['title' => 'Lesson 1'])[0];

	$before = $lastLog();
	$ws     = $P->create($mathH, $hl, ['title' => 'Worksheet'], [$k1, $k2], true);
	$check('one each: one item per child, one log row each', count($ws) === 2 && $logged($before) === ['item.created', 'item.created'], json_encode($logged($before)));

	$byKid = [];

	foreach ($ws as $w)
		{
		$byKid[$assignees->userIds($w)[0] ?? 0] = $w;
		}

	$check('one each: each with that child alone', isset($byKid[$k1], $byKid[$k2]) && $assignees->userIds($byKid[$k1]) === [$k1] && $assignees->userIds($byKid[$k2]) === [$k2]);
	$wsK1 = $byKid[$k1];
	$wsK2 = $byKid[$k2];

	$check('homeschool: Anna marks hers done', $as($k1)['items']->complete($wsK1) === 1);
	$check('homeschool: Ben\'s stays open', $items->find($wsK2)['completedAt'] === null);
	$check('homeschool: Anna cannot mark Ben\'s done (403)', $throws(fn () => $as($k1)['items']->complete($wsK2), Forbidden::class));
	$check('homeschool: Anna cannot edit the title of hers (403)', $throws(fn () => $as($k1)['items']->update($wsK1, ['title' => 'Mine now']), Forbidden::class));
	$check('homeschool: nor reassign it (403)', $throws(fn () => $as($k1)['items']->assign($wsK1, [$k1, $k2]), Forbidden::class));

	$as($pa)['items']->assign($hl, [$k1]);
	$why = $refusal(fn () => $as($k1)['items']->complete($hl));
	$check('homeschool: Anna cannot complete a Lesson with Ben\'s open work beneath', str_contains($why, '1 item beneath this is not assigned to you'), $why);

	$n = $as($pa)['items']->complete($hl);
	$check('homeschool: the parent completes the Lesson and Ben\'s open Worksheet', $n === 2 && (int) $row($wsK2)['completed_with_id'] === $hl, (string) $n);
	$check('homeschool: Anna\'s, done on her own, keeps her click', (int) $row($wsK1)['completed_with_id'] === $wsK1);
	$as($pa)['items']->reopen($hl);
	$check('homeschool: reopening reopens exactly those', $row($hl)['completed_at'] === null && $row($wsK2)['completed_at'] === null && $row($wsK1)['completed_at'] !== null);
	$check('homeschool: a parent never completes itself', $as($k2)['items']->complete($wsK2) === 1 && $row($hl)['completed_at'] === null);

	$kUnit = $as($k1)['items']->create($mathH, null, ['title' => 'Anna\'s unit'])[0];
	$check('Restricted: a child who is a Contributor adds a top-level item', (int) $row($kUnit)['level'] === 1 && (int) $row($kUnit)['created_by_id'] === $k1);
	$check('Restricted: but cannot mark her own unassigned item done (403)', $throws(fn () => $as($k1)['items']->complete($kUnit), Forbidden::class));
	$as($k1)['items']->assign($kUnit, [$k1]);
	$check('Restricted: she may assign her own item to herself, then mark it done', $as($k1)['items']->complete($kUnit) === 1);
	$as($k1)['items']->reopen($kUnit);
	$as($k1)['items']->assign($kUnit, []);
	$as($pa)['items']->create($mathH, $kUnit, ['title' => 'Parent\'s lesson']);
	$why = $refusal(fn () => $as($k1)['items']->delete($kUnit));
	$check('own: deleting stops at others\' work beneath', str_contains($why, '1 item beneath this was added by others'), $why);

	// P-1 A: a project's Complete takes its open items; reopen reverses it.
	$toolEngine->forget();
	$open  = $items->openIn([$mathH]);
	$count = $tProjects->affectedItems($mathH, 'complete');
	$check('P-1 A: the confirm page counts the open items', $count === count($open) && $count === 4, (string) $count);
	$before = $lastLog();
	$tProjects->complete($mathH);
	$check('P-1 A: a project\'s Complete takes its open items, one log row', $items->openIn([$mathH]) === [] && $logged($before) === ['project.completed']);
	$check('P-1 A: recorded as the project\'s click', (int) $row($hu)['completed_with_project_id'] === $mathH && $row($hu)['completed_with_id'] === null);
	$check('P-1 A: items done before keep their own click', (int) $row($wsK1)['completed_with_id'] === $wsK1 && $row($wsK1)['completed_with_project_id'] === null);
	$check('P-1 A: the reopen page counts them', $tProjects->affectedItems($mathH, 'reopen') === 4);
	$tProjects->reopen($mathH);
	$check('P-1 A: reopening the project reopens exactly those', count($items->openIn([$mathH])) === 4 && $row($wsK1)['completed_at'] !== null);

	$tProjects->complete($year);
	$check('P-1 A: a parent project\'s click reaches items in its sub-projects', (int) $row($hu)['completed_with_project_id'] === $year);
	$tProjects->reopen($mathH);
	$check('P-1 A: reopening the sub-project alone reopens its items', $row($hu)['completed_at'] === null && count($items->openIn([$mathH])) === 4);
	$tProjects->reopen($year);

	// =======================================================================
	// 3  Team with a client (step 4)
	// =======================================================================
	$toolEngine->forget();
	$s1    = $mkUser('s1@st.local', ['member'], 'full');
	$s3    = $mkUser('s3@st.local', ['member'], 'full');
	$cl    = $mkUser('client@st.local', ['basic'], 'restricted');
	$lists = [['name' => 'List', 'plural' => 'Lists'], ['name' => 'Task', 'plural' => 'Tasks']];
	$pA    = $tProjects->create(['name' => 'Client A', 'levels' => $lists], null, $s1);
	$pB    = $tProjects->create(['name' => 'Client B', 'levels' => $lists], null, $s1);
	$pOne  = $tProjects->create(['name' => 'Flat', 'levels' => [['name' => 'Note', 'plural' => 'Notes']]], null, $s1);
	$tMembers->add($pA, $cl, $role('commenter'));
	$tMembers->add($pB, $s3, $role('contributor'));

	$S1     = $as($s1)['items'];
	$launch = $S1->create($pB, null, ['title' => 'Launch'])[0];
	$copy   = $S1->create($pB, $launch, ['title' => 'Copy'], [$s3])[0];
	$aList  = $S1->create($pA, null, ['title' => 'A list'])[0];

	$C = $as($cl)['items'];
	$check('client: sees A\'s items', array_column($C->tree($pA)['items'], 'id') === [$aList]);
	$check('client: B\'s items answer not found', $throws(fn () => $C->tree($pB), NotFound::class) && $throws(fn () => $C->show($launch), NotFound::class));
	$check('client: no move review of B\'s items', $throws(fn () => $C->moveReview($launch, $pA, null), NotFound::class));
	$check('client: no affected list of B\'s items', $throws(fn () => $C->affected($launch, 'delete'), NotFound::class));
	$check('client: no bin of B', $throws(fn () => $C->binList($pB), NotFound::class));
	$check('client: cannot add items as a Commenter (403)', $throws(fn () => $C->create($pA, null, ['title' => 'X']), Forbidden::class));

	$s3List = $as($s3)['items']->create($pB, null, ['title' => 'S3 list'])[0];
	$as($s1)['items']->create($pB, $s3List, ['title' => 'S1 task']);
	$why = $refusal(fn () => $as($s3)['items']->delete($s3List));
	$check('team: a Contributor cannot delete a list holding someone else\'s items', str_contains($why, 'added by others'), $why);
	$check('team: nor delete someone else\'s list (403)', $throws(fn () => $as($s3)['items']->delete($launch), Forbidden::class));
	$check('team: a Contributor marks a teammate\'s item done (P-2 B)', $as($s3)['items']->complete($launch) === 2);
	$as($s1)['items']->reopen($launch);

	$why = $refusal(fn () => $as($s1)['items']->moveReview($launch, $pOne, null));
	$check('move: refused into a project with too few levels', str_contains($why, 'goes 2 levels deep') && str_contains($why, 'names 1'), $why);
	$check('move: a level-2 item needs a parent one level up', $refusal(fn () => $as($s1)['items']->moveReview($copy, $pA, null)) !== '');

	$review = $as($s1)['items']->moveReview($launch, $pA, null);
	$check('move: the review shows the client gains sight and S3 loses it', $review['gains'] === ['Client'] && $review['losses'] === ['S3'], json_encode($review));
	$check('move: the review changes nothing', (int) $row($launch)['project_id'] === $pB);
	$tMembers->add($pA, $pa, $role('viewer'));
	$check('move: a stale review is refused', $throws(fn () => $as($s1)['items']->move($launch, $pA, null, $review['fingerprint']), ItemRefused::class));
	$check('move: refused, nothing moved', (int) $row($launch)['project_id'] === $pB);

	$review = $as($s1)['items']->moveReview($launch, $pA, null);
	$before = $lastLog();
	$as($s1)['items']->move($launch, $pA, null, $review['fingerprint']);
	$check('move: the list and its task move, one log row', (int) $row($launch)['project_id'] === $pA && (int) $row($copy)['project_id'] === $pA && $logged($before) === ['item.moved']);

	$treeA   = $as($s1)['items']->tree($pA)['items'];
	$copyRow = array_values(array_filter($treeA, static fn (array $x): bool => $x['id'] === $copy))[0] ?? [];
	$check('move: the assignee who cannot see A is kept and flagged', ($copyRow['assignees'][0]['id'] ?? 0) === $s3 && ($copyRow['assignees'][0]['lost'] ?? false) === true && ($copyRow['lost'] ?? false) === true, json_encode($copyRow));
	$check('move: the client now sees it', in_array($launch, array_column($as($cl)['items']->tree($pA)['items'], 'id'), true));
	$check('assign: someone who cannot see the items is refused', $throws(fn () => $as($s1)['items']->assign($aList, [$s3]), ItemRefused::class, 'assignees'));

	// =======================================================================
	// R  Rules (step 4)
	// =======================================================================
	$bad = (int) $q(
		'SELECT COUNT(*) FROM items i LEFT JOIN items p ON p.id = i.parent_id WHERE i.account_id = :a'
		. ' AND ((i.parent_id IS NULL AND i.level <> 1) OR (i.parent_id IS NOT NULL AND (i.level <> p.level + 1 OR i.project_id <> p.project_id)))',
		['a' => $accountId],
	)->fetchColumn();
	$check('levels: every row is its parent\'s level + 1, in its parent\'s project', $bad === 0, (string) $bad);

	$toolEngine->forget();
	$tProjects->archive($pOne);
	$check('archived: the items are still listed', $as($s1)['items']->tree($pOne)['items'] === []);
	$why = $refusal(fn () => $as($s1)['items']->create($pOne, null, ['title' => 'X']));
	$check('archived: nothing is added', str_contains($why, 'archived'), $why);
	$toolEngine->forget();
	$tProjects->unarchive($pOne);

	$F = $as($s1)['items'];
	$check('form: a title is required', $throws(fn () => $F->create($pOne, null, ['title' => '  ']), ItemRefused::class, 'title'));
	$check('form: a title of 251 is refused', $throws(fn () => $F->create($pOne, null, ['title' => str_repeat('a', 251)]), ItemRefused::class, 'title'));
	$check('form: notes over the limit', $throws(fn () => $F->create($pOne, null, ['title' => 'N', 'notes' => str_repeat('a', 20001)]), ItemRefused::class, 'notes'));
	$check('form: a date that does not exist', $throws(fn () => $F->create($pOne, null, ['title' => 'D', 'due_on' => '2026-02-30']), ItemRefused::class, 'due_on'));
	$check('form: a time with no day', $throws(fn () => $F->create($pOne, null, ['title' => 'D', 'due_time' => '10:00']), ItemRefused::class, 'due_on'));
	$check('form: a time that is not one', $throws(fn () => $F->create($pOne, null, ['title' => 'D', 'due_on' => '2026-10-09', 'due_time' => '25:00']), ItemRefused::class, 'due_time'));
	$check('form: due before start', $throws(fn () => $F->create($pOne, null, ['title' => 'D', 'start_on' => '2026-10-10', 'due_on' => '2026-10-09']), ItemRefused::class, 'due_on'));
	$check('form: priority outside 1-3', $throws(fn () => $F->create($pOne, null, ['title' => 'D', 'priority' => '5']), ItemRefused::class, 'priority'));

	// Dates (section 6): a due time is the editor's, stored in UTC.
	$q('UPDATE users SET timezone = :z WHERE id = :id', ['z' => 'America/Chicago', 'id' => $s1]);
	$timed = $as($s1)['items']->create($pOne, null, ['title' => 'Timed', 'due_on' => '2026-10-09', 'due_time' => '23:59'])[0];
	$check('dates: a due time is stored in UTC', $row($timed)['due_at'] === '2026-10-10 04:59:00' && $row($timed)['due_on'] === null, (string) $row($timed)['due_at']);
	$check('dates: shown back in the editor\'s zone', $as($s1)['items']->show($timed)['form'] === ['due_on' => '2026-10-09', 'due_time' => '23:59']);
	$as($s1)['items']->update($timed, ['due_on' => '2026-10-09', 'due_time' => '']);
	$check('dates: clearing the time leaves a due day', $row($timed)['due_on'] === '2026-10-09' && $row($timed)['due_at'] === null);

	$chi = new \DateTimeZone('America/Chicago');
	$akl = new \DateTimeZone('Pacific/Auckland');
	$utc = new \DateTimeZone('UTC');
	$check('dates: Auckland 9:00 on Oct 9 is Oct 8 20:00 UTC', ItemDates::fromForm('2026-10-09', '09:00', $akl)['due_at'] === '2026-10-08 20:00:00');
	$check('dates: one due moment falls on different days by zone',
		ItemDates::dueDay(null, '2026-10-10 04:59:00', $chi) === '2026-10-09'
		&& ItemDates::dueDay(null, '2026-10-10 04:59:00', $akl) === '2026-10-10'
		&& ItemDates::dueDay(null, '2026-10-10 04:59:00', $utc) === '2026-10-10');
	$check('dates: a due day ends at midnight where the viewer is',
		ItemDates::dueMoment('2026-10-09', null, $chi) === gmmktime(4, 59, 59, 10, 10, 2026)
		&& ItemDates::dueMoment('2026-10-09', null, $akl) === gmmktime(10, 59, 59, 10, 9, 2026)
		&& ItemDates::dueMoment('2026-10-09', null, $utc) === gmmktime(23, 59, 59, 10, 9, 2026));
	$moment = ItemDates::dueMoment(null, '2026-10-09 18:00:00', $utc);
	$check('dates: a due day sorts after a moment in Chicago, before it in Auckland',
		ItemDates::dueMoment('2026-10-09', null, $chi) > $moment && ItemDates::dueMoment('2026-10-09', null, $akl) < $moment);
	$check('dates: overdue only once the whole due day has passed',
		ItemDates::view('2026-10-09', null, $chi, gmmktime(3, 0, 0, 10, 10, 2026))['overdue'] === false
		&& ItemDates::view('2026-10-09', null, $chi, gmmktime(5, 0, 0, 10, 10, 2026))['overdue'] === true);
	$check('dates: no due date, nothing to show', ItemDates::view(null, null, $utc, time()) === null);

	// The bin (Q6 A).
	$t1 = $as($s1)['items']->create($pA, $aList, ['title' => 'T1'])[0];
	$t2 = $as($s1)['items']->create($pA, $aList, ['title' => 'T2'])[0];
	$as($s1)['items']->delete($t2);
	$before = $lastLog();
	$check('bin: a list goes in with what is beneath it', $as($s1)['items']->delete($aList) === 2);
	$check('bin: one log row', $logged($before) === ['item.deleted']);
	$check('bin: a binned item answers not found', $throws(fn () => $as($s1)['items']->show($t1), NotFound::class));
	$binIds = array_column($as($s1)['items']->binList($pA), 'id');
	sort($binIds);
	$check('bin: lists the two clicks, with the day each goes', $binIds === [$aList, $t2] && ($as($s1)['items']->binList($pA)[0]['removedOn'] ?? '') !== '', json_encode($binIds));
	$check('bin: the client\'s bin shows nothing it could not restore', $as($cl)['items']->binList($pA) === []);
	$check('bin: a task cannot be restored on its own', str_contains($refusal(fn () => $as($s1)['items']->restore($t1)), 'Restore that instead'));
	$check('bin: nor one inside a binned list', str_contains($refusal(fn () => $as($s1)['items']->restore($t2)), 'Restore that first'));
	$before = $lastLog();
	$as($s1)['items']->restore($aList);
	$check('bin: restore brings back one click only, one log row', $row($aList)['deleted_at'] === null && $row($t1)['deleted_at'] === null && $row($t2)['deleted_at'] !== null && $logged($before) === ['item.restored']);
	$check('bin: the client cannot restore (403)', $throws(fn () => $as($cl)['items']->restore($t2), Forbidden::class));
	$as($s1)['items']->restore($t2);

	// Hand order (Q9).
	$before = $lastLog();
	$as($s1)['items']->reorder($pA, $aList, [$t2, $t1]);
	$check('reorder: saved, one log row', (int) $row($t2)['position'] === 10 && (int) $row($t1)['position'] === 20 && $logged($before) === ['item.reordered']);
	$check('reorder: a stale list is refused', $throws(fn () => $as($s1)['items']->reorder($pA, $aList, [$t1]), ItemRefused::class));
	$check('reorder: the client cannot (403)', $throws(fn () => $as($cl)['items']->reorder($pA, $aList, [$t1, $t2]), Forbidden::class));
	$under = array_values(array_filter($as($s1)['items']->tree($pA)['items'], static fn (array $x): bool => $x['parentId'] === $aList));
	$check('tree: hand order kept', array_column($under, 'id') === [$t2, $t1]);

	// A finished one the page hides (12-30): the page sends the others; it stays under the one it was under.
	$h = [];
	foreach (['H1', 'H2', 'H3', 'H4', 'H5'] as $t)
		{
		$h[$t] = $as($s1)['items']->create($pA, null, ['title' => $t])[0];
		}
	$tops   = static fn (): array => array_values(array_map(static fn (array $x): int => $x['id'], array_filter($as($s1)['items']->tree($pA)['items'], static fn (array $x): bool => $x['parentId'] === null)));
	$before = array_slice($tops(), 0, -5);
	$is     = static fn (string ...$names): bool => $tops() === array_merge($before, array_map(static fn (string $t): int => $h[$t], $names));
	$put    = static fn (string ...$names) => $as($s1)['items']->reorder($pA, null, array_merge($before, array_map(static fn (string $t): int => $h[$t], $names)));
	$as($s1)['items']->complete($h['H2']);
	$put('H4', 'H1', 'H3', 'H5');
	$check('reorder: a hidden finished one may be left out; it stays under the one it was under', $is('H4', 'H1', 'H2', 'H3', 'H5'), json_encode($tops()));
	$check('reorder: an open one left out is refused', $throws(fn () => $put('H4', 'H1', 'H5'), ItemRefused::class) && $is('H4', 'H1', 'H2', 'H3', 'H5'));
	$check('reorder: one named twice, or of another list, is refused', $throws(fn () => $put('H4', 'H1', 'H1', 'H3', 'H5'), ItemRefused::class)
		&& $throws(fn () => $as($s1)['items']->reorder($pA, null, array_merge($before, [$h['H4'], $h['H1'], $h['H3'], $h['H5'], $t1])), ItemRefused::class));
	$as($s1)['items']->step($h['H1'], 1, false);
	$check('step: with finished ones hidden, past the next one shown', $is('H4', 'H3', 'H1', 'H2', 'H5'), json_encode($tops()));
	$as($s1)['items']->step($h['H1'], 1);
	$check('step: with finished ones shown, one place', $is('H4', 'H3', 'H2', 'H1', 'H5'), json_encode($tops()));
	$as($s1)['items']->complete($h['H5']);
	$check('step: nothing shown below it: already last', str_contains($refusal(fn () => $as($s1)['items']->step($h['H1'], 1, false)), 'already last'));
	foreach ($h as $x)
		{
		$as($s1)['items']->delete($x);
		}

	$as($s1)['items']->complete($t1);
	$aRow = array_values(array_filter($as($s1)['items']->tree($pA)['items'], static fn (array $x): bool => $x['id'] === $aList))[0] ?? [];
	$check('tree: a parent counts what has nothing beneath it', ($aRow['count'] ?? null) === ['done' => 1, 'total' => 2], json_encode($aRow['count'] ?? null));

	// One log row per change, with what changed.
	$before = $lastLog();
	$as($s1)['items']->update($t1, ['priority' => '1']);
	$rows = (new ActivityLog($pdo, $tenant, null))->since($before);
	$check('log: update writes one row with before and after', array_column($rows, 'action') === ['item.updated'] && ($rows[0]['details']['priority'] ?? []) === ['from' => 2, 'to' => 1], json_encode($rows));
	$before = $lastLog();
	$check('log: nothing changed is no change', $as($s1)['items']->update($t1, ['priority' => '1']) === false && $logged($before) === []);
	$before = $lastLog();
	$as($s1)['items']->update($t1, ['notes' => 'quiet plan']);
	$rows = (new ActivityLog($pdo, $tenant, null))->since($before);
	$check('log: notes logged by length only', ($rows[0]['details']['notes'] ?? []) === ['changed' => true, 'from_length' => 0, 'to_length' => 10] && !str_contains(json_encode($rows), 'quiet'), json_encode($rows));
	$before = $lastLog();
	$as($s1)['items']->assign($t1, [$s1, $cl]);
	$check('log: assign writes one row', $logged($before) === ['item.assigned']);
	$before = $lastLog();
	$as($s1)['items']->complete($t2);
	$as($s1)['items']->reopen($t2);
	$check('log: complete and reopen, one row each', $logged($before) === ['item.completed', 'item.reopened']);

	// =======================================================================
	// P  Purge (step 5)
	// =======================================================================
	$exists = static fn (int $id): bool => (int) $q('SELECT COUNT(*) FROM items WHERE id = :id', ['id' => $id])->fetchColumn() === 1;

	$old     = $as($s1)['items']->create($pA, null, ['title' => 'Old list'])[0];
	$oldTask = $as($s1)['items']->create($pA, $old, ['title' => 'Old task'], [$s1])[0];
	$check('purge: only from the bin', str_contains($refusal(fn () => $as($pa)['items']->purgeNow($old, 'Old list')), 'in the bin'));
	$as($s1)['items']->delete($old);
	$check('purge: a Lead without settings.manage cannot (403)', $throws(fn () => $as($s1)['items']->purgeNow($old, 'Old list'), Forbidden::class));
	$check('purge: the title must match', $throws(fn () => $as($pa)['items']->purgeNow($old, 'Old'), ItemRefused::class, 'confirm_title'));
	$check('purge: only the item clicked', str_contains($refusal(fn () => $as($pa)['items']->purgeNow($oldTask, 'Old task')), 'Delete that for good instead'));
	$before = $lastLog();
	$n      = $as($pa)['items']->purgeNow($old, 'Old list');
	$check('purge: the list and its task removed, assignee rows with them', $n === 2 && !$exists($old) && !$exists($oldTask)
		&& (int) $q('SELECT COUNT(*) FROM item_assignees WHERE item_id = :id', ['id' => $oldTask])->fetchColumn() === 0);
	$check('purge: one log row per item, deepest first', $logged($before) === ['item.purged', 'item.purged']
		&& ((new ActivityLog($pdo, $tenant, null))->since($before)[0]['targetId'] ?? 0) === $oldTask);

	// The cleanup job, by the bin's day count (default 30).
	$dueList = $as($s1)['items']->create($pA, null, ['title' => 'Due list'])[0];
	$dueTask = $as($s1)['items']->create($pA, $dueList, ['title' => 'Due task'])[0];
	$notYet  = $as($s1)['items']->create($pA, null, ['title' => 'Not yet'])[0];
	$as($s1)['items']->delete($dueList);
	$as($s1)['items']->delete($notYet);
	$q('UPDATE items SET deleted_at = NOW() - INTERVAL 31 DAY WHERE deleted_with_id = :id', ['id' => $dueList]);
	$q('UPDATE items SET deleted_at = NOW() - INTERVAL 29 DAY WHERE deleted_with_id = :id', ['id' => $notYet]);

	$purger = new ItemPurger($pdo);
	$inDue  = array_column(array_filter($purger->due(500), static fn (array $d): bool => $d['accountId'] === $accountId), 'id');
	$check('cleanup: due after 30 days, the item clicked only', $inDue === [$dueList], json_encode($inDue));
	$before = $lastLog();
	(new CleanupJob($pdo, new ProjectPurger($pdo), $purger))->run(10);
	$check('cleanup: removed with what was beneath it', !$exists($dueList) && !$exists($dueTask) && $exists($notYet));
	$labels = $q("SELECT actor_label FROM activity_log WHERE account_id = :a AND id > :b AND action = 'item.purged'", ['a' => $accountId, 'b' => $before])->fetchAll(\PDO::FETCH_COLUMN);
	$check('cleanup: logged per item as the cleanup job', $labels === ['cleanup job', 'cleanup job'], json_encode($labels));

	// Removing a project for good takes its items first (keys are RESTRICT).
	$toolEngine->forget();
	$gone     = $tProjects->create(['name' => 'Gone', 'levels' => $lists], null, $s1);
	$goneList = $as($s1)['items']->create($gone, null, ['title' => 'Gone list'])[0];
	$goneTask = $as($s1)['items']->create($gone, $goneList, ['title' => 'Gone task'], [$s1])[0];
	$as($s1)['items']->delete($goneTask);
	$toolEngine->forget();
	$tProjects->delete($gone);
	$check('project purge: items in a binned project are not purged on their own', !in_array($goneTask, array_column($purger->due(500), 'id'), true));
	$check('project purge: the confirm page counts every item, the bin\'s too', $tProjects->affectedItems($gone, 'purge') === 2);
	$before = $lastLog();
	$tProjects->purgeNow($gone, 'Gone');
	$check('project purge: the project and every item in it gone', !$exists($goneList) && !$exists($goneTask)
		&& (int) $q('SELECT COUNT(*) FROM projects WHERE id = :id', ['id' => $gone])->fetchColumn() === 0);
	$rows = (new ActivityLog($pdo, $tenant, null))->since($before);
	$check('project purge: one row, with how many items went', array_column($rows, 'action') === ['project.purged'] && ($rows[0]['details']['items'] ?? null) === 2, json_encode($rows));

	// A project move keeps its items' completions reversible.
	$toolEngine->forget();
	$outer = $tProjects->create(['name' => 'Outer', 'levels' => $lists], null, $s1);
	$inner = $tProjects->create(['name' => 'Inner'], $outer);
	$inItem = $as($s1)['items']->create($inner, null, ['title' => 'Inner list'])[0];
	$toolEngine->forget();
	$tProjects->complete($outer);
	$check('project move: the item was done by Outer\'s click', (int) $row($inItem)['completed_with_project_id'] === $outer);
	$toolEngine->forget();
	$tProjects->move($inner, null, null);
	$check('project move: the item\'s completion becomes its own project\'s', (int) $row($inItem)['completed_with_project_id'] === $inner);
	$toolEngine->forget();
	$tProjects->reopen($inner);
	$check('project move: reopening the moved project reopens it', $row($inItem)['completed_at'] === null);
	$toolEngine->forget();
	$tProjects->reopen($outer);

	// =======================================================================
	// M  Migration 0007's conversion (P-3 A)
	// =======================================================================
	// The old names are not registered any more, so the rows are written
	// straight in, as they stood before 0007. The conversion runs over every
	// account; everywhere else it finds nothing left to convert.
	$uneven = $roles->createRole('project', 'Old reviewer', null, ['project.view']);
	$even   = $roles->createRole('project', 'Old helper', null, ['project.view']);
	$addOld = $pdo->prepare('INSERT INTO role_permissions (account_id, role_id, permission) VALUES (:a, :r, :p)');

	foreach (['task.view', 'task.own'] as $p)
		{
		$addOld->execute(['a' => $accountId, 'r' => $uneven, 'p' => $p]);
		}

	foreach (['milestone.view', 'tasklist.view', 'task.view'] as $p)
		{
		$addOld->execute(['a' => $accountId, 'r' => $even, 'p' => $p]);
		}

	$migration = require $basePath . '/core/migrations/0007_items_c2.php';
	$convert   = new \ReflectionMethod($migration, 'convertPermissions');
	$before    = $lastLog();
	$pdo->beginTransaction();
	$convert->invoke($migration, $pdo);
	$pdo->commit();

	$permsOf = static function (int $roleId) use ($q): array
		{
		$p = $q('SELECT permission FROM role_permissions WHERE role_id = :r', ['r' => $roleId])->fetchAll(\PDO::FETCH_COLUMN);
		sort($p);
		return $p;
		};

	$check('0007: an uneven row gains (P-3 A)', $permsOf($uneven) === ['item.done_assigned', 'item.own', 'item.view', 'project.view'], json_encode($permsOf($uneven)));
	$check('0007: an even row converts plainly', $permsOf($even) === ['item.view', 'project.view'], json_encode($permsOf($even)));

	$conv = [];

	foreach ((new ActivityLog($pdo, $tenant, null))->since($before) as $r)
		{
		if ($r['action'] === 'role.permissions_converted')
			{
			$conv[$r['targetId']] = $r;
			}
		}

	$check('0007: one log row per row changed, as the migration', count($conv) === 2 && ($conv[$uneven]['label'] ?? '') === 'migration 0007', json_encode(array_keys($conv)));
	$check('0007: the uneven row is listed, with what was uneven', ($conv[$uneven]['details']['listed'] ?? null) === true
		&& ($conv[$uneven]['details']['uneven'] ?? null) === ['view', 'own'], json_encode($conv[$uneven]['details'] ?? []));
	$check('0007: the even row is not listed', ($conv[$even]['details']['listed'] ?? null) === false);
	$check('0007: run again, nothing to do', (function () use ($convert, $migration, $pdo, $lastLog, $logged): bool
		{
		$b = $lastLog();
		$pdo->beginTransaction();
		$convert->invoke($migration, $pdo);
		$pdo->commit();

		return $logged($b) === [];
		})());

	// =======================================================================
	// D  "Due for me" (Part 3, step 11)
	// =======================================================================
	$par3 = $mkUser('par3@st.local', ['admin'], 'full');
	$ann3 = $mkUser('ann3@st.local', ['basic'], 'restricted');
	$bob3 = $mkUser('bob3@st.local', ['basic'], 'restricted');
	$vw3  = $mkUser('vw3@st.local', ['basic'], 'full');
	$hel3 = $mkUser('hel3@st.local', ['basic'], 'full');
	$str3 = $mkUser('str3@st.local', ['basic'], 'full');
	$q('UPDATE users SET timezone = :z WHERE id = :u', ['z' => 'America/Chicago', 'u' => $par3]);

	$links3 = new UserLinkStore($pdo, $tenant);
	$links3->add($par3, $ann3, null);
	$links3->add($par3, $bob3, null);

	$chi   = new \DateTimeZone('America/Chicago');
	$today = (new \DateTimeImmutable('now', $chi))->format('Y-m-d');
	$day   = static fn (int $n): string => (new \DateTimeImmutable($today, $chi))->modify(sprintf('%+d days', $n))->format('Y-m-d');

	$yr3   = $tProjects->create(['name' => 'Year3', 'levels' => $course], null, $par3);
	$math3 = $tProjects->create(['name' => 'Math3', 'levels' => $course, 'start_on' => $today], $yr3, $par3);
	$priv3 = $tProjects->create(['name' => 'AnnOwn3', 'levels' => $course], null, $ann3);
	$arch3 = $tProjects->create(['name' => 'Arch3', 'levels' => $course], null, $par3);
	$tMembers->add($yr3, $ann3, $role('contributor'));
	$tMembers->add($yr3, $bob3, $role('contributor'));
	$tMembers->add($yr3, $vw3, $role('viewer'));
	$tMembers->add($math3, $hel3, $role('lead'));

	$t3   = $mkItems($tool, $toolLog, $mkEngine(), null);
	$mk3  = static fn (int $p, ?int $parent, string $title, array $f = [], array $who = []): int => $t3->create($p, $parent, ['title' => $title] + $f, $who)[0];
	$u3   = $mk3($math3, null, 'U3');
	$mk3($math3, $u3, 'Over3', ['due_on' => $day(-2)], [$par3]);
	$mk3($math3, $u3, 'Today3', ['due_on' => $today], [$par3]);
	$mk3($math3, $u3, 'Wk3', ['due_on' => $day(3)], [$par3]);
	$mk3($math3, $u3, 'Wk7', ['due_on' => $day(7)], [$par3]);
	$mk3($math3, $u3, 'Later3', ['due_on' => $day(8)], [$par3]);
	$mk3($math3, $u3, 'Undated3', [], [$par3]);
	$mk3($math3, $u3, 'NotYet3', ['start_on' => $day(1), 'due_on' => $day(5)], [$par3]);
	$done3 = $mk3($math3, $u3, 'Done3', ['due_on' => $day(1)], [$par3]);
	$t3->complete($done3);
	$bin3  = $mk3($math3, $u3, 'Binned3', ['due_on' => $day(1)], [$par3]);
	$t3->delete($bin3);
	$ann3i = $mk3($math3, $u3, 'Ann3', ['due_on' => $day(2)], [$ann3]);
	$mk3($math3, $u3, 'Bob3', ['due_on' => $day(-1)], [$bob3]);
	$mk3($priv3, null, 'AnnSecret3', ['due_on' => $day(1)], [$ann3]);
	$mk3($arch3, null, 'Archived3', ['due_on' => $day(1)], [$par3]);
	$tProjects->archive($arch3);
	$items->create($math3, $u3, 2, 'Moment3', $par3, ['due_at' => '2026-10-31 04:59:00']);

	$P3  = $as($par3);
	$due = $P3['items']->dueForMe();
	$sec = $due['sections'] ?? [];
	$own = [];

	foreach ($sec[0]['groups'] ?? [] as $g)
		{
		$own[$g['key']] = array_column($g['items'], 'title');
		}

	$check('due: the person\'s zone and today', ($due['zone'] ?? '') === 'America/Chicago' && ($due['today'] ?? '') === $today);
	$check('due: own section first, then one per person responsible for', count($sec) === 3 && $sec[0]['self'] && $sec[0]['id'] === $par3
		&& $sec[1]['id'] === $ann3 && $sec[2]['id'] === $bob3 && !$sec[1]['self'], json_encode(array_column($sec, 'id')));
	$check('due: groups Overdue, Today, Next 7 days, Later, in that order', array_keys($own) === ['overdue', 'today', 'week', 'later'], json_encode(array_keys($own)));
	$check('due: each item in its group (7 days out is still "Next 7 days")', $own === ['overdue' => ['Over3'], 'today' => ['Today3'], 'week' => ['Wk3', 'Wk7'], 'later' => ['Later3']], json_encode($own));
	$check('due: undated, not started, done, binned and archived left out', $sec[0]['count'] === 5);
	$check('due: the project path', ($sec[0]['groups'][0]['items'][0]['projectPath'] ?? '') === 'Year3 › Math3');
	$check('due: a child\'s section has her item in a project both see', array_column($sec[1]['groups'][0]['items'] ?? [], 'title') === ['Ann3'], json_encode($sec[1]['groups'] ?? []));
	$check('due: never her item in a project the parent cannot see', !str_contains(json_encode($sec), 'AnnSecret3'));
	$check('due: the other child\'s overdue item', ($sec[2]['groups'][0]['key'] ?? '') === 'overdue' && ($sec[2]['groups'][0]['items'][0]['title'] ?? '') === 'Bob3');

	$A3   = $as($ann3);
	$dueA = $A3['items']->dueForMe();
	$check('due: the child sees her own, both projects, and no one else\'s', count($dueA['sections']) === 1
		&& str_contains(json_encode($dueA), 'AnnSecret3') && str_contains(json_encode($dueA), 'Ann3') && !str_contains(json_encode($dueA), 'Over3'));
	$check('due: a tool has none', $t3->dueForMe() === null);

	// The side menu's "Next due" (LOOK Part 6a): the first of "Due for you" that is not overdue.
	$firstOf = static function (?array $due): ?int
		{
		foreach ($due['sections'][0]['groups'] ?? [] as $g)
			{
			if ($g['key'] !== 'overdue')
				{
				return $g['items'][0]['id'];
				}
			}

		return null;
		};
	$next = $P3['items']->nextDue();
	$check('next due: the first still to come, with its project; overdue, done, binned, archived and not started ones passed over', ($next['title'] ?? '') === 'Today3'
		&& $next['projectName'] === 'Math3' && $next['projectId'] === $math3 && $next['today'] === $today && $next['id'] === $firstOf($due), json_encode($next));
	$soon = time() + 60;
	$items->create($math3, $u3, 2, 'InAMinute3', $ann3, ['due_at' => gmdate('Y-m-d H:i:s', $soon)]);
	$im3 = (int) $q("SELECT id FROM items WHERE account_id = :a AND title = 'InAMinute3'", ['a' => $accountId])->fetchColumn();
	$q('INSERT INTO item_assignees (account_id, item_id, user_id, assigned_by_id, assigned_at) VALUES (:a, :i, :u, NULL, NOW())', ['a' => $accountId, 'i' => $im3, 'u' => $par3]);
	$next = $as($par3)['items']->nextDue();
	$check('next due: a time comes before the end of its day', ($next['title'] ?? '') === 'InAMinute3' && $next['id'] === $firstOf($as($par3)['items']->dueForMe()), json_encode($next));
	$q('DELETE FROM items WHERE account_id = :a AND id = :i', ['a' => $accountId, 'i' => $im3]);
	$check('next due: a child\'s is her own', in_array($A3['items']->nextDue()['title'] ?? '', ['AnnSecret3'], true) && $A3['items']->nextDue()['id'] === $firstOf($dueA));
	$check('next due: none for someone with nothing to come, or a tool', $as($str3)['items']->nextDue() === null && $as($bob3)['items']->nextDue() === null && $t3->nextDue() === null);

	// =======================================================================
	// N  The numbers beside a title, and the list each leads to (LOOK Part 5)
	// =======================================================================
	$whenOf = static fn (array $tree): array => array_count_values(array_filter(array_map(static fn (array $r): ?string => $r['done'] ? null : $r['when'], $tree['items'])));
	$agree  = static function (array $n, array $w): bool
		{
		return $n['overdue'] === ($w['overdue'] ?? 0) && $n['week'] === ($w['today'] ?? 0) + ($w['week'] ?? 0);
		};
	$n3 = $P3['items']->titleNumbers($math3);
	$check('numbers: everyone\'s open items, done ones and the bin left out; done of all as on the Projects page',
		$n3 === ['overdue' => 3, 'week' => 5, 'done' => 1, 'total' => 11] && $P3['items']->projectCounts([$math3])[$math3] === ['done' => 1, 'total' => 11], json_encode($n3));
	$check('numbers: each is the length of the list it leads to', $agree($n3, $whenOf($P3['items']->tree($math3))), json_encode($whenOf($P3['items']->tree($math3))));

	$edge3 = $tProjects->create(['name' => 'Edge3', 'levels' => $course], null, $par3);
	$atChi = static fn (string $d, string $t): string => (new \DateTimeImmutable("{$d} {$t}", $chi))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
	$E3    = $as($par3);
	$check('numbers: a project with no items has none', $E3['items']->titleNumbers($edge3) === ['overdue' => 0, 'week' => 0, 'done' => 0, 'total' => 0]);
	$items->create($edge3, null, 1, 'Last minute', $par3, ['due_at' => $atChi($day(7), '23:59')]);
	$items->create($edge3, null, 1, 'A minute later', $par3, ['due_at' => $atChi($day(8), '00:00')]);
	$items->create($edge3, null, 1, 'Just now', $par3, ['due_at' => gmdate('Y-m-d H:i:s', time() - 60)]);
	$nE = $E3['items']->titleNumbers($edge3);
	$check('numbers: a due time is judged in the reader\'s zone: the seventh day\'s last minute counts, the next one does not; a minute ago is overdue',
		$nE === ['overdue' => 1, 'week' => 1, 'done' => 0, 'total' => 3] && $agree($nE, $whenOf($E3['items']->tree($edge3))), json_encode($nE));

	$check('numbers: none for someone who may not see the project, or a project that is not there', $as($str3)['items']->titleNumbers($math3) === null && $P3['items']->titleNumbers(999999999) === null);
	$check('numbers: an archived project has nothing due', $P3['items']->titleNumbers($arch3) === ['overdue' => 0, 'week' => 0, 'done' => 0, 'total' => 1], json_encode($P3['items']->titleNumbers($arch3)));
	$check('numbers: a day by itself', ItemDates::weekEnd('2026-12-30') === '2027-01-06'
		&& ItemDates::when(ItemDates::view('2027-01-06', null, $chi, gmmktime(12, 0, 0, 12, 30, 2026)), '2026-12-30') === 'week'
		&& ItemDates::when(ItemDates::view('2027-01-07', null, $chi, gmmktime(12, 0, 0, 12, 30, 2026)), '2026-12-30') === 'later'
		&& ItemDates::when(ItemDates::view('2026-12-30', null, $chi, gmmktime(12, 0, 0, 12, 30, 2026)), '2026-12-30') === 'today');

	require_once $basePath . '/core/pages/items.php';
	$check('the list\'s view: due=overdue or week, kept in its addresses; done ones never with it; anything else ignored',
		items_view_query(items_view(['due' => 'week', 'sort' => 'due', 'finished' => '1'])) === '?due=week&sort=due' && items_view(['due' => 'later'])['due'] === null
		&& items_view(['due' => ['week']])['due'] === null && items_view_query(items_view([])) === '' && items_view(['finished' => '1'])['finished'] === true);

	// Fixed while building Part 3: item paths never name a project the
	// person cannot see (the C1 rule), in the move picker too.
	$H3      = $as($hel3);
	$targets = $H3['items']->moveTargets($ann3i);
	$check('paths: the move picker does not name a parent she cannot see', $targets !== [] && !str_contains(json_encode($targets), 'Year3'), json_encode(array_column($targets, 'projectName')));

	// =======================================================================
	// A  "Add several" (step 12)
	// =======================================================================
	$rows = ItemService::parseSeveral("Unit A\n  Lesson 1\n\tLesson 2\n    Task x\n\n Unit B", 1, 3);
	$check('several: two spaces or a tab is one step; blank lines ignored; one space is none', array_column($rows, 'depth') === [0, 1, 1, 2, 0]
		&& array_column($rows, 'level') === [1, 2, 2, 3, 1] && array_filter(array_column($rows, 'error')) === [] && $rows[4]['title'] === 'Unit B' && $rows[4]['line'] === 6, json_encode($rows));
	$check('several: two steps at once is marked', str_contains((string) ItemService::parseSeveral("A\n    B", 1, 3)[1]['error'], 'two steps'));
	$check('several: an indented first line is marked', str_contains((string) ItemService::parseSeveral("  A", 1, 3)[0]['error'], 'first line'));
	$check('several: deeper than the named levels is marked (Q1 A)', str_contains((string) ItemService::parseSeveral("A\n  B\n    C", 1, 2)[2]['error'], 'Too deep'));
	$check('several: beneath a level-2 item, unindented lines are level 3', ItemService::parseSeveral("A", 3, 3)[0]['level'] === 3);
	$check('several: no lines is refused', $throws(fn () => ItemService::parseSeveral(" \n\t\n", 1, 3), ItemRefused::class, 'text'));
	$check('several: more than 200 lines is refused', $throws(fn () => ItemService::parseSeveral(str_repeat("x\n", 201), 1, 3), ItemRefused::class, 'text'));

	$countIn = static fn (int $p): int => (int) $q('SELECT COUNT(*) FROM items WHERE project_id = :p', ['p' => $p])->fetchColumn();
	$n0      = $countIn($math3);
	$prev    = $P3['items']->addSeveral($math3, null, "Unit X\n  Lesson X1\n    Task X1a\n  Lesson X2", false);
	$check('several: preview saves nothing', $prev['made'] === [] && $prev['errors'] === 0 && $countIn($math3) === $n0
		&& array_column($prev['rows'], 'levelName') === ['Unit', 'Lesson', 'Assignment', 'Lesson'], json_encode($prev['rows']));
	$bad = $P3['items']->addSeveral($math3, null, "Unit Y\n      Too far", true);
	$check('several: save with a marked line saves nothing', $bad['made'] === [] && $bad['errors'] === 1 && $countIn($math3) === $n0);

	$b    = $lastLog();
	$save = $P3['items']->addSeveral($math3, null, "Unit X\n  Lesson X1\n    Task X1a\n  Lesson X2", true);
	$made = $save['made'];
	$check('several: save makes them all', count($made) === 4 && $countIn($math3) === $n0 + 4);
	$check('several: each beneath the line above it, at its level', count($made) === 4
		&& $row($made[0])['parent_id'] === null && (int) $row($made[1])['parent_id'] === $made[0]
		&& (int) $row($made[2])['parent_id'] === $made[1] && (int) $row($made[3])['parent_id'] === $made[0]
		&& (int) $row($made[2])['level'] === 3 && (int) $row($made[3])['position'] > (int) $row($made[1])['position']);
	$check('several: one log row', $logged($b) === ['item.added_several'], json_encode($logged($b)));
	$check('several: made by the person, titles only', count($made) === 4 && (int) $row($made[0])['created_by_id'] === $par3 && $row($made[0])['due_on'] === null);

	$sub = $P3['items']->addSeveral($math3, $u3, "L9\n  T9", true)['made'];
	$check('several: beneath an item', count($sub) === 2 && (int) $row($sub[0])['parent_id'] === $u3 && (int) $row($sub[0])['level'] === 2 && (int) $row($sub[1])['level'] === 3);
	$check('several: beneath the deepest level is refused', $throws(fn () => $P3['items']->addSeveral($math3, $made[2], 'X', false), ItemRefused::class));
	$check('several: a viewer may not (403)', $throws(fn () => $as($vw3)['items']->addSeveral($math3, null, 'X', false), Forbidden::class));
	$check('several: someone who cannot see the project gets 404', $throws(fn () => $as($str3)['items']->addSeveral($math3, null, 'X', false), NotFound::class));
	$check('several: an archived project is refused', $throws(fn () => $P3['items']->addSeveral($arch3, null, 'X', false), ItemRefused::class));

	// =======================================================================
	// C  Copy project (step 13)
	// =======================================================================
	$opts = $P3['projects']->copyOptions($math3);
	$check('copy: options offer the top level and Year3, Year3 marked as the original\'s place', in_array(null, array_column($opts['targets'], 'id'), true)
		&& in_array(true, array_map(static fn (array $t): bool => $t['id'] === $yr3 && $t['current'], $opts['targets']), true));
	$check('copy: the shift starts from the project\'s start date', $opts['anchor'] === $today && $opts['anchorFrom'] === 'start');
	$check('copy: items counted outside the bin', $opts['items'] === $countIn($math3) - 1, $opts['items'] . ' vs ' . $countIn($math3));

	$b   = $lastLog();
	$cp  = $P3['projects']->copy($math3, null, ['name' => 'Math3 copy', 'subprojects' => true, 'items' => true, 'members' => false, 'dates' => 'shift', 'new_start' => $day(7)]);
	$cpI = $q('SELECT * FROM items WHERE project_id = :p', ['p' => $cp])->fetchAll(\PDO::FETCH_ASSOC);
	$byT = array_column($cpI, null, 'title');
	$asg = static fn (int $item): array => array_map('intval', $q('SELECT user_id FROM item_assignees WHERE item_id = :i ORDER BY user_id', ['i' => $item])->fetchAll(\PDO::FETCH_COLUMN));
	$cpP = (array) $q('SELECT * FROM projects WHERE id = :p', ['p' => $cp])->fetch(\PDO::FETCH_ASSOC);

	$check('copy: one log row, project.copied', $logged($b) === ['project.copied'], json_encode($logged($b)));
	$check('copy: at the top, the person copying is its Lead', $cpP['parent_id'] === null
		&& (int) $q('SELECT COUNT(*) FROM project_users WHERE project_id = :p AND user_id = :u AND role_id = :r', ['p' => $cp, 'u' => $par3, 'r' => $role('lead')])->fetchColumn() === 1);
	$check('copy: every item outside the bin, none done', count($cpI) === $opts['items'] && !isset($byT['Binned3'])
		&& array_filter(array_column($cpI, 'completed_at')) === [] && isset($byT['Done3']));
	$check('copy: the start date moved to the new start', $cpP['start_on'] === $day(7));
	$check('copy: every item date moved by the same days', ($byT['Over3']['due_on'] ?? '') === $day(5) && ($byT['NotYet3']['start_on'] ?? '') === $day(8));
	$check('copy: a due moment keeps its local time across the clock change', ($byT['Moment3']['due_at'] ?? '') === '2026-11-07 05:59:00', (string) ($byT['Moment3']['due_at'] ?? ''));
	$check('copy: the tree kept (parents, levels, order)', (int) ($byT['Over3']['parent_id'] ?? 0) === (int) ($byT['U3']['id'] ?? -1)
		&& (int) $byT['Over3']['level'] === 2 && (int) $byT['Over3']['position'] < (int) $byT['Today3']['position']);
	$check('copy: without members, only the person copying stays assigned', $asg((int) $byT['Over3']['id']) === [$par3] && $asg((int) $byT['Ann3']['id']) === []);
	$check('copy: level names and status labels come along', array_column((new ProjectLevelStore($pdo, $tenant))->forProject($cp), 'name') === ['Unit', 'Lesson', 'Assignment']
		&& array_column((new ProjectStatusStore($pdo, $tenant))->forProject($cp), 'label') === array_column((new ProjectStatusStore($pdo, $tenant))->forProject($math3), 'label'));

	$cy  = $P3['projects']->copy($yr3, null, ['name' => 'Year3 copy', 'subprojects' => true, 'items' => true, 'members' => true, 'dates' => 'clear']);
	$sub = (int) $q('SELECT id FROM projects WHERE parent_id = :p', ['p' => $cy])->fetchColumn();
	$annC = (int) $q("SELECT id FROM items WHERE project_id = :p AND title = 'Ann3'", ['p' => $sub])->fetchColumn();
	$check('copy: sub-projects come along beneath the copy', $sub > 0 && $sub !== $math3);
	$check('copy: members come along with their roles', (int) $q("SELECT role_id FROM project_users WHERE project_id = :p AND user_id = :u AND state = 'member'", ['p' => $cy, 'u' => $ann3])->fetchColumn() === $role('contributor'));
	$check('copy: with members, a member stays assigned', $annC > 0 && $asg($annC) === [$ann3]);
	$check('copy: "clear" clears every date', (int) $q('SELECT COUNT(*) FROM items WHERE project_id = :p AND (due_on IS NOT NULL OR due_at IS NOT NULL OR start_on IS NOT NULL)', ['p' => $sub])->fetchColumn() === 0
		&& $q('SELECT start_on FROM projects WHERE id = :p', ['p' => $sub])->fetchColumn() === null);

	$check('copy: a blank name is refused', $throws(fn () => $P3['projects']->copy($math3, null, ['name' => ' ', 'dates' => 'keep']), ProjectRefused::class, 'name'));
	$check('copy: a shift with no new start is refused', $throws(fn () => $P3['projects']->copy($math3, null, ['name' => 'X', 'dates' => 'shift']), ProjectRefused::class, 'new_start'));
	$check('copy: someone who cannot see it gets 404', $throws(fn () => $as($str3)['projects']->copyOptions($math3), NotFound::class));
	$check('copy: into a project one may not add to is 403', $throws(fn () => $as($vw3)['projects']->copy($math3, $yr3, ['name' => 'X', 'dates' => 'keep']), Forbidden::class));
	$check('copy: an archived project may be copied (as a template)', $P3['projects']->copy($arch3, null, ['name' => 'From archive', 'items' => true, 'dates' => 'keep']) > 0);

	// explain() and can() agree on the item permissions.
	$e     = $mkEngine();
	$agree = true;

	foreach ([$pa, $k1, $k2, $helen, $s1, $s3, $cl] as $u)
		{
		foreach ([$book, $draft, $year, $mathH, $pA, $pB, $pOne] as $p)
			{
			foreach (['item.view', 'item.own', 'item.any', 'item.done_assigned', 'item.done_any'] as $perm)
				{
				$agree = $agree && ($e->decide($u, $perm, $p)['allowed'] === $e->allows($u, $perm, $p));
				}
			}
		}

	$check('engine: explain() and can() agree on the item permissions', $agree);

	// Wiring.
	$deps    = $container->get(Deps::class);
	$guardOf = static fn (object $svc): mixed => (new \ReflectionProperty($svc, 'guard'))->getValue($svc);
	$check('services: Deps::items() is the web ItemService', $deps->items() === $container->get(ItemService::class) && $guardOf($deps->items()) instanceof Permissions);
	$check('services: the item stores are not on Deps', !method_exists($deps, 'itemStore') && !method_exists($deps, 'assignees'));
	}
catch (\Throwable $e)
	{
	$fail[] = 'unexpected ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
	}
finally
	{
	foreach ($accountIds as $aid)
		{
		foreach (['sessions', 'login_attempts'] as $t)
			{
			$pdo->prepare("DELETE FROM {$t} WHERE account_id = :a")->execute(['a' => $aid]);
			}
		bfm_selftest_purge($pdo, $aid);
		$pdo->prepare("DELETE FROM accounts WHERE id = :a AND slug LIKE 'selftest-%'")->execute(['a' => $aid]);
		}

	if ($accountIds !== [])
		{
		$left = (int) $pdo->query("SELECT COUNT(*) FROM accounts WHERE slug LIKE 'selftest-%'")->fetchColumn();
		$check('cleanup: no throwaway accounts left', $left === 0);
		}

	foreach ((array) glob($tmp . DIRECTORY_SEPARATOR . '*') as $f)
		{
		@unlink((string) $f);
		}
	@rmdir($tmp);
	}

echo 'c2-selftest (PHP ' . PHP_VERSION . "): {$ok} passed, " . count($fail) . " failed\n";
foreach ($fail as $f)
	{
	echo "  FAIL: {$f}\n";
	}
exit($fail === [] ? 0 : 1);
