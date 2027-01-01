<?php
declare(strict_types=1);

namespace Bfm\Core\Template;

/**
 * The four colors (LOOK Part 6c, LOOK-Q19 A, Q20 A): an Owner chooses the
 * header, the menu, buttons and links, and a highlight on Access > Look, and
 * every other color of a theme with the menu at the left is worked out from
 * them, light and dark, as one small stylesheet that loads after the theme's.
 *
 * The four stay as chosen wherever they fill an area. Only words, links and
 * marks are moved, toward black or white, until they can be read; a header
 * or menu in the middle grays, on which neither black nor white reads, is
 * moved a little too (moved() names what was). So no four colors are ever
 * refused for being hard to read; that two of them clash is for the Owner to
 * see, which is why the Look tab shows a sample first.
 *
 * settings() is the arithmetic by itself: four colors in, settings out (the
 * sample page's own.js, which Danny chose from, line for line; the two are
 * compared by devstatus/scripts/look-p6-colors/). build() fits it to a theme:
 *
 *   - the theme keeps its own depth. In Dark its page, boxes and shaded boxes
 *     are as dark as the theme made them, in the menu's hue; its header and
 *     menu are no darker than the theme's; and its buttons and links are the
 *     chosen color made lighter at full strength, not mixed with white. A
 *     glossy navy becomes a glossy green, not a gray.
 *   - a header that stands on the page (the theme's --bfm-bar-bg is its
 *     --bfm-bg, as Blue Fusion's) stays there: the header color is then the
 *     light on the page behind it.
 *   - the other ends of the theme's gradients (--bfm-<setting>-2 to -9) keep
 *     their distance from the setting they are named after, as far as what is
 *     read on them allows.
 *   - the theme's own settings (--bfm-own-...) change only when its
 *     theme.json says which of the four each follows ("follows"); its words
 *     (own-x-ink, -muted, -link, -bad, -bad-ink, -line, -hover) go with own-x.
 *     Any other stays as the theme wrote it. A theme with own-outline,
 *     own-marker, own-edge, own-stripe or own-patch (-2, -3), not named in
 *     "follows", gets settings()'s color of that name.
 *   - a theme may say which of the four tints its page, and how strongly
 *     (theme.json's "paper", LOOK Part 6d): a page of cream paper follows
 *     the menu's cream, in Dark too. Otherwise a little of the header's.
 *   - what says good, late, a warning or a project's color never changes:
 *     where one could not be read on a new page, the page gives way.
 *
 * Behind it all, ThemeTokens::check() with the stylesheet added: anything it
 * finds that it did not find without it is a fault, and the stylesheet is
 * not used.
 *
 * Reads text only. Pure: the same colors and sheets give the same bytes.
 */
