<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Db\Transaction;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Projects\ProjectTree;

/**
 * Module rows in a project's bin (M1 Part 10 step 19d; P10-Q6 A). What the
 * project's Bin page and its restore and "Delete for good" get, through
 * Deps::moduleBin().
 *
 * A remove sends a row whose `project` column is filled to that project's
 * bin (ModuleSave, 19b): `deleted_at` and `deleted_by_id` set, the row
 * hidden from every read. Here:
 *
 *   list()      the project's binned module rows the reader could restore,
 *               under each module's name (module.json `name`), each by its
 *               `shows` value (#<id> when the table shows none; for a
 *               `person` column, that person's name when the reader may be
 *               shown it here, PersonNames, else #<id>: M2 Part 7, P7-Q10
 *               A; the Site log names such a row #<id>), with when
 *               and by whom it was binned and the day it goes for good
 *   restore()   out of the bin: by a holder of the `allow` of one of the
 *               remove actions on its table, in that project (a site
 *               permission is asked site-wide), and for a `rows own`
 *               action only the reader's own row; never in an archived
 *               project or one in the bin (core's rule for items). Logged
 *               module.row_restored
 *   purgeRow()  the row for the "Delete for good" page: settings.manage
 *   purgeNow()  removed for good now: settings.manage and the name typed
 *               exactly, as core's items and discussions. Logged
 *               module.row_purged. Its comments (with their files) and its
 *               files go first, in the same step (M1 Part 10b step 20c,
 *               ModuleThingPurger through $purgeThings): their links are
 *               RESTRICT on the row, so the database refuses otherwise
 *
 * Rows whose days are up are removed by the cleanup job (CleanupJob::
 * purgeModuleRows), as core's binned things are.
 *
 * WHICH ROWS A READER REACHES. Every read here is held to the host's bin
 * condition (SheetHostBfm::binScope): the same as every sheet read except
 * that the row is binned. So a binned row is listed, restored or deleted for
 * good only by someone who could read it were it not binned; on an `owned`
 * table that is OwnerRule's (their own rows, those of people they are
 * responsible for, every row with the table's "see all"). The reader is the
 * person acted for, as on every module page.
 *
 * The row is read again inside the step, locked, so two people restoring
 * or deleting at once cannot both act on it; a row gone, no longer binned
 * or now in another project is a 404.
 *
 * Machinery for the page functions: it holds no database handle; ModuleRows
 * (a TenantRepository) is made for each table through the $rows closure.
 */
