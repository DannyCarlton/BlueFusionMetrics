<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

/**
 * 400. The request itself is malformed -- for example an array smuggled into a
 * field the app reads as a single string (?q[]=x). Request's string accessors
 * throw this rather than letting a TypeError surface deep in a page as a 500.
 */
final class BadRequest extends HttpException
	{
	public function __construct(string $publicMessage = 'The request was malformed.')
		{
		parent::__construct($publicMessage);
		}

	public function statusCode(): int
		{
		return 400;
		}
	}
