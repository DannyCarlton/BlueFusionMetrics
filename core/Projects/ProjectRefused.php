<?php
declare(strict_types=1);

namespace Bfm\Core\Projects;

/**
 * A project change the rules refuse (a name too long, a due date before the
 * start, moving a project inside itself, restoring a sub-project that went
 * to the bin with its parent). The message is plain words for the person
 * who asked; $fields maps a form field to its own message when the
 * refusal is about what was typed. A missing permission is not this: that
 * is a 403 (Forbidden) or, for a project the person may not see, a 404.
 */
final class ProjectRefused extends \RuntimeException
	{
	/**
	 * @param array<string,string> $fields form field => message
	 */
	public function __construct(string $message, public readonly array $fields = [])
		{
		parent::__construct($message);
		}
	}
