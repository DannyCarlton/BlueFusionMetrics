<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

use Bfm\Core\Auth\Passkey\PasskeyStore;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Http\Request;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Mail\Message;

/**
 * The contact address (B2 step 8, plan section 7), reached through
 * Deps::contact().
 *
 * From B2 the contact address decides where password-reset links go, so
 * changing it is guarded like the password itself.
 *
 * Logged in (the Contact address page):
 *
 *   change()   new address + current password (Q-P2 A: the lockout is the
 *              login's). With no confirmed address yet, the new one
 *              replaces it at once, unconfirmed, and a confirmation link is
 *              sent (nothing to protect yet). With a confirmed one, the new
 *              address waits in pending_contact_email and the link goes
 *              there; the confirmed address keeps receiving everything.
 *   remove()   current password. A confirmed address removed is treated
 *              like a change: it gets the notice with Undo.
 *   resend()   the confirmation link again, to the pending address, else to
 *              an unconfirmed address in use (the "Send confirmation link"
 *              button for addresses stored before B2). C8: 3 an hour per
 *              person (ResendMarks); the 4th is refused with how long to
 *              wait.
 *   cancel()   drops the pending address.
 *
 * Public, the link is the proof (no login needed):
 *
 *   checkConfirm() / confirm()   GET shows a button, POST confirms (mail
 *                                scanners open links; a GET never acts).
 *                                The old confirmed address then gets
 *                                "changed to n•••@... Not you? Undo".
 *   checkUndo() / undo()         puts the old address back, confirmed;
 *                                drops any pending change; ends EVERY login;
 *                                sets the new password typed on the undo
 *                                page (whoever made the change knew the
 *                                password, I4 step 4); clears the lockout.
 *                                Passkeys are kept (Q-S3 C): the page
 *                                after Undo and a notice to the restored
 *                                address list them, with the warning that
 *                                one someone else added still logs in.
 *
 * Safe on Deps: the logged-in methods act only on the logged-in user's own
 * row in this account; the link methods act only on the user a live link
 * belongs to, found by the link's hash in this account. Nothing returned is
 * a credential, and no link secret leaves it except inside mail.
 *
 * B3 step 7 (the Q19 rule): every change is logged, in the same
 * transaction as the change. Mail is sent after the transaction, so a
 * rolled-back change never leaves a mail behind. The link methods log as
 * the link's owner (recordAs), since nobody is logged in.
 *   contact.change_requested  a new address waits for its link
 *   contact.changed           a new address used at once (nothing confirmed)
 *   contact.change_canceled  a waiting address dropped
 *   contact.removed           the address removed
 *   contact.confirmed         a link confirmed an address
 *   contact.undone            the old address restored by Undo, with a new
 *                             password and every login ended
 */
