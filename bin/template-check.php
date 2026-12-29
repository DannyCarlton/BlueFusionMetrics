<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/no-phar.php';   // the phar reader off (M1 Part 6b step 15c)

if (PHP_SAPI !== 'cli')   // E2 6b finding 2: every bin tool is the command line's only
	{
	http_response_code(403);
	exit("template-check is CLI only.\n");
	}

/**
 * Template checker (A2).
 *
 *   php -d opcache.enable_cli=0 bin\template-check.php
 *
 * Scans every .tpl under themes/, modules/ and core/templates/ and checks:
 *
 *   1. It compiles.            Syntax errors in {{ }} and @directives.
 *   2. The compiled PHP lints. `php -l` on the result: a typo inside {{ }} or
 *                              a directive's parentheses is caught here, without
 *                              loading a page. (The status page lints .php files
 *                              only; this is how .tpl files get the same check.)
 *   3. Raw output has a reason. Every unescaped output -- {!! !!}, <?=, echo,
 *                              print, printf -- must have a reason on the same
 *                              line: {{-- raw: why --}} in template text, or
 *                              // raw: why  (or a block comment) in PHP code.
 *                              Unescaped output is sometimes right; it is never
 *                              allowed to be an accident.
 *   4. Forms and @csrf.        (B1 step 7, core/Template/FormCheck.php) A POST
 *                              form without @csrf, @csrf in a GET form, a form
 *                              submitting both ways, a method set by code, a
 *                              nested or unclosed <form>. A form that must not
 *                              carry the secret (posting to another site) takes
 *                              {{-- no-csrf: why --}} on its <form line.
 *   5. Page layouts load cron.js. (B2 step 5, P-2*) Every layout.tpl directly
 *                              in a templates/ folder (a theme's, a module's
 *                              or core's page shell; not mail/layout) must
 *                              name cron.js, BFM Cron's trigger. A theme that
 *                              drops it silently stops queued mail.
 *   6. No top-of-site addresses. (Q-S2 A, 2026-09-25) An href, src, action,
 *                              formaction or data-...url attribute whose value
 *                              starts with a bare "/" breaks a site installed
 *                              in a folder. Write {{ $base }}/login instead.
 *                              A line that truly needs one takes
 *                              {{-- root-url: why --}}.
 *   7. Page layouts carry bfm-base. (Q-S2 A) The same layouts as rule 5 must
 *                              have <meta name="bfm-base" content="{{ $base }}">:
 *                              passkey.js reads the install's folder from it.
 *   8. Named points exist.     (M1 Part 6 step 14, P6 correction 3) Every
 *                              @plugins names a registered point
 *                              (core/Modules/SheetHostBfm.php's SLOTS), as a
 *                              quoted word: @plugins('project.after', ...).
 *                              A drawn page already refuses an unknown name;
 *                              this finds it before any page is opened.
 *   9. Every point is placed.  (Step 14) Each named point is fired by some
 *                              template in core/templates, the default
 *                              theme's one copy (M3 Part 2), so a module's
 *                              addition shows on the default theme and on a
 *                              theme that lacks the file.
 *  10. The site's words.       (M1 Part 14 step 24d; P14-Q3, Q9, Q10 A;
 *                              core/Template/WordCheck.php) Project, item,
 *                              member, discussion, file, folder or comment,
 *                              singular or plural, any case, as a whole word in
 *                              text a person reads (between tags; title, alt,
 *                              placeholder, aria-label and a button's value),
 *                              outside {{ }}. A line meaning the ordinary word
 *                              takes {{-- word: why --}}. Also "a"/"an"
 *                              directly before a word call, a word call
 *                              followed by a bare "s", and a case function
 *                              around one. The same over the PHP files
 *                              WordCheck lists, with // word: why; SQL strings
 *                              skipped by their first word. P14-Q13 and Q14 A:
 *                              also quoted text inside {{ }}, a directive or
 *                              <?php ?>, and a word alone in a PHP string
 *                              (capitalised, or a ternary's branch).
 *                              FAILING since step 24g: every finding is listed
 *                              with its file and line, each file with one
 *                              counts as a problem, and so does a file
 *                              WordCheck lists that is not there. --words=tpl
 *                              or --words=php lists one side only;
 *                              --words=measure the Q13 and Q14 kinds alone.
 *  11. Layouts name no theme folder. (M3 Part 1, Q6 A) The same layouts as rule
 *                              5 print $themeStyles and $themeScripts (the
 *                              default theme's files, then the active theme's,
 *                              from their theme.json; core/Template/ThemeAssets)
 *                              and name no /themes/... address in an href or
 *                              src: core's own scripts come from bfm_asset().
 *                              A layout that names /themes/default/ would load
 *                              the default's files in place of the chosen
 *                              theme's, or twice.
 *  12. Every theme has a sound theme.json. (M3 Part 1, Q5 A) Each folder in
 *                              themes/ holds a theme.json that
 *                              core/Template/ThemeManifest reads without a
 *                              fault: its fields (its arrangement one core
 *                              has), and every file it names
 *                              inside public/themes/<name>/. themes/default/
 *                              holds no templates folder: the default theme's
 *                              templates are core/templates (M3 Part 2).
 *  13. Theme settings.         (M3 Part 3, Q9 A; core/Template/ThemeTokens)
 *                              Each theme, read on top of the default theme's
 *                              stylesheets, sets every setting in its light
 *                              block and (when theme.json says dark) in both
 *                              dark blocks, the same in each; each setting is
 *                              one plain value; text on each background it is
 *                              drawn on reads at 4.5 to 1 (marks, the focus
 *                              outline and project colors 3 to 1). And no
 *                              .css file in a theme's public folder writes a
 *                              color outside the settings blocks (@media print
 *                              aside; vendor/, Bootstrap's own files, is not
 *                              read): the page's colors all come from them.
 *                              And (M3 Part 7a, Q11 A) the theme's
 *                              stylesheets, the default's under its own, style
 *                              every class a module's page may use
 *                              (core/Template/ModuleClasses; vocabulary.md
 *                              section 20): a module's page looks right only
 *                              through them.
 *  14. Page layouts carry the person's look. (M3 Part 3 step 3d, Q4 A) The
 *                              same layouts as rule 5 print
 *                              data-bs-theme="{{ $currentUser->look }}" on
 *                              <html> when it is set: without it Light or
 *                              Dark, chosen on the account page, would do
 *                              nothing on that theme's pages.
 *  15. Icons beside words.     (M3 Part 5d, Q13 A) An @icon is followed on
 *                              its own line by the words it goes with (text
 *                              or a {{ }}): an icon alone says nothing to a
 *                              screen reader, which never hears it, nor to
 *                              anyone who does not know the picture. A line
 *                              whose words follow otherwise (a feed line's
 *                              sentence drawn by the next lines) takes
 *                              {{-- icon: why --}}. No @icon in mail/: mail
 *                              readers would not load the site's sprite. A
 *                              quoted name not stored fails rule 1.
 *  16. Page layouts show "Acting for". (B3 P-3 A; M3 Part 6a, Q7 A) The
 *                              same layouts as rule 5 show the banner while
 *                              $actingFor is set, with its Stop button (a
 *                              form posting to {{ $base }}/account/acting-
 *                              for/stop): without it someone could act for
 *                              another person on that theme's pages without
 *                              seeing it.
 *
 *  17. The user guide.        (U1 Part 1f, U1-Q12 A; core/Help/HelpCheck)
 *                              help/topics.json reads; every topic it names
 *                              is a help/<topic>.md with a title line, and
 *                              every .md there is named; the seven words are
 *                              placeholders ({project}, {Project}; {=file} the
 *                              ordinary word), with no "a" or "an" before one;
 *                              every help: link names one of core's topics,
 *                              every site: link a path of the site; every GET
 *                              route has a topic in `routes` or is in `none`,
 *                              and both name only routes there are. A
 *                              module's help is held to the same at upload
 *                              (ModuleCheck step 1c).
 *  18. The tour's marks.      (T1 Part 2; core/Help/HelpCheck::tourMarks)
 *                              Every data-tour mark the steps in
 *                              help/tutorial.md name is on a template in
 *                              core/templates, and every data-tour mark there
 *                              is named by a step: a restyle that drops one
 *                              fails here instead of breaking the tour.
 *
 * Rules 5, 7, 11, 13, 14 and 16 are core/Template/ThemeCheck's, which the
 * Look tab (Access > Look, M3 Part 6a) also runs on a theme before an Owner
 * may choose it.
 *
 * TemplatePoints reads the @plugins names; the Modules page uses the same
 * reader for "Additions nobody can see".
 *
 * Exit code 0 when everything passes, 1 otherwise. Output names file and line.
 */

