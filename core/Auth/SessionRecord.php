<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

/**
 * One valid login, as found by SessionStore::find() or made by create().
 *
 * Machinery only: it carries the CSRF secret, so it goes to the session and
 * CSRF middleware and to SessionContext, never onto Deps. Pages get
 * CurrentUser instead.
 *
 * $cookieExpires is the Unix time the browser cookie should carry when it is
 * (re)sent, worked out from the database clock:
 *   browser -> null (a browser-session cookie, no Expires)
 *   fixed   -> the session's hard limit
 *   idle    -> now + idle_days
 *
 * $touchDue is true when last_seen_at is 5 minutes old or more; the session
 * middleware then calls SessionStore::touch() and re-sends the cookie.
 *
 * $actingForUserId (B3, P-3 A): the person this login is acting for, or
 * null. SessionStore::find() only returns it while the link still holds
 * (B3 step 6); ActivityLog records it as for_user_id.
 */
final class SessionRecord
	{
	public const KINDS   = ['browser', 'fixed', 'idle'];
	public const METHODS = ['password', 'passkey'];

	public function __construct(
		public readonly int $id,
		public readonly int $userId,
		public readonly string $lengthKind,
		public readonly string $loginMethod,
		public readonly string $csrfSecret,
		public readonly ?int $cookieExpires,
		public readonly bool $touchDue,
		public readonly ?int $actingForUserId = null,
	)
		{
		}
	}
