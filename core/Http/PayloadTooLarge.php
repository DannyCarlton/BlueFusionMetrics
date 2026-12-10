<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

/**
 * 413. The request is larger than this server accepts. Not logged: it is a
 * person choosing too large a file, not a fault.
 */
final class PayloadTooLarge extends HttpException
	{
	public function __construct(string $publicMessage = 'What was sent is larger than this server accepts.')
		{
		parent::__construct($publicMessage);
		}

	public function statusCode(): int
		{
		return 413;
		}
	}