$base = dirname(__DIR__);

spl_autoload_register(static function (string $class) use ($base): void
	{
	$prefix = 'Bfm\\Core\\';
	if (str_starts_with($class, $prefix))
		{
		$path = $base . '/core/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
		if (is_file($path))
			{
			require $path;
			}
		}
	});

use Bfm\Core\Modules\ModulePoints;
use Bfm\Core\Template\Compiler;
use Bfm\Core\Template\FormCheck;
use Bfm\Core\Template\TemplateError;
use Bfm\Core\Template\TemplatePoints;
use Bfm\Core\Template\ThemeCheck;
use Bfm\Core\Template\ThemeManifest;
use Bfm\Core\Template\WordCheck;

/**
 * @return list<string>
 */
function tc_find(string $dir): array
	{
	if (!is_dir($dir))
		{
		return [];
		}

	$out = [];
	$it  = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));

	foreach ($it as $file)
		{
		/** @var SplFileInfo $file */
		if ($file->isFile() && strtolower($file->getExtension()) === 'tpl')
			{
			$out[] = $file->getPathname();
			}
		}

	sort($out);

	return $out;
	}

/**
 * Lint PHP code by writing it to a temporary file and running `php -l`.
 * Runs the same PHP binary as this script, with no shell.
 *
 * @return string|null null when clean, else the error text
 */
