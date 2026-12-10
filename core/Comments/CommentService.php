<?php
declare(strict_types=1);

namespace Bfm\Core\Comments;

use Bfm\Core\Auth\LoginName;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Files\FileThing;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\ToolAccess;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Projects\MembershipStore;
use Bfm\Core\Settings\Settings;
use Bfm\Core\Text\Markdown;

/**
 * Comments on anything (C3-BUILDPLAN.md sections 4-8). What pages get as
 * Deps::comments(); the bin tools build their own with ToolAccess.
 *
 * Every call names a kind and an id ('item', 42). The kind's own service
 * makes the thing handle (CommentKinds::resolve()), having answered 404
 * for something the person may not see or that is in the bin. This class
 * never takes a handle from a caller.
 *
 * Who sees: comment.view in the thing's project (rule 9 leaves it open in
 * archived projects). Without it, the comments answer 404, as items do.
 *
 * Who writes (section 4):
 *   - add: comment.own; not on a closed thing (Q9 B); not in an archived
 *     project (the handle's lockedReason).
 *   - change, delete, restore your own: comment.own (a discussion's
 *     opening post: discussion.start). Anyone's: comment.any, shown
 *     "edited by Pat" (Q7 A). Closing does not stop owners changing their
 *     own. A comment written while acting for Anna is Anna's (Q11 B).
 *   - a discussion's opening post cannot be deleted on its own.
 *   - close and reopen: whoever the thing says (mayClose).
 *
 * Authors (Q11 B): author_id is the person whose work it is (the acted-for
 * person); written_by_id is set only when someone else typed it. "Edited
 * by" and "deleted by" record the person who typed (the log says "X, for
 * Y" either way).
 *
 * Text: Markdown, 1-20,000 characters (as item notes). Mentions (Q12 B):
 * stored in the text as @[Name](u:42). Typing @ and a login name
 * (@pat@carlton.home) is turned into that on save; every stored name is
 * rewritten to the person's current name. A new mention of someone who
 * cannot read the thing's comments is refused; one already in the text
 * stays when that person later loses sight of it.
 *
 * Every change is one transaction with its log row.
 */
