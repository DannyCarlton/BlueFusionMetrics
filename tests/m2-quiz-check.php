<?php
declare(strict_types=1);

/**
 * M2 self-test, part 1, section QC (M2 Part 5 step 5b, P5-Q1 to Q3 A): the
 * R1-R4 writing checks, `{part quiz_check}` and module.json's `quiz_check`,
 * tried with a throwaway module before Learning uses them. Check names start
 * QC. The expected numbers below are SystematicTheology.us's audit-quiz.py's
 * on the same three questions (worked out with the Python, 2026-11-19), not
 * QuizCheck's own: devstatus/scripts/m2p5b-compare.php holds QuizCheck to the
 * Python on every quiz file there.
 *
 *   accept  (child) zqqc accepted and switched on; four others refused at
 *           upload, each by its file: zqq1 places the part with no
 *           `quiz_check`; zqq2's right-answer column is text, not yes/no;
 *           zqq3's choices do not name their question (`names`); zqq4 places
 *           the part on a page that is not about a quiz
 *   fill    (child, Tess) a quiz and six questions through the page forms,
 *           their positions out of the order they are added, with choices;
 *           then one question and one right choice put in the bin
 *   draw    (child, Tess) the quiz's page: questions in position order, the
 *           binned one left out; the one with two right choices and the one
 *           whose right choice is binned listed apart and out of the count;
 *           R1, R2 and R4 over the limit, R3 within, tied a warning; the
 *           under-10 line and the English line; the title's markup escaped
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "QC <passed> <failed>". Module ids zqqc and zqq1 to zqq4. Everything
 * is removed at the end, and anything a crashed run left is removed first.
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
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;

const QC_MODULE   = 'zqqc';
const QC_REFUSED  = ['zqq1' => 'noqc', 'zqq2' => 'textright', 'zqq3' => 'nonames', 'zqq4' => 'wrongpage'];
const QC_PASSWORD = 'Right-pass-m2p5b-check';

$stages = ['accept', 'fill', 'draw'];
$mode   = (string) ($argv[1] ?? 'main');

if ($mode !== 'main' && !in_array($mode, $stages, true))
	{
	echo 'usage: m2-quiz-check.php [' . implode('|', $stages) . " <context file>]\n";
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
	echo '  FAIL  QC ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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

$as = static function (int $a, int $user, string $mods) use ($services): Container
	{
	$c = $services();
	$c->value('modules.dir', $mods);
	$tenant = $c->get(TenantContext::class);
	$tenant->bind($a);
	$sessions  = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-quiz-check');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

/**
 * The test module: quizzes, their questions and the questions' choices, a
 * quiz's own page placing the part. $variant makes one of the four refused.
 *
 * @return array<string, string|array<string,mixed>>
 */
