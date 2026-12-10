<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

use Bfm\Core\Http\Middleware;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;

/**
 * Works out who is logged in and fills SessionContext (B1 plan section 4).
 *
 * Global middleware, after SecurityHeaders and before CsrfMiddleware (which
 * needs to know whether to use the session's form secret or the guest one).
 *
 *   no cookie              -> visitor; nothing written, no database query
 *   cookie, not valid      -> visitor; the cookie is cleared on the response
 *                             (SessionStore::find() has already deleted an
 *                             expired row, or a disabled user's)
 *   cookie, valid          -> logged in; if last_seen_at is 5 minutes old or
 *                             more, it is updated, and for "7 days" and
 *                             "Indefinitely" the cookie is re-sent with its
 *                             expiry recalculated
 *
 * Re-sending keeps an in-use "Indefinitely" login from reaching the browser's
 * own cookie-lifetime cap (Chrome: 400 days). A "This session only" cookie has
 * no expiry and is never re-sent.
 *
 * A page that sets or clears the session cookie itself (login, logout,
 * password change) wins: this middleware never overwrites a session cookie
 * already on the response.
 *
 * Background requests (C6): a request carrying "X-BFM-Background: 1" (the
 * unread count that notifications.js asks for every minute) is a login
 * being used, but not by a person. It never updates last_seen_at and never
 * re-sends the cookie, so an open tab cannot keep an idle login alive for
 * ever (the same reason cron.js sends no cookies). The header can only make
 * a login expire sooner, never later, so a forged one gains nothing.
 *
 * If the page throws, the error handler builds its own response and any
 * cookie change here is lost. That is harmless: an invalid cookie is found and
 * cleared again on the next request, and a missed re-send happens on the next
 * one that is due.
 */
final class SessionMiddleware implements Middleware
	{
	public function __construct(
		private readonly SessionStore $store,
		private readonly SessionContext $context,
	)
		{
		}

	public function process(Request $request, callable $next): Response
		{
		$secure = $request->isSecure();
		$name   = AuthCookies::sessionName($secure);
		$token  = $request->cookie($name);

		if ($token === null || $token === '')
			{
			$this->context->bindGuest();
			return $next($request);
			}

		$found = $this->store->find($token);

		if ($found === null)
			{
			$this->context->bindGuest();
			$response = $next($request);

			if ($response->cookie($name) !== null)
				{
				return $response;
				}

			return $response->withoutCookie($name, AuthCookies::removal($secure));
			}

		[$record, $user] = $found;
		$this->context->bind($record, $user);

		$touch = $record->touchDue && $request->header('X-BFM-Background') !== '1';

		// Written before the page runs: the request did arrive, whatever the
		// page then does.
		if ($touch)
			{
			$this->store->touch($record->id);
			}

		$response = $next($request);

		if ($touch
			&& $record->cookieExpires !== null
			&& $response->cookie($name) === null
		)
			{
			$response = $response->withCookie(
				$name,
				$token,
				AuthCookies::options($secure, $record->cookieExpires),
			);
			}

		return $response;
		}
	}
