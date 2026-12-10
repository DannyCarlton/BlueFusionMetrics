<?php
declare(strict_types=1);

/**
 * The Look tab (M3 Part 6a, Q7 A), Access > Look. Inside RequireLogin; an
 * Owner of this account, not acting for anyone, checked by Deps::look()
 * before anything is read or changed (403).
 *
 *   GET  /admin/settings/look    the installed themes, which one is in     settings_look
 *                                use, each faulty one with its reasons;
 *                                the logo
 *   POST /admin/settings/look    by its "do" field:                        settings_look_save
 *                                  (none)       choose a theme: every
 *                                     check first; a theme that fails one
 *                                     is refused, naming each reason, and
 *                                     nothing changes
 *                                  logo         upload the logo (Part 6b;
 *                                     multipart, one file in "logo")
 *                                  logo-remove  no logo again
 *                                  accent       the accent color (Part
 *                                     6c; one color in "accent"), refused
 *                                     with each reason when it cannot be
 *                                     read on the theme in use
 *                                  accent-remove  the theme's own colors
 *
 *   GET  /look/logo/{version}    the logo's picture; public (the top bar    look_logo
 *                                is on the login page too); routes.php
 *   GET  /look/accent/{version}  the accent color's stylesheet; public      look_accent
 *                                (every page loads it after the theme's)
 *
 * After a change the POST redirects (303) with ?done=<code>, one of a fixed
 * set of messages. A refusal shows the page again with the reasons (422).
 */

use Bfm\Core\Deps;
use Bfm\Core\Files\LogoPicture;
use Bfm\Core\Files\UploadRefused;
use Bfm\Core\Files\UploadSource;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Http\SecurityHeaders;
use Bfm\Core\Settings\ThemeRefused;

if (!function_exists('settings_look'))
	{
	function settings_look(Request $request, Deps $deps): Response
		{
		return settings_look_page($request, $deps, null);
		}
	}

if (!function_exists('settings_look_page'))
	{
	/**
	 * The tab. $refused: a theme refused (its reasons listed at the top);
	 * $logoError: a logo refused (shown by the logo's form); $accentRefused:
	 * an accent color refused (its reasons by the color's form), $accentTyped
	 * what was sent, so the form keeps it.
	 */
	function settings_look_page(Request $request, Deps $deps, ?ThemeRefused $refused, ?string $logoError = null,
		?ThemeRefused $accentRefused = null, ?string $accentTyped = null): Response
		{
		$failed = $refused !== null || $logoError !== null || $accentRefused !== null;

		// overview() checks the Owner before anything is read (403).
		$o = $deps->look()->overview();

		$response = Response::html($deps->view()->render('admin/settings-look', [
			'tab'        => 'look',
			'notice'     => $failed ? null : settings_look_notice($request),
			'error'      => $refused?->getMessage(),
			'faults'     => $refused?->faults ?? [],
			'themes'     => $o['themes'],
			'activeName' => $o['active'],
			// A stored choice not in use: its theme was taken away or became faulty.
			'lost'       => $o['stored'] !== null && $o['stored'] !== $o['active'] ? $o['stored'] : null,
			'logo'       => $o['logo'],
			'logoMax'    => $o['logoMax'],
			'logoFitWidth'  => LogoPicture::MAX_WIDTH,
			'logoFitHeight' => LogoPicture::MAX_HEIGHT,
			'logoError'  => $logoError,
			'accent'        => $o['accent'],
			'accentError'   => $accentRefused?->getMessage(),
			'accentFaults'  => $accentRefused?->faults ?? [],
			// The color box's value: what was sent when refused (if it reads), else the color in use, else the theme's.
			'accentValue'   => ($accentTyped !== null ? \Bfm\Core\Template\AccentStyle::normalize($accentTyped) : null)
				?? $o['accent']['color'] ?? $o['accent']['themeColor'],
			]));

		return $failed ? $response->withStatus(422) : $response;
		}
	}

if (!function_exists('settings_look_save'))
	{
	function settings_look_save(Request $request, Deps $deps): Response
		{
		$do = $request->post('do');

		if ($do === 'logo')
			{
			return settings_look_logo($request, $deps);
			}

		if ($do === 'logo-remove')
			{
			$removed = $deps->look()->removeLogo();

			return Response::redirect('/admin/settings/look?done=' . ($removed ? 'logo-removed' : 'logo-none'));
			}

		if ($do === 'accent')
			{
			$typed = $request->post('accent');
			$typed = is_string($typed) ? $typed : '';

			try
				{
				$changed = $deps->look()->setAccent($typed);
				}
			catch (ThemeRefused $e)
				{
				return settings_look_page($request, $deps, null, null, $e, $typed);
				}

			return Response::redirect('/admin/settings/look?done=' . ($changed ? 'accent' : 'accent-same'));
			}

		if ($do === 'accent-remove')
			{
			$removed = $deps->look()->removeAccent();

			return Response::redirect('/admin/settings/look?done=' . ($removed ? 'accent-removed' : 'accent-none'));
			}

		$name = $request->post('theme');

		try
			{
			$changed = $deps->look()->choose(is_string($name) ? $name : '');
			}
		catch (ThemeRefused $e)
			{
			return settings_look_page($request, $deps, $e);
			}

		return Response::redirect('/admin/settings/look?done=' . ($changed ? 'chosen' : 'same'));
		}
	}

