<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/no-phar.php';   // the phar reader off (M1 Part 6b step 15c)

/**
 * A2 self-test: the template resolver, compiler and engine, driven directly.
 *
 *   php -d opcache.enable_cli=0 bin\template-selftest.php
 *
 * Builds a throwaway site tree in the system temp folder (themes, modules,
 * core/templates), so it never touches the real templates and can create the
 * awkward cases on purpose. Exit code 0 when every check passes.
 *
 * What it cannot prove: that core/services.php wires the engine the way these
 * tests build it. The live fetch through the status page (build step 7) is what
 * catches that -- the lesson of A1's two wiring bugs.
 */

$base = dirname(__DIR__);

// The classes, without booting the application (no config, no database).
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

// Load the helpers (Engine.php also does this when it is first used).
require_once $base . '/core/Template/helpers.php';

use Bfm\Core\Files\LogoPicture;
use Bfm\Core\Files\UploadRefused;
use Bfm\Core\Settings\SiteAccent;
use Bfm\Core\Settings\SiteColors;
use Bfm\Core\Settings\SiteLogo;
use Bfm\Core\Template\AccentStyle;
use Bfm\Core\Template\FourColors;
use Bfm\Core\Template\Compiler;
use Bfm\Core\Template\Engine;
use Bfm\Core\Template\FormCheck;
use Bfm\Core\Template\ModuleClasses;
use Bfm\Core\Template\TemplateError;
use Bfm\Core\Template\TemplateName;
use Bfm\Core\Template\ThemeAssets;
use Bfm\Core\Template\ThemeCheck;
use Bfm\Core\Template\ThemeManifest;
use Bfm\Core\Template\ThemeResolver;
use Bfm\Core\Template\ThemeTokens;

$pass = 0;
$fail = 0;

$check = static function (string $label, bool $ok, string $detail = '') use (&$pass, &$fail): void
	{
	if ($ok)
		{
		$pass++;
		echo "  ok    {$label}\n";
		}
	else
		{
		$fail++;
		echo "  FAIL  {$label}" . ($detail !== '' ? "\n        {$detail}" : '') . "\n";
		}
	};

$throws = static function (callable $fn): ?string
	{
	try
		{
		$fn();
		}
	catch (TemplateError $e)
		{
		return $e->getMessage();
		}
	return null;
	};

// ------------------------------------------------------------ scratch tree

$root = rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'bfm-tpl-test-' . bin2hex(random_bytes(4));

$write = static function (string $rel, string $contents) use ($root): void
	{
	$path = $root . '/' . $rel;
	if (!is_dir(dirname($path)))
		{
		mkdir(dirname($path), 0777, true);
		}
	file_put_contents($path, $contents);
	};

$rmTree = static function (string $dir) use (&$rmTree): void
	{
	foreach (scandir($dir) ?: [] as $f)
		{
		if ($f === '.' || $f === '..')
			{
			continue;
			}
		$p = $dir . DIRECTORY_SEPARATOR . $f;
		is_dir($p) ? $rmTree($p) : unlink($p);
		}
	rmdir($dir);
	};

// One template name per D8 level, each existing only at its level, plus a
// shared name present at every core level so precedence is visible.
$write('themes/custom/templates/modules/osh/l1.tpl', 'L1');
$write('modules/osh/templates/l2.tpl', 'L2');
$write('modules/osh/templates/l1.tpl', 'L2-shadowed');
$write('themes/custom/templates/l3.tpl', 'L3');
$write('themes/default/templates/l4.tpl', 'L4');
$write('core/templates/l5.tpl', 'L5');
$write('themes/custom/templates/shared.tpl', 'from-custom');
$write('themes/default/templates/shared.tpl', 'from-default');
$write('core/templates/shared.tpl', 'from-core');
$write('core/templates/only-core.tpl', 'core-only');

