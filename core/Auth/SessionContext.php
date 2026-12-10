<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

/**
 * Who is logged in on this request, and the form secret in force.
 *
 * Follows the TenantContext pattern: one shared instance per request, filled
 * once by the session middleware, read by Deps (for pages) and by the CSRF
 * middleware and template engine (for the form secret). Request itself stays
 * unchanged.
 *
 * Two states, each set at most once per request:
 *   logged in  bind(record, user)     form secret = the session's secret
 *   logged out bindGuest()            form secret = the bfm_guest cookie's,
 *                                     or a new one made on first use
 *
 * Login, logout and password change all end with a redirect, so the context
 * never has to change state mid-request; setting it twice is a bug and throws.
 *
 * The guest secret is made only when a form asks for it (formSecret()), so a
 * visitor who never sees a form never gets a cookie. The CSRF middleware sends
 * the cookie on the way out when issuedGuestSecret() says one was made.
 */
final class SessionContext
	{
	private ?SessionRecord $record = null;
	private ?CurrentUser $user = null;
	private ?string $guestCsrf = null;
	private bool $guestIssued = false;
	private bool $resolved = false;

	/** The session middleware found a valid login. */
	public function bind(SessionRecord $record, CurrentUser $user): void
		{
		$this->guardUnresolved();

		if ($record->userId !== $user->id)
			{
			throw new \LogicException('Session and user do not match.');
			}

		$this->record   = $record;
		$this->user     = $user;
		$this->resolved = true;
		}

	/** The session middleware found no valid login (a visitor). */
	public function bindGuest(): void
		{
		$this->guardUnresolved();
		$this->resolved = true;
		}

	/**
	 * Logged-out form secret from the bfm_guest cookie (CSRF middleware).
	 * Refused when logged in: a logged-in request uses the session's own
	 * secret and nothing else.
	 */
	public function bindGuestCsrf(string $secret): void
		{
		if ($this->record !== null)
			{
			throw new \LogicException('Logged in: the session secret is used, not a guest secret.');
			}
		if ($this->guestCsrf !== null)
			{
			throw new \LogicException('Guest form secret already set for this request.');
			}
		if (!preg_match('/\A[0-9a-f]{64}\z/', $secret))
			{
			throw new \InvalidArgumentException('Guest form secret must be 64 hex characters.');
			}
		$this->guestCsrf = $secret;
		}

	/**
	 * True once the session middleware has run. Anything that asks who is
	 * logged in before then gets an exception, not a silent "nobody".
	 * Error pages use this to decide whether the user can be shown at all.
	 */
	public function isResolved(): bool
		{
		return $this->resolved;
		}

	public function isLoggedIn(): bool
		{
		$this->guardResolved();
		return $this->user !== null;
		}

	public function user(): ?CurrentUser
		{
		$this->guardResolved();
		return $this->user;
		}

	/** For machinery only (middleware, account pages via their own service). */
	public function record(): ?SessionRecord
		{
		$this->guardResolved();
		return $this->record;
		}

	/**
	 * The secret an incoming form must match, or null when there is none
	 * (a visitor with no guest cookie). For checking only: never issues one.
	 */
	public function csrfSecret(): ?string
		{
		return $this->record?->csrfSecret ?? $this->guestCsrf;
		}

	/**
	 * The secret an outgoing form must carry (the @csrf directive, the
	 * csrf-token meta tag). Logged out with no guest cookie yet, a new guest
	 * secret is made here and the CSRF middleware sends it as a cookie.
	 */
	public function formSecret(): string
		{
		$this->guardResolved();

		if ($this->record !== null)
			{
			return $this->record->csrfSecret;
			}

		if ($this->guestCsrf === null)
			{
			$this->guestCsrf   = bin2hex(random_bytes(32));
			$this->guestIssued = true;
			}

		return $this->guestCsrf;
		}

	/**
	 * The guest secret made during this request, which the browser does not
	 * have yet, or null. Read by the CSRF middleware after the page has run.
	 */
	public function issuedGuestSecret(): ?string
		{
		return $this->guestIssued ? $this->guestCsrf : null;
		}

	private function guardUnresolved(): void
		{
		if ($this->resolved)
			{
			throw new \LogicException('Session already resolved for this request.');
			}
		}

	private function guardResolved(): void
		{
		if (!$this->resolved)
			{
			// Same reasoning as TenantContext: failing loudly beats answering
			// "not logged in" because the middleware never ran.
			throw new \LogicException(
				'Session not resolved. SessionMiddleware must run before this is read.'
			);
			}
		}
	}
