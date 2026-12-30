<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

use Bfm\Core\Http\AllowedOrigins;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\Middleware;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Http\WrongAddress;

/**
 * Refuses form posts that did not come from this site's own pages (B1 plan
 * section 4, decisions Q6 A and Q7 A).
 *
 * Global middleware, after SessionMiddleware. Runs before the route is
 * matched, so a forged post is refused even to a path that does not exist.
 *
 * Every request other than GET and HEAD is checked (the plan says "every
 * POST"; the router accepts nothing but GET and POST, so this only turns an
 * odd verb's 405 into a 403, and nothing can slip through under another verb):
 *
 *   1. Origin. If the browser sent an Origin header it must be app.url's
 *      origin or one in app.extra_origins. "null" fails. When it is this
 *      same site opened at another address (http:// for https://), the
 *      refusal says so and offers the right one (WrongAddress).
 *   2. Secret. The _csrf form field, or the X-CSRF-Token header for script
 *      requests, must equal the secret in force, compared with hash_equals():
 *        logged in   the session's own secret (sessions.csrf_secret)
 *        logged out  the bfm_guest cookie's value
 *      No secret in force (a visitor with no guest cookie) always fails.
 *
 * Why both, with SameSite=Lax cookies already: Lax stops cross-site posts in
 * current browsers, but not in every browser and not from a sibling subdomain
 * (Q7 A: belt and braces).
 *
 * One exception, C6 (section 7, Q13 A): a POST to /mail/stop. Mail programs'
 * own Unsubscribe button posts there (RFC 8058) from their servers, with no
 * cookie and no form secret. The signed link in its address is its proof,
 * and that address can do nothing but set one person's choice for one
 * kind to Don't email (NotificationService::stop()). Undo on the stop page
 * is an ordinary form and is checked.
 *
 * The guest cookie: on the way in, a well-formed bfm_guest cookie is adopted
 * as the logged-out secret. On the way out, if a page asked for a form secret
 * and none existed (SessionContext::formSecret()), the new one is sent as the
 * cookie. A visitor who never sees a form never gets the cookie.
 */
final class CsrfMiddleware implements Middleware
	{
	/** The hidden form field the @csrf directive writes. */
	public const FIELD = '_csrf';

	/** The header script requests send (passkey.js, Part 2). */
	public const HEADER = 'X-CSRF-Token';

	/** The one path a POST may reach without the check (see above). */
	public const UNCHECKED_POST = '/mail/stop';

	public function __construct(
		private readonly SessionContext $context,
		private readonly AllowedOrigins $origins,
	)
		{
		}

	public function process(Request $request, callable $next): Response
		{
		$secure    = $request->isSecure();
		$guestName = AuthCookies::guestName($secure);

		// isLoggedIn() throws if SessionMiddleware has not run: a wrong order
		// in the middleware list fails on the first request, loudly.
		if (!$this->context->isLoggedIn())
			{
			$guest = $request->cookie($guestName);
			if ($guest !== null && preg_match('/\A[0-9a-f]{64}\z/', $guest))
				{
				$this->context->bindGuestCsrf($guest);
				}
			}

		if (!$request->isGet() && !($request->isPost() && $request->path === self::UNCHECKED_POST))
			{
			$this->verify($request);
			}

		$response = $next($request);

		$issued = $this->context->issuedGuestSecret();

		// A page that set or cleared the guest cookie itself (login clears
		// it) wins.
		if ($issued !== null && $response->cookie($guestName) === null)
			{
			$response = $response->withCookie($guestName, $issued, AuthCookies::options($secure));
			}

		return $response;
		}

	/**
	 * Throws Forbidden (403, logged: a run of them can mean probing).
	 */
	private function verify(Request $request): void
		{
		$origin = $request->header('Origin');

		if ($origin !== null && !$this->origins->allows($origin))
			{
			if ($this->origins->isThisSiteElsewhere($origin, $request->header('Host')))
				{
				throw new WrongAddress((string) AllowedOrigins::normalize($origin, true), $this->origins->primary() . $request->basePath() . '/');
				}

			throw new Forbidden('This form was sent from another website, so it was refused.');
			}

		$expected = $this->context->csrfSecret();
		$sent     = $request->post(self::FIELD) ?? $request->header(self::HEADER);

		if ($expected === null || $sent === null || !hash_equals($expected, $sent))
			{
			throw new Forbidden(
				'This form has expired, or your browser did not send its cookie.'
				. ' Reload the page and try again.'
			);
			}
		}
	}
