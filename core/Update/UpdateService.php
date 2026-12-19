<?php
declare(strict_types=1);

namespace Bfm\Core\Update;

use Bfm\Core\Db\Platform;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Settings\Settings;
use Bfm\Core\Settings\SettingsStore;

/**
 * Access > Updates, and the box on the Projects page (UPD Part 2; UPD-Q1 A).
 * What pages get as Deps::updates().
 *
 * One copy of the code serves every account, so this is for the people who
 * may change that code: an Owner of the first account, not acting for anyone
 * (the Modules page's own rule, ModuleAdminService::mayUse()). Every method
 * answers 404 to anyone else, but offer(), which answers null.
 *
 * The switch is the first account's setting updates.check; changing it is
 * logged as any setting is.
 */
final class UpdateService
	{
	/**
	 * @param \Closure():bool     $mayUse   whether the person making the request may
	 * @param \Closure():Platform $platform the database's version, asked only on the page
	 */
	public function __construct(
		private readonly \Closure $mayUse,
		private readonly UpdateChecker $checker,
		private readonly \Closure $platform,
		private readonly Permissions $guard,
		private readonly UserAccessStore $access,
		private readonly Settings $settings,
		private readonly SettingsStore $store,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
	)
		{
		}

	/** The newer version's number for the Projects page's box, or null: none, switched off, or not this person's to see. */
	public function offer(): ?string
		{
		return ($this->mayUse)() && $this->settings->bool('updates.check') ? $this->checker->offered()?->version : null;
		}

	/**
	 * @return array{version:string, newest:bool, on:bool, at:?int, good:?int, problem:?string, zone:string,
	 *               new:?array{version:string, released:string, notes:string, small:bool, whyNot:list<string>}}
	 */
	public function page(): array
		{
		$this->authorize();

		$me   = $this->guard->actorId();
		$new  = $this->checker->offered();
		$here = $this->checker->version();

		return $this->checker->lastCheck() + [
			'version' => $here,
			'newest'  => $this->checker->isNewest(),
			'on'      => $this->settings->bool('updates.check'),
			'zone'    => $me === null ? 'UTC' : $this->access->timezone($me),
			'new'     => $new === null ? null : [
				'version'  => $new->version,
				'released' => $new->released,
				'notes'    => $new->notes,
				'small'    => $new->isSmallFixFor($here),
				'whyNot'   => $new->whyNot($here, PHP_VERSION, ($this->platform)()->version),
				],
			];
		}

	/** Check now, switched on or not: the Owner asked. True when it got an answer; why not is on the page (lastCheck). */
	public function checkNow(): bool
		{
		$this->authorize();

		try
			{
			$this->checker->look();

			return true;
			}
		catch (UpdateRefused)
			{
			return false;
			}
		}

	/** The switch. False when nothing changed. */
	public function setOn(bool $on): bool
		{
		$this->authorize();

		$before = $this->settings->bool('updates.check');

		if ($before === $on)
			{
			return false;
			}

		$this->transaction->run(function () use ($on, $before): void
			{
			$this->store->set('updates.check', $on ? '1' : '0', $this->guard->actorId());
			$this->log->record('setting.changed', 'setting', null, null, ['setting' => 'updates.check', 'from' => (int) $before, 'to' => (int) $on]);
			});

		$this->settings->forget();

		return true;
		}

	private function authorize(): void
		{
		if (!($this->mayUse)())
			{
			throw new NotFound();
			}
		}
	}
