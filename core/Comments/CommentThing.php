<?php
declare(strict_types=1);

namespace Bfm\Core\Comments;

/**
 * The "thing handle" (C3-BUILDPLAN.md section 5): what CommentService
 * needs to know about one commentable thing, as seen by the person making
 * the request.
 *
 * Made only by the thing's own service (ItemService::commentThing(),
 * DiscussionService::commentThing(), C4's files, a module's own), reached
 * through CommentKinds::resolve(), which that service registered. That
 * service has already answered 404 for a thing the person may not see.
 *
 * CommentService never takes one of these from a caller: a page that
 * built its own (mayClose: true) would otherwise be believed. Pages name
 * a kind and an id; the registry makes the handle.
 */
final class CommentThing
	{
	public function __construct(
		public readonly string $kind,
		public readonly int $id,
		public readonly int $projectId,
		/** For log rows and lists ("Lesson 3", "Field trip Friday?"). */
		public readonly string $title,
		/** When comments were closed (Q9 B), or null. */
		public readonly ?string $closedAt,
		/** May this person close and reopen its comments (Q9 B). */
		public readonly bool $mayClose,
		/**
		 * Null when comments may be written and changed here; else why not,
		 * in plain words (the project is archived, C1 rule 9).
		 */
		public readonly ?string $lockedReason,
		/** A discussion's opening post (shown above the thread, never counted). */
		public readonly ?int $openingCommentId = null,
		/**
		 * M2 Part 2 step 2f (M2-Q6 A): whether files on its comments may be sent
		 * now, handed on to the comment's FileThing (FileThing::$mayBeSent). A
		 * module row's: its page, drawn now for the person, places {part
		 * comments}. Since step 3f (P3-Q1 A) it also holds the comments
		 * themselves at their own addresses (CommentService::loadComment).
		 * Null: nothing more to ask (core's things).
		 *
		 * @var (\Closure():bool)|null
		 */
		public readonly ?\Closure $filesMayBeSent = null,
	)
		{
		}
	}
