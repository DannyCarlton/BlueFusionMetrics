<?php
/**
 * CodeBase Engine — one token of a sheet.
 *
 * Deliberately dumb. It knows what it is and which line it came from, and
 * nothing about sheets: the lexer does not know what a slot is, what `data`
 * means, or that `chapter.summary` is one idea rather than three tokens. That
 * is the parser's business, and keeping the split clean is what lets the
 * grammar change without the lexer being touched.
 *
 * KINDS
 *   text                  literal content between tags — markup and words
 *   open close            { and }
 *   slash                 / , which only means anything straight after {
 *   name                  bare word: data, from, if, verse, entry
 *   hname                 a bare word joined by hyphens: scofield-notes (1.7.0;
 *                         accepted only as the plugin half of a {data}'s
 *                         `from <plugin>.<table>`, refused everywhere else)
 *   var                   $book, $verse — the $ is stripped, value is the name
 *   string                a quoted value, escapes already resolved
 *   number                digits
 *   op                    = != < <= > >=
 *   dot comma pipe colon lbracket rbracket lparen rparen
 *   eof                   always last, so the parser never checks for the end
 */

declare(strict_types=1);

namespace CodeBaseEngine;

final class SheetToken
    {
    public string $kind;
    public string $value;
    public int $line;

    /**
     * @param string $kind  one of the kinds listed at the top of this file
     * @param string $value the token's text, already unescaped for strings and
     *                      already stripped of the $ for vars
     * @param int    $line  where the TOKEN begins, not where its content does
     */
    public function __construct(string $kind, string $value, int $line)
        {
        $this->kind  = $kind;
        $this->value = $value;
        $this->line  = $line;
        }

    /**
     * Is this the token the parser is looking for?
     *
     * The value is optional because most checks are about kind alone - a name,
     * a string, a close brace. Passing one narrows it to a specific keyword,
     * which is how `{if` is told from `{each`, and saves the parser reaching
     * into ->value and comparing by hand at every branch.
     */
    public function is(string $kind, ?string $value = null): bool
        {
        return $this->kind === $kind && ($value === null || $this->value === $value);
        }

    /**
     * How to name this token in a message a plugin author reads.
     *
     * Text is never quoted back at them — a run of markup in an error message
     * is noise, and the line number already says where it is.
     */
    public function describe(): string
        {
        switch ($this->kind)
            {
            case 'eof':
                return 'the end of the sheet';
            case 'text':
                return 'text';
            case 'var':
                return '`$' . $this->value . '`';
            case 'string':
                return 'a quoted value';
            default:
                return '`' . $this->value . '`';
            }
        }
    }