function tc_lint(string $code): ?string
	{
	$tmp = tempnam(sys_get_temp_dir(), 'bfmtpl');
	if ($tmp === false)
		{
		return 'could not create a temporary file';
		}

	file_put_contents($tmp, $code);

	$pipes = [];
	$proc  = proc_open([PHP_BINARY, '-l', $tmp], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);

	if (!is_resource($proc))
		{
		@unlink($tmp);
		return 'could not run php -l';
		}

	$out  = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$exit = proc_close($proc);
	@unlink($tmp);

	if ($exit === 0)
		{
		return null;
		}

	// php -l names the temporary file; that name means nothing to the reader.
	return trim(str_replace($tmp, 'compiled template', $out));
	}

/**
 * Every raw output in a template that lacks a reason on its line.
 *
 * @return list<string> "line N: what"
 */
function tc_raw_without_reason(string $source): array
	{
	$lines    = explode("\n", $source);
	$problems = [];

	$reasonOn = static function (int $line) use ($lines): bool
		{
		$text = $lines[$line - 1] ?? '';

		// "--}}" or "*/" straight after "raw:" is the comment closing, not a reason.
		return preg_match('~\{\{--\s*raw:\s*(?!--\}\})\S~', $text) === 1
			|| preg_match('~//\s*raw:\s*\S~', $text) === 1
			|| preg_match('~/\*\s*raw:\s*(?!\*/)\S~', $text) === 1;
		};

	foreach (token_get_all($source) as $token)
		{
		if (!is_array($token))
			{
			continue;
			}

		[$id, $text, $line] = $token;

		if ($id === T_INLINE_HTML)
			{
			$offset = 0;
			while (($pos = strpos($text, '{!!', $offset)) !== false)
				{
				$at = $line + substr_count($text, "\n", 0, $pos);
				if (!$reasonOn($at))
					{
					$problems[] = "line {$at}: {!! !!} without a raw: reason";
					}
				$offset = $pos + 3;
				}
			continue;
			}

		$what = null;
		if ($id === T_OPEN_TAG_WITH_ECHO)
			{
			$what = '<?=';
			}
		elseif ($id === T_ECHO)
			{
			$what = 'echo';
			}
		elseif ($id === T_PRINT)
			{
			$what = 'print';
			}
		elseif ($id === T_STRING && in_array(strtolower($text), ['printf', 'vprintf', 'print_r', 'var_dump', 'var_export'], true))
			{
			$what = strtolower($text) . '()';
			}

		if ($what !== null && !$reasonOn($line))
			{
			$problems[] = "line {$line}: {$what} without a raw: reason";
			}
		}

	return $problems;
	}

