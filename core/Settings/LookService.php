<?php
declare(strict_types=1);

namespace Bfm\Core\Settings;

use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Files\FileIntake;
use Bfm\Core\Files\FileKindRules;
use Bfm\Core\Files\FileLimits;
use Bfm\Core\Files\FileSaver;
use Bfm\Core\Files\FilesConfig;
use Bfm\Core\Files\FileStorage;
use Bfm\Core\Files\LogoPicture;
use Bfm\Core\Files\StoredFileStore;
use Bfm\Core\Files\UploadRefused;
use Bfm\Core\Files\UploadSource;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Install\Installer;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Template\AccentStyle;
use Bfm\Core\Template\Compiler;
use Bfm\Core\Template\FourColors;
use Bfm\Core\Template\TemplateName;
use Bfm\Core\Template\ThemeAssets;
use Bfm\Core\Template\ThemeCheck;
use Bfm\Core\Template\ThemeManifest;
use Bfm\Core\Template\ThemeResolver;
use Bfm\Core\Template\ThemeTokens;

/**
 * The Look tab, Access > Look (M3 Part 6a, Q7 A). What pages get as
 * Deps::look().
 *
 *   mayUse()     an Owner of this account, logged in and not acting for
 *                anyone (acting for someone never reaches Owner, P-3 A)
 *   overview()   the installed themes: every folder in themes/, a sound
 *                one with its title, description, picture and the rest of
 *                its theme.json, a faulty one with each reason; which one
 *                this account uses, which it chose, config.php's
 *   choose()     the account's theme: the theme must be installed and pass
 *                every check core/Template/ThemeCheck makes (its
 *                theme.json, its own templates compiling, its layout's
 *                rules, its settings light and dark, readable text), or it
 *                is refused with each reason and nothing is saved. Saved as
 *                the account setting 'look.theme' with a setting.changed
 *                row in the Site log, in one transaction. A bundle's apply
 *                chooses its theme here too, when ticked (Part 8b).
 *   offer()      what a bundle's review says of its theme (Part 8b)
 *   uploadLogo() the account's logo (M3 Part 6b, Q8 A): a PNG, JPEG or WebP
 *                picture, checked as every upload is (FileIntake, C4 §4:
 *                size, name, content, redrawn so nothing hidden in it is
 *                kept, the site's total, the virus scanner), made smaller
 *                when larger than a logo needs (LogoPicture), kept as a
 *                stored file of the account (counted in its total) and
 *                named by the setting 'look.logo' (SiteLogo). An SVG is
 *                refused, as C4 refuses it everywhere: it can carry a
 *                script. The logo it replaces is removed in the same
 *                transaction, its bytes after the commit.
 *   removeLogo() no logo again; the picture removed the same way
 *   logoFile()   the picture for /look/logo/<version>; anyone (the top bar
 *                is on the login page too), no check: it is the account's
 *                public mark
 *   setAccent()  the account's accent color (M3 Part 6c, Q8 A): one color,
 *                refused with each reason when it cannot be read on the
 *                theme in use (core/Template/AccentStyle: as link text on
 *                the page and its boxes, words on buttons of it, a shade of
 *                it on the dark page), else kept as the setting
 *                'look.accent' (SiteAccent) with a setting.changed row
 *   removeAccent() the theme's own colors again
 *   accentFile() the stylesheet for /look/accent/<version>; anyone, as the
 *                logo
 *   setColors()  the account's four colors (LOOK Part 6c, LOOK-Q19 A), for
 *                a theme with the menu at the left: kept as the setting
 *                'look.colors' (SiteColors) with a setting.changed row.
 *                Every other color is worked out from them so that it can
 *                be read (core/Template/FourColors)
 *   removeColors() the theme's own colors again
 *   tryColors()  the stylesheet four colors not saved yet make, for the
 *                sample the tab shows
 *   colorsFile() the stylesheet for /look/colors/<version>; anyone
 *   drawStandard() draws the rest of this request in the standard look,
 *                whatever theme is in use (LOOK Part 6e): the tab itself. A
 *                stylesheet can hide anything, the way back too, so an
 *                Owner can always choose another theme here
 *   drawLogin()  the same for a login page that leads back to the tab (LOOK
 *                Part 7): an Owner who is logged out can always get in to
 *                choose another theme, whatever the one in use hides
 *   drawTheme()  draws it in any installed theme's stylesheets: the sample
 *                the tab shows of a theme that brings no picture
 *   offered()    whether to offer this Owner the new look (LOOK-Q11 A): on
 *                a site that has its menu on top, until a theme is chosen
 *                here or an Owner says No thanks (the setting 'look.offer');
 *                a site keeps its look through an update
 *   closeOffer() No thanks: gone for every Owner of this site
 *
 * Every method but mayUse(), offered(), logoFile(), accentFile(),
 * colorsFile() and drawLogin() answers 403 to anyone else. Themes are still
 * installed only by whoever runs the server (copying a folder; Q7 C
 * refused uploads): nothing here writes a theme's files.
 *
 * The default theme can always be chosen: it is what every faulty choice
 * falls back to, so refusing it could leave an account on a theme it
 * cannot leave. Its files are checked by template-check like any theme's.
 */
