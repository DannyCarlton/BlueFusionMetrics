<?php
declare(strict_types=1);

/**
 * M1 self-test, section BC (M1 Part 15 step 25g; M1-P15-QUESTIONS-PROPOSED.md,
 * P15-Q3 A, Q10 A, Q11 A): behaviors and `post` on real pages, through the
 * real page functions module_page_project and module_post_project, in a
 * throwaway account with module zqbp accepted through the Modules page's
 * own service (its tables built by the site) and switched on.
 *
 *   page      (child `learner`, Robin) the take page of a project, a
 *             hidden-answer quiz declaring reveal, step, requeue and post:
 *             the wrapper, the JSON block (requeue reads f_knew), behaviors.js;
 *             reveal's controls drawn hidden for no script; one `report` form
 *             beside each of this project's questions, in order, each carrying
 *             its question's id in _beside and none of another project's; each
 *             drawn as one press (P15-Q11 A): a button per choice sending
 *             f_knew, no Save button, the label as the legend
 *   beside    a `report` sent as behaviors.js sends it ("Accept:
 *             application/json"): 200 {ok: true, message: "Saved."}, the row
 *             saved for the question it was beside, the page's project in
 *             `course`, the reader as owner, one log line; the same post the
 *             ordinary way: 303 back to the page. Refused, nothing written:
 *             a question of another project the reader can see (404, no form
 *             beside it on this page), one that does not exist (404), an id
 *             that is not a number (404); a choice not on the list and none at
 *             all, each 422 {ok: false, messages}
 *   words     the site's words refusing in JSON: the sitting's `finish`
 *             (at_least 600 seconds) sent at once is 422 {ok: false,
 *             messages: ["Too soon: ..."]}, the row unchanged and no line;
 *             once the row is aged past it, 200 {ok: true}, finished, one
 *             line. The sitting's page draws `finish` (a set form of one flag)
 *             as one button
 *
 * Run by bin/m1-selftest.php in a process of its own; prints FAIL lines and,
 * last, "BC <passed> <failed>". The engine holds one reader a process, and
 * accepting registers the checking host, so the accept and the learner are
 * children (this file run again). Module id zqbp; everything is removed at
 * the end, and anything a crashed run left is removed first.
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
use Bfm\Core\Http\BadRequest;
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

const BC_MODULE   = 'zqbp';
const BC_PASSWORD = 'Right-pass-25g';

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'accept', 'learner'], true))
	{
	echo "usage: m1-behaviors-pages.php [accept|learner <context file>]\n";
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
	echo '  FAIL  BC ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
	};

$rmTree = static function (string $dir): void
	{
	if (!is_dir($dir))
		{
		return;
		}

	$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
		\RecursiveIteratorIterator::CHILD_FIRST);

	foreach ($it as $f)
		{
		$f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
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

$as = static function (int $a, int $user, string $mods) use ($services): Container
	{
	$c = $services();
	$c->value('modules.dir', $mods);
	$tenant = $c->get(TenantContext::class);
	$tenant->bind($a);
	$sessions  = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm1-behaviors-pages');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

/**
 * Module zqbp: a hidden-answer quiz on a project page (questions written by
 * the test, answers owned and each saved beside its question), and a sitting
 * finished no sooner than 600 seconds after it was started.
 *
 * @return array<string, string|array<string,mixed>>
 */
