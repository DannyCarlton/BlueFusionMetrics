<?php
declare(strict_types=1);

namespace Bfm\Core\Tags;

/**
 * The "thing handle" for tags (C5-BUILDPLAN.md section 4): what
 * TagService needs to know about one thing that carries tags, as seen by
 * the person making the request. The twin of CommentThing and FileThing.
 *
 * Made only by the thing's own service: ItemService::tagThing() ('item'),
 * DiscussionService::tagThing() ('discussion'), FileService::tagThing()
 * ('file', free-standing or attached), later a module's own. Reached
 * through TagKinds::resolve(), which that service registered. The service
 * has already answered 404 for a thing the person may not see, or one in
 * the bin.
 *
 * TagService never takes one of these from a caller: pages name a kind and
 * an id, and the registry makes the handle.
 */
final class TagThing
	{
	public function __construct(
		public readonly string $kind,
		public readonly int $id,
		public readonly int $projectId,
		/** For log rows: the item's or discussion's title, the file's name. */
		public readonly string $title,
		/**
		 * Null when its tags may be changed; else why not, in plain words
		 * (the project is archived, C1 rule 9).
		 */
		public readonly ?string $lockedReason,
	)
		{
		}
	}
