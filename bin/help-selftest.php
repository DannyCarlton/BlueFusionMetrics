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
 *   HT  without the database: the tour's script (T1 Part 1): help/tutorial.md
 *       read (its sets, both tours' steps), what the help page draws of it,
 *       a refusal for each kind of fault, and the help check reporting one;
 *       rule 18 (T1 Part 2): the marks the steps name against the templates'
 *   HP  against the database, in a throwaway account removed at the end:
 *       the pages as a visitor (the public topics only; any other sends
 *       them to log in), as the Owner (every group theirs) and as a Basic
 *       person (Running the site among "Every other topic"), a topic's
 *       words filled from the account's own (?p= a project's kind too),
 *       the search, and the top bar's Help link from a project's page
 *   HE  against the database, likewise: the pages a newcomer finds empty
 *       (T1 Part 3b) say what to do next to whoever may do it, and who can
 *       to anyone else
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
// T1 Part 1: the tour is core's; a module's help holds no tour lines.
file_put_contents($mdir . '/help/quiz.md', "# A quiz\n\n### 1. Start\n\n@tour step tour=full page=any do=ask\n\nNothing more.\n");
$f = ModuleCheck::helpFaults('zqhp', $mdir, $m['manifest'], $files());
$check('ModuleCheck 1c: a module\'s help with tour lines is refused (T1)', in_array('zqhp/help/quiz.md has tour lines ("@tour ...") or {eg:...}: only the site\'s own tour has them.', $f, true), implode(' | ', $f));
$check('ModuleFolder: help/<topic>.md is a place a module may hold; help/x.txt and help/a/b.md are not',
	\Bfm\Core\Modules\ModuleFolder::pathFault('help/lessons.md', 10) === null && \Bfm\Core\Modules\ModuleFolder::pathFault('help/x.txt', 10) !== null
	&& \Bfm\Core\Modules\ModuleFolder::pathFault('help/a/b.md', 10) !== null);
$rm($tmp);

// ====================================================================== HT
$section = 'HT';
echo "HT the tour's script in help/tutorial.md (T1 Part 1)\n";

$a = HelpLibrary::tourAttrs('id=school label="My own" top=""  item1=x');
$check('tourAttrs reads plain, quoted and empty values', $a === ['id' => 'school', 'label' => 'My own', 'top' => '', 'item1' => 'x'], json_encode($a));
$check('tourAttrs refuses a key twice, an open quote and a bare word', HelpLibrary::tourAttrs('a=1 a=2') === null
	&& HelpLibrary::tourAttrs('a="open') === null && HelpLibrary::tourAttrs('a=1 bare') === null);

$text = (string) file_get_contents($basePath . '/help/tutorial.md');
$tour = HelpLibrary::tour($text, $routes);
$full = $tour['steps']['full'];
$short = $tour['steps']['short'];
$check('help/tutorial.md reads with no fault, every page a route', $tour['faults'] === [], implode(' | ', $tour['faults']));
$check('four example sets, School first; My own asks (top empty)', array_column($tour['examples'], 'id') === ['school', 'home', 'work', 'own']
	&& $tour['examples'][0]['top'] === 'School year' && $tour['examples'][3]['top'] === '');
$check('the full tour: 21 steps, the question first, Keep it / Move it to the bin last', count($full) === 21 && $full[0]['do'] === 'ask'
	&& end($full)['do'] === 'finish' && array_column($full, 'n') === range(1, 21));
$check('the short tour: 7 steps, ending, changing nothing (no fill, no step that ticks or sends)', count($short) === 7 && end($short)['do'] === 'finish'
	&& array_merge(...array_column($short, 'fill')) === [] && !in_array('comment-add', array_column($short, 'on'), true));
$check('step 3 fills the name with the set\'s top and waits for Next', $full[2]['page'] === 'projects.new' && $full[2]['on'] === 'project-name'
	&& $full[2]['fill'] === [['project-name', 'top']] && $full[2]['do'] === 'next');
$check('step 12 fills two boxes, one a day a week ahead', $full[11]['fill'] === [['item-title', 'item3'], ['item-due', '+7']]);
$check('the invite steps (16 to 19) skip to step 20', array_column(array_slice($full, 15, 4), 'skip') === [20, 20, 20, 20]);
$check('a step\'s text is what follows its line, {eg:...} kept', str_starts_with($full[2]['text'], 'The tour has typed a name') && str_contains($full[2]['text'], '{eg:top}'));

$r = HelpLibrary::readTopic($text, 'tutorial.md');
$check('the help page shows no tour line and the first set\'s names', $r['faults'] === [] && !str_contains($r['body'], '@tour')
	&& !str_contains($r['body'], '{eg:') && str_contains($r['body'], '**School year**') && str_contains($r['body'], '**Lesson 1: Counting to 100**'));