/**
 * Attributes whose value starts with a bare "/" (rule 6). Comments are
 * blanked first (line numbers kept), so documentation may show examples.
 *
 * @return list<string> "line N: what"
 */
function tc_root_addresses(string $source): array
	{
	$original = explode("\n", $source);
	$clean    = (string) preg_replace_callback(
		'~\{\{--.*?--\}\}~s',
		static fn (array $m): string => (string) preg_replace('/[^\n]/', ' ', $m[0]),
		$source
	);
	$problems = [];

	foreach (explode("\n", $clean) as $i => $line)
		{
		if (preg_match_all('~\b(href|src|action|formaction|poster|data-[a-z0-9-]*url)\s*=\s*["\']?\s*/~i', $line, $m) < 1)
			{
			continue;
			}

		if (preg_match('~\{\{--\s*root-url:\s*(?!--\}\})\S~', $original[$i] ?? '') === 1)
			{
			continue;
			}

		foreach (array_unique($m[1]) as $attr)
			{
			$problems[] = 'line ' . ($i + 1) . ': ' . $attr . '="/..." is a top-of-site address; write {{ $base }}/... so a folder install works (Q-S2 A)';
			}
		}

	return $problems;
	}

/**
 * Rule 15: each @icon has its words after it on the same line (or a
 * {{-- icon: why --}} there), and none is in a mail template. Comments are
 * blanked first, line numbers kept.
 *
 * @return list<string>
 */
function tc_icons(string $source, string $rel): array
	{
	$original = explode("\n", $source);
	$clean    = (string) preg_replace_callback(
		'~\{\{--.*?--\}\}~s',
		static fn (array $m): string => (string) preg_replace('/[^\n]/', ' ', $m[0]),
		$source
	);
	$problems = [];
	$mail     = preg_match('~(^|/)templates/mail/~', $rel) === 1;

	foreach (explode("\n", $clean) as $i => $line)
		{
		if (preg_match_all('~(?<![A-Za-z0-9_.])@icon\s*(\((?:[^()]++|(?1))*\))(.*?)(?=(?<![A-Za-z0-9_.])@icon\b|$)~', $line, $m, PREG_SET_ORDER) < 1)
			{
			continue;
			}

		foreach ($m as $one)
			{
			if ($mail)
				{
				$problems[] = 'line ' . ($i + 1) . ': @icon in a mail template; a mail reader would not load the site\'s icons (rule 15)';
				continue;
				}

			if (preg_match('~\A\s*(\{\{(?!--)|[\p{L}\p{N}])~u', $one[2]) === 1)
				{
				continue;
				}

			if (preg_match('~\{\{--\s*icon:\s*(?!--\}\})\S~', $original[$i] ?? '') === 1)
				{
				continue;
				}

			$problems[] = 'line ' . ($i + 1) . ': @icon with no words after it on its line; an icon goes beside words, never alone'
				. ' (rule 15; {{-- icon: why --}} when its words follow on the next lines)';
			}
		}

	return $problems;
	}

// ------------------------------------------------------------------ run

$dirs = [$base . '/themes', $base . '/modules', $base . '/core/templates'];
$files = [];
foreach ($dirs as $dir)
	{
	$files = array_merge($files, tc_find($dir));
	}

$compiler = new Compiler();
$failed   = 0;
$points   = ModulePoints::points();

// Rule 10's list: every finding (step 24g: failing); --words=tpl, =php or =measure narrows it.
$wordList = 'rule';

foreach (array_slice($argv, 1) as $arg)
	{
	if ($arg === '--words')
		{
		$wordList = 'rule';
		}
	elseif (str_starts_with($arg, '--words='))
		{
		$wordList = substr($arg, 8);
		}
	}

/** @var array<string, list<array{line:int, kind:string, word:string}>> */
$wordsTpl = [];

