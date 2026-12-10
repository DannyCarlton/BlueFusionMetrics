<?php
declare(strict_types=1);

namespace Bfm\Core\Files;

/**
 * A file change the rules refuse (the project is archived, nothing was
 * chosen, too many at once, a folder that cannot take it). The message is
 * plain words for the person who asked; $fields maps a form field to its
 * own message. A refused upload's content is UploadRefused; a missing
 * permission is a 403 (Forbidden); something the person may not see is a
 * 404.
 */
final class FileRefused extends \RuntimeException
	{
	/**
	 * @param array<string,string> $fields form field => message
	 */
	public function __construct(string $message, public readonly array $fields = [])
		{
		parent::__construct($message);
		}
	}