$zqbp = static function (): array
	{
	return [
		'module.json' => [
			'id' => BC_MODULE, 'name' => 'Behaviors pages test', 'version' => '1.0.0', 'core' => '0.14.0',
			'permissions' => [
				['name' => 'zqbp.take', 'scope' => 'project', 'label' => 'Take quizzes', 'description' => 'Take quizzes.'],
				['name' => 'zqbp.write', 'scope' => 'project', 'label' => 'Write quizzes', 'description' => 'Write quizzes.'],
				],
			'pages' => [
				['path' => 'take', 'sheet' => 'take.cbs', 'kind' => 'project', 'permission' => 'zqbp.take', 'title' => 'Take the quiz'],
				['path' => 'sitting/#', 'sheet' => 'sitting.cbs', 'kind' => 'project', 'permission' => 'zqbp.take', 'title' => 'Sitting',
					'row' => 'sitting'],
				],
			'log' => [
				['name' => 'zqbp.question.added', 'says' => 'added a question'],
				['name' => 'zqbp.answer.added', 'says' => 'answered'],
				['name' => 'zqbp.sitting.finished', 'says' => 'finished {thing}'],
				],
			'tables' => [
				'question' => ['shows' => 'title', 'fields' => ['title' => ['label' => 'Question'], 'position' => ['label' => 'Position']]],
				'answer'   => ['fields' => ['knew' => ['label' => 'Did you know it?']]],
				'sitting'  => ['shows' => 'label', 'fields' => ['finished' => ['label' => 'Finished']]],
				],
			],
		'install.cbs' => "{table question\n    title     text 200\n    position  count\n    course    project\n}\n\n"
			. "{table answer\n    owned\n    question  id\n    knew      text 3\n    course    project\n}\n\n"
			. "{table sitting\n    owned\n    label     text 50\n    finished  flag\n    course    project\n}\n",
		'actions.cbs' => "{action add_question kind add table question fields title, position with course = \$project.id"
			. " allow zqbp.write log zqbp.question.added}\n\n"
			. "{action report\n    kind    add\n    table   answer\n    fields  knew\n    beside  question\n"
			. "    with    course = \$project.id\n    allow   zqbp.take\n    log     zqbp.answer.added\n}\n\n"
			. "{action finish\n    kind    set\n    table   sitting\n    fields  finished\n    allow   zqbp.take\n    rows    own\n"
			. "    log     zqbp.sitting.finished\n    at_least  600 seconds\n}\n\n"
			. "{field answer.question\n    one_of  question\n}\n\n"
			. "{field answer.knew\n    required\n    choices \"yes\" \"no\"\n}\n",
		'pages/take.cbs' => "{data questions from question where course = \$project.id order position}\n"
			. "{behavior reveal content \"answer\" control \"show-answer\" within \"card\"}\n"
			. "{behavior step items \"card\" progress \"count\" done \"finish\"}\n"
			. "{behavior requeue items \"card\" action report field knew values \"no\"}\n"
			. "{behavior post action report}\n"
			. "{page project}<article><h2>Quiz</h2><p class=\"count\"></p><ol>{each q in questions}<li class=\"card\"><p>{q.title}</p>"
			. "<p class=\"answer\">The answer to {q.title}.</p><p><span class=\"show-answer\">Show the answer</span></p>{part form report}</li>"
			. "{/each}</ol><div class=\"finish\"><p>That was the last one.</p></div></article>{/page}\n",
		'pages/sitting.cbs' => "{page project}<article><h2>Sitting {\$at.id}</h2>{part form finish}</article>{/page}\n",
		];
	};

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods']))
		{
		echo 'BC-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owner'], $mods))->accept(BC_MODULE, BC_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts zqbp, with its four behaviors and a beside form', ($done['id'] ?? '') === BC_MODULE,
				$why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owner'], $mods))->switchOn(BC_MODULE) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';
			require_once $basePath . '/core/pages/items.php';

			$P     = (int) $ctx['project'];
			$robin = (int) $ctx['robin'];
			$qs    = array_map('intval', (array) $ctx['questions']);
			$other = (int) $ctx['other'];
			$sit   = (int) $ctx['sitting'];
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
			$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();
			$req = static function (string $method, string $path, array $post = [], bool $asJson = false) use ($app, $P): Request
				{
				return (new Request($method, '/projects/' . $P . '/' . BC_MODULE . '/' . $path, [], $post, ['REQUEST_METHOD' => $method,
					'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm1-behaviors-pages'] + ($asJson ? ['HTTP_ACCEPT' => 'application/json']
					: []), [], $app))->withRouteParams(['id' => (string) $P, 'module' => BC_MODULE, 'path' => $path]);
				};
			$hit = static function (callable $fn): array
				{
				try
					{
					$r = $fn();

					return ['status' => $r->status, 'body' => $r->body(), 'location' => (string) $r->header('Location'),
						'type' => (string) $r->header('Content-Type'), 'json' => json_decode($r->body(), true), 'thrown' => ''];
					}
				catch (\Throwable $e)
					{
					$status = match (true)
						{
						$e instanceof NotFound   => 404,
						$e instanceof Forbidden  => 403,
						$e instanceof BadRequest => 400,
						default                  => 0,
						};

					return ['status' => $status, 'body' => '', 'location' => '', 'type' => '', 'json' => null,
						'thrown' => get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine()];
					}
				};
			$get  = static fn (string $path): array => $hit(static fn (): Response => module_page_project($req('GET', $path), $deps));
			$send = static fn (string $path, array $fields, bool $asJson = true): array => $hit(static fn (): Response => module_post_project(
				$req('POST', $path, $fields, $asJson), $deps));

			/** Each form of the page's own: its hidden fields and its markup. */
			$forms = static function (string $html): array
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

					$out[] = ['fields' => $fields, 'html' => $form];
					}

				return $out;
				};
			$button = static fn (string $form, string $name, string $value): bool => preg_match('~<button\b(?=[^>]*\btype="submit")(?=[^>]*\bname="'
				. preg_quote($name, '~') . '")(?=[^>]*\bvalue="' . preg_quote($value, '~') . '")[^>]*>~', $form) === 1;
			$answers = static fn (): int => (int) $one('SELECT COUNT(*) FROM m_zqbp_answer WHERE account_id = ?', [$a]);
			$lines   = static fn (string $action): int => (int) $one('SELECT COUNT(*) FROM activity_log WHERE account_id = ? AND action = ?',
				[$a, $action]);

			// ============================================================ page
			$r = $get('take');
			$h = $r['body'];
			$check('page: the take page draws', $r['status'] === 200, $r['thrown'] . substr($h, 0, 300));
			$check('page: ... inside the wrapper, with the data block and behaviors.js once',
				substr_count($h, '<div class="module-content" data-bfm-behaviors>') === 1
				&& substr_count($h, '<script type="application/json" data-bfm-behaviors-config>') === 1
				&& preg_match_all('~/themes/default/js/behaviors\.js\?v=[0-9a-f]{8}" defer></script>~', $h) === 1);

			$config = preg_match('~<script type="application/json" data-bfm-behaviors-config>(.*?)</script>~s', $h, $cm) === 1
				? json_decode($cm[1], true) : null;
			$check('page: ... the block reads back: four verbs, requeue on f_knew "no", post for report', is_array($config)
				&& array_keys($config) === ['version', 'reveal', 'step', 'requeue', 'post']
				&& ($config['requeue'][0]['input'] ?? null) === 'f_knew' && ($config['requeue'][0]['values'] ?? null) === ['no']
				&& ($config['post'] ?? null) === [['action' => 'report']], json_encode($config));
			$check('page: ... reveal\'s controls drawn hidden for no script, the answers shown',
				substr_count($h, '<span class="show-answer" hidden>Show the answer</span>') === count($qs)
				&& substr_count($h, '<p class="answer">The answer to ') === count($qs));

			$all    = $forms($h);
			$report = array_values(array_filter($all, static fn (array $f): bool => ($f['fields'][ModuleForms::ACTION_FIELD] ?? '') === 'report'));
			$beside = array_map(static fn (array $f): int => (int) ($f['fields'][ModuleForms::BESIDE_FIELD] ?? 0), $report);
			$check('page: one report form beside each of this project\'s questions, in order, none beside another project\'s',
				$beside === $qs && !in_array($other, $beside, true), json_encode($beside) . ' want ' . json_encode($qs));
			$check('page: ... each form inside the wrapper\'s own content (a module-form posting to the page)', $report !== []
				&& array_filter($report, static fn (array $f): bool => !str_contains($f['html'], 'module-form')) === []);

			$first = $report[0]['html'] ?? '';
			$check('page: one press (P15-Q11 A): a button per choice sending f_knew', $button($first, 'f_knew', 'yes')
				&& $button($first, 'f_knew', 'no'), $first);
			$check('page: ... no Save button, no radio buttons, the label as the legend', !preg_match('~>\s*Save\s*<~', $first)
				&& !str_contains($first, 'type="radio"') && str_contains($first, '<legend') && str_contains($first, 'Did you know it?'), $first);

			// ========================================================== beside
			$f1 = $report[0]['fields'] ?? [];
			$f2 = $report[1]['fields'] ?? [];

			$before = $answers();
			$r      = $send('take', $f1 + ['f_knew' => 'no']);
			$check('beside: a report sent as behaviors.js sends it: 200 {ok: true, message: "Saved."}', $r['status'] === 200
				&& ($r['json'] ?? null) === ['ok' => true, 'message' => 'Saved.'] && str_starts_with($r['type'], 'application/json'),
				$r['status'] . ' ' . $r['type'] . ' ' . $r['body'] . $r['thrown']);

			$row = $q('SELECT question, knew, course, person_id FROM m_zqbp_answer WHERE account_id = ? ORDER BY id DESC LIMIT 1', [$a])
				->fetch(\PDO::FETCH_ASSOC) ?: [];
			$check('beside: ... saved for the question it sat beside, in the page\'s project, the reader\'s own', $answers() === $before + 1
				&& (int) ($row['question'] ?? 0) === $qs[0] && ($row['knew'] ?? '') === 'no' && (int) ($row['course'] ?? 0) === $P
				&& (int) ($row['person_id'] ?? 0) === $robin, json_encode($row));
			$check('beside: ... with one log line', $lines('zqbp.answer.added') === 1);

			$r = $send('take', $f2 + ['f_knew' => 'yes'], false);
			$check('beside: the second question\'s form sent the ordinary way: 303 back to the page, saved for it',
				$r['status'] === 303 && str_contains($r['location'], '/projects/' . $P . '/' . BC_MODULE . '/take')
				&& (int) $one('SELECT question FROM m_zqbp_answer WHERE account_id = ? ORDER BY id DESC LIMIT 1', [$a]) === $qs[1],
				$r['status'] . ' ' . $r['location'] . $r['thrown']);

			$before = $answers();
			$lineN  = $lines('zqbp.answer.added');

			foreach ([
				'a question of another project the reader can see (no form beside it here)' => [(string) $other, 404],
				'a question that does not exist' => ['999999999', 404],
				'an id that is not a number' => ['two', 404],
				] as $why => [$id, $status])
				{
				$r = $send('take', [ModuleForms::BESIDE_FIELD => $id] + $f1 + ['f_knew' => 'yes']);
				$check('beside: refused, ' . $why . ': ' . $status, $r['status'] === $status, $r['status'] . ' ' . $r['body'] . $r['thrown']);
				}

			$r = $send('take', $f1 + ['f_knew' => 'maybe']);
			$check('beside: a choice not on the list: 422 {ok: false, messages}', $r['status'] === 422 && ($r['json']['ok'] ?? null) === false
				&& is_array($r['json']['messages'] ?? null) && count($r['json']['messages']) >= 1, $r['status'] . ' ' . $r['body'] . $r['thrown']);
			$r = $send('take', $f1);
			$check('beside: no choice at all: 422 {ok: false, messages}', $r['status'] === 422 && ($r['json']['ok'] ?? null) === false
				&& ($r['json']['messages'] ?? []) !== [], $r['status'] . ' ' . $r['body'] . $r['thrown']);
			$check('beside: ... nothing written by any refusal', $answers() === $before && $lines('zqbp.answer.added') === $lineN);

			// =========================================================== words
			$r     = $get('sitting/' . $sit);
			$sf    = array_values(array_filter($forms($r['body']), static fn (array $f): bool => ($f['fields'][ModuleForms::ACTION_FIELD] ?? '')
				=== 'finish'));
			$fin   = $sf[0]['html'] ?? '';
			$check('words: the sitting\'s page draws finish (a set form of one flag) as one button', $r['status'] === 200
				&& $button($fin, 'f_finished', '1') && !preg_match('~>\s*Save\s*<~', $fin) && !str_contains($fin, 'type="checkbox"'),
				$r['thrown'] . $fin);
			$check('words: ... and no behaviors: no wrapper, no script', !str_contains($r['body'], 'data-bfm-behaviors')
				&& !str_contains($r['body'], 'behaviors.js'));

			$fields = ($sf[0]['fields'] ?? []) + ['f_finished' => '1'];
			$r      = $send('sitting/' . $sit, $fields);
			$msgs   = (array) ($r['json']['messages'] ?? []);
			$check('words: finish sent at once: 422 {ok: false, messages}, the minimum\'s words', $r['status'] === 422
				&& ($r['json']['ok'] ?? null) === false && count($msgs) === 1 && str_starts_with((string) $msgs[0],
				'Too soon: this can be done 600 seconds after it was started. Wait ') && str_ends_with((string) $msgs[0], ' more seconds, then try again.'),
				$r['status'] . ' ' . $r['body'] . $r['thrown']);
			$check('words: ... the row unchanged, no line', (int) $one('SELECT finished FROM m_zqbp_sitting WHERE id = ?', [$sit]) === 0
				&& $lines('zqbp.sitting.finished') === 0);

			$q('UPDATE m_zqbp_sitting SET created_at = NOW() - INTERVAL 601 SECOND WHERE account_id = ? AND id = ?', [$a, $sit]);
			$r = $send('sitting/' . $sit, $fields);
			$check('words: once past the minimum: 200 {ok: true}, finished, one line', $r['status'] === 200 && ($r['json']['ok'] ?? null) === true
				&& (int) $one('SELECT finished FROM m_zqbp_sitting WHERE id = ?', [$sit]) === 1 && $lines('zqbp.sitting.finished') === 1,
				$r['status'] . ' ' . $r['body'] . $r['thrown']);
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'BC-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-bc-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\ABC-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m1-behaviors-pages.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