$check('withoutTour keeps the file\'s line numbers', substr_count(HelpLibrary::withoutTour(HelpLibrary::lines($text)), "\n") === substr_count(HelpLibrary::lines($text), "\n"));
$check('a topic with no tour lines comes back unchanged', HelpLibrary::withoutTour("# T\n\nPlain.\n") === "# T\n\nPlain.\n"
	&& HelpLibrary::tourFaults("# T\n\nPlain.\n") === []);

$ex   = '@tour example id=a label="A" top="Top" inside="In" level="Job" levels="Jobs" item1="One" item2="Two" item3="Three" comment="Hi"';
$good = "# Tour\n\n" . $ex . "\n\n### 1. Ask\n\n@tour step tour=full page=any do=ask\n\nPick one.\n\n"
	. "### 2. Click\n\n@tour step tour=full page=projects on=new-project fill=project-name:top do=click\n\nClick **{eg:top}**.\n\n"
	. "### 3. End\n\n@tour step tour=full page=any do=finish\n\nDone.\n";
$r = HelpLibrary::tour($good, $routes);
$check('a small sound tour reads', $r['faults'] === [] && count($r['steps']['full']) === 3, implode(' | ', $r['faults']));

foreach ([
	['an unknown do', ["do=click\n" => "do=jump\n"], 'do is ask, click, next or finish'],
	['click with nothing to circle', [' on=new-project' => ''], 'do=click needs on='],
	['finish with a mark', ['page=any do=finish' => 'page=any on=x do=finish'], 'circles nothing: no on='],
	['finish before the end', ["### 3. End\n\n@tour step tour=full page=any do=finish" => "### 3. End\n\n@tour step tour=full page=any on=x do=next"], 'ends with a do=finish step'],
	['a step not under its heading', ["### 2. Click\n\n@tour" => "### 2. Click\n\nWords first.\n\n@tour"], 'goes right under its "### N. Title" heading'],
	['a heading out of order', ['### 2. Click' => '### 4. Click'], 'step 2 is headed 4'],
	['a page that is not a route', ['page=projects ' => 'page=zq.nothing '], 'page=zq.nothing is no page of the site'],
	['fill with no such name', ['project-name:top' => 'project-name:nope'], 'fill names "nope"'],
	['fill that is not mark:name', ['project-name:top' => 'project-name'], 'fill is mark:name pairs'],
	['a skip backwards', [' do=click' => ' do=click skip=1'], 'skip=1 is not a later step'],
	['{eg:...} naming nothing', ['{eg:top}' => '{eg:nope}'], '{eg:nope} is not a set\'s name'],
	['a set missing a key', [' comment="Hi"' => ''], 'an example set has exactly'],
	['a set with the word plain', ['inside="In"' => 'inside="Project plan"'], 'holds a word the site may rename'],
	['the first set asking (top empty)', ['top="Top"' => 'top=""'], 'the first example set names its top'],
	['the question not first', ["@tour step tour=full page=any do=ask" => "@tour step tour=full page=any on=x do=next"], 'begins with do=ask'],
	['a line that does not read', ['do=ask' => 'do=ask stray'], 'key=value pairs'],
	] as [$name, $swap, $words])
	{
	$r = HelpLibrary::tour(strtr($good, $swap), $routes);
	$check('refused: ' . $name, str_contains(implode(' | ', $r['faults']), $words), implode(' | ', $r['faults']));
	}

$dir = $fixture(static fn (string $h) => file_put_contents($h . '/tutorial.md', str_replace('page=projects on=new-project do=click', 'page=projects on=new-project do=jump',
	(string) file_get_contents($h . '/tutorial.md'))));
$got = HelpCheck::core($dir, $routes);
$check('the help check (rule 17) reports a broken tour line', count($got['faults']) === 1 && str_contains($got['faults'][0], 'help/tutorial.md (the tour) line')
	&& str_contains($got['faults'][0], 'do is ask, click, next or finish'), implode(' | ', $got['faults']));
$rm($dir);

// T1 Part 2: rule 18, the tour's marks on the templates.
$real = HelpCheck::tourMarks($basePath);
$check('rule 18: every mark the steps name is on a template, none left over (23 marks)', $real['faults'] === [] && $real['marks'] === 23,
	implode(' | ', $real['faults']) . ' ' . $real['marks']);

$marksDir = static function (array $templates) use ($tmp, $basePath): string
	{
	$dir = $tmp . DIRECTORY_SEPARATOR . 'hr' . bin2hex(random_bytes(3));
	@mkdir($dir . '/help', 0775, true);
	@mkdir($dir . '/core/templates/x', 0775, true);
	copy($basePath . '/help/tutorial.md', $dir . '/help/tutorial.md');

	foreach ($templates as $name => $body)
		{
		file_put_contents($dir . '/core/templates/' . $name, $body);
		}

	return $dir;
	};

