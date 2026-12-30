<?php
declare(strict_types=1);

/**
 * A1 HTTP-layer self-test. Drives the real wiring without a web server: builds
 * the real container from core/services.php, the real router from
 * core/routes.php, the real middleware list from core/middleware.php, and the
 * real Kernel, then checks that requests produce the right Responses.
 *
 * Two of these checks exist specifically because of the two wiring bugs found
 * on 2026-09-16, which every unit test missed because each built its OWN
 * container/router:
 *
 *   - "middleware registered": every middleware id the kernel is handed must
 *     resolve from the real services.php container.
 *   - "route handlers defined": loading each route's handler file must actually
 *     define the named function.
 *
 * One container per request (B1 step 4). index.php handles one request per
 * process, so everything shared() in services.php is per request in real use.
 * SessionContext relies on that: it is filled once and refuses a second fill.
 * Re-using one container across test requests would be testing something the
 * site never does.
 *
 * Logged-in behavior is tested in bin/auth-selftest.php, which has a
 * throwaway account to log in to. This file covers the logged-out side.
 *
 * Run:
 *   php -d opcache.enable_cli=0 bin\http-selftest.php
 * or via the dev status page as a "bin" task.
 *
 * Exit 0 all pass, 1 any fail. Needs config/config.php and the database, since
 * it boots the real container (which resolves the tenant). On a machine without
 * the database, the DB-dependent checks are skipped, not failed.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("http-selftest is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Auth\AuthCookies;
use Bfm\Core\Auth\CsrfMiddleware;
use Bfm\Core\Auth\RequireLogin;
use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Http\AllowedOrigins;
use Bfm\Core\Http\HttpException;
use Bfm\Core\Http\Kernel;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Http\Router;
use Bfm\Core\Tenancy\AccountResolver;

date_default_timezone_set('UTC');

/** Page function for the RequireLogin checks (test router only). */
function bfm_httptest_private(Request $request, Deps $deps): Response
	{
	return Response::text('private page ran');
	}

$fail = [];
$ok   = 0;
$skip = [];

$check = static function (string $name, bool $cond) use (&$fail, &$ok): void
	{
	$cond ? $ok++ : $fail[] = $name;
	};

$req = static fn (string $method, string $path): Request
	=> new Request($method, $path, [], [], [], [], 'https://l830.bluefusionmetrics.com');

// The global middleware list, from the same file index.php reads.
$globalMiddleware = require $basePath . '/core/middleware.php';

// ---------------------------------------------------------------------------
// Build the REAL container and router, exactly as index.php does.
// ---------------------------------------------------------------------------
$config = bfm_config();

$container = new Container();
((require $basePath . '/core/services.php')($config))($container);

$router = new Router((string) ($config['app']['url'] ?? ''));
((require $basePath . '/core/routes.php')())($router);

// ---------------------------------------------------------------------------
// Wiring check 1: every middleware id resolves and is a Middleware: the
// global list plus the route-group ones.
// (Bug 9a: SecurityHeaders was never registered.)
// ---------------------------------------------------------------------------
foreach ([...$globalMiddleware, RequireLogin::class] as $id)
	{
	$resolved = false;
	try
		{
		$mw = $container->get($id);
		$resolved = $mw instanceof \Bfm\Core\Http\Middleware;
		}
	catch (\Throwable)
		{
		$resolved = false;
		}
	$check("middleware registered: {$id}", $resolved);
	}

$check('middleware order: session before CSRF',
	array_search(\Bfm\Core\Auth\SessionMiddleware::class, $globalMiddleware, true)
	< array_search(CsrfMiddleware::class, $globalMiddleware, true));

// ---------------------------------------------------------------------------
// Wiring check 2: every route's handler file defines its function.
// (Bug 9b: the home route named a function no file loaded.)
//
// Uses the real router built above and its all() introspection method -- no
// recorder, no subclassing a final class.
// ---------------------------------------------------------------------------
$pagesDir = $basePath . '/core/pages';

foreach ($router->all() as $route)
	{
	$handler = $route['handler'];

	if (is_array($handler) && count($handler) === 2)
		{
		[$file, $fn] = $handler;
		$path = $pagesDir . DIRECTORY_SEPARATOR . $file;
		if (is_file($path))
			{
			require_once $path;
			}
		$check("route handler defined: {$route['name']} ({$fn})", function_exists($fn));
		}
	elseif (is_string($handler))
		{
		// Bare-string handler: must already be defined (no file to load).
		$check("route handler defined: {$route['name']} ({$handler})", function_exists($handler));
		}
	else
		{
		$fail[] = "route handler invalid shape: {$route['name']}";
		}
	}

