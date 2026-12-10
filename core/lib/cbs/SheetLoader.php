<?php
/**
 * CodeBase Engine — reading a sheet, saving its tree, and drawing it, for any
 * site.
 *
 * M1 PART 4, STEP 8b (L830, 2026-10-22; BlueFusionMetrics P4-Q1 A, with
 * Danny's addition: "a uniform version that can be used by any platform that
 * wants to use CBS"). Proposed to CR2075 in L830toCR2075.md, 2026-10-22 08:25.
 *
 * ---------------------------------------------------------------------------
 * WHAT THIS IS, AND WHAT IT IS NOT
 * ---------------------------------------------------------------------------
 * Sheets.php is phpBible's host wiring: it reads plugins from phpBible's
 * folders, queries through phpBible's Db, binds through phpBible's Hooks and
 * holds two of phpBible's rules (a {plugin} block only in a one-file sheet; no
 * {page} in a plugin). Its site-neutral half - the saved tree and its stamp,
 * binding {data} against install.cbs, the row cache - is what any site needs,
 * and it is here, written so that NO SITE'S NAME APPEARS IN IT: no class, no
 * function, no constant of phpBible's or BlueFusionMetrics'. Its siblings are
 * loaded from __DIR__.
 *
 * A SITE HANDS IT TWO THINGS, and keeps everything else:
 *
 *     $savedDir  a folder the web server can write and nobody can fetch,
 *                where parsed trees are saved; '' never saves (every read
 *                then parses, which parsed() makes visible)
 *     $select    fn(string $sql, list<mixed> $params): list<array<string,mixed>>
 *                the site's own way to run one SELECT. The statement comes
 *                from SheetQuery::select(), so the site's SheetHost has
 *                already named the table and its condition
 *
 * What stays the site's: where its sheets live on disk, which files may hold
 * which blocks (the $rule below), when a slot is fired, and turning whatever
 * its own hooks hand over into NAMED variables before calling draw().
 * SheetHost and SheetRegistry are unchanged by this file.
 *
 * ---------------------------------------------------------------------------
 * AN OBJECT, NOT A STATIC CLASS
 * ---------------------------------------------------------------------------
 * A site makes one per request (or per job). Two loaders never share loaded
 * sheets or cached rows, so a job drawing for several accounts can make one
 * per account and cannot hand one account's rows to another even by mistake.
 * (The row key holds the host's scope values anyway, since M1 Part 1; this is
 * a second wall, not the first.)
 *
 * SheetWalker's reports() and hostFaults() stay static and process-wide, as
 * the walker made them; SheetWalker::forget() clears them.
 *
 * ---------------------------------------------------------------------------
 * AN OWNER AND A LABEL NAME EVERY SHEET
 * ---------------------------------------------------------------------------
 * $owner is what SheetQuery::select() hands the host's table() and scope():
 * phpBible's plugin slug, BlueFusionMetrics' module id. It is part of a file
 * name, so it is refused unless it is [a-z][a-z0-9_-]{0,63}.
 *
 * $where is the label faults name the sheet by ("osh/plugin.cbs"). One owner
 * may read several sheets (a module's plugin.cbs and one file per page), so
 * a loaded sheet is (owner, where), and its saved tree is
 * <savedDir>/<owner>/<first 16 of sha1(where)>.php.
 *
 * ---------------------------------------------------------------------------
 * THE SAVED TREE: MOVED FROM Sheets.php UNCHANGED IN WHAT IT PROMISES
 * ---------------------------------------------------------------------------
 * Parsed once, saved by var_export, read back by require, published by
 * rename so no request meets half a file, and OPcache told. The stamp is
 * checked on EVERY read: CACHE_VERSION, the registry's seal (every word list
 * and RULES), both files' mtime and size with "none" and "absent" as states,
 * and a hash of the two paths. A file that does not match is a miss, never a
 * fault. A sheet that does not parse is never saved. A save that cannot be
 * written is not a failure: cacheFailed() says why, and the site runs.
 *
 * ---------------------------------------------------------------------------
 * THE SITE'S RULE RUNS ON EVERY READ, NOT ONLY ON A PARSE
 * ---------------------------------------------------------------------------
 * $rule is fn(array $tree, string $where): void, and throws with a message
 * for the sheet's author. phpBible's two rules become one; BlueFusionMetrics'
 * is "plugin.cbs draws no page; a page file holds one {page} and nothing
 * else". A closure cannot be put in the stamp, so a saved tree would escape a
 * rule the site tightened later. Running it on every read costs one pass over
 * the top-level blocks and closes that. On a fresh parse it runs BEFORE
 * binding, so a site's own wording reaches the author first (phpBible's "a
 * one-file plugin owns no tables" comes from its rule, not the installer).
 *
 * ---------------------------------------------------------------------------
 * ONE CHANGE OF BEHAVIOUR FROM Sheets.php: A FAILED SELECT IS HEARD
 * ---------------------------------------------------------------------------
 * Sheets::rows() swallowed a throwing query as "the table is not there yet",
 * a phpBible decision. Here it is a host fault (SheetWalker::hostFault():
 * collected always, raised under the host's debug switch) and the set is
 * empty and cached, as before. A site that wants the silence catches inside
 * its own $select.
 *
 * WHAT $select GIVES BACK IS HELD TO THE SAME RULE AS A HOST SET'S ROWS: a
 * list of rows, each a column => single value. Anything else is a host fault
 * and is left out, so a driver that returns an object for a column cannot
 * reach SheetMarkup::escape()'s (string) cast.
 *
 * ---------------------------------------------------------------------------
 * NOTHING HERE TAKES THE PAGE DOWN
 * ---------------------------------------------------------------------------
 * read() returns false and failed() says why; draw() and page() print nothing
 * and report. Only check() throws, because its caller (an upload screen) is
 * asking for the author's message.
 */

