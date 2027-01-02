<?php
declare(strict_types=1);

/**
 * Writes what theme makers get that is made from the site itself (LOOK Part
 * 7, 2027-01-02):
 *
 *   extras/theme-maker/preview.html   the preview page, one file
 *   THEMES.md                         its tables, between the lines
 *                                     "<!-- table: ... -->" and "<!-- end -->"
 *
 *   php tests/theme-maker/build.php --write
 *   php tests/theme-maker/build.php --check    exit 1 when either is not as it would be written now
 *
 * Run --write after any change to the default theme's stylesheets, theme.json,
 * icons or Poppins, to ThemeTokens, ThemeManifest, FourColors::NAMES or
 * ModuleClasses, to core/version.php, to the starter theme or to a file in
 * this folder. tests/theme-maker.php (run by bin/template-selftest.php) fails
 * when it was forgotten.
 *
 * pages/ holds the site's pages as they are drawn, in both arrangements, made
 * from a running site by devstatus/scripts/look-p7-makers/capture.py: made
 * again when a page a theme draws has changed much.
 *
 * In the repository only; the release zip carries what it writes.
 */

use Bfm\Core\Template\FourColors;
use Bfm\Core\Template\ModuleClasses;
use Bfm\Core\Template\ThemeAssets;
use Bfm\Core\Template\ThemeManifest;
use Bfm\Core\Template\ThemeTokens;

/** Each page's name on the preview page, in order; "parts" is pages/parts.html in the frame of another. */
const TM_TITLES = [
	'projects' => 'Projects', 'project' => 'One project', 'item' => 'An item', 'files' => 'Files',
	'people'   => 'People', 'form' => 'A form', 'parts' => 'Notices and tables', 'login' => 'Log in',
	];

const TM_STARTER = 'my-theme';

