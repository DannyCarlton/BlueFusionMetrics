<?php
declare(strict_types=1);

namespace Bfm\Core\Auth\Passkey;

use Bfm\Core\Db\TenantRepository;

/**
 * The passkey_challenges table: the random value the device must sign, one
 * per ceremony.
 *
 * A table and not the session, because a passkey login starts before there
 * is a session (plan section 2). Only the SHA-256 of each challenge is
 * stored; the challenge itself goes to the browser once and is never
 * readable back from the database.
 *
 * Rules:
 *   - 32 random bytes each; LIFETIME_SECONDS to use it (the browser prompt's
 *     own timeout is set to the same).
 *   - One use. consume() deletes the row in the same statement that checks
 *     it, so two requests carrying the same challenge cannot both pass.
 *     A challenge that fails the check (expired, wrong purpose, wrong
 *     user) is deleted anyway: it is never worth a second try.
 *   - A registration challenge belongs to the user it was made for; a login
 *     challenge belongs to nobody (user_id NULL).
 *   - One clock: expiry is set and checked with the database's NOW().
 *   - No cron: issue() clears this account's expired rows first.
 */
final class PasskeyChallenges extends TenantRepository
	{
	public const LIFETIME_SECONDS = 300;
	public const BYTES = 32;

	protected function table(): string
		{
		return 'passkey_challenges';
		}

	/**
	 * Makes and stores a challenge. Returns the raw bytes, for the browser.
	 *
	 * @param 'register'|'login' $purpose
	 */
	public function issue(string $purpose, ?int $userId): string
		{
		self::guardPurpose($purpose, $userId);

		$this->purgeExpired();

		$challenge = random_bytes(self::BYTES);

		// Install-wide by nature (no table), hence unscoped().
		$clock = $this->unscoped(
			'SELECT NOW() AS now_dt, DATE_ADD(NOW(), INTERVAL :s SECOND) AS expires_dt',
			['s' => self::LIFETIME_SECONDS],
		)->fetch();

		$this->insertScoped([
			'challenge_hash' => hash('sha256', $challenge),
			'purpose'        => $purpose,
			'user_id'        => $userId,
			'expires_at'     => (string) $clock['expires_dt'],
			'created_at'     => (string) $clock['now_dt'],
		]);

		return $challenge;
		}

	/**
	 * True when $challenge was issued in this account for this purpose and
	 * user, has not expired, and has not been used. Either way it cannot
	 * be used again after this call.
	 *
	 * @param 'register'|'login' $purpose
	 */
	public function consume(string $challenge, string $purpose, ?int $userId): bool
		{
		self::guardPurpose($purpose, $userId);

		$hash = hash('sha256', $challenge);

		$ok = $this->scoped(
			'DELETE FROM {T} WHERE {SCOPE} AND challenge_hash = :h AND purpose = :p'
			. ' AND user_id <=> :u AND expires_at > NOW()',
			['h' => $hash, 'p' => $purpose, 'u' => $userId],
		)->rowCount() === 1;

		if (!$ok)
			{
			// Expired, or presented for the wrong purpose or user: spent.
			$this->scoped('DELETE FROM {T} WHERE {SCOPE} AND challenge_hash = :h', ['h' => $hash]);
			}

		return $ok;
		}

	/**
	 * @return int rows deleted
	 */
	public function purgeExpired(): int
		{
		return $this->scoped('DELETE FROM {T} WHERE {SCOPE} AND expires_at <= NOW()')->rowCount();
		}

	private static function guardPurpose(string $purpose, ?int $userId): void
		{
		if ($purpose === 'register' && $userId === null)
			{
			throw new \InvalidArgumentException('A registration challenge needs the user it is for.');
			}

		if ($purpose === 'login' && $userId !== null)
			{
			throw new \InvalidArgumentException('A login challenge belongs to no user.');
			}

		if ($purpose !== 'register' && $purpose !== 'login')
			{
			throw new \InvalidArgumentException('Unknown challenge purpose: ' . $purpose);
			}
		}
	}
