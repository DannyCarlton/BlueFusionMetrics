<?php
declare(strict_types=1);

/**
 * M2 self-test, part 3, section IP (M2 Part 6 step 6a, M2-Q11 A, P6-Q1 to Q5
 * A): module.json's `import`, `{part import}` and core's "Import questions"
 * page, tried with a throwaway module before Learning uses them; then
 * Learning's own declaration. Check names start IP.
 *
 *   accept  (child) zqim accepted and switched on; five others refused at
 *           upload, each by its words: zqi1 says `import` with no
 *           `quiz_check`; zqi2's choice action fills its question with
 *           `with` instead of `beside`; zqi3 names the quiz's add as the
 *           question's; zqi4 places the part on a page that is not about a
 *           quiz; zqi5 places the part and says no `import`
 *   teach   (child, Tess: Lead, both actions' `allow`) a quiz in each of two
 *           projects and a question in the first, through the page forms;
 *           the quiz's page draws "Import questions" to the quiz row's own
 *           address; the import page: the quiz's title escaped, its count of
 *           questions, the upload form posting to itself with the request
 *           secret, the way back; 404 for another table, a row that is not
 *           there, a module not drawn, and the other project's quiz at this
 *           project's address (200 at its own); step 6b's POST: the two add
 *           actions' lengths handed to the reader; a quiz JSON read and kept
 *           (the page says what came in and what did not, by line; the
 *           record is Tess's alone; the quiz unchanged); a GIFT bank's
 *           categories; refused with 422: a DOCTYPE, 141 questions, a file
 *           over 5 MB, no file, one that did not arrive by upload, one PHP
 *           found too large
 *   review  (child, Tess; step 6c) a GIFT bank of two categories read: the
 *           review's tick boxes (all ticked), what would come in and where,
 *           the questions with their choices, the writing checks for them
 *           and for the whole quiz after, no "imported before"; "Look
 *           again" with one category; a confirm with none ticked (422); a
 *           token that is not kept (422); an import a field rule refuses
 *           half way (nothing written at all); the confirm of one category:
 *           its questions after the quiz's highest position, each choice
 *           beside its question, one right, each module line, core's one
 *           line and record, the kept file gone; the same confirm again (422)
 *   again   (child, Tess) the same file again: "imported before" names
 *           who, the count and the category taken; the confirm refused
 *           (422) until "Import it again" is ticked, then the other
 *           category comes in, a second record; a QuizJS pair list's review
 *           with every drawn choice shown; another project's kept file at
 *           this quiz's address (422)
 *   big     (child, Tess) the other project's quiz: an import that would
 *           number past 1000 refused before anything is written; the most
 *           an import takes (140: 200 took over 10 seconds on L830, P6-Q5 A)
 *           read and saved through the page, timed against 10 seconds (the
 *           time printed)
 *   fay     (child, Fay: Contributor, the questions' `allow` only) the quiz's
 *           page without the link; the import page 403, and its POST, with a
 *           file or a token
 *   olly    (child, Olly: not a member) the import page 404
 *
 * And, in the parent: modules-src/learn/ says `import` with add_question and
 * add_choice and places {part import} on teach-quiz.cbs (LA uploads it, so
 * ModuleCheck holds it to step 9k there); BFM Cron's ImportSweepJob removes
 * kept files past the hour and nothing younger.
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "IP <passed> <failed>". Module ids zqim and zqi1 to zqi5. Everything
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
use Bfm\Core\Modules\Import\ImportRefused;
use Bfm\Core\Modules\Import\ImportStore;
use Bfm\Core\Modules\Import\ImportSweepJob;
use Bfm\Core\Modules\ModuleAdminService;
use Bfm\Core\Modules\ModuleForms;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;

const IP_MODULE   = 'zqim';
const IP_REFUSED  = ['zqi1' => 'noqc', 'zqi2' => 'nobeside', 'zqi3' => 'wrongaction', 'zqi4' => 'wrongpage', 'zqi5' => 'noimport'];
const IP_PASSWORD = 'Right-pass-m2p6a-check';

$stages = ['accept', 'teach', 'review', 'again', 'big', 'fay', 'olly'];
$mode   = (string) ($argv[1] ?? 'main');

if ($mode !== 'main' && !in_array($mode, $stages, true))
	{
	echo 'usage: m2-import-page.php [' . implode('|', $stages) . " <context file>]\n";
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
	echo '  FAIL  IP ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-import-page');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

/**
 * The test module: quizzes, their questions and the questions' choices, with
 * `quiz_check` and `import`; a question's add needs `.teach`, a choice's
 * `.choose`. $variant makes one of the five refused.
 *
 * @return array<string, string|array<string,mixed>>
 */
