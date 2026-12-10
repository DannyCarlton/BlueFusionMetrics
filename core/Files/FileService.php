<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

use Bfm\Core\Comments\CommentKinds;
use Bfm\Core\Comments\CommentRefused;
use Bfm\Core\Comments\CommentService;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Http\Conflict;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\ToolAccess;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Permissions\UserLinkStore;
use Bfm\Core\Projects\ProjectTree;
use Bfm\Core\Settings\Settings;
use Bfm\Core\Tags\TagService;
use Bfm\Core\Tags\TagThing;

/**
 * Files on items, on comments, and free-standing on a project's Files
 * page (C4-BUILDPLAN.md section 5). What pages get as Deps::files().
 *
 * Every call names a kind and an id ('item', 42). For a linked kind the
 * thing's own service makes the handle (FileKinds::resolve()), having
 * answered 404 for something the person may not see or that is in the
 * bin; for 'project' (free-standing files) this class makes it. It never
 * takes a handle from a caller.
 *
 * Who sees: project.view and file.view in the thing's project, and the
 * thing itself (item.view for an item's files; a comment's files with the
 * comment, Q12 A). A file whose item, comment or folder is in the bin is
 * hidden with it: 404. Rule 9 leaves files readable in archived projects.
 *
 * Who adds (section 5):
 *   - to an item: file.own and the item seen (stated: Anna hands in work
 *     on an item she did not make);
 *   - with a comment: comment.own and file.own (Q12 A), the thing open
 *     for comments;
 *   - free-standing, into a folder: file.own (P-4 A);
 *   - never in an archived project (rule 9).
 *
 * Seeing files is part of every "may add": someone who could upload but
 * never see what they uploaded is refused (404 when they cannot see files
 * there at all, as for comments).
 *
 * Authors (as comments, Q11 B): author_id is the person whose work it is
 * (the acted-for person); written_by_id is set only when someone else
 * uploaded it. "Pat, for Anna" uploads are Anna's.
 *
 * Saving is FileSaver's (files moved onto disk, then one transaction);
 * this class decides who may add what where, and hands it the link row
 * and the log row to write in that transaction.
 *
 * Sending (step 9, section 7): download() and thumb() decide what the
 * person may have and return a FileSend; Files\FileResponse sends it.
 * Originals (Q8 C, F5 B, F6b, P-1): the untouched picture of a redrawn
 * one, and a stored file that is itself an original (HEIC, a picture too
 * large to redraw), go only to
 *   - the author and the people responsible for them, when someone is
 *     responsible for the author (a "child", user_links);
 *   - otherwise members of the project (any role, any Limit).
 * Worked out each time, so a link added or removed counts at once.
 * Someone who sees the project only because it is open gets neither.
 */
