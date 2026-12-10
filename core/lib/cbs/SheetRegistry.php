<?php
/**
 * CodeBase Engine — the words a sheet may use: the engine's own, and its host's.
 *
 * ---------------------------------------------------------------------------
 * ONE LIST, TWO OWNERS, LOCKED BEFORE THE FIRST PARSE
 * ---------------------------------------------------------------------------
 * Decided 2026-10-01 (CodeBaseEngineNotes.md, "Registries — decided
 * 2026-10-01"). The engine may hold no host's words: |ref, |url and |linkrefs
 * are phpBible's, because they call phpBible's Reference, and a page kind
 * called `book` means nothing to BlueFusionMetrics. So a host registers its
 * words here at boot, and the parser reads them from here.
 *
 * FILTERS WERE THE FIRST LIST TO MOVE (2026-10-01), VARIABLES THE SECOND
 * (2026-10-05, change 4b), PAGE KINDS THE THIRD (2026-10-05, change 4c), in
 * the order Danny set on 2026-10-01. SLOTS, COLUMN TYPES AND LOAD SCOPES
 * MOVED TOGETHER in BlueFusionMetrics' M1 Part 2 (L830, 2026-10-21; Danny's
 * P2-Q1 to P2-Q3, all A). After it the engine holds no host's list: only its
 * own filters, its markup categories, and the two load scopes that mean the
 * same in every host (`request`, `demand`).
 *
 * ---------------------------------------------------------------------------
 * SLOTS, TYPES AND SCOPES (M1 Part 2)
 * ---------------------------------------------------------------------------
 * A SLOT is registered with its markup category and the variables it is
 * fired with, in one call, because the two used to live in two files
 * (SheetMarkup's table and slotVariables()) and drifted the way CONTEXT and
 * SLOT_VARS did before 4b. A slot nobody registered is REFUSED when a sheet
 * binds it (P2-Q1 A): a typo used to load and draw nothing for ever.
 *
 * A COLUMN TYPE is what an author writes in install.cbs (`chapter`, `text
 * 300`) and what it is underneath. Its optional facts: `length` (the largest
 * N a `text N` may give; a type without it takes none), `number` (a type the
 * summary words of a later change may count, sum or average) and `refers`
 * (the host table it points at, which the engine hands on and never acts on:
 * the host that builds its own tables reads it). Until Part 2 the engine held
 * phpBible's nine twice, once in the installer and once in the parser. Since
 * CBE1 Part 6 a type may also carry a `fill` converter, which turns each
 * value a {load} puts in such a column into the value stored (see type()).
 * It replaced {load}'s `books`, phpBible's alias lookup written into the
 * engine.
 *
 * A LOAD SCOPE names the variables a `where` under it may use (P2-Q2 A).
 * Every set is fetched before the draw and cached by its statement and
 * values, so every scope ran the same way and the word promised what nothing
 * checked: `where verse = $verse load chapter` parsed. Now `load chapter`
 * covers $book and $chapter and the parser holds a `where` to them.
 * `request` and `demand` are the engine's and limit nothing.
 *
 * ---------------------------------------------------------------------------
 * PAGE KINDS ARE HOST WORDS; `{page}` IS ENGINE SYNTAX
 * ---------------------------------------------------------------------------
 * Decided 2026-10-01 (L830's Q-R2 answer): a host must not be able to change
 * the grammar, so the block is the engine's, and the kinds are the host's. A
 * host that registers none has every `{page}` refused by name. 4c registers
 * the words only; the parser reads `{page}` from G4 step 5.
 *
 * A KIND SUPPLIES VARIABLES AND SETS. Variables are single values or records
 * of single values (4b.2), so a collection a page needs - the book page's
 * chapter grid - comes as a SET with declared columns, the way a plugin's
 * `{data}` set does. Two rules for step 5, written here so it cannot drop
 * them (L830, 2026-10-05 13:15): the engine keeps only a set's declared
 * columns, and only single values, when the host hands rows over; and a
 * `{data}` name may not equal a set name a host supplies. BOTH BUILT in step
 * 5 (SheetWalker::page() and SheetParser::data()), with a third from L830's
 * 13:54 review: a host set is renumbered as a list on the way in and read
 * only by walking it, because its keys are whatever array the host built.
 * A KIND REGISTERED `none` IS REFUSED since step 5: it could print nothing.
 *
 * ---------------------------------------------------------------------------
 * A PART IS HOST MARKUP; A SHEET ONLY SAYS WHERE IT GOES (G4 step 7b)
 * ---------------------------------------------------------------------------
 * Decided 2026-10-05: Danny chose host parts, L830 set six rules (15:06) and
 * the callable's shape (15:18). Some of a page cannot be a sheet's - a search
 * form, a script, a verse whose words carry data-s - because a sheet may not
 * write a <form>, a <script> or an attribute outside the flat list. So the
 * host registers a PART: one callable per name, with part(), which draws that
 * markup itself. A kind declares the parts its page may place, each `page`
 * (drawn for the page) or `row <set>` (drawn for one row of a set the kind
 * supplies), and `{part <name>}` places one.
 *
 * A PART'S MARKUP IS THE HOST'S, AND SO IS ITS SAFETY. Everything a sheet
 * prints is escaped or sanitized; a part is not printed by the sheet. That
 * is why nothing a sheet writes can reach one: it takes no filter, no test
 * and no argument, and the callable is handed only the host's own values -
 * the values as the host gave them to the page, and for a row part the row
 * as the host gave it. The sheet decides where, never what.
 *
 * CALLABLES ARE NOT HASHED, as filters' are not; the part names are, and so
 * is each kind's `parts`, because those are what a parse accepts.
 *
 * ---------------------------------------------------------------------------
 * AN EVENT IS A HOST WORD; `{on}` DECIDES BY REGISTRATION (M1 Part 11)
 * ---------------------------------------------------------------------------
 * L830, 2026-11-02 (Danny's P11-Q1 to Q7, all A). Something that happens on
 * the site - a member added, a project archived - is an EVENT the host
 * registers with event(), with the values it carries (`person`, `project`,
 * ...). A sheet reacts to one with `{on <event> run <action> with ...}`: one
 * of its own `add` actions, filled from the event's values. The engine runs
 * nothing; the site runs a reaction later, through the checks a form's post
 * gets (SheetActions::reactions() hands it the plan).
 *
 * `{on}` ALREADY MEANT "ADD TO A SLOT", so one block name has two meanings
 * and the REGISTRATION decides which: a name registered as an event is a
 * reaction, any other is a slot. That only works if no name is both, so
 * event() refuses a slot's name and slot() refuses an event's.
 *
 * A COLUMN TYPE MAY BE MARKED `row` (P9-Q11 A): "a row of this plugin's own
 * tables". `one_of` stands only on such a type, and an event's `row` value
 * goes only into one.
 *
 * ---------------------------------------------------------------------------
 * A SITE'S OWN WORDS IN {action} AND {field} (M1 Part 12)
 * ---------------------------------------------------------------------------
 * L830, 2026-11-03 (BlueFusionMetrics' P12-Q1 to Q9, all A; the shape in
 * L830toCR2075.md 2026-11-03 ~08:15). Some rules a save must pass cannot be
 * said in a sheet: "not sooner than N seconds after the row was made",
 * "every step has a right answer". They are the site's code (CQ1 A). A site
 * registers each one's NAME here with word(), says which block it stands in
 * and what it may carry, and a sheet writes it on a line of its own inside
 * that block. The engine reads the line's shape, refuses a wrong one at its
 * line, and hands the words to the site in SheetActions::plan().
 *
 * THE ENGINE NEVER SAYS WHAT A WORD MEANS. There is no callable: nothing the
 * engine runs comes from a word, and whether `question` is a table or the
 * words fit together is the site's to check, at upload, with the line. What
 * a word carries is names, dotted names and unsigned whole numbers, never a
 * quoted string or a `$` path, so nothing a person reads and nothing from the
 * page or the reader reaches the site through one.
 *
 * NAMES AND SPECS ARE IN THE SEAL, as `site_words`, so a site that drops or
 * reshapes a word has every saved tree read again.
 *
 * ---------------------------------------------------------------------------
 * A SITE'S OWN BEHAVIOR VERBS (M1 Part 15)
 * ---------------------------------------------------------------------------
 * L830, 2026-11-06 (BlueFusionMetrics' P15-Q1 to Q13, all A; the shape in
 * L830toCR2075.md 2026-11-06 ~08:35). `{behavior <verb> ...}` took the
 * engine's three verbs only (choice, tip, dismiss, phpBible's), so a site's
 * own interactions - reveal an answer, step through a list - had no verb. A
 * site registers each with behavior(): its name and its fields, each of one
 * KIND the engine reads and checks for shape:
 *
 *     class    one quoted class name: a letter, then letters, digits, - and
 *              _, at most MAX_CLASS characters. Not a selector, so a verb
 *              can only name what the sheet itself marks
 *     name     a bare name: an action of the sheet's own, say
 *     dotted   table.column, 2 to 4 names joined by dots
 *     strings  1 to SheetExpression::MAX_LIST quoted values, none empty, no
 *              two alike, as {field}'s `choices`
 *
 * THE ENGINE PERFORMS NOTHING, for its own three verbs or a site's.
 * SheetWalker::behaviors() hands a parsed sheet's declarations to the site;
 * what a verb does, and whether its fields fit the page, is the site's.
 *
 * NAMES AND SPECS ARE IN THE SEAL, as `behaviors`.
 *
 * ---------------------------------------------------------------------------
 * COLUMNS EVERY TABLE OF THE SITE HAS, READ AND NEVER WRITTEN (1.6.0)
 * ---------------------------------------------------------------------------
 * L830, 2026-11-07 ~10:35 proposal; Danny's go 2026-11-09 09:51 (his
 * BlueFusionMetrics P15-Q14 A). A site that builds a sheet's tables itself
 * adds columns of its own to every one of them: an id, the time a row was
 * made. A sheet could print `{row.id}`, but a {data} could not order, filter,
 * key or summarise by one, because SheetInstaller::verify() held every column
 * a {data} names to install.cbs, and install.cbs cannot declare a column the
 * site adds. A page that keeps the latest of several rows needs exactly that:
 * `{data seen from answer order id index question}`.
 *
 * siteColumn() names such a column and its type. A {data} may then name it in
 * `where`, `order`, `index`, `group` and the summary words, as it names a
 * declared column. NOTHING IN A SHEET WRITES ONE: install.cbs may not declare
 * it, add it, key on it or {load} into it, and actions.cbs may not name it in
 * `fields`, `with` or `beside`, give it a {field} block or match on it. Each
 * is refused at its line with one sentence (SheetInstaller::siteColumn()).
 * Filling it is the site's.
 *
 * NAMES AND TYPES ARE IN THE SEAL, as `columns` (last key).
 *
 * ---------------------------------------------------------------------------
 * THE ENGINE OWNS NO VARIABLES
 * ---------------------------------------------------------------------------
 * `$book`, `$chapter` and `$day` are phpBible's words; BlueFusionMetrics will
 * have `$project` and `$task`. Until 4b the engine held phpBible's in two
 * lists that described them twice: SheetQuery::CONTEXT (what a `where` may
 * compare, and the fields) and Sheets::SLOT_VARS (which variables a slot is
 * fired with). Two lists that must agree drift, so a host now registers each
 * variable once, and names registered variables for each slot it fires.
 *
 * `$date` WAS RENAMED `$day` IN THE SAME MOVE, for the reason |date became
 * |day: it is a year-less day of the year, and `date` stays free for a host's
 * real date and time.
 *
 * THE ENGINE'S OWN FILTERS LIVE HERE TOO, as ENGINE_FILTERS, rather than in
 * the parser. One table that both owners write into is what lets a host be
 * refused AT REGISTRATION for taking an engine name (condition d) without
 * loading the parser on every request: phpBible registers at boot and loads
 * the parser only when a sheet is actually read.
 *
 * ---------------------------------------------------------------------------
 * THE SEAL IS WHAT KEEPS THE LISTS CLOSED
 * ---------------------------------------------------------------------------
 * Every refusal the parser makes — "`sprocket` is not a filter" — depends on
 * the list being closed when the sheet is read. A list that could still grow
 * after a sheet was accepted would make acceptance depend on load order. So
 * the first parse seals the registry, and a registration after that throws.
 *
 * THE SEAL'S HASH GOES INTO THE SAVED-TREE STAMP (condition a). A tree parsed
 * under one set of words would otherwise go on being served after the host
 * upgraded and dropped a filter, because nothing reads the sheet again. The
 * hash covers everything parsing and binding read — names, specs, `returns`,
 * the variables, the slots (category and variables), the column types, the
 * load scopes, the page kinds and the part names —
 * and not the callables, which cannot be hashed meaningfully and do not
 * affect what a parse accepts.
 *
 * A CHANGE THAT MAKES THE PARSER REFUSE MORE MUST CHANGE THE STAMP (L830,
 * 2026-10-02, M3). Otherwise the new refusal runs only on sheets somebody
 * happens to edit, and a saved tree it should refuse goes on being served.
 * 4a.1's refusal of a text filter after a markup one read ENGINE_MARKUP, which
 * the hash did not cover; since 4b it does, as `engine_markup`. words() is the
 * exact array hashed, so a check can see what is in it. A refusal written as
 * parser code is in no list, so it bumps RULES instead (M4, 4b.1).
 *
 * ---------------------------------------------------------------------------
 * A HOST FILTER CAN MAKE MARKUP, BUT NEVER MORE THAN THE SLOT ALLOWS
 * ---------------------------------------------------------------------------
 * `returns` is 'text' unless the registration says 'markup' (condition b).
 * The walker escapes text. Markup is not escaped, and is passed through
 * SheetMarkup::sanitize() for the slot instead, so a host's markup filter is
 * held to the same allowlist as a sheet's own literals and a plugin's stored
 * notes. The escaping guarantee does not depend on host code being careful.
 */

