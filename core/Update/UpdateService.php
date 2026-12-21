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
 * The switches are the first account's settings updates.check and, since
 * Part 6, updates.auto (small fixes by themselves, off to start); changing
 * either is logged as any setting is.
 *
 * install() needs the Owner's own password (a wrong one counts toward the
 * login lockout; goBack() too), writes one line to the Site log and closes the site; the
 * rest is UpdateRun's, from the next request on.
 */
final class UpdateService
	{
	/**
	 * @param \Closure():bool     $mayUse   whether the person making the request may
	 * @param \Closure():Platform $platform the database's version, asked only on the page
	 * @param \Closure():int      $size     the bytes the site's tables take, asked only when there is something to install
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
		private readonly \Closure $size,
	)
		{
		}

	/** The newer version's number for the Projects page's box, or null: none, switched off, or not this person's to see. */
	public function offer(): ?string
		{
		return ($this->mayUse)() && $this->settings->bool('updates.check') ? $this->checker->offered()?->version : null;
		}

	/**
	 * @return array{version:string, newest:bool, on:bool, auto:bool, at:?int, good:?int, problem:?string, zone:string,
	 *               last:?array{from:string, to:string, ok:bool, undo:bool, auto:bool, problem:?string, ended:int, backup:?string},
	 *               back:?array{name:string, from:string, when:int},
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
			$byHand = $whyNot === [] ? $this->starter->whyNot($new->zipBytes, ($this->size)()) : [];
			}

		return $this->checker->lastCheck() + [
			'last'    => $this->known->lastUpdate(),
			'back'    => $this->starter->wayBack($here),
			'version' => $here,
			'newest'  => $this->checker->isNewest(),
			'on'      => $this->settings->bool('updates.check'),
			'auto'    => $this->settings->bool('updates.auto'),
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

		$this->password($password, $clientIp);
		$why = $new->whyNot($here, PHP_VERSION, ($this->platform)()->version) ?: $this->starter->whyNot($new->zipBytes, ($this->size)());

		if ($why !== [])
			{
			throw new UpdateRefused(implode(' ', $why));
			}

		// Before the site closes: the backup then holds this line, and an update that is undone keeps it.
		$this->log->record('site.update_begun', 'setting', null, null, ['from' => $here, 'to' => $new->version], name: $new->version);

		return $this->starter->start($new, $here);
		}

	/**
	 * Begins putting back the backup the last update made. Returns the token
	 * for UpdateScreen::COOKIE. No line in the Site log: the log goes back
	 * with the rest; the Updates page says it (last.json).
	 *
	 * @throws UpdateRefused as install()
	 */
	public function goBack(string $to, string $password, ?string $clientIp): string
		{
		$this->authorize();

		$here = $this->checker->version();

		if (($this->starter->wayBack($here)['from'] ?? null) !== $to)
			{
			throw new UpdateRefused('That backup is not there any more.');
			}

		$this->password($password, $clientIp);

		if (($why = $this->starter->whyNot(0, ($this->size)())) !== [])
			{
			throw new UpdateRefused(implode(' ', $why));
			}

		return $this->starter->back($here);
		}

	/** @throws UpdateRefused code 1 */
	private function password(string $password, ?string $clientIp): void
		{
		$me      = $this->session->user();
		$problem = $me === null ? 'Log in again.' : OwnPassword::problem($this->throttle, $this->users, (int) $me->id, (string) $me->loginName, $password, $clientIp);

		if ($problem !== null)
			{
			throw new UpdateRefused($problem, 1);
			}
		}

	/**
	 * The two switches: look once a day ($check), install small fixes by
	 * themselves ($auto). Returns the settings that changed, each logged.
	 *
	 * @return list<string>
	 */
	public function setSwitches(bool $check, bool $auto): array
		{
		$this->authorize();

		$changed = array_keys(array_filter(['updates.check' => $check, 'updates.auto' => $auto], fn (bool $v, string $key): bool => $this->settings->bool($key) !== $v, ARRAY_FILTER_USE_BOTH));

		if ($changed === [])
			{
			return [];
			}

		$this->transaction->run(function () use ($changed, $check, $auto): void
			{
			foreach ($changed as $key)
				{
				$on = $key === 'updates.check' ? $check : $auto;
				$this->store->set($key, $on ? '1' : '0', $this->guard->actorId());
				$this->log->record('setting.changed', 'setting', null, null, ['setting' => $key, 'from' => (int) !$on, 'to' => (int) $on]);
				}
			});

		$this->settings->forget();

		return $changed;
		}

	private function authorize(): void
		{
		if (!($this->mayUse)())
			{
			throw new NotFound();
			}
		}
	}
