<?php
declare(strict_types=1);

namespace Bfm\Core\Notify;

use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Log\Actions;
use Bfm\Core\Log\FeedLookup;
use Bfm\Core\Mail\Mailer;
use Bfm\Core\Modules\ModuleRowWho;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\UserAccessStore;

/**
 * C6's pages (C6-BUILDPLAN.md sections 6 and 7). What pages get as
 * Deps::notifications().
 *
 *   unreadCount()            the top bar's count
 *   page($q)                 /notifications: grouped, 50 lines a page
 *   markAllRead()            "Mark all read"
 *   opened($type, $id)       an item, discussion, file or project page was
 *                            opened: its lines are read
 *   followView / setFollow   the Follow button on an item, discussion, file
 *   projectFollowView / setProjectFollow   "Follow this project"
 *   prefsView / savePrefs    "Email me about" (/account/notifications)
 *   stopView / stop / undoStop   "Stop these emails" (/mail/stop, Part 3):
 *                            public, the signed link is the proof
 *
 * Whose (decided while building; C6-DECISIONS-TO-CHECK.md):
 *   - the list, the count, marking read: always the person logged in.
 *     Acting for Anna, Pat still sees and clears his own list; Anna's
 *     lines are hers (Pat gets copies if he asked for them, Q5 A).
 *   - Follow buttons and "Email me about": the person whose rights the
 *     page uses, so the person acted for while acting (Q16 A: "someone
 *     acting for them may"). The page says whose they are.
 *   - the stop link: the person it was made for, whoever opens it. It can
 *     do nothing but set that one person's choice for that one kind.
 *
 * Lines are drawn by NotifyLines (Part 3 moved the drawing there so mail
 * says exactly what this page says). Every line is checked against its
 * reader when shown.
 *
 * Module rows (M1 Part 10b step 20d), with ModuleRowWho handed in: a row
 * whose table has a follows table has a Follow button (the person whose
 * rights apply must see the row by its page's rule); opening its page marks
 * its lines read; a line about a module that is off for the account is left
 * out of the list; "Email me about" lists the kinds of the modules on for
 * the account (NotifyKinds::onlyFor), and a saved page changes only those.
 *
 * Safe on Deps: every method acts on the logged-in person's own rows, or
 * on the acted-for person's under the link B3 checks on every request, or
 * (the stop link) on the one person and kind a valid signature names;
 * follows are refused (404) for a thing the person may not see; a change
 * to the mail choices is logged in the same transaction. It returns
 * words, numbers and addresses inside the site; no database handle.
 */
