<?php
/**
 * CodeBase Engine — install.cbs, carried out.
 *
 * Step six of six. `{table}` and `{load}` are parsed by SheetParser; this is
 * what they MEAN.
 *
 * ---------------------------------------------------------------------------
 * PLANNING AND RUNNING ARE SEPARATE, AND THAT IS THE SHAPE OF THE FILE
 * ---------------------------------------------------------------------------
 * plan() takes the blocks and produces an ordered list of steps. It touches no
 * database, opens no file, and every structural fault an install.cbs can have
 * is found there — a migration for a table with no {table} block, two blocks
 * claiming the same version, a {load} into a table this sheet does not
 * declare, a file path that climbs out of the plugin's folder.
 *
 * run() carries the plan out and does no checking that plan() could have done.
 *
 * The split is not tidiness. A truncating installer that fails half way
 * through leaves a site with some tables new and some old, so EVERYTHING THAT
 * CAN BE REFUSED MUST BE REFUSED BEFORE THE FIRST TRUNCATE. It also means the
 * whole of the interesting logic is testable with no database at all, which is
 * why job 1300 can drive it on an install that has never been configured.
 *
 * ---------------------------------------------------------------------------
 * TABLES BEFORE LOADS, NOT DOCUMENT ORDER
 * ---------------------------------------------------------------------------
 * A {load} into a table declared further down the file would fail on an order
 * an author has no reason to think matters. So every {table} runs first, then
 * every {load}, and within each group the order is the file's.
 *
 * Migrations sort by their version number rather than by position, because
 * `version 3` written above `version 2` is an author tidying a file, not a
 * request to apply them backwards.
 *
 * ---------------------------------------------------------------------------
 * THE FILE PATH IS THE ONE DANGEROUS THING IN THE FORMAT
 * ---------------------------------------------------------------------------
 * `{load "…" into note}` names a file, and a file name is the only place a
 * sheet says anything about the filesystem. `{load "../../config.php"}` is the
 * attack, and it is checked twice on purpose:
 *
 *   plan() refuses it BY SHAPE — a leading slash, a drive letter, any `..`
 *   segment — so an author gets a message naming the path rather than a
 *   permission error, and so the refusal works before the file exists.
 *
 *   run() refuses it BY RESOLUTION — realpath, and the result must sit inside
 *   the plugin's own folder. This is the one that actually holds, because it
 *   catches a symlink, which no amount of reading the string can.
 *
 * Neither is redundant. The first gives the good message; the second is the
 * guarantee.
 *
 * ---------------------------------------------------------------------------
 * IT TRUNCATES, AND THAT IS THE CONTRACT install() ALREADY HAD
 * ---------------------------------------------------------------------------
 * cbs-sheets.md §6: the shipped file is the one authoritative version, so
 * *make the table match the file* is the whole job — and it is also the
 * recovery for an import that stopped half way. Nothing merges, nothing
 * upserts, and there is no syntax for either.  
 */

declare(strict_types=1);

namespace CodeBaseEngine;

// THE COLUMN TYPES ARE THE REGISTRY'S since M1 Part 2.
require_once __DIR__ . '/SheetRegistry.php';
require_once __DIR__ . '/SheetShim.php';

// EVERY NAME IN EVERY STATEMENT GOES THROUGH SheetQuery::identifier() (CBE1
// Part 3, engine rule 2): CREATE TABLE's columns and key, ALTER TABLE,
// TRUNCATE, INSERT and COUNT below, as a `where`'s columns do there.
require_once __DIR__ . '/SheetQuery.php';

// A TYPE'S fill CONVERTER IS HANDED ONE (CBE1 Part 6): the only way it reads a file.
require_once __DIR__ . '/SheetFillCall.php';

// WHAT run() AND status() ASK OF THE SITE (CBE1 Part 8 step 40b, Q-P4 A): one
// object, handed in, in place of phpBible's global Plugins and Db.
require_once __DIR__ . '/SheetStore.php';

