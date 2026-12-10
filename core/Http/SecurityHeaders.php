<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

/**
 * Adds the security headers to every routed response, in PHP (A1 Q8: set here
 * AND in .htaccess, because some hosts do not load mod_headers and the .htaccess
 * copies then do nothing).
 *
 * The Content-Security-Policy is strict from day one (A1 Q7). It permits scripts
 * and styles only from the site's own origin -- no inline <script>, no <style>
 * blocks, no style="" attributes, no on*="" handlers in any routed page. This
 * costs nothing now (there are no templates yet) and is very expensive to
 * retrofit once themes and modules exist. The existing components already
 * comply: tooltip and password-field are external .js and .css.
 *
 * A theme or module that needs an external font or CDN adds it through a theme
 * manifest key (M3), which is the correct place -- not by loosening this policy.
 *
 * Note: install.php is not routed (it runs before the kernel) and sets no CSP,
 * so its inline <style> is unaffected.
 */
final class SecurityHeaders implements Middleware
	{
	/**
	 * The policy. Kept as a class constant so it is one obvious thing to review.
	 *
	 *   default-src 'self'   fallback for anything not named below
	 *   script-src  'self'   scripts only from our origin, no inline
	 *   style-src   'self'   styles only from our origin, no inline
	 *   img-src     'self' data:   images from us, plus data: URIs (small inline icons)
	 *   object-src  'none'   no <object>/<embed> (legacy plugin surface)
	 *   base-uri    'self'   a page cannot rewrite its own base URL
	 *   form-action 'self'   forms may only submit back to us
	 *   frame-ancestors 'self'   we may only be framed by ourselves (clickjacking)
	 */
	private const CSP =
		"default-src 'self'; "
		. "script-src 'self'; "
		. "style-src 'self'; "
		. "img-src 'self' data:; "
		. "object-src 'none'; "
		. "base-uri 'self'; "
		. "form-action 'self'; "
		. "frame-ancestors 'self'";

	/**
	 * The policy an uploaded file is sent with (C4 §7): stricter than the
	 * site's. Opened on its own, a file runs nothing and loads nothing, and
	 * is treated as coming from nowhere (sandbox), so even a file that a
	 * browser mistook for a page could not reach the site. Shown inside a
	 * page (a thumbnail, a video), the page's own policy applies instead.
	 */
	public const FILE_CSP = "sandbox; default-src 'none'";

	public function process(Request $request, callable $next): Response
		{
		$response = $next($request);

		// A file response keeps its stricter policy. Any other policy a page
		// set is replaced: no page can loosen the site's.
		$keepCsp = $response->header('Content-Security-Policy') === self::FILE_CSP;

		foreach (self::headers() as $name => $value)
			{
			if ($keepCsp && $name === 'Content-Security-Policy')
				{
				continue;
				}

			$response = $response->withHeader($name, $value);
			}

		return $response;
		}

	/**
	 * The headers as name => value. Public so the error handler sends the
	 * same set on error pages, which are built outside the middleware (gap
	 * found 2026-09-23: a live 403 went out with none of them).
	 *
	 * @return array<string,string>
	 */
	public static function headers(): array
		{
		return [
			'Content-Security-Policy' => self::CSP,
			'X-Content-Type-Options'  => 'nosniff',
			'X-Frame-Options'         => 'SAMEORIGIN',
			'Referrer-Policy'         => 'strict-origin-when-cross-origin',
		];
		}
	}
