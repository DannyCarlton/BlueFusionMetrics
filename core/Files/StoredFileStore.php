<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Db\TenantRepository;

/**
 * stored_files: one row per file on disk (C4 §2). The bytes are
 * FileStorage's; this is the record of them.
 *
 * No reference count (§2): a stored file may go when no version points at
 * it and it is not the account's logo (M3 Part 6b, SiteLogo), found by
 * query, so a count can never drift. The database's RESTRICT
 * keys from file_versions refuse the delete anyway if one still does.
 *
 * Storage only. Machinery: never on Deps.
 */
final class StoredFileStore extends TenantRepository
	{
	/** Every column of file_versions that points at a stored file (the account's logo is the one other user: SiteLogo). */
	private const VERSION_COLUMNS = ['stored_file_id', 'original_stored_file_id', 'thumb_stored_file_id'];

	protected function table(): string
		{
		return 'stored_files';
		}

	/**
	 * @param string $sha256 32 raw bytes
	 */
	public function add(string $name, int $size, string $sha256): int
		{
		if (preg_match(FileStorage::NAME, $name) !== 1 || strlen($sha256) !== 32 || $size < 0)
			{
			throw new \InvalidArgumentException('Not a stored file: name, size or SHA-256 is wrong.');
			}

		return $this->insertScoped([
			'storage_name' => $name,
			'size'         => $size,
			'sha256'       => $sha256,
			'created_at'   => (string) $this->unscoped('SELECT NOW()')->fetchColumn(),
			]);
		}

	/** @return array{id:int, name:string, size:int, sha256:string, createdAt:string}|null */
	public function find(int $id): ?array
		{
		$r = $this->scoped('SELECT * FROM {T} WHERE {SCOPE} AND id = :id', ['id' => $id])->fetch();

		return $r === false ? null : self::shape($r);
		}

	/**
	 * @param list<int> $ids
	 * @return array<int, array{id:int, name:string, size:int, sha256:string, createdAt:string}>
	 */
	public function findMany(array $ids): array
		{
		if ($ids === [])
			{
			return [];
			}

		[$in, $params] = self::inList($ids);
		$out = [];

		foreach ($this->scoped("SELECT * FROM {T} WHERE {SCOPE} AND id IN ({$in})", $params)->fetchAll() as $r)
			{
			$out[(int) $r['id']] = self::shape($r);
			}

		return $out;
		}

	/** Bytes all of this account's stored files take (Q10 B), read from its index alone. */
	public function total(): int
		{
		return (int) $this->scoped('SELECT COALESCE(SUM(size), 0) FROM {T} WHERE {SCOPE}')->fetchColumn();
		}

	/**
	 * The total, holding a lock on the account's row until the transaction
	 * ends (§4 step 10): a second upload asking the same waits here, then
	 * sees this one's files, so two cannot both squeeze into the last space.
	 * Only inside a transaction; outside one the lock would end at once.
	 */
	public function lockedTotal(): int
		{
		if (!$this->pdo->inTransaction())
			{
			throw new \LogicException('lockedTotal() holds a lock until the transaction ends; call it inside one.');
			}

		$this->unscoped('SELECT id FROM accounts WHERE id = :a FOR UPDATE', ['a' => $this->tenant->accountId()]);

		return $this->total();
		}

	/**
	 * Of $ids, those no version points at (as file, original or thumbnail)
	 * and that are not the account's logo.
	 *
	 * @param list<int> $ids
	 * @return list<int>
	 */
	public function unreferenced(array $ids): array
		{
		if ($ids === [])
			{
			return [];
			}

		[$in, $params] = self::inList($ids);

		return array_map('intval', $this->scoped(
			"SELECT {T}.id FROM {T} WHERE {SCOPE} AND {T}.id IN ({$in}) AND NOT " . self::inUse(),
			$params,
		)->fetchAll(\PDO::FETCH_COLUMN));
		}

	/**
	 * Purge step 5 (§6): removes the rows of those of $ids nothing points
	 * at, and returns their names, for FileStorage::delete() once the
	 * transaction has committed (step 6). A stored file a copied project
	 * still uses (Q5, P-3) stays.
	 *
	 * @param list<int> $ids
	 * @return list<string> names whose rows were removed
	 */
	public function removeUnreferenced(array $ids): array
		{
		$gone = $this->unreferenced($ids);

		if ($gone === [])
			{
			return [];
			}

		[$in, $params] = self::inList($gone);
		$names = array_map('strval', $this->scoped(
			"SELECT storage_name FROM {T} WHERE {SCOPE} AND id IN ({$in}) FOR UPDATE",
			$params,
		)->fetchAll(\PDO::FETCH_COLUMN));

		$this->scoped("DELETE FROM {T} WHERE {SCOPE} AND id IN ({$in})", $params);

		return $names;
		}

	/**
	 * Rows nothing points at, oldest first: what a stop between saving the
	 * stored row and its version would leave (the sweep and file-check
	 * report them).
	 *
	 * @return list<array{id:int, name:string, size:int, sha256:string, createdAt:string}>
	 */
	public function orphans(int $limit = 500): array
		{
		return array_map(self::shape(...), $this->scoped(
			'SELECT {T}.* FROM {T} WHERE {SCOPE} AND NOT ' . self::inUse()
			. ' ORDER BY {T}.id LIMIT ' . max(1, min(5000, $limit)),
		)->fetchAll());
		}

	/**
	 * Which of these names have a row (the sweep: a file on disk without
	 * one, older than a day, is a leftover).
	 *
	 * @param list<string> $names
	 * @return list<string>
	 */
	public function known(array $names): array
		{
		$names = array_values(array_filter($names, static fn (string $n): bool => preg_match(FileStorage::NAME, $n) === 1));

		if ($names === [])
			{
			return [];
			}

		$marks  = [];
		$params = [];

		foreach ($names as $n => $name)
			{
			$marks[]         = ":n{$n}";
			$params["n{$n}"] = $name;
			}

		return array_map('strval', $this->scoped(
			'SELECT storage_name FROM {T} WHERE {SCOPE} AND storage_name IN (' . implode(',', $marks) . ')',
			$params,
		)->fetchAll(\PDO::FETCH_COLUMN));
		}

	public function accountId(): int
		{
		return $this->tenant->accountId();
		}

	// ------------------------------------------------------------ helpers

	/**
	 * "{T}.id is in use": a version points at it (as file, original or
	 * thumbnail), or it is the account's logo (M3 Part 6b, SiteLogo). For
	 * "AND NOT ...".
	 */
	private static function inUse(): string
		{
		$or = implode(' OR ', array_map(static fn (string $c): string => "v.`{$c}` = {T}.id", self::VERSION_COLUMNS));

		return "(EXISTS (SELECT 1 FROM file_versions v WHERE v.account_id = {T}.account_id AND ({$or})) OR "
			. \Bfm\Core\Settings\SiteLogo::referencedSql('{T}') . ')';
		}

	/**
	 * @param array<string,mixed> $r
	 * @return array{id:int, name:string, size:int, sha256:string, createdAt:string}
	 */
	private static function shape(array $r): array
		{
		return [
			'id'        => (int) $r['id'],
			'name'      => (string) $r['storage_name'],
			'size'      => (int) $r['size'],
			'sha256'    => (string) $r['sha256'],
			'createdAt' => (string) $r['created_at'],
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
