<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

/**
 * What a module folder may hold, and its fingerprint (M1-BUILDPLAN.md
 * section 5 and P-4 A; M1 Part 5 step 11, with P5-Q3 A and P5 note 8).
 *
 * One walk of the folder. It reads no file's contents: it lists names,
 * kinds and sizes, refuses what a module may not carry, and gives the
 * fingerprint ModuleRegistry compares with the modules row, so a folder is
 * checked again only when its files change.
 *
 * ---------------------------------------------------------------------------
 * THE LAYOUT
 * ---------------------------------------------------------------------------
 *
 *     module.json                  required
 *     plugin.cbs                   what it adds to named points
 *     install.cbs                  its tables
 *     actions.cbs                  its declared actions (Part 8)
 *     pages/<name>.cbs             one page each (P-6 A)
 *     mail/<name>.cbs              one mail each
 *     data/<name>.tsv              reference data
 *     assets/...<name>.<kind>      .css .png .jpg .webp .woff2, up to three
 *                                  folders deep
 *     help/<topic>.md              its user guide (U1 Part 1e), listed in
 *                                  module.json's "help"; text, never run
 *
 * Every name, folder or file: lower-case letters, digits, _ and -, starting
 * with a letter or digit, at most 64 before the extension. Upper case is
 * refused so a module reads the same on a server that tells A from a and
 * one that does not. Nothing else: no .php (the autoloader no longer looks
 * here, and nothing in a module is ever run), no .tpl (a template compiles
 * to PHP), no .svg (P-4 A: it can carry script), no hidden files (.htaccess
 * would change what Apache does with the folder), no links.
 *
 * WHAT walk() DOES NOT CHECK: what is inside the files. Whether each .cbs
 * reads, whether the CSS stays inside its folder (P-4 A) and whether
 * module.json is right are the Modules page's checks (step 12), run when
 * the fingerprint changes.
 *
 * ---------------------------------------------------------------------------
 * WHAT THE BYTES MAY HOLD (Part 6b step 15b; CBE1-Q-P8 A)
 * ---------------------------------------------------------------------------
 * contentFaults() reads every file once, and ModuleCheck calls it with the
 * Modules page's other checks, so an upload and an FTP-copied folder are
 * both held to it before an Owner can accept them. It is never run when a
 * module is drawn: walk() stays a list of names and sizes. The CodeBase
 * Engine host guide's rules, section 5.1:
 *
 *   6. No file holds __HALT_COMPILER, in any case. A PHP archive (phar)
 *      needs it, and one can pose as a picture or a font. Every file,
 *      whatever its kind.
 *   8. Every .cbs, .tsv, .css, .md and module.json is UTF-8 text with no NUL
 *      byte. A phar can also hide inside gzip, bzip2, tar or zip data, which
 *      hides rule 6's marker; such data is in practice never NUL-free UTF-8,
 *      so rule 8 refuses it wherever text belongs. In a picture or a font
 *      it cannot be refused by its bytes; the phar reader is switched off
 *      in core/bootstrap.php instead (step 15c), so PHP never reads one.
 *
 * Each refusal names the file, and for rule 8 the first bad byte, counted
 * from 1.
 *
 * ---------------------------------------------------------------------------
 * THE LIMITS (P5-Q3 A)
 * ---------------------------------------------------------------------------
 * At most 500 files, 5 MB a file, 50 MB in all, 256 KB a .cbs or
 * module.json. The same numbers hold for an upload's zip (step 12 reads
 * them from here), so a folder copied by FTP gets no more room than an
 * upload. The walk stops at file 501, so a folder of a million files costs
 * no more than one of 501.
 *
 * ---------------------------------------------------------------------------
 * THE FINGERPRINT
 * ---------------------------------------------------------------------------
 * SHA-256 over every file's path, size and modification time, sorted by
 * path: 32 bytes, as modules.fingerprint holds it. Any file added, removed,
 * replaced or touched changes it. Contents are not read, so it is cheap
 * enough to take on every request that draws the module (a few hundred
 * stat calls at most).
 */
