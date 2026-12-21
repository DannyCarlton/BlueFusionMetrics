<?php
declare(strict_types=1);

namespace Bfm\Core\Update;

/**
 * Small fixes installed by themselves (UPD Part 6; UPD-Q1 A): when the first
 * account's setting updates.auto is on, a version whose third number alone
 * went up (1.2.1 after 1.2.0) is installed at night without waiting for an
 * Owner, and the Owners get an email afterwards. Off to start.
 *
 * UpdateJob asks it once an hour:
 *
 *   report()   an update this job began has ended: mail the Owners once,
 *              whether it worked or not, and whatever the switch says now
 *   install()  the switch on, a small fix offered, the site's own night
 *              (NIGHT_FROM to NIGHT_TO in the first account's time zone),
 *              and nothing in the way: the Site log's line, then
 *              UpdateStarter::start(..., auto: true), which closes the site.
 *              From there it is the same update as an Owner's, moved on by
 *              the server's cron (bin/cron.php), by BFM Cron's call from a
 *              page left open, or by anyone's waiting page (UpdateScreen).
 *
 * It does not install by itself, and mails the Owners once for that version,
 * when the update would need anything an Owner should see first: this PHP or
 * database cannot run it, the site cannot replace its own files, or someone
 * changed some of them by hand. It never tries again a version that failed
 * here, nor one the site went back from: those wait for an Owner.
 *
 * What it remembers is storage/updates/auto.json (UpdateStore), not the
 * database: a database put back must not make it mail twice.
 */
