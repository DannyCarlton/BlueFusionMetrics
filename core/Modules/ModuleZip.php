<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Files\Read\ByteSource;
use Bfm\Core\Files\Read\ReadError;
use Bfm\Core\Files\Read\ZipReader;

/**
 * An uploaded module zip, checked and unpacked (M1 Part 5 step 12; Q1a C,
 * P-4 A, P5-Q3 A; P5 note 3); and a bundle's zip (Part 17 step 27e, P17-Q11
 * A: bundle.json and modules/<id>/, unpacked once, each module folder held
 * to a module's own limits).
 *
 * EVERY ENTRY IS CHECKED FROM THE TABLE OF CONTENTS BEFORE ANY BYTE IS
 * WRITTEN. ZipReader (C4) has already refused the tricks a ZIP can play on
 * its own reader (data before or after it, a second table, overlapping
 * entries, names that differ between the table and the header, names that
 * differ only in case). Here, on top of that:
 *
 *   - one top folder, named as the module's id (2 to 12 lower-case letters
 *     and digits, starting with a letter), and every file inside it;
 *   - no absolute path, drive letter, backslash, `.` or `..` part, empty
 *     part, or second (Unicode) name that differs from the first;
 *   - no link entry, no locked (encrypted) entry;
 *   - every file a kind and place ModuleFolder allows, within its size
 *     limits; at most 500 files and 50 MB unpacked in all; module.json
 *     there.
 *
 * A BUNDLE (unpackBundle) has the same name rules per entry (entryParts()),
 * and instead of one top folder: bundle.json (at most 64 KB) and modules/,
 * holding one folder per module, named as its id, each with its module.json
 * and each within a module's own limits (500 files, 50 MB); at most 20
 * modules, and the bundle at most 50 MB unpacked in all. Nothing else at the
 * top: no theme (P17-Q9 A). Written as <into>/bundle.json and
 * <into>/bundle.modules/<id>/ (BUNDLE_DIR: a name no module id can have, so
 * an upload's folder and a bundle's are never confused).
 *
 * Starting content (M2 Part 9 step 9a, M2-Q19 A): a bundle may also hold a
 * content/ folder of files, no folders inside it: at most 40 files
 * (MAX_CONTENT_FILES), each named as CONTENT_NAME says and at most 5 MB (a
 * question file's own limit). Written as <into>/bundle.content/<name>
 * (CONTENT_DIR). What they hold is BundleContent's to read.
 *
 * Every fault is listed at once (up to 30), so an author fixes them in one
 * go.
 *
 * THEN EACH ENTRY IS READ WITH ITS SIZE CAPPED AT 5 MB AND ITS CHECKSUM
 * CHECKED (ZipReader::read), and the running total is checked again while
 * writing: a ZIP can state one size and unpack to another.
 *
 * Nothing here decides whether the module is any good: the folder it writes
 * is walked and checked like any other (ModuleCheck) before the review page
 * shows it, and nothing reaches modules/ until an Owner confirms.
 */
