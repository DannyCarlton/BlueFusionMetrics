<?php
declare(strict_types=1);

/**
 * C1 self-test (C1-BUILDPLAN.md section 13): projects against the real
 * database, in a throwaway account removed at the end.
 *
 *   1  Solo with a helper: the helper's tree is their one project; the
 *      rest answers "not found", never "forbidden"; sub-projects start with
 *      a copy of the parent's level names and status labels
 *   2  Homeschool: complete / reopen follow Q5 A exactly (a click is
 *      reversed, a subject done on its own stays done); archive makes
 *      everything beneath read-only and still visible; the bin takes the
 *      tree and gives it back whole; only the binned project restores
 *      (P-3 A); moves with the who-gains / who-loses review, a stale
 *      review refused, no move inside itself, completions owned on a move;
 *      delete for good (settings.manage only, name typed); the cleanup
 *      job's purge by each account's day count
 *   3  Team with clients: the member picker never lists a stranger
 *      (Q8 C), a forged id is refused like an unknown one, exact login
 *      name works and a failed lookup is logged; the client sees one
 *      project through every route; a Contributor cannot delete or move
 *   F  form rules (names, dates, priority, colors, lengths, levels,
 *      labels and tones); status labels (own only; renamed keeps the
 *      status; removed clears it); settings (rule, default on a bad stored
 *      value, settings.manage); recent projects; one log row per change;
 *      explain() matches can() on the new rules; wiring through services.php
 *
 *   php bin\c1-selftest.php
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("c1-selftest is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';
require_once $basePath . '/tests/throwaway-accounts.php';

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Cron\CleanupJob;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Deps;
use Bfm\Core\Error\Logger;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Items\ItemStore;
use Bfm\Core\Log\ActivityLog;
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
use Bfm\Core\Projects\ProjectLevelStore;
use Bfm\Core\Projects\Presets;
use Bfm\Core\Projects\ProjectPurger;
use Bfm\Core\Projects\ProjectRefused;
use Bfm\Core\Projects\ProjectService;
use Bfm\Core\Projects\ProjectStatusStore;
use Bfm\Core\Projects\ProjectStore;
use Bfm\Core\Projects\ProjectTree;
use Bfm\Core\Projects\ProjectVisitStore;
use Bfm\Core\Settings\Settings;
use Bfm\Core\Settings\SettingsService;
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

/** True when $fn throws $class (and, for ProjectRefused, names $field when given). */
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

		return $field === null || ($e instanceof ProjectRefused && isset($e->fields[$field]));
		}

	return false;
	};

$container = new Container();
((require $basePath . '/core/services.php')(bfm_config()))($container);
$pdo = $container->get(\PDO::class);

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'c1-selftest-' . bin2hex(random_bytes(4));
@mkdir($tmp, 0775, true);

$slug      = 'selftest-' . bin2hex(random_bytes(4));
$accountId = 0;

