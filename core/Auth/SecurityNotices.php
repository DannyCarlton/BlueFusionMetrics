<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

use Bfm\Core\Error\Logger;
use Bfm\Core\Mail\Mailer;
use Bfm\Core\Notify\NotificationStore;
use Bfm\Core\Notify\NotifyKinds;
use Bfm\Core\Notify\NotifyMail;
use Bfm\Core\Notify\StopLinks;

/**
 * Security notices that are not tied to an emailed link.
 *
 * Always sent (B2 step 9, J2 A; no choice on "Email me about"):
 *
 *   passwordChanged()     "Your password was changed", after a change on the
 *                         account page. Not after a reset (that sends its
 *                         own notice, listing passkeys) and not after Undo
 *                         (its own notice too).
 *   passkeyAdded()        "A passkey was added", after one is stored.
 *   passwordSetByAdmin()  "Your password was changed", by an administrator
 *                         with bin/set-password.php (C6 Q15 A), or (C8) on
 *                         the People page, or by the person responsible
 *                         for them ($how: 'tool', 'page', 'parent').
 *
 * By the person's choice (C6 section 9, Q14 A: Right away to start, or
 * Don't email; never in a summary):
 *
 *   passkeyRemoved()      a passkey was removed from the login
 *   lockedOut()           a lockout started on the login name (one per
 *                         lockout, never per attempt: LoginThrottle calls
 *                         it only for the failure that set the lock)
 *   loginsEnded()         the person's logins were ended ("End all other
 *                         logins" today; an administrator's button in C8)
 *   newBrowser()          (C8 Q17 A) a login from a browser not seen for
 *                         90 days, when the person has used another before
 *
 *   Each of these is also a line in the person's Notifications list, so
 *   someone without mail still sees it; its mail carries "Stop these
 *   emails" and the two unsubscribe headers like every notification mail.
 *
 * Every mail goes only to a confirmed contact address. Queued, not sent
 * now: nobody is waiting on them. On a site without mail nothing is
 * queued (the in-app line is still written).
 *
 * Each says when (in the user's time zone), from what device and address
 * where known, and what to do if it was not them.
 *
 * A notice that cannot be built (a stored address the mailer refuses) is
 * logged and dropped: the change it reports has already happened and must
 * not be undone or reported to the user as an error.
 *
 * Machinery: never placed on Deps. It takes a user id, so a page holding
 * it could mail notices to anyone in the account. The C6 parts ($kinds,
 * $store, $stop, $siteUrl) are optional so B2's self-test can build the
 * B2 half alone; without them the three C6 notices do nothing.
 */
