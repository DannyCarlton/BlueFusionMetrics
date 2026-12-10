<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Files\ZipWriter;

/**
 * The backups "Remove from the site" keeps (M1 Part 17 step 27d2;
 * M1-P17-QUESTIONS-PROPOSED.md, "Added 2026-11-09 ~09:45", P17-Q13 A and
 * Q14 A). Kept in storage/modules-removed/ (outside public/, never served)
 * until an Owner deletes one.
 *
 * ---------------------------------------------------------------------------
 * WHAT ONE HOLDS (Q13 A: no rows)
 * ---------------------------------------------------------------------------
 *   storage/modules-removed/<id>-<YYYYMMDD-HHMMSS>-<8 hex>/
 *     backup.json   the module's id, name and version; who removed it and
 *                   when; and, from every account, the stored values of its
 *                   settings, the role grants of its permissions (with the
 *                   role's name and scope, so the review can say which role
 *                   is gone) and the words for its kinds
 *     files/<id>/   the module's folder byte for byte, when there was one
 *                   (whether or not the site goes on to delete it) // word: the module's folder on the server
 *
 * A module's rows are never in it: removal is refused while any account
 * holds a row, and the copy of those is "Download its data" (27b).
 *
 * ---------------------------------------------------------------------------
 * WRITTEN BEFORE ANYTHING IS REMOVED
 * ---------------------------------------------------------------------------
 * ModuleAdminService::remove() calls write() after ModuleRemover::plan()
 * says nothing refuses and before ModuleRemover::run() changes anything, and
 * finish() once run() returns. backup.json says `writing` until then. A
 * removal cut off part way leaves it `writing`, and the next removal of the
 * same module takes that backup up again rather than starting another: its
 * settings, grants and words are read again (removal deletes them only in
 * its last step, so they are all still there), and its folder copy is kept // word: the module's folder on the server
 * when the folder is gone by then. backup.json is written to a temporary // word: the module's folder on the server
 * name and renamed into place, so it is never half written.
 *
 * NOT TENANT-SCOPED: a backup is site-wide, as removal is; every query
 * names the module, never an account. Machinery: never on Deps.
 */
