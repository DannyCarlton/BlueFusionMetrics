<?php
/**
 * CodeBase Engine — declared actions, checked against the tables they change.
 *
 * ---------------------------------------------------------------------------
 * WHAT THIS FILE IS FOR
 * ---------------------------------------------------------------------------
 * M1 Part 8 (L830, 2026-10-28; Danny's P8-Q1 to Q4, all A). A module that
 * lets people change its rows declares each change as an `{action}` and
 * what may be stored in a column as a `{field}`. The parser reads both and
 * refuses what one block alone can show is wrong. What needs more than one
 * file is here, because this is where they are open together:
 *
 *   install.cbs   the tables, their columns, their types and lengths, and
 *                 which tables are `owned`
 *   the actions   the {action} and {field} blocks (BlueFusionMetrics keeps
 *                 them in actions.cbs; which file may hold them is the
 *                 site's rule, as for every block)
 *   the site      the permission and log names this module may use, handed
 *                 over each time (P8-Q3 A), so a misspelled name is refused
 *                 at upload rather than leaving an action no one can run
 *
 * A FINAL CLASS OF ITS OWN so the parser stays the parser and the installer
 * stays the installer. It changes nothing and stores nothing: plan() turns
 * the blocks into a checked plan, as SheetInstaller::plan() does for tables,
 * and forms() checks a page's `{part form <action>}` names against it. Taking
 * a form's values, checking them by the plan's rules and writing them is the
 * site's, which knows the person, the account and the connection.
 *
 * ---------------------------------------------------------------------------
 * WHAT A FORM CAN NEVER REACH
 * ---------------------------------------------------------------------------
 * `fields` may name only columns install.cbs declares, and a site may refuse
 * install.cbs columns of its own (BlueFusionMetrics refuses id, account_id,
 * person_id, created_at and updated_at, M1 Part 5). So no action can carry a
 * value into a column the site keeps for itself, such as the account a row
 * belongs to. That is the property that keeps one account's rows away from
 * another's, and it holds by construction, not by a check a site could
 * forget.
 *
 * SINCE 1.6.0 THE ENGINE SAYS IT TOO, for the columns a site registers with
 * SheetRegistry::siteColumn(): `fields`, `with`, `beside`, a {field} block
 * and its `matching` naming one are refused at the action's or the block's
 * line (SheetInstaller::siteColumn()), while a {data} may read them.
 *
 * ---------------------------------------------------------------------------
 * REACTIONS AND CLEAN-UPS (M1 Part 11, L830, 2026-11-02)
 * ---------------------------------------------------------------------------
 * Danny's P11-Q1 to Q7, all A; the grammar in L830toCR2075.md 2026-11-02
 * ~09:00. A reaction (`{on <event> run <action> with ...}`) runs one `add`
 * action with every column it sends filled from the event; a {cleanup}
 * names a table whose old rows the site removes. Both are checked here,
 * with the actions, because this is where install.cbs is open.
 *
 * plan() REFUSES A BAD REACTION OR CLEAN-UP TOO, so a site that only calls
 * plan() at upload still refuses them. Their checked arrays come from
 * reactions() and cleanups(), not from keys of plan()'s array: plan()'s keys
 * are action names, and an action may be called `reactions`.
 */

declare(strict_types=1);

namespace CodeBaseEngine;

require_once __DIR__ . '/SheetRegistry.php';
require_once __DIR__ . '/SheetInstaller.php';
require_once __DIR__ . '/SheetQuery.php';
require_once __DIR__ . '/SheetError.php';

