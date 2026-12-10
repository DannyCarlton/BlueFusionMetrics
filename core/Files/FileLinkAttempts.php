<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\TenantRepository;
use PDO;

/**
 * file_link_attempts: no-login link codes that matched no link, per
 * network address (C4 §7: "the same rate limiting as login attempts";
 * migration 0010).
 *
 * The same rule and numbers as the login lockout (Auth\LoginThrottle,
 * AuthConfig, defaults 5 / 15 / 15): an address is locked when it has
 * lockout_attempts wrong codes within lockout_window_min of its most
 * recent one, for lockout_minutes from that most recent one. While
 * locked, every link from that address is refused before its code is
 * looked at (FileLinkService::open()), so nothing is recorded and the
 * lock ends on time.
 *
 * Only codes that match no link count. A code that matches an expired or
 * withdrawn link proves it was given out once; counting those would lock
 * out people opening an old link, and stops no guessing.
 *
 * The address is the request's REMOTE_ADDR (Request::clientIp(), never a
 * forwarded header). Everyone behind one shared address (a school, an
 * office, a proxy in front of the site) shares one count.
 *
 * One clock: every time here is the database's. Machinery: never on Deps.
 */
final class FileLinkAttempts extends TenantRepository
	{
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
		return 'file_link_attempts';
		}

	/** Seconds until the address may try again; 0 when it is not locked. */
	public function lockedForSeconds(string $ip): int
		{
		$rows = $this->scoped(
			'SELECT UNIX_TIMESTAMP(created_at) AS t, UNIX_TIMESTAMP() AS now_unix FROM {T}'
			. ' WHERE {SCOPE} AND ip_address = :ip AND created_at >= DATE_SUB(NOW(), INTERVAL :m MINUTE)',
			['ip' => self::address($ip), 'm' => $this->horizonMinutes()],
		)->fetchAll();

		if ($rows === [])
			{
			return 0;
			}

		$times = array_map(static fn (array $r): int => (int) $r['t'], $rows);
		$now   = (int) $rows[0]['now_unix'];
		$last  = max($times);
		$from  = $last - $this->auth->lockoutWindowMin * 60;
		$count = count(array_filter($times, static fn (int $t): bool => $t > $from));
		$left  = $last + $this->auth->lockoutMinutes * 60 - $now;

		return ($left > 0 && $count >= $this->auth->lockoutAttempts) ? $left : 0;
		}

	/** Records one code that matched no link, and drops rows too old to matter. */
	public function recordFailure(string $ip): void
		{
		$now = (string) $this->unscoped('SELECT NOW()')->fetchColumn();

		$this->insertScoped([
			'ip_address' => self::address($ip),
			'created_at' => $now,
			]);

		$this->scoped(
			'DELETE FROM {T} WHERE {SCOPE} AND created_at < DATE_SUB(NOW(), INTERVAL :m MINUTE)',
			['m' => max(24 * 60, $this->horizonMinutes())],
			);
		}

	/** An address as stored: a valid IPv4 or IPv6 address, else ''. */
	public static function address(string $ip): string
		{
		return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '';
		}

	/** How far back a wrong code can still matter (as LoginThrottle). */
	private function horizonMinutes(): int
		{
		return $this->auth->lockoutWindowMin + $this->auth->lockoutMinutes;
		}
	}
