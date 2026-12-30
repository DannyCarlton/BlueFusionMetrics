<?php
declare(strict_types=1);

/**
 * Front controller.
 *
 * Three jobs, in order:
 *   0. While an update runs (updating/run.php is there), hand the request to
 *      the updater's own copy. FIRST, and these lines stay as they are from
 *      version to version: during an update this file may be the old one or
 *      the new one, and either must lead there (UPD Part 4).
 *   1. Install gate -- send an unconfigured site to the installer. Runs BEFORE
 *      bootstrap, because bootstrap needs config/config.php.
 *   2. Boot the application and let the HTTP layer handle the request.
 *
 * Everything the request path does lives in classes and page functions; this
 * file only wires the top level and sends what the kernel returns.
 */

$basePath = dirname(__DIR__);

if (!defined('BFM_UPDATING') && is_file($basePath . '/updating/run.php'))
	{
	$run = require $basePath . '/updating/run.php';        // first: it brings the class below with it
	\Bfm\Core\Update\UpdateScreen::answer($run, $basePath);
	exit;
	}

// -------------------------------------------------------------- install gate
//
// Two separate conditions, both meaning "not ready":
//   - no config/config.php      -> nothing configured
//   - no config/installed.lock  -> configured but the install never finished
//
// The lock case matters: someone who fills in the database step then closes the
// tab has a config file and an empty schema; the installer resumes there.

$configured = is_file($basePath . '/config/config.php');
$installed  = is_file($basePath . '/config/installed.lock');

if (!$configured || !$installed)
	{
	if (!is_file(__DIR__ . '/install.php'))
		{
		http_response_code(503);
		header('Content-Type: text/plain; charset=utf-8');
		exit(
			"This site is not installed, and public/install.php is missing.\n\n"
			. "Put public/install.php back from the package, then reload this page.\n"
		);
		}

	// 302, deliberately NOT 301: a cached permanent redirect would keep sending
	// users to install.php after installation completes, unfixable server-side.
	$dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
	header('Location: ' . $dir . '/install.php', true, 302);
	header('Cache-Control: no-store, no-cache, must-revalidate');
	exit;
	}

// ------------------------------------------------------------------ boot

require $basePath . '/core/bootstrap.php';

use Bfm\Core\Auth\AuthCookies;
use Bfm\Core\Container;
use Bfm\Core\Db\Connection;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Error\ErrorHandler;
use Bfm\Core\Files\FileStorage;
use Bfm\Core\Http\BasePath;
use Bfm\Core\Http\Kernel;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Router;
use Bfm\Core\Template\Engine;
use Bfm\Core\Tenancy\AccountResolver;

// Everything in the app runs in UTC; display converts per account (decision
// 2026-09-16). Set before anything can read the clock.
date_default_timezone_set('UTC');

$config = bfm_config();

// The container, wired by core/services.php.
$registrar = (require $basePath . '/core/services.php')($config);
$container = new Container();
$registrar($container);

// The error handler goes on FIRST -- before the database connection or anything
// else that can fail -- so no failure can escape as a raw PHP message. From
// here on, an uncaught throwable becomes a safe error page with a reference
// number, and the detail goes to the log (A1 Q11/Q12).
/** @var ErrorHandler $errors */
$errors = $container->get(ErrorHandler::class);
$errors->register();

// Login cookie names carry app.install_id (B2, P-7). Set before anything can
// ask for a name; a missing or bad id stops here with a message naming it.
AuthCookies::configure($config);

// The install's folder comes from app.url (Q-S2 A); one with unsafe
// characters stops here, with a message naming it.
BasePath::fromAppUrl((string) ($config['app']['url'] ?? ''));

// C4: uploads are kept outside public/, checked by real path (links and
// Windows junctions followed). A storage folder inside it, or one that
// cannot be written, stops here with a message naming both paths.
$container->get(FileStorage::class)->checkPlacement();

// Themed error pages (A2 Q7) unless config asks for the plain built-in page.
// The engine is fetched inside the closure, at the moment an error page is
// needed, so a broken engine or theme is caught by the handler's fallback
// instead of failing here at boot.
if ((string) ($config['app']['error_pages'] ?? 'themed') !== 'plain')
	{
	$errors->useThemedPages(static function (
		int $status,
		string $reason,
		string $message,
		string $reference,
		array $detail,
		?string $siteAddress = null,
	) use ($container): string
		{
		return $container->get(Engine::class)->render('errors/error', [
			'status'    => $status,
			'reason'    => $reason,
			'message'   => $message,
			'reference' => $reference,
			'detail'    => $detail,
			'siteAddress' => $siteAddress,
		]);
		});
	}

// Resolve and bind the tenant. A failure here (no database, no account) is an
// ordinary throwable now -> the error handler turns it into a 500/503 page.
$resolver = new AccountResolver(
	$container->get(\PDO::class),
	$container->get(TenantContext::class),
	(string) ($config['tenancy']['mode'] ?? 'single'),
);
$resolver->resolve();

// The router, loaded from core/routes.php.
$router = new Router((string) ($config['app']['url'] ?? ''));
(require $basePath . '/core/routes.php')()($router);

// M1 Part 6 step 14: a module page's address (Router::fallback) matches only
// for a module drawn for this account; anything else answers 404 as before.
// Asked only when no core address matched.
$router->acceptFallback(static fn (array $params): bool => in_array(
	(string) ($params['module'] ?? ''),
	array_column($container->get('modules.drawn'), 'id'),
	true,
));

// Hand off. The kernel runs the global middleware (core/middleware.php:
// security headers, session, CSRF), matches, runs the route's group
// middleware, calls the page function, and returns a Response; index.php
// sends it. HEAD sends headers without a body.
$kernel = new Kernel(
	$container,
	$router,
	require $basePath . '/core/middleware.php',
	$basePath . '/core/pages',
);

$request  = Request::fromGlobals($config);
$response = $kernel->handle($request);
$response->send(isHead: $request->method === 'HEAD');
