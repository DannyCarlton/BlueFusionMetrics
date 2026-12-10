<?php
declare(strict_types=1);

namespace Bfm\Core\Notify;

use Bfm\Core\Log\Actions;
use Bfm\Core\Modules\ModuleRowWho;
use Bfm\Core\Permissions\PermissionEngine;
use PDO;

/**
 * Who is told about one log entry, and the follows it starts
 * (C6-BUILDPLAN.md sections 3-5). One per account per batch of the notify
 * job, with a PermissionEngine made fresh for that batch (the engine keeps
 * its answers until it is discarded).
 *
 * Follows first, in the entry's order (section 3):
 *   - who added an item, discussion or file follows it ('added'; never
 *     restarts a stop: a new thing has no row yet)
 *   - a new assignee, a newly mentioned person, and someone who comments
 *     (P-2 A) follow it, even after stopping
 *   "Who added it" is the person whose work it is: the for-person when
 *   someone acted for them, else the actor. The for-person made it; the
 *   one acting for them hears through "Changes made for you" copies.
 *
 * Then who is told, each person once, for the strongest reason:
 *   1 assigned or taken off (item.assigned; item.created's assignees)
 *   2 mentioned (comment.added; comment.changed: newly mentioned only;
 *     discussion.started: the opening post)
 *   3 added to, removed from, or let back into a project (that person)
 *   4 the for-person, for any work change made in their name (Q4 A)
 *   5 involved or following the thing: comment.added -> New comments,
 *     item.completed / reopened -> Done or reopened, file.version_added ->
 *     New version; item.updated with the due date changed -> its
 *     assignees only (Due date changed)
 *   6 following the project or a project above it (P-3 A), for new things
 *     in it (P-4 A: items too)
 * Never the actor. Anyone who may not see the thing now is left out
 * (checked again when shown and when mailed), except the person removed
 * from a project, who is told so.
 *
 * Copies (Q5 A): for each person told, each person responsible for them
 * with copy_notices on also gets it, marked as a copy, if they may see the
 * thing and are not told already. Copies make no copies.
 *
 * Admin actions tell nobody; so do the work actions in kind-list.php's
 * "quiet" list, except to the for-person (rule 4).
 *
 * MODULE ROWS (M1 Part 10b step 20d, P10b-Q8 A). With ModuleRowWho handed
 * in, a module row is a thing like an item, its type its kind (`<id>_<table>`):
 *   - comments on it (comment.added, comment.changed) feed Mentioned and New
 *     comments as on an item, through its follows table (m_<kind>_follows);
 *   - a module's own log line tells the for-person (Changes made for you,
 *     rule 4), and the people its module kind's `who` names when the line
 *     feeds one (module.json `notify`; NotifyKinds::fedBy): followers (as
 *     rule 5), project (as rule 6), owner (the row's person), responsible
 *     (the people responsible for the row's person), see_all (holders of
 *     the table's "see all" where the row is). A line feeding no kind tells
 *     only the for-person;
 *   - whoever added the row (added_by_id) follows it ('added', never
 *     restarting a stop) the first time a line or comment about it is read;
 *   - "may see it now" is ModuleRowWho::sees(), the row page's own rule
 *     worked out for each person (a comment's line also needs comment.view);
 *     a module that is off here tells nobody, and core's module.row_restored
 *     and module.row_purged tell nobody.
 * Without ModuleRowWho (older self-tests, the bin tools) a module row tells
 * nobody, as before this step.
 *
 * NOT TENANT-SCOPED, as the cron jobs: every query names the account
 * itself, which comes from the job, never a page.
 */
