<?php
declare(strict_types=1);

namespace Bfm\Core\Notify;

use Bfm\Core\Db\TenantRepository;

/**
 * The rows behind C6's pages (C6-BUILDPLAN.md section 6): a person's
 * notifications, follows, project follows, mail choices, summary hour and
 * copies. Account-scoped like every repository: {SCOPE} is applied to
 * whichever of its fixed tables a query names (as FeedLookup). No table
 * or column name ever comes from a caller.
 *
 * Machinery: it answers about anyone it is asked about.
 * NotificationService decides whom, and checks sight of every thing,
 * before anything here is read or changed.
 */
final class NotificationStore extends TenantRepository
	{
	/** thing type => [follow table, thing column] */
	public const FOLLOWS = [
		'item'       => ['item_follows', 'item_id'],
		'discussion' => ['discussion_follows', 'discussion_id'],
		'file'       => ['file_follows', 'file_id'],
		];

	private const TABLES = [
		'notifications', 'item_follows', 'discussion_follows', 'file_follows',
		'project_follows', 'notify_prefs', 'users', 'user_links',
		];

	private string $current = 'notifications';

	/** The account this store reads (the stop link's signature names it). */
	public function accountId(): int
		{
		return $this->tenant->accountId();
		}

	protected function table(): string
		{
		return $this->current;
		}

	private function on(string $table): self
		{
		// A module row's follows table (M1 Part 10b step 20d): m_<kind>_follows,
		// named by followTable() from a kind NotificationService has checked.
		if (preg_match('/\Am_[a-z][a-z0-9]{1,11}_[a-z][a-z0-9_]*_follows\z/', $table) === 1 && strlen($table) <= 64)
			{
			$this->current = $table;

			return $this;
			}

		if (!in_array($table, self::TABLES, true))
			{
			throw new \InvalidArgumentException("NotificationStore has no table \"{$table}\".");
			}

		$this->current = $table;

		return $this;
		}

	// ====================================================== notifications

	/** Unread lines: one indexed count (idx_notifications_list). */
	public function unreadCount(int $userId): int
		{
		return (int) $this->on('notifications')->scoped(
			'SELECT COUNT(*) FROM {T} WHERE {SCOPE} AND user_id = :u AND read_at IS NULL',
			['u' => $userId],
		)->fetchColumn();
		}

	/**
	 * A person's lines, newest first ($before: below that number) or oldest
	 * first ($after: above it).
	 *
	 * @return list<array<string,mixed>>
	 */
	public function rows(int $userId, ?int $before, ?int $after, int $limit): array
		{
		$limit = max(1, min(1000, $limit));
		$p     = ['u' => $userId];
		$where = '';

		if ($after !== null)
			{
			$where   = ' AND id > :x';
			$p['x']  = $after;
			$order   = 'ASC';
			}
		else
			{
			$order = 'DESC';

			if ($before !== null)
				{
				$where  = ' AND id < :x';
				$p['x'] = $before;
				}
			}

		$out = [];

		foreach ($this->on('notifications')->scoped(
			'SELECT id, log_id, action, kind, why, copy_of_user_id, actor_user_id, for_user_id, project_id,'
			. ' thing_type, thing_id, comment_id, thing_name, details, created_at, read_at'
			. ' FROM {T} WHERE {SCOPE} AND user_id = :u' . $where . ' ORDER BY id ' . $order . ' LIMIT ' . $limit,
			$p,
		)->fetchAll() as $r)
			{
			$out[] = self::fromRow($r);
			}

		return $out;
		}

	/**
	 * A notifications row as the line drawer reads it (NotifyLines). Also
	 * used by the mail jobs (Part 3), which read across accounts.
	 *
	 * @param array<string,mixed> $r
	 * @return array<string,mixed>
	 */
	public static function fromRow(array $r): array
		{
		$d = $r['details'] === null ? [] : json_decode((string) $r['details'], true);

		return [
			'id'        => (int) $r['id'],
			'action'    => (string) $r['action'],
			'kind'      => (string) $r['kind'],
			'why'       => (string) $r['why'],
			'copyOf'    => $r['copy_of_user_id'] === null ? null : (int) $r['copy_of_user_id'],
			'actor'     => $r['actor_user_id'] === null ? null : (int) $r['actor_user_id'],
			'for'       => $r['for_user_id'] === null ? null : (int) $r['for_user_id'],
			'projectId' => $r['project_id'] === null ? null : (int) $r['project_id'],
			'thingType' => (string) $r['thing_type'],
			'thingId'   => $r['thing_id'] === null ? null : (int) $r['thing_id'],
			'commentId' => $r['comment_id'] === null ? null : (int) $r['comment_id'],
			'thingName' => $r['thing_name'] === null ? null : (string) $r['thing_name'],
			'details'   => is_array($d) ? $d : [],
			'at'        => (string) $r['created_at'],
			'read'      => $r['read_at'] !== null,
			];
		}

	/**
	 * A security notice's line in the person's list (C6 section 9): no log
	 * entry, about their own login. $mailState is 'sent' when SecurityNotices
	 * mailed it, else 'none'.
	 *
	 * @param array<string,string|int|bool> $details
	 */
	public function addSecurityLine(int $userId, string $kind, string $mailState, array $details): void
		{
		$this->upsert(
			"INSERT INTO `notifications`"
			. ' (account_id, user_id, log_id, action, kind, why, copy_of_user_id, actor_user_id, for_user_id, project_id,'
			. '  thing_type, thing_id, comment_id, thing_name, details, created_at, read_at, mail_state, mail_due_at)'
			. " VALUES (:aid, :u, NULL, 'security.notice', :k, 'for_you', NULL, NULL, NULL, NULL,"
			. "  'user', :u2, NULL, NULL, :d, NOW(), NULL, :s, NULL)",
			[
				'u'  => $userId,
				'k'  => $kind,
				'u2' => $userId,
				'd'  => $details === [] ? '{}' : (string) json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
				's'  => $mailState === 'sent' ? 'sent' : 'none',
				],
			);
		}

	/** @return int lines marked read */
	public function markAllRead(int $userId): int
		{
		return $this->on('notifications')->scoped(
			'UPDATE {T} SET read_at = NOW() WHERE {SCOPE} AND user_id = :u AND read_at IS NULL',
			['u' => $userId],
		)->rowCount();
		}

	/**
	 * Opening a thing marks its lines read (idx_notifications_thing). A
	 * comment's line is stored under the thing it is on, so opening the
	 * thread covers it.
	 *
	 * @return int lines marked read
	 */
	public function markThingRead(int $userId, string $thingType, int $thingId): int
		{
		return $this->on('notifications')->scoped(
			'UPDATE {T} SET read_at = NOW() WHERE {SCOPE} AND user_id = :u AND thing_type = :tt AND thing_id = :tid AND read_at IS NULL',
			['u' => $userId, 'tt' => $thingType, 'tid' => $thingId],
		)->rowCount();
		}

	// ============================================================= follows

	/** @return array{state:string, reason:string}|null */
	public function follow(string $type, int $thingId, int $userId): ?array
		{
		[$table, $col] = self::followTable($type);

		$r = $this->on($table)->scoped(
			"SELECT state, reason FROM {T} WHERE {SCOPE} AND `{$col}` = :t AND user_id = :u",
			['t' => $thingId, 'u' => $userId],
		)->fetch();

		return $r === false ? null : ['state' => (string) $r['state'], 'reason' => (string) $r['reason']];
		}

	/**
	 * "Follow" (reason 'chose', kept when they were already following) or
	 * "Stop following" (a 'stopped' row, so it sticks: Q2 A).
	 */
	public function setFollow(string $type, int $thingId, int $userId, bool $following): void
		{
		[$table, $col] = self::followTable($type);

		// Order matters in MySQL's ON DUPLICATE KEY UPDATE: reason and
		// changed_at read state before it is set.
		if ($following)
			{
			$this->upsert(
				"INSERT INTO `{$table}` (account_id, `{$col}`, user_id, state, reason, changed_at)
				 VALUES (:aid, :t, :u, 'following', 'chose', NOW())
				 ON DUPLICATE KEY UPDATE reason = IF(state = 'stopped', 'chose', reason),
				   changed_at = IF(state = 'stopped', NOW(), changed_at), state = 'following'",
				['t' => $thingId, 'u' => $userId],
			);

			return;
			}

		$this->upsert(
			"INSERT INTO `{$table}` (account_id, `{$col}`, user_id, state, reason, changed_at)
			 VALUES (:aid, :t, :u, 'stopped', 'chose', NOW())
			 ON DUPLICATE KEY UPDATE changed_at = IF(state = 'following', NOW(), changed_at), state = 'stopped'",
			['t' => $thingId, 'u' => $userId],
		);
		}

	public function followsProject(int $projectId, int $userId): bool
		{
		return $this->on('project_follows')->scoped(
			'SELECT 1 FROM {T} WHERE {SCOPE} AND project_id = :p AND user_id = :u',
			['p' => $projectId, 'u' => $userId],
		)->fetchColumn() !== false;
		}

	public function setProjectFollow(int $projectId, int $userId, bool $following): void
		{
		if ($following)
			{
			$this->upsert(
				'INSERT INTO `project_follows` (account_id, project_id, user_id, created_at)
				 VALUES (:aid, :p, :u, NOW())
				 ON DUPLICATE KEY UPDATE user_id = user_id',
				['p' => $projectId, 'u' => $userId],
			);

			return;
			}

		$this->on('project_follows')->scoped('DELETE FROM {T} WHERE {SCOPE} AND project_id = :p AND user_id = :u', ['p' => $projectId, 'u' => $userId]);
		}

	/**
	 * The projects above $projectId (or itself) that the person follows,
	 * for "You follow ... (which includes this one)" (P-3 A).
	 *
	 * @param list<int> $projectIds
	 * @return list<int>
	 */
	public function followedAmong(array $projectIds, int $userId): array
		{
		$ids = array_values(array_unique(array_filter(array_map('intval', $projectIds), static fn (int $i): bool => $i > 0)));

		if ($ids === [])
			{
			return [];
			}

		return array_map('intval', $this->on('project_follows')->scoped(
			'SELECT project_id FROM {T} WHERE {SCOPE} AND user_id = :u AND project_id IN (' . implode(',', $ids) . ')',
			['u' => $userId],
		)->fetchAll(\PDO::FETCH_COLUMN));
		}

	// ======================================================= mail choices

	/** @return array<string,string> kind => stored delivery (only changed ones) */
	public function prefs(int $userId): array
		{
		return array_map('strval', $this->on('notify_prefs')->scoped(
			'SELECT kind, delivery FROM {T} WHERE {SCOPE} AND user_id = :u',
			['u' => $userId],
		)->fetchAll(\PDO::FETCH_KEY_PAIR));
		}

	/** Stores a choice; null removes it (back to the starting choice). */
	public function setPref(int $userId, string $kind, ?string $delivery): void
		{
		if ($delivery === null)
			{
			$this->on('notify_prefs')->scoped('DELETE FROM {T} WHERE {SCOPE} AND user_id = :u AND kind = :k', ['u' => $userId, 'k' => $kind]);

			return;
			}

		$this->upsert(
			'INSERT INTO `notify_prefs` (account_id, user_id, kind, delivery, updated_at)
			 VALUES (:aid, :u, :k, :d, NOW())
			 ON DUPLICATE KEY UPDATE delivery = :d2, updated_at = NOW()',
			['u' => $userId, 'k' => $kind, 'd' => $delivery, 'd2' => $delivery],
		);
		}

	/**
	 * The facts the "Email me about" page needs about one person.
	 *
	 * @return array{name:string, summaryHour:int, email:?string, confirmed:bool, timezone:?string}|null
	 */
	public function person(int $userId): ?array
		{
		$r = $this->on('users')->scoped(
			'SELECT display_name, summary_hour, contact_email, contact_verified_at, timezone FROM {T} WHERE {SCOPE} AND id = :u',
			['u' => $userId],
		)->fetch();

		if ($r === false)
			{
			return null;
			}

		return [
			'name'        => (string) $r['display_name'],
			'summaryHour' => (int) $r['summary_hour'],
			'email'       => $r['contact_email'] === null || $r['contact_email'] === '' ? null : (string) $r['contact_email'],
			'confirmed'   => $r['contact_email'] !== null && $r['contact_email'] !== '' && $r['contact_verified_at'] !== null,
			'timezone'    => $r['timezone'] === null || $r['timezone'] === '' ? null : (string) $r['timezone'],
			];
		}

	public function setSummaryHour(int $userId, int $hour): void
		{
		$this->on('users')->scoped(
			'UPDATE {T} SET summary_hour = :h WHERE {SCOPE} AND id = :u',
			['h' => max(0, min(23, $hour)), 'u' => $userId],
		);
		}

	/**
	 * The people $userId is responsible for, with whether copies are on.
	 *
	 * @return array<int,bool> for-user id => copies on
	 */
	public function copies(int $userId): array
		{
		$out = [];

		foreach ($this->on('user_links')->scoped(
			'SELECT for_user_id, copy_notices FROM {T} WHERE {SCOPE} AND user_id = :u ORDER BY for_user_id',
			['u' => $userId],
		)->fetchAll() as $r)
			{
			$out[(int) $r['for_user_id']] = (int) $r['copy_notices'] === 1;
			}

		return $out;
		}

	/** @return bool false when there is no such link */
	public function setCopies(int $userId, int $forUserId, bool $on): bool
		{
		$s = $this->on('user_links')->scoped(
			'UPDATE {T} SET copy_notices = :c WHERE {SCOPE} AND user_id = :u AND for_user_id = :f',
			['c' => $on ? 1 : 0, 'u' => $userId, 'f' => $forUserId],
		);

		return $s->rowCount() > 0 || $this->scoped(
			'SELECT 1 FROM {T} WHERE {SCOPE} AND user_id = :u AND for_user_id = :f',
			['u' => $userId, 'f' => $forUserId],
		)->fetchColumn() !== false;
		}

	/**
	 * An insert-or-update into one of the fixed tables above, with this
	 * account's id as :aid (as SeenStore: an INSERT has no WHERE for
	 * {SCOPE}; the account comes from the tenant, never the caller).
	 *
	 * @param array<string,int|string> $p
	 */
	private function upsert(string $sql, array $p): void
		{
		$this->pdo->prepare($sql)->execute(['aid' => $this->tenant->accountId()] + $p);
		}

	/**
	 * Core's follow table and column for a thing type, or a module row's
	 * (m_<kind>_follows, row_id; M1 Part 10b step 20d) for a kind shaped as
	 * one. NotificationService has checked the kind and the row first.
	 *
	 * @return array{0:string, 1:string}
	 */
	private static function followTable(string $type): array
		{
		if (isset(self::FOLLOWS[$type]))
			{
			return self::FOLLOWS[$type];
			}

		if (\Bfm\Core\Modules\ModuleRowWho::looksLikeKind($type))
			{
			return ['m_' . $type . '_follows', 'row_id'];
			}

		throw new \InvalidArgumentException("Nothing to follow of type \"{$type}\".");
		}
	}
