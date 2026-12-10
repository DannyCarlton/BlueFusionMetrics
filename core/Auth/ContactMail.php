<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

use Bfm\Core\Error\Logger;
use Bfm\Core\Mail\Mailer;
use Bfm\Core\Mail\SendResult;

/**
 * The two contact-address mails (B2 step 8, plan sections 7 and 8), each
 * with the emailed link it carries:
 *
 *   sendConfirmation()    "Confirm this address", to the NEW address, with a
 *                         contact_confirm link (contact_confirm_hours).
 *                         Sent in this request: the user is waiting (P-1 B*).
 *                         Asking again cancels the earlier link.
 *   queueChangedNotice()  "Your contact address was changed (or removed).
 *                         Not you? Undo", to the OLD confirmed address, with
 *                         a contact_undo link (contact_undo_days) that holds
 *                         the old address. Queued: nobody is waiting on it.
 *   queueAdminChangedNotice()  C8 (decision 13 A): an administrator changed
 *                         or removed the address at once. To the OLD
 *                         confirmed address, with NO Undo link: the old
 *                         mailbox is often lost or not theirs, and Undo
 *                         would let its holder reverse the change and set
 *                         the password (bin/set-contact.php's reasoning).
 *                         Queued.
 *   queueUndoneNotice()   after Undo, to the restored address: the change
 *                         was undone, and the passkeys still on the login,
 *                         with the warning that one someone else added
 *                         still logs in (Q-S3 C). No link inside. Queued.
 *
 * Shared by ContactService (the account and link pages) and
 * bin/set-contact.php (--send-confirmation).
 *
 * Machinery: never placed on Deps. It takes a user id, so a page holding it
 * could mail links for anyone in the account.
 */
final class ContactMail
	{
	public const SENT     = 'sent';
	public const RETRYING = 'retrying';
	public const FAILED   = 'failed';

	public function __construct(
		private readonly EmailTokens $tokens,
		private readonly Mailer $mailer,
		private readonly AuthConfig $auth,
		private readonly Logger $logger,
	)
		{
		}

	public function isSetUp(): bool
		{
		return $this->mailer->isSetUp();
		}

	/** How long a confirmation link works, in words ("24 hours"). */
	public function confirmFor(): string
		{
		return PasswordResetService::duration($this->auth->contactConfirmHours * 60);
		}

	/** How long an undo link works, in words ("7 days"). */
	public function undoFor(): string
		{
		$days = $this->auth->contactUndoDays;
		return $days . ($days === 1 ? ' day' : ' days');
		}

	/**
	 * Makes a new confirmation link for $address (earlier ones for this user
	 * deleted) and sends it now.
	 *
	 * @return string self::SENT, self::RETRYING or self::FAILED
	 */
	public function sendConfirmation(int $userId, string $address, string $displayName, string $loginName): string
		{
		$this->tokens->deleteForUser($userId, 'contact_confirm');

		if (!$this->mailer->isSetUp())
			{
			return self::FAILED;
			}

		$token = $this->tokens->issue($userId, 'contact_confirm', $address, $this->auth->contactConfirmHours * 3600);

		try
			{
			$result = $this->mailer->sendNow('contact_confirm', $address, 'mail/contact-confirm', [
				'displayName' => $displayName,
				'loginName'   => $loginName,
				'address'     => $address,
				'token'       => $token,
				'validFor'    => $this->confirmFor(),
			], $displayName);
			}
		catch (\InvalidArgumentException $e)
			{
			// Checked with Message's rules before it was stored, so this is
			// a stored value from before that check. Nothing was queued; the
			// link is useless, so remove it.
			$this->tokens->deleteForUser($userId, 'contact_confirm');
			$this->logger->log('error', 'Contact confirmation not sent: address refused by the mailer.', [
				'user_id' => $userId,
				'reason'  => $e->getMessage(),
			]);

			return self::FAILED;
			}

		return match ($result->state)
			{
			SendResult::SENT     => self::SENT,
			SendResult::RETRYING => self::RETRYING,
			default              => self::FAILED,
			};
		}

	/**
	 * C8 decision 13 A: "changed to n•••@example.com" ($newAddress set) or
	 * "removed" (null), by an administrator, with no Undo link. Queued;
	 * nothing when mail is not set up.
	 */
	public function queueAdminChangedNotice(int $userId, string $oldAddress, ?string $newAddress, string $displayName, string $loginName): void
		{
		if (!$this->mailer->isSetUp())
			{
			return;
			}

		try
			{
			$this->mailer->queue('contact_changed_admin', $oldAddress, 'mail/contact-changed-admin', [
				'displayName' => $displayName,
				'loginName'   => $loginName,
				'newAddress'  => $newAddress === null ? null : PasswordResetService::maskAddress($newAddress),
			], $displayName);
			}
		catch (\InvalidArgumentException $e)
			{
			// The change stands; a notice that cannot be built must not undo it.
			$this->logger->log('error', 'Contact-change notice (administrator) not queued: old address refused by the mailer.', [
				'user_id' => $userId,
				'reason'  => $e->getMessage(),
			]);
			}
		}

	/**
	 * After Undo (Q-S3 C). $passkeys as ContactService builds them:
	 * [label, added] with the date in the user's time zone.
	 *
	 * @param list<array{label:string, added:string}> $passkeys
	 */
	public function queueUndoneNotice(int $userId, string $address, string $displayName, string $loginName, array $passkeys): void
		{
		if (!$this->mailer->isSetUp())
			{
			return;
			}

		try
			{
			$this->mailer->queue('notice.contact_undone', $address, 'mail/notice-contact-undone', [
				'displayName' => $displayName,
				'loginName'   => $loginName,
				'passkeys'    => $passkeys,
			], $displayName);
			}
		catch (\InvalidArgumentException $e)
			{
			// The undo stands; the page after it shows the same list.
			$this->logger->log('error', 'Undo notice not queued: address refused by the mailer.', [
				'user_id' => $userId,
				'reason'  => $e->getMessage(),
			]);
			}
		}

	/**
	 * "Changed to n•••@example.com" ($newAddress set) or "removed" (null),
	 * with an Undo link that restores $oldAddress. Queued; nothing when mail
	 * is not set up.
	 */
	public function queueChangedNotice(int $userId, string $oldAddress, ?string $newAddress, string $displayName, string $loginName): void
		{
		if (!$this->mailer->isSetUp())
			{
			return;
			}

		$token = $this->tokens->issue($userId, 'contact_undo', $oldAddress, $this->auth->contactUndoDays * 86400);

		try
			{
			$this->mailer->queue('contact_changed', $oldAddress, 'mail/contact-changed', [
				'displayName' => $displayName,
				'loginName'   => $loginName,
				'newAddress'  => $newAddress === null ? null : PasswordResetService::maskAddress($newAddress),
				'token'       => $token,
				'validFor'    => $this->undoFor(),
			], $displayName);
			}
		catch (\InvalidArgumentException $e)
			{
			// The change itself stands; a notice that cannot be built must
			// not undo it. Its link would reach nobody, so remove it.
			$row = $this->tokens->find($token, 'contact_undo');
			if ($row !== null)
				{
				$this->tokens->consume($row['id']);
				}
			$this->logger->log('error', 'Contact-change notice not queued: old address refused by the mailer.', [
				'user_id' => $userId,
				'reason'  => $e->getMessage(),
			]);
			}
		}
	}
