<?php
declare(strict_types=1);

namespace Bfm\Core\Template;

/**
 * The stylesheets and scripts every page loads (M3 Part 1, Q6 A): the
 * default theme's, then the active theme's when it is another, each in its
 * theme.json's order; between the two, the one arrangement the active theme
 * asks for and print.css (LOOK Part 2; shared()). layout.tpl prints the two lists ($themeStyles,
 * $themeScripts, shared by core/services.php), so no layout names a theme's
 * folder by address (template-check rule 11).
 *
 * A theme that only changes colors is then one theme.json and one
 * stylesheet: its rules load after the default theme's and win, and every
 * template still comes from the default theme (ThemeResolver).
 *
 * Faults:
 *   - the default theme's theme.json faulty: TemplateError naming each fault.
 *     Every page depends on it; the site is not installed right.
 *   - the active theme's faulty (or missing): the default theme's lists alone,
 *     and one warning a request through $warn naming the faults. (Since M3
 *     Part 6a the account's choice, Settings\ThemeChoice, already falls back
 *     to the default theme for a faulty one; this stays for a resolver given
 *     a name directly.) A theme
 *     folder edited by hand must not take every page down with it; the Look
 *     tab (Part 6) refuses to choose such a theme in the first place.
 *
 * Read once a request (the object lives one request), two small JSON files.
 *
 * VERSION MARKS (U1 Part 0a; M3-DECISIONS-TO-CHECK.md item 1, Danny
 * 2026-12-03): every address this class gives ends in ?v= and a short mark
 * of the file's time and size (mark()), so a browser fetches a changed file
 * at once instead of drawing its cached copy. The theme lists get theirs in
 * urls(); core's own scripts and the icon sprite through asset(), which
 * templates call as bfm_asset($base, 'js/files.js'). A file that is not there gets
 * no mark (the address is printed as it was, and the browser's 404 says so).
 */
