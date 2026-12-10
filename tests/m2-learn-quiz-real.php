<?php
declare(strict_types=1);

/**
 * M2 self-test, part 3, section LQ (M2 Part 5 step 5c): two of
 * SystematicTheology.us's real quiz files entered into Learning through its
 * Teach pages, and `{part quiz_check}` on each quiz's teacher page held to the
 * figures SystematicTheology.us's own audit-quiz.py gives for the same file.
 * The real files in modules-src/learn/ are uploaded under the throwaway id
 * zqln (modules-src/learn.md). Check names start LQ.
 *
 *   p3s3c5  24 questions; R3 over its limit
 *   p4s1c4  20 questions; R4 at exactly its limit, 30% (every limit is "more
 *           than", so within)
 *
 * No figure is written here. The parent runs audit-quiz.py on the two files as
 * they stand (devstatus/scripts/m2p5b-py.py, one line a file, through
 * `py -3 -I`, `python -I` or `python3 -I`), and each check builds the page's
 * sentence from the Python's numbers; only the part's wording is written here.
 * The paths are L830's, as devstatus/scripts/m2p5b-compare.php's.
 *
 *   accept  (child) the copy accepted and switched on
 *   enter1  (child, Tess) p3s3c5 through the pages: "Add a quiz" on a
 *           lesson's Teach page, "Add a question" on the quiz's page for each
 *           question in the file's order, "Add a choice" on each question's
 *           page for each option, the right one ticked; then every row as in
 *           the file, character for character
 *   enter2  (child, Tess) p4s1c4 the same way, on another lesson
 *   draw1   (child, Tess) p3s3c5's quiz page: its questions listed in the
 *           file's order; the verdict, each rule's line with its questions,
 *           tied, the average words and the ratio list as the Python gives
 *           them; nothing listed apart; no under-10 line
 *   draw2   (child, Tess) p4s1c4's the same way
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "LQ <passed> <failed>". Everything is removed at the end, and anything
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

const LQ_PASSWORD = 'Right-pass-m2p5c';
const LQ_ID       = 'zqln';
const LQ_ST       = 'C:/home/systematictheology/systematictheology.us/';
const LQ_AUDIT    = LQ_ST . 'tools/audit-quiz.py';
const LQ_FILES    = ['1' => 'p3s3c5.json', '2' => 'p4s1c4.json'];

// SystematicTheology.us's audit-quiz.py and quiz files are on L830 only (E2 Part 4):
// elsewhere (the Linux trial, CI) the section is said and skipped, not failed.
if (!is_file(LQ_AUDIT))
	{
	echo '  SKIP  LQ: ' . LQ_AUDIT . " and its quiz files are on L830 only\n";
	echo "LQ 0 0\n";
	exit(0);
	}

/** The part's wording for each rule (core/Modules/Verbs/QuizCheck.php RULES): key => [code, words, limit %]. */
const LQ_RULES = [
	'length'      => ['R1', 'The right answer is the longest', '25'],
	'hedge'       => ['R2', 'The right answer hedges while the wrong ones are absolute', '25'],
	'stem'        => ['R3', 'The right answer repeats the question\'s words', '30'],
	'specificity' => ['R4', 'The right answer has more names or numbers', '30'],
	];

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'accept', 'enter1', 'enter2', 'draw1', 'draw2'], true))
	{
	echo "usage: m2-learn-quiz-real.php [accept|enter1|enter2|draw1|draw2 <context file>]\n";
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
	echo '  FAIL  LQ ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 1500) . ')' : '') . "\n";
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

