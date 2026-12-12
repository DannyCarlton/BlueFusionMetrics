<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

use Bfm\Core\Db\Transaction;
use Bfm\Core\Http\Request;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\Permissions;

/**
 * The account pages' tool (B1 step 6, plan section 6), reached through
 * Deps::account().
 *
 *   logins          the active-logins list, end one, end all others (Q9 A)
 *   password        change it (Q8 A): other logins ended, this one renewed
 *   lockouts        security.manage only (B3; was is_admin): locked-out
 *                   login names, and Unlock (P-8c A); login names whose
 *                   reset requests are used up for the day, and Clear
 *                   (B2 step 9, J4)
 *
 * The contact address moved to ContactService in B2 step 8 (it now needs
 * the password and a confirmation link).
 *
 * A password change mails "Your password was changed" to a confirmed
 * contact address (B2 step 9), through SecurityNotices.
 *
 * Safe to hand to pages because of its shape: every method acts on the
 * logged-in user's own rows in the current account, except the lockout and
 * reset-request methods, which require security.manage themselves through
 * Permissions (the nav hides the tab too, but the service does not rely on
 * it). It returns plain arrays and strings: no
 * token, no form secret, no password hash.
 *
 * Every method needs a logged-in user. Called without one, it throws: that
 * means a route was left outside the RequireLogin group.
 *
 * B3 step 7 (the Q19 rule): every change is logged in the same transaction
 * as the change; notice mail is queued after it.
 *   login.ended           one of my other logins ended
 *   login.ended_others    every other login ended
 *   password.changed      on the account page
 *   lockout.cleared       Unlock (security.manage)
 *   reset_requests.cleared  Clear (security.manage)
 *   look.changed          Light, Dark or Same as my device (M3 Part 3 step 3d)
 */