foreach ($files as $file)
	{
	$rel      = ltrim(str_replace('\\', '/', substr($file, strlen($base))), '/');
	$source   = (string) file_get_contents($file);
	$problems = [];

	try
		{
		$compiled = $compiler->compile($source, $rel);
		$lint     = tc_lint($compiled);
		if ($lint !== null)
			{
			$problems[] = $lint;
			}
		else
			{
			// Only compiled code that lints can be read reliably for forms.
			$problems = array_merge($problems, FormCheck::problems($source, $compiled));
			}
		}
	catch (TemplateError $e)
		{
		$problems[] = $e->getMessage();
		}

	$problems = array_merge($problems, tc_raw_without_reason($source));
	$problems = array_merge($problems, tc_root_addresses($source));
	$problems = array_merge($problems, tc_icons($source, $rel));

	$found = WordCheck::template($source);
	if ($found !== [])
		{
		$wordsTpl[$rel] = $found;
		}

	foreach (TemplatePoints::inSource($source) as $p)
		{
		if ($p['name'] === null)
			{
			$problems[] = 'line ' . $p['line'] . ': @plugins needs the point\'s name as a quoted word, @plugins(\'project.after\', ...), so it can be checked';
			}
		elseif (!in_array($p['name'], $points, true))
			{
			$problems[] = 'line ' . $p['line'] . ': @plugins(\'' . $p['name'] . '\') names no point. The points are: ' . implode(', ', $points);
			}
		}

	// Rules 5, 7, 11, 14 and 16: a page layout's own rules (M3 Part 6a:
	// core/Template/ThemeCheck, which the Look tab runs on choosing a theme).
	if (preg_match('~(^|/)templates/layout\.tpl$~', $rel) === 1)
		{
		$problems = array_merge($problems, ThemeCheck::layoutFaults($source));
		}

	if ($problems === [])
		{
		continue;
		}

	$failed++;
	echo $rel, "\n";
	foreach ($problems as $p)
		{
		echo '  ', str_replace("\n", "\n  ", $p), "\n";
		}
	}

// Rule 9: every point placed in core/templates, the default theme's one copy (M3 Part 2).
foreach (['core/templates'] as $folder)
	{
	$fired   = TemplatePoints::firedIn($base . '/' . $folder);
	$missing = array_values(array_diff($points, array_keys($fired)));

	if ($missing === [])
		{
		continue;
		}

	$failed++;
	echo $folder, "\n", '  no template fires ', implode(', ', $missing), ': a module\'s additions to ', count($missing) === 1 ? 'it' : 'them',
		' would show nowhere', "\n";
	}

// Rule 12: every theme folder's theme.json reads without a fault (M3 Part 1).
$coreVersion = (string) (require $base . '/core/version.php');
$themeCount  = 0;

foreach (glob($base . '/themes/*', GLOB_ONLYDIR) ?: [] as $dir)
	{
	$themeCount++;
	$name   = basename($dir);
	$loaded = ThemeManifest::load($base, $name, $coreVersion);

	if ($loaded['manifest'] !== null)
		{
		continue;
		}

	$failed++;
	echo 'themes/', $name, '/', ThemeManifest::FILE, "\n";
	foreach ($loaded['faults'] as $f)
		{
		echo '  ', $f, "\n";
		}
	}

// Rule 13: each sound theme's settings, and no color outside them.
$manifests = [];
foreach (glob($base . '/themes/*', GLOB_ONLYDIR) ?: [] as $dir)
	{
	$m = ThemeManifest::load($base, basename($dir), $coreVersion)['manifest'];
	if ($m !== null)
		{
		$manifests[$m->name] = $m;
		}
	}

foreach ($manifests as $name => $m)
	{
	$faults = ThemeCheck::settingsFaults($base, $m, $manifests['default'] ?? null);

	if ($faults === [])
		{
		continue;
		}

	$failed++;
	echo 'themes/', $name, ' (settings, rule 13)', "\n";
	foreach ($faults as $f)
		{
		echo '  ', $f, "\n";
		}
	}

if (is_dir($base . '/themes/default/templates'))
	{
	$failed++;
	echo 'themes/default/templates', "\n", '  the default theme\'s templates are core/templates (M3 Part 2): templates here are never read', "\n";
	}

if (!is_dir($base . '/themes/default'))
	{
	$failed++;
	echo 'themes/default', "\n", '  the default theme is missing: every page needs its theme.json', "\n";
	}

// Rule 17: the user guide (U1 Part 1f, U1-Q12 A): core/Help/HelpCheck.
$help = \Bfm\Core\Help\HelpCheck::core($base, \Bfm\Core\Help\HelpCheck::getRoutes($base));

