<?php
declare(strict_types=1);

namespace Bfm\Core\Template;

/**
 * The checks a theme must pass, in one place (M3 Part 6a, Q7 A): what
 * bin/template-check.php runs on every installed theme, and what the Look
 * tab (Access > Look) runs on the one theme an Owner chooses, so the two
 * never drift apart.
 *
 *   layoutFaults()     a page layout's own rules (template-check rules 5, 7,
 *                      11, 14 and 16): cron.js, the bfm-base address, the
 *                      themes' lists and no theme folder by address, the
 *                      person's Light or Dark, the "Acting for" banner
 *   settingsFaults()   rule 13: the settings, light and dark, read on top of
 *                      the default theme's (ThemeTokens, 3c's check; a color
 *                      the theme changes in light changed in dark too, Part
 *                      8a); every class a module's page may use styled
 *                      (ModuleClasses);
 *                      no color outside the settings in the theme's own .css
 *   forChoosing()      all a theme needs to be chosen: a sound theme.json
 *                      (rule 12), every template of its own compiling (rule
 *                      1), the layout rules on its own layout.tpl, and
 *                      settingsFaults()
 *
 * Each fault is a sentence naming the file or setting, as the rest of the
 * template check's output does. Reads text only: no stylesheet or template
 * is run. A theme is still installed only by whoever runs the server (a
 * theme's templates compile to PHP; Q7 C refused uploads): these checks keep
 * a broken or unreadable theme from being chosen, not a hostile one.
 */
