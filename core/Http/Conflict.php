<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

/**
 * 409. The thing exists and the person may have it, but not yet: a file
 * still waiting for the virus scanner (C4 Q9 B). Not logged: nothing is
 * wrong.
 */
final class Conflict extends HttpException
	{
	public function __construct(string $publicMessage = 'That is not ready yet. Try again in a few minutes.')
		{
		parent::__construct($publicMessage);
		}

	public function statusCode(): int
		{
		return 409;
		}
	}
