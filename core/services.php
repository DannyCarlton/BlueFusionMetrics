<?php
declare(strict_types=1);

/**
 * Service wiring: the single place that says how each shared tool is built.
 *
 * Returns a closure that registers everything on a fresh Container. Kept as a
 * returned closure (not top-level code) so a test can build an isolated
 * container without side effects, and so the file has no output of its own.
 *
 * Every registration is explicit -- no autowiring (D5 / A1 Q1). When a new
 * service is added in a later step (Router, Kernel, the renderer, repositories),
 * its registration goes here and nowhere else.
 *
 * Ids are class-name strings. Using the class name as the id keeps the wiring
 * readable and means a typo is a visibly wrong class name, not a silent miss.
 */

use Bfm\Core\Auth\AccountService;
use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\ContactMail;
use Bfm\Core\Auth\ContactService;
use Bfm\Core\Auth\CredentialStore;
use Bfm\Core\Auth\CsrfMiddleware;
use Bfm\Core\Auth\CurrentUser;
use Bfm\Core\Auth\EmailTokens;
use Bfm\Core\Auth\LoginService;
use Bfm\Core\Auth\LoginThrottle;
use Bfm\Core\Auth\Passkey\PasskeyChallenges;
use Bfm\Core\Auth\Passkey\PasskeyService;
use Bfm\Core\Auth\Passkey\PasskeyStore;
use Bfm\Core\Auth\PasswordPolicy;
use Bfm\Core\Auth\PasswordResetService;
use Bfm\Core\Auth\RequireLogin;
use Bfm\Core\Auth\ResetRequests;
use Bfm\Core\Auth\SecurityNotices;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionMiddleware;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Comments\CommentKinds;
use Bfm\Core\Comments\CommentPurger;
use Bfm\Core\Comments\CommentService;
use Bfm\Core\Comments\CommentStore;
use Bfm\Core\Comments\MentionStore;
use Bfm\Core\Comments\SeenStore;
use Bfm\Core\Comments\VersionStore;
use Bfm\Core\Container;
use Bfm\Core\Cron\CleanupJob;
use Bfm\Core\Cron\CronConfig;
use Bfm\Core\Cron\CronTrigger;
use Bfm\Core\Cron\JobRegistry;
use Bfm\Core\Cron\MailJob;
use Bfm\Core\Cron\Runner;
use Bfm\Core\Db\Connection;
use Bfm\Core\Db\Platform;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Deps;
use Bfm\Core\Discussions\DiscussionService;
use Bfm\Core\Discussions\DiscussionStore;
use Bfm\Core\Files\FileKinds;
use Bfm\Core\Files\FileKindStore;
use Bfm\Core\Files\FileLinkAttempts;
use Bfm\Core\Files\FileLinkService;
use Bfm\Core\Files\FileLinkStore;
use Bfm\Core\Files\FileSaver;
use Bfm\Core\Files\FileService;
use Bfm\Core\Files\FilesConfig;
use Bfm\Core\Files\FileStorage;
use Bfm\Core\Files\FileStore;
use Bfm\Core\Files\FileVersionStore;
use Bfm\Core\Files\FolderStore;
use Bfm\Core\Files\StoredFileStore;
use Bfm\Core\Items\AssigneeStore;
use Bfm\Core\Items\ItemPurger;
use Bfm\Core\Items\ItemService;
use Bfm\Core\Items\ItemStore;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\AccessReport;
use Bfm\Core\Permissions\ActingForService;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\PermissionRegistry;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\RoleService;
use Bfm\Core\Permissions\RoleStore;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Permissions\UserLinkStore;
use Bfm\Core\Projects\MembershipService;
use Bfm\Core\Projects\MembershipStore;
use Bfm\Core\Projects\ProjectLevelStore;
use Bfm\Core\Projects\ProjectPurger;
use Bfm\Core\Projects\ProjectService;
use Bfm\Core\Projects\ProjectStatusStore;
use Bfm\Core\Projects\ProjectStore;
use Bfm\Core\Projects\ProjectVisitStore;
use Bfm\Core\Settings\Settings;
use Bfm\Core\Settings\SettingsService;
use Bfm\Core\Settings\SettingsStore;
use Bfm\Core\Tags\TagKinds;
use Bfm\Core\Tags\TagService;
use Bfm\Core\Tags\TagStore;
use Bfm\Core\Http\AllowedOrigins;
use Bfm\Core\Http\BasePath;
use Bfm\Core\Http\PostSizeGuard;
use Bfm\Core\Http\SecurityHeaders;
use Bfm\Core\Error\ErrorHandler;
use Bfm\Core\Error\Logger;
use Bfm\Core\Mail\MailConfig;
use Bfm\Core\Mail\Mailer;
use Bfm\Core\Mail\MailQueue;
use Bfm\Core\Template\Compiler;
use Bfm\Core\Template\Engine;
use Bfm\Core\Template\ThemeAssets;
use Bfm\Core\Template\ThemeResolver;

/**
 * @param array<string,mixed> $config the loaded config/config.php
 * @return \Closure(Container): void
 */
