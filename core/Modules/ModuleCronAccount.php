<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Db\TenantContext;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\PermissionEngine;

/**
 * What BFM Cron's module jobs need for one account (M1 Part 11 step 21d):
 * ModuleReactionJob and ModuleCleanupJob work through every account in one
 * process, and every part of this is bound to that account alone, made
 * fresh for it (services.php 'modules.cronFor', as the notification jobs'
 * 'notify.accountFor'), so one account's modules, permissions or log never
 * reach another's.
 *
 *   tenant    bound to the account
 *   registry  the modules drawn for it (on, ready, unchanged files, needs met)
 *   engine    its permissions, its modules' included, for anyone on it
 *   log       its activity log, with no session: callers record through
 *             automatic() or withLabel()
 *
 * Machinery: never on Deps.
 */
final class ModuleCronAccount
	{
	public function __construct(
		public readonly int $accountId,
		public readonly TenantContext $tenant,
		public readonly ModuleRegistry $registry,
		public readonly PermissionEngine $engine,
		public readonly ActivityLog $log,
	)
		{
		if (!$tenant->isBound() || $tenant->accountId() !== $accountId)
			{
			throw new \LogicException('A module job\'s account parts must be bound to that account.');
			}
		}
	}
