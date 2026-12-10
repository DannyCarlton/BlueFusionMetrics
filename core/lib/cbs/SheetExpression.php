<?php
/**
 * CodeBase Engine — the condition grammar, and there is only one of it.
 *
 * Step two of six, and the half of step three that turned out to belong here.
 *
 * ---------------------------------------------------------------------------
 * ONE GRAMMAR, TWO PLACES, AND THAT IS THE WHOLE POINT OF THIS FILE
 * ---------------------------------------------------------------------------
 * `where` filters a dataset and `{if}` branches on one. cbs-vocabulary.md §10
 * #3 named the choice — *decide before either is written, or there will be
 * two* — and §4 gives the reason: two dialects in one format is how an author
 * learns that `=` works in one place and is silently text in the other.
 *
 * So the difference between the two is A TABLE, below, and not a second
 * implementation. WHERE and CONDITION differ in exactly two answers, which is
 * §4's table with nothing added:
 *
 *     between        `where` only. A range filter is a query idea.
 *     a bare operand `{if}` only. `{if lines[$verse]}` is a truthiness test;
 *                    a `where` with a bare operand is a mistake, not a filter.
 *
 * If those two ever need a third difference, add a key here. What must not
 * happen is a second parser, because the second one is the one that drifts.
 *
 * ---------------------------------------------------------------------------
 * WHAT THIS DOES NOT DO, AND WHY THAT IS NOT A GAP
 * ---------------------------------------------------------------------------
 * It does not resolve names. A bare `book` is a column in a `where` and a
 * dataset in an `{if}`, and NOTHING HERE KNOWS WHICH. Both come out as a
 * `name` node and the consumer decides: the binder resolves a column against
 * the table it was handed, the walker resolves a set against the datasets the
 * sheet declared.
 *
 * That split is deliberate. A grammar that knew what a name meant would need
 * the table registry to parse a sheet, which would make parsing depend on the
 * database being up — and a sheet is parsed at install and cached, once,
 * exactly so that a page render does not do this work.
 *
 * ---------------------------------------------------------------------------
 * THE TREE IS ARRAYS, NOT OBJECTS, AND THE REASON IS THE CACHE
 * ---------------------------------------------------------------------------
 * cbs-sheets.md §8: *parsed once at install and the tree cached; a page render
 * walks a tree it did not build.* An array tree writes to a cache file with
 * var_export and reads back with require — no serializer, no class that has to
 * still exist and still have the same shape when the cache is read. An object
 * graph needs both, and the failure when it does not have them is a fatal on
 * every page rather than a rebuild.
 *
 * ---------------------------------------------------------------------------
 * PRECEDENCE, LOOSEST FIRST
 * ---------------------------------------------------------------------------
 *     or
 *     and
 *     not                     prefix, chains
 *     ( … )                   groups a CONDITION, never an operand
 *     = != < <= > >= in between
 *     literal  $var  name     primaries
 *
 * PARENTHESES SIT ABOVE COMPARISON, NOT BELOW IT, and putting them below is a
 * mistake that passes seven tests out of eight. Treat `(` as the start of a
 * primary and `(a = 1 or b = 2) and c = 3` parses the group, then looks for an
 * operator after it, finds `and`, and reports the group as a bare operand. A
 * group is a condition already; there is nothing to compare it to, because the
 * format has no arithmetic and therefore no reason to bracket a value.
 *
 * The same slip loses the permission set: a group parsed as a primary has no
 * $allow to pass down, so an {if} written with brackets would have refused the
 * bare operands the outer {if} permits.
 *
 * BETWEEN'S `and` IS NOT THE CONNECTIVE, and the parse is what keeps them
 * apart: `between` takes two PRIMARIES with a literal `and` between them, so
 * `x between 1 and 5 and y = 2` reads as one range and one comparison. Parsing
 * a full expression on either side of that `and` instead is the classic way
 * this goes wrong.
 *
 * ---------------------------------------------------------------------------
 * WHERE AN EXPRESSION STOPS
 * ---------------------------------------------------------------------------
 * At the first token that cannot continue it. That is what lets a `where` sit
 * in the middle of a tag and end without punctuation:
 *
 *     {data lines from entry where book = $book.id and chapter = $chapter
 *           order verse index verse load chapter}
 *
 * After `$chapter` the next token is `order`, which is not `and` or `or`, so
 * the expression returns and the block parser reads the next attribute. There
 * is no ambiguity with a COLUMN called `order`, because a column can only
 * appear where an operand is expected and `order` here appears where a
 * connective would be.
 */

declare(strict_types=1);

namespace CodeBaseEngine;