try
	{
	// =======================================================================
	// Account, services
	// =======================================================================
	$pdo->prepare('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())')->execute(['n' => 'c1-selftest', 's' => $slug]);
	$accountId = (int) $pdo->lastInsertId();
	$keys      = bfm_selftest_seed($pdo, $accountId);

	$tenant = new TenantContext();
	$tenant->bind($accountId);

	$logger   = new Logger($tmp);
	$registry = PermissionRegistry::core();
	$sessions = new SessionStore($pdo, $tenant, AuthConfig::fromConfig([]));
	$tool     = new ToolAccess('c1-selftest');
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

	$mkSettings = static fn (): Settings => new Settings(new SettingsStore($pdo, $tenant), $logger);

	$mkProjects = static fn (Permissions|ToolAccess $g, ActivityLog $log, PermissionEngine $e, ?SessionContext $ctx): ProjectService => new ProjectService(
		$g, new ProjectStore($pdo, $tenant), new ProjectStatusStore($pdo, $tenant), new ProjectLevelStore($pdo, $tenant),
		new ItemStore($pdo, $tenant), new ProjectVisitStore($pdo, $tenant), new MembershipStore($pdo, $tenant), new RoleStore($pdo, $tenant),
		new UserAccessStore($pdo, $tenant), $e, new ProjectPurger($pdo), $mkSettings(), $log, new Transaction($pdo), $ctx,
	);

	$mkMembers = static fn (Permissions|ToolAccess $g, ActivityLog $log, PermissionEngine $e, ?SessionContext $ctx): MembershipService => new MembershipService(
		$g, new MembershipStore($pdo, $tenant), new ProjectStore($pdo, $tenant), new RoleStore($pdo, $tenant),
		new UserAccessStore($pdo, $tenant), $e, $log, new Transaction($pdo), $ctx,
	);

	$toolEngine = $mkEngine();
	$roles      = new RoleService($tool, new RoleStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), new UserLinkStore($pdo, $tenant), $toolEngine, $registry, $toolLog, new Transaction($pdo), null);
	$tMembers   = $mkMembers($tool, $toolLog, $toolEngine, null);
	$tProjects  = $mkProjects($tool, $toolLog, $toolEngine, null);

	/** A logged-in person with the web services, checked against them. */
	$as = static function (int $uid) use ($pdo, $tenant, $sessions, $mkEngine, $mkProjects, $mkMembers, $mkSettings): array
		{
		$new = $sessions->create($uid, 'browser', 'password', '192.0.2.1', 'c1-selftest');
		[$rec, $user] = $sessions->find($new->token);
		$ctx = new SessionContext();
		$ctx->bind($rec, $user);
		$eng  = $mkEngine();
		$perm = new Permissions($eng, $ctx);
		$log  = new ActivityLog($pdo, $tenant, $ctx);

		return [
			'perm'     => $perm,
			'engine'   => $eng,
			'log'      => $log,
			'projects' => $mkProjects($perm, $log, $eng, $ctx),
			'members'  => $mkMembers($perm, $log, $eng, $ctx),
			'settings' => new SettingsService($perm, $mkSettings(), new SettingsStore($pdo, $tenant), $log, new Transaction($pdo)),
			];
		};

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

	$role    = static fn (string $key): int => $keys[$key];
	$row     = static fn (int $id): array => (array) $q('SELECT * FROM projects WHERE id = :id', ['id' => $id])->fetch(\PDO::FETCH_ASSOC);
	$exists  = static fn (int $id): bool => (int) $q('SELECT COUNT(*) FROM projects WHERE id = :id', ['id' => $id])->fetchColumn() === 1;
	$ids     = static fn (array $list): array => array_column($list, 'id');
	$logged  = static fn (int $after): array => array_column((new ActivityLog($pdo, $tenant, null))->since($after), 'action');
	$lastLog = static fn (): int => (new ActivityLog($pdo, $tenant, null))->lastId();

	// =======================================================================
	// People
	// =======================================================================
	$owner = $mkUser('owner@st.local', ['admin'], 'full');
	$roles->setOwner($owner, true);

	$solo  = $mkUser('solo@st.local', ['member'], 'full');
	$helen = $mkUser('helen@st.local', ['basic'], 'full');

	$pa = $mkUser('pa@st.local', ['admin'], 'full');
	$pb = $mkUser('pb@st.local', ['member'], 'full');
	$k1 = $mkUser('k1@st.local', ['basic'], 'restricted');
	$k2 = $mkUser('k2@st.local', ['basic'], 'restricted');

	$s1  = $mkUser('s1@st.local', ['member'], 'full');
	$s2  = $mkUser('s2@st.local', ['member'], 'full');
	$s3  = $mkUser('s3@st.local', ['member'], 'full');
	$cl  = $mkUser('client@st.local', ['basic'], 'restricted');
	$cl2 = $mkUser('client2@st.local', ['basic'], 'restricted');

	// =======================================================================
	// 1  Solo with a helper
	// =======================================================================
	$asSolo  = $as($solo);
	$asHelen = $as($helen);

	$before = $lastLog();
	$book   = $asSolo['projects']->create(['name' => 'Book', 'level_preset' => 'course', 'status_preset' => 'school'], null);
	$check('solo: creating a top-level project logs created + member added', $logged($before) === ['project.created', 'member.added'], json_encode($logged($before)));
	$check('solo: the creator is Lead', $mkEngine()->membership($solo, $book)['row']['roleId'] === $role('lead'));

	$draft = $asSolo['projects']->create(['name' => 'Draft'], $book);
	$cover = $asSolo['projects']->create(['name' => 'Cover'], $book);
	$tMembers->add($draft, $helen, $role('contributor'));

	$draftLevels = array_column((new ProjectLevelStore($pdo, $tenant))->forProject($draft), 'name');
	$draftLabels = array_column((new ProjectStatusStore($pdo, $tenant))->forProject($draft), 'label');
	$check('solo: a sub-project starts with the parent\'s level names', $draftLevels === ['Unit', 'Lesson', 'Assignment'], json_encode($draftLevels));
	$check('solo: a sub-project starts with the parent\'s status labels', $draftLabels === ['On schedule', 'Behind', 'Paused'], json_encode($draftLabels));
	$check('solo: a sub-project made on a page adds no member row', $mkEngine()->membership($solo, $draft)['inherited'] === true);

	$asSolo['projects']->setSetup($book, [
		'levels'   => [['name' => 'Part', 'plural' => 'Parts']],
		'statuses' => [['label' => 'Fine', 'tone' => 'good']],
		]);
	$check('solo: a copy, not a link (parent renamed, child unchanged)',
		array_column((new ProjectLevelStore($pdo, $tenant))->forProject($draft), 'name') === ['Unit', 'Lesson', 'Assignment']);

	$check('solo: the helper\'s tree is their one project', $ids($asHelen['projects']->tree()) === [$draft], json_encode($ids($asHelen['projects']->tree())));
	$check('solo: a sibling answers not found', $throws(fn () => $asHelen['projects']->show($cover), NotFound::class));
	$check('solo: the parent answers not found', $throws(fn () => $asHelen['projects']->show($book), NotFound::class));
	$check('solo: a missing id answers not found', $throws(fn () => $asHelen['projects']->show(999999999), NotFound::class));
	$check('solo: changing a project you see without the right is forbidden', $throws(fn () => $asHelen['projects']->update($draft, ['name' => 'X']), Forbidden::class));
	$check('solo: the helper sees Draft\'s page', $asHelen['projects']->show($draft)['name'] === 'Draft');
	$check('solo: the switcher lists only Draft for the helper', $ids($asHelen['projects']->switcher()) === [$draft]);

	// =======================================================================
	// 2  Homeschool
	// =======================================================================
	$asPa = $as($pa);
	$asK1 = $as($k1);

	$year    = $asPa['projects']->create(['name' => 'Year 2026', 'status_preset' => 'school'], null);
	$math    = $asPa['projects']->create(['name' => 'Math'], $year);
	$science = $asPa['projects']->create(['name' => 'Science'], $year);
	$fair    = $asPa['projects']->create(['name' => 'Fair'], $science);
	$tMembers->add($year, $pb, $role('lead'));
	$tMembers->add($year, $k1, $role('contributor'));
	$tMembers->add($year, $k2, $role('contributor'));

	// Complete and reopen (Q5 A).
	$asPa['projects']->complete($science);
	$check('complete: Science done with itself', (int) $row($science)['completed_with_id'] === $science);
	$check('complete: Fair done with Science\'s click', (int) $row($fair)['completed_with_id'] === $science);

	$before = $lastLog();
	$n      = $asPa['projects']->complete($year);
	$check('complete: the year\'s click reaches only what was open', $n === 2, (string) $n);
	$check('complete: one log row', $logged($before) === ['project.completed']);
	$check('complete: Math done with the year', (int) $row($math)['completed_with_id'] === $year);
	$check('complete: Science keeps its own completion', (int) $row($science)['completed_with_id'] === $science);
	$check('complete: twice is refused', $throws(fn () => $asPa['projects']->complete($year), ProjectRefused::class));

	$asPa['projects']->reopen($year);
	$check('reopen: the year and Math reopen', $row($year)['completed_at'] === null && $row($math)['completed_at'] === null);
	$check('reopen: Science, done on its own, stays done', $row($science)['completed_at'] !== null && $row($fair)['completed_at'] !== null);

	$asPa['projects']->reopen($science);
	$check('reopen: Science reopens with what its own click did', $row($science)['completed_at'] === null && $row($fair)['completed_at'] === null);

	// Archive (Q3 B, rule 9).
	$asPa['projects']->archive($year);
	$e = $mkEngine();
	$check('archive: a child still sees Math', $e->allows($k1, 'project.view', $math));
	$check('archive: a child cannot add work in Math', !$e->allows($k1, 'item.own', $math));
	$check('archive: a child still sees Math\'s items (rule 9 keeps item.view)', $e->allows($k1, 'item.view', $math));
	$check('archive: nobody marks items done in it', !$e->allows($pa, 'item.done_any', $math));
	$check('archive: not even the Lead changes members', !$e->allows($pa, 'members.manage', $math));
	$check('archive: the Lead may still unarchive', $e->allows($pa, 'project.edit', $year));
	$steps = implode(' ', $e->decide($k1, 'item.own', $math)['steps']);
	// E2 6c finding 21: the why page never names a {project} above (the reader may not see it).
	$check('archive: explained', str_contains($steps, 'Archived (inside an archived {project} above it)') && !str_contains($steps, 'Year 2026'), $steps);
	$check('archive: the year is read-only to the service', $throws(fn () => $asPa['projects']->update($math, ['name' => 'X']), ProjectRefused::class));
	$check('archive: nothing new inside it', $throws(fn () => $asPa['projects']->create(['name' => 'Art'], $year), ProjectRefused::class));
	$check('archive: gone from the tree', !in_array($math, $ids($as($pa)['projects']->tree()), true));
	$check('archive: on the archived list (the year only)', $ids($as($pa)['projects']->archivedList()) === [$year]);
	$check('archive: a subject cannot be unarchived on its own', $throws(fn () => $asPa['projects']->unarchive($math), ProjectRefused::class));
	$asPa['projects']->unarchive($year);
	$check('archive: unarchived, Math is workable again', $mkEngine()->allows($k1, 'item.own', $math));

	// The bin (Q4 B, Q5 A, P-3 A, rule 8).
	$asPa['projects']->delete($year);
	$asK1 = $as($k1);
	$asPa = $as($pa);
	$check('bin: a child\'s tree is empty', $asK1['projects']->tree() === []);
	$check('bin: Math answers not found to a child', $throws(fn () => $asK1['projects']->show($math), NotFound::class));
	$check('bin: rule 8 refuses even seeing it', !$mkEngine()->allows($pa, 'project.view', $math));
	$check('bin: the Lead may still restore it', $mkEngine()->allows($pa, 'project.delete', $year));
	$bin = $asPa['projects']->binList();
	$check('bin: lists the year, not what went with it', $ids($bin) === [$year], json_encode($ids($bin)));
	$check('bin: shows the day it goes for good', ($bin[0]['removedOn'] ?? '') !== '');
	$check('bin: a subject has no Restore of its own (P-3 A)', $throws(fn () => $asPa['projects']->restore($math), ProjectRefused::class));
	$check('bin: a child cannot restore it', $throws(fn () => $asK1['projects']->restore($year), NotFound::class));
	$asPa['projects']->restore($year);
	$check('bin: restored, the tree is back', in_array($math, $ids($as($k1)['projects']->tree()), true) && in_array($fair, $ids($as($pa)['projects']->tree()), true));
	$check('bin: a child cannot delete', $throws(fn () => $as($k1)['projects']->delete($math), Forbidden::class));

	// Moves (Q6 A).
	$asPa  = $as($pa);
	$year2 = $asPa['projects']->create(['name' => 'Year 2027'], null);
	$check('move: not inside itself', $throws(fn () => $asPa['projects']->moveReview($year, $math), ProjectRefused::class));
	$check('move: not where it already is', $throws(fn () => $asPa['projects']->moveReview($math, $year), ProjectRefused::class));

	$review = $asPa['projects']->moveReview($math, $year2);
	$lost   = array_column($review['losses'], 'person');
	$check('move: the review shows who loses Math', in_array('K1', $lost, true) && in_array('Pb', $lost, true) && !in_array('Pa', $lost, true), json_encode($review['losses']));
	$check('move: the review changes nothing', (int) $row($math)['parent_id'] === $year);

	$tMembers->add($year2, $k1, $role('viewer'));
	$check('move: a stale review is refused', $throws(fn () => $as($pa)['projects']->move($math, $year2, $review['fingerprint']), ProjectRefused::class));

	$asPa   = $as($pa);
	$review = $asPa['projects']->moveReview($math, $year2);
	$check('move: the new review knows K1 keeps it', !in_array('K1', array_column($review['losses'], 'person'), true), json_encode($review['losses']));
	$check('move: the new review shows K1\'s role change', in_array('K1', array_column($review['roles'], 'person'), true), json_encode($review['roles']));
	$before = $lastLog();
	$asPa['projects']->move($math, $year2, $review['fingerprint']);
	$check('move: moved, one log row', (int) $row($math)['parent_id'] === $year2 && $logged($before) === ['project.moved']);
	$check('move: K2 can no longer see Math', !$mkEngine()->allows($k2, 'project.view', $math));

	$asPa = $as($pa);
	$asPa['projects']->complete($year2);
	$check('move: Math done with Year 2027', (int) $row($math)['completed_with_id'] === $year2);
	$review = $asPa['projects']->moveReview($math, $year);
	$asPa['projects']->move($math, $year, $review['fingerprint']);
	$check('move: the completion becomes Math\'s own', (int) $row($math)['completed_with_id'] === $math);
	$as($pa)['projects']->reopen($year2);
	$check('move: reopening the old parent leaves Math alone', $row($math)['completed_at'] !== null);

	$check('move: a Contributor cannot move', $throws(fn () => $as($k1)['projects']->moveReview($math, $year2), Forbidden::class));

	// Delete for good (P-2 A).
	$asPa   = $as($pa);
	$old    = $asPa['projects']->create(['name' => 'Old Year'], null);
	$oldSub = $asPa['projects']->create(['name' => 'Old Math'], $old);
	$check('purge: only from the bin', $throws(fn () => $asPa['projects']->purgeNow($old, 'Old Year'), ProjectRefused::class));
	$asPa['projects']->delete($old);
	$check('purge: the name must match', $throws(fn () => $as($pa)['projects']->purgeNow($old, 'Old'), ProjectRefused::class, 'confirm_name'));
	$check('purge: a Lead without settings.manage cannot', $throws(fn () => $as($pb)['projects']->purgeNow($old, 'Old Year'), Forbidden::class));
	$before = $lastLog();
	$n      = $as($pa)['projects']->purgeNow($old, 'Old Year');
	$check('purge: both removed', $n === 2 && !$exists($old) && !$exists($oldSub));
	$check('purge: one log row per project', $logged($before) === ['project.purged', 'project.purged']);

	$check('purge: the parent key refuses a stray parent delete', $throws(
		fn () => $q('DELETE FROM projects WHERE id = :id', ['id' => $year]), \PDOException::class));

	// The cleanup job's purge, by each account's day count.
	$asPa   = $as($pa);
	$due    = $asPa['projects']->create(['name' => 'Due Year'], null);
	$dueSub = $asPa['projects']->create(['name' => 'Due Math'], $due);
	$asPa['projects']->delete($due);
	$q('UPDATE projects SET deleted_at = NOW() - INTERVAL 31 DAY WHERE id = :id', ['id' => $due]);

	$purger  = new ProjectPurger($pdo);
	$inDue   = static fn (): array => array_column(array_filter($purger->due(500), static fn (array $d): bool => $d['accountId'] === $accountId), 'id');
	$check('cleanup: due after 30 days by default', $inDue() === [$due], json_encode($inDue()));

	$as($pa)['settings']->set('projects.bin_days', '60');
	$check('cleanup: not due with 60 days', $inDue() === []);
	$as($pa)['settings']->set('projects.bin_days', '10');
	$check('cleanup: due again with 10', $inDue() === [$due]);

	$before = $lastLog();
	(new CleanupJob($pdo, $purger, new \Bfm\Core\Items\ItemPurger($pdo)))->run(10);
	$check('cleanup: removed with what was inside it', !$exists($due) && !$exists($dueSub));
	$labels = $q("SELECT actor_label FROM activity_log WHERE account_id = :a AND id > :b AND action = 'project.purged'", ['a' => $accountId, 'b' => $before])->fetchAll(\PDO::FETCH_COLUMN);
	$check('cleanup: logged per project as the cleanup job', $labels === ['cleanup job', 'cleanup job'], json_encode($labels));

	// =======================================================================
	// 3  Team with clients
	// =======================================================================
	$asS1  = $as($s1);
	$asS2  = $as($s2);
	$projA = $asS1['projects']->create(['name' => 'Client A site'], null);
	$projB = $asS2['projects']->create(['name' => 'Client B site'], null);
	$tMembers->add($projA, $cl, $role('commenter'));
	$tMembers->add($projA, $s3, $role('contributor'));
	$tMembers->add($projB, $cl2, $role('commenter'));

	$asS1  = $as($s1);
	$cands = $ids($asS1['members']->candidates($projA));
	$check('picker: a Lead is never shown the other client', !in_array($cl2, $cands, true) && !in_array($s2, $cands, true), json_encode($cands));
	// The admin manages members only as a member (B3 Q4 B): join first.
	$tMembers->add($projA, $pa, $role('lead'));
	$check('picker: an admin (users.manage) sees everyone', in_array($cl2, $ids($as($pa)['members']->candidates($projA)), true));
	$check('picker: a forged id is refused like an unknown one', $throws(fn () => $asS1['members']->add($projA, $cl2, $role('viewer')), RoleRefused::class));

	$before = $lastLog();
	$check('picker: an unknown login name is refused', $throws(fn () => $as($s1)['members']->addByLogin($projA, 'nobody@st.local', $role('viewer')), RoleRefused::class));
	$check('picker: the failed lookup is logged', $logged($before) === ['member.lookup_failed']);
	$as($s1)['members']->addByLogin($projA, 'S2@ST.local', $role('viewer'));
	$check('picker: an exact login name adds them (any case)', $mkEngine()->allows($s2, 'project.view', $projA));

	$asCl = $as($cl);
	$check('client: the tree is one project', $ids($asCl['projects']->tree()) === [$projA]);
	$check('client: the switcher is one project', $ids($asCl['projects']->switcher()) === [$projA]);
	$check('client: the other client\'s project is not found', $throws(fn () => $asCl['projects']->show($projB), NotFound::class));
	$check('client: no bin, no archive', $asCl['projects']->binList() === [] && $asCl['projects']->archivedList() === []);
	$check('client: no move review of another project', $throws(fn () => $asCl['projects']->moveReview($projB, null), NotFound::class));
	$check('client: no affected-list of another project', $throws(fn () => $asCl['projects']->affected($projB, 'delete'), NotFound::class));
	$check('client: cannot start a project', $throws(fn () => $asCl['projects']->create(['name' => 'Mine'], null), Forbidden::class));

	$check('team: a Contributor cannot delete', $throws(fn () => $as($s3)['projects']->delete($projA), Forbidden::class));
	$check('team: a Contributor cannot add a sub-project', $throws(fn () => $as($s3)['projects']->create(['name' => 'X'], $projA), Forbidden::class));

	// =======================================================================
	// F  Forms, labels, settings, visits, wiring
	// =======================================================================
	$asS1 = $as($s1);
	$P    = $asS1['projects'];

	$check('form: a name is required', $throws(fn () => $P->create(['name' => '  '], null), ProjectRefused::class, 'name'));
	$check('form: a name of 151 is refused', $throws(fn () => $P->create(['name' => str_repeat('a', 151)], null), ProjectRefused::class, 'name'));
	$check('form: a date that does not exist', $throws(fn () => $P->create(['name' => 'D', 'start_on' => '2026-02-30'], null), ProjectRefused::class, 'start_on'));
	$check('form: due before start', $throws(fn () => $P->create(['name' => 'D', 'start_on' => '2026-05-02', 'due_on' => '2026-05-01'], null), ProjectRefused::class, 'due_on'));
	$check('form: priority outside 1-3', $throws(fn () => $P->create(['name' => 'D', 'priority' => '5'], null), ProjectRefused::class, 'priority'));
	$check('form: a color not on the list', $throws(fn () => $P->create(['name' => 'D', 'color' => 'pink'], null), ProjectRefused::class, 'color'));
	$check('form: a description over the limit', $throws(fn () => $P->create(['name' => 'D', 'description' => str_repeat('a', 20001)], null), ProjectRefused::class, 'description'));
	$check('form: five levels', $throws(fn () => $P->create(['name' => 'D', 'levels' => array_fill(0, 5, ['name' => 'L', 'plural' => ''])], null), ProjectRefused::class, 'levels'));
	$check('form: a label twice', $throws(fn () => $P->create(['name' => 'D', 'statuses' => [['label' => 'A', 'tone' => 'good'], ['label' => 'a', 'tone' => 'watch']]], null), ProjectRefused::class, 'statuses'));
	$check('form: a tone not on the list', $throws(fn () => $P->create(['name' => 'D', 'statuses' => [['label' => 'A', 'tone' => 'red']]], null), ProjectRefused::class, 'statuses'));
	$check('form: an unknown preset', $throws(fn () => $P->create(['name' => 'D', 'level_preset' => 'nope'], null), ProjectRefused::class, 'level_preset'));

	$full = $P->create([
		'name' => 'Full form', 'description' => "**Bold** and <script>x</script>", 'start_on' => '2026-10-01',
		'due_on' => '2026-12-01', 'priority' => '1', 'color' => 'teal',
		'levels' => [['name' => 'Activity', 'plural' => 'Activities'], ['name' => 'Step', 'plural' => '']],
		], null);
	$r = $row($full);
	$check('form: stored', $r['priority'] == 1 && $r['color'] === 'teal' && $r['due_on'] === '2026-12-01');
	$check('form: a blank plural becomes name + s', array_column((new ProjectLevelStore($pdo, $tenant))->forProject($full), 'plural') === ['Activities', 'Steps']);
	$shown = $as($s1)['projects']->show($full);
	$check('show: Markdown made safe', str_contains($shown['descriptionHtml'], '<strong>Bold</strong>') && !str_contains($shown['descriptionHtml'], '<script>'));
	$check('show: abilities for buttons', $shown['can']['project.edit'] === true && $shown['can']['settings.manage'] === false);

	$before = $lastLog();
	$check('update: nothing changed is no change', $as($s1)['projects']->update($full, ['name' => 'Full form']) === false && $logged($before) === []);
	$as($s1)['projects']->update($full, ['name' => 'Renamed', 'description' => 'short']);
	$details = (new ActivityLog($pdo, $tenant, null))->since($before)[0]['details'] ?? [];
	$check('update: logged with before and after, description by length only', ($details['name']['to'] ?? '') === 'Renamed' && isset($details['description']['changed']) && !str_contains(json_encode($details), 'short'), json_encode($details));

	// Status labels.
	$labels = (new ProjectStatusStore($pdo, $tenant))->forProject($full);
	$other  = (new ProjectStatusStore($pdo, $tenant))->forProject($projA);
	$check('status: another project\'s label is refused', $throws(fn () => $as($s1)['projects']->setStatus($full, $other[0]['id']), ProjectRefused::class));
	$as($s1)['projects']->setStatus($full, $labels[1]['id']);
	$check('status: set, with who and when', (int) $row($full)['status_id'] === $labels[1]['id'] && (int) $row($full)['status_set_by_id'] === $s1);
	$check('status: shown on the tree with its tone', (array_values(array_filter($as($s1)['projects']->tree(), static fn (array $p): bool => $p['id'] === $full))[0]['status']['tone'] ?? '') === 'watch');

	$as($s1)['projects']->setSetup($full, [
		'levels'   => [['name' => 'Activity', 'plural' => 'Activities']],
		'statuses' => [
			['id' => $labels[0]['id'], 'label' => $labels[0]['label'], 'tone' => 'good'],
			['id' => $labels[1]['id'], 'label' => 'Needs a look', 'tone' => 'problem'],
			],
		]);
	$check('status: a renamed label keeps the status', (int) $row($full)['status_id'] === $labels[1]['id']);
	$as($s1)['projects']->setSetup($full, [
		'levels'   => [['name' => 'Activity', 'plural' => 'Activities']],
		'statuses' => [['id' => $labels[0]['id'], 'label' => $labels[0]['label'], 'tone' => 'good']],
		]);
	$check('status: a removed label clears the status', $row($full)['status_id'] === null);

	// Settings.
	$check('settings: below the rule', $throws(fn () => $as($pa)['settings']->set('projects.bin_days', '0'), RoleRefused::class));
	$check('settings: above the rule', $throws(fn () => $as($pa)['settings']->set('projects.bin_days', '366'), RoleRefused::class));
	$check('settings: not a number', $throws(fn () => $as($pa)['settings']->set('projects.bin_days', '3x'), RoleRefused::class));
	$check('settings: only settings.manage', $throws(fn () => $as($s1)['settings']->set('projects.bin_days', '20'), Forbidden::class));
	$q("UPDATE settings SET setting_value = '9999' WHERE account_id = :a AND setting_key = 'projects.bin_days'", ['a' => $accountId]);
	$check('settings: a bad stored value reads as the default', $mkSettings()->int('projects.bin_days') === 30);

	// Recent projects (P-7 A). Earlier visits are pushed back a few minutes
	// so two visits in the same second cannot tie.
	$q('UPDATE project_visits SET visited_at = NOW() - INTERVAL 5 MINUTE WHERE account_id = :a', ['a' => $accountId]);
	$asS1 = $as($s1);
	$asS1['projects']->show($projA);
	$asS1['projects']->show($projA);
	$visits = (int) $q('SELECT COUNT(*) FROM project_visits WHERE account_id = :a AND user_id = :u AND project_id = :p', ['a' => $accountId, 'u' => $s1, 'p' => $projA])->fetchColumn();
	$check('visits: one row however often it is opened', $visits === 1);
	$check('visits: the switcher puts it first', ($as($s1)['projects']->switcher()[0]['id'] ?? 0) === $projA);
	// The side menu's list (LOOK Part 3).
	$opened = $as($s1)['projects']->openedLast();
	$check('visits: opened last, newest first, with its name and color', ($opened[0]['id'] ?? 0) === $projA && array_keys($opened[0]) === ['id', 'name', 'color']
		&& $opened[0]['name'] !== '' && count($opened) <= 10, json_encode($opened));
	$q('INSERT INTO project_visits (account_id, user_id, project_id, visited_at) VALUES (:a, :u, :p, NOW() + INTERVAL 1 MINUTE)
		ON DUPLICATE KEY UPDATE visited_at = VALUES(visited_at)', ['a' => $accountId, 'u' => $cl, 'p' => $draft]);
	$check('visits: one the person can no longer see is left out of it', !in_array($draft, array_column($as($cl)['projects']->openedLast(), 'id'), true));
	$q('UPDATE projects SET archived_at = NOW() WHERE account_id = :a AND id = :p', ['a' => $accountId, 'p' => $projA]);
	$check('visits: an archived one is left out of it', !in_array($projA, array_column($as($s1)['projects']->openedLast(), 'id'), true));
	// The side menu's count (LOOK Part 6a).
	$mine = $as($s1)['projects'];
	$check('side menu: its count is the length of the Projects page\'s list, archived ones left out', $mine->shownCount() === count($mine->tree())
		&& !in_array($projA, array_column($mine->tree(), 'id'), true) && $mine->shownCount() > 0, (string) $mine->shownCount());
	$q('UPDATE projects SET archived_at = NULL WHERE account_id = :a AND id = :p', ['a' => $accountId, 'p' => $projA]);
	$q('DELETE FROM project_visits WHERE account_id = :a AND user_id = :u', ['a' => $accountId, 'u' => $cl]);

	// The tree helper.
	$t = ['1' => ['id' => 1, 'parentId' => null, 'name' => 'A'], '2' => ['id' => 2, 'parentId' => 1, 'name' => 'B'], '3' => ['id' => 3, 'parentId' => 2, 'name' => 'C']];
	$t = [1 => $t['1'], 2 => $t['2'], 3 => $t['3']];
	$check('tree: deepest first', ProjectTree::deepestFirst($t, 1) === [3, 2, 1]);
	$check('tree: path', ProjectTree::path($t, 3) === 'A › B › C');
	$loop = [1 => ['id' => 1, 'parentId' => 2, 'name' => 'A'], 2 => ['id' => 2, 'parentId' => 1, 'name' => 'B']];
	$check('tree: a loop never hangs', count(ProjectTree::upward($loop, 1)) === 2 && count(ProjectTree::beneath($loop, 1)) <= 1);

	// explain() and can() agree on the new rules.
	$e     = $mkEngine();
	$agree = true;

	foreach ([$pa, $pb, $k1, $s1, $cl, $owner] as $u)
		{
		foreach ([$year, $math, $projA, $projB, $full] as $p)
			{
			foreach (['project.view', 'project.edit', 'project.delete', 'item.own', 'members.manage'] as $perm)
				{
				$agree = $agree && ($e->decide($u, $perm, $p)['allowed'] === $e->allows($u, $perm, $p));
				}
			}
		}

	$check('engine: explain() and can() agree', $agree);
	$check('engine: the Owner is not exempt from the bin rule', (function () use ($as, $owner, $mkEngine, $year, $pa): bool
		{
		$as($pa)['projects']->delete($year);
		$no = !$mkEngine()->allows($owner, 'project.view', $year);
		$as($pa)['projects']->restore($year);

		return $no;
		})());

	// Wiring.
	$deps    = $container->get(Deps::class);
	$guardOf = static fn (object $svc): mixed => (new \ReflectionProperty($svc, 'guard'))->getValue($svc);
	$check('services: Deps::projects() is the web ProjectService', $deps->projects() === $container->get(ProjectService::class) && $guardOf($deps->projects()) instanceof Permissions);
	$check('services: Deps::settings() is the web SettingsService', $deps->settings() === $container->get(SettingsService::class) && $guardOf($deps->settings()) instanceof Permissions);
	$check('services: the purger is not on Deps', !method_exists($deps, 'purger'));

	// P-6 A (Part 2): every project color has a light and a dark shade in
	// the default theme's tokens, each at least 3:1 against that theme's
	// surface (WCAG 1.4.11, non-text).
	$css    = (string) file_get_contents($basePath . '/public/themes/default/css/tokens.css');
	$dark   = strpos($css, 'prefers-color-scheme: dark');
	$blocks = [
		'light' => $dark === false ? $css : substr($css, 0, $dark),
		'dark'  => $dark === false ? '' : substr($css, $dark),
		];
	$lum = static function (string $hex): float
		{
		$c = array_map(static function (string $h): float
			{
			$v = hexdec($h) / 255;

			return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
			}, str_split(ltrim($hex, '#'), 2));

		return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
		};

	foreach ($blocks as $which => $text)
		{
		$surface = preg_match('/--bfm-surface:\s*(#[0-9a-fA-F]{6})/', $text, $m) === 1 ? $m[1] : null;
		$check("tokens ({$which}): --bfm-surface found", $surface !== null);

		foreach (Presets::COLORS as $c)
			{
			$found = preg_match('/--bfm-project-' . $c . ':\s*(#[0-9a-fA-F]{6})/', $text, $m) === 1;
			$ratio = 0.0;

			if ($found && $surface !== null)
				{
				$a     = $lum($m[1]);
				$b     = $lum($surface);
				$ratio = (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
				}

			$check("tokens ({$which}): {$c} defined, at least 3:1 against the surface", $found && $ratio >= 3.0, sprintf('%.2f', $ratio));
			}
		}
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

echo 'c1-selftest (PHP ' . PHP_VERSION . "): {$ok} passed, " . count($fail) . " failed\n";
foreach ($fail as $f)
	{
	echo "  FAIL: {$f}\n";
	}
exit($fail === [] ? 0 : 1);
