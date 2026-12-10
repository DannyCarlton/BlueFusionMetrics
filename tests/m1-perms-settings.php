<?php
declare(strict_types=1);

/**
 * M1 self-test, section MS (M1 Part 6 step 13): module permissions and
 * module settings, against the database, through the real services and
 * page functions, in throwaway accounts.
 *
 *   permissions  added for modules drawn for the account and for no other;
 *                the registry with no account bound is core's alone; the
 *                per-account registry the notification jobs use; Owners
 *                and site roles; a module switched off stops its grants
 *                and keeps them (Q4 A), saving a role while it is off
 *                keeps them (correction 1), switching it on brings them
 *                back; the role editor names them as a switched-off
 *                module's, heads module groups by the module's name
 *   settings     the tab's sections; saving all four types; values read
 *                back by the next request; nothing changed saves nothing;
 *                one bad value saves nothing and names each; names of
 *                other or switched-off modules ignored; settings.manage
 *                (403); a hand-edited row reads the default; a switched-off
 *                module keeps its values; the page functions and the tab
 *
 * Run by bin/m1-selftest.php in a process of its own (as MA), so nothing
 * it builds meets the engine host the other sections register. Prints FAIL
 * lines and, last, "MS <passed> <failed>".
 *
 * Module ids: zqp* only. Everything it makes is removed at the end, and
 * anything a crashed run left is removed first.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';
require_once $basePath . '/tests/throwaway-accounts.php';
require_once $basePath . '/core/pages/admin.php';
require_once $basePath . '/core/pages/settings-modules.php';

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\Request;
use Bfm\Core\Modules\ModuleFolder;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Modules\ModuleSettingsService;
use Bfm\Core\Permissions\PermissionRegistry;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\RoleService;
use Bfm\Core\Settings\SettingsRefused;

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
	echo '  FAIL  MS ' . $name . ($detail !== '' ? "  ({$detail})" : '') . "\n";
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

$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-ms-' . bin2hex(random_bytes(4));
$mods = $tmp . DIRECTORY_SEPARATOR . 'modules';
mkdir($mods, 0775, true);

$cfg    = bfm_config();
$appUrl = (string) ($cfg['app']['url'] ?? '');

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
	$pdo->exec("DELETE FROM module_cursors WHERE module_id LIKE 'zqp%'");
	$pdo->exec("DELETE FROM account_modules WHERE module_id LIKE 'zqp%'");
	$pdo->exec("DELETE FROM modules WHERE id LIKE 'zqp%'");
	$pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'zqp%'");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqp%'");
	};

$module = static function (string $id, array $extra) use ($mods, $json): void
	{
	mkdir($mods . '/' . $id, 0775, true);
	file_put_contents($mods . '/' . $id . '/module.json', $json($extra + ['id' => $id, 'name' => 'Module ' . strtoupper($id),
		'version' => '1.0.0', 'core' => '0.14.0']));
	file_put_contents($mods . '/' . $id . '/plugin.cbs', '');
	};

$accountIds = [];

try
	{
	$clear($pdo);

	$newAccount = static function (string $name) use ($pdo, &$accountIds): int
		{
		$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
			->execute(['n' => $name, 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);

		return $accountIds[] = (int) $pdo->lastInsertId();
		};

	$accountId = $newAccount('m1-perms');
	$otherId   = $newAccount('m1-perms-other');
	$keys      = bfm_selftest_seed($pdo, $accountId);
	bfm_selftest_seed($pdo, $otherId);

	$addUser = static function (string $login, string $name, bool $owner, ?int $siteRole) use ($pdo, $accountId, $keys): int
		{
		$pdo->prepare(
			'INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())'
		)->execute(['a' => $accountId, 'l' => $login, 'd' => $name, 'h' => PasswordHasher::hash('Right-pass-77x'),
			'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if ($siteRole !== null)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $accountId, 'u' => $id, 'r' => $siteRole]);
			}

		return $id;
		};

	$owner  = $addUser('owner@ms.local', 'Olive Owner', true, null);
	$member = $addUser('member@ms.local', 'Mel Member', false, $keys['member']);

	// zqpa: permissions (one grouped) and a setting of each type. zqpb: one
	// permission, no settings. zqpc: ready, switched OFF for the account.
	$module('zqpa', [
		'settings'    => [
			['name' => 'zqpa_pass', 'type' => 'int', 'label' => 'Pass mark', 'help' => 'The lowest passing score.',
				'min' => 0, 'max' => 100, 'default' => 80],
			['name' => 'zqpa_hints', 'type' => 'bool', 'label' => 'Show hints', 'default' => true],
			['name' => 'zqpa_order', 'type' => 'choice', 'label' => 'Order', 'choices' => ['as written', 'shuffled'],
				'default' => 'as written'],
			['name' => 'zqpa_motto', 'type' => 'text', 'label' => 'Motto', 'max' => 300, 'default' => ''],
			],
		'permissions' => [
			['name' => 'zqpa.thing.edit', 'scope' => 'project', 'label' => 'Edit things', 'description' => 'Change the things.'],
			['name' => 'zqpa.report.see', 'scope' => 'site', 'group' => 'Reports', 'label' => 'See reports',
				'description' => 'See every report.'],
			],
		]);
	$module('zqpb', ['permissions' => [['name' => 'zqpb.x.do', 'scope' => 'site', 'label' => 'Do X', 'description' => 'X.']]]);
	$module('zqpc', [
		'settings'    => [['name' => 'zqpc_y', 'type' => 'int', 'label' => 'Y', 'min' => 0, 'max' => 9, 'default' => 1]],
		'permissions' => [['name' => 'zqpc.z.do', 'scope' => 'site', 'label' => 'Do Z', 'description' => 'Z.']],
		]);

	foreach (['zqpa', 'zqpb', 'zqpc'] as $id)
		{
		$pdo->prepare('INSERT INTO modules (id, version, state, fingerprint, created_at) VALUES (:i, :v, :s, :f, UTC_TIMESTAMP())')
			->execute(['i' => $id, 'v' => '1.0.0', 's' => 'ready', 'f' => ModuleFolder::walk($mods . '/' . $id)['fingerprint']]);
		$pdo->prepare('INSERT INTO account_modules (account_id, module_id, on_at, off_at) VALUES (:a, :m, UTC_TIMESTAMP(), :o)')
			->execute(['a' => $accountId, 'm' => $id, 'o' => $id === 'zqpc' ? gmdate('Y-m-d H:i:s') : null]);
		}

	$switch = static function (string $id, bool $on) use ($pdo, $accountId): void
		{
		$pdo->prepare('UPDATE account_modules SET off_at = ' . ($on ? 'NULL' : 'UTC_TIMESTAMP()') . ' WHERE account_id = :a AND module_id = :m')
			->execute(['a' => $accountId, 'm' => $id]);
		};

	/** One request: a fresh container, the account bound, $user logged in. */
	$as = static function (?int $user, ?int $account = null) use ($services, $mods, $accountId): Container
		{
		$c = $services();
		$c->value('modules.dir', $mods);
		$tenant = $c->get(TenantContext::class);
		$tenant->bind($account ?? $accountId);

		if ($user !== null)
			{
			$sessions = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
			$new      = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm1-perms');
			[$rec, $u] = $sessions->find($new->token);
			$c->get(SessionContext::class)->bind($rec, $u);
			}

		return $c;
		};

	$req = static function (string $method, string $path, array $route = [], array $query = [], array $post = []) use ($appUrl): Request
		{
		return (new Request($method, $path, $query, $post, ['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '192.0.2.10',
			'HTTP_USER_AGENT' => 'm1-perms'], [], $appUrl))->withRouteParams($route);
		};

	$logged = static function () use ($pdo, $accountId): int
		{
		$s = $pdo->prepare("SELECT COUNT(*) FROM activity_log WHERE account_id = :a AND action = 'setting.changed'");
		$s->execute(['a' => $accountId]);

		return (int) $s->fetchColumn();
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

	// =========================================================== permissions
	$reg = $as($owner)->get(PermissionRegistry::class);
	$check('the registry holds the permissions of the modules on, in their scopes', $reg->scopeOf('zqpa.thing.edit') === 'project'
		&& $reg->scopeOf('zqpa.report.see') === 'site' && $reg->scopeOf('zqpb.x.do') === 'site');
	$check('... and none of a module switched off for the account', !$reg->has('zqpc.z.do'));
	$check('... grouped as each module\'s own, headed by its name', $reg->groupTitle('module:zqpa:Reports') === 'Module ZQPA: Reports'
		&& $reg->groupTitle('module:zqpa') === 'Module ZQPA' && $reg->groupTitle('module:zqpb') === 'Module ZQPB');

	$bare = $services();
	$bare->value('modules.dir', $mods);
	$check('with no account bound the registry is core\'s alone', !$bare->get(PermissionRegistry::class)->has('zqpa.report.see')
		&& $bare->get(PermissionRegistry::class)->has('settings.manage'));

	$for = $as(null)->get('permissions.registryFor');
	$check('the per-account registry (notification jobs): this account\'s modules', $for($accountId)->has('zqpa.report.see')
		&& !$for($accountId)->has('zqpc.z.do'));
	$check('... and another account, with no module on, gets none of them (no lending)', !$for($otherId)->has('zqpa.report.see')
		&& $for($otherId)->has('settings.manage'));
	$check('... made once per account per request', $for($accountId) === $for($accountId));

	$check('an Owner holds a module\'s site permission (Owners hold every site permission)',
		$as($owner)->get(Permissions::class)->can('zqpa.report.see'));
	$check('a Member does not, until a role gives it', !$as($member)->get(Permissions::class)->can('zqpa.report.see'));

	$roles  = $as($owner)->get(RoleService::class);
	$roleId = $roles->createRole('site', 'Report readers', null, ['zqpa.report.see']);
	$roles->giveSiteRole($member, $roleId);
	$check('... a site role ticked with it gives it', $as($member)->get(Permissions::class)->can('zqpa.report.see'));
	$check('a role cannot be given a switched-off module\'s permission (not offered, so refused)',
		$throws(static fn () => $as($owner)->get(RoleService::class)->createRole('site', 'Z', null, ['zqpc.z.do']),
			\Bfm\Core\Permissions\RoleRefused::class));

	$catalog = $as($owner)->get(RoleService::class)->catalog('site');
	$check('the role editor offers a module\'s site permissions under its own group', array_column($catalog['module:zqpa:Reports'] ?? [], 'name')
		=== ['zqpa.report.see'] && array_column($catalog['module:zqpb'] ?? [], 'name') === ['zqpb.x.do'] && !isset($catalog['module:zqpc']));

	$switch('zqpa', false);
	$check('switched off: the role\'s grant no longer allows it', !$as($member)->get(Permissions::class)->can('zqpa.report.see'));
	$held = static function () use ($pdo, $accountId, $roleId): array
		{
		$s = $pdo->prepare('SELECT permission FROM role_permissions WHERE account_id = :a AND role_id = :r ORDER BY permission');
		$s->execute(['a' => $accountId, 'r' => $roleId]);

		return $s->fetchAll(\PDO::FETCH_COLUMN);
		};
	$check('... and the grant is kept (Q4 A)', $held() === ['zqpa.report.see']);

	$rsOff  = $as($owner)->get(RoleService::class);
	$result = $rsOff->updateRole($roleId, 'Report readers 2', null, ['projects.create']);
	$check('saving the role while the module is off keeps its grant (correction 1) and adds the ticked one',
		$held() === ['projects.create', 'zqpa.report.see'] && $result['removed'] === [], json_encode([$held(), $result]));
	$check('the role editor names it as a switched-off module\'s', $rsOff->offModule('zqpa.report.see')
		=== ['label' => 'See reports', 'module' => 'Module ZQPA'] && $rsOff->offModule('zqzz.gone.x') === null
		&& $rsOff->offModule('projects.create') === null);

	$DO   = $as($owner)->get(Deps::class);
	$vals = admin_role_values($DO, $DO->roles()->roles()[$roleId]);
	$check('... the edit form lists it as "Label (Module)", apart from grants nothing provides', $vals['offGrants'] === ['See reports (Module ZQPA)']
		&& $vals['orphans'] === [] && $vals['permissions'] === ['projects.create'], json_encode($vals));
	$page = admin_role_edit($req('GET', '/admin/roles/' . $roleId, ['id' => (string) $roleId]), $DO);
	$check('... and the edit page says so', $page->status === 200 && str_contains($page->body(), 'permissions of modules switched off')
		&& str_contains($page->body(), 'See reports (Module ZQPA)'));
	$list = admin_roles($req('GET', '/admin/roles'), $as($owner)->get(Deps::class));
	$check('... and the roles list counts it apart', str_contains($list->body(), '1 from modules switched off')
		&& !str_contains($list->body(), 'no longer provided'));

	$switch('zqpa', true);
	$check('switched on again: the grant allows it again', $as($member)->get(Permissions::class)->can('zqpa.report.see'));
	$new = admin_role_new($req('GET', '/admin/roles/new', [], ['scope' => 'site']), $as($owner)->get(Deps::class));
	$check('the new-role form heads the module\'s groups by its name', $new->status === 200
		&& str_contains($new->body(), 'Module ZQPA: Reports') && str_contains($new->body(), 'value="zqpa.report.see"'));

	// ============================================================ settings
	$svc = $as($owner)->get(ModuleSettingsService::class);
	$sec = $svc->sections();
	$check('the tab lists each module on that has settings (not one without, not one switched off)',
		array_column($sec, 'id') === ['zqpa'] && ($sec[0]['name'] ?? '') === 'Module ZQPA', json_encode(array_column($sec, 'id')));
	$check('... each setting with its rule and the value in use (the defaults so far)',
		array_column($sec[0]['settings'] ?? [], 'value', 'name') === ['zqpa_pass' => 80, 'zqpa_hints' => 1, 'zqpa_order' => 'as written',
			'zqpa_motto' => ''] && ($sec[0]['settings'][0]['max'] ?? null) === 100);
	$check('any(): yes', $svc->any());

	$before = $logged();
	$changed = $svc->save(['zqpa_pass' => ' 90 ', 'zqpa_hints' => '0', 'zqpa_order' => 'shuffled', 'zqpa_motto' => " Hi\r\nthere ",
		'zqzz_made_up' => '1', 'zqpc_y' => '5']);
	$check('saving: the four changed, names of other and switched-off modules ignored', $changed === ['zqpa_pass', 'zqpa_hints',
		'zqpa_order', 'zqpa_motto'], json_encode($changed));
	$rows = $pdo->prepare("SELECT setting_key, setting_value FROM settings WHERE account_id = :a AND setting_key LIKE 'zqp%' ORDER BY setting_key");
	$rows->execute(['a' => $accountId]);
	$check('... stored under their own names, as the check reads them', $rows->fetchAll(\PDO::FETCH_KEY_PAIR) === ['zqpa_hints' => '0',
		'zqpa_motto' => "Hi\nthere", 'zqpa_order' => 'shuffled', 'zqpa_pass' => '90']);
	$check('... one log row each, with the module', $logged() === $before + 4);
	$last = $pdo->prepare("SELECT details FROM activity_log WHERE account_id = :a AND action = 'setting.changed' ORDER BY id DESC LIMIT 1");
	$last->execute(['a' => $accountId]);
	$check('... the log row says the setting, the module, before and after', json_decode((string) $last->fetchColumn(), true)
		=== ['setting' => 'zqpa_motto', 'module' => 'zqpa', 'from' => '', 'to' => "Hi\nthere"]);

	$drawn = $as($member)->get(ModuleRegistry::class)->drawn();
	$check('the next request draws the stored values (as a sheet reads them)', (array_column($drawn, 'settings', 'id')['zqpa'] ?? null)
		=== ['zqpa_pass' => 90, 'zqpa_hints' => 0, 'zqpa_order' => 'shuffled', 'zqpa_motto' => "Hi\nthere"]);

	$before = $logged();
	$check('saving the same values changes nothing and logs nothing', $as($owner)->get(ModuleSettingsService::class)->save([
		'zqpa_pass' => '90', 'zqpa_hints' => '0']) === [] && $logged() === $before);

	$refused = null;

	try
		{
		$as($owner)->get(ModuleSettingsService::class)->save(['zqpa_pass' => '101', 'zqpa_order' => 'backwards', 'zqpa_hints' => '1']);
		}
	catch (SettingsRefused $e)
		{
		$refused = $e;
		}

	$check('values that break their rules refuse the lot, naming each', $refused !== null
		&& $refused->fields === ['zqpa_pass' => 'Pass mark: a whole number from 0 to 100.', 'zqpa_order' => 'Order: one of the choices listed.']
		&& $refused->getMessage() === '2 values need fixing. Nothing was saved.', json_encode($refused?->fields));
	$check('... and nothing is saved (hints stays off)', (array_column($as($owner)->get(ModuleRegistry::class)->drawn(), 'settings', 'id')['zqpa']['zqpa_hints'] ?? null) === 0);

	$check('without settings.manage: 403 on reading and on saving', $throws(static fn () => $as($member)->get(ModuleSettingsService::class)->sections(), Forbidden::class)
		&& $throws(static fn () => $as($member)->get(ModuleSettingsService::class)->save(['zqpa_pass' => '1']), Forbidden::class));

	$pdo->prepare("UPDATE settings SET setting_value = 'lots' WHERE account_id = :a AND setting_key = 'zqpa_pass'")->execute(['a' => $accountId]);
	$check('a hand-edited row that breaks the rule reads the default', (array_column($as($owner)->get(ModuleRegistry::class)->drawn(), 'settings', 'id')['zqpa']['zqpa_pass'] ?? null) === 80);
	$pdo->prepare("UPDATE settings SET setting_value = '90' WHERE account_id = :a AND setting_key = 'zqpa_pass'")->execute(['a' => $accountId]);

	$switch('zqpa', false);
	$check('switched off: not listed, and any() is no', $as($owner)->get(ModuleSettingsService::class)->sections() === []
		&& !$as($owner)->get(ModuleSettingsService::class)->any());
	$kept = $pdo->prepare("SELECT COUNT(*) FROM settings WHERE account_id = :a AND setting_key LIKE 'zqpa\\_%'");
	$kept->execute(['a' => $accountId]);
	$check('... its values are kept', (int) $kept->fetchColumn() === 4);
	$general = admin_settings($req('GET', '/admin/settings'), $as($owner)->get(Deps::class));
	$check('... and the tab is not shown', $general->status === 200 && !str_contains($general->body(), '/admin/settings/modules'));
	$switch('zqpa', true);
	$check('switched on again: its values are back', (array_column($as($owner)->get(ModuleRegistry::class)->drawn(), 'settings', 'id')['zqpa']['zqpa_pass'] ?? null) === 90);

	// ---------------------------------------------------------- the page
	$general = admin_settings($req('GET', '/admin/settings'), $as($owner)->get(Deps::class));
	$check('the tab is shown to people with settings.manage', str_contains($general->body(), '/admin/settings/modules"')
		&& preg_match('~>(?:<svg class="bi"[^>]*><use[^>]*></use></svg>)?Module settings</a>~', $general->body()) === 1);

	$page = settings_modules($req('GET', '/admin/settings/modules'), $as($owner)->get(Deps::class));
	$body = $page->body();
	$check('the page: one box per setting, by kind, with the values in use', $page->status === 200
		&& str_contains($body, '<legend class="form-label">Module ZQPA</legend>') && str_contains($body, 'name="settings[zqpa_pass]" value="90"')
		&& str_contains($body, '<option value="shuffled" selected>') && str_contains($body, '<textarea class="form-control" id="ms-zqpa-motto"')
		&& str_contains($body, "Hi\nthere</textarea>") && preg_match('~aria-current=page>(?:<svg class="bi"[^>]*><use[^>]*></use></svg>)?Module settings~', $body) === 1);
	$check('... with each box\'s help and rule', str_contains($body, 'The lowest passing score. 0 to 100. Starts as 80.')
		&& str_contains($body, 'On to start.') && str_contains($body, 'Starts as &quot;as written&quot;.')
		&& str_contains($body, 'At most 300 characters. Empty to start.'));

	$bad = settings_modules_save($req('POST', '/admin/settings/modules', [], [], ['settings' => ['zqpa_pass' => '-1',
		'zqpa_motto' => '<b>x</b>']]), $as($owner)->get(Deps::class));
	$check('a refused save: 422, the reason by the box, what was typed kept and escaped', $bad->status === 422
		&& str_contains($bad->body(), 'Pass mark: a whole number from 0 to 100.') && str_contains($bad->body(), 'value="-1"')
		&& str_contains($bad->body(), '&lt;b&gt;x&lt;/b&gt;</textarea>'));

	$ok = settings_modules_save($req('POST', '/admin/settings/modules', [], [], ['settings' => ['zqpa_pass' => '75',
		'zqpa_hints' => ['1']]]), $as($owner)->get(Deps::class));
	$check('a good save: 303 to the tab with "saved"; an array posted under a name is ignored', $ok->status === 303
		&& str_ends_with((string) $ok->header('Location'), '/admin/settings/modules?done=saved')
		&& (array_column($as($owner)->get(ModuleRegistry::class)->drawn(), 'settings', 'id')['zqpa'] ?? null)
			=== ['zqpa_pass' => 75, 'zqpa_hints' => 0, 'zqpa_order' => 'shuffled', 'zqpa_motto' => "Hi\nthere"]);
	$check('... and the page says so', str_contains(settings_modules($req('GET', '/admin/settings/modules', [], ['done' => 'saved']),
		$as($owner)->get(Deps::class))->body(), 'Saved. Pages use the new values from now on.'));
	$check('a Member gets 403 from the page', $throws(static fn () => settings_modules($req('GET', '/admin/settings/modules'),
		$as($member)->get(Deps::class)), Forbidden::class));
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
		$pdo->prepare('DELETE FROM activity_log WHERE account_id = :a')->execute(['a' => $id]);
		$pdo->prepare('DELETE FROM settings WHERE account_id = :a')->execute(['a' => $id]);
		bfm_selftest_purge($pdo, $id);
		$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $id]);
		}

	$rmTree($tmp);
	}

echo "MS {$pass} {$fail}\n";
exit($fail === 0 ? 0 : 1);
