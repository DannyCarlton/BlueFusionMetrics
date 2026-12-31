<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

use Bfm\Core\Db\TenantRepository;

/**
 * The login-related columns of the users table: finding a user by login name
 * with the password hash, upgrading a hash, and stamping the last login.
 *
 * Machinery for LoginService, AccountService, PasswordResetService,
 * ContactService and the bin/ tools. The hash never leaves the Auth
 * namespace: pages see CurrentUser and the services' plain arrays, none of
 * which has the hash.
 */
final class CredentialStore extends TenantRepository
	{
	protected function table(): string
		{
		return 'users';
		}

	/**
	 * $loginName must already be normalized (LoginName::normalize()).
	 * invited (C8): an invitation waits and no password is set yet.
	 *
	 * @return array{id:int, hash:?string, active:bool, invited:bool}|null
	 */
	public function findForLogin(string $loginName): ?array
		{
		$row = $this->scoped(
			'SELECT id, password_hash, is_active, (invited_at IS NOT NULL AND password_hash IS NULL) AS invited FROM {T}'
			. ' WHERE {SCOPE} AND login_name = :name LIMIT 1',
			['name' => $loginName],
		)->fetch();

		if ($row === false)
			{
			return null;
			}

		return [
			'id'      => (int) $row['id'],
			'hash'    => $row['password_hash'] === null ? null : (string) $row['password_hash'],
			'active'  => (bool) $row['is_active'],
			'invited' => (bool) $row['invited'],
		];
		}

	/**
	 * What a password-reset request needs to know about a login name (B2
	 * step 7). No hash: only whether one is set.
	 *
	 * $loginName must already be normalized (LoginName::normalize()).
	 *
	 * @return array{id:int, active:bool, hasPassword:bool, invited:bool, displayName:string, contactEmail:?string, contactVerified:bool}|null
	 */
	public function findForReset(string $loginName): ?array
		{
		$row = $this->scoped(
			'SELECT id, is_active, (password_hash IS NOT NULL) AS has_password, (invited_at IS NOT NULL) AS invited, display_name,'
			. ' contact_email, (contact_verified_at IS NOT NULL) AS verified'
			. ' FROM {T} WHERE {SCOPE} AND login_name = :name LIMIT 1',
			['name' => $loginName],
		)->fetch();

		if ($row === false)
			{
			return null;
			}

		return [
			'id'              => (int) $row['id'],
			'active'          => (bool) $row['is_active'],
			'hasPassword'     => (bool) $row['has_password'],
			'invited'         => (bool) $row['invited'],
			'displayName'     => (string) $row['display_name'],
			'contactEmail'    => $row['contact_email'] === null ? null : (string) $row['contact_email'],
			'contactVerified' => (bool) $row['verified'],
		];
		}

	/** Whether the user may log in (false for a disabled or missing user). */
	public function isActive(int $userId): bool
		{
		return (bool) $this->scoped(
			'SELECT is_active FROM {T} WHERE {SCOPE} AND id = :id LIMIT 1',
			['id' => $userId],
		)->fetchColumn();
		}

	/**
	 * Replaces the stored hash with a fresh one of the same password (the
	 * algorithm or its costs changed). Not a password change: the password
	 * itself is the same, so password_changed_at is left alone.
	 */
	public function upgradeHash(int $userId, string $newHash): void
		{
		$this->scoped(
			'UPDATE {T} SET password_hash = :hash WHERE {SCOPE} AND id = :id',
			['hash' => $newHash, 'id' => $userId],
		);
		}

	public function recordLogin(int $userId): void
		{
		$this->scoped(
			'UPDATE {T} SET last_login_at = NOW() WHERE {SCOPE} AND id = :id',
			['id' => $userId],
		);
		}

	/** The stored hash, for checking a current password. Null: no password set. */
	public function hashFor(int $userId): ?string
		{
		$hash = $this->scoped(
			'SELECT password_hash FROM {T} WHERE {SCOPE} AND id = :id LIMIT 1',
			['id' => $userId],
		)->fetchColumn();

		return ($hash === false || $hash === null) ? null : (string) $hash;
		}

	/**
	 * The account-page facts about one user. No hash.
	 *
	 * timezone is the user's own, else the account's (users.timezone NULL
	 * means "inherit"); passwordChangedUnix is database-clock Unix seconds.
	 *
	 * @return array{loginName:string, displayName:string, contactEmail:?string, contactVerified:bool, passwordChangedUnix:?int, timezone:string}|null
	 */
	public function profile(int $userId): ?array
		{
		$row = $this->scoped(
			'SELECT {T}.login_name, {T}.display_name, {T}.contact_email,'
			. ' ({T}.contact_verified_at IS NOT NULL) AS verified,'
			. ' UNIX_TIMESTAMP({T}.password_changed_at) AS changed_unix,'
			. ' COALESCE({T}.timezone, a.timezone) AS tz'
			. ' FROM {T} JOIN accounts a ON a.id = {T}.account_id'
			. ' WHERE {SCOPE} AND {T}.id = :id LIMIT 1',
			['id' => $userId],
		)->fetch();

		if ($row === false)
			{
			return null;
			}

		return [
			'loginName'           => (string) $row['login_name'],
			'displayName'         => (string) $row['display_name'],
			'contactEmail'        => $row['contact_email'] === null ? null : (string) $row['contact_email'],
			'contactVerified'     => (bool) $row['verified'],
			'passwordChangedUnix' => $row['changed_unix'] === null ? null : (int) $row['changed_unix'],
			'timezone'            => $row['tz'] === null ? 'UTC' : (string) $row['tz'],
		];
		}

	/**
	 * A real password change (account page, bin/set-password.php): new hash
	 * and password_changed_at stamped. Ending the user's other logins is the
	 * caller's job, since the two callers keep different logins.
	 *
	 * C8: the person chose this password (their own page, a reset link,
	 * Undo), so "choose your own password" is cleared and any invitation is
	 * over. A password someone else sets goes through PeopleStore instead.
	 */
	public function setPassword(int $userId, string $newHash): void
		{
		$this->scoped(
			'UPDATE {T} SET password_hash = :hash, password_changed_at = NOW(), must_change_password = 0, invited_at = NULL WHERE {SCOPE} AND id = :id',
			['hash' => $newHash, 'id' => $userId],
		);
		}

	/**
	 * The contact-address columns (B2 step 8): the address in use, whether it
	 * is confirmed, and a requested new one waiting for its confirmation link.
	 *
	 * @return array{email:?string, verified:bool, pending:?string}|null
	 */
	public function contactState(int $userId): ?array
		{
		$row = $this->scoped(
			'SELECT contact_email, (contact_verified_at IS NOT NULL) AS verified, pending_contact_email'
			. ' FROM {T} WHERE {SCOPE} AND id = :id LIMIT 1',
			['id' => $userId],
		)->fetch();

		if ($row === false)
			{
			return null;
			}

		return [
			'email'    => $row['contact_email'] === null ? null : (string) $row['contact_email'],
			'verified' => (bool) $row['verified'],
			'pending'  => $row['pending_contact_email'] === null ? null : (string) $row['pending_contact_email'],
		];
		}

	/**
	 * Replaces the contact address (or clears it with null), confirmed or
	 * not, and drops any pending change. Every contact-address write goes
	 * through here or setPendingContact(), so the three columns cannot
	 * disagree (a confirmed address with no address, say).
	 */
	public function replaceContact(int $userId, ?string $email, bool $confirmed): void
		{
		$this->scoped(
			'UPDATE {T} SET contact_email = :email,'
			. ' contact_verified_at = ' . ($confirmed && $email !== null ? 'NOW()' : 'NULL') . ','
			. ' pending_contact_email = NULL'
			. ' WHERE {SCOPE} AND id = :id',
			['email' => $email, 'id' => $userId],
		);
		}

	/**
	 * Sets (or, with null, drops) the requested new address. The address in
	 * use and its confirmation are left alone: it keeps receiving everything
	 * until the new one is confirmed (B2 I4 step 2).
	 */
	public function setPendingContact(int $userId, ?string $email): void
		{
		$this->scoped(
			'UPDATE {T} SET pending_contact_email = :email WHERE {SCOPE} AND id = :id',
			['email' => $email, 'id' => $userId],
		);
		}

	/**
	 * Drops a waiting contact-address change on a new password (E2 6d,
	 * finding 13, Danny's A): someone who knew the old password could have
	 * asked for it and kept its link unclicked. Every path that sets a
	 * password (a reset, a change of one's own, one set by an admin or a
	 * tool) calls it inside its own transaction; the confirmation links go
	 * with it, and the drop is logged as contact.change_canceled with
	 * 'by'. Returns the address that was waiting, or null if none.
	 *
	 * @param \Closure(string $dropped): void $log writes the log line in
	 *        the caller's own way (record, recordAs, a name)
	 */
	public function endPendingContact(int $userId, EmailTokens $tokens, \Closure $log): ?string
		{
		$waiting = $this->scoped(
			'SELECT pending_contact_email FROM {T} WHERE {SCOPE} AND id = :id FOR UPDATE',
			['id' => $userId],
		)->fetchColumn();

		if ($waiting === false || $waiting === null)
			{
			return null;
			}

		$this->setPendingContact($userId, null);
		$tokens->deleteForUser($userId, 'contact_confirm');
		$log((string) $waiting);

		return (string) $waiting;
		}

	/**
	 * The Light or dark choices (M3 Part 3 step 3d): users.look's values, 'device'
	 * being Same as my device (since LOOK Part 6b); null is someone who has not
	 * chosen, whose pages start as the theme does (layout.tpl's $startLook).
	 */
	public const LOOKS = ['light', 'dark', 'device'];

	/** A stored look, or null for anything else (not chosen). */
	public static function lookOrNull(mixed $value): ?string
		{
		return is_string($value) && in_array($value, self::LOOKS, true) ? $value : null;
		}

	/**
	 * Sets the person's own Light, Dark or Same as my device; null: not chosen. The
	 * caller has checked the value; one row of the current account only.
	 * True when the stored value changed.
	 */
	public function setLook(int $userId, ?string $look): bool
		{
		if ($look !== null && !in_array($look, self::LOOKS, true))
			{
			throw new \InvalidArgumentException('Not a look: ' . $look);
			}

		return $this->scoped(
			'UPDATE {T} SET look = :look WHERE {SCOPE} AND id = :id AND NOT (look <=> :same)',
			['look' => $look, 'id' => $userId, 'same' => $look],
		)->rowCount() === 1;
		}

	/** The person's stored look ('light', 'dark' or 'device'), or null: not chosen. */
	public function look(int $userId): ?string
		{
		return self::lookOrNull($this->scoped(
			'SELECT look FROM {T} WHERE {SCOPE} AND id = :id LIMIT 1',
			['id' => $userId],
		)->fetchColumn());
		}

	/**
	 * Whether the person still gets the box offering the tour (T1): true
	 * until they click No thanks or finish it (users.tour_closed_at).
	 */
	public function tourOpen(int $userId): bool
		{
		$open = $this->scoped(
			'SELECT tour_closed_at IS NULL FROM {T} WHERE {SCOPE} AND id = :id LIMIT 1',
			['id' => $userId],
		)->fetchColumn();

		return $open !== false && (int) $open === 1;
		}

	/** Ends the tour's offer for the person (T1). True when it was still open. */
	public function closeTour(int $userId): bool
		{
		return $this->scoped(
			'UPDATE {T} SET tour_closed_at = NOW() WHERE {SCOPE} AND id = :id AND tour_closed_at IS NULL',
			['id' => $userId],
		)->rowCount() === 1;
		}

	/**
	 * Which of these (normalized) login names belong to a user in this
	 * account. For the "Locked-out users" page, which also lists names
	 * nobody has (typos, guessing).
	 *
	 * @param list<string> $names
	 * @return list<string>
	 */
	public function existingNames(array $names): array
		{
		if ($names === [])
			{
			return [];
			}

		$params = [];
		$marks  = [];

		foreach (array_values($names) as $i => $name)
			{
			$params['n' . $i] = $name;
			$marks[]          = ':n' . $i;
			}

		return array_map(
			'strval',
			$this->scoped(
				'SELECT login_name FROM {T} WHERE {SCOPE} AND login_name IN (' . implode(',', $marks) . ')',
				$params,
			)->fetchAll(\PDO::FETCH_COLUMN),
		);
		}
	}
