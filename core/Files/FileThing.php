<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

/**
 * The "thing handle" for files (C4-BUILDPLAN.md section 5): what
 * FileService needs to know about one thing files hang on, as seen by the
 * person making the request. The twin of Comments\CommentThing.
 *
 * Made only by the thing's own service: ItemService::fileThing() ('item'),
 * CommentService::fileThing() ('comment'), FileService itself for a
 * project's Files page ('project', free-standing files), and later a
 * module's own. Reached through FileKinds::resolve(), which that service
 * registered. The service has already answered 404 for a thing the person
 * may not see, or one in the bin.
 *
 * FileService never takes one of these from a caller: pages name a kind
 * and an id, and the registry makes the handle.
 */
final class FileThing
	{
	public function __construct(
		/** 'item', 'comment', 'project' (free-standing), later module kinds. */
		public readonly string $kind,
		/** The thing's id; for 'project', the project's. */
		public readonly int $id,
		public readonly int $projectId,
		/** For log rows and "attached to" lists: the item's or the commented thing's title, the project's name. */
		public readonly string $title,
		/**
		 * Null when files may be added and changed here; else why not, in
		 * plain words (the project is archived, C1 rule 9).
		 */
		public readonly ?string $lockedReason,
		/** For a comment: the kind and id of the thing it is on ('item', 42), for "attached to" links. */
		public readonly ?string $onKind = null,
		public readonly ?int $onId = null,
		/**
		 * M2 Part 2 step 2f (M2-Q6 A): asked before any of the thing's files is
		 * sent (download(), thumb()); false answers 404. A module row's: its own
		 * page, drawn now for the person, places {part files} (for a comment on
		 * one, {part comments}). Null: nothing more to ask (core's things).
		 *
		 * @var (\Closure():bool)|null
		 */
		public readonly ?\Closure $mayBeSent = null,
	)
		{
		}
	}