final class SheetInstaller
    {
    /*
     * cbs-sheets.md §6 — the domain type, and what it is underneath. The point
     * of a domain type is that an author says what a column HOLDS and never
     * what MySQL should call it: `chapter` is a smallint on every one of
     * phpBible's tables and nobody has to remember that.
     *
     * THE LIST IS THE HOST'S since M1 Part 2 (L830, 2026-10-21; P2-Q3 A):
     * SheetRegistry::type(name, sql, spec), read by column() below and by the
     * parser. phpBible's nine were TYPES here. A host that builds its own
     * tables from plan() (BlueFusionMetrics, P-2 A) reads the same registry
     * for its own column types, `refers` included.
     */

    /**
     * How many rows go into one INSERT.
     *
     * NOT A FORMAT FEATURE. cbs-vocabulary.md §8 proposes `chunk N` as an
     * author-facing attribute for resumable imports, which is a different
     * thing — that one is about splitting an import across requests. This is
     * just how many rows fit in a statement, and TSK is 340,000 of them, so
     * one row per statement is a hundred times slower for no benefit an author
     * could ever want to tune.
     */
    private const BATCH = 500;

    /*
     * THE LARGEST {load} FILE (ENGINE RULE 5, CBE1 Part 3, 2026-10-26).
     * Measured 10-26: phpBible's outlines.tsv is 337,090 bytes and 6,678
     * rows; this file's own notes name TSK, 340,000 rows, as the large case.
     * So 64 MiB and a million rows: about three times TSK, two hundred times
     * outlines. Both are checked for every {load} before run() takes its
     * first step, so a file over either is refused before anything is
     * created or truncated. fill() still reads a whole file into memory, so
     * a site's memory_limit can stop a file under both limits; that is a
     * fatal error PHP reports, not a memory fault.
     */

    /** Bytes in one {load} file, or in a file a type's fill converter opens. */
    public const MAX_LOAD_BYTES = 67108864;

    /** Rows in one {load} file, after `skip`, blank lines not counted. */
    public const MAX_LOAD_ROWS = 1000000;

    /**
     * install.cbs's blocks become an ordered plan, with everything checked.
     *
     * @param  array<int,array<string,mixed>> $blocks from SheetParser::parse()
     * @return array{tables:array<string,mixed>,steps:array<int,array<string,mixed>>}
     * @throws SheetError
     */
    public static function plan(array $blocks, string $where): array
        {
        $tables     = [];
        $migrations = [];
        $loads      = [];

        foreach ($blocks as $block)
            {
            $kind = (string) ($block['kind'] ?? '');

            if ($kind === 'table' && ($block['version'] ?? null) === null)
                {
                self::base($block, $tables, $where);
                continue;
                }

            if ($kind === 'table')
                {
                $migrations[] = $block;
                continue;
                }

            if ($kind === 'load')
                {
                $loads[] = $block;
                continue;
                }

            // A {data} or {on} in install.cbs is not a syntax error and is
            // still a mistake: install.cbs is separate from plugin.cbs for the
            // reason install.php was never reachable from plugin.php, and a
            // sheet that renders from the file that truncates is that
            // separation quietly undone.
            throw SheetError::at(
                (int) ($block['line'] ?? 0),
                '`{' . $kind . '}` does not belong in install.cbs. That file declares tables and'
                    . ' the data that fills them; everything a plugin renders goes in plugin.cbs.',
                $where
            );
            }

        $steps = [];

        foreach ($tables as $name => $table)
            {
            $steps[] = [
                'do'      => 'create',
                'table'   => $name,
                'columns' => self::definition($table, $where),
                'line'    => $table['line'],
            ];
            }

        foreach (self::migrations($migrations, $tables, $where) as $step)
            {
            $steps[] = $step;
            }

        foreach ($loads as $load)
            {
            $steps[] = self::load($load, $tables, $where);
            }

        return ['tables' => $tables, 'steps' => $steps];
        }

    /**
     * Table suffix to its column names, for handing to SheetQuery.
     *
     * THIS IS WHY THE INSTALLER IS THE ONLY THING THAT CAN CHECK A `where`.
     * The columns are declared in install.cbs and the `where` is written in
     * plugin.cbs, and this is the one place both files are open at once.
     *
     * @param  array<int,array<string,mixed>> $blocks
     * @return array<string,array<int,string>>
     */
    public static function columns(array $blocks, string $where): array
        {
        $plan = self::plan($blocks, $where);
        $out  = [];

        foreach ($plan['tables'] as $name => $table)
            {
            $out[$name] = array_keys($table['columns']);
            }

        return $out;
        }

    /**
     * Every `{data}` block in plugin.cbs, checked against install.cbs.
     *
     * The fault this catches is a typo in a column name, which otherwise
     * becomes an "Unknown column" from MariaDB at render — reaching the reader
     * as a missing apparatus and the author as nothing at all. Here it is a
     * refusal at install, naming the word and listing what the table has.
     *
     * A `{data}` naming a table install.cbs does not declare is the same class
     * of fault and is caught here too, because `from` is a SUFFIX the site
     * resolves (SheetHost::table()) — it cannot name a table of the site's own,
     * so an unknown suffix resolves to a table that simply does not exist.
     *
     * A ONE-FILE PLUGIN GETS ITS OWN SENTENCE, 2026-09-18. It has no
     * install.cbs and can never have one, so "install.cbs declares no table"
     * was true and pointed the author at a file their plugin cannot contain.
     * $bare says which shape is asking; it defaults to the folder's wording.
     *
     * A TABLE OF ANOTHER PLUGIN (1.7.0): `from <owner>.<table>`. $reader is
     * the plugin whose sheet this is; the host must implement SheetHostReads
     * and answer mayRead($reader, $owner) true, and columnsOf($owner, $table)
     * gives the columns the set is checked against (with the site's own, as
     * for any table) and their types for `sum` and `average`. Refused at the
     * line otherwise: no $reader given (a caller from before 1.7.0), the
     * reader's own id (write the short name), a host that does not implement
     * it or says no, a table the owner does not have. Such an entry also
     * carries `columns`, the list it was checked against, since install.cbs
     * does not hold that table.
     *
     * @param  array<int,array<string,mixed>> $install
     * @param  array<int,array<string,mixed>> $plugin
     * @return array<int,array<string,mixed>> one entry per bound dataset
     * @throws SheetError
     */
    public static function verify(array $install, array $plugin, string $where, bool $bare = false, ?string $reader = null): array
        {
        // A SITE'S OWN COLUMNS ARE READABLE TOO (1.6.0): install.cbs cannot
        // declare them, and every table the site builds has them.
        $columns = array_map([self::class, 'readable'], self::columns($install, $where));
        $bound   = [];

        foreach ($plugin as $block)
            {
            if ((string) ($block['kind'] ?? '') !== 'data')
                {
                continue;
                }

            $from = (string) ($block['attrs']['from'] ?? '');
            $line = (int) ($block['line'] ?? 0);

            $other = self::qualified($from);

            if ($other !== null)
                {
                $bound[] = self::verifyOther($block, $from, $other[0], $other[1], $reader, $install, $where);
                continue;
                }

            if ($bare)
                {
                throw SheetError::at(
                    $line,
                    'The {data ' . $block['name'] . '} block reads `' . $from . '`, but this is a'
                        . ' one-file plugin, and a one-file plugin owns no tables. A plugin that reads'
                        . ' its own data is a folder, with an install.cbs beside its plugin.cbs.',
                    $where
                );
                }

            if (!isset($columns[$from]))
                {
                throw SheetError::at(
                    $line,
                    'The {data ' . $block['name'] . '} block reads `' . $from . '`, and install.cbs'
                        . ' declares no table of that name. It declares: '
                        . ($columns === [] ? 'none' : implode(', ', array_keys($columns))) . '.',
                    $where
                );
                }

            $entry = ['name' => $block['name'], 'from' => $from, 'line' => $line];

            // THE SCOPE TRAVELS WITH THE BOUND SET. What reads the sheet and
            // what runs the query are two different things — Sheets.php holds
            // the cache — and a scope left behind here would have to be found
            // again by matching a dataset name against the tree.
            //
            // ABSENT RATHER THAN DEFAULTED. `load` is optional, and what an
            // unstated scope means is the host's decision to take, not this
            // file's to assume on its behalf.
            if (isset($block['attrs']['load']))
                {
                $entry['load'] = (string) $block['attrs']['load'];
                }

            if (isset($block['attrs']['where']))
                {
                $entry['query'] = SheetQuery::where($block['attrs']['where'], $columns[$from], $where);
                }

            $summary = self::summary($block, $from, $columns[$from], null, $install, $where);

            if ($summary !== [])
                {
                $entry['summary'] = $summary;

                if (isset($block['attrs']['group']))
                    {
                    $entry['group'] = self::declared((string) $block['attrs']['group'], $from, $columns[$from], $line, $where);
                    }
                }

            foreach (['order', 'index'] as $attribute)
                {
                // A SUMMARY'S `order` MAY NAME ONE OF ITS WORDS, which is its
                // field and not a column (the parser held it to those, R5).
                if ($attribute === 'order' && isset($summary[(string) ($block['attrs']['order'] ?? '')]))
                    {
                    $entry['order'] = (string) $block['attrs']['order'];
                    continue;
                    }

                if (isset($block['attrs'][$attribute]))
                    {
                    // `index` NAMES A COLUMN TOO, and is checked here rather
                    // than in SheetQuery because it never reaches SQL — it keys
                    // the fetched set in memory. A typo there is silent in a
                    // way an unknown column in a `where` is not. Two columns
                    // (1.9.0) are each checked so, and kept as a list.
                    $entry[$attribute] = self::declaredIndex(
                        $block['attrs'][$attribute],
                        $from,
                        $columns[$from],
                        $line,
                        $where
                    );
                    }
                }

            if (isset($block['attrs']['anchor']))
                {
                self::anchorColumns((array) $block['attrs']['anchor'], $from, $columns[$from],
                    self::plan($install, $where)['tables'][$from]['columns'] ?? [], $line, $where);
                }

            $bound[] = $entry;
            }

        return $bound;
        }

    /**
     * `<owner>.<table>` as [owner, table], or null for a name of the plugin's
     * own (1.7.0). The parser has checked the shape; this only splits it, so
     * SheetLoader and SheetQuery read a saved set's `from` the same way.
     *
     * @return array{0:string,1:string}|null
     */
    public static function qualified(string $from): ?array
        {
        $dot = strrpos($from, '.');

        return $dot === false ? null : [substr($from, 0, $dot), substr($from, $dot + 1)];
        }

    /**
     * Is the site letting $reader read $owner's tables now (1.7.0)? False for
     * a host that does not implement SheetHostReads: that is the default that
     * refuses. Asked by verify(), by SheetLoader on every read and by
     * SheetQuery before every query.
     */
    public static function mayRead(?string $reader, string $owner): bool
        {
        if ($reader === null || $reader === '' || $reader === $owner || !SheetRegistry::hasHost())
            {
            return false;
            }

        $host = SheetRegistry::service();

        return $host instanceof SheetHostReads && $host->mayRead($reader, $owner) === true;
        }

    /**
     * The refusal for a qualified name the site does not let $reader read, at
     * $line (1.7.0). One sentence for every caller, so the author reads the
     * same words at upload and when a saved sheet is read again.
     */
    public static function readRefusal(?string $reader, string $owner, string $table, string $set, int $line, string $where): SheetError
        {
        if ($reader === $owner)
            {
            return SheetError::at($line, 'The {data ' . $set . '} block reads `' . $owner . '.' . $table . '`, a table of this'
                . ' plugin itself: write its short name, `from ' . $table . '`.', $where);
            }

        return SheetError::at($line, 'The {data ' . $set . '} block reads `' . $owner . '.' . $table . '`, a table of the'
            . ' plugin `' . $owner . '`, and this site does not let ' . ($reader === null || $reader === '' ? 'this sheet' : '`'
            . $reader . '`') . ' read that plugin\'s tables. A plugin reads another\'s tables only where the site allows'
            . ' it.', $where);
        }

    /**
     * One {data} block reading `<owner>.<table>`, checked as verify() checks
     * a set of the plugin's own, against the columns the host gives (1.7.0).
     *
     * @param  array<string,mixed>            $block
     * @param  array<int,array<string,mixed>> $install
     * @return array<string,mixed>
     * @throws SheetError
     */
    private static function verifyOther(array $block, string $from, string $owner, string $table, ?string $reader,
        array $install, string $where): array
        {
        $line = (int) ($block['line'] ?? 0);
        $set  = (string) ($block['name'] ?? '');

        if (!self::mayRead($reader, $owner))
            {
            throw self::readRefusal($reader, $owner, $table, $set, $line, $where);
            }

        $host  = SheetRegistry::service();
        $given = $host instanceof SheetHostReads ? $host->columnsOf($owner, $table) : null;
        $types = [];

        foreach (is_array($given) ? $given : [] as $column => $type)
            {
            if (is_string($column) && preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $column) === 1 && is_string($type))
                {
                $types[$column] = ['type' => $type];
                }
            }

        if ($types === [] || count($types) !== count((array) $given))
            {
            throw SheetError::at($line, 'The {data ' . $set . '} block reads `' . $from . '`, and the plugin `' . $owner
                . '` has no table `' . $table . '` that this site can name.', $where);
            }

        $readable = self::readable(array_keys($types));
        $entry    = ['name' => $block['name'], 'from' => $from, 'line' => $line, 'columns' => $readable];

        if (isset($block['attrs']['load']))
            {
            $entry['load'] = (string) $block['attrs']['load'];
            }

        if (isset($block['attrs']['where']))
            {
            $entry['query'] = SheetQuery::where($block['attrs']['where'], $readable, $where);
            }

        $summary = self::summary($block, $from, $readable, $types, $install, $where);

        if ($summary !== [])
            {
            $entry['summary'] = $summary;

            if (isset($block['attrs']['group']))
                {
                $entry['group'] = self::declared((string) $block['attrs']['group'], $from, $readable, $line, $where);
                }
            }

        foreach (['order', 'index'] as $attribute)
            {
            if ($attribute === 'order' && isset($summary[(string) ($block['attrs']['order'] ?? '')]))
                {
                $entry['order'] = (string) $block['attrs']['order'];
                continue;
                }

            if (isset($block['attrs'][$attribute]))
                {
                $entry[$attribute] = self::declaredIndex($block['attrs'][$attribute], $from, $readable, $line, $where);
                }
            }

        if (isset($block['attrs']['anchor']))
            {
            self::anchorColumns((array) $block['attrs']['anchor'], $from, $readable, $types, $line, $where);
            }

        return $entry;
        }

    /**
     * A table's columns as a {data} may read them: install.cbs's, then the
     * site's own (SheetRegistry::siteColumn(), 1.6.0), in the order each was
     * given. With no site columns it is the list as given.
     *
     * @param  array<int,string> $declared
     * @return array<int,string>
     */
    public static function readable(array $declared): array
        {
        return array_values(array_unique(array_merge($declared, SheetRegistry::siteColumnNames())));
        }

    /**
     * Refuse a sheet writing one of the site's own columns (1.6.0), at its
     * line: $lead says where ("The table `note` declares `id`."), and one
     * sentence says why. Nothing when $column is not a site column.
     *
     * PUBLIC so SheetActions says it in the same words.
     *
     * @throws SheetError
     */
    public static function siteColumn(string $column, string $lead, int $line, string $where): void
        {
        if (SheetRegistry::siteColumnType($column) === null)
            {
            return;
            }

        throw SheetError::at(
            $line,
            $lead . ' `' . $column . '` is a column the site fills on every table; a sheet can read it in a {data},'
                . ' and nothing in a sheet writes it.',
            $where
        );
        }

    /**
     * Carry out a plan. Nothing here refuses anything plan() could have.
     *
     * THE SITE IS REACHED ONLY THROUGH $store (CBE1 Part 8 step 40b, Q-P4 A):
     * its tables, their versions, the owner's folder and the connection. Until
     * then this called phpBible's global Plugins and Db, which every other site
     * would have had to define under those names.
     *
     * @param  array{tables:array<string,mixed>,steps:array<int,array<string,mixed>>} $plan
     * @return array<int,string> what was done, in order, for the admin screen
     */
    public static function run(string $slug, array $plan, SheetStore $store): array
        {
        $done = [];

        // AN OWNED TABLE IS A SITE'S TO BUILD (M1 Part 8, P8-Q2 A). Its rows
        // belong to people, and this installer knows no people: it has no
        // owner column to add, so a table built here could never answer
        // `rows own`. Refused before any step, so nothing is half built.
        foreach ($plan['tables'] as $name => $table)
            {
            if (!empty($table['owned']))
                {
                throw SheetError::at(
                    (int) ($table['line'] ?? 0),
                    'The table `' . $name . '` is marked `owned`, and this installer cannot build it: it has no'
                        . ' owner column to add. A site whose rows belong to people builds such tables itself, from plan().',
                    $slug . '/install.cbs'
                );
                }
            }

        // BEFORE ANY STEP: every file every {load} reads is there, inside the
        // plugin's folder and within the limits (CBE1 Part 3); and a site
        // whose connection would fail silently is told so (CBE1 Part 2). So
        // nothing is created or truncated for an install that cannot finish.
        if ($plan['steps'] !== [])
            {
            self::preflight($slug, $plan, $store);
            self::connection($store);
            }

        foreach ($plan['steps'] as $step)
            {
            switch ($step['do'])
                {
                case 'create':
                    $store->createTable($slug, $step['table'], $step['columns']);
                    $done[] = 'table ' . $step['table'] . ' is present';
                    break;

                case 'migrate':
                    $done[] = self::migrate($slug, $step, $store);
                    break;

                case 'load':
                    $done[] = self::fill($slug, $step, $store);
                    break;
                }
            }

        return $done;
        }

    /**
     * One line about what this plugin's tables actually hold.
     *
     * THE WORDS ARE CORE'S AND NOT THE SHEET'S, decided 2026-09-10.
     * install.php's contract let a plugin write its own sentence — outlines'
     * was "6,675 outline lines across 1,189 chapters" — and no block in this
     * format can produce one, because that sentence needs COUNT(*) and
     * COUNT(DISTINCT …) and SheetQuery emits no function call by construction.
     * That absence is one of the binder's guarantees, so buying a phrase with
     * an aggregate would have spent the guarantee on wording.
     *
     * WHAT THE LINE IS FOR is the enabled-with-no-table trap of 2026-09-08:
     * `outlines` sat in settings.json loading on every request against a table
     * that had never been created. That is a COMPARISON, and both halves of it
     * are here — the plan says what the plugin declares, the database says what
     * is there.
     *
     * EXISTENCE AND ROWS, AND NOT THE COLUMNS. Checking the declared columns
     * against information_schema is the fuller version of the same idea and is
     * its own piece of work; it is what would have caught install.cbs saying
     * `text 300` against a live table at 500.
     *
     * AN EMPTY TABLE IS ONLY NEWS IF SOMETHING WAS MEANT TO FILL IT, so the
     * plan's {load} steps decide which sentence a zero gets. A table nothing
     * loads is empty correctly and for ever, since a plugin has no write path.
     *
     * BOTH LOOKUPS ARE PREPARED STATEMENTS ON $store->pdo(), held to exception
     * mode like every other statement here (CBE1 Part 8 step 40b): a failed
     * lookup throws, and is never printed as "not in the database".
     *
     * @param  array{tables:array<string,mixed>,steps:array<int,array<string,mixed>>} $plan
     * @return string '' when the sheet declares no tables, which leaves the
     *                answer to the site
     */
    public static function status(string $slug, array $plan, SheetStore $store): string
        {
        if ($plan['tables'] === [])
            {
            return '';
            }

        $filled = [];

        foreach ($plan['steps'] as $step)
            {
            if ($step['do'] === 'load')
                {
                $filled[$step['table']] = true;
                }
            }

        $said = [];

        foreach (array_keys($plan['tables']) as $name)
            {
            $table = $store->table($slug, $name);

            if (!self::present($store, $table))
                {
                $said[] = $name . ': declared, and not in the database — nothing has installed it';
                continue;
                }

            $count = self::connection($store)->prepare('SELECT COUNT(*) FROM '
                . SheetQuery::identifier($table, 'The table for `' . $slug . '` / `' . $name . '` is named'));
            $count->execute();
            $rows = (int) $count->fetchColumn();
            $count->closeCursor();

            if ($rows === 0 && isset($filled[$name]))
                {
                $said[] = $name . ': the table is there and empty — its data has not been loaded';
                continue;
                }

            $said[] = $name . ': ' . number_format($rows) . ' rows';
            }

        return implode('. ', $said) . '.';
        }

    /**
     * Is this table in the database?
     *
     * ASKED, NOT INFERRED FROM A CAUGHT ERROR. A failed COUNT(*) answers the
     * same question and also swallows a permissions fault, a dropped
     * connection and a mistyped prefix as "never installed" — which is the one
     * sentence on this screen that must not be printed wrongly.
     */
    private static function present(SheetStore $store, string $table): bool
        {
        $lookup = self::connection($store)->prepare(
            'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
        );
        $lookup->execute([$table]);
        $found = $lookup->fetchColumn();
        $lookup->closeCursor();

        return $found !== false && $found !== null;
        }

    // -----------------------------------------------------------------------
    // Planning
    // -----------------------------------------------------------------------

    /**
     * A `{table}` with no version — the table itself.
     *
     * @param array<string,mixed> $block
     * @param array<string,mixed> $tables
     */
    private static function base(array $block, array &$tables, string $where): void
        {
        $name = (string) $block['name'];

        if (isset($tables[$name]))
            {
            throw SheetError::at(
                (int) $block['line'],
                'The table `' . $name . '` is declared twice; it was already declared on line '
                    . $tables[$name]['line'] . '. A second declaration would be two schemas for one table.',
                $where
            );
            }

        $columns = [];

        foreach ($block['columns'] as $column)
            {
            self::siteColumn((string) $column['name'], 'The table `' . $name . '` declares `' . $column['name'] . '`.',
                (int) ($column['line'] ?? $block['line']), $where);

            $columns[$column['name']] = $column;
            }

        foreach ((array) ($block['key'] ?? []) as $column)
            {
            self::siteColumn((string) $column, 'The key of `' . $name . '` names `' . $column . '`.', (int) $block['line'], $where);

            if (!isset($columns[$column]))
                {
                throw SheetError::at(
                    (int) $block['line'],
                    'The key of `' . $name . '` names `' . $column . '`, which is not one of its columns.'
                        . ' It has: ' . implode(', ', array_keys($columns)) . '.',
                    $where
                );
                }
            }

        // `owned` (M1 Part 8, P8-Q2 A): the rows belong to one person each.
        // The plan carries it so SheetActions::plan() can hold `rows own` to
        // it, and so a site that builds its own tables adds its owner column.
        $tables[$name] = [
            'columns' => $columns,
            'key'     => (array) ($block['key'] ?? []),
            'owned'   => (bool) ($block['owned'] ?? false),
            'line'    => (int) $block['line'],
        ];
        }

    /**
     * The `version N` blocks, in numeric order, checked against the tables.
     *
     * @param  array<int,array<string,mixed>> $blocks
     * @param  array<string,mixed>            $tables
     * @return array<int,array<string,mixed>>
     */
    private static function migrations(array $blocks, array &$tables, string $where): array
        {
        $seen  = [];
        $steps = [];

        foreach ($blocks as $block)
            {
            $name    = (string) $block['name'];
            $version = (int) $block['version'];
            $line    = (int) $block['line'];

            if (!isset($tables[$name]))
                {
                throw SheetError::at(
                    $line,
                    'This migrates `' . $name . '`, and nothing in this sheet declares that table.'
                        . ' A {table ' . $name . ' …} block with no version is the table itself.',
                    $where
                );
                }

            // VERSION 1 IS THE TABLE, not a step. createTable() records 1 when
            // it claims the name, so a step numbered 1 could never run and an
            // author writing one has misunderstood where the numbering starts.
            if ($version < 2)
                {
                throw SheetError::at(
                    $line,
                    'Version 1 is the {table ' . $name . '} block itself, so a migration starts at 2.',
                    $where
                );
                }

            if (isset($seen[$name][$version]))
                {
                throw SheetError::at(
                    $line,
                    'Version ' . $version . ' of `' . $name . '` is given twice; it was already given on line '
                        . $seen[$name][$version] . '. Two steps with one number cannot both be recorded.',
                    $where
                );
                }

            $seen[$name][$version] = $line;
            $adds                  = [];

            foreach ($block['add'] as $column)
                {
                self::siteColumn((string) $column['name'], 'Version ' . $version . ' adds `' . $column['name'] . '` to `' . $name . '`.',
                    $line, $where);

                if (isset($tables[$name]['columns'][$column['name']]))
                    {
                    throw SheetError::at(
                        $line,
                        'Version ' . $version . ' adds `' . $column['name'] . '` to `' . $name
                            . '`, which already has a column of that name.',
                        $where
                    );
                    }

                // ADDED TO THE PLANNER'S PICTURE OF THE TABLE, so a later
                // migration adding the same column again is caught, and so a
                // {load} may name a column a migration introduced.
                $tables[$name]['columns'][$column['name']] = $column;

                $adds[] = [
                    'name' => $column['name'],
                    'sql'  => self::column($column, false, $where),
                ];
                }

            if ($adds === [])
                {
                throw SheetError::at(
                    $line,
                    'Version ' . $version . ' of `' . $name . '` does nothing. A numbered step exists to'
                        . ' carry an `add`.',
                    $where
                );
                }

            $steps[] = [
                'do'      => 'migrate',
                'table'   => $name,
                'version' => $version,
                'add'     => $adds,
                'line'    => $line,
            ];
            }

        // BY NUMBER, NOT BY POSITION. `version 3` written above `version 2` is
        // an author tidying a file, not asking for them backwards.
        usort($steps, static function (array $a, array $b): int {
            return [$a['table'], $a['version']] <=> [$b['table'], $b['version']];
        });

        return $steps;
        }

    /**
     * One `{load}`, checked against the table it fills.
     *
     * @param  array<string,mixed> $block
     * @param  array<string,mixed> $tables
     * @return array<string,mixed>
     */
    private static function load(array $block, array $tables, string $where): array
        {
        $into = (string) $block['into'];
        $line = (int) $block['line'];

        if (!isset($tables[$into]))
            {
            throw SheetError::at(
                $line,
                'This loads into `' . $into . '`, and nothing in this sheet declares that table.'
                    . ' A {load} fills a table the same install.cbs creates.',
                $where
            );
            }

        $columns = $tables[$into]['columns'];

        foreach ((array) $block['attrs']['columns'] as $column)
            {
            self::siteColumn((string) $column, 'This {load} fills `' . $column . '` of `' . $into . '`.', $line, $where);

            if (!isset($columns[$column]))
                {
                throw SheetError::at(
                    $line,
                    '`' . $column . '` is not a column of `' . $into . '`. It has: '
                        . implode(', ', array_keys($columns)) . '.',
                    $where
                );
                }
            }

        $duplicate = array_diff_assoc(
            (array) $block['attrs']['columns'],
            array_unique((array) $block['attrs']['columns'])
        );

        if ($duplicate !== [])
            {
            throw SheetError::at(
                $line,
                '`' . reset($duplicate) . '` is named twice in this `columns` list, and the list is the'
                    . ' order the file\'s fields arrive in, so a field cannot fill two columns.',
                $where
            );
            }

        // THE TYPES TRAVEL WITH THE COLUMNS, so preflight() and fill() can find
        // a type's fill converter without reading the schema again. The
        // converter itself is looked up when the step runs, never saved in the
        // plan (CBE1 Part 6: it replaced {load}'s `books` alias file).
        return [
            'do'      => 'load',
            'table'   => $into,
            'file'    => self::path((string) $block['file'], $line, $where),
            'columns' => (array) $block['attrs']['columns'],
            'types'   => array_map(
                static fn (string $c): string => (string) $columns[$c]['type'],
                (array) $block['attrs']['columns']
            ),
            'skip'  => (int) ($block['attrs']['skip'] ?? 0),
            'line'  => $line,
        ];
        }

    /**
     * A path inside the plugin's own folder, refused by shape.
     *
     * The resolution check in run() is what actually holds. This one exists so
     * the message names the path, and so the refusal works at install time on
     * a file that has not been unpacked yet.
     */
    private static function path(string $file, int $line, string $where): string
        {
        $clean = str_replace('\\', '/', trim($file));

        if ($clean === '')
            {
            throw SheetError::at($line, 'A {load} names a file, and this one is empty.', $where);
            }

        if (str_starts_with($clean, '/') || preg_match('/^[a-zA-Z]:/', $clean) === 1)
            {
            throw SheetError::at(
                $line,
                '`' . $file . '` is an absolute path. A {load} reads a file the plugin ships, named'
                    . ' from its own folder: "data/notes.tsv".',
                $where
            );
            }

        foreach (explode('/', $clean) as $segment)
            {
            if ($segment === '..')
                {
                throw SheetError::at(
                    $line,
                    '`' . $file . '` climbs out of the plugin\'s folder. A {load} reads only files the'
                        . ' plugin ships.',
                    $where
                );
                }
            }

        return $clean;
        }

    /**
     * Everything between the parentheses of a CREATE TABLE.
     *
     * KEY COLUMNS ARE NOT NULL AND THE REST ARE NULLABLE. MySQL forces the
     * first — a PRIMARY KEY column is converted to NOT NULL whether or not the
     * statement says so — and writing it out is honesty rather than a choice.
     *
     * The second half IS a choice, and it follows from cbs-vocabulary.md §4's
     * decision of 2026-09-01: a comparison against a missing value is
     * unanswerable. A schema in which nothing can be missing makes that
     * decision unreachable, and a plugin whose data file has a blank field
     * would fail its import instead.
     *
     * @param array<string,mixed> $table
     */
    private static function definition(array $table, string $where): string
        {
        $parts = [];
        $key   = (array) $table['key'];

        foreach ($table['columns'] as $name => $column)
            {
            $parts[] = self::column($column, in_array($name, $key, true), $where);
            }

        if ($key !== [])
            {
            $quoted = [];

            foreach ($key as $column)
                {
                $quoted[] = SheetQuery::identifier((string) $column, 'A key column is named');
                }

            $parts[] = 'PRIMARY KEY (' . implode(', ', $quoted) . ')';
            }

        return implode(', ', $parts);
        }

    /**
     * One column, as SQL.
     *
     * @param array<string,mixed> $column
     */
    private static function column(array $column, bool $inKey, string $where): string
        {
        $type = (string) $column['type'];
        $spec = SheetRegistry::typeSpec($type);

        if ($spec === null)
            {
            throw SheetError::at(
                (int) ($column['line'] ?? 0),
                '`' . $type . '` is not a column type this site has. The types are: '
                    . (SheetRegistry::typeNames() === [] ? 'none' : implode(', ', SheetRegistry::typeNames())) . '.',
                $where
            );
            }

        $sql = $spec['sql'];

        if ($spec['length'] !== null)
            {
            $sql = sprintf($sql, max(1, min($spec['length'], (int) $column['size'])));
            }

        return SheetQuery::identifier((string) $column['name'], 'A column is named') . ' ' . $sql
            . ($inKey ? ' NOT NULL' : ' NULL');
        }

    /**
     * A {data} block's summary words, each checked against install.cbs (M1
     * Part 7, 2026-10-28): word => column, or `rows` for `count rows`. [] for
     * a set of rows.
     *
     * HERE AND NOT IN THE PARSER because column types live in install.cbs.
     * A column must be declared; `sum` and `average` add, so their column's
     * type must be one the site registered as a number; `count`, `smallest`
     * and `largest` take any column (P7-Q2 A).
     *
     * $types (1.7.0): a table of another plugin's columns, name => ['type' =>
     * ...], as SheetHostReads::columnsOf() gave them; null reads install.cbs.
     *
     * @param  array<string,mixed>            $block
     * @param  array<int,string>              $columns
     * @param  ?array<string,array<string,string>> $types
     * @param  array<int,array<string,mixed>> $install
     * @return array<string,string>
     * @throws SheetError
     */
    private static function summary(array $block, string $from, array $columns, ?array $types, array $install, string $where): array
        {
        $line    = (int) ($block['line'] ?? 0);
        $summary = [];

        foreach (SheetQuery::SUMMARY_WORDS as $word)
            {
            if (!isset($block['attrs'][$word]))
                {
                continue;
                }

            $column = (string) $block['attrs'][$word];

            if ($word === 'count' && $column === 'rows')
                {
                $summary[$word] = $column;
                continue;
                }

            self::declared($column, $from, $columns, $line, $where);

            if ($word === 'sum' || $word === 'average')
                {
                $types ??= self::plan($install, $where)['tables'][$from]['columns'] ?? [];
                // A SITE COLUMN'S TYPE IS THE ONE IT WAS REGISTERED WITH (1.6.0).
                $type    = (string) ($types[$column]['type'] ?? SheetRegistry::siteColumnType($column) ?? '');
                $spec    = SheetRegistry::typeSpec($type);

                if ($spec === null || !$spec['number'])
                    {
                    throw SheetError::at(
                        $line,
                        '`' . $word . '` ' . ($word === 'sum' ? 'adds up' : 'averages') . ' numbers, and `' . $column
                            . '` is a `' . $type . '` column, which is not a number. `count`, `smallest` and'
                            . ' `largest` take any column.',
                        $where
                    );
                    }
                }

            $summary[$word] = $column;
            }

        return $summary;
        }

    /**
     * `order` or `index` checked by declared(): one column, given back as its
     * name; or, for `index` (1.9.0), two, each checked, given back as a list
     * of two. The plan's `index` is a string for one column, as before.
     *
     * @param  string|array<int,string> $value
     * @param  array<int,string>        $columns
     * @return string|array<int,string>
     */
    private static function declaredIndex($value, string $table, array $columns, int $line, string $where)
        {
        if (!is_array($value))
            {
            return self::declared((string) $value, $table, $columns, $line, $where);
            }

        $out = [];

        foreach ($value as $name)
            {
            $out[] = self::declared((string) $name, $table, $columns, $line, $where);
            }

        return $out;
        }

    /**
     * An `anchor`'s columns (1.12.0, G2): each one the set may read, and of a
     * WHOLE-NUMBER type (L830's 1 a): registered `number` with an integer
     * sql type. A `decimal` comes back as "8.50", which no key is.
     *
     * The anchor never reaches the loader or SQL: the walker reads it from
     * the tree and scans the fetched rows, so a typo here would be silent.
     *
     * @param array<string,mixed>                     $anchor  ['from' => [...], 'to' => [...]]
     * @param array<int,string>                       $columns what the set may read
     * @param array<string,array<string,mixed>>       $types   column => ['type' => ...]
     */
    private static function anchorColumns(array $anchor, string $table, array $columns, array $types, int $line,
        string $where): void
        {
        foreach (array_merge((array) ($anchor['from'] ?? []), (array) ($anchor['to'] ?? [])) as $column)
            {
            $column = self::declared((string) $column, $table, $columns, $line, $where);
            $type   = (string) ($types[$column]['type'] ?? SheetRegistry::siteColumnType($column) ?? '');
            $spec   = SheetRegistry::typeSpec($type);

            if ($spec === null || !$spec['number'] || preg_match('/^(tiny|small|medium|big)?int\b/i', (string) $spec['sql']) !== 1)
                {
                throw SheetError::at($line, '`anchor` compares whole numbers, and `' . $column . '` is a `' . $type
                    . '` column. Anchor on columns of a whole-number type (a position, a count).', $where);
                }
            }
        }

    /**
     * Is this name a column of the table, as install.cbs declares it?
     *
     * @param array<int,string> $columns
     */
    private static function declared(string $name, string $table, array $columns, int $line, string $where): string
        {
        if (!in_array($name, $columns, true))
            {
            // THE SITE'S OWN COLUMNS ARE SAID APART (1.6.0), so the list still
            // reads as install.cbs wrote it; with none, the message is 1.5.0's.
            $site = array_values(array_intersect(SheetRegistry::siteColumnNames(), $columns));
            $own  = array_values(array_diff($columns, $site));

            throw SheetError::at(
                $line,
                '`' . $name . '` is not a column of `' . $table . '`. It has: '
                    . implode(', ', $own)
                    . ($site === [] ? '' : '; and, as every table of this site has, ' . implode(', ', $site)) . '.',
                $where
            );
            }

        return $name;
        }

    // -----------------------------------------------------------------------
    // Running
    // -----------------------------------------------------------------------

    /**
     * One numbered step, applied only if the table has not had it.
     *
     * THE VERSION IS WRITTEN AFTER THE ALTER (SheetStore::setSchemaVersion()
     * says so): a table marked as version 3 that only got as far as version 2
     * is never repaired, because the installer will not look at it again.
     *
     * @param array<string,mixed> $step
     */
    private static function migrate(string $slug, array $step, SheetStore $store): string
        {
        $at = $store->schemaVersion($slug, $step['table']);

        if ($at >= $step['version'])
            {
            return 'table ' . $step['table'] . ' is already at version ' . $at;
            }

        $table = SheetQuery::identifier($store->table($slug, $step['table']),
            'The table for `' . $slug . '` / `' . $step['table'] . '` is named');
        $adds  = [];

        foreach ($step['add'] as $column)
            {
            $adds[] = 'ADD COLUMN ' . $column['sql'];
            }

        self::connection($store)->exec('ALTER TABLE ' . $table . ' ' . implode(', ', $adds));

        $store->setSchemaVersion($slug, $step['table'], $step['version']);

        return 'table ' . $step['table'] . ' migrated to version ' . $step['version'];
        }

    /**
     * Truncate a table and fill it from the shipped file.
     *
     * A COLUMN WHOSE TYPE HAS A fill CONVERTER is converted value by value as
     * it is inserted (CBE1 Part 6). preflight() has already run the same
     * converter on every one of these values before any step, so a value it
     * refuses never reaches here; a converter is required to give the same
     * answer twice.
     *
     * @param array<string,mixed> $step
     */
    private static function fill(string $slug, array $step, SheetStore $store): string
        {
        $file      = self::inside($slug, $step['file'], $store);
        $rows      = self::read($file, $step['skip']);
        $converted = self::converters($step);
        $call      = self::fillCall($slug, $step, $store);

        $table = SheetQuery::identifier($store->table($slug, $step['table']),
            'The table for `' . $slug . '` / `' . $step['table'] . '` is named');
        $quoted = [];

        foreach ($step['columns'] as $column)
            {
            $quoted[] = SheetQuery::identifier((string) $column, 'A {load} column is named');
            }

        $pdo = self::connection($store);

        $pdo->exec('TRUNCATE TABLE ' . $table);

        $names   = implode(', ', $quoted);
        $row     = '(' . implode(', ', array_fill(0, count($step['columns']), '?')) . ')';
        $count   = 0;
        $batch   = [];
        $values  = [];

        foreach ($rows as $line => $fields)
            {
            $batch[] = $row;

            foreach ($step['columns'] as $at => $column)
                {
                $value = $fields[$at] ?? null;

                if (isset($converted[$at]))
                    {
                    $value = self::convert($converted[$at], $value, $step, $at, (int) $line, $call, false);
                    }

                $values[] = ($value === null || $value === '') ? null : $value;
                }

            if (count($batch) >= self::BATCH)
                {
                self::insert($pdo, $table, $names, $batch, $values);
                $count += count($batch);
                $batch  = [];
                $values = [];
                }
            }

        if ($batch !== [])
            {
            self::insert($pdo, $table, $names, $batch, $values);
            $count += count($batch);
            }

        return $step['table'] . ': ' . number_format($count) . ' rows loaded';
        }

    /**
     * Refuse a database connection that does not throw on a failed statement.
     *
     * ENGINE RULE 3 (CBE1 Part 2, 2026-10-26). PHP 7.4's PDO is silent by
     * default and PHP 8's throws; any site can also turn exceptions off. A
     * silent connection lets migrate() record a new schema version after an
     * ALTER TABLE that failed, and fill() report rows loaded that never were.
     * So the engine will not run a statement on one. Public, so any site that
     * hands the engine a PDO can be checked the same way.
     *
     * @throws LogicException naming the line that fixes it
     */
    public static function requireExceptions(\PDO $pdo): void
        {
        if ((int) $pdo->getAttribute(\PDO::ATTR_ERRMODE) !== \PDO::ERRMODE_EXCEPTION)
            {
            throw new \LogicException(
                'The database connection does not throw on errors, so a failed statement would go'
                . ' unnoticed and the install would carry on as if it had worked. Set it where the PDO'
                . ' is made: PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION in its options, or'
                . ' $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION).'
            );
            }
        }

    /** The site's connection, checked by requireExceptions() every time it is fetched. */
    private static function connection(SheetStore $store): \PDO
        {
        $pdo = $store->pdo();

        self::requireExceptions($pdo);

        return $pdo;
        }

    /**
     * One batch of rows. $table and $names come from SheetQuery::identifier()
     * in fill(); every value is bound.
     *
     * @param array<int,string> $batch @param array<int,mixed> $values
     */
    private static function insert(\PDO $pdo, string $table, string $names, array $batch, array $values): void
        {
        $pdo->prepare('INSERT INTO ' . $table . ' (' . $names . ') VALUES ' . implode(', ', $batch))
            ->execute($values);
        }

    /**
     * Every {load}'s files and converted values, checked before run() takes
     * its first step.
     *
     * CBE1 Part 3 (engine rule 5). Each file must be there, inside the
     * plugin's own folder (inside(), the same check fill() makes), at most
     * MAX_LOAD_BYTES, and at most MAX_LOAD_ROWS rows after `skip`, counted as
     * read() counts them. Until this Part a missing file was found by fill(),
     * after earlier steps had already created or truncated tables.
     *
     * CBE1 Part 6 (Q-P3 A): EVERY VALUE OF EVERY CONVERTED COLUMN, TOO. Where
     * a column's type has a fill converter, the file is read and the converter
     * run on each value, the result checked and thrown away. So a value it
     * refuses, a number column given something that is not a number, and a
     * file the converter opens that is missing or over a limit are all found
     * here, before anything is created or emptied. Memory stays at one file
     * at a time; the cost is a second call per value when fill() inserts.
     *
     * @param array{tables:array<string,mixed>,steps:array<int,array<string,mixed>>} $plan
     * @throws RuntimeException naming the file, its line, its {load} line and what is wrong (the author's)
     * @throws LogicException   when a converter itself is at fault (the site's)
     */
    private static function preflight(string $slug, array $plan, SheetStore $store): void
        {
        foreach ($plan['steps'] as $step)
            {
            if ($step['do'] !== 'load')
                {
                continue;
                }

            $file = (string) $step['file'];
            $path = self::inside($slug, $file, $store);

            self::limits($path, $file, (int) $step['skip'], ' (the {load} on line ' . (int) $step['line'] . ')');

            $converted = self::converters($step);

            if ($converted === [])
                {
                continue;
                }

            $call = self::fillCall($slug, $step, $store);

            foreach (self::read($path, (int) $step['skip']) as $line => $fields)
                {
                foreach ($converted as $at => $fill)
                    {
                    self::convert($fill, $fields[$at] ?? null, $step, $at, (int) $line, $call, true);
                    }
                }
            }
        }

    /**
     * One file held to the size and row limits (engine rule 5).
     *
     * @param string $at how the message names where the file came from
     * @throws RuntimeException
     */
    private static function limits(string $path, string $file, int $skip, string $at): void
        {
        $bytes = filesize($path);

        if ($bytes === false || $bytes > self::MAX_LOAD_BYTES)
            {
            throw new \RuntimeException(
                $file . $at . ' is ' . ($bytes === false ? 'unreadable' : number_format($bytes) . ' bytes')
                . ', and a {load} file may be at most ' . number_format(self::MAX_LOAD_BYTES)
                . ' (64 MiB). Split it into two files, each with its own {load}. Nothing was installed.'
            );
            }

        if (self::rowsIn($path, $skip) > self::MAX_LOAD_ROWS)
            {
            throw new \RuntimeException(
                $file . $at . ' has more than ' . number_format(self::MAX_LOAD_ROWS) . ' rows, the most one'
                . ' {load} reads. Split it into two files, each with its own {load}. Nothing was installed.'
            );
            }
        }

    /**
     * The fill converters a {load} step needs: column position => converter,
     * for each column whose registered type has one. Empty for most steps.
     *
     * @param  array<string,mixed> $step
     * @return array<int,callable>
     */
    private static function converters(array $step): array
        {
        $out = [];

        foreach ((array) ($step['types'] ?? []) as $at => $type)
            {
            $fill = SheetRegistry::typeFill((string) $type);

            if ($fill !== null)
                {
                $out[(int) $at] = $fill;
                }
            }

        return $out;
        }

    /**
     * The SheetFillCall a {load} step's converters are handed. Its file()
     * opens through open(), so a converter reads a file exactly as a {load}
     * does and nowhere else.
     *
     * @param array<string,mixed> $step
     */
    private static function fillCall(string $slug, array $step, SheetStore $store): SheetFillCall
        {
        $line = (int) $step['line'];

        return new SheetFillCall($slug, static function (string $relative) use ($slug, $line, $store): array {
            return array_values(self::open($slug, $relative, $line, $store));
        });
        }

    /**
     * A file a converter asked for: checked by shape, by resolution and by the
     * limits, then read as a {load} file is.
     *
     * THE SHAPE CHECK IS plan()'s AND THE PARSER'S TOGETHER (no absolute path,
     * no `..`, no stream), because a converter's path comes from host code and
     * neither of those saw it. inside() is the check that holds.
     *
     * @return array<int,array<int,string>>
     * @throws RuntimeException
     */
    private static function open(string $slug, string $relative, int $line, SheetStore $store): array
        {
        $at    = ' (asked for by a column type\'s converter, for the {load} on line ' . $line . ')';
        $clean = str_replace('\\', '/', trim($relative));

        if ($clean === '' || str_starts_with($clean, '/') || preg_match('/^[a-zA-Z]:/', $clean) === 1
            || strpos($clean, '://') !== false || stripos($clean, 'phar:') === 0
            || in_array('..', explode('/', $clean), true))
            {
            throw new \RuntimeException(
                '"' . $relative . '"' . $at . ' is not a file inside `' . $slug . '`\'s own folder: a path from'
                . ' that folder, with no "..", no drive or leading slash, and no stream such as phar: or php://.'
            );
            }

        $path = self::inside($slug, $clean, $store);

        self::limits($path, $clean, 0, $at);

        return self::read($path, 0);
        }

    /**
     * One value through its column type's converter, checked; what to store.
     *
     * CBE1 Part 6 (Q-P3 A, CR2075's conditions of 10-27):
     *
     *   NULL AND '' SKIP THE CONVERTER and are stored as NULL, as every ''
     *   is.
     *
     *   A CONVERTER THAT THROWS AN Exception REFUSES THE VALUE, and that is
     *   the author's fault: the message names the data file and the line as
     *   the author counts it (skipped and blank lines included), the column
     *   and the {load}. An Error (a TypeError, say) is the site's bug, not
     *   the author's.
     *
     *   THE RESULT IS AN int, A float, A string OR null. A bool would be
     *   stored as '' or '1', which is not what a converter returning one
     *   means, so it is the site's fault, as is anything else; so is a float
     *   that is not finite.
     *
     *   A NUMBER TYPE'S RESULT MUST BE A NUMBER (SheetShim::number(), the
     *   same test on every PHP), or it is the author's fault: the value was
     *   turned into something the column cannot hold. Only converted values
     *   are checked here; checking every loaded value is on spec/'s "Coming"
     *   list.
     *
     * A float is written with var_export(), which no locale changes, so PHP
     * 7.4 stores 1.5 and not "1,5" where the locale writes a comma.
     *
     * @param  array<string,mixed> $step
     * @param  bool                $before true in preflight(), before any step
     * @throws RuntimeException the author's fault
     * @throws LogicException   the site's fault
     */
    private static function convert(callable $fill, ?string $value, array $step, int $column, int $line,
        SheetFillCall $call, bool $before): ?string
        {
        if ($value === null || $value === '')
            {
            return null;
            }

        $name  = (string) ($step['columns'][$column] ?? '');
        $type  = (string) ($step['types'][$column] ?? '');
        $where = $step['file'] . ' line ' . $line . ', column `' . $name . '` (the {load} on line ' . (int) $step['line'] . ')';
        $after = $before
            ? ' Nothing was installed.'
            : ' The table had already been emptied: install again once it is fixed.';
        $load  = [
            'file'    => (string) $step['file'],
            'into'    => (string) $step['table'],
            'columns' => (array) $step['columns'],
            'skip'    => (int) $step['skip'],
            'column'  => $name,
        ];

        try
            {
            $out = $fill($value, $load, $call);
            }
        catch (\Exception $ex)
            {
            throw new \RuntimeException($where . ': ' . $ex->getMessage() . $after);
            }
        catch (\Throwable $ex)
            {
            throw new \LogicException('The site\'s converter for the column type `' . $type . '` failed on ' . $where
                . ' (' . get_class($ex) . ': ' . $ex->getMessage() . '). This is the site\'s fault, not the sheet\'s.' . $after);
            }

        if ($out !== null && !is_int($out) && !is_float($out) && !is_string($out))
            {
            throw new \LogicException('The site\'s converter for the column type `' . $type . '` gave back '
                . get_debug_type($out) . ' for ' . $where . '; a converter gives back an int, a float, a string or'
                . ' null. This is the site\'s fault, not the sheet\'s.' . $after);
            }

        if (is_float($out) && !is_finite($out))
            {
            throw new \LogicException('The site\'s converter for the column type `' . $type . '` gave back a float that'
                . ' is not a finite number for ' . $where . '. This is the site\'s fault, not the sheet\'s.' . $after);
            }

        if ($out === null || $out === '')
            {
            return null;
            }

        $spec = SheetRegistry::typeSpec($type);

        if ($spec !== null && $spec['number'])
            {
            $number = SheetShim::number($out);

            if ($number === null)
                {
                throw new \RuntimeException($where . ': `' . $value . '` became `' . (string) $out . '`, which is not a'
                    . ' number, and `' . $type . '` holds numbers.' . $after);
                }

            $out = $number;
            }

        if (is_float($out))
            {
            return var_export($out, true);
            }

        return (string) $out;
        }

    /**
     * Rows read() would return, counted a line at a time, stopping one past
     * MAX_LOAD_ROWS so a huge file is not read to its end to be refused.
     */
    private static function rowsIn(string $file, int $skip): int
        {
        $handle = fopen($file, 'rb');

        if ($handle === false)
            {
            throw new \RuntimeException('Could not read ' . $file . '.');
            }

        $line = 0;
        $rows = 0;

        try
            {
            while (($text = fgets($handle)) !== false)
                {
                if ($line++ < $skip || trim($text) === '')
                    {
                    continue;
                    }

                if (++$rows > self::MAX_LOAD_ROWS)
                    {
                    break;
                    }
                }
            }
        finally
            {
            fclose($handle);
            }

        return $rows;
        }

    /**
     * The file, resolved, and proved to be inside the plugin's own folder.
     *
     * THIS IS THE CHECK THAT HOLDS. plan() refuses a path that LOOKS like it
     * escapes; this one refuses a path that DOES, which is a different question
     * the moment a symlink exists.
     *
     * THE FOLDER IS THE SITE'S (SheetStore::folder(), CBE1 Part 8 step 40b);
     * the engine joins the file to it and resolves both. An empty folder is
     * refused as the site's fault, since realpath('') is the working folder.
     */
    private static function inside(string $slug, string $file, SheetStore $store): string
        {
        $folder = $store->folder($slug);

        if (trim($folder) === '')
            {
            throw new \LogicException('The site gave no folder for `' . $slug . '` (SheetStore::folder()), so its'
                . ' files cannot be found. This is the site\'s fault, not the sheet\'s. Nothing was installed.');
            }

        $root = realpath($folder);
        $path = realpath(rtrim($folder, '/\\') . '/' . $file);

        if ($path === false)
            {
            throw new \RuntimeException('`' . $slug . '` does not ship ' . $file . '.');
            }

        if ($root === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR))
            {
            throw new \RuntimeException(
                $file . ' resolves outside `' . $slug . '`\'s own folder. A {load} reads only files the'
                . ' plugin ships.'
            );
            }

        return $path;
        }

    /**
     * A tab-separated file, as rows of fields.
     *
     * TSV AND NOTHING ELSE. cbs-vocabulary.md §8 proposes `format tsv|csv` and
     * it is not built, so a CSV loads as one field per line and the author
     * finds out at once rather than getting a table of nulls.
     *
     * @return array<int,array<int,string>>
     */
    private static function read(string $file, int $skip): array
        {
        $lines = file($file, FILE_IGNORE_NEW_LINES);

        if ($lines === false)
            {
            throw new \RuntimeException('Could not read ' . $file . '.');
            }

        $rows = [];

        foreach ($lines as $index => $line)
            {
            if ($index < $skip)
                {
                continue;
                }

            // A CRLF FILE LEAVES \r ON EVERY LINE (FILE_IGNORE_NEW_LINES takes
            // only the \n), so the last field of each row carried it into the
            // table: "12\r" into a number column, "Amen\r" into a text one.
            // Dropped here, on every PHP (CBE1 Part 2).
            $line = rtrim($line, "\r");

            if (trim($line) === '')
                {
                continue;
                }

            // KEYED BY THE LINE AS THE AUTHOR COUNTS IT (CBE1 Part 6): from 1,
            // skipped and blank lines included, so a converter's refusal can
            // send the author to the right line of their file.
            $rows[$index + 1] = explode("\t", $line);
            }

        return $rows;
        }

    /*
     * THE ALIAS READER LEFT IN CBE1 PART 6 (L830, 2026-10-27). It read
     * phpBible's book-name file for {load}'s `books`, and the format of that
     * file (alias, a tab, a book id; matched without case) is phpBible's
     * converter's business now. The converter asks for the file through
     * SheetFillCall::file(), so it is still read here, by read().
     */
    }
