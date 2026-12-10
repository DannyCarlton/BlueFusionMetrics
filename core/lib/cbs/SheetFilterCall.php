<?php
/**
 * CodeBase Engine — what a host filter is told about the call it is part of.
 *
 * A host filter is `fn(mixed $value, mixed $arg, array $options,
 * SheetFilterCall $call): string`. The first three are the value and what the
 * sheet wrote after the filter's name. This is the rest, and it holds exactly
 * two things because exactly two were needed to move |linkrefs out of the
 * engine without changing a byte it prints.
 *
 * ---------------------------------------------------------------------------
 * markup() — WHETHER THE VALUE ARRIVING IS ALREADY MARKUP
 * ---------------------------------------------------------------------------
 * `{note.text|sanitize|linkrefs}` is the Scofield case. After |sanitize the
 * value is markup that has been made safe, and |linkrefs must then read the
 * text between the tags, leave the tags alone and not escape the text again.
 * Plain prose it escapes as it goes. A filter that cannot tell the two apart
 * gets one of them wrong.
 *
 * ---------------------------------------------------------------------------
 * report() — A FAULT THAT DOES NOT REFUSE THE VALUE
 * ---------------------------------------------------------------------------
 * A host filter refuses a value by THROWING: the walker reports the message
 * and prints nothing (condition c, L830 2026-10-01). But |linkrefs meets a
 * second kind of fault — "Genesis 99:1" in a note reads like a reference and
 * is not one — where the right outcome is to leave the words on the page AND
 * say so. That needs a way to report without throwing, and this is it.
 *
 * L830 suggested no reporting API at all, so that there would be one path
 * and not two. This keeps that property where it matters: report() goes
 * through the walker's own report(), so dedup, the sheet and line prefix, and
 * the debug switch are the same for both.
 */

declare(strict_types=1);

namespace CodeBaseEngine;

final class SheetFilterCall
    {
    /**
     * Private, read through markup(), so a filter cannot change it (CBE1 Part
     * 2, 2026-10-26). It was a promoted `public readonly` property, which
     * PHP 7.4 does not have. `$call->markup` from outside is refused by PHP
     * since CBE1 Part 7, which removed the __get() that kept it readable
     * while the two hosts switched to markup().
     */
    private bool $markup;

    /** @var Closure(string):void */
    private \Closure $reporter;

    /**
     * Made by the walker for each call. A host never makes one.
     *
     * @param Closure(string):void $reporter
     */
    public function __construct(bool $markup, \Closure $reporter)
        {
        $this->markup   = $markup;
        $this->reporter = $reporter;
        }

    /** Whether the value arriving is already markup (made safe by |sanitize or a markup filter). */
    public function markup(): bool
        {
        return $this->markup;
        }

    /** Report a fault about the data, and carry on. The walker adds the sheet and line. */
    public function report(string $message): void
        {
        ($this->reporter)($message);
        }
    }
