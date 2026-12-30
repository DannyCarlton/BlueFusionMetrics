<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\PermissionRegistry;
use Bfm\Core\Words\Words;

/**
 * The "why" page's module lines (M1 Part 13 step 23d; M1-P13-QUESTIONS-
 * PROPOSED.md, P13-Q8 A and P13-Q9 A), for AccessReport through the closure
 * core/services.php hands it.
 *
 * ---------------------------------------------------------------------------
 * lines(): ONE LINE PER OWNED TABLE OF EACH MODULE ON HERE (P13-Q8 A)
 * ---------------------------------------------------------------------------
 *     Answers (Open Schoolhouse, owner-only): sees their own; Ben's and
 *     Cara's (responsible for them); every row in Algebra 1 and 2 projects
 *     you cannot see (holds See every grade there)
 *
 * Worked out by OwnerRule for the person the page is about, not the reader:
 * an OwnerRule built here whose closures ask PermissionEngine about that
 * person (a site "see all" site-wide; a project one in each project the
 * person may see) and UserLinkStore for the people they are responsible for.
 * The same facts() the reads turn into SQL (SheetHostBfm::scope()), and the
 * same seesEvery() that sees() is made of, so the page cannot say other than
 * what a read would do. As AccessReport's own answers, a report is about the
 * person asked for, never "whom I act for".
 *
 * With a project chosen, a table with a `project` column is answered for that
 * project only ("every row in this project (holds X here)", or "not every row
 * in this project (needs X here)"). A table with none keeps its site-wide
 * answer and says its rows are in no project.
 *
 * A project named is one the page's READER may see (PermissionEngine::
 * visibleProjectIds for the person logged in; rule 7). The rest are counted:
 * "2 projects you cannot see". Stricter than the page's project picker, which
 * shows every name to a holder of roles.manage (B3 Q4 B): this line names only
 * what the reader could open.
 *
 * WHICH TABLES. Read from the database, as ModuleRowWho and ModuleKinds find
 * them (information_schema): every m_<id>_<table> of a module drawn for this
 * account with a `person_id` column (only an owned table has one,
 * ModuleTables), the site's link tables (a `row_id` column) left out. Its
 * `project` column is its one key to projects; a table with two is one no read
 * can use (SheetHostBfm refuses it) and gets no line. `see_all` and the
 * table's words come from the drawn module.json. The table's name on the line
 * is ModuleManifest::tableWord()'s plural (the line is about all its rows):
 * its `plural` (P14-Q11 A), else the title of its row page, else its name,
 * capitalised.
 * Drawn modules in drawn order, each module's tables by name.
 *
 * ---------------------------------------------------------------------------
 * notShown(): ONE LINE PER MODULE NOT WORKING HERE (P13-Q9 A)
 * ---------------------------------------------------------------------------
 *     Not shown: Open Schoolhouse is off for this account (12 permissions)
 *
 * From ModuleRegistry::notWorking(), which says why each module on the site
 * draws nothing for this account. Their permissions are not registered, so
 * they are already absent from the yes/no lists; this says why.
 *
 * Machinery: never on Deps. Asks the database only for the table list, once.
 */
