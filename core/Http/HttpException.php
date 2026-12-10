<?php
declare(strict_types=1);

namespace Bfm\Core\Http;

/**
 * An exception that carries an HTTP status and a message safe to show a user.
 *
 * The distinction that matters: getMessage() on an ordinary exception may hold
 * anything -- SQL, a file path, a credential fragment. The publicMessage() on
 * an HttpException is written to be shown to a stranger. The error handler
 * shows publicMessage() and logs everything else.
 *
 * Subclasses fix the status. Throw `new NotFound()` and the handler knows it is
 * a 404 with a safe message, no logging (404s are noise), no leak.
 */
abstract class HttpException extends \RuntimeException
	{
	/**
	 * @param array<string,string> $headers extra response headers (e.g. Allow)
	 */
	public function __construct(
		private readonly string $publicMessage,
		private readonly array $headers = [],
		?\Throwable $previous = null,
	)
		{
		parent::__construct($publicMessage, 0, $previous);
		}

	abstract public function statusCode(): int;

	public function publicMessage(): string
		{
		return $this->publicMessage;
		}

	/**
	 * @return array<string,string>
	 */
	public function headers(): array
		{
		return $this->headers;
		}

	/**
	 * Whether the error handler should write this to the log. 4xx caused by the
	 * client is usually noise; 5xx and 403 are worth keeping. Subclasses
	 * override.
	 */
	public function shouldLog(): bool
		{
		return $this->statusCode() >= 500;
		}
	}
