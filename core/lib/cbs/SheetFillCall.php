<?php
/**
 * CodeBase Engine — what a column type's fill converter is told while a
 * {load} runs.
 *
 * CBE1 Part 6 (L830, 2026-10-27; CBE1-Q-P3 A, agreed with CR2075 the same
 * morning). A host may register a column type with a `fill` converter,
 * fn(string $value, array $load, SheetFillCall $call), which turns each value
 * a {load} puts in a column of that type into the value stored: phpBible's
 * `book` turns a book name into its number. The first two arguments are the
 * value and the {load} it came from (file, into, columns, skip, and the
 * column being filled). This is the rest, and it holds two things.
 *
 * ---------------------------------------------------------------------------
 * owner() — WHOSE {load} THIS IS
 * ---------------------------------------------------------------------------
 * The plugin or module the sheet belongs to, as the installer was given it.
 * A converter that keeps what it reads keeps it per owner: two plugins may
 * ship two different files of the same name.
 *
 * ---------------------------------------------------------------------------
 * file() — THE ONE WAY A CONVERTER READS A FILE
 * ---------------------------------------------------------------------------
 * A converter often needs a table of its own (phpBible's book-name aliases).
 * It asks for it here by a path inside the owner's folder, and the ENGINE
 * opens it: the same checks every {load} file gets (no absolute path, no
 * `..`, no stream such as phar:// or php://, realpath inside the owner's
 * folder, the size and row limits) and the same reading (tab-separated,
 * blank lines skipped, a CRLF line's \r dropped). So the engine stays the
 * only reader of a sheet's data files, and a host never opens a path a
 * sheet chose. A fault here is thrown as the author's, and the installer
 * names the {load} it came from.
 *
 * Each file is read once per call object and kept for its other values.
 * The installer makes one object per {load} for the check it runs before any
 * step, and one more while it inserts.
 *
 * A FINAL CLASS RATHER THAN MORE CLOSURE ARGUMENTS, for the reason
 * SheetFilterCall is one: a member added later breaks no host's converter.
 */

declare(strict_types=1);

namespace CodeBaseEngine;

final class SheetFillCall
    {
    private string $owner;

    /** @var Closure(string):array<int,array<int,string>> the installer's own opener */
    private \Closure $opener;

    /** @var array<string,array<int,array<int,string>>> path as asked => its rows */
    private array $files = [];

    /**
     * Made by the installer for each {load}. A host never makes one.
     *
     * @param Closure(string):array<int,array<int,string>> $opener
     */
    public function __construct(string $owner, \Closure $opener)
        {
        $this->owner  = $owner;
        $this->opener = $opener;
        }

    /** The plugin or module whose {load} is running. */
    public function owner(): string
        {
        return $this->owner;
        }

    /**
     * A file the owner ships, as rows of tab-separated fields.
     *
     * @param  string $relative a path inside the owner's folder: "books.tsv"
     * @return array<int,array<int,string>> rows in file order, each a list of fields
     * @throws RuntimeException when the file is missing, outside the folder, a stream, or over a limit
     */
    public function file(string $relative): array
        {
        if (!array_key_exists($relative, $this->files))
            {
            $this->files[$relative] = ($this->opener)($relative);
            }

        return $this->files[$relative];
        }
    }
