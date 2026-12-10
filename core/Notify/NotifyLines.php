<?php
declare(strict_types=1);

namespace Bfm\Core\Notify;

use Bfm\Core\Log\Actions;
use Bfm\Core\Log\FeedLookup;
use Bfm\Core\Log\FeedService;
use Bfm\Core\Modules\ModuleRowWho;
use Bfm\Core\Modules\Verbs\SelfReported;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Words\Words;

/**
 * Draws stored notification lines for one reader: the sentence, the link
 * to the thing (or none, when the reader can no longer see it), the
 * excerpt, where, and why (C6-BUILDPLAN.md sections 6 and 7).
 *
 * One drawing for every place a line appears: the Notifications page
 * (NotificationService, Part 2) and the mails (NotifyMail, Part 3), so a
 * mail never says something the page would not. Moved out of
 * NotificationService in Part 3, unchanged except: due reminders and
 * security notices have their own sentences, a copy of a due reminder
 * names the child, and security lines say "security" as their why.
 *
 * Every line is checked against its reader when drawn: the thing must
 * exist, not be in the bin, and the reader must hold its "see"
 * permissions in the project it is in now. Otherwise the line keeps its
 * recorded name and has no link. Callers decide what that means: the page
 * shows it plainly; mail skips it (NotifyMail::visible()).
 *
 * MODULE ROWS (M1 Part 10b step 20d). With ModuleRowWho handed in, a line
 * whose thing type is a module kind (`<id>_<table>`) is checked by its row
 * page's own rule for the reader (ModuleRowWho::shownTo; a comment's line
 * also needs comment.view), links to the row's page, and takes the row's
 * title as it is now. A line whose module is off for the account is drawn
 * with 'hidden' true and 'seen' false: the Notifications page leaves it out
 * and mail skips it, until the module is on again. Its sentence is the
 * module line's own words (Actions::says), or core's for comments.
 *
 * WORDS (M1 Part 14 step 24g; P14-Q4 A). A line is worded for its own
 * project: the project its thing is in now when the reader may see it there,
 * else the project the line recorded (bfm_label(..., $projectId); the
 * sentence patterns' placeholders through Words::fill). The page's kinds are
 * read once (Words::prime).
 *
 * Machinery: it answers about any reader it is given. Built per account
 * (the engine, lookup and names are that account's); never on Deps.
 */
