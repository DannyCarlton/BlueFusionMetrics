<?php
/**
 * CodeBase Engine — a parsed `where` becomes a bound query.
 *
 * Step three of six, and it is the binder alone. The parsing half moved to
 * SheetExpression on 2026-08-28 when `{if}` and `where` were settled as one
 * grammar, so what is left here is the part that knows about SQL — and it is
 * the only file in the engine that does.
 *
 * ---------------------------------------------------------------------------
 * NOTHING IS CONCATENATED THAT AN AUTHOR WROTE
 * ---------------------------------------------------------------------------
 * cbs-sheets.md §3: *values always bind as parameters, so injection is not a
 * mistake an author can make — there is no string to concatenate.* This file
 * is where that promise is kept or broken, so it is worth stating exactly how
 * it is kept.
 *
 * Two kinds of thing reach the SQL, and they are handled differently on
 * purpose:
 *
 *   A VALUE never reaches the SQL at all. A literal or a context variable
 *   becomes a `?` and an entry in the parameter list. Nothing about its
 *   contents can change the shape of the statement.
 *
 *   AN IDENTIFIER — a column name — cannot be bound, because no database
 *   binds identifiers. It is safe for a structural reason rather than a
 *   filtering one: the lexer's `name` rule is a letter or `_` followed by
 *   letters, digits and `_`, so a `name` token CANNOT contain a quote, a
 *   space, a backtick, a semicolon or a hyphen. There is no hostile column
 *   name to escape. It is backticked anyway, because `key` and `add` are
 *   legal quoted column names and MariaDB needs the quoting.
 *
 * A THIRD KIND DOES NOT EXIST, and that is the actual guarantee. There is no
 * node in the grammar for a function call, a subquery, a second table or a
 * raw fragment, so this file has no branch that could emit one. The safety is
 * in what the tree cannot hold, not in what this file checks for.
 *
 * ---------------------------------------------------------------------------
 * THE PARAMETERS ARE DESCRIPTIONS, NOT VALUES
 * ---------------------------------------------------------------------------
 * A sheet is parsed at install and the tree cached; the query runs later, on
 * a page that has a book and a chapter. So `$chapter` HAS NO VALUE when this
 * runs, and a binder that returned values would have to run per request —
 * which is the work the cache exists to avoid.
 *
 * What comes back is the SQL and an ordered list saying where each `?` gets
 * its value: a literal carries it, a context variable names the root and the
 * field. Core fills them at render, in order, and nothing here needs to know
 * what a book is.
 *
 * ---------------------------------------------------------------------------
 * A MISSING VALUE IS MySQL'S PROBLEM AND THE BINDER HAS NO OPINION
 * ---------------------------------------------------------------------------
 * Decided 2026-09-01, cbs-vocabulary.md §4. A comparison against something
 * that is not there is neither true nor false, which is what MySQL already
 * does — an empty column is excluded from both `x = 'a'` and `x != 'a'`.
 *
 * The alternative was to hold MySQL to PHP's answer by emitting
 * `(x != 'a' OR x IS NULL)` on every `!=` for ever. It was refused, so THIS
 * FILE EMITS PLAIN COMPARISONS. If a future reader wonders why there is no
 * null handling here, that is the answer: it is a decision, not an omission.
 *
 * ---------------------------------------------------------------------------
 * WHAT A `where` MAY SAY, AND WHERE THE LIST COMES FROM
 * ---------------------------------------------------------------------------
 * cbs-vocabulary.md §4: the operands are A COLUMN OF THE NAMED TABLE, A
 * CONTEXT VARIABLE, or A LITERAL. THE VARIABLES ARE THE HOST'S, since
 * 2026-10-05 (change 4b): a host registers each one with SheetRegistry, and
 * this file reads them from there. It held phpBible's own list until then, as
 * CONTEXT. A variable nobody registered — a proposal, a typo, another host's
 * word — is refused by name rather than bound to something nothing supplies.
 *
 * Refused in both `where` and `{if}`, per §4: function calls, subqueries,
 * anything naming a second table, arithmetic, assignment. None of them has a
 * node, so none of them has a branch here.
 */

