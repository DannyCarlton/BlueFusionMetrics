<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Db\Transaction;
use Bfm\Core\Settings\Settings;

/**
 * Turns a checked upload into a saved file (C4 §4 step 12, §2), and builds
 * this account's FileIntake.
 *
 * Saving, in order:
 *   1. the checked files are moved onto disk under random names
 *      (FileIntake::store);
 *   2. in one transaction: the site total is checked again, holding a lock
 *      on the account's row (§4 step 10), so two uploads at once cannot
 *      both squeeze into the last space; the stored_files rows, the file
 *      (for a new one), the version and the current-version pointer are
 *      written; then $within runs: the caller's link row and log entry,
 *      so they are saved with the file or not at all;
 *   3. if anything in 2 fails, the files moved in 1 are deleted at once.
 *      If the server stops between 1 and 2, the sweep (§6) finds them:
 *      files on disk with no row, older than a day.
 *
 * Saving owns its transaction: inside someone else's, a later failure
 * there would leave files on disk that no row points at, so it refuses.
 * Several uploads can be saved in one (saveNewMany: a comment with its
 * files, all or none).
 *
 * Machinery: FileService (step 7) holds it, after deciding who may upload
 * where. Never on Deps.
 */
final class FileSaver
	{
	private ?FileKindRules $rules = null;
	private ?FileIntake $intake = null;

	public function __construct(
		private readonly FileStorage $storage,
		private readonly FilesConfig $config,
		private readonly Settings $settings,
		private readonly FileKindStore $kinds,
		private readonly StoredFileStore $stored,
		private readonly FileStore $files,
		private readonly FileVersionStore $versions,
		private readonly Transaction $tx,
	)
		{
		}

	// --------------------------------------------------- this account's rules

	/** kinds.php with this account's file_kinds rows. Read once per request. */
	public function rules(): FileKindRules
		{
		return $this->rules ??= new FileKindRules($this->kinds->rows());
		}

	/** After file_kinds changes in this request (the Settings page). */
	public function forgetRules(): void
		{
		$this->rules  = null;
		$this->intake = null;
		}

	/** The largest file accepted: files.max_mb, capped by PHP's own limit. */
	public function maxBytes(): int
		{
		return FileLimits::maxBytes($this->settings->int('files.max_mb'));
		}

	/** files.site_total_mb in bytes; 0 = no total. */
	public function siteTotalBytes(): int
		{
		return $this->settings->int('files.site_total_mb') * 1048576;
		}

	/**
	 * This account's intake: its kind rules, the largest file, the
	 * scanner config names, and the first check of the site total (step
	 * 10, without a lock: it turns away an upload early, before the work
	 * of saving; the locked check in save() is the one that holds).
	 */
	public function intake(): FileIntake
		{
		if ($this->intake !== null)
			{
			return $this->intake;
			}

		$total = $this->siteTotalBytes();
		$space = null;

		if ($total > 0)
			{
			$space = fn (int $bytes): string => self::spaceRefusal($bytes, $this->stored->total(), $total);
			}

		return $this->intake = new FileIntake($this->rules(), $this->storage, $this->config->scanner(), $this->maxBytes(), $space);
		}

	/**
	 * '' when $bytes more fit under the total, else the refusal. Says how
	 * much is left, not what anyone else stored.
	 */
	public static function spaceRefusal(int $bytes, int $used, int $total): string
		{
		if ($total <= 0 || $used + $bytes <= $total)
			{
			return '';
			}

		$left = max(0, $total - $used);

		return 'There is not enough space left for files on this site: this file needs ' . FileLimits::words($bytes)
			. ($left > 0 ? ', and ' . FileLimits::words($left) . ' is left.' : ', and none is left.')
			. ' The site\'s administrator can make more room.';
		}

	// ----------------------------------------------------------- saving

	/**
	 * A new file with version 1.
	 *
	 * @param array{kind:string, projectId:int, folderId:?int, authorId:int, writtenBy:?int} $place
	 *        authorId: whose file it is (Anna); writtenBy: who uploaded it for
	 *        them (Pat), or null
	 * @param callable(int $fileId, int $versionId): void $within the link row and log entry
	 * @return array{fileId:int, versionId:int, number:int}
	 */
	public function saveNew(CheckedUpload $c, array $place, callable $within): array
		{
		return $this->saveNewMany([$c], $place, static function (array $saved) use ($within): void
			{
			$within($saved[0]['fileId'], $saved[0]['versionId']);
			})[0];
		}

	/**
	 * Several new files in one place, each with version 1, in one
	 * transaction: all saved or none (a comment with its files, Q12 A).
	 * $within gets every result, in the order given, inside the same
	 * transaction.
	 *
	 * @param list<CheckedUpload> $uploads at least one
	 * @param array{kind:string, projectId:int, folderId:?int, authorId:int, writtenBy:?int} $place
	 * @param callable(list<array{fileId:int, versionId:int, number:int}>): void $within
	 * @return list<array{fileId:int, versionId:int, number:int}>
	 */
	public function saveNewMany(array $uploads, array $place, callable $within): array
		{
		$uploads = array_values($uploads);

		return $this->save($uploads, function (array $ids) use ($uploads, $place, $within): array
			{
			$out = [];

			foreach ($uploads as $n => $c)
				{
				$fileId = $this->files->insert($place['kind'], $place['projectId'], $place['folderId'], $c->name, $place['authorId'], $place['writtenBy']);
				$vid    = $this->versions->add($this->versionRow($c, $fileId, 1, $ids[$n], $place['authorId'], $place['writtenBy']));
				$this->files->setCurrentVersion($fileId, $vid);
				$out[] = ['fileId' => $fileId, 'versionId' => $vid, 'number' => 1];
				}

			$within($out);

			return $out;
			});
		}

	/**
	 * A new version of $fileId, which becomes the current one (Q3 B). The
	 * file's name stays; the version keeps the name it was uploaded as.
	 *
	 * @param callable(int $fileId, int $versionId): void $within the log entry
	 * @return array{fileId:int, versionId:int, number:int}
	 */
	public function saveVersion(CheckedUpload $c, int $fileId, int $authorId, ?int $writtenBy, callable $within): array
		{
		return $this->save([$c], function (array $ids) use ($c, $fileId, $authorId, $writtenBy, $within): array
			{
			$number = $this->versions->nextNumber($fileId);
			$vid    = $this->versions->add($this->versionRow($c, $fileId, $number, $ids[0], $authorId, $writtenBy));
			$this->files->setCurrentVersion($fileId, $vid);
			$within($fileId, $vid);

			return ['fileId' => $fileId, 'versionId' => $vid, 'number' => $number];
			});
		}

	/**
	 * Moves every upload onto disk, then runs $rows in one transaction
	 * with the stored_files rows written and the site total checked again
	 * under the lock. Any failure deletes everything moved, at once.
	 *
	 * @template T
	 * @param list<CheckedUpload> $uploads
	 * @param \Closure(list<array{main:int, original:?int, thumb:?int}>): T $rows one id set per upload, in order
	 * @return T
	 */
	private function save(array $uploads, \Closure $rows): mixed
		{
		if ($uploads === [])
			{
			throw new \LogicException('Nothing to save.');
			}

		if ($this->tx->isOpen())
			{
			foreach ($uploads as $c)
				{
				$this->storage->removeWorkDir($c->workDir);
				}

			throw new \LogicException('A file is saved in a transaction of its own; it cannot join one already open.');
			}

		$accountId = $this->stored->accountId();
		$moved     = [];

		try
			{
			foreach ($uploads as $c)
				{
				$moved[] = $this->intake()->store($c, $accountId);
				}
			}
		catch (\Throwable $e)
			{
			// store() cleaned up the one that failed; the ones before it are
			// on disk, the ones after it still in their work folders.
			$this->deleteMoved($accountId, $moved);

			foreach (array_slice($uploads, count($moved) + 1) as $c)
				{
				$this->storage->removeWorkDir($c->workDir);
				}

			throw $e;
			}

		try
			{
			return $this->tx->run(function () use ($moved, $rows): mixed
				{
				$bytes = 0;

				foreach ($moved as $blobs)
					{
					foreach ($blobs as $b)
						{
						$bytes += $b === null ? 0 : $b['size'];
						}
					}

				$total = $this->siteTotalBytes();

				if ($total > 0)
					{
					$refusal = self::spaceRefusal($bytes, $this->stored->lockedTotal(), $total);

					if ($refusal !== '')
						{
						throw new UploadRefused($refusal);
						}
					}

				$ids = [];

				foreach ($moved as $blobs)
					{
					$one = ['main' => 0, 'original' => null, 'thumb' => null];

					foreach ($blobs as $role => $b)
						{
						if ($b !== null)
							{
							$one[$role] = $this->stored->add($b['name'], $b['size'], $b['sha256']);
							}
						}

					$ids[] = $one;
					}

				return $rows($ids);
				});
			}
		catch (\Throwable $e)
			{
			$this->deleteMoved($accountId, $moved);

			throw $e;
			}
		}

	/**
	 * @param list<array<string, ?array{name:string,size:int,sha256:string}>> $moved FileIntake::store() results
	 */
	private function deleteMoved(int $accountId, array $moved): void
		{
		foreach ($moved as $blobs)
			{
			foreach ($blobs as $b)
				{
				if ($b !== null)
					{
					$this->storage->delete($accountId, $b['name']);
					}
				}
			}
		}

	/**
	 * @param array{main:int, original:?int, thumb:?int} $ids
	 * @return array<string,mixed>
	 */
	private function versionRow(CheckedUpload $c, int $fileId, int $number, array $ids, int $authorId, ?int $writtenBy): array
		{
		return [
			'fileId'               => $fileId,
			'number'               => $number,
			'storedFileId'         => $ids['main'],
			'originalStoredFileId' => $ids['original'],
			'thumbStoredFileId'    => $ids['thumb'],
			'uploadedName'         => $c->name,
			'ending'               => $c->kind->ending,
			'contentType'          => $c->type,
			'width'                => $c->width,
			'height'               => $c->height,
			'locationFound'        => $c->locationFound,
			'scanState'            => $c->scanState,
			'uploadedBy'           => $authorId,
			'writtenBy'            => $writtenBy,
			];
		}
	}