final class ModuleBin
	{
	/** The most rows of one table one Bin page lists. */
	public const PER_TABLE = 200;

	/**
	 * @param \Closure(string, array<string,string>, array{sql:string,params:list<mixed>}):ModuleRows $rows
	 *        one module table's rows, by full name, columns and read condition
	 * @param \Closure():int $binDays how long the bin keeps things (projects.bin_days)
	 * @param \Closure(?int):?string $personName a person's name, for "by"
	 * @param (\Closure(string, int):void)|null $purgeThings removes what hangs on one row (its comments
	 *        and files), given the table's full name and the row, in the caller's transaction
	 *        (ModuleThingPurger::purgeRows); null: nothing hangs on any row here
	 * @param (\Closure(int, int):?string)|null $personNames a person's name when the reader may be shown
	 *        it in this project (PersonNames::name), for a table whose `shows` is a `person` column (M2 Part
	 *        7, P7-Q10 A); null: such a row is named #<id>
	 */
	public function __construct(
		private readonly ModulePoints $points,
		private readonly ModuleRegistry $registry,
		private readonly Permissions $permissions,
		private readonly PermissionEngine $engine,
		private readonly Transaction $transaction,
		private readonly ActivityLog $log,
		private readonly \Closure $rows,
		private readonly \Closure $binDays,
		private readonly \Closure $personName,
		private readonly ?\Closure $purgeThings = null,
		private readonly ?\Closure $personNames = null,
	)
		{
		}

	/**
	 * The project's binned module rows the reader could restore, by module in
	 * the order modules are drawn, latest first within each table. The caller
	 * has checked the project (ProjectService::head). In an archived project,
	 * or one in the bin, nobody could restore one, so none is listed.
	 *
	 * @return list<array{module:string, name:string, rows:list<array{table:string, id:int, title:string, deletedAt:string, deletedByName:?string, removedOn:string}>}>
	 */
	public function list(int $projectId): array
		{
		if (!$this->workable($projectId))
			{
			return [];
			}

		$days     = ($this->binDays)();
		$names    = $this->moduleNames();
		$sections = [];

		foreach ($this->points->binTables() as $t)
			{
			if (!$this->mayRestore($t, $projectId, null))
				{
				continue;
				}

			$want = $t['shows'] === null ? [] : [$t['shows']];

			if ($t['owned'])
				{
				$want[] = 'person_id';
				}

			foreach ($this->rowsOf($t)->binned($t['project'], $projectId, $want, self::PER_TABLE) as $row)
				{
				if (!$this->mayRestore($t, $projectId, $row))
					{
					continue;
					}

				$at = (string) $row['deleted_at'];

				$sections[$t['module']] ??= ['module' => $t['module'], 'name' => $names[$t['module']] ?? $t['module'], 'rows' => []];
				$sections[$t['module']]['rows'][] = [
					'table'         => $t['table'],
					'id'            => (int) $row['id'],
					'title'         => $this->title($t, $row, $projectId),
					'deletedAt'     => $at,
					'deletedByName' => ($this->personName)($row['deleted_by_id'] === null ? null : (int) $row['deleted_by_id']),
					'removedOn'     => (new \DateTimeImmutable($at, new \DateTimeZone('UTC')))->modify("+{$days} days")->format('Y-m-d'),
					];
				}
			}

		foreach ($sections as $id => $section)
			{
			usort($section['rows'], static fn (array $a, array $b): int => [$b['deletedAt'], $b['id']] <=> [$a['deletedAt'], $a['id']]);
			$sections[$id] = $section;
			}

		return array_values($sections);
		}

	/**
	 * Takes one row out of the bin. Its name, for the notice.
	 *
	 * @throws NotFound the module, the table or the row is not one in this project's bin the reader may see
	 * @throws Forbidden the reader holds none of the table's remove permissions there (or, for `rows own`, it is not theirs)
	 * @throws ModuleRefused the project is archived
	 */
	public function restore(int $projectId, string $module, string $table, int $rowId): string
		{
		$t = $this->table($module, $table);

		if (!$this->workable($projectId))
			{
			throw ModuleRefused::one('This ' . bfm_label('project', false, true) . ' is archived. Unarchive it to restore things in it.');
			}

		$rows = $this->rowsOf($t);

		return $this->transaction->run(function () use ($t, $rows, $projectId, $rowId): string
			{
			$row = $this->locked($t, $rows, $projectId, $rowId);

			if (!$this->mayRestore($t, $projectId, $row))
				{
				throw new Forbidden('You do not have permission to do that here.');
				}

			$rows->restore($rowId);
			$this->log->record('module.row_restored', self::kind($t), $rowId, $projectId, [], self::name($t, $row));

			return $this->title($t, $row, $projectId);
			});
		}

	/**
	 * The binned row for the "Delete for good" page: settings.manage.
	 *
	 * @return array{module:string, name:string, table:string, id:int, title:string, deletedAt:string, deletedByName:?string}
	 * @throws NotFound|Forbidden
	 */
	public function purgeRow(int $projectId, string $module, string $table, int $rowId): array
		{
		$this->permissions->require('settings.manage');
		$t    = $this->table($module, $table);
		$rows = $this->rowsOf($t);

		$row = $this->transaction->run(fn (): array => $this->locked($t, $rows, $projectId, $rowId));

		return [
			'module'        => $t['module'],
			'name'          => $this->moduleNames()[$t['module']] ?? $t['module'],
			'table'         => $t['table'],
			'id'            => $rowId,
			'title'         => $this->title($t, $row, $projectId),
			'deletedAt'     => (string) $row['deleted_at'],
			'deletedByName' => ($this->personName)($row['deleted_by_id'] === null ? null : (int) $row['deleted_by_id']),
			];
		}

	/**
	 * Removes one binned row for good, now: settings.manage, its name typed
	 * exactly. Its name.
	 *
	 * @throws NotFound|Forbidden
	 * @throws ModuleRefused the name typed does not match (field confirm_title)
	 */
	public function purgeNow(int $projectId, string $module, string $table, int $rowId, string $typedName): string
		{
		$this->permissions->require('settings.manage');
		$t    = $this->table($module, $table);
		$rows = $this->rowsOf($t);

		return $this->transaction->run(function () use ($t, $rows, $projectId, $rowId, $typedName): string
			{
			$row  = $this->locked($t, $rows, $projectId, $rowId);
			$name = $this->title($t, $row, $projectId);

			if (trim($typedName) !== $name)
				{
				throw ModuleRefused::one('Type its name exactly to confirm.', 'confirm_title');
				}

			if ($this->purgeThings !== null)
				{
				($this->purgeThings)($t['name'], $rowId);
				}

			$rows->delete($rowId);
			$this->log->record('module.row_purged', self::kind($t), $rowId, $projectId, ['how' => 'deleted for good'], self::name($t, $row));

			return $name;
			});
		}

	// ----------------------------------------------------------- internals

	/**
	 * The table as the bin sees it, for a module drawn here; 404 otherwise.
	 *
	 * @return array{module:string,table:string,name:string,scope:array{sql:string,params:list<mixed>},columns:array<string,string>,owned:bool,project:string,shows:?string,removes:list<array{allow:string,rows:?string}>}
	 */
	private function table(string $module, string $table): array
		{
		if (preg_match('/\A[a-z][a-z0-9]{1,11}\z/', $module) !== 1 || preg_match('/\A[a-z][a-z0-9_]*\z/', $table) !== 1)
			{
			throw new NotFound();
			}

		foreach ($this->points->binTables($module) as $t)
			{
			if ($t['table'] === $table)
				{
				return $t;
				}
			}

		throw new NotFound();
		}

	/**
	 * The row, read again and locked through the bin condition, in this
	 * project's bin; 404 otherwise.
	 *
	 * @param array<string,mixed> $t
	 * @return array<string,mixed>
	 */
	private function locked(array $t, ModuleRows $rows, int $projectId, int $rowId): array
		{
		$want = [$t['project'], 'deleted_at', 'deleted_by_id'];

		if ($t['shows'] !== null)
			{
			$want[] = $t['shows'];
			}

		if ($t['owned'])
			{
			$want[] = 'person_id';
			}

		$row = $rowId < 1 ? null : $rows->lock($rowId, $want);

		if ($row === null || (int) ($row[$t['project']] ?? 0) !== $projectId || $row['deleted_at'] === null)
			{
			throw new NotFound();
			}

		return $row;
		}

	/**
	 * Whether the reader may restore a row of this table in this project:
	 * they hold the `allow` of one of its remove actions there, and for a
	 * `rows own` action the row is theirs. With no row: whether they could
	 * restore any (a table skipped without a query).
	 *
	 * @param array<string,mixed>       $t
	 * @param array<string,mixed>|null $row
	 */
	private function mayRestore(array $t, int $projectId, ?array $row): bool
		{
		if (!$this->workable($projectId))
			{
			return false;
			}

		$reader = (int) ($this->permissions->projectSubjectId() ?? 0);

		foreach ($t['removes'] as $r)
			{
			if (!$this->holds($r['allow'], $projectId))
				{
				continue;
				}

			if ($r['rows'] === 'own' && $row !== null && (!$t['owned'] || (int) ($row['person_id'] ?? 0) !== $reader || $reader < 1))
				{
				continue;
				}

			return true;
			}

		return false;
		}

	/** A permission, in the project when it is a project permission, else site-wide. */
	private function holds(string $permission, int $projectId): bool
		{
		$scope = $permission === '' ? null : $this->engine->registry()->scopeOf($permission);

		return match ($scope)
			{
			'project' => $this->permissions->can($permission, $projectId),
			'site'    => $this->permissions->can($permission),
			default   => false,
			};
		}

	/** Not archived and not in the bin, the project or one above it (core's rule for restoring). */
	private function workable(int $projectId): bool
		{
		$tree = $this->engine->projects();

		return isset($tree[$projectId])
			&& ProjectTree::firstWith($tree, $projectId, 'deletedAt') === null
			&& ProjectTree::firstWith($tree, $projectId, 'archivedAt') === null;
		}

	/** @param array<string,mixed> $t */
	private function rowsOf(array $t): ModuleRows
		{
		return ($this->rows)($t['name'], $t['columns'], $t['scope']);
		}

	/** @return array<string,string> module id => its name in module.json */
	private function moduleNames(): array
		{
		$out = [];

		foreach ($this->registry->drawnManifests() as $id => $m)
			{
			$out[(string) $id] = is_string($m['name'] ?? null) && $m['name'] !== '' ? $m['name'] : (string) $id;
			}

		return $out;
		}

	/**
	 * The row's name on the Bin page and the "Delete for good" page (the name typed there): name()'s, except
	 * that a `person` column as `shows` gives that person's name when the reader may be shown it in this
	 * project (PersonNames), else #<id> (M2 Part 7, P7-Q10 A).
	 *
	 * @param array<string,mixed> $t
	 * @param array<string,mixed> $row
	 */
	private function title(array $t, array $row, int $projectId): string
		{
		if ($t['shows'] === null || ($t['columns'][$t['shows']] ?? null) !== 'person')
			{
			return self::name($t, $row);
			}

		$person = (int) ($row[$t['shows']] ?? 0);
		$name   = $person > 0 && $this->personNames !== null ? ($this->personNames)($person, $projectId) : null;

		return is_string($name) && $name !== '' ? $name : '#' . (int) $row['id'];
		}

	/**
	 * The thing's name: its `shows` value, or #<id> (ModuleSave's rule; a `person` column as `shows`: #<id>,
	 * as the Site log names it).
	 *
	 * @param array<string,mixed> $t
	 * @param array<string,mixed> $row
	 */
	private static function name(array $t, array $row): string
		{
		$value = $t['shows'] === null || ($t['columns'][$t['shows']] ?? null) === 'person' ? null : ($row[$t['shows']] ?? null);

		return $value === null || (string) $value === '' ? '#' . (int) $row['id'] : (string) $value;
		}

	/** The log's kind of thing for a row of this table: <id>_<table> (finding 5). */
	private static function kind(array $t): string
		{
		return $t['module'] . '_' . $t['table'];
		}
	}
