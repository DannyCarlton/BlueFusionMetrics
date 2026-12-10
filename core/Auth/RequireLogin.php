<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

use Bfm\Core\Http\Middleware;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;

/**
 * Route-group middleware: the routes inside need a logged-in user.
 *
 * Not global. Every route goes in a RequireLogin group except the login
 * pages, passkey login, and the home page (P-1 B: the home page stays public
 * and shows a "Log in" link).
 *
 * Not logged in:
 *   GET/HEAD           303 to /login?return=<path and query>, so the user
 *                      lands back where they were going. The return value
 *                      is dropped if it would not pass the redirect guard,
 *                      and for "/" (the default after login anyway).
 *   other methods      303 to /login with no return: returning to a POST
 *                      address after login would be a GET to it, and the
 *                      form's data is gone either way.
 *   Accept: JSON       401 with a JSON body, for script requests (passkey.js)
 *                      that cannot follow a redirect to an HTML page.
 *
 * The login page validates ?return= again before using it (step 5); this
 * class only avoids producing one that would be refused.
 *
 * C8 (Q3 A, P-4 A): a person whose password someone else set, with "Ask
 * them to choose their own password" ticked, is sent to the password page
 * from every page inside the group until they choose one: 303 to
 * /account/password?first=1, or 403 JSON for a script request. Allowed
 * through: the password page itself (GET and POST) and the top bar's
 * unread count (a background request every minute). Logging out is outside
 * the group already.
 */
final class RequireLogin implements Middleware
	{
	public const LOGIN_PATH = '/login';

	/** A return value longer than this is dropped rather than sent. */
	private const MAX_RETURN = 2000;

	/** Where someone who must choose their own password is sent. */
	public const PASSWORD_PATH = '/account/password';

	/** What such a person may still reach (C8 P-4 A). */
	private const WHILE_MUST_CHANGE = ['/account/password', '/notifications/count'];

	public function __construct(private readonly SessionContext $context)
		{
		}

	public function process(Request $request, callable $next): Response
		{
		if ($this->context->isLoggedIn())
			{
			if ($this->context->user()?->mustChangePassword === true && !\in_array($request->path, self::WHILE_MUST_CHANGE, true))
				{
				if (str_contains((string) $request->header('Accept'), 'application/json'))
					{
					return Response::json(
						['error' => 'password_change_required', 'message' => 'Choose your own password to go on.'],
						403,
					);
					}

				return Response::redirect(self::PASSWORD_PATH . '?first=1');
				}

			return $next($request);
			}

		if (str_contains((string) $request->header('Accept'), 'application/json'))
			{
			return Response::json(
				['error' => 'login_required', 'message' => 'Log in to continue.'],
				401,
			);
			}

		return Response::redirect(self::loginLocation($request));
		}

	private static function loginLocation(Request $request): string
		{
		if (!$request->isGet())
			{
			return self::LOGIN_PATH;
			}

		$return = $request->path;
		$query  = $request->queryString();

		if ($query !== '')
			{
			$return .= '?' . $query;
			}

		if ($return === '/'
			|| strlen($return) > self::MAX_RETURN
			|| !Response::isSafeLocation($return)
		)
			{
			return self::LOGIN_PATH;
			}

		return self::LOGIN_PATH . '?return=' . rawurlencode($return);
		}
	}
