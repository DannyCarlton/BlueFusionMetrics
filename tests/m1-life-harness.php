<?php
declare(strict_types=1);

/**
 * What sections BE, BF and BG of m1-selftest share (M1 Part 17 step 27f):
 * the Modules page's Part 17 work through its REAL page functions
 * (core/pages/modules.php) and the real Engine, as an Owner of a throwaway
 * account the Modules page is told is the site's first.
 *
 * Included by tests/m1-data-pages.php (BE), m1-remove-pages.php (BF) and
 * m1-bundle-pages.php (BG), each in a process of its own (checking a module
 * registers the engine's checking host, one a process). The including file
 * sets, before it includes this:
 *
 *   $LIFE          the section's two letters, printed on every FAIL and last
 *   $LIFE_IDS      the module ids it uses (zqx*), cleared first and last
 *   $LIFE_SETTINGS every setting those modules declare (ModuleCheck::startEngine)
 *   $LIFE_EVENTS   optional: every log line those modules declare, for a module
 *                  whose reactions or actions name them (BH, Part 18)
 *
 * What is here:
 *
 *   $as($token, $account)  a fresh container for one request: the account
 *              bound, the login $token resumed (so "in this login" means the
 *              same login across requests), and ModuleAdminService built as
 *              services.php builds it, with every Part 17 part, except that
 *              it answers for $first, and everything it writes (uploads,
 *              backups, copied assets) goes under a temporary base folder;
 *              ModuleData reads attached files from a temporary storage
 *   $login($user)          a new login for $user, its token
 *   $req(...)              a Request as the router hands it to a page
 *   $hit(fn)               a page function's answer: status, body, Location,
 *              the Response, or the class of what it threw
 *   $upload($token, $id, $files)  a module's zip uploaded and confirmed
 *              through ModuleAdminService, as the review page's confirm does
 *   $fill($table, $values) a row with the NOT NULL columns $values leaves
 *              out given a plain value of their type (file_versions has many)
 *   $finish()              everything made removed, then "<LIFE> pass fail"
 *
 * Passwords: every person's is PW. A wrong password counts toward the login
 * lockout (OwnPassword), so each section gives each Owner at most two.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("CLI only.\n");
	}

$basePath = dirname(__DIR__);
require_once $basePath . '/core/bootstrap.php';
require_once $basePath . '/tests/throwaway-accounts.php';
require_once $basePath . '/core/Template/helpers.php';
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
use Bfm\Core\Db\Transaction;
use Bfm\Core\Error\Logger;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Log\LogRetention;
use Bfm\Core\Modules\ModuleAdminService;
use Bfm\Core\Modules\ModuleBackups;
use Bfm\Core\Modules\ModuleCheck;
use Bfm\Core\Modules\ModuleData;
use Bfm\Core\Modules\ModuleKinds;
use Bfm\Core\Modules\ModuleRefused;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Modules\ModuleRemover;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;

const PW = 'Right-pass-27f';

$pass = 0;
$fail = 0;

$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail, $LIFE): void
	{
	if ($ok)
		{
		$pass++;
		return;
		}

	$fail++;
	echo '  FAIL  ' . $LIFE . ' ' . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
	};

/** Whether any line holds $words. */
$has = static function (array $lines, string $words): bool
	{
	foreach ($lines as $l)
		{
		if (str_contains((string) $l, $words))
			{
			return true;
			}
		}

	return false;
	};

