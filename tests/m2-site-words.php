<?php
declare(strict_types=1);

/**
 * M2 self-test, part 1, section SW (M2 Part 2 steps 2a, 2b, 2d): the site's
 * three new words on actions, at upload and through the real page functions.
 * Check names start with the word's own code:
 *
 *   OP  `opens` (M2-Q8 A): an add goes to the new row's own page; refused at
 *       upload with no row page, with two and none named, on a set (the
 *       engine), run by a reaction, with the row's project left unfilled; on
 *       a real page 303 to sitting/<new>, and in JSON `opens`
 *   FR  `for <person column>` (M2-Q13 A): the chosen person owns the row;
 *       refused at upload on a table not owned, with no `see_all`, naming no
 *       field, a field of another type, one not required, two names, on a
 *       set (the engine), with nothing (the engine); on real pages a teacher
 *       holding "see all" saves a mark for each pupil, a teacher without it
 *       gets no form and a 403, a person not on the list is refused (422);
 *       the owner rule against rows made for someone else: each pupil sees
 *       only their own, the parent their child's, the teacher both; the log
 *       line "Sam Teacher recorded a mark for Robin Pupil"; the pupil told as
 *       owner ("... for you"), the parent as responsible
 *   RV  `right <column> <value>` (M2-Q9 A): all_steps_seen's second form;
 *       refused at upload for a value not among the choices, a column with no
 *       choices, a column that is not one, answers with no column naming the
 *       step, a wrong shape; on the real sitting page a "no" and another
 *       quiz's "yes" do not count, two "yes" finish it, and the finish is
 *       marked self-reported (its answers are)
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "SW <passed> <failed>". Module ids: zqsx (folders only) and zqsw (on
 * the site). Everything is removed at the end, and anything a crashed run
 * left is removed first.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';
require_once $basePath . '/tests/throwaway-accounts.php';

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\CredentialStore;
use Bfm\Core\Auth\LoginThrottle;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\Platform;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Error\Logger;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Log\Actions;
use Bfm\Core\Log\FeedLookup;
use Bfm\Core\Log\FeedService;
use Bfm\Core\Modules\ModuleAdminService;
use Bfm\Core\Modules\ModuleCheck;
use Bfm\Core\Modules\ModuleForms;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Modules\ModuleRowWho;
use Bfm\Core\Modules\Verbs\ForPerson;
use Bfm\Core\Modules\Verbs\SelfReported;
use Bfm\Core\Notify\NotifyJob;
use Bfm\Core\Notify\NotifyKinds;
use Bfm\Core\Notify\NotifyLines;
use Bfm\Core\Notify\NotifyRules;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\PermissionRegistry;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\RoleStore;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Projects\MembershipStore;
use Bfm\Core\Projects\ProjectStore;

const SW_MODULE   = 'zqsw';
const SW_PASSWORD = 'Right-pass-m2p2';

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'accept', 'teacher', 'tia', 'pupil', 'reader'], true))
	{
	echo "usage: m2-site-words.php [accept|teacher|tia|pupil|reader <context file>]\n";
	exit(2);
	}

$pass = 0;
$fail = 0;

$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail, $mode): void
	{
	if ($ok)
		{
		$pass++;
		return;
		}

	$fail++;
	echo '  FAIL  SW ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 700) . ')' : '') . "\n";
	};

$thrown = static function (callable $fn): string
	{
	try
		{
		$fn();
		}
	catch (\Throwable $e)
		{
		return get_class($e) . ': ' . $e->getMessage();
		}

	return '';
	};

$rmTree = static function (string $dir): void
	{
	if (!is_dir($dir))
		{
		return;
		}

	$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
		\RecursiveIteratorIterator::CHILD_FIRST);

	foreach ($it as $item)
		{
		$item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
		}

	@rmdir($dir);
	};

$json = static fn (array $d): string => json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

$cfg = bfm_config();

$services = static function () use ($basePath, $cfg): Container
	{
	$c = new Container();
	((require $basePath . '/core/services.php')($cfg))($c);

	return $c;
	};

/** Write a module folder: path => text (module.json as an array). */
$writeModule = static function (string $dir, array $files) use ($json): void
	{
	foreach ($files as $path => $content)
		{
		$file = $dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);

		if (!is_dir(dirname($file)))
			{
			mkdir(dirname($file), 0775, true);
			}

		file_put_contents($file, is_array($content) ? $json($content) : $content);
		}
	};

