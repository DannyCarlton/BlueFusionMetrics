<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/no-phar.php';   // the phar reader off (M1 Part 6b step 15c)

/**
 * C1 step 2: the Markdown converter (core/Text/Markdown.php,
 * C1-BUILDPLAN.md section 4). No database, no network.
 *
 * Sections:
 *   Blocks     paragraphs, line breaks, headings, lists (two levels, both
 *              kinds, switching, continuation, start number), quotes
 *   Inline     bold, italic, both marker kinds, nesting, crossing markers,
 *              snake_case, arithmetic, long runs
 *   Links      [text](address), bare addresses, trailing punctuation,
 *              mailto
 *   Refusals   every scheme but http/https/mailto, disguised schemes
 *              (entities, tabs, control characters, upper case), typed
 *              HTML, attribute breaking, protocol-relative addresses
 *   Property   for every case: the only tags in the output are ours, and
 *              every href is http, https or mailto
 *   Speed      hostile inputs at the 20,000-character limit, each under 1 s
 *   Cleaning   control characters, invalid UTF-8, line endings; toPlain
 *
 * Run:
 *   php -d opcache.enable_cli=0 bin\markdown-selftest.php
 * or as a "bin" task on the dev status page. Exit 0 all pass, 1 any fail.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("markdown-selftest is CLI only.\n");
	}

require dirname(__DIR__) . '/core/Text/Markdown.php';

use Bfm\Core\Text\Markdown;

$pass   = 0;
$fail   = 0;
$seen   = [];      // every output, for the property section

function md_check(string $name, bool $ok, string $detail = ''): void
	{
	global $pass, $fail;

	if ($ok)
		{
		$pass++;
		echo "  ok    {$name}\n";
		return;
		}

	$fail++;
	echo "  FAIL  {$name}" . ($detail !== '' ? "\n        {$detail}" : '') . "\n";
	}

/** Converts, keeps the output for the property section, drops line feeds. */
function md(string $src): string
	{
	global $seen;

	$html   = Markdown::toHtml($src);
	$seen[] = $html;

	return str_replace("\n", '', $html);
	}

function md_is(string $name, string $src, string $want): void
	{
	$got = md($src);
	md_check($name, $got === $want, 'want ' . $want . "\n        got  " . $got);
	}

const MD_REL = ' rel="nofollow noopener noreferrer ugc"';

// =================================================================== blocks
echo "Blocks\n";

md_is('empty', '', '');
md_is('only spaces', "   \n\t\n", '');
md_is('paragraph', 'Hello', '<p>Hello</p>');
md_is('line break kept', "a\nb", '<p>a<br>b</p>');
md_is('two paragraphs', "a\n\nb", '<p>a</p><p>b</p>');
md_is('heading 1 -> h3', '# Title', '<h3>Title</h3>');
md_is('heading 2 -> h4', '## Title', '<h4>Title</h4>');
md_is('heading 3 -> h5, closing #s dropped', '### T ###', '<h5>T</h5>');
md_is('#### is text', '#### T', '<p>#### T</p>');
md_is('# without a space is text', '#tag', '<p>#tag</p>');
md_is('# alone is text', '#', '<p>#</p>');
md_is('heading ends a paragraph', "a\n# H\nb", '<p>a</p><h3>H</h3><p>b</p>');
md_is('bullets', "- a\n- b", '<ul><li>a</li><li>b</li></ul>');
md_is('star and plus bullets', "* a\n+ b", '<ul><li>a</li><li>b</li></ul>');
md_is('numbered', "1. a\n2. b", '<ol><li>a</li><li>b</li></ol>');
md_is('numbered with )', "1) a\n2) b", '<ol><li>a</li><li>b</li></ol>');
md_is('numbered start', "3. a\n4. b", '<ol start="3"><li>a</li><li>b</li></ol>');
md_is('nested', "- a\n  - b\n- c", '<ul><li>a<ul><li>b</li></ul></li><li>c</li></ul>');
md_is('nested numbered in bullets', "- a\n  1. b\n  2. c", '<ul><li>a<ol><li>b</li><li>c</li></ol></li></ul>');
md_is('third level stays second', "- a\n  - b\n    - c", '<ul><li>a<ul><li>b</li><li>c</li></ul></li></ul>');
md_is('indented first item is level 1', "  - a", '<ul><li>a</li></ul>');
md_is('switching kind', "- a\n1. b", '<ul><li>a</li></ul><ol><li>b</li></ol>');
md_is('continuation line', "- a\nmore", '<ul><li>a<br>more</li></ul>');
md_is('blank line ends a list', "- a\n\nb", '<ul><li>a</li></ul><p>b</p>');
md_is('list after paragraph', "intro\n- a", '<p>intro</p><ul><li>a</li></ul>');
md_is('dash without space is text', '-a', '<p>-a</p>');
md_is('--- is text', '---', '<p>---</p>');
md_is('quote', '> q', '<blockquote><p>q</p></blockquote>');
md_is('quote lines', "> a\n> b", '<blockquote><p>a<br>b</p></blockquote>');
md_is('quote paragraphs', "> a\n>\n> b", '<blockquote><p>a</p><p>b</p></blockquote>');
md_is('quote continuation', "> a\nb", '<blockquote><p>a<br>b</p></blockquote>');
md_is('quote then paragraph', "> a\n\nb", '<blockquote><p>a</p></blockquote><p>b</p>');
md_is('empty quote', '>', '');