$clear = static function () use ($pdo): void
	{
	$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqbp\\_%'")
		->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id = 'zqbp'");
		}

	$pdo->exec("DELETE FROM modules WHERE id = 'zqbp'");
	$pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'zqbp%'");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqbp.%'");
	};

$accountIds = [];

try
	{
	$clear();

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M1 Behaviors pages', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a            = (int) $pdo->lastInsertId();
	$accountIds[] = $a;
	$keys         = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(BC_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen  = $person('owen@bc.local', 'Owen Owner', true);
	$robin = $person('robin@bc.local', 'Robin Pupil', false);

	$project = static fn (string $name): int => $ins('INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at)'
		. ' VALUES (?, NULL, ?, ?, ?, NOW())', [$a, $name, '', $owen]);
	$P  = $project('25g Behaviors');
	$P2 = $project('25g Elsewhere');

	foreach ([$P, $P2] as $p)
		{
		foreach ([[$owen, 'lead'], [$robin, 'contributor']] as [$u, $role])
			{
			$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
				. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $p, $u, $keys[$role]]);
			}
		}

	foreach (['full' => ['zqbp.take', 'zqbp.write'], 'lead' => ['zqbp.take', 'zqbp.write'], 'contributor' => ['zqbp.take']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], $perm]);
			}
		}

	$dir = $mods . DIRECTORY_SEPARATOR . BC_MODULE;

	foreach ($zqbp() as $path => $content)
		{
		$file = $dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);

		if (!is_dir(dirname($file)))
			{
			mkdir(dirname($file), 0775, true);
			}

		file_put_contents($file, is_array($content) ? $json($content) : $content);
		}

	if (!$child('accept', ['account' => $a, 'owner' => $owen, 'mods' => $mods]))
		{
		throw new \RuntimeException('zqbp was not accepted and switched on, so its pages cannot be checked');
		}

	// Three questions in this project (written out of order, so `order position` is seen), one in the other.
	$question = static fn (int $p, string $title, int $pos): int => $ins('INSERT INTO m_zqbp_question (account_id, title, position, course,'
		. ' added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW() - INTERVAL 1 DAY, NOW() - INTERVAL 1 DAY)', [$a, $title, $pos, $p, $owen]);
	$q3    = $question($P, 'Third', 3);
	$q1    = $question($P, 'First', 1);
	$q2    = $question($P, 'Second', 2);
	$other = $question($P2, 'Elsewhere', 1);

	$sitting = $ins('INSERT INTO m_zqbp_sitting (account_id, label, finished, course, person_id, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, 0, ?, ?, ?, NOW(), NOW())', [$a, 'Robin\'s sitting', $P, $robin, $robin]);

	$child('learner', ['account' => $a, 'mods' => $mods, 'project' => $P, 'robin' => $robin, 'questions' => [$q1, $q2, $q3],
		'other' => $other, 'sitting' => $sitting]);
	}
catch (\Throwable $e)
	{
	$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}
finally
	{
	try
		{
		$clear();

		foreach ($accountIds as $id)
			{
			bfm_selftest_purge($pdo, $id);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $id]);
			}
		}
	catch (\Throwable $e)
		{
		$check('cleaned up', false, get_class($e) . ': ' . $e->getMessage());
		}

	@unlink($basePath . '/storage/cache/modules/zqbp.json');
	$rmTree($basePath . '/storage/cache/sheets/zqbp');
	$rmTree($tmp);
	}

echo 'BC ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
