<?php
/**
 * CodeBase Engine — the sheet lexer.
 *
 * Text in, tokens out. Step one of six: lexer, parser, `where` grammar, markup
 * allowlist, walker, and the {table}/{load} installer blocks. The progress note
 * carries the same list; this docblock said four for a while and was wrong.
 *
 * ---------------------------------------------------------------------------
 * WHAT A SHEET IS, IN ONE LINE
 * ---------------------------------------------------------------------------
 * A `.cbs` file — a CodeBase Sheet. Declarative. Parsed to a tree and walked;
 * NO PHP IS EVER GENERATED. That is the entire security argument for the
 * format and the reason this is not Smarty, which compiles to PHP source and
 * has therefore had an injection site at every emission point for its whole
 * life. See plugin-process.md §2 and cbs-sheets.md.
 *
 * The word "script" does not belong to this format. A sheet does not execute.
 *
 * ---------------------------------------------------------------------------
 * WHEN A { OPENS A TAG, AND WHY IT IS NOT ALWAYS
 * ---------------------------------------------------------------------------
 * Only when the very next character is a letter, an underscore, `$`, `/` or
 * `*`. Anything else — a space, a digit, a quote — and the brace is ordinary
 * text.
 *
 * Without that rule a sheet could not contain a literal brace at all, and the
 * author would need an escape sequence to write one. With it, `{ 1, 2 }` in a
 * sentence is just a sentence. The cost is that `{ if a }` is text rather than
 * a tag with a space in it — which is worth stating in the guide, because it
 * fails silently: the sheet renders the tag as visible text instead of
 * refusing it.
 *
 * ---------------------------------------------------------------------------
 * THE LEXER KNOWS NOTHING ABOUT SHEETS
 * ---------------------------------------------------------------------------
 * `chapter.summary` comes out as three tokens — name, dot, name — because a
 * lexer that knew slot names would have to be edited every time a theme
 * offered a new one. `$book.id` is var, dot, name for the same reason.
 * Joining them is the parser's job, and it is the only place that knows
 * whether it is reading a slot name or a field path.
 *
 * ---------------------------------------------------------------------------
 * A } INSIDE A QUOTED VALUE DOES NOT CLOSE THE TAG
 * ---------------------------------------------------------------------------
 * `{load "a}b" into note}` is one tag. Scanning for the next `}` from the tag
 * opener would end it in the middle of a filename, and the failure would land
 * on whatever came after — a long way from the quote that caused it.
 *
 * ---------------------------------------------------------------------------
 * TWO STRING FORMS, AND {" IS ONLY A STRING INSIDE A TAG
 * ---------------------------------------------------------------------------
 * `"one line"` and `{" … "}` both produce a `string` token. The parser is not
 * told which was written, because nothing downstream should behave differently
 * for a value that happened to be long.
 *
 * THE ASYMMETRY IS REAL AND WORTH READING TWICE. At the top level a `{`
 * followed by `"` is ORDINARY TEXT — opensTag() does not accept a quote, and
 * that has not changed. Inside a tag the same two characters open a multi-line
 * value. Both are right: strings only ever appear as values inside a tag, and
 * outside one an author writing `{"` in prose means the characters.
 *
 * ONLY `"}` CLOSES THE BLOCK, so a lone `"` inside needs no escape — and there
 * are no escapes at all in this form, not even `\\`. The cost is that a value
 * containing the two characters `"}` cannot be written in it. Use the one-line
 * form, which does have escapes.
 *
 * THE TRIM IS TWO CHARACTERS AND NOTHING ELSE: a newline immediately after
 * `{"` and a newline immediately before `"}` are dropped. Nothing is dedented
 * or folded, because a rule that quietly removes an author's text is worse
 * than a ragged line. IMMEDIATELY MEANS IMMEDIATELY — a trailing space after
 * `{"`, or an indented `"}`, leaves that newline in the value, and the
 * whitespace responsible is invisible in every editor. See cbs-sheets.md §2.
 *
 * ---------------------------------------------------------------------------
 * A TEXT TOKEN'S LINE IS WHERE THE TOKEN BEGINS, NOT WHERE ITS CONTENT DOES
 * ---------------------------------------------------------------------------
 * A run of text starts at the character straight after the previous `}`, which
 * is normally the newline ending that tag's own line. So in
 *
 *     {if lines[$verse]}                          line 2
 *         <span class="outline-heading">          line 3
 *
 * the text token carrying that span reports LINE 2. It holds `\n        <span…`
 * and the newline is its first character.
 *
 * That is deliberate — a token knows where it starts, and a lexer that reported
 * the first non-whitespace line would be a lexer with an opinion about content.
 * But it is a trap for what comes next: THE MARKUP CHECKER MUST COUNT NEWLINES
 * WITHIN THE TOKEN and add that to the token's line. Without it every allowlist
 * fault in a multi-line slot block is reported against the tag above it, which
 * is the exact failure — an author sent to a line that is perfectly correct —
 * that the line numbers exist to prevent.
 */

