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

	public function lock(): void
		{
		file_put_contents(
			$this->basePath . self::LOCK_FILE,
			"Installed " . gmdate('c') . "\n"
			. "Delete this file to permit the web installer to run again.\n"
		);

		// The token has served its purpose; leaving it on disk is pointless risk.
		$token = $this->basePath . self::TOKEN_FILE;
		if (is_file($token))
			{
			@unlink($token);
			}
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
			if (file_put_contents($path, $token . "\n") === false)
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
		return ($_SESSION[self::SESSION_KEY] ?? false) === true;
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
