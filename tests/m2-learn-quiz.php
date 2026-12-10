<?php
declare(strict_types=1);

/**
 * M2 self-test, section LG (M2 Part 4 step 4a, P4-Q3 A and P4-Q6 A): a
 * lesson's quiz, its questions and their choices, set up on the Teach tab,
 * the real files in modules-src/learn/ uploaded under the throwaway id zqln
 * (modules-src/learn.md). Check names start LG.
 *
 *   accept   (child) the copy accepted and switched on (quiz, question and
 *            choice, each naming the row above it; three Teach pages)
 *   teach1   (child, Tess, Teach) a lesson's Teach page: "No quiz yet" and
 *            "Add a quiz", which opens the new quiz (its lesson and course
 *            from the page); then no "Add a quiz" and a crafted one 404; the
 *            Teach tab marks the lesson; the quiz's page adds questions
 *            (opening each), a question's page adds its choices (back to
 *            it), with refusals; the counts of choices and right ones; a
 *            choice, a question and the quiz changed; another course's quiz
 *            404 here; a question binned
 *   pupil1   (child, Pia) the lesson with a quiz has no "I've finished this
 *            lesson" (a crafted post 404); one without still has it; the
 *            Teach pages and their posts 403
 *   teach2   (child, Tess) the quiz binned: its question 404 (`names`), the
 *            lesson's "Add a quiz" back; the Bin page lists both
 *   pupil2   (child, Pia) "I've finished this lesson" back on that lesson
 *   teach3   (child, Tess) the quiz restored, with its question and choices
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "LG <passed> <failed>". Everything is removed at the end, and anything
 * a crashed run left is removed first.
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
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Modules\ModuleAdminService;
use Bfm\Core\Modules\ModuleForms;
use Bfm\Core\Modules\ModuleKinds;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;

const LG_PASSWORD = 'Right-pass-m2p4a';
const LG_ID       = 'zqln';

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'accept', 'teach1', 'teach1b', 'teach1c', 'teach1d', 'pupil1', 'teach2', 'pupil2', 'teach3'], true))
	{
	echo "usage: m2-learn-quiz.php [accept|teach1|teach1b|teach1c|teach1d|pupil1|teach2|pupil2|teach3 <context file>]\n";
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
	echo '  FAIL  LG ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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

/** modules-src/learn/ copied to $dir with the id rewritten to zqln, as section LA copies it. */
$copyAs = static function (string $dir) use ($basePath): int
	{
	$src = $basePath . DIRECTORY_SEPARATOR . 'modules-src' . DIRECTORY_SEPARATOR . 'learn';
	$n   = 0;
	$it  = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));

	foreach ($it as $f)
		{
		$rel  = substr($f->getPathname(), strlen($src) + 1);
		$to   = $dir . DIRECTORY_SEPARATOR . $rel;
		$text = (string) file_get_contents($f->getPathname());

		if (preg_match('/\.(json|cbs|md)\z/', $rel) === 1)
			{
			$text = str_replace(['"learn"', 'learn.', 'learn_', '/learn/', 'help:learn/'], ['"' . LG_ID . '"', LG_ID . '.', LG_ID . '_', '/' . LG_ID . '/', 'help:' . LG_ID . '/'], $text);
			}

		if (!is_dir(dirname($to)))
			{
			mkdir(dirname($to), 0775, true);
			}

		file_put_contents($to, $text);
		$n++;
		}

	return $n;
	};