if ($help['faults'] !== [])
	{
	$failed++;
	echo 'help/ (rule 17)', "\n";

	foreach ($help['faults'] as $f)
		{
		echo '  ', $f, "\n";
		}
	}

// Rule 18: the tour's marks (T1 Part 2): core/Help/HelpCheck::tourMarks.
$tourMarks = \Bfm\Core\Help\HelpCheck::tourMarks($base);

if ($tourMarks['faults'] !== [])
	{
	$failed++;
	echo 'the tour\'s marks (rule 18)', "\n";

	foreach ($tourMarks['faults'] as $f)
		{
		echo '  ', $f, "\n";
		}
	}

// Rule 10: every finding listed and failing (step 24g; P14-Q9, Q10 A).
$phpSide  = WordCheck::phpFiles($base);
$wordsPhp = [];

foreach ($phpSide['files'] as $rel)
	{
	$found = WordCheck::php((string) file_get_contents($base . '/' . $rel));
	if ($found !== [])
		{
		$wordsPhp[$rel] = $found;
		}
	}

/**
 * Counts by kind, and the files holding any of $kinds.
 *
 * @param array<string, list<array{line:int, kind:string, word:string}>> $by
 * @param list<string> $kinds
 * @return array{0:array<string,int>, 1:int}
 */
function tc_word_counts(array $by, array $kinds): array
	{
	$counts = array_fill_keys($kinds, 0);
	$files  = 0;

	foreach ($by as $found)
		{
		$hit = false;
		foreach ($found as $p)
			{
			if (isset($counts[$p['kind']]))
				{
				$counts[$p['kind']]++;
				$hit = true;
				}
			}
		$files += $hit ? 1 : 0;
		}

	return [$counts, $files];
	}

/** @param array<string,int> $counts */
function tc_word_line(string $side, array $counts, int $files): string
	{
	$parts = [];
	foreach ($counts as $kind => $n)
		{
		$parts[] = $kind . ' ' . $n;
		}

	return '  ' . $side . ': ' . array_sum($counts) . ' in ' . $files . ' file(s) (' . implode(', ', $parts) . ')';
	}

[$tplCounts, $tplFiles] = tc_word_counts($wordsTpl, WordCheck::RULE);
[$phpCounts, $phpFiles] = tc_word_counts($wordsPhp, WordCheck::RULE);
echo "\n", 'Rule 10, the site\'s words (failing since step 24g):', "\n";
echo tc_word_line('templates', $tplCounts, $tplFiles), "\n";
echo tc_word_line('PHP (' . count($phpSide['files']) . ' files read)', $phpCounts, $phpFiles), "\n";

foreach ($phpSide['missing'] as $rel)
	{
	echo '  WordCheck lists ', $rel, ', which is not there', "\n";
	}

// Each file with a finding is a problem; a listed file that is gone is one too
// (a check that reads nothing passes nothing).
$failed += $tplFiles + $phpFiles + count($phpSide['missing']);

if ($wordList !== null)
	{
	$kinds = $wordList === 'measure' ? [WordCheck::QUOTED, WordCheck::SINGLE] : WordCheck::RULE;
	$sides = [];

	if ($wordList !== 'php')
		{
		$sides[] = [$wordsTpl, true];
		}
	if ($wordList !== 'tpl')
		{
		$sides[] = [$wordsPhp, false];
		}

	foreach ($sides as [$by, $isTemplate])
		{
		foreach ($by as $rel => $found)
			{
			$shown = array_values(array_filter($found, static fn (array $p): bool => in_array($p['kind'], $kinds, true)));
			if ($shown === [])
				{
				continue;
				}

			echo $rel, "\n";
			foreach ($shown as $p)
				{
				echo '  line ', $p['line'], ': ', WordCheck::message($p, $isTemplate), "\n";
				}
			}
		}
	}

echo "\n", $themeCount, " theme.json file(s) read (rule 12)\n";
echo $help['topics'], ' help topic(s) read (rule 17)', "\n";
echo $tourMarks['marks'], ' tour mark(s), each on a template (rule 18)', "\n";
echo count($files), ' template(s) checked, ', $failed, " with problems\n";
exit($failed === 0 ? 0 : 1);
