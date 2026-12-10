<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

use Bfm\Core\Auth\Passkey\PasskeyStore;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Error\Logger;
use Bfm\Core\Http\Request;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Mail\Mailer;
use Bfm\Core\Mail\SendResult;

/**
 * Password reset by email (B2 plan section 6), reached by the public reset
 * pages through Deps::passwordReset().
 *
 * request() -- POST /password/reset, one field: the login name (Q9 A).
 * Checked in this order; the first that applies answers:
 *
 *   1. Mail not set up: say so.
 *   2. Not a login-name shape: ask for one.
 *   3. Unknown name: "No login with that name." (Q5 B: names are revealed,
 *      as on the login page.)
 *   4. Disabled user: "This account is disabled." (as the login page says)
 *   5. No confirmed contact address: ask the administrator.
 *   6. No password at all (a passkey-only user): ask the administrator.
 *      Whether such a user may set a first password this way is Q-P1,
 *      settled in C8; until then, refused.
 *   7. auth.reset_requests_per_day reached in the last 24 hours (H5a):
 *      refused, and the refusal is not counted.
 *   8. Otherwise: recorded, the user's earlier reset links deleted ("asking
 *      again cancels the old link"), a new link made (reset_link_minutes),
 *      the mail sent in this request (P-1 B*), and the address shown partly
 *      hidden.
 *   Nothing in 1-7 is recorded or sent.
 *
 * checkLink() -- GET /password/reset/{token}: is the link live? Never uses
 * it up: mail scanners open links before the user does.
 *
 * complete() -- POST /password/reset/{token}:
 *
 *   1. Link live (database clock), user still there and not disabled.
 *   2. PasswordPolicy, typed the same twice. On a problem the link stays
 *      live and the form comes back.
 *   3. The link used up (only one request can win). Password stored,
 *      password_changed_at set, any other reset links deleted, EVERY login
 *      of the user ended (Q6a A), the name's lockout failures cleared (Q6).
 *      The reset-request count is left alone.
 *   4. Notice queued to a confirmed contact address, listing the user's
 *      passkeys by name and date added (H6b A).
 *
 * Safe on Deps: it acts only on the account the request arrived at, takes
 * a login name or a link secret, and returns plain words. No hash, no
 * token, no full address leaves it.
 *
 * B3 step 7 (the Q19 rule), in the same transaction as the change:
 *   password.reset_requested  a link was made and mailed. Nobody is logged
 *                             in and anyone can type a login name, so the
 *                             actor is the label 'visitor', not the user
 *   password.reset            a link was used; the actor is the user it
 *                             belongs to (recordAs)
 */
