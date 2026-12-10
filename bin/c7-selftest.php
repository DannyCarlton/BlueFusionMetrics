<?php
declare(strict_types=1);

/**
 * C7 self-test (C7-BUILDPLAN.md section 10): search.
 *
 * Built up through the Parts; sections so far (Part 1, the rules half):
 *   W  word rules (SearchWords): case, accents both ways, apostrophes,
 *      one-letter words, splitting, the 40-character cut, the text cap
 *   M  Markdown to search text: link text in, address out, symbols out,
 *      mentions as "@Name"
 *   K  the kinds registry: the six core kinds, refusals
 *   C  CoreSearchKinds' comment places agree with CommentKinds::core()
 *   X  a reader's doc is checked: a bad one is a coding error
 *   DB R  against the database in a throwaway account (tests/c7-index.php):
 *      migration 0014's shape; each kind refreshed from its own table,
 *      its place's bin and done marks, removed when gone, words kept when
 *      unchanged; the account lock
 *
 * Part 2, keeping it up to date:
 *   A  search-actions.php names every action in action-list.php, and
 *      nothing else; text-changing actions refresh something
 *   T  what one log entry asks for (SearchActions::work), and merging
 *   U  the registry's tables and "under" readers
 *   S B G  against the database in a throwaway account
 *      (tests/c7-sweep.php): the sweep (a new account is built, entries
 *      refresh what they name, once per thing per batch, named, tree,
 *      comment, listed, gone, projects; a database error re-reads the
 *      batch, a bad thing is stepped over); the catch-up (its limit,
 *      stopping before project-wide work, the lock); the build (stops and
 *      carries on, a rules change, stale rows removed); the log-prune
 *      guard for both sweeps
 *
 * Part 3, searching and the pages:
 *   Q  reading what was typed (SearchQuery): all words, starts-of-words
 *      from 3 letters, quotes, the 10-word limit, phrases checked in order
 *   E  the pieces shown (SearchExcerpt): bold exactly where a word
 *      matches, accents, the beginning when nothing matches, two pieces
 *   L  the error log leaves a search's words out (Logger)
 *   P  the box's project from the address; the needs combinations
 *   N  the tag links and kind filters agree with the registries
 *   F  against the database in a throwaway account (tests/c7-search.php):
 *      matching, ranking, comments under their thing, phrases, the
 *      limits, permissions (setups, removed, acting for, open projects,
 *      a Limit), the bin, done and archived, filters, two accounts, the
 *      last check, nothing kept, the page
 *
 *   php bin\c7-selftest.php
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("c7-selftest is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Comments\CommentKinds;
use Bfm\Core\Comments\CommentThing;
use Bfm\Core\Log\Actions;
use Bfm\Core\Search\CoreSearchKinds;
use Bfm\Core\Error\Logger;
use Bfm\Core\Search\SearchActions;
use Bfm\Core\Search\SearchExcerpt;
use Bfm\Core\Search\SearchFinder;
use Bfm\Core\Search\SearchIndexer;
use Bfm\Core\Search\SearchKinds;
use Bfm\Core\Search\SearchQuery;
use Bfm\Core\Search\SearchService;
use Bfm\Core\Search\SearchWords;
use Bfm\Core\Tags\TagKinds;
use Bfm\Core\Tags\TagThing;
use Bfm\Core\Text\Markdown;

$pass = 0;
$fail = 0;

$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void
	{
	if ($ok)
		{
		$pass++;
		return;
		}

	$fail++;
	echo '  FAIL  ' . $name . ($detail !== '' ? "  ({$detail})" : '') . "\n";
	};

$throws = static function (callable $fn, string $class): bool
	{
	try
		{
		$fn();
		}
	catch (\Throwable $e)
		{
		return $e instanceof $class;
		}

	return false;
	};

$w    = static fn (string $s): array => SearchWords::words($s);
$show = static fn (array $a): string => implode('|', $a);

// ------------------------------------------------------------------ W

$check('W the rules number is 1', SearchWords::RULES === 1);
$table = require $basePath . '/core/Search/fold-table.php';
$check('W the accent table is there and sizeable', is_array($table) && count($table) > 350, is_array($table) ? (string) count($table) : 'missing');
$check('W the accent table maps single letters to plain ones', is_array($table) && array_filter($table,
	static fn (string $to, string $from): bool => mb_strlen($from, 'UTF-8') !== 1 || $to === '' || $to === $from, ARRAY_FILTER_USE_BOTH) === []);

$check('W letter case never matters', $w('Essay ESSAY essay') === ['essay', 'essay', 'essay']);
$check('W full case folding: Straße is strasse', $w('Straße STRASSE') === ['strasse', 'strasse'], $show($w('Straße STRASSE')));
$check('W accents ignored: résumé, Müller, CAFÉ (Q7 A)', $w('Résumé Müller CAFÉ') === ['resume', 'muller', 'cafe'], $show($w('Résumé Müller CAFÉ')));
$check('W accents typed in decomposed form too', $w("Cafe\u{0301} Re\u{0301}sume\u{0301}") === ['cafe', 'resume']);
$check('W Vietnamese', $w('Tiếng Việt Đà Nẵng') === ['tieng', 'viet', 'da', 'nang'], $show($w('Tiếng Việt Đà Nẵng')));
$check('W letters with the accent in their shape: ø, ł, ı', $w('Øresund Łódź ılık') === ['oresund', 'lodz', 'ilik'], $show($w('Øresund Łódź ılık')));
$check('W æ and œ are two letters', $w('Encyclopædia cœur') === ['encyclopaedia', 'coeur'], $show($w('Encyclopædia cœur')));
$check('W Greek: accents and final sigma', $w('Άλφα λόγος') === ['αλφα', 'λογοσ'], $show($w('Άλφα λόγος')));
$check('W Cyrillic: ё is е', $w('Ёлка ёлка') === ['елка', 'елка'], $show($w('Ёлка ёлка')));
$check('W Turkish capital dotted I', $w('İstanbul') === ['istanbul'], $show($w('İstanbul')));
$hebrew = $w('שָׁלוֹם');
$check('W other scripts keep their own marks (P-3 A), and match when typed the same',
	count($hebrew) === 1 && $hebrew[0] !== 'שלום' && $hebrew === $w('שָׁלוֹם'), $show($hebrew));

$check("W apostrophes inside a word are dropped: Anna's, don't", $w("Anna's don’t rock'n'roll") === ['annas', 'dont', 'rocknroll'],
	$show($w("Anna's don’t rock'n'roll")));
$check('W an apostrophe at a word\'s edge splits', $w("'tis the students' work") === ['tis', 'the', 'students', 'work']);
$check('W split on anything not a letter or digit', $w('field-trip 3.14 e-mail_address/notes') === ['field', 'trip', '3', '14', 'e', 'mail', 'address', 'notes'],
	$show($w('field-trip 3.14 e-mail_address/notes')));
$check('W every word counts, from one letter (Q5 A)', $w('AP Biology, Ch 3: a pi I') === ['ap', 'biology', 'ch', '3', 'a', 'pi', 'i']);
$check('W digits and letters together stay one word', $w('Q3 2026-10 4th') === ['q3', '2026', '10', '4th']);
$check('W emoji and symbols split words', $w('fun😀times ★ x+y=z') === ['fun', 'times', 'x', 'y', 'z']);
$check('W invisible characters are removed, not split on', $w("soft\u{00AD}ware zero\u{200B}width \u{202E}evil") === ['software', 'zerowidth', 'evil'],
	$show($w("soft\u{00AD}ware zero\u{200B}width \u{202E}evil")));
$check('W control characters are removed', $w("tab\tbed\x01ded") === ['tab', 'bedded']);
$long = str_repeat('a', 45);
$check('W a word longer than 40 characters is cut to 40', $w($long) === [str_repeat('a', 40)]);
$check('W the cut counts characters, not bytes', $w(str_repeat('é', 45)) === [str_repeat('e', 40)]);
$check('W bad bytes never throw', is_array($w("caf\xC3 \xFF\xFE ok")) && in_array('ok', $w("caf\xC3 \xFF\xFE ok"), true));
$check('W empty and blank text have no words', $w('') === [] && $w("  \n\t ") === [] && $w('— … !!') === []);

$check('W counts: each word once, with how often', SearchWords::counts('the The THE cat') === ['the' => 3, 'cat' => 1]);
$check('W counts stop at 255', SearchWords::counts(str_repeat('go ', 300)) === ['go' => 255]);

$capped = SearchWords::cap(str_repeat('é', 40000));
$check('W the text cap keeps whole characters', strlen($capped) <= SearchWords::MAX_TEXT && mb_check_encoding($capped, 'UTF-8') && strlen($capped) >= SearchWords::MAX_TEXT - 1);
$check('W short text is not touched by the cap', SearchWords::cap('short') === 'short');
$check('W fold keeps the text in one piece (for quoted phrases)', SearchWords::fold("Field-Trip Résumé") === 'field-trip resume');

// ------------------------------------------------------------------ M

$m = static fn (string $s): string => Markdown::toSearchText($s);

$check('M formatting symbols are not words', $m('**Bold** and _it_ and *em*') === 'Bold and it and em', $m('**Bold** and _it_ and *em*'));
$check('M a link\'s text is found, its address is not', $m('see [the site](https://example.com/page) today') === 'see the site today',
	$m('see [the site](https://example.com/page) today'));
$check('M a mention reads as @Name', $m('ask @[Anna Smith](u:42) please') === 'ask @Anna Smith please', $m('ask @[Anna Smith](u:42) please'));
$check('M headings, lists and quotes are text', $m("# Week 1\n- read\n- write\n\n> quoted") === 'Week 1 read write quoted', $m("# Week 1\n- read\n- write\n\n> quoted"));
$check('M blocks never run words together', $w($m("one\ntwo\n\nthree")) === ['one', 'two', 'three']);
$check('M typed HTML is text, as on the page', $m('<b>typed</b> &amp; more') === '<b>typed</b> &amp; more', $m('<b>typed</b> &amp; more'));
$check('M a bare address reads as itself (it is the text on the page)', $m('see https://example.com.') === 'see https://example.com.');
$check('M empty is empty', $m('') === '' && $m("\n\n") === '');

// ------------------------------------------------------------------ K

$kinds = SearchKinds::core();
$check('K the six core kinds, in rebuild order (Q1 A)', $kinds->kinds() === ['project', 'item', 'discussion', 'comment', 'file', 'folder'], implode(',', $kinds->kinds()));
$check('K each has a noun', $kinds->noun('comment') === 'comment' && $kinds->noun('folder') === 'folder');
$check('K refused: a bad kind name', $throws(static fn () => (new SearchKinds())->add('Bad-Kind', 'x', static fn () => [], static fn () => []), \InvalidArgumentException::class));
$check('K refused: a name over 40 characters', $throws(static fn () => (new SearchKinds())->add(str_repeat('a', 41), 'x', static fn () => [], static fn () => []), \InvalidArgumentException::class));
$check('K refused: the same kind twice', $throws(static fn () => $kinds->add('item', 'item', static fn () => [], static fn () => []), \InvalidArgumentException::class));
$check('K refused: no noun', $throws(static fn () => (new SearchKinds())->add('x', ' ', static fn () => [], static fn () => []), \InvalidArgumentException::class));
$check('K an unknown kind is a coding error', $throws(static fn () => $kinds->noun('nothing'), \LogicException::class));

// ------------------------------------------------------------------ C

$noThing = static fn (int $id): CommentThing => throw new \LogicException('not used');
$ck      = CommentKinds::core($noThing, $noThing, static function (int $id): void {}, $noThing);

$check('C the same comment kinds as CommentKinds::core()', array_keys(CoreSearchKinds::COMMENT_PLACES) === $ck->kinds(), implode(',', $ck->kinds()));

foreach (CoreSearchKinds::COMMENT_PLACES as $kind => [$link, $col, $table2, $titleCol, $view])
	{
	if (!$ck->has($kind))
		{
		continue;
		}

	$k = $ck->get($kind);
	$check("C {$kind}: same link table, column and thing table", $k['link'] === $link && $k['column'] === $col && $k['table'] === $table2);
	$check("C {$kind}: same permission to read its comments",
		array_values(array_diff($k['view'], ['project.view', 'comment.view'])) === array_values(array_diff([$view], ['comment.view'])),
		implode(',', $k['view']));
	}

// ------------------------------------------------------------------ X

$good = [
	'groupKind' => 'item', 'groupId' => 3, 'projectId' => 2, 'needs' => ['project.view', 'item.view', 'comment.view', 'item.view'],
	'authorId' => null, 'title' => 'T', 'titleWords' => true, 'text' => '', 'done' => false, 'inBin' => false, 'changedAt' => '2026-10-17 10:00:00',
	];
$c = SearchIndexer::checked('comment', 9, $good);
$check('X needs: sorted, once each, project.view left out', $c['needs'] === 'comment.view,item.view', $c['needs']);
$check('X nothing needed beyond seeing the project is empty', SearchIndexer::checked('project', 2, array_replace($good, ['needs' => []]))['needs'] === '');

foreach ([
	'not an array'        => 'x',
	'a missing key'       => array_diff_key($good, ['done' => 1]),
	'a wrong type'        => array_replace($good, ['groupId' => '3']),
	'a bad group kind'    => array_replace($good, ['groupKind' => 'Item!']),
	'no project'          => array_replace($good, ['projectId' => 0]),
	'a bad date'          => array_replace($good, ['changedAt' => 'yesterday']),
	'a bad permission'    => array_replace($good, ['needs' => ['DROP TABLE']]),
	'a bad author'        => array_replace($good, ['authorId' => '4']),
	'needs too long'      => array_replace($good, ['needs' => array_map(static fn (int $i): string => "perm{$i}.view", range(1, 30))]),
	] as $what => $doc)
	{
	$check("X refused: {$what}", $throws(static fn () => SearchIndexer::checked('item', 1, $doc), \LogicException::class));
	}

// ------------------------------------------------------------------ A

$logActions = new Actions();
$sActions   = new SearchActions();
$missing    = array_values(array_diff($logActions->all(), $sActions->all()));
$extra      = array_values(array_diff($sActions->all(), $logActions->all()));

$check('A every logged action is named in search-actions.php', $missing === [], implode(', ', $missing));
$check('A search-actions.php names no action the log does not have', $extra === [], implode(', ', $extra));
$check('A an action not on the list refreshes nothing', $sActions->rule('osh.lesson_added') === 'none');
$check('A refused: an unknown rule', $throws(static fn () => new SearchActions(['x.y' => 'everything']), \LogicException::class));

foreach (['item.created', 'item.updated', 'item.deleted', 'discussion.started', 'discussion.changed', 'comment.added', 'comment.changed',
	'files.added', 'file.added', 'file.renamed', 'folder.added', 'folder.renamed', 'project.created', 'project.updated', 'project.copied'] as $act)
	{
	$check("A {$act} refreshes something", $sActions->rule($act) !== 'none', $sActions->rule($act));
	}

$check('A tags and membership are read at search time, never refreshed', array_filter(
	$logActions->ofKinds(['tag', 'member']), static fn (string $act): bool => $sActions->rule($act) !== 'none') === []);
$check('A every removal for good clears what was under it (gone)', array_filter(
	['item.purged', 'discussion.purged', 'comment.purged', 'file.purged', 'folder.purged'], static fn (string $act): bool => $sActions->rule($act) !== 'gone') === []);

// ------------------------------------------------------------------ T

$sk = SearchKinds::core();
$ew = static fn (string $action, string $type, ?int $id, ?int $pid = 5, array $d = []): array => $sActions->work(
	['action' => $action, 'targetType' => $type, 'targetId' => $id, 'projectId' => $pid, 'details' => $d], $sk);
$only = static fn (array $w, string $key, mixed $want): bool => $w[$key] === $want
	&& array_filter(array_diff_key($w, [$key => 1])) === [];

$check('T thing: the entry\'s own thing', $only($ew('item.created', 'item', 7), 'thing', ['item' => [7]]));
$check('T named: a rename', $only($ew('item.updated', 'item', 7), 'named', ['item' => [7]]));
$check('T tree: into the bin', $only($ew('item.deleted', 'item', 7), 'tree', ['item' => [7]]));

$w = $ew('comment.changed', 'comment', 9, 5, ['on' => 'discussion', 'thing' => 3]);
$check('T comment: the comment and its files, and the thing it is on (an opening post)', $w['tree'] === ['comment' => [9]] && $w['thing'] === ['discussion' => [3]]);
$w = $ew('files.added', 'comment', 9, 5, ['on' => 'item', 'thing' => '4', 'files' => ['a.pdf']]);
$check('T files added with a comment: the comment, its files, its item', $w['tree'] === ['comment' => [9]] && $w['thing'] === ['item' => [4]]);
$w = $ew('comment.added', 'comment', 9, 5, ['on' => 'osh_lesson', 'thing' => 4]);
$check('T a comment on a kind search does not know: the comment only', $w['tree'] === ['comment' => [9]] && $w['thing'] === []);
$check('T listed: Add several\'s items, numbers only', $only($ew('item.added_several', 'item', null, 5, ['item_ids' => [1, '2', 'x', -3, 2]]), 'thing', ['item' => [1, 2]]));

$w = $ew('item.purged', 'item', 7, 5);
$check('T gone: the thing, and its project swept for what went with it', $w['thing'] === ['item' => [7]] && $w['gone'] === [5]);
$check('T projects: Copy project', $only($ew('project.copied', 'project', 8, 8), 'projects', [8]));
$check('T a project removed for good: nothing (its rows go with it)', SearchActions::isEmpty($ew('project.purged', 'project', 8, 8)));
$check('T members: nothing', SearchActions::isEmpty($ew('member.added', 'user', 12, 5)));
$check('T a target that is not a search kind: nothing', SearchActions::isEmpty((new SearchActions(['x.y' => 'tree']))->work(
	['action' => 'x.y', 'targetType' => 'user', 'targetId' => 3, 'projectId' => 5, 'details' => []], $sk)));
$check('T no target: nothing', SearchActions::isEmpty($ew('item.created', 'item', null)));
$check('T details not as expected: nothing, never an error', SearchActions::isEmpty($ew('item.added_several', 'item', null, 5, ['item_ids' => 'all']))
	&& $ew('comment.added', 'comment', 9, 5, ['thing' => ['x']])['thing'] === []);

$m = SearchActions::merge($ew('item.updated', 'item', 7), SearchActions::merge($ew('item.updated', 'item', 7), $ew('item.created', 'item', 8)));
$check('T merging: each thing once', $m['named'] === ['item' => [7]] && $m['thing'] === ['item' => [8]]);

// ------------------------------------------------------------------ U

$check('U each core kind names its table', $sk->table('item') === 'items' && $sk->table('comment') === 'comments' && $sk->table('folder') === 'folders');
$check('U a project\'s project is itself', $sk->table('project') === 'projects' && $sk->projectColumn('project') === 'id' && $sk->projectColumn('file') === 'project_id');
$check('U refused: a table name that is not plain', $throws(static fn () => (new SearchKinds())->add('x', 'x', static fn () => [], static fn () => [], null, 'items; DROP'), \InvalidArgumentException::class));
$check('U refused: a project column that is not plain', $throws(static fn () => (new SearchKinds())->add('x', 'x', static fn () => [], static fn () => [], null, 'items', 'a b'), \InvalidArgumentException::class));
$check('U a kind with no table is allowed (skipped when sweeping a project)', (static function (): bool
	{
	$k = new SearchKinds();
	$k->add('x', 'x', static fn () => [], static fn () => []);

	return $k->table('x') === null;
	})());

// ------------------------------------------------------------------ Q

$pq    = static fn (string $s): SearchQuery => SearchQuery::parse($s);
$words = static fn (SearchQuery $x): string => implode('|', array_map(static fn (array $t): string => $t['word'] . ($t['prefix'] ? '*' : ''), $x->terms));

$check('Q every word, folded as the index folds them', $words($pq('Field-Trip Résumé')) === 'field*|trip*|resume*', $words($pq('Field-Trip Résumé')));
$check('Q 1 and 2 letters: whole words only; 3 and more: starts-with (Q6 A)', $words($pq('a AP pi Ch 3 bio')) === 'a|ap|pi|ch|3|bio*', $words($pq('a AP pi Ch 3 bio')));
$check('Q a word typed twice counts once', $words($pq('essay ESSAY Essay')) === 'essay*');
$check('Q nothing but punctuation is empty', $pq(' — !! "" ')->isEmpty() && $pq('')->isEmpty());
$x = $pq('"field trip" friday');
$check('Q quotes make a phrase; its words are also words', $x->phrases === [['field', 'trip']] && $words($x) === 'field*|trip*|friday*');
$x = $pq('“field trip” and ‘x’');
$check('Q curly quotes too', $x->phrases === [['field', 'trip']]);
$check('Q a quote left open runs to the end', $pq('report "due friday')->phrases === [['due', 'friday']]);
$check('Q a quoted single word is an ordinary word', $pq('"essay" draft')->phrases === [] && $words($pq('"essay" draft')) === 'essay*|draft*');
$x = $pq('one two three four five six seven eight nine ten eleven twelve');
$check('Q at most 10 different words; the page is told', count($x->terms) === 10 && $x->cut() && $x->terms[9]['word'] === 'ten');
$check('Q repeats do not count toward the 10', !$pq(str_repeat('essay ', 30))->cut());
$x = $pq('one two three four five six seven eight nine "ten eleven twelve"');
$check('Q a phrase stops at the first word that was cut', $x->phrases === [] && $x->cut());
$x = $pq('one two three four five six seven eight "nine ten eleven"');
$check('Q ...keeping the words before it', $x->phrases === [['nine', 'ten']]);
$check('Q what was typed is cut to 500 characters', mb_strlen($pq(str_repeat('ab ', 400))->typed) <= 500);
$check('Q bad bytes never throw', !$pq("caf\xC3 ok")->isEmpty());

$x = $pq('"field trip"');
$check('Q phrase: in order, side by side', $x->phrasesIn(['Our field trip is Friday']) && !$x->phrasesIn(['trip to the field']) && !$x->phrasesIn(['field day, trip']));
$check('Q phrase: punctuation between is fine; words between are not', $x->phrasesIn(['field-trip']) && !$x->phrasesIn(['field museum trip']));
$check('Q phrase: starts-of-words as for any word', $x->phrasesIn(['fields tripping']) && !$x->phrasesIn(['afield trip']));
$check('Q phrase: accents and case ignored', $pq('"resume due"')->phrasesIn(['RÉSUMÉ DUE today']));
$check('Q phrase: a short word is a whole word', $pq('"ap bio"')->phrasesIn(['AP Bio']) && !$pq('"ap bio"')->phrasesIn(['apt biology']));
$check('Q phrase: never across the title and the text', !$x->phrasesIn(['Our field', 'trip notes']) && $x->phrasesIn(['nothing', 'a field trip']));
$check('Q phrase: every phrase must be found', !$pq('"field trip" "bus ride"')->phrasesIn(['field trip only']) && $pq('"field trip" "bus ride"')->phrasesIn(['field trip', 'bus ride']));
$check('Q no phrases: always true', $pq('anything')->phrasesIn([]));

// ------------------------------------------------------------------ E

$pieces = static fn (string $t, string $typed, int $n = 2): array => SearchExcerpt::pieces($t, SearchQuery::parse($typed), $n);
$joined = static fn (array $piece): string => implode('', array_map(static fn (array $p): string => $p['text'], $piece));
$bold   = static fn (array $piece): array => array_values(array_map(static fn (array $p): string => $p['text'], array_filter($piece, static fn (array $p): bool => $p['bold'])));

$p = $pieces('Bring photographs of the Résumé, and photos too.', 'photo resume');
$check('E bold exactly where a word matches: starts-of-words, accents', count($p) === 1 && $bold($p[0]) === ['photographs', 'Résumé', 'photos'], json_encode($p));
$check('E the parts join back into the text as written', $joined($p[0]) === 'Bring photographs of the Résumé, and photos too.');
$p = $pieces('a pi pie apex', 'pi a');
$check('E short words bold only when whole', $bold($p[0]) === ['a', 'pi'], json_encode($bold($p[0])));
$p = $pieces("Anna's essay", 'anna');
$check('E a word with an apostrophe is matched as the index reads it', $bold($p[0]) === ["Anna's"]);
$p = $pieces('Nothing here matches.', 'zebra');
$check('E no match: the beginning, nothing bold', count($p) === 1 && $bold($p[0]) === [] && $joined($p[0]) === 'Nothing here matches.');
$long = str_repeat('filler words here ', 30) . 'the museum trip ' . str_repeat('more filler text ', 30) . 'museum again ' . str_repeat('tail ', 40);
$p = $pieces($long, 'museum');
$check('E two pieces, each about 160 characters, each with its match', count($p) === 2 && $bold($p[0]) === ['museum'] && $bold($p[1]) === ['museum']
	&& mb_strlen($joined($p[0])) <= SearchExcerpt::LENGTH + 4 && mb_strlen($joined($p[1])) <= SearchExcerpt::LENGTH + 4);
$check('E a cut start and end are marked', str_starts_with($joined($p[0]), '…') && str_ends_with($joined($p[0]), '…'));
$check('E one piece when asked for one', count($pieces($long, 'museum', 1)) === 1);
$check('E empty text: no pieces', $pieces('', 'x') === [] && $pieces("  \n ", 'x') === []);
$check('E markup in the text stays text (the template escapes it)', $joined($pieces('<b>bold</b> idea', 'idea')[0]) === '<b>bold</b> idea');

// ------------------------------------------------------------------ L

$check('L a /search address is logged without its words', Logger::withoutSearchWords('/search?q=secret+plan&kind=item') === '/search?(search words left out)');
$check('L ...in an install\'s folder too, and with a trailing slash', Logger::withoutSearchWords('/pm/search/?q=x') === '/pm/search/?(search words left out)');
$check('L ...and in the login page\'s return address', Logger::withoutSearchWords('/login?return=%2Fsearch%3Fq%3Dsecret') === '/login?(search words left out)');
$check('L other addresses are logged as they came', Logger::withoutSearchWords('/projects/4?done=saved') === '/projects/4?done=saved'
	&& Logger::withoutSearchWords('/searching?q=x') === '/searching?q=x' && Logger::withoutSearchWords('/search') === '/search');

// ------------------------------------------------------------------ P

$check('P the box\'s project: any address under /projects/{id}', SearchService::projectInPath('/projects/12/items/4?x=1', '') === 12
	&& SearchService::projectInPath('/projects/12', '') === 12 && SearchService::projectInPath('/pm/projects/7/files', '/pm') === 7);
$check('P ...and nothing elsewhere', SearchService::projectInPath('/projects', '') === null && SearchService::projectInPath('/projects/bin', '') === null
	&& SearchService::projectInPath('/search?project=3', '') === null && SearchService::projectInPath('/projects/12', '/pm') === null
	&& SearchService::projectInPath('/projects/0', '') === null);
$check('P needs combinations: every subset, written as the index writes them', SearchService::combinations(['item.view', 'comment.view'])
	=== ['', 'comment.view', 'comment.view,item.view', 'item.view'], json_encode(SearchService::combinations(['item.view', 'comment.view'])));
$check('P ...each as SearchIndexer::checked() would store it', array_map(static fn (string $n): string => SearchIndexer::checked('item', 1, array_replace($good,
	['needs' => $n === '' ? [] : explode(',', $n)]))['needs'], SearchService::combinations(['file.view', 'comment.view', 'item.view']))
	=== SearchService::combinations(['file.view', 'comment.view', 'item.view']));
$check('P five "see" permissions: 32 combinations', count(SearchService::combinations(['a.view', 'b.view', 'c.view', 'd.view', 'e.view'])) === 32);

// ------------------------------------------------------------------ N

$noTag = static fn (int $id): TagThing => throw new \LogicException('not used');
$tk    = TagKinds::core($noTag, $noTag, $noTag);
$check('N the Tag filter\'s link tables are TagKinds\' own', array_keys(SearchFinder::TAG_LINKS) === $tk->kinds()
	&& array_filter(SearchFinder::TAG_LINKS, static fn (array $l, string $k): bool => $tk->get($k)['link'] !== $l[0] || $tk->get($k)['column'] !== $l[1], ARRAY_FILTER_USE_BOTH) === []);
$check('N the Kind filter names only registered kinds', array_filter(array_merge(...array_values(array_filter(SearchService::KIND_FILTERS))),
	static fn (string $k): bool => !$sk->has($k)) === []);
$check('N every core kind can be filtered to (folders with files)', array_diff($sk->kinds(), array_merge(['comment'], ...array_values(array_filter(SearchService::KIND_FILTERS)))) === []);
$check('N every core kind says where it opens', (static function (): bool
	{
	$k = (new \ReflectionProperty(SearchKinds::class, 'kinds'));

	return array_filter($k->getValue(SearchKinds::core()), static fn (array $d): bool => $d['place'] === null) === [];
	})());
$check('N a place that is not a site address is dropped', (static function (): bool
	{
	$k = new SearchKinds();
	$k->add('x', 'x', static fn () => [], static fn () => [], null, null, 'project_id',
		static fn (): array => [1 => ['url' => 'https://evil.example/'], 2 => ['url' => '//evil.example'], 3 => ['url' => '/ok/3', 'under' => 'in “A”'], 4 => ['url' => '/a"b']]);
	$pdo = new class extends \PDO
		{
		public function __construct()
			{
			}
		};

	return $k->places('x', $pdo, 1, [1, 2, 3, 4]) === [3 => ['url' => '/ok/3', 'under' => 'in “A”']];
	})());

// -------------------------------------------------------------- DB R

require $basePath . '/tests/c7-index.php';

// ---------------------------------------------------------- DB S B G

require $basePath . '/tests/c7-sweep.php';

// ------------------------------------------------------------- DB F

require $basePath . '/tests/c7-search.php';

// ------------------------------------------------------------------ end

echo 'c7-selftest (PHP ' . PHP_VERSION . "): {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