final class ModuleWhy
	{
	/** A module table's full name: its module id (no _), then the table. */
	private const TABLE = '/\Am_([a-z][a-z0-9]{1,11})_([a-z][a-z0-9_]*)\z/';

	/** A column name. */
	private const COLUMN = '/\A[a-z][a-z0-9_]{0,63}\z/';

	/** @var array<string,array<string,?string>>|null module id => owned table => its project column (null: none) */
	private ?array $owned = null;

	/**
	 * @param \Closure():\PDO             $db             the connection, asked for only when the tables are read
	 * @param \Closure(int):list<int>     $responsibleFor the people a person is responsible for (UserLinkStore)
	 */
	public function __construct(
		private readonly ModuleRegistry $registry,
		private readonly \Closure $db,
		private readonly PermissionEngine $engine,
		private readonly \Closure $responsibleFor,
	)
		{
		}

	/**
	 * The "Modules" lines for $person (see the header). $reader is the person
	 * logged in, whose projects may be named; $nameOf names a person.
	 *
	 * Words (M1 Part 14 step 24g; P14-Q4 A): "this project" is the chosen
	 * project's word; a line about many projects, or ones the reader may not
	 * see, takes the account's own word (bfm_label(..., 0)).
	 *
	 * @param \Closure(int):string $nameOf
	 * @return list<array{module:string,moduleName:string,table:string,label:string,text:string}>
	 */
	public function lines(int $person, ?int $projectId, int $reader, \Closure $nameOf): array
		{
		$manifests = $this->registry->drawnManifests();

		if ($manifests === [])
			{
			return [];
			}

		$owned = $this->owned();
		$rule  = new OwnerRule(
			static fn (): int => $person,
			$this->responsibleFor,
			fn (string $permission): bool => $this->holds($person, $permission, null),
			fn (string $permission): array => array_values(array_filter(
				$this->engine->visibleProjectIds($person),
				fn (int $id): bool => $this->holds($person, $permission, $id),
				)),
			);

		$readerSees = array_flip($this->engine->visibleProjectIds($reader));
		$here       = $projectId === null ? null : bfm_label('project', false, true, $projectId);
		$any        = bfm_label('project', false, true, Words::ACCOUNT);
		$out        = [];

		foreach ($manifests as $id => $manifest)
			{
			foreach ($owned[(string) $id] ?? [] as $suffix => $column)
				{
				$t      = (array) ($manifest['tables'][$suffix] ?? []);
				$seeAll = is_string($t['see_all'] ?? null) && $t['see_all'] !== '' ? (string) $t['see_all'] : null;
				$facts  = $rule->facts($seeAll, $column !== null);
				$label  = $seeAll === null ? '' : (string) ($this->engine->registry()->get($seeAll)['label'] ?? $seeAll);
				$parts  = ['sees their own'];

				$others = [];

				foreach ($facts['people'] as $uid)
					{
					if ($uid !== $person)
						{
						$others[] = $nameOf($uid) . '\'s';
						}
					}

				if ($others !== [])
					{
					sort($others, SORT_NATURAL | SORT_FLAG_CASE);
					$parts[] = self::andList($others) . ' (responsible for them)';
					}

				if ($seeAll === null)
					{
					$parts[] = 'nobody sees every row (the module gives no permission for it)';
					}
				elseif ($column === null)
					{
					$parts[] = OwnerRule::seesEvery($facts, null) ? 'every row (holds ' . $label . ')' : 'not every row (needs ' . $label . ')';

					if ($projectId !== null)
						{
						$parts[] = 'its rows are in no ' . $any;
						}
					}
				elseif ($projectId !== null)
					{
					$parts[] = OwnerRule::seesEvery($facts, $projectId)
						? 'every row in this ' . $here . ' (holds ' . $label . ' here)'
						: 'not every row in this ' . $here . ' (needs ' . $label . ' here)';
					}
				else
					{
					$named  = [];
					$hidden = 0;

					foreach ($facts['projects'] as $pid)
						{
						if (isset($readerSees[$pid]))
							{
							$named[] = (string) ($this->engine->project($pid)['name'] ?? ('#' . $pid));
							}
						else
							{
							$hidden++;
							}
						}

					sort($named, SORT_NATURAL | SORT_FLAG_CASE);

					if ($hidden > 0)
						{
						$named[] = number_format($hidden) . ' ' . bfm_label('project', $hidden !== 1, true, Words::ACCOUNT) . ' you cannot see';
						}

					$parts[] = $named === []
						? 'not every row in any ' . $any . ' (needs ' . $label . ' in the ' . $any . ')'
						: 'every row in ' . self::andList($named) . ' (holds ' . $label . ' there)';
					}

				$name  = ModuleManifest::tableWord($manifest, (string) $suffix, true);
				$out[] = [
					'module'     => (string) $id,
					'moduleName' => (string) $manifest['name'],
					'table'      => (string) $suffix,
					'label'      => $name,
					'text'       => $name . ' (' . $manifest['name'] . ', owner-only): ' . implode('; ', $parts),
					];
				}
			}

		return $out;
		}

	/**
	 * The "Not shown" lines (see the header), one per module on the site that
	 * draws nothing here, by id.
	 *
	 * @return list<array{module:string,name:string,why:string,text:string}>
	 */
	public function notShown(): array
		{
		$out = [];

		foreach ($this->registry->notWorking() as $m)
			{
			$other = (string) ($m['otherName'] ?? $m['other'] ?? '');
			$why   = match ($m['why'])
				{
				'off'           => 'is off for this account',
				'site_off'      => 'is not loaded: modules are switched off for the whole site',
				'needs_tables'  => 'needs its tables made',
				'needs_update'  => 'needs its tables updated',
				'core'          => 'needs a newer BlueFusionMetrics',
				'needs'         => 'needs ' . $other . ', which ' . match ($m['otherState'])
					{
					'off'     => 'is off',
					'missing' => 'is not ready on this site',
					default   => 'is not working here',
					},
				'needs_version' => 'needs ' . $other . ' ' . (string) $m['version'] . ' or later',
				default         => 'is faulty',
				};

			$n     = $m['permissions'];
			$count = $n === null ? '' : ' (' . ($n === 0 ? 'no permissions' : number_format($n) . ' permission' . ($n === 1 ? '' : 's')) . ')';

			$out[] = [
				'module' => $m['id'],
				'name'   => $m['name'],
				'why'    => $m['why'],
				'text'   => 'Not shown: ' . $m['name'] . ' ' . $why . $count,
				];
			}

		return $out;
		}

	/**
	 * "A", "A and B", "A, B and C".
	 *
	 * @param list<string> $words at least one
	 */
	public static function andList(array $words): string
		{
		$words = array_values(array_map('strval', $words));
		$last  = array_pop($words);

		return $words === [] ? (string) $last : implode(', ', $words) . ' and ' . $last;
		}

	// ----------------------------------------------------------- internals

	/**
	 * A permission held by the person, asked in the scope it has, as
	 * ModuleRowWho asks: in $projectId for a project permission (none: no),
	 * site-wide for a site one. A name not registered is no, and never reaches
	 * the engine's warning.
	 */
	private function holds(int $userId, string $permission, ?int $projectId): bool
		{
		$scope = $this->engine->registry()->scopeOf($permission);

		if ($scope === PermissionRegistry::PROJECT)
			{
			return $projectId !== null && $this->engine->allows($userId, $permission, $projectId);
			}

		if ($scope === PermissionRegistry::SITE)
			{
			return $this->engine->allows($userId, $permission);
			}

		return false;
		}

	/**
	 * Every module table with a `person_id` column and no `row_id` column, by
	 * module and table, with its one key to projects (null: none). A table
	 * with two keys to projects is left out (see the header). Read once.
	 *
	 * @return array<string,array<string,?string>>
	 */
	private function owned(): array
		{
		if ($this->owned !== null)
			{
			return $this->owned;
			}

		$pdo  = ($this->db)();
		$keys = [];

		foreach ($pdo->query(
			"SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE
			 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'm\\_%' AND REFERENCED_TABLE_SCHEMA = DATABASE()
			   AND REFERENCED_TABLE_NAME = 'projects' AND REFERENCED_COLUMN_NAME = 'id'"
		)->fetchAll(\PDO::FETCH_ASSOC) as $r)
			{
			$keys[(string) $r['t']][] = (string) $r['c'];
			}

		$this->owned = [];

		// One read for both columns, not a join: a join of information_schema's tables scans every database (12-30).
		$has = [];

		foreach ($pdo->query(
			"SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS
			 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'm\\_%' AND COLUMN_NAME IN ('person_id', 'row_id')
			 ORDER BY TABLE_NAME"
		)->fetchAll(\PDO::FETCH_ASSOC) as $r)
			{
			$has[(string) $r['t']][strtolower((string) $r['c'])] = true;
			}

		foreach ($has as $table => $columns)
			{
			$table = (string) $table;

			if (!isset($columns['person_id']) || isset($columns['row_id']))
				{
				continue;
				}

			if (strlen($table) > 64 || preg_match(self::TABLE, $table, $m) !== 1)
				{
				continue;
				}

			$columns = array_values(array_unique($keys[$table] ?? []));

			if (count($columns) > 1 || ($columns !== [] && preg_match(self::COLUMN, $columns[0]) !== 1))
				{
				continue;
				}

			$this->owned[$m[1]][$m[2]] = $columns[0] ?? null;
			}

		return $this->owned;
		}
	}
