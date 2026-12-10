<?php
declare(strict_types=1);

/**
 * M1 self-test, section AT (M1 Part 11 step 21e): reactions and clean-ups.
 * Steps 21c's upload probe (devstatus m1p21c-probe.php, 12 cases) and 21d's
 * end-to-end probe (m1p21d-probe.php, 20 checks), made into checks that run
 * on the site itself, in a throwaway account.
 *
 *   upload   ModuleCheck on module folders made from the 20e test module
 *            (lessons taking comments, tags and files; owned work) with a
 *            `seen` table, two reactions and a clean-up: the base passes with
 *            its review lines; each refusal once (a clean-up on a table
 *            taking comments; another module's line; a point {on} in
 *            actions.cbs; a reaction in plugin.cbs; a clean-up in a page; a
 *            reaction running a change action; a value the event does not
 *            carry); `one_of` on an id column passes; (step 21f) `with` of
 *            the right type passes and is reviewed, of the wrong type is
 *            refused once; `one_of ... matching` passes with its column from
 *            the page, and is refused when the same form fills the column or
 *            an add fills it from nowhere
 *   posts    (step 21f; child `posts`, Robin, through the real page
 *            functions) `with` and `matching` on a form and its save: a
 *            question's page lists only that question's choices (not
 *            another's, not a binned one) and draws no box for the `with`
 *            columns; a choice of another question, or a binned one, is
 *            refused (422, the list's message, nothing saved, the redrawn
 *            list still narrowed); a passing post saves the question, the
 *            person and the project from the page whatever the form sends,
 *            and its log line records them; an answer's own page (a set
 *            form) lists its question's choices with the stored one chosen;
 *            the set refuses another question's choice and saves one of its
 *            own (from, to), then "same"
 *   event    ModuleReactionJob::eventOf(): each of core's seven events and a
 *            module's own line, the values each carries (person, project,
 *            item, row and the row's table), "for" before the actor, no
 *            person
 *   jobs     (children `accept` and `jobs`, as in tests/m1-posts.php: the
 *            engine allows one host a process) module zqre accepted and
 *            switched on through the Modules page's service; the cursor set
 *            at its module.switched_on line (P11-Q3 A). Then, with log lines
 *            written after it: ModuleReactionJob for the account. Each event
 *            kind runs its reaction as the event's person (member added: the
 *            member; item created: the item; item done for someone: the
 *            person it was done for, into an owned table, theirs; the
 *            module's own line: the row); each row added by that person,
 *            each line the module's label with the person as "for"; no
 *            reaction from a reaction's line (P11-Q1 A); no person, nothing
 *            (P11-Q2 A); refusals (no permission; the row in the bin) one
 *            Site log line each and counted on the Modules page (P11-Q4 A);
 *            nothing twice. The automatic line's notifications (NotifyRules):
 *            its person is not told, as owner or "for you"; the people
 *            responsible for them and "see all" are. ModuleCleanupJob:
 *            without `where`, with it, on an owned table (whoever's rows),
 *            a binned row left to the bin, one Site log line per table that
 *            lost rows, nothing the second time (P11-Q6 A, Q7 A). Off:
 *            nothing runs
 *
 * Run by bin/m1-selftest.php in a process of its own; prints FAIL lines and,
 * last, "AT <passed> <failed>". Module ids: zqrt (folders only) and zqre (on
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
use Bfm\Core\Cron\JobRegistry;
use Bfm\Core\Db\Platform;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Error\Logger;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Log\Actions;
use Bfm\Core\Modules\ModuleAdminService;
use Bfm\Core\Modules\ModuleCheck;
use Bfm\Core\Modules\ModuleForms;
use Bfm\Core\Modules\ModuleReactionJob;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Modules\ModuleRowWho;
use Bfm\Core\Notify\NotifyJob;
use Bfm\Core\Notify\NotifyKinds;
use Bfm\Core\Notify\NotifyRules;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\PermissionRegistry;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\RoleStore;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Projects\MembershipStore;
use Bfm\Core\Projects\ProjectStore;

const AT_MODULE   = 'zqre';
const AT_PASSWORD = 'Right-pass-21e';

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'accept', 'jobs', 'posts'], true))
	{
	echo "usage: m1-reactions.php [accept|jobs|posts <context file>]\n";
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
	echo '  FAIL  AT ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 700) . ')' : '') . "\n";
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

/**
 * Module zqre, put on the site by the `accept` child. Every column type a
 * reaction fills (person, project, item, the `id` row type), an owned table
 * with a "see all" feeding a `notify` kind, and a table only clean-ups touch.
 *
 * @return array<string, string|array<string,mixed>>
 */
