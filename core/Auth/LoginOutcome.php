<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

use Bfm\Core\Http\Response;

/**
 * The result of a login attempt, as the login page sees it.
 *
 * On failure: a message to show. On success: a way to put the login cookie
 * on the redirect, via applyCookies(). The new session's token is kept
 * private here and goes straight into the Set-Cookie; the page never reads
 * it (Deps rule: the token stays in machinery).
 *
 * C8 (Q17 A): a successful login also carries the browser cookie's value
 * (NewBrowserCheck), set by applyCookies() for two years.
 */
final class LoginOutcome
	{
	private function __construct(
		public readonly bool $ok,
		public readonly ?string $message,
		private readonly ?NewSession $session,
		private readonly ?string $browser = null,
	)
		{
		}

	/** The same success, with the browser cookie to set (C8 Q17 A). */
	public function withBrowser(?string $value): self
		{
		if (!$this->ok || $value === null)
			{
			return $this;
			}

		return new self($this->ok, $this->message, $this->session, $value);
		}

	public static function failed(string $message): self
		{
		return new self(false, $message, null);
		}

	/**
	 * Made by LoginService after the password has been checked, and by
	 * PasskeyService after the passkey's signature has been checked.
	 */
	public static function succeeded(NewSession $session): self
		{
		return new self(true, null, $session);
		}

	/**
	 * Sets the session cookie and clears the logged-out form cookie: the
	 * new session has its own form secret from here on.
	 *
	 * $secure is Request::isSecure() (app.url's scheme).
	 */
	public function applyCookies(Response $response, bool $secure): Response
		{
		if (!$this->ok || $this->session === null)
			{
			throw new \LogicException('No login to apply: the attempt failed.');
			}

		$response = $response
			->withCookie(
				AuthCookies::sessionName($secure),
				$this->session->token,
				AuthCookies::options($secure, $this->session->record->cookieExpires ?? 0),
			)
			->withoutCookie(AuthCookies::guestName($secure), AuthCookies::removal($secure));

		if ($this->browser !== null)
			{
			$response = $response->withCookie(
				KnownBrowsers::cookieName($secure),
				$this->browser,
				AuthCookies::options($secure, time() + KnownBrowsers::COOKIE_DAYS * 86400),
			);
			}

		return $response;
		}
	}
