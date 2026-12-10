<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\TenantRepository;
use PDO;

/**
 * The sessions table: create, find, touch and end logins.
 *
 * passkey_id (E2 6d): the passkey a passkey login was made with.
 *
 * Tokens: 32 random bytes, sent to the browser as 64 hex characters. The
 * table stores only the SHA-256 of that string, so a copy of the database
 * does not contain a usable login. The per-session CSRF secret is stored
 * plain (it has to be compared, and it is not a login credential).
 *
 * One clock (B1 constraint from phpBible's lockout fault): every expiry
 * decision is made from the database's NOW(). PHP's time() is never compared
 * with a stored date here. Connection sets the database session to UTC.
 *
 * Expiry by kind:
 *   browser  idle for idle_minutes,      -> ended        (created + fixed_days
 *            or expires_at reached                        since E2 6d)
 *   fixed    expires_at reached          -> ended        (created + fixed_days)
 *   idle     idle for idle_minutes       -> ended        (expires_at NULL)
 * A non-null expires_at is honored for every kind.
 *
 * C8 (Q16 A): idle_minutes is written when the login starts, from the
 * account's setting then (browser_idle_hours, idle_days), and the login
 * keeps it. Lowering a setting on the Logins tab therefore never ends a
 * login already running; raising one never lengthens it. A row with no
 * idle_minutes (written before migration 0015 filled them, or by hand)
 * uses the built-in limits, 8 hours and 7 days.
 *
 * Machinery, not a page tool: it is never placed on Deps.
 */
