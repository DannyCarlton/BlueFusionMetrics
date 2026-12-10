<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

use Bfm\Core\Db\TenantRepository;

/**
 * email_tokens: the secret in every emailed link (B2 plan section 2).
 *
 *   reset            password reset (step 7)
 *   contact_confirm  confirm a new contact address (step 8)
 *   contact_undo     "Not you? Undo" after a contact change (step 8)
 *   invite           an invitation to choose a password and join (C8 Q1 A);
 *                    holds the address it was sent to
 *
 * The secret is 32 random bytes, sent in the link as 43 characters of
 * unpadded base64url. Only its SHA-256 is stored, so a copy of the database
 * holds no working link. Expiry is on the database clock only.
 *
 * Single use: consume() deletes the row and reports whether this call was
 * the one that deleted it. Two tabs posting the same link at once cannot
 * both succeed.
 *
 * Machinery: never placed on Deps. Every query is scoped to the account;
 * the unique index on token_hash spans accounts, so a link sent from one
 * account's address never matches a row of another.
 */
final class EmailTokens extends TenantRepository
	{
	public const PURPOSES = ['reset', 'contact_confirm', 'contact_undo', 'invite'];

	/** The link's secret: 43 characters of base64url. */
	public const PATTERN = '/\A[A-Za-z0-9_-]{43}\z/';

	protected function table(): string
		{
		return 'email_tokens';
		}

	/**
	 * Makes a new link secret and stores its hash. Returns the secret, which
	 * goes into the mail and nowhere else.
	 *
	 * @param ?string $address contact_confirm: the address being confirmed;
	 *                         contact_undo: the old address to restore
	 */
	public function issue(int $userId, string $purpose, ?string $address, int $lifetimeSeconds): string
		{
		self::checkPurpose($purpose);

		if ($lifetimeSeconds < 1)
			{
			throw new \InvalidArgumentException('A link must live at least one second.');
			}

		$token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

		// The insert helper takes values, not SQL: read the database clock
		// first so both times are on the clock every comparison uses.
		$clock = $this->unscoped(
			'SELECT NOW() AS now_dt, DATE_ADD(NOW(), INTERVAL :s SECOND) AS expires_dt',
			['s' => $lifetimeSeconds],
		)->fetch();

		$this->insertScoped([
			'user_id'    => $userId,
			'purpose'    => $purpose,
			'token_hash' => hash('sha256', $token),
			'address'    => $address,
			'expires_at' => (string) $clock['expires_dt'],
			'created_at' => (string) $clock['now_dt'],
		]);

		return $token;
		}

	/**
	 * The live row for a link, or null: wrong shape, unknown, another
	 * purpose, or expired. Does not use the link up (a GET must not: mail
	 * scanners open links before the user does).
	 *
	 * @return array{id:int, userId:int, address:?string, expiresUnix:int}|null
	 */
	public function find(string $token, string $purpose): ?array
		{
		self::checkPurpose($purpose);

		if (!preg_match(self::PATTERN, $token))
			{
			return null;
			}

		$row = $this->scoped(
			'SELECT id, user_id, address, UNIX_TIMESTAMP(expires_at) AS expires_unix FROM {T}'
			. ' WHERE {SCOPE} AND token_hash = :hash AND purpose = :purpose AND expires_at > NOW()'
			. ' LIMIT 1',
			['hash' => hash('sha256', $token), 'purpose' => $purpose],
		)->fetch();

		if ($row === false)
			{
			return null;
			}

		return [
			'id'          => (int) $row['id'],
			'userId'      => (int) $row['user_id'],
			'address'     => $row['address'] === null ? null : (string) $row['address'],
			'expiresUnix' => (int) $row['expires_unix'],
		];
		}

	/**
	 * Uses a link up. True only for the call that deleted the row; false
	 * when it had already gone (used in another tab, or expired and swept).
	 * The expiry is checked again here, so a link that ran out between
	 * find() and this call is refused.
	 */
	public function consume(int $tokenId): bool
		{
		return $this->scoped(
			'DELETE FROM {T} WHERE {SCOPE} AND id = :id AND expires_at > NOW()',
			['id' => $tokenId],
		)->rowCount() === 1;
		}

	/**
	 * Deletes a user's links of one purpose ("asking again cancels the old
	 * link"; a completed reset cancels any other reset link).
	 *
	 * @return int rows deleted
	 */
	public function deleteForUser(int $userId, string $purpose): int
		{
		self::checkPurpose($purpose);

		return $this->scoped(
			'DELETE FROM {T} WHERE {SCOPE} AND user_id = :uid AND purpose = :purpose',
			['uid' => $userId, 'purpose' => $purpose],
		)->rowCount();
		}

	/**
	 * Deletes a user's links of one purpose made after the link $tokenId
	 * (higher ids are newer). Used by Undo (B2 step 8): an undo link cancels
	 * the undo links of every later change, but never an earlier one, so
	 * someone who made several changes cannot use the undo link of their
	 * own later change to wipe out the owner's.
	 *
	 * @return int rows deleted
	 */
	public function deleteNewerThan(int $userId, string $purpose, int $tokenId): int
		{
		self::checkPurpose($purpose);

		return $this->scoped(
			'DELETE FROM {T} WHERE {SCOPE} AND user_id = :uid AND purpose = :purpose AND id > :id',
			['uid' => $userId, 'purpose' => $purpose, 'id' => $tokenId],
		)->rowCount();
		}

	private static function checkPurpose(string $purpose): void
		{
		if (!\in_array($purpose, self::PURPOSES, true))
			{
			throw new \InvalidArgumentException('Unknown email token purpose: ' . $purpose);
			}
		}
	}
