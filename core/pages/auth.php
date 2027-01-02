<?php
declare(strict_types=1);

/**
 * Login and logout pages (B1 step 5, plan section 5).
 *
 *   GET  /login    the form                      auth_login_form
 *   POST /login    password login                auth_login
 *   POST /logout   end this login                auth_logout
 *
 * All three are outside the RequireLogin group. The work is in LoginService
 * (Deps::auth()); these functions only read the form, pick the template
 * data and choose the response.
 *
 * Passkey login (B1 step 10, P-4 A), also outside RequireLogin, called by
 * passkey.js from the login page's "Sign in with a passkey" button:
 *
 *   POST /login/passkey/options   JSON: options for the browser prompt
 *   POST /login/passkey           JSON: check the answer, log in
 *
 * The work is in PasskeyService (Deps::passkeys()). Answers are
 * {ok: true, ...} or {ok: false, message} with status 400; the message is
 * the plain-words one, never the logged detail.
 *
 * The form's secret comes from @csrf in the template. A logged-out visitor
 * gets it as the bfm_guest cookie on first sight of the form; after a
 * successful login that cookie is cleared and the session's own secret takes
 * over (LoginOutcome::applyCookies()).
 *
 * Password reset by email (B2 step 7, plan section 6), public:
 *
 *   GET  /password/reset            the request form            auth_reset_request_form
 *   POST /password/reset            send the link               auth_reset_request
 *   GET  /password/reset/{token}    the new-password form       auth_reset_form
 *   POST /password/reset/{token}    set it                      auth_reset
 *
 * The work is in PasswordResetService (Deps::passwordReset()). The request
 * form is sent by form-send.js (P-1 B*): it asks for JSON and replaces the
 * form with the answer. Without script the same POST returns the whole page
 * with the answer in the form's place. GET on a link never uses it up.
 *
 * Contact-address links (B2 step 8, plan section 7), public: the link is
 * the proof, no login needed.
 *
 *   GET  /contact/confirm/{token}   "Confirm this address?" button   contact_confirm_form
 *   POST /contact/confirm/{token}   confirm it                      contact_confirm
 *   GET  /contact/confirmed         the fixed "confirmed" page      contact_confirmed
 *   GET  /contact/undo/{token}      what Undo does + new password   contact_undo_form
 *   POST /contact/undo/{token}      undo it                         contact_undo
 *
 * The work is in ContactService (Deps::contact()). A confirmed POST
 * redirects to /contact/confirmed (fixed words). A completed Undo answers
 * its POST with the done page itself, not a redirect: that page lists the
 * login's passkeys with the Q-S3 C warning, which only the holder of the
 * link may see, so it cannot live at an address anyone can open. Sending
 * the form again then finds the link used and says so.
 */

use Bfm\Core\Auth\ContactOutcome;
use Bfm\Core\Auth\ContactService;
use Bfm\Core\Auth\Passkey\PasskeyError;
use Bfm\Core\Auth\Passkey\PasskeyService;
use Bfm\Core\Auth\PasswordResetService;
use Bfm\Core\Auth\ResetOutcome;
use Bfm\Core\Deps;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;

if (!function_exists('auth_login_form'))
	{
	function auth_login_form(Request $request, Deps $deps): Response
		{
		$return = $deps->auth()->safeReturn($request->query('return'));

		// Already logged in: nothing to do here.
		if ($deps->isLoggedIn())
			{
			return Response::redirect($return);
			}

		// After a completed reset (H6a B). A fixed text chosen by a flag, so
		// a crafted address can show nothing but these words.
		$notice = $request->query('reset') === 'done' ? ResetOutcome::completed()->message() : null;

		return auth_login_page($deps, '', null, $return, 'browser', $notice);
		}
	}

if (!function_exists('auth_login'))
	{
	function auth_login(Request $request, Deps $deps): Response
		{
		$auth   = $deps->auth();
		$return = $auth->safeReturn($request->post('return'));

		if ($deps->isLoggedIn())
			{
			return Response::redirect($return);
			}

		$loginName = (string) $request->post('login_name', '');
		$length    = (string) $request->post('length', 'browser');

		$outcome = $auth->attempt(
			$loginName,
			(string) $request->post('password', ''),
			$length,
			$request,
		);

		if ($outcome->ok)
			{
			return $outcome->applyCookies(Response::redirect($return), $request->isSecure());
			}

		// The password is never sent back; the name and length are, so only
		// the password has to be typed again.
		return auth_login_page($deps, trim($loginName), $outcome->message, $return, $length);
		}
	}

if (!function_exists('auth_logout'))
	{
	function auth_logout(Request $request, Deps $deps): Response
		{
		return $deps->auth()->logout($request, Response::redirect('/'));
		}
	}

