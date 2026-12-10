<?php
declare(strict_types=1);

namespace Bfm\Core\People;

use Bfm\Core\Db\TenantRepository;

/**
 * The users rows as C8's people code changes them: making a person,
 * renaming, switching off and on, and the emailed links a person holds.
 * Part 2: invited people, a password someone else sets, the People list
 * and the facts on a person's page.
 *
 * Part 3: Remove personal details (removeDetails()).
 *
 * Storage only: PeopleService decides who may change whom (the Q7 rule) and
 * logs. Machinery: never on Deps.
 */
final class PeopleStore extends TenantRepository
	{
	protected function table(): string
		{
		return 'users';
		}

	/**
	 * One person's facts for the rules and the log. No hash.
	 *
	 * @return array{id:int, login:string, name:string, active:bool, owner:bool, limitId:?int, contact:?string, invited:bool, removed:bool, hasPassword:bool}|null
	 */
	public function find(int $userId): ?array
		{
		$r = $this->scoped(
			'SELECT id, login_name, display_name, is_active, is_owner, limit_id, contact_email,'
			. ' (invited_at IS NOT NULL) AS invited, (details_removed_at IS NOT NULL) AS removed,'
			. ' (password_hash IS NOT NULL) AS has_password'
			. ' FROM {T} WHERE {SCOPE} AND id = :id',
			['id' => $userId],
		)->fetch();

		if ($r === false)
			{
			return null;
			}

		return [
			'id'          => (int) $r['id'],
			'login'       => (string) $r['login_name'],
			'name'        => (string) $r['display_name'],
			'active'      => (bool) $r['is_active'],
			'owner'       => (bool) $r['is_owner'],
			'limitId'     => $r['limit_id'] === null ? null : (int) $r['limit_id'],
			'contact'     => $r['contact_email'] === null ? null : (string) $r['contact_email'],
			'invited'     => (bool) $r['invited'],
			'removed'     => (bool) $r['removed'],
			'hasPassword' => (bool) $r['has_password'],
			];
		}

	/** Whether another person in this account already has this (normalized) login name. */
	public function loginTaken(string $loginName, ?int $exceptId = null): bool
		{
		return (int) $this->scoped(
			'SELECT COUNT(*) FROM {T} WHERE {SCOPE} AND login_name = :l AND id <> :x',
			['l' => $loginName, 'x' => $exceptId ?? 0],
		)->fetchColumn() > 0;
		}

	/**
	 * Makes a person with a typed password (C8 Q1 A, second way). The
	 * contact address, when given, is stored unconfirmed.
	 */
	public function create(string $login, string $name, ?string $contact, string $hash, bool $mustChange, int $limitId): int
		{
		$now = (string) $this->unscoped('SELECT NOW()')->fetchColumn();

		return $this->insertScoped([
			'login_name'           => $login,
			'display_name'         => $name,
			'password_hash'        => $hash,
			'contact_email'        => $contact,
			'limit_id'             => $limitId,
			'is_active'            => 1,
			'must_change_password' => $mustChange ? 1 : 0,
			'password_changed_at'  => $now,
			'created_at'           => $now,
			]);
		}

	/**
	 * Makes an invited person (C8 Q1 A, first way): no password yet, the
	 * invitation's date set, the contact address stored unconfirmed (joining
	 * through the link confirms it).
	 */
	public function createInvited(string $login, string $name, string $contact, int $limitId): int
		{
		$now = (string) $this->unscoped('SELECT NOW()')->fetchColumn();

		return $this->insertScoped([
			'login_name'           => $login,
			'display_name'         => $name,
			'password_hash'        => null,
			'contact_email'        => $contact,
			'limit_id'             => $limitId,
			'is_active'            => 1,
			'must_change_password' => 0,
			'invited_at'           => $now,
			'created_at'           => $now,
			]);
		}

	/**
	 * A password someone else set (an administrator on the People page, or
	 * the person responsible for them): the mark "choose your own" as asked,
	 * and any waiting invitation over. CredentialStore::setPassword() is the
	 * person's own change, which clears the mark instead.
	 */
	public function setPasswordFor(int $userId, string $hash, bool $mustChange): void
		{
		$this->scoped(
			'UPDATE {T} SET password_hash = :h, password_changed_at = NOW(), must_change_password = :m, invited_at = NULL, updated_at = NOW()'
			. ' WHERE {SCOPE} AND id = :id',
			['h' => $hash, 'm' => $mustChange ? 1 : 0, 'id' => $userId],
		);
		}

	/** The site's name (Access > General), for the invitation mail. */
	public function siteTitle(): string
		{
		$s = $this->pdo->prepare('SELECT name FROM accounts WHERE id = :a');
		$s->execute(['a' => $this->tenant->accountId()]);

		return (string) $s->fetchColumn();
		}

	/**
	 * The People list (Q6 A): one page, by name, with the total. $state:
	 * '' (everyone), 'active', 'off', 'invited', 'removed'. $text matches
	 * the name or the login name anywhere. $roleId: holds that site role.
	 *
	 * @return array{rows: list<array<string,mixed>>, total:int}
	 */
	public function listPage(string $state, string $text, ?int $roleId, int $offset, int $limit): array
		{
		$where = '';
		$p     = [];

		$where .= match ($state)
			{
			'active'  => ' AND {T}.is_active = 1 AND {T}.invited_at IS NULL',
			'off'     => ' AND {T}.is_active = 0 AND {T}.details_removed_at IS NULL',
			'invited' => ' AND {T}.invited_at IS NOT NULL AND {T}.details_removed_at IS NULL',
			'removed' => ' AND {T}.details_removed_at IS NOT NULL',
			default   => '',
			};

		if ($text !== '')
			{
			$like      = '%' . addcslashes($text, '\\%_') . '%';
			$where    .= ' AND ({T}.display_name LIKE :t1 OR {T}.login_name LIKE :t2)';
			$p['t1']   = $like;
			$p['t2']   = $like;
			}

		if ($roleId !== null)
			{
			$where  .= ' AND EXISTS (SELECT 1 FROM user_site_roles s WHERE s.account_id = {T}.account_id AND s.user_id = {T}.id AND s.role_id = :r)';
			$p['r']  = $roleId;
			}

		$total = (int) $this->scoped('SELECT COUNT(*) FROM {T} WHERE {SCOPE}' . $where, $p)->fetchColumn();

		$rows = $this->scoped(
			'SELECT {T}.id, {T}.login_name, {T}.display_name, {T}.contact_email,'
			. ' ({T}.contact_verified_at IS NOT NULL) AS verified, {T}.is_active, {T}.is_owner, {T}.limit_id,'
			. ' UNIX_TIMESTAMP({T}.last_login_at) AS last_login, UNIX_TIMESTAMP({T}.invited_at) AS invited,'
			. ' ({T}.details_removed_at IS NOT NULL) AS removed'
			. ' FROM {T} WHERE {SCOPE}' . $where
			. ' ORDER BY {T}.display_name, {T}.login_name, {T}.id'
			. ' LIMIT ' . max(1, min(500, $limit)) . ' OFFSET ' . max(0, $offset),
			$p,
		)->fetchAll();

		$out = [];

		foreach ($rows as $r)
			{
			$out[] = [
				'id'        => (int) $r['id'],
				'login'     => (string) $r['login_name'],
				'name'      => (string) $r['display_name'],
				'contact'   => $r['contact_email'] === null ? null : (string) $r['contact_email'],
				'verified'  => (bool) $r['verified'],
				'active'    => (bool) $r['is_active'],
				'owner'     => (bool) $r['is_owner'],
				'limitId'   => $r['limit_id'] === null ? null : (int) $r['limit_id'],
				'lastLogin' => $r['last_login'] === null ? null : (int) $r['last_login'],
				'invited'   => $r['invited'] === null ? null : (int) $r['invited'],
				'removed'   => (bool) $r['removed'],
				];
			}

		return ['rows' => $out, 'total' => $total];
		}

	/**
	 * Site role ids held by each of these people.
	 *
	 * @param list<int> $userIds
	 * @return array<int, list<int>>
	 */
	public function siteRolesOf(array $userIds): array
		{
		$ids = array_values(array_unique(array_map('intval', $userIds)));

		if ($ids === [])
			{
			return [];
			}

		$s = $this->pdo->prepare(
			'SELECT user_id, role_id FROM user_site_roles WHERE account_id = :a AND user_id IN (' . implode(',', $ids) . ') ORDER BY role_id'
		);
		$s->execute(['a' => $this->tenant->accountId()]);

		$out = [];

		foreach ($s->fetchAll() as $r)
			{
			$out[(int) $r['user_id']][] = (int) $r['role_id'];
			}

		return $out;
		}

	/**
	 * The dates and marks on a person's page, as database-clock Unix seconds.
	 *
	 * @return array{created:?int, lastLogin:?int, passwordChanged:?int, invited:?int, removed:?int, mustChange:bool, verified:bool, pending:?string}|null
	 */
	public function details(int $userId): ?array
		{
		$r = $this->scoped(
			'SELECT UNIX_TIMESTAMP(created_at) AS c, UNIX_TIMESTAMP(last_login_at) AS l, UNIX_TIMESTAMP(password_changed_at) AS pw,'
			. ' UNIX_TIMESTAMP(invited_at) AS inv, UNIX_TIMESTAMP(details_removed_at) AS rem, must_change_password,'
			. ' (contact_verified_at IS NOT NULL) AS verified, pending_contact_email'
			. ' FROM {T} WHERE {SCOPE} AND id = :id',
			['id' => $userId],
		)->fetch();

		if ($r === false)
			{
			return null;
			}

		$n = static fn ($v): ?int => $v === null ? null : (int) $v;

		return [
			'created'         => $n($r['c']),
			'lastLogin'       => $n($r['l']),
			'passwordChanged' => $n($r['pw']),
			'invited'         => $n($r['inv']),
			'removed'         => $n($r['rem']),
			'mustChange'      => (bool) $r['must_change_password'],
			'verified'        => (bool) $r['verified'],
			'pending'         => $r['pending_contact_email'] === null ? null : (string) $r['pending_contact_email'],
			];
		}

	/** When the person's live invitation link stops working (Unix seconds), or null. */
	public function inviteExpires(int $userId): ?int
		{
		$s = $this->pdo->prepare(
			"SELECT MAX(UNIX_TIMESTAMP(expires_at)) FROM email_tokens WHERE account_id = :a AND user_id = :u AND purpose = 'invite' AND expires_at > NOW()"
		);
		$s->execute(['a' => $this->tenant->accountId(), 'u' => $userId]);
		$v = $s->fetchColumn();

		return $v === false || $v === null ? null : (int) $v;
		}

	/**
	 * Whether an invitation link was ever made for the person: the log's
	 * user.invited or user.invite_resent line (Danny 12-07, E1 decisions
	 * item 2 A: someone the ProjectPier import made was never sent one, so
	 * their page must not say a link "has run out"). Expired links are
	 * removed by the clean-up job, so the log is the lasting record; a log
	 * kept for fewer days (log.keep_days) can forget an old one.
	 */
	public function inviteEverMade(int $userId): bool
		{
		$s = $this->pdo->prepare(
			"SELECT 1 FROM activity_log WHERE account_id = :a AND target_type = 'user' AND target_id = :u"
			. " AND action IN ('user.invited', 'user.invite_resent') LIMIT 1"
		);
		$s->execute(['a' => $this->tenant->accountId(), 'u' => $userId]);

		return $s->fetchColumn() !== false;
		}

	public function rename(int $userId, string $name, string $login): void
		{
		$this->scoped(
			'UPDATE {T} SET display_name = :n, login_name = :l, updated_at = NOW() WHERE {SCOPE} AND id = :id',
			['n' => $name, 'l' => $login, 'id' => $userId],
		);
		}

	public function setActive(int $userId, bool $active): bool
		{
		return $this->scoped(
			'UPDATE {T} SET is_active = :a, updated_at = NOW() WHERE {SCOPE} AND id = :id',
			['a' => $active ? 1 : 0, 'id' => $userId],
		)->rowCount() === 1;
		}

	/** The bound account (for LogRetention, which names the account itself). */
	public function accountId(): int
		{
		return $this->tenant->accountId();
		}

	/**
	 * Per-person tables Remove personal details empties (C8 section 7), each
	 * by user_id. Their foreign keys would let the users row stay; these
	 * rows are about the person, not their work.
	 */
	public const REMOVED_WITH_DETAILS = [
		'passkey_challenges', 'passkeys', 'sessions', 'email_tokens', 'known_browsers', 'resend_marks',
		'notify_prefs', 'notifications', 'item_due_notices',
		'item_follows', 'discussion_follows', 'file_follows', 'project_follows',
		'item_seen', 'discussion_seen', 'file_seen', 'project_visits',
		'user_site_roles', 'project_users',
		];

	/**
	 * Remove personal details (C8 section 7), the storage half, inside the
	 * caller's transaction. The users row stays (their work points at it)
	 * with "Former member {id}", a login name that can never be typed in, no
	 * password, no addresses, no time zone. Everything in
	 * REMOVED_WITH_DETAILS goes, and "responsible for" links both ways,
	 * copies of their notifications in other people's lists, failed
	 * logins and reset requests under their login name, and mail queued to
	 * them (to their address and under their name). Kept: what they made,
	 * and their assignments (shown under "Former member {id}").
	 *
	 * @param array{login:string, name:string, contact:?string, pending:?string} $was
	 * @return array<string,int> table => rows removed
	 */
	public function removeDetails(int $userId, array $was): array
		{
		$aid = $this->tenant->accountId();
		$out = [];

		foreach (self::REMOVED_WITH_DETAILS as $table)
			{
			$s = $this->pdo->prepare("DELETE FROM `{$table}` WHERE account_id = :a AND user_id = :u");
			$s->execute(['a' => $aid, 'u' => $userId]);
			$out[$table] = $s->rowCount();
			}

		$s = $this->pdo->prepare('DELETE FROM notifications WHERE account_id = :a AND copy_of_user_id = :u');
		$s->execute(['a' => $aid, 'u' => $userId]);
		$out['notifications'] += $s->rowCount();

		$s = $this->pdo->prepare('DELETE FROM user_links WHERE account_id = :a AND (user_id = :u OR for_user_id = :u2)');
		$s->execute(['a' => $aid, 'u' => $userId, 'u2' => $userId]);
		$out['user_links'] = $s->rowCount();

		foreach (['login_attempts', 'reset_requests'] as $table)
			{
			$s = $this->pdo->prepare("DELETE FROM `{$table}` WHERE account_id = :a AND login_name = :l");
			$s->execute(['a' => $aid, 'l' => $was['login']]);
			$out[$table] = $s->rowCount();
			}

		$out['mail_queue'] = 0;

		// Mail to their address. An address nobody else in the account uses
		// (contact or waiting) is theirs alone: every row to it goes, whatever
		// name it carries (rows from before migration 0013 have none; a rename
		// leaves the old name on older rows). A shared address (a family's)
		// loses only the rows under their name.
		$shared = $this->pdo->prepare(
			'SELECT COUNT(*) FROM users WHERE account_id = :a AND id <> :u AND (contact_email = :t OR pending_contact_email = :t2)'
		);

		foreach (array_unique(array_filter([$was['contact'], $was['pending']], static fn (?string $x): bool => $x !== null && $x !== '')) as $addr)
			{
			$shared->execute(['a' => $aid, 'u' => $userId, 't' => $addr, 't2' => $addr]);

			if ((int) $shared->fetchColumn() === 0)
				{
				$s = $this->pdo->prepare('DELETE FROM mail_queue WHERE account_id = :a AND to_address = :t');
				$s->execute(['a' => $aid, 't' => $addr]);
				}
			else
				{
				$s = $this->pdo->prepare('DELETE FROM mail_queue WHERE account_id = :a AND to_address = :t AND to_name = :n');
				$s->execute(['a' => $aid, 't' => $addr, 'n' => $was['name']]);
				}

			$out['mail_queue'] += $s->rowCount();
			}

		$this->scoped(
			'UPDATE {T} SET display_name = :n, login_name = :l, password_hash = NULL, contact_email = NULL,'
			. ' pending_contact_email = NULL, contact_verified_at = NULL, timezone = NULL, locale = NULL,'
			. ' invited_at = NULL, must_change_password = 0, is_active = 0, is_owner = 0, last_summary_on = NULL, look = NULL,'
			. ' details_removed_at = NOW(), updated_at = NOW()'
			. ' WHERE {SCOPE} AND id = :id AND details_removed_at IS NULL',
			['n' => self::removedName($userId), 'l' => self::removedLogin($userId), 'id' => $userId],
		);

		return $out;
		}

	/** What a removed person is called everywhere (section 7). */
	public static function removedName(int $userId): string
		{
		return 'Former member ' . $userId;
		}

	/** A login name of the required shape that can never be a real one (.invalid). */
	public static function removedLogin(int $userId): string
		{
		return 'removed-' . $userId . '@removed.invalid';
		}

	/** The waiting (unconfirmed) new contact address, for Remove personal details. */
	public function pendingContact(int $userId): ?string
		{
		$v = $this->scoped('SELECT pending_contact_email FROM {T} WHERE {SCOPE} AND id = :id', ['id' => $userId])->fetchColumn();

		return is_string($v) && $v !== '' ? $v : null;
		}

	/**
	 * Deletes every emailed link of one person (reset, contact, invitation):
	 * switching off stops them all (Q9 A).
	 *
	 * @return int links deleted
	 */
	public function deleteLinks(int $userId): int
		{
		$s = $this->pdo->prepare('DELETE FROM email_tokens WHERE account_id = :a AND user_id = :u');
		$s->execute(['a' => $this->tenant->accountId(), 'u' => $userId]);

		return $s->rowCount();
		}
	}
