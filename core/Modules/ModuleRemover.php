<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Db\Transaction;
use Bfm\Core\Error\Logger;
use Bfm\Core\Log\ActivityLog;

/**
 * "Remove from the site" (M1 Part 17 step 27d; M1-P17-QUESTIONS-PROPOSED.md,
 * P17-Q3 A, Q8 A and "Done either way"). Takes a module off the whole site:
 * its tables, everything every account keeps for it, its files. Uploading it
 * again later starts from nothing. ModuleAdminService makes the Owner checks
 * first (an Owner of the first account, the Owner's own password, the site's
 * module lock); this works out the refusals and does the work.
 *
 * ---------------------------------------------------------------------------
 * REFUSED WHILE (plan()'s `refused`, each with its count)
 * ---------------------------------------------------------------------------
 *   any account has it on
 *   any account's "Delete its data" was cut off part way
 *   any account holds a row of its tables, binned ones included
 *   any project on the site has one of its kinds (ModuleKinds::inUse)
 *   another module on the site needs it (module.json `needs` of every other
 *   folder in modules/ whose row is not removed)
 *
 * ---------------------------------------------------------------------------
 * WHAT GOES, IN ORDER (run())
 * ---------------------------------------------------------------------------
 *   mark       the modules row becomes Faulty with REMOVING, so nothing can
 *              switch it on or accept it while the rest runs, and a run cut
 *              off part way says so on its line
 *   tables     every table named m_<id>_..., the site's link tables (a
 *              `row_id` column) first, then its own: DROP TABLE IF EXISTS.
 *              Found in the database, not from its files (Migrator's
 *              rollback cannot drop them: their steps have no files). Each
 *              drop commits by itself (MySQL), so a run stopped between two
 *              is carried on by removing it again; every refusal is checked
 *              again first, and every table is empty, so nothing is lost
 *   its folder modules/<id>/ is deleted only when the site wrote it
 *              (uploaded_at set) and its fingerprint still matches the row's
 *              (P17-Q8 A); otherwise it is left, and the Modules page says
 *              "Removed; its folder is still on the server" with its path
 *              until it is deleted by hand or accepted again. The site's own
 *              modules/.<id>-previous goes too
 *   log lines  in every account, the Site-log lines about its rows that
 *              "Delete its data" did not blank (rows deleted one by one, or
 *              from the bin, never have theirs blanked) read "(deleted with
 *              the module's data)" from now on: LogRetention::
 *              forgetModuleRows(), page by page, before the last step (27d
 *              reading 1 A, Danny 2026-11-09 09:51; step 27d2). A line
 *              already blank is read and left; so a run cut off part way
 *              carries on
 *   one step   its recorded table steps (migrations); every account's stored
 *              values of its settings and grants of its permissions
 *              (P17-Q3 A: removal takes the grants, since the permissions no
 *              longer exist); every account's words for its kinds, search
 *              entries and notifications of its kinds; its reaction cursors
 *              and download receipts; every account's module row back to never
 *              switched on, and, for each account whose log has lines about
 *              its rows, a feed mark at the newest of them (P17-Q2 A's rule,
 *              kept across a removal: a module uploaded again later starts
 *              with none of those lines in its feeds, and its new rows reuse
 *              the old row numbers); the modules row marked removed, its
 *              fingerprint and times cleared; one Site-log line,
 *              module.removed
 *   after      public/modules/<id>/ (its copied assets), its kept check
 *              (storage/cache/modules/<id>.json) and its saved sheet trees
 *              (storage/cache/sheets/<id>/); search told its kinds are gone
 *              (never stops the removal: logged)
 *
 * The modules row is never deleted: account_modules and the download
 * receipts point at it (RESTRICT), and an upload of the same id finds it
 * removed and adds the module as new.
 *
 * NOT TENANT-SCOPED: removal is site-wide by design, and every query names
 * the module, never an account; the bound account is used only for the
 * Site-log line. Every table name reaches SQL only after the module table
 * pattern. Machinery: never on Deps.
 */