if (!function_exists('auth_passkey_options'))
	{
	function auth_passkey_options(Request $request, Deps $deps): Response
		{
		try
			{
			return Response::json([
				'ok'      => true,
				'options' => $deps->passkeys()->loginOptions($request->header('Origin')),
			]);
			}
		catch (PasskeyError $e)
			{
			return Response::json(['ok' => false, 'message' => $e->userMessage], 400);
			}
		}
	}

if (!function_exists('auth_passkey_login'))
	{
	function auth_passkey_login(Request $request, Deps $deps): Response
		{
		$return = $deps->auth()->safeReturn($request->post('return'));

		// Logged in in another tab meanwhile: nothing to do but go on.
		if ($deps->isLoggedIn())
			{
			return Response::json(['ok' => true, 'redirect' => $return]);
			}

		$outcome = $deps->passkeys()->finishLogin(
			PasskeyService::readCredential($request->post('credential')),
			(string) $request->post('length', 'browser'),
			$request->clientIp(),
			$request->header('User-Agent'),
			// C8 (Q17 A): the browser cookie, for the new-browser warning.
			$request,
		);

		if (!$outcome->ok)
			{
			return Response::json(['ok' => false, 'message' => $outcome->message], 400);
			}

		return $outcome->applyCookies(
			Response::json(['ok' => true, 'redirect' => $return]),
			$request->isSecure(),
		);
		}
	}

if (!function_exists('auth_login_page'))
	{
	/**
	 * Renders the login form. $length is the choice to show selected; one
	 * that is not offered falls back to "This session only".
	 */
	function auth_login_page(Deps $deps, string $loginName, ?string $error, string $return, string $length, ?string $notice = null): Response
		{
		$choices = $deps->auth()->lengthChoices();

		if (!in_array($length, array_column($choices, 'value'), true))
			{
			$length = 'browser';
			}

		// On the way to Access > Look: in the standard look, as that page is, so no theme can keep an Owner out (LOOK Part 7).
		$deps->look()->drawLogin($return);

		return Response::html($deps->view()->render('auth/login', [
			'loginName' => $loginName,
			'error'     => $error,
			'notice'    => $notice,
			'return'    => $return,
			'choices'   => $choices,
			'length'    => $length,
			'origins'   => $deps->siteOrigins(),
		]));
		}
	}

// ================================================================ reset

if (!function_exists('auth_wants_json'))
	{
	/** True for form-send.js's requests, which ask for a JSON answer. */
	function auth_wants_json(Request $request): bool
		{
		return str_contains((string) $request->header('Accept'), 'application/json');
		}
	}

if (!function_exists('auth_reset_request_form'))
	{
	function auth_reset_request_form(Request $request, Deps $deps): Response
		{
		return auth_reset_request_page($deps, '', null, null);
		}
	}

if (!function_exists('auth_reset_request'))
	{
	function auth_reset_request(Request $request, Deps $deps): Response
		{
		$loginName = (string) $request->post('login_name', '');
		$outcome   = $deps->passwordReset()->request($loginName, $request);
		$done      = $outcome->is(ResetOutcome::DONE);

		if (auth_wants_json($request))
			{
			return Response::json(['ok' => $done, 'message' => $outcome->message()], $done ? 200 : 400);
			}

		return $done
			? auth_reset_request_page($deps, '', null, $outcome->message())
			: auth_reset_request_page($deps, trim($loginName), $outcome->message(), null);
		}
	}

if (!function_exists('auth_reset_request_page'))
	{
	/**
	 * The request page. $result, when set, replaces the form (the request
	 * was acted on); $error sits above the form (it was refused).
	 */
	function auth_reset_request_page(Deps $deps, string $loginName, ?string $error, ?string $result): Response
		{
		$reset = $deps->passwordReset();

		return Response::html($deps->view()->render('auth/reset-request', [
			'available'   => $reset->isAvailable(),
			'unavailable' => PasswordResetService::notSetUpMessage(),
			'loginName'   => $loginName,
			'error'       => $error,
			'result'      => $result,
		]));
		}
	}

if (!function_exists('auth_reset_form'))
	{
	function auth_reset_form(Request $request, Deps $deps): Response
		{
		$token = (string) $request->route('token', '');
		$link  = $deps->passwordReset()->checkLink($token);

		return auth_reset_form_page($deps, $token, $link === null ? null : $link['loginName'], []);
		}
	}

if (!function_exists('auth_reset'))
	{
	function auth_reset(Request $request, Deps $deps): Response
		{
		$token   = (string) $request->route('token', '');
		$reset   = $deps->passwordReset();
		$outcome = $reset->complete(
			$token,
			(string) $request->post('new_password', ''),
			(string) $request->post('new_password_confirm', ''),
		);

		if ($outcome->is(ResetOutcome::COMPLETED))
			{
			// Every login of the user has ended, this browser's included if
			// it was theirs (its stale cookie is cleared on the next request).
			return Response::redirect('/login?reset=done');
			}

		if ($outcome->is(ResetOutcome::DEAD_LINK))
			{
			return auth_reset_form_page($deps, $token, null, []);
			}

		$link = $reset->checkLink($token);

		return auth_reset_form_page($deps, $token, $link === null ? null : $link['loginName'], $outcome->messages);
		}
	}

