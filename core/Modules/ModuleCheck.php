<?php
declare(strict_types=1);

namespace Bfm\Core\Modules;

use CodeBaseEngine\SheetActions;
use CodeBaseEngine\SheetInstaller;
use CodeBaseEngine\SheetParser;
use CodeBaseEngine\SheetRegistry;
use CodeBaseEngine\SheetWalker;

use Bfm\Core\Db\Schema\SchemaViolation;
use Bfm\Core\Permissions\PermissionRegistry;

/**
 * Everything the Modules page checks in a module's folder before an Owner
 * may add or accept it, and what the review page shows (M1 Part 5 step 12;
 * section 5's upload checks, P-2 A, P-4 A, P-6 A, P-8 A, P5-Q2 A, P5-Q4 A).
 *
 * Asks no database: the caller hands in what the site has (its modules'
 * versions and states, the steps already recorded for this module), so
 * bin/m1-selftest.php can drive every refusal with folders alone.
 *
 * ---------------------------------------------------------------------------
 * WHAT IS CHECKED, IN ORDER
 * ---------------------------------------------------------------------------
 *   1. The folder and module.json (ModuleRegistry::readAt: the walk, the
 *      file kinds and limits, every field, the id against core's words,
 *      core's version).
 *  1b. What every file holds (ModuleFolder::contentFaults; Part 6b step
 *      15b, the host guide's rules 6 and 8): no __HALT_COMPILER in any
 *      file; .cbs, .tsv, .css and module.json UTF-8 with no NUL byte.
 *   2. An upload must be newer than the copy on the site (P5-Q4 A).
 *   3. (Until Part 9: actions.cbs refused by name. Now read at 9.)
 *   4. install.cbs: it reads and plans (the engine's checks); no {load}
 *      (no table can be `shipped` yet); no `key`; `owned` only on a table's
 *      first declaration (Part 10 step 19a builds its owner column; a
 *      numbered step cannot make a table owned); no column the site adds
 *      itself; table names short enough; at most one `project` column a
 *      table (the row's project decides its bin, its feed lines and who
 *      sees all of it: Part 10); no table whose log kind, <id>_<table>,
 *      is one of core's (ActivityLog::CORE_TYPES; finding 5); Blueprint
 *      accepts every step; the steps already made on the site are still
 *      there, unchanged, `owned` included (ModuleTables::pending,
 *      worked out once step 9b has said what each table takes).
 *      {action}, {field}, reactions ({on <event>}) and {cleanup} blocks go
 *      in actions.cbs and nowhere else (Part 11 step 21c).
 *   5. plugin.cbs reads, draws no page, and every {data} reads a table
 *      install.cbs declares (SheetInstaller::verify).
 *   6. pages/*.cbs: one {page site} or {page project} each; mail/*.cbs: one
 *      {page mail} each; no {on}; their {data} checked as in 5. Each
 *      entry of module.json's `pages` (Part 6 step 14) names a sheet that
 *      is there and draws a page of the entry's kind.
 *   7. Every `$setting.` a sheet names is this module's own and declared in
 *      module.json (P-8 A: another module's setting would print nothing).
 *   8. CSS stays inside the module (P-4 A): no @import, url() only to a file
 *      in the module's own assets/ (so behavior and -moz-binding reach
 *      nothing that runs), no expression(), image-set() (it loads without
 *      url()) or javascript:. CSS escapes are decoded first, so
 *      `\75rl(` is read as `url(`.
 *   9. Declared actions (Part 9 step 18a; P9-Q2 to Q10, all A; Part 10
 *      step 19a, P10-Q2, Q3, Q5, Q7 A): actions.cbs holds only {action},
 *      {field}, reactions and {cleanup} (Part 11); every action names a log
 *      line (P10-Q3 A); SheetActions::plan() against install.cbs, with this
 *      module's permissions and core's as the names `allow` may use,
 *      module.json's `log` lines as the names `log` may use, and
 *      SheetHostBfm::WITH as the page values `with` may take; every page's
 *      `{part form <action>}` names a declared action
 *      (SheetActions::forms()). Then the site's own rules:
 *        - an `id` column an action writes has `one_of` (a person can fill
 *          it only from a list)
 *        - `with` fills a column of the type its page value is ($at.id an
 *          `id`, $project.id a `project`, $reader.id a `person`); a form
 *          taking $project.id is placed on project pages only, and one taking
 *          $at.id only on a row's own page (a path ending /#)
 *        - `one_of ... matching <column>` (Part 11 step 21f): <column> is
 *          known when the form is drawn, so the list can be narrowed: filled
 *          from the page by `with`, or, on a change or set, not written (the
 *          row's own value). Refused when the same form fills it, and on an
 *          add that fills it from nowhere
 *        - no log line has a named point's name (an event and a point may
 *          not share one)
 *        - every written column has a label in module.json's `tables`, and
 *          every label is for a written column (P9-Q2 A)
 *        - every table a `one_of` names, or a remove acts on, has `shows`,
 *          a `text` column of that table (P9-Q3 A, P9-Q10 A)
 *        - `tables` names only declared tables; a page's `row` too
 *        - a change, set or remove form only on a page whose `row` is the
 *          action's table (P9-Q5 A)
 *        - on a site page: no form whose permission is a project
 *          permission, and none asking for a person or an item (P9-Q6 A;
 *          both lists come from the page's project)
 *        - a page that places a remove form says `after_remove`, the path
 *          of a page of the module of the same kind; a page that places
 *          none does not (P10-Q2 A)
 *        - every `log` line is named by an action (a typo otherwise); a
 *          line with "feed": true is named only by actions on tables with
 *          a `project` column and not `owned` (P10-Q5 A)
 *        - `see_all` only on an `owned` table, its permission a project
 *          one when the table has a `project` column, else a site one
 *          (P10-Q7 A)
 *  9b. What a table's rows take (Part 10b step 20a; P10b-Q1 to Q10 A):
 *        - a table taking search, comments, tags or files has a `project`
 *          column (Q1), is not `owned` (Q2) and says `shows` (the row's
 *          name in results, tag pages and file lists)
 *        - a table taking any of them, or whose lines feed a `notify` kind,
 *          has a kind <id>_<table> of at most 40 characters (finding 3) and
 *          says `page`: a page of the module whose `row` is the table, a
 *          project page when the table has a `project` column, a site page
 *          when it has none (Q4); `page` on a table taking none is refused
 *        - `search` lists `text` and `note` columns of the table, not
 *          `shows` (always the title)
 *        - {part comments}, {part tags} and {part files} only on the row's
 *          own page of a table taking that, each once, and each required
 *          there (Q5); the engine already refuses them on a site page
 *        - on a table taking comments, tags or files, no change or set
 *          action writes the `project` column (Q10)
 *        - no declared table is named as one of the site's link tables of
 *          another (`note_comments` beside a `note` that takes comments)
 *        - a `notify` kind's `who`: owner, responsible and see_all only
 *          when every table its lines come from is `owned` (see_all only
 *          when that table says `see_all`); followers and project only when
 *          each has a `project` column (Q8)
 *      What the tables take then decides the site's steps for them
 *      (ModuleTables::steps(), worked out after this step).
 *  9c. Reactions and clean-ups (Part 11 step 21c; P11-Q1, Q5, Q6 A), read
 *      through SheetActions::reactions() and cleanups(), which refuse what
 *      the engine knows is wrong (an action that is not an `add`, a column
 *      left empty or of the wrong type, a table not declared). The site's
 *      own rules:
 *        - a reaction names one of core's events (SheetHostBfm::EVENTS) or
 *          one of this module's own `log` lines, never another module's
 *        - no {cleanup} on a table whose rows take comments, tags or files:
 *          a timer never removes what a person wrote or attached
 *  9d. The site's words on actions (Part 12 step 22c; P12-Q1 to Q9 A;
 *      SheetHostBfm::WORDS), read from plan()'s `words`. The engine has
 *      refused an unknown word, a word on the wrong kind (at_least and
 *      all_steps_seen on change or set only) and a wrong shape, at the
 *      line. The site's own rules:
 *        - at_least: `<N> seconds` or `<setting> seconds`, optionally
 *          `per step`; N from 1 to 1,000,000,000, a setting one of this
 *          module's int settings with a `min` of at least 0; `per step`
 *          only with all_steps_seen on the same action
 *        - all_steps_seen: `<steps> by <link>, <answers> by <column>,
 *          right <choice>.<flag>`. Three different declared tables (the
 *          action's own, its steps, its answers). <link> an `id` column of
 *          both the steps and the action's table, which the action does not
 *          write; <column> an `id` column of the answers, `one_of` the
 *          action's table where written; <choice> an `id` column of the
 *          answers written `one_of` one table, whose <flag> is a `flag`
 *          column and which has exactly one `id` column written `one_of`
 *          the steps (the step each choice belongs to)
 *        - self_reported: not on an action a reaction runs (a reaction is
 *          not the person reporting); its table says "self_reported": true
 *          in module.json
 *        - an all_steps_seen action's table says "self_reported": true
 *          when its answers' table does (P12-Q9 A: a finish resting on a
 *          self-reported answer is marked too)
 *        - "self_reported": true only on a table something marks (a typo
 *          otherwise); such a table gains the site's `self_reported`
 *          column (ModuleTables, `+selfrep`)
 *  9e. Behavior verbs and forms beside a row (Part 15 step 25d; engine
 *      1.5.0; P15-Q2 to Q10 A and the "regardless" list's item 5), read
 *      through SheetWalker::behaviors(). The engine has refused a verb it
 *      does not know, a field a verb does not take and a value of the wrong
 *      shape (a class is one class name, never a selector), at the line.
 *      The site's own rules:
 *        - {behavior} only in pages/*.cbs (P15-Q5 A): refused in
 *          plugin.cbs and mail/*.cbs (the engine refuses it in install.cbs,
 *          and actions.cbs every block but its own)
 *        - the engine's choice, tip and dismiss refused by name: this site
 *          does not perform them (P15-Q6 A)
 *        - every class a verb names is one the page's own markup writes
 *          (P15-Q4 A: a typo would otherwise do nothing)
 *        - a verb's classes differ from each other (reveal's content,
 *          control and within; step's items, progress and done)
 *        - at most one {behavior step} a page; a {behavior requeue} only
 *          with one, over the same `items`
 *        - requeue and post name an action whose form the page places;
 *          requeue's `field` is a field that form sends with `choices`, and
 *          every one of its `values` is one of them; post's action is not a
 *          remove (a remove asks first, on a page of its own)
 *        - check (Part 16 step 26a, P15-Q12 A; checkRules()): at most one a
 *          page, with a {behavior step} over the same `items` (it puts a
 *          wrong answer back) and a {behavior post} for the same action (the
 *          server still judges); the page is drawn only at addresses with a
 *          number (its key is the sitting's, $at.id); the action adds an
 *          answer beside its question and sends one field, an `id` column
 *          `one_of <table> matching <the beside column>`; `right` is
 *          <that table>.<a flag column of it>
 *      `beside <column>` (P15-Q3 A): the engine has held the column to an
 *      `one_of` of the action's table, the form to a walk over a {data} set
 *      of that table, and refused it on a remove and in a reaction. Here:
 *      the column is an `id` column, and it may narrow a `matching` list
 *      as a `with` column does. The review says which column the row fills.
 *  9f. `opens` and `for <person column>` (M2 Part 2 steps 2a, 2b; M2-Q8 A,
 *      M2-Q13 A; opensAndFor()); and 9d's all_steps_seen takes a second last
 *      group, `right <column> <value>` (step 2d, M2-Q9 A; rightByValue())
 *  9g. A `{data}` reading a needed module's table, `from <module>.<table>`
 *      (M2 Part 2 step 2c; engine 1.7.0; vocabulary.md section 19). The
 *      checking host answers the engine's SheetHostReads: mayRead() only for
 *      a module in this module.json's `needs` that is on the site, ready and
 *      new enough (one the needs list above says nothing about); columnsOf()
 *      from that module's install.cbs as installed on the site
 *      (ModuleRegistry::tablesOf, the facts planTables saves), or from the
 *      copy a bundle carries ($dirs). The engine's verify() then checks the
 *      block as it checks a table of the module's own; any other module is
 *      refused at the line. The review lists which tables of which module
 *      the module reads (readsReview()).
 *      And the other way (readersFaults()): an upload of a module that a
 *      module on in any account reads is refused when it drops, renames or
 *      retypes a column that module reads, naming that module's file and
 *      line. What it reads: the columns its `where`, `order`, `index`,
 *      `group` and summary words name (found by asking the engine's verify()
 *      without each changed column), and every field read off a row of the
 *      set (`{each r in set}{r.col}`, `set[key].col`; fieldReads()). The
 *      table rules (ModuleTables) refuse an update dropping or retyping any
 *      column already; this names the module that would stop working.
 *  9h. A table's second page and a page's link (M2 Part 3 step 3g, P3-Q2
 *      A; takes() and links()). `tables.<t>.second_page` is a page of this
 *      module of the same kind as `page`, whose `row` is the table, on a
 *      table taking comments, tags or files; it may place any of those the
 *      table takes, and need place none. A page's `link` goes to a page of
 *      this module of the same kind, one ending in # to a page of the same
 *      row; a page with a `link` places {part link} once, and a page
 *      without one places none.
 *  9i. A column naming a row of another table (M2 Part 3 step 3i, P3-Q4
 *      A; names()). `tables.<t>.names` {"<column>": "<table>"}: the column
 *      is an `id` column of <t> in install.cbs; the table is another of the
 *      module's own tables, one with a `project` column (its rows go to a
 *      bin; without one they are removed at once and nothing could come
 *      back); a {field} giving the column `one_of` names that same table;
 *      and no chain of `names` leads back to <t> (the read condition
 *      follows the chain).
 *  10. Project kinds (Part 13 step 23b; P13-Q1 A): module.json's `kinds`
 *      are read and checked whole by ModuleManifest (name, label, plural,
 *      level names); the review lists each. What needs the database, an
 *      update or an accept that takes back a kind some project on the site
 *      still has, is ModuleAdminService's (kindFaults()), not kept with
 *      this check, since it changes without the files changing.
 * 10b. Pages by kind (Part 13 step 23c; P13-Q5 A). A page's `kinds` and
 *      `tab` are read by ModuleManifest (project pages only, its own
 *      module's kinds, no tab on a numbered path, no two tabs with one
 *      name on one project). Here, what needs the sheets or the other
 *      pages: a page's `after_remove` opens wherever the page does (else
 *      the browser lands on a 404 after a removal); and when a table's row
 *      page (`tables.<t>.page`) names kinds, every form that adds a row of
 *      that table is on a project page naming only some of those kinds, and
 *      no reaction adds one (a row added elsewhere would link to a page that
 *      answers 404: search, comments, notifications all link there). The
 *      review says each page's kinds and tab.
 *
 * What the modules it needs say (on the site, ready, new enough) is kept
 * apart from the faults: a module whose files are fine can still wait for
 * another to arrive.
 *
 * ---------------------------------------------------------------------------
 * THE ENGINE IN A CHECK
 * ---------------------------------------------------------------------------
 * Sheets can be read only with BlueFusionMetrics' words registered, and the
 * engine's lists close at the first read. startEngine() registers a host for
 * checking, with $setting's fields covering every module on the site plus the
 * ones being checked, so a module's own settings read. That host draws
 * nothing: asked for an account it throws. One host per process (ModulePoints'
 * rule), so the Modules page reads no sheet for drawing; a page that did would
 * find the engine taken and draw nothing, said in its faults.
 *
 * Its reads of other modules' tables (9g) are answered from self::$reads,
 * which check() sets for the module it is checking before any sheet is
 * verified: one host serves every module a request checks (a bundle checks
 * several), each in turn. A host registered by anything else answers for
 * itself, so check() then names no reader to the engine and every qualified
 * name is refused at its line: a refusal, never a wider read.
 */
