<?php
declare(strict_types=1);

/**
 * Account pages (B1 step 6, plan section 6). All inside RequireLogin.
 *
 *   GET  /account                         -> /account/sessions
 *   GET  /account/sessions                logins list            account_sessions
 *   POST /account/sessions/{id}/end       end one login          account_session_end
 *   POST /account/sessions/end-others     end all but this one   account_sessions_end_others
 *   GET  /account/password                form                   account_password_form
 *   POST /account/password                change it              account_password
 *   GET  /account/contact                 form                   account_contact_form
 *   POST /account/contact                 change or remove it    account_contact
 *   POST /account/contact/resend          confirmation again     account_contact_resend
 *   POST /account/contact/cancel          drop a pending change  account_contact_cancel
 *   GET  /account/lockouts                admins: locked names   account_lockouts
 *   POST /account/lockouts/unlock         admins: unlock one     account_unlock
 *   POST /account/lockouts/clear-resets   admins: reset requests account_clear_resets
 *   GET  /account/passkeys                list + add form        account_passkeys
 *   POST /account/passkeys/options        JSON, needs password   account_passkey_options
 *   POST /account/passkeys                JSON, store the new one account_passkey_add
 *   POST /account/passkeys/{id}/rename    rename one             account_passkey_rename
 *   POST /account/passkeys/{id}/delete    remove one             account_passkey_delete
 *   GET  /account/acting-for              who I may act for      account_acting_for
 *   POST /account/acting-for              start (B3 step 13)     account_acting_for_start
 *   POST /account/acting-for/stop         stop                   account_acting_for_stop
 *   GET  /account/look                    Light or dark          account_look
 *   POST /account/look                    save it                account_look_save
 *   POST /tour/close                      No thanks to the tour  account_tour_close
 *
 * The work is in AccountService (Deps::account()). These functions read the
 * form, pick the template data and choose the response.
 *
 * After a successful POST each page redirects (303) back to its GET page
 * with ?done=<code>. The code only selects one of a fixed set of messages
 * below; nothing from the address is ever printed.
 *
 * The two passkey JSON calls come from passkey.js and answer
 * {ok: true, ...} or {ok: false, message} with status 400. Adding a passkey
 * needs the current password (Q-P2 A), checked by the options call before
 * any challenge exists.
 *
 * The contact address (B2 step 8) is ContactService's (Deps::contact()).
 * Changing and Resend send the confirmation mail in the same request
 * (P-1 B*): form-send.js asks for JSON and gets {ok: true, redirect} to
 * the page with ?done=<code>, or {ok: false, message}; without script the
 * same POST answers with the redirect or the page with the error.
 */

use Bfm\Core\Auth\ContactOutcome;
use Bfm\Core\Auth\ContactService;
use Bfm\Core\Auth\Passkey\PasskeyError;
use Bfm\Core\Auth\Passkey\PasskeyService;
use Bfm\Core\Deps;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;

if (!function_exists('account_index'))
	{
	function account_index(Request $request, Deps $deps): Response
		{
		return Response::redirect('/account/sessions');
		}
	}

// ================================================================= logins

if (!function_exists('account_sessions'))
	{
	function account_sessions(Request $request, Deps $deps): Response
		{
		$account = $deps->account();

		return account_render($deps, 'account/sessions', [
			'tab'      => 'sessions',
			'notice'   => account_notice($request, [
				'ended'  => 'That login has been ended.',
				'gone'   => 'That login had already ended.',
				'others' => 'Every other login has been ended.',
			]),
			'logins'   => $account->logins(),
			'timezone' => $account->timezone(),
		]);
		}
	}

if (!function_exists('account_session_end'))
	{
	function account_session_end(Request $request, Deps $deps): Response
		{
		$id      = (int) $request->route('id', '0');
		$account = $deps->account();

		// Ending the login this browser is using is logging out: the cookie
		// has to be cleared too, and there is no account page to return to.
		if ($account->isCurrentLogin($id))
			{
			return $deps->auth()->logout($request, Response::redirect('/'));
			}

		return Response::redirect('/account/sessions?done=' . ($account->endLogin($id) ? 'ended' : 'gone'));
		}
	}

if (!function_exists('account_sessions_end_others'))
	{
	function account_sessions_end_others(Request $request, Deps $deps): Response
		{
		// C6: the request names this browser in "Your other logins were ended".
		$deps->account()->endOtherLogins($request);

		return Response::redirect('/account/sessions?done=others');
		}
	}

// =============================================================== password

if (!function_exists('account_password_form'))
	{
	function account_password_form(Request $request, Deps $deps): Response
		{
		return account_password_page($request, $deps, []);
		}
	}