$moduleOf = static function (string $id, string $variant = ''): array
	{
	$manifest = [
		'id' => $id, 'name' => 'Import test', 'version' => '1.0.0', 'core' => '0.14.0',
		'permissions' => [
			['name' => $id . '.teach', 'scope' => 'project', 'label' => 'Write quizzes', 'description' => 'Add quizzes and questions.',
				'roles' => ['lead', 'contributor']],
			['name' => $id . '.choose', 'scope' => 'project', 'label' => 'Write choices', 'description' => 'Add a question\'s choices.',
				'roles' => ['lead']],
			],
		'pages' => [
			['path' => 'quizzes', 'sheet' => 'quizzes.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Quizzes'],
			['path' => 'quiz/#', 'sheet' => 'quiz.cbs', 'kind' => 'project', 'permission' => $id . '.teach', 'title' => 'Quiz', 'row' => 'quiz'],
			],
		'quiz_check' => [
			'quiz' => 'quiz',
			'questions' => ['table' => 'question', 'of' => 'quiz', 'text' => 'title', 'order' => 'position'],
			'choices' => ['table' => 'choice', 'of' => 'question', 'text' => 'text', 'right' => 'correct'],
			],
		'import' => ['questions' => $variant === 'wrongaction' ? 'add_quiz' : 'add_question', 'choices' => 'add_choice'],
		'tables' => [
			'quiz'     => ['shows' => 'title', 'label' => 'Quiz', 'plural' => 'Quizzes', 'fields' => ['title' => ['label' => 'Title']]],
			'question' => ['shows' => 'title', 'label' => 'Question', 'plural' => 'Questions', 'names' => ['quiz' => 'quiz'],
				'fields' => ['title' => ['label' => 'Question'], 'position' => ['label' => 'Position']]],
			'choice'   => ['shows' => 'text', 'label' => 'Choice', 'plural' => 'Choices', 'names' => ['question' => 'question'],
				'fields' => ['text' => ['label' => 'Choice'], 'correct' => ['label' => 'Right answer']]],
			],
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

	if ($variant === 'noimport')
		{
		unset($manifest['import']);
		}

	$choiceFrom = $variant === 'nobeside' ? "    with    question = \$at.id\n" : "    beside  question\n";

	return [
		'module.json' => $manifest,
		'install.cbs' => "{table quiz\n    title     text 200\n    course    project\n}\n\n"
			. "{table question\n    quiz      id\n    title     text 500\n    position  count\n    course    project\n}\n\n"
			. "{table choice\n    question  id\n    text      text 500\n    correct   flag\n    course    project\n}\n",
		'actions.cbs' => "{action add_quiz\n    kind    add\n    table   quiz\n    fields  title\n    with    course = \$project.id\n"
			. "    allow   {$id}.teach\n    log     {$id}.quiz.added\n}\n\n"
			. "{action add_question\n    kind    add\n    table   question\n    fields  title, position\n    with    quiz = \$at.id\n"
			. "    with    course = \$project.id\n    allow   {$id}.teach\n    log     {$id}.question.added\n}\n\n"
			. "{action add_choice\n    kind    add\n    table   choice\n    fields  text, correct\n" . $choiceFrom
			. "    with    course = \$project.id\n"
			. "    allow   {$id}.choose\n    log     {$id}.choice.added\n}\n\n"
			. "{field quiz.title\n    required\n    length  2 200\n}\n\n"
			. "{field question.title\n    required\n    length  2 500\n}\n\n"
			. "{field question.position\n    between 0 1000\n}\n\n"
			. ($variant === 'nobeside' ? '' : "{field choice.question\n    one_of  question\n}\n\n")
			. "{field choice.text\n    required\n    length  1 500\n}\n",
		'pages/quizzes.cbs' => "{page project}<h2>Quizzes</h2>\n" . ($variant === 'wrongpage' ? "{part import}\n" : '')
			. "{part form add_quiz}\n{/page}\n",
		'pages/quiz.cbs' => "{page project}<h2>Quiz</h2>\n" . ($variant === 'wrongpage' ? '' : "{part import}\n")
			. "<h3>Add a question</h3>\n{part form add_question}\n{/page}\n",
		];
	};

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods'], $ctx['owen']))
		{
		echo 'IP-' . $mode . " 0 1\n";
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
					$done = $admin($as($a, (int) $ctx['owen'], $mods))->accept($id, IP_PASSWORD, '192.0.2.10');

					return 'ACCEPTED ' . json_encode($done);
					}
				catch (\Throwable $e)
					{
					return $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
					}
				};

			$got = $said(IP_MODULE);
			$check('the Modules page\'s service accepts zqim (`import` in module.json, {part import} on its quiz page)',
				str_starts_with($got, 'ACCEPTED ') && str_contains($got, '"id":"' . IP_MODULE . '"'), $got);
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods))->switchOn(IP_MODULE) === true);

			$want = [
				'zqi1' => ['`import` with no `quiz_check`', '`import` brings questions into the tables `quiz_check` names, so module.json needs'
					. ' `quiz_check` too.'],
				'zqi2' => ['a choice action filling its question by `with`, not `beside`', 'zqi2/module.json: `import` `choices` is `add_choice`,'
					. ' which must say `beside question`'],
				'zqi3' => ['the quiz\'s own add named as the question\'s', 'zqi3/module.json: `import` `questions` is `add_quiz` (kind `add`, on'
					. ' `quiz`); it must be an `add` on `question`'],
				'zqi4' => ['the part on a page that is not about a quiz', 'zqi4/module.json: `pages` `quizzes` places {part import}; it goes only'
					. ' on a project page whose `row` is `quiz`'],
				'zqi5' => ['the part placed with no `import` in module.json', 'zqi5/module.json: `pages` `quiz/#` places {part import}, and'
					. ' module.json says no `import`'],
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
			require_once $basePath . '/core/pages/module-import.php';

			$who  = ['teach' => 'tess', 'review' => 'tess', 'again' => 'tess', 'big' => 'tess', 'fay' => 'fay', 'olly' => 'olly'][$mode];
			// One child is one stage: the site's sheet engine keeps the rows it read for the whole process.
			$c    = $as($a, (int) $ctx[$who], $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['course'];
			$P2   = (int) $ctx['other'];

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-import-page'];
			$req    = static function (string $method, int $project, string $path, array $post = []) use ($app, $server): Request
				{
				return (new Request($method, '/projects/' . $project . '/' . IP_MODULE . '/' . $path, [], $method === 'POST' ? $post : [],
					['REQUEST_METHOD' => $method] + $server, [], $app))->withRouteParams(['id' => (string) $project, 'module' => IP_MODULE,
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
			$send = static fn (int $project, string $path, string $action, array $fields): array => $hit(static fn (): Response
				=> module_post_project($req('POST', $project, $path, [ModuleForms::ACTION_FIELD => $action, ModuleForms::OCCURRENCE_FIELD => '1']
				+ $fields), $deps));
			$page = static fn (int $project, string $path): array => $hit(static fn (): Response => module_page_project($req('GET', $project,
				$path), $deps));
			$import = static fn (int $project, string $module, string $table, int $row): array => $hit(static fn (): Response
				=> module_import_page((new Request('GET', '/projects/' . $project . '/rows/' . $module . '/' . $table . '/' . $row . '/import',
				[], [], ['REQUEST_METHOD' => 'GET'] + $server, [], $app))->withRouteParams(['id' => (string) $project, 'module' => $module,
				'table' => $table, 'row' => (string) $row]), $deps));
			$text = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' '
				. substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($r['body']))), 0, 600);
			$newest = static function (string $table) use ($pdo, $a): int
				{
				$s = $pdo->prepare('SELECT COALESCE(MAX(id), 0) FROM m_zqim_' . $table . ' WHERE account_id = ?');
				$s->execute([$a]);

				return (int) $s->fetchColumn();
				};
			$address = '/projects/' . $P . '/rows/' . IP_MODULE . '/quiz/';

			if ($mode === 'teach')
				{
				$r  = $send($P, 'quizzes', 'add_quiz', ['f_title' => 'Creeds & <councils>']);
				$Q  = $newest('quiz');
				$r2 = $send($P2, 'quizzes', 'add_quiz', ['f_title' => 'Other course quiz']);
				$Q2 = $newest('quiz');
				$check('a quiz in each project, through the Quizzes page\'s form (303 each)', $r['status'] === 303 && $r2['status'] === 303
					&& $Q > 0 && $Q2 > $Q, $text($r) . ' | ' . $text($r2));

				$r = $send($P, 'quiz/' . $Q, 'add_question', ['f_title' => 'Who called the council of 325?', 'f_position' => '1']);
				$check('a question added on the quiz\'s page (303)', $r['status'] === 303 && $newest('question') > 0, $text($r));

				$r = $page($P, 'quiz/' . $Q);
				$check('the quiz\'s page draws "Import questions", linked to the quiz row\'s own address',
					$r['status'] === 200 && preg_match('~<p class="module-import"><a href="[^"]*' . preg_quote($address . $Q, '~')
					. '/import">Import questions</a>~', $r['body']) === 1, $text($r));

				$r    = $import($P, IP_MODULE, 'quiz', $Q);
				$body = $r['body'];
				$flat = html_entity_decode(trim((string) preg_replace('/\s+/', ' ', strip_tags($body))), ENT_QUOTES | ENT_HTML5, 'UTF-8');
				$check('the import page draws (200) inside the project\'s frame, headed "Import questions"', $r['status'] === 200
					&& str_contains($body, '<h2>Import questions</h2>'), $text($r));
				$check('... naming the quiz by its title, escaped, and the module, and how many questions it holds now (1)',
					str_contains($body, 'Creeds &amp; &lt;councils&gt;') && !str_contains($body, '<councils>')
					&& str_contains($flat, '(Import test), which holds 1 question now.'), $flat);
				$check('... the four kinds it reads, the four choices and one right, 5 MB and 140 questions, nothing saved before the review',
					str_contains($flat, 'Your quiz JSON:') && str_contains($flat, 'A CSV of questions:') && str_contains($flat, 'A QuizJS pair list:')
					&& str_contains($flat, 'Moodle GIFT or Moodle XML:') && str_contains($flat, 'exactly four choices, one of them right')
					&& str_contains($flat, 'At most 5 MB and 140 questions at a time.')
					&& str_contains($flat, 'Nothing is saved until you have looked over what was read and confirmed it.'), $flat);
				$check('... an upload form posting to the page\'s own address, with the request secret and one file field',
					preg_match('~<form method="post" action="[^"]*' . preg_quote($address . $Q, '~') . '/import" enctype="multipart/form-data"~', $body)
					=== 1 && str_contains($body, 'name="_csrf"') && str_contains($body, '<input class="form-control" type="file" id="import_source" name="source"'), $body);
				$check('... and the way back to the quiz\'s own page', preg_match('~href="[^"]*/projects/' . $P . '/' . IP_MODULE . '/quiz/' . $Q
					. '">Back to the quiz</a>~', $body) === 1, $body);

				$check('another table of the module at the address (its questions) is 404', $import($P, IP_MODULE, 'question', $newest('question'))['status']
					=== 404);
				$check('a quiz that is not there is 404', $import($P, IP_MODULE, 'quiz', $Q2 + 1000)['status'] === 404);
				$check('a module not drawn here (zqi1, refused) is 404', $import($P, 'zqi1', 'quiz', $Q)['status'] === 404);
				$check('the other project\'s quiz at this project\'s address is 404', $import($P, IP_MODULE, 'quiz', $Q2)['status'] === 404);
				$check('... and 200 at its own project\'s address, holding 0 questions', ($o = $import($P2, IP_MODULE, 'quiz', $Q2))['status'] === 200
					&& str_contains(strip_tags($o['body']), 'which holds 0 questions now'), $text($o));

				// ---- step 6b: the POST reads the upload and keeps it for the review (6c)
				$imp = $deps->modulePages()->importPage($P, IP_MODULE, 'quiz', $Q);
				$check('6b the two add actions\' lengths go to the reader: a question 2 to 500 characters, a choice 1 to 500 (field rules and columns)',
					($imp['lengths'] ?? null) === ['question' => [2, 500], 'choice' => [1, 500]] && ($imp['project'] ?? null) === $P,
					json_encode($imp['lengths'] ?? null));

				$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-ip-post-' . bin2hex(random_bytes(4));
				mkdir($tmpDir, 0775, true);
				$store  = ImportStore::forPackage($basePath);
				$tokens = [];
				$flatOf = static fn (array $r): string => html_entity_decode(trim((string) preg_replace('/\s+/', ' ', strip_tags($r['body']))),
					ENT_QUOTES | ENT_HTML5, 'UTF-8');
				$take   = static function (string $name, string $bytes) use ($hit, $deps, $imp, $tmpDir, &$tokens): array
					{
					$path = $tmpDir . DIRECTORY_SEPARATOR . bin2hex(random_bytes(4));
					file_put_contents($path, $bytes);
					$r = $hit(static fn (): Response => module_import_take($deps, $imp, $path, $name));

					if (preg_match('~data-import-token="([0-9a-f]{32})"~', $r['body'], $m) === 1)
						{
						$tokens[] = $m[1];
						$r['token'] = $m[1];
						}

					return $r;
					};
				$held = static function () use ($pdo, $a, $Q): int
					{
					$s = $pdo->prepare('SELECT COUNT(*) FROM m_zqim_question WHERE account_id = ? AND quiz = ?');
					$s->execute([$a, $Q]);

					return (int) $s->fetchColumn();
					};

				try
					{
					$json = '{"title": "Week <1>", "questions": [' . "\n"
						. '{"question": "Who wrote Romans?", "options": ["Paul", "Peter", "John", "James"], "correct": 0},' . "\n"
						. '{"question": "Three <only>", "options": ["a", "b", "c"], "correct": 1}' . "\n" . ']}';
					$r    = $take('week 1.json', $json);
					$flat = $flatOf($r);
					$check('6b a quiz JSON read (200): "What was read from week 1.json", as your quiz JSON with its title, 1 question can come in, 1 cannot',
						$r['status'] === 200 && isset($r['token']) && str_contains($flat, 'What was read from week 1.json')
						&& str_contains($flat, 'Read as your quiz JSON: Week <1>. 1 question can come in; 1 cannot.'), $flat);
					$check('... the file\'s words escaped (the title, the refused question)', str_contains($r['body'], 'Week &lt;1&gt;')
						&& !str_contains($r['body'], 'Week <1>') && !str_contains($r['body'], '<only>'), $r['body']);
					$check('... each one not brought in by its place, text and reason: Question 2 (line 3) ("Three <only>"): 3 choices; ...',
						str_contains($flat, 'Question 2 (line 3) ("Three <only>"): 3 choices; a question needs exactly four.'), $flat);
					$check('... saying nothing has been saved, the upload form drawn again', str_contains($flat, 'Nothing has been saved to the quiz.')
						&& str_contains($r['body'], 'name="source"'), $flat);
					$rec = $store->find((string) ($r['token'] ?? ''), $a, (int) $ctx['tess']);
					$check('6b the file and what was read kept under its token for the review: this account, Tess, the project, the module, the'
						. ' quiz, the name, its size and SHA-256', is_array($rec) && $rec['project'] === $P && $rec['module'] === IP_MODULE
						&& $rec['quiz'] === $Q && $rec['name'] === 'week 1.json' && $rec['bytes'] === strlen($json)
						&& $rec['sha256'] === hash('sha256', $json) && $store->bytes((string) $r['token']) === $json
						&& count($rec['read']['questions']) === 1 && count($rec['read']['refused']) === 1, json_encode($rec));
					$check('... found for nobody else (Fay; another account)', $store->find((string) ($r['token'] ?? ''), $a, (int) $ctx['fay']) === null
						&& $store->find((string) ($r['token'] ?? ''), $a + 1, (int) $ctx['tess']) === null);
					$check('6b nothing saved to the quiz: it still holds 1 question', $held() === 1);

					$r    = $take('bank.gift', "\$CATEGORY: \$course\$/top/Unit 1\n\nQ one? {=a ~b ~c ~d}\n\n\$CATEGORY: \$course\$/top/Unit 2\n\n"
						. "Q two? {=a ~b ~c ~d}\n\nQ three? {=a ~b ~c}\n");
					$flat = $flatOf($r);
					$check('6b a GIFT bank (200): its categories with their counts', $r['status'] === 200 && str_contains($flat, 'Read as Moodle GIFT.')
						&& str_contains($flat, 'Categories Unit 1: 1 can come in Unit 2: 1 can come in, 1 cannot'), $flat);

					$r = $take('evil.xml', "<?xml version=\"1.0\"?>\n<!DOCTYPE quiz [<!ENTITY x SYSTEM \"file:///C:/Windows/win.ini\">]>\n<quiz>&x;</quiz>");
					$check('6b an XML file with a DOCTYPE refused above the form (422), nothing kept', $r['status'] === 422 && !isset($r['token'])
						&& str_contains($flatOf($r), 'The XML file declares a DOCTYPE, which Moodle never writes'), $flatOf($r));

					$many = '';

					for ($i = 1; $i <= 141; $i++)
						{
						$many .= 'Question ' . $i . " {=r ~a ~b ~c}\n\n";
						}

					$r = $take('many.gift', $many);
					$check('6b 141 questions with no categories refused (422): at most 140, split the file', $r['status'] === 422
						&& str_contains($flatOf($r), 'The file holds 141 questions that could come in; at most 140 can be imported at once.'), $flatOf($r));

					$r = $take('big.csv', "question,right,wrong,wrong,wrong\n" . str_repeat('x', 5242880));
					$check('6b a file over 5 MB refused before it is read (422)', $r['status'] === 422 && str_contains($flatOf($r),
						'The file is larger than 5 MB, the most that can be imported at once.'), $flatOf($r));
					$check('... and the page says 5 MB and 140 questions', str_contains($flatOf($r), 'At most 5 MB and 140 questions at a time.'));

					$path = $tmpDir . DIRECTORY_SEPARATOR . 'not-uploaded.json';
					file_put_contents($path, $json);
					$post = static fn (array $files): array => $hit(static fn (): Response => module_import_read(new Request('POST', '/projects/'
						. $P . '/rows/' . IP_MODULE . '/quiz/' . $Q . '/import', [], [], ['REQUEST_METHOD' => 'POST'] + $server, [], $app,
						['id' => (string) $P, 'module' => IP_MODULE, 'table' => 'quiz', 'row' => (string) $Q], $files), $deps));
					$r = $post([]);
					$check('6b the POST with no file: 422, "Choose one file to import."', $r['status'] === 422
						&& str_contains($flatOf($r), 'Choose one file to import.'), $text($r));
					$r = $post(['source' => ['name' => 'q.json', 'type' => 'application/json', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => 9]]);
					$check('6b the POST naming a file on the server that did not arrive by upload: 422, never read', $r['status'] === 422
						&& str_contains($flatOf($r), 'The file did not arrive whole. Try again.') && !str_contains($r['body'], 'data-import-token'),
						$text($r));
					$r = $post(['source' => ['name' => 'q.json', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 0]]);
					$check('6b the POST of a file PHP found too large: 422, the most that can be imported', $r['status'] === 422
						&& str_contains($flatOf($r), 'The file is larger than 5 MB'), $text($r));
					$check('6b still nothing saved to the quiz', $held() === 1);
					}
				finally
					{
					foreach ($tokens as $t)
						{
						$store->remove($t);
						}

					foreach (glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f)
						{
						@unlink($f);
						}

					@rmdir($tmpDir);
					}

				file_put_contents((string) $argv[2], json_encode($ctx + ['quiz' => $Q, 'quiz2' => $Q2]));
				}
			elseif (in_array($mode, ['review', 'again', 'big'], true))
				{
				// ---- step 6c: the review and the confirm
				$Q      = (int) $ctx['quiz'];
				$Q2     = (int) $ctx['quiz2'];
				$store  = ImportStore::forPackage($basePath);
				$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-ip-6c-' . bin2hex(random_bytes(4));
				mkdir($tmpDir, 0775, true);
				$tokens = [];
				$flatOf = static fn (array $r): string => html_entity_decode(trim((string) preg_replace('/\s+/', ' ', strip_tags($r['body']))),
					ENT_QUOTES | ENT_HTML5, 'UTF-8');
				$takeAt = static function (int $project, int $quiz, string $name, string $bytes) use ($hit, $deps, $tmpDir, &$tokens): array
					{
					$imp  = $deps->modulePages()->importPage($project, IP_MODULE, 'quiz', $quiz);
					$path = $tmpDir . DIRECTORY_SEPARATOR . bin2hex(random_bytes(4));
					file_put_contents($path, $bytes);
					$r = $hit(static fn (): Response => module_import_take($deps, $imp, $path, $name));

					if (preg_match('~data-import-token="([0-9a-f]{32})"~', $r['body'], $m) === 1)
						{
						$tokens[] = $m[1];
						$r['token'] = $m[1];
						}

					return $r;
					};
				$postAt = static fn (int $project, int $quiz, array $post): array => $hit(static fn (): Response => module_import_read(
					new Request('POST', '/projects/' . $project . '/rows/' . IP_MODULE . '/quiz/' . $quiz . '/import', [], $post,
					['REQUEST_METHOD' => 'POST'] + $server, [], $app, ['id' => (string) $project, 'module' => IP_MODULE, 'table' => 'quiz',
					'row' => (string) $quiz], []), $deps));
				$rowsOf = static function (int $quiz) use ($pdo, $a): array
					{
					$s = $pdo->prepare('SELECT id, title, position FROM m_zqim_question WHERE account_id = ? AND quiz = ? ORDER BY position, id');
					$s->execute([$a, $quiz]);

					return $s->fetchAll(\PDO::FETCH_ASSOC);
					};
				$choicesOf = static function (array $ids) use ($pdo, $a): array
					{
					if ($ids === [])
						{
						return [];
						}

					$s = $pdo->prepare('SELECT question, text, correct, course FROM m_zqim_choice WHERE account_id = ? AND question IN ('
						. implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id');
					$s->execute(array_merge([$a], array_map('intval', $ids)));

					return $s->fetchAll(\PDO::FETCH_ASSOC);
					};
				$logged = static function (string $action) use ($pdo, $a): int
					{
					$s = $pdo->prepare('SELECT COUNT(*) FROM activity_log WHERE account_id = ? AND action = ?');
					$s->execute([$a, $action]);

					return (int) $s->fetchColumn();
					};
				$records = static function () use ($pdo, $a): array
					{
					$s = $pdo->prepare('SELECT * FROM question_imports WHERE account_id = ? ORDER BY id');
					$s->execute([$a]);

					return $s->fetchAll(\PDO::FETCH_ASSOC);
					};
				$bank = "\$CATEGORY: \$course\$/top/Unit 1\n\n::a:: Who wrote Romans? {=Paul ~Peter ~John ~James}\n\n"
					. "Which council met in 325? {=Nicaea ~Chalcedon ~Ephesus ~Trent}\n\n\$CATEGORY: \$course\$/top/Unit 2\n\n"
					. "Which book comes first? {=Genesis ~Exodus ~Leviticus ~Numbers}\n\nThree only? {=a ~b ~c}\n";

				try
					{
					if ($mode === 'review')
						{
						$r    = $takeAt($P, $Q, 'bank.gift', $bank);
						$flat = $flatOf($r);
						$tok  = (string) ($r['token'] ?? '');
						$check('6c the review (200): "Read as Moodle GIFT. 3 questions can come in; 1 cannot."', $r['status'] === 200 && $tok !== ''
							&& str_contains($flat, 'Read as Moodle GIFT. 3 questions can come in; 1 cannot.'), $text($r));
						$check('... each category with its counts and a tick box, both ticked',
							preg_match('~name="categories\[\]" value="0" checked> Unit 1: 2 can come in</label>~', $r['body']) === 1
							&& preg_match('~name="categories\[\]" value="1" checked> Unit 2: 1 can come in, 1 cannot</label>~', $r['body']) === 1,
							$r['body']);
						$check('... 3 would come in after the 1 the quiz holds; the one that cannot by its place and reason',
							str_contains($flat, '3 questions would come in, numbered after the 1 question the quiz holds now.')
							&& str_contains($flat, ': 3 choices; a question needs exactly four.'), $flat);
						$check('... the questions with their choices, the right one marked, closed (nothing drawn)',
							str_contains($r['body'], '<details class="import-questions">') && str_contains($flat, 'Who wrote Romans? Paul (the right answer) Peter John James')
							&& !str_contains($flat, '(drawn)'), $flat);
						$check('... the writing checks for the questions coming in and for the whole quiz after (its question with no choices among them)',
							str_contains($flat, 'Writing checks for the questions coming in') && substr_count($r['body'], '<section class="quiz-check">') === 2
							&& str_contains($flat, 'Writing checks for the whole quiz after the import') && str_contains($flat, 'Question 1 (Who called the council'
							. ' of 325?): no choices') && str_contains($flat, 'Out of 3 questions that can be checked.'), $flat);
						$check('... no "imported before", no "Import it again" box; buttons Import 3 questions and Look again; nothing saved yet',
							!str_contains($flat, 'imported into this quiz before') && !str_contains($r['body'], 'name="again"')
							&& str_contains($r['body'], '<button type="submit" name="step" value="confirm" class="btn btn-primary">Import 3 questions</button>')
							&& str_contains($r['body'], 'value="review" class="btn btn-secondary btn-sm">Look again with these categories</button>')
							&& str_contains($r['body'], 'name="token" value="' . $tok . '"') && count($rowsOf($Q)) === 1, $r['body']);

						$r    = $postAt($P, $Q, ['token' => $tok, 'step' => 'review', 'categories' => ['1']]);
						$flat = $flatOf($r);
						$check('6c "Look again" with Unit 2 alone: 1 would come in, Unit 1\'s box unticked, Unit 2\'s ticked', $r['status'] === 200
							&& str_contains($flat, '1 question would come in') && str_contains($r['body'], 'value="0" >')
							&& str_contains($r['body'], 'value="1" checked>') && str_contains($flat, 'Which book comes first?')
							&& !str_contains($flat, 'Who wrote Romans?'), $flat);

						$r = $postAt($P, $Q, ['token' => $tok, 'step' => 'confirm']);
						$check('6c the confirm with no category ticked: 422, nothing would come in, the review again', $r['status'] === 422
							&& str_contains($flatOf($r), 'No question would come in. Tick at least one category that holds questions.')
							&& str_contains($r['body'], 'data-import-token="' . $tok . '"') && count($rowsOf($Q)) === 1, $text($r));

						$r = $postAt($P, $Q, ['token' => str_repeat('ab', 16), 'step' => 'confirm', 'categories' => ['0']]);
						$check('6c a token that is not kept: 422, read it again', $r['status'] === 422
							&& str_contains($flatOf($r), 'is no longer kept (it is kept for an hour) or was read by someone else'), $text($r));

						// All or nothing: the second question breaks a field rule (2 to 500 characters) after the first was written.
						$was   = [count($rowsOf($Q)), $logged('zqim.question.added'), $logged('zqim.choice.added'), count($records()),
							$logged('module.questions_imported')];
						$four  = static fn (string $right): array => [['text' => $right, 'right' => true], ['text' => 'w1', 'right' => false],
							['text' => 'w2', 'right' => false], ['text' => 'w3', 'right' => false]];
						$threw = '';

						try
							{
							$deps->modulePages()->importSave($P, IP_MODULE, 'quiz', $Q, [
								['where' => 'question 1 (line 1)', 'text' => 'A sound question?', 'choices' => $four('r')],
								['where' => 'question 2 (line 2)', 'text' => 'x', 'choices' => $four('r')],
								], ['sha256' => str_repeat('0', 64), 'name' => 'half.json', 'refused' => 0, 'skipped' => 0, 'categories' => []]);
							}
						catch (ImportRefused $e)
							{
							$threw = $e->getMessage();
							}

						$check('6c an import whose second question a field rule refuses: refused naming it, and nothing written at all (the first'
							. ' question and its choices, their lines, the record, core\'s line)', str_starts_with($threw, 'Question 2 (line 2): ')
							&& str_ends_with($threw, 'Nothing was saved.') && $was === [count($rowsOf($Q)), $logged('zqim.question.added'),
							$logged('zqim.choice.added'), count($records()), $logged('module.questions_imported')], $threw . ' ' . json_encode($was));

						$r    = $postAt($P, $Q, ['token' => $tok, 'step' => 'confirm', 'categories' => ['0']]);
						$flat = $flatOf($r);
						$rows = $rowsOf($Q);
						$new  = array_slice($rows, 1);
						$ch   = $choicesOf(array_column($new, 'id'));
						$check('6c the confirm of Unit 1 (200): "Saved 2 questions and 8 choices into the quiz, numbered 2 to 3."', $r['status'] === 200
							&& str_contains($flat, 'Imported from bank.gift Saved 2 questions and 8 choices into the quiz, numbered 2 to 3.'), $text($r));
						$check('... the two questions after the quiz\'s highest position, in the file\'s order, in this quiz', count($rows) === 3
							&& array_column($new, 'title') === ['Who wrote Romans?', 'Which council met in 325?']
							&& array_map('intval', array_column($new, 'position')) === [2, 3], json_encode($rows));
						$byQ = [];

						foreach ($ch as $one)
							{
							$byQ[(int) $one['question']][] = $one;
							}

						$sound = count($ch) === 8;

						foreach ($new as $q)
							{
							$mine  = $byQ[(int) $q['id']] ?? [];
							$sound = $sound && count($mine) === 4 && array_sum(array_map('intval', array_column($mine, 'correct'))) === 1
								&& array_map('intval', array_column($mine, 'course')) === [$P, $P, $P, $P];
							}

						$check('... each with four choices beside it, one right, each with the action\'s `with` (the project)', $sound
							&& ($byQ[(int) $new[0]['id']][0]['text'] ?? '') === 'Paul' && (int) ($byQ[(int) $new[0]['id']][0]['correct'] ?? 0) === 1,
							json_encode($ch));
						$check('... each row\'s own module line: 2 more question lines and 8 choice lines', $logged('zqim.question.added') === $was[1] + 2
							&& $logged('zqim.choice.added') === $was[2] + 8);
						$s = $pdo->prepare("SELECT * FROM activity_log WHERE account_id = ? AND action = 'module.questions_imported'");
						$s->execute([$a]);
						$line = $s->fetchAll(\PDO::FETCH_ASSOC);
						$d    = json_decode((string) ($line[0]['details'] ?? ''), true);
						$check('... and core\'s one line about the quiz, naming the file, the counts and the category taken, by Tess',
							count($line) === 1 && $line[0]['target_type'] === 'zqim_quiz' && (int) $line[0]['target_id'] === $Q
							&& (int) $line[0]['project_id'] === $P && (int) $line[0]['actor_user_id'] === (int) $ctx['tess']
							&& $line[0]['target_name'] === 'Creeds & <councils>' && is_array($d) && $d['file'] === 'bank.gift' && $d['questions'] === 2
							&& $d['choices'] === 8 && $d['refused'] === 0 && $d['categories'] === ['Unit 1'] && $d['positions'] === '2-3',
							json_encode($line));
						$rec = $records();
						$check('... core\'s import record: the module, the quiz, the file\'s SHA-256 and name, Tess, the counts, the category taken',
							count($rec) === 1 && $rec[0]['module_id'] === IP_MODULE && (int) $rec[0]['quiz_id'] === $Q
							&& $rec[0]['file_sha256'] === hash('sha256', $bank) && $rec[0]['file_name'] === 'bank.gift'
							&& (int) $rec[0]['user_id'] === (int) $ctx['tess'] && (int) $rec[0]['question_count'] === 2
							&& (int) $rec[0]['choice_count'] === 8 && (int) $rec[0]['refused_count'] === 0 && (int) $rec[0]['skipped_count'] === 0
							&& json_decode((string) $rec[0]['categories'], true) === ['Unit 1'], json_encode($rec));
						$check('... the kept file removed', $store->find($tok, $a, (int) $ctx['tess']) === null && $store->bytes($tok) === null);
						$r = $postAt($P, $Q, ['token' => $tok, 'step' => 'confirm', 'categories' => ['0']]);
						$check('6c the same confirm posted again: 422, nothing more saved', $r['status'] === 422 && count($rowsOf($Q)) === 3
							&& count($records()) === 1, $text($r));
						}
					elseif ($mode === 'again')
						{
						$r    = $takeAt($P, $Q, 'bank again.gift', $bank);
						$flat = $flatOf($r);
						$tok  = (string) ($r['token'] ?? '');
						$check('6c the same file again: "imported before", by Tess, 2 questions, from Unit 1; the "Import it again" box',
							$r['status'] === 200 && $tok !== '' && preg_match('~This file was imported into this quiz before: on \d{4}-\d\d-\d\d \d\d:\d\d UTC'
							. ' by Tess Teacher, 2 questions, from the categories Unit 1\. Importing it again adds its questions a second time\.~', $flat) === 1
							&& str_contains($r['body'], '<input type="checkbox" class="form-check-input" name="again" value="1">'), $flat);
						$check('... the quiz now holding 3, and the whole quiz\'s checks drawn', str_contains($flat,
							'numbered after the 3 questions the quiz holds now.') && str_contains($flat, 'Writing checks for the whole quiz after the import'), $flat);
						$r = $postAt($P, $Q, ['token' => $tok, 'step' => 'confirm', 'categories' => ['1']]);
						$check('6c its confirm without "Import it again": 422, asking for it, nothing saved', $r['status'] === 422 && str_contains($flatOf($r),
							'This file was imported into this quiz before. Tick "Import it again" to bring its questions in once more.')
							&& count($rowsOf($Q)) === 3, $text($r));
						$r = $postAt($P, $Q, ['token' => $tok, 'step' => 'confirm', 'categories' => ['1'], 'again' => '1']);
						$rec = $records();
						$check('6c ... with it ticked: Unit 2\'s one question, numbered 4; a second record, Unit 2 taken, 1 refused', $r['status'] === 200
							&& str_contains($flatOf($r), 'Saved 1 question and 4 choices into the quiz, numbered 4 to 4.') && count($rowsOf($Q)) === 4
							&& count($rec) === 2 && json_decode((string) $rec[1]['categories'], true) === ['Unit 2'] && (int) $rec[1]['refused_count'] === 1
							&& $rec[1]['file_sha256'] === $rec[0]['file_sha256'] && $logged('module.questions_imported') === 2, $text($r));

						$pairs = "What is the capital of...?,This is the capital of what state?\nState,Capital\nArizona,Phoenix\nArkansas,Little Rock\n"
							. "California,Sacramento\nColorado,Denver\nIowa,Des Moines\n";
						$r    = $takeAt($P, $Q, 'capitals.csv', $pairs);
						$flat = $flatOf($r);
						$check('6c a QuizJS pair list\'s review: the questions open at once, every drawn choice marked (3 a question, 15), each right one',
							$r['status'] === 200 && str_contains($r['body'], '<details class="import-questions" open>')
							&& substr_count($r['body'], ' (drawn)</li>') === 15 && substr_count($r['body'], ' (the right answer)</li>') === 5
							&& str_contains($flat, 'What is the capital of Arizona? Phoenix (the right answer)')
							&& str_contains($flat, 'Each one is marked "drawn" in the list below'), $flat);

						$r   = $takeAt($P2, $Q2, 'other.gift', "Q? {=a ~b ~c ~d}\n");
						$tk2 = (string) ($r['token'] ?? '');
						$r   = $postAt($P, $Q, ['token' => $tk2, 'step' => 'confirm', 'again' => '1']);
						$check('6c a file kept for the other project\'s quiz, confirmed at this quiz\'s address: 422, nothing saved', $tk2 !== ''
							&& $r['status'] === 422 && str_contains($flatOf($r), 'is no longer kept') && count($rowsOf($Q)) === 4
							&& count($rowsOf($Q2)) === 0, $text($r));
						}
					else
						{
						$four  = static fn (string $right): array => [['text' => $right, 'right' => true], ['text' => 'w1', 'right' => false],
							['text' => 'w2', 'right' => false], ['text' => 'w3', 'right' => false]];
						$many  = [];

						for ($i = 1; $i <= 1001; $i++)
							{
							$many[] = ['where' => 'question ' . $i, 'text' => 'Question ' . $i . '?', 'choices' => $four('r')];
							}

						$threw = '';

						try
							{
							$deps->modulePages()->importSave($P2, IP_MODULE, 'quiz', $Q2, $many, ['sha256' => str_repeat('1', 64), 'name' => 'many.json',
								'refused' => 0, 'skipped' => 0, 'categories' => []]);
							}
						catch (ImportRefused $e)
							{
							$threw = $e->getMessage();
							}

						$check('6c new positions past 1000 refused before anything is written', str_contains($threw, 'numbered up to 0; 1001 more would be'
							. ' numbered past 1,000, the highest position a question can have. Nothing was saved.') && count($rowsOf($Q2)) === 0, $threw);

						$gift = '';

						$most = \Bfm\Core\Modules\Import\QuestionReader::MAX_QUESTIONS;

						for ($i = 1; $i <= $most; $i++)
							{
							$gift .= 'Which number is question ' . $i . '? {=Number ' . $i . ' ~Number ' . ($i + 1000) . ' ~Number ' . ($i + 2000)
								. ' ~Number ' . ($i + 3000) . "}\n\n";
							}

						$r   = $takeAt($P2, $Q2, 'the most.gift', $gift);
						$tok = (string) ($r['token'] ?? '');
						$check('6c the most an import takes (' . $most . ') read for the other project\'s quiz (200)', $most === 140 && $r['status'] === 200
							&& $tok !== '' && str_contains($flatOf($r), $most . ' questions would come in, numbered after the 0 questions the quiz holds now.'),
							$text($r));
						$t0   = microtime(true);
						$r    = $postAt($P2, $Q2, ['token' => $tok, 'step' => 'confirm']);
						$took = microtime(true) - $t0;
						$rows = $rowsOf($Q2);
						echo '  TIME IP big: ' . $most . ' questions and ' . (4 * $most) . ' choices saved through the page in ' . number_format($took, 2)
							. ' s (PHP ' . PHP_VERSION . ")\n";
						$check('6c ... saved (200): ' . $most . ' questions numbered 1 to ' . $most . ', ' . (4 * $most) . ' choices, one record',
							$r['status'] === 200 && str_contains($flatOf($r), 'Saved ' . $most . ' questions and ' . (4 * $most) . ' choices into the quiz,'
							. ' numbered 1 to ' . $most . '.') && count($rows) === $most && array_map('intval', array_column($rows, 'position')) === range(1, $most)
							&& count($choicesOf(array_column($rows, 'id'))) === 4 * $most && count($records()) === 3, $text($r));
						$check('6c ... within 10 seconds (P6-Q5 A: else the limit is lowered)', $took <= 10.0, number_format($took, 2) . ' s');
						}
					}
				finally
					{
					foreach ($tokens as $t)
						{
						$store->remove($t);
						}

					foreach (glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f)
						{
						@unlink($f);
						}

					@rmdir($tmpDir);
					}
				}
			elseif ($mode === 'fay')
				{
				$Q = (int) $ctx['quiz'];
				$r = $page($P, 'quiz/' . $Q);
				$check('Fay (the questions\' `allow`, not the choices\') sees the quiz\'s page without "Import questions"', $r['status'] === 200
					&& !str_contains($r['body'], 'Import questions') && !str_contains($r['body'], '/import"'), $text($r));
				$r = $import($P, IP_MODULE, 'quiz', $Q);
				$check('... and the import page is 403 for her', $r['status'] === 403, $text($r));
				$r = $hit(static fn (): Response => module_import_read(new Request('POST', '/projects/' . $P . '/rows/' . IP_MODULE . '/quiz/' . $Q
					. '/import', [], [], ['REQUEST_METHOD' => 'POST'] + $server, [], $app, ['id' => (string) $P, 'module' => IP_MODULE, 'table' => 'quiz',
					'row' => (string) $Q], []), $deps));
				$check('... and so is its POST, before any file is looked at', $r['status'] === 403, $text($r));
				$r = $hit(static fn (): Response => module_import_read(new Request('POST', '/projects/' . $P . '/rows/' . IP_MODULE . '/quiz/' . $Q
					. '/import', [], ['token' => str_repeat('cd', 16), 'step' => 'confirm'], ['REQUEST_METHOD' => 'POST'] + $server, [], $app,
					['id' => (string) $P, 'module' => IP_MODULE, 'table' => 'quiz', 'row' => (string) $Q], []), $deps));
				$check('... and its confirm (6c), before any token is looked at', $r['status'] === 403, $text($r));
				}
			else
				{
				$r = $import($P, IP_MODULE, 'quiz', (int) $ctx['quiz']);
				$check('Olly, not a member, gets 404 for the import page (the project is not his to see)', $r['status'] === 404, $text($r));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'IP-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-ip-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\AIP-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-import-page.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

// Step 6c: BFM Cron's sweep of kept files (ImportSweepJob, hourly): older than the hour go, younger stay.
$sweepDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-ip-sweep-' . bin2hex(random_bytes(4));
mkdir($sweepDir, 0775, true);
$oldTok = bin2hex(random_bytes(16));
$newTok = bin2hex(random_bytes(16));

foreach ([$oldTok => time() - ImportStore::MAX_AGE - 60, $newTok => time()] as $tk => $when)
	{
	foreach (['upload', 'json'] as $ext)
		{
		file_put_contents($sweepDir . DIRECTORY_SEPARATOR . $tk . '.' . $ext, 'x');
		touch($sweepDir . DIRECTORY_SEPARATOR . $tk . '.' . $ext, $when);
		}
	}

$sweepJob = new ImportSweepJob(new ImportStore($sweepDir));
$said     = $sweepJob->run(30);
$check('6c BFM Cron\'s ImportSweepJob (hourly): a kept file past the hour removed, both its parts, a younger one kept',
	$sweepJob->name() === 'modules.imports' && $sweepJob->everySeconds() === 3600 && $said === 'Deleted 2 old question files nobody confirmed.'
	&& !is_file($sweepDir . DIRECTORY_SEPARATOR . $oldTok . '.upload') && is_file($sweepDir . DIRECTORY_SEPARATOR . $newTok . '.upload'), $said);
$check('... and services.php adds it to BFM Cron\'s jobs', str_contains((string) @file_get_contents($basePath . '/core/services.php'),
	'$jobs->add(new \\Bfm\\Core\\Modules\\Import\\ImportSweepJob(\\Bfm\\Core\\Modules\\Import\\ImportStore::forPackage('));

foreach (glob($sweepDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f)
	{
	@unlink($f);
	}

@rmdir($sweepDir);

// Learning's own declaration (LA uploads it; ModuleCheck step 9k holds it there).
$learn = json_decode((string) @file_get_contents($basePath . '/modules-src/learn/module.json'), true);
$check('Learning says `import`: add_question for a question, add_choice for each of its choices',
	($learn['import'] ?? null) === ['questions' => 'add_question', 'choices' => 'add_choice'], json_encode($learn['import'] ?? null));
$check('Learning places {part import} on the quiz\'s teacher page', str_contains((string) @file_get_contents($basePath
	. '/modules-src/learn/pages/teach-quiz.cbs'), '{part import}'));

$c   = $services();
$pdo = $c->get(\PDO::class);

$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
	{
	$s = $pdo->prepare($sql);
	$s->execute($p);
	return $s;
	};
$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();
$ids = "'zqim', 'zqi1', 'zqi2', 'zqi3', 'zqi4', 'zqi5'";

$clear = static function () use ($pdo, $ids): void
	{
	$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()"
		. " AND (table_name LIKE 'm\\_zqim%' OR table_name LIKE 'm\\_zqi_\\_%')")->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules', 'question_imports'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id IN ({$ids})");
		}

	$pdo->exec("DELETE FROM modules WHERE id IN ({$ids})");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqim.%' OR permission LIKE 'zqi_.%'");
	};

try
	{
	$clear();
	$writeModule($mods . DIRECTORY_SEPARATOR . IP_MODULE, $moduleOf(IP_MODULE));

	foreach (IP_REFUSED as $id => $variant)
		{
		$writeModule($mods . DIRECTORY_SEPARATOR . $id, $moduleOf($id, $variant));
		}

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Import page', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(IP_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@ip.local', 'Owen Owner', true);
	$tess = $person('tess@ip.local', 'Tess Teacher', false);
	$fay  = $person('fay@ip.local', 'Fay Helper', false);
	$olly = $person('olly@ip.local', 'Olly Outsider', false);
	$ctx  = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'tess' => $tess, 'fay' => $fay, 'olly' => $olly];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('zqim was not accepted and switched on (or a refused one was let in), so the page cannot be tried');
		}

	$project = static function (string $name) use ($pdo, $a, $owen): int
		{
		$pdo->prepare('INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, NOW())')
			->execute([$a, $name, '', $owen]);

		return (int) $pdo->lastInsertId();
		};
	$course = $project('Import project');
	$other  = $project('Other project');

	foreach ([[$course, $tess, 'lead'], [$other, $tess, 'lead'], [$course, $fay, 'contributor']] as [$p, $u, $role])
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $p, $u, $keys[$role]]);
		}

	// A Limit holds a project permission too: the Full Limit (everyone's here) gets both, each project role its own.
	foreach ([['lead', 'teach'], ['contributor', 'teach'], ['lead', 'choose'], ['full', 'teach'], ['full', 'choose']] as [$role, $perm])
		{
		$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], IP_MODULE . '.' . $perm]);
		}

	$ctx += ['course' => $course, 'other' => $other];

	foreach (['teach', 'review', 'again', 'big', 'fay', 'olly'] as $stage)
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
	$check('nothing left: no zqim or zqi1-5 table, module row or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND (table_name LIKE 'm\\_zqim%' OR table_name LIKE 'm\\_zqi_\\_%')") === 0
		&& (int) $one("SELECT COUNT(*) FROM modules WHERE id IN ({$ids})") === 0 && !is_dir($tmp));
	}

echo 'IP ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
