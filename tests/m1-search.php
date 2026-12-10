<?php
declare(strict_types=1);

/**
 * M1 self-test, section AQ (M1 Part 10b step 20b): module rows in search,
 * and ModuleThing. Against the real database, in two throwaway accounts
 * removed at the end, with module tables made for the test by ModuleTables
 * (the site's own SQL) and dropped at the end. The rest (a module on the
 * site, searched through the real search page, off and on, a stranger and a
 * child) is 20e's, through real pages.
 *
 *   kinds    ModuleSearchKinds::register(): a table whose module.json says
 *            `search` is a kind of its own, after core's, in byte order; a
 *            table without `search`, or one missing a column the site adds
 *            (waiting for "Update its tables"), is not, and the second is
 *            said in the log; its facts (needs, link tables, page)
 *   read     the doc: title (its `shows`, #<id> when empty), text (the
 *            `search` columns in order, a `note` through Markdown), needs (the
 *            page's permission; item.view with an item), author, project,
 *            in the bin by its own mark or its item's; a row with no project
 *            or of another account is no doc; after(), places(), under()
 *   on rows  comments and files on a module row: grouped under it, needing
 *            comment.view or file.view and its page's permission, in the bin
 *            with it; a file opens on the row's page; core's kinds alone
 *            still leave them out
 *   sweep    a module's own line refreshes the row and what is on it; one
 *            of another module, or about a table not searched, nothing;
 *            module.row_restored and module.row_purged; through SearchSweep:
 *            add, rename (the comment's title follows), bin and restore (the
 *            comment and file follow), removed at once, purged
 *   marks    markKinds(): only module kinds, only from where an account has
 *            not got past; a build saves its place only if nobody moved it;
 *            a marked account reads module kinds again and never core's;
 *            forgetKinds(); ModuleSearchKinds::changed()
 *   scope    SearchService::combinationsWith(): a module row's permission
 *            with each combination of core's, never two of a module's
 *   thing    ModuleThing with stand-ins: kinds, facts, see() and its 404s,
 *            seen(), locked, mayClose, the three handles, href
 *
 * Run by bin/m1-selftest.php in a process of its own; prints FAIL lines
 * and, last, "AQ <passed> <failed>".
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';
require_once $basePath . '/core/lib/cbs/SheetHost.php';
require_once $basePath . '/tests/throwaway-accounts.php';

use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Comments\CommentThing;
use Bfm\Core\Container;
use Bfm\Core\Error\Logger;
use Bfm\Core\Files\FileThing;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Modules\ModuleManifest;
use Bfm\Core\Modules\ModuleTables;
use Bfm\Core\Modules\ModuleThing;
use Bfm\Core\Search\CoreSearchKinds;
use Bfm\Core\Search\ModuleSearchKinds;
use Bfm\Core\Search\SearchActions;
use Bfm\Core\Search\SearchIndexer;
use Bfm\Core\Search\SearchKinds;
use Bfm\Core\Search\SearchService;
use Bfm\Core\Search\SearchSweep;
use Bfm\Core\Tags\TagThing;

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
	echo '  FAIL  AQ ' . $name . ($detail !== '' ? '  (' . substr($detail, 0, 600) . ')' : '') . "\n";
	};

$throws = static function (\Closure $fn, string $class): bool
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

// ============================================================= module.json

$json = static function (array $tables, array $pagesExtra = []): string
	{
	return (string) json_encode([
		'id'          => 'zqsr',
		'name'        => 'ZQ Search',
		'version'     => '1.0.0',
		'core'        => '0.1.0',
		'permissions' => [
			['name' => 'zqsr.lesson.see', 'scope' => 'project', 'label' => 'See lessons', 'description' => 'Open a lesson.'],
			['name' => 'zqsr.note.see', 'scope' => 'project', 'label' => 'See notes', 'description' => 'Open a note.'],
			['name' => 'zqsr.lesson.edit', 'scope' => 'project', 'label' => 'Edit lessons', 'description' => 'Change a lesson.'],
			['name' => 'zqsr.lesson.add', 'scope' => 'project', 'label' => 'Add lessons', 'description' => 'Add a lesson.'],
			],
		'pages'       => array_merge([
			['path' => 'lesson/#', 'sheet' => 'lesson.cbs', 'kind' => 'project', 'permission' => 'zqsr.lesson.see', 'title' => 'Lesson', 'row' => 'lesson'],
			['path' => 'note/#', 'sheet' => 'note.cbs', 'kind' => 'project', 'permission' => 'zqsr.note.see', 'title' => 'Note', 'row' => 'note'],
			['path' => 'bare/#', 'sheet' => 'bare.cbs', 'kind' => 'project', 'permission' => 'zqsr.lesson.see', 'title' => 'Bare', 'row' => 'bare'],
			['path' => 'plain/#', 'sheet' => 'plain.cbs', 'kind' => 'project', 'permission' => 'zqsr.lesson.see', 'title' => 'Plain', 'row' => 'plain'],
			], $pagesExtra),
		'tables'      => $tables,
		]);
	};

$tables = [
	'lesson' => ['shows' => 'title', 'search' => ['summary', 'body'], 'page' => 'lesson/#', 'comments' => true, 'files' => true, 'label' => 'Lesson',
		'plural' => 'Lessons'],
	'note'   => ['shows' => 'title', 'search' => [], 'page' => 'note/#', 'label' => 'Note', 'plural' => 'Notes'],
	'bare'   => ['shows' => 'title', 'search' => [], 'page' => 'bare/#', 'label' => 'Bare', 'plural' => 'Bares'],
	'plain'  => ['shows' => 'title'],
	];

$read = ModuleManifest::read($json($tables), 'zqsr');
$manifest = $read['manifest'];
$check('manifest: the test module.json reads', $manifest !== null, json_encode($read['faults']));

if ($manifest === null)
	{
	echo 'AQ ' . $pass . ' ' . $fail . "\n";
	exit(1);
	}

// ================================================================ changed

$other = static function (array $t) use ($json): ?array
	{
	return ModuleManifest::read($json($t), 'zqsr')['manifest'];
	};

$same  = ModuleSearchKinds::changed('zqsr', $manifest, $manifest);
$check('changed: the same module.json marks nothing', $same === ['mark' => [], 'gone' => []], json_encode($same));

$t2 = $tables;
$t2['lesson']['shows'] = 'summary';
$c2 = ModuleSearchKinds::changed('zqsr', $manifest, $other($t2));
$check('changed: a new `shows` marks the kind', $c2 === ['mark' => ['zqsr_lesson'], 'gone' => []], json_encode($c2));

$t3 = $tables;
$t3['lesson']['search'] = ['body', 'summary'];
$c3 = ModuleSearchKinds::changed('zqsr', $manifest, $other($t3));
$check('changed: `search` in another order marks it (the text is read in that order)', $c3['mark'] === ['zqsr_lesson'], json_encode($c3));

$t4 = $tables;
unset($t4['note']['search']);
$c4 = ModuleSearchKinds::changed('zqsr', $manifest, $other($t4));
$check('changed: a table no longer searched is gone', $c4 === ['mark' => [], 'gone' => ['zqsr_note']], json_encode($c4));

$t5 = $tables;
$t5['plain']['search'] = [];
$t5['plain']['page']   = 'plain/#';
$t5['plain']['label']  = 'Plain';    // a searched table names its rows (P14-Q11 A, step 24c)
$t5['plain']['plural'] = 'Plains';
$c5 = ModuleSearchKinds::changed('zqsr', $manifest, $other($t5));
$check('changed: a table newly searched is marked', $c5 === ['mark' => ['zqsr_plain'], 'gone' => []], json_encode($c5));

$t6 = $tables;
$t6['lesson']['page'] = 'lesson2/#';
$c6 = ModuleSearchKinds::changed('zqsr', $manifest, ModuleManifest::read($json($t6,
	[['path' => 'lesson2/#', 'sheet' => 'lesson2.cbs', 'kind' => 'project', 'permission' => 'zqsr.lesson.edit', 'title' => 'Lesson', 'row' => 'lesson']]),
	'zqsr')['manifest']);
$check('changed: another page (with another permission) marks it', $c6['mark'] === ['zqsr_lesson'], json_encode($c6));

$c7 = ModuleSearchKinds::changed('zqsr', null, $manifest);
$check('changed: before not known marks every searched kind, in byte order', $c7 === ['mark' => ['zqsr_bare', 'zqsr_lesson', 'zqsr_note'], 'gone' => []],
	json_encode($c7));

// ================================================================== scope

$cw = SearchService::combinationsWith(['comment.view', 'item.view'], ['zqsr.lesson.see', 'zqsr.note.see']);
$check('scope: a module row\'s permission joins every combination of core\'s', in_array('zqsr.lesson.see', $cw, true)
	&& in_array('comment.view,zqsr.lesson.see', $cw, true) && in_array('comment.view,item.view,zqsr.lesson.see', $cw, true)
	&& in_array('', $cw, true) && in_array('comment.view,item.view', $cw, true), json_encode($cw));
$check('scope: never two module permissions together', array_filter($cw, static fn (string $n): bool => str_contains($n, 'zqsr.lesson.see')
	&& str_contains($n, 'zqsr.note.see')) === [], json_encode($cw));
$check('scope: 4 core combinations and 4 for each module permission', count($cw) === 12, (string) count($cw));
$check('scope: none held is core\'s alone', SearchService::combinationsWith(['item.view'], []) === SearchService::combinations(['item.view']));

// ================================================================== thing

$rowsSeen = [
	1 => ['id' => 1, 'course' => 10, 'title' => 'Volcano basics', 'comments_closed_at' => null],
	2 => ['id' => 2, 'course' => 10, 'title' => '', 'comments_closed_at' => '2026-10-30 12:00:00'],
	3 => ['id' => 3, 'course' => null, 'title' => 'Orphan', 'comments_closed_at' => null],
	4 => ['id' => 4, 'course' => 12, 'title' => 'In the archived one', 'comments_closed_at' => null],
	5 => ['id' => 5, 'course' => 13, 'title' => 'Where it may not be opened', 'comments_closed_at' => null],
	];
$broken = false;
$asked  = [];
$held   = ['zqsr.lesson.see' => [10, 12], 'zqsr.note.see' => [10], 'zqsr.lesson.edit' => [10], 'zqsr.lesson.add' => [12]];
$drawn  = ['zqsr' => $manifest];

$thing = new ModuleThing(
	static function () use (&$drawn): array { return $drawn; },
	static fn (string $m, string $t): array => ['title' => 'text', 'body' => 'note', 'summary' => 'text', 'course' => 'project', 'topic' => 'item'],
	static function (string $m, string $t, array $ids, array $columns) use (&$rowsSeen, &$broken, &$asked): array|false
		{
		$asked[] = [$m, $t, $ids, $columns];

		if ($broken)
			{
			return false;
			}

		$out = [];

		foreach ($ids as $id)
			{
			if (isset($rowsSeen[$id]))
				{
				$out[$id] = array_intersect_key($rowsSeen[$id], array_flip(array_merge(['id'], $columns)));
				}
			}

		return $out;
		},
	static fn (string $p, int $pid): bool => in_array($pid, $held[$p] ?? [], true),
	static fn (): array => [
		10 => ['id' => 10, 'parentId' => null, 'name' => 'English', 'archivedAt' => null],
		11 => ['id' => 11, 'parentId' => null, 'name' => 'Old year', 'archivedAt' => '2026-10-01 00:00:00'],
		12 => ['id' => 12, 'parentId' => 11, 'name' => 'Old English', 'archivedAt' => null],
		13 => ['id' => 13, 'parentId' => null, 'name' => 'Math', 'archivedAt' => null],
		],
	static fn (string $m): array => [
		'edit_lesson' => ['kind' => 'change', 'table' => 'lesson', 'allow' => 'zqsr.lesson.edit'],
		'add_lesson'  => ['kind' => 'add', 'table' => 'lesson', 'allow' => 'zqsr.lesson.add'],
		'drop_note'   => ['kind' => 'remove', 'table' => 'note', 'allow' => 'zqsr.note.see'],
		],
	);

$check('thing: the kinds drawn here, sorted (a table taking nothing is not one)', $thing->kinds() === ['zqsr_bare', 'zqsr_lesson', 'zqsr_note'],
	json_encode($thing->kinds()));
$check('thing: by what they take', $thing->kinds('comments') === ['zqsr_lesson'] && $thing->kinds('files') === ['zqsr_lesson']
	&& $thing->kinds('tags') === [] && $thing->kinds('search') === ['zqsr_bare', 'zqsr_lesson', 'zqsr_note']);
$check('thing: anything else to take is refused', $throws(static fn () => $thing->kinds('notes'), \InvalidArgumentException::class));

$f = $thing->facts('zqsr_lesson');
$check('thing: facts from module.json', $f !== null && $f['module'] === 'zqsr' && $f['table'] === 'lesson' && $f['page'] === 'lesson/#'
	&& $f['permission'] === 'zqsr.lesson.see' && $f['noun'] === 'Lesson' && $f['shows'] === 'title' && $f['takes'] === ['search', 'comments', 'files'],
	json_encode($f));
$check('thing: no facts for a table taking nothing, a kind of no table, or a bad name', $thing->facts('zqsr_plain') === null
	&& $thing->facts('zqsr_nothing') === null && $thing->facts('Zqsr_lesson') === null && $thing->facts('zqsrlesson') === null);

$r = $thing->see('zqsr_lesson', 1);
$check('thing: see() a row the reader may open', $r === ['kind' => 'zqsr_lesson', 'id' => 1, 'projectId' => 10, 'title' => 'Volcano basics',
	'closedAt' => null, 'url' => '/projects/10/zqsr/lesson/1'], json_encode($r));
$check('thing: ...through the host\'s read, asking for its project, shows and closing columns',
	($asked[count($asked) - 1] ?? null) === ['zqsr', 'lesson', [1], ['course', 'title', 'comments_closed_at']], json_encode(end($asked)));

$r2 = $thing->see('zqsr_lesson', 2);
$check('thing: an empty `shows` is #<id>; closed comments say when', $r2['title'] === '#2' && $r2['closedAt'] === '2026-10-30 12:00:00',
	json_encode($r2));
$check('thing: 404 for a row the host does not reach', $throws(static fn () => $thing->see('zqsr_lesson', 99), NotFound::class));
$check('thing: 404 for a row with no project', $throws(static fn () => $thing->see('zqsr_lesson', 3), NotFound::class));
$check('thing: 404 where the reader lacks the page\'s permission', $throws(static fn () => $thing->see('zqsr_lesson', 5), NotFound::class));
$check('thing: 404 for a kind not drawn, or a number below 1', $throws(static fn () => $thing->see('zqsr_plain', 1), NotFound::class)
	&& $throws(static fn () => $thing->see('zqsr_lesson', 0), NotFound::class));

$broken = true;
$check('thing: a row that cannot be read is a fault, not a 404', $throws(static fn () => $thing->see('zqsr_lesson', 1), \RuntimeException::class)
	&& !$throws(static fn () => $thing->see('zqsr_lesson', 1), NotFound::class));
$check('thing: ...and seen() says so too', $throws(static fn () => $thing->seen('zqsr_lesson', [1]), \RuntimeException::class));
$broken = false;

$check('thing: seen() keeps, in order, the rows the reader may open', $thing->seen('zqsr_lesson', [5, 4, 3, 2, 1, 99, 2]) === [4, 2, 1],
	json_encode($thing->seen('zqsr_lesson', [5, 4, 3, 2, 1, 99, 2])));
$check('thing: seen() of a kind not drawn here is none', $thing->seen('zqsr_plain', [1, 2]) === [] && $thing->seen('zqsr_lesson', []) === []);

$check('thing: not locked in an open project', $thing->lockedReason(10, 'comment on it') === null);
$check('thing: locked in an archived one, in core\'s words', $thing->lockedReason(11, 'comment on it') === 'This project is archived. Unarchive it to comment on it.');
$check('thing: ...and under one', $thing->lockedReason(12, 'change its tags') === 'This project is archived with "Old year". Unarchive that to change its tags.');

$check('thing: mayClose for the allow of a change action on the table', $thing->mayClose('zqsr_lesson', 10));
$check('thing: not for an add action\'s allow', !$thing->mayClose('zqsr_lesson', 12));
$check('thing: a remove action\'s allow on its own table', $thing->mayClose('zqsr_note', 10) && !$thing->mayClose('zqsr_note', 13));

$ct = $thing->commentThing('zqsr_lesson', 1);
$check('thing: the comment handle', $ct instanceof CommentThing && $ct->kind === 'zqsr_lesson' && $ct->id === 1 && $ct->projectId === 10
	&& $ct->title === 'Volcano basics' && $ct->closedAt === null && $ct->mayClose && $ct->lockedReason === null);
$ct4 = $thing->commentThing('zqsr_lesson', 4);
$check('thing: ...locked in an archived project, and no close there', $ct4->lockedReason !== null && !$ct4->mayClose);
$ft = $thing->fileThing('zqsr_lesson', 4);
$tt = $thing->tagThing('zqsr_lesson', 1);
$check('thing: the file and tag handles', $ft instanceof FileThing && $ft->kind === 'zqsr_lesson' && $ft->id === 4 && $ft->projectId === 12
	&& str_contains((string) $ft->lockedReason, 'Unarchive that') && $tt instanceof TagThing && $tt->title === 'Volcano basics' && $tt->lockedReason === null);
$check('thing: a handle for a row the reader may not open is a 404', $throws(static fn () => $thing->commentThing('zqsr_lesson', 5), NotFound::class));
$check('thing: href is the search side\'s', ModuleThing::href('zqsr', 'lesson/#', 7, 42) === (ModuleSearchKinds::href('zqsr', 'lesson/#'))(7, 42)
	&& ModuleThing::href('zqsr', '#', 7, 42) === '/projects/7/zqsr/42');

$drawn = [];
$off   = new ModuleThing(static fn (): array => [], static fn (string $m, string $t): array => [], static fn (): array => [],
	static fn (string $p, int $pid): bool => true, static fn (): array => [], static fn (string $m): array => []);
$check('thing: a module off here has no kinds, sees no row, and 404s', $off->kinds() === [] && $off->seen('zqsr_lesson', [1]) === []
	&& $throws(static fn () => $off->see('zqsr_lesson', 1), NotFound::class));

// ============================================================ the database

$cfg = bfm_config();
$c   = new Container();
((require $basePath . '/core/services.php')($cfg))($c);
$pdo    = $c->get(\PDO::class);
$logger = $c->get(Logger::class);

$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
	{
	$s = $pdo->prepare($sql);
	$s->execute($p);
	return $s;
	};
$ins = static function (string $sql, array $p) use ($pdo): int
	{
	$pdo->prepare($sql)->execute($p);
	return (int) $pdo->lastInsertId();
	};

$a       = null;
$b       = null;
$lockA   = null;
$made    = [];
$dropAll = static function () use ($pdo, &$made): void
	{
	$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

	foreach (array_reverse($made) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
	};

try
	{
	// A run stopped part-way may have left its tables: gone first.
	$made = ['m_zqsr_lesson', 'm_zqsr_note', 'm_zqsr_bare', 'm_zqsr_lesson_comments', 'm_zqsr_lesson_seen', 'm_zqsr_lesson_files',
		'm_zqsr_lesson_follows'];
	$dropAll();
	$made = [];

	// The real sweep (BFM Cron) must not build the test's account while the
	// checks run: it is made inside a transaction and its search lock is
	// held to the end (c7's method). Named locks are taken again by the
	// session that holds them, so this test's own sweeps get it.
	$pdo->beginTransaction();
	$a     = $ins('INSERT INTO accounts (name, slug, created_at) VALUES (?, ?, NOW())', ['m1-search', 'selftest-' . bin2hex(random_bytes(4))]);
	$lockA = (new SearchIndexer($pdo, SearchKinds::core()))->lockName($a);
	$got   = $q('SELECT GET_LOCK(?, 10)', [$lockA])->fetchColumn();
	$pdo->commit();
	$check('setup: the test holds its account\'s search lock', (int) $got === 1);

	$b    = $ins('INSERT INTO accounts (name, slug, created_at) VALUES (?, ?, NOW())', ['m1-search-b', 'selftest-' . bin2hex(random_bytes(4))]);
	$keys = bfm_selftest_seed($pdo, $a);
	bfm_selftest_seed($pdo, $b);

	$pat = $ins('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
		. ' VALUES (?, ?, ?, ?, ?, 0, 1, NOW())', [$a, 'pat@m1search.local', 'Pat', PasswordHasher::hash('Unused-pass-9x'), $keys['full']]);

	$project = static fn (int $acc, string $name): int => $ins(
		'INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, NULL, ?, ?, NULL, NOW())', [$acc, $name, '']);
	$p1 = $project($a, 'English');
	$pb = $project($b, 'Elsewhere');
	$i1 = $ins('INSERT INTO items (account_id, project_id, parent_id, level, title, notes, position, created_by_id, created_at) VALUES (?, ?, NULL, 1, ?, NULL, 1, ?, NOW())',
		[$a, $p1, 'Unit 1', $pat]);
	$i2 = $ins('INSERT INTO items (account_id, project_id, parent_id, level, title, notes, position, created_by_id, created_at, deleted_at) VALUES (?, ?, NULL, 1, ?, NULL, 2, ?, NOW(), NOW())',
		[$a, $p1, 'Unit 2 (binned)', $pat]);

	// ------------------------------------------------------ the tables
	$blocks = [
		['kind' => 'table', 'name' => 'lesson', 'version' => null, 'owned' => false, 'columns' => [
			['name' => 'title', 'type' => 'text', 'size' => 200], ['name' => 'body', 'type' => 'note'],
			['name' => 'summary', 'type' => 'text', 'size' => 500], ['name' => 'course', 'type' => 'project'], ['name' => 'topic', 'type' => 'item'],
			]],
		['kind' => 'table', 'name' => 'note', 'version' => null, 'owned' => false, 'columns' => [
			['name' => 'title', 'type' => 'text', 'size' => 100], ['name' => 'course', 'type' => 'project'],
			]],
		];
	$steps = ModuleTables::steps($blocks, ['lesson' => ['comments' => true, 'tags' => false, 'files' => true, 'follows' => true]]);
	$sql   = ModuleTables::sql('zqsr', $steps, $c->get(\Bfm\Core\Db\Platform::class)->tableOptions());

	foreach ($steps as $step)
		{
		if (($step['site'] ?? null) !== null && isset(ModuleTables::EVERY_TABLE[$step['site']]))
			{
			continue;
			}

		$name = 'm_zqsr_' . $step['table'] . (isset(ModuleTables::LINKS[$step['site'] ?? '']) ? ModuleTables::LINKS[$step['site']] : '');

		if (!in_array($name, $made, true))
			{
			$made[] = $name;
			}

		$pdo->exec($sql[$step['name']]);
		}

	// A table made before the site added `added_by_id` (no `+added`).
	$pdo->exec('CREATE TABLE `m_zqsr_bare` (`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `account_id` BIGINT UNSIGNED NOT NULL,'
		. ' `title` VARCHAR(100) NULL, `course` BIGINT UNSIGNED NULL, `deleted_at` DATETIME NULL, `created_at` DATETIME NOT NULL,'
		. ' `updated_at` DATETIME NULL) ENGINE=InnoDB');
	$made[] = 'm_zqsr_bare';

	$check('setup: the lesson table and its link tables are made', count(array_intersect(['m_zqsr_lesson', 'm_zqsr_lesson_comments',
		'm_zqsr_lesson_files', 'm_zqsr_note'], $made)) === 4, json_encode($made));

	// ------------------------------------------------------ registered
	$logged = [];
	$kinds  = SearchKinds::core();
	$kinds->later(static function (SearchKinds $k) use ($pdo, $manifest, &$logged): void
		{
		ModuleSearchKinds::register($k, $pdo, ['zqsr' => $manifest], static function (string $l) use (&$logged): void { $logged[] = $l; });
		});

	$check('kinds: added the first time the list is asked', $logged === [] && $kinds->has('zqsr_lesson'));
	$check('kinds: after core\'s, in byte order', $kinds->kinds() === array_merge(CoreSearchKinds::KINDS, ['zqsr_lesson', 'zqsr_note']),
		json_encode($kinds->kinds()));
	$check('kinds: a table missing a column the site adds is left out, and said', !$kinds->has('zqsr_bare') && count($logged) === 1
		&& str_contains($logged[0], 'zqsr_bare') && str_contains($logged[0], 'added_by_id'), json_encode($logged));
	$check('kinds: a table without `search` is not one, and nothing is said of it', !$kinds->has('zqsr_plain')
		&& !str_contains(implode(' ', $logged), 'plain'));
	$check('kinds: its noun is its row page\'s title; its table and project column', $kinds->noun('zqsr_lesson') === 'Lesson'
		&& $kinds->table('zqsr_lesson') === 'm_zqsr_lesson' && $kinds->projectColumn('zqsr_lesson') === 'course');

	$mf = $kinds->moduleOf('zqsr_lesson');
	$check('kinds: its facts', $mf !== null && $mf['module'] === 'zqsr' && $mf['table'] === 'm_zqsr_lesson' && $mf['title'] === 'title'
		&& $mf['needs'] === ['zqsr.lesson.see'] && $mf['comments'] === 'm_zqsr_lesson_comments' && $mf['files'] === 'm_zqsr_lesson_files'
		&& ($mf['href'])(5, 9) === '/projects/5/zqsr/lesson/9', json_encode(array_diff_key((array) $mf, ['href' => 1])));
	$nf = $kinds->moduleOf('zqsr_note');
	$check('kinds: a table taking no comments or files has no link tables', $nf !== null && $nf['comments'] === null && $nf['files'] === null,
		json_encode(array_diff_key((array) $nf, ['href' => 1])));
	$check('kinds: core\'s are not modules\'; module needs, sorted', $kinds->moduleOf('item') === null
		&& $kinds->moduleKinds() === ['zqsr_lesson', 'zqsr_note'] && $kinds->moduleNeeds() === ['zqsr.lesson.see', 'zqsr.note.see']);

	$wrong = SearchKinds::core();
	$wrongLog = [];
	$t9 = $tables;
	$t9['note']['search'] = ['course'];
	ModuleSearchKinds::register($wrong, $pdo, ['zqsr' => (array) $other($t9)], static function (string $l) use (&$wrongLog): void { $wrongLog[] = $l; });
	$check('kinds: a `search` column that is not text or note leaves the kind out, said', !$wrong->has('zqsr_note') && $wrong->has('zqsr_lesson')
		&& str_contains(implode(' ', $wrongLog), '`course`'), json_encode($wrongLog));

	// ------------------------------------------------------ rows
	$lesson = static fn (int $acc, string $title, ?int $course, ?int $topic = null, string $summary = '', string $body = '', ?string $binned = null)
		=> $ins('INSERT INTO m_zqsr_lesson (account_id, title, body, summary, course, topic, added_by_id, deleted_at, created_at, updated_at)'
			. ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())', [$acc, $title, $body, $summary, $course, $topic, $acc === $a ? $pat : null, $binned]);

	$l1 = $lesson($a, 'Volcano basics', $p1, $i1, 'Lava and ash', "**Magma** rises\n\n- through vents");
	$l2 = $lesson($a, '', $p1, null, 'quiet');
	$l3 = $lesson($a, 'Orphan', null);
	$l4 = $lesson($a, 'Binned lesson', $p1, null, '', '', '2026-10-30 10:00:00');
	$l5 = $lesson($a, 'On a binned item', $p1, $i2);
	$l6 = $lesson($b, 'Another account', $pb);
	$n1 = $ins('INSERT INTO m_zqsr_note (account_id, title, course, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())',
		[$a, 'Field note', $p1, $pat]);

	$docs = $kinds->read('zqsr_lesson', $pdo, $a, [$l1, $l2, $l3, $l4, $l5, $l6]);
	$d1   = isset($docs[$l1]) ? SearchIndexer::checked('zqsr_lesson', $l1, $docs[$l1]) : null;
	$docIds = array_keys($docs);
	sort($docIds);
	$check('read: a doc per row with a project, of this account only', $docIds === [$l1, $l2, $l4, $l5], json_encode($docIds));
	$check('read: titled by `shows`, its words searched; grouped as itself', $d1 !== null && $d1['title'] === 'Volcano basics' && $d1['titleWords']
		&& $d1['groupKind'] === 'zqsr_lesson' && $d1['groupId'] === $l1, json_encode($d1));
	$check('read: text is the `search` columns in order, a note through Markdown', $d1 !== null
		&& str_starts_with($d1['text'], 'Lava and ash') && str_contains($d1['text'], 'Magma rises') && !str_contains($d1['text'], '**'),
		json_encode($d1['text'] ?? null));
	$check('read: needs the page\'s permission, and item.view with an item; author and project', $d1 !== null
		&& $d1['needs'] === 'item.view,zqsr.lesson.see' && $d1['authorId'] === $pat && $d1['projectId'] === $p1 && !$d1['done'] && !$d1['inBin']
		&& preg_match('/\A\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\z/', $d1['changedAt']) === 1, json_encode($d1));
	$d2 = SearchIndexer::checked('zqsr_lesson', $l2, $docs[$l2]);
	$check('read: an empty `shows` is #<id>; no item, no item.view', $d2['title'] === '#' . $l2 && $d2['needs'] === 'zqsr.lesson.see', json_encode($d2));
	$check('read: in the bin by its own mark, or by its item\'s', $docs[$l4]['inBin'] === true && $docs[$l5]['inBin'] === true
		&& $docs[$l2]['inBin'] === false);
	$check('read: a note table\'s doc is its title alone', ($kinds->read('zqsr_note', $pdo, $a, [$n1])[$n1]['text'] ?? 'x') === '');

	$check('after: rows with a project, in id order', $kinds->after('zqsr_lesson', $pdo, $a, 0, 100) === [$l1, $l2, $l4, $l5]
		&& $kinds->after('zqsr_lesson', $pdo, $a, $l2, 1) === [$l4], json_encode($kinds->after('zqsr_lesson', $pdo, $a, 0, 100)));

	$places = $kinds->places('zqsr_lesson', $pdo, $a, [$l1, $l3, $l6]);
	$check('places: the row page in its project; none for a row with no project or of another account',
		$places === [$l1 => ['url' => '/projects/' . $p1 . '/zqsr/lesson/' . $l1, 'under' => null]], json_encode($places));

	// ------------------------------------------------------ on rows
	$comment = static fn (int $pid, string $body): int => $ins(
		'INSERT INTO comments (account_id, kind, project_id, body, author_id, created_at) VALUES (?, ?, ?, ?, ?, NOW())', [$a, 'zqsr_lesson', $pid, $body, $pat]);
	$c1 = $comment($p1, 'A good point about **volcanoes**');
	$c2 = $comment($p1, 'On the binned lesson');
	$q('INSERT INTO m_zqsr_lesson_comments (account_id, comment_id, kind, row_id) VALUES (?, ?, ?, ?)', [$a, $c1, 'zqsr_lesson', $l1]);
	$q('INSERT INTO m_zqsr_lesson_comments (account_id, comment_id, kind, row_id) VALUES (?, ?, ?, ?)', [$a, $c2, 'zqsr_lesson', $l4]);
	$f1 = $ins('INSERT INTO files (account_id, kind, project_id, folder_id, name, author_id, created_at) VALUES (?, ?, ?, NULL, ?, ?, NOW())',
		[$a, 'zqsr_lesson', $p1, 'crater-map.pdf', $pat]);
	$q('INSERT INTO m_zqsr_lesson_files (account_id, file_id, kind, row_id) VALUES (?, ?, ?, ?)', [$a, $f1, 'zqsr_lesson', $l1]);

	$check('under: a row\'s comments and files', $kinds->under('zqsr_lesson', $pdo, $a, [$l1]) === ['comment' => [$c1], 'file' => [$f1]],
		json_encode($kinds->under('zqsr_lesson', $pdo, $a, [$l1])));
	$check('under: a table taking neither has nothing under it', $kinds->under('zqsr_note', $pdo, $a, [$n1]) === []);

	$cd = $kinds->read('comment', $pdo, $a, [$c1, $c2]);
	$c1d = isset($cd[$c1]) ? SearchIndexer::checked('comment', $c1, $cd[$c1]) : null;
	$check('on rows: a comment on a module row is grouped under it, named by it', $c1d !== null && $c1d['groupKind'] === 'zqsr_lesson'
		&& $c1d['groupId'] === $l1 && $c1d['title'] === 'Volcano basics' && !$c1d['titleWords'] && str_contains($c1d['text'], 'volcanoes'),
		json_encode($c1d));
	$check('on rows: it needs comment.view and the row page\'s permission', $c1d !== null && $c1d['needs'] === 'comment.view,zqsr.lesson.see');
	$check('on rows: in the bin with its row', ($cd[$c2]['inBin'] ?? null) === true && ($cd[$c1]['inBin'] ?? null) === false);
	$check('on rows: core\'s kinds alone still leave it out', SearchKinds::core()->read('comment', $pdo, $a, [$c1]) === []);

	$fd  = $kinds->read('file', $pdo, $a, [$f1]);
	$f1d = isset($fd[$f1]) ? SearchIndexer::checked('file', $f1, $fd[$f1]) : null;
	$check('on rows: a file on a module row is found as itself, needing file.view and the page\'s permission', $f1d !== null
		&& $f1d['groupKind'] === 'file' && $f1d['title'] === 'crater-map.pdf' && $f1d['needs'] === 'file.view,zqsr.lesson.see' && !$f1d['inBin'],
		json_encode($f1d));
	$fp = $kinds->places('file', $pdo, $a, [$f1]);
	$check('on rows: it opens on the row\'s page, "on" the row', $fp === [$f1 => ['url' => '/projects/' . $p1 . '/zqsr/lesson/' . $l1,
		'under' => 'on “Volcano basics”']], json_encode($fp));
	$check('on rows: core\'s kinds alone leave the file out', SearchKinds::core()->read('file', $pdo, $a, [$f1]) === []);

	// ------------------------------------------------------ the sweep's rules
	$actions = new SearchActions();
	$e = static fn (string $action, string $type, ?int $id, ?int $pid = null): array
		=> ['action' => $action, 'targetType' => $type, 'targetId' => $id, 'projectId' => $pid, 'details' => []];

	$w = $actions->work($e('zqsr.lesson.added', 'zqsr_lesson', $l1, $p1), $kinds);
	$check('rules: a module\'s own line refreshes the row and what is on it', $w['tree'] === ['zqsr_lesson' => [$l1]] && $w['thing'] === []
		&& $w['gone'] === [], json_encode($w));
	$check('rules: ...whatever its words say', $actions->work($e('zqsr.lesson.removed', 'zqsr_lesson', $l1, $p1), $kinds)['tree']
		=== ['zqsr_lesson' => [$l1]]);
	$check('rules: a line named for another module refreshes nothing', SearchActions::isEmpty($actions->work($e('zqsx.lesson.added', 'zqsr_lesson', $l1), $kinds)));
	$check('rules: a line about a table not searched refreshes nothing', SearchActions::isEmpty($actions->work($e('zqsr.plain.added', 'zqsr_plain', 1), $kinds)));
	$check('rules: with core\'s kinds alone, a module line refreshes nothing',
		SearchActions::isEmpty($actions->work($e('zqsr.lesson.added', 'zqsr_lesson', $l1), SearchKinds::core())));
	$check('rules: module.row_restored refreshes the row and what is on it', $actions->rule('module.row_restored') === 'tree'
		&& $actions->work($e('module.row_restored', 'zqsr_lesson', $l4, $p1), $kinds)['tree'] === ['zqsr_lesson' => [$l4]]);
	$wg = $actions->work($e('module.row_purged', 'zqsr_lesson', 999, $p1), $kinds);
	$check('rules: module.row_purged is gone: the row, and the project\'s rows whose thing is gone', $actions->rule('module.row_purged') === 'gone'
		&& $wg['thing'] === ['zqsr_lesson' => [999]] && $wg['gone'] === [$p1], json_encode($wg));
	$check('rules: core\'s lines are as they were', $actions->work($e('item.created', 'item', $i1, $p1), $kinds)['thing'] === ['item' => [$i1]]);

	// ------------------------------------------------------ through the sweep
	$ix    = new SearchIndexer($pdo, $kinds);
	$sweep = new SearchSweep($pdo, $ix, $actions, $logger);
	$run   = static fn (): array => $sweep->runAccount($a, null, true, 5);
	$doc   = static fn (string $kind, int $id): array|false => $q('SELECT * FROM search_docs WHERE account_id = ? AND kind = ? AND thing_id = ?',
		[$a, $kind, $id])->fetch(\PDO::FETCH_ASSOC);
	$log   = static fn (string $action, string $type, int $id, ?int $pid): int => $ins(
		"INSERT INTO activity_log (account_id, actor_label, action, target_type, target_id, project_id, created_at) VALUES (?, 'm1-search', ?, ?, ?, ?, NOW())",
		[$a, $action, $type, $id, $pid]);
	$state = static fn (): array|false => $q('SELECT * FROM search_state WHERE account_id = ?', [$a])->fetch(\PDO::FETCH_ASSOC);

	$r = $run();
	$check('sweep: a new account is built, module rows with it', ($state()['building'] ?? '') === 'no' && $doc('zqsr_lesson', $l1) !== false
		&& $doc('zqsr_note', $n1) !== false && $doc('comment', $c1) !== false && $doc('file', $f1) !== false, json_encode($r));
	$check('sweep: no doc for a row with no project; a binned row is marked', $doc('zqsr_lesson', $l3) === false
		&& (int) ($doc('zqsr_lesson', $l4)['in_bin'] ?? 0) === 1);
	$check('sweep: the stored row as read', ($doc('zqsr_lesson', $l1)['needs'] ?? '') === 'item.view,zqsr.lesson.see'
		&& (int) ($doc('zqsr_lesson', $l1)['author_id'] ?? 0) === $pat && ($doc('comment', $c1)['group_kind'] ?? '') === 'zqsr_lesson');

	$l7 = $lesson($a, 'Plate tectonics', $p1, null, 'Continents drift');
	$log('zqsr.lesson.added', 'zqsr_lesson', $l7, $p1);
	$run();
	$check('sweep: an add is found', ($doc('zqsr_lesson', $l7)['title'] ?? '') === 'Plate tectonics');

	$q('UPDATE m_zqsr_lesson SET title = ? WHERE id = ?', ['Volcanoes', $l1]);
	$log('zqsr.lesson.changed', 'zqsr_lesson', $l1, $p1);
	$run();
	$check('sweep: a change renames the row, and the comment on it follows', ($doc('zqsr_lesson', $l1)['title'] ?? '') === 'Volcanoes'
		&& ($doc('comment', $c1)['title'] ?? '') === 'Volcanoes');

	$q('UPDATE m_zqsr_lesson SET deleted_at = NOW() WHERE id = ?', [$l1]);
	$log('zqsr.lesson.removed', 'zqsr_lesson', $l1, $p1);
	$run();
	$check('sweep: binned, the row, its comment and its file are in the bin', (int) ($doc('zqsr_lesson', $l1)['in_bin'] ?? 0) === 1
		&& (int) ($doc('comment', $c1)['in_bin'] ?? 0) === 1 && (int) ($doc('file', $f1)['in_bin'] ?? 0) === 1);

	$q('UPDATE m_zqsr_lesson SET deleted_at = NULL WHERE id = ?', [$l1]);
	$log('module.row_restored', 'zqsr_lesson', $l1, $p1);
	$run();
	$check('sweep: restored, all three come back', (int) ($doc('zqsr_lesson', $l1)['in_bin'] ?? 1) === 0
		&& (int) ($doc('comment', $c1)['in_bin'] ?? 1) === 0 && (int) ($doc('file', $f1)['in_bin'] ?? 1) === 0);

	$q('DELETE FROM m_zqsr_lesson WHERE id = ?', [$l7]);
	$log('zqsr.lesson.removed', 'zqsr_lesson', $l7, $p1);
	$run();
	$check('sweep: a row removed at once loses its entry', $doc('zqsr_lesson', $l7) === false);

	$q('DELETE FROM m_zqsr_lesson WHERE id = ?', [$l2]);
	$log('module.row_purged', 'zqsr_lesson', $l2, $p1);
	$run();
	$check('sweep: a row deleted for good loses its entry', $doc('zqsr_lesson', $l2) === false && $doc('zqsr_lesson', $l1) !== false);

	// ------------------------------------------------------ marks
	$set = static fn (string $building, ?string $kind, ?int $after) => $q(
		'UPDATE search_state SET building = ?, build_kind = ?, build_after_id = ? WHERE account_id = ?', [$building, $kind, $after, $a]);
	$st  = static fn (): array => [(string) ($state()['building'] ?? ''), $state()['build_kind'] ?? null, $state()['build_after_id'] === null ? null : (int) $state()['build_after_id']];

	$set('no', null, null);
	$moved = $sweep->markKinds(['zqsr_note', 'zqsr_lesson'], [$a]);
	$check('marks: an account not building builds from the first marked kind', $moved === 1 && $st() === ['yes', 'zqsr_lesson', 0], json_encode($st()));

	$set('yes', 'item', 5);
	$sweep->markKinds(['zqsr_lesson'], [$a]);
	$check('marks: one building at a core kind is left (it will get there)', $st() === ['yes', 'item', 5], json_encode($st()));

	$set('yes', null, 0);
	$sweep->markKinds(['zqsr_lesson'], [$a]);
	$check('marks: one building from the start is left', $st() === ['yes', null, 0], json_encode($st()));

	$set('yes', 'zqsr_note', 7);
	$sweep->markKinds(['zqsr_lesson'], [$a]);
	$check('marks: one past the marked kind goes back to it', $st() === ['yes', 'zqsr_lesson', 0], json_encode($st()));

	$set('yes', 'zqsr_lesson', 3);
	$sweep->markKinds(['zqsr_note'], [$a]);
	$check('marks: one not yet at the marked kind is left', $st() === ['yes', 'zqsr_lesson', 3], json_encode($st()));

	$check('marks: a core kind is refused, and nothing changes', $throws(static fn () => $sweep->markKinds(['item'], [$a]), \InvalidArgumentException::class)
		&& $st() === ['yes', 'zqsr_lesson', 3]);
	$check('marks: no kinds, or no accounts, move nothing', $sweep->markKinds([], [$a]) === 0 && $sweep->markKinds(['zqsr_lesson'], []) === 0);

	$save = new \ReflectionMethod($sweep, 'saveBuild');
	$check('marks: a build whose place was moved meanwhile does not save over it',
		$save->invoke($sweep, $a, 'zqsr_lesson', 99, ['zqsr_note', 7]) === false && $st() === ['yes', 'zqsr_lesson', 3]);
	$check('marks: ...and saves when it was not', $save->invoke($sweep, $a, 'zqsr_lesson', 99, ['zqsr_lesson', 3]) === true
		&& $st() === ['yes', 'zqsr_lesson', 99]);

	// A marked build reads module kinds again, never core's.
	$q('UPDATE search_docs SET title = ? WHERE account_id = ? AND kind = ? AND thing_id = ?', ['stale', $a, 'item', $i1]);
	$q('UPDATE search_docs SET title = ? WHERE account_id = ? AND kind = ? AND thing_id = ?', ['stale', $a, 'zqsr_lesson', $l1]);
	$set('no', null, null);
	$sweep->markKinds(['zqsr_lesson'], [$a]);
	$r = $run();
	$check('marks: the marked kind is read again and the build ends', ($doc('zqsr_lesson', $l1)['title'] ?? '') === 'Volcanoes'
		&& $st() === ['no', null, null], json_encode([$r, $st()]));
	$check('marks: core\'s kinds are not read again', ($doc('item', $i1)['title'] ?? '') === 'stale', (string) ($doc('item', $i1)['title'] ?? ''));
	$q('UPDATE search_docs SET title = ? WHERE account_id = ? AND kind = ? AND thing_id = ?', ['Unit 1', $a, 'item', $i1]);

	$gone = $sweep->forgetKinds(['zqsr_note']);
	$check('marks: forgetKinds removes a kind\'s rows', $gone >= 1 && $doc('zqsr_note', $n1) === false && $doc('zqsr_lesson', $l1) !== false);
	$check('marks: ...never core\'s', $throws(static fn () => $sweep->forgetKinds(['comment']), \InvalidArgumentException::class));
	}
catch (\Throwable $e)
	{
	$check('the database checks ran', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
	}
finally
	{
	try
		{
		$dropAll();

		foreach ([$a, $b] as $acc)
			{
			if ($acc !== null)
				{
				bfm_selftest_purge($pdo, $acc);
				$pdo->prepare('DELETE FROM accounts WHERE id = ?')->execute([$acc]);
				}
			}

		if ($lockA !== null)
			{
			$q('SELECT RELEASE_LOCK(?)', [$lockA]);
			}
		}
	catch (\Throwable $e)
		{
		$check('cleanup: the test tables and accounts were removed', false, get_class($e) . ': ' . $e->getMessage());
		}
	}

echo 'AQ ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
