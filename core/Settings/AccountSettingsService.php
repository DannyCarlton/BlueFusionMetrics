<?php
declare(strict_types=1);

namespace Bfm\Core\Settings;

use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\ToolAccess;

/**
 * The General tab's site facts (C8-BUILDPLAN.md section 3, Q19 A): the
 * site's name and its time zone, kept on the accounts row (the installer
 * wrote both), and the list of what only config.php can set. What pages get
 * as Deps::accountSettings().
 *
 *   siteName()      the name, for the top bar; no permission (every visitor
 *                   sees it there)
 *   site()          name and zone, for the tab; settings.manage
 *   check()         the rules alone, so the tab can refuse before saving
 *                   anything else
 *   save()          one transaction, a setting.changed row per change with
 *                   before and after ('site.name', 'site.timezone')
 *   serverFacts()   "Set on the server": what config.php holds, by key,
 *                   with a value only where it is not a secret
 *
 * The site's time zone is the one anyone follows who has not chosen their
 * own (users.timezone NULL), so changing it moves their times at once.
 */
final class AccountSettingsService
	{
	public const NAME_MAX = 100;

	private ?string $nameCache = null;

	/**
	 * @param list<array{what:string, key:string, value:?string}> $serverFacts
	 */
	public function __construct(
		private readonly Permissions|ToolAccess $guard,
		private readonly \PDO $pdo,
		private readonly TenantContext $tenant,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
		private readonly array $serverFacts = [],
	)
		{
		}

	/** The site's name, for the top bar. "BlueFusionMetrics" if the row is unreadable. */
	public function siteName(): string
		{
		if ($this->nameCache !== null)
			{
			return $this->nameCache;
			}

		$s = $this->pdo->prepare('SELECT name FROM accounts WHERE id = :id');
		$s->execute(['id' => $this->tenant->accountId()]);
		$name = $s->fetchColumn();

		return $this->nameCache = is_string($name) && trim($name) !== '' ? $name : 'BlueFusionMetrics';
		}

	/** @return array{name:string, timezone:string} */
	public function site(): array
		{
		$this->authorize();

		$s = $this->pdo->prepare('SELECT name, timezone FROM accounts WHERE id = :id');
		$s->execute(['id' => $this->tenant->accountId()]);
		$r = $s->fetch(\PDO::FETCH_ASSOC);

		return [
			'name'     => (string) ($r['name'] ?? ''),
			'timezone' => (string) ($r['timezone'] ?? 'UTC'),
			];
		}

	/**
	 * The rules, without saving: name 1-100 characters on one line; a time
	 * zone PHP knows by name.
	 *
	 * @return array{0:string, 1:string} the cleaned name and zone
	 * @throws SettingsRefused naming each box ('site.name', 'site.timezone')
	 */
	public function check(string $name, string $timezone): array
		{
		$this->authorize();

		$name     = trim((string) preg_replace('/[\s\x00-\x1f\x7f]+/u', ' ', $name));
		$timezone = trim($timezone);
		$fields   = [];

		if ($name === '' || mb_strlen($name, 'UTF-8') > self::NAME_MAX)
			{
			$fields['site.name'] = 'Site name: 1 to ' . self::NAME_MAX . ' characters.';
			}

		if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true))
			{
			$fields['site.timezone'] = 'Site time zone: choose one from the list.';
			}

		if ($fields !== [])
			{
			throw new SettingsRefused(count($fields) === 1 ? (string) reset($fields) : 'Two values need fixing. Nothing was saved.', $fields);
			}

		return [$name, $timezone];
		}

	/**
	 * @return list<string> what changed: 'site.name', 'site.timezone'
	 * @throws SettingsRefused
	 */
	public function save(string $name, string $timezone): array
		{
		[$name, $timezone] = $this->check($name, $timezone);

		$before  = $this->site();
		$changes = [];

		if ($name !== $before['name'])
			{
			$changes['site.name'] = [$before['name'], $name];
			}

		if ($timezone !== $before['timezone'])
			{
			$changes['site.timezone'] = [$before['timezone'], $timezone];
			}

		if ($changes === [])
			{
			return [];
			}

		$this->transaction->run(function () use ($name, $timezone, $changes): void
			{
			$this->pdo->prepare('UPDATE accounts SET name = :n, timezone = :z, updated_at = NOW() WHERE id = :id')
				->execute(['n' => $name, 'z' => $timezone, 'id' => $this->tenant->accountId()]);

			$log = $this->guard instanceof ToolAccess ? $this->log->withLabel($this->guard->label) : $this->log;

			foreach ($changes as $key => [$from, $to])
				{
				$log->record('setting.changed', 'setting', null, null, ['setting' => $key, 'from' => $from, 'to' => $to]);
				}
			});

		$this->nameCache = null;

		return array_keys($changes);
		}

	/**
	 * "Set on the server" (the regardless list): what config.php holds, by
	 * key, so nobody hunts for it on a page. Values only where they are not
	 * secret.
	 *
	 * @return list<array{what:string, key:string, value:?string}>
	 */
	public function serverFacts(): array
		{
		$this->authorize();

		return $this->serverFacts;
		}

	/**
	 * Every time zone PHP knows, grouped by region, each with its offset now
	 * ("Chicago (UTC-05:00)"), for the picker. The installer's grouping.
	 *
	 * @return array<string, list<array{value:string, label:string}>>
	 */
	public static function zoneGroups(): array
		{
		$groups = [];
		$now    = new \DateTimeImmutable('now');

		foreach (\DateTimeZone::listIdentifiers() as $tz)
			{
			$offset = (new \DateTimeZone($tz))->getOffset($now);
			$abs    = abs($offset);
			$region = str_contains($tz, '/') ? (string) strstr($tz, '/', true) : 'Other';

			$groups[$region][] = [
				'value' => $tz,
				'label' => sprintf('%s (UTC%s%02d:%02d)', str_replace('_', ' ', $tz), $offset < 0 ? '-' : '+', intdiv($abs, 3600), intdiv($abs % 3600, 60)),
				];
			}

		ksort($groups);

		return $groups;
		}

	private function authorize(): void
		{
		if ($this->guard instanceof Permissions)
			{
			$this->guard->require('settings.manage');
			}
		}
	}