final class ThemeAssets
	{
	public const DEFAULT_THEME = 'default';

	/** What a page looks like printed: after the arrangement's sheet, whose bars and columns it takes away. */
	public const PRINT_SHEET = 'css/print.css';

	/** @var array{styles:list<string>, scripts:list<string>}|null paths from the install's root */
	private ?array $lists = null;

	/** @var string|\Closure(): string */
	private string|\Closure $activeTheme;

	/** Whether the theme whose styles load last has a dark look (its theme.json's "dark"). */
	private bool $dark = false;

	/** The arrangement of the theme whose styles load last (one of ThemeManifest::ARRANGEMENTS). */
	private string $arrangement = ThemeManifest::ARRANGEMENTS[0];

	private string $starts = 'device';

	/** @var array<string, list<string>> theme.json's "follows" of the theme whose styles load last (LOOK Part 6c) */
	private array $follows = [];

	/** @var array{0:string, 1:string, 2:string, 3:string}|null theme.json's "colors" of that theme (LOOK Part 6d) */
	private ?array $colors = null;

	/** @var array{0:int, 1:float}|null theme.json's "paper" of that theme (LOOK Part 6d) */
	private ?array $paper = null;

	/** Whether the page is drawn without the colors an Owner chose (drawIn()). */
	private bool $plain = false;

	/**
	 * @param string|(\Closure(): string) $activeTheme the theme's name, or (M3 Part 6a) a closure asked on first use
	 * @param (\Closure(string): void)|null $warn where a faulty active theme is reported
	 */
	public function __construct(
		private readonly string $basePath,
		string|\Closure $activeTheme,
		private readonly string $coreVersion,
		private readonly ?\Closure $warn = null,
	)
		{
		$this->activeTheme = $activeTheme;
		}

	/**
	 * From here on this request's page is drawn in $theme, whatever the
	 * account uses, and without the colors an Owner chose (LOOK Part 6e): the
	 * Look tab, always in the standard look, and its sample of a theme not
	 * in use. Asked for after everything about the theme in use was read
	 * (Settings\LookService::drawStandard(), drawTheme()).
	 */
	public function drawIn(string $theme): void
		{
		$this->activeTheme = $theme;
		$this->lists       = null;
		$this->plain       = true;
		}

	/** Whether drawIn() said so: the account's own colors are then left out (core/services.php, $themeStyles). */
	public function plain(): bool
		{
		return $this->plain;
		}

	/**
	 * Paths from the install's root, "themes/default/css/app.css": the public
	 * folder is the web root, so a page prints {{ $base }}/ before each.
	 *
	 * @return array{styles:list<string>, scripts:list<string>}
	 */
	public function lists(): array
		{
		if ($this->lists !== null)
			{
			return $this->lists;
			}

		$default = ThemeManifest::load($this->basePath, self::DEFAULT_THEME, $this->coreVersion);

		if ($default['manifest'] === null)
			{
			throw new TemplateError('The default theme\'s ' . ThemeManifest::FILE . ' is faulty: ' . implode(' ', $default['faults']));
			}

		$themes = [$default['manifest']];
		$name   = $this->activeTheme instanceof \Closure ? (string) ($this->activeTheme)() : $this->activeTheme;

		if ($name !== self::DEFAULT_THEME)
			{
			$active = ThemeManifest::load($this->basePath, $name, $this->coreVersion);

			if ($active['manifest'] !== null)
				{
				$themes[] = $active['manifest'];
				}
			elseif ($this->warn !== null)
				{
				($this->warn)('The theme "' . $name . '" in use is faulty, so pages use the default theme\'s styles alone: '
					. implode(' ', $active['faults']));
				}
			}

		$last       = $themes[count($themes) - 1];
		$out        = ['styles' => [], 'scripts' => []];
		$this->dark = $last->dark;

		$this->arrangement = $last->arrangement;
		$this->starts      = $last->starts;
		$this->follows     = $last->follows;
		$this->colors      = $last->colors;
		$this->paper       = $last->paper;

		foreach ($themes as $m)
			{
			foreach ($m->name === self::DEFAULT_THEME ? self::shared($m, $last->arrangement) : $m->styles as $path)
				{
				$out['styles'][] = 'themes/' . $m->name . '/' . $path;
				}

			foreach ($m->scripts as $path)
				{
				$out['scripts'][] = 'themes/' . $m->name . '/' . $path;
				}
			}

		return $this->lists = $out;
		}

	/**
	 * The default theme's stylesheets as every page loads them (LOOK Part 2,
	 * 2026-12-29), paths under public/themes/default/: its theme.json's own (the
	 * settings and the parts every arrangement shares), then the sheet of the
	 * arrangement the theme in use asks for, then print.css. One arrangement
	 * a page, so no theme has to undo another's.
	 *
	 * @return list<string>
	 */
	public static function shared(ThemeManifest $default, string $arrangement): array
		{
		return array_merge($default->styles, ['css/arrange-' . $arrangement . '.css', self::PRINT_SHEET]);
		}

	/**
	 * Whether the theme in use has a dark look (M3 Part 6c: the accent
	 * color's stylesheet writes its dark blocks only then): the active
	 * theme's theme.json, or the default's when it is the default or the
	 * active one is faulty.
	 */
	public function dark(): bool
		{
		$this->lists();

		return $this->dark;
		}

	/**
	 * The arrangement the page is drawn in (LOOK Part 3): the one whose sheet
	 * lists() loads, so the frame layout.tpl writes and the sheet that places
	 * it never disagree (a faulty active theme gives the default's of both).
	 */
	public function arrangement(): string
		{
		$this->lists();

		return $this->arrangement;
		}

	/**
	 * 'light' or 'dark' when the theme in use starts so for a visitor and for
	 * anyone who has not chosen (LOOK Part 6b: theme.json's "starts"), or null
	 * when it follows each person's device.
	 */
	public function startLook(): ?string
		{
		$this->lists();

		return $this->starts === 'device' ? null : $this->starts;
		}

	/**
	 * Which of the four colors each of the theme's own settings goes with
	 * (LOOK Part 6c: theme.json's "follows").
	 *
	 * @return array<string, list<string>>
	 */
	public function follows(): array
		{
		$this->lists();

		return $this->follows;
		}

	/**
	 * The four colors the theme in use was drawn in, or null when it does not
	 * say (LOOK Part 6d: theme.json's "colors").
	 *
	 * @return array{0:string, 1:string, 2:string, 3:string}|null
	 */
	public function colors(): ?array
		{
		$this->lists();

		return $this->colors;
		}

	/**
	 * Which of the four colors tints the page, and how much, or null when the
	 * theme does not say (LOOK Part 6d: theme.json's "paper").
	 *
	 * @return array{0:int, 1:float}|null
	 */
	public function paper(): ?array
		{
		$this->lists();

		return $this->paper;
		}

	/**
	 * The stylesheets of the theme in use as texts, in load order: what an
	 * Owner's own color or colors are worked out from and checked on.
	 *
	 * @return list<string>
	 */
	public function texts(): array
		{
		$public = rtrim(str_replace('\\', '/', $this->basePath), '/') . '/public/';

		return array_map(static fn (string $p): string => (string) @file_get_contents($public . $p), $this->lists()['styles']);
		}

	/**
	 * What those stylesheets are, cheaply (each one's size and time, and what
	 * theme.json says of them): changes when the theme or a file of it does.
	 */
	public function stamp(): string
		{
		$public = rtrim(str_replace('\\', '/', $this->basePath), '/') . '/public/';
		$parts  = [$this->dark() ? 'dark' : 'light'];

		foreach ($this->lists()['styles'] as $p)
			{
			$f       = $public . $p;
			$parts[] = $p . ' ' . (is_file($f) ? filesize($f) . ' ' . filemtime($f) : 'missing');
			}

		if ($this->follows !== [])
			{
			$parts[] = (string) json_encode($this->follows);
			}

		if ($this->paper !== null)
			{
			$parts[] = 'paper ' . implode(' ', $this->paper);
			}

		return implode("\n", $parts);
		}

	/**
	 * The two lists as addresses under the install's folder ($base, '' at a
	 * host's root).
	 *
	 * @return array{styles:list<string>, scripts:list<string>}
	 */
	public function urls(string $base): array
		{
		$lists = $this->lists();

		$public = rtrim(str_replace('\\', '/', $this->basePath), '/') . '/public/';
		$url    = static fn (string $p): string => $base . '/' . $p . self::mark($public . $p);

		return [
			'styles'  => array_map($url, $lists['styles']),
			'scripts' => array_map($url, $lists['scripts']),
			];
		}

	/**
	 * ?v= and a short mark of a file's time and size (8 hex digits), or ''
	 * when the file is not there. Not kept between calls: PHP's own stat cache
	 * makes the twenty or so a page asks for cheap, and a long BFM Cron process
	 * still sees a file changed under it.
	 */
	public static function mark(string $file): string
		{
		if (!is_file($file))
			{
			return '';
			}

		$time = @filemtime($file);
		$size = @filesize($file);

		return ($time === false || $size === false) ? '' : '?v=' . hash('crc32b', $time . '-' . $size);
		}

	/**
	 * The address of one of core's own files in the default theme's public
	 * folder ('js/files.js') under the install's folder ($base, '' at a host's
	 * root), with its mark: what bfm_asset($base, 'js/files.js') prints. The
	 * file is looked for in this install's own public folder (next to core/),
	 * whatever theme is in use: core's files are always the default theme's.
	 */
	public static function asset(string $base, string $path): string
		{
		return self::coreAssets($base) . '/' . $path
			. self::mark(\dirname(__DIR__, 2) . '/public/themes/' . self::DEFAULT_THEME . '/' . $path);
		}

	/**
	 * The address of core's own scripts (cron.js, switcher.js and the rest a
	 * layout loads on conditions): the default theme's public folder, which
	 * Part 2 makes core's. One place to change if that folder ever moves.
	 */
	public static function coreAssets(string $base): string
		{
		return $base . '/themes/' . self::DEFAULT_THEME;
		}
	}