$rmTree = static function (string $dir): void
	{
	if (is_link($dir) || !is_dir($dir))
		{
		@unlink($dir);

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

/** A stored (unpacked) zip of path => contents, UTF-8 names. */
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

/** A zip read back by core's reader: name => bytes. */
$readZip = static function (string $zip): array
	{
	$r   = \Bfm\Core\Files\Read\ZipReader::open(\Bfm\Core\Files\Read\ByteSource::bytes($zip));
	$out = [];

	foreach ($r->entries() as $e)
		{
		$out[$e->name] = $r->read($e, 50_000_000);
		}

	return $out;
	};

$json = static fn (array $d): string => json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

$cfg    = bfm_config();
$appUrl = (string) ($cfg['app']['url'] ?? '');
$tmp    = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-' . strtolower($LIFE) . '-' . bin2hex(random_bytes(4));
$base   = $tmp . DIRECTORY_SEPARATOR . 'base';
$mods   = $tmp . DIRECTORY_SEPARATOR . 'modules';
$zips   = $tmp . DIRECTORY_SEPARATOR . 'zips';
$store  = $tmp . DIRECTORY_SEPARATOR . 'files';

foreach ([$base . '/storage', $base . '/public', $mods, $zips, $store] as $d)
	{
	mkdir($d, 0775, true);
	}

/** A zip file on disk of path => contents. */
$zipFile = static function (array $entries, string $name) use ($zipBytes, $zips): string
	{
	$file = $zips . DIRECTORY_SEPARATOR . $name . '.zip';
	file_put_contents($file, $zipBytes($entries));

	return $file;
	};

/** A module folder's files under its top folder, for a module zip or a bundle. */
$under = static function (string $top, array $files): array
	{
	$out = [];

	foreach ($files as $path => $text)
		{
		$out[$top . '/' . $path] = $text;
		}

	return $out;
	};

$services = static function () use ($basePath, $cfg): Container
	{
	$c = new Container();
	((require $basePath . '/core/services.php')($cfg))($c);

	return $c;
	};

$boot = $services();
$pdo  = $boot->get(\PDO::class);

$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
	{
	$s = $pdo->prepare($sql);
	$s->execute($p);

	return $s;
	};
$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();

/** Every trace of this section's modules, site-wide (module rows are site-wide). */
$clear = static function () use ($pdo, $LIFE_IDS): void
	{
	$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

	foreach ($LIFE_IDS as $id)
		{
		foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_"
			. $id . "\\_%'")->fetchAll(\PDO::FETCH_COLUMN) as $t)
			{
			$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
			}

		foreach (['module_data_downloads', 'module_cursors', 'account_modules', 'migrations'] as $t)
			{
			$pdo->prepare('DELETE FROM `' . $t . '` WHERE `module_id` = :m')->execute(['m' => $id]);
			}

		$pdo->prepare('DELETE FROM `settings` WHERE `setting_key` LIKE :k')->execute(['k' => $id . '\\_%']);
		$pdo->prepare('DELETE FROM `role_permissions` WHERE `permission` LIKE :p')->execute(['p' => $id . '.%']);
		$pdo->prepare('DELETE FROM `account_words` WHERE `kind` LIKE :k')->execute(['k' => $id . '\\_%']);
		$pdo->prepare('DELETE FROM `search_docs` WHERE `kind` LIKE :k')->execute(['k' => $id . '\\_%']);
		$pdo->prepare('DELETE FROM `notifications` WHERE `thing_type` LIKE :k')->execute(['k' => $id . '\\_%']);
		$pdo->prepare('DELETE FROM `modules` WHERE `id` = :m')->execute(['m' => $id]);
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
	};

$accounts = [];

/** A throwaway account, seeded with the starting roles and Limits: [id, role keys]. */
$newAccount = static function (string $name) use ($pdo, &$accounts): array
	{
	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => $name, 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$id         = (int) $pdo->lastInsertId();
	$accounts[] = $id;

	return [$id, bfm_selftest_seed($pdo, $id)];
	};

$addUser = static function (int $account, array $keys, string $login, string $name, bool $owner) use ($pdo): int
	{
	$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
		. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $account, 'l' => $login, 'd' => $name,
		'h' => PasswordHasher::hash(PW), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);

	return (int) $pdo->lastInsertId();
	};

$addProject = static function (int $account, string $name) use ($pdo): int
	{
	$pdo->prepare('INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (:a, NULL, :n, \'\', NULL, NOW())')
		->execute(['a' => $account, 'n' => $name]);

	return (int) $pdo->lastInsertId();
	};

/** A new login for $user in $account: its token. */
$login = static function (int $user, int $account) use ($pdo): string
	{
	$tenant = new TenantContext();
	$tenant->bind($account);

	return (new SessionStore($pdo, $tenant, AuthConfig::fromConfig([])))->create($user, 'browser', 'password', '192.0.2.9', 'm1-' . 'life')->token;
	};

$first = 0;

