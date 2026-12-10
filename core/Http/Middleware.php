<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

/**
 * A piece of code that runs around the page function on every request in its
 * scope: before it, after it, or both.
 *
 * Each middleware receives the Request and a $next callable. It either returns
 * a Response of its own (short-circuiting -- e.g. "not logged in, redirect to
 * login") or calls $next($request) to pass control inward and then may adjust
 * the Response coming back (e.g. add a header).
 *
 *   public function process(Request $request, callable $next): Response
 *   {
 *       // ... before ...
 *       $response = $next($request);
 *       // ... after (e.g. $response = $response->withHeader(...)) ...
 *       return $response;
 *   }
 *
 * The kernel composes the list into an onion: the first middleware is outermost.
 * The global list is core/middleware.php (SecurityHeaders, SessionMiddleware,
 * CsrfMiddleware); route groups add their own, such as RequireLogin.
 *
 * Login lockout is NOT middleware (B1 plan section 1): it counts per login
 * name, which is only known inside the login page after reading the form. It
 * is the LoginThrottle service, called by that page.
 */
interface Middleware
	{
	public function process(Request $request, callable $next): Response;
	}