if (!function_exists('settings_look_logo'))
	{
	/** The logo's upload: one file in "logo". A refusal shows the tab again (422). */
	function settings_look_logo(Request $request, Deps $deps): Response
		{
		$look = $deps->look();

		// 403 before the upload is looked at (uploadLogo checks again).
		if (!$look->mayUse())
			{
			throw new Forbidden('Only an Owner of this site can change its look.');
			}

		$uploads = UploadSource::fromFiles($request->files('logo'));

		if (count($uploads) !== 1)
			{
			return settings_look_page($request, $deps, null, $uploads === [] ? 'Choose a picture for the logo first.' : 'Choose one picture for the logo.');
			}

		try
			{
			$made = $look->uploadLogo($uploads[0]);
			}
		catch (UploadRefused $e)
			{
			return settings_look_page($request, $deps, null, $e->getMessage());
			}

		return Response::redirect('/admin/settings/look?done=' . ($made['scaled'] ? 'logo-smaller' : 'logo'));
		}
	}

if (!function_exists('look_logo'))
	{
	/**
	 * GET /look/logo/{version}: the logo, as C4 sends a picture (its own
	 * type, nosniff, the file's sandbox policy, same-origin only), but kept
	 * by browsers and caches for a year: a new logo has a new address.
	 */
	function look_logo(Request $request, Deps $deps): Response
		{
		$f = $deps->look()->logoFile((string) $request->route('version', ''));

		if ($f === null)
			{
			throw new NotFound();
			}

		$etag    = '"' . $f['version'] . '"';
		$headers = [
			'Content-Type'                 => $f['type'],
			'X-Content-Type-Options'       => 'nosniff',
			'Content-Security-Policy'      => SecurityHeaders::FILE_CSP,
			'Cross-Origin-Resource-Policy' => 'same-origin',
			'Cache-Control'                => 'public, max-age=31536000, immutable',
			'ETag'                         => $etag,
			'Content-Disposition'          => 'inline; filename="logo.' . $f['ending'] . '"',
			];

		$match = $request->header('If-None-Match');

		if ($match !== null && in_array($etag, array_map(static fn (string $t): string => trim(str_starts_with(trim($t), 'W/') ? substr(trim($t), 2) : $t), explode(',', $match)), true))
			{
			return Response::bare(304, array_diff_key($headers, ['Content-Type' => 1, 'Content-Disposition' => 1]));
			}

		return Response::file($f['path'], 0, $f['size'], $headers);
		}
	}

if (!function_exists('look_accent'))
	{
	/**
	 * GET /look/accent/{version}: the accent color's stylesheet, kept by
	 * browsers and caches for a year: a new color, theme or theme file
	 * gives a new address (SiteAccent).
	 */
	function look_accent(Request $request, Deps $deps): Response
		{
		$f = $deps->look()->accentFile((string) $request->route('version', ''));

		if ($f === null)
			{
			throw new NotFound();
			}

		$etag    = '"' . $f['version'] . '"';
		$headers = [
			'Content-Type'                 => 'text/css; charset=utf-8',
			'X-Content-Type-Options'       => 'nosniff',
			'Cross-Origin-Resource-Policy' => 'same-origin',
			'Cache-Control'                => 'public, max-age=31536000, immutable',
			'ETag'                         => $etag,
			];

		$match = $request->header('If-None-Match');

		if ($match !== null && in_array($etag, array_map(static fn (string $t): string => trim(str_starts_with(trim($t), 'W/') ? substr(trim($t), 2) : $t), explode(',', $match)), true))
			{
			return Response::bare(304, array_diff_key($headers, ['Content-Type' => 1]));
			}

		$response = Response::text($f['css']);

		foreach ($headers as $name => $value)
			{
			$response = $response->withHeader($name, $value);
			}

		return $response;
		}
	}

if (!function_exists('settings_look_notice'))
	{
	function settings_look_notice(Request $request): ?string
		{
		return match ($request->query('done'))
			{
			'chosen' => 'Theme chosen. Every page of this site now uses it, for everyone.',
			'same'   => 'That theme was already in use. Nothing changed.',
			'logo'         => 'Logo saved. It shows in the top bar of every page, and at the top of printed pages.',
			'logo-smaller' => 'Logo saved, made smaller to fit (at most ' . LogoPicture::MAX_WIDTH . ' by ' . LogoPicture::MAX_HEIGHT . ' pixels). It shows in the top bar of every page, and at the top of printed pages.',
			'logo-removed' => 'Logo removed. The top bar shows the site\'s name alone.',
			'logo-none'    => 'There was no logo to remove. Nothing changed.',
			'accent'         => 'Accent color saved. Buttons, links and the top bar of every page now use it, for everyone.',
			'accent-same'    => 'That is already the accent color. Nothing changed.',
			'accent-removed' => 'Accent color removed. Pages use the theme\'s own colors again.',
			'accent-none'    => 'There was no accent color to remove. Nothing changed.',
			default  => null,
			};
		}
	}
