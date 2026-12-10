<?php
declare(strict_types=1);

namespace Bfm\Core\Auth;

/**
 * What a contact-address step came to, for the page (B2 step 8).
 *
 *   done       acted on. $code says what happened, for the page's fixed
 *              message (?done=<code>): sent, retrying, failed (the
 *              confirmation mail), saved (stored; mail not set up), cleared,
 *              canceled, unchanged, confirmed, undone
 *   refused    nothing changed; $messages[0] says why (the form stays)
 *   dead_link  the confirm or undo link is unknown, expired, used, or no
 *              longer matches the account
 *   rejected   undo only: the new password was refused; every problem in
 *              $messages, the link still live
 *
 * Messages are plain words, safe to show. No token and no address.
 *
 * $passkeys: undo only (Q-S3 C). The login's passkeys, which Undo does not
 * remove, as [label, added] with the date in the user's time zone, for the
 * page after Undo. Empty otherwise.
 */
final class ContactOutcome
	{
	public const DONE      = 'done';
	public const REFUSED   = 'refused';
	public const DEAD_LINK = 'dead_link';
	public const REJECTED  = 'rejected';

	/**
	 * @param list<string> $messages
	 * @param list<array{label:string, added:string}> $passkeys
	 */
	private function __construct(
		public readonly string $state,
		public readonly string $code,
		public readonly array $messages,
		public readonly array $passkeys = [],
	)
		{
		}

	/** @param list<array{label:string, added:string}> $passkeys */
	public static function done(string $code, array $passkeys = []): self
		{
		return new self(self::DONE, $code, [], array_values($passkeys));
		}

	public static function refused(string $message): self
		{
		return new self(self::REFUSED, '', [$message]);
		}

	public static function deadLink(string $message): self
		{
		return new self(self::DEAD_LINK, '', [$message]);
		}

	/** @param list<string> $problems */
	public static function rejected(array $problems): self
		{
		return new self(self::REJECTED, '', array_values($problems));
		}

	public function is(string $state): bool
		{
		return $this->state === $state;
		}

	public function message(): string
		{
		return $this->messages[0] ?? '';
		}
	}
