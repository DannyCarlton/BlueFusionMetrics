<?php
declare(strict_types=1);

namespace Bfm\Core\Template;

/**
 * The accent color's stylesheet (M3 Part 6c, Q8 A): from one color an Owner
 * chose on Access > Look, the settings it changes, light and dark, written
 * as a small stylesheet that loads after the theme's (so it wins), and every
 * reason it cannot be read on the theme in use.
 *
 * What the one color changes (each a tokens.css setting):
 *   --bfm-accent, --bfm-link, --bfm-focus   the color itself (light)
 *   --bfm-link-hover                       the color darker
 *   --bfm-accent-ink                       text on it: white, or the theme's
 *                                          own text color, whichever reads
 *                                          better
 *   --bfm-bar-*                            the top bar in the color, its
 *                                          name and links in the same ink
 *
 * Dark (a theme with "dark": true): one color cannot be read on both a
 * light and a dark page, so the dark values are made from it: the same hue
 * made lighter, step by step, until it reads on the theme's dark page, and
 * the top bar the same hue made darker (as the standard set's dark bar is
 * its blue made darker). Written in the dark block and again in the device
 * block, as tokens.css requires.
 *
 * Refused (faults(), in plain words for an Owner), when on the theme in use:
 *   - the color, as link text, is below 4.5 to 1 on the page, a box or a
 *     sunk box (light);
 *   - neither white nor the theme's text color reads on it (4.5 to 1);
 *   - no lighter shade of it reads on the theme's dark page;
 * and, behind those, anything ThemeTokens::check() finds with the
 * stylesheet added that it did not find without it (the bar's links, say).
 *
 * Reads text only, runs nothing. Pure: the same color and sheets give the
 * same stylesheet, byte for byte.
 */