if (!function_exists('auth_reset_form_page'))
	{
	/**
	 * The new-password page. $loginName null: the link is dead, and the page
	 * says so with a way to ask for a new one instead of the form.
	 *
	 * @param list<string> $errors
	 */
	function auth_reset_form_page(Deps $deps, string $token, ?string $loginName, array $errors): Response
		{
		return Response::html($deps->view()->render('auth/reset-form', [
			'valid'     => $loginName !== null,
			'dead'      => ResetOutcome::deadLink()->message(),
			'token'     => $token,
			'loginName' => (string) $loginName,
			'errors'    => $errors,
			'minimum'   => $deps->passwordReset()->passwordMinimum(),
		]));
		}
	}

// ======================================================= contact address

if (!function_exists('contact_confirm_form'))
	{
	function contact_confirm_form(Request $request, Deps $deps): Response
		{
		$token = (string) $request->route('token', '');

		return contact_confirm_page($deps, $token, $deps->contact()->checkConfirm($token));
		}
	}

if (!function_exists('contact_confirm'))
	{
	function contact_confirm(Request $request, Deps $deps): Response
		{
		$token   = (string) $request->route('token', '');
		$outcome = $deps->contact()->confirm($token);

		if ($outcome->is(ContactOutcome::DONE))
			{
			return Response::redirect('/contact/confirmed');
			}

		return contact_confirm_page($deps, $token, null);
		}
	}

if (!function_exists('contact_confirmed'))
	{
	function contact_confirmed(Request $request, Deps $deps): Response
		{
		return Response::html($deps->view()->render('auth/contact-confirm', [
			'state'     => 'done',
			'dead'      => ContactService::deadConfirmMessage(),
			'token'     => '',
			'address'   => '',
			'loginName' => '',
		]));
		}
	}

if (!function_exists('contact_confirm_page'))
	{
	/**
	 * @param array{address:string, loginName:string}|null $link null: dead
	 */
	function contact_confirm_page(Deps $deps, string $token, ?array $link): Response
		{
		return Response::html($deps->view()->render('auth/contact-confirm', [
			'state'     => $link === null ? 'dead' : 'ask',
			'dead'      => ContactService::deadConfirmMessage(),
			'token'     => $token,
			'address'   => $link['address'] ?? '',
			'loginName' => $link['loginName'] ?? '',
		]));
		}
	}

if (!function_exists('contact_undo_form'))
	{
	function contact_undo_form(Request $request, Deps $deps): Response
		{
		$token = (string) $request->route('token', '');

		return contact_undo_page($deps, $token, $deps->contact()->checkUndo($token), []);
		}
	}

if (!function_exists('contact_undo'))
	{
	function contact_undo(Request $request, Deps $deps): Response
		{
		$token   = (string) $request->route('token', '');
		$contact = $deps->contact();
		$outcome = $contact->undo(
			$token,
			(string) $request->post('new_password', ''),
			(string) $request->post('new_password_confirm', ''),
		);

		if ($outcome->is(ContactOutcome::DONE))
			{
			// Every login of the user has ended, this browser's included if
			// it was theirs (its stale cookie is cleared on the next request).
			return Response::html($deps->view()->render('auth/contact-undo', [
				'state'     => 'done',
				'dead'      => '',
				'token'     => '',
				'address'   => '',
				'loginName' => '',
				'errors'    => [],
				'minimum'   => $contact->passwordMinimum(),
				'passkeys'  => $outcome->passkeys,
			]));
			}

		if ($outcome->is(ContactOutcome::DEAD_LINK))
			{
			return contact_undo_page($deps, $token, null, []);
			}

		return contact_undo_page($deps, $token, $contact->checkUndo($token), $outcome->messages);
		}
	}

if (!function_exists('contact_undo_page'))
	{
	/**
	 * @param array{address:string, loginName:string}|null $link null: dead
	 * @param list<string> $errors
	 */
	function contact_undo_page(Deps $deps, string $token, ?array $link, array $errors): Response
		{
		return Response::html($deps->view()->render('auth/contact-undo', [
			'state'     => $link === null ? 'dead' : 'form',
			'passkeys'  => [],
			'dead'      => ContactService::deadUndoMessage(),
			'token'     => $token,
			'address'   => $link['address'] ?? '',
			'loginName' => $link['loginName'] ?? '',
			'errors'    => $errors,
			'minimum'   => $deps->contact()->passwordMinimum(),
		]));
		}
	}