final class UpdateAuto
	{
	/** The Site log's actor (FeedService draws it "The nightly update"). */
	public const LABEL = 'update job';

	/** From 1:00 to 4:59 at night, the site's own time. */
	public const NIGHT_FROM = 1;
	public const NIGHT_TO   = 5;

	/**
	 * @param \Closure():bool $on            the first account's updates.auto
	 * @param \Closure():string $zone        the first account's time zone
	 * @param \Closure():array{mariadb:string, database:int} $site
	 *                                       the database's version and the bytes its tables take; asked only when there is something to install
	 * @param \Closure(string, string):void $begun
	 *                                       writes the Site log's line (from, to), before the site closes
	 * @param \Closure(string, array<string,mixed>):int $mail
	 *                                       mails each Owner (template, data); returns how many it queued
	 * @param ?\Closure():int $clock         a test's
	 */
	public function __construct(
		private readonly UpdateChecker $checker,
		private readonly UpdateStarter $starter,
		private readonly UpdateStore $store,
		private readonly \Closure $on,
		private readonly \Closure $zone,
		private readonly \Closure $site,
		private readonly \Closure $begun,
		private readonly \Closure $mail,
		private readonly ?\Closure $clock = null,
		private readonly string $php = PHP_VERSION,
	)
		{
		}

	/**
	 * Who is mailed: each active Owner of the account with a confirmed
	 * contact address.
	 *
	 * @return list<array{name:string, address:string}>
	 */
	public static function owners(\PDO $pdo, int $accountId): array
		{
		$s = $pdo->prepare('SELECT `display_name`, `contact_email` FROM `users` WHERE `account_id` = :a AND `is_owner` = 1 AND `is_active` = 1'
			. ' AND `contact_email` IS NOT NULL AND `contact_verified_at` IS NOT NULL ORDER BY `id`');
		$s->execute(['a' => $accountId]);

		return array_map(static fn (array $r): array => ['name' => (string) $r['display_name'], 'address' => (string) $r['contact_email']], $s->fetchAll(\PDO::FETCH_ASSOC));
		}

	/** Whether $unix is the night in $zone. An unknown zone is UTC. */
	public static function isNight(int $unix, string $zone): bool
		{
		try
			{
			$tz = new \DateTimeZone($zone);
			}
		catch (\Exception)
			{
			$tz = new \DateTimeZone('UTC');
			}

		$hour = (int) (new \DateTimeImmutable('@' . $unix))->setTimezone($tz)->format('G');

		return $hour >= self::NIGHT_FROM && $hour < self::NIGHT_TO;
		}

	/**
	 * Mails the Owners about an update this job began, once it has ended.
	 * Null when there is nothing to tell.
	 */
	public function report(): ?string
		{
		$last = $this->store->lastUpdate();

		if ($last === null || !$last['auto'] || $last['undo'])
			{
			return null;
			}

		$state = $this->store->autoState();

		if ($state['reported'] === $last['ended'])
			{
			return null;
			}

		// Kept first: a mail sent twice is worse than the Updates page alone saying it, and a folder that
		// cannot be written would otherwise mail every hour.
		$this->store->saveAutoState(['reported' => $last['ended']] + $state);
		$n = ($this->mail)('mail/update-done', [
			'ok'      => $last['ok'],
			'from'    => $last['from'],
			'to'      => $last['to'],
			'problem' => $last['problem'],
			'when'    => $this->when($last['ended']),
			]);

		return ($last['ok'] ? "Installed {$last['to']} by itself" : "{$last['to']} did not install by itself") . "; {$n} Owner" . ($n === 1 ? '' : 's') . ' told.';
		}

	/**
	 * Begins installing a small fix, when everything says it may. Null when
	 * the switch is off; otherwise what it did, in a sentence.
	 */
	public function install(): ?string
		{
		if (!($this->on)())
			{
			return null;
			}

		$new  = $this->checker->offered();
		$here = $this->checker->version();

		if ($new === null)
			{
			return 'Nothing to install by itself.';
			}

		if (!$new->isSmallFixFor($here))
			{
			return "{$new->version} is more than a small fix: it waits for an Owner.";
			}

		$last = $this->store->lastUpdate();

		if ($last !== null && !$last['ok'] && !$last['undo'] && $last['to'] === $new->version)
			{
			return "{$new->version} did not install here before: it waits for an Owner.";
			}

		if ($last !== null && $last['ok'] && $last['undo'] && $last['from'] === $new->version)
			{
			return "The site went back from {$new->version}: it waits for an Owner.";
			}

		if (!self::isNight($this->now(), ($this->zone)()))
			{
			return "{$new->version} waits for the night.";
			}

		$site = ($this->site)();
		$why  = $new->whyNot($here, $this->php, $site['mariadb']) ?: $this->starter->whyNot($new->zipBytes, $site['database']);

		if ($why === [] && ($changed = $this->starter->changedByHand()) !== [])
			{
			$why[] = 'Someone changed some of its files on this server (' . implode(', ', array_slice($changed, 0, 5)) . (count($changed) > 5 ? ', and ' . (count($changed) - 5) . ' more' : '')
				. '). An Owner should see that list before they are replaced.';
			}

		if ($why !== [])
			{
			$state = $this->store->autoState();

			if ($state['told'] !== $new->version)
				{
				$this->store->saveAutoState(['told' => $new->version] + $state);
				($this->mail)('mail/update-waiting', ['from' => $here, 'to' => $new->version, 'reasons' => $why]);
				}

			return "{$new->version} was not installed by itself: " . implode(' ', $why);
			}

		// Before the site closes, as when an Owner installs: the backup then holds this line.
		($this->begun)($here, $new->version);
		$this->starter->start($new, $here, true);

		return "Began installing {$new->version} by itself.";
		}

	private function when(int $unix): string
		{
		try
			{
			$tz = new \DateTimeZone(($this->zone)());
			}
		catch (\Exception)
			{
			$tz = new \DateTimeZone('UTC');
			}

		return (new \DateTimeImmutable('@' . $unix))->setTimezone($tz)->format('M j, Y g:i A T');
		}

	private function now(): int
		{
		return $this->clock === null ? time() : ($this->clock)();
		}
	}
