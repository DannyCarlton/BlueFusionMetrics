<?php
/**
 * CodeBase Engine — literal markup, checked against the slot it lands in.
 *
 * Step four of six. The parser knows a body's slot by the time it has built
 * it, and this is the last thing the parser knows enough to refuse.
 *
 * ---------------------------------------------------------------------------
 * THE CATEGORY IS A BROWSER FACT, NOT A HOUSE STYLE
 * ---------------------------------------------------------------------------
 * `verse.before` and `verse.margin` fire inside the open <p> the verses run
 * in. A <div> there makes the browser close that paragraph out from under the
 * text, and the passage styling is wrong for the rest of the chapter. That is
 * HTML's rule and not ours, which is why there are three categories rather
 * than fourteen bespoke tag lists: the category follows from WHERE THE THEME
 * FIRES THE SLOT, so there is nothing to choose.
 *
 * Both demo plugins carry a comment begging the author not to write a <div>
 * there. This is that comment, enforced.
 *
 * A fourth category is a row in CATEGORIES and a reason. A bespoke list per
 * slot would be a preference stacked on top of a fact, and fourteen of them
 * would be fourteen rules an author has to learn and fourteen chances to be
 * wrong about a slot nobody has built yet.
 *
 * ---------------------------------------------------------------------------
 * THE SLOT TABLE BELONGS TO THE HOST, AND LEFT THIS FILE IN M1 PART 2
 * ---------------------------------------------------------------------------
 * A theme knows where it fires its own slots; the engine does not. This file
 * held phpBible's fourteen until 2026-10-21 (L830, M1 Part 2): the host now
 * registers each slot with its category and its variables in one call,
 * SheetRegistry::slot(), and check() and allows() ask the registry. A slot
 * nobody registered is refused by the parser before check() is reached
 * (P2-Q1 A); allows() still answers `phrasing` for one, for a job that calls
 * the walker directly, so a cleaner never loosens by default.
 *
 * `keyed.modes` WENT WITH THE TABLE. It was listed as not an output slot so
 * a sheet binding it got its own sentence; unregistered, it gets the general
 * one, which says the same thing to an author: nothing draws there.
 *
 * ---------------------------------------------------------------------------
 * BALANCE IS NOT CHECKED, AND MUST NOT BE
 * ---------------------------------------------------------------------------
 * `{if x}<span>{/if}` opens a tag in one branch and closes it in another, and
 * that is a legitimate sheet. So this reads every tag the author WROTE and
 * asks whether each one is allowed; it never asks whether they nest. Checking
 * nesting would refuse correct sheets, and the walker cannot fix it either
 * because which branch runs is not known until render.
 *
 * ---------------------------------------------------------------------------
 * A BODY IS FLATTENED BEFORE IT IS SCANNED, BECAUSE A TAG SPANS NODES
 * ---------------------------------------------------------------------------
 *     <a href="{ref.target|url}">
 *
 * is three nodes — text, print, text — and the first ends in the middle of an
 * attribute value. Scanning node by node sees an unterminated tag and blames
 * the author for the parser's own seam. So the body is walked in DOCUMENT
 * ORDER into one string, with each printed value standing in as a single
 * character, and the offsets are mapped back to lines afterwards.
 *
 * A PLACED {part} STANDS IN AS A DIFFERENT CHARACTER (G4 step 7b), because a
 * printed value may sit in an attribute and a part may not.
 *
 * Document order is right even across {if} arms: the string being scanned is
 * the literal markup as the author typed it, and that is what is being judged.
 *
 * AN INTERPOLATED href IS CHECKED IN TWO HALVES, since 2026-10-21 (M1 Part
 * 1, L830; Danny's P1-Q1 to P1-Q3). Here, the SHAPE: a printed value may
 * sit inside a tag only in a quoted value and only as text; an href or src
 * holding one is that value alone, or starts with written text that fixes
 * where it goes; no {if}, {unless} or {each} inside one. A whole-value print
 * is marked on its node, and written addresses that name a scheme are
 * handed back for the block. At draw time, the walker asks the HOST about
 * both (SheetHost::address()). Until then only a literal `javascript:` or
 * `data:` was refused, and L830's probe drew script seven ways past it.
 *
 * ---------------------------------------------------------------------------
 * LINE NUMBERS ARE COMPUTED, NEVER TAKEN FROM THE TOKEN
 * ---------------------------------------------------------------------------
 * cbs-grammar.ebnf §7: a text token's line is where the TOKEN begins, which is
 * normally the newline that ended the tag above it. Reporting a bad tag at the
 * token's own line sends the author to a line that is perfectly correct. Job
 * 400 proves the arithmetic; this file does it per fault rather than per node,
 * because one text run holds many tags on many lines.
 */

declare(strict_types=1);

namespace CodeBaseEngine;

// THE SLOT TABLE IS THE REGISTRY'S since M1 Part 2, so check() and allows()
// read it. The registry loads at boot in every host; this keeps a check that
// loads this file alone from failing on a missing class.
require_once __DIR__ . '/SheetRegistry.php';
require_once __DIR__ . '/SheetShim.php';

