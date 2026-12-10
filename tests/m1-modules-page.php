<?php
declare(strict_types=1);

/**
 * M1 self-test, section MA (M1 Part 5 step 12): the Modules page's work,
 * through ModuleAdminService against the database, as an Owner of a
 * throwaway account the service is told is the site's first.
 *
 * Run by bin/m1-selftest.php in a process of its own, because checking a
 * module registers the engine's host for checking, and the engine allows one
 * host a process (ModulePoints' rule; section PD registers the drawing host).
 * It prints FAIL lines and, last, "MA <passed> <failed>".
 *
 * Module ids used: zqm* only. Everything it makes is removed at the end,
 * and anything a crashed run left is removed first: rows, recorded steps,
 * m_zqm* tables, the throwaway account, the temporary folders (modules/,
 * uploads, public/modules/ all live under a temporary base folder).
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
use Bfm\Core\Modules\ModuleCheck;
use Bfm\Core\Modules\ModuleFolder;
use Bfm\Core\Modules\ModuleRefused;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Modules\ModuleTables;
use Bfm\Core\Modules\ModuleZip;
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
	echo '  FAIL  MA ' . $name . ($detail !== '' ? "  ({$detail})" : '') . "\n";
	};

/** The faults a call is refused with ([] when it is not refused); a non-refusal throw is its class and message. */
$refusal = static function (callable $fn): array
	{
	try
		{
		$fn();
		}
	catch (ModuleRefused $e)
		{
		return $e->faults;
		}
	catch (\Throwable $e)
		{
		return ['THROWN ' . get_class($e) . ': ' . $e->getMessage()];
		}

	return [];
	};

$has = static function (array $faults, string $words): bool
	{
	foreach ($faults as $f)
		{
		if (str_contains($f, $words))
			{
			return true;
			}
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

$put = static function (string $root, array $files): void
	{
	foreach ($files as $path => $text)
		{
		$full = $root . '/' . $path;

		if (!is_dir(dirname($full)))
			{
			mkdir(dirname($full), 0775, true);
			}

		file_put_contents($full, $text);
		}
	};

/** A stored (unpacked) ZIP of path => contents, UTF-8 names. */
$zipBytes = static function (array $files): string
	{
	$local   = '';
	$central = '';
	$n       = 0;

	foreach ($files as $name => $data)
		{
		$name = (string) $name;
		$crc  = crc32($data);
		$len  = strlen($data);
		$at   = strlen($local);

		$local   .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, 0, 0x21, $crc, $len, $len, strlen($name), 0) . $name . $data;
		$central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, 0, 0x21, $crc, $len, $len, strlen($name), 0, 0, 0, 0, 0, $at)
			. $name;
		$n++;
		}

	return $local . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, strlen($central), strlen($local), 0);
	};

$json = static fn (array $d): string => json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

$tmp   = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-ma-' . bin2hex(random_bytes(4));
$base  = $tmp . DIRECTORY_SEPARATOR . 'base';
$mods  = $tmp . DIRECTORY_SEPARATOR . 'modules';
$zips  = $tmp . DIRECTORY_SEPARATOR . 'zips';

foreach ([$base . '/storage', $mods, $zips] as $d)
	{
	mkdir($d, 0775, true);
	}

/** A zip file on disk, of the module folder $files under $top. */
$zipFile = static function (string $top, array $files, string $name) use ($zipBytes, $zips): string
	{
	$entries = [];

	foreach ($files as $path => $text)
		{
		$entries[$top === '' ? $path : $top . '/' . $path] = $text;
		}

	$file = $zips . DIRECTORY_SEPARATOR . $name . '.zip';
	file_put_contents($file, $zipBytes($entries));

	return $file;
	};

$services = static function () use ($basePath): Container
	{
	$c = new Container();
	((require $basePath . '/core/services.php')(bfm_config()))($c);

	return $c;
	};

$boot = $services();
$pdo  = $boot->get(\PDO::class);

$clear = static function (\PDO $pdo): void
	{
	$pdo->exec("DELETE FROM module_cursors WHERE module_id LIKE 'zqm%'");
	$pdo->exec("DELETE FROM account_modules WHERE module_id LIKE 'zqm%'");
	$pdo->exec("DELETE FROM modules WHERE id LIKE 'zqm%'");
	$pdo->exec("DELETE FROM migrations WHERE module_id LIKE 'zqm%'");

	// Part 10b step 20a: a module table's link tables point at it, so the
	// order of the drops would matter; the keys are off while they go.
	$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqm%'")
		->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
	};

// The settings every test module declares, known to the engine from the
// start: one checking host a process, sealed at the first sheet read.
ModuleCheck::startEngine(['zqma_greeting', 'zqmd_size']);

$accountId = null;

