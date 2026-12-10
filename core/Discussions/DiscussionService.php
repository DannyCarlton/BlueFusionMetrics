<?php
declare(strict_types=1);

namespace Bfm\Core\Discussions;

use Bfm\Core\Comments\CommentPurger;
use Bfm\Core\Comments\CommentRefused;
use Bfm\Core\Comments\CommentService;
use Bfm\Core\Comments\CommentStore;
use Bfm\Core\Comments\CommentThing;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\ToolAccess;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Projects\ProjectTree;
use Bfm\Core\Settings\Settings;
use Bfm\Core\Tags\TagService;
use Bfm\Core\Tags\TagThing;

/**
 * Discussions (Q1 C): titled threads in a project's Discussions section
 * (C3-BUILDPLAN.md sections 3-5). What pages get as Deps::discussions();
 * the discussion-bin tool builds its own with ToolAccess.
 *
 * A discussion is a title plus an opening post, and the opening post is a
 * comment (kind 'discussion'), so its author, "Pat, for Anna", edit marks,
 * mentions and versions come from CommentService's rules. Replies are
 * ordinary comments on it.
 *
 * Who sees: project.view and comment.view (a discussion is comments).
 * Anything else answers 404, as items do.
 *
 * Who changes (section 3, section 4):
 *   - start: discussion.start (Q2 B; not the Restricted Limit, P-2 B).
 *   - change, close, delete your own: discussion.start. "Own" stops at
 *     other people's words: deleting your own is refused once someone
 *     else has replied.
 *   - any: comment.any, also moving between projects (in both).
 *   - never in an archived project (rule 9); the bin answers 404.
 *
 * Each change is one transaction with one log row, "X, for Y" when acting
 * for someone. Exception: changing the title and the post together writes
 * two (discussion.changed and comment.changed), as the post is a comment
 * and its change carries the version kept.
 */