/** A container acting as $user in account $a, with the test's modules folder. */
$as = static function (int $a, int $user, string $mods) use ($services): Container
	{
	$c = $services();
	$c->value('modules.dir', $mods);
	$tenant = $c->get(TenantContext::class);
	$tenant->bind($a);
	$sessions  = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-learn-quiz');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

/** The Modules page's service, as section LA makes it. */
$admin = static fn (Container $c, int $a): ModuleAdminService => new ModuleAdminService(
	$c->get(ModuleRegistry::class), static fn (): \PDO => $c->get(\PDO::class), $c->get(TenantContext::class),
	$c->get(Permissions::class), $c->get(PermissionEngine::class), $c->get(SessionContext::class), $c->get(LoginThrottle::class),
	$c->get(CredentialStore::class), $c->get(ActivityLog::class), $c->get(Logger::class), $c->get(Platform::class), dirname(__DIR__),
	bfm_core_version(), static fn (): int => $a, null, null, static fn (string $id): array => $c->get(ModuleKinds::class)->inUse($id));

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods'], $ctx['owen']))
		{
		echo 'LG-' . $mode . " 0 1\n";
		exit(1);
		}

	$a    = (int) $ctx['account'];
	$mods = (string) $ctx['mods'];

	try
		{
		if ($mode === 'accept')
			{
			$done = null;
			$why  = '';

			try
				{
				$done = $admin($as($a, (int) $ctx['owen'], $mods), $a)->accept(LG_ID, LG_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts modules-src/learn (as ' . LG_ID . ') with its quiz, question and choice tables and pages',
				($done['id'] ?? '') === LG_ID, $why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods), $a)->switchOn(LG_ID) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';
			require_once $basePath . '/core/pages/home.php';
			require_once $basePath . '/core/pages/items.php';

			$user = (int) $ctx[['teach1' => 'tess', 'teach1b' => 'tess', 'teach1c' => 'tess', 'teach1d' => 'tess', 'teach2' => 'tess',
				'teach3' => 'tess', 'pupil1' => 'pia', 'pupil2' => 'pia'][$mode]];
			// One child is one stage: the site's sheet engine keeps the rows it read for the whole process (one request in a browser),
			// so a page is read again after a save only in the next stage.
			$c    = $as($a, $user, $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$fresh = static fn (): Deps => $deps;
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['course'];
			[$l1, $l2] = [(int) $ctx['l1'], (int) $ctx['l2']];

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-learn-quiz'];
			$req    = static function (string $method, string $path, array $post = [], int $project = 0) use ($app, $server, $P): Request
				{
				$p = $project ?: $P;

				return (new Request($method, '/projects/' . $p . '/' . LG_ID . '/' . $path, [], $post, ['REQUEST_METHOD' => $method] + $server,
					[], $app))->withRouteParams(['id' => (string) $p, 'module' => LG_ID, 'path' => $path]);
				};
			$hit = static function (callable $fn): array
				{
				try
					{
					$r = $fn();

					return ['status' => $r->status, 'body' => $r->body(), 'location' => (string) $r->header('Location'), 'thrown' => ''];
					}
				catch (NotFound)
					{
					return ['status' => 404, 'body' => '', 'location' => '', 'thrown' => '404'];
					}
				catch (Forbidden)
					{
					return ['status' => 403, 'body' => '', 'location' => '', 'thrown' => '403'];
					}
				catch (\Throwable $e)
					{
					return ['status' => 0, 'body' => '', 'location' => '', 'thrown' => get_class($e) . ': ' . $e->getMessage() . ' at '
						. basename($e->getFile()) . ':' . $e->getLine()];
					}
				};
			$get  = static fn (string $path, int $project = 0): array => $hit(static fn (): Response => module_page_project($req('GET', $path, [],
				$project), $fresh()));
			/** A form posted as the page draws it: $n is its place among every form on the page. */
			$send = static fn (string $path, string $action, int $n, array $fields = []): array => $hit(static fn (): Response
				=> module_post_project($req('POST', $path, [ModuleForms::ACTION_FIELD => $action, ModuleForms::OCCURRENCE_FIELD => (string) $n]
				+ $fields), $fresh()));
			$bin  = static fn (string $path, string $action, int $n): array => $send($path, $action, $n, [ModuleForms::CONFIRM_FIELD => '1']);
			$text = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' '
				. substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($r['body']))), 0, 700);
			$rows = static function (string $sql, array $p = []) use ($pdo): array
				{
				$s = $pdo->prepare($sql);
				$s->execute($p);

				return $s->fetchAll(\PDO::FETCH_ASSOC);
				};
			$live = static fn (string $table, string $where = '1', array $p = []): array => $rows('SELECT * FROM m_zqln_' . $table
				. ' WHERE account_id = ? AND deleted_at IS NULL AND ' . $where . ' ORDER BY id', array_merge([$a], $p));
			$binned = static function (string $table, int $id) use ($pdo): bool
				{
				$s = $pdo->prepare('SELECT deleted_at FROM m_zqln_' . $table . ' WHERE id = ?');
				$s->execute([$id]);
				$v = $s->fetchColumn();

				return $v !== null && $v !== false;
				};
			$base = '/projects/' . $P . '/' . LG_ID . '/';
			/** The new row's number when $r is "303 to <page>/<n>?done=saved" (`opens`), else 0. */
			$opened = static fn (array $r, string $page): int => $r['status'] === 303
				&& preg_match('~\A' . preg_quote($base . $page . '/', '~') . '(\d+)\?done=saved\z~', $r['location'], $m) === 1 ? (int) $m[1] : 0;
			$plain = static fn (array $r): string => html_entity_decode(trim((string) preg_replace('/\s+/', ' ', strip_tags($r['body']))),
				ENT_QUOTES | ENT_HTML5, 'UTF-8');

			if ($mode === 'teach1')
				{
				$r = $get('teach/lesson/' . $l1);
				$check('teach1: a lesson\'s Teach page without a quiz says so and draws "Add a quiz" first among its forms', $r['status'] === 200
					&& str_contains($plain($r), 'No quiz yet') && str_contains($r['body'], 'id="m-zqln-add_quiz-1"')
					&& str_contains($r['body'], 'id="m-zqln-change_lesson-2"') && str_contains($r['body'], 'id="m-zqln-remove_lesson-3"'), $text($r));

				$r = $send('teach/lesson/' . $l1, 'add_quiz', 1, ['f_title' => 'X']);
				$check('teach1: a quiz title of one character is refused: 422, nothing saved', $r['status'] === 422 && $live('quiz', 'course = ?',
					[$P]) === [], $text($r));

				$r = $send('teach/lesson/' . $l1, 'add_quiz', 1, ['f_title' => 'Counting check', 'f_lesson' => (string) $l2,
					'f_course' => (string) (int) $ctx['other']]);
				$z = $opened($r, 'teach/quiz');
				$q = $live('quiz', 'course = ?', [$P]);
				$check('teach1: "Add a quiz" saves and opens the new quiz\'s page (303 to teach/quiz/<n>?done=saved); its lesson and course come'
					. ' from the page, never the form', $z > 0 && count($q) === 1 && (int) $q[0]['id'] === $z && (int) $q[0]['lesson'] === $l1
					&& $q[0]['title'] === 'Counting check' && (int) $q[0]['added_by_id'] === (int) $ctx['tess'], $text($r) . ' ' . json_encode($q));

				file_put_contents((string) $argv[2], json_encode($ctx + ['z' => $z]));
				}
			elseif ($mode === 'teach1b')
				{
				$z = (int) $ctx['z'];
				$r = $get('teach/lesson/' . $l1);
				$check('teach1b: the lesson\'s Teach page now links its quiz and draws no "Add a quiz" (one quiz a lesson, P4-Q3 A)',
					$r['status'] === 200 && str_contains($r['body'], '<a href="../quiz/' . $z . '">Counting check</a>')
					&& !str_contains($r['body'], 'value="add_quiz"') && str_contains($r['body'], 'id="m-zqln-change_lesson-1"'), $text($r));
				$r = $send('teach/lesson/' . $l1, 'add_quiz', 1, ['f_title' => 'Second quiz']);
				$check('teach1b: a crafted second "Add a quiz" for that lesson is 404, still one quiz', $r['status'] === 404
					&& count($live('quiz', 'course = ?', [$P])) === 1, $text($r));

				$r = $get('teach');
				$check('teach1b: the Teach tab marks Counting "(quiz: Counting check)", linked, and not Shapes', $r['status'] === 200
					&& str_contains($r['body'], '<span class="quiz">(quiz: <a href="./teach/quiz/' . $z . '">Counting check</a>)</span>')
					&& substr_count($r['body'], 'class="quiz"') === 1, $text($r));

				$r = $get('teach/quiz/' . $z);
				$check('teach1b: the quiz\'s page: its title, its lesson linked, "No questions yet", and its three forms in order', $r['status'] === 200
					&& str_contains($r['body'], '<h2>Quiz: Counting check</h2>') && str_contains($r['body'], '<a href="../lesson/' . $l1 . '">Counting</a>')
					&& str_contains($plain($r), 'No questions yet') && str_contains($r['body'], 'id="m-zqln-add_question-1"')
					&& str_contains($r['body'], 'id="m-zqln-change_quiz-2"') && str_contains($r['body'], 'id="m-zqln-remove_quiz-3"'), $text($r));

				$r  = $send('teach/quiz/' . $z, 'add_question', 1, ['f_title' => 'How many fingers are on one hand?', 'f_position' => '1']);
				$q1 = $opened($r, 'teach/question');
				$check('teach1b: "Add a question" saves and opens the new question\'s page; its quiz from the page', $q1 > 0
					&& (int) ($live('question', 'id = ?', [$q1])[0]['quiz'] ?? 0) === $z, $text($r));
				$r  = $send('teach/quiz/' . $z, 'add_question', 1, ['f_title' => 'Which number comes after nine?', 'f_position' => '2']);
				$q2 = $opened($r, 'teach/question');
				$r  = $send('teach/quiz/' . $z, 'add_question', 1, ['f_title' => '', 'f_position' => '3']);
				$check('teach1b: a second question saves; one with no text is refused (422)', $q2 > 0 && $r['status'] === 422
					&& count($live('question', 'quiz = ?', [$z])) === 2, $text($r));
				$r = $send('teach/quiz/' . (int) $ctx['oz'], 'add_question', 1, ['f_title' => 'Sneaked in?', 'f_position' => '1']);
				$check('teach1b: adding a question to another course\'s quiz at this course\'s address is 404, nothing saved', $r['status'] === 404
					&& count($live('question', 'course = ?', [$P])) === 2 && $live('question', 'quiz = ?', [(int) $ctx['oz']]) === [], $text($r));

				$r = $get('teach/question/' . $q1);
				$check('teach1b: a question\'s page: its text, its quiz linked, "No choices yet", "Add a choice" first', $r['status'] === 200
					&& str_contains($r['body'], 'Question: How many fingers are on one hand?')
					&& str_contains($r['body'], '<a href="../quiz/' . $z . '">Counting check</a>') && str_contains($plain($r), 'No choices yet')
					&& str_contains($r['body'], 'id="m-zqln-add_choice-1"') && str_contains($r['body'], 'id="m-zqln-change_question-2"')
					&& str_contains($r['body'], 'id="m-zqln-remove_question-3"'), $text($r));

				$saved = 0;

				foreach ([['Five', true], ['Four', false], ['Six', false], ['Ten', false]] as [$t, $right])
					{
					$r = $send('teach/question/' . $q1, 'add_choice', 1, [ModuleForms::BESIDE_FIELD => (string) $q1, 'f_text' => $t]
						+ ($right ? ['f_correct' => '1'] : []));
					$saved += $r['status'] === 303 && $r['location'] === $base . 'teach/question/' . $q1 . '?done=saved' ? 1 : 0;
					}

				$ch = $live('choice', 'question = ?', [$q1]);
				$check('teach1b: four choices added on the question\'s page, each back to it (no `opens`); Five the only one right, all in this course',
					$saved === 4 && array_column($ch, 'text') === ['Five', 'Four', 'Six', 'Ten'] && array_map('intval', array_column($ch, 'correct'))
					=== [1, 0, 0, 0] && array_unique(array_map('intval', array_column($ch, 'course'))) === [$P], $saved . ' ' . json_encode($ch));
				$r = $send('teach/question/' . $q1, 'add_choice', 1, [ModuleForms::BESIDE_FIELD => (string) $q1, 'f_text' => '']);
				$check('teach1b: a choice with no text is refused: 422, still four', $r['status'] === 422 && count($live('choice', 'question = ?', [$q1]))
					=== 4, $text($r));
				$send('teach/question/' . $q2, 'add_choice', 1, [ModuleForms::BESIDE_FIELD => (string) $q2, 'f_text' => 'Eleven']);
				$send('teach/question/' . $q2, 'add_choice', 1, [ModuleForms::BESIDE_FIELD => (string) $q2, 'f_text' => 'Ten']);
				// Step 4c: the form sits beside its question, so a choice cannot be sent for another question from this page.
				$r = $send('teach/question/' . $q2, 'add_choice', 1, [ModuleForms::BESIDE_FIELD => (string) $q1, 'f_text' => 'Crossed']);
				$check('teach1b: a choice posted on one question\'s page for another question is 404, nothing saved (step 4c, `beside`)',
					$r['status'] === 404 && count($live('choice', 'question = ?', [$q1])) === 4 && count($live('choice', 'question = ?', [$q2])) === 2,
					$text($r));

				file_put_contents((string) $argv[2], json_encode($ctx + ['q1' => $q1, 'q2' => $q2, 'c4' => (int) ($ch[3]['id'] ?? 0)]));
				}
			elseif ($mode === 'teach1c')
				{
				[$z, $q1, $q2, $c4] = [(int) $ctx['z'], (int) $ctx['q1'], (int) $ctx['q2'], (int) $ctx['c4']];
				$r  = $get('teach/question/' . $q1);
				$check('teach1c: the question\'s page lists its four choices, "(right answer)" on Five only, each with a Change link', $r['status'] === 200
					&& substr_count($r['body'], '<li class="choice') === 4 && substr_count($r['body'], '(right answer)') === 1
					&& str_contains($r['body'], '<li class="choice right">Five <strong>(right answer)</strong>')
					&& str_contains($r['body'], '<a class="change" href="../choice/' . $c4 . '">Change</a>'), $text($r));

				$r = $get('teach/quiz/' . $z);
				$check('teach1c: the quiz\'s page lists both questions in order with their counts, "(4 choices, 1 right)" and "(2 choices, 0 right)"',
					$r['status'] === 200 && preg_match('~<a href="\.\./question/' . $q1 . '">How many fingers are on one hand\?</a> <span class="counts">\(4'
					. ' choices, 1 right\)</span>.*<a href="\.\./question/' . $q2 . '">Which number comes after nine\?</a> <span class="counts">\(2 choices,'
					. ' 0 right\)</span>~s', $r['body']) === 1, $text($r));

				$r = $get('teach/choice/' . $c4);
				$check('teach1c: a choice\'s page: its text, its question linked, its change form filled', $r['status'] === 200
					&& str_contains($r['body'], 'Choice: Ten') && str_contains($r['body'], '<a href="../question/' . $q1 . '">')
					&& str_contains($r['body'], 'value="change_choice"') && str_contains($r['body'], 'value="Ten"'), $text($r));
				$r = $send('teach/choice/' . $c4, 'change_choice', 1, ['f_text' => 'Three']);
				$check('teach1c: the choice changed on its own page, back to it; still not right', $r['status'] === 303
					&& $r['location'] === $base . 'teach/choice/' . $c4 . '?done=saved' && ($live('choice', 'id = ?', [$c4])[0]['text'] ?? '') === 'Three'
					&& (int) ($live('choice', 'id = ?', [$c4])[0]['correct'] ?? 1) === 0, $text($r));
				$r = $send('teach/question/' . $q2, 'change_question', 2, ['f_title' => 'What comes after nine?', 'f_position' => '2']);
				$check('teach1c: a question changed on its own page', $r['status'] === 303 && ($live('question', 'id = ?', [$q2])[0]['title'] ?? '')
					=== 'What comes after nine?', $text($r));
				$r = $send('teach/quiz/' . $z, 'change_quiz', 2, ['f_title' => 'Counting quiz']);
				$check('teach1c: the quiz renamed on its own page', $r['status'] === 303 && ($live('quiz', 'id = ?', [$z])[0]['title'] ?? '')
					=== 'Counting quiz', $text($r));

				$r = $get('teach/quiz/' . (int) $ctx['oz']);
				$check('teach1c: another course\'s quiz at this course\'s address is 404, though Tess teaches there', $r['status'] === 404, $text($r));
				$check('teach1c: ... and opens at its own course\'s address', $get('teach/quiz/' . (int) $ctx['oz'], (int) $ctx['other'])['status'] === 200);

				$r = $bin('teach/question/' . $q2, 'remove_question', 3);
				$check('teach1c: the second question put in the bin from its page (303 to the Teach tab)', $r['status'] === 303
					&& $r['location'] === $base . 'teach?done=removed' && $binned('question', $q2), $text($r));
				}
			elseif ($mode === 'teach1d')
				{
				$r = $get('teach/quiz/' . (int) $ctx['z']);
				$check('teach1d: the quiz\'s page lists only the first question now', $r['status'] === 200
					&& !str_contains($r['body'], 'after nine') && str_contains($r['body'], 'How many fingers'), $text($r));

				}
			elseif ($mode === 'pupil1')
				{
				[$z, $q1, $c4] = [(int) $ctx['z'], (int) $ctx['q1'], (int) $ctx['c4']];

				$r = $get('lesson/' . $l1);
				$check('pupil1: Counting, with a quiz, shows its text and "This lesson is finished by its quiz, Counting quiz.", no "I\'ve finished'
					. ' this lesson" (P4-Q3 A)', $r['status'] === 200 && str_contains($r['body'], 'Count to ten.')
					&& str_contains($plain($r), 'This lesson is finished by its quiz, Counting quiz.') && !str_contains($r['body'], 'value="finish"'),
					$text($r));
				$r = $send('lesson/' . $l1, 'finish', 1, ['f_finished' => '1']);
				$check('pupil1: a crafted "I\'ve finished this lesson" post for it is 404, nothing saved', $r['status'] === 404
					&& $live('done') === [], $text($r));
				$r = $get('lesson/' . $l2);
				$check('pupil1: Shapes, with no quiz, still has "I\'ve finished this lesson"', $r['status'] === 200
					&& str_contains($r['body'], 'value="finish"') && !str_contains($r['body'], 'finished by its quiz'), $text($r));

				$forbidden = true;

				foreach (['teach/quiz/' . $z, 'teach/question/' . $q1, 'teach/choice/' . $c4] as $path)
					{
					$forbidden = $forbidden && $get($path)['status'] === 403;
					}

				$check('pupil1: the quiz\'s, a question\'s and a choice\'s Teach pages are 403 for Pia', $forbidden);
				$r = $send('teach/question/' . $q1, 'add_choice', 1, [ModuleForms::BESIDE_FIELD => (string) $q1, 'f_text' => 'Seven', 'f_correct' => '1']);
				$check('pupil1: posting "Add a choice" anyway is 403, nothing saved', $r['status'] === 403
					&& count($live('choice', 'question = ?', [$q1])) === 4, $text($r));
				}
			elseif ($mode === 'teach2')
				{
				$z = (int) $ctx['z'];
				$r = $bin('teach/quiz/' . $z, 'remove_quiz', 3);
				$check('teach2: the quiz put in the bin from its page (303 to the Teach tab); its question and choices left as they were', $r['status']
					=== 303 && $r['location'] === $base . 'teach?done=removed' && $binned('quiz', $z) && !$binned('question', (int) $ctx['q1'])
					&& count($live('choice', 'question = ?', [(int) $ctx['q1']])) === 4, $text($r));
				$r = $get('teach/question/' . (int) $ctx['q1']);
				$check('teach2: its question\'s page is 404 while the quiz is in the bin (`names`)', $r['status'] === 404, $text($r));
				$r = $get('teach/lesson/' . $l1);
				$check('teach2: the lesson\'s Teach page says "No quiz yet" and draws "Add a quiz" again', $r['status'] === 200
					&& str_contains($plain($r), 'No quiz yet') && str_contains($r['body'], 'id="m-zqln-add_quiz-1"'), $text($r));

				$list = $fresh()->moduleBin()->list($P);
				$got  = [];

				foreach ($list[0]['rows'] ?? [] as $row)
					{
					$got[$row['table'] . ':' . $row['id']] = $row['title'];
					}

				ksort($got);
				// The question binned on its own names the quiz, so it is hidden with it (`names`), here too.
				$want = ['quiz:' . $z => 'Counting quiz'];
				$check('teach2: the course\'s Bin page lists the quiz by its title, and not the question binned before it (it names the quiz)',
					$got === $want, json_encode($list));
				}
			elseif ($mode === 'pupil2')
				{
				$r = $get('lesson/' . $l1);
				$check('pupil2: with its quiz in the bin, Counting has "I\'ve finished this lesson" again', $r['status'] === 200
					&& str_contains($r['body'], 'value="finish"') && !str_contains($r['body'], 'finished by its quiz'), $text($r));
				}
			else
				{
				$z       = (int) $ctx['z'];
				$restore = (new Request('POST', '/projects/' . $P . '/bin/' . LG_ID . '/quiz/' . $z . '/restore', [], [],
					['REQUEST_METHOD' => 'POST'] + $server, [], $app))->withRouteParams(['id' => (string) $P, 'module' => LG_ID,
					'table' => 'quiz', 'row' => (string) $z]);
				$r = $hit(static fn (): Response => module_row_restore($restore, $fresh()));
				$check('teach3: the quiz restored from the Bin page', $r['status'] === 303 && !$binned('quiz', $z), $text($r));
				$r = $get('teach/lesson/' . $l1);
				$check('teach3: the lesson\'s Teach page links the quiz again, no "Add a quiz"', $r['status'] === 200
					&& str_contains($r['body'], '<a href="../quiz/' . $z . '">Counting quiz</a>') && !str_contains($r['body'], 'value="add_quiz"'),
					$text($r));
				$r = $get('teach/quiz/' . $z);
				$check('teach3: the quiz\'s page lists its question with its four choices again', $r['status'] === 200
					&& str_contains($r['body'], '(4 choices, 1 right)'), $text($r));
				$list = $fresh()->moduleBin()->list($P);
				$check('teach3: the question binned on its own is listed on the Bin page again', in_array('question:' . (int) $ctx['q2'],
					array_map(static fn (array $row): string => $row['table'] . ':' . $row['id'], $list[0]['rows'] ?? []), true), json_encode($list));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'LG-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-lg-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\ALG-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-learn-quiz.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqln\\_%'")
		->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id = 'zqln'");
		}

	$pdo->exec("DELETE FROM modules WHERE id = 'zqln'");
	$pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'zqln%'");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqln.%'");
	$pdo->exec("UPDATE projects SET kind = NULL WHERE kind LIKE 'zqln\\_%'");
	};

