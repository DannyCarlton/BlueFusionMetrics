<?php
declare(strict_types=1);

namespace Bfm\Core\Error;

/**
 * The built-in error page. Deliberately dependency-free: no template engine, no
 * container, no database. It must render even when the thing that failed IS the
 * template engine or the container, so it builds its own HTML with a plain
 * heredoc and escapes with htmlspecialchars directly.
 *
 * A2 added themed error templates for the ordinary case (ErrorHandler::
 * useThemedPages); this stays as the last-resort fallback the handler drops to
 * when rendering itself fails, when config sets error_pages to 'plain', and for
 * fatal errors caught at shutdown.
 *
 * What a visitor sees: the status, one plain sentence, and a reference number.
 * Technical detail (class, message, file, line, trace) is shown ONLY when debug
 * is on AND the request came from the server itself -- the loopback check is in
 * the handler, which passes $showDetail here already decided.
 */
final class ErrorPage
	{
	/**
	 * The page's only styling, sent as an inline <style> block because this
	 * page may not load anything (the thing that failed could be the theme).
	 *
	 * The strict site policy forbids inline styles, so this page gets its own
	 * policy (csp()) that allows exactly this text, identified by its SHA-256
	 * hash. Change a single character here and the hash changes with it,
	 * automatically; http-selftest checks the two still agree.
	 */
	private const STYLE =
		"\nbody { margin:0; min-height:100vh; display:flex; align-items:center; justify-content:center;" // word: CSS
		. ' font:16px/1.55 system-ui,-apple-system,"Segoe UI",sans-serif; color:#1b1f24; background:#f6f7f9; }'
		. "\nmain { max-width:34rem; margin:1rem; padding:2rem; background:#fff; border:1px solid #dfe3e8; border-radius:6px; }"
		. "\nh1 { margin:0 0 .5rem; font-size:1.3rem; }"
		. "\np { margin:.4rem 0; }"
		. "\n.ref { color:#5b6470; font-size:.9rem; margin-top:1rem; }"
		. "\ncode { font-family:Consolas,Menlo,monospace; }"
		. "\npre { margin-top:1rem; padding:.8rem; background:#f0f2f4; border-radius:4px; overflow-x:auto;"
		. ' font-size:.82rem; white-space:pre-wrap; word-break:break-word; }'
		. "\n@media (prefers-color-scheme: dark) {"
		. "\n body { color:#e3e6ea; background:#16181c; }"
		. "\n main { background:#1f2228; border-color:#343941; }"
		. "\n .ref { color:#9aa3ad; }"
		. "\n pre { background:#2a2e35; }"
		. "\n}\n";

	/**
	 * The Content-Security-Policy for this page. Stricter than the site's:
	 * nothing may load at all (default-src 'none'), no scripts, no forms, and
	 * the one inline style is allowed by hash rather than by 'unsafe-inline'.
	 */
	public static function csp(): string
		{
		return "default-src 'none'; "
			. "style-src '" . self::styleHash() . "'; "
			. "base-uri 'none'; "
			. "form-action 'none'; "
			. "frame-ancestors 'self'";
		}

	/** The CSP source expression for STYLE: 'sha256-' + base64 of the raw digest. */
	public static function styleHash(): string
		{
		return 'sha256-' . base64_encode(hash('sha256', self::STYLE, true));
		}

	/**
	 * Full HTML document for a browser.
	 *
	 * @param list<string> $detail extra technical lines, shown only when the
	 *                             handler has decided the viewer may see them
	 */
	public static function html(
		int $status,
		string $publicMessage,
		string $reference,
		array $detail = [],
	): string
		{
		$h = static fn (string $s): string
			=> htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

		$title = $h($status . ' ' . self::reason($status));
		$msg   = $h($publicMessage);
		$ref   = $h($reference);

		$detailHtml = '';
		if ($detail !== [])
			{
			$rows = '';
			foreach ($detail as $line)
				{
				$rows .= $h($line) . "\n";
				}
			$detailHtml = "<pre>{$rows}</pre>";
			}

		$refHtml = $reference !== ''
			? "<p class=\"ref\">Reference: <code>{$ref}</code></p>"
			: '';

		$style = self::STYLE;

		// The <style> element's content must be exactly STYLE, byte for byte,
		// or the hash in csp() no longer matches and the browser drops it.
		return <<<HTML
			<!doctype html>
			<html lang="en">
			<head>
			<meta charset="utf-8">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<title>{$title}</title>
			<style>{$style}</style>
			</head>
			<body>
			<main>
				<h1>{$title}</h1>
				<p>{$msg}</p>
				{$refHtml}
				{$detailHtml}
			</main>
			</body>
			</html>
			HTML;
		}

	/**
	 * Plain-text version, for a request that did not ask for HTML and for the
	 * absolute-last-resort path when even html() cannot be trusted.
	 *
	 * @param list<string> $detail
	 */
	public static function text(
		int $status,
		string $publicMessage,
		string $reference,
		array $detail = [],
	): string
		{
		$out = $status . ' ' . self::reason($status) . "\n\n" . $publicMessage . "\n";

		if ($reference !== '')
			{
			$out .= "\nReference: " . $reference . "\n";
			}
		if ($detail !== [])
			{
			$out .= "\n" . implode("\n", $detail) . "\n";
			}

		return $out;
		}

	public static function reason(int $status): string
		{
		return match ($status)
			{
			400 => 'Bad Request',
			403 => 'Forbidden',
			404 => 'Not Found',
			405 => 'Method Not Allowed',
			409 => 'Conflict',
			413 => 'Content Too Large',
			429 => 'Too Many Requests',
			500 => 'Internal Server Error',
			503 => 'Service Unavailable',
			default => 'Error',
			};
		}
	}
