<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

/**
 * The outgoing response: a status, headers, cookies and a body, built in one
 * place and sent in one place.
 *
 * Built by page functions via the static makers (html, text, json, redirect).
 * Sent by index.php via send(). Nothing echoes directly; that separation is
 * what lets bin/http-selftest.php exercise the whole request path without a web
 * server -- it inspects the Response object instead of capturing output.
 *
 * Immutable-ish: withHeader(), withStatus(), withCookie() and withoutCookie()
 * return copies. The body is set at construction.
 *
 * Cookies are kept apart from headers (B1): headers are name => one value, so
 * a second Set-Cookie would overwrite the first. Each cookie is sent with its
 * own setcookie() call.
 *
 * A file body (C4 §7, file()): a part of a file on disk, read in pieces as
 * it is sent, never held in memory. Only Files\FileResponse makes one.
 *
 * A streamed body (M1 Part 17 step 27b, stream()): a writer that writes the
 * body to the stream it is given as it builds it (a module's data download,
 * a zip made while it is sent; P17-Q7 A). Nothing is held in memory and no
 * Content-Length is sent, since the size is not known before the end.
 */
final class Response
	{
	/** Cookie defaults: whole site, script cannot read it, not sent cross-site on POST. */
	private const COOKIE_DEFAULTS = [
		'expires'  => 0,        // 0 = until the browser closes
		'path'     => '/',
		'secure'   => false,    // callers set this from app.url's scheme, never the request
		'httponly' => true,
		'samesite' => 'Lax',
	];

	/**
	 * @param array<string,string> $headers
	 * @param array<string,array{value:string, expires:int, path:string, secure:bool, httponly:bool, samesite:string}> $cookies
	 * @param array{path:string, offset:int, length:int}|null $file
	 * @param (\Closure(resource):void)|null $stream
	 */
	private function __construct(
		public readonly int $status,
		private readonly string $body,
		private readonly array $headers,
		private readonly array $cookies = [],
		private readonly ?array $file = null,
		private readonly ?\Closure $stream = null,
	)
		{
		}

	// ------------------------------------------------------------- makers

	public static function html(string $body, int $status = 200): self
		{
		return new self($status, $body, [
			'Content-Type'  => 'text/html; charset=utf-8',
			'Cache-Control' => 'no-store, private',
		]);
		}

	public static function text(string $body, int $status = 200): self
		{
		return new self($status, $body, [
			'Content-Type'  => 'text/plain; charset=utf-8',
			'Cache-Control' => 'no-store, private',
		]);
		}

	/**
	 * JSON with the safe flags: throw on encode failure rather than emit false,
	 * and escape < > & so a JSON payload cannot break out of a <script> context
	 * if ever embedded.
	 */
	public static function json(mixed $data, int $status = 200): self
		{
		$body = json_encode(
			$data,
			JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE
		);

		return new self($status, $body, [
			'Content-Type'  => 'application/json; charset=utf-8',
			'Cache-Control' => 'no-store, private',
		]);
		}

	/**
	 * 204, no body (B2: the BFM Cron address answers this way whatever it
	 * did, so it tells a caller nothing).
	 */
	public static function noContent(): self
		{
		return new self(204, '', [
			'Cache-Control' => 'no-store, private',
		]);
		}

	/**
	 * $length bytes of the file at $path from $offset, as the body (C4 §7).
	 * Content-Length is set here to match. The caller gives every other
	 * header (Files\FileResponse) and has checked the file and the part.
	 *
	 * @param array<string,string> $headers
	 */
	public static function file(string $path, int $offset, int $length, array $headers, int $status = 200): self
		{
		if ($offset < 0 || $length < 0)
			{
			throw new \InvalidArgumentException('A file body needs a part that is not negative.');
			}

		$headers['Content-Length'] = (string) $length;

		return new self($status, '', $headers, [], ['path' => $path, 'offset' => $offset, 'length' => $length]);
		}

	/**
	 * A body written as it is sent (see the header): $writer gets the
	 * output stream and writes to it. The caller gives every header (the
	 * type, Content-Disposition); Cache-Control no-store is added when it
	 * gives none. A writer that throws after the headers have gone ends the
	 * body short; it is logged by the error handler like any other fault.
	 *
	 * @param \Closure(resource):void $writer
	 * @param array<string,string>    $headers
	 */
	public static function stream(\Closure $writer, array $headers, int $status = 200): self
		{
		$headers['Cache-Control'] ??= 'no-store, private';

		return new self($status, '', $headers, [], null, $writer);
		}

	/**
	 * A status and headers with no body: 304 Not Modified, 416 Range Not
	 * Satisfiable (C4 §7).
	 *
	 * @param array<string,string> $headers
	 */
	public static function bare(int $status, array $headers): self
		{
		return new self($status, '', $headers);
		}

	/**
	 * A redirect. 303 by default (A1 Q17): 303 forces the next request to GET,
	 * which is what you want after a form POST. The target is guarded -- see
	 * safeLocation() -- so a redirect can only ever point at this site.
	 */
	public static function redirect(string $location, int $status = 303): self
		{
		return new self($status, '', [
			'Location'      => self::safeLocation($location),
			'Cache-Control' => 'no-store, private',
		]);
		}

	/**
	 * True when $location would be accepted by redirect(). For checking a
	 * user-supplied ?return= value before using it, instead of catching.
	 */
	public static function isSafeLocation(string $location): bool
		{
		try
			{
			self::safeLocation($location);
			return true;
			}
		catch (\InvalidArgumentException)
			{
			return false;
			}
		}

	// ------------------------------------------------------------ mutation

	public function withHeader(string $name, string $value): self
		{
		if (strcasecmp($name, 'Set-Cookie') === 0)
			{
			throw new \LogicException('Use withCookie() for cookies; a header can hold only one.');
			}

		$headers = $this->headers;
		$headers[$name] = $value;
		return new self($this->status, $this->body, $headers, $this->cookies, $this->file, $this->stream);
		}

	public function withStatus(int $status): self
		{
		return new self($status, $this->body, $this->headers, $this->cookies, $this->file, $this->stream);
		}

	/**
	 * Adds the install's folder to a site-address Location header (Q-S2 A).
	 * Called once, by Kernel, on the way out; page code never adds the
	 * folder itself. A response without a Location is returned unchanged.
	 */
	public function withBasePath(string $base): self
		{
		$location = $this->headers['Location'] ?? null;

		if ($base === '' || $location === null)
			{
			return $this;
			}

		$headers             = $this->headers;
		$headers['Location'] = BasePath::prefix($base, $location);

		return new self($this->status, $this->body, $headers, $this->cookies, $this->file, $this->stream);
		}

	/**
	 * Adds (or replaces, by name) a cookie.
	 *
	 * Options: expires (Unix time, 0 = browser session), path, secure,
	 * httponly, samesite ('Lax' | 'Strict' | 'None'). Unlisted options are
	 * refused, so a typo cannot silently fall back to a default.
	 *
	 * @param array<string,mixed> $options
	 */
	public function withCookie(string $name, string $value, array $options = []): self
		{
		$unknown = array_diff_key($options, self::COOKIE_DEFAULTS);
		if ($unknown !== [])
			{
			throw new \InvalidArgumentException('Unknown cookie option(s): ' . implode(', ', array_keys($unknown)));
			}

		$o = array_replace(self::COOKIE_DEFAULTS, $options);

		// Cookie names are RFC 6265 tokens.
		if (!preg_match('/^[A-Za-z0-9!#$%&\'*+\-.^_`|~]+$/', $name))
			{
			throw new \InvalidArgumentException('Invalid cookie name: ' . $name);
			}
		if (!in_array($o['samesite'], ['Lax', 'Strict', 'None'], true))
			{
			throw new \InvalidArgumentException('samesite must be Lax, Strict or None.');
			}
		// Browsers drop SameSite=None without Secure.
		if ($o['samesite'] === 'None' && $o['secure'] !== true)
			{
			throw new \InvalidArgumentException('SameSite=None requires secure.');
			}
		// The __Host- prefix makes the browser refuse the cookie unless it is
		// Secure, Path=/ and has no Domain. Fail here instead of silently.
		if (str_starts_with($name, '__Host-') && ($o['secure'] !== true || $o['path'] !== '/'))
			{
			throw new \InvalidArgumentException('__Host- cookies must be secure with path /.');
			}

		$cookies        = $this->cookies;
		$cookies[$name] = [
			'value'    => $value,
			'expires'  => (int) $o['expires'],
			'path'     => (string) $o['path'],
			'secure'   => (bool) $o['secure'],
			'httponly' => (bool) $o['httponly'],
			'samesite' => (string) $o['samesite'],
		];

		return new self($this->status, $this->body, $this->headers, $cookies, $this->file, $this->stream);
		}

	/**
	 * Tells the browser to delete a cookie. Path and secure must match the
	 * ones it was set with, or the browser keeps the original.
	 *
	 * @param array<string,mixed> $options path, secure, samesite
	 */
	public function withoutCookie(string $name, array $options = []): self
		{
		return $this->withCookie($name, '', array_replace($options, ['expires' => 1]));
		}

	// -------------------------------------------------------------- access

	public function body(): string
		{
		return $this->body;
		}

	/**
	 * The file part sent as the body (file()), or null. For tests.
	 *
	 * @return array{path:string, offset:int, length:int}|null
	 */
	public function bodyFile(): ?array
		{
		return $this->file;
		}

	/**
	 * @return array<string,string>
	 */
	public function headers(): array
		{
		return $this->headers;
		}

	public function header(string $name): ?string
		{
		return $this->headers[$name] ?? null;
		}

	/**
	 * @return array<string,array{value:string, expires:int, path:string, secure:bool, httponly:bool, samesite:string}>
	 */
	public function cookies(): array
		{
		return $this->cookies;
		}

	/**
	 * @return array{value:string, expires:int, path:string, secure:bool, httponly:bool, samesite:string}|null
	 */
	public function cookie(string $name): ?array
		{
		return $this->cookies[$name] ?? null;
		}

	// ---------------------------------------------------------------- send

	/**
	 * Emits status, headers, cookies and body. Called once, by index.php.
	 *
	 * $isHead strips the body for a HEAD request while keeping the headers,
	 * which is what HEAD is for.
	 */
	public function send(bool $isHead = false): void
		{
		if ($this->file !== null || $this->stream !== null)
			{
			// The bytes are sent as stored: no compression on the way out,
			// which would break Content-Length and byte ranges; and no
			// "; charset=UTF-8" added by PHP to a text type, which would be
			// false for a CSV saved in an older encoding or UTF-16 (C4 §4
			// step 6 accepts both).
			@ini_set('zlib.output_compression', '0');
			@ini_set('default_charset', '');

			if (function_exists('apache_setenv'))
				{
				@apache_setenv('no-gzip', '1');
				}
			}

		if (!headers_sent())
			{
			http_response_code($this->status);
			foreach ($this->headers as $name => $value)
				{
				header($name . ': ' . $value);
				}
			foreach ($this->cookies as $name => $c)
				{
				setcookie($name, $c['value'], [
					'expires'  => $c['expires'],
					'path'     => $c['path'],
					'secure'   => $c['secure'],
					'httponly' => $c['httponly'],
					'samesite' => $c['samesite'],
				]);
				}
			}

		if ($isHead)
			{
			return;
			}

		if ($this->file !== null)
			{
			$this->streamFile($this->file['path'], $this->file['offset'], $this->file['length']);
			return;
			}

		if ($this->stream !== null)
			{
			$this->streamBody();
			return;
			}

		echo $this->body;
		}

	/** Whether the body is written as it is sent (stream()). For tests. */
	public function isStreamed(): bool
		{
		return $this->stream !== null;
		}

	/**
	 * Runs the writer of a streamed body into $out (send() uses it with the
	 * output; the self-tests with a memory stream). Nothing for any other
	 * response.
	 *
	 * @param resource $out
	 */
	public function writeStreamTo($out): void
		{
		if ($this->stream !== null)
			{
			($this->stream)($out);
			}
		}

	/**
	 * Sends a streamed body: the output buffers dropped first, as for a file,
	 * no time limit where the host allows it, and output flushed as the
	 * writer goes (php://output is unbuffered once the buffers are gone).
	 */
	private function streamBody(): void
		{
		while (ob_get_level() > 0)
			{
			ob_end_clean();
			}

		@set_time_limit(0);

		$out = @fopen('php://output', 'wb');

		if ($out === false)
			{
			return;
			}

		try
			{
			$this->writeStreamTo($out);
			}
		finally
			{
			fclose($out);
			}
		}

	/**
	 * Sends the file part. The output buffers are dropped first (the error
	 * handler opens one): nothing stray goes ahead of the file, and a large
	 * one is never held in memory. The headers are already sent, so a file
	 * that cannot be opened here only ends the body short; FileService
	 * checked it a moment ago.
	 */
	private function streamFile(string $path, int $offset, int $length): void
		{
		while (ob_get_level() > 0)
			{
			ob_end_clean();
			}

		@set_time_limit(0);

		$out = @fopen('php://output', 'wb');

		if ($out === false)
			{
			return;
			}

		try
			{
			$this->copyFileTo($out, true);
			}
		finally
			{
			fclose($out);
			}
		}

	/**
	 * Copies the file part to $out in 64 KB pieces, flushing each to the
	 * browser when $live, and stopping if the browser goes away. Returns
	 * the bytes written. send() uses it; so do the self-tests, with a
	 * memory stream.
	 *
	 * @param resource $out
	 */
	public function copyFileTo($out, bool $live = false): int
		{
		if ($this->file === null)
			{
			return 0;
			}

		$fh = @fopen($this->file['path'], 'rb');

		if ($fh === false)
			{
			return 0;
			}

		$sent = 0;

		try
			{
			if ($this->file['offset'] > 0 && fseek($fh, $this->file['offset']) !== 0)
				{
				return 0;
				}

			$left = $this->file['length'];

			while ($left > 0)
				{
				$chunk = fread($fh, min(65536, $left));

				if ($chunk === false || $chunk === '')
					{
					break;
					}

				fwrite($out, $chunk);
				$sent += strlen($chunk);
				$left -= strlen($chunk);

				if ($live)
					{
					flush();

					if (connection_aborted() === 1)
						{
						break;
						}
					}
				}
			}
		finally
			{
			fclose($fh);
			}

		return $sent;
		}

	// -------------------------------------------------------------- guard

	/**
	 * Open-redirect guard. The only accepted target is a site-relative path:
	 * one "/" followed by something that is not "/" or "\".
	 *
	 * Refused, in this order:
	 *   - empty;
	 *   - any control character (CR/LF = header injection; browsers also
	 *     silently strip tab and newline from URLs, so "/\t/evil.com" would
	 *     become "//evil.com");
	 *   - any backslash anywhere (browsers treat "\" like "/" here, so
	 *     "/\evil.com" goes to evil.com -- found while planning B1);
	 *   - "//" at the start (protocol-relative: another host);
	 *   - anything not starting with "/" (absolute URLs, bare words).
	 *
	 * Callers that need to redirect to this site's own absolute URL build it as
	 * a "/" path instead. B1's ?return= after login goes through
	 * isSafeLocation() before it gets here.
	 */
	private static function safeLocation(string $location): string
		{
		if ($location === '')
			{
			throw new \InvalidArgumentException('Redirect location is empty.');
			}

		if (preg_match('/[\x00-\x1f\x7f]/', $location))
			{
			throw new \InvalidArgumentException('Refusing redirect with control characters.');
			}

		if (str_contains($location, '\\'))
			{
			throw new \InvalidArgumentException('Refusing redirect containing a backslash: ' . $location);
			}

		if (str_starts_with($location, '//'))
			{
			throw new \InvalidArgumentException('Refusing protocol-relative redirect: ' . $location);
			}

		if (!str_starts_with($location, '/'))
			{
			throw new \InvalidArgumentException(
				'Refusing non-relative redirect: ' . $location . '. Use a site-relative path.'
			);
			}

		return $location;
		}
	}
