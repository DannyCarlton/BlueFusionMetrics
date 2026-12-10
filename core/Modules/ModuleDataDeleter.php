<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Log\LogRetention;

/**
 * "Delete its data" (M1 Part 17 step 27c; M1-P17-QUESTIONS-PROPOSED.md,
 * P17-Q1 A, Q2 A, Q3 A, Q7 A and "Done either way"). Removes everything a
 * module holds for the bound account, in the request, in steps that can be
 * cut off and carried on. ModuleAdminService makes every check first (an
 * Owner of the first account, the module off here, a fresh download in this
 * login, its name typed, the Owner's own password, the site's module lock);
 * this does the work.
 *
 * ---------------------------------------------------------------------------
 * WHAT GOES, IN ORDER
 * ---------------------------------------------------------------------------
 *   start      the account's module row is marked Deleting (deleting_at;
 *              it cannot be switched on) and records the account's newest
 *              log entry (feed_from_log_id, P17-Q2 A): the module's feed
 *              lines up to it never come back. A row is made for an account
 *              that never switched the module on. A run that carries on a
 *              cut-off one keeps the first run's mark and progress.
 *   rows       every row of each of the module's tables (ModuleData::tables,
 *              the same list the download read), binned ones included, in
 *              batches of CHUNK, each batch one step: comments on the rows
 *              (with their files) and files on them through core's purgers
 *              (ModuleThingPurger, so file bytes go after the commit, and the
 *              RESTRICT keys never refuse); the rows' search entries; the
 *              rows. Follows, "N new" marks and tag links cascade with them.
 *   leftovers  search entries and notifications of the module's kinds that
 *              no row named (notifications.thing_type has no key to a row)
 *   the log    the account's log lines about rows of those kinds, up to the
 *              mark, blanked by LogRetention::forgetModuleRows (P17-Q1 A),
 *              a page at a time, where it got to kept in the progress; then
 *              core's comment and file lines about those rows (their "on"
 *              is one of the kinds), whose row title and file names go by
 *              LogRetention::forgetModuleThings (27c reading 2)
 *   the end    one step: the account's stored values of the module's
 *              settings (P17-Q3 A; role grants stay); its projects of the
 *              module's kinds back to plain and its words for those kinds
 *              (ModuleKinds::clearAccount), each project logged
 *              project.kind_changed; its reaction cursor; the module row
 *              marked never switched on (on_at and off_at NULL), the
 *              Deleting mark and progress cleared, feed_from_log_id kept;
 *              one Site-log line, module.data_deleted, with the totals
 *
 * Every step is safe to run again: a cut-off run (the time given is up, or
 * the request was stopped) leaves the module Deleting, and "Finish deleting"
 * runs this again, which finds only what is left.
 *
 * NOT TENANT-SCOPED by class: every query names the bound account itself, and
 * every table name reaches SQL only after ModuleData's patterns. Machinery:
 * never on Deps.
 */