$all = '';

foreach (['new-project', 'project-name', 'level-1-name', 'level-1-plural', 'project-create', 'new-inside', 'quick-add-title', 'quick-add-button',
	'with-details', 'item-title', 'item-due', 'item-add', 'item-done', 'item-link', 'comment-box', 'comment-add', 'top-access', 'access-people',
	'add-person', 'person-add', 'help-link', 'due-list', 'project-link'] as $mk)
	{
	$all .= '<a data-tour="' . $mk . '">x</a>' . "\n";
	}

$dir = $marksDir(['a.tpl' => $all]);
$got = HelpCheck::tourMarks($dir);
$check('rule 18: a folder with each mark once passes', $got['faults'] === [], implode(' | ', $got['faults']));
$rm($dir);
$dir = $marksDir(['a.tpl' => str_replace('<a data-tour="with-details">x</a>', '', $all)]);
$got = HelpCheck::tourMarks($dir);
$check('rule 18: a mark dropped by a restyle is named', count($got['faults']) === 1 && str_contains($got['faults'][0], 'name the mark "with-details", and no template'),
	implode(' | ', $got['faults']));
$rm($dir);
$dir = $marksDir(['a.tpl' => $all, 'x/b.tpl' => '<button data-tour="zq-extra">']);
$got = HelpCheck::tourMarks($dir);
$check('rule 18: a mark no step names is named, with its file', count($got['faults']) === 1
	&& str_contains($got['faults'][0], 'core/templates/x/b.tpl: data-tour="zq-extra" is named by no step'), implode(' | ', $got['faults']));
$rm($dir);
$dir = $marksDir(['a.tpl' => str_replace('<a data-tour="level-1-name">x</a>', "<input{{ \$i === 0 ? ' data-tour=level-1-name' : '' }}>", $all)]);
$got = HelpCheck::tourMarks($dir);
$check('rule 18: a mark written inside {{ }} (no quotes) counts', $got['faults'] === [], implode(' | ', $got['faults']));
$rm($dir);
$dir = $marksDir([]);
$got = HelpCheck::tourMarks($dir);
$check('rule 18: templates with no marks (as 1.0.0\'s) give one fault per mark, 23', count($got['faults']) === 23);
$rm($dir);
$rm($tmp);

// T1 Part 4: the full tour without its invite steps, for someone with no People page (HelpService::withoutSteps).
$asTour = static fn (array $list): array => array_map(static fn (array $st): array => ['n' => $st['n'], 'on' => $st['on'], 'do' => $st['do'], 'skip' => $st['skip']], $list);
$cut    = \Bfm\Core\Help\HelpService::withoutSteps($asTour($full), \Bfm\Core\Help\HelpService::INVITE_MARKS);
$marksIn = static fn (array $list): array => array_values(array_intersect(array_column($list, 'on'), \Bfm\Core\Help\HelpService::INVITE_MARKS));
$check('T1 Part 4: the invite marks are steps 16 to 19 of the full tour, each with Skip to 20', $marksIn($full) === \Bfm\Core\Help\HelpService::INVITE_MARKS
	&& array_column(array_slice($full, 15, 4), 'skip') === [20, 20, 20, 20], json_encode(array_column($full, 'skip')));
$check('T1 Part 4: without them, 17 steps numbered 1 to 17, none of the invite marks, no Skip left, Help 16, the end 17',
	count($cut) === 17 && array_column($cut, 'n') === range(1, 17) && $marksIn($cut) === [] && array_filter(array_column($cut, 'skip')) === []
	&& $cut[15]['on'] === 'help-link' && $cut[16]['do'] === 'finish', json_encode(array_column($cut, 'n')));
$fake = [['n' => 1, 'on' => 'a', 'skip' => 4], ['n' => 2, 'on' => 'x', 'skip' => 3], ['n' => 3, 'on' => 'b', 'skip' => null], ['n' => 4, 'on' => 'c', 'skip' => null], ['n' => 5, 'on' => 'x', 'skip' => 6]];
$cut  = \Bfm\Core\Help\HelpService::withoutSteps($fake, ['x']);
$check('T1 Part 4: a skip follows its target\'s new number; one whose target and all after it went is dropped',
	array_column($cut, 'n') === [1, 2, 3] && array_column($cut, 'skip') === [3, null, null], json_encode($cut));
$check('T1 Part 4: no marks to leave out: the steps come back as they were', \Bfm\Core\Help\HelpService::withoutSteps($asTour($full), []) === $asTour($full));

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

	$section = 'HE';
	echo "HE the empty pages, against the database\n";
	require $basePath . '/tests/empty-pages.php';
	}

printf("\n%d passed, %d failed (%.1f s)\n", $pass, $fail, microtime(true) - $started);
exit($fail === 0 ? 0 : 1);