final class AccentStyle
	{
	/** Changed when what build() writes changes, so the address changes (SiteAccent). */
	public const VERSION = '1';

	/** How a stored or typed color is written: lower case #rrggbb. */
	private const COLOR = '/\A#[0-9a-f]{6}\z/';

	/**
	 * A color as typed, made #rrggbb in lower case: "#1557C2", "1557c2",
	 * "#15c" are read; anything else is null.
	 */
	public static function normalize(string $typed): ?string
		{
		$v = strtolower(trim($typed));

		if ($v !== '' && $v[0] !== '#')
			{
			$v = '#' . $v;
			}

		if (preg_match('/\A#([0-9a-f]{3})\z/', $v, $m) === 1)
			{
			$v = '#' . $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2];
			}

		return preg_match(self::COLOR, $v) === 1 ? $v : null;
		}

	/**
	 * The stylesheet and its faults for $color on a theme whose stylesheets
	 * are $sheets (texts, in load order) and which is $dark or light only.
	 *
	 * @param list<string> $sheets
	 * @return array{css:string, faults:list<string>, light:array<string,string>, dark:array<string,string>}
	 */
	public static function build(string $color, array $sheets, bool $dark): array
		{
		$c = self::normalize($color);

		if ($c === null)
			{
			return ['css' => '', 'faults' => ['That is not a color. Pick one with the color box, or type it as six hex digits, like #1557c2.'], 'light' => [], 'dark' => []];
			}

		$merged = ['light' => [], 'dark' => [], 'device' => []];

		foreach ($sheets as $css)
			{
			foreach (ThemeTokens::blocks($css) as $which => $values)
				{
				$merged[$which] = array_merge($merged[$which], $values);
				}
			}

		$faults = [];
		$light  = self::forLight($c, $merged['light'], $faults);
		$darkV  = [];

		if ($dark && $faults === [])
			{
			$darkV = self::forDark($c, $merged['dark'] + $merged['light'], $faults);
			}

		if ($faults !== [])
			{
			return ['css' => '', 'faults' => $faults, 'light' => $light, 'dark' => $darkV];
			}

		$css = self::write($c, $light, $darkV);

		// Behind the plain checks: the theme's own check, with and without
		// this sheet. Anything new is this color's fault.
		$before = ThemeTokens::check($sheets, $dark);
		$after  = ThemeTokens::check(array_merge($sheets, [$css]), $dark);

		foreach (array_values(array_diff($after, $before)) as $f)
			{
			$faults[] = 'With this color, the theme\'s check fails: ' . $f;
			}

		return ['css' => $faults === [] ? $css : '', 'faults' => $faults, 'light' => $light, 'dark' => $darkV];
		}

	/**
	 * @param array<string,string> $t the theme's light settings
	 * @param list<string> $faults
	 * @return array<string,string>
	 */
	private static function forLight(string $c, array $t, array &$faults): array
		{
		$rgb = ThemeTokens::rgba($c);

		// As link text on each page background.
		$worst = null;

		foreach (['--bfm-bg' => 'page', '--bfm-surface' => 'boxes', '--bfm-surface-sunk' => 'shaded boxes'] as $bg => $words)
			{
			$b = isset($t[$bg]) ? ThemeTokens::rgba($t[$bg]) : null;

			if ($b === null)
				{
				continue;
				}

			$r = ThemeTokens::ratio($rgb, $b);

			if ($worst === null || $r < $worst[0])
				{
				$worst = [$r, $t[$bg], $words];
				}
			}

		if ($worst !== null && $worst[0] + 1e-9 < ThemeTokens::TEXT)
			{
			$faults[] = $c . ' is too light to read as link text on this theme\'s ' . $worst[2] . ' (' . $worst[1] . '): '
				. self::figure($worst[0]) . ' to 1, and text needs at least 4.5 to 1. Choose a darker color.';
			}

		// Text on it: white or the theme's own text color.
		$ink = self::bestInk($rgb, ['#ffffff', $t['--bfm-ink'] ?? '#000000']);

		if ($ink[1] + 1e-9 < ThemeTokens::TEXT)
			{
			$faults[] = 'Words on buttons of ' . $c . ' cannot be read: the best of white and this theme\'s text color is '
				. self::figure($ink[1]) . ' to 1 on it, and text needs at least 4.5 to 1. Choose a darker color.';
			}

		$out = [
			'--bfm-accent'     => $c,
			'--bfm-accent-ink' => $ink[0],
			'--bfm-link'       => $c,
			'--bfm-link-hover' => self::shade($c, -0.12),
			'--bfm-focus'      => $c,
			];

		return $out + self::bar($c, $ink[0]);
		}

	/**
	 * @param array<string,string> $t the theme's dark settings (light ones under them)
	 * @param list<string> $faults
	 * @return array<string,string>
	 */
	private static function forDark(string $c, array $t, array &$faults): array
		{
		$bgs = [];

		foreach (['--bfm-bg', '--bfm-surface', '--bfm-surface-sunk'] as $bg)
			{
			$b = isset($t[$bg]) ? ThemeTokens::rgba($t[$bg]) : null;

			if ($b !== null)
				{
				$bgs[] = $b;
				}
			}

		$reads = static function (string $hex) use ($bgs): bool
			{
			$a = ThemeTokens::rgba($hex);

			foreach ($bgs as $b)
				{
				if (ThemeTokens::ratio($a, $b) + 1e-9 < ThemeTokens::TEXT)
					{
					return false;
					}
				}

			return true;
			};

		[$h, $s, $l] = self::hsl($c);
		$accent = null;

		for ($step = $l; $step <= 1.0 + 1e-9; $step += 0.01)
			{
			$try = self::hex($h, $s, min(1.0, $step));

			if ($reads($try))
				{
				$accent = $try;
				break;
				}
			}

		if ($accent === null)
			{
			$faults[] = 'No lighter shade of ' . $c . ' can be read on this theme\'s dark page, so it cannot be the accent color for people who use Dark.';

			return [];
			}

		$al   = self::hsl($accent)[2];
		$link = self::hex($h, $s, min(1.0, $al + 0.08));
		$hov  = self::hex($h, $s, min(1.0, $al + 0.16));
		$ink  = self::bestInk(ThemeTokens::rgba($accent), [$t['--bfm-bg'] ?? '#000000', '#ffffff']);

		if ($ink[1] + 1e-9 < ThemeTokens::TEXT)
			{
			$faults[] = 'Words on buttons of ' . $accent . ' (' . $c . ' made light enough for Dark) cannot be read: '
				. self::figure($ink[1]) . ' to 1, and text needs at least 4.5 to 1. Choose another color.';

			return [];
			}

		// The bar: the hue made dark, as the standard set's (#1557c2 to #123068).
		$bar    = self::hex($h, $s, min($l, 0.24));
		$barInk = self::bestInk(ThemeTokens::rgba($bar), ['#ffffff', $t['--bfm-ink'] ?? '#ffffff']);

		$out = [
			'--bfm-accent'     => $accent,
			'--bfm-accent-ink' => $ink[0],
			'--bfm-link'       => $reads($link) ? $link : $accent,
			'--bfm-link-hover' => $reads($hov) ? $hov : $accent,
			'--bfm-focus'      => $reads($link) ? $link : $accent,
			];

		return $out + self::bar($bar, $barInk[0]);
		}

	/**
	 * The top bar on $bg: its name and the link under the pointer in $ink,
	 * its links and the person's name a little toward the bar's color when
	 * that still reads, else $ink.
	 *
	 * @return array<string,string>
	 */
	private static function bar(string $bg, string $ink): array
		{
		$b    = ThemeTokens::rgba($bg);
		$soft = static function (float $amount) use ($bg, $ink, $b): string
			{
			$m = self::mix($ink, $bg, $amount);

			return ThemeTokens::ratio(ThemeTokens::rgba($m), $b) + 1e-9 >= ThemeTokens::TEXT ? $m : $ink;
			};

		return [
			'--bfm-bar-bg'         => $bg,
			'--bfm-bar-ink'        => $ink,
			'--bfm-bar-link'       => $soft(0.12),
			'--bfm-bar-link-hover' => $ink,
			'--bfm-bar-line'       => $bg,
			'--bfm-bar-muted'      => $soft(0.18),
			];
		}

	/**
	 * @param array<string,string> $light
	 * @param array<string,string> $dark empty for a light-only theme
	 */
	private static function write(string $c, array $light, array $dark): string
		{
		return "/* The accent color " . $c . ", chosen on Access > Look (M3 Part 6c). Made by core/Template/AccentStyle. */\n"
			. self::sheet($light, $dark);
		}

	/**
	 * Settings as the blocks tokens.css documents: light, dark, and the
	 * device's dark (the same values). FourColors writes its own with it.
	 *
	 * @param array<string,string> $light
	 * @param array<string,string> $dark empty for a light-only theme
	 */
	public static function sheet(array $light, array $dark): string
		{
		$decl = static function (array $values, string $indent): string
			{
			$s = '';

			foreach ($values as $name => $value)
				{
				$s .= $indent . $name . ': ' . $value . ";\n";
				}

			return $s;
			};

		$css = ":root {\n" . $decl($light, '  ') . "}\n";

		if ($dark !== [])
			{
			$css .= ":root[data-bs-theme=\"dark\"] {\n" . $decl($dark, '  ') . "}\n"
				. "@media (prefers-color-scheme: dark) {\n  :root:not([data-bs-theme=\"light\"]) {\n" . $decl($dark, '    ') . "  }\n}\n";
			}

		return $css;
		}

	/**
	 * The candidate that reads best on $bg, and its figure.
	 *
	 * @param array{0:int, 1:int, 2:int, 3:float} $bg
	 * @param list<string> $candidates #rrggbb (opaque)
	 * @return array{0:string, 1:float}
	 */
	private static function bestInk(array $bg, array $candidates): array
		{
		$best = null;

		foreach ($candidates as $cand)
			{
			$a = ThemeTokens::rgba($cand);

			if ($a === null || $a[3] < 1.0)
				{
				continue;
				}

			$r = ThemeTokens::ratio($a, $bg);

			if ($best === null || $r > $best[1] + 1e-9)
				{
				$best = [strtolower($cand), $r];
				}
			}

		return $best ?? ['#ffffff', ThemeTokens::ratio([255, 255, 255, 1.0], $bg)];
		}

	/** $c with its lightness moved by $by (-1 to 1). */
	private static function shade(string $c, float $by): string
		{
		[$h, $s, $l] = self::hsl($c);

		return self::hex($h, $s, max(0.0, min(1.0, $l + $by)));
		}

	/** $a moved toward $b by $amount (0 to 1), channel by channel. */
	private static function mix(string $a, string $b, float $amount): string
		{
		$x = ThemeTokens::rgba($a);
		$y = ThemeTokens::rgba($b);

		return sprintf('#%02x%02x%02x',
			(int) round($x[0] + ($y[0] - $x[0]) * $amount),
			(int) round($x[1] + ($y[1] - $x[1]) * $amount),
			(int) round($x[2] + ($y[2] - $x[2]) * $amount));
		}

	/** @return array{0:float, 1:float, 2:float} hue 0-1, saturation, lightness */
	public static function hsl(string $c): array
		{
		$v = ThemeTokens::rgba($c);
		$r = $v[0] / 255;
		$g = $v[1] / 255;
		$b = $v[2] / 255;

		$max = max($r, $g, $b);
		$min = min($r, $g, $b);
		$l   = ($max + $min) / 2;

		if ($max - $min < 1e-12)
			{
			return [0.0, 0.0, $l];
			}

		$d = $max - $min;
		$s = $l > 0.5 ? $d / (2 - $max - $min) : $d / ($max + $min);

		$h = match (true)
			{
			$max === $r => ($g - $b) / $d + ($g < $b ? 6 : 0),
			$max === $g => ($b - $r) / $d + 2,
			default     => ($r - $g) / $d + 4,
			};

		return [$h / 6, $s, $l];
		}

	/** The color of a hue, saturation and lightness, each 0 to 1. */
	public static function hex(float $h, float $s, float $l): string
		{
		if ($s < 1e-12)
			{
			$v = (int) round($l * 255);

			return sprintf('#%02x%02x%02x', $v, $v, $v);
			}

		$q = $l < 0.5 ? $l * (1 + $s) : $l + $s - $l * $s;
		$p = 2 * $l - $q;

		$f = static function (float $t) use ($p, $q): float
			{
			if ($t < 0)
				{
				$t += 1;
				}

			if ($t > 1)
				{
				$t -= 1;
				}

			return match (true)
				{
				$t < 1 / 6 => $p + ($q - $p) * 6 * $t,
				$t < 1 / 2 => $q,
				$t < 2 / 3 => $p + ($q - $p) * (2 / 3 - $t) * 6,
				default    => $p,
				};
			};

		return sprintf('#%02x%02x%02x',
			(int) round($f($h + 1 / 3) * 255),
			(int) round($f($h) * 255),
			(int) round($f($h - 1 / 3) * 255));
		}

	/** A contrast figure as the refusals print it: two places, rounded down. */
	private static function figure(float $r): string
		{
		return number_format(floor($r * 100) / 100, 2);
		}
	}