return static function (array $config): \Closure
	{
	return static function (Container $c) use ($config): void
		{

		// --- configuration, available to any factory below -------------------
		$c->value('config', $config);

		// C6 Part 3: the "Stop these emails" signer, from app.secret_key; null
		// on a site without a usable key (the installer makes one), so a page
		// never fails to build over it. Only stop links need it.
		$stopLinks = static function () use ($config): ?\Bfm\Core\Notify\StopLinks
			{
			$key = (string) ($config['app']['secret_key'] ?? '');

			return preg_match('/\A[0-9a-f]{64}\z/', $key) === 1 ? new \Bfm\Core\Notify\StopLinks($key) : null;
			};

		$basePath = \dirname(__DIR__);       // .../BlueFusionMetrics.com
		$c->value('basePath', $basePath);

		// --- logger ----------------------------------------------------------
		$c->shared(Logger::class, static function () use ($basePath): Logger
			{
			return new Logger($basePath . '/storage/logs');
			});

		// --- error handler ---------------------------------------------------
		// viewerIsLocal is decided here, from the request, once. debug comes
		// from config. Both feed the Q12 gate on who sees error detail.
		$c->shared(ErrorHandler::class, static function (Container $c) use ($config): ErrorHandler
			{
			$debug = (bool) ($config['app']['debug'] ?? false);
			$ip    = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
			$local = \in_array($ip, ['127.0.0.1', '::1'], true);

			// The install's folder, for a redirecting exception (Q-S2 A). Never
			// throws here: this handler must build even from a bad config;
			// index.php checks app.url properly once the handler is on.
			$base = BasePath::fromAppUrlOrRoot((string) ($config['app']['url'] ?? ''));

			return new ErrorHandler($c->get(Logger::class), $debug, $local, $base);
			});

		// --- database connection (lazy: not opened until first get) ----------
		$c->shared(Connection::class, static function () use ($config): Connection
			{
			return new Connection(
				host:     (string) $config['db']['host'],
				database: (string) $config['db']['database'],
				username: (string) $config['db']['username'],
				password: (string) $config['db']['password'],
				port:     (int) $config['db']['port'],
			);
			});

		// The PDO itself, for the machinery that legitimately needs it
		// (Platform, and later the repositories). NOTE: this id is never placed
		// on Deps, so it never reaches a page function.
		$c->shared(\PDO::class, static function (Container $c): \PDO
			{
			return $c->get(Connection::class)->pdo();
			});

		// --- platform (server + collation detection) -------------------------
		$c->shared(Platform::class, static function (Container $c): Platform
			{
			return new Platform($c->get(\PDO::class));
			});

		// --- tenant context (bound per request by AccountResolver, step 6) ---
		$c->shared(TenantContext::class, static function (): TenantContext
			{
			return new TenantContext();
			});

		// --- login and sessions (B1) ------------------------------------------
		// C8 (Q16 A): AuthConfig comes from the account's settings (the Logins
		// tab). Every request binds the account before the middleware runs.
		// With no account bound (a self-test's container, http-selftest's
		// logged-out middleware) it is the built-in values, as config.php
		// without an 'auth' block gave before C8. That cannot act on an
		// account with the wrong values: everything that uses AuthConfig
		// reads or writes account rows, which refuse without a bound account.
		// factory(), not shared(): a value made before the account was bound
		// is never handed out after it is. config.php's 'auth' block is no
		// longer read; while one is still there, the log says so at most
		// once a day (a marker file's date), so nobody edits it and wonders.
		// SessionContext is filled by
		// SessionMiddleware, once per request (one container per request, so
		// shared() is per request). SessionStore is machinery: it is never
		// placed on Deps, only SessionContext's read-only view of the user is.
		$c->factory(AuthConfig::class, static function (Container $c) use ($config, $basePath): AuthConfig
			{
			if (!$c->get(TenantContext::class)->isBound())
				{
				return AuthConfig::fromConfig([]);
				}

			if (AuthConfig::configBlockPresent($config))
				{
				$mark = $basePath . '/storage/cache/auth-block-warned';

				if (!is_file($mark) || (int) @filemtime($mark) < time() - 86400)
					{
					@touch($mark);
					$c->get(Logger::class)->log('warning', "config.php still has an 'auth' block. It is no longer read: login lengths and lockouts are set on Access > Logins. The block can be deleted.");
					}
				}

			return AuthConfig::fromSettings($c->get(Settings::class));
			});

		$c->shared(SessionContext::class, static function (): SessionContext
			{
			return new SessionContext();
			});

		$c->shared(SessionStore::class, static function (Container $c): SessionStore
			{
			return new SessionStore(
				$c->get(\PDO::class),
				$c->get(TenantContext::class),
				$c->get(AuthConfig::class),
			);
			});

		// Login (step 5). CredentialStore and LoginThrottle are machinery;
		// LoginService is what the login and logout pages get, via Deps::auth().
		$c->shared(CredentialStore::class, static function (Container $c): CredentialStore
			{
			return new CredentialStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(LoginThrottle::class, static function (Container $c): LoginThrottle
			{
			$throttle = new LoginThrottle(
				$c->get(\PDO::class),
				$c->get(TenantContext::class),
				$c->get(AuthConfig::class),
			);

			// C6 section 9: "Your login name was locked", once per lockout.
			// Built only when a lock starts; a notice that fails is logged,
			// never allowed to break the login page refusing the attempt.
			$throttle->onLockout(static function (string $name, ?string $ip, int $minutes) use ($c): void
				{
				try
					{
					$c->get(SecurityNotices::class)->lockedOut($name, $ip, $minutes);
					}
				catch (\Throwable $e)
					{
					$c->get(Logger::class)->logThrowable('error', $e, 'Lockout notice could not be made.');
					}
				});

			return $throttle;
			});

		$c->shared(LoginService::class, static function (Container $c): LoginService
			{
			return new LoginService(
				$c->get(CredentialStore::class),
				$c->get(LoginThrottle::class),
				$c->get(SessionStore::class),
				$c->get(SessionContext::class),
				$c->get(AuthConfig::class),
				// C8 (Q17 A): the new-browser warning.
				$c->get(\Bfm\Core\Auth\NewBrowserCheck::class),
			);
			});

		// C8 (Q17 A, section 8): the browsers each person has logged in from,
		// and the warning about a new one, for every way of logging in
		// (password, passkey, invitation). Machinery: never on Deps.
		$c->shared(\Bfm\Core\Auth\KnownBrowsers::class, static function (Container $c): \Bfm\Core\Auth\KnownBrowsers
			{
			return new \Bfm\Core\Auth\KnownBrowsers($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(\Bfm\Core\Auth\NewBrowserCheck::class, static function (Container $c): \Bfm\Core\Auth\NewBrowserCheck
			{
			return new \Bfm\Core\Auth\NewBrowserCheck(
				$c->get(\Bfm\Core\Auth\KnownBrowsers::class),
				$c->get(SecurityNotices::class),
				$c->get(Logger::class),
			);
			});

		// Account pages (step 6), via Deps::account(). The site's host name is
		// one of the things a new password must not be built from; it comes
		// from app.url, never the request's Host header.
		$c->shared(AccountService::class, static function (Container $c) use ($config): AccountService
			{
			return new AccountService(
				$c->get(CredentialStore::class),
				$c->get(SessionStore::class),
				$c->get(LoginThrottle::class),
				$c->get(SessionContext::class),
				$c->get(LoginService::class),
				$c->get(AuthConfig::class),
				new PasswordPolicy(),
				(string) parse_url((string) ($config['app']['url'] ?? ''), PHP_URL_HOST),
				$c->get(ResetRequests::class),
				$c->get(SecurityNotices::class),
				$c->get(Permissions::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
				$c->get(EmailTokens::class),
			);
			});

		// Passkeys (B1 Part 2). The two stores are machinery; PasskeyService
		// is what the passkey pages get, via Deps::passkeys() (step 10).
		$c->shared(PasskeyStore::class, static function (Container $c): PasskeyStore
			{
			return new PasskeyStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(PasskeyChallenges::class, static function (Container $c): PasskeyChallenges
			{
			return new PasskeyChallenges($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(PasskeyService::class, static function (Container $c): PasskeyService
			{
			return new PasskeyService(
				$c->get(PasskeyStore::class),
				$c->get(PasskeyChallenges::class),
				$c->get(SessionStore::class),
				$c->get(SessionContext::class),
				$c->get(CredentialStore::class),
				$c->get(LoginThrottle::class),
				$c->get(AllowedOrigins::class),
				$c->get(AuthConfig::class),
				$c->get(Logger::class),
				$c->get(SecurityNotices::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
				// C8 (Q17 A): the new-browser warning.
				$c->get(\Bfm\Core\Auth\NewBrowserCheck::class),
			);
			});

		// The origins form posts (and, in Part 2, passkeys) are accepted from:
		// app.url's, plus the dev-only app.extra_origins. A bad entry stops the
		// boot with a message naming it.
		$c->shared(AllowedOrigins::class, static function () use ($config): AllowedOrigins
			{
			return AllowedOrigins::fromConfig($config);
			});

		// --- middleware ------------------------------------------------------
		// Global order is set in core/middleware.php; RequireLogin is attached
		// to route groups in core/routes.php.
		$c->shared(SecurityHeaders::class, static function (): SecurityHeaders
			{
			return new SecurityHeaders();
			});

		$c->shared(PostSizeGuard::class, static function (): PostSizeGuard
			{
			return new PostSizeGuard();
			});

		$c->shared(SessionMiddleware::class, static function (Container $c): SessionMiddleware
			{
			return new SessionMiddleware(
				$c->get(SessionStore::class),
				$c->get(SessionContext::class),
			);
			});

		$c->shared(CsrfMiddleware::class, static function (Container $c): CsrfMiddleware
			{
			return new CsrfMiddleware(
				$c->get(SessionContext::class),
				$c->get(AllowedOrigins::class),
			);
			});

		$c->shared(RequireLogin::class, static function (Container $c): RequireLogin
			{
			return new RequireLogin($c->get(SessionContext::class));
			});

		// --- templates (A2) ---------------------------------------------------
		// The resolver walks the D8 chain for the configured theme; the engine
		// compiles .tpl files into storage/cache/templates and runs them. The
		// engine holds no database handle, so it is safe to hand to pages.
		// M3 Part 6a (Q7 A): the active theme is the account's choice on
		// Access > Look (Settings\ThemeChoice), else config.php's 'theme'.
		// Asked on first use, once the request's account is known; never
		// breaks a page (a faulty or missing choice reads as the default).
		$c->shared(\Bfm\Core\Settings\ThemeChoice::class, static function (Container $c) use ($config, $basePath): \Bfm\Core\Settings\ThemeChoice
			{
			return new \Bfm\Core\Settings\ThemeChoice(
				$c->get(SettingsStore::class),
				$c->get(TenantContext::class),
				$basePath,
				(string) ($config['app']['theme'] ?? 'default'),
				bfm_core_version(),
				$c->get(Logger::class),
				);
			});

		$c->shared(ThemeResolver::class, static function (Container $c) use ($config, $basePath): ThemeResolver
			{
			return new ThemeResolver($basePath, static function () use ($c, $config): string
				{
				try
					{
					return $c->get(\Bfm\Core\Settings\ThemeChoice::class)->active();
					}
				catch (\Throwable)
					{
					// No database (an error page at boot): config.php's theme.
					$t = (string) ($config['app']['theme'] ?? 'default');

					return \Bfm\Core\Template\TemplateName::isThemeName($t) ? $t : 'default';
					}
				});
			});

		// M3 Part 1 (Q6 A): the stylesheets and scripts every page loads, read
		// from the default theme's theme.json and then the active theme's. A
		// faulty active theme is logged and left out; a faulty default stops
		// the page (ThemeAssets).
		$c->shared(ThemeAssets::class, static function (Container $c) use ($basePath): ThemeAssets
			{
			return new ThemeAssets(
				$basePath,
				static fn (): string => $c->get(ThemeResolver::class)->activeTheme(),
				bfm_core_version(),
				static function (string $message) use ($c): void
					{
					$c->get(Logger::class)->log('warning', $message);
					},
			);
			});

		$c->shared(Compiler::class, static function (): Compiler
			{
			return new Compiler();
			});

		$c->shared(Engine::class, static function (Container $c) use ($basePath, $config): Engine
			{
			$engine = new Engine(
				$c->get(ThemeResolver::class),
				$c->get(Compiler::class),
				$basePath . '/storage/cache/templates',
			);

			// B1 step 5. The layout shows who is logged in. Error pages can be
			// rendered before SessionMiddleware has run (no database, say), so
			// an unresolved session reads as "nobody" here instead of throwing.
			$engine->share('currentUser', static function () use ($c): ?CurrentUser
				{
				$session = $c->get(SessionContext::class);
				return $session->isResolved() ? $session->user() : null;
				});

			// B3: whether the account pages show "Locked-out users". Decided by
			// Permissions (security.manage), never by a template reading a role
			// or the Owner flag. Nobody before the session middleware has run
			// (error pages, mail rendered by cron).
			$engine->share('canSecurity', static function () use ($c): bool
				{
				$session = $c->get(SessionContext::class);

				return $session->isResolved()
					&& $session->user() !== null
					&& $c->get(Permissions::class)->can('security.manage');
				});

			// B3 Part 2: whether the admin tabs show "Roles" (roles.manage).
			// Hiding the tab is a courtesy; the pages refuse anyone else.
			$engine->share('canRoles', static function () use ($c): bool
				{
				$session = $c->get(SessionContext::class);

				return $session->isResolved()
					&& $session->user() !== null
					&& $c->get(Permissions::class)->can('roles.manage');
				});

			// C1 P-2 B: whether the admin tabs show "Settings" (settings.manage).
			$engine->share('canSettings', static function () use ($c): bool
				{
				$session = $c->get(SessionContext::class);

				return $session->isResolved()
					&& $session->user() !== null
					&& $c->get(Permissions::class)->can('settings.manage');
				});

			// M3 Part 6a (Q7 A): whether the Access menu shows "Look": an Owner
			// of this account, not acting for anyone (LookService). False on any
			// fault: a menu link must never break a page.
			$engine->share('canLook', static function () use ($c): bool
				{
				try
					{
					return $c->get(\Bfm\Core\Settings\LookService::class)->mayUse();
					}
				catch (\Throwable)
					{
					return false;
					}
				});

			// C8 (Q19 A): the site's name in the top bar, from the accounts row
			// (the General tab). Before the account is bound (an error page at
			// boot), or if the row cannot be read, the package's own name.
			// Not "siteName": mail templates are given that as data by
			// MailComposer, and the engine refuses data under a shared name.
			$engine->share('siteBarName', static function () use ($c): string
				{
				if (!$c->get(TenantContext::class)->isBound())
					{
					return 'BlueFusionMetrics';
					}

				try
					{
					return $c->get(\Bfm\Core\Settings\AccountSettingsService::class)->siteName();
					}
				catch (\Throwable)
					{
					return 'BlueFusionMetrics';
					}
				});

			// M3 Part 6b (Q8 A): the account's logo in the top bar, before the
			// site's name: ['src' (from the install's root), 'width',
			// 'height'], or null. Null before the account is bound and on any
			// fault: a top bar must never break a page.
			$engine->share('siteLogo', static function () use ($c): ?array
				{
				if (!$c->get(TenantContext::class)->isBound())
					{
					return null;
					}

				try
					{
					return $c->get(\Bfm\Core\Settings\SiteLogo::class)->forPage();
					}
				catch (\Throwable)
					{
					return null;
					}
				});

			// C8: whether the admin tabs show "People" (users.manage).
			$engine->share('canPeople', static function () use ($c): bool
				{
				$session = $c->get(SessionContext::class);

				return $session->isResolved()
					&& $session->user() !== null
					&& $c->get(Permissions::class)->can('users.manage');
				});

			// M1 Part 5 step 12 (P5-Q5 A): whether the admin tabs show
			// "Modules": an Owner of the first account, not acting for anyone.
			$engine->share('canModules', static function () use ($c): bool
				{
				try
					{
					return $c->get(\Bfm\Core\Modules\ModuleAdminService::class)->mayUse();
					}
				catch (\Throwable)
					{
					return false;
					}
				});

			// UPD Part 2: whether the admin tabs show "Updates": the same rule.
			$engine->share('canUpdates', static function () use ($c): bool
				{
				try
					{
					return $c->get(\Bfm\Core\Modules\ModuleAdminService::class)->mayUse();
					}
				catch (\Throwable)
					{
					return false;
					}
				});

			// M1 Part 6 step 13 (P6-Q2 A): whether the admin tabs show "Module
			// settings": settings.manage, and a module on for this account has
			// a setting. False on any fault: a tab must never break a page.
			$engine->share('canModuleSettings', static function () use ($c): bool
				{
				$session = $c->get(SessionContext::class);

				if (!$session->isResolved() || $session->user() === null || !$c->get(Permissions::class)->can('settings.manage'))
					{
					return false;
					}

				try
					{
					return $c->get(\Bfm\Core\Modules\ModuleSettingsService::class)->any();
					}
				catch (\Throwable)
					{
					return false;
					}
				});

			// C5 Q8 B: whether the admin tabs show "Site log" (log.view).
			$engine->share('canLog', static function () use ($c): bool
				{
				$session = $c->get(SessionContext::class);

				return $session->isResolved()
					&& $session->user() !== null
					&& $c->get(Permissions::class)->can('log.view');
				});

			// B3 step 13 (P-3 A): whom the logged-in person is acting for, for
			// the banner on every page, or null. And whether they may act for
			// anyone at all, for the account tab.
			$engine->share('actingFor', static function () use ($c): ?array
				{
				$session = $c->get(SessionContext::class);

				if (!$session->isResolved() || $session->user() === null)
					{
					return null;
					}

				return $c->get(ActingForService::class)->current();
				});

			// C6 Part 2: the unread count in the top bar, one indexed count
			// per page; 0 for a visitor and before the session is known.
			$engine->share('notifyCount', static function () use ($c): int
				{
				$session = $c->get(SessionContext::class);

				if (!$session->isResolved() || $session->user() === null)
					{
					return 0;
					}

				return $c->get(\Bfm\Core\Notify\NotificationService::class)->unreadCount();
				});

			// C7 Q11 A: the top bar's search box. On a project's pages (any
			// address under /projects/{id}) it carries that project, when the
			// person may see it, so it searches the project and its
			// sub-projects; elsewhere, everything. Null for a visitor.
			$searchBase = BasePath::fromAppUrl((string) ($config['app']['url'] ?? ''));
			$engine->share('searchBox', static function () use ($c, $searchBase): ?array
				{
				$session = $c->get(SessionContext::class);

				if (!$session->isResolved() || $session->user() === null)
					{
					return null;
					}

				$id = \Bfm\Core\Search\SearchService::projectInPath((string) ($_SERVER['REQUEST_URI'] ?? ''), $searchBase);

				return ['project' => $id === null ? null : $c->get(\Bfm\Core\Search\SearchService::class)->boxProject($id)];
				});

			$engine->share('canActFor', static function () use ($c): bool
				{
				$session = $c->get(SessionContext::class);

				return $session->isResolved()
					&& $session->user() !== null
					&& $c->get(ActingForService::class)->choices() !== [];
				});

			// The form secret for @csrf and @csrfmeta, from SessionContext.
			$engine->setFormSecretSource(
				static fn (): string => $c->get(SessionContext::class)->formSecret(),
				static function () use ($c): ?string
					{
					$session = $c->get(SessionContext::class);
					return $session->isResolved() ? $session->csrfSecret() : null;
					},
			);

			// M1 Part 4 (P4 correction 1): @plugins draws what modules add to a
			// named point. ModulePoints is built only when a template reaches
			// an @plugins, and loads the sheet engine only when a module is on.
			$engine->setPluginSource(
				static fn (string $point, array $records): string => $c->get(\Bfm\Core\Modules\ModulePoints::class)->fire($point, $records),
			);

			// B2 step 5: the layout loads cron.js only when pages trigger BFM
			// Cron ('bfm' mode); in 'server' mode it would only fetch a 404.
			$engine->share('cronPoll', static fn (): bool => $c->get(CronConfig::class)->pagesTrigger());

			// Q-S2 A: the install's folder ('' at a host's root). Every address
			// in a template starts with it: href="{{ $base }}/login".
			$base = BasePath::fromAppUrl((string) ($config['app']['url'] ?? ''));
			$engine->share('base', static fn (): string => $base);

			// U1 Part 1d (U1-Q7 A): the top bar's Help link, to the page's own topic. The help home on any fault:
			// the link must never break a page.
			$engine->share('helpHref', static function () use ($c, $base): string
				{
				try
					{
					return $c->get(\Bfm\Core\Help\HelpService::class)->linkFor();
					}
				catch (\Throwable)
					{
					return $base . '/help';
					}
				});


			// T1 Part 3: the route the page answers, handed to tour.js on its script tag (data-page), so a
			// tour step knows its page. '' when none matched (an error page).
			$engine->share('pageName', static fn (): string => (string) ($c->get(\Bfm\Core\Http\CurrentRoute::class)->name() ?? ''));
			// T1 (Danny 12-15): the tour's switch and its script (HelpService::tourReady()); false on any fault.
			$engine->share('tourOn', static function () use ($c): bool
				{
				try
					{
					return $c->get(\Bfm\Core\Help\HelpService::class)->tourReady();
					}
				catch (\Throwable)
					{
					return false;
					}
				});

			// M3 Part 1 (Q6 A): layout.tpl prints these instead of naming a
			// theme's folder (template-check rule 11). $themeStyles and
			// $themeScripts: the default theme's files, then the active
			// theme's. $coreAssets: where core's own scripts are (cron.js,
			// switcher.js, notifications.js), loaded by the layout on conditions.
			// M3 Part 6c (Q8 A): the account's accent color, as one more
			// stylesheet at the end of the list, so it loads after the theme's
			// and wins; none when there is none, before the account is bound,
			// or on any fault (a page must never break over it).
			$engine->share('themeStyles', static function () use ($c, $base): array
				{
				$styles = $c->get(ThemeAssets::class)->urls($base)['styles'];

				// LOOK Part 6e: not on the Look tab while another theme is in use, nor on a sample of a theme.
				if ($c->get(TenantContext::class)->isBound() && !$c->get(ThemeAssets::class)->plain())
					{
					try
						{
						// LOOK Part 6c: a theme with the menu at the left takes four colors in place of the one (never both).
						$accent = $c->get(\Bfm\Core\Settings\SiteColors::class)->forPage() ?? $c->get(\Bfm\Core\Settings\SiteAccent::class)->forPage();
						}
					catch (\Throwable)
						{
						$accent = null;
						}

					if ($accent !== null)
						{
						$styles[] = $base . '/' . $accent;
						}
					}

				return $styles;
				});
			// LOOK Part 3: the arrangement the theme in use asks for ("top" or
			// "side"), which layout.tpl draws its frame from; "top" on any fault.
			$engine->share('arrangement', static function () use ($c): string
				{
				try
					{
					return $c->get(ThemeAssets::class)->arrangement();
					}
				catch (\Throwable)
					{
					return \Bfm\Core\Template\ThemeManifest::ARRANGEMENTS[0];
					}
				});

			// LOOK Part 6b (LOOK-Q22 A): how the theme in use starts for a visitor
			// and for anyone who has not chosen Light or dark; null: as their
			// device is set, also on any fault.
			$engine->share('startLook', static function () use ($c): ?string
				{
				try
					{
					return $c->get(ThemeAssets::class)->startLook();
					}
				catch (\Throwable)
					{
					return null;
					}
				});

			// LOOK Part 3 and 6a: what the side menu shows beside its fixed
			// links: the projects opened last, how many there are, the person's
			// next item due; and whether they hid the menu in this browser and
			// what they folded (menu.js keeps both in cookies of its own, so the
			// page is drawn right at once). Null in the "top" arrangement and
			// for a visitor; each left out on a fault: a menu must never break a page.
			$engine->share('sideMenu', static function () use ($c): ?array
				{
				$session = $c->get(SessionContext::class);

				try
					{
					if (!$session->isResolved() || $session->user() === null || $c->get(ThemeAssets::class)->arrangement() !== 'side')
						{
						return null;
						}
					}
				catch (\Throwable)
					{
					return null;
					}

				$read = static function (\Closure $what, mixed $else) use ($c): mixed
					{
					try
						{
						return $what();
						}
					catch (\Throwable $e)
						{
						$c->get(Logger::class)->log('warning', 'A part of the side menu could not be read.', ['error' => $e->getMessage()]);

						return $else;
						}
					};

				// "work0.access1": the parts whose fold differs from how they start, 1 open and 0 shut. Anything else is not read.
				$folds = [];

				if (is_string($_COOKIE['bfm_fold'] ?? null) && preg_match('/\A(?:(?:work|site|projects|access)[01](?:\.|\z)){1,4}\z/', $_COOKIE['bfm_fold']) === 1)
					{
					foreach (explode('.', $_COOKIE['bfm_fold']) as $f)
						{
						$folds[substr($f, 0, -1)] = str_ends_with($f, '1');
						}
					}

				return [
					'opened'   => $read(static fn (): array => $c->get(ProjectService::class)->openedLast(), []),
					'projects' => $read(static fn (): int => $c->get(ProjectService::class)->shownCount(), 0),
					'next'     => $read(static fn (): ?array => $c->get(\Bfm\Core\Items\ItemService::class)->nextDue(), null),
					'folds'    => $folds,
					'hidden'   => ($_COOKIE['bfm_menu'] ?? '') === 'hidden',
					];
				});
			// LOOK Part 5: the numbers beside a project's title. A function, so
			// nothing is counted until projects/head asks, which it does only in
			// the "side" arrangement; no numbers on any fault.
			$engine->share('projectNumbers', static fn (): \Closure => static function (int $projectId) use ($c): ?array
				{
				try
					{
					return $c->get(\Bfm\Core\Items\ItemService::class)->titleNumbers($projectId);
					}
				catch (\Throwable $e)
					{
					$c->get(Logger::class)->log('warning', 'The numbers beside a title could not be read.', ['error' => $e->getMessage()]);

					return null;
					}
				});
			$engine->share('themeScripts', static fn (): array => $c->get(ThemeAssets::class)->urls($base)['scripts']);
			$engine->share('coreAssets', static fn (): string => ThemeAssets::coreAssets($base));

			// M3 Part 5d (Q13 A): @icon's sprite, in the default theme's public
			// folder with Bootstrap's own files (with its mark since U1 Part 0a).
			$engine->setIconSprite(ThemeAssets::asset($base, \Bfm\Core\Template\Icons::SPRITE));

			// M1 Part 14 step 24b: bfm_label() asks this request's Words. Made
			// here, with the templates that call it; it reads nothing until a
			// word is asked for.
			\Bfm\Core\Words\Words::activate($c->get(\Bfm\Core\Words\Words::class));

			return $engine;
			});

		// --- modules (M1) ----------------------------------------------------
		// Where module folders live: modules/, beside core/ and outside
		// public/. A value of its own so bin/m1-selftest.php can point the
		// registry at tests/modules/ before it is built.
		$c->value('modules.dir', $basePath . '/modules');

		// Which modules the site has and which are drawn for this account
		// (Part 5 step 11). Machinery: never on Deps. One a request, so its
		// one query and its faults are this request's. Part 6 step 15
		// (correction 10): config.php 'modules' => ['load' => false] draws no
		// module at all; a value other than true or false stops here, naming
		// the key. A value of its own so the self-test can turn it off.
		$c->shared('modules.load', static fn (): bool => \Bfm\Core\Modules\ModuleRegistry::loadSwitch($config));

		// U1 Part 1d: the route this request matched, set by the Kernel; the layout's Help link reads it.
		$c->shared(\Bfm\Core\Http\CurrentRoute::class, static fn (): \Bfm\Core\Http\CurrentRoute => new \Bfm\Core\Http\CurrentRoute());

		// U1 Part 1 (U1-QUESTIONS-PROPOSED.md, Answers): the user guide, core's help/ and each drawn module's.
		$c->shared(\Bfm\Core\Help\HelpService::class, static function (Container $c) use ($basePath, $config): \Bfm\Core\Help\HelpService
			{
			return new \Bfm\Core\Help\HelpService(
				$basePath,
				BasePath::fromAppUrl((string) ($config['app']['url'] ?? '')),
				static function () use ($c): ?int
					{
					$session = $c->get(SessionContext::class);

					return $session->isResolved() ? $session->user()?->id : null;
					},
				$c->get(Permissions::class),
				$c->get(\Bfm\Core\Modules\ModuleRegistry::class),
				$c->get(\Bfm\Core\Http\CurrentRoute::class),
				);
			});

		$c->shared(\Bfm\Core\Modules\ModuleRegistry::class, static function (Container $c) use ($basePath): \Bfm\Core\Modules\ModuleRegistry
			{
			return new \Bfm\Core\Modules\ModuleRegistry(
				(string) $c->get('modules.dir'),
				static fn (): \PDO => $c->get(\PDO::class),
				$c->get(TenantContext::class),
				$c->get(Logger::class),
				bfm_core_version(),
				$basePath . '/storage/cache/sheets',
				$basePath,
				(bool) $c->get('modules.load'),
				);
			});

		// Faults while drawing, counted on each module's row for the Modules
		// page (Part 6 step 15; correction 9, P6-Q4 A). Written once a request
		// per module, after the page is sent. Machinery: never on Deps.
		$c->shared(\Bfm\Core\Modules\ModuleFaults::class, static function (Container $c): \Bfm\Core\Modules\ModuleFaults
			{
			return new \Bfm\Core\Modules\ModuleFaults(static fn (): \PDO => $c->get(\PDO::class), $c->get(Logger::class));
			});

		// The modules drawn for this account, in the order they need each
		// other: [['id' => 'osh', 'dir' => .../modules/osh, 'version' => ...,
		// 'settings' => [name => value]], ...]. From ModuleRegistry since Part 5
		// step 11 (it was empty in Part 4, P4-Q2 A). bin/m1-selftest.php still
		// sets it directly for the shape checks.
		$c->shared('modules.drawn', static fn (Container $c): array => $c->get(\Bfm\Core\Modules\ModuleRegistry::class)->drawn());

		// Project kinds (M1 Part 13 step 23b): the kinds of the modules on for
		// this account, every ready module's, and the projects that carry them.
		// Machinery: never on Deps; ProjectService and the Modules page ask it.
		$c->shared(\Bfm\Core\Modules\ModuleKinds::class, static function (Container $c): \Bfm\Core\Modules\ModuleKinds
			{
			return new \Bfm\Core\Modules\ModuleKinds(
				$c->get(\Bfm\Core\Modules\ModuleRegistry::class),
				static fn (): \PDO => $c->get(\PDO::class),
				$c->get(TenantContext::class),
				);
			});

		// The site's words (M1 Part 14 step 24b; P14-Q1, Q2, Q4, Q7 A): what
		// bfm_label() and a sheet's $words print. The account's rows read once a
		// request; a kind's words from ModuleKinds::on() (only kinds on here).
		// Machinery: never on Deps. A module list that cannot be read gives no
		// kinds (plain words), never a broken page.
		$c->shared(\Bfm\Core\Words\Words::class, static function (Container $c): \Bfm\Core\Words\Words
			{
			return new \Bfm\Core\Words\Words(
				static fn (): \PDO => $c->get(\PDO::class),
				$c->get(TenantContext::class),
				static function () use ($c): array
					{
					try
						{
						return $c->get(\Bfm\Core\Modules\ModuleKinds::class)->on();
						}
					catch (\Throwable)
						{
						return [];
						}
					},
				);
			});

		// The Words tab (Part 14 step 24b, P14-Q7 A): Deps::words().
		// settings.manage, checked on every read and save; each change logged.
		$c->shared(\Bfm\Core\Words\WordsService::class, static function (Container $c): \Bfm\Core\Words\WordsService
			{
			return new \Bfm\Core\Words\WordsService(
				$c->get(Permissions::class),
				$c->get(\Bfm\Core\Words\Words::class),
				static fn (): \PDO => $c->get(\PDO::class),
				$c->get(TenantContext::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
				);
			});

		// The Modules page (Part 5 step 12): Deps::modules(). Owners of the
		// first account only (it checks, 404 for anyone else); every change
		// takes the site's module lock and is logged.
		$c->shared(\Bfm\Core\Modules\ModuleAdminService::class, static function (Container $c) use ($basePath): \Bfm\Core\Modules\ModuleAdminService
			{
			return new \Bfm\Core\Modules\ModuleAdminService(
				$c->get(\Bfm\Core\Modules\ModuleRegistry::class),
				static fn (): \PDO => $c->get(\PDO::class),
				$c->get(TenantContext::class),
				$c->get(Permissions::class),
				$c->get(PermissionEngine::class),
				$c->get(SessionContext::class),
				$c->get(LoginThrottle::class),
				$c->get(CredentialStore::class),
				$c->get(ActivityLog::class),
				$c->get(Logger::class),
				$c->get(Platform::class),
				$basePath,
				bfm_core_version(),
				static fn (): int => (int) $c->get(\PDO::class)->query('SELECT MIN(`id`) FROM `accounts`')->fetchColumn(),
				// Part 6 step 14: the points the active theme fires, for "Additions
				// nobody can see" (the template check's own reader).
				static fn (): array => array_keys(\Bfm\Core\Template\TemplatePoints::fired(
					$basePath, $c->get(ThemeResolver::class)->activeTheme())),
				// Part 10b step 20b: an update that changes how a table is searched
				// marks its kind for every account; one no longer searched loses its rows.
				static function (array $mark, array $gone) use ($c): void
					{
					$sweep = $c->get(\Bfm\Core\Search\SearchSweep::class);
					$sweep->markKinds($mark);
					$sweep->forgetKinds($gone);
					},
				// Part 13 step 23b: projects on the site of each of a module's kinds,
				// so an update or an accept cannot take back a kind still in use.
				static fn (string $id): array => $c->get(\Bfm\Core\Modules\ModuleKinds::class)->inUse($id),
				// Part 17 step 27b: what a module holds for this account, and its download.
				static fn (): \Bfm\Core\Modules\ModuleData => $c->get(\Bfm\Core\Modules\ModuleData::class),
				// Part 17 step 27c: "Delete its data".
				static fn (): \Bfm\Core\Modules\ModuleDataDeleter => $c->get(\Bfm\Core\Modules\ModuleDataDeleter::class),
				// Part 17 step 27d: "Remove from the site".
				static fn (): \Bfm\Core\Modules\ModuleRemover => $c->get(\Bfm\Core\Modules\ModuleRemover::class),
				// Part 17 step 27d2: the backups removal keeps, and restoring one.
				static fn (): \Bfm\Core\Modules\ModuleBackups => $c->get(\Bfm\Core\Modules\ModuleBackups::class),
				// Part 17 step 27e (P17-Q9 A): the theme this site uses, named on a bundle's review.
				static fn (): string => $c->get(ThemeResolver::class)->activeTheme(),
				// M2 Part 9 step 9b: what makes a bundle's starting content.
				static fn (): \Bfm\Core\Modules\BundleContentWriter => $c->get(\Bfm\Core\Modules\BundleContentWriter::class),
				// M3 Part 8b: the Look tab's service, for the theme a bundle names.
				static fn (): \Bfm\Core\Settings\LookService => $c->get(\Bfm\Core\Settings\LookService::class),
				);
			});

		// M2 Part 9 step 9b (M2-Q19 A, P9-Q2 A, Q3 A): a bundle's starting content,
		// made as the Owner applying it. Machinery: holds the PDO, never on Deps.
		$c->shared(\Bfm\Core\Modules\BundleContentWriter::class, static function (Container $c): \Bfm\Core\Modules\BundleContentWriter
			{
			return new \Bfm\Core\Modules\BundleContentWriter(
				$c->get(\PDO::class),
				$c->get(TenantContext::class),
				$c->get(Transaction::class),
				static fn (): ProjectService => $c->get(ProjectService::class),
				static fn (): \Bfm\Core\Modules\ModulePages => $c->get(\Bfm\Core\Modules\ModulePages::class),
				static function () use ($c): ?int
					{
					$id = (int) $c->get(SessionContext::class)->user()?->id;

					return $id > 0 ? $id : null;
					},
				);
			});

		// The backups "Remove from the site" keeps (Part 17 step 27d2; P17-Q13 A,
		// Q14 A), in storage/modules-removed/. Machinery: never on Deps; the
		// Modules page reaches it through ModuleAdminService, after the Owner
		// check and the password. Site-wide, as removal is.
		$c->shared(\Bfm\Core\Modules\ModuleBackups::class, static function (Container $c) use ($basePath): \Bfm\Core\Modules\ModuleBackups
			{
			return new \Bfm\Core\Modules\ModuleBackups(
				static fn (): \PDO => $c->get(\PDO::class),
				$c->get(\Bfm\Core\Modules\ModuleRegistry::class),
				$basePath,
				);
			});

		// "Remove from the site" (Part 17 step 27d; P17-Q3 A, Q8 A). Machinery:
		// never on Deps; the Modules page reaches it through ModuleAdminService,
		// after the Owner check and the password, under the module lock. Site-wide
		// by design. Search is told the module's kinds are gone, as an update that
		// stops searching a table tells it.
		$c->shared(\Bfm\Core\Modules\ModuleRemover::class, static function (Container $c) use ($basePath): \Bfm\Core\Modules\ModuleRemover
			{
			return new \Bfm\Core\Modules\ModuleRemover(
				static fn (): \PDO => $c->get(\PDO::class),
				$c->get(\Bfm\Core\Modules\ModuleRegistry::class),
				$c->get(\Bfm\Core\Modules\ModuleKinds::class),
				$c->get(Transaction::class),
				$c->get(ActivityLog::class),
				$c->get(Logger::class),
				$basePath,
				$basePath . '/storage/cache/sheets',
				static function (array $mark, array $gone) use ($c): void
					{
					$sweep = $c->get(\Bfm\Core\Search\SearchSweep::class);
					$sweep->markKinds($mark);
					$sweep->forgetKinds($gone);
					},
				// Step 27d2 (27d reading 1 A): its log lines blanked in every account,
				// through the only class allowed to change a log line.
				static fn (): \Bfm\Core\Log\LogRetention => $c->get(\Bfm\Core\Log\LogRetention::class),
				);
			});

		// "Delete its data" (Part 17 step 27c; P17-Q1 A to Q3 A, Q7 A). Machinery:
		// never on Deps; the Modules page reaches it through ModuleAdminService,
		// after the Owner check, the fresh download, the typed name and the
		// password. The shared Transaction, so core's purgers remove file bytes
		// after each step's commit; LogRetention, the only class that may change
		// a log row, blanks the module's lines.
		$c->shared(\Bfm\Core\Modules\ModuleDataDeleter::class, static function (Container $c): \Bfm\Core\Modules\ModuleDataDeleter
			{
			return new \Bfm\Core\Modules\ModuleDataDeleter(
				static fn (): \PDO => $c->get(\PDO::class),
				$c->get(TenantContext::class),
				$c->get(\Bfm\Core\Modules\ModuleData::class),
				$c->get(\Bfm\Core\Modules\ModuleKinds::class),
				static fn (): \Bfm\Core\Modules\ModuleThingPurger
					=> new \Bfm\Core\Modules\ModuleThingPurger($c->get(\PDO::class), $c->get(CommentPurger::class)),
				static fn (): \Bfm\Core\Log\LogRetention => $c->get(\Bfm\Core\Log\LogRetention::class),
				$c->get(Transaction::class),
				$c->get(ActivityLog::class),
				);
			});

		// What a module holds for one account, and the zip of it (Part 17 step
		// 27b, P17-Q4 A). Machinery: never on Deps; the Modules page reaches it
		// through ModuleAdminService, after the Owner check and the password.
		$c->shared(\Bfm\Core\Modules\ModuleData::class, static function (Container $c): \Bfm\Core\Modules\ModuleData
			{
			return new \Bfm\Core\Modules\ModuleData(
				static fn (): \PDO => $c->get(\PDO::class),
				$c->get(TenantContext::class),
				static fn (int $account, string $name): string => $c->get(FileStorage::class)->path($account, $name),
				);
			});

		// The handle core's comments, tags, files and search ask about a module
		// row (Part 10b step 20b; finding 9): may the reader see it (the host's
		// own read condition, through ModulePoints, and the row page's
		// permission in its project), its name, whether it is locked, who may
		// close its comments. Machinery: never on Deps.
		$c->shared(\Bfm\Core\Modules\ModuleThing::class, static function (Container $c): \Bfm\Core\Modules\ModuleThing
			{
			return new \Bfm\Core\Modules\ModuleThing(
				static fn (): array => $c->get(\Bfm\Core\Modules\ModuleRegistry::class)->drawnManifests(),
				static fn (string $module, string $table): array
					=> $c->get(\Bfm\Core\Modules\ModulePoints::class)->target($module, $table)['columns'],
				static fn (string $module, string $table, array $ids, array $columns): array|false
					=> $c->get(\Bfm\Core\Modules\ModulePoints::class)->rowsByIds($module, $table, $ids, $columns),
				static function (string $permission, int $projectId) use ($c): bool
					{
					if (!$c->get(SessionContext::class)->isResolved())
						{
						return false;
						}

					$perms = $c->get(Permissions::class);

					return match ($c->get(PermissionEngine::class)->registry()->scopeOf($permission))
						{
						'project' => $perms->can($permission, $projectId),
						'site'    => $perms->can($permission),
						default   => false,
						};
					},
				static fn (): array => $c->get(PermissionEngine::class)->projects(),
				static function (string $module) use ($c): array
					{
					// Part 10b step 20e: a page that draws no sheet (the project's
					// Bin page) asks for every comment, file and tag kind; planning
					// actions needs the engine's host registered first. An engine that
					// will not start is said by ModulePoints; the module then has no
					// actions here (no Follow on a notify-only table, nobody may close
					// comments), rather than taking core's pages down.
					if (!$c->get(\Bfm\Core\Modules\ModulePoints::class)->ready())
						{
						return [];
						}

					foreach ($c->get('modules.drawn') as $m)
						{
						if ($m['id'] === $module)
							{
							return $c->get(\Bfm\Core\Modules\ModuleRegistry::class)->actions($module, $m['dir'])['plan'];
							}
						}

					return [];
					},
				// M2 Part 2 step 2f (M2-Q6 A): a row's files (or its comments' files) are
				// sent only while its own page, drawn now for the reader, places the
				// part. Asked lazily: ModulePages is built with this object.
				static fn (string $module, string $table, int $rowId, string $part): bool
					=> $c->get(\Bfm\Core\Modules\ModulePages::class)->partDrawn($module, $table, $rowId, $part),
				);
			});

		// The Module settings tab (Part 6 step 13, P6-Q2 A): Deps::moduleSettings().
		// settings.manage, checked on every read and save; each change logged.
		$c->shared(\Bfm\Core\Modules\ModuleSettingsService::class, static function (Container $c): \Bfm\Core\Modules\ModuleSettingsService
			{
			return new \Bfm\Core\Modules\ModuleSettingsService(
				$c->get(Permissions::class),
				$c->get(\Bfm\Core\Modules\ModuleRegistry::class),
				$c->get(SettingsStore::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
				);
			});

		// A module's own pages (Part 6 step 14): Deps::modulePages(). Finds the
		// page in module.json for a module drawn for this account, checks the
		// project (project.view, 404) and the page's permission (403), and draws
		// it through ModulePoints, so the page and the points on its frame share
		// one engine host.
		// Part 9 step 18b: the install's folder, for the address a page's forms
		// post back to (P9-Q1 A), from app.url as every other address.
		// Part 9 step 18c: a post's field checks (ModuleActions) and the remove
		// confirm page (ModuleForms::confirm, P9-Q10 A).
		// Part 10 step 19b: the save (ModuleSave).
		$c->shared(\Bfm\Core\Modules\ModulePages::class, static function (Container $c) use ($config): \Bfm\Core\Modules\ModulePages
			{
			return new \Bfm\Core\Modules\ModulePages(
				$c->get(\Bfm\Core\Modules\ModuleRegistry::class),
				$c->get(\Bfm\Core\Modules\ModulePoints::class),
				$c->get(Permissions::class),
				$c->get(ProjectService::class),
				BasePath::fromAppUrl((string) ($config['app']['url'] ?? '')),
				$c->get(\Bfm\Core\Modules\ModuleActions::class),
				$c->get(\Bfm\Core\Modules\ModuleForms::class),
				$c->get(\Bfm\Core\Modules\ModuleSave::class),
				// Part 10b step 20c: a module row as core's comments and files see it.
				$c->get(\Bfm\Core\Modules\ModuleThing::class),
				// Part 16 step 26a: `check`'s per-sitting key, from app.secret_key and
				// this account; null on a site without a usable key (the answers are
				// then judged by the server alone, as with no script).
				preg_match('/\A[0-9a-f]{64}\z/', (string) ($config['app']['secret_key'] ?? '')) === 1
					? static fn (string $module, string $path, int $at, int $reader): string => (new \Bfm\Core\Modules\ModuleCheckKeys(
						(string) $config['app']['secret_key']))->key($c->get(TenantContext::class)->accountId(), $module, $path, $at, $reader)
					: null,
				// M2 Part 4 step 4c (P4-Q2 A): a reaction to the line a save just wrote, run now.
				static fn (string $module, string $line) => ($c->get('modules.reactNow'))($module, $line),
				// M2 Part 6 step 6c: core's record of each question import, with its Site-log line.
				new \Bfm\Core\Modules\Import\ImportRecords($c->get(\PDO::class), $c->get(TenantContext::class), $c->get(ActivityLog::class)),
				// M2 Part 7 step 7a (P7-Q3 A): whom {part add_members} may list: of the people a `person` field
				// offers in the project (ItemService::assignable, as ModuleForms lists them, so each save's own
				// list check passes), the members there (their own row or from a project above) holding the
				// permission there. None when the reader may not see the project's people.
				static function (int $projectId, string $permission) use ($c): array
					{
					try
						{
						$people = $c->get(ItemService::class)->assignable($projectId);
						}
					catch (\Bfm\Core\Http\NotFound | \Bfm\Core\Http\Forbidden)
						{
						return [];
						}

					$engine = $c->get(PermissionEngine::class);
					$out    = [];
					$engine->prime(array_map(static fn (array $p): int => (int) $p['id'], $people));

					foreach ($people as $p)
						{
						if ($engine->membership((int) $p['id'], $projectId) !== null && $engine->allows((int) $p['id'], $permission, $projectId))
							{
							$out[] = ['id' => (int) $p['id'], 'name' => (string) $p['name']];
							}
						}

					return $out;
					},
				// M2 Part 7 (P7-Q10 A): the remove confirm page names a row by a `person` column's person.
				static fn (int $person, ?int $project): ?string => $c->get(\Bfm\Core\Modules\PersonNames::class)->name($person, $project),
				);
			});

		// M2 Part 4 step 4c (P4-Q2 A): after a page's save writes one of a
		// module's own lines, the module's reaction to it runs in the same request
		// (ModuleReactionJob::runNow), so the row it adds is there when the page
		// answers (a finished quiz's lesson opens at once). Only once the save is
		// committed: inside an open transaction nothing runs here and the sweep
		// takes it, a minute later, as before. Never throws: the save stands
		// whatever happens, and anything but a refusal is left to the sweep.
		// Machinery: never on Deps.
		$c->shared('modules.reactNow', static function (Container $c): \Closure
			{
			return static function (string $module, string $line) use ($c): void
				{
				try
					{
					$pdo    = $c->get(\PDO::class);
					$tenant = $c->get(TenantContext::class);

					if (!$tenant->isBound() || $pdo->inTransaction())
						{
						return;
						}

					$engine = static function () use ($c): ?string
						{
						$modules = $c->get(\Bfm\Core\Modules\ModuleRegistry::class);

						return \Bfm\Core\Modules\ModuleCheck::startEngine($modules->settingNames(), $modules->eventLines());
						};

					(new \Bfm\Core\Modules\ModuleReactionJob($pdo, $c->get('modules.cronFor'), $engine, $c->get(Logger::class)))
						->runNow($tenant->accountId(), $module, $line, $c->get(ActivityLog::class)->lastId());
					}
				catch (\Throwable $e)
					{
					$c->get(Logger::class)->logThrowable('warning', $e, 'Module `' . $module . '`: its reaction to `' . $line
						. '` could not run right after the save; the reactions sweep takes it.');
					}
				};
			});

		// Whose rows of an `owned` module table the reader sees (Part 10 step
		// 19c; LMS L4a A, P10-Q7 A, P10-Q8 A): their own, those of the people
		// they are responsible for, and every row for a holder of the table's
		// "see all". The reader is the person whose project rights apply (the
		// person acted for while the switch is on), as $reader in every sheet;
		// a site "see all" is asked as core asks every site permission. Nobody
		// before the session is known. SheetHostBfm::scope() turns it into the
		// read condition. Machinery: never on Deps.
		$c->shared(\Bfm\Core\Modules\OwnerRule::class, static function (Container $c): \Bfm\Core\Modules\OwnerRule
			{
			$p = static fn (): ?Permissions => $c->get(SessionContext::class)->isResolved() ? $c->get(Permissions::class) : null;

			return new \Bfm\Core\Modules\OwnerRule(
				static fn (): ?int => $p()?->projectSubjectId(),
				static fn (int $id): array => $c->get(UserLinkStore::class)->responsibleFor($id),
				static fn (string $permission): bool => $p()?->can($permission) ?? false,
				static function (string $permission) use ($p): array
					{
					$perms = $p();

					return $perms === null ? [] : array_values(array_filter(
						$perms->visibleProjectIds(),
						static fn (int $id): bool => $perms->can($permission, $id),
						));
					},
				);
			});

		// M2 Part 7 (P7-Q1 A, P7-Q10 A): whose names a reader may be shown where a
		// module row names a person: the reader (the person acted for, while
		// acting), those they are responsible for, and, on a drawing for a project
		// whose members page they may see (members.view), everyone with a
		// membership row of it, own or from a project above, removed included,
		// and everyone its members page lists under "Left" (P7-Q13 A).
		// For |person, the Bin page and the remove confirm page. Machinery: never
		// on Deps.
		$c->shared(\Bfm\Core\Modules\PersonNames::class, static function (Container $c): \Bfm\Core\Modules\PersonNames
			{
			$p = static fn (): ?Permissions => $c->get(SessionContext::class)->isResolved() ? $c->get(Permissions::class) : null;

			return new \Bfm\Core\Modules\PersonNames(
				static fn (): ?int => $p()?->projectSubjectId(),
				static fn (int $id): array => $c->get(UserLinkStore::class)->responsibleFor($id),
				static fn (int $project): bool => ($q = $p()) !== null && in_array($project, $q->visibleProjectIds(), true)
					&& $q->can('members.view', $project),
				static fn (int $person, int $project): bool => ($e = $c->get(PermissionEngine::class))->membership($person, $project) !== null
					|| $e->leftFrom($person, $project) !== null,
				static fn (): array => $c->get(UserAccessStore::class)->everyone(),
				);
			});

		// Module rows in a project's bin (Part 10 step 19d, P10-Q6 A):
		// Deps::moduleBin(). The Bin page's module section, restore (a holder
		// of one of the table's remove permissions there) and "Delete for
		// good" (settings.manage). Each table's rows through ModuleRows, made
		// here with the host's bin condition, so the service holds no handle.
		$c->shared(\Bfm\Core\Modules\ModuleBin::class, static function (Container $c): \Bfm\Core\Modules\ModuleBin
			{
			$names = null;

			return new \Bfm\Core\Modules\ModuleBin(
				$c->get(\Bfm\Core\Modules\ModulePoints::class),
				$c->get(\Bfm\Core\Modules\ModuleRegistry::class),
				$c->get(Permissions::class),
				$c->get(PermissionEngine::class),
				$c->get(Transaction::class),
				$c->get(ActivityLog::class),
				static fn (string $name, array $columns, array $scope): \Bfm\Core\Modules\ModuleRows
					=> new \Bfm\Core\Modules\ModuleRows($c->get(\PDO::class), $c->get(TenantContext::class), $name, $columns, $scope),
				static fn (): int => $c->get(ProjectService::class)->binDays(),
				static function (?int $id) use ($c, &$names): ?string
					{
					if ($id === null)
						{
						return null;
						}

					$names ??= array_column($c->get(UserAccessStore::class)->everyone(), 'name', 'id');

					return isset($names[$id]) ? (string) $names[$id] : '#' . $id;
					},
				// Part 10b step 20c: a row's comments and files go before the row.
				static function (string $table, int $id) use ($c): void
					{
					(new \Bfm\Core\Modules\ModuleThingPurger($c->get(\PDO::class), $c->get(CommentPurger::class)))
						->purgeRows($c->get(TenantContext::class)->accountId(), $table, [$id]);
					},
				// M2 Part 7 (P7-Q10 A): a row named by a `person` column, by that person's name where the reader may see it.
				static fn (int $person, int $project): ?string => $c->get(\Bfm\Core\Modules\PersonNames::class)->name($person, $project),
				);
			});

		// The save of a module's form (Part 10 step 19b): the row and its log
		// line in one Transaction, the account set by the site (ModuleRows is a
		// TenantRepository). Machinery: never on Deps.
		$c->shared(\Bfm\Core\Modules\ModuleSave::class, static function (Container $c): \Bfm\Core\Modules\ModuleSave
			{
			return new \Bfm\Core\Modules\ModuleSave(
				$c->get(\PDO::class),
				$c->get(TenantContext::class),
				$c->get(Transaction::class),
				$c->get(ActivityLog::class),
				);
			});

		// The checks on what a module's form posted (Part 9 step 18c): every
		// field by its plan, the lists through ModuleForms::options, so a post
		// is held to exactly what the form drew. Machinery: never on Deps.
		$c->shared(\Bfm\Core\Modules\ModuleActions::class, static function (Container $c): \Bfm\Core\Modules\ModuleActions
			{
			return new \Bfm\Core\Modules\ModuleActions($c->get(\Bfm\Core\Modules\ModuleForms::class));
			});

		// What `{part form <action>}` draws (Part 9 step 18b). Machinery: never on
		// Deps; ModulePoints calls it while a module's page is drawn. Every list
		// is held to what the reader may see:
		// - projects: open ones (not archived, not in the bin, nor beneath one)
		//   the reader may see, in reading order, indented by depth;
		// - items: the project's items the reader may see (ItemService::tree,
		//   item.view), in reading order; none when they may not see them;
		// - people: whom core offers for assigning an item there
		//   (ItemService::assignable, P9-Q6 A); none when they may not.
		$c->shared(\Bfm\Core\Modules\ModuleForms::class, static function (Container $c): \Bfm\Core\Modules\ModuleForms
			{
			return new \Bfm\Core\Modules\ModuleForms(
				static fn (): string => $c->get(SessionContext::class)->formSecret(),
				static function () use ($c): array
					{
					$tree = $c->get(ProjectStore::class)->tree();
					$out  = [];

					foreach (ProjectStore::inOrder($tree, $c->get(Permissions::class)->visibleProjectIds()) as $p)
						{
						if (\Bfm\Core\Projects\ProjectTree::firstWith($tree, (int) $p['id'], 'deletedAt') !== null
							|| \Bfm\Core\Projects\ProjectTree::firstWith($tree, (int) $p['id'], 'archivedAt') !== null)
							{
							continue;
							}

						$out[] = ['id' => (int) $p['id'], 'name' => str_repeat('- ', (int) $p['depth']) . (string) $p['name']];
						}

					return $out;
					},
				static function (int $projectId) use ($c): array
					{
					try
						{
						$items = $c->get(ItemService::class)->tree($projectId)['items'];
						}
					catch (\Bfm\Core\Http\NotFound)
						{
						return [];
						}

					return array_map(static fn (array $i): array => [
						'id'   => (int) $i['id'],
						'name' => str_repeat('- ', (int) $i['depth']) . (string) $i['title'] . ($i['done'] ? ' (done)' : ''),
						], $items);
					},
				static function (int $projectId) use ($c): array
					{
					try
						{
						return $c->get(ItemService::class)->assignable($projectId);
						}
					catch (\Bfm\Core\Http\NotFound)
						{
						return [];
						}
					},
				);
			});

		// What @plugins draws (M1 Part 4 step 9). Machinery: never on Deps;
		// the template Engine reaches it through the closure set above.
		// - records: $reader and $account, filled by the site, never by a
		//   template. The reader is the person whose project rights apply
		//   (Permissions::projectSubjectId: the person acted for, while the
		//   switch is on), so a sheet sees what the scope below lets it read;
		//   while acting, the name reads "Anna (via Pat Parent)" so every
		//   module shows who is really looking (R-Q1 A, Danny 2026-10-22).
		//   A visitor's id and name are empty. Zone: the reader's, else the
		//   account's, else UTC (UserAccessStore::timezone's rule).
		// - tables: each module table's columns, from its install.cbs
		//   (ModuleRegistry::tableInfo, Part 5 step 11).
		// - host: SheetHostBfm (Part 3) on this request's account, the
		//   projects the reader may see, and of those the ones whose items they
		//   may see (item.view). Debug off: ModulePoints logs every fault
		//   itself, and a warning raised by the engine would break the page.
		//   $setting's fields: every setting of every ready module (P-8 A).
		//   Part 10 step 19c: whose rows of an `owned` table the reader sees
		//   (OwnerRule, above).
		// - saved trees: storage/cache/sheets/ (outside public/).
		$c->shared(\Bfm\Core\Modules\ModulePoints::class, static function (Container $c) use ($basePath): \Bfm\Core\Modules\ModulePoints
			{
			$visitorSafe = static function () use ($c): ?Permissions
				{
				return $c->get(SessionContext::class)->isResolved() ? $c->get(Permissions::class) : null;
				};

			return new \Bfm\Core\Modules\ModulePoints(
				static fn (): array => $c->get('modules.drawn'),
				static fn (string $id, string $dir, string $suffix): ?array
					=> $c->get(\Bfm\Core\Modules\ModuleRegistry::class)->tableInfo($id, $dir, $suffix),
				static function () use ($c, $visitorSafe): array
					{
					$who   = $visitorSafe()?->projectSubjectId();
					$actor = $visitorSafe()?->actorId();
					$via   = $actor !== null && $actor !== $who ? $actor : 0;
					$s     = $c->get(\PDO::class)->prepare(
						'SELECT a.name, a.timezone AS account_zone, u.id AS user_id, u.display_name, u.timezone AS user_zone,'
						. ' v.display_name AS via_name'
						. ' FROM accounts a LEFT JOIN users u ON u.account_id = a.id AND u.id = :u'
						. ' LEFT JOIN users v ON v.account_id = a.id AND v.id = :v WHERE a.id = :a'
					);
					$s->execute(['a' => $c->get(TenantContext::class)->accountId(), 'u' => $who ?? 0, 'v' => $via]);
					$row = $s->fetch(\PDO::FETCH_ASSOC);

					if (!is_array($row))
						{
						throw new \RuntimeException('the account\'s row could not be read');
						}

					$zone = (string) ($row['user_zone'] ?? $row['account_zone'] ?? 'UTC');

					if (!in_array($zone, \DateTimeZone::listIdentifiers(), true))
						{
						$zone = 'UTC';
						}

					return [
						'reader'  => [
							'id'   => $row['user_id'] === null ? null : (int) $row['user_id'],
							'name' => $row['display_name'] === null ? null : (string) $row['display_name']
								. ($row['via_name'] === null ? '' : ' (via ' . $row['via_name'] . ')'),
							'zone' => $zone,
							],
						'account' => ['name' => (string) $row['name']],
						];
					},
				// Part 9 step 18b: $form draws `{part form}` through ModulePoints.
				// Part 10b step 20c: $thing draws `{part comments}` and `{part files}`.
				// M2 Part 7 (P7-Q1 A): $drawnProject, the project being drawn, for |person.
				static function (\Closure $tableInfo, \Closure $zone, ?\Closure $form = null, ?\Closure $thing = null,
					?\Closure $drawnProject = null) use ($c, $visitorSafe): \Bfm\Core\Modules\SheetHostBfm
					{
					return new \Bfm\Core\Modules\SheetHostBfm(
						static fn (): int => $c->get(TenantContext::class)->accountId(),
						static fn (): array => $visitorSafe()?->visibleProjectIds() ?? [],
						static function () use ($visitorSafe): array
							{
							$p = $visitorSafe();

							return $p === null ? [] : array_values(array_filter(
								$p->visibleProjectIds(),
								static fn (int $id): bool => $p->can('item.view', $id),
								));
							},
						$tableInfo,
						$zone,
						false,
						static fn (): array => $c->get(\Bfm\Core\Modules\ModuleRegistry::class)->settingNames(),
						$form,
						static fn (?string $seeAll, bool $project): array
							=> $c->get(\Bfm\Core\Modules\OwnerRule::class)->facts($seeAll, $project),
						$thing,
						// Part 11 step 21c: every ready module's log lines, as events.
						static fn (): array => $c->get(\Bfm\Core\Modules\ModuleRegistry::class)->eventLines(),
						// M2 Part 1 step 1c (engine 1.7.0): the modules a drawn module needs,
						// from its module.json as drawn this request (no query: the engine asks
						// SheetHostBfm::mayRead() before every query); null when not drawn.
						static function (string $module) use ($c): ?array
							{
							$manifest = $c->get(\Bfm\Core\Modules\ModuleRegistry::class)->drawnManifests()[$module] ?? null;

							return is_array($manifest)
								? array_map('strval', array_keys((array) ($manifest['needs'] ?? [])))
								: null;
							},
						// M2 Part 3 step 3d (3d-Q1 A): |project's names, for the projects the
						// reader may see (SheetHostBfm asks once a request, with that list).
						static function (array $ids) use ($c): array
							{
							$ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));

							if ($ids === [])
								{
								return [];
								}

							$s = $c->get(\PDO::class)->prepare('SELECT id, name FROM projects WHERE account_id = ? AND id IN ('
								. implode(',', array_fill(0, count($ids), '?')) . ')');
							$s->execute(array_merge([$c->get(TenantContext::class)->accountId()], $ids));
							$out = [];

							foreach ($s->fetchAll(\PDO::FETCH_ASSOC) as $row)
								{
								$out[(int) $row['id']] = (string) $row['name'];
								}

							return $out;
							},
						// M2 Part 7 (P7-Q1 A): the names |person may print on a drawing in
						// $project (null: none), PersonNames' rule. SheetHostBfm asks once a
						// request a project.
						personNames: static fn (?int $project): array => $c->get(\Bfm\Core\Modules\PersonNames::class)->forProject($project),
						drawnProject: $drawnProject,
						);
					},
				$basePath . '/storage/cache/sheets',
				static function (string $sql, array $params) use ($c): array
					{
					$s = $c->get(\PDO::class)->prepare($sql);
					$s->execute($params);

					return $s->fetchAll(\PDO::FETCH_ASSOC);
					},
				$c->get(Logger::class),
				// Part 6 step 15: each module's faults counted on its row.
				$c->get(\Bfm\Core\Modules\ModuleFaults::class),
				// Part 9 step 18b: forms on a module's own pages.
				$c->get(\Bfm\Core\Modules\ModuleForms::class),
				static fn (string $id, string $dir): array => $c->get(\Bfm\Core\Modules\ModuleRegistry::class)->actions($id, $dir),
				// Part 14 step 24b: a sheet's $words, for the drawing's project's kind.
				static fn (?string $kind): array => $c->get(\Bfm\Core\Words\Words::class)->record($kind),
				// M2 Part 8 step 8a2 (P8-Q3 A): the set `projects`, every project the reader
				// may see by name (the person acted for, while acting), its kind only while
				// that kind's module is on here, its parent only when the reader may see it.
				static function () use ($c, $visitorSafe): array
					{
					$seen = $visitorSafe()?->visibleProjectIds() ?? [];

					if ($seen === [])
						{
						return [];
						}

					$may   = array_fill_keys(array_map('intval', $seen), true);
					$kinds = $c->get(\Bfm\Core\Modules\ModuleKinds::class)->on();
					$out   = [];

					foreach ($c->get(\Bfm\Core\Projects\ProjectStore::class)->tree() as $id => $p)
						{
						if (!isset($may[(int) $id]))
							{
							continue;
							}

						$kind  = isset($p['kind']) && is_string($p['kind']) && isset($kinds[$p['kind']]) ? $p['kind'] : null;
						$out[] = ['id' => (int) $id, 'name' => (string) $p['name'], 'kind' => $kind,
							'parent' => $p['parentId'] !== null && isset($may[(int) $p['parentId']]) ? (int) $p['parentId'] : null];
						}

					usort($out, static fn (array $a, array $b): int => [mb_strtolower($a['name'], 'UTF-8'), $a['id']]
						<=> [mb_strtolower($b['name'], 'UTF-8'), $b['id']]);

					return $out;
					},
				);
			});

		// --- mail (B2) -------------------------------------------------------
		// MailConfig validates the optional 'mail' block once; a bad value stops
		// the boot with a message naming it. The queue and its transport are
		// machinery; pages get only Mailer, via Deps::mail().
		$c->shared(MailConfig::class, static function () use ($config): MailConfig
			{
			return MailConfig::fromConfig($config);
			});

		$c->shared(MailQueue::class, static function (Container $c) use ($basePath): MailQueue
			{
			$mail = $c->get(MailConfig::class);

			return new MailQueue(
				$c->get(\PDO::class),
				$c->get(TenantContext::class),
				$mail->makeTransport($basePath . '/storage', $c->get(Logger::class)),
				$mail->builder(),
				$c->get(Logger::class),
			);
			});

		$c->shared(Mailer::class, static function (Container $c) use ($config): Mailer
			{
			return new Mailer(
				$c->get(Engine::class),
				$c->get(MailQueue::class),
				$c->get(MailConfig::class),
				(string) ($config['app']['url'] ?? ''),
				// C8 (decision 2): the account's site name (Access > General)
				// is every mail's sender name and the name inside it; with no
				// account bound (the installer), config.php's from_name.
				static function () use ($c): string
					{
					$tenant = $c->get(TenantContext::class);

					if (!$tenant->isBound())
						{
						return '';
						}

					$s = $c->get(\PDO::class)->prepare('SELECT name FROM accounts WHERE id = :a');
					$s->execute(['a' => $tenant->accountId()]);

					return (string) $s->fetchColumn();
					},
			);
			});

		// --- password reset (B2 step 7) --------------------------------------
		// The two stores are machinery (step 8's contact links use EmailTokens
		// too); the reset pages get PasswordResetService via
		// Deps::passwordReset(). The host a new password must not be built
		// from comes from app.url, as for AccountService.
		$c->shared(EmailTokens::class, static function (Container $c): EmailTokens
			{
			return new EmailTokens($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(ResetRequests::class, static function (Container $c): ResetRequests
			{
			return new ResetRequests($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(PasswordResetService::class, static function (Container $c) use ($config): PasswordResetService
			{
			return new PasswordResetService(
				$c->get(CredentialStore::class),
				$c->get(EmailTokens::class),
				$c->get(ResetRequests::class),
				$c->get(SessionStore::class),
				$c->get(LoginThrottle::class),
				$c->get(PasskeyStore::class),
				$c->get(Mailer::class),
				$c->get(AuthConfig::class),
				new PasswordPolicy(),
				$c->get(Logger::class),
				(string) parse_url((string) ($config['app']['url'] ?? ''), PHP_URL_HOST),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
			);
			});

		// --- security notices (B2 step 9) ------------------------------------
		// "Your password was changed" and "A passkey was added". Machinery:
		// AccountService and PasskeyService hold it; it is never on Deps.
		// C6 section 9: three more, by the person's choice, each also a
		// line in their Notifications list, with a stop link.
		$c->shared(SecurityNotices::class, static function (Container $c) use ($config, $stopLinks): SecurityNotices
			{
			return new SecurityNotices(
				$c->get(CredentialStore::class),
				$c->get(Mailer::class),
				$c->get(Logger::class),
				$c->get(\Bfm\Core\Notify\NotifyKinds::class),
				new \Bfm\Core\Notify\NotificationStore($c->get(\PDO::class), $c->get(TenantContext::class)),
				$stopLinks(),
				(string) ($config['app']['url'] ?? ''),
			);
			});

		// --- contact address (B2 step 8) -------------------------------------
		// ContactMail (the two mails and their links) is machinery, shared with
		// bin/set-contact.php; the account and link pages get ContactService
		// via Deps::contact().
		$c->shared(ContactMail::class, static function (Container $c): ContactMail
			{
			return new ContactMail(
				$c->get(EmailTokens::class),
				$c->get(Mailer::class),
				$c->get(AuthConfig::class),
				$c->get(Logger::class),
			);
			});

		$c->shared(ContactService::class, static function (Container $c) use ($config): ContactService
			{
			return new ContactService(
				$c->get(CredentialStore::class),
				$c->get(EmailTokens::class),
				$c->get(ContactMail::class),
				$c->get(SessionStore::class),
				$c->get(LoginThrottle::class),
				$c->get(SessionContext::class),
				new PasswordPolicy(),
				(string) parse_url((string) ($config['app']['url'] ?? ''), PHP_URL_HOST),
				$c->get(PasskeyStore::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
				// C8: "Resend the confirmation link", 3 an hour per person.
				new \Bfm\Core\Auth\ResendMarks($c->get(\PDO::class), $c->get(TenantContext::class)),
			);
			});

		// --- BFM Cron (B2 step 5) --------------------------------------------
		// Jobs run in the order added. Modules add theirs in M1. The runner and
		// jobs are machinery; the /cron/run page gets only CronTrigger.
		$c->shared(CronConfig::class, static function () use ($config): CronConfig
			{
			return CronConfig::fromConfig($config);
			});

		$c->shared(JobRegistry::class, static function (Container $c): JobRegistry
			{
			$jobs = new JobRegistry();

			// C6: notifications from the log, first, so mail made this sweep
			// is as fresh as it can be. Each batch gets a permission engine
			// for its own account, made fresh (section 3), with that
			// account's module permissions (M1 Part 6 step 13).
			$pdo         = $c->get(\PDO::class);
			$registryFor = $c->get('permissions.registryFor');
			$logger      = $c->get(Logger::class);
			$jobs->add(new \Bfm\Core\Notify\NotifyJob(
				$pdo,
				static function (int $accountId) use ($pdo, $registryFor, $logger): PermissionEngine
					{
					$tenant = new TenantContext();
					$tenant->bind($accountId);

					return new PermissionEngine(
						$registryFor($accountId),
						new RoleStore($pdo, $tenant),
						new UserAccessStore($pdo, $tenant),
						new ProjectStore($pdo, $tenant),
						new MembershipStore($pdo, $tenant),
						$logger,
					);
					},
				$c->get(\Bfm\Core\Notify\NotifyKinds::class),
				$c->get(\Bfm\Core\Log\Actions::class),
				$logger,
				\Bfm\Core\Notify\NotifyJob::BATCH,
				// M1 Part 10b step 20d: who may see a module row, per account.
				static fn (int $accountId, PermissionEngine $engine): \Bfm\Core\Modules\ModuleRowWho
					=> new \Bfm\Core\Modules\ModuleRowWho($pdo, $accountId, $engine,
						static fn (): array => $c->get(\Bfm\Core\Modules\ModuleRegistry::class)->readyModules()),
			));

			// C6 Part 3: right-away mail, the daily summary, due reminders.
			// Before the mail sender, so mail they queue goes out this sweep.
			$accountFor = $c->get('notify.accountFor');
			$kinds      = $c->get(\Bfm\Core\Notify\NotifyKinds::class);
			$jobs->add(new \Bfm\Core\Notify\DueJob($pdo, $accountFor, $kinds, $logger));
			$jobs->add(new \Bfm\Core\Notify\NotifyMailJob($pdo, $accountFor, $kinds, $logger));
			$jobs->add(new \Bfm\Core\Notify\SummaryJob($pdo, $accountFor, $kinds, $logger));

			$jobs->add(new MailJob($c->get(MailQueue::class)));

			// M1 Part 11 step 21d: modules' reactions, every minute, each account
			// with its own parts ('modules.cronFor'). Before the search sweep, so
			// the rows they add are findable this sweep; the lines they write are
			// notified at the next.
			$moduleEngine = static function () use ($c): ?string
				{
				$modules = $c->get(\Bfm\Core\Modules\ModuleRegistry::class);

				return \Bfm\Core\Modules\ModuleCheck::startEngine($modules->settingNames(), $modules->eventLines());
				};
			$jobs->add(new \Bfm\Core\Modules\ModuleReactionJob($pdo, $c->get('modules.cronFor'), $moduleEngine, $logger));

			// C7: the search sweep, after mail (people wait on mail, not on
			// search, and the search page catches up its own account), before
			// the hourly cleanup.
			$jobs->add(new \Bfm\Core\Search\SearchJob($pdo, $c->get(\Bfm\Core\Search\SearchSweep::class)));

			// C8: no AuthConfig: logins expire by the limit stored on each row,
			// and failed-password rows are kept the longest the Logins tab
			// allows, so the job needs no one account's settings.
			$jobs->add(new CleanupJob(
				$c->get(\PDO::class), $c->get(ProjectPurger::class), $c->get(ItemPurger::class),
				$c->get(CommentPurger::class), $c->get(\Bfm\Core\Files\FilePurger::class),
				// C4 step 14: versions stored while the scanner was down, asked again.
				new \Bfm\Core\Files\PendingScans(
					$c->get(\PDO::class), $c->get(FileStorage::class), $c->get(FilesConfig::class)->scanner(), $c->get(\Bfm\Core\Files\FilePurger::class),
				),
				// C5 Q14 C: old log entries, once a day per account.
				$c->get(\Bfm\Core\Log\LogRetention::class),
			));

			// M1 Part 11 step 21d: modules' {cleanup}s, hourly, per account.
			$jobs->add(new \Bfm\Core\Modules\ModuleCleanupJob($pdo, $c->get('modules.cronFor'), $moduleEngine, $logger,
				new \Bfm\Core\Modules\ModuleThingPurger($pdo, $c->get(CommentPurger::class))));

			// M1 Part 5 step 12: module uploads nobody confirmed, after 24
			// hours. The site's own folder; no account is bound.
			$jobs->add(new \Bfm\Core\Modules\ModuleIncomingJob(static function () use ($c): int
				{
				return $c->get(\Bfm\Core\Modules\ModuleAdminService::class)
					->sweepIncoming(\Bfm\Core\Modules\ModuleAdminService::INCOMING_HOURS * 3600);
				}));

			// M2 Part 6 step 6c: question files read for "Import questions" and not
			// confirmed within the hour (storage/imports/). The site's own folder.
			$jobs->add(new \Bfm\Core\Modules\Import\ImportSweepJob(\Bfm\Core\Modules\Import\ImportStore::forPackage(dirname(__DIR__))));

			// UPD Part 2: a newer version, once a day. Last: it may wait on
			// another server for some seconds, and nothing waits on it. Whether
			// to look is the first account's setting.
			$jobs->add(new \Bfm\Core\Update\UpdateJob(
				$c->get(\Bfm\Core\Update\UpdateChecker::class),
				static function () use ($pdo, $logger): bool
					{
					$first = (int) $pdo->query('SELECT MIN(`id`) FROM `accounts`')->fetchColumn();

					if ($first === 0)
						{
						return false;
						}

					$tenant = new TenantContext();
					$tenant->bind($first);

					return (new Settings(new SettingsStore($pdo, $tenant), $logger))->bool('updates.check');
					},
				null,
				// Part 6: tells the Owners about an update it began, and installs small fixes at night.
				$c->get(\Bfm\Core\Update\UpdateAuto::class),
				));

			return $jobs;
			});

		// C6 Part 3: what the mail jobs need for one account, made fresh for
		// it each time (its own permission engine, line drawer and mailer,
		// all bound to that account). A closure, so the jobs can make one
		// per account they meet. Machinery.
		$c->shared('notify.accountFor', static function (Container $c) use ($config, $basePath, $stopLinks): \Closure
			{
			$siteUrl = (string) ($config['app']['url'] ?? '');

			return static function (int $accountId) use ($c, $basePath, $siteUrl, $stopLinks): \Bfm\Core\Notify\NotifyAccount
				{
				$pdo    = $c->get(\PDO::class);
				$logger = $c->get(Logger::class);
				$kinds  = $c->get(\Bfm\Core\Notify\NotifyKinds::class);
				$tenant = new TenantContext();
				$tenant->bind($accountId);

				$engine = new PermissionEngine(
					($c->get('permissions.registryFor'))($accountId),
					new RoleStore($pdo, $tenant),
					new UserAccessStore($pdo, $tenant),
					new ProjectStore($pdo, $tenant),
					new MembershipStore($pdo, $tenant),
					$logger,
				);

				$lines = new \Bfm\Core\Notify\NotifyLines(
					$engine,
					new \Bfm\Core\Log\FeedLookup($pdo, $tenant),
					$kinds,
					$c->get(\Bfm\Core\Log\Actions::class),
					new UserAccessStore($pdo, $tenant),
					// M1 Part 10b step 20d: module rows, checked again when mailed.
					new \Bfm\Core\Modules\ModuleRowWho($pdo, $accountId, $engine,
						static fn (): array => $c->get(\Bfm\Core\Modules\ModuleRegistry::class)->readyModules()),
				);

				$mail   = $c->get(MailConfig::class);
				$queue  = new MailQueue($pdo, $tenant, $mail->makeTransport($basePath . '/storage', $logger), $mail->builder(), $logger);
				// C8 (decision 2): this account's site name as the sender's.
				$mailer = new Mailer($c->get(Engine::class), $queue, $mail, $siteUrl, static function () use ($pdo, $accountId): string
					{
					$s = $pdo->prepare('SELECT name FROM accounts WHERE id = :a');
					$s->execute(['a' => $accountId]);

					return (string) $s->fetchColumn();
					});
				$stop   = $stopLinks() ?? throw new \LogicException("Notification mail needs config.php 'app' => 'secret_key' (64 hexadecimal characters; the installer makes one).");

				return new \Bfm\Core\Notify\NotifyAccount(
					$accountId,
					$engine,
					$lines,
					new \Bfm\Core\Notify\NotifyMail($accountId, $lines, $mailer, $stop, $kinds, $siteUrl),
				);
				};
			});

		// M1 Part 11 step 21d: what the module jobs need for one account, made
		// fresh for it each time, every part bound to it (ModuleCronAccount),
		// as 'notify.accountFor' is for the mail jobs. Machinery.
		$c->shared('modules.cronFor', static function (Container $c) use ($basePath): \Closure
			{
			return static function (int $accountId) use ($c, $basePath): \Bfm\Core\Modules\ModuleCronAccount
				{
				$pdo    = $c->get(\PDO::class);
				$logger = $c->get(Logger::class);
				$tenant = new TenantContext();
				$tenant->bind($accountId);

				$modules = new \Bfm\Core\Modules\ModuleRegistry(
					(string) $c->get('modules.dir'),
					static fn (): \PDO => $pdo,
					$tenant,
					$logger,
					bfm_core_version(),
					$basePath . '/storage/cache/sheets',
					$basePath,
					(bool) $c->get('modules.load'),
					);

				$engine = new PermissionEngine(
					($c->get('permissions.registryFor'))($accountId),
					new RoleStore($pdo, $tenant),
					new UserAccessStore($pdo, $tenant),
					new ProjectStore($pdo, $tenant),
					new MembershipStore($pdo, $tenant),
					$logger,
				);

				return new \Bfm\Core\Modules\ModuleCronAccount($accountId, $tenant, $modules, $engine, new ActivityLog($pdo, $tenant, null));
				};
			});

		$c->shared(Runner::class, static function (Container $c): Runner
			{
			return new Runner($c->get(\PDO::class), $c->get(JobRegistry::class), $c->get(Logger::class));
			});

		$c->shared(CronTrigger::class, static function (Container $c): CronTrigger
			{
			return new CronTrigger($c->get(CronConfig::class), $c->get(Runner::class));
			});

		// --- permissions, roles and the log (B3) -----------------------------
		// Transaction, the stores and PermissionEngine are machinery: they can
		// act on or answer about anyone. Pages get only Permissions, via
		// Deps::permissions(), which answers about the person making the
		// request. The registry is the core's list; modules add to it in M1.
		$c->shared(Transaction::class, static function (Container $c): Transaction
			{
			return new Transaction($c->get(\PDO::class));
			});

		$c->shared(ActivityLog::class, static function (Container $c): ActivityLog
			{
			return new ActivityLog($c->get(\PDO::class), $c->get(TenantContext::class), $c->get(SessionContext::class));
			});

		// M1 Part 6 step 13: core's permissions plus those of every module
		// drawn for this request's account (a module that is off adds none).
		// Built at first use, after index.php has bound the account; with no
		// account bound (an error page at boot, a test's container) core's
		// alone. Work for another account (the notification jobs) asks
		// 'permissions.registryFor' instead, never this one.
		$c->shared(PermissionRegistry::class, static function (Container $c): PermissionRegistry
			{
			$registry = PermissionRegistry::core();

			if ($c->get(TenantContext::class)->isBound())
				{
				$c->get(\Bfm\Core\Modules\ModuleRegistry::class)->addPermissions($registry);
				}

			return $registry;
			});

		// The registry for one account by id: core's plus the modules drawn
		// for that account, read through a ModuleRegistry bound to it. Made
		// once per account per request. For jobs that work through several
		// accounts in one request (BFM Cron's notification jobs), so one
		// account's modules never lend another account their permissions.
		$c->shared('permissions.registryFor', static function (Container $c) use ($basePath): \Closure
			{
			$made = [];

			return static function (int $accountId) use ($c, $basePath, &$made): PermissionRegistry
				{
				if (isset($made[$accountId]))
					{
					return $made[$accountId];
					}

				$tenant = new TenantContext();
				$tenant->bind($accountId);

				$modules = new \Bfm\Core\Modules\ModuleRegistry(
					(string) $c->get('modules.dir'),
					static fn (): \PDO => $c->get(\PDO::class),
					$tenant,
					$c->get(Logger::class),
					bfm_core_version(),
					$basePath . '/storage/cache/sheets',
					$basePath,
					(bool) $c->get('modules.load'),
					);

				$registry = PermissionRegistry::core();
				$modules->addPermissions($registry);

				return $made[$accountId] = $registry;
				};
			});

		$c->shared(RoleStore::class, static function (Container $c): RoleStore
			{
			return new RoleStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(UserAccessStore::class, static function (Container $c): UserAccessStore
			{
			return new UserAccessStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(UserLinkStore::class, static function (Container $c): UserLinkStore
			{
			return new UserLinkStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(ProjectStore::class, static function (Container $c): ProjectStore
			{
			return new ProjectStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(MembershipStore::class, static function (Container $c): MembershipStore
			{
			return new MembershipStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		// --- projects and settings (C1) --------------------------------------
		// Stores and the purger are machinery. Pages get ProjectService and
		// SettingsService (Deps::projects(), Deps::settings()), built with
		// Permissions as the guard.
		$c->shared(ProjectStatusStore::class, static function (Container $c): ProjectStatusStore
			{
			return new ProjectStatusStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(ProjectLevelStore::class, static function (Container $c): ProjectLevelStore
			{
			return new ProjectLevelStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(ProjectVisitStore::class, static function (Container $c): ProjectVisitStore
			{
			return new ProjectVisitStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(ProjectPurger::class, static function (Container $c): ProjectPurger
			{
			return new ProjectPurger($c->get(\PDO::class), $c->get(ItemPurger::class), $c->get(CommentPurger::class));
			});

		$c->shared(ItemPurger::class, static function (Container $c): ItemPurger
			{
			return new ItemPurger($c->get(\PDO::class), $c->get(CommentPurger::class));
			});

		$c->shared(CommentPurger::class, static function (Container $c): CommentPurger
			{
			return new CommentPurger($c->get(\PDO::class), $c->get(\Bfm\Core\Files\FilePurger::class));
			});

		// C4 section 6: every purger shares this one, so names removed in a
		// purge are deleted from disk after the commit (Transaction books it).
		$c->shared(\Bfm\Core\Files\FilePurger::class, static function (Container $c): \Bfm\Core\Files\FilePurger
			{
			return new \Bfm\Core\Files\FilePurger($c->get(\PDO::class), $c->get(FileStorage::class), $c->get(Transaction::class));
			});

		// --- items (C2) -------------------------------------------------------
		// Stores are machinery. Pages will get ItemService (Deps::items(),
		// step 4), built with Permissions as the guard.
		$c->shared(ItemStore::class, static function (Container $c): ItemStore
			{
			return new ItemStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(AssigneeStore::class, static function (Container $c): AssigneeStore
			{
			return new AssigneeStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(SettingsStore::class, static function (Container $c): SettingsStore
			{
			return new SettingsStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(Settings::class, static function (Container $c): Settings
			{
			return new Settings($c->get(SettingsStore::class), $c->get(Logger::class));
			});

		// UPD Part 2: updates. The checker is machinery (the whole site's; no
		// account); UpdateService asks who before it answers. Deps::updates().
		$c->shared(\Bfm\Core\Update\UpdateChecker::class, static function (Container $c) use ($basePath): \Bfm\Core\Update\UpdateChecker
			{
			return new \Bfm\Core\Update\UpdateChecker(
				new \Bfm\Core\Update\HttpsReader(),
				\Bfm\Core\Update\UpdateStore::forPackage($basePath),
				\Bfm\Core\Update\ReleaseKeys::shipped(),
				bfm_core_version(),
				);
			});

		// UPD Part 6: small fixes by themselves, for UpdateJob. Machinery: everything
		// it reads and writes is the first account's (one copy of the code serves
		// every account), and it mails that account's Owners.
		$c->shared(\Bfm\Core\Update\UpdateAuto::class, static function (Container $c) use ($basePath, $config): \Bfm\Core\Update\UpdateAuto
			{
			$pdo    = $c->get(\PDO::class);
			$logger = $c->get(Logger::class);
			$first  = static function () use ($pdo): TenantContext
				{
				$tenant = new TenantContext();
				$tenant->bind((int) $pdo->query('SELECT MIN(`id`) FROM `accounts`')->fetchColumn());

				return $tenant;
				};
			$zone = static fn (): string => (string) ($pdo->query('SELECT `timezone` FROM `accounts` ORDER BY `id` LIMIT 1')->fetchColumn() ?: 'UTC');

			return new \Bfm\Core\Update\UpdateAuto(
				$c->get(\Bfm\Core\Update\UpdateChecker::class),
				new \Bfm\Core\Update\UpdateStarter($basePath),
				\Bfm\Core\Update\UpdateStore::forPackage($basePath),
				static fn (): bool => (new Settings(new SettingsStore($pdo, $first()), $logger))->bool('updates.auto'),
				$zone,
				static fn (): array => ['mariadb' => (new Platform($pdo))->version, 'database' => (new \Bfm\Core\Update\DatabaseBackup($pdo, ''))->size()],
				static function (string $from, string $to) use ($pdo, $first): void
					{
					(new ActivityLog($pdo, $first(), null))->withLabel(\Bfm\Core\Update\UpdateAuto::LABEL)
						->record('site.update_begun', 'setting', null, null, ['from' => $from, 'to' => $to], name: $to);
					},
				// Each active Owner of the first account with a confirmed address.
				static function (string $template, array $data) use ($c, $pdo, $first, $basePath, $config, $logger): int
					{
					$tenant  = $first();
					$account = $tenant->accountId();
					$mail    = $c->get(MailConfig::class);
					$siteUrl = rtrim((string) ($config['app']['url'] ?? ''), '/');
					$mailer  = new Mailer($c->get(Engine::class), new MailQueue($pdo, $tenant, $mail->makeTransport($basePath . '/storage', $logger), $mail->builder(), $logger),
						$mail, $siteUrl, static function () use ($pdo, $account): string
							{
							$s = $pdo->prepare('SELECT `name` FROM `accounts` WHERE `id` = :a');
							$s->execute(['a' => $account]);

							return (string) $s->fetchColumn();
							});
					$n = 0;

					foreach (\Bfm\Core\Update\UpdateAuto::owners($pdo, $account) as ['name' => $name, 'address' => $address])
						{
						$n += $mailer->queue('notice.update', $address, $template, $data + ['displayName' => $name, 'updatesUrl' => $siteUrl . '/admin/updates'], $name) === null ? 0 : 1;
						}

					return $n;
					},
				);
			});

		$c->shared(\Bfm\Core\Update\UpdateService::class, static function (Container $c) use ($basePath): \Bfm\Core\Update\UpdateService
			{
			return new \Bfm\Core\Update\UpdateService(
				static fn (): bool => $c->get(\Bfm\Core\Modules\ModuleAdminService::class)->mayUse(),
				$c->get(\Bfm\Core\Update\UpdateChecker::class),
				static fn (): Platform => $c->get(Platform::class),
				$c->get(Permissions::class),
				$c->get(UserAccessStore::class),
				$c->get(Settings::class),
				$c->get(SettingsStore::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
				new \Bfm\Core\Update\UpdateStarter($basePath),
				\Bfm\Core\Update\UpdateStore::forPackage($basePath),
				$c->get(SessionContext::class),
				$c->get(LoginThrottle::class),
				$c->get(CredentialStore::class),
				static fn (): int => (new \Bfm\Core\Update\DatabaseBackup($c->get(\PDO::class), ''))->size(),
				);
			});

		// M3 Part 6a (Q7 A): the Look tab. Deps::look().
		$c->shared(\Bfm\Core\Settings\LookService::class, static function (Container $c) use ($basePath): \Bfm\Core\Settings\LookService
			{
			return new \Bfm\Core\Settings\LookService(
				$c->get(Permissions::class),
				$c->get(PermissionEngine::class),
				$c->get(SessionContext::class),
				$c->get(TenantContext::class),
				$c->get(\Bfm\Core\Settings\ThemeChoice::class),
				$c->get(SettingsStore::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
				$basePath,
				bfm_core_version(),
				$c->get(Compiler::class),
				$c->get(\Bfm\Core\Settings\SiteLogo::class),
				$c->get(FileStorage::class),
				$c->get(FileSaver::class),
				$c->get(StoredFileStore::class),
				$c->get(FilesConfig::class),
				$c->get(\Bfm\Core\Settings\SiteAccent::class),
				$c->get(\Bfm\Core\Settings\SiteColors::class),
				$c->get(ThemeAssets::class),
				$c->get(ThemeResolver::class),
				);
			});

		// M3 Part 6c (Q8 A): the account's accent color, read once a request
		// for the page's stylesheet list (themeStyles) and for
		// /look/accent/<version>.
		$c->shared(\Bfm\Core\Settings\SiteAccent::class, static function (Container $c): \Bfm\Core\Settings\SiteAccent
			{
			return new \Bfm\Core\Settings\SiteAccent(
				$c->get(SettingsStore::class),
				$c->get(TenantContext::class),
				$c->get(ThemeAssets::class),
				);
			});

		// LOOK Part 6c: the account's four colors, read once a request for the
		// page's stylesheet list (themeStyles) and for /look/colors/<version>.
		$c->shared(\Bfm\Core\Settings\SiteColors::class, static function (Container $c): \Bfm\Core\Settings\SiteColors
			{
			return new \Bfm\Core\Settings\SiteColors(
				$c->get(SettingsStore::class),
				$c->get(TenantContext::class),
				$c->get(ThemeAssets::class),
				);
			});

		// M3 Part 6b (Q8 A): the account's logo, read once a request for the
		// top bar (shared as siteLogo) and for /look/logo/<version>.
		$c->shared(\Bfm\Core\Settings\SiteLogo::class, static function (Container $c): \Bfm\Core\Settings\SiteLogo
			{
			return new \Bfm\Core\Settings\SiteLogo(
				$c->get(SettingsStore::class),
				$c->get(TenantContext::class),
				$c->get(StoredFileStore::class),
				$c->get(FileStorage::class),
				);
			});

		$c->shared(PermissionEngine::class, static function (Container $c): PermissionEngine
			{
			return new PermissionEngine(
				$c->get(PermissionRegistry::class),
				$c->get(RoleStore::class),
				$c->get(UserAccessStore::class),
				$c->get(ProjectStore::class),
				$c->get(MembershipStore::class),
				$c->get(Logger::class),
			);
			});

		$c->shared(Permissions::class, static function (Container $c): Permissions
			{
			return new Permissions($c->get(PermissionEngine::class), $c->get(SessionContext::class));
			});

		// Acting for someone (B3 step 6), via Deps::actingFor().
		$c->shared(ActingForService::class, static function (Container $c): ActingForService
			{
			return new ActingForService(
				$c->get(SessionContext::class),
				$c->get(SessionStore::class),
				$c->get(UserLinkStore::class),
				$c->get(UserAccessStore::class),
				$c->get(PermissionEngine::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
			);
			});

		// The role editor, the "why" page and the temporary members page (B3
		// Part 2). Built with Permissions as the guard, so every change is
		// checked against the logged-in person; the bin tools build their own
		// with ToolAccess (core/Cli/ToolContext.php), never these.
		$c->shared(RoleService::class, static function (Container $c): RoleService
			{
			return new RoleService(
				$c->get(Permissions::class),
				$c->get(RoleStore::class),
				$c->get(UserAccessStore::class),
				$c->get(UserLinkStore::class),
				$c->get(PermissionEngine::class),
				$c->get(PermissionRegistry::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
				$c->get(SessionContext::class),
				// M1 Part 6 step 13: a grant of a module that is off here is
				// named as that on the role editor, not as "provided by nothing".
				static fn (): array => $c->get(\Bfm\Core\Modules\ModuleRegistry::class)->readyPermissions(),
			);
			});

		$c->shared(MembershipService::class, static function (Container $c): MembershipService
			{
			return new MembershipService(
				$c->get(Permissions::class),
				$c->get(MembershipStore::class),
				$c->get(ProjectStore::class),
				$c->get(RoleStore::class),
				$c->get(UserAccessStore::class),
				$c->get(PermissionEngine::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
				$c->get(SessionContext::class),
			);
			});

		$c->shared(ProjectService::class, static function (Container $c): ProjectService
			{
			return new ProjectService(
				$c->get(Permissions::class),
				$c->get(ProjectStore::class),
				$c->get(ProjectStatusStore::class),
				$c->get(ProjectLevelStore::class),
				$c->get(ItemStore::class),
				$c->get(ProjectVisitStore::class),
				$c->get(MembershipStore::class),
				$c->get(RoleStore::class),
				$c->get(UserAccessStore::class),
				$c->get(PermissionEngine::class),
				$c->get(ProjectPurger::class),
				$c->get(Settings::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
				$c->get(SessionContext::class),
				$c->get(AssigneeStore::class),
				// C4 step 14 (Q5 B): Copy project copies files.
				new \Bfm\Core\Files\FileCopier($c->get(\PDO::class), $c->get(TenantContext::class)),
				// C5 (Q2 C): Copy project copies tag lists and tags.
				$c->get(TagService::class),
				// M1 Part 13 step 23b: the kinds of the modules on here.
				$c->get(\Bfm\Core\Modules\ModuleKinds::class),
			);
			});

		$c->shared(ItemService::class, static function (Container $c): ItemService
			{
			return new ItemService(
				$c->get(Permissions::class),
				$c->get(ItemStore::class),
				$c->get(AssigneeStore::class),
				$c->get(ProjectLevelStore::class),
				$c->get(UserAccessStore::class),
				$c->get(PermissionEngine::class),
				$c->get(ItemPurger::class),
				$c->get(Settings::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
				$c->get(SessionContext::class),
				$c->get(UserLinkStore::class),
				// C5: tags move with items.
				$c->get(TagService::class),
				);
			});

		// --- tags (C5) -------------------------------------------------------
		// TagStore and TagKinds are machinery. Pages get TagService
		// (Deps::tags()), built with Permissions as the guard. TagKinds
		// reaches ItemService, DiscussionService and FileService through
		// closures, as CommentKinds, so each of them may hold TagService for
		// moves.
		$c->shared(TagStore::class, static function (Container $c): TagStore
			{
			return new TagStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(TagKinds::class, static function (Container $c): TagKinds
			{
			$kinds = TagKinds::core(
				static fn (int $id): \Bfm\Core\Tags\TagThing => $c->get(ItemService::class)->tagThing($id),
				static fn (int $id): \Bfm\Core\Tags\TagThing => $c->get(DiscussionService::class)->tagThing($id),
				static fn (int $id): \Bfm\Core\Tags\TagThing => $c->get(FileService::class)->tagThing($id),
				);

			// M1 Part 10b step 20d (P10b-Q5 A to Q7 A): each module table drawn for
			// this account that takes tags, through ModuleThing, as CommentKinds'
			// module kinds. None before the session is known (BFM Cron, a tool).
			$kinds->later(static function (TagKinds $k) use ($c): void
				{
				if (!$c->get(SessionContext::class)->isResolved())
					{
					return;
					}

				$things = $c->get(\Bfm\Core\Modules\ModuleThing::class);

				foreach ($things->registrations('tags') as $kind => $r)
					{
					$k->add($kind, $r['noun'], 'm_' . $kind, 'm_' . $kind . '_tags', 'row_id', $r['view'],
						static fn (int $id): \Bfm\Core\Tags\TagThing => $things->tagThing($kind, $id), $r['project']);
					}
				});

			return $kinds;
			});

		$c->shared(TagService::class, static function (Container $c): TagService
			{
			return new TagService(
				$c->get(Permissions::class),
				$c->get(TagKinds::class),
				$c->get(TagStore::class),
				$c->get(PermissionEngine::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
				);
			});

		// --- comments and discussions (C3) -----------------------------------
		// Stores, the purger and CommentKinds are machinery. Pages get
		// CommentService and DiscussionService (Deps::comments(),
		// Deps::discussions()), built with Permissions as the guard.
		// CommentKinds reaches ItemService and DiscussionService through
		// closures, so DiscussionService may hold CommentService.
		$c->shared(CommentKinds::class, static function (Container $c): CommentKinds
			{
			$kinds = CommentKinds::core(
				static fn (int $id): \Bfm\Core\Comments\CommentThing => $c->get(ItemService::class)->commentThing($id),
				static fn (int $id): \Bfm\Core\Comments\CommentThing => $c->get(DiscussionService::class)->commentThing($id),
				static function (int $id) use ($c): void
					{
					$c->get(DiscussionStore::class)->touch($id);
					},
				// C4 step 13 (Q4 B): comments on free-standing files.
				static fn (int $id): \Bfm\Core\Comments\CommentThing => $c->get(FileService::class)->commentThing($id),
				);

			// M1 Part 10b step 20c (P10b-Q5 A to Q7 A): each module table drawn for
			// this account that takes comments, through ModuleThing, the first time
			// a kind core does not hold is asked for. None before the session is
			// known (BFM Cron, a tool): their comments answer 404 there.
			$kinds->later(static function (CommentKinds $k) use ($c): void
				{
				if (!$c->get(SessionContext::class)->isResolved())
					{
					return;
					}

				$things = $c->get(\Bfm\Core\Modules\ModuleThing::class);

				foreach ($things->registrations('comments') as $kind => $r)
					{
					$k->add($kind, $r['noun'], 'm_' . $kind, 'm_' . $kind . '_comments', 'row_id', 'm_' . $kind . '_seen', $r['view'],
						static fn (int $id): \Bfm\Core\Comments\CommentThing => $things->commentThing($kind, $id), null, null, $r['project']);
					}
				});

			return $kinds;
			});

		$c->shared(CommentStore::class, static function (Container $c): CommentStore
			{
			return new CommentStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(MentionStore::class, static function (Container $c): MentionStore
			{
			return new MentionStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(VersionStore::class, static function (Container $c): VersionStore
			{
			return new VersionStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(SeenStore::class, static function (Container $c): SeenStore
			{
			return new SeenStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(DiscussionStore::class, static function (Container $c): DiscussionStore
			{
			return new DiscussionStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(CommentService::class, static function (Container $c) use ($config): CommentService
			{
			// C8 (Q22 A): a mention links to the person's page when the
			// reader may open it. Markdown writes the address as it is, so
			// it carries the install's folder.
			$base = BasePath::fromAppUrl((string) ($config['app']['url'] ?? ''));

			return new CommentService(
				$c->get(Permissions::class),
				$c->get(CommentKinds::class),
				$c->get(CommentStore::class),
				$c->get(MentionStore::class),
				$c->get(VersionStore::class),
				$c->get(SeenStore::class),
				$c->get(UserAccessStore::class),
				$c->get(MembershipStore::class),
				$c->get(PermissionEngine::class),
				$c->get(Settings::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
				static function (int $id) use ($c, $base): ?string
					{
					$href = $c->get(\Bfm\Core\People\PersonPages::class)->href($id);

					return $href === null ? null : $base . $href;
					},
			);
			});

		// C8 (Q22 A, section 10): a person's page and whether a name links
		// to it, for the person making the request (Deps::personPages()).
		$c->shared(\Bfm\Core\People\PersonPages::class, static function (Container $c): \Bfm\Core\People\PersonPages
			{
			return new \Bfm\Core\People\PersonPages(
				$c->get(Permissions::class),
				$c->get(PermissionEngine::class),
				$c->get(UserAccessStore::class),
			);
			});

		$c->shared(DiscussionService::class, static function (Container $c): DiscussionService
			{
			return new DiscussionService(
				$c->get(Permissions::class),
				$c->get(DiscussionStore::class),
				$c->get(CommentService::class),
				$c->get(CommentStore::class),
				$c->get(UserAccessStore::class),
				$c->get(PermissionEngine::class),
				$c->get(CommentPurger::class),
				$c->get(Settings::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
				// C5: tags move with discussions.
				$c->get(TagService::class),
			);
			});

		$c->shared(SettingsService::class, static function (Container $c): SettingsService
			{
			return new SettingsService(
				$c->get(Permissions::class),
				$c->get(Settings::class),
				$c->get(SettingsStore::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
				// C5 P-3 B: the count shown before lowering "Keep the log for".
				$c->get(\Bfm\Core\Log\LogRetention::class),
				$c->get(TenantContext::class),
			);
			});

		// C8 General tab (Q19 A): the site's name and time zone, on the
		// accounts row, and "Set on the server": what only config.php holds,
		// named by key, with a value only where it is not a secret.
		$c->shared(\Bfm\Core\Settings\AccountSettingsService::class, static function (Container $c) use ($config): \Bfm\Core\Settings\AccountSettingsService
			{
			$mail  = (array) ($config['mail'] ?? []);
			$tr    = (string) ($mail['transport'] ?? 'none');
			$facts = [
				['what' => 'Database', 'key' => "'db'", 'value' => (string) ($config['db']['database'] ?? '') . ' on ' . (string) ($config['db']['host'] ?? '')],
				['what' => 'Mail server', 'key' => "'mail'", 'value' => $tr === 'smtp' ? 'smtp, ' . (string) ($mail['smtp']['host'] ?? '') : $tr],
				['what' => 'Sender name and address of mail', 'key' => "'mail' => 'from_name', 'from'", 'value' => (string) ($mail['from_name'] ?? 'BlueFusionMetrics') . ' <' . (string) ($mail['from'] ?? '') . '>'],
				['what' => 'The site\'s web address', 'key' => "'app' => 'url'", 'value' => (string) ($config['app']['url'] ?? '')],
				['what' => 'The secret key', 'key' => "'app' => 'secret_key'", 'value' => preg_match('/\A[0-9a-f]{64}\z/', (string) ($config['app']['secret_key'] ?? '')) === 1 ? 'set (not shown)' : 'NOT SET'],
				['what' => 'How scheduled work runs (BFM Cron)', 'key' => "'cron' => 'mode'", 'value' => (string) ($config['cron']['mode'] ?? 'bfm')],
				['what' => 'Error pages', 'key' => "'app' => 'error_pages'", 'value' => (string) ($config['app']['error_pages'] ?? 'themed')],
				];

			if (AuthConfig::configBlockPresent($config))
				{
				$facts[] = ['what' => 'Old login settings: no longer read (the Logins tab holds them); the block can be deleted', 'key' => "'auth'", 'value' => 'still there'];
				}

			return new \Bfm\Core\Settings\AccountSettingsService(
				$c->get(Permissions::class),
				$c->get(\PDO::class),
				$c->get(TenantContext::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
				$facts,
			);
			});

		// C8 people core (Part 1): every change to a person, for the People
		// pages (Deps::people()) with Permissions as the guard; the bin tools
		// build their own with ToolAccess (Part 3). PeopleStore is machinery.
		// Part 2: invitations, login help, contact addresses, Owners and
		// "responsible for" through the same service (RoleService and
		// MembershipService are the Permissions-guarded ones, so their own
		// checks apply too).
		$c->shared(\Bfm\Core\People\PeopleStore::class, static function (Container $c): \Bfm\Core\People\PeopleStore
			{
			return new \Bfm\Core\People\PeopleStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(\Bfm\Core\People\PeopleService::class, static function (Container $c) use ($config): \Bfm\Core\People\PeopleService
			{
			return new \Bfm\Core\People\PeopleService(
				$c->get(Permissions::class),
				$c->get(\Bfm\Core\People\PeopleStore::class),
				$c->get(UserAccessStore::class),
				$c->get(RoleStore::class),
				$c->get(SessionStore::class),
				$c->get(PermissionEngine::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
				new PasswordPolicy(),
				(string) parse_url((string) ($config['app']['url'] ?? ''), PHP_URL_HOST),
				$c->get(RoleService::class),
				$c->get(MembershipService::class),
				$c->get(UserLinkStore::class),
				$c->get(CredentialStore::class),
				$c->get(EmailTokens::class),
				$c->get(ContactMail::class),
				$c->get(ResetRequests::class),
				$c->get(LoginThrottle::class),
				$c->get(PasskeyStore::class),
				$c->get(SecurityNotices::class),
				new \Bfm\Core\Notify\NotificationStore($c->get(\PDO::class), $c->get(TenantContext::class)),
				$c->get(\Bfm\Core\Notify\NotifyKinds::class),
				$c->get(Mailer::class),
				$c->get(AuthConfig::class),
				$c->get(Logger::class),
				// Part 3 (P-1 A): Remove personal details changes the log's
				// written names through the only class allowed to.
				$c->get(\Bfm\Core\Log\LogRetention::class),
				// M1 Part 10b step 20d: a person's mail choices list the kinds of
				// the modules on for the account.
				static fn (): array => $c->get(\Bfm\Core\Modules\ModuleRowWho::class)->onModules(),
			);
			});

		// C8 Part 2: the invitation link's page (public), via
		// Deps::invitations(). Acts only on the person a live link belongs to.
		$c->shared(\Bfm\Core\People\InvitationService::class, static function (Container $c) use ($config): \Bfm\Core\People\InvitationService
			{
			return new \Bfm\Core\People\InvitationService(
				$c->get(EmailTokens::class),
				$c->get(\Bfm\Core\People\PeopleStore::class),
				$c->get(CredentialStore::class),
				$c->get(SessionStore::class),
				$c->get(LoginThrottle::class),
				new PasswordPolicy(),
				(string) parse_url((string) ($config['app']['url'] ?? ''), PHP_URL_HOST),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
				// Part 3 (Q17 A): a first login records the browser.
				$c->get(\Bfm\Core\Auth\NewBrowserCheck::class),
			);
			});

		// The only code that removes log entries (C5 Q14 C). Machinery: the
		// cleanup job runs it; SettingsService asks it only for a count.
		$c->shared(\Bfm\Core\Log\LogRetention::class, static function (Container $c): \Bfm\Core\Log\LogRetention
			{
			return new \Bfm\Core\Log\LogRetention($c->get(\PDO::class), $c->get(\Bfm\Core\Log\Actions::class));
			});

		$c->shared(AccessReport::class, static function (Container $c): AccessReport
			{
			return new AccessReport(
				$c->get(Permissions::class),
				$c->get(PermissionEngine::class),
				$c->get(RoleStore::class),
				$c->get(UserAccessStore::class),
				$c->get(UserLinkStore::class),
				$c->get(MembershipStore::class),
				$c->get(ProjectStore::class),
				$c->get(SessionContext::class),
				// M1 Part 13 step 23d (P13-Q8 A, Q9 A): the module lines. Never
				// throws: a fault is logged and the page says the lines could not
				// be worked out, so the rest of the page still answers.
				// M1 Part 14 step 24g: ModuleWhy takes its words from bfm_label().
				static function (int $person, ?int $projectId, int $reader, \Closure $nameOf) use ($c): array
					{
					try
						{
						$why = $c->get(\Bfm\Core\Modules\ModuleWhy::class);

						return ['modules' => $why->lines($person, $projectId, $reader, $nameOf), 'notShown' => $why->notShown(),
							'fault' => false];
						}
					catch (\Throwable $e)
						{
						$c->get(Logger::class)->logThrowable('error', $e, 'The why page\'s module lines could not be worked out.');

						return ['modules' => [], 'notShown' => [], 'fault' => true];
						}
					},
			);
			});

		// The why page's module lines (M1 Part 13 step 23d): owned tables by
		// OwnerRule for a named person, and the modules not working here.
		// Machinery: never on Deps; AccessReport asks it through its closure.
		$c->shared(\Bfm\Core\Modules\ModuleWhy::class, static function (Container $c): \Bfm\Core\Modules\ModuleWhy
			{
			return new \Bfm\Core\Modules\ModuleWhy(
				$c->get(\Bfm\Core\Modules\ModuleRegistry::class),
				static fn (): \PDO => $c->get(\PDO::class),
				$c->get(PermissionEngine::class),
				static fn (int $id): array => $c->get(UserLinkStore::class)->responsibleFor($id),
				);
			});

		// --- files (C4) ------------------------------------------------------
		// FilesConfig validates the optional 'files' block once; a bad value
		// stops the boot with a message naming it. FileStorage is machinery;
		// index.php has it check its folder on every boot. The stores and
		// FileSaver are machinery too: FileSaver builds this account's
		// FileIntake (its kind rules hold the account's file_kinds rows) and
		// saves checked uploads. Pages get FileService (Deps::files()), built
		// with Permissions as the guard, never these. FileKinds reaches
		// ItemService and CommentService through closures, as CommentKinds.
		$c->shared(FilesConfig::class, static function () use ($config, $basePath): FilesConfig
			{
			return FilesConfig::fromConfig($config, $basePath);
			});

		$c->shared(FileStorage::class, static function (Container $c) use ($basePath): FileStorage
			{
			return new FileStorage($c->get(FilesConfig::class)->storage, $basePath . DIRECTORY_SEPARATOR . 'public');
			});

		$c->shared(StoredFileStore::class, static function (Container $c): StoredFileStore
			{
			return new StoredFileStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(FileStore::class, static function (Container $c): FileStore
			{
			return new FileStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(FileVersionStore::class, static function (Container $c): FileVersionStore
			{
			return new FileVersionStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(FolderStore::class, static function (Container $c): FolderStore
			{
			return new FolderStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(FileLinkStore::class, static function (Container $c): FileLinkStore
			{
			return new FileLinkStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(FileKindStore::class, static function (Container $c): FileKindStore
			{
			return new FileKindStore($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(FileSaver::class, static function (Container $c): FileSaver
			{
			return new FileSaver(
				$c->get(FileStorage::class),
				$c->get(FilesConfig::class),
				$c->get(Settings::class),
				$c->get(FileKindStore::class),
				$c->get(StoredFileStore::class),
				$c->get(FileStore::class),
				$c->get(FileVersionStore::class),
				$c->get(Transaction::class),
			);
			});

		$c->shared(FileKinds::class, static function (Container $c): FileKinds
			{
			$kinds = FileKinds::core(
				static fn (int $id): \Bfm\Core\Files\FileThing => $c->get(ItemService::class)->fileThing($id),
				static fn (int $id): \Bfm\Core\Files\FileThing => $c->get(CommentService::class)->fileThing($id),
				);

			// M1 Part 10b step 20c: each module table drawn for this account that
			// takes files, as CommentKinds' module kinds above.
			$kinds->later(static function (FileKinds $k) use ($c): void
				{
				if (!$c->get(SessionContext::class)->isResolved())
					{
					return;
					}

				$things = $c->get(\Bfm\Core\Modules\ModuleThing::class);

				foreach ($things->registrations('files') as $kind => $r)
					{
					$k->add($kind, $r['noun'], 'm_' . $kind, 'm_' . $kind . '_files', 'row_id', $r['view'],
						static fn (int $id): \Bfm\Core\Files\FileThing => $things->fileThing($kind, $id), $r['project']);
					}
				});

			return $kinds;
			});

		$c->shared(FileService::class, static function (Container $c): FileService
			{
			return new FileService(
				$c->get(Permissions::class),
				$c->get(FileKinds::class),
				$c->get(FileStore::class),
				$c->get(FileVersionStore::class),
				$c->get(StoredFileStore::class),
				$c->get(FolderStore::class),
				$c->get(FileSaver::class),
				$c->get(CommentService::class),
				$c->get(CommentKinds::class),
				$c->get(UserAccessStore::class),
				$c->get(PermissionEngine::class),
				$c->get(ActivityLog::class),
				$c->get(UserLinkStore::class),
				$c->get(FileStorage::class),
				$c->get(Settings::class),
				$c->get(Transaction::class),
				$c->get(\Bfm\Core\Files\FilePurger::class),
				new \Bfm\Core\Files\FileHolds($c->get(FileStorage::class)),
				// C5: tags move with files and folders.
				$c->get(TagService::class),
			);
			});

		// No-login links (C4 step 10). FileLinkAttempts (wrong codes per
		// network address, the login lockout's numbers) is machinery. Pages
		// get FileLinkService (Deps::fileLinks()), built with Permissions as
		// the guard for making and withdrawing; opening a link asks no
		// person. The address in a new link comes from app.url, never the
		// request (as mail links).
		$c->shared(FileLinkAttempts::class, static function (Container $c): FileLinkAttempts
			{
			return new FileLinkAttempts($c->get(\PDO::class), $c->get(TenantContext::class), $c->get(AuthConfig::class));
			});

		$c->shared(FileLinkService::class, static function (Container $c) use ($config): FileLinkService
			{
			return new FileLinkService(
				$c->get(Permissions::class),
				$c->get(FileService::class),
				$c->get(FileLinkStore::class),
				$c->get(FileLinkAttempts::class),
				$c->get(FileStore::class),
				$c->get(FileVersionStore::class),
				$c->get(StoredFileStore::class),
				$c->get(FolderStore::class),
				$c->get(FileKinds::class),
				$c->get(CommentKinds::class),
				$c->get(UserAccessStore::class),
				$c->get(PermissionEngine::class),
				$c->get(Settings::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
				$c->get(FileStorage::class),
				(string) ($config['app']['url'] ?? ''),
			);
			});

		// The two Files settings pages (C4 step 15). settings.manage, checked
		// by the service; saving settings goes through SettingsService, so
		// the same rule and log row apply as on the general Settings page.
		$c->shared(\Bfm\Core\Files\FileSettingsService::class, static function (Container $c): \Bfm\Core\Files\FileSettingsService
			{
			return new \Bfm\Core\Files\FileSettingsService(
				$c->get(Permissions::class),
				$c->get(SettingsService::class),
				$c->get(Settings::class),
				$c->get(FileKindStore::class),
				$c->get(StoredFileStore::class),
				$c->get(FileVersionStore::class),
				$c->get(FilesConfig::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
			);
			});

		// The activity feeds and the Site log (C5 Part 3). LogReader and
		// FeedLookup read without asking who is reading, so they stay
		// machinery; pages get FeedService (Deps::feed()), built with
		// Permissions as the guard, which checks every entry against the
		// reader when the page is shown.
		// M1 Part 10 step 19a (P10-Q3 A): every ready module's log lines join
		// the list through its add path, asked only when a name is not core's
		// or a whole list is wanted (Actions' header).
		$c->shared(\Bfm\Core\Log\Actions::class, static function (Container $c): \Bfm\Core\Log\Actions
			{
			return new \Bfm\Core\Log\Actions(null, static function (\Bfm\Core\Log\Actions $actions) use ($c): void
				{
				$c->get(\Bfm\Core\Modules\ModuleRegistry::class)->addLogLines($actions);
				});
			});

		// C6: the kinds of notification and their starting choices. Holds no
		// data about anyone; the "Email me about" page (Part 2) reads it.
		// M1 Part 10b step 20d (P10b-Q8 A): every ready module's own kinds
		// (module.json `notify`), site-wide, since BFM Cron tells people in
		// every account; pages keep those of modules on for the account.
		$c->shared(\Bfm\Core\Notify\NotifyKinds::class, static function (Container $c): \Bfm\Core\Notify\NotifyKinds
			{
			return new \Bfm\Core\Notify\NotifyKinds(null, static function (\Bfm\Core\Notify\NotifyKinds $kinds) use ($c): void
				{
				foreach ($c->get(\Bfm\Core\Modules\ModuleRegistry::class)->readyModules() as $id => $m)
					{
					foreach ((array) ($m['notify'] ?? []) as $name => $n)
						{
						$kinds->addModule((string) $id, (string) $name, (string) $n['label'], (string) $n['start'],
							array_map('strval', (array) $n['lines']), array_map('strval', (array) $n['who']));
						}
					}
				});
			});

		$c->shared(\Bfm\Core\Log\FeedService::class, static function (Container $c): \Bfm\Core\Log\FeedService
			{
			return new \Bfm\Core\Log\FeedService(
				new \Bfm\Core\Log\LogReader($c->get(\PDO::class), $c->get(TenantContext::class)),
				new \Bfm\Core\Log\FeedLookup($c->get(\PDO::class), $c->get(TenantContext::class)),
				$c->get(\Bfm\Core\Log\Actions::class),
				$c->get(Permissions::class),
				$c->get(PermissionEngine::class),
				$c->get(UserAccessStore::class),
				// C8 (Q22 A): the person in a line links to their page.
				static fn (int $id): ?string => $c->get(\Bfm\Core\People\PersonPages::class)->href($id),
				// M1 Part 10 step 19d (P10-Q5 A): a module's lines show only
				// while it is on (drawn) for this account.
				static fn (string $id): bool => in_array($id, array_column($c->get('modules.drawn'), 'id'), true),
				// M1 Part 10b step 20c (P10b-Q6 A): a line about a comment or file
				// on a module row shows only to a reader who may open the row now.
				static fn (string $kind, array $ids): array => $c->get(\Bfm\Core\Modules\ModuleThing::class)->seen($kind, $ids),
				// M1 Part 17 step 27c (P17-Q2 A): a module's lines from before its
				// data was deleted here stay out of feeds. NOT TENANT-SCOPED by
				// class: the account is named in the query.
				static function () use ($c): array
					{
					$s = $c->get(\PDO::class)->prepare('SELECT `module_id`, `feed_from_log_id` FROM `account_modules`'
						. ' WHERE `account_id` = :a AND `feed_from_log_id` IS NOT NULL');
					$s->execute(['a' => $c->get(TenantContext::class)->accountId()]);

					return array_map('intval', $s->fetchAll(\PDO::FETCH_KEY_PAIR));
					},
				// M2 Part 3 step 3f (P3-Q1 A): a line about a comment or file on a
				// module row only while the row's page shows that part to the reader.
				static fn (string $kind, int $id, string $part): bool
					=> $c->get(\Bfm\Core\Modules\ModuleThing::class)->partShown($kind, $id, $part),
			);
			});

		// C6 Part 2: the Notifications page, the count, Follow buttons and
		// "Email me about". The store reads without asking who is reading,
		// so it stays machinery; pages get NotificationService
		// (Deps::notifications()), which decides whose rows and checks sight.
		$c->shared(\Bfm\Core\Notify\NotificationService::class, static function (Container $c) use ($stopLinks): \Bfm\Core\Notify\NotificationService
			{
			return new \Bfm\Core\Notify\NotificationService(
				$c->get(Permissions::class),
				$c->get(PermissionEngine::class),
				$c->get(SessionContext::class),
				new \Bfm\Core\Notify\NotificationStore($c->get(\PDO::class), $c->get(TenantContext::class)),
				new \Bfm\Core\Log\FeedLookup($c->get(\PDO::class), $c->get(TenantContext::class)),
				$c->get(\Bfm\Core\Notify\NotifyKinds::class),
				$c->get(\Bfm\Core\Log\Actions::class),
				$c->get(UserAccessStore::class),
				$c->get(Mailer::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
				// Part 3: the stop page checks the link's signature.
				$stopLinks(),
				// M1 Part 10b step 20d: module rows, by their pages' own rule.
				$c->get(\Bfm\Core\Modules\ModuleRowWho::class),
				// M2 Part 3 step 3f (P3-Q1 A): a comment on a module row shows its
				// first words only while the row's page shows its comments.
				static fn (string $kind, int $id): bool
					=> $c->get(\Bfm\Core\Modules\ModuleThing::class)->partShown($kind, $id, 'comments'),
				);
			});

		// Who may see a module row, for any person in this account (M1 Part 10b
		// step 20d): the Follow button, the Notifications page and its lines.
		// BFM Cron makes its own per account (the notify and mail jobs).
		$c->shared(\Bfm\Core\Modules\ModuleRowWho::class, static function (Container $c): \Bfm\Core\Modules\ModuleRowWho
			{
			return new \Bfm\Core\Modules\ModuleRowWho(
				$c->get(\PDO::class),
				static fn (): int => $c->get(TenantContext::class)->accountId(),
				$c->get(PermissionEngine::class),
				static fn (): array => $c->get(\Bfm\Core\Modules\ModuleRegistry::class)->readyModules(),
				);
			});

		// --- search (C7) -----------------------------------------------------
		// Machinery: the kinds registry (modules add theirs in M1), the one
		// writer of the search tables, what each log action refreshes, the
		// sweep (the cron job, the search page's catch-up, the reindex tool)
		// and the finding query. Pages get SearchService, never these.
		// M1 Part 10b step 20b: every ready module's searched tables join
		// the list the first time it is asked (a search, the sweep, a
		// rebuild), never on a page that only shows the top bar's box.
		// A table left out is said in the log at most once a day (a marker
		// file's date, as the old 'auth' block's notice): the sweep asks
		// every minute.
		$c->shared(\Bfm\Core\Search\SearchKinds::class, static function (Container $c) use ($basePath): \Bfm\Core\Search\SearchKinds
			{
			$kinds = \Bfm\Core\Search\SearchKinds::core();
			$kinds->later(static function (\Bfm\Core\Search\SearchKinds $k) use ($c, $basePath): void
				{
				$logger = $c->get(Logger::class);

				try
					{
					$modules = $c->get(\Bfm\Core\Modules\ModuleRegistry::class)->readyModules();
					}
				catch (\Throwable $e)
					{
					$logger->logThrowable('error', $e, 'Search: the ready modules could not be read; no module row is searched this time.');

					return;
					}

				\Bfm\Core\Search\ModuleSearchKinds::register($k, $c->get(\PDO::class), $modules,
					static function (string $line) use ($logger, $basePath): void
						{
						$mark = $basePath . '/storage/cache/search-module-' . substr(sha1($line), 0, 16);

						if (!is_file($mark) || (int) @filemtime($mark) < time() - 86400)
							{
							@touch($mark);
							$logger->log('warning', $line);
							}
						});
				});

			return $kinds;
			});

		$c->shared(\Bfm\Core\Search\SearchIndexer::class, static function (Container $c): \Bfm\Core\Search\SearchIndexer
			{
			return new \Bfm\Core\Search\SearchIndexer($c->get(\PDO::class), $c->get(\Bfm\Core\Search\SearchKinds::class));
			});

		$c->shared(\Bfm\Core\Search\SearchActions::class, static function (): \Bfm\Core\Search\SearchActions
			{
			return new \Bfm\Core\Search\SearchActions();
			});

		$c->shared(\Bfm\Core\Search\SearchSweep::class, static function (Container $c): \Bfm\Core\Search\SearchSweep
			{
			return new \Bfm\Core\Search\SearchSweep(
				$c->get(\PDO::class),
				$c->get(\Bfm\Core\Search\SearchIndexer::class),
				$c->get(\Bfm\Core\Search\SearchActions::class),
				$c->get(Logger::class),
				);
			});

		// Part 3: the finding query (machinery: it answers without asking who
		// is searching) and the search service pages get (Deps::search()),
		// which works out from Permissions what the searcher may find.
		$c->shared(\Bfm\Core\Search\SearchFinder::class, static function (Container $c): \Bfm\Core\Search\SearchFinder
			{
			return new \Bfm\Core\Search\SearchFinder($c->get(\PDO::class), $c->get(\Bfm\Core\Search\SearchKinds::class));
			});

		$c->shared(\Bfm\Core\Search\SearchService::class, static function (Container $c): \Bfm\Core\Search\SearchService
			{
			return new \Bfm\Core\Search\SearchService(
				$c->get(Permissions::class),
				$c->get(PermissionEngine::class),
				$c->get(TenantContext::class),
				$c->get(\Bfm\Core\Search\SearchFinder::class),
				$c->get(\Bfm\Core\Search\SearchSweep::class),
				$c->get(\Bfm\Core\Search\SearchIndexer::class),
				$c->get(UserAccessStore::class),
				$c->get(Logger::class),
				// M1 Part 10b step 20b: module rows on a results page, read again
				// as the reader through the host's own condition.
				static fn (string $kind, array $ids): array => $c->get(\Bfm\Core\Modules\ModuleThing::class)->seen($kind, $ids),
				// M2 Part 3 step 3f (P3-Q1 A): a module row's comments only while its
				// page shows them; a file only where its own page may be opened.
				static fn (string $kind, int $id, string $part): bool
					=> $c->get(\Bfm\Core\Modules\ModuleThing::class)->partShown($kind, $id, $part),
				static fn (int $fileId): bool => $c->get(FileService::class)->held($fileId),
				);
			});

		// C8 Part 3 (section 9): the Mail and Search tabs. MailLog is
		// machinery (the account's mail rows); SiteAdminService checks
		// settings.manage before it reads or changes anything.
		$c->shared(\Bfm\Core\Mail\MailLog::class, static function (Container $c): \Bfm\Core\Mail\MailLog
			{
			return new \Bfm\Core\Mail\MailLog($c->get(\PDO::class), $c->get(TenantContext::class));
			});

		$c->shared(\Bfm\Core\Settings\SiteAdminService::class, static function (Container $c): \Bfm\Core\Settings\SiteAdminService
			{
			return new \Bfm\Core\Settings\SiteAdminService(
				$c->get(Permissions::class),
				$c->get(\Bfm\Core\Mail\MailLog::class),
				$c->get(Mailer::class),
				$c->get(\Bfm\Core\Search\SearchSweep::class),
				$c->get(TenantContext::class),
				$c->get(UserAccessStore::class),
				$c->get(ActivityLog::class),
				$c->get(Transaction::class),
				);
			});

		// --- the per-request bridge handed to page functions -----------------
		// factory(), not shared(): a Deps is cheap and request-scoped. It
		// carries only safe handles -- logger, tenant, template engine, the
		// read-only session view -- by construction.
		$c->factory(Deps::class, static function (Container $c): Deps
			{
			return new Deps(
				$c->get(Logger::class),
				$c->get(TenantContext::class),
				$c->get(Engine::class),
				$c->get(SessionContext::class),
				$c->get(LoginService::class),
				$c->get(AccountService::class),
				$c->get(PasskeyService::class),
				$c->get(Mailer::class),
				$c->get(CronTrigger::class),
				$c->get(PasswordResetService::class),
				$c->get(ContactService::class),
				$c->get(Permissions::class),
				$c->get(ActingForService::class),
				$c->get(RoleService::class),
				$c->get(MembershipService::class),
				$c->get(AccessReport::class),
				$c->get(ProjectService::class),
				$c->get(SettingsService::class),
				$c->get(ItemService::class),
				$c->get(CommentService::class),
				$c->get(DiscussionService::class),
				$c->get(FileService::class),
				$c->get(FileLinkService::class),
				$c->get(\Bfm\Core\Files\FileSettingsService::class),
				$c->get(TagService::class),
				$c->get(\Bfm\Core\Log\FeedService::class),
				$c->get(\Bfm\Core\Notify\NotificationService::class),
				$c->get(\Bfm\Core\Search\SearchService::class),
				$c->get(\Bfm\Core\Settings\AccountSettingsService::class),
				$c->get(\Bfm\Core\People\PeopleService::class),
				$c->get(\Bfm\Core\People\InvitationService::class),
				$c->get(\Bfm\Core\Settings\SiteAdminService::class),
				$c->get(\Bfm\Core\People\PersonPages::class),
				$c->get(\Bfm\Core\Modules\ModuleAdminService::class),
				$c->get(\Bfm\Core\Modules\ModuleSettingsService::class),
				$c->get(\Bfm\Core\Modules\ModulePages::class),
				$c->get(\Bfm\Core\Modules\ModuleBin::class),
				$c->get(\Bfm\Core\Words\WordsService::class),
				$c->get(\Bfm\Core\Settings\LookService::class),
				$c->get(\Bfm\Core\Help\HelpService::class),
				$c->get(\Bfm\Core\Update\UpdateService::class),
				$c->get(AllowedOrigins::class),
				);
			});
		};
	};
