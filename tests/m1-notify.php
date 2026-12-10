<?php
declare(strict_types=1);

/**
 * M1 self-test, section AS (M1 Part 10b step 20d): tags, follows and
 * notifications on module rows. What can be checked below the real pages;
 * the module on the site, tagged, followed and told about through real pages
 * and BFM Cron is 20e's.
 *
 *   tags     TagKinds: a module kind added by later(), only when a kind core
 *            does not hold is asked for (or the whole list); its own project
 *            column; isCore()
 *   thing    ModuleThing: registrations('tags'); shown() (title, page,
 *            project) and seen() from it; label(); facts' follows for a
 *            table taking a part, and for one only feeding a `notify` kind
 *   kinds    NotifyKinds: a module's kinds by the add path (name, start,
 *            choices, feeds, module, fedBy), every refusal, a loader that
 *            throws leaving none, onlyFor()
 *   routes   POST .../rows/.../tags and .../follow
 *   db       on MariaDB, in a throwaway account, with module tables made by
 *            ModuleTables (the site's own SQL) and dropped after
 *            (tests/m1-notify-db.php): ModuleRowWho for many people (the
 *            page's permission, the bin, an empty project, an item in the
 *            bin, owned rows: the owner, the responsible, see_all, a module
 *            off); NotifyRules for a module's own line (owner, responsible,
 *            see_all, followers, the for-person, never the actor, a line
 *            feeding no kind) and for comments on a module row (mentioned,
 *            the adder's follow, "New comments"), nobody while the module is
 *            off; NotifyLines (the row's page, hidden while off);
 *            NotificationStore's follows on a module row; TagStore and
 *            TagService::projectsOf with a module table's project column;
 *            migration 0018 (thing_type 40)
 *
 * Run by bin/m1-selftest.php in a process of its own; prints FAIL lines
 * and, last, "AS <passed> <failed>".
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

use Bfm\Core\Container;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Router;
use Bfm\Core\Modules\ModuleThing;
use Bfm\Core\Notify\NotifyKinds;
use Bfm\Core\Tags\TagKinds;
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
	echo '  FAIL  AS ' . $name . ($detail !== '' ? '  (' . substr($detail, 0, 600) . ')' : '') . "\n";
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

// =================================================================== tags

$noTag = static fn (int $id): TagThing => throw new NotFound();
$ran   = 0;
$tk    = TagKinds::core($noTag, $noTag, $noTag);
$tk->later(static function (TagKinds $k) use (&$ran, $noTag): void
	{
	$ran++;
	$k->add('zqnt_lesson', 'lesson', 'm_zqnt_lesson', 'm_zqnt_lesson_tags', 'row_id', ['zqnt.lesson.see'], $noTag, 'course');
	});

$check('tags: core\'s kinds are asked without running the adders', $tk->has('item') && $tk->get('file')['link'] === 'file_tags' && $ran === 0);
$check('tags: core\'s project column is project_id', $tk->get('item')['project'] === 'project_id');
$check('tags: a kind core does not hold runs them, once', $tk->has('zqnt_lesson') && $tk->has('zqnt_other') === false && $ran === 1);
$check('tags: the module kind\'s tables, view and project column', $tk->get('zqnt_lesson')['table'] === 'm_zqnt_lesson'
	&& $tk->get('zqnt_lesson')['link'] === 'm_zqnt_lesson_tags' && $tk->get('zqnt_lesson')['column'] === 'row_id'
	&& $tk->get('zqnt_lesson')['project'] === 'course' && in_array('zqnt.lesson.see', $tk->get('zqnt_lesson')['view'], true)
	&& array_slice($tk->get('zqnt_lesson')['view'], 0, 2) === ['project.view', 'tag.view']);

$ran2 = 0;
$tk2  = TagKinds::core($noTag, $noTag, $noTag);
$tk2->later(static function (TagKinds $k) use (&$ran2): void { $ran2++; });
$check('tags: the whole list runs the adders', $tk2->kinds() === ['item', 'discussion', 'file'] && $ran2 === 1);
$check('tags: an unknown kind still answers not found', $throws(static fn () => $tk2->resolve('zqnt_none', 1), NotFound::class));
$check('tags: a project column must be a plain name', $throws(static fn () => $tk2->add('zqnt_x', 'x', 'm_zqnt_x', 'm_zqnt_x_tags', 'row_id', [],
	$noTag, 'course; DROP'), \InvalidArgumentException::class));
$check('tags: isCore() knows core\'s three only', TagKinds::isCore('item') && TagKinds::isCore('discussion') && TagKinds::isCore('file')
	&& !TagKinds::isCore('zqnt_lesson') && !TagKinds::isCore('comment'));

// ================================================================== thing

$manifest = [
	'id'     => 'zqnt',
	'name'   => 'Notes test',
	'pages'  => [
		['kind' => 'project', 'path' => 'lesson/#', 'row' => 'lesson', 'permission' => 'zqnt.lesson.see', 'title' => 'Lesson'],
		['kind' => 'project', 'path' => 'work/#', 'row' => 'work', 'permission' => 'zqnt.work.see', 'title' => 'Work'],
		['kind' => 'project', 'path' => 'plain/#', 'row' => 'plain', 'permission' => 'zqnt.lesson.see', 'title' => 'Plain'],
		],
	'tables' => [
		'lesson' => ['shows' => 'title', 'page' => 'lesson/#', 'search' => null, 'comments' => true, 'tags' => true, 'files' => false],
		'work'   => ['shows' => 'title', 'page' => 'work/#', 'search' => null, 'comments' => false, 'tags' => false, 'files' => false,
			'see_all' => 'zqnt.work.all'],
		'plain'  => ['shows' => 'title', 'page' => 'plain/#', 'search' => null, 'comments' => false, 'tags' => false, 'files' => false],
		],
	'notify' => [
		'zqnt_finished' => ['label' => 'A pupil finished', 'start' => 'now', 'lines' => ['zqnt.work.finished'],
			'who' => ['owner', 'responsible', 'see_all', 'followers']],
		],
	];
$rowsSeen = [
	1 => ['id' => 1, 'course' => 10, 'title' => 'Volcanoes'],
	2 => ['id' => 2, 'course' => 10, 'title' => ''],
	3 => ['id' => 3, 'course' => 13, 'title' => 'Not here'],
	4 => ['id' => 4, 'course' => null, 'title' => 'No project'],
	];
$thing = new ModuleThing(
	static fn (): array => ['zqnt' => $manifest],
	static fn (string $m, string $t): array => ['title' => 'text', 'course' => 'project'],
	static function (string $m, string $t, array $ids, array $columns) use ($rowsSeen): array
		{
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
	static fn (string $p, int $pid): bool => $pid === 10,
	static fn (): array => [10 => ['id' => 10, 'parentId' => null, 'name' => 'English', 'archivedAt' => null]],
	static fn (string $m): array => [
		'finish' => ['kind' => 'set', 'table' => 'work', 'allow' => 'zqnt.work.see', 'log' => 'zqnt.work.finished'],
		'touch'  => ['kind' => 'change', 'table' => 'plain', 'allow' => 'zqnt.lesson.see', 'log' => 'zqnt.plain.touched'],
		],
	);

$check('thing: tags are registered like comments and files', array_keys($thing->registrations('tags')) === ['zqnt_lesson']
	&& $thing->registrations('tags')['zqnt_lesson'] === ['noun' => 'lesson', 'view' => ['zqnt.lesson.see'], 'project' => 'course'],
	json_encode($thing->registrations('tags')));
$check('thing: anything else to register is refused', $throws(static fn () => $thing->registrations('search'), \InvalidArgumentException::class));
$check('thing: a table taking a part has follows', ($thing->facts('zqnt_lesson')['follows'] ?? null) === true);
$check('thing: a table only feeding a notify kind is a thing with follows and takes nothing',
	($thing->facts('zqnt_work')['follows'] ?? null) === true && $thing->facts('zqnt_work')['takes'] === []);
$check('thing: a table taking nothing and feeding nothing is none', $thing->facts('zqnt_plain') === null);
$check('thing: kinds() lists the follows-only table too', $thing->kinds() === ['zqnt_lesson', 'zqnt_work'], json_encode($thing->kinds()));

$sh = $thing->shown('zqnt_lesson', [3, 2, 1, 4, 9]);
$check('thing: shown() keeps the rows the reader may open, in the order asked', array_keys($sh) === [2, 1], json_encode($sh));
$check('thing: ...with title (#id when empty), project and page', $sh[1] === ['projectId' => 10, 'title' => 'Volcanoes', 'url' => '/projects/10/zqnt/lesson/1']
	&& $sh[2]['title'] === '#2', json_encode($sh));
$check('thing: seen() is shown()\'s ids', $thing->seen('zqnt_lesson', [3, 2, 1]) === [2, 1]);
$check('thing: label() is the module\'s name and the page\'s title', $thing->label('zqnt_lesson') === ['module' => 'Notes test', 'noun' => 'Lesson']
	&& $thing->label('zqnt_plain') === null);

// ================================================================== kinds

$nk = new NotifyKinds();
$nk->addModule('zqnt', 'zqnt_finished', 'A pupil finished', 'summary', ['zqnt.work.finished', 'zqnt.work.redone'], ['owner', 'see_all']);

$nkAll = $nk->all();
$check('kinds: a module kind is on the list after core\'s', $nk->has('zqnt_finished') && $nkAll[count($nkAll) - 1] === 'zqnt_finished'
	&& $nkAll[0] === 'assigned');
$check('kinds: its words, start and choices', $nk->name('zqnt_finished') === 'A pupil finished' && $nk->starting('zqnt_finished') === 'summary'
	&& $nk->choices('zqnt_finished') === ['now', 'summary', 'off'] && !$nk->isSecurity('zqnt_finished'));
$check('kinds: its lines feed it, and fedBy() says so', $nk->feeds('zqnt_finished') === ['zqnt.work.finished', 'zqnt.work.redone']
	&& $nk->fedBy('zqnt.work.redone') === 'zqnt_finished' && $nk->fedBy('zqnt.work.other') === null && $nk->fedBy('comment.added') === null);
$check('kinds: module() gives its module and who', $nk->module('zqnt_finished') === ['module' => 'zqnt', 'who' => ['owner', 'see_all'],
	'lines' => ['zqnt.work.finished', 'zqnt.work.redone']] && $nk->module('comment') === null && $nk->module('nothing') === null);
$check('kinds: delivery follows its stored choice, else the start', $nk->delivery('zqnt_finished', 'off') === 'off'
	&& $nk->delivery('zqnt_finished', null) === 'summary' && $nk->delivery('zqnt_finished', 'bogus') === 'summary');
$check('kinds: onlyFor() hides a module that is off here', !in_array('zqnt_finished', $nk->onlyFor([]), true)
	&& in_array('zqnt_finished', $nk->onlyFor(['zqnt']), true) && in_array('comment', $nk->onlyFor([]), true));

foreach ([
	'a name not the module\'s'          => static fn () => $nk->addModule('zqnt', 'zqxx_finished', 'x', 'now', ['zqnt.a.b'], ['owner']),
	'a name twice'                       => static fn () => $nk->addModule('zqnt', 'zqnt_finished', 'x', 'now', ['zqnt.a.c'], ['owner']),
	'one of core\'s names'               => static fn () => $nk->addModule('comment', 'comment', 'x', 'now', ['comment.a'], ['owner']),
	'empty words'                        => static fn () => $nk->addModule('zqnt', 'zqnt_b', '', 'now', ['zqnt.a.d'], ['owner']),
	'a start that is no choice'          => static fn () => $nk->addModule('zqnt', 'zqnt_c', 'x', 'weekly', ['zqnt.a.e'], ['owner']),
	'another module\'s line'             => static fn () => $nk->addModule('zqnt', 'zqnt_d', 'x', 'now', ['zqxx.a.f'], ['owner']),
	'a line already feeding a kind'      => static fn () => $nk->addModule('zqnt', 'zqnt_e', 'x', 'now', ['zqnt.work.finished'], ['owner']),
	'a who not on the list'              => static fn () => $nk->addModule('zqnt', 'zqnt_f', 'x', 'now', ['zqnt.a.g'], ['everyone']),
	'no who'                             => static fn () => $nk->addModule('zqnt', 'zqnt_g', 'x', 'now', ['zqnt.a.h'], []),
	] as $what => $fn)
	{
	$check('kinds: refused: ' . $what, $throws($fn, \InvalidArgumentException::class));
	}

$asked = 0;
$lazy  = new NotifyKinds(null, static function (NotifyKinds $k) use (&$asked): void
	{
	$asked++;
	$k->addModule('zqnt', 'zqnt_done', 'Done', 'now', ['zqnt.x.done'], ['owner']);
	});
$check('kinds: core\'s kinds never ask the loader', $lazy->has('comment') && $lazy->name('due') === 'Due reminders' && $asked === 0);
$check('kinds: a name core does not hold asks it, once', $lazy->has('zqnt_done') && $lazy->has('zqnt_more') === false && $asked === 1);
$broken = new NotifyKinds(null, static function (NotifyKinds $k): void
	{
	$k->addModule('zqnt', 'zqnt_half', 'Half', 'now', ['zqnt.x.half'], ['owner']);
	throw new \RuntimeException('no database');
	});
$check('kinds: a loader that throws leaves no module kinds, not half', $broken->all() === (new NotifyKinds())->all()
	&& !$broken->has('zqnt_half') && $broken->fedBy('zqnt.x.half') === null);

// ================================================================= routes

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
	['POST', '/projects/3/rows/zqnt/lesson/7/tags', 'module-rows.php:module_row_tags_set'],
	['POST', '/projects/3/rows/zqnt/lesson/7/follow', 'module-rows.php:module_row_follow'],
	] as [$method, $path, $want])
	{
	$got = $routed($method, $path);
	$check('routes: ' . $method . ' ' . $path . ' is ' . $want, $got === $want, $got);
	}

$check('routes: a GET of .../tags is no page', $routed('GET', '/projects/3/rows/zqnt/lesson/7/tags') !== 'module-rows.php:module_row_tags_set');

// ===================================================================== db

$c = new Container();
((require $basePath . '/core/services.php')(bfm_config()))($c);

require __DIR__ . '/m1-notify-db.php';

echo 'AS ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