$zqre = static function (): array
	{
	return [
		'module.json' => [
			'id' => AT_MODULE, 'name' => 'Reactions test', 'version' => '1.0.0', 'core' => '0.14.0',
			'permissions' => [
				['name' => 'zqre.see', 'scope' => 'project', 'label' => 'See the work', 'description' => 'See the work.'],
				['name' => 'zqre.diary.all', 'scope' => 'project', 'label' => 'See every diary', 'description' => 'See everyone\'s diary.'],
				],
			'pages' => [
				['path' => 'work/#', 'sheet' => 'work.cbs', 'kind' => 'project', 'permission' => 'zqre.see', 'title' => 'A piece of work', 'row' => 'work'],
				['path' => 'diary/#', 'sheet' => 'diary.cbs', 'kind' => 'project', 'permission' => 'zqre.see', 'title' => 'Diary', 'row' => 'diary'],
				// Step 21f: `with` and `matching` on a form.
				['path' => 'question/#', 'sheet' => 'question.cbs', 'kind' => 'project', 'permission' => 'zqre.see', 'title' => 'Question',
					'row' => 'question'],
				['path' => 'answer/#', 'sheet' => 'answer.cbs', 'kind' => 'project', 'permission' => 'zqre.see', 'title' => 'Answer', 'row' => 'answer'],
				],
			'log' => [
				['name' => 'zqre.work.added', 'says' => 'handed in {thing}'],
				['name' => 'zqre.seen.added', 'says' => 'was seen'],
				['name' => 'zqre.mark.added', 'says' => 'marked'],
				['name' => 'zqre.task.added', 'says' => 'noted an item'],
				['name' => 'zqre.diary.added', 'says' => 'wrote in the diary'],
				['name' => 'zqre.answer.added', 'says' => 'answered'],
				['name' => 'zqre.answer.changed', 'says' => 'changed an answer'],
				],
			'tables' => [
				'work'    => ['shows' => 'title', 'fields' => ['title' => ['label' => 'Title'], 'course' => ['label' => 'Course']]],
				'seen'    => ['fields' => ['who' => ['label' => 'Who'], 'course' => ['label' => 'Course']]],
				'mark'    => ['fields' => ['what' => ['label' => 'Work'], 'course' => ['label' => 'Course']]],
				'task'    => ['fields' => ['thing' => ['label' => 'Item'], 'course' => ['label' => 'Course']]],
				// `attempt` has no entry: no action writes it, and module.json may label only columns an action writes.
				'diary'   => ['page' => 'diary/#', 'see_all' => 'zqre.diary.all', 'label' => 'Diary', 'plural' => 'Diaries', 'fields' => ['course' => ['label' => 'Course']]],
				// Only the person's own pick is labelled: question, who and course come from the page.
				'choice'  => ['shows' => 'words'],
				'answer'  => ['fields' => ['choice' => ['label' => 'Your answer']]],
				],
			'notify' => [
				['name' => 'zqre_diary', 'label' => 'Diary lines (Reactions test)', 'start' => 'now', 'lines' => ['zqre.diary.added'],
					'who' => ['owner', 'responsible', 'see_all']],
				],
			],
		'install.cbs' => "{table work\n    title  text 100\n    course project\n}\n\n"
			. "{table seen\n    who    person\n    course project\n}\n\n"
			. "{table mark\n    what   id\n    course project\n}\n\n"
			. "{table task\n    thing  item\n    course project\n}\n\n"
			. "{table diary\n    owned\n    course project\n}\n\n"
			. "{table attempt\n    finished flag\n    course   project\n}\n\n"
			. "{table question\n    prompt text 100\n    course project\n}\n\n"
			. "{table choice\n    words    text 100\n    question id\n    course   project\n}\n\n"
			. "{table answer\n    question id\n    choice   id\n    who      person\n    course   project\n}\n",
		'actions.cbs' => "{action add_work kind add table work fields title, course allow zqre.see log zqre.work.added}\n\n"
			. "{action add_seen kind add table seen fields who, course allow zqre.see log zqre.seen.added}\n\n"
			. "{action add_mark kind add table mark fields what, course allow zqre.see log zqre.mark.added}\n\n"
			. "{action add_task kind add table task fields thing, course allow zqre.see log zqre.task.added}\n\n"
			. "{action add_diary kind add table diary fields course allow zqre.see log zqre.diary.added}\n\n"
			. "{field mark.what\n    required\n    one_of  work\n}\n\n"
			. "{on core.member.added\n    run   add_seen\n    with  who = \$event.person\n    with  course = \$event.project\n}\n\n"
			. "{on core.item.created\n    run   add_task\n    with  thing = \$event.item\n    with  course = \$event.project\n}\n\n"
			. "{on core.item.completed\n    run   add_diary\n    with  course = \$event.project\n}\n\n"
			. "{on zqre.work.added\n    run   add_mark\n    with  what = \$event.row\n    with  course = \$event.project\n}\n\n"
			. "{on zqre.mark.added\n    run   add_seen\n    with  who = \$event.person\n    with  course = \$event.project\n}\n\n"
			. "{cleanup seen\n    older  30 days\n}\n\n"
			. "{cleanup attempt\n    older  30 days\n    where  finished = 0\n}\n\n"
			. "{cleanup diary\n    older  10 days\n}\n\n"
			// Step 21f: the answer's question, person and project from the page; its choice one of that question's.
			. "{action give_answer\n    kind    add\n    table   answer\n    fields  choice\n    with    question = \$at.id\n"
			. "    with    who = \$reader.id\n    with    course = \$project.id\n    allow   zqre.see\n    log     zqre.answer.added\n}\n\n"
			. "{action rechoose\n    kind    set\n    table   answer\n    fields  choice\n    rows    any\n    allow   zqre.see\n"
			. "    log     zqre.answer.changed\n}\n\n"
			. "{field answer.choice\n    required\n    one_of  choice matching question\n}\n",
		'pages/work.cbs'     => "{page project}<article><h2>Work {\$at.id}</h2></article>{/page}\n",
		'pages/diary.cbs'    => "{page project}<article><h2>Diary {\$at.id}</h2></article>{/page}\n",
		'pages/question.cbs' => "{page project}<article><h2>Question {\$at.id}</h2>{part form give_answer}</article>{/page}\n",
		'pages/answer.cbs'   => "{page project}<article><h2>Answer {\$at.id}</h2>{part form rechoose}</article>{/page}\n",
		];
	};

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods']))
		{
		echo 'AT-' . $mode . " 0 1\n";
		exit(1);
		}

	$a = (int) $ctx['account'];

	try
		{
		if ($mode === 'accept')
			{
			$as = static function (int $user) use ($services, $ctx, $a): Container
				{
				$c = $services();
				$c->value('modules.dir', (string) $ctx['mods']);
				$tenant = $c->get(TenantContext::class);
				$tenant->bind($a);
				$sessions = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
				$new      = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm1-reactions');
				[$rec, $u] = $sessions->find($new->token);
				$c->get(SessionContext::class)->bind($rec, $u);

				return $c;
				};
			$admin = static fn (Container $c): ModuleAdminService => new ModuleAdminService(
				$c->get(ModuleRegistry::class), static fn (): \PDO => $c->get(\PDO::class), $c->get(TenantContext::class),
				$c->get(Permissions::class), $c->get(PermissionEngine::class), $c->get(SessionContext::class), $c->get(LoginThrottle::class),
				$c->get(CredentialStore::class), $c->get(ActivityLog::class), $c->get(Logger::class), $c->get(Platform::class), $basePath,
				bfm_core_version(), static fn (): int => $a, null);

			$done = null;
			$why  = '';

			try
				{
				$done = $admin($as((int) $ctx['owner']))->accept(AT_MODULE, AT_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts zqre, with its reactions and clean-ups', ($done['id'] ?? '') === AT_MODULE,
				$why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as((int) $ctx['owner']))->switchOn(AT_MODULE) === true);
			}
		elseif ($mode === 'posts')
			{
			// ------------------------------------------------- posts (21f)
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';
			require_once $basePath . '/core/pages/items.php';

			$P     = (int) $ctx['project'];
			$robin = (int) $ctx['robin'];
			$stu   = (int) $ctx['stu'];
			$q1    = (int) $ctx['q1'];
			$q2    = (int) $ctx['q2'];
			[$alpha, $beta, $gamma, $delta] = array_map('intval', (array) $ctx['choices']);

			$c = $services();
			$c->value('modules.dir', (string) $ctx['mods']);
			$tenant = $c->get(TenantContext::class);
			$tenant->bind($a);
			$sessions  = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
			$new       = $sessions->create($robin, 'browser', 'password', '192.0.2.9', 'm1-reactions');
			[$rec, $u] = $sessions->find($new->token);
			$c->get(SessionContext::class)->bind($rec, $u);
			$deps   = $c->get(Deps::class);
			$pdo    = $c->get(\PDO::class);
			$appUrl = (string) ($cfg['app']['url'] ?? '');

			$rows = static function (string $sql, array $p = []) use ($pdo): array
				{
				$s = $pdo->prepare($sql);
				$s->execute($p);

				return array_map(static fn (array $r): array => array_map(static fn (mixed $v): mixed => is_string($v)
					&& preg_match('/\A-?\d+\z/', $v) === 1 ? (int) $v : $v, $r), $s->fetchAll(\PDO::FETCH_ASSOC));
				};
			$req = static function (string $method, string $path, array $post = []) use ($appUrl, $P): Request
				{
				return (new Request($method, '/projects/' . $P . '/' . AT_MODULE . '/' . $path, [], $post, ['REQUEST_METHOD' => $method,
					'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm1-reactions'], [], $appUrl))
					->withRouteParams(['id' => (string) $P, 'module' => AT_MODULE, 'path' => $path]);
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
			$send = static fn (string $path, string $action, array $fields): array => $hit(static fn (): Response => module_post_project(
				$req('POST', $path, [ModuleForms::ACTION_FIELD => $action, ModuleForms::OCCURRENCE_FIELD => '1'] + $fields), $deps));
			// The f_choice list as drawn: id => words, a * after the one chosen.
			// One field, `one_of`, at most 10 rows: one button per row since step
			// 26a (P16-Q1 A), the chosen one aria-pressed; no drop-down.
			$listed = static function (string $html): array
				{
				if (str_contains($html, '<select') || preg_match('~<fieldset class="choices group answer"[^>]*>(.*?)</fieldset>~s', $html,
					$m) !== 1)
					{
					return ['no list'];
					}

				preg_match_all('~<button type="submit" class="btn-secondary" id="[^"]*" name="f_choice" value="([0-9]+)"'
					. '(?: aria-pressed="(true|false)")?>([^<]*)</button>~', $m[1], $o, PREG_SET_ORDER);
				$out = [];

				foreach ($o as $x)
					{
					$out[(int) $x[1]] = $x[3] . (($x[2] ?? '') === 'true' ? '*' : '');
					}

				return $out === [] ? ['no list'] : $out;
				};
			$said    = 'Your answer: pick one of the listed choices.';
			$answers = static fn (): array => $rows('SELECT id, question, choice, who, course, added_by_id FROM m_zqre_answer WHERE account_id = ?'
				. ' ORDER BY id', [$a]);
			$lines   = static fn (string $action): array => $rows('SELECT target_type, target_id, project_id, actor_user_id, details FROM activity_log'
				. ' WHERE account_id = ? AND action = ? ORDER BY id', [$a, $action]);
			$sorted  = static function (mixed $d): mixed
				{
				if (is_array($d))
					{
					ksort($d);
					}

				return $d;
				};

			$r = $get('question/' . $q1);
			$b = $r['body'];
			$check('posts: a question\'s page opens, its list only that question\'s choices (not another\'s, not a binned one)',
				$r['status'] === 200 && $listed($b) === [$alpha => 'Alpha', $beta => 'Beta'], $r['thrown'] . ' ' . json_encode($listed($b)));
			$check('posts: ... and no box for a `with` column (question, who, course)', $r['status'] === 200
				&& !str_contains($b, 'name="f_question"') && !str_contains($b, 'name="f_who"') && !str_contains($b, 'name="f_course"'));
			$r = $get('question/' . $q2);
			$check('posts: the other question\'s page lists only its own choice', $r['status'] === 200 && $listed($r['body']) === [$gamma => 'Gamma'],
				$r['thrown'] . ' ' . json_encode($listed($r['body'])));

			$r = $send('question/' . $q1, 'give_answer', ['f_choice' => (string) $gamma]);
			$check('posts: another question\'s choice is refused: 422, the list\'s message, the redrawn list still that question\'s, nothing saved',
				$r['status'] === 422 && str_contains($r['body'], $said) && $listed($r['body']) === [$alpha => 'Alpha', $beta => 'Beta']
				&& $answers() === [], $r['thrown'] . ' ' . $r['status'] . ' ' . json_encode($listed($r['body'])));
			$r = $send('question/' . $q1, 'give_answer', ['f_choice' => (string) $delta]);
			$check('posts: a binned choice of the right question is refused too (one_of\'s own check)', $r['status'] === 422
				&& str_contains($r['body'], $said) && $answers() === [], $r['thrown'] . ' ' . $r['status']);

			// The form may send anything for the `with` columns; none of it is read.
			$r = $send('question/' . $q1, 'give_answer', ['f_choice' => (string) $beta, 'f_question' => (string) $q2, 'f_who' => (string) $stu,
				'f_course' => '999999', 'question' => (string) $q2, 'who' => (string) $stu, 'course' => '999999']);
			$check('posts: a choice of its question saves: 303 back to the page with ?done=saved', $r['status'] === 303
				&& $r['location'] === '/projects/' . $P . '/zqre/question/' . $q1 . '?done=saved', $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location']);
			$saved = $answers();
			$aid   = (int) ($saved[0]['id'] ?? 0);
			$check('posts: the row: the question, the person and the project from the page, whatever the form sent; added by the person',
				$saved === [['id' => $aid, 'question' => $q1, 'choice' => $beta, 'who' => $robin, 'course' => $P, 'added_by_id' => $robin]],
				json_encode($saved));
			$l = $lines('zqre.answer.added');
			$check('posts: its log line: the action\'s own, the row, the project, every value given (the page\'s too)', count($l) === 1
				&& $l[0]['target_type'] === 'zqre_answer' && $l[0]['target_id'] === $aid && $l[0]['project_id'] === $P
				&& $l[0]['actor_user_id'] === $robin && $sorted(json_decode((string) $l[0]['details'], true)) === $sorted(['choice' => $beta,
				'question' => $q1, 'who' => $robin, 'course' => $P]), json_encode($l));

			$r = $get('answer/' . $aid);
			$check('posts: the answer\'s own page (a set form): its question\'s choices, the stored one chosen (the row\'s own `question`)',
				$r['status'] === 200 && $listed($r['body']) === [$alpha => 'Alpha', $beta => 'Beta*'], $r['thrown'] . ' '
				. json_encode($listed($r['body'])));
			$r = $send('answer/' . $aid, 'rechoose', ['f_choice' => (string) $gamma]);
			$check('posts: the set refuses another question\'s choice: 422, the message, the row unchanged', $r['status'] === 422
				&& str_contains($r['body'], $said) && ($answers()[0]['choice'] ?? 0) === $beta, $r['thrown'] . ' ' . $r['status']);
			$r = $send('answer/' . $aid, 'rechoose', ['f_choice' => (string) $alpha]);
			$check('posts: ... and saves one of its own: 303 ?done=saved; the question kept', $r['status'] === 303
				&& $r['location'] === '/projects/' . $P . '/zqre/answer/' . $aid . '?done=saved' && ($answers()[0]['choice'] ?? 0) === $alpha
				&& ($answers()[0]['question'] ?? 0) === $q1, $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location']);
			$l = $lines('zqre.answer.changed');
			$check('posts: the set\'s line: from and to', count($l) === 1 && json_decode((string) $l[0]['details'], true)
				=== ['choice' => ['from' => $beta, 'to' => $alpha]], json_encode($l));
			$r = $send('answer/' . $aid, 'rechoose', ['f_choice' => (string) $alpha]);
			$check('posts: the same choice again: ?done=same, no line', $r['status'] === 303
				&& $r['location'] === '/projects/' . $P . '/zqre/answer/' . $aid . '?done=same' && count($lines('zqre.answer.changed')) === 1,
				$r['thrown'] . ' ' . $r['status'] . ' ' . $r['location']);
			}
		else
			{
			// ------------------------------------------------------- jobs
			$c = $services();
			$c->value('modules.dir', (string) $ctx['mods']);
			$pdo = $c->get(\PDO::class);
			$q   = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
				{
				$s = $pdo->prepare($sql);
				$s->execute($p);
				return $s;
				};
			$rows = static fn (string $sql, array $p = []): array => $q($sql, $p)->fetchAll(\PDO::FETCH_ASSOC);
			$one  = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();
			// Numbers as numbers, whatever the driver hands back.
			$ints = static fn (array $list): array => array_map(static fn (array $r): array => array_map(
				static fn (mixed $v): mixed => is_string($v) && preg_match('/\A-?\d+\z/', $v) === 1 ? (int) $v : $v, $r), $list);

			$P     = (int) $ctx['project'];
			$owen  = (int) $ctx['owen'];
			$robin = (int) $ctx['robin'];
			$casey = (int) $ctx['casey'];
			$stu   = (int) $ctx['stu'];
			$pat   = (int) $ctx['pat'];
			$sam   = (int) $ctx['sam'];
			$item  = (int) $ctx['item'];
			$w1    = (int) $ctx['w1'];
			$w2    = (int) $ctx['w2'];
			$from  = (int) $ctx['from'];

			$jobs = [];

			foreach ($c->get(JobRegistry::class)->all() as $job)
				{
				$jobs[$job->name()] = $job;
				}

			$names = array_keys($jobs);
			$check('jobs: both are BFM Cron jobs: reactions every minute after mail, before the search sweep; clean-ups hourly after the cleanup',
				isset($jobs['modules.reactions'], $jobs['modules.cleanups']) && $jobs['modules.reactions']->everySeconds() === 60
				&& $jobs['modules.cleanups']->everySeconds() === 3600
				&& array_search('modules.reactions', $names, true) > array_search('mail', $names, true)
				&& array_search('modules.reactions', $names, true) < array_search('search', $names, true)
				&& array_search('modules.cleanups', $names, true) > array_search('cleanup', $names, true), implode(', ', $names));

			/** @var ModuleReactionJob $react */
			$react = $jobs['modules.reactions'];
			$out1  = $react->runAccount($a);

			// Heard in order: Casey added (ran), Stu added (refused), a member.added
			// naming nobody (skipped), Robin's item (ran), the item done by Owen
			// for Robin (ran), Robin's work (ran), Robin's binned work (refused).
			$check('reactions: four ran, two refused, the line naming nobody skipped', $out1 === ['ran' => 4, 'refused' => 2, 'skipped' => 1,
				'more' => false, 'fault' => null], json_encode($out1));

			// The parent made seen rows for Pat and Sam, and diary rows for them, by hand (for the clean-ups); not Owen's.
			$seen = $ints($rows('SELECT who, course, added_by_id FROM m_zqre_seen WHERE account_id = ? AND added_by_id <> ? ORDER BY id', [$a, $owen]));
			$check('member added: a seen row for the member (the event\'s person), in the project, added by the member', $seen === [
				['who' => $casey, 'course' => $P, 'added_by_id' => $casey]], json_encode($seen));
			$task = $ints($rows('SELECT thing, course, added_by_id FROM m_zqre_task WHERE account_id = ?', [$a]));
			$check('item created: the item (an `item` column), the project, added by whoever added the item', $task === [
				['thing' => $item, 'course' => $P, 'added_by_id' => $robin]], json_encode($task));
			$diary = $ints($rows('SELECT id, course, person_id, added_by_id FROM m_zqre_diary WHERE account_id = ? AND added_by_id <> ?', [$a, $owen]));
			$check('item done by Owen for Robin: the person it was done for; an owned table\'s row is theirs', count($diary) === 1
				&& $diary[0]['course'] === $P && $diary[0]['person_id'] === $robin && $diary[0]['added_by_id'] === $robin,
				json_encode($diary));
			$mark = $ints($rows('SELECT what, course, added_by_id FROM m_zqre_mark WHERE account_id = ?', [$a]));
			$check('the module\'s own line: the row it is about (an `id` column, one_of work), the project, added by its person', $mark === [
				['what' => $w1, 'course' => $P, 'added_by_id' => $robin]], json_encode($mark));

			$auto = $rows("SELECT * FROM activity_log WHERE account_id = ? AND id > ? AND action IN ('zqre.seen.added', 'zqre.task.added', 'zqre.diary.added',"
				. " 'zqre.mark.added') ORDER BY id", [$a, $from]);
			$autoFor = array_map(static fn (array $l): int => (int) $l['for_user_id'], $auto);
			sort($autoFor);
			$want = [$casey, $robin, $robin, $robin];
			sort($want);
			$check('their lines: no person as the actor, the module\'s label, the person as "for"', count($auto) === 4 && $autoFor === $want
				&& array_filter($auto, static fn (array $l): bool => $l['actor_user_id'] !== null || $l['actor_label'] !== 'module zqre'
				|| (int) $l['project_id'] !== $P) === [], json_encode($auto));
			$check('no reaction from a reaction\'s line: the mark line ran nothing (no seen row for Robin)',
				(int) $one('SELECT COUNT(*) FROM m_zqre_seen WHERE account_id = ? AND who = ?', [$a, $robin]) === 0);

			$ref = $rows("SELECT actor_user_id, for_user_id, actor_label, target_type, project_id, details FROM activity_log"
				. " WHERE account_id = ? AND id > ? AND action = 'module.reaction_refused' ORDER BY id", [$a, $from]);
			$d0  = json_decode((string) ($ref[0]['details'] ?? '{}'), true);
			$d1  = json_decode((string) ($ref[1]['details'] ?? '{}'), true);
			$check('refusals: one Site log line each, the module\'s label, for nobody, in the project', count($ref) === 2
				&& array_filter($ref, static fn (array $l): bool => $l['actor_user_id'] !== null || $l['for_user_id'] !== null
				|| $l['actor_label'] !== 'module zqre' || (int) $l['project_id'] !== $P) === [], json_encode($ref));
			$check('refusals: Stu (no zqre.see in the project): the event, the action, the entry, the person, the reason',
				($d0['module'] ?? '') === AT_MODULE && ($d0['event'] ?? '') === 'core.member.added' && ($d0['action'] ?? '') === 'add_seen'
				&& (int) ($d0['person'] ?? 0) === $stu && (int) ($d0['entry'] ?? 0) > $from
				&& str_contains((string) ($d0['reason'] ?? ''), 'Stu Stranger does not have `zqre.see` in that project'), json_encode($d0));
			$check('refusals: the work row in the bin: the reaction to its line is refused, with the field\'s reason',
				($d1['event'] ?? '') === 'zqre.work.added' && ($d1['action'] ?? '') === 'add_mark' && (int) ($d1['person'] ?? 0) === $robin
				&& (string) ($d1['reason'] ?? '') !== '', json_encode($d1));
			$mod = $rows("SELECT draw_faults, draw_fault_text FROM modules WHERE id = 'zqre'")[0] ?? [];
			$check('refusals: counted on the Modules page with the reason', (int) ($mod['draw_faults'] ?? 0) === 2
				&& str_contains((string) ($mod['draw_fault_text'] ?? ''), 'was refused and will not be tried again'), json_encode($mod));

			$cur  = (int) $one("SELECT last_log_id FROM module_cursors WHERE account_id = ? AND module_id = 'zqre'", [$a]);
			$upto = (int) $ctx['upto'];
			$check('the cursor is past every entry written before the run', $cur >= $upto, "cursor {$cur}, last before the run {$upto}");

			$out2 = $react->runAccount($a);
			$check('a second run: the mark line a reaction wrote is passed over, nothing runs', $out2 === ['ran' => 0, 'refused' => 0,
				'skipped' => 1, 'more' => false, 'fault' => null], json_encode($out2));
			$out3 = $react->runAccount($a);
			$check('a third run: nothing at all', $out3 === ['ran' => 0, 'refused' => 0, 'skipped' => 0, 'more' => false, 'fault' => null]
				&& (int) $one('SELECT COUNT(*) FROM m_zqre_seen WHERE account_id = ?', [$a]) === 3, json_encode($out3));

			// ---------------------------------------- the automatic line's notifications
			$tenant = new TenantContext();
			$tenant->bind($a);
			$reg = PermissionRegistry::core();
			$reg->registerModule('zqre', 'Reactions test', [
				'zqre.see'       => ['scope' => 'project', 'group' => '', 'label' => 'See the work', 'description' => ''],
				'zqre.diary.all' => ['scope' => 'project', 'group' => '', 'label' => 'See every diary', 'description' => ''],
				]);
			$engine = new PermissionEngine($reg, new RoleStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), new ProjectStore($pdo, $tenant),
				new MembershipStore($pdo, $tenant), $c->get(Logger::class));
			$actions = new Actions();
			$actions->addModule('zqre', 'zqre.diary.added', 'wrote in the diary', false, null);
			$kinds = new NotifyKinds();
			$kinds->addModule('zqre', 'zqre_diary', 'Diary lines (Reactions test)', 'now', ['zqre.diary.added'], ['owner', 'responsible', 'see_all']);
			$ready = $c->get(ModuleRegistry::class)->readyModules();
			$who   = new ModuleRowWho($pdo, $a, $engine, static fn (): array => array_intersect_key($ready, ['zqre' => true]));
			$rules = new NotifyRules($pdo, $a, $engine, $kinds, $actions, $who);
			$toldOf = static function (array $out): array
				{
				$t = [];

				foreach ($out as $n)
					{
					$t[(int) $n['user']] = $n['kind'] . '/' . $n['why'];
					}

				ksort($t);

				return $t;
				};

			$diaryLine = array_values(array_filter($auto, static fn (array $l): bool => $l['action'] === 'zqre.diary.added'))[0] ?? null;
			$check('notify: the diary line is there to tell about', is_array($diaryLine));
			$told = $toldOf($rules->entry(NotifyJob::entryOf((array) $diaryLine)));
			$check('notify: the automatic line tells the people responsible for its person and the "see all" holders',
				($told[$pat] ?? '') === 'zqre_diary/responsible' && ($told[$sam] ?? '') === 'zqre_diary/see_all', json_encode($told));
			$check('notify: ... never its own person: not as owner, not as "Changes made for you" (their own work, P11-Q2 A)',
				!isset($told[$robin]) && !in_array('for_you/for_you', $told, true), json_encode($told));
			$byHand = ['actor_user_id' => $owen, 'actor_label' => null] + (array) $diaryLine;
			$told2  = $toldOf($rules->entry(NotifyJob::entryOf($byHand)));
			$check('notify: the same line written by a person for Robin (no label) does tell her, "for you": the label is what differs',
				($told2[$robin] ?? '') === 'for_you/for_you', json_encode($told2));

			// --------------------------------------------------------- clean-ups
			// The reactions' own rows aged: Casey's seen row 40 days, Robin's diary row 15.
			$q('UPDATE m_zqre_seen SET created_at = UTC_TIMESTAMP() - INTERVAL 40 DAY WHERE account_id = ? AND who = ?', [$a, $casey]);
			$q('UPDATE m_zqre_diary SET created_at = UTC_TIMESTAMP() - INTERVAL 15 DAY WHERE account_id = ? AND person_id = ?', [$a, $robin]);
			$fromC = (int) $one('SELECT COALESCE(MAX(id), 0) FROM activity_log WHERE account_id = ?', [$a]);
			$outC  = $jobs['modules.cleanups']->runAccount($a);
			$check('clean-ups: three tables looked at, four rows removed', $outC['tables'] === 3 && $outC['removed'] === 4 && $outC['more'] === false
				&& $outC['fault'] === null, json_encode($outC));

			$seenLeft = $ints($rows('SELECT who, deleted_at IS NOT NULL AS binned FROM m_zqre_seen WHERE account_id = ? ORDER BY who', [$a]));
			$check('without `where`: the 40-day-old row gone; today\'s kept; an old row in the bin left to the bin', $seenLeft === [
				['who' => $pat, 'binned' => 0], ['who' => $sam, 'binned' => 1]], json_encode($seenLeft));
			$tries = $ints($rows('SELECT finished, DATEDIFF(NOW(), created_at) > 30 AS old FROM m_zqre_attempt WHERE account_id = ? ORDER BY finished, old',
				[$a]));
			$check('with `where finished = 0`: the old unfinished row gone; the old finished one and today\'s unfinished one kept', $tries === [
				['finished' => 0, 'old' => 0], ['finished' => 1, 'old' => 1]], json_encode($tries));
			$diaryLeft = array_map('intval', $q('SELECT person_id FROM m_zqre_diary WHERE account_id = ? ORDER BY person_id', [$a])
				->fetchAll(\PDO::FETCH_COLUMN));
			$check('an owned table: old rows go whoever\'s they are (Robin\'s and Pat\'s); Sam\'s of today is kept', $diaryLeft === [$sam],
				json_encode($diaryLeft));

			$cl = $rows("SELECT actor_user_id, for_user_id, actor_label, project_id, details FROM activity_log WHERE account_id = ? AND id > ?"
				. " AND action = 'module.cleaned_up' ORDER BY id", [$a, $fromC]);
			$det = array_map(static fn (array $l): array => json_decode((string) $l['details'], true), $cl);
			$byTable = array_column($det, null, 'table');
			$check('one Site log line per table that lost rows: the module\'s label, nobody, no project', count($cl) === 3
				&& array_filter($cl, static fn (array $l): bool => $l['actor_user_id'] !== null || $l['for_user_id'] !== null
				|| $l['actor_label'] !== 'module zqre' || $l['project_id'] !== null) === [], json_encode($cl));
			$check('... each with the count, the days and whether a `where` narrowed it',
				($byTable['seen'] ?? null) === ['module' => 'zqre', 'table' => 'seen', 'removed' => 1, 'older_than_days' => 30, 'where' => false]
				&& ($byTable['attempt'] ?? null) === ['module' => 'zqre', 'table' => 'attempt', 'removed' => 1, 'older_than_days' => 30, 'where' => true]
				&& ($byTable['diary'] ?? null) === ['module' => 'zqre', 'table' => 'diary', 'removed' => 2, 'older_than_days' => 10, 'where' => false],
				json_encode($det));

			$outC2 = $jobs['modules.cleanups']->runAccount($a);
			$check('a second clean-up run removes nothing and writes no line', $outC2['removed'] === 0 && $outC2['lines'] === []
				&& (int) $one("SELECT COUNT(*) FROM activity_log WHERE account_id = ? AND id > ? AND action = 'module.cleaned_up'", [$a, $fromC]) === 3,
				json_encode($outC2));

			// --------------------------------------------------------------- off
			$q("UPDATE account_modules SET off_at = UTC_TIMESTAMP() WHERE account_id = ? AND module_id = 'zqre'", [$a]);
			$q("INSERT INTO activity_log (account_id, actor_user_id, for_user_id, actor_label, action, target_type, target_id, project_id, details, created_at)"
				. " VALUES (?, ?, NULL, NULL, 'member.added', 'user', ?, ?, '{}', UTC_TIMESTAMP())", [$a, $owen, $pat, $P]);
			$offRun = $react->runAccount($a);
			$check('off: the reaction job runs nothing for it', $offRun === ['ran' => 0, 'refused' => 0, 'skipped' => 0, 'more' => false,
				'fault' => null] && (int) $one('SELECT COUNT(*) FROM m_zqre_seen WHERE account_id = ? AND who = ? AND deleted_at IS NULL', [$a, $pat]) === 1,
				json_encode($offRun));
			$q("UPDATE m_zqre_seen SET created_at = UTC_TIMESTAMP() - INTERVAL 60 DAY WHERE account_id = ?", [$a]);
			$offC = $jobs['modules.cleanups']->runAccount($a);
			$check('off: its clean-ups skip the account', $offC['tables'] === 0 && $offC['removed'] === 0
				&& (int) $one('SELECT COUNT(*) FROM m_zqre_seen WHERE account_id = ?', [$a]) === 2, json_encode($offC));
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'AT-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-at-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\AAT-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m1-reactions.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqre\\_%'")
		->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id = 'zqre'");
		}

	$pdo->exec("DELETE FROM modules WHERE id = 'zqre'");
	$pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'zqre%'");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqre.%'");
	$pdo->exec("DELETE FROM search_docs WHERE kind LIKE 'zqre\\_%'");
	};

// ================================================================= upload
// The 20e test module (lessons taking comments, tags and files; owned work),
// as step 21c's probe had it, with a `seen` table filled by two reactions and
// cleaned up. Checked as zqrt, folders only.
$zqrt = static function (): array
	{
	$m = [
		'module.json' => [
			'id' => 'zqrt', 'name' => 'Upload check 21e', 'version' => '1.0.0', 'core' => '0.14.0',
			'permissions' => [
				['name' => 'zqrt.see', 'scope' => 'project', 'label' => 'See lessons', 'description' => 'See the lessons and hand in work.'],
				['name' => 'zqrt.edit', 'scope' => 'project', 'label' => 'Write lessons', 'description' => 'Add, change and remove lessons.'],
				['name' => 'zqrt.work.all', 'scope' => 'project', 'label' => 'See all work', 'description' => 'See everyone\'s handed-in work.'],
				],
			'pages' => [
				['path' => 'lessons', 'sheet' => 'lessons.cbs', 'kind' => 'project', 'permission' => 'zqrt.see', 'title' => 'Lessons'],
				['path' => 'lesson/#', 'sheet' => 'lesson.cbs', 'kind' => 'project', 'permission' => 'zqrt.see', 'title' => 'Lesson', 'row' => 'lesson',
					'after_remove' => 'lessons'],
				['path' => 'work', 'sheet' => 'works.cbs', 'kind' => 'project', 'permission' => 'zqrt.see', 'title' => 'Work'],
				['path' => 'work/#', 'sheet' => 'work.cbs', 'kind' => 'project', 'permission' => 'zqrt.see', 'title' => 'Handed in', 'row' => 'work'],
				],
			'log' => [
				['name' => 'zqrt.lesson.added', 'says' => 'added the lesson {thing}', 'feed' => true, 'see' => 'zqrt.see'],
				['name' => 'zqrt.lesson.changed', 'says' => 'changed the lesson {thing}', 'feed' => true, 'see' => 'zqrt.see'],
				['name' => 'zqrt.lesson.removed', 'says' => 'removed the lesson {thing}'],
				['name' => 'zqrt.work.added', 'says' => 'handed in {thing}'],
				['name' => 'zqrt.seen.added', 'says' => 'was seen'],
				],
			'tables' => [
				'lesson' => ['shows' => 'title', 'page' => 'lesson/#', 'search' => ['body'], 'comments' => true, 'tags' => true, 'files' => true, 'label' => 'Lesson', 'plural' => 'Lessons',
					'fields' => ['title' => ['label' => 'Title'], 'body' => ['label' => 'Lesson text'], 'course' => ['label' => 'Course']]],
				'work'   => ['shows' => 'title', 'page' => 'work/#', 'see_all' => 'zqrt.work.all', 'label' => 'Work', 'plural' => 'Works',
					'fields' => ['title' => ['label' => 'What you did'], 'course' => ['label' => 'Course']]],
				'seen'   => ['fields' => ['who' => ['label' => 'Who'], 'course' => ['label' => 'Course']]],
				],
			'notify' => [
				['name' => 'zqrt_handed_in', 'label' => 'Work handed in (Upload check 21e)', 'start' => 'now', 'lines' => ['zqrt.work.added'],
					'who' => ['responsible', 'see_all']],
				],
			],
		'install.cbs' => "{table lesson\n    title  text 100\n    body   note\n    course project\n}\n\n"
			. "{table work\n    owned\n    title  text 100\n    course project\n}\n\n"
			. "{table seen\n    who    person\n    course project\n}\n",
		'actions.cbs' => "{action add_lesson kind add table lesson fields title, body, course allow zqrt.edit log zqrt.lesson.added}\n\n"
			. "{action edit_lesson kind change table lesson fields title, body allow zqrt.edit rows any log zqrt.lesson.changed}\n\n"
			. "{action drop_lesson kind remove table lesson allow zqrt.edit rows any log zqrt.lesson.removed}\n\n"
			. "{action add_work kind add table work fields title, course allow zqrt.see log zqrt.work.added}\n\n"
			. "{field lesson.title\n    required\n    length  2 80\n}\n\n"
			. "{field lesson.course required}\n\n"
			. "{field work.title\n    required\n    length  2 80\n}\n\n"
			. "{field work.course required}\n\n"
			. "{action add_seen kind add table seen fields who, course allow zqrt.see log zqrt.seen.added}\n\n"
			. "{on core.member.added\n    run   add_seen\n    with  who = \$event.person\n    with  course = \$event.project\n}\n\n"
			. "{on zqrt.work.added\n    run   add_seen\n    with  who = \$event.person\n    with  course = \$event.project\n}\n\n"
			. "{cleanup seen\n    older  30 days\n}\n",
		'pages/lesson.cbs'  => "{page project}\n<h2>Lesson {\$at.id}</h2>\n{part tags}\n{part files}\n{part comments}\n<h3>Change this lesson</h3>\n"
			. "{part form edit_lesson}\n{part form drop_lesson}\n{/page}\n",
		'pages/lessons.cbs' => "{data lessons\n    from   lesson\n    where  course = \$project.id\n    order  title\n    load   project\n}\n\n"
			. "{page project}\n<h2>Lessons</h2>\n<ul class=\"zqrt-lessons\">\n{each l in lessons}\n    <li><a href=\"./lesson/{l.id}\">{l.title}</a></li>\n"
			. "{/each}\n</ul>\n<h3>Add a lesson</h3>\n{part form add_lesson}\n{/page}\n",
		'pages/work.cbs'    => "{page project}\n<h2>Handed-in work {\$at.id}</h2>\n{/page}\n",
		'pages/works.cbs'   => "{data works\n    from   work\n    where  course = \$project.id\n    order  title\n    load   project\n}\n\n"
			. "{page project}\n<h2>Handed-in work</h2>\n<ul class=\"zqrt-works\">\n{each w in works}\n    <li><a href=\"./work/{w.id}\">{w.title}</a></li>\n"
			. "{/each}\n</ul>\n<h3>Hand in work</h3>\n{part form add_work}\n{/page}\n",
		];

	return $m;
	};

/** A `pick` table choosing a row of `opt`: its action's fields and (step 21f) `with` lines; labels only for the fields. */
$picks = static function (array $m, string $one, array $fields = ['choice', 'course'], array $with = []): array
	{
	$m['install.cbs'] .= "\n{table opt\n    title  text 50\n    course project\n}\n\n{table pick\n    choice id\n    course project\n}\n";
	$m['actions.cbs'] .= "\n{action add_pick\n    kind    add\n    table   pick\n    fields  " . implode(', ', $fields) . "\n"
		. implode('', array_map(static fn (string $w): string => '    with    ' . $w . "\n", $with))
		. "    allow   zqrt.see\n    log     zqrt.pick.added\n}\n"
		. "\n{field pick.choice\n    one_of  " . $one . "\n}\n";
	$m['module.json']['log'][]          = ['name' => 'zqrt.pick.added', 'says' => 'picked'];
	$m['module.json']['tables']['opt']  = ['shows' => 'title'];
	$m['module.json']['tables']['pick'] = ['fields' => array_intersect_key(['choice' => ['label' => 'Choice'], 'course' => ['label' => 'Course']],
		array_flip($fields))];

	return $m;
	};

/** U1 Part 0b: the base with a kind of its own (Class) and module.json `reactions` as given. */
$kinded = static function (array $m, array $reactions): array
	{
	$m['module.json']['kinds']     = [['name' => 'zqrt_class', 'label' => 'Class', 'plural' => 'Classes',
		'levels' => [['name' => 'Topic', 'plural' => 'Topics']]]];
	$m['module.json']['reactions'] = $reactions;

	return $m;
	};

// [name, change to the base, how many faults, words each fault must hold (one entry a fault)]
$cases = [
	['the base: two reactions and a clean-up', static fn (array $m): array => $m, 0, []],
	['a clean-up on a table that takes comments', static function (array $m): array
		{
		$m['actions.cbs'] .= "\n{cleanup lesson\n    older  7 days\n}\n";
		return $m;
		}, 1, ['{cleanup lesson} removes rows of `lesson`, which take comments, tags and files']],
	['a reaction to another module\'s line', static function (array $m): array
		{
		$m['actions.cbs'] .= "\n{on zqzz.note.added\n    run   add_seen\n    with  who = \$event.person\n    with  course = \$event.project\n}\n";
		return $m;
		}, 1, ['{on zqzz.note.added} reacts to a log line of another module']],
	['a point {on} in actions.cbs', static function (array $m): array
		{
		$m['actions.cbs'] .= "\n{on project.sidebar}<p>x</p>{/on}\n";
		return $m;
		}, 1, ['{on project.sidebar} adds to a named point, which belongs in plugin.cbs']],
	['a reaction in plugin.cbs', static function (array $m): array
		{
		$m['plugin.cbs'] = "{on core.member.removed\n    run   add_seen\n    with  who = \$event.person\n    with  course = \$event.project\n}\n";
		return $m;
		}, 1, ['zqrt/plugin.cbs', 'names an event, so it is a reaction, and reactions go in actions.cbs']],
	['a clean-up in a page', static function (array $m): array
		{
		$m['pages/lessons.cbs'] .= "\n{cleanup seen\n    older  3 days\n}\n";
		return $m;
		}, 1, ['zqrt/pages/lessons.cbs', '{cleanup} blocks go in actions.cbs']],
	['a reaction running a change action', static function (array $m): array
		{
		$m['actions.cbs'] .= "\n{on core.item.created\n    run   edit_lesson\n    with  title = \$event.item\n}\n";
		return $m;
		}, 1, ['runs `edit_lesson`, which is a `change` action, and a reaction can only add rows']],
	['a value the event does not carry', static function (array $m): array
		{
		$m['actions.cbs'] .= "\n{on core.member.removed\n    run   add_seen\n    with  who = \$event.item\n    with  course = \$event.project\n}\n";
		return $m;
		}, 1, ['`$event.item` is not something `core.member.removed` carries']],
	['`with` of the right type (filled on save since step 21f)', static function (array $m): array
		{
		$m['actions.cbs'] .= "\n{action add_seen_here\n    kind    add\n    table   seen\n    fields  who\n    with    course = \$project.id\n"
			. "    allow   zqrt.see\n    log     zqrt.seen.added\n}\n";
		return $m;
		}, 0, []],
	['`with` of the wrong type', static function (array $m): array
		{
		$m['actions.cbs'] .= "\n{action add_seen_odd\n    kind    add\n    table   seen\n    fields  course\n    with    who = \$project.id\n"
			. "    allow   zqrt.see\n    log     zqrt.seen.added\n}\n";
		return $m;
		}, 1, ['fills `who` (person) from $project.id, which is a project: it fills only a `project` column']],
	['`one_of` on an id column (allowed since engine 1.3.0)', static fn (array $m): array => $picks($m, 'opt'), 0, []],
	['`one_of ... matching`, the column from the page (since step 21f)', static fn (array $m): array => $picks($m, 'opt matching course',
		['choice'], ['course = $project.id']), 0, []],
	['`one_of ... matching` a column the same form fills', static fn (array $m): array => $picks($m, 'opt matching course'), 1,
		['says `one_of opt matching course` for `choice`, and `course` is a field of the same form']],
	['`one_of ... matching` a column an add fills from nowhere', static fn (array $m): array => $picks($m, 'opt matching course', ['choice']),
		1, ['fills `course` neither from the form nor from the page, so a new row\'s `course` would be empty']],
	// U1 Part 0b (M3 decision 3 (b)): module.json `reactions`, the kinds of project a reaction runs for.
	['`reactions` naming one of its own kinds', static fn (array $m): array => $kinded($m, ['core.member.added' => ['kinds' => ['zqrt_class']]]), 0, []],
	['`reactions` naming an event with no {on}', static fn (array $m): array => $kinded($m, ['core.member.removed' => ['kinds' => ['zqrt_class']]]),
		1, ['`reactions` names `core.member.removed`, and actions.cbs has no {on core.member.removed}']],
	['`reactions` naming a kind it does not bring', static fn (array $m): array => $kinded($m, ['core.member.added' => ['kinds' => ['zqrt_other']]]),
		1, ['`kinds` names `zqrt_other`, which is not in this module\'s `kinds`']],
	['`reactions` with a list in place of {"kinds": [...]}', static fn (array $m): array => $kinded($m, ['core.member.added' => ['zqrt_class']]),
		1, ['`reactions` `core.member.added` takes `kinds`, a list of 1 to']],
	// U1 decisions item 10: "unheld": "skip" passes over a person without the action's permission quietly.
	['`reactions` with "unheld": "skip"', static fn (array $m): array => $kinded($m, ['core.member.added' => ['kinds' => ['zqrt_class'], 'unheld' => 'skip']]),
		0, []],
	['`reactions` with "unheld" other than "skip"', static fn (array $m): array => $kinded($m, ['core.member.added' => ['kinds' => ['zqrt_class'],
		'unheld' => 'refuse']]), 1, ['and optionally "unheld": "skip"']],
	['`reactions` naming a kind of a module it does not need', static fn (array $m): array => $kinded($m, ['core.member.added' => ['kinds' => ['zqzz_class']]]),
		1, ['`kinds` names `zqzz_class`, a kind of a module this one does not need']],
	];

try
	{
	$registry = $c->get(ModuleRegistry::class);
	$options  = $c->get(Platform::class)->tableOptions();
	$n        = 0;

	foreach ($cases as [$name, $make, $count, $words])
		{
		$dir = $tmp . DIRECTORY_SEPARATOR . 'upload' . DIRECTORY_SEPARATOR . 'c' . (++$n) . DIRECTORY_SEPARATOR . 'zqrt';
		$writeModule($dir, $make($zqrt()));

		// One checking host a process: the first case registers every line the cases name.
		$out    = ModuleCheck::check($registry, $dir, 'zqrt', [], [], null, $options, [], ['zqzz.note.added', 'zqrt.pick.added']);
		$faults = (array) $out['faults'];
		$ok     = count($faults) === $count;

		foreach ($words as $w)
			{
			$ok = $ok && array_filter($faults, static fn (string $f): bool => str_contains($f, $w)) !== [];
			}

		$check('upload ' . $n . ': ' . $name . ': ' . $count . ' fault(s)', $ok, implode(' | ', $faults));

		if ($n === 1)
			{
			$review = implode(' | ', (array) ($out['review']['actions'] ?? []));
			$check('upload: the review lists each reaction and the clean-up', str_contains($review,
				'when core.member.added: runs add_seen as the event\'s person (who = person, course = project)')
				&& str_contains($review, 'when zqrt.work.added: runs add_seen as the event\'s person (who = person, course = project)')
				&& str_contains($review, 'clean-up: removes rows of m_zqrt_seen older than 30 days'), $review);
			}

		if ($n === 11)
			{
			$check('upload: ... and its action is reviewed', str_contains(implode(' | ', (array) ($out['review']['actions'] ?? [])),
				'add_pick: adds a row to m_zqrt_pick (needs zqrt.see)'));
			}

		// U1 Part 0b: the review says on which kinds a reaction runs.
		if ($n === 15)
			{
			$review = implode(' | ', (array) ($out['review']['actions'] ?? []));
			$check('upload: ... and the review says the reaction runs only in Classes', str_contains($review,
				'when core.member.added in Classes: runs add_seen as the event\'s person (who = person, course = project)')
				&& str_contains($review, 'when zqrt.work.added: runs add_seen'), $review);
			}

		// Step 21f: the review says what the page fills.
		if ($n === 9 || $n === 12)
			{
			$review = implode(' | ', (array) ($out['review']['actions'] ?? []));
			$check('upload: ... and the review says what the page fills', str_contains($review, $n === 9
				? 'add_seen_here: adds a row to m_zqrt_seen (needs zqrt.see); no page places its form; from the page: course = $project.id;'
					. ' recorded as zqrt.seen.added'
				: 'add_pick: adds a row to m_zqrt_pick (needs zqrt.see); no page places its form; from the page: course = $project.id'), $review);
			}
		}

	// ================================================================== event
	$P   = 40;
	$row = static fn (array $over): array => $over + ['id' => 1, 'actor_user_id' => 2, 'for_user_id' => null, 'actor_label' => null,
		'action' => '', 'target_type' => '', 'target_id' => null, 'project_id' => $P];

	foreach ([
		['core.member.added: the member, not who added them', ['action' => 'member.added', 'target_type' => 'user', 'target_id' => 5],
			['person' => 5, 'project' => $P, 'item' => null, 'row' => null, 'rowTable' => null]],
		['core.member.removed: the member', ['action' => 'member.removed', 'target_type' => 'user', 'target_id' => 6],
			['person' => 6, 'project' => $P, 'item' => null, 'row' => null, 'rowTable' => null]],
		['core.member.added naming no person (a project target): nobody', ['action' => 'member.added', 'target_type' => 'project',
			'target_id' => $P, 'actor_user_id' => null, 'actor_label' => 'bin/set-role.php'],
			['person' => null, 'project' => $P, 'item' => null, 'row' => null, 'rowTable' => null]],
		['core.project.archived: who archived it', ['action' => 'project.archived', 'target_type' => 'project', 'target_id' => $P],
			['person' => 2, 'project' => $P, 'item' => null, 'row' => null, 'rowTable' => null]],
		['core.project.unarchived for someone: the person it was done for', ['action' => 'project.unarchived', 'target_type' => 'project',
			'target_id' => $P, 'for_user_id' => 7], ['person' => 7, 'project' => $P, 'item' => null, 'row' => null, 'rowTable' => null]],
		['core.item.created: who added it, and the item', ['action' => 'item.created', 'target_type' => 'item', 'target_id' => 9],
			['person' => 2, 'project' => $P, 'item' => 9, 'row' => null, 'rowTable' => null]],
		['core.item.completed: the item', ['action' => 'item.completed', 'target_type' => 'item', 'target_id' => 11],
			['person' => 2, 'project' => $P, 'item' => 11, 'row' => null, 'rowTable' => null]],
		['core.file.added: who uploaded it; no item', ['action' => 'file.added', 'target_type' => 'file', 'target_id' => 4],
			['person' => 2, 'project' => $P, 'item' => null, 'row' => null, 'rowTable' => null]],
		['the module\'s own line: the row and its table', ['action' => 'zqre.work.added', 'target_type' => 'zqre_work', 'target_id' => 3],
			['person' => 2, 'project' => $P, 'item' => null, 'row' => 3, 'rowTable' => 'work']],
		['an own line whose kind is not the module\'s: the row, no table', ['action' => 'zqre.work.added', 'target_type' => 'zqzz_work',
			'target_id' => 3], ['person' => 2, 'project' => $P, 'item' => null, 'row' => 3, 'rowTable' => null]],
		['another module\'s line: no row', ['action' => 'zqzz.note.added', 'target_type' => 'zqzz_note', 'target_id' => 3],
			['person' => 2, 'project' => $P, 'item' => null, 'row' => null, 'rowTable' => null]],
		['no project, no actor, nobody for: nothing', ['action' => 'item.created', 'target_type' => 'item', 'target_id' => 0, 'actor_user_id' => null,
			'project_id' => null], ['person' => null, 'project' => null, 'item' => null, 'row' => null, 'rowTable' => null]],
		] as [$what, $over, $want])
		{
		$got = ModuleReactionJob::eventOf($row($over), 'zqre');
		$check('event: ' . $what, $got === $want, json_encode($got));
		}

	$check('event: a reaction\'s own lines are labelled `module <id>`', ModuleReactionJob::LABEL === 'module ');

	// =================================================================== jobs
	$clear();

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M1 Reactions', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(AT_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen  = $person('owen@at.local', 'Owen Owner', true);
	$robin = $person('robin@at.local', 'Robin Pupil', false);
	$casey = $person('casey@at.local', 'Casey Pupil', false);
	$stu   = $person('stu@at.local', 'Stu Stranger', false);
	$pat   = $person('pat@at.local', 'Pat Parent', false);
	$sam   = $person('sam@at.local', 'Sam Teacher', false);

	$P = $ins('INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, NOW())',
		[$a, '21e Reactions', '', $owen]);
	$member = static fn (int $u, string $role) => $q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id,"
		. " created_at) VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $P, $u, $keys[$role]]);
	$member($robin, 'contributor');
	$member($pat, 'contributor');
	$member($sam, 'lead');
	$q('INSERT INTO user_links (account_id, user_id, for_user_id, created_by_id, created_at, copy_notices) VALUES (?, ?, ?, NULL, NOW(), 0)',
		[$a, $pat, $robin]);

	// The module's permissions reach people through roles and the Full limit, as the role editor would give them.
	foreach (['full' => ['zqre.see', 'zqre.diary.all'], 'lead' => ['zqre.see', 'zqre.diary.all'], 'contributor' => ['zqre.see']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], $perm]);
			}
		}

	$writeModule($mods . DIRECTORY_SEPARATOR . AT_MODULE, $zqre());
	$before = (int) $one('SELECT COALESCE(MAX(id), 0) FROM activity_log WHERE account_id = ?', [$a]);

	if (!$child('accept', ['account' => $a, 'owner' => $owen, 'mods' => $mods]))
		{
		throw new \RuntimeException('zqre was not accepted and switched on, so the jobs cannot be checked');
		}

	$on  = (int) $one("SELECT MAX(id) FROM activity_log WHERE account_id = ? AND action = 'module.switched_on'", [$a]);
	$cur = $one("SELECT last_log_id FROM module_cursors WHERE account_id = ? AND module_id = 'zqre'", [$a]);
	$check('switch-on: the cursor is set at its own module.switched_on line, so the module hears only what happens from then (P11-Q3 A)',
		$on > $before && $cur !== false && (int) $cur === $on, 'cursor ' . var_export($cur, true) . ', switched_on ' . $on . ', before ' . $before);

	// Step 21f: two questions and their choices (one binned), then Robin's posts
	// in a process of her own. Their lines are no event any reaction hears.
	$qRow = static fn (string $prompt): int => $ins('INSERT INTO m_zqre_question (account_id, prompt, course, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, ?, ?, NOW(), NOW())', [$a, $prompt, $P, $owen]);
	$cRow = static fn (string $words, int $question, ?string $binned = null): int => $ins('INSERT INTO m_zqre_choice (account_id, words, question,'
		. ' course, added_by_id, deleted_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())', [$a, $words, $question, $P, $owen,
		$binned]);
	$q1 = $qRow('Which is first?');
	$q2 = $qRow('Which is third?');
	$choices = [$cRow('Alpha', $q1), $cRow('Beta', $q1), $cRow('Gamma', $q2), $cRow('Delta', $q1, '2026-10-01 00:00:00')];
	$child('posts', ['account' => $a, 'mods' => $mods, 'project' => $P, 'robin' => $robin, 'stu' => $stu, 'q1' => $q1, 'q2' => $q2,
		'choices' => $choices]);

	// What happens after: a member added, a stranger "added", a line naming
	// nobody, an item made and done, two pieces of work (one then binned).
	$log = static fn (?int $actor, ?int $for, ?string $label, string $action, string $type, ?int $target): int => $ins(
		'INSERT INTO activity_log (account_id, actor_user_id, for_user_id, actor_label, action, target_type, target_id, project_id, details, created_at)'
		. " VALUES (?, ?, ?, ?, ?, ?, ?, ?, '{}', UTC_TIMESTAMP())", [$a, $actor, $for, $label, $action, $type, $target, $P]);

	$member($casey, 'contributor');
	$log($owen, null, null, 'member.added', 'user', $casey);
	$log($owen, null, null, 'member.added', 'user', $stu);
	$log(null, null, 'bin/set-role.php', 'member.added', 'project', $P);
	$item = $ins('INSERT INTO items (account_id, project_id, parent_id, level, title, notes, position, created_by_id, created_at, deleted_at)'
		. ' VALUES (?, ?, NULL, 1, ?, NULL, 1, ?, NOW(), NULL)', [$a, $P, 'Read chapter 3', $robin]);
	$log($robin, null, null, 'item.created', 'item', $item);
	$log($owen, $robin, null, 'item.completed', 'item', $item);
	$work = static fn (string $title, ?string $binned): int => $ins('INSERT INTO m_zqre_work (account_id, title, course, added_by_id, deleted_at,'
		. ' created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())', [$a, $title, $P, $robin, $binned]);
	$w1 = $work('Etna essay', null);
	$log($robin, null, null, 'zqre.work.added', 'zqre_work', $w1);
	$w2 = $work('Old essay', null);
	$log($robin, null, null, 'zqre.work.added', 'zqre_work', $w2);
	$q('UPDATE m_zqre_work SET deleted_at = UTC_TIMESTAMP(), deleted_by_id = ? WHERE account_id = ? AND id = ?', [$robin, $a, $w2]);
	$upto = (int) $one('SELECT MAX(id) FROM activity_log WHERE account_id = ?', [$a]);

	// For the clean-ups: rows by age (the reactions' own rows are aged by the child after they are made).
	$aged = static fn (string $table, array $cols, int $days, ?string $binned = null) => $ins('INSERT INTO `m_zqre_' . $table . '` (account_id, '
		. implode(', ', array_keys($cols)) . ', added_by_id, deleted_at, created_at, updated_at) VALUES (?, '
		. implode(', ', array_fill(0, count($cols), '?')) . ', ?, ?, UTC_TIMESTAMP() - INTERVAL ' . $days . ' DAY, UTC_TIMESTAMP())',
		array_merge([$a], array_values($cols), [$owen, $binned]));
	$aged('seen', ['who' => $pat, 'course' => $P], 0);
	$aged('seen', ['who' => $sam, 'course' => $P], 40, '2026-10-01 00:00:00');
	$aged('attempt', ['finished' => 0, 'course' => $P], 40);
	$aged('attempt', ['finished' => 1, 'course' => $P], 40);
	$aged('attempt', ['finished' => 0, 'course' => $P], 0);
	$aged('diary', ['course' => $P, 'person_id' => $pat], 15);
	$aged('diary', ['course' => $P, 'person_id' => $sam], 0);

	$ctx = ['account' => $a, 'mods' => $mods, 'project' => $P, 'owen' => $owen, 'robin' => $robin, 'casey' => $casey, 'stu' => $stu,
		'pat' => $pat, 'sam' => $sam, 'item' => $item, 'w1' => $w1, 'w2' => $w2, 'from' => $on, 'upto' => $upto];

	// The child runs the reactions, then ages the rows they made, then the clean-ups.
	$child('jobs', $ctx);
	}
catch (\Throwable $e)
	{
	$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}
finally
	{
	try
		{
		// The module's tables first: their rows name the account's people, projects and items.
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
	$check('nothing left: no zqre table, module row or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()"
		. " AND table_name LIKE 'm\\_zqre\\_%'") === 0 && (int) $one("SELECT COUNT(*) FROM modules WHERE id IN ('zqre', 'zqrt')") === 0 && !is_dir($tmp));
	}

echo 'AT ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
