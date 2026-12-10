<?php
declare(strict_types=1);

namespace Bfm\Core\Template;

/**
 * A validated template name: "path/to/page" for core, "module::path" for a
 * module (decision D8, Q5).
 *
 * This is the gate in front of every filesystem lookup. A name becomes part of
 * a file path, so anything that could step outside the template folders is
 * refused here, before the resolver builds a single path:
 *
 *   - path segments: lowercase letters, digits, _ and - only, separated by /
 *   - no "..", no "\", no leading "/", no drive letters, no NUL: none of those
 *     characters are in the allowed set, so they cannot appear at all
 *   - module ids and theme names: a lowercase letter, then letters, digits, _
 *
 * Lowercase only, on purpose. Windows (development) ignores case in file names
 * and Linux (production) does not. Allowing "Home" would work on L830 and fail
 * on the server. Refusing it here makes both behave the same.
 */
final class TemplateName
	{
	private const PATH_PATTERN   = '~^[a-z0-9_\-]+(?:/[a-z0-9_\-]+)*$~';
	private const MODULE_PATTERN = '~^[a-z][a-z0-9_]{0,49}$~';
	private const THEME_PATTERN  = '~^[a-z][a-z0-9_\-]{0,49}$~';
	private const MAX_LENGTH     = 200;

	private function __construct(
		public readonly ?string $module,
		public readonly string $path,
	)
		{
		}

	public static function parse(string $name): self
		{
		if ($name === '' || strlen($name) > self::MAX_LENGTH)
			{
			throw new TemplateError('Invalid template name (empty or too long).');
			}

		$module = null;
		$path   = $name;

		$sep = strpos($name, '::');
		if ($sep !== false)
			{
			$module = substr($name, 0, $sep);
			$path   = substr($name, $sep + 2);

			if (!self::isModuleId($module))
				{
				throw new TemplateError('Invalid module id in template name "' . self::printable($name) . '".');
				}
			}

		if (preg_match(self::PATH_PATTERN, $path) !== 1)
			{
			throw new TemplateError(
				'Invalid template name "' . self::printable($name) . '". Use lowercase letters, '
				. 'digits, _ and -, with / between folders, and an optional "module::" prefix.'
			);
			}

		return new self($module, $path);
		}

	public static function isModuleId(string $id): bool
		{
		return preg_match(self::MODULE_PATTERN, $id) === 1;
		}

	public static function isThemeName(string $name): bool
		{
		return preg_match(self::THEME_PATTERN, $name) === 1;
		}

	public function full(): string
		{
		return $this->module === null ? $this->path : $this->module . '::' . $this->path;
		}

	/**
	 * A refused name can contain anything, including control bytes. Before it
	 * goes into a log line, make it safe to print.
	 */
	private static function printable(string $name): string
		{
		$clean = preg_replace('/[^\x20-\x7e]/', '?', $name) ?? '?';

		return strlen($clean) > 80 ? substr($clean, 0, 80) . '...' : $clean;
		}
	}
