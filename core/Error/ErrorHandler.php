<?php
declare(strict_types=1);

namespace Bfm\Core\Error;

use Bfm\Core\Http\BasePath;
use Bfm\Core\Http\HttpException;
use Bfm\Core\Http\SecurityHeaders;
use Bfm\Core\Http\WrongAddress;

/**
 * Registers PHP's error, exception, and shutdown handlers, and turns whatever
 * goes wrong into a safe response.
 *
 * Registered FIRST at boot, before the database connection or anything else
 * that can fail, so there is never a window where a failure escapes as a raw
 * PHP message.
 *
 * Decisions this class implements:
 *
 *   Q11 -- deprecations are logged and execution continues; they do not throw
 *          and do not take a page down. Development on 8.1 never emits them;
 *          8.5 does, and the log is where they surface (the dev status page
 *          reads that log). Other warnings/notices DO become exceptions, so a
 *          genuine bug is not silently swallowed.
 *
 *   Q12 -- technical detail reaches the browser only when app.debug is on AND
 *          the request came from the server itself (127.0.0.1 / ::1). Everyone
 *          else gets the reference number; the detail is in the log under it.
 *
 * The handler never echoes from inside handle(); it builds the body and the
 * caller (or the shutdown path) sends it. The one exception is the shutdown
 * handler, which must emit directly because script execution is ending.
 */
