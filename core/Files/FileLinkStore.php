<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Db\TenantRepository;

/**
 * file_links: no-login links (C4 Q14 B, §7). Each gives one version of
 * one file (P-2 A). The code itself is shown once and never stored: only
 * its SHA-256, as reset tokens (B2).
 *
 * Storage only: FileLinkService (step 10) checks files.links_on, who may
 * make one, the rate limit, and that the file is still there and its
 * project not archived. Machinery: never on Deps.
 */
final class FileLinkStore extends TenantRepository
	{
	protected function table(): string
		{
		return 'file_links';
		}

	/**
	 * @param string $codeHash 32 raw bytes: hash('sha256', $code, true)
	 * @param int $days 1-90 (files.link_days, or shorter)
	 */
	public function create(int $fileId, int $versionId, string $codeHash, int $createdBy, int $days): int
		{
		if (strlen($codeHash) !== 32 || $days < 1 || $days > 90)
			{
			throw new \InvalidArgumentException('A link needs a 32-byte code hash and 1 to 90 days.');
			}

		$times = $this->unscoped('SELECT NOW() AS t_now, NOW() + INTERVAL ' . $days . ' DAY AS t_expires')->fetch();

		return $this->insertScoped([
			'file_id'       => $fileId,
			'version_id'    => $versionId,
			'code_hash'     => $codeHash,
			'created_by_id' => $createdBy,
			'created_at'    => (string) $times['t_now'],
			'expires_at'    => (string) $times['t_expires'],
			]);
		}

	/**
	 * The link a code's hash belongs to, or null. 'live' is false once it
	 * has been withdrawn or has expired; the page answers both with 404.
	 *
	 * @return array<string,mixed>|null
	 */
	public function findByHash(string $codeHash): ?array
		{
		$r = $this->scoped(
			'SELECT {T}.*, ({T}.withdrawn_at IS NULL AND {T}.expires_at > NOW()) AS live FROM {T} WHERE {SCOPE} AND code_hash = :h',
			['h' => $codeHash],
		)->fetch();

		return $r === false ? null : self::shape($r);
		}

	/** @return array<string,mixed>|null */
	public function find(int $id): ?array
		{
		$r = $this->scoped(
			'SELECT {T}.*, ({T}.withdrawn_at IS NULL AND {T}.expires_at > NOW()) AS live FROM {T} WHERE {SCOPE} AND id = :id',
			['id' => $id],
		)->fetch();

		return $r === false ? null : self::shape($r);
		}

	/** One file's links, newest first. @return list<array<string,mixed>> */
	public function forFile(int $fileId): array
		{
		return array_map(self::shape(...), $this->scoped(
			'SELECT {T}.*, ({T}.withdrawn_at IS NULL AND {T}.expires_at > NOW()) AS live FROM {T} WHERE {SCOPE} AND file_id = :f ORDER BY id DESC',
			['f' => $fileId],
		)->fetchAll());
		}

	/** Counts one use of a live link. False when it is no longer live. */
	public function used(int $id): bool
		{
		return $this->scoped(
			'UPDATE {T} SET use_count = use_count + 1, last_used_at = NOW()'
			. ' WHERE {SCOPE} AND id = :id AND withdrawn_at IS NULL AND expires_at > NOW()',
			['id' => $id],
		)->rowCount() === 1;
		}

	public function withdraw(int $id, ?int $by): bool
		{
		return $this->scoped(
			'UPDATE {T} SET withdrawn_at = NOW(), withdrawn_by_id = :by WHERE {SCOPE} AND id = :id AND withdrawn_at IS NULL',
			['by' => $by, 'id' => $id],
		)->rowCount() === 1;
		}

	/**
	 * Shortens a link's life (the maker may, §7); never lengthens it.
	 */
	public function expireBy(int $id, string $at): bool
		{
		return $this->scoped(
			'UPDATE {T} SET expires_at = :at WHERE {SCOPE} AND id = :id AND expires_at > :at2',
			['at' => $at, 'id' => $id, 'at2' => $at],
		)->rowCount() === 1;
		}

	/** @return array<string,mixed> */
	private static function shape(array $r): array
		{
		$int = static fn (mixed $v): ?int => $v === null ? null : (int) $v;
		$str = static fn (mixed $v): ?string => $v === null ? null : (string) $v;

		return [
			'id'          => (int) $r['id'],
			'fileId'      => (int) $r['file_id'],
			'versionId'   => (int) $r['version_id'],
			'createdBy'   => (int) $r['created_by_id'],
			'createdAt'   => (string) $r['created_at'],
			'expiresAt'   => (string) $r['expires_at'],
			'withdrawnAt' => $str($r['withdrawn_at']),
			'withdrawnBy' => $int($r['withdrawn_by_id']),
			'useCount'    => (int) $r['use_count'],
			'lastUsedAt'  => $str($r['last_used_at']),
			'live'        => (bool) $r['live'],
			];
		}
	}