$moduleOf = static function (string $id, string $variant = ''): array
	{
	$tables = [
		'quiz'     => ['shows' => 'title', 'label' => 'Quiz', 'plural' => 'Quizzes', 'fields' => ['title' => ['label' => 'Title']]],
		'question' => ['shows' => 'title', 'label' => 'Question', 'plural' => 'Questions', 'names' => ['quiz' => 'quiz'],
			'fields' => ['title' => ['label' => 'Question'], 'position' => ['label' => 'Position']]],
		'choice'   => ['shows' => 'text', 'label' => 'Choice', 'plural' => 'Choices', 'names' => ['question' => 'question'],
			'fields' => ['text' => ['label' => 'Choice'], 'correct' => ['label' => 'Right answer']]],
		];

	if ($variant === 'nonames')
		{
		unset($tables['choice']['names']);
		}

	$manifest = [
		'id' => $id, 'name' => 'Quiz check test', 'version' => '1.0.0', 'core' => '0.14.0',
		'permissions' => [
			['name' => $id . '.teach', 'scope' => 'project', 'label' => 'Write quizzes', 'description' => 'Add quizzes, questions and choices.',
				'roles' => ['lead', 'full']],
			],
		'pages' => [
			['path' => 'quizzes', 'sheet' => 'quizzes.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Quizzes'],
			['path' => 'quiz/#', 'sheet' => 'quiz.cbs', 'kind' => 'project', 'permission' => $id . '.teach', 'title' => 'Quiz', 'row' => 'quiz'],
			['path' => 'question/#', 'sheet' => 'question.cbs', 'kind' => 'project', 'permission' => $id . '.teach', 'title' => 'Question',
				'row' => 'question'],
			],
		'quiz_check' => [
			'quiz' => 'quiz',
			'questions' => ['table' => 'question', 'of' => 'quiz', 'text' => 'title', 'order' => 'position'],
			'choices' => ['table' => 'choice', 'of' => 'question', 'text' => 'text', 'right' => 'correct'],
			],
		'tables' => $tables,
		'log' => [
			['name' => $id . '.quiz.added', 'says' => 'added the quiz {thing}'],
			['name' => $id . '.question.added', 'says' => 'added the question {thing}'],
			['name' => $id . '.choice.added', 'says' => 'added the choice {thing}'],
			],
		];

	if ($variant === 'noqc')
		{
		unset($manifest['quiz_check']);
		}

	return [
		'module.json' => $manifest,
		'install.cbs' => "{table quiz\n    title     text 200\n    course    project\n}\n\n"
			. "{table question\n    quiz      id\n    title     text 500\n    position  count\n    course    project\n}\n\n"
			. "{table choice\n    question  id\n    text      text 200\n    correct   " . ($variant === 'textright' ? 'text 3' : 'flag')
			. "\n    course    project\n}\n",
		'actions.cbs' => "{action add_quiz\n    kind    add\n    table   quiz\n    fields  title\n    with    course = \$project.id\n"
			. "    allow   {$id}.teach\n    log     {$id}.quiz.added\n}\n\n"
			. "{action add_question\n    kind    add\n    table   question\n    fields  title, position\n    with    quiz = \$at.id\n"
			. "    with    course = \$project.id\n    allow   {$id}.teach\n    log     {$id}.question.added\n}\n\n"
			. "{action add_choice\n    kind    add\n    table   choice\n    fields  text, correct\n    with    question = \$at.id\n"
			. "    with    course = \$project.id\n"
			. "    allow   {$id}.teach\n    log     {$id}.choice.added\n}\n\n"
			. "{field quiz.title\n    required\n    length  2 200\n}\n\n"
			. "{field question.title\n    required\n    length  2 500\n}\n\n"
			. "{field question.position\n    between 0 1000\n}\n\n"
			. "{field choice.text\n    required\n    length  1 200\n}\n",
		'pages/quizzes.cbs' => "{page project}<h2>Quizzes</h2>\n" . ($variant === 'wrongpage' ? "{part quiz_check}\n" : '')
			. "{part form add_quiz}\n{/page}\n",
		'pages/quiz.cbs' => "{page project}<h2>Quiz</h2>\n{part quiz_check}\n<h3>Add a question</h3>\n{part form add_question}\n{/page}\n",
		'pages/question.cbs' => "{page project}<h2>Question</h2>\n<h3>Add a choice</h3>\n{part form add_choice}\n{/page}\n",
		];
	};

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods'], $ctx['owen']))
		{
		echo 'QC-' . $mode . " 0 1\n";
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
			$said = static function (string $id) use ($admin, $as, $a, $ctx, $mods): string
				{
				try
					{
					$done = $admin($as($a, (int) $ctx['owen'], $mods))->accept($id, QC_PASSWORD, '192.0.2.10');

					return 'ACCEPTED ' . json_encode($done);
					}
				catch (\Throwable $e)
					{
					return $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
					}
				};

			$got = $said(QC_MODULE);
			$check('the Modules page\'s service accepts zqqc (`quiz_check` in module.json, {part quiz_check} on its quiz page)',
				str_starts_with($got, 'ACCEPTED ') && str_contains($got, '"id":"' . QC_MODULE . '"'), $got);
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods))->switchOn(QC_MODULE) === true);

			$want = [
				'zqq1' => ['the part placed with no `quiz_check` in module.json', 'zqq1/module.json: `pages` `quiz/#` places {part quiz_check},'
					. ' and module.json says no `quiz_check`'],
				'zqq2' => ['a right-answer column that is text, not yes/no', 'zqq2/module.json: `quiz_check` `choices` `right` is `correct`, a'
					. ' `text` column; it must be `flag`.'],
				'zqq3' => ['choices that do not name their question (`names`)', '`quiz_check` reads `choice` by its column `question`, so'
					. ' module.json\'s `tables` `choice` must say "names": {"question": "question"}'],
				'zqq4' => ['the part on a page that is not about a quiz', 'zqq4/module.json: `pages` `quizzes` places {part quiz_check}; it goes'
					. ' only on a project page whose `row` is `quiz`'],
				];

			foreach ($want as $id => [$why, $text])
				{
				$got = $said($id);
				$check($id . ' is refused at upload: ' . $why, !str_starts_with($got, 'ACCEPTED ') && str_contains($got, $text), $got);
				}
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';

			$tess = (int) $ctx['tess'];
			// One child is one stage: the site's sheet engine keeps the rows it read for the whole process.
			$c    = $as($a, $tess, $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['course'];

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-quiz-check'];
			$req    = static function (string $method, string $path, array $post = []) use ($app, $server, $P): Request
				{
				return (new Request($method, '/projects/' . $P . '/' . QC_MODULE . '/' . $path, [], $method === 'POST' ? $post : [],
					['REQUEST_METHOD' => $method] + $server, [], $app))->withRouteParams(['id' => (string) $P, 'module' => QC_MODULE,
					'path' => $path]);
				};
			$hit = static function (\Closure $run): array
				{
				try
					{
					$r = $run();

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
			$send = static fn (string $path, string $action, array $fields): array => $hit(static fn (): Response => module_post_project(
				$req('POST', $path, [ModuleForms::ACTION_FIELD => $action, ModuleForms::OCCURRENCE_FIELD => '1'] + $fields), $deps));
			$text = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' '
				. substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($r['body']))), 0, 600);
			$rows = static function (string $sql, array $p = []) use ($pdo): array
				{
				$s = $pdo->prepare($sql);
				$s->execute($p);

				return $s->fetchAll(\PDO::FETCH_ASSOC);
				};
			$newest = static fn (string $table): int => (int) ($rows('SELECT COALESCE(MAX(id), 0) AS m FROM m_zqqc_' . $table
				. ' WHERE account_id = ?', [$a])[0]['m'] ?? 0);

			if ($mode === 'fill')
				{
				$r = $send('quizzes', 'add_quiz', ['f_title' => 'Councils and creeds']);
				$Q = $newest('quiz');
				$check('the quiz is added through its form (303)', $r['status'] === 303 && $Q > 0, $text($r));

				// Added out of position order; [position, title, [[choice, right], ...]].
				$questions = [
					[3, 'Which book holds the Sermon on the Mount?', [['Matthew', 1], ['Mark', 0], ['Luke', 0], ['John', 0]]],
					[1, 'Who summoned the Council of Nicaea?', [['Constantine called it in 325', 1], ['A bishop of Rome', 0],
						['The people of Antioch', 0], ['Nobody at all', 0]]],
					[5, 'This question goes in the bin', [['Yes', 1], ['No', 0]]],
					[2, 'What does <b>justification</b> declare?', [['It usually declares a sinner righteous before God', 1],
						['It always makes a man holy', 0], ['It never changes anything', 0], ['It only forgives some sins', 0]]],
					[6, 'Its right choice is in the bin', [['Uno', 1], ['Dos', 0], ['Tres', 0]]],
					[4, 'Two right ones', [['One', 1], ['Two', 1], ['Three', 0], ['Four', 0]]],
					];
				$ids  = [];
				$bad  = [];
				$binC = 0;

				foreach ($questions as [$pos, $title, $choices])
					{
					$r = $send('quiz/' . $Q, 'add_question', ['f_title' => $title, 'f_position' => (string) $pos]);
					$q = $newest('question');

					if ($r['status'] !== 303 || $q < 1)
						{
						$bad[] = $title . ': ' . $text($r);
						continue;
						}

					$ids[$pos] = $q;

					foreach ($choices as [$choice, $right])
						{
						$r = $send('question/' . $q, 'add_choice', ['f_text' => $choice] + ($right === 1 ? ['f_correct' => '1'] : []));

						if ($r['status'] !== 303)
							{
							$bad[] = $choice . ': ' . $text($r);
							}
						elseif ($pos === 6 && $right === 1)
							{
							$binC = $newest('choice');
							}
						}
					}

				$check('six questions and their choices are added through the quiz\'s and each question\'s page forms (303 each)', $bad === [] && count($ids) === 6,
					implode(' | ', $bad));
				$check('each question\'s right choices are saved as marked (the yes/no column)', array_column($rows('SELECT question, SUM(correct) AS r'
					. ' FROM m_zqqc_choice WHERE account_id = ? GROUP BY question ORDER BY question', [$a]), 'r', 'question')
					== [$ids[3] => 1, $ids[1] => 1, $ids[5] => 1, $ids[2] => 1, $ids[6] => 1, $ids[4] => 2],
					json_encode($rows('SELECT question, text, correct FROM m_zqqc_choice WHERE account_id = ?', [$a])));

				$pdo->prepare('UPDATE m_zqqc_question SET deleted_at = NOW() WHERE account_id = ? AND id = ?')->execute([$a, $ids[5]]);
				$pdo->prepare('UPDATE m_zqqc_choice SET deleted_at = NOW() WHERE account_id = ? AND id = ?')->execute([$a, $binC]);
				file_put_contents((string) $argv[2], json_encode($ctx + ['quiz' => $Q]));
				}
			else
				{
				$r    = $hit(static fn (): Response => module_page_project($req('GET', 'quiz/' . (int) $ctx['quiz']), $deps));
				$body = $r['body'];
				$part = preg_match('~<section class="quiz-check">.*?</section>~s', $body, $m) === 1 ? $m[0] : '';
				$flat = html_entity_decode(trim((string) preg_replace('/\s+/', ' ', strip_tags($part))), ENT_QUOTES | ENT_HTML5, 'UTF-8');

				$check('the quiz\'s page draws (200) with the writing checks on it', $r['status'] === 200 && $part !== '', $text($r));
				$check('the binned question is left out (its title nowhere on the part)', !str_contains($part, 'This question goes in the bin'),
					$flat);
				$check('the question with two right choices, and the one whose right choice is in the bin, are listed apart, numbered by position'
					. ' among the questions shown (P5-Q1 A)', str_contains($flat, 'Question 4 (Two right ones): 2 right choices')
					&& str_contains($flat, 'Question 5 (Its right choice is in the bin): no right choice'), $flat);
				$check('... and left out of the count: "Out of 3 questions that can be checked"; 3 of 4 rules over the limit',
					str_contains($flat, '3 of 4 rules over the limit. Out of 3 questions that can be checked.'), $flat);
				$check('R1 over: 1 of 3 (33%; the limit is 25%), question 2; tied 2 of 3 (67%), a warning only (the Python\'s figures)',
					str_contains($flat, 'R1 over the limit: The right answer is the longest: 1 of 3 (33%; the limit is 25%). Question 2 (What does'
					. ' <b>justification</b> declare?). Tied for longest: 2 of 3 (67%, over 30%: a warning only).'), $flat);
				$check('R2 over: 1 of 3 (33%; the limit is 25%), question 2', str_contains($flat, 'R2 over the limit: The right answer hedges while'
					. ' the wrong ones are absolute: 1 of 3 (33%; the limit is 25%). Question 2'), $flat);
				$check('R3 within: 0 of 3 (0%; the limit is 30%)', str_contains($flat, 'R3 within the limit: The right answer repeats the question\'s'
					. ' words: 0 of 3 (0%; the limit is 30%).'), $flat);
				$check('R4 over: 1 of 3 (33%; the limit is 30%), question 2', str_contains($flat, 'R4 over the limit: The right answer has more'
					. ' names or numbers: 1 of 3 (33%; the limit is 30%). Question 2'), $flat);
				$check('average words as the Python prints them: 4.3, 3.2, +34%', str_contains($flat, 'Average words: right answers 4.3, wrong'
					. ' answers 3.2 (+34%).'), $flat);
				$check('the under-10 line (P5-Q3 A) and the English line (P5-Q2 A)', str_contains($flat, 'With fewer than 10 questions a single'
					. ' tell moves a rate a lot') && str_contains($flat, 'These checks are for English; a letter with an accent splits a word.'),
					$flat);
				$check('a title\'s markup is shown as text, never drawn', str_contains($part, 'What does &lt;b&gt;justification&lt;/b&gt; declare?')
					&& !str_contains($part, '<b>justification</b>'), $part);
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'QC-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-qc-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\AQC-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-quiz-check.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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
$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();
$ids = "'zqqc', 'zqq1', 'zqq2', 'zqq3', 'zqq4'";

$clear = static function () use ($pdo, $ids): void
	{
	$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()"
		. " AND table_name LIKE 'm\\_zqq%'")->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id IN ({$ids})");
		}

	$pdo->exec("DELETE FROM modules WHERE id IN ({$ids})");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqq%'");
	};