declare(strict_types=1);

namespace CodeBaseEngine;

require_once __DIR__ . '/SheetShim.php';

final class SheetLoader
    {
    /**
     * The shape of a saved tree. Bumped whenever this file changes what it
     * writes. A saved copy of an older shape is a miss and is overwritten.
     *
     * Its own number, not Sheets.php's: the two write different shapes, and
     * a site uses one or the other.
     */
    private const CACHE_VERSION = 1;

    /** An owner lands in a file name, so it is held to this. */
    private const OWNER = '/^[a-z][a-z0-9_-]{0,63}$/';

    /** A saved tree's file name, so uncache() deletes only what this wrote. */
    private const SAVED_NAME = '/^[0-9a-f]{16}\.php$/';

    private static bool $engine = false;

    private string $savedDir;

    private \Closure $select;

    /** @var array<string,array{owner:string,where:string,tree:array<int,mixed>,sets:array<string,mixed>,slots:array<int,string>,pages:array<int,string>}> */
    private array $sheets = [];

    /** @var array<string,array<int,array<string,mixed>>> statement and values => the rows as the site gave them (shaped per set: rows()) */
    private array $rows = [];

    /** @var array<string,array<string,string>> owner => where => why it is not serving */
    private array $failed = [];

    /** @var array<string,array<string,string>> owner => where => why its tree was not saved */
    private array $cacheFailed = [];

    private int $queries = 0;

    private int $parsed = 0;

    /**
     * @param string  $savedDir where parsed trees are saved; '' never saves
     * @param Closure $select   fn(string $sql, list<mixed> $params): list<array<string,mixed>>
     */
    public function __construct(string $savedDir, \Closure $select)
        {
        $this->savedDir = rtrim($savedDir, '/\\');
        $this->select   = $select;
        }

    // -----------------------------------------------------------------------
    // Reading
    // -----------------------------------------------------------------------

    /**
     * Read one sheet - from its saved tree when the stamp matches - bind its
     * {data} blocks against install.cbs, and keep it for draw() and page().
     *
     * $installFile null: this sheet has no install.cbs, so any {data} block is
     * refused (it reads a table nothing declares). A path that does not exist
     * is the same, recorded as "absent" in the stamp so a sheet that GAINS
     * one is read again.
     *
     * READING AGAIN REPLACES. The same (owner, where) read twice holds the
     * second result; a second read that fails leaves nothing serving.
     *
     * @param ?Closure $rule fn(array $tree, string $where): void, throws for the author
     */
    public function read(string $owner, string $sheetFile, ?string $installFile, string $where, ?\Closure $rule = null): bool
        {
        $key = self::key($owner, $where);

        unset($this->sheets[$key], $this->failed[$owner][$where]);

        if (preg_match(self::OWNER, $owner) !== 1)
            {
            $this->failed[$owner][$where] = self::badOwner($owner);

            return false;
            }

        self::engine();

        clearstatcache(true, $sheetFile);

        if (!is_file($sheetFile))
            {
            $this->failed[$owner][$where] = $where . ': the sheet is not there.';

            return false;
            }

        $stamp = self::stamp($sheetFile, $installFile);
        $file  = $this->savedFile($owner, $where);
        $saved = self::saved($file, $stamp);

        try
            {
            if ($saved === null)
                {
                $text = @file_get_contents($sheetFile);

                if ($text === false)
                    {
                    throw new \RuntimeException($where . ': the sheet could not be read.');
                    }

                $install = null;

                if ($installFile !== null && is_file($installFile))
                    {
                    $install = @file_get_contents($installFile);

                    if ($install === false)
                        {
                        throw new \RuntimeException($where . ': its install file could not be read.');
                        }
                    }

                $saved = self::compile($owner, $text, $install, $where,
                    $owner . '/' . ($installFile === null ? 'install.cbs' : basename($installFile)), $rule);

                ++$this->parsed;

                // SAVED ONLY ONCE IT PARSED, PASSED THE RULE AND BOUND.
                $this->save($owner, $where, $file, $stamp, $saved);
                }
            elseif ($rule !== null)
                {
                // THE RULE ON A SAVED TREE TOO - see the header.
                $rule($saved['tree'], $where);
                }

            // ANOTHER PLUGIN'S TABLE IS ASKED ABOUT ON EVERY READ (1.7.0,
            // CR2075's condition 2026-11-14): a tree saved while the site let
            // this plugin read that one stops being served once it does not.
            self::othersAllowed($owner, $saved['sets'], $where);
            }
        catch (\Throwable $ex)
            {
            $this->failed[$owner][$where] = $ex->getMessage();

            return false;
            }

        $this->sheets[$key] = ['owner' => $owner, 'where' => $where] + $saved;

        return true;
        }

    /**
     * Everything read() refuses a sheet for, run on text: for an upload that
     * is not on disk yet. ONE CHECK, TWO CALLERS, as Sheets::check() was, so
     * the screen that accepts a sheet and the loader that serves it cannot
     * disagree about one file.
     *
     * $installText null: no install.cbs. Nothing is saved and nothing is kept.
     *
     * @param  ?Closure $rule fn(array $tree, string $where): void
     * @return array{tree:array<int,mixed>,sets:array<string,mixed>,slots:array<int,string>,pages:array<int,string>}
     * @throws Throwable with a message written for the sheet's author
     */
    public function check(string $owner, string $text, ?string $installText, string $where, ?\Closure $rule = null): array
        {
        if (preg_match(self::OWNER, $owner) !== 1)
            {
            throw new \InvalidArgumentException(self::badOwner($owner));
            }

        self::engine();

        return self::compile($owner, $text, $installText, $where, $owner . '/install.cbs', $rule);
        }

    // -----------------------------------------------------------------------
    // Drawing
    // -----------------------------------------------------------------------

    /**
     * Every `{on <slot>}` of one read sheet, drawn from NAMED variables.
     *
     * THE SLOT'S REGISTERED LIST DECIDES WHAT IS HANDED ON (L830's E4
     * conditions, 2026-10-05, applied to slots here as SheetWalker::page()
     * applies them to pages):
     *
     *   a name the slot is not registered with is dropped, so a theme that
     *   hands over the person row hands it to no sheet that was not promised
     *   it - not even to a {data} `where`;
     *
     *   a registered name the site did not hand over is a host fault (the
     *   site's wiring, not the author's sheet), and the draw goes on without
     *   it, as a missing value always has.
     *
     * A sheet that binds no {on} for this slot draws '' at once: no query
     * runs and nothing is reported.
     *
     * @param array<string,mixed> $vars by name, without the $
     */
    public function draw(string $owner, string $where, string $slot, array $vars): string
        {
        $sheet = $this->sheets[self::key($owner, $where)] ?? null;

        if ($sheet === null || !in_array($slot, $sheet['slots'], true))
            {
            return '';
            }

        $names = SheetRegistry::variablesOf($slot);

        if ($names === null)
            {
            SheetWalker::hostFault($where, '{on ' . $slot . '} was drawn, and the host has registered no slot of that name,'
                . ' so nothing was drawn.');

            return '';
            }

        $kept = [];

        foreach ($names as $name)
            {
            if (array_key_exists($name, $vars))
                {
                $kept[$name] = $vars[$name];
                }
            else
                {
                SheetWalker::hostFault($where, '{on ' . $slot . '} is drawn with `$' . $name . '`, and the host did not supply it.');
                }
            }

        return SheetWalker::render($sheet['tree'], $slot, $kept, $this->fetch($sheet, $kept), $where);
        }

    /**
     * One read sheet's `{page <kind>}`, or null when it draws no such page,
     * so the site can fall back to its own.
     *
     * $vars and $hostSets go to SheetWalker::page() as the site gave them:
     * the walker keeps what the kind lists for the sheet, and hands a part
     * the site's own values. The sheet's {data} sets are fetched with only
     * the kind's variables, for the reason draw() gives.
     *
     * @param array<string,mixed> $vars     by name, without the $
     * @param array<string,mixed> $hostSets set name => rows
     */
    public function page(string $owner, string $where, string $kind, array $vars, array $hostSets = []): ?string
        {
        $sheet = $this->sheets[self::key($owner, $where)] ?? null;

        if ($sheet === null || !in_array($kind, $sheet['pages'], true))
            {
            return null;
            }

        $kept = [];

        foreach (SheetRegistry::pageSpec($kind)['variables'] ?? [] as $name)
            {
            if (array_key_exists($name, $vars))
                {
                $kept[$name] = $vars[$name];
                }
            }

        return SheetWalker::page($sheet['tree'], $kind, $vars, $hostSets, $this->fetch($sheet, $kept), $where);
        }

    // -----------------------------------------------------------------------
    // What a site's screens ask
    // -----------------------------------------------------------------------

    /** The slots a read sheet binds; [] when it is not serving. @return array<int,string> */
    public function slots(string $owner, string $where): array
        {
        return $this->sheets[self::key($owner, $where)]['slots'] ?? [];
        }

    /** The page kinds a read sheet draws; [] when it is not serving. @return array<int,string> */
    public function pages(string $owner, string $where): array
        {
        return $this->sheets[self::key($owner, $where)]['pages'] ?? [];
        }

    /** Every serving sheet, by owner, in the order read. @return array<string,array<int,string>> owner => wheres */
    public function serving(): array
        {
        $out = [];

        foreach ($this->sheets as $sheet)
            {
            $out[$sheet['owner']][] = $sheet['where'];
            }

        return $out;
        }

    /** Why a sheet is not serving, for the author. @return array<string,array<string,string>> owner => where => message */
    public function failed(): array
        {
        return array_filter($this->failed);
        }

    /**
     * Sheets whose tree could not be saved, and why. Not a fault: the site
     * runs, and parses every request. @return array<string,array<string,string>>
     */
    public function cacheFailed(): array
        {
        return $this->cacheFailed;
        }

    /** SELECTs actually run since this loader was made or last forgot. */
    public function queries(): int
        {
        return $this->queries;
        }

    /** Sheets read from text rather than from a saved tree. On a settled site, 0. */
    public function parsed(): int
        {
        return $this->parsed;
        }

    /** Drop everything read, cached and counted. For a job between cases. */
    public function forget(): void
        {
        $this->sheets      = [];
        $this->rows        = [];
        $this->failed      = [];
        $this->cacheFailed = [];
        $this->queries     = 0;
        $this->parsed      = 0;
        }

    /**
     * Delete an owner's saved trees: for removing a module or plugin, so no
     * file is left named after something that is gone. Not needed for
     * correctness; the stamp already refuses a stale tree.
     *
     * DELETES ONLY FILES NAMED AS THIS CLASS NAMES THEM, then the owner's
     * folder if that leaves it empty. Returns how many trees were deleted.
     */
    public function uncache(string $owner): int
        {
        if (preg_match(self::OWNER, $owner) !== 1 || $this->savedDir === '')
            {
            return 0;
            }

        $folder = $this->savedDir . DIRECTORY_SEPARATOR . $owner;

        if (!is_dir($folder))
            {
            return 0;
            }

        $gone = 0;

        foreach (scandir($folder) ?: [] as $name)
            {
            $file = $folder . DIRECTORY_SEPARATOR . $name;

            if (preg_match(self::SAVED_NAME, $name) !== 1 || !is_file($file))
                {
                continue;
                }

            if (@unlink($file))
                {
                ++$gone;
                clearstatcache(true, $file);

                if (function_exists('opcache_invalidate'))
                    {
                    @opcache_invalidate($file, true);
                    }
                }
            }

        if ((scandir($folder) ?: []) === ['.', '..'])
            {
            @rmdir($folder);
            }

        return $gone;
        }

    // -----------------------------------------------------------------------
    // Parsing and binding
    // -----------------------------------------------------------------------

    /**
     * Parse, the site's rule, then bind: what read() and check() share.
     *
     * @return array{tree:array<int,mixed>,sets:array<string,mixed>,slots:array<int,string>,pages:array<int,string>}
     * @throws Throwable
     */
    private static function compile(string $owner, string $text, ?string $install, string $where, string $installWhere, ?\Closure $rule): array
        {
        $tree = SheetParser::parse($text, $where);

        if ($rule !== null)
            {
            $rule($tree, $where);
            }

        return [
            'tree'  => $tree,
            'sets'  => self::datasets($owner, $tree, $install, $where, $installWhere),
            'slots' => SheetWalker::slots($tree),
            'pages' => SheetWalker::pages($tree),
        ];
        }

    /**
     * Every {data} block, bound against the columns install.cbs declares, so
     * a misspelled column fails the read rather than a draw.
     *
     * THE SAVED SET HOLDS THE TABLE SUFFIX, never the real name: the host's
     * table() gives that per query, so a changed prefix cannot go stale in a
     * saved file.
     *
     * @param  array<int,array<string,mixed>> $tree
     * @return array<string,array<string,mixed>>
     * @throws SheetError
     */
    private static function datasets(string $owner, array $tree, ?string $install, string $where, string $installWhere): array
        {
        $blocks  = $install === null ? [] : SheetParser::parse($install, $installWhere);
        $columns = SheetInstaller::columns($blocks, $installWhere);
        $sets    = [];

        foreach (SheetInstaller::verify($blocks, $tree, $where, false, $owner) as $entry)
            {
            $from = (string) $entry['from'];

            // ANOTHER PLUGIN'S TABLE (1.7.0) brings the columns it was checked
            // against; install.cbs does not hold it.
            $readable = isset($entry['columns']) ? (array) $entry['columns'] : SheetInstaller::readable($columns[$from]);

            $sets[(string) $entry['name']] = [
                'from'   => $from,
                'sql'    => (string) ($entry['query']['sql'] ?? ''),
                'params' => (array) ($entry['query']['params'] ?? []),
                'order'  => isset($entry['order'])
                    // A SITE'S OWN COLUMN MAY ORDER A SET (1.6.0), as verify() allowed.
                    ? SheetQuery::order((string) $entry['order'], $readable, $where, (int) $entry['line'],
                        array_keys($entry['summary'] ?? []))
                    : '',
                'index'  => $entry['index'] ?? null,
                'scope'  => $entry['load'] ?? null,
            ];

            // Its line, so a read that refuses it later can say where (1.7.0).
            if (SheetInstaller::qualified($from) !== null)
                {
                $sets[(string) $entry['name']]['line'] = (int) $entry['line'];
                }

            // A SUMMARY (M1 Part 7): SheetQuery::select() builds its select
            // list and GROUP BY from these; keyed() hands a one-row summary
            // over as that row.
            if (isset($entry['summary']))
                {
                $sets[(string) $entry['name']]['summary'] = $entry['summary'];
                $sets[(string) $entry['name']]['group']   = $entry['group'] ?? null;
                }
            }

        return $sets;
        }

    /**
     * Every set of a sheet that reads another plugin's table, asked about
     * again (1.7.0): refused at the set's line the moment the site no longer
     * lets $owner read that plugin, whether the tree was just parsed or came
     * off disk.
     *
     * @param  array<string,array<string,mixed>> $sets
     * @throws SheetError
     */
    private static function othersAllowed(string $owner, array $sets, string $where): void
        {
        foreach ($sets as $name => $set)
            {
            $other = SheetInstaller::qualified((string) ($set['from'] ?? ''));

            if ($other !== null && !SheetInstaller::mayRead($owner, $other[0]))
                {
                throw SheetInstaller::readRefusal($owner, $other[0], $other[1], (string) $name, (int) ($set['line'] ?? 0), $where);
                }
            }
        }

    // -----------------------------------------------------------------------
    // Fetching
    // -----------------------------------------------------------------------

    /**
     * Every {data} set of one sheet, for one draw.
     *
     * @param  array<string,mixed> $sheet
     * @param  array<string,mixed> $vars
     * @return array<string,array<mixed,array<string,mixed>>>
     */
    private function fetch(array $sheet, array $vars): array
        {
        $sets = [];

        foreach ($sheet['sets'] as $name => $set)
            {
            $sets[$name] = $this->rows($sheet['owner'], $set, $vars, $sheet['where']);
            }

        return $sets;
        }

    /**
     * One set, from this loader's cache or from the site's $select.
     *
     * KEYED ON THE WHOLE STATEMENT AND EVERY VALUE, the host's scope values
     * included, so different values are different keys and a stale row is
     * not a fault this can have. EMPTY RESULTS ARE CACHED TOO, and so is a
     * failure: written empty first, so a query that failed once is not asked
     * again on every draw.
     *
     * THE CACHE HOLDS THE ROWS AS THE SITE GAVE THEM, and each set is shaped
     * from them on every return (1.7.1, L830, BlueFusionMetrics M2 Part 3
     * step 3g): `index` is not part of the statement, so two sets with one
     * statement and different `index` share a key. Until 1.7.1 the cache held
     * the first set's shape, and the second read it: a set keyed by id read
     * as a list, so `set[$at.id]` was empty, and a lock written on it read as
     * open. Shaping costs no query.
     *
     * @param  array<string,mixed> $set
     * @param  array<string,mixed> $vars
     * @return array<mixed,array<string,mixed>>
     */
    private function rows(string $owner, array $set, array $vars, string $where): array
        {
        $from = (string) ($set['from'] ?? '');

        try
            {
            $query = SheetQuery::select($set, $owner, self::values((array) $set['params'], $vars));
            }
        catch (\Throwable $ex)
            {
            SheetWalker::hostFault($where, '{data} from `' . $from . '`: ' . $ex->getMessage());

            return [];
            }

        $key = self::rowKey($query['sql'], $query['params']);

        if (!array_key_exists($key, $this->rows))
            {
            $this->rows[$key] = [];
            $this->rows[$key] = $this->found($from, $query, $where);
            }

        return self::shaped($this->rows[$key], $set);
        }

    /**
     * The rows the site's $select gives for one statement, as a list, each
     * row's values single; [] when it fails or answers in the wrong shape
     * (each said as a host fault).
     *
     * @param  array{sql:string,params:array<int,mixed>} $query
     * @return array<int,array<string,mixed>>
     */
    private function found(string $from, array $query, string $where): array
        {
        try
            {
            ++$this->queries;

            $found = ($this->select)($query['sql'], $query['params']);
            }
        catch (\Throwable $ex)
            {
            SheetWalker::hostFault($where, '{data} from `' . $from . '`: the query failed (' . get_class($ex) . ': '
                . $ex->getMessage() . '), so the set is empty.');

            return [];
            }

        if (!is_array($found) || !array_is_list($found))
            {
            SheetWalker::hostFault($where, '{data} from `' . $from . '`: the site\'s select gave back '
                . get_debug_type($found) . ', not a list of rows, so the set is empty.');

            return [];
            }

        $rows = [];

        foreach ($found as $row)
            {
            if (!is_array($row))
                {
                SheetWalker::hostFault($where, '{data} from `' . $from . '`: a row came back as ' . get_debug_type($row)
                    . ', not a row, so it was left out.');

                continue;
                }

            foreach ($row as $column => $value)
                {
                if (!SheetWalker::single($value))
                    {
                    SheetWalker::hostFault($where, '{data} from `' . $from . '`: `' . $column . '` came back as '
                        . get_debug_type($value) . ', not a single value, so it was left out.');

                    unset($row[$column]);
                    }
                }

            $rows[] = $row;
            }

        return $rows;
        }

    /**
     * A set's shape, from the rows as the site gave them (1.7.1; see rows()).
     *
     * A SUMMARY WITH NO `group` IS HANDED OVER AS ITS ONE ROW (M1 Part 7),
     * so `stock.count` is a field read. The database always answers an
     * aggregate with no GROUP BY with one row; [] only if it did not.
     * Otherwise `index` keys the rows (keyed()), or they stay a list.
     *
     * @param  array<int,array<string,mixed>> $rows
     * @param  array<string,mixed>            $set
     * @return array<mixed,array<string,mixed>>|array<string,mixed>
     */
    private static function shaped(array $rows, array $set): array
        {
        return isset($set['summary']) && ($set['group'] ?? null) === null
            ? ($rows[0] ?? [])
            : self::keyed($rows, $set['index'] ?? null);
        }

    /**
     * `index <column>` keys the set by that column; without one it stays a
     * list. NOT CAST: `03-04` cast to int would key every day of March as 3.
     *
     * TWO COLUMNS (1.9.0): `index pupil, lesson` keys it `$out[$pupil][$lesson]
     * = $row`, by the same rule as one: a row whose value in either column is
     * empty (null), a yes/no or a fraction is left out, and neither value is
     * cast. Two rows with the same pair: the later in the set's order wins, as
     * two rows with the same value in one column always did, so `order id
     * index pupil, lesson` keeps the newest.
     *
     * THE KEPT ROW STANDS AT ITS OWN PLACE (1.13.0, L830's 3): the earlier
     * row's key is unset before the later is set, so a walk meets the kept
     * row where the set's `order` put it, not where its predecessor stood.
     * A read by key cannot tell; a walk can, now that one key on a
     * two-column set is walked (`placed[<shelf>]`). Both branches, so "the
     * set's order" means one thing. A site's own keyed() must do the same.
     *
     * @param  array<int,array<string,mixed>> $rows
     * @param  string|array<int,string>|null  $index
     * @return array<mixed,mixed>
     */
    private static function keyed(array $rows, $index): array
        {
        if ($index === null)
            {
            return $rows;
            }

        $out = [];

        if (is_array($index))
            {
            [$a, $b] = array_values($index);

            foreach ($rows as $row)
                {
                if (self::keys($row, $a) && self::keys($row, $b))
                    {
                    unset($out[$row[$a]][$row[$b]]);
                    $out[$row[$a]][$row[$b]] = $row;
                    }
                }

            return $out;
            }

        foreach ($rows as $row)
            {
            if (self::keys($row, $index))
                {
                unset($out[$row[$index]]);
                $out[$row[$index]] = $row;
                }
            }

        return $out;
        }

    /** Whether a row's value in $column can key a set (keyed()). */
    private static function keys(array $row, string $column): bool
        {
        return array_key_exists($column, $row) && $row[$column] !== null && !is_bool($row[$column]) && !is_float($row[$column]);
        }

    /**
     * The values the binder described, filled from this draw's variables.
     * A root the draw does not supply, or anything but a single value,
     * binds as null: the set is empty rather than wrong.
     *
     * @param  array<int,array<string,mixed>> $params
     * @param  array<string,mixed>            $vars
     * @return array<int,mixed>
     */
    private static function values(array $params, array $vars): array
        {
        $values = [];

        foreach ($params as $param)
            {
            if (($param['kind'] ?? '') === 'literal')
                {
                $values[] = $param['value'];
                continue;
                }

            $value = $vars[(string) ($param['root'] ?? '')] ?? null;

            foreach ((array) ($param['fields'] ?? []) as $field)
                {
                $value = is_array($value) ? ($value[$field] ?? null) : null;
                }

            $values[] = SheetWalker::single($value) ? $value : null;
            }

        return $values;
        }

    /** The statement and its values. A null is marked, so null and '' never share a key. */
    private static function rowKey(string $sql, array $values): string
        {
        $parts = [];

        foreach ($values as $value)
            {
            $parts[] = $value === null ? "\x00" : (is_bool($value) ? ($value ? "\x01T" : "\x01F") : (string) $value);
            }

        return $sql . "\x1e" . implode("\x1f", $parts);
        }

    // -----------------------------------------------------------------------
    // The saved tree
    // -----------------------------------------------------------------------

    /**
     * What the files look like now, as one printable string. The stat cache
     * is cleared first, so a job that writes a sheet and reads it again sees
     * the edit. Asking for the seal seals the registry, which is right: a
     * sheet is about to be read.
     */
    private static function stamp(string $sheetFile, ?string $installFile): string
        {
        $marks = [self::mark($sheetFile), $installFile === null ? 'none' : self::mark($installFile)];

        return self::CACHE_VERSION . '|' . SheetRegistry::seal() . '|'
            . substr(sha1($sheetFile . "\x00" . (string) $installFile), 0, 8) . '|' . implode('|', $marks);
        }

    /** mtime and size, or absent. */
    private static function mark(string $file): string
        {
        clearstatcache(true, $file);

        return is_file($file) ? filemtime($file) . ':' . filesize($file) : 'absent';
        }

    /**
     * A tree off disk, if there is one and it was made from these exact files.
     *
     * @return array{tree:array<int,mixed>,sets:array<string,mixed>,slots:array<int,string>,pages:array<int,string>}|null
     */
    private static function saved(string $file, string $stamp): ?array
        {
        if ($file === '' || !is_file($file))
            {
            return null;
            }

        // A FILE THIS CLASS WROTE, OR NOTHING: save() publishes by rename,
        // so no request meets a half-written one.
        $saved = require $file;

        if (!is_array($saved) || ($saved['stamp'] ?? '') !== $stamp)
            {
            return null;
            }

        foreach (['tree', 'sets', 'slots', 'pages'] as $part)
            {
            if (!is_array($saved[$part] ?? null))
                {
                return null;
                }
            }

        return [
            'tree'  => $saved['tree'],
            'sets'  => $saved['sets'],
            'slots' => $saved['slots'],
            'pages' => $saved['pages'],
        ];
        }

    /** Where (owner, where)'s tree is saved, or '' when nothing is saved. */
    private function savedFile(string $owner, string $where): string
        {
        if ($this->savedDir === '')
            {
            return '';
            }

        return $this->savedDir . DIRECTORY_SEPARATOR . $owner . DIRECTORY_SEPARATOR . substr(sha1($where), 0, 16) . '.php';
        }

    /**
     * Write the tree out as PHP, atomically, and tell OPcache.
     *
     * THE FILE'S COMMENT NAMES ONLY THE OWNER, which is held to a pattern.
     * $where is the site's label and could hold a line break or `?>`, either
     * of which would end a PHP comment and let the label become code; it goes
     * inside var_export, which quotes it.
     *
     * @param array<string,mixed> $saved
     */
    private function save(string $owner, string $where, string $file, string $stamp, array $saved): void
        {
        if ($file === '')
            {
            return;
            }

        $folder = dirname($file);

        if (!is_dir($folder) && !@mkdir($folder, 0775, true) && !is_dir($folder))
            {
            $this->cacheFailed[$owner][$where] = $folder . ' does not exist and could not be created.';

            return;
            }

        if (!is_writable($folder))
            {
            $this->cacheFailed[$owner][$where] = $folder . ' is not writable by the web server.';

            return;
            }

        self::guard($this->savedDir);

        $php = "<?php\n\n"
            . "// CodeBase Engine - a parsed sheet of `" . $owner . "`, saved by SheetLoader. GENERATED; DO NOT EDIT.\n"
            . "// Written again whenever the sheet it came from changes.\n\n"
            . 'return ' . var_export(['stamp' => $stamp, 'where' => $where] + $saved, true) . ";\n";

        $temporary = $file . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if (@file_put_contents($temporary, $php, LOCK_EX) !== strlen($php))
            {
            @unlink($temporary);
            $this->cacheFailed[$owner][$where] = 'the tree could not be written to ' . $folder . '.';

            return;
            }

        if (!@rename($temporary, $file))
            {
            @unlink($temporary);
            $this->cacheFailed[$owner][$where] = $file . ' could not be replaced.';

            return;
            }

        clearstatcache(true, $file);

        if (function_exists('opcache_invalidate'))
            {
            @opcache_invalidate($file, true);
            }
        }

    /**
     * A deny-all .htaccess at the top of the saved-tree folder, once.
     *
     * The folder should be outside the web root; this is for the site that
     * cannot put it there. Both spellings, each behind its own IfModule, so
     * neither Apache 2.2 nor 2.4 answers with a 500. Other servers need their
     * own rule; a host guide says so.
     */
    private static function guard(string $folder): void
        {
        $file = $folder . DIRECTORY_SEPARATOR . '.htaccess';

        if (is_file($file))
            {
            return;
            }

        @file_put_contents(
            $file,
            "# CodeBase Engine. Saved sheet trees; nothing here is servable.\n"
            . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n"
        );
        }

    // -----------------------------------------------------------------------
    // Small things
    // -----------------------------------------------------------------------

    private static function key(string $owner, string $where): string
        {
        return $owner . "\x00" . $where;
        }

    private static function badOwner(string $owner): string
        {
        return '`' . $owner . '` cannot own a sheet: lower-case letters, digits, _ and - only, starting with a letter,'
            . ' at most 64. It becomes part of a file name.';
        }

    /**
     * The rest of the engine, loaded on first use, from beside this file.
     * A site that never reads a sheet pays for this class only.
     */
    private static function engine(): void
        {
        if (self::$engine)
            {
            return;
            }

        self::$engine = true;

        foreach (['SheetShim', 'SheetError', 'SheetToken', 'SheetLexer', 'SheetExpression',
                  'SheetHost', 'SheetHostReads', 'SheetRegistry', 'SheetFilterCall', 'SheetFillCall',
                  'SheetMarkup', 'SheetParser', 'SheetQuery', 'SheetInstaller',
                  'SheetWalker', 'SheetActions'] as $class)
            {
            require_once __DIR__ . '/' . $class . '.php';
            }
        }
    }