// ---------------------------------------------------------------------------
// Wiring check 3 (A2): the template engine resolves from the real container,
// Deps carries it, and the templates the site needs are found and render.
// M3 Part 2: the default theme has no templates folder; core/templates is the
// one copy, so with the default theme they resolve there. A self-test that
// built its own engine would miss a services.php mistake -- the A1 lesson.
// ---------------------------------------------------------------------------
$engine = null;
try
	{
	$engine = $container->get(\Bfm\Core\Template\Engine::class);
	}
catch (\Throwable)
	{
	$engine = null;
	}
$check('template engine registered', $engine instanceof \Bfm\Core\Template\Engine);

if ($engine instanceof \Bfm\Core\Template\Engine)
	{
	foreach (['layout', 'home', 'errors/error'] as $tpl)
		{
		$found = '';
		try
			{
			$found = str_replace('\\', '/', $engine->resolver()->resolve($tpl));
			}
		catch (\Throwable)
			{
			$found = '';
			}
		$check("template found in the one copy (core/templates): {$tpl}",
			str_contains($found, '/core/templates/') && !str_contains($found, '/themes/'));
		}

	$errorHtml = '';
	try
		{
		$errorHtml = $engine->render('errors/error', [
			'status' => 404, 'reason' => 'Not Found', 'message' => 'Test <msg>',
			'reference' => 'ref1', 'detail' => [],
		]);
		}
	catch (\Throwable)
		{
		$errorHtml = '';
		}
	$check('themed error page renders and escapes', str_contains($errorHtml, 'Test &lt;msg&gt;'));
	$check('themed error page: no address offered unless given one', $errorHtml !== '' && !str_contains($errorHtml, '>Open '));

	// The site opened at another address (12-30): the page offers the site's own.
	try
		{
		$wrong     = new \Bfm\Core\Http\WrongAddress('http://a.test', 'https://a.test/pm/');
		$errorHtml = $engine->render('errors/error', [
			'status' => $wrong->statusCode(), 'reason' => 'Forbidden', 'message' => $wrong->publicMessage(),
			'reference' => 'ref1', 'detail' => [], 'siteAddress' => $wrong->address(),
		]);
		}
	catch (\Throwable)
		{
		$errorHtml = '';
		}
	$check('themed error page: a form from the site\'s other address is told the right one, with a link', str_contains($errorHtml, 'You opened this site at http://a.test')
		&& str_contains($errorHtml, 'href="https://a.test/pm/">Open https://a.test/pm/</a>') && $wrong->shouldLog());
	}

// ---------------------------------------------------------------------------
// Error-page headers (gap found 2026-09-23). Error pages are built by the
// error handler, outside the middleware; these check it sends the same
// security headers, and that the built-in page's own policy allows exactly
// its inline style. No database needed.
// ---------------------------------------------------------------------------
$siteHeaders = \Bfm\Core\Http\SecurityHeaders::headers();
$eh          = \Bfm\Core\Error\ErrorHandler::class;

$themedH = $eh::responseHeaders(false, true, ['Allow' => 'GET, HEAD']);
foreach ($siteHeaders as $name => $value)
	{
	$check("error headers: themed page sends {$name}", ($themedH[$name] ?? null) === $value);
	}
$check('error headers: extra header kept (Allow)', ($themedH['Allow'] ?? '') === 'GET, HEAD');
$check('error headers: no-store', ($themedH['Cache-Control'] ?? '') === 'no-store, private');

$check('error headers: exception cannot replace a security header',
	($eh::responseHeaders(false, true, ['Content-Security-Policy' => "script-src *"])['Content-Security-Policy'] ?? '')
	=== $siteHeaders['Content-Security-Policy']);

$builtH = $eh::responseHeaders(true, true);
$check('error headers: built-in page gets its own policy',
	($builtH['Content-Security-Policy'] ?? '') === \Bfm\Core\Error\ErrorPage::csp()
	&& str_contains($builtH['Content-Security-Policy'], "default-src 'none'"));
$check('error headers: built-in page still sends nosniff and frame protection',
	($builtH['X-Content-Type-Options'] ?? '') === 'nosniff' && ($builtH['X-Frame-Options'] ?? '') === 'SAMEORIGIN');

