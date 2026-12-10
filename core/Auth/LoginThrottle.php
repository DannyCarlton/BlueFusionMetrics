<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\TenantRepository;
use PDO;

/**
 * Login lockout, per login name (P-8b C, P-8d A).
 *
 * Not middleware (B1 plan section 1): the login name is known only inside the
 * login page, after reading the form.
 *
 * The rule, with the defaults (5 / 15 / 15):
 *
 *   A login name is locked when it has lockout_attempts failures within
 *   lockout_window_min of its most recent failure. The lock lasts
 *   lockout_minutes from that most recent failure.
 *
 * The rule lives in one place, remaining(). lockedForSeconds() (one name, for
 * the login and password pages) and lockedNames() (every name, for the admin
 * "Locked-out users" page) both fetch failure times and hand them to it, so
 * the list can never disagree with what the login page enforces.
 *
 * While locked, attempts are refused before the password is looked at, and
 * are NOT recorded. Recording them would let anyone keep a name locked for
 * ever by trying every few minutes; not recording them means the most recent
 * failure is always the one that set the lock, so the lock ends on time.
 *
 * One clock: every time here is the database's, never PHP's time().
 *
 * Failures only: a successful login deletes that name's rows (clear()), and
 * an admin's "Unlock" does the same.
 *
 * C6 (section 9): when a recorded failure is the one that sets a lock, the
 * onLockout() callback runs once (services.php wires it to
 * SecurityNotices::lockedOut()). Attempts while locked are not recorded,
 * so a lock is reported once, never per attempt.
 */
