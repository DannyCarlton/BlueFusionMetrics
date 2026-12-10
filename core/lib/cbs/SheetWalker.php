<?php
/**
 * CodeBase Engine — the walker. A parsed sheet and a context in, a string out.
 *
 * Step five of six, and the last of them.
 *
 * ---------------------------------------------------------------------------
 * IT FETCHES NOTHING, AND THAT IS THE SHAPE OF THE WHOLE FILE
 * ---------------------------------------------------------------------------
 * A {data} block is not run here. The walker is handed datasets that somebody
 * else already fetched, and it renders. Three reasons, and the third is the one
 * that decided it:
 *
 *   - SheetQuery already owns the binding, and `load chapter|request|never` is
 *     per-request caching that needs Db and Plugins::table(). That is host
 *     wiring, and host wiring is not one of the six steps.
 *   - A walker that queries cannot be checked without a live database. A walker
 *     that does not can be checked exhaustively by a job that opens nothing,
 *     which is the property that let job 1300 check 54 things about the
 *     installer.
 *   - Every fault in this file is a fault about DATA — a missing row, a
 *     misspelled field, a set that is not a set. Mixing that with faults about
 *     CONNECTIONS would make the two indistinguishable in the one place where
 *     telling them apart matters: cbs-sheets.md's rule that an empty result is a
 *     fault and must surface, while a dead connection falls back.
 *
 * ---------------------------------------------------------------------------
 * A CONDITION HAS THREE ANSWERS, NOT TWO
 * ---------------------------------------------------------------------------
 * cbs-vocabulary.md §4, decided 2026-09-01: a comparison against a path that
 * resolves to nothing is UNANSWERABLE. It is what MySQL already does, and
 * matching it is what keeps the one-grammar promise true at render and not only
 * at parse — PHP answers the other way, so `null != 'Danny'` being true would
 * mean the same sheet text rendering in an {if} and filtering the row out of a
 * `where`.
 *
 * So test() returns true, false or null, and:
 *
 *     {if}       renders `then` on true, `else` on false, NEITHER on unknown
 *     {unless}   renders on false only
 *
 * THE {else} ARM NOT RENDERING ON UNKNOWN IS THE POINT, and it is easy to get
 * wrong by writing `if ($answer) … else …`. The decision says the block does not
 * render and neither does {if not …} of it; an {else} is the negation written in
 * the other place, so it must not render either. An unanswerable condition
 * produces NOTHING, which is the only outcome that cannot be reached by writing
 * the test the other way round.
 *
 * `and` and `or` still settle what they can. A plain false beside an `and` is
 * false whatever the missing side would have been.
 *
 * A BARE OPERAND IS NEVER UNKNOWN. `{if notes[$verse]}` is isset(), which is
 * why cbs-vocabulary.md §4 calls it the author's guard:
 *
 *     {if notes[$verse] and notes[$verse].author != "Danny"}
 *
 * ---------------------------------------------------------------------------
 * `first` AND `last` ARE NAMES THIS FILE SUPPLIES, AND THAT IS WHAT REPLACED
 * THE MARKERS
 * ---------------------------------------------------------------------------
 * The {first}/{last} marker production went on 2026-09-07 because nobody had
 * ever said what a standalone {first} PRINTS. The spelling that survives is
 * `{unless last}, {/unless}`, which is `last` as a bare operand — so an {each}
 * binds `first` and `last` into its own scope beside the loop variable, and they
 * resolve like any other name.
 *
 * That is also exactly why `{if last}` outside an {each} means nothing: no scope
 * supplied it, so it is a name that is not there, and under debug it says so.
 * One rule, where there used to be a production and an exception.
 *
 * A dataset called `last` is shadowed inside an {each}. Recorded rather than
 * guarded: renaming it is the author's, and refusing it would be a rule about a
 * word rather than about a scope.
 *
 * ---------------------------------------------------------------------------
 * LOUD IN TESTING, SILENT IN PRODUCTION — AND COLLECTING IS NOT SAYING
 * ---------------------------------------------------------------------------
 * Printing `notes[$verse].text` on a verse with no note is the NORMAL case; it
 * happens on 30,000 of the 31,102 verses, so it cannot be an error. But
 * `notes[$verse].txt` resolves to nothing on every verse of every chapter for
 * ever, and nothing would ever say so.
 *
 * Every such fault is COLLECTED, always, in memory, and reachable through
 * reports(). When the host's debug switch is on (SheetHost::debug(), read
 * through SheetRegistry) it is additionally raised as a warning, so it
 * reaches the log and the screen of an install that has asked for it. With debug
 * off nothing reaches the page and nothing reaches the log — which is the
 * decision — but a job can still ask what happened without turning debug on,
 * and that is worth more than the tidiness of collecting nothing.
 *
 * REPORTS ARE DEDUPED PER RENDER, by sheet, line and message. verse.before fires
 * 176 times on Psalm 119 and one typo would otherwise raise 176 identical
 * warnings, which is how a real fault gets scrolled past.
 *
 * NOTHING HERE THROWS. A fault at parse is an error an author reads; a fault at
 * render reaches a reader, and a study aid that can take the scripture down is
 * worse than no study aid. Every failure prints nothing and carries on.
 *
 * ---------------------------------------------------------------------------
 * ESCAPING, AND THE ONE EXCEPTION
 * ---------------------------------------------------------------------------
 * Output is escaped on the way out, always, by SheetMarkup::escape() — the
 * engine's own, since 2026-10-01; it used to be the host's e(). There is no
 * |raw. Two kinds of filter produce markup that is made harmless a different
 * way, and only those clear the flag:
 *
 *   |sanitize, the engine's, which rebuilds stored markup against
 *   SheetMarkup's allowlist for the slot;
 *
 *   a HOST filter registered as returning 'markup' — today only phpBible's
 *   |linkrefs — whose output is passed through that same sanitize() before
 *   it is used (condition b, 2026-10-01). A host filter can make markup, but
 *   never more than the slot allows.
 *
 * Escaping after sanitizing would print <i>word</i> as visible text and the
 * filter would have done nothing.
 *
 * A PART IS NOT PRINTED BY THE SHEET AT ALL (G4 step 7b, 2026-10-05). It is
 * markup the host's own code draws, placed with `{part <name>}`, and it goes
 * out as the host wrote it: neither escaped nor sanitized. Its safety is the
 * host's, as a PHP view's is. What keeps the guarantee above true for
 * everything else is that nothing a sheet writes can reach a part - see
 * part().
 *
 * ---------------------------------------------------------------------------
 * A HOST FILTER CANNOT TAKE THE PAGE DOWN
 * ---------------------------------------------------------------------------
 * |ref, |url and |linkrefs moved out of this file to phpBible on 2026-10-01,
 * because they call phpBible's own reference parser. The walker now calls
 * whatever the host registered, and "nothing here throws" must not depend on
 * that code being careful: a host filter that throws prints nothing, and its
 * message is reported like any other render fault (condition c).
 *
 * A TEXT FILTER AFTER A MARKUP ONE IS REFUSED AT PARSE, since 2026-10-02.
 * This paragraph used to call `{x|sanitize|upper}` a harmless edge. L830
 * found it was not (F2): |pad's `with`, |number's `group` and |day's format
 * take text the sheet writes, and after |sanitize their output was printed
 * as it stood — `{x|sanitize|pad 40 with "<script>…"}` printed the script.
 * The fault predates the registry; 4a widened it to every host text filter.
 * Danny chose both fixes: the parser refuses the order, and printed() runs
 * every markup value through sanitize() once more as its last step. The
 * second pass cannot change correct output, because sanitize() is stable
 * since 2026-10-01; it is there for the day a filter gets it wrong.
 */

declare(strict_types=1);

namespace CodeBaseEngine;

require_once __DIR__ . '/SheetRegistry.php';
require_once __DIR__ . '/SheetFilterCall.php';
require_once __DIR__ . '/SheetShim.php';

