<?php
declare(strict_types=1);

/**
 * M1 self-test, section AU (M1 Part 12 step 22e): the site's three words on
 * actions, at_least, all_steps_seen and self_reported (core/Modules/Verbs/,
 * judged inside ModuleSave's step), end to end.
 *
 *   upload   step 22c's probe (devstatus m1p22c-probe.php, 28 cases) made
 *            into checks on module folders (zqvt, folders only): the base
 *            passes with its `+selfrep` steps and its review lines; each
 *            refusal once. P12 reading 6 A (Danny 11-03): an all_steps_seen
 *            whose steps or choices table is `owned` is accepted, and the
 *            review says each person counts only the rows they added
 *   learner  (child `learner`, Robin, through the real page functions
 *            module_page_project and module_post_project in a throwaway
 *            account; module zqvb accepted and on) at_least by a number, by
 *            an int setting's value in use (the account's, not the default),
 *            and per step: refused with the seconds left, passing once the
 *            row's created_at is aged past it. all_steps_seen: a wrong answer
 *            does not count; another quiz's step does not; another person's
 *            answer does not (the answers are owned); a binned answer does
 *            not; a step added after the row was started is not counted; a
 *            binned step is left out; "right" is judged at the save against
 *            the flags then (a key fixed, then broken again: re-finishing a
 *            finished row is judged first); a row with no steps is refused.
 *            The 422 page with both messages, the minimum's first. Nothing
 *            written by a refusal. self_reported on an add; a finish resting
 *            on a self-reported answer is marked, one where a checked answer
 *            counts first is not; the mark never cleared (a change, and a
 *            later finish on checked answers alone, leave it); the log
 *            lines carry it; the row's own page shows it. `self_reported`
 *            among an action's values is refused, and so is a save of a
 *            word-saying action given nothing to judge them with
 *   race     (children `race`, Robin) two finishes at once: the parent locks
 *            the sitting row the way a save does, a finish posted meanwhile
 *            waits on the lock, and is judged on what the first wrote: an
 *            answer binned meanwhile refuses it; a row finished meanwhile
 *            makes it "Nothing had changed." with no second line
 *   lines    (child `lines`) " (self-reported)" in a feed line (an add on a
 *            table that is not owned), in the Site log's sentences, and in
 *            a notification line told to the person responsible for the
 *            learner; never on a line whose save rested on checked answers
 *
 * Run by bin/m1-selftest.php in a process of its own; prints FAIL lines and,
 * last, "AU <passed> <failed>". Module ids: zqvt (folders only) and zqvb (on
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
use Bfm\Core\Modules\ModuleSave;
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

const AU_MODULE   = 'zqvb';
const AU_PASSWORD = 'Right-pass-22e';

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'accept', 'learner', 'race', 'lines'], true))
	{
	echo "usage: m1-verbs.php [accept|learner|race|lines <context file>]\n";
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
	echo '  FAIL  AU ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 700) . ')' : '') . "\n";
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
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm1-verbs');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

/** Numbers as numbers, whatever the driver hands back. */
$ints = static fn (array $list): array => array_map(static fn (array $r): array => array_map(
	static fn (mixed $v): mixed => is_string($v) && preg_match('/\A-?\d+\z/', $v) === 1 ? (int) $v : $v, $r), $list);

/**
 * Module zqvb, put on the site by the `accept` child: a quiz (quiz, question,
 * choice, an owned sitting, owned answers), laps timed by at_least alone,
 * and notes marked self-reported on a table that is not owned (so its lines
 * reach feeds).
 *
 * @return array<string, string|array<string,mixed>>
 */