final class DiscussionService
	{
	public const TITLE_MAX = 250;

	/** @var array<int,string>|null user id => display name, per request */
	private ?array $people = null;

	public function __construct(
		private readonly Permissions|ToolAccess $guard,
		private readonly DiscussionStore $discussions,
		private readonly CommentService $comments,
		private readonly CommentStore $commentStore,
		private readonly UserAccessStore $access,
		private readonly PermissionEngine $engine,
		private readonly CommentPurger $purger,
		private readonly Settings $settings,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
		// C5 (section 5): tags move with the discussion. Without it, a
		// discussion with tags cannot change project (the database refuses).
		private readonly ?TagService $tags = null,
	)
		{
		}

	// ============================================================== reads

	/**
	 * What the person may do in a project's Discussions section (a
	 * courtesy; every change checks again). Never throws.
	 *
	 * @return array{view:bool, start:bool, workable:bool}
	 */
	public function abilities(int $projectId): array
		{
		$tree     = $this->engine->projects();
		$exists   = isset($tree[$projectId]);
		$view     = $exists && $this->maySee($projectId);
		$workable = $exists
			&& ProjectTree::firstWith($tree, $projectId, 'archivedAt') === null
			&& ProjectTree::firstWith($tree, $projectId, 'deletedAt') === null;

		return [
			'view'     => $view,
			'start'    => $view && $workable && $this->can('discussion.start', $projectId),
			'workable' => $workable,
			];
		}

	/**
	 * The project's discussions, latest activity first (section 9), with
	 * "N comments, M new" (the opening post is not counted).
	 *
	 * @return list<array{id:int, title:string, authorId:?int, authorName:?string, lastActivityAt:string, createdAt:string, closed:bool, comments:int, new:int}>
	 */
	public function list(int $projectId): array
		{
		$this->requireSee($projectId);

		$rows   = $this->discussions->forProject($projectId);
		$counts = $this->comments->counts('discussion', array_column($rows, 'id'));
		$out    = [];

		foreach ($rows as $d)
			{
			$out[] = [
				'id'             => $d['id'],
				'title'          => $d['title'],
				'authorId'       => $d['authorId'],
				'authorName'     => $this->personName($d['authorId']),
				'lastActivityAt' => $d['lastActivityAt'],
				'createdAt'      => $d['createdAt'],
				'closed'         => $d['closedAt'] !== null,
				'comments'       => $counts[$d['id']]['total'] ?? 0,
				'new'            => $counts[$d['id']]['new'] ?? 0,
				];
			}

		return $out;
		}

	/**
	 * Everything the discussion page shows above the thread: the title, the
	 * opening post, and what the person may do. 404 for one they may not
	 * see, or one in the bin.
	 *
	 * @return array<string,mixed>
	 */
	public function show(int $discussionId): array
		{
		$d = $this->loadSeen($discussionId);

		if ($d['openingCommentId'] === null)
			{
			throw new NotFound();
			}

		$may = $this->mayChange($d);

		return $d + [
			'authorName' => $this->personName($d['authorId']),
			'post'       => $this->comments->show($d['openingCommentId']),
			'closed'     => $d['closedAt'] !== null,
			'can'        => [
				'change' => $may && $this->workable($d['projectId']),
				'delete' => $may && $this->workable($d['projectId']),
				'close'  => $may && $this->workable($d['projectId']),
				'move'   => $this->workable($d['projectId']) && ($this->guard instanceof ToolAccess || $this->can('comment.any', $d['projectId'])),
				],
			];
		}

	/**
	 * The discussion as a commentable thing (section 5), for CommentKinds
	 * ('discussion'). 404 for one the person may not see or one in the bin.
	 */
	public function commentThing(int $discussionId): CommentThing
		{
		$d = $this->loadSeen($discussionId);

		return new CommentThing(
			kind:             'discussion', // word: a key
			id:               $d['id'],
			projectId:        $d['projectId'],
			title:            $d['title'],
			closedAt:         $d['closedAt'],
			mayClose:         $this->mayChange($d),
			lockedReason:     $this->lockedReason($d['projectId']),
			openingCommentId: $d['openingCommentId'],
			);
		}

	/**
	 * The discussion as a thing that carries tags (C5 section 4), for
	 * TagKinds ('discussion'). 404 for one the person may not see or one in
	 * the bin. Who may tag is TagService's (tag.manage, Q3 A).
	 */
	public function tagThing(int $discussionId): TagThing
		{
		$d = $this->loadSeen($discussionId);

		return new TagThing(
			kind:         'discussion', // word: a key
			id:           $d['id'],
			projectId:    $d['projectId'],
			title:        $d['title'],
			lockedReason: $this->lockedReason($d['projectId']),
			);
		}

	/**
	 * The project's binned discussions the person could restore, with the
	 * day each goes for good (section 6).
	 *
	 * @return list<array{id:int, title:string, deletedAt:string, deletedByName:?string, removedOn:string}>
	 */
	public function binList(int $projectId): array
		{
		$this->requireSee($projectId);

		$days = $this->settings->int('projects.bin_days');
		$out  = [];

		foreach ($this->discussions->binned($projectId) as $d)
			{
			if ($this->deleteRefusal($d) !== null)
				{
				continue;
				}

			$out[] = [
				'id'            => $d['id'],
				'title'         => $d['title'],
				'deletedAt'     => (string) $d['deletedAt'],
				'deletedByName' => $this->personName($d['deletedBy']),
				'removedOn'     => (new \DateTimeImmutable((string) $d['deletedAt']))->modify("+{$days} days")->format('Y-m-d'),
				];
			}

		return $out;
		}

	/**
	 * Where a discussion may move (section 4): projects the person may see
	 * its comments in, with comment.any, not archived or binned, other than
	 * its own.
	 *
	 * @return list<array{projectId:int, name:string}>
	 */
	public function moveTargets(int $discussionId): array
		{
		$d    = $this->loadSeen($discussionId);
		$tree = $this->engine->projects();
		$seen = $this->visibleProjectIds();
		$set  = array_flip($seen);
		$out  = [];

		if (!$this->guard instanceof ToolAccess && !$this->can('comment.any', $d['projectId']))
			{
			return [];
			}

		foreach ($seen as $pid)
			{
			if ($pid === $d['projectId'] || !$this->workable($pid) || !$this->maySee($pid))
				{
				continue;
				}

			if ($this->guard instanceof ToolAccess || $this->can('comment.any', $pid))
				{
				$out[] = ['projectId' => $pid, 'name' => self::pathAmong($tree, $pid, $set)];
				}
			}

		return $out;
		}

	// ============================================================ changes

	/**
	 * Starts a discussion: the title, and the opening post as a comment.
	 * Returns its id.
	 */
	public function start(int $projectId, string $title, string $body): int
		{
		$this->requireSee($projectId);
		$this->mustBeWorkable($projectId);
		$this->requirePerm('discussion.start', $projectId);

		$title = $this->checkTitle($title);

		return $this->change(function () use ($projectId, $title, $body): int
			{
			$id  = $this->discussions->create($projectId, $title);
			$cid = $this->comments->addOpening('discussion', $id, $body);
			$row = $this->commentStore->find($cid);

			$this->log()->record('discussion.started', 'discussion', $id, $projectId, [
				'title'  => $title,
				'length' => mb_strlen((string) ($row['body'] ?? ''), 'UTF-8'),
				'post'   => $cid,
				], $title);

			return $id;
			});
		}

	/**
	 * Changes the title, the opening post, or both (null leaves one as it
	 * is). The post's earlier text is kept (P-1 B). False when nothing
	 * changed.
	 */
	public function update(int $discussionId, ?string $title, ?string $body): bool
		{
		$d = $this->loadSeen($discussionId);
		$this->mustBeWorkable($d['projectId']);
		$this->requireChange($d);

		$newTitle = $title === null ? null : $this->checkTitle($title);
		$changed  = false;

		if ($body !== null && $d['openingCommentId'] !== null)
			{
			$changed = $this->comments->update($d['openingCommentId'], $body);
			}

		if ($newTitle !== null && $newTitle !== $d['title'])
			{
			$this->change(function () use ($d, $newTitle): void
				{
				$this->discussions->setTitle($d['id'], $newTitle);
				$this->log()->record('discussion.changed', 'discussion', $d['id'], $d['projectId'], ['from' => $d['title'], 'to' => $newTitle], $newTitle);
				});

			$changed = true;
			}

		return $changed;
		}

	/**
	 * Into the bin, with every comment in it (they come back with it).
	 * Your own, with discussion.start, only while nobody else has replied.
	 */
	public function delete(int $discussionId): void
		{
		$d = $this->loadSeen($discussionId);
		$this->mustBeWorkable($d['projectId']);

		$why = $this->deleteRefusal($d);

		if ($why !== null)
			{
			throw $why === '' ? new Forbidden('You do not have permission to do that here.') : new CommentRefused($why);
			}

		$this->change(function () use ($d): void
			{
			$this->discussions->bin($d['id'], $this->actorId());
			$this->log()->record('discussion.deleted', 'discussion', $d['id'], $d['projectId'], ['title' => $d['title']], $d['title']);
			});
		}

	/** Out of the bin. Whoever could delete it. */
	public function restore(int $discussionId): void
		{
		$d = $this->discussions->find($discussionId) ?? throw new NotFound();
		$this->requireSee($d['projectId']);

		if ($d['deletedAt'] === null)
			{
			throw new CommentRefused('This ' . bfm_label('discussion', false, true) . ' is not in the bin.');
			}

		$this->mustBeWorkable($d['projectId']);

		$why = $this->deleteRefusal($d);

		if ($why !== null)
			{
			throw $why === '' ? new Forbidden('You do not have permission to do that here.') : new CommentRefused($why);
			}

		$this->change(function () use ($d): void
			{
			$this->discussions->restore($d['id']);
			$this->log()->record('discussion.restored', 'discussion', $d['id'], $d['projectId'], ['title' => $d['title']], $d['title']);
			});
		}

	/**
	 * Removes a binned discussion for good, now, with every comment in it
	 * (settings.manage; the title typed exactly, as items).
	 */
	public function purgeNow(int $discussionId, string $typedTitle): int
		{
		$d = $this->discussions->find($discussionId) ?? throw new NotFound();
		$this->requireSee($d['projectId']);

		if ($this->guard instanceof Permissions)
			{
			$this->guard->require('settings.manage');
			}

		if ($d['deletedAt'] === null)
			{
			throw new CommentRefused('Only ' . bfm_label('discussion', true, true) . ' in the bin can be deleted for good.');
			}

		if (trim($typedTitle) !== $d['title'])
			{
			throw new CommentRefused('Type the ' . bfm_label('discussion', false, true) . '\'s title exactly to confirm.', ['confirm_title' => 'The title does not match.']);
			}

		$accountId = $this->discussions->accountId();

		return $this->change(function () use ($d, $accountId): int
			{
			$removed = $this->purger->purgeDiscussions($accountId, [$d['id']]);
			$count   = (int) ($removed[0]['comments'] ?? 0);

			$this->log()->record('discussion.purged', 'discussion', $d['id'], $d['projectId'], [
				'title'    => $d['title'],
				'comments' => $count,
				'how'      => 'deleted for good',
				], $d['title']);

			return $count;
			});
		}

	/**
	 * Who gains and who loses sight of the discussion if it moves (section
	 * 4, as items): every active person's comment.view on both projects.
	 * Nothing is saved.
	 *
	 * @return array{gains:list<string>, losses:list<string>, from:string, to:string, comments:int, fingerprint:string}
	 */
	public function moveReview(int $discussionId, int $newProjectId): array
		{
		$d = $this->loadSeen($discussionId);

		if ($newProjectId === $d['projectId'])
			{
			throw new CommentRefused('It is already there.');
			}

		$this->mustBeWorkable($d['projectId']);
		$this->requireSee($newProjectId);
		$this->mustBeWorkable($newProjectId);

		if (!$this->guard instanceof ToolAccess && !($this->can('comment.any', $d['projectId']) && $this->can('comment.any', $newProjectId)))
			{
			throw new Forbidden('Moving this ' . bfm_label('discussion', false, true) . ' to another ' . bfm_label('project', false, true) . ' needs "Change any ' . bfm_label('comment', false, true, 0) . '" in both.');
			}

		$gains  = [];
		$losses = [];

		foreach ($this->access->everyone() as $person)
			{
			if (!$person['active'])
				{
				continue;
				}

			$was = $this->personSees($person['id'], $d['projectId']);
			$now = $this->personSees($person['id'], $newProjectId);

			if (!$was && $now)
				{
				$gains[] = $person['name'];
				}
			elseif ($was && !$now)
				{
				$losses[] = $person['name'];
				}
			}

		$tree = $this->engine->projects();
		$set  = array_flip($this->visibleProjectIds());

		// C5 (Q6 B): its tags, and those on files in its comments.
		$tags = $this->tags?->moveReview(['discussion' => [$d['id']]], $d['projectId'], $newProjectId);

		$review = [
			'gains'    => $gains,
			'losses'   => $losses,
			'from'     => self::pathAmong($tree, $d['projectId'], $set),
			'to'       => self::pathAmong($tree, $newProjectId, $set),
			'comments' => $this->comments->counts('discussion', [$d['id']])[$d['id']]['total'] ?? 0,
			'tags'     => $tags,
			];

		$review['fingerprint'] = hash('sha256', json_encode([$discussionId, $newProjectId, $gains, $losses, $tags], JSON_THROW_ON_ERROR));

		return $review;
		}

	/**
	 * Moves the discussion with its comments. Saving re-checks inside the
	 * transaction; if who gains or loses sight of it changed since the
	 * review, it is refused.
	 */
	public function move(int $discussionId, int $newProjectId, ?string $fingerprint): void
		{
		$this->change(function () use ($discussionId, $newProjectId, $fingerprint): void
			{
			$review = $this->moveReview($discussionId, $newProjectId);

			if ($fingerprint === null || !hash_equals($review['fingerprint'], $fingerprint))
				{
				throw new CommentRefused('Who can see this ' . bfm_label('discussion', false, true) . ' has changed since the review. Check the review again.');
				}

			$d = $this->discussions->find($discussionId) ?? throw new NotFound();

			$moved  = 0;
			$moveIt = function () use ($discussionId, $newProjectId, &$moved): void
				{
				$this->discussions->move($discussionId, $newProjectId);
				$moved = $this->comments->followThing('discussion', $discussionId);
				};

			// C5 (section 5): tags come off before the project changes and go
			// back on after, kept, made or dropped.
			$tags = $this->tags?->carry(['discussion' => [$discussionId]], $d['projectId'], $newProjectId, $moveIt, 'discussion', $discussionId);

			if ($this->tags === null)
				{
				$moveIt();
				}

			$this->log()->record('discussion.moved', 'discussion', $discussionId, $newProjectId, [
				'title'        => $d['title'],
				'from'         => $review['from'],
				'to'           => $review['to'],
				'from_project' => $d['projectId'],
				'comments'     => $moved,
				'gains'        => $review['gains'],
				'losses'       => $review['losses'],
				] + ($tags === null ? [] : ['tags' => $tags]), $d['title']);
			});
		}

	// ============================================================ helpers

	/**
	 * Null when the person may delete (or restore) this discussion; '' when
	 * they lack the permission (403); else the rule's words.
	 *
	 * @param array<string,mixed> $d
	 */
	private function deleteRefusal(array $d): ?string
		{
		if ($this->guard instanceof ToolAccess || $this->can('comment.any', $d['projectId']))
			{
			return null;
			}

		if (!$this->mayChange($d))
			{
			return '';
			}

		$others = $d['authorId'] === null ? 0
			: $this->commentStore->countByOthers('discussion_comments', 'discussion_id', $d['id'], $d['authorId']);

		if ($others > 0)
			{
			return $others . ' ' . bfm_label('comment', $others !== 1, true) . ' by others; ask someone who can change any ' . bfm_label('comment', false, true) . '.';
			}

		return null;
		}

	/**
	 * Change the title or post, close: comment.any, or your own with
	 * discussion.start.
	 *
	 * @param array<string,mixed> $d
	 */
	private function mayChange(array $d): bool
		{
		if ($this->guard instanceof ToolAccess || $this->can('comment.any', $d['projectId']))
			{
			return true;
			}

		$me = $this->subjectId();

		return $me !== null && $d['authorId'] === $me && $this->can('discussion.start', $d['projectId']);
		}

	/** @param array<string,mixed> $d */
	private function requireChange(array $d): void
		{
		if (!$this->mayChange($d))
			{
			throw new Forbidden('You do not have permission to do that here.');
			}
		}

	/**
	 * A discussion the person may see, not in the bin; 404 otherwise.
	 *
	 * @return array<string,mixed>
	 */
	private function loadSeen(int $discussionId): array
		{
		$d = $this->discussions->find($discussionId);

		if ($d === null || $d['deletedAt'] !== null)
			{
			throw new NotFound();
			}

		$this->requireSee($d['projectId']);

		return $d;
		}

	/** 404 unless the person may see the project and its comments. */
	private function requireSee(int $projectId): void
		{
		if ($this->engine->project($projectId) === null || !$this->maySee($projectId))
			{
			throw new NotFound();
			}
		}

	private function maySee(int $projectId): bool
		{
		return $this->guard instanceof ToolAccess
			|| ($this->guard->can('project.view', $projectId) && $this->guard->can('comment.view', $projectId));
		}

	/** Another person: may they read discussions in this project (for the move review). */
	private function personSees(int $userId, int $projectId): bool
		{
		return $this->engine->allows($userId, 'project.view', $projectId) && $this->engine->allows($userId, 'comment.view', $projectId);
		}

	private function workable(int $projectId): bool
		{
		$tree = $this->engine->projects();

		return isset($tree[$projectId])
			&& ProjectTree::firstWith($tree, $projectId, 'archivedAt') === null
			&& ProjectTree::firstWith($tree, $projectId, 'deletedAt') === null;
		}

	private function lockedReason(int $projectId): ?string
		{
		$tree = $this->engine->projects();
		$arch = ProjectTree::firstWith($tree, $projectId, 'archivedAt');

		if ($arch === null)
			{
			return null;
			}

		return $arch === $projectId
			? 'This ' . bfm_label('project', false, true) . ' is archived. Unarchive it to change its ' . bfm_label('discussion', true, true) . '.'
			: 'This ' . bfm_label('project', false, true) . " is archived with \"{$tree[$arch]['name']}\". Unarchive that to change its " . bfm_label('discussion', true, true) . '.';
		}

	/** Refuses when the project or one above it is archived (404 in the bin). */
	private function mustBeWorkable(int $projectId): void
		{
		$tree = $this->engine->projects();

		if (ProjectTree::firstWith($tree, $projectId, 'deletedAt') !== null)
			{
			throw new NotFound();
			}

		$why = $this->lockedReason($projectId);

		if ($why !== null)
			{
			throw new CommentRefused($why);
			}
		}

	private function checkTitle(string $title): string
		{
		if (!mb_check_encoding($title, 'UTF-8'))
			{
			throw new CommentRefused('The title could not be read.', ['title' => 'The title has characters that could not be read.']);
			}

		$t = trim(preg_replace('/\s+/u', ' ', $title) ?? '');

		if ($t === '')
			{
			throw new CommentRefused('Give it a title.', ['title' => 'Give it a title.']);
			}

		if (mb_strlen($t, 'UTF-8') > self::TITLE_MAX)
			{
			throw new CommentRefused('At most ' . self::TITLE_MAX . ' characters.', ['title' => 'At most ' . self::TITLE_MAX . ' characters.']);
			}

		return $t;
		}

	/**
	 * "Year › Math" for a project, naming only projects the person may see.
	 *
	 * @param array<int, array<string,mixed>> $tree
	 * @param array<int,int> $set
	 */
	private static function pathAmong(array $tree, int $projectId, array $set): string
		{
		$names = [];
		$at    = $projectId;
		$seen  = [];

		while ($at !== null && isset($tree[$at]) && isset($set[$at]) && !isset($seen[$at]))
			{
			$seen[$at] = true;
			array_unshift($names, (string) $tree[$at]['name']);
			$at = $tree[$at]['parentId'];
			}

		return $names === [] ? '#' . $projectId : implode(' › ', $names);
		}

	/** @return list<int> */
	private function visibleProjectIds(): array
		{
		if ($this->guard instanceof Permissions)
			{
			return $this->guard->visibleProjectIds();
			}

		return array_keys($this->engine->projects());
		}

	private function requirePerm(string $permission, int $projectId): void
		{
		if (!$this->can($permission, $projectId))
			{
			throw new Forbidden('You do not have permission to do that here.');
			}
		}

	private function personName(?int $userId): ?string
		{
		if ($userId === null)
			{
			return null;
			}

		$this->people ??= array_column($this->access->everyone(), 'name', 'id');

		return $this->people[$userId] ?? ('#' . $userId);
		}

	private function can(string $permission, int $projectId): bool
		{
		return $this->guard instanceof ToolAccess || $this->guard->can($permission, $projectId);
		}

	private function subjectId(): ?int
		{
		return $this->guard instanceof Permissions ? $this->guard->projectSubjectId() : null;
		}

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
