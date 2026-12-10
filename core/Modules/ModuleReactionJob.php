<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Cron\Job;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Error\Logger;
use Bfm\Core\Permissions\PermissionRegistry;
use PDO;

/**
 * Runs modules' reactions (M1 Part 11 step 21d; P11-Q1 to Q4 A, the
 * "regardless" list in M1-P11-QUESTIONS-PROPOSED.md, vocabulary.md section
 * 14). Every minute, for each account and each module drawn for it (on,
 * ready, files unchanged, needs met: ModuleRegistry::drawn), reads the
 * activity log after the module's module_cursors row, oldest first, and runs
 * each `{on}` whose event the entry is.
 *
 * ---------------------------------------------------------------------------
 * WHAT A MODULE HEARS (P11-Q1 A, Q3 A)
 * ---------------------------------------------------------------------------
 * Core's seven events (SheetHostBfm::EVENTS: `core.` and the log's own
 * action) and the module's own log lines; never another module's (refused at
 * upload). A line written by a reaction (its actor is a module's label,
 * LABEL) starts no reaction, so reactions cannot loop. From the moment the
 * module is switched on: ModuleAdminService::switchOn sets the cursor at the
 * newest entry in the same step, and a module on with no cursor (switched on
 * before this step was built) gets one at the newest entry here, starting
 * now. A module with no reactions keeps its cursor at the newest entry, so
 * an update that adds reactions starts from then, not from when it was
 * switched on.
 *
 * ---------------------------------------------------------------------------
 * THE EVENT'S VALUES (SheetHostBfm::EVENTS, LINE_VALUES)
 * ---------------------------------------------------------------------------
 *   person   the member, for core.member.added and .removed (the entry's
 *            target); otherwise whose work it was: the person acted for,
 *            else the person who did it
 *   project  the entry's project
 *   item     the entry's target, for core.item.*
 *   row      the entry's target, for the module's own lines; the table it
 *            is a row of is the entry's kind (<id>_<table>). Since engine
 *            1.8.0 (M2 Part 4 step 4c) a reaction may also read one of that
 *            row's columns, `$event.row.<column>`: the row is read when the
 *            reaction runs, the account's own and out of the bin
 *            (ModuleActions::eventValues)
 * No person (a tool, the installer, a job did it): nothing runs (P11-Q2 A).
 *
 * ---------------------------------------------------------------------------
 * AS THE EVENT'S PERSON (P11-Q2 A)
 * ---------------------------------------------------------------------------
 * The action's `allow` is asked of that person, in the event's project for a
 * project permission (PermissionEngine::decide: so an archived or binned
 * project refuses, as a page would); then its fields, from the event
 * (ModuleActions::eventValues); then ModuleSave adds the row: owner and
 * "added by" that person, the log line the action's own, recorded as the
 * module's automatic work for them (ActivityLog::automatic: "The osh module,
 * automatically, for Anna").
 *
 * ---------------------------------------------------------------------------
 * ONE STEP EACH; A REFUSAL NEVER HOLDS UP THE REST (P11-Q4 A)
 * ---------------------------------------------------------------------------
 * Each entry that runs a reaction is one transaction: the cursor row is
 * locked and checked (another run may have taken the entry), the row and
 * its log line saved, the cursor moved to the entry. A crash re-reads at
 * most that entry; two runs never save it twice.
 *
 * A reaction whose action says `once` and finds its row already there (M2
 * Part 7 step 7a, P7-Q5 A) is skipped quietly: the cursor moves past the
 * entry and nothing is written or counted. Any other reaction that
 * cannot be saved is skipped and not tried again: the
 * permission refused, a field the event cannot fill, the row it names gone,
 * or the database refusing the row (a person, project or item removed since:
 * SQLSTATE classes 22, 23 and 42). Its step is rolled back, and a second
 * step writes one Site log line (module.reaction_refused, with the event, the
 * action and the reason) and moves the cursor. It is counted on the Modules
 * page, with the reason, as drawing faults are (ModuleFaults). Any other
 * database error (the connection, a deadlock, a lock wait) rolls back and
 * stops the account's run: the next sweep tries the same entry again.
 *
 * Entries no reaction listens to are passed over in bulk: the cursor moves
 * to the newest entry read once a read finds fewer than BATCH reactions to
 * run. Within the sweep's time budget; an account not reached, or not
 * finished, carries on next minute.
 *
 * ---------------------------------------------------------------------------
 * RIGHT AFTER THE SAVE, IN THE SAME REQUEST (M2 Part 4 step 4c, P4-Q2 A)
 * ---------------------------------------------------------------------------
 * A page's save that writes one of the module's own lines, which a reaction
 * of the same module listens to, calls runNow() once the save is committed
 * (ModulePages::write, through services.php 'modules.reactNow'): the
 * module is caught up to that line there and then, as the sweep would do it
 * (every entry after its cursor up to the line that a reaction of it hears,
 * oldest first, each one step, the same claim on the cursor), so the row
 * the reaction adds is there when the page answers. The sweep and runNow
 * never run an entry twice: both claim the cursor row FOR UPDATE. A refusal
 * is skipped, written and counted exactly as above. Anything else that goes
 * wrong is left to the next sweep: the save itself is already committed.
 *
 * ONLY ON SOME KINDS OF PROJECT (U1 Part 0b; M3-DECISIONS-TO-CHECK.md item 3
 * (b)): when module.json's `reactions` names kinds for an event, its reaction
 * runs only for an entry about a project of one of those kinds; any other
 * entry is passed over quietly, as a reaction's own line is ('skipped').
 *
 * NOT TENANT-SCOPED (P-4*, as NotifyJob): it works across accounts, every
 * query names the account itself, and nothing comes from a page. Each
 * account's parts (ModuleCronAccount) are bound to it alone.
 */
