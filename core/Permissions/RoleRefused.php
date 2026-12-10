<?php
declare(strict_types=1);

namespace Bfm\Core\Permissions;

/**
 * A change to roles, Limits, members or links that the rules refuse (a
 * name taken, a role still held, the last Owner). The message is plain
 * words for the person who asked; pages and bin tools show it as it is.
 * A missing permission is not this: that is a 403 (Forbidden).
 */
final class RoleRefused extends \RuntimeException
	{
	}