final class SecurityNotices
	{
	/** Times in notices, in the user's time zone, with the zone named. */
	private const DATE_FORMAT = 'M j, Y g:i A T';

	public function __construct(
		private readonly CredentialStore $users,
		private readonly Mailer $mailer,
		private readonly Logger $logger,
		private readonly ?NotifyKinds $kinds = null,
		private readonly ?NotificationStore $store = null,
		private readonly ?StopLinks $stop = null,
		private readonly string $siteUrl = '',
	)
		{
		}

	// ================================================== always sent (B2)

	public function passwordChanged(int $userId, ?string $ipAddress, ?string $userAgent): void
		{
		$this->send($userId, 'notice.password_changed', 'mail/notice-password-changed', [
			'device'  => UserAgentLabel::describe($userAgent),
			'address' => self::cleanIp($ipAddress),
		]);
		}

	/**
	 * $label is the passkey's stored name (already cleaned); $userAgent and
	 * $ipAddress are the browser that added it.
	 */
	public function passkeyAdded(int $userId, string $label, ?string $ipAddress, ?string $userAgent): void
		{
		$this->send($userId, 'notice.passkey_added', 'mail/notice-passkey-added', [
			'label'   => $label,
			'device'  => UserAgentLabel::describe($userAgent),
			'address' => self::cleanIp($ipAddress),
		]);
		}

	/**
	 * bin/set-password.php (Q15 A): says an administrator did it. C8: $how
	 * says where ('tool', 'page' or 'parent'); $mustChange whether they are
	 * asked to choose their own at their next login.
	 */
	public function passwordSetByAdmin(int $userId, int $loginsEnded, string $how = 'tool', bool $mustChange = false): void
		{
		$this->send($userId, 'notice.password_set', 'mail/notice-password-set', [
			'ended'      => $loginsEnded,
			'how'        => \in_array($how, ['tool', 'page', 'parent'], true) ? $how : 'tool',
			'mustChange' => $mustChange,
		]);
		}

	// ======================================== by the person's choice (C6)

	public function passkeyRemoved(int $userId, string $label, ?string $ipAddress, ?string $userAgent): void
		{
		$this->choice($userId, 'sec_passkey_removed', 'mail/notice-passkey-removed', [
			'label'   => $label,
			'device'  => UserAgentLabel::describe($userAgent),
			'address' => self::cleanIp($ipAddress),
		], ['label' => $label]);
		}

	/**
	 * A lockout just started on $loginName (already normalized). Nothing
	 * for a name no user has: an attacker trying names learns nothing, and
	 * nobody is mailed.
	 */
	public function lockedOut(string $loginName, ?string $ipAddress, int $minutes): void
		{
		$user = $this->users->findForLogin($loginName);

		if ($user === null)
			{
			return;
			}

		$this->choice((int) $user['id'], 'sec_locked_out', 'mail/notice-locked-out', [
			'address' => self::cleanIp($ipAddress),
			'minutes' => $minutes,
		], []);
		}

	/**
	 * $count logins of the person were ended. $byAdmin: by someone else
	 * (C8's button); otherwise by the person, from the device named.
	 */
	public function loginsEnded(int $userId, int $count, bool $byAdmin, ?string $ipAddress, ?string $userAgent): void
		{
		if ($count < 1)
			{
			return;
			}

		$this->choice($userId, 'sec_logins_ended', 'mail/notice-logins-ended', [
			'count'   => $count,
			'byAdmin' => $byAdmin,
			'device'  => UserAgentLabel::describe($userAgent),
			'address' => self::cleanIp($ipAddress),
		], ['count' => $count, 'by_admin' => $byAdmin]);
		}

	/**
	 * C8 (Q17 A): someone logged in as the person from a browser not seen
	 * for 90 days. $method: 'password' or 'passkey'.
	 */
	public function newBrowser(int $userId, string $method, ?string $ipAddress, ?string $userAgent): void
		{
		$device = UserAgentLabel::describe($userAgent);
		$method = $method === 'passkey' ? 'passkey' : 'password';

		$this->choice($userId, 'sec_new_browser', 'mail/notice-new-browser', [
			'device'  => $device,
			'address' => self::cleanIp($ipAddress),
			'method'  => $method,
		], ['device' => $device, 'method' => $method]);
		}

	// ============================================================ sending

	/**
	 * A C6 security notice: mailed when the person's choice for $kind is
	 * Right away and they have a confirmed address; always a line in
	 * their Notifications list.
	 *
	 * @param array<string,mixed> $data for the mail template
	 * @param array<string,string|int|bool> $lineDetails for the in-app line
	 */
	private function choice(int $userId, string $kind, string $template, array $data, array $lineDetails): void
		{
		if ($this->kinds === null || $this->store === null)
			{
			return;
			}

		$mailed = false;

		try
			{
			$wants = $this->kinds->delivery($kind, $this->store->prefs($userId)[$kind] ?? null) === NotifyKinds::NOW;

			if ($wants && $this->stop !== null)
				{
				$mailed = $this->send($userId, 'notify.security', $template, $data, $kind);
				}

			$this->store->addSecurityLine($userId, $kind, $mailed ? 'sent' : 'none', $lineDetails);
			}
		catch (\PDOException $e)
			{
			// The change it reports has happened; a notice must never undo it
			// or turn it into an error page.
			$this->logger->logThrowable('error', $e, 'Security notice ' . $kind . ' for user ' . $userId . ' could not be recorded.');
			}
		}

	/**
	 * Queues one notice to the person's confirmed address. With $stopKind
	 * the mail carries the stop link and the two unsubscribe headers.
	 *
	 * @param array<string,mixed> $data
	 * @return bool whether a mail was queued
	 */
	private function send(int $userId, string $kind, string $template, array $data, ?string $stopKind = null): bool
		{
		if (!$this->mailer->isSetUp())
			{
			return false;
			}

		$profile = $this->users->profile($userId);

		if ($profile === null || $profile['contactEmail'] === null || !$profile['contactVerified'])
			{
			return false;
			}

		$headers = [];

		if ($stopKind !== null && $this->stop !== null && $this->store !== null)
			{
			$stopUrl          = $this->stop->url($this->siteUrl, $this->store->accountId(), $userId, $stopKind, $profile['contactEmail']);
			$headers          = NotifyMail::headers($stopUrl);
			$data['stopUrl']  = $stopUrl;
			$data['stopWhat'] = $this->kinds?->name($stopKind) ?? '';
			$data['prefsUrl'] = rtrim($this->siteUrl, '/') . '/account/notifications';
			}

		try
			{
			return $this->mailer->queue($kind, $profile['contactEmail'], $template, $data + [
				'displayName' => $profile['displayName'],
				'loginName'   => $profile['loginName'],
				'when'        => self::now($profile['timezone']),
			], $profile['displayName'], $headers) !== null;
			}
		catch (\InvalidArgumentException $e)
			{
			$this->logger->log('error', 'Security notice not queued: contact address refused by the mailer.', [
				'user_id' => $userId,
				'kind'    => $kind,
				'reason'  => $e->getMessage(),
			]);

			return false;
			}
		}

	private static function now(string $timezone): string
		{
		try
			{
			$zone = new \DateTimeZone($timezone);
			}
		catch (\Exception)
			{
			$zone = new \DateTimeZone('UTC');
			}

		return (new \DateTimeImmutable('now'))->setTimezone($zone)->format(self::DATE_FORMAT);
		}

	/** Only a real IP address goes into mail; anything else reads "unknown". */
	private static function cleanIp(?string $ip): string
		{
		return ($ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false) ? $ip : 'unknown';
		}
	}
