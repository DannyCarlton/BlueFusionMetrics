<?php
declare(strict_types=1);

namespace Bfm\Core\Template;

/**
 * The theme settings check (M3 Part 3, Q9 A): every theme defines every
 * setting, light and dark, and its text can be read.
 *
 * The settings live in a theme's stylesheets (public/themes/default/css/
 * tokens.css documents the blocks) in three blocks, found by their exact
 * selectors:
 *
 *   light    :root { ... }
 *   dark     :root[data-bs-theme="dark"] { ... }                 (a person chose Dark)
 *   device   :root:not([data-bs-theme="light"]) { ... } inside the
 *            prefers-color-scheme dark media query             (Same as my device)
 *
 * A theme other than the default is read on top of the default's (its files
 * load after the default's, so the merged values are what a page shows).
 *
 * What is refused, each fault naming the setting, both colors and the figure:
 *   - a setting missing from the light block, or (dark themes) the dark block
 *   - the dark and device blocks holding different values
 *   - a setting whose value is not one plain value: var(), color-mix(),
 *     calc() and the like inside a setting cannot be checked
 *   - a color that is not #rgb, #rrggbb or #rrggbbaa (named colors, rgb())
 *   - (LOOK Part 7) a size that is a bare 0: calc() drops a rule that takes
 *     a length from it, and boxes lose their inner space
 *   - text against a background it is used on below 4.5 to 1, or below
 *     3 to 1 for large text, marks, the focus outline and project colors
 *     (WCAG 1.4.3 and 1.4.11, as c1-selftest checked the project colors)
 *   - (M3 Part 8a) a dark theme other than the default that sets a color
 *     or shadow in its own light block and not in its own dark block: the
 *     default's dark block (:root[data-bs-theme="dark"]) outweighs a plain
 *     :root, so Dark would keep the default's color beside the theme's
 *     others. Found with the color sample (4f): read block by block over
 *     the merged values, such a theme passed.
 *
 * A theme's own settings (LOOK Part 6b), for what the standard ones do not
 * have, a gradient's other end above all:
 *   --bfm-<setting>-2 to -9   another shade of a background setting. All that
 *            is read on the one is checked on each of these too, so the words
 *            on a gradient between them are readable at both its ends.
 *   --bfm-own-<name>          anything else. Where there is --bfm-own-<name>-ink,
 *            <name> is a background: its -ink, -muted, -link and -bad are
 *            checked on it and on its -2 to -9.
 *   --bfm-own-menu-<name>     a mark drawn on the side menu (an icon): it is
 *            checked at 3 to 1 on the menu, on the line you are on, and on
 *            the -2 to -9 of both (LOOK Part 6c). A see-through one is a
 *            light laid over the menu: FourColors weakens it where the
 *            menu's words could not be read through it.
 * Each that is a color is in all three blocks, the two dark ones the same.
 *
 * Reads text only: no stylesheet is run or fetched. template-check rule 13
 * runs it on every installed theme; the Look tab (Part 6) on choosing one.
 */
