<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

use Bfm\Core\Db\TenantRepository;

/**
 * The browsers each person has logged in from (C8 Q17 A, plan section 8),
 * for the new-browser warning.
 *
 * A browser is known by a cookie of its own (cookieName()): 32 random bytes
 * as 64 hex, HttpOnly, SameSite=Lax, two years, __Host- on HTTPS like the
 * login cookie. The table holds only the SHA-256 of the value, never the
 * value, so a copy of the database cannot be used to pose as a known
 * browser. The cookie is read only at login and used for nothing else.
 *
 * seenAtLogin() answers, for one person and one browser:
 *   - seen within DAYS days: last_seen_at stamped, no warning;
 *   - otherwise the row is written (or a stale one brought back), and the
 *     warning is due only when the person has some other row: the first
 *     login anyone makes after C8 goes live, and a new person's first
 *     login, are recorded without a warning (Q17 A).
 *
 * Old rows: CleanupJob deletes rows not seen for DAYS days, every account
 * at once (purgeStale()).
 *
 * Machinery: NewBrowserCheck holds it; never on Deps.
 */
final class KnownBrowsers extends TenantRepository
	{
	/** A browser not seen for this long is new again (Q17 A). */
	public const DAYS = 90;

	/** How long the browser cookie lives. */
	public const COOKIE_DAYS = 730;

	public const COOKIE = 'bfm_browser';

	private const VALUE_PATTERN = '/\A[0-9a-f]{64}\z/';

	protected function table(): string
		{
		return 'known_browsers';
		}

	/** Per installation, as the login cookies (AuthCookies). */
	public static function cookieName(bool $secure): string
		{
		return ($secure ? '__Host-' : '') . self::COOKIE . '_' . AuthCookies::installId();
		}

	/** A value from the cookie that could have been made here; anything else is no cookie. */
	public static function isValidValue(?string $value): bool
		{
		return $value !== null && preg_match(self::VALUE_PATTERN, $value) === 1;
		}

	public static function newValue(): string
		{
		return bin2hex(random_bytes(32));
		}

	/**
	 * Records a login by $userId from the browser whose cookie holds $value
	 * (already checked with isValidValue(); the caller makes a new one when
	 * there was none).
	 *
	 * @return bool whether the new-browser warning is due
	 */
	public function seenAtLogin(int $userId, string $value): bool
		{
		if (!self::isValidValue($value))
			{
			throw new \InvalidArgumentException('KnownBrowsers: not a browser cookie value.');
			}

		$hash = hash('sha256', $value);

		$fresh = $this->scoped(
			'SELECT (last_seen_at >= NOW() - INTERVAL ' . self::DAYS . ' DAY) FROM {T}'
			. ' WHERE {SCOPE} AND user_id = :u AND browser_hash = :h',
			['u' => $userId, 'h' => $hash],
		)->fetchColumn();

		if ($fresh !== false && (int) $fresh === 1)
			{
			$this->scoped(
				'UPDATE {T} SET last_seen_at = NOW() WHERE {SCOPE} AND user_id = :u AND browser_hash = :h',
				['u' => $userId, 'h' => $hash],
			);

			return false;
			}

		$others = (int) $this->scoped(
			'SELECT COUNT(*) FROM {T} WHERE {SCOPE} AND user_id = :u AND browser_hash <> :h',
			['u' => $userId, 'h' => $hash],
		)->fetchColumn();

		// A stale row (not seen for DAYS days, not yet swept) starts again.
		// The account is the bound tenant's (never from outside); the user
		// must be in it, or nothing is written.
		$aid = $this->tenant->accountId();

		$this->pdo->prepare(
			'INSERT INTO `known_browsers` (account_id, user_id, browser_hash, first_seen_at, last_seen_at)'
			. ' SELECT :a, u.id, :h, NOW(), NOW() FROM users u WHERE u.id = :u AND u.account_id = :a2'
			. ' ON DUPLICATE KEY UPDATE first_seen_at = NOW(), last_seen_at = NOW()'
		)->execute(['a' => $aid, 'h' => $hash, 'u' => $userId, 'a2' => $aid]);

		return $others > 0;
		}

	/** How many browsers are recorded for one person (tests, the person's page). */
	public function countFor(int $userId): int
		{
		return (int) $this->scoped('SELECT COUNT(*) FROM {T} WHERE {SCOPE} AND user_id = :u', ['u' => $userId])->fetchColumn();
		}

	/** Remove personal details (section 7): every browser of one person. */
	public function forget(int $userId): int
		{
		return $this->scoped('DELETE FROM {T} WHERE {SCOPE} AND user_id = :u', ['u' => $userId])->rowCount();
		}

	/**
	 * CleanupJob: rows not seen for DAYS days, in every account (the job
	 * sweeps all accounts at once; nothing here comes from a page).
	 */
	public static function purgeStale(\PDO $pdo): int
		{
		return (int) $pdo->exec('DELETE FROM `known_browsers` WHERE `last_seen_at` < NOW() - INTERVAL ' . self::DAYS . ' DAY');
		}
	}
