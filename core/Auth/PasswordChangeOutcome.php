<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

use Bfm\Core\Http\Response;

/**
 * The result of a password change, as the password page sees it.
 *
 * On failure: the problems to show (there can be several: the policy may
 * find more than one). On success: a way to put the renewed login cookie on
 * the redirect, via applyCookies(). As with LoginOutcome, the new token is
 * private here and goes straight into the Set-Cookie; the page never reads it.
 */
final class PasswordChangeOutcome
	{
	/**
	 * @param list<string> $errors
	 */
	private function __construct(
		public readonly bool $ok,
		public readonly array $errors,
		private readonly ?NewSession $session,
	)
		{
		}

	/**
	 * @param list<string> $errors at least one
	 */
	public static function failed(array $errors): self
		{
		if ($errors === [])
			{
			throw new \LogicException('A failed password change needs a reason.');
			}

		return new self(false, array_values($errors), null);
		}

	/** Made by AccountService only, after the change is stored. */
	public static function succeeded(NewSession $session): self
		{
		return new self(true, [], $session);
		}

	/**
	 * Puts the renewed session cookie on the response. The old cookie value
	 * stopped working when the login was renewed, so this must reach the
	 * browser or the user is logged out (which is safe, just unfriendly).
	 *
	 * $secure is Request::isSecure() (app.url's scheme).
	 */
	public function applyCookies(Response $response, bool $secure): Response
		{
		if (!$this->ok || $this->session === null)
			{
			throw new \LogicException('No change to apply: the attempt failed.');
			}

		return $response->withCookie(
			AuthCookies::sessionName($secure),
			$this->session->token,
			AuthCookies::options($secure, $this->session->record->cookieExpires ?? 0),
		);
		}
	}