final class FileService
	{
	/** Files in one request at most (PHP's own max_file_uploads default). */
	public const MAX_PER_UPLOAD = 20;

	/** @var array<int,string>|null user id => display name, per request */
	private ?array $people = null;

	/** @var array<int, list<int>> author id => the people responsible for them, per request */
	private array $responsible = [];

	public function __construct(
		private readonly Permissions|ToolAccess $guard,
		private readonly FileKinds $kinds,
		private readonly FileStore $files,
		private readonly FileVersionStore $versions,
		private readonly StoredFileStore $stored,
		private readonly FolderStore $folders,
		private readonly FileSaver $saver,
		private readonly CommentService $comments,
		private readonly CommentKinds $commentKinds,
		private readonly UserAccessStore $access,
		private readonly PermissionEngine $engine,
		private readonly ActivityLog $log,
		private readonly UserLinkStore $links,
		private readonly FileStorage $storage,
		// Step 10: whether lists offer "Share link" (files.links_on).
		// Without it, they never do.
		private readonly ?Settings $settings = null,
		// Step 11: changes (folders, rename, move, bin) run in one
		// transaction each; purging goes through the shared FilePurger.
		private readonly ?Transaction $tx = null,
		private readonly ?FilePurger $purger = null,
		// Step 12: uploads waiting for "new version or separate file?".
		// Without it, a same-name upload is refused as before.
		private readonly ?FileHolds $holds = null,
		// C5 (section 5): tags move with files and folders. Without it, a
		// file with tags cannot change project (the database refuses).
		private readonly ?TagService $tags = null,
	)
		{
		}

	// ============================================================== reads

	/**
	 * What the person may do with the files on one thing ('item', or
	 * 'project' for the Files page), for showing controls (a courtesy:
	 * every change checks again), with the limits the upload form states.
	 * 404 when the thing is not theirs to see; view false when they see it
	 * but not its files.
	 *
	 * @return array{view:bool, add:bool, reason:?string, maxBytes:int, maxWords:string, maxPixels:int}
	 */
	public function abilities(string $kind, int $thingId): array
		{
		$t    = $this->target($kind, $thingId);
		$view = $this->maySeeFiles($t->projectId);

		return [
			'view'   => $view,
			'add'    => $view && $t->lockedReason === null && $this->can('file.own', $t->projectId),
			'reason' => $t->lockedReason,
			] + $this->limits();
		}

	/**
	 * For a comment form (Q12 A): may the person attach files to a new
	 * comment on this thing. They must be able to add the comment, see
	 * files there, and hold "Upload files". 404 as
	 * CommentService::abilities().
	 *
	 * @return array{add:bool, maxBytes:int, maxWords:string, maxPixels:int}
	 */
	public function commentAbilities(string $commentKind, int $thingId): array
		{
		$c   = $this->comments->abilities($commentKind, $thingId);
		$add = false;

		if ($c['view'] && $c['add'])
			{
			$pid = $this->comments->place($commentKind, $thingId)['projectId'];
			$add = $this->maySeeFiles($pid) && $this->can('file.own', $pid);
			}

		return ['add' => $add] + $this->limits();
		}

	/**
	 * The files on one thing, by name: an item's ('item'), or one place on
	 * a project's Files page ('project', the project's id, and $folderId:
	 * null for its top). 404 when the person may not see the thing, its
	 * files, or the folder.
	 *
	 * @return list<array<string,mixed>> present()
	 */
	public function forThing(string $kind, int $thingId, ?int $folderId = null): array
		{
		$t = $this->seenTarget($kind, $thingId);

		if ($kind === FileStore::FREE_STANDING)
			{
			if ($folderId !== null)
				{
				$this->seenFolder($t->projectId, $folderId);
				}

			return $this->presentAll($this->files->inFolder($t->projectId, $folderId), $t);
			}

		if ($folderId !== null)
			{
			throw new NotFound();
			}

		$def = $this->kinds->get($kind);

		return $this->presentAll($this->files->forThings($def['link'], $def['column'], [$thingId])[$thingId] ?? [], $t);
		}

	/**
	 * The files on every comment of one thread (Q12 A), grouped by
	 * comment, in one query. Files on deleted comments are left out (they
	 * are hidden with their comment). 404 as CommentService::thread();
	 * empty when the person reads the comments but may not see files.
	 *
	 * @return array<int, list<array<string,mixed>>> comment id => files
	 */
	public function forThread(string $commentKind, int $thingId): array
		{
		$p = $this->comments->place($commentKind, $thingId);

		if (!$this->maySeeFiles($p['projectId']))
			{
			return [];
			}

		$def    = $this->commentKinds->get($commentKind);
		$t      = new FileThing('comment', 0, $p['projectId'], $p['title'], $p['locked'], $commentKind, $thingId);
		$byId   = $this->files->forCommentsOn($def['link'], $def['column'], $thingId);
		$owner  = [];
		$rows   = [];

		foreach ($byId as $cid => $list)
			{
			foreach ($list as $f)
				{
				$owner[$f['id']] = $cid;
				$rows[]          = $f;
				}
			}

		$out = [];

		foreach ($this->presentAll($rows, $t) as $f)
			{
			$out[$owner[$f['id']]][] = $f;
			}

		return $out;
		}

	/**
	 * One file the person may see, with its current version and where it
	 * is: the file page and, from step 9, the download page. 404 for a file
	 * they may not see, deleted, or hidden with its item, comment or
	 * folder.
	 *
	 * @return array<string,mixed> present() plus 'on'
	 */
	public function show(int $fileId): array
		{
		[$f, $t] = $this->seenFile($fileId);
		$shown   = $this->presentAll([$f], $t);

		if ($shown === [])
			{
			throw new NotFound();
			}

		return $shown[0] + [
			'on' => [
				'kind'      => $t->kind,
				'id'        => $t->id,
				'projectId' => $t->projectId,
				'title'     => $t->title,
				'onKind'    => $t->onKind,
				'onId'      => $t->onId,
				'folderId'  => $f['folderId'],
				],
			];
		}

	// ============================================================ sending

	/**
	 * What the download page sends (section 7): the current version, an
	 * earlier one ($number, Q3 B), or the untouched original ($original,
	 * Q8 C). 404 for a file, version or original the person may not see or
	 * that does not exist; 403 for an original they may not have (the
	 * originals rule, above); 409 while it waits for the virus scanner.
	 */
	public function download(int $fileId, ?int $number = null, bool $original = false): FileSend
		{
		[$f, $t] = $this->seenFile($fileId);
		$this->maySend($t);
		$v       = $number === null ? $this->versions->current($fileId) : $this->versions->findNumber($fileId, $number);

		if ($v === null)
			{
			throw new NotFound();
			}

		$this->ready($v);

		$untouched = FileVersionStore::isUntouchedOriginal($v);
		$storedId  = $v['storedFileId'];

		if ($original)
			{
			if ($v['originalStoredFileId'] === null && !$untouched)
				{
				throw new NotFound();
				}

			$storedId = $v['originalStoredFileId'] ?? $v['storedFileId'];
			}

		if (($original || $untouched) && !$this->mayGetOriginal($v['uploadedBy'], $t->projectId))
			{
			throw new Forbidden($this->originalRefusal($v['uploadedBy']));
			}

		$show   = ($original || $untouched) ? 'download' : (string) (FileKindRules::data()['starting'][$v['ending']]['show'] ?? 'download');
		$inline = in_array($show, ['picture', 'audio', 'video'], true);
		$name   = $number === null ? (string) $f['name'] : $v['uploadedName'];

		return $this->sendable($storedId, $v['contentType'], $name, $inline, $t->projectId);
		}

	/**
	 * A picture's thumbnail (at most 400 px on the long side), or the
	 * redrawn picture itself when it is that small already. Of the current
	 * version. 404 for anything that is not a picture shown in the page.
	 */
	public function thumb(int $fileId): FileSend
		{
		[$f, $t] = $this->seenFile($fileId);
		$this->maySend($t);
		$v       = $this->versions->current($fileId) ?? throw new NotFound();

		$this->ready($v);

		$kind = FileKindRules::data()['starting'][$v['ending']] ?? null;

		if ($kind === null || $kind['show'] !== 'picture' || FileVersionStore::isUntouchedOriginal($v))
			{
			throw new NotFound();
			}

		$base = (string) pathinfo((string) $f['name'], PATHINFO_FILENAME);

		if ($v['thumbStoredFileId'] === null)
			{
			return $this->sendable($v['storedFileId'], $v['contentType'], (string) $f['name'], true, $t->projectId);
			}

		// PictureRedraw writes JPEG thumbnails for JPEG, WebP for WebP, and
		// PNG for PNG and GIF.
		[$type, $ending] = match ($v['ending'])
			{
			'jpg', 'jpeg' => ['image/jpeg', 'jpg'],
			'webp'        => ['image/webp', 'webp'],
			default       => ['image/png', 'png'],
			};

		return $this->sendable($v['thumbStoredFileId'], $type, ($base === '' ? 'picture' : $base) . ' (small).' . $ending, true, $t->projectId);
		}

	/**
	 * M2 Part 2 step 2f (M2-Q6 A): a thing that says when its files may be
	 * sent (FileThing::$mayBeSent, a module row's: its page draws them now) is
	 * asked; no is a 404, as for a file the person may not see.
	 */
	private function maySend(FileThing $t): void
		{
		if (!$this->shownNow($t))
			{
			throw new NotFound();
			}
		}

	/** FileThing::$mayBeSent asked: true for core's things, which ask nothing more. */
	private function shownNow(FileThing $t): bool
		{
		return $t->mayBeSent === null || ($t->mayBeSent)() === true;
		}

	// ============================================================ changes

	/**
	 * Uploads files onto an item. Each file is its own change: those
	 * accepted are saved (one log row each), those refused say why, so one
	 * refused file does not cost the others.
	 *
	 * @param list<UploadSource> $uploads
	 * @return list<array{name:string, ok:bool, fileId:?int, message:string, notices:list<string>, sameNameId:?int}>
	 */
	public function addToItem(int $itemId, array $uploads): array
		{
		$t = $this->seenTarget('item', $itemId);
		$this->mayAdd($t);
		$this->mustHave($uploads);

		return $this->addEach($uploads, $t, null, true);
		}

	/**
	 * Uploads files onto a module row (M1 Part 10b step 20c): a kind a module
	 * table registered (FileKinds' later() adder). As addToItem(): each file
	 * its own change, every check of an upload made (kinds, size, the
	 * project's storage, the scanner). 404 for a kind that is not a module
	 * table's, or a row the person may not see.
	 *
	 * @param list<UploadSource> $uploads
	 * @return list<array{name:string, ok:bool, fileId:?int, message:string, notices:list<string>, sameNameId:?int}>
	 */
	public function addToRow(string $kind, int $rowId, array $uploads): array
		{
		if (in_array($kind, ['item', 'comment', FileStore::FREE_STANDING], true) || preg_match('/\A[a-z][a-z0-9]{1,11}_[a-z][a-z0-9_]*\z/', $kind) !== 1)
			{
			throw new NotFound();
			}

		$t = $this->seenTarget($kind, $rowId);
		$this->mayAdd($t);
		$this->mustHave($uploads);

		return $this->addEach($uploads, $t, null, true);
		}

	/**
	 * Uploads free-standing files onto a project's Files page, at its top
	 * ($folderId null) or into a folder. Each file is its own change, as
	 * addToItem().
	 *
	 * Same name in the same place (Q3 B): unless $separate, a file whose
	 * name is already there (letter case ignored) is not saved; its outcome
	 * carries sameNameId, the file already there, so the page can ask "new
	 * version or separate file?" (step 12). $separate saves it beside the
	 * other.
	 *
	 * @param list<UploadSource> $uploads
	 * @return list<array{name:string, ok:bool, fileId:?int, message:string, notices:list<string>, sameNameId:?int}>
	 */
	public function addToProject(int $projectId, ?int $folderId, array $uploads, bool $separate = false): array
		{
		$t = $this->seenTarget(FileStore::FREE_STANDING, $projectId);

		if ($folderId !== null)
			{
			$this->seenFolder($projectId, $folderId);
			}

		$this->mayAdd($t);
		$this->mustHave($uploads);

		return $this->addEach($uploads, $t, $folderId, $separate);
		}

	/**
	 * A new comment with files on it (Q12 A), saved together or not at
	 * all: a refused file leaves the comment unsaved, so the person keeps
	 * their text and fixes the file. With no files it is
	 * CommentService::add().
	 *
	 * Two log rows when files come with it: the comment's own
	 * (comment.added) and one for its files (files.added), as a discussion's
	 * title and post changed together write two.
	 *
	 * @param list<UploadSource> $uploads
	 * @return array{commentId:int, files:list<int>, notices:list<string>}
	 */
	public function addComment(string $commentKind, int $thingId, string $body, array $uploads): array
		{
		if ($uploads === [])
			{
			return ['commentId' => $this->comments->add($commentKind, $thingId, $body), 'files' => [], 'notices' => []];
			}

		$ab = $this->comments->abilities($commentKind, $thingId);

		if (!$ab['view'])
			{
			throw new NotFound();
			}

		// The same refusals CommentService::add() gives, before any file is
		// checked: closed or archived in plain words, else 403.
		if (!$ab['add'])
			{
			throw $ab['reason'] !== null
				? new CommentRefused($ab['reason'] === bfm_label('comment', true) . ' are closed.' ? bfm_label('comment', true) . ' are closed here.' : $ab['reason'])
				: new Forbidden('You do not have permission to do that here.');
			}

		$p = $this->comments->place($commentKind, $thingId);

		if (!$this->maySeeFiles($p['projectId']) || !$this->can('file.own', $p['projectId']))
			{
			throw new Forbidden('You do not have permission to attach ' . bfm_label('file', true, true) . ' here.');
			}

		$this->mustHave($uploads);

		$me      = $this->subjectId() ?? throw new \LogicException('A file needs a person to be its author.'); // word: for developers
		$checked = [];
		$notices = [];
		$intake  = $this->saver->intake();

		foreach ($uploads as $u)
			{
			try
				{
				$c         = $u->check($intake);
				$checked[] = $c;

				foreach ($c->notices as $n)
					{
					$notices[] = $c->name . ': ' . $n;
					}
				}
			catch (UploadRefused $e)
				{
				foreach ($checked as $done)
					{
					$intake->discard($done);
					}

				throw new UploadRefused($u->name . ': ' . $e->getMessage(), $e->detail);
				}
			}

		$sizes = array_map(static fn (CheckedUpload $c): int => $c->bytes(), $checked);
		$place = ['kind' => 'comment', 'projectId' => $p['projectId'], 'folderId' => null, 'authorId' => $me, 'writtenBy' => $this->writtenBy($me)];
		$cid   = 0;

		$saved = $this->saver->saveNewMany($checked, $place, function (array $saved) use ($commentKind, $thingId, $body, $checked, $sizes, $p, &$cid): void
			{
			$cid = $this->comments->add($commentKind, $thingId, $body);

			foreach ($saved as $s)
				{
				$this->files->link('comment_files', 'comment_id', $s['fileId'], 'comment', $cid);
				}

			$this->log()->record('files.added', 'comment', $cid, $p['projectId'], [
				'on'    => $commentKind,
				'thing' => $thingId,
				'title' => $p['title'],
				'files' => array_map(static fn (CheckedUpload $c): string => $c->name, $checked),
				'bytes' => array_sum($sizes),
				], $p['title']);
			});

		$this->engine->forget();

		return ['commentId' => $cid, 'files' => array_column($saved, 'fileId'), 'notices' => $notices];
		}

	// ======================================================= the Files page

	/** Sorts the Files page offers (section 9). */
	public const SORTS = ['name', 'date', 'kind', 'uploader'];

	/** "Attached elsewhere" shows at most this many, newest first. */
	public const ELSEWHERE_MAX = 300;

	/**
	 * One place on a project's Files page (section 9): the top ($folderId
	 * null) or a folder, with the path to it, its folders, its files, and
	 * what the person may do. 404 for a project, folder or files the person
	 * may not see, or a folder in the bin (or inside one).
	 *
	 * @return array<string,mixed>
	 */
	public function place(int $projectId, ?int $folderId, string $sort = 'name'): array
		{
		$t     = $this->seenTarget(FileStore::FREE_STANDING, $projectId);
		$trail = [];

		if ($folderId !== null)
			{
			$this->seenFolder($projectId, $folderId);
			$trail = $this->folders->trail($folderId);
			}

		$workable = $t->lockedReason === null;
		$me       = $this->subjectId();
		$any      = $this->can('file.any', $projectId);
		$own      = $this->can('file.own', $projectId);
		$tool     = $this->guard instanceof ToolAccess;
		$folders  = $this->folders->children($projectId, $folderId);
		$counts   = $this->files->countInFolders(array_column($folders, 'id'));
		$subs     = [];

		foreach ($folders as $f)
			{
			$subs[] = [
				'id'         => $f['id'],
				'name'       => $f['name'],
				'files'      => $counts[$f['id']] ?? 0,
				'authorId'   => $f['authorId'],
				'authorName' => (string) $this->personName($f['authorId']),
				'createdAt'  => $f['createdAt'],
				'can'        => ['change' => $workable && ($tool || $any || ($own && $me !== null && $f['authorId'] === $me))],
				];
			}

		$depth = $trail === [] ? 0 : $trail[count($trail) - 1]['depth'];

		return [
			'projectId' => $projectId,
			'title'     => $t->title,
			'folder'    => $trail === [] ? null : $trail[count($trail) - 1],
			'trail'     => $trail,
			'folders'   => $subs,
			'files'     => self::sorted($this->presentAll($this->files->inFolder($projectId, $folderId), $t), $sort),
			'sort'      => in_array($sort, self::SORTS, true) ? $sort : 'name',
			'locked'    => $t->lockedReason,
			'can'       => [
				'add'       => $workable && $own,
				'addFolder' => $workable && $own && $depth < FolderStore::MAX_DEPTH,
				'bin'       => $workable && ($own || $any),
				],
			] + $this->limits();
		}

	/**
	 * The project page's Files block (section 9): the newest free-standing
	 * files (none from binned folders) and how many there are. Null when
	 * the person sees the project but not its files.
	 *
	 * @return array{files:list<array<string,mixed>>, total:int}|null
	 */
	public function latest(int $projectId, int $limit = 5): ?array
		{
		$t = $this->projectThing($projectId);

		if (!$this->maySeeFiles($projectId))
			{
			return null;
			}

		$live  = array_flip(array_column($this->folders->liveIn($projectId), 'id'));
		$ok    = static fn (?int $folderId): bool => $folderId === null || isset($live[$folderId]);
		$total = 0;

		foreach ($this->files->countByFolder($projectId) as $fid => $n)
			{
			if ($ok($fid === 0 ? null : $fid))
				{
				$total += $n;
				}
			}

		$rows = [];

		foreach ($this->files->latestFree($projectId, $limit + 50) as $f)
			{
			if ($ok($f['folderId']))
				{
				$rows[] = $f;
				}

			if (count($rows) >= $limit)
				{
				break;
				}
			}

		return ['files' => $this->presentAll($rows, $t), 'total' => $total];
		}

	/**
	 * The Files page's "Attached elsewhere" (section 9): files on items and
	 * comments in this project that the person may see, each with where it
	 * is attached. Things they may not see, or in the bin, are left out
	 * without a trace. Newest first, at most ELSEWHERE_MAX, then sorted.
	 *
	 * @return list<array<string,mixed>> present() plus 'on' (as show())
	 */
	public function elsewhere(int $projectId, string $sort = 'date'): array
		{
		$this->seenTarget(FileStore::FREE_STANDING, $projectId);

		$byKind = [];

		foreach ($this->files->attached($projectId, self::ELSEWHERE_MAX) as $f)
			{
			$byKind[$f['kind']][] = $f;
			}

		$out = [];

		foreach ($byKind as $kind => $rows)
			{
			if (!$this->kinds->has($kind))
				{
				continue;
				}

			$def    = $this->kinds->get($kind);
			$things = $this->files->thingIdsOf($def['link'], $def['column'], array_column($rows, 'id'));
			$handle = [];
			$group  = [];

			foreach ($rows as $f)
				{
				$tid = $things[$f['id']] ?? null;

				if ($tid === null)
					{
					continue;
					}

				if (!array_key_exists($tid, $handle))
					{
					try
						{
						$handle[$tid] = $this->kinds->resolve($kind, $tid);
						}
					catch (\Bfm\Core\Http\HttpException)
						{
						$handle[$tid] = null;
						}
					}

				// M2 Part 3 step 3f (P3-Q1 A): a module row's files only while its page shows them.
				if ($handle[$tid] !== null && $handle[$tid]->projectId === $projectId && $this->shownNow($handle[$tid]))
					{
					$group[$tid][] = $f;
					}
				}

			foreach ($group as $tid => $list)
				{
				$t = $handle[$tid];

				foreach ($this->presentAll($list, $t) as $p)
					{
					$out[] = $p + ['on' => [
						'kind'      => $t->kind,
						'id'        => $t->id,
						'projectId' => $t->projectId,
						'title'     => $t->title,
						'onKind'    => $t->onKind,
						'onId'      => $t->onId,
						'folderId'  => null,
						]];
					}
				}
			}

		return self::sorted($out, $sort === 'name' ? 'name' : $sort);
		}

	/**
	 * Of these files, the ones in this project the person may see (C5: a
	 * tag's page, the Files page's tag filter, the Tags page's counts),
	 * free-standing or attached, each with where it is (as show()). The same
	 * checks as show(), in batches: one handle per thing a file hangs on,
	 * one folder list. Deleted files, files in a binned folder or on a thing
	 * in the bin, and files the person may not see are left out without a
	 * trace. Empty when they may not see files here at all.
	 *
	 * @param list<int> $fileIds
	 * @return list<array<string,mixed>> present() plus 'on', by name
	 */
	public function seenAmong(int $projectId, array $fileIds): array
		{
		if ($fileIds === [])
			{
			return [];
			}

		try
			{
			$t = $this->seenTarget(FileStore::FREE_STANDING, $projectId);
			}
		catch (NotFound)
			{
			return [];
			}

		$live   = array_flip(array_column($this->folders->liveIn($projectId), 'id'));
		$free   = [];
		$byKind = [];

		foreach ($this->files->findMany($fileIds) as $f)
			{
			if ($f['projectId'] !== $projectId)
				{
				continue;
				}

			if ($f['kind'] === FileStore::FREE_STANDING)
				{
				if ($f['folderId'] === null || isset($live[$f['folderId']]))
					{
					$free[] = $f;
					}
				}
			elseif ($this->kinds->has($f['kind']))
				{
				$byKind[$f['kind']][] = $f;
				}
			}

		$on = static fn (FileThing $h, ?int $folderId): array => [
			'kind'      => $h->kind,
			'id'        => $h->id,
			'projectId' => $h->projectId,
			'title'     => $h->title,
			'onKind'    => $h->onKind,
			'onId'      => $h->onId,
			'folderId'  => $folderId,
			];
		$out = [];

		foreach ($this->presentAll($free, $t) as $p)
			{
			$out[] = $p + ['on' => $on($t, $p['folderId'])];
			}

		foreach ($byKind as $kind => $rows)
			{
			$def    = $this->kinds->get($kind);
			$things = $this->files->thingIdsOf($def['link'], $def['column'], array_column($rows, 'id'));
			$handle = [];
			$group  = [];

			foreach ($rows as $f)
				{
				$tid = $things[$f['id']] ?? null;

				if ($tid === null)
					{
					continue;
					}

				if (!array_key_exists($tid, $handle))
					{
					try
						{
						$handle[$tid] = $this->kinds->resolve($kind, $tid);
						}
					catch (\Bfm\Core\Http\HttpException)
						{
						$handle[$tid] = null;
						}
					}

				// M2 Part 3 step 3f (P3-Q1 A): a module row's files only while its page shows them.
				if ($handle[$tid] !== null && $handle[$tid]->projectId === $projectId && $this->shownNow($handle[$tid]))
					{
					$group[$tid][] = $f;
					}
				}

			foreach ($group as $tid => $list)
				{
				foreach ($this->presentAll($list, $handle[$tid]) as $p)
					{
					$out[] = $p + ['on' => $on($handle[$tid], null)];
					}
				}
			}

		return self::sorted($out, 'name');
		}

	/**
	 * Every folder a file or folder could move to in its project (section
	 * 9), as "A › B" paths; for a folder, not itself or anything under it.
	 *
	 * @return list<array{id:int, path:string}>
	 */
	public function folderChoices(int $projectId, ?int $movingFolderId = null): array
		{
		$this->seenTarget(FileStore::FREE_STANDING, $projectId);

		$all   = $this->folders->liveIn($projectId);
		$names = array_column($all, 'name', 'id');
		$skip  = null;

		if ($movingFolderId !== null)
			{
			$m    = $this->folders->find($movingFolderId);
			$skip = $m === null ? null : $m['path'];
			}

		$out = [];

		foreach ($all as $f)
			{
			if ($skip !== null && str_starts_with($f['path'], $skip))
				{
				continue;
				}

			$parts = array_map(static fn (int $id): string => (string) ($names[$id] ?? '#' . $id), FolderStore::idsIn($f['path']));
			$out[] = ['id' => $f['id'], 'path' => implode(' › ', $parts)];
			}

		usort($out, static fn (array $a, array $b): int => strnatcasecmp($a['path'], $b['path']));

		return $out;
		}

	/**
	 * Projects a free-standing file or folder may move to (section 5):
	 * "Change any file" in both, files seen there, not archived, not this
	 * one.
	 *
	 * @return list<array{projectId:int, name:string}>
	 */
	public function projectChoices(int $projectId): array
		{
		if (!$this->can('file.any', $projectId))
			{
			return [];
			}

		$tree = $this->engine->projects();
		$seen = $this->guard instanceof Permissions ? $this->guard->visibleProjectIds() : array_keys($tree);
		$set  = array_flip($seen);
		$out  = [];

		foreach ($seen as $pid)
			{
			if ($pid === $projectId || !isset($tree[$pid]))
				{
				continue;
				}

			if (ProjectTree::firstWith($tree, $pid, 'archivedAt') !== null || ProjectTree::firstWith($tree, $pid, 'deletedAt') !== null)
				{
				continue;
				}

			if ($this->maySeeFiles($pid) && $this->can('file.any', $pid))
				{
				$out[] = ['projectId' => $pid, 'name' => self::pathAmong($tree, $pid, $set)];
				}
			}

		return $out;
		}

	/**
	 * One folder as the folder pages need it, with what the person may do.
	 * 404 as place().
	 *
	 * @return array<string,mixed>
	 */
	public function folder(int $folderId): array
		{
		$f = $this->folders->find($folderId) ?? throw new NotFound();
		$t = $this->seenTarget(FileStore::FREE_STANDING, $f['projectId']);
		$this->seenFolder($f['projectId'], $folderId);

		$may = $this->mayChangeFolderRow($f, $t, false);

		return $f + [
			'authorName' => (string) $this->personName($f['authorId']),
			'trail'      => $this->folders->trail($folderId),
			'tally'      => $this->files->tallyInFolders($this->folders->subtreeIds($folderId), $this->subjectId()),
			'locked'     => $t->lockedReason,
			'can'        => [
				'change' => $may,
				'move'   => $may,
				'moveOut' => $t->lockedReason === null && $this->can('file.any', $f['projectId']),
				],
			];
		}

	/**
	 * What a file's page and its small forms need beyond show(): may the
	 * person change it, move it out of the project, and where it can go.
	 *
	 * @return array{change:bool, move:bool, moveOut:bool}
	 */
	public function fileAbilities(int $fileId): array
		{
		[$f, $t] = $this->seenFile($fileId);
		$may     = $this->mayChangeFileRow($f, $t, false);
		$free    = $f['kind'] === FileStore::FREE_STANDING;

		return [
			'change'  => $may,
			'move'    => $may && $free,
			'moveOut' => $free && $t->lockedReason === null && $this->can('file.any', $t->projectId),
			];
		}

	// ================================================= folders, rename, move

	/** A new folder on the Files page (P-4 A: "Upload files"). Returns its id. */
	public function makeFolder(int $projectId, ?int $parentId, string $name): int
		{
		$t = $this->seenTarget(FileStore::FREE_STANDING, $projectId);

		if ($parentId !== null)
			{
			$this->seenFolder($projectId, $parentId);
			}

		$this->mayAdd($t);

		$name  = self::folderName($name);
		$depth = $parentId === null ? 1 : (int) ($this->folders->find($parentId)['depth'] ?? 0) + 1;

		if ($depth > FolderStore::MAX_DEPTH)
			{
			throw new FileRefused(bfm_label('folder', true) . ' go ' . FolderStore::MAX_DEPTH . ' levels deep at most.', ['name' => 'This ' . bfm_label('folder', false, true) . ' is already ' . FolderStore::MAX_DEPTH . ' levels deep.']);
			}

		$this->folderNameFree($projectId, $parentId, $name, null);
		$me = $this->subjectId() ?? throw new \LogicException('A folder needs a person to be its author.'); // word: for developers

		return $this->change(function () use ($projectId, $parentId, $name, $me, $t): int
			{
			$id = $this->folders->create($projectId, $parentId, $name, $me);
			$this->log()->record('folder.added', 'folder', $id, $projectId, ['name' => $name, 'parent' => $parentId, 'project' => $t->title]);

			return $id;
			});
		}

	/** False when the name was already that. */
	public function renameFolder(int $folderId, string $name): bool
		{
		[$f, $t] = $this->seenFolderRow($folderId);
		$this->mayChangeFolderRow($f, $t, true);

		$name = self::folderName($name);

		if ($name === $f['name'])
			{
			return false;
			}

		$this->folderNameFree($f['projectId'], $f['parentId'], $name, $folderId);

		return $this->change(function () use ($f, $name): bool
			{
			$this->folders->rename($f['id'], $name);
			$this->log()->record('folder.renamed', 'folder', $f['id'], $f['projectId'], ['from' => $f['name'], 'to' => $name]);

			return true;
			});
		}

	/**
	 * Renames a file (any kind). The name keeps the ending the current
	 * version was accepted as: none typed, it is added; another typed, it
	 * is refused, since the name is the downloaded file's name and a
	 * computer opens a file by its ending. False when nothing changed.
	 */
	public function renameFile(int $fileId, string $raw): bool
		{
		[$f, $t] = $this->seenFile($fileId);
		$this->mayChangeFileRow($f, $t, true);

		$v      = $this->versions->current($fileId) ?? throw new NotFound();
		$ending = $v['ending'];

		if (trim($raw) === '')
			{
			throw new FileRefused('Give it a name.', ['name' => 'Give it a name.']);
			}

		$name = FileName::clean($raw);
		$ends = FileKindRules::endings($name);

		if ($ends === [] || $ends[0] !== $ending)
			{
			// "Report v2.1" ends in no kind at all: the ending is added. An
			// ending that is a kind of its own (".html", ".php") is refused.
			$asIs = $ends === [] ? null : $this->saver->rules()->judge($name);

			if ($asIs !== null && ($asIs->accepted || $asIs->never))
				{
				$msg = "Keep the ending .{$ending}: the name is the downloaded file's name, and computers open a file by its ending."; // word: a computer file
				throw new FileRefused($msg, ['name' => $msg]);
				}

			$name = FileName::clean($name . '.' . $ending);
			}

		$verdict = $this->saver->rules()->judge($name);

		if (!$verdict->accepted && $verdict->never)
			{
			throw new FileRefused($verdict->refusal, ['name' => $verdict->refusal]);
			}

		if ($name === $f['name'])
			{
			return false;
			}

		if ($f['kind'] === FileStore::FREE_STANDING)
			{
			$there = $this->files->named($f['projectId'], $f['folderId'], $name);

			if ($there !== null && $there['id'] !== $fileId)
				{
				$msg = "\"{$there['name']}\" is already here.";
				throw new FileRefused($msg, ['name' => $msg]);
				}
			}

		return $this->change(function () use ($f, $t, $name): bool
			{
			$this->files->rename($f['id'], $name);
			$this->log()->record('file.renamed', 'file', $f['id'], $t->projectId, ['from' => $f['name'], 'to' => $name, 'on' => $f['kind']]);

			return true;
			});
		}

	/** A free-standing file to another folder of its project (null: the top). False when it is there already. */
	public function moveFile(int $fileId, ?int $folderId): bool
		{
		[$f, $t] = $this->seenFile($fileId);
		$this->mayChangeFileRow($f, $t, true);

		if ($f['kind'] !== FileStore::FREE_STANDING)
			{
			throw new FileRefused('This ' . bfm_label('file', false, true) . ' is attached to something, and moves with it.');
			}

		if ($folderId !== null)
			{
			$this->seenFolder($f['projectId'], $folderId);
			}

		if ($folderId === $f['folderId'])
			{
			return false;
			}

		$this->fileNameFree($f['projectId'], $folderId, $f['name']);

		return $this->change(function () use ($f, $folderId): bool
			{
			$this->files->moveTo($f['id'], $f['projectId'], $folderId);
			$this->log()->record('file.moved', 'file', $f['id'], $f['projectId'], ['name' => $f['name'], 'from_folder' => $f['folderId'], 'to_folder' => $folderId], $f['name']);

			return true;
			});
		}

	/** A folder, with everything in it, to another folder of its project (null: the top). False when it is there already. */
	public function moveFolder(int $folderId, ?int $parentId): bool
		{
		[$f, $t] = $this->seenFolderRow($folderId);
		$this->mayChangeFolderRow($f, $t, true);

		if ($parentId !== null)
			{
			$this->seenFolder($f['projectId'], $parentId);
			}

		if ($parentId === $f['parentId'])
			{
			return false;
			}

		$problem = $this->folders->moveProblem($folderId, $parentId);

		if ($problem !== '')
			{
			throw new FileRefused($problem);
			}

		$this->folderNameFree($f['projectId'], $parentId, $f['name'], $folderId);

		return $this->change(function () use ($f, $parentId): bool
			{
			$moved = $this->folders->move($f['id'], $parentId);
			$this->log()->record('folder.moved', 'folder', $f['id'], $f['projectId'], ['name' => $f['name'], 'from_folder' => $f['parentId'], 'to_folder' => $parentId, 'folders' => count($moved)]);

			return true;
			});
		}

	/**
	 * Who gains and who loses sight of a free-standing file or a folder if
	 * it moves to another project (section 5, as discussions): every
	 * active person's project.view and file.view on both. It lands at the
	 * top of the other project's Files page. Nothing is saved.
	 *
	 * @param 'file'|'folder' $what
	 * @return array{gains:list<string>, losses:list<string>, from:string, to:string, name:string, files:int, folders:int, fingerprint:string}
	 */
	public function moveReview(string $what, int $id, int $newProjectId): array
		{
		if ($what === 'file')
			{
			[$row, $t] = $this->seenFile($id);

			if ($row['kind'] !== FileStore::FREE_STANDING)
				{
				throw new FileRefused('This ' . bfm_label('file', false, true) . ' is attached to something, and moves with it.');
				}

			$files   = 1;
			$folders = 0;
			}
		elseif ($what === 'folder')
			{
			[$row, $t] = $this->seenFolderRow($id);
			$sub       = $this->folders->subtreeIds($id);
			$files     = $this->files->tallyInFolders($sub, null)['all'];
			$folders   = count($sub);
			}
		else
			{
			throw new \LogicException("Nothing called {$what} moves between projects."); // word: for developers
			}

		if ($newProjectId === $t->projectId)
			{
			throw new FileRefused('It is already there.');
			}

		if ($t->lockedReason !== null)
			{
			throw new FileRefused($t->lockedReason);
			}

		$to = $this->seenTarget(FileStore::FREE_STANDING, $newProjectId);

		if ($to->lockedReason !== null)
			{
			throw new FileRefused($to->lockedReason);
			}

		if (!$this->can('file.any', $t->projectId) || !$this->can('file.any', $newProjectId))
			{
			throw new Forbidden('Moving to another ' . bfm_label('project', false, true) . ' needs "Change any ' . bfm_label('file', false, true, 0) . '" in both.');
			}

		$gains  = [];
		$losses = [];

		foreach ($this->access->everyone() as $person)
			{
			if (!$person['active'])
				{
				continue;
				}

			$was = $this->personSeesFiles($person['id'], $t->projectId);
			$now = $this->personSeesFiles($person['id'], $newProjectId);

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
		$set  = array_flip($this->guard instanceof Permissions ? $this->guard->visibleProjectIds() : array_keys($tree));

		// C5 (Q6 B): tags on the files that move, kept, made or dropped.
		$tags = $this->tags?->moveReview(
			$what === 'file' ? ['file' => [$id]] : ['folder' => $this->folders->subtreeIds($id)],
			$t->projectId,
			$newProjectId,
			);

		$review = [
			'gains'   => $gains,
			'losses'  => $losses,
			'from'    => self::pathAmong($tree, $t->projectId, $set),
			'to'      => self::pathAmong($tree, $newProjectId, $set),
			'name'    => (string) $row['name'],
			'files'   => $files,
			'folders' => $folders,
			'tags'    => $tags,
			];

		$review['fingerprint'] = hash('sha256', json_encode([$what, $id, $newProjectId, $gains, $losses, $files, $folders, $tags], JSON_THROW_ON_ERROR));

		return $review;
		}

	/**
	 * Moves a free-standing file, or a folder with everything in it, to the
	 * top of another project's Files page. Saving re-checks the review
	 * inside the transaction; if anything changed, it is refused.
	 *
	 * @param 'file'|'folder' $what
	 */
	public function moveToProject(string $what, int $id, int $newProjectId, ?string $fingerprint): void
		{
		$this->change(function () use ($what, $id, $newProjectId, $fingerprint): void
			{
			$review = $this->moveReview($what, $id, $newProjectId);

			if ($fingerprint === null || !hash_equals($review['fingerprint'], $fingerprint))
				{
				throw new FileRefused('Who can see this has changed since the review. Check the review again.');
				}

			$f    = $what === 'file' ? (array) $this->files->find($id) : (array) $this->folders->find($id);
			$from = (int) $f['projectId'];

			$moveIt = function () use ($what, $id, $newProjectId, $f): void
				{
				if ($what === 'file')
					{
					$this->fileNameFree($newProjectId, null, $f['name']);
					$this->files->moveTo($id, $newProjectId, null);
					$fileIds = [$id];
					}
				else
					{
					$this->folderNameFree($newProjectId, null, $f['name'], $id);
					$moved = $this->folders->move($id, null, $newProjectId);
					$this->files->setProjectInFolders($moved, $newProjectId);
					$fileIds = $this->files->idsInFolders($moved);
					}

				// Step 13: comments on the files (and files on those comments)
				// follow them, as an item's do.
				$this->followFileComments($fileIds);
				};

			// C5 (section 5): tags come off before the project changes and go
			// back on after, kept, made or dropped.
			$tags = $this->tags?->carry(
				$what === 'file' ? ['file' => [$id]] : ['folder' => $this->folders->subtreeIds($id)],
				$from,
				$newProjectId,
				$moveIt,
				$what,
				$id,
				);

			if ($this->tags === null)
				{
				$moveIt();
				}

			$this->log()->record($what . '.moved', $what, $id, $newProjectId, [
				'name'         => $review['name'],
				'from'         => $review['from'],
				'to'           => $review['to'],
				'from_project' => $from,
				'files'        => $review['files'],
				'folders'      => $review['folders'],
				'gains'        => $review['gains'],
				'losses'       => $review['losses'],
				] + ($tags === null ? [] : ['tags' => $tags]), (string) $review['name']);
			});
		}

	/**
	 * A file as a thing that carries tags (C5 section 4), for TagKinds
	 * ('file'): free-standing or attached (Q1 B). 404 for a file the person
	 * may not see, or one hidden in the bin (its own, or its item's,
	 * comment's or folder's). An archived project locks it (rule 9). Who may
	 * tag is TagService's (tag.manage, Q3 A).
	 */
	public function tagThing(int $fileId): TagThing
		{
		[$f, $t] = $this->seenFile($fileId);

		return new TagThing(
			kind:         'file', // word: a key
			id:           $fileId,
			projectId:    $t->projectId,
			title:        (string) $f['name'],
			lockedReason: $t->lockedReason,
			);
		}

	// =========================================================== the bin

	/** Into the bin (section 6): any file the person may change. */
	public function deleteFile(int $fileId): void
		{
		[$f, $t] = $this->seenFile($fileId);
		$this->mayChangeFileRow($f, $t, true);

		$this->change(function () use ($f, $t): void
			{
			$this->files->bin($f['id'], $this->actorId());
			$this->log()->record('file.deleted', 'file', $f['id'], $t->projectId, ['name' => $f['name'], 'on' => $f['kind']], $f['name']);
			});
		}

	/**
	 * A folder into the bin, hiding everything in it. Your own with
	 * "Upload files" while it holds nobody else's files or folders; anyone's
	 * with "Change any file" ("own stops at other people's", C2 rule).
	 */
	public function deleteFolder(int $folderId): void
		{
		[$f, $t] = $this->seenFolderRow($folderId);
		$this->mayChangeFolderRow($f, $t, true);

		$sub   = $this->folders->subtreeIds($folderId);
		$tally = $this->files->tallyInFolders($sub, $this->subjectId());

		if (!$this->guard instanceof ToolAccess && !$this->can('file.any', $f['projectId']))
			{
			$others = $tally['others'] + $this->folders->othersUnder($folderId, $this->subjectId());

			if ($others > 0)
				{
				throw new FileRefused($others . ' ' . ($others === 1 ? bfm_label('file', false, true) . ' or ' . bfm_label('folder', false, true) : bfm_label('file', true, true) . ' or ' . bfm_label('folder', true, true)) . ' in it belong to others; ask someone who can change any ' . bfm_label('file', false, true) . '.');
				}
			}

		$this->change(function () use ($f, $tally, $sub): void
			{
			$this->folders->bin($f['id'], $this->actorId());
			$this->log()->record('folder.deleted', 'folder', $f['id'], $f['projectId'], ['name' => $f['name'], 'files' => $tally['all'], 'folders' => count($sub)]);
			});
		}

	/**
	 * What is in the project's bin that the person could restore: files
	 * deleted one by one (whose thing and folders are not in the bin) and
	 * folders (whose folders above are not), each with the day it goes for
	 * good.
	 *
	 * @return array{files:list<array<string,mixed>>, folders:list<array<string,mixed>>}
	 */
	public function binList(int $projectId): array
		{
		$t    = $this->seenTarget(FileStore::FREE_STANDING, $projectId);
		$days = $this->settings?->int('projects.bin_days') ?? 30;
		$out  = ['files' => [], 'folders' => []];

		foreach ($this->files->binned($projectId) as $f)
			{
			try
				{
				$ft = $this->thingOf($f);
				}
			catch (NotFound)
				{
				continue;
				}

			if ($ft->projectId !== $projectId || !$this->mayChangeFileRow($f, $ft, false))
				{
				continue;
				}

			$out['files'][] = $f + [
				'deletedByName' => $this->personName($f['deletedBy']),
				'removedOn'     => self::removedOn((string) $f['deletedAt'], $days),
				'onTitle'       => $ft->kind === FileStore::FREE_STANDING ? null : $ft->title,
				];
			}

		foreach ($this->folders->binned($projectId) as $f)
			{
			if ($f['parentId'] !== null && !$this->folderLive($projectId, $f['parentId']))
				{
				continue;
				}

			if (!$this->mayChangeFolderRow($f, $t, false))
				{
				continue;
				}

			$out['folders'][] = $f + [
				'deletedByName' => $this->personName($f['deletedBy']),
				'removedOn'     => self::removedOn((string) $f['deletedAt'], $days),
				'files'         => $this->files->tallyInFolders($this->folders->subtreeIds($f['id']), null)['all'],
				];
			}

		return $out;
		}

	/** Out of the bin: whoever could delete it, when it appears in binList(). */
	public function restoreFile(int $fileId): void
		{
		$f  = $this->files->find($fileId) ?? throw new NotFound();
		$ft = $this->binnedEntry('files', $f['projectId'], $fileId);

		$this->mayAddBack($ft);

		if ($f['kind'] === FileStore::FREE_STANDING && $this->files->named($f['projectId'], $f['folderId'], $f['name']) !== null)
			{
			throw new FileRefused("\"{$f['name']}\" is in its place now. Rename that one first.");
			}

		$this->change(function () use ($f): void
			{
			$this->files->restore($f['id']);
			$this->log()->record('file.restored', 'file', $f['id'], $f['projectId'], ['name' => $f['name'], 'on' => $f['kind']], $f['name']);
			});
		}

	/** A folder out of the bin, with everything that was hidden by it. */
	public function restoreFolder(int $folderId): void
		{
		$f = $this->folders->find($folderId) ?? throw new NotFound();
		$t = $this->binnedEntry('folders', $f['projectId'], $folderId);

		$this->mayAddBack($t);

		$this->change(function () use ($f): void
			{
			$this->folders->restore($f['id']);
			$this->log()->record('folder.restored', 'folder', $f['id'], $f['projectId'], ['name' => $f['name']]);
			});
		}

	/**
	 * Removes a binned file or folder for good, now (settings.manage; the
	 * name typed exactly, as items). Returns how many files went.
	 *
	 * @param 'file'|'folder' $what
	 */
	public function purgeNow(string $what, int $id, string $typedName): int
		{
		if ($this->guard instanceof Permissions)
			{
			$this->guard->require('settings.manage');
			}

		$row = $what === 'file' ? $this->files->find($id) : ($what === 'folder' ? $this->folders->find($id) : null);

		if ($row === null)
			{
			throw new NotFound();
			}

		$this->binnedEntry($what === 'file' ? 'files' : 'folders', $row['projectId'], $id); // word: keys

		if (trim($typedName) !== $row['name'])
			{
			throw new FileRefused('Type the name exactly to confirm.', ['confirm_name' => 'The name does not match.']);
			}

		$purger    = $this->purger ?? throw new \LogicException('FileService was built without a FilePurger.');
		$accountId = $this->stored->accountId();

		return $this->change(function () use ($what, $id, $row, $purger, $accountId): int
			{
			if ($what === 'file')
				{
				$n = $purger->purgeFiles($accountId, [$id]);
				$this->log()->record('file.purged', 'file', $id, $row['projectId'], ['name' => $row['name'], 'on' => $row['kind'], 'how' => 'deleted for good'], $row['name']);

				return $n;
				}

			$gone = $purger->purgeFolders($accountId, [$id]);
			$this->log()->record('folder.purged', 'folder', $id, $row['projectId'], ['name' => $row['name'], 'folders' => count($gone['folders']), 'files' => $gone['files'], 'how' => 'deleted for good']);

			return $gone['files'];
			});
		}

	// ================================================ comments on a file

	/**
	 * A free-standing file as a commentable thing (step 13, Q4 B), for
	 * CommentKinds ('file'). 404 for a file the person may not see, in the
	 * bin (or hidden with its folder), or on an item or comment: those
	 * are discussed where they are attached. Its comments may be closed by
	 * whoever may change the file.
	 */
	public function commentThing(int $fileId): \Bfm\Core\Comments\CommentThing
		{
		[$f, $t] = $this->seenFile($fileId);

		if ($f['kind'] !== FileStore::FREE_STANDING)
			{
			throw new NotFound();
			}

		return new \Bfm\Core\Comments\CommentThing(
			kind:         'file', // word: a key
			id:           $f['id'],
			projectId:    $t->projectId,
			title:        (string) $f['name'],
			closedAt:     $f['commentsClosedAt'],
			mayClose:     $this->mayChangeFileRow($f, $t, false),
			lockedReason: $t->lockedReason,
			);
		}

	// ========================================================== versions

	/**
	 * A file's versions for its page (Q3 B), newest first, and what the
	 * person may do with them. 404 as show().
	 *
	 * @return array{list:list<array<string,mixed>>, add:bool, remove:bool, reason:?string}
	 */
	public function versions(int $fileId): array
		{
		[$f, $t] = $this->seenFile($fileId);
		$rows    = $this->versions->forFile($fileId);
		$sizes   = $this->stored->findMany(array_values(array_map(static fn (array $v): int => $v['storedFileId'], $rows)));
		$list    = [];

		foreach ($rows as $v)
			{
			$size   = $sizes[$v['storedFileId']]['size'] ?? 0;
			$list[] = [
				'id'            => $v['id'],
				'number'        => $v['number'],
				'uploadedName'  => $v['uploadedName'],
				'ending'        => $v['ending'],
				'size'          => $size,
				'sizeWords'     => FileLimits::words($size),
				'current'       => $v['id'] === $f['currentVersionId'],
				'pending'       => $v['scanState'] === 'pending',
				'uploadedById'  => $v['uploadedBy'],
				'uploadedByName' => (string) $this->personName($v['uploadedBy']),
				'writtenById'   => $v['writtenBy'],
				'writtenByName' => $this->personName($v['writtenBy']),
				'createdAt'     => $v['createdAt'],
				];
			}

		$reason = $this->versionRefusal($f, $t);

		return [
			'list'   => $list,
			'add'    => $reason === null,
			'remove' => $t->lockedReason === null && count($list) > 1 && ($this->guard instanceof ToolAccess || $this->can('file.any', $t->projectId)),
			'reason' => $reason === '' ? null : $reason,
			] + $this->limits();
		}

	/**
	 * Uploads a new version of a file (Q3 B), which becomes the current
	 * one. Its own file with "Upload files", anyone's with "Change any
	 * file". It must be the same kind (ending) as the file: the file's
	 * name, its download name, keeps its ending. Files on comments take no
	 * new versions. One log row.
	 *
	 * @return array{versionId:int, number:int, notices:list<string>}
	 */
	public function addVersion(int $fileId, UploadSource $u): array
		{
		[$f, $t] = $this->seenFile($fileId);
		$this->mayVersion($f, $t);

		$intake = $this->saver->intake();
		$c      = $u->check($intake);

		try
			{
			$this->sameKind($f, $c);
			}
		catch (FileRefused $e)
			{
			$intake->discard($c);

			throw $e;
			}

		return $this->saveVersionOf($f, $t, $c);
		}

	/**
	 * Removes one version, not the current one (section 5: "Change any
	 * file"; at once, no bin; logged). Its no-login links stop with it.
	 */
	public function removeVersion(int $fileId, int $number): void
		{
		[$f, $t] = $this->seenFile($fileId);

		if ($t->lockedReason !== null)
			{
			throw new FileRefused($t->lockedReason);
			}

		if (!$this->guard instanceof ToolAccess && !$this->can('file.any', $t->projectId))
			{
			throw new Forbidden('Removing a version needs "Change any ' . bfm_label('file', false, true, 0) . '".');
			}

		$v = $this->versions->findNumber($fileId, $number) ?? throw new NotFound();

		if ($v['id'] === $f['currentVersionId'])
			{
			throw new FileRefused('This is the version people get now. Upload a newer one first, or delete the ' . bfm_label('file', false, true) . '.');
			}

		$purger    = $this->purger ?? throw new \LogicException('FileService was built without a FilePurger.');
		$accountId = $this->stored->accountId();

		$this->change(function () use ($purger, $accountId, $v, $f, $t): void
			{
			if (!$purger->purgeVersion($accountId, $v['id']))
				{
				throw new FileRefused('That version changed meanwhile. Look again.');
				}

			$this->log()->record('file.version_removed', 'file', $f['id'], $t->projectId, [
				'name'     => $f['name'],
				'version'  => $v['number'],
				'uploaded' => $v['uploadedName'],
				]);
			});
		}

	/**
	 * The person's answer to "new version or separate file?" for an upload
	 * held by addToProject() (section 5, Q3 B): 'version', 'separate' or
	 * 'cancel'. 404 for a token that is not this person's in this project,
	 * or that waited more than an hour.
	 *
	 * A separate file is saved beside the other under the first free name:
	 * "Worksheet (2).pdf" (names are unique in a place).
	 *
	 * @param 'version'|'separate'|'cancel' $choice
	 * @return array{fileId:?int, choice:string, name:string, notices:list<string>}
	 */
	public function resolveHeld(int $projectId, string $token, string $choice): array
		{
		$holds = $this->holds ?? throw new NotFound();
		$held  = $holds->find($token, $this->stored->accountId());

		if ($held === null)
			{
			throw new NotFound();
			}

		$o = $held['owner'];
		$c = $held['upload'];

		if ((int) ($o['projectId'] ?? 0) !== $projectId || ($o['actorId'] ?? null) !== $this->actorId() || (int) ($o['subjectId'] ?? 0) !== $this->subjectId())
			{
			throw new NotFound();
			}

		if ($choice === 'cancel')
			{
			$holds->drop($token);

			return ['fileId' => null, 'choice' => 'cancel', 'name' => $c->name, 'notices' => []];
			}

		if ($choice === 'version')
			{
			[$f, $t] = $this->seenFile((int) $o['sameFileId']);
			$this->mayVersion($f, $t);
			$this->sameKind($f, $c);
			$saved = $this->saveVersionOf($f, $t, $c);

			return ['fileId' => $f['id'], 'choice' => 'version', 'name' => (string) $f['name'], 'notices' => $saved['notices']];
			}

		if ($choice !== 'separate')
			{
			throw new FileRefused('Choose "New version" or "Separate ' . bfm_label('file', false, true) . '".');
			}

		$folderId = isset($o['folderId']) ? (int) $o['folderId'] : null;
		$t        = $this->seenTarget(FileStore::FREE_STANDING, $projectId);

		if ($folderId !== null)
			{
			$this->seenFolder($projectId, $folderId);
			}

		$this->mayAdd($t);

		$name  = $this->freeName($projectId, $folderId, $c->name);
		$me    = $this->subjectId() ?? throw new \LogicException('A file needs a person to be its author.'); // word: for developers
		$named = new CheckedUpload($c->workDir, $name, $c->kind, $c->mainPath, $c->type, $c->show, $c->originalsOnly, $c->originalPath, $c->thumbPath,
			$c->thumbType, $c->width, $c->height, $c->locationFound, $c->scanState, $c->notices);
		$place = ['kind' => FileStore::FREE_STANDING, 'projectId' => $projectId, 'folderId' => $folderId, 'authorId' => $me, 'writtenBy' => $this->writtenBy($me)];
		$bytes = $named->bytes();   // before saving moves the files away

		$saved = $this->saver->saveNew($named, $place, function (int $fileId) use ($t, $named, $folderId, $bytes): void
			{
			$details = ['on' => $t->kind, 'thing' => $t->id, 'title' => $t->title, 'name' => $named->name, 'ending' => $named->kind->ending, 'bytes' => $bytes, 'separate' => true];

			if ($folderId !== null)
				{
				$details['folder'] = $folderId;
				}

			$this->log()->record('file.added', 'file', $fileId, $t->projectId, $details, $named->name);
			});

		$this->engine->forget();

		return ['fileId' => $saved['fileId'], 'choice' => 'separate', 'name' => $name, 'notices' => $c->notices];
		}

	// ============================================================ helpers

	/**
	 * Why the person may not add a version of this file: null when they
	 * may, '' for no permission, else plain words (archived; a comment's
	 * file).
	 *
	 * @param array<string,mixed> $f
	 */
	private function versionRefusal(array $f, FileThing $t): ?string
		{
		if ($f['kind'] === 'comment')
			{
			return bfm_label('file', true) . ' on ' . bfm_label('comment', true, true) . ' take no new versions; add it with a new ' . bfm_label('comment', false, true) . '.';
			}

		if ($t->lockedReason !== null)
			{
			return $t->lockedReason;
			}

		return $this->mayChangeFileRow($f, $t, false) ? null : '';
		}

	/** @param array<string,mixed> $f */
	private function mayVersion(array $f, FileThing $t): void
		{
		$why = $this->versionRefusal($f, $t);

		if ($why === '')
			{
			throw new Forbidden('You do not have permission to do that here.');
			}

		if ($why !== null)
			{
			throw new FileRefused($why);
			}
		}

	/** A new version is the same kind as the file (its name keeps its ending). @param array<string,mixed> $f */
	private function sameKind(array $f, CheckedUpload $c): void
		{
		$current = $this->versions->current((int) $f['id']) ?? throw new NotFound();

		if ($c->kind->ending !== $current['ending'])
			{
			$msg = "\"{$f['name']}\" is a .{$current['ending']} file, so a new version must be one too. Upload this as a separate file instead."; // word: a computer file's kind
			throw new FileRefused($msg, ['file' => $msg]);
			}
		}

	/**
	 * @param array<string,mixed> $f
	 * @return array{versionId:int, number:int, notices:list<string>}
	 */
	private function saveVersionOf(array $f, FileThing $t, CheckedUpload $c): array
		{
		$me    = $this->subjectId() ?? throw new \LogicException('A version needs a person to upload it.');
		$bytes = $c->bytes();

		$saved = $this->saver->saveVersion($c, (int) $f['id'], $me, $this->writtenBy($me), function (int $fileId, int $versionId) use ($f, $t, $c, $bytes): void
			{
			$details = ['name' => $f['name'], 'uploaded' => $c->name, 'bytes' => $bytes, 'on' => $f['kind']];

			if ($c->locationFound)
				{
				$details['location_found'] = true;
				}

			$this->log()->record('file.version_added', 'file', $fileId, $t->projectId, $details, $f['name']);
			});

		$this->engine->forget();

		return ['versionId' => $saved['versionId'], 'number' => $saved['number'], 'notices' => $c->notices];
		}

	/**
	 * Keeps comments.project_id (and the project of files on those
	 * comments) equal to the files' after a move (step 13). Inside the
	 * move's transaction. Binned files' comments follow too: they come
	 * back with the file.
	 *
	 * @param list<int> $fileIds
	 */
	private function followFileComments(array $fileIds): void
		{
		if ($fileIds !== [])
			{
			$this->files->commentsFollow($fileIds);
			}
		}

	/** "Worksheet.pdf", else "Worksheet (2).pdf", "(3)"... the first name free in the place. */
	private function freeName(int $projectId, ?int $folderId, string $name): string
		{
		if ($this->files->named($projectId, $folderId, $name) === null)
			{
			return $name;
			}

		$dot  = strrpos($name, '.');
		$base = $dot === false || $dot === 0 ? $name : substr($name, 0, $dot);
		$tail = $dot === false || $dot === 0 ? '' : substr($name, $dot);

		for ($n = 2; $n <= 200; $n++)
			{
			$try = FileName::clean($base . ' (' . $n . ')' . $tail);

			if ($this->files->named($projectId, $folderId, $try) === null)
				{
				return $try;
				}
			}

		throw new FileRefused('Too many ' . bfm_label('file', true, true) . ' of this name here. Rename some first.');
		}

	/**
	 * Sorts present() rows (section 9): name (natural, letter case
	 * ignored), date (newest first), kind (by ending, then name), uploader
	 * (then name). Anything else is name.
	 *
	 * @param list<array<string,mixed>> $rows
	 * @return list<array<string,mixed>>
	 */
	public static function sorted(array $rows, string $sort): array
		{
		$byName = static fn (array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']) ?: $a['id'] <=> $b['id'];

		usort($rows, match ($sort)
			{
			'date'     => static fn (array $a, array $b): int => strcmp((string) $b['createdAt'], (string) $a['createdAt']) ?: $b['id'] <=> $a['id'],
			'kind'     => static fn (array $a, array $b): int => strcmp((string) $a['ending'], (string) $b['ending']) ?: $byName($a, $b),
			'uploader' => static fn (array $a, array $b): int => strnatcasecmp((string) $a['authorName'], (string) $b['authorName']) ?: $byName($a, $b),
			default    => $byName,
			});

		return $rows;
		}

	/** A folder's name: cleaned as file names are, slashes kept out, 1-100 characters. */
	private static function folderName(string $raw): string
		{
		if (trim($raw) === '')
			{
			throw new FileRefused('Give the ' . bfm_label('folder', false, true) . ' a name.', ['name' => 'Give the ' . bfm_label('folder', false, true) . ' a name.']);
			}

		$name = FileName::clean(str_replace(['/', '\\'], '-', $raw));

		if (mb_strlen($name, 'UTF-8') > 100)
			{
			throw new FileRefused('At most 100 characters.', ['name' => 'At most 100 characters.']);
			}

		return $name;
		}

	/** Refuses a folder name already used beside it, in the bin or not (the database keeps it taken). */
	private function folderNameFree(int $projectId, ?int $parentId, string $name, ?int $except): void
		{
		$there = $this->folders->named($projectId, $parentId, $name, $except);

		if ($there === null)
			{
			return;
			}

		$msg = $there['deletedAt'] === null
			? "\"{$there['name']}\" is already there."
			: "\"{$there['name']}\" is in the bin there. Restore it, or choose another name.";

		throw new FileRefused($msg, ['name' => $msg]);
		}

	/** Refuses moving a file where one of its name already is (Q3 B: names are unique in a place). */
	private function fileNameFree(int $projectId, ?int $folderId, string $name): void
		{
		$there = $this->files->named($projectId, $folderId, $name);

		if ($there !== null)
			{
			throw new FileRefused("\"{$there['name']}\" is already there. Rename one of them first.");
			}
		}

	/**
	 * May the person change this file: not archived, and "Change any file",
	 * or their own with "Upload files". With $throw, refuses (archived in
	 * plain words, else 403); else answers.
	 *
	 * @param array<string,mixed> $f
	 */
	private function mayChangeFileRow(array $f, FileThing $t, bool $throw): bool
		{
		return $this->mayChangeOwned((int) $f['authorId'], $t, $throw);
		}

	/** @param array<string,mixed> $f */
	private function mayChangeFolderRow(array $f, FileThing $t, bool $throw): bool
		{
		return $this->mayChangeOwned((int) $f['authorId'], $t, $throw);
		}

	private function mayChangeOwned(int $authorId, FileThing $t, bool $throw): bool
		{
		if ($t->lockedReason !== null)
			{
			return $throw ? throw new FileRefused($t->lockedReason) : false;
			}

		$me = $this->subjectId();
		$ok = $this->guard instanceof ToolAccess
			|| $this->can('file.any', $t->projectId)
			|| ($me !== null && $authorId === $me && $this->can('file.own', $t->projectId));

		if (!$ok && $throw)
			{
			throw new Forbidden('You do not have permission to do that here.');
			}

		return $ok;
		}

	/** Restoring: archived refused in plain words; the rest was checked by binList(). */
	private function mayAddBack(FileThing $t): void
		{
		if ($t->lockedReason !== null)
			{
			throw new FileRefused($t->lockedReason);
			}
		}

	/**
	 * The entry in binList() for this file or folder, or 404: the bin page
	 * is the only way back, so restoring asks what it shows.
	 */
	private function binnedEntry(string $list, int $projectId, int $id): FileThing
		{
		foreach ($this->binList($projectId)[$list] as $row)
			{
			if ($row['id'] === $id)
				{
				return $list === 'files' ? $this->thingOf($row) : $this->projectThing($projectId);
				}
			}

		throw new NotFound();
		}

	/**
	 * The thing a file (in the bin or not) hangs on, seen by the person,
	 * with files seen in its project; for a free-standing file, its
	 * project's Files page with every folder above it live. 404 otherwise.
	 *
	 * @param array<string,mixed> $f FileStore row
	 */
	private function thingOf(array $f): FileThing
		{
		if ($f['kind'] === FileStore::FREE_STANDING)
			{
			$t = $this->seenTarget(FileStore::FREE_STANDING, $f['projectId']);

			if ($f['folderId'] !== null)
				{
				$this->seenFolder($f['projectId'], $f['folderId']);
				}

			return $t;
			}

		if (!$this->kinds->has($f['kind']))
			{
			throw new NotFound();
			}

		$def     = $this->kinds->get($f['kind']);
		$thingId = $this->files->thingId($def['link'], $def['column'], $f['id']) ?? throw new NotFound();
		$t       = $this->kinds->resolve($f['kind'], $thingId);

		if (!$this->maySeeFiles($t->projectId))
			{
			throw new NotFound();
			}

		// M2 Part 3 step 3f (P3-Q1 A): a module row's files only while its page shows them.
		$this->maySend($t);

		return $t;
		}

	/**
	 * A folder the person may see (not in the bin, nor inside one) and its
	 * project's Files page; 404 otherwise.
	 *
	 * @return array{0:array<string,mixed>, 1:FileThing}
	 */
	private function seenFolderRow(int $folderId): array
		{
		$f = $this->folders->find($folderId) ?? throw new NotFound();
		$t = $this->seenTarget(FileStore::FREE_STANDING, $f['projectId']);
		$this->seenFolder($f['projectId'], $folderId);

		return [$f, $t];
		}

	/** The folder and every one above it are out of the bin. */
	private function folderLive(int $projectId, int $folderId): bool
		{
		try
			{
			$this->seenFolder($projectId, $folderId);

			return true;
			}
		catch (NotFound)
			{
			return false;
			}
		}

	/** Another person: may they see files in this project (for the move review). */
	private function personSeesFiles(int $userId, int $projectId): bool
		{
		return $this->engine->allows($userId, 'project.view', $projectId) && $this->engine->allows($userId, 'file.view', $projectId);
		}

	private static function removedOn(string $deletedAt, int $days): string
		{
		return (new \DateTimeImmutable($deletedAt))->modify("+{$days} days")->format('Y-m-d');
		}

	/**
	 * "Year › Math" for a project, naming only projects the person may see
	 * (as DiscussionService).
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

	/**
	 * @template T
	 * @param callable(): T $work
	 * @return T
	 */
	private function change(callable $work): mixed
		{
		$tx     = $this->tx ?? throw new \LogicException('FileService was built without a Transaction.');
		$result = $tx->run($work);
		$this->engine->forget();

		return $result;
		}

	/**
	 * Checks and saves each upload on its own (addToItem, addToProject).
	 *
	 * @param list<UploadSource> $uploads
	 * @return list<array{name:string, ok:bool, fileId:?int, message:string, notices:list<string>, sameNameId:?int}>
	 */
	private function addEach(array $uploads, FileThing $t, ?int $folderId, bool $separate): array
		{
		$me     = $this->subjectId() ?? throw new \LogicException('A file needs a person to be its author.'); // word: for developers
		$linked = $t->kind !== FileStore::FREE_STANDING;
		$def    = $linked ? $this->kinds->get($t->kind) : null;
		$intake = $this->saver->intake();
		$out    = [];

		foreach ($uploads as $u)
			{
			$row = ['name' => $u->name, 'ok' => false, 'fileId' => null, 'message' => '', 'notices' => [], 'sameNameId' => null, 'held' => null];

			try
				{
				$c           = $u->check($intake);
				$row['name'] = $c->name;

				if (!$linked && !$separate)
					{
					$there = $this->files->named($t->projectId, $folderId, $c->name);

					if ($there !== null)
						{
						$row['sameNameId'] = $there['id'];
						$row['message']    = "\"{$there['name']}\" is already here.";

						// Step 12 (Q3 B): it waits, checked, for the person to
						// choose "new version" or "separate file".
						if ($this->holds !== null)
							{
							$row['held']    = $this->holds->hold($c, [
								'accountId'  => $this->stored->accountId(),
								'actorId'    => $this->actorId(),
								'subjectId'  => $me,
								'projectId'  => $t->projectId,
								'folderId'   => $folderId,
								'sameFileId' => $there['id'],
								]);
							$row['message'] .= ' Upload it as a new version of that ' . bfm_label('file', false, true) . ', or as a separate ' . bfm_label('file', false, true) . '?';
							}
						else
							{
							$intake->discard($c);
							}

						$out[] = $row;
						continue;
						}
					}

				$bytes = $c->bytes();
				$place = ['kind' => $t->kind, 'projectId' => $t->projectId, 'folderId' => $folderId, 'authorId' => $me, 'writtenBy' => $this->writtenBy($me)];

				$saved = $this->saver->saveNew($c, $place, function (int $fileId) use ($t, $def, $c, $bytes, $folderId): void
					{
					if ($def !== null)
						{
						$this->files->link($def['link'], $def['column'], $fileId, $t->kind, $t->id);
						}

					$details = [
						'on'     => $t->kind,
						'thing'  => $t->id,
						'title'  => $t->title,
						'name'   => $c->name,
						'ending' => $c->kind->ending,
						'bytes'  => $bytes,
						];

					if ($folderId !== null)
						{
						$details['folder'] = $folderId;
						}

					if ($c->locationFound)
						{
						$details['location_found'] = true;
						}

					$this->log()->record('file.added', 'file', $fileId, $t->projectId, $details, isset($details['name']) ? (string) $details['name'] : null);
					});

				$row['ok']      = true;
				$row['fileId']  = $saved['fileId'];
				$row['message'] = 'Uploaded.';
				$row['notices'] = $c->notices;
				}
			catch (UploadRefused $e)
				{
				$row['message'] = $e->getMessage();
				}

			$out[] = $row;
			}

		$this->engine->forget();

		return $out;
		}

	/**
	 * Lists of files as pages show them: each with its current version,
	 * its size, how it is shown and who added it. Two queries for the
	 * whole list. A file whose version is not there yet (inside the
	 * transaction that makes it) is left out.
	 *
	 * @param list<array<string,mixed>> $rows FileStore rows
	 * @return list<array<string,mixed>>
	 */
	private function presentAll(array $rows, FileThing $t): array
		{
		if ($rows === [])
			{
			return [];
			}

		$current = $this->versions->currentOf(array_column($rows, 'id'));
		$sizes   = $this->stored->findMany(array_values(array_map(static fn (array $v): int => $v['storedFileId'], $current)));
		$pid     = $t->projectId;
		$tool    = $this->guard instanceof ToolAccess;
		$any     = $this->can('file.any', $pid);
		$own     = $this->can('file.own', $pid);
		$me      = $this->subjectId();
		$workable = $t->lockedReason === null;
		$starting = FileKindRules::data()['starting'];
		$linksOn  = !$tool && $this->settings !== null && $this->settings->int('files.links_on') === 1;
		$out      = [];

		foreach ($rows as $f)
			{
			$v = $current[$f['id']] ?? null;

			if ($v === null)
				{
				continue;
				}

			$original = FileVersionStore::isUntouchedOriginal($v);
			$show     = $original ? 'original' : (string) ($starting[$v['ending']]['show'] ?? 'download');
			$thumb    = null;

			if ($show === 'picture')
				{
				$thumb = $v['thumbStoredFileId'] !== null ? 'own' : 'self';
				}

			$size  = $sizes[$v['storedFileId']]['size'] ?? 0;
			$mine  = $me !== null && $f['authorId'] === $me;
			$hasOriginal = $v['originalStoredFileId'] !== null;
			$change = $workable && ($tool || $any || ($own && $mine));

			$out[] = [
				'id'            => $f['id'],
				'kind'          => $f['kind'],
				'name'          => $f['name'],
				'folderId'      => $f['folderId'],
				'versionId'     => $v['id'],
				'version'       => $v['number'],
				'ending'        => $v['ending'],
				'type'          => $v['contentType'],
				'show'          => $show,
				'thumb'         => $thumb,
				'width'         => $v['width'],
				'height'        => $v['height'],
				'size'          => $size,
				'sizeWords'     => FileLimits::words($size),
				'pending'       => $v['scanState'] === 'pending',
				// Q8 C: a redrawn picture keeps its original beside it;
				// 'original' files are one. Who may have it: the rule above.
				'hasOriginal'   => $hasOriginal,
				'mayOriginal'   => ($hasOriginal || $original) && $this->mayGetOriginal($v['uploadedBy'], $pid),
				'authorId'      => $f['authorId'],
				'authorName'    => (string) $this->personName($f['authorId']),
				'writtenById'   => $f['writtenBy'],
				'writtenByName' => $this->personName($f['writtenBy']),
				'createdAt'     => $f['createdAt'],
				'updatedAt'     => $f['updatedAt'],
				'can'           => [
					'change' => $change,
					// Step 10 (FileLinkService): "Change any file" only
					// (Danny 2026-10-09, B), links on, not archived, and
					// not a photo kept as it was sent. M1 Part 10b
					// (P10b-Q12 A): never on a module row, or a comment on one.
					'link'   => $workable && $any && $linksOn && !$original
						&& !FileLinkService::onModuleRow((string) $t->kind, $t->onKind === null ? null : (string) $t->onKind),
					],
				];
			}

		return $out;
		}

	/**
	 * The file and its thing's handle; 404 unless the person may see it.
	 *
	 * @return array{0:array<string,mixed>, 1:FileThing}
	 */
	private function seenFile(int $fileId): array
		{
		$f = $this->files->find($fileId);

		if ($f === null || $f['deletedAt'] !== null)
			{
			throw new NotFound();
			}

		if ($f['kind'] === FileStore::FREE_STANDING)
			{
			$t = $this->seenTarget(FileStore::FREE_STANDING, $f['projectId']);

			if ($f['folderId'] !== null)
				{
				$this->seenFolder($f['projectId'], $f['folderId']);
				}

			return [$f, $t];
			}

		if (!$this->kinds->has($f['kind']))
			{
			throw new NotFound();
			}

		$def     = $this->kinds->get($f['kind']);
		$thingId = $this->files->thingId($def['link'], $def['column'], $fileId) ?? throw new NotFound();
		$t       = $this->kinds->resolve($f['kind'], $thingId);

		if (!$this->maySeeFiles($t->projectId))
			{
			throw new NotFound();
			}

		// M2 Part 3 step 3f (P3-Q1 A): a file on a module row, or on a comment on
		// one, is reached at any of its addresses (its page, versions, tags,
		// comments, links, download) only while the row's page shows it.
		$this->maySend($t);

		return [$f, $t];
		}

	/**
	 * Whether the person may reach this file now, at its own page (search's
	 * last check, M2 Part 3 step 3f): seen, not in the bin, and for a file on
	 * a module row only while the row's page shows its files.
	 */
	public function held(int $fileId): bool
		{
		try
			{
			$this->seenFile($fileId);

			return true;
			}
		catch (NotFound)
			{
			return false;
			}
		}

	/**
	 * The originals rule (section 7, P-1). The person asking is the one
	 * whose project rights apply (acting for Anna, Anna). Tools may.
	 */
	private function mayGetOriginal(int $authorId, int $projectId): bool
		{
		if ($this->guard instanceof ToolAccess)
			{
			return true;
			}

		$me = $this->subjectId();

		if ($me === null)
			{
			return false;
			}

		$responsible = $this->responsibleFor($authorId);

		if ($responsible !== [])
			{
			return $me === $authorId || in_array($me, $responsible, true);
			}

		$m = $this->engine->membership($me, $projectId);

		return $m !== null && $m['row']['state'] === 'member';
		}

	/** Why an original was refused, in the words of the rule that applied. */
	private function originalRefusal(int $authorId): string
		{
		return $this->responsibleFor($authorId) !== []
			? 'This is an original photo. Only the person it belongs to and the people responsible for them can download it.'
			: 'This is an original photo. Only ' . bfm_label('member', true, true) . ' of this ' . bfm_label('project', false, true) . ' can download it.';
		}

	/** @return list<int> */
	private function responsibleFor(int $authorId): array
		{
		return $this->responsible[$authorId] ??= $this->links->responsiblePeople($authorId);
		}

	/** 409 while a version waits for the virus scanner (Q9 B). */
	private function ready(array $v): void
		{
		if ($v['scanState'] === 'pending')
			{
			throw new Conflict('This file is still being checked for viruses. Try again in a few minutes.'); // word: a computer file
			}
		}

	/**
	 * A stored file as a FileSend. A row with no file on disk is a fault
	 * (logged with a reference, 500), not something the person did.
	 */
	private function sendable(int $storedId, string $type, string $name, bool $inline, int $projectId): FileSend
		{
		$s = $this->stored->find($storedId);

		if ($s === null)
			{
			throw new \RuntimeException("Stored file {$storedId} has no row in this account."); // word: for developers
			}

		$path = $this->storage->path($this->stored->accountId(), $s['name']);

		if (!is_file($path))
			{
			throw new \RuntimeException("Stored file {$storedId} ({$s['name']}) is missing from disk."); // word: for developers
			}

		return new FileSend(
			path: $path,
			size: (int) filesize($path),
			type: $type,
			name: $name,
			inline: $inline,
			etag: '"' . substr(bin2hex($s['sha256']), 0, 40) . '"',
			projectId: $projectId,
			);
		}

	/** The thing's handle; 404 unless the person may see it and files in its project. */
	private function seenTarget(string $kind, int $thingId): FileThing
		{
		$t = $this->target($kind, $thingId);

		if (!$this->maySeeFiles($t->projectId))
			{
			throw new NotFound();
			}

		return $t;
		}

	/** The thing's handle, seen; its files not checked. */
	private function target(string $kind, int $thingId): FileThing
		{
		return $kind === FileStore::FREE_STANDING ? $this->projectThing($thingId) : $this->kinds->resolve($kind, $thingId);
		}

	/** A project's Files page as a thing; 404 for a project unseen or in the bin. */
	private function projectThing(int $projectId): FileThing
		{
		$tree = $this->engine->projects();

		if (!isset($tree[$projectId]) || ProjectTree::firstWith($tree, $projectId, 'deletedAt') !== null)
			{
			throw new NotFound();
			}

		if (!$this->guard instanceof ToolAccess && !$this->guard->can('project.view', $projectId))
			{
			throw new NotFound();
			}

		$arch   = ProjectTree::firstWith($tree, $projectId, 'archivedAt');
		$locked = null;

		if ($arch !== null)
			{
			$locked = $arch === $projectId
				? 'This ' . bfm_label('project', false, true) . ' is archived. Unarchive it to change its ' . bfm_label('file', true, true) . '.'
				: 'This ' . bfm_label('project', false, true) . " is archived with \"{$tree[$arch]['name']}\". Unarchive that to change its " . bfm_label('file', true, true) . '.';
			}

		return new FileThing(kind: FileStore::FREE_STANDING, id: $projectId, projectId: $projectId, title: (string) $tree[$projectId]['name'], lockedReason: $locked);
		}

	/**
	 * 404 unless the folder is in this project and neither it nor any
	 * folder above it is in the bin (what is inside a binned folder is
	 * hidden through it, section 2).
	 */
	private function seenFolder(int $projectId, int $folderId): void
		{
		$trail = $this->folders->trail($folderId);
		$last  = $trail === [] ? null : $trail[count($trail) - 1];

		if ($last === null || $last['id'] !== $folderId || $last['projectId'] !== $projectId)
			{
			throw new NotFound();
			}

		foreach ($trail as $f)
			{
			if ($f['deletedAt'] !== null)
				{
				throw new NotFound();
				}
			}
		}

	/** Refuses adding here: archived (plain words), or no "Upload files" (403). */
	private function mayAdd(FileThing $t): void
		{
		if ($t->lockedReason !== null)
			{
			throw new FileRefused($t->lockedReason);
			}

		if (!$this->can('file.own', $t->projectId))
			{
			throw new Forbidden('You do not have permission to do that here.');
			}
		}

	/** @param list<UploadSource> $uploads */
	private function mustHave(array $uploads): void
		{
		if ($uploads === [])
			{
			throw new FileRefused('Choose a file to upload.', ['files' => 'Choose a file to upload.']); // word: a computer file
			}

		if (count($uploads) > self::MAX_PER_UPLOAD)
			{
			$msg = 'At most ' . self::MAX_PER_UPLOAD . ' files at once (this is ' . count($uploads) . ').'; // word: computer files
			throw new FileRefused($msg, ['files' => $msg]);
			}

		foreach ($uploads as $u)
			{
			if (!$u instanceof UploadSource)
				{
				throw new \LogicException('Uploads come as UploadSource.');
				}
			}
		}

	/**
	 * The largest file this site takes, in bytes: the Files setting, capped
	 * by PHP's own upload limit. For other uploads that hold to it (M2 Part 6
	 * step 6b: an import of questions takes the lower of this and 5 MB).
	 */
	public function maxUploadBytes(): int
		{
		return $this->saver->maxBytes();
		}

	/** What the upload form states (Q11 A): the largest file and picture this site takes. */
	private function limits(): array
		{
		$max = $this->saver->maxBytes();

		return ['maxBytes' => $max, 'maxWords' => FileLimits::words($max), 'maxPixels' => FileLimits::maxPixels()];
		}

	private function maySeeFiles(int $projectId): bool
		{
		return $this->guard instanceof ToolAccess
			|| ($this->guard->can('project.view', $projectId) && $this->guard->can('file.view', $projectId));
		}

	/** The person typing, when they are not the author (acting for someone); else null. */
	private function writtenBy(int $authorId): ?int
		{
		$actor = $this->actorId();

		return $actor !== null && $actor !== $authorId ? $actor : null;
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
	}
