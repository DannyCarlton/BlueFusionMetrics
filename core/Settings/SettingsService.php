<?php
declare(strict_types=1);

namespace Bfm\Core\Settings;

use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Log\LogRetention;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\RoleRefused;
use Bfm\Core\Permissions\ToolAccess;

/**
 * The site settings page (C1 P-2 B: one setting so far; C8 adds the rest).
 * What pages get as Deps::settings().
 *
 * Reading the list and changing a value both need settings.manage (site).
 * A value that breaks its rule is refused with plain words; every change is
 * logged with before and after, in the same transaction.
 *
 * C5 P-3 B: lowering "Keep the log for (days)" (or setting it from 0, keep
 * everything) when that would remove any entry throws SettingNeedsConfirm
 * with the count and dates, and saves nothing, until set() is called again
 * with $confirmed equal to the value. Raising it never asks: it removes
 * nothing the old value would not have.
 *
 * C8: on/off settings ('bool', 0 or 1); setMany() for a tab that saves
 * several at once (Logins): every value checked before any is saved, then
 * one transaction with one log row per change.
 */
final class SettingsService
	{
	public function __construct(
		private readonly Permissions|ToolAccess $guard,
		private readonly Settings $settings,
		private readonly SettingsStore $store,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
		private readonly ?LogRetention $retention = null,
		private readonly ?TenantContext $tenant = null,
	)
		{
		}

	/**
	 * Every setting with its current value, for the page.
	 *
	 * @return list<array{key:string, type:string, label:string, help:string, value:int, min:int, max:int, default:int}>
	 */
	public function all(): array
		{
		$this->authorize();

		$out = [];

		foreach (Settings::DEFINITIONS as $key => [$type, $min, $max, $default, $label, $help])
			{
			$out[] = [
				'key'     => $key,
				'type'    => $type,
				'label'   => $label,
				'help'    => $help,
				'value'   => $this->settings->int($key),
				'min'     => $min,
				'max'     => $max,
				'default' => $default,
				];
			}

		return $out;
		}

	/**
	 * @param ?int $confirmed the value the person confirmed after SettingNeedsConfirm
	 * @return bool false when the value is unchanged
	 * @throws RoleRefused when the value breaks the setting's rule
	 * @throws SettingNeedsConfirm when the change would remove log entries (P-3 B)
	 */
	public function set(string $key, string $raw, ?int $confirmed = null): bool
		{
		$this->authorize();

		$def   = Settings::definition($key);
		$value = Settings::check($key, $raw);

		if ($value === null)
			{
			throw new RoleRefused(self::ruleText($key));
			}

		$before = $this->settings->int($key);

		if ($before === $value)
			{
			return false;
			}

		if ($key === 'log.keep_days' && $value > 0 && ($before === 0 || $value < $before) && $confirmed !== $value)
			{
			if ($this->retention === null || $this->tenant === null)
				{
				// Never save a cut that was not counted first.
				throw new \LogicException('SettingsService was built without LogRetention; it cannot ask before lowering log.keep_days.');
				}

			$p = $this->retention->preview($this->tenant->accountId(), $value);

			if ($p['count'] > 0)
				{
				throw new SettingNeedsConfirm($key, $value, $p['count'], $p['oldest'], $p['newest']);
				}
			}

		$this->transaction->run(function () use ($key, $value, $before): void
			{
			$this->store->set($key, (string) $value, $this->guard instanceof Permissions ? $this->actor() : null);
			$log = $this->guard instanceof ToolAccess ? $this->log->withLabel($this->guard->label) : $this->log;
			$log->record('setting.changed', 'setting', null, null, ['setting' => $key, 'from' => $before, 'to' => $value]);
			});

		$this->settings->forget();

		return true;
		}

	/**
	 * Saves several settings together (C8 Logins tab). Every value is
	 * checked first; any that breaks its rule refuses the lot, naming each.
	 * Then one transaction: a log row per changed value. log.keep_days is
	 * not taken here (it may need its count confirmed: set()).
	 *
	 * @param array<string,string> $typed setting key => what was typed
	 * @return list<string> the keys that changed
	 * @throws SettingsRefused
	 */
	public function setMany(array $typed): array
		{
		$this->authorize();

		$values = [];
		$fields = [];

		foreach ($typed as $key => $raw)
			{
			if ($key === 'log.keep_days')
				{
				throw new \LogicException('log.keep_days is saved with set(), which asks before removing entries.');
				}

			Settings::definition($key);
			$value = Settings::check($key, (string) $raw);

			if ($value === null)
				{
				$fields[$key] = self::ruleText($key);
				continue;
				}

			$values[$key] = $value;
			}

		if ($fields !== [])
			{
			throw new SettingsRefused(
				count($fields) === 1 ? 'One value needs fixing. Nothing was saved.' : count($fields) . ' values need fixing. Nothing was saved.',
				$fields,
				);
			}

		$changes = [];

		foreach ($values as $key => $value)
			{
			$before = $this->settings->int($key);

			if ($before !== $value)
				{
				$changes[$key] = [$before, $value];
				}
			}

		if ($changes === [])
			{
			return [];
			}

		$this->transaction->run(function () use ($changes): void
			{
			$log = $this->guard instanceof ToolAccess ? $this->log->withLabel($this->guard->label) : $this->log;

			foreach ($changes as $key => [$before, $value])
				{
				$this->store->set($key, (string) $value, $this->actor());
				$log->record('setting.changed', 'setting', null, null, ['setting' => $key, 'from' => $before, 'to' => $value]);
				}
			});

		$this->settings->forget();

		return array_keys($changes);
		}

	/** What a setting may hold, in words, for a refusal. */
	public static function ruleText(string $key): string
		{
		$def = Settings::definition($key);

		return $def[0] === 'bool'
			? "{$def[4]}: on or off."
			: "{$def[4]}: a whole number from {$def[1]} to {$def[2]}.";
		}

	private function authorize(): void
		{
		if ($this->guard instanceof Permissions)
			{
			$this->guard->require('settings.manage');
			}
		}

	private function actor(): ?int
		{
		return $this->guard instanceof Permissions ? $this->guard->actorId() : null;
		}
	}
