<?php
declare(strict_types=1);

/**
 * M1 self-test, section AR (M1 Part 10b step 20c): comments and files on
 * module rows. What can be checked below the real pages; the module on the
 * site, commented on, attached to, binned, restored and purged through real
 * pages by an Owner, a member, a stranger and a child is 20e's.
 *
 *   kinds    CommentKinds and FileKinds: a module kind added by later(),
 *            only when a kind core does not hold is asked for (or the whole
 *            list); its own project column; linkKinds() carries it
 *   paths    a module row's own address (comments_thing_path), its upload
 *            address, where a file on it (or on a comment on it) is shown;
 *            core's unchanged; the routes match; `rows` is a word modules
 *            cannot take
 *   parts    SheetHostBfm::thing(): drawn by the closure handed in, a fault
 *            without one or when it gives back no markup
 *   feed     FeedService's reading of a line on a module row (onModuleRow)
 *   purges   on MariaDB, in a throwaway account, with module tables made by
 *            ModuleTables (the site's own SQL) and dropped after:
 *            ModuleThingPurger finds the tables things hang on; the database
 *            refuses to remove a row with a comment or a file; purgeRows()
 *            removes its comments (with the files on them) and its files, so
 *            it then goes; the project purge, an item's purge (the item in
 *            another project than the row) and the cleanup job's purge of a
 *            binned row each succeed with comments and files on the row;
 *            CommentStore::projectsOf() and FileStore::linkProblems() and
 *            stateOf() with a module table's own project column
 *
 * Run by bin/m1-selftest.php in a process of its own; prints FAIL lines
 * and, last, "AR <passed> <failed>".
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
require_once $basePath . '/core/pages/comments.php';
require_once $basePath . '/core/pages/files.php';

use Bfm\Core\Comments\CommentKinds;
use Bfm\Core\Comments\CommentThing;
use Bfm\Core\Container;
use Bfm\Core\Files\FileKinds;
use Bfm\Core\Files\FileThing;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Router;
use Bfm\Core\Log\FeedService;
use Bfm\Core\Modules\SheetHostBfm;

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
	echo '  FAIL  AR ' . $name . ($detail !== '' ? '  (' . substr($detail, 0, 600) . ')' : '') . "\n";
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

// ================================================================== kinds

$noComment = static fn (int $id): CommentThing => throw new NotFound();
$noFile    = static fn (int $id): FileThing => throw new NotFound();

$ran = 0;
$ck  = CommentKinds::core($noComment, $noComment, static function (int $id): void {}, $noComment);
$ck->later(static function (CommentKinds $k) use (&$ran): void
	{
	$ran++;
	$k->add('zqth_lesson', 'lesson', 'm_zqth_lesson', 'm_zqth_lesson_comments', 'row_id', 'm_zqth_lesson_seen', ['zqth.lesson.see'],
		static fn (int $id): CommentThing => new CommentThing('zqth_lesson', $id, 10, 'Lesson ' . $id, null, false, null), null, null, 'course');
	});

$check('kinds: a core kind asked for runs no adder', $ck->has('item') && $ck->get('discussion')['table'] === 'discussions' && $ran === 0);
$check('kinds: core\'s kinds keep project_id', $ck->get('item')['project'] === 'project_id' && $ck->get('file')['project'] === 'project_id');
$check('kinds: a kind core does not hold runs the adders, once', $ck->has('zqth_lesson') && $ran === 1 && !$ck->has('zqth_nothing') && $ran === 1);
$m = $ck->get('zqth_lesson');
$check('kinds: a module kind\'s tables, column and project column', $m['table'] === 'm_zqth_lesson' && $m['link'] === 'm_zqth_lesson_comments'
	&& $m['column'] === 'row_id' && $m['seen'] === 'm_zqth_lesson_seen' && $m['project'] === 'course', json_encode(array_diff_key($m, ['resolve' => 1, 'touch' => 1])));
$check('kinds: its view adds the row page\'s permission to core\'s', $m['view'] === ['project.view', 'comment.view', 'zqth.lesson.see'], json_encode($m['view']));
$check('kinds: resolve() reaches it', $ck->resolve('zqth_lesson', 4)->title === 'Lesson 4');
$check('kinds: an unknown kind is still a 404', $throws(static fn () => $ck->resolve('zqth_other', 1), NotFound::class));

$ran2 = 0;
$ck2  = CommentKinds::core($noComment, $noComment, static function (int $id): void {}, $noComment);
$ck2->later(static function (CommentKinds $k) use (&$ran2): void { $ran2++; });
$check('kinds: the whole list runs the adders', $ck2->kinds() === ['item', 'discussion', 'file'] && $ran2 === 1);
$check('kinds: a project column that is not a name is refused', $throws(static fn () => $ck2->add('zqth_x', 'x', 'm_zqth_x', 'm_zqth_x_comments',
	'row_id', 'm_zqth_x_seen', [], $noComment, null, null, 'course; DROP'), \InvalidArgumentException::class));

$fran = 0;
$fk   = FileKinds::core($noFile, $noFile);
$fk->later(static function (FileKinds $k) use (&$fran): void
	{
	$fran++;
	$k->add('zqth_lesson', 'lesson', 'm_zqth_lesson', 'm_zqth_lesson_files', 'row_id', ['zqth.lesson.see'],
		static fn (int $id): FileThing => new FileThing('zqth_lesson', $id, 10, 'Lesson ' . $id, null), 'course');
	});

$check('kinds: files, a core kind runs no adder', $fk->has('item') && $fran === 0);
$check('kinds: files, linkKinds() carries every kind\'s project column, after the adders',
	$fk->linkKinds() === [
		'item'        => ['link' => 'item_files', 'column' => 'item_id', 'table' => 'items', 'project' => 'project_id'],
		'comment'     => ['link' => 'comment_files', 'column' => 'comment_id', 'table' => 'comments', 'project' => 'project_id'],
		'zqth_lesson' => ['link' => 'm_zqth_lesson_files', 'column' => 'row_id', 'table' => 'm_zqth_lesson', 'project' => 'course'],
		] && $fran === 1, json_encode($fk->linkKinds()));
$check('kinds: files, the module kind\'s view', $fk->get('zqth_lesson')['view'] === ['project.view', 'file.view', 'zqth.lesson.see']);

// ================================================================== paths

$check('paths: a module kind splits at its first _', comments_module_kind('zqth_lesson_part') === ['zqth', 'lesson_part']);
$check('paths: core\'s kinds and bad names are not module kinds', comments_module_kind('item') === null && comments_module_kind('discussion') === null
	&& comments_module_kind('file') === null && comments_module_kind('Zq_x') === null && comments_module_kind('z_x') === null
	&& comments_module_kind('zqth_' . str_repeat('a', 40)) === null);
$check('paths: a module row\'s own address', comments_thing_path('zqth_lesson', 10, 7) === '/projects/10/rows/zqth/lesson/7');
$check('paths: core\'s unchanged', comments_thing_path('item', 10, 7) === '/projects/10/items/7' && comments_thing_path('discussion', 10, 7)
	=== '/projects/10/discussions/7' && comments_thing_path('file', 10, 7) === '/projects/10/files/7');
$check('paths: a module row\'s uploads post to its own address', files_upload_path('zqth_lesson', 10, 7) === '/projects/10/rows/zqth/lesson/7/files'
	&& files_upload_path('item', 10, 7) === '/projects/10/items/7/files');
$check('paths: a file on a module row is shown there', files_back_to(['kind' => 'zqth_lesson', 'id' => 7, 'projectId' => 10, 'title' => 'Lesson 7',
	'onKind' => null, 'onId' => null], 99) === ['/projects/10/rows/zqth/lesson/7#file-99', 'Lesson 7']);

// P10b-Q12 A (Danny 2026-11-02): no no-login link for a file on a module row,
// or on a comment on one.
$check('links: a file on a module row is a module row\'s', \Bfm\Core\Files\FileLinkService::onModuleRow('zqth_lesson', null)
	&& \Bfm\Core\Files\FileLinkService::onModuleRow('zqth_long_table_name', null));
$check('links: ...and a file on a comment on one', \Bfm\Core\Files\FileLinkService::onModuleRow('comment', 'zqth_lesson'));
$check('links: core\'s files are not (item, free-standing, comment on an item, a discussion, a file)',
	!\Bfm\Core\Files\FileLinkService::onModuleRow('item', null) && !\Bfm\Core\Files\FileLinkService::onModuleRow('project', null)
	&& !\Bfm\Core\Files\FileLinkService::onModuleRow('comment', 'item') && !\Bfm\Core\Files\FileLinkService::onModuleRow('comment', 'discussion')
	&& !\Bfm\Core\Files\FileLinkService::onModuleRow('comment', 'file') && !\Bfm\Core\Files\FileLinkService::onModuleRow('comment', null));
$check('links: a comment\'s own kind is never read as a module row\'s', !\Bfm\Core\Files\FileLinkService::onModuleRow('item', 'zqth_lesson'));
$check('links: the refusal says why, in Q12\'s words', str_starts_with(\Bfm\Core\Files\FileLinkService::MODULE_ROW,
	'Files on a module\'s rows can only be opened by people who can see the row'));
$linkSrc = [
	'service' => (string) file_get_contents($basePath . '/core/Files/FileLinkService.php'),
	'files'   => (string) file_get_contents($basePath . '/core/Files/FileService.php'),
	'core'    => (string) file_get_contents($basePath . '/core/templates/files/links.tpl'),   // M3 Part 2: the one copy
	];
$check('links: make() and the links page both refuse through whyNot()', substr_count($linkSrc['service'], 'self::whyNot($f)') === 2);
$check('links: /f/{code} answers a module row\'s file "gone", the file\'s and its comment\'s kind both',
	str_contains($linkSrc['service'], "self::onModuleRow((string) \$f['kind'], null)") && str_contains($linkSrc['service'], "self::onModuleRow('comment', (string) \$ck)"));
$check('links: lists offer no "Share link" on a module row\'s file', str_contains($linkSrc['files'], '&& !FileLinkService::onModuleRow('));
$check('links: the links template prints the reason', str_contains($linkSrc['core'], '$whyNot')
	&& !str_contains($linkSrc['core'], 'This photo is kept'));
$check('paths: so is a file on a comment on one', files_back_to(['kind' => 'comment', 'id' => 5, 'projectId' => 10, 'title' => 'Lesson 7',
	'onKind' => 'zqth_lesson', 'onId' => 7], 99) === ['/projects/10/rows/zqth/lesson/7#file-99', 'Lesson 7']);
$check('paths: an item\'s file unchanged', files_back_to(['kind' => 'item', 'id' => 7, 'projectId' => 10, 'title' => 'T', 'onKind' => null,
	'onId' => null], 99) === ['/projects/10/items/7#file-99', 'T']);

$router = new Router();
((require $basePath . '/core/routes.php')())($router);

$routed = static function (string $method, string $path) use ($router): string
	{
	try
		{
		$m = $router->match(new Request($method, $path, [], [], ['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '192.0.2.10'], [], ''));

		return is_array($m->handler) ? implode(':', $m->handler) : (string) $m->handler;
		}
	catch (\Throwable $e)
		{
		return get_class($e);
		}
	};

foreach ([
	['GET', '/projects/3/rows/zqth/lesson/7', 'module-rows.php:module_row_go'],
	['POST', '/projects/3/rows/zqth/lesson/7/comments', 'module-rows.php:module_row_comment_add'],
	['GET', '/projects/3/rows/zqth/lesson/7/comments', 'module-rows.php:module_row_comments_earlier'],
	['POST', '/projects/3/rows/zqth/lesson/7/close-comments', 'module-rows.php:module_row_comments_close'],
	['POST', '/projects/3/rows/zqth/lesson/7/open-comments', 'module-rows.php:module_row_comments_open'],
	['GET', '/projects/3/rows/zqth/lesson/7/comments/people', 'module-rows.php:module_row_comments_people'],
	['POST', '/projects/3/rows/zqth/lesson/7/files', 'module-rows.php:module_row_files_add'],
	] as [$method, $path, $want])
	{
	$got = $routed($method, $path);
	$check('paths: ' . $method . ' ' . $path . ' is ' . $want, $got === $want, $got);
	}

$check('paths: a row number that is not a number matches no row address', $routed('GET', '/projects/3/rows/zqth/lesson/x') !== 'module-rows.php:module_row_go');

$c = new Container();
((require $basePath . '/core/services.php')(bfm_config()))($c);
$check('paths: `rows` is a word a module cannot take', in_array('rows', $c->get(\Bfm\Core\Modules\ModuleRegistry::class)->reservedIds(), true));

// ================================================================== parts

$host = static fn (?\Closure $thing): SheetHostBfm => new SheetHostBfm(
	static fn (): int => 1, static fn (): array => [], static fn (): array => [],
	static fn (string $m, string $t): ?array => null, static fn (): \DateTimeZone => new \DateTimeZone('UTC'),
	false, null, null, null, $thing);

$check('parts: without a closure, a part is a fault (it prints nothing)', $throws(static fn () => $host(null)->thing('comments', 'project', []),
	\RuntimeException::class));
$check('parts: the closure\'s markup is the part', $host(static fn (string $p, string $at, array $v): string => '<section>' . $p . '@' . $at
	. '</section>')->thing('files', 'project', []) === '<section>files@project</section>');
$check('parts: anything but markup is a fault', $throws(static fn () => $host(static fn (string $p, string $at, array $v): mixed => 5)
	->thing('comments', 'project', []), \LogicException::class));

// =================================================================== feed

// Private; reflection reaches it without setAccessible() since PHP 8.1 (deprecated in 8.5).
$onRow = new \ReflectionMethod(FeedService::class, 'onModuleRow');
$line  = static fn (array $d, string $type = 'comment'): ?array => $onRow->invoke(null, ['targetType' => $type, 'details' => $d]);

$check('feed: a comment on a module row is about the row', $line(['on' => 'zqth_lesson', 'thing' => 7]) === ['zqth_lesson', 7]);
$check('feed: a file on one too (its row as JSON gave it)', $line(['on' => 'zqth_lesson', 'thing' => '7'], 'file') === ['zqth_lesson', 7]);
$check('feed: core\'s things are not module rows', $line(['on' => 'item', 'thing' => 7]) === null && $line(['on' => 'discussion', 'thing' => 7]) === null
	&& $line(['on' => 'file', 'thing' => 7]) === null && $line(['on' => 'comment', 'thing' => 7]) === null && $line(['on' => 'project']) === null);
$check('feed: a line with no `on` is not either', $line([]) === null && $line(['on' => 5]) === null);
$check('feed: a module kind with no row reads as row 0 (shown to nobody)', $line(['on' => 'zqth_lesson']) === ['zqth_lesson', 0]
	&& $line(['on' => 'zqth_lesson', 'thing' => 'x']) === ['zqth_lesson', 0]);

// ================================================================= purges

require __DIR__ . '/m1-things-db.php';

echo 'AR ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
