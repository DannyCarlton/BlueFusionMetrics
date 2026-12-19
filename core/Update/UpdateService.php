<?php
declare(strict_types=1);

namespace Bfm\Core\Update;

use Bfm\Core\Auth\CredentialStore;
use Bfm\Core\Auth\LoginThrottle;
use Bfm\Core\Auth\OwnPassword;
use Bfm\Core\Auth\SessionContext;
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
 *
 * install() needs the Owner's own password (a wrong one counts toward the
 * login lockout), writes one line to the Site log and closes the site; the
 * rest is UpdateRun's, from the next request on.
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
		private readonly UpdateStarter $starter,
		private readonly UpdateStore $known,
		private readonly SessionContext $session,
		private readonly LoginThrottle $throttle,
		private readonly CredentialStore $users,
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
	 *               last:?array{from:string, to:string, ok:bool, problem:?string, ended:int, backup:?string},
	 *               new:?array{version:string, released:string, notes:string, small:bool, whyNot:list<string>, byHand:list<string>, changed:list<string>}}
	 *              whyNot: this PHP or database cannot run it; byHand: it could, but this copy cannot replace its own files;
	 *              changed: shipped files someone changed here
	 */
	public function page(): array
		{
		$this->authorize();

		$me   = $this->guard->actorId();
		$new  = $this->checker->offered();
		$here = $this->checker->version();

		if ($new !== null)
			{
			$whyNot = $new->whyNot($here, PHP_VERSION, ($this->platform)()->version);
			// Only asked when there is something to install: it tries every part of the site.
			$byHand = $whyNot === [] ? $this->starter->whyNot($new->zipBytes) : [];
			}

		return $this->checker->lastCheck() + [
			'last'    => $this->known->lastUpdate(),
			'version' => $here,
			'newest'  => $this->checker->isNewest(),
			'on'      => $this->settings->bool('updates.check'),
			'zone'    => $me === null ? 'UTC' : $this->access->timezone($me),
			'new'     => $new === null ? null : [
				'version'  => $new->version,
				'released' => $new->released,
				'notes'    => $new->notes,
				'small'    => $new->isSmallFixFor($here),
				'whyNot'   => $whyNot,
				'byHand'   => $byHand,
				'changed'  => $whyNot === [] && $byHand === [] ? $this->starter->changedByHand() : [],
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

	/**
	 * Begins the update to $version, the one the page showed. Returns the
	 * token for UpdateScreen::COOKIE.
	 *
	 * @throws UpdateRefused with why in plain words; its code is 1 when it was the password
	 */
	public function install(string $version, string $password, ?string $clientIp): string
		{
		$this->authorize();

		$new  = $this->checker->offered();
		$here = $this->checker->version();

		if ($new === null || $new->version !== $version)
			{
			throw new UpdateRefused('That is not the newest version any more. Look at what is new below, then install it.');
			}

		$me      = $this->session->user();
		$problem = $me === null ? 'Log in again.' : OwnPassword::problem($this->throttle, $this->users, (int) $me->id, (string) $me->loginName, $password, $clientIp);

		if ($problem !== null)
			{
			throw new UpdateRefused($problem, 1);
			}

		$why = $new->whyNot($here, PHP_VERSION, ($this->platform)()->version) ?: $this->starter->whyNot($new->zipBytes);

		if ($why !== [])
			{
			throw new UpdateRefused(implode(' ', $why));
			}

		// Before the site closes: the backup then holds this line, and an update that is undone keeps it.
		$this->log->record('site.update_begun', 'setting', null, null, ['from' => $here, 'to' => $new->version], name: $new->version);

		return $this->starter->start($new, $here);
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
