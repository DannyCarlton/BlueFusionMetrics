<?php
declare(strict_types=1);

namespace Bfm\Core\Permissions;

/**
 * Proof that a change is being made by a command-line tool (bin/), which
 * needs shell access to the server and so is trusted like the installer.
 *
 * RoleService and MembershipService take either Permissions (a web
 * request: every change is checked against the logged-in person) or this.
 * It cannot be made outside the command line, so a page holding a service
 * can never turn itself into a tool and skip the checks.
 */
final class ToolAccess
	{
	public function __construct(public readonly string $label)
		{
		if (PHP_SAPI !== 'cli')
			{
			throw new \LogicException('ToolAccess exists only on the command line.');
			}

		if (preg_match('/\A[A-Za-z0-9 ._\/-]{1,50}\z/', $label) !== 1)
			{
			throw new \InvalidArgumentException('A tool label is 1-50 plain characters.');
			}
		}
	}
