<?php
declare(strict_types=1);

namespace Bfm\Core\Modules\Import;

use Bfm\Core\Cron\Job;

/**
 * Question files read for "Import questions" and never confirmed, deleted
 * once their hour is up (M2 Part 6 step 6c, the "Done either way" of
 * M2-P6-QUESTIONS-PROPOSED.md): ImportStore::sweep() from BFM Cron, hourly,
 * as well as each time a file is kept. The site's own folder
 * (storage/imports/), so no account and no person is asked.
 */
final class ImportSweepJob implements Job
	{
	public function __construct(private readonly ImportStore $store)
		{
		}

	public function name(): string
		{
		return 'modules.imports';
		}

	public function everySeconds(): int
		{
		return 3600;
		}

	public function run(int $budgetSeconds): string
		{
		$gone = $this->store->sweep();

		return $gone === 0 ? 'No old question files.' : 'Deleted ' . $gone . ' old question file' . ($gone === 1 ? '' : 's')
			. ' nobody confirmed.'; // word: a computer file
		}
	}