final class AccountService
	{
	/** Date format for the account pages, in the user's time zone. */
	private const DATE_FORMAT = 'M j, Y g:i A';

	private ?string $timezone = null;

	public function __construct(
		private readonly CredentialStore $users,
		private readonly SessionStore $sessions,
		private readonly LoginThrottle $throttle,
		private readonly SessionContext $context,
		private readonly LoginService $login,
		private readonly AuthConfig $auth,
		private readonly PasswordPolicy $policy,
		private readonly string $siteHost,
		private readonly ResetRequests $resetRequests,
		private readonly SecurityNotices $notices,
		private readonly Permissions $permissions,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
		// E2 6b finding 5: a password change ends any reset link still out.
		private readonly EmailTokens $tokens,
	)
		{
		}

	// ============================================================ logins

	/**
	 * The user's valid logins, most recently used first.
	 *
	 * @return list<array{id:int, device:string, agent:string, ip:string, method:string, length:string, started:string, lastSeen:string, current:bool}>
	 */
	public function logins(): array
		{
		$me      = $this->me();
		$current = $this->myRecord()->id;
		$lengths = array_column($this->login->lengthChoices(), 'label', 'value');

		// A length switched off since the login began still needs a label.
		$lengths += ['idle' => 'Indefinitely'];

		$out = [];

		foreach ($this->sessions->listForUser($me->id) as $row)
			{
			$out[] = [
				'id'       => $row['id'],
				'device'   => UserAgentLabel::describe($row['agent']),
				'agent'    => (string) $row['agent'],
				'ip'       => (string) $row['ip'],
				'method'   => $row['method'] === 'passkey' ? 'Passkey' : 'Password',
				'length'   => $lengths[$row['kind']] ?? $row['kind'],
				'started'  => $this->formatTime($row['createdUnix']),
				'lastSeen' => $this->formatTime($row['seenUnix']),
				'current'  => $row['id'] === $current,
			];
			}

		// The current login first, whatever its last-seen time says (it is
		// written at most every 5 minutes, so another tab can look newer).
		usort($out, static fn (array $a, array $b): int => (int) $b['current'] <=> (int) $a['current']);

		return $out;
		}

	/** True when $sessionId is the login this request arrived with. */
	public function isCurrentLogin(int $sessionId): bool
		{
		return $this->myRecord()->id === $sessionId;
		}

	/**
	 * Ends one of the user's OTHER logins. The current one is ended through
	 * LoginService::logout() instead, which also clears the cookie.
	 *
	 * @return bool false when it had already ended (another tab, expiry)
	 */
	public function endLogin(int $sessionId): bool
		{
		if ($this->isCurrentLogin($sessionId))
			{
			throw new \LogicException('The current login is ended by logging out.');
			}

		$me = $this->me()->id;

		return $this->transaction->run(function () use ($me, $sessionId): bool
			{
			$ended = $this->sessions->endForUser($me, $sessionId);

			if ($ended)
				{
				$this->log->record('login.ended', 'user', $me, null, ['login' => $sessionId]);
				}

			return $ended;
			});
		}

	/**
	 * Ends every other login. C6 (Q14 A): "Your other logins were ended"
	 * goes to the person by their choice, naming this browser, so someone
	 * whose login was taken over hears that the taker locked them out.
	 *
	 * @return int logins ended
	 */
	public function endOtherLogins(?Request $request = null): int
		{
		$me   = $this->me()->id;
		$keep = $this->myRecord()->id;

		$ended = $this->transaction->run(function () use ($me, $keep): int
			{
			$ended = $this->sessions->endOthersForUser($me, $keep);

			if ($ended > 0)
				{
				$this->log->record('login.ended_others', 'user', $me, null, ['count' => $ended]);
				}

			return $ended;
			});

		$this->notices->loginsEnded($me, $ended, false, $request?->clientIp(), $request?->header('User-Agent'));

		return $ended;
		}

	// ========================================================== password

	/** When the password was last changed, formatted; null if never recorded. */
	public function passwordChangedAt(): ?string
		{
		$unix = $this->profile()['passwordChangedUnix'];
		return $unix === null ? null : $this->formatTime($unix);
		}

	/**
	 * Changes the password (plan section 6, Q8 A).
	 *
	 * Order:
	 *   1. Lockout check on the user's login name. The current-password check
	 *      is a password guess like any other, so it shares the login lockout:
	 *      someone who has taken over a logged-in browser cannot use this form
	 *      to guess the password without limit.
	 *   2. Current password: blank -> message; wrong -> recorded as a failure,
	 *      "Your current password is wrong." (or the lockout message if that
	 *      failure is the one that locks).
	 *   3. New password: the PasswordPolicy rules, not the same as the current
	 *      one, and typed the same twice. All problems listed together.
	 *   4. Stored. Every other login of this user ended. This login gets a new
	 *      token and form secret. The name's failures cleared.
	 *   5. "Your password was changed" queued to a confirmed contact address
	 *      (B2 step 9), naming this browser and address.
	 */
	public function changePassword(string $current, string $new, string $confirm, Request $request): PasswordChangeOutcome
		{
		try
			{
			return $this->changePasswordHeld($current, $new, $confirm, $request);
			}
		finally
			{
			$this->throttle->releaseAll();
			}
		}

	/**
	 * The body of changePassword(), which lets the login name's hold go on every way out
	 * (LoginThrottle::checkAndHold, E2 security review 6c, R-A1).
	 */
	private function changePasswordHeld(string $current, string $new, string $confirm, Request $request): PasswordChangeOutcome
		{
		$me   = $this->me();
		$name = $me->loginName;

		$locked = $this->throttle->checkAndHold($name);
		if ($locked > 0)
			{
			return PasswordChangeOutcome::failed([LoginService::lockedMessage($locked)]);
			}

		if ($current === '')
			{
			return PasswordChangeOutcome::failed(['Enter your current password.']);
			}

		if (mb_strlen($current, 'UTF-8') > PasswordPolicy::MAXIMUM_LENGTH
			|| !PasswordHasher::verify($current, $this->users->hashFor($me->id))
		)
			{
			$this->throttle->recordFailure($name, $request->clientIp());
			$locked = $this->throttle->lockedForSeconds($name);

			return PasswordChangeOutcome::failed([
				$locked > 0 ? LoginService::lockedMessage($locked) : 'Your current password is wrong.',
			]);
			}

		$profile = $this->profile();
		$errors  = $this->policy->validate($new, [
			'login'   => $name,
			'contact' => (string) $profile['contactEmail'],
			'name'    => $profile['displayName'],
			'host'    => $this->siteHost,
		]);

		if ($new !== '' && $new === $current)
			{
			$errors[] = 'The new password is the same as the current one.';
			}

		if ($new !== $confirm)
			{
			$errors[] = 'The two new passwords do not match.';
			}

		if ($errors !== [])
			{
			return PasswordChangeOutcome::failed($errors);
			}

		$hash    = PasswordHasher::hash($new);
		$renewed = $this->transaction->run(function () use ($me, $hash, $name): NewSession
			{
			$this->users->setPassword($me->id, $hash);
			$ended   = $this->sessions->endOthersForUser($me->id, $this->myRecord()->id);
			$renewed = $this->sessions->rotate($this->myRecord());
			$this->throttle->clear($name);
			$this->tokens->deleteForUser($me->id, 'reset');
			$this->log->record('password.changed', 'user', $me->id, null, ['other_logins_ended' => $ended]);
			$this->users->endPendingContact($me->id, $this->tokens, function (string $dropped) use ($me): void
				{
				$this->log->record('contact.change_canceled', 'user', $me->id, null, ['dropped' => $dropped, 'by' => 'password.changed']);
				});

			return $renewed;
			});

		$this->notices->passwordChanged($me->id, $request->clientIp(), $request->header('User-Agent'));

		return PasswordChangeOutcome::succeeded($renewed);
		}

	/** For the form's hint text. */
	public function passwordMinimum(): int
		{
		return PasswordPolicy::MINIMUM_LENGTH;
		}

	// ============================================================== look

	/**
	 * Light, Dark or Same as my device (M3 Part 3 step 3d, Q4 A): the
	 * logged-in person's own, also while acting for someone (the page is
	 * drawn for whoever is looking at it). 'light', 'dark', or null.
	 */
	public function look(): ?string
		{
		return $this->users->look($this->me()->id);
		}

	/**
	 * Saves the choice: 'light', 'dark' or 'device' (stored as null).
	 * Returns 'saved', 'same' (nothing changed), or 'refused' for any other
	 * value (nothing saved). Logged in the same transaction.
	 */
	public function setLook(string $choice): string
		{
		if ($choice !== 'device' && !in_array($choice, CredentialStore::LOOKS, true))
			{
			return 'refused';
			}

		$me   = $this->me()->id;
		$to   = $choice === 'device' ? null : $choice;
		$from = $this->users->look($me);

		if ($from === $to)
			{
			return 'same';
			}

		$this->transaction->run(function () use ($me, $from, $to): void
			{
			$this->users->setLook($me, $to);
			$this->log->record('look.changed', 'user', $me, null, ['from' => $from ?? 'device', 'to' => $to ?? 'device']);
			});

		return 'saved';
		}

	// ============================================================== tour

	/**
	 * Whether the Projects page offers the tour (T1; Danny 12-12: a box
	 * until dismissed): the logged-in person has neither clicked No thanks
	 * nor finished it. Never while acting for someone: the page is theirs.
	 */
	public function tourOffered(): bool
		{
		return $this->context->record()?->actingForUserId === null && $this->users->tourOpen($this->me()->id);
		}

	/** No thanks (and, from T1 Part 4, the tour's end): the box goes for good. Not logged: a display choice. */
	public function closeTour(): void
		{
		$this->users->closeTour($this->me()->id);
		}

	// ======================================== lockouts (security.manage)

	/**
	 * Locked-out login names in this account, security.manage only (P-8c A).
	 *
	 * @return list<array{name:string, failures:int, minutes:int, lastIp:string, isUser:bool}>
	 */
	public function lockedOut(): array
		{
		$this->requireAdmin();

		$locked = $this->throttle->lockedNames();
		$known  = array_flip($this->users->existingNames(array_column($locked, 'name')));

		$out = [];

		foreach ($locked as $row)
			{
			$out[] = [
				'name'     => $row['name'],
				'failures' => $row['failures'],
				'minutes'  => max(1, (int) ceil($row['seconds'] / 60)),
				'lastIp'   => (string) $row['lastIp'],
				'isUser'   => isset($known[$row['name']]),
			];
			}

		return $out;
		}

	/**
	 * Unlocks a login name (security.manage): its failures are deleted, so it may
	 * try again at once with a full allowance.
	 *
	 * @return bool false when it had no failures (already unlocked)
	 */
	public function unlock(string $loginName): bool
		{
		$this->requireAdmin();

		$name = LoginName::normalize($loginName);

		if ($name === '')
			{
			return false;
			}

		return $this->transaction->run(function () use ($name): bool
			{
			$cleared = $this->throttle->clear($name);

			if ($cleared > 0)
				{
				$this->log->record('lockout.cleared', 'login_name', null, null, ['login_name' => $name, 'failures' => $cleared]);
				}

			return $cleared > 0;
			});
		}

	/**
	 * Login names that have used up today's reset requests, security.manage only
	 * (B2 step 9, J4). Names nobody has cannot appear: a request for one is
	 * refused and never recorded.
	 *
	 * @return list<array{name:string, requests:int, hours:int, minutes:int, lastIp:string}>
	 */
	public function resetRequestsUsedUp(): array
		{
		$this->requireAdmin();

		$out = [];

		foreach ($this->resetRequests->usedUp($this->auth->resetRequestsPerDay) as $row)
			{
			// Rounded up to the minute, then split: "3 hours 5 minutes".
			$minutes = max(1, (int) ceil($row['freesInSeconds'] / 60));

			$out[] = [
				'name'     => $row['name'],
				'requests' => $row['requests'],
				'hours'    => intdiv($minutes, 60),
				'minutes'  => $minutes % 60,
				'lastIp'   => (string) $row['lastIp'],
			];
			}

		return $out;
		}

	/**
	 * Clears a login name's reset requests (security.manage), so it may ask for
	 * reset links again at once with a full allowance. Its reset links
	 * already sent are not touched.
	 *
	 * @return bool false when it had none (already cleared, or aged out)
	 */
	public function clearResetRequests(string $loginName): bool
		{
		$this->requireAdmin();

		$name = LoginName::normalize($loginName);

		if ($name === '')
			{
			return false;
			}

		return $this->transaction->run(function () use ($name): bool
			{
			$cleared = $this->resetRequests->clear($name);

			if ($cleared > 0)
				{
				$this->log->record('reset_requests.cleared', 'login_name', null, null, ['login_name' => $name, 'requests' => $cleared]);
				}

			return $cleared > 0;
			});
		}

	/** The daily reset-request allowance, for the lockouts page. */
	public function resetRequestsPerDay(): int
		{
		return $this->auth->resetRequestsPerDay;
		}

	/**
	 * The lockout rule in words, for the lockouts page.
	 *
	 * @return array{attempts:int, window:int, minutes:int}
	 */
	public function lockoutRule(): array
		{
		return [
			'attempts' => $this->auth->lockoutAttempts,
			'window'   => $this->auth->lockoutWindowMin,
			'minutes'  => $this->auth->lockoutMinutes,
		];
		}

	// ============================================================ shared

	/** The time zone the account pages show times in (user's, else account's). */
	public function timezone(): string
		{
		if ($this->timezone === null)
			{
			$tz = $this->profile()['timezone'];

			try
				{
				new \DateTimeZone($tz);
				}
			catch (\Exception)
				{
				$tz = 'UTC';
				}

			$this->timezone = $tz;
			}

		return $this->timezone;
		}

	/** Unix seconds as the account pages show them, in timezone(). */
	public function formatTime(int $unix): string
		{
		return (new \DateTimeImmutable('@' . $unix))
			->setTimezone(new \DateTimeZone($this->timezone()))
			->format(self::DATE_FORMAT);
		}

	/**
	 * @return array{loginName:string, displayName:string, contactEmail:?string, contactVerified:bool, passwordChangedUnix:?int, timezone:string}
	 */
	private function profile(): array
		{
		$profile = $this->users->profile($this->me()->id);

		if ($profile === null)
			{
			// The session middleware found this user a moment ago.
			throw new \RuntimeException('The logged-in user no longer exists.');
			}

		return $profile;
		}

	private function me(): CurrentUser
		{
		$user = $this->context->user();

		if ($user === null)
			{
			throw new \LogicException('Account pages need a logged-in user: is the route inside RequireLogin?');
			}

		return $user;
		}

	private function myRecord(): SessionRecord
		{
		$record = $this->context->record();

		if ($record === null)
			{
			throw new \LogicException('Account pages need a logged-in user: is the route inside RequireLogin?');
			}

		return $record;
		}

	/** B3: security.manage, through the one checking function. 403 otherwise. */
	private function requireAdmin(): void
		{
		$this->me();
		$this->permissions->require('security.manage');
		}
	}
