<?php
declare(strict_types=1);

/**
 * M1 self-test, section MO (M1 Part 6 step 15): off, faults while drawing,
 * and the config switch, against the database, through the real services,
 * in a throwaway account.
 *
 *   switch    ModuleRegistry::loadSwitch (missing, true, false, refused
 *             values naming the key); with 'modules.load' false: nothing
 *             drawn, no point draws, module pages 404, no module permission
 *             registered, the accept closure's list empty, the Modules page
 *             still lists the module and says modules are not loaded
 *   off       switched off for the account: no point draws, the page 404s,
 *             its permission is not registered; on again, all back
 *   faults    ModuleFaults on its own (counted, sheet, one UPDATE per
 *             module, the version condition, the text cap, clear); drawing:
 *             a query failing while a sheet draws is counted and the module
 *             goes on being drawn; a plugin.cbs that stops reading sets the
 *             module Faulty site-wide (written once, after drawing) and no
 *             later request draws it; the Modules page shows the count, the
 *             latest fault and the times, "Check it again" for the Faulty
 *             one, Clear (and who may), Accept refusing the broken file and,
 *             once it is fixed, clearing the count
 *
 * Run by bin/m1-selftest.php in a process of its own (it draws, and the
 * engine allows one drawing host a process). Prints FAIL lines and, last,
 * "MO <passed> <failed>".
 *
 * Module ids: zqo* only. Everything it makes is removed at the end, and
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

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\CredentialStore;
use Bfm\Core\Auth\LoginThrottle;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\Platform;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Error\Logger;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Modules\ModuleAdminService;
use Bfm\Core\Modules\ModuleFaults;
use Bfm\Core\Modules\ModuleFolder;
use Bfm\Core\Modules\ModulePages;
use Bfm\Core\Modules\ModulePoints;
use Bfm\Core\Modules\ModuleRefused;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\PermissionRegistry;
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
	echo '  FAIL  MO ' . $name . ($detail !== '' ? "  ({$detail})" : '') . "\n";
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

$message = static function (callable $fn): string
	{
	try
		{
		$fn();
		}
	catch (\Throwable $e)
		{
		return $e instanceof ModuleRefused ? implode(' | ', $e->faults) : get_class($e) . ': ' . $e->getMessage();
		}

	return '';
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

// =============================================================== switch
$check('switch: no modules block, or no load key, is on', ModuleRegistry::loadSwitch([]) === true
	&& ModuleRegistry::loadSwitch(['modules' => []]) === true);
$check('switch: true and false read as given', ModuleRegistry::loadSwitch(['modules' => ['load' => true]]) === true
	&& ModuleRegistry::loadSwitch(['modules' => ['load' => false]]) === false);

foreach (['the word false' => 'false', 'a 0' => 0, 'a 1' => 1, 'null' => null] as $what => $bad)
	{
	$why = $message(static fn () => ModuleRegistry::loadSwitch(['modules' => ['load' => $bad]]));
	$check('switch: ' . $what . ' is refused, naming the key', str_contains($why, "'modules' => 'load' must be true or false")
		|| ($bad === null && $why === ''), $why);
	}

$check('switch: a modules block that is not a list is refused', str_contains($message(static fn () => ModuleRegistry::loadSwitch(['modules' => false])),
	"'modules' must be a list"));

// ========================================================== the database
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-mo-' . bin2hex(random_bytes(4));
$mods = $tmp . DIRECTORY_SEPARATOR . 'modules';
mkdir($mods, 0775, true);

$cfg = bfm_config();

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
	$pdo->exec("DELETE FROM module_cursors WHERE module_id LIKE 'zqo%'");
	$pdo->exec("DELETE FROM account_modules WHERE module_id LIKE 'zqo%'");
	$pdo->exec("DELETE FROM migrations WHERE module_id LIKE 'zqo%'");
	$pdo->exec("DELETE FROM modules WHERE id LIKE 'zqo%'");
	};

$accountIds = [];

try
	{
	$clear($pdo);

	$check('migration 0017: the four columns are on modules', (int) $pdo->query(
		"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'modules'"
		. " AND COLUMN_NAME IN ('draw_faults', 'draw_fault_text', 'draw_fault_first', 'draw_fault_latest')")->fetchColumn() === 4);

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M1 Off & Faults', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$accountId = $accountIds[] = (int) $pdo->lastInsertId();
	$keys      = bfm_selftest_seed($pdo, $accountId);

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

	$owner = $addUser('owner@mo.local', 'Oona Owner', true, null);
	$mel   = $addUser('mel@mo.local', 'Mel Member', false, $keys['basic']);

	// zqoa: a site page, a permission, and a plugin.cbs whose {data} reads a
	// table that was never made, so drawing it fails at the query (counted).
	// zqob: a plugin.cbs that draws a page, which the plugin rule refuses at
	// reading (a sheet that stopped reading: Faulty site-wide).
	$a = $mods . '/zqoa';
	mkdir($a . '/pages', 0775, true);
	file_put_contents($a . '/module.json', $json([
		'id' => 'zqoa', 'name' => 'Module ZQOA', 'version' => '1.0.0', 'core' => '0.14.0',
		'permissions' => [['name' => 'zqoa.see', 'scope' => 'site', 'label' => 'See ZQOA', 'description' => 'See its page.']],
		'pages'       => [['path' => '', 'sheet' => 'home.cbs', 'kind' => 'site', 'permission' => 'zqoa.see', 'title' => 'ZQOA']],
		]));
	file_put_contents($a . '/install.cbs', "{table note\n    title   text 200\n}\n");
	file_put_contents($a . '/plugin.cbs', "{data notes\n    from   note\n    load   request\n}\n\n"
		. "{on home.blocks}<ul class=\"zqoa\">{each n in notes}<li>{n.title}</li>{/each}</ul>{/on}\n"
		. "{on project.after}<p class=\"zqoa-after\">after</p>{/on}\n");
	file_put_contents($a . '/pages/home.cbs', "{page site}<article class=\"zqoa-page\">ZQOA page</article>{/page}\n");

	$b = $mods . '/zqob';
	mkdir($b, 0775, true);
	file_put_contents($b . '/module.json', $json(['id' => 'zqob', 'name' => 'Module ZQOB', 'version' => '1.0.0', 'core' => '0.14.0']));
	file_put_contents($b . '/plugin.cbs', "{on home.blocks}<p class=\"zqob\">b</p>{/on}\n{page site}<p>not here</p>{/page}\n");

	foreach (['zqoa' => $a, 'zqob' => $b] as $id => $dir)
		{
		$pdo->prepare('INSERT INTO modules (id, version, state, fingerprint, created_at) VALUES (:i, :v, :s, :f, UTC_TIMESTAMP())')
			->execute(['i' => $id, 'v' => '1.0.0', 's' => 'ready', 'f' => ModuleFolder::walk($dir)['fingerprint']]);
		$pdo->prepare('INSERT INTO account_modules (account_id, module_id, on_at, off_at) VALUES (:a, :m, UTC_TIMESTAMP(), NULL)')
			->execute(['a' => $accountId, 'm' => $id]);
		}

	$row = static function (string $id) use ($pdo): array
		{
		// No fingerprint: it is binary, and json_encode() of a row is a check's detail.
		$s = $pdo->prepare('SELECT state, version, faults, draw_faults, draw_fault_text, draw_fault_first, draw_fault_latest'
			. ' FROM modules WHERE id = :i');
		$s->execute(['i' => $id]);

		return (array) $s->fetch(\PDO::FETCH_ASSOC);
		};

	/** One request: a fresh container, the account bound, $user logged in; modules off site-wide when !$load. */
	$as = static function (?int $user, bool $load = true) use ($services, $mods, $accountId): Container
		{
		$c = $services();
		$c->value('modules.dir', $mods);
		$c->value('modules.load', $load);
		$tenant = $c->get(TenantContext::class);
		$tenant->bind($accountId);

		if ($user !== null)
			{
			$sessions = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
			$new      = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm1-off');
			[$rec, $u] = $sessions->find($new->token);
			$c->get(SessionContext::class)->bind($rec, $u);
			}

		return $c;
		};

	$admin = static fn (Container $c): ModuleAdminService => new ModuleAdminService(
		$c->get(ModuleRegistry::class), static fn (): \PDO => $c->get(\PDO::class), $c->get(TenantContext::class),
		$c->get(Permissions::class), $c->get(PermissionEngine::class), $c->get(SessionContext::class), $c->get(LoginThrottle::class),
		$c->get(CredentialStore::class), $c->get(ActivityLog::class), $c->get(Logger::class), $c->get(Platform::class), $basePath,
		bfm_core_version(), static fn (): int => $accountId, null);

	$sitePerms = static fn (Container $c): array => $c->get(PermissionRegistry::class)->names(PermissionRegistry::SITE);
	$drawnIds  = static fn (Container $c): array => array_column($c->get('modules.drawn'), 'id');

	// ================================================== switch, in a site
	$on = $as($owner);
	$check('switch: loaded, both modules are drawn and zqoa\'s permission is registered', $drawnIds($on) === ['zqoa', 'zqob']
		&& in_array('zqoa.see', $sitePerms($on), true), json_encode($drawnIds($on)));
	$check('switch: the real services read config.php (on here)', $boot->get('modules.load') === ModuleRegistry::loadSwitch($cfg));

	$off = $as($owner, false);
	$check('switch: not loaded, nothing is drawn (the accept closure\'s list is empty)', $off->get(ModuleRegistry::class)->drawn() === []
		&& $drawnIds($off) === [] && $off->get(ModuleRegistry::class)->loads() === false);
	$check('switch: ... no point draws, and the engine is not even loaded for it',
		$off->get(ModulePoints::class)->fire('home.blocks') === '' && $off->get(ModulePoints::class)->faults() === []);
	$check('switch: ... the module\'s page answers 404', $throws(static fn () => $off->get(ModulePages::class)->site('zqoa', ''), NotFound::class));
	$check('switch: ... its permission is not registered', !in_array('zqoa.see', $sitePerms($off), true));
	$check('switch: ... the per-account registry the notification jobs use has none either',
		!in_array('zqoa.see', ($off->get('permissions.registryFor'))($accountId)->names(PermissionRegistry::SITE), true)
		&& in_array('zqoa.see', ($on->get('permissions.registryFor'))($accountId)->names(PermissionRegistry::SITE), true));

	$ov = $admin($off)->overview();
	$check('switch: ... the Modules page still opens, lists both and says modules are not loaded', $ov['loads'] === false
		&& array_column($ov['rows'], 'id') === ['zqoa', 'zqob']);
	$html = modules_list_html($off, $ov);
	$check('switch: ... its notice is at the top of the page', str_contains($html, 'Modules are not loaded.')
		&& strpos($html, 'Modules are not loaded.') < strpos($html, 'Module ZQOA'), substr(strip_tags($html), 0, 300));
	$check('switch: ... and nothing was written', $row('zqoa')['state'] === 'ready' && (int) $row('zqoa')['draw_faults'] === 0);
	$check('switch: loaded, the page has no such notice', !str_contains(modules_list_html($on, $admin($on)->overview()), 'Modules are not loaded.'));

	// ================================================================ off
	$pdo->prepare('UPDATE account_modules SET off_at = UTC_TIMESTAMP() WHERE account_id = :a AND module_id = :m')
		->execute(['a' => $accountId, 'm' => 'zqoa']);
	$o = $as($owner);
	$check('off: switched off for the account, it is not drawn', $drawnIds($o) === ['zqob']);
	$check('off: ... its page answers 404 and its permission is not registered', $throws(static fn () => $o->get(ModulePages::class)->site('zqoa', ''),
		NotFound::class) && !in_array('zqoa.see', $sitePerms($o), true));
	$check('off: ... its row and folder are untouched', $row('zqoa')['state'] === 'ready' && is_file($a . '/plugin.cbs'));
	$pdo->prepare('UPDATE account_modules SET off_at = NULL WHERE account_id = :a AND module_id = :m')
		->execute(['a' => $accountId, 'm' => 'zqoa']);
	$check('off: on again, all of it is back', $drawnIds($as($owner)) === ['zqoa', 'zqob'] && in_array('zqoa.see', $sitePerms($as($owner)), true));

	// ============================================ ModuleFaults on its own
	$kept = new ModuleFaults(static fn (): \PDO => $pdo, $boot->get(Logger::class), false);
	$kept->counted('zqoa', '1.0.0', 'first');
	$kept->counted('zqoa', '1.0.0', 'second');
	$check('kept: gathered, not yet written', ($kept->pending()['zqoa']['count'] ?? 0) === 2 && ($kept->pending()['zqoa']['latest'] ?? '') === 'second'
		&& (int) $row('zqoa')['draw_faults'] === 0);
	$kept->flush();
	$r = $row('zqoa');
	$check('kept: one write: the count, the latest text, both times', (int) $r['draw_faults'] === 2 && $r['draw_fault_text'] === 'second'
		&& $r['draw_fault_first'] !== null && $r['draw_fault_latest'] !== null && $r['state'] === 'ready' && $kept->pending() === [], json_encode($r));

	$pdo->exec("UPDATE modules SET draw_fault_first = '2026-01-02 03:04:05' WHERE id = 'zqoa'");
	$kept->counted('zqoa', '1.0.0', 'third');
	$kept->flush();
	$r = $row('zqoa');
	$check('kept: a later write adds to the count and keeps the first time', (int) $r['draw_faults'] === 3 && $r['draw_fault_text'] === 'third'
		&& str_starts_with((string) $r['draw_fault_first'], '2026-01-02 03:04') && $r['draw_fault_latest'] !== $r['draw_fault_first']);

	$kept->counted('zqoa', '0.9.0', 'from older files');
	$kept->flush();
	$check('kept: a fault from another version of the files leaves the row alone', (int) $row('zqoa')['draw_faults'] === 3);

	$kept->counted('zqoa', '1.0.0', str_repeat('x', 5000) . "\x07");
	$kept->flush();
	$text = (string) $row('zqoa')['draw_fault_text'];
	$check('kept: the text is capped and control characters dropped', mb_strlen($text, 'UTF-8') === ModuleFaults::MAX_TEXT
		&& str_ends_with($text, '…') && !str_contains($text, "\x07"));

	$check('kept: clear sets all four back to none', ModuleFaults::clear($pdo, 'zqoa') === true && (int) $row('zqoa')['draw_faults'] === 0
		&& $row('zqoa')['draw_fault_text'] === null && $row('zqoa')['draw_fault_first'] === null && $row('zqoa')['draw_fault_latest'] === null);
	$check('kept: clear with nothing to clear says so', ModuleFaults::clear($pdo, 'zqoa') === false);

	$kept->counted('zqoa', '1.0.0', 'a counted one');
	$kept->sheet('zqoa', '1.0.0', 'zqoa/plugin.cbs: line 1: it stopped reading.');
	$kept->sheet('zqoa', '1.0.0', 'zqoa/pages/home.cbs: a second one.');
	$kept->flush();
	$r = $row('zqoa');
	$check('kept: a sheet fault sets Faulty with the first sheet\'s reason, and counts every fault', $r['state'] === 'faulty'
		&& str_starts_with((string) $r['faults'], ModuleFaults::DRAWN . 'zqoa/plugin.cbs: line 1')
		&& (int) $r['draw_faults'] === 3 && $r['draw_fault_text'] === 'zqoa/pages/home.cbs: a second one.', json_encode($r));

	$kept->sheet('zqoa', '1.0.0', 'zqoa/other.cbs: later.');
	$kept->flush();
	$check('kept: a row already Faulty keeps its reason; the count still rises', str_contains((string) $row('zqoa')['faults'], 'line 1')
		&& (int) $row('zqoa')['draw_faults'] === 4);

	$pdo->exec("UPDATE modules SET state = 'ready', faults = NULL WHERE id = 'zqoa'");
	ModuleFaults::clear($pdo, 'zqoa');

	// ========================================================= drawing
	// One request: one engine host for the process (as in MP).
	$D   = $as($owner);
	$pts = $D->get(ModulePoints::class);
	$out = $pts->fire('home.blocks');
	$pending = $D->get(ModuleFaults::class)->pending();

	$check('drawing: zqob\'s plugin.cbs stops reading: it adds nothing; the fault names the file', !str_contains($out, 'class="zqob"')
		&& str_contains(implode(' | ', $pts->faults()), 'zqob/plugin.cbs'), implode(' | ', $pts->faults()));
	$check('drawing: ... kept as a sheet fault of zqob', isset($pending['zqob']) && $pending['zqob']['sheet'] !== null
		&& str_contains((string) $pending['zqob']['sheet'], 'zqob/plugin.cbs') && $pending['zqob']['version'] === '1.0.0', json_encode($pending));
	$check('drawing: zqoa\'s query fails: counted, not a sheet fault', ($pending['zqoa']['count'] ?? 0) >= 1 && isset($pending['zqoa'])
		&& array_key_exists('sheet', $pending['zqoa']) && $pending['zqoa']['sheet'] === null,
		json_encode($pending));
	$check('drawing: nothing is written while the page is drawn', (int) $row('zqoa')['draw_faults'] === 0 && $row('zqob')['state'] === 'ready');

	$out2 = $pts->fire('project.after', ['project' => ['id' => 1, 'name' => 'P', 'kind' => null, 'archived' => 0]]);
	$check('drawing: zqoa goes on drawing what does not fail', str_contains($out2, 'class="zqoa-after"'), $out2);
	$page = $D->get(ModulePages::class)->site('zqoa', '');
	$check('drawing: ... and its page', str_contains((string) $page['html'], 'ZQOA page'), json_encode($page['html']));

	$wired = $D->get(ModuleFaults::class)->pending()['zqoa']['count'] ?? 0;
	$pts->fire('project.after', ['project' => ['id' => 1, 'name' => 'P']]);
	$check('drawing: a template\'s wrong records are the site\'s fault, not counted on any module',
		($D->get(ModuleFaults::class)->pending()['zqoa']['count'] ?? 0) === $wired
		&& str_contains(implode(' | ', $pts->faults()), '@plugins(\'project.after\')'));

	$D->get(ModuleFaults::class)->flush();
	$ra = $row('zqoa');
	$rb = $row('zqob');
	$check('drawing: written once after drawing: zqoa counted, still ready', $ra['state'] === 'ready' && (int) $ra['draw_faults'] >= 1
		&& (string) $ra['draw_fault_text'] !== '' && $ra['draw_fault_first'] !== null, json_encode($ra));
	$check('drawing: ... zqob Faulty for the whole site, the reason saying so', $rb['state'] === 'faulty'
		&& str_starts_with((string) $rb['faults'], ModuleFaults::DRAWN) && str_contains((string) $rb['faults'], 'zqob/plugin.cbs')
		&& str_contains((string) $rb['faults'], 'checked again here') && (int) $rb['draw_faults'] === 1, json_encode($rb));
	$check('drawing: the next request does not draw zqob, and says why', $drawnIds($as($owner)) === ['zqoa']
		&& str_contains(implode(' | ', $as($owner)->get(ModuleRegistry::class)->faults()), 'zqob'));

	// ================================================== the Modules page
	$P   = $as($owner);
	$svc = $admin($P);
	$ov  = $svc->overview();
	$by  = array_column($ov['rows'], null, 'id');

	$check('page: zqoa\'s line carries the count, the latest fault and the times', ($by['zqoa']['drawn']['count'] ?? 0) === (int) $ra['draw_faults']
		&& ($by['zqoa']['drawn']['text'] ?? '') === (string) $ra['draw_fault_text']
		&& str_ends_with((string) ($by['zqoa']['drawn']['latest'] ?? ''), ' UTC') && $by['zqoa']['state'] === 'ready', json_encode($by['zqoa'] ?? null));
	$check('page: zqob is Faulty with the reason, offering "Check it again"', $by['zqob']['state'] === 'faulty'
		&& $by['zqob']['action'] === 'Check it again' && str_contains(implode(' ', $by['zqob']['faults']), 'zqob/plugin.cbs'));
	$html = modules_list_html($P, $ov);
	$check('page: the count, the latest fault and Clear are on the page', str_contains($html, 'while drawing pages')
		&& str_contains($html, '/admin/modules/clear/zqoa') && str_contains($html, '>Check it again</a>'), substr(strip_tags($html), 0, 600));

	$check('page: Clear is the Owners\' only: anyone else gets 404', $throws(static fn () => $admin($as($mel))->clearFaults('zqoa'), NotFound::class));
	$check('page: Clear for a module the site has no row for is 404', $throws(static fn () => $svc->clearFaults('zqoz'), NotFound::class));
	$cleared = $svc->clearFaults('zqoa');
	$first   = $admin($as($owner))->overview()['rows'][0];
	$check('page: Clear sets zqoa back to none, and its line shows none', $cleared === true && (int) $row('zqoa')['draw_faults'] === 0
		&& $row('zqoa')['draw_fault_text'] === null && $first['id'] === 'zqoa' && array_key_exists('drawn', $first) && $first['drawn'] === null);
	$check('page: Clear again changes nothing', $svc->clearFaults('zqoa') === false);

	$why = $message(static fn () => $admin($as($owner))->accept('zqob', 'Right-pass-77x', '192.0.2.10'));
	$check('page: "Check it again" with the file still broken is refused, and zqob stays Faulty', $why !== '' && $row('zqob')['state'] === 'faulty',
		$why);

	file_put_contents($b . '/plugin.cbs', "{on home.blocks}<p class=\"zqob\">b fixed</p>{/on}\n");
	$done = $admin($as($owner))->accept('zqob', 'Right-pass-77x', '192.0.2.10');
	$rb   = $row('zqob');
	$check('page: fixed, "Check it again" makes it ready and clears its count', ($done['id'] ?? '') === 'zqob' && $rb['state'] === 'ready'
		&& $rb['faults'] === null && (int) $rb['draw_faults'] === 0 && $rb['draw_fault_text'] === null && $rb['draw_fault_first'] === null,
		json_encode($rb));
	$check('page: ... and the next request draws it again', $drawnIds($as($owner)) === ['zqoa', 'zqob']);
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

	foreach (['zqoa', 'zqob'] as $id)
		{
		$rmTree($basePath . '/storage/cache/sheets/' . $id);
		@unlink($basePath . '/storage/cache/modules/' . $id . '.json');
		$rmTree($basePath . '/public/modules/' . $id);
		}

	$rmTree($tmp);
	}

/**
 * The Modules page's HTML through its own template.
 *
 * @param array<string,mixed> $overview
 */
function modules_list_html(Container $c, array $overview): string
	{
	return $c->get(\Bfm\Core\Template\Engine::class)->render('admin/modules', [
		'tab'    => 'modules',
		'notice' => null,
		'errors' => [],
		'core'   => $overview['core'],
		'loads'  => $overview['loads'],
		'rows'   => $overview['rows'],
		'unseen' => $overview['unseen'],
		'maxZip' => 20,
		]);
	}

echo 'MO ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