final class SheetExpression
    {
    /** cbs-vocabulary.md §4, the `where` column. */
    public const WHERE = ['between' => true, 'bare' => false];

    /** cbs-vocabulary.md §4, the `{if}` column. */
    public const CONDITION = ['between' => false, 'bare' => true];

    /** Words that are grammar, so never an operand. */
    private const RESERVED = ['and', 'or', 'not', 'in', 'between'];

    private const COMPARISONS = ['=', '!=', '<', '<=', '>', '>='];

    /*
     * SIZE LIMITS (ENGINE RULE 5, CBE1 Part 3, 2026-10-26). Reading a
     * condition recurses once per `(`, `not` and `[`, and each `and`/`or`
     * wraps the tree one level deeper, so a sheet could otherwise choose how
     * deep PHP's stack goes - here, and again in every check and in the
     * walker that reads the tree later. PHP 7.4 has no stack guard: too deep
     * is a crash, not a fault. Counted while reading, so the stack never gets
     * deep enough to need one.
     *
     * Measured 10-26 in every real sheet (phpBible's demo sheet, outlines,
     * upload samples; BlueFusionMetrics' test module): deepest nesting 1 (one
     * [ ]), at most one `and`/`or` in a condition, at most 4 items in a list.
     * Each limit is many times that.
     */

    /** `(`, `not` and `[ ]` inside one another, in one condition or path. */
    public const MAX_DEPTH = 32;

    /** `and` and `or` in one condition. */
    public const MAX_JOINS = 64;

    /**
     * Items in any one list a sheet writes: `in (1, 2, 3)` here, and in
     * SheetParser a {table}'s columns, its `key`, an `add`, `columns` and
     * `capabilities`. 100 keeps a {load}'s INSERT (500 rows a statement) at
     * 50,000 values, under MySQL's 65,535.
     */
    public const MAX_LIST = 100;

    /** How deep the condition or path being read is, now. */
    private static int $depth = 0;

    /** `and`/`or` read so far in the condition being read. */
    private static int $joins = 0;

    /**
     * Read one condition, leaving $at on the first token that is not part of
     * it.
     *
     * @param  array<int,SheetToken> $tokens
     * @param  array{between:bool,bare:bool} $allow WHERE or CONDITION
     * @return array<string,mixed> the root node
     * @throws SheetError
     */
    public static function parse(array $tokens, int &$at, array $allow, string $where): array
        {
        self::$depth = 0;
        self::$joins = 0;

        return self::disjunction($tokens, $at, $allow, $where);
        }

    /**
     * One operand that must be a PATH — a var or a name with its steps.
     *
     * Interpolation and `{each … in …}` both want exactly this and neither
     * wants a comparison: `{$notes[$verse].text}` prints a value, and a `=` in
     * there is an author confusing printing with testing. So they cannot call
     * parse(), which would read the `=` and hand back a compare node.
     *
     * IT IS EXPOSED RATHER THAN REIMPLEMENTED IN THE PARSER, and that is the
     * whole reason this method exists. `.field` and `[…]` are written once. A
     * second copy in SheetParser would be a second answer to what
     * `notes[$verse].text` means, and the second copy is the one that drifts —
     * the same argument that put `where` and `{if}` in one grammar.
     *
     * A literal is refused here on purpose. `{"text"}` is not a value being
     * printed; it is an author writing a string where a name belongs.
     *
     * @param  array<int,SheetToken> $tokens
     * @return array<string,mixed>
     * @throws SheetError
     */
    public static function path(array $tokens, int &$at, string $where): array
        {
        $token = $tokens[$at] ?? null;

        if ($token === null || ($token->kind !== 'var' && $token->kind !== 'name'))
            {
            throw SheetError::at(
                $token === null ? 0 : $token->line,
                ($token === null ? 'The end of the sheet' : $token->describe())
                    . ' is not a value that can be read. A name or a $variable belongs here.',
                $where
            );
            }

        self::$depth = 0;
        self::$joins = 0;

        return self::primary($tokens, $at, $where);
        }

    /** One level deeper, refused past MAX_DEPTH. The caller steps back out. */
    private static function deeper(SheetToken $token, string $where): void
        {
        if (++self::$depth > self::MAX_DEPTH)
            {
            throw SheetError::at(
                $token->line,
                'This is nested more than ' . self::MAX_DEPTH . ' deep: each (, `not` and [ inside another counts'
                    . ' one. Write it flatter, or split it into an {if} inside another {if}.',
                $where
            );
            }
        }

    /** One more `and` or `or`, refused past MAX_JOINS. */
    private static function joined(SheetToken $token, string $where): void
        {
        if (++self::$joins > self::MAX_JOINS)
            {
            throw SheetError::at(
                $token->line,
                'This condition joins more than ' . self::MAX_JOINS . ' tests with `and` and `or`. Split it into an'
                    . ' {if} inside another {if}, or use `in (…)` for a list of values.',
                $where
            );
            }
        }

    private static function disjunction(array $tokens, int &$at, array $allow, string $where): array
        {
        $left = self::conjunction($tokens, $at, $allow, $where);

        while (self::isWord($tokens[$at] ?? null, 'or'))
            {
            self::joined($tokens[$at], $where);
            $line = $tokens[$at]->line;
            $at++;

            $left = [
                'kind'  => 'or',
                'left'  => $left,
                'right' => self::conjunction($tokens, $at, $allow, $where),
                'line'  => $line,
            ];
            }

        return $left;
        }

    private static function conjunction(array $tokens, int &$at, array $allow, string $where): array
        {
        $left = self::negation($tokens, $at, $allow, $where);

        while (self::isWord($tokens[$at] ?? null, 'and'))
            {
            self::joined($tokens[$at], $where);
            $line = $tokens[$at]->line;
            $at++;

            $left = [
                'kind'  => 'and',
                'left'  => $left,
                'right' => self::negation($tokens, $at, $allow, $where),
                'line'  => $line,
            ];
            }

        return $left;
        }

    private static function negation(array $tokens, int &$at, array $allow, string $where): array
        {
        if (self::isWord($tokens[$at] ?? null, 'not'))
            {
            self::deeper($tokens[$at], $where);
            $line = $tokens[$at]->line;
            $at++;

            $node = [
                'kind'    => 'not',
                'operand' => self::negation($tokens, $at, $allow, $where),
                'line'    => $line,
            ];

            self::$depth--;

            return $node;
            }

        return self::comparison($tokens, $at, $allow, $where);
        }

    /**
     * An operand, and then whatever the author did with it.
     *
     * The bare case is last on purpose. Reaching it means the operand was not
     * followed by an operator, and in a `where` that is the fault worth
     * naming — an author who wrote a filter that filters nothing gets told so
     * here rather than getting every row at render.
     */
    private static function comparison(array $tokens, int &$at, array $allow, string $where): array
        {
        $open = $tokens[$at] ?? null;

        if ($open !== null && $open->kind === 'lparen')
            {
            self::deeper($open, $where);
            $at++;
            $inner = self::disjunction($tokens, $at, $allow, $where);
            self::$depth--;

            if (($tokens[$at] ?? null) === null || $tokens[$at]->kind !== 'rparen')
                {
                throw SheetError::at($open->line, 'A ( was opened here and never closed.', $where);
                }

            $at++;

            return $inner;
            }

        $left  = self::primary($tokens, $at, $where);
        $token = $tokens[$at] ?? null;

        if ($token !== null && $token->kind === 'op' && in_array($token->value, self::COMPARISONS, true))
            {
            $at++;

            return [
                'kind'  => 'compare',
                'op'    => $token->value,
                'left'  => $left,
                'right' => self::primary($tokens, $at, $where),
                'line'  => $token->line,
            ];
            }

        if (self::isWord($token, 'in'))
            {
            $at++;

            return self::membership($tokens, $at, $left, $token->line, $where);
            }

        if (self::isWord($token, 'between'))
            {
            if (!$allow['between'])
                {
                throw SheetError::at(
                    $token->line,
                    '`between` filters a dataset and belongs in a `where`. An {if} compares one value.',
                    $where
                );
                }

            $at++;

            $low = self::primary($tokens, $at, $where);

            if (!self::isWord($tokens[$at] ?? null, 'and'))
                {
                throw SheetError::at(
                    $token->line,
                    '`between` needs two values with `and` between them: between 1 and 5.',
                    $where
                );
                }

            $at++;

            return [
                'kind' => 'between',
                'left' => $left,
                'low'  => $low,
                'high' => self::primary($tokens, $at, $where),
                'line' => $token->line,
            ];
            }

        if (!$allow['bare'])
            {
            throw SheetError::at(
                $left['line'],
                'A `where` needs a comparison here. On its own this names a value without saying anything about it.',
                $where
            );
            }

        return ['kind' => 'truthy', 'operand' => $left, 'line' => $left['line']];
        }

    /**
     * `in (1, 2, 3)` or `in refs`.
     *
     * Both shapes exist because both read correctly where they are used: a
     * `where` tests a column against a written list, and an {if} usually tests
     * a value against a set the sheet already declared. The parenthesised form
     * is a list of PRIMARIES, not of conditions — a nested comparison inside a
     * list means the author has confused the two and should hear about it.
     */
    private static function membership(array $tokens, int &$at, array $left, int $line, string $where): array
        {
        if (($tokens[$at] ?? null) === null || $tokens[$at]->kind !== 'lparen')
            {
            return [
                'kind' => 'in',
                'left' => $left,
                'set'  => self::primary($tokens, $at, $where),
                'line' => $line,
            ];
            }

        $at++;
        $items = [];

        while (true)
            {
            if (count($items) === self::MAX_LIST)
                {
                throw SheetError::at(
                    $line,
                    'A list after `in` holds at most ' . self::MAX_LIST . ' values. A longer list belongs in'
                        . ' a column the rows carry, tested with one comparison.',
                    $where
                );
                }

            $items[] = self::primary($tokens, $at, $where);
            $token   = $tokens[$at] ?? null;

            if ($token !== null && $token->kind === 'comma')
                {
                $at++;
                continue;
                }

            if ($token !== null && $token->kind === 'rparen')
                {
                $at++;
                break;
                }

            throw SheetError::at(
                $token === null ? $line : $token->line,
                'A list after `in` is separated by commas and closed with ).',
                $where
            );
            }

        return ['kind' => 'list', 'left' => $left, 'items' => $items, 'line' => $line];
        }

    private static function primary(array $tokens, int &$at, string $where): array
        {
        $token = $tokens[$at] ?? null;

        if ($token === null || $token->kind === 'eof')
            {
            throw SheetError::at(
                $token === null ? 0 : $token->line,
                'A value was expected here and the sheet ended instead.',
                $where
            );
            }

        if ($token->kind === 'string' || $token->kind === 'number')
            {
            $at++;

            return [
                'kind'  => 'literal',
                'type'  => $token->kind,
                'value' => $token->kind === 'number' ? (int) $token->value : $token->value,
                'line'  => $token->line,
            ];
            }

        if ($token->kind === 'var')
            {
            $at++;

            return self::steps(['kind' => 'var', 'name' => $token->value, 'steps' => [], 'line' => $token->line],
                               $tokens, $at, $where);
            }

        if ($token->kind === 'name')
            {
            if (in_array($token->value, self::RESERVED, true))
                {
                throw SheetError::at(
                    $token->line,
                    '`' . $token->value . '` joins two comparisons and cannot be a value itself.',
                    $where
                );
                }

            $at++;

            return self::steps(['kind' => 'name', 'name' => $token->value, 'steps' => [], 'line' => $token->line],
                               $tokens, $at, $where);
            }

        throw SheetError::at($token->line, $token->describe() . ' cannot be a value.', $where);
        }

    /**
     * `.field` and `[…]` after an operand, in any order and any number.
     *
     * `notes[$verse].text` is one operand with two steps, not three things the
     * consumer has to reassemble. The lexer deliberately does not join these —
     * it would have to know what a slot is — so this is the first place that
     * can, and the last place that should have to.
     */
    private static function steps(array $node, array $tokens, int &$at, string $where): array
        {
        while (true)
            {
            $token = $tokens[$at] ?? null;

            if ($token !== null && $token->kind === 'dot')
                {
                $next = $tokens[$at + 1] ?? null;

                if ($next === null || $next->kind !== 'name')
                    {
                    throw SheetError::at($token->line, 'A . is followed by a field name.', $where);
                    }

                $node['steps'][] = ['step' => 'field', 'name' => $next->value];
                $at += 2;
                continue;
                }

            if ($token !== null && $token->kind === 'lbracket')
                {
                self::deeper($token, $where);
                $at++;
                $inside = self::primary($tokens, $at, $where);

                // TWO KEYS IN ONE STEP (1.9.0): `finished[e.pupil, l.id]`
                // reads one row of a {data} set indexed by two columns. The
                // step holds `keys`, a list of two; a one-key step keeps
                // `key`, so every tree saved before 1.9.0 reads as it did.
                // Which paths may carry one is the parser's (setReads(),
                // variablePath()): a {data} set with a two-column `index`,
                // straight after its name.
                $second = null;

                if (($tokens[$at] ?? null) !== null && $tokens[$at]->kind === 'comma')
                    {
                    $at++;

                    if (($tokens[$at] ?? null) === null || $tokens[$at]->kind === 'rbracket' || $tokens[$at]->kind === 'comma')
                        {
                        throw SheetError::at($token->line, 'A [ holds one key, or two separated by a comma, and this one has an empty half.', $where);
                        }

                    $second = self::primary($tokens, $at, $where);

                    if (($tokens[$at] ?? null) !== null && $tokens[$at]->kind === 'comma')
                        {
                        throw SheetError::at($token->line, 'A [ holds one key, or two separated by a comma, never three.', $where);
                        }
                    }

                self::$depth--;

                if (($tokens[$at] ?? null) === null || $tokens[$at]->kind !== 'rbracket')
                    {
                    throw SheetError::at($token->line, 'A [ was opened here and never closed.', $where);
                    }

                $at++;
                $node['steps'][] = $second === null
                    ? ['step' => 'index', 'key' => $inside]
                    : ['step' => 'index', 'keys' => [$inside, $second]];
                continue;
                }

            return $node;
            }
        }

    private static function isWord(?SheetToken $token, string $word): bool
        {
        return $token !== null && $token->kind === 'name' && $token->value === $word;
        }
    }