/** A quiz file as SystematicTheology.us writes it: title, questions [question, options, correct]. */
$quizFile = static function (string $name): array
	{
	$data = json_decode((string) @file_get_contents(LQ_ST . 'public_html/data/quizzes/' . $name), true);

	return is_array($data) && is_array($data['questions'] ?? null) ? $data : ['title' => '', 'questions' => []];
	};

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
			$text = str_replace(['"learn"', 'learn.', 'learn_', '/learn/', 'help:learn/'], ['"' . LQ_ID . '"', LQ_ID . '.', LQ_ID . '_', '/' . LQ_ID . '/', 'help:' . LQ_ID . '/'], $text);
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
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-learn-quiz-real');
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
		echo 'LQ-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owen'], $mods), $a)->accept(LQ_ID, LQ_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts modules-src/learn (as ' . LQ_ID . ')', ($done['id'] ?? '') === LQ_ID,
				$why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods), $a)->switchOn(LQ_ID) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';

			$which = substr($mode, -1);
			$file  = LQ_FILES[$which];
			$quiz  = $quizFile($file);
			// One child is one stage: the site's sheet engine keeps the rows it read for the whole process (one request in a browser).
			$c     = $as($a, (int) $ctx['tess'], $mods);
			$deps  = $c->get(Deps::class);
			$pdo   = $c->get(\PDO::class);
			$app   = (string) ($cfg['app']['url'] ?? '');
			$P     = (int) $ctx['course'];
			$base  = '/projects/' . $P . '/' . LQ_ID . '/';

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-learn-quiz-real'];
			$req    = static function (string $method, string $path, array $post = []) use ($app, $server, $P): Request
				{
				return (new Request($method, '/projects/' . $P . '/' . LQ_ID . '/' . $path, [], $post, ['REQUEST_METHOD' => $method] + $server,
					[], $app))->withRouteParams(['id' => (string) $P, 'module' => LQ_ID, 'path' => $path]);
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
			$get  = static fn (string $path): array => $hit(static fn (): Response => module_page_project($req('GET', $path), $deps));
			/** A form posted as the page draws it: $n is its place among every form on the page. */
			$send = static fn (string $path, string $action, int $n, array $fields = []): array => $hit(static fn (): Response
				=> module_post_project($req('POST', $path, [ModuleForms::ACTION_FIELD => $action, ModuleForms::OCCURRENCE_FIELD => (string) $n]
				+ $fields), $deps));
			$text = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' '
				. substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($r['body']))), 0, 700);
			$live = static function (string $table, string $where, array $p) use ($pdo, $a): array
				{
				$s = $pdo->prepare('SELECT * FROM m_zqln_' . $table . ' WHERE account_id = ? AND deleted_at IS NULL AND ' . $where . ' ORDER BY id');
				$s->execute(array_merge([$a], $p));

				return $s->fetchAll(\PDO::FETCH_ASSOC);
				};
			/** The new row's number when $r is "303 to <page>/<n>?done=saved" (`opens`), else 0. */
			$opened = static fn (array $r, string $page): int => $r['status'] === 303
				&& preg_match('~\A' . preg_quote($base . $page . '/', '~') . '(\d+)\?done=saved\z~', $r['location'], $m) === 1 ? (int) $m[1] : 0;
			/** Text as a reader sees it: tags gone, entities read, runs of space one space. */
			$flat = static fn (string $html): string => trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html),
				ENT_QUOTES | ENT_HTML5, 'UTF-8')));
			$n = count($quiz['questions']);

			if (str_starts_with($mode, 'enter'))
				{
				$check('the file ' . $file . ' is read (' . $n . ' questions)', $n >= 10, LQ_ST . 'public_html/data/quizzes/' . $file);
				$lesson = (int) $ctx['l' . $which];
				$r      = $send('teach/lesson/' . $lesson, 'add_quiz', 1, ['f_title' => (string) $quiz['title']]);
				$z      = $opened($r, 'teach/quiz');
				$check('"Add a quiz" on the lesson\'s Teach page saves the file\'s title and opens the new quiz', $z > 0, $text($r));

				$bad   = [];
				$posts = 1;

				foreach ($quiz['questions'] as $i => $q)
					{
					$r = $send('teach/quiz/' . $z, 'add_question', 1, ['f_title' => (string) $q['question'], 'f_position' => (string) ($i + 1)]);
					$posts++;
					$id = $opened($r, 'teach/question');

					if ($id < 1)
						{
						$bad[] = 'question ' . ($i + 1) . ': ' . $text($r);
						continue;
						}

					foreach ($q['options'] as $j => $option)
						{
						$r = $send('teach/question/' . $id, 'add_choice', 1, [ModuleForms::BESIDE_FIELD => (string) $id, 'f_text' => (string) $option]
							+ ($j === $q['correct'] ? ['f_correct' => '1'] : []));
						$posts++;

						if ($r['status'] !== 303 || $r['location'] !== $base . 'teach/question/' . $id . '?done=saved')
							{
							$bad[] = 'question ' . ($i + 1) . ' choice ' . ($j + 1) . ': ' . $text($r);
							}
						}
					}

				$check('every question and choice of ' . $file . ' is saved through the quiz\'s and each question\'s page forms (' . $posts
					. ' posts, 303 each)', $bad === [], implode(' | ', array_slice($bad, 0, 5)));

				$rows  = $live('question', 'quiz = ?', [$z]);
				usort($rows, static fn (array $x, array $y): int => [(int) $x['position'], (int) $x['id']] <=> [(int) $y['position'], (int) $y['id']]);
				$wrong = [];

				foreach ($quiz['questions'] as $i => $q)
					{
					$row = $rows[$i] ?? null;

					if ($row === null || $row['title'] !== $q['question'] || (int) $row['position'] !== $i + 1)
						{
						$wrong[] = 'question ' . ($i + 1) . ': ' . json_encode($row, JSON_UNESCAPED_UNICODE);
						continue;
						}

					$choices = $live('choice', 'question = ?', [(int) $row['id']]);
					$want    = [];
					$got     = [];

					foreach ($q['options'] as $j => $option)
						{
						$want[] = [$option, $j === $q['correct'] ? 1 : 0];
						}

					foreach ($choices as $ch)
						{
						$got[] = [$ch['text'], (int) $ch['correct']];
						}

					if ($got !== $want)
						{
						$wrong[] = 'question ' . ($i + 1) . ' choices: ' . json_encode($got, JSON_UNESCAPED_UNICODE);
						}
					}

				$check('the saved quiz is the file, character for character: ' . $n . ' questions in its order, each with its options in order and'
					. ' only the file\'s right one ticked', count($rows) === $n && $wrong === [], count($rows) . ' rows | '
					. implode(' | ', array_slice($wrong, 0, 3)));

				file_put_contents((string) $argv[2], json_encode($ctx + ['z' . $which => $z]));
				}
			else
				{
				$py = $ctx['py'][$file] ?? null;
				$z  = (int) ($ctx['z' . $which] ?? 0);
				$r  = $get('teach/quiz/' . $z);
				$part = preg_match('~<section class="quiz-check">.*?</section>~s', $r['body'], $m) === 1 ? $m[0] : '';
				$got  = $flat($part);
				$check('the quiz\'s teacher page draws (200) with the writing checks on it', $r['status'] === 200 && $part !== '' && is_array($py),
					$text($r));

				if ($part !== '' && is_array($py))
					{
					$titles = array_map(static fn (array $q): string => trim((string) preg_replace('/\s+/u', ' ', (string) $q['question'])),
						$quiz['questions']);
					preg_match_all('~<li class="question"><a href="\.\./question/\d+">(.*?)</a> <span class="counts">\((\d+) choices, (\d+)'
						. ' right\)</span>~s', $r['body'], $lm, PREG_SET_ORDER);
					$listed = array_map(static fn (array $x): string => $flat($x[1]), $lm);
					$counts = array_unique(array_map(static fn (array $x): string => $x[2] . '/' . $x[3], $lm));
					$check('its questions are listed in the file\'s order, each "(4 choices, 1 right)"', $listed === $titles && $counts === ['4/1'],
						json_encode([$listed === $titles, $counts]));

					$nq    = (int) $py['n'];
					$about = static fn (array $nums): string => ucfirst(implode(', ', array_map(static fn (int $k): string => 'question ' . $k . ' ('
						. ($titles[$k - 1] ?? '?') . ')', $nums)));

					$check('the Python reads all ' . $n . ' questions and skips none; the page lists none apart', $nq === $n && $py['skip'] === []
						&& !str_contains($got, 'Not checked'), $nq . ' ' . json_encode($py['skip']));
					$verdict = ($py['fails'] === [] ? 'Every rule is within its limit.' : count($py['fails']) . ' of 4 rules over the limit.')
						. ' Out of ' . $nq . ' questions that can be checked.';
					$check('the verdict as the Python\'s fails (' . ($py['fails'] === [] ? 'none' : implode(', ', $py['fails'])) . '): "' . $verdict . '"',
						str_contains($got, $verdict), $got);
					$check('no under-10 line (' . $nq . ' questions); the English line', !str_contains($got, 'With fewer than 10 questions')
						&& str_contains($got, 'These checks are for English; a letter with an accent splits a word.'), $got);

					foreach (LQ_RULES as $rule => [$code, $says, $limit])
						{
						$nums = $py['tells'][$rule];
						$over = in_array($rule, $py['fails'], true);
						$line = $code . ' ' . ($over ? 'over the limit' : 'within the limit') . ': ' . $says . ': ' . count($nums) . ' of ' . $nq . ' ('
							. $py['pct'][$rule] . '%; the limit is ' . $limit . '%).' . ($nums !== [] ? ' ' . $about($nums) . '.' : '');

						if ($rule === 'length')
							{
							$line .= ' Tied for longest: ' . $py['tied'] . ' of ' . $nq . ' (' . $py['pct']['tied'] . '%'
								. (in_array('length-tied', $py['warns'], true) ? ', over 30%: a warning only' : '') . ').';
							}

						$next = ['length' => ' R2 ', 'hedge' => ' R3 ', 'stem' => ' R4 ', 'specificity' => ' Average words:'][$rule];
						$check($code . ' as the Python: ' . count($nums) . ' of ' . $nq . ', ' . $py['pct'][$rule] . '%, ' . ($over ? 'over' : 'within')
							. ($nums !== [] ? ', questions ' . implode(', ', $nums) : '') . ($rule === 'length' ? '; tied ' . $py['tied'] : ''),
							str_contains($got, $line . $next), $line . ' || ' . $got);
						}

					[$right, $wrongW, $delta] = $py['avg'];
					$words = 'Average words: right answers ' . $right . ', wrong answers ' . $wrongW . ' (' . $delta . '%).';
					$check('the average words as the Python prints them: ' . $right . ', ' . $wrongW . ', ' . $delta . '%', str_contains($got, $words),
						$words . ' || ' . $got);

					if ($py['ratios'] === [])
						{
						$check('no question\'s longest choice over 2.5 times its shortest, as the Python', !str_contains($got, 'Longest choice over'), $got);
						}
					else
						{
						$list = 'Longest choice over 2.5 times the shortest:';

						foreach ($py['ratios'] as $k => $x)
							{
							$list .= ' ' . ucfirst('question ' . $k . ' (' . ($titles[$k - 1] ?? '?') . ')') . ': ' . $x . ' times';
							}

						$check('the questions whose longest choice is over 2.5 times the shortest, as the Python: ' . implode(', ',
							array_keys($py['ratios'])), str_contains($got, $list . ' These checks are for English'), $list . ' || ' . $got);
						}
					}
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'LQ-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent

/**
 * audit-quiz.py's figures for the two files, from devstatus/scripts/m2p5b-py.py's
 * line (name|n|strict|tied|shorter|L:|H:|S:|P:|R:|F:|W:|rates|averages|skip:).
 *
 * @return array{0:?string,1:array<string,array<string,mixed>>,2:string} the command used, the figures by file, what it printed
 */
$python = static function (): array
	{
	$driver = dirname(__DIR__, 2) . '/devstatus/scripts/m2p5b-py.py';
	$paths  = array_map(static fn (string $f): string => LQ_ST . 'public_html/data/quizzes/' . $f, array_values(LQ_FILES));
	$list   = static fn (string $s, string $pre): array => strlen($s) > strlen($pre) ? array_map('intval', explode(',', substr($s, strlen($pre))))
		: [];
	$out    = '';

	foreach (['py -3 -I', 'python -I', 'python3 -I'] as $cmd)
		{
		$out = (string) @shell_exec($cmd . ' ' . implode(' ', array_map('escapeshellarg', array_merge([$driver, LQ_AUDIT], $paths))) . ' 2>&1');

		if (!str_contains($out, '|'))
			{
			continue;
			}

		$figures = [];

		foreach (preg_split('/\R/', trim($out)) ?: [] as $line)
			{
			$f = explode('|', $line);

			if (count($f) !== 15)
				{
				continue;
				}

			$ratios = [];

			foreach (strlen($f[9]) > 2 ? explode(',', substr($f[9], 2)) : [] as $pair)
				{
				[$k, $x] = explode('=', $pair);
				$ratios[(int) $k] = $x;
				}

			$rates = explode(' ', $f[12]);
			$figures[$f[0]] = [
				'n' => (int) $f[1], 'strict' => (int) $f[2], 'tied' => (int) $f[3], 'shorter' => (int) $f[4],
				'tells' => ['length' => $list($f[5], 'L:'), 'hedge' => $list($f[6], 'H:'), 'stem' => $list($f[7], 'S:'),
					'specificity' => $list($f[8], 'P:')],
				'ratios' => $ratios,
				'fails' => strlen($f[10]) > 2 ? explode(',', substr($f[10], 2)) : [],
				'warns' => strlen($f[11]) > 2 ? explode(',', substr($f[11], 2)) : [],
				'pct' => ['length' => $rates[0] ?? '', 'tied' => $rates[1] ?? '', 'hedge' => $rates[2] ?? '', 'stem' => $rates[3] ?? '',
					'specificity' => $rates[4] ?? ''],
				'avg' => explode(' ', $f[13]) + ['', '', ''],
				'skip' => $list($f[14], 'skip:'),
				];
			}

		return [$cmd, $figures, $out];
		}

	return [null, [], $out];
	};

$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-lq-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\ALQ-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-learn-quiz-real.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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
	[$cmd, $figures, $said] = $python();
	$check('audit-quiz.py runs on both files (' . ($cmd ?? 'no Python found: py -3, python, python3') . ')', $cmd !== null
		&& isset($figures['p3s3c5.json'], $figures['p4s1c4.json']), $said);

	if ($cmd === null || !isset($figures['p3s3c5.json'], $figures['p4s1c4.json']))
		{
		throw new \RuntimeException('without audit-quiz.py\'s figures there is nothing to hold the page to');
		}

	// Why these two files (still so by the Python, or another file should be chosen).
	$f3 = $figures['p3s3c5.json'];
	$f4 = $figures['p4s1c4.json'];
	$check('p3s3c5 is over R3\'s limit by the Python (why it was chosen)', in_array('stem', $f3['fails'], true), json_encode($f3));
	$check('p4s1c4 is at exactly R4\'s limit by the Python, 30% and so within (why it was chosen)', $f4['pct']['specificity'] === '30'
		&& count($f4['tells']['specificity']) * 10 === $f4['n'] * 3 && !in_array('specificity', $f4['fails'], true), json_encode($f4));

	$clear();
	$copyAs($mods . DIRECTORY_SEPARATOR . LQ_ID);

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Learning real quiz', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(LQ_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@lq.local', 'Owen Owner', true);
	$tess = $person('tess@lq.local', 'Tess Teacher', false);
	$ctx  = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'tess' => $tess, 'py' => $figures];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('the copy of modules-src/learn was not accepted and switched on, so its pages cannot be tried');
		}

	$course = $ins('INSERT INTO projects (account_id, parent_id, name, description, kind, created_by_id, created_at)'
		. ' VALUES (?, NULL, ?, ?, ?, ?, NOW())', [$a, 'Systematic Theology', '', LQ_ID . '_course', $owen]);

	foreach ([[$owen, 'lead'], [$tess, 'lead']] as [$u, $role])
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $course, $u, $keys[$role]]);
		}

	// The grants the module suggests (module.json `roles`), as "Add suggested roles" would add them.
	foreach (['lead' => ['teach', 'see_all'], 'full' => ['take', 'teach', 'see_all'], 'contributor' => ['take']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], LQ_ID . '.' . $perm]);
			}
		}

	$unit   = $ins('INSERT INTO m_zqln_unit (account_id, title, position, course, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, 1, ?, ?, NOW(), NOW())', [$a, 'The work of Christ and its application', $course, $tess]);
	$lesson = static fn (string $title, int $pos): int => $ins('INSERT INTO m_zqln_lesson (account_id, title, body, position, unit, opens_after,'
		. ' course, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, NULL, ?, ?, NOW(), NOW())',
		[$a, $title, 'Read the chapter.', $pos, $unit, $course, $tess]);
	$ctx += ['course' => $course, 'l1' => $lesson('Divergent theories of the atonement', 1), 'l2' => $lesson('The mystical union', 2)];

	foreach (['enter1', 'enter2', 'draw1', 'draw2'] as $stage)
		{
		$child($stage, $ctx);

		// enter1 and enter2 write their quiz's number back into their context files.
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

echo 'LQ ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