// The hash in the policy must match the <style> the page really prints.
$builtHtml = \Bfm\Core\Error\ErrorPage::html(500, 'x', 'ref');
$printed   = preg_match('~<style>(.*?)</style>~s', $builtHtml, $sm) ? $sm[1] : null;
$check('error page: exactly one <style> block', substr_count($builtHtml, '<style>') === 1);
$check('error page: policy hash matches the printed style',
	$printed !== null
	&& str_contains(
		\Bfm\Core\Error\ErrorPage::csp(),
		"'sha256-" . base64_encode(hash('sha256', $printed, true)) . "'"
	));
$check('error page: no script, no style attribute',
	!str_contains($builtHtml, '<script') && !str_contains($builtHtml, 'style="'));

// ---------------------------------------------------------------------------
// B1 step 2: Response cookies and the open-redirect guard. No database needed.
// ---------------------------------------------------------------------------

// Two cookies on one response both survive (the old header map kept one).
$r = Response::html('x')
	->withCookie('bfm_session', 'abc', ['expires' => 2000000000])
	->withCookie('bfm_guest', 'def');
$check('cookies: two kept', count($r->cookies()) === 2);
$check('cookies: defaults Lax + HttpOnly + path /',
	($r->cookie('bfm_guest')['samesite'] ?? '') === 'Lax'
	&& ($r->cookie('bfm_guest')['httponly'] ?? false) === true
	&& ($r->cookie('bfm_guest')['path'] ?? '') === '/');
$check('cookies: survive withHeader/withStatus',
	count($r->withHeader('X-Test', '1')->withStatus(201)->cookies()) === 2);
$check('cookies: without = empty value, expiry in the past',
	($r->withoutCookie('bfm_session')->cookie('bfm_session')['expires'] ?? 0) === 1
	&& ($r->withoutCookie('bfm_session')->cookie('bfm_session')['value'] ?? 'x') === '');

$throws = static function (callable $fn): bool
	{
	try
		{
		$fn();
		return false;
		}
	catch (\InvalidArgumentException | \LogicException | \RuntimeException)
		{
		return true;
		}
	};

$check('cookies: Set-Cookie via withHeader refused',
	$throws(static fn () => Response::html('x')->withHeader('Set-Cookie', 'a=b')));
$check('cookies: __Host- without secure refused',
	$throws(static fn () => Response::html('x')->withCookie('__Host-bfm_session', 'a')));
$check('cookies: __Host- with secure + path / accepted',
	!$throws(static fn () => Response::html('x')->withCookie('__Host-bfm_session', 'a', ['secure' => true])));
$check('cookies: SameSite=None without secure refused',
	$throws(static fn () => Response::html('x')->withCookie('a', 'b', ['samesite' => 'None'])));
$check('cookies: unknown option refused',
	$throws(static fn () => Response::html('x')->withCookie('a', 'b', ['httpOnly' => true])));
$check('cookies: bad name refused',
	$throws(static fn () => Response::html('x')->withCookie('a b', 'c')));

// Redirect guard.
foreach ([
	'//evil.com'        => 'protocol-relative',
	'/\\evil.com'       => 'slash-backslash (B1 finding)',
	'\\\\evil.com'      => 'double backslash',
	'/a\\b'             => 'backslash later in path',
	"/\t/evil.com"      => 'tab (browsers strip it -> //evil.com)',
	"/ok\r\nX-Evil: 1"  => 'CRLF header injection',
	'https://evil.com'  => 'absolute URL',
	'evil.com'          => 'bare host',
	''                  => 'empty',
] as $bad => $why)
	{
	$check('redirect refused: ' . $why, !Response::isSafeLocation($bad));
	}

foreach (['/', '/account/sessions', '/projects/7?tab=tasks#top'] as $good)
	{
	$check('redirect allowed: ' . $good, Response::isSafeLocation($good));
	}
$check('redirect() sets Location', Response::redirect('/login')->header('Location') === '/login');

// ---------------------------------------------------------------------------
// B1 step 4: cookie names and allowed origins. No database needed.
// B2 step 6 (P-7): names carry app.install_id.
// ---------------------------------------------------------------------------
$idCfg = static fn (mixed $id): array => ['app' => ['url' => 'https://x.example', 'install_id' => $id]];

// Nothing set yet in this process (nothing above asks for a name): a name
// asked for before configure() throws instead of falling back to a shared one.
$check('install id: a name before configure() throws',
	$throws(static fn () => AuthCookies::sessionName(false)));