declare(strict_types=1);

namespace CodeBaseEngine;

require_once __DIR__ . '/SheetHost.php';
require_once __DIR__ . '/SheetShim.php';

final class SheetRegistry
    {
    /**
     * The engine's own filters: names, and what each takes.
     *
     * Moved here from SheetParser::FILTERS on 2026-10-01; the reasoning that
     * shaped each entry is in SheetParser's notes above filter().
     *
     *     arg       null, 'number' or 'string' — the positional argument
     *     required  whether the filter is refused without it
     *     wants     what the fault calls that argument
     *     example   the shape the fault prints
     *     options   keyword => 'string' | 'number' | a closed list of names
     *
     * TWELVE SINCE M1 PART 7 (2026-10-28): the six number filters below.
     * SIX SINCE CBE1 PART 6 (L830, 2026-10-27; Q4 A). The seventh formatted
     * a year-less day of the year, phpBible's devotional column, and was
     * phpBible's word: it is registered by phpBible's host file now, like
     * its other filters (the code is in the CHANGELOG, Part 6). Its name and
     * `date` are both free for any host.
     */
    private const ENGINE_FILTERS = [
        'pad'      => [
            'arg'      => 'number',
            'required' => true,
            'wants'    => 'a width',
            'example'  => '{$s|pad 4}',
            'options'  => ['with' => 'string', 'side' => ['left', 'right']],
        ],
        'upper'    => [],
        'lower'    => [],
        'trim'     => [],
        'number'   => [
            'arg'      => 'number',
            'required' => false,
            'wants'    => 'a number of decimal places',
            'example'  => '{$n|number 2}',
            'options'  => ['point' => 'string', 'group' => 'string'],
        ],
        'sanitize' => [],
        // THE NUMBER FILTERS (M1 Part 7, 2026-10-28; CQ2 A, P-5 A). `value`
        // is an argument kind only the engine's own filters have: a number
        // literal or a path to one single value, checked by the parser as a
        // printed path is. checkSpec() does not offer it to a host.
        'plus'       => [
            'arg'      => 'value',
            'required' => true,
            'wants'    => 'a number, or a path to one',
            'example'  => '{$n|plus 1}',
        ],
        'minus'      => [
            'arg'      => 'value',
            'required' => true,
            'wants'    => 'a number, or a path to one',
            'example'  => '{$n|minus 1}',
        ],
        'times'      => [
            'arg'      => 'value',
            'required' => true,
            'wants'    => 'a number, or a path to one',
            'example'  => '{$n|times 2}',
        ],
        'over'       => [
            'arg'      => 'value',
            'required' => true,
            'wants'    => 'a number, or a path to one',
            'example'  => '{$n|over 2}',
        ],
        'percent_of' => [
            'arg'      => 'value',
            'required' => true,
            'wants'    => 'a number, or a path to one',
            'example'  => '{done.count|percent_of all.count}',
        ],
        'rounded'    => [
            'arg'      => 'number',
            'required' => true,
            'wants'    => 'a number of decimal places, at most 10',
            'example'  => '{$n|rounded 2}',
        ],
    ];

    /** The most decimal places `|rounded` takes (M1 Part 7; a parser refusal, RULES 10). */
    public const MAX_ROUNDED = 10;

    /**
     * The engine's filters whose result is markup. Every other engine filter
     * returns text. A host says which its own return when it registers them.
     */
    private const ENGINE_MARKUP = ['sanitize'];

    /** Filled in for every filter that does not state them. */
    private const DEFAULTS = [
        'arg'      => null,
        'required' => false,
        'wants'    => '',
        'example'  => '',
        'options'  => [],
    ];

    /**
     * THE PARSER'S RULES, AS A NUMBER. Bumped by any change that makes the
     * parser refuse more in CODE rather than in a list (L830, 2026-10-05, M4).
     *
     * M3 put every list the parser reads into the seal, so a list change
     * reaches saved trees by itself. A refusal written as parser code changes
     * nothing in those lists, so without this a saved tree the new rule
     * should refuse would go on being served. It is in words(), so bumping it
     * changes every stamp and every saved tree is read again. The CHANGELOG's
     * "How it reaches saved trees" line names the bump.
     *
     *     1   everything up to change 4b
     *     2   4b.1: a `$variable` in a body is checked against its registered
     *         fields (V1) and its slot's variables (V2)
     *     3   G4 step 5: `{page}` is read; a `{data}` name may not equal a set
     *         a host supplies; a host set is read only by walking it, and a
     *         row of one only by its declared columns
     *     4   G4 step 7b: `{part <name>}` is read, inside a {page} only; a part
     *         the kind does not declare is refused, a row part outside a walk
     *         over its set is refused, and a part may not sit inside a tag
     *     5   M1 Part 1 (L830, 2026-10-21): a printed value may not follow < or
     *         </, stand where an attribute name goes, sit in an unquoted
     *         value, or carry a markup filter inside a tag; an href or src may
     *         not hold an {if}, {unless} or {each}, and one built from a
     *         printed value must be that value alone or start with written
     *         text that fixes where it goes. Whole-address prints are marked
     *         and written addresses with a scheme are listed on the block.
     *     6   M1 Part 2 (L830, 2026-10-21): `{on <slot>}` for a slot nobody
     *         registered is refused; under a host's load scope a `where` may
     *         name only the scope's variables; `text N` above its type's
     *         `length` is refused.
     *     7   CBE1 Part 2 (L830, 2026-10-26): |pad's `with ""` is refused (an
     *         empty fill made str_pad() throw on PHP 8 and return null on
     *         7.4).
     *     8   CBE1 Part 3 (L830, 2026-10-26): size limits (a sheet over
     *         SheetLexer::MAX_BYTES; blocks nested past SheetParser::
     *         MAX_NESTING; a condition or path nested past SheetExpression::
     *         MAX_DEPTH or joined past MAX_JOINS; a list past MAX_LIST); a
     *         column name that is not a name (a quoted one may carry only
     *         what a bare one can) or is longer than 64; a {load} path with
     *         "://" in it or starting "phar:".
     *     9   CBE1 Part 6 (L830, 2026-10-27): {load} no longer takes `books`
     *         (a type's `fill` converter replaces it, Q-P3 A), so a sheet
     *         that writes it is refused as an attribute {load} does not have.
     *    10   M1 Part 7 (L830, 2026-10-28): summary words in {data} (R1-R7 of
     *         L830toCR2075.md 10-28 ~11:50: `count` takes a name; `group`
     *         needs a summary word and may not be a summary word's name;
     *         `index` and `order` in a summary are limited; a one-row summary
     *         is read only by its fields; a field step on a set with no
     *         `index` that is not a one-row summary is refused); a number
     *         filter's path argument is checked as a printed path; `rounded`
     *         above MAX_ROUNDED is refused.
     *    11   M1 Part 8 (L830, 2026-10-28): `{action}` and `{field}` are read
     *         (an action's kind, table, fields, allow, rows and log; a
     *         field's required, length, between, one_of and choices, each at
     *         most once, with their shape rules); `owned` is a line of a
     *         {table} base block and no longer a bare column name; a part
     *         registered as taking an action must name exactly one, and a
     *         part that takes nothing still refuses anything after its name.
     *    12   M1 Part 11 (L830, 2026-11-02): `{on <event>}` is a reaction (one
     *         `run`, `with <column> = $event.<value>` lines, no body, one per
     *         event in a sheet); `{cleanup <table>}` is read (`older N days`,
     *         a `where` with no `$` path, one per table); `with <column> =
     *         <path>` in {action} (not on remove, not a column in `fields`,
     *         a column once); `one_of <table> matching <column>` in {field}.
     *    13   M1 Part 12 (L830, 2026-11-03): a site's own words in {action}
     *         and {field} (word()) are read: at most once a block; an action
     *         word only on the kinds it was registered for; a word that takes
     *         nothing refuses anything after it, and one that takes words
     *         refuses nothing after it, a `$` path, a quoted string, an empty
     *         group, anything not a name, dotted name or unsigned whole
     *         number, and more than MAX_WORD_ITEMS items.
     *    14   M1 Part 15 (L830, 2026-11-06): a site's own behavior verbs
     *         (behavior()) are read: a field the verb does not take, a value
     *         of the wrong kind (a class that is not a class name, at most
     *         MAX_CLASS) and a missing required field are refused at the
     *         line. `beside <column>` in {action} (at most once; not on
     *         remove; not a column in `fields` or a `with`). A part node
     *         inside an {each} over a {data} set carries `within`, the
     *         innermost such set.
     *    15   1.6.0 (L830, 2026-11-09): a site's own columns (siteColumn())
     *         are readable in a {data} (`where`, `order`, `index`, `group`,
     *         the summary words) and refused wherever a sheet would write
     *         one: a {table} column, a migration's `add`, a key, a {load}
     *         column; {action}'s `fields`, `with` and `beside`; a {field}
     *         block and its `matching`. verify() refuses less and the
     *         installer and SheetActions refuse more.
     *    16   1.7.0 (L830, 2026-11-14, BlueFusionMetrics M2 Part 1): a
     *         {data}'s `from` may name another plugin's table,
     *         `<plugin>.<table>`, the plugin half lower-case letters and
     *         digits with single hyphens between them (the lexer's `hname`);
     *         a hyphenated name is refused anywhere else, and the plugin half
     *         refused in any other shape. verify() refuses such a set unless
     *         the host (SheetHostReads) lets the reading plugin read it, and
     *         checks it against the owner's columns; SheetLoader asks again
     *         on every read, saved trees included.
     *    17   1.8.0 (L830, 2026-11-19, BlueFusionMetrics M2 Part 4, 4c-Q1 A):
     *         a reaction's `with` may read `$event.row.<column>`, a column of
     *         the row the event is about, kept in the node as `row.<column>`;
     *         refused when the event carries no `row`, in an {action}'s
     *         `with`, and with anything but one name after `$event.row.`.
     *         SheetActions refuses it unless exactly one table's actions in
     *         the same sheets `log` the event, the column is declared there,
     *         and it is of the type of the column it fills.
     *    18   1.9.0 (L830, 2026-11-23, BlueFusionMetrics M2 Part 7, P7-Q2 A):
     *         a {data}'s `index` takes one column or two, separated by a
     *         comma (three, an empty half and the same column twice refused;
     *         two refused in a summary), kept as a list of two; `set[a, b]`
     *         is one step holding `keys`. Refused once the whole sheet is
     *         read: two keys on a set with one column or none, a loop's
     *         name, a set the host supplies or a name that is no {data} set,
     *         or after another step; one key, a dot or {each} on a set
     *         indexed by two columns. verify() checks each column.
     *    19   1.11.0 (CR2075, 2026-12-07, G4 7c; agreed L830 12-07 ~12:10):
     *         `{slot <name>}` in a {page} body fires a slot the kind lists
     *         in its `slots`. Refused: outside a {page}; a slot the kind
     *         does not list; anything after the name; a `row <set>` slot
     *         outside a walk over that set; inside a tag. <details> and
     *         <summary> are written in `page` (no refusal removed: a sheet
     *         that parsed before parses the same).
     *    20   1.12.0 (CR2075, 2026-12-07, G2; agreed L830 12-07 ~14:25):
     *         `anchor from <a>[, <b>] to <c>[, <d>]` in a {data} block.
     *         Refused: a missing `from` or `to`, an empty half, more than
     *         two columns at an end, a column twice at one end, ends of
     *         different sizes; `anchor` with `index` or with a summary; a
     *         set named `anchor`; on an anchored set, a dot, a different
     *         number of keys, a key that is printed or followed by more.
     *         verify() refuses a column that is not a whole number.
     *    21   1.13.0 (CR2075, 2026-12-08, BlueFusionMetrics E2 decision 17
     *         A; agreed L830 12-08 ~09:30): one key on a set indexed by two
     *         columns, `set[<a>]`, is the list of its rows with that first
     *         value, walked with {each} or tested alone in an {if} (the
     *         1.9.0 refusal of one key lifted). Refused: a dot or any step
     *         after it, printing it, comparing it, a filter, a key or `in`
     *         over it. An anchored key is held to the same rule, so a
     *         comparison or `in` over one, which 1.12.0 parsed, is refused.
     *         A first-key or anchored walk gives a part its `within`.
     */
    public const RULES = 21;

    /** The longest class name a behavior's `class` field takes (M1 Part 15; a parser refusal, RULES 14). */
    public const MAX_CLASS = 64;

    /**
     * THE ENGINE'S OWN BEHAVIOR VERBS, by name (M1 Part 15). Their fields
     * are SheetParser::BEHAVIOR_VERBS', unchanged since 2026-09-01; the names
     * are here so behavior() can refuse them without loading the parser.
     * 3160 checks the two lists agree.
     */
    private const ENGINE_BEHAVIORS = ['choice', 'tip', 'dismiss'];

    /** What a site behavior's field may be (M1 Part 15): the shapes the parser reads. */
    private const BEHAVIOR_KINDS = ['class', 'name', 'dotted', 'strings'];

    /** What a site behavior's registration may say, and what one field's may. */
    private const BEHAVIOR_KEYS = ['fields'];

    private const BEHAVIOR_FIELD_KEYS = ['kind', 'required'];

    /** The most items a site word's line may carry (M1 Part 12; a parser refusal, RULES 13). */
    public const MAX_WORD_ITEMS = 32;

    /**
     * THE ENGINE'S OWN KEYWORDS IN EACH BLOCK A SITE WORD MAY STAND IN (M1
     * Part 12). word() refuses them, so a site cannot change what `table` or
     * `required` means; the parser reads them from here, so the two lists
     * cannot drift.
     */
    private const BLOCK_KEYWORDS = [
        'action' => ['kind', 'table', 'fields', 'with', 'beside', 'allow', 'rows', 'log'],
        'field'  => ['required', 'length', 'between', 'one_of', 'choices'],
    ];

    /** The action kinds an action word may stand on, in the engine's order. */
    private const ACTION_KINDS = ['add', 'change', 'remove', 'set'];

    /** What a site word's registration may say (M1 Part 12). */
    private const WORD_KEYS = ['on', 'kinds', 'takes'];

    /** What a site word may carry after its name: nothing, or names and numbers. */
    private const WORD_TAKES = [null, 'words'];

    /**
     * The markup categories a page kind may name: SheetMarkup's, by name.
     *
     * A COPY OF THE NAMES ONLY, because the registry loads at boot and
     * SheetMarkup loads with the parser. 2760 checks the two lists agree, so
     * a category added there and not here is a failing check, not a drift.
     */
    private const MARKUP_CATEGORIES = ['none', 'phrasing', 'flow', 'page'];

    /**
     * PAGE KINDS ONLY: a slot never takes these (L830, 2026-10-05). slot()
     * refuses them since M1 Part 2. 2760 checks it matches
     * SheetMarkup::pageOnly().
     */
    private const PAGE_ONLY_CATEGORIES = ['page'];

    /**
     * THE ENGINE'S LOAD SCOPES. They mean the same in every host - fetched
     * for the whole draw, `demand` named for the day it waits until first
     * use - so a host may not register either name, and neither limits what
     * a `where` names.
     */
    private const ENGINE_SCOPES = ['request', 'demand'];

    /** What a column type's registration may say, and what it says when it does not. */
    private const TYPE_DEFAULTS = [
        'length' => null,
        'number' => false,
        'refers' => null,
        'fill'   => null,
        'row'    => false,
    ];

    /** What a page kind's registration may say, and what it says when it does not. */
    private const PAGE_DEFAULTS = [
        'variables' => [],
        'sets'      => [],
        'markup'    => 'flow',
        'parts'     => [],
        'slots'     => [],
    ];

    /**
     * How wide each category is, for a slot fired on a page (1.11.0): a slot
     * is refused on a kind narrower than itself, so a `flow` slot cannot fire
     * on a `phrasing` page. `page` is a kind's only; no slot has it.
     */
    private const CATEGORY_WIDTH = ['none' => 0, 'phrasing' => 1, 'flow' => 2, 'page' => 3];

    /** What a variable registration may say, and what it says when it does not. */
    private const VARIABLE_DEFAULTS = [
        'scalar' => true,
        'fields' => [],
    ];

    private static ?SheetHost $host = null;

    /** @var array<string,array{spec:array<string,mixed>,returns:string,call:callable}> */
    private static array $filters = [];

    /** @var array<string,array{scalar:bool,fields:array<int,string>}> name => spec */
    private static array $variables = [];

    /** @var array<string,array{category:string,variables:array<int,string>}> slot => its category and variables, in firing order */
    private static array $slots = [];

    /** @var array<string,array{sql:string,length:?int,number:bool,refers:?string,row:bool}> column type => spec */
    private static array $types = [];

    /** @var array<string,array<int,string>> event => the values it carries, in the order registered (M1 Part 11) */
    private static array $events = [];

    /**
     * @var array<string,array<string,array<string,mixed>>> 'action' or 'field' => word => its spec, in the order
     *      registered (M1 Part 12): an action word's is ['kinds' => [...], 'takes' => null|'words'], a field word's
     *      ['takes' => null|'words']
     */
    private static array $siteWords = ['action' => [], 'field' => []];

    /**
     * @var array<string,array{fields:array<string,array{kind:string,required:bool}>}> verb => its fields, in the
     *      order given (M1 Part 15)
     */
    private static array $behaviors = [];

    /** @var array<string,string> column => its registered type: columns every table of the site has (1.6.0) */
    private static array $siteColumns = [];

    /**
     * @var array<string,callable> column type => its fill converter (CBE1 Part 6). Kept apart from $types
     *      because $types is in the seal and a callable cannot be hashed; see type().
     */
    private static array $fills = [];

    /** @var array<string,array<int,string>> host load scope => the variables a `where` under it may name */
    private static array $scopes = [];

    /** @var array<string,array{variables:array<int,string>,sets:array<string,array<int,string>>,markup:string,parts:array<string,string>}> kind => spec */
    private static array $pages = [];

    /** @var array<string,callable> part name => the callable that draws it */
    private static array $parts = [];

    /** @var array<string,?string> part name => what it takes after its name: null (nothing) or 'action' (M1 Part 8) */
    private static array $partTakes = [];

    /** What a part's registration may say (M1 Part 8), and what it says when it does not. */
    private const PART_DEFAULTS = [
        'takes' => null,
    ];

    /** What a part may take after its name: one value today. */
    private const PART_TAKES = ['action'];

    /**
     * The host's callable that fires a slot placed on a page (1.11.0), or
     * null when the host fires none. Outside the seal, as a part's callable
     * is: a callable cannot be hashed, and what a sheet may write does not
     * depend on it.
     *
     * @var callable|null
     */
    private static $slotFire = null;

    private static ?string $hash = null;

    /**
     * The host's services. Once, before the seal.
     *
     * TWICE IS REFUSED rather than the second winning, because two hosts in
     * one process is a fault in the program and not a choice to make quietly.
     */
    public static function host(SheetHost $host): void
        {
        self::refuseIfSealed('a host');

        if (self::$host !== null)
            {
            throw new \LogicException('A sheet host is already registered (' . get_class(self::$host) . ').');
            }

        self::$host = $host;
        }

    /**
     * A host filter: its name, what it takes, the callable, and what it returns.
     *
     * The callable is fn(mixed $value, mixed $arg, array $options,
     * SheetFilterCall $call): string. It refuses a value by throwing, with the
     * message the author should read; see SheetFilterCall for the one fault
     * that does not refuse.
     *
     * @param array<string,mixed> $spec    arg, required, wants, example, options
     * @param 'text'|'markup'     $returns
     */
    public static function filter(string $name, array $spec, callable $call, string $returns = 'text'): void
        {
        self::refuseIfSealed('the filter `' . $name . '`');

        if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1)
            {
            throw new \InvalidArgumentException('`' . $name . '` cannot be a filter name: lower-case letters, digits and _ only, starting with a letter.');
            }

        if (isset(self::ENGINE_FILTERS[$name]))
            {
            throw new \InvalidArgumentException('`' . $name . '` is one of the engine\'s own filters and cannot be registered by a host.');
            }

        if (isset(self::$filters[$name]))
            {
            throw new \InvalidArgumentException('The filter `' . $name . '` is already registered.');
            }

        if ($returns !== 'text' && $returns !== 'markup')
            {
            throw new \InvalidArgumentException('A filter returns \'text\' or \'markup\', not \'' . $returns . '\'.');
            }

        self::$filters[$name] = [
            'spec'    => self::checkSpec($name, $spec),
            'returns' => $returns,
            'call'    => $call,
        ];
        }

    /**
     * A variable the host's sheets may read: its name, and what it holds.
     *
     *     scalar  true (the default) when `$name` is a value of its own, as
     *             `$chapter` is; false for a record read only by its fields,
     *             as `$book` is — `where book = $book` is refused naming the
     *             fields
     *     fields  the names `$name.field` may use; a record only
     *
     * A RECORD WITH NO FIELDS IS REFUSED: nothing could ever be read from it.
     * A SINGLE VALUE WITH FIELDS IS REFUSED TOO (V3): it is one or the other.
     *
     * @param array<string,mixed> $spec scalar, fields
     */
    public static function variable(string $name, array $spec = []): void
        {
        self::refuseIfSealed('the variable `$' . $name . '`');

        if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1)
            {
            throw new \InvalidArgumentException('`' . $name . '` cannot be a variable name: lower-case letters, digits and _ only, starting with a letter.');
            }

        if (isset(self::$variables[$name]))
            {
            throw new \InvalidArgumentException('The variable `$' . $name . '` is already registered.');
            }

        $unknown = array_diff(array_keys($spec), array_keys(self::VARIABLE_DEFAULTS));

        if ($unknown !== [])
            {
            throw new \InvalidArgumentException('The variable `$' . $name . '` names ' . implode(', ', $unknown)
                . ', which a variable spec does not have. It has: ' . implode(', ', array_keys(self::VARIABLE_DEFAULTS)) . '.');
            }

        $spec += self::VARIABLE_DEFAULTS;

        if (!is_bool($spec['scalar']) || !is_array($spec['fields']) || !array_is_list($spec['fields']))
            {
            throw new \InvalidArgumentException('The variable `$' . $name . '` has a spec of the wrong shape: scalar is true or false, fields is a list of names.');
            }

        foreach ($spec['fields'] as $field)
            {
            if (!is_string($field) || preg_match('/^[a-z_][a-z0-9_]*$/i', $field) !== 1)
                {
                throw new \InvalidArgumentException('The variable `$' . $name . '` has a field that is not a name: letters, digits and _ only.');
                }
            }

        if (count(array_unique($spec['fields'])) !== count($spec['fields']))
            {
            throw new \InvalidArgumentException('The variable `$' . $name . '` names a field twice.');
            }

        if (!$spec['scalar'] && $spec['fields'] === [])
            {
            throw new \InvalidArgumentException('The variable `$' . $name . '` has no value of its own and no fields, so nothing could be read from it.');
            }

        // A SINGLE VALUE HAS NO FIELDS (L830, 2026-10-05, V3). `$chapter` was
        // registered as a number with a field `.initial`; the theme fires it
        // as an int, so the field could never resolve, and fired as an array
        // the plain value could not bind in a `where`. One of the two cannot
        // work, so the shape is refused: register a record whose fields
        // include the plain value instead.
        if ($spec['scalar'] && $spec['fields'] !== [])
            {
            throw new \InvalidArgumentException('The variable `$' . $name . '` is a single value, so it cannot also have fields. Register it as a record (scalar false) and make its plain value one of the fields.');
            }

        self::$variables[$name] = ['scalar' => $spec['scalar'], 'fields' => $spec['fields']];
        }

    /**
     * A slot the host fires: its markup category and its variables.
     *
     *     category   none, phrasing or flow: SheetMarkup's categories, less
     *                the page-only ones. It follows from WHERE THE THEME
     *                FIRES THE SLOT (inside a <p>, in the <head>), which only
     *                the host knows; that is why the table left SheetMarkup.
     *     variables  registered names, in the order the host fires them
     *
     * EVERY NAME MUST BE A REGISTERED VARIABLE, so a slot cannot promise a
     * variable no sheet could be told about. Register the variables first.
     *
     * THE ORDER IS THE HOST'S ARGUMENT ORDER, and today Sheets.php uses it to
     * turn a hook's positional arguments into names. Condition (e) puts that
     * step in the host; it moves there with the bind() service (E4), and the
     * list stays as the record of what a slot supplies.
     *
     * REPLACES slotVariables() (M1 Part 2). A slot nobody registered is
     * refused when a sheet binds it (P2-Q1 A), so every slot a host's sheets
     * may use is registered here, including slots no theme fires yet.
     *
     * @param array<int,string> $variables
     */
    public static function slot(string $name, string $category, array $variables = []): void
        {
        self::refuseIfSealed('the slot `' . $name . '`');

        if (preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*$/', $name) !== 1)
            {
            throw new \InvalidArgumentException('`' . $name . '` cannot be a slot name: lower-case words joined by dots, each word letters, digits and _, starting with a letter.');
            }

        if (isset(self::$slots[$name]))
            {
            throw new \InvalidArgumentException('The slot `' . $name . '` is already registered.');
            }

        // `{on <name>}` IS A REACTION FOR AN EVENT AND A SLOT OTHERWISE (M1
        // Part 11), so one name cannot be both: the sheet could not say which.
        if (isset(self::$events[$name]))
            {
            throw new \InvalidArgumentException('`' . $name . '` is already registered as an event, so it cannot also be a slot:'
                . ' `{on ' . $name . '}` would not say which it means.');
            }

        if (in_array($category, self::PAGE_ONLY_CATEGORIES, true))
            {
            throw new \InvalidArgumentException('The slot `' . $name . '` names the markup category `' . $category
                . '`, which is for page kinds only. A slot takes ' . implode(', ', self::slotCategories()) . '.');
            }

        if (!in_array($category, self::slotCategories(), true))
            {
            throw new \InvalidArgumentException('The slot `' . $name . '` names a markup category that does not exist. A slot takes '
                . implode(', ', self::slotCategories()) . '.');
            }

        self::checkVariableList('The slot `' . $name . '`', $variables);

        self::$slots[$name] = ['category' => $category, 'variables' => $variables];
        }

    /**
     * A column type: what install.cbs writes, and what it is underneath.
     *
     *     $sql    the column's type in the host's database, as the engine's
     *             own installer writes it: `smallint unsigned`, `varchar(%d)`.
     *             Letters, digits, spaces, parentheses, commas and `%d` only,
     *             because it is pasted into a CREATE TABLE.
     *     length  the largest N `text N` may give; the type then takes a
     *             length, and $sql holds one `%d` where it goes. Absent, the
     *             type takes none and $sql holds no `%`.
     *     number  true for a type whose values are numbers (P2-Q3 A), so a
     *             later change can refuse a sum over text at parse
     *     refers  the host table a column of this type points at. The engine
     *             passes it on in typeSpec() and never acts on it; a host that
     *             builds its own tables (BlueFusionMetrics, P-2 A) adds the
     *             foreign key
     *     fill    a converter the installer calls for each value a {load}
     *             puts in a column of this type (CBE1 Part 6, Q-P3 A):
     *             fn(string $value, array $load, SheetFillCall $call), giving
     *             back the value to store (int, float, string or null), or
     *             throwing with the message the sheet's author should read.
     *             It must give the same answer for the same input: it runs
     *             once on every value before any table is touched and again
     *             while inserting. The engine skips null and '' without
     *             calling it. It opens files only through $call->file().
     *     row     true for a type whose value is a row of the plugin's own
     *             tables (M1 Part 11, P9-Q11 A). `one_of` stands only on a
     *             column of such a type, and an event's `row` value goes only
     *             into one. The site decides what the value is (an id); the
     *             engine only knows which types say so.
     *
     * `fill` IS NOT IN THE SEAL, as filters' callables are not: it changes
     * what is stored, not what a sheet may say. typeSpec() leaves it out;
     * typeFill() hands it to the installer.
     *
     * @param array<string,mixed> $spec length, number, refers, fill
     */
    public static function type(string $name, string $sql, array $spec = []): void
        {
        self::refuseIfSealed('the column type `' . $name . '`');

        if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1)
            {
            throw new \InvalidArgumentException('`' . $name . '` cannot be a column type: lower-case letters, digits and _ only, starting with a letter.');
            }

        if (isset(self::$types[$name]))
            {
            throw new \InvalidArgumentException('The column type `' . $name . '` is already registered.');
            }

        $unknown = array_diff(array_keys($spec), array_keys(self::TYPE_DEFAULTS));

        if ($unknown !== [])
            {
            throw new \InvalidArgumentException('The column type `' . $name . '` names ' . implode(', ', $unknown)
                . ', which a column type does not have. It has: ' . implode(', ', array_keys(self::TYPE_DEFAULTS)) . '.');
            }

        $spec += self::TYPE_DEFAULTS;
        $what  = 'The column type `' . $name . '`';

        if (preg_match('/^[a-z][a-z0-9 (),%]*$/i', $sql) !== 1 || preg_match('/%(?!d)/', $sql) === 1)
            {
            throw new \InvalidArgumentException($what . ' is not something a CREATE TABLE could read: letters, digits,'
                . ' spaces, parentheses, commas and %d only, starting with a letter.');
            }

        if ($spec['length'] !== null && (!is_int($spec['length']) || $spec['length'] < 1))
            {
            throw new \InvalidArgumentException($what . ' has a length that is not a whole number of at least 1.');
            }

        if ($spec['length'] !== null && substr_count($sql, '%d') !== 1)
            {
            throw new \InvalidArgumentException($what . ' takes a length, so its sql holds %d once, where the length goes: varchar(%d).');
            }

        if ($spec['length'] === null && str_contains($sql, '%'))
            {
            throw new \InvalidArgumentException($what . ' has %d in its sql and no length, so nothing could fill it. Give it a length, or write the size out.');
            }

        if (!is_bool($spec['number']))
            {
            throw new \InvalidArgumentException($what . ' has a `number` that is not true or false.');
            }

        if ($spec['refers'] !== null && (!is_string($spec['refers']) || preg_match('/^[a-z][a-z0-9_]*$/', $spec['refers']) !== 1))
            {
            throw new \InvalidArgumentException($what . ' refers to something that is not a table name: lower-case letters, digits and _ only.');
            }

        if (!is_bool($spec['row']))
            {
            throw new \InvalidArgumentException($what . ' has a `row` that is not true or false.');
            }

        if ($spec['fill'] !== null && !is_callable($spec['fill']))
            {
            throw new \InvalidArgumentException($what . ' has a `fill` that is not something PHP can call: fn(string $value,'
                . ' array $load, SheetFillCall $call).');
            }

        if ($spec['fill'] !== null)
            {
            self::$fills[$name] = $spec['fill'];
            }

        self::$types[$name] = [
            'sql'    => $sql,
            'length' => $spec['length'],
            'number' => $spec['number'],
            'refers' => $spec['refers'],
            'row'    => $spec['row'],
        ];
        }

    /**
     * An event the site reports: its name, and the values it carries.
     *
     *     $name    a dotted name, as a slot's is: `member.added`
     *     $values  plain names, in the order the site hands them over: the
     *              `$event.<value>` a reaction may write. A reaction puts a
     *              value into a column whose type has the value's name, or,
     *              for `row`, a type registered with `row` (SheetActions)
     *
     * A sheet reacts with `{on <name> run <action> with <column> =
     * $event.<value>}` (M1 Part 11). The engine checks the reaction and runs
     * nothing: when, as whom and what a refusal does are the site's.
     *
     * REFUSED: a name registered as a slot (the block name decides by
     * registration, so it cannot be both), a second registration, an event
     * that carries nothing (no reaction could fill a row from it), and a
     * value named twice. Names and values are in the seal.
     *
     * @param array<int,string> $values
     */
    public static function event(string $name, array $values): void
        {
        self::refuseIfSealed('the event `' . $name . '`');

        if (preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*$/', $name) !== 1)
            {
            throw new \InvalidArgumentException('`' . $name . '` cannot be an event name: lower-case words joined by dots, each word letters, digits and _, starting with a letter.');
            }

        if (isset(self::$events[$name]))
            {
            throw new \InvalidArgumentException('The event `' . $name . '` is already registered.');
            }

        if (isset(self::$slots[$name]))
            {
            throw new \InvalidArgumentException('`' . $name . '` is already registered as a slot, so it cannot also be an event:'
                . ' `{on ' . $name . '}` would not say which it means.');
            }

        if (!array_is_list($values) || $values === [])
            {
            throw new \InvalidArgumentException('The event `' . $name . '` takes a list of the values it carries, at least one:'
                . ' a reaction fills a row from them, so an event that carries none could start nothing.');
            }

        foreach ($values as $value)
            {
            if (!is_string($value) || preg_match('/^[a-z][a-z0-9_]*$/', $value) !== 1)
                {
                throw new \InvalidArgumentException('The event `' . $name . '` carries a value that is not a name: lower-case letters, digits and _ only, starting with a letter.');
                }
            }

        if (count(array_unique($values)) !== count($values))
            {
            throw new \InvalidArgumentException('The event `' . $name . '` names a value twice.');
            }

        self::$events[$name] = $values;
        }

    /**
     * A site's own word in {action} or {field} (M1 Part 12): its name, the
     * block it stands in, and what it may carry.
     *
     *     on     'action' or 'field' (required): the block a sheet writes it in
     *     kinds  for 'action' only: the action kinds it may stand on, a
     *            non-empty subset of add, change, remove, set; all four when
     *            left out. Kept in that order whatever order it is given in
     *     takes  null (the default: nothing after the word) or 'words': the
     *            rest of its line, as comma-separated groups of names, dotted
     *            names and unsigned whole numbers (SheetParser)
     *
     * A sheet writes it as a line of the block, at most once:
     *
     *     {action finish kind set table sitting fields finished allow quiz.take rows own
     *         at_least lrn_seconds seconds per step
     *     }
     *
     * and SheetActions::plan() hands it on, with its line, under `words`.
     *
     * THE ENGINE RUNS NOTHING FOR A WORD AND CHECKS NO MEANING: there is no
     * callable. What the word does, and whether what it carries makes sense,
     * is the site's, checked at upload from plan().
     *
     * REFUSED: a name that is not lower-case letters, digits and _ starting
     * with a letter; one of the engine's own keywords in that block (so a site
     * cannot change what `table` means); the same name twice for one block; a
     * spec key other than on, kinds, takes; `kinds` on a field word, empty, or
     * naming anything but the four; a `takes` other than null or 'words'; after
     * the seal. Names and specs are in the seal, as `site_words`.
     *
     * @param array<string,mixed> $spec on, kinds, takes
     */
    public static function word(string $name, array $spec): void
        {
        self::refuseIfSealed('the word `' . $name . '`');

        if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1)
            {
            throw new \InvalidArgumentException('`' . $name . '` cannot be a word: lower-case letters, digits and _ only, starting with a letter.');
            }

        $what    = 'The word `' . $name . '`';
        $unknown = array_diff(array_keys($spec), self::WORD_KEYS);

        if ($unknown !== [])
            {
            throw new \InvalidArgumentException($what . ' names ' . implode(', ', $unknown)
                . ', which a word does not have. It has: ' . implode(', ', self::WORD_KEYS) . '.');
            }

        $on = $spec['on'] ?? null;

        if (!is_string($on) || !isset(self::BLOCK_KEYWORDS[$on]))
            {
            throw new \InvalidArgumentException($what . ' needs `on`, the block it stands in: \'action\' or \'field\'.');
            }

        if (in_array($name, self::BLOCK_KEYWORDS[$on], true))
            {
            throw new \InvalidArgumentException('`' . $name . '` is one of the engine\'s own words in {' . $on
                . '} and cannot be registered by a site. They are: ' . implode(', ', self::BLOCK_KEYWORDS[$on]) . '.');
            }

        if (isset(self::$siteWords[$on][$name]))
            {
            throw new \InvalidArgumentException($what . ' is already registered for {' . $on . '}.');
            }

        $takes = $spec['takes'] ?? null;

        if (!in_array($takes, self::WORD_TAKES, true))
            {
            throw new \InvalidArgumentException($what . ' takes something a word cannot: `takes` is null (nothing after'
                . ' the word) or \'words\' (names, dotted names and whole numbers).');
            }

        if ($on === 'field')
            {
            if (array_key_exists('kinds', $spec))
                {
                throw new \InvalidArgumentException($what . ' stands in {field}, which has no kind: `kinds` is for words in {action} only.');
                }

            self::$siteWords['field'][$name] = ['takes' => $takes];

            return;
            }

        $kinds = $spec['kinds'] ?? self::ACTION_KINDS;

        if (!is_array($kinds) || $kinds === [] || !array_is_list($kinds)
            || count(array_filter($kinds, 'is_string')) !== count($kinds)
            || array_diff($kinds, self::ACTION_KINDS) !== [] || count(array_unique($kinds)) !== count($kinds))
            {
            throw new \InvalidArgumentException($what . ' has `kinds` that are not a list of action kinds, each once, at least one: '
                . implode(', ', self::ACTION_KINDS) . '.');
            }

        // THE ENGINE'S ORDER, so the order a site writes them in does not
        // change the seal.
        $kinds = array_values(array_intersect(self::ACTION_KINDS, $kinds));

        self::$siteWords['action'][$name] = ['kinds' => $kinds, 'takes' => $takes];
        }

    /**
     * A site's own behavior verb (M1 Part 15): its name and the fields a
     * `{behavior <name> ...}` may give.
     *
     *     fields  field name => ['kind' => ..., 'required' => true|false]:
     *             kind is one of class, name, dotted, strings (see the
     *             header); required is false when left out. Kept in the
     *             order given, which is the order a fault lists them in.
     *             A verb may take no fields at all.
     *
     *     SheetRegistry::behavior('reveal', ['fields' => [
     *         'content' => ['kind' => 'class', 'required' => true],
     *         'control' => ['kind' => 'class', 'required' => true],
     *         'within'  => ['kind' => 'class'],
     *     ]]);
     *
     * THE ENGINE PERFORMS NOTHING FOR IT AND CHECKS NO MEANING: there is no
     * callable. SheetWalker::behaviors() hands the site each declaration with
     * its fields and line; whether a class is written on the page, or a name
     * is an action the page places, is the site's.
     *
     * REFUSED: a name that is not lower-case letters, digits and _ starting
     * with a letter; one of the engine's three verbs (choice, tip, dismiss);
     * a second registration; a spec key other than `fields`; a field name
     * that is not a name, or a field spec that is not ['kind', 'required'];
     * an unknown kind; a `required` that is not true or false; after the
     * seal. Names and specs are in the seal, as `behaviors`.
     *
     * @param array<string,mixed> $spec fields
     */
    public static function behavior(string $name, array $spec = []): void
        {
        self::refuseIfSealed('the behavior `' . $name . '`');

        if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1)
            {
            throw new \InvalidArgumentException('`' . $name . '` cannot be a behavior: lower-case letters, digits and _ only, starting with a letter.');
            }

        if (in_array($name, self::ENGINE_BEHAVIORS, true))
            {
            throw new \InvalidArgumentException('`' . $name . '` is one of the engine\'s own behavior verbs and cannot be registered by a site. They are: '
                . implode(', ', self::ENGINE_BEHAVIORS) . '.');
            }

        if (isset(self::$behaviors[$name]))
            {
            throw new \InvalidArgumentException('The behavior `' . $name . '` is already registered.');
            }

        $what    = 'The behavior `' . $name . '`';
        $unknown = array_diff(array_keys($spec), self::BEHAVIOR_KEYS);

        if ($unknown !== [])
            {
            throw new \InvalidArgumentException($what . ' names ' . implode(', ', $unknown)
                . ', which a behavior does not have. It has: ' . implode(', ', self::BEHAVIOR_KEYS) . '.');
            }

        $fields = $spec['fields'] ?? [];

        if (!is_array($fields) || ($fields !== [] && array_is_list($fields)))
            {
            throw new \InvalidArgumentException($what . ' takes its fields as name => [\'kind\' => ..., \'required\' => ...].');
            }

        $kept = [];

        foreach ($fields as $field => $fieldSpec)
            {
            if (!is_string($field) || preg_match('/^[a-z][a-z0-9_]*$/', $field) !== 1)
                {
                throw new \InvalidArgumentException($what . ' has a field `' . $field
                    . '` whose name is not a name: lower-case letters, digits and _ only, starting with a letter.');
                }

            if (!is_array($fieldSpec) || array_diff(array_keys($fieldSpec), self::BEHAVIOR_FIELD_KEYS) !== [])
                {
                throw new \InvalidArgumentException($what . ' has a field `' . $field . '` whose spec is not ['
                    . implode(', ', self::BEHAVIOR_FIELD_KEYS) . '].');
                }

            $kind = $fieldSpec['kind'] ?? null;

            if (!is_string($kind) || !in_array($kind, self::BEHAVIOR_KINDS, true))
                {
                throw new \InvalidArgumentException($what . ' has a field `' . $field . '` of a kind the engine cannot read.'
                    . ' The kinds are: ' . implode(', ', self::BEHAVIOR_KINDS) . '.');
                }

            $required = $fieldSpec['required'] ?? false;

            if (!is_bool($required))
                {
                throw new \InvalidArgumentException($what . ' has a field `' . $field . '` whose `required` is not true or false.');
                }

            $kept[$field] = ['kind' => $kind, 'required' => $required];
            }

        self::$behaviors[$name] = ['fields' => $kept];
        }

    /**
     * A column every table of the site has, which the site fills and a sheet
     * only reads (1.6.0): its name and its type.
     *
     *     SheetRegistry::siteColumn('id', 'id');
     *     SheetRegistry::siteColumn('created_at', 'when');
     *
     * The type must be one the site registered with type(), so `sum` and
     * `average` keep their number check and the site can read what a value
     * is. Register the types first.
     *
     * A {data} may name it in `where`, `order`, `index`, `group` and the
     * summary words. Nothing in a sheet may write it: see the header.
     *
     * REFUSED: a name that is not lower-case letters, digits and _ starting
     * with a letter, at most 64; a type nobody registered; a second
     * registration; after the seal. Names and types are in the seal, as
     * `columns`.
     */
    public static function siteColumn(string $name, string $type): void
        {
        self::refuseIfSealed('the site column `' . $name . '`');

        if (preg_match('/^[a-z][a-z0-9_]{0,63}\z/', $name) !== 1)
            {
            throw new \InvalidArgumentException('`' . $name . '` cannot be a site column: lower-case letters, digits and _ only,'
                . ' starting with a letter, at most 64.');
            }

        if (isset(self::$siteColumns[$name]))
            {
            throw new \InvalidArgumentException('The site column `' . $name . '` is already registered.');
            }

        if (!isset(self::$types[$type]))
            {
            throw new \InvalidArgumentException('The site column `' . $name . '` is of the type `' . $type
                . '`, which is not a registered column type. Register the type first. '
                . (self::$types === [] ? 'No types are registered.' : 'The types are: ' . implode(', ', array_keys(self::$types)) . '.'));
            }

        self::$siteColumns[$name] = $type;
        }

    /**
     * A load scope: the registered variables a `where` under it may name.
     *
     * `load chapter` CLAIMS THE SET IS THE SAME FOR EVERY VERSE (P2-Q2 A).
     * Registered with book and chapter, it lets the parser refuse a `where`
     * that names $verse, which would make that claim false. A scope with no
     * variables would claim the set never changes, which is what `request`
     * says already, so it is refused.
     *
     * `request` AND `demand` ARE THE ENGINE'S and cannot be registered.
     *
     * @param array<int,string> $variables
     */
    public static function scope(string $name, array $variables): void
        {
        self::refuseIfSealed('the load scope `' . $name . '`');

        if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1)
            {
            throw new \InvalidArgumentException('`' . $name . '` cannot be a load scope: lower-case letters, digits and _ only, starting with a letter.');
            }

        if (in_array($name, self::ENGINE_SCOPES, true))
            {
            throw new \InvalidArgumentException('`' . $name . '` is one of the engine\'s own load scopes and cannot be registered by a host.');
            }

        if (isset(self::$scopes[$name]))
            {
            throw new \InvalidArgumentException('The load scope `' . $name . '` is already registered.');
            }

        self::checkVariableList('The load scope `' . $name . '`', $variables);

        if ($variables === [])
            {
            throw new \InvalidArgumentException('The load scope `' . $name . '` names no variables. A set that depends on none is `load request`.');
            }

        self::$scopes[$name] = $variables;
        }

    /**
     * A part: host markup a sheet may place, and the one callable that draws it.
     *
     * The callable is fn(string $at, ?array $row, array $vars,
     * int $occurrence): string (L830, 2026-10-05 15:18):
     *
     *     $at          where it is placed: the page kind today; a slot's name
     *                  when slots declare parts, so one callable can serve
     *                  several places
     *     $row         for a `row <set>` part, the row exactly as the host
     *                  handed it, before the columns were filtered; null for a
     *                  `page` part
     *     $vars        the values exactly as the host handed them to the page,
     *                  before the kind's list was applied
     *     $occurrence  which placement of this part this is in this draw, from
     *                  1, so a part placed twice can give its controls unique
     *                  ids (a <label for> must point at one control)
     *
     * UNFILTERED ON PURPOSE. The kind's lists keep data from the SHEET; a part
     * is host code drawing host data, and filtering what it receives would
     * protect nothing while making a host widen what every sheet can read -
     * declare an id as a column - just to draw its own button.
     *
     * A part that throws, or gives back anything but a string, prints nothing
     * and is a host fault. Register parts before the kinds that place them.
     *
     * `takes` (M1 Part 8, 2026-10-28): null, the default, and the part takes
     * nothing after its name, as before; 'action', and a sheet must name
     * exactly one action after it - `{part form add_note}` - which the site
     * checks against its actions (SheetActions::forms()). The callable of such
     * a part gets that name as a FIFTH argument, string $action. A part that
     * takes nothing is still called with four, so no part registered before
     * 1.2.0 sees a change.
     *
     * A SIXTH ARGUMENT FOR A PART THAT TAKES AN ACTION (M1 Part 15, 1.5.0):
     * ?array $beside, the {data} row the part is placed beside -
     * ['set' => the set's name, 'from' => its table's suffix, 'row' => the row
     * as fetched] - when it sits inside an {each} over a {data} set (the
     * innermost one), and null anywhere else. An action's `beside <column>`
     * says which column that row's id fills; what the site does with it is
     * the site's. A part that takes nothing is still called with four.
     *
     * @param array<string,mixed> $spec takes
     */
    public static function part(string $name, callable $call, array $spec = []): void
        {
        self::refuseIfSealed('the part `' . $name . '`');

        if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1)
            {
            throw new \InvalidArgumentException('`' . $name . '` cannot be a part name: lower-case letters, digits and _ only, starting with a letter.');
            }

        if (isset(self::$parts[$name]))
            {
            throw new \InvalidArgumentException('The part `' . $name . '` is already registered. One callable draws each part; it is told where it was placed.');
            }

        $unknown = array_diff(array_keys($spec), array_keys(self::PART_DEFAULTS));

        if ($unknown !== [])
            {
            throw new \InvalidArgumentException('The part `' . $name . '` names ' . implode(', ', $unknown)
                . ', which a part does not have. It has: ' . implode(', ', array_keys(self::PART_DEFAULTS)) . '.');
            }

        $spec += self::PART_DEFAULTS;

        if ($spec['takes'] !== null && !in_array($spec['takes'], self::PART_TAKES, true))
            {
            throw new \InvalidArgumentException('The part `' . $name . '` takes something a part cannot: `takes` is null (nothing)'
                . ' or one of: ' . implode(', ', self::PART_TAKES) . '.');
            }

        self::$parts[$name]     = $call;
        self::$partTakes[$name] = $spec['takes'];
        }

    /**
     * A page kind: the variables and sets it is drawn with, and its markup.
     *
     *     variables  registered names, in the order the host hands them over;
     *                the same rules as a slot's (V2 applies inside `{page}`)
     *     sets       name => list of columns: the collections the kind
     *                supplies. The columns are the allowlist (see the header)
     *     markup     one of SheetMarkup's categories; `flow` unless it says
     *     parts      name => `page` or `row <set>`: the registered parts its
     *                page may place (G4 step 7b; see part())
     *     slots      name => `page` or `row <set>`: the registered slots its
     *                page may fire, none wider than `markup` (1.11.0; see
     *                fireSlots())
     *
     * Registered in 4c, read from G4 step 5. A kind is a host word: a
     * BlueFusionMetrics host registers none, and `{page book}` there is
     * refused by name.
     *
     * @param array<string,mixed> $spec variables, sets, markup, parts, slots
     */
    public static function page(string $kind, array $spec = []): void
        {
        self::refuseIfSealed('the page kind `' . $kind . '`');

        if (preg_match('/^[a-z][a-z0-9_]*$/', $kind) !== 1)
            {
            throw new \InvalidArgumentException('`' . $kind . '` cannot be a page kind: lower-case letters, digits and _ only, starting with a letter.');
            }

        if (isset(self::$pages[$kind]))
            {
            throw new \InvalidArgumentException('The page kind `' . $kind . '` is already registered.');
            }

        $unknown = array_diff(array_keys($spec), array_keys(self::PAGE_DEFAULTS));

        if ($unknown !== [])
            {
            throw new \InvalidArgumentException('The page kind `' . $kind . '` names ' . implode(', ', $unknown)
                . ', which a page kind does not have. It has: ' . implode(', ', array_keys(self::PAGE_DEFAULTS)) . '.');
            }

        $spec += self::PAGE_DEFAULTS;
        $what  = 'The page kind `' . $kind . '`';

        if (!is_array($spec['variables']))
            {
            throw new \InvalidArgumentException($what . ' takes a list of variable names, in the order they are handed over.');
            }

        self::checkVariableList($what, $spec['variables']);
        self::checkSets($what, $spec['sets']);

        if (!is_string($spec['markup']) || !in_array($spec['markup'], self::MARKUP_CATEGORIES, true))
            {
            throw new \InvalidArgumentException($what . ' names a markup category that does not exist. They are: '
                . implode(', ', self::MARKUP_CATEGORIES) . '.');
            }

        // `none` PRINTS NOTHING, NOT EVEN TEXT (G4 step 5, agreed with L830
        // 2026-10-05). It exists for <head>, where stray text ends the head
        // early, and SheetMarkup refuses every printed character there. A page
        // drawn under it could draw nothing at all. A text-only category is
        // added the day a kind needs one; `none` is not that category.
        if ($spec['markup'] === 'none')
            {
            throw new \InvalidArgumentException($what . ' names the markup category `none`, which prints nothing at all,'
                . ' not even text: it exists for the page\'s <head>. A page kind draws something, so it takes phrasing, flow or page.');
            }

        self::checkParts($what, $spec['parts'], $spec['sets']);
        self::checkSlots($what, $spec['slots'], $spec['sets'], $spec['markup']);

        self::$pages[$kind] = [
            'variables' => $spec['variables'],
            'sets'      => $spec['sets'],
            'markup'    => $spec['markup'],
            'parts'     => $spec['parts'],
            'slots'     => $spec['slots'],
        ];
        }

    /**
     * The one callable that fires a slot placed on a page (1.11.0, G4 7c).
     *
     * THE ENGINE KNOWS WHERE A SLOT GOES; ONLY THE HOST KNOWS WHO ADDS TO IT.
     * The plugins bound to a slot, their order, and whether any of them is
     * PHP are the host's, so `{slot <name>}` hands the firing back:
     *
     *     fn(string $slot, string $at, ?array $row, array $vars, int $occurrence): string
     *
     * $at is the page kind being drawn, as a part is told; $row the current row of the set a `row <set>`
     * slot is fired for, as the host handed it, else null; $vars the kind's
     * values as the host handed them (L830's 15:18 rule for parts: the host's
     * own code gets the host's own values). The host builds the slot's
     * variables from those, so a plugin sees only the slot's (L830's rule 2
     * of 10-05). $occurrence counts this slot's placements on the page from 1.
     *
     * WHAT IT RETURNS IS PRINTED AS IT STANDS, like a part's. The host has
     * already walked each plugin sheet's {on} for the slot's own category
     * (rule 1); what else it prints there is its own code, as in a PHP view.
     * A throw or anything but a string prints nothing and is a host fault.
     */
    public static function fireSlots(callable $fire): void
        {
        self::refuseIfSealed('the slot firing callable');

        if (self::$slotFire !== null)
            {
            throw new \InvalidArgumentException('The callable that fires slots on a page is already registered. One callable fires them all; it is told which slot.');
            }

        self::$slotFire = $fire;
        }

    /**
     * Close the lists, and the hash of everything in them. Safe to call again.
     *
     * The parser calls it before reading any sheet, and Sheets::stamp() calls
     * it for the hash; whichever comes first does the sealing.
     */
    public static function seal(): string
        {
        if (self::$hash !== null)
            {
            return self::$hash;
            }

        // THROWS RATHER THAN HASHING "". json_encode() gives false on bad
        // UTF-8, and (string) false would give every such registry the same
        // hash, so a host could drop a filter and no saved tree would notice
        // (L830, 2026-10-02, M1). checkSpec() refuses bad UTF-8 at boot, so
        // reaching this throw means something got past it.
        self::$hash = substr(sha1(json_encode(self::words(), JSON_THROW_ON_ERROR)), 0, 12);

        return self::$hash;
        }

    /**
     * Exactly what the seal hashes. Public so a check can see what is in it.
     *
     * Host lists are sorted by name, so the order a host happens to register
     * in does not change the hash. The engine's own lists keep their order,
     * which only an engine change can alter — and that should change it.
     *
     * @return array<string,mixed>
     */
    public static function words(): array
        {
        $host = [];

        foreach (self::$filters as $name => $filter)
            {
            $host[$name] = ['spec' => $filter['spec'], 'returns' => $filter['returns']];
            }

        $variables = self::$variables;
        $slots     = self::$slots;
        $types     = self::$types;
        $scopes    = self::$scopes;
        $pages     = self::$pages;
        $parts     = self::$partTakes;
        $events    = self::$events;
        $siteWords = self::$siteWords;
        $behaviors = self::$behaviors;
        $columns   = self::$siteColumns;

        ksort($columns);
        ksort($behaviors);
        ksort($siteWords['action']);
        ksort($siteWords['field']);
        ksort($host);
        ksort($variables);
        ksort($slots);
        ksort($types);
        ksort($scopes);
        ksort($pages);
        ksort($parts);
        ksort($events);

        return [
            'rules'         => self::RULES,
            'engine'        => self::ENGINE_FILTERS,
            'engine_markup' => self::ENGINE_MARKUP,
            'host'          => $host,
            'variables'     => $variables,
            'slots'         => $slots,
            'types'         => $types,
            'scopes'        => $scopes,
            'pages'         => $pages,
            'parts'         => $parts,
            'events'        => $events,
            'site_words'    => $siteWords,
            'behaviors'     => $behaviors,
            'columns'       => $columns,
        ];
        }

    /** Whether anything has been read yet, so nothing more may be registered. */
    public static function sealed(): bool
        {
        return self::$hash !== null;
        }

    /**
     * What a filter takes, with every key present, or null for no such filter.
     *
     * @return array<string,mixed>|null
     */
    public static function spec(string $name): ?array
        {
        if (isset(self::ENGINE_FILTERS[$name]))
            {
            return self::ENGINE_FILTERS[$name] + self::DEFAULTS;
            }

        return isset(self::$filters[$name]) ? self::$filters[$name]['spec'] : null;
        }

    /**
     * Every filter name: the engine's first, in their own order, then the host's.
     *
     * @return array<int,string>
     */
    public static function names(): array
        {
        return array_merge(array_keys(self::ENGINE_FILTERS), array_keys(self::$filters));
        }

    /**
     * 'markup' or 'text' for a known filter, null for none.
     *
     * The parser reads it to refuse a text filter after a markup one: a text
     * filter's result is printed as it stands once the value is markup, so
     * `{x|sanitize|pad 40 with "<script>…"}` would print the script (L830,
     * 2026-10-02, F2; Danny chose to refuse it at parse and re-clean at print).
     */
    public static function returns(string $name): ?string
        {
        if (isset(self::ENGINE_FILTERS[$name]))
            {
            return in_array($name, self::ENGINE_MARKUP, true) ? 'markup' : 'text';
            }

        return isset(self::$filters[$name]) ? self::$filters[$name]['returns'] : null;
        }

    /**
     * A registered variable's spec, or null for none.
     *
     * @return array{scalar:bool,fields:array<int,string>}|null
     */
    public static function variableSpec(string $name): ?array
        {
        return self::$variables[$name] ?? null;
        }

    /**
     * Every registered variable, in the order the host registered them —
     * the order a fault lists them in.
     *
     * @return array<int,string>
     */
    public static function variableNames(): array
        {
        return array_keys(self::$variables);
        }

    /**
     * The variables a slot is fired with, in firing order, or null when no
     * host has registered the slot.
     *
     * @return array<int,string>|null
     */
    public static function variablesOf(string $slot): ?array
        {
        return self::$slots[$slot]['variables'] ?? null;
        }

    /** A registered slot's markup category, or null when no host has registered it. */
    public static function slotCategory(string $slot): ?string
        {
        return self::$slots[$slot]['category'] ?? null;
        }

    /**
     * Every registered slot, in the order the host registered them - the
     * order a fault lists them in.
     *
     * @return array<int,string>
     */
    public static function slotNames(): array
        {
        return array_keys(self::$slots);
        }

    /**
     * The categories a slot may take: every markup category less the
     * page-only ones. Worked out rather than written, so the two lists above
     * cannot disagree with a third.
     *
     * @return array<int,string>
     */
    public static function slotCategories(): array
        {
        return array_values(array_diff(self::MARKUP_CATEGORIES, self::PAGE_ONLY_CATEGORIES));
        }

    /**
     * A registered column type's spec, or null for none.
     *
     * @return array{sql:string,length:?int,number:bool,refers:?string,row:bool}|null
     */
    public static function typeSpec(string $name): ?array
        {
        return self::$types[$name] ?? null;
        }

    /**
     * The values a registered event carries, in the order registered, or null
     * when the name is not an event (M1 Part 11). The parser asks it to tell a
     * reaction from a slot.
     *
     * @return array<int,string>|null
     */
    public static function eventValues(string $name): ?array
        {
        return self::$events[$name] ?? null;
        }

    /**
     * Every registered event, in the order the host registered them.
     *
     * @return array<int,string>
     */
    public static function eventNames(): array
        {
        return array_keys(self::$events);
        }

    /**
     * A site word's spec in a block, or null when the site registered no such
     * word there (M1 Part 12). $on is 'action' or 'field'.
     *
     * @return array<string,mixed>|null ['kinds' => [...], 'takes' => ...] for an action word, ['takes' => ...] for a field word
     */
    public static function siteWord(string $on, string $name): ?array
        {
        return self::$siteWords[$on][$name] ?? null;
        }

    /**
     * Every site word registered for a block, in the order registered: the
     * order a fault lists them in, after the engine's own.
     *
     * @return array<int,string>
     */
    public static function siteWordNames(string $on): array
        {
        return array_keys(self::$siteWords[$on] ?? []);
        }

    /**
     * A site behavior verb's spec, or null when the site registered no such
     * verb (M1 Part 15). The engine's three are not here: the parser holds
     * their fields.
     *
     * @return array{fields:array<string,array{kind:string,required:bool}>}|null
     */
    public static function behaviorSpec(string $name): ?array
        {
        return self::$behaviors[$name] ?? null;
        }

    /**
     * Every site behavior verb, in the order registered: the order a fault
     * lists them in, after the engine's own (M1 Part 15).
     *
     * @return array<int,string>
     */
    public static function behaviorNames(): array
        {
        return array_keys(self::$behaviors);
        }

    /**
     * A site column's registered type, or null when the site registered no
     * such column (1.6.0).
     */
    public static function siteColumnType(string $name): ?string
        {
        return self::$siteColumns[$name] ?? null;
        }

    /**
     * Every site column, in the order registered: the order a fault lists
     * them in (1.6.0).
     *
     * @return array<int,string>
     */
    public static function siteColumnNames(): array
        {
        return array_keys(self::$siteColumns);
        }

    /**
     * The engine's own behavior verbs, by name (M1 Part 15). For 3160's
     * check that they are SheetParser::BEHAVIOR_VERBS' keys.
     *
     * @return array<int,string>
     */
    public static function engineBehaviors(): array
        {
        return self::ENGINE_BEHAVIORS;
        }

    /**
     * The engine's own keywords in {action} or {field} (M1 Part 12), for the
     * parser and for word()'s refusal; [] for any other block.
     *
     * @return array<int,string>
     */
    public static function blockKeywords(string $on): array
        {
        return self::BLOCK_KEYWORDS[$on] ?? [];
        }

    /**
     * A registered column type's fill converter, or null when it has none
     * (CBE1 Part 6). Read by the installer only; see type().
     */
    public static function typeFill(string $name): ?callable
        {
        return self::$fills[$name] ?? null;
        }

    /**
     * Every registered column type, in the order the host registered them.
     *
     * @return array<int,string>
     */
    public static function typeNames(): array
        {
        return array_keys(self::$types);
        }

    /**
     * Every load scope a `{data}` may name: the engine's, then the host's.
     *
     * @return array<int,string>
     */
    public static function scopeNames(): array
        {
        return array_merge(self::ENGINE_SCOPES, array_keys(self::$scopes));
        }

    /**
     * The variables a `where` under this scope may name, or null when the
     * scope limits nothing: one of the engine's, or no scope at all.
     *
     * @return array<int,string>|null
     */
    public static function scopeVariables(string $name): ?array
        {
        return self::$scopes[$name] ?? null;
        }

    /**
     * A registered page kind's spec, or null for none.
     *
     * @return array{variables:array<int,string>,sets:array<string,array<int,string>>,markup:string,parts:array<string,string>}|null
     */
    public static function pageSpec(string $kind): ?array
        {
        return self::$pages[$kind] ?? null;
        }

    /**
     * A registered part's callable, or null for none. For the walker.
     */
    public static function partCall(string $name): ?callable
        {
        return self::$parts[$name] ?? null;
        }

    /**
     * What a registered part takes after its name: null for nothing, or
     * 'action' (M1 Part 8). Null too for no such part; partCall() tells the
     * two apart.
     */
    public static function partTakes(string $name): ?string
        {
        return self::$partTakes[$name] ?? null;
        }

    /**
     * The host's slot firing callable, or null when it registered none. For
     * the walker.
     */
    public static function slotFire(): ?callable
        {
        return self::$slotFire;
        }

    /**
     * Every registered part, in the order the host registered them.
     *
     * @return array<int,string>
     */
    public static function partNames(): array
        {
        return array_keys(self::$parts);
        }

    /**
     * The page kind that supplies a set of this name, or null for none.
     *
     * For the parser's refusal of a `{data}` block named after a host set
     * (L830's condition b, G4 step 5): the two land in one scope in the
     * walker, so one would silently hide the other. Every kind is asked, not
     * only one a sheet draws, because when slots carry sets the two will meet
     * anywhere.
     */
    public static function setKind(string $name): ?string
        {
        foreach (self::$pages as $kind => $spec)
            {
            if (isset($spec['sets'][$name]))
                {
                return $kind;
                }
            }

        return null;
        }

    /**
     * Every registered page kind, in the order the host registered them.
     *
     * @return array<int,string>
     */
    public static function pageKinds(): array
        {
        return array_keys(self::$pages);
        }

    /**
     * The markup category names a page kind may use. For 2760's drift check.
     *
     * @return array<int,string>
     */
    public static function markupCategories(): array
        {
        return self::MARKUP_CATEGORIES;
        }

    /**
     * The categories for page kinds only. For 2760's drift check; slot()
     * refuses them.
     *
     * @return array<int,string>
     */
    public static function pageOnlyCategories(): array
        {
        return self::PAGE_ONLY_CATEGORIES;
        }

    /** Whether a filter is the engine's own, which the walker carries out itself. */
    public static function isEngine(string $name): bool
        {
        return isset(self::ENGINE_FILTERS[$name]);
        }

    /**
     * A host filter's callable and what it returns, or null for none.
     *
     * @return array{call:callable,returns:string}|null
     */
    public static function hostFilter(string $name): ?array
        {
        if (!isset(self::$filters[$name]))
            {
            return null;
            }

        return ['call' => self::$filters[$name]['call'], 'returns' => self::$filters[$name]['returns']];
        }

    /**
     * The host's debug switch, or off when there is no host.
     *
     * PARSING AND DRAWING STILL NEED NO HOST, so the engine-only checks can
     * run with nothing registered and prove the engine stands on its own.
     * A QUERY DOES, since 2026-10-21 (M1 Part 1): SheetQuery::select() asks
     * service() for the table and the scope, and with no host it refuses -
     * a missing account scope must refuse, not default.
     */
    public static function debug(): bool
        {
        return self::$host !== null && self::$host->debug();
        }

    /**
     * The registered host, for a service the engine cannot do without.
     *
     * THROWS RATHER THAN RETURNING null, because every caller is about to
     * reach data or print an address on the host's say-so, and "no host"
     * must stop that, not quietly skip the check (M1 Part 1, 2026-10-21).
     */
    public static function service(): SheetHost
        {
        if (self::$host === null)
            {
            throw new \LogicException('No sheet host is registered, so nothing that reads data or prints an address can run:'
                . ' the host decides which rows and which addresses a sheet may reach.');
            }

        return self::$host;
        }

    /** Whether a host is registered. For the walker, which draws without one. */
    public static function hasHost(): bool
        {
        return self::$host !== null;
        }

    /** A registration after the first parse would make acceptance depend on load order. */
    private static function refuseIfSealed(string $what): void
        {
        if (self::$hash !== null)
            {
            throw new \LogicException('Cannot register ' . $what . ': a sheet has already been read, so the lists are closed.');
            }
        }

    /**
     * A list of registered variable names, for a slot or a page kind.
     *
     * @param array<mixed> $variables
     */
    private static function checkVariableList(string $what, array $variables): void
        {
        if (!array_is_list($variables))
            {
            throw new \InvalidArgumentException($what . ' takes a list of variable names, in the order they are handed over.');
            }

        foreach ($variables as $name)
            {
            if (!is_string($name) || !isset(self::$variables[$name]))
                {
                throw new \InvalidArgumentException($what . ' names `' . (is_string($name) ? '$' . $name : get_debug_type($name))
                    . '`, which is not a registered variable. Register the variable first.');
                }
            }

        if (count(array_unique($variables)) !== count($variables))
            {
            throw new \InvalidArgumentException($what . ' names a variable twice.');
            }
        }

    /**
     * The sets a registration supplies: name => list of columns.
     *
     * SEPARATE FROM page() ON PURPOSE (L830, 2026-10-05 13:15): when slots
     * move, a slot that carries a collection takes the same `sets` shape and
     * must run the same check, so the two cannot drift.
     *
     * @param mixed $sets
     */
    private static function checkSets(string $what, $sets): void
        {
        if (!is_array($sets) || ($sets !== [] && array_is_list($sets)))
            {
            throw new \InvalidArgumentException($what . ' takes its sets as name => list of columns.');
            }

        foreach ($sets as $name => $columns)
            {
            if (!is_string($name) || preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1)
                {
                throw new \InvalidArgumentException($what . ' has a set `' . $name . '` whose name is not a name: lower-case letters, digits and _ only, starting with a letter.');
                }

            if (!is_array($columns) || $columns === [] || !array_is_list($columns))
                {
                throw new \InvalidArgumentException($what . ' has a set `' . $name . '` with no list of columns, so nothing could be read from its rows.');
                }

            foreach ($columns as $column)
                {
                if (!is_string($column) || preg_match('/^[a-z_][a-z0-9_]*$/i', $column) !== 1)
                    {
                    throw new \InvalidArgumentException($what . ' has a set `' . $name . '` with a column that is not a name: letters, digits and _ only.');
                    }
                }

            if (count(array_unique($columns)) !== count($columns))
                {
                throw new \InvalidArgumentException($what . ' has a set `' . $name . '` that names a column twice.');
                }
            }
        }

    /**
     * The parts a registration may place: name => `page` or `row <set>`.
     *
     * SEPARATE FROM page() ON PURPOSE, as checkSets() is (L830, 2026-10-05
     * 15:06, point 6): BlueFusionMetrics' likely write path is a host form
     * placed by a plugin sheet in a slot, so when slots declare parts they
     * take this shape and run this check, and the two cannot drift.
     *
     * @param mixed                            $parts
     * @param array<string,array<int,string>>  $sets  the sets a `row` part may name
     */
    private static function checkParts(string $what, $parts, array $sets): void
        {
        if (!is_array($parts) || ($parts !== [] && array_is_list($parts)))
            {
            throw new \InvalidArgumentException($what . ' takes its parts as name => \'page\' or \'row <set>\'.');
            }

        foreach ($parts as $name => $shape)
            {
            if (!is_string($name) || !isset(self::$parts[$name]))
                {
                throw new \InvalidArgumentException($what . ' places the part `' . $name
                    . '`, which is not a registered part. Register the part first, with the callable that draws it.');
                }

            if ($shape === 'page')
                {
                continue;
                }

            if (!is_string($shape) || preg_match('/^row ([a-z][a-z0-9_]*)$/', $shape, $m) !== 1)
                {
                throw new \InvalidArgumentException($what . ' has the part `' . $name
                    . '` as something other than \'page\' (drawn once for the page) or \'row <set>\' (drawn for one row of a set).');
                }

            if (!isset($sets[$m[1]]))
                {
                throw new \InvalidArgumentException($what . ' draws the part `' . $name . '` for each row of `' . $m[1]
                    . '`, which is not a set it supplies. '
                    . ($sets === [] ? 'It supplies no sets.' : 'Its sets are: ' . implode(', ', array_keys($sets)) . '.'));
                }
            }
        }

    /**
     * A kind's `slots` (1.11.0): name => 'page' or 'row <set>', as `parts`,
     * each a registered slot no wider than the kind's own markup.
     *
     * @param mixed                            $slots
     * @param array<string,array<int,string>> $sets
     */
    private static function checkSlots(string $what, $slots, array $sets, string $markup): void
        {
        if (!is_array($slots) || ($slots !== [] && array_is_list($slots)))
            {
            throw new \InvalidArgumentException($what . ' takes its slots as name => \'page\' or \'row <set>\'.');
            }

        foreach ($slots as $name => $shape)
            {
            if (!is_string($name) || !isset(self::$slots[$name]))
                {
                throw new \InvalidArgumentException($what . ' fires the slot `' . $name
                    . '`, which is not a registered slot. Register the slot first, with its category and variables.');
                }

            $category = self::$slots[$name]['category'];

            if (self::CATEGORY_WIDTH[$category] > self::CATEGORY_WIDTH[$markup])
                {
                throw new \InvalidArgumentException($what . ' fires the slot `' . $name . '`, whose markup is `' . $category
                    . '`, on a page whose markup is `' . $markup . '`: what is added there could not sit on that page.');
                }

            if ($shape === 'page')
                {
                continue;
                }

            if (!is_string($shape) || preg_match('/^row ([a-z][a-z0-9_]*)$/', $shape, $m) !== 1)
                {
                throw new \InvalidArgumentException($what . ' has the slot `' . $name
                    . '` as something other than \'page\' (fired once for the page) or \'row <set>\' (fired for one row of a set).');
                }

            if (!isset($sets[$m[1]]))
                {
                throw new \InvalidArgumentException($what . ' fires the slot `' . $name . '` for each row of `' . $m[1]
                    . '`, which is not a set it supplies. '
                    . ($sets === [] ? 'It supplies no sets.' : 'Its sets are: ' . implode(', ', array_keys($sets)) . '.'));
                }
            }
        }

    /**
     * A host's spec, checked now so a mistake fails at boot rather than at the
     * first sheet that uses the filter, and filled out with every key.
     *
     * @param  array<string,mixed> $spec
     * @return array<string,mixed>
     */
    private static function checkSpec(string $name, array $spec): array
        {
        $unknown = array_diff(array_keys($spec), array_keys(self::DEFAULTS));

        if ($unknown !== [])
            {
            throw new \InvalidArgumentException('The filter `' . $name . '` names ' . implode(', ', $unknown)
                . ', which a filter spec does not have. It has: ' . implode(', ', array_keys(self::DEFAULTS)) . '.');
            }

        try
            {
            json_encode($spec, JSON_THROW_ON_ERROR);
            }
        catch (\JsonException $ex)
            {
            throw new \InvalidArgumentException('The filter `' . $name . '` has a spec that is not valid UTF-8 text.');
            }

        $spec += self::DEFAULTS;

        if (!in_array($spec['arg'], [null, 'number', 'string'], true))
            {
            throw new \InvalidArgumentException('The filter `' . $name . '` takes an argument of null, \'number\' or \'string\'.');
            }

        if (!is_bool($spec['required']) || !is_string($spec['wants']) || !is_string($spec['example']) || !is_array($spec['options']))
            {
            throw new \InvalidArgumentException('The filter `' . $name . '` has a spec of the wrong shape: required is true or false, wants and example are text, options is a list.');
            }

        if ($spec['required'] && $spec['arg'] === null)
            {
            throw new \InvalidArgumentException('The filter `' . $name . '` requires an argument but does not say what kind.');
            }

        foreach ($spec['options'] as $keyword => $shape)
            {
            $closedList = is_array($shape) && $shape !== [] && array_filter($shape, 'is_string') === $shape;

            if (!is_string($keyword) || !($shape === 'string' || $shape === 'number' || $closedList))
                {
                throw new \InvalidArgumentException('The filter `' . $name . '` has an option that is not keyword => \'string\', \'number\' or a list of names.');
                }
            }

        return $spec;
        }
    }
