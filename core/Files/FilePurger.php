<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Db\Transaction;
use Bfm\Core\Settings\Settings;
use Bfm\Core\Settings\SiteLogo;
use PDO;

/**
 * Removes files and folders for good (C4-BUILDPLAN.md section 6): the
 * cleanup job when their days in the bin are up, "Delete for good"
 * through FileService, and CommentPurger, ItemPurger and ProjectPurger
 * before they remove what the files hang on.
 *
 * NOT TENANT-SCOPED by class (P-4* pattern, as the other purgers): the
 * cleanup job works across every account. Every query here names
 * account_id itself; nothing here takes input from a page except through
 * a service that has checked the account and the permission first.
 *
 * Order for files (section 6; RESTRICT everywhere except the CASCADEs
 * named in section 2, so a missed step fails loudly):
 *   1. comments on the files (Q4 B), with any files on those comments;
 *   2. no-login links;
 *   3. current_version_id cleared (the circle files -> file_versions),
 *      then the versions;
 *   4. the files (item_files, comment_files and file_seen rows go with
 *      them, CASCADE);
 *   5. stored_files rows nothing points at any more (Q5: a stored file a
 *      copied project still uses stays);
 *   6. AFTER THE COMMIT, those stored files are deleted from disk.
 * Folders: every file in them and in every folder under them, then the
 * folders, deepest first.
 *
 * Step 6: the names removed in 5 wait here. With a Transaction, flush()
 * is booked to run after the commit of the run() that opened it, and
 * forgotten if it rolls back. Without one (the cleanup job's own
 * transactions), the caller calls flush() after committing. flush() asks
 * the database again before deleting each name, so a name whose row came
 * back with a rollback is never deleted. Without a FileStorage (purgers a
 * command-line tool builds), nothing is deleted here and the sweep finds
 * the leftovers within a day.
 *
 * The sweep (cleanup job, hourly, a 24th of the folders each run, so each
 * folder about once a day): stored_files rows nothing points at, older
 * than a day; files on disk with no row, older than a day; upload work
 * folders older than a day.
 *
 * Callers run the purges inside a transaction and log what they return.
 * Machinery: never on Deps.
 */