final class ModuleBackups
	{
	/** A backup's folder name (and the name in the address). */ // word: a folder on the server
	public const NAME = '/\A([a-z][a-z0-9]{1,11})-(\d{8}-\d{6})-([0-9a-f]{8})\z/';

	/** backup.json's own version. */
	private const FORMAT = 1;

	/**
	 * @param \Closure():\PDO $db
	 */
	public function __construct(
		private readonly \Closure $db,
		private readonly ModuleRegistry $registry,
		private readonly string $basePath,
	)
		{
		}

	/** storage/modules-removed/, made when first needed. */
	public function root(): string
		{
		return $this->basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'modules-removed';
		}

	/**
	 * The backup of $id before it is removed: a new one, or the one a removal
	 * cut off part way left `writing`. Its name.
	 *
	 * @param array<string,mixed> $row its modules row
	 * @throws ModuleRefused when the site cannot write it (nothing is removed then)
	 */
	public function write(string $id, array $row, string $name, int $byId, string $byLabel): string
		{
		self::id($id);

		$root = $this->root();

		if (!is_dir($root) && !@mkdir($root, 0775, true) && !is_dir($root))
			{
			throw ModuleRefused::one('The site cannot write to storage/modules-removed/, so it cannot keep a backup of `' . $id
				. '`. Nothing was removed.');
			}

		$backup = $this->unfinished($id);
		$about  = $backup !== null ? $this->read($backup) : null;

		if ($backup === null)
			{
			$backup = $id . '-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));

			if (!@mkdir($root . DIRECTORY_SEPARATOR . $backup, 0775))
				{
				throw ModuleRefused::one('The site cannot write to storage/modules-removed/, so it cannot keep a backup of `' . $id
					. '`. Nothing was removed.');
				}
			}

		$dir    = $root . DIRECTORY_SEPARATOR . $backup;
		$source = $this->registry->dir($id);
		$copy   = $dir . DIRECTORY_SEPARATOR . 'files' . DIRECTORY_SEPARATOR . $id;
		$folder = (bool) ($about['folder'] ?? false);

		// The folder as it is now, whenever it is there (a link is never followed). // word: the module's folder on the server
		if (is_dir($source) && !is_link($source))
			{
			self::rmTree($dir . DIRECTORY_SEPARATOR . 'files');

			if (!self::copyTree($source, $copy))
				{
				self::rmTree($dir . DIRECTORY_SEPARATOR . 'files');

				throw ModuleRefused::one('The site could not copy the files of `' . $id . '` into its backup (storage/modules-removed/' // word: the module's files on the server
					. $backup . '/). Nothing was removed.');
				}

			$folder = true;
			}

		$walk = $folder ? ModuleFolder::walk($copy) : ['fingerprint' => null, 'files' => 0, 'bytes' => 0];

		$this->save($backup, [
			'format'      => self::FORMAT,
			'id'          => $id,
			'name'        => $name,
			'version'     => (string) ($row['version'] ?? ''),
			'state'       => 'writing',
			'written_at'  => gmdate('Y-m-d H:i:s'),
			'removed_at'  => null,
			'by'          => ['id' => $byId, 'label' => mb_substr($byLabel, 0, 100, 'UTF-8')],
			'folder'      => $folder, // word: the module's folder on the server
			'fingerprint' => $walk['fingerprint'] === null ? null : (ctype_xdigit((string) $walk['fingerprint'])
				? (string) $walk['fingerprint'] : bin2hex((string) $walk['fingerprint'])),
			'settings'    => $this->settings($id),
			'grants'      => $this->grants($id),
			'words'       => $this->words($id),
			]);

		return $backup;
		}

	/** The backup is whole: the removal it was written for has finished. */
	public function finish(string $backup): void
		{
		$about               = $this->read($backup);
		$about['state']      = 'done';
		$about['removed_at'] = gmdate('Y-m-d H:i:s');
		$this->save($backup, $about);
		}

	/**
	 * Every backup, newest first, as the Modules page lists them.
	 *
	 * @return list<array{backup:string,id:string,name:string,version:string,state:string,removedAt:?string,writtenAt:string,folder:bool,settings:int,grants:int,words:int,bytes:int}>
	 */
	public function all(): array
		{
		$out = [];

		foreach (@scandir($this->root()) ?: [] as $backup)
			{
			if (preg_match(self::NAME, $backup) !== 1 || !is_dir($this->root() . DIRECTORY_SEPARATOR . $backup))
				{
				continue;
				}

			try
				{
				$about = $this->read($backup);
				}
			catch (\Throwable)
				{
				continue;
				}

			$out[] = [
				'backup'    => $backup,
				'id'        => (string) $about['id'],
				'name'      => (string) $about['name'],
				'version'   => (string) $about['version'],
				'state'     => (string) $about['state'],
				'removedAt' => $about['removed_at'] ?? null,
				'writtenAt' => (string) $about['written_at'],
				'folder'    => (bool) $about['folder'], // word: the module's folder on the server
				'settings'  => count((array) $about['settings']),
				'grants'    => count((array) $about['grants']),
				'words'     => count((array) $about['words']),
				'bytes'     => self::bytes($this->dir($backup)),
				];
			}

		usort($out, static fn (array $a, array $b): int => strcmp($b['writtenAt'] . $b['backup'], $a['writtenAt'] . $a['backup']));

		return $out;
		}

	/**
	 * One backup's backup.json.
	 *
	 * @return array<string,mixed>
	 * @throws \InvalidArgumentException for a name that is not one, or a backup that does not read
	 */
	public function read(string $backup): array
		{
		$file  = $this->dir($backup) . DIRECTORY_SEPARATOR . 'backup.json';
		$about = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;

		if (!is_array($about) || ($about['format'] ?? null) !== self::FORMAT || !is_string($about['id'] ?? null)
			|| !str_starts_with($backup, $about['id'] . '-')
			|| !is_array($about['settings'] ?? null) || !is_array($about['grants'] ?? null) || !is_array($about['words'] ?? null))
			{
			throw new \InvalidArgumentException('The backup "' . $backup . '" does not read.');
			}

		return $about;
		}

	/** A backup's own folder (the name checked). */ // word: a folder on the server
	public function dir(string $backup): string
		{
		if (preg_match(self::NAME, $backup) !== 1)
			{
			throw new \InvalidArgumentException('"' . $backup . '" is not a backup.');
			}

		return $this->root() . DIRECTORY_SEPARATOR . $backup;
		}

	/** The module's files in a backup, or null when it holds none. */ // word: the module's files in the backup
	public function filesDir(string $backup): ?string
		{
		$about = $this->read($backup);
		$dir   = $this->dir($backup) . DIRECTORY_SEPARATOR . 'files' . DIRECTORY_SEPARATOR . $about['id'];

		return $about['folder'] && is_dir($dir) && !is_link($dir) ? $dir : null;
		}

	/**
	 * The whole backup into a zip: backup.json, then files/<id>/ as kept.
	 *
	 * @return array{files:int,bytes:int}
	 */
	public function zip(string $backup, ZipWriter $zip): array
		{
		$dir   = $this->dir($backup);
		$files = 0;
		$bytes = 0;

		$bytes += $zip->addFile('backup.json', $dir . DIRECTORY_SEPARATOR . 'backup.json');
		$files++;

		$kept = $dir . DIRECTORY_SEPARATOR . 'files';

		if (is_dir($kept) && !is_link($kept))
			{
			$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($kept, \FilesystemIterator::SKIP_DOTS),
				\RecursiveIteratorIterator::SELF_FIRST);
			$list = [];

			foreach ($it as $item)
				{
				if ($item->isFile() && !$item->isLink())
					{
					$list[] = $item->getPathname();
					}
				}

			sort($list, SORT_STRING);

			foreach ($list as $path)
				{
				$bytes += $zip->addFile('files/' . str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen($kept) + 1)), $path);
				$files++;
				}
			}

		$zip->finish();

		return ['files' => $files, 'bytes' => $bytes];
		}

	/** The backup, deleted. False when it was already gone. */
	public function delete(string $backup): bool
		{
		$dir = $this->dir($backup);

		if (!is_dir($dir))
			{
			return false;
			}

		self::rmTree($dir);
		clearstatcache();

		return !is_dir($dir);
		}

	// ----------------------------------------------------------- internals

	/** The backup of $id a removal cut off part way left `writing`, or null. */
	private function unfinished(string $id): ?string
		{
		$found = null;

		foreach (@scandir($this->root()) ?: [] as $backup)
			{
			if (preg_match(self::NAME, $backup, $m) !== 1 || $m[1] !== $id)
				{
				continue;
				}

			try
				{
				if ($this->read($backup)['state'] === 'writing' && ($found === null || strcmp($backup, $found) > 0))
					{
					$found = $backup;
					}
				}
			catch (\Throwable)
				{
				continue;
				}
			}

		return $found;
		}

	/**
	 * Every account's stored values of the module's settings.
	 *
	 * @return list<array{account_id:int,key:string,value:string}>
	 */
	private function settings(string $id): array
		{
		$s = ($this->db)()->prepare('SELECT `account_id`, `setting_key`, `setting_value` FROM `settings` WHERE `setting_key` LIKE :k'
			. ' ORDER BY `account_id`, `setting_key`');
		$s->execute(['k' => $id . '\\_%']);

		return array_map(static fn (array $r): array => ['account_id' => (int) $r['account_id'], 'key' => (string) $r['setting_key'],
			'value' => (string) $r['setting_value']], $s->fetchAll(\PDO::FETCH_ASSOC));
		}

	/**
	 * Every account's role grants of the module's permissions, with the role
	 * as it was then.
	 *
	 * @return list<array{account_id:int,role_id:int,role:string,scope:string,permission:string}>
	 */
	private function grants(string $id): array
		{
		$s = ($this->db)()->prepare('SELECT p.`account_id`, p.`role_id`, p.`permission`, r.`name`, r.`scope` FROM `role_permissions` p'
			. ' LEFT JOIN `roles` r ON r.`id` = p.`role_id` AND r.`account_id` = p.`account_id`'
			. ' WHERE p.`permission` LIKE :p ORDER BY p.`account_id`, p.`role_id`, p.`permission`');
		$s->execute(['p' => $id . '.%']);

		return array_map(static fn (array $r): array => ['account_id' => (int) $r['account_id'], 'role_id' => (int) $r['role_id'],
			'role' => (string) ($r['name'] ?? ''), 'scope' => (string) ($r['scope'] ?? ''), 'permission' => (string) $r['permission']],
			$s->fetchAll(\PDO::FETCH_ASSOC));
		}

	/**
	 * Every account's words for the module's kinds.
	 *
	 * @return list<array{account_id:int,kind:string,word_key:string,singular:string,plural:string}>
	 */
	private function words(string $id): array
		{
		$s = ($this->db)()->prepare('SELECT `account_id`, `kind`, `word_key`, `singular`, `plural` FROM `account_words` WHERE `kind` LIKE :k'
			. ' ORDER BY `account_id`, `kind`, `word_key`');
		$s->execute(['k' => $id . '\\_%']);

		return array_map(static fn (array $r): array => ['account_id' => (int) $r['account_id'], 'kind' => (string) $r['kind'],
			'word_key' => (string) $r['word_key'], 'singular' => (string) $r['singular'], 'plural' => (string) $r['plural']],
			$s->fetchAll(\PDO::FETCH_ASSOC));
		}

	/**
	 * backup.json written whole: a temporary name, then renamed.
	 *
	 * @param array<string,mixed> $about
	 * @throws ModuleRefused
	 */
	private function save(string $backup, array $about): void
		{
		$file = $this->dir($backup) . DIRECTORY_SEPARATOR . 'backup.json';
		$tmp  = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
		$json = json_encode($about, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

		if ($json === false || @file_put_contents($tmp, $json . "\n", LOCK_EX) === false || !@rename($tmp, $file))
			{
			@unlink($tmp);

			throw ModuleRefused::one('The site could not write the backup\'s backup.json (storage/modules-removed/' . $backup . '/).'
				. ' Nothing was removed.');
			}
		}

	private static function id(string $id): void
		{
		if (preg_match(ModuleManifest::MODULE_ID, $id) !== 1)
			{
			throw new \InvalidArgumentException('"' . $id . '" is not a module id.');
			}
		}

	/** Bytes in a folder, every file under it. */ // word: a folder on the server
	private static function bytes(string $dir): int
		{
		$n = 0;

		if (!is_dir($dir))
			{
			return 0;
			}

		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f)
			{
			$n += $f->isFile() ? (int) $f->getSize() : 0;
			}

		return $n;
		}

	/** A folder copied whole; links are skipped, never followed. False when anything failed. */ // word: a folder on the server
	public static function copyTree(string $from, string $to): bool
		{
		if (!is_dir($to) && !@mkdir($to, 0775, true) && !is_dir($to))
			{
			return false;
			}

		$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::SELF_FIRST);

		foreach ($it as $item)
			{
			if ($item->isLink())
				{
				continue;
				}

			$target = $to . DIRECTORY_SEPARATOR . substr($item->getPathname(), strlen($from) + 1);
			$ok     = $item->isDir() ? (is_dir($target) || @mkdir($target, 0775, true)) : @copy($item->getPathname(), $target);

			if (!$ok)
				{
				return false;
				}

			if ($item->isFile())
				{
				@touch($target, (int) $item->getMTime());
				}
			}

		return true;
		}

	/** A folder and everything in it; never follows a link. */ // word: a folder on the server
	private static function rmTree(string $dir): void
		{
		if (is_link($dir) || !is_dir($dir))
			{
			return;
			}

		$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST);

		foreach ($it as $item)
			{
			$item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
			}

		@rmdir($dir);
		}
	}
