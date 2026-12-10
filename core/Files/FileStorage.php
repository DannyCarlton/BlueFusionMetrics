<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use RuntimeException;

/**
 * The folder uploaded files are kept in (C4 rule 1, §2, §4): outside the
 * public folder, under random names with no ending, so nothing uploaded
 * can ever be fetched or run by the web server, whatever is inside it.
 *
 *   {root}/{account}/{2}/{2}/{32 random hex}   stored files
 *   {root}/tmp/{32 random hex}/                one upload being checked
 *
 * Machinery. Writes files; knows nothing of the database (rows first,
 * then the disk, is FileService's rule, step 6).
 */
final class FileStorage
	{
	/** A stored name: 32 lower-case hex characters (128 random bits). */
	public const NAME = '/\A[0-9a-f]{32}\z/';

	/** Written into the root, in case a host is set up to serve it anyway. */
	public const HTACCESS = "# Uploaded files are never served by the web server (C4 rule 1).\n"
		. "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
		. "<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n";

	public function __construct(
		private readonly string $root,
		private readonly string $publicDir,
	)
		{
		}

	public function root(): string
		{
		return $this->root;
		}

	/**
	 * Run at every boot (index.php). Makes the folder if it is missing,
	 * then stops the site if it sits inside the public folder (or the
	 * public folder inside it), cannot be written, or has no deny-all
	 * .htaccess and one cannot be written. The message names both paths.
	 */
	public function checkPlacement(): void
		{
		if (!is_dir($this->root) && !@mkdir($this->root, 0770, true) && !is_dir($this->root))
			{
			throw new RuntimeException("config.php: 'files' => 'storage' folder {$this->root} does not exist and cannot be made.");
			}

		$problem = self::placementProblem($this->root, $this->publicDir);

		if ($problem !== null)
			{
			throw new RuntimeException($problem);
			}

		if (!is_writable($this->root))
			{
			throw new RuntimeException("config.php: 'files' => 'storage' folder {$this->root} cannot be written by the web server.");
			}

		$guard = $this->root . DIRECTORY_SEPARATOR . '.htaccess';

		if (!is_file($guard) && @file_put_contents($guard, self::HTACCESS) === false)
			{
			throw new RuntimeException("Cannot write {$guard}, the deny-all file that keeps uploads from being served.");
			}
		}

	/**
	 * Why $storage may not hold uploads, or null. Compared by real path,
	 * so a link, a shortcut or a Windows junction cannot hide that two
	 * folders are one. Letter case is ignored on Windows.
	 */
	public static function placementProblem(string $storage, string $public): ?string
		{
		$s = realpath($storage);
		$p = realpath($public);

		if ($s === false)
			{
			return "config.php: 'files' => 'storage' folder {$storage} does not exist.";
			}

		if ($p === false)
			{
			return "The public folder {$public} was not found, so the storage folder cannot be checked against it.";
			}

		$norm = static function (string $path): string
			{
			$path = rtrim(str_replace('\\', '/', $path), '/') . '/';

			return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
			};

		if (str_starts_with($norm($s), $norm($p)))
			{
			return "Uploaded files would be kept inside the public folder: 'files' => 'storage' is {$storage}, which is {$s}, inside {$p}."
				. " The web server could then send, or run, anything uploaded. Move the storage folder outside {$p}.";
			}

		if (str_starts_with($norm($p), $norm($s)))
			{
			return "'files' => 'storage' is {$storage}, which is {$s}: the public folder {$p} is inside it."
				. ' Give uploads a folder of their own, such as storage/files.';
			}

		return null;
		}

	// ------------------------------------------------------- work folders

	/** A new empty folder for checking one upload. */
	public function newWorkDir(): string
		{
		$dir = $this->root . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16));

		if (!@mkdir($dir, 0770, true))
			{
			throw new RuntimeException("Cannot make the upload work folder {$dir}.");
			}

		return $dir;
		}

	/** Removes a work folder and the files in it (one level; work folders have no subfolders). */
	public function removeWorkDir(string $dir): void
		{
		$tmp = $this->root . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR;

		if (!str_starts_with($dir, $tmp) || preg_match(self::NAME, substr($dir, strlen($tmp))) !== 1 || !is_dir($dir))
			{
			return;
			}

		foreach (scandir($dir) ?: [] as $f)
			{
			if ($f !== '.' && $f !== '..')
				{
				@unlink($dir . DIRECTORY_SEPARATOR . $f);
				}
			}

		@rmdir($dir);
		}

	// ------------------------------------------------------ stored files

	/**
	 * Moves $source in under a new random name. Same disk as the work
	 * folder, so the move is a rename: whole or not at all.
	 *
	 * @return array{name:string, size:int, sha256:string} sha256 is 32 raw bytes
	 */
	public function store(string $source, int $accountId): array
		{
		if ($accountId < 1)
			{
			throw new \InvalidArgumentException('No account to store the file for.');
			}

		$size   = (int) filesize($source);
		$sha256 = (string) hash_file('sha256', $source, true);

		for ($try = 0; $try < 3; $try++)
			{
			$name = bin2hex(random_bytes(16));
			$path = $this->path($accountId, $name);

			if (file_exists($path))
				{
				continue;
				}

			$dir = dirname($path);

			if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir))
				{
				throw new RuntimeException("Cannot make the storage folder {$dir}.");
				}

			if (!@rename($source, $path))
				{
				throw new RuntimeException("Cannot move an upload into {$dir}.");
				}

			return ['name' => $name, 'size' => $size, 'sha256' => $sha256];
			}

		throw new RuntimeException('Three random names in a row were taken.');
		}

	public function path(int $accountId, string $name): string
		{
		if ($accountId < 1 || preg_match(self::NAME, $name) !== 1)
			{
			throw new \InvalidArgumentException('Not a stored file name.');
			}

		return $this->root . DIRECTORY_SEPARATOR . $accountId
			. DIRECTORY_SEPARATOR . substr($name, 0, 2)
			. DIRECTORY_SEPARATOR . substr($name, 2, 2)
			. DIRECTORY_SEPARATOR . $name;
		}

	public function exists(int $accountId, string $name): bool
		{
		return is_file($this->path($accountId, $name));
		}

	/** Removes a stored file. True when it is gone (or was never there). */
	public function delete(int $accountId, string $name): bool
		{
		$path = $this->path($accountId, $name);

		return !is_file($path) || @unlink($path);
		}
	}
