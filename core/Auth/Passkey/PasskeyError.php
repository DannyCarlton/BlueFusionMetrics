<?php
declare(strict_types=1);

namespace Bfm\Core\Auth\Passkey;

/**
 * A passkey registration or login was refused.
 *
 * Two texts, kept apart on purpose:
 *   userMessage  plain words for the person at the browser; never names an
 *                internal check or echoes what they sent
 *   getMessage() the detail for the log (which check failed, and why)
 */
final class PasskeyError extends \RuntimeException
	{
	public function __construct(
		public readonly string $userMessage,
		string $detail = '',
		?\Throwable $previous = null,
	)
		{
		parent::__construct($detail !== '' ? $detail : $userMessage, 0, $previous);
		}
	}