final class SessionStore extends TenantRepository
	{
	/** last_seen_at is written at most once per this many seconds per login. */
	public const TOUCH_AFTER_SECONDS = 300;

	/** The idle limits of a row with no idle_minutes (the B1 defaults). */
	public const DEFAULT_BROWSER_IDLE_MINUTES = 480;
	public const DEFAULT_IDLE_MINUTES         = 10080;

	public function __construct(
		PDO $pdo,
		TenantContext $tenant,
		private readonly AuthConfig $auth,
	)
		{
		parent::__construct($pdo, $tenant);
		}

	protected function table(): string
		{
		return 'sessions';
		}

	/**
	 * Starts a new login for a user who has just proved who they are.
	 *
	 * The caller (login handler) has already checked the user exists, is
	 * active and belongs to this account. $lengthKind 'idle' ("indefinitely")
	 * is refused here as well when the site owner has switched it off, so a
	 * forged form value cannot get around the setting.
	 */
	public function create(
		int $userId,
		string $lengthKind,
		string $loginMethod,
		?string $ipAddress,
		?string $userAgent,
		?int $passkeyId = null,
	): NewSession
		{
		if (!\in_array($lengthKind, SessionRecord::KINDS, true))
			{
			throw new \InvalidArgumentException('Unknown session length: ' . $lengthKind);
			}

		if ($lengthKind === 'idle' && !$this->auth->allowIndefinite)
			{
			throw new \InvalidArgumentException('"Indefinitely" is switched off on this site.');
			}

		if (!\in_array($loginMethod, SessionRecord::METHODS, true))
			{
			throw new \InvalidArgumentException('Unknown login method: ' . $loginMethod);
			}

		$token = bin2hex(random_bytes(32));
		$csrf  = bin2hex(random_bytes(32));

		// The database's clock, read once, supplies every time on this row.
		// Install-wide by nature (no table), hence unscoped().
		$clock = $this->unscoped(
			'SELECT NOW() AS now_dt, UNIX_TIMESTAMP() AS now_unix,'
			. ' DATE_ADD(NOW(), INTERVAL :days DAY) AS fixed_dt',
			['days' => $this->auth->fixedDays],
		)->fetch();

		// E2 6d (finding 15, Danny's A): "This session only" also ends when
		// "7 days" would, however often it is used; its cookie stays a
		// session cookie. Rows made before keep no outer limit until they end.
		$expiresAt   = $lengthKind === 'fixed' || $lengthKind === 'browser' ? (string) $clock['fixed_dt'] : null;
		$idleMinutes = match ($lengthKind)
			{
			'browser' => $this->auth->browserIdleHours * 60,
			'idle'    => $this->auth->idleDays * 1440,
			default   => null,
			};

		$id = $this->insertScoped([
			'user_id'      => $userId,
			'token_hash'   => hash('sha256', $token),
			'csrf_secret'  => $csrf,
			'length_kind'  => $lengthKind,
			'login_method' => $loginMethod,
			// E2 6d (finding 16): which passkey made the login, so removing it ends it.
			'passkey_id'   => $loginMethod === 'passkey' ? $passkeyId : null,
			'ip_address'   => self::cleanIp($ipAddress),
			'user_agent'   => self::cleanUserAgent($userAgent),
			'last_seen_at' => (string) $clock['now_dt'],
			'idle_minutes' => $idleMinutes,
			'expires_at'   => $expiresAt,
			'created_at'   => (string) $clock['now_dt'],
		]);

		$nowUnix = (int) $clock['now_unix'];

		$record = new SessionRecord(
			id:            $id,
			userId:        $userId,
			lengthKind:    $lengthKind,
			loginMethod:   $loginMethod,
			csrfSecret:    $csrf,
			cookieExpires: $this->cookieExpires(
				$lengthKind,
				$nowUnix,
				$lengthKind === 'fixed' ? $nowUnix + $this->auth->fixedDays * 86400 : null,
				$idleMinutes,
			),
			touchDue:      false,
		);

		return new NewSession($token, $record);
		}

	/**
	 * Looks up the login a cookie value belongs to.
	 *
	 * Returns [record, user] for a valid login, or null. A login that has
	 * expired, or whose user is disabled, is deleted on the spot, so the
	 * caller only has to clear the cookie.
	 *
	 * @return array{0: SessionRecord, 1: CurrentUser}|null
	 */
	public function find(string $token): ?array
		{
		// Anything that is not our own token format never reaches the database.
		if (!preg_match('/\A[0-9a-f]{64}\z/', $token))
			{
			return null;
			}

		// B3 step 6 (P-3 A): acting for someone holds only while the link
		// still exists and the other person is active and not an Owner. The
		// joins below check all three on every request.
		$row = $this->scoped(
			'SELECT {T}.id, {T}.user_id, {T}.csrf_secret, {T}.length_kind, {T}.login_method,'
			. ' {T}.acting_for_user_id, {T}.idle_minutes,'
			. ' (l.user_id IS NOT NULL AND f.is_active = 1 AND f.is_owner = 0) AS acting_ok,'
			. ' UNIX_TIMESTAMP({T}.expires_at) AS expires_unix,'
			. ' UNIX_TIMESTAMP() AS now_unix,'
			. ' TIMESTAMPDIFF(SECOND, {T}.last_seen_at, NOW()) AS idle_seconds,'
			. ' u.login_name, u.display_name, u.is_owner, u.is_active, u.timezone, u.must_change_password, u.look'
			. ' FROM {T}'
			. ' JOIN users u ON u.id = {T}.user_id AND u.account_id = {T}.account_id'
			. ' LEFT JOIN user_links l ON l.account_id = {T}.account_id AND l.user_id = {T}.user_id'
			. '   AND l.for_user_id = {T}.acting_for_user_id'
			. ' LEFT JOIN users f ON f.id = {T}.acting_for_user_id AND f.account_id = {T}.account_id'
			. ' WHERE {SCOPE} AND {T}.token_hash = :hash'
			. ' LIMIT 1',
			['hash' => hash('sha256', $token)],
		)->fetch();

		if ($row === false)
			{
			return null;
			}

		$id          = (int) $row['id'];
		$kind        = (string) $row['length_kind'];
		$nowUnix     = (int) $row['now_unix'];
		$idleSeconds = (int) $row['idle_seconds'];
		$expiresUnix = $row['expires_unix'] === null ? null : (int) $row['expires_unix'];
		$idleMinutes = $row['idle_minutes'] === null ? null : (int) $row['idle_minutes'];

		if ($this->isExpired($kind, $nowUnix, $idleSeconds, $expiresUnix, $idleMinutes) || !(bool) $row['is_active'])
			{
			$this->end($id);
			return null;
			}

		// Acting for someone who no longer qualifies: switched off at once.
		// (Removing the link, deactivating or making an Owner are each logged
		// where they happen; this only stops the login using it.)
		$actingFor = $row['acting_for_user_id'] === null ? null : (int) $row['acting_for_user_id'];

		if ($actingFor !== null && !(bool) $row['acting_ok'])
			{
			$this->setActingFor($id, (int) $row['user_id'], null);
			$actingFor = null;
			}

		$record = new SessionRecord(
			id:              $id,
			userId:          (int) $row['user_id'],
			lengthKind:      $kind,
			loginMethod:     (string) $row['login_method'],
			csrfSecret:      (string) $row['csrf_secret'],
			cookieExpires:   $this->cookieExpires($kind, $nowUnix, $expiresUnix, $idleMinutes),
			touchDue:        $idleSeconds >= self::TOUCH_AFTER_SECONDS,
			actingForUserId: $actingFor,
		);

		$user = new CurrentUser(
			id:          (int) $row['user_id'],
			loginName:   (string) $row['login_name'],
			displayName: (string) $row['display_name'],
			isOwner:     (bool) $row['is_owner'],
			timezone:    $row['timezone'] === null ? null : (string) $row['timezone'],
			mustChangePassword: (bool) $row['must_change_password'],
			look:        CredentialStore::lookOrNull($row['look']),
		);

		return [$record, $user];
		}

	/**
	 * Records that the login is in use (last_seen_at = now). Called by the
	 * session middleware only when SessionRecord::$touchDue is true.
	 */
	public function touch(int $sessionId): void
		{
		$this->scoped(
			'UPDATE {T} SET last_seen_at = NOW() WHERE {SCOPE} AND id = :id',
			['id' => $sessionId],
		);
		}

	/**
	 * Turns acting-for on (a user id) or off (null) for one login (B3 step 6).
	 * The caller (ActingForService) has checked the link; find() checks it
	 * again on every request. The user id is part of the condition, so a
	 * forged session id cannot change someone else's login.
	 */
	public function setActingFor(int $sessionId, int $userId, ?int $forUserId): bool
		{
		return $this->scoped(
			'UPDATE {T} SET acting_for_user_id = :fid WHERE {SCOPE} AND id = :id AND user_id = :uid',
			['fid' => $forUserId, 'id' => $sessionId, 'uid' => $userId],
		)->rowCount() === 1;
		}

	/** Ends one login (logout, or an expired row found by find()). */
	public function end(int $sessionId): void
		{
		$this->scoped(
			'DELETE FROM {T} WHERE {SCOPE} AND id = :id',
			['id' => $sessionId],
		);
		}

	/**
	 * One user's logins that are still valid, most recently used first, for
	 * the active-logins page. Expired rows are left out here (and deleted by
	 * the next purge or find), using the same expiry rule as find().
	 *
	 * Times are Unix seconds from the database clock; the account page turns
	 * them into the user's time zone.
	 *
	 * @return list<array{id:int, kind:string, method:string, ip:?string, agent:?string, createdUnix:int, seenUnix:int}>
	 */
	public function listForUser(int $userId): array
		{
		$rows = $this->scoped(
			'SELECT id, length_kind, login_method, ip_address, user_agent, idle_minutes,'
			. ' UNIX_TIMESTAMP(created_at) AS created_unix,'
			. ' UNIX_TIMESTAMP(last_seen_at) AS seen_unix,'
			. ' UNIX_TIMESTAMP(expires_at) AS expires_unix,'
			. ' UNIX_TIMESTAMP() AS now_unix,'
			. ' TIMESTAMPDIFF(SECOND, last_seen_at, NOW()) AS idle_seconds'
			. ' FROM {T} WHERE {SCOPE} AND user_id = :uid'
			. ' ORDER BY last_seen_at DESC, id DESC',
			['uid' => $userId],
		)->fetchAll();

		$out = [];

		foreach ($rows as $r)
			{
			$expiresUnix = $r['expires_unix'] === null ? null : (int) $r['expires_unix'];

			if ($this->isExpired((string) $r['length_kind'], (int) $r['now_unix'], (int) $r['idle_seconds'], $expiresUnix, $r['idle_minutes'] === null ? null : (int) $r['idle_minutes']))
				{
				continue;
				}

			$out[] = [
				'id'          => (int) $r['id'],
				'kind'        => (string) $r['length_kind'],
				'method'      => (string) $r['login_method'],
				'ip'          => $r['ip_address'] === null ? null : (string) $r['ip_address'],
				'agent'       => $r['user_agent'] === null ? null : (string) $r['user_agent'],
				'createdUnix' => (int) $r['created_unix'],
				'seenUnix'    => (int) $r['seen_unix'],
			];
			}

		return $out;
		}

	/**
	 * Ends one of a user's logins. The user id is part of the condition, so
	 * a forged id cannot end someone else's login in the same account.
	 *
	 * @return bool false when there was no such login (already ended, expired,
	 *              or not this user's)
	 */
	public function endForUser(int $userId, int $sessionId): bool
		{
		return $this->scoped(
			'DELETE FROM {T} WHERE {SCOPE} AND id = :id AND user_id = :uid',
			['id' => $sessionId, 'uid' => $userId],
		)->rowCount() === 1;
		}

	/**
	 * Ends every login of a user except one ("Log out all others", and a
	 * password change).
	 *
	 * @return int logins ended
	 */
	public function endOthersForUser(int $userId, int $keepSessionId): int
		{
		return $this->scoped(
			'DELETE FROM {T} WHERE {SCOPE} AND user_id = :uid AND id <> :keep',
			['uid' => $userId, 'keep' => $keepSessionId],
		)->rowCount();
		}

	/**
	 * Ends the logins a passkey made (E2 6d, finding 16, Danny's A), but
	 * $keepId (the login doing the removing). Logins from before migration
	 * 0027 do not record their passkey and are not found.
	 *
	 * @return int logins ended
	 */
	public function endForPasskey(int $userId, int $passkeyId, ?int $keepId = null): int
		{
		return $this->scoped(
			'DELETE FROM {T} WHERE {SCOPE} AND user_id = :uid AND passkey_id = :pk AND id <> :keep',
			['uid' => $userId, 'pk' => $passkeyId, 'keep' => $keepId ?? 0],
		)->rowCount();
		}

	/**
	 * Ends every login of a user (bin/set-password.php).
	 *
	 * @return int logins ended
	 */
	public function endAllForUser(int $userId): int
		{
		return $this->scoped(
			'DELETE FROM {T} WHERE {SCOPE} AND user_id = :uid',
			['uid' => $userId],
		)->rowCount();
		}

	/**
	 * Gives an existing login a new token and a new form secret (password
	 * change, plan section 6). Everything else is kept: the length, the
	 * method, when it started, and a "7 days" login's hard limit, so a
	 * password change cannot be used to extend a login.
	 *
	 * The old cookie stops working at once. The caller puts the returned
	 * token on the response (PasswordChangeOutcome); SessionContext keeps the
	 * old record for the rest of this request, which ends in a redirect.
	 */
	public function rotate(SessionRecord $record): NewSession
		{
		$token = bin2hex(random_bytes(32));
		$csrf  = bin2hex(random_bytes(32));

		$changed = $this->scoped(
			'UPDATE {T} SET token_hash = :hash, csrf_secret = :csrf, last_seen_at = NOW()'
			. ' WHERE {SCOPE} AND id = :id AND user_id = :uid',
			[
				'hash' => hash('sha256', $token),
				'csrf' => $csrf,
				'id'   => $record->id,
				'uid'  => $record->userId,
			],
		)->rowCount();

		if ($changed !== 1)
			{
			throw new \RuntimeException('The login to renew no longer exists.');
			}

		$row = $this->scoped(
			'SELECT UNIX_TIMESTAMP() AS now_unix, UNIX_TIMESTAMP(expires_at) AS expires_unix, idle_minutes'
			. ' FROM {T} WHERE {SCOPE} AND id = :id',
			['id' => $record->id],
		)->fetch();

		$expiresUnix = ($row === false || $row['expires_unix'] === null) ? null : (int) $row['expires_unix'];
		$nowUnix     = $row === false ? 0 : (int) $row['now_unix'];
		$idleMinutes = ($row === false || $row['idle_minutes'] === null) ? null : (int) $row['idle_minutes'];

		return new NewSession($token, new SessionRecord(
			id:              $record->id,
			userId:          $record->userId,
			lengthKind:      $record->lengthKind,
			loginMethod:     $record->loginMethod,
			csrfSecret:      $csrf,
			cookieExpires:   $this->cookieExpires($record->lengthKind, $nowUnix, $expiresUnix, $idleMinutes),
			touchDue:        false,
			actingForUserId: $record->actingForUserId,
		));
		}

	/**
	 * Deletes every expired login in this account. No cron on shared hosting,
	 * so the login handler calls this after each successful login. (Since B2
	 * the hourly cleanup job also clears every account, with the same rule.)
	 *
	 * @return int rows deleted
	 */
	public function purgeExpired(): int
		{
		return $this->scoped('DELETE FROM {T} WHERE {SCOPE} AND ' . self::EXPIRED_WHERE)->rowCount();
		}

	/**
	 * The one SQL definition of an expired sessions row. No parameters (C8):
	 * each row carries its own idle limit. Used by purgeExpired() and by
	 * B2's hourly CleanupJob, so the two can never disagree. isExpired()
	 * below is the same rule for a row already read.
	 */
	public const EXPIRED_WHERE = '('
		. ' (expires_at IS NOT NULL AND expires_at <= NOW())'
		. ' OR (length_kind = \'fixed\' AND expires_at IS NULL)'
		. ' OR (length_kind = \'browser\' AND last_seen_at <= DATE_SUB(NOW(), INTERVAL COALESCE(idle_minutes, ' . self::DEFAULT_BROWSER_IDLE_MINUTES . ') MINUTE))'
		. ' OR (length_kind = \'idle\' AND last_seen_at <= DATE_SUB(NOW(), INTERVAL COALESCE(idle_minutes, ' . self::DEFAULT_IDLE_MINUTES . ') MINUTE))'
		. ')';

	// ----------------------------------------------------------------- rules

	/**
	 * All three inputs come from the database in the same query, so this
	 * compares one clock with itself.
	 */
	private function isExpired(string $kind, int $nowUnix, int $idleSeconds, ?int $expiresUnix, ?int $idleMinutes): bool
		{
		if ($expiresUnix !== null && $expiresUnix <= $nowUnix)
			{
			return true;
			}

		return match ($kind)
			{
			'browser' => $idleSeconds >= ($idleMinutes ?? self::DEFAULT_BROWSER_IDLE_MINUTES) * 60,
			'idle'    => $idleSeconds >= ($idleMinutes ?? self::DEFAULT_IDLE_MINUTES) * 60,
			// A fixed login with no hard limit is a damaged row; end it.
			'fixed'   => $expiresUnix === null,
			default   => true,   // unknown kind: never trust it
			};
		}

	private function cookieExpires(string $kind, int $nowUnix, ?int $expiresUnix, ?int $idleMinutes): ?int
		{
		return match ($kind)
			{
			'fixed' => $expiresUnix,
			'idle'  => $nowUnix + ($idleMinutes ?? self::DEFAULT_IDLE_MINUTES) * 60,
			default => null,     // browser: a session cookie, gone when the browser closes
			};
		}

	private static function cleanIp(?string $ip): ?string
		{
		if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false)
			{
			return null;
			}
		return $ip;
		}

	/**
	 * Browsers send anything in User-Agent. Invalid UTF-8 would make a strict
	 * MySQL refuse the insert, and the column holds 255 characters.
	 */
	private static function cleanUserAgent(?string $ua): ?string
		{
		if ($ua === null)
			{
			return null;
			}

		$ua = mb_convert_encoding($ua, 'UTF-8', 'UTF-8');
		$ua = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $ua);
		$ua = trim($ua);

		if ($ua === '')
			{
			return null;
			}

		return mb_substr($ua, 0, 255, 'UTF-8');
		}
	}