final class NotifyLines
	{
	/** What a reader must hold in the thing's project to see a line's thing. */
	public const SEE = [
		'item'       => ['project.view', 'item.view'],
		'discussion' => ['project.view', 'comment.view'],
		'file'       => ['project.view', 'file.view'],
		'project'    => ['project.view'],
		];

	/** thing type => FeedLookup table, address part */
	public const PLACES = [
		'item'       => ['items', 'items'],
		'discussion' => ['discussions', 'discussions'],
		'file'       => ['files', 'files'],
		'project'    => ['projects', null],
		];

	/** @var array<int,string>|null */
	private ?array $names = null;

	public function __construct(
		private readonly PermissionEngine $engine,
		private readonly FeedLookup $lookup,
		private readonly NotifyKinds $kinds,
		private readonly Actions $actions,
		private readonly UserAccessStore $access,
		private readonly ?ModuleRowWho $modules = null,
		/**
		 * M2 Part 3 step 3f (P3-Q1 A): a module kind and row id => whether the
		 * row's page, drawn now for the reader, places {part comments}
		 * (ModuleThing::partShown). Given only for the reader's own list
		 * (NotificationService), never for mail: BFM Cron writes mail for many
		 * people in one run and a page is drawn for one reader a run. A line
		 * about a comment on a module row shows its first words, and links to
		 * the comment, only when this says yes; otherwise, and always in mail,
		 * it says who and where and links to the row's page.
		 *
		 * @var (\Closure(string,int):bool)|null
		 */
		private readonly ?\Closure $commentsShown = null,
	)
		{
		}

	/**
	 * Groups (NotificationService::group()) drawn for $me.
	 *
	 * @param list<list<array<string,mixed>>> $groups
	 * @return list<array<string,mixed>>
	 */
	public function render(int $me, array $groups): array
		{
		// What each line's thing is now: one query per kind for the page.
		$want = ['items' => [], 'discussions' => [], 'files' => [], 'projects' => []];
		$mods = [];
		$cids = [];

		foreach ($groups as $g)
			{
			foreach ($g as $r)
				{
				if (isset(self::PLACES[$r['thingType']]) && $r['thingId'] !== null)
					{
					$want[self::PLACES[$r['thingType']][0]][] = $r['thingId'];
					}
				elseif ($this->isModule($r['thingType']) && $r['thingId'] !== null)
					{
					$mods[$r['thingType']][] = $r['thingId'];
					}

				if ($r['commentId'] !== null)
					{
					$cids[] = $r['commentId'];
					}
				}
			}

		$now = [];

		foreach ($want as $table => $ids)
			{
			$now[$table] = $this->lookup->things($table, $ids);
			}

		// Part 10b step 20d: module rows this reader may see now, per kind.
		foreach ($mods as $kind => $ids)
			{
			$now['module:' . $kind] = $this->modules->shownTo($me, $kind, $ids);
			}

		$comments = $this->lookup->comments($cids);
		$tree     = $this->engine->projects();
		$lines    = [];
		$pids     = [];

		foreach ($groups as $g)
			{
			foreach ($g as $r)
				{
				$pids[] = (int) ($r['projectId'] ?? 0);
				}
			}

		Words::active()?->prime($pids);

		foreach ($groups as $g)
			{
			$entries = [];

			foreach ($g as $r)
				{
				$entries[] = $this->line($me, $r, $now, $comments, $tree);
				}

			$hidden = $this->isModule((string) $g[0]['thingType']) && !$this->modules->isOn((string) $g[0]['thingType']);

			$first = $entries[0];
			$n     = count($entries);

			$lines[] = [
				'id'       => $first['id'],
				'unread'   => in_array(true, array_column($entries, 'unread'), true),
				'parts'    => $n === 1 ? $first['parts'] : $this->groupParts($g[0], $first, $n),
				'excerpt'  => $n === 1 ? $first['excerpt'] : null,
				'why'      => $first['why'],
				'where'    => $first['where'],
				'at'       => $first['at'],
				'count'    => $n,
				'children' => $n === 1 ? [] : $entries,
				'seen'     => $first['seen'] && !$hidden,
				'kind'     => (string) $g[0]['kind'],
				'action'   => (string) $g[0]['action'],
				'thing'    => (string) $g[0]['thingType'],
				'hidden'   => $hidden,
				];
			}

		return $lines;
		}

	/** The person's display name in this account, or "Someone". */
	public function personName(int $id): string
		{
		if ($this->names === null)
			{
			$this->names = [];

			foreach ($this->access->everyone() as $p)
				{
				$this->names[$p['id']] = $p['name'];
				}
			}

		return $this->names[$id] ?? 'Someone';
		}

	/**
	 * Why a mail was sent, as a sentence for its footer (section 7):
	 * "You're following “Essay”", "Copies of what Anna is told".
	 *
	 * @param array<string,mixed> $r a stored line
	 */
	public function mailReason(array $r, ?string $title): string
		{
		$t = $title !== null && $title !== '' ? '“' . $title . '”' : 'this';

		if ($this->kinds->has($r['kind']) && $this->kinds->isSecurity($r['kind']))
			{
			return 'This is a security notice about your login.';
			}

		return match ($r['why'])
			{
			'assigned'  => 'You are assigned to ' . $t . '.',
			'mentioned' => 'You were mentioned.',
			'member'    => 'This is about your membership of ' . $t . '.',
			'involved'  => match (self::via($r))
				{
				'assigned'  => 'You are assigned to ' . $t . '.',
				'added'     => 'You added ' . $t . '.',
				'commented' => 'You commented on ' . $t . '.',
				'mentioned' => 'You were mentioned in ' . $t . '.',
				default     => 'You are involved in ' . $t . '.',
				},
			'following' => 'You are following ' . $t . '.',
			'project'   => 'You follow the ' . bfm_label('project', false, true, self::pid($r)) . ' this is in.',
			'for_you'   => 'This change was made for you.',
			// Part 10b step 20d: a module kind's `who`.
			'owner'       => $t === 'this' ? 'This is yours.' : ucfirst($t) . ' is yours.',
			'responsible' => 'You are responsible for ' . $this->personName((int) ($r['details']['person'] ?? 0)) . '.',
			'see_all'     => 'You can see everyone\'s work here.',
			'copy'      => 'You asked for copies of what ' . ($r['copyOf'] === null ? 'someone' : $this->personName((int) $r['copyOf'])) . ' is told.',
			default     => 'You are told about ' . $t . '.',
			};
		}

	/** A drawn line's sentence as plain text. */
	public static function text(array $line): string
		{
		return implode('', array_map(static fn (array $p): string => (string) $p['text'], $line['parts']));
		}

	/** A drawn line's link inside the site, or null. */
	public static function href(array $line): ?string
		{
		foreach ($line['parts'] as $p)
			{
			if ($p['href'] !== null)
				{
				return (string) $p['href'];
				}
			}

		return null;
		}

	// ================================================================ lines

	/**
	 * One stored line as the page draws it.
	 *
	 * @param array<string,mixed> $r
	 * @param array<string, array<int, array{title:string, place:?int, projectId:?int, binned:bool}>> $now
	 * @param array<int, array{body:string, binned:bool, projectId:int}> $comments
	 * @param array<int, array<string,mixed>> $tree
	 * @return array{id:int, unread:bool, parts:list<array{text:string, href:?string}>, excerpt:?string, why:string, where:?string, at:string, seen:bool}
	 */
	private function line(int $me, array $r, array $now, array $comments, array $tree): array
		{
		$type  = $r['thingType'];
		$title = $r['thingName'];
		$href  = null;
		$pid   = $r['projectId'];

		// Where the thing is now, and whether this reader may see it there.
		if (isset(self::PLACES[$type]) && $r['thingId'] !== null)
			{
			[$table, $path] = self::PLACES[$type];
			$t              = $now[$table][$r['thingId']] ?? null;

			if ($t !== null && !$t['binned'])
				{
				$at = $type === 'project' ? $r['thingId'] : $t['projectId'];

				if ($at !== null && isset($tree[$at]) && $this->readerSees($me, $type, $at, $r['commentId'] !== null))
					{
					$title = $t['title'];
					$href  = $path === null ? '/projects/' . $at : '/projects/' . $at . '/' . $path . '/' . $r['thingId'];
					$pid   = $at;
					}
				}
			}
		elseif ($this->isModule($type) && $r['thingId'] !== null)
			{
			// Part 10b step 20d: the row's page's own rule, for this reader.
			$t = $now['module:' . $type][$r['thingId']] ?? null;

			if ($t !== null && ($r['commentId'] === null
				|| ($t['projectId'] !== null && $this->engine->allows($me, 'comment.view', $t['projectId']))))
				{
				$title = $t['title'];
				$href  = $t['url'];
				$pid   = $t['projectId'];
				}
			}

		$excerpt = null;

		// Step 3f: a comment on a module row only while the row's page shows its comments to this reader.
		$commentShown = !$this->isModule($type) || ($this->commentsShown !== null && $r['thingId'] !== null
			&& ($this->commentsShown)((string) $type, (int) $r['thingId']) === true);

		if ($href !== null && $r['commentId'] !== null && $commentShown)
			{
			$c = $comments[$r['commentId']] ?? null;

			if ($c !== null && !$c['binned'])
				{
				$href = '/projects/' . $c['projectId'] . '/comments/' . $r['commentId'];

				if (in_array($r['action'], ['comment.added', 'comment.changed'], true))
					{
					$excerpt = FeedService::excerpt($c['body']);
					}
				}
			}

		if ($title === null && $type === 'project' && $pid !== null && isset($tree[$pid]))
			{
			// Removed from a project (section 6): its name, which they knew.
			$title = (string) $tree[$pid]['name'];
			}

		$visible = $href !== null;
		$where   = null;

		if ($visible && $type !== 'project' && $pid !== null && isset($tree[$pid]))
			{
			$where = (string) $tree[$pid]['name'];
			}

		return [
			'id'      => $r['id'],
			'unread'  => !$r['read'],
			'parts'   => $this->parts($me, $r, $title, $href, (int) ($pid ?? 0)),
			'excerpt' => $excerpt,
			'why'     => $this->whyText($r),
			'where'   => $where,
			'at'      => $r['at'],
			'seen'    => $visible,
			];
		}

	/**
	 * The sentence, split at {thing} so the page can link it.
	 *
	 * @param array<string,mixed> $r
	 * @return list<array{text:string, href:?string}>
	 */
	private function parts(int $me, array $r, ?string $title, ?string $href, int $pid): array
		{
		$says  = Words::fill($this->says($r), $pid);
		$you   = $r['copyOf'] !== null ? $this->personName($r['copyOf']) : 'you';
		$actor = $r['actor'] === null ? 'Someone' : $this->personName($r['actor']);

		if ($r['for'] !== null)
			{
			$actor .= ', for ' . ($r['for'] === $me ? 'you' : ($r['for'] === $r['copyOf'] ? $you : $this->personName($r['for'])));
			}

		$says  = str_replace(['{actor}', '{you}'], [$actor, $you], $says);
		$says  = ucfirst($says);
		$thing = $title !== null ? '“' . $title . '”' : $this->nounOf($r['thingType'], $pid);
		$bits  = explode('{thing}', $says, 2);
		$out   = [['text' => $bits[0], 'href' => null]];

		if (count($bits) === 2)
			{
			$out[] = ['text' => $thing, 'href' => $href];
			$out[] = ['text' => $bits[1], 'href' => null];
			}

		// M2 Part 2 step 2b (M2-Q13 A): a row made for another person names them ("for you" to that
		// person); then M1 Part 12 step 22d (P12-Q8 A): a module line whose save was self-reported says so.
		$details  = is_array($r['details'] ?? null) ? $r['details'] : [];
		$isModule = $this->actions->module((string) $r['action']) !== null;
		$out[]    = ['text' => \Bfm\Core\Modules\Verbs\ForPerson::note($details, $isModule, fn (int $id): string => $id === $me ? 'you'
			: ($id === $r['copyOf'] ? $you : $this->personName($id))) . SelfReported::note($details, $isModule), 'href' => null];

		return array_values(array_filter($out, static fn (array $p): bool => $p['text'] !== ''));
		}

	/**
	 * The sentence pattern for a line: {actor}, {you} (or the child's
	 * name, for a copy), {thing}, {project}.
	 *
	 * @param array<string,mixed> $r
	 */
	private function says(array $r): string
		{
		$d      = $r['details'];
		$change = is_string($d['change'] ?? null) ? $d['change'] : null;

		switch ($r['kind'])
			{
			case 'assigned':
				if ($change === 'removed')
					{
					return '{actor} took {you} off {thing}';
					}

				return !empty($d['new']) ? '{actor} added {thing} and assigned {you}' : '{actor} assigned {you} to {thing}';

			case 'mentioned':
				return $r['action'] === 'discussion.started'
					? '{actor} mentioned {you} in the {discussion} {thing}'
					: '{actor} mentioned {you} in one of the {comments} on {thing}';

			case 'members':
				return match ($change)
					{
					'removed'  => '{actor} removed {you} from {thing}',
					'restored' => '{actor} let {you} back into {thing}',
					default    => '{actor} added {you} to {thing}',
					};

			case 'due':
				$s = ($d['which'] ?? '') === 'overdue' ? '{thing} is overdue' : '{thing} is due tomorrow';

				// A copy (Q5 A) says whose it is.
				return $r['copyOf'] !== null ? $s . ' for {you}' : $s;

			case 'due_changed':
				$to = null;

				foreach (['due_at', 'due_on'] as $k)
					{
					if (is_array($d[$k] ?? null) && array_key_exists('to', $d[$k]))
						{
						$to = $d[$k]['to'];
						break;
						}
					}

				if ($to === null || $to === '')
					{
					return '{actor} removed the due date of {thing}';
					}

				return '{actor} changed the due date of {thing} to ' . self::dueText((string) $to);

			case 'project_new':
				if ($r['action'] === 'item.added_several')
					{
					$n = (int) ($d['count'] ?? 0);
					$w = $n === 1 ? '1 {item}' : ($n > 1 ? $n . ' {items}' : 'several {items}');

					return '{actor} added ' . $w . ($r['thingType'] === 'project' ? ' in {thing}' : ' under {thing}');
					}
				break;

			// Security notices (section 9). Placeholders are replaced in
			// parts(); a passkey's name is the user's own text, escaped
			// wherever it is printed.
			case 'sec_passkey_removed':
				$label = is_string($d['label'] ?? null) && $d['label'] !== '' ? '“' . str_replace(['{', '}'], '', $d['label']) . '”' : 'a passkey';

				return 'The passkey ' . $label . ' was removed from your login';

			case 'sec_locked_out':
				return 'Your login name was locked after too many wrong passwords';

			case 'sec_logins_ended':
				return !empty($d['by_admin']) ? 'An administrator ended all your logins' : 'Your other logins were ended';

			// C8 (Q17 A). The device words come from UserAgentLabel, never
			// the raw header; braces stripped as for a passkey's name.
			case 'sec_new_browser':
				$device = is_string($d['device'] ?? null) && $d['device'] !== '' ? str_replace(['{', '}'], '', $d['device']) : 'a browser';

				return 'Someone logged in as you from a new browser (' . $device . ')';
			}

		if ($this->kinds->has($r['kind']) && $this->kinds->isSecurity($r['kind']))
			{
			return (string) preg_replace('/\ASecurity:\s*/', '', $this->kinds->name($r['kind']));
			}

		return $this->actions->says($r['action']) ?? '{actor} changed {thing}';
		}

	/**
	 * @param array<string,mixed> $first the group's first stored line
	 * @param array{parts:list<array{text:string, href:?string}>} $drawn
	 * @return list<array{text:string, href:?string}>
	 */
	private function groupParts(array $first, array $drawn, int $n): array
		{
		$parts = $drawn['parts'];

		if ($first['action'] === 'comment.added' && $first['kind'] !== 'mentioned')
			{
			// "Pat commented 3 times on “Essay draft”"
			foreach ($parts as $i => $p)
				{
				if ($p['href'] === null && str_contains($p['text'], ' commented on '))
					{
					$parts[$i]['text'] = str_replace(' commented on ', ' commented ' . $n . ' times on ', $p['text']);

					return $parts;
					}
				}
			}

		$parts[] = ['text' => ' (' . $n . ' times)', 'href' => null];

		return $parts;
		}

	/** @param array<string,mixed> $r */
	private function whyText(array $r): string
		{
		if ($this->kinds->has($r['kind']) && $this->kinds->isSecurity($r['kind']))
			{
			return 'security';
			}

		return match ($r['why'])
			{
			'assigned'  => 'assigned',
			'mentioned' => 'mentioned',
			'member'    => 'member',
			'involved'  => match (self::via($r))
				{
				'assigned'  => 'you’re assigned',
				'added'     => 'you added it',
				'commented' => 'you commented',
				'mentioned' => 'you were mentioned',
				default     => 'involved',
				},
			'following' => 'following',
			'project'   => 'following the ' . bfm_label('project', false, true, self::pid($r)),
			'for_you'   => 'made for you',
			// Part 10b step 20d: a module kind's `who`.
			'owner'       => 'yours',
			'responsible' => 'for ' . $this->personName((int) ($r['details']['person'] ?? 0)),
			'see_all'     => 'you see everyone’s',
			'copy'      => 'for ' . ($r['copyOf'] === null ? 'someone' : $this->personName($r['copyOf'])),
			default     => (string) $r['why'],
			};
		}

	/**
	 * Whether the reader holds every permission a line's thing needs in the
	 * project it is in now (a comment's line also comment.view).
	 */
	private function readerSees(int $me, string $type, int $projectId, bool $comment): bool
		{
		$need = self::SEE[$type] ?? null;

		if ($need === null)
			{
			return false;
			}

		if ($comment)
			{
			$need[] = 'comment.view';
			}

		foreach (array_unique($need) as $perm)
			{
			if (!$this->engine->allows($me, $perm, $projectId))
				{
				return false;
				}
			}

		return true;
		}

	// ============================================================ helpers

	/**
	 * How an 'involved' line's reader came to follow its thing (Q-B A):
	 * added, assigned, commented or mentioned; '' for a line made before
	 * this was kept, which still says "involved".
	 *
	 * @param array<string,mixed> $r
	 */
	private static function via(array $r): string
		{
		$v = is_array($r['details'] ?? null) ? ($r['details']['via'] ?? '') : '';

		return is_string($v) ? $v : '';
		}

	private static function dueText(string $v): string
		{
		$d = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($v, 0, 10), new \DateTimeZone('UTC'));

		return $d === false ? $v : $d->format('M j, Y');
		}

	/**
	 * A thing's noun when its name is not known: core's, or a module row's
	 * page title ("the lesson", Part 10b step 20d), with "the", never "a" or
	 * "an", since the word can change (P14-Q3 A).
	 */
	private function nounOf(string $type, int $pid): string
		{
		if ($this->isModule($type))
			{
			$f = $this->modules->facts($type);

			return 'the ' . ($f === null ? 'row' : Words::mid(trim($f['noun'])));
			}

		return self::noun($type, $pid);
		}

	/** A stored line's project, for its words (0: none, the account's word). @param array<string,mixed> $r */
	private static function pid(array $r): int
		{
		return (int) ($r['projectId'] ?? 0);
		}

	/** Whether a thing type is a module kind (Part 10b step 20d), when module rows are known here. */
	private function isModule(string $type): bool
		{
		return $this->modules !== null && !isset(self::PLACES[$type]) && ModuleRowWho::looksLikeKind($type);
		}

	private static function noun(string $type, int $pid): string
		{
		return match ($type)
			{
			'discussion' => 'the ' . bfm_label('discussion', false, true, $pid),
			'file'       => 'the ' . bfm_label('file', false, true, $pid),
			'project'    => 'the ' . bfm_label('project', false, true, $pid),
			'user'       => 'your login',
			default      => 'the ' . bfm_label('item', false, true, $pid),
			};
		}
	}
