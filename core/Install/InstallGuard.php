<?php
declare(strict_types=1);

namespace Bfm\Core\Install;

/**
 * Gates the web installer.
 *
 * The threat is straightforward: install.php can create and populate a database
 * and write config/config.php. Anyone who reaches it before the legitimate owner
 * does can point the install at their own database, or simply create the first
 * admin account. ProjectPier shipped a web installer with no gate at all.
 *
 * Two defenses:
 *
 * 1. A proof-of-filesystem-access token. On first visit the installer writes a
 *    random token to storage/install-token.txt. To proceed you must read that
 *    file off the server and paste the value back. A remote visitor with only
 *    HTTP access cannot read it.
 *
 *    The one-file setup (setup/, 1.3.0) has already proved as much: whoever
 *    runs it put it on the server. It makes the token itself and hands it over
 *    with one button, so the person never sees it. The installer takes it the
 *    same way: verify(), whoever sends it.
 *
 *    Once proved, this browser keeps a cookie made from the token for a day.
 *    Making a database takes longer than many hosts keep a PHP session, and
 *    nobody should have to find the token again because of that. The cookie
 *    is worth nothing once the token is gone (lock()).
 *
 * 2. A lock file written once install completes. After that the installer
 *    refuses to run at all until an operator deletes the lock by hand.
 */
final class InstallGuard
	{
	private const TOKEN_FILE = '/storage/install-token.txt';
	private const LOCK_FILE  = '/config/installed.lock';
	private const SESSION_KEY = 'bfm_install_authorized';

	public function __construct(
		private readonly string $basePath,
	)
		{
		}

	// ------------------------------------------------------------------ lock

	public function isInstalled(): bool
		{
		return is_file($this->basePath . self::LOCK_FILE);
		}

	/** False when the lock could not be written: then the token stays, and the installer is still open to its owner. */
	public function lock(): bool
		{
		$ok = @file_put_contents(
			$this->basePath . self::LOCK_FILE,
			"Installed " . gmdate('c') . "\n"
			. "Delete this file to permit the web installer to run again.\n"
		);

		if ($ok === false)
			{
			return false;
			}

		// The token has served its purpose; leaving it on disk is pointless risk.
		$token = $this->basePath . self::TOKEN_FILE;
		if (is_file($token))
			{
			@unlink($token);
			}

		if (isset($_COOKIE[$this->cookie()]) && !headers_sent())
			{
			setcookie($this->cookie(), '', ['expires' => 1] + $this->cookieRules());
			}

		return true;
		}

	// ----------------------------------------------------------------- token

	/**
	 * Creates the token file if absent. Returns the path for display.
	 */
	public function ensureToken(): string
		{
		$path = $this->basePath . self::TOKEN_FILE;

		if (!is_file($path))
			{
			$token = bin2hex(random_bytes(24));

			// Closed to everyone else on the host from its first byte: on a shared
			// one another customer could be watching for it.
			$mask = umask(0077);

			try
				{
				$ok = file_put_contents($path, $token . "\n") !== false;
				}
			finally
				{
				umask($mask);
				}

			if (!$ok)
				{
				throw new \RuntimeException(
					'Could not write ' . self::TOKEN_FILE . '. The storage directory '
					. 'must be writable by the web server for the installer to run.'
				);
				}
			@chmod($path, 0600);
			}

		// Shown to the owner to open by hand: one kind of slash, the
		// system's own. Windows Explorer refuses a path mixing \ and /.
		return str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
		}

	public function verify(string $supplied): bool
		{
		$path = $this->basePath . self::TOKEN_FILE;

		if (!is_file($path))
			{
			return false;
			}

		$expected = trim((string) file_get_contents($path));
		$supplied = trim($supplied);

		if ($expected === '' || $supplied === '')
			{
			return false;
			}

		// Constant-time. The token is short-lived but it is still a secret.
		return hash_equals($expected, $supplied);
		}

	// --------------------------------------------------------------- session

	public function authorize(): void
		{
		// A new session id once the token is proved (E2 6b finding 4): an id
		// planted before this point (strict mode refuses only made-up ones)
		// must not carry the "confirmed" mark to whoever planted it.
		if (session_status() === PHP_SESSION_ACTIVE)
			{
			session_regenerate_id(true);
			}

		$_SESSION[self::SESSION_KEY] = true;
		}

	public function isAuthorized(): bool
		{
		if (($_SESSION[self::SESSION_KEY] ?? false) === true)
			{
			return true;
			}

		$sent = $_COOKIE[$this->cookie()] ?? null;
		$want = $this->cookieValue();

		if (!is_string($sent) || $want === null || !hash_equals($want, $sent))
			{
			return false;
			}

		$this->authorize();

		return true;
		}

	// ---------------------------------------------------------------- cookie

	/** Call it once the token is proved, before any output. */
	public function remember(): void
		{
		$value = $this->cookieValue();

		if ($value !== null)
			{
			setcookie($this->cookie(), $value, ['expires' => time() + 86400] + $this->cookieRules());
			}
		}

	/** One name per package folder, as the installer's session has: two copies on one host name never share it. */
	public function cookie(): string
		{
		return 'bfm_install_key_' . substr(sha1(strtolower(str_replace('\\', '/', $this->basePath))), 0, 12);
		}

	/** Made from the token, never the token itself; null when there is none. */
	public function cookieValue(): ?string
		{
		$path  = $this->basePath . self::TOKEN_FILE;
		$token = is_file($path) ? trim((string) file_get_contents($path)) : '';

		return $token === '' ? null : hash_hmac('sha256', 'the installer, this browser', $token);
		}

	/** @return array{path:string, secure:bool, httponly:bool, samesite:string} */
	private function cookieRules(): array
		{
		return [
			'path'     => rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/') . '/',
			'secure'   => !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off',
			'httponly' => true,
			'samesite' => 'Lax',
			];
		}

	// ------------------------------------------------------------------ csrf

	public function csrfToken(): string
		{
		if (empty($_SESSION['bfm_csrf']))
			{
			$_SESSION['bfm_csrf'] = bin2hex(random_bytes(32));
			}
		return $_SESSION['bfm_csrf'];
		}

	public function checkCsrf(?string $supplied): bool
		{
		return is_string($supplied)
			&& !empty($_SESSION['bfm_csrf'])
			&& hash_equals($_SESSION['bfm_csrf'], $supplied);
		}
	}
