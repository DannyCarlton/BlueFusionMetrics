<?php
/**
 * CodeBase Engine — the engine's version, in one place.
 *
 * CBE1 Part 4 (L830, 2026-10-27; CBE1-BUILDPLAN.md step 16). 1.0.0 and the
 * PHP security dates: CBE1 Part 11 (2026-10-28, step 45; CBE1-Q-P5 A).
 *
 * MAJOR.MINOR.PATCH, read this way for the engine:
 *
 *   MAJOR  a site must change its own code to keep working: a SheetHost or
 *          SheetRegistry method removed or changed, a word a sheet uses
 *          removed, the PHP floor raised (7.4 to anything higher is 2.0.0)
 *   MINOR  something new a site may use, nothing it uses taken away; a RULES
 *          bump (a saved tree is read again once) is at least MINOR
 *   PATCH  a fault fixed, nothing new to use; a date added to or corrected
 *          in PHP_FIXES_END
 *
 * Numbered from 0.9.0 (CBE1 Part 4); 1.0.0 is the first release; 1.1.0 (M1
 * Part 7, 2026-10-28) adds summary words and number filters; 1.2.0 (M1
 * Part 8, 2026-10-28) adds declared actions ({action}, {field}, `owned`,
 * SheetActions and a part that takes an action); 1.3.0 (M1 Part 11,
 * 2026-11-02) adds reactions ({on <event>}), {cleanup}, `with` in
 * {action}, `one_of ... matching` and a type's `row` option, on which
 * `one_of` now stands (no site used `one_of` on 1.2.0: BlueFusionMetrics
 * refused it at upload, phpBible declares no actions); 1.4.0 (M1 Part 12,
 * 2026-11-03) adds a site's own words in {action} and {field}
 * (SheetRegistry::word()), read for their shape and handed to the site,
 * which alone says what they mean; 1.5.0 (M1 Part 15, 2026-11-06) adds a
 * site's own behavior verbs (SheetRegistry::behavior(),
 * SheetWalker::behaviors()) and a form beside its {data} row (`beside` in
 * {action}, a part's `within`, and the walked row as a sixth argument to a
 * part that takes an action); 1.6.0 (M1 Part 16, 2026-11-09) adds a
 * site's own columns (SheetRegistry::siteColumn()): readable in a {data},
 * never written by a sheet; 1.7.0 (BlueFusionMetrics M2 Part 1, 2026-11-14)
 * adds a {data} reading a table of another plugin, `from <plugin>.<table>`
 * (a hyphen allowed in the plugin half), where the host allows it through
 * the optional SheetHostReads (mayRead(), columnsOf()); a host that does not
 * implement it refuses every such name, so no host must change; 1.7.1
 * (BlueFusionMetrics M2 Part 3 step 3g, 2026-11-17) fixes the loader's row
 * cache, which handed a set the shape of an earlier set with the same
 * statement and another `index`; 1.7.2 (BlueFusionMetrics M2 Part 4 step
 * 4a, 2026-11-18) has `set[key]` find nothing for an empty key, a yes/no
 * or a fraction, quietly (PHP 8.5 deprecates a null array key); 1.8.0
 * (BlueFusionMetrics M2 Part 4 step 4c, 2026-11-19) lets a reaction fill a
 * column from a column of the row its event is about,
 * `with <column> = $event.row.<column>`, where one table's actions in the
 * same sheets log the event (the plan carries `row.<column>`); 1.9.0
 * (BlueFusionMetrics M2 Part 7, 2026-11-23) lets a {data} be indexed by
 * two columns, `index pupil, lesson`, read one row at a time as
 * `set[a, b]` (the plan's `index` a list of two only then); 1.10.0
 * (BlueFusionMetrics M2 Part 7, 2026-11-23) lets a page kind registered
 * `page` write a table in its own sheet (`table`, `caption`, `thead`,
 * `tbody`, `tr`, `th`, `td`; RULES unchanged, the parser refuses less;
 * stored markup and slots keep what they kept); 1.11.0 (phpBible G4 7c,
 * 2026-12-07) lets a page fire slots ({slot <name>}); 1.12.0 (phpBible G2,
 * 2026-12-07) adds range anchors (`anchor from ... to ...` in {data});
 * 1.13.0 (BlueFusionMetrics E2 decision 17, 2026-12-08) walks a set
 * indexed by two columns by its first key, `{each r in set[<a>]}`. Before
 * 0.9.0 there were no numbers; CHANGELOG.md groups those entries under
 * "Before version numbers".
 *
 * RULES (SheetRegistry) is a different number with a different job: it
 * changes when the parser refuses more, so saved trees are read again.
 * VERSION changes with every release, whatever changed.
 *
 * tools/copy-in.php reads VERSION and PHP_FIXES_END from this file AS TEXT
 * (it never runs engine code). So VERSION stays a single-quoted literal on a
 * line of its own, and each PHP_FIXES_END entry stays on a line of its own,
 * exactly in the form below.
 */

declare(strict_types=1);

namespace CodeBaseEngine;

final class SheetVersion
    {
    /** The engine's version. */
    public const VERSION = '1.13.0';

    /**
     * The last day php.net fixes security faults in each PHP the engine
     * supports (php.net/supported-versions.php and its end-of-life table,
     * read 2026-10-28). On a PHP past its date the engine still runs
     * correctly, and the site is not secure: no engine can fix PHP itself.
     * A PHP newer than this table is taken to be supported.
     */
    public const PHP_FIXES_END = [
        '7.4' => '2022-11-28',
        '8.0' => '2023-11-26',
        '8.1' => '2025-12-31',
        '8.2' => '2026-12-31',
        '8.3' => '2027-12-31',
        '8.4' => '2028-12-31',
        '8.5' => '2029-12-31',
    ];

    /**
     * Whether this engine is at least $version (MAJOR.MINOR.PATCH), for a
     * site that needs a word or method added in a later release.
     */
    public static function atLeast(string $version): bool
        {
        if (preg_match('/\A\d{1,4}\.\d{1,4}\.\d{1,4}\z/', $version) !== 1)
            {
            throw new \InvalidArgumentException(
                'SheetVersion::atLeast() takes MAJOR.MINOR.PATCH, such as 1.0.0; it was given '
                . var_export(substr($version, 0, 40), true) . '.');
            }

        return version_compare(self::VERSION, $version, '>=');
        }

    /**
     * The date php.net's security fixes ended for a PHP, when that date is
     * before $today; null while the PHP still gets fixes, and for a PHP the
     * table does not list.
     *
     * $php is MAJOR.MINOR ('8.1'); null means the PHP running now. $today is
     * YYYY-MM-DD; null means today's date in UTC. Both are there so a site's
     * install page, or a check, can ask about another PHP or another day.
     */
    public static function phpFixesEnded(?string $php = null, ?string $today = null): ?string
        {
        $php   = $php ?? PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $today = $today ?? gmdate('Y-m-d');

        if (preg_match('/\A\d{1,2}\.\d{1,2}\z/', $php) !== 1
            || preg_match('/\A\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])\z/', $today) !== 1)
            {
            throw new \InvalidArgumentException(
                'SheetVersion::phpFixesEnded() takes a PHP as MAJOR.MINOR, such as 8.1, and a date as YYYY-MM-DD;'
                . ' it was given ' . var_export(substr($php, 0, 20), true) . ' and '
                . var_export(substr($today, 0, 20), true) . '.');
            }

        $end = self::PHP_FIXES_END[$php] ?? null;

        return $end !== null && strcmp($today, $end) > 0 ? $end : null;
        }
    }
