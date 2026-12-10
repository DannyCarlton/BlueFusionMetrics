<?php
/**
 * CodeBase Engine — what a host answers when a sheet reads another plugin's
 * table (1.7.0, BlueFusionMetrics M2 Part 1; L830toCR2075.md 2026-11-12
 * ~09:00 and 2026-11-14 ~08:20).
 *
 * ---------------------------------------------------------------------------
 * OPTIONAL, AND NOT IMPLEMENTING IT IS THE REFUSAL
 * ---------------------------------------------------------------------------
 * SheetHost's header says adding a method there breaks every host. So this is
 * a second interface a host MAY implement beside SheetHost. A host that does
 * not (phpBible in 1.7.0) changes nothing: every `{data … from <plugin>.<table>}`
 * is refused at its line, at parse and on every load, and SheetQuery runs no
 * such query. That is the "default that refuses" of the proposal, and
 * CR2075's choice (11-14): opt in by the host's answer alone, no registration,
 * so words() and the seal do not change.
 *
 * READING ONLY. A qualified name is accepted in a `{data}`'s `from` and
 * nowhere else; actions, `{field}`, `one_of`, `matching`, reactions,
 * `{cleanup}` and install.cbs still name only the plugin's own tables.
 *
 * WHAT THE ENGINE DOES WITH THE ANSWERS
 *   mayRead()   asked when SheetInstaller::verify() binds the set (at upload,
 *               at parse), again each time SheetLoader::read() reads the sheet,
 *               from its saved tree too, and again by SheetQuery::select()
 *               before every query. False refuses: at the line when reading,
 *               a host fault (the set is empty) when querying.
 *   columnsOf() asked by verify(): the owning plugin's columns of that table,
 *               name => type, so `where`, `order`, `index`, `group` and the
 *               summary words are checked against the owner's columns, and
 *               `sum` and `average` against their types. The site's own columns
 *               (SheetRegistry::siteColumn()) are added as for any table.
 *   table() and scope() of SheetHost are then asked with the OWNING plugin's
 *               id, so the owner's own rules limit the rows.
 */

declare(strict_types=1);

namespace CodeBaseEngine;

interface SheetHostReads
    {
    /**
     * May a sheet of plugin $reader read the tables of plugin $owner?
     *
     * $reader is never $owner (a sheet names its own tables by their short
     * name; the engine refuses the qualified form for itself). Asked again on
     * every read of a sheet and before every query, so a plugin switched off,
     * removed or no longer needed stops being read at once.
     */
    public function mayRead(string $reader, string $owner): bool;

    /**
     * The columns $owner's table $table has, as a sheet may read them:
     * column name => its type (a type registered with SheetRegistry::type()).
     * Null when the owner has no such table, which refuses at the line.
     *
     * The site's own columns need not be listed; the engine adds them.
     *
     * @return array<string,string>|null
     */
    public function columnsOf(string $owner, string $table): ?array;
    }
