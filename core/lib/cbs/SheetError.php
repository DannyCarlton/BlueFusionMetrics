<?php
/**
 * CodeBase Engine — a fault in a sheet.
 *
 * Every failure in the sheet engine carries a LINE NUMBER and the name of the
 * file it came from, because the person reading it is a plugin author looking
 * at their own text and the only useful answer is "line 12, and here is what
 * is wrong with it".
 *
 * The message is written for that person, not for a log. "A { was opened here
 * and never closed" is the whole job; "unexpected T_OPEN" is not.
 *
 * A RuntimeException rather than a new hierarchy: a sheet fault is caught at
 * two places — install, where it refuses the plugin, and render, where it is
 * logged and the reader still gets the chapter — and neither needs to tell one
 * kind of sheet fault from another.
 */

declare(strict_types=1);

namespace CodeBaseEngine;

final class SheetError extends \RuntimeException
    {
    /*
     * THE LINE IS EXCEPTION'S OWN $line, set by at() (CBE1 Part 2, 2026-10-26).
     * It used to be redeclared here as `public int $line`, which PHP 7.4
     * refuses (Exception's $line is untyped there) and PHP 8.1 requires to be
     * typed. Neither form works on both, so it is not redeclared: at() sets
     * the inherited property, getLine() returns it, and __get() below keeps
     * `$error->line` readable from outside, as hosts and checks read it.
     */

    /** Which sheet, as a plugin author would name it: `outlines/plugin.cbs`. */
    public string $where = '';

    /**
     * The location goes in the MESSAGE, not only in the properties.
     *
     * Anything that catches this and prints getMessage() — an admin notice, a
     * job's output, error_log — then carries the location without having to
     * know this class exists.
     */
    public static function at(int $line, string $message, string $where = ''): self
        {
        $prefix = $where === '' ? '' : $where . ', ';

        $error = new self($prefix . 'line ' . $line . ': ' . $message);
        $error->line  = $line;
        $error->where = $where;

        return $error;
        }

    /**
     * `$error->line` from outside: the line of the sheet the fault is on (the
     * same as getLine() for an error made by at()). Exception's $line is
     * protected, so a read from outside arrives here. Read-only: a write from
     * outside still fails, as it did.
     *
     * @return mixed
     */
    public function __get(string $name)
        {
        if ($name === 'line')
            {
            return $this->line;
            }

        throw new \LogicException('SheetError has no property `' . $name . '`.');
        }

    public function __isset(string $name): bool
        {
        return $name === 'line';
        }
    }