final class ModuleZip
	{
	/** P5-Q3 A: the zip itself at most 20 MB. A bundle's zip too. */
	public const MAX_ZIP_BYTES = 20971520;

	/** A bundle's modules, in its unpacked folder (a name no module id can take). */
	public const BUNDLE_DIR = 'bundle.modules';

	/** A bundle unpacked, in all: as one module may be. */
	public const MAX_BUNDLE_BYTES = ModuleFolder::MAX_ALL_BYTES;

	/** Files in a bundle, in all. */
	public const MAX_BUNDLE_FILES = 2000;

	/** A bundle's content/ files, in its unpacked folder (M2 Part 9). */
	public const CONTENT_DIR = 'bundle.content';

	/** Files in a bundle's content/ at most: 10 projects, each with questions files. */
	public const MAX_CONTENT_FILES = 40;

	/** A content/ file at most: a question file's own limit (QuestionReader::MAX_BYTES). */
	public const MAX_CONTENT_BYTES = 5242880;

	/** A content/ file's name: a content file (.json) or a questions file in one of the import formats. */
	public const CONTENT_NAME = '/\A[a-z0-9][a-z0-9_-]{0,63}\.(?:json|csv|tsv|gift|txt|xml)\z/';

	/** Faults listed at most, so a zip of 10,000 bad names does not make a 10,000-line page. */
	private const MAX_FAULTS = 30;

	/**
	 * Unpack $zip into $into/<id>/. $into must exist and be empty (the caller
	 * makes it).
	 *
	 * @return string the module's id (the zip's top folder)
	 * @throws ModuleRefused with every fault found, before anything is written
	 */
	public static function unpack(string $zip, string $into): string
		{
		$reader = self::open($zip, ModuleFolder::MAX_FILES * 4 + 100, 'a module\'s zip');
		$faults = [];
		$top    = null;
		$files  = [];
		$total  = 0;

		foreach ($reader->entries() as $e)
			{
			$parts = self::entryParts($e, $faults);

			if ($parts === null)
				{
				continue;
				}

			$top ??= $parts[0];

			if ($parts[0] !== $top)
				{
				$faults[] = 'The zip holds more than one top folder (' . self::shown($top) . ' and ' . self::shown($parts[0])
					. '). A module\'s zip holds one folder, named as the module\'s id, with everything inside it.';
				continue;
				}

			if ($e->isFolder)
				{
				// Its name is checked again, with every file, when the
				// unpacked folder is walked.
				continue;
				}

			if (count($parts) < 2)
				{
				$faults[] = self::shown($e->name) . ' is at the top of the zip, outside the module\'s folder.';
				continue;
				}

			$rel   = implode('/', array_slice($parts, 1));
			$fault = ModuleFolder::pathFault($rel, $e->size);

			if ($fault !== null)
				{
				$faults[] = $fault;
				continue;
				}

			$files[$rel] = $e;
			$total      += $e->size;
			}

		if ($top === null)
			{
			$faults[] = 'The zip is empty.';
			}
		elseif (preg_match(ModuleManifest::MODULE_ID, $top) !== 1)
			{
			$faults[] = 'The zip\'s folder is named ' . self::shown($top) . '. It must be the module\'s id: 2 to 12 lower-case'
				. ' letters and digits, starting with a letter.';
			}

		if (count($files) > ModuleFolder::MAX_FILES)
			{
			$faults[] = 'The zip holds ' . count($files) . ' files; a module may have at most ' . ModuleFolder::MAX_FILES . '.';
			}

		if ($total > ModuleFolder::MAX_ALL_BYTES)
			{
			$faults[] = 'The files come to ' . self::mb($total) . ' unpacked; a module may have at most 50 MB.';
			}

		if ($top !== null && !isset($files['module.json']) && $faults === [])
			{
			$faults[] = 'There is no module.json at the top of the module\'s folder.';
			}

		self::refuse($faults);

		$root = rtrim($into, '/\\') . DIRECTORY_SEPARATOR . $top;

		if (!@mkdir($root, 0775) && !is_dir($root))
			{
			throw ModuleRefused::one('The site could not make a folder to unpack the zip into (storage/modules-incoming/ is not writable).');
			}

		$written = 0;

		foreach ($files as $rel => $e)
			{
			self::write($reader, $e, $root, $rel, $written, ModuleFolder::MAX_ALL_BYTES, 'a module may have at most 50 MB');
			}

		return $top;
		}

	/**
	 * Unpack a bundle's $zip into $into/bundle.json and
	 * $into/bundle.modules/<id>/ (see the header). $into must exist and be
	 * empty (the caller makes it).
	 *
	 * @return list<string> the ids of the modules it carries, sorted
	 * @throws ModuleRefused with every fault found, before anything is written
	 */
	public static function unpackBundle(string $zip, string $into): array
		{
		$reader  = self::open($zip, self::MAX_BUNDLE_FILES * 2 + 100, 'a bundle\'s zip');
		$faults  = [];
		$json    = null;
		$seen    = false; // bundle.json there, whatever its size
		$modules = [];   // id => rel => entry
		$content = [];   // name => entry
		$sizes   = [];   // id => bytes
		$total   = 0;
		$count   = 0;

		foreach ($reader->entries() as $e)
			{
			$parts = self::entryParts($e, $faults, true);

			if ($parts === null)
				{
				continue;
				}

			if ($parts[0] === 'bundle.json' && count($parts) === 1 && !$e->isFolder)
				{
				$seen = true;

				if ($e->size > ModuleBundle::MAX_BYTES)
					{
					$faults[] = 'bundle.json is ' . number_format($e->size) . ' bytes; it may be at most 64 KB.';
					continue;
					}

				$json = $e;
				continue;
				}

			if ($parts[0] === 'themes')
				{
				$faults[] = self::shown($e->name) . ': a bundle carries no theme. A theme is installed by hand (its folder in themes/'
					. ' and config.php); bundle.json may name the one it was made for in `theme`.';
				continue;
				}

			if ($parts[0] === 'content')
				{
				if (count($parts) === 1 && $e->isFolder)
					{
					continue;
					}

				if (count($parts) !== 2 || $e->isFolder)
					{
					$faults[] = self::shown($e->name) . ': content/ holds files only, no folders.';
					continue;
					}

				if (preg_match(self::CONTENT_NAME, $parts[1]) !== 1)
					{
					$faults[] = 'content/' . self::shown($parts[1]) . ': a content file is named with lower-case letters, digits, _ and -,'
						. ' ending .json (or, for questions, .csv, .tsv, .gift, .txt or .xml).';
					continue;
					}

				if ($e->size > self::MAX_CONTENT_BYTES)
					{
					$faults[] = 'content/' . $parts[1] . ' is ' . self::mb($e->size) . '; a content file may be at most 5 MB.';
					continue;
					}

				$content[$parts[1]] = $e;
				$total             += $e->size;
				$count++;
				continue;
				}

			if ($parts[0] !== 'modules')
				{
				$faults[] = self::shown($e->name) . ': a bundle\'s zip holds bundle.json and a modules/ folder, with one folder per'
					. ' module inside it, and may hold a content/ folder of starting content; nothing else.';
				continue;
				}

			if (count($parts) === 1)
				{
				continue;
				}

			$id = $parts[1];

			if (preg_match(ModuleManifest::MODULE_ID, $id) !== 1)
				{
				$faults[] = 'modules/' . self::shown($id) . ': each folder in modules/ is named as its module\'s id: 2 to 12 lower-case'
					. ' letters and digits, starting with a letter.';
				continue;
				}

			if (count($parts) === 2)
				{
				if ($e->isFolder)
					{
					$modules[$id] ??= [];
					}
				else
					{
					$faults[] = 'modules/' . $id . ' is a file. modules/ holds one folder per module.';
					}

				continue;
				}

			$modules[$id] ??= [];

			if ($e->isFolder)
				{
				continue;
				}

			$rel   = implode('/', array_slice($parts, 2));
			$fault = ModuleFolder::pathFault($rel, $e->size);

			if ($fault !== null)
				{
				$faults[] = 'modules/' . $id . ': ' . $fault;
				continue;
				}

			$modules[$id][$rel] = $e;
			$sizes[$id]         = ($sizes[$id] ?? 0) + $e->size;
			$total             += $e->size;
			$count++;
			}

		if (!$seen)
			{
			$faults[] = 'There is no bundle.json at the top of the zip.';
			}

		if ($modules === [])
			{
			$faults[] = 'The bundle carries no module: its modules/ folder holds one folder per module, named as its id.';
			}

		if (count($modules) > ModuleBundle::MAX_MODULES)
			{
			$faults[] = 'The bundle carries ' . count($modules) . ' modules; a bundle may carry at most ' . ModuleBundle::MAX_MODULES . '.';
			}

		foreach ($modules as $id => $files)
			{
			if (count($files) > ModuleFolder::MAX_FILES)
				{
				$faults[] = 'modules/' . $id . ' holds ' . count($files) . ' files; a module may have at most ' . ModuleFolder::MAX_FILES . '.';
				}

			if (($sizes[$id] ?? 0) > ModuleFolder::MAX_ALL_BYTES)
				{
				$faults[] = 'modules/' . $id . ' comes to ' . self::mb($sizes[$id]) . ' unpacked; a module may have at most 50 MB.';
				}

			if (!isset($files['module.json']))
				{
				$faults[] = 'There is no module.json at the top of modules/' . $id . '/.';
				}
			}

		if (count($content) > self::MAX_CONTENT_FILES)
			{
			$faults[] = 'content/ holds ' . count($content) . ' files; a bundle may hold at most ' . self::MAX_CONTENT_FILES . '.';
			}

		if ($count > self::MAX_BUNDLE_FILES)
			{
			$faults[] = 'The bundle holds ' . $count . ' files; a bundle may hold at most ' . self::MAX_BUNDLE_FILES . '.';
			}

		if ($total > self::MAX_BUNDLE_BYTES)
			{
			$faults[] = 'The bundle comes to ' . self::mb($total) . ' unpacked; a bundle may come to at most 50 MB.';
			}

		self::refuse($faults);

		$root    = rtrim($into, '/\\');
		$written = 0;

		self::write($reader, $json, $root, 'bundle.json', $written, self::MAX_BUNDLE_BYTES, 'a bundle may come to at most 50 MB');

		foreach ($modules as $id => $files)
			{
			$dir = $root . DIRECTORY_SEPARATOR . self::BUNDLE_DIR . DIRECTORY_SEPARATOR . $id;

			if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir))
				{
				throw ModuleRefused::one('The site could not make a folder to unpack the bundle into (storage/modules-incoming/ is not writable).');
				}

			foreach ($files as $rel => $e)
				{
				self::write($reader, $e, $dir, $rel, $written, self::MAX_BUNDLE_BYTES, 'a bundle may come to at most 50 MB');
				}
			}

		if ($content !== [])
			{
			$dir = $root . DIRECTORY_SEPARATOR . self::CONTENT_DIR;

			if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir))
				{
				throw ModuleRefused::one('The site could not make a folder to unpack the bundle into (storage/modules-incoming/ is not writable).');
				}

			foreach ($content as $name => $e)
				{
				self::write($reader, $e, $dir, (string) $name, $written, self::MAX_BUNDLE_BYTES, 'a bundle may come to at most 50 MB');
				}
			}

		$ids = array_map('strval', array_keys($modules));
		sort($ids, SORT_STRING);

		return $ids;
		}

	// ----------------------------------------------------------- internals

	/** The zip opened, or refused: too large, not a zip, unreadable. */
	private static function open(string $zip, int $maxEntries, string $what): ZipReader
		{
		clearstatcache(true, $zip);
		$size = @filesize($zip);

		if ($size === false)
			{
			throw ModuleRefused::one('The uploaded file could not be read.');
			}

		if ($size > self::MAX_ZIP_BYTES)
			{
			throw ModuleRefused::one('The zip is ' . self::mb($size) . '; ' . $what . ' may be at most 20 MB.');
			}

		try
			{
			return ZipReader::open(ByteSource::file($zip), $maxEntries);
			}
		catch (ReadError $e)
			{
			throw ModuleRefused::one('This is not a zip the site can read: ' . $e->getMessage());
			}
		catch (\RuntimeException)
			{
			throw ModuleRefused::one('The uploaded file could not be read.');
			}
		}

	/**
	 * One entry's path parts, or null with its fault added: two names, a
	 * name that is not a plain path, an empty, `.` or `..` part, a link, a
	 * locked entry. The same rules for a module's zip and a bundle's.
	 *
	 * @param list<string> $faults
	 * @return list<string>|null
	 */
	private static function entryParts(object $e, array &$faults, bool $bundle = false): ?array
		{
		$name  = $e->name;
		$shown = self::shown($name);

		if ($e->altName !== '' && $e->altName !== $name)
			{
			$faults[] = $shown . ': the zip gives this entry two different names. Make the zip again with an ordinary zip program.';

			return null;
			}

		if ($name === '' || str_contains($name, '\\') || $name[0] === '/' || preg_match('/\A[A-Za-z]:/', $name) === 1
			|| preg_match('/[\x00-\x1F\x7F]/', $name) === 1)
			{
			$faults[] = $shown . ($bundle ? ': a name in a bundle\'s zip is a plain path inside it'
				: ': a name in a module zip is a plain path inside its one folder') . ' (no \\, no leading /, no drive letter).';

			return null;
			}

		$parts = explode('/', $e->isFolder ? rtrim($name, '/') : $name);

		if (in_array('', $parts, true) || in_array('.', $parts, true) || in_array('..', $parts, true))
			{
			$faults[] = $shown . ': a path may not have an empty, `.` or `..` part.';

			return null;
			}

		if (($e->unixMode & 0170000) === 0120000)
			{
			$faults[] = $shown . ' is a link. A module holds only its own files and folders.';

			return null;
			}

		if ($e->encrypted)
			{
			$faults[] = $shown . ' is locked with a password.';

			return null;
			}

		return $parts;
		}

	/**
	 * One entry read (size capped, checksum checked) and written at
	 * $root/$rel, the running total checked again.
	 *
	 * @throws ModuleRefused
	 */
	private static function write(ZipReader $reader, object $e, string $root, string $rel, int &$written, int $max, string $limit): void
		{
		try
			{
			$data = $reader->read($e, ModuleFolder::MAX_FILE_BYTES);
			}
		catch (ReadError $err)
			{
			throw ModuleRefused::one(self::shown($rel) . ' could not be unpacked: ' . $err->getMessage());
			}

		$written += strlen($data);

		if ($written > $max)
			{
			throw ModuleRefused::one('The files come to more than 50 MB unpacked; ' . $limit . '.');
			}

		$path   = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
		$folder = dirname($path);

		if (!is_dir($folder) && !@mkdir($folder, 0775, true) && !is_dir($folder))
			{
			throw ModuleRefused::one('The site could not make a folder for ' . self::shown($rel) . ' while unpacking.');
			}

		if (@file_put_contents($path, $data, LOCK_EX) !== strlen($data))
			{
			throw ModuleRefused::one('The site could not write ' . self::shown($rel) . ' while unpacking.');
			}
		}

	/**
	 * @param list<string> $faults
	 * @throws ModuleRefused when there is any
	 */
	private static function refuse(array $faults): void
		{
		if ($faults === [])
			{
			return;
			}

		$faults = array_values(array_unique($faults));

		if (count($faults) > self::MAX_FAULTS)
			{
			$more     = count($faults) - self::MAX_FAULTS;
			$faults   = array_slice($faults, 0, self::MAX_FAULTS);
			$faults[] = 'And ' . $more . ' more.';
			}

		throw new ModuleRefused($faults);
		}

	private static function mb(int $bytes): string
		{
		return number_format($bytes / 1048576, 1) . ' MB';
		}

	/** A name from the zip, safe in a message. */
	private static function shown(string $name): string
		{
		$name = (string) preg_replace('/[\x00-\x1F\x7F]/', '?', $name);

		return strlen($name) > 120 ? substr($name, 0, 120) . '...' : $name;
		}
	}