final class NotificationService
	{
	public const PAGE_LINES    = 50;
	public const READ_ROWS     = 400;
	public const GROUP_SECONDS = 1800;

	public const CHOICE_LABELS = [
		NotifyKinds::NOW     => 'Right away',
		NotifyKinds::SUMMARY => 'In my daily summary',
		NotifyKinds::OFF     => 'Don\'t email',
		];

	/** The B2 notices that are always sent, whatever is chosen here. */
	public const ALWAYS_SENT = [
		'Your password was changed',
		'Your password was reset by email',
		'A passkey was added',
		'Your contact address was changed or removed (to the old address)',
		'Your password was set by an administrator',
		];

	private readonly NotifyLines $lines;

	public function __construct(
		private readonly Permissions $permissions,
		private readonly PermissionEngine $engine,
		private readonly SessionContext $session,
		private readonly NotificationStore $store,
		private readonly FeedLookup $lookup,
		private readonly NotifyKinds $kinds,
		Actions $actions,
		private readonly UserAccessStore $access,
		private readonly Mailer $mailer,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
		private readonly ?StopLinks $stopLinks = null,
		private readonly ?ModuleRowWho $modules = null,
		// M2 Part 3 step 3f (P3-Q1 A): whether a module row's page, drawn now for
		// the reader, places {part comments} (NotifyLines::$commentsShown).
		?\Closure $commentsShown = null,
	)
		{
		$this->lines = new NotifyLines($engine, $lookup, $kinds, $actions, $access, $modules, $commentsShown);
		}

	// ========================================================== the list

	/** Unread lines for the person logged in; 0 for a visitor. */
	public function unreadCount(): int
		{
		$me = $this->reader();

		return $me === null ? 0 : $this->store->unreadCount($me);
		}

	/**
	 * One page of the list. $q: before or after (a line number), as the
	 * feed pages (C5): an address keeps its place.
	 *
	 * @param array{before?:int, after?:int} $q
	 * @return array{lines:list<array<string,mixed>>, older:?int, newer:?int, unread:int}
	 */
	public function page(array $q = []): array
		{
		$me      = $this->me();
		$before  = isset($q['before']) && $q['before'] > 0 ? (int) $q['before'] : null;
		$after   = $before === null && isset($q['after']) && $q['after'] >= 0 ? (int) $q['after'] : null;
		$forward = $after !== null;

		$rows = $this->store->rows($me, $before, $after, self::READ_ROWS + 1);
		$more = count($rows) > self::READ_ROWS;
		$rows = array_slice($rows, 0, self::READ_ROWS);

		$groups = self::group($rows);

		if (count($groups) > self::PAGE_LINES)
			{
			$groups = array_slice($groups, 0, self::PAGE_LINES);
			$more   = true;
			}

		$ids = [];

		foreach ($groups as $g)
			{
			foreach ($g as $r)
				{
				$ids[] = $r['id'];
				}
			}

		$min = $ids === [] ? null : min($ids);
		$max = $ids === [] ? null : max($ids);

		if ($forward)
			{
			// Read oldest first; shown newest first, inside each group too.
			$groups = array_reverse(array_map('array_reverse', $groups));
			$older  = $min;
			$newer  = $more ? $max : null;
			}
		else
			{
			$older = $more ? $min : null;
			$newer = $before === null ? null : ($max ?? $before - 1);
			}

		// Part 10b step 20d: lines about a module that is off here are hidden.
		$lines = array_values(array_filter($this->lines->render($me, $groups), static fn (array $l): bool => !$l['hidden']));

		return ['lines' => $lines, 'older' => $older, 'newer' => $newer, 'unread' => $this->store->unreadCount($me)];
		}

	/** @return int lines marked read */
	public function markAllRead(): int
		{
		return $this->store->markAllRead($this->me());
		}

	/**
	 * Opening an item, discussion, file or project marks the opener's lines
	 * about it read (section 6). Also what keeps right-away mail from going
	 * out about things already seen (section 7). Nothing for a visitor.
	 */
	public function opened(string $type, int $id): void
		{
		$me = $this->reader();

		if ($me !== null && (isset(NotifyLines::SEE[$type]) || ($this->modules !== null && ModuleRowWho::looksLikeKind($type))) && $id > 0)
			{
			$this->store->markThingRead($me, $type, $id);
			}
		}

	// ========================================================= following

	/**
	 * What the Follow button shows on a thing's page, for the person whose
	 * rights the page uses. 404 for a thing they may not see.
	 *
	 * @return array{type:string, id:int, following:bool, stopped:bool, why:string, who:?string}
	 */
	public function followView(string $type, int $id): array
		{
		$this->requireThing($type, $id);
		$who = $this->subject();
		$row = $this->store->follow($type, $id, $who);

		return [
			'type'      => $type,
			'id'        => $id,
			'following' => $row !== null && $row['state'] === 'following',
			'stopped'   => $row !== null && $row['state'] === 'stopped',
			'why'       => $this->followWhy($row, $who),
			'who'       => $this->otherName($who),
			];
		}

	/**
	 * "Follow" or "Stop following" (Q2 A). Not logged: following is a
	 * person's own reading list, like the "N new" marks (C3).
	 *
	 * @return array{type:string, id:int, following:bool, stopped:bool, why:string, who:?string}
	 */
	public function setFollow(string $type, int $id, bool $following): array
		{
		$this->requireThing($type, $id);
		$this->store->setFollow($type, $id, $this->subject(), $following);

		return $this->followView($type, $id);
		}

	/**
	 * "Follow this project" (Q2 A, P-3 A: sub-projects included).
	 *
	 * @return array{projectId:int, following:bool, above:list<array{id:int, name:string}>, who:?string}
	 */
	public function projectFollowView(int $projectId): array
		{
		$this->permissions->requireProject('project.view', $projectId);

		$who   = $this->subject();
		$tree  = $this->engine->projects();
		$chain = [];
		$at    = $tree[$projectId]['parentId'] ?? null;

		while ($at !== null && isset($tree[$at]) && !isset($chain[$at]))
			{
			$chain[$at] = true;
			$at         = $tree[$at]['parentId'] ?? null;
			}

		$above = [];

		foreach ($this->store->followedAmong(array_keys($chain), $who) as $pid)
			{
			if ($this->permissions->can('project.view', $pid))
				{
				$above[] = ['id' => $pid, 'name' => (string) $tree[$pid]['name']];
				}
			}

		return [
			'projectId' => $projectId,
			'following' => $this->store->followsProject($projectId, $who),
			'above'     => $above,
			'who'       => $this->otherName($who),
			];
		}

	/** @return array{projectId:int, following:bool, above:list<array{id:int, name:string}>, who:?string} */
	public function setProjectFollow(int $projectId, bool $following): array
		{
		$this->permissions->requireProject('project.view', $projectId);
		$this->store->setProjectFollow($projectId, $this->subject(), $following);

		return $this->projectFollowView($projectId);
		}

	// ==================================================== "Email me about"

	/**
	 * The "Email me about" page, for the person whose rights apply (Q16 A).
	 *
	 * @return array<string,mixed>
	 */
	public function prefsView(): array
		{
		$who    = $this->subject();
		$person = $this->store->person($who) ?? throw new NotFound();
		$stored = $this->store->prefs($who);
		$mailOn = $this->mailer->isSetUp();
		$kinds  = [];
		$secure = [];

		foreach ($this->kindsHere() as $kind)
			{
			$row = [
				'kind'    => $kind,
				'name'    => $this->kinds->name($kind),
				'current' => $this->kinds->delivery($kind, $stored[$kind] ?? null),
				'start'   => $this->kinds->starting($kind),
				'choices' => array_map(static fn (string $c): array => ['value' => $c, 'label' => self::CHOICE_LABELS[$c]], $this->kinds->choices($kind)),
				];

			if ($this->kinds->isSecurity($kind))
				{
				$secure[] = $row;
				}
			else
				{
				$kinds[] = $row;
				}
			}

		$copies = [];

		foreach ($this->store->copies($who) as $forId => $on)
			{
			$copies[] = ['id' => $forId, 'name' => $this->lines->personName($forId), 'on' => $on];
			}

		usort($copies, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

		$hours = [];

		for ($h = 0; $h < 24; $h++)
			{
			$hours[] = ['value' => $h, 'label' => self::hourLabel($h)];
			}

		return [
			'who'         => $this->otherName($who),
			'name'        => $person['name'],
			'kinds'       => $kinds,
			'security'    => $secure,
			'alwaysSent'  => self::ALWAYS_SENT,
			'hour'        => $person['summaryHour'],
			'hours'       => $hours,
			'zone'        => $this->access->timezone($who),
			'copies'      => $copies,
			'mailOn'      => $mailOn,
			'confirmed'   => $person['confirmed'],
			'greyed'      => !$mailOn || !$person['confirmed'],
			];
		}

	/**
	 * Saves the page. While mail cannot reach the person (Q17 A) the mail
	 * choices and the hour are shown greyed and kept as they are; copies
	 * still save (they reach the in-app list too). Only changes from the
	 * starting choice are stored, so a starting choice changed in code
	 * reaches everyone who never changed it (section 2). Logged as
	 * notify.prefs_changed ("Pat, for Anna" when acting for her).
	 *
	 * @param array<array-key,mixed> $posted kind => delivery
	 * @param list<int> $copiesOn the people ticked for copies
	 * @return string 'saved' or 'same'
	 */
	public function savePrefs(array $posted, ?int $hour, array $copiesOn): string
		{
		$view    = $this->prefsView();
		$who     = $this->subject();
		$stored  = $this->store->prefs($who);
		$kinds   = [];
		$copies  = [];
		$hourNew = null;

		if (!$view['greyed'])
			{
			foreach ($this->kindsHere() as $kind)
				{
				$want = $posted[$kind] ?? null;

				if (!is_string($want) || !in_array($want, $this->kinds->choices($kind), true))
					{
					continue;
					}

				$now = $this->kinds->delivery($kind, $stored[$kind] ?? null);

				if ($want !== $now)
					{
					$kinds[] = ['kind' => $kind, 'from' => $now, 'to' => $want];
					}
				}

			if ($hour !== null && $hour >= 0 && $hour <= 23 && $hour !== $view['hour'])
				{
				$hourNew = $hour;
				}
			}

		$on = array_flip(array_map('intval', $copiesOn));

		foreach ($view['copies'] as $c)
			{
			$want = isset($on[$c['id']]);

			if ($want !== $c['on'])
				{
				$copies[] = ['person' => $c['id'], 'on' => $want];
				}
			}

		if ($kinds === [] && $copies === [] && $hourNew === null)
			{
			return 'same';
			}

		$this->transaction->run(function () use ($who, $kinds, $copies, $hourNew, $view): void
			{
			foreach ($kinds as $k)
				{
				$this->store->setPref($who, $k['kind'], $k['to'] === $this->kinds->starting($k['kind']) ? null : $k['to']);
				}

			foreach ($copies as $c)
				{
				$this->store->setCopies($who, $c['person'], $c['on']);
				}

			if ($hourNew !== null)
				{
				$this->store->setSummaryHour($who, $hourNew);
				}

			// Kind names go in values, never keys: the log refuses a key
			// that looks like a credential, and "sec_passkey_removed" would.
			$details = [];

			if ($kinds !== [])
				{
				$details['kinds'] = $kinds;
				}

			if ($hourNew !== null)
				{
				$details['summary_hour'] = ['from' => $view['hour'], 'to' => $hourNew];
				}

			if ($copies !== [])
				{
				$details['copies'] = $copies;
				}

			$this->log->record('notify.prefs_changed', 'user', $who, null, $details);
			});

		return 'saved';
		}

	// ============================================ "Stop these emails" (Part 3)

	/**
	 * What the stop page asks about, or null for a link that does not work
	 * (wrong, changed address, no such person or kind). Changes nothing:
	 * mail scanners open links (P-6 A).
	 *
	 * @return array{what:string, address:string, already:bool}|null
	 */
	public function stopView(int $userId, string $kind, string $signature): ?array
		{
		$p = $this->stopPerson($userId, $kind, $signature);

		if ($p === null)
			{
			return null;
			}

		$stored  = $this->store->prefs($userId);
		$already = $this->stopKinds($kind, $stored) === [];

		return ['what' => $this->stopWhat($kind), 'address' => self::maskAddress($p['email']), 'already' => $already];
		}

	/**
	 * Stops the mail the link names: the kind set to Don't email, or for a
	 * daily summary's link every kind now in the summary. Logged as the
	 * person ("by the stop link"). Null for a link that does not work.
	 *
	 * @return array{what:string, address:string, was:array<string,string>}|null
	 *         was: kind => the choice before, for Undo
	 */
	public function stop(int $userId, string $kind, string $signature): ?array
		{
		$p = $this->stopPerson($userId, $kind, $signature);

		if ($p === null)
			{
			return null;
			}

		$was = $this->stopKinds($kind, $this->store->prefs($userId));

		if ($was !== [])
			{
			$this->setFromLink($userId, array_map(static fn (): string => NotifyKinds::OFF, $was), $was);
			}

		return ['what' => $this->stopWhat($kind), 'address' => self::maskAddress($p['email']), 'was' => $was];
		}

	/**
	 * Undo on the stop page: puts back the choices the stop changed. Only
	 * kinds the link covers, and only to a choice that kind allows.
	 *
	 * @param array<array-key,mixed> $was kind => choice, from the stop page
	 * @return bool false for a link that does not work
	 */
	public function undoStop(int $userId, string $kind, string $signature, array $was): bool
		{
		if ($this->stopPerson($userId, $kind, $signature) === null)
			{
			return false;
			}

		$covered = $kind === StopLinks::SUMMARY
			? array_values(array_filter($this->kinds->all(), fn (string $k): bool => in_array(NotifyKinds::SUMMARY, $this->kinds->choices($k), true)))
			: [$kind];

		$stored = $this->store->prefs($userId);
		$to     = [];
		$from   = [];

		foreach ($was as $k => $choice)
			{
			if (!is_string($k) || !in_array($k, $covered, true) || !is_string($choice) || !in_array($choice, $this->kinds->choices($k), true))
				{
				continue;
				}

			$now = $this->kinds->delivery($k, $stored[$k] ?? null);

			if ($now !== $choice)
				{
				$to[$k]   = $choice;
				$from[$k] = $now;
				}
			}

		if ($to !== [])
			{
			$this->setFromLink($userId, $to, $from);
			}

		return true;
		}

	/**
	 * The person a stop link names, when its signature holds for their
	 * current confirmed address. Null otherwise.
	 *
	 * @return array{name:string, email:string}|null
	 */
	private function stopPerson(int $userId, string $kind, string $signature): ?array
		{
		if ($this->stopLinks === null || $userId <= 0 || ($kind !== StopLinks::SUMMARY && !$this->kinds->has($kind)))
			{
			return null;
			}

		$p = $this->store->person($userId);

		if ($p === null || $p['email'] === null || !$p['confirmed'])
			{
			return null;
			}

		if (!$this->stopLinks->verify($this->store->accountId(), $userId, $kind, $p['email'], $signature))
			{
			return null;
			}

		return ['name' => $p['name'], 'email' => $p['email']];
		}

	/**
	 * The kinds a stop would change, with their choice now: the kind
	 * (unless already off), or for the summary every kind now in it.
	 *
	 * @param array<string,string> $stored
	 * @return array<string,string>
	 */
	private function stopKinds(string $kind, array $stored): array
		{
		$out = [];

		foreach ($kind === StopLinks::SUMMARY ? $this->kinds->all() : [$kind] as $k)
			{
			$now = $this->kinds->delivery($k, $stored[$k] ?? null);

			if ($kind === StopLinks::SUMMARY ? $now === NotifyKinds::SUMMARY : $now !== NotifyKinds::OFF)
				{
				$out[$k] = $now;
				}
			}

		return $out;
		}

	/**
	 * Sets choices from a stop link, logged as the person (nobody is
	 * logged in to record it against).
	 *
	 * @param array<string,string> $to
	 * @param array<string,string> $from
	 */
	private function setFromLink(int $userId, array $to, array $from): void
		{
		$this->transaction->run(function () use ($userId, $to, $from): void
			{
			$changes = [];

			foreach ($to as $k => $choice)
				{
				$this->store->setPref($userId, $k, $choice === $this->kinds->starting($k) ? null : $choice);
				$changes[] = ['kind' => $k, 'from' => $from[$k] ?? null, 'to' => $choice];
				}

			$this->log->recordAs($userId, 'notify.prefs_changed', 'user', $userId, null, ['kinds' => $changes, 'via' => 'stop link']);
			});
		}

	private function stopWhat(string $kind): string
		{
		return $kind === StopLinks::SUMMARY ? 'your daily summary' : $this->kinds->name($kind);
		}

	/** "a…@example.com": enough to recognize, not enough to collect. */
	public static function maskAddress(string $address): string
		{
		$at = strrpos($address, '@');

		if ($at === false || $at === 0)
			{
			return '…';
			}

		return mb_substr($address, 0, 1, 'UTF-8') . '…' . substr($address, $at);
		}

	// ======================================================== the lines

	/**
	 * Consecutive lines with the same person, "for", change, thing and
	 * copy, within 30 minutes of the group's first, become one line that
	 * opens (as the feed groups, C5 Q12 B). Pure, for the self-test.
	 *
	 * @param list<array<string,mixed>> $rows in reading order
	 * @return list<list<array<string,mixed>>>
	 */
	public static function group(array $rows): array
		{
		$out = [];
		$cur = [];

		foreach ($rows as $r)
			{
			if ($cur !== [])
				{
				$f = $cur[0];

				if (self::groupKey($f) === self::groupKey($r)
					&& abs((strtotime($r['at'] . ' UTC') ?: 0) - (strtotime($f['at'] . ' UTC') ?: 0)) <= self::GROUP_SECONDS)
					{
					$cur[] = $r;
					continue;
					}

				$out[] = $cur;
				}

			$cur = [$r];
			}

		if ($cur !== [])
			{
			$out[] = $cur;
			}

		return $out;
		}

	/** @param array<string,mixed> $r */
	private static function groupKey(array $r): string
		{
		return implode('|', [$r['actor'] ?? '', $r['for'] ?? '', $r['action'], $r['kind'], $r['thingType'], $r['thingId'] ?? '', $r['copyOf'] ?? '', $r['why']]);
		}

	// ======================================================== helpers

	/**
	 * A thing the person whose rights apply may see: it exists, is not in
	 * the bin, and they hold its "see" permissions in its project. 404
	 * otherwise, as every thing page.
	 */
	private function requireThing(string $type, int $id): void
		{
		// Part 10b step 20d: a module row whose table has a follows table, seen
		// by its page's own rule by the person whose rights apply.
		if ($this->modules !== null && !isset(NotificationStore::FOLLOWS[$type]) && ModuleRowWho::looksLikeKind($type))
			{
			if ($id <= 0 || ($this->modules->facts($type)['follows'] ?? null) === null || !$this->modules->sees($this->subject(), $type, $id))
				{
				throw new NotFound();
				}

			return;
			}

		if (!isset(NotificationStore::FOLLOWS[$type]) || $id <= 0)
			{
			throw new NotFound();
			}

		$t = $this->lookup->things(NotifyLines::PLACES[$type][0], [$id])[$id] ?? null;

		if ($t === null || $t['binned'] || $t['projectId'] === null)
			{
			throw new NotFound();
			}

		foreach (NotifyLines::SEE[$type] as $perm)
			{
			if (!$this->permissions->can($perm, $t['projectId']))
				{
				throw new NotFound();
				}
			}
		}

	/**
	 * @param array{state:string, reason:string}|null $row
	 */
	private function followWhy(?array $row, int $who): string
		{
		$you = $this->otherName($who);
		$w   = $you ?? 'You';
		$was = $you === null ? 'were' : 'was';
		$is  = $you === null ? 'are' : 'is';

		if ($row === null)
			{
			return ($you === null ? 'Follow' : 'Follow for ' . $you) . ' to hear about new ' . bfm_label('comment', true, true) . ' and changes here.';
			}

		if ($row['state'] === 'stopped')
			{
			return $w . ' stopped following this. Being assigned or mentioned, or commenting, starts it again.';
			}

		return match ($row['reason'])
			{
			'added'     => $w . ' added this.',
			'assigned'  => $w . ' ' . $was . ' assigned to this.',
			'commented' => $w . ' commented on this.',
			'mentioned' => $w . ' ' . $was . ' mentioned here.',
			default     => $w . ' ' . $is . ' following this by choice.',
			};
		}

	/**
	 * The kinds a person here sees on "Email me about": core's, and those of
	 * the modules on for the account (Part 10b step 20d).
	 *
	 * @return list<string>
	 */
	private function kindsHere(): array
		{
		return $this->modules === null ? $this->kinds->all() : $this->kinds->onlyFor($this->modules->onModules());
		}

	/** The person logged in, or null for a visitor. */
	private function reader(): ?int
		{
		if (!$this->session->isResolved())
			{
			return null;
			}

		return $this->session->user()?->id;
		}

	private function me(): int
		{
		return $this->reader() ?? throw new \LogicException('Notifications need a logged-in user: is the route inside RequireLogin?');
		}

	/** The person whose rights apply: the one acted for, else the one logged in. */
	private function subject(): int
		{
		return $this->permissions->projectSubjectId() ?? throw new \LogicException('Notifications need a logged-in user: is the route inside RequireLogin?');
		}

	/** The acted-for person's name when $who is not the one logged in, else null ("you"). */
	private function otherName(int $who): ?string
		{
		return $who === $this->me() ? null : $this->lines->personName($who);
		}

	/** "7 AM", "12 PM", "12 AM". */
	public static function hourLabel(int $h): string
		{
		$h = max(0, min(23, $h));

		return ($h % 12 === 0 ? 12 : $h % 12) . ($h < 12 ? ' AM' : ' PM');
		}
	}
