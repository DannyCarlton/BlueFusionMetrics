<?php
declare(strict_types=1);

/**
 * Builds the one-file setup (1.3.0, SETUP-BUILDPLAN.md): setup/first.php, then, after __halt_compiler(), the release's
 * own code for the signed notice, the zip and the files, with SetupRun and SetupPages. One source: nothing here is a
 * second copy of what core/ holds.
 *
 *   php setup/build.php --out=<file> [--core=<package folder>] [--keys=<a release-keys.php, tests only>]
 */

$opt = getopt('', ['out:', 'core:', 'keys:']);
$src = is_dir(__DIR__ . '/src') ? __DIR__ . '/src' : __DIR__;
$pkg = rtrim($opt['core'] ?? dirname(__DIR__), '/\\');
$out = $opt['out'] ?? null;

if ($out === null)
	{
	echo "usage: php setup/build.php --out=<file>\n";
	exit(2);
	}

$parts = [
	'core/Files/Read/ReadError.php', 'core/Files/Read/ByteSource.php', 'core/Files/Read/ZipEntry.php', 'core/Files/Read/ZipReader.php',
	'core/Update/UpdateRefused.php', 'core/Update/WebReader.php', 'core/Update/HttpsReader.php', 'core/Update/ReleaseKeys.php',
	'core/Update/UpdateFile.php', 'core/Update/ShippedFiles.php', 'core/Update/UpdateFiles.php',
	];

/** A class file without its opening lines. */
$body = static function (string $path): string
	{
	$text = str_replace("\r\n", "\n", (string) file_get_contents($path));
	$cut  = preg_replace('~\A<\?php\ndeclare\(strict_types=1\);\n~', '', $text, 1, $n);

	if ($n !== 1 || str_contains((string) $cut, '?>') || preg_match('~^namespace [A-Za-z\\\\]+;$~m', (string) $cut) !== 1)
		{
		throw new RuntimeException("{$path} is not a class file as expected");
		}

	return trim((string) $cut) . "\n";
	};

$second = "<?php\ndeclare(strict_types=1);\n";

foreach ($parts as $p)
	{
	$second .= "\n// ---------------------------------------------------------------- {$p}\n\n" . $body($pkg . '/' . $p);
	}

$keys = require $opt['keys'] ?? $pkg . '/core/Update/release-keys.php';
$second .= "\n// ---------------------------------------------------------------- the keys releases are signed with\n\nnamespace Bfm\\Setup;\n\n/** @return array<string,string> */\nfunction release_keys(): array\n\t{\n\treturn " . var_export($keys, true) . ";\n\t}\n"
	. "\n/** The version this setup was made from. */\nfunction made_from(): string\n\t{\n\treturn " . var_export((string) require $pkg . '/core/version.php', true) . ";\n\t}\n";

foreach (['SetupRun.php', 'SetupPages.php'] as $f)
	{
	$second .= "\n// ---------------------------------------------------------------- setup/{$f}\n\n" . $body($src . '/' . $f);
	}

// what the installer's own first page insists on
$req = (string) file_get_contents($pkg . '/core/Install/Requirements.php');

if (preg_match("~foreach \\(\\[([^\\]]+)\\] as \\\$ext => \\\$fatal\\)~", $req, $m) !== 1 || preg_match("~PHP_HARD_MINIMUM = '(\\d+\\.\\d+)\\.\\d+'~", $req, $v) !== 1)
	{
	throw new RuntimeException('core/Install/Requirements.php does not read as expected');
	}

preg_match_all("~'(\\w+)' => true~", $m[1], $x);
$ext   = array_merge($x[1], ['gd']);
$first = str_replace("\r\n", "\n", (string) file_get_contents($src . '/first.php'));
$first = strtr($first, ['@@MADE@@' => 'setup/build.php', '@@PHPMIN@@' => $v[1], '@@EXTENSIONS@@' => implode(', ', array_map(static fn (string $e): string => "'{$e}'", $ext))]);

if (str_contains($first, '@@') || !str_ends_with(rtrim($first), '__halt_compiler();'))
	{
	throw new RuntimeException('setup/first.php does not read as expected');
	}

token_get_all($second, TOKEN_PARSE);
file_put_contents($out, rtrim($first) . "\n\n" . $second);
echo $out . ': ' . number_format(filesize($out)) . ' bytes, extensions ' . implode(', ', $ext) . "\n";
