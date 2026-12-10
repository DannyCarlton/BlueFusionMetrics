<?php
declare(strict_types=1);

namespace Bfm\Core\Items;

/**
 * An item change the rules refuse (a title too long, a level the project
 * does not name, deleting an item with other people's work beneath it). The
 * message is plain words for the person who asked; $fields maps a form
 * field to its own message when the refusal is about what was typed. A
 * missing permission is not this: that is a 403 (Forbidden) or, for items
 * the person may not see, a 404.
 */
final class ItemRefused extends \RuntimeException
	{
	/**
	 * @param array<string,string> $fields form field => message
	 */
	public function __construct(string $message, public readonly array $fields = [])
		{
		parent::__construct($message);
		}
	}
