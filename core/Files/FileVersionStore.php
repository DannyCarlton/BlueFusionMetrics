<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Db\TenantRepository;

/**
 * file_versions: every upload of a file (C4 §2, Q3 B). Each points at up
 * to three stored files: the file people get (the redrawn copy, for
 * pictures), the untouched original (Q8 C) and the thumbnail.
 *
 * Storage only. Machinery: never on Deps.
 */
final class FileVersionStore extends TenantRepository
	{
	public const SCAN_STATES = ['none', 'pending', 'clean'];

	protected function table(): string
		{
		return 'file_versions';
		}

	/**
	 * Versions waiting for the virus scanner (scan_state 'pending'; nobody
	 * can download them), for the Files settings page (step 15).
	 */
	public function pendingCount(): int
		{
		return (int) $this->scoped("SELECT COUNT(*) FROM {T} WHERE {SCOPE} AND scan_state = 'pending'")->fetchColumn();
		}

	/**
	 * The number the next version of a file gets: 1, 2, 3... Locks the
	 * file's row until the transaction ends, so two new versions of one
	 * file uploaded at once get different numbers.
	 */
	public function nextNumber(int $fileId): int
		{
		if (!$this->pdo->inTransaction())
			{
			throw new \LogicException('nextNumber() locks the file until the transaction ends; call it inside one.');
			}

		$locked = $this->pdo->prepare('SELECT id FROM files WHERE account_id = :a AND id = :f FOR UPDATE');
		$locked->execute(['a' => $this->tenant->accountId(), 'f' => $fileId]);

		if ($locked->fetchColumn() === false)
			{
			throw new \LogicException("No file {$fileId} in this account.");
			}

		return 1 + (int) $this->scoped(
			'SELECT COALESCE(MAX(number), 0) FROM {T} WHERE {SCOPE} AND file_id = :f',
			['f' => $fileId],
		)->fetchColumn();
		}

	/**
	 * @param array{fileId:int, number:int, storedFileId:int, originalStoredFileId:?int, thumbStoredFileId:?int,
	 *              uploadedName:string, ending:string, contentType:string, width:?int, height:?int,
	 *              locationFound:bool, scanState:string, uploadedBy:int, writtenBy:?int} $v
	 */
	public function add(array $v): int
		{
		if (!in_array($v['scanState'], self::SCAN_STATES, true))
			{
			throw new \LogicException("Scan state \"{$v['scanState']}\" is not one of " . implode(', ', self::SCAN_STATES) . '.');
			}

		return $this->insertScoped([
			'file_id'                 => $v['fileId'],
			'number'                  => $v['number'],
			'stored_file_id'          => $v['storedFileId'],
			'original_stored_file_id' => $v['originalStoredFileId'],
			'thumb_stored_file_id'    => $v['thumbStoredFileId'],
			'uploaded_name'           => $v['uploadedName'],
			'ending'                  => $v['ending'],
			'content_type'            => $v['contentType'],
			'width'                   => $v['width'],
			'height'                  => $v['height'],
			'location_found'          => $v['locationFound'] ? 1 : 0,
			'scan_state'              => $v['scanState'],
			'uploaded_by_id'          => $v['uploadedBy'],
			'written_by_id'           => $v['writtenBy'],
			'created_at'              => (string) $this->unscoped('SELECT NOW()')->fetchColumn(),
			]);
		}

	/** @return array<string,mixed>|null */
	public function find(int $id): ?array
		{
		$r = $this->scoped('SELECT * FROM {T} WHERE {SCOPE} AND id = :id', ['id' => $id])->fetch();

		return $r === false ? null : self::shape($r);
		}

	/** One file's version by its number (…/download?v=2), or null. @return array<string,mixed>|null */
	public function findNumber(int $fileId, int $number): ?array
		{
		$r = $this->scoped(
			'SELECT * FROM {T} WHERE {SCOPE} AND file_id = :f AND number = :n',
			['f' => $fileId, 'n' => $number],
		)->fetch();

		return $r === false ? null : self::shape($r);
		}

	/** A file's current version (files.current_version_id), or null. @return array<string,mixed>|null */
	public function current(int $fileId): ?array
		{
		$r = $this->scoped(
			'SELECT {T}.* FROM {T} JOIN files f ON f.current_version_id = {T}.id AND f.id = {T}.file_id AND f.account_id = {T}.account_id'
			. ' WHERE {SCOPE} AND f.id = :f',
			['f' => $fileId],
		)->fetch();

		return $r === false ? null : self::shape($r);
		}

	/**
	 * Current versions of many files in one query (lists of files).
	 *
	 * @param list<int> $fileIds
	 * @return array<int, array<string,mixed>> file id => version
	 */
	public function currentOf(array $fileIds): array
		{
		if ($fileIds === [])
			{
			return [];
			}

		[$in, $params] = self::inList($fileIds);
		$out = [];

		foreach ($this->scoped(
			'SELECT {T}.* FROM {T} JOIN files f ON f.current_version_id = {T}.id AND f.id = {T}.file_id AND f.account_id = {T}.account_id'
			. " WHERE {SCOPE} AND f.id IN ({$in})",
			$params,
		)->fetchAll() as $r)
			{
			$out[(int) $r['file_id']] = self::shape($r);
			}

		return $out;
		}

	/** Newest first. @return list<array<string,mixed>> */
	public function forFile(int $fileId): array
		{
		return array_map(self::shape(...), $this->scoped(
			'SELECT * FROM {T} WHERE {SCOPE} AND file_id = :f ORDER BY number DESC',
			['f' => $fileId],
		)->fetchAll());
		}

	/**
	 * Removes one version (file.any, at once, no bin). The caller first
	 * makes sure it is not the current one, and afterwards offers its
	 * stored files to StoredFileStore::removeUnreferenced().
	 *
	 * @return list<int> the stored files it pointed at
	 */
	public function remove(int $id): array
		{
		$v = $this->find($id);

		if ($v === null)
			{
			return [];
			}

		$this->scoped('DELETE FROM {T} WHERE {SCOPE} AND id = :id', ['id' => $id]);

		return self::storedIdsOf($v);
		}

	/**
	 * Every stored file the versions of these files point at (purging
	 * files: these are offered to removeUnreferenced() afterwards).
	 *
	 * @param list<int> $fileIds
	 * @return list<int>
	 */
	public function storedIdsForFiles(array $fileIds): array
		{
		if ($fileIds === [])
			{
			return [];
			}

		[$in, $params] = self::inList($fileIds);
		$ids = [];

		foreach ($this->scoped("SELECT * FROM {T} WHERE {SCOPE} AND file_id IN ({$in})", $params)->fetchAll() as $r)
			{
			array_push($ids, ...self::storedIdsOf(self::shape($r)));
			}

		return array_values(array_unique($ids));
		}

	public function setScanState(int $id, string $state): bool
		{
		if (!in_array($state, self::SCAN_STATES, true))
			{
			throw new \LogicException("Scan state \"{$state}\" is not one of " . implode(', ', self::SCAN_STATES) . '.');
			}

		return $this->scoped(
			'UPDATE {T} SET scan_state = :s WHERE {SCOPE} AND id = :id',
			['s' => $state, 'id' => $id],
		)->rowCount() === 1;
		}

	/** Versions waiting for the virus scanner (Q9 B), oldest first. @return list<array<string,mixed>> */
	public function pending(int $limit = 50): array
		{
		return array_map(self::shape(...), $this->scoped(
			"SELECT * FROM {T} WHERE {SCOPE} AND scan_state = 'pending' ORDER BY id LIMIT " . max(1, min(500, $limit)),
		)->fetchAll());
		}

	/**
	 * The file people get is itself an untouched original (§7): a phone
	 * photo (HEIC), a picture that could not be redrawn, or (E2 6d) a TIFF
	 * or Photoshop file carrying a location. A redrawn
	 * picture always keeps its original beside it, so a picture kind with
	 * no original is one that was not redrawn. Such a version is download
	 * only, and only for those the originals rule allows.
	 *
	 * @param array<string,mixed> $v a shape() row
	 */
	/** Endings never redrawn whose versions follow the originals rule when they carry a location (finding 25). */
	public const LOCATION_ORIGINALS = ['tif', 'tiff', 'psd'];

	public static function isUntouchedOriginal(array $v): bool
		{
		$kind = FileKindRules::data()['starting'][$v['ending']] ?? null;

		if ($kind === null)
			{
			return false;
			}

		if ((bool) ($kind['originals_only'] ?? false))
			{
			return true;
			}

		// E2 6d (finding 25): a TIFF or Photoshop file is never redrawn, so
		// one found to carry a location is kept for the originals rule too.
		if (in_array($v['ending'], self::LOCATION_ORIGINALS, true) && (bool) ($v['locationFound'] ?? false))
			{
			return true;
			}

		return $kind['show'] === 'picture' && $v['originalStoredFileId'] === null;
		}

	/**
	 * @param array<string,mixed> $v
	 * @return list<int>
	 */
	public static function storedIdsOf(array $v): array
		{
		return array_values(array_filter(
			[$v['storedFileId'], $v['originalStoredFileId'], $v['thumbStoredFileId']],
			static fn (?int $id): bool => $id !== null,
			));
		}

	// ------------------------------------------------------------ helpers

	/** @return array<string,mixed> */
	private static function shape(array $r): array
		{
		$int = static fn (mixed $v): ?int => $v === null ? null : (int) $v;

		return [
			'id'                   => (int) $r['id'],
			'fileId'               => (int) $r['file_id'],
			'number'               => (int) $r['number'],
			'storedFileId'         => (int) $r['stored_file_id'],
			'originalStoredFileId' => $int($r['original_stored_file_id']),
			'thumbStoredFileId'    => $int($r['thumb_stored_file_id']),
			'uploadedName'         => (string) $r['uploaded_name'],
			'ending'               => (string) $r['ending'],
			'contentType'          => (string) $r['content_type'],
			'width'                => $int($r['width']),
			'height'               => $int($r['height']),
			'locationFound'        => (bool) $r['location_found'],
			'scanState'            => (string) $r['scan_state'],
			'uploadedBy'           => (int) $r['uploaded_by_id'],
			'writtenBy'            => $int($r['written_by_id']),
			'createdAt'            => (string) $r['created_at'],
			];
		}

	/**
	 * @param list<int> $ids
	 * @return array{0:string, 1:array<string,int>}
	 */
	private static function inList(array $ids): array
		{
		$marks  = [];
		$params = [];

		foreach (array_values($ids) as $n => $id)
			{
			$marks[]         = ":i{$n}";
			$params["i{$n}"] = (int) $id;
			}

		return [implode(',', $marks), $params];
		}
	}
