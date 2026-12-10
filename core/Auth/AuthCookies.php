<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

use LogicException;
use RuntimeException;

/**
 * Names and options of the two login cookies, in one place.
 *
 * The session middleware reads and refreshes the session cookie; the login,
 * logout and password pages set and clear it. They must all agree on name,
 * path and flags, or a browser keeps two cookies and the "clear" misses the
 * one that matters.
 *
 *   bfm_session_<id>  the login token (64 hex; the database holds its SHA-256)
 *   bfm_guest_<id>    logged-out form secret (64 hex), for the login form's CSRF
 *
 * <id> is app.install_id (B2, P-7 / P-7a B): a random id the installer makes
 * and writes to config.php. Several installations on one host name (a
 * subfolder install beside the main one, as with L830's installtest copy)
 * then never read or overwrite each other's cookies, while every cookie
 * keeps Path=/ (which __Host- requires). The id is not a secret: it only
 * keeps names apart. Changing it logs everyone out once.
 *
 * configure() is called once per process, from config.php, before any name
 * is asked for (index.php; each self-test at its start). Asking for a name
 * first is a bug and throws: a silent fallback to the old shared names
 * would bring the clash back without anyone noticing.
 *
 * On HTTPS both carry the __Host- prefix: the browser then refuses the cookie
 * unless it is Secure, Path=/ and has no Domain, so a sibling subdomain cannot
 * plant or overwrite it. "HTTPS" means app.url's scheme (Request::isSecure),
 * never the request's own forgeable signals.
 *
 * Both are HttpOnly (scripts cannot read them) and SameSite=Lax (Q7 A). The
 * guest cookie is a browser-session cookie: it only has to outlive one visit
 * to the login form.
 */
final class AuthCookies
	{
	public const SESSION = 'bfm_session';
	public const GUEST   = 'bfm_guest';

	/** Lower-case letters and digits, 8 to 32: safe in a cookie name as it is. */
	public const INSTALL_ID_PATTERN = '/\A[a-z0-9]{8,32}\z/';

	private static ?string $installId = null;

	/**
	 * Reads app.install_id from the loaded config.php. A missing or unusable
	 * value stops the boot with a message naming it.
	 *
	 * @param array<string,mixed> $config
	 */
	public static function configure(array $config): void
		{
		$app = $config['app'] ?? null;
		$id  = is_array($app) ? ($app['install_id'] ?? null) : null;

		if ($id === null)
			{
			throw new RuntimeException(
				"config.php: 'app' => 'install_id' is missing. Add one: 8 to 32 lower-case"
				. " letters and digits, different for each installation on this host,"
				. " e.g. 'install_id' => '" . self::newInstallId() . "'."
			);
			}

		if (!is_string($id) || !self::isValidInstallId($id))
			{
			throw new RuntimeException(
				"config.php: 'app' => 'install_id' must be 8 to 32 lower-case letters and digits."
			);
			}

		self::$installId = $id;
		}

	public static function isValidInstallId(string $id): bool
		{
		return preg_match(self::INSTALL_ID_PATTERN, $id) === 1;
		}

	/** A fresh random id (12 hex characters): the installer's, and the hint above. */
	public static function newInstallId(): string
		{
		return bin2hex(random_bytes(6));
		}

	public static function installId(): string
		{
		if (self::$installId === null)
			{
			throw new LogicException('AuthCookies::configure() has not been called: cookie names are unknown.');
			}

		return self::$installId;
		}

	public static function sessionName(bool $secure): string
		{
		return ($secure ? '__Host-' : '') . self::SESSION . '_' . self::installId();
		}

	public static function guestName(bool $secure): string
		{
		return ($secure ? '__Host-' : '') . self::GUEST . '_' . self::installId();
		}

	/**
	 * Options for Response::withCookie().
	 *
	 * @param int $expires Unix time, or 0 for "until the browser closes"
	 * @return array<string,mixed>
	 */
	public static function options(bool $secure, int $expires = 0): array
		{
		return [
			'expires'  => $expires,
			'path'     => '/',
			'secure'   => $secure,
			'httponly' => true,
			'samesite' => 'Lax',
		];
		}

	/**
	 * Options for Response::withoutCookie(). Path and secure must match the
	 * ones the cookie was set with, or the browser keeps the original.
	 *
	 * @return array<string,mixed>
	 */
	public static function removal(bool $secure): array
		{
		return [
			'path'     => '/',
			'secure'   => $secure,
			'samesite' => 'Lax',
		];
		}
	}