final class FilePurger
	{
	/** Binned files removed per cleanup run, at most. */
	public const PER_RUN = 200;

	/** Binned folders (each with everything in it) removed per cleanup run, at most. */
	public const FOLDERS_PER_RUN = 50;

	/** Disk files looked at per sweep, at most. */
	public const SWEEP_FILES = 20000;

	/** How old a leftover must be before the sweep removes it. */
	public const SWEEP_AGE = 86400;

	/** Comments on files may carry files; how deep purging follows that. */
	private const MAX_DEPTH = 3;

	/** @var array<int, array<string,true>> account id => names waiting for the commit */
	private array $pending = [];

	private bool $booked = false;

	public function __construct(
		private readonly PDO $pdo,
		private readonly ?FileStorage $storage = null,
		private readonly ?Transaction $tx = null,
	)
		{
		}

	public function storage(): ?FileStorage
		{
		return $this->storage;
		}

	// ============================================================ purges

	/**
	 * Files by id, whatever their kind or state.
	 *
	 * @param list<int> $fileIds
	 * @return int files removed
	 */
	public function purgeFiles(int $accountId, array $fileIds, int $depth = 0): int
		{
		$fileIds = array_values(array_unique(array_map('intval', $fileIds)));
		$n       = 0;

		foreach (array_chunk($fileIds, 500) as $chunk)
			{
			[$in, $params] = self::inList($chunk);
			$params['aid'] = $accountId;

			// 1. Comments on these files, and files on those comments.
			$comments = $this->ids("SELECT comment_id FROM file_comments WHERE account_id = :aid AND file_id IN ({$in})", $params);

			if ($comments !== [])
				{
				if ($depth < self::MAX_DEPTH)
					{
					$this->purgeOnComments($accountId, $comments, $depth + 1);
					}

				$this->deleteComments($accountId, $comments);
				}

			// The stored files these versions use, before the versions go.
			$stored = [];
			$stmt   = $this->pdo->prepare(
				"SELECT stored_file_id, original_stored_file_id, thumb_stored_file_id FROM file_versions WHERE account_id = :aid AND file_id IN ({$in})"
			);
			$stmt->execute($params);

			foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $r)
				{
				foreach ($r as $sid)
					{
					if ($sid !== null)
						{
						$stored[(int) $sid] = true;
						}
					}
				}

			// 2-4.
			$this->pdo->prepare("DELETE FROM file_links WHERE account_id = :aid AND file_id IN ({$in})")->execute($params);
			$this->pdo->prepare("UPDATE files SET current_version_id = NULL WHERE account_id = :aid AND id IN ({$in})")->execute($params);
			$this->pdo->prepare("DELETE FROM file_versions WHERE account_id = :aid AND file_id IN ({$in})")->execute($params);

			$del = $this->pdo->prepare("DELETE FROM files WHERE account_id = :aid AND id IN ({$in})");
			$del->execute($params);
			$n += $del->rowCount();

			// 5.
			$this->removeStored($accountId, array_keys($stored));
			}

		return $n;
		}

	/**
	 * Files on some things (an item about to be removed), through the
	 * thing's link table.
	 *
	 * @param list<int> $thingIds
	 */
	public function purgeOnThings(int $accountId, string $link, string $column, array $thingIds): int
		{
		if ($thingIds === [])
			{
			return 0;
			}

		$link   = FileStore::ident($link);
		$column = FileStore::ident($column);
		$ids    = [];

		foreach (array_chunk(array_values($thingIds), 500) as $chunk)
			{
			[$in, $params] = self::inList($chunk);
			array_push($ids, ...$this->ids("SELECT file_id FROM `{$link}` WHERE account_id = :aid AND `{$column}` IN ({$in})", $params + ['aid' => $accountId]));
			}

		return $this->purgeFiles($accountId, $ids);
		}

	/**
	 * Files on some comments (CommentPurger, before the comments go).
	 *
	 * @param list<int> $commentIds
	 */
	public function purgeOnComments(int $accountId, array $commentIds, int $depth = 0): int
		{
		if ($commentIds === [])
			{
			return 0;
			}

		$ids = [];

		foreach (array_chunk(array_values($commentIds), 500) as $chunk)
			{
			[$in, $params] = self::inList($chunk);
			array_push($ids, ...$this->ids("SELECT file_id FROM comment_files WHERE account_id = :aid AND comment_id IN ({$in})", $params + ['aid' => $accountId]));
			}

		return $this->purgeFiles($accountId, $ids, $depth);
		}

	/**
	 * Folders with every folder under them and every file in any of them,
	 * whatever their state.
	 *
	 * @param list<int> $folderIds
	 * @return array{folders:list<array{id:int, name:string, projectId:int, parentId:?int}>, files:int}
	 */
	public function purgeFolders(int $accountId, array $folderIds): array
		{
		$all = [];

		foreach (array_values(array_unique($folderIds)) as $id)
			{
			$stmt = $this->pdo->prepare('SELECT project_id, path FROM folders WHERE account_id = :aid AND id = :id');
			$stmt->execute(['aid' => $accountId, 'id' => (int) $id]);
			$f = $stmt->fetch(PDO::FETCH_ASSOC);

			if ($f === false)
				{
				continue;
				}

			$sub = $this->pdo->prepare('SELECT id, name, project_id, parent_id, depth FROM folders WHERE account_id = :aid AND project_id = :p AND path LIKE :like');
			$sub->execute(['aid' => $accountId, 'p' => (int) $f['project_id'], 'like' => $f['path'] . '%']);

			foreach ($sub->fetchAll(PDO::FETCH_ASSOC) as $r)
				{
				$all[(int) $r['id']] = $r;
				}
			}

		if ($all === [])
			{
			return ['folders' => [], 'files' => 0];
			}

		$files = 0;

		foreach (array_chunk(array_keys($all), 500) as $chunk)
			{
			[$in, $params] = self::inList($chunk);
			$files += $this->purgeFiles($accountId, $this->ids("SELECT id FROM files WHERE account_id = :aid AND folder_id IN ({$in})", $params + ['aid' => $accountId]));
			}

		uasort($all, static fn (array $a, array $b): int => (int) $b['depth'] <=> (int) $a['depth'] ?: (int) $b['id'] <=> (int) $a['id']);
		$del = $this->pdo->prepare('DELETE FROM folders WHERE account_id = :aid AND id = :id');
		$out = [];

		foreach ($all as $id => $r)
			{
			$del->execute(['aid' => $accountId, 'id' => $id]);

			if ($del->rowCount() === 1)
				{
				$out[] = [
					'id'        => $id,
					'name'      => (string) $r['name'],
					'projectId' => (int) $r['project_id'],
					'parentId'  => $r['parent_id'] === null ? null : (int) $r['parent_id'],
					];
				}
			}

		return ['folders' => $out, 'files' => $files];
		}

	/**
	 * Every file and folder in the given projects (ProjectPurger, before
	 * the comments, items and the project): files of every kind carry
	 * their project, so this takes item and comment files too.
	 *
	 * @param list<int> $projectIds
	 * @return array{files:int, folders:int}
	 */
	public function purgeInProjects(int $accountId, array $projectIds): array
		{
		if ($projectIds === [])
			{
			return ['files' => 0, 'folders' => 0];
			}

		[$in, $params] = self::inList($projectIds, 'p');
		$params['aid'] = $accountId;

		$files = $this->purgeFiles($accountId, $this->ids("SELECT id FROM files WHERE account_id = :aid AND project_id IN ({$in})", $params));

		$folders = 0;
		$stmt    = $this->pdo->prepare("SELECT id FROM folders WHERE account_id = :aid AND project_id IN ({$in}) ORDER BY depth DESC, id DESC");
		$stmt->execute($params);
		$del = $this->pdo->prepare('DELETE FROM folders WHERE account_id = :aid AND id = :id');

		foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id)
			{
			$del->execute(['aid' => $accountId, 'id' => (int) $id]);
			$folders += $del->rowCount();
			}

		return ['files' => $files, 'folders' => $folders];
		}

	// ======================================================= days are up

	/**
	 * Files deleted one by one whose days in the bin are up, in every
	 * account (each account's projects.bin_days). Their own days count,
	 * whatever their folder or thing is doing.
	 *
	 * @return list<array{accountId:int, id:int, projectId:int, name:string, kind:string}>
	 */
	public function dueFiles(int $limit = self::PER_RUN): array
		{
		return $this->due(
			'SELECT account_id, id, project_id, name, kind, deleted_at FROM files WHERE deleted_at IS NOT NULL ORDER BY deleted_at, id',
			$limit,
			static fn (array $r): array => ['projectId' => (int) $r['project_id'], 'name' => (string) $r['name'], 'kind' => (string) $r['kind']],
		);
		}

	/**
	 * Binned folders whose days are up, in every account.
	 *
	 * @return list<array{accountId:int, id:int, projectId:int, name:string}>
	 */
	public function dueFolders(int $limit = self::FOLDERS_PER_RUN): array
		{
		return $this->due(
			'SELECT account_id, id, project_id, name, deleted_at FROM folders WHERE deleted_at IS NOT NULL ORDER BY deleted_at, depth, id',
			$limit,
			static fn (array $r): array => ['projectId' => (int) $r['project_id'], 'name' => (string) $r['name']],
		);
		}

	// ================================================== disk, after commit

	/**
	 * Deletes from disk the stored files whose rows this purger removed,
	 * once their rows are really gone (asked again here). Returns how many
	 * were deleted. Without a FileStorage it keeps nothing and does
	 * nothing: the sweep finds them.
	 */
	public function flush(): int
		{
		$pending       = $this->pending;
		$this->pending = [];
		$this->booked  = false;

		if ($this->storage === null || $pending === [])
			{
			return 0;
			}

		$n = 0;

		foreach ($pending as $aid => $names)
			{
			$names = array_keys($names);

			foreach (array_chunk($names, 500) as $chunk)
				{
				$still = array_flip($this->knownNames((int) $aid, $chunk));

				foreach ($chunk as $name)
					{
					if (!isset($still[$name]) && $this->storage->delete((int) $aid, $name))
						{
						$n++;
						}
					}
				}
			}

		return $n;
		}

	/** Names waiting for the commit (the self-test reads it). */
	public function pendingCount(): int
		{
		return array_sum(array_map('count', $this->pending));
		}

	// ============================================================ sweep

	/**
	 * The sweep (section 6). $slice (0-23) picks which 24th of the
	 * two-letter storage folders this run looks at. Rows go first, so a
	 * stored file whose row the first part removes is deleted from disk in
	 * the same run when its folder is in the slice, else on its day.
	 *
	 * @return array{rows:int, disk:list<array{accountId:int, name:string}>, work:int}
	 */
	public function sweep(int $slice, int $slices = 24): array
		{
		$out = ['rows' => 0, 'disk' => [], 'work' => 0];

		// Rows nothing points at (no version, not the logo), older than a day.
		$stmt = $this->pdo->query(
			'SELECT s.account_id, s.id FROM stored_files s WHERE s.created_at < NOW() - INTERVAL 1 DAY'
			. ' AND NOT EXISTS (SELECT 1 FROM file_versions v WHERE v.account_id = s.account_id'
			. ' AND (v.stored_file_id = s.id OR v.original_stored_file_id = s.id OR v.thumb_stored_file_id = s.id))'
			// M3 Part 6b: the account's logo is a stored file no version points at.
			. ' AND NOT ' . SiteLogo::referencedSql('s')
			. ' ORDER BY s.id LIMIT 500'
		);
		$byAccount = [];

		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$byAccount[(int) $r['account_id']][] = (int) $r['id'];
			}

		foreach ($byAccount as $aid => $ids)
			{
			$out['rows'] += $this->removeStored($aid, $ids);
			}

		$this->flush();

		if ($this->storage === null)
			{
			return $out;
			}

		$root   = $this->storage->root();
		$cutoff = time() - self::SWEEP_AGE;

		// Upload work folders left behind; uploads held for "new version or
		// separate file?" after their hour (FileHolds::WAIT).
		foreach (glob($root . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $dir)
			{
			$held   = is_file($dir . DIRECTORY_SEPARATOR . FileHolds::FILE);
			$before = $held ? time() - FileHolds::WAIT : $cutoff;

			if (preg_match(FileStorage::NAME, basename($dir)) === 1 && (int) @filemtime($held ? $dir . DIRECTORY_SEPARATOR . FileHolds::FILE : $dir) < $before)
				{
				$this->storage->removeWorkDir($dir);
				$out['work']++;
				}
			}

		// Files on disk with no row: this run's slice of the first-level folders.
		$slices = max(1, $slices);
		$slice  = (($slice % $slices) + $slices) % $slices;
		$looked = 0;

		foreach (scandir($root) ?: [] as $acct)
			{
			if (preg_match('/\A[1-9]\d{0,17}\z/', $acct) !== 1 || !is_dir($root . DIRECTORY_SEPARATOR . $acct))
				{
				continue;
				}

			$aid = (int) $acct;

			for ($p = 0; $p < 256; $p++)
				{
				if ($p % $slices !== $slice)
					{
					continue;
					}

				$top = $root . DIRECTORY_SEPARATOR . $acct . DIRECTORY_SEPARATOR . sprintf('%02x', $p);

				if (!is_dir($top))
					{
					continue;
					}

				foreach (scandir($top) ?: [] as $second)
					{
					$dir = $top . DIRECTORY_SEPARATOR . $second;

					if (preg_match('/\A[0-9a-f]{2}\z/', $second) !== 1 || !is_dir($dir))
						{
						continue;
						}

					$old = [];

					foreach (scandir($dir) ?: [] as $name)
						{
						if (preg_match(FileStorage::NAME, $name) !== 1)
							{
							continue;
							}

						$looked++;

						if ((int) @filemtime($dir . DIRECTORY_SEPARATOR . $name) < $cutoff)
							{
							$old[] = $name;
							}
						}

					foreach (array_chunk($old, 500) as $chunk)
						{
						$known = array_flip($this->knownNames($aid, $chunk));

						foreach ($chunk as $name)
							{
							if (!isset($known[$name]) && $this->storage->delete($aid, $name))
								{
								$out['disk'][] = ['accountId' => $aid, 'name' => $name];
								}
							}
						}

					if ($looked >= self::SWEEP_FILES)
						{
						return $out;
						}
					}
				}
			}

		return $out;
		}

	/**
	 * Removes one version that is not its file's current one (file.any,
	 * at once, no bin: FileService checks), with the no-login links that
	 * give it (CASCADE), and books the stored files nothing else uses.
	 * False when there is no such version or it is the current one.
	 */
	public function purgeVersion(int $accountId, int $versionId): bool
		{
		$stmt = $this->pdo->prepare(
			'SELECT v.stored_file_id, v.original_stored_file_id, v.thumb_stored_file_id, f.current_version_id'
			. ' FROM file_versions v JOIN files f ON f.id = v.file_id AND f.account_id = v.account_id'
			. ' WHERE v.account_id = :aid AND v.id = :id FOR UPDATE'
		);
		$stmt->execute(['aid' => $accountId, 'id' => $versionId]);
		$r = $stmt->fetch(PDO::FETCH_NUM);

		if ($r === false || (int) $r[3] === $versionId)
			{
			return false;
			}

		$this->pdo->prepare('DELETE FROM file_versions WHERE account_id = :aid AND id = :id')->execute(['aid' => $accountId, 'id' => $versionId]);
		$this->removeStored($accountId, array_values(array_filter(array_slice($r, 0, 3), static fn (mixed $v): bool => $v !== null)));

		return true;
		}

	// ============================================================ helpers

	/**
	 * Purge step 5: removes the rows of those of $ids no version points
	 * at, and books their names for flush().
	 *
	 * @param list<int> $ids
	 */
	private function removeStored(int $accountId, array $ids): int
		{
		$n = 0;

		foreach (array_chunk(array_values($ids), 500) as $chunk)
			{
			if ($chunk === [])
				{
				continue;
				}

			[$in, $params] = self::inList($chunk);
			$params['aid'] = $accountId;

			$stmt = $this->pdo->prepare(
				"SELECT s.id, s.storage_name FROM stored_files s WHERE s.account_id = :aid AND s.id IN ({$in})"
				. ' AND NOT EXISTS (SELECT 1 FROM file_versions v WHERE v.account_id = s.account_id'
				. ' AND (v.stored_file_id = s.id OR v.original_stored_file_id = s.id OR v.thumb_stored_file_id = s.id))'
				. ' AND NOT ' . SiteLogo::referencedSql('s') . ' FOR UPDATE'
			);
			$stmt->execute($params);
			$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

			if ($rows === [])
				{
				continue;
				}

			[$in2, $params2] = self::inList(array_map(static fn (array $r): int => (int) $r['id'], $rows));
			$del = $this->pdo->prepare("DELETE FROM stored_files WHERE account_id = :aid AND id IN ({$in2})");
			$del->execute($params2 + ['aid' => $accountId]);
			$n += $del->rowCount();

			foreach ($rows as $r)
				{
				$this->pending[$accountId][(string) $r['storage_name']] = true;
				}
			}

		if ($n > 0 && !$this->booked && $this->tx !== null)
			{
			$this->booked = $this->tx->afterCommit(function (): void
				{
				$this->flush();
				});
			}

		return $n;
		}

	/**
	 * Which of these names still have a row in this account.
	 *
	 * @param list<string> $names
	 * @return list<string>
	 */
	private function knownNames(int $accountId, array $names): array
		{
		if ($names === [])
			{
			return [];
			}

		$marks  = [];
		$params = ['aid' => $accountId];

		foreach (array_values($names) as $n => $name)
			{
			$marks[]         = ":n{$n}";
			$params["n{$n}"] = $name;
			}

		$stmt = $this->pdo->prepare('SELECT storage_name FROM stored_files WHERE account_id = :aid AND storage_name IN (' . implode(',', $marks) . ')');
		$stmt->execute($params);

		return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
		}

	/** @param list<int> $ids */
	private function deleteComments(int $accountId, array $ids): void
		{
		foreach (array_chunk($ids, 500) as $chunk)
			{
			[$in, $params] = self::inList($chunk);
			$this->pdo->prepare("DELETE FROM comments WHERE account_id = :aid AND id IN ({$in})")->execute($params + ['aid' => $accountId]);
			}
		}

	/**
	 * @param array<string,int> $params
	 * @return list<int>
	 */
	private function ids(string $sql, array $params): array
		{
		$stmt = $this->pdo->prepare($sql);
		$stmt->execute($params);

		return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
		}

	/**
	 * @param callable(array<string,mixed>): array<string,mixed> $extra
	 * @return list<array<string,mixed>>
	 */
	private function due(string $sql, int $limit, callable $extra): array
		{
		$days = [];

		foreach ($this->pdo->query(
			"SELECT account_id, setting_value FROM settings WHERE setting_key = 'projects.bin_days'"
		)->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$days[(int) $r['account_id']] = Settings::check('projects.bin_days', (string) $r['setting_value']);
			}

		$default = Settings::definition('projects.bin_days')[3];
		$now     = (string) $this->pdo->query('SELECT NOW()')->fetchColumn();
		$out     = [];

		foreach ($this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$aid  = (int) $r['account_id'];
			$keep = $days[$aid] ?? $default;

			if (strtotime((string) $r['deleted_at'] . ' UTC') > strtotime($now . ' UTC') - $keep * 86400)
				{
				continue;
				}

			$out[] = ['accountId' => $aid, 'id' => (int) $r['id']] + $extra($r);

			if (count($out) >= $limit)
				{
				break;
				}
			}

		return $out;
		}

	/**
	 * @param list<int> $ids
	 * @return array{0:string, 1:array<string,int>}
	 */
	private static function inList(array $ids, string $prefix = 'i'): array
		{
		$marks  = [];
		$params = [];

		foreach (array_values($ids) as $n => $id)
			{
			$marks[]                 = ":{$prefix}{$n}";
			$params["{$prefix}{$n}"] = (int) $id;
			}

		return [implode(',', $marks), $params];
		}
	}
