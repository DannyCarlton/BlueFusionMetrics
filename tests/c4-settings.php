<?php
declare(strict_types=1);

/**
 * C4 self-test, section SF: the two Files settings pages' service
 * (Files\FileSettingsService, build step 15), against the real database
 * in a throwaway account removed at the end. Included by
 * bin/c4-selftest.php, which supplies $check(name, ok, detail) and
 * $basePath.
 *
 *   SF  settings.manage on every method (a Member: 403); the overview
 *       (defaults, space in use, the scanner not set up, answering, and
 *       down, waiting files); saving (all checked before any is saved,
 *       PHP's own limit as the ceiling, one log row per changed
 *       setting); starting kinds switched off and on (one log row, the
 *       rules follow at once); adding a plain kind, a warning kind only
 *       with the second confirm (the warning kept in the log), a case
 *       (docm brings "Office files with macros"); never a refused or
 *       starting kind; removing; a hand-written row for php shown as
 *       having no effect; the picture-size words
 */

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Error\Logger;
use Bfm\Core\Files\FileKindRules;
use Bfm\Core\Files\FileKindStore;
use Bfm\Core\Files\FileRefused;
use Bfm\Core\Files\FileSettingsService;
use Bfm\Core\Files\FilesConfig;
use Bfm\Core\Files\FileVersionStore;
use Bfm\Core\Files\StoredFileStore;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\PermissionRegistry;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\RoleService;
use Bfm\Core\Permissions\RoleStore;
use Bfm\Core\Permissions\ToolAccess;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Permissions\UserLinkStore;
use Bfm\Core\Projects\MembershipStore;
use Bfm\Core\Projects\ProjectStore;
use Bfm\Core\Settings\Settings;
use Bfm\Core\Settings\SettingsService;
use Bfm\Core\Settings\SettingsStore;

require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';