final class SheetActions
    {
    /**
     * The actions, checked against install.cbs and the site's names.
     *
     * $names is REQUIRED and has both keys (P8-Q3 A):
     *
     *     ['allow' => ['notes.add', ...], 'log' => ['notes.added', ...]]
     *
     * the permission and log names this module may use: the module's own and
     * the site's. An empty list refuses every action that names one, so a
     * site that forgets to fill it fails closed.
     *
     * A THIRD KEY, `with`, IS OPTIONAL (M1 Part 11, P9-Q4 A): the page values
     * an action's `with` may take, written as a sheet writes them -
     * ['$at.id', '$project.id', '$reader.id']. Left out, it is empty, and
     * every `with` is refused: a site that does not fill it fails closed, and
     * a site written for 1.2.0 needs no change.
     *
     * Returns action name => its plan, in the order they were declared:
     *
     *     'edit_note' => [
     *         'name' => 'edit_note', 'kind' => 'change', 'table' => 'note', 'line' => 9,
     *         'allow' => 'notes.add', 'rows' => 'own', 'log' => 'notes.changed',
     *         'fields' => [
     *             'text' => ['type' => 'text', 'length' => 500, 'number' => false,
     *                        'rules' => ['required' => true, 'length' => [1, 500]]],
     *         ],
     *     ]
     *
     * `rows` is null for add; `log` is null when the action names none;
     * `fields` is [] for remove; a field's `length` is the column's declared
     * length, null for a type that takes none; `rules` is [] for a column with
     * no {field} block, and carries `matching` beside `one_of` when the block
     * says it. `with` (M1 Part 11) is column => the page value it takes,
     * '$at.id', after `fields`; [] when the action has none.
     *
     * `words` (M1 Part 12), last: the site's own words the action carries,
     * word => ['args' => [[...], ...], 'line' => N], in the order the site
     * registered them; [] when it carries none. `args` is the groups as
     * written, each a list of names (strings, dotted names joined by dots)
     * and whole numbers (ints). A {field}'s site words are in that column's
     * `rules`, under `words`, in the same shape, and only when it has some.
     * NOTHING HERE CHECKS WHAT A WORD MEANS: whether `question` is a table,
     * whether the words fit together or this kind of action may carry them
     * when a reaction runs it, is the site's, at upload, using `line`.
     *
     * `beside` (M1 Part 15), only on an action that says `beside <column>`,
     * between `with` and `words`: ['column' => ..., 'table' => ...], the
     * column the walked row's id fills and the table its {field}'s `one_of`
     * names (required). An action with no `beside` has no key, so its plan is
     * as in 1.4.0. forms() places its form; a reaction cannot run it.
     *
     * Reactions and {cleanup} blocks in $actions are checked as well and
     * refused here; reactions() and cleanups() return them.
     *
     * @param  array<int,array<string,mixed>> $install from SheetParser::parse() of install.cbs
     * @param  array<int,array<string,mixed>> $actions from SheetParser::parse() of the sheet holding the actions
     * @param  string                         $where   how a fault names the actions' sheet
     * @param  array<string,mixed>            $names   allow and log, each a list of names
     * @return array<string,array<string,mixed>>
     * @throws SheetError               the author's fault, at its line
     * @throws \InvalidArgumentException the site's fault: $names is not in the shape above
     */
    public static function plan(array $install, array $actions, string $where, array $names): array
        {
        return self::all($install, $actions, $where, $names)['actions'];
        }

    /**
     * The reactions in $actions, checked (M1 Part 11): event => its plan, in
     * the order declared.
     *
     *     'member.added' => [
     *         'event' => 'member.added', 'run' => 'start_progress',
     *         'with'  => ['person' => 'person', 'course' => 'project'],
     *         'line'  => 1,
     *     ]
     *
     * `with` is column => the event's value that fills it. Every column the
     * action's `fields` names is filled, and nothing else; the action is an
     * `add` with no `with` of its own (P11-Q5 A); each value fits its column's
     * type.
     *
     * SINCE 1.8.0 a value may be `row.<column>` (written `$event.row.<column>`):
     * a column of the row the event is about. That row's table is the one
     * table whose actions in these sheets `log` the event (none or two is
     * refused); the column is declared there and is of the type of the column
     * it fills. The site reads that column of the event's row when it runs
     * the reaction:
     *
     *     'learn.quiz.finished' => [
     *         'event' => 'learn.quiz.finished', 'run' => 'mark_done',
     *         'with'  => ['lesson' => 'row.lesson', 'pupil' => 'person', 'course' => 'project'],
     *         'line'  => 12,
     *     ]
     *
     * The site runs it: as whom, from when and what a refusal does
     * (P11-Q2 to Q4) are the site's. Takes what plan() takes, and refuses what
     * it refuses.
     *
     * @param  array<int,array<string,mixed>> $install
     * @param  array<int,array<string,mixed>> $actions
     * @param  array<string,mixed>            $names
     * @return array<string,array<string,mixed>>
     * @throws SheetError
     * @throws \InvalidArgumentException
     */
    public static function reactions(array $install, array $actions, string $where, array $names): array
        {
        return self::all($install, $actions, $where, $names)['reactions'];
        }

    /**
     * The {cleanup} blocks in $actions, checked (M1 Part 11): table => its
     * plan, in the order declared.
     *
     *     'attempt' => [
     *         'table' => 'attempt', 'days' => 30,
     *         'where' => <the condition tree, as {data} carries it, or null>,
     *         'query' => <SheetQuery::where() of it: sql and params, or null>,
     *         'line'  => 6,
     *     ]
     *
     * The table is declared in install.cbs and no {load} fills it (shipped
     * rows are the site's to refill, not to age out); every column the
     * `where` names is declared. The age is measured by the creation time the
     * site keeps on every row (contract §6.4); the engine names no column.
     * Removing, and which tables a site will not clean (P11-Q6 A), are the
     * site's.
     *
     * @param  array<int,array<string,mixed>> $install
     * @param  array<int,array<string,mixed>> $actions
     * @return array<string,array<string,mixed>>
     * @throws SheetError
     */
    public static function cleanups(array $install, array $actions, string $where): array
        {
        return self::cleanupPlan($install, $actions, SheetInstaller::plan($install, $where)['tables'], $where);
        }

    /**
     * Everything plan(), reactions() and cleanups() return, checked together,
     * so no one of them can accept what another refuses.
     *
     * @param  array<int,array<string,mixed>> $install
     * @param  array<int,array<string,mixed>> $actions
     * @param  array<string,mixed>            $names
     * @return array{actions:array<string,array<string,mixed>>,reactions:array<string,array<string,mixed>>,cleanups:array<string,array<string,mixed>>}
     */
    private static function all(array $install, array $actions, string $where, array $names): array
        {
        $names  = self::names($names);
        $tables = SheetInstaller::plan($install, $where)['tables'];
        $rules  = [];
        $plan   = [];

        foreach ($actions as $block)
            {
            if (($block['kind'] ?? '') === 'field')
                {
                $rules[$block['table'] . '.' . $block['column']] = self::field($block, $tables, $where);
                }
            }

        $written = [];

        foreach ($actions as $block)
            {
            if (($block['kind'] ?? '') !== 'action')
                {
                continue;
                }

            $action = self::action($block, $tables, $names, $where);

            foreach (array_keys($action['fields']) as $column)
                {
                $key = $action['table'] . '.' . $column;

                $action['fields'][$column]['rules'] = $rules[$key] ?? [];
                $written[$key] = true;
                }

            // `beside <column>` (M1 Part 15, P15-Q3 A): the column is filled
            // with the id of the row the form sits beside, so it must say which
            // table that row is of, by its {field}'s `one_of`. The rule is
            // followed by this action, so it is not "followed by no action".
            $beside = $block['attrs']['beside'] ?? null;

            if ($beside !== null)
                {
                $key = $action['table'] . '.' . $beside;
                $one = $rules[$key]['one_of'] ?? null;

                if (!is_string($one))
                    {
                    throw SheetError::at(
                        $action['line'],
                        'The action `' . $action['name'] . '` fills `' . $beside . '` from the row its form sits beside, so'
                            . ' the column says which table that row is of: {field ' . $key . ' one_of <table>}.'
                            . (isset($rules[$key]) ? ' Its {field} block gives no `one_of`.' : ' No {field} block names it.'),
                        $where
                    );
                    }

                $written[$key] = true;
                $ordered       = [];

                foreach ($action as $part => $value)
                    {
                    if ($part === 'words')
                        {
                        $ordered['beside'] = ['column' => (string) $beside, 'table' => $one];
                        }

                    $ordered[$part] = $value;
                    }

                $action = $ordered;
                }

            $plan[$action['name']] = $action;
            }

        // A RULE NO ACTION FOLLOWS is almost always a typo of the table or
        // the column, and it would otherwise sit there looking like
        // protection.
        foreach ($actions as $block)
            {
            if (($block['kind'] ?? '') !== 'field')
                {
                continue;
                }

            $key = $block['table'] . '.' . $block['column'];

            if (!isset($written[$key]))
                {
                throw SheetError::at(
                    (int) $block['line'],
                    'The rules for `' . $key . '` are followed by no action: no {action} names `' . $block['column']
                        . '` in its `fields` for the table `' . $block['table'] . '`. Check the spelling, or remove the block.',
                    $where
                );
                }
            }

        $reactions = [];

        foreach ($actions as $block)
            {
            if (($block['kind'] ?? '') === 'reaction')
                {
                $reactions[(string) $block['event']] = self::reaction($block, $plan, $tables, $where);
                }
            }

        return [
            'actions'   => $plan,
            'reactions' => $reactions,
            'cleanups'  => self::cleanupPlan($install, $actions, $tables, $where),
        ];
        }

    /**
     * One reaction, against the action it runs (M1 Part 11).
     *
     * @param  array<string,mixed>               $block
     * @param  array<string,array<string,mixed>> $plan   the checked actions
     * @param  array<string,array<string,mixed>> $tables
     * @return array<string,mixed>
     */
    private static function reaction(array $block, array $plan, array $tables, string $where): array
        {
        $event = (string) $block['event'];
        $run   = (string) $block['run'];
        $line  = (int) $block['line'];
        $with  = (array) $block['with'];
        $what  = 'The reaction to `' . $event . '`';

        if (!isset($plan[$run]))
            {
            throw SheetError::at(
                $line,
                $what . ' runs `' . $run . '`, which these sheets do not declare. '
                    . ($plan === [] ? 'No action is declared.' : 'The actions are: ' . implode(', ', array_keys($plan)) . '.'),
                $where
            );
            }

        $action = $plan[$run];

        // ONLY ADD (P11-Q5 A). A change, set or remove names its row by the
        // page it was posted from, and a reaction has no page.
        if ($action['kind'] !== 'add')
            {
            throw SheetError::at(
                $line,
                $what . ' runs `' . $run . '`, which is a `' . $action['kind'] . '` action, and a reaction can only add rows:'
                    . ' it has no page to say which row to change.',
                $where
            );
            }

        // AN ACTION BESIDE A ROW CANNOT BE A REACTION'S (M1 Part 15): there is
        // no page, so no row its form sits beside.
        if (isset($action['beside']))
            {
            throw SheetError::at(
                $line,
                $what . ' runs `' . $run . '`, which fills `' . $action['beside']['column'] . '` from the row its form sits'
                    . ' beside, and a reaction has no page and no row. Give the reaction an action whose columns are all in'
                    . ' `fields`.',
                $where
            );
            }

        // AN ACTION THAT TAKES A PAGE VALUE CANNOT BE A REACTION'S, for the
        // same reason: there is no page to take it from.
        if ($action['with'] !== [])
            {
            $column = (string) array_key_first($action['with']);

            throw SheetError::at(
                $line,
                $what . ' runs `' . $run . '`, which fills `' . $column . '` from the page it is posted to (with ' . $column
                    . ' = ' . $action['with'][$column] . '), and a reaction has no page. Give the reaction an action whose'
                    . ' columns are all in `fields`.',
                $where
            );
            }

        $columns = $tables[$action['table']]['columns'];

        foreach ($with as $column => $value)
            {
            if (!isset($action['fields'][$column]))
                {
                throw SheetError::at(
                    $line,
                    $what . ' fills `' . $column . '`, which is not in the `fields` of `' . $run . '` ('
                        . implode(', ', array_keys($action['fields'])) . '). A reaction fills exactly the columns'
                        . ' its action\'s form would send.',
                    $where
                );
                }

            $type = (string) $columns[$column]['type'];

            // `$event.row.<column>` (1.8.0, BlueFusionMetrics M2 Part 4,
            // 4c-Q1 A): a column of the row the event is about. That row is in
            // the one table whose actions log the event, and the column is
            // declared there, of the type of the column it fills.
            if (strpos((string) $value, 'row.') === 0)
                {
                $source   = substr((string) $value, 4);
                $rowTable = self::eventTable($event, $plan, $what, (string) $value, $line, $where);
                $from     = $tables[$rowTable]['columns'] ?? [];

                if (!isset($from[$source]))
                    {
                    throw SheetError::at(
                        $line,
                        $what . ' puts `$event.' . $value . '` into `' . $column . '`, and `' . $rowTable . '`, the table whose'
                            . ' actions log `' . $event . '`, has no column `' . $source . '`. It has: '
                            . implode(', ', array_keys($from)) . '.',
                        $where
                    );
                    }

                $fromType = (string) $from[$source]['type'];

                if ($fromType !== $type)
                    {
                    throw SheetError::at(
                        $line,
                        $what . ' puts `$event.' . $value . '` into `' . $column . '`, which is ' . $type . ', and `'
                            . $rowTable . '.' . $source . '` is ' . $fromType . '. A column of the row goes only into a'
                            . ' column of its own type.',
                        $where
                    );
                    }

                continue;
                }

            $spec = SheetRegistry::typeSpec($type);
            $fits = $value === 'row' ? !empty($spec['row']) : $type === $value;

            if (!$fits)
                {
                throw SheetError::at(
                    $line,
                    $what . ' puts `$event.' . $value . '` into `' . $column . '`, which is ' . $type . '. `$event.'
                        . $value . '` goes only into ' . ($value === 'row'
                            ? 'a column of a type the site marks as a row of this plugin\'s tables.'
                            : 'a column of the type `' . $value . '`.'),
                    $where
                );
                }
            }

        foreach (array_keys($action['fields']) as $column)
            {
            if (!isset($with[$column]))
                {
                throw SheetError::at(
                    $line,
                    $what . ' leaves `' . $column . '` empty: `' . $run . '` takes it from a form, and a reaction has'
                        . ' none. Add `with ' . $column . ' = $event.<value>`.',
                    $where
                );
                }
            }

        return [
            'event' => $event,
            'run'   => $run,
            'with'  => $with,
            'line'  => $line,
        ];
        }

    /**
     * The table of the row an event is about, for `$event.row.<column>`
     * (1.8.0): the one table whose actions in these sheets `log` the event.
     * None, and the row is not one of these sheets' rows; two or more, and
     * `$event.row` could be a row of either. Both refused at the reaction's
     * line.
     *
     * @param  array<string,array<string,mixed>> $plan the checked actions
     */
    private static function eventTable(string $event, array $plan, string $what, string $value, int $line, string $where): string
        {
        $found = [];

        foreach ($plan as $name => $action)
            {
            if (($action['log'] ?? null) === $event)
                {
                $found[(string) $action['table']][] = (string) $name;
                }
            }

        if (count($found) === 1)
            {
            return (string) array_key_first($found);
            }

        if ($found === [])
            {
            throw SheetError::at(
                $line,
                $what . ' reads `$event.' . $value . '`, and no action of these sheets logs `' . $event . '`, so the row it is'
                    . ' about is not a row of these sheets\' tables. `$event.row.<column>` reads a column of the row of a line'
                    . ' that an action of these sheets logs.',
                $where
            );
            }

        $list = [];

        foreach ($found as $table => $actions)
            {
            $list[] = '`' . $table . '` (' . implode(', ', $actions) . ')';
            }

        throw SheetError::at(
            $line,
            $what . ' reads `$event.' . $value . '`, and actions on ' . count($found) . ' tables log `' . $event . '`: '
                . implode(', ', $list) . '. `$event.row` is a row of one table, so only actions on one table may log a'
                . ' line whose row a reaction reads.',
            $where
        );
        }

    /**
     * Every {cleanup}, against install.cbs (M1 Part 11).
     *
     * @param  array<int,array<string,mixed>>    $install
     * @param  array<int,array<string,mixed>>    $actions
     * @param  array<string,array<string,mixed>> $tables
     * @return array<string,array<string,mixed>>
     */
    private static function cleanupPlan(array $install, array $actions, array $tables, string $where): array
        {
        $loaded = [];

        foreach ($install as $block)
            {
            if (($block['kind'] ?? '') === 'load')
                {
                $loaded[(string) $block['into']] = (int) $block['line'];
                }
            }

        $out = [];

        foreach ($actions as $block)
            {
            if (($block['kind'] ?? '') !== 'cleanup')
                {
                continue;
                }

            $table = (string) $block['table'];
            $line  = (int) $block['line'];

            if (!isset($tables[$table]))
                {
                throw SheetError::at(
                    $line,
                    'The {cleanup ' . $table . '} block names a table install.cbs does not declare. It declares: '
                        . ($tables === [] ? 'none' : implode(', ', array_keys($tables))) . '.',
                    $where
                );
                }

            // SHIPPED ROWS ARE NOT AGED OUT. A {load} empties the table and
            // refills it from the plugin's file at every install, so rows a
            // clean-up removed would come back, and rows it left are the
            // file's, not anyone's work.
            if (isset($loaded[$table]))
                {
                throw SheetError::at(
                    $line,
                    'The {cleanup ' . $table . '} block names a table filled from a shipped file (the {load} on line '
                        . $loaded[$table] . ' of install.cbs). Its rows are refilled at every install, so a clean-up'
                        . ' cannot age them out.',
                    $where
                );
                }

            $query = null;

            if ($block['where'] !== null)
                {
                $query = SheetQuery::where((array) $block['where'], array_keys($tables[$table]['columns']), $where);
                }

            $out[$table] = [
                'table' => $table,
                'days'  => (int) $block['days'],
                'where' => $block['where'],
                'query' => $query,
                'line'  => $line,
            ];
            }

        return $out;
        }

    /**
     * Every `{part <name> <action>}` in a page names an action in the plan.
     *
     * The page and the actions are different sheets (one page per file), so
     * the parser can check only the shape; this is the check of the name,
     * run with the module's other checks. A form part whose action is still
     * missing at a draw prints nothing (the site's part sees no plan for it),
     * so a mistake fails closed either way.
     *
     * @param  array<int,array<string,mixed>>    $page from SheetParser::parse() of the page sheet
     * @param  array<string,array<string,mixed>> $plan from plan()
     * @throws SheetError at the part's line
     */
    public static function forms(array $page, array $plan, string $where): void
        {
        // THE PAGE'S {data} SETS, for a `beside` form (M1 Part 15): which table
        // each reads, and whether it is a summary.
        $sets = [];

        foreach ($page as $block)
            {
            if (is_array($block) && ($block['kind'] ?? '') === 'data')
                {
                $sets[(string) $block['name']] = (array) ($block['attrs'] ?? []);
                }
            }

        self::walk($page, static function (array $node) use ($plan, $sets, $where): void {
            $action = (string) $node['action'];
            $line   = (int) ($node['line'] ?? 0);
            $part   = '{part ' . $node['name'] . ' ' . $action . '}';

            if (!isset($plan[$action]))
                {
                throw SheetError::at(
                    $line,
                    $part . ' names the action `' . $action
                        . '`, which the actions do not declare. '
                        . ($plan === [] ? 'No action is declared.' : 'The actions are: ' . implode(', ', array_keys($plan)) . '.'),
                    $where
                );
                }

            // A FORM BESIDE A ROW (M1 Part 15, P15-Q3 A) sits inside a walk
            // over a {data} set of the table its `beside` column is `one_of`,
            // and the set's rows are that table's rows, not a summary of them.
            // A form for an action with no `beside` is left as it was, inside
            // a walk or not.
            $beside = $plan[$action]['beside'] ?? null;

            if ($beside === null)
                {
                return;
                }

            $column = (string) $beside['column'];
            $table  = (string) $beside['table'];
            $within = isset($node['within']) ? (string) $node['within'] : null;

            if ($within === null)
                {
                throw SheetError::at(
                    $line,
                    $part . ' is for `' . $action . '`, which fills `' . $column . '` with the id of the `' . $table
                        . '` row its form sits beside, so it is placed inside a walk over a {data} set of `' . $table
                        . '`: {each row in <set>}' . $part . '{/each}.',
                    $where
                );
                }

            $attrs = $sets[$within] ?? [];
            $from  = (string) ($attrs['from'] ?? '');

            if ($from !== $table)
                {
                throw SheetError::at(
                    $line,
                    $part . ' sits beside a row of `' . $within . '`, which reads `' . $from . '`, and `' . $action
                        . '` fills `' . $column . '` with the id of a `' . $table . '` row. Place it in a walk over a'
                        . ' set that reads `' . $table . '`.',
                    $where
                );
                }

            foreach (SheetQuery::SUMMARY_WORDS as $word)
                {
                if (isset($attrs[$word]))
                    {
                    throw SheetError::at(
                        $line,
                        $part . ' sits beside a row of `' . $within . '`, which is a summary (`' . $word . '`), so its'
                            . ' rows are not rows of `' . $table . '` and have no id to fill `' . $column . '`.',
                        $where
                    );
                    }
                }
        });
        }

    /**
     * Every part node that names an action, wherever it sits in the tree.
     *
     * @param array<mixed> $tree
     */
    private static function walk(array $tree, \Closure $visit): void
        {
        if (($tree['kind'] ?? null) === 'part' && isset($tree['action']))
            {
            $visit($tree);

            return;
            }

        foreach ($tree as $value)
            {
            if (is_array($value))
                {
                self::walk($value, $visit);
                }
            }
        }

    /**
     * One {action}, against the tables and the site's names.
     *
     * @param  array<string,mixed>                $block
     * @param  array<string,array<string,mixed>>  $tables
     * @param  array{allow:array<int,string>,log:array<int,string>} $names
     * @return array<string,mixed>
     */
    private static function action(array $block, array $tables, array $names, string $where): array
        {
        $attrs = (array) $block['attrs'];
        $name  = (string) $block['name'];
        $line  = (int) $block['line'];
        $table = (string) $attrs['table'];
        $what  = 'The action `' . $name . '`';

        if (!isset($tables[$table]))
            {
            throw SheetError::at(
                $line,
                $what . ' changes `' . $table . '`, and install.cbs declares no table of that name. It declares: '
                    . ($tables === [] ? 'none' : implode(', ', array_keys($tables))) . '.',
                $where
            );
            }

        $columns = $tables[$table]['columns'];
        $fields  = [];

        foreach ((array) ($attrs['fields'] ?? []) as $column)
            {
            // A SITE'S OWN COLUMN IS NEVER WRITTEN BY A SHEET (1.6.0): said
            // apart, before "not a column", since install.cbs cannot declare it.
            SheetInstaller::siteColumn((string) $column, $what . ' names `' . $column . '` in `fields`.', $line, $where);

            if (!isset($columns[$column]))
                {
                throw SheetError::at(
                    $line,
                    $what . ' names `' . $column . '` in `fields`, which is not a column of `' . $table . '`. It has: '
                        . implode(', ', array_keys($columns)) . '.',
                    $where
                );
                }

            $type = (string) $columns[$column]['type'];
            $spec = SheetRegistry::typeSpec($type);

            $fields[$column] = [
                'type'   => $type,
                'length' => $columns[$column]['size'] ?? null,
                'number' => (bool) ($spec['number'] ?? false),
                'rules'  => [],
            ];
            }

        $rows = $attrs['rows'] ?? null;

        // `rows own` NEEDS ROWS THAT RECORD THEIR OWNER (P8-Q2 A), or no row
        // could ever be the person's and the action could never run. Refused
        // at upload rather than found out at the first save.
        if ($rows === 'own' && empty($tables[$table]['owned']))
            {
            throw SheetError::at(
                $line,
                $what . ' says `rows own`, and `' . $table . '` is not marked `owned` in install.cbs, so its rows'
                    . ' record no owner. Add `owned` to {table ' . $table . '}, or say `rows any`.',
                $where
            );
            }

        // `with` (M1 Part 11, P9-Q4 A): a column of the table, and a page
        // value on the site's list. The parser has already refused a column
        // in both `fields` and `with`, and `with` on a remove.
        $with = [];

        foreach ((array) ($attrs['with'] ?? []) as $column => $path)
            {
            SheetInstaller::siteColumn((string) $column, $what . ' fills `' . $column . '` from the page.', $line, $where);

            if (!isset($columns[$column]))
                {
                throw SheetError::at(
                    $line,
                    $what . ' fills `' . $column . '` from the page, and `' . $table . '` has no such column. It has: '
                        . implode(', ', array_keys($columns)) . '.',
                    $where
                );
                }

            if (!in_array($path, $names['with'], true))
                {
                throw SheetError::at(
                    $line,
                    $what . ' fills `' . $column . '` from `' . $path . '`, which is not on the site\'s list of page values for'
                        . ' these sheets. ' . ($names['with'] === []
                            ? 'That list is empty.'
                            : 'The list: ' . implode(', ', $names['with']) . '.'),
                    $where
                );
                }

            $with[(string) $column] = (string) $path;
            }

        // `beside` (M1 Part 15): a column of the table; its `one_of` is
        // checked in all(), where the {field} rules are open.
        if (isset($attrs['beside']))
            {
            SheetInstaller::siteColumn((string) $attrs['beside'], $what . ' fills `' . $attrs['beside']
                . '` from the row its form sits beside.', $line, $where);
            }

        if (isset($attrs['beside']) && !isset($columns[$attrs['beside']]))
            {
            throw SheetError::at(
                $line,
                $what . ' fills `' . $attrs['beside'] . '` from the row its form sits beside, and `' . $table
                    . '` has no such column. It has: ' . implode(', ', array_keys($columns)) . '.',
                $where
            );
            }

        foreach (['allow' => 'permission', 'log' => 'log entry'] as $key => $noun)
            {
            if (!isset($attrs[$key]))
                {
                continue;
                }

            if (!in_array($attrs[$key], $names[$key], true))
                {
                throw SheetError::at(
                    $line,
                    $what . ' names the ' . $noun . ' `' . $attrs[$key] . '`, which is not on the site\'s list for these sheets. '
                        . ($names[$key] === []
                            ? 'That list is empty.'
                            : 'The list: ' . implode(', ', $names[$key]) . '.'),
                    $where
                );
                }
            }

        return [
            'name'   => $name,
            'kind'   => (string) $attrs['kind'],
            'table'  => $table,
            'line'   => $line,
            'allow'  => (string) $attrs['allow'],
            'rows'   => $rows === null ? null : (string) $rows,
            'log'    => isset($attrs['log']) ? (string) $attrs['log'] : null,
            'fields' => $fields,
            'with'   => $with,
            'words'  => (array) ($attrs['words'] ?? []),
        ];
        }

    /**
     * One {field}, against its column's type and length.
     *
     * @param  array<string,mixed>               $block
     * @param  array<string,array<string,mixed>> $tables
     * @return array<string,mixed> its rules, checked
     */
    private static function field(array $block, array $tables, string $where): array
        {
        $table  = (string) $block['table'];
        $column = (string) $block['column'];
        $line   = (int) $block['line'];
        $rules  = (array) $block['rules'];
        $what   = 'The rules for `' . $table . '.' . $column . '`';

        if (!isset($tables[$table]))
            {
            throw SheetError::at(
                $line,
                $what . ' name a table install.cbs does not declare. It declares: '
                    . ($tables === [] ? 'none' : implode(', ', array_keys($tables))) . '.',
                $where
            );
            }

        $columns = $tables[$table]['columns'];

        SheetInstaller::siteColumn($column, $what . ' name a column no form fills.', $line, $where);

        if (!isset($columns[$column]))
            {
            throw SheetError::at(
                $line,
                $what . ' name a column `' . $table . '` does not have. It has: '
                    . implode(', ', array_keys($columns)) . '.',
                $where
            );
            }

        $type   = (string) $columns[$column]['type'];
        $spec   = SheetRegistry::typeSpec($type);
        $number = (bool) ($spec['number'] ?? false);
        $size   = $columns[$column]['size'] ?? null;

        // A RULE THE TYPE CANNOT TAKE is refused by the registered type's own
        // facts, so the engine names no type: a number type compares by value,
        // any other by its characters.
        foreach (['between' => true, 'length' => false, 'choices' => false] as $rule => $needsNumber)
            {
            if (isset($rules[$rule]) && $number !== $needsNumber)
                {
                throw SheetError::at(
                    $line,
                    $what . ' give `' . $rule . '`, and `' . $column . '` is ' . $type . ', which '
                        . ($needsNumber ? 'is not a number type' : 'is a number type')
                        . '. `between` is for number columns; `length` and `choices` for the others.',
                    $where
                );
                }
            }

        // `one_of` STANDS ON A ROW TYPE (M1 Part 11, P9-Q11 A), not on a number
        // type as in 1.2.0: a row's number is not a quantity, so summing or
        // comparing it means nothing, and a site marks which of its types holds
        // one. The list of such types goes in the message.
        if (isset($rules['one_of']) && empty($spec['row']))
            {
            $rows = array_values(array_filter(SheetRegistry::typeNames(), static function (string $name): bool {
                return !empty(SheetRegistry::typeSpec($name)['row']);
            }));

            throw SheetError::at(
                $line,
                $what . ' give `one_of`, and `' . $column . '` is ' . $type . ', which the site does not mark as a row of'
                    . ' this plugin\'s tables. ' . ($rows === []
                        ? 'This site marks none, so `one_of` cannot be used here.'
                        : '`one_of` stands on a column of type ' . implode(' or ', $rows) . '.'),
                $where
            );
            }

        if ($size !== null && isset($rules['length']) && $rules['length'][1] > $size)
            {
            throw SheetError::at(
                $line,
                $what . ' allow up to ' . $rules['length'][1] . ' characters, and the column holds '
                    . $size . ' (' . $type . ' ' . $size . '). Lower the most to ' . $size . ' or less.',
                $where
            );
            }

        if ($size !== null && isset($rules['choices']))
            {
            foreach ($rules['choices'] as $choice)
                {
                if (self::characters((string) $choice) > $size)
                    {
                    throw SheetError::at(
                        $line,
                        $what . ' offer "' . $choice . '", which is longer than the column holds ('
                            . $type . ' ' . $size . ').',
                        $where
                    );
                    }
                }
            }

        if (isset($rules['one_of']) && !isset($tables[$rules['one_of']]))
            {
            throw SheetError::at(
                $line,
                $what . ' say `one_of ' . $rules['one_of'] . '`, and install.cbs declares no table of that name. It declares: '
                    . implode(', ', array_keys($tables)) . '.',
                $where
            );
            }

        // `matching` (M1 Part 11, P9-Q8 A): the chosen row's column equals this
        // row's, so both tables have it, and as one type, or the two could
        // never be equal in the way the site compares them.
        if (isset($rules['matching']))
            {
            $match  = (string) $rules['matching'];
            $other  = (string) $rules['one_of'];
            $says   = $what . ' say `one_of ' . $other . ' matching ' . $match . '`';
            $theirs = $tables[$other]['columns'];

            SheetInstaller::siteColumn($match, $says . '.', $line, $where);

            foreach ([$table => $columns, $other => $theirs] as $name => $has)
                {
                if (!isset($has[$match]))
                    {
                    throw SheetError::at(
                        $line,
                        $says . ', and `' . $name . '` has no column `' . $match . '`. It has: '
                            . implode(', ', array_keys($has)) . '.',
                        $where
                    );
                    }
                }

            if ($columns[$match]['type'] !== $theirs[$match]['type'])
                {
                throw SheetError::at(
                    $line,
                    $says . ', and `' . $table . '.' . $match . '` is ' . $columns[$match]['type'] . ' while `' . $other . '.'
                        . $match . '` is ' . $theirs[$match]['type'] . '. The two are compared, so they are one type.',
                    $where
                );
                }
            }

        return $rules;
        }

    /**
     * The site's names, checked for shape: a fault here is the site's.
     *
     * @param  array<string,mixed> $names
     * @return array{allow:array<int,string>,log:array<int,string>,with:array<int,string>}
     */
    private static function names(array $names): array
        {
        // `with` IS OPTIONAL AND EMPTY WHEN LEFT OUT (M1 Part 11), so a site
        // written for 1.2.0 is unchanged and refuses every `with`.
        $names += ['with' => []];

        foreach (['allow', 'log', 'with'] as $key)
            {
            if (!array_key_exists($key, $names) || !is_array($names[$key]))
                {
                throw new \InvalidArgumentException('SheetActions::plan() takes the names these sheets may use as'
                    . " ['allow' => [...], 'log' => [...]], and `" . $key . '` is missing or not a list.'
                    . ' An empty list is allowed; it refuses every action that names one.');
                }

            foreach ($names[$key] as $name)
                {
                if (!is_string($name))
                    {
                    throw new \InvalidArgumentException('SheetActions::plan() was given a `' . $key
                        . '` name that is not a string.');
                    }
                }
            }

        $extra = array_diff(array_keys($names), ['allow', 'log', 'with']);

        if ($extra !== [])
            {
            throw new \InvalidArgumentException('SheetActions::plan() takes only allow, log and with names, not: '
                . implode(', ', $extra) . '.');
            }

        return [
            'allow' => array_values($names['allow']),
            'log'   => array_values($names['log']),
            'with'  => array_values($names['with']),
        ];
        }

    /** Characters, not bytes, without needing mbstring. */
    private static function characters(string $text): int
        {
        $count = preg_match_all('/./su', $text);

        return $count === false ? strlen($text) : $count;
        }
    }
