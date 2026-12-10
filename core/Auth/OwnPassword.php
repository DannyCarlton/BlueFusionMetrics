<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

/**
 * "Type your own current password again" before a change that matters
 * (C8 Q14 A: Make / Remove Owner; M1 Part 5 step 12: a module's files and
 * tables). One rule, so every such page counts a wrong password the same
 * way:
 *
 *   - a login name that is locked out is refused before the password is
 *     looked at, with the login page's own message;
 *   - a wrong password counts toward the login lockout, as a wrong login
 *     does (LoginThrottle), and may itself start the lockout;
 *   - a right one clears the count.
 *
 * Moved out of PeopleService::checkOwnPassword() in M1 Part 5 step 12, which
 * now calls this.
 */
final class OwnPassword
	{
	/**
	 * Why the password does not prove it is them, in plain words, or null
	 * when it does.
	 */
	public static function problem(
		LoginThrottle $throttle,
		CredentialStore $users,
		int $userId,
		string $loginName,
		string $password,
		?string $clientIp,
	): ?string
		{
		try
			{
			return self::problemHeld($throttle, $users, $userId, $loginName, $password, $clientIp);
			}
		finally
			{
			$throttle->releaseAll();
			}
		}

	/**
	 * The body of problem(), which lets the login name's hold go on every way
	 * out (LoginThrottle::checkAndHold, E2 security review 6c, R-A1).
	 */
	private static function problemHeld(
		LoginThrottle $throttle,
		CredentialStore $users,
		int $userId,
		string $loginName,
		string $password,
		?string $clientIp,
	): ?string
		{
		$locked = $throttle->checkAndHold($loginName);

		if ($locked > 0)
			{
			return LoginService::lockedMessage($locked);
			}

		if ($password === '')
			{
			return 'Type your own current password.';
			}

		$hash = $users->hashFor($userId);

		if ($hash === null || mb_strlen($password, 'UTF-8') > PasswordPolicy::MAXIMUM_LENGTH || !PasswordHasher::verify($password, $hash))
			{
			$throttle->recordFailure($loginName, $clientIp);
			$locked = $throttle->lockedForSeconds($loginName);

			return $locked > 0 ? LoginService::lockedMessage($locked) : 'Your current password is wrong.';
			}

		$throttle->clear($loginName);

		return null;
		}
	}