try
	{
	$clear();
	$writeModule($mods . DIRECTORY_SEPARATOR . QC_MODULE, $moduleOf(QC_MODULE));

	foreach (QC_REFUSED as $id => $variant)
		{
		$writeModule($mods . DIRECTORY_SEPARATOR . $id, $moduleOf($id, $variant));
		}

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Quiz check', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(QC_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@qc.local', 'Owen Owner', true);
	$tess = $person('tess@qc.local', 'Tess Teacher', false);
	$ctx  = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'tess' => $tess];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('zqqc was not accepted and switched on (or a refused one was let in), so the part cannot be tried');
		}

	$pdo->prepare('INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, NOW())')
		->execute([$a, 'Quiz check project', '', $owen]);
	$course = (int) $pdo->lastInsertId();

	$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
		. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $course, $tess, $keys['lead']]);

	foreach (['lead', 'full'] as $role)
		{
		$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], QC_MODULE . '.teach']);
		}

	$ctx += ['course' => $course];

	foreach (['fill', 'draw'] as $stage)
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
	$check('nothing left: no zqqc or zqq1-4 table, module row or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqq%'") === 0
		&& (int) $one("SELECT COUNT(*) FROM modules WHERE id IN ({$ids})") === 0 && !is_dir($tmp));
	}

echo 'QC ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