final class ModuleRemover
	{
	/** The faults text of a removal under way, or cut off part way. */
	public const REMOVING = 'Removing it from the site stopped part way.';

	/** A module table's full name, a link table's included (SheetHostBfm::table). */
	private const TABLE = '/\Am_[a-z][a-z0-9]{1,11}_[a-z][a-z0-9_]*\z/';

	/** A module kind: <id>_<table>. */
	private const KIND = '/\A[a-z][a-z0-9]{1,11}_[a-z][a-z0-9_]*\z/';

	/**
	 * @param \Closure():\PDO                                $db
	 * @param (\Closure(list<string>, list<string>):void)|null $searchMarks search kinds to read again and kinds no longer
	 *                                                       searched (SearchSweep); null: none
	 * @param (\Closure():\Bfm\Core\Log\LogRetention)|null $retention the only class that may change a log line
	 *                                                       (step 27d2); null: lines are left as they are
	 */
	public function __construct(
		private readonly \Closure $db,
		private readonly ModuleRegistry $registry,
		private readonly ModuleKinds $kinds,
		private readonly Transaction $transaction,
		private readonly ActivityLog $log,
		private readonly Logger $logger,
		private readonly string $basePath,
		private readonly string $savedDir,
		private readonly ?\Closure $searchMarks = null,
		private readonly ?\Closure $retention = null,
	)
		{
		}

	/**
	 * What removing the module would do, and why it cannot run now. $row is
	 * its modules row (id, state, fingerprint, uploaded_at).
	 *
	 * @param array<string,mixed> $row
	 * @return array{refused:list<string>,tables:list<array{name:string,link:bool,rows:int}>,settings:int,grants:int,roles:int,
	 *               folder:array{path:string,exists:bool,deletes:bool,why:?string}}
	 */
	public function plan(string $id, array $row): array
		{
		self::id($id);

		$pdo    = ($this->db)();
		$tables = $this->tables($id);
		$out    = ['refused' => [], 'tables' => [], 'settings' => 0, 'grants' => 0, 'roles' => 0,
			'folder' => $this->folder($id, $row)];

		$s = $pdo->prepare('SELECT COUNT(*) FROM `account_modules` WHERE `module_id` = :m AND `on_at` IS NOT NULL AND `off_at` IS NULL');
		$s->execute(['m' => $id]);
		$on = (int) $s->fetchColumn();

		if ($on > 0)
			{
			$out['refused'][] = 'It is on for ' . ($on === 1 ? 'an account' : number_format($on) . ' accounts') . ' of this site.'
				. ' Switch it off first: it can be removed only while no account has it on.';
			}

		$s = $pdo->prepare('SELECT COUNT(*) FROM `account_modules` WHERE `module_id` = :m AND `deleting_at` IS NOT NULL');
		$s->execute(['m' => $id]);
		$cut = (int) $s->fetchColumn();

		if ($cut > 0)
			{
			$out['refused'][] = 'Deleting its data was cut off part way' . ($cut === 1 ? '' : ' in ' . number_format($cut) . ' accounts')
				. '. Finish deleting first: "Delete its data" on its line.';
			}

		$rows     = 0;
		$accounts = [];

		foreach ($tables as $t)
			{
			$n = 0;

			if (!$t['link'])
				{
				foreach ($pdo->query('SELECT `account_id`, COUNT(*) FROM `' . $t['name'] . '` GROUP BY `account_id`')->fetchAll(\PDO::FETCH_NUM) as [$a, $c])
					{
					$n += (int) $c;
					$accounts[(int) $a] = true;
					}
				}

			$rows += $n;
			$out['tables'][] = ['name' => $t['name'], 'link' => $t['link'], 'rows' => $n];
			}

		if ($rows > 0)
			{
			$out['refused'][] = 'Its tables still hold ' . number_format($rows) . ($rows === 1 ? ' row' : ' rows')
				. (count($accounts) > 1 ? ', in ' . number_format(count($accounts)) . ' accounts' : '') . ', the bin\'s included.'
				. ' Delete its data first ("Delete its data" on its line): it can be removed only once no account holds any of it.';
			}

		foreach ($this->kinds->inUse($id) as $kind => $n)
			{
			$out['refused'][] = number_format($n) . ' ' . bfm_label('project', $n !== 1, true, 0) . ' on the site '
				. ($n === 1 ? 'is' : 'are') . ' of its kind `' . $kind . '`. Make ' . ($n === 1 ? 'it a plain one on its' : 'them plain'
				. ' ones on their') . ' Setup page first, or delete its data, which does that for this account.';
			}

		$needed = $this->neededBy($id);

		if ($needed !== [])
			{
			$out['refused'][] = implode(', ', array_map(static fn (string $o): string => '`' . $o . '`', $needed))
				. (count($needed) === 1 ? ' needs' : ' need') . ' it. Remove ' . (count($needed) === 1 ? 'that module' : 'those modules')
				. ' from the site first.';
			}

		$s = $pdo->prepare('SELECT COUNT(*) FROM `settings` WHERE `setting_key` LIKE :k');
		$s->execute(['k' => $id . '\\_%']);
		$out['settings'] = (int) $s->fetchColumn();

		$s = $pdo->prepare('SELECT COUNT(*), COUNT(DISTINCT `role_id`) FROM `role_permissions` WHERE `permission` LIKE :p');
		$s->execute(['p' => $id . '.%']);
		[$out['grants'], $out['roles']] = array_map('intval', $s->fetch(\PDO::FETCH_NUM));

		return $out;
		}

	/**
	 * Removes the module from the site (see the header). $name is the
	 * module's name for the Site-log line. The caller holds the site's module
	 * lock and has made the Owner checks.
	 *
	 * @param array<string,mixed> $row its modules row (version, state, fingerprint, uploaded_at)
	 * @return array{folder:string,path:string,why:?string,tables:int}
	 *         folder: deleted, left (with why) or none (there was no folder)
	 * @throws ModuleRefused while plan() refuses, or naming the table that could not be dropped
	 */
	public function run(string $id, array $row, string $name): array
		{
		$plan = $this->plan($id, $row);

		if ($plan['refused'] !== [])
			{
			throw new ModuleRefused($plan['refused']);
			}

		$pdo   = ($this->db)();
		$kinds = [];

		foreach ($plan['tables'] as $t)
			{
			$kind = substr($t['name'], 2);

			if (!$t['link'] && strlen($kind) <= 40 && preg_match(self::KIND, $kind) === 1)
				{
				$kinds[] = $kind;
				}
			}

		// Step 27d2: the kinds its recorded table steps name too, so a run
		// carried on after its tables were dropped still knows them (the
		// recorded steps go only in the last step).
		$kinds = array_values(array_unique(array_merge($kinds, $this->recordedKinds($id))));

		// ------------------------------------------------------------- mark
		$pdo->prepare("UPDATE `modules` SET `state` = 'faulty', `faults` = :f, `updated_at` = NOW() WHERE `id` = :m")
			->execute(['f' => self::REMOVING . ' "Remove from the site" on its line finishes it.', 'm' => $id]);

		// ----------------------------------------------------------- tables
		$dropped = [];
		$order   = array_merge(array_filter($plan['tables'], static fn (array $t): bool => $t['link']),
			array_filter($plan['tables'], static fn (array $t): bool => !$t['link']));

		foreach ($order as $t)
			{
			try
				{
				$pdo->exec('DROP TABLE IF EXISTS `' . $t['name'] . '`');
				}
			catch (\PDOException $e)
				{
				throw ModuleRefused::one('Dropping its table `' . $t['name'] . '` failed (' . mb_substr((string) ($e->errorInfo[2]
					?? $e->getMessage()), 0, 300, 'UTF-8') . '). ' . ($dropped === [] ? 'No table had been dropped before it.'
					: 'These were dropped before it: ' . implode(', ', $dropped) . '.') . ' Nothing else was changed; it cannot be'
					. ' switched on. "Remove from the site" carries on from here.');
				}

			$dropped[] = $t['name'];
			}

		// ------------------------------------------------------- its folder
		$folder = $plan['folder'];
		$result = 'none';
		$why    = $folder['why'];

		if ($folder['exists'])
			{
			$result = 'left';

			// Checked again just before: a file changed since plan() keeps it.
			if ($folder['deletes'] && $this->folder($id, $row)['deletes'])
				{
				self::rmTree($folder['path']);
				clearstatcache();

				if (is_dir($folder['path']))
					{
					$why = 'the site could not delete every file in it'; // word: a file on the server
					}
				else
					{
					$result = 'deleted';
					}
				}
			}

		self::rmTree(dirname($this->registry->dir($id)) . DIRECTORY_SEPARATOR . '.' . $id . '-previous');

		// -------------------------------------------------------- log lines
		$blanked = $this->blankLog($kinds);

		// --------------------------------------------------------- one step
		$counts = $this->transaction->run(function () use ($pdo, $id, $name, $row, $kinds, $dropped, $result, $why, $folder, $blanked): array
			{
			$like = $id . '\\_%';
			$c    = [];

			$pdo->prepare('DELETE FROM `migrations` WHERE `module_id` = :m')->execute(['m' => $id]);

			$s = $pdo->prepare('DELETE FROM `settings` WHERE `setting_key` LIKE :k');
			$s->execute(['k' => $like]);
			$c['settings'] = $s->rowCount();

			$s = $pdo->prepare('DELETE FROM `role_permissions` WHERE `permission` LIKE :p');
			$s->execute(['p' => $id . '.%']);
			$c['grants'] = $s->rowCount();

			$pdo->prepare('DELETE FROM `account_words` WHERE `kind` LIKE :k')->execute(['k' => $like]);

			$c['search'] = $c['notifications'] = 0;

			if ($kinds !== [])
				{
				$in = implode(',', array_fill(0, count($kinds), '?'));

				$s = $pdo->prepare('DELETE FROM `search_docs` WHERE `kind` IN (' . $in . ')');
				$s->execute($kinds);
				$c['search'] = $s->rowCount();

				$s = $pdo->prepare('DELETE FROM `notifications` WHERE `thing_type` IN (' . $in . ')');
				$s->execute($kinds);
				$c['notifications'] = $s->rowCount();

				// P17-Q2 A's rule, kept across a removal (see the header).
				$pdo->prepare('INSERT INTO `account_modules` (`account_id`, `module_id`, `on_at`, `off_at`, `feed_from_log_id`)'
					. ' SELECT `account_id`, ?, NULL, NULL, MAX(`id`) FROM `activity_log` WHERE `target_type` IN (' . $in . ')'
					. ' GROUP BY `account_id`'
					. ' ON DUPLICATE KEY UPDATE `feed_from_log_id` = GREATEST(COALESCE(`feed_from_log_id`, 0), VALUES(`feed_from_log_id`))')
					->execute(array_merge([$id], $kinds));
				}

			$pdo->prepare('UPDATE `account_modules` SET `on_at` = NULL, `off_at` = NULL, `deleting_at` = NULL, `deleting_by_id` = NULL,'
				. ' `delete_progress` = NULL WHERE `module_id` = :m')->execute(['m' => $id]);
			$pdo->prepare('DELETE FROM `module_cursors` WHERE `module_id` = :m')->execute(['m' => $id]);
			$pdo->prepare('DELETE FROM `module_data_downloads` WHERE `module_id` = :m')->execute(['m' => $id]);

			$pdo->prepare("UPDATE `modules` SET `state` = 'removed', `faults` = NULL, `fingerprint` = NULL, `tables_at` = NULL,"
				. ' `uploaded_at` = NULL, `draw_faults` = 0, `draw_fault_text` = NULL, `draw_fault_first` = NULL,'
				. ' `draw_fault_latest` = NULL, `updated_at` = NOW() WHERE `id` = :m')->execute(['m' => $id]);

			$this->log->record('module.removed', 'module', null, null, [
				'module'        => $id,
				'version'       => (string) ($row['version'] ?? ''),
				'tables'        => $dropped,
				'settings'      => $c['settings'],
				'grants'        => $c['grants'],
				'search'        => $c['search'],
				'notifications' => $c['notifications'],
				'log_blanked'   => $blanked,
				'folder'        => $result, // word: the module's folder on the server
				'folder_left'   => $result === 'left' ? ['path' => $folder['path'], 'why' => $why] : null, // word: the module's folder on the server
				], $name);

			return $c;
			});

		// ------------------------------------------------------------ after
		self::rmTree($this->basePath . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . $id);
		@unlink($this->basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'modules'
			. DIRECTORY_SEPARATOR . $id . '.json');
		self::rmTree(rtrim($this->savedDir, '/\\') . DIRECTORY_SEPARATOR . $id);

		if ($this->searchMarks !== null && $kinds !== [])
			{
			try
				{
				($this->searchMarks)([], $kinds);
				}
			catch (\Throwable $e)
				{
				$this->logger->logThrowable('error', $e, 'Module `' . $id . '` was removed; search could not be told its kinds are gone.');
				}
			}

		return ['folder' => $result, 'path' => $folder['path'], 'why' => $why, 'tables' => count($dropped)];
		}

	// ----------------------------------------------------------- internals

	/**
	 * Every account's Site-log lines about rows of these kinds, and core's
	 * comment and file lines about those rows, blanked as "Delete its data"
	 * blanks them (see the header). How many changed.
	 *
	 * @param list<string> $kinds
	 */
	private function blankLog(array $kinds): int
		{
		if ($this->retention === null || $kinds === [])
			{
			return 0;
			}

		$in = implode(',', array_fill(0, count($kinds), '?'));
		$s  = ($this->db)()->prepare('SELECT `account_id`, MAX(`id`) FROM `activity_log` WHERE `target_type` IN (' . $in . ')'
			. ' GROUP BY `account_id` ORDER BY `account_id`');
		$s->execute($kinds);

		$retention = ($this->retention)();
		$changed   = 0;

		foreach ($s->fetchAll(\PDO::FETCH_NUM) as [$account, $upTo])
			{
			$after = 0;

			do
				{
				$r        = $retention->forgetModuleRows((int) $account, $kinds, $after, (int) $upTo, 500);
				$changed += $r['changed'];
				$after    = $r['last'] ?? (int) $upTo;
				}
			while ($r['read'] >= 500 && $after < (int) $upTo);
			}

		// Core's comment and file lines about those rows: the row's name and
		// the files' names (27c reading 2, the same as "Delete its data").
		foreach ($retention->accountsWithModuleThings($kinds) as $account => $upTo)
			{
			$after = 0;

			do
				{
				$r        = $retention->forgetModuleThings($account, $kinds, $after, $upTo, 500);
				$changed += $r['changed'];
				$after    = $r['last'] ?? $upTo;
				}
			while ($r['read'] >= 500 && $after < $upTo);
			}

		return $changed;
		}

	/**
	 * The kinds the module's recorded table steps name (`note@...` is
	 * <id>_note), the site's own steps (starting +) left out.
	 *
	 * @return list<string>
	 */
	private function recordedKinds(string $id): array
		{
		$s = ($this->db)()->prepare('SELECT `migration` FROM `migrations` WHERE `module_id` = :m');
		$s->execute(['m' => $id]);

		$out = [];

		foreach ($s->fetchAll(\PDO::FETCH_COLUMN) as $step)
			{
			if (preg_match('/\A([a-z][a-z0-9_]*)@/', (string) $step, $m) !== 1)
				{
				continue;
				}

			$kind = $id . '_' . $m[1];

			if (strlen($kind) <= 40 && preg_match(self::KIND, $kind) === 1)
				{
				$out[] = $kind;
				}
			}

		return $out;
		}

	/**
	 * Whether the site may delete modules/<id>/ (P17-Q8 A), and why not.
	 *
	 * @param array<string,mixed> $row
	 * @return array{path:string,exists:bool,deletes:bool,why:?string}
	 */
	private function folder(string $id, array $row): array
		{
		$dir = $this->registry->dir($id);

		if (!is_dir($dir) || is_link($dir))
			{
			return ['path' => $dir, 'exists' => is_link($dir), 'deletes' => false,
				'why' => is_link($dir) ? 'it is a link, which the site never follows' : null];
			}

		if (($row['uploaded_at'] ?? null) === null)
			{
			return ['path' => $dir, 'exists' => true, 'deletes' => false, 'why' => 'it was copied to the server by hand, not by an upload'];
			}

		$now = ModuleFolder::walk($dir)['fingerprint'];
		$was = $row['fingerprint'] ?? null;

		if ($now === null || !is_string($was) || !hash_equals($was, $now))
			{
			return ['path' => $dir, 'exists' => true, 'deletes' => false, 'why' => 'something in it changed after the site wrote it'];
			}

		return ['path' => $dir, 'exists' => true, 'deletes' => true, 'why' => null];
		}

	/**
	 * Every table of the module in the database, by name: link tables (with a
	 * `row_id` column) marked.
	 *
	 * @return list<array{name:string,link:bool}>
	 */
	private function tables(string $id): array
		{
		// One read, not a join: a join of information_schema's tables scans every database on the server (12-30).
		// Every table has a column at place 1, so none is missed.
		$s = ($this->db)()->prepare(
			"SELECT TABLE_NAME AS n, MAX(COLUMN_NAME = 'row_id') AS l FROM information_schema.COLUMNS"
			. " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE :p AND (ORDINAL_POSITION = 1 OR COLUMN_NAME = 'row_id')"
			. ' GROUP BY TABLE_NAME ORDER BY TABLE_NAME'
		);
		$s->execute(['p' => 'm\\_' . $id . '\\_%']);

		$out = [];

		foreach ($s->fetchAll(\PDO::FETCH_ASSOC) as $r)
			{
			$name = (string) $r['n'];

			if (strlen($name) <= 64 && preg_match(self::TABLE, $name) === 1 && str_starts_with($name, 'm_' . $id . '_'))
				{
				$out[] = ['name' => $name, 'link' => (int) $r['l'] === 1];
				}
			}

		return $out;
		}

	/**
	 * The other modules on the site whose module.json needs this one: every
	 * folder in modules/ whose row is there and not removed.
	 *
	 * @return list<string>
	 */
	private function neededBy(string $id): array
		{
		$live = [];

		foreach (($this->db)()->query("SELECT `id` FROM `modules` WHERE `state` <> 'removed'")->fetchAll(\PDO::FETCH_COLUMN) as $other)
			{
			$live[(string) $other] = true;
			}

		$out = [];

		foreach ($this->registry->folders() as $other)
			{
			if ($other === $id || !isset($live[$other]))
				{
				continue;
				}

			$manifest = $this->registry->read($other)['manifest'];

			if (is_array($manifest) && isset($manifest['needs'][$id]))
				{
				$out[] = $other;
				}
			}

		return $out;
		}

	private static function id(string $id): string
		{
		if (preg_match(ModuleManifest::MODULE_ID, $id) !== 1)
			{
			throw new \InvalidArgumentException('"' . $id . '" is not a module id.');
			}

		return $id;
		}

	/** A folder and everything in it; never follows a link. */
	private static function rmTree(string $dir): void
		{
		if (is_link($dir))
			{
			return;
			}

		if (!is_dir($dir))
			{
			return;
			}

		$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST);

		foreach ($it as $item)
			{
			$item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
			}

		@rmdir($dir);
		}
	}