$check('install id: missing stops the boot, and the message offers one',
	(static function (): bool
		{
		try
			{
			AuthCookies::configure(['app' => ['url' => 'https://x.example']]);
			return false;
			}
		catch (\RuntimeException $e)
			{
			return preg_match("/'install_id' => '[0-9a-f]{12}'/", $e->getMessage()) === 1;
			}
		})());
foreach (['short1' => 'too short', str_repeat('a', 33) => 'too long', 'ABCDEF12' => 'upper case',
	'abc-def12' => 'hyphen', 'abc def12' => 'space', 'abcdef12;' => 'semicolon'] as $bad => $why)
	{
	$check('install id refused: ' . $why, $throws(static fn () => AuthCookies::configure($idCfg($bad))));
	}
$check('install id refused: not text', $throws(static fn () => AuthCookies::configure($idCfg(12345678))));
$check('install id: newInstallId() is 12 hex and valid',
	preg_match('/\A[0-9a-f]{12}\z/', AuthCookies::newInstallId()) === 1
	&& AuthCookies::isValidInstallId(AuthCookies::newInstallId()));

AuthCookies::configure($idCfg('abcd1234'));
$check('auth cookies: __Host- names on HTTPS, with the install id',
	AuthCookies::sessionName(true) === '__Host-bfm_session_abcd1234'
	&& AuthCookies::guestName(true) === '__Host-bfm_guest_abcd1234');
$check('auth cookies: plain names on HTTP, with the install id',
	AuthCookies::sessionName(false) === 'bfm_session_abcd1234'
	&& AuthCookies::guestName(false) === 'bfm_guest_abcd1234');
AuthCookies::configure($idCfg('zz99yy88'));
$check('auth cookies: another install id gives other names',
	AuthCookies::sessionName(false) === 'bfm_session_zz99yy88');

// Back to the real config for everything below.
AuthCookies::configure($config);
$check('auth cookies: real config.php has a usable install id',
	AuthCookies::sessionName(false) === 'bfm_session_' . (string) $config['app']['install_id']);
$check('auth cookies: options accepted by Response on HTTPS',
	!$throws(static fn () => Response::html('x')->withCookie(
		AuthCookies::sessionName(true), 'v', AuthCookies::options(true, 2000000000))));
$check('auth cookies: removal accepted by Response on HTTPS',
	!$throws(static fn () => Response::html('x')->withoutCookie(
		AuthCookies::guestName(true), AuthCookies::removal(true))));

$ao = AllowedOrigins::fromConfig(['app' => ['url' => 'HTTPS://Example.COM:443/sub/dir/']]);
$check('origins: app.url normalized, path ignored', $ao->primary() === 'https://example.com');
$check('origins: no extras by default', !$ao->hasExtras());
$check('origins: exact origin allowed', $ao->allows('https://example.com'));
$check('origins: explicit default port allowed', $ao->allows('https://example.com:443'));
foreach ([
	'http://example.com'            => 'other scheme',
	'https://example.com:8443'      => 'other port',
	'https://evil.com'              => 'other host',
	'https://example.com.evil.com'  => 'suffix host',
	'null'                          => 'null (sandboxed frame)',
	'https://example.com/path'      => 'with a path',
	'https://user@example.com'      => 'with a user',
	'https://example.com?x=1'       => 'with a query',
	' https://example.com'          => 'leading space',
	''                              => 'empty',
] as $bad => $why)
	{
	$check('origins: refused: ' . $why, !$ao->allows($bad));
	}
$check('origins: extra origin refused when not configured', !$ao->allows('http://localhost:8085'));

$ax = AllowedOrigins::fromConfig(['app' => [
	'url'           => 'https://example.com',
	'extra_origins' => ['http://LOCALHOST:8085/', 'https://example.com'],
]]);
$check('origins: extra origin accepted when configured', $ax->allows('http://localhost:8085'));
$check('origins: extras deduplicated, trailing slash tolerated',
	$ax->all() === ['https://example.com', 'http://localhost:8085'] && $ax->hasExtras());
$check('origins: missing app.url stops the boot', $throws(static fn () => AllowedOrigins::fromConfig([])));
$check('origins: extra with a path stops the boot', $throws(static fn () => AllowedOrigins::fromConfig(
	['app' => ['url' => 'https://example.com', 'extra_origins' => ['http://localhost:8085/x']]])));
$check('origins: extra without scheme stops the boot', $throws(static fn () => AllowedOrigins::fromConfig(
	['app' => ['url' => 'https://example.com', 'extra_origins' => ['localhost:8085']]])));
$check('origins: extras not a list stops the boot', $throws(static fn () => AllowedOrigins::fromConfig(
	['app' => ['url' => 'https://example.com', 'extra_origins' => 'http://localhost:8085']])));
