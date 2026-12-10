<?php
declare(strict_types=1);

/**
 * M1 self-test, section AY (M1 Part 13 step 23e; M1-P13-QUESTIONS-PROPOSED.md,
 * P13-Q10 A, Q11 A, Q12 A): suggested roles.
 *
 *   manifest  module.json `roles` on a permission: read in Roles and Limits'
 *             order; each refusal (a site role on a project permission, a
 *             project role or a Limit on a site permission, an unknown key, a
 *             key twice, an empty list, not a list, not text); words()
 *   plan      ModuleSuggestedRoles::plan() on made-up roles: what is held is
 *             left out, a deleted starting row is skipped, a renamed one is
 *             named as it is now, the Full grants the site adds (P13-Q13 A:
 *             implied, only while a suggested project role exists here), a
 *             permission not registered here left out, the hash
 *   site      (one account, module zqsg on and Ready, zqsh off) the Modules
 *             page's count and link; suggestion() 404 for a module off here and
 *             for someone who may not use the Modules page; the review page
 *             (current names, the Limit lines, the implied Full line, the
 *             skipped line, escaped); a confirm with a stale hash adds nothing
 *             (409); the confirm adds every grant in one go, logs one
 *             role.updated per role, removes nothing; the button goes, and
 *             comes back when a grant is later removed; a second confirm
 *             adds nothing
 *
 * Run by bin/m1-selftest.php in a process of its own; prints FAIL lines and,
 * last, "AY <passed> <failed>". Module ids zqs* only; everything is removed at
 * the end, and anything a crashed run left first.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';
require_once $basePath . '/tests/throwaway-accounts.php';
require_once $basePath . '/core/Template/helpers.php';
require_once $basePath . '/core/pages/admin.php';
require_once $basePath . '/core/pages/modules.php';

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\CredentialStore;
use Bfm\Core\Auth\LoginThrottle;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\Platform;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Error\Logger;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Modules\ModuleAdminService;
use Bfm\Core\Modules\ModuleFolder;
use Bfm\Core\Modules\ModuleManifest;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Modules\ModuleSuggestedRoles;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;

$pass = 0;
$fail = 0;

$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void
	{
	if ($ok)
		{
		$pass++;
		return;
		}

	$fail++;
	echo '  FAIL  AY ' . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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

$rmTree = static function (string $dir): void
	{
	if (!is_dir($dir))
		{
		return;
		}

	$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
		\RecursiveIteratorIterator::CHILD_FIRST);

	foreach ($it as $item)
		{
		$item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
		}

	@rmdir($dir);
	};

$json = static fn (array $d): string => json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

// ============================================================== manifest
$perm = static fn (string $scope, mixed $roles): array => ['name' => 'zqsg.thing.do', 'scope' => $scope, 'label' => 'Do it',
	'description' => 'Does it.', 'roles' => $roles];
$read = static fn (array $p): array => ModuleManifest::read($json(['id' => 'zqsg', 'name' => 'Suggest', 'version' => '1.0.0',
	'core' => '0.14.0', 'permissions' => [$p]]), 'zqsg');

$r = $read($perm('project', ['restricted', 'contributor', 'full']));
$check('manifest: project roles and Limits read, in Roles and Limits\' order',
	($r['manifest']['permissions']['zqsg.thing.do']['roles'] ?? null) === ['contributor', 'full', 'restricted'], json_encode($r));
$r = $read(['name' => 'zqsg.thing.do', 'scope' => 'site', 'label' => 'Do it', 'description' => 'Does it.']);
$check('manifest: no `roles`, an empty list', ($r['manifest']['permissions']['zqsg.thing.do']['roles'] ?? null) === [], json_encode($r));
$r = $read($perm('site', ['basic', 'admin']));
$check('manifest: site roles read', ($r['manifest']['permissions']['zqsg.thing.do']['roles'] ?? null) === ['admin', 'basic'], json_encode($r));

foreach ([
	'a site role on a project permission'   => [$perm('project', ['admin']), '`admin` is a site role, and this is a project permission'],
	'a project role on a site permission'   => [$perm('site', ['lead']), '`lead` is a project role, and this is a site permission'],
	'a Limit on a site permission'          => [$perm('site', ['full']), '`full` is a Limit, and a Limit holds only project permissions'],
	'an unknown key (a role\'s name)'       => [$perm('project', ['Contributor']), 'is not the key of a starting role'],
	'a key twice'                           => [$perm('project', ['lead', 'lead']), '`roles` names `lead` twice'],
	'an empty list'                         => [$perm('project', []), '`roles` must be a list'],
	'an object, not a list'                 => [$perm('project', ['a' => 'lead']), '`roles` must be a list'],
	'not text'                              => [$perm('project', [3]), '`roles` must list keys as text'],
	] as $what => [$p, $says])
	{
	$r = $read($p);
	$check('manifest: refused, ' . $what, $r['manifest'] === null && str_contains(implode(' ', $r['faults']), $says), json_encode($r['faults']));
	}

$check('manifest: words()', ModuleSuggestedRoles::words(['lead', 'contributor', 'full']) === ['Lead', 'Contributor', 'Full Limit']);
$check('manifest: keysFor()', ModuleSuggestedRoles::keysFor('site') === ['admin', 'member', 'basic']
	&& ModuleSuggestedRoles::keysFor('project') === ['lead', 'contributor', 'commenter', 'viewer', 'full', 'restricted']);

// ================================================================== plan
$roles = [
	1 => ['id' => 1, 'scope' => 'site', 'key' => 'admin', 'name' => 'Admin', 'permissions' => []],
	4 => ['id' => 4, 'scope' => 'project', 'key' => 'lead', 'name' => 'Lead', 'permissions' => ['zqsg.quiz.edit']],
	5 => ['id' => 5, 'scope' => 'project', 'key' => 'contributor', 'name' => 'Student', 'permissions' => []],
	7 => ['id' => 7, 'scope' => 'project', 'key' => 'viewer', 'name' => 'Viewer', 'permissions' => []],
	8 => ['id' => 8, 'scope' => 'limit', 'key' => 'full', 'name' => 'Full', 'permissions' => []],
	9 => ['id' => 9, 'scope' => 'limit', 'key' => 'restricted', 'name' => 'Restricted', 'permissions' => []],
	12 => ['id' => 12, 'scope' => 'project', 'key' => null, 'name' => 'Made here', 'permissions' => []],
	];
$perms = [
	'zqsg.quiz.take'  => ['scope' => 'project', 'label' => 'Take quizzes', 'roles' => ['contributor', 'viewer', 'restricted']],
	'zqsg.quiz.edit'  => ['scope' => 'project', 'label' => 'Edit quizzes', 'roles' => ['lead', 'full']],
	'zqsg.grades.see' => ['scope' => 'site', 'label' => 'See every grade', 'roles' => ['admin']],
	'zqsg.note.keep'  => ['scope' => 'project', 'label' => 'Keep notes', 'roles' => ['commenter']],
	'zqsg.plain'      => ['scope' => 'project', 'label' => 'Plain', 'roles' => []],
	];
$plan = ModuleSuggestedRoles::plan($perms, $roles);
$shape = array_map(static fn (array $g): string => $g['name'] . ': ' . implode(', ', array_column($g['perms'], 'label')), $plan['groups']);

$check('plan: one group per role or Limit gaining something, in the roles\' order, current names; Lead holds its own already',
	$shape === ['Admin: See every grade', 'Student: Take quizzes', 'Viewer: Take quizzes', 'Full: Take quizzes, Edit quizzes',
	'Restricted: Take quizzes'], json_encode($shape));
$check('plan: count (the implied Full grant included)', $plan['count'] === 6, (string) $plan['count']);
$check('plan: the deleted Commenter row skipped, by its starting name', $plan['skipped'] === [['key' => 'commenter',
	'name' => 'Commenter', 'scope' => 'project', 'perms' => ['Keep notes']]], json_encode($plan['skipped']));
$fullPerms = array_values(array_filter($plan['groups'], static fn (array $g): bool => $g['key'] === 'full'))[0]['perms'] ?? [];
$check('plan: Q13 A: Take quizzes (project roles suggested, not Full) implied for Full; Edit quizzes (Full suggested) not',
	array_map(static fn (array $p): string => $p['name'] . ($p['implied'] ? ' implied' : ''), $fullPerms)
	=== ['zqsg.quiz.take implied', 'zqsg.quiz.edit'], json_encode($fullPerms));
$check('plan: Q13 A: Keep notes not implied, since its one suggested project role was deleted here',
	!in_array('zqsg.note.keep', array_column($fullPerms, 'name'), true));
$check('plan: every role\'s own grant is not implied', array_filter(array_merge(...array_map(
	static fn (array $g): array => $g['key'] === 'full' ? [] : array_column($g['perms'], 'implied'), $plan['groups'])), static fn ($i) => $i) === []);
$check('plan: grants()', ModuleSuggestedRoles::grants($plan) === [1 => ['zqsg.grades.see'], 5 => ['zqsg.quiz.take'],
	7 => ['zqsg.quiz.take'], 8 => ['zqsg.quiz.take', 'zqsg.quiz.edit'], 9 => ['zqsg.quiz.take']],
	json_encode(ModuleSuggestedRoles::grants($plan)));

$only = ModuleSuggestedRoles::plan(['zqsg.kid' => ['scope' => 'project', 'label' => 'Kid', 'roles' => ['restricted']]], $roles);
$check('plan: Q13 A: a permission suggested only to a Limit implies nothing for Full', ModuleSuggestedRoles::grants($only) === [9 => ['zqsg.kid']],
	json_encode(ModuleSuggestedRoles::grants($only)));
$noFull = $roles;
unset($noFull[8]);
$gone = ModuleSuggestedRoles::plan($perms, $noFull);
$check('plan: Q13 A: a deleted Full row: nothing implied and nothing skipped for it (Full was suggested only Edit quizzes)',
	$gone['count'] === 4 && array_column($gone['skipped'], 'key') === ['commenter', 'full'] && ($gone['skipped'][1]['perms'] ?? null) === ['Edit quizzes'],
	json_encode($gone));
$renamed = $roles;
$renamed[8]['name'] = 'Everyone';
$check('plan: Q13 A: a renamed Full row is offered by its current name',
	in_array('Everyone', array_column(ModuleSuggestedRoles::plan($perms, $renamed)['groups'], 'name'), true));

$roles[8]['permissions'][] = 'zqsg.quiz.take';
$again = ModuleSuggestedRoles::plan($perms, $roles);
$check('plan: Full already holding Take quizzes: nothing implied, one grant fewer, a different hash',
	$again['count'] === 5 && $again['hash'] !== $plan['hash'] && ModuleSuggestedRoles::grants($again)[8] === ['zqsg.quiz.edit'],
	json_encode($again['groups']));
$roles[4]['permissions'] = [];
$check('plan: the hash changes with what would be added (Lead no longer holds Edit quizzes)',
	ModuleSuggestedRoles::plan($perms, $roles)['hash'] !== $plan['hash'] && ModuleSuggestedRoles::plan($perms, $roles)['count'] === 6);
$roles[4]['permissions'] = ['zqsg.quiz.edit'];

$noSite = ModuleSuggestedRoles::plan($perms, $roles, static fn (string $p): bool => $p !== 'zqsg.grades.see');
$check('plan: a permission not registered here is left out', $noSite['count'] === 4 && ($noSite['groups'][0]['name'] ?? '') === 'Student',
	json_encode($noSite['groups']));

// ============================================================ the database
$cfg    = bfm_config();
$appUrl = (string) ($cfg['app']['url'] ?? '');
$tmp    = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-ay-' . bin2hex(random_bytes(4));
$mods   = $tmp . DIRECTORY_SEPARATOR . 'modules';
mkdir($mods, 0775, true);

$services = static function () use ($basePath, $cfg): Container
	{
	$c = new Container();
	((require $basePath . '/core/services.php')($cfg))($c);

	return $c;
	};

$boot = $services();
$pdo  = $boot->get(\PDO::class);

$clear = static function (\PDO $pdo): void
	{
	$pdo->exec("DELETE FROM account_modules WHERE module_id LIKE 'zqs%'");
	$pdo->exec("DELETE FROM modules WHERE id LIKE 'zqs%'");
	};

$req = static function (string $method, string $path, array $route = [], array $post = []) use ($appUrl): Request
	{
	return (new Request($method, $path, [], $post, ['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '192.0.2.10',
		'HTTP_USER_AGENT' => 'm1-suggest'], [], $appUrl))->withRouteParams($route);
	};

$accountIds = [];

try
	{
	$clear($pdo);

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M1 Suggest', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$accountId    = (int) $pdo->lastInsertId();
	$accountIds[] = $accountId;
	$keys         = bfm_selftest_seed($pdo, $accountId);

	$addUser = static function (string $login, string $name, bool $owner, string $siteRole = 'basic') use ($pdo, $accountId, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $accountId, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash('Right-pass-23e'), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $accountId, 'u' => $id, 'r' => $keys[$siteRole]]);
			}

		return $id;
		};

	$owner = $addUser('owner@ay.local', 'Olive Owner', true);
	$admin = $addUser('admin@ay.local', 'Adam Admin', false, 'admin');

	// The account as it might stand: Contributor renamed (with a quote, to
	// see it escaped), Commenter deleted, Lead already holding one grant.
	$pdo->prepare('UPDATE roles SET name = :n WHERE id = :r')->execute(['n' => 'Student <"pupil">', 'r' => $keys['contributor']]);
	$pdo->prepare('DELETE FROM role_permissions WHERE role_id = :r')->execute(['r' => $keys['commenter']]);
	$pdo->prepare('DELETE FROM roles WHERE id = :r')->execute(['r' => $keys['commenter']]);
	$pdo->prepare('INSERT INTO role_permissions (account_id, role_id, permission) VALUES (:a, :r, :p)')
		->execute(['a' => $accountId, 'r' => $keys['lead'], 'p' => 'zqsg.quiz.edit']);

	$module = static function (string $id, array $permissions, bool $on) use ($mods, $json, $pdo, $accountId): void
		{
		$dir = $mods . '/' . $id;
		mkdir($dir, 0775, true);
		file_put_contents($dir . '/module.json', $json(['id' => $id, 'name' => 'Module ' . strtoupper($id), 'version' => '1.0.0',
			'core' => '0.14.0', 'permissions' => $permissions]));

		$pdo->prepare('INSERT INTO modules (id, version, state, fingerprint, created_at) VALUES (:i, :v, :s, :f, UTC_TIMESTAMP())')
			->execute(['i' => $id, 'v' => '1.0.0', 's' => 'ready', 'f' => ModuleFolder::walk($dir)['fingerprint']]);

		if ($on)
			{
			$pdo->prepare('INSERT INTO account_modules (account_id, module_id, on_at, off_at) VALUES (:a, :m, UTC_TIMESTAMP(), NULL)')
				->execute(['a' => $accountId, 'm' => $id]);
			}
		};

	$module('zqsg', [
		['name' => 'zqsg.quiz.take', 'scope' => 'project', 'label' => 'Take quizzes', 'description' => 'Answer quizzes.',
			'roles' => ['contributor', 'viewer', 'restricted']],
		['name' => 'zqsg.quiz.edit', 'scope' => 'project', 'label' => 'Edit quizzes', 'description' => 'Change quizzes.',
			'roles' => ['lead', 'full']],
		['name' => 'zqsg.grades.see', 'scope' => 'site', 'label' => 'See every grade', 'description' => 'Every grade.', 'roles' => ['admin']],
		['name' => 'zqsg.note.keep', 'scope' => 'project', 'label' => 'Keep notes', 'description' => 'Notes.', 'roles' => ['commenter']],
		['name' => 'zqsg.plain', 'scope' => 'project', 'label' => 'Plain', 'description' => 'Nothing suggested.'],
		], true);
	$module('zqsh', [['name' => 'zqsh.x', 'scope' => 'site', 'label' => 'X', 'description' => 'X.', 'roles' => ['admin']]], false);

	$as = static function (int $user) use ($services, $mods, $accountId): Container
		{
		$c = $services();
		$c->value('modules.dir', $mods);
		$tenant = $c->get(TenantContext::class);
		$tenant->bind($accountId);
		$sessions  = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
		$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm1-suggest');
		[$rec, $u] = $sessions->find($new->token);
		$c->get(SessionContext::class)->bind($rec, $u);

		// The container's own Modules page answers only for the site's first
		// account; this one answers for the test's.
		$c->shared(ModuleAdminService::class, static fn (Container $c): ModuleAdminService => new ModuleAdminService(
			$c->get(ModuleRegistry::class), static fn (): \PDO => $c->get(\PDO::class), $c->get(TenantContext::class),
			$c->get(Permissions::class), $c->get(PermissionEngine::class), $c->get(SessionContext::class), $c->get(LoginThrottle::class),
			$c->get(CredentialStore::class), $c->get(ActivityLog::class), $c->get(Logger::class), $c->get(Platform::class),
			dirname(__DIR__), bfm_core_version(), static fn (): int => $accountId, null));

		return $c;
		};

	$held = static function () use ($pdo, $accountId): array
		{
		$s = $pdo->prepare("SELECT r.role_key, p.permission FROM role_permissions p JOIN roles r ON r.id = p.role_id"
			. " WHERE p.account_id = :a AND p.permission LIKE 'zqsg.%' ORDER BY r.role_key, p.permission");
		$s->execute(['a' => $accountId]);

		return array_map(static fn (array $r): string => $r['role_key'] . ' ' . $r['permission'], $s->fetchAll(\PDO::FETCH_ASSOC));
		};

	$suggestOf = static function (Container $c): ?int
		{
		foreach ($c->get(ModuleAdminService::class)->overview()['rows'] as $row)
			{
			if ($row['id'] === 'zqsg')
				{
				return (int) $row['suggest'];
				}
			}

		return null;
		};

	// ========================================================== the site
	$o = $as($owner);
	$check('site: the Modules page counts what the suggestion would add (the implied Full grant included)', $suggestOf($o) === 6,
		(string) $suggestOf($o));

	$page = modules_index($req('GET', '/admin/modules'), $o->get(Deps::class))->body();
	$check('site: ... and links "Add suggested roles" to the review', str_contains($page, '/admin/roles/suggested/zqsg">Add suggested roles</a>')
		&& str_contains($page, 'It suggests 6 grants'), substr(strip_tags($page), 0, 600));
	$check('site: ... not for the module that is off', !str_contains($page, '/admin/roles/suggested/zqsh'));

	$check('site: suggestion() 404 for a module off here', $throws(static fn () => $as($owner)->get(ModuleAdminService::class)->suggestion('zqsh'),
		NotFound::class));
	$check('site: ... for an unknown id', $throws(static fn () => $as($owner)->get(ModuleAdminService::class)->suggestion('zqsz'), NotFound::class));
	$check('site: the review 404 for someone who may not use the Modules page (an Admin, not an Owner)', $throws(
		static fn () => admin_roles_suggested($req('GET', '/admin/roles/suggested/zqsg', ['module' => 'zqsg']), $as($admin)->get(Deps::class)),
		NotFound::class));

	$r = admin_roles_suggested($req('GET', '/admin/roles/suggested/zqsg', ['module' => 'zqsg']), $as($owner)->get(Deps::class));
	$b = $r->body();
	$check('site: the review: each role and Limit by its current name, escaped', $r->status === 200
		&& str_contains($b, 'The site role &quot;Admin&quot; gains See every grade')
		&& str_contains($b, 'The project role &quot;Student &lt;&quot;pupil&quot;&gt;&quot; gains Take quizzes')
		&& str_contains($b, 'The project role &quot;Viewer&quot; gains Take quizzes')
		&& !str_contains($b, 'Student <'), substr(strip_tags($b), 0, 1500));
	$check('site: ... the Limit lines say what people under them may then do',
		str_contains($b, 'The Limit &quot;Full&quot;: people under it may then Edit quizzes')
		&& str_contains($b, 'The Limit &quot;Restricted&quot;: people under it may then Take quizzes'));
	$check('site: ... Lead, which holds its grant, is not listed', !str_contains($b, '&quot;Lead&quot;'));
	// Step 24g: "the project role" (the site's word, and no "a" before it, P14-Q3 A).
	$check('site: ... Q13 A: the Full grant the site adds, as a line of its own',
		str_contains($b, 'The Limit &quot;Full&quot;: people under it may then Take quizzes (Full lets through what the project role gives)')
		&& !str_contains($b, 'may then Edit quizzes, Take quizzes') && !str_contains($b, 'Keep notes (Full'));
	$check('site: ... the skipped line', str_contains($b, 'Skipped: this account no longer has the starting Commenter project role (Keep notes)'));
	$check('site: ... the old Full warning is gone', !str_contains($b, 'still may not use them'));

	preg_match('/name="plan" value="([0-9a-f]{40})"/', $b, $m);
	$hash = $m[1] ?? '';
	$check('site: ... the form carries the plan\'s hash', $hash !== '');

	$before = $held();
	$r      = admin_roles_suggested_add($req('POST', '/admin/roles/suggested/zqsg', ['module' => 'zqsg'], ['plan' => str_repeat('0', 40)]),
		$as($owner)->get(Deps::class));
	$check('site: a confirm with a stale hash draws the review again (409) and adds nothing', $r->status === 409
		&& str_contains($r->body(), 'nothing was added') && $held() === $before, $r->status . ' ' . json_encode($held()));

	$logged = static function () use ($pdo, $accountId): int
		{
		$s = $pdo->prepare("SELECT COUNT(*) FROM activity_log WHERE account_id = :a AND action = 'role.updated' AND details LIKE '%suggested%'");
		$s->execute(['a' => $accountId]);

		return (int) $s->fetchColumn();
		};

	$r = admin_roles_suggested_add($req('POST', '/admin/roles/suggested/zqsg', ['module' => 'zqsg'], ['plan' => $hash]),
		$as($owner)->get(Deps::class));
	$check('site: the confirm adds every grant, the implied Full one too, and goes back to the Modules page', $r->status === 303
		&& $held() === ['admin zqsg.grades.see', 'contributor zqsg.quiz.take', 'full zqsg.quiz.edit', 'full zqsg.quiz.take',
		'lead zqsg.quiz.edit', 'restricted zqsg.quiz.take', 'viewer zqsg.quiz.take'], $r->status . ' ' . json_encode($held()));
	$check('site: ... one role.updated per role that changed (Full once), naming the module', $logged() === 5, (string) $logged());
	$check('site: ... the Modules page no longer offers it', $suggestOf($as($owner)) === 0
		&& !str_contains(modules_index($req('GET', '/admin/modules'), $as($owner)->get(Deps::class))->body(), '/admin/roles/suggested/zqsg'));

	$r = admin_roles_suggested($req('GET', '/admin/roles/suggested/zqsg', ['module' => 'zqsg']), $as($owner)->get(Deps::class));
	$check('site: the review now says there is nothing to add, with no button', str_contains($r->body(), 'Nothing to add')
		&& !str_contains($r->body(), 'Add them</button>'));
	preg_match('/name="plan" value="([0-9a-f]{40})"/', $r->body(), $m);
	$r = admin_roles_suggested_add($req('POST', '/admin/roles/suggested/zqsg', ['module' => 'zqsg'], ['plan' => $m[1] ?? '']),
		$as($owner)->get(Deps::class));
	$check('site: a second confirm adds nothing and logs nothing', $r->status === 303 && $logged() === 5 && count($held()) === 7,
		$r->status . ' ' . $logged());

	$pdo->prepare("DELETE FROM role_permissions WHERE role_id = :r AND permission = 'zqsg.quiz.take'")->execute(['r' => $keys['viewer']]);
	$check('site: a grant removed later is offered again', $suggestOf($as($owner)) === 1, (string) $suggestOf($as($owner)));
	$pdo->prepare("DELETE FROM role_permissions WHERE role_id = :r AND permission = 'zqsg.quiz.take'")->execute(['r' => $keys['full']]);
	$check('site: ... and so is the implied Full grant, with its own line', $suggestOf($as($owner)) === 2
		&& str_contains(admin_roles_suggested($req('GET', '/admin/roles/suggested/zqsg', ['module' => 'zqsg']), $as($owner)->get(Deps::class))->body(),
		'may then Take quizzes (Full lets through what the project role gives)'), (string) $suggestOf($as($owner)));

	// ============================================= access (Q11 A, Q13 A)
	// What the grants are for, asked of the permission engine in a real
	// project: Carl (Contributor, Full), Rita (Contributor, Restricted), Leo
	// (Lead, Full). Viewer's and Full's Take quizzes are still removed here.
	$carl = $addUser('carl@ay.local', 'Carl Contributor', false);
	$rita = $addUser('rita@ay.local', 'Rita Restricted', false);
	$leo  = $addUser('leo@ay.local', 'Leo Lead', false);
	$pdo->prepare('UPDATE users SET limit_id = :l WHERE id = :u')->execute(['l' => $keys['restricted'], 'u' => $rita]);

	$setup   = $as($owner);
	$project = $setup->get(\Bfm\Core\Projects\ProjectService::class)->create(['name' => 'Algebra'], null);
	$ms      = $setup->get(\Bfm\Core\Projects\MembershipService::class);
	$ms->add($project, $carl, $keys['contributor']);
	$ms->add($project, $rita, $keys['contributor']);
	$ms->add($project, $leo, $keys['lead']);

	$may = static fn (int $u): bool => $as($owner)->get(PermissionEngine::class)->allows($u, 'zqsg.quiz.take', $project);
	$check('access: before the confirm, a Contributor under Full may not Take quizzes (the gap Q13 closes)', !$may($carl));
	$check('access: ... a Contributor under Restricted may (Q11 A: Restricted was suggested it)', $may($rita));

	$r = admin_roles_suggested($req('GET', '/admin/roles/suggested/zqsg', ['module' => 'zqsg']), $as($owner)->get(Deps::class));
	preg_match('/name="plan" value="([0-9a-f]{40})"/', $r->body(), $m);
	$r = admin_roles_suggested_add($req('POST', '/admin/roles/suggested/zqsg', ['module' => 'zqsg'], ['plan' => $m[1] ?? '']),
		$as($owner)->get(Deps::class));
	$check('access: the confirm', $r->status === 303 && $suggestOf($as($owner)) === 0, (string) $r->status);
	$check('access: after it, the Contributor under Full may Take quizzes', $may($carl));
	$check('access: ... the Contributor under Restricted still may', $may($rita));
	$check('access: ... a Lead under Full still may not: Full lets through, it does not give', !$may($leo));
	$check('access: ... and not in a project Carl is not in', !$as($owner)->get(PermissionEngine::class)->allows($carl, 'zqsg.quiz.take',
		$setup->get(\Bfm\Core\Projects\ProjectService::class)->create(['name' => 'Geometry'], null)));
	}
catch (\Throwable $e)
	{
	$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}
finally
	{
	$clear($pdo);

	foreach ($accountIds as $id)
		{
		bfm_selftest_purge($pdo, $id);
		$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $id]);
		}

	foreach (['zqsg', 'zqsh'] as $id)
		{
		@unlink($basePath . '/storage/cache/modules/' . $id . '.json');
		$rmTree($basePath . '/storage/cache/sheets/' . $id);
		}

	$rmTree($tmp);
	}

echo 'AY ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
