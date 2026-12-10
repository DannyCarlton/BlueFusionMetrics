<?php
declare(strict_types=1);

/**
 * M2 self-test, section LI (M2 Part 4 step 4c, P4-Q4 A): the checked quiz,
 * one question at a time, on quiz/<sitting>, the real files in
 * modules-src/learn/ uploaded under the throwaway id zqln. Check names start
 * LI.
 *
 *   accept   (child) the copy accepted and switched on
 *   soon     (child, Pia, a sitting not yet as old as the minimum) both
 *            right, Finish refused "Too soon", not finished (run first: once
 *            the other sitting finishes the lesson, this one is closed)
 *   take     (child, Pia, a sitting started an hour ago) the page draws this
 *            quiz's questions only, each a card with its answer form beside
 *            it, step, post and check configured, the Finish form held for
 *            the end; Finish first: 422, "2 steps still need a right
 *            answer."; a choice of another question: 422; a wrong answer
 *            saved (her sitting, the question beside, the choice); a crafted
 *            answer beside another quiz's question: 404; both right (one by
 *            the background post); Finish: 303, the sitting finished, one
 *            line; and in the same request, before any sweep, the lesson's
 *            finished mark (P4-Q2 A, 4c-Q1 A, engine 1.8.0: the reaction
 *            `mark_done`, `with lesson = $event.row.lesson`): one `done` row,
 *            hers, for the sitting's lesson, its line the module's automatic
 *            work for her
 *   next     (child, Pia) the next lesson, which opens after this one, is
 *            open: its text drawn, no "Opens after"; this lesson says "You
 *            have finished this lesson."
 *   after    (child, Pia) the finished sitting's page: "This quiz is
 *            finished.", no form; a crafted answer and Finish: 404
 *   cara     (child, Cara) Pia's sitting is 404 to her, and so is an answer
 *            posted to it
 *   teach    (child, Tess, "see all") Pia's open sitting: "Started, not
 *            finished yet.", no form
 *   marked   (child, Pia, the lesson marked finished by her finished quiz)
 *            the open sitting is closed: no question, no Finish; crafted
 *            ones 404 (P4-Q4 A)
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "LI <passed> <failed>". Everything is removed at the end, and anything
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

const LI_PASSWORD = 'Right-pass-m2p4c';
const LI_ID       = 'zqln';

$stages = ['accept', 'soon', 'take', 'next', 'after', 'cara', 'teach', 'marked'];
$mode   = (string) ($argv[1] ?? 'main');

if ($mode !== 'main' && !in_array($mode, $stages, true))
	{
	echo 'usage: m2-learn-quiz-take.php [' . implode('|', $stages) . " <context file>]\n";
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
	echo '  FAIL  LI ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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
			$text = str_replace(['"learn"', 'learn.', 'learn_', '/learn/', 'help:learn/'], ['"' . LI_ID . '"', LI_ID . '.', LI_ID . '_', '/' . LI_ID . '/', 'help:' . LI_ID . '/'], $text);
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

$as = static function (int $a, int $user, string $mods) use ($services): Container
	{
	$c = $services();
	$c->value('modules.dir', $mods);
	$tenant = $c->get(TenantContext::class);
	$tenant->bind($a);
	$sessions  = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-learn-quiz-take');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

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
		echo 'LI-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owen'], $mods), $a)->accept(LI_ID, LI_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts modules-src/learn (as ' . LI_ID . ') with the quiz page, its answers and Finish',
				($done['id'] ?? '') === LI_ID, $why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods), $a)->switchOn(LI_ID) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';

			$user = (int) $ctx[['take' => 'pia', 'next' => 'pia', 'after' => 'pia', 'soon' => 'pia', 'cara' => 'cara', 'teach' => 'tess',
				'marked' => 'pia'][$mode]];
			// One child is one stage: the site's sheet engine keeps the rows it read for the whole process.
			$c    = $as($a, $user, $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['course'];

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-learn-quiz-take'];
			$req    = static function (string $method, string $path, array $post = [], bool $asJson = false) use ($app, $server, $P): Request
				{
				return (new Request($method, '/projects/' . $P . '/' . LI_ID . '/' . $path, [], $post, ['REQUEST_METHOD' => $method]
					+ ($asJson ? ['HTTP_ACCEPT' => 'application/json'] : []) + $server, [], $app))
					->withRouteParams(['id' => (string) $P, 'module' => LI_ID, 'path' => $path]);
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
			$get   = static fn (string $path): array => $hit(static fn (): Response => module_page_project($req('GET', $path), $deps));
			$send  = static fn (string $path, array $fields, bool $asJson = false): array => $hit(static fn (): Response
				=> module_post_project($req('POST', $path, $fields, $asJson), $deps));
			$plain = static fn (array $r): string => html_entity_decode(trim((string) preg_replace('/\s+/', ' ', strip_tags($r['body']))),
				ENT_QUOTES | ENT_HTML5, 'UTF-8');
			$text  = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' ' . substr($plain($r), 0, 700);

			/** Each form the page drew: its hidden fields. */
			$forms = static function (string $html, string $action): array
				{
				$out = [];
				preg_match_all('~<form\b[^>]*>.*?</form>~s', $html, $m);

				foreach ($m[0] as $form)
					{
					preg_match_all('~<input\b(?=[^>]*\btype="hidden")[^>]*>~', $form, $hidden);
					$fields = [];

					foreach ($hidden[0] as $tag)
						{
						if (preg_match('~\bname="([^"]*)"~', $tag, $n) === 1 && preg_match('~\bvalue="([^"]*)"~', $tag, $v) === 1)
							{
							$fields[$n[1]] = html_entity_decode($v[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
							}
						}

					if (($fields[ModuleForms::ACTION_FIELD] ?? '') === $action)
						{
						$out[] = $fields;
						}
					}

				return $out;
				};
			$crafted = static fn (string $action, int $question = 0): array => [ModuleForms::ACTION_FIELD => $action,
				ModuleForms::OCCURRENCE_FIELD => '1'] + ($question > 0 ? [ModuleForms::BESIDE_FIELD => (string) $question] : []);
			$rows = static function (string $sql, array $p = []) use ($pdo): array
				{
				$s = $pdo->prepare($sql);
				$s->execute($p);

				return $s->fetchAll(\PDO::FETCH_ASSOC);
				};
			$answers  = static fn (int $sitting): array => $rows('SELECT question, choice, sitting, person_id FROM m_zqln_answer'
				. ' WHERE account_id = ? AND sitting = ? ORDER BY id', [$a, $sitting]);
			$finished = static fn (int $sitting): int => (int) ($rows('SELECT finished FROM m_zqln_sitting WHERE account_id = ? AND id = ?',
				[$a, $sitting])[0]['finished'] ?? -1);
			[$s1, $s2, $q1, $q2, $q3] = [(int) $ctx['s1'], (int) $ctx['s2'], (int) $ctx['q1'], (int) $ctx['q2'], (int) $ctx['q3']];
			$c1 = (array) $ctx['c1'];
			$c2 = (array) $ctx['c2'];
			$pia = (int) $ctx['pia'];

			if ($mode === 'take')
				{
				$r    = $get('quiz/' . $s1);
				$pick = $forms($r['body'], 'answer_quiz');
				$beside = array_map(static fn (array $f): int => (int) ($f[ModuleForms::BESIDE_FIELD] ?? 0), $pick);
				$check('the page draws this quiz\'s two questions only, each a card with its answer form beside it, in position order', $r['status'] === 200
					&& substr_count($r['body'], 'class="card"') === 2 && $beside === [$q1, $q2] && str_contains($plain($r), 'First question?')
					&& !str_contains($plain($r), 'Other quiz question?'), $text($r) . ' ' . json_encode($beside));
				$check('... with step, post and check set up for the script, and the Finish form held for the end', str_contains($r['body'],
					'data-bfm-behaviors') && preg_match('~<div class="finish">.*value="finish_quiz".*</div>~s', $r['body']) === 1
					&& count($forms($r['body'], 'finish_quiz')) === 1, $text($r));
				$check('... and no right choice named anywhere in it (the choices\' texts say nothing; no `correct` in the markup)',
					!str_contains($r['body'], 'correct') && !str_contains($r['body'], 'One right') && str_contains($plain($r), 'One A'), $text($r));

				$finishFields = $forms($r['body'], 'finish_quiz')[0] ?? [];
				$r = $send('quiz/' . $s1, $finishFields + ['f_finished' => '1']);
				$check('Finish before any answer: 422, "2 steps still need a right answer.", not finished', $r['status'] === 422
					&& str_contains($plain($r), '2 steps still need a right answer.') && $finished($s1) === 0, $text($r));

				$r = $send('quiz/' . $s1, $pick[0] + ['f_choice' => (string) $c2['right']]);
				$check('an answer to the first question with a choice of the second: 422 (`matching`), nothing saved', $r['status'] === 422
					&& $answers($s1) === [], $text($r));

				$r   = $send('quiz/' . $s1, $pick[0] + ['f_choice' => (string) $c1['wrong']]);
				$got = $answers($s1);
				$check('a wrong answer is saved: her sitting (from the page), the question beside, the choice, hers', $r['status'] === 303
					&& count($got) === 1 && (int) $got[0]['sitting'] === $s1 && (int) $got[0]['question'] === $q1
					&& (int) $got[0]['choice'] === (int) $c1['wrong'] && (int) $got[0]['person_id'] === $pia, $text($r) . ' ' . json_encode($got));

				$r = $send('quiz/' . $s1, $crafted('answer_quiz', $q3) + ['f_choice' => (string) $ctx['c3']]);
				$check('a crafted answer beside another quiz\'s question: 404, nothing saved', $r['status'] === 404 && count($answers($s1)) === 1,
					$text($r));

				$r = $send('quiz/' . $s1, $forms($get('quiz/' . $s1)['body'], 'finish_quiz')[0] + ['f_finished' => '1']);
				$check('Finish with the first answered wrong: 422, "2 steps still need a right answer."', $r['status'] === 422
					&& str_contains($plain($r), '2 steps still need a right answer.'), $text($r));

				$r1 = $send('quiz/' . $s1, $pick[0] + ['f_choice' => (string) $c1['right']]);
				$r2 = $send('quiz/' . $s1, $pick[1] + ['f_choice' => (string) $c2['right']], true);
				$check('both right, the second by the background post (a JSON answer {ok: true})', $r1['status'] === 303 && $r2['status'] === 200
					&& (json_decode($r2['body'], true)['ok'] ?? null) === true && count($answers($s1)) === 3, $text($r1) . ' | ' . $r2['body']);

				$from = (int) ($rows('SELECT COALESCE(MAX(id), 0) AS m FROM activity_log WHERE account_id = ?', [$a])[0]['m'] ?? 0);
				$r    = $send('quiz/' . $s1, $finishFields + ['f_finished' => '1']);
				$fin  = $rows("SELECT id FROM activity_log WHERE account_id = ? AND id > ? AND action = 'zqln.quiz.finished'", [$a, $from]);
				$check('Finish: 303, the sitting finished, one line "finished a quiz"', $r['status'] === 303 && $finished($s1) === 1 && count($fin) === 1,
					$text($r) . ' ' . json_encode($fin));

				// P4-Q2 A, 4c-Q1 A (engine 1.8.0): the reaction to the finished quiz, in the same request.
				$done = $rows('SELECT lesson, pupil, course, person_id FROM m_zqln_done WHERE account_id = ? ORDER BY id', [$a]);
				$mark = $rows("SELECT id, actor_label, actor_user_id, for_user_id FROM activity_log WHERE account_id = ? AND id > ?"
					. " AND action = 'zqln.lesson.finished'", [$a, $from]);
				$check('in the same request, before any sweep, the lesson is marked finished: one `done` row, hers, for the sitting\'s lesson'
					. ' (`with lesson = $event.row.lesson`), her course', count($done) === 1 && (int) $done[0]['lesson'] === (int) $ctx['l1']
					&& (int) $done[0]['pupil'] === $pia && (int) $done[0]['person_id'] === $pia && (int) $done[0]['course'] === $P,
					json_encode($done));
				$check('... its line "finished a lesson" the module\'s automatic work for her, after the quiz\'s line', count($mark) === 1
					&& $mark[0]['actor_label'] === 'module ' . LI_ID && ((int) $mark[0]['for_user_id'] === $pia || (int) $mark[0]['actor_user_id'] === $pia)
					&& $fin !== [] && (int) $mark[0]['id'] > (int) $fin[0]['id'], json_encode([$fin, $mark]));
				// The drawn forms' fields, for the later stages' posts (a page no longer drawing them answers 404).
				file_put_contents((string) $argv[2], json_encode($ctx + ['finishFields' => $finishFields, 'answerFields' => $pick[0] ?? []]));
				}
			elseif ($mode === 'next')
				{
				$r = $get('lesson/' . (int) $ctx['l2']);
				$check('the next lesson, which opens after the quiz\'s lesson, is open: its text drawn, no "Opens after"', $r['status'] === 200
					&& str_contains($plain($r), 'Text of Shapes.') && !str_contains($plain($r), 'Opens after'), $text($r));
				$r = $get('lesson/' . (int) $ctx['l1']);
				$check('... and the quiz\'s lesson says "You have finished this lesson."', $r['status'] === 200
					&& str_contains($plain($r), 'You have finished this lesson.'), $text($r));
				}
			elseif ($mode === 'after')
				{
				$r = $get('quiz/' . $s1);
				$check('the finished sitting\'s page: "This quiz is finished.", no question and no form', $r['status'] === 200
					&& str_contains($plain($r), 'This quiz is finished.') && !str_contains($r['body'], 'class="card"')
					&& $forms($r['body'], 'answer_quiz') === [] && $forms($r['body'], 'finish_quiz') === [], $text($r));
				$n = count($answers($s1));
				$r = $send('quiz/' . $s1, (array) $ctx['answerFields'] + ['f_choice' => (string) $c1['right']]);
				$check('an answer posted to a finished sitting: 404, nothing saved', $r['status'] === 404 && count($answers($s1)) === $n, $text($r));
				$r = $send('quiz/' . $s1, (array) $ctx['finishFields'] + ['f_finished' => '1']);
				$check('a crafted Finish again: 404', $r['status'] === 404, $text($r));
				}
			elseif ($mode === 'soon')
				{
				$r    = $get('quiz/' . $s2);
				$pick = $forms($r['body'], 'answer_quiz');
				$send('quiz/' . $s2, ($pick[0] ?? []) + ['f_choice' => (string) $c1['right']]);
				$send('quiz/' . $s2, ($pick[1] ?? []) + ['f_choice' => (string) $c2['right']]);
				$r = $send('quiz/' . $s2, ($forms($get('quiz/' . $s2)['body'], 'finish_quiz')[0] ?? []) + ['f_finished' => '1']);
				$check('both right, but sooner than the minimum: Finish refused (422, "Too soon"), not finished', count($answers($s2)) === 2
					&& $r['status'] === 422 && str_contains($plain($r), 'Too soon') && $finished($s2) === 0, $text($r));
				}
			elseif ($mode === 'cara')
				{
				$check('a classmate\'s sitting is 404 to her', $get('quiz/' . $s1)['status'] === 404 && $get('quiz/' . $s2)['status'] === 404);
				$n = count($answers($s2));
				$r = $send('quiz/' . $s2, (array) $ctx['answerFields'] + ['f_choice' => (string) $c1['wrong']]);
				$check('... and so is an answer posted to it, nothing saved', $r['status'] === 404 && count($answers($s2)) === $n, $text($r));
				}
			elseif ($mode === 'teach')
				{
				$r = $get('quiz/' . $s2);
				$check('a "see all" holder opens Pia\'s open sitting: "Started, not finished yet.", no question, no form', $r['status'] === 200
					&& str_contains($plain($r), 'Started, not finished yet.') && !str_contains($r['body'], 'class="card"')
					&& $forms($r['body'], 'answer_quiz') === [] && $forms($r['body'], 'finish_quiz') === [], $text($r));
				}
			else
				{
				$r = $get('quiz/' . $s2);
				$check('once the lesson has a finished mark, her open sitting is closed: no question, no Finish (P4-Q4 A)', $r['status'] === 200
					&& str_contains($plain($r), 'this quiz is closed') && $forms($r['body'], 'answer_quiz') === []
					&& $forms($r['body'], 'finish_quiz') === [], $text($r));
				$n = count($answers($s2));
				$r = $send('quiz/' . $s2, (array) $ctx['finishFields'] + ['f_finished' => '1']);
				$check('a crafted Finish: 404, not finished', $r['status'] === 404 && $finished($s2) === 0, $text($r));
				$r = $send('quiz/' . $s2, (array) $ctx['answerFields'] + ['f_choice' => (string) $c1['wrong']]);
				$check('a crafted answer: 404, nothing saved', $r['status'] === 404 && count($answers($s2)) === $n, $text($r));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'LI-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-li-' . bin2hex(random_bytes(4));
$mods = $tmp . DIRECTORY_SEPARATOR . 'modules';
mkdir($mods, 0775, true);

$child = static function (string $which, array $context) use ($tmp, $json, $check, &$pass, &$fail): bool
	{
	$file = $tmp . DIRECTORY_SEPARATOR . 'context-' . $which . '.json';
	file_put_contents($file, $json($context));

	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg(__FILE__) . ' ' . $which . ' ' . escapeshellarg($file) . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\ALI-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-learn-quiz-take.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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
	$copyAs($mods . DIRECTORY_SEPARATOR . LI_ID);

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Learning quiz', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(LI_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@li.local', 'Owen Owner', true);
	$tess = $person('tess@li.local', 'Tess Teacher', false);
	$pia  = $person('pia@li.local', 'Pia Pupil', false);
	$cara = $person('cara@li.local', 'Cara Classmate', false);
	$ctx  = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'tess' => $tess, 'pia' => $pia, 'cara' => $cara];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('the copy of modules-src/learn was not accepted and switched on, so its quiz page cannot be tried');
		}

	$course = $ins('INSERT INTO projects (account_id, parent_id, name, description, kind, created_by_id, created_at)'
		. ' VALUES (?, NULL, ?, ?, ?, ?, NOW())', [$a, 'Arithmetic', '', LI_ID . '_course', $owen]);

	foreach ([[$owen, 'lead'], [$tess, 'lead'], [$pia, 'contributor'], [$cara, 'contributor']] as [$u, $role])
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $course, $u, $keys[$role]]);
		}

	foreach (['lead' => ['teach', 'see_all'], 'full' => ['take', 'teach', 'see_all'], 'contributor' => ['take']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], LI_ID . '.' . $perm]);
			}
		}

	$u1 = $ins('INSERT INTO m_zqln_unit (account_id, title, position, course, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, 1, ?, ?, NOW(), NOW())', [$a, 'Numbers', $course, $tess]);
	$lesson = static fn (string $title, int $pos): int => $ins('INSERT INTO m_zqln_lesson (account_id, title, body, position, unit, opens_after,'
		. ' course, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, NULL, ?, ?, NOW(), NOW())',
		[$a, $title, 'Text of ' . $title . '.', $pos, $u1, $course, $tess]);
	$quiz = static fn (int $l, string $title): int => $ins('INSERT INTO m_zqln_quiz (account_id, lesson, title, course, added_by_id,'
		. ' created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())', [$a, $l, $title, $course, $tess]);
	$question = static fn (int $z, string $title, int $pos): int => $ins('INSERT INTO m_zqln_question (account_id, quiz, title, position,'
		. ' course, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, NOW() - INTERVAL 2 DAY, NOW())', [$a, $z, $title, $pos, $course, $tess]);
	$choices = static function (int $qid, string $stem) use ($ins, $a, $course, $tess): array
		{
		$ids = [];

		foreach (['right' => [1, 'A'], 'wrong' => [0, 'B'], 'w2' => [0, 'C'], 'w3' => [0, 'D']] as $k => [$right, $letter])
			{
			$ids[$k] = $ins('INSERT INTO m_zqln_choice (account_id, question, text, correct, course, added_by_id, created_at, updated_at)'
				. ' VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())', [$a, $qid, $stem . ' ' . $letter, $right, $course, $tess]);
			}

		return $ids;
		};
	$l1 = $lesson('Counting', 1);
	$l2 = $lesson('Shapes', 2);
	// Shapes opens after Counting, so the quiz's finished mark opens it.
	$q('UPDATE m_zqln_lesson SET opens_after = ? WHERE account_id = ? AND id = ?', [$l1, $a, $l2]);
	$z1 = $quiz($l1, 'Counting check');
	$z2 = $quiz($l2, 'Shapes check');
	// Positions: the second question is made first, so the page's order is by position, not by number.
	$q2 = $question($z1, 'Second question?', 2);
	$q1 = $question($z1, 'First question?', 1);
	$q3 = $question($z2, 'Other quiz question?', 1);
	$c1 = $choices($q1, 'One');
	$c2 = $choices($q2, 'Two');
	$c3 = $choices($q3, 'Three');

	// Sittings made as Start makes them: s1 an hour ago (past the minimum), s2 "an hour from now" (never past it in this run).
	$sitting = static fn (string $when): int => $ins('INSERT INTO m_zqln_sitting (account_id, person_id, quiz, lesson, pupil, course,'
		. ' finished, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, 0, ?, ' . $when . ', UTC_TIMESTAMP())',
		[$a, $pia, $z1, $l1, $pia, $course, $pia]);
	$s1 = $sitting('UTC_TIMESTAMP() - INTERVAL 1 HOUR');
	$s2 = $sitting('UTC_TIMESTAMP() + INTERVAL 1 HOUR');

	$ctx += ['course' => $course, 'l1' => $l1, 'l2' => $l2, 's1' => $s1, 's2' => $s2, 'q1' => $q1, 'q2' => $q2, 'q3' => $q3, 'c1' => $c1, 'c2' => $c2,
		'c3' => $c3['right']];

	// The lesson is marked finished by the reaction to take's Finish (P4-Q2 A, 4c-Q1 A); marked checks what that closes.
	foreach (['soon', 'take', 'next', 'after', 'cara', 'teach', 'marked'] as $who)
		{
		$child($who, $ctx);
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

echo 'LI ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
