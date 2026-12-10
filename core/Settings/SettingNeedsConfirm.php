<?php
declare(strict_types=1);

namespace Bfm\Core\Settings;

/**
 * A setting change that would remove something, not yet confirmed (C5
 * P-3 B: lowering "Keep the log for (days)"). Carries what the page needs
 * to say so: how many entries would go, and their dates (UTC). Nothing was
 * saved. The change is made by calling SettingsService::set() again with
 * $confirmed equal to the value.
 */
final class SettingNeedsConfirm extends \RuntimeException
	{
	public function __construct(
		public readonly string $key,
		public readonly int $value,
		public readonly int $count,
		public readonly ?string $oldest,
		public readonly ?string $newest,
	)
		{
		parent::__construct(
			"Keeping the log for {$value} days removes {$count} log " . ($count === 1 ? 'entry' : 'entries')
			. ($oldest !== null ? " (from {$oldest} to {$newest} UTC)" : '')
			. '. Security entries are kept. Confirm to go ahead.'
		);
		}
	}
