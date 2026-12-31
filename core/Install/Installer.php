<?php
declare(strict_types=1);

namespace Bfm\Core\Install;

use Bfm\Core\Auth\AuthCookies;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Db\Connection;
use Bfm\Core\Db\Migrator;
use Bfm\Core\Db\Platform;
use Bfm\Core\Permissions\PermissionRegistry;
use Bfm\Core\Permissions\StartingRoles;
use PDO;

/**
 * The work the web installer performs, separated from how it is displayed.
 *
 * Deliberately forward-only. There is no web path that drops a table: rollback
 * stays in bin/migrate.php where it needs shell access.
 */
final class Installer
	{
	public function __construct(
		private readonly string $basePath,
	)
		{
		}

	/**
	 * Reads config/config.php if it exists and looks usable.
	 *
	 * @return array<string,mixed>|null
	 */
	public function existingConfig(): ?array
		{
		$path = $this->basePath . '/config/config.php';

		if (!is_file($path))
			{
			return null;
			}

		try
			{
			$config = require $path;
			}
		catch (\Throwable)
			{
			return null;
			}

		return is_array($config) && isset($config['db']['host']) ? $config : null;
		}

	/**
	 * Works out the site URL from the request instead of asking for it.
	 *
	 * Caveat worth knowing: HTTP_HOST comes from the client's Host header, so it
	 * is not trustworthy in general. It ends up in config as app.url and will
	 * later be used to build links in outbound email, which is the classic
	 * host-header-injection path. That is why the installer shows the detected
	 * value in an editable field for confirmation rather than writing it
	 * silently.
	 */
	public static function detectAppUrl(): string
		{
		$https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
			|| (int) ($_SERVER['SERVER_PORT'] ?? 80) === 443;

		$host = (string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost');

		// host[:port] only. Anything else means a mangled or hostile header.
		if (!preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $host))
			{
			$host = 'localhost';
			}

		$dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');

		return ($https ? 'https' : 'http') . '://' . $host . $dir;
		}

	/**
	 * @param array{host:string,port:int,database:string,username:string,password:string} $db
	 */
	public function testConnection(array $db): PDO
		{
		return (new Connection(
			host:     $db['host'],
			database: $db['database'],
			username: $db['username'],
			password: $db['password'],
			port:     $db['port'],
		))->pdo();
		}

	/**
	 * Everything config.php is written from (B2 step 6).
	 *
	 * config.php is written twice: at the database step (no 'mail' or 'cron'
	 * block yet) and again at the mail step. Both go through here, so the
	 * second write keeps what the first chose -- above all app.install_id,
	 * which names the login cookies (P-7a B): made once, on the first write,
	 * and never changed by the installer afterwards.
	 *
	 * From an existing config.php this keeps: the install id (when valid),
	 * the secret key (when valid), tenancy mode, theme, any 'mail' and
	 * 'cron' blocks, and (U1 decisions item 3) the settings the installer
	 * does not manage: 'app' => 'error_pages', 'debug' and 'extra_origins',
	 * and the 'files' and 'modules' blocks, written back as they were. Only
	 * the old 'auth' block, which the site no longer reads (C8), is dropped.
	 *
	 * secret_key (C6): signs the "Stop these emails" links in notification
	 * mail, so nothing has to be stored per mail. Made once, like the install
	 * id; changing it makes every stop link already sent stop working.
	 *
	 * @param array{host:string,port:int,database:string,username:string,password:string} $db
	 * @param array<string,mixed>|null $existing the current config.php, if any
	 * @return array{db:array<string,mixed>, app_url:string, install_id:string, secret_key:string, tenancy:string, theme:string, mail:?array<string,mixed>, cron:?string, app_more:array<string,mixed>, more:array<string,array<string,mixed>>}
	 */
	public static function settings(array $db, string $appUrl, ?array $existing): array
		{
		$app = is_array($existing['app'] ?? null) ? $existing['app'] : [];
		$id  = $app['install_id'] ?? null;
		$key = $app['secret_key'] ?? null;

		$tenancy = $existing['tenancy']['mode'] ?? 'single';
		// A new site starts with Blue Fusion (LOOK-Q21 A). One set up again keeps its own theme, and one whose
		// config.php names none has been on the standard look: it stays there (LOOK-Q11 A).
		$theme   = $app['theme'] ?? ($existing === null ? self::NEW_THEME : 'default');
		$cron    = $existing['cron']['mode'] ?? null;

		return [
			'db'         => $db,
			'app_url'    => $appUrl,
			'install_id' => is_string($id) && AuthCookies::isValidInstallId($id) ? $id : AuthCookies::newInstallId(),
			'secret_key' => is_string($key) && self::isValidSecretKey($key) ? $key : self::newSecretKey(),
			'tenancy'    => is_string($tenancy) ? $tenancy : 'single',
			'theme'      => is_string($theme) ? $theme : 'default',
			'mail'       => is_array($existing['mail'] ?? null) ? $existing['mail'] : null,
			'cron'       => is_string($cron) ? $cron : null,
			'app_more'   => array_intersect_key($app, array_flip(self::APP_KEPT)),
			'more'       => array_filter(array_intersect_key(is_array($existing) ? $existing : [], array_flip(self::BLOCKS_KEPT)), 'is_array'),
		];
		}

	/**
	 * The settings of the config.php already written, for the mail step's
	 * rewrite. Null when there is none, or it lacks a database block.
	 *
	 * @return array{db:array<string,mixed>, app_url:string, install_id:string, secret_key:string, tenancy:string, theme:string, mail:?array<string,mixed>, cron:?string}|null
	 */
	public function currentSettings(): ?array
		{
		$existing = $this->existingConfig();

		if ($existing === null)
			{
			return null;
			}

		return self::settings(
			[
				'host'     => (string) $existing['db']['host'],
				'port'     => (int) ($existing['db']['port'] ?? 3306),
				'database' => (string) ($existing['db']['database'] ?? ''),
				'username' => (string) ($existing['db']['username'] ?? ''),
				'password' => (string) ($existing['db']['password'] ?? ''),
			],
			(string) ($existing['app']['url'] ?? ''),
			$existing
		);
		}

	/**
	 * Writes config/config.php.
	 *
	 * @param array<string,mixed> $settings from settings()
	 * @return bool false if the file could not be written, in which case the
	 *              caller should show the content for manual placement --
	 *              plenty of shared hosts have a non-writable config directory.
	 */
	public function writeConfig(array $settings): bool
		{
		$path = $this->basePath . '/config/config.php';

		// It holds the database password and the secret key: readable by the
		// web server's own user only (E2 6b finding 1), as the install token
		// is. The umask covers a new file from its first byte; chmod covers
		// one that was already there with wider rights. Windows ignores both.
		$mask = umask(0077);

		try
			{
			$ok = @file_put_contents($path, self::configContents($settings)) !== false;
			}
		finally
			{
			umask($mask);
			}

		if ($ok)
			{
			@chmod($path, 0600);
			}

		// The file just changed; a cached compile of the old one must not be
		// what the next require returns.
		if ($ok && function_exists('opcache_invalidate'))
			{
			@opcache_invalidate($path, true);
			}

		return $ok;
		}

	/**
	 * The text of config.php. Blocks follow config.sample.php's order; the
	 * 'mail' and 'cron' blocks appear only once the mail step has chosen them.
	 *
	 * @param array<string,mixed> $settings from settings()
	 */
	public static function configContents(array $settings): string
		{
		$db      = $settings['db'];
		$appMore = is_array($settings['app_more'] ?? null) ? $settings['app_more'] : [];

		$out = "<?php\ndeclare(strict_types=1);\n\n"
			. '// Generated by the installer on ' . gmdate('c') . ". See config.sample.php\n"
			. "// for every setting and what it does.\n\n"
			. "return [\n"
			. self::block('db', [
				'host'     => (string) $db['host'],
				'port'     => (int) $db['port'],
				'database' => (string) $db['database'],
				'username' => (string) $db['username'],
				'password' => (string) $db['password'],
			])
			. self::block('tenancy', ['mode' => (string) $settings['tenancy']])
			. self::block('app', [
				'url'        => (string) $settings['app_url'],
				'theme'      => (string) $settings['theme'],
				'debug'      => ($appMore['debug'] ?? false) === true,
				// Names this installation's login cookies. Keep it: changing it
				// logs everyone out once.
				'install_id' => (string) $settings['install_id'],
				// Signs the "Stop these emails" links in notification mail.
				// A secret: never share it. Changing it breaks links already sent.
				'secret_key' => (string) ($settings['secret_key'] ?? self::newSecretKey()),
			] + array_diff_key($appMore, ['debug' => true]));

		if (is_array($settings['mail'] ?? null))
			{
			$out .= self::block('mail', $settings['mail']);
			}

		if (is_string($settings['cron'] ?? null))
			{
			$out .= self::block('cron', ['mode' => $settings['cron']]);
			}

		foreach (self::BLOCKS_KEPT as $name)
			{
			if (is_array($settings['more'][$name] ?? null))
				{
				$out .= self::block($name, $settings['more'][$name]);
				}
			}

		return rtrim($out, "\n") . "\n];\n";
		}

	/** 'app' settings the installer does not manage, kept as they were (U1 decisions item 3). */
	private const APP_KEPT = ['error_pages', 'debug', 'extra_origins'];

	/** The theme a new site starts with, until its Owner chooses on Access > Look (LOOK Part 6b). */
	public const NEW_THEME = 'blue-fusion';

	/** Whole blocks the installer does not manage, kept as they were, in config.sample.php's order. */
	private const BLOCKS_KEPT = ['files', 'modules'];

	/** 64 lower-case hex digits (32 random bytes). */
	public static function isValidSecretKey(string $key): bool
		{
		return preg_match('/\A[0-9a-f]{64}\z/', $key) === 1;
		}

	public static function newSecretKey(): string
		{
		return bin2hex(random_bytes(32));
		}

	/**
	 * One top-level block, 4-space indented, nested arrays written out the
	 * same way. Values through var_export(), so any string is safe inside the
	 * file (quotes and backslashes escaped; no way to end the PHP string).
	 *
	 * @param array<string,mixed> $values
	 */
	private static function block(string $name, array $values, int $depth = 1): string
		{
		$pad  = str_repeat('    ', $depth);
		$out  = $pad . var_export($name, true) . " => [\n";
		$keys = array_map(static fn ($k): string => var_export((string) $k, true), array_keys($values));
		$wide = $keys === [] ? 0 : max(array_map('strlen', $keys));

		foreach ($values as $key => $value)
			{
			if (is_array($value))
				{
				$out .= rtrim(self::block((string) $key, $value, $depth + 1), "\n") . "\n";
				continue;
				}

			$k    = var_export((string) $key, true);
			$out .= $pad . '    ' . str_pad($k, $wide) . ' => ' . var_export($value, true) . ",\n";
			}

		return $out . $pad . '],' . ($depth === 1 ? "\n\n" : "\n");
		}

	/**
	 * @return array{ran:list<string>, platform:Platform}
	 */
	public function migrate(PDO $pdo): array
		{
		$platform = new Platform($pdo);
		$migrator = new Migrator($pdo, $platform);

		$ran = $migrator->run('core', $this->basePath . '/core/migrations');

		return ['ran' => $ran, 'platform' => $platform];
		}

	/**
	 * Creates the first account and its first user.
	 *
	 * Without an accounts row nothing can boot -- TenantContext has nothing to
	 * bind to -- so this is part of installation rather than a later step.
	 *
	 * B3: the account gets its starting roles and Limits; the first user is
	 * the Owner, holds the Admin site role and the Full Limit. All of it is
	 * logged with actor_label 'install', in the same transaction.
	 *
	 * $loginName must already be normalized and checked (LoginName). The
	 * contact address is stored unconfirmed; B2 sends the confirmation link.
	 */
	public function createAccountAndAdmin(
		PDO $pdo,
		string $accountName,
		string $timezone,
		string $loginName,
		string $displayName,
		string $password,
		?string $contactEmail,
	): int
		{
		$pdo->beginTransaction();

		try
			{
			$slug = $this->slugify($accountName) ?: 'main';

			$stmt = $pdo->prepare(
				'INSERT INTO `accounts` (`name`, `slug`, `timezone`, `locale`, `is_active`, `created_at`)
                 VALUES (:name, :slug, :tz, :locale, 1, NOW())'
			);
			$stmt->execute([
				'name'   => $accountName,
				'slug'   => $slug,
				'tz'     => $timezone,
				'locale' => 'en_US',
			]);

			$accountId = (int) $pdo->lastInsertId();

			$roles = StartingRoles::seed($pdo, $accountId, PermissionRegistry::core());

			$stmt = $pdo->prepare(
				'INSERT INTO `users`
                   (`account_id`, `login_name`, `display_name`, `password_hash`, `contact_email`,
                    `is_owner`, `limit_id`, `is_active`, `password_changed_at`, `created_at`)
                 VALUES (:aid, :login, :name, :hash, :contact, 1, :lim, 1, NOW(), NOW())'
			);
			$stmt->execute([
				'aid'     => $accountId,
				'login'   => $loginName,
				'name'    => $displayName,
				'hash'    => PasswordHasher::hash($password),
				'contact' => $contactEmail,
				'lim'     => $roles[StartingRoles::FULL_LIMIT],
			]);

			$userId = (int) $pdo->lastInsertId();

			$pdo->prepare(
				'INSERT INTO `user_site_roles` (`account_id`, `user_id`, `role_id`, `created_at`) VALUES (:aid, :uid, :rid, NOW())'
			)->execute(['aid' => $accountId, 'uid' => $userId, 'rid' => $roles['admin']]);

			$log = $pdo->prepare(
				"INSERT INTO `activity_log` (`account_id`, `actor_label`, `action`, `target_type`, `target_id`, `details`, `created_at`)
                 VALUES (:aid, 'install', :act, :ttype, :tid, :details, NOW())"
			);
			$log->execute([
				'aid'     => $accountId,
				'act'     => 'roles.seeded',
				'ttype'   => 'account',
				'tid'     => $accountId,
				'details' => json_encode(['roles' => array_keys($roles)], JSON_UNESCAPED_SLASHES),
			]);
			$log->execute([
				'aid'     => $accountId,
				'act'     => 'user.created',
				'ttype'   => 'user',
				'tid'     => $userId,
				'details' => json_encode(['owner' => true, 'site_roles' => ['admin'], 'limit' => StartingRoles::FULL_LIMIT], JSON_UNESCAPED_SLASHES),
			]);

			$pdo->commit();

			return $accountId;
			}
		catch (\Throwable $e)
			{
			$pdo->rollBack();
			throw $e;
			}
		}

	public function hasAccounts(PDO $pdo): bool
		{
		try
			{
			return (int) $pdo->query('SELECT COUNT(*) FROM `accounts`')->fetchColumn() > 0;
			}
		catch (\Throwable)
			{
			return false;
			}
		}

	private function slugify(string $value): string
		{
		$value = strtolower(trim($value));
		$value = preg_replace('/[^a-z0-9]+/', '-', $value) ?? '';
		return trim($value, '-');
		}
	}
