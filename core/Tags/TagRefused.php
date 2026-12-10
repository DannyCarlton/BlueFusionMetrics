<?php
declare(strict_types=1);

namespace Bfm\Core\Tags;

/**
 * A tag change the rules refuse (a name too long or already used, the
 * project's 200 tags reached, 20 on one thing). The message is plain words
 * for the person who asked; $fields maps a form field to its own message
 * when the refusal is about what was typed. A missing permission is not
 * this: that is a 403 (Forbidden) or, for things the person may not see,
 * a 404.
 */
final class TagRefused extends \RuntimeException
	{
	/**
	 * @param array<string,string> $fields form field => message
	 */
	public function __construct(string $message, public readonly array $fields = [])
		{
		parent::__construct($message);
		}
	}
