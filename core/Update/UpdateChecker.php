<?php
declare(strict_types=1);

namespace Bfm\Core\Update;

/**
 * Asks whether there is a newer version, and keeps the answer (UPD Part 2;
 * UPD-Q2 A). For the whole site: one copy of the code serves every account.
 * It decides nothing about who may ask: UpdateJob asks once a day,
 * UpdateService when the Owner clicks Check now.
 *
 * The newest notice that came is the one kept, even when it names an older
 * version than the last: a release can be withdrawn. Nothing can be made to
 * go back by that, since only a version newer than the site's own is offered.
 */
final class UpdateChecker
	{
	/** A folder, so it works on a host without address rewriting; it passes on to the newest release's update.json. */
	public const ADDRESS = 'https://bluefusionmetrics.com/download/update/';

	/** The most a look takes. Check now's page says at 10 that it is taking longer than usual (form-send.js); the daily look has less, its sweep's time. */
	public const SECONDS = 20;

	/** @param ?\Closure():int $clock a test's */
	public function __construct(
		private readonly WebReader $web,
		private readonly UpdateStore $store,
		private readonly ReleaseKeys $keys,
		private readonly string $version,
		private readonly ?\Closure $clock = null,
	)
		{
		}

	/**
	 * Looks now. Returns what it found, in a sentence; a look that failed is
	 * kept with its reason and leaves the last notice as it was.
	 *
	 * @throws UpdateRefused
	 */
	public function look(int $seconds = self::SECONDS): string
		{
		try
			{
			$json = $this->web->read(self::ADDRESS, UpdateFile::MAX_BYTES, max(1, min(self::SECONDS, $seconds)));
			$new  = UpdateFile::read($json, $this->keys);
			$kept = $this->store->notice($this->keys);

			// The highest version seen is kept: an older notice, even a signed one, never hides a newer one (UPD Part 8c,
			// finding 5; Q4 A). A bad release is withdrawn by publishing a newer one.
			if ($kept === null || !$kept->isNewerThan($new->version))
				{
				$this->store->saveNotice($json);
				}
			else
				{
				$new = $kept;
				}

			$this->store->saveCheck($this->now(), null);
			}
		catch (UpdateRefused $e)
			{
			try
				{
				$this->store->saveCheck($this->now(), $e->getMessage());
				}
			catch (UpdateRefused)
				{
				// The folder cannot be written: $e says so already, or says something more useful.
				}

			throw $e;
			}

		return $new->isNewerThan($this->version)
			? "BlueFusionMetrics {$new->version} is ready."
			: "{$this->version} is the newest version.";
		}

	/** The version to offer: the kept notice when it is newer than this site, else null. */
	public function offered(): ?UpdateFile
		{
		$n = $this->store->notice($this->keys);

		return $n !== null && $n->isNewerThan($this->version) ? $n : null;
		}

	/** Whether the site knows it is on the newest version: a kept notice that still checks out, and is not newer. */
	public function isNewest(): bool
		{
		$n = $this->store->notice($this->keys);

		return $n !== null && !$n->isNewerThan($this->version);
		}

	/** @return array{at:?int, good:?int, problem:?string} */
	public function lastCheck(): array
		{
		return $this->store->lastCheck();
		}

	public function version(): string
		{
		return $this->version;
		}

	private function now(): int
		{
		return $this->clock === null ? time() : ($this->clock)();
		}
	}
