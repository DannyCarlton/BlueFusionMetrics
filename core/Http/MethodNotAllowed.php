<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

/**
 * 405. The path matched a route, but not for this HTTP method.
 *
 * Carries the methods that ARE allowed, so the handler can send the required
 * `Allow` header (RFC 9110 requires it on a 405).
 */
final class MethodNotAllowed extends HttpException
	{
	/**
	 * @param list<string> $allowed methods valid for this path, e.g. ['GET','HEAD']
	 */
	public function __construct(array $allowed)
		{
		parent::__construct(
			'That method is not allowed here.',
			['Allow' => implode(', ', $allowed)],
		);
		}

	public function statusCode(): int
		{
		return 405;
		}
	}