$zqvb = static function (): array
	{
	return [
		'module.json' => [
			'id' => AU_MODULE, 'name' => 'Verbs test', 'version' => '1.0.0', 'core' => '0.14.0',
			'settings' => [
				['name' => 'zqvb_wait', 'type' => 'int', 'label' => 'Seconds per question', 'default' => 5, 'min' => 0, 'max' => 600],
				['name' => 'zqvb_rest', 'type' => 'int', 'label' => 'Seconds to rest', 'default' => 20, 'min' => 0, 'max' => 600],
				],
			'permissions' => [
				['name' => 'zqvb.take', 'scope' => 'project', 'label' => 'Take quizzes', 'description' => 'Take quizzes and run laps.'],
				['name' => 'zqvb.write', 'scope' => 'project', 'label' => 'Write quizzes', 'description' => 'Write quizzes.'],
				],
			'pages' => [
				['path' => 'quizzes', 'sheet' => 'quizzes.cbs', 'kind' => 'project', 'permission' => 'zqvb.take', 'title' => 'Quizzes'],
				['path' => 'sitting/#', 'sheet' => 'sitting.cbs', 'kind' => 'project', 'permission' => 'zqvb.take', 'title' => 'Sitting',
					'row' => 'sitting'],
				['path' => 'lap/#', 'sheet' => 'lap.cbs', 'kind' => 'project', 'permission' => 'zqvb.take', 'title' => 'Lap', 'row' => 'lap'],
				['path' => 'notes', 'sheet' => 'notes.cbs', 'kind' => 'project', 'permission' => 'zqvb.take', 'title' => 'Notes'],
				],
			'log' => [
				['name' => 'zqvb.quiz.added', 'says' => 'added a quiz'],
				['name' => 'zqvb.question.added', 'says' => 'added a question'],
				['name' => 'zqvb.choice.added', 'says' => 'added a choice'],
				['name' => 'zqvb.sitting.started', 'says' => 'started {thing}'],
				['name' => 'zqvb.sitting.finished', 'says' => 'finished {thing}'],
				['name' => 'zqvb.sitting.renamed', 'says' => 'renamed {thing}'],
				['name' => 'zqvb.answer.added', 'says' => 'answered'],
				['name' => 'zqvb.answer.known', 'says' => 'knew an answer'],
				['name' => 'zqvb.lap.started', 'says' => 'started {thing}'],
				['name' => 'zqvb.lap.done', 'says' => 'ran {thing}'],
				['name' => 'zqvb.lap.closed', 'says' => 'closed {thing}'],
				['name' => 'zqvb.note.added', 'says' => 'noted {thing}', 'feed' => true, 'see' => 'zqvb.take'],
				],
			'tables' => [
				'quiz'     => ['shows' => 'title', 'fields' => ['title' => ['label' => 'Title'], 'course' => ['label' => 'Course']]],
				'question' => ['shows' => 'title', 'fields' => ['quiz' => ['label' => 'Quiz'], 'title' => ['label' => 'Question'],
					'course' => ['label' => 'Course']]],
				'choice'   => ['shows' => 'title', 'fields' => ['question' => ['label' => 'Question'], 'title' => ['label' => 'Choice'],
					'correct' => ['label' => 'Right'], 'course' => ['label' => 'Course']]],
				// course comes from the page on these, so only the person's own fields are labelled.
				'sitting'  => ['shows' => 'label', 'page' => 'sitting/#', 'self_reported' => true, 'label' => 'Sitting', 'plural' => 'Sittings',
					'fields' => ['quiz' => ['label' => 'Quiz'], 'label' => ['label' => 'Name'], 'finished' => ['label' => 'Finished']]],
				'answer'   => ['self_reported' => true, 'fields' => ['sitting' => ['label' => 'Sitting'], 'choice' => ['label' => 'Your answer']]],
				'lap'      => ['shows' => 'label', 'fields' => ['label' => ['label' => 'Name'], 'done' => ['label' => 'Done'],
					'closed' => ['label' => 'Closed']]],
				'note'     => ['shows' => 'words', 'self_reported' => true, 'fields' => ['words' => ['label' => 'Note']]],
				],
			'notify' => [
				['name' => 'zqvb_finished', 'label' => 'Quizzes finished (Verbs test)', 'start' => 'now', 'lines' => ['zqvb.sitting.finished'],
					'who' => ['responsible']],
				],
			],
		'install.cbs' => "{table quiz\n    title  text 100\n    course project\n}\n\n"
			. "{table question\n    quiz   id\n    title  text 200\n    course project\n}\n\n"
			. "{table choice\n    question  id\n    title     text 200\n    correct   flag\n    course    project\n}\n\n"
			. "{table sitting\n    owned\n    quiz      id\n    label     text 50\n    finished  flag\n    course    project\n}\n\n"
			. "{table answer\n    owned\n    sitting  id\n    choice   id\n    course   project\n}\n\n"
			. "{table lap\n    owned\n    label   text 50\n    done    flag\n    closed  flag\n    course  project\n}\n\n"
			. "{table note\n    words   text 100\n    course  project\n}\n",
		'actions.cbs' => "{action add_quiz kind add table quiz fields title, course allow zqvb.write log zqvb.quiz.added}\n\n"
			. "{action add_question kind add table question fields quiz, title, course allow zqvb.write log zqvb.question.added}\n\n"
			. "{action add_choice kind add table choice fields question, title, correct, course allow zqvb.write log zqvb.choice.added}\n\n"
			. "{action start\n    kind    add\n    table   sitting\n    fields  quiz, label\n    with    course = \$project.id\n"
			. "    allow   zqvb.take\n    log     zqvb.sitting.started\n}\n\n"
			. "{action answer\n    kind    add\n    table   answer\n    fields  sitting, choice\n    with    course = \$project.id\n"
			. "    allow   zqvb.take\n    log     zqvb.answer.added\n}\n\n"
			. "{action knew\n    kind    add\n    table   answer\n    fields  sitting, choice\n    with    course = \$project.id\n"
			. "    allow   zqvb.take\n    log     zqvb.answer.known\n    self_reported\n}\n\n"
			. "{action finish\n    kind    set\n    table   sitting\n    fields  finished\n    allow   zqvb.take\n    rows    own\n"
			. "    log     zqvb.sitting.finished\n    all_steps_seen  question by quiz, answer by sitting, right choice.correct\n"
			. "    at_least  zqvb_wait seconds per step\n}\n\n"
			. "{action rename\n    kind    change\n    table   sitting\n    fields  label\n    allow   zqvb.take\n    rows    own\n"
			. "    log     zqvb.sitting.renamed\n}\n\n"
			. "{action start_lap\n    kind    add\n    table   lap\n    fields  label\n    with    course = \$project.id\n"
			. "    allow   zqvb.take\n    log     zqvb.lap.started\n}\n\n"
			. "{action done_lap\n    kind    set\n    table   lap\n    fields  done\n    allow   zqvb.take\n    rows    own\n"
			. "    log     zqvb.lap.done\n    at_least  30 seconds\n}\n\n"
			. "{action close_lap\n    kind    set\n    table   lap\n    fields  closed\n    allow   zqvb.take\n    rows    own\n"
			. "    log     zqvb.lap.closed\n    at_least  zqvb_rest seconds\n}\n\n"
			. "{action report\n    kind    add\n    table   note\n    fields  words\n    with    course = \$project.id\n"
			. "    allow   zqvb.take\n    log     zqvb.note.added\n    self_reported\n}\n\n"
			. "{field question.quiz\n    one_of  quiz\n}\n\n{field choice.question\n    one_of  question\n}\n\n"
			. "{field sitting.quiz\n    required\n    one_of  quiz\n}\n\n{field sitting.label\n    required\n    length  1 50\n}\n\n"
			. "{field answer.sitting\n    required\n    one_of  sitting\n}\n\n{field answer.choice\n    required\n    one_of  choice\n}\n\n"
			. "{field lap.label\n    required\n    length  1 50\n}\n\n{field note.words\n    required\n    length  1 100\n}\n",
		'pages/quizzes.cbs' => "{page project}<article><h2>Quizzes</h2>{part form start}{part form start_lap}</article>{/page}\n",
		'pages/sitting.cbs' => "{page project}<article><h2>Sitting {\$at.id}</h2>{part form answer}{part form knew}{part form finish}"
			. "{part form rename}</article>{/page}\n",
		'pages/lap.cbs'     => "{page project}<article><h2>Lap {\$at.id}</h2>{part form done_lap}{part form close_lap}</article>{/page}\n",
		'pages/notes.cbs'   => "{page project}<article><h2>Notes</h2>{part form report}</article>{/page}\n",
		];
	};

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods']))
		{
		echo 'AU-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owner'], $mods))->accept(AU_MODULE, AU_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts zqvb, with its three words', ($done['id'] ?? '') === AU_MODULE,
				$why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owner'], $mods))->switchOn(AU_MODULE) === true);
			}
		elseif ($mode === 'learner' || $mode === 'race')
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';
			require_once $basePath . '/core/pages/items.php';

			$P     = (int) $ctx['project'];
			$robin = (int) $ctx['robin'];
			$c     = $as($a, $robin, $mods);
			$deps  = $c->get(Deps::class);
			$pdo   = $c->get(\PDO::class);
			$app   = (string) ($cfg['app']['url'] ?? '');

			$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
				{
				$s = $pdo->prepare($sql);
				$s->execute($p);
				return $s;
				};
			$rows = static fn (string $sql, array $p = []): array => $ints($q($sql, $p)->fetchAll(\PDO::FETCH_ASSOC));
			$one  = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();
			$req  = static function (string $method, string $path, array $post = []) use ($app, $P): Request
				{
				return (new Request($method, '/projects/' . $P . '/' . AU_MODULE . '/' . $path, [], $post, ['REQUEST_METHOD' => $method,
					'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm1-verbs'], [], $app))
					->withRouteParams(['id' => (string) $P, 'module' => AU_MODULE, 'path' => $path]);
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
			// Which placement of a form part each form is: its place among the page's form parts, counted from 1.
			$placed = ['start' => 1, 'start_lap' => 2, 'answer' => 1, 'knew' => 2, 'finish' => 3, 'rename' => 4, 'done_lap' => 1, 'close_lap' => 2,
				'report' => 1];
			$send = static fn (string $path, string $action, array $fields): array => $hit(static fn (): Response => module_post_project(
				$req('POST', $path, [ModuleForms::ACTION_FIELD => $action, ModuleForms::OCCURRENCE_FIELD => (string) $placed[$action]] + $fields),
				$deps));
			$back = static fn (string $path, string $done = 'saved'): string => '/projects/' . $P . '/' . AU_MODULE . '/' . $path . '?done=' . $done;
			$age  = static fn (string $table, int $id, int $seconds) => $q('UPDATE `m_zqvb_' . $table . '` SET created_at = NOW() - INTERVAL '
				. $seconds . ' SECOND WHERE account_id = ? AND id = ?', [$a, $id]);
			$lines = static fn (string $action, ?int $target = null): array => $rows('SELECT target_id, details FROM activity_log WHERE account_id = ?'
				. ' AND action = ?' . ($target === null ? '' : ' AND target_id = ' . (int) $target) . ' ORDER BY id', [$a, $action]);
			$details = static fn (array $line): array => (array) json_decode((string) ($line['details'] ?? '{}'), true);

			if ($mode === 'race')
				{
				// One finish, posted while the parent holds the row's lock; the parent reads this line.
				$r = $send('sitting/' . (int) $ctx['sitting'], 'finish', ['f_finished' => '1']);
				echo 'RACE ' . json_encode(['status' => $r['status'], 'location' => $r['location'], 'thrown' => $r['thrown'],
					'one' => str_contains($r['body'], '1 step still needs a right answer.')]) . "\n";
				echo "AU-race 0 0\n";
				exit(0);
				}

			$ch   = (array) $ctx['ch'];
			$quiz = (array) $ctx['quiz'];
			$right = static fn (string $step): string => (string) (int) $ch[$step]['right'];
			$wrong = static fn (string $step): string => (string) (int) $ch[$step]['wrong'];

			// -------------------------------------------------------- starting
			$r = $get('quizzes');
			$check('learner: the quizzes page opens', $r['status'] === 200, $r['thrown'] . ' ' . $r['status']);

			$sittings = [];

			foreach (['First' => 'A', 'Keyed' => 'K', 'Empty' => 'E', 'Mixed' => 'C', 'Both' => 'D'] as $label => $which)
				{
				$r = $send('quizzes', 'start', ['f_quiz' => (string) (int) $quiz[$which], 'f_label' => $label]);
				$sittings[$label] = (int) $one('SELECT id FROM m_zqvb_sitting WHERE account_id = ? AND label = ?', [$a, $label]);

				if ($label === 'First')
					{
					$check('learner: Start (an add) saves a sitting: 303 back to the page', $r['status'] === 303 && $r['location'] === $back('quizzes'),
						$r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' ' . substr(strip_tags($r['body']), 0, 300));
					$got = $rows('SELECT quiz, label, course, person_id, self_reported, finished FROM m_zqvb_sitting WHERE account_id = ? AND id = ?',
						[$a, $sittings[$label]]);
					// M2 Part 4 step 4b (4b-Q1 A): a yes/no nothing writes is no (0), no longer empty.
					$check('learner: ... Robin\'s own row, its project from the page, not marked, not finished', $got === [['quiz' => (int) $quiz['A'],
						'label' => 'First', 'course' => $P, 'person_id' => $robin, 'self_reported' => 0, 'finished' => 0]], json_encode($got));
					}
				}

			$check('learner: five sittings started', count(array_filter($sittings)) === 5, json_encode($sittings));
			[$s1, $sk, $se, $sc, $sd] = array_values($sittings);

			// ---------------------------------------------- at_least, a number
			$r = $send('quizzes', 'start_lap', ['f_label' => 'Lap one']);
			$lap = (int) $one("SELECT id FROM m_zqvb_lap WHERE account_id = ? AND label = 'Lap one'", [$a]);
			$check('learner: a lap started', $r['status'] === 303 && $lap > 0, $r['thrown'] . ' ' . $r['status']);

			$age('lap', $lap, 10);
			$r = $send('lap/' . $lap, 'done_lap', ['f_done' => '1']);
			$check('at_least 30 seconds, 10 in: refused, 422, with the seconds left', $r['status'] === 422
				&& str_contains($r['body'], 'Too soon: this can be done 30 seconds after it was started.')
				&& preg_match('/Wait (19|20|21) more seconds, then try again\./', $r['body']) === 1, $r['thrown'] . ' ' . $r['status'] . ' '
				. substr(strip_tags($r['body']), 0, 400));
			$check('at_least: ... nothing written: not done, no line', (int) $one('SELECT COALESCE(done, 0) FROM m_zqvb_lap WHERE id = ?', [$lap]) === 0
				&& $lines('zqvb.lap.done') === []);
			$age('lap', $lap, 31);
			$r = $send('lap/' . $lap, 'done_lap', ['f_done' => '1']);
			$check('at_least: once the row is 31 seconds old, it passes: 303 saved, done, one line', $r['status'] === 303
				&& $r['location'] === $back('lap/' . $lap) && (int) $one('SELECT done FROM m_zqvb_lap WHERE id = ?', [$lap]) === 1
				&& count($lines('zqvb.lap.done')) === 1, $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location']);

			// --------------------------- at_least, an int setting's value in use
			$r = $send('lap/' . $lap, 'close_lap', ['f_closed' => '1']);
			$check('at_least zqvb_rest seconds: the account\'s 45, not module.json\'s default 20: refused at 31 seconds', $r['status'] === 422
				&& str_contains($r['body'], 'Too soon: this can be done 45 seconds after it was started.'), $r['thrown'] . ' ' . $r['status'] . ' '
				. substr(strip_tags($r['body']), 0, 400));
			$age('lap', $lap, 46);
			$r = $send('lap/' . $lap, 'close_lap', ['f_closed' => '1']);
			$check('at_least zqvb_rest seconds: passes at 46', $r['status'] === 303 && (int) $one('SELECT closed FROM m_zqvb_lap WHERE id = ?', [$lap]) === 1,
				$r['thrown'] . ' ' . $r['status']);

			// ------------------------ per step, and the 422 page with both messages
			$age('sitting', $s1, 10);
			$r  = $send('sitting/' . $s1, 'finish', ['f_finished' => '1']);
			$b  = $r['body'];
			$tooSoon = strpos($b, 'Too soon: this can be done 21 seconds after it was started.');
			$steps   = strpos($b, '3 steps still need a right answer.');
			$check('per step: 3 steps at the account\'s 7 seconds each, 10 in: 422 with both messages, the minimum\'s first', $r['status'] === 422
				&& $tooSoon !== false && $steps !== false && $tooSoon < $steps && preg_match('/Wait (10|11|12) more seconds/', $b) === 1,
				$r['thrown'] . ' ' . $r['status'] . ' ' . substr(strip_tags($b), 0, 500));
			$check('per step: ... the form is drawn again on the page, nothing written', str_contains($b, 'value="finish"')
				&& (int) $one('SELECT COALESCE(finished, 0) FROM m_zqvb_sitting WHERE id = ?', [$s1]) === 0 && $lines('zqvb.sitting.finished') === []);

			// --------------------------------------------------- all_steps_seen
			$age('sitting', $s1, 100);
			$r = $send('sitting/' . $s1, 'answer', ['f_sitting' => (string) $s1, 'f_choice' => $wrong('a1')]);
			$check('learner: an answer saves (an add on the sitting\'s page)', $r['status'] === 303 && $r['location'] === $back('sitting/' . $s1),
				$r['thrown'] . ' ' . $r['status'] . ' ' . substr(strip_tags($r['body']), 0, 300));
			$r = $send('sitting/' . $s1, 'finish', ['f_finished' => '1']);
			$check('all_steps_seen: a wrong answer counts for nothing: "3 steps", and no minimum now', $r['status'] === 422
				&& str_contains($r['body'], '3 steps still need a right answer.') && !str_contains($r['body'], 'Too soon'), $r['thrown'] . ' '
				. $r['status'] . ' ' . substr(strip_tags($r['body']), 0, 300));

			$send('sitting/' . $s1, 'answer', ['f_sitting' => (string) $s1, 'f_choice' => $right('a1')]);
			$send('sitting/' . $s1, 'answer', ['f_sitting' => (string) $s1, 'f_choice' => $right('a2')]);
			$r = $send('sitting/' . $s1, 'finish', ['f_finished' => '1']);
			$check('all_steps_seen: two right answers: "1 step still needs a right answer."', $r['status'] === 422
				&& str_contains($r['body'], '1 step still needs a right answer.'), $r['thrown'] . ' ' . $r['status']);

			$send('sitting/' . $s1, 'answer', ['f_sitting' => (string) $s1, 'f_choice' => $right('b1')]);
			$r = $send('sitting/' . $s1, 'finish', ['f_finished' => '1']);
			$check('all_steps_seen: a right answer to another quiz\'s step (another link) does not count', $r['status'] === 422
				&& str_contains($r['body'], '1 step still needs a right answer.'), $r['thrown'] . ' ' . $r['status']);

			$q('INSERT INTO m_zqvb_answer (account_id, sitting, choice, course, person_id, added_by_id, created_at, updated_at)'
				. ' VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())', [$a, $s1, (int) $right('a3'), $P, (int) $ctx['casey'], (int) $ctx['casey']]);
			$r = $send('sitting/' . $s1, 'finish', ['f_finished' => '1']);
			$check('all_steps_seen: another person\'s right answer pointing at Robin\'s sitting does not count (answers are owned)', $r['status'] === 422
				&& str_contains($r['body'], '1 step still needs a right answer.'), $r['thrown'] . ' ' . $r['status']);

			$send('sitting/' . $s1, 'answer', ['f_sitting' => (string) $s1, 'f_choice' => $right('a3')]);
			$mine = (int) $one('SELECT MAX(id) FROM m_zqvb_answer WHERE account_id = ? AND person_id = ? AND choice = ?', [$a, $robin, (int) $right('a3')]);
			$q('UPDATE m_zqvb_answer SET deleted_at = NOW(), deleted_by_id = ? WHERE account_id = ? AND id = ?', [$robin, $a, $mine]);
			$r = $send('sitting/' . $s1, 'finish', ['f_finished' => '1']);
			$check('all_steps_seen: Robin\'s own right answer, binned, does not count', $mine > 0 && $r['status'] === 422
				&& str_contains($r['body'], '1 step still needs a right answer.'), $r['thrown'] . ' ' . $r['status']);

			// A step added after the sitting started (its page never showed it), with a right choice nobody picked.
			$q('INSERT INTO m_zqvb_question (account_id, quiz, title, course, added_by_id, created_at, updated_at)'
				. ' VALUES (?, ?, ?, ?, ?, NOW(), NOW())', [$a, (int) $quiz['A'], 'Fourth', $P, (int) $ctx['sam']]);
			$a4 = (int) $pdo->lastInsertId();
			$q('INSERT INTO m_zqvb_choice (account_id, question, title, correct, course, added_by_id, created_at, updated_at)'
				. ' VALUES (?, ?, ?, 1, ?, ?, NOW(), NOW())', [$a, $a4, 'Fourth, right', $P, (int) $ctx['sam']]);
			$r = $send('sitting/' . $s1, 'finish', ['f_finished' => '1']);
			$check('all_steps_seen: a step made after the sitting started is not counted: still "1 step", not 2 (P12-Q6 A)', $a4 > 0
				&& $r['status'] === 422 && str_contains($r['body'], '1 step still needs a right answer.'), $r['thrown'] . ' ' . $r['status']);

			$q('UPDATE m_zqvb_question SET deleted_at = NOW(), deleted_by_id = ? WHERE account_id = ? AND id = ?', [(int) $ctx['sam'], $a,
				(int) $ctx['step']['a3']]);
			$r = $send('sitting/' . $s1, 'finish', ['f_finished' => '1']);
			$check('all_steps_seen: the missing step binned is left out: the finish passes, 303 saved', $r['status'] === 303
				&& $r['location'] === $back('sitting/' . $s1), $r['thrown'] . ' ' . $r['status'] . ' ' . substr(strip_tags($r['body']), 0, 300));
			$got = $rows('SELECT finished, self_reported FROM m_zqvb_sitting WHERE id = ?', [$s1]);
			$fin = $lines('zqvb.sitting.finished', $s1);
			$check('all_steps_seen: ... finished, not marked; one line, its change and no self_reported', $got === [['finished' => 1,
				'self_reported' => 0]] && count($fin) === 1 && ($details($fin[0])['finished']['to'] ?? null) === 1
				&& !array_key_exists(SelfReported::DETAIL, $details($fin[0])), json_encode([$got, $fin]));
			$r = $send('sitting/' . $s1, 'finish', ['f_finished' => '1']);
			$check('all_steps_seen: finishing again: judged first, passes, "Nothing had changed." (same), no second line', $r['status'] === 303
				&& $r['location'] === $back('sitting/' . $s1, 'same') && count($lines('zqvb.sitting.finished', $s1)) === 1,
				$r['thrown'] . ' ' . $r['status'] . ' ' . $r['location']);

			// --------------------------------- right is judged at the save (P12-Q7 A)
			$age('sitting', $sk, 100);
			$send('sitting/' . $sk, 'answer', ['f_sitting' => (string) $sk, 'f_choice' => (string) (int) $ch['k1']['x']]);
			$r = $send('sitting/' . $sk, 'finish', ['f_finished' => '1']);
			$check('key: the answer the key marks wrong: refused', $r['status'] === 422 && str_contains($r['body'], '1 step still needs a right answer.'),
				$r['thrown'] . ' ' . $r['status']);
			$q('UPDATE m_zqvb_choice SET correct = CASE id WHEN ? THEN 1 ELSE 0 END WHERE account_id = ? AND id IN (?, ?)',
				[(int) $ch['k1']['x'], $a, (int) $ch['k1']['x'], (int) $ch['k1']['y']]);
			$r = $send('sitting/' . $sk, 'finish', ['f_finished' => '1']);
			$check('key: the key fixed, the same answer finishes: judged against the flags as they are now', $r['status'] === 303
				&& (int) $one('SELECT finished FROM m_zqvb_sitting WHERE id = ?', [$sk]) === 1, $r['thrown'] . ' ' . $r['status']);
			$q('UPDATE m_zqvb_choice SET correct = 0 WHERE account_id = ? AND id = ?', [$a, (int) $ch['k1']['x']]);
			$r = $send('sitting/' . $sk, 'finish', ['f_finished' => '1']);
			$check('key: broken again, re-finishing the finished row is judged first and refused (22d reading 4); it stays finished',
				$r['status'] === 422 && str_contains($r['body'], '1 step still needs a right answer.')
				&& (int) $one('SELECT finished FROM m_zqvb_sitting WHERE id = ?', [$sk]) === 1, $r['thrown'] . ' ' . $r['status']);

			// ------------------------------------------------- a row with no steps
			$age('sitting', $se, 100);
			$r = $send('sitting/' . $se, 'finish', ['f_finished' => '1']);
			$check('no steps: refused, "nothing to answer", and no minimum (0 steps, 0 seconds)', $r['status'] === 422
				&& str_contains($r['body'], 'There is nothing to answer here yet, so this cannot be done.') && !str_contains($r['body'], 'Too soon')
				&& (int) $one('SELECT COALESCE(finished, 0) FROM m_zqvb_sitting WHERE id = ?', [$se]) === 0, $r['thrown'] . ' ' . $r['status']);

			// ------------------------------------------------------- self_reported
			$age('sitting', $sc, 100);
			$send('sitting/' . $sc, 'answer', ['f_sitting' => (string) $sc, 'f_choice' => $right('c1')]);
			$r = $send('sitting/' . $sc, 'knew', ['f_sitting' => (string) $sc, 'f_choice' => $right('c2')]);
			$knew = $rows('SELECT choice, self_reported FROM m_zqvb_answer WHERE account_id = ? AND sitting = ? ORDER BY id', [$a, $sc]);
			$check('self_reported on an add: 303; the row marked, the checked answer beside it not', $r['status'] === 303 && $knew === [
				['choice' => (int) $right('c1'), 'self_reported' => 0], ['choice' => (int) $right('c2'), 'self_reported' => 1]],
				$r['thrown'] . ' ' . $r['status'] . ' ' . json_encode($knew));
			$kl = $lines('zqvb.answer.known');
			$check('self_reported on an add: its log line says so; a checked answer\'s line does not', count($kl) === 1
				&& ($details($kl[0])[SelfReported::DETAIL] ?? null) === true
				&& array_filter($lines('zqvb.answer.added'), static fn (array $l): bool => array_key_exists(SelfReported::DETAIL, $details($l))) === [],
				json_encode($kl));

			$r = $send('sitting/' . $sc, 'finish', ['f_finished' => '1']);
			$got = $rows('SELECT finished, self_reported FROM m_zqvb_sitting WHERE id = ?', [$sc]);
			$fin = $lines('zqvb.sitting.finished', $sc);
			$check('a finish resting on a self-reported answer: saved, and marked (P12-Q9 A)', $r['status'] === 303 && $got === [['finished' => 1,
				'self_reported' => 1]], $r['thrown'] . ' ' . $r['status'] . ' ' . json_encode($got));
			$check('... its line carries self_reported: true', count($fin) === 1 && ($details($fin[0])[SelfReported::DETAIL] ?? null) === true,
				json_encode($fin));

			$r = $get('sitting/' . $sc);
			$check('the marked row\'s own page says so, above the sheet (drawn by the frame)', $r['status'] === 200
				&& str_contains($r['body'], 'class="pmeta row-mark"><strong>Self-reported.</strong>'), $r['thrown'] . ' ' . $r['status']);
			$r = $get('sitting/' . $s1);
			$check('... and a row finished on checked answers does not', $r['status'] === 200 && !str_contains($r['body'], 'row-mark'),
				$r['thrown'] . ' ' . $r['status']);

			$r = $send('sitting/' . $sc, 'rename', ['f_label' => 'Mixed again']);
			$got = $rows('SELECT label, self_reported FROM m_zqvb_sitting WHERE id = ?', [$sc]);
			$rl  = $lines('zqvb.sitting.renamed', $sc);
			$check('the mark is never cleared: a change of the row leaves it; that line does not carry it', $r['status'] === 303
				&& $got === [['label' => 'Mixed again', 'self_reported' => 1]] && count($rl) === 1
				&& !array_key_exists(SelfReported::DETAIL, $details($rl[0])), $r['thrown'] . ' ' . json_encode([$got, $rl]));

			$q('UPDATE m_zqvb_sitting SET finished = 0 WHERE id = ?', [$sc]);
			$send('sitting/' . $sc, 'answer', ['f_sitting' => (string) $sc, 'f_choice' => $right('c2')]);
			$r = $send('sitting/' . $sc, 'finish', ['f_finished' => '1']);
			$got = $rows('SELECT finished, self_reported FROM m_zqvb_sitting WHERE id = ?', [$sc]);
			$fin = $lines('zqvb.sitting.finished', $sc);
			$check('... nor by a later finish on checked answers alone (22d reading 3): still marked; that finish\'s line is not',
				$r['status'] === 303 && $got === [['finished' => 1, 'self_reported' => 1]] && count($fin) === 2
				&& !array_key_exists(SelfReported::DETAIL, $details($fin[1])), $r['thrown'] . ' ' . json_encode([$got, $fin]));

			$age('sitting', $sd, 100);
			$send('sitting/' . $sd, 'answer', ['f_sitting' => (string) $sd, 'f_choice' => $right('d1')]);
			$send('sitting/' . $sd, 'knew', ['f_sitting' => (string) $sd, 'f_choice' => $right('d1')]);
			$r = $send('sitting/' . $sd, 'finish', ['f_finished' => '1']);
			$got = $rows('SELECT finished, self_reported FROM m_zqvb_sitting WHERE id = ?', [$sd]);
			$fin = $lines('zqvb.sitting.finished', $sd);
			$check('a step with a checked and a self-reported right answer: the checked one counts first, the finish is not marked',
				$r['status'] === 303 && $got === [['finished' => 1, 'self_reported' => 0]] && count($fin) === 1
				&& !array_key_exists(SelfReported::DETAIL, $details($fin[0])), $r['thrown'] . ' ' . json_encode([$got, $fin]));

			$r = $send('notes', 'report', ['f_words' => 'Read it']);
			$note = $rows('SELECT words, course, self_reported FROM m_zqvb_note WHERE account_id = ?', [$a]);
			$nl   = $lines('zqvb.note.added');
			$check('self_reported on an add to a table that is not owned: marked, its line too', $r['status'] === 303 && $note === [['words' => 'Read it',
				'course' => $P, 'self_reported' => 1]] && count($nl) === 1 && ($details($nl[0])[SelfReported::DETAIL] ?? null) === true,
				$r['thrown'] . ' ' . json_encode([$note, $nl]));

			// ------------------------------------- `self_reported` is the site's own
			$save   = $c->get(ModuleSave::class);
			$target = ['name' => 'm_zqvb_note', 'scope' => ['sql' => '`account_id` = ?', 'params' => [$a]],
				'columns' => ['words' => 'text', 'course' => 'project'], 'owned' => false];
			$plan   = ['name' => 'report', 'kind' => 'add', 'table' => 'note', 'log' => 'zqvb.note.added',
				'fields' => ['words' => ['type' => 'text', 'rules' => []]], 'with' => [], 'words' => ['self_reported' => ['args' => [], 'line' => 1]]];
			$e1 = $thrown(static fn () => $save->save(AU_MODULE, $plan, $target, 'words', null, ['words' => 'Sly', 'self_reported' => 0], $robin, $robin));
			$plan2 = $plan;
			$plan2['fields']['self_reported'] = ['type' => 'flag', 'rules' => []];
			$e2 = $thrown(static fn () => $save->save(AU_MODULE, $plan2, $target, 'words', null, ['words' => 'Sly', 'self_reported' => 0], $robin,
				$robin));
			$e3 = $thrown(static fn () => $save->save(AU_MODULE, $plan, $target, 'words', null, ['words' => 'Sly'], $robin, $robin, null));
			$check('`self_reported` among an action\'s values is refused: not a field', str_contains($e1, 'LogicException')
				&& str_contains($e1, '`self_reported` is neither a field nor a `with` column'), $e1);
			$check('... and even if a plan made it one, it is the site\'s mark', str_contains($e2, 'LogicException')
				&& str_contains($e2, '`self_reported` is the site\'s mark; no form, `with` or reaction writes it.'), $e2);
			$check('a save of an action saying the site\'s words with nothing to judge them is refused', str_contains($e3, 'LogicException')
				&& str_contains($e3, 'was given nothing to judge them with'), $e3);
			$check('... and none of the three wrote anything', (int) $one('SELECT COUNT(*) FROM m_zqvb_note WHERE account_id = ?', [$a]) === 1);

			echo 'CTX ' . json_encode(['sittings' => $sittings]) . "\n";
			}
		else
			{
			// ---------------------------------------------------------- lines
			$P   = (int) $ctx['project'];
			$sc  = (int) $ctx['sc'];
			$c   = $as($a, (int) $ctx['sam'], $mods);
			$pdo = $c->get(\PDO::class);

			$text = static fn (array $parts): string => implode('', array_map(static fn (array $p): string => (string) ($p['text'] ?? ''), $parts));
			$feed = $c->get(FeedService::class)->home();
			$said = [];
			$ours = [];

			foreach ((array) ($feed['lines'] ?? []) as $l)
				{
				if (str_starts_with((string) ($l['action'] ?? ''), 'zqvb.'))
					{
					$ours[] = (string) $l['action'];
					$said[] = $text((array) ($l['parts'] ?? []));
					}
				}

			$check('feed: the self-reported note\'s line ends " (self-reported)"', in_array('Robin Pupil noted “Read it” (self-reported)', $said, true),
				json_encode($said, JSON_UNESCAPED_UNICODE));
			$check('feed: ... and it is the module\'s only line there (the owned tables\' lines stay out of feeds)', $ours === ['zqvb.note.added'],
				json_encode($ours));

			$site = json_encode($as($a, (int) $ctx['owen'], $mods)->get(FeedService::class)->site(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
			$check('Site log: the self-reported finish, the knew line and the note say so', str_contains((string) $site, 'finished “Mixed” (self-reported)')
				&& str_contains((string) $site, 'knew an answer (self-reported)') && str_contains((string) $site, 'noted “Read it” (self-reported)'),
				substr((string) $site, 0, 600));
			$check('Site log: ... and lines resting on checked answers do not', str_contains((string) $site, 'finished “Mixed again”')
				&& !str_contains((string) $site, 'finished “Mixed again” (self-reported)') && str_contains((string) $site, 'finished “First”')
				&& !str_contains((string) $site, 'finished “First” (self-reported)') && !str_contains((string) $site, 'renamed “Mixed again” (self-reported)'));

			// Notifications: the finish told to the person responsible for Robin, and drawn.
			$tenant = new TenantContext();
			$tenant->bind($a);
			$reg = PermissionRegistry::core();
			$reg->registerModule(AU_MODULE, 'Verbs test', [
				'zqvb.take'  => ['scope' => 'project', 'group' => '', 'label' => 'Take quizzes', 'description' => ''],
				'zqvb.write' => ['scope' => 'project', 'group' => '', 'label' => 'Write quizzes', 'description' => ''],
				]);
			$engine = new PermissionEngine($reg, new RoleStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), new ProjectStore($pdo, $tenant),
				new MembershipStore($pdo, $tenant), $c->get(Logger::class));
			$actions = new Actions();
			$actions->addModule(AU_MODULE, 'zqvb.sitting.finished', 'finished {thing}', false, null);
			$kinds = new NotifyKinds();
			$kinds->addModule(AU_MODULE, 'zqvb_finished', 'Quizzes finished (Verbs test)', 'now', ['zqvb.sitting.finished'], ['responsible']);
			$ready = $c->get(ModuleRegistry::class)->readyModules();
			$who   = new ModuleRowWho($pdo, $a, $engine, static fn (): array => array_intersect_key($ready, [AU_MODULE => true]));
			$rules = new NotifyRules($pdo, $a, $engine, $kinds, $actions, $who);
			$draw  = new NotifyLines($engine, new FeedLookup($pdo, $tenant), $kinds, $actions, new UserAccessStore($pdo, $tenant), $who);

			$finLines = $pdo->prepare("SELECT * FROM activity_log WHERE account_id = ? AND action = 'zqvb.sitting.finished' AND target_id = ? ORDER BY id");
			$finLines->execute([$a, $sc]);
			$fins = $finLines->fetchAll(\PDO::FETCH_ASSOC);
			$pat  = (int) $ctx['pat'];

			foreach ([0 => true, 1 => false] as $n => $marked)
				{
				$line = $fins[$n] ?? null;
				$told = [];

				foreach (is_array($line) ? $rules->entry(NotifyJob::entryOf($line)) : [] as $t)
					{
					$told[(int) $t['user']] = $t['kind'] . '/' . $t['why'];
					}

				$check('notify: finish ' . ($n + 1) . ' is told to Pat, responsible for Robin', ($told[$pat] ?? '') === 'zqvb_finished/responsible',
					json_encode($told));

				$stored = ['id' => $n + 1, 'action' => 'zqvb.sitting.finished', 'kind' => 'zqvb_finished', 'why' => 'responsible', 'copyOf' => null,
					'actor' => (int) ($line['actor_user_id'] ?? 0), 'for' => null, 'projectId' => $P, 'thingType' => 'zqvb_sitting', 'thingId' => $sc,
					'commentId' => null, 'thingName' => $marked ? 'Mixed' : 'Mixed again',
					'details' => (array) json_decode((string) ($line['details'] ?? '{}'), true), 'at' => (string) ($line['created_at'] ?? ''),
					'read' => false];
				$dp   = $draw->render($pat, [[$stored]])[0] ?? [];
				$said = NotifyLines::text($dp);
				// The line names the row as it is called now ("Mixed again"), whatever it was called then.
				$check('notify: finish ' . ($n + 1) . '\'s line ' . ($marked ? 'ends " (self-reported)"' : 'does not say self-reported'),
					str_starts_with($said, 'Robin Pupil finished “Mixed again”')
					&& ($marked ? str_ends_with($said, '” (self-reported)') : !str_contains($said, 'self-reported')),
					$said . ' ' . json_encode($dp, JSON_UNESCAPED_UNICODE));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'AU-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-au-' . bin2hex(random_bytes(4));
$mods = $tmp . DIRECTORY_SEPARATOR . 'modules';
mkdir($mods, 0775, true);

/** Run this file again as a child: its checks are counted here. Lines starting CTX are handed back, not printed. */
$child = static function (string $which, array $context) use ($tmp, $json, $check, &$pass, &$fail): ?array
	{
	$file = $tmp . DIRECTORY_SEPARATOR . 'context-' . $which . '.json';
	file_put_contents($file, $json($context));

	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg(__FILE__) . ' ' . $which . ' ' . escapeshellarg($file) . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AAU-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m1-verbs.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return null;
		}

	$back = [];

	foreach (array_slice($out, 0, -1) as $line)
		{
		if (str_starts_with($line, 'CTX '))
			{
			$back = (array) json_decode(substr($line, 4), true);
			continue;
			}

		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];

	return $back;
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

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqvb\\_%'")
		->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id = 'zqvb'");
		}

	$pdo->exec("DELETE FROM modules WHERE id = 'zqvb'");
	$pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'zqvb%'");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqvb.%'");
	$pdo->exec("DELETE FROM search_docs WHERE kind LIKE 'zqvb\\_%'");
	};

// ================================================================= upload
// Step 22c's probe module (quiz, question, choice, sitting and answer owned),
// as zqvt, folders only.
$zqvt = static function (): array
	{
	return [
		'module.json' => [
			'id' => 'zqvt', 'name' => 'Quiz upload check', 'version' => '1.0.0', 'core' => '0.14.0',
			'settings' => [['name' => 'zqvt_wait', 'type' => 'int', 'label' => 'Seconds per question', 'default' => 5, 'min' => 0,
				'max' => 600]],
			'permissions' => [
				['name' => 'zqvt.take', 'scope' => 'site', 'label' => 'Take', 'description' => 'Take quizzes.'],
				['name' => 'zqvt.write', 'scope' => 'site', 'label' => 'Write', 'description' => 'Write quizzes.'],
				],
			'tables' => [
				'quiz'     => ['shows' => 'title', 'fields' => ['title' => ['label' => 'Title']]],
				'question' => ['shows' => 'title', 'fields' => ['quiz' => ['label' => 'Quiz'], 'title' => ['label' => 'Question']]],
				'choice'   => ['shows' => 'title', 'fields' => ['question' => ['label' => 'Question'], 'title' => ['label' => 'Choice'],
					'correct' => ['label' => 'Right']]],
				'sitting'  => ['shows' => 'label', 'fields' => ['quiz' => ['label' => 'Quiz'], 'label' => ['label' => 'Name'],
					'finished' => ['label' => 'Finished']], 'self_reported' => true],
				'answer'   => ['fields' => ['sitting' => ['label' => 'Sitting'], 'choice' => ['label' => 'Choice']], 'self_reported' => true],
				],
			'log' => [
				['name' => 'zqvt.quiz.added', 'says' => 'added a quiz'],
				['name' => 'zqvt.question.added', 'says' => 'added a question'],
				['name' => 'zqvt.choice.added', 'says' => 'added a choice'],
				['name' => 'zqvt.sitting.started', 'says' => 'started a quiz'],
				['name' => 'zqvt.sitting.finished', 'says' => 'finished a quiz'],
				['name' => 'zqvt.answer.added', 'says' => 'answered'],
				['name' => 'zqvt.answer.known', 'says' => 'knew an answer'],
				],
			],
		'install.cbs' => "{table quiz\n    title  text 100\n}\n\n{table question\n    quiz   id\n    title  text 200\n}\n\n"
			. "{table choice\n    question  id\n    title     text 200\n    correct   flag\n}\n\n"
			. "{table sitting\n    owned\n    quiz      id\n    label     text 50\n    finished  flag\n}\n\n"
			. "{table answer\n    owned\n    sitting  id\n    choice   id\n}\n",
		'actions.cbs' => "{action add_quiz kind add table quiz fields title allow zqvt.write log zqvt.quiz.added}\n\n"
			. "{action add_question kind add table question fields quiz, title allow zqvt.write log zqvt.question.added}\n\n"
			. "{action add_choice kind add table choice fields question, title, correct allow zqvt.write log zqvt.choice.added}\n\n"
			. "{action start kind add table sitting fields quiz, label allow zqvt.take log zqvt.sitting.started}\n\n"
			. "{action answer kind add table answer fields sitting, choice allow zqvt.take log zqvt.answer.added}\n\n"
			. "{action knew\n    kind    add\n    table   answer\n    fields  sitting, choice\n    allow   zqvt.take\n"
			. "    log     zqvt.answer.known\n    self_reported\n}\n\n"
			. "{action finish\n    kind    set\n    table   sitting\n    fields  finished\n    allow   zqvt.take\n    rows    own\n"
			. "    log     zqvt.sitting.finished\n    all_steps_seen  question by quiz, answer by sitting, right choice.correct\n"
			. "    at_least  zqvt_wait seconds per step\n}\n\n"
			. "{field question.quiz\n    one_of  quiz\n}\n\n{field choice.question\n    one_of  question\n}\n\n"
			. "{field sitting.quiz\n    one_of  quiz\n}\n\n{field answer.sitting\n    one_of  sitting\n}\n\n"
			. "{field answer.choice\n    one_of  choice\n}\n",
		];
	};

$swap = static function (array $m, string $from, string $to): array
	{
	$m['actions.cbs'] = str_replace($from, $to, $m['actions.cbs']);

	return $m;
	};
$owned = static function (array $m, string $table, string $first): array
	{
	$m['install.cbs'] = str_replace('{table ' . $table . "\n    " . $first, '{table ' . $table . "\n    owned\n    " . $first, $m['install.cbs']);

	return $m;
	};

// [name, change to the base, how many faults, words each fault must hold (one entry a fault)]
$cases = [
	['the base: every word right', static fn (array $m): array => $m, 0, []],
	['at_least a number', static fn (array $m): array => $swap($m, 'zqvt_wait seconds per step', '30 seconds'), 0, []],
	['at_least 0 seconds', static fn (array $m): array => $swap($m, 'zqvt_wait seconds per step', '0 seconds'), 1,
		['(line 28): the action `finish` says `at_least` 0 seconds. The minimum is a whole number of seconds from 1 to 1,000,000,000.']],
	['at_least without `seconds`', static fn (array $m): array => $swap($m, 'zqvt_wait seconds per step', '30'), 1,
		['says `at_least`, which is written `at_least <seconds> seconds` or `at_least <seconds> seconds per step`']],
	['at_least in minutes', static fn (array $m): array => $swap($m, 'zqvt_wait seconds per step', '2 minutes'), 1,
		['which is written `at_least <seconds> seconds`']],
	['at_least an unknown setting', static fn (array $m): array => $swap($m, 'zqvt_wait seconds', 'zqvt_nope seconds'), 1,
		['`zqvt_nope` is not one of this module\'s settings in module.json. Its int settings: zqvt_wait.']],
	['at_least two groups', static fn (array $m): array => $swap($m, 'zqvt_wait seconds per step', '30 seconds, 10 seconds'), 1,
		['which is written `at_least <seconds> seconds`']],
	['at_least a setting that may go below 0', static function (array $m): array
		{
		$m['module.json']['settings'][0]['min'] = -5;
		return $m;
		}, 1, ['that setting may be set as low as -5. A number of seconds is not below 0']],
	['at_least a text setting', static function (array $m) use ($swap): array
		{
		$m['module.json']['settings'][] = ['name' => 'zqvt_words', 'type' => 'text', 'label' => 'Words', 'max' => 20, 'default' => ''];
		return $swap($m, 'zqvt_wait seconds', 'zqvt_words seconds');
		}, 1, ['`zqvt_words` seconds, a text setting. The minimum is a number of seconds, so it must be an int setting.']],
	['per step without all_steps_seen', static fn (array $m): array
		=> $swap($m, "    all_steps_seen  question by quiz, answer by sitting, right choice.correct\n", ''), 2,
		['`per step`, and says no `all_steps_seen`', '`tables` `sitting` says "self_reported": true, and nothing marks its rows']],
	['at_least on an add (the engine, at its line)', static fn (array $m): array => $swap($m,
		"    log     zqvt.answer.known\n    self_reported\n", "    log     zqvt.answer.known\n    self_reported\n    at_least 5 seconds\n"), 1,
		['zqvt/actions.cbs, line 18: `at_least` stands on change or set actions, and `knew` is an add.']],
	['all_steps_seen missing its right group', static fn (array $m): array => $swap($m, ', right choice.correct', ''), 1,
		['which is written `all_steps_seen <steps> by <column>, <answers> by <column>, right <column>.<flag>`']],
	['all_steps_seen an undeclared steps table', static fn (array $m): array => $swap($m, 'question by quiz', 'item by quiz'), 1,
		['with `item` as its steps, a table install.cbs does not declare. It declares: quiz, question, choice, sitting, answer.']],
	['all_steps_seen steps = the row', static fn (array $m): array => $swap($m, 'question by quiz', 'sitting by quiz'), 1,
		['It needs three different tables']],
	['all_steps_seen a link of the wrong type', static fn (array $m): array => $swap($m, 'question by quiz', 'question by title'), 1,
		['`title` must be an `id` column of both `question` and `sitting`']],
	['all_steps_seen a link the row does not have', static fn (array $m): array => $swap($m, 'question by quiz', 'question by nothing'), 1,
		['`nothing` must be an `id` column of both `question` and `sitting`']],
	['all_steps_seen on an action that writes the link', static fn (array $m): array
		=> $swap($m, "    kind    set\n    table   sitting\n    fields  finished\n", "    kind    change\n    table   sitting\n    fields  finished, quiz\n"),
		1, ['and the action writes `quiz` itself, so the save that is checked could change which steps it counts']],
	['all_steps_seen answers pointing elsewhere', static fn (array $m): array
		=> $swap($m, "{field answer.sitting\n    one_of  sitting\n}", "{field answer.sitting\n    one_of  quiz\n}"), 1,
		['give it `one_of quiz`, so it points at rows of another table, not `sitting`']],
	['all_steps_seen a flag that is not a flag', static fn (array $m): array => $swap($m, 'choice.correct', 'choice.title'), 1,
		['`title` must be a `flag` column of `choice`']],
	['all_steps_seen a choice column with no one_of', static fn (array $m): array => $swap($m, "{field answer.choice\n    one_of  choice\n}\n", ''),
		3, ['the action `answer` writes `choice`, an id column', 'the action `knew` writes `choice`, an id column',
		'no action writes `answer.choice` with `one_of <table>`']],
	['all_steps_seen choices with no link to the steps', static fn (array $m): array
		=> $swap($m, "{field choice.question\n    one_of  question\n}", "{field choice.question\n    one_of  quiz\n}"), 1,
		['`choice` has no `id` columns written with `one_of question`']],
	['self_reported on a table not marked', static function (array $m): array
		{
		unset($m['module.json']['tables']['answer']['self_reported']);
		return $m;
		}, 1, ['the action `knew` says `self_reported`, so module.json\'s `tables` `answer` needs "self_reported": true']],
	['finish row not marked while answers are', static function (array $m): array
		{
		unset($m['module.json']['tables']['sitting']['self_reported']);
		return $m;
		}, 1, ['`tables` `sitting` needs "self_reported": true: all_steps_seen finishes its rows from answers in `answer`']],
	['self_reported on a table nothing marks', static function (array $m): array
		{
		$m['module.json']['tables']['quiz']['self_reported'] = true;
		return $m;
		}, 1, ['`tables` `quiz` says "self_reported": true, and nothing marks its rows']],
	['self_reported run by a reaction', static function (array $m): array
		{
		$m['actions.cbs'] .= "\n{action note_known\n    kind    add\n    table   answer\n    fields  sitting\n    allow   zqvt.take\n"
			. "    log     zqvt.answer.known\n    self_reported\n}\n\n{on zqvt.sitting.started\n    run   note_known\n"
			. "    with  sitting = \$event.row\n}\n";
		return $m;
		}, 1, ['A reaction is not the person reporting, so the rows it saves cannot be marked as their own report.']],
	['self_reported on a remove (the engine, at its line)', static function (array $m): array
		{
		$m['actions.cbs'] .= "\n{action drop_answer\n    kind    remove\n    table   answer\n    allow   zqvt.take\n"
			. "    log     zqvt.answer.known\n    self_reported\n}\n";
		return $m;
		}, 1, ['`self_reported` stands on add, change or set actions, and `drop_answer` is a remove.']],
	['an unknown word (the engine)', static fn (array $m): array => $swap($m, "    self_reported\n}", "    self_report\n}"), 1,
		['`self_report` is not something a {action} block can say', 'and this site\'s own: at_least, all_steps_seen, self_reported']],
	['install.cbs declares self_reported', static function (array $m): array
		{
		$m['install.cbs'] = str_replace("    choice   id\n}", "    choice   id\n    self_reported flag\n}", $m['install.cbs']);
		return $m;
		}, 1, ['`answer` declares `self_reported`, a column the site adds to every module table itself']],
	// P12 reading 6 A (Danny 11-03): accepted, and said on the review page.
	['owned steps (a private deck of one\'s own questions)', static fn (array $m): array => $owned($m, 'question', 'quiz'), 0, []],
	['owned choices', static fn (array $m): array => $owned($m, 'choice', 'question'), 0, []],
	];

try
	{
	$clear();

	$registry = $c->get(ModuleRegistry::class);
	$options  = $c->get(Platform::class)->tableOptions();
	$n        = 0;

	foreach ($cases as [$name, $make, $count, $words])
		{
		$dir = $tmp . DIRECTORY_SEPARATOR . 'upload' . DIRECTORY_SEPARATOR . 'c' . (++$n) . DIRECTORY_SEPARATOR . 'zqvt';
		$writeModule($dir, $make($zqvt()));

		// One checking host a process: the first case registers every setting and line any case names.
		$out    = ModuleCheck::check($registry, $dir, 'zqvt', [], [], null, $options, ['zqvt_words'], ['zqvt.sitting.started']);
		$faults = (array) $out['faults'];
		$ok     = count($faults) === $count;

		foreach ($words as $w)
			{
			$ok = $ok && array_filter($faults, static fn (string $f): bool => str_contains($f, $w)) !== [];
			}

		$check('upload ' . $n . ': ' . $name . ': ' . $count . ' fault(s)', $ok, implode(' | ', $faults));

		$review = implode(' | ', (array) ($out['review']['actions'] ?? []));

		if ($n === 1)
			{
			$steps = array_map(static fn (array $s): string => (string) $s['name'], (array) $out['steps']);
			$check('upload: the base adds the mark\'s column to the two marked tables, and only them', in_array('sitting+selfrep', $steps, true)
				&& in_array('answer+selfrep', $steps, true) && count(array_filter($steps, static fn (string $s): bool => str_ends_with($s, '+selfrep'))) === 2,
				implode(', ', $steps));
			$check('upload: ... `self_reported` TINYINT(1) NOT NULL DEFAULT 0', ($out['sql']['answer+selfrep'] ?? '')
				=== 'ALTER TABLE `m_zqvt_answer` ADD COLUMN `self_reported` TINYINT(1) NOT NULL DEFAULT 0', (string) ($out['sql']['answer+selfrep'] ?? ''));
			$check('upload: the review says what the finish waits for (step 22e)', str_contains($review,
				'finish: sets one column of a row of m_zqvt_sitting (needs zqvt.take, own rows only); no page places its form; done only when every'
				. ' `question` row with this row\'s `quiz` has a right answer in `answer`; not sooner than the setting `zqvt_wait`\'s seconds per'
				. ' step after the row was started; recorded as zqvt.sitting.finished'), $review);
			$check('upload: ... and what knew marks', str_contains($review, 'knew: adds a row to m_zqvt_answer (needs zqvt.take); no page places'
				. ' its form; marks its rows self-reported; recorded as zqvt.answer.known'), $review);
			$check('upload: ... and says nothing of owned steps when none are', !str_contains($review, 'is owned'), $review);
			}

		if ($n === 2)
			{
			$check('upload: ... a number of seconds reads as one', str_contains($review, 'not sooner than 30 seconds after the row was started'), $review);
			}

		if ($n === 29 || $n === 30)
			{
			$t = $n === 29 ? 'question' : 'choice';
			$check('upload: ... the review says each person counts only the `' . $t . '` rows they added (P12 reading 6 A)', str_contains($review,
				'; `' . $t . '` is owned, so each person counts only the `' . $t . '` rows they added;'), $review);
			}
		}

	// ============================================================== the site
	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M1 Verbs', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(AU_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen  = $person('owen@au.local', 'Owen Owner', true);
	$robin = $person('robin@au.local', 'Robin Pupil', false);
	$casey = $person('casey@au.local', 'Casey Pupil', false);
	$sam   = $person('sam@au.local', 'Sam Teacher', false);
	$pat   = $person('pat@au.local', 'Pat Parent', false);

	$P = $ins('INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, NOW())',
		[$a, '22e Verbs', '', $owen]);
	$member = static fn (int $u, string $role) => $q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id,"
		. " created_at) VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $P, $u, $keys[$role]]);
	// The Owner is a member too, so the Site log names the project's things to them.
	$member($owen, 'lead');
	$member($robin, 'contributor');
	$member($casey, 'contributor');
	$member($pat, 'contributor');
	$member($sam, 'lead');
	$q('INSERT INTO user_links (account_id, user_id, for_user_id, created_by_id, created_at, copy_notices) VALUES (?, ?, ?, NULL, NOW(), 0)',
		[$a, $pat, $robin]);

	foreach (['full' => ['zqvb.take', 'zqvb.write'], 'lead' => ['zqvb.take', 'zqvb.write'], 'contributor' => ['zqvb.take']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], $perm]);
			}
		}

	$writeModule($mods . DIRECTORY_SEPARATOR . AU_MODULE, $zqvb());

	if ($child('accept', ['account' => $a, 'owner' => $owen, 'mods' => $mods]) === null)
		{
		throw new \RuntimeException('zqvb was not accepted and switched on, so its words cannot be checked');
		}

	// The account's own values (P12-Q5 A: an account's choice on Settings -> Modules), not module.json's defaults.
	foreach (['zqvb_wait' => '7', 'zqvb_rest' => '45'] as $k => $v)
		{
		$q('INSERT INTO settings (account_id, setting_key, setting_value, updated_by_id, updated_at) VALUES (?, ?, ?, ?, NOW())', [$a, $k, $v, $owen]);
		}

	// Quizzes, written a day ago, so every sitting starts after its steps.
	$made = static fn (string $table, array $cols): int => $ins('INSERT INTO `m_zqvb_' . $table . '` (account_id, ' . implode(', ', array_keys($cols))
		. ', course, added_by_id, created_at, updated_at) VALUES (?, ' . implode(', ', array_fill(0, count($cols), '?'))
		. ', ?, ?, NOW() - INTERVAL 1 DAY, NOW() - INTERVAL 1 DAY)', array_merge([$a], array_values($cols), [$P, $sam]));

	$quiz = [];
	$step = [];
	$ch   = [];

	foreach (['A' => ['a1', 'a2', 'a3'], 'B' => ['b1'], 'C' => ['c1', 'c2'], 'D' => ['d1'], 'E' => [], 'K' => ['k1'], 'R' => ['r1', 'r2']] as $which
		=> $steps)
		{
		$quiz[$which] = $made('quiz', ['title' => 'Quiz ' . $which]);

		foreach ($steps as $s)
			{
			$step[$s] = $made('question', ['quiz' => $quiz[$which], 'title' => 'Question ' . $s]);

			if ($s === 'k1')
				{
				// The key the teacher got wrong: x is the right answer, y is marked right.
				$ch[$s] = ['x' => $made('choice', ['question' => $step[$s], 'title' => 'k1 x', 'correct' => 0]),
					'y' => $made('choice', ['question' => $step[$s], 'title' => 'k1 y', 'correct' => 1])];
				continue;
				}

			$ch[$s] = ['right' => $made('choice', ['question' => $step[$s], 'title' => $s . ' right', 'correct' => 1]),
				'wrong' => $made('choice', ['question' => $step[$s], 'title' => $s . ' wrong', 'correct' => 0])];
			}
		}

	$ctx  = ['account' => $a, 'mods' => $mods, 'project' => $P, 'owen' => $owen, 'robin' => $robin, 'casey' => $casey, 'sam' => $sam, 'pat' => $pat,
		'quiz' => $quiz, 'step' => $step, 'ch' => $ch];
	$back = $child('learner', $ctx);
	$sc   = (int) ($back['sittings']['Mixed'] ?? 0);

	// ================================================================== race
	// Two sittings of quiz R, Robin's, started 100 seconds ago, both steps answered right.
	$sitting = static fn (string $label): int => $ins('INSERT INTO m_zqvb_sitting (account_id, quiz, label, finished, course, person_id, added_by_id,'
		. ' created_at, updated_at) VALUES (?, ?, ?, 0, ?, ?, ?, NOW() - INTERVAL 100 SECOND, NOW())', [$a, $quiz['R'], $label, $P, $robin, $robin]);
	$answer  = static fn (int $s, string $st): int => $ins('INSERT INTO m_zqvb_answer (account_id, sitting, choice, course, person_id, added_by_id,'
		. ' created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())', [$a, $s, $ch[$st]['right'], $P, $robin, $robin]);

	$race = static function (string $label, int $sittingId, callable $meanwhile) use ($pdo, $tmp, $json, $ctx): array
		{
		$file = $tmp . DIRECTORY_SEPARATOR . 'context-race-' . $label . '.json';
		file_put_contents($file, $json($ctx + ['sitting' => $sittingId]));

		// The first finish: the row locked as ModuleSave locks it, inside a transaction.
		$pdo->beginTransaction();
		$lock = $pdo->prepare('SELECT id FROM m_zqvb_sitting WHERE account_id = ? AND id = ? FOR UPDATE');
		$lock->execute([(int) $ctx['account'], $sittingId]);

		$proc = proc_open([PHP_BINARY, __FILE__, 'race', $file], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);

		if (!is_resource($proc))
			{
			$pdo->rollBack();

			return ['waited' => false, 'out' => 'could not start ' . PHP_BINARY];
			}

		// Wait until the second post's connection is waiting in its locking read (the
		// process list shows a user's own connections without the PROCESS right).
		$waited = false;
		$why    = '';

		for ($i = 0; $i < 120; $i++)
			{
			try
				{
				$n = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID()"
					. " AND INFO LIKE '%m\\_zqvb\\_sitting%FOR UPDATE%'")->fetchColumn();
				}
			catch (\Throwable $e)
				{
				sleep(6);
				$waited = null;
				$why    = get_class($e) . ': ' . $e->getMessage() . ' ';
				break;
				}

			if ($n > 0)
				{
				$waited = true;
				break;
				}

			usleep(250000);
			}

		$meanwhile();
		$pdo->commit();

		$out = (string) stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		proc_close($proc);

		$res = null;

		foreach (explode("\n", $out) as $line)
			{
			if (str_starts_with(trim($line), 'RACE '))
				{
				$res = json_decode(substr(trim($line), 5), true);
				}
			}

		return ['waited' => $waited, 'res' => is_array($res) ? $res : null, 'out' => $why . substr($out, 0, 500)];
		};

	$r1 = $sitting('Race one');
	$answer($r1, 'r1');
	$gone = $answer($r1, 'r2');
	$got  = $race('one', $r1, static fn () => $q('UPDATE m_zqvb_answer SET deleted_at = NOW(), deleted_by_id = ? WHERE id = ?', [$robin, $gone]));
	$check('race: a finish posted while the row is locked waits on the lock (seen in the process list)', $got['waited'] === true,
		var_export($got['waited'], true) . ' ' . $got['out']);
	$check('race: ... and is judged on what was committed meanwhile (an answer binned): refused, nothing written',
		($got['res']['status'] ?? 0) === 422 && ($got['res']['one'] ?? false) === true
		&& (int) $one('SELECT finished FROM m_zqvb_sitting WHERE id = ?', [$r1]) === 0
		&& (int) $one("SELECT COUNT(*) FROM activity_log WHERE account_id = ? AND action = 'zqvb.sitting.finished' AND target_id = ?", [$a, $r1]) === 0,
		$got['out']);

	$r2 = $sitting('Race two');
	$answer($r2, 'r1');
	$answer($r2, 'r2');
	$got = $race('two', $r2, static fn () => $q('UPDATE m_zqvb_sitting SET finished = 1 WHERE id = ?', [$r2]));
	$check('race: two finishes at once: the second waits, sees the first\'s write, "Nothing had changed.", no second line',
		$got['waited'] === true && ($got['res']['status'] ?? 0) === 303
		&& str_ends_with((string) ($got['res']['location'] ?? ''), '/zqvb/sitting/' . $r2 . '?done=same')
		&& (int) $one("SELECT COUNT(*) FROM activity_log WHERE account_id = ? AND action = 'zqvb.sitting.finished' AND target_id = ?", [$a, $r2]) === 0,
		$got['out']);

	// ================================================================= lines
	if ($sc > 0)
		{
		$child('lines', $ctx + ['sc' => $sc]);
		}
	else
		{
		$check('lines ran (the learner child handed back its sittings)', false);
		}

	// SelfReported::note(), on its own.
	$check('note(): " (self-reported)" only for a module line whose details say true', SelfReported::note(['self_reported' => true], true)
		=== ' (self-reported)' && SelfReported::note(['self_reported' => true], false) === '' && SelfReported::note(['self_reported' => 1], true) === ''
		&& SelfReported::note([], true) === '');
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
		// The module's tables first: their rows name the account's people and projects.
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
	$check('nothing left: no zqvb table, module row or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()"
		. " AND table_name LIKE 'm\\_zqvb\\_%'") === 0 && (int) $one("SELECT COUNT(*) FROM modules WHERE id IN ('zqvb', 'zqvt')") === 0 && !is_dir($tmp));
	}

echo 'AU ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