final class ModuleCheck
	{
	/** The page kinds a pages/ file may draw, and a mail/ file. */
	private const PAGE_KINDS = ['pages' => ['site', 'project'], 'mail' => ['mail']];

	/** Whether this process's engine host is the checking host startEngine() registered (9g). */
	private static bool $ours = false;

	/**
	 * What the checking host answers while check() checks one module (9g):
	 * the module, the modules it may read, folders read in place of the
	 * site's (a bundle's carried copies), table facts given outright (the
	 * other-way check's new copy), and the facts worked out, by folder.
	 *
	 * @var array{registry:?ModuleRegistry,reader:string,may:list<string>,dirs:array<string,string>,given:array<string,array<string,mixed>>,facts:array<string,array<string,mixed>>}
	 */
	private static array $reads = ['registry' => null, 'reader' => '', 'may' => [], 'dirs' => [], 'given' => [], 'facts' => []];

	/**
	 * Load the engine and register the checking host, once a process. A
	 * reason it cannot (the engine is already registered with settings or log
	 * lines that do not cover these), or null.
	 *
	 * A log line that cannot be an event (a named point's name, or one of
	 * core's events) is left out here, so the other modules can still be
	 * checked; step 9 refuses its own module with the reason.
	 *
	 * @param list<string> $settingNames every setting a sheet being checked may name
	 * @param list<string> $eventLines   every module log line a reaction being checked may name (Part 11 step 21c)
	 */
	public static function startEngine(array $settingNames, array $eventLines = []): ?string
		{
		foreach (ModulePoints::ENGINE as $class)
			{
			require_once dirname(__DIR__) . '/lib/cbs/' . $class . '.php';
			}

		// Declared actions (step 9). A page that draws a form plans them again
		// through ModuleRegistry::actions() (Part 9 step 18b).
		require_once dirname(__DIR__) . '/lib/cbs/SheetActions.php';

		$settingNames = array_values(array_unique($settingNames));
		sort($settingNames, SORT_STRING);

		$eventLines = array_values(array_unique(array_filter(array_map('strval', $eventLines), static fn (string $line): bool
			=> !isset(SheetHostBfm::SLOTS[$line]) && !isset(SheetHostBfm::EVENTS[$line]))));
		sort($eventLines, SORT_STRING);

		if (SheetRegistry::hasHost())
			{
			$have = SheetRegistry::variableSpec('setting')['fields'] ?? [];

			if (array_diff($settingNames, $have) !== [] || array_diff($eventLines, SheetRegistry::eventNames()) !== [])
				{
				return 'The sheet engine was already started in this request with other settings or log lines. Load the page again'
					. ' to check the module.';
				}

			return null;
			}

		$host = new SheetHostBfm(
			static fn (): int => throw new \LogicException('A module is being checked; nothing is drawn.'),
			static fn (): array => [],
			static fn (): array => [],
			static fn (string $module, string $suffix): ?array => self::ownerTable($module, $suffix),
			static fn (): \DateTimeZone => new \DateTimeZone('UTC'),
			false,
			static fn (): array => $settingNames,
			null,
			null,
			null,
			static fn (): array => $eventLines,
			static fn (string $module): ?array => self::needsOf($module),
		);

		try
			{
			SheetHostBfm::register($host);
			self::$ours = true;
			}
		catch (\Throwable $e)
			{
			return 'The sheet engine could not start: ' . $e->getMessage();
			}

		return null;
		}

	/**
	 * The settings a module folder's module.json declares, for startEngine().
	 * [] when it does not read.
	 *
	 * @return list<string>
	 */
	public static function settingsOf(ModuleRegistry $registry, string $dir, string $id): array
		{
		return self::wordsOf($registry, $dir, $id)['settings'];
		}

	/**
	 * The settings and log lines a module folder's module.json declares, for
	 * startEngine(), from one read. Both [] when it does not read.
	 *
	 * @return array{settings:list<string>,lines:list<string>}
	 */
	public static function wordsOf(ModuleRegistry $registry, string $dir, string $id): array
		{
		$read = $registry->readAt($dir, $id);

		if ($read['manifest'] === null)
			{
			return ['settings' => [], 'lines' => []];
			}

		return ['settings' => array_map('strval', array_keys($read['manifest']['settings'])),
			'lines' => array_map('strval', array_keys((array) ($read['manifest']['log'] ?? [])))];
		}

	/**
	 * Which of $lines a module's sheets name right after `{on`: the module's
	 * own log lines it reacts to, which startEngine() must register before
	 * any sheet is read. Read from the text, so it needs no engine.
	 *
	 * @param array<string,int> $files the module's files, path => size
	 * @param list<string>      $lines the module's own log lines
	 * @return list<string>
	 */
	private static function linesReactedTo(string $dir, array $files, array $lines): array
		{
		if ($lines === [])
			{
			return [];
			}

		$named = [];

		foreach (array_keys($files) as $path)
			{
			if (!str_ends_with((string) $path, '.cbs'))
				{
				continue;
				}

			$text = (string) @file_get_contents($dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string) $path));

			if (preg_match_all('/\{on\s+([a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+)/', $text, $m) > 0)
				{
				foreach ($m[1] as $name)
					{
					$named[$name] = true;
					}
				}
			}

		return array_values(array_filter($lines, static fn (string $line): bool => isset($named[$line])));
		}

	/**
	 * Check one module folder.
	 *
	 * @param array<string,array{version:string,state:string}> $site    the site's module rows, by id
	 * @param list<string>                                     $applied the steps recorded for this id
	 * @param ?string $newerThan for an upload: the version on the site it must be newer than
	 * @param list<string> $siteSettings every setting the engine must know besides this module's
	 *                                   (ModuleRegistry::settingNames and the other folders')
	 * @param list<string> $siteLines    every module log line the engine must know besides this module's
	 *                                   (ModuleRegistry::eventLines and the other folders'; Part 11)
	 * @param array<string,string> $dirs   module id => the folder its files are read from in place of the
	 *                                   site's: a bundle's carried copies (9g, M2 Part 2 step 2c)
	 * @param array<string,string> $readers module id => its folder, for every module on in any account (9g:
	 *                                   the other-way check reads those that need this one)
	 * `actions` (M2 Part 9 step 9a): actions.cbs's plan as SheetActions::plan()
	 * gives it, [] when it has none or does not read; `tables`: each table of
	 * install.cbs, its columns by name => type, [] when it does not read. A
	 * bundle's starting content is checked against both before anything is
	 * installed (BundleContent).
	 *
	 * @return array{
	 *     id:string, manifest:?array<string,mixed>, faults:list<string>, needs:list<string>,
	 *     steps:list<array<string,mixed>>, pending:list<string>, sql:array<string,string>,
	 *     review:array<string,mixed>, fingerprint:?string, actions:array<string,array<string,mixed>>,
	 *     tables:array<string,array<string,string>>
	 * }
	 */
	public static function check(ModuleRegistry $registry, string $dir, string $id, array $site, array $applied,
		?string $newerThan, string $tableOptions, array $siteSettings = [], array $siteLines = [], array $dirs = [],
		array $readers = []): array
		{
		$dir    = rtrim($dir, '/\\');
		$read   = $registry->readAt($dir, $id);
		$out    = [
			'id'          => $id,
			'manifest'    => $read['manifest'],
			'faults'      => $read['faults'],
			'needs'       => [],
			'steps'       => [],
			'pending'     => [],
			'sql'         => [],
			'review'      => [],
			'fingerprint' => $read['walk']['fingerprint'],
			'actions'     => [],
			'tables'      => [],
			];
		$files    = $read['walk']['files'];
		$manifest = $read['manifest'];

		if ($manifest === null || $read['walk']['fingerprint'] === null)
			{
			return $out;
			}

		// 2. newer than the copy on the site
		if ($newerThan !== null && ModuleManifest::compare($manifest['version'], $newerThan) <= 0)
			{
			$out['faults'][] = 'This is version ' . $manifest['version'] . ', and the site already has version ' . $newerThan
				. '. An upload must be newer than the copy on the site.';
			}

		// the modules it needs
		$may = [];

		foreach ($manifest['needs'] as $other => $version)
			{
			$there = $site[$other] ?? null;

			if ($there === null || $there['state'] === 'removed')
				{
				$out['needs'][] = 'It needs the module `' . $other . '` (' . $version . ' or later), which is not on this site.';
				}
			elseif ($there['state'] !== 'ready')
				{
				$out['needs'][] = 'It needs `' . $other . '`, which is on the site but not ready.';
				}
			elseif (ModuleManifest::compare($there['version'], $version) < 0)
				{
				$out['needs'][] = 'It needs `' . $other . '` ' . $version . ' or later; the site has ' . $there['version'] . '.';
				}
			else
				{
				// 9g: one its sheets may read.
				$may[] = (string) $other;
				}
			}

		// M2 Part 8 step 8b2 (P8-Q8 A, P8-Q9 A): a page's or an `add_members` entry's `kinds` naming a kind of a module
		// this one needs (ModuleManifest let it through): that module, as it is on the site or carried beside it, brings
		// the kind. A module that is not there or too old is said once above.
		$kindsNamed = [];

		foreach ($manifest['pages'] ?? [] as $page)
			{
			foreach ((array) ($page['kinds'] ?? []) as $k)
				{
				$kindsNamed[] = ['`pages` `' . (string) $page['path'] . '`', (string) $k];
				}
			}

		// P8-Q9 A: an `add_members` entry's `kinds` the same way.
		foreach ((array) ($manifest['add_members'] ?? []) as $n => $adds)
			{
			foreach ((array) ($adds['kinds'] ?? []) as $k)
				{
				$kindsNamed[] = ['`add_members` entry ' . ((int) $n + 1), (string) $k];
				}
			}

		// U1 Part 0b: a reaction's `kinds` (module.json `reactions`) the same way.
		foreach ((array) ($manifest['reactions'] ?? []) as $event => $list)
			{
			foreach ((array) $list as $k)
				{
				$kindsNamed[] = ['`reactions` `' . (string) $event . '`', (string) $k];
				}
			}

		foreach ($kindsNamed as [$where, $k])
			{
			$owner = ModuleKinds::moduleOf($k);

			if ($owner === $id || !in_array($owner, $may, true))
				{
				continue;
				}

			$theirs = $registry->readAt($dirs[$owner] ?? $registry->dir($owner), $owner)['manifest'];

			if (!is_array($theirs) || !isset($theirs['kinds'][$k]))
				{
				$out['faults'][] = $where . ': `kinds` names `' . $k . '`, and `' . $owner
					. '` (a module this one needs) brings no such kind. It brings: ' . (is_array($theirs) && ($theirs['kinds'] ?? []) !== []
					? implode(', ', array_keys($theirs['kinds'])) : 'none') . '.';
				}
			}

		// 9g (M2 Part 2 step 2c): what the checking host answers for this module.
		self::$reads = ['registry' => $registry, 'reader' => $id, 'may' => $may, 'dirs' => $dirs, 'given' => [], 'facts' => []];

		// 1b. what the files hold (Part 6b step 15b)
		foreach (ModuleFolder::contentFaults($dir, $files) as $fault)
			{
			$out['faults'][] = $id . '/' . $fault;
			}

		// 1c. its user guide (U1 Part 1e): every topic module.json's `help` names, as the help check reads core's.
		array_push($out['faults'], ...self::helpFaults($id, $dir, $manifest, $files));

		// Of its own log lines, only those a sheet names after `{on` must be
		// events already (one engine a process, sealed at the first read): a
		// module that reacts to none of them checks in any process.
		$engineFault = self::startEngine(array_merge($siteSettings, array_keys($manifest['settings'])),
			array_merge($siteLines, self::linesReactedTo($dir, $files, array_map('strval', array_keys($manifest['log'])))));

		if ($engineFault !== null)
			{
			$out['faults'][] = $engineFault;

			return $out;
			}

		// 4. install.cbs
		$install = [];

		if (isset($files['install.cbs']))
			{
			$install = self::parse($dir, 'install.cbs', $id, $out['faults']) ?? [];
			self::installFaults($id, $install, $out['faults']);

			}

		// 5. plugin.cbs
		$points = [];
		$reads  = [];

		if (isset($files['plugin.cbs']))
			{
			$plugin = self::parse($dir, 'plugin.cbs', $id, $out['faults']);

			if ($plugin !== null)
				{
				self::actionsElsewhere($plugin, $id . '/plugin.cbs', $out['faults']);
				self::behaviorsElsewhere($plugin, $id . '/plugin.cbs', $out['faults']);

				foreach ($plugin as $block)
					{
					if (($block['kind'] ?? '') === 'page')
						{
						$out['faults'][] = $id . '/plugin.cbs: plugin.cbs adds to named points and draws no page. A module\'s pages'
							. ' are files of their own in pages/, one {page} in each.';
						}

					if (($block['kind'] ?? '') === 'on')
						{
						$points[] = (string) ($block['slot'] ?? '');
						}
					}

				self::verify($install, $plugin, $id . '/plugin.cbs', $out['faults'], $id, $reads);
				}
			}

		// 6. pages and mail
		$pages     = ['pages' => [], 'mail' => []];
		$pageKinds = [];
		$pageTrees = [];

		foreach (array_keys($files) as $path)
			{
			$folder = strstr($path, '/', true);

			if (!isset(self::PAGE_KINDS[$folder]) || !str_ends_with($path, '.cbs'))
				{
				continue;
				}

			$blocks = self::parse($dir, $path, $id, $out['faults']);

			if ($blocks === null)
				{
				continue;
				}

			self::actionsElsewhere($blocks, $id . '/' . $path, $out['faults']);

			if ($folder === 'pages')
				{
				$pageTrees[$path] = $blocks;
				}
			else
				{
				self::behaviorsElsewhere($blocks, $id . '/' . $path, $out['faults']);
				}

			$kinds = [];

			foreach ($blocks as $block)
				{
				if (($block['kind'] ?? '') === 'page')
					{
					$kinds[] = (string) ($block['page'] ?? '');
					}

				if (($block['kind'] ?? '') === 'on')
					{
					$out['faults'][] = $id . '/' . $path . ': a page file draws one page and adds to no named point; {on} belongs'
						. ' in plugin.cbs.';
					}
				}

			if (count($kinds) !== 1 || !in_array($kinds[0], self::PAGE_KINDS[$folder], true))
				{
				$out['faults'][] = $id . '/' . $path . ': a file in ' . $folder . '/ holds exactly one {page '
					. implode('} or {page ', self::PAGE_KINDS[$folder]) . '}.';
				}
			else
				{
				$pageKinds[$path] = $kinds[0];
				}

			self::verify($install, $blocks, $id . '/' . $path, $out['faults'], $id, $reads);
			$pages[$folder][] = $path;
			}

		// 6b. module.json's pages name sheets that are there, of their kind
		$addresses = [];

		foreach ($manifest['pages'] as $page)
			{
			$file = 'pages/' . $page['sheet'];
			$at   = $id . '/module.json: `pages` `' . ($page['path'] === '' ? '(the module\'s own address)' : $page['path']) . '`';

			if (!isset($files[$file]))
				{
				$out['faults'][] = $at . ' names ' . $file . ', which is not in the module.';
				}
			elseif (isset($pageKinds[$file]) && $pageKinds[$file] !== $page['kind'])
				{
				$out['faults'][] = $at . ' is a ' . $page['kind'] . ' page, and ' . $id . '/' . $file . ' draws {page '
					. $pageKinds[$file] . '}.';
				}

			// Part 13 step 23c: which projects it opens on, and its tab.
			$says = ['needs ' . $page['permission']];

			if (($page['kinds'] ?? []) !== [])
				{
				$says[] = 'on ' . self::kindWords($manifest, $page['kinds']) . ' only';
				}

			if (is_string($page['tab'] ?? null))
				{
				$says[] = 'tab "' . $page['tab'] . '"';
				}

			// Part 15 step 25d: the behaviors its script performs.
			if (isset($pageTrees[$file]))
				{
				$verbs = array_values(array_unique(array_column(SheetWalker::behaviors($pageTrees[$file]), 'verb')));

				if ($verbs !== [])
					{
					$says[] = 'behaviors: ' . implode(', ', $verbs);
					}
				}

			$addresses[] = ModuleManifest::pageAddress($id, $page) . ': ' . $page['title'] . ' (' . implode('; ', $says) . ')';
			}

		// 9. declared actions (Part 9 step 18a), and 9b what each table takes
		$uses        = [];
		$plan        = null;
		$actionLines = self::actions($id, $dir, $manifest, $install, $files, $pageTrees, $out['faults'], $uses, $plan);

		// 9e. behavior verbs on the pages (Part 15 step 25d)
		self::behaviors($id, $pageTrees, $plan, $out['faults'], $install, $manifest);

		// 4, finished: the table steps, with what each table takes (Part 10b)
		if (isset($files['install.cbs']) && !self::hasInstallFault($out['faults'], $id))
			{
			try
				{
				$out['steps'] = ModuleTables::steps($install, $uses);
				$state          = ModuleTables::pending($out['steps'], $applied);
				$out['pending'] = $state['pending'];
				array_push($out['faults'], ...$state['faults']);
				$out['sql'] = ModuleTables::sql($id, $out['steps'], $tableOptions);
				}
			catch (SchemaViolation | \InvalidArgumentException $e)
				{
				$out['faults'][] = $id . '/install.cbs: ' . $e->getMessage();
				}
			}

		// 7. settings named by the sheets
		$declared = $manifest['settings'];

		foreach (array_keys($files) as $path)
			{
			if (!str_ends_with($path, '.cbs'))
				{
				continue;
				}

			$text = (string) @file_get_contents($dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path));

			if (preg_match_all('/\$setting\.([a-z0-9_]+)/', $text, $m) > 0)
				{
				foreach (array_unique($m[1]) as $name)
					{
					if (!isset($declared[$name]))
						{
						$out['faults'][] = $id . '/' . $path . ' names $setting.' . $name . ', which is not one of this module\'s'
							. ' settings in module.json. A sheet reads only its own module\'s settings.';
						}
					}
				}
			}

		// 8. CSS
		foreach ($files as $path => $size)
			{
			if (str_ends_with($path, '.css'))
				{
				$css = (string) @file_get_contents($dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path));
				array_push($out['faults'], ...self::cssFaults($id, $path, $css, $files));
				}
			}

		// 9g, the other way: what the modules on in any account read of this one.
		if ($readers !== [] && !self::hasInstallFault($out['faults'], $id))
			{
			array_push($out['faults'], ...self::readersFaults($registry, $dir, $id, (string) $manifest['version'], $install, $site,
				$readers));
			}

		$out['faults'] = array_values(array_unique($out['faults']));
		$out['review'] = self::review($id, $manifest, $out['steps'], $out['pending'], $points,
			['pages' => $addresses, 'mail' => $pages['mail']], $files, $read['walk']['bytes']);
		$out['review']['actions'] = $actionLines;
		$out['review']['reads']   = self::readsReview($reads);
		$out['actions']           = is_array($plan) ? $plan : [];

		if (isset($files['install.cbs']) && !self::hasInstallFault($out['faults'], $id))
			{
			try
				{
				foreach (SheetInstaller::plan($install, $id . '/install.cbs')['tables'] as $t => $info)
					{
					$out['tables'][(string) $t] = array_map(static fn (mixed $col): string => is_array($col) ? (string) ($col['type'] ?? '')
						: (string) $col, (array) ($info['columns'] ?? []));
					}
				}
			catch (\Throwable)
				{
				$out['tables'] = [];
				}
			}

		return $out;
		}

	/**
	 * Why a stylesheet could reach outside the module, or [] (P-4 A).
	 *
	 * @param array<string,int> $files the module's files, path => size
	 * @return list<string>
	 */
	public static function cssFaults(string $id, string $path, string $css, array $files): array
		{
		$where  = $id . '/' . $path . ': ';
		$faults = [];

		// Text that is not UTF-8 makes the /u patterns below return null, which
		// would read as an empty stylesheet and pass every check (found in Part
		// 6b). ModuleFolder::contentFaults refuses such a file first; this keeps
		// the check whole if it is ever called on its own.
		if (preg_match('//u', $css) !== 1)
			{
			return [$where . 'the stylesheet is not UTF-8 text, so it could not be checked.'];
			}

		// Comments out, escapes decoded: what a browser reads.
		$text = (string) preg_replace('~/\*.*?(\*/|\z)~s', ' ', $css);
		$text = (string) preg_replace_callback('/\\\\([0-9a-fA-F]{1,6})[ \t\r\n\f]?/', static function (array $m): string
			{
			$code = (int) hexdec($m[1]);

			return $code > 0 && $code <= 0x10FFFF ? (string) mb_chr($code, 'UTF-8') : "\u{FFFD}";
			}, $text);
		$text  = (string) preg_replace('/\\\\(.)/su', '$1', $text);
		$lower = strtolower($text);

		if (str_contains($lower, '@import'))
			{
			$faults[] = $where . '@import is not allowed: a module\'s CSS cannot load other stylesheets.';
			}

		// behavior and -moz-binding load what url() names, which the url()
		// rule below already holds to the module's own PNGs and fonts.
		foreach (['/(?<![\w-])expression\s*\(/' => 'expression()', '/image-set\s*\(/' => 'image-set()',
			'/javascript\s*:/' => 'javascript:'] as $pattern => $said)
			{
			if (preg_match($pattern, $lower) === 1)
				{
				$faults[] = $where . $said . ' is not allowed in a module\'s CSS.';
				}
			}

		$found = preg_match_all('/url\s*\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)\s\'"]*))\s*\)/i', $text, $m, PREG_SET_ORDER);

		if ($found !== substr_count(preg_replace('/\s+/', '', $lower), 'url('))
			{
			$faults[] = $where . 'a url() could not be read. Write each as url(file.png) or url("file.png").';
			}

		$base = dirname($path) === '.' ? '' : dirname($path) . '/';

		foreach ($m as $match)
			{
			$url = trim($match[1] !== '' ? $match[1] : ($match[2] ?? '') . ($match[3] ?? ''));
			$url = (string) preg_replace('/[?#].*\z/s', '', $url);

			if ($url === '' || preg_match('/\A[a-z][a-z0-9+.-]*:/i', $url) === 1 || str_starts_with($url, '/')
				|| str_contains($url, '\\'))
				{
				$faults[] = $where . 'url(' . self::shown($url) . ') must name a file in the module\'s own assets/ folder,'
					. ' relative to the stylesheet.';
				continue;
				}

			$target = self::resolve($base . $url);

			if ($target === null || !str_starts_with($target, 'assets/') || !isset($files[$target]))
				{
				$faults[] = $where . 'url(' . self::shown($url) . ') does not name a file in the module\'s own assets/ folder.';
				}
			}

		return array_values(array_unique($faults));
		}

	// ----------------------------------------------------------- internals

	/**
	 * A sheet read into blocks, or null with the fault said.
	 *
	 * @param list<string> $faults
	 * @return array<int,array<string,mixed>>|null
	 */
	private static function parse(string $dir, string $path, string $id, array &$faults): ?array
		{
		$where = $id . '/' . $path;
		$text  = @file_get_contents($dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path));

		if ($text === false)
			{
			$faults[] = $where . ' could not be read.';

			return null;
			}

		try
			{
			return SheetParser::parse($text, $where);
			}
		catch (\Throwable $e)
			{
			$message   = $e->getMessage();
			$faults[]  = str_starts_with($message, $where) ? $message : $where . ': ' . $message;

			return null;
			}
		}

	/**
	 * install.cbs's own rules here (see the header, 4), after the engine's.
	 *
	 * @param array<int,array<string,mixed>> $blocks
	 * @param list<string>                   $faults
	 */
	private static function installFaults(string $id, array $blocks, array &$faults): void
		{
		$where = $id . '/install.cbs';

		self::actionsElsewhere($blocks, $where, $faults);

		try
			{
			$planned = SheetInstaller::plan($blocks, $where)['tables'];
			}
		catch (\Throwable $e)
			{
			$faults[] = str_starts_with($e->getMessage(), $where) ? $e->getMessage() : $where . ': ' . $e->getMessage();

			return;
			}

		// Per table, from the plan (every step's columns together).
		foreach ($planned as $name => $table)
			{
			$line     = ' (line ' . (int) ($table['line'] ?? 0) . ')';
			$projects = [];

			foreach ($table['columns'] as $column => $c)
				{
				if (($c['type'] ?? '') === 'project')
					{
					$projects[] = (string) $column;
					}
				}

			if (count($projects) > 1)
				{
				$faults[] = $where . $line . ': `' . $name . '` has ' . count($projects) . ' `project` columns ('
					. implode(', ', $projects) . '). A table has at most one: the row\'s project decides which bin a removed row'
					. ' goes to, which feed shows its lines, and where "see all" is held.';
				}

			// Finding 5: a row's log entries are recorded as <id>_<table>.
			if (in_array($id . '_' . $name, \Bfm\Core\Log\ActivityLog::CORE_TYPES, true))
				{
				$faults[] = $where . $line . ': the table `' . $name . '` would be recorded in the site\'s log as `' . $id . '_'
					. $name . '`, which is a kind of thing BlueFusionMetrics itself records. Give the table another name.';
				}
			}

		foreach ($blocks as $block)
			{
			$line = ' (line ' . (int) ($block['line'] ?? 0) . ')';

			if (($block['kind'] ?? '') === 'load')
				{
				$faults[] = $where . $line . ': {load} is not allowed yet. A module\'s tables hold each account\'s own rows,'
					. ' and a table the site shares between accounts (`shipped`) is not built yet.';
				continue;
				}

			if (($block['kind'] ?? '') !== 'table')
				{
				continue;
				}

			$name = (string) $block['name'];

			// `owned` (engine 1.2.0) means a person_id column the site adds when
			// it makes the table (Part 10 step 19a). A numbered step only adds
			// columns to a table already made, so it cannot make one owned.
			if (!empty($block['owned']) && ($block['version'] ?? null) !== null)
				{
				$faults[] = $where . $line . ': step ' . (int) $block['version'] . ' of `' . $name . '` says `owned`. Whether a'
					. ' table\'s rows belong to one person is said in its first declaration, {table ' . $name . '}, and cannot'
					. ' change once the table is made.';
				}

			if (($block['version'] ?? null) === null && (array) ($block['key'] ?? []) !== [])
				{
				$faults[] = $where . $line . ': `' . $name . '` declares a key. The site gives every module table its own'
					. ' `id` as its key, so a {table} declares none.';
				}

			if (strlen('m_' . $id . '_' . $name) > ModuleTables::MAX_TABLE)
				{
				$faults[] = $where . $line . ': the table `' . $name . '` would be m_' . $id . '_' . $name . ', longer than the '
					. ModuleTables::MAX_TABLE . ' characters a module table\'s name may have.';
				}

			$columns = ($block['version'] ?? null) === null ? (array) ($block['columns'] ?? []) : (array) ($block['add'] ?? []);

			foreach ($columns as $column)
				{
				if (in_array((string) $column['name'], SheetHostBfm::HOST_COLUMNS, true))
					{
					$faults[] = $where . $line . ': `' . $name . '` declares `' . $column['name'] . '`, a column the site adds'
						. ' to every module table itself (' . implode(', ', SheetHostBfm::HOST_COLUMNS) . ').';
					}
				}
			}
		}

	/**
	 * {action}, {field}, reaction and {cleanup} blocks in a file that is not
	 * actions.cbs: refused, since the site reads them from that file only
	 * (Part 11 step 21c: a reaction or clean-up anywhere else would parse and
	 * never run).
	 *
	 * @param array<int,array<string,mixed>> $blocks
	 * @param list<string>                   $faults
	 */
	private static function actionsElsewhere(array $blocks, string $where, array &$faults): void
		{
		foreach ($blocks as $block)
			{
			$kind = (string) ($block['kind'] ?? '');
			$at   = $where . ' (line ' . (int) ($block['line'] ?? 0) . '): ';

			if ($kind === 'action' || $kind === 'field' || $kind === 'cleanup')
				{
				$faults[] = $at . '{' . $kind . '} blocks go in actions.cbs, the one file the site reads declared actions'
					. ($kind === 'cleanup' ? ' and clean-ups' : '') . ' from.';
				}
			elseif ($kind === 'reaction')
				{
				$faults[] = $at . '{on ' . (string) ($block['event'] ?? '') . '} names an event, so it is a reaction, and reactions'
					. ' go in actions.cbs. {on} outside actions.cbs adds to a named point.';
				}
			}
		}

	/**
	 * {behavior} in a file that is not one of the module's own pages: refused
	 * (Part 15 step 25d, P15-Q5 A). A behavior is performed on the page that
	 * declares it; plugin.cbs draws on core's pages, where several modules may
	 * draw at once, and a mail has no script at all.
	 *
	 * @param array<int,array<string,mixed>> $blocks
	 * @param list<string>                   $faults
	 */
	private static function behaviorsElsewhere(array $blocks, string $where, array &$faults): void
		{
		foreach ($blocks as $block)
			{
			if (($block['kind'] ?? '') !== 'behavior')
				{
				continue;
				}

			$faults[] = $where . ' (line ' . (int) ($block['line'] ?? 0) . '): {behavior ' . (string) ($block['verb'] ?? '') . '} goes only'
				. ' in one of the module\'s own pages (pages/*.cbs), where it is performed on that page alone.'
				. (str_ends_with($where, '/plugin.cbs') ? ' plugin.cbs adds to core\'s pages, which several modules may draw on at once.'
					: (str_contains($where, '/mail/') ? ' A mail runs no script.' : ''));
			}
		}

	/**
	 * Step 9e (see the header): the behavior verbs each page declares, against
	 * the page's own markup and the forms it places. Faults on $faults. $plan
	 * is null when the actions could not be planned (the fault is said
	 * already): what a verb names of an action is then not looked at.
	 *
	 * @param array<string,array<int,array<string,mixed>>> $pageTrees pages/*.cbs that read, by path
	 * @param array<string,array<string,mixed>>|null       $plan
	 * @param list<string>                                 $faults
	 * @param array<int,array<string,mixed>>               $install   install.cbs's blocks, for `check`'s `right` (Part 16)
	 * @param array<string,mixed>                          $manifest  for `check`'s page paths (Part 16)
	 */
	private static function behaviors(string $id, array $pageTrees, ?array $plan, array &$faults, array $install = [],
		array $manifest = []): void
		{
		$site = array_keys(SheetHostBfm::BEHAVIORS);

		// Part 16 step 26a: what `check` needs of the tables and the page paths.
		$tables = [];

		if ($plan !== null && $install !== [])
			{
			try
				{
				$tables = SheetInstaller::plan($install, $id . '/install.cbs')['tables'];
				}
			catch (\Throwable)
				{
				$tables = [];
				}
			}

		// A sheet drawn at an address with no number (no $at.id) has no sitting.
		$unnumbered = [];

		foreach ((array) ($manifest['pages'] ?? []) as $p)
			{
			$pp = (string) ($p['path'] ?? '');

			if ($pp !== '#' && !str_ends_with($pp, '/#'))
				{
				$unnumbered['pages/' . (string) ($p['sheet'] ?? '')][] = $pp === '' ? '(the module\'s own address)' : $pp;
				}
			}

		foreach ($pageTrees as $path => $tree)
			{
			$list = SheetWalker::behaviors($tree);

			if ($list === [])
				{
				continue;
				}

			$where   = $id . '/' . $path;
			$classes = self::classesWritten($tree);
			$placed  = self::placed($tree);
			$step    = null;
			$check   = null;
			$posts   = [];

			foreach ($list as $b)
				{
				if ($b['verb'] === 'step')
					{
					if ($step !== null)
						{
						$faults[] = $where . ' (line ' . (int) $b['line'] . '): {behavior step} is given a second time; the first is on line '
							. (int) $step['line'] . '. A page steps through one list.';
						continue;
						}

					$step = $b;
					}

				// Part 16 step 26a: one check a page, as one step.
				if ($b['verb'] === 'check')
					{
					if ($check !== null)
						{
						$faults[] = $where . ' (line ' . (int) $b['line'] . '): {behavior check} is given a second time; the first is on line '
							. (int) $check['line'] . '. A page checks the answers of one list.';
						continue;
						}

					$check = $b;
					}

				if ($b['verb'] === 'post' && is_string($b['fields']['action'] ?? null))
					{
					$posts[$b['fields']['action']] = true;
					}
				}

			foreach ($list as $b)
				{
				$verb   = (string) $b['verb'];
				$fields = (array) $b['fields'];
				$at     = $where . ' (line ' . (int) $b['line'] . '): {behavior ' . $verb . '}';

				// P15-Q6 A: the engine's three verbs, which this site does not perform.
				if (!isset(SheetHostBfm::BEHAVIORS[$verb]))
					{
					$faults[] = $at . ': `' . $verb . '` is not performed on this site. The behaviors it performs are: '
						. implode(', ', $site) . '.';
					continue;
					}

				// P15-Q4 A: every class it names is one the page writes; each a different one.
				$named = [];

				foreach (SheetHostBfm::BEHAVIORS[$verb]['fields'] as $field => $spec)
					{
					if ($spec['kind'] !== 'class' || !is_string($fields[$field] ?? null))
						{
						continue;
						}

					$class = $fields[$field];

					if (!isset($classes[$class]))
						{
						$faults[] = $at . ' names the class "' . $class . '" for `' . $field . '`, and nothing on the page is written with'
							. ' it. Write class="' . $class . '" on the elements it means, or check the spelling.';
						}

					if (isset($named[$class]))
						{
						$faults[] = $at . ' names the class "' . $class . '" for both `' . $named[$class] . '` and `' . $field . '`. Each'
							. ' names different elements, so give each its own class.';
						}

					$named[$class] = $field;
					}

				if ($verb === 'requeue' || $verb === 'check')
					{
					if ($step === null)
						{
						$faults[] = $at . ' puts an item back at the end of the line {behavior step} walks, and this page has no'
							. ' {behavior step}.';
						}
					elseif (($step['fields']['items'] ?? null) !== ($fields['items'] ?? null))
						{
						$faults[] = $at . ' names the items "' . (string) ($fields['items'] ?? '') . '", and {behavior step} (line '
							. (int) $step['line'] . ') walks "' . (string) ($step['fields']['items'] ?? '') . '". It puts back the items'
							. ' step walks, so name the same class.';
						}
					}

				if (!isset($fields['action']) || $plan === null)
					{
					continue;
					}

				// The action it acts on: a form the page places.
				$name = (string) $fields['action'];

				if (!in_array($name, $placed, true) || !isset($plan[$name]))
					{
					$faults[] = $at . ' names the action `' . $name . '`, and the page places no form for it ({part form ' . $name . '}).'
						. ($placed === [] ? ' It places none.' : ' It places: ' . implode(', ', $placed) . '.');
					continue;
					}

				$action = $plan[$name];

				if ($verb === 'post' && $action['kind'] === 'remove')
					{
					$faults[] = $at . ' sends `' . $name . '` in the background, and it removes a row, which asks first on a page of its own.'
						. ' Name an add, change or set.';
					}

				if ($verb === 'check')
					{
					self::checkRules($at, $fields, $name, $action, $tables, isset($posts[$name]), $unnumbered[$path] ?? [], $faults);
					continue;
					}

				if ($verb !== 'requeue')
					{
					continue;
					}

				// requeue: a field that form sends, with `choices`, and values among them.
				$field   = (string) ($fields['field'] ?? '');
				$sent    = $action['fields'][$field] ?? null;
				$choices = is_array($sent) ? ($sent['rules']['choices'] ?? null) : null;

				if (!is_array($sent))
					{
					$faults[] = $at . ' reads `' . $field . '`, which the form for `' . $name . '` does not send. It sends: '
						. ($action['fields'] === [] ? 'nothing' : implode(', ', array_keys($action['fields']))) . '.';
					continue;
					}

				if (!is_array($choices))
					{
					$faults[] = $at . ' reads `' . $field . '`, a ' . (string) $sent['type'] . ' field with no `choices`. It compares the'
						. ' value sent with its `values`, so the field must be one of a list: give it `choices` in its {field} block.';
					continue;
					}

				$choices = array_map('strval', $choices);

				foreach ((array) ($fields['values'] ?? []) as $value)
					{
					if (!in_array((string) $value, $choices, true))
						{
						$faults[] = $at . ' puts an item back when `' . $field . '` is "' . (string) $value . '", which is not one of its'
							. ' choices: "' . implode('", "', $choices) . '".';
						}
					}
				}
			}
		}

	/**
	 * Step 9e's rules for `{behavior check}` (Part 16 step 26a; P15-Q12 A, and
	 * the "regardless" list's item 5). The action's form is placed (checked
	 * before this). Here:
	 *   - the page is always drawn at an address with a number: the key is the
	 *     sitting's, the page's own row ($at.id); a page with none has no
	 *     sitting to key
	 *   - the action is an add beside its question (`beside <column>`): one
	 *     answer a question, each compared on its own
	 *   - its form sends exactly one field, an `id` column `one_of` a table,
	 *     narrowed to the question's choices (`matching <column>`, the
	 *     `beside` column)
	 *   - `right <table>.<flag>`: that same table, and a `flag` column of it
	 *   - a {behavior post} for the same action: the answer is still sent and
	 *     judged by the server (P15-Q12 A)
	 *
	 * @param array<string,mixed>                $fields  the check's fields
	 * @param array<string,mixed>                $action  the action's plan
	 * @param array<string,array<string,mixed>>  $tables  SheetInstaller::plan()'s tables; [] when unknown
	 * @param list<string>                       $unnumbered the paths in module.json that draw this sheet with no number
	 * @param list<string>                       $faults
	 */
	private static function checkRules(string $at, array $fields, string $name, array $action, array $tables, bool $posted,
		array $unnumbered, array &$faults): void
		{
		if ($unnumbered !== [])
			{
			$faults[] = $at . ' keys its hidden answers to the sitting, the row the page\'s number names, and module.json draws this'
				. ' page at ' . implode(', ', $unnumbered) . ', which has no number. End the path in /#.';
			}

		if (!$posted)
			{
			$faults[] = $at . ' compares answers in the browser, and every answer must still reach the server, which judges it.'
				. ' Add {behavior post action ' . $name . '}.';
			}

		$beside = $action['beside']['column'] ?? null;

		if (($action['kind'] ?? null) !== 'add' || !is_string($beside))
			{
			$faults[] = $at . ' compares each question\'s answer, so `' . $name . '` must add an answer beside its question'
				. ' (kind add, `beside <column>`).';

			return;
			}

		$sent = (array) ($action['fields'] ?? []);

		if (count($sent) !== 1)
			{
			$faults[] = $at . ' compares the one choice an answer sends, and the form for `' . $name . '` sends '
				. ($sent === [] ? 'nothing' : implode(', ', array_keys($sent))) . '. Give it one field, the choice.';

			return;
			}

		$column = (string) array_key_first($sent);
		$rules  = (array) ($sent[$column]['rules'] ?? []);
		$target = $rules['one_of'] ?? null;

		if (($sent[$column]['type'] ?? null) !== 'id' || !is_string($target))
			{
			$faults[] = $at . ' compares a choice, and `' . $column . '`, the field the form for `' . $name . '` sends, is not one of a'
				. ' table\'s rows. Make it an `id` column with `one_of <the choices\' table>`.';

			return;
			}

		if (($rules['matching'] ?? null) !== $beside)
			{
			$faults[] = $at . ' hashes each question\'s own choices, and `' . $column . '` lists every `' . $target . '` row. Narrow it to'
				. ' the question\'s: `one_of ' . $target . ' matching ' . $beside . '`.';
			}

		$right = explode('.', (string) ($fields['right'] ?? ''));

		if (count($right) !== 2 || $right[0] !== $target)
			{
			$faults[] = $at . ' says `right ' . (string) ($fields['right'] ?? '') . '`, and the choices are rows of `' . $target . '`.'
				. ' Name its flag: `right ' . $target . '.<flag>`.';

			return;
			}

		$type = $tables[$target]['columns'][$right[1]]['type'] ?? null;

		if ($tables !== [] && $type !== 'flag')
			{
			$faults[] = $at . ' says `right ' . $target . '.' . $right[1] . '`, and `' . $right[1] . '` is '
				. ($type === null ? 'not a column of `' . $target . '`' : 'a ' . (string) $type . ' column') . '. Name a `flag` column,'
				. ' set on each right choice.';
			}
		}

	/**
	 * Every class a page's own markup writes (Part 15 step 25d, P15-Q4 A): the
	 * names in each class="..." or class='...' of its text, as a set. A value
	 * the sheet prints into the attribute (class="card {$q.kind}") is not a
	 * name the page writes, so the words beside it count and it does not.
	 * Markup a part draws (a form's own classes) is the site's, never the
	 * page's, and is not here.
	 *
	 * @param array<mixed> $tree
	 * @return array<string,true>
	 */
	private static function classesWritten(array $tree): array
		{
		// The text in the order written; anything else (a print, a block) as a
		// break no name can run across.
		$text = '';
		$walk = static function (array $nodes) use (&$walk, &$text): void
			{
			foreach ($nodes as $node)
				{
				if (!is_array($node))
					{
					continue;
					}

				if (($node['kind'] ?? null) === 'text' && is_string($node['value'] ?? null))
					{
					$text .= $node['value'];
					continue;
					}

				if (isset($node['kind']))
					{
					$text .= "\x00";
					}

				$walk($node);
				}
			};

		$walk($tree);

		$out = [];

		if (preg_match_all('/\bclass\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $text, $m, PREG_SET_ORDER) > 0)
			{
			foreach ($m as $match)
				{
				$value = ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '');

				// A name touching a printed value ("card{$n}") is not written as is.
				foreach (preg_split('/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $name)
					{
					if (preg_match('/\A[A-Za-z][A-Za-z0-9_-]*\z/', $name) === 1)
						{
						$out[$name] = true;
						}
					}
				}
			}

		return $out;
		}

	/**
	 * Step 9 (see the header): actions.cbs, the forms the pages place, and
	 * what module.json says about both. Faults go on $faults; the review's
	 * lines for the actions come back ([] when there are none, or when
	 * install.cbs or actions.cbs has a fault already said).
	 *
	 * @param array<string,mixed>                          $manifest
	 * @param array<int,array<string,mixed>>               $install   install.cbs's blocks, [] when it has none
	 * @param array<string,int>                            $files
	 * @param array<string,array<int,array<string,mixed>>> $pageTrees pages/*.cbs that read, by path
	 * @param list<string>                                 $faults
	 * @param array<string,array<string,bool>>             $uses      set: what each table takes (step 9b), for ModuleTables::steps()
	 * @param array<string,array<string,mixed>>|null       $planOut   set: the declared actions ([] when there is no actions.cbs), or
	 *                                                                null when they could not be planned (the fault already said);
	 *                                                                for step 9e
	 * @return list<string>
	 */
	private static function actions(string $id, string $dir, array $manifest, array $install, array $files, array $pageTrees,
		array &$faults, array &$uses = [], ?array &$planOut = null): array
		{
		$planOut = null;

		if (self::hasInstallFault($faults, $id))
			{
			return [];
			}

		try
			{
			$tables = SheetInstaller::plan($install, $id . '/install.cbs')['tables'];
			}
		catch (\Throwable)
			{
			return [];
			}

		$plan      = [];
		$reactions = [];
		$cleanups  = [];

		if (isset($files['actions.cbs']))
			{
			$blocks = self::parse($dir, 'actions.cbs', $id, $faults);
			$plan   = $blocks === null ? null : self::plan($id, $manifest, $install, $blocks, $faults, $reactions, $cleanups);

			if ($plan === null)
				{
				return [];
				}
			}

		$planOut = $plan;

		// Every form a page places names a declared action.
		$placed = [];

		foreach ($pageTrees as $path => $tree)
			{
			try
				{
				SheetActions::forms($tree, $plan, $id . '/' . $path);
				$placed[$path] = self::placed($tree);
				}
			catch (\Throwable $e)
				{
				$faults[] = self::said($e, $id . '/' . $path);
				}
			}

		$json    = $id . '/module.json: ';
		$words   = $manifest['tables'];
		$written = [];

		// What each action writes: a list for an id, a label for every box,
		// a shown column for every list and every remove.
		foreach ($plan as $name => $action)
			{
			$table = $action['table'];
			$at    = $id . '/actions.cbs (line ' . $action['line'] . '): the action `' . $name . '`';

			if ($action['kind'] === 'remove' && ($words[$table]['shows'] ?? null) === null)
				{
				$faults[] = $json . '`tables` `' . $table . '` needs `shows`: the action `' . $name . '` removes its rows, and the'
					. ' confirm page names the row by that column.';
				}

			foreach ($action['fields'] as $column => $field)
				{
				$written[$table][$column] = true;
				$target = $field['rules']['one_of'] ?? null;

				if ($field['type'] === 'id' && $target === null)
					{
					$faults[] = $at . ' writes `' . $column . '`, an id column, which a person can fill only by picking from a list:'
						. ' give it `one_of <table>` in its {field} block.';
					}

				// `matching` (P9-Q8 A; step 21f): the list is narrowed when the form
				// is drawn, so this row's value of the column must be known then: from
				// the page (`with`), or, on a change or set that does not write it,
				// the row's own. A column the same form fills is picked after the
				// list is drawn; an add that fills it from nowhere leaves it empty.
				$match = $field['rules']['matching'] ?? null;

				if (is_string($match))
					{
					$says = $at . ' says `one_of ' . (string) $target . ' matching ' . $match . '` for `' . $column . '`';

					if (isset($action['fields'][$match]))
						{
						$faults[] = $says . ', and `' . $match . '` is a field of the same form. The list is drawn before the person picks `'
							. $match . '`, so it could not be narrowed: fill `' . $match . '` from the page (with ' . $match . ' = ...), or, on a'
							. ' change or set form, leave it out so the row\'s own `' . $match . '` is used.';
						}
					elseif ($action['kind'] === 'add' && !isset($action['with'][$match]) && ($action['beside']['column'] ?? null) !== $match)
						{
						$faults[] = $says . ', and the action fills `' . $match . '` neither from the form nor from the page, so a new row\'s `'
							. $match . '` would be empty and no choice could match. Give it `with ' . $match . ' = ...`.';
						}
					}

				if (!isset($words[$table]['fields'][$column]))
					{
					$faults[] = $json . '`tables` `' . $table . '` has no label for `' . $column . '`, which the action `' . $name
						. '` writes. Every box on a form needs one: "fields": {"' . $column . '": {"label": "..."}}.';
					}

				if ($target !== null && ($words[$target]['shows'] ?? null) === null)
					{
					$faults[] = $json . '`tables` `' . $target . '` needs `shows`: `' . $table . '.' . $column . '` is `one_of '
						. $target . '`, and its list names each row by that column.';
					}
				elseif ($target !== null && is_string($words[$target]['shows'] ?? null)
					&& ($tables[$target]['columns'][$words[$target]['shows']]['type'] ?? '') === 'person')
					{
					// M2 Part 7 (P7-Q10 A): a list shows every row's name to whoever fills the form.
					$faults[] = $json . '`tables` `' . $target . '` names its rows by a person (`shows` `' . $words[$target]['shows'] . '`),'
						. ' and `' . $table . '.' . $column . '` is `one_of ' . $target . '`: a list names each row by a text column.';
					}
				}

			// `with` (P9-Q4 A; engine 1.3.0; filled on save since step 21f): a
			// page value into a column of its own type.
			foreach ((array) ($action['with'] ?? []) as $column => $path)
				{
				$type = (string) ($tables[$table]['columns'][$column]['type'] ?? '');
				$want = SheetHostBfm::WITH_TYPES[$path] ?? null;

				if ($want !== null && $type !== $want)
					{
					$faults[] = $at . ' fills `' . $column . '` (' . $type . ') from ' . $path . ', which is ' . ($want === 'id'
						? 'a row of this module\'s tables: it fills only an `id` column.' : 'a ' . $want . ': it fills only a `'
						. $want . '` column.');
					}
				}

			// `beside` (Part 15 step 25d, P15-Q3 A): the row a form sits beside is a
			// row of this module's tables, so it fills only an `id` column.
			if (isset($action['beside']))
				{
				$column = (string) $action['beside']['column'];
				$type   = (string) ($tables[$table]['columns'][$column]['type'] ?? '');

				if ($type !== 'id')
					{
					$faults[] = $at . ' fills `' . $column . '` (' . $type . ') with the row its form sits beside, which is a row of this'
						. ' module\'s tables: it fills only an `id` column.';
					}
				}
			}

		// What module.json's `tables` says, against install.cbs and the actions.
		foreach ($words as $table => $entry)
			{
			$at = $json . '`tables` `' . $table . '`';

			if (!isset($tables[$table]))
				{
				$faults[] = $at . ' names a table install.cbs does not declare. It declares: '
					. ($tables === [] ? 'none' : implode(', ', array_keys($tables))) . '.';
				continue;
				}

			// P10-Q7 A: who sees every row of a table whose rows are people's own.
			if (($entry['see_all'] ?? null) !== null)
				{
				$hasProject = in_array('project', array_column($tables[$table]['columns'], 'type'), true);
				$want       = $hasProject ? 'project' : 'site';
				$scope      = $manifest['permissions'][$entry['see_all']]['scope'] ?? null;

				if (empty($tables[$table]['owned']))
					{
					$faults[] = $at . ' says `see_all`, and the table is not marked `owned` in install.cbs: everyone who may read'
						. ' its rows sees all of them already.';
					}
				elseif ($scope !== $want)
					{
					$faults[] = $at . ' says `see_all` `' . $entry['see_all'] . '`, a ' . $scope . ' permission. The table '
						. ($hasProject ? 'has a `project` column, so who sees all of a row is decided in its project: it must be a'
							. ' project permission.' : 'has no `project` column, so its rows belong to no project: it must be a site'
							. ' permission.');
					}
				}

			if ($entry['shows'] !== null)
				{
				$column = $tables[$table]['columns'][$entry['shows']] ?? null;

				if ($column === null)
					{
					$faults[] = $at . ' says `shows` `' . $entry['shows'] . '`, which is not a column of the table. It has: '
						. implode(', ', array_keys($tables[$table]['columns'])) . '.';
					}
				elseif ($column['type'] !== 'text' && $column['type'] !== 'person')
					{
					// M2 Part 7 (P7-Q10 A): or a person column, the row then named by that person's name where the
					// reader may be shown it (the Bin page, the remove confirm page), and by number in the Site log.
					$faults[] = $at . ' says `shows` `' . $entry['shows'] . '`, a ' . $column['type'] . ' column. It must be a text'
						. ' column, the words a person reads for the row, or a person column, the row named by that person.';
					}
				}

			foreach (array_keys($entry['fields']) as $column)
				{
				if (!isset($written[$table][$column]))
					{
					$faults[] = $at . ' labels `' . $column . '`, which no action writes. Check the spelling, or remove the label.';
					}
				}
			}

		// The log lines (P10-Q3 A, P10-Q5 A): each named by an action; one in
		// feeds only for rows that have a project and are not one person's.
		$byLine = [];

		foreach ($plan as $name => $action)
			{
			if ($action['log'] !== null)
				{
				$byLine[$action['log']][] = $name;
				}
			}

		foreach ($manifest['log'] as $line => $entry)
			{
			$at = $json . '`log` `' . $line . '`';

			// Part 11 step 21c: every log line is an event, and an event may not
			// share a named point's name (the engine reads {on} by which it is).
			if (isset(SheetHostBfm::SLOTS[$line]) || isset(SheetHostBfm::EVENTS[$line]))
				{
				$faults[] = $at . ' has the name of ' . (isset(SheetHostBfm::SLOTS[$line]) ? 'a named point' : 'one of core\'s events')
					. '. Every log line can be reacted to as an event, so give it another name.';
				continue;
				}

			if (!isset($byLine[$line]))
				{
				$faults[] = $at . ' is named by no action. Check the spelling, or remove the line.';
				continue;
				}

			if (!$entry['feed'])
				{
				continue;
				}

			foreach ($byLine[$line] as $name)
				{
				$table = $plan[$name]['table'];

				if (!empty($tables[$table]['owned']))
					{
					$faults[] = $at . ' says "feed": true, and the action `' . $name . '` names it for `' . $table . '`, whose rows'
						. ' belong to one person each (`owned`). A feed would tell the whole project whose row changed and how;'
						. ' such lines stay in the site\'s log only.';
					}
				elseif (!in_array('project', array_column($tables[$table]['columns'], 'type'), true))
					{
					$faults[] = $at . ' says "feed": true, and the action `' . $name . '` names it for `' . $table . '`, which has'
						. ' no `project` column. Feeds show a project\'s work, so the line could never be shown.';
					}
				}
			}

		// 9b. What each table's rows take (Part 10b step 20a).
		self::takes($id, $manifest, $tables, $plan, $pageTrees, $faults, $uses);

		// 9h. A page's link, drawn only for readers the page it goes to lets in (M2 Part 3 step 3g).
		self::links($id, $manifest, $pageTrees, $faults);

		// 9i. A column naming a row of another of the module's tables (M2 Part 3 step 3i).
		self::names($id, $manifest, $tables, $plan, $faults);

		// 9j. The writing checks' tables and where {part quiz_check} goes (M2 Part 5 step 5b).
		self::quizChecks($id, $manifest, $tables, $pageTrees, $faults);

		// 9k. Importing questions: `import`'s two add actions and where {part import} goes (M2 Part 6 step 6a).
		self::imports($id, $manifest, $plan, $pageTrees, $faults);

		// 9l. Adding every member without a row: `add_members`' action and where {part add_members} goes (M2 Part 7 step 7a).
		self::addMembers($id, $manifest, $tables, $plan, $pageTrees, $faults);

		// 9d. The site's words on actions, and which tables hold the self-reported mark (Part 12 step 22c).
		self::siteWords($id, $manifest, $tables, $plan, $reactions, $faults, $uses);

		// 9f. `opens` and `for` (M2 Part 2 steps 2a and 2b).
		self::opensAndFor($id, $manifest, $tables, $plan, $reactions, $placed, $faults);

		// 9m. U1 Part 0b (M3 decision 3 (b)): each event module.json's `reactions` names has its {on} in actions.cbs.
		foreach ((array) ($manifest['reactions'] ?? []) as $event => $list)
			{
			if (!isset($reactions[(string) $event]))
				{
				$faults[] = $id . '/module.json: `reactions` names `' . (string) $event . '`, and actions.cbs has no {on ' . (string) $event
					. '}. Name only events the module reacts to.';
				}
			}

		// 9c. P11-Q6 A: no clean-up removes rows that carry what people wrote or attached.
		foreach ($cleanups as $table => $cleanup)
			{
			$carries = array_keys(array_filter([
				'comments' => !empty($uses[$table]['comments']),
				'tags'     => !empty($uses[$table]['tags']),
				'files'    => !empty($uses[$table]['files']),
				]));

			if ($carries !== [])
				{
				$faults[] = $id . '/actions.cbs (line ' . (int) $cleanup['line'] . '): {cleanup ' . $table . '} removes rows of `' . $table
					. '`, which take ' . (count($carries) === 1 ? $carries[0] : implode(', ', array_slice($carries, 0, -1)) . ' and '
					. $carries[count($carries) - 1]) . '. A clean-up removes rows by age with nobody choosing, and would'
					. ' take with them what people wrote or attached. Keep the rows to clean up in a table of their own.';
				}

			// M2 Part 4 step 4b (P4-Q5 A): the rows naming the rows it removes go too, so the same holds down the chain.
			$down = [];

			foreach (ModuleManifest::namedBy((array) ($manifest['tables'] ?? []), (string) $table) as $link)
				{
				$down[$link['table']] ??= $link;
				}

			foreach ($down as $t => $link)
				{
				$carries = array_keys(array_filter([
					'comments' => !empty($uses[$t]['comments']),
					'tags'     => !empty($uses[$t]['tags']),
					'files'    => !empty($uses[$t]['files']),
					]));

				if ($carries !== [])
					{
					$faults[] = $id . '/actions.cbs (line ' . (int) $cleanup['line'] . '): {cleanup ' . $table . '} also removes the rows of `'
						. $t . '` that name the rows it removes (module.json `tables` `' . $t . '` `names` `' . $link['column'] . '` is `'
						. $link['names'] . '`), and `' . $t . '` takes ' . (count($carries) === 1 ? $carries[0]
						: implode(', ', array_slice($carries, 0, -1)) . ' and ' . $carries[count($carries) - 1]) . '. A clean-up would take with them'
						. ' what people wrote or attached. Keep the rows to clean up, and the rows that name them, in tables of their own.';
					}
				}
			}

		// Where each form is placed.
		$core   = PermissionRegistry::core();
		$where  = [];
		$paths  = [];
		$byPath = [];

		foreach ($manifest['pages'] as $page)
			{
			$byPath[$page['kind']][$page['path']] = $page;

			if (!str_contains($page['path'], '#'))
				{
				$paths[$page['kind']][$page['path']] = true;
				}
			}

		foreach ($manifest['pages'] as $page)
			{
			$at = $json . '`pages` `' . ($page['path'] === '' ? '(the module\'s own address)' : $page['path']) . '`';

			if ($page['row'] !== null && !isset($tables[$page['row']]))
				{
				$faults[] = $at . ' says `row` `' . $page['row'] . '`, a table install.cbs does not declare.';
				}

			// P10-Q2 A: where the browser goes once a row is removed.
			$removes = [];

			foreach ($placed['pages/' . $page['sheet']] ?? [] as $name)
				{
				if ($plan[$name]['kind'] === 'remove')
					{
					$removes[] = $name;
					}
				}

			$after = $page['after_remove'] ?? null;

			if ($removes !== [] && $after === null)
				{
				$faults[] = $at . ' places the form for `' . $removes[0] . '`, which removes the page\'s own row, so the page needs'
					. ' `after_remove`: the path of the page the browser goes to afterwards ("notes").';
				}
			elseif ($after !== null && $removes === [] && isset($placed['pages/' . $page['sheet']]))
				{
				$faults[] = $at . ' says `after_remove`, and places no remove form. Remove `after_remove`, or check the page\'s'
					. ' sheet.';
				}
			elseif ($after !== null && !isset($paths[$page['kind']][$after]))
				{
				$faults[] = $at . ' says `after_remove` `' . ($after === '' ? '(the module\'s own address)' : $after) . '`, which is'
					. ' not a ' . $page['kind'] . ' page of this module with no number. It has: '
					. (($paths[$page['kind']] ?? []) === [] ? 'none' : implode(', ', array_map(static fn (string $p): string =>
						$p === '' ? '(the module\'s own address)' : $p, array_map('strval', array_keys($paths[$page['kind']]))))) . '.';
				}
			// Part 13 step 23c: the page gone to opens wherever this one does.
			elseif ($after !== null && !self::opensWherever($byPath[$page['kind']][$after], $page))
				{
				$faults[] = $at . ' says `after_remove` `' . ($after === '' ? '(the module\'s own address)' : $after) . '`, which opens'
					. ' only on ' . self::kindWords($manifest, $byPath[$page['kind']][$after]['kinds']) . ', and this page opens on '
					. (($page['kinds'] ?? []) === [] ? 'every project' : self::kindWords($manifest, $page['kinds'])) . '. After a removal'
					. ' the browser would land on a page that answers 404.';
				}

			foreach ($placed['pages/' . $page['sheet']] ?? [] as $name)
				{
				$action = $plan[$name];
				$form   = ' places the form for `' . $name . '`';

				$where[$name][] = ModuleManifest::pageAddress($id, $page);

				// `with` takes the value from this page, so the page must have it.
				$fromPage = array_values((array) ($action['with'] ?? []));

				if (in_array('$project.id', $fromPage, true) && $page['kind'] !== 'project')
					{
					$faults[] = $at . $form . ', which takes $project.id from the page, and a site page has no project.';
					}

				// E2 security review 6c (R-P8): on a project page, a form that changes the page's row needs that row's
				// project, or anyone allowed the action in any project could change a row meant for the whole site.
				if ($page['kind'] === 'project' && $page['row'] !== null && in_array((string) ($action['kind'] ?? ''), ['change', 'set', 'remove'], true)
					&& isset($tables[$page['row']]) && !in_array('project', array_column($tables[$page['row']]['columns'], 'type'), true))
					{
					$faults[] = $at . $form . ', which changes the page\'s `' . $page['row'] . '` row, and `' . $page['row'] . '` has no'
						. ' `project` column: on a project page anyone allowed it in any project could change a row of the whole site.'
						. ' Give the table a `project` column, or put the form on a site page.';
					}

				if (in_array('$at.id', $fromPage, true) && $page['row'] === null)
					{
					$faults[] = $at . $form . ', which takes $at.id from the page, and this page has no row of its own: its path'
						. ' does not end in /# with a "row".';
					}

				if ($action['kind'] !== 'add' && $page['row'] !== $action['table'])
					{
					$faults[] = $at . $form . ', which ' . ($action['kind'] === 'remove' ? 'removes' : 'changes') . ' one row of `'
						. $action['table'] . '`. Such a form goes on that row\'s own page: a path ending in /# with "row": "'
						. $action['table'] . '".';
					}

				if ($page['kind'] !== 'site')
					{
					continue;
					}

				$scope = isset($manifest['permissions'][$action['allow']])
					? $manifest['permissions'][$action['allow']]['scope']
					: $core->scopeOf($action['allow']);

				if ($scope === 'project')
					{
					$faults[] = $at . $form . ', whose permission `' . $action['allow'] . '` is held only in a project. On a site'
						. ' page nobody could hold it, so the form could never be used.';
					}

				foreach ($action['fields'] as $column => $field)
					{
					if ($field['type'] === 'person' || $field['type'] === 'item')
						{
						$faults[] = $at . $form . ', which asks for `' . $column . '` (' . $field['type'] . '). A list of '
							. ($field['type'] === 'person' ? 'people' : 'items') . ' is drawn only on a project page, from that'
							. ' project.';
						}
					}
				}
			}

		// Part 13 step 23c: a row's own page naming kinds is where every link to
		// the row goes, so no row of its table may be added where it does not open.
		foreach ($words as $table => $entry)
			{
			$rowPage = is_string($entry['page'] ?? null) ? ($byPath['project'][$entry['page']] ?? null) : null;
			$need    = (array) ($rowPage['kinds'] ?? []);

			if ($rowPage === null || $need === [])
				{
				continue;
				}

			$opensAt = '`' . $table . '`\'s own page `' . $entry['page'] . '` opens only on ' . self::kindWords($manifest, $need);

			foreach ($manifest['pages'] as $page)
				{
				$opens = (array) ($page['kinds'] ?? []);

				if ($page['kind'] === 'project' && $opens !== [] && array_diff($opens, $need) === [])
					{
					continue;
					}

				foreach ($placed['pages/' . $page['sheet']] ?? [] as $name)
					{
					if ($plan[$name]['kind'] !== 'add' || $plan[$name]['table'] !== $table)
						{
						continue;
						}

					$faults[] = $json . '`pages` `' . ($page['path'] === '' ? '(the module\'s own address)' : $page['path']) . '` places the'
						. ' form for `' . $name . '`, which adds a row of `' . $table . '`, and opens on '
						. ($page['kind'] !== 'project' ? 'no project' : ($opens === [] ? 'every project' : self::kindWords($manifest, $opens)))
						. '. ' . $opensAt . ', so a row added here would link to a page that answers 404. Give this page `kinds` among'
						. ' those.';
					}
				}

			foreach ($reactions as $event => $reaction)
				{
				if (($plan[(string) $reaction['run']]['table'] ?? null) === $table)
					{
					$faults[] = $id . '/actions.cbs: {on ' . $event . '} runs `' . $reaction['run'] . '`, which adds a row of `' . $table
						. '` in whatever project the event happens in. ' . $opensAt . ', so such a row could link to a page that answers'
						. ' 404.';
					}
				}
			}

		$lines = [];
		$verbs = ['add' => 'adds a row to', 'change' => 'changes a row of', 'set' => 'sets one column of a row of',
			'remove' => 'removes a row of'];

		foreach ($plan as $name => $action)
			{
			// Step 21f: what the page fills, so the review says where every value comes from.
			$fromPage = [];

			foreach ((array) ($action['with'] ?? []) as $column => $path)
				{
				$fromPage[] = $column . ' = ' . $path;
				}

			// Part 15 step 25d: the column the row its form sits beside fills.
			if (isset($action['beside']))
				{
				$fromPage[] = $action['beside']['column'] . ' = the ' . $action['beside']['table'] . ' row its form sits beside';
				}

			// Part 12 step 22e: the site's words, so the review says what a save waits for and marks.
			$says = self::wordsReview($action, $plan, $tables);

			$lines[] = $name . ': ' . ($verbs[$action['kind']] ?? $action['kind']) . ' m_' . $id . '_' . $action['table']
				. ' (needs ' . $action['allow'] . ($action['rows'] === 'own' ? ', own rows only' : '') . '); '
				. (isset($where[$name]) ? 'form on ' . implode(', ', array_unique($where[$name])) : 'no page places its form')
				. ($fromPage !== [] ? '; from the page: ' . implode(', ', $fromPage) : '')
				. ($says !== [] ? '; ' . implode('; ', $says) : '')
				. ($action['log'] !== null ? '; recorded as ' . $action['log'] : '');
			}

		// Part 11 step 21c: what happens on its own.
		foreach ($reactions as $event => $reaction)
			{
			$fills = [];

			foreach ($reaction['with'] as $column => $value)
				{
				$value = (string) $value;

				// Engine 1.8.0 (M2 Part 4 step 4c, 4c-Q1 A): a column of the line's row. The
				// engine checked its table and type; this site reads only the four kinds of
				// row number (ModuleActions::eventValues).
				if (str_starts_with($value, 'row.'))
					{
					$type = (string) ($plan[$reaction['run']]['fields'][$column]['type'] ?? '');

					if (!in_array($type, ['id', 'person', 'project', 'item'], true))
						{
						$faults[] = $id . '/actions.cbs line ' . (int) $reaction['line'] . ': {on ' . $event . '} fills `' . $column
							. '` from `$event.' . $value . '`, a ' . ($type === '' ? 'column of no known type' : $type . ' column')
							. '. A reaction reads only an id, person, project or item column of the row its line is about.';
						}

					$fills[] = $column . ' = the ' . substr($value, 4) . ' of the row the line is about';
					continue;
					}

				$fills[] = $column . ' = ' . $value;
				}

			// U1 Part 0b: on which kinds of project, when module.json's `reactions` says.
			$only = (array) ($manifest['reactions'][$event] ?? []);

			$lines[] = 'when ' . $event . ($only === [] ? '' : ' in ' . self::kindWords($manifest, $only)) . ': runs ' . $reaction['run']
				. ' as the event\'s person (' . implode(', ', $fills) . ')';
			}

		foreach ($cleanups as $table => $cleanup)
			{
			// M2 Part 4 step 4b (P4-Q5 A): and the rows that name them.
			$with = [];

			foreach (ModuleManifest::namedBy((array) ($manifest['tables'] ?? []), (string) $table) as $link)
				{
				$with['m_' . $id . '_' . $link['table']] = true;
				}

			$lines[] = 'clean-up: removes rows of m_' . $id . '_' . $table . ' older than ' . (int) $cleanup['days'] . ' day'
				. ((int) $cleanup['days'] === 1 ? '' : 's') . ($cleanup['where'] !== null ? ' that match its condition' : '')
				. ($with === [] ? '' : ', and with them the rows of ' . implode(', ', array_keys($with)) . ' that name them');
			}

		// M2 Part 6 step 6a: "Import questions", who may use it and what it saves through.
		$import = $manifest['import'] ?? null;
		$qc     = $manifest['quiz_check'] ?? null;

		if (is_array($import) && is_array($qc) && isset($plan[$import['questions']], $plan[$import['choices']]))
			{
			$allow   = array_values(array_unique([(string) $plan[$import['questions']]['allow'], (string) $plan[$import['choices']]['allow']]));
			$lines[] = 'import questions: core\'s "Import questions" page for a row of m_' . $id . '_' . $qc['quiz'] . ' saves each question'
				. ' through ' . $import['questions'] . ' and each of its choices through ' . $import['choices'] . ', every field rule and log line'
				. ' applying (needs ' . implode(' and ', $allow) . ')';
			}

		// M2 Part 7 step 7a (P7-Q3 A): who {part add_members} lists and what one press saves.
		foreach ((array) ($manifest['add_members'] ?? []) as $adds)
			{
			if (!is_array($adds) || !isset($plan[$adds['action']]))
				{
				continue;
				}

			$a       = $plan[$adds['action']];
			$seeAll  = (string) ($manifest['tables'][(string) $a['table']]['see_all'] ?? '');
			$lines[] = 'add members' . (($adds['kinds'] ?? []) === [] ? '' : ' (on ' . implode(', ', (array) $adds['kinds']) . ')')
				. ': {part add_members} lists the members holding ' . $adds['holding'] . ' in the project (their own row or from'
				. ' a project above) with no row of m_' . $id . '_' . (string) $a['table'] . ' there yet, and one press saves a row for each through '
				. $adds['action'] . ', each row theirs (needs ' . (string) ($a['allow'] ?? '') . ($seeAll !== '' ? ' and ' . $seeAll : '') . ')';
			}

		return $lines;
		}

	/**
	 * Step 9b (see the header): what each table's rows take, against
	 * install.cbs, actions.cbs and the pages; faults on $faults, and $uses
	 * for ModuleTables::steps(): table => comments, tags, files, follows.
	 *
	 * @param array<string,mixed>                          $manifest
	 * @param array<string,array<string,mixed>>            $tables    SheetInstaller::plan()'s tables
	 * @param array<string,array<string,mixed>>            $plan      the declared actions
	 * @param array<string,array<int,array<string,mixed>>> $pageTrees pages/*.cbs that read, by path
	 * @param list<string>                                 $faults
	 * @param array<string,array<string,bool>>             $uses
	 */
	private static function takes(string $id, array $manifest, array $tables, array $plan, array $pageTrees, array &$faults,
		array &$uses): void
		{
		$json  = $id . '/module.json: ';
		$words = $manifest['tables'];
		$parts = SheetHostBfm::THING_PARTS;

		// The tables each log line is written for, and the kinds each table's lines feed.
		$lineTables = [];

		foreach ($plan as $action)
			{
			if ($action['log'] !== null)
				{
				$lineTables[$action['log']][$action['table']] = true;
				}
			}

		$notified = [];

		foreach ($manifest['notify'] ?? [] as $kind => $entry)
			{
			foreach ($entry['lines'] as $line)
				{
				foreach (array_keys($lineTables[$line] ?? []) as $table)
					{
					$notified[$table][$kind] = true;
					}
				}
			}

		$pages = [];
		$named = [];

		foreach ($manifest['pages'] as $page)
			{
			$pages[$page['kind']][$page['path']] = $page;
			$named['pages/' . $page['sheet']] ??= $page['path'] === '' ? '(the module\'s own address)' : $page['path'];
			}

		$projectOf = static function (array $info): ?string
			{
			foreach ($info['columns'] as $column => $c)
				{
				if (($c['type'] ?? '') === 'project')
					{
					return (string) $column;
					}
				}

			return null;
			};

		$rowPages  = [];
		$alsoPages = [];

		foreach ($tables as $table => $info)
			{
			$table    = (string) $table;
			$entry    = $words[$table] ?? null;
			$at       = $json . '`tables` `' . $table . '`';
			$project  = $projectOf($info);
			$owned    = !empty($info['owned']);
			$notifies = isset($notified[$table]);
			$want     = [];

			if ($entry !== null)
				{
				if (($entry['search'] ?? null) !== null)
					{
					$want[] = 'search';
					}

				foreach ($parts as $use)
					{
					if (!empty($entry[$use]))
						{
						$want[] = $use;
						}
					}
				}

			if ($want === [] && !$notifies)
				{
				if (($entry['page'] ?? null) !== null)
					{
					$faults[] = $at . ' says `page`, and its rows take none of search, comments, tags, files or notifications, so'
						. ' nothing links to its rows. Remove `page`.';
					}

				continue;
				}

			$takes = implode(', ', $want) . ($notifies ? ($want === [] ? '' : ', ') . 'notifications' : '');

			if ($want !== [])
				{
				$said = implode(', ', $want);

				if ($project === null)
					{
					$faults[] = $at . ' takes ' . $said . ', and the table has no `project` column. These belong to a project (its'
						. ' tags, its storage, the permissions that decide who finds a row), so the table needs one.';
					}

				if ($owned)
					{
					$faults[] = $at . ' takes ' . $said . ', and its rows belong to one person each (`owned`). A comment, tag, file'
						. ' or search result is shown by project permissions, so it would reach people who may not see the row.'
						. ' Notifications are the only one an owned table may have.';
					}

				if (($entry['shows'] ?? null) === null)
					{
					$faults[] = $at . ' takes ' . $said . ', so it needs `shows`: the row\'s name in search results, on a tag\'s page'
						. ' and beside its files.';
					}
				elseif (is_string($entry['shows']) && ($info['columns'][$entry['shows']]['type'] ?? '') === 'person')
					{
					// M2 Part 7 (P7-Q10 A): these show a row's name to everyone who may see the project.
					$faults[] = $at . ' takes ' . $said . ', and its `shows` `' . $entry['shows'] . '` is a person column: search results,'
						. ' a tag\'s page and a file list name the row to everyone who may see the project. Name it by a text column.';
					}
				}

			if (strlen($id . '_' . $table) > 40)
				{
				$faults[] = $at . ' takes ' . $takes . ', and its rows are recorded as `' . $id . '_' . $table . '`, '
					. strlen($id . '_' . $table) . ' characters. A table that takes any of these may have a kind (the module\'s'
					. ' id, _ and the table\'s name) of at most 40.';
				}

			// P10b-Q4 A: the row's own page.
			$page = $entry['page'] ?? null;
			$kind = $project !== null ? 'project' : 'site';

			if ($page === null)
				{
				$faults[] = $at . ' takes ' . $takes . ', so it needs `page`: the path of the row\'s own ' . $kind . ' page, where'
					. ' every link to a row goes ("' . $table . '/#").';
				}
			elseif (!isset($pages[$kind][$page]))
				{
				$faults[] = $at . ' says `page` `' . $page . '`, which is not a ' . $kind . ' page of this module. A table '
					. ($project !== null ? 'with' : 'without') . ' a `project` column opens at a ' . $kind . ' page.';
				}
			elseif (($pages[$kind][$page]['row'] ?? null) !== $table)
				{
				$faults[] = $at . ' says `page` `' . $page . '`, whose `row` is '
					. ($pages[$kind][$page]['row'] === null ? 'not given' : '`' . $pages[$kind][$page]['row'] . '`')
					. '. The row\'s own page says "row": "' . $table . '".';
				}
			else
				{
				$rowPages['pages/' . $pages[$kind][$page]['sheet']] = ['table' => $table, 'page' => $page,
					'parts' => array_values(array_intersect($parts, $want))];
				}

			// M2 Part 3 step 3g (P3-Q2 A): a second page where the row's parts may also go.
			$second = $entry['second_page'] ?? null;

			if ($second !== null)
				{
				$also = array_values(array_intersect($parts, $want));

				if ($also === [])
					{
					$faults[] = $at . ' says `second_page`, and its rows take none of comments, tags or files, so nothing could go'
						. ' there. Remove `second_page`.';
					}
				elseif (!isset($pages[$kind][$second]))
					{
					$faults[] = $at . ' says `second_page` `' . $second . '`, which is not a ' . $kind . ' page of this module. The second'
						. ' page is a ' . $kind . ' page, as the row\'s own page is.';
					}
				elseif (($pages[$kind][$second]['row'] ?? null) !== $table)
					{
					$faults[] = $at . ' says `second_page` `' . $second . '`, whose `row` is '
						. ($pages[$kind][$second]['row'] === null ? 'not given' : '`' . $pages[$kind][$second]['row'] . '`')
						. '. The second page shows the same row: it says "row": "' . $table . '" too.';
					}
				else
					{
					$alsoPages['pages/' . $pages[$kind][$second]['sheet']] = ['table' => $table, 'page' => $second, 'parts' => $also];
					}
				}

			// What search reads besides `shows`.
			foreach ($entry['search'] ?? [] as $column)
				{
				$c = $info['columns'][$column] ?? null;

				if ($c === null)
					{
					$faults[] = $at . ': `search` names `' . $column . '`, which is not a column of the table.';
					}
				elseif ($c['type'] !== 'text' && $c['type'] !== 'note')
					{
					$faults[] = $at . ': `search` names `' . $column . '`, a ' . $c['type'] . ' column. Search reads words: `text`'
						. ' and `note` columns.';
					}
				elseif ($column === ($entry['shows'] ?? null))
					{
					$faults[] = $at . ': `search` names `' . $column . '`, the table\'s `shows`, which is always searched as the'
						. ' row\'s title. List only the other columns.';
					}
				}

			$attached = array_values(array_intersect($parts, $want));

			// P10b-Q10 A: a row carrying comments, tags or files stays in its project.
			if ($attached !== [] && $project !== null)
				{
				foreach ($plan as $name => $action)
					{
					if ($action['table'] === $table && in_array($action['kind'], ['change', 'set'], true)
						&& (isset($action['fields'][$project]) || isset($action['with'][$project])))
						{
						$faults[] = $id . '/actions.cbs (line ' . $action['line'] . '): the action `' . $name . '` writes `' . $project
							. '`, the project of a row that takes ' . implode(', ', $attached) . '. Such a row cannot move to another'
							. ' project: its project is set when it is added.';
						}
					}
				}

			$use = [
				'comments' => in_array('comments', $want, true),
				'tags'     => in_array('tags', $want, true) && $project !== null,
				'files'    => in_array('files', $want, true),
				'follows'  => $attached !== [] || $notifies,
				];

			// The site's link tables take <table>_comments and so on.
			// `self_reported` is not decided here (step 9d), so it is read as possibly unset.
			foreach (ModuleTables::USES as $what => $steps)
				{
				if (empty($use[$what]))
					{
					continue;
					}

				foreach ($steps as $step)
					{
					$link = isset(ModuleTables::LINKS[$step]) ? $table . ModuleTables::LINKS[$step] : null;

					if ($link !== null && isset($tables[$link]))
						{
						$faults[] = $id . '/install.cbs: the table `' . $link . '` has the name of the site\'s own table for `'
							. $table . '`, which takes ' . $what . '. Give it another name.';
						}
					}
				}

			$uses[$table] = $use;
			}

		// P10b-Q8 A: whom a kind may tell, by the tables its lines come from.
		foreach ($manifest['notify'] ?? [] as $kind => $entry)
			{
			$at   = $json . '`notify` `' . $kind . '`';
			$from = [];

			foreach ($entry['lines'] as $line)
				{
				foreach (array_keys($lineTables[$line] ?? []) as $table)
					{
					$from[$table] = $line;
					}
				}

			foreach ($from as $table => $line)
				{
				$info = $tables[$table] ?? null;

				if ($info === null)
					{
					continue;
					}

				$about = ' and its line `' . $line . '` is written for `' . $table . '`';

				foreach ($entry['who'] as $who)
					{
					if (in_array($who, ['owner', 'responsible', 'see_all'], true) && empty($info['owned']))
						{
						$faults[] = $at . ' tells `' . $who . '`,' . $about . ', whose rows are not one person\'s (`owned`). `' . $who
							. '` is for tables whose rows each belong to someone.';
						}
					elseif ($who === 'see_all' && ($words[$table]['see_all'] ?? null) === null)
						{
						$faults[] = $at . ' tells `see_all`,' . $about . ', which says no `see_all` in `tables`, so nobody holds it.';
						}
					elseif (in_array($who, ['followers', 'project'], true) && $projectOf($info) === null)
						{
						$faults[] = $at . ' tells `' . $who . '`,' . $about . ', which has no `project` column. '
							. ($who === 'project' ? 'Only a row with a project has people following its project.'
								: 'Following a row, and the comments and mentions that start it, belong to rows with a project.');
						}
					}
				}
			}

		// P10b-Q5 A: the parts, on the row's own page and nowhere else.
		foreach ($pageTrees as $path => $tree)
			{
			$placed = self::thingParts($tree);
			$row    = $rowPages[$path] ?? null;
			$also   = $alsoPages[$path] ?? null;
			$where  = $json . '`pages` `' . ($named[$path] ?? $path) . '`';

			foreach ($placed as $part => $count)
				{
				if (($row === null || !in_array($part, $row['parts'], true)) && ($also === null || !in_array($part, $also['parts'], true)))
					{
					$faults[] = $where . ' places {part ' . $part . '}. It goes only on the row\'s own page of a table that takes '
						. $part . ', or its second page (`tables` <table> with "' . $part . '": true and "page" or "second_page" naming'
						. ' this page).';
					}
				elseif ($count > 1)
					{
					$faults[] = $where . ' places {part ' . $part . '} ' . $count . ' times; once is the most.';
					}
				}
			}

		foreach ($rowPages as $path => $row)
			{
			if (!isset($pageTrees[$path]))
				{
				continue;
				}

			$placed = self::thingParts($pageTrees[$path]);

			foreach ($row['parts'] as $part)
				{
				if (!isset($placed[$part]))
					{
					$faults[] = $json . '`tables` `' . $row['table'] . '` takes ' . $part . ', and its page `' . $row['page']
						. '` places no {part ' . $part . '}. Place it where they should show.';
					}
				}
			}
		}

	/**
	 * What the review says of an action's site words (Part 12 step 22e): what
	 * its save waits for and what it marks. For an all_steps_seen whose steps
	 * or choices table is `owned`, that each person counts only the rows they
	 * added (P12 reading 6 A, Danny 11-03: accepted, and said here, since that
	 * is how a person keeps a private deck of their own questions, and the
	 * Owner sees it before accepting a teacher's quiz built that way).
	 *
	 * Read for words only: step 9d has already said any fault in their shape,
	 * so anything of the wrong shape here is skipped, not reported again.
	 *
	 * @param array<string,mixed>               $action
	 * @param array<string,array<string,mixed>> $plan   the declared actions
	 * @param array<string,array<string,mixed>> $tables SheetInstaller::plan()'s tables
	 * @return list<string>
	 */
	private static function wordsReview(array $action, array $plan, array $tables): array
		{
		$said = (array) ($action['words'] ?? []);
		$out  = [];

		if (isset($said['all_steps_seen']))
			{
			$g       = array_values((array) ($said['all_steps_seen']['args'] ?? []));
			$steps   = $g[0][0] ?? null;
			$link    = $g[0][2] ?? null;
			$answers = $g[1][0] ?? null;
			$pick    = is_string($g[2][1] ?? null) ? explode('.', $g[2][1], 2)[0] : null;

			if (is_string($steps) && is_string($link) && is_string($answers))
				{
				// M2 Part 2 step 2d: the second form says which value is right.
				$value = count((array) ($g[2] ?? [])) === 3 && is_string($g[2][1] ?? null) && is_scalar($g[2][2] ?? null)
					? ' (an answer whose `' . $g[2][1] . '` is ' . $g[2][2] . ')' : '';
				$out[] = 'done only when every `' . $steps . '` row with this row\'s `' . $link . '` has a right answer in `' . $answers . '`'
					. $value;
				$choices = null;

				foreach ($plan as $other)
					{
					$to = $pick === null ? null : ($other['fields'][$pick]['rules']['one_of'] ?? null);

					if ((string) ($other['table'] ?? '') === $answers && is_string($to) && $to !== '')
						{
						$choices = $to;
						break;
						}
					}

				$own = [];

				foreach ([$steps, $choices] as $t)
					{
					if (is_string($t) && !empty($tables[$t]['owned']) && !in_array($t, $own, true))
						{
						$own[] = $t;
						}
					}

				foreach ($own as $t)
					{
					$out[] = '`' . $t . '` is owned, so each person counts only the `' . $t . '` rows they added';
					}
				}
			}

		if (isset($said['at_least']))
			{
			$g = array_values((array) (($said['at_least']['args'] ?? [])[0] ?? []));

			if (($g[1] ?? null) === 'seconds' && (is_int($g[0] ?? null) || is_string($g[0] ?? null)))
				{
				$out[] = 'not sooner than ' . (is_int($g[0]) ? number_format($g[0]) : 'the setting `' . $g[0] . '`\'s') . ' seconds'
					. (count($g) === 4 ? ' per step' : '') . ' after the row was started';
				}
			}

		if (isset($said['self_reported']))
			{
			$out[] = 'marks its rows self-reported';
			}

		// M2 Part 2 steps 2a and 2b.
		$for = (array) ((($said['for'] ?? [])['args'] ?? [])[0] ?? []);

		if (count($for) === 1 && is_string($for[0]))
			{
			$out[] = 'each row belongs to the person chosen in `' . $for[0] . '`, not to the person saving it; only those who see every'
				. ' row of the table may use it';
			}
		elseif (count($for) === 3 && is_string($for[0]) && is_string($for[2]))
			{
			// M2 Part 7 step 7b (P7-Q4 A).
			$out[] = 'each row belongs to the person whose `' . (string) ($action['beside']['table'] ?? $for[2]) . '` row the form sits'
				. ' beside, filled into `' . $for[0] . '` by the site, never picked in the form; only those who see every row of the table'
				. ' may use it';
			}

		if (isset($said['opens']))
			{
			$out[] = 'then opens the new row\'s own page';
			}

		// M2 Part 7 step 7a (P7-Q5 A).
		try
			{
			$once = Verbs\Once::columns($action);
			}
		catch (\LogicException)
			{
			$once = null;
			}

		if ($once !== null)
			{
			$out[] = 'refused when a row of `' . (string) ($action['table'] ?? '') . '`, in the bin or not and whoever\'s, already holds the same `'
				. implode('` and `', $once) . '`; a reaction it stops is skipped quietly';
			}

		return $out;
		}

	/**
	 * Step 9d (see the header): the site's words on each action, against
	 * install.cbs, the other actions and module.json; faults on $faults, and
	 * `self_reported` added to $uses for every table that holds the mark, for
	 * ModuleTables::steps(). Checks meaning only: what each word does at a
	 * save is Verbs\VerbRun's, inside ModuleSave's step (Part 12 step 22d).
	 *
	 * What an `id` column is a row of comes from the actions that write it
	 * (their `one_of`): that is the only place a module says it.
	 *
	 * @param array<string,mixed>               $manifest
	 * @param array<string,array<string,mixed>> $tables    SheetInstaller::plan()'s tables
	 * @param array<string,array<string,mixed>> $plan      the declared actions
	 * @param array<string,array<string,mixed>> $reactions event => its reaction
	 * @param list<string>                      $faults
	 * @param array<string,array<string,bool>>  $uses
	 */
	private static function siteWords(string $id, array $manifest, array $tables, array $plan, array $reactions, array &$faults,
		array &$uses): void
		{
		$json    = $id . '/module.json: ';
		$entries = $manifest['tables'];
		$runBy   = [];
		$oneOf   = [];

		foreach ($reactions as $event => $reaction)
			{
			$runBy[(string) $reaction['run']] ??= (string) $event;
			}

		foreach ($plan as $action)
			{
			foreach ($action['fields'] as $column => $field)
				{
				$target = $field['rules']['one_of'] ?? null;

				if (is_string($target))
					{
					$oneOf[(string) $action['table']][(string) $column][$target] = true;
					}
				}

			// M2 Part 4 step 4c: a `beside` column is written `one_of` its table too
			// (Verbs\AllStepsSeen::spec reads it the same way).
			$beside = $action['beside'] ?? null;

			if (is_array($beside) && is_string($beside['column'] ?? null) && is_string($beside['table'] ?? null) && $beside['table'] !== '')
				{
				$oneOf[(string) $action['table']][$beside['column']][$beside['table']] = true;
				}
			}

		$typeOf = static fn (string $table, string $column): ?string => isset($tables[$table]['columns'][$column])
			? (string) $tables[$table]['columns'][$column]['type'] : null;

		// M2 Part 3 step 3h (P3-Q3 A): `no_loop` in a {field}, on a column naming another row of its own table.
		$looped = [];

		foreach ($plan as $action)
			{
			$table = (string) $action['table'];

			foreach ($action['fields'] as $column => $field)
				{
				$word = $field['rules']['words']['no_loop'] ?? null;

				if ($word === null || isset($looped[$table . '.' . $column]))
					{
					continue;
					}

				$looped[$table . '.' . $column] = true;

				if ($typeOf($table, (string) $column) !== 'id' || ($field['rules']['one_of'] ?? null) !== $table)
					{
					$faults[] = $id . '/actions.cbs (line ' . (int) ($word['line'] ?? $action['line']) . '): `{field ' . $table . '.' . $column
						. '}` says `no_loop`, and `' . $column . '` is not an `id` column `one_of ' . $table . '`. no_loop is for a column'
						. ' that names another row of its own table, such as a lesson that opens after another lesson.';
					}
				}
			}

		$marks  = [];
		$finish = [];
		$named  = [];

		foreach ($plan as $name => $action)
			{
			$said  = (array) ($action['words'] ?? []);
			$table = (string) $action['table'];
			$at    = static fn (string $word): string => $id . '/actions.cbs (line ' . (int) ($said[$word]['line'] ?? $action['line'])
				. '): the action `' . $name . '` says `' . $word . '`';

			// at_least (P12-Q4 A, Q5 A)
			if (isset($said['at_least']))
				{
				$groups = (array) $said['at_least']['args'];
				$g      = (array) ($groups[0] ?? []);
				$perStep = count($g) === 4 && ($g[2] ?? null) === 'per' && ($g[3] ?? null) === 'step';

				if (count($groups) !== 1 || !(count($g) === 2 || $perStep) || ($g[1] ?? null) !== 'seconds')
					{
					$faults[] = $at('at_least') . ', which is written `at_least <seconds> seconds` or `at_least <seconds> seconds per'
						. ' step`: a whole number, or one of this module\'s int settings, then the word `seconds`.';
					}
				elseif (is_int($g[0]))
					{
					if ($g[0] < 1 || $g[0] > ModuleManifest::INT_LIMIT)
						{
						$faults[] = $at('at_least') . ' ' . $g[0] . ' seconds. The minimum is a whole number of seconds from 1 to'
							. ' 1,000,000,000.';
						}
					}
				else
					{
					$setting = $manifest['settings'][(string) $g[0]] ?? null;
					$ints    = array_keys(array_filter($manifest['settings'], static fn (array $s): bool => $s['type'] === 'int'));

					if ($setting === null)
						{
						$faults[] = $at('at_least') . ' `' . $g[0] . '` seconds, and `' . $g[0] . '` is not one of this module\'s'
							. ' settings in module.json. Its int settings: ' . ($ints === [] ? 'none' : implode(', ', $ints)) . '.';
						}
					elseif ($setting['type'] !== 'int')
						{
						$faults[] = $at('at_least') . ' `' . $g[0] . '` seconds, a ' . $setting['type'] . ' setting. The minimum is a'
							. ' number of seconds, so it must be an int setting.';
						}
					elseif ((int) $setting['min'] < 0)
						{
						$faults[] = $at('at_least') . ' `' . $g[0] . '` seconds, and that setting may be set as low as '
							. (int) $setting['min'] . '. A number of seconds is not below 0: give it a `min` of 0 or more.';
						}
					}

				if ($perStep && !isset($said['all_steps_seen']))
					{
					$faults[] = $at('at_least') . ' `per step`, and says no `all_steps_seen`. `per step` multiplies the minimum by'
						. ' the steps all_steps_seen counts on the same action, so it needs one there.';
					}
				}

			// all_steps_seen (P12-Q1 A, Q6 A, Q7 A)
			if (isset($said['all_steps_seen']))
				{
				$groups = array_values((array) $said['all_steps_seen']['args']);
				$plain  = static fn (array $g): bool => count($g) === 3 && ($g[1] ?? null) === 'by' && is_string($g[0]) && is_string($g[2])
					&& !str_contains($g[0], '.') && !str_contains($g[2], '.');
				$right  = array_values((array) ($groups[2] ?? []));
				// M2 Part 2 step 2d (M2-Q9 A): `right <column> <value>`, an answer's own `choices` column holding a value.
				$byValue = count($right) === 3 && ($right[0] ?? null) === 'right' && is_string($right[1] ?? null)
					&& !str_contains((string) $right[1], '.') && (is_string($right[2] ?? null) || is_int($right[2] ?? null));

				if (count($groups) !== 3 || !$plain((array) $groups[0]) || !$plain((array) $groups[1]) || !($byValue || (count($right) === 2
					&& ($right[0] ?? null) === 'right' && is_string($right[1] ?? null) && substr_count((string) $right[1], '.') === 1)))
					{
					$faults[] = $at('all_steps_seen') . ', which is written `all_steps_seen <steps> by <column>, <answers> by'
						. ' <column>, right <column>.<flag>`: the table of steps and the column it shares with this row, the table'
						. ' of answers and its column pointing at this row, and the answers\' chosen column with the flag that'
						. ' marks a right choice (all_steps_seen question by quiz, answer by sitting, right choice.correct); or, where'
						. ' an answer picks no choice, `right <column> <value>`: a `choices` column of the answers and the choice that'
						. ' counts as right (right knew yes).';
					}
				else
					{
					[$steps, , $link]   = $groups[0];
					[$answers, , $back] = $groups[1];
					[$pick, $flag]      = $byValue ? [(string) $right[1], null] : explode('.', (string) $right[1]);
					$here               = $at('all_steps_seen');
					$known              = true;

					foreach (['steps' => $steps, 'answers' => $answers] as $what => $other)
						{
						if (!isset($tables[$other]))
							{
							$faults[] = $here . ' with `' . $other . '` as its ' . $what . ', a table install.cbs does not declare.'
								. ' It declares: ' . implode(', ', array_keys($tables)) . '.';
							$known    = false;
							}
						}

					if ($known && count(array_unique([$table, $steps, $answers])) !== 3)
						{
						$faults[] = $here . ', naming `' . $steps . '` and `' . $answers . '`. It needs three different tables: the'
							. ' action\'s own (`' . $table . '`, the row being finished), its steps and its answers.';
						$known    = false;
						}

					if ($known)
						{
						$finish[$table] = $answers;

						// The steps: those sharing the row's <link>, which the save must not change.
						$stepType = $typeOf($steps, $link);
						$rowType  = $typeOf($table, $link);

						if ($stepType !== 'id' || $rowType !== 'id')
							{
							$faults[] = $here . ' `' . $steps . ' by ' . $link . '`. `' . $link . '` must be an `id` column of both `'
								. $steps . '` and `' . $table . '` (the row both point at: a step counts when it has this row\'s `'
								. $link . '`); it is ' . ($stepType === null ? 'not a column' : 'a ' . $stepType . ' column') . ' of `'
								. $steps . '` and ' . ($rowType === null ? 'not a column' : 'a ' . $rowType . ' column') . ' of `'
								. $table . '`.';
							}
						elseif (isset($action['fields'][$link]) || isset(((array) ($action['with'] ?? []))[$link]))
							{
							$faults[] = $here . ' `' . $steps . ' by ' . $link . '`, and the action writes `' . $link . '` itself, so the'
								. ' save that is checked could change which steps it counts. Leave `' . $link . '` out of this action.';
							}

						// The answers: rows of <answers> whose <back> is this row.
						$backType = $typeOf($answers, $back);
						$backTo   = array_keys($oneOf[$answers][$back] ?? []);

						if ($backType !== 'id')
							{
							$faults[] = $here . ' `' . $answers . ' by ' . $back . '`. `' . $back . '` must be an `id` column of `'
								. $answers . '` pointing at rows of `' . $table . '`; it is '
								. ($backType === null ? 'not a column of it.' : 'a ' . $backType . ' column.');
							}
						elseif ($backTo !== [] && $backTo !== [$table])
							{
							$faults[] = $here . ' `' . $answers . ' by ' . $back . '`, and the actions that write `' . $answers . '.'
								. $back . '` give it `one_of ' . implode('`, `one_of ', $backTo) . '`, so it points at rows of '
								. 'another table, not `' . $table . '`.';
							}

						// What is right: the chosen row's flag, judged by the server (the regardless list).
						$pickType = $typeOf($answers, $pick);
						$choices  = array_keys($oneOf[$answers][$pick] ?? []);

						if ($byValue)
							{
							self::rightByValue($here, $steps, $answers, $pick, $right[2], $plan, $oneOf, $typeOf, $faults);
							}
						elseif ($pickType !== 'id')
							{
							$faults[] = $here . ' `right ' . $right[1] . '`. `' . $pick . '` must be an `id` column of `' . $answers
								. '`, the choice each answer picked; it is ' . ($pickType === null ? 'not a column of it.' : 'a '
								. $pickType . ' column.');
							}
						elseif (count($choices) !== 1)
							{
							$faults[] = $here . ' `right ' . $right[1] . '`, and ' . ($choices === [] ? 'no action writes `' . $answers
								. '.' . $pick . '` with `one_of <table>`' : 'the actions that write `' . $answers . '.' . $pick
								. '` name more than one table in `one_of`') . ', so the table of choices it picks from is not one known'
								. ' table.';
							}
						elseif ($choices[0] === $steps || $choices[0] === $table)
							{
							$faults[] = $here . ' `right ' . $right[1] . '`, and `' . $pick . '` picks from `' . $choices[0] . '`. The'
								. ' choices are a table of their own, each choice belonging to one step.';
							}
						else
							{
							$choice   = $choices[0];
							$flagType = $typeOf($choice, $flag);
							$toStep   = [];

							foreach (array_keys($tables[$choice]['columns'] ?? []) as $column)
								{
								if ($typeOf($choice, (string) $column) === 'id' && isset($oneOf[$choice][$column][$steps]))
									{
									$toStep[] = (string) $column;
									}
								}

							if ($flagType !== 'flag')
								{
								$faults[] = $here . ' `right ' . $right[1] . '`. `' . $flag . '` must be a `flag` column of `' . $choice
									. '`, the table `' . $answers . '.' . $pick . '` picks from: set on a right choice. It is '
									. ($flagType === null ? 'not a column of it.' : 'a ' . $flagType . ' column.');
								}

							if (count($toStep) !== 1)
								{
								$faults[] = $here . ', and `' . $choice . '` has ' . (count($toStep) === 0 ? 'no' : count($toStep))
									. ' `id` column' . (count($toStep) === 1 ? '' : 's') . ' written with `one_of ' . $steps . '`'
									. ($toStep === [] ? '' : ' (' . implode(', ', $toStep) . ')') . '. It needs exactly one: the step each'
									. ' choice belongs to, so a right choice can be counted for its step.';
								}
							}
						}
					}
				}

			// An all_steps_seen whose tables could not be read has its own fault; "nothing marks" the
			// row's table would only repeat it.
			if (isset($said['all_steps_seen']) && !isset($finish[$table]))
				{
				$named[$table] = true;
				}

			// self_reported (P12-Q8 A; the regardless list)
			if (isset($said['self_reported']))
				{
				$marks[$table][] = (string) $name;

				if (isset($runBy[$name]))
					{
					$faults[] = $at('self_reported') . ', and `{on ' . $runBy[$name] . '}` runs it. A reaction is not the person'
						. ' reporting, so the rows it saves cannot be marked as their own report.';
					}

				if (empty($entries[$table]['self_reported']))
					{
					$faults[] = $at('self_reported') . ', so module.json\'s `tables` `' . $table . '` needs "self_reported": true: the'
						. ' site adds the column that holds the mark.';
					}
				}
			}

		// P12-Q9 A: a finish resting on a self-reported answer is marked too.
		foreach ($finish as $row => $answers)
			{
			if (isset($marks[$answers]) && empty($entries[$row]['self_reported']))
				{
				$faults[] = $json . '`tables` `' . $row . '` needs "self_reported": true: all_steps_seen finishes its rows from'
					. ' answers in `' . $answers . '`, which `' . implode('`, `', $marks[$answers]) . '` marks self-reported, and a'
					. ' finish resting on any such answer is marked too.';
				}
			}

		foreach ($entries as $table => $entry)
			{
			if (empty($entry['self_reported']) || !isset($tables[$table]))
				{
				continue;
				}

			if (!isset($marks[$table]) && !isset($named[$table]) && !(isset($finish[$table]) && isset($marks[$finish[$table]])))
				{
				$faults[] = $json . '`tables` `' . $table . '` says "self_reported": true, and nothing marks its rows: no action on it'
					. ' says `self_reported`, and it is not finished by all_steps_seen from self-reported answers. Check the'
					. ' spelling, or remove it.';
				}

			$uses[(string) $table]['self_reported'] = true;
			}
		}

	/**
	 * all_steps_seen's second form, `right <column> <value>` (M2 Part 2 step 2d,
	 * M2-Q9 A): <column> is a field of the answers with `choices` (as the
	 * actions writing it say), <value> one of them, and the answers have
	 * exactly one `id` column written `one_of <steps>`, the step each answer
	 * answers (an answer picks no choice, so it names its step itself).
	 *
	 * @param array<string,array<string,mixed>>         $plan
	 * @param array<string,array<string,array<string,bool>>> $oneOf table => column => target => true
	 * @param \Closure(string,string):?string             $typeOf
	 * @param list<string>                                $faults
	 */
	private static function rightByValue(string $here, string $steps, string $answers, string $column, mixed $value, array $plan,
		array $oneOf, \Closure $typeOf, array &$faults): void
		{
		$said    = ' `right ' . $column . ' ' . $value . '`';
		$choices = null;

		foreach ($plan as $other)
			{
			if ((string) ($other['table'] ?? '') !== $answers || !isset($other['fields'][$column]))
				{
				continue;
				}

			$list = $other['fields'][$column]['rules']['choices'] ?? null;

			if (is_array($list))
				{
				$choices = array_map('strval', $list);
				break;
				}
			}

		if ($typeOf($answers, $column) === null)
			{
			$faults[] = $here . $said . '. `' . $column . '` is not a column of `' . $answers . '`.';
			}
		elseif ($choices === null)
			{
			$faults[] = $here . $said . ', and no action writes `' . $answers . '.' . $column . '` with `choices`. The value an'
				. ' answer holds must be one of a known list: give the column `choices` in its {field} block.';
			}
		elseif (!in_array((string) $value, $choices, true))
			{
			$faults[] = $here . $said . ', and ' . $value . ' is not one of `' . $answers . '.' . $column . '`\'s choices ('
				. implode(', ', $choices) . '), so no answer could ever be right.';
			}

		$toStep = [];

		foreach ($oneOf[$answers] ?? [] as $c => $targets)
			{
			if ($typeOf($answers, (string) $c) === 'id' && isset($targets[$steps]))
				{
				$toStep[] = (string) $c;
				}
			}

		if (count($toStep) !== 1)
			{
			$faults[] = $here . $said . ', and `' . $answers . '` has ' . (count($toStep) === 0 ? 'no' : count($toStep)) . ' `id` column'
				. (count($toStep) === 1 ? '' : 's') . ' written with `one_of ' . $steps . '`' . ($toStep === [] ? '' : ' ('
				. implode(', ', $toStep) . ')') . '. It needs exactly one: the step each answer answers, since an answer picks no'
				. ' choice to say it.';
			}
		}

	/**
	 * Step 9f (M2 Part 2 steps 2a and 2b; M2-Q8 A, M2-Q13 A): `opens` and
	 * `for <person column>`. The engine has held both to add actions and their
	 * shape to the line (`opens` nothing, `for` names and numbers). Here:
	 *
	 *   opens  no reaction runs the action; there is one page to open
	 *          (Verbs\Opens::page); every page placing the form is of that
	 *          page's kind and, on project pages, opens on every kind it does;
	 *          on a table with a `project` column the action fills it
	 *          `with <column> = $project.id`
	 *   for    one name; no reaction runs the action; the table `owned` and
	 *          saying `see_all`; the name a `person` field of the action, and
	 *          `required`
	 *
	 * @param array<string,mixed>               $manifest
	 * @param array<string,array<string,mixed>> $tables    SheetInstaller::plan()'s tables
	 * @param array<string,array<string,mixed>> $plan      the declared actions
	 * @param array<string,array<string,mixed>> $reactions event => its reaction
	 * @param array<string,list<string>>        $placed    a page's sheet path => the actions whose forms it places
	 * @param list<string>                      $faults
	 */
	private static function opensAndFor(string $id, array $manifest, array $tables, array $plan, array $reactions, array $placed,
		array &$faults): void
		{
		$runBy = [];

		foreach ($reactions as $event => $reaction)
			{
			$runBy[(string) $reaction['run']] ??= (string) $event;
			}

		$on = [];

		foreach ($manifest['pages'] as $page)
			{
			foreach ($placed['pages/' . $page['sheet']] ?? [] as $name)
				{
				$on[$name][] = $page;
				}
			}

		$address = static fn (array $p): string => $p['path'] === '' ? '(the module\'s own address)' : (string) $p['path'];

		foreach ($plan as $name => $action)
			{
			$said  = (array) ($action['words'] ?? []);
			$table = (string) $action['table'];
			$at    = static fn (string $word): string => $id . '/actions.cbs (line ' . (int) ($said[$word]['line'] ?? $action['line'])
				. '): the action `' . $name . '` says `' . $word . '`';

			if (isset($said[Verbs\Opens::NAME]))
				{
				$here = $at(Verbs\Opens::NAME);

				if (isset($runBy[$name]))
					{
					$faults[] = $here . ', and `{on ' . $runBy[$name] . '}` runs it. A reaction has no browser to send to the new row\'s'
						. ' page.';
					}

				[$target, $why] = Verbs\Opens::page($manifest['pages'], $manifest['tables'], $table);

				if ($target === null)
					{
					$faults[] = $here . ', and ' . $why;
					}
				else
					{
					foreach ($on[$name] ?? [] as $page)
						{
						if ($page['kind'] !== $target['kind'])
							{
							$faults[] = $here . ', and its form is on the ' . $page['kind'] . ' page `' . $address($page) . '`, while the new'
								. ' row\'s page `' . $address($target) . '` is a ' . $target['kind'] . ' page. The browser goes there with'
								. ' the address the form was posted to, so both must be of one kind.';
							}
						elseif ($page['kind'] === 'project' && !self::opensWherever($target, $page))
							{
							$faults[] = $here . ', and the new row\'s page `' . $address($target) . '` opens only on '
								. self::kindWords($manifest, (array) $target['kinds']) . ', while the form is on `' . $address($page)
								. '`, which opens on ' . (($page['kinds'] ?? []) === [] ? 'every project' : self::kindWords($manifest,
								$page['kinds'])) . '. After the save the browser would land on a page that answers 404.';
							}
						}

					$projectColumn = null;

					foreach ((array) ($tables[$table]['columns'] ?? []) as $column => $info)
						{
						if (($info['type'] ?? null) === 'project')
							{
							$projectColumn = (string) $column;
							break;
							}
						}

					if ($projectColumn !== null && $target['kind'] === 'project'
						&& ((((array) ($action['with'] ?? []))[$projectColumn] ?? null) !== '$project.id'))
						{
						$faults[] = $here . ', and `' . $table . '` has a `project` column, `' . $projectColumn . '`, that the action does'
							. ' not fill from the page. The new row\'s page answers only at its own project\'s address: give the action `with '
							. $projectColumn . ' = $project.id`.';
						}
					}
				}

			if (isset($said[Verbs\ForPerson::NAME]))
				{
				$here   = $at(Verbs\ForPerson::NAME);
				$groups = array_values((array) ($said[Verbs\ForPerson::NAME]['args'] ?? []));
				$only   = array_values((array) ($groups[0] ?? []));

				if (count($groups) !== 1 || !Verbs\ForPerson::shapeOk($only))
					{
					$faults[] = $here . ', which is written `for <column>`: one person field of the action, the person the new row'
						. ' belongs to (for pupil); or `for <column> from <beside column>`: the owner of the row the form sits beside'
						. ' (for pupil from enrollment).';
					continue;
					}

				$column = (string) $only[0];
				$from   = count($only) === 3 ? (string) $only[2] : null;
				$here  .= ' ' . $column . ($from === null ? '' : ' from ' . $from);

				if (isset($runBy[$name]))
					{
					$faults[] = $here . ', and `{on ' . $runBy[$name] . '}` runs it. A reaction is nobody choosing a person: its rows'
						. ' belong to the person its event is about.';
					}

				if (empty($tables[$table]['owned']))
					{
					$faults[] = $here . ', and `' . $table . '` is not marked `owned` in install.cbs. `for` says whose row it is, and'
						. ' only an owned table\'s rows belong to one person.';
					}
				elseif (($manifest['tables'][$table]['see_all'] ?? null) === null)
					{
					$faults[] = $here . ', and module.json\'s `tables` `' . $table . '` says no `see_all`. Only someone who sees every'
						. ' row of `' . $table . '` may make one for another person, and without `see_all` nobody does.';
					}

				$field = $action['fields'][$column] ?? null;

				// M2 Part 7 step 7b (P7-Q4 A): `for <person column> from <beside column>`, the owner of the row beside.
				if ($from !== null)
					{
					$faults = array_merge($faults, self::forFrom($here, $table, $column, $from, $action, $tables));
					}
				elseif (!is_array($field))
					{
					$faults[] = $here . ', and `' . $column . '` is not one of the action\'s `fields`. Name the person field the form'
						. ' asks for.';
					}
				elseif (($field['type'] ?? null) !== 'person')
					{
					$faults[] = $here . ', and `' . $column . '` is a ' . (string) ($field['type'] ?? '') . ' column. `for` names a'
						. ' `person` field: the person the row belongs to.';
					}
				elseif (empty($field['rules']['required']))
					{
					$faults[] = $here . ', and `' . $column . '` is not `required`. A row made for nobody would belong to the person'
						. ' saving it: give `' . $column . '` `required` in its {field} block.';
					}
				}

			// M2 Part 7 step 7a (P7-Q5 A): `once <column>, <column> ...`, columns the action writes.
			if (isset($said[Verbs\Once::NAME]))
				{
				$here   = $at(Verbs\Once::NAME);
				$groups = array_values((array) ($said[Verbs\Once::NAME]['args'] ?? []));
				$names  = [];
				$shape  = $groups !== [] && count($groups) <= Verbs\Once::MOST;

				foreach ($groups as $group)
					{
					$group = array_values((array) $group);

					if (count($group) !== 1 || !is_string($group[0]) || str_contains($group[0], '.'))
						{
						$shape = false;
						break;
						}

					$names[] = $group[0];
					}

				if (!$shape)
					{
					$faults[] = $here . ', which is written `once <column>, <column>`: 1 to ' . Verbs\Once::MOST . ' columns of `' . $table
						. '`, a comma between each (once course, pupil).';
					continue;
					}

				$writes = array_fill_keys(array_merge(array_keys((array) ($action['fields'] ?? [])), array_keys((array) ($action['with'] ?? []))), true);
				$beside = $action['beside']['column'] ?? null;

				if (is_string($beside) && $beside !== '')
					{
					$writes[$beside] = true;
					}

				// M2 Part 7 step 7b: `for <person> from <beside>` fills its person column too.
				$forGroup = array_values((array) ((($said[Verbs\ForPerson::NAME] ?? [])['args'] ?? [])[0] ?? []));

				if (count($forGroup) === 3 && Verbs\ForPerson::shapeOk($forGroup))
					{
					$writes[(string) $forGroup[0]] = true;
					}

				$seen = [];

				foreach ($names as $column)
					{
					if (isset($seen[$column]))
						{
						$faults[] = $here . ', and names `' . $column . '` twice.';
						continue;
						}

					$seen[$column] = true;
					$type          = $tables[$table]['columns'][$column]['type'] ?? null;

					if ($type === null)
						{
						$faults[] = $here . ', and `' . $table . '` has no column `' . $column . '` in install.cbs.';
						}
					elseif ($type === 'note')
						{
						$faults[] = $here . ', and `' . $column . '` is a `note` column. `once` compares short values (a row, a person,'
							. ' a date, a word), not long text.';
						}
					elseif (!isset($writes[$column]))
						{
						$faults[] = $here . ', and the action does not write `' . $column . '` (not a field, a `with` column or its `beside`'
							. ' column), so every new row would hold the same empty value there and only the first could be saved.';
						}
					}
				}
			}
		}

	/**
	 * Step 9f's rules for `for <person column> from <beside column>` (M2 Part 7
	 * step 7b, P7-Q4 A): the beside column is the action's own `beside` column,
	 * over an `owned` table (its rows belong to one person each); the person
	 * column is a `person` column of the action's table that neither a field
	 * nor a `with` fills (the site fills it). The rest of `for`'s rules (owned,
	 * see_all, no reaction) are 9f's own.
	 *
	 * @param array<string,mixed>               $action the action's plan
	 * @param array<string,array<string,mixed>> $tables install.cbs as SheetInstaller plans it
	 * @return list<string>
	 */
	private static function forFrom(string $here, string $table, string $column, string $from, array $action, array $tables): array
		{
		$faults       = [];
		$besideColumn = $action['beside']['column'] ?? null;
		$besideTable  = $action['beside']['table'] ?? null;
		$type         = $tables[$table]['columns'][$column]['type'] ?? null;

		if (!is_string($besideColumn) || $besideColumn === '')
			{
			$faults[] = $here . ', and the action says no `beside`. The person is the owner of the row the form sits beside: give the'
				. ' action `beside ' . $from . '`.';
			}
		elseif ($besideColumn !== $from)
			{
			$faults[] = $here . ', and the action sits `beside ' . $besideColumn . '`. `from` names the action\'s own `beside` column.';
			}
		elseif (!is_string($besideTable) || empty($tables[$besideTable]['owned']))
			{
			$faults[] = $here . ', and `' . (string) $besideTable . '`, the table the form sits beside, is not marked `owned` in'
				. ' install.cbs. Only an owned table\'s rows each belong to one person.';
			}

		if ($type === null)
			{
			$faults[] = $here . ', and `' . $table . '` has no column `' . $column . '` in install.cbs.';
			}
		elseif ($type !== 'person')
			{
			$faults[] = $here . ', and `' . $column . '` is a ' . (string) $type . ' column. `for` names a `person` column: the person the'
				. ' row belongs to.';
			}

		if (isset($action['fields'][$column]))
			{
			$faults[] = $here . ', and `' . $column . '` is one of the action\'s `fields`. With `from`, the site fills it with the owner of'
				. ' the row beside; take it out of `fields` (and its {field} block), so nobody picks a person.';
			}

		if (isset($action['with'][$column]))
			{
			$faults[] = $here . ', and `' . $column . '` is filled `with` a page value too. With `from`, the site fills it with the owner of'
				. ' the row beside, and nothing else may.';
			}

		return $faults;
		}

	/**
	 * Step 9i (M2 Part 3 step 3i, P3-Q4 A): each `tables.<t>.names` entry is
	 * an `id` column of <t> naming a row of another of this module's tables,
	 * one whose rows go to a bin (it has a `project` column); a {field} that
	 * gives the column `one_of` agrees; and following `names` from table to
	 * table never comes back to where it started (SheetHostBfm::condition()
	 * follows the chain on every read).
	 *
	 * @param array<string,mixed>                     $manifest
	 * @param array<string,array<string,mixed>>       $tables   install.cbs as SheetInstaller plans it
	 * @param array<string,array<string,mixed>>       $plan     the declared actions
	 * @param list<string>                            $faults
	 */
	private static function names(string $id, array $manifest, array $tables, array $plan, array &$faults): void
		{
		$graph = [];

		foreach ($manifest['tables'] ?? [] as $table => $entry)
			{
			foreach ((array) ($entry['names'] ?? []) as $column => $target)
				{
				$table  = (string) $table;
				$column = (string) $column;
				$target = (string) $target;
				$at     = $id . '/module.json: `tables` `' . $table . '` says `names` `' . $column . '` is `' . $target . '`';

				if (!isset($tables[$table]))
					{
					$faults[] = $at . ', and install.cbs has no table `' . $table . '`.';
					continue;
					}

				$type = $tables[$table]['columns'][$column]['type'] ?? null;

				if ($type === null)
					{
					$faults[] = $at . ', and `' . $table . '` has no column `' . $column . '` in install.cbs.';
					continue;
					}

				if ($type !== 'id')
					{
					$faults[] = $at . ', and `' . $column . '` is a `' . $type . '` column. Only an `id` column holds the number of another'
						. ' row.';
					continue;
					}

				if ($target === $table)
					{
					$faults[] = $at . ': its own table. `names` hides a row while the row it names is in the bin, and a row of the same'
						. ' table (a lesson that opens after another) is hidden only one step down the chain. Leave it out; a field rule'
						. ' such as no_loop is the tool for such a column.';
					continue;
					}

				if (!isset($tables[$target]))
					{
					$faults[] = $at . ', and install.cbs has no table `' . $target . '`. A column may name a row of another of this'
						. ' module\'s own tables.';
					continue;
					}

				if (!in_array('project', array_column($tables[$target]['columns'], 'type'), true))
					{
					$faults[] = $at . ', and `' . $target . '` has no `project` column, so its rows never go to a bin: they are removed'
						. ' at once. `names` is for a row that can be in the bin and come back.';
					continue;
					}

				// E2 security review 6c (R-U1): the naming row carries its project too, so the site limits it to the projects
				// the reader may see, as it does the row it names, and a project page ties it to the page's project.
				if (!in_array('project', array_column($tables[$table]['columns'], 'type'), true))
					{
					$faults[] = $at . ', and `' . $table . '` has no `project` column of its own. A row that names a row of a'
						. ' table with a `project` column needs one too (filled the same), so that nobody reads or changes it from a'
						. ' project it is not in.';
					continue;
					}

				foreach ($plan as $action)
					{
					if ((string) $action['table'] !== $table)
						{
						continue;
						}

					$oneOf = $action['fields'][$column]['rules']['one_of'] ?? null;

					if (is_string($oneOf) && $oneOf !== $target)
						{
						$faults[] = $at . ', and `{field ' . $table . '.' . $column . '}` says `one_of ' . $oneOf . '`. Both name the table'
							. ' whose row the column holds: make them the same.';
						break;
						}
					}

				$graph[$table][$target] = true;
				}
			}

		// No chain of `names` comes back to where it started.
		foreach (array_keys($graph) as $start)
			{
			$seen = [];
			$path = [$start];
			$todo = [[$start, [$start]]];

			while ($todo !== [])
				{
				[$at, $path] = array_pop($todo);

				foreach (array_keys($graph[$at] ?? []) as $next)
					{
					if ($next === $start)
						{
						$faults[] = $id . '/module.json: `tables` `names` go round in a loop: ' . implode(', ', array_merge($path, [$start]))
							. '. Each would hide the next while it is in the bin, with no end; take one of them out.';
						break 3;
						}

					if (!isset($seen[$next]))
						{
						$seen[$next] = true;
						$todo[]      = [$next, array_merge($path, [$next])];
						}
					}
				}
			}
		}

	/**
	 * Step 9h (M2 Part 3 step 3g, P3-Q2 A): each page's `link` goes to a page
	 * of this module of the same kind, and one with a number to a page of the
	 * same row; a page with a `link` places {part link} once, and a page
	 * without one places none.
	 *
	 * @param array<string,mixed>                          $manifest
	 * @param array<string,array<int,array<string,mixed>>> $pageTrees pages/*.cbs that read, by path
	 * @param list<string>                                 $faults
	 */
	private static function links(string $id, array $manifest, array $pageTrees, array &$faults): void
		{
		$byPath = [];

		foreach ($manifest['pages'] as $page)
			{
			$byPath[$page['kind']][$page['path']] = $page;
			}

		foreach ($manifest['pages'] as $page)
			{
			$where = $id . '/module.json: `pages` `' . ($page['path'] === '' ? '(the module\'s own address)' : $page['path']) . '`';
			$link  = $page['link'] ?? null;
			$tree  = $pageTrees['pages/' . $page['sheet']] ?? null;
			$count = $tree === null ? 0 : self::partCount($tree, SheetHostBfm::LINK_PART);

			if ($link === null)
				{
				if ($count > 0)
					{
					$faults[] = $where . ' places {part link}, and says no `link` in module.json: the part draws the page\'s `link`'
						. ' ({"to": ..., "says": ...}).';
					}

				continue;
				}

			$to     = $link['to'];
			$target = $byPath[$page['kind']][$to] ?? null;

			if ($target === null)
				{
				$faults[] = $where . ' links to `' . $to . '`, which is not a ' . $page['kind'] . ' page of this module. A link goes to'
					. ' another page of the same kind.';
				}
			elseif (str_contains($to, '#') && ($target['row'] ?? null) !== ($page['row'] ?? null))
				{
				$faults[] = $where . ' links to `' . $to . '`, whose `row` is ' . (($target['row'] ?? null) === null ? 'not given'
					: '`' . $target['row'] . '`') . '. A link with a number takes this page\'s own, so it goes to a page of the same'
					. ' row (`' . $page['row'] . '`).';
				}

			if ($tree !== null && $count === 0)
				{
				$faults[] = $where . ' says `link`, and places no {part link}. Place it where the link should show.';
				}
			elseif ($count > 1)
				{
				$faults[] = $where . ' places {part link} ' . $count . ' times; once is the most.';
				}
			}
		}

	/**
	 * Step 9j (M2 Part 5 step 5b): module.json's `quiz_check` against
	 * install.cbs, and the pages placing {part quiz_check}.
	 *
	 *   tables   the three are in install.cbs and none is `owned` (the check
	 *            reads every question and choice of a quiz; an owned table
	 *            would show the teacher only their own)
	 *   columns  each `of` an `id` column, each `text` a `text` or `note`
	 *            column, `order` a `count` or `number` column, `right` a
	 *            `flag` column (its shape and `names` are ModuleManifest's)
	 *   pages    the part only on project pages whose `row` is the quiz
	 *            table, at most once a page; and only when module.json says
	 *            `quiz_check`
	 *
	 * @param array<string,mixed>                          $manifest
	 * @param array<string,array<string,mixed>>            $tables   SheetInstaller::plan()'s tables
	 * @param array<string,array<int,array<string,mixed>>> $pageTrees pages/*.cbs that read, by path
	 * @param list<string>                                 $faults
	 */
	private static function quizChecks(string $id, array $manifest, array $tables, array $pageTrees, array &$faults): void
		{
		$spec = $manifest['quiz_check'] ?? null;
		$part = SheetHostBfm::QUIZ_CHECK_PART;

		foreach ($manifest['pages'] as $page)
			{
			$tree  = $pageTrees['pages/' . $page['sheet']] ?? null;
			$count = $tree === null ? 0 : self::partCount($tree, $part);

			if ($count === 0)
				{
				continue;
				}

			$where = $id . '/module.json: `pages` `' . ($page['path'] === '' ? '(the module\'s own address)' : $page['path']) . '`';

			if (!is_array($spec))
				{
				$faults[] = $where . ' places {part quiz_check}, and module.json says no `quiz_check`: the part needs to know which'
					. ' tables hold the quiz, its questions and their choices.';
				}
			elseif ($page['kind'] !== 'project' || ($page['row'] ?? null) !== $spec['quiz'])
				{
				$faults[] = $where . ' places {part quiz_check}; it goes only on a project page whose `row` is `' . $spec['quiz']
					. '` (`quiz_check` `quiz`), the quiz it checks.';
				}

			if ($count > 1)
				{
				$faults[] = $where . ' places {part quiz_check} ' . $count . ' times; once is the most.';
				}
			}

		if (!is_array($spec))
			{
			return;
			}

		$at   = $id . '/module.json: `quiz_check`';
		$want = [
			['questions', 'of', $spec['questions']['table'], $spec['questions']['of'], ['id']],
			['questions', 'text', $spec['questions']['table'], $spec['questions']['text'], ['text', 'note']],
			['questions', 'order', $spec['questions']['table'], $spec['questions']['order'], ['count', 'number']],
			['choices', 'of', $spec['choices']['table'], $spec['choices']['of'], ['id']],
			['choices', 'text', $spec['choices']['table'], $spec['choices']['text'], ['text', 'note']],
			['choices', 'right', $spec['choices']['table'], $spec['choices']['right'], ['flag']],
			];

		foreach ([$spec['quiz'], $spec['questions']['table'], $spec['choices']['table']] as $table)
			{
			if (!isset($tables[$table]))
				{
				$faults[] = $at . ' names `' . $table . '`, and install.cbs has no table `' . $table . '`.';
				}
			elseif (!empty($tables[$table]['owned']))
				{
				$faults[] = $at . ' names `' . $table . '`, whose rows belong to one person each (`owned`). The check reads every'
					. ' question and choice of a quiz, so its tables are ones a teacher sees whole.';
				}
			}

		foreach ($want as [$key, $field, $table, $column, $types])
			{
			if ($column === null || !isset($tables[$table]))
				{
				continue;
				}

			$type = $tables[$table]['columns'][$column]['type'] ?? null;

			if ($type === null)
				{
				$faults[] = $at . ' `' . $key . '` `' . $field . '` is `' . $column . '`, and `' . $table . '` has no column `' . $column
					. '` in install.cbs.';
				}
			elseif (!in_array($type, $types, true))
				{
				$faults[] = $at . ' `' . $key . '` `' . $field . '` is `' . $column . '`, a `' . $type . '` column; it must be '
					. implode(' or ', array_map(static fn (string $t): string => '`' . $t . '`', $types)) . '.';
				}
			}
		}

	/**
	 * Step 9k (M2 Part 6 step 6a, M2-Q11 A): module.json's `import` against
	 * actions.cbs, and the pages placing {part import}. Core's import page
	 * saves each question as if posted from the quiz's own page and each choice
	 * as if posted beside its new question, so:
	 *
	 *   questions  an `add` on `quiz_check` `questions` `table`, its `fields`
	 *              exactly that part's `text` and `order` (when given), its
	 *              `of` filled by `with <of> = $at.id`, no `beside`
	 *   choices    an `add` on `quiz_check` `choices` `table`, its `fields`
	 *              exactly `text` and `right`, `beside <of>`
	 *   both       no site word but `opens` on the question's (an import has no
	 *              browser to send, and nothing to time, count or mark)
	 *   pages      the part only on project pages whose `row` is the quiz table,
	 *              at most once a page; and only when module.json says `import`
	 *
	 * @param array<string,mixed>                          $manifest
	 * @param array<string,array<string,mixed>>            $plan     SheetActions::plan()
	 * @param array<string,array<int,array<string,mixed>>> $pageTrees pages/*.cbs that read, by path
	 * @param list<string>                                 $faults
	 */
	private static function imports(string $id, array $manifest, array $plan, array $pageTrees, array &$faults): void
		{
		$spec = $manifest['import'] ?? null;
		$qc   = $manifest['quiz_check'] ?? null;
		$part = SheetHostBfm::IMPORT_PART;

		foreach ($manifest['pages'] as $page)
			{
			$tree  = $pageTrees['pages/' . $page['sheet']] ?? null;
			$count = $tree === null ? 0 : self::partCount($tree, $part);

			if ($count === 0)
				{
				continue;
				}

			$where = $id . '/module.json: `pages` `' . ($page['path'] === '' ? '(the module\'s own address)' : $page['path']) . '`';

			if (!is_array($spec) || !is_array($qc))
				{
				$faults[] = $where . ' places {part import}, and module.json says no `import`: the part needs to know which add actions'
					. ' bring a file\'s questions in.';
				}
			elseif ($page['kind'] !== 'project' || ($page['row'] ?? null) !== $qc['quiz'])
				{
				$faults[] = $where . ' places {part import}; it goes only on a project page whose `row` is `' . $qc['quiz']
					. '` (`quiz_check` `quiz`), the quiz the questions go into.';
				}

			if ($count > 1)
				{
				$faults[] = $where . ' places {part import} ' . $count . ' times; once is the most.';
				}
			}

		if (!is_array($spec) || !is_array($qc))
			{
			return;
			}

		$at  = $id . '/module.json: `import`';
		$set = static function (array $columns): string
			{
			sort($columns, SORT_STRING);

			return $columns === [] ? 'none' : implode(', ', $columns);
			};

		foreach (['questions' => ['text', 'order'], 'choices' => ['text', 'right']] as $key => $keys)
			{
			$name   = (string) $spec[$key];
			$want   = $qc[$key];
			$action = $plan[$name] ?? null;
			$here   = $at . ' `' . $key . '` is `' . $name . '`';

			if (!is_array($action))
				{
				$faults[] = $here . ', and actions.cbs has no action `' . $name . '`.';
				continue;
				}

			if ($action['kind'] !== 'add' || $action['table'] !== $want['table'])
				{
				$faults[] = $here . ' (kind `' . $action['kind'] . '`, on `' . $action['table'] . '`); it must be an `add` on `' . $want['table']
					. '` (`quiz_check` `' . $key . '` `table`).';
				continue;
				}

			$columns = array_values(array_filter(array_map(static fn (string $k): ?string => $want[$k] ?? null, $keys)));
			$fields  = array_map('strval', array_keys((array) $action['fields']));

			if ($set($fields) !== $set($columns))
				{
				$faults[] = $here . ', whose form takes ' . $set($fields) . '. The import fills exactly ' . $set($columns) . ' (`quiz_check` `'
					. $key . '`), so the action takes those and no other.';
				}

			if ($key === 'questions')
				{
				$with = (array) ($action['with'] ?? []);

				if (($with[$want['of']] ?? null) !== '$at.id' || isset($action['beside']))
					{
					$faults[] = $here . ', which must fill `' . $want['of'] . '` from the page it is posted on: `with ' . $want['of']
						. ' = $at.id`. Each question goes into the quiz the import page is about.';
					}
				}
			elseif ((($action['beside'] ?? [])['column'] ?? null) !== $want['of'])
				{
				$faults[] = $here . ', which must say `beside ' . $want['of'] . '`: each choice is saved beside its new question, as a'
					. ' teacher adds it on the question\'s page.';
				}

			foreach (array_keys((array) ($action['words'] ?? [])) as $word)
				{
				if ($key === 'questions' && $word === Verbs\Opens::NAME)
					{
					continue;
					}

				$faults[] = $here . ', which says `' . $word . '`. An import saves many rows at once with no page in between, so its actions'
					. ' carry no site word (`opens` on the question\'s is passed over).';
				}
			}
		}

	/**
	 * Step 9l (M2 Part 7 step 7a, P7-Q3 A): module.json's `add_members`
	 * against actions.cbs and install.cbs, and the pages placing {part
	 * add_members}. One press saves a row for each member listed, as if a
	 * teacher had chosen that member in the action's `for` form, so:
	 *
	 *   action  an `add` saying `for <person column>` (9f holds `for` itself:
	 *           owned, see_all, required, no reaction), its `fields` exactly
	 *           that column; the table has a `project` column, which the action
	 *           fills `with <column> = $project.id` and nothing else from the
	 *           page; `once` names exactly that column and the person column
	 *           ("no row yet" is `once`'s own rule: in the bin or not,
	 *           whoever's); no `beside`, and no site word but `for` and `once`
	 *   pages   the part only on project pages, at most once a page; and only
	 *           when module.json says `add_members`
	 *
	 * @param array<string,mixed>                          $manifest
	 * @param array<string,array<string,mixed>>            $tables    install.cbs as SheetInstaller plans it
	 * @param array<string,array<string,mixed>>            $plan      SheetActions::plan()
	 * @param array<string,array<int,array<string,mixed>>> $pageTrees pages/*.cbs that read, by path
	 * @param list<string>                                 $faults
	 */
	private static function addMembers(string $id, array $manifest, array $tables, array $plan, array $pageTrees, array &$faults): void
		{
		$specs = $manifest['add_members'] ?? null;
		$part  = SheetHostBfm::ADD_MEMBERS_PART;

		foreach ($manifest['pages'] as $page)
			{
			$tree  = $pageTrees['pages/' . $page['sheet']] ?? null;
			$count = $tree === null ? 0 : self::partCount($tree, $part);

			if ($count === 0)
				{
				continue;
				}

			$where = $id . '/module.json: `pages` `' . ($page['path'] === '' ? '(the module\'s own address)' : $page['path']) . '`';

			if (!is_array($specs) || $specs === [])
				{
				$faults[] = $where . ' places {part add_members}, and module.json says no `add_members`: the part needs to know which'
					. ' action adds the rows and which permission the members it lists hold.';
				}
			elseif ($page['kind'] !== 'project')
				{
				$faults[] = $where . ' places {part add_members}; it goes only on a project page, whose members it lists.';
				}

			if ($count > 1)
				{
				$faults[] = $where . ' places {part add_members} ' . $count . ' times; once is the most.';
				}
			}

		if (!is_array($specs))
			{
			return;
			}

		foreach ($specs as $spec)
			{
			self::addMembersEntry($id, (array) $spec, $tables, $plan, $faults);
			}
		}

	/**
	 * One `add_members` entry against actions.cbs and install.cbs (step 9l;
	 * since M2 Part 8 step 8b2, P8-Q9 A, each entry of a list).
	 *
	 * @param array<string,mixed>                $spec
	 * @param array<string,array<string,mixed>>  $tables
	 * @param array<string,array<string,mixed>>  $plan
	 * @param list<string>                       $faults
	 */
	private static function addMembersEntry(string $id, array $spec, array $tables, array $plan, array &$faults): void
		{
		$name   = (string) $spec['action'];
		$action = $plan[$name] ?? null;
		$here   = $id . '/module.json: `add_members` `action` is `' . $name . '`';

		if (!is_array($action))
			{
			$faults[] = $here . ', and actions.cbs has no action `' . $name . '`.';
			return;
			}

		if ($action['kind'] !== 'add')
			{
			$faults[] = $here . ' (kind `' . $action['kind'] . '`); it must be an `add`: each press adds rows.';
			return;
			}

		$table  = (string) $action['table'];
		$said   = (array) ($action['words'] ?? []);
		$for    = (array) ((($said[Verbs\ForPerson::NAME] ?? [])['args'] ?? [])[0] ?? []);
		$person = count($for) === 1 && is_string($for[0]) ? $for[0] : null;

		// M2 Part 7 step 7b: `for <person> from <beside>` takes its person from a row beside, and a press sits beside none.
		if (count($for) === 3)
			{
			$faults[] = $here . ', which says `for ... from`. The press is on no row of its own, so each member is named by `for <column>`'
				. ' alone.';
			return;
			}

		if ($person === null)
			{
			$faults[] = $here . ', which says no `for <person column>`. Each row is for the member listed, so the action names its person'
				. ' field: `for <column>`.';
			return;
			}

		$fields = array_map('strval', array_keys((array) $action['fields']));

		if ($fields !== [$person])
			{
			sort($fields, SORT_STRING);
			$faults[] = $here . ', whose form takes ' . ($fields === [] ? 'nothing' : implode(', ', $fields)) . '. The press fills exactly `'
				. $person . '`, the member, so the action takes that field and no other.';
			}

		$projectColumn = null;

		foreach ((array) ($tables[$table]['columns'] ?? []) as $column => $info)
			{
			if (($info['type'] ?? null) === 'project')
				{
				$projectColumn = (string) $column;
				break;
				}
			}

		$with = (array) ($action['with'] ?? []);

		if ($projectColumn === null)
			{
			$faults[] = $here . ', on `' . $table . '`, which has no `project` column. The part lists the members of one project, and says'
				. ' who has a row there by that column.';
			}
		elseif (($with[$projectColumn] ?? null) !== '$project.id' || count($with) !== 1)
			{
			$faults[] = $here . ', which must fill `' . $projectColumn . '` from the page it is pressed on, `with ' . $projectColumn
				. ' = $project.id`, and nothing else from the page.';
			}

		if (isset($action['beside']))
			{
			$faults[] = $here . ', which says `beside`. The press is on no row of its own.';
			}

		try
			{
			$once = Verbs\Once::columns($action);
			}
		catch (\LogicException)
			{
			$once = []; // its own fault is 9f's
			}

		if ($projectColumn !== null && $once !== [])
			{
			$got = $once ?? [];
			sort($got, SORT_STRING);
			$want = [$projectColumn, $person];
			sort($want, SORT_STRING);

			if ($got !== $want)
				{
				$faults[] = $here . ', which must say `once ' . $projectColumn . ', ' . $person . '`' . ($once === null ? '' : ' (it says `once '
					. implode(', ', $once) . '`)') . '. A member has a row once in a project, in the bin or not, and the part lists only'
					. ' those without one.';
				}
			}

		foreach (array_keys($said) as $word)
			{
			if ($word !== Verbs\ForPerson::NAME && $word !== Verbs\Once::NAME)
				{
				$faults[] = $here . ', which says `' . $word . '`. One press saves many rows with no page in between, so the action says no'
					. ' site word but `for` and `once`.';
				}
			}
		}

	/**
	 * How many times a page's tree places `{part $name}` (M2 Part 3 step 3g).
	 *
	 * @param array<mixed> $tree
	 */
	private static function partCount(array $tree, string $name): int
		{
		if (($tree['kind'] ?? null) === 'part' && ($tree['name'] ?? null) === $name)
			{
			return 1;
			}

		$n = 0;

		foreach ($tree as $value)
			{
			if (is_array($value))
				{
				$n += self::partCount($value, $name);
				}
			}

		return $n;
		}

	/**
	 * The thing parts a page's tree places, each with how many times.
	 *
	 * @param array<mixed> $tree
	 * @return array<string,int>
	 */
	private static function thingParts(array $tree): array
		{
		if (($tree['kind'] ?? null) === 'part' && in_array($tree['name'] ?? null, SheetHostBfm::THING_PARTS, true))
			{
			return [(string) $tree['name'] => 1];
			}

		$out = [];

		foreach ($tree as $value)
			{
			if (is_array($value))
				{
				foreach (self::thingParts($value) as $part => $n)
					{
					$out[$part] = ($out[$part] ?? 0) + $n;
					}
				}
			}

		return $out;
		}

	/**
	 * actions.cbs's blocks through SheetActions::plan(), after the site's own
	 * refusals of what may not be in it; null with the faults said. The
	 * reactions and clean-ups (Part 11 step 21c) come back in $reactions and
	 * $cleanups, from SheetActions::reactions() and cleanups() ([] when the
	 * plan is null).
	 *
	 * @param array<string,mixed>            $manifest
	 * @param array<int,array<string,mixed>> $install
	 * @param array<int,array<string,mixed>> $blocks
	 * @param list<string>                   $faults
	 * @param array<string,array<string,mixed>> $reactions set: event => its reaction
	 * @param array<string,array<string,mixed>> $cleanups  set: table => its clean-up
	 * @return array<string,array<string,mixed>>|null
	 */
	private static function plan(string $id, array $manifest, array $install, array $blocks, array &$faults,
		array &$reactions = [], array &$cleanups = []): ?array
		{
		$where     = $id . '/actions.cbs';
		$before    = count($faults);
		$reactions = [];
		$cleanups  = [];
		$own       = (array) ($manifest['log'] ?? []);

		foreach ($blocks as $block)
			{
			$kind = (string) ($block['kind'] ?? '');
			$line = ' (line ' . (int) ($block['line'] ?? 0) . ')';

			// An {on} whose name is no event this module may react to reads as an
			// addition to a named point, which is plugin.cbs's (Part 11 step 21c).
			if ($kind === 'on')
				{
				$faults[] = $where . $line . ': {on ' . (string) ($block['slot'] ?? '') . '} adds to a named point, which belongs'
					. ' in plugin.cbs. In actions.cbs an {on} is a reaction, and it names an event: one of core\'s ('
					. implode(', ', array_keys(SheetHostBfm::EVENTS)) . ') or one of this module\'s `log` lines'
					. ($own === [] ? ' (it has none).' : ' (' . implode(', ', array_keys($own)) . ').');
				continue;
				}

			if (!in_array($kind, ['action', 'field', 'reaction', 'cleanup'], true))
				{
				$faults[] = $where . $line . ': actions.cbs holds {action}, {field}, {on <event>} and {cleanup} blocks only, and'
					. ' this is {' . $kind . '}.';
				continue;
				}

			// P11-Q1 A: core's events and the module's own lines, never another module's.
			if ($kind === 'reaction')
				{
				$event = (string) ($block['event'] ?? '');

				if (!isset(SheetHostBfm::EVENTS[$event]) && !isset($own[$event]))
					{
					$faults[] = $where . $line . ': {on ' . $event . '} reacts to a log line of another module. A module reacts only'
						. ' to core\'s events and to its own `log` lines, so that no module watches another\'s work.';
					}

				continue;
				}

			// P10-Q3 A: no change a module makes goes unrecorded. The engine
			// leaves `log` optional; this site does not.
			if ($kind === 'action' && !isset($block['attrs']['log']))
				{
				$faults[] = $where . $line . ': the action `' . $block['name'] . '` names no log line. Every change a module makes'
					. ' is recorded in the site\'s log: give it `log <name>`, naming one of the lines in module.json\'s `log`'
					. ($manifest['log'] === [] ? ' (it has none yet).' : ' (' . implode(', ', array_keys($manifest['log'])) . ').');
				}
			}

		if (count($faults) > $before)
			{
			return null;
			}

		try
			{
			$names = self::actionNames($manifest);
			$plan  = SheetActions::plan($install, $blocks, $where, $names);

			// plan() has already refused a bad reaction or clean-up; these only
			// return them (engine 1.3.0).
			$reactions = SheetActions::reactions($install, $blocks, $where, $names);
			$cleanups  = SheetActions::cleanups($install, $blocks, $where);

			return $plan;
			}
		catch (\Throwable $e)
			{
			$faults[] = self::said($e, $where);
			$reactions = [];
			$cleanups  = [];

			return null;
			}
		}

	/**
	 * The names SheetActions::plan() is handed for a module (P8-Q3 A): as
	 * `allow`, this module's permissions and every one of core's; as `log`,
	 * this module's own `log` lines in module.json (P10-Q3 A: an action
	 * names one of its own module's lines, never core's or another
	 * module's); as `with` (engine 1.3.0, P9-Q4 A), the page values
	 * SheetHostBfm::WITH. One list for the upload check and for
	 * ModuleRegistry::actions(), which plans again at draw, so the two can
	 * never disagree.
	 *
	 * @param array<string,mixed> $manifest
	 * @return array{allow:list<string>,log:list<string>,with:list<string>}
	 */
	public static function actionNames(array $manifest): array
		{
		$core  = PermissionRegistry::core();
		$allow = array_merge(array_map('strval', array_keys((array) ($manifest['permissions'] ?? []))), $core->names('site'),
			$core->names('project'));

		return ['allow' => array_values(array_unique($allow)),
			'log' => array_values(array_map('strval', array_keys((array) ($manifest['log'] ?? [])))),
			'with' => SheetHostBfm::WITH];
		}

	/**
	 * The actions a page's forms name, each once, in the order placed.
	 *
	 * @param array<mixed> $tree
	 * @return list<string>
	 */
	private static function placed(array $tree): array
		{
		if (($tree['kind'] ?? null) === 'part' && isset($tree['action']))
			{
			return [(string) $tree['action']];
			}

		$out = [];

		foreach ($tree as $value)
			{
			if (is_array($value))
				{
				array_push($out, ...self::placed($value));
				}
			}

		return array_values(array_unique($out));
		}

	/**
	 * Kinds as a person reads them, by their plural ("Courses and Clubs"),
	 * for the review and the refusals (Part 13 step 23c).
	 *
	 * @param array<string,mixed> $manifest
	 * @param list<string>        $kinds
	 */
	private static function kindWords(array $manifest, array $kinds): string
		{
		$words = array_map(static fn (string $k): string => (string) ($manifest['kinds'][$k]['plural'] ?? $k), $kinds);

		return count($words) < 2 ? implode('', $words) : implode(', ', array_slice($words, 0, -1)) . ' and ' . end($words);
		}

	/**
	 * Whether page $to opens on every project page $from opens on (Part 13
	 * step 23c): $to names no kinds, or $from names some, all among $to's.
	 *
	 * @param array<string,mixed> $to
	 * @param array<string,mixed> $from
	 */
	private static function opensWherever(array $to, array $from): bool
		{
		$need = (array) ($to['kinds'] ?? []);
		$has  = (array) ($from['kinds'] ?? []);

		return $need === [] || ($has !== [] && array_diff($has, $need) === []);
		}

	/**
	 * Step 1c (U1 Part 1e; U1-Q12 A): a module's user guide, held to the help
	 * check core's is held to. Each topic module.json's `help` names is a file
	 * help/<topic>.md that reads (a title line, UTF-8, at most 64 KB), writes
	 * the seven words as placeholders, and links only where a link can lead:
	 * help:<topic> a topic of core's, help:<this module>/<topic> one of its
	 * own, help:<module>/<topic> one of a module it needs (not opened here),
	 * site:/<address> a path of the site. Every file in help/ is named in
	 * `help`, and `help` exists when help/ does.
	 *
	 * @param array<string,mixed> $manifest
	 * @param array<string,int>   $files
	 * @return list<string>
	 */
	public static function helpFaults(string $id, string $dir, array $manifest, array $files): array
		{
		$faults = [];
		$index  = $manifest['help'] ?? null;
		$named  = [];

		foreach ((array) ($index['groups'] ?? []) as $g)
			{
			foreach ($g['topics'] as $t)
				{
				$named[$t] = true;
				}
			}

		foreach (array_keys($files) as $path)
			{
			if (str_starts_with($path, 'help/') && !isset($named[substr($path, 5, -3)]))
				{
				$faults[] = $id . '/' . $path . ' is in no group of module.json\'s `help`' . ($index === null ? ' (it has none)' : '') . '.';
				}
			}

		if ($named === [])
			{
			return $faults;
			}

		$coreText = @file_get_contents(\dirname(__DIR__, 2) . '/help/topics.json');
		$core     = is_string($coreText) ? \Bfm\Core\Help\HelpLibrary::readIndex(json_decode($coreText), null)['index'] : null;
		$coreTopics = [];

		foreach ((array) ($core['groups'] ?? []) as $g)
			{
			foreach ($g['topics'] as $t)
				{
				$coreTopics[$t] = true;
				}
			}

		foreach (array_keys($named) as $t)
			{
			$where = $id . '/help/' . $t . '.md';

			if (!isset($files['help/' . $t . '.md']))
				{
				$faults[] = $where . ' is named in module.json\'s `help` and is not there.';
				continue;
				}

			$raw  = (string) @file_get_contents($dir . '/help/' . $t . '.md');
			$read = \Bfm\Core\Help\HelpLibrary::readTopic($raw, $where);
			$raw  = \Bfm\Core\Help\HelpLibrary::lines($raw);

			if ($read['title'] === null)
				{
				array_push($faults, ...$read['faults']);
				continue;
				}

			// The tour is core's (T1: no module steps in 1.1.0): a module's
			// help holds no tour lines and no {eg:...}.
			if (preg_match('~^@tour\b|\{eg:~m', $raw) === 1)
				{
				$faults[] = $where . ' has tour lines ("@tour ...") or {eg:...}: only the site\'s own tour has them.';
				}

			foreach (\Bfm\Core\Help\HelpLibrary::wordFaults($raw) as $f)
				{
				$faults[] = $where . ' ' . $f;
				}

			foreach (\Bfm\Core\Help\HelpLibrary::links($raw) as [$form, $to, $line])
				{
				$at = $where . ' line ' . $line . ': [...](' . $form . ':' . $to . ')';

				if ($form === 'site')
					{
					if (\Bfm\Core\Help\HelpLibrary::sitePath($to) === null)
						{
						$faults[] = $at . ' is not a path of the site (/account, /projects).';
						}

					continue;
					}

				$parts = explode('/', $to, 2);

				if (count($parts) === 1)
					{
					if (!isset($coreTopics[$parts[0]]))
						{
						$faults[] = $at . ' names no topic of the site\'s own help.';
						}
					}
				elseif ($parts[0] === $id)
					{
					if (!isset($named[$parts[1]]))
						{
						$faults[] = $at . ' names no topic of this module\'s `help`.';
						}
					}
				elseif (!isset($manifest['needs'][$parts[0]]))
					{
					$faults[] = $at . ' names the help of `' . $parts[0] . '`, a module this one does not need.';
					}
				}
			}

		return $faults;
		}

	/** An engine fault's message, starting with where it is. */
	private static function said(\Throwable $e, string $where): string
		{
		return str_starts_with($e->getMessage(), $where) ? $e->getMessage() : $where . ': ' . $e->getMessage();
		}

	/** Whether any fault is install.cbs's, so no table step is worked out. */
	private static function hasInstallFault(array $faults, string $id): bool
		{
		foreach ($faults as $f)
			{
			if (str_starts_with($f, $id . '/install.cbs'))
				{
				return true;
				}
			}

		return false;
		}

	/**
	 * Every {data} in a sheet reads a table install.cbs declares, by its
	 * columns (the engine's check); or, `from <module>.<table>`, a table of a
	 * module $reader may read (9g), each such set added to $reads.
	 *
	 * @param array<int,array<string,mixed>> $install
	 * @param array<int,array<string,mixed>> $blocks
	 * @param list<string>                   $faults
	 * @param list<array{owner:string,table:string,where:string,line:int,set:string}> $reads
	 */
	private static function verify(array $install, array $blocks, string $where, array &$faults, string $reader = '',
		array &$reads = []): void
		{
		// Part 15 step 25e: an install.cbs that does not plan is said once, at
		// install.cbs (step 4). SheetInstaller::verify() plans it again and would
		// say the same fault under this sheet's name, at install.cbs's line.
		try
			{
			SheetInstaller::plan($install, $where);
			}
		catch (\Throwable)
			{
			return;
			}

		try
			{
			// A host that is not the checking host answers reads for itself, so
			// no reader is named to it: every qualified name refused (9g).
			$bound = SheetInstaller::verify($install, $blocks, $where, false, self::$ours && $reader !== '' ? $reader : null);
			}
		catch (\Throwable $e)
			{
			$faults[] = str_starts_with($e->getMessage(), $where) ? $e->getMessage() : $where . ': ' . $e->getMessage();

			return;
			}

		foreach ($bound as $set)
			{
			$other = SheetInstaller::qualified((string) ($set['from'] ?? ''));

			if ($other !== null)
				{
				$reads[] = ['owner' => $other[0], 'table' => $other[1], 'where' => $where, 'line' => (int) ($set['line'] ?? 0),
					'set' => (string) ($set['name'] ?? '')];
				}
			}
		}

	/**
	 * The review's lines for the tables of other modules the module reads
	 * (9g): one a table, its module and where it is read.
	 *
	 * @param list<array{owner:string,table:string,where:string,line:int,set:string}> $reads
	 * @return list<string>
	 */
	private static function readsReview(array $reads): array
		{
		$by = [];

		foreach ($reads as $r)
			{
			$at = (string) preg_replace('~\A[^/]+/~', '', $r['where']) . ' line ' . $r['line'];
			$by[$r['owner'] . '.' . $r['table']][$at] = true;
			}

		ksort($by, SORT_STRING);
		$out = [];

		foreach ($by as $name => $places)
			{
			[$owner, $table] = explode('.', $name, 2);
			$out[] = 'the table `' . $table . '` of `' . $owner . '` (' . implode(', ', array_keys($places)) . ')';
			}

		return $out;
		}

	/**
	 * The checking host's $needs (9g): for the module being checked, the
	 * modules it may read; for one of those, [] (it is there to be read);
	 * for anything else, null (not drawn here).
	 *
	 * @return list<string>|null
	 */
	private static function needsOf(string $module): ?array
		{
		if ($module !== '' && $module === self::$reads['reader'])
			{
			return self::$reads['may'];
			}

		return in_array($module, self::$reads['may'], true) ? [] : null;
		}

	/**
	 * The checking host's $tableInfo (9g): a table of a module the module
	 * being checked may read, as columnsOf() reads it, or null. Nothing for
	 * any other module, so scope() could never be answered for one either.
	 *
	 * @return array{shipped:bool,columns:array<string,string>,owned:bool}|null
	 */
	private static function ownerTable(string $module, string $suffix): ?array
		{
		if (!in_array($module, self::$reads['may'], true))
			{
			return null;
			}

		$facts = self::$reads['given'][$module] ?? self::factsOf($module);

		return $facts[$suffix] ?? null;
		}

	/**
	 * Module $module's table facts as the check reads them: from the folder a
	 * bundle carries when it carries one, else from install.cbs as installed
	 * on the site (ModuleRegistry::tablesOf: planTables' saved facts). [] when
	 * it has no install.cbs, or one that does not read (its own check says
	 * why; a `{data}` reading it is refused at the line).
	 *
	 * @return array<string,array{shipped:bool,columns:array<string,string>,owned:bool}>
	 */
	private static function factsOf(string $module): array
		{
		$registry = self::$reads['registry'];
		$carried  = self::$reads['dirs'][$module] ?? null;
		$dir      = $carried ?? $registry?->dir($module);

		if ($dir === null || preg_match(ModuleManifest::MODULE_ID, $module) !== 1)
			{
			return [];
			}

		return self::$reads['facts'][$dir] ??= self::factsAt($dir, $module, $carried === null ? $registry : null);
		}

	/**
	 * The table facts of the install.cbs in $dir: through $registry for the
	 * site's own folder (its saved facts), planned here for any other folder.
	 * [] when there is none or it does not read.
	 *
	 * @return array<string,array{shipped:bool,columns:array<string,string>,owned:bool}>
	 */
	private static function factsAt(string $dir, string $id, ?ModuleRegistry $registry): array
		{
		try
			{
			if ($registry !== null)
				{
				return is_dir($dir) ? $registry->tablesOf($id, $dir) : [];
				}

			$file = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'install.cbs';

			if (!is_file($file) || is_link($file))
				{
				return [];
				}

			$where = $id . '/install.cbs';

			return ModuleRegistry::tableFacts(SheetInstaller::plan(SheetParser::parse((string) file_get_contents($file), $where), $where));
			}
		catch (\Throwable)
			{
			return [];
			}
		}

	/**
	 * 9g, the other way: an upload of module $id (version $version, its new
	 * install.cbs $install) refused when a module on in any account that needs
	 * it reads a column the new copy no longer has, or has with another type.
	 * Each fault names the reading module's file and line.
	 *
	 * The old facts are the site's (ModuleRegistry::tablesOf) when the site
	 * holds a copy in a folder other than $dir; otherwise (an accept of the
	 * site's own folder, changed in place) only what the new copy lacks can
	 * be told, not a changed type.
	 *
	 * @param array<int,array<string,mixed>>                             $install the new copy's install.cbs
	 * @param array<string,array{version:string,state:string}>           $site
	 * @param array<string,string>                                       $readers module id => folder, on in any account
	 * @return list<string>
	 */
	private static function readersFaults(ModuleRegistry $registry, string $dir, string $id, string $version, array $install,
		array $site, array $readers): array
		{
		try
			{
			$new = ModuleRegistry::tableFacts(SheetInstaller::plan($install, $id . '/install.cbs'));
			}
		catch (\Throwable)
			{
			return [];
			}

		$siteDir = $registry->dir($id);
		$old     = null;

		if (isset($site[$id]) && $site[$id]['state'] !== 'removed' && is_dir($siteDir)
			&& realpath($siteDir) !== realpath($dir))
			{
			try
				{
				$old = $registry->tablesOf($id, $siteDir);
				}
			catch (\Throwable)
				{
				$old = null;
				}
			}

		$saved  = self::$reads;
		$faults = [];

		try
			{
			ksort($readers, SORT_STRING);

			foreach ($readers as $rid => $rdir)
				{
				$rid = (string) $rid;

				if ($rid === $id || !is_dir($rdir))
					{
					continue;
					}

				$read = $registry->readAt($rdir, $rid);

				if ($read['manifest'] === null || !isset($read['manifest']['needs'][$id]))
					{
					continue;
					}

				array_push($faults, ...self::readerFaults($rid, $rdir, array_keys($read['walk']['files']), $id, $version, $new, $old));
				}
			}
		finally
			{
			self::$reads = $saved;
			}

		return array_values(array_unique($faults));
		}

	/**
	 * readersFaults() for one reading module $rid in $rdir.
	 *
	 * @param list<string>                                    $files the reader's files
	 * @param array<string,array{columns:array<string,string>}> $new  the new copy's table facts
	 * @param array<string,array{columns:array<string,string>}>|null $old the site's, when known
	 * @return list<string>
	 */
	private static function readerFaults(string $rid, string $rdir, array $files, string $id, string $version, array $new,
		?array $old): array
		{
		$install = [];
		$faults  = [];
		$said    = [];
		$text    = static fn (string $path): string => (string) @file_get_contents($rdir . DIRECTORY_SEPARATOR
			. str_replace('/', DIRECTORY_SEPARATOR, $path));

		if (in_array('install.cbs', $files, true))
			{
			try
				{
				$install = SheetParser::parse($text('install.cbs'), $rid . '/install.cbs');
				}
			catch (\Throwable)
				{
				$install = [];
				}
			}

		$lead = static fn (string $what, string $at): string => '`' . $id . '` ' . $version . ' ' . $what . ', which the module `' . $rid
			. '` (on in at least one account) reads at ' . $at . '. A module may not take away what another module on the site'
			. ' reads: change `' . $rid . '` first, or keep the column.';

		foreach ($files as $path)
			{
			$folder = strstr($path, '/', true);

			if (!str_ends_with($path, '.cbs') || ($path !== 'plugin.cbs' && !isset(self::PAGE_KINDS[(string) $folder])))
				{
				continue;
				}

			$where = $rid . '/' . $path;

			try
				{
				$blocks = SheetParser::parse($text($path), $where);
				}
			catch (\Throwable)
				{
				continue;
				}

			foreach ($blocks as $block)
				{
				if (($block['kind'] ?? '') !== 'data')
					{
					continue;
					}

				$other = SheetInstaller::qualified((string) ($block['attrs']['from'] ?? ''));

				if ($other === null || $other[0] !== $id)
					{
					continue;
					}

				$table = $other[1];
				$line  = (int) ($block['line'] ?? 0);
				$set   = (string) ($block['name'] ?? '');
				$at    = $where . ' line ' . $line . ' ({data ' . $set . '})';

				if (!isset($new[$table]))
					{
					$faults[] = $lead('no longer has the table `' . $table . '`', $at);
					continue;
					}

				$now    = $new[$table]['columns'];
				$before = $old[$table]['columns'] ?? null;

				// What its attributes name: the engine's own check against the new
				// copy, then once more without each column whose type changed.
				$verify = static function (array $columns) use ($install, $block, $where, $rid, $id, $table, $new): ?string
					{
					self::$reads = ['registry' => null, 'reader' => $rid, 'may' => [$id], 'dirs' => [],
						'given' => [$id => [$table => ['columns' => $columns] + $new[$table]] + $new], 'facts' => []];

					try
						{
						SheetInstaller::verify($install, [$block], $where, false, $rid);

						return null;
						}
					catch (\Throwable $e)
						{
						return $e->getMessage();
						}
					};

				if (self::$ours)
					{
					$why = $verify($now);

					if ($why !== null)
						{
						$faults[] = '`' . $id . '` ' . $version . ' would leave the module `' . $rid . '` (on in at least one account)'
							. ' unable to read it: ' . $why;
						continue;
						}

					foreach ($before ?? [] as $column => $type)
						{
						if (isset($now[$column]) && $now[$column] !== $type && $verify(array_diff_key($now, [$column => true])) !== null)
							{
							$said[$rid . '|' . $table . '|' . $column] = true;
							$faults[] = $lead('changes the column `' . $table . '.' . $column . '` from ' . $type . ' to ' . $now[$column], $at);
							}
						}
					}

				// What it reads off a row of the set, anywhere in the sheet.
				if (self::isSummary($block))
					{
					continue;
					}

				foreach (self::fieldReads($blocks, $set, $line) as [$column, $readAt])
					{
					$key = $rid . '|' . $table . '|' . $column;

					if (isset($said[$key]) || SheetRegistry::siteColumnType($column) !== null
						|| ($before !== null && !isset($before[$column])))
						{
						continue;
						}

					$place = $where . ' line ' . $readAt . ' (`' . $set . '`\'s rows)';

					if (!isset($now[$column]))
						{
						$said[$key] = true;
						$faults[]   = $lead('no longer has the column `' . $table . '.' . $column . '` (dropped or renamed)', $place);
						}
					elseif ($before !== null && $before[$column] !== $now[$column])
						{
						$said[$key] = true;
						$faults[]   = $lead('changes the column `' . $table . '.' . $column . '` from ' . $before[$column] . ' to '
							. $now[$column], $place);
						}
					}
				}
			}

		return $faults;
		}

	/** Whether a {data} block asks for a summary (its fields are its words, not columns). */
	private static function isSummary(array $block): bool
		{
		foreach (\CodeBaseEngine\SheetQuery::SUMMARY_WORDS as $word)
			{
			if (isset($block['attrs'][$word]))
				{
				return true;
				}
			}

		return false;
		}

	/**
	 * Every field a sheet reads off a row of the {data} set $set, with the
	 * line it is read at (9g): `{each r in set}...{r.col}...{/each}` (a loop
	 * name of the same name inside shadows it, as in the engine's walker) and
	 * `set[key].col`. The {data} blocks themselves are not walked.
	 *
	 * @param array<int,array<string,mixed>> $blocks
	 * @return list<array{0:string,1:int}>
	 */
	private static function fieldReads(array $blocks, string $set, int $line): array
		{
		$out  = [];
		$walk = static function (mixed $node, array $bound, int $at) use (&$walk, &$out, $set): void
			{
			if (!is_array($node))
				{
				return;
				}

			$at   = is_int($node['line'] ?? null) && $node['line'] > 0 ? $node['line'] : $at;
			$kind = $node['kind'] ?? null;

			if ($kind === 'each' && is_string($node['as'] ?? null) && is_array($node['in'] ?? null))
				{
				$in    = $node['in'];
				$walks = ($in['kind'] ?? '') === 'name' && ($in['steps'] ?? []) === [] && (string) ($in['name'] ?? '') === $set
					&& !array_key_exists($set, $bound);
				$inner = $bound;
				$inner[$node['as']] = $walks;

				foreach ($node as $key => $child)
					{
					if ($key !== 'as')
						{
						$walk($child, $key === 'body' ? $inner : $bound, $at);
						}
					}

				return;
				}

			if ($kind === 'name' && is_string($node['name'] ?? null) && is_array($node['steps'] ?? null))
				{
				$steps = array_values($node['steps']);
				$first = $steps[0] ?? [];

				if (($bound[$node['name']] ?? false) === true && ($first['step'] ?? '') === 'field')
					{
					$out[] = [(string) $first['name'], $at];
					}
				elseif ($node['name'] === $set && !array_key_exists($set, $bound) && ($first['step'] ?? '') === 'index'
					&& (($steps[1]['step'] ?? '') === 'field'))
					{
					$out[] = [(string) $steps[1]['name'], $at];
					}
				}

			foreach ($node as $child)
				{
				if (is_array($child))
					{
					$walk($child, $bound, $at);
					}
				}
			};

		foreach ($blocks as $block)
			{
			if (($block['kind'] ?? '') !== 'data')
				{
				$walk($block, [], (int) ($block['line'] ?? $line));
				}
			}

		return $out;
		}

	/**
	 * What the review page lists (P5-Q2 A).
	 *
	 * @param array<string,mixed> $manifest
	 * @param list<array<string,mixed>> $steps
	 * @param list<string> $pending
	 * @param list<string> $points
	 * @param array{pages:list<string>,mail:list<string>} $pages
	 * @param array<string,int> $files
	 * @return array<string,mixed>
	 */
	private static function review(string $id, array $manifest, array $steps, array $pending, array $points, array $pages,
		array $files, int $bytes): array
		{
		$tables  = [];
		$waiting = array_flip($pending);

		// Part 10b step 20a: the site's link tables, each listed as a table.
		$links = [
			'comments' => ['comment_id', 'kind', 'row_id'],
			'seen'     => ['user_id', 'row_id', 'seen_at'],
			'tags'     => ['tag_id', 'row_id', 'project_id', 'added_by_id', 'written_by_id', 'added_at'],
			'files'    => ['file_id', 'kind', 'row_id'],
			'follows'  => ['row_id', 'user_id', 'state', 'reason', 'changed_at'],
			];

		foreach ($steps as $step)
			{
			$site = $step['site'] ?? null;

			if ($site !== null && isset(ModuleTables::LINKS[$site]))
				{
				$name          = 'm_' . $id . '_' . $step['table'] . ModuleTables::LINKS[$site];
				$tables[$name] = ['name' => $name, 'columns' => $links[$site], 'new' => isset($waiting[$step['name']]), 'adds' => []];
				continue;
				}

			$name = 'm_' . $id . '_' . $step['table'];

			$tables[$name] ??= ['name' => $name, 'columns' => [], 'new' => false, 'adds' => []];

			foreach ($step['columns'] as $c)
				{
				$tables[$name]['columns'][] = $c['name'] . ' (' . $c['type'] . ($c['type'] === 'text' ? ' ' . $c['size'] : '') . ')';
				}

			if (isset($waiting[$step['name']]))
				{
				if ($step['version'] === 1)
					{
					$tables[$name]['new'] = true;
					}
				elseif (($step['site'] ?? null) === 'bin')
					{
					// Part 10 step 19a: a table made before the site's bin columns.
					array_push($tables[$name]['adds'], ...ModuleTables::BIN_COLUMNS);
					}
				elseif (($step['site'] ?? null) === 'added')
					{
					array_push($tables[$name]['adds'], ...ModuleTables::ADDED_COLUMNS);
					}
				elseif (($step['site'] ?? null) === 'closing')
					{
					if (!$tables[$name]['new'])
						{
						array_push($tables[$name]['adds'], ...ModuleTables::CLOSING_COLUMNS);
						}
					}
				elseif (($step['site'] ?? null) === 'selfrep')
					{
					if (!$tables[$name]['new'])
						{
						$tables[$name]['adds'][] = 'self_reported';
						}
					}
				elseif (($step['site'] ?? null) === 'tagkey')
					{
					if (!$tables[$name]['new'])
						{
						$tables[$name]['adds'][] = 'a key on (id, ' . $step['project'] . ')';
						}
					}
				else
					{
					foreach ($step['columns'] as $c)
						{
						$tables[$name]['adds'][] = $c['name'];
						}
					}
				}
			}

		$settings = [];

		foreach ($manifest['settings'] as $name => $s)
			{
			$default = $s['default'] ?? '';
			$settings[] = [
				'name'    => $name,
				'label'   => (string) ($s['label'] ?? $name),
				'type'    => (string) ($s['type'] ?? ''),
				'default' => is_bool($default) ? ($default ? 'on' : 'off') : (string) $default,
				];
			}

		// Part 6 step 13: what the module's permissions are, and that they go
		// to no role until someone ticks them (B3 Q15 C). Part 13 step 23e:
		// the starting roles each suggests, by their starting names.
		$permissions = [];

		foreach ($manifest['permissions'] ?? [] as $name => $p)
			{
			$permissions[] = [
				'name'        => (string) $name,
				'label'       => (string) $p['label'],
				'scope'       => $p['scope'] === 'site' ? 'Site-wide' : 'In a project',
				'description' => (string) $p['description'],
				'suggested'   => ModuleSuggestedRoles::words($p['roles'] ?? []),
				];
			}

		$needs = [];

		foreach ($manifest['needs'] as $other => $version)
			{
			$needs[] = $other . ' ' . $version . ' or later';
			}

		$points = array_values(array_unique(array_filter($points)));
		sort($points, SORT_STRING);

		// Part 13 step 23b (P13-Q1 A): the kinds of project it brings, each a
		// "New ..." button beside "New project" while the module is on.
		$kinds = [];

		foreach ($manifest['kinds'] ?? [] as $name => $k)
			{
			$kinds[] = [
				'name'   => (string) $name,
				'label'  => (string) $k['label'],
				'plural' => (string) $k['plural'],
				'levels' => implode(', ', array_column($k['levels'], 'name')),
				];
			}

		return [
			'name'        => (string) $manifest['name'],
			'version'     => (string) $manifest['version'],
			'core'        => (string) $manifest['core'],
			'needs'       => $needs,
			'tables'      => array_values($tables),
			'settings'    => $settings,
			'permissions' => $permissions,
			// Part 13 step 23e: whether any permission suggests a role.
			'suggests'    => array_filter(array_column($permissions, 'suggested')) !== [],
			'points'      => $points,
			'kinds'       => $kinds,
			'pages'       => $pages['pages'],
			'mail'        => $pages['mail'],
			'files'       => count($files),
			'size'        => $bytes < 1048576 ? number_format($bytes / 1024, 1) . ' KB' : number_format($bytes / 1048576, 1) . ' MB',
			];
		}

	/** A path inside the module with `.` and `..` worked out, or null when it climbs out. */
	private static function resolve(string $path): ?string
		{
		$out = [];

		foreach (explode('/', $path) as $part)
			{
			if ($part === '' || $part === '.')
				{
				continue;
				}

			if ($part === '..')
				{
				if ($out === [])
					{
					return null;
					}

				array_pop($out);
				continue;
				}

			$out[] = $part;
			}

		return implode('/', $out);
		}

	private static function shown(string $text): string
		{
		$text = (string) preg_replace('/[\x00-\x1F\x7F]/', '?', $text);

		return strlen($text) > 80 ? substr($text, 0, 80) . '...' : $text;
		}
	}
