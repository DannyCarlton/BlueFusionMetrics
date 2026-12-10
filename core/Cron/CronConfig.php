<?php
declare(strict_types=1);

namespace Bfm\Core\Cron;

use RuntimeException;

/**
 * The 'cron' block of config.php (B2 plan section 3, decisions H3 and I2).
 *
 *   'mode' => 'bfm'     BFM Cron: open pages call /cron/run in the background
 *                       (nothing to set up; the default)
 *   'mode' => 'server'  the server's own cron runs php bin/cron.php every
 *                       minute; /cron/run answers 404 and pages call nothing
 *
 * Either way, mail someone is waiting for is sent at once (I2a A).
 */
final class CronConfig
	{
	public const MODES = ['bfm', 'server'];

	private function __construct(public readonly string $mode)
		{
		}

	/**
	 * @param array<string,mixed> $config the whole loaded config.php
	 */
	public static function fromConfig(array $config): self
		{
		$cron = $config['cron'] ?? [];

		if (!is_array($cron))
			{
			throw new RuntimeException("config.php: 'cron' must be an array.");
			}

		$mode = $cron['mode'] ?? 'bfm';

		if (!in_array($mode, self::MODES, true))
			{
			throw new RuntimeException("config.php: 'cron' => 'mode' must be 'bfm' or 'server'.");
			}

		return new self($mode);
		}

	/** True when pages trigger the sweep (the layout loads cron.js). */
	public function pagesTrigger(): bool
		{
		return $this->mode === 'bfm';
		}
	}