final class PasswordResetService
	{
	/** Passkey dates in the notice, in the user's time zone. */
	private const DATE_FORMAT = 'M j, Y';

	public function __construct(
		private readonly CredentialStore $users,
		private readonly EmailTokens $tokens,
		private readonly ResetRequests $requests,
		private readonly SessionStore $sessions,
		private readonly LoginThrottle $throttle,
		private readonly PasskeyStore $passkeys,
		private readonly Mailer $mailer,
		private readonly AuthConfig $auth,
		private readonly PasswordPolicy $policy,
		private readonly Logger $logger,
		private readonly string $siteHost,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
	)
		{
		}

	/** False when the site cannot send mail: the pages say so instead of offering the form. */
	public function isAvailable(): bool
		{
		return $this->mailer->isSetUp();
		}

	public static function notSetUpMessage(): string
		{
		return 'Password reset by email is not set up on this site. Ask the site\'s administrator.';
		}

	// ============================================================ request

	public function request(string $loginName, Request $request): ResetOutcome
		{
		if (!$this->isAvailable())
			{
			return ResetOutcome::refused(self::notSetUpMessage());
			}

		$name = LoginName::normalize($loginName);

		if (!LoginName::isValid($name))
			{
			return ResetOutcome::refused('Enter your login name. It looks like an email address.');
			}

		$user = $this->users->findForReset($name);

		if ($user === null)
			{
			return ResetOutcome::refused('No login with that name.');
			}

		if (!$user['active'])
			{
			return ResetOutcome::refused('This account is disabled.');
			}

		if ($user['invited'] && !$user['hasPassword'])
			{
			// C8: an invitation waits; its link is the way in.
			return ResetOutcome::refused(LoginService::notJoinedMessage());
			}

		if ($user['contactEmail'] === null || !$user['contactVerified'])
			{
			return ResetOutcome::refused(
				'This login has no confirmed contact address. Ask the site\'s administrator to reset your password.'
			);
			}

		if (!$user['hasPassword'])
			{
			return ResetOutcome::refused(
				'This login has no password to reset. Ask the site\'s administrator.'
			);
			}

		// Finding 12: per name AND requester, with a cap from all of them.
		if ($this->requests->isOverLimit($name, $request->clientIp(), $this->auth->resetRequestsPerDay))
			{
			return ResetOutcome::refused(
				'Too many reset requests for this login today. Try again tomorrow, or ask the site\'s administrator.'
			);
			}

		$token = $this->transaction->run(function () use ($name, $request, $user): string
			{
			$this->requests->record($name, $request->clientIp());
			$this->tokens->deleteForUser($user['id'], 'reset');
			$token = $this->tokens->issue($user['id'], 'reset', null, $this->auth->resetLinkMinutes * 60);
			$this->log->withLabel('visitor')->record('password.reset_requested', 'user', $user['id'], null, ['ip' => $request->clientIp()]);

			return $token;
			});

		// Finding 12: the answer names no part of the address (anyone may ask).
		$to = $user['contactEmail'];

		try
			{
			$result = $this->mailer->sendNow('reset', $to, 'mail/password-reset', [
				'displayName' => $user['displayName'],
				'loginName'   => $name,
				'token'       => $token,
				'validFor'    => self::duration($this->auth->resetLinkMinutes),
			], $user['displayName']);
			}
		catch (\InvalidArgumentException $e)
			{
			// The stored address passed FILTER_VALIDATE_EMAIL when it was
			// saved but not Message's stricter header rules. Nothing was
			// queued; the link is useless, so remove it.
			$this->tokens->deleteForUser($user['id'], 'reset');
			$this->logger->log('error', 'Password reset: contact address refused by the mailer.', [
				'user_id' => $user['id'],
				'reason'  => $e->getMessage(),
			]);

			return ResetOutcome::done(self::couldNotSend());
			}

		return match ($result->state)
			{
			SendResult::SENT     => ResetOutcome::done(
				'A reset link has been sent to the contact address for this login. It works for '
				. self::duration($this->auth->resetLinkMinutes) . '.'
			),
			SendResult::RETRYING => ResetOutcome::done(
				'We couldn\'t send the reset link to the contact address for this login just now. We\'ll keep trying for 30 minutes.'
			),
			default              => ResetOutcome::done(self::couldNotSend()),
			};
		}

	// ================================================================ use

	/**
	 * Whether a link is live, and for which login (the form's hidden
	 * username field, so a password manager files the new password under
	 * the right login). Null: unknown, expired, used, or the user is gone
	 * or disabled.
	 *
	 * @return array{loginName:string}|null
	 */
	public function checkLink(string $token): ?array
		{
		$row = $this->tokens->find($token, 'reset');

		if ($row === null || !$this->users->isActive($row['userId']))
			{
			return null;
			}

		$profile = $this->users->profile($row['userId']);

		return $profile === null ? null : ['loginName' => $profile['loginName']];
		}

	public function complete(string $token, string $new, string $confirm): ResetOutcome
		{
		$row = $this->tokens->find($token, 'reset');

		if ($row === null || !$this->users->isActive($row['userId']))
			{
			return ResetOutcome::deadLink();
			}

		$userId  = $row['userId'];
		$profile = $this->users->profile($userId);

		if ($profile === null)
			{
			return ResetOutcome::deadLink();
			}

		$errors = $this->policy->validate($new, [
			'login'   => $profile['loginName'],
			'contact' => (string) $profile['contactEmail'],
			'name'    => $profile['displayName'],
			'host'    => $this->siteHost,
		]);

		if ($new !== $confirm)
			{
			$errors[] = 'The two new passwords do not match.';
			}

		if ($errors !== [])
			{
			return ResetOutcome::rejected($errors);
			}

		// Used up before anything changes: of two requests with the same
		// link, only the one whose delete matched goes on.
		if (!$this->tokens->consume($row['id']))
			{
			return ResetOutcome::deadLink();
			}

		$hash = PasswordHasher::hash($new);

		$dropped = $this->transaction->run(function () use ($userId, $hash, $profile): ?string
			{
			$this->users->setPassword($userId, $hash);
			$this->tokens->deleteForUser($userId, 'reset');
			$ended = $this->sessions->endAllForUser($userId);
			$this->throttle->clear($profile['loginName']);
			$this->log->recordAs($userId, 'password.reset', 'user', $userId, null, ['logins_ended' => $ended]);

			// Finding 13: a change asked for with the old password ends here.
			return $this->users->endPendingContact($userId, $this->tokens, function (string $dropped) use ($userId): void
				{
				$this->log->recordAs($userId, 'contact.change_canceled', 'user', $userId, null, ['dropped' => $dropped, 'by' => 'password.reset']);
				});
			});

		$this->sendNotice($userId, $profile, $dropped);

		return ResetOutcome::completed();
		}

	/** For the form's hint text. */
	public function passwordMinimum(): int
		{
		return PasswordPolicy::MINIMUM_LENGTH;
		}

	// ============================================================ helpers

	/**
	 * "Your password was reset", to a confirmed address only (plan section
	 * 8), listing every passkey (H6b A): a passkey someone else added is the
	 * one thing a password reset does not remove. Queued, not sent now:
	 * nobody is waiting on it. $canceledContact: a waiting contact-address
	 * change the reset dropped (finding 13), named partly hidden.
	 *
	 * @param array{loginName:string, displayName:string, contactEmail:?string, contactVerified:bool, passwordChangedUnix:?int, timezone:string} $profile
	 */
	private function sendNotice(int $userId, array $profile, ?string $canceledContact = null): void
		{
		if ($profile['contactEmail'] === null || !$profile['contactVerified'])
			{
			return;
			}

		try
			{
			$zone = new \DateTimeZone($profile['timezone']);
			}
		catch (\Exception)
			{
			$zone = new \DateTimeZone('UTC');
			}

		$passkeys = [];

		foreach ($this->passkeys->listFor($userId) as $p)
			{
			$passkeys[] = [
				'label' => $p['label'],
				'added' => (new \DateTimeImmutable('@' . $p['createdUnix']))->setTimezone($zone)->format(self::DATE_FORMAT),
			];
			}

		try
			{
			$this->mailer->queue('notice.password_reset', $profile['contactEmail'], 'mail/notice-password-reset', [
				'displayName' => $profile['displayName'],
				'loginName'   => $profile['loginName'],
				'passkeys'    => $passkeys,
				// Finding 13: the waiting contact change the reset canceled, partly hidden.
				'canceledContact' => $canceledContact === null ? null : self::maskAddress($canceledContact),
			], $profile['displayName']);
			}
		catch (\InvalidArgumentException $e)
			{
			// The reset itself has happened; a notice that cannot be built
			// must not undo it or show the user an error.
			$this->logger->log('error', 'Password reset notice not queued: contact address refused by the mailer.', [
				'user_id' => $userId,
				'reason'  => $e->getMessage(),
			]);
			}
		}

	private static function couldNotSend(): string
		{
		return 'The reset link could not be sent. Try again later, or ask the site\'s administrator.';
		}

	/**
	 * "jane@example.com" -> "j•••@example.com". The domain is kept: it is
	 * what tells the user which mailbox to check.
	 */
	public static function maskAddress(string $address): string
		{
		$at = strrpos($address, '@');

		if ($at === false || $at === 0)
			{
			return '•••';
			}

		return mb_substr(substr($address, 0, $at), 0, 1, 'UTF-8') . '•••' . substr($address, $at);
		}

	/** 60 -> "1 hour", 90 -> "90 minutes", 120 -> "2 hours", 1 -> "1 minute". */
	public static function duration(int $minutes): string
		{
		if ($minutes >= 60 && $minutes % 60 === 0)
			{
			$hours = intdiv($minutes, 60);
			return $hours . ($hours === 1 ? ' hour' : ' hours');
			}

		return $minutes . ($minutes === 1 ? ' minute' : ' minutes');
		}
	}
