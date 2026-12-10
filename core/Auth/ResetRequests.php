<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

use Bfm\Core\Db\TenantRepository;

/**
 * reset_requests: the password-reset mails sent per login name, for the
 * daily limit (B2 H5a, J4; auth.reset_requests_per_day, default 5).
 *
 * The window is a rolling 24 hours on the database clock. Only requests
 * that led to a mail are recorded; refused ones (unknown name, no confirmed
 * address, over the limit) are not, so the limit cannot be used up by
 * asking for a name that gets no mail.
 *
 * E2 6d (finding 12, Danny's A): the limit counts per name AND requester,
 * so a stranger asking for someone's name cannot use up the person's own
 * allowance: auth.reset_requests_per_day (5) from one requester's network
 * (an IPv4 address, or an IPv6 address's /64, which one home or phone
 * holds), and ALL_PER_DAY (20, or the setting if higher) from all of them
 * together. A request with no address counts as one requester.
 *
 * Separate from login_attempts, whose rows mean "failed password" and drive
 * the lockout: a reset request is not a password guess.
 *
 * Machinery: never placed on Deps. CleanupJob deletes rows older than 24
 * hours for every account (P-4*).
 */
final class ResetRequests extends TenantRepository
	{
	protected function table(): string
		{
		return 'reset_requests';
		}

	/** A name's requests from all requesters together, per 24 hours (finding 12). */
	public const ALL_PER_DAY = 20;

	/** The cap from all requesters for a per-requester $limit: 20, or $limit if higher. */
	public static function allLimit(int $limit): int
		{
		return max(self::ALL_PER_DAY, $limit);
		}

	/**
	 * The requester a limit counts against: an IPv4 address as it is, an
	 * IPv6 address's first 64 bits (one network hands out a whole /64), ''
	 * for none or not an address. An IPv4 address written as IPv6
	 * (::ffff:192.0.2.7) counts as the IPv4 one.
	 */
	public static function requester(?string $ip): string
		{
		if ($ip === null || $ip === '')
			{
			return '';
			}

		$bin = @inet_pton($ip);

		if ($bin === false)
			{
			return '';
			}

		if (strlen($bin) === 16 && substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff")
			{
			return (string) inet_ntop(substr($bin, 12));
			}

		return strlen($bin) === 4 ? (string) inet_ntop($bin) : bin2hex(substr($bin, 0, 8)) . '::/64';
		}

	/**
	 * Whether a new request for $loginName from $ipAddress is over the
	 * daily limit (finding 12): $limit from this requester, or allLimit()
	 * from all requesters together.
	 */
	public function isOverLimit(string $loginName, ?string $ipAddress, int $limit): bool
		{
		$limit = max(1, $limit);
		$rows  = $this->scoped(
			'SELECT ip_address FROM {T} WHERE {SCOPE} AND login_name = :name'
			. ' AND created_at > NOW() - INTERVAL 24 HOUR',
			['name' => $loginName],
		)->fetchAll(\PDO::FETCH_COLUMN);

		if (count($rows) >= self::allLimit($limit))
			{
			return true;
			}

		$me   = self::requester($ipAddress);
		$mine = 0;

		foreach ($rows as $ip)
			{
			if (self::requester($ip === null ? null : (string) $ip) === $me)
				{
				$mine++;
				}
			}

		return $mine >= $limit;
		}

	/** Requests for this (normalized) name in the last 24 hours, from everyone. */
	public function countToday(string $loginName): int
		{
		return (int) $this->scoped(
			'SELECT COUNT(*) FROM {T} WHERE {SCOPE} AND login_name = :name'
			. ' AND created_at > NOW() - INTERVAL 24 HOUR',
			['name' => $loginName],
		)->fetchColumn();
		}

	public function record(string $loginName, ?string $ipAddress): void
		{
		$now = (string) $this->unscoped('SELECT NOW()')->fetchColumn();

		$this->insertScoped([
			'login_name' => mb_substr($loginName, 0, LoginName::MAX_LENGTH, 'UTF-8'),
			'ip_address' => ($ipAddress !== null && filter_var($ipAddress, FILTER_VALIDATE_IP) !== false)
				? $ipAddress
				: null,
			'created_at' => $now,
		]);
		}

	/**
	 * Login names whose daily allowance is used up for someone (finding
	 * 12): $limit or more requests from one requester, or allLimit($limit)
	 * from all of them, in the last 24 hours. For the admin's list (step 9,
	 * J4).
	 *
	 * freesInSeconds: when the requester of the most recent request (or,
	 * at the all-requesters cap, anyone) may ask again without Clear, i.e.
	 * when enough of the oldest requests age out. lastIp: the most recent
	 * request's address. requests: from all requesters.
	 *
	 * One query: the rows of the last 24 hours (CleanupJob keeps the table
	 * to about that), grouped here.
	 *
	 * @return list<array{name:string, requests:int, freesInSeconds:int, lastIp:?string}>
	 */
	public function usedUp(int $limit): array
		{
		$limit = max(1, $limit);
		$all   = self::allLimit($limit);
		$rows  = $this->scoped(
			'SELECT login_name, ip_address, TIMESTAMPDIFF(SECOND, NOW(), created_at + INTERVAL 24 HOUR) AS left_s'
			. ' FROM {T} WHERE {SCOPE} AND created_at > NOW() - INTERVAL 24 HOUR'
			. ' ORDER BY login_name, created_at, id',
		)->fetchAll();

		$byName = [];

		foreach ($rows as $r)
			{
			$byName[(string) $r['login_name']][] = $r;
			}

		$out = [];

		foreach ($byName as $name => $times)
			{
			$last  = $times[count($times) - 1]['ip_address'];
			$last  = $last === null ? null : (string) $last;
			$frees = null;

			if (count($times) >= $all)
				{
				// Oldest first: once row i ages out, count - (i + 1) remain,
				// under the cap from i = count - cap on.
				$frees = (int) $times[count($times) - $all]['left_s'];
				}
			else
				{
				$mine = array_values(array_filter($times, static fn (array $t): bool =>
					self::requester($t['ip_address'] === null ? null : (string) $t['ip_address']) === self::requester($last)));

				if (count($mine) >= $limit)
					{
					$frees = (int) $mine[count($mine) - $limit]['left_s'];
					}
				else
					{
					// Another requester used theirs up, not the latest one.
					$counts = [];

					foreach ($times as $t)
						{
						$k = self::requester($t['ip_address'] === null ? null : (string) $t['ip_address']);
						$counts[$k][] = (int) $t['left_s'];
						}

					foreach ($counts as $lefts)
						{
						if (count($lefts) >= $limit)
							{
							$f     = $lefts[count($lefts) - $limit];
							$frees = $frees === null ? $f : min($frees, $f);
							}
						}
					}
				}

			if ($frees === null)
				{
				continue;
				}

			$out[] = [
				'name'           => $name,
				'requests'       => count($times),
				'freesInSeconds' => max(0, $frees),
				'lastIp'         => $last,
			];
			}

		return $out;
		}

	/**
	 * Forgets a name's requests, so it gets a full allowance again (the
	 * admin's Clear, step 9).
	 *
	 * @return int rows deleted
	 */
	public function clear(string $loginName): int
		{
		return $this->scoped(
			'DELETE FROM {T} WHERE {SCOPE} AND login_name = :name',
			['name' => $loginName],
		)->rowCount();
		}
	}