final class ModuleDataDeleter
	{
	/** Rows, log lines or notifications handled per step. */
	public const CHUNK = 500;

	/** A module kind: <id>_<table>. */
	private const KIND = '/\A[a-z][a-z0-9]{1,11}_[a-z][a-z0-9_]*\z/';

	/**
	 * @param \Closure():\PDO                $db
	 * @param \Closure():ModuleThingPurger    $things comments and files on module rows, made fresh for each run
	 * @param \Closure():LogRetention         $logs   the only class that may change a log row
	 */
	public function __construct(
		private readonly \Closure $db,
		private readonly TenantContext $tenant,
		private readonly ModuleData $data,
		private readonly ModuleKinds $kinds,
		private readonly \Closure $things,
		private readonly \Closure $logs,
		private readonly Transaction $transaction,
		private readonly ActivityLog $log,
	)
		{
		}

	/**
	 * This account's delete of the module under way, or null: when it started,
	 * by whom (an id) and how far it got.
	 *
	 * @return array{at:string,by:?int,progress:array<string,mixed>}|null
	 */
	public function underWay(string $id): ?array
		{
		$s = ($this->db)()->prepare('SELECT `deleting_at`, `deleting_by_id`, `delete_progress` FROM `account_modules`'
			. ' WHERE `account_id` = :a AND `module_id` = :m AND `deleting_at` IS NOT NULL');
		$s->execute(['a' => $this->tenant->accountId(), 'm' => self::id($id)]);
		$r = $s->fetch(\PDO::FETCH_ASSOC);

		return $r === false ? null : ['at' => (string) $r['deleting_at'], 'by' => $r['deleting_by_id'] === null ? null : (int) $r['deleting_by_id'],
			'progress' => self::progress($r['delete_progress'])];
		}

	/**
	 * The modules this account is deleting the data of now: id => true.
	 *
	 * @return array<string,true>
	 */
	public function deletingHere(): array
		{
		$s = ($this->db)()->prepare('SELECT `module_id` FROM `account_modules` WHERE `account_id` = :a AND `deleting_at` IS NOT NULL');
		$s->execute(['a' => $this->tenant->accountId()]);

		return array_fill_keys(array_map('strval', $s->fetchAll(\PDO::FETCH_COLUMN)), true);
		}

	/**
	 * What a delete would also touch besides the rows, for the confirm page:
	 * the projects that become plain (ModuleKinds::projectsOf), and how many
	 * log lines, search entries and notifications are about the module's rows.
	 *
	 * @return array{projects:list<array{id:int,name:string,kind:string}>,lines:int,search:int,notices:int}
	 */
	public function reaches(string $id): array
		{
		$pdo     = ($this->db)();
		$account = $this->tenant->accountId();
		$kinds   = $this->kindsOf($id);
		$out     = ['projects' => $this->kinds->projectsOf($id), 'lines' => 0, 'search' => 0, 'notices' => 0];

		if ($kinds === [])
			{
			return $out;
			}

		$in = implode(',', array_fill(0, count($kinds), '?'));

		foreach (['lines' => 'SELECT COUNT(*) FROM `activity_log` WHERE `account_id` = ? AND `target_type` IN (' . $in . ')',
			'search' => 'SELECT COUNT(*) FROM `search_docs` WHERE `account_id` = ? AND `kind` IN (' . $in . ')',
			'notices' => 'SELECT COUNT(*) FROM `notifications` WHERE `account_id` = ? AND `thing_type` IN (' . $in . ')'] as $key => $sql)
			{
			$s = $pdo->prepare($sql);
			$s->execute(array_merge([$account], $kinds));
			$out[$key] = (int) $s->fetchColumn();
			}

		return $out;
		}

	/**
	 * Deletes, or carries on deleting, the module's data for this account
	 * until done or $deadline (a microtime) passes. $name is the module's name
	 * for the Site-log line; $by the Owner doing it.
	 *
	 * @return array{done:bool,progress:array<string,mixed>}
	 */
	public function run(string $id, string $name, int $by, float $deadline): array
		{
		self::id($id);

		$pdo      = ($this->db)();
		$account  = $this->tenant->accountId();
		$started  = $this->begin($id, $by);
		$mark     = $started['mark'];
		$p        = $started['progress'];
		$tables   = $this->data->tables($id);
		$kinds    = $this->kindsOf($id, $tables);
		$things   = ($this->things)();

		// ------------------------------------------------------------- rows
		foreach ($tables as $table => $full)
			{
			$kind = $id . '_' . $table;

			while (true)
				{
				if (microtime(true) >= $deadline)
					{
					return ['done' => false, 'progress' => $p];
					}

				$n = $this->transaction->run(function () use ($pdo, $account, $id, $full, $table, $kind, $things, &$p): int
					{
					$s = $pdo->prepare('SELECT `id` FROM `' . $full . '` WHERE `account_id` = :a ORDER BY `id` LIMIT ' . self::CHUNK
						. ' FOR UPDATE');
					$s->execute(['a' => $account]);
					$ids = array_map('intval', $s->fetchAll(\PDO::FETCH_COLUMN));

					if ($ids === [])
						{
						return 0;
						}

					$marks = implode(',', array_fill(0, count($ids), '?'));
					$hung  = $things->purgeRows($account, $full, $ids);

					$d = $pdo->prepare('DELETE FROM `search_docs` WHERE `account_id` = ? AND `kind` = ? AND `thing_id` IN (' . $marks . ')');
					$d->execute(array_merge([$account, $kind], $ids));
					$search = $d->rowCount();

					$d = $pdo->prepare('DELETE FROM `' . $full . '` WHERE `account_id` = ? AND `id` IN (' . $marks . ')');
					$d->execute(array_merge([$account], $ids));

					$p['rows'][$table] = (int) ($p['rows'][$table] ?? 0) + $d->rowCount();
					$p['things']       = (int) ($p['things'] ?? 0) + $hung;
					$p['search']       = (int) ($p['search'] ?? 0) + $search;
					$this->save($id, $p);

					return count($ids);
					});

				if ($n < self::CHUNK)
					{
					break;
					}
				}
			}

		// -------------------------------------------------------- leftovers
		if ($kinds !== [])
			{
			$in = implode(',', array_fill(0, count($kinds), '?'));

			foreach (['search' => 'DELETE FROM `search_docs` WHERE `account_id` = ? AND `kind` IN (' . $in . ') LIMIT ' . self::CHUNK,
				'notices' => 'DELETE FROM `notifications` WHERE `account_id` = ? AND `thing_type` IN (' . $in . ') LIMIT ' . self::CHUNK]
				as $key => $sql)
				{
				do
					{
					if (microtime(true) >= $deadline)
						{
						return ['done' => false, 'progress' => $p];
						}

					$d = $pdo->prepare($sql);
					$d->execute(array_merge([$account], $kinds));
					$gone = $d->rowCount();
					$p[$key] = (int) ($p[$key] ?? 0) + $gone;
					$this->save($id, $p);
					}
				while ($gone === self::CHUNK);
				}
			}

		// ----------------------------------------------------------- the log
		$logs = ($this->logs)();

		while ($kinds !== [])
			{
			if (microtime(true) >= $deadline)
				{
				return ['done' => false, 'progress' => $p];
				}

			$r = $logs->forgetModuleRows($account, $kinds, (int) ($p['log_after'] ?? 0), $mark, self::CHUNK);

			$p['lines'] = (int) ($p['lines'] ?? 0) + $r['changed'];

			if ($r['last'] !== null)
				{
				$p['log_after'] = $r['last'];
				}

			$this->save($id, $p);

			if ($r['read'] < self::CHUNK)
				{
				break;
				}
			}

		// Core's comment and file lines about those rows: the row's name and
		// the files' names (27c reading 2), up to the same mark.
		while ($kinds !== [])
			{
			if (microtime(true) >= $deadline)
				{
				return ['done' => false, 'progress' => $p];
				}

			$r = $logs->forgetModuleThings($account, $kinds, (int) ($p['thing_log_after'] ?? 0), $mark, self::CHUNK);

			$p['thing_lines'] = (int) ($p['thing_lines'] ?? 0) + $r['changed'];

			if ($r['last'] !== null)
				{
				$p['thing_log_after'] = $r['last'];
				}

			$this->save($id, $p);

			if ($r['read'] < self::CHUNK)
				{
				break;
				}
			}

		// ----------------------------------------------------------- the end
		$this->transaction->run(function () use ($pdo, $account, $id, $name, $mark, &$p): void
			{
			$s = $pdo->prepare('DELETE FROM `settings` WHERE `account_id` = :a AND `setting_key` LIKE :k');
			$s->execute(['a' => $account, 'k' => $id . '\\_%']);
			$p['settings'] = $s->rowCount();

			$plain = $this->kinds->clearAccount($id);

			foreach ($plain as $project)
				{
				$this->log->record('project.kind_changed', 'project', $project['id'], $project['id'],
					['from' => $project['kind'], 'to' => null, 'why' => 'module data deleted', 'module' => $id], $project['name']);
				}

			$p['projects'] = count($plain);

			$pdo->prepare('DELETE FROM `module_cursors` WHERE `account_id` = :a AND `module_id` = :m')->execute(['a' => $account, 'm' => $id]);

			$pdo->prepare('UPDATE `account_modules` SET `on_at` = NULL, `off_at` = NULL, `deleting_at` = NULL, `deleting_by_id` = NULL,'
				. ' `delete_progress` = NULL, `feed_from_log_id` = :mark WHERE `account_id` = :a AND `module_id` = :m')
				->execute(['mark' => $mark, 'a' => $account, 'm' => $id]);

			$this->log->record('module.data_deleted', 'module', null, null, [
				'module'   => $id,
				'rows'     => (array) ($p['rows'] ?? []),
				'comments_and_files' => (int) ($p['things'] ?? 0),
				'search'   => (int) ($p['search'] ?? 0),
				'notifications' => (int) ($p['notices'] ?? 0),
				'log_lines_blanked' => (int) ($p['lines'] ?? 0),
				'comment_and_file_lines_blanked' => (int) ($p['thing_lines'] ?? 0),
				'settings' => (int) $p['settings'],
				'projects_made_plain' => (int) $p['projects'],
				], $name);
			});

		return ['done' => true, 'progress' => $p];
		}

	// ----------------------------------------------------------- internals

	/**
	 * Marks the delete started (see the header), or finds the one under way.
	 *
	 * @return array{mark:int,progress:array<string,mixed>}
	 */
	private function begin(string $id, int $by): array
		{
		$pdo     = ($this->db)();
		$account = $this->tenant->accountId();

		return $this->transaction->run(function () use ($pdo, $account, $id, $by): array
			{
			$s = $pdo->prepare('SELECT COALESCE(MAX(`id`), 0) FROM `activity_log` WHERE `account_id` = :a');
			$s->execute(['a' => $account]);
			$newest = (int) $s->fetchColumn();

			// Assignments run left to right, so deleting_at changes last: the
			// IF()s before it still see the row as it was.
			$pdo->prepare(
				'INSERT INTO `account_modules` (`account_id`, `module_id`, `on_at`, `off_at`, `feed_from_log_id`, `deleting_at`,'
				. ' `deleting_by_id`, `delete_progress`) VALUES (:a, :m, NULL, NULL, :mark, NOW(), :by, \'{}\')'
				. ' ON DUPLICATE KEY UPDATE'
				. ' `feed_from_log_id` = IF(`deleting_at` IS NULL, VALUES(`feed_from_log_id`), `feed_from_log_id`),'
				. ' `deleting_by_id` = IF(`deleting_at` IS NULL, VALUES(`deleting_by_id`), `deleting_by_id`),'
				. ' `delete_progress` = IF(`deleting_at` IS NULL, VALUES(`delete_progress`), `delete_progress`),'
				. ' `deleting_at` = IF(`deleting_at` IS NULL, VALUES(`deleting_at`), `deleting_at`)'
			)->execute(['a' => $account, 'm' => $id, 'mark' => $newest, 'by' => $by > 0 ? $by : null]);

			$s = $pdo->prepare('SELECT `feed_from_log_id`, `delete_progress` FROM `account_modules` WHERE `account_id` = :a AND `module_id` = :m'
				. ' FOR UPDATE');
			$s->execute(['a' => $account, 'm' => $id]);
			$r = $s->fetch(\PDO::FETCH_ASSOC);

			return ['mark' => (int) ($r['feed_from_log_id'] ?? $newest), 'progress' => self::progress($r['delete_progress'] ?? null)];
			});
		}

	/** Where the run has got to, on the module row. */
	private function save(string $id, array $p): void
		{
		($this->db)()->prepare('UPDATE `account_modules` SET `delete_progress` = :p WHERE `account_id` = :a AND `module_id` = :m'
			. ' AND `deleting_at` IS NOT NULL')
			->execute(['p' => json_encode($p, JSON_UNESCAPED_SLASHES), 'a' => $this->tenant->accountId(), 'm' => $id]);
		}

	/**
	 * The module's kinds (<id>_<table>), from its tables.
	 *
	 * @param array<string,string>|null $tables ModuleData::tables(), when already read
	 * @return list<string>
	 */
	private function kindsOf(string $id, ?array $tables = null): array
		{
		$out = [];

		foreach (array_keys($tables ?? $this->data->tables($id)) as $table)
			{
			$kind = $id . '_' . $table;

			if (strlen($kind) <= 40 && preg_match(self::KIND, $kind) === 1)
				{
				$out[] = $kind;
				}
			}

		return $out;
		}

	/** @return array<string,mixed> */
	private static function progress(mixed $json): array
		{
		$p = is_string($json) ? json_decode($json, true) : null;

		return is_array($p) ? $p : [];
		}

	private static function id(string $id): string
		{
		if (preg_match(ModuleManifest::MODULE_ID, $id) !== 1)
			{
			throw new \InvalidArgumentException('"' . $id . '" is not a module id.');
			}

		return $id;
		}
	}
