<?php
declare(strict_types=1);

namespace Bfm\Core\Settings;

use Bfm\Core\Db\TenantContext;
use Bfm\Core\Template\FourColors;
use Bfm\Core\Template\ThemeAssets;

/**
 * This account's four colors (LOOK Part 6c, LOOK-Q19 A, Q20 A): the header,
 * the menu, buttons and links, and a highlight, which an Owner chose on
 * Access > Look for the whole site, and the stylesheet made from them
 * (core/Template/FourColors), loaded after the theme's.
 *
 * For a theme with the menu at the left. A theme with the menu on top keeps
 * its one accent color (SiteAccent): there the four are kept, and no page
 * loads them. They stay when the Owner changes from one theme to another.
 *
 * Kept as the account setting 'look.colors' (SettingsStore, no migration, as
 * look.theme, look.logo and look.accent): four of #rrggbb, lower case, one
 * space between, in FourColors::NAMES's order. No row: the theme's own
 * colors. A value that does not read (edited by hand) means none; it never
 * breaks a page.
 *
 * The stylesheet's address is /look/colors/<version>, worked out as the
 * accent's (SiteAccent): it changes when the colors, the theme or a theme
 * file does, so browsers may keep it a year.
 *
 * Machinery: holds the settings store; never on Deps.
 */
final class SiteColors
	{
	public const KEY = 'look.colors';

	private const VALUE = '/\A#[0-9a-f]{6}(?: #[0-9a-f]{6}){3}\z/';

	/** @var array{0:string, 1:string, 2:string, 3:string}|false|null */
	private array|false|null $current = null;

	public function __construct(
		private readonly SettingsStore $store,
		private readonly TenantContext $tenant,
		private readonly ThemeAssets $assets,
	)
		{
		}

	/**
	 * A stored value, or null when it does not read.
	 *
	 * @return array{0:string, 1:string, 2:string, 3:string}|null
	 */
	public static function parse(?string $value): ?array
		{
		return $value !== null && preg_match(self::VALUE, $value) === 1 ? explode(' ', $value) : null;
		}

	/** @param array{0:string, 1:string, 2:string, 3:string} $four */
	public static function value(array $four): string
		{
		return implode(' ', $four);
		}

	/** Whether the theme in use takes four colors: one with the menu at the left. */
	public function used(): bool
		{
		return $this->assets->arrangement() === 'side';
		}

	/**
	 * This account's four, or null. Read once a request; forget() after a change.
	 *
	 * @return array{0:string, 1:string, 2:string, 3:string}|null
	 */
	public function current(): ?array
		{
		if ($this->current !== null)
			{
			return $this->current === false ? null : $this->current;
			}

		if (!$this->tenant->isBound())
			{
			return null;
			}

		$four = self::parse($this->store->get(self::KEY));
		$this->current = $four ?? false;

		return $four;
		}

	public function forget(): void
		{
		$this->current = null;
		}

	/** @return array{0:string, 1:string, 2:string, 3:string} the theme's own four, to start from */
	public function ofTheme(): array
		{
		return $this->assets->colors() ?? FourColors::ofTheme($this->assets->texts());
		}

	/** Whether the header of the theme in use stands on the page itself. */
	public function headerOnPage(): bool
		{
		return FourColors::headerOnPage($this->assets->texts());
		}

	/**
	 * What $four makes on the theme in use.
	 *
	 * @param array{0:string, 1:string, 2:string, 3:string} $four
	 * @return array{css:string, faults:list<string>, light:array<string,string>, dark:array<string,string>, moved:list<string>}
	 */
	public function build(array $four): array
		{
		return FourColors::build($four, $this->assets->texts(), $this->assets->dark(), $this->assets->follows(), $this->assets->paper());
		}

	/** The current stylesheet's version, or null when no colors are chosen or the theme takes none. */
	public function version(): ?string
		{
		$four = $this->current();

		return $four === null || !$this->used()
			? null
			: substr(hash('sha256', FourColors::VERSION . "\n" . self::value($four) . "\n" . $this->assets->stamp()), 0, 16);
		}

	/**
	 * The stylesheet's address from the install's root (a page prints
	 * {{ $base }}/ before it), or null: none, or any fault (a page must never
	 * break over it).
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

		return $v === null ? null : 'look/colors/' . $v;
		}

	/**
	 * The stylesheet for /look/colors/<version>: only at the current address.
	 * Null otherwise (a 404).
	 *
	 * @return array{css:string, version:string}|null
	 */
	public function file(string $version): ?array
		{
		$v    = $this->version();
		$four = $this->current();

		if ($v === null || $four === null || !hash_equals($v, $version))
			{
			return null;
			}

		$built = $this->build($four);

		return ['css' => $built['faults'] === [] ? $built['css']
			: "/* These four colors cannot be used on the theme in use, so its own are. An Owner can choose others on Access > Look. */\n", 'version' => $v];
		}
	}