final class LoginThrottle extends TenantRepository
	{
	/** @var (\Closure(string, ?string, int):void)|null */
	private ?\Closure $onLockout = null;

	/** Seconds a check waits for another check of the same name to finish (checkAndHold). */
	public const HOLD_WAIT = 10;

	/** @var array<string,true> names this request holds (checkAndHold), until recordFailure() or clear() */
	private array $held = [];

	public function __construct(
		PDO $pdo,
		TenantContext $tenant,
		private readonly AuthConfig $auth,
	)
		{
		parent::__construct($pdo, $tenant);
		}

	/**
	 * What to do when a failure sets a lock: called with the login name,
	 * the address the failure came from, and the lock's minutes. It must
	 * not throw (the caller is in the middle of refusing a login).
	 *
	 * @param \Closure(string, ?string, int):void $fn
	 */
	public function onLockout(\Closure $fn): void
		{
		$this->onLockout = $fn;
		}

	protected function table(): string
		{
		return 'login_attempts';
		}

	/**
	 * Seconds until the name may try again; 0 when it is not locked.
	 * $loginName must already be normalized.
	 */
	public function lockedForSeconds(string $loginName): int
		{
		$rows = $this->scoped(
			'SELECT UNIX_TIMESTAMP(created_at) AS t, UNIX_TIMESTAMP() AS now_unix FROM {T}'
			. ' WHERE {SCOPE} AND login_name = :name'
			. ' AND created_at >= DATE_SUB(NOW(), INTERVAL :m MINUTE)',
			['name' => $loginName, 'm' => $this->horizonMinutes()],
		)->fetchAll();

		if ($rows === [])
			{
			return 0;
			}

		return $this->remaining(
			array_map(static fn (array $r): int => (int) $r['t'], $rows),
			(int) $rows[0]['now_unix'],
		)['seconds'];
		}

	/**
	 * lockedForSeconds() for a check that will look at a password, holding the
	 * name until the check's recordFailure() or clear(), or the caller's
	 * releaseAll() in a finally. Without the hold, many
	 * tries sent at once all read the name as unlocked before any failure was
	 * recorded, so far more than lockout_attempts passwords were looked at
	 * (E2 security review 6c, R-A1). Every check of a password against a login
	 * name (login, own password, contact address, passkey) starts here.
	 *
	 * Another check of the same name waits up to HOLD_WAIT seconds; past that
	 * the name is answered as locked for a minute, without a record.
	 */
	public function checkAndHold(string $loginName, int $wait = self::HOLD_WAIT): int
		{
		if (!isset($this->held[$loginName]))
			{
			$got = $this->unscoped('SELECT GET_LOCK(:k, :w)', ['k' => $this->holdKey($loginName), 'w' => $wait])
				->fetchColumn();

			if ($got !== null && (int) $got !== 1)
				{
				return 60;
				}

			$this->held[$loginName] = true;
			}

		return $this->lockedForSeconds($loginName);
		}

	/**
	 * The lock's name: at most 64 characters, one per account and login name.
	 */
	public function holdKey(string $loginName): string
		{
		return 'bfm-login-' . $this->tenant->accountId() . '-' . md5($loginName);
		}

	private function release(string $loginName): void
		{
		if (isset($this->held[$loginName]))
			{
			unset($this->held[$loginName]);
			$this->unscoped('SELECT RELEASE_LOCK(:k)', ['k' => $this->holdKey($loginName)])->fetchColumn();
			}
		}

	/**
	 * Lets go every name this request holds: each caller of checkAndHold()
	 * calls it in a finally, so a way out that neither records nor clears
	 * (a switched-off person, an empty password, a policy refusal) never
	 * keeps a name held past its check.
	 */
	public function releaseAll(): void
		{
		foreach (array_keys($this->held) as $name)
			{
			$this->release((string) $name);
			}
		}

	/**
	 * Every login name in this account that is locked right now, for the
	 * admin "Locked-out users" page. One query; the index on
	 * (account_id, login_name, created_at) serves both the filter and the order.
	 *
	 * @return list<array{name:string, failures:int, seconds:int, lastIp:?string}>
	 *         sorted by name
	 */
	public function lockedNames(): array
		{
		$rows = $this->scoped(
			'SELECT login_name, ip_address, UNIX_TIMESTAMP(created_at) AS t, UNIX_TIMESTAMP() AS now_unix'
			. ' FROM {T} WHERE {SCOPE} AND created_at >= DATE_SUB(NOW(), INTERVAL :m MINUTE)'
			. ' ORDER BY login_name, created_at',
			['m' => $this->horizonMinutes()],
		)->fetchAll();

		/** @var array<string, array{times:list<int>, lastIp:?string}> $byName */
		$byName  = [];
		$nowUnix = 0;

		foreach ($rows as $r)
			{
			$name = (string) $r['login_name'];
			$byName[$name]['times'][] = (int) $r['t'];
			// Rows arrive oldest first, so the last one seen is the latest.
			$byName[$name]['lastIp'] = $r['ip_address'] === null ? null : (string) $r['ip_address'];
			$nowUnix = (int) $r['now_unix'];
			}

		$locked = [];

		foreach ($byName as $name => $info)
			{
			$state = $this->remaining($info['times'], $nowUnix);

			if ($state['seconds'] > 0)
				{
				$locked[] = [
					'name'     => (string) $name,
					'failures' => $state['counted'],
					'seconds'  => $state['seconds'],
					'lastIp'   => $info['lastIp'],
				];
				}
			}

		return $locked;
		}

	/**
	 * Records one failed attempt. $loginName is the normalized name as typed,
	 * whether or not a user has it (an unknown name counts too).
	 */
	public function recordFailure(string $loginName, ?string $ipAddress): void
		{
		// The insert helper takes values, not SQL; read the database clock
		// first so created_at is on the same clock as every comparison.
		$now = (string) $this->unscoped('SELECT NOW()')->fetchColumn();

		$this->insertScoped([
			'login_name' => mb_substr($loginName, 0, LoginName::MAX_LENGTH, 'UTF-8'),
			'ip_address' => ($ipAddress !== null && filter_var($ipAddress, FILTER_VALIDATE_IP) !== false)
				? $ipAddress
				: null,
			'created_at' => $now,
		]);

		if ($this->onLockout !== null && $this->lockedForSeconds($loginName) > 0)
			{
			($this->onLockout)($loginName, $ipAddress, $this->auth->lockoutMinutes);
			}

		$this->release($loginName);
		}

	/**
	 * Forgets a name's failures: after a successful login, a password change,
	 * or an admin's unlock.
	 *
	 * @return int rows deleted
	 */
	public function clear(string $loginName): int
		{
		$count = $this->scoped(
			'DELETE FROM {T} WHERE {SCOPE} AND login_name = :name',
			['name' => $loginName],
		)->rowCount();

		$this->release($loginName);

		return $count;
		}

	/**
	 * Deletes failures too old to matter: older than a day, or than the
	 * window plus the lock if those are set longer. No cron on shared
	 * hosting, so the login page calls this after each successful login.
	 *
	 * @return int rows deleted
	 */
	public function purgeOld(): int
		{
		$minutes = max(24 * 60, $this->horizonMinutes());

		return $this->scoped(
			'DELETE FROM {T} WHERE {SCOPE} AND created_at < DATE_SUB(NOW(), INTERVAL :m MINUTE)',
			['m' => $minutes],
		)->rowCount();
		}

	// ----------------------------------------------------------------- rule

	/**
	 * How far back a failure can still matter. A locked name's most recent
	 * failure is at most lockout_minutes old, and the failures counted with
	 * it are at most lockout_window_min older than that.
	 */
	private function horizonMinutes(): int
		{
		return $this->auth->lockoutWindowMin + $this->auth->lockoutMinutes;
		}

	/**
	 * THE lockout rule. $times are one name's failure times (Unix seconds,
	 * database clock); $nowUnix is the database's now from the same query.
	 *
	 * @param list<int> $times
	 * @return array{seconds:int, counted:int} seconds locked (0 = not locked)
	 *         and the failures counted within the window
	 */
	private function remaining(array $times, int $nowUnix): array
		{
		if ($times === [])
			{
			return ['seconds' => 0, 'counted' => 0];
			}

		$last      = max($times);
		$from      = $last - $this->auth->lockoutWindowMin * 60;
		$counted   = \count(array_filter($times, static fn (int $t): bool => $t > $from));
		$remaining = $last + $this->auth->lockoutMinutes * 60 - $nowUnix;

		if ($remaining <= 0 || $counted < $this->auth->lockoutAttempts)
			{
			return ['seconds' => 0, 'counted' => $counted];
			}

		return ['seconds' => $remaining, 'counted' => $counted];
		}
	}
