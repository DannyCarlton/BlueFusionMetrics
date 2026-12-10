<?php
declare(strict_types=1);

namespace Bfm\Core\Auth\Passkey;

use Bfm\Core\Db\TenantRepository;

/**
 * The passkeys table.
 *
 * Machinery for PasskeyService: never placed on Deps. Every query is scoped
 * to the current account, and every per-user change also names the user in
 * its WHERE, so a forged passkey id cannot rename or remove someone else's
 * passkey (the SessionStore::endForUser rule).
 *
 * credential_id is stored as unpadded base64url of the raw id, always
 * written by Base64Url::encode(), so one id has exactly one stored form.
 */
final class PasskeyStore extends TenantRepository
	{
	/** base64url of 191 bytes is 255 characters: the column's size. */
	public const MAX_ID_BYTES = 191;
	public const MAX_LABEL = 100;

	protected function table(): string
		{
		return 'passkeys';
		}

	/**
	 * @return int the new row's id
	 * @throws PasskeyError when the credential id is already registered
	 */
	public function add(int $userId, string $credentialId, CoseKey $key, int $signCount, string $label): int
		{
		if (\strlen($credentialId) > self::MAX_ID_BYTES)
			{
			throw new \InvalidArgumentException('Credential id longer than ' . self::MAX_ID_BYTES . ' bytes.');
			}

		try
			{
			return $this->insertScoped([
				'user_id'       => $userId,
				'credential_id' => Base64Url::encode($credentialId),
				'public_key'    => $key->stored,
				'algorithm'     => $key->algorithm,
				'sign_count'    => $signCount,
				'label'         => $label,
				'created_at'    => (string) $this->unscoped('SELECT NOW()')->fetchColumn(),
			]);
			}
		catch (\PDOException $e)
			{
			// 23000: the unique index on credential_id. Also covers the same
			// id in another account, which a scoped check could not see.
			if ($e->getCode() === '23000')
				{
				throw new PasskeyError('This passkey is already registered.', 'Duplicate credential id.', $e);
				}
			throw $e;
			}
		}

	/**
	 * What a login needs: the key, the stored count, and whether the user
	 * may log in. Null when no passkey in this account has that id.
	 *
	 * @return array{id:int, userId:int, algorithm:int, publicKey:string, signCount:int, active:bool}|null
	 */
	public function findForLogin(string $credentialId): ?array
		{
		if ($credentialId === '' || \strlen($credentialId) > self::MAX_ID_BYTES)
			{
			return null;
			}

		$row = $this->scoped(
			'SELECT {T}.id, {T}.user_id, {T}.algorithm, {T}.public_key, {T}.sign_count, u.is_active'
			. ' FROM {T} JOIN users u ON u.id = {T}.user_id AND u.account_id = {T}.account_id'
			. ' WHERE {SCOPE} AND {T}.credential_id = :cid LIMIT 1',
			['cid' => Base64Url::encode($credentialId)],
		)->fetch();

		if ($row === false)
			{
			return null;
			}

		return [
			'id'        => (int) $row['id'],
			'userId'    => (int) $row['user_id'],
			'algorithm' => (int) $row['algorithm'],
			'publicKey' => (string) $row['public_key'],
			'signCount' => (int) $row['sign_count'],
			'active'    => (bool) $row['is_active'],
		];
		}

	/** After a good login: the device's new count, and when it was used. */
	public function recordUse(int $passkeyId, int $signCount): void
		{
		$this->scoped(
			'UPDATE {T} SET sign_count = :c, last_used_at = NOW(), updated_at = NOW()'
			. ' WHERE {SCOPE} AND id = :id',
			['c' => $signCount, 'id' => $passkeyId],
		);
		}

	/**
	 * The raw credential ids a user already has, for excludeCredentials (the
	 * browser then refuses to make a second passkey on the same device).
	 *
	 * @return list<string>
	 */
	public function credentialIdsFor(int $userId): array
		{
		$ids = $this->scoped(
			'SELECT credential_id FROM {T} WHERE {SCOPE} AND user_id = :u ORDER BY id',
			['u' => $userId],
		)->fetchAll(\PDO::FETCH_COLUMN);

		$raw = [];

		foreach ($ids as $id)
			{
			$bytes = Base64Url::decode((string) $id);
			if ($bytes !== null)
				{
				$raw[] = $bytes;
				}
			}

		return $raw;
		}

	/**
	 * A user's passkeys, for the account page. Times are database-clock
	 * Unix seconds. No key material.
	 *
	 * @return list<array{id:int, label:string, algorithm:int, createdUnix:int, lastUsedUnix:?int}>
	 */
	public function listFor(int $userId): array
		{
		$rows = $this->scoped(
			'SELECT id, label, algorithm, UNIX_TIMESTAMP(created_at) AS c, UNIX_TIMESTAMP(last_used_at) AS u'
			. ' FROM {T} WHERE {SCOPE} AND user_id = :u ORDER BY id',
			['u' => $userId],
		)->fetchAll();

		return array_map(static fn (array $r): array => [
			'id'           => (int) $r['id'],
			'label'        => (string) $r['label'],
			'algorithm'    => (int) $r['algorithm'],
			'createdUnix'  => (int) $r['c'],
			'lastUsedUnix' => $r['u'] === null ? null : (int) $r['u'],
		], $rows);
		}

	/** @return bool false when the user has no passkey with that id */
	public function rename(int $userId, int $passkeyId, string $label): bool
		{
		$stmt = $this->scoped(
			'UPDATE {T} SET label = :l, updated_at = NOW() WHERE {SCOPE} AND user_id = :u AND id = :id',
			['l' => $label, 'u' => $userId, 'id' => $passkeyId],
		);

		// MySQL counts a row whose value did not change as not affected, so
		// "same name again" is confirmed by a lookup, not by rowCount().
		return $stmt->rowCount() === 1 || $this->owns($userId, $passkeyId);
		}

	/** @return bool false when the user has no passkey with that id */
	public function remove(int $userId, int $passkeyId): bool
		{
		return $this->scoped(
			'DELETE FROM {T} WHERE {SCOPE} AND user_id = :u AND id = :id',
			['u' => $userId, 'id' => $passkeyId],
		)->rowCount() === 1;
		}

	public function countFor(int $userId): int
		{
		return (int) $this->scoped(
			'SELECT COUNT(*) FROM {T} WHERE {SCOPE} AND user_id = :u',
			['u' => $userId],
		)->fetchColumn();
		}

	private function owns(int $userId, int $passkeyId): bool
		{
		return $this->scoped(
			'SELECT 1 FROM {T} WHERE {SCOPE} AND user_id = :u AND id = :id',
			['u' => $userId, 'id' => $passkeyId],
		)->fetchColumn() !== false;
		}

	/**
	 * A label as stored: control characters removed, runs of whitespace made
	 * one space, trimmed, cut to MAX_LABEL characters. May come back empty;
	 * the caller supplies a default then.
	 */
	public static function cleanLabel(string $label): string
		{
		if (!mb_check_encoding($label, 'UTF-8'))
			{
			return '';
			}

		$label = (string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $label);
		$label = trim((string) preg_replace('/\s+/u', ' ', $label));

		return mb_substr($label, 0, self::MAX_LABEL, 'UTF-8');
		}
	}
