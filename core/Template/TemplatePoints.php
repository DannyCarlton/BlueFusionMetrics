<?php
declare(strict_types=1);

namespace Bfm\Core\Template;

/**
 * Which named points a template fires, read from its text (M1 Part 6 step
 * 14; P6 corrections 3 and 4). One reader for two callers, so they cannot
 * disagree about one file:
 *
 *   bin/template-check.php     an @plugins whose name is not a registered
 *                              point is an error (as it already is when a
 *                              page is drawn, P4-Q3 A), found before any
 *                              page is opened; and every point is fired by
 *                              some template of core/templates (the default
 *                              theme's, M3 Part 2)
 *   the Modules page           "Additions nobody can see": a module's {on
 *                              point} for a point no template of the active
 *                              theme fires (ModuleAdminService::overview)
 *
 * WHAT COUNTS AS FIRING A POINT: `@plugins('name'` or `@plugins("name"` in
 * template text, the name a quoted literal. Comments ({{-- --}}) are
 * blanked first, so documentation may name a point. `@@plugins` is the
 * literal text, and an @ straight after a letter, digit, _ or . is never a
 * directive (the Compiler's own rules). A name that is not a quoted literal
 * is reported with no name: the check cannot read it, and neither can
 * anyone looking for what a template fires.
 *
 * WHICH TEMPLATES THE ACTIVE THEME USES: ThemeResolver::roots(): the
 * theme's own templates, then core/templates (the default theme's, M3 Part
 * 2); a name found at an earlier level hides the same name below it. Module templates (templates/modules/) fire no core point and
 * are left out.
 *
 * No database, no engine: it reads files.
 */
final class TemplatePoints
	{
	/**
	 * Every @plugins in one template's text, in order: the point's name, or
	 * null when it is not a quoted literal, and the line it is on.
	 *
	 * @return list<array{name:?string, line:int}>
	 */
	public static function inSource(string $source): array
		{
		// Comments blanked, line breaks kept, so the lines stay right.
		$text = (string) preg_replace_callback(
			'~\{\{--.*?--\}\}~s',
			static fn (array $m): string => (string) preg_replace('/[^\n]/', ' ', $m[0]),
			$source
		);

		$out = [];

		if (preg_match_all('~(?<![A-Za-z0-9_.@])@plugins[ \t]*\(~', $text, $m, PREG_OFFSET_CAPTURE) < 1)
			{
			return $out;
			}

		foreach ($m[0] as [$found, $offset])
			{
			$after = substr($text, $offset + strlen($found));
			$name  = preg_match('~\A\s*([\'"])([^\'"\\\\]*)\1~', $after, $q) === 1 ? $q[2] : null;
			$out[] = ['name' => $name, 'line' => 1 + substr_count($text, "\n", 0, $offset)];
			}

		return $out;
		}

	/**
	 * The points the active theme's templates fire: point => the template
	 * names that fire it (as ThemeResolver names them, projects/show), each
	 * list sorted. Points nobody fires are absent.
	 *
	 * @return array<string,list<string>>
	 */
	public static function fired(string $basePath, string $theme): array
		{
		$out = [];

		foreach (self::templates($basePath, $theme) as $name => $file)
			{
			$text = @file_get_contents($file);

			if ($text === false)
				{
				continue;
				}

			foreach (self::inSource($text) as $p)
				{
				if ($p['name'] !== null && !in_array($name, $out[$p['name']] ?? [], true))
					{
					$out[$p['name']][] = $name;
					}
				}
			}

		foreach ($out as &$names)
			{
			sort($names, SORT_STRING);
			}

		unset($names);
		ksort($out, SORT_STRING);

		return $out;
		}

	/**
	 * The points fired by the templates in one folder alone (no chain): for
	 * the template check's "every point is placed" rule.
	 *
	 * @return array<string,list<string>>
	 */
	public static function firedIn(string $folder): array
		{
		$out = [];

		foreach (self::walk($folder) as $name => $file)
			{
			foreach (self::inSource((string) @file_get_contents($file)) as $p)
				{
				if ($p['name'] !== null && !in_array($name, $out[$p['name']] ?? [], true))
					{
					$out[$p['name']][] = $name;
					}
				}
			}

		ksort($out, SORT_STRING);

		return $out;
		}

	/**
	 * The template files the active theme uses, by name, first level of the
	 * D8 chain wins.
	 *
	 * @return array<string,string> template name => file
	 */
	private static function templates(string $basePath, string $theme): array
		{
		$roots = ThemeResolver::roots($basePath, $theme);
		$out   = [];

		foreach ($roots as $root)
			{
			foreach (self::walk($root) as $name => $file)
				{
				$out[$name] ??= $file;
				}
			}

		ksort($out, SORT_STRING);

		return $out;
		}

	/**
	 * Every .tpl under a templates folder, by template name, without the
	 * module templates (modules/...).
	 *
	 * @return array<string,string>
	 */
	private static function walk(string $root): array
		{
		$root = rtrim(str_replace('\\', '/', $root), '/');

		if (!is_dir($root))
			{
			return [];
			}

		$out = [];
		$it  = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

		foreach ($it as $file)
			{
			/** @var \SplFileInfo $file */
			if (!$file->isFile() || strtolower($file->getExtension()) !== 'tpl')
				{
				continue;
				}

			$name = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1, -4);

			if (str_starts_with($name, 'modules/'))
				{
				continue;
				}

			$out[$name] = $file->getPathname();
			}

		ksort($out, SORT_STRING);

		return $out;
		}
	}
