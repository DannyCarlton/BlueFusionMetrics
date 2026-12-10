<?php
declare(strict_types=1);

/**
 * M2 self-test, section LH (M2 Part 4 step 4b, P4-Q1 A, Q4 A, Q5 A):
 * starting a lesson's quiz, both kinds, and clearing unfinished ones after
 * 30 days, the real files in modules-src/learn/ uploaded under the throwaway
 * id zqln. Check names start LH.
 *
 *   accept   (child) the copy accepted and switched on (sitting, answer,
 *            drill and drill_answer; quiz/# and drill/#)
 *   pupil1   (child, Pia) a lesson with a quiz draws the quiz's Start and
 *            the practice Start; a lesson without draws neither. Start opens
 *            the new sitting (303 to quiz/<n>): its quiz from the button, its
 *            lesson, pupil and course from the page, never the form; another
 *            lesson's quiz refused (422, `matching`). The practice Start
 *            opens drill/<n>, the row marked self-reported. A locked lesson
 *            draws neither and a crafted Start is 404. Pia's sitting's page
 *            200
 *   pupil2   (child, Pia) the lesson lists her unfinished sitting and
 *            practice, linked; the practice's page says self-reported
 *   cara     (child, Cara) Pia's sitting and practice are 404 to her
 *   teach    (child, Tess, "see all") Pia's sitting's page 200
 *   finish   (child, Pia) once the lesson has a finished mark: no quiz
 *            Start, a crafted one 404 and nothing saved; the practice Start
 *            still drawn and saves
 *   clean    (child) ModuleCleanupJob::runAccount: an unfinished sitting and
 *            practice aged 31 days gone with their answers; a finished
 *            sitting, today's ones and their answers kept; a line a table
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "LH <passed> <failed>". Everything is removed at the end, and anything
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
use Bfm\Core\Cron\JobRegistry;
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

const LH_PASSWORD = 'Right-pass-m2p4b';
const LH_ID       = 'zqln';

$stages = ['accept', 'pupil1', 'pupil2', 'cara', 'teach', 'finish', 'clean'];
$mode   = (string) ($argv[1] ?? 'main');

if ($mode !== 'main' && !in_array($mode, $stages, true))
	{
	echo 'usage: m2-learn-start.php [' . implode('|', $stages) . " <context file>]\n";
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
	echo '  FAIL  LH ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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
			$text = str_replace(['"learn"', 'learn.', 'learn_', '/learn/', 'help:learn/'], ['"' . LH_ID . '"', LH_ID . '.', LH_ID . '_', '/' . LH_ID . '/', 'help:' . LH_ID . '/'], $text);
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
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-learn-start');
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
		echo 'LH-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owen'], $mods), $a)->accept(LH_ID, LH_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts modules-src/learn (as ' . LH_ID . ') with its sittings, practices and their clean-ups',
				($done['id'] ?? '') === LH_ID, $why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods), $a)->switchOn(LH_ID) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';
			require_once $basePath . '/core/pages/home.php';
			require_once $basePath . '/core/pages/items.php';

			$user = (int) $ctx[['pupil1' => 'pia', 'pupil2' => 'pia', 'cara' => 'cara', 'teach' => 'tess', 'finish' => 'pia', 'clean' => 'owen'][$mode]];
			// One child is one stage: the site's sheet engine keeps the rows it read for the whole process.
			$c    = $as($a, $user, $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['course'];
			[$l1, $l2, $l3, $z1, $z2] = [(int) $ctx['l1'], (int) $ctx['l2'], (int) $ctx['l3'], (int) $ctx['z1'], (int) $ctx['z2']];

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-learn-start'];
			$req    = static function (string $method, string $path, array $post = []) use ($app, $server, $P): Request
				{
				return (new Request($method, '/projects/' . $P . '/' . LH_ID . '/' . $path, [], $post, ['REQUEST_METHOD' => $method] + $server,
					[], $app))->withRouteParams(['id' => (string) $P, 'module' => LH_ID, 'path' => $path]);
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
			$send = static fn (string $path, string $action, int $n, array $fields = []): array => $hit(static fn (): Response
				=> module_post_project($req('POST', $path, [ModuleForms::ACTION_FIELD => $action, ModuleForms::OCCURRENCE_FIELD => (string) $n]
				+ $fields), $deps));
			$text = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' '
				. substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($r['body']))), 0, 700);
			$plain = static fn (array $r): string => html_entity_decode(trim((string) preg_replace('/\s+/', ' ', strip_tags($r['body']))),
				ENT_QUOTES | ENT_HTML5, 'UTF-8');
			$rows = static function (string $sql, array $p = []) use ($pdo): array
				{
				$s = $pdo->prepare($sql);
				$s->execute($p);

				return $s->fetchAll(\PDO::FETCH_ASSOC);
				};
			$all  = static fn (string $table): array => $rows('SELECT * FROM m_zqln_' . $table . ' WHERE account_id = ? ORDER BY id', [$a]);
			$base = '/projects/' . $P . '/' . LH_ID . '/';
			$opened = static fn (array $r, string $page): int => $r['status'] === 303
				&& preg_match('~\A' . preg_quote($base . $page . '/', '~') . '(\d+)\?done=saved\z~', $r['location'], $m) === 1 ? (int) $m[1] : 0;
			$pia = (int) $ctx['pia'];

			if ($mode === 'pupil1')
				{
				$r = $get('lesson/' . $l1);
				$check('pupil1: a lesson with a quiz draws the quiz\'s Start, then the practice Start, each a button naming the quiz',
					$r['status'] === 200 && str_contains($r['body'], 'id="m-zqln-start_quiz-1"') && str_contains($r['body'], 'id="m-zqln-start_drill-2"')
					&& substr_count($r['body'], '>Counting check</button>') === 2 && !str_contains($r['body'], 'value="finish"'), $text($r));
				$r = $get('lesson/' . $l2);
				$check('pupil1: a lesson without a quiz draws neither Start, and still "I\'ve finished this lesson"', $r['status'] === 200
					&& !str_contains($r['body'], 'start_quiz') && !str_contains($r['body'], 'start_drill') && str_contains($r['body'], 'value="finish"'),
					$text($r));

				$r = $send('lesson/' . $l1, 'start_quiz', 1, ['f_quiz' => (string) $z2]);
				$check('pupil1: Start with another lesson\'s quiz is refused (422, `matching`), nothing saved', $r['status'] === 422
					&& $all('sitting') === [], $text($r));

				$r = $send('lesson/' . $l1, 'start_quiz', 1, ['f_quiz' => (string) $z1, 'f_lesson' => (string) $l2, 'f_pupil' => (string) $ctx['cara'],
					'f_course' => (string) $ctx['other'], 'f_finished' => '1']);
				$s = $opened($r, 'quiz');
				$got = $all('sitting');
				$check('pupil1: Start saves a sitting and opens it (303 to quiz/<n>?done=saved): the quiz from the button; lesson, pupil and'
					. ' course from the page, never the form; not finished', $s > 0 && count($got) === 1 && (int) $got[0]['id'] === $s
					&& (int) $got[0]['quiz'] === $z1 && (int) $got[0]['lesson'] === $l1 && (int) $got[0]['pupil'] === $pia
					&& (int) $got[0]['course'] === $P && (int) $got[0]['person_id'] === $pia,
					$text($r) . ' ' . json_encode($got));
				$check('pupil1: ... and its `finished` is stored as no (0), not empty, so `finished = 0` finds it (the lesson page, the clean-up)',
					($got[0]['finished'] ?? null) !== null && (int) $got[0]['finished'] === 0, json_encode($got[0]['finished'] ?? 'missing'));

				$r = $send('lesson/' . $l1, 'start_drill', 2, ['f_quiz' => (string) $z1]);
				$d = $opened($r, 'drill');
				$got = $all('drill');
				$check('pupil1: the practice Start saves a practice and opens drill/<n>, the row marked self-reported (P4-Q1 A)', $d > 0
					&& count($got) === 1 && (int) $got[0]['id'] === $d && (int) $got[0]['lesson'] === $l1 && (int) $got[0]['pupil'] === $pia
					&& (int) $got[0]['self_reported'] === 1, $text($r) . ' ' . json_encode($got));

				$r = $get('lesson/' . $l3);
				$check('pupil1: a locked lesson with a quiz draws neither Start', $r['status'] === 200 && str_contains($plain($r), 'Opens after')
					&& !str_contains($r['body'], 'start_quiz') && !str_contains($r['body'], 'start_drill'), $text($r));
				$r = $send('lesson/' . $l3, 'start_quiz', 1, ['f_quiz' => (string) $ctx['z3']]);
				$check('pupil1: a crafted Start on the locked lesson is 404, nothing saved', $r['status'] === 404 && count($all('sitting')) === 1,
					$text($r));

				$r = $get('quiz/' . $s);
				// Step 4c: the page now draws the quiz's questions; this quiz has none.
				$check('pupil1: her sitting\'s page: the quiz, its lesson linked, "This quiz has no questions yet." and no Finish', $r['status'] === 200
					&& str_contains($r['body'], '<h2>Quiz: Counting check</h2>') && str_contains($r['body'], '<a href="../lesson/' . $l1 . '">Counting</a>')
					&& str_contains($plain($r), 'This quiz has no questions yet.') && !str_contains($r['body'], 'finish_quiz'), $text($r));

				file_put_contents((string) $argv[2], json_encode($ctx + ['s' => $s, 'd' => $d]));
				}
			elseif ($mode === 'pupil2')
				{
				$r = $get('lesson/' . $l1);
				$check('pupil2: the lesson lists her unfinished sitting and practice, linked', $r['status'] === 200
					&& str_contains($r['body'], '<a href="../quiz/' . (int) $ctx['s'] . '">go on with it</a>')
					&& str_contains($r['body'], '<a href="../drill/' . (int) $ctx['d'] . '">go on with it</a>'), $text($r));
				$r = $get('drill/' . (int) $ctx['d']);
				$check('pupil2: the practice\'s page: the quiz, and the site\'s self-reported note above it', $r['status'] === 200
					&& str_contains($r['body'], '<h2>Practice: Counting check</h2>') && str_contains($plain($r), 'Self-reported.'), $text($r));
				}
			elseif ($mode === 'cara')
				{
				$check('cara: a classmate\'s sitting is 404 to her', $get('quiz/' . (int) $ctx['s'])['status'] === 404);
				$check('cara: ... and a classmate\'s practice', $get('drill/' . (int) $ctx['d'])['status'] === 404);
				$r = $get('lesson/' . $l1);
				$check('cara: the lesson lists none of Pia\'s sittings', $r['status'] === 200 && !str_contains($r['body'], 'go on with it'), $text($r));
				}
			elseif ($mode === 'teach')
				{
				$r = $get('quiz/' . (int) $ctx['s']);
				$check('teach: a "see all" holder opens Pia\'s sitting', $r['status'] === 200 && str_contains($r['body'], 'Counting check'), $text($r));
				}
			elseif ($mode === 'finish')
				{
				$r = $get('lesson/' . $l1);
				$check('finish: with a finished mark, the lesson draws no quiz Start, and the practice Start first among its forms (P4-Q4 A)',
					$r['status'] === 200 && str_contains($plain($r), 'You have finished this lesson.') && !str_contains($r['body'], 'start_quiz')
					&& str_contains($r['body'], 'id="m-zqln-start_drill-1"'), $text($r));
				$r = $send('lesson/' . $l1, 'start_quiz', 1, ['f_quiz' => (string) $z1]);
				$check('finish: a crafted quiz Start is 404, nothing saved', $r['status'] === 404 && count($all('sitting')) === 1, $text($r));
				$r = $send('lesson/' . $l1, 'start_drill', 1, ['f_quiz' => (string) $z1]);
				$check('finish: the practice Start still saves and opens (practice any time, never a mark)', $opened($r, 'drill') > 0
					&& count($all('drill')) === 2 && count($all('done')) === 1, $text($r));
				}
			else
				{
				$jobs = [];

				foreach ($c->get(JobRegistry::class)->all() as $job)
					{
					$jobs[$job->name()] = $job;
					}

				$ids = static fn (string $table): array => array_map(static fn (array $r): int => (int) $r['id'], $all($table));
				$out = $jobs['modules.cleanups']->runAccount($a);
				$check('clean: both clean-ups looked at, one sitting and one practice removed', $out['tables'] === 2 && $out['removed'] === 2
					&& $out['fault'] === null, json_encode($out));
				$check('clean: the old unfinished sitting gone; the old finished one and today\'s kept', $ids('sitting') === [(int) $ctx['s'],
					(int) $ctx['sf']], json_encode($ids('sitting')));
				$check('clean: its answers gone with it; the answers of the kept sittings kept (P4-Q5 A)', $ids('answer') === [(int) $ctx['af'],
					(int) $ctx['an']], json_encode($ids('answer')));
				$check('clean: the old unfinished practice gone, with its answers; today\'s and their answers kept', !in_array((int) $ctx['dold'],
					$ids('drill'), true) && $ids('drill_answer') === [(int) $ctx['dan']], json_encode([$ids('drill'), $ids('drill_answer')]));
				$s = $pdo->prepare("SELECT details FROM activity_log WHERE account_id = ? AND id > ? AND action = 'module.cleaned_up' ORDER BY id");
				$s->execute([$a, (int) $ctx['from']]);
				$tables = array_map(static fn (string $d): string => (string) (json_decode($d, true)['table'] ?? '') . '/'
					. (string) (json_decode($d, true)['with'] ?? ''), $s->fetchAll(\PDO::FETCH_COLUMN));
				sort($tables);
				$check('clean: one Site log line per table: sitting, answer (with sitting), drill, drill_answer (with drill)',
					$tables === ['answer/sitting', 'drill/', 'drill_answer/drill', 'sitting/'], json_encode($tables));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'LH-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-lh-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\ALH-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-learn-start.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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
	$copyAs($mods . DIRECTORY_SEPARATOR . LH_ID);

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Learning start', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(LH_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@lh.local', 'Owen Owner', true);
	$tess = $person('tess@lh.local', 'Tess Teacher', false);
	$pia  = $person('pia@lh.local', 'Pia Pupil', false);
	$cara = $person('cara@lh.local', 'Cara Classmate', false);
	$ctx  = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'tess' => $tess, 'pia' => $pia, 'cara' => $cara];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('the copy of modules-src/learn was not accepted and switched on, so its pages cannot be tried');
		}

	$course = $ins('INSERT INTO projects (account_id, parent_id, name, description, kind, created_by_id, created_at)'
		. ' VALUES (?, NULL, ?, ?, ?, ?, NOW())', [$a, 'Arithmetic', '', LH_ID . '_course', $owen]);

	foreach ([[$owen, 'lead'], [$tess, 'lead'], [$pia, 'contributor'], [$cara, 'contributor']] as [$u, $role])
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $course, $u, $keys[$role]]);
		}

	foreach (['lead' => ['teach', 'see_all'], 'full' => ['take', 'teach', 'see_all'], 'contributor' => ['take']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], LH_ID . '.' . $perm]);
			}
		}

	$other = $ins('INSERT INTO projects (account_id, parent_id, name, description, kind, created_by_id, created_at)'
		. ' VALUES (?, NULL, ?, ?, ?, ?, NOW())', [$a, 'Spelling', '', LH_ID . '_course', $owen]);

	$u1 = $ins('INSERT INTO m_zqln_unit (account_id, title, position, course, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, 1, ?, ?, NOW(), NOW())', [$a, 'Numbers', $course, $tess]);
	$lesson = static fn (string $title, int $pos, ?int $after): int => $ins('INSERT INTO m_zqln_lesson (account_id, title, body, position,'
		. ' unit, opens_after, course, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
		[$a, $title, 'Text of ' . $title . '.', $pos, $u1, $after, $course, $tess]);
	$quiz = static fn (int $l, string $title): int => $ins('INSERT INTO m_zqln_quiz (account_id, lesson, title, course, added_by_id,'
		. ' created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())', [$a, $l, $title, $course, $tess]);
	$l1 = $lesson('Counting', 1, null);
	$l2 = $lesson('Shapes', 2, null);
	$l4 = $lesson('Adding', 4, null);
	$l3 = $lesson('Taking away', 3, $l4);
	$z1 = $quiz($l1, 'Counting check');
	$z2 = $quiz($l4, 'Adding check');
	$z3 = $quiz($l3, 'Taking away check');

	$ctx += ['course' => $course, 'other' => $other, 'l1' => $l1, 'l2' => $l2, 'l3' => $l3, 'z1' => $z1, 'z2' => $z2, 'z3' => $z3];

	foreach (['pupil1', 'pupil2', 'cara', 'teach'] as $who)
		{
		$child($who, $ctx);
		$back = json_decode((string) @file_get_contents($tmp . DIRECTORY_SEPARATOR . 'context-' . $who . '.json'), true);
		$ctx  = is_array($back) ? $back + $ctx : $ctx;
		}

	// Pia finishes Counting by hand (4c writes this mark from the quiz); then the practice Start is all that is left.
	$ins('INSERT INTO m_zqln_done (account_id, person_id, lesson, pupil, course, finished, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, ?, ?, ?, 1, ?, NOW(), NOW())', [$a, $pia, $l1, $pia, $course, $pia]);
	$child('finish', $ctx);

	// The clean-up: Pia's sitting kept today; an old unfinished one and an old finished one, each with an answer; one answer on today's.
	$sitting = static fn (int $finished, bool $old): int => $ins('INSERT INTO m_zqln_sitting (account_id, person_id, quiz, lesson, pupil, course,'
		. ' finished, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ' . ($old ? 'UTC_TIMESTAMP() - INTERVAL 31 DAY'
		: 'UTC_TIMESTAMP()') . ', UTC_TIMESTAMP())', [$a, $pia, $z1, $l1, $pia, $course, $finished, $pia]);
	$answer = static fn (string $table, string $column, int $row): int => $ins('INSERT INTO m_zqln_' . $table . ' (account_id, person_id, '
		. $column . ', question, course, added_by_id, created_at, updated_at' . ($table === 'drill_answer' ? ', knew' : '')
		. ') VALUES (?, ?, ?, NULL, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP()' . ($table === 'drill_answer' ? ", 'yes'" : '') . ')',
		[$a, $pia, $row, $course, $pia]);
	$sold = $sitting(0, true);
	$sf   = $sitting(1, true);
	$answer('answer', 'sitting', $sold);
	$af   = $answer('answer', 'sitting', $sf);
	$an   = $answer('answer', 'sitting', (int) $ctx['s']);
	$dold = $ins('INSERT INTO m_zqln_drill (account_id, person_id, quiz, lesson, pupil, course, finished, self_reported, added_by_id, created_at,'
		. ' updated_at) VALUES (?, ?, ?, ?, ?, ?, 0, 1, ?, UTC_TIMESTAMP() - INTERVAL 31 DAY, UTC_TIMESTAMP())', [$a, $pia, $z1, $l1, $pia, $course, $pia]);
	$answer('drill_answer', 'drill', $dold);
	$dan  = $answer('drill_answer', 'drill', (int) $ctx['d']);

	$ctx += ['sf' => $sf, 'af' => $af, 'an' => $an, 'dold' => $dold, 'dan' => $dan,
		'from' => (int) $one('SELECT COALESCE(MAX(id), 0) FROM activity_log WHERE account_id = ?', [$a])];
	$child('clean', $ctx);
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

echo 'LH ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