final class ThemeTokens
	{
	/** Colors every theme defines in both blocks. */
	public const COLORS = [
		'--bfm-bg', '--bfm-surface', '--bfm-surface-sunk', '--bfm-inverse',
		'--bfm-ink', '--bfm-ink-muted', '--bfm-ink-inverse',
		'--bfm-line', '--bfm-line-strong', '--bfm-line-inverse',
		'--bfm-accent', '--bfm-accent-ink', '--bfm-link', '--bfm-link-hover', '--bfm-focus',
		'--bfm-ok', '--bfm-ok-ink', '--bfm-ok-soft', '--bfm-warn', '--bfm-warn-ink', '--bfm-warn-soft',
		'--bfm-bad', '--bfm-bad-ink', '--bfm-bad-soft', '--bfm-info', '--bfm-info-ink', '--bfm-info-soft',
		'--bfm-note-bg', '--bfm-note-line', '--bfm-note-ink',
		'--bfm-bar-bg', '--bfm-bar-ink', '--bfm-bar-link', '--bfm-bar-link-hover', '--bfm-bar-line', '--bfm-bar-muted',
		'--bfm-menu-bg', '--bfm-menu-ink', '--bfm-menu-link', '--bfm-menu-link-hover', '--bfm-menu-muted', '--bfm-menu-line', '--bfm-menu-here',
		'--bfm-mark', '--bfm-count-bg', '--bfm-count-ink', '--bfm-logo-bg',
		'--bfm-project-red', '--bfm-project-orange', '--bfm-project-amber', '--bfm-project-yellow', '--bfm-project-lime',
		'--bfm-project-green', '--bfm-project-teal', '--bfm-project-cyan', '--bfm-project-blue', '--bfm-project-indigo',
		'--bfm-project-purple', '--bfm-project-gray',
		];

	/** Shadows: in both blocks, checked for presence and plainness only. */
	public const SHADOWS = ['--bfm-shadow-1', '--bfm-shadow-2', '--bfm-shadow-3'];

	/** Sizes, fonts and timing: in the light block (they do not change with dark). */
	public const SIZES = [
		'--bfm-font', '--bfm-font-head', '--bfm-font-mono',
		'--bfm-text-xs', '--bfm-text-sm', '--bfm-text-base', '--bfm-text-lg', '--bfm-h1', '--bfm-h2', '--bfm-h3',
		'--bfm-line-height', '--bfm-line-height-tight', '--bfm-focus-width',
		'--bfm-frame-width', '--bfm-menu-width', '--bfm-side-width', '--bfm-page-width', '--bfm-column-width',
		'--bfm-box-pad', '--bfm-head-bar-height', '--bfm-head-bar-size', '--bfm-side-bar-height', '--bfm-side-bar-size',
		'--bfm-space-1', '--bfm-space-2', '--bfm-space-3', '--bfm-space-4', '--bfm-space-6',
		'--bfm-radius-sm', '--bfm-radius', '--bfm-radius-lg',
		'--bfm-duration-fast', '--bfm-duration', '--bfm-ease',
		];

	public const TEXT = 4.5;

	/** How the name of a theme's own mark on the menu begins. */
	public const ON_MENU = '--bfm-own-menu-';

	public const MARK = 3.0;

	/**
	 * [foreground, background, minimum]: each text color against each
	 * background it is drawn on.
	 *
	 * @return list<array{0:string, 1:string, 2:float}>
	 */
	public static function pairs(): array
		{
		$t = self::TEXT;
		$m = self::MARK;
		$out = [];

		foreach (['--bfm-bg', '--bfm-surface', '--bfm-surface-sunk'] as $bg)
			{
			foreach (['--bfm-ink', '--bfm-ink-muted', '--bfm-link', '--bfm-ok', '--bfm-warn', '--bfm-bad', '--bfm-info'] as $fg)
				{
				$out[] = [$fg, $bg, $t];
				}

			$out[] = ['--bfm-link-hover', $bg, $t];
			$out[] = ['--bfm-focus', $bg, $m];
			$out[] = ['--bfm-accent', $bg, $m];
			}

		$out[] = ['--bfm-ink-inverse', '--bfm-inverse', $t];
		$out[] = ['--bfm-accent-ink', '--bfm-accent', $t];

		foreach (['ok', 'warn', 'bad', 'info'] as $tone)
			{
			$out[] = ['--bfm-' . $tone . '-ink', '--bfm-' . $tone, $t];
			$out[] = ['--bfm-' . $tone, '--bfm-' . $tone . '-soft', $t];
			$out[] = ['--bfm-ink', '--bfm-' . $tone . '-soft', $t];
			}

		$out[] = ['--bfm-note-ink', '--bfm-note-bg', $t];

		// The top bar (M3 Part 5a): its name, links and the person's name on
		// its own color; its focus outline is drawn in --bfm-bar-ink.
		foreach (['--bfm-bar-ink', '--bfm-bar-link', '--bfm-bar-link-hover', '--bfm-bar-muted'] as $fg)
			{
			$out[] = [$fg, '--bfm-bar-bg', $t];
			}

		// The side menu (LOOK Part 3): its words on its own color, and on the
		// patch behind the page you are on and the link under the pointer;
		// that page's mark, and the count of unread notifications.
		foreach (['--bfm-menu-ink', '--bfm-menu-link', '--bfm-menu-link-hover'] as $fg)
			{
			$out[] = [$fg, '--bfm-menu-bg', $t];
			$out[] = [$fg, '--bfm-menu-here', $t];
			}

		$out[] = ['--bfm-menu-muted', '--bfm-menu-bg', $t];
		$out[] = ['--bfm-mark', '--bfm-menu-here', $m];
		$out[] = ['--bfm-count-ink', '--bfm-count-bg', $t];

		foreach (self::COLORS as $c)
			{
			if (str_starts_with($c, '--bfm-project-'))
				{
				$out[] = [$c, '--bfm-surface', $m];
				}
			}

		return $out;
		}

	/**
	 * The pairs a theme's own settings add to pairs() (LOOK Part 6b), from the
	 * names it uses.
	 *
	 * @param list<string> $names every setting's name
	 * @return list<array{0:string, 1:string, 2:float}>
	 */
	public static function ownPairs(array $names): array
		{
		$out    = [];
		$shades = [];

		foreach ($names as $name)
			{
			if (preg_match('/\A(--bfm-[a-z][a-z-]*)-[2-9]\z/', $name, $m) === 1)
				{
				$shades[$m[1]][] = $name;
				}
			}

		foreach (self::pairs() as [$fg, $bg, $min])
			{
			foreach ($shades[$bg] ?? [] as $shade)
				{
				$out[] = [$fg, $shade, $min];
				}
			}

		foreach ($names as $name)
			{
			if (str_starts_with($name, self::ON_MENU) && preg_match('/-(ink|muted|link|bad)\z/', $name) !== 1 && !in_array($name . '-ink', $names, true))
				{
				foreach (['--bfm-menu-bg', '--bfm-menu-here'] as $on)
					{
					foreach (array_merge([$on], $shades[$on] ?? []) as $bg)
						{
						$out[] = [$name, $bg, self::MARK];
						}
					}
				}

			if (preg_match('/\A(--bfm-own-[a-z][a-z-]*)-ink\z/', $name, $m) !== 1)
				{
				continue;
				}

			foreach (['ink', 'muted', 'link', 'bad'] as $words)
				{
				if (in_array($m[1] . '-' . $words, $names, true))
					{
					foreach (array_merge(in_array($m[1], $names, true) ? [$m[1]] : [], $shades[$m[1]] ?? []) as $bg)
						{
						$out[] = [$m[1] . '-' . $words, $bg, self::TEXT];
						}
					}
				}
			}

		return $out;
		}

	/**
	 * The settings of $blocks that are not the standard ones and hold a color
	 * in one of the blocks.
	 *
	 * @param array{light:array<string,string>, dark:array<string,string>, device:array<string,string>} $blocks
	 * @return list<string>
	 */
	private static function ownColors(array $blocks): array
		{
		$out = [];

		foreach ($blocks as $values)
			{
			foreach ($values as $name => $value)
				{
				if (str_starts_with($name, '--bfm-') && self::rgba($value) !== null
					&& !in_array($name, self::COLORS, true) && !in_array($name, self::SHADOWS, true) && !in_array($name, self::SIZES, true))
					{
					$out[$name] = true;
					}
				}
			}

		return array_keys($out);
		}

	/**
	 * The three blocks of one stylesheet's text.
	 *
	 * @return array{light:array<string,string>, dark:array<string,string>, device:array<string,string>}
	 */
	public static function blocks(string $css): array
		{
		$css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
		$out = ['light' => [], 'dark' => [], 'device' => []];
		$len = strlen($css);
		$i   = 0;

		// A small walk over the top level: selector { body }, and @media
		// (...) { selector { body } ... } one level down.
		while ($i < $len)
			{
			$open = strpos($css, '{', $i);

			if ($open === false)
				{
				break;
				}

			$selector = self::norm(substr($css, $i, $open - $i));
			$close    = self::matching($css, $open);
			$body     = substr($css, $open + 1, $close - $open - 1);
			$i        = $close + 1;

			if (str_starts_with($selector, '@media'))
				{
				if (preg_match('~\A@media\s*\(\s*prefers-color-scheme\s*:\s*dark\s*\)\z~', $selector) !== 1)
					{
					continue;
					}

				$j = 0;
				$n = strlen($body);

				while ($j < $n)
					{
					$o = strpos($body, '{', $j);

					if ($o === false)
						{
						break;
						}

					$inner = self::norm(substr($body, $j, $o - $j));
					$c     = self::matching($body, $o);

					if ($inner === ':root:not([data-bs-theme="light"])')
						{
						$out['device'] = self::declarations(substr($body, $o + 1, $c - $o - 1)) + $out['device'];
						}

					$j = $c + 1;
					}

				continue;
				}

			if ($selector === ':root')
				{
				// The hand-over block (values that are var()) is not settings.
				foreach (self::declarations($body) as $name => $value)
					{
					if (str_starts_with($name, '--bfm-'))
						{
						$out['light'][$name] = $value;
						}
					}
				}
			elseif ($selector === ':root[data-bs-theme="dark"]')
				{
				$out['dark'] = array_merge($out['dark'], self::declarations($body));
				}
			}

		return $out;
		}

	/**
	 * Every fault of a theme whose stylesheets are $sheets (texts, in load
	 * order: the default theme's first, then the theme's own). $base is how
	 * many of them are the default theme's (0: all of them are one theme's);
	 * the sheets after those are the theme's own, read for the light-only
	 * rule.
	 *
	 * @param list<string> $sheets
	 * @return list<string>
	 */
	public static function check(array $sheets, bool $dark, int $base = 0): array
		{
		$merged = ['light' => [], 'dark' => [], 'device' => []];
		$own    = ['light' => [], 'dark' => [], 'device' => []];

		foreach (array_values($sheets) as $i => $css)
			{
			foreach (self::blocks($css) as $which => $values)
				{
				$merged[$which] = array_merge($merged[$which], $values);

				if ($base > 0 && $i >= $base)
					{
					$own[$which] = array_merge($own[$which], $values);
					}
				}
			}

		$faults    = [];
		$ownColors = self::ownColors($merged);

		// The light-only rule (M3 Part 8a): what the theme changes in light it changes in Dark too.
		if ($dark && $base > 0)
			{
			foreach (array_merge(self::COLORS, self::SHADOWS, $ownColors) as $name)
				{
				if (isset($own['light'][$name]) && !isset($own['dark'][$name]))
					{
					$faults[] = $name . ' is set in the theme\'s own light block (:root) but not in its dark block (:root[data-bs-theme="dark"]):'
						. ' in Dark it would keep ' . (in_array($name, $ownColors, true) ? 'the light one' : 'the default theme\'s ' . ($merged['dark'][$name] ?? 'color')) . '. A theme sets each color it'
						. ' changes in both blocks, and the same in the device block.';
					}
				}
			}

		foreach (array_merge(self::COLORS, self::SHADOWS, self::SIZES, $ownColors) as $name)
			{
			if (!isset($merged['light'][$name]))
				{
				$faults[] = $name . ' is not set in the light block (:root).';
				}
			}

		if ($dark)
			{
			foreach (array_merge(self::COLORS, self::SHADOWS, $ownColors) as $name)
				{
				if (!isset($merged['dark'][$name]))
					{
					if (in_array($name, $ownColors, true) && $base > 0)
						{
						continue;   // said above, by the light-only rule
						}

					$faults[] = $name . ' is not set in the dark block (:root[data-bs-theme="dark"]).';
					}
				elseif (($merged['device'][$name] ?? null) !== $merged['dark'][$name])
					{
					$faults[] = $name . ' is ' . $merged['dark'][$name] . ' in the dark block and '
						. ($merged['device'][$name] ?? 'not set') . ' in the device block (:root:not([data-bs-theme="light"]) in the'
						. ' prefers-color-scheme: dark media query); the two must be the same.';
					}
				}
			}

		$modes = $dark ? ['light', 'dark'] : ['light'];

		foreach ($modes as $mode)
			{
			$values = $mode === 'light' ? $merged['light'] : $merged['dark'] + $merged['light'];

			foreach ($values as $name => $value)
				{
				if (preg_match('~\b(var|color-mix|calc|env|attr|light-dark)\s*\(~i', $value) === 1)
					{
					$faults[] = $name . ' (' . $mode . ') is ' . $value . ': a setting holds one plain value, not var(), calc() or color-mix().';
					}
				elseif ((in_array($name, self::COLORS, true) || in_array($name, $ownColors, true)) && self::rgba($value) === null)
					{
					$faults[] = $name . ' (' . $mode . ') is ' . $value . ': a color is written #rgb, #rrggbb or #rrggbbaa.';
					}
				elseif ($mode === 'light' && $value === '0' && in_array($name, self::SIZES, true))
					{
					$faults[] = $name . ' is 0: write 0px. The stylesheets reckon with it, and a sum with a bare 0 in it is thrown away whole.';
					}
				}

			foreach (array_merge(self::pairs(), self::ownPairs(array_keys($values))) as [$fg, $bg, $min])
				{
				$a = isset($values[$fg]) ? self::rgba($values[$fg]) : null;
				$b = isset($values[$bg]) ? self::rgba($values[$bg]) : null;

				if ($a === null || $b === null || $a[3] < 1.0 || $b[3] < 1.0)
					{
					continue;
					}

				$ratio = self::ratio($a, $b);

				if ($ratio + 1e-9 < $min)
					{
					$faults[] = $fg . ' ' . $values[$fg] . ' on ' . $bg . ' ' . $values[$bg] . ' (' . $mode . ') is '
						. number_format(floor($ratio * 100) / 100, 2) . ' to 1; it needs ' . number_format($min, 1) . ' to 1.';
					}
				}
			}

		return $faults;
		}

	/**
	 * Colors written outside the settings blocks (M3 Part 3b): every color
	 * a page shows comes from a setting. Allowed: the three settings blocks,
	 * @media print (a printed page is black on white whatever the theme),
	 * the forced-colors system colors (Canvas, CanvasText) and comments.
	 *
	 * @return list<string> "line N: the color"
	 */
	public static function strayColors(string $css): array
		{
		$blank = static fn (array $m): string => (string) preg_replace('/[^\n]/', ' ', $m[0]);
		$text  = (string) preg_replace_callback('~/\*.*?\*/~s', $blank, $css);

		// Blank each allowed block, found by its opening; nesting by braces.
		$heads = '~(@media\s*print\b[^{]*|@media\s*\(\s*prefers-color-scheme\s*:\s*dark\s*\)\s*|(?<![\w-]):root\s*(\[\s*data-bs-theme\s*=\s*["\']dark["\']\s*\])?\s*)\{~';
		$offset = 0;

		while (preg_match($heads, $text, $m, PREG_OFFSET_CAPTURE, $offset) === 1)
			{
			$open = $m[0][1] + strlen($m[0][0]) - 1;

			// A :root inside a selector list or after another selector is not a settings block.
			$before = rtrim(substr($text, 0, $m[0][1]));
			if (str_starts_with(ltrim($m[0][0]), ':root') && $before !== '' && !in_array(substr($before, -1), ['}', '{', ';'], true))
				{
				$offset = $open + 1;
				continue;
				}

			$close = self::matching($text, $open);
			$text  = substr($text, 0, $m[0][1]) . (string) preg_replace('/[^\n]/', ' ', substr($text, $m[0][1], $close - $m[0][1] + 1)) . substr($text, $close + 1);
			$offset = $close + 1;
			}

		$out = [];

		if (preg_match_all('~#[0-9a-fA-F]{3,8}\b|\b(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color-mix)\s*\(|(?<![\w-])(?:white|black)(?![\w-])~', $text, $all, PREG_OFFSET_CAPTURE) > 0)
			{
			foreach ($all[0] as [$found, $at])
				{
				$out[] = 'line ' . (substr_count($text, "\n", 0, $at) + 1) . ': ' . rtrim($found, '( ');
				}
			}

		return $out;
		}

	/**
	 * A color as [r, g, b, alpha 0..1], or null when not #rgb, #rrggbb or #rrggbbaa.
	 *
	 * @return array{0:int, 1:int, 2:int, 3:float}|null
	 */
	public static function rgba(string $value): ?array
		{
		$v = strtolower(trim($value));

		if (preg_match('~\A#([0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})\z~', $v, $m) !== 1)
			{
			return null;
			}

		$h = $m[1];

		if (strlen($h) === 3)
			{
			$h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2];
			}

		return [(int) hexdec(substr($h, 0, 2)), (int) hexdec(substr($h, 2, 2)), (int) hexdec(substr($h, 4, 2)),
			strlen($h) === 8 ? hexdec(substr($h, 6, 2)) / 255 : 1.0];
		}

	/**
	 * WCAG contrast ratio of two opaque colors.
	 *
	 * @param array{0:int, 1:int, 2:int, 3:float} $a
	 * @param array{0:int, 1:int, 2:int, 3:float} $b
	 */
	public static function ratio(array $a, array $b): float
		{
		$la = self::luminance($a);
		$lb = self::luminance($b);

		return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
		}

	/** @param array{0:int, 1:int, 2:int, 3:float} $c */
	private static function luminance(array $c): float
		{
		$f = static function (int $v): float
			{
			$s = $v / 255;

			return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
			};

		return 0.2126 * $f($c[0]) + 0.7152 * $f($c[1]) + 0.0722 * $f($c[2]);
		}

	/** @return array<string,string> custom property => value */
	private static function declarations(string $body): array
		{
		$out = [];

		foreach (explode(';', $body) as $decl)
			{
			$p = strpos($decl, ':');

			if ($p === false)
				{
				continue;
				}

			$name = trim(substr($decl, 0, $p));

			if (str_starts_with($name, '--'))
				{
				$out[$name] = trim((string) preg_replace('~\s+~', ' ', substr($decl, $p + 1)));
				}
			}

		return $out;
		}

	private static function norm(string $selector): string
		{
		$s = trim((string) preg_replace('~\s+~', ' ', $selector));
		$s = str_replace("'", '"', $s);

		return str_starts_with($s, '@') ? $s : (string) preg_replace('~\s*([\[\]=()])\s*~', '$1', $s);
		}

	/** The offset of the } closing the { at $open (the end of the text if none). */
	private static function matching(string $css, int $open): int
		{
		$depth = 0;
		$len   = strlen($css);

		for ($k = $open; $k < $len; $k++)
			{
			if ($css[$k] === '{')
				{
				$depth++;
				}
			elseif ($css[$k] === '}')
				{
				$depth--;

				if ($depth === 0)
					{
					return $k;
					}
				}
			}

		return $len;
		}
	}