(static function () use ($check, $basePath): void
	{
	$container = new \Bfm\Core\Container();
	((require $basePath . '/core/services.php')(bfm_config()))($container);
	$pdo = $container->get(\PDO::class);

	/** The exception $fn throws, when it is a $class; else null. */
	$caught = static function (callable $fn, string $class): ?\Throwable
		{
		try
			{
			$fn();
			}
		catch (\Throwable $e)
			{
			return $e instanceof $class ? $e : null;
			}

		return null;
		};
	$throws = static fn (callable $fn, string $class): bool => $caught($fn, $class) !== null;

	$accountId = 0;
	$proc      = null;
	$work      = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'c4-settings-' . bin2hex(random_bytes(5));
	mkdir($work, 0770, true);

	try
		{
		$pdo->prepare('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())')
			->execute(['n' => 'c4-settings', 's' => 'selftest-' . bin2hex(random_bytes(4))]);
		$accountId = (int) $pdo->lastInsertId();
		$keys      = bfm_selftest_seed($pdo, $accountId);

		$tenant = new TenantContext();
		$tenant->bind($accountId);

		$logger   = new Logger($work);
		$registry = PermissionRegistry::core();
		$tool     = new ToolAccess('c4-selftest');
		$engine   = static fn (): PermissionEngine => new PermissionEngine(
			$registry, new RoleStore($pdo, $tenant), new UserAccessStore($pdo, $tenant),
			new ProjectStore($pdo, $tenant), new MembershipStore($pdo, $tenant), $logger,
		);
		$roles    = new RoleService($tool, new RoleStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), new UserLinkStore($pdo, $tenant), $engine(), $registry, new ActivityLog($pdo, $tenant, null), new Transaction($pdo), null);
		$sessions = new SessionStore($pdo, $tenant, AuthConfig::fromConfig([]));

		$mkUser = static function (string $login, string $siteRole) use ($pdo, $accountId, $keys, $roles): int
			{
			$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_active, created_at) VALUES (:a, :l, :d, :h, :lim, 1, NOW())')
				->execute(['a' => $accountId, 'l' => $login, 'd' => ucfirst($login), 'h' => PasswordHasher::hash('Unused-pass-9x'), 'lim' => $keys['full']]);
			$id = (int) $pdo->lastInsertId();
			$roles->giveSiteRole($id, $keys[$siteRole]);

			return $id;
			};

		$admin  = $mkUser('sfadmin', 'admin');
		$member = $mkUser('sfmember', 'member');

		/** The service as a logged-in person, with the config's clamav address. */
		$as = static function (int $uid, string $clamav = '') use ($pdo, $tenant, $sessions, $engine, $logger, $work): FileSettingsService
			{
			$new   = $sessions->create($uid, 'browser', 'password', '192.0.2.1', 'c4-selftest');
			[$rec, $user] = $sessions->find($new->token);
			$ctx = new SessionContext();
			$ctx->bind($rec, $user);
			$perm     = new Permissions($engine(), $ctx);
			$log      = new ActivityLog($pdo, $tenant, $ctx);
			$settings = new Settings(new SettingsStore($pdo, $tenant), $logger);
			$config   = FilesConfig::fromConfig(['files' => ['storage' => $work . DIRECTORY_SEPARATOR . 'files', 'clamav' => $clamav]], $work);

			return new FileSettingsService(
				$perm,
				new SettingsService($perm, $settings, new SettingsStore($pdo, $tenant), $log, new Transaction($pdo)),
				$settings,
				new FileKindStore($pdo, $tenant),
				new StoredFileStore($pdo, $tenant),
				new FileVersionStore($pdo, $tenant),
				$config,
				$log,
				new Transaction($pdo),
			);
			};

		$readLog = new ActivityLog($pdo, $tenant, null);
		$rows    = static fn (): array => (new FileKindStore($pdo, $tenant))->rows();

		// ----------------------------------------------- who may use it

		$m = $as($member);
		$check('SF a Member: overview 403', $throws(fn () => $m->overview(), Forbidden::class));
		$check('SF a Member: save 403', $throws(fn () => $m->save(['files.links_on' => '1']), Forbidden::class));
		$check('SF a Member: kinds 403', $throws(fn () => $m->kinds(), Forbidden::class));
		$check('SF a Member: switching 403', $throws(fn () => $m->setStarting([]), Forbidden::class));
		$check('SF a Member: planAdd 403', $throws(fn () => $m->planAdd('stl'), Forbidden::class));
		$check('SF a Member: add 403', $throws(fn () => $m->add('stl', true), Forbidden::class));
		$check('SF a Member: remove 403', $throws(fn () => $m->remove('stl'), Forbidden::class));
		$check('SF a Member changed nothing', $rows() === [] && (new SettingsStore($pdo, $tenant))->get('files.links_on') === null);

		// ------------------------------------------------------ overview

		$a = $as($admin);
		$o = $a->overview();
		$check('SF overview: the defaults', $o['values'] === ['files.max_mb' => 25, 'files.site_total_mb' => 0, 'files.links_on' => 0, 'files.link_days' => 7], json_encode($o['values']));
		$check('SF overview: nothing in use', $o['usedBytes'] === 0 && $o['usedWords'] === 'nothing yet' && $o['totalWords'] === 'no limit' && !$o['overTotal']);
		$check('SF overview: no scanner set up', $o['scanner'] === ['set' => false, 'address' => '', 'ok' => null, 'said' => '']);
		$check('SF overview: none waiting', $o['pending'] === 0);
		$check('SF overview: the picture size in words', str_starts_with($o['maxPixelsWords'], 'about ') || str_starts_with($o['maxPixelsWords'], 'none'), $o['maxPixelsWords']);
		$check('SF overview: PHP\'s ceiling agrees with FileLimits', $o['phpCapMb'] === FileSettingsService::phpCapMb());

		$check('SF pixel words: 12 MP', str_starts_with(FileSettingsService::pixelWords(12000000), 'about 12 megapixels ('), FileSettingsService::pixelWords(12000000));
		$check('SF pixel words: 2.5 MP', str_starts_with(FileSettingsService::pixelWords(2500000), 'about 2.5 megapixels'), FileSettingsService::pixelWords(2500000));
		$check('SF pixel words: none', str_starts_with(FileSettingsService::pixelWords(0), 'none'));

		// --------------------------------------------------------- saving

		$before = $readLog->lastId();
		$changed = $a->save(['files.links_on' => '1', 'files.link_days' => '14', 'files.max_mb' => '1', 'files.site_total_mb' => '0']);
		$check('SF save: the changed keys', $changed === ['files.max_mb', 'files.links_on', 'files.link_days'], json_encode($changed));
		$logged = array_column($readLog->since($before), 'action');
		$check('SF save: one log row per changed setting', $logged === ['setting.changed', 'setting.changed', 'setting.changed'], json_encode($logged));
		$o = $as($admin)->overview();
		$check('SF save: read back', $o['values']['files.links_on'] === 1 && $o['values']['files.link_days'] === 14 && $o['values']['files.max_mb'] === 1);
		$check('SF save: the same again changes nothing', $a->save(['files.links_on' => '1']) === []);

		$e = $caught(fn () => $a->save(['files.max_mb' => '2', 'files.link_days' => '91', 'files.links_on' => '2']), FileRefused::class);
		$check('SF save: bad values refused', $e instanceof FileRefused && isset($e->fields['files.link_days']) && isset($e->fields['files.links_on']) && !isset($e->fields['files.max_mb']), $e?->getMessage() ?? '');
		$check('SF save: a refusal saves nothing, not even the good value', $as($admin)->overview()['values']['files.max_mb'] === 1);
		$check('SF save: letters refused', $caught(fn () => $a->save(['files.site_total_mb' => '5 GB']), FileRefused::class) !== null);

		$cap = FileSettingsService::phpCapMb();

		if ($cap !== null && $cap < 10000)
			{
			$e = $caught(fn () => $a->save(['files.max_mb' => (string) ($cap + 1)]), FileRefused::class);
			$check('SF save: above PHP\'s own limit refused, naming it', $e instanceof FileRefused && str_contains($e->fields['files.max_mb'] ?? '', "{$cap} MB"), $e?->getMessage() ?? 'not refused');
			$check('SF save: PHP\'s own limit itself is allowed', $a->save(['files.max_mb' => (string) $cap]) !== [] || $cap === 1);
			$a->save(['files.max_mb' => '1']);
			}
		else
			{
			$check('SF save: no PHP limit here, so 10000 is allowed', $a->save(['files.max_mb' => '10000']) === ['files.max_mb']);
			$a->save(['files.max_mb' => '1']);
			}

		$a->save(['files.site_total_mb' => '1']);
		$pdo->prepare('INSERT INTO stored_files (account_id, storage_name, size, sha256, created_at) VALUES (:a, :n, :s, :h, NOW())')
			->execute(['a' => $accountId, 'n' => bin2hex(random_bytes(16)), 's' => 1048576, 'h' => random_bytes(32)]);
		$o = $as($admin)->overview();
		$check('SF overview: space in use counted', $o['usedBytes'] === 1048576 && $o['usedWords'] === '1 MB');
		$check('SF overview: full when use reaches the total', $o['overTotal']);
		$pdo->prepare('DELETE FROM stored_files WHERE account_id = :a')->execute(['a' => $accountId]);

		// ------------------------------------------------ starting kinds

		$all = array_map('strval', array_keys(FileKindRules::data()['starting']));
		$on  = array_values(array_diff($all, ['pdf', 'gif']));

		$before = $readLog->lastId();
		$change = $a->setStarting($on);
		$check('SF switch: pdf and gif off', $change === ['off' => ['gif', 'pdf'], 'on' => []] || $change === ['off' => ['pdf', 'gif'], 'on' => []], json_encode($change));
		$logRows = $readLog->since($before);
		$check('SF switch: one log row with both', count($logRows) === 1 && $logRows[0]['action'] === 'file_kinds.switched', json_encode(array_column($logRows, 'action')));
		$check('SF switch: the rows', $rows() === ['gif' => 'off', 'pdf' => 'off'], json_encode($rows()));
		$check('SF switch: pdf refused at once', !(new FileKindRules($rows()))->judge('Plan.pdf')->accepted);
		$check('SF switch: kinds() marks it off, with who', (static function (array $k): bool
			{
			foreach ($k['groups'] as $g)
				{
				foreach ($g['kinds'] as $kind)
					{
					if ($kind['ending'] === 'pdf')
						{
						return !$kind['on'] && $kind['offBy'] === 'Sfadmin';
						}
					}
				}

			return false;
			})($a->kinds()));
		$check('SF switch: offCount', $a->kinds()['offCount'] === 2);
		$check('SF switch: the same again changes nothing, logs nothing', $a->setStarting($on) === ['off' => [], 'on' => []] && $readLog->since($before) !== [] && count($readLog->since($before)) === 1);
		$check('SF switch: endings that are not starting kinds ignored', $a->setStarting(array_merge($on, ['exe', 'php', 7])) === ['off' => [], 'on' => []] && !isset($rows()['exe']));

		$change = $a->setStarting($all);
		$check('SF switch: back on', $change['on'] !== [] && $change['off'] === [] && $rows() === []);

		// ------------------------------------------------------- adding

		$before = $readLog->lastId();
		$added  = $a->add('.STL', false);
		$check('SF add: a plain kind at once', $added['state'] === 'plain' && $rows() === ['stl' => 'added']);
		$logRows = $readLog->since($before);
		$details = $logRows[0]['details'] ?? null;
		$check('SF add: one log row, no warning', count($logRows) === 1 && $logRows[0]['action'] === 'file_kind.added' && is_array($details) && $details['kind'] === 'stl' && $details['warning'] === null, json_encode($logRows));
		$check('SF add: stl accepted now', (new FileKindRules($rows()))->judge('Part.stl')->accepted);
		$check('SF add: twice refused', str_contains((string) $caught(fn () => $a->add('stl', false), FileRefused::class)?->getMessage(), 'already added'));
		$check('SF planAdd: already', $a->planAdd('stl')['already']);

		$e = $caught(fn () => $a->add('exe', false), FileRefused::class);
		$check('SF add: a warning kind without the confirm refused', $e instanceof FileRefused && isset($e->fields['confirm']) && !isset($rows()['exe']));
		$plan = $a->planAdd('EXE');
		$check('SF planAdd: exe is a warning, with its reason', $plan['state'] === 'warning' && $plan['key'] === 'exe' && $plan['reason'] !== '' && !$plan['already']);

		$before = $readLog->lastId();
		$a->add('exe', true);
		$logRows = $readLog->since($before);
		$details = $logRows[0]['details'] ?? null;
		$check('SF add: exe with the confirm', ($rows()['exe'] ?? '') === 'added');
		$check('SF add: the log keeps the warning shown', count($logRows) === 1 && is_array($details) && $details['warning'] === $plan['reason']);

		$a->add('docm', true);
		$check('SF add: docm adds the macros case', ($rows()['case:office-macros'] ?? '') === 'added' && !isset($rows()['docm']));
		$check('SF add: xlsm comes with it', (new FileKindRules($rows()))->judge('Grades.xlsm')->accepted);

		foreach (['php', '.PHP', 'phtml', 'lnk', 'library-ms'] as $never)
			{
			$check("SF add: {$never} never, even confirmed", $caught(fn () => $a->add($never, true), FileRefused::class) !== null);
			}

		$check('SF add: a starting kind refused, pointing at the list', str_contains((string) $caught(fn () => $a->add('pdf', true), FileRefused::class)?->getMessage(), 'accepted from the start'));
		$check('SF add: nonsense refused', $caught(fn () => $a->add('a b', true), FileRefused::class) !== null);
		$check('SF add: no php row was written', !isset($rows()['php']) && !isset($rows()['phtml']) && !isset($rows()['lnk']));

		$k = $a->kinds();
		$addedKeys = array_column($k['added'], 'key');
		sort($addedKeys);
		$check('SF kinds: the added list', $addedKeys === ['case:office-macros', 'exe', 'stl'], json_encode($addedKeys));
		$macroItem = null;

		foreach ($k['warning'] as $w)
			{
			foreach ($w['items'] as $item)
				{
				if ($item['key'] === 'case:office-macros')
					{
					$macroItem = $item;
					}
				}
			}

		$check('SF kinds: the warning list marks the case added', $macroItem !== null && $macroItem['added']);
		$check('SF kinds: the refuse list shown', in_array('.php', $k['refusedEndings'], true) && in_array('.htaccess', $k['refusedNames'], true));

		// A row written by hand for php: no effect, shown so it can go.
		(new FileKindStore($pdo, $tenant))->set('php', 'added', $admin);
		$phpRow = array_values(array_filter($a->kinds()['added'], static fn (array $r): bool => $r['key'] === 'php'))[0] ?? null;
		$check('SF kinds: a hand-written php row shown as no effect', $phpRow !== null && !$phpRow['works']);
		$check('SF kinds: php still refused', !(new FileKindRules($rows()))->judge('x.php')->accepted);

		// ----------------------------------------------------- removing

		$before = $readLog->lastId();
		$a->remove('EXE');
		$logRows = $readLog->since($before);
		$check('SF remove: exe gone, one log row', !isset($rows()['exe']) && count($logRows) === 1 && $logRows[0]['action'] === 'file_kind.removed');
		$check('SF remove: exe refused again', !(new FileKindRules($rows()))->judge('setup.exe')->accepted);
		$check('SF remove: twice refused', $caught(fn () => $a->remove('exe'), FileRefused::class) !== null);
		$check('SF remove: a starting kind is not "added"', $caught(fn () => $a->remove('pdf'), FileRefused::class) !== null);
		$a->remove('php');
		$a->remove('case:office-macros');
		$check('SF remove: the hand-written row and the case go too', $rows() === ['stl' => 'added'], json_encode($rows()));

		// ------------------------------------------------------- scanner

		$down = $as($admin, '127.0.0.1:1')->overview()['scanner'];
		$check('SF scanner: one that is down', $down['set'] && $down['ok'] === false && str_contains($down['said'], 'reached'), json_encode($down));

		if (function_exists('proc_open'))
			{
			$report = $work . DIRECTORY_SEPARATOR . 'report.txt';
			$errors = $work . DIRECTORY_SEPARATOR . 'errors.txt';
			$proc   = proc_open([PHP_BINARY, '-n', $basePath . '/tests/c4-fake-clamd.php', '1', $report], [0 => ['pipe', 'r'], 1 => ['file', $errors, 'a'], 2 => ['file', $errors, 'a']], $pipes);
			$port   = 0;
			$until  = microtime(true) + 10;

			while ($port === 0 && microtime(true) < $until)
				{
				clearstatcache();

				if (is_file($report) && preg_match('/\Aport (\d+)/', (string) file_get_contents($report), $pm) === 1)
					{
					$port = (int) $pm[1];
					}
				else
					{
					usleep(20000);
					}
				}

			if ($port === 0)
				{
				$check('SF scanner: the pretend clamd starts', false, (string) @file_get_contents($errors));
				}
			else
				{
				$up = $as($admin, '127.0.0.1:' . $port)->overview()['scanner'];
				$check('SF scanner: one that answers PING', $up === ['set' => true, 'address' => '127.0.0.1:' . $port, 'ok' => true, 'said' => 'Answering.'], json_encode($up));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('SF ran without an exception', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}
	finally
		{
		if (is_resource($proc))
			{
			proc_terminate($proc);
			proc_close($proc);
			}

		if ($accountId > 0)
			{
			bfm_selftest_purge($pdo, $accountId);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $accountId]);
			}

		foreach (glob($work . DIRECTORY_SEPARATOR . '*') ?: [] as $f)
			{
			@unlink($f);
			}

		@rmdir($work);
		}
	})();
