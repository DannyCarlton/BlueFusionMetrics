<?php
declare(strict_types=1);

namespace Bfm\Core\People;

/**
 * A change to a person that the rules refuse (a login name taken, the last
 * active Owner, switching yourself off). The message is plain words for the
 * person who asked; pages and bin tools show it as it is. $fields names the
 * form boxes it is about, when there are any. A missing permission is not
 * this: that is a 403 (Forbidden).
 */
final class PeopleRefused extends \RuntimeException
	{
	/**
	 * @param array<string,string> $fields form field => what is wrong with it
	 */
	public function __construct(string $message, public readonly array $fields = [])
		{
		parent::__construct($message);
		}
	}
