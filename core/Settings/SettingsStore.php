<?php
declare(strict_types=1);

namespace Bfm\Core\Settings;

use Bfm\Core\Db\TenantRepository;

/**
 * settings: one stored value per account and setting name (C1 P-2 B; the
 * start of C8's settings). A missing row means "the default in code".
 *
 * Storage only: Settings decides what a value may be and reads it typed;
 * SettingsService checks permission and logs. Machinery: never on Deps.
 */
final class SettingsStore extends TenantRepository
	{
	protected function table(): string
		{
		return 'settings';
		}

	public function get(string $key): ?string
		{
		$v = $this->scoped(
			'SELECT setting_value FROM {T} WHERE {SCOPE} AND setting_key = :k',
			['k' => $key],
		)->fetchColumn();

		return $v === false || $v === null ? null : (string) $v;
		}

	public function set(string $key, string $value, ?int $by): void
		{
		$stmt = $this->pdo->prepare(
			'INSERT INTO settings (account_id, setting_key, setting_value, updated_by_id, updated_at)
			 VALUES (:aid, :k, :v, :by, NOW())
			 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by_id = VALUES(updated_by_id),
			   updated_at = VALUES(updated_at)'
		);

		$stmt->execute(['aid' => $this->tenant->accountId(), 'k' => $key, 'v' => $value, 'by' => $by]);
		}

	/**
	 * Removes this account's row for $key, so the default in code applies
	 * again (M3 Part 6b: no logo). True when a row was there.
	 */
	public function delete(string $key): bool
		{
		return $this->scoped('DELETE FROM {T} WHERE {SCOPE} AND setting_key = :k', ['k' => $key])->rowCount() > 0;
		}
	}
