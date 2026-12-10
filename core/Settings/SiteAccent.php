<?php
declare(strict_types=1);

namespace Bfm\Core\Settings;

use Bfm\Core\Db\TenantContext;
use Bfm\Core\Template\AccentStyle;
use Bfm\Core\Template\ThemeAssets;

/**
 * This account's accent color (M3 Part 6c, Q8 A): the one color an Owner
 * chose on Access > Look, and the small stylesheet made from it
 * (core/Template/AccentStyle), loaded after the theme's.
 *
 * Kept as the account setting 'look.accent' (SettingsStore, no migration,
 * as look.theme and look.logo): "#rrggbb", lower case. No row: the theme's
 * own colors. A value that does not read (edited by hand) means none; it
 * never breaks a page.
 *
 * The stylesheet's address, /look/accent/<version>, is added to the end of
 * the page's stylesheet list (core/services.php, themeStyles), so no layout
 * changes. version: the first 16 hex of a SHA-256 over AccentStyle::VERSION,
 * the color, the theme in use and each of its stylesheets' size and time,
 * so the address changes when the color, the theme or a theme file does,
 * and browsers may keep it a year. Working it out costs a few file stats a
 * page; the stylesheet itself is made only when it is asked for.
 *
 * Asked for with a theme on which the color cannot be read (the theme
 * changed after the color was chosen), the stylesheet is a comment only:
 * the theme's own colors stay, and the Look tab says so.
 *
 * Machinery: holds the settings store; never on Deps.
 */
final class SiteAccent
	{
	public const KEY = 'look.accent';

	private const VALUE = '/\A#[0-9a-f]{6}\z/';

	private string|false|null $current = null;

	public function __construct(
		private readonly SettingsStore $store,
		private readonly TenantContext $tenant,
		private readonly ThemeAssets $assets,
		private readonly string $basePath,
	)
		{
		}

	/** A stored value, or null when it does not read. */
	public static function parse(?string $value): ?string
		{
		return $value !== null && preg_match(self::VALUE, $value) === 1 ? $value : null;
		}

	/** This account's accent color, or null. Read once a request; forget() after a change. */
	public function current(): ?string
		{
		if ($this->current !== null)
			{
			return $this->current === false ? null : $this->current;
			}

		if (!$this->tenant->isBound())
			{
			return null;
			}

		$color = self::parse($this->store->get(self::KEY));
		$this->current = $color ?? false;

		return $color;
		}

	public function forget(): void
		{
		$this->current = null;
		}

	/**
	 * The stylesheets of the theme in use, as texts in load order (the
	 * default theme's, then the active one's), for AccentStyle.
	 *
	 * @return list<string>
	 */
	public function sheets(): array
		{
		$root = rtrim(str_replace('\\', '/', $this->basePath), '/') . '/public/';

		return array_map(static fn (string $p): string => (string) @file_get_contents($root . $p), $this->assets->lists()['styles']);
		}

	public function themeDark(): bool
		{
		return $this->assets->dark();
		}

	/**
	 * What $color makes on the theme in use: the stylesheet, its faults,
	 * the light and dark values.
	 *
	 * @return array{css:string, faults:list<string>, light:array<string,string>, dark:array<string,string>}
	 */
	public function build(string $color): array
		{
		return AccentStyle::build($color, $this->sheets(), $this->themeDark());
		}

	/** The current stylesheet's version, or null when there is no accent color. */
	public function version(): ?string
		{
		$color = $this->current();

		if ($color === null)
			{
			return null;
			}

		$root  = rtrim(str_replace('\\', '/', $this->basePath), '/') . '/public/';
		$parts = [AccentStyle::VERSION, $color, $this->assets->dark() ? 'dark' : 'light'];

		foreach ($this->assets->lists()['styles'] as $p)
			{
			$f       = $root . $p;
			$parts[] = $p . ' ' . (is_file($f) ? filesize($f) . ' ' . filemtime($f) : 'missing');
			}

		return substr(hash('sha256', implode("\n", $parts)), 0, 16);
		}

	/**
	 * The stylesheet's address from the install's root (a page prints
	 * {{ $base }}/ before it), or null: no accent color, or any fault (a
	 * page must never break over it).
	 */
	public function forPage(): ?string
		{
		try
			{
			$v = $this->version();
			}
		catch (\Throwable)
			{
			return null;
			}

		return $v === null ? null : 'look/accent/' . $v;
		}

	/**
	 * The stylesheet for /look/accent/<version>: only at the current
	 * address. Null otherwise (a 404).
	 *
	 * @return array{css:string, version:string}|null
	 */
	public function file(string $version): ?array
		{
		$v     = $this->version();
		$color = $this->current();

		if ($v === null || $color === null || !hash_equals($v, $version))
			{
			return null;
			}

		$built = $this->build($color);
		$css   = $built['faults'] === []
			? $built['css']
			: '/* The accent color ' . $color . ' cannot be read on the theme in use, so its own colors are used.'
				. ' An Owner can choose another on Access > Look. */' . "\n";

		return ['css' => $css, 'version' => $v];
		}
	}
