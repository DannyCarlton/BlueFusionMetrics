<?php
declare(strict_types=1);

namespace Bfm\Core\Files\Read;

/**
 * A reader met something it will not accept (C4 §4, "the readers").
 *
 * $reason is a fixed word FileIntake turns into the uploader's message;
 * the message itself is for logs and tests.
 *   truncated    the file ends before something it says is there
 *   malformed    the structure contradicts itself
 *   too-large    over a cap (entries, table size, one read, the budget)
 *   loop         a chain or tree that comes back on itself
 *   encrypted    locked with a password, so it cannot be checked
 *   unsupported  a valid variant this reader does not read
 *   mismatch     two copies of the same thing disagree
 */
final class ReadError extends \RuntimeException
	{
	public const REASONS = ['truncated', 'malformed', 'too-large', 'loop', 'encrypted', 'unsupported', 'mismatch'];

	public function __construct(public readonly string $reason, string $message)
		{
		parent::__construct($message);
		}
	}