if (!function_exists('account_password'))
	{
	function account_password(Request $request, Deps $deps): Response
		{
		$outcome = $deps->account()->changePassword(
			(string) $request->post('current_password', ''),
			(string) $request->post('new_password', ''),
			(string) $request->post('new_password_confirm', ''),
			$request,
		);

		if ($outcome->ok)
			{
			return $outcome->applyCookies(
				Response::redirect('/account/password?done=changed'),
				$request->isSecure(),
			);
			}

		// No password is ever sent back into the form.
		return account_password_page($request, $deps, $outcome->errors);
		}
	}

if (!function_exists('account_password_page'))
	{
	/**
	 * @param list<string> $errors
	 */
	function account_password_page(Request $request, Deps $deps, array $errors): Response
		{
		$account = $deps->account();

		return account_render($deps, 'account/password', [
			'tab'       => 'password',
			'notice'    => $errors === [] ? account_notice($request, [
				'changed' => 'Your password has been changed. Every other login has been ended.',
			]) : null,
			'errors'    => $errors,
			'changedAt' => $account->passwordChangedAt(),
			'timezone'  => $account->timezone(),
			'minimum'   => $account->passwordMinimum(),
			// C8 (Q3 A, P-4 A): someone else set this password and asked them to
			// choose their own; every other page sends them here until they do.
			'forced'    => $deps->user()?->mustChangePassword ?? false,
		]);
		}
	}

// ================================================================ contact

if (!function_exists('account_contact_form'))
	{
	function account_contact_form(Request $request, Deps $deps): Response
		{
		return account_contact_page($request, $deps, null, null);
		}
	}

if (!function_exists('account_contact'))
	{
	function account_contact(Request $request, Deps $deps): Response
		{
		$contact  = $deps->contact();
		$password = (string) $request->post('current_password', '');
		$remove   = $request->post('action') === 'clear';
		$typed    = $remove ? '' : (string) $request->post('contact_email', '');

		$outcome = $remove
			? $contact->remove($password, $request)
			: $contact->change($typed, $password, $request);

		return account_contact_answer($request, $deps, $outcome, $remove ? null : $typed);
		}
	}

if (!function_exists('account_contact_resend'))
	{
	function account_contact_resend(Request $request, Deps $deps): Response
		{
		return account_contact_answer($request, $deps, $deps->contact()->resend(), null);
		}
	}

if (!function_exists('account_contact_cancel'))
	{
	function account_contact_cancel(Request $request, Deps $deps): Response
		{
		return account_contact_answer($request, $deps, $deps->contact()->cancel(), null);
		}
	}

if (!function_exists('account_contact_answer'))
	{
	/**
	 * Done: back to the page with ?done=<code> (JSON {ok, redirect} for
	 * form-send.js). Refused: the page with the reason ({ok: false, message}
	 * with status 400), and what was typed shown again. Never a password.
	 */
	function account_contact_answer(Request $request, Deps $deps, ContactOutcome $outcome, ?string $typed): Response
		{
		$json = str_contains((string) $request->header('Accept'), 'application/json');

		if ($outcome->is(ContactOutcome::DONE))
			{
			$to = '/account/contact?done=' . $outcome->code;

			return $json ? Response::json(['ok' => true, 'redirect' => $to]) : Response::redirect($to);
			}

		if ($json)
			{
			return Response::json(['ok' => false, 'message' => $outcome->message()], 400);
			}

		return account_contact_page($request, $deps, $outcome->message(), $typed);
		}
	}

if (!function_exists('account_contact_page'))
	{
	/**
	 * $typed is what the user typed when it was refused, shown again so it
	 * can be corrected; null leaves the field empty.
	 */
	function account_contact_page(Request $request, Deps $deps, ?string $error, ?string $typed): Response
		{
		$contact = $deps->contact();
		$state   = $contact->state();

		return account_render($deps, 'account/contact', [
			'tab'        => 'contact',
			'notice'     => $error === null ? $contact->notice($request->query('done')) : null,
			'error'      => $error,
			'email'      => $state['email'],
			'verified'   => $state['verified'],
			'pending'    => $state['pending'],
			'mailOn'     => $state['mailOn'],
			'notSetUp'   => ContactService::notSetUpMessage(),
			'value'      => (string) $typed,
		]);
		}
	}

// ============================================================== lockouts

