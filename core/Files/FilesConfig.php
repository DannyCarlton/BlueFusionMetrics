<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Files\Scan\ClamdScanner;
use Bfm\Core\Files\Scan\NoScanner;
use Bfm\Core\Files\Scan\VirusScanner;
use RuntimeException;

/**
 * The 'files' block of config.php (C4 §2):
 *
 *   'storage' => 'storage/files'   where uploads are kept; relative paths
 *                                  are inside the package's folder
 *   'clamav'  => ''                empty: no virus checking (Q9 B);
 *                                  'host:port' or a socket path: clamd
 *
 * A bad value stops the boot with a message naming it, as the other
 * config blocks do.
 */
final class FilesConfig
	{
	private function __construct(
		/** Absolute; may not exist yet. */
		public readonly string $storage,
		public readonly string $clamav,
	)
		{
		}

	/**
	 * @param array<string,mixed> $config the whole loaded config.php
	 */
	public static function fromConfig(array $config, string $basePath): self
		{
		$files = $config['files'] ?? [];

		if (!is_array($files))
			{
			throw new RuntimeException("config.php: 'files' must be an array.");
			}

		$storage = $files['storage'] ?? 'storage/files';
		$clamav  = $files['clamav'] ?? '';

		if (!is_string($storage) || trim($storage) === '' || str_contains($storage, "\0"))
			{
			throw new RuntimeException("config.php: 'files' => 'storage' must be a folder path.");
			}

		if (!is_string($clamav) || ($clamav !== '' && preg_match('/\A([A-Za-z0-9.-]+:\d{1,5}|\/[^\0]+)\z/', $clamav) !== 1))
			{
			throw new RuntimeException("config.php: 'files' => 'clamav' must be empty, 'host:port', or a socket path.");
			}

		return new self(self::absolute(trim($storage), $basePath), $clamav);
		}

	/** The scanner config names: none, or clamd at that address (step 14). */
	public function scanner(): VirusScanner
		{
		return $this->clamav === '' ? new NoScanner() : new ClamdScanner($this->clamav);
		}

	private static function absolute(string $path, string $basePath): string
		{
		$isAbsolute = str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('/\A[A-Za-z]:[\\\\\/]/', $path) === 1;

		return $isAbsolute ? $path : rtrim($basePath, '\\/') . DIRECTORY_SEPARATOR . $path;
		}
	}
