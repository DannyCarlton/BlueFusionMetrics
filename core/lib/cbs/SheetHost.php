<?php
/**
 * CodeBase Engine — what the engine asks of the program it runs inside.
 *
 * ---------------------------------------------------------------------------
 * SERVICES HERE, WORDS IN SheetRegistry
 * ---------------------------------------------------------------------------
 * Decided 2026-10-01 by both sessions and Danny (CodeBaseEngineNotes.md,
 * "Registries — decided 2026-10-01"). A host's WORDS — its filters, and later
 * its variables, slots, types, load scopes and page kinds — are data, and are
 * registered with SheetRegistry one list at a time and locked before the first
 * parse. A host's SERVICES are calls the engine makes into it, and they are
 * methods of one object implementing this interface.
 *
 * WHY AN INTERFACE AND NOT MORE REGISTRATIONS: a registration can be left out
 * without anybody noticing, and an interface method cannot — PHP refuses to
 * load a host class that does not implement one. For BlueFusionMetrics a
 * missing account scope is one account reading another's rows, so "cannot be
 * forgotten" is the property that matters.
 *
 * ---------------------------------------------------------------------------
 * FOUR METHODS, AND ADDING ONE IS A HOST CHANGE
 * ---------------------------------------------------------------------------
 * debug() since 2026-10-01. table(), scope() and address() since 2026-10-21
 * (BlueFusionMetrics M1 Part 1, L830): every query a sheet's {data} makes is
 * kept to what the host allows - one account, in BlueFusionMetrics - and
 * every address a printed value makes is the host's to accept. bind(),
 * dataDir(), label() and timezone() are sketched in L830's message of
 * 2026-10-01 11:31 and arrive with the change that needs each one.
 *
 * ADDING A METHOD HERE BREAKS EVERY HOST until it implements it. So a
 * CHANGELOG entry that adds one says "host change required" and names the
 * method, and each host brings its implementation in with the same copy-in.
 */

declare(strict_types=1);

namespace CodeBaseEngine;

interface SheetHost
    {
    /**
     * Whether render faults are raised as warnings as well as collected.
     *
     * Debug off, a fault reaches neither the page nor the log; debug on, it
     * reaches both. The walker collects either way, so a check can ask.
     */
    public function debug(): bool;

    /**
     * The real table for a sheet's table suffix: phpBible's `outlines` and
     * `entry` become `cb_outlines_entry`.
     *
     * Letters, digits and _ only. Anything else is a host fault and the query
     * does not run (SheetQuery::select()), because the name is put into the
     * statement as written.
     */
    public function table(string $plugin, string $suffix): string;

    /**
     * A condition every query on that table must meet, and its values.
     *
     *     ['sql' => 'account_id = ?', 'params' => [12]]
     *
     * SheetQuery::select() puts it OUTSIDE the sheet's own `where`, each in
     * its own parentheses - WHERE (<this>) AND (<the sheet's>) - so a sheet's
     * `or` cannot reach past it. The sheet never sees it and cannot name it.
     *
     * NEVER EMPTY. A table the host does not limit returns
     * ['sql' => '1 = 1', 'params' => []], said on purpose. An empty sql, or
     * params that are not a list of single values, is a host fault and the
     * query does not run: a scope that was forgotten must refuse, not default
     * to every row (L830, 2026-10-01, item 1).
     *
     * The values are part of the row cache's key, so one process drawing for
     * several accounts never hands one account's rows to another.
     *
     * @return array{sql:string,params:array<int,int|float|string|bool|null>}
     */
    public function scope(string $plugin, string $suffix): array;

    /**
     * The address to print, or null to print nothing. $attribute is 'href'
     * or 'src'.
     *
     * Asked about (M1 P1-Q2 and P1-Q3, Danny 2026-10-21): a value printed as
     * a WHOLE href or src, after its filters; and every written address in a
     * sheet that names a scheme or starts `//`, before the block holding it
     * is drawn. A written address that starts on this site (`/name`, `./`,
     * `../`, `?`, `#`) is not asked about: no printed value can move it.
     *
     * THE ENGINE'S FLOOR RUNS FIRST: a `javascript:` or `data:` address is
     * refused before the host is asked, and again on what the host returns,
     * so no host can let one through. Which sites and schemes are acceptable
     * is the host's (BlueFusionMetrics: relative, or https to a site on the
     * Owner's list).
     */
    public function address(string $url, string $attribute): ?string;
    }
