<?php
declare(strict_types=1);

namespace Bfm\Core\Template;

/**
 * Turns a template name into a .tpl file. First hit wins.
 *
 * M3 Part 2 (Q10 A, reversing D8 Q3): one copy of each core template.
 * core/templates/ IS the default theme's templates; themes/default/ holds
 * only its theme.json (and public/themes/default/ its files). Another theme
 * holds only the templates it changes.
 *
 * Module template, "osh::students/list":
 *   1. {theme}/modules/{module}/{name}.tpl, {theme} being the active theme's
 *      templates folder (core/templates for the default theme)
 *   2. (removed in M1 Part 5) modules/{module}/templates/{name}.tpl. Every
 *      module is CBS (Q1a C) and may carry no .tpl (P-4 A); a .tpl compiles
 *      to PHP, so a module folder is never read for templates.
 *
 * Core template, "projects/show":
 *   3. themes/{active}/templates/{name}.tpl   (not for the default theme)
 *   4. (removed in M3 Part 2) themes/default/templates/{name}.tpl
 *   5. core/templates/{name}.tpl
 *
 * A module name never reaches levels 3 and 5 and a core name never reaches
 * 1: nothing a module ships can be found under a core name (D8 Q4).
 *
 * Every hit is confirmed with realpath() to sit inside the folder it was looked
 * up in, so a symlink or junction inside a theme cannot point the lookup at a
 * file elsewhere on the server. Results are cached for the life of the object
 * (one request).
 */
final class ThemeResolver
	{
	/** @var array<string,string> template name => real path */
	private array $found = [];

	private readonly string $basePath;

	private ?string $activeTheme = null;

	/** @var (\Closure(): string)|null asked once, on first use (M3 Part 6a) */
	private ?\Closure $chooser = null;

	/**
	 * $activeTheme is the theme's folder name, or (M3 Part 6a, Q7 A) a
	 * closure asked once, the first time a template is looked up: the
	 * account's choice on Access > Look (Settings\ThemeChoice), which is
	 * known only once the request's account is. Either way the answer then
	 * holds for the life of the object (one request).
	 */
	public function __construct(string $basePath, string|\Closure $activeTheme)
		{
		if ($activeTheme instanceof \Closure)
			{
			$this->chooser = $activeTheme;
			}
		else
			{
			$this->activeTheme = self::checked($activeTheme);
			}

		$this->basePath = rtrim(str_replace('\\', '/', $basePath), '/');
		}

	public function activeTheme(): string
		{
		if ($this->activeTheme === null)
			{
			$this->activeTheme = self::checked((string) ($this->chooser)());
			}

		return $this->activeTheme;
		}

	/**
	 * From here on this request's templates are core's own, whatever theme
	 * the account uses (LOOK Part 6e; ThemeAssets::drawIn() does the same for
	 * the stylesheets): a theme cannot then hide or change the Look tab.
	 */
	public function useDefault(): void
		{
		$this->activeTheme = ThemeAssets::DEFAULT_THEME;
		$this->found       = [];
		}

	private static function checked(string $theme): string
		{
		if (!TemplateName::isThemeName($theme))
			{
			throw new TemplateError('Invalid theme name in configuration: themes are named with lowercase letters, digits, _ and -.');
			}

		return $theme;
		}

	/**
	 * True when some level of the chain has this template (B2: a mail's
	 * optional text copy, mail/text/<name>). Checked the same way resolve()
	 * finds it, including the containment check, which still throws.
	 */
	public function has(string $name): bool
		{
		if (isset($this->found[$name]))
			{
			return true;
			}

		foreach ($this->candidates(TemplateName::parse($name)) as [$root, $relative])
			{
			if (is_file($root . '/' . $relative . '.tpl'))
				{
				$this->resolve($name);
				return true;
				}
			}

		return false;
		}

	/**
	 * @return string the real path of the .tpl file
	 */
	public function resolve(string $name): string
		{
		if (isset($this->found[$name]))
			{
			return $this->found[$name];
			}

		$parsed = TemplateName::parse($name);
		$tried  = [];

		foreach ($this->candidates($parsed) as [$root, $relative])
			{
			$file    = $root . '/' . $relative . '.tpl';
			$tried[] = $file;

			if (!is_file($file))
				{
				continue;
				}

			$real = $this->contained($root, $file);
			if ($real === null)
				{
				throw new TemplateError('Template "' . $parsed->full() . '" resolves outside its folder: ' . $file);
				}

			return $this->found[$name] = $real;
			}

		throw new TemplateError(
			'Template "' . $parsed->full() . '" not found. Searched, in order:' . "\n  " . implode("\n  ", $tried)
		);
		}

	/**
	 * The folders to try, in order, as [root, relative path without .tpl].
	 *
	 * @return list<array{0:string, 1:string}>
	 */
	public function candidates(TemplateName $name): array
		{
		$roots = self::roots($this->basePath, $this->activeTheme());

		if ($name->module !== null)
			{
			return [[$roots[0] . '/modules/' . $name->module, $name->path]];
			}

		return array_map(static fn (string $root): array => [$root, $name->path], $roots);
		}

	/**
	 * The templates folders a theme uses, first wins (M3 Part 2): the theme's
	 * own, then core/templates; for the default theme core/templates alone.
	 * TemplatePoints walks the same list.
	 *
	 * @return non-empty-list<string>
	 */
	public static function roots(string $basePath, string $theme): array
		{
		$b = rtrim(str_replace('\\', '/', $basePath), '/');

		if ($theme === 'default')
			{
			return [$b . '/core/templates'];
			}

		return [$b . '/themes/' . $theme . '/templates', $b . '/core/templates'];
		}

	/**
	 * The real path of $file if it lies inside $root, else null.
	 */
	private function contained(string $root, string $file): ?string
		{
		$realRoot = realpath($root);
		$realFile = realpath($file);

		if ($realRoot === false || $realFile === false)
			{
			return null;
			}

		$prefix = rtrim($realRoot, '\\/') . DIRECTORY_SEPARATOR;

		return str_starts_with($realFile, $prefix) ? $realFile : null;
		}
	}