final class ErrorHandler
	{
	private bool $handlingFatal = false;

	/**
	 * Renders the themed error page (A2 Q7), or null for the built-in page.
	 *
	 * @var (\Closure(int, string, string, string, list<string>): string)|null
	 */
	private ?\Closure $themedRenderer = null;

	/** Set once a themed render has failed; the rest of the request stays plain. */
	private bool $themedFailed = false;

	/**
	 * @param string $basePath the install's folder ('' at a host's root), added
	 *                         to a redirecting HttpException's Location (Q-S2 A)
	 */
	public function __construct(
		private readonly Logger $logger,
		private readonly bool $debug,
		private readonly bool $viewerIsLocal,
		private readonly string $basePath = '',
	)
		{
		}

	/**
	 * Installs all three handlers and opens an output buffer, so buffered
	 * partial output from a page that then throws can be discarded before the
	 * error page is sent.
	 */
	public function register(): void
		{
		error_reporting(E_ALL);
		ini_set('display_errors', '0');        // we render errors ourselves
		ini_set('display_startup_errors', '0');

		set_error_handler($this->handleError(...));
		set_exception_handler($this->handleUncaught(...));
		register_shutdown_function($this->handleShutdown(...));

		if (ob_get_level() === 0)
			{
			ob_start();
			}
		}

	/**
	 * Turns on themed error pages (A2 Q7). $render receives status, reason
	 * phrase, public message, reference, the already-gated detail lines and
	 * the site's own address when the page should offer it (WrongAddress),
	 * else null, and returns a full HTML page.
	 *
	 * Any failure while rendering -- a broken template, a missing file, the
	 * engine itself -- falls back to the built-in ErrorPage, is logged, and the
	 * themed page is not tried again in this request. Fatal errors caught at
	 * shutdown always use the built-in page: the engine may be what died.
	 *
	 * @param \Closure(int, string, string, string, list<string>, ?string): string $render
	 */
	public function useThemedPages(\Closure $render): void
		{
		$this->themedRenderer = $render;
		}

	/**
	 * PHP error callback. Deprecations are logged and swallowed; everything
	 * else becomes an ErrorException so it travels the same path as a thrown
	 * error.
	 *
	 * @return bool true tells PHP not to run its own handler as well
	 */
	public function handleError(int $severity, string $message, string $file, int $line): bool
		{
		// A silenced expression (@) sets error_reporting to 0 for the call.
		if ((error_reporting() & $severity) === 0)
			{
			return false;
			}

		if ($severity === E_DEPRECATED || $severity === E_USER_DEPRECATED)
			{
			$this->logger->log('deprecation', $message, ['file' => $file, 'line' => $line]);
			return true;
			}

		throw new \ErrorException($message, 0, $severity, $file, $line);
		}

	/**
	 * Uncaught-exception callback. Builds the error response and sends it.
	 */
	public function handleUncaught(\Throwable $e): void
		{
		[$status, $publicMessage, $headers, $reference, $detail] = $this->classify($e);

		// A redirecting exception (the router's trailing-slash 301) names a
		// site address; the folder is added here, as Kernel does for pages.
		if (isset($headers['Location']))
			{
			$headers['Location'] = BasePath::prefix($this->basePath, $headers['Location']);
			}

		$this->discardBuffer();

		// Body first: which page was built (themed or built-in) decides the
		// Content-Security-Policy that goes with it.
		[$body, $builtIn] = $this->body($status, $publicMessage, $reference, $detail, true, $e instanceof WrongAddress ? $e->address() : null);

		$this->sendHeaders($status, $headers, $builtIn);
		echo $body;
		}

	/**
	 * Shutdown callback. Catches a fatal that no exception handler can see --
	 * a parse error, E_ERROR, memory exhaustion -- and still shows the error
	 * page instead of a blank white screen or a half-rendered page.
	 */
	public function handleShutdown(): void
		{
		$last = error_get_last();

		if ($last === null)
			{
			return;
			}

		$fatal = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
		if (!in_array($last['type'], $fatal, true))
			{
			return;
			}

		if ($this->handlingFatal)
			{
			return;
			}
		$this->handlingFatal = true;

		$e = new \ErrorException(
			$last['message'], 0, $last['type'], $last['file'], $last['line']
		);

		$reference = $this->logger->logThrowable('fatal', $e);
		$detail    = $this->debugDetail($e, $reference);

		$this->discardBuffer();
		[$body, $builtIn] = $this->body(500, 'Something went wrong.', $reference, $detail, false);
		if (!headers_sent())
			{
			$this->sendHeaders(500, [], $builtIn);
			}
		echo $body;
		}

	/**
	 * Decides status, public message, headers, reference id, and (debug-gated)
	 * detail for a throwable.
	 *
	 * @return array{0:int, 1:string, 2:array<string,string>, 3:string, 4:list<string>}
	 */
	private function classify(\Throwable $e): array
		{
		if ($e instanceof HttpException)
			{
			$reference = $e->shouldLog()
				? $this->logger->logThrowable('http', $e)
				: '';

			return [
				$e->statusCode(),
				$e->publicMessage(),
				$e->headers(),
				$reference,
				$this->debugDetail($e, $reference),
			];
			}

		// Anything else is a 500 with a generic message; the detail goes to the
		// log under a reference the user can quote.
		$reference = $this->logger->logThrowable('error', $e);

		return [500, 'Something went wrong.', [], $reference, $this->debugDetail($e, $reference)];
		}

	/**
	 * The technical lines, but only if this viewer is allowed to see them.
	 * Everyone else gets an empty list and sees just the reference number.
	 *
	 * @return list<string>
	 */
	private function debugDetail(\Throwable $e, string $reference): array
		{
		if (!$this->debug || !$this->viewerIsLocal)
			{
			return [];
			}

		$lines = [
			$e::class . ': ' . $e->getMessage(),
			$e->getFile() . ':' . $e->getLine(),
		];

		$lines[] = '';
		$lines[] = 'Logged trace (arguments omitted):';
		foreach ($this->logger->formatTrace($e) as $frame)
			{
			$lines[] = '  ' . $frame;
			}

		return $lines;
		}

	/**
	 * The page body, and whether it is the built-in ErrorPage (true) rather
	 * than the themed page or plain text (false).
	 *
	 * @param list<string> $detail
	 * @return array{0:string, 1:bool}
	 */
	private function body(
		int $status,
		string $publicMessage,
		string $reference,
		array $detail,
		bool $allowThemed = true,
		?string $siteAddress = null,
	): array
		{
		if (!$this->wantsHtml())
			{
			return [ErrorPage::text($status, $publicMessage, $reference, $detail), false];
			}

		if ($allowThemed && $this->themedRenderer !== null && !$this->themedFailed)
			{
			try
				{
				return [
					($this->themedRenderer)(
						$status,
						ErrorPage::reason($status),
						$publicMessage,
						$reference,
						$detail,
						$siteAddress,
					),
					false,
				];
				}
			catch (\Throwable $t)
				{
				// Never retry the theme in this request, and never let the
				// error page's own failure hide the original error.
				$this->themedFailed = true;
				try
					{
					$this->logger->logThrowable('error', $t);
					}
				catch (\Throwable)
					{
					// Logging failed too; the built-in page still goes out.
					}
				}
			}

		return [ErrorPage::html($status, $publicMessage, $reference, $detail), true];
		}

	/**
	 * Every header an error response carries, as name => value.
	 *
	 * Error pages are built here, outside the middleware, so SecurityHeaders
	 * never sees them; this sends the same set (gap found 2026-09-23: a live
	 * 403 went out with none). The built-in ErrorPage has an inline style the
	 * site policy forbids, so it gets its own stricter policy instead; the
	 * themed page and plain text get the site policy.
	 *
	 * Public and static so http-selftest can check it without sending headers.
	 *
	 * @param array<string,string> $extra from the HttpException (e.g. Allow);
	 *                                    cannot replace a security header
	 * @return array<string,string>
	 */
	public static function responseHeaders(bool $builtInPage, bool $html, array $extra = []): array
		{
		$out = [
			'Cache-Control' => 'no-store, private',
			'Content-Type'  => ($html ? 'text/html' : 'text/plain') . '; charset=utf-8',
		];

		foreach ($extra as $name => $value)
			{
			$out[$name] = $value;
			}

		foreach (SecurityHeaders::headers() as $name => $value)
			{
			$out[$name] = $value;
			}

		if ($builtInPage)
			{
			$out['Content-Security-Policy'] = ErrorPage::csp();
			}

		return $out;
		}

	/**
	 * @param array<string,string> $headers
	 */
	private function sendHeaders(int $status, array $headers, bool $builtInPage): void
		{
		if (headers_sent())
			{
			return;
			}

		http_response_code($status);

		foreach (self::responseHeaders($builtInPage, $this->wantsHtml(), $headers) as $name => $value)
			{
			header($name . ': ' . $value);
			}
		}

	private function discardBuffer(): void
		{
		while (ob_get_level() > 0)
			{
			ob_end_clean();
			}
		}

	private function wantsHtml(): bool
		{
		$accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');

		// Default to HTML for a bare request; only send plain text when the
		// client clearly did not ask for HTML (e.g. an API/curl Accept).
		if ($accept === '')
			{
			return true;
			}

		return str_contains($accept, 'text/html') || str_contains($accept, '*/*');
		}
	}
