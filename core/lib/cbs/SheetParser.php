<?php
/**
 * CodeBase Engine — tokens to tree.
 *
 * Step three of six, and smaller than it was: SheetExpression took the
 * condition grammar, so what is left here is blocks, bodies and the registry
 * that dispatches between them.
 *
 * ---------------------------------------------------------------------------
 * THE REGISTRY IS THE POINT, AND IT IS A TABLE FOR A REASON
 * ---------------------------------------------------------------------------
 * cbs-sheets.md §2 used to say *three kinds and no others* and was wrong three
 * times inside one year — `{plugin}` arrived as a fourth, `{behavior}` as a
 * fifth, and an action handler is still open. So BLOCKS below is a table and
 * the top level is a lookup. Adding a block kind is a line in that table and a
 * method; it is never an edit to `sheet()`.
 *
 * A `null` in the table means REGISTERED BUT NOT BUILT, and it earns its place
 * by giving a different fault from an unknown word. `{table}` is a real block
 * an author read about in the guide; telling them it is not a block CBS knows
 * would be a lie, and telling them nothing at all is how a half-built parser
 * looks like a broken sheet. The message names the state instead.
 *
 * ---------------------------------------------------------------------------
 * THREE RULES ABOUT ATTRIBUTES, ALL IN ONE PLACE
 * ---------------------------------------------------------------------------
 * cbs-grammar.ebnf §9 decided 2026-08-29 that ATTRIBUTE ORDER IS FREE, and
 * attached two conditions to it: a keyword written twice is an error naming
 * the line, and an unrecognised keyword is an error naming the word. Neither
 * may be silently ignored.
 *
 * All three live in attributes(). They are one mechanism, not three, and
 * splitting them across the block methods is how the second block written
 * comes to enforce two of them. A block declares a SPEC — keyword to value
 * shape — and gets the rules for free.
 *
 * Free order is affordable because every attribute is keyword-led and because
 * SheetExpression already stops at the first token it cannot use: after
 * `$chapter` it sees `order`, which is not `and` or `or`, and hands back. That
 * was true before the decision was taken, so free ordering cost nothing.
 *
 * ---------------------------------------------------------------------------
 * THE TREE IS ARRAYS, FOR THE REASON SheetExpression'S DOCBLOCK GIVES
 * ---------------------------------------------------------------------------
 * cbs-sheets.md §8: parsed once at install and cached, and a page render walks
 * a tree it did not build. An array tree writes with var_export and reads back
 * with require. An object graph needs a serializer and a class that still has
 * the same shape when the cache is read, and the failure when it does not is a
 * fatal on every page rather than a rebuild.
 *
 * ---------------------------------------------------------------------------
 * WHAT THIS FILE DOES NOT DO
 * ---------------------------------------------------------------------------
 * It does not resolve a table name — `from entry` stays the suffix `entry`,
 * and Plugins::table() turns it into `pbcb_p_outlines_entry` at install. It
 * does not know whether a dataset has rows.
 *
 * EVERY BLOCK IN THE REGISTRY IS BUILT. There is no null left in BLOCKS, which
 * an earlier version of this docblock still claimed of `{behavior}`, `{table}`
 * and `{load}`. Job 1220 is where that stopped being true.
 *
 * MARKUP IS CHECKED, AND NOT HERE. on() hands the finished body to
 * SheetMarkup, which is the only thing that knows a slot renders inside the
 * verses' paragraph. It is a separate file because the slot table in it
 * belongs to a THEME and moves there once themes are sheets.
 *
 * A body dispatches through a SECOND table for the same reason the top level
 * uses a first one — `{elseif}` and `{empty}` are both proposed and both will
 * arrive as a table entry rather than a new branch.
 */

declare(strict_types=1);

namespace CodeBaseEngine;

// THE FILTER LIST IS IN THE REGISTRY since 2026-10-01: the engine's own and
// the host's, in one table, sealed before the first parse.
require_once __DIR__ . '/SheetRegistry.php';

// SheetQuery::variable() is the one check of a `$variable` path, shared with
// the `where` binder since 2026-10-05 (change 4b.1).
require_once __DIR__ . '/SheetQuery.php';

// SheetExpression::MAX_LIST is the engine's one list limit (CBE1 Part 3).
require_once __DIR__ . '/SheetExpression.php';