final class NotifyRules
	{
	/** thing type => [follow table, thing column, thing table] */
	public const FOLLOWS = [
		'item'       => ['item_follows', 'item_id', 'items'],
		'discussion' => ['discussion_follows', 'discussion_id', 'discussions'],
		'file'       => ['file_follows', 'file_id', 'files'],
		];

	/** thing type => what someone must hold in its project to be told about it */
	private const SEE = [
		'item'       => ['project.view', 'item.view'],
		'discussion' => ['project.view', 'comment.view'],
		'file'       => ['project.view', 'file.view'],
		'project'    => ['project.view'],
		];

	/** @var array<int, array<string,string>> user id => kind => stored choice */
	private array $prefs = [];

	/** @var array<int, list<int>> user id => people responsible for them with copies on */
	private array $copiers = [];

	public function __construct(
		private readonly PDO $pdo,
		private readonly int $accountId,
		private readonly PermissionEngine $engine,
		private readonly NotifyKinds $kinds,
		private readonly Actions $actions,
		private readonly ?ModuleRowWho $modules = null,
	)
		{
		}

	/**
	 * Keeps the follows and works out who is told about one entry.
	 *
	 * @param array{id:int, actor:?int, for:?int, action:string, targetType:string, targetId:?int, name:?string, projectId:?int, details:array<string,mixed>, at:string} $e
	 * @return list<array{user:int, kind:string, why:string, copyOf:?int, thingType:string, thingId:?int, commentId:?int, thingName:?string, details:array<string,mixed>}>
	 */
	public function entry(array $e): array
		{
		$this->modules?->forget();

		// A module's own line (Part 10b step 20d): its own rules, below.
		if ($this->actions->module($e['action']) !== null)
			{
			return $this->moduleEntry($e);
			}

		// Core's lines about module rows (restored, deleted for good) tell nobody.
		if (!$this->actions->isWork($e['action']) || $this->actions->kind($e['action']) === Actions::MODULE_KIND)
			{
			return [];
			}

		$thing   = $this->thingOf($e);
		$subject = $e['for'] ?? $e['actor'];
		$d       = $e['details'];
		$action  = $e['action'];

		if ($thing === null)
			{
			return [];
			}

		$this->keepFollows($e, $subject, $thing);
		$this->adderFollows($thing);

		/** @var array<int, array{kind:string, why:string, details:array<string,mixed>}> $told */
		$told = [];
		$add  = static function (?int $uid, string $kind, string $why, array $details = []) use (&$told, $e): void
			{
			if ($uid === null || $uid <= 0 || $uid === $e['actor'] || isset($told[$uid]))
				{
				return;
				}

			$told[$uid] = ['kind' => $kind, 'why' => $why, 'details' => $details];
			};

		// ------------------------------------------- 1 assigned or taken off
		if ($action === 'item.assigned')
			{
			foreach (self::ids($d['added_ids'] ?? []) as $uid)
				{
				$add($uid, 'assigned', 'assigned', ['change' => 'added']);
				}

			foreach (self::ids($d['removed_ids'] ?? []) as $uid)
				{
				$add($uid, 'assigned', 'assigned', ['change' => 'removed']);
				}
			}
		elseif ($action === 'item.created')
			{
			foreach (self::ids($d['assignee_ids'] ?? []) as $uid)
				{
				$add($uid, 'assigned', 'assigned', ['change' => 'added', 'new' => true]);
				}
			}

		// ------------------------------------------------------ 2 mentioned
		foreach ($this->mentioned($e) as $uid)
			{
			$add($uid, 'mentioned', 'mentioned');
			}

		// ------------------------------------------- 3 added to a project
		if (in_array($action, ['member.added', 'member.removed', 'member.restored'], true))
			{
			$add($e['targetId'], 'members', 'member', ['change' => substr($action, 7)]);
			}

		// ----------------------------------------------------- 4 for you
		if ($e['for'] !== null)
			{
			$add($e['for'], 'for_you', 'for_you');
			}

		// ------------------------------------------ 5 involved or following
		$followKind = match ($action)
			{
			'comment.added'                   => 'comment',
			'item.completed', 'item.reopened' => 'done',
			'file.version_added'              => 'new_version',
			default                           => null,
			};

		if ($followKind !== null && $this->followTable($thing['type']) !== null && $thing['id'] !== null)
			{
			$extra = $followKind === 'done' ? ['change' => $action === 'item.completed' ? 'done' : 'reopened'] : [];

			foreach ($this->followers($thing['type'], $thing['id']) as $uid => $reason)
				{
				// 'via' keeps how they came to follow (added, assigned,
				// commented, mentioned), so the list and the mail can say
				// why instead of "involved" (Q-B A, 2026-10-15).
				$why = $reason === 'chose' ? 'following' : 'involved';
				$add($uid, $followKind, $why, $why === 'involved' ? $extra + ['via' => $reason] : $extra);
				}
			}

		if ($action === 'item.updated' && $e['targetId'] !== null && (array_key_exists('due_on', $d) || array_key_exists('due_at', $d)))
			{
			$change = [];

			foreach (['due_on', 'due_at'] as $k)
				{
				if (is_array($d[$k] ?? null))
					{
					$change[$k] = ['from' => $d[$k]['from'] ?? null, 'to' => $d[$k]['to'] ?? null];
					}
				}

			foreach ($this->assignees($e['targetId']) as $uid)
				{
				$add($uid, 'due_changed', 'assigned', $change);
				}
			}

		// ---------------------------------------- 6 following the project
		if (in_array($action, ['discussion.started', 'file.added', 'item.created', 'item.added_several'], true) && $e['projectId'] !== null)
			{
			$extra = $action === 'item.added_several' ? ['count' => (int) ($d['count'] ?? 0)] : [];

			foreach ($this->projectFollowers($e['projectId']) as $uid)
				{
				$add($uid, 'project_new', 'project', $extra);
				}
			}

		return $this->finish($e, $thing, $told);
		}

	/**
	 * A module's own log line (see the header): the for-person, then the
	 * people its module kind's `who` names, each once, never the actor, each
	 * checked to see the row now.
	 *
	 * @param array{id:int, actor:?int, for:?int, action:string, targetType:string, targetId:?int, name:?string, projectId:?int, details:array<string,mixed>, at:string} $e
	 * @return list<array{user:int, kind:string, why:string, copyOf:?int, thingType:string, thingId:?int, commentId:?int, thingName:?string, details:array<string,mixed>}>
	 */
	private function moduleEntry(array $e): array
		{
		$kind = $e['targetType'];
		$id   = $e['targetId'];

		if ($this->modules === null || $id === null || $this->modules->facts($kind) === null)
			{
			return [];
			}

		$row   = $this->modules->row($kind, $id);
		$thing = ['type' => $kind, 'id' => $id, 'name' => $e['name'] ?? $row['title'] ?? null, 'commentId' => null, 'on' => null];

		$this->adderFollows($thing);

		// M1 Part 11 step 21d: a reaction's line (its actor the module's label)
		// is the event's person's own work, done for them automatically
		// (P11-Q2 A): they are the person who did it, so they are not told of
		// it, and it is not a change "made for you" by someone else.
		$automatic = $e['actor'] === null && is_string($e['label'] ?? null)
			&& str_starts_with((string) $e['label'], \Bfm\Core\Modules\ModuleReactionJob::LABEL);
		$doer      = $automatic ? $e['for'] : $e['actor'];

		/** @var array<int, array{kind:string, why:string, details:array<string,mixed>}> $told */
		$told = [];
		$add  = static function (?int $uid, string $kind, string $why, array $details = []) use (&$told, $doer): void
			{
			if ($uid === null || $uid <= 0 || $uid === $doer || isset($told[$uid]))
				{
				return;
				}

			$told[$uid] = ['kind' => $kind, 'why' => $why, 'details' => $details];
			};

		// ----------------------------------------------------- 4 for you
		if ($e['for'] !== null && !$automatic)
			{
			$add($e['for'], 'for_you', 'for_you');
			}

		// ------------------------------------------- the module's own kind
		$nk = $this->kinds->fedBy($e['action']);
		$mk = $nk === null ? null : $this->kinds->module($nk);

		if ($nk !== null && $mk !== null && $row !== null)
			{
			foreach ($mk['who'] as $who)
				{
				switch ($who)
					{
					case 'followers':
						foreach ($this->followers($kind, $id) as $uid => $reason)
							{
							$why = $reason === 'chose' ? 'following' : 'involved';
							$add($uid, $nk, $why, $why === 'involved' ? ['via' => $reason] : []);
							}
						break;

					case 'project':
						foreach ($row['project'] === null ? [] : $this->projectFollowers($row['project']) as $uid)
							{
							$add($uid, $nk, 'project');
							}
						break;

					case 'owner':
						$add($row['person'], $nk, 'owner');
						break;

					case 'responsible':
						foreach ($row['person'] === null ? [] : $this->modules->responsibleFor($row['person']) as $uid)
							{
							$add($uid, $nk, 'responsible', ['person' => $row['person']]);
							}
						break;

					case 'see_all':
						foreach ($this->modules->seeAllHolders($kind, $row['project']) as $uid)
							{
							$add($uid, $nk, 'see_all');
							}
						break;
					}
				}
			}

		return $this->finish($e, $thing, $told);
		}

	/**
	 * The end of every entry: who may see it now, then copies (Q5 A).
	 *
	 * @param array<string,mixed> $e
	 * @param array{type:string, id:?int, name:?string, commentId:?int, on:?string} $thing
	 * @param array<int, array{kind:string, why:string, details:array<string,mixed>}> $told
	 * @return list<array{user:int, kind:string, why:string, copyOf:?int, thingType:string, thingId:?int, commentId:?int, thingName:?string, details:array<string,mixed>}>
	 */
	private function finish(array $e, array $thing, array $told): array
		{
		$action = $e['action'];

		// ---------------------------------------------- who may see it now
		foreach (array_keys($told) as $uid)
			{
			$removedHere = $action === 'member.removed' && $uid === $e['targetId'];

			if (!$removedHere && !$this->maySee($uid, $e, $thing))
				{
				unset($told[$uid]);
				}
			}

		// ---------------------------------------------------------- copies
		$out = [];

		foreach ($told as $uid => $t)
			{
			$out[] = $this->row($uid, $t['kind'], $t['why'], null, $thing, $t['details']);
			}

		foreach ($told as $uid => $t)
			{
			foreach ($this->copiersOf($uid) as $p)
				{
				if ($p === $e['actor'] || isset($told[$p]) || $this->alreadyIn($out, $p) || !$this->maySee($p, $e, $thing))
					{
					continue;
					}

				$out[] = $this->row($p, $t['kind'], 'copy', $uid, $thing, $t['details']);
				}
			}

		return $out;
		}

	/**
	 * How this person gets this kind by mail: their stored choice when the
	 * kind allows it, else the starting choice (NotifyKinds::delivery).
	 */
	public function delivery(int $userId, string $kind): string
		{
		if (!isset($this->prefs[$userId]))
			{
			$s = $this->pdo->prepare('SELECT kind, delivery FROM notify_prefs WHERE account_id = :a AND user_id = :u');
			$s->execute(['a' => $this->accountId, 'u' => $userId]);
			$this->prefs[$userId] = array_map('strval', $s->fetchAll(PDO::FETCH_KEY_PAIR));
			}

		return $this->kinds->delivery($kind, $this->prefs[$userId][$kind] ?? null);
		}

	// ======================================================== the thing

	/**
	 * What an entry is about, for the line and the link: the item,
	 * discussion or file (a comment's thing, not the comment), or the
	 * project for member and project entries and for "Add several" at the
	 * top of a project. Null for an entry about nothing a person can see.
	 *
	 * @param array<string,mixed> $e
	 * @return array{type:string, id:?int, name:?string, commentId:?int, on:?string}|null
	 */
	public function thingOf(array $e): ?array
		{
		$d    = $e['details'];
		$name = $e['name'] ?? (is_string($d['title'] ?? null) ? $d['title'] : (is_string($d['name'] ?? null) ? $d['name'] : null));
		$on   = is_string($d['on'] ?? null) ? $d['on'] : null;

		switch ($e['targetType'])
			{
			case 'item':
				return $e['targetId'] === null
					? ['type' => 'project', 'id' => $e['projectId'], 'name' => null, 'commentId' => null, 'on' => null]
					: ['type' => 'item', 'id' => $e['targetId'], 'name' => $name, 'commentId' => null, 'on' => null];

			case 'discussion':
				return ['type' => 'discussion', 'id' => $e['targetId'], 'name' => $name, 'commentId' => isset($d['post']) ? (int) $d['post'] : null, 'on' => null];

			case 'file':
				return ['type' => 'file', 'id' => $e['targetId'], 'name' => $name, 'commentId' => null, 'on' => $on];

			case 'comment':
				if ($on === null || !(isset(self::SEE[$on]) || $this->isModuleType($on)) || !is_int($d['thing'] ?? null))
					{
					return null;
					}

				return ['type' => $on, 'id' => $d['thing'], 'name' => $name, 'commentId' => $e['targetId'], 'on' => 'comment'];

			case 'user':
				return ['type' => 'project', 'id' => $e['projectId'], 'name' => is_string($d['project'] ?? null) ? $d['project'] : $name, 'commentId' => null, 'on' => null];

			case 'project':
				return ['type' => 'project', 'id' => $e['targetId'], 'name' => $name, 'commentId' => null, 'on' => null];
			}

		// Part 10b step 20d: a module row.
		if ($this->isModuleType($e['targetType']))
			{
			return ['type' => $e['targetType'], 'id' => $e['targetId'], 'name' => $name, 'commentId' => null, 'on' => null];
			}

		return null;
		}

	/** Whether a thing type is a module kind on for this account (Part 10b step 20d). */
	public function isModuleType(string $type): bool
		{
		// isset(): also false on a copy made without its constructor (c6-selftest's T).
		return !isset(self::SEE[$type]) && isset($this->modules) && ModuleRowWho::looksLikeKind($type) && $this->modules->facts($type) !== null;
		}

	/**
	 * May this person be told about it: every permission the thing needs in
	 * its project now (a comment also needs comment.view; a file on an item
	 * also item.view). An entry with no project tells nobody.
	 *
	 * @param array<string,mixed> $e
	 * @param array{type:string, id:?int, name:?string, commentId:?int, on:?string} $thing
	 */
	public function maySee(int $userId, array $e, array $thing): bool
		{
		// Part 10b step 20d: a module row, by its page's own rule; a comment
		// on one also needs comment.view where the comment is.
		if ($this->isModuleType($thing['type']))
			{
			if ($thing['id'] === null || !$this->modules->sees($userId, $thing['type'], (int) $thing['id']))
				{
				return false;
				}

			return $thing['on'] !== 'comment' || ($e['projectId'] !== null && $this->engine->allows($userId, 'comment.view', $e['projectId']));
			}

		$pid = $e['projectId'];

		if ($pid === null)
			{
			return false;
			}

		$need = self::SEE[$thing['type']] ?? null;

		if ($need === null)
			{
			return false;
			}

		if ($thing['on'] === 'comment')
			{
			$need[] = 'comment.view';
			}
		elseif ($thing['type'] === 'file' && $thing['on'] === 'item')
			{
			$need[] = 'item.view';
			}

		foreach (array_unique($need) as $perm)
			{
			if (!$this->engine->allows($userId, $perm, $pid))
				{
				return false;
				}
			}

		return true;
		}

	// ======================================================== follows

	/**
	 * @param array<string,mixed> $e
	 * @param array{type:string, id:?int, name:?string, commentId:?int, on:?string} $thing
	 */
	private function keepFollows(array $e, ?int $subject, array $thing): void
		{
		$d = $e['details'];

		switch ($e['action'])
			{
			case 'item.created':
				$this->follow('item', $e['targetId'], $subject, 'added', false);

				foreach (self::ids($d['assignee_ids'] ?? []) as $uid)
					{
					$this->follow('item', $e['targetId'], $uid, 'assigned', true);
					}
				break;

			case 'item.added_several':
				foreach (self::ids($d['item_ids'] ?? []) as $id)
					{
					$this->follow('item', $id, $subject, 'added', false);
					}
				break;

			case 'item.assigned':
				foreach (self::ids($d['added_ids'] ?? []) as $uid)
					{
					$this->follow('item', $e['targetId'], $uid, 'assigned', true);
					}
				break;

			case 'discussion.started':
				$this->follow('discussion', $e['targetId'], $subject, 'added', false);

				foreach ($this->mentioned($e) as $uid)
					{
					$this->follow('discussion', $e['targetId'], $uid, 'mentioned', true);
					}
				break;

			case 'file.added':
				$this->follow('file', $e['targetId'], $subject, 'added', false);
				break;

			case 'comment.added':
				$this->follow($thing['type'], $thing['id'], $subject, 'commented', true);

				foreach ($this->mentioned($e) as $uid)
					{
					$this->follow($thing['type'], $thing['id'], $uid, 'mentioned', true);
					}
				break;

			case 'comment.changed':
				foreach ($this->mentioned($e) as $uid)
					{
					$this->follow($thing['type'], $thing['id'], $uid, 'mentioned', true);
					}
				break;
			}
		}

	/**
	 * Starts a follow. $restart: also when the person stopped (assigned,
	 * mentioned, commenting again: Q2 A, P-2 A); the reason then becomes
	 * the new one. Otherwise an existing row is left as it is. Written only
	 * when the thing and the person still exist in this account, so a thing
	 * removed for good before the job reads its entry is no error.
	 */
	private function follow(string $type, ?int $thingId, ?int $userId, string $reason, bool $restart): void
		{
		$ft = $this->followTable($type);

		if ($thingId === null || $userId === null || $ft === null)
			{
			return;
			}

		[$table, $col, $ref] = $ft;

		$update = $restart
			? "reason = IF(state = 'stopped', :r2, reason), changed_at = IF(state = 'stopped', NOW(), changed_at), state = 'following'"
			: 'user_id = user_id';

		$s = $this->pdo->prepare(
			"INSERT INTO `{$table}` (account_id, `{$col}`, user_id, state, reason, changed_at)
			 SELECT t.account_id, t.id, u.id, 'following', :r, NOW()
			   FROM `{$ref}` t JOIN users u ON u.account_id = t.account_id AND u.id = :u
			  WHERE t.account_id = :a AND t.id = :t
			 ON DUPLICATE KEY UPDATE {$update}"
		);

		$p = ['r' => $reason, 'u' => $userId, 'a' => $this->accountId, 't' => $thingId];

		if ($restart)
			{
			$p['r2'] = $reason;
			}

		$s->execute($p);
		}

	/**
	 * A thing type's follow table, thing column and thing table: core's
	 * (FOLLOWS), or a module row's (m_<kind>_follows, row_id, m_<kind>) when
	 * its table has one (Part 10b step 20d). Null when it has none.
	 *
	 * @return array{0:string, 1:string, 2:string}|null
	 */
	private function followTable(string $type): ?array
		{
		if (isset(self::FOLLOWS[$type]))
			{
			return self::FOLLOWS[$type];
			}

		if (!$this->isModuleType($type))
			{
			return null;
			}

		$f = $this->modules->facts($type);

		return $f === null || $f['follows'] === null ? null : [$f['follows'], 'row_id', $f['table']];
		}

	/**
	 * Whoever added a module row follows it ('added'; never restarting a
	 * stop), the first time a line about it is read (Part 10b step 20d,
	 * P10b-Q9 A). Nothing for core's things (their own entries do it).
	 *
	 * @param array{type:string, id:?int} $thing
	 */
	private function adderFollows(array $thing): void
		{
		if ($thing['id'] === null || !$this->isModuleType($thing['type']))
			{
			return;
			}

		$row = $this->modules->row($thing['type'], (int) $thing['id']);

		if ($row !== null && $row['addedBy'] !== null)
			{
			$this->follow($thing['type'], (int) $thing['id'], $row['addedBy'], 'added', false);
			}
		}

	// ======================================================== who

	/**
	 * The people an entry newly mentions: comment.added (its mention_ids,
	 * or the comment's stored mentions for entries written before C6),
	 * comment.changed (mentions_added_ids only), discussion.started (the
	 * opening post's mentions).
	 *
	 * @param array<string,mixed> $e
	 * @return list<int>
	 */
	private function mentioned(array $e): array
		{
		$d = $e['details'];

		return match ($e['action'])
			{
			'comment.added'      => array_key_exists('mention_ids', $d) ? self::ids($d['mention_ids']) : $this->mentionsOf($e['targetId']),
			'comment.changed'    => self::ids($d['mentions_added_ids'] ?? []),
			'discussion.started' => isset($d['post']) ? $this->mentionsOf((int) $d['post']) : [],
			default              => [],
			};
		}

	/** @return list<int> */
	private function mentionsOf(?int $commentId): array
		{
		if ($commentId === null)
			{
			return [];
			}

		return $this->column('SELECT user_id FROM comment_mentions WHERE account_id = :a AND comment_id = :c ORDER BY user_id', ['c' => $commentId]);
		}

	/**
	 * Following the thing, in the order they started. user id => reason.
	 *
	 * @return array<int,string>
	 */
	private function followers(string $type, int $thingId): array
		{
		$ft = $this->followTable($type);

		if ($ft === null)
			{
			return [];
			}

		[$table, $col] = $ft;

		$s = $this->pdo->prepare(
			"SELECT user_id, reason FROM `{$table}` WHERE account_id = :a AND `{$col}` = :t AND state = 'following' ORDER BY changed_at, user_id"
		);
		$s->execute(['a' => $this->accountId, 't' => $thingId]);

		$out = [];

		foreach ($s->fetchAll(PDO::FETCH_NUM) as [$uid, $reason])
			{
			$out[(int) $uid] = (string) $reason;
			}

		return $out;
		}

	/** @return list<int> */
	private function assignees(int $itemId): array
		{
		return $this->column('SELECT user_id FROM item_assignees WHERE account_id = :a AND item_id = :i ORDER BY user_id', ['i' => $itemId]);
		}

	/**
	 * People following the project or any project above it (P-3 A).
	 *
	 * @return list<int>
	 */
	private function projectFollowers(int $projectId): array
		{
		$tree  = $this->engine->projects();
		$chain = [];
		$at    = $projectId;

		while ($at !== null && isset($tree[$at]) && !isset($chain[$at]))
			{
			$chain[$at] = true;
			$at         = $tree[$at]['parentId'] ?? null;
			}

		if ($chain === [])
			{
			return [];
			}

		$in = implode(',', array_map('intval', array_keys($chain)));

		return array_values(array_unique($this->column(
			"SELECT user_id FROM project_follows WHERE account_id = :a AND project_id IN ({$in}) ORDER BY created_at, user_id"
		)));
		}

	/** @return list<int> people responsible for $userId who asked for copies */
	private function copiersOf(int $userId): array
		{
		return $this->copiers[$userId] ??= $this->column(
			'SELECT user_id FROM user_links WHERE account_id = :a AND for_user_id = :u AND copy_notices = 1 ORDER BY user_id',
			['u' => $userId],
		);
		}

	// ======================================================== helpers

	/**
	 * @param array{type:string, id:?int, name:?string, commentId:?int, on:?string} $thing
	 * @param array<string,mixed> $details
	 * @return array{user:int, kind:string, why:string, copyOf:?int, thingType:string, thingId:?int, commentId:?int, thingName:?string, details:array<string,mixed>}
	 */
	private function row(int $uid, string $kind, string $why, ?int $copyOf, array $thing, array $details): array
		{
		return [
			'user'      => $uid,
			'kind'      => $kind,
			'why'       => $why,
			'copyOf'    => $copyOf,
			'thingType' => $thing['type'],
			'thingId'   => $thing['id'],
			'commentId' => $thing['commentId'],
			'thingName' => $thing['name'],
			'details'   => $details,
			];
		}

	/** @param list<array{user:int}> $rows */
	private function alreadyIn(array $rows, int $uid): bool
		{
		foreach ($rows as $r)
			{
			if ($r['user'] === $uid)
				{
				return true;
				}
			}

		return false;
		}

	/**
	 * @param array<string,int> $p
	 * @return list<int>
	 */
	private function column(string $sql, array $p = []): array
		{
		$s = $this->pdo->prepare($sql);
		$s->execute(['a' => $this->accountId] + $p);

		return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
		}

	/**
	 * Person or thing numbers from an entry's details: whole numbers above
	 * 0, each once. Anything else is dropped.
	 *
	 * @return list<int>
	 */
	public static function ids(mixed $v): array
		{
		if (!is_array($v))
			{
			return [];
			}

		$out = [];

		foreach ($v as $x)
			{
			if (is_int($x) && $x > 0)
				{
				$out[$x] = $x;
				}
			elseif (is_string($x) && preg_match('/\A[1-9][0-9]{0,18}\z/', $x) === 1)
				{
				$out[(int) $x] = (int) $x;
				}
			}

		return array_values($out);
		}
	}
