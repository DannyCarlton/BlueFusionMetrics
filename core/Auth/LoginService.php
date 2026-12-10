<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

use Bfm\Core\Http\BadRequest;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;

/**
 * Password login and logout (B1 plan section 5). The login page's one tool,
 * reached through Deps::auth().
 *
 * attempt() runs the plan's sequence, in order:
 *
 *   0. Blank or wrongly shaped input: a message, nothing recorded.
 *   1. Normalize the login name.
 *   2. Lockout check, before the password is looked at. A locked name gets
 *      the lockout message even with the right password.
 *   3. No user with that name: recorded as a failure. "No account uses that
 *      login name." (Q5 B: the name is revealed; decided.)
 *   4. Disabled user: "This account is disabled." Not recorded, so disabling
 *      someone cannot be probed into a lockout.
 *   4a. Invited, not yet joined (C8 Q1 A): "This login has not been set up
 *      yet..." Not recorded: there is no password to guess.
 *   5. Wrong password: recorded. "Wrong password." If that failure is the one
 *      that locks the name, the lockout message is shown instead, so the
 *      lock is not a surprise on the next try.
 *   6. Right password: hash upgraded if needed; new session (new token, new
 *      form secret); the name's failures cleared; last_login_at stamped;
 *      expired sessions and old failures purged (no cron).
 *   7. C8 (Q17 A): the browser is recorded, and a new one warned about
 *      (NewBrowserCheck); the outcome carries the browser cookie.
 *
 * What it never does: return or expose the session token (LoginOutcome keeps
 * it), or touch any account but the current one (every store is scoped).
 */
final class LoginService
	{
	public function __construct(
		private readonly CredentialStore $users,
		private readonly LoginThrottle $throttle,
		private readonly SessionStore $sessions,
		private readonly SessionContext $context,
		private readonly AuthConfig $auth,
		// C8: optional, so B1's self-tests can build the login alone.
		private readonly ?NewBrowserCheck $browsers = null,
	)
		{
		}

	/**
	 * @param string $lengthKind 'browser' | 'fixed' | 'idle' from the form
	 */
	public function attempt(string $loginName, string $password, string $lengthKind, Request $request): LoginOutcome
		{
		try
			{
			return $this->attemptHeld($loginName, $password, $lengthKind, $request);
			}
		finally
			{
			$this->throttle->releaseAll();
			}
		}

	/**
	 * The body of attempt(), which lets the login name's hold go on every way out
	 * (LoginThrottle::checkAndHold, E2 security review 6c, R-A1).
	 */
	private function attemptHeld(string $loginName, string $password, string $lengthKind, Request $request): LoginOutcome
		{
		// A value that is not one of the offered choices can only come from a
		// forged form. Refuse it outright rather than guess a length.
		if (!\in_array($lengthKind, $this->lengthKinds(), true))
			{
			throw new BadRequest('That login length is not one of the choices.');
			}

		$name = LoginName::normalize($loginName);

		if (!LoginName::isValid($name))
			{
			return LoginOutcome::failed('Enter your login name. It looks like an email address.');
			}

		if ($password === '')
			{
			return LoginOutcome::failed('Enter your password.');
			}

		$locked = $this->throttle->checkAndHold($name);
		if ($locked > 0)
			{
			return LoginOutcome::failed(self::lockedMessage($locked));
			}

		$user = $this->users->findForLogin($name);

		if ($user === null)
			{
			return $this->failure($name, $request, 'No account uses that login name.');
			}

		if (!$user['active'])
			{
			return LoginOutcome::failed('This account is disabled.');
			}

		if ($user['invited'])
			{
			return LoginOutcome::failed(self::notJoinedMessage());
			}

		// A password longer than any password can be is wrong without
		// hashing it: hashing a megabyte of input on request is a free
		// way to tie up the server.
		if (mb_strlen($password, 'UTF-8') > PasswordPolicy::MAXIMUM_LENGTH
			|| !PasswordHasher::verify($password, $user['hash'])
		)
			{
			return $this->failure($name, $request, 'Wrong password.');
			}

		// --- success ---------------------------------------------------------
		if ($user['hash'] !== null && PasswordHasher::needsRehash($user['hash']))
			{
			$this->users->upgradeHash($user['id'], PasswordHasher::hash($password));
			}

		$new = $this->sessions->create(
			$user['id'],
			$lengthKind,
			'password',
			$request->clientIp(),
			$request->header('User-Agent'),
		);

		$this->throttle->clear($name);
		$this->users->recordLogin($user['id']);
		$this->sessions->purgeExpired();
		$this->throttle->purgeOld();

		return LoginOutcome::succeeded($new)->withBrowser($this->browsers?->atLogin($user['id'], $request, 'password'));
		}

	/**
	 * Ends the current login, if any, and clears its cookie. The page adds
	 * the redirect; logout is POST-only (a link on another site cannot log
	 * anyone out) and passes the CSRF check like any other form.
	 */
	public function logout(Request $request, Response $response): Response
		{
		$record = $this->context->record();

		if ($record !== null)
			{
			$this->sessions->end($record->id);
			}

		$secure = $request->isSecure();

		return $response->withoutCookie(AuthCookies::sessionName($secure), AuthCookies::removal($secure));
		}

	/**
	 * Where to go after logging in. Only a site-relative path that passes the
	 * redirect guard; never back to the login or logout pages; otherwise "/".
	 */
	public function safeReturn(?string $return): string
		{
		if ($return === null || $return === '' || \strlen($return) > 2000 || !Response::isSafeLocation($return))
			{
			return '/';
			}

		$path = (string) strtok($return, '?#');

		if ($path === RequireLogin::LOGIN_PATH || str_starts_with($path, RequireLogin::LOGIN_PATH . '/')
			|| $path === '/logout'
		)
			{
			return '/';
			}

		return $return;
		}

	/**
	 * The login-length choices for the form, in order. "Indefinitely" is
	 * left out entirely when the site owner has switched it off.
	 *
	 * @return list<array{value:string, label:string, note:string}>
	 */
	public function lengthChoices(): array
		{
		$days = $this->auth->fixedDays;

		$choices = [
			['value' => 'browser', 'label' => 'This session only', 'note' => ''],
			['value' => 'fixed', 'label' => $days . ($days === 1 ? ' day' : ' days'), 'note' => ''],
		];

		if ($this->auth->allowIndefinite)
			{
			$choices[] = [
				'value' => 'idle',
				'label' => 'Indefinitely',
				'note'  => 'Only on a computer that is yours and secured.',
			];
			}

		return $choices;
		}

	/**
	 * @return list<string>
	 */
	private function lengthKinds(): array
		{
		return array_column($this->lengthChoices(), 'value');
		}

	private function failure(string $name, Request $request, string $message): LoginOutcome
		{
		$this->throttle->recordFailure($name, $request->clientIp());

		$locked = $this->throttle->lockedForSeconds($name);

		return LoginOutcome::failed($locked > 0 ? self::lockedMessage($locked) : $message);
		}

	/** C8: a login whose invitation has not been used yet. Also the reset page's answer. */
	public static function notJoinedMessage(): string
		{
		return 'This login has not been set up yet. Use the invitation link, or ask whoever invited you to send it again.';
		}

	/** Also used by the password page, whose current-password check shares the lockout. */
	public static function lockedMessage(int $seconds): string
		{
		$minutes = max(1, (int) ceil($seconds / 60));

		return 'Too many failed attempts. Try again in about ' . $minutes
			. ($minutes === 1 ? ' minute.' : ' minutes.');
		}
	}
