<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Db\Transaction;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Settings\SettingsRefused;
use Bfm\Core\Settings\SettingsStore;

/**
 * The Module settings tab (M1 Part 6 step 13, P6-Q2 A): each module that is
 * on for this account, with its settings from module.json, for people with
 * settings.manage. What pages get as Deps::moduleSettings().
 *
 * The same people and the same rules as core's settings (SettingsService):
 *   - reading the tab and saving both need settings.manage (403 otherwise)
 *   - every value is checked against its module.json rule first
 *     (ModuleManifest::check); one that breaks it refuses the lot, naming
 *     each, and nothing is saved
 *   - then one transaction: the settings row (the same table as core's,
 *     under the module's own name, osh_pass_mark) and one 'setting.changed'
 *     log row per changed value, with the module's id
 *
 * Only modules drawn for this account are listed or saved. A module that
 * is off keeps its stored values (nothing is deleted, Q4 A) and is not
 * listed; a posted name of a module that is not drawn is ignored, not an
 * error (it may have been switched off since the page was drawn).
 *
 * Which values a sheet reads is ModuleRegistry::drawn()'s answer: the
 * stored value when it passes the same check, else the default.
 */
final class ModuleSettingsService
	{
	public function __construct(
		private readonly Permissions $guard,
		private readonly ModuleRegistry $modules,
		private readonly SettingsStore $store,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
	)
		{
		}

	/**
	 * Whether any module drawn for this account has a setting: the tab is
	 * shown only then (to people with settings.manage). Asks nobody's
	 * permission: it says nothing about the values.
	 */
	public function any(): bool
		{
		foreach ($this->modules->drawnManifests() as $manifest)
			{
			if ($manifest['settings'] !== [])
				{
				return true;
				}
			}

		return false;
		}

	/**
	 * Each drawn module with settings, in drawn order, with each setting's
	 * rule and the value in use.
	 *
	 * @return list<array{id:string, name:string, settings:list<array<string,mixed>>}>
	 */
	public function sections(): array
		{
		$this->guard->require('settings.manage');

		$values = $this->values();
		$out    = [];

		foreach ($this->modules->drawnManifests() as $id => $manifest)
			{
			if ($manifest['settings'] === [])
				{
				continue;
				}

			$rows = [];

			foreach ($manifest['settings'] as $name => $s)
				{
				$rows[] = $s + ['name' => (string) $name, 'value' => $values[$name] ?? ModuleManifest::value($s)];
				}

			$out[] = ['id' => (string) $id, 'name' => (string) $manifest['name'], 'settings' => $rows];
			}

		return $out;
		}

	/**
	 * Saves what was typed. Every value is checked first; any that breaks its
	 * rule refuses the lot, naming each. Then one transaction, one log row per
	 * changed value.
	 *
	 * @param array<string,string> $typed setting name => what was typed
	 * @return list<string> the names that changed
	 * @throws SettingsRefused
	 */
	public function save(array $typed): array
		{
		$this->guard->require('settings.manage');

		$defs = [];

		foreach ($this->modules->drawnManifests() as $id => $manifest)
			{
			foreach ($manifest['settings'] as $name => $s)
				{
				$defs[(string) $name] = ['module' => (string) $id, 'setting' => $s];
				}
			}

		$values = [];
		$fields = [];

		foreach ($typed as $name => $raw)
			{
			$name = (string) $name;

			if (!isset($defs[$name]))
				{
				continue;
				}

			$value = ModuleManifest::check($defs[$name]['setting'], (string) $raw);

			if ($value === null)
				{
				$fields[$name] = ModuleManifest::ruleText($defs[$name]['setting']);
				continue;
				}

			$values[$name] = $value;
			}

		if ($fields !== [])
			{
			throw new SettingsRefused(
				count($fields) === 1 ? 'One value needs fixing. Nothing was saved.' : count($fields) . ' values need fixing. Nothing was saved.',
				$fields,
				);
			}

		$current = $this->values();
		$changes = [];

		foreach ($values as $name => $value)
			{
			$before = $current[$name] ?? ModuleManifest::value($defs[$name]['setting']);

			if ($before !== $value)
				{
				$changes[$name] = [$before, $value];
				}
			}

		if ($changes === [])
			{
			return [];
			}

		$this->transaction->run(function () use ($changes, $defs): void
			{
			foreach ($changes as $name => [$before, $value])
				{
				$this->store->set($name, ModuleManifest::stored($value), $this->guard->actorId());
				$this->log->record('setting.changed', 'setting', null, null, [
					'setting' => $name,
					'module'  => $defs[$name]['module'],
					'from'    => $before,
					'to'      => $value,
					]);
				}
			});

		$this->modules->forget();

		return array_keys($changes);
		}

	/**
	 * The values in use for every drawn module's settings, name => value.
	 *
	 * @return array<string,int|string>
	 */
	private function values(): array
		{
		$out = [];

		foreach ($this->modules->drawn() as $entry)
			{
			foreach ($entry['settings'] as $name => $value)
				{
				$out[(string) $name] = $value;
				}
			}

		return $out;
		}
	}
