<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

/**
 * Maps a request to a page function, and builds URLs back from route names.
 *
 * Registration is GET and POST only (A1 Q4) -- an HTML app needs no other verbs,
 * and HEAD is served by GET routes with the body stripped at send time. Routes
 * can be grouped with a shared path prefix and a shared middleware list.
 *
 * Matching is a linear scan grouped by method (A1: fine well past a few hundred
 * routes; no compiled cache in v1). On a path that matches no route for the
 * request's method but DOES match for another, the result is 405 with an Allow
 * header, not 404 -- the resource exists, the verb is wrong.
 *
 * Trailing slash (A1 Q14): a GET/HEAD request for "/projects/" 301-redirects to
 * "/projects". Any other method with a trailing slash is a 404 -- redirecting a
 * POST would drop its body.
 *
 * Fallback routes (M1 Part 6 step 14, P6 correction 6): routes tried only
 * after everything above has found nothing -- no route of any method, no
 * trailing-slash redirect -- and only when the accept closure says yes for
 * the parameters matched. Module pages use them: the route table is built
 * before the account is known, so it cannot list which modules are on, and
 * a fallback can never hide a core address, turn a 405 into something else,
 * or answer an unknown word with anything but 404. With no accept closure
 * set (a test's router), no fallback ever matches. GET fallbacks since Part
 * 6; POST fallbacks since M1 Part 9 step 18c (P9-Q1 A: a module's form posts
 * to the page that drew it). A fallback of one method never makes a 405
 * for the other: a module page that takes no post answers a post with 404.
 */
