<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

use Bfm\Core\Error\Logger;
use Bfm\Core\Http\Request;

/**
 * The new-browser warning at login (C8 Q17 A, plan section 8), in one
 * place for every way of logging in: a password (LoginService), a passkey
 * (PasskeyService), and joining by an invitation (InvitationService).
 *
 * atLogin() reads the browser cookie (KnownBrowsers::cookieName()), makes a
 * new value when there is none or it is not one of ours, records the login
 * (KnownBrowsers::seenAtLogin()), and when the warning is due hands it to
 * SecurityNotices::newBrowser(): a line in the person's Notifications list
 * and, by their choice (Right away to start), a mail.
 *
 * It returns the cookie value; LoginOutcome::withBrowser() puts it on the
 * response, every login, so the cookie's two years start again each time.
 *
 * Never stops a login: a database fault here is logged and the login goes
 * on (the warning is a courtesy; the login was already checked).
 *
 * Machinery: never on Deps.
 */
final class NewBrowserCheck
	{
	public function __construct(
		private readonly KnownBrowsers $browsers,
		private readonly SecurityNotices $notices,
		private readonly Logger $logger,
	)
		{
		}

	/**
	 * @param string $method 'password' or 'passkey', for the notice
	 * @return string the browser cookie's value to set
	 */
	public function atLogin(int $userId, Request $request, string $method): string
		{
		$value = $request->cookie(KnownBrowsers::cookieName($request->isSecure()));
		$value = KnownBrowsers::isValidValue($value) ? (string) $value : KnownBrowsers::newValue();

		try
			{
			if ($this->browsers->seenAtLogin($userId, $value))
				{
				$this->notices->newBrowser($userId, $method, $request->clientIp(), $request->header('User-Agent'));
				}
			}
		catch (\PDOException $e)
			{
			$this->logger->logThrowable('error', $e, 'New-browser check for user ' . $userId . ' could not be recorded; the login went on.');
			}

		return $value;
		}
	}
