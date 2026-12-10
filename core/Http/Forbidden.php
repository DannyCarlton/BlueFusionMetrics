<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

/**
 * 403. The request is well-formed and the route exists, but the caller may not
 * do this. Logged at info level (unlike other 4xx) because a pattern of them
 * can indicate probing.
 */
final class Forbidden extends HttpException
	{
	public function __construct(string $publicMessage = 'You do not have access to that.')
		{
		parent::__construct($publicMessage);
		}

	public function statusCode(): int
		{
		return 403;
		}

	public function shouldLog(): bool
		{
		return true;
		}
	}