/** A container acting as $user in account $a, with the test's modules folder. */
$as = static function (int $a, int $user, string $mods) use ($services): Container
	{
	$c = $services();
	$c->value('modules.dir', $mods);
	$tenant = $c->get(TenantContext::class);
	$tenant->bind($a);
	$sessions  = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-site-words');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

$ints = static fn (array $list): array => array_map(static fn (array $r): array => array_map(
	static fn (mixed $v): mixed => is_string($v) && preg_match('/\A-?\d+\z/', $v) === 1 ? (int) $v : $v, $r), $list);

/**
 * The test module, as module $id: quizzes and their questions (a teacher's),
 * a pupil's sittings (owned) started by `opens`, answers (owned, self-reported)
 * saying whether the pupil knew it, finished by `right knew yes`; marks (owned,
 * "see all" for teachers) made by a teacher `for pupil`, told to the pupil as
 * owner and to the people responsible for them.
 *
 * @return array<string, string|array<string,mixed>>
 */
$moduleOf = static function (string $id): array
	{
	return [
		'module.json' => [
			'id' => $id, 'name' => 'Site words test', 'version' => '1.0.0', 'core' => '0.14.0',
			'permissions' => [
				['name' => $id . '.take', 'scope' => 'project', 'label' => 'Take quizzes', 'description' => 'Take quizzes, see one\'s own marks.'],
				['name' => $id . '.teach', 'scope' => 'project', 'label' => 'Teach', 'description' => 'Write quizzes and record marks.'],
				['name' => $id . '.see_all', 'scope' => 'project', 'label' => 'See every mark', 'description' => 'Every pupil\'s marks.'],
				],
			'pages' => [
				['path' => 'quizzes', 'sheet' => 'quizzes.cbs', 'kind' => 'project', 'permission' => $id . '.take', 'title' => 'Quizzes'],
				['path' => 'sitting/#', 'sheet' => 'sitting.cbs', 'kind' => 'project', 'permission' => $id . '.take', 'title' => 'Sitting',
					'row' => 'sitting'],
				['path' => 'marks', 'sheet' => 'marks.cbs', 'kind' => 'project', 'permission' => $id . '.take', 'title' => 'Marks'],
				['path' => 'mark/#', 'sheet' => 'mark.cbs', 'kind' => 'project', 'permission' => $id . '.take', 'title' => 'Mark', 'row' => 'mark'],
				],
			'log' => [
				['name' => $id . '.quiz.added', 'says' => 'added a quiz'],
				['name' => $id . '.question.added', 'says' => 'added a question'],
				['name' => $id . '.sitting.started', 'says' => 'started a sitting'],
				['name' => $id . '.answer.added', 'says' => 'answered'],
				['name' => $id . '.sitting.finished', 'says' => 'finished a sitting'],
				['name' => $id . '.mark.added', 'says' => 'recorded a mark'],
				],
			'tables' => [
				'quiz'     => ['shows' => 'title', 'fields' => ['title' => ['label' => 'Title']]],
				'question' => ['shows' => 'title', 'fields' => ['quiz' => ['label' => 'Quiz'], 'title' => ['label' => 'Question']]],
				'sitting'  => ['self_reported' => true, 'fields' => ['quiz' => ['label' => 'Quiz'], 'finished' => ['label' => 'Finished']]],
				'answer'   => ['self_reported' => true, 'fields' => ['question' => ['label' => 'Question'], 'knew' => ['label' => 'Knew it']]],
				'mark'     => ['see_all' => $id . '.see_all', 'page' => 'mark/#', 'label' => 'Mark', 'plural' => 'Marks',
					'fields' => ['pupil' => ['label' => 'Pupil'], 'points' => ['label' => 'Points']]],
				],
			'notify' => [
				['name' => $id . '_marks', 'label' => 'Marks (Site words test)', 'start' => 'now', 'lines' => [$id . '.mark.added'],
					'who' => ['owner', 'responsible']],
				],
			],
		'install.cbs' => "{table quiz\n    title   text 100\n    course  project\n}\n\n"
			. "{table question\n    quiz    id\n    title   text 200\n    course  project\n}\n\n"
			. "{table sitting\n    owned\n    quiz      id\n    finished  flag\n    course    project\n}\n\n"
			. "{table answer\n    owned\n    sitting   id\n    question  id\n    knew      text 3\n    course    project\n}\n\n"
			. "{table mark\n    owned\n    pupil   person\n    points  count\n    course  project\n}\n",
		'actions.cbs' => "{action add_quiz kind add table quiz fields title with course = \$project.id allow {$id}.teach log {$id}.quiz.added}\n\n"
			. "{action add_question kind add table question fields quiz, title with course = \$project.id allow {$id}.teach log {$id}.question.added}\n\n"
			. "{action start\n    kind    add\n    table   sitting\n    fields  quiz\n    with    course = \$project.id\n"
			. "    allow   {$id}.take\n    log     {$id}.sitting.started\n    opens\n}\n\n"
			. "{action knew\n    kind    add\n    table   answer\n    fields  question, knew\n    with    sitting = \$at.id\n"
			. "    with    course = \$project.id\n    allow   {$id}.take\n    log     {$id}.answer.added\n    self_reported\n}\n\n"
			. "{action finish\n    kind    set\n    table   sitting\n    fields  finished\n    allow   {$id}.take\n    rows    own\n"
			. "    log     {$id}.sitting.finished\n    all_steps_seen  question by quiz, answer by sitting, right knew yes\n}\n\n"
			. "{action mark\n    kind    add\n    table   mark\n    fields  pupil, points\n    with    course = \$project.id\n"
			. "    allow   {$id}.teach\n    log     {$id}.mark.added\n    for     pupil\n}\n\n"
			. "{field question.quiz\n    one_of  quiz\n}\n\n{field sitting.quiz\n    required\n    one_of  quiz\n}\n\n"
			. "{field answer.question\n    required\n    one_of  question\n}\n\n{field answer.knew\n    required\n    choices \"yes\" \"no\"\n}\n\n"
			. "{field mark.pupil\n    required\n}\n\n{field mark.points\n    between 0 100\n}\n",
		'pages/quizzes.cbs' => "{page project}<article><h2>Quizzes</h2>{part form start}</article>{/page}\n",
		'pages/sitting.cbs' => "{page project}<article><h2>Sitting {\$at.id}</h2>{part form knew}{part form finish}</article>{/page}\n",
		'pages/marks.cbs'   => "{data marks\n    from   mark\n    where  course = \$project.id\n    order  id\n}\n\n"
			. "{page project}<article><h2>Marks</h2><ul class=\"marks\">{each m in marks}<li>{m.points}</li>{/each}</ul>{part form mark}"
			. "</article>{/page}\n",
		'pages/mark.cbs'    => "{page project}<article><h2>Mark {\$at.id}</h2></article>{/page}\n",
		];
	};

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods']))
		{
		echo 'SW-' . $mode . " 0 1\n";
		exit(1);
		}

	$a    = (int) $ctx['account'];
	$mods = (string) $ctx['mods'];

	try
		{
		if ($mode === 'accept')
			{
			$admin = static fn (Container $c): ModuleAdminService => new ModuleAdminService(
				$c->get(ModuleRegistry::class), static fn (): \PDO => $c->get(\PDO::class), $c->get(TenantContext::class),
				$c->get(Permissions::class), $c->get(PermissionEngine::class), $c->get(SessionContext::class), $c->get(LoginThrottle::class),
				$c->get(CredentialStore::class), $c->get(ActivityLog::class), $c->get(Logger::class), $c->get(Platform::class), $basePath,
				bfm_core_version(), static fn (): int => $a, null);

			$done = null;
			$why  = '';

			try
				{
				$done = $admin($as($a, (int) $ctx['owen'], $mods))->accept(SW_MODULE, SW_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts zqsw, with opens, for and right knew yes', ($done['id'] ?? '') === SW_MODULE,
				$why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods))->switchOn(SW_MODULE) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';
			require_once $basePath . '/core/pages/items.php';

			$P    = (int) $ctx['project'];
			// The engine draws for one reader a process (M1's rule), and reads a page's {data} once: each
			// reader of the marks list is a child of its own (`reader`, ctx 'as').
			$who  = ['teacher' => 'sam', 'tia' => 'tia', 'pupil' => 'robin'][$mode] ?? (string) ($ctx['as'] ?? 'owen');
			$c    = $as($a, (int) $ctx[$who], $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');

			$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
				{
				$s = $pdo->prepare($sql);
				$s->execute($p);
				return $s;
				};
			$rows = static fn (string $sql, array $p = []): array => $ints($q($sql, $p)->fetchAll(\PDO::FETCH_ASSOC));
			$one  = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();
			$req  = static function (string $method, string $path, array $post = [], bool $wantsJson = false) use ($app, $P): Request
				{
				$server = ['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-site-words'];

				if ($wantsJson)
					{
					$server['HTTP_ACCEPT'] = 'application/json';
					}

				return (new Request($method, '/projects/' . $P . '/' . SW_MODULE . '/' . $path, [], $post, $server, [], $app))
					->withRouteParams(['id' => (string) $P, 'module' => SW_MODULE, 'path' => $path]);
				};
			$hit = static function (callable $fn): array
				{
				try
					{
					$r = $fn();

					return ['status' => $r->status, 'body' => $r->body(), 'location' => (string) $r->header('Location'), 'thrown' => ''];
					}
				catch (\Throwable $e)
					{
					return ['status' => 0, 'body' => '', 'location' => '', 'thrown' => get_class($e) . ': ' . $e->getMessage() . ' at '
						. basename($e->getFile()) . ':' . $e->getLine()];
					}
				};
			$get  = static fn (string $path): array => $hit(static fn (): Response => module_page_project($req('GET', $path), $deps));
			$placed = ['start' => 1, 'knew' => 1, 'finish' => 2, 'mark' => 1];
			$send = static fn (string $path, string $action, array $fields, bool $wantsJson = false): array => $hit(static fn (): Response
				=> module_post_project($req('POST', $path, [ModuleForms::ACTION_FIELD => $action, ModuleForms::OCCURRENCE_FIELD
				=> (string) $placed[$action]] + $fields, $wantsJson), $deps));
			$base = '/projects/' . $P . '/' . SW_MODULE . '/';
			$lines = static fn (string $action): array => $rows('SELECT target_id, actor_user_id, for_user_id, details FROM activity_log'
				. ' WHERE account_id = ? AND action = ? ORDER BY id', [$a, $action]);
			$details = static fn (array $line): array => (array) json_decode((string) ($line['details'] ?? '{}'), true);
			$listItems = static function (string $body): array
				{
				preg_match('~<ul class="marks">(.*?)</ul>~s', $body, $m);
				preg_match_all('~<li>([^<]*)</li>~', (string) ($m[1] ?? ''), $li);

				return array_map('strval', $li[1]);
				};

			if ($mode === 'teacher')
				{
				// ------------------------------------------- FR: a teacher with "see all"
				$r = $get('marks');
				$check('FR teacher: the marks page draws the `for` form', $r['status'] === 200 && str_contains($r['body'], 'value="mark"'),
					$r['thrown'] . ' ' . $r['status']);

				preg_match('~<select[^>]*name="f_pupil"[^>]*>(.*?)</select>~s', $r['body'], $sel);
				$opts = (string) ($sel[1] ?? '');
				$check('FR teacher: the person list offers the project\'s people (Robin, Casey, Pat)', str_contains($opts, 'value="'
					. (int) $ctx['robin'] . '"') && str_contains($opts, 'value="' . (int) $ctx['casey'] . '"')
					&& str_contains($opts, 'value="' . (int) $ctx['pat'] . '"'), substr($opts, 0, 500));
				$check('FR teacher: ... and not someone outside the project (Olive)', !str_contains($opts, 'value="' . (int) $ctx['olive'] . '"')
					&& !str_contains($r['body'], 'Olive Outside'), substr($opts, 0, 500));

				$r = $send('marks', 'mark', ['f_pupil' => (string) (int) $ctx['robin'], 'f_points' => '7']);
				$check('FR teacher: a mark for Robin saves: 303 back to the page', $r['status'] === 303 && $r['location'] === $base . 'marks?done=saved',
					$r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' ' . substr(strip_tags($r['body']), 0, 300));
				$got = $rows('SELECT pupil, points, course, person_id, added_by_id FROM m_zqsw_mark WHERE account_id = ? ORDER BY id', [$a]);
				$check('FR teacher: ... Robin owns it (person_id), Sam added it (added_by_id), the project from the page', $got === [[
					'pupil' => (int) $ctx['robin'], 'points' => 7, 'course' => $P, 'person_id' => (int) $ctx['robin'], 'added_by_id' => (int) $ctx['sam']]],
					json_encode($got));

				$r = $send('marks', 'mark', ['f_pupil' => (string) (int) $ctx['casey'], 'f_points' => '4']);
				$check('FR teacher: a mark for Casey saves too (one page, many pupils)', $r['status'] === 303
					&& (int) $one('SELECT person_id FROM m_zqsw_mark WHERE account_id = ? AND points = 4', [$a]) === (int) $ctx['casey'],
					$r['thrown'] . ' ' . $r['status']);

				$r = $send('marks', 'mark', ['f_pupil' => (string) (int) $ctx['olive'], 'f_points' => '9']);
				$check('FR teacher: someone not on the list is refused: 422, "pick one of the listed people", nothing saved', $r['status'] === 422
					&& str_contains($r['body'], 'Pupil: pick one of the listed people.')
					&& (int) $one('SELECT COUNT(*) FROM m_zqsw_mark WHERE account_id = ?', [$a]) === 2, $r['thrown'] . ' ' . $r['status'] . ' '
					. substr(strip_tags($r['body']), 0, 300));

				$r = $send('marks', 'mark', ['f_points' => '3']);
				$check('FR teacher: no pupil chosen is refused (the field is required): 422, nothing saved', $r['status'] === 422
					&& (int) $one('SELECT COUNT(*) FROM m_zqsw_mark WHERE account_id = ?', [$a]) === 2, $r['thrown'] . ' ' . $r['status']);

				$ml = $lines('zqsw.mark.added');
				$check('FR teacher: two lines; each by Sam, for nobody (no acting), its details naming the owner', count($ml) === 2
					&& (int) $ml[0]['actor_user_id'] === (int) $ctx['sam'] && $ml[0]['for_user_id'] === null
					&& ($details($ml[0])[ForPerson::DETAIL] ?? null) === (int) $ctx['robin']
					&& ($details($ml[1])[ForPerson::DETAIL] ?? null) === (int) $ctx['casey'], json_encode($ml));

				// The Site log, read by the Owner.
				$site = json_encode($as($a, (int) $ctx['owen'], $mods)->get(FeedService::class)->site(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
				$check('FR Site log: "Sam Teacher recorded a mark for Robin Pupil" (and for Casey)', str_contains((string) $site,
					'Sam Teacher recorded a mark for Robin Pupil') && str_contains((string) $site, 'Sam Teacher recorded a mark for Casey Pupil'),
					substr((string) $site, 0, 700));

				// Notifications: the owner and the people responsible for them.
				$tenant = new TenantContext();
				$tenant->bind($a);
				$reg = PermissionRegistry::core();
				$reg->registerModule(SW_MODULE, 'Site words test', [
					'zqsw.take'    => ['scope' => 'project', 'group' => '', 'label' => 'Take quizzes', 'description' => ''],
					'zqsw.teach'   => ['scope' => 'project', 'group' => '', 'label' => 'Teach', 'description' => ''],
					'zqsw.see_all' => ['scope' => 'project', 'group' => '', 'label' => 'See every mark', 'description' => ''],
					]);
				$engine = new PermissionEngine($reg, new RoleStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), new ProjectStore($pdo, $tenant),
					new MembershipStore($pdo, $tenant), $c->get(Logger::class));
				$actions = new Actions();
				$actions->addModule(SW_MODULE, 'zqsw.mark.added', 'recorded a mark', false, null);
				$kinds = new NotifyKinds();
				$kinds->addModule(SW_MODULE, 'zqsw_marks', 'Marks (Site words test)', 'now', ['zqsw.mark.added'], ['owner', 'responsible']);
				$ready = $c->get(ModuleRegistry::class)->readyModules();
				$whoIs = new ModuleRowWho($pdo, $a, $engine, static fn (): array => array_intersect_key($ready, [SW_MODULE => true]));
				$rules = new NotifyRules($pdo, $a, $engine, $kinds, $actions, $whoIs);
				$draw  = new NotifyLines($engine, new FeedLookup($pdo, $tenant), $kinds, $actions, new UserAccessStore($pdo, $tenant), $whoIs);

				$full = $q("SELECT * FROM activity_log WHERE account_id = ? AND action = 'zqsw.mark.added' ORDER BY id", [$a])->fetchAll(\PDO::FETCH_ASSOC);
				$told = [];

				foreach (isset($full[0]) ? $rules->entry(NotifyJob::entryOf($full[0])) : [] as $t)
					{
					$told[(int) $t['user']] = $t['kind'] . '/' . $t['why'];
					}

				$check('FR notify: Robin\'s mark is told to Robin as its owner and to Pat as responsible, never to Sam', ($told[(int) $ctx['robin']] ?? '')
					=== 'zqsw_marks/owner' && ($told[(int) $ctx['pat']] ?? '') === 'zqsw_marks/responsible' && !isset($told[(int) $ctx['sam']])
					&& !isset($told[(int) $ctx['casey']]), json_encode($told));

				$markId = (int) ($full[0]['target_id'] ?? 0);

				foreach ([(int) $ctx['robin'] => 'Sam Teacher recorded a mark for you', (int) $ctx['pat'] => 'Sam Teacher recorded a mark for Robin Pupil']
					as $to => $want)
					{
					$stored = ['id' => 1, 'action' => 'zqsw.mark.added', 'kind' => 'zqsw_marks', 'why' => $to === (int) $ctx['pat'] ? 'responsible' : 'owner',
						'copyOf' => null, 'actor' => (int) $ctx['sam'], 'for' => null, 'projectId' => $P, 'thingType' => 'zqsw_mark', 'thingId' => $markId,
						'commentId' => null, 'thingName' => '#' . $markId, 'details' => (array) json_decode((string) ($full[0]['details'] ?? '{}'), true),
						'at' => (string) ($full[0]['created_at'] ?? ''), 'read' => false];
					$said = NotifyLines::text($draw->render($to, [[$stored]])[0] ?? []);
					$check('FR notify: the line drawn for ' . ($to === (int) $ctx['pat'] ? 'Pat' : 'Robin') . ' starts "' . $want . '"',
						str_starts_with($said, $want), $said);
					}
				}
			elseif ($mode === 'tia')
				{
				// ------------------------------- FR: a teacher without "see all"
				$r = $get('marks');
				$check('FR Tia (teach, no "see all"): the marks page opens with no `for` form', $r['status'] === 200
					&& !str_contains($r['body'], 'value="mark"'), $r['thrown'] . ' ' . $r['status']);
				$r = $send('marks', 'mark', ['f_pupil' => (string) (int) $ctx['robin'], 'f_points' => '1']);
				$check('FR Tia: posting it anyway is refused, 403, before any field is read; nothing saved', str_contains($r['thrown'], 'Forbidden')
					&& (int) $one('SELECT COUNT(*) FROM m_zqsw_mark WHERE account_id = ? AND points = 1', [$a]) === 0, $r['thrown'] . ' '
					. $r['status']);
				}
			elseif ($mode === 'reader')
				{
				// -------------------- FR: the owner rule against rows made for someone else
				$reader = $who;
				$want   = ['robin' => ['7'], 'casey' => ['4'], 'pat' => ['7'], 'sam' => ['7', '4'], 'tia' => [], 'olive' => null][$reader] ?? null;
				$r      = $get('marks');

				if ($want === null)
					{
					$check('FR readers: Olive, outside the project, gets no marks page', $r['status'] !== 200, $r['thrown'] . ' ' . $r['status']);
					}
				else
					{
					$check('FR readers: ' . ucfirst($reader) . ' sees ' . ($want === [] ? 'none' : implode(' and ', $want)) . ' (' . ['robin'
						=> 'their own', 'casey' => 'their own', 'pat' => 'their child\'s', 'sam' => 'both, "see all"', 'tia' => 'no "see all"']
						[$reader] . ')', $r['status'] === 200 && $listItems($r['body']) === $want, $r['thrown'] . ' ' . $r['status'] . ' '
						. json_encode($listItems($r['body'])));

					if ($reader !== 'sam')
						{
						$check('FR readers: ... and no `for` form for ' . ucfirst($reader), !str_contains($r['body'], 'value="mark"'));
						}
					}

				if ($reader === 'robin')
					{
					$robinMark = (int) $one('SELECT id FROM m_zqsw_mark WHERE account_id = ? AND person_id = ?', [$a, (int) $ctx['robin']]);
					$caseyMark = (int) $one('SELECT id FROM m_zqsw_mark WHERE account_id = ? AND person_id = ?', [$a, (int) $ctx['casey']]);
					$r = $get('mark/' . $robinMark);
					$check('FR readers: Robin opens the mark made for him (its own page, 200)', $r['status'] === 200, $r['thrown'] . ' ' . $r['status']);
					$r = $get('mark/' . $caseyMark);
					$check('FR readers: ... and not Casey\'s (404)', $r['status'] === 404 || str_contains($r['thrown'], 'NotFound'),
						$r['thrown'] . ' ' . $r['status']);
					}
				}
			else
				{
				// ---------------------------------------------------- OP: opens
				$r = $get('quizzes');
				$check('OP pupil: the quizzes page draws Start', $r['status'] === 200 && str_contains($r['body'], 'value="start"'),
					$r['thrown'] . ' ' . $r['status']);

				$r  = $send('quizzes', 'start', ['f_quiz' => (string) (int) $ctx['quiz']['A']]);
				$s1 = (int) $one('SELECT MAX(id) FROM m_zqsw_sitting WHERE account_id = ?', [$a]);
				$check('OP pupil: Start saves a sitting and goes to its own page: 303 sitting/<new>?done=saved', $s1 > 0 && $r['status'] === 303
					&& $r['location'] === $base . 'sitting/' . $s1 . '?done=saved', $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location']);
				$check('OP pupil: ... Robin\'s own sitting, in the page\'s project', $rows('SELECT quiz, course, person_id FROM m_zqsw_sitting WHERE id = ?',
					[$s1]) === [['quiz' => (int) $ctx['quiz']['A'], 'course' => $P, 'person_id' => (int) $ctx['robin']]]);
				$r = $get('sitting/' . $s1);
				$check('OP pupil: the page it went to opens (200)', $r['status'] === 200 && str_contains($r['body'], 'Sitting ' . $s1),
					$r['thrown'] . ' ' . $r['status']);

				$r  = $send('quizzes', 'start', ['f_quiz' => (string) (int) $ctx['quiz']['B']], true);
				$s2 = (int) $one('SELECT MAX(id) FROM m_zqsw_sitting WHERE account_id = ?', [$a]);
				$js = (array) json_decode($r['body'], true);
				$check('OP pupil: sent in the background, the JSON answer carries `opens`, the new sitting\'s address', $s2 > $s1 && $r['status'] === 200
					&& ($js['ok'] ?? null) === true && ($js['message'] ?? null) === 'Saved.' && is_string($js['opens'] ?? null)
					&& str_ends_with((string) $js['opens'], $base . 'sitting/' . $s2), $r['thrown'] . ' ' . $r['status'] . ' ' . $r['body']);

				$r = $send('quizzes', 'start', ['f_quiz' => '999999']);
				$check('OP pupil: a refused Start (a quiz not on the list) opens nothing: 422 on the same page', $r['status'] === 422
					&& $r['location'] === '' && (int) $one('SELECT MAX(id) FROM m_zqsw_sitting WHERE account_id = ?', [$a]) === $s2,
					$r['thrown'] . ' ' . $r['status']);

				// ------------------------------------ RV: right knew yes, on the real page
				$qa = (array) $ctx['qa'];
				$knew = static fn (int $sitting, int $question, string $said) => $send('sitting/' . $sitting, 'knew', ['f_question' => (string) $question,
					'f_knew' => $said]);
				$finish = static fn (int $sitting): array => $send('sitting/' . $sitting, 'finish', ['f_finished' => '1']);

				$r = $knew($s1, (int) $qa[0], 'no');
				$check('RV pupil: an answer saves on the sitting\'s page, marked self-reported', $r['status'] === 303
					&& $rows('SELECT sitting, question, knew, self_reported, person_id FROM m_zqsw_answer WHERE account_id = ? ORDER BY id', [$a])
					=== [['sitting' => $s1, 'question' => (int) $qa[0], 'knew' => 'no', 'self_reported' => 1, 'person_id' => (int) $ctx['robin']]],
					$r['thrown'] . ' ' . $r['status'] . ' ' . substr(strip_tags($r['body']), 0, 300));

				$r = $finish($s1);
				$check('RV pupil: "no" counts for nothing: 422 "2 steps still need a right answer."', $r['status'] === 422
					&& str_contains($r['body'], '2 steps still need a right answer.'), $r['thrown'] . ' ' . $r['status'] . ' '
					. substr(strip_tags($r['body']), 0, 300));

				$knew($s1, (int) $qa[0], 'yes');
				$r = $finish($s1);
				$check('RV pupil: one "yes": "1 step still needs a right answer."', $r['status'] === 422
					&& str_contains($r['body'], '1 step still needs a right answer.'), $r['thrown'] . ' ' . $r['status']);

				// Another quiz's question, answered "yes" on this sitting, is another step: it does not count.
				$q('INSERT INTO m_zqsw_answer (account_id, sitting, question, knew, course, person_id, added_by_id, self_reported, created_at,'
					. ' updated_at) VALUES (?, ?, ?, \'yes\', ?, ?, ?, 1, NOW(), NOW())', [$a, $s1, (int) $ctx['qb'], $P, (int) $ctx['robin'],
					(int) $ctx['robin']]);
				$r = $finish($s1);
				$check('RV pupil: a "yes" to another quiz\'s question does not count: still 1', $r['status'] === 422
					&& str_contains($r['body'], '1 step still needs a right answer.'), $r['thrown'] . ' ' . $r['status']);

				$knew($s1, (int) $qa[1], 'yes');
				$r = $finish($s1);
				$check('RV pupil: every question "yes": the finish saves, 303', $r['status'] === 303 && $r['location'] === $base . 'sitting/' . $s1
					. '?done=saved', $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' ' . substr(strip_tags($r['body']), 0, 300));
				$got = $rows('SELECT finished, self_reported FROM m_zqsw_sitting WHERE id = ?', [$s1]);
				$fin = $lines('zqsw.sitting.finished');
				$check('RV pupil: ... finished and marked self-reported (its answers are); its line says so', $got === [['finished' => 1,
					'self_reported' => 1]] && count($fin) === 1 && ($details($fin[0])[SelfReported::DETAIL] ?? null) === true, json_encode([$got, $fin]));

				$r = $finish($s2);
				$check('RV pupil: quiz B has no questions: "nothing to answer"', $r['status'] === 422
					&& str_contains($r['body'], 'There is nothing to answer here yet, so this cannot be done.'), $r['thrown'] . ' ' . $r['status']);
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'SW-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-sw-' . bin2hex(random_bytes(4));
$mods = $tmp . DIRECTORY_SEPARATOR . 'modules';
mkdir($mods, 0775, true);

/** Run this file again as a child: its checks are counted here. */
$child = static function (string $which, array $context) use ($tmp, $json, $check, &$pass, &$fail): bool
	{
	$file = $tmp . DIRECTORY_SEPARATOR . 'context-' . $which . '.json';
	file_put_contents($file, $json($context));

	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg(__FILE__) . ' ' . $which . ' ' . escapeshellarg($file) . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\ASW-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-site-words.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return false;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];

	return (int) $m[2] === 0;
	};

$c   = $services();
$pdo = $c->get(\PDO::class);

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
$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();

$clear = static function () use ($pdo): void
	{
	$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqsw\\_%'")
		->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id = 'zqsw'");
		}

	$pdo->exec("DELETE FROM modules WHERE id = 'zqsw'");
	$pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'zqsw%'");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqsw.%'");
	$pdo->exec("DELETE FROM search_docs WHERE kind LIKE 'zqsw\\_%'");
	};

// ================================================================= upload
$swap = static function (array $m, string $from, string $to): array
	{
	$m['actions.cbs'] = str_replace($from, $to, $m['actions.cbs'], $n);

	if ($n === 0)
		{
		throw new \LogicException('The test\'s own change found nothing to change: ' . $from);
		}

	return $m;
	};

// [code, name, change to the base, how many faults (null: any), words each fault list must hold]
$cases = [
	['OP', 'the base: opens, for and right knew yes all right', static fn (array $m): array => $m, 0, []],
	['OP', 'opens on a table with no row page', static fn (array $m): array => $swap($m, 'log zqsx.quiz.added}', "log zqsx.quiz.added\n    opens\n}"),
		1, ['the action `add_quiz` says `opens`, and no page of this module has `row` `quiz`']],
	['OP', 'opens with two row pages and none named', static function (array $m): array
		{
		$m['module.json']['pages'][] = ['path' => 'review/#', 'sheet' => 'review.cbs', 'kind' => 'project', 'permission' => 'zqsx.take',
			'title' => 'Review', 'row' => 'sitting'];
		$m['pages/review.cbs'] = "{page project}<p>Review {\$at.id}</p>{/page}\n";
		return $m;
		}, 1, ['`sitting/#`, `review/#` all have `row` `sitting`, so which one opens is not said']],
	['OP', 'opens on a set (the engine, at its line)', static fn (array $m): array => $swap($m, "right knew yes\n}", "right knew yes\n    opens\n}"),
		1, ['and `finish` is a set']],
	['OP', 'opens run by a reaction, its row\'s project unfilled', static function (array $m): array
		{
		$m['actions.cbs'] .= "\n{action auto_start\n    kind    add\n    table   sitting\n    fields  quiz\n    allow   zqsx.take\n"
			. "    log     zqsx.sitting.started\n    opens\n}\n\n{on zqsx.quiz.added\n    run   auto_start\n    with  quiz = \$event.row\n}\n";
		return $m;
		}, 2, ['`{on zqsx.quiz.added}` runs it. A reaction has no browser', 'has a `project` column, `course`, that the action does not fill']],
	['OP', 'opens with the row\'s project left unfilled', static fn (array $m): array => $swap($m,
		"fields  quiz\n    with    course = \$project.id\n", "fields  quiz\n"), 1, ['give the action `with course = $project.id`']],
	['FR', 'for on a table not owned', static function (array $m): array
		{
		$m['install.cbs'] = str_replace("{table mark\n    owned\n", "{table mark\n", $m['install.cbs']);
		return $m;
		}, null, ['`mark` is not marked `owned` in install.cbs. `for` says whose row it is']],
	['FR', 'for with no see_all', static function (array $m): array
		{
		unset($m['module.json']['tables']['mark']['see_all']);
		return $m;
		}, 1, ['says no `see_all`. Only someone who sees every row of `mark` may make one for another person']],
	['FR', 'for naming no field of the action', static fn (array $m): array => $swap($m, 'for     pupil', 'for     student'), 1,
		['says `for` student, and `student` is not one of the action\'s `fields`']],
	['FR', 'for naming a field of another type', static fn (array $m): array => $swap($m, 'for     pupil', 'for     points'), 1,
		['`points` is a count column. `for` names a `person` field']],
	['FR', 'for a person field not required', static fn (array $m): array => $swap($m, "{field mark.pupil\n    required\n}\n\n", ''), 1,
		['`pupil` is not `required`. A row made for nobody would belong to the person saving it']],
	['FR', 'for with two names', static fn (array $m): array => $swap($m, 'for     pupil', 'for     pupil points'), 1,
		['which is written `for <column>`']],
	['FR', 'for on a set (the engine, at its line)', static fn (array $m): array => $swap($m, "right knew yes\n}", "right knew yes\n    for pupil\n}"),
		1, ['and `finish` is a set']],
	['FR', 'for with nothing after it (the engine)', static fn (array $m): array => $swap($m, 'for     pupil', 'for'), 1,
		['`for` takes names or whole numbers after it, on its own line, and has none']],
	['RV', 'right knew maybe: not one of the choices', static fn (array $m): array => $swap($m, 'right knew yes', 'right knew maybe'), 1,
		['and maybe is not one of `answer.knew`\'s choices (yes, no), so no answer could ever be right']],
	['RV', 'right on a column with no choices', static fn (array $m): array => $swap($m, 'right knew yes', 'right sitting yes'), 1,
		['no action writes `answer.sitting` with `choices`']],
	['RV', 'right on a column the answers do not have', static fn (array $m): array => $swap($m, 'right knew yes', 'right known yes'), 1,
		['`known` is not a column of `answer`']],
	['RV', 'right with answers naming no step', static fn (array $m): array => $swap($m, "{field answer.question\n    required\n    one_of  question\n}",
		"{field answer.question\n    required\n    one_of  quiz\n}"), 1, ['`answer` has no `id` columns written with `one_of question`']],
	['RV', 'right with a wrong shape (four words)', static fn (array $m): array => $swap($m, 'right knew yes', 'right knew yes no'), 1,
		['or, where an answer picks no choice, `right <column> <value>`']],
	];

try
	{
	$clear();

	$registry = $c->get(ModuleRegistry::class);
	$options  = $c->get(Platform::class)->tableOptions();
	$n        = 0;

	foreach ($cases as [$code, $name, $make, $count, $words])
		{
		$dir = $tmp . DIRECTORY_SEPARATOR . 'upload' . DIRECTORY_SEPARATOR . 'c' . (++$n) . DIRECTORY_SEPARATOR . 'zqsx';
		$err = $thrown(static function () use ($writeModule, $dir, $make, $moduleOf): void
			{
			$writeModule($dir, $make($moduleOf('zqsx')));
			});

		if ($err !== '')
			{
			$check($code . ' upload ' . $n . ': ' . $name . ': the case could be made', false, $err);
			continue;
			}

		$out    = ModuleCheck::check($registry, $dir, 'zqsx', [], [], null, $options, [], ['zqsx.quiz.added']);
		$faults = (array) $out['faults'];
		$ok     = $count === null ? $faults !== [] : count($faults) === $count;

		foreach ($words as $w)
			{
			$ok = $ok && array_filter($faults, static fn (string $f): bool => str_contains($f, $w)) !== [];
			}

		$check($code . ' upload ' . $n . ': ' . $name . ': ' . ($count === null ? 'refused' : $count . ' fault(s)'), $ok, implode(' | ', $faults));

		if ($n === 1)
			{
			$review = implode(' | ', (array) ($out['review']['actions'] ?? []));
			$check('OP upload: the review says Start then opens the new row\'s own page', str_contains($review, 'then opens the new row\'s own page'),
				$review);
			$check('FR upload: ... that each mark belongs to the person chosen in `pupil`', str_contains($review,
				'each row belongs to the person chosen in `pupil`, not to the person saving it'), $review);
			$check('RV upload: ... and what the finish counts as right', str_contains($review, 'has a right answer in `answer` (an answer whose'
				. ' `knew` is yes)'), $review);
			}
		}

	// ============================================================== the site
	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Site words', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(SW_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen  = $person('owen@sw.local', 'Owen Owner', true);
	$sam   = $person('sam@sw.local', 'Sam Teacher', false);
	$tia   = $person('tia@sw.local', 'Tia Helper', false);
	$robin = $person('robin@sw.local', 'Robin Pupil', false);
	$casey = $person('casey@sw.local', 'Casey Pupil', false);
	$pat   = $person('pat@sw.local', 'Pat Parent', false);
	$olive = $person('olive@sw.local', 'Olive Outside', false);

	$P = $ins('INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, NOW())',
		[$a, 'M2 Site words', '', $owen]);
	$member = static fn (int $u, string $role) => $q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id,"
		. " created_at) VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $P, $u, $keys[$role]]);
	$member($owen, 'lead');
	$member($sam, 'lead');
	$member($tia, 'contributor');
	$member($robin, 'contributor');
	$member($casey, 'contributor');
	$member($pat, 'contributor');
	$q('INSERT INTO user_links (account_id, user_id, for_user_id, created_by_id, created_at, copy_notices) VALUES (?, ?, ?, NULL, NOW(), 0)',
		[$a, $pat, $robin]);

	// Contributors (the pupils, the parent and Tia) may take quizzes and teach, never see every mark: Tia shows a teacher
	// without "see all", and the pupils' pages show the `for` form drawn for nobody without it.
	foreach (['full' => ['zqsw.take', 'zqsw.teach', 'zqsw.see_all'], 'lead' => ['zqsw.take', 'zqsw.teach', 'zqsw.see_all'],
		'contributor' => ['zqsw.take', 'zqsw.teach']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], $perm]);
			}
		}

	$writeModule($mods . DIRECTORY_SEPARATOR . SW_MODULE, $moduleOf(SW_MODULE));

	if (!$child('accept', ['account' => $a, 'owen' => $owen, 'mods' => $mods]))
		{
		throw new \RuntimeException('zqsw was not accepted and switched on, so its words cannot be tried on pages');
		}

	// Quiz A with two questions, quiz B with none, quiz C's one question; written a day ago.
	$made = static fn (string $table, array $cols): int => $ins('INSERT INTO `m_zqsw_' . $table . '` (account_id, ' . implode(', ', array_keys($cols))
		. ', course, added_by_id, created_at, updated_at) VALUES (?, ' . implode(', ', array_fill(0, count($cols), '?'))
		. ', ?, ?, NOW() - INTERVAL 1 DAY, NOW() - INTERVAL 1 DAY)', array_merge([$a], array_values($cols), [$P, $sam]));
	$quiz = ['A' => $made('quiz', ['title' => 'Quiz A']), 'B' => $made('quiz', ['title' => 'Quiz B']), 'C' => $made('quiz', ['title' => 'Quiz C'])];
	$qa   = [$made('question', ['quiz' => $quiz['A'], 'title' => 'A one']), $made('question', ['quiz' => $quiz['A'], 'title' => 'A two'])];
	$qb   = $made('question', ['quiz' => $quiz['C'], 'title' => 'C one']);

	$ctx = ['account' => $a, 'mods' => $mods, 'project' => $P, 'owen' => $owen, 'sam' => $sam, 'tia' => $tia, 'robin' => $robin, 'casey' => $casey,
		'pat' => $pat, 'olive' => $olive, 'quiz' => $quiz, 'qa' => $qa, 'qb' => $qb];

	$child('pupil', $ctx);
	$child('teacher', $ctx);
	$child('tia', $ctx);

	foreach (['robin', 'casey', 'pat', 'sam', 'tia', 'olive'] as $reader)
		{
		$child('reader', $ctx + ['as' => $reader]);
		}

	// ForPerson::note(), on its own.
	$name = static fn (int $id): string => $id === 5 ? 'you' : 'Person ' . $id;
	$check('FR note(): " for <name>" only for a module line whose details name an owner', ForPerson::note([ForPerson::DETAIL => 7], true, $name)
		=== ' for Person 7' && ForPerson::note([ForPerson::DETAIL => 5], true, $name) === ' for you'
		&& ForPerson::note([ForPerson::DETAIL => 7], false, $name) === '' && ForPerson::note([ForPerson::DETAIL => '7'], true, $name) === ''
		&& ForPerson::note([], true, $name) === '');
	}
catch (\Throwable $e)
	{
	if ($pdo->inTransaction())
		{
		$pdo->rollBack();
		}

	$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}
finally
	{
	try
		{
		$clear();

		if (isset($a))
			{
			bfm_selftest_purge($pdo, $a);
			$pdo->prepare('DELETE FROM accounts WHERE id = ?')->execute([$a]);
			}
		}
	catch (\Throwable $e)
		{
		$check('cleaned up', false, get_class($e) . ': ' . $e->getMessage());
		}

	$rmTree($tmp);
	$check('nothing left: no zqsw table, module row or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()"
		. " AND table_name LIKE 'm\\_zqsw\\_%'") === 0 && (int) $one("SELECT COUNT(*) FROM modules WHERE id IN ('zqsw', 'zqsx')") === 0 && !is_dir($tmp));
	}

echo 'SW ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