try
	{
	// ------------------------------------------------------------ names
	echo "Names\n";

	foreach (['home', 'projects/show', 'osh::students/list', 'a-b_c/d1'] as $ok)
		{
		$check("accepts \"{$ok}\"", $throws(static fn () => TemplateName::parse($ok)) === null);
		}

	$bad = ['', '../secret', 'a/../b', '/abs', 'C:/x', 'a\\b', "a\0b", 'Home', 'a//b', 'a/', 'OSH::x', '::x', 'a b', 'x.tpl'];
	foreach ($bad as $b)
		{
		$shown = addcslashes($b, "\0\\");
		$check("refuses \"{$shown}\"", $throws(static fn () => TemplateName::parse($b)) !== null);
		}

	// ------------------------------------------------------------ resolver
	echo "Resolver (D8 chain; one copy since M3 Part 2)\n";

	$r = new ThemeResolver($root, 'custom');

	$expect = [
		'osh::l1' => 'L1', 'l3' => 'L3', 'l5' => 'L5',
		'shared' => 'from-custom', 'only-core' => 'core-only',
		];
	foreach ($expect as $name => $body)
		{
		$got = null;
		try
			{
			$got = file_get_contents($r->resolve($name));
			}
		catch (TemplateError $e)
			{
			$got = 'ERROR ' . $e->getMessage();
			}
		$check("level for \"{$name}\"", $got === $body, "got: {$got}");
		}

	// M1 Part 5: modules/{m}/templates/ is no longer a level (every module
	// is CBS and carries no .tpl). The file exists in the scratch tree.
	$check('a module folder is never read for templates (M1 Part 5)', $throws(static fn () => $r->resolve('osh::l2')) !== null);
	$check('core name never finds a module template', $throws(static fn () => $r->resolve('l2')) !== null);
	$check('module name never finds a core template', $throws(static fn () => $r->resolve('osh::l5')) !== null);

	$check('M3 Part 2: themes/default/templates is never read (level 4 gone)', $throws(static fn () => $r->resolve('l4')) !== null);

	$msg = (string) $throws(static fn () => $r->resolve('missing'));
	$check('not-found message lists every path tried', substr_count($msg, '.tpl') === 2, $msg);

	$rDefault = new ThemeResolver($root, 'default');
	$check('active=default: core/templates alone', count($rDefault->candidates(TemplateName::parse('x'))) === 1);
	$check('active=default: shared comes from core/templates, the one copy', file_get_contents($rDefault->resolve('shared')) === 'from-core');
	$check('active=default: never themes/default/templates', $throws(static fn () => $rDefault->resolve('l4')) !== null);
	$check('active=default: a module template from core/templates/modules', str_ends_with(str_replace('\\', '/',
		$rDefault->candidates(TemplateName::parse('osh::x'))[0][0]), '/core/templates/modules/osh'));

	$check('bad theme name refused', $throws(static fn () => new ThemeResolver($root, '../x')) !== null);

	// ------------------------------------------------------------ compiler
	echo "Compiler\n";

	$c = new Compiler();

	$cases = [
		'escaped echo'   => ['{{ $x }}', 'bfm_e( $x )'],
		'raw echo'       => ['{!! $x !!}', 'echo ( $x )'],
		'comment gone'   => ['a{{-- hidden --}}b', 'ab'],
		'literal braces' => ['@{{ x }}', '{{ x }}'],
		'literal at'     => ['@@', '@'],
		'email kept'     => ['me@if.com and a@foreach', 'me@if.com and a@foreach'],
		'unknown @word'  => ['@media screen', '@media screen'],
		'if'             => ['@if ($a) x @elseif ($b) y @else z @endif', '<?php if ($a): ?>'],
		'unless'         => ['@unless ($a) x @endunless', 'if (!($a))'],
		'isset'          => ['@isset ($a) x @endisset', 'if (isset($a))'],
		'foreach'        => ['@foreach ($l as $i) x @endforeach', 'foreach ($l as $i)'],
		'forelse'        => ['@forelse ($l as $i) x @empty none @endforelse', '$__empty1 = true'],
		'section short'  => ["@section('title', \$t)", 'sectionValue('],
		'yield'          => ["@yield('content')", 'yieldSection('],
		'include'        => ["@include('part', ['a' => 1])", 'includeTemplate(get_defined_vars(), '],
		'plugins'        => ["@plugins('task.after', [])", 'plugins('],
		'string with }}' => ['{{ "a}}b" }}', 'bfm_e( "a}}b" )'],
		'nested parens'  => ['@if (f(g($a), ")")) y @endif', 'if (f(g($a), ")")):'],
		];
	foreach ($cases as $label => [$src, $needle])
		{
		try
			{
			$out = $c->compile($src);
			$check($label, str_contains($out, $needle), "compiled: {$out}");
			}
		catch (TemplateError $e)
			{
			$check($label, false, 'threw: ' . $e->getMessage());
			}
		}

	$php = "<?php \$a = '{{ not a tag }}'; // @if (no) ?>\n{{ \$a }}";
	$out = $c->compile($php);
	$check('PHP block left untouched', str_contains($out, "'{{ not a tag }}'; // @if (no)"), $out);

	$src = "line1\n{{-- two\nlines --}}\n@if (\$a)\n{{ \$b }}\n@endif\nlast";
	$out = $c->compile($src);
	$check('line count preserved', substr_count($out, "\n") === substr_count($src, "\n"), $out);

	$errors = [
		'unclosed @if'        => '@if ($a) x',
		'stray @endif'        => 'x @endif',
		'@else outside'       => '@else',
		'@empty in foreach'   => '@foreach ($a as $b) @empty @endforeach',
		'unclosed {{'         => '{{ $a',
		'empty {{ }}'         => '{{   }}',
		'@if without parens'  => '@if $a',
		'unclosed comment'    => '{{-- x',
		'mismatched end'      => '@if ($a) @endforeach',
		];
	foreach ($errors as $label => $src)
		{
		$check("error: {$label}", $throws(static fn () => $c->compile($src, 't.tpl')) !== null);
		}

	$msg = (string) $throws(static fn () => $c->compile("a\nb\n@endif", 'x.tpl'));
	$check('error names file and line', str_contains($msg, 'x.tpl line 3'), $msg);

	// ------------------------------------------------------------ engine
	echo "Engine\n";

	$write('core/templates/esc.tpl', '<p title="{{ $t }}">{{ $t }}</p>');
	$write('core/templates/layout.tpl', "<title>@yield('title', 'Default & co')</title>\n<main>@yield('content')</main>\n@section('side')base-side\n@show");
	$write('core/templates/page.tpl', "@extends('layout')\nignored text\n@section('title', \$title)\n@section('content')\nHello {{ \$name }}\n@endsection\n@section('side')@parent+page\n@endsection");
	$write('core/templates/partial.tpl', '[{{ $name }}/{{ $extra }}]');
	$write('core/templates/inc.tpl', "@include('partial', ['extra' => 'E'])");
	$write('core/templates/loop.tpl', "@forelse (\$items as \$i){{ \$i }},@empty none @endforelse");
	$write('core/templates/lines.tpl', "a\n{{ \$x }}\nb\n{{ \$x }}\nc");
	$write('core/templates/boom.tpl', "one\ntwo\n{{ \$undefinedVar->method() }}");
	$write('core/templates/deep.tpl', "@include('deep')");
	$write('core/templates/arr.tpl', '{{ $a }}');
	$write('core/templates/defaults.tpl', "@extends('layout')");

	$cache = $root . '/storage/cache/templates';
	$e     = new Engine(new ThemeResolver($root, 'custom'), new Compiler(), $cache);

	$html = $e->render('esc', ['t' => '<b>"x" & \'y\'</b>']);
	$check('escapes text and attributes', $html === '<p title="&lt;b&gt;&quot;x&quot; &amp; &apos;y&apos;&lt;/b&gt;">&lt;b&gt;&quot;x&quot; &amp; &apos;y&apos;&lt;/b&gt;</p>', $html);

	$html = $e->render('page', ['title' => 'T<1>', 'name' => 'Ann']);
	$check('extends: title section escaped', str_contains($html, '<title>T&lt;1&gt;</title>'), $html);
	$check('extends: content section placed', str_contains($html, "<main>Hello Ann\n</main>"), $html);
	$check('extends: child text outside sections dropped', !str_contains($html, 'ignored text'), $html);
	$check('@parent + @show', str_contains($html, "base-side\n+page"), $html);
	$check('directive glued to a word is text (like email)', $c->compile('x@endif') === 'x@endif');
	$msg = (string) $throws(static fn () => $c->compile('@if ($a) text@endif', 'h.tpl'));
	$check('unclosed block hints at the glued directive', str_contains($msg, 'email'), $msg);

	$html = $e->render('defaults');
	$check('@yield default escaped', str_contains($html, '<title>Default &amp; co</title>'), $html);
	$check('@show default without override', str_contains($html, 'base-side'), $html);
	$check('no @parent marker leaks', !str_contains($html, 'bfm-parent'), $html);

	$html = $e->render('inc', ['name' => 'N']);
	$check('@include passes parent vars + extras', $html === '[N/E]', $html);

	$check('forelse with rows', $e->render('loop', ['items' => [1, 2]]) === '1,2,', $e->render('loop', ['items' => [1, 2]]));
	$check('forelse empty arm', $e->render('loop', ['items' => []]) === ' none ', $e->render('loop', ['items' => []]));

	$html = $e->render('lines', ['x' => 'X']);
	$check('echo at line end keeps the newline', $html === "a\nX\nb\nX\nc", json_encode($html));

	// B1 step 7: @csrf and @csrfmeta keep the line break after them, and
	// Windows line endings survive an echo at line end.
	$e->setFormSecretSource(static fn (): string => 'S', static fn (): ?string => 'S');
	$write('core/templates/csrfnl.tpl', "<form>\n\t@csrf\n<b>x</b>\n</form>");
	$write('core/templates/metanl.tpl', "a\n@csrfmeta\nb");
	$write('core/templates/crlf.tpl', "a\r\n{{ \$x }}\r\nb");

	$html = $e->render('csrfnl');
	$check('@csrf at line end keeps the newline', $html === "<form>\n\t<input type=\"hidden\" name=\"_csrf\" value=\"S\">\n<b>x</b>\n</form>", json_encode($html));
	$html = $e->render('metanl');
	$check('@csrfmeta at line end keeps the newline', $html === "a\n<meta name=\"csrf-token\" content=\"S\">\nb", json_encode($html));
	$html = $e->render('crlf', ['x' => 'X']);
	$check('echo before \\r\\n keeps the line break', $html === "a\r\nX\r\nb", json_encode($html));
	$src = "a\n@csrf\n@csrfmeta\nb";
	$check('@csrf/@csrfmeta keep the line count', substr_count($c->compile($src), "\n") === 3, $c->compile($src));

	set_error_handler(static function (int $sev, string $msg, string $file, int $line): bool
		{
		throw new ErrorException($msg, 0, $sev, $file, $line);
		});
	$err = null;
	try
		{
		$e->render('boom');
		}
	catch (TemplateError $t)
		{
		$err = $t;
		}
	restore_error_handler();
	$check('runtime error reported against the .tpl', $err !== null && str_ends_with(str_replace('\\', '/', $err->templateFile), 'core/templates/boom.tpl') && $err->templateLine === 3,
		$err === null ? 'no error' : $err->templateFile . ':' . $err->templateLine);
	$check('buffers closed after an error', ob_get_level() === 0, 'ob level ' . ob_get_level());

	$check('recursion stopped', str_contains((string) $throws(static fn () => $e->render('deep')), 'nested more than'));
	$check('printing an array throws', $throws(static fn () => $e->render('arr', ['a' => [1]])) !== null);
	$check('reserved data key refused', $throws(static fn () => $e->render('esc', ['__env' => 1])) !== null);
	$check('bad data key refused', $throws(static fn () => $e->render('esc', ['a-b' => 1])) !== null);

	$files = glob($cache . '/*.php') ?: [];
	$check('compiled files cached', count($files) > 0);

	// Change a source: a fresh compile replaces the old one.
	$before = glob($cache . '/' . sha1(str_replace('\\', '/', realpath($root . '/core/templates/esc.tpl'))) . '-*.php') ?: [];
	file_put_contents($root . '/core/templates/esc.tpl', '<i>{{ $t }}</i>');
	touch($root . '/core/templates/esc.tpl', time() + 5);
	clearstatcache();
	$html  = $e->render('esc', ['t' => 'v']);
	$after = glob($cache . '/' . sha1(str_replace('\\', '/', realpath($root . '/core/templates/esc.tpl'))) . '-*.php') ?: [];
	$check('edited source recompiled', $html === '<i>v</i>', $html);
	$check('old compile removed', count($before) === 1 && count($after) === 1 && $before !== $after);

	// ------------------------------------------------------------ themes
	// M3 Part 1 (Q5 A, Q6 A): theme.json, the stylesheet order, and a theme
	// with no templates of its own. A second scratch tree, so the engine
	// tests' layout.tpl above stays theirs.
	echo "Themes (M3 Part 1)\n";

	$coreVersion = (string) (require $base . '/core/version.php');
	$troot       = $root . '/themes-site';

	$twrite = static function (string $rel, string $contents) use ($troot): void
		{
		$path = $troot . '/' . $rel;
		if (!is_dir(dirname($path)))
			{
			mkdir(dirname($path), 0777, true);
			}
		file_put_contents($path, $contents);
		};

	// The real default theme.json, with empty stand-ins for its files.
	$defaultJson = (string) file_get_contents($base . '/themes/default/theme.json');
	$twrite('themes/default/theme.json', $defaultJson);
	$defaultData = json_decode($defaultJson, true);
	// LOOK Part 2: and the two core adds to them, the arrangement's sheet and print.css.
	$arranged = array_merge($defaultData['styles'] ?? [], ['css/arrange-top.css', 'css/print.css']);
	foreach (array_merge($arranged, $defaultData['scripts'] ?? []) as $f)
		{
		$twrite('public/themes/default/' . $f, '/* ' . $f . ' */');
		}

	// The colors-only test theme, installed from tests/themes/zqcolors/.
	$twrite('themes/zqcolors/theme.json', (string) file_get_contents($base . '/tests/themes/zqcolors/theme.json'));
	$twrite('public/themes/zqcolors/css/colors.css', (string) file_get_contents($base . '/tests/themes/zqcolors/public/css/colors.css'));

	$real = ThemeManifest::load($base, 'default', $coreVersion);
	$check('the real default theme.json reads without a fault', $real['manifest'] !== null, implode(' | ', $real['faults']));
	// M3 Part 4a: Bootstrap's two files first, then tokens.css (whose hand-over
	// must come after Bootstrap's own values), then app.css.
	$styles = $real['manifest'] !== null ? $real['manifest']->styles : [];
	$at     = static fn (string $f): int => ($i = array_search($f, $styles, true)) === false ? -1 : (int) $i;
	$check('the default theme lists Bootstrap first, then tokens.css, then app.css',
		($styles[0] ?? '') === 'vendor/bootstrap/bootstrap.min.css'
		&& ($styles[1] ?? '') === 'vendor/bootstrap/bootstrap-device-dark.css'
		&& $at('css/tokens.css') === 2 && $at('css/app.css') > 2, implode(', ', $styles));
	$check('the default theme says it has a dark block', $real['manifest'] !== null && $real['manifest']->dark === true);
	$noSheet = array_values(array_filter(ThemeManifest::ARRANGEMENTS, static fn (string $a): bool => !is_file($base . '/public/themes/default/css/arrange-' . $a . '.css')));
	$check('the default theme is arranged "top"; core has a sheet for every arrangement, and print.css', $real['manifest'] !== null
		&& $real['manifest']->arrangement === 'top' && $noSheet === [] && is_file($base . '/public/themes/default/' . ThemeAssets::PRINT_SHEET), implode(', ', $noSheet));

	$zq = ThemeManifest::load($troot, 'zqcolors', $coreVersion);
	$check('the test theme zqcolors reads without a fault', $zq['manifest'] !== null, implode(' | ', $zq['faults']));
	$check('a theme that names no arrangement gets "top"', $zq['manifest'] !== null && $zq['manifest']->arrangement === 'top');
	$check('a theme that says nothing of how it starts follows the device (LOOK Part 6b)', $zq['manifest'] !== null && $zq['manifest']->starts === 'device');
	$check('the test theme has no templates of its own', !is_dir($base . '/tests/themes/zqcolors/templates'));

	// Refusals: each case changes a sound theme.json one way; the fault named.
	$good = json_decode((string) file_get_contents($base . '/tests/themes/zqcolors/theme.json'), true);
	$pub  = $troot . '/public/themes/zqcolors';
	$twrite('public/themes/zqcolors/js/x.js', '');
	$twrite('public/themes/zqcolors/picture.png', 'png');
	$twrite('public/themes/zqcolors/picture.svg', '<svg/>');
	$twrite('public/themes/zqcolors/css/CAPS.css', '');
	$twrite('public/themes/outside.css', '');

	$refuse = static function (array $data, string $phrase) use ($pub, $coreVersion): array
		{
		$r = ThemeManifest::read((string) json_encode($data), 'zqcolors', $pub, $coreVersion);
		return [$r['manifest'] === null && str_contains(implode("\n", $r['faults']), $phrase), implode(' | ', $r['faults'])];
		};

	$without = static function (string $field) use ($good): array
		{
		unset($good[$field]);
		return $good;
		};

	$cases = [];
	foreach (['name', 'title', 'version', 'description', 'author', 'licence', 'needs', 'styles', 'dark'] as $field)
		{
		$cases['missing ' . $field] = [$without($field), '`' . $field . '`'];
		}
	$cases += [
		'an unknown field'          => [$good + ['colour' => 'x'], '`colour` is not a theme.json field'],
		'a name not the folder'     => [['name' => 'other'] + $good, 'folder is named `zqcolors`'],
		'a name with capitals'      => [['name' => 'ZQ'] + $good, '`name` must be'],
		'a title of 81 characters'  => [['title' => str_repeat('t', 81)] + $good, '`title`'],
		'a title with a line break' => [['title' => "a\nb"] + $good, '`title`'],
		'a version of two numbers'  => [['version' => '1.0'] + $good, '`version`'],
		'needs a newer core'        => [['needs' => '99.0.0'] + $good, 'It needs BlueFusionMetrics 99.0.0'],
		'no stylesheet'             => [['styles' => []] + $good, '`styles` must be a list'],
		'styles not a list'         => [['styles' => 'css/colors.css'] + $good, '`styles` must be a list'],
		'a path with ..'            => [['styles' => ['../outside.css']] + $good, 'entry 1 must be a path'],
		'a path from the top'       => [['styles' => ['/css/colors.css']] + $good, 'entry 1 must be a path'],
		'a path with \\'            => [['styles' => ['css\\colors.css']] + $good, 'entry 1 must be a path'],
		'an address'                => [['styles' => ['https://x.org/a.css']] + $good, 'entry 1 must be a path'],
		'a path with capitals'      => [['styles' => ['css/CAPS.css']] + $good, 'entry 1 must be a path'],
		'a script in styles'        => [['styles' => ['js/x.js']] + $good, 'ending in .css'],
		'a stylesheet in scripts'   => [['scripts' => ['css/colors.css']] + $good, 'ending in .js'],
		'a file not there'          => [['styles' => ['css/none.css']] + $good, 'which is not in the theme\'s public folder'],
		'a file named twice'        => [['styles' => ['css/colors.css', 'css/colors.css']] + $good, 'names css/colors.css twice'],
		'dark as text'              => [['dark' => 'yes'] + $good, '`dark` must be true or false'],
		'an SVG picture'            => [['picture' => 'picture.svg'] + $good, '`picture` must be a path'],
		'an unknown arrangement'    => [['arrangement' => 'upside-down'] + $good, '`arrangement` must be one of the arrangements this version has: "top"'],
		'an arrangement not text'   => [['arrangement' => ['top']] + $good, '`arrangement` must be one of'],
		'an unknown start'          => [['starts' => 'dusk'] + $good, '`starts` must be one of "device", "light", "dark"'],
		'starts, not text'          => [['starts' => null] + $good, '`starts` must be one of'],
		'starts dark, no dark'      => [['starts' => 'dark', 'dark' => false] + $good, '`starts` is "dark", and `dark` is false'],
		'no arrangement, as null'   => [['arrangement' => null] + $good, '`arrangement` must be one of'],
		'follows, a list'           => [['follows' => ['own-pill']] + $good, '`follows` must be an object'],
		'follows a fifth color'     => [['follows' => ['footer' => ['own-pill']]] + $good, '`follows` must be an object'],
		'follows, a standard name'  => [['follows' => ['menu' => ['menu-bg']]] + $good, '`follows` must be an object'],
		'follows, a name twice'     => [['follows' => ['menu' => ['own-pill'], 'buttons' => ['own-pill']]] + $good, '`follows` must be an object'],
		'colors, three of four'     => [['colors' => ['header' => '#4db8f0', 'menu' => '#ffe7a3', 'buttons' => '#d0432c']] + $good, '`colors` must be an object giving each'],
		'colors, a fifth'           => [['colors' => ['header' => '#4db8f0', 'menu' => '#ffe7a3', 'buttons' => '#d0432c', 'highlight' => '#ffc93c', 'footer' => '#ffffff']] + $good, '`colors` must be an object giving each'],
		'colors, one by its name'   => [['colors' => ['header' => 'skyblue', 'menu' => '#ffe7a3', 'buttons' => '#d0432c', 'highlight' => '#ffc93c']] + $good, '`colors` must be an object giving each'],
		'paper of two colors'       => [['paper' => ['header' => 0.1, 'menu' => 0.1]] + $good, '`paper` must be an object naming one'],
		'paper of a fifth color'    => [['paper' => ['footer' => 0.1]] + $good, '`paper` must be an object naming one'],
		'paper more than all'       => [['paper' => ['menu' => 1.5]] + $good, '`paper` must be an object naming one'],
		'paper of nothing'          => [['paper' => ['menu' => 0]] + $good, '`paper` must be an object naming one'],
		];

	foreach ($cases as $label => [$data, $phrase])
		{
		[$ok, $got] = $refuse($data, $phrase);
		$check('theme.json refused: ' . $label, $ok, $got);
		}

	$ok = ThemeManifest::read((string) json_encode(['picture' => 'picture.png', 'scripts' => ['js/x.js']] + $good), 'zqcolors', $pub, $coreVersion);
	$check('theme.json takes a PNG picture and a script', $ok['manifest'] !== null && $ok['manifest']->picture === 'picture.png'
		&& $ok['manifest']->scripts === ['js/x.js'], implode(' | ', $ok['faults']));

	$ok = ThemeManifest::read((string) json_encode(['colors' => ['highlight' => '#FFC93C', 'header' => '#4db8f0', 'menu' => '#ffe7a3', 'buttons' => '#d0432c'], 'paper' => ['menu' => 0.42]] + $good), 'zqcolors', $pub, $coreVersion);
	$check('theme.json takes the four colors the theme was drawn in, in any order, and the one that tints the page (LOOK Part 6d); without them, none', $ok['manifest'] !== null
		&& $ok['manifest']->colors === ['#4db8f0', '#ffe7a3', '#d0432c', '#ffc93c'] && $ok['manifest']->paper === [1, 0.42]
		&& ThemeManifest::read((string) json_encode($good), 'zqcolors', $pub, $coreVersion)['manifest']?->colors === null, implode(' | ', $ok['faults']));

	$bom = ThemeManifest::read("\u{FEFF}" . json_encode($good), 'zqcolors', $pub, $coreVersion);
	$check('theme.json may start with a byte-order mark', $bom['manifest'] !== null, implode(' | ', $bom['faults']));

	foreach (['not JSON' => ['{"name":', 'not valid JSON'], 'a list, not an object' => ['[1]', 'must be one object'],
		'over 64 KB' => [str_repeat(' ', 65537) . '{}', 'larger than 64 KB']] as $label => [$text, $phrase])
		{
		$r = ThemeManifest::read($text, 'zqcolors', $pub, $coreVersion);
		$check('theme.json refused: ' . $label, $r['manifest'] === null && str_contains(implode(' ', $r['faults']), $phrase), implode(' | ', $r['faults']));
		}

	$r = ThemeManifest::load($troot, '../x', $coreVersion);
	$check('theme.json refused: an unsafe theme name, before any path is built', $r['manifest'] === null && str_contains($r['faults'][0], 'not a theme name'));
	$r = ThemeManifest::load($troot, 'nothere', $coreVersion);
	$check('theme.json refused: a theme folder without one', $r['manifest'] === null && str_contains($r['faults'][0], 'has no themes/nothere/theme.json'));

	// A link inside the public folder pointing out of it (where links can be made).
	if (@symlink($troot . '/public/themes/outside.css', $pub . '/css/link.css'))
		{
		[$ok, $got] = $refuse(['styles' => ['css/link.css']] + $good, 'leads outside the theme\'s public folder');
		$check('theme.json refused: a link leading outside the public folder', $ok, $got);
		}

	// The order of stylesheets and scripts (Q6 A).
	$warned = [];
	$warn   = static function (string $m) use (&$warned): void
		{
		$warned[] = $m;
		};

	// U1 Part 0a (M3 decision 1): each address ends in its file's version
	// mark when the file is there; the order checks read them without it.
	$unmark = static fn (array $l): array => array_map(static fn (string $u): string => (string) preg_replace('~\?v=[0-9a-f]{8}\z~', '', $u), $l);
	$aMarked = (new ThemeAssets($troot, 'zqcolors', $coreVersion, $warn))->urls('/sub');
	$a = ['styles' => $unmark($aMarked['styles']), 'scripts' => $unmark($aMarked['scripts'])];
	$want = array_map(static fn (string $f): string => '/sub/themes/default/' . $f, $arranged);
	$want[] = '/sub/themes/zqcolors/css/colors.css';
	$check('order: the default theme\'s stylesheets, the arrangement\'s, print.css, then the active theme\'s', $a['styles'] === $want, json_encode($a['styles']));
	$check('order: scripts the same way (the test theme has none)',
		$a['scripts'] === array_map(static fn (string $f): string => '/sub/themes/default/' . $f, $defaultData['scripts']), json_encode($a['scripts']));
	$check('order: no warning for a sound theme', $warned === []);

	$d = (new ThemeAssets($troot, 'default', $coreVersion, $warn))->urls('');
	$check('order: the default theme active, its files once', $unmark($d['styles']) === array_map(static fn (string $f): string => '/themes/default/' . $f, $arranged),
		json_encode($d['styles']));

	// The marks themselves (U1 Part 0a).
	$marksOk = true;
	foreach (array_merge($aMarked['styles'], $aMarked['scripts']) as $u)
		{
		$file = $troot . '/public/' . substr((string) preg_replace('~\?v=[0-9a-f]{8}\z~', '', $u), strlen('/sub/'));
		$marksOk = $marksOk && (is_file($file) ? preg_match('~\?v=[0-9a-f]{8}\z~', $u) === 1 : !str_contains($u, '?v='));
		}
	$check('marks: an address ends in ?v= and 8 hex digits when its file is there, nothing when not', $marksOk, json_encode($aMarked));
	$mfile = $troot . '/public/themes/zqcolors/css/colors.css';
	$m1    = ThemeAssets::mark($mfile);
	file_put_contents($mfile, (string) file_get_contents($mfile) . "\n/* changed */\n");
	clearstatcache();
	$m2 = ThemeAssets::mark($mfile);
	$check('marks: a changed file gets a new mark', $m1 !== '' && $m2 !== '' && $m1 !== $m2, $m1 . ' ' . $m2);
	$check('marks: a file that is not there gets none', ThemeAssets::mark($troot . '/public/themes/zqcolors/css/none.css') === '');
	$check('bfm_asset: the install\'s folder, the file, its mark',
		bfm_asset('/sub', 'js/cron.js') === '/sub/themes/default/js/cron.js' . ThemeAssets::mark($base . '/public/themes/default/js/cron.js')
		&& preg_match('~\\A/sub/themes/default/js/cron\\.js\\?v=[0-9a-f]{8}\\z~', bfm_asset('/sub', 'js/cron.js')) === 1, bfm_asset('/sub', 'js/cron.js'));
	$check('bfm_asset at a host\'s root, and a file not there (no mark)', str_starts_with(bfm_asset('', 'js/cron.js'), '/themes/default/js/cron.js?v=')
		&& bfm_asset('', 'js/zq-none.js') === '/themes/default/js/zq-none.js', bfm_asset('', 'js/zq-none.js'));

	$f = (new ThemeAssets($troot, 'nothere', $coreVersion, $warn))->urls('');
	$check('a faulty active theme: the default theme\'s files alone', $f === $d, json_encode($f));
	$check('a faulty active theme: one warning naming it and why', count($warned) === 1 && str_contains($warned[0], '"nothere"')
		&& str_contains($warned[0], 'has no themes/nothere/theme.json'), json_encode($warned));

	file_put_contents($troot . '/themes/default/theme.json', '{"name":"default"}');
	$msg = (string) $throws(static fn () => (new ThemeAssets($troot, 'zqcolors', $coreVersion))->lists());
	$check('a faulty default theme stops the page, naming the faults', str_contains($msg, 'default theme\'s theme.json is faulty') && str_contains($msg, '`styles`'), $msg);
	file_put_contents($troot . '/themes/default/theme.json', $defaultJson);

	$check('core\'s own scripts\' address', ThemeAssets::coreAssets('/sub') === '/sub/themes/default');

	// The real layout prints the lists in order, and names no theme folder itself.
	$twrite('core/templates/layout.tpl', (string) file_get_contents($base . '/core/templates/layout.tpl'));
	$twrite('core/templates/frame-top.tpl', (string) file_get_contents($base . '/core/templates/frame-top.tpl'));   // its bar (LOOK Part 6e)
	$twrite('core/templates/zqpage.tpl', "@extends('layout')\n@section('scripts')\n<script src=\"/page.js\" defer></script>\n@endsection\n@section('content')\nhi\n@endsection");
	$le = new Engine(new ThemeResolver($troot, 'zqcolors'), new Compiler(), $troot . '/cache');
	$le->setFormSecretSource(static fn (): string => 'S', static fn (): ?string => null);
	$assets = new ThemeAssets($troot, 'zqcolors', $coreVersion);
	$shared = ['base' => '/sub', 'currentUser' => null, 'cronPoll' => true, 'siteBarName' => 'Site', 'siteLogo' => null, 'searchBox' => null, 'actingFor' => null,
		'notifyCount' => 0, 'themeStyles' => $assets->urls('/sub')['styles'], 'themeScripts' => $assets->urls('/sub')['scripts'],
		'coreAssets' => ThemeAssets::coreAssets('/sub')];
	foreach ($shared as $k => $v)
		{
		$le->share($k, static fn () => $v);
		}
	$html = $le->render('zqpage');
	preg_match_all('~<link rel="stylesheet" href="([^"]+)">~', $html, $lm);
	$check('layout: every stylesheet linked, in order', $unmark($lm[1]) === $want, json_encode($lm[1]));
	preg_match_all('~<script src="([^"]+)"~', $html, $sm);
	$check('layout: the page\'s own script, then the themes\' scripts, then cron.js from core\'s folder',
		$unmark($sm[1]) === array_merge(['/page.js'], $a['scripts'], ['/sub/themes/default/js/cron.js']), json_encode($sm[1]));
	$check('layout: cron.js carries its mark (U1 Part 0a)', end($sm[1]) === bfm_asset('/sub', 'js/cron.js') && str_contains((string) end($sm[1]), '?v='), json_encode($sm[1]));

	// A theme with no templates: every core template is found, and is the
	// same file the default theme gives (Part 1's "falls back for every page").
	$rz    = new ThemeResolver($base, 'zqcolors');
	$rd    = new ThemeResolver($base, 'default');
	$names = [];
	foreach (['/core/templates'] as $dir)
		{
		$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base . $dir, FilesystemIterator::SKIP_DOTS));
		foreach ($it as $file)
			{
			if ($file->isFile() && $file->getExtension() === 'tpl')
				{
				$rel = str_replace('\\', '/', substr($file->getPathname(), strlen($base . $dir) + 1));
				$names[substr($rel, 0, -4)] = true;
				}
			}
		}
	$differ = [];
	foreach (array_keys($names) as $name)
		{
		try
			{
			if ($rz->resolve($name) !== $rd->resolve($name))
				{
				$differ[] = $name;
				}
			}
		catch (TemplateError $err)
			{
			$differ[] = $name . ' (' . $err->getMessage() . ')';
			}
		}
	$check('a theme with no templates falls back for every page (' . count($names) . ' templates)', count($names) > 100 && $differ === [],
		implode(', ', array_slice($differ, 0, 5)));

	// ------------------------------------------------------------ settings
	// M3 Part 3 (Q9 A): every setting in each block, plain values, text that
	// can be read; no color outside the settings.
	echo "Theme settings (M3 Part 3)\n";

	$dcss   = $base . '/public/themes/default/css/';
	$dSheets = [];
	foreach ($real['manifest'] !== null ? ThemeAssets::shared($real['manifest'], 'top') : [] as $f)
		{
		$dSheets[] = (string) file_get_contents($base . '/public/themes/default/' . $f);
		}
	$tokens = (string) file_get_contents($dcss . 'tokens.css');
	$zqCss  = (string) file_get_contents($base . '/tests/themes/zqcolors/public/css/colors.css');

	$f = ThemeTokens::check($dSheets, true);
	$check('the default theme sets every setting, light and dark, and reads', $f === [], implode(' | ', $f));
	$f = ThemeTokens::check(array_merge($dSheets, [$zqCss]), true, count($dSheets));
	$check('the test theme, on top of the default, passes', $f === [], implode(' | ', $f));

	// M3 Part 8a: the OpenSchoolhouse theme, and the light-only rule.
	$osh  = ThemeManifest::load($base, 'openschoolhouse', $coreVersion);
	$oshS = [];
	foreach ($osh['manifest'] !== null ? $osh['manifest']->styles : [] as $f)
		{
		$oshS[] = (string) file_get_contents($base . '/public/themes/openschoolhouse/' . $f);
		}
	$check('the OpenSchoolhouse theme.json reads: colors only (one stylesheet, no templates), with a dark block', $osh['manifest'] !== null
		&& count($oshS) === 1 && $osh['manifest']->dark && $osh['manifest']->title === 'OpenSchoolhouse'
		&& !is_dir($base . '/themes/openschoolhouse/templates'), implode(' | ', $osh['faults']));
	$f = ThemeTokens::check(array_merge($dSheets, $oshS), true, count($dSheets));
	$check('the OpenSchoolhouse theme, on top of the default, passes, light and dark', $oshS !== [] && $f === [], implode(' | ', $f));
	$ob = ThemeTokens::blocks($oshS[0] ?? '');
	$check('the OpenSchoolhouse theme sets the same colors in all three blocks: the page, boxes, text, lines, accent, tones, note and top bar',
		count($ob['light']) === 35 && array_keys($ob['light']) === array_keys($ob['dark']) && $ob['dark'] === $ob['device']
		&& ($ob['light']['--bfm-bar-bg'] ?? '') === '#9b2a22' && ($ob['light']['--bfm-bg'] ?? '') === '#f5f1e8'
		&& ($ob['light']['--bfm-accent'] ?? '') === '#24587f', json_encode(array_keys($ob['light'])));
	$check('no color outside the settings in the OpenSchoolhouse stylesheet', ThemeTokens::strayColors($oshS[0] ?? '#fff') === []);
	$lo = ThemeTokens::check(array_merge($dSheets, [':root{--bfm-note-bg:#fff8e1}']), true, count($dSheets));
	$check('settings refused: a theme color set in light only, naming the default\'s dark color Dark would keep (Part 8a)', count($lo) === 1
		&& str_contains($lo[0], '--bfm-note-bg is set in the theme\'s own light block (:root) but not in its dark block')
		&& str_contains($lo[0], 'keep the default theme\'s #2f2814'), implode(' | ', $lo));
	$lo = ThemeTokens::check(array_merge($dSheets, [':root{--bfm-shadow-1:none}']), true, count($dSheets));
	$check('settings refused: a shadow set in light only', count($lo) === 1 && str_contains($lo[0], '--bfm-shadow-1 is set in the theme\'s own light block'),
		implode(' | ', $lo));
	$check('the light-only rule: not asked of a theme without dark, nor of sheets not marked as a theme\'s own',
		ThemeTokens::check(array_merge($dSheets, [':root{--bfm-note-bg:#fff8e1}']), false, count($dSheets)) === []
		&& ThemeTokens::check(array_merge($dSheets, [':root{--bfm-note-bg:#fff8e1}']), true) === []);
	$split = preg_split('~(?=:root\[data-bs-theme)~', $oshS[0] ?? '', 2);
	$f = ThemeTokens::check(array_merge($dSheets, $split), true, count($dSheets));
	$check('the light-only rule reads the theme\'s sheets together: light in one file and dark in the next passes', count($split) === 2 && $f === [],
		implode(' | ', $f));
	$b = ThemeTokens::blocks($zqCss);
	$check('the test theme sets only what it changes, in all three blocks', count($b['light']) === 4 && $b['dark'] === $b['device'], json_encode($b));
	foreach (['tokens.css', 'app.css', 'arrange-top.css', 'arrange-side.css', 'print.css', 'password-field.css', 'tooltip.css'] as $file)
		{
		$stray = ThemeTokens::strayColors((string) file_get_contents($dcss . $file));
		$check('no color outside the settings in ' . $file, $stray === [], implode(', ', $stray));
		}

	$tcase = static function (string $label, string $extra, string $phrase, bool $dark = true) use ($check, $dSheets): void
		{
		$f = ThemeTokens::check(array_merge($dSheets, [$extra]), $dark);
		$check('settings refused: ' . $label, str_contains(implode("\n", $f), $phrase), implode(' | ', $f));
		};

	$tcase('a light text color too faint', ':root{--bfm-ink-muted:#9aa3ad}', '--bfm-ink-muted #9aa3ad on --bfm-bg #ebf0f7 (light) is 2.23 to 1; it needs 4.5 to 1');
	$tcase('a dark project color too dark for a mark', ':root[data-bs-theme="dark"]{--bfm-project-red:#3a1010} @media (prefers-color-scheme: dark){:root:not([data-bs-theme="light"]){--bfm-project-red:#3a1010}}',
		'--bfm-project-red #3a1010 on --bfm-surface #161d27 (dark)');
	$tcase('the dark blocks disagreeing', ':root[data-bs-theme="dark"]{--bfm-bg:#000000}', '--bfm-bg is #000000 in the dark block and #0e131a in the device block');
	$tcase('a top bar link too faint on the bar (M3 Part 5a)', ':root{--bfm-bar-link:#5a8ad6}', '--bfm-bar-link #5a8ad6 on --bfm-bar-bg #1557c2 (light) is 1.90 to 1; it needs 4.5 to 1');
	$tcase('var() inside a setting', ':root{--bfm-accent:var(--x)}', '--bfm-accent (light) is var(--x)');
	$tcase('color-mix() inside a setting', ':root{--bfm-bg:color-mix(in srgb, red 10%, white)}', 'not var(), calc() or color-mix()');
	$tcase('a named color', ':root{--bfm-surface:white}', '--bfm-surface (light) is white: a color is written #rgb');
	$tcase('rgb() for a color', ':root{--bfm-line:rgb(1, 2, 3)}', 'a color is written #rgb, #rrggbb or #rrggbbaa');

	$noDark = ThemeTokens::check([$tokens . "\n:root[data-bs-theme=\"dark\"]{}"], false);
	$check('a theme without dark is not asked for dark settings', $noDark === [], implode(' | ', $noDark));
	$missing = ThemeTokens::check([str_replace('--bfm-note-ink:', '--bfm-note-x:', $tokens)], true);
	$check('settings refused: one missing from every block, named', in_array('--bfm-note-ink is not set in the light block (:root).', $missing, true)
		&& in_array('--bfm-note-ink is not set in the dark block (:root[data-bs-theme="dark"]).', $missing, true), implode(' | ', $missing));
	$check('a sheet with no settings: every setting missing', count(ThemeTokens::check(['.a{color:red}'], false)) === count(ThemeTokens::COLORS) + count(ThemeTokens::SHADOWS) + count(ThemeTokens::SIZES));

	$s = ThemeTokens::strayColors("/* #fff in a comment */\n.a { color: #fff; }\n.b, :root { background: rgba(0,0,0,.5); }\n@media print { .c { color: #000; } }\n:root { --x: #123456; }\n.d { white-space: nowrap; border: 1px solid black; }");
	$check('stray colors: found with their lines; comments, print and :root left alone', $s === ['line 2: #fff', 'line 3: rgba', 'line 6: black'], json_encode($s));
	$check('contrast figure: black on white is 21 to 1', abs(ThemeTokens::ratio([0, 0, 0, 1.0], [255, 255, 255, 1.0]) - 21.0) < 0.001);
	$check('#rgb, #rrggbb and #rrggbbaa read; others not', ThemeTokens::rgba('#fff') === [255, 255, 255, 1.0] && ThemeTokens::rgba('#00000080')[3] > 0.5
		&& ThemeTokens::rgba('red') === null && ThemeTokens::rgba('#ffff') === null);

	// ------------------------------------------- module page classes
	// M3 Part 7a (Q11 A): the classes a module's page may use, styled by
	// every theme (vocabulary.md section 20).
	echo "Module page classes (M3 Part 7a)\n";

	$u = ModuleClasses::unstyled($dSheets);
	$check('the default theme styles every class a module\'s page may use (' . count(ModuleClasses::NAMES) . ')', $u === [], implode(', ', $u));
	$u = ModuleClasses::unstyled(array_merge($dSheets, [$zqCss]));
	$check('the test theme, on top of the default, styles them too', $u === [], implode(', ', $u));

	$appCss = (string) file_get_contents($dcss . 'app.css');
	$notFed = array_values(array_intersect(ModuleClasses::FED, ModuleClasses::unstyled([$appCss, (string) file_get_contents($dcss . 'print.css')])));
	$check('app.css (print.css for no-print) feeds every listed class Bootstrap would draw in its own colors', $notFed === [], implode(', ', $notFed));
	$check('every fed class is a listed class', array_diff(ModuleClasses::FED, array_keys(ModuleClasses::NAMES)) === []);

	$bad = [];
	foreach (array_keys(ModuleClasses::NAMES) as $n)
		{
		if (preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/', $n) !== 1)
			{
			$bad[] = $n;
			}
		}
	$check('every listed name is one class name (a behavior could name it, section 17)', $bad === [], implode(', ', $bad));
	$check('the step verb\'s own `next` is not on the list', !ModuleClasses::has('next') && ModuleClasses::has('card'));

	$u = ModuleClasses::unstyled(["/* .card { } */\n.x { content: \".card\"; }\nli.card-body:hover, .table { }\n@media (min-width: 576px) { .alert.alert-info { } }"]);
	$check('a class counts only in a selector, as a whole class: not in a comment, a value, or as part of a longer name',
		in_array('card', $u, true) && !in_array('card-body', $u, true) && !in_array('table', $u, true)
		&& !in_array('alert', $u, true) && !in_array('alert-info', $u, true) && in_array('alert-danger', $u, true), implode(', ', $u));
	$u = ModuleClasses::unstyled([]);
	$check('no stylesheet: every listed class unstyled', count($u) === count(ModuleClasses::NAMES));
	$noCard = (string) preg_replace('~\.card(?![\w-])~', '.carte', $appCss);
	$u = ModuleClasses::unstyled([$noCard]);
	$check('app.css alone, its card rules renamed: card unstyled, named', in_array('card', $u, true), implode(', ', $u));

	// ------------------------------------------------- choosing a theme
	// M3 Part 6a (Q7 A): ThemeCheck, the checks template-check runs on every
	// theme and the Look tab runs on the one an Owner chooses; and the
	// account's choice reaching the resolver once, on first use.
	echo "Choosing a theme (M3 Part 6a)\n";

	$croot  = $root . '/choose-site';
	$cwrite = static function (string $rel, string $contents) use ($croot): void
		{
		$path = $croot . '/' . $rel;
		if (!is_dir(dirname($path)))
			{
			mkdir(dirname($path), 0777, true);
			}
		file_put_contents($path, $contents);
		};

	// The real default theme (its theme.json and stylesheets), the test theme, and variants of it.
	$cwrite('themes/default/theme.json', $defaultJson);
	foreach (array_merge($arranged, $defaultData['scripts'] ?? []) as $f)
		{
		$cwrite('public/themes/default/' . $f, (string) file_get_contents($base . '/public/themes/default/' . $f));
		}
	$zqJson = json_decode((string) file_get_contents($base . '/tests/themes/zqcolors/theme.json'), true);
	$variant = static function (string $name, ?string $css = null, array $json = []) use ($cwrite, $zqJson, $zqCss): void
		{
		$cwrite('themes/' . $name . '/theme.json', (string) json_encode(array_merge($zqJson, ['name' => $name], $json)));
		$cwrite('public/themes/' . $name . '/css/colors.css', $css ?? $zqCss);
		};
	$variant('zqcolors');
	// Faint in light only; dark keeps the default's value in its own blocks too (Part 8a's light-only rule).
	$variant('zqfaint', ':root{--bfm-ink-muted:#bbbbbb} :root[data-bs-theme="dark"]{--bfm-ink-muted:#9babbf}'
		. ' @media (prefers-color-scheme: dark){:root:not([data-bs-theme="light"]){--bfm-ink-muted:#9babbf}}');
	$variant('zqlightonly', ':root{--bfm-bar-bg:#0b6e4f}');
	// The shipped OpenSchoolhouse theme (M3 Part 8a), as installed.
	$cwrite('themes/openschoolhouse/theme.json', (string) file_get_contents($base . '/themes/openschoolhouse/theme.json'));
	$cwrite('public/themes/openschoolhouse/picture.webp', (string) file_get_contents($base . '/public/themes/openschoolhouse/picture.webp'));
	$cwrite('public/themes/openschoolhouse/css/openschoolhouse.css', (string) file_get_contents($base . '/public/themes/openschoolhouse/css/openschoolhouse.css'));
	$variant('zqstray', $zqCss . "\n.x { color: #fff; }\n");
	$variant('zqjson', null, ['title' => '']);
	$realLayout = (string) file_get_contents($base . '/core/templates/layout.tpl');
	$noBanner   = (string) preg_replace('~@if \(\$actingFor !== null\).*?@endif\n~s', '', $realLayout);
	$variant('zqlayout');
	$cwrite('themes/zqlayout/templates/layout.tpl', $noBanner);
	$variant('zqtpl');
	$cwrite('themes/zqtpl/templates/projects/show.tpl', "@if (\$x)\nnever closed\n");
	$variant('zqgood');
	$cwrite('themes/zqgood/templates/layout.tpl', $realLayout);

	$check('the real layout passes every layout rule (5, 7, 11, 14, 16)', ThemeCheck::layoutFaults($realLayout) === [],
		implode(' | ', ThemeCheck::layoutFaults($realLayout)));
	$lf = ThemeCheck::layoutFaults($noBanner);
	$check('a layout without the "Acting for" banner: rule 16 alone', count($lf) === 1 && str_contains($lf[0], 'rule 16'), implode(' | ', $lf));
	$lf = ThemeCheck::layoutFaults("{{-- \$actingFor /account/acting-for/stop --}}\n" . $noBanner);
	$check('rule 16: the banner named only in a comment does not count', count($lf) === 1 && str_contains($lf[0], 'rule 16'), implode(' | ', $lf));
	$lf = ThemeCheck::layoutFaults('<html><link href="/themes/x/a.css">');
	$check('a bare layout: every layout rule fails, each named', count($lf) === 7, implode(' | ', $lf));

	$ch = static fn (string $name): array => ThemeCheck::forChoosing($croot, $name, $coreVersion, new Compiler());
	$f = $ch('default');
	$check('choosing: the default theme passes', $f === [], implode(' | ', $f));
	$f = $ch('zqcolors');
	$check('choosing: the colors-only test theme passes', $f === [], implode(' | ', $f));
	$f = $ch('zqgood');
	$check('choosing: a theme with its own copy of the real layout passes', $f === [], implode(' | ', $f));
	$f = $ch('zqlayout');
	$check('choosing refused: its layout lacks the "Acting for" banner, named with the file', count($f) === 1
		&& str_starts_with($f[0], 'themes/zqlayout/templates/layout.tpl: ') && str_contains($f[0], 'rule 16'), implode(' | ', $f));
	$f = $ch('zqtpl');
	$check('choosing refused: a template of its own does not compile, named', count($f) === 1
		&& str_starts_with($f[0], 'themes/zqtpl/templates/projects/show.tpl: '), implode(' | ', $f));
	$f = $ch('zqfaint');
	$check('choosing refused: text too faint, light, on each background (3c\'s check)', count($f) === 3
		&& str_contains($f[0], 'themes/zqfaint settings: --bfm-ink-muted #bbbbbb on --bfm-bg') && str_contains($f[0], 'it needs 4.5 to 1'), implode(' | ', $f));
	$f = $ch('zqlightonly');
	$check('choosing refused: a color changed in light only (Part 8a), named with the default\'s dark color it would keep', count($f) === 1
		&& str_starts_with($f[0], 'themes/zqlightonly settings: --bfm-bar-bg is set in the theme\'s own light block')
		&& str_contains($f[0], 'keep the default theme\'s #123068'), implode(' | ', $f));
	$f = $ch('openschoolhouse');
	$check('choosing: the OpenSchoolhouse theme passes (Part 8a)', $f === [], implode(' | ', $f));
	$f = $ch('zqstray');
	$check('choosing refused: a color outside the settings in its own stylesheet', count($f) === 1
		&& str_contains($f[0], 'public/themes/zqstray/css/colors.css line ') && str_contains($f[0], 'outside the settings'), implode(' | ', $f));
	$f = $ch('zqjson');
	$check('choosing refused: a faulty theme.json, before anything else is read', count($f) === 1
		&& str_starts_with($f[0], 'themes/zqjson/theme.json: `title`'), implode(' | ', $f));
	$f = $ch('nothere');
	$check('choosing refused: a theme not on the server', count($f) === 1 && str_contains($f[0], 'has no themes/nothere/theme.json'), implode(' | ', $f));
	$f = $ch('../x');
	$check('choosing refused: an unsafe name, with no path built from it', count($f) === 1 && str_starts_with($f[0], '`../x` is not a theme name'), implode(' | ', $f));
	file_put_contents($croot . '/themes/default/theme.json', '{"name":"default"}');
	$f = $ch('zqcolors');
	$check('choosing refused: the default theme\'s theme.json faulty (it loads under every theme)',
		$f !== [] && str_starts_with($f[0], 'themes/default/theme.json: '), implode(' | ', $f));
	file_put_contents($croot . '/themes/default/theme.json', $defaultJson);

	// The account's choice reaches the resolver and the theme lists once, on first use.
	$asked = 0;
	$lazy  = new ThemeResolver($croot, static function () use (&$asked): string
		{
		$asked++;
		return 'zqgood';
		});
	$check('a chosen theme: not asked before the first lookup', $asked === 0);
	$check('a chosen theme: its own layout found first', str_ends_with(str_replace('\\', '/', $lazy->resolve('layout')), 'themes/zqgood/templates/layout.tpl'));
	$lazy->resolve('layout');
	$check('a chosen theme: asked once a request', $asked === 1 && $lazy->activeTheme() === 'zqgood' && $asked === 1);
	$bad = new ThemeResolver($croot, static fn (): string => '../x');
	$check('a chosen theme: an unsafe name from the chooser refused', $throws(static fn () => $bad->activeTheme()) !== null);
	$la = (new ThemeAssets($croot, static fn (): string => 'zqcolors', $coreVersion))->lists();
	$check('the theme lists from a chooser: the default\'s, then the chosen theme\'s', end($la['styles']) === 'themes/zqcolors/css/colors.css'
		&& $la['styles'][0] === 'themes/default/vendor/bootstrap/bootstrap.min.css', json_encode($la['styles']));

	// ------------------------------------------------------------ the logo
	// M3 Part 6b (Q8 A): the setting's value, the SQL that keeps the logo's
	// stored file from the sweep, the logo's own copy, and the top bar.
	// Uploading, sending and the sweep against the database:
	// devstatus/scripts/m3p6b-logo.php through Apache.
	echo "The logo (M3 Part 6b)\n";

	$refused = static function (callable $fn): bool
		{
		try
			{
			$fn();
			}
		catch (\InvalidArgumentException)
			{
			return true;
			}

		return false;
		};

	$v = SiteLogo::value(42, 'png', 300, 80, '0123456789abcdef');
	$check('the setting: written and read back', $v === '42 png 300 80 0123456789abcdef'
		&& SiteLogo::parse($v) === ['id' => 42, 'kind' => 'png', 'width' => 300, 'height' => 80, 'version' => '0123456789abcdef'], $v);
	$bad = ['', '42 png 300 80', '042 png 300 80 0123456789abcdef', '42 svg 300 80 0123456789abcdef', '42 gif 300 80 0123456789abcdef',
		'42 png 0 80 0123456789abcdef', '42 png 300 80 0123456789ABCDEF', '42  png 300 80 0123456789abcdef', "42 png 300 80 0123456789abcdef\n",
		'42 png 300 80 0123456789abcdef0', '-1 png 300 80 0123456789abcdef'];
	$read = array_filter($bad, static fn (string $b): bool => SiteLogo::parse($b) !== null);
	$check('the setting: a value edited by hand that does not read means no logo (' . count($bad) . ' kinds)', $read === [] && SiteLogo::parse(null) === null, json_encode(array_values($read)));
	$check('the setting: a value that would not read is never written', $refused(static fn () => SiteLogo::value(1, 'svg', 1, 1, '0123456789abcdef')));
	$sql = SiteLogo::referencedSql('s');
	$check('the sweep\'s SQL: names the setting, this account, the stored file\'s id', str_contains($sql, "lg.setting_key = 'look.logo'")
		&& str_contains($sql, 'lg.account_id = s.account_id') && str_contains($sql, "CAST(SUBSTRING_INDEX(lg.setting_value, ' ', 1) AS UNSIGNED) = s.id"), $sql);
	$check('the sweep\'s SQL: {T} allowed, anything else refused', str_contains(SiteLogo::referencedSql('{T}'), '{T}.account_id')
		&& $refused(static fn () => SiteLogo::referencedSql('s.id) OR (1')) && $refused(static fn () => SiteLogo::referencedSql('')));
	$filePurger = (string) file_get_contents($base . '/core/Files/FilePurger.php');
	$check('every query that finds stored files nothing uses asks it too (FilePurger twice, StoredFileStore, file-check)',
		substr_count($filePurger, "SiteLogo::referencedSql('s')") === 2
		&& str_contains((string) file_get_contents($base . '/core/Files/StoredFileStore.php'), "SiteLogo::referencedSql('{T}')")
		&& str_contains((string) file_get_contents($base . '/bin/file-check.php'), "SiteLogo::referencedSql('s')"));

	$check('the logo\'s size: one that fits is kept', LogoPicture::fit(300, 80) === [300, 80] && LogoPicture::fit(1200, 400) === [1200, 400]);
	$check('the logo\'s size: too wide, too high, both: made smaller, proportions kept',
		LogoPicture::fit(2400, 400) === [1200, 200] && LogoPicture::fit(400, 1600) === [100, 400] && LogoPicture::fit(6000, 4000) === [600, 400]
		&& LogoPicture::fit(100000, 10) === [1200, 1], json_encode([LogoPicture::fit(2400, 400), LogoPicture::fit(400, 1600), LogoPicture::fit(6000, 4000), LogoPicture::fit(100000, 10)]));

	if (function_exists('imagecreatetruecolor'))
		{
		$lroot = $root . '/logo';
		mkdir($lroot, 0777, true);
		$pic = static function (int $w, int $h, string $kind, string $path): void
			{
			$im = imagecreatetruecolor($w, $h);
			imagealphablending($im, false);
			imagesavealpha($im, true);
			imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
			imagefilledrectangle($im, 0, 0, intdiv($w, 2), $h - 1, imagecolorallocatealpha($im, 20, 60, 200, 0));
			match ($kind)
				{
				'png'  => imagepng($im, $path),
				'jpeg' => imagejpeg($im, $path, 90),
				'webp' => imagewebp($im, $path, 90),
				};
			};
		$pic(2400, 400, 'png', $lroot . '/wide.png');
		$m = LogoPicture::make($lroot . '/wide.png', 'png', $lroot . '/wide-out');
		$gi = @getimagesize($lroot . '/wide-out');
		$out = @imagecreatefrompng($lroot . '/wide-out');
		$check('the logo\'s copy: a wide PNG made 1200 by 200, still a PNG, its see-through part kept',
			$m === ['width' => 1200, 'height' => 200, 'scaled' => true] && is_array($gi) && $gi[0] === 1200 && $gi[1] === 200 && $gi[2] === IMAGETYPE_PNG
			&& $out instanceof \GdImage && ((imagecolorat($out, 1100, 100) >> 24) & 0x7f) === 127 && ((imagecolorat($out, 10, 100) >> 24) & 0x7f) === 0,
			json_encode([$m, $gi]));
		$pic(300, 100, 'webp', $lroot . '/fits.webp');
		$m = LogoPicture::make($lroot . '/fits.webp', 'webp', $lroot . '/fits-out');
		$check('the logo\'s copy: a WebP that fits kept as it is (byte for byte)', $m === ['width' => 300, 'height' => 100, 'scaled' => false]
			&& hash_file('sha256', $lroot . '/fits.webp') === hash_file('sha256', $lroot . '/fits-out'), json_encode($m));
		$pic(5000, 3000, 'jpeg', $lroot . '/photo.jpg');
		$m  = LogoPicture::make($lroot . '/photo.jpg', 'jpeg', $lroot . '/photo-out');
		$gi = @getimagesize($lroot . '/photo-out');
		$check('the logo\'s copy: a large JPEG photo made 667 by 400, still a JPEG', $m === ['width' => 667, 'height' => 400, 'scaled' => true]
			&& is_array($gi) && $gi[2] === IMAGETYPE_JPEG, json_encode([$m, $gi]));
		$pic(40, 12, 'png', $lroot . '/tiny.png');
		$why = '';
		try
			{
			LogoPicture::make($lroot . '/tiny.png', 'png', $lroot . '/tiny-out');
			}
		catch (UploadRefused $logoRefusal)
			{
			$why = $logoRefusal->getMessage();
			}
		$check('the logo\'s copy: a picture 12 pixels high refused, saying its size and the least', str_contains($why, '40 by 12 pixels') && str_contains($why, 'at least 16') && !is_file($lroot . '/tiny-out'), $why);
		file_put_contents($lroot . '/text.png', 'not a picture');
		$why = '';
		try
			{
			LogoPicture::make($lroot . '/text.png', 'png', $lroot . '/text-out');
			}
		catch (UploadRefused $logoRefusal)
			{
			$why = $logoRefusal->getMessage();
			}
		$check('the logo\'s copy: something that is no picture refused', str_contains($why, 'could not be read'), $why);
		}
	else
		{
		$check('GD is loaded (the logo\'s copy needs it, as C4\'s redrawing does)', false);
		}

	// The top bar, with and without a logo (the real layout; $le from the layout checks above).
	$withLogo = static function (?array $logo) use ($le): string
		{
		$le->share('siteLogo', static fn (): ?array => $logo);

		return $le->render('zqpage');
		};
	$html = $withLogo(['src' => 'look/logo/0123456789abcdef', 'width' => 300, 'height' => 80]);
	$check('layout with a logo: the picture before the site\'s name, from the install\'s folder, alt="" (the name follows), its size given',
		str_contains($html, '<a class="site-name navbar-brand" href="/sub/"><img class="site-logo" src="/sub/look/logo/0123456789abcdef" alt="" width="300" height="80">Site</a>'),
		substr((string) strstr($html, '<header'), 0, 400));
	$check('layout with a logo: the bar marked has-logo (print.css prints it)', str_contains($html, '<header class="site-bar navbar navbar-expand-md has-logo">'));
	$html = $withLogo(null);
	$check('layout without one: the name alone, no mark', str_contains($html, '<a class="site-name navbar-brand" href="/sub/">Site</a>')
		&& str_contains($html, '<header class="site-bar navbar navbar-expand-md">') && !str_contains($html, 'site-logo'));
	$le->share('siteLogo', static fn (): ?array => null);

	$printCss = (string) strstr((string) file_get_contents($dcss . 'print.css'), '@media print');
	$check('print.css: a printed page keeps the bar with a logo (the logo and the name), and leaves off the rest of it',
		preg_match('~\.site-bar\.has-logo\s*\{[^}]*display:\s*flex\s*!important~', $printCss) === 1
		&& preg_match('~\.site-bar\.has-logo > :not\(\.site-name\)\s*\{[^}]*display:\s*none\s*!important~', $printCss) === 1);
	$check('print.css: printed black on white in Dark too (M3 Part 6d): the print block\'s settings outweigh Dark\'s and a theme\'s blocks',
		preg_match('~html:root,\s*html:root\[data-bs-theme\],\s*html:root:not\(\[data-bs-theme="light"\]\)\s*\{[^}]*--bfm-ink-muted:\s*#333~', $printCss) === 1);
	$check('print.css: printed headings drop the heading bars by the bars\' own selectors (M3 Part 6d)',
		preg_match('~main\.boot > section > h2:first-child:not\(\.visually-hidden\),[^{]*\{[^}]*background:\s*#fff~', $printCss) === 1);


	// ------------------------------------------------------------ the "side" arrangement
	// LOOK Part 3: the menu down the left. The theme's one word picks the
	// sheet and the frame together; the frame itself, drawn by the real
	// layout for a person, a visitor and an Access page; the navy themes.
	echo "The side arrangement (LOOK Part 3)\n";

	$twrite('themes/zqside/theme.json', (string) json_encode(['name' => 'zqside', 'arrangement' => 'side'] + $good));
	$twrite('public/themes/zqside/css/colors.css', '/* side */');
	$sa = new ThemeAssets($troot, 'zqside', $coreVersion);
	$l  = $sa->lists()['styles'];
	$check('a side theme: arrange-side.css loads and arrange-top.css does not', in_array('themes/default/css/arrange-side.css', $l, true)
		&& !in_array('themes/default/css/arrange-top.css', $l, true), json_encode($l));
	$check('arrangement(): the active theme\'s; "top" for the default, for one that names none, and for a faulty one', $sa->arrangement() === 'side'
		&& (new ThemeAssets($troot, 'default', $coreVersion))->arrangement() === 'top' && (new ThemeAssets($troot, 'zqcolors', $coreVersion))->arrangement() === 'top'
		&& (new ThemeAssets($troot, 'nothere', $coreVersion))->arrangement() === 'top');

	$sideSheets = [];
	foreach ($real['manifest'] !== null ? ThemeAssets::shared($real['manifest'], 'side') : [] as $f)
		{
		$sideSheets[] = (string) file_get_contents($base . '/public/themes/default/' . $f);
		}
	$f = ThemeTokens::check($sideSheets, true);
	$check('the side arrangement on the standard colors sets every setting and reads', $f === [], implode(' | ', $f));
	$u = ModuleClasses::unstyled($sideSheets);
	$check('the side arrangement styles every class a module\'s page may use', $u === [], implode(', ', $u));

	foreach (['navy' => '#14284a', 'midnight' => '#0b1830', 'navy-blue' => '#16305f'] as $name => $menuBg)
		{
		$m   = ThemeManifest::load($base, $name, $coreVersion);
		$own = $m['manifest'] === null ? [] : array_map(static fn (string $f): string => (string) file_get_contents($base . '/public/themes/' . $name . '/' . $f), $m['manifest']->styles);
		$f   = ThemeTokens::check(array_merge($sideSheets, $own), true, count($sideSheets));
		$b   = ThemeTokens::blocks($own[0] ?? '');
		$check('the ' . $name . ' theme: colors only, menu at the left, the same settings in all three blocks, light and dark read', $m['manifest'] !== null
			&& $m['manifest']->arrangement === 'side' && $m['manifest']->dark && count($own) === 1 && !is_dir($base . '/themes/' . $name . '/templates')
			&& ($b['light']['--bfm-menu-bg'] ?? '') === $menuBg && array_keys($b['light']) === array_keys($b['dark']) && $b['dark'] === $b['device']
			&& $f === [], implode(' | ', array_merge($m['faults'], $f)));
		}

	// LOOK Part 6e: the Look tab's picture of each theme, the patch behind the logo, a page drawn in another theme.
	$odd = [];
	foreach (glob($base . '/themes/*', GLOB_ONLYDIR) ?: [] as $dir)
		{
		$name = basename($dir);
		$pic  = ThemeManifest::load($base, $name, $coreVersion)['manifest']?->picture;
		$size = $pic === null ? null : @getimagesize($base . '/public/themes/' . $name . '/' . $pic);

		if ($name === 'default' ? $pic !== null : ($size === null || $size === false || $size[0] !== 560 || $size[1] !== 350 || filesize($base . '/public/themes/' . $name . '/' . $pic) > 40960))
			{
			$odd[] = $name;
			}
		}
	$check('each of the site\'s own themes brings a picture, 560 by 350, at most 40 KB; not the default, whose theme.json no missing picture may make faulty', $odd === [], implode(', ', $odd));
	$b = ThemeTokens::blocks((string) file_get_contents($base . '/public/themes/default/css/tokens.css'));
	$check('the patch behind a logo in "side" is white in Light and in Dark, whatever the header is', ($b['light']['--bfm-logo-bg'] ?? '') === '#ffffff' && ($b['dark']['--bfm-logo-bg'] ?? '') === '#ffffff'
		&& preg_match('~\.site-logo\s*\{[^}]*background: var\(--bfm-logo-bg\)~', (string) file_get_contents($base . '/public/themes/default/css/arrange-side.css')) === 1);
	$da = new ThemeAssets($base, 'navy', $coreVersion);
	$was = [$da->arrangement(), $da->plain()];
	$da->drawIn('default');
	$dr = new ThemeResolver($croot ?? $base, 'navy');
	$dr->useDefault();
	$check('a page drawn in another theme than the one in use: its sheets, its arrangement, without the site\'s own colors, core\'s templates', $was === ['side', false]
		&& $da->arrangement() === 'top' && $da->plain() && array_filter($da->lists()['styles'], static fn (string $s): bool => str_contains($s, 'navy')) === [] && $dr->activeTheme() === 'default');
	$check('a module\'s site page: its first title taken off as plain words; none when it begins with anything else', bfm_split_title("\n<h1 class=\"x\">Marks &amp; <em>hours</em></h1>\n<p>A</p><h1>B</h1>") === ['words' => 'Marks & hours', 'rest' => "\n<p>A</p><h1>B</h1>"]
		&& bfm_split_title('<p>A</p><h1>B</h1>') === null && bfm_split_title('<h1> </h1>') === null && bfm_split_title(null) === null);

	// Blue Fusion (LOOK Part 6b): colors and shapes, a theme's own settings, and how it starts.
	$m   = ThemeManifest::load($base, 'blue-fusion', $coreVersion);
	$own = $m['manifest'] === null ? [] : array_map(static fn (string $f): string => (string) file_get_contents($base . '/public/themes/blue-fusion/' . $f), $m['manifest']->styles);
	$f   = ThemeTokens::check(array_merge($sideSheets, $own), true, count($sideSheets));
	$b   = ThemeTokens::blocks($own[0] ?? '');
	$check('the blue-fusion theme: no templates or scripts, menu at the left, starts dark, the same settings in all three blocks, light and dark read', $m['manifest'] !== null
		&& $m['manifest']->arrangement === 'side' && $m['manifest']->starts === 'dark' && $m['manifest']->scripts === [] && !is_dir($base . '/themes/blue-fusion/templates')
		&& array_keys($b['light']) === array_keys($b['dark']) && $b['dark'] === $b['device'] && $f === [], implode(' | ', array_merge($m['faults'], $f)));
	$check('the blue-fusion theme: no color outside its settings, and none of its own names but shades and own-', array_merge(...array_map([ThemeTokens::class, 'strayColors'], $own)) === []
		&& array_filter(array_diff(array_keys($b['light']), ThemeTokens::COLORS), static fn (string $n): bool => preg_match('/\A--bfm-(?:own-[a-z-]+(?:-[2-9])?|[a-z-]+-[2-9])\z/', $n) !== 1) === []);
	// OpenSchoolhouse's six styles (LOOK Part 6d): each its own colors, shapes and lettering.
	$six = ['osh-storybook' => 'Storybook', 'osh-launch-day' => 'Launch Day', 'osh-notebook' => 'Notebook', 'osh-patchwork' => 'Patchwork', 'osh-marker' => 'Marker', 'osh-library' => 'Library'];
	foreach ($six as $name => $title)
		{
		$m    = ThemeManifest::load($base, $name, $coreVersion);
		$pubd = $base . '/public/themes/' . $name;
		$own  = $m['manifest'] === null ? [] : array_map(static fn (string $f): string => (string) file_get_contents($pubd . '/' . $f), $m['manifest']->styles);
		$f    = ThemeTokens::check(array_merge($sideSheets, $own), true, count($sideSheets));
		$b    = ThemeTokens::blocks($own[0] ?? '');
		$check('the ' . $name . ' theme: no templates or scripts, menu at the left, its four colors named, the same settings in all three blocks, no stray color, light and dark read', $m['manifest'] !== null
			&& $m['manifest']->title === 'OpenSchoolhouse: ' . $title && $m['manifest']->arrangement === 'side' && $m['manifest']->colors !== null && $m['manifest']->scripts === []
			&& !is_dir($base . '/themes/' . $name . '/templates') && array_keys($b['light']) === array_keys($b['dark']) && $b['dark'] === $b['device']
			&& array_merge(...array_map([ThemeTokens::class, 'strayColors'], $own)) === [] && $f === [], implode(' | ', array_merge($m['faults'], $f)));
		preg_match_all('~url\("([^"]+)"\)~', $own[1] ?? '', $fonts);
		$gone = array_filter($fonts[1], static fn (string $u): bool => !str_starts_with($u, '../vendor/') || !is_file($pubd . '/css/' . $u));
		$check('the ' . $name . ' theme: its lettering is beside it, with its licence, and it loads nothing else', count($fonts[1]) >= 2 && $gone === [] && count(glob($pubd . '/vendor/*/OFL.txt') ?: []) === 1
			&& count(glob($pubd . '/vendor/*/*.woff2') ?: []) === count($fonts[1]), implode(', ', $gone));
		}

	$op = static fn (string ...$names): array => array_map(static fn (array $p): string => substr($p[0], 6) . ' on ' . substr($p[1], 6), ThemeTokens::ownPairs($names));
	$check('own settings: another shade of a background is held to all that is read on it', in_array('ink-muted on surface-2', $op('--bfm-surface-2'), true)
		&& in_array('accent-ink on accent-3', $op('--bfm-accent-3'), true) && $op('--bfm-space-2', '--bfm-line-2') === []);
	$check('own settings: own-<name>-ink makes <name> a background, each of its words read on each of its shades', $op('--bfm-own-lit', '--bfm-own-lit-2', '--bfm-own-lit-ink', '--bfm-own-lit-muted', '--bfm-own-glow')
		=== ['own-lit-ink on own-lit', 'own-lit-ink on own-lit-2', 'own-lit-muted on own-lit', 'own-lit-muted on own-lit-2']);
	$sideCase = static fn (string $css): string => implode(' | ', ThemeTokens::check(array_merge($sideSheets, [$css]), true, count($sideSheets)));
	$both     = static fn (string $set): string => ':root{' . $set . '}:root[data-bs-theme="dark"]{' . $set . '}@media (prefers-color-scheme: dark){:root:not([data-bs-theme="light"]){' . $set . '}}';
	$check('own settings refused: a gradient\'s other end its words cannot be read on', str_contains($sideCase($both('--bfm-surface-2:#7a7a7a;')), '--bfm-ink-muted ') && str_contains($sideCase($both('--bfm-surface-2:#7a7a7a;')), ' on --bfm-surface-2 #7a7a7a (light)'));
	$check('own settings refused: words of its own too faint; the same with ink that reads passes', str_contains($sideCase($both('--bfm-own-lit:#1b5fcd;--bfm-own-lit-ink:#6f9be0;')), '--bfm-own-lit-ink #6f9be0 on --bfm-own-lit')
		&& $sideCase($both('--bfm-own-lit:#1b5fcd;--bfm-own-lit-ink:#ffffff;')) === '', $sideCase($both('--bfm-own-lit:#1b5fcd;--bfm-own-lit-ink:#ffffff;')));
	$check('own settings refused: a color set in light only, one that differs in the device block, and one that is not plain',
		str_contains($sideCase(':root{--bfm-own-glow:#ffffff80;}'), '--bfm-own-glow is set in the theme\'s own light block (:root) but not in its dark block')
		&& str_contains($sideCase(':root{--bfm-own-glow:#fff;}:root[data-bs-theme="dark"]{--bfm-own-glow:#fff;}'), '--bfm-own-glow is #fff in the dark block and not set in the device block')
		&& str_contains($sideCase(':root{--bfm-own-glow:#fff;}:root[data-bs-theme="dark"]{--bfm-own-glow:rgb(1,2,3);}@media (prefers-color-scheme: dark){:root:not([data-bs-theme="light"]){--bfm-own-glow:rgb(1,2,3);}}'), '--bfm-own-glow (dark) is rgb(1,2,3): a color is written'));
	$check('startLook(): the active theme\'s; none for the default, for one that says nothing, and for a faulty one', (new ThemeAssets($base, 'blue-fusion', $coreVersion))->startLook() === 'dark'
		&& (new ThemeAssets($base, 'navy', $coreVersion))->startLook() === null && (new ThemeAssets($base, 'default', $coreVersion))->startLook() === null
		&& (new ThemeAssets($base, 'nothere', $coreVersion))->startLook() === null);

	$tcase('a menu link too faint on the page you are on (LOOK Part 3)', ':root{--bfm-menu-link:#6f86ab}', '--bfm-menu-link #6f86ab on --bfm-menu-here');
	$tcase('a count that cannot be read', ':root{--bfm-count-ink:#ffffff}', '--bfm-count-ink #ffffff on --bfm-count-bg');

	// The frame, from the real templates.
	$se = new Engine(new ThemeResolver($base, 'navy'), new Compiler(), $troot . '/cache');
	$se->setFormSecretSource(static fn (): string => 'S', static fn (): ?string => null);
	$se->setIconSprite('/sub/icons.svg');
	$who = (object) ['look' => 'dark', 'displayName' => 'Ana <b>'];
	$side = ['opened' => [['id' => 7, 'name' => 'Seven', 'color' => 'teal'], ['id' => 8, 'name' => 'Eight & <i>', 'color' => null]], 'projects' => 14, 'folds' => [], 'hidden' => false,
		'next' => ['id' => 31, 'projectId' => 7, 'title' => 'Test <it>', 'projectName' => 'Seven & up', 'today' => '2026-12-31', 'due' => ['day' => '2027-01-01', 'time' => '15:00', 'moment' => 0, 'overdue' => false]]];
	// Which of the menu's folds are open, in their order.
	$open = static function (string $h): string
		{
		preg_match_all('~<details[^>]*data-fold="(\w+)"[^>]*\bopen\b~', (string) preg_replace('~ data-fold-start="\w+"~', '', $h), $m);

		return implode(' ', $m[1]);
		};
	$set = static function (array $over) use ($se, $shared, $who, $side): void
		{
		foreach ($over + ['currentUser' => $who, 'arrangement' => 'side', 'notifyCount' => 3, 'pageName' => 'project', 'canRoles' => true, 'canPeople' => true,
			'canSettings' => true, 'canLook' => true, 'canModules' => false, 'canModuleSettings' => false, 'canUpdates' => false, 'canLog' => false,
			'searchBox' => ['project' => ['id' => 7, 'name' => 'Seven']],
			'sideMenu' => $side] + $shared as $k => $v)
			{
			$se->share($k, static fn () => $v);
			}
		};
	$words = static fn (string $h): string => trim((string) preg_replace('~\s+~', ' ', html_entity_decode(strip_tags($h))));
	$menu  = static fn (string $h): string => (string) strstr((string) strstr($h, '<nav class="side-menu"'), '</nav>', true);
	$draw  = static fn (string $tpl, array $data = []): string => $se->render($tpl, $data);

	$set([]);
	$html = $draw('title', ['titleIcon' => 'bell', 'titleWords' => 'A & B']);
	$check('title: beside a tile in "side", with nothing above it unless given', str_contains($html, '<header class="page-title">') && str_contains($html, '#bell')
		&& str_contains($html, 'A &amp; B</span></h1>') && !str_contains($html, 'class="path"'), $html);
	// The numbers beside a title (LOOK Part 5).
	$check('numbers: a 0 is left out, and none for someone who may not see the items', bfm_title_numbers(null, '/p') === []
		&& bfm_title_numbers(['overdue' => 0, 'week' => 0, 'done' => 0, 'total' => 9], '/p') === []
		&& array_column(bfm_title_numbers(['overdue' => 1, 'week' => 0, 'done' => 2, 'total' => 9], '/p'), 'words') === ['1 overdue', '2 of 9 done']);
	$html = $draw('title', ['titleIcon' => 'bell', 'titleWords' => 'A', 'titleNumbers' => bfm_title_numbers(['overdue' => 1, 'week' => 3, 'done' => 0, 'total' => 0], null, '#due-today')]);
	$check('numbers: each a link to its heading on the Projects page', $words($html) === 'A 1 overdue 3 due this week' && str_contains($html, 'title-number-late" href="#due-overdue"')
		&& str_contains($html, 'href="#due-today"'), $html);
	$headOf = ['head' => ['id' => 7, 'name' => 'Seven', 'path' => 'Seven', 'color' => null, 'archived' => false, 'kind' => null, 'kindLabel' => null, 'can' => ['members.view' => false, 'project.edit' => false], 'tabs' => []], 'tab' => 'overview'];
	$asked  = 0;
	$count  = static function (int $id) use (&$asked): array
		{
		$asked++;

		return ['overdue' => $id, 'week' => 0, 'done' => 4, 'total' => 9];
		};
	$se->share('projectNumbers', static fn (): \Closure => $count);
	$se->setPluginSource(static fn (): string => '');
	$html = $draw('projects/head', $headOf);
	$check('numbers: beside a project\'s name, to its item list', $asked === 1 && str_contains($html, 'href="/sub/projects/7?due=overdue&amp;sort=due#items">7 overdue</a>')
		&& str_contains($html, 'href="/sub/projects/7?finished=1#items">4 of 9 done</a>'), $html);
	$set(['arrangement' => 'top']);
	$html = $draw('projects/head', $headOf);
	$check('numbers: in "top" none are drawn and nothing is counted', $asked === 1 && !str_contains($html, 'title-') && str_contains($html, '<h1>'), $html);
	$set([]);

	$html = $draw('errors/error', ['status' => 404, 'reason' => 'Not Found', 'message' => 'm', 'reference' => '', 'detail' => []]);
	$nav  = $menu($html);
	$check('frame: the side header and menu in place of the top bar; the page inside #page', str_contains($html, '<body class="arranged-side has-menu">')
		&& !str_contains($html, 'navbar') && str_contains($html, 'js/switcher.js') && str_contains($html, 'js/menu.js')
		&& strpos($html, 'id="page"') < strpos($html, '<main') && str_contains($html, 'href="#page"') && str_contains($html, 'data-bs-theme="dark"'));
	$check('menu: Find; Work: {Projects} with the ones opened last in their order, Notifications; Site: Access with its pages, Help; what is next due; the person, Log out',
		preg_match('~\A\S*Find \S+ Work (\S+) ?14 in all Opened last Seven Eight & <i> Notifications ?3 unread Site Access ?12 pages Access pages People and access .* Help'
		. ' Next due: tomorrow, 3:00 PM Test <it> Seven & up AB Ana <b> ?Your account Log out\z~', $words($nav)) === 1, $words($nav));
	$check('menu: folds: Projects and both parts open, Access shut, each saying how it starts', $open($nav) === 'work projects site'
		&& substr_count($nav, 'data-fold-start="open"') === 3 && str_contains($nav, 'data-fold="access" data-fold-start="shut"'), $open($nav));
	$check('menu: the count beside Access is how many of its pages are listed', bfm_access_count(true, true, true, true, false, false, false, false) === substr_count($nav, 'class="nav-link'), (string) substr_count($nav, 'class="nav-link'));
	$check('menu: names escaped, colors by name, the one you are in marked', str_contains($nav, 'Eight &amp; &lt;i&gt;') && str_contains($nav, 'pcolor pcolor-teal')
		&& substr_count($nav, 'aria-current') === 1 && str_contains($nav, 'href="/sub/projects/7" aria-current=page') && substr_count($nav, 'side-on') === 1, $nav);
	$check('menu: what is next due leads to its item, its words escaped', str_contains($nav, 'href="/sub/projects/7/items/31">Test &lt;it&gt;</a>') && str_contains($nav, 'Seven &amp; up'));
	$check('frame: the count on the Menu button, in the header and in the menu, the name escaped, the search box searching the project, the tour\'s two marks, Log out a form with its secret',
		substr_count($html, 'data-notify-count') === 3 && str_contains($html, 'Ana &lt;b&gt;') && str_contains($html, '<input type="hidden" name="project" value="7">')
		&& str_contains($nav, 'data-tour="top-access"') && str_contains($nav, 'data-tour="help-link"')
		&& preg_match('~<form method="post" action="/sub/logout"[^>]*>\s*<input type="hidden" name="_csrf" value="S">~', $nav) === 1);

	$set(['pageName' => 'files']);
	$check('menu: on a page inside a project it is marked as where you are, not as this page', str_contains($menu($draw('errors/error', ['status' => 1, 'reason' => '', 'message' => '', 'reference' => '', 'detail' => []])),
		'href="/sub/projects/7" aria-current=true'));
	$set(['sideMenu' => ['folds' => ['work' => false, 'projects' => false, 'access' => true]] + $side]);
	$check('menu: what the person folded or opened is drawn so', $open($menu($draw('errors/error', ['status' => 1, 'reason' => '', 'message' => '', 'reference' => '', 'detail' => []]))) === 'site access');
	$set(['actingFor' => ['name' => 'Pip']]);
	$check('menu: next due names the person acted for', str_contains($words($menu($draw('errors/error', ['status' => 1, 'reason' => '', 'message' => '', 'reference' => '', 'detail' => []]))), 'Next due for Pip: tomorrow'));
	$check('next due in words: the day, the time if it has one, the year if not this one', bfm_due_soon(['day' => '2026-12-31', 'time' => null], '2026-12-31') === 'today'
		&& bfm_due_soon(['day' => '2027-01-02', 'time' => null], '2026-12-31') === 'Sat Jan 2, 2027' && bfm_due_soon(['day' => '2026-12-09', 'time' => '09:05'], '2026-12-01') === 'Wed Dec 9, 9:05 AM');
	$check('initials: the first word\'s and the last\'s', array_map('bfm_initials', ['Danny Carlton', 'pip', 'Mary Ann O\'Neil', "\u{E9}va  (Eva) Sz\u{E9}p", 'Jean-Luc', '3M', ' - ']) === ['DC', 'P', 'MO', "\u{C9}S", 'JL', '3', ''],
		implode('|', array_map('bfm_initials', ['Danny Carlton', 'pip', 'Mary Ann O\'Neil', "\u{E9}va  (Eva) Sz\u{E9}p", 'Jean-Luc', '3M', ' - '])));
	$set(['sideMenu' => ['opened' => [], 'hidden' => true], 'pageName' => 'home', 'searchBox' => ['project' => null]]);
	$html = $draw('errors/error', ['status' => 1, 'reason' => '', 'message' => '', 'reference' => '', 'detail' => []]);
	$check('menu hidden by the person: the page is drawn so, the button says Show menu', str_contains($html, '<body class="arranged-side has-menu menu-hidden">')
		&& preg_match('~data-menu-switch[^>]*aria-expanded="false">Show menu</button>~', $html) === 1);
	$check('menu: nothing opened yet, nothing due, a part that could not be read: no list, no box, no count', !str_contains($html, 'Opened last') && !str_contains($html, 'side-next')
		&& !str_contains($html, ' in all') && str_contains($menu($html), 'href="/sub/projects" aria-current=page'));

	$set(['currentUser' => null, 'sideMenu' => null, 'searchBox' => null, 'notifyCount' => 0]);
	$html = $draw('errors/error', ['status' => 1, 'reason' => '', 'message' => '', 'reference' => '', 'detail' => []]);
	$check('frame for a visitor: the name, Help and Log in; no menu, no script of it', str_contains($html, '<body class="arranged-side">') && str_contains($html, 'href="/sub/login">Log in</a>')
		&& !str_contains($html, 'side-menu') && !str_contains($html, 'menu.js') && !str_contains($html, 'skip-link'));

	// How a page starts (LOOK Part 6b): what the person chose; else as the theme does.
	$tagOf = static function (?object $user, ?string $start) use ($set, $draw): string
		{
		$set(['currentUser' => $user, 'startLook' => $start]);
		preg_match('~<html[^>]*>~', $draw('errors/error', ['status' => 1, 'reason' => '', 'message' => '', 'reference' => '', 'detail' => []]), $m);

		return substr($m[0] ?? '', strlen('<html lang="en"'), -1);
		};
	$chose = static fn (?string $look): object => (object) ['look' => $look, 'displayName' => 'Ana'];
	$check('start: someone who has not chosen, and a visitor, get how the theme starts', $tagOf($chose(null), 'dark') === ' data-bs-theme="dark"' && $tagOf(null, 'dark') === ' data-bs-theme="dark"'
		&& $tagOf($chose(null), null) === '' && $tagOf(null, null) === '');
	$check('start: a choice wins, Same as my device too', $tagOf($chose('light'), 'dark') === ' data-bs-theme="light"' && $tagOf($chose('device'), 'dark') === ''
		&& $tagOf($chose('dark'), null) === ' data-bs-theme="dark"');

	$set(['actingFor' => ['name' => 'Pip']]);
	$html = $draw('errors/error', ['status' => 1, 'reason' => '', 'message' => '', 'reference' => '', 'detail' => []]);
	$check('frame: the "Acting for" banner is on the page', strpos($html, 'acting-banner') > strpos($html, 'id="page"') && str_contains($html, 'Acting for <strong>Pip</strong>'));

	// An Access page: its groups are in the site's menu, its name is the title.
	$set([]);
	$twrite('themes/zqacc/templates/zqacc.tpl', "@extends('layout')\n@section('content')\n<main class=\"boot account\">\n@include('admin/title')\n<div class=\"access-cols\">\n@include('admin/nav')\n</div>\n</main>\n@endsection");
	foreach (['layout', 'frame-side', 'side-menu', 'title', 'admin/title', 'admin/nav', 'admin/groups'] as $t)
		{
		$twrite('core/templates/' . $t . '.tpl', (string) file_get_contents($base . '/core/templates/' . $t . '.tpl'));
		}
	$se   = new Engine(new ThemeResolver($troot, 'zqacc'), new Compiler(), $troot . '/cache');
	$se->setFormSecretSource(static fn (): string => 'S', static fn (): ?string => null);
	$se->setIconSprite('/sub/icons.svg');
	$acc = static function (string $arrangement) use ($se, $shared, $who): string
		{
		foreach (['currentUser' => $who, 'arrangement' => $arrangement, 'pageName' => 'admin.roles', 'canRoles' => true, 'canPeople' => true, 'canSettings' => false, 'canLook' => false,
			'canModules' => false, 'canModuleSettings' => false, 'canUpdates' => false, 'canLog' => true, 'searchBox' => ['project' => null],
			'sideMenu' => $arrangement === 'side' ? ['opened' => [['id' => 7, 'name' => 'Seven', 'color' => null]], 'hidden' => false] : null] + $shared as $k => $v)
			{
			$se->share($k, static fn () => $v);
			}

		return $se->render('zqacc', ['tab' => 'roles']);
		};
	$html = $acc('side');
	$nav  = $menu($html);
	$check('an Access page in "side": its groups folded out under Access in the site\'s menu, {Projects} folded, the page\'s own marked', $open($nav) === 'work site access'
		&& str_contains($nav, 'People and access') && str_contains($nav, 'Site log') && str_contains($nav, 'data-fold="projects" data-fold-start="shut"')
		&& substr_count($nav, 'aria-current=page') === 1 && substr_count($nav, 'aria-current=true') === 1 && substr_count($nav, 'side-on') === 1
		&& !str_contains((string) strstr($html, '<main'), 'access-menu'), $words($nav));
	$check('menu: the line that finds a project is on an Access page too, and leads to the list without a script', preg_match('~<div class="switcher"><a href="/sub/projects" data-switcher-url="/sub/projects/switcher" data-switcher-all="All [^"]+" data-switcher-find="Find [^"]+ by name">~', $nav) === 1, $nav);
	$check('an Access page in "side": its own name as the title, Access above it', $words((string) strstr((string) strstr($html, '<header class="page-title">'), '</header>', true)) === 'Access › Roles and Limits Roles and Limits',
		$words((string) strstr($html, '<main')));
	$html = $acc('top');
	$check('the same page in "top": Access as the title and its own menu, as before', str_contains($html, '<h1>Access</h1>') && str_contains($html, '<nav class="access-menu" aria-label="Access">')
		&& str_contains($html, '<span class="access-menu-here">Roles and Limits</span>') && str_contains($html, 'switcher.js') && !str_contains($html, 'page-title') && str_contains($html, "<body>\n"));

	// Lists and boxes: one markup, its parts named; "side" adds only the words and icons "top" has no place for.
	echo "Lists and boxes (LOOK Part 4)\n";

	$se = new Engine(new ThemeResolver($base, 'default'), new Compiler(), $troot . '/cache');
	$se->setFormSecretSource(static fn (): string => 'S', static fn (): ?string => null);
	$se->setIconSprite('/sub/icons.svg');
	$row = ['id' => 1, 'parentId' => null, 'level' => 1, 'depth' => 0, 'title' => 'One & only', 'pathText' => '', 'levelName' => 'Task', 'done' => false, 'dueText' => 'Sat Dec 26',
		'overdue' => true, 'moment' => 1, 'priority' => 1, 'names' => 'Ana', 'lost' => false, 'countText' => '0 of 1', 'folded' => false, 'shownDepth' => 0, 'hasChildren' => false,
		'first' => true, 'last' => true, 'canDone' => false, 'canStep' => false, 'canAdd' => false, 'childName' => null, 'order' => 10, 'commentsText' => null, 'newCount' => 0, 'tags' => []];
	$list = ['projectId' => 7, 'rows' => [$row, ['id' => 2, 'title' => 'Two', 'done' => true, 'overdue' => false, 'dueText' => 'Sun Dec 27', 'priority' => 2, 'countText' => null] + $row],
		'total' => 2, 'can' => ['add' => false, 'any' => false, 'purge' => false, 'workable' => true], 'topName' => 'Task', 'topPlural' => 'Tasks',
		'view' => ['mine' => false, 'lost' => false, 'finished' => true, 'sort' => 'hand', 'levels' => '', 'tag' => null, 'due' => null], 'viewQuery' => '', 'flat' => false, 'tagFilter' => null, 'tagName' => null,
		'folding' => false, 'tally' => ['mine' => 0, 'lost' => 0, 'done' => 1], 'links' => array_fill_keys(['mine', 'lost', 'finished', 'sort', 'levels', 'clear'], '/x')];
	$file = ['id' => 3, 'name' => 'a.pdf', 'show' => 'download', 'pending' => false, 'mayOriginal' => false, 'hasOriginal' => false, 'thumbW' => null, 'thumbH' => null, 'kindText' => 'PDF',
		'sizeWords' => '1 KB', 'byText' => 'Ana', 'addedText' => 'Dec 30, 2026', 'tags' => [], 'can' => ['link' => false]];
	$both = [];
	foreach (['top', 'side'] as $arr)
		{
		foreach (['arrangement' => $arr] + $shared as $k => $v)
			{
			$se->share($k, static fn () => $v);
			}
		$both[$arr] = [$se->render('projects/items', ['items' => $list, 'binNotice' => false]), $se->render('files/list', ['fileList' => [$file], 'fileProject' => 7])];
		}
	$check('an item\'s row in "top" reads as one line, as before', str_contains($words($both['top'][0]), 'One & only (Task) High Overdue, Sat Dec 26 Ana 0 of 1 ✓ Two (Task, done) Due Sun Dec 27 Ana'), $words($both['top'][0]));
	$check('in "side" the same words, and Done in words for the finished one, kept from screen readers', str_replace('(Task, done) Done Due', '(Task, done) Due', $words($both['side'][0])) === $words($both['top'][0])
		&& substr_count($both['side'][0], 'row-label" aria-hidden="true">Done</span>') === 1, $words($both['side'][0]));
	$check('a row\'s parts are named for the arrangement to place: priority, who, late, the word before a date, the date',
		array_filter(['row-prio', 'row-who', 'row-late', 'row-word', 'row-date'], static fn (string $c): bool => !str_contains($both['top'][0], $c)) === []);
	$check('a file\'s row: the same words in both, an icon in "side" only', $words($both['side'][1]) === $words($both['top'][1]) && $words($both['top'][1]) === 'a.pdf PDF, 1 KB · Ana, Dec 30, 2026 Details'
		&& str_contains($both['side'][1], '#file-earmark') && !str_contains($both['top'][1], '<svg'), $words($both['top'][1]));

	// Every box a page opens for "side" it closes, and a page of boxes says so on its main.
	$bad = [];
	foreach (['projects/index', 'projects/show', 'items/show', 'discussions/show'] as $t)
		{
		$text  = (string) file_get_contents($base . '/core/templates/' . $t . '.tpl');
		$if    = "@if \(\(\\\$arrangement \?\? 'top'\) === 'side'\)";
		$opens = preg_match_all('~<(?:div|section) class="box[^"]*">\s*@endif~', $text);
		$ends  = preg_match_all('~' . $if . '\s*</(?:div|section)>~', $text);
		if ($opens === 0 || $opens !== $ends || preg_match('~<main class="[^"]*\bboxes"~', $text) !== 1)
			{
			$bad[] = "{$t}: {$opens} opened, {$ends} closed";
			}
		}
	$check('each page made of boxes closes every box it opens', $bad === [], implode('; ', $bad));

	// ------------------------------------------------------------ the accent color
	// M3 Part 6c (Q8 A): the color typed, the stylesheet made from it on
	// the default theme (light, dark and the device block, read back by the
	// theme check), each refusal, and where pages load it. Saving, the
	// stylesheet's address and its headers against the database:
	// devstatus/scripts/m3p6c-accent.php through Apache.
	echo "The accent color (M3 Part 6c)\n";

	$typed = ['#1557C2' => '#1557c2', '1557c2' => '#1557c2', ' #15c ' => '#1155cc', 'ABC' => '#aabbcc'];
	$wrong = array_filter($typed, static fn (string $want, string $in): bool => AccentStyle::normalize($in) !== $want, ARRAY_FILTER_USE_BOTH);
	$check('a color typed: #rrggbb, without the #, capitals and #rgb all read', $wrong === [], json_encode($wrong));
	$notColors = ['', '#', '#12345', '#1234567', '#12345g', 'blue', 'rgb(1,2,3)', '#1557c2;}body{', 'var(--x)', '#1557c2ff'];
	$read = array_filter($notColors, static fn (string $b): bool => AccentStyle::normalize($b) !== null);
	$check('a color typed: anything else is not a color (' . count($notColors) . ' kinds)', $read === [], json_encode(array_values($read)));
	$check('the setting: #rrggbb only; anything else stored means none', SiteAccent::parse('#1557c2') === '#1557c2'
		&& SiteAccent::parse('#1557C2') === null && SiteAccent::parse('1557c2') === null && SiteAccent::parse("#1557c2\n") === null
		&& SiteAccent::parse('#fff') === null && SiteAccent::parse(null) === null);

	$defLists  = (new ThemeAssets($base, 'default', $coreVersion))->lists();
	$defSheets = array_map(static fn (string $p): string => (string) file_get_contents($base . '/public/' . $p), $defLists['styles']);
	$std = AccentStyle::build('#1557c2', $defSheets, true);
	$blk = ThemeTokens::blocks($std['css']);
	$check('the standard blue: accepted on the default theme', $std['faults'] === [], implode(' | ', $std['faults']));
	$check('its stylesheet: the light block sets the color on buttons, links, the focus outline and the bar',
		($blk['light']['--bfm-accent'] ?? '') === '#1557c2' && ($blk['light']['--bfm-link'] ?? '') === '#1557c2'
		&& ($blk['light']['--bfm-focus'] ?? '') === '#1557c2' && ($blk['light']['--bfm-bar-bg'] ?? '') === '#1557c2'
		&& ($blk['light']['--bfm-accent-ink'] ?? '') === '#ffffff', json_encode($blk['light']));
	$check('its stylesheet: the dark block and the device block hold the same values, all of them colors',
		$blk['dark'] !== [] && $blk['dark'] === $blk['device']
		&& array_filter($blk['dark'], static fn (string $v): bool => ThemeTokens::rgba($v) === null) === [], json_encode($blk['dark']));
	$check('its stylesheet: in dark, a lighter shade for links and a darker one for the bar',
		ThemeTokens::ratio(ThemeTokens::rgba($blk['dark']['--bfm-link']), [0, 0, 0, 1.0]) > ThemeTokens::ratio(ThemeTokens::rgba('#1557c2'), [0, 0, 0, 1.0])
		&& ThemeTokens::ratio(ThemeTokens::rgba($blk['dark']['--bfm-bar-bg']), [0, 0, 0, 1.0]) < ThemeTokens::ratio(ThemeTokens::rgba('#1557c2'), [0, 0, 0, 1.0]),
		json_encode([$blk['dark']['--bfm-link'], $blk['dark']['--bfm-bar-bg']]));
	$check('its stylesheet: only settings, no other rule, nothing the theme check refuses',
		preg_match_all('~\{~', $std['css']) === 4 && ThemeTokens::check(array_merge($defSheets, [$std['css']]), true) === ThemeTokens::check($defSheets, true)
		&& ThemeTokens::strayColors($std['css']) === [], $std['css']);
	$check('its stylesheet: the same color gives the same bytes', AccentStyle::build('#1557C2', $defSheets, true)['css'] === $std['css']);

	// Colors across the wheel that read in light: each accepted, its dark
	// values passing the theme's own check (built() already runs it).
	$sample = ['#c0392b', '#8e44ad', '#0b6e4f', '#000000', '#0000ff', '#a0410d', '#1d4f91', '#6f42c1', '#7a5c00', '#b0006b'];
	$noGood = [];
	foreach ($sample as $col)
		{
		$b = AccentStyle::build($col, $defSheets, true);
		if ($b['faults'] !== [] || $b['css'] === '')
			{
			$noGood[$col] = $b['faults'];
			}
		}
	$check('ten colors across the wheel, dark enough for light: each accepted, light and dark readable', $noGood === [], json_encode($noGood));

	$yellow = AccentStyle::build('#ffcc00', $defSheets, true);
	$check('too light (#ffcc00): refused, naming the theme\'s page color and the figure, nothing made',
		count($yellow['faults']) === 1 && str_contains($yellow['faults'][0], '#ffcc00 is too light to read as link text')
		&& str_contains($yellow['faults'][0], '(#ebf0f7): 1.32 to 1') && str_contains($yellow['faults'][0], 'Choose a darker color') && $yellow['css'] === '',
		implode(' | ', $yellow['faults']));
	$near = AccentStyle::build('#2e7d32', $defSheets, true);
	$check('just short (#2e7d32, 4.47 to 1 on the page): refused, not rounded up', $near['faults'] !== [] && str_contains($near['faults'][0], '4.47 to 1'), implode(' | ', $near['faults']));
	$gray = AccentStyle::build('#777777', $defSheets, true);
	$check('a mid gray (#777777): refused twice, as link text and for words on its buttons',
		count($gray['faults']) === 2 && str_contains($gray['faults'][1], 'Words on buttons of #777777 cannot be read'), implode(' | ', $gray['faults']));
	$check('not a color: refused', AccentStyle::build('blue', $defSheets, true)['faults'] !== [] && AccentStyle::build('blue', $defSheets, true)['css'] === '');
	$midDark = ':root[data-bs-theme="dark"] { --bfm-bg: #777777; --bfm-surface: #777777; --bfm-surface-sunk: #777777; }'
		. ' @media (prefers-color-scheme: dark) { :root:not([data-bs-theme="light"]) { --bfm-bg: #777777; --bfm-surface: #777777; --bfm-surface-sunk: #777777; } }';
	$noShade = AccentStyle::build('#1557c2', array_merge($defSheets, [$midDark]), true);
	$check('a theme whose dark page is mid gray: no lighter shade reads, refused for Dark',
		$noShade['faults'] !== [] && str_contains($noShade['faults'][0], 'No lighter shade of #1557c2'), implode(' | ', $noShade['faults']));
	$lightOnly = AccentStyle::build('#1557c2', $defSheets, false);
	$lb = ThemeTokens::blocks($lightOnly['css']);
	$check('a light-only theme: the light block alone', $lightOnly['faults'] === [] && $lb['light'] !== [] && $lb['dark'] === [] && $lb['device'] === []
		&& !str_contains($lightOnly['css'], 'prefers-color-scheme'));
	$zq = $base . '/tests/themes/zqcolors';
	if (is_file($zq . '/theme.json'))
		{
		$zm = json_decode((string) file_get_contents($zq . '/theme.json'), true);
		$zs = $defSheets;
		foreach ((array) ($zm['styles'] ?? []) as $p)
			{
			$zs[] = (string) @file_get_contents($zq . '/public/' . $p);
			}
		$zb = AccentStyle::build('#1557c2', $zs, (bool) ($zm['dark'] ?? false));
		$zLight = [];
		foreach ($zs as $css)
			{
			$zLight = array_merge($zLight, ThemeTokens::blocks($css)['light']);
			}
		$zPage = ThemeTokens::rgba($zLight['--bfm-bg']);
		$zTry  = ThemeTokens::ratio(ThemeTokens::rgba('#1557c2'), $zPage) >= 4.5 ? '#1557c2' : '#000000';
		$zb    = AccentStyle::build($zTry, $zs, (bool) ($zm['dark'] ?? false));
		$check('on the test theme: read against its own page colors, accepted with its stylesheet, the theme check unchanged',
			$zb['faults'] === [] && $zb['css'] !== '' && ThemeTokens::check(array_merge($zs, [$zb['css']]), (bool) ($zm['dark'] ?? false)) === ThemeTokens::check($zs, (bool) ($zm['dark'] ?? false)),
			$zTry . ' ' . implode(' | ', $zb['faults']));
		}

	$services = (string) file_get_contents($base . '/core/services.php');
	$check('pages load it last: added to the end of the stylesheet list, only for a bound account, never breaking a page',
		preg_match('~share\(\'themeStyles\'.*?SiteAccent::class\)->forPage\(\).*?\$styles\[\] = \$base \. \'/\' \. \$accent;~s', $services) === 1
		&& str_contains($services, 'catch (\\Throwable)'));
	$routesSrc = (string) file_get_contents($base . '/core/routes.php');
	$check('its address: /look/accent/{version}, outside the login (the login page loads it too)',
		str_contains($routesSrc, "\$r->get('/look/accent/{version:slug}', ['settings-look.php', 'look_accent'], 'look.accent');")
		&& strpos($routesSrc, '/look/accent/') < strpos($routesSrc, "'/account/look'"));

	// ------------------------------------------------------------ the four colors
	// LOOK Part 6c (LOOK-Q19 A): an Owner's four, and every other color worked
	// out of them. The figures pinned are own.js's, the sample page Danny chose
	// from (devstatus/scripts/look-p6-colors/). Saving and what pages load:
	// tests/c8-look.php.
	echo "The four colors (LOOK Part 6c)\n";

	$four = ['#ffd91f', '#236c16', '#1a6fa8', '#f7c8e0'];
	$check('four colors typed, by name or in order; one that is not a color, or a missing one, is none', FourColors::normalize(['header' => 'FFD91F', 'menu' => '#236c16', 'buttons' => ' 1a6fa8', 'highlight' => '#F7C8E0']) === $four
		&& FourColors::normalize($four) === $four && FourColors::normalize(['header' => '#ffd91f', 'menu' => 'green'] + $four) === null && FourColors::normalize(array_slice($four, 0, 3)) === null);
	$check('four colors in an address, and back; anything else is none', FourColors::code($four) === 'ffd91f-236c16-1a6fa8-f7c8e0' && FourColors::fromCode('ffd91f-236c16-1a6fa8-f7c8e0') === $four
		&& array_filter(['', 'own', 'ffd91f-236c16-1a6fa8', 'ffd91f-236c16-1a6fa8-f7c8e0-000000', 'FFD91F-236c16-1a6fa8-f7c8e0', "ffd91f-236c16-1a6fa8-f7c8e0\n"], static fn (string $c): bool => FourColors::fromCode($c) !== null) === []);
	$check('the setting: four of #rrggbb with one space between; anything else stored means none', SiteColors::parse(SiteColors::value($four)) === $four
		&& array_filter([null, '', '#ffd91f', '#ffd91f #236c16 #1a6fa8', '#ffd91f  #236c16 #1a6fa8 #f7c8e0', '#FFD91F #236c16 #1a6fa8 #f7c8e0', "#ffd91f #236c16 #1a6fa8 #f7c8e0\n"], static fn (?string $v): bool => SiteColors::parse($v) !== null) === []);

	$pins = [
		'Navy' => ['fe75dcbcdd21', '2a0a9a6b2c58'], 'Forest' => ['7727c69bf070', 'c00a6a007180'], 'Burgundy' => ['536fa715f3a2', '49a69e516441'],
		'Slate' => ['065200338e24', '50750d09b759'], 'Plum' => ['c49c1ff0b941', '0093e421d20d'], 'Teal' => ['df7715935107', '317ec28ac57d'],
		'Sunshine' => ['7cc5436e3782', '1201de65d809'], 'Blue sky' => ['0a7f46a97609', '73403068d96c'], 'Pumpkin' => ['253d03938578', '90c3f7aa8c0a'],
		'Lavender' => ['cb66623add73', '20af1f860abe'], 'Red barn' => ['962b2fdf292d', '8494c30f1046'], 'Seaside' => ['8181cfe864f2', 'be4c6a09c930'],
		];
	$ready = array_merge(...array_values(FourColors::READY));
	$off   = [];
	foreach ($ready as $name => $cs)
		{
		foreach ([false, true] as $i => $dk)
			{
			$o = FourColors::settings($cs, $dk);
			ksort($o, SORT_STRING);
			if (substr(hash('sha256', implode(';', array_map(static fn (string $k, string $v): string => $k . ':' . $v, array_keys($o), $o))), 0, 12) !== ($pins[$name][$i] ?? ''))
				{
				$off[] = $name . ($dk ? ' dark' : ' light');
				}
			}
		}
	$check('the arithmetic gives what the sample page gave, for each ready-made set, light and dark', count($ready) === 12 && $off === [], implode(', ', $off));

	// Hard cases: grays neither black nor white reads on, colors at full strength, the same color four times, black, white.
	$hard = [['#777777', '#808080', '#767676', '#7f7f7f'], ['#ff0000', '#00ff00', '#0000ff', '#ffff00'], ['#ffff00', '#ffffff', '#ffff00', '#ffffff'], ['#000000', '#000000', '#000000', '#000000'],
		['#ffffff', '#ffffff', '#ffffff', '#ffffff'], ['#00ffff', '#ff00ff', '#888888', '#101010']];
	$fourOn = [];
	foreach (array_merge(['blue-fusion', 'navy', 'midnight', 'navy-blue'], array_keys($six)) as $name)
		{
		$m      = ThemeManifest::load($base, $name, $coreVersion)['manifest'];
		$sheets = array_merge($sideSheets, array_map(static fn (string $f): string => (string) file_get_contents($base . '/public/themes/' . $name . '/' . $f), $m === null ? [] : $m->styles));
		$fourOn[$name] = [$sheets, $m->follows ?? [], $m?->paper, $m?->colors];
		$bad    = [];
		foreach (array_merge(array_values($ready), $hard, [$m->colors ?? FourColors::ofTheme($sheets)]) as $cs)
			{
			$x  = FourColors::build($cs, $sheets, true, $m->follows ?? [], $m?->paper);
			$xb = ThemeTokens::blocks($x['css']);
			if ($x['faults'] !== [] || $xb['dark'] !== $xb['device'] || array_keys($xb['light']) !== array_keys($xb['dark']) || preg_match_all('~\{~', $x['css']) !== 4)
				{
				$bad[] = implode(' ', $cs) . ': ' . ($x['faults'][0] ?? 'blocks differ');
				}
			}
		$check('on the ' . $name . ' theme: every ready-made set, the theme\'s own four and six hard ones can be read, light and dark', $m !== null && $bad === [], implode(' | ', array_slice($bad, 0, 4)));
		}

	[$bfSheets, $bfFollows] = $fourOn['blue-fusion'];
	[$nvSheets]             = $fourOn['navy'];
	$sun = FourColors::build($ready['Sunshine'], $nvSheets, true);
	$check('the four stay as chosen where they fill an area', $sun['light']['--bfm-bar-bg'] === '#ffd91f' && $sun['light']['--bfm-menu-bg'] === '#236c16' && $sun['light']['--bfm-accent'] === '#236c16'
		&& $sun['light']['--bfm-mark'] === '#ffd91f' && $sun['moved'] === [], json_encode([$sun['light']['--bfm-bar-bg'], $sun['moved']]));
	$gray = FourColors::build($hard[0], $nvSheets, true);
	$check('a header or menu in the middle grays is moved until its words read, and that is said', $gray['light']['--bfm-menu-bg'] !== '#808080' && count(array_filter($gray['moved'], static fn (string $m): bool => str_starts_with($m, 'The menu uses #')
		&& str_contains($m, 'than the color you chose (#808080)'))) === 1, implode(' | ', $gray['moved']));
	$check('what says good, late, a warning or a project\'s color is never among them', array_filter(array_keys($sun['light']), static fn (string $n): bool => preg_match('/\A--bfm-(ok|warn|bad|info|note|project)/', $n) === 1) === []);
	$check('the same colors give the same bytes; a light-only theme gets the light block alone', FourColors::build($ready['Sunshine'], $nvSheets, true)['css'] === $sun['css']
		&& !str_contains(FourColors::build($ready['Sunshine'], $nvSheets, false)['css'], 'data-bs-theme'));

	$bf   = FourColors::build($ready['Forest'], $bfSheets, true, $bfFollows);
	$own  = array_filter(array_keys(ThemeTokens::blocks($bfSheets[count($sideSheets)])['light']), static fn (string $n): bool => !in_array($n, ThemeTokens::COLORS, true));
	$kept = array_values(array_diff($own, array_keys($bf['light'])));
	$check('Blue Fusion: its header stands on the page, and its buttons\' color starts the header\'s box', FourColors::headerOnPage($bfSheets) && !FourColors::headerOnPage($nvSheets)
		&& $bf['light']['--bfm-bar-bg'] === $bf['light']['--bfm-bg'] && FourColors::ofTheme($bfSheets)[0] === FourColors::ofTheme($bfSheets)[2]);
	sort($kept);
	$check('Blue Fusion: every color of its own is worked out too, but for the two plain white lights', $kept === ['--bfm-own-gloss', '--bfm-own-gloss-hi'], implode(', ', $kept));
	$blue = array_filter(array_merge($bf['light'], $bf['dark']), static function (string $v): bool
		{
		[$r, $g, $b] = ThemeTokens::rgba(substr($v, 0, 7));

		return $b > max($r, $g) + 12;
		});
	$check('Blue Fusion in the Forest set: nothing blue is left, light or dark', $blue === [], json_encode($blue));
	$light = static fn (string $c): float => AccentStyle::hsl($c)[2];
	$check('a theme keeps its own depth in Dark: Blue Fusion\'s page as dark as it was, its boxes shaded the same way', abs($light($bf['dark']['--bfm-bg']) - $light('#070e1d')) < 0.02
		&& $light($bf['dark']['--bfm-surface-2']) < $light($bf['dark']['--bfm-surface']), json_encode([$bf['dark']['--bfm-bg'], $bf['dark']['--bfm-surface'], $bf['dark']['--bfm-surface-2']]));
	$none = FourColors::build($ready['Forest'], $bfSheets, true, []);
	$check('a theme that says nothing in "follows" keeps its own settings\' colors', !isset($none['light']['--bfm-own-lit']) && isset($none['light']['--bfm-surface-2']) && $none['faults'] === [], implode(' | ', $none['faults']));
	$inAll = static fn (string $set): string => ':root{' . $set . '}:root[data-bs-theme="dark"]{' . $set . '}@media (prefers-color-scheme: dark){:root:not([data-bs-theme="light"]){' . $set . '}}';
	$extra = $inAll('--bfm-own-outline:#112233;--bfm-own-marker:#ffee99;--bfm-own-patch:#ffffff;--bfm-own-patch-2:#ffffff;');
	$ex    = FourColors::build($ready['Sunshine'], array_merge($nvSheets, [$extra]), true, []);
	$check('a theme with an outline, a marker or patches of its own gets the ones worked out', $ex['faults'] === [] && isset($ex['light']['--bfm-own-outline'], $ex['light']['--bfm-own-marker'], $ex['light']['--bfm-own-patch'], $ex['light']['--bfm-own-patch-2'])
		&& !isset($ex['light']['--bfm-own-stripe']) && $ex['light']['--bfm-own-outline'] !== '#112233', implode(' | ', $ex['faults']));
	// What the styles add (LOOK Part 6d): the page's tint, the patches, the theme's own four.
	$off = [];
	$low = [];
	foreach (array_keys($six) as $name)
		{
		[$ss, , $sp, $sc] = $fourOn[$name];
		$sb = ThemeTokens::blocks($ss[count($sideSheets)]);
		$x  = FourColors::build($sc ?? $hard[0], $ss, true, [], $sp);
		foreach ($x['light'] as $n => $v)
			{
			if (($sb['light'][$n] ?? null) !== $v)
				{
				$off[] = $name . ' ' . $n;
				}
			}
		if ($x['moved'] !== [])
			{
			$off[] = $name . ' moved';
			}
		foreach (array_merge(array_values($ready), $hard) as $cs)
			{
			$x = FourColors::build($cs, $ss, true, [], $sp);
			foreach ([$x['light'] + ThemeTokens::blocks(implode("\n", $ss))['light'], $x['dark'] + ThemeTokens::blocks(implode("\n", $ss))['dark']] as $v)
				{
				foreach (['--bfm-own-patch', '--bfm-own-patch-2', '--bfm-own-patch-3'] as $p)
					{
					foreach (isset($v[$p]) ? ['ink', 'ink-muted', 'link', 'ok', 'warn', 'bad', 'info'] : [] as $w)
						{
						if (ThemeTokens::ratio(ThemeTokens::rgba($v['--bfm-' . $w]), ThemeTokens::rgba($v[$p])) < ThemeTokens::TEXT)
							{
							$low[] = $name . ' ' . implode(' ', $cs) . ' ' . $w . ' on ' . $p;
							}
						}
					}
				}
			}
		}
	$check('each of the six styles is what its own four colors make, with none of them moved', $off === [], implode(', ', array_slice($off, 0, 6)));
	$check('on a style\'s patches every word reads, what says late or on track too, in every ready-made and hard set, light and dark', $low === [], implode(' | ', array_slice($low, 0, 4)));
	[$lbSheets, , $lbPaper] = $fourOn['osh-library'];
	$lb = FourColors::build($ready['Sunshine'], $lbSheets, true, [], $lbPaper);
	$lp = FourColors::build($ready['Sunshine'], $lbSheets, true);
	$check('"paper": the page takes the color named, as strongly as the theme says, and its hue in Dark; without it, a little of the header\'s', $lb['light']['--bfm-bg'] !== $lp['light']['--bfm-bg']
		&& $light($lb['light']['--bfm-bg']) < $light($lp['light']['--bfm-bg']) && abs(AccentStyle::hsl($lb['light']['--bfm-bg'])[0] - AccentStyle::hsl('#236c16')[0]) < 0.02, json_encode([$lb['light']['--bfm-bg'], $lp['light']['--bfm-bg']]));
	$la = new ThemeAssets($base, 'osh-library', $coreVersion);
	$check('the theme in use gives its four and its paper to the pages; one that names none, neither', $la->colors() === $fourOn['osh-library'][3] && $la->paper() === [1, 0.42]
		&& (new ThemeAssets($base, 'navy', $coreVersion))->colors() === null && (new ThemeAssets($base, 'navy', $coreVersion))->paper() === null && str_contains($la->stamp(), 'paper 1 0.42'));
	$pale = FourColors::build(['#f3effc', '#241a4d', '#5b3fd6', '#ffd23f'], $nvSheets, true);
	$check('a header near white is no gray bar in Dark', $light($pale['dark']['--bfm-bar-bg']) < 0.2, $pale['dark']['--bfm-bar-bg']);
	$check('own settings refused: a mark on the menu too faint on it (--bfm-own-menu-...); a see-through light there passes', str_contains($sideCase($inAll('--bfm-own-menu-icon:#3a4a66;')), '--bfm-own-menu-icon #3a4a66 on --bfm-menu-')
		&& $sideCase($inAll('--bfm-own-menu-gloss:#ffffff26;')) === '');
	$check('theme.json takes "follows"; the theme in use gives it to the pages', (new ThemeAssets($base, 'blue-fusion', $coreVersion))->follows() === $bfFollows && isset($bfFollows['buttons']) && (new ThemeAssets($base, 'navy', $coreVersion))->follows() === []);
	$twrite('themes/zqside/theme.json', (string) json_encode(['name' => 'zqside', 'arrangement' => 'side', 'follows' => ['menu' => ['own-nothere']]] + $good));
	$zm = ThemeManifest::load($troot, 'zqside', $coreVersion);
	$zf = $zm['manifest'] === null ? $zm['faults'] : ThemeCheck::settingsFaults($troot, $zm['manifest'], null);
	$check('a theme whose "follows" names a color it does not set is refused', array_filter($zf, static fn (string $f): bool => str_contains($f, 'says own-nothere goes with "menu"')) !== [], implode(' | ', array_slice($zf, 0, 2)));
	$twrite('themes/zqside/theme.json', (string) json_encode(['name' => 'zqside', 'arrangement' => 'side'] + $good));

	$check('pages load the four in place of the one accent color, never both; their address is outside the login', str_contains($services, 'SiteColors::class)->forPage() ?? $c->get(\\Bfm\\Core\\Settings\\SiteAccent::class)->forPage()')
		&& str_contains($routesSrc, "\$r->get('/look/colors/{version:slug}', ['settings-look.php', 'look_colors'], 'look.colors');") && strpos($routesSrc, '/look/colors/') < strpos($routesSrc, "'/account/look'")
		&& strpos($routesSrc, '/admin/settings/look/try/') > strpos($routesSrc, "'/account/look'"));

		// ------------------------------------------------------------ forms
	echo "Forms (FormCheck, B1 step 7)\n";

	// Each case: [source, the exact line numbers that must be reported, a
	// phrase the report must contain]. Exact lines, not counts: a wrong
	// finding must never stand in for a missing right one (bug #10).
	$forms = [
		'POST with @csrf is clean'           => ["<form method=\"post\">\n\t@csrf\n<button>Go</button>\n</form>", [], ''],
		'POST without @csrf'                 => ["a\n<form method=\"post\" action=\"/x\">\n<button>Go</button>\n</form>", [2], 'without @csrf'],
		'uppercase, unquoted POST'           => ["<FORM METHOD=POST>\n</FORM>", [1], 'without @csrf'],
		'GET form without @csrf is clean'    => ["<form action=\"/search\">\n<input name=\"q\">\n</form>", [], ''],
		'@csrf in a GET form'                => ["<form method=\"get\">\n@csrf\n</form>", [1], 'GET form'],
		'@csrf in a form with no method'     => ["<form>\n@csrf\n</form>", [1], 'GET form'],
		'@csrf in a comment does not count'  => ["<form method=\"post\">\n{{-- @csrf --}}\n</form>", [1], 'without @csrf'],
		'@@csrf does not count'              => ["<form method=\"post\">\n@@csrf\n</form>", [1], 'without @csrf'],
		'x@csrf does not count'              => ["<form method=\"post\">x@csrf\n</form>", [1], 'without @csrf'],
		'GET form + formmethod=post'         => ["<form>\n@csrf\n<button formmethod=\"post\">Delete</button>\n</form>", [1], 'both GET and POST'],
		'dialog form + formmethod=post'      => ["<form method=\"dialog\">\n<button formmethod=\"post\">x</button>\n</form>", [1], 'without @csrf'],
		'dialog form is clean'               => ["<form method=\"dialog\"><button>Close</button></form>", [], ''],
		'method from code'                   => ["<form method=\"{{ \$m }}\">\n@csrf\n</form>", [1], 'set by code'],
		'formmethod from code'               => ["<form method=\"post\">\n@csrf\n<button formmethod=\"{{ \$m }}\">x</button>\n</form>", [1], 'set by code'],
		'attributes from code'               => ["<form {!! \$attrs !!}>\n@csrf\n</form>", [1], 'set by code'],
		'no-csrf note silences'              => ["<form method=\"post\" action=\"https://pay.example/\"> {{-- no-csrf: payment provider --}}\n</form>", [], ''],
		'no-csrf note needs a reason'        => ["<form method=\"post\"> {{-- no-csrf: --}}\n</form>", [1], 'without @csrf'],
		'no-csrf note never hides a GET leak'=> ["<form method=\"get\"> {{-- no-csrf: x --}}\n@csrf\n</form>", [1], 'GET form'],
		'nested form'                        => ["<form method=\"post\">\n@csrf\n<form method=\"post\">\n</form>", [3], 'inside the <form'],
		'never closed'                       => ["<form method=\"post\">\n@csrf", [1], 'never closed'],
		'form inside an HTML comment'        => ["<!-- <form method=\"post\"> -->\n<p>x</p>", [], ''],
		'> and code inside a quoted value'   => ["<form method=\"post\" action=\"/a?x={{ \$v }}&y=>\">\n@csrf\n</form>", [], ''],
		'line numbers after a long comment'  => ["{{-- one\ntwo\nthree --}}\n<form method=\"post\">\n</form>", [4], 'without @csrf'],
		'form text in a PHP string ignored'  => ["<?php \$x = '<form method=\"post\">'; ?>\n<p></p>", [], ''],
		'second of two forms'                => ["<form method=\"post\">@csrf</form>\n<form method=\"post\"></form>", [2], 'without @csrf'],
		'@csrf directly before </form>'      => ["<form method=\"post\">\n<button>Go</button>@csrf</form>", [], ''],
		];

	foreach ($forms as $label => [$src, $wantLines, $phrase])
		{
		try
			{
			$found = FormCheck::problems($src, $c->compile($src, 'f.tpl'));
			}
		catch (TemplateError $err)
			{
			$check($label, false, 'compile threw: ' . $err->getMessage());
			continue;
			}

		$gotLines = [];
		foreach ($found as $p)
			{
			$gotLines[] = preg_match('/^line (\d+):/', $p, $lm) === 1 ? (int) $lm[1] : -1;
			}

		$ok = $gotLines === $wantLines;
		if ($ok && $phrase !== '')
			{
			$ok = str_contains(implode("\n", $found), $phrase);
			}

		$check($label, $ok, 'want lines ' . json_encode($wantLines) . ', got: ' . json_encode($found));
		}

	// ------------------------------------------------------------ helpers
	// -------------------------------------------- icons (M3 Part 5d, Q13 A)
	echo "Icons\n";

	$write('core/templates/icon.tpl', "<button>@icon('trash')Move to the bin</button>\n<p>\n@icon('bell')\nx</p>");
	$write('core/templates/icon-expr.tpl', "<li>@icon(bfm_thing_icon(\$a, \$t))Line</li>");
	$msg = (string) $throws(static fn () => $e->render('icon'));
	$check('@icon with no sprite set refuses', str_contains($msg, 'no icon sprite'), $msg);
	$e->setIconSprite('/pm/themes/default/' . \Bfm\Core\Template\Icons::SPRITE);
	$html = $e->render('icon');
	$svg  = '<svg class="bi" width="1em" height="1em" aria-hidden="true" focusable="false"><use href="/pm/themes/default/vendor/bootstrap-icons/bootstrap-icons.svg#trash"></use></svg>';
	$check('@icon prints the sprite\'s symbol, hidden from screen readers', str_starts_with($html, '<button>' . $svg . 'Move to the bin</button>'), $html);
	$check('@icon at line end keeps the newline', str_contains($html, "<p>\n<svg") && str_contains($html, "</svg>\nx</p>"), json_encode($html));
	$msg = (string) $throws(static fn () => $c->compile("<b>@icon('no-such-icon')x</b>", 'i.tpl'));
	$check('@icon: an unknown quoted name fails to compile', str_contains($msg, 'no stored icon "no-such-icon"') && str_contains($msg, 'i.tpl line 1'), $msg);
	$msg = (string) $throws(static fn () => $c->compile("@icon('bell', 'x')y", 'i.tpl'));
	$check('@icon: two arguments refused', str_contains($msg, 'one icon name'), $msg);
	$html = $e->render('icon-expr', ['a' => 'comment.added', 't' => 'item']);
	$check('@icon(expression): a comment line', str_contains($html, '#chat-left"'), $html);
	$html = $e->render('icon-expr', ['a' => 'item.added_several', 't' => 'project']);
	$check('@icon(expression): the action\'s word before the thing', str_contains($html, '#check2-square"'), $html);
	$html = $e->render('icon-expr', ['a' => 'learn.quiz_passed', 't' => 'learn']);
	$check('@icon(expression): any other line is "activity"', str_contains($html, '#activity"'), $html);
	$msg = (string) $throws(static fn () => $e->icon('no-such-icon'));
	$check('Engine::icon refuses an unknown name at draw time', str_contains($msg, 'Unknown icon "no-such-icon"'), $msg);
	$bad = [];
	foreach (['comment.added', 'item.created', 'file.added', 'discussion.started', 'project.created', 'tag.added', 'member.added', 'x.y'] as $act)
		{
		if (!\Bfm\Core\Template\Icons::has(bfm_thing_icon($act)))
			{
			$bad[] = $act;
			}
		}
	$check('every icon bfm_thing_icon() gives is stored', $bad === [], implode(', ', $bad));
	$real   = dirname(__DIR__) . '/public/themes/default/' . \Bfm\Core\Template\Icons::SPRITE;
	$text   = is_file($real) ? (string) file_get_contents($real) : '';
	preg_match_all('/<symbol id="([a-z0-9-]+)"/', $text, $ids);
	$names = array_keys(\Bfm\Core\Template\Icons::NAMES);
	sort($names);
	$got = $ids[1];
	sort($got);
	$check('the stored sprite holds exactly the icons Icons::NAMES lists', $got === $names, 'missing: ' . implode(', ', array_diff($names, $got)) . '; extra: ' . implode(', ', array_diff($got, $names)));

	echo "Helpers\n";

	$urls = [
		'https://x.org/a' => 'https://x.org/a', '/rel?a=b:c' => '/rel?a=b:c', 'page#x:y' => 'page#x:y',
		'mailto:a@b.c' => 'mailto:a@b.c', 'javascript:alert(1)' => '#', "java\tscript:alert(1)" => '#',
		' JAVASCRIPT:x' => '#', 'data:text/html,x' => '#', 'vbscript:x' => '#',
		];
	foreach ($urls as $in => $want)
		{
		$shown = addcslashes($in, "\t");
		$check("bfm_url({$shown})", bfm_url($in) === $want, bfm_url($in));
		}
	$check('bfm_json leaves no raw < > & \' "', preg_match('/[<>&\']/', bfm_json(['a' => '<b>&\'"'])) === 0, bfm_json(['a' => '<b>&\'"']));
	$check('bfm_e(null) is empty', bfm_e(null) === '');

	// ------------------------------------------- theme makers (LOOK Part 7)
	require $base . '/tests/theme-maker.php';
	}
finally
	{
	$rmTree($root);
	}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