final class Router
	{
	/** @var array<string, list<Route>> method => routes */
	private array $routes = ['GET' => [], 'POST' => []];

	/** @var array<string, Route> name => route, for url() */
	private array $named = [];

	/** @var array<string, list<string>> route name => middleware ids */
	private array $routeMiddleware = [];

	/** @var array<string, list<Route>> method => routes tried last, in the order added */
	private array $fallbacks = ['GET' => [], 'POST' => []];

	/** @var (\Closure(array<string,string>): bool)|null whether a fallback's match may stand */
	private ?\Closure $acceptFallback = null;

	/** Current group state during registration. */
	private string $prefix = '';

	/** @var list<string> */
	private array $middleware = [];

	private readonly string $appUrl;

	public function __construct(string $appUrl = '')
		{
		$this->appUrl = rtrim($appUrl, '/');
		}

	// -------------------------------------------------------- registration

	/**
	 * @param mixed $handler page function (string name or [file, fn])
	 */
	public function get(string $pattern, mixed $handler, string $name): void
		{
		$this->add('GET', $pattern, $handler, $name);
		}

	/**
	 * @param mixed $handler
	 */
	public function post(string $pattern, mixed $handler, string $name): void
		{
		$this->add('POST', $pattern, $handler, $name);
		}

	/**
	 * A GET route tried only when nothing else matched (see the header). It
	 * carries the group's prefix and middleware, as any route does.
	 *
	 * @param mixed $handler
	 */
	public function fallback(string $pattern, mixed $handler, string $name): void
		{
		$this->addFallback('GET', $pattern, $handler, $name);
		}

	/**
	 * A POST route tried only when nothing else matched (M1 Part 9 step 18c).
	 * Asked through the same accept closure as the GET fallbacks.
	 *
	 * @param mixed $handler
	 */
	public function fallbackPost(string $pattern, mixed $handler, string $name): void
		{
		$this->addFallback('POST', $pattern, $handler, $name);
		}

	/**
	 * @param mixed $handler
	 */
	private function addFallback(string $method, string $pattern, mixed $handler, string $name): void
		{
		if (isset($this->named[$name]))
			{
			throw new \LogicException("Duplicate route name: {$name}");
			}

		$route = new Route($method, $this->prefix . $pattern, $handler, $name);

		$this->routeMiddleware[$name] = $this->middleware;
		$this->fallbacks[$method][]   = $route;
		$this->named[$name]           = $route;
		}

	/**
	 * Whether a fallback route's match may stand, given its parameters. Asked
	 * only for a request nothing else matched, so it may cost a query.
	 *
	 * @param \Closure(array<string,string>): bool $accept
	 */
	public function acceptFallback(\Closure $accept): void
		{
		$this->acceptFallback = $accept;
		}

	/**
	 * Registers a group of routes sharing a path prefix and/or middleware.
	 *
	 * @param array{prefix?:string, middleware?:list<string>} $options
	 */
	public function group(array $options, \Closure $define): void
		{
		$parentPrefix     = $this->prefix;
		$parentMiddleware = $this->middleware;

		$this->prefix     = $parentPrefix . ($options['prefix'] ?? '');
		$this->middleware = [...$parentMiddleware, ...($options['middleware'] ?? [])];

		try
			{
			$define($this);
			}
		finally
			{
			$this->prefix     = $parentPrefix;
			$this->middleware = $parentMiddleware;
			}
		}

	/**
	 * @param mixed $handler
	 */
	private function add(string $method, string $pattern, mixed $handler, string $name): void
		{
		if (isset($this->named[$name]))
			{
			throw new \LogicException("Duplicate route name: {$name}");
			}

		$route = new Route($method, $this->prefix . $pattern, $handler, $name);

		// Carry the group's middleware on the route by name, via a parallel map.
		$this->routeMiddleware[$name] = $this->middleware;

		$this->routes[$method][] = $route;
		$this->named[$name]      = $route;
		}

	// --------------------------------------------------------------- match

	/**
	 * Resolves a request to a RouteMatch, or throws the right HttpException.
	 *
	 * Order of decisions:
	 *   1. exact match for the method -> RouteMatch
	 *   2. GET/HEAD with trailing slash that matches the slashless path -> 301
	 *   3. path matches under a different method -> 405 with Allow
	 *   4. a fallback route of the method that matches and is accepted -> RouteMatch
	 *   5. nothing -> 404
	 */
	public function match(Request $request): RouteMatch
		{
		$method = $request->isGet() ? 'GET' : $request->method;
		$path   = $request->path;

		// 1. Direct match.
		foreach ($this->routes[$method] ?? [] as $route)
			{
			$params = $route->match($path);
			if ($params !== null)
				{
				return new RouteMatch(
					$route->handler,
					$params,
					$route->name,
					$this->routeMiddleware[$route->name] ?? [],
				);
				}
			}

		// 2. Trailing-slash redirect for GET/HEAD.
		if ($method === 'GET' && $path !== '/' && str_ends_with($path, '/'))
			{
			$trimmed = rtrim($path, '/');
			foreach ($this->routes['GET'] as $route)
				{
				if ($route->match($trimmed) !== null)
					{
					throw new class ($trimmed) extends HttpException
						{
						public function __construct(string $to)
							{
							parent::__construct('Redirecting.', ['Location' => $to]);
							}
						public function statusCode(): int
							{
							return 301;
							}
						public function shouldLog(): bool
							{
							return false;
							}
						};
					}
				}
			}

		// 3. Matches under another method -> 405.
		$allowed = [];
		foreach ($this->routes as $m => $routes)
			{
			if ($m === $method)
				{
				continue;
				}
			foreach ($routes as $route)
				{
				if ($route->match($path) !== null)
					{
					$allowed[] = $m;
					break;
					}
				}
			}
		if ($allowed !== [])
			{
			if (in_array('GET', $allowed, true))
				{
				$allowed[] = 'HEAD';
				}
			throw new MethodNotAllowed($allowed);
			}

		// 4. A fallback (module pages), only when its owner accepts the match.
		if ($this->acceptFallback !== null)
			{
			foreach ($this->fallbacks[$method] ?? [] as $route)
				{
				$params = $route->match($path);

				if ($params !== null && ($this->acceptFallback)($params) === true)
					{
					return new RouteMatch(
						$route->handler,
						$params,
						$route->name,
						$this->routeMiddleware[$route->name] ?? [],
					);
					}
				}
			}

		// 5. Nothing.
		throw new NotFound();
		}

	// ----------------------------------------------------------------- url

	/**
	 * The names of the routes of one method, in the order added; fallbacks
	 * (a module's pages) not among them. The help check (U1 Part 1f) asks
	 * which pages need a topic.
	 *
	 * @return list<string>
	 */
	public function names(string $method): array
		{
		return array_values(array_map(static fn (Route $r): string => $r->name, $this->routes[strtoupper($method)] ?? []));
		}

	/**
	 * Builds the path for a named route. Base path is NOT added here -- callers
	 * that need an absolute URL prepend appUrl via urlAbsolute().
	 *
	 * @param array<string,string|int> $params
	 */
	public function url(string $name, array $params = []): string
		{
		if (!isset($this->named[$name]))
			{
			throw new \InvalidArgumentException("No route named \"{$name}\".");
			}

		return $this->named[$name]->url($params);
		}

	/**
	 * The absolute URL for a named route, using the configured app.url. Used for
	 * anything that leaves the app -- email links (B2) especially, where the host
	 * must come from config and never from the request (A1 Q9).
	 *
	 * @param array<string,string|int> $params
	 */
	public function urlAbsolute(string $name, array $params = []): string
		{
		return $this->appUrl . $this->url($name, $params);
		}

	/**
	 * Every registered route as ['method' => ..., 'name' => ..., 'handler' => ...,
	 * 'pattern' => ...]. For introspection: a route-list command, the
	 * http-selftest wiring check that each handler file defines its function,
	 * and (M1 Part 5) the address words a module id may not take. Read-only.
	 * Fallback routes come last: the GET ones, then the POST ones.
	 *
	 * @return list<array{method:string, name:string, handler:mixed, pattern:string}>
	 */
	public function all(): array
		{
		$out = [];
		foreach ($this->routes as $method => $routes)
			{
			foreach ($routes as $route)
				{
				$out[] = ['method' => $method, 'name' => $route->name, 'handler' => $route->handler, 'pattern' => $route->pattern];
				}
			}

		foreach ($this->fallbacks as $method => $routes)
			{
			foreach ($routes as $route)
				{
				$out[] = ['method' => $method, 'name' => $route->name, 'handler' => $route->handler, 'pattern' => $route->pattern];
				}
			}

		return $out;
		}
	}
