<?php
/**
 * CodeBase Engine — what the installer asks of the site it installs into.
 *
 * ---------------------------------------------------------------------------
 * AN OBJECT FROM THE SITE, NOT TWO GLOBAL CLASSES
 * ---------------------------------------------------------------------------
 * Decided 2026-10-27, CBE1-Q-P4 A; built in CBE1 Part 8 step 40b (L830,
 * 2026-10-28). Until then SheetInstaller::run() and status() called two
 * classes in the global namespace, Plugins (eight calls) and Db (three), so
 * every site that installed through them had to define both, with those
 * names and those methods. Now the site hands run() and status() one object
 * implementing this interface, and engine/ calls no global class that is not
 * PHP's own (3090 G holds it).
 *
 * WHY AN INTERFACE, as for SheetHost: PHP refuses to load a class that leaves
 * a method out, so none can be forgotten.
 *
 * WHY NOT MORE SheetHost METHODS: SheetHost is what drawing needs, on every
 * request; this is what installing needs, on the few requests an
 * administrator makes. A site that never installs through run() never
 * implements it.
 *
 * $owner is the owner, as everywhere: the name the site gave SheetLoader for
 * the sheet, and the name SheetHost::table() and scope() are given. $name is
 * a table name exactly as the install sheet wrote it after `{table`.
 *
 * ---------------------------------------------------------------------------
 * SIX METHODS, AND ADDING ONE IS A HOST CHANGE
 * ---------------------------------------------------------------------------
 * Every site that installs through run() implements every one. A CHANGELOG
 * entry that adds a method here says "host change required" and names it.
 */

declare(strict_types=1);

namespace CodeBaseEngine;

interface SheetStore
    {
    /**
     * Make the real table for (owner, name) if it is not there, with
     * $columns between the parentheses of its CREATE TABLE, and record it at
     * version 1.
     *
     * $columns comes from SheetInstaller::plan(): every name in it has been
     * through SheetQuery::identifier(). The storage engine, character set and
     * collation are the site's choice. A table that is already there is left
     * as it is (a numbered step changes it, never this).
     */
    public function createTable(string $owner, string $name, string $columns): void;

    /**
     * The real name of the table for (owner, name).
     *
     * Letters, digits and _ only: the engine puts it through
     * SheetQuery::identifier() before any statement, and a name that fails
     * stops the step before the connection is asked for. It should be the
     * name SheetHost::table() gives for the same pair, or sheets read a
     * different table from the one installed.
     */
    public function table(string $owner, string $name): string;

    /** The version recorded for the table; 0 when none is. */
    public function schemaVersion(string $owner, string $name): int;

    /**
     * Record the table's version. Called only after the step's ALTER TABLE
     * has succeeded, so a table is never marked as a version it did not reach.
     */
    public function setSchemaVersion(string $owner, string $name, int $version): void;

    /**
     * The owner's own folder: where its install sheet's {load} files are.
     *
     * The engine joins a file's path to it and takes the real path of both,
     * and refuses a file whose real path is not inside this folder's, so a
     * link out of the folder is refused whatever the path says. An empty
     * answer is the site's fault and nothing is read.
     */
    public function folder(string $owner): string;

    /**
     * The database connection the installer's statements run on.
     *
     * In exception mode: the engine checks every time it takes it
     * (SheetInstaller::requireExceptions()) and runs nothing on one that does
     * not throw.
     */
    public function pdo(): \PDO;
    }