declare(strict_types=1);

namespace CodeBaseEngine;

require_once __DIR__ . '/SheetRegistry.php';
require_once __DIR__ . '/SheetShim.php';

final class SheetQuery
    {
    /** The comparison operators, and SQL spells one of them differently. */
    private const OPERATORS = [
        '='  => '=',
        '!=' => '<>',
        '<'  => '<',
        '<=' => '<=',
        '>'  => '>',
        '>=' => '>=',
    ];

    /** @var array<int,array<string,mixed>> */
    private array $params = [];

    /** @var array<int,string>|null the table's columns, or null when unknown */
    private ?array $columns;

    private string $where;

    /** @param array<int,string>|null $columns */
    private function __construct(?array $columns, string $where)
        {
        $this->columns = $columns;
        $this->where   = $where;
        }

    /**
     * A table or column name as SQL: checked, then backticked.
     *
     * THE ONE PLACE A NAME BECOMES SQL TEXT (CBE1 Part 3, 2026-10-26; engine
     * rule 2). No database binds a name, so a name is the one thing the
     * engine writes into a statement itself. Every name in every statement
     * the engine builds comes through here: a `where`'s columns, select()'s
     * table, and the installer's CREATE TABLE columns and key, ALTER TABLE,
     * TRUNCATE, INSERT and COUNT. tests/engine/3070 reads engine/ to keep it
     * so.
     *
     * Letters, digits and _, 1 to 64 of them (MySQL's and MariaDB's limit),
     * and \z, not $, because $ also matches before a final newline. That
     * rules out a backtick, so the quoting cannot be closed from inside. A
     * name a sheet wrote already meets this (the lexer's name rule, and
     * SheetParser::columnName() for a quoted one); a name a host made (a
     * table name with its prefix) is checked here for the first time.
     *
     * @param string $what the start of the fault: "The host named the table for ..."
     * @throws LogicException a host fault: nothing runs
     */
    public static function identifier(string $name, string $what): string
        {
        if (preg_match('/^[A-Za-z0-9_]{1,64}\z/', $name) !== 1)
            {
            // SHOWN, NOT PRINTED: a control byte becomes \n or \000 and a long
            // name is cut, so the message is safe in a log or on a screen.
            $shown = addcslashes(substr($name, 0, 80), "\0..\37\177\\") . (strlen($name) > 80 ? '…' : '');

            throw new \LogicException($what . ' "' . $shown . '", which is not letters, digits and _ only (1 to 64'
                . ' of them), so the statement did not run.');
            }

        return '`' . $name . '`';
        }

    /**
     * A `where` tree in, a SQL fragment and its parameters out.
     *
     * The fragment carries no `WHERE` keyword and no surrounding parentheses:
     * the caller is assembling a statement and knows whether it needs them.
     *
     * $columns IS OPTIONAL AND SHOULD ALMOST ALWAYS BE GIVEN. With it, a
     * misspelled column is refused at install naming the word and listing what
     * the table has. Without it the query is still safe — a `name` token
     * cannot hold anything hostile — but a typo becomes an "Unknown column"
     * from MariaDB at render, which reaches the reader as a missing apparatus
     * and the author as nothing at all.
     *
     * It is optional rather than required because the columns live in
     * `install.cbs` and the `where` lives in `plugin.cbs`, so there is one
     * caller — the installer — that has both, and others that legitimately do
     * not.
     *
     * @param  array<string,mixed>   $tree    a WHERE-permission tree
     * @param  array<int,string>|null $columns the table's column names
     * @return array{sql:string,params:array<int,array<string,mixed>>}
     * @throws SheetError
     */
    public static function where(array $tree, ?array $columns, string $where): array
        {
        $binder = new self($columns, $where);
        $sql    = $binder->node($tree);

        return ['sql' => $sql, 'params' => $binder->params];
        }

    /**
     * A `$variable` path, checked against what the host registered. Returns
     * the fields it names: none, or one.
     *
     * ONE FUNCTION, FOUR PLACES, since 2026-10-05 (change 4b.1, L830's V1).
     * Until then only a `where` checked a variable; a print, an {if} and an
     * {each} reached any key of whatever the host passed. For phpBible that
     * was public Bible data. For BlueFusionMetrics a `$task` row carries
     * account and user ids, and the registered field list is the allowlist
     * that keeps them from a third-party sheet. So the parser calls this for
     * every variable in a body, and context() below calls it for a `where`:
     * one rule and one set of messages, never two copies that drift.
     *
     * Refused, each with the repair: a variable nobody registered; `[ ]` on a
     * variable, which would step past the field list; a record named without
     * a field; a field that is not in the list; more than one field.
     *
     * @param  array<string,mixed> $node a `var` node, with its steps
     * @return array<int,string>
     * @throws SheetError
     */
    public static function variable(array $node, string $where): array
        {
        $root  = (string) $node['name'];
        $line  = (int) ($node['line'] ?? 0);
        $steps = $node['steps'] ?? [];

        $spec = SheetRegistry::variableSpec($root);

        // THE LIST IN THE MESSAGE IS WHATEVER THE HOST REGISTERED, and it can
        // be empty: the engine registers none. Saying so is better than
        // "They are: $.", which is what an empty list printed would read as.
        if ($spec === null)
            {
            $known = SheetRegistry::variableNames();

            throw SheetError::at(
                $line,
                '`$' . $root . '` is not a context variable. '
                    . ($known === [] ? 'No variables are registered.' : 'They are: $' . implode(', $', $known) . '.'),
                $where
            );
            }

        $fields = [];

        foreach ($steps as $step)
            {
            if (($step['step'] ?? '') !== 'field')
                {
                throw SheetError::at(
                    $line,
                    '`$' . $root . '` cannot be indexed with [ ]. '
                        . ($spec['fields'] === []
                            ? 'It is a single value.'
                            : 'Name one of its fields with a dot: $' . $root . '.' . $spec['fields'][0] . '.'),
                    $where
                );
                }

            $fields[] = (string) $step['name'];
            }

        if ($fields === [])
            {
            // A RECORD HAS FIELDS AND NO VALUE OF ITS OWN — phpBible's `$book`
            // is one — so comparing a column to it, or printing it, reaches
            // for a value it does not have. Naming the fields is the useful
            // answer; "invalid operand" is not.
            if (!$spec['scalar'])
                {
                throw SheetError::at(
                    $line,
                    '`$' . $root . '` holds several values, so it needs the one you mean: $' . $root . '.'
                        . implode(', $' . $root . '.', $spec['fields']) . '.',
                    $where
                );
                }
            }
        elseif (count($fields) > 1 || !in_array($fields[0], $spec['fields'], true))
            {
            $has = $spec['fields'] === []
                ? '`$' . $root . '` is a single value and has no fields.'
                : '`$' . $root . '` has these fields: ' . implode(', ', $spec['fields']) . '.';

            throw SheetError::at($line, $has, $where);
            }

        return $fields;
        }

    /**
     * One bound dataset as a whole statement, kept to what the host allows.
     *
     * M1 PART 1, 2026-10-21 (L830; BlueFusionMetrics' item 1). Until then
     * Sheets::rows() put the statement together itself, from a table name
     * phpBible's Plugins::table() gave it and the sheet's `where`, and nothing
     * else. For a host that keeps every account's rows in one table that read
     * every account's rows. Now the host names the table and a condition, and
     * this is the one place the statement is built:
     *
     *     SELECT * FROM `<table>` WHERE (<host's scope>) AND (<sheet's where>)
     *         ORDER BY <column>
     *
     * EACH PART IN ITS OWN PARENTHESES, so `where a = 1 or 1 = 1` in a sheet
     * cannot reach past the host's condition. The binder already wraps an
     * `or` it builds; the parentheses here do not depend on that.
     *
     * THE HOST'S VALUES COME FIRST in the parameter list, in the order its
     * `?`s come first in the statement. A caller keys its row cache on the
     * statement and every parameter, so the scope's values are in the key.
     *
     * A HOST FAULT REFUSES THE QUERY, with a LogicException the caller
     * reports as the host's: no host; a table name that is not letters,
     * digits and _; a scope with no condition, or with values that are not a
     * list of single values. A scope that was forgotten must not become
     * every row.
     *
     * ANOTHER PLUGIN'S TABLE (1.7.0): a `from` of `<owner>.<table>` is asked
     * about once more (SheetInstaller::mayRead(), so a host that does not
     * implement SheetHostReads refuses), and the host's table() and scope()
     * are asked with the OWNER's id and the table's own name, so the owner's
     * rules limit the rows. A refusal here is a host fault: the set is empty.
     *
     * @param  array<string,mixed> $set    a bound dataset: from, sql, order
     * @param  array<int,mixed>    $values the sheet's own values, in order
     * @return array{sql:string,params:array<int,mixed>}
     * @throws LogicException a host fault
     */
    public static function select(array $set, string $plugin, array $values): array
        {
        $host  = SheetRegistry::service();
        $from  = (string) ($set['from'] ?? '');
        $dot   = strrpos($from, '.');

        // Split here, not by SheetInstaller::qualified(), so a plain name
        // never needs SheetInstaller loaded (as before 1.7.0).
        if ($dot !== false)
            {
            $owner = substr($from, 0, $dot);

            if (!SheetInstaller::mayRead($plugin, $owner))
                {
                throw new \LogicException('The site does not let `' . $plugin . '` read `' . $from . '` now, so the query did'
                    . ' not run.');
                }

            [$plugin, $from] = [$owner, substr($from, $dot + 1)];
            }

        $table = self::identifier($host->table($plugin, $from),
            'The host named the table for `' . $plugin . '` / `' . $from . '` as');

        $scope = $host->scope($plugin, $from);
        $sql   = $scope['sql'] ?? null;
        $bound = $scope['params'] ?? null;

        if (!is_string($sql) || trim($sql) === '')
            {
            throw new \LogicException('The host gave no condition for `' . $plugin . '` / `' . $from . '`, so the query'
                . ' did not run. A table with no limit is said on purpose: \'1 = 1\'.');
            }

        if (!is_array($bound) || !array_is_list($bound))
            {
            throw new \LogicException('The host\'s condition for `' . $plugin . '` / `' . $from . '` has values that are'
                . ' not a list, so the query did not run.');
            }

        foreach ($bound as $value)
            {
            if ($value !== null && !is_scalar($value))
                {
                throw new \LogicException('The host\'s condition for `' . $plugin . '` / `' . $from . '` has a value that is '
                    . get_debug_type($value) . ', not a single value, so the query did not run.');
                }
            }

        $sheet = (string) ($set['sql'] ?? '');
        $order = (string) ($set['order'] ?? '');
        [$what, $group] = self::summary($set);

        return [
            'sql'    => 'SELECT ' . $what . ' FROM ' . $table . ' WHERE (' . $sql . ')'
                . ($sheet === '' ? '' : ' AND (' . $sheet . ')')
                . $group
                . ($order === '' ? '' : ' ' . $order),
            'params' => array_merge($bound, array_values($values)),
        ];
        }

    /**
     * THE SUMMARY WORDS of a {data} block (M1 Part 7, 2026-10-28; CQ2 A), in
     * the order a summary row's fields come; each names the field it gives.
     * Here because this file builds the statement and the parser and the
     * installer both load it, so the list is written once.
     */
    public const SUMMARY_WORDS = ['count', 'sum', 'average', 'smallest', 'largest'];

    /**
     * A summary's select list and GROUP BY (M1 Part 7, 2026-10-28; CQ2 A), or
     * `*` and nothing for a set of rows.
     *
     *     SELECT `shelf`, COUNT(*) AS `count`, MAX(`stock`) AS `largest`
     *       FROM ... WHERE (<host's scope>) AND (<sheet's where>)
     *       GROUP BY `shelf` ORDER BY `count`
     *
     * THE DATABASE ADDS UP ONLY WHAT THE SHEET COULD HAVE READ: the host's
     * scope is in the same WHERE as for rows. Every name, the summary's own
     * field names included, goes through identifier().
     *
     *     count rows      COUNT(*)
     *     count <c>       the rows whose value is neither NULL nor empty text
     *                     (P7-Q1 A); 0 counts. CHAR_LENGTH and not `<> ''`,
     *                     because MariaDB compares a number column with ''
     *                     as 0 = 0, which would not count a 0.
     *     sum <c>         0 over no rows, not NULL
     *     average <c>     at most four decimal places; nothing over no rows
     *     smallest <c>    MIN; nothing over no rows (P7-Q2 A: any column)
     *     largest <c>     MAX; the same
     *
     * @param  array<string,mixed> $set
     * @return array{0:string,1:string} the select list, and ' GROUP BY ...' or ''
     * @throws LogicException a name that is not one (never from a parsed sheet)
     */
    private static function summary(array $set): array
        {
        $words = $set['summary'] ?? null;

        if (!is_array($words) || $words === [])
            {
            return ['*', ''];
            }

        $list  = [];
        $group = '';

        if (isset($set['group']) && is_string($set['group']) && $set['group'] !== '')
            {
            $group  = self::identifier($set['group'], 'A `group` column is named');
            $list[] = $group;
            $group  = ' GROUP BY ' . $group;
            }

        foreach (self::SUMMARY_WORDS as $word)
            {
            if (!isset($words[$word]))
                {
                continue;
                }

            $column = (string) $words[$word];
            $c      = $word === 'count' && $column === 'rows' ? '' : self::identifier($column, 'A summary\'s column is named');

            switch ($word)
                {
                case 'count':
                    $sql = $c === '' ? 'COUNT(*)' : 'COUNT(CASE WHEN CHAR_LENGTH(' . $c . ') > 0 THEN 1 END)';
                    break;

                case 'sum':
                    $sql = 'COALESCE(SUM(' . $c . '), 0)';
                    break;

                case 'average':
                    $sql = 'ROUND(AVG(' . $c . '), 4)';
                    break;

                case 'smallest':
                    $sql = 'MIN(' . $c . ')';
                    break;

                default:
                    $sql = 'MAX(' . $c . ')';
                }

            $list[] = $sql . ' AS ' . self::identifier($word, 'A summary is named');
            }

        return [implode(', ', $list), $group];
        }

    /**
     * `order verse` becomes an ORDER BY fragment.
     *
     * Here rather than in the caller because this is the OTHER place a name an
     * author wrote becomes an identifier in a statement, and both places
     * should be reading the same column list and using the same quoting. Split
     * them and the second one written is the one that forgets.
     *
     * DIRECTION IS NOT IN THE FORMAT. cbs-sheets.md §3 gives `order` a single
     * name and no `asc`/`desc`, and nothing in the five-site survey asked for
     * one. Ascending is what a chapter, a verse and a day all want.
     *
     * @param  array<int,string>|null $columns
     * @throws SheetError
     */
    public static function order(string $column, ?array $columns, string $where, int $line, array $words = []): string
        {
        // A SUMMARY MAY BE ORDERED BY ONE OF ITS OWN WORDS (M1 Part 7): its
        // field name, not a column. The parser has already held it to the
        // words the block asks for (R5).
        if (in_array($column, $words, true))
            {
            return 'ORDER BY ' . self::identifier($column, 'A summary is named');
            }

        $binder = new self($columns, $where);

        return 'ORDER BY ' . $binder->column($column, $line);
        }

    /**
     * One node, dispatched by kind.
     *
     * A TABLE, for the reason every other dispatch in this engine is a table:
     * `{elseif}` is proposed, the condition grammar will grow, and a switch is
     * where the growth turns into an edit to control flow.
     */
    private function node(array $tree): string
        {
        switch ((string) ($tree['kind'] ?? ''))
            {
            case 'and':
                return '(' . $this->node($tree['left']) . ' AND ' . $this->node($tree['right']) . ')';

            case 'or':
                return '(' . $this->node($tree['left']) . ' OR ' . $this->node($tree['right']) . ')';

            case 'not':
                return 'NOT (' . $this->node($tree['operand']) . ')';

            case 'compare':
                return $this->compare($tree);

            case 'between':
                return $this->between($tree);

            case 'list':
                return $this->membership($tree);

            case 'in':
                // `in refs` WITHOUT A LIST IS A SUBQUERY OR A SECOND TABLE, and
                // cbs-vocabulary.md §4 refuses both by name. The grammar has the
                // node because an {if} genuinely uses it — `{if verse in
                // marked}` tests a value against a set the sheet declared — and
                // a `where` runs in the database where that set does not exist.
                throw SheetError::at(
                    (int) ($tree['line'] ?? 0),
                    '`in` inside a `where` takes a written list — in (1, 2, 3). Naming a set here would be a'
                        . ' second query inside this one, which a sheet cannot ask for.',
                    $this->where
                );

            case 'truthy':
                // SheetExpression refuses this under WHERE permissions, so
                // arriving here means a CONDITION tree was handed to the binder.
                throw SheetError::at(
                    (int) ($tree['line'] ?? 0),
                    'A `where` needs a comparison here. On its own this names a value without saying anything'
                        . ' about it.',
                    $this->where
                );

            default:
                throw SheetError::at(
                    (int) ($tree['line'] ?? 0),
                    'This is not something a `where` can be built from.',
                    $this->where
                );
            }
        }

    /**
     * `column = value`, in either order.
     *
     * AT LEAST ONE SIDE MUST BE A COLUMN, and that is the one rule this file
     * adds rather than inherits. DECIDED 2026-09-02.
     *
     * `where $chapter = 3` compares two things the row has no part in, so it
     * is the same for every row and filters nothing. That is exactly the fault
     * SheetExpression already names for a bare operand — *on its own this
     * names a value without saying anything about it* — and refusing it here
     * keeps one answer to one mistake rather than two.
     *
     * Reversible in the harmless direction: relaxing it later accepts sheets
     * that are refused today, which breaks nothing.
     *
     * COLUMN AGAINST COLUMN IS ALLOWED. `where verse = chapter` is odd and is
     * a real filter, and there is no reason to have an opinion about it.
     */
    private function compare(array $tree): string
        {
        $op = (string) ($tree['op'] ?? '');

        if (!isset(self::OPERATORS[$op]))
            {
            throw SheetError::at((int) ($tree['line'] ?? 0), '`' . $op . '` is not a comparison.', $this->where);
            }

        $left  = $tree['left'];
        $right = $tree['right'];

        if (!$this->isColumn($left) && !$this->isColumn($right))
            {
            throw SheetError::at(
                (int) ($tree['line'] ?? 0),
                'A `where` filters rows, so one side of a comparison names a column of the table. Neither side'
                    . ' here does, which makes this the same for every row.',
                $this->where
            );
            }

        return $this->operand($left) . ' ' . self::OPERATORS[$op] . ' ' . $this->operand($right);
        }

    /** `column between low and high` — a range, and `where` only. */
    private function between(array $tree): string
        {
        if (!$this->isColumn($tree['left']))
            {
            throw SheetError::at(
                (int) ($tree['line'] ?? 0),
                '`between` filters a column against a range, so a column of the table belongs on its left.',
                $this->where
            );
            }

        return $this->operand($tree['left']) . ' BETWEEN ' . $this->operand($tree['low'])
             . ' AND ' . $this->operand($tree['high']);
    }

    /** `column in (a, b, c)`. */
    private function membership(array $tree): string
        {
        if (!$this->isColumn($tree['left']))
            {
            throw SheetError::at(
                (int) ($tree['line'] ?? 0),
                '`in` tests a column against a list, so a column of the table belongs on its left.',
                $this->where
            );
            }

        $items = [];

        foreach ($tree['items'] as $item)
            {
            $items[] = $this->operand($item);
            }

        return $this->operand($tree['left']) . ' IN (' . implode(', ', $items) . ')';
        }

    /**
     * One operand: an identifier if it is a column, otherwise a `?`.
     */
    private function operand(array $node): string
        {
        $kind = (string) ($node['kind'] ?? '');

        if ($kind === 'literal')
            {
            $this->params[] = [
                'kind'  => 'literal',
                'value' => $node['value'],
            ];

            return '?';
            }

        if ($kind === 'name')
            {
            // A COLUMN HAS NO FIELDS. `book.id` reads as a context variable
            // written without its $, which is the likely mistake, so the
            // message says that rather than "unexpected step".
            if (($node['steps'] ?? []) !== [])
                {
                throw SheetError::at(
                    (int) ($node['line'] ?? 0),
                    '`' . $node['name'] . '` is a column of this table and a column has no fields. A context'
                        . ' variable is written with a $: $' . $node['name'] . '.',
                    $this->where
                );
                }

            return $this->column((string) $node['name'], (int) ($node['line'] ?? 0));
            }

        if ($kind === 'var')
            {
            return $this->context($node);
            }

        throw SheetError::at(
            (int) ($node['line'] ?? 0),
            'This is not a value a `where` can compare.',
            $this->where
        );
        }

    /**
     * A context variable becomes a `?` and a description of where to get it.
     */
    private function context(array $node): string
        {
        $root   = (string) $node['name'];
        $fields = self::variable($node, $this->where);

        $this->params[] = [
            'kind'   => 'context',
            'root'   => $root,
            'fields' => $fields,
        ];

        return '?';
        }

    /**
     * A column name, checked if the table's columns are known, and backticked.
     *
     * BACKTICKED EVEN THOUGH NOTHING HOSTILE CAN GET HERE. `key` and `add` are
     * legal column names when quoted — {table} follows MariaDB's own rule —
     * and an unquoted one is a syntax error rather than an injection. Same
     * discipline Plugins::createTable() is already required to follow.
     */
    private function column(string $name, int $line): string
        {
        if ($this->columns !== null && !in_array($name, $this->columns, true))
            {
            throw SheetError::at(
                $line,
                '`' . $name . '` is not a column of this table. It has: ' . implode(', ', $this->columns) . '.',
                $this->where
            );
            }

        // A NAME TOKEN IS ALWAYS LETTERS, DIGITS AND _, so only its length can
        // fail identifier(), and that is the author's to fix, said at the line.
        if (strlen($name) > 64)
            {
            throw SheetError::at(
                $line,
                'The column name `' . substr($name, 0, 20) . '…` is ' . strlen($name)
                    . ' characters, and MySQL and MariaDB allow 64.',
                $this->where
            );
            }

        return self::identifier($name, 'A column in a `where` is named');
        }

    /** Is this operand a column of the table rather than a value? */
    private function isColumn(array $node): bool
        {
        return (string) ($node['kind'] ?? '') === 'name';
        }
    }
