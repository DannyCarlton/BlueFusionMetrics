<?php
declare(strict_types=1);

/**
 * The user guide's self-test (U1 Part 1f; U1-QUESTIONS-PROPOSED.md,
 * Answers; U1-BUILDPLAN.md Part 1).
 *
 *   HA  without the database: HelpLibrary (an index's refusals, a topic's
 *       file, the words rule, the links, the fill) and Markdown::toHelpHtml
 *       (help: and site: links, a link that leads nowhere shown as text,
 *       headings under the page's title, everything typed escaped)
 *   HB  without the database: the help check (template-check rule 17) on
 *       core's real help/ (passes) and on copies with one fault each
 *   HM  without the database: a module's help, module.json's `help` and
 *       ModuleCheck step 1c on a folder made for it
 *   HP  against the database, in a throwaway account removed at the end:
 *       the pages as a visitor (the public topics only; any other sends
 *       them to log in), as the Owner (every group theirs) and as a Basic
 *       person (Running the site among "Every other topic"), a topic's
 *       words filled from the account's own (?p= a project's kind too),
 *       the search, and the top bar's Help link from a project's page
 *
 *   php bin\help-selftest.php
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("help-selftest is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';
require_once $basePath . '/core/Template/helpers.php';

use Bfm\Core\Help\HelpCheck;
use Bfm\Core\Help\HelpLibrary;
use Bfm\Core\Modules\ModuleCheck;
use Bfm\Core\Modules\ModuleManifest;
use Bfm\Core\Text\Markdown;

$started = microtime(true);
$pass    = 0;
$fail    = 0;
$section = '';

$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail, &$section): void
	{
	if ($ok)
		{
		$pass++;
		echo '  ok    ', $section, ' ', $name, "\n";
		return;
		}

	$fail++;
	echo '  FAIL  ', $section, ' ', $name, ($detail !== '' ? '  (' . $detail . ')' : ''), "\n";
	};

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-help-' . bin2hex(random_bytes(4));
$rm  = static function (string $dir) use (&$rm): void
	{
	foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $f)
		{
		if ($f !== '.' && $f !== '..')
			{
			$p = $dir . DIRECTORY_SEPARATOR . $f;
			is_dir($p) ? $rm($p) : @unlink($p);
			}
		}

	@rmdir($dir);
	};

// ====================================================================== HA
$section = 'HA';
echo "HA HelpLibrary and the help Markdown\n";

$o   = static fn (array $a): object => json_decode((string) json_encode($a));
$grp = static fn (string $name, array $topics, array $needs = []): array => ['name' => $name, 'title' => 'G ' . $name, 'for' => 'Everyone',
	'needs' => $needs, 'topics' => $topics];
$core = static fn (array $over = []): object => $o($over + ['groups' => [$grp('a', ['one', 'two']), $grp('b', ['three'], ['site:settings.manage'])],
	'public' => ['one'], 'routes' => ['home' => 'one'], 'none' => ['cron.run']]);

$r = HelpLibrary::readIndex($core(), null);
$check('a sound index reads: two groups, the public topic, a route, a none', $r['faults'] === [] && count($r['index']['groups']) === 2
	&& $r['index']['public'] === ['one'] && $r['index']['routes'] === ['home' => 'one'] && $r['index']['none'] === ['cron.run'], json_encode($r));

foreach ([
	['an extra key', ['extra' => 1], 'takes exactly groups, none, public, routes'],
	['a topic in two groups', ['groups' => [$grp('a', ['one']), $grp('b', ['one'])]], 'is already in the group `a`'],
	['a need that is not a permission', ['groups' => [$grp('a', ['one'], ['settings.manage'])]], 'each is "site:<permission>"'],
	['a public topic in no group', ['public' => ['nine']], '`public` names `nine`'],
	['a route to a topic in no group', ['routes' => ['home' => 'nine']], '`routes` maps `home` to a topic in no group'],
	['a route both mapped and in none', ['none' => ['home']], '`none` holds `home`'],
	['a bad topic name', ['groups' => [$grp('a', ['One'])]], 'holds a name that is not a topic'],
	['no groups', ['groups' => []], '`groups` is a list of 1 to 20'],
	] as [$name, $over, $words])
	{
	$r = HelpLibrary::readIndex($core($over), null);
	$check('index refused: ' . $name, $r['index'] === null && str_contains(implode(' | ', $r['faults']), $words), implode(' | ', $r['faults']));
	}

$r = HelpLibrary::readIndex($o(['groups' => [$grp('t', ['lessons'])], 'pages' => ['lessons' => 'lessons']]), 'zqhp');
$check('a module\'s index reads (groups and pages)', $r['faults'] === [] && $r['index']['pages'] === ['lessons' => 'lessons'], json_encode($r));
// U1 Part 8a: a page may name 2 to 5 topics, the reader's own first (HelpService::linkFor).
$r = HelpLibrary::readIndex($o(['groups' => [$grp('t', ['book']), $grp('p', ['mine'])], 'pages' => ['book' => ['book', 'mine'], 'x/#' => 'mine']]), 'zqhp');
$check('a module\'s index reads a page naming two topics, as a list, and one as a string', $r['faults'] === []
	&& $r['index']['pages'] === ['book' => ['book', 'mine'], 'x/#' => 'mine'], json_encode($r));
$r = HelpLibrary::readIndex($core(['routes' => ['home' => ['one', 'three']]]), null);
$check('core\'s index reads a route naming two topics', $r['faults'] === [] && $r['index']['routes'] === ['home' => ['one', 'three']], json_encode($r));
foreach ([
	['one topic in a list', ['book' => ['book']]],
	['a topic twice', ['book' => ['book', 'book']]],
	['a topic in no group', ['book' => ['book', 'nine']]],
	['six topics', ['book' => ['book', 'mine', 'book', 'mine', 'book', 'mine']]],
	['a list of numbers', ['book' => [1, 2]]],
	] as [$name, $pages])
	{
	$r = HelpLibrary::readIndex($o(['groups' => [$grp('t', ['book']), $grp('p', ['mine'])], 'pages' => $pages]), 'zqhp');
	$check('a page\'s topics refused: ' . $name, $r['index'] === null && str_contains(implode(' | ', $r['faults']),
		'`pages` maps `book` to a topic in no group (or a list of 2 to 5 such topics, each once)'), implode(' | ', $r['faults']));
	}
// U1 decisions item 7: a module may name the topic its Import questions page opens.
$r = HelpLibrary::readIndex($o(['groups' => [$grp('t', ['lessons', 'import-qs'])], 'pages' => ['lessons' => 'lessons'], 'import' => 'import-qs']), 'zqhp');
$check('a module\'s index reads `import`, the topic its Import questions page opens', $r['faults'] === [] && $r['index']['import'] === 'import-qs', json_encode($r));
$r = HelpLibrary::readIndex($o(['groups' => [$grp('t', ['lessons'])], 'pages' => ['lessons' => 'lessons']]), 'zqhp');
$check('... and none when it names none', $r['faults'] === [] && $r['index']['import'] === null, json_encode($r));
$r = HelpLibrary::readIndex($o(['groups' => [$grp('t', ['lessons'])], 'pages' => ['lessons' => 'lessons'], 'import' => 'nine']), 'zqhp');
$check('`import` refused: a topic in no group', $r['index'] === null && str_contains(implode(' ', $r['faults']), '`import` names a topic in no group'),
	implode(' | ', $r['faults']));
$r = HelpLibrary::readIndex($core(['import' => 'one']), null);
$check('core\'s index takes no `import`', $r['index'] === null && str_contains(implode(' ', $r['faults']), 'takes exactly groups, none, public, routes'));
$r = HelpLibrary::readIndex($o(['groups' => [$grp('t', ['lessons'])], 'pages' => [], 'routes' => []]), 'zqhp');
$check('a module\'s index takes no routes', $r['index'] === null && str_contains(implode(' ', $r['faults']), 'takes exactly groups, pages'));

$t = HelpLibrary::readTopic("\xEF\xBB\xBF# Logging in\r\n\r\nType your login name.\r\n", 'x.md');
$check('a topic: its title line, then its body (a byte-order mark and CR LF read)', $t['title'] === 'Logging in' && $t['body'] === 'Type your login name.', json_encode($t));
$check('a topic refused: no title line', HelpLibrary::readTopic("Logging in\n\nText.", 'x.md')['title'] === null);
$check('a topic refused: not UTF-8', HelpLibrary::readTopic("# T\n\xFF\xFE", 'x.md')['title'] === null);
$check('a topic refused: over 64 KB', HelpLibrary::readTopic('# T' . "\n" . str_repeat('x', 65536), 'x.md')['title'] === null);

$wf = HelpLibrary::wordFaults("Open the Project.\nOpen your {project}, its {Items}.\nA file on your computer: {=file}.\nOpen a {project}.\n"
	. "See [the projects page](site:/projects).\nThe [Files](help:files) topic.");
$check('words: plain "Project" found (line 1); placeholders and {=file} pass (line 2); "file" plain found (line 3)',
	count(array_filter($wf, static fn (string $f): bool => str_starts_with($f, 'line 1:'))) === 1
	&& count(array_filter($wf, static fn (string $f): bool => str_starts_with($f, 'line 2:'))) === 0
	&& count(array_filter($wf, static fn (string $f): bool => str_starts_with($f, 'line 3:'))) === 1, implode(' | ', $wf));
$check('words: "a {project}" found (line 4)', count(array_filter($wf, static fn (string $f): bool => str_starts_with($f, 'line 4:')
	&& str_contains($f, '"a" or "an"'))) === 1, implode(' | ', $wf));
$check('words: a link\'s address is not read; its words are (line 5 "projects", line 6 "Files")',
	count(array_filter($wf, static fn (string $f): bool => str_starts_with($f, 'line 5:') && str_contains($f, 'projects'))) === 1
	&& count(array_filter($wf, static fn (string $f): bool => str_starts_with($f, 'line 6:') && str_contains($f, 'Files'))) === 1, implode(' | ', $wf));

$tf = HelpLibrary::termFaults("# Title\n\nOpen the database here.\nThe database is fine now.\n\n## Steps\n\nA server (the computer the site runs on) and BFM Cron.\n"
	. "Ask: \"Does my hosting include PHP?\"\nRun cron.php each minute; your control panel, the page where you manage it.\n- **A web host.** A web host is a company.\n"
	. "Type your PIN code. Pin it to the top.\n\n## For a technical helper\n\n### SMTP\n\nSet SMTP and the cache.\n\n## After\n\nClear the cache.\n");
$check('terms: a first use not explained is found (line 3, "database"); a later use is free (line 4)',
	count(array_filter($tf, static fn (string $f): bool => str_starts_with($f, 'line 3:') && str_contains($f, '"database"'))) === 1
	&& count(array_filter($tf, static fn (string $f): bool => str_starts_with($f, 'line 4:'))) === 0, implode(' | ', $tf));
$check('terms: explained by "(" or ", the" pass; BFM Cron, a quoted question, a file name and a short bold label are not read (lines 8 to 11)',
	count(array_filter($tf, static fn (string $f): bool => preg_match('~\Aline (8|9|10|11):~', $f) === 1)) === 0, implode(' | ', $tf));
$check('terms: PIN is read with its case ("Pin it" is not the word); a technical section, its ### heading included, is free; after it, the word is read again (line 22, "cache")',
	count(array_filter($tf, static fn (string $f): bool => str_starts_with($f, 'line 12:') && str_contains($f, '"PIN"'))) === 1
	&& count(array_filter($tf, static fn (string $f): bool => preg_match('~\Aline (16|18):~', $f) === 1)) === 0
	&& count(array_filter($tf, static fn (string $f): bool => str_starts_with($f, 'line 22:') && str_contains($f, '"cache"'))) === 1
	&& count($tf) === 3, implode(' | ', $tf));

$check('links: each help: and site: link with its line', HelpLibrary::links("a [x](help:one)\nb [y](site:/account) [z](help:learn/quiz)")
	=== [['help', 'one', 1], ['site', '/account', 2], ['help', 'learn/quiz', 2]]);
$check('site paths: /account, /projects/new and / pass; //x, /a/../b, /A, javascript: do not',
	HelpLibrary::sitePath('/account') === '/account' && HelpLibrary::sitePath('/projects/new') !== null && HelpLibrary::sitePath('/') === '/'
	&& HelpLibrary::sitePath('//evil.example') === null && HelpLibrary::sitePath('/a/../b') === null && HelpLibrary::sitePath('/A') === null
	&& HelpLibrary::sitePath('javascript:x') === null);

$word = static fn (string $k, bool $plural, bool $mid): string => ($mid ? 'course' : 'Course') . ($plural ? 's' : '') . '/' . $k;
$check('fill: {project} mid-sentence, {Projects} a heading\'s, {=file} the word itself', HelpLibrary::fill('{project} {Projects} {=file} {Items}', $word)
	=== 'course/project Courses/project file Courses/item', HelpLibrary::fill('{project} {Projects} {=file} {Items}', $word));

$links = static fn (string $form, string $to): ?string => match (true)
	{
	$form === 'help' && $to === 'one'          => '/sub/help/one',
	$form === 'site' && $to === '/account'     => '/sub/account',
	default                                     => null,
	};
$h = Markdown::toHelpHtml("# Section\n\nSee [the **one** topic](help:one), [your account](site:/account), [gone](help:nine),"
	. " [bad](site:javascript:x) and [out](https://example.com).\n\n<script>x</script>", $links);
$check('help Markdown: # is h2 under the page\'s title', str_contains($h, '<h2>Section</h2>'), $h);
$check('help Markdown: a topic link and a site link, the site\'s own addresses with no rel', str_contains($h, '<a href="/sub/help/one">the <strong>one</strong> topic</a>')
	&& str_contains($h, '<a href="/sub/account">your account</a>'), $h);
$check('help Markdown: a link leading nowhere is its words alone', str_contains($h, ' gone,') && !str_contains($h, 'help:nine') && str_contains($h, ' bad and')
	&& !str_contains($h, 'javascript'), $h);
$check('help Markdown: an outside link keeps its rel; typed HTML is text', str_contains($h, 'rel="nofollow noopener noreferrer ugc">out</a>')
	&& str_contains($h, '&lt;script&gt;x&lt;/script&gt;'), $h);
$check('stored text unchanged: help: and site: are plain text there, # is still h3', Markdown::toHtml("# S\n\n[x](help:one) [y](site:/account)")
	=== "<h3>S</h3>\n<p>[x](help:one) [y](site:/account)</p>", Markdown::toHtml("# S\n\n[x](help:one) [y](site:/account)"));

// ====================================================================== HB
$section = 'HB';
echo "HB the help check (template-check rule 17)\n";

$routes = HelpCheck::getRoutes($basePath);
$real   = HelpCheck::core($basePath, $routes);
$check('core\'s help/ passes, every GET route placed', $real['faults'] === [] && $real['topics'] > 40, implode(' | ', $real['faults']) . ' ' . $real['topics']);
$check('the help pages\' own routes are there', in_array('help', $routes, true) && in_array('help.topic', $routes, true) && in_array('help.module.topic', $routes, true));

$fixture = static function (callable $change) use ($tmp, $basePath, $rm): string
	{
	$dir = $tmp . DIRECTORY_SEPARATOR . 'hb' . bin2hex(random_bytes(3));
	@mkdir($dir . '/help', 0775, true);

	foreach (glob($basePath . '/help/*') ?: [] as $f)
		{
		copy($f, $dir . '/help/' . basename($f));
		}

	$change($dir . '/help');

	return $dir;
	};

foreach ([
	['a topic file missing', static fn (string $h) => unlink($h . '/tags.md'), 'help/tags.md is named in help/topics.json and is not there'],
	['a file in no group', static fn (string $h) => file_put_contents($h . '/stray.md', "# Stray\n"), 'help/stray.md is in no group'],
	['a word written plain', static fn (string $h) => file_put_contents($h . '/tags.md', "# Tags\n\nTags on a project.\n"), 'help/tags.md line 3: "project" written plain'],
	['a link to a topic not there', static fn (string $h) => file_put_contents($h . '/tags.md', "# Tags\n\nSee [x](help:nine).\n"), 'names no topic of help/topics.json'],
	['a link to a module\'s help', static fn (string $h) => file_put_contents($h . '/tags.md', "# Tags\n\nSee [x](help:learn/quiz).\n"), 'core never references modules'],
	['a site link that is not a path', static fn (string $h) => file_put_contents($h . '/tags.md', "# Tags\n\nSee [x](site:account).\n"), 'is not a path of the site'],
	['a page with no topic', static function (string $h): void
		{
		$j = json_decode((string) file_get_contents($h . '/topics.json'), true);
		unset($j['routes']['tags']);
		file_put_contents($h . '/topics.json', json_encode($j));
		}, 'the page `tags` has no topic'],
	['a route that is not there', static function (string $h): void
		{
		$j = json_decode((string) file_get_contents($h . '/topics.json'), true);
		$j['none'][] = 'zq.nothing';
		file_put_contents($h . '/topics.json', json_encode($j));
		}, 'names the route `zq.nothing`'],
	['a group title with the word plain', static function (string $h): void
		{
		$j = json_decode((string) file_get_contents($h . '/topics.json'), true);
		$j['groups'][1]['title'] = 'Working in projects';
		file_put_contents($h . '/topics.json', json_encode($j));
		}, '(its title, then its "for" line): line 1: "projects" written plain'],
	] as [$name, $change, $words])
	{
	$dir = $fixture($change);
	$got = HelpCheck::core($dir, $routes);
	$check('refused: ' . $name, count($got['faults']) === 1 && str_contains($got['faults'][0], $words), implode(' | ', $got['faults']));
	$rm($dir);
	}

// ====================================================================== HM
$section = 'HM';
echo "HM a module's help\n";

$mj = static fn (?array $help = null): string => (string) json_encode(['id' => 'zqhp', 'name' => 'Help check', 'version' => '1.0.0', 'core' => '0.14.0',
	'pages' => [['path' => 'lessons', 'sheet' => 'lessons.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Lessons']]]
	+ ($help === null ? [] : ['help' => $help]));
$okHelp = ['groups' => [['name' => 'pupil', 'title' => 'Lessons: for a pupil', 'for' => 'A pupil', 'needs' => ['project:project.view'],
	'topics' => ['lessons', 'quiz']]], 'pages' => ['lessons' => 'lessons']];

$m = ModuleManifest::read($mj($okHelp), 'zqhp');
$check('module.json `help` reads: its group and its page\'s topic', $m['faults'] === [] && ($m['manifest']['help']['pages'] ?? null) === ['lessons' => 'lessons'],
	json_encode($m['faults']));
$m2 = ModuleManifest::read($mj(['groups' => $okHelp['groups'], 'pages' => ['lesson/#' => 'lessons']]), 'zqhp');
$check('module.json `help` refused: a page that is not the module\'s', $m2['manifest'] === null && str_contains(implode(' ', $m2['faults']),
	'`help` `pages` names `lesson/#`, which is not one of this module\'s `pages`'), json_encode($m2['faults']));
$check('without `help` the manifest has none', ModuleManifest::read($mj(), 'zqhp')['manifest']['help'] === null);

$mdir = $tmp . DIRECTORY_SEPARATOR . 'zqhp';
@mkdir($mdir . '/help', 0775, true);
$files = static function () use ($mdir): array
	{
	$out = [];

	foreach (glob($mdir . '/help/*.md') ?: [] as $f)
		{
		$out['help/' . basename($f)] = (int) filesize($f);
		}

	return $out;
	};
file_put_contents($mdir . '/help/lessons.md', "# Lessons\n\nOpen [the quiz](help:zqhp/quiz), [Tags](help:tags) and [your account](site:/account).\n");
file_put_contents($mdir . '/help/quiz.md', "# A quiz\n\nNothing more.\n");
$f = ModuleCheck::helpFaults('zqhp', $mdir, $m['manifest'], $files());
$check('ModuleCheck 1c: a sound help folder passes (its own topic, core\'s, a site path)', $f === [], implode(' | ', $f));

file_put_contents($mdir . '/help/extra.md', "# Extra\n");
file_put_contents($mdir . '/help/quiz.md', "# A quiz\n\nA quiz in a {project}, about the project. [x](help:zqhp/nine) [y](help:learn/x) [z](help:nine)\n");
$f = ModuleCheck::helpFaults('zqhp', $mdir, $m['manifest'], $files());
$all = implode(' | ', $f);
$check('ModuleCheck 1c: a file in no group, an article, a plain word, three links leading nowhere', count($f) === 6
	&& str_contains($all, 'zqhp/help/extra.md is in no group') && str_contains($all, '"a" or "an" before a placeholder')
	&& str_contains($all, '"project" written plain') && str_contains($all, 'names no topic of this module\'s `help`')
	&& str_contains($all, 'a module this one does not need') && str_contains($all, 'names no topic of the site\'s own help'), $all);
unlink($mdir . '/help/quiz.md');
$f = ModuleCheck::helpFaults('zqhp', $mdir, $m['manifest'], $files());
$check('ModuleCheck 1c: a topic named and not there', in_array('zqhp/help/quiz.md is named in module.json\'s `help` and is not there.', $f, true), implode(' | ', $f));
$check('ModuleFolder: help/<topic>.md is a place a module may hold; help/x.txt and help/a/b.md are not',
	\Bfm\Core\Modules\ModuleFolder::pathFault('help/lessons.md', 10) === null && \Bfm\Core\Modules\ModuleFolder::pathFault('help/x.txt', 10) !== null
	&& \Bfm\Core\Modules\ModuleFolder::pathFault('help/a/b.md', 10) !== null);
$rm($tmp);

// ====================================================================== HP
$section = 'HP';
echo "HP the pages, against the database\n";

$mode = (string) ($argv[1] ?? '');

if ($mode === '--no-db')
	{
	echo "  (skipped: --no-db)\n";
	}
else
	{
	require $basePath . '/tests/help-pages.php';
	}

printf("\n%d passed, %d failed (%.1f s)\n", $pass, $fail, microtime(true) - $started);
exit($fail === 0 ? 0 : 1);
