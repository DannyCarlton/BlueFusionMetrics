<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

/**
 * The result of the router matching a request: which route matched, its page
 * function, and the parameters pulled out of the path.
 *
 * A plain carrier. The kernel reads the handler and the params from it.
 */
final class RouteMatch
	{
	/**
	 * @param mixed                 $handler the page function to call
	 * @param array<string,string>  $params  parameters extracted from the path
	 * @param list<string>          $middleware middleware class ids for this route's group
	 */
	public function __construct(
		public readonly mixed $handler,
		public readonly array $params,
		public readonly string $routeName,
		public readonly array $middleware = [],
	)
		{
		}
	}
