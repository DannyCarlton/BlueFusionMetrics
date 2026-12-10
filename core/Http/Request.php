<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

/**
 * The incoming request, built once from PHP's superglobals.
 *
 * After this, nothing in the app reads $_GET / $_POST / $_SERVER / $_COOKIE
 * directly -- they are read here, once, and everything else asks this object.
 * That keeps input handling in one auditable place and lets a test build a
 * request without touching globals.
 *
 * Properties are readonly (set once at construction). The class is NOT declared
 * `readonly` -- that is 8.2 syntax and would fatal on the 8.1 development
 * runtime.
 *
 * Route parameters are added later by the router via withRouteParams(), which
 * returns a copy; the original stays immutable.
 */
final class Request
	{
	/**
	 * @param array<string,mixed>  $query   raw $_GET
	 * @param array<string,mixed>  $post    raw $_POST
	 * @param array<string,string> $server  raw $_SERVER (string values only used)
	 * @param array<string,string> $cookies raw $_COOKIE
	 * @param array<string,string> $routeParams filled by the router
	 * @param array<string,mixed>  $files   raw $_FILES (C4 step 8)
	 */
	public function __construct(
		public readonly string $method,
		public readonly string $path,
		private readonly array $query,
		private readonly array $post,
		private readonly array $server,
		private readonly array $cookies,
		private readonly string $appUrl,
		private readonly array $routeParams = [],
		private readonly array $files = [],
	)
		{
		}

	/**
	 * Builds a Request from the live superglobals.
	 *
	 * @param array<string,mixed> $config the loaded config (for app.url)
	 */
	public static function fromGlobals(array $config): self
		{
		$server = $_SERVER;

		$method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));

		// The path is the URL path with the query string and the base path
		// (subdirectory installs) removed. The base path is worked out from
		// SCRIPT_NAME so a site under /app/ still routes correctly.
		$uri  = (string) ($server['REQUEST_URI'] ?? '/');
		$path = parse_url($uri, PHP_URL_PATH);
		$path = is_string($path) ? $path : '/';
		$path = self::stripBasePath($path, (string) ($server['SCRIPT_NAME'] ?? ''));

		return new self(
			method: $method,
			path: $path,
			query: is_array($_GET) ? $_GET : [],
			post: is_array($_POST) ? $_POST : [],
			server: array_map(
				static fn ($v): string => is_scalar($v) ? (string) $v : '',
				$server
			),
			cookies: is_array($_COOKIE) ? array_map(
				static fn ($v): string => is_string($v) ? $v : '',
				$_COOKIE
			) : [],
			appUrl: (string) ($config['app']['url'] ?? ''),
			files: is_array($_FILES) ? $_FILES : [],
		);
		}

	// --------------------------------------------------------------- basics

	/**
	 * HEAD is treated as GET for routing; the kernel strips the body when
	 * sending. This keeps route tables from having to declare HEAD everywhere.
	 */
	public function isGet(): bool
		{
		return $this->method === 'GET' || $this->method === 'HEAD';
		}

	public function isPost(): bool
		{
		return $this->method === 'POST';
		}

	/** The size the request said its body is (CONTENT_LENGTH), or 0. */
	public function contentLength(): int
		{
		$n = $this->server['CONTENT_LENGTH'] ?? '';

		return preg_match('/\A\d{1,18}\z/', $n) === 1 ? (int) $n : 0;
		}

	/**
	 * True when the form arrived with at least one field. PHP empties every
	 * field of a post larger than post_max_size (C4 §4 step 1).
	 */
	public function hasPostFields(): bool
		{
		return $this->post !== [];
		}

	// ------------------------------------------------------------ accessors
	//
	// String accessors return a string or null. If the underlying value is an
	// array -- e.g. ?q[]=x making $_GET['q'] an array -- that is a malformed
	// request for a field meant to be scalar, and throws BadRequest (400)
	// rather than letting a TypeError surface as a 500 deep in a page. Use the
	// explicit *Array accessors for fields that are meant to be arrays.

	public function query(string $key, ?string $default = null): ?string
		{
		return $this->scalar($this->query, $key, $default);
		}

	public function queryInt(string $key, ?int $default = null): ?int
		{
		$value = $this->query($key);
		if ($value === null || !preg_match('/^-?\d+$/', $value))
			{
			return $default;
			}
		return (int) $value;
		}

	public function post(string $key, ?string $default = null): ?string
		{
		return $this->scalar($this->post, $key, $default);
		}

	public function postInt(string $key, ?int $default = null): ?int
		{
		$value = $this->post($key);
		if ($value === null || !preg_match('/^-?\d+$/', $value))
			{
			return $default;
			}
		return (int) $value;
		}

	/**
	 * @return array<array-key,mixed>
	 */
	public function queryArray(string $key): array
		{
		$value = $this->query[$key] ?? null;
		return is_array($value) ? $value : [];
		}

	/**
	 * @return array<array-key,mixed>
	 */
	public function postArray(string $key): array
		{
		$value = $this->post[$key] ?? null;
		return is_array($value) ? $value : [];
		}

	/**
	 * One field's entry in $_FILES as PHP built it, or null when the form
	 * had no such field. Not checked here: Bfm\Core\Files\UploadSource
	 * reads it (fromFiles), and FileIntake checks every file.
	 */
	public function files(string $key): mixed
		{
		return $this->files[$key] ?? null;
		}

	public function route(string $key, ?string $default = null): ?string
		{
		return $this->routeParams[$key] ?? $default;
		}

	/**
	 * @return array<string,string>
	 */
	public function routeParams(): array
		{
		return $this->routeParams;
		}

	public function header(string $name): ?string
		{
		// HTTP headers arrive in $_SERVER as HTTP_UPPER_SNAKE.
		$key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
		return $this->server[$key] ?? null;
		}

	public function cookie(string $name): ?string
		{
		return $this->cookies[$name] ?? null;
		}

	/**
	 * The raw query string as the browser sent it, without the "?", or ''.
	 * For rebuilding the current address (RequireLogin's ?return=); read
	 * values with query() instead.
	 */
	public function queryString(): string
		{
		return $this->server['QUERY_STRING'] ?? '';
		}

	// --------------------------------------------------------- environment

	/**
	 * The client's address. Deliberately the raw REMOTE_ADDR and nothing else
	 * (A1 Q10): forwarded-IP headers are never trusted, because any client can
	 * forge them. Behind a real proxy this reports the proxy. B1's login lockout
	 * counts per login name only (P-8b), so the address is recorded, not used
	 * to lock anyone out.
	 */
	public function clientIp(): string
		{
		return $this->server['REMOTE_ADDR'] ?? '';
		}

	/**
	 * Whether the request is HTTPS. Taken from the configured app.url scheme,
	 * NOT from the request (A1 Q9/Q10): the request's own signals (HTTPS var,
	 * X-Forwarded-Proto) are forgeable, and this value governs the secure-cookie
	 * flag in B1, so it must come from configuration.
	 */
	public function isSecure(): bool
		{
		return str_starts_with($this->appUrl, 'https://');
		}

	/**
	 * The folder the site is installed in, from app.url: '' at a host's root,
	 * else e.g. '/pm' (Q-S2 A; see BasePath). $this->path has it removed
	 * already; Kernel adds it back to outgoing redirects.
	 */
	public function basePath(): string
		{
		return BasePath::fromAppUrl($this->appUrl);
		}

	// ------------------------------------------------------------- mutation

	/**
	 * Returns a copy with route parameters set. The router calls this after a
	 * match; the original request stays unchanged.
	 *
	 * @param array<string,string> $params
	 */
	public function withRouteParams(array $params): self
		{
		return new self(
			method: $this->method,
			path: $this->path,
			query: $this->query,
			post: $this->post,
			server: $this->server,
			cookies: $this->cookies,
			appUrl: $this->appUrl,
			routeParams: $params,
			files: $this->files,
		);
		}

	// -------------------------------------------------------------- helpers

	/**
	 * @param array<array-key,mixed> $source
	 */
	private function scalar(array $source, string $key, ?string $default): ?string
		{
		if (!array_key_exists($key, $source))
			{
			return $default;
			}

		$value = $source[$key];

		if (is_array($value))
			{
			throw new BadRequest(
				'A field that should be a single value was sent as a list.'
			);
			}

		return is_scalar($value) ? (string) $value : $default;
		}

	private static function stripBasePath(string $path, string $scriptName): string
		{
		// SCRIPT_NAME is like /app/index.php; the base is its directory, /app.
		$base = str_replace('\\', '/', dirname($scriptName));
		$base = rtrim($base, '/');

		if ($base !== '' && $base !== '/' && str_starts_with($path, $base))
			{
			$path = substr($path, strlen($base));
			}

		return $path === '' ? '/' : $path;
		}
	}