/** One request: a fresh container, $account bound, the login $token resumed, the Modules page answering for $first. */
$as = static function (string $token, int $account) use ($services, $mods, $base, $store, &$first): Container
	{
	$c = $services();
	$c->value('modules.dir', $mods);
	$tenant = $c->get(TenantContext::class);
	$tenant->bind($account);
	[$rec, $u] = (new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([])))->find($token);
	$c->get(SessionContext::class)->bind($rec, $u);

	$c->shared(ModuleData::class, static fn (Container $c): ModuleData => new ModuleData(static fn (): \PDO => $c->get(\PDO::class),
		$c->get(TenantContext::class), static fn (int $a, string $n): string => $store . DIRECTORY_SEPARATOR . $a . DIRECTORY_SEPARATOR . $n));
	$c->shared(ModuleBackups::class, static fn (Container $c): ModuleBackups => new ModuleBackups(static fn (): \PDO => $c->get(\PDO::class),
		$c->get(ModuleRegistry::class), $base));
	$c->shared(ModuleRemover::class, static fn (Container $c): ModuleRemover => new ModuleRemover(static fn (): \PDO => $c->get(\PDO::class),
		$c->get(ModuleRegistry::class), $c->get(ModuleKinds::class), $c->get(Transaction::class), $c->get(ActivityLog::class),
		$c->get(Logger::class), $base, $base . '/storage/cache/sheets', null, static fn (): LogRetention => $c->get(LogRetention::class)));
	$c->shared(ModuleAdminService::class, static fn (Container $c): ModuleAdminService => new ModuleAdminService(
		$c->get(ModuleRegistry::class), static fn (): \PDO => $c->get(\PDO::class), $c->get(TenantContext::class),
		$c->get(Permissions::class), $c->get(PermissionEngine::class), $c->get(SessionContext::class), $c->get(LoginThrottle::class),
		$c->get(CredentialStore::class), $c->get(ActivityLog::class), $c->get(Logger::class), $c->get(Platform::class),
		$base, bfm_core_version(), static fn (): int => $first, null, null,
		static fn (string $id): array => $c->get(ModuleKinds::class)->inUse($id),
		static fn (): ModuleData => $c->get(ModuleData::class),
		static fn (): \Bfm\Core\Modules\ModuleDataDeleter => $c->get(\Bfm\Core\Modules\ModuleDataDeleter::class),
		static fn (): ModuleRemover => $c->get(ModuleRemover::class),
		static fn (): ModuleBackups => $c->get(ModuleBackups::class),
		static fn (): string => 'default',
		// M2 Part 9 step 9b: a bundle's starting content, as services.php makes it.
		static fn (): \Bfm\Core\Modules\BundleContentWriter => $c->get(\Bfm\Core\Modules\BundleContentWriter::class)));

	return $c;
	};

$deps = static fn (string $token, int $account): \Bfm\Core\Deps => $as($token, $account)->get(\Bfm\Core\Deps::class);
$svc  = static fn (string $token, int $account): ModuleAdminService => $as($token, $account)->get(ModuleAdminService::class);

/** A request as the router hands it to a page. */
$req = static function (string $method, string $path, array $route = [], array $post = [], array $query = [], string $ip = '192.0.2.10')
	use ($appUrl): Request
	{
	return (new Request($method, $path, array_map('strval', $query), $post, ['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => $ip,
		'HTTP_USER_AGENT' => 'm1-life'], [], $appUrl))->withRouteParams(array_map('strval', $route));
	};

/** A page function's answer. */
$hit = static function (callable $fn): array
	{
	try
		{
		$r = $fn();
		}
	catch (\Throwable $e)
		{
		return ['status' => 0, 'body' => '', 'location' => null, 'response' => null,
			'thrown' => get_class($e) . ($e instanceof \Bfm\Core\Http\NotFound ? '' : ': ' . $e->getMessage() . ' at '
				. basename($e->getFile()) . ':' . $e->getLine())];
		}

	if (!$r instanceof Response)
		{
		return ['status' => 0, 'body' => '', 'location' => null, 'response' => null, 'thrown' => 'not a Response'];
		}

	return ['status' => $r->status, 'body' => $r->isStreamed() ? '' : $r->body(), 'location' => $r->header('Location'), 'response' => $r,
		'thrown' => ''];
	};

