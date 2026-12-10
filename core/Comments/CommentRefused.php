<?php
declare(strict_types=1);

namespace Bfm\Core\Comments;

/**
 * A comment or discussion change the rules refuse (comments closed, the
 * project archived, a mention of someone who cannot see the thing, a
 * discussion with other people's replies). The message is plain words for
 * the person who asked; $fields maps a form field to its own message when
 * the refusal is about what was typed. A missing permission is a 403
 * (Forbidden); something the person may not see is a 404.
 */
final class CommentRefused extends \RuntimeException
	{
	/**
	 * @param array<string,string> $fields form field => message
	 */
	public function __construct(string $message, public readonly array $fields = [])
		{
		parent::__construct($message);
		}
	}
