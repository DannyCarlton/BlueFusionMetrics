<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

/**
 * The login and session settings (B1 plan section 3, decision G2 A / P-6 A),
 * and the emailed-link settings (B2 plan section 3: I3, H5a, J4).
 *
 * C8 (Q16 A): the site reads these from the account's settings, set on the
 * Logins tab (fromSettings()). config.php's 'auth' block is no longer read
 * by the site; migration 0015 copied any non-default value into settings
 * once. fromConfig() stays for the self-tests, which build a config with
 * known values, and keeps refusing an unusable value by name.
 *
 * invite_days (C8 Q2 A) is new with the settings; fromConfig() gives its
 * default.
 */
final class AuthConfig
	{
	private const DEFAULTS = [
		'browser_idle_hours' => 8,     // "This session only": idle limit
		'fixed_days'         => 7,     // "7 days": hard limit
		'idle_days'          => 7,     // "Indefinitely": idle limit
		'lockout_attempts'   => 5,     // failures per login name ...
		'lockout_window_min' => 15,    // ... within this many minutes ...
		'lockout_minutes'    => 15,    // ... lock that name for this long

		// B2 (I3, H5a, J4).
		'reset_link_minutes'     => 60,   // a password-reset link lives this long
		'contact_confirm_hours'  => 24,   // a contact-confirmation link
		'contact_undo_days'      => 7,    // the "Not you? Undo" link
		'reset_requests_per_day' => 5,    // reset mails per login name per 24 hours
	];

	// Upper bounds keep a typo (fixed_days => 70000) from producing a date
	// MySQL cannot store. Ten years is far past any sensible setting.
	private const MAXIMUMS = [
		'browser_idle_hours' => 24 * 365,
		'fixed_days'         => 3650,
		'idle_days'          => 3650,
		'lockout_attempts'   => 1000,
		'lockout_window_min' => 60 * 24 * 30,
		'lockout_minutes'    => 60 * 24 * 30,

		'reset_link_minutes'     => 60 * 24,
		'contact_confirm_hours'  => 24 * 14,
		'contact_undo_days'      => 30,
		'reset_requests_per_day' => 100,
	];

	private function __construct(
		public readonly int $browserIdleHours,
		public readonly int $fixedDays,
		public readonly int $idleDays,
		public readonly bool $allowIndefinite,
		public readonly int $lockoutAttempts,
		public readonly int $lockoutWindowMin,
		public readonly int $lockoutMinutes,
		public readonly int $resetLinkMinutes = 60,
		public readonly int $contactConfirmHours = 24,
		public readonly int $contactUndoDays = 7,
		public readonly int $resetRequestsPerDay = 5,
		public readonly int $inviteDays = 7,
	)
		{
		}

	/**
	 * The account's values (C8 Q16 A). Settings applies each setting's rule:
	 * a stored value that breaks it reads as the default and is logged, so a
	 * hand-edited row never stops the site. Needs the account bound.
	 */
	public static function fromSettings(\Bfm\Core\Settings\Settings $s): self
		{
		return new self(
			$s->int('auth.browser_idle_hours'),
			$s->int('auth.fixed_days'),
			$s->int('auth.idle_days'),
			$s->bool('auth.allow_indefinite'),
			$s->int('auth.lockout_attempts'),
			$s->int('auth.lockout_window_min'),
			$s->int('auth.lockout_minutes'),
			$s->int('auth.reset_link_minutes'),
			$s->int('auth.contact_confirm_hours'),
			$s->int('auth.contact_undo_days'),
			$s->int('auth.reset_requests_per_day'),
			$s->int('auth.invite_days'),
		);
		}

	/**
	 * Whether config.php still holds an 'auth' block with anything in it
	 * (the boot warns, at most once a day: nobody should edit it and wonder
	 * why nothing changes).
	 *
	 * @param array<string,mixed> $config
	 */
	public static function configBlockPresent(array $config): bool
		{
		return isset($config['auth']) && $config['auth'] !== [];
		}

	/**
	 * @param array<string,mixed> $config the whole loaded config.php
	 */
	public static function fromConfig(array $config): self
		{
		$auth = $config['auth'] ?? [];

		if (!\is_array($auth))
			{
			throw new \RuntimeException("config.php: 'auth' must be an array.");
			}

		$int = static function (string $key) use ($auth): int
			{
			if (!\array_key_exists($key, $auth))
				{
				return self::DEFAULTS[$key];
				}

			$v = $auth[$key];

			if (!\is_int($v) || $v < 1 || $v > self::MAXIMUMS[$key])
				{
				throw new \RuntimeException(sprintf(
					"config.php: 'auth' => '%s' must be a whole number from 1 to %d.",
					$key,
					self::MAXIMUMS[$key],
				));
				}

			return $v;
			};

		$allow = $auth['allow_indefinite'] ?? true;

		if (!\is_bool($allow))
			{
			throw new \RuntimeException(
				"config.php: 'auth' => 'allow_indefinite' must be true or false."
			);
			}

		return new self(
			$int('browser_idle_hours'),
			$int('fixed_days'),
			$int('idle_days'),
			$allow,
			$int('lockout_attempts'),
			$int('lockout_window_min'),
			$int('lockout_minutes'),
			$int('reset_link_minutes'),
			$int('contact_confirm_hours'),
			$int('contact_undo_days'),
			$int('reset_requests_per_day'),
		);
		}
	}
