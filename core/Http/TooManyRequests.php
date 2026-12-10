<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

/**
 * 429. The same address has tried too many things that do not exist (C4
 * step 10: no-login link codes that match no link), so it waits. Carries
 * Retry-After in seconds. Not logged: the attempts are already counted.
 */
final class TooManyRequests extends HttpException
	{
	public function __construct(string $publicMessage = 'Too many tries. Wait a few minutes and try again.', int $retryAfterSeconds = 60)
		{
		parent::__construct($publicMessage, ['Retry-After' => (string) max(1, $retryAfterSeconds)]);
		}

	public function statusCode(): int
		{
		return 429;
		}
	}