final class FourColors
	{
	/** Changed when what build() writes changes, so the address changes (SiteColors). */
	public const VERSION = '2';

	/** The four, in the order they are kept and written. */
	public const NAMES = ['header', 'menu', 'buttons', 'highlight'];

	/** The setting of a theme each of the four stands for. */
	private const BASES = ['header' => '--bfm-bar-bg', 'menu' => '--bfm-menu-bg', 'buttons' => '--bfm-accent', 'highlight' => '--bfm-mark'];

	/** A little over ThemeTokens::TEXT and MARK, so a rounding never falls below them. */
	private const READ = 4.6;

	private const SEEN = 3.05;

	/**
	 * The ready-made sets, to start from: [group => [name => the four]].
	 */
	public const READY = [
		'Quiet' => [
			'Navy'     => ['#14284a', '#14284a', '#1557c2', '#ff9326'],
			'Forest'   => ['#1f4a3a', '#17362b', '#2e6b4f', '#d9a441'],
			'Burgundy' => ['#6b1f2e', '#4a1520', '#8f2f43', '#e0a458'],
			'Slate'    => ['#37474f', '#263238', '#37617a', '#f2a65a'],
			'Plum'     => ['#4a2c5e', '#35204a', '#7a3f9d', '#f0b429'],
			'Teal'     => ['#0f5c63', '#0b3f45', '#0e7480', '#f4a259'],
			],
		'Bright' => [
			'Sunshine' => ['#ffd91f', '#236c16', '#236c16', '#ffd91f'],
			'Blue sky' => ['#4db8f0', '#e4f4fd', '#1a6fa8', '#ffc93c'],
			'Pumpkin'  => ['#f08a24', '#4a3426', '#b85410', '#ffc46b'],
			'Lavender' => ['#8a6fd1', '#f0ebfb', '#6a4bb8', '#f7c8e0'],
			'Red barn' => ['#b5342a', '#f8f1e4', '#8c2f26', '#e9b44c'],
			'Seaside'  => ['#1f9e94', '#e0f5f2', '#137a72', '#ff9f80'],
			],
		];

	/**
	 * Four colors as typed, or null when one of them is not a color.
	 *
	 * @param array<int|string,mixed> $typed by NAMES, or in that order
	 * @return array{0:string, 1:string, 2:string, 3:string}|null
	 */
	public static function normalize(array $typed): ?array
		{
		$out = [];

		foreach (self::NAMES as $i => $name)
			{
			$v = $typed[$name] ?? $typed[$i] ?? null;
			$c = is_string($v) ? AccentStyle::normalize($v) : null;

			if ($c === null)
				{
				return null;
				}

			$out[] = $c;
			}

		return $out;
		}

	/** The four in an address: "ffd91f-236c16-236c16-ffd91f". */
	public static function code(array $four): string
		{
		return implode('-', array_map(static fn (string $c): string => ltrim($c, '#'), $four));
		}

	/** @return array{0:string, 1:string, 2:string, 3:string}|null */
	public static function fromCode(string $code): ?array
		{
		return preg_match('/\A[0-9a-f]{6}(?:-[0-9a-f]{6}){3}\z/', $code) === 1
			? array_map(static fn (string $h): string => '#' . $h, explode('-', $code))
			: null;
		}

	/**
	 * The theme's own four, for the color boxes to start from. A header that
	 * stands on the page has no color of its own: its buttons' color starts it.
	 *
	 * @param list<string> $sheets
	 * @return array{0:string, 1:string, 2:string, 3:string}
	 */
	public static function ofTheme(array $sheets): array
		{
		$t    = self::merged($sheets)['light'];
		$four = [];

		foreach (self::BASES as $name => $setting)
			{
			if ($name === 'header' && self::onPage($t))
				{
				$setting = self::BASES['buttons'];
				}

			$four[] = AccentStyle::normalize($t[$setting] ?? '') ?? '#1557c2';
			}

		return $four;
		}

	/** Whether the header of the theme with these stylesheets stands on the page itself. */
	public static function headerOnPage(array $sheets): bool
		{
		return self::onPage(self::merged($sheets)['light']);
		}

	/**
	 * The stylesheet $four makes on a theme, what was moved to be read, and
	 * its faults.
	 *
	 * @param array{0:string, 1:string, 2:string, 3:string} $four #rrggbb each
	 * @param list<string> $sheets the theme's stylesheets as texts, in load order
	 * @param array<string, list<string>> $follows theme.json's "follows": one of NAMES => settings without "--bfm-"
	 * @param array{0:int, 1:float}|null $paper theme.json's "paper": which of the four tints the page, and how much
	 * @return array{css:string, faults:list<string>, light:array<string,string>, dark:array<string,string>, moved:list<string>}
	 */
	public static function build(array $four, array $sheets, bool $dark, array $follows = [], ?array $paper = null): array
		{
		$merged = self::merged($sheets);
		$light  = self::fit($four, $merged['light'], false, $follows, $paper);
		$darkV  = $dark ? self::fit($four, $merged['dark'] + $merged['light'], true, $follows, $paper) : [];
		$css    = '/* The four colors ' . implode(' ', $four) . ' (header, menu, buttons, highlight), chosen on Access > Look (LOOK Part 6c).'
			. " Made by core/Template/FourColors. */\n" . AccentStyle::sheet($light, $darkV);

		$faults = array_values(array_diff(
			ThemeTokens::check(array_merge($sheets, [$css]), $dark),
			ThemeTokens::check($sheets, $dark),
			));

		return [
			'css'    => $faults === [] ? $css : '',
			'faults' => $faults,
			'light'  => $light,
			'dark'   => $darkV,
			'moved'  => self::moved($four, $light, self::onPage($merged['light'])),
			];
		}

	/**
	 * In plain words, each of the four that could not be used exactly as
	 * chosen where it fills an area (in the light look).
	 *
	 * @param array<string,string> $light
	 * @return list<string>
	 */
	private static function moved(array $four, array $light, bool $onPage): array
		{
		$out = [];

		foreach (['header' => 'The header', 'menu' => 'The menu', 'buttons' => 'Buttons'] as $name => $words)
			{
			$chosen = $four[array_search($name, self::NAMES, true)];
			$used   = $light[self::BASES[$name]];

			if ($used !== $chosen && !($name === 'header' && $onPage))
				{
				$out[] = $words . ($name === 'buttons' ? ' use ' : ' uses ') . $used . ', a little ' . (self::lum($used) < self::lum($chosen) ? 'darker' : 'lighter')
					. ' than the color you chose (' . $chosen . '), so that the words on ' . ($name === 'buttons' ? 'them' : 'it') . ' can be read.';
				}
			}

		return $out;
		}

	/**
	 * Every setting four colors make (names without "--bfm-"): own.js.
	 *
	 * $as holds what a theme's own depth puts in place of the standard: 'page',
	 * 'box' and 'sunk' (the three grounds), 'header' and 'menu' (what those two
	 * fill), and 'buttons' (the color links and buttons start from). $paper: [which of the four tints the page, how much], light only.
	 *
	 * @param array{0:string, 1:string, 2:string, 3:string} $four
	 * @param array{0:int, 1:float}|null $paper
	 * @param array<string,string> $as
	 * @param list<string> $linksOn other backgrounds links are read on (a notice's)
	 * @return array<string,string>
	 */
	public static function settings(array $four, bool $dark, ?array $paper = null, array $as = [], array $linksOn = []): array
		{
		[$head, $menu, $act, $high] = $four;
		$o = [];

		if ($dark)
			{
			[$head, $menu] = self::inDark($four);
			}

		$act   = $as['buttons'] ?? $act;
		$head  = $as['header'] ?? $head;
		$menu  = $as['menu'] ?? $menu;
		$white = $dark ? '#ffffff' : '#000000';
		$page  = $as['page'] ?? match (true)
			{
			$dark            => self::mix('#14171c', $four[1], 0.06),
			$paper !== null  => self::mix('#ffffff', $four[$paper[0]], $paper[1]),
			default          => self::mix('#ffffff', $head, 0.07),
			};
		$box  = $as['box'] ?? ($dark ? self::mix('#1e232a', $four[1], 0.07) : '#ffffff');
		$sunk = $as['sunk'] ?? self::mix($dark ? '#262c35' : '#ffffff', $head, $dark ? 0.07 : 0.09);
		$g    = [$page, $box, $sunk];
		$h    = self::area($head);
		$m    = self::area($menu);

		$o['bg']           = $page;
		$o['surface']      = $box;
		$o['surface-sunk'] = $sunk;
		$o['ink']          = $dark ? '#eef1f5' : self::mix('#1b2026', $four[1], 0.06);
		$o['ink-muted']    = self::move($dark ? '#a9b2be' : '#59626d', $white, $g, self::READ);
		$o['line']         = self::mix($sunk, $dark ? '#ffffff' : self::mix($head, '#000000', 0.35), $dark ? 0.1 : 0.16);
		$o['line-strong']  = self::mix($sunk, $dark ? '#ffffff' : self::mix($head, '#000000', 0.45), $dark ? 0.26 : 0.42);
		$o['link']         = self::move($act, $white, array_merge($g, $linksOn), self::READ);
		$o['link-hover']   = self::move(self::mix($o['link'], $white, 0.3), $white, $g, 6);
		$o['focus']        = $o['link'];
		$o['accent']       = $dark ? $o['link'] : self::move($act, $white, $g, self::SEEN);
		$o['accent-ink']   = self::ink($o['accent']);

		if (self::ratio($o['accent-ink'], $o['accent']) < self::READ || self::ratio($o['accent-ink'], $o['link-hover']) < self::READ)
			{
			$o['accent']     = $o['link'];
			$o['accent-ink'] = $dark ? '#0d1014' : '#ffffff';
			}

		$o['bar-bg'] = $h['bg'];
		$o['bar-ink'] = $o['bar-link'] = $o['bar-link-hover'] = $h['ink'];
		$o['bar-muted'] = $h['soft'];
		$o['bar-line']  = $h['line'];
		$o['menu-bg']   = $m['bg'];
		$o['menu-ink'] = $o['menu-link'] = $o['menu-link-hover'] = $m['ink'];
		$o['menu-muted'] = $m['soft'];
		$o['menu-line']  = $m['line'];
		$o['menu-here']  = $m['here'];
		$o['mark']       = self::move($high, $m['ink'], [$m['bg'], $m['here']], self::SEEN);

		$cb = self::ratio($high, $h['bg']) >= 1.6 ? $high : (self::ratio($act, $h['bg']) >= 2 ? $act : $h['ink']);
		$o['count-bg']  = $cb;
		$o['count-ink'] = self::ink($cb);

		if (self::ratio($o['count-ink'], $cb) < self::READ)
			{
			$o['count-bg']  = $h['ink'];
			$o['count-ink'] = $h['bg'];
			}

		// What only a theme that draws them has (own-outline and so on).
		$o['edge']    = $high;
		$o['outline'] = $dark ? self::mix($box, '#ffffff', 0.42) : self::mix('#1b2026', $four[1], 0.1);
		$o['marker']  = self::move($high, $dark ? '#000000' : '#ffffff', [$o['ink']], self::READ);

		foreach ([$four[0], $high, $act] as $i => $x)
			{
			$t = $dark ? 0.3 : [0.2, 0.42, 0.16][$i];
			$p = self::mix($box, $x, $t);

			while (self::worst($p, [$o['ink'], $o['link'], $o['ink-muted']]) < 4.55 && $t > 0)
				{
				$t = max(0.0, $t - 0.02);
				$p = self::mix($box, $x, $t);
				}

			$o['patch' . ($i === 0 ? '' : '-' . ($i + 1))] = $p;
			}

		$o['stripe'] = self::ratio($act, $h['bg']) >= 1.5 ? $act : $high;

		return $o;
		}

	/**
	 * What the header and the menu fill in Dark: the same hue, darker.
	 *
	 * @return array{0:string, 1:string}
	 */
	private static function inDark(array $four): array
		{
		return [self::mix($four[0], '#000000', 0.62), self::mix($four[1], '#000000', self::lum($four[1]) > 0.4 ? 0.84 : 0.7)];
		}

	/**
	 * The settings of one look (light or dark) of a theme, with their full names.
	 *
	 * @param array<string,string> $t the theme's settings in this look
	 * @param array<string, list<string>> $follows
	 * @param array{0:int, 1:float}|null $paper
	 * @return array<string,string>
	 */
	private static function fit(array $four, array $t, bool $dark, array $follows, ?array $paper): array
		{
		$onPage = self::onPage($t);
		$soft   = array_map(static fn (string $n): string => $t['--bfm-' . $n], ['ok-soft', 'warn-soft', 'bad-soft', 'info-soft', 'note-bg']);
		$o      = self::patches($four, $dark, self::settings($four, $dark, $paper, self::depth($four, $t, $dark, $onPage, $soft, $paper), $soft), $t);

		if ($onPage)
			{
			$o['bar-bg'] = $o['bg'];
			$o['bar-ink'] = $o['bar-link'] = $o['ink'];
			$o['bar-link-hover'] = $o['link-hover'];
			$o['bar-line']  = $o['line'];
			$o['bar-muted'] = $o['ink-muted'];
			}

		$out     = [];
		$extras  = [];
		$claimed = array_merge([], ...array_values($follows));

		foreach ($o as $name => $value)
			{
			if (in_array('--bfm-' . $name, ThemeTokens::COLORS, true))
				{
				$out['--bfm-' . $name] = $value;
				}
			elseif (isset($t['--bfm-own-' . $name]) && !in_array('own-' . $name, $claimed, true))
				{
				$extras['--bfm-own-' . $name] = $value;
				}
			}

		// The other ends of gradients over the standard backgrounds.
		foreach (self::shades($t) as $base => $names)
			{
			if (!isset($out[$base]))
				{
				continue;
				}

			foreach ($names as $name)
				{
				$hue = $base === '--bfm-bg' && $onPage ? $four[0] : ($dark || $base !== '--bfm-surface' ? null : $four[0]);
				$out[$name] = self::readable(self::shade($t[$name], $t[$base], $out[$base], $hue), $out[$base], self::readOn($base), $out + $t);
				}
			}

		foreach (self::NAMES as $i => $which)
			{
			// A theme's mark or bar may be one color and its buttons another: each is measured from its own.
			$from = $which === 'header' && $onPage ? self::BASES['buttons'] : self::BASES[$which];
			$to   = match ($which)
				{
				'header'    => $onPage ? $out['--bfm-accent'] : $out['--bfm-bar-bg'],
				'highlight' => $dark ? $out['--bfm-mark'] : $four[$i],
				default     => $out[self::BASES[$which]],
				};

			foreach ($follows[$which] ?? [] as $own)
				{
				$out = self::own('--bfm-' . $own, $t, $t[$from] ?? $to, $to, $out);
				}
			}

		return self::underGloss($out, $t) + $extras;
		}

	/**
	 * A see-through light the theme lays over its menu (--bfm-own-menu-...)
	 * makes a dark menu paler under its white words: where they could then
	 * not be read, the line you are on comes nearer to the menu's own color,
	 * the quieter words nearer to the menu's words, and the light is
	 * weakened, a little of each at a time.
	 *
	 * @param array<string,string> $out
	 * @param array<string,string> $t
	 * @return array<string,string>
	 */
	private static function underGloss(array $out, array $t): array
		{
		$lights = array_filter($t, static fn (string $v, string $n): bool => str_starts_with($n, ThemeTokens::ON_MENU)
			&& ThemeTokens::rgba($v) !== null && self::alpha($v) !== '', ARRAY_FILTER_USE_BOTH);

		foreach ($lights as $name => $light)
			{
			$light = $out[$name] ?? $light;
			$rgb   = substr($light, 0, 7);
			$part  = hexdec(self::alpha($light)) / 255;
			$ink   = $out['--bfm-menu-ink'];

			for ($n = 0; $n < 40; $n++)
				{
				$lit = static fn (string $which): array => array_map(
					static fn (string $g): string => self::mix($g, $rgb, $part),
					array_values(array_filter($out, static fn (string $k): bool => preg_match('/\A--bfm-menu-' . $which . '(-[2-9])?\z/', $k) === 1, ARRAY_FILTER_USE_KEY)),
					);
				$here  = self::worst($ink, $lit('here')) >= self::READ;
				$quiet = self::worst($out['--bfm-menu-muted'], $lit('bg')) >= self::READ;

				if ($here && $quiet)
					{
					break;
					}

				if (!$here)
					{
					foreach ($out as $k => $v)
						{
						if (preg_match('/\A--bfm-menu-here(-[2-9])?\z/', $k) === 1)
							{
							$out[$k] = self::mix($v, $out['--bfm-menu-bg'], 0.08);
							}
						}
					}

				if (!$quiet)
					{
					$out['--bfm-menu-muted'] = self::mix($out['--bfm-menu-muted'], $ink, 0.15);
					}

				$part *= 0.95;
				}

			$out[$name] = $rgb . sprintf('%02x', (int) floor($part * 255));
			}

		return $out;
		}

	/**
	 * settings()'s three patches, the boxes a theme tints with the header's
	 * color, the highlight and the buttons' color, made fit for a page: what
	 * says late or on track reads on them too, and in Dark each is the box's
	 * own depth in that hue (a part of the color laid over a dark box would
	 * make it too pale for the links on it, and the patches all came out gray).
	 *
	 * @param array<string,string> $o
	 * @param array<string,string> $t
	 * @return array<string,string>
	 */
	private static function patches(array $four, bool $dark, array $o, array $t): array
		{
		$words = [$o['ink'], $o['link'], $o['ink-muted'], $t['--bfm-ok'], $t['--bfm-warn'], $t['--bfm-bad'], $t['--bfm-info']];

		foreach (['patch' => $four[0], 'patch-2' => $four[3], 'patch-3' => $four[2]] as $name => $color)
			{
			$p = $dark ? self::hex(self::hsl($color)[0], 0.42 * min(1.0, self::vivid($color) / 0.5), self::hsl($o['surface'])[2]) : $o[$name];

			for ($n = 0; $n < 40 && self::worst($p, $words) < self::READ - 0.05; $n++)
				{
				$p = $dark ? self::mix($p, '#000000', 0.06) : self::mix($p, $o['surface'], 0.1);
				}

			$o[$name] = $p;
			}

		return $o;
		}

	/**
	 * What a theme's own depth puts in place of settings()'s standard.
	 *
	 * @param array<string,string> $t
	 * @param list<string> $linksOn as settings()'s
	 * @param array{0:int, 1:float}|null $paper
	 * @return array<string,string>
	 */
	private static function depth(array $four, array $t, bool $dark, bool $onPage, array $linksOn, ?array $paper): array
		{
		$as = [];

		if ($dark)
			{
			[$head, $menu] = self::inDark($four);

			// A header near white would be a gray bar in Dark: it goes as dark as a pale menu does.
			if (self::vivid($four[0]) < 0.12 && self::lum($four[0]) > 0.6)
				{
				$head = self::mix($four[0], '#000000', 0.84);
				}

			// The grounds as dark as the theme's, in the hue of what tints the page, or the menu's; the header and the menu no darker than the theme's.
			foreach (['page' => '--bfm-bg', 'box' => '--bfm-surface', 'sunk' => '--bfm-surface-sunk'] as $k => $setting)
				{
				$as[$k] = self::tint($t[$setting], $four[$paper[0] ?? 1]);
				}

			foreach (['header' => [$head, '--bfm-bar-bg', $four[0]], 'menu' => [$menu, '--bfm-menu-bg', $four[1]]] as $k => [$standard, $setting, $chosen])
				{
				[$ch, $cs]  = self::hsl($chosen);
				$l          = max(self::hsl($standard)[2], self::hsl($t[$setting])[2]);
				$as[$k]     = $l > self::hsl($standard)[2] ? self::hex($ch, min($cs, 0.75) * min(1.0, self::vivid($chosen) / 0.5), $l) : $standard;
				}
			}
		else
			{
			// The page as deep as the theme's where the header stands on it: nothing else shows the header's color there.
			[$tint, $much] = $paper === null ? [$four[0], 0.07] : [$four[$paper[0]], $paper[1]];
			$as['page']    = self::mix('#ffffff', $tint, $much);

			if ($onPage)
				{
				$want = self::hsl($t['--bfm-bg'])[2];

				for ($x = $much; $x < 1.0 && self::hsl($as['page'])[2] > $want + 0.002; $x += 0.01)
					{
					$as['page'] = self::mix('#ffffff', $tint, $x);
					}
				}

			$as['box']  = '#ffffff';
			$as['sunk'] = self::mix('#ffffff', $four[0], 0.09);
			}

		// What says good, late, a warning or a project's color stays as it is: the ground gives way until each reads on it.
		$means = [];

		foreach (['ok', 'warn', 'bad', 'info'] as $tone)
			{
			$means[] = [$t['--bfm-' . $tone], self::READ - 0.05];
			}

		foreach (['page', 'box', 'sunk'] as $k)
			{
			$also = $k !== 'box' ? $means : array_merge($means, array_map(
				static fn (string $c): array => [$t[$c], ThemeTokens::MARK],
				array_filter(ThemeTokens::COLORS, static fn (string $c): bool => str_starts_with($c, '--bfm-project-')),
				));

			for ($n = 0; $n < 60; $n++)
				{
				$reads = true;

				foreach ($also as [$c, $min])
					{
					$reads = $reads && self::ratio($c, $as[$k]) >= $min;
					}

				if ($reads)
					{
					break;
					}

				$as[$k] = self::mix($as[$k], $dark ? '#000000' : '#ffffff', 0.05);
				}
			}

		if ($dark)
			{
			[$ah, $sat, $l] = self::hsl($four[2]);
			$as['buttons']  = $four[2];

			for (; $l < 1.0 && self::worst($as['buttons'], array_merge([$as['page'], $as['box'], $as['sunk']], $linksOn)) < self::READ; $l += 0.01)
				{
				$as['buttons'] = self::hex($ah, $sat, min(1.0, $l + 0.01));
				}
			}

		return $as;
		}

	/**
	 * One of the theme's own settings that follows one of the four, with its
	 * words and its other ends, added to $out.
	 *
	 * @param array<string,string> $t
	 * @param array<string,string> $out
	 * @return array<string,string>
	 */
	private static function own(string $name, array $t, string $from, string $to, array $out): array
		{
		if (!isset($t[$name]) || ThemeTokens::rgba($t[$name]) === null)
			{
			return $out;
			}

		$c    = self::shade($t[$name], $from, $to, null, true);
		$ends = array_values(array_filter(self::shades($t)[$name] ?? [], static fn (string $n): bool => isset($t[$n])));

		if (!isset($t[$name . '-ink']))
			{
			// A mark on the menu is seen on it (ThemeTokens: --bfm-own-menu-...).
			if (str_starts_with($name, ThemeTokens::ON_MENU) && self::alpha($c) === '')
				{
				$c = self::move($c, $out['--bfm-menu-ink'], self::menuGrounds($out), self::SEEN);
				}

			$out[$name] = $c;

			foreach ($ends as $end)
				{
				$out[$end] = self::shade($t[$end], $t[$name], $c, null, true);
				}

			return $out;
			}

		// An area with words on it.
		$a          = self::area($c);
		$out[$name] = $a['bg'];
		$ink        = $a['ink'];
		$grounds    = [$a['bg']];

		foreach ($ends as $end)
			{
			$e = self::shade($t[$end], $t[$name], $a['bg'], null, true);

			for ($n = 0; $n < 40 && self::ratio($ink, $e) < self::READ; $n++)
				{
				$e = self::mix($e, $a['bg'], 0.1);
				}

			$e          = self::ratio($ink, $e) < self::READ ? $a['bg'] : $e;
			$out[$end]  = $e;
			$grounds[]  = $e;
			}

		$out[$name . '-ink'] = $ink;

		if (isset($t[$name . '-line']))
			{
			$out[$name . '-line'] = self::alpha($t[$name . '-line']) === '' ? $a['line'] : $ink . self::alpha($t[$name . '-line']);
			}

		if (isset($t[$name . '-hover']))
			{
			// Laid over the area under the pointer: as strong as the theme's, while the words still read through it.
			$al    = self::alpha($t[$name . '-hover']);
			$rgb   = substr($t[$name . '-hover'], 0, 7) === $t[$name . '-ink'] ? $ink : substr($t[$name . '-hover'], 0, 7);
			$part  = $al === '' ? 0.1 : hexdec($al) / 255;

			while ($part > 0.02 && self::worst($ink, array_map(static fn (string $g): string => self::mix($g, $rgb, $part), $grounds)) < self::READ)
				{
				$part -= 0.02;
				}

			$out[$name . '-hover'] = $rgb . sprintf('%02x', (int) round(max(0.0, $part) * 255));
			$grounds = array_merge($grounds, array_map(static fn (string $g): string => self::mix($g, $rgb, max(0.0, $part)), $grounds));
			}

		foreach (['-muted' => self::mix($ink, $a['bg'], 0.2), '-link' => $ink, '-bad' => $t[$name . '-bad'] ?? ''] as $words => $try)
			{
			if (isset($t[$name . $words]))
				{
				$out[$name . $words] = self::move($try, $ink, $grounds, self::READ);
				}
			}

		if (isset($t[$name . '-bad'], $t[$name . '-bad-ink']))
			{
			$bad  = $out[$name . '-bad'];
			$keep = $t[$name . '-bad-ink'];
			$out[$name . '-bad-ink'] = self::ratio($keep, $bad) >= self::READ ? $keep : self::ink($bad);

			if (self::ratio($out[$name . '-bad-ink'], $bad) < self::READ)
				{
				$out[$name . '-bad']     = $ink;
				$out[$name . '-bad-ink'] = $a['bg'];
				}
			}

		return $out;
		}

	/**
	 * $theirs, which a theme set at some distance from $from, set at the same
	 * distance from $to: as much lighter or darker, in $to's hue, as see-through.
	 * $hue gives the hue where $to has next to none of its own; $vivid keeps
	 * the theme's own strength of color in step with $to's.
	 */
	private static function shade(string $theirs, string $from, string $to, ?string $hue = null, bool $vivid = false): string
		{
		[, $ts, $tl] = self::hsl($theirs);
		[, $fs, $fl] = self::hsl($from);
		[$h, $s, $l] = self::hsl($to);

		if ($hue !== null)
			{
			return self::hex(self::hsl($hue)[0], $ts * min(1.0, self::vivid($hue) / 0.5), max(0.0, min(1.0, $l + $tl - $fl))) . self::alpha($theirs);
			}

		if ($vivid)
			{
			$s = max(0.0, min(1.0, $ts * $s / max(0.05, $fs)));
			}

		return self::hex($h, $s, max(0.0, min(1.0, $l + $tl - $fl))) . self::alpha($theirs);
		}

	/**
	 * $c brought toward $base (on which all of $pairs read) until each reads.
	 *
	 * @param list<array{0:string, 1:float}> $pairs
	 * @param array<string,string> $values
	 */
	private static function readable(string $c, string $base, array $pairs, array $values): string
		{
		if (self::alpha($c) !== '')
			{
			return $c;
			}

		for ($n = 0; $n <= 25; $n++)
			{
			$x  = self::mix($c, $base, $n / 25);
			$ok = true;

			foreach ($pairs as [$fg, $min])
				{
				$ok = $ok && (!isset($values[$fg]) || self::ratio($values[$fg], $x) >= $min + 0.02);
				}

			if ($ok)
				{
				return $x;
				}
			}

		return $base;
		}

	/**
	 * What is read on $background, and how well it must be.
	 *
	 * @return list<array{0:string, 1:float}>
	 */
	private static function readOn(string $background): array
		{
		$out = [];

		foreach (ThemeTokens::pairs() as [$fg, $bg, $min])
			{
			if ($bg === $background)
				{
				$out[] = [$fg, $min];
				}
			}

		return $out;
		}

	/**
	 * The settings that are another end of a gradient, by the one they are named after.
	 *
	 * @param array<string,string> $t
	 * @return array<string, list<string>>
	 */
	private static function shades(array $t): array
		{
		$out = [];

		foreach ($t as $name => $value)
			{
			if (preg_match('/\A(--bfm-[a-z][a-z-]*)-[2-9]\z/', $name, $m) === 1 && ThemeTokens::rgba($value) !== null)
				{
				$out[$m[1]][] = $name;
				}
			}

		return $out;
		}

	/** @return list<string> the menu, the line you are on, and their other ends */
	private static function menuGrounds(array $out): array
		{
		$g = [];

		foreach ($out as $name => $value)
			{
			if (preg_match('/\A--bfm-menu-(bg|here)(-[2-9])?\z/', $name) === 1)
				{
				$g[] = $value;
				}
			}

		return $g;
		}

	/** @return array{light:array<string,string>, dark:array<string,string>} */
	private static function merged(array $sheets): array
		{
		$out = ['light' => [], 'dark' => []];

		foreach ($sheets as $css)
			{
			foreach (ThemeTokens::blocks($css) as $which => $values)
				{
				if ($which !== 'device')
					{
					$out[$which] = array_merge($out[$which], $values);
					}
				}
			}

		return $out;
		}

	private static function onPage(array $t): bool
		{
		return ($t['--bfm-bar-bg'] ?? 'x') === ($t['--bfm-bg'] ?? 'y');
		}

	// ---------------------------------------------------------- the arithmetic

	/** $theirs as light as it is, in the hue of $chosen, no stronger in color than $chosen is. */
	private static function tint(string $theirs, string $chosen): string
		{
		[, $s, $l] = self::hsl($theirs);

		return self::hex(self::hsl($chosen)[0], $s * min(1.0, self::vivid($chosen) / 0.5), $l);
		}

	/** How strong a color is, 0 (a gray) to 1, whether it is light or dark. */
	private static function vivid(string $c): float
		{
		$v = self::rgb($c);

		return max($v) === 0 ? 0.0 : (max($v) - min($v)) / max($v);
		}

	/**
	 * An area with letters on it: moved a little, away from its letters, only
	 * when neither black nor white reads well enough over it and its darker row.
	 *
	 * @return array{bg:string, ink:string, soft:string, here:string, line:string}
	 */
	private static function area(string $bg): array
		{
		$i    = self::ink($bg);
		$away = $i === '#ffffff' ? '#000000' : '#ffffff';
		$b    = $bg;
		$n    = 0;

		do
			{
			$here = self::mix($b, $i, 0.13);

			if (self::ratio($i, $here) >= self::READ && self::ratio($i, $b) >= self::READ)
				{
				break;
				}

			$b = self::mix($b, $away, 0.05);
			$n++;
			}
		while ($n < 40);

		return ['bg' => $b, 'ink' => $i, 'soft' => self::move(self::mix($i, $b, 0.32), $i, [$b, $here], self::READ), 'here' => $here, 'line' => self::mix($b, $i, 0.22)];
		}

	/** $c moved toward $to until it reads on each of $grounds at $min to 1. */
	private static function move(string $c, string $to, array $grounds, float $min): string
		{
		$t = 0.0;
		$x = $c;

		while (self::worst($x, $grounds) < $min && $t < 1)
			{
			$t += 0.04;
			$x  = self::mix($c, $to, min(1.0, $t));
			}

		return $x;
		}

	/** The letters for an area: $bg made nearly black, or white, whichever reads better. */
	private static function ink(string $bg): string
		{
		$d = self::mix($bg, '#000000', 0.86);

		return self::ratio($d, $bg) >= self::ratio('#ffffff', $bg) ? $d : '#ffffff';
		}

	private static function worst(string $c, array $grounds): float
		{
		return min(array_map(static fn (string $g): float => self::ratio($c, $g), $grounds));
		}

	private static function ratio(string $a, string $b): float
		{
		return ThemeTokens::ratio(ThemeTokens::rgba($a), ThemeTokens::rgba($b));
		}

	private static function lum(string $c): float
		{
		// From its contrast with black: (L + 0.05) / 0.05.
		return self::ratio($c, '#000000') * 0.05 - 0.05;
		}

	private static function mix(string $a, string $b, float $t): string
		{
		$x = self::rgb($a);
		$y = self::rgb($b);
		$s = '#';

		foreach ([0, 1, 2] as $i)
			{
			$s .= sprintf('%02x', (int) floor(max(0.0, min(255.0, $x[$i] + ($y[$i] - $x[$i]) * $t)) + 0.5));
			}

		return $s;
		}

	/** @return array{0:int, 1:int, 2:int} */
	private static function rgb(string $c): array
		{
		return array_slice(ThemeTokens::rgba($c) ?? [0, 0, 0, 1.0], 0, 3);
		}

	/** The see-through part of #rrggbbaa ("26"), or ''. */
	private static function alpha(string $c): string
		{
		return strlen($c) === 9 ? substr($c, 7) : '';
		}

	/** @return array{0:float, 1:float, 2:float} */
	private static function hsl(string $c): array
		{
		return AccentStyle::hsl($c);
		}

	private static function hex(float $h, float $s, float $l): string
		{
		return AccentStyle::hex($h, $s, $l);
		}
	}