final class ModuleReactionJob implements Job
	{
	/** Entries read at a time, and the most reactions one read runs. */
	public const BATCH = 500;

	/**
	 * The actor label of a module's automatic work ('module osh'): its
	 * reactions' lines, its refusals and its clean-ups. FeedService names it
	 * "The osh module, automatically".
	 */
	public const LABEL = 'module ';

	/** The longest reason kept in a refusal's log line. */
	private const REASON_MAX = 500;

	/** refusal()'s answer for a person without the action's permission when module.json says "unheld": "skip" (U1 decisions item 10). */
	private const UNHELD = "\0unheld";

	/**
	 * @param \Closure(int):ModuleCronAccount $accountFor one account's parts, made fresh (services.php 'modules.cronFor')
	 * @param \Closure():?string              $startEngine registers a sheet host if none is (ModuleCheck::startEngine with
	 *                                                     every ready module's settings and lines); why it cannot, or null
	 */
	public function __construct(
		private readonly PDO $pdo,
		private readonly \Closure $accountFor,
		private readonly \Closure $startEngine,
		private readonly Logger $logger,
		private readonly int $batch = self::BATCH,
	)
		{
		if ($batch < 1 || $batch > 5000)
			{
			throw new \InvalidArgumentException('ModuleReactionJob: a batch is 1 to 5,000 entries.');
			}
		}

	public function name(): string
		{
		return 'modules.reactions';
		}

	public function everySeconds(): int
		{
		return 60;
		}

	public function run(int $budgetSeconds): string
		{
		$deadline = microtime(true) + max(1, $budgetSeconds);
		$ran      = 0;
		$refused  = 0;
		$behind   = 0;
		$fault    = null;

		foreach ($this->accountIds() as $aid)
			{
			if (microtime(true) >= $deadline)
				{
				$behind++;
				continue;
				}

			$r = $this->runAccount($aid, $deadline);
			$ran     += $r['ran'];
			$refused += $r['refused'];
			$behind  += $r['more'] ? 1 : 0;
			$fault  ??= $r['fault'];
			}

		if ($fault !== null)
			{
			return 'reactions wait: ' . $fault;
			}

		if ($ran === 0 && $refused === 0 && $behind === 0)
			{
			return 'nothing to react to';
			}

		return "{$ran} reaction(s) ran, {$refused} refused" . ($behind > 0 ? ", {$behind} account(s) to finish next time" : '');
		}

	/**
	 * One account's modules, within $deadline (a microtime). The self-test
	 * calls this.
	 *
	 * @return array{ran:int, refused:int, skipped:int, more:bool, fault:?string}
	 */
	public function runAccount(int $accountId, ?float $deadline = null): array
		{
		$out  = ['ran' => 0, 'refused' => 0, 'skipped' => 0, 'more' => false, 'fault' => null];
		$acct = ($this->accountFor)($accountId);

		if (!$acct instanceof ModuleCronAccount || $acct->accountId !== $accountId)
			{
			throw new \LogicException('ModuleReactionJob: the account parts are not for account ' . $accountId . '.');
			}

		$drawn = $acct->registry->drawn();

		if ($drawn === [])
			{
			return $out;
			}

		// Plans are read from saved trees, stamped with the engine's words, so
		// the words must be registered before the first plan is read.
		$fault = ($this->startEngine)();

		if ($fault !== null)
			{
			$this->logger->log('warning', 'Module reactions wait: the sheet engine could not start in BFM Cron.', ['why' => $fault]);
			$out['fault'] = $fault;

			return $out;
			}

		$faults = new ModuleFaults(fn (): PDO => $this->pdo, $this->logger, false);

		try
			{
			foreach ($drawn as $module)
				{
				if ($deadline !== null && microtime(true) >= $deadline)
					{
					$out['more'] = true;
					break;
					}

				$id = (string) $module['id'];

				try
					{
					$got = $acct->registry->actions($id, (string) $module['dir']);
					}
				catch (\Throwable $e)
					{
					// The sheets read at upload; a page drawing them counts and says
					// the same fault. Its events wait for it, as for a faulty module.
					$this->logger->logThrowable('warning', $e, 'Module `' . $id . '`: its reactions could not be read; its events wait.');
					continue;
					}

				if ($got['reactions'] === [])
					{
					$this->keepUp($accountId, $id);
					continue;
					}

				$r = $this->runModule($acct, $module, $got, $faults, $deadline);

				$out['ran']     += $r['ran'];
				$out['refused'] += $r['refused'];
				$out['skipped'] += $r['skipped'];
				$out['more']     = $out['more'] || $r['more'];
				}
			}
		finally
			{
			$faults->flush();
			}

		return $out;
		}

	/**
	 * M2 Part 4 step 4c (P4-Q2 A, see the header): one module caught up to the
	 * log entry $upto, right after a page's save wrote $line, one of its own
	 * lines. Nothing runs unless a reaction of the module listens to $line and
	 * the module is drawn for the account (on, ready, files unchanged, needs
	 * met). The page's save must be committed first (the caller checks).
	 *
	 * @return array{ran:int, refused:int, skipped:int, more:bool, fault:?string}
	 */
	public function runNow(int $accountId, string $moduleId, string $line, int $upto): array
		{
		$out = ['ran' => 0, 'refused' => 0, 'skipped' => 0, 'more' => false, 'fault' => null];

		if ($upto < 1 || !str_starts_with($line, $moduleId . '.'))
			{
			return $out;
			}

		$acct = ($this->accountFor)($accountId);

		if (!$acct instanceof ModuleCronAccount || $acct->accountId !== $accountId)
			{
			throw new \LogicException('ModuleReactionJob: the account parts are not for account ' . $accountId . '.');
			}

		$module = null;

		foreach ($acct->registry->drawn() as $m)
			{
			if ((string) $m['id'] === $moduleId)
				{
				$module = $m;
				break;
				}
			}

		if ($module === null)
			{
			return $out;
			}

		$fault = ($this->startEngine)();

		if ($fault !== null)
			{
			$out['fault'] = $fault;

			return $out;
			}

		$got = $acct->registry->actions($moduleId, (string) $module['dir']);

		if (!isset($got['reactions'][$line]))
			{
			return $out;
			}

		$faults = new ModuleFaults(fn (): PDO => $this->pdo, $this->logger, false);

		try
			{
			return $this->runModule($acct, $module, $got, $faults, null, $upto) + ['fault' => null];
			}
		finally
			{
			$faults->flush();
			}
		}

	// ----------------------------------------------------------- one module

	/**
	 * @param array{id:string,dir:string,version:string,settings:array<string,int|string>} $module
	 * @param array{plan:array<string,array<string,mixed>>,words:array<string,mixed>,reactions:array<string,array<string,mixed>>,cleanups:array<string,array<string,mixed>>} $got
	 * @param ?int $cap the newest log entry to read (runNow); null for every entry there is
	 * @return array{ran:int, refused:int, skipped:int, more:bool}
	 */
	private function runModule(ModuleCronAccount $acct, array $module, array $got, ModuleFaults $faults, ?float $deadline, ?int $cap = null): array
		{
		$out = ['ran' => 0, 'refused' => 0, 'skipped' => 0, 'more' => false];
		$id  = (string) $module['id'];

		// The log's action for each event: core's without `core.`, the module's own as they are.
		// U1 Part 0b: with the kinds of project module.json's `reactions` lets it run for ([]: every project).
		$byAction = [];
		$only     = (array) ($acct->registry->drawnManifests()[$id]['reactions'] ?? []);
		$quiet    = (array) ($acct->registry->drawnManifests()[$id]['reactions_quiet'] ?? []);

		foreach ($got['reactions'] as $event => $reaction)
			{
			$event = (string) $event;
			$byAction[str_starts_with($event, 'core.') ? substr($event, 5) : $event] = $reaction + ['kinds' => array_values((array) ($only[$event] ?? [])),
				'quiet' => in_array($event, $quiet, true)];
			}

		$cursor = $this->cursor($acct->accountId, $id);

		if ($cursor === null)
			{
			return $out;
			}

		$marks = implode(', ', array_fill(0, count($byAction), '?'));
		$read  = $this->pdo->prepare(
			'SELECT * FROM activity_log WHERE account_id = ? AND id > ? AND id <= ? AND action IN (' . $marks . ')'
			. ' ORDER BY id LIMIT ' . $this->batch
		);

		while (true)
			{
			if ($deadline !== null && microtime(true) >= $deadline)
				{
				$out['more'] = true;

				return $out;
				}

			$upto = $this->newest($acct->accountId);

			if ($cap !== null)
				{
				$upto = min($upto, $cap);
				}

			if ($upto <= $cursor)
				{
				return $out;
				}

			$read->execute(array_merge([$acct->accountId, $cursor, $upto], array_keys($byAction)));
			$rows = $read->fetchAll(PDO::FETCH_ASSOC);

			foreach ($rows as $r)
				{
				if ($deadline !== null && microtime(true) >= $deadline)
					{
					$out['more'] = true;

					return $out;
					}

				$done = $this->entry($acct, $module, $got, $byAction[(string) $r['action']], $r, $faults);
				$out[$done]++;
				$cursor = (int) $r['id'];
				}

			if (count($rows) < $this->batch)
				{
				// Nothing else up to $upto is anything this module hears.
				$this->pdo->prepare('UPDATE module_cursors SET last_log_id = :upto WHERE account_id = :a AND module_id = :m'
					. ' AND last_log_id < :upto2')->execute(['upto' => $upto, 'upto2' => $upto, 'a' => $acct->accountId, 'm' => $id]);

				return $out;
				}
			}
		}

	/**
	 * One log entry a reaction of this module listens to. 'ran', 'refused' or
	 * 'skipped' (a reaction's own line, an event with no person, or an entry
	 * another run took first); the cursor is past it either way.
	 *
	 * @param array{id:string,dir:string,version:string,settings:array<string,int|string>} $module
	 * @param array<string,mixed> $got      ModuleRegistry::actions() of the module
	 * @param array<string,mixed> $reaction its plan (SheetActions::reactions)
	 * @param array<string,mixed> $r        the activity_log row
	 */
	private function entry(ModuleCronAccount $acct, array $module, array $got, array $reaction, array $r, ModuleFaults $faults): string
		{
		$id     = (string) $module['id'];
		$logId  = (int) $r['id'];
		$tx     = new Transaction($this->pdo);
		$event  = self::eventOf($r, $id);
		$person = $event['person'];

		// P11-Q1 A: no reaction from a reaction's line. P11-Q2 A: no person, nothing runs.
		// U1 Part 0b (M3 decision 3 (b)): a reaction module.json names kinds for runs only on a project of one of them,
		// and is passed over quietly anywhere else (no refusal, nothing counted).
		if ((is_string($r['actor_label']) && str_starts_with($r['actor_label'], self::LABEL)) || $person === null
			|| !$this->kindAllows($acct->accountId, (array) ($reaction['kinds'] ?? []), $event['project']))
			{
			return $tx->run(fn (): string => $this->claim($acct->accountId, $id, $logId) ? $this->move($acct->accountId, $id, $logId, 'skipped') : 'skipped');
			}

		$run  = (string) $reaction['run'];
		$plan = $got['plan'][$run] ?? null;
		$why  = null;

		try
			{
			if (!is_array($plan))
				{
				throw new \LogicException('The reaction runs `' . $run . '`, which the module\'s plan does not hold.');
				}

			$done = $tx->run(function () use ($acct, $module, $got, $reaction, $plan, $event, $person, $logId, $id, &$why): string
				{
				if (!$this->claim($acct->accountId, $id, $logId))
					{
					return 'skipped';
					}

				$why = $this->refusal($acct, $module, $got, $reaction, $plan, $event);

				// U1 decisions item 10: module.json says a person without the action's permission is passed over quietly.
				if ($why === self::UNHELD)
					{
					$why = null;

					return $this->move($acct->accountId, $id, $logId, 'skipped');
					}

				if ($why !== null)
					{
					// Nothing saved: the refusal is written by the step below.
					return 'refused';
					}

				// ModuleSave's own step joins this one: the row, its line and the cursor together.
				$this->save($acct, $module, $got, $plan, $event['values'], $person, new Transaction($this->pdo));

				return $this->move($acct->accountId, $id, $logId, 'ran');
				});

			if ($done !== 'refused')
				{
				return $done;
				}
			}
		catch (Verbs\OnceTaken)
			{
			// M2 Part 7 step 7a (P7-Q5 A): the row `once` guards is there already, so there is nothing to
			// add. Skipped quietly: the cursor past it, no Site log line, nothing counted as a fault.
			return (new Transaction($this->pdo))->run(fn (): string => $this->claim($acct->accountId, $id, $logId)
				? $this->move($acct->accountId, $id, $logId, 'skipped') : 'skipped');
			}
		catch (\PDOException $e)
			{
			if (!self::isRefusal($e))
				{
				throw $e;
				}

			$why = 'the database refused the row (' . self::sqlReason($e) . ').';
			}
		catch (\Throwable $e)
			{
			$ref = $this->logger->logThrowable('error', $e, 'Module `' . $id . '`: a reaction to log entry ' . $logId . ' could not be saved.');
			$why = 'it could not be saved (' . $e->getMessage() . '; error log ref ' . $ref . ').';
			}

		$why = (string) $why;
		$tx  = new Transaction($this->pdo);

		$done = $tx->run(function () use ($acct, $module, $reaction, $r, $event, $person, $logId, $id, $why): string
			{
			if (!$this->claim($acct->accountId, $id, $logId))
				{
				return 'skipped';
				}

			$acct->log->withLabel(self::LABEL . $id)->record('module.reaction_refused', 'module', null, $event['project'], [
				'module' => $id,
				'event'  => (string) $reaction['event'],
				'action' => (string) $reaction['run'],
				'entry'  => $logId,
				'person' => $person,
				'reason' => mb_substr($why, 0, self::REASON_MAX, 'UTF-8'),
				], $this->moduleName($acct, $id));

			return $this->move($acct->accountId, $id, $logId, 'refused');
			});

		if ($done === 'refused')
			{
			$faults->counted($id, (string) $module['version'], 'A reaction to ' . $reaction['event'] . ' (log entry ' . $logId . ', for '
				. $this->personName($acct->accountId, (int) $person) . ') was refused and will not be tried again: ' . $why);
			}

		return $done;
		}

	/**
	 * Why the reaction may not run, or null; when null, $event['values']
	 * holds the fields to save.
	 *
	 * @param array<string,mixed> $module
	 * @param array<string,mixed> $got
	 * @param array<string,mixed> $reaction
	 * @param array<string,mixed> $plan
	 * @param array{person:?int,project:?int,item:?int,row:?int,rowTable:?string,values?:array<string,mixed>} $event
	 */
	private function refusal(ModuleCronAccount $acct, array $module, array $got, array $reaction, array $plan, array &$event): ?string
		{
		$allow  = (string) ($plan['allow'] ?? '');
		$scope  = $acct->engine->registry()->scopeOf($allow);
		$person = (int) $event['person'];
		$name   = $this->personName($acct->accountId, $person);

		if ($scope === null)
			{
			return 'its action `' . $plan['name'] . '` needs `' . $allow . '`, which nothing on this account has registered.';
			}

		if ($scope === PermissionRegistry::PROJECT && $event['project'] === null)
			{
			return 'its action needs `' . $allow . '` in a project, and the event has no project.';
			}

		$d = $scope === PermissionRegistry::PROJECT
			? $acct->engine->decide($person, $allow, $event['project'])
			: $acct->engine->decide($person, $allow);

		if (!$d['allowed'] && ($reaction['quiet'] ?? false) === true)
			{
			return self::UNHELD;
			}

		if (!$d['allowed'])
			{
			// The engine's step is a pattern (M1 Part 14 step 24h); filled with the account's word.
			return $name . ' does not have `' . $allow . '`' . ($scope === PermissionRegistry::PROJECT ? ' in that project' : '') . ': '
				. \Bfm\Core\Words\Words::fill((string) end($d['steps']), \Bfm\Core\Words\Words::ACCOUNT);
			}

		$id      = (string) $module['id'];
		$checked = ModuleActions::eventValues($plan, (array) $got['words'], (array) $reaction['with'],
			['person' => $event['person'], 'project' => $event['project'], 'item' => $event['item'], 'row' => $event['row']],
			$event['rowTable'],
			fn (string $table, int $rowId): bool => (new ModuleRows($this->pdo, $acct->tenant, 'm_' . $id . '_' . $table, [],
				['sql' => '1 = 1', 'params' => []]))->present($rowId),
			// Engine 1.8.0 (M2 Part 4 step 4c): `$event.row.<column>` reads the line's row, the
			// account's own (ModuleRows binds it) and out of the bin, every column install.cbs gives.
			function (string $table, int $rowId) use ($acct, $module, $id): ?array
				{
				$info = $acct->registry->tableInfo($id, (string) $module['dir'], $table);

				if ($info === null)
					{
					return null;
					}

				$columns = (array) $info['columns'];
				$found   = (new ModuleRows($this->pdo, $acct->tenant, 'm_' . $id . '_' . $table, $columns,
					['sql' => '1 = 1', 'params' => []]))->select(array_merge(['id'], array_keys($columns)), [['id', '=', $rowId]], 1);

				return $found[0] ?? null;
				});

		if ($checked['errors'] !== [])
			{
			return implode(' ', $checked['errors']);
			}

		$event['values'] = $checked['values'];

		return null;
		}

	/**
	 * The row, through ModuleSave, as the event's person (P11-Q2 A).
	 *
	 * @param array<string,mixed> $module
	 * @param array<string,mixed> $got
	 * @param array<string,mixed> $plan
	 * @param array<string,mixed> $values
	 */
	private function save(ModuleCronAccount $acct, array $module, array $got, array $plan, array $values, int $person, Transaction $tx): void
		{
		$id    = (string) $module['id'];
		$table = (string) $plan['table'];
		$info  = $acct->registry->tableInfo($id, (string) $module['dir'], $table);

		if ($info === null)
			{
			throw new \LogicException('install.cbs declares no table `' . $table . '`.');
			}

		$shows = $got['words'][$table]['shows'] ?? null;

		(new ModuleSave($this->pdo, $acct->tenant, $tx, $acct->log->automatic(self::LABEL . $id, $person)))->save(
			$id,
			$plan,
			// An add writes no condition: the scope is used only to read a row back.
			['name' => 'm_' . $id . '_' . $table, 'scope' => ['sql' => '1 = 1', 'params' => []], 'columns' => $info['columns'],
				'owned' => (bool) ($info['owned'] ?? false)],
			is_string($shows) ? $shows : null,
			null,
			$values,
			$person,
			null,
		);
		}

	// ------------------------------------------------------------- the event

	/**
	 * What an entry carries as an event (the header).
	 *
	 * @param array<string,mixed> $r an activity_log row
	 * @return array{person:?int,project:?int,item:?int,row:?int,rowTable:?string}
	 */
	public static function eventOf(array $r, string $module): array
		{
		$int    = static fn (mixed $v): ?int => $v === null || (int) $v < 1 ? null : (int) $v;
		$action = (string) $r['action'];
		$type   = (string) $r['target_type'];
		$target = $int($r['target_id'] ?? null);
		$out    = ['person' => $int($r['for_user_id'] ?? null) ?? $int($r['actor_user_id'] ?? null), 'project' => $int($r['project_id'] ?? null),
			'item' => null, 'row' => null, 'rowTable' => null];

		if ($action === 'member.added' || $action === 'member.removed')
			{
			$out['person'] = $type === 'user' ? $target : null;
			}
		elseif (str_starts_with($action, 'item.'))
			{
			$out['item'] = $type === 'item' ? $target : null;
			}
		elseif (str_starts_with($action, $module . '.'))
			{
			$out['row']      = $target;
			$out['rowTable'] = str_starts_with($type, $module . '_') ? substr($type, strlen($module) + 1) : null;
			}

		return $out;
		}

	// --------------------------------------------------------------- cursors

	/**
	 * The module's cursor. None yet: made at the newest entry (it hears what
	 * happens from now on, P11-Q3 A) and null returned.
	 */
	private function cursor(int $accountId, string $module): ?int
		{
		$s = $this->pdo->prepare('SELECT last_log_id FROM module_cursors WHERE account_id = :a AND module_id = :m');
		$s->execute(['a' => $accountId, 'm' => $module]);
		$at = $s->fetchColumn();

		if ($at !== false)
			{
			return (int) $at;
			}

		$this->pdo->prepare('INSERT INTO module_cursors (account_id, module_id, last_log_id) VALUES (:a, :m, :at)'
			. ' ON DUPLICATE KEY UPDATE last_log_id = last_log_id')->execute(['a' => $accountId, 'm' => $module, 'at' => $this->newest($accountId)]);

		return null;
		}

	/**
	 * Whether a reaction limited to $kinds (module.json `reactions`, U1 Part
	 * 0b) runs for an entry about $projectId: always when $kinds is empty;
	 * otherwise only when the project is the account's and its kind is one of
	 * them. No project, or one gone: no.
	 *
	 * @param list<string> $kinds
	 */
	private function kindAllows(int $accountId, array $kinds, ?int $projectId): bool
		{
		if ($kinds === [])
			{
			return true;
			}

		if ($projectId === null)
			{
			return false;
			}

		$st = $this->pdo->prepare('SELECT kind FROM projects WHERE account_id = :a AND id = :p');
		$st->execute(['a' => $accountId, 'p' => $projectId]);
		$kind = $st->fetchColumn();

		return is_string($kind) && in_array($kind, $kinds, true);
		}

	/** A module with no reactions: its cursor at the newest entry (see the header). */
	private function keepUp(int $accountId, string $module): void
		{
		$at = $this->newest($accountId);

		$this->pdo->prepare('INSERT INTO module_cursors (account_id, module_id, last_log_id) VALUES (:a, :m, :at)'
			. ' ON DUPLICATE KEY UPDATE last_log_id = GREATEST(last_log_id, :at2)')->execute(['a' => $accountId, 'm' => $module, 'at' => $at,
			'at2' => $at]);
		}

	/** Locks the cursor; true when the entry is still ahead of it (no other run took it). */
	private function claim(int $accountId, string $module, int $logId): bool
		{
		$s = $this->pdo->prepare('SELECT last_log_id FROM module_cursors WHERE account_id = :a AND module_id = :m FOR UPDATE');
		$s->execute(['a' => $accountId, 'm' => $module]);
		$at = $s->fetchColumn();

		return $at !== false && (int) $at < $logId;
		}

	/** Moves the cursor to the entry (inside the claim's step); returns $state. */
	private function move(int $accountId, string $module, int $logId, string $state): string
		{
		$this->pdo->prepare('UPDATE module_cursors SET last_log_id = :id WHERE account_id = :a AND module_id = :m')
			->execute(['id' => $logId, 'a' => $accountId, 'm' => $module]);

		return $state;
		}

	private function newest(int $accountId): int
		{
		$s = $this->pdo->prepare('SELECT COALESCE(MAX(id), 0) FROM activity_log WHERE account_id = :a');
		$s->execute(['a' => $accountId]);

		return (int) $s->fetchColumn();
		}

	// -------------------------------------------------------------- the rest

	/**
	 * Accounts with a module switched on. NOT TENANT-SCOPED (P-4*).
	 *
	 * @return list<int>
	 */
	private function accountIds(): array
		{
		return array_map('intval', $this->pdo->query(
			'SELECT DISTINCT account_id FROM account_modules WHERE on_at IS NOT NULL AND off_at IS NULL ORDER BY account_id'
		)->fetchAll(PDO::FETCH_COLUMN));
		}

	/**
	 * A database refusal of this one row, not of the database: bad data
	 * (22), a key or a unique value (23: a person, project or item removed
	 * since), or a table or column the module's tables lack (42). Anything
	 * else is tried again next sweep.
	 */
	private static function isRefusal(\PDOException $e): bool
		{
		$state = (string) ($e->errorInfo[0] ?? $e->getCode());

		return str_starts_with($state, '22') || str_starts_with($state, '23') || str_starts_with($state, '42');
		}

	/** The database's reason, short: its own code and message, one line. */
	private static function sqlReason(\PDOException $e): string
		{
		$text = trim((string) preg_replace('/\s+/', ' ', (string) ($e->errorInfo[2] ?? $e->getMessage())));

		return (string) ($e->errorInfo[0] ?? $e->getCode()) . ': ' . mb_substr($text, 0, 200, 'UTF-8');
		}

	/** A module's name from module.json, as drawn for the account; its id otherwise. */
	private function moduleName(ModuleCronAccount $acct, string $id): string
		{
		return (string) ($acct->registry->drawnManifests()[$id]['name'] ?? $id);
		}

	/** A person's name on this account, or #id. */
	private function personName(int $accountId, int $userId): string
		{
		$s = $this->pdo->prepare('SELECT display_name FROM users WHERE account_id = :a AND id = :u');
		$s->execute(['a' => $accountId, 'u' => $userId]);
		$name = $s->fetchColumn();

		return is_string($name) && $name !== '' ? $name : '#' . $userId;
		}
	}
