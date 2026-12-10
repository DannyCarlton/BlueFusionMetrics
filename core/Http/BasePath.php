<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

use RuntimeException;

/**
 * The folder the site is installed in, as a URL path (Q-S2 A, 2026-09-25).
 *
 *   app.url http://example.com          ->  ''
 *   app.url http://example.com/pm       ->  '/pm'
 *   app.url http://host/installtest/    ->  '/installtest'
 *
 * The rule the whole site follows: inside the application every address is
 * written as if the site sat at the top of its host ("/login",
 * "/account/sessions"). Routes, redirects in page code, ?return= values and
 * JSON "redirect" fields all use that form. The folder is added only on the
 * way out, in three places:
 *
 *   templates   every address starts with {{ $base }} (a value the engine
 *               shares with every template); bin/template-check.php fails a
 *               template that writes a bare "/..." address
 *   redirects   Kernel adds it to the Location header of every response;
 *               ErrorHandler to the Location of a redirecting HttpException
 *   scripts     passkey.js adds it (from <meta name="bfm-base">) to the
 *               "redirect" a JSON answer names
 *
 * Mail links are built from app.url itself, which already holds the folder.
 * Incoming requests have the folder removed by Request (from SCRIPT_NAME),
 * so routes never see it.
 *
 * The folder comes from app.url, never from the request. A folder with
 * characters other than letters, digits and . _ ~ - (spaces, quotes, "%")
 * is refused at boot: it goes into HTML attributes and headers unescaped
 * by design, so it must be plain.
 */
final class BasePath
	{
	/**
	 * @throws RuntimeException for a folder with other characters, or "." / ".." parts
	 */
	public static function fromAppUrl(string $appUrl): string
		{
		$path = parse_url($appUrl, PHP_URL_PATH);
		$path = is_string($path) ? rtrim($path, '/') : '';

		if ($path === '')
			{
			return '';
			}

		if (preg_match('~\A(?:/[A-Za-z0-9._\~-]+)+\z~', $path) !== 1
			|| preg_match('~/\.{1,2}(?:/|\z)~', $path) === 1
		)
			{
			throw new RuntimeException(
				"config.php: 'app' => 'url': the folder part (\"" . self::shown($path) . "\") may contain only"
				. ' letters, digits and . _ ~ - between slashes.'
			);
			}

		return $path;
		}

	/**
	 * The same, but '' instead of an exception. For the error handler, which
	 * is built before anything can report a bad config (index.php checks
	 * app.url with fromAppUrl() right after, and stops the boot there).
	 */
	public static function fromAppUrlOrRoot(string $appUrl): string
		{
		try
			{
			return self::fromAppUrl($appUrl);
			}
		catch (RuntimeException)
			{
			return '';
			}
		}

	/**
	 * Adds the folder to a site address ("/login" -> "/pm/login"). Anything
	 * that is not a site address ("//host", "https://...", "") is returned
	 * unchanged: it is not this function's job to judge it, and the redirect
	 * guard has already refused such values in a Location.
	 */
	public static function prefix(string $base, string $location): string
		{
		if ($base === '' || !str_starts_with($location, '/') || str_starts_with($location, '//'))
			{
			return $location;
			}

		return $base . $location;
		}

	/** Control characters removed, for an error message. */
	private static function shown(string $path): string
		{
		return (string) preg_replace('/[\x00-\x1F\x7F]/', '?', mb_substr($path, 0, 80, 'UTF-8'));
		}
	}
