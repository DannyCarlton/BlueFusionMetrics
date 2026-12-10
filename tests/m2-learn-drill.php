<?php
declare(strict_types=1);

/**
 * M2 self-test, section LJ (M2 Part 4 step 4d, P4-Q1 A, P4-Q4 A): practice
 * with the answers hidden, on drill/<practice>, the real files in
 * modules-src/learn/ uploaded under the throwaway id zqln. Check names start
 * LJ.
 *
 *   accept   (child) the copy accepted and switched on
 *   take     (child, Pia, practice d1) the page draws this quiz's questions
 *            only, each a card with its answer shown in the markup, the
 *            "Show the answer" control and the yes/no answer form beside it;
 *            reveal, step, requeue and post set up; Finish held for the end.
 *            Finish first: 422, "2 steps still need a right answer."; "no"
 *            saved (her practice, the question beside, marked self-reported);
 *            a value not offered: 422; a crafted answer beside another quiz's
 *            question: 404; Finish with only a "no": 422; both "yes" (one by
 *            the background post); Finish: 303, finished, self-reported, one
 *            line, and no finished-lesson row
 *   after    (child, Pia) the finished practice's page says so, no form; a
 *            crafted answer and Finish: 404
 *   lesson   (child, Pia) the lesson's page: "finished a practice of this
 *            quiz (self-reported)", not "You have finished this lesson", the
 *            quiz's Start still drawn; the next lesson still locked
 *   cara     (child, Cara) Pia's practice is 404 to her, and so is an answer
 *            posted to it
 *   teach    (child, Tess, "see all") Pia's open practice d2: "Started, not
 *            finished yet.", no form
 *   marked   (child, Pia, the lesson now marked finished) practice d2 is
 *            still open: answered and finished, and no second finished-lesson
 *            row
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "LJ <passed> <failed>". Everything is removed at the end, and anything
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

const LJ_PASSWORD = 'Right-pass-m2p4d';
const LJ_ID       = 'zqln';

$stages = ['accept', 'take', 'after', 'lesson', 'cara', 'teach', 'marked'];
$mode   = (string) ($argv[1] ?? 'main');

if ($mode !== 'main' && !in_array($mode, $stages, true))
	{
	echo 'usage: m2-learn-drill.php [' . implode('|', $stages) . " <context file>]\n";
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
	echo '  FAIL  LJ ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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
			$text = str_replace(['"learn"', 'learn.', 'learn_', '/learn/', 'help:learn/'], ['"' . LJ_ID . '"', LJ_ID . '.', LJ_ID . '_', '/' . LJ_ID . '/', 'help:' . LJ_ID . '/'], $text);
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
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-learn-drill');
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
		echo 'LJ-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owen'], $mods), $a)->accept(LJ_ID, LJ_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts modules-src/learn (as ' . LJ_ID . ') with the practice page, its answers and Finish',
				($done['id'] ?? '') === LJ_ID, $why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods), $a)->switchOn(LJ_ID) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';

			$user = (int) $ctx[['take' => 'pia', 'after' => 'pia', 'lesson' => 'pia', 'cara' => 'cara', 'teach' => 'tess', 'marked' => 'pia'][$mode]];
			// One child is one stage: the site's sheet engine keeps the rows it read for the whole process.
			$c    = $as($a, $user, $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['course'];

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-learn-drill'];
			$req    = static function (string $method, string $path, array $post = [], bool $asJson = false) use ($app, $server, $P): Request
				{
				return (new Request($method, '/projects/' . $P . '/' . LJ_ID . '/' . $path, [], $post, ['REQUEST_METHOD' => $method]
					+ ($asJson ? ['HTTP_ACCEPT' => 'application/json'] : []) + $server, [], $app))
					->withRouteParams(['id' => (string) $P, 'module' => LJ_ID, 'path' => $path]);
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

			/** Each form the page drew for $action: its hidden fields. */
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
						$out[] = $fields + ['_html' => $form];
						}
					}

				return $out;
				};
			$fieldsOf = static function (array $form): array
				{
				unset($form['_html']);

				return $form;
				};
			$crafted = static fn (string $action, int $question = 0): array => [ModuleForms::ACTION_FIELD => $action,
				ModuleForms::OCCURRENCE_FIELD => '1'] + ($question > 0 ? [ModuleForms::BESIDE_FIELD => (string) $question] : []);
			$rows = static function (string $sql, array $p = []) use ($pdo): array
				{
				$s = $pdo->prepare($sql);
				$s->execute($p);

				return $s->fetchAll(\PDO::FETCH_ASSOC);
				};
			$answers  = static fn (int $drill): array => $rows('SELECT question, knew, drill, person_id, self_reported FROM m_zqln_drill_answer'
				. ' WHERE account_id = ? AND drill = ? ORDER BY id', [$a, $drill]);
			$drillRow = static fn (int $drill): array => $rows('SELECT finished, self_reported FROM m_zqln_drill WHERE account_id = ? AND id = ?',
				[$a, $drill])[0] ?? ['finished' => -1, 'self_reported' => -1];
			$doneRows = static fn (): int => count($rows('SELECT id FROM m_zqln_done WHERE account_id = ? AND pupil = ?', [$a, (int) $ctx['pia']]));
			[$d1, $d2, $q1, $q2, $q3, $l1, $l2] = [(int) $ctx['d1'], (int) $ctx['d2'], (int) $ctx['q1'], (int) $ctx['q2'], (int) $ctx['q3'],
				(int) $ctx['l1'], (int) $ctx['l2']];
			$pia = (int) $ctx['pia'];

			if ($mode === 'take')
				{
				$r      = $get('drill/' . $d1);
				$pick   = $forms($r['body'], 'answer_drill');
				$beside = array_map(static fn (array $f): int => (int) ($f[ModuleForms::BESIDE_FIELD] ?? 0), $pick);
				$check('the page draws this quiz\'s two questions only, each a card with its answer form beside it, in position order',
					$r['status'] === 200 && substr_count($r['body'], 'class="card"') === 2 && $beside === [$q1, $q2]
					&& str_contains($plain($r), 'First question?') && !str_contains($plain($r), 'Other quiz question?'), $text($r) . ' ' . json_encode($beside));
				$check('... each card holding its right answer (held back by reveal) and the "Show the answer" control',
					substr_count($r['body'], 'class="answer"') === 2 && str_contains($r['body'], '<p class="answer">One A</p>')
					&& str_contains($r['body'], '<p class="answer">Two A</p>') && substr_count($r['body'], 'class="show-answer"') === 2, $text($r));
				$check('... each answer form a yes/no on "Did you know it?"', count($pick) === 2 && str_contains($pick[0]['_html'], 'name="f_knew"')
					&& str_contains($pick[0]['_html'], 'value="yes"') && str_contains($pick[0]['_html'], 'value="no"'), $pick[0]['_html'] ?? '');
				$check('... with reveal, step, requeue and post set up for the script, and the Finish form held for the end',
					str_contains($r['body'], 'data-bfm-behaviors') && str_contains($r['body'], 'reveal') && str_contains($r['body'], 'requeue')
					&& preg_match('~<div class="finish">.*value="finish_drill".*</div>~s', $r['body']) === 1
					&& count($forms($r['body'], 'finish_drill')) === 1, $text($r));
				$check('... and the site\'s self-reported note above it', str_contains($plain($r), 'Self-reported.'), $text($r));

				$finishFields = $fieldsOf($forms($r['body'], 'finish_drill')[0] ?? []);
				$r = $send('drill/' . $d1, $finishFields + ['f_finished' => '1']);
				$check('Finish before any answer: 422, "2 steps still need a right answer.", not finished', $r['status'] === 422
					&& str_contains($plain($r), '2 steps still need a right answer.') && (int) $drillRow($d1)['finished'] === 0, $text($r));

				$r   = $send('drill/' . $d1, $fieldsOf($pick[0]) + ['f_knew' => 'no']);
				$got = $answers($d1);
				$check('a "no" is saved: her practice (from the page), the question beside, "no", hers, marked self-reported', $r['status'] === 303
					&& count($got) === 1 && (int) $got[0]['drill'] === $d1 && (int) $got[0]['question'] === $q1 && $got[0]['knew'] === 'no'
					&& (int) $got[0]['person_id'] === $pia && (int) $got[0]['self_reported'] === 1, $text($r) . ' ' . json_encode($got));

				$r = $send('drill/' . $d1, $fieldsOf($pick[1]) + ['f_knew' => 'maybe'], true);
				$check('a value not offered ("maybe"): refused, nothing saved', $r['status'] === 422 && count($answers($d1)) === 1,
					$r['status'] . ' ' . $r['body']);

				$r = $send('drill/' . $d1, $crafted('answer_drill', $q3) + ['f_knew' => 'yes']);
				$check('a crafted answer beside another quiz\'s question: 404, nothing saved', $r['status'] === 404 && count($answers($d1)) === 1,
					$text($r));

				$r = $send('drill/' . $d1, $finishFields + ['f_finished' => '1']);
				$check('Finish with only a "no": 422, "2 steps still need a right answer." (a "no" counts for nothing)', $r['status'] === 422
					&& str_contains($plain($r), '2 steps still need a right answer.'), $text($r));

				$r1 = $send('drill/' . $d1, $fieldsOf($pick[1]) + ['f_knew' => 'yes'], true);
				$r2 = $send('drill/' . $d1, $fieldsOf($pick[0]) + ['f_knew' => 'yes']);
				$check('both "yes", the first by the background post (a JSON answer {ok: true}), the "no" kept', $r1['status'] === 200
					&& (json_decode($r1['body'], true)['ok'] ?? null) === true && $r2['status'] === 303 && count($answers($d1)) === 3,
					$r1['body'] . ' | ' . $text($r2));

				$from = (int) ($rows('SELECT COALESCE(MAX(id), 0) AS m FROM activity_log WHERE account_id = ?', [$a])[0]['m'] ?? 0);
				$r    = $send('drill/' . $d1, $finishFields + ['f_finished' => '1']);
				$fin  = $rows("SELECT id FROM activity_log WHERE account_id = ? AND id > ? AND action = 'zqln.drill.finished'", [$a, $from]);
				$row  = $drillRow($d1);
				$check('Finish: 303, the practice finished and self-reported, one line', $r['status'] === 303 && (int) $row['finished'] === 1
					&& (int) $row['self_reported'] === 1 && count($fin) === 1, $text($r) . ' ' . json_encode([$row, $fin]));
				$check('... and no finished-lesson row (practice never finishes the lesson)', $doneRows() === 0);
				file_put_contents((string) $argv[2], json_encode($ctx + ['finishFields' => $finishFields, 'answerFields' => $fieldsOf($pick[0] ?? [])]));
				}
			elseif ($mode === 'after')
				{
				$r = $get('drill/' . $d1);
				$check('the finished practice\'s page says so, self-reported, no question and no form', $r['status'] === 200
					&& str_contains($plain($r), 'You have finished this practice.') && !str_contains($r['body'], 'class="card"')
					&& $forms($r['body'], 'answer_drill') === [] && $forms($r['body'], 'finish_drill') === [], $text($r));
				$n = count($answers($d1));
				$r = $send('drill/' . $d1, (array) $ctx['answerFields'] + ['f_knew' => 'yes']);
				$check('an answer posted to a finished practice: 404, nothing saved', $r['status'] === 404 && count($answers($d1)) === $n, $text($r));
				$r = $send('drill/' . $d1, (array) $ctx['finishFields'] + ['f_finished' => '1']);
				$check('a crafted Finish again: 404', $r['status'] === 404, $text($r));
				}
			elseif ($mode === 'lesson')
				{
				$r = $get('lesson/' . $l1);
				$check('the lesson\'s page: "finished a practice of this quiz (self-reported)", not finished, the quiz\'s Start still drawn',
					$r['status'] === 200 && str_contains($plain($r), 'You have finished a practice of this quiz (self-reported).')
					&& !str_contains($plain($r), 'You have finished this lesson.') && str_contains($r['body'], 'start_quiz'), $text($r));
				$r = $get('lesson/' . $l2);
				$check('... and the next lesson is still locked', $r['status'] === 200 && str_contains($plain($r), 'Opens after')
					&& !str_contains($plain($r), 'Text of Shapes.'), $text($r));
				}
			elseif ($mode === 'cara')
				{
				$check('a classmate\'s practice is 404 to her', $get('drill/' . $d1)['status'] === 404 && $get('drill/' . $d2)['status'] === 404);
				$n = count($answers($d2));
				$r = $send('drill/' . $d2, (array) $ctx['answerFields'] + ['f_knew' => 'yes']);
				$check('... and so is an answer posted to it, nothing saved', $r['status'] === 404 && count($answers($d2)) === $n, $text($r));
				}
			elseif ($mode === 'teach')
				{
				$r = $get('drill/' . $d2);
				$check('a "see all" holder opens Pia\'s open practice: "Started, not finished yet.", no question, no form', $r['status'] === 200
					&& str_contains($plain($r), 'Started, not finished yet.') && !str_contains($r['body'], 'class="card"')
					&& $forms($r['body'], 'answer_drill') === [] && $forms($r['body'], 'finish_drill') === [], $text($r));
				}
			else
				{
				$r    = $get('drill/' . $d2);
				$pick = $forms($r['body'], 'answer_drill');
				$check('once the lesson has a finished mark, her practice stays open: both questions and Finish drawn', $r['status'] === 200
					&& count($pick) === 2 && count($forms($r['body'], 'finish_drill')) === 1, $text($r));
				$send('drill/' . $d2, $fieldsOf($pick[0] ?? []) + ['f_knew' => 'yes']);
				$send('drill/' . $d2, $fieldsOf($pick[1] ?? []) + ['f_knew' => 'yes']);
				$r = $send('drill/' . $d2, $fieldsOf($forms($get('drill/' . $d2)['body'], 'finish_drill')[0] ?? []) + ['f_finished' => '1']);
				$check('... answered and finished, and still one finished-lesson row', $r['status'] === 303 && (int) $drillRow($d2)['finished'] === 1
					&& $doneRows() === 1, $text($r));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'LJ-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-lj-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\ALJ-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-learn-drill.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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
	$copyAs($mods . DIRECTORY_SEPARATOR . LJ_ID);

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Learning practice', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(LJ_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@lj.local', 'Owen Owner', true);
	$tess = $person('tess@lj.local', 'Tess Teacher', false);
	$pia  = $person('pia@lj.local', 'Pia Pupil', false);
	$cara = $person('cara@lj.local', 'Cara Classmate', false);
	$ctx  = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'tess' => $tess, 'pia' => $pia, 'cara' => $cara];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('the copy of modules-src/learn was not accepted and switched on, so its practice page cannot be tried');
		}

	$course = $ins('INSERT INTO projects (account_id, parent_id, name, description, kind, created_by_id, created_at)'
		. ' VALUES (?, NULL, ?, ?, ?, ?, NOW())', [$a, 'Arithmetic', '', LJ_ID . '_course', $owen]);

	foreach ([[$owen, 'lead'], [$tess, 'lead'], [$pia, 'contributor'], [$cara, 'contributor']] as [$u, $role])
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $course, $u, $keys[$role]]);
		}

	foreach (['lead' => ['teach', 'see_all'], 'full' => ['take', 'teach', 'see_all'], 'contributor' => ['take']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], LJ_ID . '.' . $perm]);
			}
		}

	$u1 = $ins('INSERT INTO m_zqln_unit (account_id, title, position, course, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, 1, ?, ?, NOW(), NOW())', [$a, 'Numbers', $course, $tess]);
	$lesson = static fn (string $title, int $pos, ?int $after): int => $ins('INSERT INTO m_zqln_lesson (account_id, title, body, position, unit,'
		. ' opens_after, course, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
		[$a, $title, 'Text of ' . $title . '.', $pos, $u1, $after, $course, $tess]);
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
	$l1 = $lesson('Counting', 1, null);
	$l2 = $lesson('Shapes', 2, $l1);
	$z1 = $quiz($l1, 'Counting check');
	$z2 = $quiz($l2, 'Shapes check');
	// Positions: the second question is made first, so the page's order is by position, not by number.
	$q2 = $question($z1, 'Second question?', 2);
	$q1 = $question($z1, 'First question?', 1);
	$q3 = $question($z2, 'Other quiz question?', 1);
	$choices($q1, 'One');
	$choices($q2, 'Two');
	$choices($q3, 'Three');

	// Practices made as the practice Start makes them: Pia's, marked self-reported.
	$drill = static fn (): int => $ins('INSERT INTO m_zqln_drill (account_id, person_id, quiz, lesson, pupil, course, finished, self_reported,'
		. ' added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, 0, 1, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
		[$a, $pia, $z1, $l1, $pia, $course, $pia]);
	$d1 = $drill();
	$d2 = $drill();

	$ctx += ['course' => $course, 'l1' => $l1, 'l2' => $l2, 'd1' => $d1, 'd2' => $d2, 'q1' => $q1, 'q2' => $q2, 'q3' => $q3];

	foreach (['take', 'after', 'lesson', 'cara', 'teach'] as $who)
		{
		$child($who, $ctx);
		$back = json_decode((string) @file_get_contents($tmp . DIRECTORY_SEPARATOR . 'context-' . $who . '.json'), true);
		$ctx  = is_array($back) ? $back + $ctx : $ctx;
		}

	// The lesson marked finished (as "I've finished this lesson" or a finished quiz would), then the practice again.
	$ins('INSERT INTO m_zqln_done (account_id, person_id, lesson, pupil, course, finished, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, ?, ?, ?, 1, ?, NOW(), NOW())', [$a, $pia, $l1, $pia, $course, $pia]);
	$child('marked', $ctx);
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

echo 'LJ ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
