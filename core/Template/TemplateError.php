<?php
declare(strict_types=1);

namespace Bfm\Core\Template;

/**
 * Anything that goes wrong finding, compiling or running a template.
 *
 * The message is for the log and the debug view only: it can name file paths.
 * The ErrorHandler never shows it to an ordinary visitor (A1 Q12), so a
 * template failure reaches the browser as a plain 500 with a reference number.
 *
 * $templateFile / $templateLine point at the .tpl source, not the compiled
 * cache file, so the log names the file a person actually edits. The message
 * says the same thing in words. getFile()/getLine() are left as PHP set them
 * (where the error was raised): overwriting Exception's own properties would
 * trip compat-check's dynamic-property review for no real gain.
 */
class TemplateError extends \RuntimeException
	{
	public function __construct(
		string $message,
		public readonly string $templateFile = '',
		public readonly int $templateLine = 0,
		?\Throwable $previous = null,
	)
		{
		parent::__construct($message, 0, $previous);
		}
	}
