<?php
declare(strict_types=1);

namespace Bfm\Core\Notify;

use Bfm\Core\Permissions\PermissionEngine;

/**
 * What the mail jobs need for one account, made fresh for it (as the
 * notify job's permission engine, section 3): the engine (so a change in
 * permissions is seen at the next run), the line drawer and the mailer,
 * all bound to that account. Built by the factory in core/services.php.
 *
 * Machinery: never on Deps.
 */
final class NotifyAccount
	{
	public function __construct(
		public readonly int $accountId,
		public readonly PermissionEngine $engine,
		public readonly NotifyLines $lines,
		public readonly NotifyMail $mail,
	)
		{
		}

	/** Whether $userId holds every permission in $perms in $projectId (and the project is there). */
	public function sees(int $userId, array $perms, int $projectId): bool
		{
		if (!isset($this->engine->projects()[$projectId]))
			{
			return false;
			}

		foreach ($perms as $p)
			{
			if (!$this->engine->allows($userId, $p, $projectId))
				{
				return false;
				}
			}

		return true;
		}
	}