/** The preview page's text. */
function tm_preview(string $base): string
	{
	$here    = $base . '/tests/theme-maker';
	$version = (string) require $base . '/core/version.php';
	$default = ThemeManifest::load($base, ThemeAssets::DEFAULT_THEME, $version)['manifest'] ?? throw new RuntimeException('the default theme is faulty');
	$public  = $base . '/public/themes/default/';
	$css     = [];
	$sheets  = [];

	foreach (ThemeManifest::ARRANGEMENTS as $a)
		{
		$sheets[$a] = ThemeAssets::shared($default, $a);

		foreach ($sheets[$a] as $path)
			{
			$css[$path] ??= tm_sheet($public, $path);
			}
		}

	$pages = [];
	$used  = [];

	foreach (ThemeManifest::ARRANGEMENTS as $a)
		{
		foreach (array_keys(TM_TITLES) as $key)
			{
			if ($key !== 'parts')
				{
				[$class, $body]         = explode("\n", tm_read($here . '/pages/' . $a . '-' . $key . '.html'), 2);
				$pages[$a . '-' . $key] = [$class, rtrim($body)];
				}
			}
		}

	$parts = [];
	$main  = tm_read($here . '/pages/parts.html');
	$title = 'Notices and tables';

	$parts['top']  = str_replace('[[title]]', '<h1>' . $title . '</h1>', $main);
	$parts['side'] = str_replace('[[title]]', '<header class="page-title"><div class="title-line"><h1><span class="title-tile"><svg class="bi" width="1em" height="1em" aria-hidden="true"><use href="#journal-text"></use></svg></span>'
		. '<span class="title-words">' . $title . '</span></h1></div></header>', $main);

	foreach (array_merge(array_column($pages, 1), $parts) as $text)
		{
		preg_match_all('/<use href="#([a-z0-9-]+)"/', $text, $m);
		$used += array_flip($m[1]);
		}

	$sprite = tm_sprite(tm_read($public . 'vendor/bootstrap-icons/bootstrap-icons.svg'), array_keys($used));
	$start  = $base . '/extras/theme-maker/' . TM_STARTER;
	$names  = [];

	foreach ((require $here . '/promise.php')['parts'] as $group)
		{
		$names += $group;
		}

	$data = [
		'version'      => $version,
		'fields'       => ThemeManifest::FIELDS,
		'arrangements' => ThemeManifest::ARRANGEMENTS,
		'starts'       => ThemeManifest::STARTS,
		'four'         => FourColors::NAMES,
		'colors'       => ThemeTokens::COLORS,
		'shadows'      => ThemeTokens::SHADOWS,
		'sizes'        => ThemeTokens::SIZES,
		'pairs'        => ThemeTokens::pairs(),
		'onMenu'       => ThemeTokens::ON_MENU,
		'mark'         => ThemeTokens::MARK,
		'text'         => ThemeTokens::TEXT,
		'titles'       => TM_TITLES,
		'parts_names'  => $names + ModuleClasses::NAMES,
		'sheets'       => $sheets,
		'css'          => $css,
		'pages'        => $pages,
		'parts'        => $parts,
		'sprite'       => $sprite,
		'starter'      => TM_STARTER,
		'start'        => [
			'json'  => tm_read($start . '/themes/' . TM_STARTER . '/theme.json'),
			'files' => ['css/colors.css' => tm_read($start . '/public/themes/' . TM_STARTER . '/css/colors.css'), 'css/look.css' => tm_read($start . '/public/themes/' . TM_STARTER . '/css/look.css')],
			],
		];

	return strtr(tm_read($here . '/shell.html'), [
		'[[version]]' => $version,
		'[[data]]'    => json_encode($data, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
		'[[check]]'   => rtrim(tm_read($here . '/check.js')),
		'[[preview]]' => rtrim(tm_read($here . '/preview.js')),
		]);
	}

/** One of the default theme's stylesheets as the preview page holds it: our own without their comments, each font inside it. */
function tm_sheet(string $public, string $path): string
	{
	$css = tm_read($public . $path);

	if (!str_starts_with($path, 'vendor/'))
		{
		$css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
		$css = (string) preg_replace('~[ \t]*\n\s*~', "\n", $css);
		}

	return (string) preg_replace_callback(
		'~url\("(\.\./[a-z0-9/._-]+\.woff2)"\)~',
		static fn (array $m): string => 'url("data:font/woff2;base64,' . base64_encode(tm_read($public . dirname($path) . '/' . $m[1])) . '")',
		$css,
		);
	}

/** The symbols of the icon sprite the pages use, as one hidden drawing. @param list<string> $names */
function tm_sprite(string $svg, array $names): string
	{
	sort($names);
	$out = '';

	foreach ($names as $name)
		{
		if (preg_match('~<symbol id="' . preg_quote($name, '~') . '".*?</symbol>~s', $svg, $m) !== 1)
			{
			throw new RuntimeException("no icon {$name} in the sprite");
			}

		$out .= $m[0];
		}

	return '<svg xmlns="http://www.w3.org/2000/svg" style="display:none">' . $out . '</svg>';
	}

function tm_read(string $path): string
	{
	$text = @file_get_contents($path);

	return is_string($text) ? $text : throw new RuntimeException("{$path} does not read");
	}

/** THEMES.md with its tables written again. */
function tm_guide(string $base): string
	{
	$promise = require $base . '/tests/theme-maker/promise.php';

	// What a theme gets that says nothing: tokens.css, then (sizes) the arrangement's own.
	$tokens = ThemeTokens::blocks(tm_read($base . '/public/themes/default/css/tokens.css'));
	$sheet  = tm_read($base . '/public/themes/default/css/arrange-side.css');
	$side   = ThemeTokens::blocks($sheet)['light'];

	$table = static function (string $which) use ($promise, $tokens, $side, $sheet): string
		{
		if ($which === 'fields')
			{
			$out = "| Line | What it says |\n|---|---|\n";

			foreach ($promise['fields'] as $name => $what)
				{
				$out .= "| `{$name}` | {$what} |\n";
				}

			return $out;
			}

		if ($which === 'parts')
			{
			$out = '';

			foreach ($promise['parts'] as $group => $names)
				{
				$out .= "**{$group}**\n\n| Class | What it is |\n|---|---|\n";

				foreach ($names as $name => $what)
					{
					$out .= "| `.{$name}` | {$what} |\n";
					}

				$out .= "\n";
				}

			return rtrim($out) . "\n";
			}

		if ($which === 'modules')
			{
			$out = "| Class | What it is |\n|---|---|\n";

			foreach (ModuleClasses::NAMES as $name => $what)
				{
				$out .= "| `.{$name}` | " . preg_replace('/ \((?:vocabulary|a sheet)[^)]*\)|; vocabulary\.md section \d+/', '', str_replace(['<div>', '<table>'], ['div', 'table'], $what)) . " |\n";
				}

			return $out;
			}

		$out = '';

		foreach ($promise['settings'] as $group => $names)
			{
			$color = ThemeTokens::rgba($tokens['light'][(string) array_key_first($names)] ?? '') !== null;
			$out  .= "**{$group}**\n\n" . ($color ? "| Setting | What it is for | Light | Dark |\n|---|---|---|---|\n" : "| Setting | What it is for | Standard |\n|---|---|---|\n");

			foreach ($names as $name => $what)
				{
				if ($color)
					{
					$out .= "| `{$name}` | {$what} | `{$tokens['light'][$name]}` | `{$tokens['dark'][$name]}` |\n";

					continue;
					}

				$v = $tokens['light'][$name] ?? '';

				if (str_starts_with($name, '--side-'))
					{
					preg_match('~\n\t' . $name . ': ([^;]+);~', $sheet, $m);
					$v = '`' . ($m[1] ?? throw new RuntimeException("arrange-side.css does not set {$name}")) . '`';
					}
				elseif (str_ends_with($what, 'in "side"'))
					{
					$v = '`' . ($side[$name] ?? $v) . '`';   // the other arrangement does not read it
					}
				else
					{
					$v = '`' . $v . '`' . (isset($side[$name]) && $side[$name] !== $v ? '; in "side" `' . $side[$name] . '`' : '');
					}

				$out .= "| `{$name}` | {$what} | {$v} |\n";
				}

			$out .= "\n";
			}

		return rtrim($out) . "\n";
		};

	$text = tm_read($base . '/THEMES.md');

	return (string) preg_replace_callback(
		'~(<!-- table: (fields|settings|parts|modules) -->\n).*?(<!-- end -->)~s',
		static fn (array $m): string => $m[1] . "\n" . $table($m[2]) . "\n" . $m[3],
		$text,
		);
	}

/** @return array<string, string> path from the package => the text it should have */
function tm_all(string $base): array
	{
	return ['extras/theme-maker/preview.html' => tm_preview($base), 'THEMES.md' => tm_guide($base)];
	}

// Asked for from the command line (and not read by a test).
if (PHP_SAPI === 'cli' && realpath((string) ($argv[0] ?? '')) === __FILE__)
	{
	$base = dirname(__DIR__, 2);

	spl_autoload_register(static function (string $class) use ($base): void
		{
		if (str_starts_with($class, 'Bfm\\Core\\') && is_file($path = $base . '/core/' . str_replace('\\', '/', substr($class, 9)) . '.php'))
			{
			require $path;
			}
		});

	$how = $argv[1] ?? '';

	if (!in_array($how, ['--write', '--check'], true))
		{
		echo "usage: php tests/theme-maker/build.php --write | --check\n";
		exit(2);
		}

	$bad = 0;

	foreach (tm_all($base) as $rel => $text)
		{
		if (@file_get_contents($base . '/' . $rel) === $text)
			{
			echo "as it should be: {$rel}\n";
			}
		elseif ($how === '--check')
			{
			echo "NOT as it would be written now: {$rel}\n";
			$bad = 1;
			}
		else
			{
			file_put_contents($base . '/' . $rel, $text);
			echo "written: {$rel} (" . strlen($text) . " bytes)\n";
			}
		}

	exit($bad);
	}