final class ModuleFolder
	{
	public const MAX_FILES      = 500;
	public const MAX_FILE_BYTES = 5242880;     // 5 MB
	public const MAX_ALL_BYTES  = 52428800;    // 50 MB
	public const MAX_SHEET_BYTES = ModuleManifest::MAX_BYTES;

	/** Files that sit at the top of the folder. */
	public const TOP = ['module.json', 'plugin.cbs', 'install.cbs', 'actions.cbs'];

	/** Folder => the extensions allowed in it. */
	public const FOLDERS = [
		'pages'  => ['cbs'],
		'mail'   => ['cbs'],
		'data'   => ['tsv'],
		'assets' => ['css', 'png', 'jpg', 'webp', 'woff2'],
		'help'   => ['md'],    // U1 Part 1e (M3-Q16 A): the module's user guide, text only (HelpLibrary)
	];

	/** How many folders deep assets/ may go below itself. */
	public const ASSET_DEPTH = 3;

	/** Extensions that must be UTF-8 text with no NUL byte (rule 8; .json is module.json alone). */
	public const TEXT = ['cbs', 'tsv', 'css', 'json', 'md'];

	/** One name in a path. */
	private const NAME = '/\A[a-z0-9][a-z0-9_-]{0,63}\z/';

	/**
	 * Walk a module folder.
	 *
	 * @return array{files:array<string,int>,bytes:int,fingerprint:?string,faults:list<string>}
	 *         files: path within the folder (with /) => size; fingerprint null
	 *         when the folder is missing or the walk stopped early
	 */
	public static function walk(string $dir): array
		{
		$dir = rtrim($dir, '/\\');

		if (!is_dir($dir) || is_link($dir))
			{
			return ['files' => [], 'bytes' => 0, 'fingerprint' => null, 'faults' => ['The module\'s folder is not there.']];
			}

		$files  = [];
		$marks  = [];
		$faults = [];
		$bytes  = 0;
		$stop   = false;

		self::walkInto($dir, '', $files, $marks, $faults, $bytes, $stop);

		if (!$stop && !isset($files['module.json']))
			{
			$faults[] = 'There is no module.json at the top of the folder.';
			}

		if (!$stop && $bytes > self::MAX_ALL_BYTES)
			{
			$faults[] = 'The files come to ' . self::mb($bytes) . ' in all; a module may have at most 50 MB.';
			}

		ksort($files, SORT_STRING);
		ksort($marks, SORT_STRING);

		return [
			'files'       => $files,
			'bytes'       => $bytes,
			'fingerprint' => $stop ? null : hash('sha256', implode("\n", $marks), true),
			'faults'      => $faults,
			];
		}

	/**
	 * Why one file (by its path within the module, with /) may not be in a
	 * module, or null. Also step 12's check on each zip entry, before any
	 * byte of it is written.
	 */
	public static function pathFault(string $path, int $size): ?string
		{
		$parts = explode('/', $path);
		$file  = (string) array_pop($parts);
		$shown = self::shown($path);

		if (count($parts) === 0)
			{
			if (!in_array($file, self::TOP, true))
				{
				return $shown . ': at the top of the folder a module holds only ' . implode(', ', self::TOP)
					. '; other files go in ' . implode('/, ', array_keys(self::FOLDERS)) . '/.';
				}
			}
		else
			{
			$folder = $parts[0];

			if (!isset(self::FOLDERS[$folder]))
				{
				return $shown . ': a module\'s folders are ' . implode(', ', array_keys(self::FOLDERS)) . '.';
				}

			if ($folder !== 'assets' && count($parts) > 1)
				{
				return $shown . ': ' . $folder . '/ holds files, not folders.';
				}

			if (count($parts) - 1 > self::ASSET_DEPTH)
				{
				return $shown . ': assets/ may go at most ' . self::ASSET_DEPTH . ' folders deep.';
				}

			foreach (array_slice($parts, 1) as $sub)
				{
				if (preg_match(self::NAME, $sub) !== 1)
					{
					return $shown . ': a folder name is lower-case letters, digits, _ and -, starting with a letter or digit.';
					}
				}

			$dot  = strrpos($file, '.');
			$base = $dot === false ? $file : substr($file, 0, $dot);
			$ext  = $dot === false ? '' : substr($file, $dot + 1);

			if (!in_array($ext, self::FOLDERS[$folder], true))
				{
				return $shown . ': ' . $folder . '/ holds only .' . implode(', .', self::FOLDERS[$folder]) . ' files.'
					. ($ext === 'svg' ? ' SVG can carry script, so a module uses PNG or WebP for pictures.' : '');
				}

			if (preg_match(self::NAME, $base) !== 1)
				{
				return $shown . ': a file name is lower-case letters, digits, _ and -, starting with a letter or digit, then its extension.';
				}
			}

		if ($size > self::MAX_FILE_BYTES)
			{
			return $shown . ' is ' . self::mb($size) . '; a file may be at most 5 MB.';
			}

		if (($file === 'module.json' || str_ends_with($file, '.cbs')) && $size > self::MAX_SHEET_BYTES)
			{
			return $shown . ' is ' . number_format($size) . ' bytes; a .cbs file or module.json may be at most 256 KB.';
			}

		return null;
		}

	/**
	 * Why the files of a module folder may not be kept, by what they hold
	 * (rules 6 and 8; see the header). Reads each file whole, one at a time;
	 * a file too large for walk() is left to walk()'s own fault.
	 *
	 * @param array<string,int> $files walk()'s files: path within the folder (with /) => size
	 * @return list<string> one fault per refused file, starting with its path
	 */
	public static function contentFaults(string $dir, array $files): array
		{
		$dir = rtrim($dir, '/\\');

		// Rule 7: a plain path the site built, never a stream wrapper's.
		if (str_contains($dir, '://') || preg_match('/\A(?:phar|zip|compress\.[a-z0-9]+|php|data|glob|expect):/i', $dir) === 1)
			{
			return ['The module\'s folder is not a plain path, so its files were not read.'];
			}

		$faults = [];

		foreach ($files as $path => $size)
			{
			if ($size > self::MAX_FILE_BYTES)
				{
				continue;
				}

			$full  = $dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string) $path);
			$bytes = is_link($full) || !is_file($full) ? false : @file_get_contents($full, false, null, 0, self::MAX_FILE_BYTES + 1);

			if ($bytes === false || strlen($bytes) !== $size)
				{
				$faults[] = self::shown((string) $path) . ' could not be read whole. Check the module again once its files have stopped'
					. ' changing.';
				continue;
				}

			$fault = self::contentFault((string) $path, $bytes);

			if ($fault !== null)
				{
				$faults[] = $fault;
				}
			}

		return $faults;
		}

	/**
	 * Why one file, by its path within the module and its bytes, may not be
	 * kept, or null (rules 6 and 8).
	 */
	public static function contentFault(string $path, string $bytes): ?string
		{
		$shown = self::shown($path);

		if (stripos($bytes, '__halt_compiler') !== false)
			{
			return $shown . ' holds __HALT_COMPILER, which only a PHP archive needs. A module may not carry it, in any kind of file.';
			}

		$dot = strrpos($path, '.');
		$ext = $dot === false ? '' : strtolower(substr($path, $dot + 1));

		if (!in_array($ext, self::TEXT, true))
			{
			return null;
			}

		$nul = strpos($bytes, "\0");
		$bad = preg_match('//u', $bytes) === 1 ? null : self::firstBadUtf8($bytes);

		if ($nul === false && $bad === null)
			{
			return null;
			}

		$what = $ext === 'json' ? 'module.json' : 'a .' . $ext . ' file';

		if ($bad === null || ($nul !== false && $nul < $bad))
			{
			return $shown . ': ' . $what . ' must be UTF-8 text with no NUL byte, and byte ' . number_format((int) $nul + 1)
				. ' is a NUL byte.';
			}

		return $shown . ': ' . $what . ' must be UTF-8 text, and byte ' . number_format($bad + 1) . ' is not valid UTF-8.';
		}

	// ----------------------------------------------------------- internals

	/**
	 * Where the first byte is that does not start a valid UTF-8 sequence
	 * (counted from 0), for a string preg_match('//u') has already refused.
	 * Overlong forms, surrogates and code points past U+10FFFF are refused, as
	 * PCRE refuses them.
	 */
	private static function firstBadUtf8(string $s): int
		{
		$n = strlen($s);
		$i = 0;

		while ($i < $n)
			{
			$c = ord($s[$i]);

			if ($c < 0x80)
				{
				$i++;
				continue;
				}

			if ($c >= 0xC2 && $c <= 0xDF)
				{
				[$len, $lo, $hi] = [2, 0x80, 0xBF];
				}
			elseif ($c === 0xE0)
				{
				[$len, $lo, $hi] = [3, 0xA0, 0xBF];
				}
			elseif (($c >= 0xE1 && $c <= 0xEC) || $c === 0xEE || $c === 0xEF)
				{
				[$len, $lo, $hi] = [3, 0x80, 0xBF];
				}
			elseif ($c === 0xED)
				{
				[$len, $lo, $hi] = [3, 0x80, 0x9F];
				}
			elseif ($c === 0xF0)
				{
				[$len, $lo, $hi] = [4, 0x90, 0xBF];
				}
			elseif ($c >= 0xF1 && $c <= 0xF3)
				{
				[$len, $lo, $hi] = [4, 0x80, 0xBF];
				}
			elseif ($c === 0xF4)
				{
				[$len, $lo, $hi] = [4, 0x80, 0x8F];
				}
			else
				{
				return $i;
				}

			if ($i + $len > $n)
				{
				return $i;
				}

			$b = ord($s[$i + 1]);

			if ($b < $lo || $b > $hi)
				{
				return $i;
				}

			for ($k = 2; $k < $len; $k++)
				{
				$b = ord($s[$i + $k]);

				if ($b < 0x80 || $b > 0xBF)
					{
					return $i;
					}
				}

			$i += $len;
			}

		return 0;
		}

	/**
	 * @param array<string,int>    $files
	 * @param array<string,string> $marks
	 * @param list<string>         $faults
	 */
	private static function walkInto(string $root, string $rel, array &$files, array &$marks, array &$faults, int &$bytes, bool &$stop): void
		{
		$here    = $rel === '' ? $root : $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
		$entries = @scandir($here);

		if ($entries === false)
			{
			$faults[] = ($rel === '' ? 'The module\'s folder' : self::shown($rel) . '/') . ' could not be read.';

			return;
			}

		foreach ($entries as $name)
			{
			if ($stop)
				{
				return;
				}

			if ($name === '.' || $name === '..')
				{
				continue;
				}

			$path = $rel === '' ? $name : $rel . '/' . $name;
			$full = $here . DIRECTORY_SEPARATOR . $name;

			if (is_link($full))
				{
				$faults[] = self::shown($path) . ' is a link. A module holds only its own files and folders.';
				continue;
				}

			if (is_dir($full))
				{
				$fault = self::folderFault($path);

				if ($fault !== null)
					{
					$faults[] = $fault;
					continue;
					}

				self::walkInto($root, $path, $files, $marks, $faults, $bytes, $stop);
				continue;
				}

			if (!is_file($full))
				{
				$faults[] = self::shown($path) . ' is neither a file nor a folder.';
				continue;
				}

			if (count($files) >= self::MAX_FILES)
				{
				$faults[] = 'The folder holds more than ' . self::MAX_FILES . ' files; a module may have at most ' . self::MAX_FILES . '.';
				$stop     = true;

				return;
				}

			$size = (int) @filesize($full);
			$time = (int) @filemtime($full);

			$files[$path] = $size;
			$marks[$path] = $path . "\t" . $size . "\t" . $time;
			$bytes       += $size;

			$fault = self::pathFault($path, $size);

			if ($fault !== null)
				{
				$faults[] = $fault;
				}
			}
		}

	/** Why a folder (by its path within the module) may not be there, or null. */
	private static function folderFault(string $path): ?string
		{
		$parts = explode('/', $path);

		if (!isset(self::FOLDERS[$parts[0]]))
			{
			return self::shown($path) . '/: a module\'s folders are ' . implode(', ', array_keys(self::FOLDERS)) . '.';
			}

		if (count($parts) > 1 && $parts[0] !== 'assets')
			{
			return self::shown($path) . '/: ' . $parts[0] . '/ holds files, not folders.';
			}

		if (count($parts) - 1 > self::ASSET_DEPTH)
			{
			return self::shown($path) . '/: assets/ may go at most ' . self::ASSET_DEPTH . ' folders deep.';
			}

		if (preg_match(self::NAME, (string) end($parts)) !== 1)
			{
			return self::shown($path) . '/: a folder name is lower-case letters, digits, _ and -, starting with a letter or digit.';
			}

		return null;
		}

	private static function mb(int $bytes): string
		{
		return number_format($bytes / 1048576, 1) . ' MB';
		}

	/** A path from the folder, safe in a message. */
	private static function shown(string $path): string
		{
		$path = (string) preg_replace('/[\x00-\x1F\x7F]/', '?', $path);

		return strlen($path) > 120 ? substr($path, 0, 120) . '...' : $path;
		}
	}
