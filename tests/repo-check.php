<?php
declare(strict_types=1);

/**
 * The repository's gate (E2 Part 7a): refuses any development or private file
 * among the files git holds or would commit. In the repository only; it never
 * ships. The release zip has its own gate (devstatus/scripts/e2-package.php);
 * this one judges the repository, which also holds tests/ and modules-src/.
 *
 *   git ls-files | php tests/repo-check.php
 *   git ls-files --cached --others --exclude-standard | php tests/repo-check.php
 *       (before a commit: what git would add, .gitignore applied)
 *   php tests/repo-check.php --list=<file of paths, one a line>
 *
 * It refuses
 *   - anything under a devstatus/ folder;
 *   - a dev or private file by its name (REFUSED_NAMES, any name holding
 *     "status.php"), and a copy or backup by its ending (REFUSED_ENDINGS);
 *   - anything in storage/ but the folders' .htaccess files;
 *   - anything in modules/ or public/modules/ (installed modules are a site's
 *     data; their sources are modules-src/);
 *   - a zip, a .sha256, a database dump (.sql), a log or a .key;
 *   - the text of a private key in any file, and core/files.json (written into
 *     each release zip, never kept here) (UPD Part 1);
 *   - a file over MAX_BYTES (a dump or a download left behind);
 * and requires the files a repository must hold (REQUIRED).
 *
 * Exit 0 when clean, 1 when not, 2 on a usage fault.
 */

const REFUSED_NAMES = [
	'status.php', 'claude-status.php', 'ui-preview.html', 'php_info.php', '_phpver.php',
	'config.php', 'installed.lock', '.rnd', 'phpinfo_export.xml', '.ds_store', 'thumbs.db',
	'desktop.ini', 'install-token.txt',
	];

const REFUSED_ENDINGS = ['.bak', '.orig', '.old', '.tmp', '.swp', '~', '.pre-lcars', '.zip', '.sha256', '.sql', '.log', '.key'];

const REQUIRED = [
	'.gitignore', '.gitattributes', 'LICENSE', 'README.md', 'INSTALL.md', 'CHANGELOG.md', 'THIRD-PARTY.md',
	'core/version.php', 'core/Update/release-keys.php', 'config/config.sample.php', 'public/index.php', 'public/install.php',
	'.github/workflows/ci.yml', 'setup/build.php', 'setup/first.php', 'setup/SetupRun.php', 'setup/SetupPages.php', 'tests/ci-setup.php', 'tests/repo-check.php', 'tests/tenant-scope-check.php',
	'extras/ai-help/SETUP-HELPER.md', 'extras/ai-help/START-PROMPT.txt', 'extras/ai-help/AGENTS.md',
	'THEMES.md', 'extras/theme-maker/preview.html', 'extras/theme-maker/my-theme/themes/my-theme/theme.json',
	];

const MAX_BYTES = 1048576;

$base = dirname(__DIR__);
$list = null;

foreach (array_slice($argv, 1) as $a)
	{
	if (preg_match('/\A--list=(\S+)\z/', $a, $m) === 1)
		{
		$list = $m[1];
		}
	else
		{
		echo "usage: git ls-files | php tests/repo-check.php   or   php tests/repo-check.php --list=<file>\n";
		exit(2);
		}
	}

$text  = $list !== null ? @file_get_contents($list) : stream_get_contents(STDIN);

if (!is_string($text))
	{
	echo "refused: {$list} does not read\n";
	exit(2);
	}

$paths = array_values(array_filter(array_map(static fn (string $l): string => str_replace('\\', '/', trim($l)), explode("\n", $text)), 'strlen'));

if ($paths === [])
	{
	echo "refused: no paths given (is this a git working folder?)\n";
	exit(2);
	}

$refused = [];

foreach ($paths as $rel)
	{
	$parts = explode('/', $rel);
	$name  = strtolower(end($parts));

	if (in_array('devstatus', array_map('strtolower', $parts), true))
		{
		$refused[] = "{$rel}: under devstatus/";
		continue;
		}

	if (in_array($name, REFUSED_NAMES, true) || str_contains($name, 'status.php'))
		{
		$refused[] = "{$rel}: a dev or private file by its name";
		continue;
		}

	foreach (REFUSED_ENDINGS as $end)
		{
		if (str_ends_with($name, $end))
			{
			$refused[] = "{$rel}: never committed (ends {$end})";
			continue 2;
			}
		}

	if ($parts[0] === 'storage' && $name !== '.htaccess')
		{
		$refused[] = "{$rel}: storage/ holds only its .htaccess files in the repository";
		continue;
		}

	if (($parts[0] === 'modules' || ($parts[0] === 'public' && ($parts[1] ?? '') === 'modules')) && count($parts) > ($parts[0] === 'modules' ? 1 : 2))
		{
		$refused[] = "{$rel}: an installed module (the sources go in modules-src/)";
		continue;
		}

	if ($rel === 'core/files.json')
		{
		$refused[] = "{$rel}: written into each release zip, never kept in the repository";
		continue;
		}

	$size = @filesize($base . '/' . $rel);

	if (is_int($size) && $size > MAX_BYTES)
		{
		$refused[] = "{$rel}: " . number_format($size) . ' bytes, over the ' . number_format(MAX_BYTES) . ' a repository file may have';
		}
	elseif (preg_match('/-----BEGIN [A-Z ]*PRIVATE KEY-----/', (string) @file_get_contents($base . '/' . $rel)) === 1)
		{
		$refused[] = "{$rel}: holds a private key. If it was ever pushed, that key must not be used again";
		}
	}

$have = array_fill_keys($paths, true);

foreach (REQUIRED as $rel)
	{
	if (!isset($have[$rel]))
		{
		$refused[] = "{$rel}: missing (the repository must hold it)";
		}
	}

echo 'repo-check: ' . count($paths) . " paths read\n";

foreach ($refused as $r)
	{
	echo "FAIL: {$r}\n";
	}

echo $refused === [] ? "clean\n" : count($refused) . " problem(s)\n";

exit($refused === [] ? 0 : 1);