try
	{
	$clear($pdo);

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'm1-modules', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$accountId = (int) $pdo->lastInsertId();
	$keys      = bfm_selftest_seed($pdo, $accountId);

	$addUser = static function (string $login, string $name, bool $owner) use ($pdo, $accountId, $keys): int
		{
		$pdo->prepare(
			'INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())'
		)->execute(['a' => $accountId, 'l' => $login, 'd' => $name, 'h' => PasswordHasher::hash('Right-pass-77x'),
			'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);

		return (int) $pdo->lastInsertId();
		};

	$owner  = $addUser('owner@ma.local', 'Olive Owner', true);
	$member = $addUser('member@ma.local', 'Mel Member', false);

	/** One request: a fresh container, the account bound, $user logged in (null: a visitor). */
	$request = static function (?int $user, ?int $first = null) use ($services, $mods, $accountId, $base, $pdo): ModuleAdminService
		{
		$c = $services();
		$c->value('modules.dir', $mods);
		$tenant = $c->get(TenantContext::class);
		$tenant->bind($accountId);

		if ($user !== null)
			{
			$sessions = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
			$new      = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm1-modules');
			[$rec, $u] = $sessions->find($new->token);
			$c->get(SessionContext::class)->bind($rec, $u);
			}

		return new ModuleAdminService(
			$c->get(ModuleRegistry::class),
			static fn (): \PDO => $c->get(\PDO::class),
			$tenant,
			$c->get(Permissions::class),
			$c->get(PermissionEngine::class),
			$c->get(SessionContext::class),
			$c->get(LoginThrottle::class),
			$c->get(CredentialStore::class),
			$c->get(ActivityLog::class),
			new Logger(sys_get_temp_dir()),
			$c->get(Platform::class),
			$base,
			'0.14.0',
			static fn (): int => $first ?? $accountId,
			);
		};

	/** A template rendered through the real Engine, as $user, as the page functions hand it its data. */
	$render = static function (string $template, array $data, int $user) use ($services, $mods, $accountId): string
		{
		$c = $services();
		$c->value('modules.dir', $mods);
		$tenant = $c->get(TenantContext::class);
		$tenant->bind($accountId);
		$sessions = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
		$new      = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm1-modules');
		[$rec, $u] = $sessions->find($new->token);
		$c->get(SessionContext::class)->bind($rec, $u);

		return $c->get(\Bfm\Core\Template\Engine::class)->render($template, $data);
		};

	$row = static function (string $id) use ($pdo): ?array
		{
		$s = $pdo->prepare('SELECT * FROM modules WHERE id = :i');
		$s->execute(['i' => $id]);
		$r = $s->fetch(\PDO::FETCH_ASSOC);

		return $r === false ? null : $r;
		};

	$columns = static function (string $table) use ($pdo): array
		{
		$s = $pdo->prepare('SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :t'
			. ' ORDER BY ordinal_position');
		$s->execute(['t' => $table]);

		return array_map('strtolower', $s->fetchAll(\PDO::FETCH_COLUMN));
		};

	$logged = static function (string $action) use ($pdo, $accountId): int
		{
		$s = $pdo->prepare('SELECT COUNT(*) FROM activity_log WHERE account_id = :a AND action = :x');
		$s->execute(['a' => $accountId, 'x' => $action]);

		return (int) $s->fetchColumn();
		};

	$incomingCount = static fn (): int => count(array_filter(@scandir($base . '/storage/modules-incoming') ?: [],
		static fn (string $n): bool => preg_match('/\A[0-9a-f]{32}\z/', $n) === 1));

	// ------------------------------------------------------------ who
	$check('an Owner of the first account may use the page', $request($owner)->mayUse());
	$check('a Member may not', !$request($member)->mayUse());
	$check('a visitor may not', !$request(null)->mayUse());
	$check('an Owner of an account that is not the first may not', !$request($owner, $accountId + 100000)->mayUse());

	$nf = static function (callable $fn): bool
		{
		try
			{
			$fn();
			}
		catch (NotFound)
			{
			return true;
			}
		catch (\Throwable)
			{
			return false;
			}

		return false;
		};

	$check('a Member gets 404 from the list, an upload, a switch and a review', $nf(static fn () => $request($member)->overview())
		&& $nf(static fn () => $request($member)->upload(__FILE__, 'x.zip')) && $nf(static fn () => $request($member)->switchOn('zqma'))
		&& $nf(static fn () => $request($member)->review(str_repeat('a', 32))));

	// ------------------------------------------------------- the zip
	$good = [
		'module.json' => $json(['id' => 'zqma', 'name' => 'Module A', 'version' => '1.0.0', 'core' => '0.14.0',
			'settings' => [['name' => 'zqma_greeting', 'type' => 'text', 'label' => 'Greeting', 'max' => 20, 'default' => 'Hi']],
			// Part 6 step 13: the review lists a module's permissions.
			'permissions' => [['name' => 'zqma.note.edit', 'scope' => 'project', 'label' => 'Edit notes',
				'description' => 'Change the project\'s notes.']]]),
		'install.cbs' => "{table note\n    title   text 100\n    proj    project\n}\n",
		'plugin.cbs'  => "{data notes\n    from   note\n    order  title\n    load   request\n}\n\n{on home.blocks}\n<p>{\$setting.zqma_greeting}</p><ul>{each n in notes}<li>{n.title}</li>{/each}</ul>\n{/on}\n",
		'assets/style.css'  => ".zqma { background: url(img/a.png); }\n",
		'assets/img/a.png'  => "\x89PNG\r\n\x1a\n",
		];

	$zipFaults = static function (string $top, array $files) use ($zipFile, $tmp): array
		{
		$into = $tmp . '/unpack-' . bin2hex(random_bytes(3));
		mkdir($into);

		try
			{
			ModuleZip::unpack($zipFile($top, $files, 'z' . bin2hex(random_bytes(3))), $into);
			}
		catch (ModuleRefused $e)
			{
			return [$e->faults, (scandir($into) ?: []) === ['.', '..']];
			}

		return [[], false];
		};

	[$f, $empty] = $zipFaults('', ['zqma/module.json' => '{}', 'zqmz/module.json' => '{}']);
	$check('a zip with two top folders is refused, nothing written', $has($f, 'more than one top folder') && $empty, implode(' | ', $f));

	[$f, $empty] = $zipFaults('', ['zqma/../evil/module.json' => '{}']);
	$check('a `..` path is refused, nothing written', $has($f, '`..` part') && $empty, implode(' | ', $f));

	[$f] = $zipFaults('zqma', $good + ['run.php' => '<?php echo 1;']);
	$check('a .php file is refused', $has($f, 'run.php: at the top of the folder'), implode(' | ', $f));

	[$f] = $zipFaults('zqma', $good + ['assets/x.svg' => '<svg/>']);
	$check('an SVG is refused, saying why', $has($f, 'SVG can carry script'), implode(' | ', $f));

	[$f] = $zipFaults('Zqma', $good);
	$check('a top folder that is not a module id is refused', $has($f, 'It must be the module\'s id'), implode(' | ', $f));

	[$f] = $zipFaults('zqma', ['plugin.cbs' => '']);
	$check('a zip with no module.json is refused', $has($f, 'no module.json'), implode(' | ', $f));

	[$f] = $zipFaults('', ['loose.txt' => 'x']);
	$check('a file outside any folder is refused', $has($f, 'outside the module\'s folder'), implode(' | ', $f));

	$notZip = $zips . '/not.zip';
	file_put_contents($notZip, str_repeat('not a zip ', 10));
	$check('a file that is not a zip is refused by the upload, and no upload is kept',
		$has($refusal(static fn () => $request($owner)->upload($notZip, 'not.zip')), 'not a zip the site can read') && $incomingCount() === 0);

	// --------------------------------------------------- upload, review
	$svc   = $request($owner);
	$token = $svc->upload($zipFile('zqma', $good, 'a100'), 'zqma-1.0.0.zip');
	$check('a good zip gives a token and nothing in modules/', preg_match('/\A[0-9a-f]{32}\z/', $token) === 1
		&& !is_dir($mods . '/zqma') && $row('zqma') === null);

	$rev = $request($owner)->review($token);
	$c1  = $rev['check'];
	$check('the review has no fault and needs nothing', $c1['faults'] === [] && $c1['needs'] === [] && $rev['update'] === null,
		implode(' | ', array_merge($c1['faults'], $c1['needs'])));
	$check('the review lists the table m_zqma_note as new, with its columns', ($c1['review']['tables'][0]['name'] ?? '') === 'm_zqma_note'
		&& ($c1['review']['tables'][0]['new'] ?? false) === true && ($c1['review']['tables'][0]['columns'] ?? []) === ['title (text 100)', 'proj (project)'],
		json_encode($c1['review']['tables'] ?? null));
	$check('the review lists the point, the setting and the files', ($c1['review']['points'] ?? []) === ['home.blocks']
		&& ($c1['review']['settings'][0]['name'] ?? '') === 'zqma_greeting' && ($c1['review']['files'] ?? 0) === 5, json_encode($c1['review']));
	$check('the review lists the permission, where it applies, and what it allows (Part 6 step 13)',
		($c1['review']['permissions'] ?? null) === [['name' => 'zqma.note.edit', 'label' => 'Edit notes', 'scope' => 'In a project',
			'description' => 'Change the project\'s notes.', 'suggested' => []]], json_encode($c1['review']['permissions'] ?? null));
	$check('one step is pending: the table', $c1['pending'] === ['note'], implode(',', $c1['pending']));

	// ------------------------------------------------------- confirm
	$f = $refusal(static fn () => $request($owner)->confirm($token, 'Wrong-pass-1', '192.0.2.9'));
	$check('a wrong password is refused and nothing changes', $has($f, 'password is wrong') && !is_dir($mods . '/zqma')
		&& $row('zqma') === null && $columns('m_zqma_note') === [], implode(' | ', $f));

	$done = $request($owner)->confirm($token, 'Right-pass-77x', '192.0.2.9');
	$r    = $row('zqma');
	$check('confirm adds it: ready at 1.0.0, the folder in modules/', $done['update'] === null && $done['ran'] === ['note']
		&& ($r['state'] ?? '') === 'ready' && ($r['version'] ?? '') === '1.0.0' && is_file($mods . '/zqma/module.json'), json_encode($done));
	$check('... with the folder\'s fingerprint, and uploaded_at and tables_at set', is_string($r['fingerprint'] ?? null)
		&& hash_equals($r['fingerprint'], (string) ModuleFolder::walk($mods . '/zqma')['fingerprint']) && $r['uploaded_at'] !== null
		&& $r['tables_at'] !== null);
	$check('the table is built by the site: id, account, columns, the bin\'s two (Part 10), who added it (Part 10b), times',
		$columns('m_zqma_note') === ['id', 'account_id', 'title', 'proj', 'deleted_at', 'deleted_by_id', 'added_by_id', 'created_at',
			'updated_at'], implode(',', $columns('m_zqma_note')));

	$fk = $pdo->query("SELECT referenced_table_name, delete_rule FROM information_schema.referential_constraints WHERE constraint_schema"
		. " = DATABASE() AND table_name = 'm_zqma_note' ORDER BY referenced_table_name")->fetchAll(\PDO::FETCH_NUM);
	$check('foreign keys: accounts, projects with ON DELETE CASCADE, who binned it and who added it (users, SET NULL)',
		$fk === [['accounts', 'RESTRICT'], ['projects', 'CASCADE'], ['users', 'SET NULL'], ['users', 'SET NULL']]
		|| $fk === [['accounts', 'NO ACTION'], ['projects', 'CASCADE'], ['users', 'SET NULL'], ['users', 'SET NULL']], json_encode($fk));

	$steps = $pdo->query("SELECT migration FROM migrations WHERE module_id = 'zqma'")->fetchAll(\PDO::FETCH_COLUMN);
	sort($steps, SORT_STRING);
	$check('the step is recorded under the module with its mark, and the site\'s bin and added steps with it (Parts 10, 10b)',
		count($steps) === 3 && preg_match('/\Anote\+added@[0-9a-f]{12}\z/', $steps[0]) === 1
		&& preg_match('/\Anote\+bin@[0-9a-f]{12}\z/', $steps[1]) === 1 && preg_match('/\Anote@[0-9a-f]{12}\z/', $steps[2]) === 1,
		implode(',', $steps));
	$check('the upload is gone; the assets are copied to public/modules/zqma/', $incomingCount() === 0
		&& is_file($base . '/public/modules/zqma/style.css') && is_file($base . '/public/modules/zqma/img/a.png'));
	$check('module.added is logged', $logged('module.added') === 1);

	$list = $request($owner)->overview()['rows'];
	$check('the list shows it Ready and off, with Switch on', ($list[0]['id'] ?? '') === 'zqma' && $list[0]['state'] === 'ready'
		&& $list[0]['on'] === false && $list[0]['switch'] === true, json_encode($list));

	try
		{
		$html = $render('admin/modules', ['tab' => 'modules', 'notice' => 'Switched on.', 'errors' => ['Refused <here>.'],
			'core' => '0.14.0', 'rows' => $list, 'maxZip' => 20], $owner);
		$check('the Modules page renders: the module, Switch on, the upload form, the error escaped',
			str_contains($html, 'Module A') && str_contains($html, '/admin/modules/on/zqma') && str_contains($html, 'name="module" type="file"')
			&& str_contains($html, 'Refused &lt;here&gt;.') && !str_contains($html, 'Refused <here>'));
		// The tab itself shows by mayUse() (checked above), which here asks
		// about the site's real first account, not this throwaway one.
		}
	catch (\Throwable $e)
		{
		$check('the Modules page renders', false, get_class($e) . ': ' . $e->getMessage());
		}

	// ------------------------------------------------------- on / off
	$check('Switch on', $request($owner)->switchOn('zqma') === true && $logged('module.switched_on') === 1);
	$check('... again changes nothing', $request($owner)->switchOn('zqma') === false);

	$c2 = $services();
	$c2->value('modules.dir', $mods);
	$c2->get(TenantContext::class)->bind($accountId);
	$check('the registry now draws it for the account', array_column($c2->get(ModuleRegistry::class)->drawn(), 'id') === ['zqma'],
		implode(' | ', $c2->get(ModuleRegistry::class)->faults()));

	// ------------------------------------------------------- updates
	$tok = $request($owner)->upload($zipFile('zqma', $good, 'a100b'), 'same.zip');
	$f   = $request($owner)->review($tok)['check']['faults'];
	$check('the same version again is refused at review', $has($f, 'must be newer'), implode(' | ', $f));
	$check('... and at confirm', $has($refusal(static fn () => $request($owner)->confirm($tok, 'Right-pass-77x', null)), 'must be newer'));
	$request($owner)->discard($tok);
	$check('Discard deletes the upload', $incomingCount() === 0);

	$v110 = ['module.json' => str_replace('"1.0.0"', '"1.1.0"', $good['module.json']),
		'install.cbs' => $good['install.cbs'] . "\n{table note version 2\n    add done flag\n}\n"] + $good;
	$tok  = $request($owner)->upload($zipFile('zqma', $v110, 'a110'), 'a110.zip');
	$rv   = $request($owner)->review($tok);
	$check('an update lists only the new step, and the column it adds', $rv['update'] === '1.0.0' && $rv['check']['pending'] === ['note.2']
		&& ($rv['check']['review']['tables'][0]['adds'] ?? []) === ['done'], json_encode([$rv['check']['pending'], $rv['check']['faults']]));
	try
		{
		$html = $render('admin/module-review', ['tab' => 'modules', 'token' => $tok, 'id' => 'zqma', 'update' => $rv['update'],
			'fileName' => 'a<110>.zip', 'faults' => [], 'needs' => [], 'r' => $rv['check']['review'], 'pending' => $rv['check']['pending'],
			'ok' => true, 'errors' => [], 'passwordWrong' => false], $owner);
		$check('the review page renders: update wording, the column gained, the password form, the file name escaped',
			str_contains($html, 'Update the module') && str_contains($html, 'Gains done') && str_contains($html, 'name="current_password"')
			&& str_contains($html, 'Edit notes') && str_contains($html, 'zqma.note.edit')
			&& str_contains($html, 'a&lt;110&gt;.zip') && str_contains($html, '/admin/modules/review/' . $tok . '/discard'));
		$bare = $render('admin/module-review', ['tab' => 'modules', 'token' => $tok, 'id' => 'zqma', 'update' => null, 'fileName' => '',
			'faults' => ['module.json: bad.'], 'needs' => [], 'r' => [], 'pending' => [], 'ok' => false, 'errors' => [],
			'passwordWrong' => false], $owner);
		$check('... and with faults and no module.json: the faults, no password form', str_contains($bare, 'module.json: bad.')
			&& !str_contains($bare, 'current_password'));
		}
	catch (\Throwable $e)
		{
		$check('the review page renders', false, get_class($e) . ': ' . $e->getMessage());
		}

	$done = $request($owner)->confirm($tok, 'Right-pass-77x', null);
	$check('confirm updates it: the column added, version 1.1.0, the previous folder gone',
		$done['update'] === '1.0.0' && in_array('done', $columns('m_zqma_note'), true) && ($row('zqma')['version'] ?? '') === '1.1.0'
		&& !is_dir($mods . '/.zqma-previous') && $logged('module.updated') === 1, json_encode($done));
	$check('it stays on, and is drawn at its new version', array_column($request($owner)->overview()['rows'], 'on') === [true]);

	$v120 = ['module.json' => str_replace('"1.0.0"', '"1.2.0"', $good['module.json']),
		'install.cbs' => "{table note\n    title   text 100\n    proj    project\n    extra   count\n}\n{table note version 2\n    add done flag\n}\n"] + $good;
	$tok  = $request($owner)->upload($zipFile('zqma', $v120, 'a120'), 'a120.zip');
	$f    = $request($owner)->review($tok)['check']['faults'];
	$check('an update that changes a table already made is refused', $has($f, 'changes the table `note`'), implode(' | ', $f));
	$request($owner)->discard($tok);

	$v130 = ['module.json' => str_replace('"1.0.0"', '"1.3.0"', $good['module.json']), 'install.cbs' => "{table other\n    n count\n}\n",
		'plugin.cbs' => ''] + $good;
	$tok  = $request($owner)->upload($zipFile('zqma', $v130, 'a130'), 'a130.zip');
	$f    = $request($owner)->review($tok)['check']['faults'];
	$check('an update that leaves out a table already made is refused', $has($f, 'no longer has the table `note`'), implode(' | ', $f));
	$request($owner)->discard($tok);

	// A table step that fails: m_zqma_extra already there.
	$pdo->exec('CREATE TABLE `m_zqma_extra` (`id` INT NOT NULL PRIMARY KEY)');
	$v140 = ['module.json' => str_replace('"1.0.0"', '"1.4.0"', $good['module.json']),
		'install.cbs' => $v110['install.cbs'] . "\n{table extra\n    n count\n}\n"] + $good;
	$tok  = $request($owner)->upload($zipFile('zqma', $v140, 'a140'), 'a140.zip');
	$f    = $refusal(static fn () => $request($owner)->confirm($tok, 'Right-pass-77x', null));
	$r    = $row('zqma');
	$check('a failed table step: refused, naming the step', $has($f, 'Making the table `extra` failed'), implode(' | ', $f));
	$check('... the old files still in modules/, the upload kept, the row Faulty at the old version',
		str_contains((string) file_get_contents($mods . '/zqma/module.json'), '1.1.0') && $incomingCount() === 1
		&& ($r['state'] ?? '') === 'faulty' && ($r['version'] ?? '') === '1.1.0' && str_contains((string) $r['faults'], 'extra'));
	$pdo->exec('DROP TABLE `m_zqma_extra`');
	$done = $request($owner)->confirm($tok, 'Right-pass-77x', null);
	$check('... confirmed again once the cause is gone: ready at 1.4.0', ($row('zqma')['state'] ?? '') === 'ready'
		&& ($row('zqma')['version'] ?? '') === '1.4.0' && $done['ran'] === ['extra'] && $incomingCount() === 0, json_encode($done));

	// --------------------------------------------------- what is refused
	$bad = [
		'module.json' => $json(['id' => 'zqmb', 'name' => 'Module B', 'version' => '1.0.0', 'core' => '0.14.0']),
		'install.cbs' => "{table note\n    account_id  count\n    position    count\n}\n{table keyed\n    k  count\n    key k\n}\n",
		'plugin.cbs'  => "{page site}\n<p>x</p>\n{/page}\n{on home.blocks}\n<p>{\$setting.zqma_greeting}</p>\n{/on}\n",
		'data/x.tsv'  => "1\n",
		];
	$tok = $request($owner)->upload($zipFile('zqmb', $bad, 'b'), 'b.zip');
	$f   = $request($owner)->review($tok)['check']['faults'];
	$check('a column the site adds itself is refused', $has($f, 'declares `account_id`, a column the site adds'), implode(' | ', $f));
	$check('a key is refused', $has($f, 'declares a key'), implode(' | ', $f));
	$check('a page in plugin.cbs is refused', $has($f, 'draws no page'), implode(' | ', $f));
	$check('another module\'s setting is refused', $has($f, 'names $setting.zqma_greeting'), implode(' | ', $f));
	// actions.cbs is read since Part 9 step 18a; its checks are section AK (tests/m1-actions.php).
	$check('... and confirm refuses it', $refusal(static fn () => $request($owner)->confirm($tok, 'Right-pass-77x', null)) !== []
		&& $row('zqmb') === null && !is_dir($mods . '/zqmb'));
	$request($owner)->discard($tok);

	// Part 17 step 27f (engine 1.6.0, P15-Q14 A): a {data} may read the site's `id` and `created_at`
	// (SheetHostBfm::SITE_COLUMNS), and still no other column the site adds.
	$siteCols = static function (string $data, string $install = "{table note\n    title  text 100\n}\n") use ($request, $owner, $zipFile, $json): array
		{
		$files = ['module.json' => $json(['id' => 'zqmk', 'name' => 'K', 'version' => '1.0.0', 'core' => '0.14.0']), 'install.cbs' => $install,
			'plugin.cbs' => "{data notes\n    from   note\n" . $data . "    load   request\n}\n\n{on home.blocks}\n<ul>{each n in notes}<li>{n.id}"
			. " {n.title}</li>{/each}</ul>\n{/on}\n"];
		$tok = $request($owner)->upload($zipFile('zqmk', $files, 'k' . bin2hex(random_bytes(3))), 'k.zip');
		$f   = $request($owner)->review($tok)['check']['faults'];
		$request($owner)->discard($tok);

		return $f;
		};

	$f = $siteCols("    order  id\n    index  id\n");
	$check('site columns: a {data} ordered and keyed by `id` is accepted (Part 17, engine 1.6.0)', $f === [], implode(' | ', $f));
	$f = $siteCols("    order  created_at\n");
	$check('site columns: ... and one ordered by `created_at`', $f === [], implode(' | ', $f));

	foreach (['updated_at', 'account_id', 'person_id', 'deleted_at', 'added_by_id', 'self_reported'] as $column)
		{
		$f = $siteCols('    order  ' . $column . "\n");
		$check('site columns: a {data} ordered by `' . $column . '` is still refused', $has($f, '`' . $column . '` is not a column of `note`'),
			implode(' | ', $f));
		}

	$f = $siteCols("    order  id\n", "{table note\n    id     count\n    title  text 100\n}\n");
	$check('site columns: install.cbs declaring `id` is refused', $has($f, '`id`') && $f !== [], implode(' | ', $f));
	$check('site columns: ... none of those reached the site', $row('zqmk') === null && !is_dir($mods . '/zqmk'));

	$load = ['module.json' => $json(['id' => 'zqmb', 'name' => 'B', 'version' => '1.0.0', 'core' => '0.14.0']),
		'install.cbs' => "{table note\n    position  count\n}\n{load \"data/x.tsv\" into note\n    columns position\n}\n",
		'data/x.tsv'  => "1\n"];
	$tok = $request($owner)->upload($zipFile('zqmb', $load, 'b1'), 'b1.zip');
	$f   = $request($owner)->review($tok)['check']['faults'];
	$check('{load} is refused', $has($f, '{load} is not allowed yet'), implode(' | ', $f));
	$request($owner)->discard($tok);

	$res = ['module.json' => $json(['id' => 'zqmb', 'name' => 'B', 'version' => '1.0.0', 'core' => '0.14.0']),
		'install.cbs' => "{table note\n    status  count\n}\n"];
	$tok = $request($owner)->upload($zipFile('zqmb', $res, 'b2'), 'b2.zip');
	$f   = $request($owner)->review($tok)['check']['faults'];
	$check('a column name MySQL reserves is refused before anything runs', $has($f, 'reserved word'), implode(' | ', $f));
	$request($owner)->discard($tok);

	// Part 6b step 15d: what the bytes may hold (host guide rules 6 and 8).
	$bytes = ['module.json' => $json(['id' => 'zqmb', 'name' => 'B', 'version' => '1.0.0', 'core' => '0.14.0']),
		'plugin.cbs'   => "{* a\0 *}\n",
		'assets/a.png' => "\x89PNG\r\n\x1a\n<?php __HALT_COMPILER(); ?>",
		'assets/a.css' => "p{}\xC3\x28\n",
		'data/a.tsv'   => "ok\n"];
	$tok = $request($owner)->upload($zipFile('zqmb', $bytes, 'b3'), 'b3.zip');
	$f   = $request($owner)->review($tok)['check']['faults'];
	$check('an upload whose .png holds __HALT_COMPILER is refused at review, naming the file (Part 6b)',
		$has($f, 'zqmb/assets/a.png holds __HALT_COMPILER'), implode(' | ', $f));
	$check('... and a .cbs with a NUL byte and a .css that is not UTF-8, each named with its byte',
		$has($f, 'zqmb/plugin.cbs: a .cbs file must be UTF-8 text with no NUL byte, and byte 5')
		&& $has($f, 'zqmb/assets/a.css: a .css file must be UTF-8 text, and byte 4'), implode(' | ', $f));
	$check('... the clean .tsv is not named', !$has($f, 'data/a.tsv'), implode(' | ', $f));
	$check('... and confirm refuses it: no row, nothing in modules/', $has($refusal(static fn () => $request($owner)->confirm($tok,
		'Right-pass-77x', null)), '__HALT_COMPILER') && $row('zqmb') === null && !is_dir($mods . '/zqmb'));
	$request($owner)->discard($tok);

	$put($mods . '/zqmf', ['module.json' => $json(['id' => 'zqmf', 'name' => 'F', 'version' => '1.0.0', 'core' => '0.14.0']),
		'assets/b.jpg' => "\xFF\xD8__halt_compiler"]);
	$line = array_values(array_filter($request($owner)->overview()['rows'], static fn (array $m): bool => $m['id'] === 'zqmf'))[0] ?? [];
	$check('an FTP-copied folder holding it is held to the same rule: accepting it is refused, naming the file',
		$has($refusal(static fn () => $request($owner)->accept('zqmf', 'Right-pass-77x', null)), 'zqmf/assets/b.jpg holds __HALT_COMPILER')
		&& ($row('zqmf')['state'] ?? 'none') !== 'ready', json_encode($line));
	$rmTree($mods . '/zqmf');

	$files = ['assets/a.png' => 1, 'assets/fonts/f.woff2' => 1, 'assets/css/s.css' => 1];
	$css   = static fn (string $text): array => ModuleCheck::cssFaults('zqmb', 'assets/css/s.css', $text, $files);
	$check('CSS: a file in assets/, relative, passes', $css('.a{background:url(../a.png)} @font-face{src:url("../fonts/f.woff2")}') === [],
		implode(' | ', $css('.a{background:url(../a.png)}')));
	$check('CSS: @import is refused', $has($css('@import "x.css";'), '@import'));
	$check('CSS: another site is refused', $has($css('.a{background:url(https://evil.example/x.png)}'), 'must name a file'));
	$check('CSS: climbing out of assets/ is refused', $has($css('.a{background:url(../../install.cbs)}'), 'does not name a file'));
	$check('CSS: an escaped url( is read as url(', $has($css('.a{background:\\75rl(https://evil.example/x)}'), 'must name a file'));
	$check('CSS: a url() in a comment does not count; a missing file does', $css('/* url(http://x) */') === []
		&& $has($css('.a{background:url(../b.png)}'), 'does not name a file'));
	$check('CSS: a stylesheet that is not UTF-8 is refused, not read as empty (Part 6b)',
		$has($css("/* \xFF */ .a{background:url(https://evil.example/x.png)}"), 'not UTF-8 text, so it could not be checked'));
	$check('CSS: expression(), image-set() and javascript: are refused', $has($css('.a{width:expression(1)}'), 'expression()')
		&& $has($css('.a{background:image-set("https://x/a.png" 1x)}'), 'image-set()') && $has($css('.a{b:url(javascript:x)}'), 'javascript:'));

	// --------------------------------------------- needs, and On / Off
	$needsA = static fn (string $id, string $version): array => [
		'module.json' => $json(['id' => $id, 'name' => 'Needs A', 'version' => '1.0.0', 'core' => '0.14.0', 'needs' => ['zqma' => $version]]),
		];
	$tok = $request($owner)->upload($zipFile('zqmc', $needsA('zqmc', '9.0.0'), 'c'), 'c.zip');
	$rv  = $request($owner)->review($tok);
	$check('a module that needs a newer zqma: no fault, but it waits', $rv['check']['faults'] === [] && $has($rv['check']['needs'], '9.0.0')
		&& $has($refusal(static fn () => $request($owner)->confirm($tok, 'Right-pass-77x', null)), '9.0.0'));
	$request($owner)->discard($tok);

	// A folder copied by FTP: shown, not drawn, until accepted.
	$put($mods . '/zqme', $needsA('zqme', '1.0.0'));
	$line = array_values(array_filter($request($owner)->overview()['rows'], static fn (array $m): bool => $m['id'] === 'zqme'))[0] ?? [];
	$check('an FTP-copied folder is listed, not yet accepted, with no row written', ($line['state'] ?? '') === 'new'
		&& ($line['action'] ?? '') === 'Accept it' && $row('zqme') === null, json_encode($line));
	$check('... accepting it needs the password', $has($refusal(static fn () => $request($owner)->accept('zqme', '', null)), 'current password'));

	try
		{
		$html = $render('admin/module-accept', ['tab' => 'modules', 'm' => $line, 'errors' => [], 'passwordWrong' => false], $owner);
		$check('the accept page renders: its button and the password form', str_contains($html, '>Accept it</button>')
			&& str_contains($html, '/admin/modules/accept/zqme') && str_contains($html, 'name="current_password"'));
		}
	catch (\Throwable $e)
		{
		$check('the accept page renders', false, get_class($e) . ': ' . $e->getMessage());
		}
	$done = $request($owner)->accept('zqme', 'Right-pass-77x', null);
	$check('... accepted: ready, and uploaded_at stays empty (the site did not write the folder)', ($row('zqme')['state'] ?? '') === 'ready'
		&& $row('zqme')['uploaded_at'] === null && $logged('module.accepted') === 1, json_encode($done));

	$request($owner)->switchOff('zqma');
	$check('switching zqme on while zqma is off is refused, naming zqma', $has($refusal(static fn () => $request($owner)->switchOn('zqme')), 'needs `zqma`'));
	$request($owner)->switchOn('zqma');
	$request($owner)->switchOn('zqme');
	$check('switching zqma off while zqme is on is refused, naming zqme', $has($refusal(static fn () => $request($owner)->switchOff('zqma')), '`zqme` needs `zqma`'));
	$check('zqme off, then zqma off', $request($owner)->switchOff('zqme') === true && $request($owner)->switchOff('zqma') === true
		&& $logged('module.switched_off') >= 3);

	// Files changed by FTP after acceptance.
	touch($mods . '/zqme/module.json', time() + 120);
	clearstatcache();
	$line = array_values(array_filter($request($owner)->overview()['rows'], static fn (array $m): bool => $m['id'] === 'zqme'))[0] ?? [];
	$check('files changed since acceptance: listed as changed, with Accept the changed files', ($line['state'] ?? '') === 'changed'
		&& ($line['action'] ?? '') === 'Accept the changed files', json_encode($line));
	$check('... and it cannot be switched on until accepted again', $has($refusal(static fn () => $request($owner)->switchOn('zqme')), 'not ready'));

	// A module whose folder is gone (a bundle stopped part way, E2 decision 3 A): the line says how to get it back (E2 Part 8b).
	rename($mods . '/zqme', $mods . '-zqme-aside');
	clearstatcache();
	$line = array_values(array_filter($request($owner)->overview()['rows'], static fn (array $m): bool => $m['id'] === 'zqme'))[0] ?? [];
	rename($mods . '-zqme-aside', $mods . '/zqme');
	clearstatcache();
	$check('folder gone: Its folder is not there, no link, and the way back (copy it back, then accept; not the same version again)',
		($line['state'] ?? '') === 'missing' && ($line['action'] ?? null) === null && $has($line['faults'] ?? [], 'copy its folder back')
		&& $has($line['faults'] ?? [], 'Accept the changed files') && $has($line['faults'] ?? [], 'same version again is refused'), json_encode($line));
	$back = array_values(array_filter($request($owner)->overview()['rows'], static fn (array $m): bool => $m['id'] === 'zqme'))[0] ?? [];
	$check('... the folder back: changed, with Accept the changed files', ($back['state'] ?? '') === 'changed' && ($back['action'] ?? '') === 'Accept the changed files', json_encode($back));

	// ------------------------------------------------- one at a time
	$other = $services()->get(\PDO::class);
	$other->query("SELECT GET_LOCK(CONCAT(IFNULL(DATABASE(), ''), '.bfm_modules'), 5)");
	$check('a change while another holds the lock is refused', $has($refusal(static fn () => $request($owner)->switchOn('zqma')), 'Another change'));
	$other->query("SELECT RELEASE_LOCK(CONCAT(IFNULL(DATABASE(), ''), '.bfm_modules'))");

	// ------------------------- Part 10 step 19a: a table made before the bin
	$request($owner)->switchOn('zqma');
	$hash = static fn (string $c): string => substr(hash('sha256', 'm_zqma_note.' . $c), 0, 20);
	$pdo->exec("DELETE FROM migrations WHERE module_id = 'zqma' AND migration LIKE 'note+bin@%'");
	$pdo->exec('ALTER TABLE `m_zqma_note` DROP FOREIGN KEY `fk_' . $hash('deleted_by_id') . '`');
	$pdo->exec('ALTER TABLE `m_zqma_note` DROP INDEX `ix_' . $hash('deleted_at') . '`, DROP COLUMN `deleted_at`, DROP COLUMN `deleted_by_id`');

	$line = array_values(array_filter($request($owner)->overview()['rows'], static fn (array $m): bool => $m['id'] === 'zqma'))[0] ?? [];
	$check('a module whose table was made before the bin columns: Needs updating, with Update its tables, naming the table',
		($line['state'] ?? '') === 'changed' && ($line['words'] ?? '') === 'Needs updating' && ($line['action'] ?? '') === 'Update its tables'
		&& $has($line['faults'] ?? [], 'Its tables (note) were made before'), json_encode($line));

	$c3 = $services();
	$c3->value('modules.dir', $mods);
	$c3->get(TenantContext::class)->bind($accountId);
	$check('... the registry draws nothing of it until then, and says why', array_column($c3->get(ModuleRegistry::class)->drawn(), 'id') === []
		&& $has($c3->get(ModuleRegistry::class)->faults(), 'its tables (note) were made before'), implode(' | ', $c3->get(ModuleRegistry::class)->faults()));

	$rv = $request($owner)->accept('zqma', 'Right-pass-77x', null);
	$check('... Update its tables runs the site\'s step: the two columns added, the step recorded',
		$rv['ran'] === ['note+bin'] && in_array('deleted_at', $columns('m_zqma_note'), true) && in_array('deleted_by_id', $columns('m_zqma_note'), true)
		&& (int) $pdo->query("SELECT COUNT(*) FROM migrations WHERE module_id = 'zqma' AND migration LIKE 'note+bin@%'")->fetchColumn() === 1,
		json_encode($rv));

	$c4 = $services();
	$c4->value('modules.dir', $mods);
	$c4->get(TenantContext::class)->bind($accountId);
	$check('... and it is drawn again', array_column($c4->get(ModuleRegistry::class)->drawn(), 'id') === ['zqma'],
		implode(' | ', $c4->get(ModuleRegistry::class)->faults()));

	// -------------------- Part 10b step 20a: a table made before "added by"
	$pdo->exec("DELETE FROM migrations WHERE module_id = 'zqma' AND migration LIKE 'note+added@%'");
	$pdo->exec('ALTER TABLE `m_zqma_note` DROP FOREIGN KEY `fk_' . $hash('added_by_id') . '`');
	$pdo->exec('ALTER TABLE `m_zqma_note` DROP INDEX `ix_' . $hash('added_by_id') . '`, DROP COLUMN `added_by_id`');

	$line = array_values(array_filter($request($owner)->overview()['rows'], static fn (array $m): bool => $m['id'] === 'zqma'))[0] ?? [];
	$check('a table made before `added_by_id` (Part 10b): Needs updating, Update its tables', ($line['words'] ?? '') === 'Needs updating'
		&& ($line['action'] ?? '') === 'Update its tables' && $has($line['faults'] ?? [], 'Its tables (note) were made before'),
		json_encode($line));

	$c5 = $services();
	$c5->value('modules.dir', $mods);
	$c5->get(TenantContext::class)->bind($accountId);
	$check('... drawn for nobody until then', array_column($c5->get(ModuleRegistry::class)->drawn(), 'id') === [],
		implode(' | ', $c5->get(ModuleRegistry::class)->faults()));

	$rv = $request($owner)->accept('zqma', 'Right-pass-77x', null);
	$fk = $pdo->query("SELECT delete_rule FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE()"
		. " AND table_name = 'm_zqma_note' AND constraint_name = 'fk_" . $hash('added_by_id') . "'")->fetchColumn();
	$check('... Update its tables adds the column with its key (users, SET NULL) and records the step', $rv['ran'] === ['note+added']
		&& in_array('added_by_id', $columns('m_zqma_note'), true) && $fk === 'SET NULL'
		&& (int) $pdo->query("SELECT COUNT(*) FROM migrations WHERE module_id = 'zqma' AND migration LIKE 'note+added@%'")->fetchColumn() === 1,
		json_encode($rv) . ' ' . var_export($fk, true));

	$c6 = $services();
	$c6->value('modules.dir', $mods);
	$c6->get(TenantContext::class)->bind($accountId);
	$check('... and it is drawn again', array_column($c6->get(ModuleRegistry::class)->drawn(), 'id') === ['zqma'],
		implode(' | ', $c6->get(ModuleRegistry::class)->faults()));
	$request($owner)->switchOff('zqma');

	// --------- Part 10b step 20a: what a table takes, made on the database
	// (P10b-Q7 A): the steps ModuleTables gives a table taking comments,
	// tags, files and follows, run as the Modules page runs them, then the
	// tables read back from information_schema.
	$blocks  = \CodeBaseEngine\SheetParser::parse("{table lesson\n    title  text 100\n    course project\n}\n", 'zqmt/install.cbs');
	$tsteps  = ModuleTables::steps($blocks, ['lesson' => ['comments' => true, 'tags' => true, 'files' => true, 'follows' => true]]);
	$options = $services()->get(Platform::class)->tableOptions();
	$tsql    = ModuleTables::sql('zqmt', $tsteps, $options);
	$marks   = array_column($tsteps, 'mark', 'name');
	$tran    = ModuleTables::run($pdo, 'zqmt', $tsql, ModuleTables::pending($tsteps, [])['pending'], $marks);

	$check('takes: the table and its seven steps run in order', $tran === ['lesson', 'lesson+closing', 'lesson+comments', 'lesson+seen',
		'lesson+tagkey', 'lesson+tags', 'lesson+files', 'lesson+follows'], implode(',', $tran));
	$check('... the every-table steps are recorded with the table, and every step under the module',
		ModuleTables::pending($tsteps, ModuleTables::applied($pdo, 'zqmt'))['pending'] === []
		&& count(ModuleTables::applied($pdo, 'zqmt')) === 10, implode(',', ModuleTables::applied($pdo, 'zqmt')));

	$made = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqmt\\_%'"
		. ' ORDER BY table_name')->fetchAll(\PDO::FETCH_COLUMN);
	$check('... the five link tables are made beside the table', $made === ['m_zqmt_lesson', 'm_zqmt_lesson_comments', 'm_zqmt_lesson_files',
		'm_zqmt_lesson_follows', 'm_zqmt_lesson_seen', 'm_zqmt_lesson_tags'], implode(',', $made));
	$check('... the table has the closing columns after its own', array_slice($columns('m_zqmt_lesson'), -2) === ['comments_closed_at',
		'comments_closed_by_id'], implode(',', $columns('m_zqmt_lesson')));

	$uq = $pdo->query("SELECT GROUP_CONCAT(column_name ORDER BY seq_in_index) FROM information_schema.statistics WHERE table_schema ="
		. " DATABASE() AND table_name = 'm_zqmt_lesson' AND non_unique = 0 AND index_name <> 'PRIMARY' GROUP BY index_name")->fetchAll(\PDO::FETCH_COLUMN);
	$check('... UNIQUE (id, course) on the table, for the tag links', $uq === ['id,course'], json_encode($uq));

	$rules = static function (string $table) use ($pdo): array
		{
		$s = $pdo->prepare('SELECT k.referenced_table_name, GROUP_CONCAT(k.column_name ORDER BY k.ordinal_position), r.delete_rule'
			. ' FROM information_schema.referential_constraints r JOIN information_schema.key_column_usage k'
			. ' ON k.constraint_schema = r.constraint_schema AND k.constraint_name = r.constraint_name AND k.table_name = r.table_name'
			. ' WHERE r.constraint_schema = DATABASE() AND r.table_name = :t AND k.referenced_table_name <> \'accounts\''
			. ' GROUP BY r.constraint_name, k.referenced_table_name, r.delete_rule ORDER BY 1, 2');
		$s->execute(['t' => $table]);

		return array_map(static fn (array $r): string => $r[0] . '(' . $r[1] . ') ' . $r[2], $s->fetchAll(\PDO::FETCH_NUM));
		};

	$check('... comment links: (comment_id, kind) to comments CASCADE, the row RESTRICT', $rules('m_zqmt_lesson_comments') === [
		'comments(comment_id,kind) CASCADE', 'm_zqmt_lesson(row_id) RESTRICT'], json_encode($rules('m_zqmt_lesson_comments')));
	$check('... file links: (file_id, kind) to files CASCADE, the row RESTRICT', $rules('m_zqmt_lesson_files') === [
		'files(file_id,kind) CASCADE', 'm_zqmt_lesson(row_id) RESTRICT'], json_encode($rules('m_zqmt_lesson_files')));
	$check('... tag links: the tag and the row each with the project, CASCADE; the people RESTRICT', $rules('m_zqmt_lesson_tags') === [
		'm_zqmt_lesson(row_id,project_id) CASCADE', 'tags(tag_id,project_id) CASCADE', 'users(added_by_id) RESTRICT',
		'users(written_by_id) RESTRICT'], json_encode($rules('m_zqmt_lesson_tags')));
	$check('... "N new" marks: the row CASCADE, the person RESTRICT', $rules('m_zqmt_lesson_seen') === ['m_zqmt_lesson(row_id) CASCADE',
		'users(user_id) RESTRICT'], json_encode($rules('m_zqmt_lesson_seen')));
	$check('... follows: the row and the person CASCADE', $rules('m_zqmt_lesson_follows') === ['m_zqmt_lesson(row_id) CASCADE',
		'users(user_id) CASCADE'], json_encode($rules('m_zqmt_lesson_follows')));

	$checks = $pdo->query("SELECT table_name, check_clause FROM information_schema.check_constraints WHERE constraint_schema = DATABASE()"
		. " AND table_name LIKE 'm\\_zqmt\\_%' ORDER BY table_name")->fetchAll(\PDO::FETCH_NUM);
	$check('... a CHECK holds each comment and file link to the kind zqmt_lesson', count($checks) === 2
		&& $checks[0][0] === 'm_zqmt_lesson_comments' && $checks[1][0] === 'm_zqmt_lesson_files'
		&& str_contains($checks[0][1], "'zqmt_lesson'") && str_contains($checks[1][1], "'zqmt_lesson'"), json_encode($checks));

	// The database itself refuses what the keys are for.
	$pdo->prepare('INSERT INTO `m_zqmt_lesson` (`account_id`, `title`, `created_at`) VALUES (:a, :t, NOW())')
		->execute(['a' => $accountId, 't' => 'L']);
	$lesson  = (int) $pdo->lastInsertId();
	$refused = static function (string $sql, array $p) use ($pdo): bool
		{
		try
			{
			$pdo->prepare($sql)->execute($p);

			return false;
			}
		catch (\PDOException)
			{
			return true;
			}
		};
	$check('... a comment link to a comment that does not exist is refused', $refused('INSERT INTO `m_zqmt_lesson_comments`'
		. ' (`account_id`, `comment_id`, `kind`, `row_id`) VALUES (:a, 999999999, \'zqmt_lesson\', :r)', ['a' => $accountId, 'r' => $lesson]));
	$check('... a follow of a row that does not exist is refused', $refused('INSERT INTO `m_zqmt_lesson_follows` (`account_id`, `row_id`,'
		. ' `user_id`, `state`, `reason`, `changed_at`) VALUES (:a, 999999999, :u, \'following\', \'chose\', NOW())',
		['a' => $accountId, 'u' => $owner]));
	$pdo->prepare('INSERT INTO `m_zqmt_lesson_follows` (`account_id`, `row_id`, `user_id`, `state`, `reason`, `changed_at`)'
		. ' VALUES (:a, :r, :u, \'following\', \'chose\', NOW())')->execute(['a' => $accountId, 'r' => $lesson, 'u' => $owner]);
	$pdo->prepare('DELETE FROM `m_zqmt_lesson` WHERE `id` = :r')->execute(['r' => $lesson]);
	$check('... removing the row takes its follows (CASCADE)', (int) $pdo->query('SELECT COUNT(*) FROM `m_zqmt_lesson_follows`')->fetchColumn() === 0);

	$tsteps2 = ModuleTables::steps($blocks, ['lesson' => ['comments' => true, 'follows' => true]]);
	$back    = ModuleTables::pending($tsteps2, ModuleTables::applied($pdo, 'zqmt'));
	$check('... an update that no longer takes tags or files is refused by name (what a table takes cannot be taken back)',
		$back['pending'] === [] && count($back['faults']) === 2 && $has($back['faults'], 'no longer says that `lesson` takes tags')
		&& $has($back['faults'], 'no longer says that `lesson` takes files'), json_encode($back));

	// ---------- Part 14 step 24h: words refused at upload (P14-Q5 A, Q11 A)
	// Each refusal through the Modules page's own upload and review, by name.
	// The rules themselves are section AZ's (ModuleManifest::read).
	$wordsUpload = static function (array $extra, string $name) use ($request, $owner, $zipFile, $json): array
		{
		$files = ['module.json' => $json(['id' => 'zqmw', 'name' => 'Words upload', 'version' => '1.0.0', 'core' => '0.14.0'] + $extra)];

		try
			{
			$tok = $request($owner)->upload($zipFile('zqmw', $files, $name), $name . '.zip');
			}
		catch (ModuleRefused $e)
			{
			return $e->faults;
			}

		try
			{
			$rv = $request($owner)->review($tok);
			}
		catch (ModuleRefused $e)
			{
			$rv = ['check' => ['faults' => $e->faults]];
			}

		$request($owner)->discard($tok);

		return (array) ($rv['check']['faults'] ?? []);
		};
	$kindWith = static fn (array $words): array => ['kinds' => [['name' => 'zqmw_course', 'label' => 'Course', 'plural' => 'Courses',
		'levels' => [['name' => 'Unit', 'plural' => 'Units']], 'words' => $words]]];

	foreach ([
		'a kind\'s word for `project`'                  => [$kindWith(['project' => ['singular' => 'Class', 'plural' => 'Classes']]), 'names `project`'],
		'a key that is not one of the site\'s words'    => [$kindWith(['lesson' => ['singular' => 'Lesson', 'plural' => 'Lessons']]),
			'names `lesson`, which is not one of the site\'s words'],
		'a missing plural'                              => [$kindWith(['member' => ['singular' => 'Student']]), '`words` `member` needs `plural`'],
		'a word over 50 characters'                     => [$kindWith(['file' => ['singular' => 'Doc', 'plural' => str_repeat('d', 51)]]),
			'At most 50 characters.'],
		'a word with < > { }'                           => [$kindWith(['file' => ['singular' => '<b>Doc', 'plural' => 'Docs']]), 'Use no < > { or } in a word.'],
		'a word with a control character'               => [$kindWith(['file' => ['singular' => "Do\tc", 'plural' => 'Docs']]), 'Use one line of ordinary text'],
		'a table people meet by name, with no word'     => [['tables' => ['answer' => ['comments' => true]]], '`tables` `answer` needs `label` and `plural`'],
		'a table\'s label without its plural'           => [['tables' => ['answer' => ['label' => 'Answer', 'comments' => true]]], 'has `label` and not `plural`'],
		'a table\'s word against the Words tab\'s rule' => [['tables' => ['answer' => ['label' => 'Ans{wer}', 'plural' => 'Answers']]], 'Use no < > { or }'],
		] as $what => [$extra, $said])
		{
		$faults = $wordsUpload($extra, 'w' . substr(md5($what), 0, 8));
		$check('upload (Part 14): refused, ' . $what, $has($faults, $said), implode(' | ', $faults));
		}

	$check('upload (Part 14): ... and none of those reached the site', $row('zqmw') === null && !is_dir($mods . '/zqmw'));

	// ------------------------------------------------- old uploads
	$tok = $request($owner)->upload($zipFile('zqma', $v110, 'old'), 'old.zip');
	touch($base . '/storage/modules-incoming/' . $tok . '/upload.json', time() - 25 * 3600);
	clearstatcache();
	$check('an upload older than 24 hours is swept; a newer one is not', $request(null)->sweepIncoming(24 * 3600) === 1 && $incomingCount() === 0);
	}
catch (\Throwable $e)
	{
	$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}
finally
	{
	$clear($pdo);

	if ($accountId !== null)
		{
		$pdo->prepare('DELETE FROM activity_log WHERE account_id = :a')->execute(['a' => $accountId]);
		bfm_selftest_purge($pdo, $accountId);
		$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $accountId]);
		}

	$rmTree($tmp);
	}

echo "MA {$pass} {$fail}\n";
exit($fail === 0 ? 0 : 1);