final class SheetParser
    {
    /**
     * Block keyword to the method that reads it. `null` means the block is
     * registered and this parser does not build it yet.
     *
     * The snapshot in cbs-grammar.ebnf §9 is this table; when they disagree,
     * one of them is stale and it is worth finding out which before writing
     * anything else.
     */
    private const BLOCKS = [
        'plugin'   => 'plugin',
        'data'     => 'data',
        'on'       => 'on',
        'behavior' => 'behavior',
        'table'    => 'table',
        'load'     => 'load',
        'page'     => 'page',
        'action'   => 'action',
        'field'    => 'field',
        'cleanup'  => 'cleanup',
    ];

    /**
     * cbs-sheets.md §2. Value shapes, not values.
     *
     * `requires` is the odd one and reads two tokens — `requires codebase
     * "…"` — because `requires database` and `requires php` are refused and
     * the refusal has to name the pair rather than the word.
     */
    private const PLUGIN_FIELDS = [
        'name'         => 'string',
        'version'      => 'string',
        'description'  => 'string',
        'author'       => 'string',
        'author_url'   => 'string',
        'license'      => 'string',
        'source'       => 'string',
        'capabilities' => 'names',
        'requires'     => 'requires',
    ];

    /** cbs-sheets.md §2 — refused BY NAME, each with the sentence saying why. */
    private const PLUGIN_REFUSED = [
        'slug'   => 'a bare sheet takes its slug from its filename, and stating it here invites a contradiction with nothing to resolve it.',
        'kind'   => 'only one kind is possible in a bare sheet, so it is inferred.',
        'anchor' => 'a bare sheet owns no dataset.',
        'data'   => 'a bare sheet owns no dataset.',
        'render' => 'a sheet binds itself to its own slots; saying it twice is two things that can disagree.',
        'hooks'  => 'a sheet binds itself to its own slots; saying it twice is two things that can disagree.',
        'tables' => 'a bare sheet ships no files and owns no tables.',
        'assets' => 'a bare sheet ships no files and owns no tables.',
    ];

    /** Required, and named together so the fault can list what is missing. */
    private const PLUGIN_REQUIRED = ['name', 'version', 'description'];

    /**
     * cbs-sheets.md §3.
     *
     * THE LAZY SCOPE IS `demand`, RENAMED FROM `never` 2026-09-08. It has
     * always meant *not eagerly* — §3's table says "on first reference, then
     * cached for the request" — and `never` reads as *not at all*, which is
     * the one thing it does not do. No shipped sheet used it, so the rename
     * was three lines: this table, cbs-grammar.ebnf §9 and cbs-sheets.md §3.
     * After the first third-party sheet writes it, it would have cost a
     * plugin.
     *
     * `load` LISTS ONLY THE ENGINE'S TWO HERE since M1 Part 2 (2026-10-21).
     * `chapter` was phpBible's and is now its registration; data() adds the
     * host's scopes to this list for each block (SheetRegistry::scopeNames()).
     */
    private const DATA_ATTRS = [
        // `table` (1.7.0): a name, or `<plugin>.<table>` (tableName()).
        'from'     => 'table',
        'where'    => 'condition',
        'order'    => 'name',
        // `index` (1.9.0): one column, kept as a string as before, or two
        // separated by a comma, kept as a list of two (indexColumns()).
        'index'    => 'index',
        // `anchor` (1.12.0, G2): `from <a>[, <b>] to <c>[, <d>]`, kept as
        // ['from' => [...], 'to' => [...]] (anchorColumns()).
        'anchor'   => 'anchor',
        'load'     => ['request', 'demand'],
        'count'    => 'count',
        'sum'      => 'name',
        'average'  => 'name',
        'smallest' => 'name',
        'largest'  => 'name',
        'group'    => 'name',
    ];

    /** The summary words of a {data} block: SheetQuery's list (M1 Part 7). */
    private const SUMMARY_WORDS = SheetQuery::SUMMARY_WORDS;

    /**
     * The attributes a {data} set's NAME may not be, because `{data from …}`
     * means the name was left out. The five before M1 Part 7 only: a set
     * called `count` or `group` worked before the summary words existed, and
     * still does. `anchor` joined them in 1.12.0 (L830's 5): no set of that
     * name existed, and `{data anchor from …}` would otherwise fail at a
     * comma with a message that points nowhere useful.
     */
    private const DATA_NAME_TAKEN = ['from', 'where', 'order', 'index', 'anchor', 'load'];

    /**
     * cbs-sheets.md §5.1 — the three verbs, each with its OWN closed field list.
     *
     * THE GRAMMAR SAID `behavior-field = name , ( string | name )`, which is an
     * open door: `contol ".style-switcher"` would be accepted and the switcher
     * would simply not work, with nothing to look at and nothing to read. A
     * behavior is resolved at render into a static configuration, so a
     * misspelled field is not a runtime error either — it is silence. Narrowed
     * to a table per verb 2026-09-01.
     *
     * §5.1 warns against nailing the verbs to what `themes/plain` does today,
     * and that warning is respected: room to grow is a new row in this table,
     * not an open door. The exposure tax it names is real and unchanged — a
     * field core has not exposed needs a core release to reach a theme.
     *
     * VALUES ARE QUOTED WHERE THEY ARE DATA. A selector is data, so it is a
     * string; name() refuses hyphens and an unquoted selector list would make
     * the comma a separator and a selector character at once. The closed
     * vocabularies stay bare.
     */
    private const BEHAVIOR_VERBS = [
        'choice' => [
            'control'  => 'string',
            'option'   => 'string',
            'from'     => 'string',
            'sets'     => 'string',
            'remember' => 'string',
        ],
        'tip' => [
            'anchor'  => 'string',
            'within'  => 'string',
            'content' => 'name',
            'key'     => 'string',
            'pin'     => 'name',
        ],
        'dismiss' => [
            'group'     => 'string',
            'exclusive' => ['yes', 'no'],
        ],
    ];

    /**
     * cbs-sheets.md §6 — the {load} attributes.
     *
     * `source` and `sha256` are PROPOSED in cbs-vocabulary.md §8 and are
     * deliberately absent, so a sheet written against the proposal is refused
     * by name rather than quietly ignoring the checksum — which is the one
     * failure that would matter, since `sha256` is what stops a remote file
     * being swapped for something the permission does not cover.
     *
     * A THIRD ATTRIBUTE LEFT IN CBE1 PART 6 (L830, 2026-10-27; Q4 A, Q-P3 A).
     * It named phpBible's alias file for one column type, so the engine held
     * one host's lookup. A registered type's `fill` converter does that job
     * now (SheetRegistry::type()), and a sheet that still writes the word is
     * refused as something {load} cannot say. No shipped sheet used it.
     * RULES 9.
     */
    private const LOAD_ATTRS = [
        'columns' => 'names',
        'skip'    => 'number',
    ];

    /*
     * cbs-sheets.md §6 — domain types, not SQL types. THE LIST IS THE HOST'S
     * since M1 Part 2 (2026-10-21): SheetRegistry::type(). It was here as
     * DOMAIN_TYPES (which take a length) and again in SheetInstaller (the
     * SQL), phpBible's nine twice. Still a closed list, because the host's
     * registrations close it; columnDef() reads it.
     */

    /**
     * `{action <name>}` (M1 Part 8, 2026-10-28; cbs-coming.md §2 until then):
     * one change a form may make to one table of the plugin's own.
     *
     * kind    what it does to a row: add one, change fields of one, remove
     *         one, or set one field of one
     * table   the table, by its suffix, as `from` names one
     * fields  the columns a form may send: required for add, change and set
     *         (exactly one for set), refused for remove
     * allow   the permission a person must hold (P8-Q4 A: no default)
     * rows    whose rows: `any` in the account, or only the person's `own`.
     *         Required for change, set and remove; refused for add, where no
     *         row exists yet (P8-Q4 A)
     * log     the log entry written when it runs; optional to the engine, a
     *         site may require it
     * with    `with <column> = $<name>.<field>`, as many lines as columns
     *         (M1 Part 11, P9-Q4 A): a column the site fills from the page
     *         the form was posted to, never sent by the form. The one keyword
     *         that may be written more than once (attributes()).
     * beside  `beside <column>` (M1 Part 15, P15-Q3 A): the column is filled
     *         with the id of the {data} row the action's form is placed
     *         beside, never sent by the form. At most once; not on remove;
     *         not a column in `fields` or a `with`. SheetActions::plan()
     *         checks the column's `one_of`, and forms() where the form sits.
     *
     * Whether the table and columns exist, and whether `allow`, `log` and a
     * `with`'s value are names the site knows, is SheetActions::plan()'s,
     * where install.cbs and the site's lists are open together (P8-Q3 A).
     *
     * A SITE'S OWN WORDS (M1 Part 12) may stand here too, one line each, as
     * SheetRegistry::word() registered them; attributes() reads them and the
     * node carries them under `words`. These keys are the engine's and match
     * SheetRegistry::blockKeywords('action'), which 3150 checks.
     */
    private const ACTION_ATTRS = [
        'kind'   => ['add', 'change', 'remove', 'set'],
        'table'  => 'name',
        'fields' => 'names',
        'with'   => 'with',
        'beside' => 'column',
        'allow'  => 'dotted',
        'rows'   => ['any', 'own'],
        'log'    => 'dotted',
    ];

    /**
     * `{on <event> ...}`, a reaction (M1 Part 11, cbs-coming.md §3 until
     * then): the one action it runs, and the columns it fills from the event.
     */
    private const REACTION_ATTRS = [
        'run'  => 'name',
        'with' => 'with',
    ];

    /**
     * `{cleanup <table> ...}` (M1 Part 11): which rows of one of the plugin's
     * tables the site removes on a timer.
     *
     * older   `older N days`, N from 1 to MAX_DAYS: measured from the time
     *         the site records a row was made (contract §6.4)
     * where   optional: the {data} condition grammar, with no `$` path, since
     *         a timer has no reader, page or event to supply one
     */
    private const CLEANUP_ATTRS = [
        'older' => 'days',
        'where' => 'condition',
    ];

    /** The oldest `older` a {cleanup} takes: ten years, in days. */
    public const MAX_DAYS = 3650;

    /**
     * `{field <table>.<column>}` (M1 Part 8): what may be stored in one column,
     * written once for the column and followed by every action that writes it
     * (P8-Q1 A). Each rule is its own keyword, at most once, because
     * attributes() refuses any keyword given twice, for every block.
     *
     * required  nothing after it: the value may not be empty
     * length    N M: N to M characters, N <= M, M >= 1
     * between   N M: a whole number from N to M, N <= M
     * one_of    a table of this plugin: the value is the id of one of its rows;
     *           `one_of <table> matching <column>` (M1 Part 11, P9-Q8 A):
     *           and the chosen row's <column> equals this row's. The node
     *           carries `one_of` and, when given, `matching`
     * choices   1 to 100 quoted values, none empty, no two alike
     *
     * A site's own words may stand here too (M1 Part 12), as in {action}; the
     * node carries them in `rules`, under `words`. These keys match
     * SheetRegistry::blockKeywords('field').
     */
    private const FIELD_ATTRS = [
        'required' => 'flag',
        'length'   => 'pair',
        'between'  => 'pair',
        'one_of'   => 'oneOf',
        'choices'  => 'strings',
    ];

    /** The most {action} blocks one sheet may declare: the engine's one list limit. */
    public const MAX_ACTIONS = SheetExpression::MAX_LIST;

    /** The longest dotted name (`allow`, `log`), in characters. */
    public const MAX_DOTTED = 64;

    /**
     * Words that cannot be a BARE column name, each with what it does instead.
     *
     * RESERVED WORDS FOLLOW MARIADB, decided 2026-08-29: a reserved word is
     * legal as an identifier when quoted and refused when bare, which is
     * MariaDB's own rule, spelled with the quoting mark CBS already has.
     *
     *     key      text 40      refused — `key` opens the primary-key line
     *     "key"    text 40      a column named key
     *
     * `index` IS RESERVED HERE BEFORE IT IS USED, and that is deliberate. It is
     * PROPOSED as a secondary-index line (cbs-vocabulary.md §8) and it is a
     * MariaDB reserved word today. Reserving it now costs an author one pair of
     * quotes; reserving it when the line is built would break every sheet that
     * had used it as a column name in the meantime.
     *
     * `version` IS NOT ON THIS LIST and does not need to be. It collides only
     * in the position straight after the table name, and one token of lookahead
     * separates the two cases — `version 2` is a migration marker, `version
     * text 20` is a column, because a number cannot be a type name.
     */
    private const TABLE_RESERVED = [
        'key'   => 'opens the primary-key line',
        'add'   => 'opens a migration step',
        'index' => 'is reserved for the secondary-index line',
        'owned' => 'marks a table whose rows belong to one person',
    ];

    /**
     * A SECOND TABLE, for the same reason as the first.
     *
     * A body is not the top level and its constructs are not blocks, but the
     * dispatch has the identical shape and the identical failure mode when it
     * is a switch: `{elseif}` and `{empty}` are both PROPOSED in
     * cbs-vocabulary.md §3, and both should arrive as a table entry.
     */
    private const BODY_BLOCKS = [
        'if'     => 'ifBlock',
        'unless' => 'unlessBlock',
        'each'   => 'eachBlock',
    ];

    /*
     * THE FILTERS: WHY THE LIST IS SHAPED AS IT IS. The list itself moved to
     * SheetRegistry on 2026-10-01 (ENGINE_FILTERS there, plus whatever the host
     * registers), so the engine owns none of a host's words. What follows is
     * the reasoning behind the shape, kept beside filter(), which enforces it.
     *
     * cbs-sheets.md §5, and it is a FIXED REGISTRY — a table since 2026-09-02,
     * because a filter takes more than one argument.
     *
     * `escape` is not on it because it is not optional — it already happened,
     * on the way out, always. There is no `|raw`; stored markup gets
     * `|sanitize`, which is a declared capability printed on the consent
     * screen.
     *
     * THE FIRST ARGUMENT IS POSITIONAL AND ANY EXTRAS ARE KEYWORD-LED.
     * Positional extras were considered and refused: to reach the third you
     * must state the second, so "four spaces on the right" becomes
     * `pad 4 "right" " "` — a default stated out loud purely to get past it,
     * which is why number_format calls are unreadable. Keyword-led is also the
     * format's own rule everywhere else, and a closed vocabulary stays a bare
     * name — `side right` — exactly as `load chapter` and `pin tap` do.
     *
     * EVERY OPTION IS DECLARED PER FILTER, for the reason BEHAVIOR_VERBS holds
     * a field list per verb: an open door accepts `wtih " "`, pads with zeros
     * for ever, and reports nothing, because a filter is resolved at render
     * and a misspelling there is silence rather than an error.
     *
     * `plural` CAME OFF THE LIST 2026-09-02. Its only use is a count line —
     * "3 notes", "1 note" — which is one {if} an author can already write, and
     * English plurals are irregular often enough that it would have to be
     * handed the plural anyway. No site in the five-site survey needed it, and
     * removing it now costs nothing while removing it after a plugin uses it
     * costs a plugin.
     *
     * The fields of a spec are listed in SheetRegistry::ENGINE_FILTERS.
     */

    /**
     * Top-level blocks worth a sentence of their own when found in a body.
     *
     * cbs-sheets.md §5.1 makes this a parse error by name for `{behavior}` and
     * gives the reason, which is worth handing the author rather than
     * summarising: 176 identical declarations is either a bug or a
     * misunderstanding, never an intent.
     */
    private const BODY_REFUSED = [
        'behavior' => 'a behavior is declared once per page and resolved at render into a static configuration, and a slot can fire many times on one page, once for each row of a list, which would declare it again every time.',
    ];

    /**
     * Blocks inside one another: an {on} or {page} body is 1, an {if} in it 2.
     *
     * ENGINE RULE 5 (CBE1 Part 3, 2026-10-26). Reading a body recurses once
     * per block, and so do the markup check, the variable check and the
     * walker that draws the tree. PHP 7.4 has no stack guard, so a sheet that
     * chose the depth could crash the process rather than be refused.
     * Measured 10-26: the deepest real sheet nests 2 (one {each} or {if} in a
     * slot). SheetExpression holds conditions and paths to their own limit.
     */
    public const MAX_NESTING = 32;

    /** MySQL's and MariaDB's longest identifier, and so the longest column name. */
    public const MAX_NAME = 64;

    /** @var array<int,SheetToken> */
    private array $tokens;

    private int $at = 0;

    private string $where;

    /** @var array<string,int> page kind => the line its {page} block opened on */
    private array $pagesSeen = [];

    /** @var array<string,int> action name => the line its {action} block opened on (M1 Part 8) */
    private array $actionsSeen = [];

    /** @var array<string,int> `table.column` => the line its {field} block opened on (M1 Part 8) */
    private array $fieldsSeen = [];

    /** @var array<string,int> event => the line its reaction opened on (M1 Part 11) */
    private array $reactionsSeen = [];

    /** @var array<string,int> table => the line its {cleanup} block opened on (M1 Part 11) */
    private array $cleanupsSeen = [];

    /*
     * WHERE THE BODY BEING CHECKED SITS, for variables() and its helpers.
     * Set by on() and page() before each check; nothing else reads them.
     */

    /** `{on chapter.summary}` or `{page book}`, for a fault. */
    private string $context = '';

    /** @var array<int,string>|null the variables supplied here; null for a slot no host named */
    private ?array $supplied = null;

    /** How a fault says what supplies them: "That slot is fired", "That page is drawn". */
    private string $suppliedBy = '';

    /** @var array<string,array<int,string>> inside a {page}: host set name => columns */
    private array $hostSets = [];

    /** The page kind whose sets $hostSets holds, for a fault. */
    private string $hostKind = '';

    /** @var array<int,array<string,array{set:string,columns:array<int,string>}|null>> loop name => the host set it walks, innermost last */
    private array $loops = [];

    /** The line of the body node being checked, for a path that carries none. */
    private int $nodeLine = 0;

    /**
     * @var array<int,array{path:array<string,mixed>,use:string,alone:bool,line:int}> every
     *      path rooted at a bare name that may be a {data} set, for setReads();
     *      `alone` when it is a condition's whole test (`{if x}`, `{if not x}`)
     */
    private array $setReads = [];

    /** How many bodies are open around the one being read (MAX_NESTING). */
    private int $nesting = 0;

    /**
     * @var array<string,string>|null while a {page} body is read: the parts its
     *      kind may place, name => `page` or `row <set>`; null everywhere else
     */
    private ?array $pageParts = null;

    /**
     * @var array<string,string>|null while a {page} body is read: the slots its
     *      kind may fire, name => `page` or `row <set>` (1.11.0); null elsewhere
     */
    private ?array $pageSlots = null;

    /** @param array<int,SheetToken> $tokens */
    private function __construct(array $tokens, string $where)
        {
        $this->tokens = $tokens;
        $this->where  = $where;
        }

    /**
     * Source in, block list out.
     *
     * @param  string $where how to name this sheet in a fault: `outlines/plugin.cbs`
     * @return array<int,array<string,mixed>>
     * @throws SheetError
     */
    public static function parse(string $source, string $where = 'sheet'): array
        {
        // THE LISTS CLOSE HERE, before the first sheet is read, so that whether
        // a sheet is accepted never depends on what registered after it.
        SheetRegistry::seal();

        $parser = new self(SheetLexer::tokens($source, $where), $where);

        return $parser->sheet();
        }

    /**
     * The top level, and there is no free text on it.
     *
     * cbs-sheets.md §2: a sheet cannot print anything except from inside a
     * slot. But the lexer emits a text token for the blank line between two
     * blocks, so whitespace has to pass and anything else has to fail. The
     * distinction is trim(), and getting it backwards would refuse every sheet
     * ever formatted for reading.
     *
     * @return array<int,array<string,mixed>>
     */
    private function sheet(): array
        {
        $blocks = [];

        while (!$this->peek()->is('eof'))
            {
            $token = $this->peek();

            if ($token->kind === 'text')
                {
                if (trim($token->value) !== '')
                    {
                    throw SheetError::at(
                        $token->line + $this->leadingNewlines($token->value),
                        'Text at the top level of a sheet. A sheet prints only from inside a slot, so this belongs in an {on …} block.',
                        $this->where
                    );
                    }

                $this->at++;
                continue;
                }

            $blocks[] = $this->topBlock();
            }

        $this->setReads($blocks);
        $this->within($blocks);

        return $blocks;
        }

    /**
     * `within` on every part inside an {each} over a {data} set (M1 Part 15,
     * P15-Q3 A): the innermost such set's name, once the whole sheet is read,
     * since a {data} block may follow the {page} that walks it.
     *
     * The walker's rule, read here: an {each} walks a {data} set when its `in`
     * is a bare name with no steps, that a {data} block of this sheet has and
     * no enclosing loop has taken (a loop name shadows a set, as in the
     * walker). A walk over anything else - a host set, a loop row's field -
     * neither adds nor removes one. Parts sit only in a {page}, so only
     * {page} bodies are walked; a part outside every {data} walk gets no key,
     * so its node is as in 1.4.0.
     *
     * A WALK OF SOME OF A SET'S ROWS COUNTS TOO (1.13.0, CR2075's 7 of 12-08
     * 08:45): one key on a set indexed by two columns (`placed[<shelf>]`),
     * and the key(s) of an anchored set (`notes[<verse>]`). Each yields rows
     * of that set, so a part inside sits beside one of them; without this, a
     * sheet moved from `{each d in days}{if d.student = s.id}` to
     * `{each d in days[s.id]}` would lose the row without a word. dataWalk()
     * is the rule, and the walker's walksDataSet() is the same rule.
     *
     * SheetActions::forms() reads it to place a `beside` form; the walker
     * reads it to hand such a part its row.
     *
     * @param array<int,array<string,mixed>> $blocks
     */
    private function within(array &$blocks): void
        {
        $data = [];

        foreach ($blocks as $block)
            {
            if (($block['kind'] ?? '') === 'data')
                {
                $data[(string) $block['name']] = (array) ($block['attrs'] ?? []);
                }
            }

        if ($data === [])
            {
            return;
            }

        foreach ($blocks as $at => $block)
            {
            if (($block['kind'] ?? '') === 'page')
                {
                $blocks[$at]['body'] = self::withinBody((array) $block['body'], $data, [], []);
                }
            }
        }

    /**
     * within()'s walk over one body.
     *
     * @param  array<int,array<string,mixed>> $nodes
     * @param  array<string,array<string,mixed>> $data the sheet's {data} sets, name => attrs
     * @param  array<int,string>              $loops loop names bound around this body
     * @param  array<int,string>              $walks the {data} sets walked around it, innermost last
     * @return array<int,array<string,mixed>>
     */
    private static function withinBody(array $nodes, array $data, array $loops, array $walks): array
        {
        foreach ($nodes as $at => $node)
            {
            switch ($node['kind'] ?? '')
                {
                case 'part':
                    if ($walks !== [])
                        {
                        $nodes[$at]['within'] = $walks[count($walks) - 1];
                        }
                    break;

                case 'if':
                    $nodes[$at]['then'] = self::withinBody((array) ($node['then'] ?? []), $data, $loops, $walks);

                    if (is_array($node['else'] ?? null))
                        {
                        $nodes[$at]['else'] = self::withinBody($node['else'], $data, $loops, $walks);
                        }
                    break;

                case 'unless':
                    $nodes[$at]['body'] = self::withinBody((array) ($node['body'] ?? []), $data, $loops, $walks);
                    break;

                case 'each':
                    $in    = (array) $node['in'];
                    $inner = $walks;

                    if (($in['kind'] ?? '') === 'name' && isset($data[(string) $in['name']])
                        && !in_array((string) $in['name'], $loops, true)
                        && self::dataWalk((array) ($in['steps'] ?? []), $data[(string) $in['name']]))
                        {
                        $inner[] = (string) $in['name'];
                        }

                    $nodes[$at]['body'] = self::withinBody(
                        (array) ($node['body'] ?? []),
                        $data,
                        array_merge($loops, [(string) $node['as'], 'first', 'last']),
                        $inner
                    );
                    break;
                }
            }

        return $nodes;
        }

    /**
     * Whether an {each}'s steps, on a {data} set's own name, walk rows of
     * that set: none (the whole set), one key on a set indexed by two
     * columns, or one key step on an anchored set (1.13.0). The walker's
     * walksDataSet() is the same rule; the two must agree.
     *
     * @param array<int,array<string,mixed>> $steps
     * @param array<string,mixed>            $attrs the set's {data} attributes
     */
    public static function dataWalk(array $steps, array $attrs): bool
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
     * R6 and R7 of M1 Part 7 (L830toCR2075.md 2026-10-28 ~11:50), once the
     * whole sheet is read: how a {data} set may be read by its name.
     *
     * R6: A SUMMARY WITH NO `group` IS ONE ROW, handed over as that row, so it
     * is read by its fields (`stock.count`): not walked, not indexed, not
     * printed whole, and not by a field it does not ask for.
     *
     * R7: A SET WITH NO `index` IS A LIST, numbered from 0, so a dot step on it
     * can never find a row (a name never starts with a digit) and could only
     * ever print nothing. On a set WITH an `index` the dot is a key read
     * (`labels.welcome`) and stays.
     *
     * A loop name shadows a set (as in the walker), and a host set is checked
     * by its own rules; variablePath() leaves both out of $setReads.
     *
     * @param array<int,array<string,mixed>> $blocks
     */
    private function setReads(array $blocks): void
        {
        $sets = [];

        foreach ($blocks as $block)
            {
            if (($block['kind'] ?? '') === 'data')
                {
                $sets[(string) $block['name']] = (array) $block['attrs'];
                }
            }

        foreach ($this->setReads as $read)
            {
            $name = (string) $read['path']['name'];

            $steps    = $read['path']['steps'] ?? [];
            $first    = $steps[0] ?? null;
            $firstTwo = $first !== null && ($first['step'] ?? '') === 'index' && isset($first['keys']);

            if (!isset($sets[$name]))
                {
                // TWO KEYS READ ONLY A {data} SET (1.9.0). A name no loop binds
                // and no host supplies, and no {data} block declares, has no
                // rows to find.
                if ($firstTwo)
                    {
                    throw SheetError::at(
                        $read['line'],
                        '`' . $name . '` is not a {data} set of this sheet, so ' . $name . '[…, …] finds nothing.'
                            . ' Two keys read one row of a {data} set indexed by two columns.',
                        $this->where
                    );
                    }

                continue;
                }

            $attrs = $sets[$name];
            $words = array_values(array_filter(self::SUMMARY_WORDS, static function (string $w) use ($attrs): bool {
                return isset($attrs[$w]);
            }));

            if ($words !== [] && !isset($attrs['group']))
                {
                $wrong = $read['use'] === 'each'
                    || ($first === null && $read['use'] !== 'test')
                    || ($first !== null && (($first['step'] ?? '') !== 'field' || !in_array($first['name'], $words, true)))
                    || count($steps) > 1;

                if ($wrong)
                    {
                    throw SheetError::at(
                        $read['line'],
                        '`' . $name . '` is one row (a summary with no `group`); read its fields: ' . $name . '.'
                            . implode(', ' . $name . '.', $words) . '.',
                        $this->where
                    );
                    }

                continue;
                }

            if (isset($attrs['anchor']))
                {
                $this->anchorReads($name, $attrs, $read, $steps);
                continue;
                }

            $this->twoKeyReads($name, $attrs, $read, $first, $firstTwo);

            if (!isset($attrs['index']) && $first !== null && ($first['step'] ?? '') === 'field')
                {
                $row = $words === [] ? substr($name, 0, 1) : 'r';

                throw SheetError::at(
                    $read['line'],
                    '`' . $name . '` is a list of rows with no `index`, so `' . $name . '.' . $first['name']
                        . '` can never find one. Walk it ({each ' . $row . ' in ' . $name . '}{' . $row . '.'
                        . $first['name'] . '}{/each}) or give it an `index` and read ' . $name . '[<key>].'
                        . $first['name'] . '.',
                    $this->where
                );
                }
            }
        }

    /**
     * How an anchored set is read (1.12.0, G2; L830's 2). Walked whole, it is
     * every row, in its `order`. Read with keys, one per anchor column, it
     * is the LIST of rows whose range holds them (Danny 1 a: every note on a
     * verse shows), so it is walked or tested, never printed, and nothing
     * follows the key. New refusals, so RULES 20.
     *
     * @param array<string,mixed>            $attrs
     * @param array<string,mixed>            $read
     * @param array<int,array<string,mixed>> $steps
     */
    private function anchorReads(string $name, array $attrs, array $read, array $steps): void
        {
        $columns = (array) ($attrs['anchor']['from'] ?? []);
        $keys    = '[<' . implode('>, <', $columns) . '>]';
        $first   = $steps[0] ?? null;

        if ($first === null)
            {
            return;
            }

        if (($first['step'] ?? '') !== 'index')
            {
            throw SheetError::at($read['line'], '`' . $name . '` is anchored, so a name after a dot finds nothing in it. Walk'
                . ' it ({each n in ' . $name . '}), or read the rows that cover one place, {each n in ' . $name . $keys . '}.',
                $this->where);
            }

        $count = isset($first['keys']) ? count((array) $first['keys']) : 1;

        if ($count !== count($columns))
            {
            throw SheetError::at($read['line'], '`' . $name . '` is anchored by ' . count($columns) . ' column(s) at each end,'
                . ' so it is read with ' . count($columns) . ' key(s): ' . $name . $keys . '.', $this->where);
            }

        if (count($steps) > 1 || !self::walkedOrTested($read))
            {
            throw SheetError::at($read['line'], $name . $keys . ' is a list of rows (every row whose range holds the key), so'
                . ' it is walked, {each n in ' . $name . $keys . '}{n.<column>}{/each}, or tested, {if ' . $name . $keys
                . '}, and a field is read from each row.', $this->where);
            }
        }

    /**
     * A list of rows is walked, or tested alone (`{if x}`, `{if not x}`):
     * never printed, compared, filtered, used as a key or as the set after
     * `in` (1.13.0). One rule for an anchored key (1.12.0) and one key on a
     * two-column set (1.13.0).
     *
     * @param array<string,mixed> $read one entry of $this->setReads
     */
    private static function walkedOrTested(array $read): bool
        {
        return $read['use'] === 'each' || ($read['use'] === 'test' && !empty($read['alone']));
        }

    /**
     * How a set indexed by two columns is read, and that only such a set is
     * read with two keys (1.9.0, BlueFusionMetrics M2 Part 7, P7-Q2 A).
     * New refusals, so they ride RULES 18.
     *
     * A set indexed by `pupil, lesson` is keyed by both: each value of
     * `pupil` holds the rows of that pupil, keyed by `lesson`. So it is read
     * one row at a time, `finished[<pupil>, <lesson>]`; a dot is refused (no
     * name can be both keys), and so is walking it whole (the loader groups
     * it by `pupil`, so there is no one order). Two keys on a set with one
     * column or none are refused too.
     *
     * ONE KEY IS THE LIST OF ONE PUPIL'S ROWS (1.13.0, BlueFusionMetrics E2
     * decision 17 A, Danny 12-08; L830toCR2075.md 12-08 ~07:55). The loader
     * already holds it ($out[$pupil] is that pupil's rows, in the set's
     * order), so `{each r in finished[<pupil>]}` costs that pupil's rows,
     * not the whole set. A list, so it is walked or tested alone and nothing
     * follows the key, as an anchored key. RULES 21.
     *
     * @param array<string,mixed>      $attrs the set's attributes
     * @param array<string,mixed>      $read  one entry of $this->setReads
     * @param array<string,mixed>|null $first the read's first step
     */
    private function twoKeyReads(string $name, array $attrs, array $read, ?array $first, bool $firstTwo): void
        {
        $two = isset($attrs['index']) && is_array($attrs['index']);

        if ($firstTwo && !$two)
            {
            throw SheetError::at(
                $read['line'],
                isset($attrs['index'])
                    ? '`' . $name . '` is indexed by one column (`' . $attrs['index'] . '`), so it is read with one key: '
                        . $name . '[<' . $attrs['index'] . '>]. Two keys read a set indexed by two columns.'
                    : '`' . $name . '` has no `index`, so no key finds a row in it. To read it by two values, give it'
                        . ' `index <column>, <column>` and read ' . $name . '[<a>, <b>].',
                $this->where
            );
            }

        if (!$two)
            {
            return;
            }

        $columns = (array) $attrs['index'];
        $read2   = $name . '[<' . $columns[0] . '>, <' . $columns[1] . '>]';
        $read1   = $name . '[<' . $columns[0] . '>]';
        $lead    = '`' . $name . '` is indexed by `' . implode(', ', $columns) . '`';

        if ($first === null && $read['use'] === 'each')
            {
            throw SheetError::at(
                $read['line'],
                $lead . ', so it is not walked whole. Walk the rows of one ' . $columns[0] . ', {each r in ' . $read1
                    . '}, or read one row, ' . $read2 . '.',
                $this->where
            );
            }

        if ($first === null || $firstTwo)
            {
            return;
            }

        if (($first['step'] ?? '') === 'index')
            {
            if (count((array) ($read['path']['steps'] ?? [])) > 1 || !self::walkedOrTested($read))
                {
                throw SheetError::at(
                    $read['line'],
                    $read1 . ' is a list of rows (every row whose `' . $columns[0] . '` is the key, in the set\'s order),'
                        . ' so it is walked, {each r in ' . $read1 . '}{r.<column>}{/each}, or tested, {if ' . $read1
                        . '}, and a field is read from each row. One row is ' . $read2 . '.',
                    $this->where
                );
                }

            return;
            }

        throw SheetError::at(
            $read['line'],
            ($first['step'] ?? '') === 'field'
                ? $lead . ', so a name after a dot cannot find a row in it: it is read ' . $read2 . '.'
                : $lead . ', so it is read ' . $read2 . ': both keys, in that order.',
            $this->where
        );
        }

    /**
     * One `{…}` at the top level, dispatched through the registry.
     */
    private function topBlock(): array
        {
        $open = $this->take();
        $name = $this->peek();

        if ($name->kind === 'slash')
            {
            $closes = $this->tokens[$this->at + 1] ?? null;
            $named  = $closes !== null && $closes->kind === 'name' ? '{/' . $closes->value . '}' : 'A closing tag';

            throw SheetError::at(
                $open->line,
                $named . ' closes a block that was never opened.',
                $this->where
            );
            }

        if ($name->kind !== 'name')
            {
            throw SheetError::at(
                $open->line,
                'A { at the top level starts a block, so a block name belongs here, not ' . $name->describe() . '.',
                $this->where
            );
            }

        if (!array_key_exists($name->value, self::BLOCKS))
            {
            throw SheetError::at(
                $name->line,
                '`' . $name->value . '` is not a block this format has. The blocks are: '
                    . implode(', ', array_keys(self::BLOCKS)) . '.',
                $this->where
            );
            }

        $method = self::BLOCKS[$name->value];

        if ($method === null)
            {
            throw SheetError::at(
                $name->line,
                '`{' . $name->value . '}` is a block this format has and this parser does not read yet.',
                $this->where
            );
            }

        $this->at++;

        return $this->$method($open->line);
        }

    /**
     * `{plugin …}` — the manifest of a single-file plugin.
     *
     * The refusals are the interesting half. cbs-sheets.md §2 derives them from
     * one rule: a key means the same thing in `plugin.json` and in a `{plugin}`
     * block, or it does not exist in one of them. Refusing by name with a
     * sentence, rather than ignoring, is what stops an author writing `slug`,
     * seeing it accepted, and believing it did something.
     */
    private function plugin(int $line): array
        {
        $fields = $this->attributes(self::PLUGIN_FIELDS, self::PLUGIN_REFUSED, 'plugin', $line);

        $missing = array_values(array_diff(self::PLUGIN_REQUIRED, array_keys($fields)));

        if ($missing !== [])
            {
            throw SheetError::at(
                $line,
                'A {plugin} block must give ' . implode(', ', self::PLUGIN_REQUIRED)
                    . '. Missing: ' . implode(', ', $missing) . '.',
                $this->where
            );
            }

        return ['kind' => 'plugin', 'fields' => $fields, 'line' => $line];
        }

    /**
     * `{data <name> …}` — a dataset, its filter, its anchor and when it loads.
     *
     * `from` is required because a dataset with no table is not a partial
     * declaration, it is a sentence with the noun left out. The other four are
     * genuinely optional: a set with no `where` is the whole table, with no
     * `order` is arbitrary, with no `index` is reachable only by {each}, and
     * with no `load` takes the default scope.
     */
    private function data(int $line): array
        {
        $name = $this->peek();

        if ($name->kind !== 'name')
            {
            throw SheetError::at(
                $line,
                'A {data} block is named — {data notes …} — and the name comes straight after `data`.',
                $this->where
            );
            }

        if (in_array($name->value, self::DATA_NAME_TAKEN, true))
            {
            throw SheetError::at(
                $name->line,
                'A {data} block is named — {data notes …} — and `' . $name->value
                    . '` is one of its own attribute keywords, so the name is missing.',
                $this->where
            );
            }

        // A HOST SET'S NAME IS TAKEN (G4 step 5, L830's condition b). A host
        // set and a {data} set land in one scope in the walker, so one would
        // silently hide the other. Every kind's sets, not only those of a
        // page this sheet draws: when slots carry sets they meet anywhere.
        // A new refusal, so it rides SheetRegistry::RULES 3.
        $owner = SheetRegistry::setKind($name->value);

        if ($owner !== null)
            {
            throw SheetError::at(
                $name->line,
                'A {data} block cannot be called `' . $name->value . '`: the page kind `' . $owner
                    . '` supplies a set of that name, and the two would hide each other. Name this set something else.',
                $this->where
            );
            }

        $this->at++;

        // THE ENGINE'S TWO SCOPES, THEN THE HOST'S (M1 Part 2). A scope no host
        // registered is refused by the closed-list fault, which prints them.
        $spec         = self::DATA_ATTRS;
        $spec['load'] = SheetRegistry::scopeNames();

        $attrs = $this->attributes($spec, [], 'data', $line);

        if (!isset($attrs['from']))
            {
            throw SheetError::at(
                $line,
                'The {data ' . $name->value . '} block does not say what it reads. Add `from <table>`, naming the suffix of a table this plugin owns.',
                $this->where
            );
            }

        // A HOST SCOPE IS A PROMISE ABOUT THE `where` (P2-Q2 A, M1 Part 2).
        // `load chapter` covers $book and $chapter: the set is fetched once and
        // read for every verse, so a `where` naming $verse would make the
        // promise false - it answered 1290's open question "may a `where` name
        // a variable finer than its scope?". The engine's `request` and
        // `demand` limit nothing. A new refusal, so it rides RULES 6.
        $covers = isset($attrs['load']) ? SheetRegistry::scopeVariables((string) $attrs['load']) : null;

        if ($covers !== null && isset($attrs['where']))
            {
            $named = [];
            self::whereVariables($attrs['where'], $named);

            foreach ($named as $root => $at)
                {
                if (!in_array($root, $covers, true))
                    {
                    throw SheetError::at(
                        $at > 0 ? $at : $line,
                        '`$' . $root . '` is not part of `load ' . $attrs['load'] . '`, which covers $'
                            . implode(' and $', $covers) . ': the set {data ' . $name->value
                            . '} is fetched once for all of them. Use `load request`, or index the set and'
                            . ' read one row of it where $' . $root . ' is known.',
                        $this->where
                    );
                    }
                }
            }

        $this->summaryRules($name->value, $attrs, $line);

        if (isset($attrs['anchor']))
            {
            $this->anchorRules($name->value, $attrs, $line);
            }

        return [
            'kind'  => 'data',
            'name'  => $name->value,
            'attrs' => $attrs,
            'line'  => $line,
        ];
        }

    /**
     * R2 to R5 of M1 Part 7 (L830toCR2075.md 2026-10-28 ~11:50): what a
     * summary's `group`, `index` and `order` may say. R1 is value()'s `count`
     * shape; whether a column exists, and is a number for `sum` and
     * `average`, is SheetInstaller::verify()'s, where install.cbs is open.
     * New refusals, so they ride RULES 10.
     *
     * @param array<string,mixed> $attrs
     */
    private function summaryRules(string $set, array $attrs, int $line): void
        {
        $words = array_values(array_filter(self::SUMMARY_WORDS, static function (string $w) use ($attrs): bool {
            return isset($attrs[$w]);
        }));
        $group = isset($attrs['group']) ? (string) $attrs['group'] : null;

        if ($words === [])
            {
            if ($group !== null)
                {
                throw SheetError::at(
                    $line,
                    '`group` gathers rows for a summary, and {data ' . $set . '} asks for none. Add `count rows`,'
                        . ' or remove `group`.',
                    $this->where
                );
                }

            return;
            }

        if ($group !== null && in_array($group, self::SUMMARY_WORDS, true))
            {
            throw SheetError::at(
                $line,
                'A summary row already has a field `' . $group . '`, so `group ' . $group . '` would give it two.'
                    . ' Group by another column.',
                $this->where
            );
            }

        if (isset($attrs['index']))
            {
            // TWO COLUMNS ARE REFUSED IN A SUMMARY (1.9.0): each of its rows is
            // one value of `group`, which takes one column, so the index can
            // only be that one.
            // A summary with no `group` keeps its own message below.
            if (is_array($attrs['index']) && $group !== null)
                {
                throw SheetError::at(
                    $line,
                    'In a summary, `index` takes one column, the `group` column (`' . $group . '`): each row is one'
                        . ' value of it.',
                    $this->where
                );
                }

            $index = is_array($attrs['index']) ? implode(', ', $attrs['index']) : (string) $attrs['index'];

            if ($group === null)
                {
                throw SheetError::at(
                    $line,
                    'A summary with no `group` is one row, read by its name (' . $set . '.' . $words[0]
                        . '): there is nothing to index. Remove `index ' . $index . '`.',
                    $this->where
                );
                }

            if ($index !== $group)
                {
                throw SheetError::at(
                    $line,
                    'In a summary, `index` can only be the `group` column (`' . $group . '`): each row is one value'
                        . ' of it.',
                    $this->where
                );
                }
            }

        if (isset($attrs['order']))
            {
            $order = (string) $attrs['order'];

            if ($group === null)
                {
                throw SheetError::at(
                    $line,
                    'A summary with no `group` is one row: there is nothing to order. Remove `order ' . $order . '`.',
                    $this->where
                );
                }

            if ($order !== $group && !in_array($order, $words, true))
                {
                throw SheetError::at(
                    $line,
                    'In a summary, `order` names one of its own words (' . implode(', ', $words) . ') or the'
                        . ' `group` column (`' . $group . '`).',
                    $this->where
                );
                }
            }
        }

    /**
     * Every `$variable` a parsed `where` names: root => the line it is on.
     *
     * WALKS EVERY ARRAY rather than the expression's node kinds, so a new
     * operator in SheetExpression cannot hide a variable from the scope
     * check. A variable inside another's `[ ]` key is found the same way.
     *
     * @param mixed             $node
     * @param array<string,int> $found
     */
    private static function whereVariables($node, array &$found): void
        {
        if (!is_array($node))
            {
            return;
            }

        if (($node['kind'] ?? '') === 'var' && is_string($node['name'] ?? null))
            {
            $found[$node['name']] ??= (int) ($node['line'] ?? 0);
            }

        foreach ($node as $child)
            {
            self::whereVariables($child, $found);
            }
        }

    /**
     * `{table <name> [version N] …}` — schema and migration.
     *
     * ONE TOKEN OF LOOKAHEAD SEPARATES A MIGRATION MARKER FROM A COLUMN.
     * `version 2` is a marker; `version text 20` is a column called version,
     * because a number cannot be a type name. That is the whole reason
     * `version` needs no place on the reserved list, and it is worth reading
     * twice before anybody adds one.
     *
     * AN `add` WITHOUT A VERSION IS REFUSED. A migration step writes
     * `#__plugin_table.schema_version`, so a step with no number cannot be
     * recorded and cannot be replayed. That is structural rather than a taste
     * call, which is why it is enforced here while the required-field question
     * for {behavior} is left open.
     */
    private function table(int $line): array
        {
        $name = $this->peek();

        if ($name->kind !== 'name')
            {
            throw SheetError::at(
                $line,
                'A {table} block is named — {table note …} — and the name comes straight after `table`.',
                $this->where
            );
            }

        $this->at++;

        $version = null;
        $marker  = $this->peek();

        if ($marker->kind === 'name' && $marker->value === 'version')
            {
            $after = $this->tokens[$this->at + 1] ?? null;

            if ($after !== null && $after->kind === 'number')
                {
                $version = (int) $after->value;
                $this->at += 2;
                }
            }

        $columns   = [];
        $adds      = [];
        $key       = null;
        $keyLine   = 0;
        $seen      = [];
        $owned     = false;
        $ownedLine = 0;

        while (true)
            {
            $token = $this->peek();

            if ($token->is('close'))
                {
                $this->at++;
                break;
                }

            if ($token->is('eof'))
                {
                throw SheetError::at(
                    $line,
                    'A {table} block was opened here and never closed. Every block ends with }.',
                    $this->where
                );
                }

            if ($token->kind === 'name' && $token->value === 'key')
                {
                if ($key !== null)
                    {
                    throw SheetError::at(
                        $token->line,
                        'A {table} block has one `key` line; it was already given on line ' . $keyLine . '.',
                        $this->where
                    );
                    }

                $this->at++;
                $keyLine = $token->line;
                $key     = $this->columnList();

                // A NUMBER CANNOT FOLLOW A KEY LIST. The list ends at `}` or at
                // the next column's name, so a number here means the author
                // wrote `key text 40` meaning a COLUMN called key — the exact
                // case cbs-grammar.ebnf §9 uses to state the rule. `key` always
                // opens this line, so the repair is the quotes, and saying that
                // beats reporting a stray number two words to the right.
                if ($this->peek()->kind === 'number')
                    {
                    throw SheetError::at(
                        $token->line,
                        '`key` ' . self::TABLE_RESERVED['key']
                            . ', so a column of that name is written "key" — quoted, the way MariaDB'
                            . ' requires for its own reserved words.',
                        $this->where
                    );
                    }

                continue;
                }

            // `owned` (M1 Part 8, P8-Q2 A): a line of its own, taking nothing.
            // It is a COLUMN called owned only when a type follows it and the
            // word after that is not a type too (`owned text 40`, `owned
            // flag }`), and then the repair is the quotes, as for `key`. In
            // `owned` then `title text 40`, title is no type; in `owned` then
            // `text text 40`, the second `text` is the column's type.
            if ($token->kind === 'name' && $token->value === 'owned')
                {
                $after  = $this->tokens[$this->at + 1] ?? null;
                $after2 = $this->tokens[$this->at + 2] ?? null;

                if ($after !== null && $after->kind === 'name' && SheetRegistry::typeSpec($after->value) !== null
                    && !($after2 !== null && $after2->kind === 'name' && SheetRegistry::typeSpec($after2->value) !== null))
                    {
                    throw SheetError::at(
                        $token->line,
                        '`owned` ' . self::TABLE_RESERVED['owned']
                            . ', so a column of that name is written "owned" — quoted, the way a reserved word is.',
                        $this->where
                    );
                    }

                if ($version !== null)
                    {
                    throw SheetError::at(
                        $token->line,
                        '`owned` belongs in the table\'s own block, {table ' . $name->value . '}, not in a `version '
                            . $version . '` block: whether a table\'s rows belong to a person is not a migration.',
                        $this->where
                    );
                    }

                if ($owned)
                    {
                    throw SheetError::at(
                        $token->line,
                        'A {table} block has one `owned` line; it was already given on line ' . $ownedLine . '.',
                        $this->where
                    );
                    }

                $owned     = true;
                $ownedLine = $token->line;
                $this->at++;
                continue;
                }

            if ($token->kind === 'name' && $token->value === 'add')
                {
                if ($version === null)
                    {
                    throw SheetError::at(
                        $token->line,
                        '`add` is a step of a NUMBERED migration, so the block needs `version N` after its name: {table '
                            . $name->value . ' version 2}.',
                        $this->where
                    );
                    }

                $this->at++;
                $this->full(count($columns) + count($adds), $token->line, 'A {table} block declares');
                $adds[] = $this->columnDef($seen);
                continue;
                }

            $this->full(count($columns) + count($adds), $token->line, 'A {table} block declares');
            $columns[] = $this->columnDef($seen);
            }

        return [
            'kind'    => 'table',
            'name'    => $name->value,
            'version' => $version,
            'columns' => $columns,
            'key'     => $key,
            'add'     => $adds,
            'owned'   => $owned,
            'line'    => $line,
        ];
        }

    /**
     * `{action <name> …}` — one change a form may make (M1 Part 8).
     *
     * Everything that can be decided from this block alone is decided here,
     * at the author's line. What needs install.cbs or the site's lists is
     * SheetActions::plan()'s (C2 of L830toCR2075.md 2026-10-28 ~12:40).
     *
     * @return array<string,mixed>
     */
    private function action(int $line): array
        {
        $name = $this->peek();

        if ($name->kind !== 'name' || isset(self::ACTION_ATTRS[$name->value]))
            {
            throw SheetError::at(
                $line,
                'An {action} block is named — {action add_note …} — and the name comes straight after `action`.',
                $this->where
            );
            }

        if (preg_match('/^[a-z][a-z0-9_]*\z/', $name->value) !== 1 || strlen($name->value) > self::MAX_NAME)
            {
            throw SheetError::at(
                $name->line,
                'An action\'s name is lower-case letters, digits and _, starting with a letter, at most '
                    . self::MAX_NAME . ' characters: `' . substr($name->value, 0, 40) . '` is not.',
                $this->where
            );
            }

        if (isset($this->actionsSeen[$name->value]))
            {
            throw SheetError::at(
                $line,
                'The action `' . $name->value . '` is declared twice; it was already declared on line '
                    . $this->actionsSeen[$name->value] . '. A form names one action, so each name means one thing.',
                $this->where
            );
            }

        if (count($this->actionsSeen) >= self::MAX_ACTIONS)
            {
            throw SheetError::at(
                $line,
                'A sheet declares at most ' . self::MAX_ACTIONS . ' actions, and this is one more.',
                $this->where
            );
            }

        $this->actionsSeen[$name->value] = $line;
        $this->at++;

        $attrs = $this->attributes(self::ACTION_ATTRS, [], 'action', $line);
        $what  = 'The action `' . $name->value . '`';

        foreach (['kind' => 'what it does: kind add, change, remove or set',
                  'table' => 'which table it changes: table <suffix>',
                  'allow' => 'the permission a person needs to run it: allow <name.name>'] as $key => $says)
            {
            if (!isset($attrs[$key]))
                {
                throw SheetError::at($line, $what . ' does not say ' . $says . '.', $this->where);
                }
            }

        $kind = (string) $attrs['kind'];

        // A SITE WORD ON A KIND IT WAS NOT REGISTERED FOR (M1 Part 12),
        // refused here because `kind` may be written after the word.
        foreach ((array) ($attrs['words'] ?? []) as $word => $said)
            {
            $kinds = array_values((array) (SheetRegistry::siteWord('action', (string) $word)['kinds'] ?? []));

            if (!in_array($kind, $kinds, true))
                {
                $list = count($kinds) === 1
                    ? $kinds[0]
                    : implode(', ', array_slice($kinds, 0, -1)) . ' or ' . $kinds[count($kinds) - 1];

                throw SheetError::at(
                    (int) $said['line'],
                    '`' . $word . '` stands on ' . $list . ' actions, and `' . $name->value . '` is '
                        . ($kind === 'add' ? 'an' : 'a') . ' ' . $kind . '.',
                    $this->where
                );
                }
            }

        if ($kind === 'remove' && isset($attrs['fields']))
            {
            throw SheetError::at(
                $line,
                $what . ' removes a row, so it takes no `fields`: nothing is sent to be stored.',
                $this->where
            );
            }

        if ($kind !== 'remove' && !isset($attrs['fields']))
            {
            throw SheetError::at(
                $line,
                $what . ' does not say which columns a form may send. Add `fields <column>, …`'
                    . ($kind === 'set' ? ' (one column, for set)' : '') . '.',
                $this->where
            );
            }

        if ($kind === 'set' && count((array) $attrs['fields']) !== 1)
            {
            throw SheetError::at(
                $line,
                $what . ' sets one field, so `fields` names exactly one column; it names '
                    . count((array) $attrs['fields']) . '. To store several, use kind change.',
                $this->where
            );
            }

        $named = [];

        foreach ((array) ($attrs['fields'] ?? []) as $field)
            {
            if (isset($named[$field]))
                {
                throw SheetError::at($line, $what . ' names the column `' . $field . '` twice in `fields`.', $this->where);
                }

            $named[$field] = true;
            }

        // `with` (M1 Part 11, P9-Q4 A): columns the site fills from the page,
        // kept in the node as column => "$name.field". A remove stores
        // nothing, and a column is either sent by the form or taken from the
        // page, never both: the two could only disagree.
        if (isset($attrs['with']))
            {
            $with = [];

            foreach ((array) $attrs['with'] as $column => $from)
                {
                if ($kind === 'remove')
                    {
                    throw SheetError::at(
                        (int) $from['line'],
                        $what . ' removes a row, so it takes no `with`: nothing is stored.',
                        $this->where
                    );
                    }

                if (isset($named[$column]))
                    {
                    throw SheetError::at(
                        (int) $from['line'],
                        $what . ' names `' . $column . '` in `fields` (sent by the form) and in a `with` (taken from the'
                            . ' page). It is one or the other.',
                        $this->where
                    );
                    }

                // `$event.row.<column>` IS A REACTION'S (1.8.0): an action's
                // `with` takes a page value, and a page has no event.
                if (($from['sub'] ?? null) !== null)
                    {
                    throw SheetError::at(
                        (int) $from['line'],
                        $what . ' fills `' . $column . '` from `$' . $from['root'] . '.' . $from['field'] . '.' . $from['sub']
                            . '`, and only a reaction reads a column of the row an event is about. An action\'s `with` takes'
                            . ' a page value: one $name and one field, such as $at.id.',
                        $this->where
                    );
                    }

                $with[(string) $column] = '$' . $from['root'] . '.' . $from['field'];
                }

            $attrs['with'] = $with;
            }

        // `beside` (M1 Part 15, P15-Q3 A): a column the site fills with the id
        // of the row the form is drawn beside. A remove stores nothing; a
        // column sent by the form, or taken from the page, cannot also be
        // the row's: the two could only disagree.
        if (isset($attrs['beside']))
            {
            $beside = (string) $attrs['beside'];

            if ($kind === 'remove')
                {
                throw SheetError::at(
                    $line,
                    $what . ' removes a row, so it takes no `beside`: nothing is stored.',
                    $this->where
                );
                }

            if (isset($named[$beside]))
                {
                throw SheetError::at(
                    $line,
                    $what . ' names `' . $beside . '` in `fields` (sent by the form) and in `beside` (the row the form'
                        . ' is drawn beside). It is one or the other.',
                    $this->where
                );
                }

            if (isset($attrs['with'][$beside]))
                {
                throw SheetError::at(
                    $line,
                    $what . ' fills `' . $beside . '` from the page (with ' . $beside . ' = ' . $attrs['with'][$beside]
                        . ') and in `beside` (the row the form is drawn beside). It is one or the other.',
                    $this->where
                );
                }
            }

        // NO DEFAULT FOR `rows` (P8-Q4 A). A forgotten line would otherwise
        // either let anyone holding the permission change anyone's rows, or
        // block everyone; the author decides it in writing.
        if ($kind === 'add' && isset($attrs['rows']))
            {
            throw SheetError::at(
                $line,
                $what . ' adds a row, and no row exists yet, so `rows` has nothing to limit. On an `owned`'
                    . ' table the new row is the person\'s.',
                $this->where
            );
            }

        if ($kind !== 'add' && !isset($attrs['rows']))
            {
            throw SheetError::at(
                $line,
                $what . ' ' . ($kind === 'remove' ? 'removes' : 'changes') . ' rows, so it must say whose:'
                    . ' `rows any` (any row the site lets the person reach) or `rows own` (only the person\'s own).'
                    . ' Nothing is assumed.',
                $this->where
            );
            }

        return [
            'kind'  => 'action',
            'name'  => $name->value,
            'attrs' => $attrs,
            'line'  => $line,
        ];
        }

    /**
     * `{field <table>.<column> …}` — what may be stored in one column, for
     * every action that writes it (M1 Part 8, P8-Q1 A).
     *
     * @return array<string,mixed>
     */
    private function field(int $line): array
        {
        $table = $this->peek();

        if ($table->kind !== 'name' || isset(self::FIELD_ATTRS[$table->value]))
            {
            throw SheetError::at(
                $line,
                'A {field} block names the column its rules are for — {field note.text …} — straight after `field`.',
                $this->where
            );
            }

        $this->at++;

        if (!$this->peek()->is('dot'))
            {
            throw SheetError::at(
                $table->line,
                'A {field} block names a table and one of its columns, joined by a dot: {field '
                    . $table->value . '.<column> …}.',
                $this->where
            );
            }

        $this->at++;
        $column = $this->peek();

        // A COLUMN NAMED BY A RESERVED WORD IS QUOTED here as in {table}, and
        // held to the same shape for the same reason (CBE1 Part 3).
        if ($column->kind === 'string')
            {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*\z/', $column->value) !== 1)
                {
                throw SheetError::at(
                    $column->line,
                    'A quoted column name is still a name: letters, digits and _, starting with a letter or _.',
                    $this->where
                );
                }
            }
        elseif ($column->kind !== 'name')
            {
            throw SheetError::at(
                $column->line,
                'A {field} block names a column after the dot, not ' . $column->describe() . '.',
                $this->where
            );
            }
        elseif (isset(self::TABLE_RESERVED[$column->value]))
            {
            throw SheetError::at(
                $column->line,
                '`' . $column->value . '` ' . self::TABLE_RESERVED[$column->value]
                    . ', so a column of that name is written "' . $column->value . '", as in {table}.',
                $this->where
            );
            }

        $this->at++;
        $key = $table->value . '.' . $column->value;

        if (isset($this->fieldsSeen[$key]))
            {
            throw SheetError::at(
                $line,
                'The rules for `' . $key . '` are already given on line ' . $this->fieldsSeen[$key]
                    . '. A column has one {field} block, so its rules are read in one place.',
                $this->where
            );
            }

        $this->fieldsSeen[$key] = $line;

        $rules = $this->attributes(self::FIELD_ATTRS, [], 'field', $line);

        if ($rules === [])
            {
            throw SheetError::at(
                $line,
                'The {field ' . $key . '} block gives no rule. It takes: ' . implode(', ', array_keys(self::FIELD_ATTRS))
                    . (SheetRegistry::siteWordNames('field') === []
                        ? ''
                        : '; and this site\'s own: ' . implode(', ', SheetRegistry::siteWordNames('field'))) . '.',
                $this->where
            );
            }

        // `one_of <table> matching <column>` (M1 Part 11) comes back from
        // value() as a pair; the node carries it as two rules, so a site that
        // reads `one_of` as a table name (1.2.0) still reads one.
        if (isset($rules['one_of']) && is_array($rules['one_of']))
            {
            $flat = [];

            foreach ($rules as $rule => $value)
                {
                if ($rule === 'one_of')
                    {
                    $flat['one_of']   = $value['table'];
                    $flat['matching'] = $value['matching'];
                    continue;
                    }

                $flat[$rule] = $value;
                }

            $rules = $flat;
            }

        // TWO ANSWERS TO ONE QUESTION. `choices` already says exactly what may
        // be stored, so `one_of` or `length` beside it could only disagree.
        foreach (['one_of', 'length'] as $other)
            {
            if (isset($rules['choices'], $rules[$other]))
                {
                throw SheetError::at(
                    $line,
                    'The {field ' . $key . '} block gives `choices` and `' . $other . '`. `choices` says exactly what'
                        . ' may be stored, so the two could only disagree; keep one.',
                    $this->where
                );
                }
            }

        return [
            'kind'   => 'field',
            'table'  => $table->value,
            'column' => $column->value,
            'rules'  => $rules,
            'line'   => $line,
        ];
        }

    /**
     * One `<column> <type> [N]` pair.
     *
     * @param  array<string,int> $seen column name => the line it was declared on
     * @return array<string,mixed>
     */
    private function columnDef(array &$seen): array
        {
        [$column, $token] = $this->columnName();

        if (isset($seen[$column]))
            {
            throw SheetError::at(
                $token->line,
                'The column `' . $column . '` is declared twice; it was already declared on line ' . $seen[$column] . '.',
                $this->where
            );
            }

        $seen[$column] = $token->line;

        $type = $this->peek();
        $spec = $type->kind === 'name' ? SheetRegistry::typeSpec($type->value) : null;

        if ($spec === null)
            {
            $types = SheetRegistry::typeNames();

            throw SheetError::at(
                $type->line,
                'The column `' . $column . '` needs a type. '
                    . ($types === []
                        ? 'This site registers no column types, so a sheet here cannot declare a table.'
                        : 'The types are: ' . implode(', ', $types) . '.'),
                $this->where
            );
            }

        $this->at++;
        $size = null;

        if ($spec['length'] !== null)
            {
            $length = $this->peek();

            if ($length->kind !== 'number')
                {
                throw SheetError::at(
                    $length->line,
                    '`' . $type->value . '` takes a length: ' . $type->value . ' ' . min(300, $spec['length']) . '.',
                    $this->where
                );
                }

            $size = (int) $length->value;

            // THE HOST'S CEILING (P2-Q3 A, M1 Part 2). BlueFusionMetrics'
            // `text` stops at 1000; a sheet asking for more is refused here,
            // naming the limit, rather than by MariaDB at install. RULES 6.
            if ($size > $spec['length'])
                {
                throw SheetError::at(
                    $length->line,
                    '`' . $type->value . ' ' . $size . '` is longer than this site allows: at most '
                        . $spec['length'] . '.',
                    $this->where
                );
                }

            $this->at++;
            }

        return ['name' => $column, 'type' => $type->value, 'size' => $size, 'line' => $token->line];
        }

    /** `key book, chapter, verse` — one or more column names. */
    private function columnList(): array
        {
        [$first] = $this->columnName();
        $names   = [$first];

        while ($this->peek()->is('comma'))
            {
            $this->full(count($names), $this->peek()->line, 'A `key` names');
            $this->at++;
            [$next] = $this->columnName();
            $names[] = $next;
            }

        return $names;
        }

    /**
     * Refuse one more item in a list that already holds MAX_LIST (rule 5).
     *
     * @param string $what how the message starts: "A {table} block declares"
     */
    private function full(int $count, int $line, string $what): void
        {
        if ($count >= SheetExpression::MAX_LIST)
            {
            throw SheetError::at(
                $line,
                $what . ' at most ' . SheetExpression::MAX_LIST . ' items, and this is one more. A list that long'
                    . ' is usually two tables, or data that belongs in a {load} file.',
                $this->where
            );
            }
        }

    /**
     * A column name, bare or quoted, with MariaDB's reserved-word rule.
     *
     * @return array{0:string,1:SheetToken}
     */
    private function columnName(): array
        {
        $token = $this->peek();

        // A QUOTED NAME IS STILL A NAME (CBE1 Part 3, 2026-10-26). The quotes
        // exist to let a reserved word be a column ("key"), and nothing else.
        // Until this Part a quoted value was taken whole, so a backtick in it
        // went into the CREATE TABLE and ALTER TABLE text the installer
        // builds: a sheet could add SQL of its own. A bare name cannot hold
        // one (the lexer's name rule), so a quoted one is held to that rule.
        if ($token->kind === 'string')
            {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*\z/', $token->value) !== 1)
                {
                throw SheetError::at(
                    $token->line,
                    'A quoted column name is still a name: letters, digits and _, starting with a letter or _.'
                        . ' The quotes only let a reserved word be a column, as in "key".',
                    $this->where
                );
                }

            $this->longName($token);
            $this->at++;

            return [$token->value, $token];
            }

        if ($token->kind !== 'name')
            {
            throw SheetError::at(
                $token->line,
                'A {table} block is a list of columns, so ' . $token->describe() . ' cannot name one.',
                $this->where
            );
            }

        if (isset(self::TABLE_RESERVED[$token->value]))
            {
            throw SheetError::at(
                $token->line,
                '`' . $token->value . '` ' . self::TABLE_RESERVED[$token->value]
                    . ', so a column of that name is written "' . $token->value
                    . '" — quoted, the way MariaDB requires for its own reserved words.',
                $this->where
            );
            }

        $this->longName($token);
        $this->at++;

        return [$token->value, $token];
        }

    /** A column name longer than MySQL and MariaDB allow is refused here, not at install. */
    private function longName(SheetToken $token): void
        {
        if (strlen($token->value) > self::MAX_NAME)
            {
            throw SheetError::at(
                $token->line,
                'The column name `' . substr($token->value, 0, 20) . '…` is ' . strlen($token->value)
                    . ' characters, and MySQL and MariaDB allow ' . self::MAX_NAME . '.',
                $this->where
            );
            }
        }

    /**
     * A {load} path that names a stream rather than a file is refused at parse.
     *
     * ENGINE RULE 4 (CBE1 Part 3, 2026-10-26). PHP opens `phar://`, `php://`,
     * `zip://`, `data://` and the rest wherever it opens a file, and the phar
     * and http wrappers carry flaws PHP 7.4 never got fixed. The installer
     * puts the plugin's folder in front of the path and proves the result is
     * inside it with realpath(), so a wrapper cannot reach one today. This
     * refusal is before all of that, by shape, so it does not depend on what
     * the host's path function does.
     */
    private function streamPath(string $path, int $line, string $what): void
        {
        if (strpos($path, '://') !== false || stripos(ltrim($path), 'phar:') === 0)
            {
            throw SheetError::at(
                $line,
                $what . ' "' . $path . '" names a stream, not a file: it has "://" in it or starts "phar:". A'
                    . ' {load} reads a file the plugin ships, named from its own folder: "data/notes.tsv".',
                $this->where
            );
            }
        }

    /**
     * `{load "<file>" into <table> …}` — the declarative importer.
     *
     * IT TRUNCATES, and that is the contract install() already has: the shipped
     * file is the one authoritative version, so "make the table match the file"
     * is the whole job and is also the recovery for an import that stopped half
     * way. Nothing here performs it — that is step six — but it is why the block
     * has no merge, upsert or append to spell.
     *
     * A VALUE THAT NEEDS CONVERTING IS THE COLUMN TYPE'S BUSINESS, not the
     * block's (CBE1 Part 6): a type the host registered with a `fill`
     * converter turns each value into what is stored. The block says only
     * which file, which table and which columns.
     *
     * `columns` IS REQUIRED, decided 2026-09-01 and not previously written
     * down. Without it the importer has to assume the file's column order
     * matches the {table} declaration order, and a file that does not match
     * loads silently into the wrong columns. THE ASYMMETRY IS THE ARGUMENT:
     * requiring it now and relaxing later breaks nothing, while allowing it now
     * and requiring it later breaks every sheet written in between. Same shape
     * as reserving `index` before the line that uses it exists.
     */
    private function load(int $line): array
        {
        $file = $this->peek();

        if ($file->kind !== 'string')
            {
            throw SheetError::at(
                $line,
                'A {load} block names the file it reads, quoted: {load "data/notes.tsv" into note}.',
                $this->where
            );
            }

        $this->streamPath($file->value, $file->line, 'The file');

        $this->at++;
        $into = $this->peek();

        if (!($into->kind === 'name' && $into->value === 'into'))
            {
            throw SheetError::at(
                $into->line,
                '`into` belongs between the file and the table it fills: {load "data/notes.tsv" into note}.',
                $this->where
            );
            }

        $this->at++;
        $table = $this->peek();

        if ($table->kind !== 'name')
            {
            throw SheetError::at(
                $table->line,
                'A {load} block names the table it fills — the SUFFIX of a table this plugin owns, never a table name.',
                $this->where
            );
            }

        $this->at++;

        $attrs = $this->attributes(self::LOAD_ATTRS, [], 'load', $line);

        if (!isset($attrs['columns']))
            {
            throw SheetError::at(
                $line,
                'The {load} block into `' . $table->value
                    . '` does not say what the file\'s columns are. Add `columns a, b, c`, in the order they appear in the file.',
                $this->where
            );
            }

        return [
            'kind'  => 'load',
            'file'  => $file->value,
            'into'  => $table->value,
            'attrs' => $attrs,
            'line'  => $line,
        ];
        }

    /**
     * `{behavior <verb> …}` — an interaction core's own script performs.
     *
     * TOP LEVEL ONLY, and bodyTag() is what enforces that: a behavior is per
     * page and `verse.before` fires 176 times on Psalm 119, so 176 identical
     * declarations is either a bug or a misunderstanding, never an intent.
     *
     * A FIELD OF THE WRONG VERB IS TOLD WHERE IT BELONGS. `control` under a
     * `tip` is not a typo and not a guess — it is an author who has the right
     * field and the wrong block, and the one thing they need to hear is which
     * block wanted it. Built by difference rather than written out, so a field
     * moved between verbs cannot leave a stale sentence behind.
     */
    private function behavior(int $line): array
        {
        $verb = $this->peek();

        if ($verb->kind !== 'name')
            {
            throw SheetError::at(
                $line,
                'A {behavior} names what it does — {behavior tip …} — and the verb comes straight after `behavior`.',
                $this->where
            );
            }

        // A SITE'S OWN VERB (M1 Part 15): its fields, each read by its kind,
        // and the ones it requires.
        $site = isset(self::BEHAVIOR_VERBS[$verb->value]) ? null : SheetRegistry::behaviorSpec($verb->value);

        if ($site !== null)
            {
            return $this->siteBehavior($verb->value, $site, $line);
            }

        if (!isset(self::BEHAVIOR_VERBS[$verb->value]))
            {
            // A KNOWN FIELD IN THE VERB'S PLACE MEANS THE VERB IS MISSING, and
            // saying so beats "that is not a behavior" — the author has the
            // right field and no block around it. Same shape as the {data}
            // block naming its own keyword. A site verb's fields count too.
            $all = self::BEHAVIOR_VERBS;

            foreach (SheetRegistry::behaviorNames() as $siteVerb)
                {
                $all[$siteVerb] = (array) (SheetRegistry::behaviorSpec($siteVerb)['fields'] ?? []);
                }

            foreach ($all as $other => $fields)
                {
                if (isset($fields[$verb->value]))
                    {
                    throw SheetError::at(
                        $verb->line,
                        '`' . $verb->value . '` is a field of {behavior ' . $other
                            . '}, not a behavior itself, so the verb is missing.',
                        $this->where
                    );
                    }
                }

            $siteVerbs = SheetRegistry::behaviorNames();

            throw SheetError::at(
                $verb->line,
                '`' . $verb->value . '` is not a behavior. The verbs are: '
                    . implode(', ', array_keys(self::BEHAVIOR_VERBS))
                    . ($siteVerbs === [] ? '' : '; and this site\'s own: ' . implode(', ', $siteVerbs)) . '.',
                $this->where
            );
            }

        $spec    = self::BEHAVIOR_VERBS[$verb->value];
        $refused = [];

        foreach (self::BEHAVIOR_VERBS as $other => $fields)
            {
            if ($other === $verb->value)
                {
                continue;
                }

            foreach (array_keys($fields) as $field)
                {
                if (!isset($spec[$field]) && !isset($refused[$field]))
                    {
                    $refused[$field] = 'it belongs to {behavior ' . $other . '}.';
                    }
                }
            }

        $this->at++;

        $values = $this->attributes($spec, $refused, 'behavior ' . $verb->value, $line);

        return ['kind' => 'behavior', 'verb' => $verb->value, 'fields' => $values, 'line' => $line];
        }

    /**
     * `{behavior <verb> ...}` for a verb the site registered (M1 Part 15).
     *
     * Each field is read by its kind (class, name, dotted, strings: see
     * SheetRegistry::behavior()), at most once, in any order, and kept in the
     * order the site registered them. A field the verb does not take is
     * refused naming the ones it does; a required one left out is refused at
     * the block's line, naming every one missing. Still top level only.
     *
     * THE NODE IS THE SAME SHAPE AS FOR THE ENGINE'S VERBS, so
     * SheetWalker::behaviors() hands both over alike.
     *
     * @param  array{fields:array<string,array{kind:string,required:bool}>} $spec
     * @return array<string,mixed>
     */
    private function siteBehavior(string $verb, array $spec, int $line): array
        {
        $shapes = [];

        foreach ($spec['fields'] as $field => $fieldSpec)
            {
            $shapes[$field] = $fieldSpec['kind'];
            }

        $this->at++;

        $values  = $this->attributes($shapes, [], 'behavior ' . $verb, $line);
        $missing = [];

        foreach ($spec['fields'] as $field => $fieldSpec)
            {
            if ($fieldSpec['required'] && !array_key_exists($field, $values))
                {
                $missing[] = '`' . $field . '`';
                }
            }

        if ($missing !== [])
            {
            throw SheetError::at(
                $line,
                '`{behavior ' . $verb . '}` needs ' . implode(', ', $missing) . '.',
                $this->where
            );
            }

        return ['kind' => 'behavior', 'verb' => $verb, 'fields' => $values, 'line' => $line];
        }

    /**
     * `{on <slot>} … {/on}` — output bound to a slot a theme fires.
     *
     * The slot name is joined HERE and nowhere earlier. `chapter.summary` lexes
     * as name-dot-name because a lexer that knew slot names would need editing
     * every time a theme offered a new one, so this is the first place that can
     * tell a slot name from a field path — and it can only tell because of
     * where it is standing, not because the tokens differ.
     */
    private function on(int $line): array
        {
        $slot = $this->slotName($line);

        // AN EVENT'S NAME MAKES THIS A REACTION (M1 Part 11). The site's
        // registration decides, and SheetRegistry refuses a name that is both.
        $carries = SheetRegistry::eventValues($slot);

        if ($carries !== null)
            {
            return $this->reaction($slot, $carries, $line);
            }

        // A SLOT NOBODY REGISTERED IS REFUSED (P2-Q1 A, M1 Part 2). It used to
        // parse, be checked against the strictest list, and draw nothing for
        // ever: `{on project.sidbar}` looked exactly like a slot no theme had
        // built yet. A new refusal, so it rides SheetRegistry::RULES 6.
        if (SheetRegistry::slotCategory($slot) === null)
            {
            $slots = SheetRegistry::slotNames();

            throw SheetError::at(
                $line,
                '`{on ' . $slot . '}` is not a slot this site draws. '
                    . ($slots === []
                        ? 'This site registers no slots, so nothing a sheet adds can be drawn.'
                        : 'Its slots are: ' . implode(', ', $slots) . '.'),
                $this->where
            );
            }

        $this->openingBrace('on', $line);

        $body = $this->body($line, 'on');

        $this->closer('on', $line);

        // Step four, and it runs HERE rather than in a pass over the finished
        // tree so that a bad tag is reported in document order beside every
        // other fault in the sheet. A second pass reads as a second report.
        // Since 2026-10-21 (M1 Part 1) it also marks a print that is a whole
        // href or src, and hands back the written addresses that name a
        // scheme, which the walker asks the host about before drawing.
        $addresses = SheetMarkup::check($slot, $body, $line, $this->where);

        // And every `$variable` in the body, for the same reason and in the
        // same place (change 4b.1, 2026-10-05). See variables().
        $this->context    = '{on ' . $slot . '}';
        $this->supplied   = SheetRegistry::variablesOf($slot);
        $this->suppliedBy = 'That slot is fired';
        $this->hostSets   = [];
        $this->hostKind   = '';
        $this->loops      = [];
        $this->variables($body);

        $node = ['kind' => 'on', 'slot' => $slot, 'body' => $body, 'line' => $line];

        if ($addresses !== [])
            {
            $node['addresses'] = $addresses;
            }

        return $node;
        }

    /**
     * `{on <event> run <action> with <column> = $event.<value> …}` — a
     * reaction (M1 Part 11, L830toCR2075.md 2026-11-02 ~09:00, point 1).
     *
     * AN ATTRIBUTE BLOCK, NOT A BODY: it draws nothing, so it holds no markup
     * and has no {/on}. It names one `add` action of the same sheets and
     * fills that action's columns from the event's values; SheetActions
     * checks the action, the columns and their types.
     *
     * SINCE 1.8.0 a value may also be `$event.row.<column>`, a column of the
     * row the event is about (BlueFusionMetrics M2 Part 4, 4c-Q1 A), when the
     * event carries `row`. The node keeps it as `row.<column>` beside the
     * plain names; SheetActions finds the row's table (the one table whose
     * actions in these sheets `log` the event) and checks the column there.
     *
     * The site runs it later, through the checks a form's post gets. The
     * engine runs nothing.
     *
     * ONE REACTION PER EVENT IN A SHEET, so what happens when an event comes
     * is read in one place; an author wanting two rows runs one action per
     * event in each of two modules, or asks the site for a host verb.
     *
     * THE NODE IS `reaction`, NOT `on`, so nothing that binds slots can ever
     * take one for a slot, whatever reads the tree.
     *
     * @param  array<int,string> $carries the values the event carries
     * @return array<string,mixed>
     */
    private function reaction(string $event, array $carries, int $line): array
        {
        $what = 'The reaction to `' . $event . '`';

        if (isset($this->reactionsSeen[$event]))
            {
            throw SheetError::at(
                $line,
                'This sheet already reacts to `' . $event . '`, on line ' . $this->reactionsSeen[$event]
                    . '. A sheet has one reaction to an event, so what happens when it comes is read in one place.',
                $this->where
            );
            }

        $this->reactionsSeen[$event] = $line;

        $attrs = $this->attributes(self::REACTION_ATTRS, [], 'on ' . $event, $line);

        // NO BODY. `{on member.added}<p>…</p>{/on}` is an author who took the
        // event for a slot; tell them what the block is, before the missing
        // `run`, which would be the less useful half of the news.
        $next = $this->at;

        while (($this->tokens[$next] ?? null) !== null && $this->tokens[$next]->kind === 'text'
            && trim($this->tokens[$next]->value) === '')
            {
            $next++;
            }

        $token = $this->tokens[$next] ?? null;
        $slash = $this->tokens[$next + 1] ?? null;
        $word  = $this->tokens[$next + 2] ?? null;

        if ($token !== null && (($token->kind === 'text' && trim($token->value) !== '')
            || ($token->is('open') && $slash !== null && $slash->kind === 'slash' && $word !== null && $word->is('name', 'on'))))
            {
            throw SheetError::at(
                $token->kind === 'text' ? $token->line + $this->leadingNewlines($token->value) : $token->line,
                '`' . $event . '` is an event, so {on ' . $event . '} is a reaction, written as one block with no markup'
                    . ' and no {/on}: {on ' . $event . ' run <action> with <column> = $event.<value>}.',
                $this->where
            );
            }

        if (!isset($attrs['run']))
            {
            throw SheetError::at(
                $line,
                $what . ' does not say which action it runs: {on ' . $event . ' run <action> with <column> = $event.<value>}.',
                $this->where
            );
            }

        $with = [];

        foreach ((array) ($attrs['with'] ?? []) as $column => $from)
            {
            $sub  = $from['sub'] ?? null;
            $path = '$' . $from['root'] . '.' . $from['field'] . ($sub === null ? '' : '.' . $sub);

            if ($from['root'] !== 'event')
                {
                throw SheetError::at(
                    (int) $from['line'],
                    $what . ' fills `' . $column . '` from `' . $path . '`, and a reaction has only the event:'
                        . ' with ' . $column . ' = $event.<value>. `' . $event . '` carries: $event.'
                        . implode(', $event.', $carries) . '.',
                    $this->where
                );
                }

            // `$event.row.<column>` (1.8.0): a column of the row the event is
            // about, so the event must carry the row. Which table that row is
            // in, and the column's type, SheetActions checks against the
            // actions that log the event.
            if ($sub !== null && !in_array('row', $carries, true))
                {
                throw SheetError::at(
                    (int) $from['line'],
                    '`' . $path . '` reads a column of the row `' . $event . '` is about, and `' . $event . '` carries no row.'
                        . ' It carries: $event.' . implode(', $event.', $carries) . '.',
                    $this->where
                );
                }

            if (!in_array($from['field'], $carries, true))
                {
                throw SheetError::at(
                    (int) $from['line'],
                    '`' . $path . '` is not something `' . $event . '` carries. It carries: $event.'
                        . implode(', $event.', $carries) . '.',
                    $this->where
                );
                }

            $with[(string) $column] = $sub === null ? (string) $from['field'] : 'row.' . $sub;
            }

        return [
            'kind'  => 'reaction',
            'event' => $event,
            'run'   => (string) $attrs['run'],
            'with'  => $with,
            'line'  => $line,
        ];
        }

    /**
     * `{cleanup <table> older N days [where …]}` — rows the site removes on
     * a timer (M1 Part 11, L830toCR2075.md 2026-11-02 ~09:00, point 2).
     *
     * Read here: the shape, one block per table, at most MAX_LIST blocks, and
     * no `$` path in the `where` (a timer has no reader, page or event, so a
     * variable there could only ever be empty). Whether the table and its
     * columns are declared, and whether the table's rows come from a shipped
     * file, is SheetActions'. Removing is the site's.
     *
     * @return array<string,mixed>
     */
    private function cleanup(int $line): array
        {
        $table = $this->peek();

        if ($table->kind !== 'name' || isset(self::CLEANUP_ATTRS[$table->value]))
            {
            throw SheetError::at(
                $line,
                'A {cleanup} block names the table it removes rows from — {cleanup attempt older 30 days} — straight'
                    . ' after `cleanup`.',
                $this->where
            );
            }

        if (isset($this->cleanupsSeen[$table->value]))
            {
            throw SheetError::at(
                $line,
                'The table `' . $table->value . '` already has a {cleanup}, on line ' . $this->cleanupsSeen[$table->value]
                    . '. A table has one, so which of its rows go is read in one place; join the two with `or`.',
                $this->where
            );
            }

        if (count($this->cleanupsSeen) >= SheetExpression::MAX_LIST)
            {
            throw SheetError::at(
                $line,
                'A sheet declares at most ' . SheetExpression::MAX_LIST . ' {cleanup} blocks, and this is one more.',
                $this->where
            );
            }

        $this->cleanupsSeen[$table->value] = $line;
        $this->at++;

        $attrs = $this->attributes(self::CLEANUP_ATTRS, [], 'cleanup', $line);

        if (!isset($attrs['older']))
            {
            throw SheetError::at(
                $line,
                'The {cleanup ' . $table->value . '} block does not say how old a row must be before it goes: older <N> days.',
                $this->where
            );
            }

        if (isset($attrs['where']))
            {
            $named = [];
            self::whereVariables($attrs['where'], $named);

            foreach ($named as $root => $at)
                {
                throw SheetError::at(
                    $at > 0 ? $at : $line,
                    'A {cleanup} runs on a timer, with no reader, page or event, so its `where` cannot name `$' . $root
                        . '`. Compare the table\'s columns with written values: where finished = 0.',
                    $this->where
                );
                }
            }

        return [
            'kind'  => 'cleanup',
            'table' => $table->value,
            'days'  => (int) $attrs['older'],
            'where' => $attrs['where'] ?? null,
            'line'  => $line,
        ];
        }

    /**
     * `{page <kind>} … {/page}` — the markup a page of that kind is drawn with.
     *
     * ---------------------------------------------------------------------------
     * G4 STEP 5, 2026-10-05. THE BLOCK IS THE ENGINE'S; THE KINDS ARE THE HOST'S
     * ---------------------------------------------------------------------------
     * Decided 2026-10-01: a host registers its kinds (SheetRegistry::page()),
     * each with the variables it is drawn with, the sets it supplies and a
     * markup category. A host that registers none has every {page} refused by
     * name. WHERE a {page} may live - a theme sheet, a plugin - is the host's
     * rule, enforced where the host loads sheets, as a misplaced {plugin} is.
     *
     * THE BODY IS CHECKED AS AN {on} BODY IS, in the same place and order:
     * markup against the kind's category, and every `$variable` against the
     * kind's list (V2). Two checks are new and belong to host sets alone:
     *
     *   A ROW OF A HOST SET IS READ ONLY BY ITS DECLARED COLUMNS. Inside
     *   `{each ch in chapters}`, `{ch.colour}` is refused at its line. The
     *   walker keeps only declared columns anyway (condition a), so this
     *   catches a mistake, not a leak (L830's condition c).
     *
     *   A HOST SET IS READ ONLY BY WALKING IT. `chapters[1]` is refused: a
     *   host set has no declared index, so its keys are whatever array the
     *   host built, and `chapters[$chapter]` would quietly give the next
     *   chapter's row (L830, 2026-10-05 13:54). An `index` key on a set's
     *   spec is the day this changes.
     *
     * PARTS ARE PLACED HERE AND NOWHERE ELSE (G4 step 7b): `{part <name>}`,
     * for a part the kind declares. See partTag().
     *
     * ONE {page} PER KIND PER SHEET. Two {on} for one slot concatenate,
     * because several things add to a slot; a page is drawn once, and two
     * blocks for it in one file is a paste mistake. Refusing now and relaxing
     * later breaks nothing; the other way round breaks sheets.
     */
    private function page(int $line): array
        {
        $token = $this->peek();

        if ($token->kind !== 'name')
            {
            throw SheetError::at(
                $line,
                'A {page} block names the page it draws — {page <kind>} — and the kind comes straight after `page`.',
                $this->where
            );
            }

        $kind = $token->value;
        $spec = SheetRegistry::pageSpec($kind);

        if ($spec === null)
            {
            $kinds = SheetRegistry::pageKinds();

            throw SheetError::at(
                $token->line,
                $kinds === []
                    ? '`' . $kind . '` is not a page this site draws: the host has registered no page kinds, so no {page} block can be read here.'
                    : '`' . $kind . '` is not a page kind. The page kinds are: ' . implode(', ', $kinds) . '.',
                $this->where
            );
            }

        if (isset($this->pagesSeen[$kind]))
            {
            throw SheetError::at(
                $line,
                'This sheet already draws {page ' . $kind . '}, on line ' . $this->pagesSeen[$kind]
                    . '. A page is drawn once, so a sheet has one {page ' . $kind . '} block.',
                $this->where
            );
            }

        $this->pagesSeen[$kind] = $line;
        $this->at++;

        $this->openingBrace('page', $line);

        // THE KIND'S PARTS ARE KNOWN WHILE ITS BODY IS READ, so partTag() can
        // refuse one it does not declare at the author's line. A {page}
        // cannot nest, so one value is enough.
        $this->hostKind  = $kind;
        $this->pageParts = $spec['parts'];
        $this->pageSlots = $spec['slots'] ?? [];

        try
            {
            $body = $this->body($line, 'page');
            }
        finally
            {
            $this->pageParts = null;
            $this->pageSlots = null;
            }

        $this->closer('page', $line);

        $addresses = SheetMarkup::checkPage($kind, $spec['markup'], $body, $line, $this->where);

        $this->context    = '{page ' . $kind . '}';
        $this->supplied   = $spec['variables'];
        $this->suppliedBy = 'That page is drawn';
        $this->hostSets   = $spec['sets'];
        $this->hostKind   = $kind;
        $this->loops      = [];
        $this->variables($body);
        $this->hostSets   = [];

        $node = ['kind' => 'page', 'page' => $kind, 'body' => $body, 'line' => $line];

        if ($addresses !== [])
            {
            $node['addresses'] = $addresses;
            }

        return $node;
        }

    /**
     * Every `$variable` an {on} body names, checked against the host's lists.
     *
     * ---------------------------------------------------------------------------
     * TWO RULES, BOTH 2026-10-05 (change 4b.1, L830's V1 and V2)
     * ---------------------------------------------------------------------------
     * V1, THE FIELD LIST IS AN ALLOWLIST. A variable must be registered, and
     * only its registered fields may be read: SheetQuery::variable(), the same
     * check a `where` gets. Before this, `{$book.anything}` printed any key of
     * whatever the host passed. For phpBible that was Bible data; for a host
     * whose variables are rows of shared tables it would hand account and user
     * ids to any sheet. The walker enforces the same list at render, for any
     * path this misses.
     *
     * V2, A SLOT SUPPLIES ONLY ITS OWN VARIABLES. The host registers a slot's
     * variables with it (SheetRegistry::slot(), slotVariables() until M1
     * Part 2), and naming any other in that slot is refused at the author's
     * line: `$verse` in {on chapter.summary} is never supplied, and used to
     * parse cleanly and print nothing. Since Part 2 every slot a sheet binds
     * is registered, so every slot has a list.
     *
     * {data} blocks sit outside any {on} and are fetched for every slot, so
     * their `where` gets V1 only, from the binder.
     *
     * A NEW REFUSAL, SO SheetRegistry::RULES WAS BUMPED WITH IT, and every
     * saved tree is read again (M4).
     *
     * SINCE G4 STEP 5 IT CHECKS A {page} BODY TOO, against the kind's
     * variables, and there it also holds host sets to their columns: see
     * page(). on() and page() set where the body sits before calling this.
     *
     * @param array<int,array<string,mixed>> $nodes
     */
    private function variables(array $nodes): void
        {
        foreach ($nodes as $node)
            {
            $this->nodeLine = (int) ($node['line'] ?? $this->nodeLine);

            switch ($node['kind'] ?? '')
                {
                case 'print':
                    $this->variablePath($node['path']);

                    // A NUMBER FILTER'S PATH ARGUMENT (M1 Part 7) is held to
                    // every rule a printed path is.
                    foreach ($node['filters'] ?? [] as $filter)
                        {
                        if (is_array($filter['arg'] ?? null))
                            {
                            $this->variablePath($filter['arg'], 'argument');
                            }
                        }
                    break;

                case 'if':
                    $this->variableTest($node['test']);
                    $this->variables($node['then'] ?? []);
                    $this->variables($node['else'] ?? []);
                    break;

                case 'unless':
                    $this->variableTest($node['test']);
                    $this->variables($node['body'] ?? []);
                    break;

                case 'part':
                    $this->partPlace($node);
                    break;

                case 'slot':
                    $this->slotPlace($node);
                    break;

                case 'each':
                    $this->variablePath($node['in'], 'each');

                    // THE LOOP NAME IS BOUND TO A HOST SET'S COLUMNS when it
                    // walks one, and to nothing otherwise - which still
                    // shadows a host set of the same name, as the walker's
                    // scopes do.
                    $this->loops[] = [(string) $node['as'] => $this->walksHostSet($node['in'])];
                    $this->variables($node['body'] ?? []);
                    array_pop($this->loops);
                    break;
                }
            }
        }

    /**
     * The host set an {each} walks, with its columns, or null when it walks
     * anything else.
     *
     * @param  array<string,mixed> $in
     * @return array{set:string,columns:array<int,string>}|null
     */
    private function walksHostSet(array $in): ?array
        {
        if (($in['kind'] ?? '') !== 'name' || ($in['steps'] ?? []) !== [])
            {
            return null;
            }

        $name = (string) $in['name'];

        if ($this->loopBinding($name) !== false || !isset($this->hostSets[$name]))
            {
            return null;
            }

        return ['set' => $name, 'columns' => $this->hostSets[$name]];
        }

    /**
     * A row part is placed inside a walk over its set, or it has no row.
     *
     * `{part verse}` for `row verses` is drawn with the row being walked, so
     * outside `{each v in verses}` there is none to draw it with. Refused at
     * the author's line rather than printing nothing on every page (L830's
     * point 5). Any enclosing walk over the set will do; the walker hands the
     * part the innermost one's row.
     *
     * @param array<string,mixed> $node
     */
    private function partPlace(array $node): void
        {
        $set = $node['row'] ?? null;

        if (!is_string($set))
            {
            return;
            }

        foreach ($this->loops as $level)
            {
            foreach ($level as $binding)
                {
                if (is_array($binding) && $binding['set'] === $set)
                    {
                    return;
                    }
                }
            }

        throw SheetError::at(
            (int) $node['line'],
            '{part ' . $node['name'] . '} is drawn for one row of `' . $set . '`, so it is placed inside a walk over'
                . ' it: {each row in ' . $set . '}{part ' . $node['name'] . '}{/each}.',
            $this->where
        );
        }

    /**
     * A `row <set>` slot outside a walk over its set: refused, as a part is
     * (partPlace()). verse.before fires for one verse; outside the walk over
     * the verses there is no verse to fire it for.
     *
     * @param array<string,mixed> $node
     */
    private function slotPlace(array $node): void
        {
        $set = $node['row'] ?? null;

        if (!is_string($set))
            {
            return;
            }

        foreach ($this->loops as $level)
            {
            foreach ($level as $binding)
                {
                if (is_array($binding) && $binding['set'] === $set)
                    {
                    return;
                    }
                }
            }

        throw SheetError::at(
            (int) $node['line'],
            '{slot ' . $node['slot'] . '} is fired for one row of `' . $set . '`, so it is placed inside a walk over'
                . ' it: {each row in ' . $set . '}{slot ' . $node['slot'] . '}{/each}.',
            $this->where
        );
        }

    /**
     * What an enclosing {each} binds a name to: a host set's columns, null for
     * a loop over anything else, or false when no loop binds the name.
     *
     * @return array{set:string,columns:array<int,string>}|null|false
     */
    private function loopBinding(string $name)
        {
        for ($at = count($this->loops) - 1; $at >= 0; --$at)
            {
            if (array_key_exists($name, $this->loops[$at]))
                {
                return $this->loops[$at][$name];
                }
            }

        return false;
        }

    /**
     * A bare-name path inside a {page}: a host set, or a row of one.
     *
     * See page() for the two rules. A path rooted anywhere else - a {data}
     * set, a loop over one - is left to the walker, as it always was.
     *
     * @param array<string,mixed> $path
     */
    private function hostSetPath(array $path): void
        {
        $root  = (string) ($path['name'] ?? '');
        $steps = $path['steps'] ?? [];
        $line  = (int) ($path['line'] ?? $this->nodeLine);

        if ($steps === [])
            {
            return;
            }

        $bound = $this->loopBinding($root);

        if (is_array($bound))
            {
            $first = $steps[0];

            if (($first['step'] ?? '') !== 'field')
                {
                throw SheetError::at(
                    $line,
                    '`' . $root . '` is one row of `' . $bound['set'] . '`, read by its columns: `'
                        . $root . '.' . $bound['columns'][0] . '`. Its columns are: ' . implode(', ', $bound['columns']) . '.',
                    $this->where
                );
                }

            if (!in_array($first['name'], $bound['columns'], true))
                {
                throw SheetError::at(
                    $line,
                    '`' . $first['name'] . '` is not a column of `' . $bound['set'] . '`. Its columns are: '
                        . implode(', ', $bound['columns']) . '.',
                    $this->where
                );
                }

            return;
            }

        if ($bound === false && isset($this->hostSets[$root]))
            {
            throw SheetError::at(
                $line,
                '`' . $root . '` is a set the page kind `' . $this->hostKind . '` supplies, and it is read only by'
                    . ' walking it: {each row in ' . $root . '}…{/each}. Its rows come in the host\'s order, so a'
                    . ' position or a field on the set itself would mean nothing.',
                $this->where
            );
            }
        }

    /**
     * Every operand of a condition, at any depth.
     *
     * @param array<string,mixed> $test
     */
    private function variableTest(array $test): void
        {
        foreach (['left', 'right', 'operand', 'set', 'low', 'high'] as $part)
            {
            if (isset($test[$part]) && is_array($test[$part]))
                {
                // THE READ ALONE (1.13.0): `{if x}` and `{if not x}` test x
                // itself; x as one side of a comparison, or the set after
                // `in`, is a value. A list of rows may be tested, never
                // compared (walkedOrTested()).
                in_array($test[$part]['kind'] ?? '', ['var', 'name', 'literal'], true)
                    ? $this->variablePath($test[$part], 'test', ($test['kind'] ?? '') === 'truthy')
                    : $this->variableTest($test[$part]);
                }
            }

        foreach ($test['items'] ?? [] as $item)
            {
            $this->variablePath($item, 'test');
            }
        }

    /**
     * One path: the variable at its root, and any inside its `[ ]` keys.
     *
     * `notes[$verse]` is a dataset with a variable for a key, so the key is
     * checked even though the root is not a variable.
     *
     * @param array<string,mixed> $path
     */
    private function variablePath(array $path, string $use = 'print', bool $alone = false): void
        {
        // A PATH ROOTED AT A BARE NAME no loop binds and no host supplies is a
        // {data} set's, or nothing's. Which sets the sheet has is known only
        // once all of it is read (a {data} may follow the {on} that reads
        // it), so the read is kept for setReads() (M1 Part 7, R6 and R7).
        if (($path['kind'] ?? '') === 'name' && $this->loopBinding((string) $path['name']) === false
            && !isset($this->hostSets[(string) $path['name']]))
            {
            $this->setReads[] = ['path' => $path, 'use' => $use, 'alone' => $alone,
                'line' => (int) ($path['line'] ?? $this->nodeLine)];
            }

        if (($path['kind'] ?? '') === 'var')
            {
            SheetQuery::variable($path, $this->where);

            $supplied = $this->supplied;
            $root     = (string) $path['name'];

            if ($supplied !== null && !in_array($root, $supplied, true))
                {
                throw SheetError::at(
                    (int) ($path['line'] ?? 0),
                    '`$' . $root . '` is not supplied in ' . $this->context . '. '
                        . ($supplied === []
                            ? $this->suppliedBy . ' with no variables.'
                            : $this->suppliedBy . ' with: $' . implode(', $', $supplied) . '.'),
                    $this->where
                );
                }
            }

        $this->twoKeyPlace($path);

        if (($path['kind'] ?? '') === 'name' && $this->hostSets !== [])
            {
            $this->hostSetPath($path);
            }

        foreach ($path['steps'] ?? [] as $step)
            {
            if (($step['step'] ?? '') === 'index' && is_array($step['key'] ?? null))
                {
                $this->variablePath($step['key'], 'key');
                }

            // TWO KEYS (1.9.0): each is a path of its own.
            foreach ((array) ($step['keys'] ?? []) as $key)
                {
                if (is_array($key))
                    {
                    $this->variablePath($key, 'key');
                    }
                }
            }
        }

    /**
     * A two-key step stands straight after the name of a {data} set (1.9.0):
     * not after another step, and not on a loop's name or a set the host
     * supplies. Whether the name is a {data} set with a two-column `index` is
     * twoKeyReads()', once the whole sheet is read. A `$variable` takes no
     * `[ ]` at all (SheetQuery::variable(), above). RULES 18.
     *
     * @param array<string,mixed> $path
     */
    private function twoKeyPlace(array $path): void
        {
        $root = (string) ($path['name'] ?? '');
        $line = (int) ($path['line'] ?? $this->nodeLine);

        foreach (array_values((array) ($path['steps'] ?? [])) as $at => $step)
            {
            if (!isset($step['keys']))
                {
                continue;
                }

            if ($at > 0)
                {
                throw SheetError::at(
                    $line,
                    'Two keys read one row of a {data} set indexed by two columns, straight after its name: '
                        . 'set[<a>, <b>]. Here they follow another step of `' . $root . '`.',
                    $this->where
                );
                }

            if (($path['kind'] ?? '') !== 'name')
                {
                continue;
                }

            if ($this->loopBinding($root) !== false)
                {
                throw SheetError::at(
                    $line,
                    '`' . $root . '` is the name of an {each} loop, not a {data} set, so it takes no two keys.'
                        . ' Two keys read one row of a {data} set indexed by two columns.',
                    $this->where
                );
                }

            if (isset($this->hostSets[$root]))
                {
                throw SheetError::at(
                    $line,
                    '`' . $root . '` is a set the page kind `' . $this->hostKind . '` supplies, so it takes no two keys.'
                        . ' Two keys read one row of a {data} set indexed by two columns.',
                    $this->where
                );
                }
            }
        }

    /** `verse.before`, `chapter.summary`, `head` — name, then any number of .name */
    private function slotName(int $line): string
        {
        $token = $this->peek();

        if ($token->kind !== 'name')
            {
            throw SheetError::at(
                $line,
                'An {on} block names the slot it binds to — {on <slot>} — and the name comes straight after `on`.',
                $this->where
            );
            }

        $this->at++;
        $slot = $token->value;

        while ($this->peek()->is('dot'))
            {
            $this->at++;
            $part = $this->peek();

            if ($part->kind !== 'name')
                {
                throw SheetError::at(
                    $part->line,
                    'A slot name is words joined by dots, with a word on each side of every dot, so a name belongs after the dot.',
                    $this->where
                );
                }

            $this->at++;
            $slot .= '.' . $part->value;
            }

        return $slot;
        }

    /**
     * Everything between an opening tag and its closer.
     *
     * IT DOES NOT CONSUME WHAT STOPS IT. A body ends at `{/something}` or at
     * `{else}`, and which of those is legal depends entirely on who asked —
     * `{else}` closes an `{if}`'s first arm and is refused outright inside an
     * `{unless}`. Consuming the terminator here would put that decision in the
     * one place that cannot make it.
     *
     * NOTHING TRAVELS DOWN ANY MORE. An $inEach flag was carried through every
     * nested body so that `{first}` could be refused outside an `{each}`. The
     * markers went on 2026-09-02 and the flag went with them.
     *
     * @return array<int,array<string,mixed>>
     */
    private function body(int $line, string $block): array
        {
        if ($this->nesting >= self::MAX_NESTING)
            {
            throw SheetError::at(
                $line,
                'Blocks here are nested more than ' . self::MAX_NESTING . ' deep ({on} or {page}, then {if},'
                    . ' {unless} and {each} inside one another). Write it flatter: a nest that deep usually'
                    . ' wants a {data} set with a better `where`.',
                $this->where
            );
            }

        $this->nesting++;

        try
            {
            return $this->bodyNodes($line, $block);
            }
        finally
            {
            $this->nesting--;
            }
        }

    /**
     * body()'s loop, inside the nesting count.
     *
     * @return array<int,array<string,mixed>>
     */
    private function bodyNodes(int $line, string $block): array
        {
        $nodes = [];

        while (true)
            {
            $token = $this->peek();

            if ($token->is('eof'))
                {
                throw SheetError::at(
                    $line,
                    'A {' . $block . '} block was opened here and never closed. It ends with {/' . $block . '}.',
                    $this->where
                );
                }

            if ($token->kind === 'text')
                {
                $this->at++;
                $nodes[] = ['kind' => 'text', 'value' => $token->value, 'line' => $token->line];
                continue;
                }

            $next = $this->tokens[$this->at + 1] ?? null;

            if ($next !== null && $next->kind === 'slash')
                {
                return $nodes;
                }

            if ($next !== null && $next->kind === 'name' && $next->value === 'else')
                {
                return $nodes;
                }

            $nodes[] = $this->bodyTag();
            }
        }

    /**
     * One `{…}` inside a body, dispatched through BODY_BLOCKS.
     *
     * THE MARKERS ARE GONE, 2026-09-02. `{first}` and `{last}` were standalone
     * tags with a node of their own, and nothing anywhere ever said what a
     * standalone `{first}` PRINTS — the only construct in the format whose
     * output was unstated. `{unless last}` is the one spelling now, it is the
     * one cbs-sheets.md §5 already teaches, and it needs no production of its
     * own: `last` is a bare operand in a condition.
     *
     * So a `{first}` written today falls through to interpolation and is a name
     * being printed. That is the same standing `{if last}` outside an `{each}`
     * has always had — it parses, because a name is a name and resolution
     * belongs to the walker.
     */
    private function bodyTag(): array
        {
        $open = $this->take();
        $name = $this->peek();

        if ($name->kind === 'name' && isset(self::BODY_BLOCKS[$name->value]))
            {
            $method = self::BODY_BLOCKS[$name->value];
            $this->at++;

            return $this->$method($open->line);
            }

        // `{part <name>}` - A NAME AFTER `part`, which no interpolation can
        // have: a printed path ends at a `|` or the `}`. So `{part}` and
        // `{part.title}` still print a set or a loop name called `part`.
        $after = $this->tokens[$this->at + 1] ?? null;

        if ($name->kind === 'name' && $name->value === 'part' && $after !== null && $after->kind === 'name')
            {
            $this->at++;

            return $this->partTag($open->line);
            }

        // `{slot <name>}` (1.11.0), read the same way: a name after `slot`.
        if ($name->kind === 'name' && $name->value === 'slot' && $after !== null && $after->kind === 'name')
            {
            $this->at++;

            return $this->slotTag($open->line);
            }

        if ($name->kind === 'name' && array_key_exists($name->value, self::BLOCKS))
            {
            throw SheetError::at(
                $open->line,
                '`{' . $name->value . '}` is a top-level block and cannot be written inside another block'
                    . (isset(self::BODY_REFUSED[$name->value]) ? ': ' . self::BODY_REFUSED[$name->value] : '.'),
                $this->where
            );
            }

        return $this->interpolation($open->line);
        }

    /**
     * `{slot <name>}` — where a page fires a slot. 1.11.0, G4 7c (agreed with
     * L830 2026-10-05 15:06 and 2026-12-07 ~12:10).
     *
     * A PAGE SAYS WHERE PLUGINS ADD; THE HOST FIRES THEM. Until 1.11.0 only a
     * host's PHP view could fire a slot, so a page with any plugin content
     * could not be a sheet. The node holds the slot's name and, for a slot
     * fired per row, the set; the host's fireSlots() callable runs at every
     * draw and nothing it returns is saved.
     *
     * THE SLOT'S RULES WIN, NOT THE PAGE'S (L830, 10-05): what is added there
     * was checked against the slot's own category when its sheet was read,
     * and the host hands each plugin the slot's variables only.
     *
     * REFUSED AT PARSE: outside a {page}; a slot the kind does not list in its
     * `slots`, naming the ones it does; anything after the name (no filter,
     * no argument). A `row <set>` slot outside a walk over its set is refused
     * by slotPlace(), inside a tag by SheetMarkup. A slot fired twice is
     * allowed, and the host is told which placement it is.
     *
     * @return array<string,mixed>
     */
    private function slotTag(int $line): array
        {
        $first = $this->peek();
        $name  = $this->slotName($line);

        if ($this->pageSlots === null)
            {
            throw SheetError::at(
                $line,
                '{slot ' . $name . '} is placed only inside a {page} block: a page says where the slots it fires go.'
                    . ' To add to a slot, write {on ' . $name . '} at the top level.',
                $this->where
            );
            }

        if (!isset($this->pageSlots[$name]))
            {
            $slots = array_keys($this->pageSlots);

            throw SheetError::at(
                $first->line,
                '`' . $name . '` is not a slot {page ' . $this->hostKind . '} fires. '
                    . ($slots === []
                        ? 'That page kind fires no slots.'
                        : 'The slots it fires are: ' . implode(', ', $slots) . '.'),
                $this->where
            );
            }

        $close = $this->peek();

        if (!$close->is('close'))
            {
            throw SheetError::at(
                $close->line,
                $close->is('pipe')
                    ? '{slot ' . $name . '} takes no filter: what plugins add is placed as they added it.'
                    : '{slot ' . $name . '} ends at its }, so ' . $close->describe() . ' cannot follow it. A slot takes nothing but its name.',
                $this->where
            );
            }

        $this->at++;

        $shape = $this->pageSlots[$name];

        return [
            'kind' => 'slot',
            'slot' => $name,
            'row'  => $shape === 'page' ? null : substr($shape, 4),
            'line' => $line,
        ];
        }

    /**
     * `{part <name>}` — host markup, placed. G4 step 7b, 2026-10-05.
     *
     * ---------------------------------------------------------------------------
     * THE SHEET SAYS WHERE; THE HOST DRAWS WHAT
     * ---------------------------------------------------------------------------
     * A part is markup the host's own code draws - a form, a script, a verse -
     * that a sheet may not write. The tree holds this node and nothing else:
     * the host's callable runs at every draw and its output is never saved
     * (L830's point 3, which matters for a form's per-request secret).
     *
     * A PLACEMENT, NOT A VALUE (point 2). It takes no filter and no argument,
     * and it is not a path, so it cannot be tested, compared or read back;
     * `{if part x}` is not a part at all. Nothing the sheet writes reaches the
     * callable (point 1).
     *
     * REFUSED AT PARSE (point 5): outside a {page}; a part the kind does not
     * declare, naming the ones it does; anything after the name. A row part
     * outside a walk over its set is refused by partPlace(), which runs with
     * the loops in view. Placing one part twice is allowed - a pager above
     * and below a list - and the callable is told which placement it is.
     *
     * @return array<string,mixed>
     */
    private function partTag(int $line): array
        {
        $token = $this->take();
        $name  = $token->value;

        if ($this->pageParts === null)
            {
            throw SheetError::at(
                $line,
                '{part ' . $name . '} is placed only inside a {page} block: a part is markup the host draws for a page.',
                $this->where
            );
            }

        if (!isset($this->pageParts[$name]))
            {
            $parts = array_keys($this->pageParts);

            throw SheetError::at(
                $token->line,
                '`' . $name . '` is not a part of {page ' . $this->hostKind . '}. '
                    . ($parts === []
                        ? 'That page kind has no parts.'
                        : 'Its parts are: ' . implode(', ', $parts) . '.'),
                $this->where
            );
            }

        // A PART THAT TAKES AN ACTION (M1 Part 8) is followed by exactly one
        // name: `{part form add_note}`. At parse only the shape is checked;
        // the name is checked against actions.cbs by SheetActions::forms().
        $action = null;

        if (SheetRegistry::partTakes($name) === 'action')
            {
            $named = $this->peek();

            if ($named->kind !== 'name')
                {
                throw SheetError::at(
                    $named->line,
                    '{part ' . $name . '} takes the name of one action after it: {part ' . $name . ' <action>}.',
                    $this->where
                );
                }

            $this->at++;
            $action = $named->value;

            if (!$this->peek()->is('close'))
                {
                throw SheetError::at(
                    $this->peek()->line,
                    '{part ' . $name . ' ' . $action . '} ends at its }: a part that takes an action takes exactly one.',
                    $this->where
                );
                }
            }

        $close = $this->peek();

        if (!$close->is('close'))
            {
            throw SheetError::at(
                $close->line,
                $close->is('pipe')
                    ? '{part ' . $name . '} takes no filter: a part is placed as the host draws it, and the sheet cannot change what it holds.'
                    : '{part ' . $name . '} ends at its }, so ' . $close->describe() . ' cannot follow it. A part takes nothing but its name.',
                $this->where
            );
            }

        $this->at++;

        $shape = $this->pageParts[$name];
        $node  = [
            'kind' => 'part',
            'name' => $name,
            'row'  => $shape === 'page' ? null : substr($shape, 4),
            'line' => $line,
        ];

        if ($action !== null)
            {
            $node['action'] = $action;
            }

        return $node;
        }

    /**
     * `{if <condition>} … [{else} …] {/if}`.
     *
     * The test takes the CONDITION permission set, so a bare operand is a
     * truthiness test and `between` is refused by name. That is the two-key
     * table on SheetExpression doing its whole job.
     */
    private function ifBlock(int $line): array
        {
        $test = SheetExpression::parse($this->tokens, $this->at, SheetExpression::CONDITION, $this->where);

        $this->openingBrace('if', $line);

        $then = $this->body($line, 'if');
        $else = null;

        if ($this->atElse())
            {
            $this->at += 2;

            $token = $this->peek();

            if (!$token->is('close'))
                {
                throw SheetError::at(
                    $token->line,
                    '{else} takes no test of its own. Nest a second {if} inside it, or reverse the first one.',
                    $this->where
                );
                }

            $this->at++;
            $else = $this->body($line, 'if');
            }

        $this->closer('if', $line);

        return ['kind' => 'if', 'test' => $test, 'then' => $then, 'else' => $else, 'line' => $line];
        }

    /**
     * `{unless <condition>} … {/unless}`. ONE ARM.
     *
     * Decided 2026-08-29, and this method is the only thing anywhere that
     * enforces it — job 1110 H recorded that the lexer cannot, and must not,
     * since it knows nothing about blocks.
     *
     * The reason is that the two-armed form is the same statement written
     * twice: `{unless a = 1}A{else}B{/unless}` and `{if a != 1}A{else}B{/if}`
     * have the same test, the same arms and the same output, with only the
     * negation moved. {unless} earns its keep on a single arm, where the
     * negative reads the way a person speaks — "{unless last}, print a comma".
     * Add a second arm and that advantage inverts.
     *
     * THE REPAIR IS IN THE MESSAGE, because an author who wrote it has a
     * working mental model and one wrong keyword, and being told only that it
     * is refused leaves them guessing which half was wrong.
     */
    private function unlessBlock(int $line): array
        {
        $test = SheetExpression::parse($this->tokens, $this->at, SheetExpression::CONDITION, $this->where);

        $this->openingBrace('unless', $line);

        $body = $this->body($line, 'unless');

        if ($this->atElse())
            {
            throw SheetError::at(
                $this->peek()->line,
                '`{unless}` has no `{else}`. Write this as an `{if}` with the test reversed.',
                $this->where
            );
            }

        $this->closer('unless', $line);

        return ['kind' => 'unless', 'test' => $test, 'body' => $body, 'line' => $line];
        }

    /**
     * `{each <name> in <path>} … {/each}`.
     *
     * The set is a PATH and not a condition, and there is no way to construct
     * one: a sheet iterates what core handed it. That is what bounds every loop
     * in the format and makes termination provable rather than guarded — no
     * step counter, no timeout, because a sheet cannot hang the site.
     */
    private function eachBlock(int $line): array
        {
        $as = $this->peek();

        if ($as->kind !== 'name')
            {
            throw SheetError::at(
                $line,
                'An {each} names each item as it goes: {each ref in refs}.',
                $this->where
            );
            }

        $this->at++;
        $in = $this->peek();

        if (!($in->kind === 'name' && $in->value === 'in'))
            {
            throw SheetError::at(
                $in->line,
                'An {each} reads {each ref in refs} — `in` belongs between the name and the set, not ' . $in->describe() . '.',
                $this->where
            );
            }

        $this->at++;
        $set = SheetExpression::path($this->tokens, $this->at, $this->where);

        $this->openingBrace('each', $line);

        $body = $this->body($line, 'each');

        $this->closer('each', $line);

        return ['kind' => 'each', 'as' => $as->value, 'in' => $set, 'body' => $body, 'line' => $line];
        }

    /**
     * `{<path>}` and `{<path>|filter|filter arg}`.
     *
     * Escaping is not decided here and is not optional — it happens on the way
     * out, always, which is why `escape` is not a filter and there is no
     * `|raw`. Nothing in this node says whether to escape, because nothing gets
     * to choose.
     */
    private function interpolation(int $line): array
        {
        $path    = SheetExpression::path($this->tokens, $this->at, $this->where);
        $filters = [];
        $markup  = null;

        while ($this->peek()->is('pipe'))
            {
            $this->at++;
            $at     = $this->peek()->line;
            $filter = $this->filter();

            // AFTER A MARKUP FILTER, ONLY MARKUP FILTERS - 2026-10-02 (L830's
            // F2; Danny's choice). Once a value is markup it is printed as it
            // stands, so a text filter after it would print whatever it made:
            // |pad's `with`, |number's `group` and |day's format all take text
            // the SHEET writes, and none of it is checked against the slot.
            // Refused here, at the author's line, rather than discovered on a
            // page. The walker also re-cleans every markup value at print.
            if ($markup !== null && SheetRegistry::returns($filter['name']) !== 'markup')
                {
                throw SheetError::at(
                    $at,
                    '`' . $filter['name'] . '` cannot follow `' . $markup . '`: after a filter that makes markup,'
                        . ' only another one that makes markup may follow. Put `' . $filter['name']
                        . '` before `' . $markup . '`.',
                    $this->where
                );
                }

            if (SheetRegistry::returns($filter['name']) === 'markup')
                {
                $markup = $filter['name'];
                }

            $filters[] = $filter;
            }

        $close = $this->peek();

        if (!$close->is('close'))
            {
            throw SheetError::at(
                $close->line,
                'A value being printed ends at its }, so ' . $close->describe()
                    . ' cannot follow it. A filter is added with a | .',
                $this->where
            );
            }

        $this->at++;

        return ['kind' => 'print', 'path' => $path, 'filters' => $filters, 'line' => $line];
        }

    /**
     * One filter, its positional argument, and its keyword-led options.
     *
     * AN ARGUMENT FOLLOWS A SPACE, NOT A COLON. Decided 2026-08-29, and the
     * colon is refused with the repair rather than ignored — the colon form
     * LEXES, job 1030 E asserts that it does, and it was left unchosen long
     * enough that the first filter to take an argument would have settled it by
     * accident. Everywhere else in the format a value simply follows its
     * keyword: `skip 1`, `text 500`, `version 2`, `load chapter`.
     *
     * EXTENDED 2026-09-02: THE FIRST ARGUMENT STAYS POSITIONAL AND ANY EXTRAS
     * ARE KEYWORD-LED — `{$s|pad 4 with " " side right}`. Written before the
     * walker rather than when something needed it, and for the same asymmetry
     * that made `columns` required on {load}: requiring the machinery now and
     * not using it breaks nothing, while allowing one argument now and needing
     * a list later breaks every sheet written in between.
     *
     * `arg` IS ALWAYS PRESENT AND IS null WHEN ABSENT, and `options` is always
     * an array. A consumer testing with `?? ` cannot tell a missing key from a
     * null one — job 1150 fell into exactly that once — so neither key is ever
     * left out.
     *
     * @return array<string,mixed>
     */
    private function filter(): array
        {
        $name = $this->peek();

        if ($name->kind !== 'name')
            {
            throw SheetError::at(
                $name->line,
                'A | is followed by the name of a filter.',
                $this->where
            );
            }

        $spec = SheetRegistry::spec($name->value);

        if ($spec === null)
            {
            throw SheetError::at(
                $name->line,
                '`' . $name->value . '` is not a filter. The filters are: '
                    . implode(', ', SheetRegistry::names()) . '.',
                $this->where
            );
            }

        $this->at++;
        $next = $this->peek();

        if ($next->is('colon'))
            {
            throw SheetError::at(
                $next->line,
                'A filter\'s argument follows a space, not a colon: {$s|pad 4}.',
                $this->where
            );
            }

        $arg = null;

        // A PATH ARGUMENT (M1 Part 7, P-5 A): `value` is the engine's own
        // argument kind, a number literal or a path to one single value. A
        // filter with it takes no option, so a name here can only be the
        // argument. The path is checked as a printed path is (variables()).
        if ($spec['arg'] === 'value' && ($next->kind === 'var' || $next->kind === 'name'))
            {
            $arg = SheetExpression::path($this->tokens, $this->at, $this->where);
            }
        elseif ($next->kind === 'string' || $next->kind === 'number')
            {
            if ($spec['arg'] === null)
                {
                throw SheetError::at(
                    $next->line,
                    '`' . $name->value . '` takes no argument.',
                    $this->where
                );
                }

            $wanted = $spec['arg'] === 'value' ? 'number' : $spec['arg'];

            if ($next->kind !== $wanted)
                {
                throw SheetError::at(
                    $next->line,
                    '`' . $name->value . '` takes ' . $spec['wants'] . ': ' . $spec['example'] . '.',
                    $this->where
                );
                }

            $arg = $wanted === 'number' ? (int) $next->value : $next->value;
            $this->at++;

            if ($name->value === 'rounded' && $arg > SheetRegistry::MAX_ROUNDED)
                {
                throw SheetError::at(
                    $next->line,
                    '`rounded` takes at most ' . SheetRegistry::MAX_ROUNDED . ' decimal places, and this asks for '
                        . $next->value . '.',
                    $this->where
                );
                }
            }
        elseif ($spec['required'])
            {
            throw SheetError::at(
                $name->line,
                '`' . $name->value . '` takes ' . $spec['wants']
                    . ', straight after it: ' . $spec['example'] . '.',
                $this->where
            );
            }

        return [
            'name'    => $name->value,
            'arg'     => $arg,
            'options' => $this->filterOptions($spec['options'], $name->value),
        ];
        }

    /**
     * `with " " side right` — keyword-led, free order, closed per filter.
     *
     * IT ENDS AT THE FIRST TOKEN THAT IS NOT A NAME, which is the same rule
     * SheetExpression already uses to let a `where` stop without punctuation.
     * Nothing else can appear here: a filter is followed by another `|` or by
     * the closing brace, so a name in this position is an option keyword and
     * can be nothing else.
     *
     * THE RESULT IS PUT IN THE SPEC'S ORDER, not the written order, for the
     * reason canonical() exists: free ordering is only half true while the tree
     * remembers which order it was given, and two sheets saying the same thing
     * would cache as different trees.
     *
     * @param  array<string,mixed> $spec keyword => value shape
     * @return array<string,mixed>
     */
    private function filterOptions(array $spec, string $filter): array
        {
        $values = [];
        $seen   = [];

        while (true)
            {
            $token = $this->peek();

            if ($token->kind !== 'name')
                {
                return $this->canonical($spec, $values);
                }

            $key = $token->value;

            if (!isset($spec[$key]))
                {
                throw SheetError::at(
                    $token->line,
                    $spec === []
                        ? '`' . $filter . '` takes no options, so `' . $key . '` cannot follow it.'
                        : '`' . $key . '` is not something `' . $filter . '` can take. It takes: '
                            . implode(', ', array_keys($spec)) . '.',
                    $this->where
                );
                }

            if (isset($seen[$key]))
                {
                throw SheetError::at(
                    $token->line,
                    '`' . $key . '` is given twice on `' . $filter . '`; it was already set on line '
                        . $seen[$key] . '.',
                    $this->where
                );
                }

            $seen[$key] = $token->line;
            $this->at++;

            $values[$key] = $this->value($spec[$key], $key, 'filter ' . $filter, $token->line);

            // |pad WITH NOTHING TO PAD WITH (CBE1 Part 2, 2026-10-26). str_pad()
            // refuses an empty fill: PHP 8 throws a ValueError the walker does
            // not expect, PHP 7.4 warns and returns null. Refused here, at the
            // author's line, instead. A new refusal, so it rides RULES 7.
            if ($filter === 'pad' && $key === 'with' && $values[$key] === '')
                {
                throw SheetError::at(
                    $token->line,
                    '`with ""` gives |pad nothing to fill with. Give it at least one character, as in'
                        . ' {$s|pad 4 with " "}, or leave `with` out to pad with zeros.',
                    $this->where
                );
                }
            }
        }

    /** The `}` that ends an opening tag, as opposed to the one that ends a block. */
    private function openingBrace(string $block, int $line): void
        {
        $token = $this->peek();

        if (!$token->is('close'))
            {
            throw SheetError::at(
                $token->line,
                'The {' . $block . '} tag opened on line ' . $line . ' has ' . $token->describe()
                    . ' where its } belongs.',
                $this->where
            );
            }

        $this->at++;
        }

    /** `{/name}`, and the fault names the block that is actually open. */
    private function closer(string $name, int $line): void
        {
        $open = $this->peek();

        if (!$open->is('open'))
            {
            throw SheetError::at(
                $line,
                'A {' . $name . '} block was opened here and never closed. It ends with {/' . $name . '}.',
                $this->where
            );
            }

        $slash = $this->tokens[$this->at + 1] ?? null;

        if ($slash !== null && $slash->kind === 'name' && $slash->value === 'else')
            {
            throw SheetError::at(
                $open->line,
                '`{else}` belongs to an `{if}`, and none is open here.',
                $this->where
            );
            }

        $word  = $this->tokens[$this->at + 2] ?? null;
        $shut  = $this->tokens[$this->at + 3] ?? null;

        if ($slash === null || $slash->kind !== 'slash' || $word === null || $word->kind !== 'name'
            || $word->value !== $name)
            {
            $wrote = $word !== null && $word->kind === 'name' ? '{/' . $word->value . '}' : 'that';

            throw SheetError::at(
                $open->line,
                'The {' . $name . '} block opened on line ' . $line . ' is closed with {/' . $name
                    . '}, not ' . $wrote . '.',
                $this->where
            );
            }

        if ($shut === null || $shut->kind !== 'close')
            {
            throw SheetError::at(
                $open->line,
                'A closing tag holds only its name: {/' . $name . '}.',
                $this->where
            );
            }

        $this->at += 4;
        }

    /** Is the parser sitting on `{else`? */
    private function atElse(): bool
        {
        $open = $this->peek();
        $next = $this->tokens[$this->at + 1] ?? null;

        return $open->is('open') && $next !== null && $next->kind === 'name' && $next->value === 'else';
        }

    /**
     * Keyword-led attributes in any order, to the closing brace.
     *
     * The three rules of cbs-grammar.ebnf §9 live here and nowhere else.
     *
     * @param  array<string,mixed>  $spec    keyword => value shape
     * @param  array<string,string> $refused keyword => the sentence saying why
     * @return array<string,mixed>
     */
    private function attributes(array $spec, array $refused, string $block, int $line): array
        {
        $values = [];
        $seen   = [];
        $withs  = [];
        $words  = [];

        while (true)
            {
            $token = $this->peek();

            if ($token->is('close'))
                {
                $this->at++;
                $out = $this->canonical($spec, $values);

                // A SITE'S OWN WORDS (M1 Part 12) go last, under `words`, in the
                // order the site registered them, so the order they were
                // written in does not change the tree (as canonical() does for
                // the engine's). Absent when there are none, so a block with
                // none is the node it was in 1.3.0.
                if ($words !== [])
                    {
                    $ordered = [];

                    foreach (SheetRegistry::siteWordNames($block) as $known)
                        {
                        if (isset($words[$known]))
                            {
                            $ordered[$known] = $words[$known];
                            }
                        }

                    $out['words'] = $ordered;
                    }

                return $out;
                }

            if ($token->is('eof'))
                {
                throw SheetError::at(
                    $line,
                    'A {' . $block . '} block was opened here and never closed. Every block ends with }.',
                    $this->where
                );
                }

            if ($token->kind !== 'name')
                {
                throw SheetError::at(
                    $token->line,
                    'A {' . $block . '} block is a list of named values, so ' . $token->describe()
                        . ' cannot start one.',
                    $this->where
                );
                }

            $key = $token->value;

            if (isset($refused[$key]))
                {
                throw SheetError::at(
                    $token->line,
                    '`' . $key . '` is not accepted in a {' . $block . '} block: ' . $refused[$key],
                    $this->where
                );
                }

            if (!isset($spec[$key]))
                {
                // A SITE'S OWN WORD (M1 Part 12), in the two blocks that take
                // them: read to the end of its line, at most once a block, as
                // every keyword is.
                $site = ($block === 'action' || $block === 'field') ? SheetRegistry::siteWord($block, $key) : null;

                if ($site !== null)
                    {
                    if (isset($seen[$key]))
                        {
                        throw SheetError::at(
                            $token->line,
                            '`' . $key . '` is given twice in this {' . $block . '} block; it was already set on line '
                                . $seen[$key] . '.',
                            $this->where
                        );
                        }

                    $seen[$key] = $token->line;
                    $this->at++;
                    $words[$key] = $this->siteWordLine($block, $key, $site, $token->line);
                    continue;
                    }

                throw SheetError::at(
                    $token->line,
                    '`' . $key . '` is not something a {' . $block . '} block can say.' . $this->blockSays($block),
                    $this->where
                );
                }

            // `with` IS THE ONE KEYWORD WRITTEN ONCE PER LINE (M1 Part 11): one
            // column a line, so the rule that matters is a COLUMN filled twice,
            // refused at the second, naming the first.
            if ($spec[$key] === 'with')
                {
                $this->at++;
                $from = $this->withValue($key, $token->line);

                if (isset($withs[$from['column']]))
                    {
                    throw SheetError::at(
                        $token->line,
                        '`with` fills `' . $from['column'] . '` twice in this {' . $block . '} block; it was already filled on line '
                            . $withs[$from['column']] . '.',
                        $this->where
                    );
                    }

                if (count($withs) >= SheetExpression::MAX_LIST)
                    {
                    throw SheetError::at(
                        $token->line,
                        'A {' . $block . '} block has at most ' . SheetExpression::MAX_LIST . ' `with` lines, and this is one more.',
                        $this->where
                    );
                    }

                $withs[$from['column']] = $token->line;
                $values[$key][$from['column']] = $from;
                continue;
                }

            if (isset($seen[$key]))
                {
                throw SheetError::at(
                    $token->line,
                    '`' . $key . '` is given twice in this {' . $block . '} block; it was already set on line '
                        . $seen[$key] . '.',
                    $this->where
                );
                }

            $seen[$key] = $token->line;
            $this->at++;

            $values[$key] = $this->value($spec[$key], $key, $block, $token->line);
            }
        }

    /**
     * For {action} and {field}: what the block can say, the engine's words and
     * then the site's (M1 Part 12). '' for any other block, whose message is
     * as it was.
     */
    private function blockSays(string $block): string
        {
        // A {behavior}'s message names the verb's fields (M1 Part 15): the
        // engine's verbs and a site's alike.
        if (strpos($block, 'behavior ') === 0)
            {
            $verb   = substr($block, 9);
            $fields = isset(self::BEHAVIOR_VERBS[$verb])
                ? array_keys(self::BEHAVIOR_VERBS[$verb])
                : array_keys((array) (SheetRegistry::behaviorSpec($verb)['fields'] ?? []));

            return $fields === [] ? ' It takes no fields.' : ' It can say: ' . implode(', ', $fields) . '.';
            }

        $engine = SheetRegistry::blockKeywords($block);

        if ($engine === [])
            {
            return '';
            }

        $site = SheetRegistry::siteWordNames($block);

        return ' It can say: ' . implode(', ', $engine)
            . ($site === [] ? '' : '; and this site\'s own: ' . implode(', ', $site)) . '.';
        }

    /**
     * What follows a site's own word on its line (M1 Part 12).
     *
     * A word registered with `takes` null stands alone: anything after it on
     * its line is refused. One registered with `takes` 'words' carries the
     * rest of its line: groups separated by commas, each group one or more
     * names, dotted names (`choice.correct`) or unsigned whole numbers, at most
     * SheetRegistry::MAX_WORD_ITEMS items in all.
     *
     * THE LINE ENDS THE WORD, so a sheet may write `}` after it, or the next
     * keyword on the next line. A keyword of this block, or another site word
     * of it, written on the same line is refused rather than carried, so an
     * action written on one line cannot lose its `log` into a word.
     *
     * NOTHING FROM THE PAGE, THE READER OR A PERSON: a `$` path and a quoted
     * value are refused by name. What the words mean is the site's, at upload.
     *
     * @param  array<string,mixed> $spec the word's registration
     * @return array{args:array<int,array<int,int|string>>,line:int}
     */
    private function siteWordLine(string $block, string $word, array $spec, int $line): array
        {
        $what  = '`' . $word . '`';
        $carry = ' It carries names, dotted names and whole numbers, separated by spaces, in groups separated by commas.';
        $args  = [];
        $group = [];
        $items = 0;

        while (true)
            {
            $next = $this->peek();

            if ($next->is('close') || $next->is('eof') || $next->line !== $line)
                {
                break;
                }

            if ($spec['takes'] === null)
                {
                throw SheetError::at(
                    $next->line,
                    $what . ' takes nothing after it, so ' . $next->describe() . ' cannot follow it on its line.'
                        . ' Start the next keyword on a line of its own.',
                    $this->where
                );
                }

            if ($next->kind === 'var')
                {
                throw SheetError::at(
                    $next->line,
                    $what . ' cannot carry `$' . $next->value . '`: a site word takes nothing from the page or the reader.' . $carry,
                    $this->where
                );
                }

            if ($next->kind === 'string')
                {
                throw SheetError::at(
                    $next->line,
                    $what . ' cannot carry a quoted value: nothing a site word carries is text a person reads.' . $carry,
                    $this->where
                );
                }

            if ($next->is('comma'))
                {
                if ($group === [])
                    {
                    throw SheetError::at(
                        $next->line,
                        $what . ' has an empty group: a comma goes between two groups, each of at least one name or number.',
                        $this->where
                    );
                    }

                $args[] = $group;
                $group  = [];
                $this->at++;
                continue;
                }

            if ($next->kind === 'number')
                {
                // DIGITS ONLY (the lexer's number), so no sign and no point;
                // one past what PHP holds is refused rather than wrapped.
                if (strlen(ltrim($next->value, '0')) > 18)
                    {
                    throw SheetError::at(
                        $next->line,
                        $what . ' carries the number ' . substr($next->value, 0, 30) . ', which is larger than a whole number may be here (18 digits).',
                        $this->where
                    );
                    }

                $item = (int) $next->value;
                $this->at++;
                }
            elseif ($next->kind === 'name')
                {
                $item = $this->siteWordName($block, $word, $line);
                }
            else
                {
                throw SheetError::at(
                    $next->line,
                    $what . ' cannot carry ' . $next->describe() . '.' . $carry,
                    $this->where
                );
                }

            if (++$items > SheetRegistry::MAX_WORD_ITEMS)
                {
                throw SheetError::at(
                    $line,
                    $what . ' carries at most ' . SheetRegistry::MAX_WORD_ITEMS . ' names and numbers, and this is one more.',
                    $this->where
                );
                }

            $group[] = $item;
            }

        if ($spec['takes'] === 'words')
            {
            if ($group === [] && $args === [])
                {
                throw SheetError::at(
                    $line,
                    $what . ' takes names or whole numbers after it, on its own line, and has none.' . $carry,
                    $this->where
                );
                }

            if ($group === [])
                {
                throw SheetError::at(
                    $line,
                    $what . ' ends with a comma, so its last group is empty: a comma goes between two groups.',
                    $this->where
                );
                }

            $args[] = $group;
            }

        return ['args' => $args, 'line' => $line];
        }

    /**
     * One name, or names joined by dots, carried by a site word (M1 Part 12).
     * Every part on the word's line; at most MAX_DOTTED characters.
     */
    private function siteWordName(string $block, string $word, int $line): string
        {
        $first = $this->take();
        $parts = [$first->value];

        while ($this->peek()->is('dot') && $this->peek()->line === $line)
            {
            $this->at++;
            $part = $this->peek();

            if ($part->kind !== 'name' || $part->line !== $line)
                {
                throw SheetError::at(
                    $line,
                    '`' . $word . '` carries `' . implode('.', $parts) . '.` with no name after the dot: a dotted name has'
                        . ' a name on each side of every dot.',
                    $this->where
                );
                }

            $this->at++;
            $parts[] = $part->value;
            }

        $name = implode('.', $parts);

        if (count($parts) === 1
            && (in_array($name, SheetRegistry::blockKeywords($block), true) || SheetRegistry::siteWord($block, $name) !== null))
            {
            throw SheetError::at(
                $line,
                '`' . $name . '` is a word of {' . $block . '} itself, so `' . $word . '` cannot carry it: a site word'
                    . ' reads to the end of its line, so `' . $name . '` starts a line of its own.',
                $this->where
            );
            }

        if (strlen($name) > self::MAX_DOTTED)
            {
            throw SheetError::at(
                $line,
                '`' . $word . '` carries a name longer than ' . self::MAX_DOTTED . ' characters: `' . substr($name, 0, 40) . '...`.',
                $this->where
            );
            }

        return $name;
        }

    /**
     * `<column> = $<name>.<field>`, after `with` (M1 Part 11): the column a
     * value goes into, and where the value comes from. Read here as a shape;
     * the block that asked says which roots it allows (a reaction: `$event`;
     * an action: the site's list, in SheetActions).
     *
     * The column is a name, or quoted when it is a word {table} reserves, as
     * in {field}.
     *
     * `sub` (1.8.0) is the third segment of `$event.row.<column>`, the one
     * path that has one, and null for every other: reaction() reads it, an
     * {action}'s `with` refuses it.
     *
     * @return array{column:string,root:string,field:string,sub:?string,line:int}
     */
    private function withValue(string $key, int $line): array
        {
        $column = $this->peek();
        $shape  = '`' . $key . '` takes a column, `=` and where its value comes from: ' . $key . ' <column> = $<name>.<field>';

        if ($column->kind === 'string')
            {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*\z/', $column->value) !== 1)
                {
                throw SheetError::at(
                    $column->line,
                    'A quoted column name is still a name: letters, digits and _, starting with a letter or _.',
                    $this->where
                );
                }
            }
        elseif ($column->kind !== 'name')
            {
            throw SheetError::at($column->line, $shape . ', not ' . $column->describe() . ' first.', $this->where);
            }
        elseif (isset(self::TABLE_RESERVED[$column->value]))
            {
            throw SheetError::at(
                $column->line,
                '`' . $column->value . '` ' . self::TABLE_RESERVED[$column->value]
                    . ', so a column of that name is written "' . $column->value . '", as in {table}.',
                $this->where
            );
            }

        $this->at++;
        $equals = $this->peek();

        if (!$equals->is('op', '='))
            {
            throw SheetError::at($equals->line, $shape . ': `=` belongs after `' . $column->value . '`.', $this->where);
            }

        $this->at++;
        $root = $this->peek();
        $dot  = $this->tokens[$this->at + 1] ?? null;
        $name = $this->tokens[$this->at + 2] ?? null;
        $more = $this->tokens[$this->at + 3] ?? null;
        $sub  = null;

        // `$event.row.<column>` (1.8.0, BlueFusionMetrics M2 Part 4, 4c-Q1 A):
        // a column of the row the event is about. The one path with a third
        // segment, read here as a shape; reaction() takes it, and an
        // {action}'s `with` refuses it, since a page has no event.
        if ($root->kind === 'var' && $root->value === 'event' && $dot !== null && $dot->is('dot')
            && $name !== null && $name->is('name', 'row') && $more !== null && $more->is('dot'))
            {
            $col   = $this->tokens[$this->at + 4] ?? null;
            $after = $this->tokens[$this->at + 5] ?? null;

            if ($col === null || $col->kind !== 'name' || ($after !== null && ($after->is('dot') || $after->is('lbracket'))))
                {
                throw SheetError::at(
                    $root->line,
                    $shape . ': after `$event.row.` comes one column of the row the event is about, such as'
                        . ' $event.row.lesson, not ' . ($col === null ? 'the end of the block' : $col->describe()
                        . ($col->kind === 'name' ? ' and more' : '')) . '.',
                    $this->where
                );
                }

            $sub = $col->value;
            }
        elseif ($root->kind !== 'var' || $dot === null || !$dot->is('dot') || $name === null || $name->kind !== 'name'
            || ($more !== null && ($more->is('dot') || $more->is('lbracket'))))
            {
            throw SheetError::at(
                $root->line,
                $shape . ': after `=` comes one $name and one field, such as $event.person or $at.id, not '
                    . $root->describe() . ($root->kind === 'var' ? ' as written' : '') . '.',
                $this->where
            );
            }

        $this->at += $sub === null ? 3 : 5;

        return ['column' => $column->value, 'root' => $root->value, 'field' => $name->value, 'sub' => $sub, 'line' => $column->line];
        }

    /**
     * One attribute's value, in whatever shape its spec entry asked for.
     *
     * An array in the spec is a CLOSED LIST, and the fault prints it. A value
     * an author guessed at — `load page` — is worth more than a shrug, because
     * the alternative is a dataset that silently takes the default scope and a
     * site that is slow for a reason nothing reports.
     *
     * @param  mixed $shape 'string' | 'name' | 'number' | 'names' | 'condition' | 'requires' | list<string>
     * @return mixed
     */
    private function value($shape, string $key, string $block, int $line)
        {
        if (is_array($shape))
            {
            $token = $this->peek();

            if ($token->kind !== 'name' || !in_array($token->value, $shape, true))
                {
                throw SheetError::at(
                    $token->line,
                    '`' . $key . '` takes one of: ' . implode(', ', $shape) . '.',
                    $this->where
                );
                }

            $this->at++;

            return $token->value;
            }

        switch ($shape)
            {
            case 'condition':
                return SheetExpression::parse(
                    $this->tokens,
                    $this->at,
                    SheetExpression::WHERE,
                    $this->where
                );

            case 'names':
                return $this->nameList($key);

            case 'flag':
                // A KEYWORD THAT TAKES NO VALUE (M1 Part 8: `required`). Its
                // presence is the value.
                return true;

            case 'pair':
                return $this->pair($key);

            case 'strings':
                return $this->strings($key);

            case 'dotted':
                return $this->dotted($key);

            case 'days':
                return $this->days($key);

            case 'oneOf':
                return $this->oneOf($key);

            case 'column':
                return $this->columnValue($key);

            case 'class':
                return $this->className($key);

            case 'requires':
                return $this->requires($line);

            case 'number':
                $token = $this->expect('number', $key, 'a number');

                return (int) $token->value;

            case 'name':
                return $this->expect('name', $key, 'a name')->value;

            case 'index':
                return $this->indexColumns($key);

            case 'anchor':
                return $this->anchorColumns($key);

            case 'table':
                return $this->tableName($key);

            case 'count':
                // R1 (M1 Part 7): its own sentence, because `rows` is a word
                // here and not a column, and an author should learn both.
                $token = $this->peek();

                if ($token->kind !== 'name')
                    {
                    throw SheetError::at(
                        $token->line,
                        '`count` takes `rows` (every row) or a column (the rows with a value in it).',
                        $this->where
                    );
                    }

                $this->at++;

                return $token->value;

            default:
                return $this->expect('string', $key, 'a quoted value')->value;
            }
        }

    /**
     * `anchor` of a {data} block (1.12.0, G2, L830toCR2075.md 2026-12-07
     * ~14:25): `from <a> to <b>`, or `from <a1>, <a2> to <b1>, <b2>`. Each row
     * covers every key from its start to its end, compared column by column,
     * so a commentary note on Romans 8:28-9:2 is found at 8:39 and at 9:1.
     *
     * Refused at the line: a missing `from` or `to`, an empty half, three or
     * more columns at one end, the same column twice at one end, and ends of
     * different sizes. Whether each column exists and holds whole numbers is
     * SheetInstaller::verify()'s, where the table is open.
     *
     * @return array{from:array<int,string>,to:array<int,string>}
     */
    private function anchorColumns(string $key): array
        {
        $shape = '`' . $key . ' from <start> to <end>`, or with two columns each end, `' . $key
            . ' from part_start, place_start to part_end, place_end`';
        $ends  = [];

        foreach (['from', 'to'] as $word)
            {
            $token = $this->peek();

            if ($token->kind !== 'name' || $token->value !== $word)
                {
                throw SheetError::at($token->line, '`' . $key . '` is written ' . $shape . ': `' . $word
                    . '` is missing.', $this->where);
                }

            $this->at++;
            $cols = [];

            while (true)
                {
                $next = $this->peek();

                if ($next->kind !== 'name' || ($cols === [] && $next->value === 'to'))
                    {
                    throw SheetError::at($next->line, '`' . $key . '` has an empty half after `' . $word . '`: it is written '
                        . $shape . '.', $this->where);
                    }

                $this->at++;

                if (in_array($next->value, $cols, true))
                    {
                    throw SheetError::at($next->line, '`' . $key . '` names `' . $next->value . '` twice after `' . $word
                        . '`. Each end is one column, or two different ones.', $this->where);
                    }

                $cols[] = $next->value;

                if (!$this->peek()->is('comma'))
                    {
                    break;
                    }

                $this->at++;

                if (count($cols) === 2)
                    {
                    throw SheetError::at($this->peek()->line, '`' . $key . '` takes one column or two at each end, and this'
                        . ' names more after `' . $word . '`.', $this->where);
                    }
                }

            $ends[$word] = $cols;
            }

        if (count($ends['from']) !== count($ends['to']))
            {
            throw SheetError::at($this->peek()->line, '`' . $key . '` has ' . count($ends['from']) . ' column(s) after `from` and '
                . count($ends['to']) . ' after `to`. Both ends name the same number, so a key can be compared with each.',
                $this->where);
            }

        return ['from' => $ends['from'], 'to' => $ends['to']];
        }

    /**
     * What an anchored set may not also be (1.12.0): indexed (an anchor keys
     * the set itself, a list of rows a key) or a summary (whose rows are no
     * table's rows, so they cover nothing). New refusals, so RULES 20.
     *
     * @param array<string,mixed> $attrs
     */
    private function anchorRules(string $set, array $attrs, int $line): void
        {
        if (isset($attrs['index']))
            {
            throw SheetError::at($line, '{data ' . $set . '} has both `anchor` and `index`. An anchor keys the set already:'
                . ' ' . $set . '[<key>] finds every row whose range holds the key. Remove `index`.', $this->where);
            }

        foreach (self::SUMMARY_WORDS as $word)
            {
            if (isset($attrs[$word]))
                {
                throw SheetError::at($line, '{data ' . $set . '} is a summary (`' . $word . '`), and a summary\'s rows are'
                    . ' counts, not rows with a range: `anchor` has nothing to place. Use two {data} blocks.', $this->where);
                }
            }
        }

    /**
     * `index` of a {data} block: one column, as before, given back as a
     * string; or two separated by a comma (1.9.0, BlueFusionMetrics M2 Part 7,
     * P7-Q2 A), given back as a list of two. A set indexed by two columns is
     * read `set[a, b]`: one row, by both values.
     *
     * THE STRING STAYS A STRING for one column, so a tree saved before 1.9.0,
     * and every plan a host reads, is as it was; the list appears only from a
     * sheet that writes two.
     *
     * Refused at the line: three or more columns, an empty half (`index
     * pupil,`, `index , lesson`; the second column on the comma's own line),
     * the same column twice. Whether each is a column the set may read is
     * SheetInstaller::verify()'s, as for one. In a summary, summaryRules()
     * refuses two.
     *
     * @return string|array{0:string,1:string}
     */
    private function indexColumns(string $key)
        {
        $first = $this->peek();

        if ($first->is('comma'))
            {
            throw SheetError::at(
                $first->line,
                '`' . $key . '` has an empty half: a comma goes between two columns, `' . $key . ' pupil, lesson`.',
                $this->where
            );
            }

        $one   = $this->expect('name', $key, 'a name')->value;
        $comma = $this->peek();

        if (!$comma->is('comma'))
            {
            return $one;
            }

        $this->at++;
        $next = $this->peek();

        if ($next->kind !== 'name' || $next->line !== $comma->line)
            {
            throw SheetError::at(
                $comma->line,
                '`' . $key . '` has an empty half: a comma goes between two columns, `' . $key . ' ' . $one
                    . ', <column>`, both on its line.',
                $this->where
            );
            }

        $this->at++;
        $two = $next->value;

        if ($this->peek()->is('comma'))
            {
            throw SheetError::at(
                $this->peek()->line,
                '`' . $key . '` takes one column or two, and this names more.',
                $this->where
            );
            }

        if ($two === $one)
            {
            throw SheetError::at(
                $next->line,
                '`' . $key . '` names `' . $one . '` twice. Two columns are two different columns; one is written `'
                    . $key . ' ' . $one . '`.',
                $this->where
            );
            }

        return [$one, $two];
        }

    /**
     * `from` of a {data} block (1.7.0, BlueFusionMetrics M2 Part 1): a table
     * of this plugin, `note`, as before; or a table of a plugin this one
     * reads, `learn.result`, `scofield-notes.note`. The tree holds the text
     * as written, `owner.table`.
     *
     * THE PLUGIN HALF MAY HOLD HYPHENS (Danny 2026-11-14, CR2075's request:
     * phpBible's slugs are hyphenated): lower-case letters and digits, single
     * hyphens between them, none at either end. The lexer gives such a run
     * as one `hname` token; this is the one place one is accepted. The table
     * half is a plain name.
     *
     * ONLY THE SHAPE IS CHECKED HERE. Whether the site lets this plugin read
     * that one, and the table's columns, are SheetInstaller::verify()'s (it
     * knows the reading plugin), asked again on every read by SheetLoader and
     * before every query by SheetQuery. Every other place that names a table
     * (actions, {field}, `one_of`, `matching`, reactions, {cleanup},
     * install.cbs) takes a plain name and refuses the dot or the hyphen.
     */
    private function tableName(string $key): string
        {
        $first = $this->peek();
        $dot   = $this->tokens[$this->at + 1] ?? null;

        if (($first->kind !== 'name' && $first->kind !== 'hname') || $dot === null || $dot->kind !== 'dot')
            {
            if ($first->kind === 'hname')
                {
                throw SheetError::at(
                    $first->line,
                    '`' . $first->value . '` is not a table\'s name. A hyphen is allowed only in the plugin half of'
                        . ' `from <plugin>.<table>`, a table of another plugin: `from ' . $first->value . '.<table>`.',
                    $this->where
                );
                }

            return $this->expect('name', $key, 'a name')->value;
            }

        if (preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $first->value) !== 1)
            {
            throw SheetError::at(
                $first->line,
                '`' . $first->value . '` is not a plugin\'s id. In `from <plugin>.<table>` the plugin half is lower-case'
                    . ' letters and digits, with single hyphens between them (`scofield-notes`), none at either end.',
                $this->where
            );
            }

        $table = $this->tokens[$this->at + 2] ?? null;

        if ($table === null || $table->kind !== 'name')
            {
            throw SheetError::at(
                $dot->line,
                '`from ' . $first->value . '.` needs the table\'s name after the dot: `from ' . $first->value . '.<table>`.',
                $this->where
            );
            }

        $this->at += 3;

        return $first->value . '.' . $table->value;
        }

    /**
     * `length 1 500`, `between 0 100` — two whole numbers, the first no larger
     * (M1 Part 8). A number in a sheet is digits only, so a bound cannot be
     * negative or a fraction; a module that needs one needs a host verb.
     *
     * @return array{0:int,1:int}
     */
    private function pair(string $key): array
        {
        $low  = $this->expect('number', $key, 'two numbers, N M');
        $high = $this->peek();

        if ($high->kind !== 'number')
            {
            throw SheetError::at(
                $high->line,
                '`' . $key . '` takes two numbers, the least and the most: ' . $key . ' ' . $low->value . ' <most>.',
                $this->where
            );
            }

        $this->at++;
        $pair = [(int) $low->value, (int) $high->value];

        if ($pair[0] > $pair[1])
            {
            throw SheetError::at(
                $low->line,
                '`' . $key . ' ' . $pair[0] . ' ' . $pair[1] . '` has its least above its most. Write the smaller first.',
                $this->where
            );
            }

        if ($key === 'length' && $pair[1] < 1)
            {
            throw SheetError::at(
                $low->line,
                '`length 0 0` allows nothing at all. The most is at least 1; to allow an empty value, leave out `required`.',
                $this->where
            );
            }

        return $pair;
        }

    /**
     * `choices "calm" "busy" "stuck"` — 1 to MAX_LIST quoted values, none
     * empty, no two alike (M1 Part 8). Separated by spaces, not commas: they
     * are values, and a comma could be one.
     *
     * @return array<int,string>
     */
    private function strings(string $key): array
        {
        $values = [];

        do
            {
            $token = $this->expect('string', $key, 'one or more quoted values');

            if ($token->value === '')
                {
                throw SheetError::at(
                    $token->line,
                    '`' . $key . '` takes values that are not empty; "" is. To allow an empty value, leave out `required`.',
                    $this->where
                );
                }

            if (in_array($token->value, $values, true))
                {
                throw SheetError::at(
                    $token->line,
                    '`' . $key . '` gives "' . $token->value . '" twice.',
                    $this->where
                );
                }

            $this->full(count($values), $token->line, '`' . $key . '` takes');
            $values[] = $token->value;
            }
        while ($this->peek()->kind === 'string');

        return $values;
        }

    /**
     * `older 30 days` (M1 Part 11): a whole number of days, 1 to MAX_DAYS, and
     * the word `days`, so the unit is read where it is written.
     */
    private function days(string $key): int
        {
        $number = $this->peek();

        if ($number->kind !== 'number')
            {
            throw SheetError::at(
                $number->line,
                '`' . $key . '` takes a number of days: ' . $key . ' 30 days.',
                $this->where
            );
            }

        $this->at++;
        $unit = $this->peek();

        if (!$unit->is('name', 'days'))
            {
            throw SheetError::at(
                $unit->line,
                '`' . $key . ' ' . $number->value . '` is followed by `days`: ' . $key . ' ' . $number->value . ' days.',
                $this->where
            );
            }

        $this->at++;

        // DIGITS ONLY, so no sign; a string of digits past PHP_INT_MAX is
        // compared as written rather than trusted to (int).
        $days = strlen(ltrim($number->value, '0')) > 6 ? PHP_INT_MAX : (int) $number->value;

        if ($days < 1 || $days > self::MAX_DAYS)
            {
            throw SheetError::at(
                $number->line,
                '`' . $key . ' ' . $number->value . ' days` is outside what a clean-up takes: 1 to ' . self::MAX_DAYS
                    . ' days (ten years).',
                $this->where
            );
            }

        return $days;
        }

    /**
     * `one_of choice` or `one_of choice matching question` (M1 Part 11, P9-Q8
     * A): a table name, then optionally `matching` and a column of both
     * tables, bare or quoted as in {field}. A string for the plain form, as in
     * 1.2.0; a pair for the other, which field() flattens.
     *
     * @return string|array{table:string,matching:string}
     */
    private function oneOf(string $key)
        {
        $table = $this->expect('name', $key, 'the name of one of this plugin\'s tables');

        if (!$this->peek()->is('name', 'matching'))
            {
            return $table->value;
            }

        $this->at++;
        $column = $this->peek();

        if ($column->kind === 'string' && preg_match('/^[A-Za-z_][A-Za-z0-9_]*\z/', $column->value) === 1)
            {
            $this->at++;

            return ['table' => $table->value, 'matching' => $column->value];
            }

        if ($column->kind !== 'name')
            {
            throw SheetError::at(
                $column->line,
                '`' . $key . ' ' . $table->value . ' matching` takes a column of both tables: ' . $key . ' '
                    . $table->value . ' matching <column>.',
                $this->where
            );
            }

        if (isset(self::TABLE_RESERVED[$column->value]))
            {
            throw SheetError::at(
                $column->line,
                '`' . $column->value . '` ' . self::TABLE_RESERVED[$column->value]
                    . ', so a column of that name is written "' . $column->value . '", as in {table}.',
                $this->where
            );
            }

        $this->at++;

        return ['table' => $table->value, 'matching' => $column->value];
        }

    /**
     * One column of a table, after a keyword (M1 Part 15: `beside`): bare, or
     * quoted when it is a word {table} reserves, held to the name rule as in
     * {field} and `with`.
     */
    private function columnValue(string $key): string
        {
        $column = $this->peek();

        if ($column->kind === 'string')
            {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*\z/', $column->value) !== 1)
                {
                throw SheetError::at(
                    $column->line,
                    'A quoted column name is still a name: letters, digits and _, starting with a letter or _.',
                    $this->where
                );
                }

            $this->at++;

            return $column->value;
            }

        if ($column->kind !== 'name')
            {
            throw SheetError::at(
                $column->line,
                '`' . $key . '` takes one column of the action\'s table, not ' . $column->describe() . '.',
                $this->where
            );
            }

        if (isset(self::TABLE_RESERVED[$column->value]))
            {
            throw SheetError::at(
                $column->line,
                '`' . $column->value . '` ' . self::TABLE_RESERVED[$column->value]
                    . ', so a column of that name is written "' . $column->value . '", as in {table}.',
                $this->where
            );
            }

        $this->at++;

        return $column->value;
        }

    /**
     * One class name, quoted (M1 Part 15: a site behavior's `class` field): a
     * letter, then letters, digits, - and _, at most SheetRegistry::MAX_CLASS
     * characters. NOT A SELECTOR: no dot, no space, no #, so a verb can find
     * only elements the sheet itself marks with that class (P15-Q4 A).
     */
    private function className(string $key): string
        {
        $token = $this->expect('string', $key, 'one class name, quoted, such as "card"');

        if (preg_match('/^[A-Za-z][A-Za-z0-9_-]*\z/', $token->value) !== 1 || strlen($token->value) > SheetRegistry::MAX_CLASS)
            {
            throw SheetError::at(
                $token->line,
                '`' . $key . '` takes one class name: a letter, then letters, digits, - and _, at most '
                    . SheetRegistry::MAX_CLASS . ' characters, such as "card". "' . substr($token->value, 0, 40)
                    . '" is not one; a selector is not taken here.',
                $this->where
            );
            }

        return $token->value;
        }

    /**
     * `notes.add` — 2 to 4 lower-case names joined by dots, at most
     * MAX_DOTTED characters (M1 Part 8: `allow` and `log`). Read as
     * slotName() reads `{on item.after}`. Whether the site knows the name is
     * SheetActions::plan()'s (P8-Q3 A).
     */
    private function dotted(string $key): string
        {
        $first = $this->expect('name', $key, 'a dotted name, such as notes.add');
        $parts = [$first->value];

        while ($this->peek()->is('dot'))
            {
            $this->at++;
            $parts[] = $this->expect('name', $key, 'a name after the dot')->value;
            }

        $name = implode('.', $parts);

        if (count($parts) < 2 || count($parts) > 4 || strlen($name) > self::MAX_DOTTED
            || preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+\z/', $name) !== 1)
            {
            throw SheetError::at(
                $first->line,
                '`' . $key . '` takes 2 to 4 lower-case names joined by dots, at most ' . self::MAX_DOTTED
                    . ' characters, such as notes.add; `' . substr($name, 0, 40) . '` is not one.',
                $this->where
            );
            }

        return $name;
        }

    /**
     * `capabilities a, b, c` — one or more names separated by commas.
     *
     * @return array<int,string>
     */
    private function nameList(string $key): array
        {
        $names = [$this->expect('name', $key, 'a name')->value];

        while ($this->peek()->is('comma'))
            {
            $this->full(count($names), $this->peek()->line, '`' . $key . '` takes');
            $this->at++;
            $names[] = $this->expect('name', $key, 'a name')->value;
            }

        return $names;
        }

    /**
     * `requires codebase ">=0.6"`.
     *
     * The version is a STRING and not three bare tokens, so that one version
     * parser serves both manifest shapes. `plugin.json` holds `">=0.6"`;
     * plugin-process.md §6 reads `>=X.Y` and a bare `X.Y` and that stands.
     * `modules/demo-sheet.cbs` writes it unquoted today and is wrong.
     *
     * @return array<string,string>
     */
    private function requires(int $line): array
        {
        $what = $this->peek();

        if ($what->kind !== 'name')
            {
            throw SheetError::at(
                $line,
                '`requires` names what is required: `requires codebase ">=0.6"`.',
                $this->where
            );
            }

        if ($what->value === 'database')
            {
            throw SheetError::at(
                $what->line,
                '`requires database` is not accepted in a {plugin} block: a bare sheet owns no tables, so it cannot require a database.',
                $this->where
            );
            }

        if ($what->value === 'php')
            {
            throw SheetError::at(
                $what->line,
                '`requires php` is not accepted in a {plugin} block: a PHP version is the engine\'s requirement, not the plugin\'s. A sheet does not execute.',
                $this->where
            );
            }

        if ($what->value !== 'codebase')
            {
            throw SheetError::at(
                $what->line,
                '`requires` takes `codebase` and a quoted version: `requires codebase ">=0.6"`.',
                $this->where
            );
            }

        $this->at++;

        $version = $this->peek();

        if ($version->kind !== 'string')
            {
            throw SheetError::at(
                $version->line,
                'The version after `requires codebase` is quoted — `">=0.6"` — so that one version parser serves both a sheet and a site\'s own manifest.',
                $this->where
            );
            }

        $this->at++;

        return ['codebase' => $version->value];
        }

    /**
     * The attributes in the SPEC's order, whatever order they were written in.
     *
     * Free ordering is only half true while the tree remembers which order it
     * was given: two sheets that say the same thing would cache as different
     * trees, and anything downstream that walks the attributes — a diff, a
     * signature, a walker reading them in sequence — would be able to tell
     * them apart. Job 1120 C asserts the three orderings give the IDENTICAL
     * tree rather than three trees that happen to work, and it caught this.
     *
     * @param  array<string,mixed> $spec
     * @param  array<string,mixed> $values
     * @return array<string,mixed>
     */
    private function canonical(array $spec, array $values): array
        {
        $ordered = [];

        foreach (array_keys($spec) as $key)
            {
            if (array_key_exists($key, $values))
                {
                $ordered[$key] = $values[$key];
                }
            }

        return $ordered;
        }

    /**
     * How far into a text run its first real character sits.
     *
     * A text token's line is where the TOKEN begins, which is normally the
     * newline that ended the tag above it — so a fault about the text itself,
     * reported at the token's own line, sends the author to a line that is
     * perfectly correct. cbs-grammar.ebnf §7 names this trap and job 400 proves
     * the arithmetic for the markup checker; the same arithmetic is needed the
     * first time the parser blames a text run, which is here.
     */
    private function leadingNewlines(string $text): int
        {
        $first = strlen($text) - strlen(ltrim($text, " \t\n"));

        return substr_count(substr($text, 0, $first), "\n");
        }

    private function expect(string $kind, string $key, string $wanted): SheetToken
        {
        $token = $this->peek();

        if ($token->kind !== $kind)
            {
            throw SheetError::at(
                $token->line,
                '`' . $key . '` takes ' . $wanted . ', not ' . $token->describe() . '.',
                $this->where
            );
            }

        $this->at++;

        return $token;
        }

    private function peek(): SheetToken
        {
        return $this->tokens[$this->at] ?? $this->tokens[count($this->tokens) - 1];
        }

    private function take(): SheetToken
        {
        $token = $this->peek();
        $this->at++;

        return $token;
        }
    }
