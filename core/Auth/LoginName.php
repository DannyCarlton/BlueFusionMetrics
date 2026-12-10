<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

/**
 * Login names (decision G3a A).
 *
 * Shaped like an email address so people remember them, but they need not be
 * a real mailbox: "danny@family.home" is fine. No mail is ever sent to a login
 * name; that is what users.contact_email is for.
 *
 * One definition, used by the installer, the login form and (C8) the user
 * pages, so "valid" cannot mean different things in different places.
 */
final class LoginName
	{
	/** Matches users.login_name VARCHAR(190). */
	public const MAX_LENGTH = 190;

	/**
	 * Trimmed and lowercased. Always store and compare this form.
	 */
	public static function normalize(string $value): string
		{
		return mb_strtolower(trim($value), 'UTF-8');
		}

	/**
	 * Checks an already-normalized name.
	 *
	 * Local part: 1-64 characters, no spaces, no second @, none of < > " ' \.
	 * Domain: dot-separated labels of a-z, 0-9 and inner hyphens, at least two
	 * labels. Deliberately not FILTER_VALIDATE_EMAIL: that rejects some shapes
	 * people use for made-up names and its rules have changed between PHP
	 * versions.
	 */
	public static function isValid(string $normalized): bool
		{
		if ($normalized === '' || strlen($normalized) > self::MAX_LENGTH)
			{
			return false;
			}

		return preg_match(
			'/^[^\s@<>"\'\\\\]{1,64}@[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/u',
			$normalized
		) === 1;
		}
	}