final class LookService
	{
	private ?bool $may = null;

	public function __construct(
		private readonly Permissions $permissions,
		private readonly PermissionEngine $engine,
		private readonly SessionContext $session,
		private readonly TenantContext $tenant,
		private readonly ThemeChoice $choice,
		private readonly SettingsStore $store,
		private readonly ActivityLog $log,
		private readonly Transaction $transaction,
		private readonly string $basePath,
		private readonly string $coreVersion,
		private readonly Compiler $compiler,
		private readonly SiteLogo $logo,
		private readonly FileStorage $storage,
		private readonly FileSaver $saver,
		private readonly StoredFileStore $stored,
		private readonly FilesConfig $filesConfig,
		private readonly SiteAccent $accent,
		private readonly SiteColors $colors,
		private readonly ThemeAssets $assets,
		private readonly ThemeResolver $resolver,
	)
		{
		}

	/** The tab's address, from the site's own. */
	public const TAB = '/admin/settings/look';

	/** The largest logo upload: 5 MB, or less if the site's largest file is less. */
	public const LOGO_MAX_BYTES = 5 * 1048576;

	/** The endings a logo may have. */
	public const LOGO_ENDINGS = ['png', 'jpg', 'jpeg', 'webp'];

	/** The setting that says the new look was offered here and answered (LOOK Part 6e). No row: not yet. */
	public const OFFER_KEY = 'look.offer';

	public function mayUse(): bool
		{
		if ($this->may !== null)
			{
			return $this->may;
			}

		if (!$this->tenant->isBound() || !$this->session->isResolved() || $this->session->user() === null
			|| $this->permissions->actingFor() !== null)
			{
			return $this->may = false;
			}

		return $this->may = (bool) ($this->engine->facts((int) $this->session->user()->id)['owner'] ?? false);
		}

	/**
	 * @return array{active:string, stored:?string, configured:string, themes:list<array{name:string, sound:bool,
	 *   title:string, description:string, version:string, author:string, licence:string, dark:bool, starts:string,
	 *   arrangement:string, picture:?string, faults:list<string>, active:bool}>}
	 */
	public function overview(): array
		{
		$this->authorize();

		$active = $this->choice->active();
		$themes = [];

		foreach ($this->installed() as $name)
			{
			$loaded = ThemeManifest::load($this->basePath, $name, $this->coreVersion);
			$m      = $loaded['manifest'];

			$themes[] = [
				'name'        => $name,
				'sound'       => $m !== null,
				'title'       => $m?->title ?? $name,
				'description' => $m?->description ?? '',
				'version'     => $m?->version ?? '',
				'author'      => $m?->author ?? '',
				'licence'     => $m?->licence ?? '',
				'dark'        => $m?->dark ?? false,
				'starts'      => $m?->starts ?? ThemeManifest::STARTS[0],
				'arrangement' => $m?->arrangement ?? ThemeManifest::ARRANGEMENTS[0],
				// From the install's root, as ThemeAssets' lists: a page prints {{ $base }}/ before it.
				'picture'     => $m !== null && $m->picture !== null ? 'themes/' . $name . '/' . $m->picture : null,
				'faults'      => $loaded['faults'],
				'active'      => $name === $active,
				];
			}

		$logo = $this->logo->current();

		return [
			'active'     => $active,
			'stored'     => $this->choice->stored(),
			'configured' => $this->choice->configured(),
			'themes'     => $themes,
			'logo'       => $logo === null ? null : [
				'src'    => 'look/logo/' . $logo['version'],
				'width'  => $logo['width'],
				'height' => $logo['height'],
				'kind'   => ['png' => 'PNG', 'jpeg' => 'JPEG', 'webp' => 'WebP'][$logo['kind']],
				],
			'logoMax'    => FileLimits::words($this->logoMaxBytes()),
			'accent'     => $this->accentOverview(),
			'colors'     => $this->colors->used() ? $this->colorsOverview() : null,
			];
		}

	/**
	 * From here on this request's page is drawn in the standard look, without
	 * the site's own colors. Call it last: everything above reads the theme
	 * in use. Nothing changes where the standard look is the one in use.
	 *
	 * @return bool whether the page now looks different from the site's others
	 */
	public function drawStandard(): bool
		{
		$this->authorize();

		return $this->standard();
		}

	/**
	 * The login page for a visitor whom this tab sent there ($return, where
	 * logging in leads, already made safe): drawn as the tab is. Anyone may
	 * see it so; nothing is read or changed but the look of this one page.
	 */
	public function drawLogin(string $return): void
		{
		$path = (string) strtok($return, '?#');

		if ($path === self::TAB || str_starts_with($path, self::TAB . '/'))
			{
			$this->standard();
			}
		}

	private function standard(): bool
		{
		if ($this->choice->active() === ThemeAssets::DEFAULT_THEME)
			{
			return false;
			}

		$this->assets->drawIn(ThemeAssets::DEFAULT_THEME);
		$this->resolver->useDefault();

		return true;
		}

	/**
	 * From here on this request's page is drawn in $name's stylesheets, on
	 * core's own templates. Null, and nothing changed, when there is no sound
	 * theme of that name on this server.
	 */
	public function drawTheme(string $name): ?ThemeManifest
		{
		$this->authorize();

		if (!TemplateName::isThemeName($name) || !in_array($name, $this->installed(), true))
			{
			return null;
			}

		$m = ThemeManifest::load($this->basePath, $name, $this->coreVersion)['manifest'];

		if ($m !== null)
			{
			$this->assets->drawIn($name);
			$this->resolver->useDefault();
			}

		return $m;
		}

	/** @return array{title:string, picture:?string}|null the look a new site starts with; null: nothing to offer */
	public function offered(): ?array
		{
		if (!$this->mayUse() || $this->store->get(self::OFFER_KEY) !== null)
			{
			return null;
			}

		$active = $this->choice->active();

		if ($active !== ThemeAssets::DEFAULT_THEME
			&& ThemeManifest::load($this->basePath, $active, $this->coreVersion)['manifest']?->arrangement !== ThemeManifest::ARRANGEMENTS[0])
			{
			return null;
			}

		$new = ThemeManifest::load($this->basePath, Installer::NEW_THEME, $this->coreVersion)['manifest'];

		return $new === null ? null : [
			'title'   => $new->title,
			'picture' => $new->picture === null ? null : 'themes/' . $new->name . '/' . $new->picture,
			];
		}

	public function closeOffer(): void
		{
		$this->authorize();
		$this->store->set(self::OFFER_KEY, 'closed', $this->permissions->actorId());
		}

	/**
	 * The four colors for the tab, on a theme with the menu at the left: the
	 * ones chosen (or null) with what was moved so that it can be read and
	 * each reason they cannot be used; the theme's own four, which the color
	 * boxes start from; whether its header stands on the page; whether it
	 * has a dark look; the ready-made sets.
	 *
	 * @return array{four:?list<string>, moved:list<string>, faults:list<string>, theme:list<string>, onPage:bool, dark:bool, ready:array<string, array<string, list<string>>>}
	 */
	private function colorsOverview(): array
		{
		$four  = $this->colors->current();
		$built = $four === null ? null : $this->colors->build($four);

		return [
			'four'   => $four,
			'moved'  => $built['moved'] ?? [],
			'faults' => $built['faults'] ?? [],
			'theme'  => $this->colors->ofTheme(),
			'onPage' => $this->colors->headerOnPage(),
			'dark'   => $this->accent->themeDark(),
			'ready'  => FourColors::READY,
			];
		}

	/**
	 * The account's four colors.
	 *
	 * @param array<string,mixed> $typed by FourColors::NAMES
	 * @return bool false when they are already the ones in use
	 * @throws ThemeRefused naming each reason; nothing saved
	 */
	public function setColors(array $typed): bool
		{
		$this->authorize();

		if (!$this->colors->used())
			{
			throw new ThemeRefused('The theme in use has its menu on top, and takes one accent color, not four. Nothing was saved.');
			}

		$four = FourColors::normalize($typed);

		if ($four === null)
			{
			throw new ThemeRefused('One of the four is not a color. Pick each with its color box, or type it as six hex digits, like #1557c2.');
			}

		$built = $this->colors->build($four);

		if ($built['faults'] !== [])
			{
			throw new ThemeRefused('These four colors were not saved: this theme cannot be read in them.', $built['faults']);
			}

		$before = $this->colors->current();

		if ($before === $four)
			{
			return false;
			}

		$this->transaction->run(function () use ($four, $before): void
			{
			$this->store->set(SiteColors::KEY, SiteColors::value($four), $this->permissions->actorId());
			$this->log->record('setting.changed', 'setting', null, null, ['setting' => SiteColors::KEY,
				'from' => $before === null ? 'the theme\'s' : SiteColors::value($before), 'to' => SiteColors::value($four)]);
			});

		$this->colors->forget();

		return true;
		}

	/** @return bool false when no colors were chosen */
	public function removeColors(): bool
		{
		$this->authorize();

		$removed = $this->transaction->run(function (): bool
			{
			$old = SiteColors::parse($this->store->get(SiteColors::KEY));

			if (!$this->store->delete(SiteColors::KEY))
				{
				return false;
				}

			$this->log->record('setting.changed', 'setting', null, null, ['setting' => SiteColors::KEY,
				'from' => $old === null ? 'four colors' : SiteColors::value($old), 'to' => 'the theme\'s']);

			return true;
			});

		$this->colors->forget();

		return $removed;
		}

	/**
	 * What four colors make before they are saved: for the tab's sample.
	 * Null when $code is not four colors, or the theme in use takes none.
	 *
	 * @return array{css:string, faults:list<string>, light:array<string,string>, dark:array<string,string>, moved:list<string>}|null
	 */
	public function tryColors(string $code): ?array
		{
		$this->authorize();

		$four = FourColors::fromCode($code);

		return $four === null || !$this->colors->used() ? null : $this->colors->build($four);
		}

	/**
	 * The stylesheet for /look/colors/<version>. No permission check: every
	 * page loads it, the login page too.
	 *
	 * @return array{css:string, version:string}|null
	 */
	public function colorsFile(string $version): ?array
		{
		return preg_match('/\A[0-9a-f]{16}\z/', $version) === 1 ? $this->colors->file($version) : null;
		}

	/**
	 * The accent color for the tab: the one chosen (or null), what it
	 * makes in light and dark, and each reason it cannot be read on the
	 * theme now in use (a theme chosen after the color); the theme's own
	 * accent, offered as the color box's starting value.
	 *
	 * @return array{color:?string, light:?string, dark:?string, faults:list<string>, themeColor:string}
	 */
	private function accentOverview(): array
		{
		$color  = $this->accent->current();
		$values = [];

		foreach ($this->accent->sheets() as $css)
			{
			$values = array_merge($values, ThemeTokens::blocks($css)['light']);
			}

		$themeColor = AccentStyle::normalize($values['--bfm-accent'] ?? '') ?? '#1557c2';

		if ($color === null)
			{
			return ['color' => null, 'light' => null, 'dark' => null, 'faults' => [], 'themeColor' => $themeColor];
			}

		$built = $this->accent->build($color);

		return [
			'color'      => $color,
			'light'      => $built['light']['--bfm-link'] ?? null,
			'dark'       => $built['faults'] === [] ? ($built['dark']['--bfm-link'] ?? null) : null,
			'faults'     => $built['faults'],
			'themeColor' => $themeColor,
			];
		}

	/**
	 * The account's accent color: $typed (#rrggbb, #rgb, with or without
	 * the #), checked on the theme in use.
	 *
	 * @return bool false when it is already the accent color
	 * @throws ThemeRefused naming each reason; nothing saved
	 */
	public function setAccent(string $typed): bool
		{
		$this->authorize();

		if ($this->colors->used())
			{
			throw new ThemeRefused('The theme in use has its menu at the left, and takes four colors, not one accent color. Nothing was saved.');
			}

		$color = AccentStyle::normalize($typed);

		if ($color === null)
			{
			throw new ThemeRefused('That is not a color. Pick one with the color box, or type it as six hex digits, like #1557c2.');
			}

		$built = $this->accent->build($color);

		if ($built['faults'] !== [])
			{
			throw new ThemeRefused(
				'The accent color ' . $color . ' was not saved: it cannot be read on this site\'s pages.',
				$built['faults'],
				);
			}

		$before = $this->accent->current();

		if ($before === $color)
			{
			return false;
			}

		$this->transaction->run(function () use ($color, $before): void
			{
			$this->store->set(SiteAccent::KEY, $color, $this->permissions->actorId());
			$this->log->record('setting.changed', 'setting', null, null, ['setting' => SiteAccent::KEY, 'from' => $before ?? 'the theme\'s', 'to' => $color]);
			});

		$this->accent->forget();

		return true;
		}

	/** @return bool false when there was no accent color */
	public function removeAccent(): bool
		{
		$this->authorize();

		$removed = $this->transaction->run(function (): bool
			{
			$old = SiteAccent::parse($this->store->get(SiteAccent::KEY));

			if (!$this->store->delete(SiteAccent::KEY))
				{
				return false;
				}

			$this->log->record('setting.changed', 'setting', null, null, ['setting' => SiteAccent::KEY, 'from' => $old ?? 'a color', 'to' => 'the theme\'s']);

			return true;
			});

		$this->accent->forget();

		return $removed;
		}

	/**
	 * The stylesheet for /look/accent/<version>. No permission check: every
	 * page loads it, the login page too.
	 *
	 * @return array{css:string, version:string}|null
	 */
	public function accentFile(string $version): ?array
		{
		return preg_match('/\A[0-9a-f]{16}\z/', $version) === 1 ? $this->accent->file($version) : null;
		}

	/** The largest logo accepted: LOGO_MAX_BYTES, or the site's largest file if smaller. */
	public function logoMaxBytes(): int
		{
		return min(self::LOGO_MAX_BYTES, $this->saver->maxBytes());
		}

	/**
	 * Checks, keeps and uses $upload as the account's logo.
	 *
	 * @return array{width:int, height:int, scaled:bool}
	 * @throws UploadRefused in plain words; nothing saved, nothing left on disk
	 */
	public function uploadLogo(UploadSource $upload): array
		{
		$this->authorize();

		$ending = strtolower((string) pathinfo($upload->name, PATHINFO_EXTENSION));

		if (in_array($ending, ['svg', 'svgz'], true))
			{
			throw new UploadRefused('An SVG picture can carry a script, so this site does not accept one as a logo (or as any file).' // word: a computer file
				. ' Save the logo as a PNG instead (most drawing programs: Export, then PNG) and upload that.');
			}

		if (!in_array($ending, self::LOGO_ENDINGS, true))
			{
			throw new UploadRefused('A logo must be a PNG, JPEG or WebP picture (a name ending in .png, .jpg, .jpeg or .webp).');
			}

		if ($this->transaction->isOpen())
			{
			throw new \LogicException('A logo is saved in a transaction of its own; it cannot join one already open.');
			}

		// kinds.php's starting kinds, not this account's file_kinds: a site
		// that switched pictures off for its projects may still have a logo.
		// The checks themselves are every upload's (FileIntake). The site's
		// total is checked once, under the lock, with the logo's own size
		// (the upload as sent is not kept).
		$intake  = new FileIntake(new FileKindRules([]), $this->storage, $this->filesConfig->scanner(), $this->logoMaxBytes());
		$checked = $upload->check($intake);

		try
			{
			$kind = substr($checked->kind->check, strlen('picture:'));

			if ($checked->show !== 'picture' || $checked->originalPath === null || !isset(SiteLogo::KINDS[$kind]))
				{
				throw new UploadRefused('This picture could not be cleaned (read and written again so that nothing hidden in it is kept), so it cannot be the logo.'
					. ' Save it again as a PNG and try that.');
				}

			if ($checked->scanState === 'pending')
				{
				throw new UploadRefused('This picture could not be checked for viruses just now, so it was not used. Try again later.');
				}

			$made = LogoPicture::make($checked->mainPath, $kind, $checked->workDir . DIRECTORY_SEPARATOR . 'logo');
			$blob = $this->storage->store($checked->workDir . DIRECTORY_SEPARATOR . 'logo', $this->tenant->accountId());
			}
		finally
			{
			$intake->discard($checked);
			}

		$accountId = $this->tenant->accountId();

		try
			{
			$this->transaction->run(function () use ($blob, $kind, $made, $upload, $accountId): void
				{
				$total = $this->saver->siteTotalBytes();

				if ($total > 0)
					{
					$refusal = FileSaver::spaceRefusal($blob['size'], $this->stored->lockedTotal(), $total);

					if ($refusal !== '')
						{
						throw new UploadRefused($refusal);
						}
					}

				$old = SiteLogo::parse($this->store->get(SiteLogo::KEY));
				$id  = $this->stored->add($blob['name'], $blob['size'], $blob['sha256']);

				$this->store->set(SiteLogo::KEY, SiteLogo::value($id, $kind, $made['width'], $made['height'], substr(bin2hex($blob['sha256']), 0, 16)), $this->permissions->actorId());
				$this->log->record('setting.changed', 'setting', null, null, [
					'setting' => SiteLogo::KEY,
					'from'    => $old === null ? 'none' : 'a logo, ' . $old['width'] . ' x ' . $old['height'],
					'to'      => $upload->name . ', ' . $made['width'] . ' x ' . $made['height'],
					]);

				if ($old !== null)
					{
					$this->dropStored($accountId, $old['id']);
					}
				});
			}
		catch (\Throwable $e)
			{
			$this->storage->delete($accountId, $blob['name']);

			throw $e;
			}

		$this->logo->forget();

		return $made;
		}

	/** @return bool false when there was no logo */
	public function removeLogo(): bool
		{
		$this->authorize();

		$accountId = $this->tenant->accountId();

		$removed = $this->transaction->run(function () use ($accountId): bool
			{
			$old = SiteLogo::parse($this->store->get(SiteLogo::KEY));

			if (!$this->store->delete(SiteLogo::KEY))
				{
				return false;
				}

			$this->log->record('setting.changed', 'setting', null, null, [
				'setting' => SiteLogo::KEY,
				'from'    => $old === null ? 'a logo' : 'a logo, ' . $old['width'] . ' x ' . $old['height'],
				'to'      => 'none',
				]);

			if ($old !== null)
				{
				$this->dropStored($accountId, $old['id']);
				}

			return true;
			});

		$this->logo->forget();

		return $removed;
		}

	/**
	 * The logo's picture, for /look/logo/<version>. No permission check:
	 * the logo is shown in the top bar of every page, the login page too.
	 *
	 * @return array{path:string, type:string, size:int, version:string, ending:string}|null
	 */
	public function logoFile(string $version): ?array
		{
		return preg_match('/\A[0-9a-f]{16}\z/', $version) === 1 ? $this->logo->file($version) : null;
		}

	/**
	 * Inside the transaction: removes a former logo's stored row (unless
	 * something else uses it) and books its bytes for after the commit.
	 */
	private function dropStored(int $accountId, int $storedId): void
		{
		$names = $this->stored->removeUnreferenced([$storedId]);

		if ($names === [])
			{
			return;
			}

		$delete = function () use ($accountId, $names): void
			{
			foreach ($names as $n)
				{
				$this->storage->delete($accountId, $n);
				}
			};

		// uploadLogo() and removeLogo() own their transaction, so this is
		// booked; were it not, the sweep would remove the bytes (a file with
		// no row) a day later.
		$this->transaction->afterCommit($delete);
		}

	/**
	 * What a bundle's review says of the theme the bundle was made for (M3
	 * Part 8b, Q15 A): whether $name is installed on this server, its title,
	 * every reason it cannot be chosen (the same checks as choose()), the
	 * theme this account's pages use, and the one an Owner chose on this tab
	 * (null: none chosen, config.php's theme in use), each with its title.
	 *
	 * @return array{installed:bool, title:string, faults:list<string>, active:string, activeTitle:string, stored:?string, storedTitle:?string}
	 */
	public function offer(string $name): array
		{
		$this->authorize();

		$installed = TemplateName::isThemeName($name) && in_array($name, $this->installed(), true);
		$faults    = [];

		if ($installed && $name !== ThemeAssets::DEFAULT_THEME)
			{
			$faults = ThemeCheck::forChoosing($this->basePath, $name, $this->coreVersion, $this->compiler);
			}

		$active = $this->choice->active();
		$stored = $this->choice->stored();

		return [
			'installed'   => $installed,
			'title'       => $installed ? $this->title($name) : $name,
			'faults'      => $faults,
			'active'      => $active,
			'activeTitle' => $this->title($active),
			'stored'      => $stored,
			'storedTitle' => $stored === null ? null : $this->title($stored),
			];
		}

	/** A theme's title from its theme.json, or its folder name when that does not read. */
	private function title(string $name): string
		{
		return ThemeManifest::load($this->basePath, $name, $this->coreVersion)['manifest']?->title ?? $name;
		}

	/**
	 * $extra joins the Site log line's details (a bundle's name, Part 8b).
	 *
	 * @param array<string,mixed> $extra
	 * @return bool false when $name is already this account's theme
	 * @throws ThemeRefused naming each reason; nothing saved
	 */
	public function choose(string $name, array $extra = []): bool
		{
		$this->authorize();

		if (!TemplateName::isThemeName($name) || !in_array($name, $this->installed(), true))
			{
			throw new ThemeRefused('There is no theme with that name on this server. Choose one from the list.');
			}

		$before = $this->choice->active();

		// Unchanged only when it is in use AND is what is kept: choosing the
		// default over a stored theme that has since become faulty (and so
		// falls back to the default already) still saves the default.
		if ($name === $before && ($this->choice->stored() ?? $this->choice->configured()) === $name)
			{
			return false;
			}

		if ($name !== ThemeAssets::DEFAULT_THEME)
			{
			$faults = ThemeCheck::forChoosing($this->basePath, $name, $this->coreVersion, $this->compiler);

			if ($faults !== [])
				{
				throw new ThemeRefused(
					(count($faults) === 1 ? 'This theme fails one check' : 'This theme fails ' . count($faults) . ' checks')
						. ', so it was not chosen. Whoever installed it on the server can fix '
						. (count($faults) === 1 ? 'it' : 'them') . ':',
					$faults,
					);
				}
			}

		$this->transaction->run(function () use ($name, $before, $extra): void
			{
			$this->store->set(ThemeChoice::KEY, $name, $this->permissions->actorId());
			// A choice made here answers the offer of the new look, whichever it is.
			$this->store->set(self::OFFER_KEY, 'closed', $this->permissions->actorId());
			$this->log->record('setting.changed', 'setting', null, null, ['setting' => ThemeChoice::KEY, 'from' => $before, 'to' => $name] + $extra);
			});

		$this->choice->forget();

		return true;
		}

	/**
	 * The theme folders on this server, the default first, then by name.
	 * A folder whose name is not a theme name is left out (it could never
	 * be chosen or named in config.php).
	 *
	 * @return list<string>
	 */
	private function installed(): array
		{
		$names = [];

		foreach (glob(rtrim(str_replace('\\', '/', $this->basePath), '/') . '/themes/*', GLOB_ONLYDIR) ?: [] as $dir)
			{
			$name = basename($dir);

			if (TemplateName::isThemeName($name))
				{
				$names[] = $name;
				}
			}

		sort($names);
		usort($names, static fn (string $a, string $b): int => ($b === ThemeAssets::DEFAULT_THEME) <=> ($a === ThemeAssets::DEFAULT_THEME));

		return $names;
		}

	/** @throws Forbidden (403) unless mayUse() */
	private function authorize(): void
		{
		if (!$this->mayUse())
			{
			throw new Forbidden('Only an Owner of this site can change its look.');
			}
		}
	}
