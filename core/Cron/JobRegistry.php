<?php
declare(strict_types=1);

namespace Bfm\Core\Cron;

use LogicException;

/**
 * The jobs BFM Cron knows, in the order they run.
 */
final class JobRegistry
	{
	/** @var array<string,Job> */
	private array $jobs = [];

	public function add(Job $job): void
		{
		$name = $job->name();

		if (preg_match('/\A[a-z][a-z0-9_.]*\z/', $name) !== 1 || strlen($name) > 50)
			{
			throw new LogicException("Cron job name \"{$name}\" must be lowercase letters, digits, \"_\" or \".\", at most 50 characters.");
			}

		if (isset($this->jobs[$name]))
			{
			throw new LogicException("Cron job \"{$name}\" is registered twice.");
			}

		if ($job->everySeconds() < 60)
			{
			throw new LogicException("Cron job \"{$name}\" must run at most once a minute (the sweep runs about once a minute).");
			}

		$this->jobs[$name] = $job;
		}

	/** @return list<Job> */
	public function all(): array
		{
		return array_values($this->jobs);
		}
	}
