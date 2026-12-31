<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

/**
 * The logged-in user, as pages see it.
 *
 * A plain read-only value. It holds no password hash, no session token and no
 * CSRF secret: it is what Deps::user() hands to page functions and what
 * templates may print, so nothing in it may be a credential.
 *
 * isOwner is for display only (B3). Nothing checks it to decide what
 * someone may do: that goes through Deps::permissions().
 *
 * mustChangePassword (C8 Q3 A, P-4 A): someone else set the password and
 * asked them to choose their own; RequireLogin sends every page but the
 * password page there until they do.
 *
 * look (M3 Part 3 step 3d, Q4 A): 'light', 'dark', 'device' for Same as my
 * device, or null for someone who has not chosen (LOOK Part 6b). layout.tpl
 * prints the first two as data-bs-theme; always the logged-in person's own,
 * also while acting for someone.
 */
final class CurrentUser
	{
	public function __construct(
		public readonly int $id,
		public readonly string $loginName,
		public readonly string $displayName,
		public readonly bool $isOwner,
		public readonly ?string $timezone,
		public readonly bool $mustChangePassword = false,
		public readonly ?string $look = null,
	)
		{
		}
	}