$check('origins: ftp scheme refused', AllowedOrigins::normalize('ftp://example.com', true) === null);
$check('origins: real config.php loads', !$throws(static fn () => AllowedOrigins::fromConfig($config)));

// ---------------------------------------------------------------------------
// Q-S2 A (2026-09-25): folder installs. No database needed.
// ---------------------------------------------------------------------------
$bp = \Bfm\Core\Http\BasePath::class;

foreach ([
	'https://example.com'             => '',
	'https://example.com/'            => '',
	'https://example.com/pm'          => '/pm',
	'https://example.com/pm/'         => '/pm',
	'http://host/a/b.c/d_e~f-g'       => '/a/b.c/d_e~f-g',
	'http://l830.bluefusionmetrics.com/installtest' => '/installtest',
] as $url => $want)
	{
	$check('base path: ' . $url, $bp::fromAppUrl($url) === $want);
	}
foreach ([
	'https://example.com/p m'      => 'space',
	'https://example.com/p"m'      => 'quote',
	'https://example.com/p%20m'    => 'percent',
	'https://example.com/pm/..'    => 'dot-dot',
	'https://example.com/./pm'     => 'dot',
	'https://example.com/p<m>'     => 'angle brackets',
	'https://example.com//pm'      => 'double slash',
] as $url => $why)
	{
	$check('base path refused: ' . $why, $throws(static fn () => $bp::fromAppUrl($url)));
	$check('base path, lenient form: ' . $why . ' -> root', $bp::fromAppUrlOrRoot($url) === '');
	}
$check('prefix: site address gets the folder', $bp::prefix('/pm', '/login?return=%2Fx') === '/pm/login?return=%2Fx');
$check('prefix: "/" becomes the folder with a slash', $bp::prefix('/pm', '/') === '/pm/');
$check('prefix: root install unchanged', $bp::prefix('', '/login') === '/login');
$check('prefix: "//host" left alone', $bp::prefix('/pm', '//evil.example') === '//evil.example');
$check('prefix: absolute URL left alone', $bp::prefix('/pm', 'https://x.example/') === 'https://x.example/');
$check('response: withBasePath adds the folder to Location',
	Response::redirect('/account/sessions?done=x')->withBasePath('/pm')->header('Location') === '/pm/account/sessions?done=x');
$check('response: withBasePath keeps cookies and status',
	count(Response::redirect('/a')->withCookie('c', 'v')->withBasePath('/pm')->cookies()) === 1
	&& Response::redirect('/a')->withBasePath('/pm')->status === 303);
$check('response: withBasePath leaves a page without Location alone',
	Response::html('x')->withBasePath('/pm')->header('Location') === null);
$check('request: basePath() from app.url, not the request',
	(new Request('GET', '/x', [], [], ['SCRIPT_NAME' => '/other/index.php'], [], 'https://h.example/pm'))->basePath() === '/pm');

// ---------------------------------------------------------------------------
// End-to-end through the real Kernel, if the database is available.
// ---------------------------------------------------------------------------
$dbUp = false;
try
	{
	$container->get(\PDO::class);   // opens the connection
	$dbUp = true;
	}
catch (\Throwable)
	{
	$skip[] = 'database unavailable -- end-to-end checks skipped';
	}

if ($dbUp)
	{
	// No account row (e.g. right after a dev database reset, before the
	// installer's admin step): the pages cannot run. Skip, do not crash.
	try
		{
		(new AccountResolver(
			$container->get(\PDO::class),
			$container->get(TenantContext::class),
			(string) ($config['tenancy']['mode'] ?? 'single'),
		))->resolve();
		}
	catch (\Throwable)
		{
		$dbUp = false;
		$skip[] = 'no account in the database (installer not finished?) -- end-to-end checks skipped';
		}
	}

