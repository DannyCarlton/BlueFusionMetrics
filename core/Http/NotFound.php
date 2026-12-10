<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

/**
 * 404. No matching route, or a route parameter that failed its constraint.
 */
final class NotFound extends HttpException
	{
	public function __construct(string $publicMessage = 'The page you asked for was not found.')
		{
		parent::__construct($publicMessage);
		}

	public function statusCode(): int
		{
		return 404;
		}
	}
