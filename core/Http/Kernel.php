<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

use Bfm\Core\Container;
use Bfm\Core\Deps;

/**
 * Turns a Request into a Response. The center of the HTTP layer.
 *
 * handle() does no output: no echo, no header(), no exit. It returns a Response
 * object, and the caller (public/index.php, or the self-test) decides what to do
 * with it. That separation is the whole reason bin/http-selftest.php can drive
 * the real request path without a web server -- it calls handle() and inspects
 * the returned Response.
 *
 * Sequence:
 *   1. Compose the global middleware (core/middleware.php: SecurityHeaders,
 *      SessionMiddleware, CsrfMiddleware) around a core that:
 *   2. matches the route (Router throws NotFound/MethodNotAllowed/301 on miss),
 *   3. composes the route's own group middleware inside the global ones,
 *   4. loads the page function file and calls it with (Request, Deps),
 *   5. returns whatever Response the page produced.
 *
 * Exceptions are NOT caught here. They propagate to the ErrorHandler registered
 * at boot, which is the one place that decides status, logging, and what the
 * viewer may see. Catching them here would duplicate that and risk leaking.
 */
final class Kernel
	{
	/**
	 * @param list<string> $globalMiddleware middleware class ids, outermost first
	 */
	public function __construct(
		private readonly Container $container,
		private readonly Router $router,
		private readonly array $globalMiddleware,
		private readonly string $pagesDir,
	)
		{
		}

	public function handle(Request $request): Response
		{
		// The innermost action: match, then run the matched page function
		// wrapped in its route-group middleware.
		$core = function (Request $request): Response
			{
			$match = $this->router->match($request);

			// U1 Part 1d: the layout's Help link asks which page this is.
			if ($this->container->has(CurrentRoute::class))
				{
				$route = $this->container->get(CurrentRoute::class);

				if ($route instanceof CurrentRoute)
					{
					$route->set($match->routeName, $match->params);
					}
				}

			$runPage = function (Request $request) use ($match): Response
				{
				$request = $request->withRouteParams($match->params);
				return $this->callPage($match->handler, $request);
				};

			return $this->pipeline($match->middleware, $runPage)($request);
			};

		// Wrap the whole thing in the global middleware. On the way out, a
		// redirect gets the install's folder (Q-S2 A): page code and middleware
		// write site addresses as if at the host's root.
		return $this->pipeline($this->globalMiddleware, $core)($request)
			->withBasePath($request->basePath());
		}

	/**
	 * Builds an onion: composes a list of middleware ids around an inner
	 * callable, outermost first, and returns the outer callable.
	 *
	 * @param list<string> $middlewareIds
	 * @param callable(Request): Response $inner
	 * @return callable(Request): Response
	 */
	private function pipeline(array $middlewareIds, callable $inner): callable
		{
		$next = $inner;

		// Wrap from the inside out, so the first id ends up outermost.
		foreach (array_reverse($middlewareIds) as $id)
			{
			$current = $next;
			$next = function (Request $request) use ($id, $current): Response
				{
				$middleware = $this->container->get($id);
				if (!$middleware instanceof Middleware)
					{
					throw new \LogicException(
						"Middleware \"{$id}\" does not implement Middleware."
					);
					}
				return $middleware->process($request, $current);
				};
			}

		return $next;
		}

	/**
	 * Loads the page function's file (if needed) and calls it with the request
	 * and a fresh Deps. Enforces the return type: a page must return a Response.
	 *
	 * @param mixed $handler string function name, or [relativeFile, functionName]
	 */
	private function callPage(mixed $handler, Request $request): Response
		{
		[$file, $function] = $this->resolveHandler($handler);

		if ($file !== null)
			{
			$path = $this->pagesDir . DIRECTORY_SEPARATOR . $file;
			if (!is_file($path))
				{
				throw new \LogicException("Page file not found: {$file}");
				}
			require_once $path;
			}

		if (!function_exists($function))
			{
			throw new \LogicException("Page function not defined: {$function}");
			}

		$deps = $this->container->get(Deps::class);
		if (!$deps instanceof Deps)
			{
			throw new \LogicException('Deps service is misconfigured.');
			}

		$response = $function($request, $deps);

		if (!$response instanceof Response)
			{
			throw new \LogicException(
				"Page function \"{$function}\" must return a Response."
			);
			}

		return $response;
		}

	/**
	 * Normalizes a handler into [file|null, functionName].
	 *
	 * A bare string 'home_show' is looked up by convention: the file is the
	 * function name (home_show -> home_show is defined in home.php, but the
	 * convention here is one file per page named after its main function's
	 * prefix). To keep it explicit and avoid guessing, a string handler is
	 * treated as an already-loaded function name, and a [file, fn] pair names
	 * the file to load. The core routes use the pair form via routes wiring in
	 * step 6; the bare-string form supports functions already in scope (tests).
	 *
	 * @param mixed $handler
	 * @return array{0:?string, 1:string}
	 */
	private function resolveHandler(mixed $handler): array
		{
		if (is_string($handler))
			{
			return [null, $handler];
			}

		if (is_array($handler)
			&& count($handler) === 2
			&& is_string($handler[0])
			&& is_string($handler[1])
		)
			{
			return [$handler[0], $handler[1]];
			}

		throw new \LogicException('Invalid route handler; expected string or [file, function].');
		}
	}