// =================================================================== inline
echo "Inline\n";

md_is('bold **', '**b**', '<p><strong>b</strong></p>');
md_is('bold __', '__b__', '<p><strong>b</strong></p>');
md_is('italic *', '*i*', '<p><em>i</em></p>');
md_is('italic _', '_i_', '<p><em>i</em></p>');
md_is('inside a sentence', 'a **b** c', '<p>a <strong>b</strong> c</p>');
md_is('nested', '**a *b* c**', '<p><strong>a <em>b</em> c</strong></p>');
md_is('crossing markers never cross tags', '*a **b* c**', '<p><em>a **b</em> c**</p>');
md_is('crossing the other way', '**a *b** c*', '<p><strong>a *b</strong> c*</p>');
md_is('snake_case is text', 'snake_case_word', '<p>snake_case_word</p>');
md_is('arithmetic is text', '2 * 3 * 4', '<p>2 * 3 * 4</p>');
md_is('unclosed is text', '**open', '<p>**open</p>');
md_is('three stars are text', '***x***', '<p>***x***</p>');
md_is('mid-word star italic', 'un*frigging*believable', '<p>un<em>frigging</em>believable</p>');
md_is('emphasis in a heading', '# **H**', '<h3><strong>H</strong></h3>');
md_is('emphasis in a list item', '- *a*', '<ul><li><em>a</em></li></ul>');

// ==================================================================== links
echo "Links\n";

md_is('link', '[x](https://e.com)', '<p><a href="https://e.com"' . MD_REL . '>x</a></p>');
md_is('http link', '[x](http://e.com/a?b=1&c=2)', '<p><a href="http://e.com/a?b=1&amp;c=2"' . MD_REL . '>x</a></p>');
md_is('upper-case scheme', '[x](HTTPS://E.COM)', '<p><a href="HTTPS://E.COM"' . MD_REL . '>x</a></p>');
md_is('mailto', '[m](mailto:a@b.com)', '<p><a href="mailto:a@b.com"' . MD_REL . '>m</a></p>');
md_is('bare address', 'see https://e.com/x now', '<p>see <a href="https://e.com/x"' . MD_REL . '>https://e.com/x</a> now</p>');
md_is('bare address, sentence dot', 'see https://e.com.', '<p>see <a href="https://e.com"' . MD_REL . '>https://e.com</a>.</p>');
md_is('bare address in brackets', '(https://e.com)', '<p>(<a href="https://e.com"' . MD_REL . '>https://e.com</a>)</p>');
md_is('link text is escaped', '[<b>x</b>](https://e.com)', '<p><a href="https://e.com"' . MD_REL . '>&lt;b&gt;x&lt;/b&gt;</a></p>');
md_is('link text keeps no markup', '[**x**](https://e.com)', '<p><a href="https://e.com"' . MD_REL . '>**x**</a></p>');
md_is('emphasis around a link', '**[x](https://e.com)**', '<p>**<a href="https://e.com"' . MD_REL . '>x</a>**</p>');
md_is('two links', '[a](https://a.com) [b](https://b.com)', '<p><a href="https://a.com"' . MD_REL . '>a</a> <a href="https://b.com"' . MD_REL . '>b</a></p>');
md_is('address inside a word is text', 'xhttps://e.com', '<p>xhttps://e.com</p>');

