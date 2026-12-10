<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Db\TenantRepository;

/**
 * file_kinds: an admin's added kinds and switched-off starting kinds
 * (C4 F2, §3). kind_key is an ending ('exe') or a warning case
 * ('case:office-macros'). Starting kinds live in kinds.php; a row adds a
 * kind or switches a starting one off; no row means kinds.php as written.
 *
 * Storage only: FileKindService (Part 4) asks FileKindRules::addable()
 * first, shows the warning and logs. A hand-written row for a refused
 * ending changes nothing: FileKindRules ignores it. Machinery: never on Deps.
 */
final class FileKindStore extends TenantRepository
	{
	protected function table(): string
		{
		return 'file_kinds';
		}

	/** @return array<string,string> kind_key => 'added'|'off', for FileKindRules */
	public function rows(): array
		{
		$out = [];

		foreach ($this->scoped('SELECT kind_key, state FROM {T} WHERE {SCOPE} ORDER BY kind_key')->fetchAll() as $r)
			{
			$out[(string) $r['kind_key']] = (string) $r['state'];
			}

		return $out;
		}

	/**
	 * Every row with who changed it last and when, for the File kinds page.
	 *
	 * @return array<string, array{state:string, by:string, at:string}>
	 */
	public function details(): array
		{
		$out = [];

		$rows = $this->scoped(
			'SELECT {T}.kind_key, {T}.state, {T}.changed_at, u.display_name FROM {T}'
			. ' LEFT JOIN users u ON u.id = {T}.changed_by_id AND u.account_id = {T}.account_id'
			. ' WHERE {SCOPE} ORDER BY {T}.kind_key'
			)->fetchAll();

		foreach ($rows as $r)
			{
			$out[(string) $r['kind_key']] = [
				'state' => (string) $r['state'],
				'by'    => (string) ($r['display_name'] ?? ''),
				'at'    => (string) $r['changed_at'],
				];
			}

		return $out;
		}

	public function set(string $key, string $state, int $by): void
		{
		self::checkKey($key);

		if ($state !== 'added' && $state !== 'off')
			{
			throw new \LogicException("A kind is 'added' or 'off', not \"{$state}\".");
			}

		$this->pdo->prepare(
			'INSERT INTO file_kinds (account_id, kind_key, state, changed_by_id, changed_at) VALUES (:a, :k, :s, :by, NOW())
			 ON DUPLICATE KEY UPDATE state = VALUES(state), changed_by_id = VALUES(changed_by_id), changed_at = VALUES(changed_at)'
		)->execute(['a' => $this->tenant->accountId(), 'k' => $key, 's' => $state, 'by' => $by]);
		}

	/** Back to kinds.php as written: an added kind removed, a starting kind switched on. */
	public function clear(string $key): bool
		{
		self::checkKey($key);

		return $this->scoped('DELETE FROM {T} WHERE {SCOPE} AND kind_key = :k', ['k' => $key])->rowCount() === 1;
		}

	/** An ending (FileKindRules::ENDING) or 'case:' and a case name. */
	private static function checkKey(string $key): void
		{
		$bare = str_starts_with($key, FileKindRules::CASE_PREFIX) ? substr($key, strlen(FileKindRules::CASE_PREFIX)) : $key;

		if (preg_match(FileKindRules::ENDING, $bare) !== 1)
			{
			throw new \LogicException("\"{$key}\" is not a kind key.");
			}
		}
	}