if (!function_exists('account_lockouts'))
	{
	function account_lockouts(Request $request, Deps $deps): Response
		{
		$account = $deps->account();

		// lockedOut() refuses a non-admin with a 403 before anything is shown.
		return account_render($deps, 'account/lockouts', [
			'tab'        => 'lockouts',
			'notice'     => account_notice($request, [
				'unlocked' => 'Unlocked. That login name can try again now.',
				'none'     => 'That login name was not locked.',
				'cleared'  => 'Cleared. That login name can ask for reset links again now.',
				'nothing'  => 'That login name had no reset requests to clear.',
			]),
			'locked'     => $account->lockedOut(),
			'rule'       => $account->lockoutRule(),
			'resets'     => $account->resetRequestsUsedUp(),
			'resetLimit' => $account->resetRequestsPerDay(),
			'resetAll'   => \Bfm\Core\Auth\ResetRequests::allLimit($account->resetRequestsPerDay()),
		]);
		}
	}

if (!function_exists('account_clear_resets'))
	{
	function account_clear_resets(Request $request, Deps $deps): Response
		{
		$cleared = $deps->account()->clearResetRequests((string) $request->post('login_name', ''));

		return Response::redirect('/account/lockouts?done=' . ($cleared ? 'cleared' : 'nothing'));
		}
	}

if (!function_exists('account_unlock'))
	{
	function account_unlock(Request $request, Deps $deps): Response
		{
		$unlocked = $deps->account()->unlock((string) $request->post('login_name', ''));

		return Response::redirect('/account/lockouts?done=' . ($unlocked ? 'unlocked' : 'none'));
		}
	}

// ============================================================== passkeys

if (!function_exists('account_passkeys'))
	{
	function account_passkeys(Request $request, Deps $deps): Response
		{
		return account_passkeys_page($request, $deps, null);
		}
	}

if (!function_exists('account_passkey_options'))
	{
	function account_passkey_options(Request $request, Deps $deps): Response
		{
		try
			{
			return Response::json([
				'ok'      => true,
				'options' => $deps->passkeys()->registrationOptions(
					$request->header('Origin'),
					(string) $request->post('password', ''),
					$request->clientIp(),
				),
			]);
			}
		catch (PasskeyError $e)
			{
			return Response::json(['ok' => false, 'message' => $e->userMessage], 400);
			}
		}
	}

if (!function_exists('account_passkey_add'))
	{
	function account_passkey_add(Request $request, Deps $deps): Response
		{
		try
			{
			$deps->passkeys()->finishRegistration(
				PasskeyService::readCredential($request->post('credential')),
				(string) $request->post('label', ''),
				$request->header('User-Agent'),
				$request->clientIp(),
			);
			}
		catch (PasskeyError $e)
			{
			return Response::json(['ok' => false, 'message' => $e->userMessage], 400);
			}

		return Response::json(['ok' => true, 'redirect' => '/account/passkeys?done=added']);
		}
	}

if (!function_exists('account_passkey_rename'))
	{
	function account_passkey_rename(Request $request, Deps $deps): Response
		{
		$error = $deps->passkeys()->rename(
			(int) $request->route('id', '0'),
			(string) $request->post('label', ''),
		);

		if ($error !== null)
			{
			return account_passkeys_page($request, $deps, $error);
			}

		return Response::redirect('/account/passkeys?done=renamed');
		}
	}

if (!function_exists('account_passkey_delete'))
	{
	function account_passkey_delete(Request $request, Deps $deps): Response
		{
		// C6: this browser is named in "A passkey was removed".
		$removed = $deps->passkeys()->remove((int) $request->route('id', '0'), $request->clientIp(), $request->header('User-Agent'));

		return Response::redirect('/account/passkeys?done=' . ($removed ? 'removed' : 'gone'));
		}
	}

if (!function_exists('account_passkeys_page'))
	{
	/**
	 * The passkeys page. $error is a refused rename's message, or null.
	 */
	function account_passkeys_page(Request $request, Deps $deps, ?string $error): Response
		{
		$account = $deps->account();
		$list    = [];

		foreach ($deps->passkeys()->mine() as $p)
			{
			$list[] = [
				'id'       => $p['id'],
				'label'    => $p['label'],
				'created'  => $account->formatTime($p['createdUnix']),
				'lastUsed' => $p['lastUsedUnix'] === null ? 'Never' : $account->formatTime($p['lastUsedUnix']),
			];
			}

		return account_render($deps, 'account/passkeys', [
			'tab'      => 'passkeys',
			'notice'   => $error === null ? account_notice($request, [
				'added'   => 'Passkey added. You can now log in with it.',
				'renamed' => 'Passkey renamed.',
				'removed' => 'Passkey removed. It no longer works here, and any other browser logged in with it is logged out; you can also delete it from your device.',
				'gone'    => 'That passkey had already been removed.',
			]) : null,
			'error'    => $error,
			'passkeys' => $list,
			'timezone' => $account->timezone(),
		]);
		}
	}

// ============================================================ acting for
//
// B3 step 13 (plan section 7, P-3 A). The switch itself is ActingForService
// (Deps::actingFor()): it refuses anyone I am not linked to, anyone
// inactive, an Owner, and myself, and logs start and stop. While it is on,
// every page shows the "Acting for ... Stop" banner (layout.tpl).