// ================================================================= refusals
echo "Refusals\n";

md_is('javascript with brackets: text', '[x](javascript:alert(1))', '<p>[x](javascript:alert(1))</p>');
md_is('javascript: text', '[x](javascript:alert`1`)', '<p>[x](javascript:alert`1`)</p>');
md_is('JaVaScRiPt: text', '[x](JaVaScRiPt:alert`1`)', '<p>[x](JaVaScRiPt:alert`1`)</p>');
md_is('entity-disguised scheme: text', '[x](jav&#x61;script:a)', '<p>[x](jav&amp;#x61;script:a)</p>');
md_is('named-entity scheme: text', '[x](javascript&colon;a)', '<p>[x](javascript&amp;colon;a)</p>');
md_is('tab-split scheme: text', "[x](java&#9;script:a)", '<p>[x](java&amp;#9;script:a)</p>');
md_is('data: text', '[x](data:text/html,hi)', '<p>[x](data:text/html,hi)</p>');
md_is('vbscript: text', '[x](vbscript:a)', '<p>[x](vbscript:a)</p>');
md_is('protocol-relative: text', '[x](//evil.com)', '<p>[x](//evil.com)</p>');
md_is('relative: text', '[x](/admin)', '<p>[x](/admin)</p>');
md_is('https without host: text', '[x](https:///a)', '<p>[x](https:///a)</p>');
md_is('mailto with header tricks: text', '[x](mailto:a@b.com?bcc=c@d.com)', '<p>[x](mailto:a@b.com?bcc=c@d.com)</p>');
md_is('script tag', '<script>alert(1)</script>', '<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>');
md_is('img onerror', '<img src=x onerror=alert(1)>', '<p>&lt;img src=x onerror=alert(1)&gt;</p>');
md_is('entities shown as typed', '&lt;b&gt;', '<p>&amp;lt;b&amp;gt;</p>');
md_is('quote attribute break', '[x](https://e.com"onmouseover="a)', '<p><a href="https://e.com&quot;onmouseover=&quot;a"' . MD_REL . '>x</a></p>');
md_is('bare address with quote', 'https://e.com"><script>', '<p><a href="https://e.com"' . MD_REL . '>https://e.com</a>&quot;&gt;&lt;script&gt;</p>');
md_is('heading with html', '# <i>x</i>', '<h3>&lt;i&gt;x&lt;/i&gt;</h3>');

// ================================================================= property
echo "Property\n";

$hostile = [
	'<a href="javascript:x">y</a>', '<<script>>', '"><svg onload=1>', "<\x00script>",
	'[a](https://x.com)<b>', '**<em>**', '> <iframe>', '- <style>', '1. <!-- x -->',
	"[x](https://e.com\x00)", "[x](\x01javascript:a)", '[x](jav&#97;script:a)',
	'[x](&#106;avascript:a)', '[x](&#x6A;avascript:a)', '[x](javascript&#58;a)',
	'[x](https://a.com/<script>)', 'https://a.com/<script>', '[x](mailto:<a@b.c>)',
	"[x](\u{200B}javascript:a)", '[](https://e.com)', '[x]( https://e.com)',
	];

foreach ($hostile as $h)
	{
	md($h);
	}

$badTag  = 0;
$badHref = 0;
$allowed = '~</?(?:p|br|h3|h4|h5|ul|ol|li|blockquote|strong|em)>|<ol start="\d+">|<a href="[^"<>]*" rel="nofollow noopener noreferrer ugc">|</a>~';

