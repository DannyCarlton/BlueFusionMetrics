<?php
declare(strict_types=1);

/**
 * M2 self-test, section LK (M2 Part 4 step 4e): both quiz modes end to end
 * as a pupil, through the real pages only (every form taken from the page
 * that draws it), the real files in modules-src/learn/ uploaded under the
 * throwaway id zqln. Check names start LK. What LH, LI and LJ check stage by
 * stage (a finish too soon, a question unanswered, another pupil's sitting,
 * a Start after the lesson's mark) is not repeated here; this section walks
 * the whole way and adds a copied sitting number and the self-reported mark
 * in the Site log.
 *
 *   accept   (child) the copy accepted and switched on
 *   quiz     (child, Pia) the lesson's page draws the quiz's Start; Start
 *            opens quiz/<n>; every question answered right from the page's
 *            own forms; Finish: the sitting finished and, in the same
 *            request, the lesson marked finished (one `done` row, hers)
 *   next     (child, Pia) the next lesson (opening after this one) is open
 *            and draws its own quiz's Start; this lesson says "You have
 *            finished this lesson." and draws no quiz Start; a crafted Start
 *            there: 404, no new sitting
 *   copy     (child, Pia) a copied sitting number: she starts the next
 *            lesson's quiz (quiz/<m>); the first quiz's answer and Finish
 *            forms posted to quiz/<m>: both 404, nothing saved, not
 *            finished; <m>'s own Finish judged on <m>'s own answers (422);
 *            the finished sitting <n> on the practice address drill/<n>: 404
 *   drill    (child, Pia) the finished lesson's page still draws the
 *            practice Start; Start opens drill/<d>; "yes" to each question
 *            from the page's forms; Finish: finished, marked self-reported,
 *            and no second `done` row
 *   practised (child, Pia) the lesson's page says the practice is finished
 *            (self-reported), and so does the practice's own page
 *   sitelog  (child, Owen) the Site log: the practice's lines end
 *            " (self-reported)"; the quiz's lines and the lesson's mark do
 *            not. (Learning's lines are not feed lines and it has no
 *            `notify` kinds, so the Site log is where the mark shows besides
 *            the practice's and the lesson's pages.)
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "LK <passed> <failed>". Everything is removed at the end, and anything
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
use Bfm\Core\Log\FeedService;
use Bfm\Core\Modules\ModuleAdminService;
use Bfm\Core\Modules\ModuleForms;
use Bfm\Core\Modules\ModuleKinds;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;

const LK_PASSWORD = 'Right-pass-m2p4e';
const LK_ID       = 'zqln';

$stages = ['accept', 'quiz', 'next', 'copy', 'drill', 'practised', 'sitelog'];
$mode   = (string) ($argv[1] ?? 'main');

if ($mode !== 'main' && !in_array($mode, $stages, true))
	{
	echo 'usage: m2-learn-e2e.php [' . implode('|', $stages) . " <context file>]\n";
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
	echo '  FAIL  LK ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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
			$text = str_replace(['"learn"', 'learn.', 'learn_', '/learn/', 'help:learn/'], ['"' . LK_ID . '"', LK_ID . '.', LK_ID . '_', '/' . LK_ID . '/', 'help:' . LK_ID . '/'], $text);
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
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-learn-e2e');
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
		echo 'LK-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owen'], $mods), $a)->accept(LK_ID, LK_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts modules-src/learn (as ' . LK_ID . ')', ($done['id'] ?? '') === LK_ID,
				$why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods), $a)->switchOn(LK_ID) === true);
			}
		elseif ($mode === 'sitelog')
			{
			$site = $as($a, (int) $ctx['owen'], $mods)->get(FeedService::class)->site();
			$said = [];
			array_walk_recursive($site, static function (mixed $v) use (&$said): void
				{
				if (is_string($v))
					{
					$said[] = $v;
					}
				});
			$with = static fn (string $words): array => array_values(array_filter($said, static fn (string $s): bool => str_contains($s, $words)));
			$drillDone = $with('finished practising a quiz with the answers hidden');
			$drillAns  = $with('answered a practice question');
			$quizDone  = $with('finished a quiz in');
			$quizAns   = $with('answered a quiz question');
			$lesson    = $with('finished a lesson in');
			$marked    = static fn (array $lines): bool => $lines !== [] && array_filter($lines, static fn (string $s): bool
				=> !str_ends_with($s, ' (self-reported)')) === [];
			$plain     = static fn (array $lines): bool => $lines !== [] && array_filter($lines, static fn (string $s): bool
				=> str_contains($s, 'self-reported')) === [];
			$check('Site log: the practice\'s Finish and its answers end " (self-reported)"', $marked($drillDone) && $marked($drillAns),
				json_encode([$drillDone, $drillAns], JSON_UNESCAPED_UNICODE));
			$check('Site log: the checked quiz\'s Finish and answers, and the lesson\'s mark from it, do not', $plain($quizDone)
				&& $plain($quizAns) && $plain($lesson), json_encode([$quizDone, $quizAns, $lesson], JSON_UNESCAPED_UNICODE));
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';

			// One child is one stage: the site's sheet engine keeps the rows it read for the whole process.
			$pia  = (int) $ctx['pia'];
			$c    = $as($a, $pia, $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['course'];

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-learn-e2e'];
			$req    = static function (string $method, string $path, array $post = []) use ($app, $server, $P): Request
				{
				return (new Request($method, '/projects/' . $P . '/' . LK_ID . '/' . $path, [], $post, ['REQUEST_METHOD' => $method] + $server,
					[], $app))->withRouteParams(['id' => (string) $P, 'module' => LK_ID, 'path' => $path]);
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
			$send  = static fn (string $path, array $fields): array => $hit(static fn (): Response
				=> module_post_project($req('POST', $path, $fields), $deps));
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
						$out[] = $fields;
						}
					}

				return $out;
				};
			$rows = static function (string $sql, array $p = []) use ($pdo): array
				{
				$s = $pdo->prepare($sql);
				$s->execute($p);

				return $s->fetchAll(\PDO::FETCH_ASSOC);
				};
			$newest   = static fn (string $table): int => (int) ($rows('SELECT COALESCE(MAX(id), 0) AS m FROM m_zqln_' . $table
				. ' WHERE account_id = ?', [$a])[0]['m'] ?? 0);
			$dones    = static fn (): array => $rows('SELECT lesson, pupil, person_id FROM m_zqln_done WHERE account_id = ? ORDER BY id', [$a]);
			$finished = static fn (string $table, int $id): int => (int) ($rows('SELECT finished FROM m_zqln_' . $table
				. ' WHERE account_id = ? AND id = ?', [$a, $id])[0]['finished'] ?? -1);
			$right    = (array) $ctx['right'];   // question id => its right choice
			[$l1, $l2, $z1, $z2] = [(int) $ctx['l1'], (int) $ctx['l2'], (int) $ctx['z1'], (int) $ctx['z2']];

			/** Starts the lesson's quiz (checked) or practice from the lesson's own page; the new row's id, or 0. */
			$start = static function (int $lesson, int $quiz, string $action, string $table) use ($get, $send, $forms, $newest, $text, $check): int
				{
				$page = $get('lesson/' . $lesson);
				$form = $forms($page['body'], $action)[0] ?? null;
				$was  = $newest($table);
				$r    = is_array($form) ? $send('lesson/' . $lesson, $form + ['f_quiz' => (string) $quiz]) : ['status' => 0];
				$id   = $newest($table);
				$path = $table === 'sitting' ? 'quiz/' : 'drill/';
				$check('the lesson\'s page draws its ' . ($table === 'sitting' ? 'quiz' : 'practice') . ' Start, which opens ' . $path . '<n>',
					is_array($form) && $r['status'] === 303 && $id > $was
					&& preg_match('~/' . preg_quote($path . $id, '~') . '(\?|\z)~', (string) ($r['location'] ?? '')) === 1,
					$text($page) . ' | ' . json_encode($r));

				return $id > $was ? $id : 0;
				};

			if ($mode === 'quiz')
				{
				$n = $start($l1, $z1, 'start_quiz', 'sitting');
				// As if the pupil took her time: past at_least's minimum (2 seconds a question).
				$pdo->prepare('UPDATE m_zqln_sitting SET created_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR WHERE account_id = ? AND id = ?')
					->execute([$a, $n]);

				$page = $get('quiz/' . $n);
				$pick = $forms($page['body'], 'answer_quiz');
				$ok   = $pick !== [];

				foreach ($pick as $f)
					{
					$q  = (int) ($f[ModuleForms::BESIDE_FIELD] ?? 0);
					$r  = $send('quiz/' . $n, $f + ['f_choice' => (string) ($right[$q] ?? 0)]);
					$ok = $ok && $r['status'] === 303;
					}

				$check('every question answered right from the page\'s own forms (one each)', $ok && count($pick) === 2, $text($page));

				$finish = $forms($get('quiz/' . $n)['body'], 'finish_quiz')[0] ?? [];
				$r      = $send('quiz/' . $n, $finish + ['f_finished' => '1']);
				$done   = $dones();
				$check('Finish: 303, the sitting finished, and in the same request the lesson is marked finished (one `done` row, hers)',
					$r['status'] === 303 && $finished('sitting', $n) === 1 && count($done) === 1 && (int) $done[0]['lesson'] === $l1
					&& (int) $done[0]['pupil'] === $pia && (int) $done[0]['person_id'] === $pia, $text($r) . ' ' . json_encode($done));
				file_put_contents((string) $argv[2], json_encode($ctx + ['n' => $n, 'finishFields' => $finish, 'answerFields' => $pick[0] ?? []]));
				}
			elseif ($mode === 'next')
				{
				$r = $get('lesson/' . $l2);
				$check('the next lesson is open: its text and its own quiz\'s Start', $r['status'] === 200 && str_contains($plain($r), 'Text of Shapes.')
					&& !str_contains($plain($r), 'Opens after') && count($forms($r['body'], 'start_quiz')) === 1, $text($r));
				$r = $get('lesson/' . $l1);
				$check('this lesson: "You have finished this lesson.", no quiz Start', $r['status'] === 200
					&& str_contains($plain($r), 'You have finished this lesson.') && $forms($r['body'], 'start_quiz') === [], $text($r));
				$was = $newest('sitting');
				$r   = $send('lesson/' . $l1, [ModuleForms::ACTION_FIELD => 'start_quiz', ModuleForms::OCCURRENCE_FIELD => '1', 'f_quiz' => (string) $z1]);
				$check('a second checked sitting after the lesson is finished: a crafted Start 404, no new sitting', $r['status'] === 404
					&& $newest('sitting') === $was, $text($r));
				}
			elseif ($mode === 'copy')
				{
				$m = $start($l2, $z2, 'start_quiz', 'sitting');
				$pdo->prepare('UPDATE m_zqln_sitting SET created_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR WHERE account_id = ? AND id = ?')
					->execute([$a, $m]);
				$before = count($rows('SELECT id FROM m_zqln_answer WHERE account_id = ?', [$a]));
				$q      = (int) (((array) $ctx['answerFields'])[ModuleForms::BESIDE_FIELD] ?? 0);
				$r      = $send('quiz/' . $m, (array) $ctx['answerFields'] + ['f_choice' => (string) ($right[$q] ?? 0)]);
				$check('the first quiz\'s answer form posted to the new sitting quiz/<m>: 404 (its question is not this quiz\'s), nothing saved',
					$r['status'] === 404 && count($rows('SELECT id FROM m_zqln_answer WHERE account_id = ?', [$a])) === $before, $text($r));
				$r = $send('quiz/' . $m, (array) $ctx['finishFields'] + ['f_finished' => '1']);
				$check('... and its Finish form, copied from quiz/<n>: 404, not finished', $r['status'] === 404 && $finished('sitting', $m) === 0,
					$text($r));
				$r = $send('quiz/' . $m, ($forms($get('quiz/' . $m)['body'], 'finish_quiz')[0] ?? []) + ['f_finished' => '1']);
				$check('<m>\'s own Finish is judged on <m>\'s own answers, none: 422 (a step still needs a right answer), not finished',
					$r['status'] === 422 && str_contains($plain($r), 'still need') && $finished('sitting', $m) === 0, $text($r));
				$check('the finished sitting\'s number on the practice address, drill/<n>: 404', $get('drill/' . (int) $ctx['n'])['status'] === 404
					&& $newest('drill') < (int) $ctx['n']);
				}
			elseif ($mode === 'drill')
				{
				$d = $start($l1, $z1, 'start_drill', 'drill');
				$page = $get('drill/' . $d);
				$pick = $forms($page['body'], 'answer_drill');
				$ok   = $pick !== [];

				foreach ($pick as $f)
					{
					$ok = $ok && $send('drill/' . $d, $f + ['f_knew' => 'yes'])['status'] === 303;
					}

				$check('"yes" to each question from the practice page\'s own forms', $ok && count($pick) === 2, $text($page));
				$was = count($dones());
				$r   = $send('drill/' . $d, ($forms($get('drill/' . $d)['body'], 'finish_drill')[0] ?? []) + ['f_finished' => '1']);
				$row = $rows('SELECT finished, self_reported FROM m_zqln_drill WHERE account_id = ? AND id = ?', [$a, $d])[0] ?? [];
				$check('Finish: 303, finished, marked self-reported, and no second `done` row', $r['status'] === 303
					&& (int) ($row['finished'] ?? 0) === 1 && (int) ($row['self_reported'] ?? 0) === 1 && count($dones()) === $was && $was === 1,
					$text($r) . ' ' . json_encode($row));
				file_put_contents((string) $argv[2], json_encode($ctx + ['d' => $d]));
				}
			else
				{
				// A stage of its own: this process has not read the pages before the practice was finished.
				$r = $get('lesson/' . $l1);
				$check('the lesson\'s page: finished, and a finished practice "(self-reported)"', str_contains($plain($r), 'You have finished this lesson.')
					&& str_contains($plain($r), 'You have finished a practice of this quiz (self-reported).'), $text($r));
				$r = $get('drill/' . (int) $ctx['d']);
				$check('the practice\'s own page: finished, self-reported', str_contains($plain($r), 'You have finished this practice. It is self-reported'),
					$text($r));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'LK-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-lk-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\ALK-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-learn-e2e.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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
	$copyAs($mods . DIRECTORY_SEPARATOR . LK_ID);

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Learning end to end', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(LK_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@lk.local', 'Owen Owner', true);
	$tess = $person('tess@lk.local', 'Tess Teacher', false);
	$pia  = $person('pia@lk.local', 'Pia Pupil', false);
	$ctx  = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'tess' => $tess, 'pia' => $pia];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('the copy of modules-src/learn was not accepted and switched on, so a course cannot be walked through');
		}

	$course = $ins('INSERT INTO projects (account_id, parent_id, name, description, kind, created_by_id, created_at)'
		. ' VALUES (?, NULL, ?, ?, ?, ?, NOW())', [$a, 'Arithmetic', '', LK_ID . '_course', $owen]);

	foreach ([[$owen, 'lead'], [$tess, 'lead'], [$pia, 'contributor']] as [$u, $role])
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $course, $u, $keys[$role]]);
		}

	foreach (['lead' => ['teach', 'see_all'], 'full' => ['take', 'teach', 'see_all'], 'contributor' => ['take']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], LK_ID . '.' . $perm]);
			}
		}

	// The course as a teacher leaves it (LB and LG add these through the Teach pages): a unit, two lessons, the second
	// opening after the first, a quiz on each.
	$u1 = $ins('INSERT INTO m_zqln_unit (account_id, title, position, course, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, 1, ?, ?, NOW(), NOW())', [$a, 'Numbers', $course, $tess]);
	$lesson = static fn (string $title, int $pos, ?int $after): int => $ins('INSERT INTO m_zqln_lesson (account_id, title, body, position, unit,'
		. ' opens_after, course, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
		[$a, $title, 'Text of ' . $title . '.', $pos, $u1, $after, $course, $tess]);
	$quiz = static fn (int $l, string $title): int => $ins('INSERT INTO m_zqln_quiz (account_id, lesson, title, course, added_by_id,'
		. ' created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())', [$a, $l, $title, $course, $tess]);
	$question = static fn (int $z, string $title, int $pos): int => $ins('INSERT INTO m_zqln_question (account_id, quiz, title, position,'
		. ' course, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, NOW() - INTERVAL 2 DAY, NOW())', [$a, $z, $title, $pos, $course, $tess]);
	$right = [];
	$choices = static function (int $qid, string $stem) use ($ins, $a, $course, $tess, &$right): void
		{
		foreach ([[1, 'A'], [0, 'B'], [0, 'C'], [0, 'D']] as [$isRight, $letter])
			{
			$id = $ins('INSERT INTO m_zqln_choice (account_id, question, text, correct, course, added_by_id, created_at, updated_at)'
				. ' VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())', [$a, $qid, $stem . ' ' . $letter, $isRight, $course, $tess]);

			if ($isRight === 1)
				{
				$right[$qid] = $id;
				}
			}
		};
	$l1 = $lesson('Counting', 1, null);
	$l2 = $lesson('Shapes', 2, $l1);
	$z1 = $quiz($l1, 'Counting check');
	$z2 = $quiz($l2, 'Shapes check');
	$choices($question($z1, 'How many?', 1), 'Count');
	$choices($question($z1, 'How many more?', 2), 'More');
	$choices($question($z2, 'Which shape?', 1), 'Shape');

	$ctx += ['course' => $course, 'l1' => $l1, 'l2' => $l2, 'z1' => $z1, 'z2' => $z2, 'right' => $right];

	foreach (['quiz', 'next', 'copy', 'drill', 'practised', 'sitelog'] as $stage)
		{
		$child($stage, $ctx);
		$back = json_decode((string) @file_get_contents($tmp . DIRECTORY_SEPARATOR . 'context-' . $stage . '.json'), true);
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

echo 'LK ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
