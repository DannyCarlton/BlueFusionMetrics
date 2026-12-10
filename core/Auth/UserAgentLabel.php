<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

/**
 * Shortens a stored User-Agent to "browser on system" for the active-logins
 * list (plan section 6): "Chrome on Windows", "Safari on iPhone".
 *
 * Deliberately rough. A User-Agent is whatever the browser chose to send, so
 * this is a label to help the user recognize their own devices, never a fact
 * the site relies on. The full text stays available beside it.
 *
 * Order matters: many browsers name others in their User-Agent (Edge and
 * Opera say "Chrome", Chrome says "Safari", iPhones say "like Mac OS X",
 * Android says "Linux"), so the more specific names are checked first.
 */
final class UserAgentLabel
	{
	private const BROWSERS = [
		'Edg/'            => 'Edge',
		'EdgA/'           => 'Edge',
		'EdgiOS/'         => 'Edge',
		'OPR/'            => 'Opera',
		'Vivaldi/'        => 'Vivaldi',
		'SamsungBrowser/' => 'Samsung Internet',
		'Firefox/'        => 'Firefox',
		'FxiOS/'          => 'Firefox',
		'CriOS/'          => 'Chrome',
		'Chrome/'         => 'Chrome',
		'Chromium/'       => 'Chromium',
		'Safari/'         => 'Safari',
		'curl/'           => 'curl',
	];

	private const SYSTEMS = [
		'iPhone'    => 'iPhone',
		'iPad'      => 'iPad',
		'Android'   => 'Android',
		'CrOS'      => 'ChromeOS',
		'Windows'   => 'Windows',
		'Macintosh' => 'macOS',
		'Mac OS X'  => 'macOS',
		'Linux'     => 'Linux',
	];

	public static function describe(?string $userAgent): string
		{
		if ($userAgent === null || trim($userAgent) === '')
			{
			return 'Unknown device';
			}

		$browser = self::first($userAgent, self::BROWSERS);
		$system  = self::first($userAgent, self::SYSTEMS);

		return match (true)
			{
			$browser !== null && $system !== null => $browser . ' on ' . $system,
			$browser !== null                     => $browser,
			$system !== null                      => 'Browser on ' . $system,
			default                               => 'Unknown browser',
			};
		}

	/**
	 * @param array<string,string> $table marker => label, most specific first
	 */
	private static function first(string $userAgent, array $table): ?string
		{
		foreach ($table as $marker => $label)
			{
			if (str_contains($userAgent, $marker))
				{
				return $label;
				}
			}

		return null;
		}
	}
