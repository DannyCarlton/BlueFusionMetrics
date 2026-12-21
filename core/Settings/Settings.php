<?php
declare(strict_types=1);

namespace Bfm\Core\Settings;

use Bfm\Core\Error\Logger;

/**
 * The settings that exist, what each may hold, and its value for this
 * account (C1 P-2 B). Each is declared here with its rule and default; a
 * stored value that breaks the rule is not used: the default is, and the
 * bad value is logged, so a hand-edited row can never break a page.
 *
 * Two kinds (C8 section 3): 'int' (a whole number from min to max) and
 * 'bool' (0 off, 1 on; a tick box on its page). The site's name and time
 * zone live on the accounts row (AccountSettingsService), not here.
 *
 * C8 moved the login values here from config.php's 'auth' block (Q16 A);
 * migration 0015 copied any non-default value in once. Modules add theirs
 * in M1.
 *
 * Machinery (reads only). Changing a setting goes through SettingsService.
 */
final class Settings
	{
	/**
	 * key => [type, min, max, default, label, help]
	 *
	 * @var array<string, array{0:string, 1:int, 2:int, 3:int, 4:string, 5:string}>
	 */
	public const DEFINITIONS = [
		'projects.bin_days' => ['int', 1, 365, 30, 'Days in the bin',
			'How long something deleted stays in the bin before it is removed for good. 1 to 365.'],

		// C4. files.max_mb is capped again at use by PHP's own upload limit
		// (upload_max_filesize, post_max_size), which no setting can raise.
		'files.max_mb' => ['int', 1, 10000, 25, 'Largest file (MB)', // word: a computer file
			'The largest file anyone can upload. This server\'s own limit applies if it is lower.'], // word: a computer file
		'files.site_total_mb' => ['int', 0, 10000000, 0, 'Space for all files (MB)', // word: computer files
			'The most space all uploaded files together may take. 0 means no limit.'], // word: computer files
		'files.links_on' => ['int', 0, 1, 0, 'Links for people without a login',
			'1 lets people make a link that opens one file without logging in. 0 turns it off.'], // word: a computer file, downloaded by link
		'files.link_days' => ['int', 1, 90, 7, 'Days a link works',
			'How long a link for people without a login keeps working. 1 to 90.'],

		// C5 Q14 C: Log\LogRetention removes older entries once a day.
		// Lowering it asks first, with a count (P-3 B: SettingsService).
		'log.keep_days' => ['int', 0, 36500, 0, 'Keep the log for (days)',
			'Entries older than this are removed once a day; they cannot be brought back. Security entries (roles, permissions, sign-in lockouts, settings, people) are always kept. 0 keeps everything.'],

		// C8 Q16 A: the Logins tab. Ranges are tighter than config.php's were
		// (ten years) on purpose: the page must not allow a lockout that
		// never locks. A login keeps the idle limit it started under
		// (sessions.idle_minutes), so lowering one ends no running login.
		'auth.browser_idle_hours' => ['int', 1, 72, 8, '"This session only" ends after (hours unused)',
			'A login made with "This session only" ends when the browser closes, or after this many hours unused.'],
		'auth.fixed_days' => ['int', 1, 90, 7, '"7 days" lasts (days)',
			'A login made with the fixed choice ends this many days after logging in, used or not. The login form names the number.'],
		'auth.allow_indefinite' => ['bool', 0, 1, 1, 'Offer "Stay logged in indefinitely"',
			'When off, the login form does not offer it. Logins already made that way carry on.'],
		'auth.idle_days' => ['int', 1, 90, 7, '"Indefinitely" ends after (days unused)',
			'A login made with "Stay logged in indefinitely" ends after this many days unused.'],
		'auth.lockout_attempts' => ['int', 3, 20, 5, 'Wrong passwords before a lock',
			'This many wrong passwords for one login name, within the minutes below, locks that login name.'],
		'auth.lockout_window_min' => ['int', 5, 1440, 15, 'Counted over (minutes)',
			'Wrong passwords older than this no longer count toward a lock.'],
		'auth.lockout_minutes' => ['int', 3, 1440, 15, 'Locked for (minutes)',
			'How long a locked login name stays locked. An administrator can unlock it sooner.'],
		'auth.reset_link_minutes' => ['int', 15, 1440, 60, 'Password reset link works for (minutes)',
			'How long the link in a "Forgot your password" mail keeps working.'],
		'auth.reset_requests_per_day' => ['int', 1, 20, 5, 'Reset mails per login name per day',
			'The most "Forgot your password" mails one login name can be sent in 24 hours.'],
		'auth.contact_confirm_hours' => ['int', 1, 336, 24, 'Address confirmation link works for (hours)',
			'How long the link that confirms a new contact address keeps working.'],
		'auth.contact_undo_days' => ['int', 1, 30, 7, '"Not you? Undo" link works for (days)',
			'How long the old address can undo a change of contact address.'],
		'auth.invite_days' => ['int', 1, 30, 7, 'Invitation link works for (days)',
			'How long the link in an invitation mail keeps working. "Send again" makes a new one and stops the old.'],

		// UPD Part 2 (UPD-Q2 A): Access > Updates, for an Owner of the first
		// account; only that account's value is read (one copy of the code
		// serves every account).
		'updates.check' => ['bool', 0, 1, 1, 'Look for a new version once a day',
			'The site asks bluefusionmetrics.com once a day whether there is a newer version, and sends nothing about itself.'],
		// UPD Part 6 (UPD-Q1 A): off to start. Read only while updates.check is on.
		'updates.auto' => ['bool', 0, 1, 0, 'Install small fixes by themselves',
			'At night, a version that only fixes things (1.2.1 after 1.2.0) is installed without waiting for an Owner, and the Owners get an email.'],
		];

	/** @var array<string, int> */
	private array $cache = [];

	public function __construct(
		private readonly SettingsStore $store,
		private readonly Logger $logger,
	)
		{
		}

	public function int(string $key): int
		{
		if (isset($this->cache[$key]))
			{
			return $this->cache[$key];
			}

		$def = self::definition($key);
		$raw = $this->store->get($key);

		if ($raw === null)
			{
			return $this->cache[$key] = $def[3];
			}

		$checked = self::check($key, $raw);

		if ($checked === null)
			{
			$this->logger->log('warning', 'Stored setting breaks its rule; the default is used.', ['setting' => $key]);

			return $this->cache[$key] = $def[3];
			}

		return $this->cache[$key] = $checked;
		}

	/**
	 * An on/off setting ('bool'). Same rule as int(): a stored value that
	 * breaks it is not used; the default is, and it is logged.
	 */
	public function bool(string $key): bool
		{
		if (self::definition($key)[0] !== 'bool')
			{
			throw new \LogicException("Setting \"{$key}\" is not on/off.");
			}

		return $this->int($key) === 1;
		}

	public function forget(): void
		{
		$this->cache = [];
		}

	/**
	 * The value $raw stands for, or null when it breaks the setting's rule.
	 */
	public static function check(string $key, string $raw): ?int
		{
		$def = self::definition($key);
		$raw = trim($raw);

		if (preg_match('/\A\d{1,9}\z/', $raw) !== 1)
			{
			return null;
			}

		if ($def[0] === 'bool' && $raw !== '0' && $raw !== '1')
			{
			return null;
			}

		$n = (int) $raw;

		return $n < $def[1] || $n > $def[2] ? null : $n;
		}

	/** @return array{0:string, 1:int, 2:int, 3:int, 4:string, 5:string} */
	public static function definition(string $key): array
		{
		if (!isset(self::DEFINITIONS[$key]))
			{
			throw new \LogicException("No setting \"{$key}\".");
			}

		return self::DEFINITIONS[$key];
		}
	}
