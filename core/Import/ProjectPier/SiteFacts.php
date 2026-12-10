<?php
declare(strict_types=1);

namespace Bfm\Core\Import\ProjectPier;

use Bfm\Core\Permissions\StartingRoles;
use PDO;

/**
 * What the plan needs to know about the account the import goes into (E1
 * Part 2): the account, its first Owner (who acts for the import, Q3 A),
 * its people (to match by email, Q4 A, and to keep new login names apart)
 * and the starting roles the import gives (Q5 A). Read only: --check
 * writes nothing to the site.
 */
final class SiteFacts
	{
	/** The starting roles the import gives, by role_key (Q4 A, Q5 A), and the Limit made people get. */
	public const ROLE_KEYS = ['admin', 'member', 'lead', 'contributor', 'commenter', 'viewer', 'full'];

	/**
	 * Settings rows an import leaves (Part 3, Q13 A): one per project it made
	 * and one per person it made, each naming the ProjectPier database, prefix
	 * and row it came from. The project rows refuse a second import of the
	 * same database while those projects are here (the bin included); the
	 * person rows let a later import of it find the people the first made.
	 */
	public const KEY_PROJECT = 'import.projectpier.project.';
	public const KEY_PERSON  = 'import.projectpier.person.';

	/**
	 * @param array{id:int, name:string, slug:string, timezone:string} $account
	 * @param array{id:int, name:string, login:string} $owner
	 * @param list<array{id:int, login:string, contact:?string, name:string, active:bool, removed:bool}> $people
	 * @param array<string, ?array{id:int, name:string}> $roles role_key => the role, null if deleted
	 * @param list<string> $stops why the import cannot go ahead
	 * @param array{projects: array<int, array{database:string, prefix:string, pp:int, key:string, name:string, binned:bool}>, people: array<int, array{database:string, prefix:string, pp:int}>} $imported
	 *        what earlier imports made that is still here: site project id or site person id => where it came from
	 */
	public function __construct(
		public readonly array $account,
		public readonly array $owner,
		public readonly array $people,
		public readonly array $roles,
		public readonly string $host,
		public readonly array $stops,
		public readonly array $imported = ['projects' => [], 'people' => []],
		private readonly ?\Closure $nameKey = null,
	)
		{
		}

	/**
	 * A folder's or file's name as this site's database compares it (the
	 * folders.name column's own collation: letter case and accents aside),
	 * so Planner gives "(2)" exactly where the database would refuse the
	 * same name twice in one place. Asked of the database, not of intl's
	 * Collator (E2 decisions 7 A, 12-10). Without a database to ask, case
	 * only.
	 */
	public function nameKey(string $name): string
		{
		$key = $this->nameKey === null ? null : ($this->nameKey)($name);

		return is_string($key) ? $key : 'c:' . mb_strtolower(trim($name), 'UTF-8');
		}

	/**
	 * @param string $which the account's number or its slug
	 * @throws SourceRefused when there is no such account or it has no Owner
	 */
	public static function read(PDO $pdo, string $which, string $appUrl): self
		{
		$st = ctype_digit($which)
			? $pdo->prepare('SELECT id, name, slug, timezone FROM accounts WHERE id = ?')
			: $pdo->prepare('SELECT id, name, slug, timezone FROM accounts WHERE slug = ?');
		$st->execute([ctype_digit($which) ? (int) $which : $which]);
		$a = $st->fetch(PDO::FETCH_ASSOC);

		if ($a === false)
			{
			$list = [];

			foreach ($pdo->query('SELECT id, slug, name FROM accounts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $r)
				{
				$list[] = $r['id'] . ' (' . $r['slug'] . ', ' . $r['name'] . ')';
				}

			throw new SourceRefused('No account ' . $which . ' on this site. Accounts: ' . ($list === [] ? 'none' : implode('; ', $list)) . '.');
			}

		$account = ['id' => (int) $a['id'], 'name' => (string) $a['name'], 'slug' => (string) $a['slug'], 'timezone' => (string) $a['timezone']];

		$st = $pdo->prepare('SELECT id, display_name, login_name FROM users WHERE account_id = ? AND is_owner = 1 AND is_active = 1 ORDER BY id LIMIT 1');
		$st->execute([$account['id']]);
		$o = $st->fetch(PDO::FETCH_ASSOC);

		if ($o === false)
			{
			throw new SourceRefused('Account ' . $account['id'] . ' (' . $account['name'] . ') has no Owner who is switched on to act for the import.');
			}

		$owner = ['id' => (int) $o['id'], 'name' => (string) $o['display_name'], 'login' => (string) $o['login_name']];

		$people = [];
		$st     = $pdo->prepare('SELECT id, login_name, contact_email, display_name, is_active, details_removed_at FROM users WHERE account_id = ? ORDER BY id');
		$st->execute([$account['id']]);

		foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$people[] = ['id' => (int) $r['id'], 'login' => (string) $r['login_name'], 'contact' => $r['contact_email'] === null ? null : (string) $r['contact_email'],
				'name' => (string) $r['display_name'], 'active' => (int) $r['is_active'] === 1, 'removed' => $r['details_removed_at'] !== null];
			}

		$defs  = StartingRoles::definitions();
		$roles = [];
		$stops = [];
		$st    = $pdo->prepare('SELECT id, name, scope FROM roles WHERE account_id = ? AND role_key = ?');

		foreach (self::ROLE_KEYS as $key)
			{
			$st->execute([$account['id'], $key]);
			$r = $st->fetch(PDO::FETCH_ASSOC);
			[$scope, $name] = $defs[$key];

			if ($r === false)
				{
				$roles[$key] = null;
				$stops[]     = 'The starting ' . self::scopeWords($scope) . ' ' . $name
					. ' has been deleted in this account; the import gives it. Make ' . ($scope === StartingRoles::SCOPE_LIMIT ? 'a Limit' : 'a role') . ' named ' . $name . ' again, or import into another account.';
				continue;
				}

			$roles[$key] = ['id' => (int) $r['id'], 'name' => (string) $r['name']];

			if ((string) $r['name'] !== $name)
				{
				$stops[] = 'The starting ' . self::scopeWords($scope) . ' ' . $name . ' has been renamed "'
					. $r['name'] . '" in this account, so what it allows may have changed too; the import gives it. Name it ' . $name . ' again, or import into another account.';
				}
			}

		$host = strtolower((string) parse_url($appUrl, PHP_URL_HOST));

		return new self($account, $owner, $people, $roles, $host, $stops, self::imported($pdo, $account['id']), self::nameKeys($pdo));
		}

	/**
	 * nameKey()'s question to the database: WEIGHT_STRING() under the
	 * collation folders.name was made with (one query a name, remembered).
	 * Null when the database cannot say (no such column; a server without
	 * WEIGHT_STRING); a failing query later answers null and nameKey()
	 * falls back.
	 */
	private static function nameKeys(PDO $pdo): ?\Closure
		{
		try
			{
			$collation = $pdo->query("SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'folders' AND COLUMN_NAME = 'name'")->fetchColumn();

			if (!is_string($collation) || preg_match('/\A[A-Za-z0-9_]+\z/', $collation) !== 1)
				{
				return null;
				}

			$st = $pdo->prepare('SELECT HEX(WEIGHT_STRING(CONVERT(? USING utf8mb4) COLLATE ' . $collation . '))');
			$st->execute(['Probe']);
			$probe = $st->fetchColumn();
			$st->closeCursor();

			if (!is_string($probe) || $probe === '')
				{
				return null;
				}
			}
		catch (\PDOException)
			{
			return null;
			}

		$seen = [];

		return static function (string $name) use ($st, &$seen): ?string
			{
			if (!isset($seen[$name]))
				{
				try
					{
					$st->execute([$name]);
					$key = $st->fetchColumn();
					$st->closeCursor();
					}
				catch (\PDOException)
					{
					return null;
					}

				if (!is_string($key))
					{
					return null;
					}

				$seen[$name] = 'w:' . $key;
				}

			return $seen[$name];
			};
		}

	/**
	 * Earlier imports' settings rows whose project or person is still here.
	 * A project in the bin counts (Q13 A: put in the bin and emptied); a row
	 * whose project was removed for good, or whose person's details were
	 * removed, is passed over.
	 *
	 * @return array{projects: array<int, array{database:string, prefix:string, pp:int, key:string, name:string, binned:bool}>, people: array<int, array{database:string, prefix:string, pp:int}>}
	 */
	private static function imported(PDO $pdo, int $accountId): array
		{
		$out = ['projects' => [], 'people' => []];
		$st  = $pdo->prepare('SELECT s.setting_key, s.setting_value, p.name AS p_name, p.deleted_at AS p_deleted, u.id AS u_id'
			. ' FROM settings s'
			. ' LEFT JOIN projects p ON p.account_id = s.account_id AND s.setting_key LIKE :pk AND p.id = CAST(SUBSTRING(s.setting_key, :pl) AS UNSIGNED)'
			. ' LEFT JOIN users u ON u.account_id = s.account_id AND s.setting_key LIKE :uk AND u.id = CAST(SUBSTRING(s.setting_key, :ul) AS UNSIGNED)'
			. ' AND u.details_removed_at IS NULL'
			. ' WHERE s.account_id = :a AND (s.setting_key LIKE :pk2 OR s.setting_key LIKE :uk2)');
		$st->execute(['a' => $accountId, 'pk' => self::KEY_PROJECT . '%', 'pk2' => self::KEY_PROJECT . '%', 'pl' => strlen(self::KEY_PROJECT) + 1,
			'uk' => self::KEY_PERSON . '%', 'uk2' => self::KEY_PERSON . '%', 'ul' => strlen(self::KEY_PERSON) + 1]);

		foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
			{
			$v = json_decode((string) $r['setting_value'], true);

			if (!is_array($v) || !isset($v['database'], $v['prefix'], $v['pp']))
				{
				continue;
				}

			$from = ['database' => (string) $v['database'], 'prefix' => (string) $v['prefix'], 'pp' => (int) $v['pp']];

			if (str_starts_with((string) $r['setting_key'], self::KEY_PROJECT) && $r['p_name'] !== null)
				{
				$id = (int) substr((string) $r['setting_key'], strlen(self::KEY_PROJECT));
				$out['projects'][$id] = $from + ['key' => (string) ($v['key'] ?? ''), 'name' => (string) $r['p_name'], 'binned' => $r['p_deleted'] !== null];
				}
			elseif (str_starts_with((string) $r['setting_key'], self::KEY_PERSON) && $r['u_id'] !== null)
				{
				$out['people'][(int) $r['u_id']] = $from;
				}
			}

		ksort($out['projects']);
		ksort($out['people']);

		return $out;
		}

	/** Whether a row an earlier import left came from this ProjectPier database (its name, any letter case, and its prefix). */
	public static function sameSource(array $from, array $identity): bool
		{
		return strcasecmp($from['database'], (string) $identity['database']) === 0 && $from['prefix'] === (string) $identity['prefix'];
		}

	private static function scopeWords(string $scope): string
		{
		return match ($scope)
			{
			StartingRoles::SCOPE_SITE  => 'site role',
			StartingRoles::SCOPE_LIMIT => 'Limit',
			default                    => 'project role',
			};
		}
	}