final class ThemeCheck
	{
	/** The page layout's file inside a templates folder (rules 5, 7, 11, 14, 16). */
	public const LAYOUT = 'layout.tpl';

	/**
	 * A page layout's faults. $source is the layout.tpl's text.
	 *
	 * @return list<string>
	 */
	public static function layoutFaults(string $source): array
		{
		$problems = [];

		if (!str_contains($source, 'cron.js'))
			{
			$problems[] = 'page layout does not load cron.js (BFM Cron\'s trigger, B2 P-2*): queued mail would never be sent';
			}

		if (!str_contains($source, 'name="bfm-base"'))
			{
			$problems[] = 'page layout lacks <meta name="bfm-base" content="{{ $base }}"> (Q-S2 A): passkey.js would send a folder install to the wrong address';
			}

		$problems = array_merge($problems, self::themeFiles($source));

		if (!str_contains($source, 'data-bs-theme="{{ $currentUser->look }}"'))
			{
			$problems[] = 'page layout does not print data-bs-theme="{{ $currentUser->look }}" on <html> (M3 Part 3, rule 14): a person\'s Light or Dark would do nothing';
			}

		$clean = self::withoutComments($source);

		if (!str_contains($clean, '$actingFor') || !str_contains($clean, '/account/acting-for/stop'))
			{
			$problems[] = 'page layout does not show the "Acting for" banner with its Stop button ($actingFor, a form posting to'
				. ' {{ $base }}/account/acting-for/stop; B3 P-3 A, rule 16): someone could act for another person without seeing it';
			}

		return $problems;
		}

	/**
	 * Rule 11: a page layout prints the theme lists and names no theme
	 * folder. Comments are blanked first (line numbers kept), as in rule 6.
	 *
	 * @return list<string>
	 */
	public static function themeFiles(string $source): array
		{
		$clean    = self::withoutComments($source);
		$problems = [];

		foreach (explode("\n", $clean) as $i => $line)
			{
			if (preg_match('~\b(href|src)\s*=\s*["\']?[^"\'>]*/themes/~i', $line, $m) === 1)
				{
				$problems[] = 'line ' . ($i + 1) . ': ' . $m[1] . '= names a theme\'s folder; print $themeStyles and $themeScripts, and load core\'s own'
					. ' scripts with bfm_asset() (M3 Part 1; U1 Part 0a)';
				}
			}

		foreach (['$themeStyles' => 'stylesheets', '$themeScripts' => 'scripts'] as $var => $what)
			{
			if (!str_contains($clean, $var))
				{
				$problems[] = 'page layout does not print ' . $var . ': the themes\' ' . $what . ' would never load (M3 Part 1)';
				}
			}

		return $problems;
		}

	/**
	 * Rule 13 for one sound theme: its settings read on top of the default
	 * theme's ($default null when $m is the default, or the default is
	 * faulty), every listed module class styled, and no color outside the
	 * settings in any .css under its public folder (vendor/ aside).
	 *
	 * @return list<string>
	 */
	public static function settingsFaults(string $basePath, ThemeManifest $m, ?ThemeManifest $default): array
		{
		$basePath = rtrim(str_replace('\\', '/', $basePath), '/');
		$sheetsOf = static function (ThemeManifest $t) use ($basePath, $m): array
			{
			// The default's as a page loads them: with the arrangement $m asks for (LOOK Part 2).
			return array_map(
				static fn (string $p): string => (string) @file_get_contents($basePath . '/public/themes/' . $t->name . '/' . $p),
				$t->name === ThemeAssets::DEFAULT_THEME ? ThemeAssets::shared($t, $m->arrangement) : $t->styles,
				);
			};

		$under  = $default === null || $m->name === $default->name ? [] : $sheetsOf($default);
		$sheets = array_merge($under, $sheetsOf($m));
		// The default's sheets counted, so the theme's own are read for the light-only rule (Part 8a).
		$faults = ThemeTokens::check($sheets, $m->dark, count($under));

		// What theme.json says goes with one of the four colors is a color the theme sets (LOOK Part 6c).
		$set = [];

		foreach ($sheets as $css)
			{
			$set += ThemeTokens::blocks($css)['light'];
			}

		foreach ($m->follows as $which => $names)
			{
			foreach ($names as $n)
				{
				if (ThemeTokens::rgba($set['--bfm-' . $n] ?? '') === null)
					{
					$faults[] = ThemeManifest::FILE . '\'s "follows" says ' . $n . ' goes with "' . $which . '", and no stylesheet of the theme sets --bfm-' . $n . ' to a color';
					}
				}
			}

		foreach (ModuleClasses::unstyled($sheets) as $class)
			{
			$faults[] = 'the class ' . $class . ', which a module\'s page may use (core/Template/ModuleClasses; vocabulary.md section 20),'
				. ' is styled by none of the theme\'s stylesheets';
			}

		$cssFiles = [];
		$pub      = $basePath . '/public/themes/' . $m->name;

		if (is_dir($pub))
			{
			foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($pub, \FilesystemIterator::SKIP_DOTS)) as $f)
				{
				if ($f->isFile() && strtolower($f->getExtension()) === 'css' && !str_contains(str_replace('\\', '/', $f->getPathname()), '/vendor/'))
					{
					$cssFiles[] = str_replace('\\', '/', $f->getPathname());
					}
				}

			sort($cssFiles);
			}

		foreach ($cssFiles as $file)
			{
			foreach (ThemeTokens::strayColors((string) file_get_contents($file)) as $p)
				{
				$faults[] = substr($file, strlen($basePath) + 1) . ' ' . $p . ' is a color outside the settings: use a setting (THEMES.md lists them)';
				}
			}

		return $faults;
		}

	/**
	 * Every fault that keeps $name from being chosen, or [] when it may be.
	 * The default theme is read too: a fault in it is a fault in every theme
	 * (its stylesheets load first under all of them).
	 *
	 * @return list<string>
	 */
	public static function forChoosing(string $basePath, string $name, string $coreVersion, Compiler $compiler): array
		{
		$basePath = rtrim(str_replace('\\', '/', $basePath), '/');
		$loaded   = ThemeManifest::load($basePath, $name, $coreVersion);

		if ($loaded['manifest'] === null)
			{
			if (!TemplateName::isThemeName($name))
				{
				return $loaded['faults'];
				}

			return array_map(static fn (string $f): string => 'themes/' . $name . '/' . ThemeManifest::FILE . ': ' . $f, $loaded['faults']);
			}

		$m      = $loaded['manifest'];
		$faults = [];

		$default = $name === ThemeAssets::DEFAULT_THEME ? $loaded : ThemeManifest::load($basePath, ThemeAssets::DEFAULT_THEME, $coreVersion);

		if ($default['manifest'] === null)
			{
			foreach ($default['faults'] as $f)
				{
				$faults[] = 'themes/default/' . ThemeManifest::FILE . ': ' . $f;
				}
			}

		// The theme's own templates (none for a colors-only theme; the
		// default theme's are core/templates, which template-check covers).
		$own = $basePath . '/themes/' . $name . '/templates';

		if ($name !== ThemeAssets::DEFAULT_THEME && is_dir($own))
			{
			foreach (self::templates($own) as $file)
				{
				$rel    = substr($file, strlen($own) + 1);
				$shown  = 'themes/' . $name . '/templates/' . $rel;
				$source = (string) file_get_contents($file);

				try
					{
					$compiler->compile($source, $shown);
					}
				catch (TemplateError $e)
					{
					$faults[] = $shown . ': ' . $e->getMessage();
					}

				if ($rel === self::LAYOUT)
					{
					foreach (self::layoutFaults($source) as $p)
						{
						$faults[] = $shown . ': ' . $p;
						}
					}
				}
			}

		foreach (self::settingsFaults($basePath, $m, $default['manifest']) as $f)
			{
			$faults[] = 'themes/' . $name . ' settings: ' . $f;
			}

		return $faults;
		}

	/**
	 * Every .tpl under $dir, sorted, as real paths with / separators.
	 *
	 * @return list<string>
	 */
	private static function templates(string $dir): array
		{
		$out = [];

		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f)
			{
			if ($f->isFile() && strtolower($f->getExtension()) === 'tpl')
				{
				$out[] = str_replace('\\', '/', $f->getPathname());
				}
			}

		sort($out);

		return $out;
		}

	/** {{-- comments --}} blanked, line breaks kept (line numbers stay right). */
	private static function withoutComments(string $source): string
		{
		return (string) preg_replace_callback(
			'~\{\{--.*?--\}\}~s',
			static fn (array $m): string => (string) preg_replace('/[^\n]/', ' ', $m[0]),
			$source
			);
		}
	}