if (!function_exists('account_acting_for'))
	{
	function account_acting_for(Request $request, Deps $deps): Response
		{
		return account_acting_for_page($request, $deps, null);
		}
	}

if (!function_exists('account_acting_for_start'))
	{
	function account_acting_for_start(Request $request, Deps $deps): Response
		{
		$refused = $deps->actingFor()->start((int) $request->postInt('user', 0));

		if ($refused !== null)
			{
			return account_acting_for_page($request, $deps, $refused);
			}

		return Response::redirect('/account/acting-for?done=started');
		}
	}

if (!function_exists('account_acting_for_stop'))
	{
	function account_acting_for_stop(Request $request, Deps $deps): Response
		{
		return Response::redirect('/account/acting-for?done=' . ($deps->actingFor()->stop() ? 'stopped' : 'off'));
		}
	}

if (!function_exists('account_acting_for_page'))
	{
	function account_acting_for_page(Request $request, Deps $deps, ?string $error): Response
		{
		$acting = $deps->actingFor();

		return account_render($deps, 'account/acting-for', [
			'tab'     => 'acting',
			'notice'  => $error === null ? account_notice($request, [
				'started'  => 'You are now acting for this person. ' . bfm_label('project') . ' pages use their rights, and what you change is logged as yours, for them.',
				'stopped'  => 'You are acting as yourself again.',
				'off'      => 'You were not acting for anyone.',
				// C8 Q8 A: the two buttons for the people I am responsible for.
				'password' => 'Password set. Every login of theirs has ended; they have been told by mail where mail can reach them.',
				'ended'    => 'Every login of theirs has ended.',
				]) : null,
			'error'   => $error,
			'current' => $acting->current(),
			'choices' => $acting->choices(),
			]);
		}
	}

// ================================================================ shared

// =========================================================== light or dark

if (!function_exists('account_look'))
	{
	/** M3 Part 3 step 3d (Q4 A): Light, Dark or Same as my device. */
	function account_look(Request $request, Deps $deps): Response
		{
		return account_look_page($request, $deps, null);
		}
	}

if (!function_exists('account_look_save'))
	{
	/**
	 * Saves the choice and comes back with ?done=saved or ?done=same; a value
	 * that is not one of the three draws the page again with 422 and saves
	 * nothing.
	 */
	function account_look_save(Request $request, Deps $deps): Response
		{
		$done = $deps->account()->setLook((string) ($request->post('look') ?? ''));

		if ($done === 'refused')
			{
			return account_look_page($request, $deps, 'Choose Light, Dark or Same as my device.')->withStatus(422);
			}

		return Response::redirect('/account/look?done=' . $done);
		}
	}

if (!function_exists('account_tour_close'))
	{
	/**
	 * No thanks on the Projects page's tour box (T1; Danny 12-12: a box until
	 * dismissed). The box is gone for good, on any device; the tour stays in
	 * Help. Back to the Projects page.
	 */
	function account_tour_close(Request $request, Deps $deps): Response
		{
		$deps->account()->closeTour();

		return Response::redirect('/projects');
		}
	}

if (!function_exists('account_look_page'))
	{
	function account_look_page(Request $request, Deps $deps, ?string $error): Response
		{
		return account_render($deps, 'account/look', [
			'tab'     => 'look',
			'notice'  => $error !== null ? null : account_notice($request, [
				'saved' => 'Saved.',
				'same'  => 'Nothing had changed.',
				]),
			'error'   => $error,
			'look'    => $deps->account()->look() ?? 'device',
			'choices' => [
				['value' => 'light', 'label' => 'Light', 'hint' => 'Dark text on a light page, whatever the device is set to.'],
				['value' => 'dark', 'label' => 'Dark', 'hint' => 'Light text on a dark page, whatever the device is set to.'],
				['value' => 'device', 'label' => 'Same as my device', 'hint' => 'Light or dark as this computer or phone is set, changing when it does.'],
				],
			]);
		}
	}

if (!function_exists('account_render'))
	{
	/**
	 * @param array<string,mixed> $data must include 'tab'
	 */
	function account_render(Deps $deps, string $template, array $data): Response
		{
		return Response::html($deps->view()->render($template, $data));
		}
	}

if (!function_exists('account_notice'))
	{
	/**
	 * The message for ?done=<code>, or null. Only codes in $messages are
	 * recognized; anything else is ignored.
	 *
	 * @param array<string,string> $messages
	 */
	function account_notice(Request $request, array $messages): ?string
		{
		$code = $request->query('done');

		return ($code !== null && isset($messages[$code])) ? $messages[$code] : null;
		}
	}
