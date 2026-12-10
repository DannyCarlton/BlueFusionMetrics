<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Cron\Job;

/**
 * Module uploads nobody confirmed, deleted after 24 hours (M1 Part 5 step
 * 12, P5-Q2 A). Hourly. The site's own folder (storage/modules-incoming/),
 * so no account and no person is asked.
 */
final class ModuleIncomingJob implements Job
	{
	/** @param \Closure():int $sweep deletes uploads older than ModuleAdminService::INCOMING_HOURS; how many */
	public function __construct(private readonly \Closure $sweep)
		{
		}

	public function name(): string
		{
		return 'modules.incoming';
		}

	public function everySeconds(): int
		{
		return 3600;
		}

	public function run(int $budgetSeconds): string
		{
		$gone = (int) ($this->sweep)();

		return $gone === 0 ? 'No old module uploads.' : 'Deleted ' . $gone . ' module upload' . ($gone === 1 ? '' : 's') . ' nobody confirmed.';
		}
	}