foreach ($seen as $html)
	{
	$rest = preg_replace($allowed, '', $html) ?? '';

	if (str_contains($rest, '<') || str_contains($rest, '>'))
		{
		$badTag++;
		echo "        not ours: " . substr($html, 0, 160) . "\n";
		}

	if (preg_match_all('~<a href="([^"]*)"~', $html, $m) > 0)
		{
		foreach ($m[1] as $href)
			{
			$plain = html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8');

			if (preg_match('~^(?:https?://|mailto:)~i', $plain) !== 1)
				{
				$badHref++;
				echo "        bad href: {$href}\n";
				}
			}
		}
	}

md_check('only our tags in ' . count($seen) . ' outputs', $badTag === 0);
md_check('every href is http, https or mailto', $badHref === 0);
md_check('a link with no text is never an empty link', !str_contains(Markdown::toHtml('[](https://e.com)'), '></a>'));

// ==================================================================== speed
// The limit is loose on purpose: a slow machine or a debugger can take a
// few tenths; a pattern that backtracks without limit takes many seconds.
echo "Speed (each under 1 s at the length limit)\n";

$max   = Markdown::MAX_LENGTH;
$cases = [
	'20,000 stars'               => str_repeat('*', $max),
	'alternating * and letters'  => str_repeat('*a', $max / 2),
	'alternating ** and letters' => str_repeat('**a', intdiv($max, 3)),
	'unclosed openers'           => str_repeat('*a ', intdiv($max, 3)),
	'openers then closers'       => str_repeat(' *a', intdiv($max, 6)) . str_repeat('b* ', intdiv($max, 6)),
	'underscores'                => str_repeat('_', $max),
	'a_ repeated'                => str_repeat('a_', $max / 2),
	'open brackets'              => str_repeat('[', $max),
	'brackets with text'         => str_repeat('[aaaaaaaaa', $max / 10),
	'unfinished links'           => str_repeat('[a](', $max / 4),
	'links without close'        => str_repeat('[a](https://e.com', intdiv($max, 17)),
	'address run'                => str_repeat('https://', $max / 8),
	'hashes heading'             => '# ' . str_repeat('#', $max - 3) . 'x',
	'hash-space heading'         => '# ' . str_repeat('# ', intdiv($max, 2) - 2) . 'x',
	'deep list'                  => str_repeat("- a\n  - b\n", intdiv($max, 10)),
	'quote lines'                => str_repeat("> a\n", $max / 4),
	'many paragraphs'            => str_repeat("a\n\n", intdiv($max, 3)),
	'one long line'              => str_repeat('word ', $max / 5),
	'entities'                   => str_repeat('&#x61;', intdiv($max, 6)),
	];

foreach ($cases as $name => $src)
	{
	$t0  = microtime(true);
	$out = Markdown::toHtml($src);
	$dt  = microtime(true) - $t0;

	md_check(sprintf('%s (%.3f s)', $name, $dt), $dt < 1.0 && $out !== '');
	}

// ================================================================= cleaning
echo "Cleaning\n";

md_is('CRLF', "a\r\nb", '<p>a<br>b</p>');
md_is('CR', "a\rb", '<p>a<br>b</p>');
md_is('control characters dropped', "a\x00\x07\x1Bb", '<p>ab</p>');
md_is('tab kept', "a\tb", "<p>a\tb</p>");
md_check('invalid UTF-8 replaced, not refused', Markdown::toHtml("a\xC3(b") !== '' && mb_check_encoding(Markdown::toHtml("a\xC3(b"), 'UTF-8'));
md_is('non-ASCII text', 'Écoles **été**', '<p>Écoles <strong>été</strong></p>');
md_is('non-ASCII next to _', 'é_x_', '<p>é_x_</p>');

md_check('toPlain drops markers', Markdown::toPlain("# Title\n**bold** and\n> quote\n- item") === 'Title bold and quote item');
md_check('toPlain shortens', mb_strlen(Markdown::toPlain(str_repeat('a ', 300), 50), 'UTF-8') === 50);
md_check('toPlain keeps HTML as text (escaped later)', Markdown::toPlain('<b>x</b>') === '<b>x</b>');

echo "\n" . ($fail === 0 ? 'PASS' : 'FAIL') . ": {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