final class SheetWalker
    {
    /** Elements that never hold anything, for the {each} scope's own names. */
    private const LOOP_NAMES = ['first', 'last'];

    /*
     * A SEVENTH ENGINE FILTER LEFT IN CBE1 PART 6 (L830, 2026-10-27; Q4 A).
     * It formatted phpBible's year-less devotional day, and its letter table
     * and formatter went to phpBible's host file with it, unchanged (the code
     * is in the CHANGELOG). A host filter that refuses a value throws, and
     * hostFilter() reports the message at the sheet and line exactly as this
     * walker used to, so nothing on a page changes.
     */

    /** @var array<int,string> every fault this process has collected */
    private static array $reports = [];

    /**
     * Faults that are the HOST'S, not the sheet author's (G4 step 5).
     *
     * A page promised a variable or a set and the host did not hand it over,
     * or handed over a row that is not a row. That is a bug in the host's
     * wiring, and the sheet's author can do nothing about it, so it is kept
     * apart from reports() (L830's E4 condition 2, approved 2026-10-05, applied
     * to {page} from the start). Raised under the host's debug switch the same
     * way, or a host bug would be silent on a development site too.
     *
     * @var array<int,string>
     */
    private static array $hostFaults = [];

    /** @var array<string,mixed> the variables the host registered for this slot, by name */
    private array $vars;

    /** @var array<int,array<string,mixed>> name scopes, innermost last */
    private array $scopes;

    private string $slot;

    /** A {page}'s markup category; '' in a slot, where the slot decides. */
    private string $category = '';

    /*
     * WHAT A PART IS HANDED (G4 step 7b). Set by page() only; a slot has no
     * parts. These are the HOST'S values as it gave them, unfiltered: a part
     * is host code drawing host data (L830, 2026-10-05 15:18). The sheet
     * never reads them - it reads $vars and the filtered sets in $scopes.
     */

    /** The page kind being drawn, which a part is told as `$at`; '' in a slot. */
    private string $kind = '';

    /** @var array<string,mixed> the values the host handed to page(), before the kind's list */
    private array $hostVars = [];

    /** @var array<string,array<int,array<string,mixed>>> host set => its rows as the host gave them, in the walked order */
    private array $hostSets = [];

    /** @var array<int,array{set:string,row:array<string,mixed>}> the host rows being walked, innermost last */
    private array $rows = [];

    /**
     * @var array<string,string> the sheet's {data} sets on this page: name => the table suffix it reads
     *      (M1 Part 15), for the row a `beside` form sits beside
     */
    private array $dataFrom = [];

    /** @var array<int,array{set:string,row:mixed}> the {data} rows being walked, innermost last (M1 Part 15) */
    private array $dataRows = [];

    /** @var array<string,int> part name => placements drawn so far in this draw */
    private array $placed = [];

    /** @var array<string,int> slot name => placements fired so far in this draw (1.11.0) */
    private array $fired = [];

    /**
     * @var array<string,array{from:array<int,string>,to:array<int,string>}>
     *      set name => its `anchor` (1.12.0, G2), from the sheet's {data} blocks
     */
    private array $anchors = [];

    /**
     * @var array<string,true> the sheet's {data} sets indexed by two columns (1.13.0), by name: one key on
     *      one is the list of its rows with that first value
     */
    private array $pairs = [];

    /** @var array<string,array<string,mixed>> the sheet's {data} sets on this page: name => attrs (1.13.0, walksDataSet()) */
    private array $dataAttrs = [];

    private string $where;

    /** @var array<int,string> */
    private array $out = [];

    /** @var array<string,true> faults already reported in this render */
    private array $said = [];

    /**
     * @param array<string,mixed> $vars
     * @param array<string,mixed> $sets
     */
    private function __construct(string $slot, array $vars, array $sets, string $where)
        {
        $this->slot   = $slot;
        $this->vars   = $vars;
        $this->scopes = [$sets];
        $this->where  = $where;
        }

    /**
     * Render every {on} block bound to this slot, in document order.
     *
     * MORE THAN ONE {on} FOR ONE SLOT IS LEGAL and they concatenate. The parser
     * accepts it and there is no reason here to refuse it: an author splitting
     * two unrelated things into two blocks has written the sheet more clearly,
     * not less.
     *
     * @param  array<int,array<string,mixed>> $tree   from SheetParser::parse()
     * @param  array<string,mixed>            $vars   context variables, by name without the $
     * @param  array<string,mixed>            $sets   datasets, already fetched
     * @param  string                         $where  how to name this sheet in a report
     */
    public static function render(array $tree, string $slot, array $vars = [], array $sets = [], string $where = 'sheet'): string
        {
        $walker = new self($slot, $vars, $sets, $where);
        $walker->anchors($tree, []);

        foreach ($tree as $block)
            {
            if (($block['kind'] ?? '') === 'on' && ($block['slot'] ?? '') === $slot && $walker->addressesAllowed($block))
                {
                $walker->body($block['body'] ?? []);
                }
            }

        return implode('', $walker->out);
        }

    /**
     * Whether the host accepts every written address in a block (M1 P1-Q3 A,
     * Danny 2026-10-21).
     *
     * ASKED AT DRAW TIME, NOT WHEN THE SHEET IS READ. A read sheet is saved
     * and reused until its file changes; the sites a host accepts are the
     * host's to change (BlueFusionMetrics: the Owner's list). So the parser
     * only lists the addresses, and the host's current answer is asked here.
     * One refused, and the block prints nothing: the report names the line.
     *
     * @param array<string,mixed> $block
     */
    private function addressesAllowed(array $block): bool
        {
        foreach ($block['addresses'] ?? [] as $address)
            {
            $url = (string) ($address['url'] ?? '');

            if ($this->allowAddress($url, (string) ($address['attribute'] ?? 'href')) === null)
                {
                $this->report(
                    (int) ($address['line'] ?? 0),
                    'the written address `' . $url . '` is not one this site allows, so this block printed nothing.'
                );

                return false;
                }
            }

        return true;
        }

    /**
     * An address as the host accepts it, or null.
     *
     * The engine's floor first (a javascript: or data: address is never
     * printed, whatever the host says), then the host, then the floor again
     * on what the host gave back. No host is null: the host decides which
     * addresses a sheet may reach, and without one nothing may be printed.
     */
    private function allowAddress(string $url, string $attribute): ?string
        {
        if (SheetMarkup::refusedAddress($url) !== null || !SheetRegistry::hasHost())
            {
            return null;
            }

        try
            {
            $got = SheetRegistry::service()->address($url, $attribute);
            }
        catch (\Throwable $ex)
            {
            self::hostFault($this->where, 'The host\'s address check failed on `' . $url . '` (' . get_class($ex) . ': '
                . $ex->getMessage() . '), so it was not printed.');

            return null;
            }

        return is_string($got) && SheetMarkup::refusedAddress($got) === null ? $got : null;
        }

    /**
     * Draw a page of one kind from the sheet's `{page <kind>}`, or null when
     * the sheet draws no such page, so the host can fall back.
     *
     * ---------------------------------------------------------------------------
     * G4 STEP 5, 2026-10-05. WHAT THE HOST HANDS OVER IS FILTERED ON THE WAY IN
     * ---------------------------------------------------------------------------
     * A host builds its rows and values from whatever it has in hand. What the
     * kind was REGISTERED with is what a sheet may read of them, so:
     *
     *   VARIABLES ARE THE KIND'S LIST. One the kind does not list is dropped,
     *   not passed through (L830's E4 condition 1).
     *
     *   SETS ARE THE KIND'S SETS, AND A ROW IS ITS DECLARED COLUMNS. A set the
     *   kind does not declare is dropped. Of each row, only declared columns
     *   holding single values are kept (L830's condition a, the render guard
     *   for sets as the registered field list is for variables).
     *
     *   EACH SET IS RENUMBERED AS A LIST. Its keys are whatever array the host
     *   built, and nothing declares them (L830, 2026-10-05 13:54); the parser
     *   refuses `[ ]` on a host set for the same reason.
     *
     *   A PROMISED VALUE THE HOST DID NOT SUPPLY IS A HOST FAULT, collected in
     *   hostFaults() and not reports() (E4 condition 2). A missing set renders
     *   as empty.
     *
     * The two E4 conditions apply here from the start, before slots get them,
     * because a new entry point has no old callers to keep working.
     *
     * A PART IS HANDED WHAT THE HOST GAVE, NOT WHAT WAS KEPT (G4 step 7b): the
     * values before the kind's list, and for a row part the row before its
     * columns were filtered. Those lists keep data from the sheet; a part is
     * host code. See part().
     *
     * $dataSets are the sheet's own {data} sets, already fetched. The parser
     * refuses a {data} name equal to a host set, so the two cannot collide;
     * if a tree from before that rule somehow arrives, the host's set wins.
     *
     * @param  array<int,array<string,mixed>> $tree      from SheetParser::parse()
     * @param  array<string,mixed>            $vars      by name without the $
     * @param  array<string,mixed>            $hostSets  set name => rows
     * @param  array<string,mixed>            $dataSets  the sheet's {data} sets
     */
    public static function page(array $tree, string $kind, array $vars = [], array $hostSets = [],
        array $dataSets = [], string $where = 'sheet'): ?string
        {
        $block = null;

        foreach ($tree as $candidate)
            {
            if (($candidate['kind'] ?? '') === 'page' && ($candidate['page'] ?? '') === $kind)
                {
                $block = $candidate;
                break;
                }
            }

        if ($block === null)
            {
            return null;
            }

        $spec = SheetRegistry::pageSpec($kind);

        if ($spec === null)
            {
            self::hostFault($where, '{page ' . $kind . '} was asked for, and the host has registered no page kind'
                . ' of that name, so nothing was drawn.');

            return null;
            }

        $kept = [];

        foreach ($spec['variables'] as $name)
            {
            if (array_key_exists($name, $vars))
                {
                $kept[$name] = $vars[$name];
                }
            else
                {
                self::hostFault($where, '{page ' . $kind . '} is drawn with `$' . $name
                    . '`, and the host did not supply it.');
                }
            }

        $sets = $dataSets;
        $raw  = [];

        foreach ($spec['sets'] as $name => $columns)
            {
            $sets[$name] = self::hostRows($where, $kind, $name, $columns, $hostSets);
            $raw[$name]  = self::rawRows($name, $hostSets);
            }

        $walker           = new self('', $kept, $sets, $where);
        $walker->category = $spec['markup'];
        $walker->kind     = $kind;
        $walker->hostVars = $vars;
        $walker->hostSets = $raw;

        // THE SHEET'S {data} SETS, BY THE TABLE EACH READS (M1 Part 15), for
        // a part placed beside one of their rows. A host set of the same name
        // wins, as above, so it is not one.
        foreach ($tree as $candidate)
            {
            if (($candidate['kind'] ?? '') === 'data' && !isset($spec['sets'][(string) ($candidate['name'] ?? '')]))
                {
                $walker->dataFrom[(string) $candidate['name']]  = (string) ($candidate['attrs']['from'] ?? '');
                $walker->dataAttrs[(string) $candidate['name']] = (array) ($candidate['attrs'] ?? []);
                }
            }

        $walker->anchors($tree, (array) ($spec['sets'] ?? []));

        // A REFUSED WRITTEN ADDRESS (M1 P1-Q3) draws no page, and null lets
        // the host fall back to its own, as for a sheet with no such page.
        if (!$walker->addressesAllowed($block))
            {
            return null;
            }

        $walker->body($block['body'] ?? []);

        return implode('', $walker->out);
        }

    /**
     * Every `{behavior}` of a parsed sheet, in sheet order (M1 Part 15): the
     * engine's verbs and a site's alike, each as ['verb' => ..., 'fields' =>
     * [...], 'line' => N], the fields as the parser read them.
     *
     * THE ENGINE PERFORMS NONE OF THEM. This hands them to the site, which
     * decides what each does and whether its fields fit the page it is on -
     * a class no element writes, an action the page does not place.
     *
     * @param  array<int,array<string,mixed>> $tree from SheetParser::parse()
     * @return array<int,array{verb:string,fields:array<string,mixed>,line:int}>
     */
    public static function behaviors(array $tree): array
        {
        $out = [];

        foreach ($tree as $block)
            {
            if (($block['kind'] ?? '') === 'behavior')
                {
                $out[] = [
                    'verb'   => (string) $block['verb'],
                    'fields' => (array) ($block['fields'] ?? []),
                    'line'   => (int) ($block['line'] ?? 0),
                ];
                }
            }

        return $out;
        }

    /**
     * The page kinds a sheet draws, so a host can tell which pages it offers.
     *
     * @param  array<int,array<string,mixed>> $tree
     * @return array<int,string>
     */
    public static function pages(array $tree): array
        {
        $kinds = [];

        foreach ($tree as $block)
            {
            if (($block['kind'] ?? '') === 'page' && !in_array($block['page'], $kinds, true))
                {
                $kinds[] = (string) $block['page'];
                }
            }

        return $kinds;
        }

    /** Every fault collected since the last forget(). */
    public static function reports(): array
        {
        return self::$reports;
        }

    /**
     * Every HOST fault collected since the last forget(). See $hostFaults.
     *
     * @return array<int,string>
     */
    public static function hostFaults(): array
        {
        return self::$hostFaults;
        }

    /** Drop the collected faults, both kinds. For a job between cases, and for admin. */
    public static function forget(): void
        {
        self::$reports    = [];
        self::$hostFaults = [];
        }

    /**
     * One host set as the kind declared it: a list of rows, each holding only
     * its declared columns with single values.
     *
     * @param  array<int,string>   $columns
     * @param  array<string,mixed> $hostSets
     * @return array<int,array<string,mixed>>
     */
    private static function hostRows(string $where, string $kind, string $name, array $columns, array $hostSets): array
        {
        if (!array_key_exists($name, $hostSets))
            {
            self::hostFault($where, '{page ' . $kind . '} supplies the set `' . $name
                . '`, and the host did not hand it over, so it is empty.');

            return [];
            }

        if (!is_array($hostSets[$name]))
            {
            self::hostFault($where, 'The host handed over `' . $name . '` for {page ' . $kind . '} as '
                . get_debug_type($hostSets[$name]) . ', not a list of rows, so it is empty.');

            return [];
            }

        $rows = [];

        foreach ($hostSets[$name] as $row)
            {
            if (!is_array($row))
                {
                self::hostFault($where, 'The host handed over a row of `' . $name . '` for {page ' . $kind
                    . '} that is ' . get_debug_type($row) . ', not a row, so it was left out.');

                continue;
                }

            $kept = [];

            foreach ($columns as $column)
                {
                if (!array_key_exists($column, $row))
                    {
                    continue;
                    }

                if (self::single($row[$column]))
                    {
                    $kept[$column] = $row[$column];
                    }
                else
                    {
                    self::hostFault($where, 'The host handed over `' . $name . '.' . $column . '` for {page ' . $kind
                        . '} as ' . get_debug_type($row[$column]) . ', not a single value, so it was left out.');
                    }
                }

            $rows[] = $kept;
            }

        return $rows;
        }

    /**
     * One host set's rows exactly as the host gave them, for its row parts.
     *
     * IN STEP WITH hostRows(): the same rows are left out (anything that is not
     * a row), and none are added, so position N here is the row hostRows()
     * kept at position N. hostRows() has already reported every fault.
     *
     * @param  array<string,mixed> $hostSets
     * @return array<int,array<string,mixed>>
     */
    private static function rawRows(string $name, array $hostSets): array
        {
        if (!isset($hostSets[$name]) || !is_array($hostSets[$name]))
            {
            return [];
            }

        return array_values(array_filter($hostSets[$name], 'is_array'));
        }

    /**
     * A host fault: collected always, deduped, raised only under debug.
     *
     * PUBLIC SINCE 2026-10-21 (M1 Part 1), so Sheets::rows() can report a
     * query the host's table() or scope() refused in the same list, instead
     * of an empty set nobody hears about.
     */
    public static function hostFault(string $where, string $message): void
        {
        $text = $where . ': ' . $message;

        if (in_array($text, self::$hostFaults, true))
            {
            return;
            }

        self::$hostFaults[] = $text;

        if (SheetRegistry::debug())
            {
            // `CBS:` first, as a sheet fault's is, so a host that already
            // routes the engine's warnings routes these with them.
            trigger_error('CBS: host: ' . $text, E_USER_WARNING);
            }
        }

    /**
     * Markup made safe for wherever this walker is printing: a {page}'s
     * category, or the slot.
     *
     * DATA ON A `page` KIND CLEANS TO `flow` (L830, 2026-10-05). `page` adds
     * <article>, <header>, <nav>, <h1> and the rest for the theme author's own
     * literals - the structure of the page. Stored markup is content inside
     * that structure: allowed `page`, a note could add a second <h1> or a
     * <nav> that looks like the site's own navigation.
     */
    private function clean(string $markup): string
        {
        if ($this->category === '')
            {
            return SheetMarkup::sanitize($markup, $this->slot);
            }

        return SheetMarkup::sanitizeFor(
            $markup,
            in_array($this->category, SheetMarkup::pageOnly(), true) ? 'flow' : $this->category
        );
        }

    /**
     * A single value: null, or a scalar. Nothing else may be printed or bound.
     *
     * L830, 2026-10-05: "single" was tested as "not an array", so an object
     * passed. Printing one either throws from (string) - breaking "nothing
     * here throws" - or prints its __toString(), which no registered field
     * list ever saw. Used by hostRows(), variable() and Sheets::values().
     *
     * @param mixed $value
     */
    public static function single($value): bool
        {
        return $value === null || is_scalar($value);
        }

    /**
     * The slots a sheet binds, so the Plugins screen can report a slot no theme
     * fires before anything renders.
     *
     * @param  array<int,array<string,mixed>> $tree
     * @return array<int,string>
     */
    public static function slots(array $tree): array
        {
        $slots = [];

        foreach ($tree as $block)
            {
            if (($block['kind'] ?? '') === 'on' && !in_array($block['slot'], $slots, true))
                {
                $slots[] = (string) $block['slot'];
                }
            }

        return $slots;
        }

    /** @param array<int,array<string,mixed>> $nodes */
    private function body(array $nodes): void
        {
        foreach ($nodes as $node)
            {
            switch ($node['kind'] ?? '')
                {
                case 'text':
                    $this->out[] = (string) $node['value'];
                    break;

                case 'print':
                    $this->out[] = $this->printed($node);
                    break;

                case 'if':
                    $answer = $this->test($node['test'], (int) $node['line']);

                    if ($answer === true)
                        {
                        $this->body($node['then'] ?? []);
                        }
                    elseif ($answer === false)
                        {
                        $this->body($node['else'] ?? []);
                        }

                    break;

                case 'unless':
                    if ($this->test($node['test'], (int) $node['line']) === false)
                        {
                        $this->body($node['body'] ?? []);
                        }

                    break;

                case 'each':
                    $this->each($node);
                    break;

                case 'part':
                    $this->part($node);
                    break;

                case 'slot':
                    $this->slot($node);
                    break;
                }
            }
        }

    /**
     * `{part <name>}` — the host's callable, drawn here, its string printed as
     * it stands. G4 step 7b.
     *
     * NOT ESCAPED AND NOT SANITIZED, and with a fired {slot} (1.11.0, slot()
     * below) the only output in the engine that is neither. It is the host's markup, as a PHP view's is: escaping it would
     * print a form as text, and sanitize() would strip what the host needs
     * (phpBible's data-s). Nothing the sheet writes reaches the callable, so a
     * sheet cannot steer what is printed here (L830's points 1 and 2).
     *
     * IT CANNOT TAKE THE PAGE DOWN EITHER: a throw, or anything but a string,
     * prints nothing and is a host fault (point 4) - the host's bug, which the
     * sheet's author can do nothing about.
     *
     * The occurrence counts every placement drawn, failed ones included, so a
     * part's ids do not shift because an earlier placement threw.
     *
     * @param array<string,mixed> $node
     */
    private function part(array $node): void
        {
        $name = (string) ($node['name'] ?? '');
        $call = SheetRegistry::partCall($name);
        $at   = '{page ' . $this->kind . '}';

        if ($this->kind === '' || $call === null)
            {
            self::hostFault($this->where, 'The part `' . $name . '` was placed where the host has nothing to draw it with'
                . ($this->kind === '' ? ' (outside a page)' : ', on ' . $at) . ', so it printed nothing.');

            return;
            }

        $row = null;
        $set = $node['row'] ?? null;

        if (is_string($set))
            {
            $row = $this->hostRow($set);

            if ($row === null)
                {
                self::hostFault($this->where, 'The part `' . $name . '` on ' . $at . ' is drawn for a row of `' . $set
                    . '`, and no row of it was being walked, so it printed nothing.');

                return;
                }
            }

        // THE ROW A PART THAT TAKES AN ACTION SITS BESIDE (M1 Part 15): the
        // innermost walk over the {data} set the parser named in `within`.
        // None found for a part that has `within` means the parser and the
        // walker disagree; a form must not be drawn for no row, or the wrong
        // one, so it prints nothing.
        $beside = null;

        if (isset($node['action'], $node['within']))
            {
            $within = (string) $node['within'];

            for ($i = count($this->dataRows) - 1; $i >= 0; --$i)
                {
                if ($this->dataRows[$i]['set'] === $within)
                    {
                    $beside = ['set' => $within, 'from' => $this->dataFrom[$within] ?? '', 'row' => $this->dataRows[$i]['row']];
                    break;
                    }
                }

            if ($beside === null)
                {
                self::hostFault($this->where, 'The part `' . $name . '` on ' . $at . ' sits beside a row of `' . $within
                    . '`, and no row of it was being walked, so it printed nothing.');

                return;
                }
            }

        $this->placed[$name] = ($this->placed[$name] ?? 0) + 1;

        try
            {
            // A PART THAT TAKES AN ACTION (M1 Part 8) is told which, as a
            // fifth argument, and since 1.5.0 the {data} row it sits beside,
            // or null, as a sixth (M1 Part 15). One that takes nothing is
            // called with four, as before 1.2.0, so no existing part sees a
            // change.
            $html = isset($node['action'])
                ? $call($this->kind, $row, $this->hostVars, $this->placed[$name], (string) $node['action'], $beside)
                : $call($this->kind, $row, $this->hostVars, $this->placed[$name]);
            }
        catch (\Throwable $ex)
            {
            self::hostFault($this->where, 'The part `' . $name . '` on ' . $at . ' failed (' . get_class($ex) . ': '
                . $ex->getMessage() . '), so it printed nothing.');

            return;
            }

        if (!is_string($html))
            {
            self::hostFault($this->where, 'The part `' . $name . '` on ' . $at . ' gave back ' . get_debug_type($html)
                . ', not a string of markup, so it printed nothing.');

            return;
            }

        $this->out[] = $html;
        }

    /**
     * `{slot <name>}` — the host fires the slot, and what it returns is
     * printed as it stands. 1.11.0, G4 7c.
     *
     * AS A PART IS, AND FOR THE SAME REASONS: what plugin sheets add was
     * walked and cleaned for the slot's category by the host before it comes
     * back (SheetRegistry::fireSlots()), and what else the host prints there
     * is its own code. A missing callable, a throw, or anything but a string
     * prints nothing and is a host fault: a broken plugin never takes the
     * page down. The occurrence counts failed placements too, as a part's.
     *
     * @param array<string,mixed> $node
     */
    private function slot(array $node): void
        {
        $name = (string) ($node['slot'] ?? '');
        $fire = SheetRegistry::slotFire();
        $at   = '{page ' . $this->kind . '}';

        if ($this->kind === '' || $fire === null)
            {
            self::hostFault($this->where, 'The slot `' . $name . '` was placed where the host fires no slots'
                . ($this->kind === '' ? ' (outside a page)' : ', on ' . $at) . ', so nothing was added there.');

            return;
            }

        $row = null;
        $set = $node['row'] ?? null;

        if (is_string($set))
            {
            $row = $this->hostRow($set);

            if ($row === null)
                {
                self::hostFault($this->where, 'The slot `' . $name . '` on ' . $at . ' is fired for a row of `' . $set
                    . '`, and no row of it was being walked, so nothing was added there.');

                return;
                }
            }

        $this->fired[$name] = ($this->fired[$name] ?? 0) + 1;

        try
            {
            $html = $fire($name, $this->kind, $row, $this->hostVars, $this->fired[$name]);
            }
        catch (\Throwable $ex)
            {
            self::hostFault($this->where, 'The slot `' . $name . '` on ' . $at . ' failed (' . get_class($ex) . ': '
                . $ex->getMessage() . '), so nothing was added there.');

            return;
            }

        if (!is_string($html))
            {
            self::hostFault($this->where, 'The slot `' . $name . '` on ' . $at . ' gave back ' . get_debug_type($html)
                . ', not a string of markup, so nothing was added there.');

            return;
            }

        $this->out[] = $html;
        }

    /**
     * The row of a host set being walked, innermost walk first, as the host
     * gave it; null when no walk over that set encloses this point.
     *
     * @return array<string,mixed>|null
     */
    private function hostRow(string $set): ?array
        {
        for ($at = count($this->rows) - 1; $at >= 0; --$at)
            {
            if ($this->rows[$at]['set'] === $set)
                {
                return $this->rows[$at]['row'];
                }
            }

        return null;
        }

    /**
     * The host set an {each} walks, or null when it walks anything else.
     *
     * The parser's rule, read again here: a bare name with no steps, that a
     * page's host set has and no enclosing loop has taken. A loop named after
     * a set shadows it, as named() does. Were the two ever to disagree, a row
     * part would find no row and say so; it could not be handed another
     * set's row.
     *
     * @param array<string,mixed> $in
     */
    private function walksHostSet(array $in): ?string
        {
        if (($in['kind'] ?? '') !== 'name' || ($in['steps'] ?? []) !== [])
            {
            return null;
            }

        $name = (string) $in['name'];

        if (!isset($this->hostSets[$name]))
            {
            return null;
            }

        for ($at = count($this->scopes) - 1; $at >= 1; --$at)
            {
            if (array_key_exists($name, $this->scopes[$at]))
                {
                return null;
                }
            }

        return $name;
        }

    /**
     * The {data} set an {each} walks, or null when it walks anything else (M1
     * Part 15): one of this page's {data} sets, by its own name, that no
     * enclosing loop has taken, walked whole or (1.13.0) by one key on a
     * two-column set or by an anchored key. The parser's `within` is the same
     * rule (SheetParser::dataWalk()); dataWalk() below is its copy, kept here
     * so a site that loads only the walker can draw a saved tree.
     *
     * @param array<string,mixed> $in
     */
    private function walksDataSet(array $in): ?string
        {
        if (($in['kind'] ?? '') !== 'name')
            {
            return null;
            }

        $name = (string) $in['name'];

        if (!isset($this->dataFrom[$name]) || !self::dataWalk((array) ($in['steps'] ?? []), $this->dataAttrs[$name] ?? []))
            {
            return null;
            }

        for ($at = count($this->scopes) - 1; $at >= 1; --$at)
            {
            if (array_key_exists($name, $this->scopes[$at]))
                {
                return null;
                }
            }

        return $name;
        }

    /**
     * SheetParser::dataWalk(), word for word: no steps, or one key step that
     * is one key on a two-column set or the key(s) of an anchored set. 3240
     * holds the two to the same answers.
     *
     * @param array<int,array<string,mixed>> $steps
     * @param array<string,mixed>            $attrs
     */
    private static function dataWalk(array $steps, array $attrs): bool
        {
        if ($steps === [])
            {
            return true;
            }

        if (count($steps) !== 1 || ($steps[0]['step'] ?? '') !== 'index')
            {
            return false;
            }

        if (isset($attrs['anchor']))
            {
            return true;
            }

        return isset($attrs['index']) && is_array($attrs['index']) && !isset($steps[0]['keys']);
        }

    /**
     * `{each ref in refs}` — and the scope it pushes is what `{unless last}`
     * reads.
     *
     * An EMPTY SET RUNS ZERO TIMES AND SAYS NOTHING; that is the normal case and
     * it is what PHP's foreach does. Something that is not a collection at all
     * COMPLAINS, which is also what PHP does, and matching both means an
     * author's instinct is right.
     *
     * An indexed set yields its VALUES, as PHP does over a keyed array. A
     * dataset with `index verse` is keyed by verse, and `{each n in notes}`
     * over it walks the notes rather than the verse numbers.
     *
     * @param array<string,mixed> $node
     */
    private function each(array $node): void
        {
        $line = (int) $node['line'];

        [$found, $set] = $this->resolve($node['in']);

        if (!$found)
            {
            $this->report($line, 'there is nothing called `' . $this->pathText($node['in']) . '` to walk over.');

            return;
            }

        if (!is_array($set))
            {
            $this->report(
                $line,
                '`' . $this->pathText($node['in']) . '` is a single value, not a collection, so an {each} has'
                    . ' nothing to walk over.'
            );

            return;
            }

        $rows  = array_values($set);
        $total = count($rows);

        // A WALK OVER A HOST SET keeps the host's own row beside the filtered
        // one, for a row part (G4 step 7b). Decided before the loop scope is
        // pushed, which is what the parser saw too.
        $host = $this->walksHostSet($node['in']);

        // A WALK OVER ONE OF THE SHEET'S {data} SETS keeps the row it is on,
        // for a part that takes an action (M1 Part 15). The same rule as the
        // parser's `within`, decided before the loop scope is pushed.
        $data = $host === null ? $this->walksDataSet($node['in']) : null;

        foreach ($rows as $at => $row)
            {
            $this->scopes[] = [
                (string) $node['as'] => $row,
                'first'              => $at === 0,
                'last'               => $at === $total - 1,
            ];

            if ($host !== null)
                {
                $this->rows[] = ['set' => $host, 'row' => $this->hostSets[$host][$at] ?? []];
                }

            if ($data !== null)
                {
                $this->dataRows[] = ['set' => $data, 'row' => $row];
                }

            $this->body($node['body'] ?? []);

            if ($data !== null)
                {
                array_pop($this->dataRows);
                }

            if ($host !== null)
                {
                array_pop($this->rows);
                }

            array_pop($this->scopes);
            }
        }

    /**
     * `{path|filter|filter}` — resolved, filtered, and escaped unless a filter
     * has already made it harmless another way.
     *
     * A MISSING VALUE PRINTS NOTHING AND THE FILTERS DO NOT RUN. Handing `null`
     * to |pad would print "0000" on 30,000 verses, which is a value the data
     * does not hold appearing on the page as though it did.
     *
     * @param array<string,mixed> $node
     */
    private function printed(array $node): string
        {
        $line          = (int) $node['line'];
        [$found, $value] = $this->resolve($node['path']);

        if (!$found)
            {
            $this->report($line, '`' . $this->pathText($node['path']) . '` is not there, so nothing was printed.');

            return '';
            }

        if (is_array($value))
            {
            $this->report(
                $line,
                '`' . $this->pathText($node['path']) . '` is a collection, and a collection has no printed form.'
                    . ' Name a field of it, or walk it with an {each}.'
            );

            return '';
            }

        $markup = false;

        foreach ($node['filters'] ?? [] as $filter)
            {
            [$kept, $value, $markup] = $this->filter($filter, $value, $markup, $line);

            if (!$kept)
                {
                return '';
                }
            }

        // A WHOLE href OR src IS THE HOST'S TO ACCEPT (M1 P1-Q2 A, Danny
        // 2026-10-21; L830's probe P7). The parser marks the print; its value,
        // after its filters, goes through the floor and the host, and a
        // refused one prints nothing. The parser refuses a markup filter
        // inside a tag, so a marked print is text; markup here prints nothing.
        if (isset($node['address']))
            {
            $address = $markup ? null : $this->allowAddress((string) $value, (string) $node['address']);

            if ($address === null)
                {
                $this->report($line, '`' . $this->pathText($node['path']) . '` gave the address `' . (string) $value
                    . '`, which is not one this site allows, so nothing was printed.');

                return '';
                }

            return SheetMarkup::escape($address);
            }

        // THE LAST STEP IS A GUARD, NOT A CHOICE (F2-B, 2026-10-02): markup
        // is re-cleaned for the slot whatever made it, so the escaping
        // guarantee never rests on one filter having been right.
        return $markup ? $this->clean((string) $value) : SheetMarkup::escape($value);
        }

    /**
     * One filter.
     *
     * @param  array<string,mixed> $filter name, arg, options
     * @return array{0:bool,1:mixed,2:bool} kept, value, is-markup
     */
    private function filter(array $filter, $value, bool $markup, int $line): array
        {
        $name    = (string) $filter['name'];
        $arg     = $filter['arg'] ?? null;
        $options = $filter['options'] ?? [];

        switch ($name)
            {
            case 'upper':
                return [true, self::case((string) $value, true), $markup];

            case 'lower':
                return [true, self::case((string) $value, false), $markup];

            case 'trim':
                return [true, trim((string) $value), $markup];

            case 'pad':
                // BYTES, NOT CHARACTERS, and that is right for what it is for:
                // a Strong's number padded to four. A multi-byte fill on a
                // multi-byte value would be an author padding display text to a
                // column width, which no site in the survey does.
                $fill = (string) ($options['with'] ?? '0');

                // The parser refuses `with ""` (RULES 7). This is for a tree
                // that reached the walker some other way: str_pad() would throw
                // on PHP 8 and return null on 7.4 (CBE1 Part 2).
                if ($fill === '')
                    {
                    $this->report($line, '|pad was given nothing to fill with, so nothing was printed.');

                    return [false, '', $markup];
                    }

                return [
                    true,
                    str_pad(
                        (string) $value,
                        (int) $arg,
                        $fill,
                        ($options['side'] ?? 'left') === 'right' ? STR_PAD_RIGHT : STR_PAD_LEFT
                    ),
                    $markup,
                ];

            case 'number':
                // TRIMMED FIRST (CBE1 Part 2): "12 " is a number on PHP 8 and
                // not on 7.4; SheetShim::number() makes both say yes.
                $number = SheetShim::number($value);

                if ($number === null)
                    {
                    $this->report($line, '|number was given `' . (string) $value . '`, which is not a number.');

                    return [false, '', $markup];
                    }

                return [
                    true,
                    number_format(
                        (float) $number,
                        (int) ($arg ?? 0),
                        (string) ($options['point'] ?? '.'),
                        (string) ($options['group'] ?? ',')
                    ),
                    $markup,
                ];

            case 'sanitize':
                return [true, $this->clean((string) $value), true];

            case 'plus':
            case 'minus':
            case 'times':
            case 'over':
            case 'percent_of':
                return $this->arithmetic($name, $value, $arg, $markup, $line);

            case 'rounded':
                $number = $this->operand('|rounded was given', $value, $line);

                if ($number === null)
                    {
                    return [false, '', $markup];
                    }

                return [true, self::rounded($number, max(0, min(SheetRegistry::MAX_ROUNDED, (int) $arg))), $markup];
            }

        $host = SheetRegistry::hostFilter($name);

        if ($host !== null)
            {
            return $this->hostFilter($name, $host, $value, $arg, $options, $markup, $line);
            }

        // Unreachable while the parser and the registry agree, and here because
        // this switch and SheetRegistry::ENGINE_FILTERS are two lists that could
        // stop agreeing. Silence would be the one outcome worth avoiding.
        $this->report($line, '`' . $name . '` is a filter this walker does not carry out.');

        return [false, '', $markup];
        }

    /**
     * |plus, |minus, |times, |over and |percent_of (M1 Part 7, CQ2 A, P-5 A).
     *
     * NOTHING IS EVER PRINTED IN PLACE OF AN ANSWER: a missing value or
     * argument, one that is not a number, a division by 0 and a result that
     * is not finite each print nothing and are reported. Never 0, "INF" or
     * "NAN" on a page as though the data held it.
     *
     * THE ARGUMENT is a number literal (an int from the parser) or a path,
     * resolved here exactly as a printed path is.
     *
     * @param  mixed $arg
     * @return array{0:bool,1:mixed,2:bool} kept, value, is-markup
     */
    private function arithmetic(string $name, $value, $arg, bool $markup, int $line): array
        {
        $a = $this->operand('|' . $name . ' was given', $value, $line);

        if ($a === null)
            {
            return [false, '', $markup];
            }

        if (is_array($arg))
            {
            [$found, $given] = $this->resolve($arg);
            $said = '|' . $name . '\'s argument `' . $this->pathText($arg) . '`';

            if (!$found)
                {
                $this->report($line, $said . ' is not there, so nothing was printed.');

                return [false, '', $markup];
                }

            $b = $this->operand($said . ' gave', $given, $line);
            }
        else
            {
            $b = $this->operand('|' . $name . '\'s argument was', $arg, $line);
            }

        if ($b === null)
            {
            return [false, '', $markup];
            }

        if (($name === 'over' || $name === 'percent_of') && $b == 0)
            {
            $this->report($line, '|' . $name . ' by 0 has no answer, so nothing was printed.');

            return [false, '', $markup];
            }

        switch ($name)
            {
            case 'plus':
                $out = $a + $b;
                break;

            case 'minus':
                $out = $a - $b;
                break;

            case 'times':
                $out = $a * $b;
                break;

            case 'over':
                $out = $a / $b;
                break;

            default:
                $out = $a / $b * 100;
            }

        if (is_float($out) && !is_finite($out))
            {
            $this->report($line, '|' . $name . ' gave a result that is not a finite number, so nothing was printed.');

            return [false, '', $markup];
            }

        return [true, self::numberOut($out), $markup];
        }

    /**
     * One number for a number filter, or null after reporting why not: a
     * missing value (null or ''), a collection, or text that is not a
     * number. An int stays an int; a whole number written as digits becomes
     * one, so 2 + 3 is 5 and not 5.0; anything else is a float.
     *
     * @param  mixed $value
     * @return int|float|null
     */
    private function operand(string $said, $value, int $line)
        {
        if ($value === null || $value === '')
            {
            $this->report($line, $said . ' nothing, so nothing was printed.');

            return null;
            }

        if (is_array($value))
            {
            $this->report($line, $said . ' a collection, which is not a number, so nothing was printed.');

            return null;
            }

        $number = SheetShim::number($value);

        if ($number === null || is_bool($value))
            {
            $this->report($line, $said . ' `' . (is_scalar($value) ? (string) $value : get_debug_type($value))
                . '`, which is not a number, so nothing was printed.');

            return null;
            }

        if (is_string($number) && preg_match('/^-?[0-9]{1,15}\z/', $number) === 1)
            {
            // Digits only, short enough to be an int on every PHP: an int.
            return (int) $number;
            }

        $number = is_int($number) ? $number : (float) $number;

        if (is_float($number) && !is_finite($number))
            {
            $this->report($line, $said . ' `' . (string) $value . '`, which is not a finite number, so nothing was printed.');

            return null;
            }

        return $number;
        }

    /**
     * A number filter's result, as the next filter or the page gets it.
     *
     * A WHOLE NUMBER IS AN INT (below 10^15, where a float still holds every
     * digit). ANYTHING ELSE IS TEXT, 14 significant digits at most, no
     * exponent, no grouping, trailing zeros dropped: the same on 7.4, 8.1 and
     * 8.5 whatever the precision settings, because it is written by sprintf()
     * and not by PHP's float-to-text cast. |number formats it further.
     *
     * @param  int|float $x
     * @return int|string
     */
    private static function numberOut($x)
        {
        if (is_int($x))
            {
            return $x;
            }

        if ($x == floor($x) && abs($x) < 1e15)
            {
            return (int) $x;
            }

        $places = min(40, max(0, 13 - (int) floor(log10(abs($x)))));
        $text   = sprintf('%.' . $places . 'F', $x);

        if (strpos($text, '.') !== false)
            {
            $text = rtrim(rtrim($text, '0'), '.');
            }

        return $text === '-0' ? 0 : $text;
        }

    /**
     * |rounded: n decimal places, an exact half away from zero (P7-Q3 A,
     * Danny 2026-10-28: 2.5 to 3, -2.5 to -3, as MariaDB's ROUND() on an
     * exact decimal).
     *
     * ROUNDED AS WRITTEN, NOT AS STORED. 2.675 is held by a float as
     * 2.67499999...; round() and number_format() answer that differently on
     * different PHP versions. Here the value is first written to 14
     * significant digits (numberOut()), and that text is rounded digit by
     * digit, so 2.675 is 2.68 on every PHP. Trailing zeros are dropped:
     * fixing the places on the page is |number's job.
     *
     * @param  int|float $number
     * @return int|string
     */
    private static function rounded($number, int $places)
        {
        $text = self::numberOut($number);

        if (is_int($text))
            {
            return $text;
            }

        $negative = $text[0] === '-';
        $digits   = $negative ? substr($text, 1) : $text;
        $point    = strpos($digits, '.');
        $whole    = $point === false ? $digits : substr($digits, 0, $point);
        $fraction = $point === false ? '' : substr($digits, $point + 1);

        if (strlen($fraction) <= $places)
            {
            return $text;
            }

        $kept = $whole . substr($fraction, 0, $places);

        if ($fraction[$places] >= '5')
            {
            // Add one in the last kept place, carrying leftwards.
            for ($i = strlen($kept) - 1; $i >= 0; --$i)
                {
                if ($kept[$i] !== '9')
                    {
                    $kept[$i] = (string) ((int) $kept[$i] + 1);
                    break;
                    }

                $kept[$i] = '0';
                }

            if ($i < 0)
                {
                $kept = '1' . $kept;
                }
            }

        $wholeLength = strlen($kept) - $places;
        $out         = ltrim(substr($kept, 0, $wholeLength), '0');
        $out         = $out === '' ? '0' : $out;
        $tail        = rtrim(substr($kept, $wholeLength), '0');

        if ($tail === '' && $out === '0')
            {
            return 0;
            }

        if ($tail === '' && strlen($out) < 16)
            {
            return $negative ? -(int) $out : (int) $out;
            }

        return ($negative ? '-' : '') . $out . ($tail === '' ? '' : '.' . $tail);
        }

    /**
     * A filter the host registered: called, guarded, and held to the slot.
     *
     * THREE RULES, all decided 2026-10-01 with L830, and each one is here so
     * that the escaping guarantee and "nothing here throws" stay the engine's
     * to keep rather than every host's:
     *
     *   A THROW REFUSES THE VALUE (condition c). Nothing is printed and the
     *   message is reported as written — |ref's "could not read `x` as a
     *   reference" reads exactly as it did when the walker said it itself.
     *
     *   ANYTHING BUT A STRING IS REFUSED. A callable is declared to return
     *   one; a host bug that returns null or an array would otherwise be cast
     *   into "" or "Array" on the page.
     *
     *   MARKUP IS SANITIZED FOR THE SLOT (condition b). A host filter
     *   registered as returning 'markup' is not escaped, so it is rebuilt
     *   against the slot's allowlist instead. In a slot that takes no markup
     *   that prints nothing, which is why |linkrefs no longer checks the slot
     *   itself.
     *
     * A TEXT FILTER KEEPS THE FLAG IT WAS HANDED, as the engine's text filters
     * do: written after |sanitize it operates on finished markup, which the
     * header records as an edge rather than a rule.
     *
     * @param  array{call:callable,returns:string} $host
     * @param  array<string,mixed>                 $options
     * @return array{0:bool,1:mixed,2:bool} kept, value, is-markup
     */
    private function hostFilter(string $name, array $host, $value, $arg, array $options, bool $markup, int $line): array
        {
        $call = new SheetFilterCall($markup, function (string $message) use ($line): void {
            $this->report($line, $message);
        });

        try
            {
            $out = ($host['call'])($value, $arg, $options, $call);
            }
        catch (\Throwable $ex)
            {
            $this->report($line, $ex->getMessage());

            return [false, '', $markup];
            }

        if (!is_string($out))
            {
            $this->report($line, '|' . $name . ' gave back ' . get_debug_type($out) . ' rather than text, so nothing was printed.');

            return [false, '', $markup];
            }

        if ($host['returns'] === 'markup')
            {
            return [true, $this->clean($out), true];
            }

        return [true, $out, $markup];
        }

    /**
     * A condition, in three answers: true, false, or null for unanswerable.
     *
     * @param array<string,mixed> $node
     */
    private function test(array $node, int $line): ?bool
        {
        switch ($node['kind'] ?? '')
            {
            case 'and':
                $left  = $this->test($node['left'], $line);
                $right = $this->test($node['right'], $line);

                if ($left === false || $right === false)
                    {
                    return false;
                    }

                return ($left === null || $right === null) ? null : true;

            case 'or':
                $left  = $this->test($node['left'], $line);
                $right = $this->test($node['right'], $line);

                if ($left === true || $right === true)
                    {
                    return true;
                    }

                return ($left === null || $right === null) ? null : false;

            case 'not':
                $answer = $this->test($node['operand'], $line);

                return $answer === null ? null : !$answer;

            case 'truthy':
                // NEVER UNKNOWN. This is isset() and it is the author's guard,
                // so it has to answer even when — especially when — the thing
                // it names is absent.
                //
                // A MISSING STEP IS SILENT AND A MISSING ROOT IS NOT, and that
                // distinction is the whole reason this branch reports at all.
                // `{if lines[$verse]}` missing a row is the NORMAL case: it is
                // what happens on 30,000 of the 31,102 verses, and reporting it
                // would bury every real fault. `{if noets[$verse]}` names a
                // dataset nothing declared, which is false for ever and would
                // otherwise never say so — exactly the fault the loud-in-testing
                // rule exists for.
                //
                // It is also what makes `{if last}` outside an {each} audible.
                // cbs-grammar.ebnf §11 #8 records that the parser cannot refuse
                // it, because a name is a name and resolution belongs here; this
                // is that resolution, saying so.
                [$found, $value] = $this->resolve($node['operand']);

                if (!$found && !$this->rootExists($node['operand']))
                    {
                    $this->report(
                        $line,
                        'there is nothing called `' . $this->rootText($node['operand'])
                            . '`, so this test is false every time.'
                    );
                    }

                return $found && self::isTruthy($value);

            case 'compare':
                return $this->compare($node, $line);

            case 'in':
            case 'list':
                return $this->membership($node, $line);

            case 'between':
                // `between` is refused in an {if} by the parser and belongs to a
                // `where`, which the binder evaluates and this file never sees.
                // Carried out anyway rather than left to fall through to null,
                // because a silent unknown is the one answer nobody could debug.
                return $this->between($node, $line);
            }

        return null;
        }

    /** @param array<string,mixed> $node */
    private function compare(array $node, int $line): ?bool
        {
        [$leftFound, $left]   = $this->resolve($node['left']);
        [$rightFound, $right] = $this->resolve($node['right']);

        if (!$leftFound || !$rightFound)
            {
            return null;
            }

        if (is_array($left) || is_array($right))
            {
            $this->report($line, 'a collection was compared to a value, which has no answer.');

            return null;
            }

        $order = self::order($left, $right);

        switch ((string) $node['op'])
            {
            case '=':  return $order === 0;
            case '!=': return $order !== 0;
            case '<':  return $order < 0;
            case '<=': return $order <= 0;
            case '>':  return $order > 0;
            case '>=': return $order >= 0;
            }

        return null;
        }

    /** `in (1, 2, 3)` and `in refs`. @param array<string,mixed> $node */
    private function membership(array $node, int $line): ?bool
        {
        [$found, $value] = $this->resolve($node['left']);

        if (!$found || is_array($value))
            {
            return null;
            }

        if (($node['kind'] ?? '') === 'list')
            {
            foreach ($node['items'] as $item)
                {
                [$itemFound, $item] = $this->resolve($item);

                if ($itemFound && !is_array($item) && self::order($value, $item) === 0)
                    {
                    return true;
                    }
                }

            return false;
            }

        [$setFound, $set] = $this->resolve($node['set']);

        if (!$setFound)
            {
            return null;
            }

        if (!is_array($set))
            {
            $this->report($line, '`in` was given a single value where a set belongs.');

            return null;
            }

        foreach ($set as $item)
            {
            if (!is_array($item) && self::order($value, $item) === 0)
                {
                return true;
                }
            }

        return false;
        }

    /** @param array<string,mixed> $node */
    private function between(array $node, int $line): ?bool
        {
        [$found, $value] = $this->resolve($node['left']);
        [$lowFound, $low]   = $this->resolve($node['low']);
        [$highFound, $high] = $this->resolve($node['high']);

        if (!$found || !$lowFound || !$highFound)
            {
            return null;
            }

        return self::order($value, $low) >= 0 && self::order($value, $high) <= 0;
        }

    /**
     * A path, a variable or a literal.
     *
     * FOUND AND VALUE ARE SEPARATE, and they have to be: a note whose text is
     * an empty string is present, and a note that does not exist is not, and
     * every rule in this file turns on which of those it is looking at.
     *
     * @param  array<string,mixed> $node
     * @return array{0:bool,1:mixed}
     */
    private function resolve(array $node): array
        {
        $kind = (string) ($node['kind'] ?? '');

        if ($kind === 'literal')
            {
            return [true, $node['value']];
            }

        if ($kind === 'var')
            {
            return $this->variable($node);
            }

        if ($kind === 'name')
            {
            $name = (string) $node['name'];

            if (isset($this->anchors[$name]) && $this->isSet($name) && ($node['steps'] ?? []) !== [])
                {
                return $this->anchored($name, (array) $node['steps']);
                }

            // ONE KEY ON A TWO-COLUMN SET (1.13.0): the list of its rows with
            // that first value. Two keys go on below, as since 1.9.0.
            $first = ((array) ($node['steps'] ?? []))[0] ?? null;

            if (isset($this->pairs[$name]) && is_array($first) && ($first['step'] ?? '') === 'index'
                && !isset($first['keys']) && $this->isSet($name))
                {
                return $this->firstKey($name, (array) $node['steps']);
                }

            [$found, $value] = $this->named($name);

            if (!$found)
                {
                return [false, null];
                }
            }
        else
            {
            return [false, null];
            }

        foreach ($node['steps'] ?? [] as $step)
            {
            if (($step['step'] ?? '') === 'field')
                {
                $keys = [$step['name']];
                }
            else
                {
                // ONE KEY, OR TWO (1.9.0): `finished[e.pupil, l.id]` reads a set
                // the loader keyed by both columns, one level a key.
                $keys = [];

                foreach (isset($step['keys']) ? (array) $step['keys'] : [$step['key']] as $part)
                    {
                    [$keyFound, $key] = is_array($part) ? $this->resolve($part) : [false, null];

                    // An empty value (a column left empty), a yes/no or a fraction keys nothing: the loader never keys a
                    // set by one (SheetLoader::keyed()), so `set[<empty>]` finds nothing, quietly. Since 1.7.2: PHP 8.5
                    // deprecates a null key, and a sheet's `or` reads every part, so `not x or set[x]` asked it whenever x
                    // was empty. Either half of two keys, the same.
                    if (!$keyFound || is_array($key) || $key === null || is_bool($key) || is_float($key))
                        {
                        return [false, null];
                        }

                    $keys[] = $key;
                    }
                }

            foreach ($keys as $key)
                {
                if (!is_array($value) || !array_key_exists($key, $value))
                    {
                    return [false, null];
                    }

                $value = $value[$key];
                }
            }

        return [true, $value];
        }

    /**
     * A `$variable`, read only as far as the host registered it.
     *
     * V1, THE RENDER HALF (change 4b.1, 2026-10-05). The parser refuses an
     * unregistered variable, `[ ]` on one and a field not in its list. This is
     * the guard for any path the parser misses, the same shape as F2-B: an
     * unregistered variable, a `[ ]` step, or a field not registered resolves
     * to nothing, whatever the host happened to pass. A host hands over the
     * row it has in hand; the registered list is what a sheet may read of it.
     *
     * A VALUE HANDED BACK FROM A VARIABLE IS NEVER AN ARRAY (change 4b.2,
     * 2026-10-05, L830's V1-B gap). A variable is a single value or a record
     * of single values; collections come from {data}, where the plugin's own
     * table is the boundary. Without this, two shapes got past the list: a
     * variable read with no step handed back the host's whole row (so
     * `{each v in $task}` would print every column), and a registered field
     * whose value is a list handed back the list (so
     * `{each u in $task.assignees}{u.email}{/each}` would print a field nobody
     * registered). The parser refuses the first; the second parses, because a
     * loop name is a bare name. Both now resolve to nothing. A render-side
     * guard only, so RULES is not bumped.
     *
     * @param  array<string,mixed> $node
     * @return array{0:bool,1:mixed}
     */
    private function variable(array $node): array
        {
        $name = (string) ($node['name'] ?? '');
        $spec = SheetRegistry::variableSpec($name);

        if ($spec === null || !array_key_exists($name, $this->vars))
            {
            return [false, null];
            }

        $value = $this->vars[$name];
        $steps = $node['steps'] ?? [];

        if ($steps === [])
            {
            if (!$spec['scalar'])
                {
                return [false, null];
                }

            if (!self::single($value))
                {
                // AN OBJECT IS THE HOST'S MISTAKE; an array here is the one
                // 4b.2 already drops, and stays quiet as it did.
                if (!is_array($value))
                    {
                    self::hostFault($this->where, '`$' . $name . '` was handed over as ' . get_debug_type($value)
                        . ', not a single value, so it was not printed.');
                    }

                return [false, null];
                }

            return [true, $value];
            }

        $step = $steps[0];

        if (count($steps) > 1 || ($step['step'] ?? '') !== 'field'
            || !in_array($step['name'], $spec['fields'], true)
            || !is_array($value) || !array_key_exists($step['name'], $value))
            {
            return [false, null];
            }

        $field = $value[$step['name']];

        if (!self::single($field))
            {
            if (!is_array($field))
                {
                self::hostFault($this->where, '`$' . $name . '.' . $step['name'] . '` was handed over as '
                    . get_debug_type($field) . ', not a single value, so it was not printed.');
                }

            return [false, null];
            }

        return [true, $field];
        }

    /**
     * Does the root of a path exist at all, before any step is taken?
     *
     * The one question that tells a typo from the normal case. See the `truthy`
     * branch of test(), which is the only caller and carries the reasoning.
     *
     * @param array<string,mixed> $node
     */
    private function rootExists(array $node): bool
        {
        $kind = (string) ($node['kind'] ?? '');

        if ($kind === 'literal')
            {
            return true;
            }

        if ($kind === 'var')
            {
            return SheetRegistry::variableSpec((string) $node['name']) !== null
                && array_key_exists($node['name'], $this->vars);
            }

        if ($kind === 'name')
            {
            [$found] = $this->named((string) $node['name']);

            return $found;
            }

        return false;
        }

    /** The root of a path, written as the author wrote it. */
    private function rootText(array $node): string
        {
        return ((string) ($node['kind'] ?? '') === 'var' ? '$' : '') . (string) ($node['name'] ?? '?');
        }

    /**
     * The anchored {data} sets of a sheet (1.12.0, G2), and since 1.13.0 the
     * sets indexed by two columns, by name. A host set of the same name wins
     * in a page (as for dataFrom), so it is neither.
     *
     * @param array<int,array<string,mixed>> $tree
     * @param array<string,mixed>            $hostSets the page kind's sets
     */
    private function anchors(array $tree, array $hostSets): void
        {
        foreach ($tree as $block)
            {
            $name = (string) ($block['name'] ?? '');

            if (($block['kind'] ?? '') !== 'data' || isset($hostSets[$name]))
                {
                continue;
                }

            if (isset($block['attrs']['anchor']))
                {
                $this->anchors[$name] = (array) $block['attrs']['anchor'];
                }

            if (isset($block['attrs']['index']) && is_array($block['attrs']['index']))
                {
                $this->pairs[$name] = true;
                }
            }
        }

    /**
     * `placed[$shelf.id]` on a set indexed by `shelf, id` (1.13.0,
     * BlueFusionMetrics E2 decision 17 A): the rows whose first column is
     * the key, as a list, in the set's order. The loader already keyed the
     * set $out[<first>][<second>] = row, so this is that inner array's
     * values: the walk costs one key's rows, not the whole set.
     *
     * A KEY THAT FINDS NOTHING IS AN EMPTY LIST, found: an empty value, a
     * yes/no, a fraction, a key no row has, or a key that is not there. So
     * `{each}` prints nothing and `{if}` is false, quietly, as a two-key read
     * that finds no row is quiet. Matched as a PHP array key, as two keys
     * are ("7" and 7 are one key). Anything after the key finds nothing;
     * the parser refuses it.
     *
     * @param  array<int,array<string,mixed>> $steps
     * @return array{0:bool,1:mixed}
     */
    private function firstKey(string $name, array $steps): array
        {
        if (count($steps) !== 1)
            {
            return [false, null];
            }

        $part          = $steps[0]['key'] ?? null;
        [$found, $key] = is_array($part) ? $this->resolve($part) : [false, null];

        if (!$found || $key === null || is_array($key) || is_bool($key) || is_float($key))
            {
            return [true, []];
            }

        $set = $this->scopes[0][$name] ?? [];

        if (!is_array($set) || !array_key_exists($key, $set) || !is_array($set[$key]))
            {
            return [true, []];
            }

        return [true, array_values($set[$key])];
        }

    /**
     * Whether a name is the {data} set itself, not a loop's name that hides
     * it (L830's 4: the anchor applies only to the set).
     */
    private function isSet(string $name): bool
        {
        for ($at = count($this->scopes) - 1; $at > 0; --$at)
            {
            if (array_key_exists($name, $this->scopes[$at]))
                {
                return false;
                }
            }

        return array_key_exists($name, $this->scopes[0]);
        }

    /**
     * `notes[$verse]` or `notes[$chapter, $verse]` on an anchored set
     * (1.12.0, G2): every row whose range holds the key, as a list, in the
     * set's order (Danny 1 a). Built here, from the set as fetched: an
     * anchored set has no `index`, so both loaders hand it over as a plain
     * list, and no host needs a second copy of this (L830's 4).
     *
     * WHOLE NUMBERS ONLY, COMPARED AS INTEGERS (L830's 1 b). A key, or a
     * row's value, counts only when it is an int or a string of digits; any
     * other matches nothing, quietly. PHP's own `<=` is not used: 7.4 and 8.x
     * compare a number with a non-numeric string differently. An empty
     * column at either end leaves the row out (Danny 3 A: a one-verse note
     * stores its end equal to its start). Anything after the key finds
     * nothing; the parser refuses it.
     *
     * @param  array<int,array<string,mixed>> $steps
     * @return array{0:bool,1:mixed}
     */
    private function anchored(string $name, array $steps): array
        {
        $anchor = $this->anchors[$name];
        $first  = $steps[0];

        if (count($steps) !== 1 || ($first['step'] ?? '') !== 'index')
            {
            return [false, null];
            }

        $parts = isset($first['keys']) ? (array) $first['keys'] : [$first['key'] ?? null];

        if (count($parts) !== count((array) $anchor['from']))
            {
            return [false, null];
            }

        $key = [];

        foreach ($parts as $part)
            {
            [$found, $value] = is_array($part) ? $this->resolve($part) : [false, null];
            $whole           = $found ? self::whole($value) : null;

            // A KEY THAT IS NOT A WHOLE NUMBER FINDS AN EMPTY LIST, found
            // (1.13.0, a fault of 1.12.0 fixed): an {each} over it prints
            // nothing and says nothing, as for a key no row covers.
            if ($whole === null)
                {
                return [true, []];
                }

            $key[] = $whole;
            }

        $rows = [];

        foreach ((array) ($this->scopes[0][$name] ?? []) as $row)
            {
            $start = self::position($row, (array) $anchor['from']);
            $end   = self::position($row, (array) $anchor['to']);

            if ($start !== null && $end !== null && self::comparePlaces($start, $key) <= 0 && self::comparePlaces($key, $end) <= 0)
                {
                $rows[] = $row;
                }
            }

        return [true, $rows];
        }

    /** An int, or a string of digits as an int; anything else null. */
    private static function whole($value): ?int
        {
        if (is_int($value))
            {
            return $value;
            }

        if (is_string($value) && $value !== '' && ctype_digit($value))
            {
            return (int) $value;
            }

        return null;
        }

    /**
     * A row's place at one end of its anchor, or null when any column is not
     * a whole number (an empty column included).
     *
     * @param  mixed             $row
     * @param  array<int,string> $columns
     * @return array<int,int>|null
     */
    private static function position($row, array $columns): ?array
        {
        if (!is_array($row))
            {
            return null;
            }

        $out = [];

        foreach ($columns as $column)
            {
            $whole = self::whole($row[$column] ?? null);

            if ($whole === null)
                {
                return null;
                }

            $out[] = $whole;
            }

        return $out;
        }

    /**
     * Two places compared column by column, as integers: -1, 0 or 1.
     *
     * @param array<int,int> $a
     * @param array<int,int> $b
     */
    private static function comparePlaces(array $a, array $b): int
        {
        foreach ($a as $i => $value)
            {
            if ($value !== $b[$i])
                {
                return $value < $b[$i] ? -1 : 1;
                }
            }

        return 0;
        }

    /**
     * A bare name, innermost scope first.
     *
     * @return array{0:bool,1:mixed}
     */
    private function named(string $name): array
        {
        for ($at = count($this->scopes) - 1; $at >= 0; --$at)
            {
            if (array_key_exists($name, $this->scopes[$at]))
                {
                return [true, $this->scopes[$at][$name]];
                }
            }

        return [false, null];
        }

    /**
     * The path as the author wrote it, for a report they can act on.
     *
     * `notes[$verse].txt` reads back as itself. A report naming only the last
     * step would send an author looking at the wrong word.
     *
     * @param array<string,mixed> $node
     */
    private function pathText(array $node): string
        {
        $kind = (string) ($node['kind'] ?? '');

        if ($kind === 'literal')
            {
            return is_string($node['value']) ? '"' . $node['value'] . '"' : (string) $node['value'];
            }

        $text = ($kind === 'var' ? '$' : '') . (string) ($node['name'] ?? '?');

        foreach ($node['steps'] ?? [] as $step)
            {
            if (($step['step'] ?? '') === 'field')
                {
                $text .= '.' . $step['name'];
                continue;
                }

            // Two keys (1.9.0) read back as written: `finished[e.pupil, l.id]`.
            $parts = [];

            foreach (isset($step['keys']) ? (array) $step['keys'] : [$step['key']] as $part)
                {
                $parts[] = is_array($part) ? $this->pathText($part) : '?';
                }

            $text .= '[' . implode(', ', $parts) . ']';
            }

        return $text;
        }

    /**
     * Collected always; raised only under debug.
     *
     * Deduped by sheet, line and message, because verse.before fires 176 times
     * on Psalm 119 and one typo would otherwise raise 176 identical warnings —
     * which is how a real fault comes to be scrolled past.
     */
    private function report(int $line, string $message): void
        {
        $text = $this->where . ', line ' . $line . ': ' . $message;

        if (isset($this->said[$text]))
            {
            return;
            }

        $this->said[$text] = true;
        self::$reports[]   = $text;

        if (SheetRegistry::debug())
            {
            trigger_error('CBS: ' . $text, E_USER_WARNING);
            }
        }

    /**
     * Non-empty, non-zero, a set with rows.
     *
     * @param mixed $value
     */
    private static function isTruthy($value): bool
        {
        if (is_array($value))
            {
            return $value !== [];
            }

        if (is_bool($value))
            {
            return $value;
            }

        return $value !== null && $value !== '' && $value !== '0' && $value !== 0 && $value !== 0.0;
        }

    /**
     * -1, 0 or 1, comparing numbers as numbers and everything else as text.
     *
     * TWO NUMERIC VALUES COMPARE NUMERICALLY WHATEVER THEIR PHP TYPE, and that
     * is the whole reason this is not `<=>`. A row out of MySQL carries "16"
     * and a context variable carries 16, so `verse = $verse` has to be true;
     * PHP 8 compares a numeric string to an int numerically and would agree,
     * but it compares "16" to "016" as text and would not. Deciding it here
     * rather than inheriting whichever answer PHP's rules give this year.
     *
     * @param mixed $left
     * @param mixed $right
     */
    private static function order($left, $right): int
        {
        if (is_bool($left) || is_bool($right))
            {
            return ((int) (bool) $left) <=> ((int) (bool) $right);
            }

        // Trimmed first, so `"12 " > 9` is a number compare on PHP 7.4 as on
        // PHP 8 (CBE1 Part 2, engine rule 6).
        $leftNumber  = SheetShim::number($left);
        $rightNumber = SheetShim::number($right);

        if ($leftNumber !== null && $rightNumber !== null)
            {
            return (float) $leftNumber <=> (float) $rightNumber;
            }

        return strcmp((string) $left, (string) $right) <=> 0;
        }

    /**
     * Accent-aware where mbstring is present, and correct without it.
     *
     * CORE MUST NOT REQUIRE mbstring — Reference.php says so and gives the
     * reason: cheap shared hosting is the distribution target and mbstring is
     * not guaranteed there. So the accent-aware form is used when it is
     * available and ASCII is folded when it is not, which is the same answer for
     * every English value and a better one for the rest.
     */
    private static function case(string $value, bool $upper): string
        {
        if (function_exists('mb_strtoupper'))
            {
            return $upper ? mb_strtoupper($value, 'UTF-8') : mb_strtolower($value, 'UTF-8');
            }

        return $upper ? strtoupper($value) : strtolower($value);
        }
    }