try
	{
	$clear();
	$copyAs($mods . DIRECTORY_SEPARATOR . LG_ID);

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Learning quiz', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(LG_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@lg.local', 'Owen Owner', true);
	$tess = $person('tess@lg.local', 'Tess Teacher', false);
	$pia  = $person('pia@lg.local', 'Pia Pupil', false);
	$cara = $person('cara@lg.local', 'Cara Classmate', false);
	$ctx  = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'tess' => $tess, 'pia' => $pia, 'cara' => $cara];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('the copy of modules-src/learn was not accepted and switched on, so its pages cannot be tried');
		}

	$course = $ins('INSERT INTO projects (account_id, parent_id, name, description, kind, created_by_id, created_at)'
		. ' VALUES (?, NULL, ?, ?, ?, ?, NOW())', [$a, 'Arithmetic', '', LG_ID . '_course', $owen]);

	foreach ([[$owen, 'lead'], [$tess, 'lead'], [$pia, 'contributor'], [$cara, 'contributor']] as [$u, $role])
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $course, $u, $keys[$role]]);
		}

	// The grants the module suggests (module.json `roles`), as "Add suggested roles" would add them.
	foreach (['lead' => ['teach', 'see_all'], 'full' => ['take', 'teach', 'see_all'], 'contributor' => ['take']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], LG_ID . '.' . $perm]);
			}
		}

	$other = $ins('INSERT INTO projects (account_id, parent_id, name, description, kind, created_by_id, created_at)'
		. ' VALUES (?, NULL, ?, ?, ?, ?, NOW())', [$a, 'Spelling', '', LG_ID . '_course', $owen]);
	$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
		. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $other, $tess, $keys['lead']]);

	$unit   = static fn (string $title, int $pos): int => $ins('INSERT INTO m_zqln_unit (account_id, title, position, course, added_by_id,'
		. ' created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())', [$a, $title, $pos, $course, $tess]);
	$lesson = static fn (int $u, string $title, string $body, int $pos, ?int $after): int => $ins('INSERT INTO m_zqln_lesson (account_id,'
		. ' title, body, position, unit, opens_after, course, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
		[$a, $title, $body, $pos, $u, $after, $course, $tess]);
	$u1 = $unit('Numbers', 1);
	$l1 = $lesson($u1, 'Counting', 'Count to ten.', 1, null);
	$l2 = $lesson($u1, 'Shapes', 'Squares and circles.', 2, null);

	// Another course's quiz, made as add_quiz makes one: its pages answer 404 at this course's address.
	$ou = $ins('INSERT INTO m_zqln_unit (account_id, title, position, course, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, 1, ?, ?, NOW(), NOW())', [$a, 'Letters', $other, $tess]);
	$ol = $ins('INSERT INTO m_zqln_lesson (account_id, title, body, position, unit, opens_after, course, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, ?, 1, ?, NULL, ?, ?, NOW(), NOW())', [$a, 'Vowels', 'A, e, i, o, u.', $ou, $other, $tess]);
	$oz = $ins('INSERT INTO m_zqln_quiz (account_id, lesson, title, course, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, ?, ?, ?, NOW(), NOW())', [$a, $ol, 'Vowel check', $other, $tess]);

	$ctx += ['course' => $course, 'other' => $other, 'u1' => $u1, 'l1' => $l1, 'l2' => $l2, 'oz' => $oz];

	foreach (['teach1', 'teach1b', 'teach1c', 'teach1d', 'pupil1', 'teach2', 'pupil2', 'teach3'] as $who)
		{
		$child($who, $ctx);

		// teach1 to teach1c write the numbers of the rows they made back into their context files.
		$back = json_decode((string) @file_get_contents($tmp . DIRECTORY_SEPARATOR . 'context-' . $who . '.json'), true);
		$ctx  = is_array($back) ? $back + $ctx : $ctx;
		}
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
			bfm_selftest_purge($pdo, (int) $a);
			$pdo->prepare('DELETE FROM accounts WHERE id = ?')->execute([(int) $a]);
			}
		}
	catch (\Throwable $e)
		{
		$check('cleaned up', false, get_class($e) . ': ' . $e->getMessage());
		}

	$rmTree($tmp);
	$check('nothing left: no zqln table, module row, project of its kind or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqln\\_%'") === 0 && (int) $one("SELECT COUNT(*) FROM modules WHERE id = 'zqln'") === 0
		&& (int) $one("SELECT COUNT(*) FROM projects WHERE kind LIKE 'zqln\\_%'") === 0 && !is_dir($tmp));
	}

echo 'LG ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
