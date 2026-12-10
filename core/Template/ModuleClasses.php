<?php
declare(strict_types=1);

namespace Bfm\Core\Template;

/**
 * The class names a module's pages may use and every theme styles (M3 Part
 * 7a, Q11 A; vocabulary.md section 20).
 *
 * A module ships no stylesheet (Q11 B refused), and core never names a
 * module's own classes (core never references modules). So a module's page
 * looks right in every theme only through classes the themes promise to
 * style: Bootstrap 5.3's few listed here, which the default theme loads first
 * and feeds from the settings (tokens.css's hand-over block, app.css), and
 * the site's own two. A module may write any other class too (Learning's
 * `total`, Records' `records-note`): those are for a theme to style if it
 * wishes, and nothing promises that one will.
 *
 * Every theme loads on top of the default theme's stylesheets (M3 Part 1,
 * Q6 A), so the check is that the stylesheets a theme ends up with name each
 * listed class in a selector: template-check rule 13 runs unstyled() on every
 * installed theme, and template-selftest on the default and the test theme.
 * Nothing here is run or fetched; it reads text.
 */
final class ModuleClasses
	{
	/**
	 * Every listed class, with what a module's page uses it for. The order is
	 * vocabulary.md section 20's.
	 */
	public const NAMES = [
		// Tables (vocabulary.md section 6: a site or project page may write <table>).
		'table'             => 'a table: on its box, a line under each row, column headings in the quieter text color',
		'table-responsive'  => 'a <div> around a table, which then scrolls sideways inside its box when it is wider than the screen',
		'text-end'          => 'text set to the right (numbers in a table column)',
		'text-nowrap'       => 'text kept on one line',
		// Boxes.
		'card'              => 'a box on the page, its edge in the settings\' line color (a quiz\'s question)',
		'card-body'         => 'the inside of a card, with the box\'s inner space',
		// Notices.
		'alert'             => 'a notice box; with one of the four tones below',
		'alert-info'        => 'a notice that informs',
		'alert-success'     => 'a notice that something is done',
		'alert-warning'     => 'a notice that asks for care (the note box\'s colors)',
		'alert-danger'      => 'a notice of a problem',
		// Badges.
		'badge'             => 'a small pill beside words (a state: finished, not yet); with one of the five tones below',
		'text-bg-secondary' => 'a quiet badge (not yet, none)',
		'text-bg-success'   => 'a good badge (finished, passed)',
		'text-bg-warning'   => 'a badge that asks for care (due soon)',
		'text-bg-danger'    => 'a badge for a problem (overdue)',
		'text-bg-info'      => 'a badge that informs',
		// Links drawn as buttons (a sheet writes no form of its own: forms are the site's).
		'btn'               => 'a link drawn as a button; with btn-primary or btn-secondary',
		'btn-primary'       => 'the page\'s main button (one a page)',
		'btn-secondary'     => 'any other button',
		'btn-sm'            => 'a smaller button (beside a line: Change)',
		// Text.
		'text-muted'        => 'text in the quieter color (a line saying what a page is for)',
		'small'             => 'smaller text',
		'list-unstyled'     => 'a list with no bullets or numbers and no indent (a list of boxes)',
		'visually-hidden'   => 'words for screen readers only (a column heading over a column of links)',
		// The site's own.
		'note'              => 'the note box, in the settings\' note colors: a remark the reader should not miss',
		'no-print'          => 'left out when the page is printed (a "how to print" line; vocabulary.md section 6)',
		];

	/**
	 * The listed classes the default theme's app.css names itself, feeding
	 * them from the settings (Bootstrap's own colors for them are fixed in
	 * its file, or would draw them on the page's gray). The rest take their
	 * colors through tokens.css's hand-over block (text-muted) or have none.
	 */
	public const FED = [
		'table', 'table-responsive', 'card', 'card-body',
		'alert', 'alert-info', 'alert-success', 'alert-warning', 'alert-danger',
		'badge', 'text-bg-secondary', 'text-bg-success', 'text-bg-warning', 'text-bg-danger', 'text-bg-info',
		'btn', 'btn-primary', 'btn-secondary', 'btn-sm',
		'note', 'no-print',
		];

	/**
	 * The listed classes that no selector in $sheets names (texts, in load
	 * order: the default theme's, then a theme's own). A class counts when a
	 * selector names it as a whole class (`.card`, `li.card`, `.card:hover`;
	 * not `.card-body` for `card`); comments and declarations do not count.
	 *
	 * @param list<string> $sheets
	 * @return list<string>
	 */
	public static function unstyled(array $sheets): array
		{
		$selectors = '';

		foreach ($sheets as $css)
			{
			$css = (string) preg_replace('~/\*.*?\*/~s', ' ', $css);

			// Every prelude: the text before a {, after the last { or }.
			if (preg_match_all('~([^{}]+)\{~', $css, $m) > 0)
				{
				$selectors .= "\n" . implode("\n", $m[1]);
				}
			}

		$out = [];

		foreach (array_keys(self::NAMES) as $name)
			{
			if (preg_match('~(?<!\\\\)\.' . preg_quote($name, '~') . '(?![\w-])~', $selectors) !== 1)
				{
				$out[] = $name;
				}
			}

		return $out;
		}

	public static function has(string $name): bool
		{
		return isset(self::NAMES[$name]);
		}
	}