/** A streamed Response's bytes (the writer given a stream, and anything it prints itself caught). */
$streamed = static function (?Response $r): string
	{
	if ($r === null || !$r->isStreamed())
		{
		return '';
		}

	$m = fopen('php://memory', 'w+b');
	ob_start();
	$r->writeStreamTo($m);
	$printed = (string) ob_get_clean();
	rewind($m);

	return (string) stream_get_contents($m) . $printed;
	};

/** The faults a call is refused with ([] when it is not refused); any other throw as its class and message. */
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

/** A module's zip uploaded and confirmed (the review page's confirm): the confirm's answer. */
$upload = static function (string $token, int $account, string $id, array $files) use ($svc, $zipFile, $under): array
	{
	$t = $svc($token, $account)->upload($zipFile($under($id, $files), $id . '-' . bin2hex(random_bytes(3))), $id . '.zip');

	return $svc($token, $account)->confirm($t, PW, '192.0.2.10');
	};

/** A row, the NOT NULL columns $values leaves out given a plain value of their type: its id. */
$fill = static function (string $table, array $values) use ($pdo): int
	{
	$s = $pdo->prepare('SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA FROM information_schema.COLUMNS'
		. ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t ORDER BY ORDINAL_POSITION');
	$s->execute(['t' => $table]);

	foreach ($s->fetchAll(\PDO::FETCH_ASSOC) as $col)
		{
		$name = (string) $col['COLUMN_NAME'];

		if (array_key_exists($name, $values) || $col['IS_NULLABLE'] === 'YES' || $col['COLUMN_DEFAULT'] !== null
			|| str_contains((string) $col['EXTRA'], 'auto_increment') || str_contains((string) $col['EXTRA'], 'GENERATED'))
			{
			continue;
			}

		$values[$name] = match (true)
			{
			in_array($col['DATA_TYPE'], ['datetime', 'timestamp', 'date'], true) => gmdate('Y-m-d H:i:s'),
			$col['DATA_TYPE'] === 'enum' => (string) preg_replace("/\\Aenum\\('([^']*)'.*\\z/s", '$1', (string) $col['COLUMN_TYPE']),
			in_array($col['DATA_TYPE'], ['tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal'], true) => 0,
			in_array($col['DATA_TYPE'], ['binary', 'varbinary'], true) => str_repeat("\0", 32),
			default => 'x',
			};
		}

	$cols = array_keys($values);
	$pdo->prepare('INSERT INTO `' . $table . '` (`' . implode('`, `', $cols) . '`) VALUES (:' . implode(', :', $cols) . ')')->execute($values);

	return (int) $pdo->lastInsertId();
	};

$logged = static function (int $account, string $action) use ($one): int
	{
	return (int) $one('SELECT COUNT(*) FROM activity_log WHERE account_id = :a AND action = :x', ['a' => $account, 'x' => $action]);
	};

/** Everything made removed, then the section's last line. */
$finish = static function () use ($pdo, $clear, &$accounts, $rmTree, $tmp, &$pass, &$fail, $LIFE): void
	{
	try
		{
		if ($pdo->inTransaction())
			{
			$pdo->rollBack();
			}

		$pdo->query("SELECT RELEASE_LOCK(CONCAT(IFNULL(DATABASE(), ''), '.bfm_modules'))");
		$clear();

		foreach ($accounts as $a)
			{
			$pdo->prepare('DELETE FROM module_data_downloads WHERE account_id = :a')->execute(['a' => $a]);
			$pdo->prepare('DELETE FROM account_modules WHERE account_id = :a')->execute(['a' => $a]);
			$pdo->prepare('DELETE FROM activity_log WHERE account_id = :a')->execute(['a' => $a]);
			bfm_selftest_purge($pdo, $a);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $a]);
			}
		}
	catch (\Throwable $e)
		{
		$fail++;
		echo '  FAIL  ' . $LIFE . ' everything made is removed  (' . get_class($e) . ': ' . $e->getMessage() . ")\n";
		}

	$rmTree($tmp);

	echo $LIFE . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	};

$clear();
ModuleCheck::startEngine($LIFE_SETTINGS, $LIFE_EVENTS ?? []);