if ($dbUp)
	{
	/**
	 * A fresh container and kernel for one request, booted the way index.php
	 * boots: services, tenant resolved, global middleware from the shared list.
	 */
	$handle = static function (Request $request, ?Router $useRouter = null) use (
		$config, $basePath, $router, $globalMiddleware, $pagesDir
	): Response
		{
		$c = new Container();
		((require $basePath . '/core/services.php')($config))($c);

		(new AccountResolver(
			$c->get(\PDO::class),
			$c->get(TenantContext::class),
			(string) ($config['tenancy']['mode'] ?? 'single'),
		))->resolve();

		return (new Kernel($c, $useRouter ?? $router, $globalMiddleware, $pagesDir))->handle($request);
		};

	// Status of a request, or "http:<code>" for an HttpException, so a check
	// reads as one comparison.
	$outcome = static function (callable $fn): string
		{
		try
			{
			return 'status:' . $fn()->status;
			}
		catch (HttpException $e)
			{
			return 'http:' . $e->statusCode();
			}
		};

	// Home page: 200, carries the CSP, is real content not scaffolding.
	$home = $handle($req('GET', '/'));
	$check('home 200', $home->status === 200);
	$check('home has CSP', str_contains((string) $home->header('Content-Security-Policy'), "default-src 'self'"));
	// Q4 A (2026-12-11): a plain welcome, the site's name and a Log in
	// button, no build notes (1.0.0 shipped the A2 placeholder). Where the
	// template comes from is checked above ("template found in the one copy").
	$check('home: a Log in button (Q4 A)', str_contains($home->body(), 'class="btn btn-primary" href="/login"'));
	$check('home: no build notes (Q4 A)', !str_contains($home->body(), 'real HTTP layer')
		&& !str_contains($home->body(), 'home.tpl') && !str_contains($home->body(), 'template engine'));
	$check('home names no PHP version or server software to a visitor (U1 decisions item 6)', !str_contains($home->body(), PHP_VERSION)
		&& !str_contains($home->body(), PHP_SAPI . ')') && !str_contains($home->body(), '<dt>PHP</dt>'));
	$check('home: a visitor with no form gets no cookie', $home->cookies() === []);

	// Unknown path: NotFound propagates (kernel does not swallow it).
	try
		{
		$handle($req('GET', '/no-such-route-xyz'));
		$fail[] = 'unknown route should throw NotFound';
		}
	catch (\Bfm\Core\Http\NotFound)
		{
		$ok++;
		}

	// ------------------------------------------------------------------
	// B1 step 4, logged out. Requests use config.php's own app.url, so the
	// cookie names and the allowed origin are the ones the site really uses.
	// ------------------------------------------------------------------
	$appUrl  = (string) ($config['app']['url'] ?? '');
	$secure  = str_starts_with($appUrl, 'https://');
	$sName   = AuthCookies::sessionName($secure);
	$gName   = AuthCookies::guestName($secure);
	$primary = AllowedOrigins::fromConfig($config)->primary();
	$secret  = bin2hex(random_bytes(32));

	/**
	 * @param array<string,string> $post
	 * @param array<string,string> $server
	 * @param array<string,string> $cookies
	 */
	$rq = static fn (
		string $method,
		string $path,
		array $post = [],
		array $server = [],
		array $cookies = [],
	): Request => new Request($method, $path, [], $post, $server, $cookies, $appUrl);

	// --- session cookie that is not a valid login -----------------------
	$unknown = $handle($rq('GET', '/', [], [], [$sName => bin2hex(random_bytes(32))]));
	$check('session: unknown token -> page still served', $unknown->status === 200);
	$check('session: unknown token -> cookie cleared',
		($unknown->cookie($sName)['value'] ?? 'x') === '' && ($unknown->cookie($sName)['expires'] ?? 0) === 1);

	$junk = $handle($rq('GET', '/', [], [], [$sName => 'junk<script>']));
	$check('session: malformed token -> cookie cleared', ($junk->cookie($sName)['expires'] ?? 0) === 1);

	$empty = $handle($rq('GET', '/', [], [], [$sName => '']));
	$check('session: empty cookie -> treated as none, nothing cleared', $empty->cookies() === []);

	// --- CSRF -----------------------------------------------------------
	// POST / has no route, so passing the CSRF check shows up as 405 from
	// the router, and failing it as 403 from the middleware.
	$guestCookie = [$gName => $secret];

	$check('csrf: POST with no secret at all -> 403',
		$outcome(static fn () => $handle($rq('POST', '/'))) === 'http:403');
	$check('csrf: POST with guest cookie, no _csrf -> 403',
		$outcome(static fn () => $handle($rq('POST', '/', [], [], $guestCookie))) === 'http:403');
	$check('csrf: POST with _csrf, no guest cookie -> 403',
		$outcome(static fn () => $handle($rq('POST', '/', ['_csrf' => $secret]))) === 'http:403');
	$check('csrf: POST with wrong _csrf -> 403',
		$outcome(static fn () => $handle($rq('POST', '/', ['_csrf' => bin2hex(random_bytes(32))], [], $guestCookie)))
		=== 'http:403');
	$check('csrf: malformed guest cookie not adopted -> 403',
		$outcome(static fn () => $handle($rq('POST', '/', ['_csrf' => 'abc'], [], [$gName => 'abc']))) === 'http:403');

	$check('csrf: matching _csrf passes (reaches the router: 405)',
		$outcome(static fn () => $handle($rq('POST', '/', ['_csrf' => $secret], [], $guestCookie))) === 'http:405');
	$check('csrf: matching X-CSRF-Token header passes',
		$outcome(static fn () => $handle($rq('POST', '/', [], ['HTTP_X_CSRF_TOKEN' => $secret], $guestCookie)))
		=== 'http:405');

	try
		{
		$handle($rq('POST', '/', ['_csrf' => $secret], [], $guestCookie));
		}
	catch (\Bfm\Core\Http\MethodNotAllowed $e)
		{
		$check('405 Allow lists GET', str_contains((string) ($e->headers()['Allow'] ?? ''), 'GET'));
		}

	$check('csrf: own Origin passes',
		$outcome(static fn () => $handle($rq('POST', '/', ['_csrf' => $secret], ['HTTP_ORIGIN' => $primary], $guestCookie)))
		=== 'http:405');
	$check('csrf: foreign Origin -> 403 even with the right secret',
		$outcome(static fn () => $handle($rq('POST', '/', ['_csrf' => $secret], ['HTTP_ORIGIN' => 'https://evil.example'], $guestCookie)))
		=== 'http:403');
	$check('csrf: Origin "null" -> 403',
		$outcome(static fn () => $handle($rq('POST', '/', ['_csrf' => $secret], ['HTTP_ORIGIN' => 'null'], $guestCookie)))
		=== 'http:403');
	$check('csrf: PUT is checked too -> 403',
		$outcome(static fn () => $handle($rq('PUT', '/'))) === 'http:403');
	$check('csrf: GET is not checked',
		$outcome(static fn () => $handle($rq('GET', '/', [], ['HTTP_ORIGIN' => 'https://evil.example']))) === 'status:200');

	// --- C4 step 10: the no-login link address is public, and refuses ----
	// anything but a 32-character code before the database is asked.
	$check('link: /f/{code} reaches its page logged out (404: no such link)',
		$outcome(static fn () => $handle($rq('GET', '/f/' . str_repeat('Zq9', 10) . 'Zq'))) === 'http:404');
	$check('link: a code of the wrong shape matches no route',
		(static function () use ($router, $rq): bool
			{
			try
				{
				$router->match($rq('GET', '/f/' . str_repeat('a', 31) . '-'));
				return false;
				}
			catch (\Bfm\Core\Http\NotFound)
				{
				return true;
				}
			})());

	// --- RequireLogin, on a test router ---------------------------------
	$tr = new Router($appUrl);
	$tr->group(['middleware' => [RequireLogin::class]], static function (Router $r): void
		{
		$r->get('/private', 'bfm_httptest_private', 't.private');
		$r->post('/private', 'bfm_httptest_private', 't.private.post');
		});

	$g = $handle($rq('GET', '/private', [], ['QUERY_STRING' => 'x=1&y=a%20b']), $tr);
	$check('require login: GET -> 303', $g->status === 303);
	$check('require login: return carries path and query',
		$g->header('Location') === '/login?return=' . rawurlencode('/private?x=1&y=a%20b'));
	$check('require login: page did not run', !str_contains($g->body(), 'private page ran'));
	$check('require login: security headers still sent',
		str_contains((string) $g->header('Content-Security-Policy'), "default-src 'self'"));

	$h = $handle($rq('HEAD', '/private'), $tr);
	$check('require login: HEAD -> 303 with return',
		$h->status === 303 && $h->header('Location') === '/login?return=%2Fprivate');

	$p = $handle($rq('POST', '/private', ['_csrf' => $secret], [], $guestCookie), $tr);
	$check('require login: POST -> 303 to /login, no return',
		$p->status === 303 && $p->header('Location') === '/login');

	$j = $handle($rq('GET', '/private', [], ['HTTP_ACCEPT' => 'application/json']), $tr);
	$check('require login: JSON request -> 401 JSON',
		$j->status === 401 && str_contains((string) $j->header('Content-Type'), 'application/json')
		&& str_contains($j->body(), 'login_required'));

	// --- B1 step 5: the real login page, logged out -----------------------
	$lg = $handle($rq('GET', '/login'));
	$lf = preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $lg->body(), $lm) === 1 ? $lm[1] : '';
	$check('login page: 200 with a form secret', $lg->status === 200 && $lf !== '');
	$check('login page: guest cookie matches the form secret', ($lg->cookie($gName)['value'] ?? '') === $lf);
	$check('login page: security headers sent',
		str_contains((string) $lg->header('Content-Security-Policy'), "default-src 'self'"));
	$check('logout: POST without a secret -> 403',
		$outcome(static fn () => $handle($rq('POST', '/logout'))) === 'http:403');
	$check('logout: visitor with a secret -> 303 /',
		($handle($rq('POST', '/logout', ['_csrf' => $secret], [], $guestCookie))->header('Location') ?? '') === '/');

	// --- Q-S2 A: the same site installed in a folder ---------------------
	// The real services, routes and templates, with app.url ending in /sub.
	$subUrl    = rtrim($appUrl, '/') . '/sub';
	$configSub = $config;
	$configSub['app']['url'] = $subUrl;
	// The poll below is drawn only in BFM Cron's mode; a site on the server's
	// own cron (the Linux trial, E2 Part 4) has none, so the test sets it.
	$configSub['cron']['mode'] = 'bfm';

	$handleSub = static function (Request $request, ?Router $useRouter = null) use (
		$configSub, $basePath, $router, $globalMiddleware, $pagesDir
	): Response
		{
		$c = new Container();
		((require $basePath . '/core/services.php')($configSub))($c);

		(new AccountResolver(
			$c->get(\PDO::class),
			$c->get(TenantContext::class),
			(string) ($configSub['tenancy']['mode'] ?? 'single'),
		))->resolve();

		return (new Kernel($c, $useRouter ?? $router, $globalMiddleware, $pagesDir))->handle($request);
		};

	$rqSub = static fn (string $method, string $path, array $post = [], array $server = [], array $cookies = []): Request
		=> new Request($method, $path, [], $post, $server, $cookies, $subUrl);

	$subLogin = $handleSub($rqSub('GET', '/login'))->body();
	$check('folder: login form posts to /sub/login', str_contains($subLogin, 'action="/sub/login"'));
	$check('folder: styles and scripts from /sub/themes',
		preg_match('~href="/sub/themes/default/css/app\.css\?v=[0-9a-f]{8}"~', $subLogin) === 1
		&& preg_match('~src="/sub/themes/default/js/passkey\.js\?v=[0-9a-f]{8}"~', $subLogin) === 1);
	$check('folder: BFM Cron polls /sub/cron/run', str_contains($subLogin, 'data-url="/sub/cron/run"'));
	$check('folder: passkey calls go to /sub', str_contains($subLogin, 'data-options-url="/sub/login/passkey/options"'));
	$check('folder: bfm-base meta names the folder', str_contains($subLogin, '<meta name="bfm-base" content="/sub">'));
	$check('folder: home link is /sub/', str_contains($subLogin, 'href="/sub/"'));
	$check('folder: no top-of-site address left in the page',
		preg_match('~\b(?:href|src|action|data-[a-z-]*url)="/(?!sub/|sub")~', $subLogin) !== 1);

	$check('folder: home page Log in button goes to /sub/login (Q4 A)',
		str_contains($handleSub($rqSub('GET', '/'))->body(), 'class="btn btn-primary" href="/sub/login"'));

	$rootLogin = $handle($rq('GET', '/login'))->body();
	$check('root install: addresses unchanged, empty bfm-base',
		str_contains($rootLogin, 'action="/login"') && str_contains($rootLogin, '<meta name="bfm-base" content="">'));

	$gs = $handleSub($rqSub('GET', '/private', [], ['QUERY_STRING' => 'x=1']), $tr);
	$check('folder: login-required redirect goes to /sub/login, return stays a site path',
		$gs->status === 303 && $gs->header('Location') === '/sub/login?return=' . rawurlencode('/private?x=1'));
	$check('folder: logout redirect goes to /sub/',
		($handleSub($rqSub('POST', '/logout', ['_csrf' => $secret], [], $guestCookie))->header('Location') ?? '') === '/sub/');
	}

// ---------------------------------------------------------------------------
// Report.
// ---------------------------------------------------------------------------
echo "http-selftest: {$ok} passed, " . count($fail) . " failed";
echo $skip === [] ? "\n" : ', ' . count($skip) . " skipped\n";

foreach ($skip as $s)
	{
	echo "  SKIP: {$s}\n";
	}
foreach ($fail as $f)
	{
	echo "  FAIL: {$f}\n";
	}

exit($fail === [] ? 0 : 1);