final class SheetMarkup
    {
    /**
     * cbs-sheets.md §4. Three categories, and a category is a place in the
     * document rather than a permission level.
     *
     * `none` is not an empty allowlist for tidiness. A plugin's stylesheet
     * reaches <head> by being declared in plugin.json, where core writes the
     * link with the address and the cache stamp the plugin cannot know. A
     * <link> a sheet wrote by hand would resolve against the page the reader
     * is on — /john/3/assets/style.css — and simply fail. There is nothing
     * correct for a sheet to write there, so nothing is permitted.
     *
     * `img` SITS IN flow AND IS PHRASING CONTENT IN HTML. §4's table puts it
     * there and it is followed rather than quietly corrected; moving it is a
     * decision, and this is a note that it is available to take.
     */
    private const CATEGORIES = [
        'none'     => [],
        'phrasing' => [
            'span', 'em', 'strong', 'b', 'i', 'sup', 'sub', 'small',
            'a', 'br', 'cite', 'q', 'abbr',
        ],
        'flow' => [
            'span', 'em', 'strong', 'b', 'i', 'sup', 'sub', 'small',
            'a', 'br', 'cite', 'q', 'abbr',
            'p', 'div', 'ul', 'ol', 'li', 'h2', 'h3', 'h4',
            'dl', 'dt', 'dd', 'figure', 'figcaption', 'img',
        ],
        // FOR PAGE KINDS ONLY (G4 step 6, agreed with L830 2026-10-05). A
        // page is the structure of the document - its <article>, its <h1>,
        // its <nav> - and those are wrong in any slot: a plugin's <h1> in
        // chapter.summary, or a <nav> that looks like the site's own. So no
        // slot maps to this (PAGE_ONLY, and check() refuses it), and stored
        // markup printed ON a page is still cleaned to `flow` by the walker:
        // the extra elements are for the theme author's own literals.
        'page' => [
            'span', 'em', 'strong', 'b', 'i', 'sup', 'sub', 'small',
            'a', 'br', 'cite', 'q', 'abbr',
            'p', 'div', 'ul', 'ol', 'li', 'h2', 'h3', 'h4',
            'dl', 'dt', 'dd', 'figure', 'figcaption', 'img',
            'article', 'header', 'footer', 'nav', 'section', 'h1',
            'table', 'caption', 'thead', 'tbody', 'tr', 'th', 'td',
            'details', 'summary',
        ],
    ];

    /*
     * TABLES, IN `page` ONLY (1.10.0, L830 2026-11-23; BlueFusionMetrics M2
     * Part 7, Danny's P7-Q11 A and P7-Q12 A). A gradebook's grid, a
     * transcript, a year's summary: rows and columns a screen reader can move
     * through by heading, which no list can be. In `page` rather than `flow`
     * because `flow` is also what stored markup is cleaned to (sanitize(),
     * sanitizeFor(), and SheetWalker for stored markup printed on a page
     * kind): in `flow`, text people typed would start keeping a <table> it
     * loses today, on every site. In `page` a table is the theme author's or
     * plugin author's own literal on a page kind registered `page`, and
     * nothing stored, no slot and no other kind changes. No attribute is
     * added: a simple table's headings are read without `scope`.
     */
    private const TABLE = ['table', 'caption', 'thead', 'tbody', 'tr', 'th', 'td'];

    /** Categories a page kind may name and a slot never may. */
    private const PAGE_ONLY = ['page'];

    /**
     * A slot nobody has registered gets the STRICT list, where it can still
     * reach this file (allows(), for a direct call; the parser refuses one
     * before check() since M1 Part 2).
     *
     * A theme may honestly offer a slot core has never seen, and a typo looks
     * identical from here. Guessing strict refuses markup that would have been
     * fine; guessing loose ships a sheet that breaks the page the day the slot
     * turns out to be inside a paragraph. Only one of those is recoverable by
     * the author reading a message.
     */
    private const UNKNOWN_SLOT = 'phrasing';

    /**
     * cbs-sheets.md §4, and the list is flat across every element: `href` on a
     * <span> and `alt` on a <p> both pass.
     *
     * Loose, and left as written. Pairing each attribute to the elements that
     * accept it is a second table nobody has decided, and tightening later
     * refuses sheets that were accepted — which is the direction that breaks
     * somebody's install. Recorded so the looseness is known rather than
     * assumed to be an oversight.
     */
    private const ATTRIBUTES = ['class', 'href', 'src', 'alt', 'title', 'lang',
        'rel', 'aria-label', 'aria-hidden', 'aria-current'];

    /*
     * THE LAST FOUR WERE ADDED 2026-10-05 (G4 step 6, agreed with L830), for
     * the book page's links, chapter grid and ornament, and the breadcrumb.
     * All four are inert text: no address, no script, no style. Added to the
     * one flat list rather than a page-only one, because a second list is a
     * second answer to "what may a sheet write". The cost L830 recorded: in
     * stored markup, aria-label can give a link a spoken name unlike its
     * visible text, and aria-hidden can hide content from a screen reader.
     * Neither runs anything, and plain text can mislead as much.
     *
     * APPENDED, NOT SORTED IN: phpBible's 1240 reads the first six as one
     * phrase in the fault, and the order is what a fault lists them in.
     */

    /**
     * Refused in every slot, each with the sentence saying why.
     *
     * Separate from "not on the allowlist" because these are tags an author
     * reached for on purpose, and the useful answer is the reason rather than
     * a list they can see does not contain it.
     */
    private const REFUSED = [
        'script' => 'a format that cannot execute PHP but permits <script> has not removed code execution, it has moved it into the reader\'s browser.',
        'style'  => 'CSS reaches the page as a file the site links itself, never as text in a sheet.',
        'iframe' => 'it loads a whole other document, which nothing that reads this sheet can see or check.',
        'object' => 'it loads a whole other document, which nothing that reads this sheet can see or check.',
        'embed'  => 'it loads a whole other document, which nothing that reads this sheet can see or check.',
        'form'   => 'a sheet cannot accept input — there is no handler for it to reach, so a form here is a control that goes nowhere.',
        'input'  => 'a sheet cannot accept input — there is no handler for it to reach, so a control here goes nowhere.',
        'button' => 'a sheet cannot accept input — there is no handler for it to reach, so a control here goes nowhere.',
    ];

    /** Values a link may not begin with, whatever the slot. */
    private const REFUSED_SCHEMES = ['javascript:', 'data:'];

    /**
     * Refused tags whose CONTENTS go with them, for sanitize().
     *
     * Everywhere else a disallowed tag loses the tag and keeps its text,
     * because the words are the data. In these two the text IS the payload.
     */
    private const CONTENT_REFUSED = ['script' => true, 'style' => true];

    /** Elements with no closing tag, so sanitize() does not invent one. */
    private const VOID = ['br', 'img'];

    /** One character standing in for a printed value while scanning. */
    private const PRINTED = "\x00";

    /**
     * One character standing in for a placed part (G4 step 7b). A different
     * one from PRINTED, because a printed value may sit in an attribute and a
     * part may not.
     */
    private const PART = "\x01";

    /**
     * One character standing in for a placed {slot} (1.11.0, G4 7c). Its own,
     * so a slot in a tag is refused in its own words; like a part, it goes
     * between tags and never inside one.
     */
    private const SLOT = "\x03";

    /**
     * One character standing in for a printed value whose last filter returns
     * MARKUP (M1 Part 1, 2026-10-21). Its own, because markup belongs between
     * tags and never inside one: in a quoted value it could end the quotes
     * (L830's probe P4, `class="{x|sanitize}"`).
     */
    private const MARKUP = "\x02";

    /**
     * The starts an address may have when a printed value follows them (M1
     * P1-Q2 A, Danny 2026-10-21). Each fixes where the address goes, so
     * nothing printed after it can move it to another site or make it script:
     * this site's own path, a relative path, a query or fragment, or a whole
     * scheme://host/ written out. Read after probe(), as a browser reads it.
     */
    private const ADDRESS_STARTS = [
        '~^/[^/\\\\]~',
        '~^\.\.?/~',
        '~^[?#]~',
        '~^[a-z][a-z0-9+.\-]*://[^/\\\\?#]+[/\\\\]~i',
    ];

    /** @var array<int,array{text:string,line:int}> */
    private array $segments = [];

    /** @var array<int,int> offset in the flattened text => the print's place in document order */
    private array $prints = [];

    /** @var array<int,string> a print's place in document order => 'href' or 'src' */
    private array $marks = [];

    /** @var array<int,int> offsets where an {if}, {else}, {unless} or {each} begins or ends */
    private array $bounds = [];

    /** @var array<int,array{line:int,url:string,attribute:string}> written addresses the host is asked about */
    private array $addresses = [];

    private string $text = '';

    private string $slot;

    private string $where;

    /** Whether $slot names a {page} rather than a slot, for the wording of a fault. */
    private bool $page = false;

    private function __construct(string $slot, string $where)
        {
        $this->slot  = $slot;
        $this->where = $where;
        }

    /**
     * Check one {on} block's body against its slot.
     *
     * Called from SheetParser::on() once the body is built, so a markup fault
     * arrives in document order beside every other parse fault rather than in
     * a second pass the author reads as a separate report.
     *
     * THE BODY IS TAKEN BY REFERENCE AND A LIST COMES BACK, since 2026-10-21
     * (M1 Part 1): a print that is a whole href or src is marked `address`
     * on its node, so the walker hands its value to the host; and every
     * written address that names a scheme comes back, for the parser to put
     * on the block so the walker can ask the host about it before drawing.
     *
     * @param  array<int,array<string,mixed>> $body
     * @return array<int,array{line:int,url:string,attribute:string}>
     * @throws SheetError
     */
    public static function check(string $slot, array &$body, int $line, string $where): array
        {
        $category = SheetRegistry::slotCategory($slot) ?? self::UNKNOWN_SLOT;

        // A PAGE-ONLY CATEGORY IS NEVER A SLOT'S. SheetRegistry::slot()
        // refuses one at registration (M1 Part 2); this is the guard for a
        // registry that somehow holds one (L830, 2026-10-05).
        if (in_array($category, self::PAGE_ONLY, true) || !isset(self::CATEGORIES[$category]))
            {
            throw SheetError::at(
                $line,
                '{on ' . $slot . '} is mapped to the markup category `' . $category
                    . '`, which is not a slot\'s. A slot takes none, phrasing or flow.',
                $where
            );
            }

        $checker = new self($slot, $where);
        $checker->flatten($body);

        if ($checker->text === '')
            {
            return [];
            }

        // A SLOT THAT TAKES NO MARKUP TAKES NO TEXT EITHER, and the reason is
        // the same browser fact the categories rest on: stray text inside
        // <head> ends the head early, and everything after it renders as body.
        // A printed value counts — it is output, whatever it turns out to say.
        if (self::CATEGORIES[$category] === [] && trim(str_replace([self::PRINTED, self::MARKUP], 'x', $checker->text)) !== '')
            {
            throw SheetError::at(
                $checker->firstReal(),
                'Nothing can be printed in ' . $slot . ': its markup category is `none`, the category for a place'
                    . ' such as the page\'s <head>, where text ends the head early and the rest of the page renders'
                    . ' as body. A stylesheet is a file the site links itself, never text in a sheet.',
                $where
            );
            }

        $checker->scan(self::CATEGORIES[$category]);

        return $checker->finish($body);
        }

    /**
     * Check one {page} block's body against its kind's markup category.
     *
     * G4 STEP 5, 2026-10-05. A page has no slot: the host names its category
     * when it registers the kind (SheetRegistry::page()), and that category is
     * what the body is held to, by the same scan a slot's body gets. `none` is
     * refused at registration, because it takes nothing at all; it is refused
     * here too, for a kind that reached the parser some other way.
     *
     * The body by reference and a list back, as check() (M1 Part 1).
     *
     * @param  array<int,array<string,mixed>> $body
     * @return array<int,array{line:int,url:string,attribute:string}>
     * @throws SheetError
     */
    public static function checkPage(string $kind, string $category, array &$body, int $line, string $where): array
        {
        if (!isset(self::CATEGORIES[$category]) || self::CATEGORIES[$category] === [])
            {
            throw SheetError::at(
                $line,
                '{page ' . $kind . '} cannot print anything: its markup category, `' . $category . '`, takes nothing.',
                $where
            );
            }

        $checker       = new self('{page ' . $kind . '}', $where);
        $checker->page = true;
        $checker->flatten($body);

        if ($checker->text === '')
            {
            return [];
            }

        $checker->scan(self::CATEGORIES[$category]);

        return $checker->finish($body);
        }

    /**
     * After a clean scan: mark the whole-address prints on the body, and hand
     * back the written addresses the host is to be asked about.
     *
     * @param  array<int,array<string,mixed>> $body
     * @return array<int,array{line:int,url:string,attribute:string}>
     */
    private function finish(array &$body): array
        {
        if ($this->marks !== [])
            {
            $count = 0;
            $body  = self::mark($body, $this->marks, $count);
            }

        return $this->addresses;
        }

    /**
     * The body again, with `address` set on the prints marks names.
     *
     * THE SAME WALK AS flatten(), node for node, so a print's place in
     * document order here is its place there. A new array, not references:
     * the tree is saved with var_export and must hold plain values.
     *
     * @param  array<int,array<string,mixed>> $body
     * @param  array<int,string>              $marks
     * @return array<int,array<string,mixed>>
     */
    private static function mark(array $body, array $marks, int &$count): array
        {
        foreach ($body as $at => $node)
            {
            $kind = (string) ($node['kind'] ?? '');

            if ($kind === 'text' || $kind === 'part' || $kind === 'slot')
                {
                continue;
                }

            if ($kind === 'if')
                {
                $body[$at]['then'] = self::mark($node['then'] ?? [], $marks, $count);

                if (isset($node['else']))
                    {
                    $body[$at]['else'] = self::mark($node['else'], $marks, $count);
                    }

                continue;
                }

            if ($kind === 'unless' || $kind === 'each')
                {
                $body[$at]['body'] = self::mark($node['body'] ?? [], $marks, $count);
                continue;
                }

            if (isset($marks[$count]))
                {
                $body[$at]['address'] = $marks[$count];
                }

            ++$count;
            }

        return $body;
        }

    /**
     * The categories a page kind may name and a slot never may.
     *
     * @return array<int,string>
     */
    public static function pageOnly(): array
        {
        return self::PAGE_ONLY;
        }

    /** The tags one category permits. */
    public static function tags(string $category): array
        {
        return self::CATEGORIES[$category] ?? [];
        }

    /**
     * Text made safe to print, in an element or in a quoted attribute.
     *
     * THE ENGINE'S OWN, SINCE 2026-10-01. The walker used to call a global
     * e() that phpBible defines and the engine does not: in BlueFusionMetrics
     * the first printed value was a fatal, and in any host that defined an
     * e() of its own, the host decided how the engine escapes. Always-escaped
     * output is the format's central guarantee, so the engine owns it.
     *
     * BYTE FOR BYTE WHAT phpBible's e() DID, so nothing on any page changed:
     * the (string) cast, ENT_QUOTES | ENT_SUBSTITUTE, UTF-8, and double
     * encoding left on. A method rather than a global function, because a
     * global of any name can be defined first by a host.
     *
     * @param mixed $value
     */
    public static function escape($value): string
        {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

    /**
     * The refused scheme an address begins with, or null.
     *
     * READ AS A BROWSER READS IT, which is the only reading that matters.
     * Entities are decoded first, and every control character and space is
     * removed, because a browser drops tabs and newlines from inside an
     * address: `java&#9;script:` and a raw tab in the middle of `javascript:`
     * both run as script. Until 2026-10-01 this was ltrim() and a prefix
     * test, and both of those got past it — in a sheet's own literal and in a
     * stored note alike.
     *
     * NUMERIC REFERENCES WITHOUT A SEMICOLON ARE DECODED TOO — 2026-10-02,
     * found by L830 (F1). A browser reads `&#9`, `&#106` and `&#x6A` with no
     * closing `;` (a parse error it forgives), and html_entity_decode() does
     * not, so `&#106avascript:` got past this in a sheet's own markup. The
     * digits are read greedily, as a browser reads them. Only ASCII matters
     * to a scheme, so anything above 127 becomes `?` — which keeps core free
     * of mbstring, as Reference.php requires.
     */
    private static function refusedScheme(string $value): ?string
        {
        $probe = strtolower(self::probe($value));

        foreach (self::REFUSED_SCHEMES as $scheme)
            {
            if (strncmp($probe, $scheme, strlen($scheme)) === 0)
                {
                return $scheme;
                }
            }

        return null;
        }

    /**
     * An address as a browser reads it: numeric references decoded with or
     * without their `;`, entities decoded, every control character and space
     * removed. Case is kept. Split out of refusedScheme() on 2026-10-21 so the
     * address-start rule (M1 P1-Q2) reads an address the same way.
     */
    private static function probe(string $value): string
        {
        $probe = (string) preg_replace_callback(
            '/&#(?:[xX]([0-9a-fA-F]+)|([0-9]+));?/',
            static function (array $m): string {
                $code = ($m[1] ?? '') !== '' ? hexdec($m[1]) : (int) $m[2];

                return is_int($code) && $code >= 0 && $code < 128 ? chr($code) : '?';
            },
            $value
        );
        $probe = html_entity_decode($probe, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return (string) preg_replace('/[\x00-\x20\x7f]+/', '', $probe);
        }

    /**
     * The engine's floor for an address, for the walker: the refused scheme
     * it begins with, or null. Applied to a printed whole address before the
     * host is asked and again to what the host gives back (M1 Part 1).
     */
    public static function refusedAddress(string $value): ?string
        {
        return self::refusedScheme($value);
        }

    /**
     * The tags one SLOT permits, with the unknown-slot rule already applied.
     *
     * The question every renderer actually asks, and it is here rather than at
     * each of them for the reason sanitize() is here: there is ONE allowlist,
     * and a caller that looked up the category itself would be a second place
     * the unknown-slot default is decided. The category is the host's since
     * M1 Part 2 (SheetRegistry::slotCategory()); a `none` slot comes back
     * empty, the answer <head> wants.
     *
     * @return array<int,string>
     */
    public static function allows(string $slot): array
        {
        return self::CATEGORIES[SheetRegistry::slotCategory($slot) ?? self::UNKNOWN_SLOT] ?? [];
        }

    /**
     * STORED markup, made safe for this slot. The walker's `|sanitize`.
     *
     * -----------------------------------------------------------------------
     * THE SECOND ENTRY POINT, AND WHY IT IS HERE RATHER THAN IN THE WALKER
     * -----------------------------------------------------------------------
     * check() judges markup an AUTHOR wrote and refuses it at parse. This
     * judges markup that arrived in a plugin's DATA and cannot be refused,
     * because refusing would take the whole apparatus off the page over one bad
     * tag in one Scofield note — the failure the load-per-chapter rule already
     * exists to avoid. So this one repairs.
     *
     * It lives beside check() because there is ONE ALLOWLIST. A second copy in
     * the walker would be a second answer to what a sheet may put on a page,
     * and the second one drifts — the same argument that keeps `where` and
     * {if} on one grammar.
     *
     * -----------------------------------------------------------------------
     * IT REBUILDS, IT DOES NOT FILTER
     * -----------------------------------------------------------------------
     * Nothing reaches the output that was not recognised here as a permitted
     * tag with permitted attributes. Everything else is neutralised as text:
     * an unrecognised `<` becomes `&lt;` rather than being passed through and
     * hoped about.
     *
     * That is the difference between an allowlist and a blocklist, and it is
     * the property that makes this tractable where cbs-sheets.md §2's PHP code
     * filter was not. A blocklist has to think of everything; this has to
     * recognise the twenty-six tags it already knows.
     *
     * TEXT BETWEEN TAGS IS PASSED THROUGH UNCHANGED, entities included. Running
     * it through htmlspecialchars would turn a stored `&amp;` into `&amp;amp;`
     * on every note that has one, and the only dangerous character in text is
     * `<`, which is handled where it is found.
     *
     * -----------------------------------------------------------------------
     * THREE THINGS IT DOES THAT ARE DECISIONS, NOT MECHANICS
     * -----------------------------------------------------------------------
     * A DISALLOWED TAG LOSES THE TAG AND KEEPS ITS TEXT. `<blockquote>He said`
     * becomes `He said`. The words are the data; the tag was the author of the
     * data's opinion about presentation, and a plugin's stored markup does not
     * get to overrule the slot it lands in.
     *
     * <script> AND <style> LOSE THEIR CONTENTS TOO. Everywhere else keeping the
     * text is right; here the text IS the payload, and `alert(1)` printed as
     * visible words is nobody's idea of apparatus.
     *
     * UNCLOSED TAGS ARE CLOSED AND STRAY CLOSERS ARE DROPPED. check() refuses
     * to look at balance and says why — an author's `{if x}<span>{/if}` is
     * legitimate and only one branch runs. Stored data has no branches. An
     * unclosed <em> in one note would italicise the rest of the chapter, which
     * is the same class of harm as the <div> the categories exist to stop, so
     * the one place balance CAN be settled is the place it is settled.
     */
    public static function sanitize(string $html, string $slot): string
        {
        return self::clean($html, self::allows($slot));
        }

    /**
     * Stored markup rebuilt for a markup CATEGORY rather than a slot.
     *
     * G4 STEP 5, 2026-10-05: a {page} has no slot, only the category its kind
     * was registered with. Same rebuild as sanitize(), against that list.
     */
    public static function sanitizeFor(string $html, string $category): string
        {
        return self::clean($html, self::CATEGORIES[$category] ?? []);
        }

    /**
     * The rebuild itself, against one allowlist. See sanitize().
     *
     * @param array<int,string> $allowed
     */
    private static function clean(string $html, array $allowed): string
        {
        // A slot that takes no markup takes no text either, for the reason
        // check() gives: stray text in <head> ends the head early.
        if ($allowed === [])
            {
            return '';
            }

        $out    = '';
        $open   = [];
        $length = strlen($html);
        $at     = 0;

        while (($lt = strpos($html, '<', $at)) !== false)
            {
            $out .= substr($html, $at, $lt - $at);

            $after = $html[$lt + 1] ?? '';

            // The same rule the lexer uses for `{` and check() uses for `<`: a
            // letter or a slash opens a tag and anything else is text. So "a < b"
            // in a stored note survives as itself.
            if ($after !== '/' && !ctype_alpha($after))
                {
                $out .= '&lt;';
                $at   = $lt + 1;
                continue;
                }

            $closing = $after === '/';
            $read    = $lt + 1 + ($closing ? 1 : 0);
            $name    = '';

            while ($read < $length && (ctype_alnum($html[$read]) || $html[$read] === '-'))
                {
                $name .= $html[$read];
                ++$read;
                }

            $name = strtolower($name);
            $gt   = $name === '' ? false : strpos($html, '>', $read);

            // An unterminated tag is text. Dropping the rest of the note would
            // lose real content to a stray angle bracket.
            if ($name === '' || $gt === false)
                {
                $out .= '&lt;';
                $at   = $lt + 1;
                continue;
                }

            $at = $gt + 1;

            if (isset(self::CONTENT_REFUSED[$name]))
                {
                $at = self::skipElement($html, $name, $at);
                continue;
                }

            if (!in_array($name, $allowed, true))
                {
                // The tag goes, the text it wrapped stays.
                continue;
                }

            if ($closing)
                {
                $depth = array_search($name, $open, true);

                if ($depth === false)
                    {
                    continue;
                    }

                while (count($open) > $depth)
                    {
                    $out .= '</' . array_pop($open) . '>';
                    }

                continue;
                }

            $out .= '<' . $name . self::keepAttributes(substr($html, $read, $gt - $read)) . '>';

            if (!in_array($name, self::VOID, true))
                {
                $open[] = $name;
                }
            }

        $out .= substr($html, $at);

        while ($open !== [])
            {
            $out .= '</' . array_pop($open) . '>';
            }

        return $out;
        }

    /**
     * Everything from here to the element's own closing tag, discarded.
     *
     * An unclosed <script> swallows the rest of the note, which is the right
     * way round: the alternative is emitting whatever followed it as text
     * because a closer happened to be missing.
     */
    private static function skipElement(string $html, string $name, int $at): int
        {
        $end = stripos($html, '</' . $name, $at);

        if ($end === false)
            {
            return strlen($html);
            }

        $gt = strpos($html, '>', $end);

        return $gt === false ? strlen($html) : $gt + 1;
        }

    /**
     * The attributes of one stored tag, rebuilt from the allowlist only.
     *
     * Nothing is passed through. An attribute is emitted because it was
     * recognised, with its value escaped for the quoted context it lands in, so
     * a value carrying a quote cannot end the attribute and start another.
     *
     * DECODED, THEN ESCAPED ONCE — 2026-10-01 (Danny chose it, change 4a).
     * Escaping the value as it arrived turned a stored `&amp;` into
     * `&amp;amp;`, so the reader saw "&amp;", and made sanitize() unstable: run
     * twice, it escaped twice. A host markup filter's output now goes through
     * sanitize() even when |sanitize already ran on the value, so stable is
     * required, not tidy. Decoding first means the value is the text the
     * author meant, and escaping it once is the one correct encoding of it.
     *
     * ONLY THE MATCHING PAIR OF QUOTES IS TAKEN OFF. trim() took any quote
     * from either end, so `title='say "hi"'` lost its last character.
     */
    private static function keepAttributes(string $raw): string
        {
        $out = '';

        if (!preg_match_all(
            '/([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*(?:=\s*("[^"]*"|\'[^\']*\'|[^\s"\'>]+))?/',
            $raw,
            $found,
            PREG_SET_ORDER
        ))
            {
            return '';
            }

        foreach ($found as $pair)
            {
            $name = strtolower($pair[1]);

            if (!in_array($name, self::ATTRIBUTES, true))
                {
                continue;
                }

            $value = $pair[2] ?? '';

            if ($value !== '' && ($value[0] === '"' || $value[0] === "'"))
                {
                $value = substr($value, 1, -1);
                }

            $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

            if (($name === 'href' || $name === 'src') && self::refusedScheme($value) !== null)
                {
                continue;
                }

            // STORED ADDRESSES ARE THE HOST'S TO ACCEPT TOO (M1 Part 1,
            // 2026-10-21), as a sheet's printed ones are. A refused one loses
            // the attribute, as a refused scheme does; the text stays.
            if (($name === 'href' || $name === 'src') && class_exists(SheetRegistry::class, false) && SheetRegistry::hasHost())
                {
                try
                    {
                    $value = SheetRegistry::service()->address($value, $name);
                    }
                catch (\Throwable $refused)
                    {
                    $value = null;
                    }

                if (!is_string($value) || self::refusedScheme($value) !== null)
                    {
                    continue;
                    }
                }

            $out .= ' ' . $name . '="' . self::escape($value) . '"';
            }

        return $out;
        }

    /**
     * The body in document order: literal text kept, everything else a stand-in.
     *
     * A printed value becomes ONE character rather than being dropped, so that
     * `<a href="{link}">` still reads as a finished attribute instead of an
     * unterminated one. A marker becomes the same thing for the same reason.
     *
     * WHERE A BLOCK BEGINS AND ENDS IS RECORDED (M1 Part 1, 2026-10-21), as
     * offsets in the flattened text. Both arms of an {if} are joined here, and
     * the page gets only one, so `href="{if a}x{else}javascript:{/if}alert(1)"`
     * read as `xjavascript:alert(1)` and passed (L830's probe P5). An address
     * with a boundary inside it is refused in attribute().
     *
     * A PRINT WHOSE LAST FILTER RETURNS MARKUP stands in as MARKUP, and every
     * print's place in document order is kept by its offset, for mark().
     *
     * @param array<int,array<string,mixed>> $body
     */
    private function flatten(array $body): void
        {
        foreach ($body as $node)
            {
            $kind = (string) ($node['kind'] ?? '');
            $line = (int) ($node['line'] ?? 0);

            if ($kind === 'text')
                {
                $this->push((string) $node['value'], $line);
                continue;
                }

            if ($kind === 'if')
                {
                $this->bounds[] = strlen($this->text);
                $this->flatten($node['then'] ?? []);
                $this->bounds[] = strlen($this->text);
                $this->flatten($node['else'] ?? []);
                $this->bounds[] = strlen($this->text);
                continue;
                }

            if ($kind === 'unless' || $kind === 'each')
                {
                $this->bounds[] = strlen($this->text);
                $this->flatten($node['body'] ?? []);
                $this->bounds[] = strlen($this->text);
                continue;
                }

            if ($kind === 'part')
                {
                $this->push(self::PART, $line);
                continue;
                }

            if ($kind === 'slot')
                {
                $this->push(self::SLOT, $line);
                continue;
                }

            $this->prints[strlen($this->text)] = count($this->prints);
            $this->push(self::makesMarkup($node) ? self::MARKUP : self::PRINTED, $line);
            }
        }

    /**
     * Whether a print's last filter returns markup: |sanitize, or a host
     * filter registered as returning markup. The parser already refuses a
     * text filter after a markup one, so the last filter decides.
     *
     * @param array<string,mixed> $node
     */
    private static function makesMarkup(array $node): bool
        {
        $filters = $node['filters'] ?? [];

        if (!is_array($filters) || $filters === [])
            {
            return false;
            }

        $last = end($filters);
        $name = is_array($last) ? (string) ($last['name'] ?? '') : '';

        return $name !== '' && class_exists(SheetRegistry::class, false) && SheetRegistry::returns($name) === 'markup';
        }

    private function push(string $text, int $line): void
        {
        if ($text === '')
            {
            return;
            }

        $this->segments[] = ['text' => $text, 'line' => $line];
        $this->text      .= $text;
        }

    /**
     * Every tag the author wrote, judged one at a time.
     *
     * A `<` OPENS A TAG ONLY WHEN A LETTER OR `/` FOLLOWS, which is the same
     * shape of rule the lexer uses for `{`. So "a < b" in prose is text and
     * needs no escape, and the cost is the same one the format already pays:
     * `< span>` with a space is text and fails by appearing on the page.
     *
     * @param array<int,string> $allowed
     */
    private function scan(array $allowed): void
        {
        $length = strlen($this->text);
        $at     = 0;

        while (($lt = strpos($this->text, '<', $at)) !== false)
            {
            $after = $this->text[$lt + 1] ?? '';

            // A PRINTED VALUE RIGHT AFTER < OR </ (M1 Part 1, P1-Q1 A). Read as
            // text until 2026-10-21, so the tag it made was never checked:
            // `<{x}>` with x = `img src=x onerror=...` drew the img (probe P1).
            $named = $after === '/' ? ($this->text[$lt + 2] ?? '') : $after;

            if ($named === self::PRINTED || $named === self::MARKUP)
                {
                throw SheetError::at(
                    $this->lineAt($lt),
                    'A tag\'s name is written in the sheet, never printed: a printed value right after < could make it'
                        . ' any tag at all. To show a < before a printed value, write &lt;.',
                    $this->where
                );
                }

            if ($after !== '/' && !ctype_alpha($after))
                {
                $at = $lt + 1;
                continue;
                }

            $closing = $after === '/';
            $read    = $lt + 1 + ($closing ? 1 : 0);
            $name    = '';

            while ($read < $length && (ctype_alnum($this->text[$read]) || $this->text[$read] === '-'))
                {
                $name .= $this->text[$read];
                ++$read;
                }

            if ($name === '')
                {
                $at = $lt + 1;
                continue;
                }

            $this->tag(strtolower($name), $lt, $allowed);

            $at = $closing ? $read : $this->attributes($read, $length);
            }
        }

    /**
     * Is this tag allowed in this slot, and if not, which of the three reasons.
     *
     * THE ORDER MATTERS. A <script> is refused with its reason before it is
     * reported as absent from a list, because "not on the allowlist" is true
     * and useless — the author knows they wrote a script tag, and what they
     * need is why the format will not carry one.
     *
     * A FLOW TAG IN A PHRASING SLOT IS THE THIRD CASE AND GETS ITS OWN
     * SENTENCE. `<div>` in verse.before is not an author reaching for
     * something exotic; it is the single commonest mistake this check exists
     * for, and the message names the repair.
     *
     * @param array<int,string> $allowed
     */
    private function tag(string $name, int $offset, array $allowed): void
        {
        if (in_array($name, $allowed, true))
            {
            return;
            }

        $line = $this->lineAt($offset);

        if (isset(self::REFUSED[$name]))
            {
            throw SheetError::at(
                $line,
                '<' . $name . '> is refused in every slot: ' . self::REFUSED[$name],
                $this->where
            );
            }

        if ($allowed === [])
            {
            throw SheetError::at(
                $line,
                '<' . $name . '> cannot go in ' . $this->slot . ': that slot takes no markup at all.'
                    . ' A stylesheet or script is a file the site links itself, with an address a sheet'
                    . ' cannot know.',
                $this->where
            );
            }

        // A TABLE (1.10.0), written somewhere other than a page kind
        // registered `page`. Its own sentence: a table is not a page's
        // structure, and the author needs to know where one may go.
        if (in_array($name, self::TABLE, true))
            {
            throw SheetError::at(
                $line,
                $this->page
                    ? '<' . $name . '> cannot go in ' . $this->slot . ': a table is written only on a page kind'
                        . ' registered with the markup category `page`, and this one is not.'
                    : '<' . $name . '> cannot go in ' . $this->slot . ': a table is written only in a {page} block'
                        . ' of a kind registered with the markup category `page`, never in a slot.',
                $this->where
            );
            }

        // A PAGE'S OWN ELEMENTS, written somewhere a page is not drawn, or
        // in a page kind registered without them.
        if (in_array($name, self::CATEGORIES['page'], true) && !in_array($name, self::CATEGORIES['flow'], true))
            {
            throw SheetError::at(
                $line,
                $this->page
                    ? '<' . $name . '> cannot go in ' . $this->slot . ': it is part of a whole page\'s structure,'
                        . ' and this page kind is not registered with the markup category `page`.'
                    : '<' . $name . '> cannot go in ' . $this->slot . ': it is part of a whole page\'s structure,'
                        . ' so only a {page} block may write it, never a slot.',
                $this->where
            );
            }

        if ($this->page && in_array($name, self::CATEGORIES['flow'], true))
            {
            throw SheetError::at(
                $line,
                '<' . $name . '> cannot go in ' . $this->slot . ': the host draws that page inside a paragraph,'
                    . ' so it takes phrasing markup only. Use <span>, which may be styled as a block.',
                $this->where
            );
            }

        if (in_array($name, self::CATEGORIES['flow'], true))
            {
            throw SheetError::at(
                $line,
                '<' . $name . '> cannot go in ' . $this->slot
                    . ': that slot is drawn inside a paragraph, and a <' . $name
                    . '> there closes the paragraph out from under the text, which breaks the styling'
                    . ' of everything after it. Use <span>, which may be styled as a block.',
                $this->where
            );
            }

        throw SheetError::at(
            $line,
            '<' . $name . '> is not a tag a sheet may write. In ' . $this->slot . ' the tags are: '
                . implode(', ', $allowed) . '.',
            $this->where
        );
        }

    /**
     * The attributes of one opening tag, up to its `>`.
     *
     * @return int where the scan resumes
     */
    private function attributes(int $at, int $length): int
        {
        while ($at < $length)
            {
            while ($at < $length && ctype_space($this->text[$at]))
                {
                ++$at;
                }

            if ($at >= $length)
                {
                return $at;
                }

            $char = $this->text[$at];

            if ($char === '>')
                {
                return $at + 1;
                }

            if ($char === self::PART)
                {
                $this->partInTag($at);
                }

            if ($char === self::SLOT)
                {
                $this->slotInTag($at);
                }

            // A PRINTED VALUE WHERE AN ATTRIBUTE'S NAME GOES (M1 Part 1,
            // P1-Q1 A). Skipped until 2026-10-21, so `<a {x}>` with x =
            // `onclick=...` drew the on... attribute (probe P2).
            if ($char === self::PRINTED || $char === self::MARKUP)
                {
                throw SheetError::at(
                    $this->lineAt($at),
                    'An attribute\'s name is written in the sheet, never printed: a printed value there could add any'
                        . ' attribute, an on… one included. Print a value only inside a quoted value: title="{x}".',
                    $this->where
                );
                }

            if ($char === '/')
                {
                ++$at;
                continue;
                }

            $start = $at;
            $name  = '';

            while ($at < $length
                && (ctype_alnum($this->text[$at]) || strpos('-_:', $this->text[$at]) !== false))
                {
                $name .= $this->text[$at];
                ++$at;
                }

            if ($name === '')
                {
                ++$at;
                continue;
                }

            [$value, $at, $from, $quoted] = $this->attributeValue($at, $length);

            $this->attribute(strtolower($name), $value, $start, $from, $quoted);
            }

        return $at;
        }

    /**
     * `="…"`, `='…'` or a bare run, and an empty string when there is no `=`.
     *
     * Also where the value starts in the flattened text, and whether it was
     * quoted (M1 Part 1): a printed value is escaped, and escaping keeps it
     * inside quotes only.
     *
     * @return array{0:string,1:int,2:int,3:bool}
     */
    private function attributeValue(int $at, int $length): array
        {
        while ($at < $length && ctype_space($this->text[$at]))
            {
            ++$at;
            }

        if ($at >= $length || $this->text[$at] !== '=')
            {
            return ['', $at, $at, true];
            }

        ++$at;

        while ($at < $length && ctype_space($this->text[$at]))
            {
            ++$at;
            }

        if ($at >= $length)
            {
            return ['', $at, $at, true];
            }

        $quote = $this->text[$at];

        if ($quote === '"' || $quote === "'")
            {
            $end = strpos($this->text, $quote, $at + 1);

            if ($end === false)
                {
                return [substr($this->text, $at + 1), $length, $at + 1, true];
                }

            return [substr($this->text, $at + 1, $end - $at - 1), $end + 1, $at + 1, true];
            }

        $from  = $at;
        $value = '';

        while ($at < $length && !ctype_space($this->text[$at]) && $this->text[$at] !== '>')
            {
            $value .= $this->text[$at];
            ++$at;
            }

        return [$value, $at, $from, false];
        }

    /**
     * One attribute, by name and then by value.
     *
     * EVERY on… ATTRIBUTE IS REFUSED BY THE PREFIX rather than by a list.
     * There are eighty of them, browsers add more, and a list is a thing that
     * goes out of date silently — which for this one means arbitrary script
     * running in the reader's browser on the site's own origin.
     */
    private function attribute(string $name, string $value, int $offset, int $from = 0, bool $quoted = true): void
        {
        if (str_contains($value, self::PART))
            {
            $this->partInTag($offset);
            }

        if (str_contains($value, self::SLOT))
            {
            $this->slotInTag($offset);
            }

        $this->printedValue($name, $value, $offset, $quoted);

        if (strncmp($name, 'on', 2) === 0 && strlen($name) > 2)
            {
            throw SheetError::at(
                $this->lineAt($offset),
                '`' . $name . '` is not an attribute a sheet may write: an on… attribute holds code,'
                    . ' and the whole reason a plugin is a sheet is that nothing in it executes.',
                $this->where
            );
            }

        if (!in_array($name, self::ATTRIBUTES, true))
            {
            throw SheetError::at(
                $this->lineAt($offset),
                '`' . $name . '` is not an attribute a sheet may write. The attributes are: '
                    . implode(', ', self::ATTRIBUTES) . '.',
                $this->where
            );
            }

        if ($name !== 'href' && $name !== 'src')
            {
            return;
            }

        $this->address($name, $value, $offset, $from);
        }

    /**
     * A printed value inside an attribute's value: quoted, and text (M1 Part
     * 1, P1-Q1 A, Danny 2026-10-21).
     *
     * UNQUOTED, escaping cannot hold it: escape() leaves spaces and `=`, so
     * `class={x}` with x = `y onclick=...` drew the on... attribute (probe P3).
     *
     * MARKUP, it is not escaped at all: sanitize() passes the text between
     * tags through as it stands, quotes included, so `class="{x|sanitize}"`
     * with x = `" onmouseover="...` ended the quotes (probe P4).
     */
    private function printedValue(string $name, string $value, int $offset, bool $quoted): void
        {
        if (!$quoted && (str_contains($value, self::PRINTED) || str_contains($value, self::MARKUP)))
            {
            throw SheetError::at(
                $this->lineAt($offset),
                'Put the value of `' . $name . '` in quotes: a printed value is made safe only inside quotes, and'
                    . ' without them it could end the attribute and start another.',
                $this->where
            );
            }

        if (str_contains($value, self::MARKUP))
            {
            throw SheetError::at(
                $this->lineAt($offset),
                'The value of `' . $name . '` is printed with a filter that makes markup (|sanitize, or a host filter'
                    . ' that returns markup). Markup belongs between tags, never inside one: in a value it could end'
                    . ' the quotes. Drop the filter here; the value is escaped as text.',
                $this->where
            );
            }
        }

    /**
     * An href or src: where it can go is fixed by what the sheet wrote (M1
     * Part 1, P1-Q2 and P1-Q3 A, Danny 2026-10-21).
     *
     *   AN {if}, {unless} OR {each} INSIDE IT is refused: this check reads
     *   both arms joined together and the page gets one (probe P5).
     *   ONLY WRITTEN TEXT: the scheme floor, as before; and if it names a
     *   scheme or starts //, it is listed for the host to accept at draw time.
     *   ONE PRINTED VALUE AND NOTHING ELSE: the print is marked, and the
     *   walker hands its value to the host (probe P7).
     *   WRITTEN TEXT, THEN PRINTED VALUES: the written start must fix where
     *   the address goes (ADDRESS_STARTS); `/` alone does not (probe P6).
     *   A PRINTED VALUE FIRST, THEN TEXT: refused as the last.
     */
    private function address(string $name, string $value, int $offset, int $from): void
        {
        $line = $this->lineAt($offset);
        $end  = $from + strlen($value);

        foreach ($this->bounds as $bound)
            {
            if ($bound >= $from && $bound <= $end)
                {
                throw SheetError::at(
                    $line,
                    'An address is written in one piece: an {if}, {unless} or {each} inside a `' . $name . '` is refused,'
                        . ' because the page gets only one arm and this check reads them joined together. Put the'
                        . ' {if} around the whole tag instead.',
                    $this->where
                );
                }
            }

        $first = strpos($value, self::PRINTED);

        if ($first === false)
            {
            $this->floor($name, $value, $line);

            $probe = self::probe($value);

            if (preg_match('~^[a-z][a-z0-9+.\-]*:~i', $probe) === 1 || preg_match('~^[/\\\\]{2}~', $probe) === 1)
                {
                $this->addresses[] = [
                    'line'      => $line,
                    'url'       => trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                    'attribute' => $name,
                ];
                }

            return;
            }

        if (trim($value, " \t\n\r\f") === self::PRINTED)
            {
            $this->marks[$this->prints[$from + $first]] = $name;

            return;
            }

        $start = substr($value, 0, $first);
        $probe = self::probe($start);

        if ($probe !== '')
            {
            $this->floor($name, $start, $line);

            foreach (self::ADDRESS_STARTS as $pattern)
                {
                if (preg_match($pattern, $probe) === 1)
                    {
                    if (preg_match('~^[a-z][a-z0-9+.\-]*:~i', $probe) === 1)
                        {
                        $this->addresses[] = [
                            'line'      => $line,
                            'url'       => trim(html_entity_decode($start, ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                            'attribute' => $name,
                        ];
                        }

                    return;
                    }
                }
            }

        throw SheetError::at(
            $line,
            $probe === ''
                ? 'This `' . $name . '` starts with a printed value and goes on with more: only a printed value that'
                    . ' is the whole address can be checked. Print the whole address as one value, or start it with'
                    . ' written text: /name/, ./, ../, ?, # or a full scheme://host/.'
                : 'The written start of this `' . $name . '`, `' . $start . '`, does not fix where it goes, so the'
                    . ' printed value after it could send it to another site or make it script. Start with /name/,'
                    . ' ./, ../, ?, # or a full scheme://host/, or print the whole address as one value.',
            $this->where
        );
        }

    /** The scheme floor on written text, with the message it has always had. */
    private function floor(string $name, string $value, int $line): void
        {
        $scheme = self::refusedScheme($value);

        if ($scheme !== null)
            {
            throw SheetError::at(
                $line,
                'A `' . $name . '` may not begin `' . rtrim($scheme, ':')
                    . ':` — that is code in the place an address belongs.',
                $this->where
            );
            }
        }

    /**
     * A part inside a tag: refused (G4 step 7b, agreed with L830 2026-10-05).
     *
     * A part is a whole piece of the host's markup, a form or a verse, and is
     * placed between tags. In an attribute it would put unescaped host markup
     * inside a quoted value, where it could end the quote; there is no reading
     * of a part as an attribute that is not that.
     */
    private function partInTag(int $offset): void
        {
        throw SheetError::at(
            $this->lineAt($offset),
            'A {part} cannot sit inside a tag: it is markup the host draws whole, so it goes between tags,'
                . ' never in an attribute or its value.',
            $this->where
        );
        }

    /**
     * A {slot} inside a tag: refused (1.11.0), for a part's reason. What the
     * host prints there is whole markup, and in an attribute it could end
     * the quotes.
     */
    private function slotInTag(int $offset): void
        {
        throw SheetError::at(
            $this->lineAt($offset),
            'A {slot} cannot sit inside a tag: what is added to a slot is markup, so it goes between tags,'
                . ' never in an attribute or its value.',
            $this->where
        );
        }

    /**
     * The line the first thing that is not whitespace sits on.
     *
     * For a fault about the body as a whole rather than about one tag. The
     * body's own opening line would name the `{on head}` tag, which is not
     * where the author wrote the thing being refused.
     */
    private function firstReal(): int
        {
        $seen = 0;

        foreach ($this->segments as $segment)
            {
            $body = str_replace([self::PRINTED, self::MARKUP], 'x', $segment['text']);

            if (trim($body) !== '')
                {
                $at = strlen($body) - strlen(ltrim($body));

                return $segment['line'] + substr_count(substr($body, 0, $at), "\n");
                }

            $seen += strlen($segment['text']);
            }

        return $this->segments === [] ? 0 : $this->segments[0]['line'];
        }

    /**
     * Which line of the sheet an offset in the flattened text falls on.
     *
     * The segment carries the line its TOKEN began on, which is usually the
     * newline ending the tag above it, so the newlines inside the segment up
     * to this point are added. cbs-grammar.ebnf §7; job 400 proves it.
     */
    private function lineAt(int $offset): int
        {
        $seen = 0;

        foreach ($this->segments as $segment)
            {
            $length = strlen($segment['text']);

            if ($offset < $seen + $length)
                {
                return $segment['line']
                     + substr_count(substr($segment['text'], 0, $offset - $seen), "\n");
                }

            $seen += $length;
            }

        $last = end($this->segments);

        return $last === false ? 0 : $last['line'];
        }
    }