declare(strict_types=1);

namespace CodeBaseEngine;

final class SheetLexer
    {
    /**
     * Single characters that are a token all by themselves.
     *
     * A TABLE AND NOT A SWITCH, which is what let ( and ) arrive on 2026-08-28
     * as two lines rather than as an edit to the scanner. They were specified
     * from the start — cbs-sheets.md §3 lists parentheses as a `where`
     * connective and cbs-vocabulary.md §4 gives them to `{if}` too — and were
     * simply absent, because no fenced example in any guide happens to use a
     * parenthesised condition and the fence check therefore never asked.
     */
    private const PUNCTUATION = [
        '.' => 'dot',
        ',' => 'comma',
        '|' => 'pipe',
        ':' => 'colon',
        '[' => 'lbracket',
        ']' => 'rbracket',
        '(' => 'lparen',
        ')' => 'rparen',
        '/' => 'slash',
    ];

    /**
     * The largest sheet the engine reads, in bytes: 1 MiB.
     *
     * ENGINE RULE 5 (CBE1 Part 3, 2026-10-26). Several of PHP 7.4's unpatched
     * memory faults need a very large input to reach, and a sheet is the one
     * input a stranger writes. Measured 10-26: the largest real sheet is
     * phpBible's demo-sheet.cbs, 5,967 bytes; phpBible's sample for its own
     * upload limit (sample-oversize.cbs) is 256 KiB and one byte. So this is
     * 175 times the largest sheet and four times that upload limit: a site's
     * own lower limit is met first, with its own message. Checked here,
     * before anything is read, because every way a sheet reaches the engine
     * comes through tokens().
     */
    public const MAX_BYTES = 1048576;

    /**
     * @param  string $where how to name this sheet in a fault: `outlines/plugin.cbs`
     * @return array<int,SheetToken> always ending in one `eof`
     * @throws SheetError
     */
    public static function tokens(string $source, string $where = 'sheet'): array
        {
        if (strlen($source) > self::MAX_BYTES)
            {
            throw SheetError::at(
                1,
                'This sheet is ' . number_format(strlen($source)) . ' bytes, and a sheet may be at most '
                    . number_format(self::MAX_BYTES) . ' (1 MiB). Split it, or move long text into a data file'
                    . ' that a {load} fills a table from.',
                $where
            );
            }

        $source = self::normalize($source);
        $length = strlen($source);

        $tokens   = [];
        $text     = '';
        $textLine = 1;
        $line     = 1;
        $at       = 0;

        while ($at < $length)
            {
            $char = $source[$at];

            if ($char === '{' && self::opensTag($source, $at))
                {
                if ($text !== '')
                    {
                    $tokens[] = new SheetToken('text', $text, $textLine);
                    $text     = '';
                    }

                if (($source[$at + 1] ?? '') === '*')
                    {
                    self::comment($source, $at, $line, $where);
                    continue;
                    }

                self::tag($source, $at, $line, $tokens, $where);
                continue;
                }

            if ($text === '')
                {
                $textLine = $line;
                }

            $text .= $char;

            if ($char === "\n")
                {
                $line++;
                }

            $at++;
            }

        if ($text !== '')
            {
            $tokens[] = new SheetToken('text', $text, $textLine);
            }

        $tokens[] = new SheetToken('eof', '', $line);

        return $tokens;
        }

    /**
     * Line endings and the byte-order mark.
     *
     * A sheet written on Windows arrives with CRLF and one written in Notepad
     * may carry a BOM. Neither is the author's mistake and both would
     * otherwise surface as a mysterious character at the start of the first
     * token, or as line numbers that are right but text that has stray \r in
     * it. Normalized once, here, so nothing downstream has to think about it.
     */
    private static function normalize(string $source): string
        {
        if (strncmp($source, "\xEF\xBB\xBF", 3) === 0)
            {
            $source = substr($source, 3);
            }

        return str_replace(["\r\n", "\r"], "\n", $source);
        }

    private static function opensTag(string $source, int $at): bool
        {
        $next = $source[$at + 1] ?? '';

        if ($next === '*' || $next === '/' || $next === '$' || $next === '_')
            {
            return true;
            }

        return ($next >= 'a' && $next <= 'z') || ($next >= 'A' && $next <= 'Z');
        }

    /**
     * {* … *} — discarded, but its newlines are counted.
     *
     * Losing the count would put every line number after the first comment
     * wrong, which is worse than having no line numbers at all: an author
     * would go looking at the wrong line and find nothing.
     *
     * REACHED FROM BOTH SCANNERS, AND IT WAS NOT UNTIL 2026-08-28. tokens()
     * called this and tag() did not, so a comment between a tag's fields threw
     * "A { has no meaning inside a tag" — while cbs-vocabulary.md §3 listed
     * comments as BUILT and cbs-sheets.md §5.1's {behavior} example put one on
     * the end of a field line. A multi-line tag is exactly where a field wants
     * annotating, so top-level-only was the wrong half to have.
     */
    private static function comment(string $source, int &$at, int &$line, string $where): void
        {
        $end = strpos($source, '*}', $at + 2);

        if ($end === false)
            {
            throw SheetError::at(
                $line,
                'A comment was opened with {* and never closed. Comments end with *}.',
                $where
            );
            }

        $line += substr_count($source, "\n", $at, $end - $at + 2);
        $at    = $end + 2;
        }

    /**
     * Everything from { to its }.
     *
     * A tag may run over several lines — the {data} block in the worked
     * example is six — so newlines inside one are whitespace, counted and
     * skipped.
     *
     * @param array<int,SheetToken> $tokens
     */
    private static function tag(string $source, int &$at, int &$line, array &$tokens, string $where): void
        {
        $length = strlen($source);
        $opened = $line;

        $tokens[] = new SheetToken('open', '{', $line);
        $at++;

        while (true)
            {
            if ($at >= $length)
                {
                throw SheetError::at(
                    $opened,
                    'A { was opened here and never closed. Every tag ends with }.',
                    $where
                );
                }

            $char = $source[$at];

            if ($char === "\n")
                {
                $line++;
                $at++;
                continue;
                }

            if ($char === ' ' || $char === "\t")
                {
                $at++;
                continue;
                }

            if ($char === '}')
                {
                $tokens[] = new SheetToken('close', '}', $line);
                $at++;

                return;
                }

            // Two-character operators first, or `!=` lexes as `!` and fails.
            $pair = substr($source, $at, 2);

            if ($pair === '!=' || $pair === '<=' || $pair === '>=')
                {
                $tokens[] = new SheetToken('op', $pair, $line);
                $at      += 2;
                continue;
                }

            if ($char === '=' || $char === '<' || $char === '>')
                {
                $tokens[] = new SheetToken('op', $char, $line);
                $at++;
                continue;
                }

            if (isset(self::PUNCTUATION[$char]))
                {
                $tokens[] = new SheetToken(self::PUNCTUATION[$char], $char, $line);
                $at++;
                continue;
                }

            if ($char === '{' && ($source[$at + 1] ?? '') === '*')
                {
                self::comment($source, $at, $line, $where);
                continue;
                }

            if ($char === '{' && ($source[$at + 1] ?? '') === '"')
                {
                $tokens[] = self::block($source, $at, $line, $where);
                continue;
                }

            if ($char === '"')
                {
                $tokens[] = self::quoted($source, $at, $line, $where);
                continue;
                }

            if ($char === '$')
                {
                $name = self::name($source, $at + 1);

                if ($name === '')
                    {
                    throw SheetError::at(
                        $line,
                        'A $ with no name after it. A variable is written $title or $count.',
                        $where
                    );
                    }

                $tokens[] = new SheetToken('var', $name, $line);
                $at      += 1 + strlen($name);
                continue;
                }

            $name = self::name($source, $at);

            // A NAME JOINED BY HYPHENS (1.7.0): `scofield-notes`, a plugin's
            // id in `{data … from <plugin>.<table>}`. Its own kind, `hname`,
            // so every place that takes a name refuses it as before (where a
            // hyphen was "no meaning inside a tag"); only `from`'s plugin half
            // accepts it, and the parser checks its shape there (single
            // hyphens, none at the end). A hyphen anywhere else is still
            // refused below.
            if ($name !== '' && ($source[$at + strlen($name)] ?? '') === '-'
                && preg_match('/\G[A-Za-z0-9_-]+/', $source, $run, 0, $at) === 1)
                {
                $tokens[] = new SheetToken('hname', $run[0], $line);
                $at      += strlen($run[0]);
                continue;
                }

            if ($name !== '')
                {
                $tokens[] = new SheetToken('name', $name, $line);
                $at      += strlen($name);
                continue;
                }

            if ($char >= '0' && $char <= '9')
                {
                $digits = '';

                while ($at < $length && $source[$at] >= '0' && $source[$at] <= '9')
                    {
                    $digits .= $source[$at];
                    $at++;
                    }

                $tokens[] = new SheetToken('number', $digits, $line);
                continue;
                }

            throw SheetError::at(
                $line,
                'A ' . self::charAt($source, $at) . ' has no meaning inside a tag.',
                $where
            );
            }
        }

    /**
     * A double-quoted value.
     *
     * ONE QUOTE CHARACTER, not two. Single quotes are left alone so an author
     * can write an apostrophe in a sentence without thinking about it, and a
     * format with two string delimiters is a format where every example has to
     * pick one for no reason.
     *
     * ESCAPES ARE \" AND \\ AND NOTHING ELSE. No \n, no \t, no \u — a sheet
     * carries display text, and an author who wants a line break writes markup
     * rather than a control character. Anything else after a backslash is a
     * fault rather than a silent literal, because a swallowed backslash shows
     * up as missing punctuation on a live page.
     *
     * A VALUE MAY NOT CROSS A LINE, AND THE ORIGINAL REASON GIVEN HERE WAS
     * WRONG. It said an unclosed quote would eat the rest of the sheet and be
     * reported at the last line. It would not: $started is the line the quote
     * opened on, it is the line named in both faults below, and it was already
     * being tracked when that sentence was written. The rule was buying a
     * diagnostic that came free.
     *
     * It stays anyway, because it is now a choice between two forms rather
     * than a restriction. A value that wants several lines is written {" … "}
     * and lexed by block(); keeping the one-line form one line means a runaway
     * quote is caught at the end of its own line instead of somewhere below.
     */
    private static function quoted(string $source, int &$at, int &$line, string $where): SheetToken
        {
        $length  = strlen($source);
        $started = $line;
        $value   = '';

        $at++;

        while (true)
            {
            if ($at >= $length)
                {
                throw SheetError::at(
                    $started,
                    'A quoted value was opened here and never closed.',
                    $where
                );
                }

            $char = $source[$at];

            if ($char === "\n")
                {
                throw SheetError::at(
                    $started,
                    'A quoted value opened here ran to the end of the line. Close it with " first.',
                    $where
                );
                }

            if ($char === '\\')
                {
                $next = $source[$at + 1] ?? '';

                if ($next !== '"' && $next !== '\\')
                    {
                    throw SheetError::at(
                        $line,
                        'A \\ inside a quoted value may only be followed by " or \\.',
                        $where
                    );
                    }

                $value .= $next;
                $at    += 2;
                continue;
                }

            if ($char === '"')
                {
                $at++;

                return new SheetToken('string', $value, $started);
                }

            $value .= $char;
            $at++;
            }
        }

    /**
     * {" … "} — a value that runs over several lines.
     *
     * Emits the same `string` token quoted() does. Whether a value was written
     * on one line or twelve is a fact about the sheet's punctuation, not about
     * the value, and a parser that could tell them apart would eventually be
     * asked to care.
     *
     * NO ESCAPES, BY CONSTRUCTION. Only `"}` ends the block, so a bare quote
     * inside is just a quote and a backslash is just a backslash. That is the
     * trade: the form an author reaches for when writing a paragraph is the
     * form with nothing to remember, and it pays for that by being unable to
     * hold the two characters `"}` at all.
     *
     * THE NEWLINE COUNT SPANS THE WHOLE BLOCK, INCLUDING WHAT THE TRIM DROPS.
     * $line tracks a position in the source, and the trim changes the value,
     * not the source. Counting only the retained newlines would put every line
     * number after the first multi-line description one or two low — the same
     * class of fault comment() exists to avoid.
     */
    private static function block(string $source, int &$at, int &$line, string $where): SheetToken
        {
        $started = $line;
        $end     = strpos($source, '"}', $at + 2);

        if ($end === false)
            {
            throw SheetError::at(
                $started,
                'A {" was opened here and never closed. A multi-line value ends with "}.',
                $where
            );
            }

        $value = substr($source, $at + 2, $end - $at - 2);

        $line += substr_count($source, "\n", $at, $end - $at + 2);
        $at    = $end + 2;

        if (strncmp($value, "\n", 1) === 0)
            {
            $value = substr($value, 1);
            }

        if ($value !== '' && substr($value, -1) === "\n")
            {
            $value = substr($value, 0, -1);
            }

        return new SheetToken('string', $value, $started);
        }

    /**
     * How to name the character at this offset in a message an author reads.
     *
     * THE THROW USED TO INTERPOLATE ONE BYTE, and a sheet is UTF-8. A © is two
     * bytes and an emoji four, so the fault came out carrying half a character
     * — a string that is not valid UTF-8, which then travels wherever the
     * message goes: a JSON response that will not encode, a log line rendering
     * as a replacement glyph, an admin screen showing a question mark instead
     * of the character the author actually typed. The refusal was right; only
     * the report was broken, which is the kind of fault that survives a long
     * time because the behaviour under test still passes.
     *
     * A CONTROL BYTE IS NAMED IN HEX for a different reason. A raw NUL in a
     * message is invisible, and an escape byte can rewrite the terminal it is
     * printed to. `byte 0x00` is a thing an author can act on; the byte itself
     * is not.
     *
     * An invalid sequence falls back to hex as well, because at that point
     * there is no character to name — only a byte that should not be there.
     */
    private static function charAt(string $source, int $at): string
        {
        $byte = ord($source[$at]);

        if ($byte < 0x20 || $byte === 0x7F)
            {
            return sprintf('byte 0x%02X', $byte);
            }

        if ($byte < 0x80)
            {
            return $source[$at];
            }

        // An if chain, not match: the engine runs on PHP 7.4 (CBE1 Part 2).
        if (($byte & 0xE0) === 0xC0)
            {
            $length = 2;
            }
        elseif (($byte & 0xF0) === 0xE0)
            {
            $length = 3;
            }
        elseif (($byte & 0xF8) === 0xF0)
            {
            $length = 4;
            }
        else
            {
            $length = 0;
            }

        $char = $length === 0 ? '' : substr($source, $at, $length);

        return ($char !== '' && preg_match('//u', $char) === 1)
             ? $char
             : sprintf('byte 0x%02X', $byte);
        }

    /**
     * A bare word at this offset, or '' if there is not one.
     *
     * Letters, digits and underscores, never starting with a digit. NO
     * HYPHENS: a hyphen would be ambiguous the moment arithmetic or a negative
     * number is ever added. Plugin slugs do carry hyphens — `cross-references`
     * — and since 1.7.0 a slug can appear in one place, the plugin half of
     * `{data … from <plugin>.<table>}`: tokens() then makes the whole run an
     * `hname` token, which no other place accepts, so `-` keeps no meaning
     * anywhere else. A sheet names its own tables by suffix and core supplies
     * the rest, which is what stops a sheet naming a core table at all.
     */
    private static function name(string $source, int $at): string
        {
        return preg_match('/\G[A-Za-z_][A-Za-z0-9_]*/', $source, $found, 0, $at) === 1
            ? $found[0]
            : '';
        }
    }
