<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

/**
 * Password hashing, in one place.
 *
 * Argon2id when PHP was built with it, bcrypt otherwise, both with PHP's own
 * current default costs. The installer, the login page and (step 6) the
 * password page all go through here, so "how passwords are stored" has one
 * answer.
 *
 * needsRehash() lets the login page quietly upgrade a stored hash when the
 * algorithm or its costs change (B1 plan section 5, step 6): the only moment
 * the plain password is available to re-hash is a successful login.
 */
final class PasswordHasher
	{
	/**
	 * @return string|int the algorithm constant password_hash() takes
	 */
	public static function algorithm(): string|int
		{
		return \defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
		}

	public static function hash(string $password): string
		{
		return password_hash($password, self::algorithm());
		}

	/**
	 * A null or empty stored hash (a user with no password yet, e.g. passkey
	 * only) never matches.
	 */
	public static function verify(string $password, ?string $hash): bool
		{
		if ($hash === null || $hash === '')
			{
			return false;
			}

		return password_verify($password, $hash);
		}

	public static function needsRehash(string $hash): bool
		{
		return password_needs_rehash($hash, self::algorithm());
		}
	}