final class CommentService
	{
	/** The thread shows this many, then "Show N earlier" (Q5 A). */
	public const THREAD_PAGE = 50;

	private const STORED_MENTION = '/@\[([^\[\]\r\n]{0,200})\]\(u:([0-9]{1,19})\)/u';

	private const LOGIN_MENTION = '/(?<![\w.@\]])@([^\s@<>"\'\\\\\[\]()]{1,64}@[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+)/iu';

	/** @var array<int, array{id:int, login:string, name:string, active:bool, owner:bool, limitId:?int}>|null */
	private ?array $people = null;

	/** @var array<int,string> project id => baseline datetime, per request */
	private array $baselines = [];

	public function __construct(
		private readonly Permissions|ToolAccess $guard,
		private readonly CommentKinds $kinds,
		private readonly CommentStore $comments,
		private readonly MentionStore $mentions,
		private readonly VersionStore $versions,
		private readonly SeenStore $seen,
		private readonly UserAccessStore $access,
		private readonly MembershipStore $members,
		private readonly PermissionEngine $engine,
		private readonly Settings $settings,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
		// C8 (Q22 A): person id => the address of their page under the
		// site's folder when the reader may open it, else null
		// (People\PersonPages). Without it mentions are never links.
		private readonly ?\Closure $personHref = null,
	)
		{
		}

	// ============================================================== reads

	/**
	 * What the person may do with a thing's comments, for showing controls
	 * (a courtesy: every change checks again). 404 when the thing is not
	 * theirs to see; view false when they see it but not its comments.
	 *
	 * @return array{view:bool, add:bool, closed:bool, close:bool, reason:?string}
	 */
	public function abilities(string $kind, int $thingId): array
		{
		$t      = $this->kinds->resolve($kind, $thingId);
		$view   = $this->mayRead($t);
		$closed = $t->closedAt !== null;

		return [
			'view'   => $view,
			'add'    => $view && $t->lockedReason === null && !$closed && $this->can('comment.own', $t->projectId),
			'closed' => $closed,
			'close'  => $view && $t->lockedReason === null && $t->mayClose,
			'reason' => $t->lockedReason ?? ($closed ? bfm_label('comment', true) . ' are closed.' : null),
			];
		}

	/**
	 * One thing's comments, oldest first: the latest 50, or the 50 before
	 * comment $before ("Show N earlier"). Deleted ones appear as their mark
	 * (Q8 B): no text. A discussion's opening post is left out (the
	 * discussion page shows it as the post).
	 *
	 * @return array{thing:array{kind:string, id:int, projectId:int, title:string}, comments:list<array<string,mixed>>, earlier:int, newSince:?string}
	 */
	public function thread(string $kind, int $thingId, ?int $before = null): array
		{
		$t   = $this->seenThing($kind, $thingId);
		$def = $this->kinds->get($kind);
		$got = $this->comments->thread($def['link'], $def['column'], $thingId, $t->openingCommentId, $before, self::THREAD_PAGE);

		$since  = $this->newSince($t);
		$counts = $this->versions->counts(array_column($got['rows'], 'id'));
		$names  = $this->mentionLookup($t, array_column($got['rows'], 'body'));

		return [
			'thing'    => ['kind' => $t->kind, 'id' => $t->id, 'projectId' => $t->projectId, 'title' => $t->title],
			'comments' => array_map(fn (array $r): array => $this->present($r, $t, $since, $counts[$r['id']] ?? 0, $names), $got['rows']),
			'earlier'  => $got['earlier'],
			'newSince' => $since,
			];
		}

	/**
	 * One comment as the thread shows it (the discussion page's opening
	 * post, a comment's own small forms). 404 unless the person may read
	 * it.
	 *
	 * @return array<string,mixed>
	 */
	public function show(int $commentId): array
		{
		[$row, $t] = $this->loadComment($commentId);

		return $this->present($row, $t, $this->newSince($t), $this->versions->counts([$commentId])[$commentId] ?? 0, $this->mentionLookup($t, [$row['body']]))
			+ ['thing' => ['kind' => $t->kind, 'id' => $t->id, 'projectId' => $t->projectId, 'title' => $t->title]];
		}

	/**
	 * Where a comment lives, for the /projects/{id}/comments/{c} redirect
	 * (links from C5 and C6). 404 unless the person may read it; a deleted
	 * one is found too (its mark is in the thread).
	 *
	 * @return array{kind:string, thingId:int, projectId:int}
	 */
	public function locate(int $commentId): array
		{
		[$row, $t] = $this->loadComment($commentId);

		return ['kind' => $t->kind, 'thingId' => $t->id, 'projectId' => $t->projectId];
		}

	/**
	 * A comment as a thing files hang on (C4 section 5, Q12 A), for
	 * FileKinds ('comment'). 404 unless the person may read it; a deleted
	 * comment's files are hidden with it (404 too). Archived: locked, as
	 * the comment itself.
	 */
	public function fileThing(int $commentId): FileThing
		{
		[$row, $t] = $this->loadComment($commentId);

		if ($row['deletedAt'] !== null)
			{
			throw new NotFound();
			}

		return new FileThing(
			kind:         'comment', // word: a key
			id:           $row['id'],
			projectId:    $t->projectId,
			title:        $t->title,
			lockedReason: $t->lockedReason,
			onKind:       $t->kind,
			onId:         $t->id,
			// M2 Part 2 step 2f: a module row's comments' files, only while its page draws {part comments}.
			mayBeSent:    $t->filesMayBeSent,
			);
		}

	/**
	 * Where a thing's comments live, for FileService (a thread's files, a
	 * comment with files): its project, title, and why it is locked
	 * (archived), or null. 404 as thread().
	 *
	 * @return array{projectId:int, title:string, locked:?string}
	 */
	public function place(string $kind, int $thingId): array
		{
		$t = $this->seenThing($kind, $thingId);

		return ['projectId' => $t->projectId, 'title' => $t->title, 'locked' => $t->lockedReason];
		}

	/**
	 * Comment counts for a list (Q13 B: "12 comments, 3 new"), one grouped
	 * query per call. Things whose comments the person may not read are left
	 * out; ids from another account are ignored.
	 *
	 * @param list<int> $thingIds
	 * @return array<int, array{total:int, new:int}>
	 */
	public function counts(string $kind, array $thingIds): array
		{
		$def = $this->kinds->get($kind);
		$ids = array_values(array_unique(array_map('intval', $thingIds)));

		if ($ids === [])
			{
			return [];
			}

		$visible = [];
		$bases   = [];
		$me      = $this->subjectId();

		foreach ($this->comments->projectsOf($def['table'], $ids, $def['project']) as $tid => $pid)
			{
			if (!$this->guard instanceof ToolAccess && !($this->can('project.view', $pid) && $this->can('comment.view', $pid)))
				{
				continue;
				}

			$visible[] = $tid;

			if ($me !== null)
				{
				$bases[$pid] = $this->baseline($me, $pid);
				}
			}

		$rows = $this->comments->counts($def, $visible, $me, $bases, '9999-12-31 23:59:59');
		$out  = [];

		foreach ($visible as $tid)
			{
			$out[$tid] = $rows[$tid] ?? ['total' => 0, 'new' => 0];
			}

		return $out;
		}

	/**
	 * The earlier versions of a comment (P-1 B), oldest first, then the
	 * current text: for anyone who may read the comment. Not for a deleted
	 * one (its text is not shown).
	 *
	 * @return list<array{id:?int, body:string, html:string, writtenAt:string, replacedAt:?string, replacedByName:?string, current:bool}>
	 */
	public function versions(int $commentId): array
		{
		[$row, $t] = $this->loadComment($commentId);

		if ($row['deletedAt'] !== null)
			{
			throw new NotFound();
			}

		$out   = [];
		$old   = $this->versions->forComment($commentId);
		$names = $this->mentionLookup($t, array_merge(array_column($old, 'body'), [$row['body']]));

		foreach ($old as $v)
			{
			$out[] = [
				'id'             => $v['id'],
				'body'           => $v['body'],
				'html'           => Markdown::toHtml($v['body'], $names),
				'writtenAt'      => $v['writtenAt'],
				'replacedAt'     => $v['replacedAt'],
				'replacedByName' => $this->personName($v['replacedBy']),
				'current'        => false,
				];
			}

		$out[] = [
			'id'             => null,
			'body'           => $row['body'],
			'html'           => Markdown::toHtml($row['body'], $names),
			'writtenAt'      => $row['editedAt'] ?? $row['createdAt'],
			'replacedAt'     => null,
			'replacedByName' => null,
			'current'        => true,
			];

		return $out;
		}

	/**
	 * May the person remove an earlier version of this comment (P-4 A):
	 * "Change any comment" in its project, not archived. For showing the
	 * Remove control; removeVersion() checks again. 404 as versions().
	 */
	public function mayRemoveVersions(int $commentId): bool
		{
		[, $t] = $this->loadComment($commentId);

		return $t->lockedReason === null && $this->can('comment.any', $t->projectId);
		}

	/**
	 * Who can be mentioned on this thing (the @ list, section 8): active
	 * people who can read its comments, the person writing left out, by
	 * name. Numbers and names only: no login names, no addresses. For
	 * anyone who may write or change comments here; 404 as thread().
	 *
	 * @return list<array{id:int, name:string}>
	 */
	public function mentionable(string $kind, int $thingId): array
		{
		$t = $this->seenThing($kind, $thingId);

		if (!$this->can('comment.own', $t->projectId) && !$this->can('comment.any', $t->projectId))
			{
			throw new Forbidden('You do not have permission to do that here.');
			}

		return $this->readers($t->kind, $t->projectId);
		}

	/**
	 * The @ list for a thing not made yet (a discussion being started): the
	 * same people, for someone who may start one in this project (the
	 * kind's opening permission). 404 for a project they may not see.
	 *
	 * @return list<array{id:int, name:string}>
	 */
	public function mentionableForNew(string $kind, int $projectId): array
		{
		if (!$this->kinds->has($kind) || $this->engine->project($projectId) === null)
			{
			throw new NotFound();
			}

		if (!$this->guard instanceof ToolAccess && !($this->can('project.view', $projectId) && $this->can('comment.view', $projectId)))
			{
			throw new NotFound();
			}

		$this->requirePerm($this->kinds->get($kind)['opening'][1] ?? 'comment.own', $projectId);

		return $this->readers($kind, $projectId);
		}

	/**
	 * Comments deleted one by one in a project (section 6: the project bin
	 * lists them), those the person could restore, with the day each goes
	 * for good. A comment whose thing is itself in the bin is left out (it
	 * comes back with its thing).
	 *
	 * @return list<array{id:int, kind:string, thingId:int, thingTitle:string, authorName:string, excerpt:string, deletedAt:string, deletedByName:?string, removedOn:string}>
	 */
	public function binList(int $projectId): array
		{
		if ($this->engine->project($projectId) === null)
			{
			throw new NotFound();
			}

		if (!$this->guard instanceof ToolAccess && !($this->can('project.view', $projectId) && $this->can('comment.view', $projectId)))
			{
			throw new NotFound();
			}

		$days = $this->settings->int('projects.bin_days');
		$out  = [];

		foreach ($this->kinds->kinds() as $kind)
			{
			foreach ($this->comments->binnedIn($this->kinds->get($kind), [$projectId]) as $row)
				{
				try
					{
					$t = $this->kinds->resolve($kind, $row['thingId']);
					}
				catch (NotFound)
					{
					continue;
					}

				if (!$this->mayChange($row, $t))
					{
					continue;
					}

				$out[] = [
					'id'            => $row['id'],
					'kind'          => $kind,
					'thingId'       => $t->id,
					'thingTitle'    => $t->title,
					'authorName'    => (string) $this->personName($row['authorId']),
					'excerpt'       => Markdown::toPlain($row['body'], 80),
					'deletedAt'     => (string) $row['deletedAt'],
					'deletedByName' => $this->personName($row['deletedBy']),
					'removedOn'     => (new \DateTimeImmutable((string) $row['deletedAt']))->modify("+{$days} days")->format('Y-m-d'),
					];
				}
			}

		return $out;
		}

	// ============================================================ changes

	/**
	 * A new comment at the end of the thread. Returns its id.
	 */
	public function add(string $kind, int $thingId, string $body): int
		{
		$t = $this->seenThing($kind, $thingId);
		$this->mustBeOpen($t);
		$this->requirePerm('comment.own', $t->projectId);

		$me = $this->subjectId() ?? throw new \LogicException('A comment needs a person to be its author.'); // word: for developers
		[$text, $ids] = $this->prepare($body, $t, []);

		return $this->change(function () use ($t, $text, $ids, $me): int
			{
			$cid = $this->write($t, $text, $ids, $me);

			// mention_ids (C6): who to tell, by number, as saved; the names
			// stay for display.
			$this->log()->record('comment.added', 'comment', $cid, $t->projectId, [
				'on'          => $t->kind,
				'thing'       => $t->id,
				'title'       => $t->title,
				'length'      => mb_strlen($text, 'UTF-8'),
				'mentions'    => $this->namesOf($ids),
				'mention_ids' => array_values(array_unique(array_map('intval', $ids))),
				], $t->title);

			return $cid;
			});
		}

	/**
	 * A thing's opening post (discussions), written by DiscussionService in
	 * the transaction that makes the thing. Refused unless the thing has an
	 * opening post and none yet, and the person holds the permission that
	 * starts one. Not logged here: the thing's own start is the one log row.
	 */
	public function addOpening(string $kind, int $thingId, string $body): int
		{
		$def = $this->kinds->get($kind);

		if ($def['opening'] === null)
			{
			throw new \LogicException("Comment kind \"{$kind}\" has no opening post."); // word: for developers
			}

		$t = $this->seenThing($kind, $thingId);

		if ($t->openingCommentId !== null)
			{
			throw new CommentRefused('This already has its opening post.');
			}

		if ($t->lockedReason !== null)
			{
			throw new CommentRefused($t->lockedReason);
			}

		$this->requirePerm($def['opening'][1], $t->projectId);

		$me = $this->subjectId() ?? throw new \LogicException('A post needs a person to be its author.');
		[$text, $ids] = $this->prepare($body, $t, []);

		return $this->change(function () use ($t, $def, $text, $ids, $me): int
			{
			$cid = $this->write($t, $text, $ids, $me);

			if (!$this->comments->setOpening($def['table'], $def['opening'][0], $t->id, $cid))
				{
				throw new CommentRefused('This already has its opening post.');
				}

			return $cid;
			});
		}

	/**
	 * Changes a comment's text. The text it replaces is kept (P-1 B). False
	 * when nothing changed.
	 */
	public function update(int $commentId, string $body): bool
		{
		[$row, $t] = $this->loadComment($commentId);

		if ($row['deletedAt'] !== null)
			{
			throw new CommentRefused('This ' . bfm_label('comment', false, true) . ' was deleted. Restore it first.');
			}

		$this->mustBeWorkable($t);
		$this->requireChange($row, $t);

		$before = $this->mentions->forComment($commentId);
		[$text, $ids] = $this->prepare($body, $t, $before);

		if ($text === $row['body'])
			{
			return false;
			}

		return $this->change(function () use ($row, $t, $text, $ids, $before): bool
			{
			$vid = $this->versions->add($row['id'], $row['body'], $row['editedAt'] ?? $row['createdAt'], $this->actorId());
			$this->comments->updateBody($row['id'], $text, $this->actorId());
			$this->mentions->set($row['id'], $ids);

			$details = [
				'on'          => $t->kind,
				'thing'       => $t->id,
				'title'       => $t->title,
				'from_length' => mb_strlen($row['body'], 'UTF-8'),
				'to_length'   => mb_strlen($text, 'UTF-8'),
				'version'     => $vid,
				];

			if ($row['authorId'] !== $this->subjectId())
				{
				$details['author'] = $this->personName($row['authorId']);
				}

			if ($row['id'] === $t->openingCommentId)
				{
				$details['opening'] = true;
				}

			// C6: only people mentioned now who were not before are told.
			$added = array_values(array_diff(array_unique(array_map('intval', $ids)), array_map('intval', $before)));

			if ($added !== [])
				{
				$details['mentions_added_ids'] = $added;
				}

			$this->log()->record('comment.changed', 'comment', $row['id'], $t->projectId, $details, $t->title);

			return true;
			});
		}

	/**
	 * Into the bin (Q8 B): the thread keeps a mark where it was. A
	 * discussion's opening post goes only with its discussion.
	 */
	public function delete(int $commentId): void
		{
		[$row, $t] = $this->loadComment($commentId);

		if ($row['deletedAt'] !== null)
			{
			throw new CommentRefused('This ' . bfm_label('comment', false, true) . ' is already deleted.');
			}

		if ($row['id'] === $t->openingCommentId)
			{
			throw new CommentRefused('This is the ' . bfm_label('discussion', false, true) . '\'s opening post. Delete the ' . bfm_label('discussion', false, true) . ' instead.');
			}

		$this->mustBeWorkable($t);
		$this->requireChange($row, $t);

		$this->change(function () use ($row, $t): void
			{
			$this->comments->bin($row['id'], $this->actorId());
			$this->log()->record('comment.deleted', 'comment', $row['id'], $t->projectId, $this->about($row, $t), $t->title);
			});
		}

	/** Out of the bin, back in its place. Whoever could delete it. */
	public function restore(int $commentId): void
		{
		[$row, $t] = $this->loadComment($commentId);

		if ($row['deletedAt'] === null)
			{
			throw new CommentRefused('This ' . bfm_label('comment', false, true) . ' is not deleted.');
			}

		$this->mustBeWorkable($t);
		$this->requireChange($row, $t);

		$this->change(function () use ($row, $t): void
			{
			$this->comments->restore($row['id']);
			$this->log()->record('comment.restored', 'comment', $row['id'], $t->projectId, $this->about($row, $t), $t->title);
			});
		}

	/** "Close comments" (Q9 B). Existing comments stay. */
	public function close(string $kind, int $thingId): void
		{
		$this->setClosed($kind, $thingId, true);
		}

	public function reopen(string $kind, int $thingId): void
		{
		$this->setClosed($kind, $thingId, false);
		}

	/**
	 * Removes one earlier version at once (P-4 A): for a mistake such as a
	 * phone number posted and edited out. comment.any; logged with who and
	 * when (never the text); no bin.
	 */
	public function removeVersion(int $versionId): void
		{
		$v = $this->versions->find($versionId) ?? throw new NotFound();
		[$row, $t] = $this->loadComment($v['commentId']);

		$this->mustBeWorkable($t);

		if (!$this->guard instanceof ToolAccess)
			{
			$this->requirePerm('comment.any', $t->projectId);
			}

		$this->change(function () use ($v, $row, $t): void
			{
			$this->versions->remove($v['id']);
			$this->log()->record('comment.version_removed', 'comment', $row['id'], $t->projectId, [
				'on'         => $t->kind,
				'thing'      => $t->id,
				'version'    => $v['id'],
				'written_at' => $v['writtenAt'],
				'length'     => mb_strlen($v['body'], 'UTF-8'),
				]);
			});
		}

	/**
	 * Records that the person opened the thing (Q13 B): at most once a
	 * minute, never while acting for someone, never for a tool. Looking is
	 * not a change: not logged. True when a mark was written (or refreshed).
	 */
	public function markSeen(string $kind, int $thingId): bool
		{
		$t = $this->seenThing($kind, $thingId);

		if (!$this->guard instanceof Permissions || $this->guard->actingFor() !== null)
			{
			return false;
			}

		$me = $this->guard->actorId();

		if ($me === null)
			{
			return false;
			}

		$def = $this->kinds->get($kind);
		$this->seen->touch($def['seen'], $def['column'], $me, $t->id);

		return true;
		}

	/**
	 * For a thing's own service after it moved the thing to another project
	 * (DiscussionService::move), in that transaction: its comments follow
	 * (section 4). Sets them to the project the thing is in now, read from
	 * the thing itself, so calling it can only make the two agree.
	 *
	 * @return int comments changed
	 */
	public function followThing(string $kind, int $thingId): int
		{
		$this->engine->forget();
		$t   = $this->seenThing($kind, $thingId);
		$def = $this->kinds->get($kind);

		return $this->comments->setProjectFor($def['link'], $def['column'], [$t->id], $t->projectId);
		}

	// ============================================================ helpers

	/**
	 * @param array<string,mixed> $row
	 * @param array<int, array{name:string, shown:bool, me:bool}> $names mentionLookup()
	 * @return array<string,mixed>
	 */
	private function present(array $row, CommentThing $t, ?string $since, int $versions, array $names): array
		{
		$deleted = $row['deletedAt'] !== null;
		$may     = $this->mayChange($row, $t);
		$me      = $this->subjectId();

		return [
			'id'            => $row['id'],
			'authorId'      => $row['authorId'],
			'authorName'    => (string) $this->personName($row['authorId']),
			'authorGone'    => !$this->engine->allows($row['authorId'], 'comment.view', $t->projectId),
			'writtenById'   => $row['writtenBy'],
			'writtenByName' => $this->personName($row['writtenBy']),
			'body'          => $deleted ? null : $row['body'],
			'html'          => $deleted ? null : Markdown::toHtml($row['body'], $names),
			'createdAt'     => $row['createdAt'],
			'editedAt'      => $row['editedAt'],
			'editedById'    => $row['editedBy'],
			'editedByName'  => $this->personName($row['editedBy']),
			'versions'      => $deleted ? 0 : $versions,
			'deleted'       => $deleted,
			'deletedAt'     => $row['deletedAt'],
			'deletedByName' => $this->personName($row['deletedBy']),
			'opening'       => $row['id'] === $t->openingCommentId,
			'isNew'         => !$deleted && $since !== null && $me !== null && $row['authorId'] !== $me && $row['createdAt'] > $since,
			'can'           => [
				'change'  => !$deleted && $may,
				'delete'  => !$deleted && $may && $row['id'] !== $t->openingCommentId,
				'restore' => $deleted && $may,
				],
			];
		}

	/**
	 * The comment row (with its text) and its thing's handle; 404 unless the
	 * person may read the thing's comments.
	 *
	 * @return array{0:array<string,mixed>, 1:CommentThing}
	 */
	private function loadComment(int $commentId): array
		{
		$row = $this->comments->find($commentId) ?? throw new NotFound();

		if (!$this->kinds->has($row['kind']))
			{
			throw new NotFound();
			}

		$def     = $this->kinds->get($row['kind']);
		$thingId = $this->comments->thingId($def['link'], $def['column'], $commentId) ?? throw new NotFound();
		$t       = $this->seenThing($row['kind'], $thingId);

		// M2 Part 3 step 3f (P3-Q1 A): a comment on a module row is reached at its
		// own addresses (the redirect, versions, change, delete, restore, its
		// files) only while the row's page, drawn now for the person, places
		// {part comments}. The thread itself is drawn only by that page.
		if ($t->filesMayBeSent !== null && ($t->filesMayBeSent)() !== true)
			{
			throw new NotFound();
			}

		return [$row, $t];
		}

	/** The thing's handle, 404 unless the person may read its comments. */
	private function seenThing(string $kind, int $thingId): CommentThing
		{
		$t = $this->kinds->resolve($kind, $thingId);

		if (!$this->mayRead($t))
			{
			throw new NotFound();
			}

		return $t;
		}

	private function mayRead(CommentThing $t): bool
		{
		return $this->guard instanceof ToolAccess
			|| ($this->guard->can('project.view', $t->projectId) && $this->guard->can('comment.view', $t->projectId));
		}

	/**
	 * Change, delete or restore this comment: comment.any, or your own with
	 * comment.own (an opening post: with the kind's opening permission).
	 * Never while the project is archived.
	 *
	 * @param array<string,mixed> $row
	 */
	private function mayChange(array $row, CommentThing $t): bool
		{
		if ($t->lockedReason !== null)
			{
			return false;
			}

		if ($this->guard instanceof ToolAccess || $this->can('comment.any', $t->projectId))
			{
			return true;
			}

		$me = $this->subjectId();

		if ($me === null || $row['authorId'] !== $me)
			{
			return false;
			}

		$own = 'comment.own';

		if ($row['id'] === $t->openingCommentId)
			{
			$own = $this->kinds->get($t->kind)['opening'][1] ?? 'comment.own';
			}

		return $this->can($own, $t->projectId);
		}

	/** @param array<string,mixed> $row */
	private function requireChange(array $row, CommentThing $t): void
		{
		if (!$this->mayChange($row, $t))
			{
			throw new Forbidden('You do not have permission to do that here.');
			}
		}

	private function mustBeWorkable(CommentThing $t): void
		{
		if ($t->lockedReason !== null)
			{
			throw new CommentRefused($t->lockedReason);
			}
		}

	private function mustBeOpen(CommentThing $t): void
		{
		$this->mustBeWorkable($t);

		if ($t->closedAt !== null)
			{
			throw new CommentRefused(bfm_label('comment', true) . ' are closed here.');
			}
		}

	private function setClosed(string $kind, int $thingId, bool $closed): void
		{
		$t = $this->seenThing($kind, $thingId);
		$this->mustBeWorkable($t);

		if (!$t->mayClose)
			{
			throw new Forbidden('You do not have permission to do that here.');
			}

		if (($t->closedAt !== null) === $closed)
			{
			throw new CommentRefused(bfm_label('comment', true) . ($closed ? ' are already closed.' : ' are not closed.'));
			}

		$def = $this->kinds->get($kind);

		$this->change(function () use ($t, $def, $closed): void
			{
			$this->comments->setClosed($def['table'], $t->id, $closed, $this->actorId());
			$this->log()->record($closed ? 'comments.closed' : 'comments.reopened', $t->kind, $t->id, $t->projectId, ['title' => $t->title]);
			});
		}

	/**
	 * The comment row, its link row, its mentions, and the thing's touch,
	 * in the caller's transaction.
	 *
	 * @param list<int> $ids mentioned people
	 */
	private function write(CommentThing $t, string $text, array $ids, int $me): int
		{
		$def   = $this->kinds->get($t->kind);
		$actor = $this->actorId();
		$cid   = $this->comments->insert($t->kind, $t->projectId, $text, $me, $actor !== null && $actor !== $me ? $actor : null);

		$this->comments->link($def['link'], $def['column'], $cid, $t->kind, $t->id);
		$this->mentions->set($cid, $ids);

		if ($def['touch'] !== null)
			{
			($def['touch'])($t->id);
			}

		return $cid;
		}

	/**
	 * Checks the text and works out its mentions (section 8).
	 *
	 * @param list<int> $already mentions the comment had before (kept even if that person has since lost sight of it)
	 * @return array{0:string, 1:list<int>} the text to store, the people it mentions
	 */
	private function prepare(string $body, CommentThing $t, array $already): array
		{
		if (!mb_check_encoding($body, 'UTF-8'))
			{
			throw new CommentRefused('The text could not be read.', ['body' => 'The text has characters that could not be read.']);
			}

		$text    = str_replace(["\r\n", "\r"], "\n", $body);
		$people  = $this->people();
		$byLogin = [];

		foreach ($people as $p)
			{
			$byLogin[$p['login']] = $p['id'];
			}

		// @login@name -> @[Name](u:42), when it names someone on this site.
		$text = (string) preg_replace_callback(self::LOGIN_MENTION, function (array $m) use ($byLogin, $people): string
			{
			$id = $byLogin[LoginName::normalize($m[1])] ?? null;

			return $id === null ? $m[0] : '@[' . self::cleanName($people[$id]['name']) . '](u:' . $id . ')';
			}, $text);

		$ids     = [];
		$unknown = false;

		$text = (string) preg_replace_callback(self::STORED_MENTION, function (array $m) use ($people, &$ids, &$unknown): string
			{
			$id = (int) $m[2];

			if (!isset($people[$id]))
				{
				$unknown = true;
				return $m[0];
				}

			$ids[] = $id;

			return '@[' . self::cleanName($people[$id]['name']) . '](u:' . $id . ')';
			}, $text);

		if ($unknown)
			{
			throw new CommentRefused('A mention points at someone who is not on this site.', ['body' => 'A mention points at someone who is not on this site.']);
			}

		if (trim($text) === '')
			{
			throw new CommentRefused('Write something first.', ['body' => 'Write something first.']);
			}

		$length = mb_strlen($text, 'UTF-8');

		if ($length > Markdown::MAX_LENGTH)
			{
			$msg = 'At most ' . number_format(Markdown::MAX_LENGTH) . ' characters (this is ' . number_format($length) . ').';
			throw new CommentRefused($msg, ['body' => $msg]);
			}

		$ids  = array_values(array_unique($ids));
		$noun = $this->kinds->get($t->kind)['noun'];

		foreach ($ids as $id)
			{
			if (in_array($id, $already, true))
				{
				continue;
				}

			if (!$people[$id]['active'] || !$this->personMayRead($id, $t))
				{
				$msg = $people[$id]['name'] . " can't see this {$noun}, so they can't be mentioned.";
				throw new CommentRefused($msg, ['body' => $msg]);
				}
			}

		return [$text, $ids];
		}

	/** May another person read this thing's comments (for mentions). */
	private function personMayRead(int $userId, CommentThing $t): bool
		{
		return $this->personMayReadIn($userId, $t->kind, $t->projectId);
		}

	private function personMayReadIn(int $userId, string $kind, int $projectId): bool
		{
		foreach ($this->kinds->get($kind)['view'] as $perm)
			{
			if (!$this->engine->allows($userId, $perm, $projectId))
				{
				return false;
				}
			}

		return true;
		}

	/**
	 * Active people who can read this kind's comments in the project, the
	 * person writing left out, sorted by name.
	 *
	 * @return list<array{id:int, name:string}>
	 */
	private function readers(string $kind, int $projectId): array
		{
		$me  = $this->subjectId();
		$out = [];

		foreach ($this->people() as $p)
			{
			if ($p['id'] === $me || !$p['active'] || !$this->personMayReadIn($p['id'], $kind, $projectId))
				{
				continue;
				}

			$out[] = ['id' => $p['id'], 'name' => self::cleanName($p['name'])];
			}

		usort($out, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']) ?: $a['id'] <=> $b['id']);

		return $out;
		}

	/**
	 * How the mentions in these texts are shown (Markdown::toHtml()): each
	 * person mentioned, by number, with their current name; shown (a
	 * highlighted mention) only while they are active and can read this
	 * thing's comments; me for the person reading. A number that is nobody
	 * on this site is left out (the stored name shows, as text).
	 *
	 * @param list<?string> $bodies
	 * @return array<int, array{name:string, shown:bool, me:bool}>
	 */
	private function mentionLookup(CommentThing $t, array $bodies): array
		{
		$ids = [];

		foreach ($bodies as $body)
			{
			if ($body === null || !str_contains($body, '](u:'))
				{
				continue;
				}

			if (preg_match_all(self::STORED_MENTION, $body, $all) > 0)
				{
				foreach ($all[2] as $n)
					{
					if (strlen($n) <= 18)
						{
						$ids[(int) $n] = true;
						}
					}
				}
			}

		$people = $this->people();
		$me     = $this->subjectId();
		$out    = [];

		foreach (array_keys($ids) as $id)
			{
			if (!isset($people[$id]))
				{
				continue;
				}

			$shown    = $people[$id]['active'] && $this->personMayRead($id, $t);
			$out[$id] = [
				'name'  => self::cleanName($people[$id]['name']),
				'shown' => $shown,
				'me'    => $id === $me,
				'href'  => $shown && $this->personHref !== null ? ($this->personHref)($id) : null,
				];
			}

		return $out;
		}

	/**
	 * Comments after this are "new" for the person: when they last opened
	 * the thing, else when they joined its project. Null for a tool.
	 */
	private function newSince(CommentThing $t): ?string
		{
		$me = $this->subjectId();

		if ($me === null)
			{
			return null;
			}

		$def = $this->kinds->get($t->kind);

		return $this->seen->seenAt($def['seen'], $def['column'], $me, $t->id) ?? $this->baseline($me, $t->projectId);
		}

	/**
	 * For a thing never opened (section 8): when the person's membership
	 * that decides this project was made (the project's own row, or the one
	 * above it they inherit from), so joining an old project does not light
	 * up every item. With no row (an open project looked at without
	 * joining), when they were added to the site.
	 */
	private function baseline(int $userId, int $projectId): string
		{
		if (isset($this->baselines[$projectId]))
			{
			return $this->baselines[$projectId];
			}

		$m  = $this->engine->membership($userId, $projectId);
		$at = null;

		if ($m !== null && $m['row']['state'] === 'member')
			{
			$at = $this->members->addedAt($m['fromProjectId'], $userId);
			}

		return $this->baselines[$projectId] = $at ?? $this->access->createdAt($userId) ?? '1970-01-01 00:00:00';
		}

	/**
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private function about(array $row, CommentThing $t): array
		{
		return [
			'on'     => $t->kind,
			'thing'  => $t->id,
			'title'  => $t->title,
			'author' => $this->personName($row['authorId']),
			];
		}

	/** @return array<int, array{id:int, login:string, name:string, active:bool, owner:bool, limitId:?int}> */
	private function people(): array
		{
		if ($this->people === null)
			{
			$this->people = [];

			foreach ($this->access->everyone() as $p)
				{
				$this->people[$p['id']] = $p;
				}
			}

		return $this->people;
		}

	private function personName(?int $userId): ?string
		{
		if ($userId === null)
			{
			return null;
			}

		return $this->people()[$userId]['name'] ?? ('#' . $userId);
		}

	/**
	 * @param list<int> $ids
	 * @return list<string>
	 */
	private function namesOf(array $ids): array
		{
		return array_map(fn (int $id): string => (string) $this->personName($id), $ids);
		}

	/** A name as it goes inside @[...]: no brackets, no line breaks. */
	private static function cleanName(string $name): string
		{
		return trim(str_replace(['[', ']', "\r", "\n"], ['(', ')', ' ', ' '], $name));
		}

	private function requirePerm(string $permission, int $projectId): void
		{
		if (!$this->can($permission, $projectId))
			{
			throw new Forbidden('You do not have permission to do that here.');
			}
		}

	private function can(string $permission, int $projectId): bool
		{
		return $this->guard instanceof ToolAccess || $this->guard->can($permission, $projectId);
		}

	/** The person whose work this is: the acted-for person, or the one logged in. Null for a tool. */
	private function subjectId(): ?int
		{
		return $this->guard instanceof Permissions ? $this->guard->projectSubjectId() : null;
		}

	/** The person typing (never whom they act for). Null for a tool. */
	private function actorId(): ?int
		{
		return $this->guard instanceof Permissions ? $this->guard->actorId() : null;
		}

	private function log(): ActivityLog
		{
		return $this->guard instanceof ToolAccess ? $this->log->withLabel($this->guard->label) : $this->log;
		}

	/**
	 * @template T
	 * @param callable(): T $work
	 * @return T
	 */
	private function change(callable $work): mixed
		{
		$result = $this->transaction->run($work);
		$this->engine->forget();

		return $result;
		}
	}
