<?php
declare(strict_types=1);

namespace Bfm\Core\Import\ProjectPier;

/**
 * What --import needs from an earlier --check (E1 Part 3, Q2 A, Q13 A): the
 * newest check.json in storage/imports/ for the same ProjectPier database
 * and prefix and the same account, made within the last day, whose
 * database has not changed since (every table's rows and highest id), with
 * nothing that stopped the import, and whose plan the import's own plan
 * still matches (the site's people can change after a check). Read only.
 */
final class CheckRecord
	{
	/** How old a check may be. */
	public const MAX_AGE_SECONDS = 86400;

	/**
	 * @param array<string, mixed> $data the check.json
	 */
	private function __construct(
		public readonly string $dir,
		public readonly array $data,
		)
		{
		}

	/**
	 * The newest check of this database for this account, or null.
	 *
	 * @param array{host:string, port:int, database:string, prefix:string} $identity
	 */
	public static function newest(string $importsDir, array $identity, int $accountId): ?self
		{
		$best = null;

		foreach (is_dir($importsDir) ? (glob($importsDir . '/projectpier-*/check.json') ?: []) : [] as $f)
			{
			$d = json_decode((string) @file_get_contents($f), true);

			if (!is_array($d) || ($d['format'] ?? null) !== 1 || !isset($d['source'], $d['account'], $d['checked_at'])
				|| (int) $d['account'] !== $accountId || !is_array($d['source'])
				|| !SiteFacts::sameSource(['database' => (string) ($d['source']['database'] ?? ''), 'prefix' => (string) ($d['source']['prefix'] ?? '')], $identity))
				{
				continue;
				}

			// Two checks in one second: the later folder (projectpier-<time>-2).
			$order = $best === null ? 1 : strcmp((string) $d['checked_at'], (string) $best->data['checked_at']);

			if ($order > 0 || ($order === 0 && strnatcmp(dirname($f), $best->dir) > 0))
				{
				$best = new self(dirname($f), $d);
				}
			}

		return $best;
		}

	/**
	 * Why this check cannot be used for an import now, or [] when it can.
	 *
	 * @param array<string, array{0:int, 1:?string}> $fingerprint the database now
	 * @return list<string>
	 */
	public function problems(Plan $plan, array $fingerprint, string $now): array
		{
		$out = [];
		$age = strtotime($now . ' UTC') - strtotime((string) $this->data['checked_at'] . ' UTC');

		if ($age > self::MAX_AGE_SECONDS || $age < -300)
			{
			$out[] = 'The newest check of this database for this account was at ' . $this->data['checked_at'] . ' UTC, more than a day ago. Run --check again and read its report.';

			return $out;
			}

		if (($this->data['stops'] ?? []) !== [])
			{
			$out[] = 'The check at ' . $this->data['checked_at'] . ' UTC found something that stops the import (' . $this->dir . '/report.md). Put it right and run --check again.';
			}

		// --me (12-07): the check and the import must name the same person, or
		// neither; a check from before --me existed counts as neither.
		$meThen = (string) ($this->data['me'] ?? '');
		$meNow  = (string) ($plan->about['me'] ?? '');

		if ($meThen !== $meNow)
			{
			$out[] = 'The check at ' . $this->data['checked_at'] . ' UTC was run ' . ($meThen === '' ? 'without --me' : 'with --me=' . $meThen) . ', this import '
				. ($meNow === '' ? 'without it' : 'with --me=' . $meNow) . '. Run --check again with the same --me and read its report.';

			return $out;
			}

		$was     = (array) ($this->data['fingerprint'] ?? []);
		$changed = [];

		foreach (array_unique(array_merge(array_keys($was), array_keys($fingerprint))) as $t)
			{
			$a = isset($was[$t]) ? [(int) $was[$t][0], $was[$t][1] === null ? null : (string) $was[$t][1]] : null;
			$b = $fingerprint[$t] ?? null;

			if ($a !== $b)
				{
				$changed[] = $t;
				}
			}

		if ($changed !== [])
			{
			sort($changed);
			$out[] = 'The ProjectPier database has changed since the check at ' . $this->data['checked_at'] . ' UTC (' . implode(', ', array_slice($changed, 0, 8))
				. (count($changed) > 8 ? ' and ' . (count($changed) - 8) . ' more tables' : '') . '). Run --check again and read its report.';
			}

		$made = $plan->madeCounts();
		ksort($made);
		$then = (array) ($this->data['made'] ?? []);
		ksort($then);
		$people = Report::peopleCounts($plan);

		if ($changed === [] && ($made != $then || (isset($this->data['people']) && (array) $this->data['people'] != $people)))
			{
			$out[] = 'What the import would make is not what the check at ' . $this->data['checked_at'] . ' UTC said (this site changed since: its people, or an earlier'
				. ' import). Run --check again and read its report.';
			}

		return $out;
		}
	}
