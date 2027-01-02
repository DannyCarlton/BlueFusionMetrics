<?php
declare(strict_types=1);

/**
 * For theme makers (LOOK Part 7, 2027-01-02): what THEMES.md promises stays
 * true. Read by bin/template-selftest.php, which gives $base, $check and the
 * class loader; no database.
 *
 *   - no name promised in 1.4.0 (tests/theme-maker/promise.php) was taken
 *     out or renamed, and each is still the site's: a line of theme.json, a
 *     setting the standard look sets, a class a page writes and a stylesheet
 *     knows;
 *   - the guide and the preview page name everything there is, and are as
 *     tests/theme-maker/build.php would write them now;
 *   - the starter theme is one a site would accept.
 */

use Bfm\Core\Template\Compiler;
use Bfm\Core\Template\ModuleClasses;
use Bfm\Core\Template\ThemeCheck;
use Bfm\Core\Template\ThemeManifest;
use Bfm\Core\Template\ThemeTokens;

(static function () use ($base, $check, $rmTree): void
	{
	echo "For theme makers (LOOK Part 7)\n";

	require_once $base . '/tests/theme-maker/build.php';

	$promise  = require $base . '/tests/theme-maker/promise.php';
	$settings = array_merge(...array_map('array_keys', array_values($promise['settings'])));
	$parts    = array_merge(...array_map('array_keys', array_values($promise['parts'])));
	$fields   = array_keys($promise['fields']);
	$css      = '';
	$markup   = '';

	foreach (['tokens.css', 'app.css', 'arrange-side.css', 'arrange-top.css', 'tooltip.css', 'tour.css', 'password-field.css'] as $sheet)
		{
		$css .= preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents($base . '/public/themes/default/css/' . $sheet)) . "\n";
		}

	// Every class the site writes: its templates (their comments aside), and the PHP that writes markup.
	foreach (['core/templates', 'core/Template', 'core/Modules', 'core/pages'] as $dir)
		{
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base . '/' . $dir, FilesystemIterator::SKIP_DOTS)) as $f)
			{
			$text    = (string) file_get_contents($f->getPathname());
			$markup .= (str_ends_with($f->getFilename(), '.tpl') ? preg_replace('~\{\{--.*?--\}\}~s', '', $text) : (str_contains($text, 'class="') ? preg_replace('~/\*.*?\*/~s', '', $text) : '')) . "\n";
			}
		}

	// The names promised in 1.4.0, as they were: a name taken out or renamed changes this list. Never change it; a later
	// name is not in it (array_intersect with what is there now would hide one that went).
	$since140 = (string) file_get_contents($base . '/tests/theme-maker/promised-1.4.0.txt');
	$first    = array_values(array_filter(explode("\n", $since140), static fn (string $l): bool => $l !== '' && $l[0] !== '#'));
	$now      = array_merge(array_map(static fn (string $n): string => 'line ' . $n, $fields), array_map(static fn (string $n): string => 'setting ' . $n, $settings),
		array_map(static fn (string $n): string => 'part ' . $n, array_merge($parts, array_keys(ModuleClasses::NAMES))));
	$gone     = array_diff($first, $now);
	$check('every name promised in 1.4.0 is promised still', $gone === [] && count($first) > 190, 'gone: ' . implode(', ', $gone) . '; in the list: ' . count($first));
	$check('no name is promised twice', count($now) === count(array_unique($now)), implode(', ', array_keys(array_filter(array_count_values($now), static fn (int $n): bool => $n > 1))));

	$have = array_merge(ThemeTokens::COLORS, ThemeTokens::SHADOWS, ThemeTokens::SIZES);
	$bfm  = array_values(array_filter($settings, static fn (string $n): bool => str_starts_with($n, '--bfm-')));
	$check('every setting there is, is promised, and the other way round', array_diff($have, $bfm) === [] && array_diff($bfm, $have) === [],
		'not promised: ' . implode(', ', array_diff($have, $bfm)) . '; no setting: ' . implode(', ', array_diff($bfm, $have)));

	$unused = array_filter($settings, static fn (string $n): bool => !str_contains($css, 'var(' . $n . ')') && !str_contains($css, 'var(' . $n . ','));
	// --bfm-text-xs is kept for a theme's own rules and a later part: nothing of the site's reads it yet.
	$check('every promised setting but one is read by a stylesheet', array_values($unused) === ['--bfm-text-xs'], implode(', ', $unused));

	$check('every line of theme.json is promised, and the other way round', array_diff(ThemeManifest::FIELDS, $fields) === [] && array_diff($fields, ThemeManifest::FIELDS) === []);

	$noStyle = array_filter($parts, static fn (string $n): bool => preg_match('~\.' . preg_quote($n, '~') . '(?![\w-])~', $css) !== 1);
	// Bootstrap's own, and the mark on <body> that a theme's rule starts from to outweigh the arrangement's.
	$check('every promised part is known to a stylesheet of the site\'s', array_diff($noStyle, ['arranged-side', 'form-label', 'form-control', 'form-select', 'form-check-input', 'form-text']) === [], implode(', ', $noStyle));

	$noPage = array_filter($parts, static fn (string $n): bool => preg_match('~(?<![\w-])' . preg_quote($n, '~') . '(?![\w-])~', $markup) !== 1);
	$check('every promised part is written by a page', $noPage === [], implode(', ', $noPage));

	// The pages the preview shows: a maker should be able to see what the guide lists.
	$shown = '';

	foreach (glob($base . '/tests/theme-maker/pages/*.html') ?: [] as $file)
		{
		$shown .= file_get_contents($file);
		}

	preg_match_all('/class="([^"]*)"|\A([^\n<]+)\n|\n(arranged-side[^\n<]*)\n/', $shown, $m);
	$classes = array_flip(preg_split('/\s+/', implode(' ', array_merge($m[1], $m[2], $m[3]))) ?: []);
	$unseen  = array_filter(array_merge($parts, array_keys(ModuleClasses::NAMES)), static fn (string $n): bool => !isset($classes[$n]));
	$check('the preview page shows every promised part but the logo', array_values($unseen) === ['site-logo'], implode(', ', $unseen));

	foreach (tm_all($base) as $rel => $text)
		{
		$check($rel . ' is as build.php writes it now', @file_get_contents($base . '/' . $rel) === $text, 'run: php tests/theme-maker/build.php --write');
		}

	$guide   = (string) file_get_contents($base . '/THEMES.md');
	$missing = array_filter(array_merge($fields, $settings, array_map(static fn (string $n): string => '.' . $n, array_merge($parts, array_keys(ModuleClasses::NAMES)))),
		static fn (string $n): bool => !str_contains($guide, '`' . $n . '`'));
	$check('THEMES.md names every one of them', $missing === [], implode(', ', $missing));
	preg_match_all('/`(--(?:bfm|side)-[a-z0-9-]*[a-z0-9])`/', $guide, $m);
	$unknown = array_filter(array_unique($m[1]), static fn (string $n): bool => !in_array($n, $settings, true) && !str_starts_with($n, '--bfm-own-') && !in_array((string) preg_replace('/-[2-9]\z/', '', $n), $settings, true));
	$check('THEMES.md names no setting there is not', $unknown === [], implode(', ', $unknown));

	// The starter theme, put into a site of its own.
	$name = TM_STARTER;
	$site = sys_get_temp_dir() . '/bfm-starter-' . bin2hex(random_bytes(4));
	$copy = static function (string $from, string $to) use (&$copy): void
		{
		mkdir($to, 0777, true);

		foreach (array_diff(scandir($from) ?: [], ['.', '..']) as $f)
			{
			is_dir($from . '/' . $f) ? $copy($from . '/' . $f, $to . '/' . $f) : copy($from . '/' . $f, $to . '/' . $f);
			}
		};

	try
		{
		$from = $base . '/extras/theme-maker/' . $name;
		$copy($base . '/themes/default', $site . '/themes/default');
		$copy($base . '/public/themes/default', $site . '/public/themes/default');
		$copy($from . '/themes/' . $name, $site . '/themes/' . $name);
		$copy($from . '/public/themes/' . $name, $site . '/public/themes/' . $name);

		$version = (string) require $base . '/core/version.php';
		$faults  = ThemeCheck::forChoosing($site, $name, $version, new Compiler());
		$check('a site would accept the starter theme', $faults === [], implode("\n        ", array_slice($faults, 0, 5)));

		$mine = ThemeManifest::load($site, $name, $version)['manifest'];
		$navy = ThemeManifest::load($base, 'navy', $version)['manifest'];
		$check('the starter theme needs the version the site\'s own themes need', $mine !== null && $navy !== null && $mine->needs === $navy->needs, ($mine?->needs ?? '?') . ' and ' . ($navy?->needs ?? '?'));

		$set = ThemeTokens::blocks((string) file_get_contents($site . '/public/themes/' . $name . '/css/colors.css'));
		$all = array_merge(ThemeTokens::COLORS, ThemeTokens::SHADOWS);
		$check('the starter theme sets every color, in all three blocks', array_diff($all, array_keys($set['light'])) === [] && array_diff($all, array_keys($set['dark'])) === [] && $set['dark'] === $set['device'],
			implode(', ', array_diff($all, array_keys($set['light']))));
		}
	finally
		{
		if (is_dir($site))
			{
			$rmTree($site);
			}
		}
	})();