final class ContactService
	{
	/** Passkey dates after Undo, in the user's time zone. */
	private const DATE_FORMAT = 'M j, Y';

	public function __construct(
		private readonly CredentialStore $users,
		private readonly EmailTokens $tokens,
		private readonly ContactMail $mail,
		private readonly SessionStore $sessions,
		private readonly LoginThrottle $throttle,
		private readonly SessionContext $context,
		private readonly PasswordPolicy $policy,
		private readonly string $siteHost,
		private readonly PasskeyStore $passkeys,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
		// C8 (the regardless list): "Resend the confirmation link", 3 an
		// hour per person. Without it (a self-test building B2 alone) there
		// is no limit, as before.
		private readonly ?ResendMarks $resends = null,
	)
		{
		}

	// ============================================================ the page

	/**
	 * @return array{email:?string, verified:bool, pending:?string, mailOn:bool}
	 */
	public function state(): array
		{
		return $this->stateOf($this->me()->id) + ['mailOn' => $this->mail->isSetUp()];
		}

	/**
	 * The fixed message for ?done=<code>, or null for a code this page does
	 * not know. 'sent' names the address waiting for confirmation, partly
	 * hidden, read from the database (never from the address bar). With
	 * nothing waiting any more (confirmed or canceled since), 'sent' shows
	 * nothing: the address bar still says done=sent after a reload, and "a
	 * link has been sent" would then be stale.
	 */
	public function notice(?string $code): ?string
		{
		switch ($code)
			{
			case 'sent':
				$waiting = $this->waitingAddress();
				return $waiting === null
					? null
					: 'A confirmation link has been sent to ' . PasswordResetService::maskAddress($waiting)
						. '. It works for ' . $this->mail->confirmFor() . '.';
			case 'retrying':
				return 'We couldn\'t send the confirmation link just now. We\'ll keep trying for 30 minutes.';
			case 'failed':
				return 'The confirmation link could not be sent. Try again later, or ask the site\'s administrator.';
			case 'saved':
				return 'Contact address saved. Confirming it by email is not set up on this site; ask the site\'s administrator to confirm it.';
			case 'cleared':
				return 'Contact address removed.';
			case 'canceled':
				return 'The change has been canceled. Your contact address stays as it was.';
			case 'unchanged':
				return 'That is already your contact address.';
			default:
				return null;
			}
		}

	/** The address a confirmation link is out for: the pending one, else an unconfirmed one in use. */
	public function waitingAddress(): ?string
		{
		$s = $this->stateOf($this->me()->id);

		if ($s['pending'] !== null)
			{
			return $s['pending'];
			}

		return ($s['email'] !== null && !$s['verified']) ? $s['email'] : null;
		}

	public function change(string $typed, string $password, Request $request): ContactOutcome
		{
		try
			{
			return $this->changeHeld($typed, $password, $request);
			}
		finally
			{
			$this->throttle->releaseAll();
			}
		}

	/**
	 * The body of change(), which lets the login name's hold go on every way out
	 * (LoginThrottle::checkAndHold, E2 security review 6c, R-A1).
	 */
	private function changeHeld(string $typed, string $password, Request $request): ContactOutcome
		{
		$me = $this->me();

		$locked = $this->throttle->checkAndHold($me->loginName);
		if ($locked > 0)
			{
			return ContactOutcome::refused(LoginService::lockedMessage($locked));
			}

		$address = trim($typed);

		if ($address === '')
			{
			return ContactOutcome::refused('Enter the new address. To stop using one, use "Remove the contact address".');
			}

		$problem = self::addressProblem($address);
		if ($problem !== null)
			{
			return ContactOutcome::refused($problem);
			}

		$problem = $this->checkPassword($me, $password, $request);
		if ($problem !== null)
			{
			return ContactOutcome::refused($problem);
			}

		$s = $this->stateOf($me->id);

		// Typed the pending address again: send its link again.
		if ($s['pending'] !== null && $address === $s['pending'])
			{
			return ContactOutcome::done($this->sendTo($me, $address));
			}

		// Typed the confirmed address while a change waits: that is going back.
		if ($s['pending'] !== null && $s['verified'] && $address === $s['email'])
			{
			$this->transaction->run(function () use ($me, $s): void
				{
				$this->dropPending($me->id);
				$this->log->record('contact.change_canceled', 'user', $me->id, null, ['dropped' => $s['pending']]);
				});

			return ContactOutcome::done('canceled');
			}

		if ($address === $s['email'])
			{
			if ($s['verified'] || !$this->mail->isSetUp())
				{
				return ContactOutcome::done('unchanged');
				}

			return ContactOutcome::done($this->sendTo($me, $address));
			}

		if ($s['email'] !== null && $s['verified'])
			{
			// A confirmed address is what reset links go to; it is replaced
			// only by a confirmed one, which needs mail.
			if (!$this->mail->isSetUp())
				{
				return ContactOutcome::refused(
					'Changing a confirmed contact address needs email, which is not set up on this site. Ask the site\'s administrator.'
				);
				}

			$this->transaction->run(function () use ($me, $address, $s): void
				{
				$this->users->setPendingContact($me->id, $address);
				$this->log->record('contact.change_requested', 'user', $me->id, null, ['from' => $s['email'], 'to' => $address]);
				});

			return ContactOutcome::done($this->sendTo($me, $address));
			}

		// Nothing confirmed to protect: the new address is used at once,
		// unconfirmed. Reset links need a confirmed address, so it opens
		// nothing until its link is clicked.
		$this->transaction->run(function () use ($me, $address, $s): void
			{
			$this->users->replaceContact($me->id, $address, false);
			$this->tokens->deleteForUser($me->id, 'contact_confirm');
			$this->log->record('contact.changed', 'user', $me->id, null, ['from' => $s['email'], 'to' => $address, 'confirmed' => false]);
			});

		if (!$this->mail->isSetUp())
			{
			return ContactOutcome::done('saved');
			}

		return ContactOutcome::done($this->sendTo($me, $address));
		}

	public function remove(string $password, Request $request): ContactOutcome
		{
		try
			{
			return $this->removeHeld($password, $request);
			}
		finally
			{
			$this->throttle->releaseAll();
			}
		}

	/**
	 * The body of remove(), which lets the login name's hold go on every way out
	 * (LoginThrottle::checkAndHold, E2 security review 6c, R-A1).
	 */
	private function removeHeld(string $password, Request $request): ContactOutcome
		{
		$me = $this->me();

		$locked = $this->throttle->checkAndHold($me->loginName);
		if ($locked > 0)
			{
			return ContactOutcome::refused(LoginService::lockedMessage($locked));
			}

		$problem = $this->checkPassword($me, $password, $request);
		if ($problem !== null)
			{
			return ContactOutcome::refused($problem);
			}

		$s = $this->stateOf($me->id);

		$this->transaction->run(function () use ($me, $s): void
			{
			$this->users->replaceContact($me->id, null, false);
			$this->tokens->deleteForUser($me->id, 'contact_confirm');

			if ($s['email'] !== null && $s['verified'])
				{
				// Reset links already sent there are canceled with it.
				$this->tokens->deleteForUser($me->id, 'reset');
				}

			$this->log->record('contact.removed', 'user', $me->id, null, ['was' => $s['email'], 'was_confirmed' => $s['verified']]);
			});

		if ($s['email'] !== null && $s['verified'])
			{
			// The old address is told, with Undo.
			$this->mail->queueChangedNotice($me->id, $s['email'], null, $me->displayName, $me->loginName);
			}

		return ContactOutcome::done('cleared');
		}

	public function resend(): ContactOutcome
		{
		$me = $this->me();

		if (!$this->mail->isSetUp())
			{
			return ContactOutcome::refused(self::notSetUpMessage());
			}

		$waiting = $this->waitingAddress();

		if ($waiting === null)
			{
			return ContactOutcome::refused('No address is waiting for confirmation.');
			}

		if ($this->resends !== null)
			{
			$limit = ResendMarks::CONTACT_CONFIRM_PER_HOUR;

			if ($this->resends->lastHour($me->id, 'contact_confirm') >= $limit)
				{
				$wait = $this->resends->minutesUntilFree($me->id, 'contact_confirm');

				return ContactOutcome::refused("A confirmation link can be sent again {$limit} times an hour, and that many have gone. Try again in {$wait} " . ($wait === 1 ? 'minute' : 'minutes') . ', or check your spam folder for the last one.'); // word: the mail program's spam folder
				}

			$this->resends->record($me->id, 'contact_confirm');
			}

		return ContactOutcome::done($this->sendTo($me, $waiting));
		}

	public function cancel(): ContactOutcome
		{
		$me = $this->me();
		$s  = $this->stateOf($me->id);

		$this->transaction->run(function () use ($me, $s): void
			{
			$this->dropPending($me->id);

			// Nothing waiting: nothing changed, nothing to record.
			if ($s['pending'] !== null)
				{
				$this->log->record('contact.change_canceled', 'user', $me->id, null, ['dropped' => $s['pending']]);
				}
			});

		return ContactOutcome::done('canceled');
		}

	public static function notSetUpMessage(): string
		{
		return 'Confirming an address by email is not set up on this site. Ask the site\'s administrator.';
		}

	// ============================================================== confirm

	/**
	 * Whether a confirmation link is live, and what it confirms. Never uses
	 * it up. Null: unknown, expired, used, the user is gone or disabled, or
	 * the address it confirms is no longer the one waiting.
	 *
	 * @return array{address:string, loginName:string}|null
	 */
	public function checkConfirm(string $token): ?array
		{
		$row = $this->liveConfirm($token);

		if ($row === null)
			{
			return null;
			}

		$profile = $this->users->profile($row['userId']);

		return $profile === null ? null : ['address' => (string) $row['address'], 'loginName' => $profile['loginName']];
		}

	public function confirm(string $token): ContactOutcome
		{
		$row = $this->liveConfirm($token);

		if ($row === null)
			{
			return ContactOutcome::deadLink(self::deadConfirmMessage());
			}

		$userId  = $row['userId'];
		$address = (string) $row['address'];
		$before  = $this->stateOf($userId);
		$profile = $this->users->profile($userId);

		// Used up before anything changes: of two requests with the same
		// link, only the one whose delete matched goes on.
		if ($profile === null || !$this->tokens->consume($row['id']))
			{
			return ContactOutcome::deadLink(self::deadConfirmMessage());
			}

		$old      = $before['email'];
		$replaced = $before['pending'] !== null && $before['verified'] && $old !== null && $old !== $address;

		$this->transaction->run(function () use ($userId, $address, $old, $replaced): void
			{
			$this->users->replaceContact($userId, $address, true);
			$this->tokens->deleteForUser($userId, 'contact_confirm');

			if ($replaced)
				{
				// Reset links sent to the old address are canceled: from now
				// on reset mail goes to the new one.
				$this->tokens->deleteForUser($userId, 'reset');
				}

			$this->log->recordAs($userId, 'contact.confirmed', 'user', $userId, null, ['address' => $address, 'replaced' => $replaced ? $old : null]);
			});

		if ($replaced)
			{
			// The old one is told, with Undo (I4 step 3).
			$this->mail->queueChangedNotice($userId, (string) $old, $address, $profile['displayName'], $profile['loginName']);
			}

		return ContactOutcome::done('confirmed');
		}

	public static function deadConfirmMessage(): string
		{
		return 'This confirmation link has expired, has already been used, or is for an address that is no longer waiting. Ask for a new one from the Contact address page of your account.';
		}

	// ================================================================= undo

	/**
	 * Whether an undo link is live, and which address it puts back. Never
	 * uses it up.
	 *
	 * @return array{address:string, loginName:string}|null
	 */
	public function checkUndo(string $token): ?array
		{
		$row = $this->tokens->find($token, 'contact_undo');

		if ($row === null || $row['address'] === null || !$this->users->isActive($row['userId']))
			{
			return null;
			}

		$profile = $this->users->profile($row['userId']);

		return $profile === null ? null : ['address' => $row['address'], 'loginName' => $profile['loginName']];
		}

	public function undo(string $token, string $new, string $confirm): ContactOutcome
		{
		$row = $this->tokens->find($token, 'contact_undo');

		if ($row === null || $row['address'] === null || !$this->users->isActive($row['userId']))
			{
			return ContactOutcome::deadLink(self::deadUndoMessage());
			}

		$userId  = $row['userId'];
		$address = $row['address'];
		$profile = $this->users->profile($userId);

		if ($profile === null)
			{
			return ContactOutcome::deadLink(self::deadUndoMessage());
			}

		$errors = $this->policy->validate($new, [
			'login'   => $profile['loginName'],
			'contact' => $address,
			'name'    => $profile['displayName'],
			'host'    => $this->siteHost,
		]);

		if ($new !== $confirm)
			{
			$errors[] = 'The two new passwords do not match.';
			}

		if ($errors !== [])
			{
			return ContactOutcome::rejected($errors);
			}

		if (!$this->tokens->consume($row['id']))
			{
			return ContactOutcome::deadLink(self::deadUndoMessage());
			}

		$hash = PasswordHasher::hash($new);

		$this->transaction->run(function () use ($userId, $address, $row, $hash, $profile): void
			{
			$this->users->replaceContact($userId, $address, true);
			$this->tokens->deleteForUser($userId, 'contact_confirm');
			$this->tokens->deleteForUser($userId, 'reset');
			$this->tokens->deleteNewerThan($userId, 'contact_undo', $row['id']);

			$this->users->setPassword($userId, $hash);
			$ended = $this->sessions->endAllForUser($userId);
			$this->throttle->clear($profile['loginName']);

			$this->log->recordAs($userId, 'contact.undone', 'user', $userId, null, ['restored' => $address, 'logins_ended' => $ended]);
			});

		// Q-S3 C: passkeys stay, and the owner is shown them, because
		// whoever made the change could have added one.
		$passkeys = $this->passkeyList($userId, $profile['timezone']);
		$this->mail->queueUndoneNotice($userId, $address, $profile['displayName'], $profile['loginName'], $passkeys);

		return ContactOutcome::done('undone', $passkeys);
		}

	public static function deadUndoMessage(): string
		{
		return 'This undo link has expired or has already been used. If your account has been taken over, ask the site\'s administrator.';
		}

	/** For the undo form's hint text. */
	public function passwordMinimum(): int
		{
		return PasswordPolicy::MINIMUM_LENGTH;
		}

	// ============================================================== helpers

	/**
	 * @return list<array{label:string, added:string}>
	 */
	private function passkeyList(int $userId, string $timezone): array
		{
		try
			{
			$zone = new \DateTimeZone($timezone);
			}
		catch (\Exception)
			{
			$zone = new \DateTimeZone('UTC');
			}

		$out = [];

		foreach ($this->passkeys->listFor($userId) as $p)
			{
			$out[] = [
				'label' => $p['label'],
				'added' => (new \DateTimeImmutable('@' . $p['createdUnix']))->setTimezone($zone)->format(self::DATE_FORMAT),
			];
			}

		return $out;
		}

	/**
	 * Why an address cannot be a contact address, or null. The account
	 * page's old rule (FILTER_VALIDATE_EMAIL, 190 characters) plus the
	 * mailer's header rules, so an address that is stored can always be
	 * mailed.
	 */
	public static function addressProblem(string $address): ?string
		{
		if (\strlen($address) > Message::MAX_ADDRESS)
			{
			return 'That address is too long (190 characters at most).';
			}

		try
			{
			Message::checkAddress('contact address', $address);
			}
		catch (\InvalidArgumentException)
			{
			return 'That is not a valid email address.';
			}

		return null;
		}

	/**
	 * The current-password check, sharing the login lockout (Q-P2 A): a
	 * wrong password is recorded as a failure for the login name.
	 */
	private function checkPassword(CurrentUser $me, string $password, Request $request): ?string
		{
		if ($password === '')
			{
			return 'Enter your current password.';
			}

		$hash = $this->users->hashFor($me->id);

		if ($hash === null)
			{
			// A passkey-only login (Q-P1, settled in C8). Not a guess, so
			// not recorded.
			return 'Changing the contact address needs your password, and this login has none. Ask the site\'s administrator.';
			}

		if (mb_strlen($password, 'UTF-8') > PasswordPolicy::MAXIMUM_LENGTH || !PasswordHasher::verify($password, $hash))
			{
			$this->throttle->recordFailure($me->loginName, $request->clientIp());
			$locked = $this->throttle->lockedForSeconds($me->loginName);

			return $locked > 0 ? LoginService::lockedMessage($locked) : 'Your current password is wrong.';
			}

		$this->throttle->clear($me->loginName);

		return null;
		}

	private function sendTo(CurrentUser $me, string $address): string
		{
		return $this->mail->sendConfirmation($me->id, $address, $me->displayName, $me->loginName);
		}

	private function dropPending(int $userId): void
		{
		$this->users->setPendingContact($userId, null);

		// A dropped address's link must not confirm it later. Links are kept
		// per user, not per address, so every confirmation link goes.
		$this->tokens->deleteForUser($userId, 'contact_confirm');
		}

	/**
	 * A live confirmation link that still matches what is waiting: the
	 * pending address, or (no pending) the unconfirmed address in use.
	 *
	 * @return array{id:int, userId:int, address:?string, expiresUnix:int}|null
	 */
	private function liveConfirm(string $token): ?array
		{
		$row = $this->tokens->find($token, 'contact_confirm');

		if ($row === null || $row['address'] === null || !$this->users->isActive($row['userId']))
			{
			return null;
			}

		$s = $this->stateOf($row['userId']);

		$matches = $s['pending'] !== null
			? $s['pending'] === $row['address']
			: ($s['email'] === $row['address'] && !$s['verified']);

		return $matches ? $row : null;
		}

	/**
	 * @return array{email:?string, verified:bool, pending:?string}
	 */
	private function stateOf(int $userId): array
		{
		return $this->users->contactState($userId) ?? ['email' => null, 'verified' => false, 'pending' => null];
		}

	private function me(): CurrentUser
		{
		$user = $this->context->user();

		if ($user === null)
			{
			throw new \LogicException('The contact page needs a logged-in user: is the route inside RequireLogin?');
			}

		return $user;
		}
	}
