<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

/**
 * What a password-reset step came to, for the page (B2 step 7).
 *
 * Request (/password/reset):
 *   refused    nothing sent; the form stays, with $messages[0]
 *   done       the request was acted on; the form is replaced by
 *              $messages[0] (sent, still trying, or could not send)
 *
 * Use (/password/reset/{token}):
 *   dead_link  the link is unknown, expired or already used
 *   rejected   the new password was refused; the form stays, with every
 *              problem in $messages
 *   completed  password set, every login ended
 *
 * Messages are plain words, safe to show. No token, no address beyond the
 * partly hidden one the request message already carries.
 */
final class ResetOutcome
	{
	public const REFUSED   = 'refused';
	public const DONE      = 'done';
	public const DEAD_LINK = 'dead_link';
	public const REJECTED  = 'rejected';
	public const COMPLETED = 'completed';

	/** @param list<string> $messages */
	private function __construct(
		public readonly string $state,
		public readonly array $messages,
	)
		{
		}

	public static function refused(string $message): self
		{
		return new self(self::REFUSED, [$message]);
		}

	public static function done(string $message): self
		{
		return new self(self::DONE, [$message]);
		}

	public static function deadLink(): self
		{
		return new self(self::DEAD_LINK, [
			'This reset link has expired or has already been used. Ask for a new one below.',
		]);
		}

	/** @param list<string> $problems */
	public static function rejected(array $problems): self
		{
		return new self(self::REJECTED, array_values($problems));
		}

	public static function completed(): self
		{
		return new self(self::COMPLETED, ['Your password has been changed. Log in with it now.']);
		}

	public function message(): string
		{
		return $this->messages[0] ?? '';
		}

	public function is(string $state): bool
		{
		return $this->state === $state;
		}
	}
