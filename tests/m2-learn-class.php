<?php
declare(strict_types=1);

/**
 * M2 self-test, section LO (M2 Part 7 step 7d; the "Done either way" list of
 * M2-P7-QUESTIONS-PROPOSED.md): the gradebook as setup 3 (a co-op class of 25)
 * and setup 1 (a family's School year) use it, the real files in
 * modules-src/learn/ (1.0.0) uploaded under the throwaway id zqlo
 * (modules-src/learn.md), through the real pages. Each setup is an account of
 * its own. Check names start LO, then the stage.
 *
 * The co-op: Cora (the Owner, in no course), Tess (lead of Biology and of
 * History), Lee (a second lead of Biology), 25 children (Kid 01 to Kid 25;
 * 01 to 24 in Biology, 25 only in History at first) and Pam, the parent of
 * Kid 01 and Kid 02, in no course. Biology has two lessons (Cells, Plants; a
 * practice of Plants' quiz) and two pieces of graded work (Week 1 essay out
 * of 10, Week 2 test out of 20), written by the parent as their pages would.
 *
 *   press     (Tess) the gradebook: nobody on it; the 24 children listed, not
 *             Tess, Lee or Cora; one press: 24 lines, each the child's, added
 *             by Tess (Q3)
 *   press2    (Tess) the 24 lines in order; "Everyone ... is listed", no
 *             button; a second press 404, nothing added; Kid 25 added to
 *             Biology through the members service (core.member.added), and
 *             to Garden club, a plain project (U1 Part 0b)
 *   press3    (Tess) Kid 25 listed alone; pressed before the sweep: one line;
 *             then the sweep's `join` for Kid 25 skipped quietly by `once`,
 *             not refused, still one line (Q3, Q5); in Garden club skipped
 *             too (module.json `reactions` names only Courses): no line
 *             there, no refusal (M3 decision 3 (b))
 *   mark      (Tess) each graded work's one page: a form beside each of the
 *             25 lines and no person list; 50 marks posted, each the child's
 *             (a crafted f_pupil ignored), 50 log lines "for" each child;
 *             beside Kid 01's History line on Biology's page 404; a second
 *             post beside Kid 01's line on the same stale page refused by the
 *             server, nothing written (Q4, Q5)
 *   grade     (Tess) both pages show 25 marks and no form; a second mark post
 *             404; the gradebook's 25 final-grade forms, 25 grades posted;
 *             a second grade beside Kid 03's line refused (Q5)
 *   grid      (Tess) both grids read back cell by cell for all 25 (finished,
 *             practice finished, not yet; points; the totals), the 25 final
 *             grades, no form
 *   pupil     (Kid 05) only her own row in each grid and her own final grade;
 *             her line's page; a classmate's line page 404; a classmate's mark
 *             and grade pages and a work's page 403; a crafted mark, a crafted
 *             change of a classmate's mark, a crafted press and a crafted take
 *             off refused, nothing written
 *   pam       (Pam alone) the gradebook refused: she is in no course
 *   pamfor01  (Pam acting for Kid 01) Kid 01's row only, not her sister Kid 02's;
 *             Kid 01's line page; Kid 02's 404; a crafted mark 403
 *   leave     (Tess) Kid 24 taken out of Biology through the members service;
 *             core keeps her row there as 'left' (P7-Q13 A, 7e)
 *   left      (Tess) nothing happens by itself: Kid 24's line still listed,
 *             by name, not in the bin (Q6); Biology's members page lists her
 *             under "Left" with "Add back"; Kid 23 and Kid 24 taken off
 *   bin       (Tess) 23 rows; Kid 23's marks and grade hidden with her line;
 *             "Listed, but in the bin (1): Kid 23."; a press 404; Kid 23
 *             restored from the course's Bin page
 *   restored  (Tess) 24 rows, Kid 23's row as before, her grade back
 *
 * The family: Mia (the Owner, lead of the School year), Abe, Bea and Cy (her
 * children, in the School year only) and Reading, a Course inside the year
 * with no members of its own.
 *
 *   fam       (Mia) Reading's gradebook lists the three children from the year
 *             above, not Mia; one press: three lines, each the child's (Q3)
 *   famforbea (Mia acting for Bea) Bea's line only; Abe's line page 404
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "LO <passed> <failed>". One child is one stage: the site's sheet
 * engine and the permission engine keep what they read for the whole
 * process. Everything is removed at the end, and anything a crashed run left
 * is removed first.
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
use Bfm\Core\Projects\MembershipService;

const LO_PASSWORD = 'Right-pass-m2p7d-lo';
const LO_ID       = 'zqlo';
const LO_KIDS     = 25;

/**
 * Whether a pupil who has left a course is still named on its gradebook
 * (M2-P7-QUESTIONS-PROPOSED.md, P7-Q13, asked 11-23 after this section's
 * first run: core deleted the membership row of someone taken out of a
 * project they joined directly, so |person printed nothing for them). True
 * since step 7e (P7-Q13 A: core keeps a 'left' row, 2026-11-24): the check
 * passes or fails like any other. While false it printed an OPEN line.
 */
const LO_LEFT_NAMED = true;

$stages = ['accept', 'on', 'press', 'press2', 'press3', 'mark', 'grade', 'grid', 'pupil', 'pam', 'pamfor01', 'leave', 'left', 'bin',
	'restored', 'fam', 'famforbea'];
$mode   = (string) ($argv[1] ?? 'main');

if ($mode !== 'main' && !in_array($mode, $stages, true))
	{
	echo 'usage: m2-learn-class.php [' . implode('|', $stages) . " <context file>]\n";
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
	echo '  FAIL  LO ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
	};

/** A check waiting on P7-Q13 (LO_LEFT_NAMED): until it is built, a failure is an OPEN line, not a failure. */
$held = static function (string $name, bool $ok, string $detail = '') use ($check, $mode): void
	{
	if ($ok || LO_LEFT_NAMED)
		{
		$check($name, $ok, $detail);
		return;
		}

	echo '  OPEN  LO ' . $mode . ': ' . $name . ' (waiting on P7-Q13)  (' . substr($detail, 0, 300) . ")\n";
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

/** modules-src/learn/ copied to $dir with the id rewritten to zqlo, as section LA copies it. */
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
			$text = str_replace(['"learn"', 'learn.', 'learn_', '/learn/', 'help:learn/'], ['"' . LO_ID . '"', LO_ID . '.', LO_ID . '_', '/' . LO_ID . '/', 'help:' . LO_ID . '/'], $text);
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

/** A container acting as $user in account $a (and for $for, if given), with the test's modules folder. */
$as = static function (int $a, int $user, string $mods, ?int $for = null) use ($services): Container
	{
	$c = $services();
	$c->value('modules.dir', $mods);
	$tenant = $c->get(TenantContext::class);
	$tenant->bind($a);
	$sessions = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
	$new      = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-learn-class');
	[$rec]    = $sessions->find($new->token);

	if ($for !== null)
		{
		$sessions->setActingFor($rec->id, $user, $for);
		}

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

/** A kid's name and the figures the parent wrote or the mark stage posts for them (k from 1). */
$kidName = static fn (int $k): string => sprintf('Kid %02d', $k);
$w1      = static fn (int $k): float => (float) (($k % 10) + 1);
$w2      = static fn (int $k): float => ($k % 5) * 4 + 2.5;
$gradeOf = static fn (int $k): string => ['A', 'B', 'C'][$k % 3];
$num     = static fn (mixed $v): string => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['mods'], $ctx['run']['account'], $ctx['run']['user']))
		{
		echo 'LO-' . $mode . " 0 1\n";
		exit(1);
		}

	$mods = (string) $ctx['mods'];
	$run  = (array) $ctx['run'];
	$a    = (int) $run['account'];

	try
		{
		if ($mode === 'accept' || $mode === 'on')
			{
			$why = '';

			if ($mode === 'accept')
				{
				$done = null;

				try
					{
					$done = $admin($as($a, (int) $run['user'], $mods), $a)->accept(LO_ID, LO_PASSWORD, '192.0.2.10');
					}
				catch (\Throwable $e)
					{
					$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
					}

				$check('the Modules page\'s service accepts modules-src/learn 1.0.0 (as ' . LO_ID . ')', ($done['id'] ?? '') === LO_ID,
					$why !== '' ? $why : json_encode($done));
				}

			$on = false;

			try
				{
				$on = $admin($as($a, (int) $run['user'], $mods), $a)->switchOn(LO_ID);
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage();
				}

			$check('... switched on for the ' . $run['setup'] . '\'s account by its Owner', $on === true, $why);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';

			$c    = $as($a, (int) $run['user'], $mods, isset($run['for']) ? (int) $run['for'] : null);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['course'];
			$base = '/projects/' . $P . '/' . LO_ID . '/';
			$U    = (array) $ctx['users'];
			$L    = static fn (int $k): int => (int) ($ctx['lines'][(string) $k] ?? 0);

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-learn-class'];
			$req    = static function (string $method, string $path, array $post = []) use ($app, $server, $P, $base): Request
				{
				return (new Request($method, $base . $path, [], $post, ['REQUEST_METHOD' => $method] + $server, [], $app))
					->withRouteParams(['id' => (string) $P, 'module' => LO_ID, 'path' => $path]);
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
			$post  = static fn (string $path, string $action, string $occ, array $fields, ?int $beside = null): array
				=> $hit(static fn (): Response => module_post_project($req('POST', $path, ($action === '' ? [] : [ModuleForms::ACTION_FIELD => $action,
				ModuleForms::OCCURRENCE_FIELD => $occ]) + ($beside === null ? [] : [ModuleForms::BESIDE_FIELD => (string) $beside]) + $fields),
				$deps));
			$press = static fn (): array => $post('gradebook', '', '', [ModuleForms::PART_FIELD => 'add_members']);
			$plain = static fn (array $r): string => trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($r['body']),
				ENT_QUOTES | ENT_HTML5, 'UTF-8')));
			$text  = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' ' . substr($plain($r), 0, 700);
			$rows  = static function (string $sql, array $p = []) use ($pdo): array
				{
				$s = $pdo->prepare($sql);
				$s->execute($p);

				return $s->fetchAll(\PDO::FETCH_ASSOC);
				};
			$lines   = static fn (): array => $rows('SELECT id, pupil, course, person_id, added_by_id, deleted_at FROM m_zqlo_enrollment'
				. ' WHERE account_id = ? AND course = ? ORDER BY id', [$a, $P]);
			$live    = static fn (): array => array_values(array_filter($lines(), static fn (array $l): bool => $l['deleted_at'] === null));
			$marks   = static fn (): array => $rows('SELECT id, enrollment, work, pupil, points, course, person_id, added_by_id, deleted_at'
				. ' FROM m_zqlo_mark WHERE account_id = ? ORDER BY id', [$a]);
			$results = static fn (): array => $rows('SELECT id, enrollment, pupil, grade, credits, person_id, added_by_id, deleted_at'
				. ' FROM m_zqlo_result WHERE account_id = ? ORDER BY id', [$a]);
			$logs    = static fn (string $action): array => $rows('SELECT actor_user_id, for_user_id, details FROM activity_log WHERE account_id = ?'
				. ' AND action = ? ORDER BY id', [$a, $action]);
			$besides = static function (string $html): array
				{
				$ids = [];
				$m   = [];
				preg_match_all('/<input[^>]*>/', $html, $m);

				foreach ($m[0] ?? [] as $tag)
					{
					if (str_contains($tag, 'name="' . ModuleForms::BESIDE_FIELD . '"') && preg_match('/value="(\d+)"/', $tag, $v) === 1)
						{
						$ids[] = (int) $v[1];
						}
					}

				return $ids;
				};
			/** One grid's rows by its class: each row's cells as plain text, header first. */
			$grid = static function (string $html, string $class): array
				{
				$m = [];

				if (preg_match('~<table class="table gradebook-grid ' . preg_quote($class, '~') . '">(.*?)</table>~s', $html, $m) !== 1)
					{
					return [];
					}

				$out = [];
				preg_match_all('~<tr>(.*?)</tr>~s', $m[1], $tr);

				foreach ($tr[1] as $row)
					{
					preg_match_all('~<t[hd][^>]*>(.*?)</t[hd]>~s', $row, $cells);
					$out[] = array_map(static fn (string $c): string => trim((string) preg_replace('/\s+/', ' ',
						html_entity_decode(strip_tags($c), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), $cells[1]);
					}

				return $out;
				};
			/** The final-grade list: [line id => [name, what follows it as plain text]]. */
			$finals = static function (string $html): array
				{
				preg_match_all('~<li class="gradebook-line"><a href="\./gradebook/line/(\d+)">(.*?)</a>(.*?)</li>~s', $html, $m, PREG_SET_ORDER);
				$out = [];

				foreach ($m as $one)
					{
					$out[(int) $one[1]] = [html_entity_decode($one[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'), trim((string) preg_replace('/\s+/', ' ',
						html_entity_decode(strip_tags($one[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8')))];
					}

				return $out;
				};
			$show = static fn (mixed $v): string => json_encode($v, JSON_UNESCAPED_UNICODE);

			// What the parent wrote (lessons, practices) and what the mark and grade stages post, for kid k.
			$lessonRow = static function (int $k) use ($kidName): array
				{
				$cells = $k % 2 === 1 ? 'finished' : 'not yet';
				$plant = $k % 3 === 0 ? 'finished' : ($k % 5 === 0 ? 'practice finished (self-reported)' : 'not yet');
				$n     = ($k % 2 === 1 ? 1 : 0) + ($k % 3 === 0 ? 1 : 0);

				return [$kidName($k), $cells, $plant, $n . ' of 2, ' . (int) round($n * 50) . '%'];
				};
			$workRow = static function (int $k) use ($kidName, $w1, $w2, $num): array
				{
				$t = $w1($k) + $w2($k);

				return [$kidName($k), $num($w1($k)), $num($w2($k)), $num($t) . ' of 30, ' . (int) round($t * 100 / 30) . '%'];
				};
			$lessonHead = ['Pupil', 'Cells', 'Plants', 'Lessons done'];
			$workHead   = ['Pupil', 'Week 1 essay (out of 10)', 'Week 2 test (out of 20)', 'Points so far (work not yet marked counts as 0)'];
			$holds      = "\u{201C}" . 'Take courses' . "\u{201D}";
			$W1         = (int) $ctx['works']['w1'];
			$W2         = (int) $ctx['works']['w2'];

			if ($mode === 'press')
				{
				$r = $get('gradebook');
				$p = $plain($r);
				$check('press: Tess\'s gradebook (200) says nobody is on it yet', $r['status'] === 200
					&& str_contains($p, 'Nobody is on this gradebook yet.'), $text($r));
				$want = implode(', ', array_map($kidName, range(1, 24)));
				$check('press: ... and lists the 24 children of Biology who can take it', str_contains($p, 'Not listed yet, each holding ' . $holds
					. ' here (24): ' . $want . '.'), $text($r));
				$at   = strpos($r['body'], '<div class="module-add-members">');
				$part = $at === false ? '' : html_entity_decode(strip_tags(substr($r['body'], $at, 4000)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
				$check('press: ... not Tess or Lee (leads), Cora (the Owner, in no course) or Kid 25 (History only)', $part !== ''
					&& !str_contains($part, 'Tess Teacher') && !str_contains($part, 'Lee Lead') && !str_contains($part, 'Cora Coordinator')
					&& !str_contains($part, $kidName(25)), $part);

				$r = $press();
				$check('press: one press answers 303 back to the gradebook with "Saved."', $r['status'] === 303
					&& str_ends_with($r['location'], $base . 'gradebook?done=saved'), $text($r));

				$by = [];

				foreach ($live() as $l)
					{
					$by[(int) $l['pupil']][] = $l;
					}

				$wrong = [];

				for ($k = 1; $k <= 24; $k++)
					{
					$mine = $by[(int) $U['k' . $k]] ?? [];

					if (count($mine) !== 1 || (int) $mine[0]['person_id'] !== (int) $U['k' . $k] || (int) $mine[0]['added_by_id'] !== (int) $U['tess'])
						{
						$wrong[$k] = $mine;
						}
					}

				$check('press: one line for each of the 24, the child\'s own, added by Tess', $wrong === [] && count($live()) === 24,
					$show($wrong) . ' ' . count($live()));
				}
			elseif ($mode === 'press2')
				{
				$r  = $get('gradebook');
				$fl = $finals($r['body']);
				$check('press2: the 24 lines by name, in the order added, each linking to its line\'s page', $r['status'] === 200
					&& array_keys($fl) === array_map($L, range(1, 24)) && array_column($fl, 0) === array_map($kidName, range(1, 24)),
					$show($fl));
				$check('press2: "Everyone holding ' . $holds . ' here is listed.", no button', str_contains($plain($r),
					'Everyone holding ' . $holds . ' here is listed.') && !str_contains($r['body'], 'name="' . ModuleForms::PART_FIELD . '"'), $text($r));

				$r = $press();
				$check('press2: a second press 404 (no button drawn), nothing added', $r['status'] === 404 && count($lines()) === 24, $text($r));

				$c->get(MembershipService::class)->add($P, (int) $U['k25'], (int) $ctx['contributor']);
				$check('press2: Kid 25 added to Biology through the members service', (int) $rows('SELECT COUNT(*) AS n FROM project_users'
					. " WHERE account_id = ? AND project_id = ? AND user_id = ? AND state = 'member'", [$a, $P, (int) $U['k25']])[0]['n'] === 1);

				// U1 Part 0b: Kid 25 also joins a plain project (Garden club), where Learning's `join` is not to run.
				$c->get(MembershipService::class)->add((int) $ctx['garden'], (int) $U['k25'], (int) $ctx['contributor']);
				$check('press2: Kid 25 added to Garden club (a plain project) through the members service', (int) $rows('SELECT COUNT(*) AS n'
					. " FROM project_users WHERE account_id = ? AND project_id = ? AND user_id = ? AND state = 'member'",
					[$a, (int) $ctx['garden'], (int) $U['k25']])[0]['n'] === 1);
				}
			elseif ($mode === 'press3')
				{
				$r = $get('gradebook');
				$check('press3: Kid 25 listed alone, not yet on the gradebook', str_contains($plain($r), 'Not listed yet, each holding ' . $holds
					. ' here (1): ' . $kidName(25) . '.'), $text($r));
				$r = $press();
				$check('press3: pressed before the sweep: 303, one line for Kid 25, hers, added by Tess', $r['status'] === 303
					&& count(array_filter($live(), static fn (array $l): bool => (int) $l['pupil'] === (int) $U['k25']
					&& (int) $l['person_id'] === (int) $U['k25'] && (int) $l['added_by_id'] === (int) $U['tess'])) === 1 && count($live()) === 25,
					$text($r) . ' ' . $show($lines()));

				$out = ['ran' => -1];

				foreach ($c->get(JobRegistry::class)->all() as $job)
					{
					if ($job->name() === 'modules.reactions')
						{
						$out = $job->runAccount($a);
						}
					}

				$check('press3: the sweep then hears Kid 25 joining Biology and Garden club and skips `join` quietly both times'
					. ' (`once` in Biology; Garden club not a Course, module.json `reactions`): none ran, none refused',
					($out['ran'] ?? null) === 0 && ($out['refused'] ?? null) === 0 && ($out['skipped'] ?? 0) >= 2, $show($out));
				$check('press3: ... no gradebook line in Garden club, and no refusal in the Site log (U1 Part 0b)',
					(int) $rows('SELECT COUNT(*) AS n FROM m_' . LO_ID . '_enrollment WHERE account_id = ? AND course = ?', [$a, (int) $ctx['garden']])[0]['n'] === 0
					&& (int) $rows("SELECT COUNT(*) AS n FROM activity_log WHERE account_id = ? AND action = 'module.reaction_refused'", [$a])[0]['n'] === 0);
				$check('press3: ... still one line for Kid 25 and 25 in all; no ' . LO_ID . '.enrollment.joined line',
					count(array_filter($lines(), static fn (array $l): bool => (int) $l['pupil'] === (int) $U['k25'])) === 1 && count($lines()) === 25
					&& $logs(LO_ID . '.enrollment.joined') === [], $show($lines()));
				}
			elseif ($mode === 'mark')
				{
				$all = array_map($L, range(1, LO_KIDS));

				foreach (['Week 1' => $W1, 'Week 2' => $W2] as $what => $w)
					{
					$r = $get('teach/work/' . $w);
					$check('mark: ' . $what . '\'s page (200) draws a mark form beside each of the 25 lines, in order, and no person list',
						$r['status'] === 200 && $besides($r['body']) === $all && !str_contains($r['body'], 'name="f_pupil"'),
						$text($r) . ' ' . $show($besides($r['body'])));
					}

				$bad = [];

				for ($k = 1; $k <= LO_KIDS; $k++)
					{
					foreach ([[$W1, $w1($k)], [$W2, $w2($k)]] as [$w, $pts])
						{
						// Kid 01's first post carries a crafted f_pupil naming her sister: the site fills the pupil from the line.
						$extra = $k === 1 && $w === $W1 ? ['f_pupil' => (string) $U['k2']] : [];
						$r     = $post('teach/work/' . $w, 'add_mark', '1', ['f_points' => $num($pts), 'f_comment' => ''] + $extra, $L($k));

						if ($r['status'] !== 303)
							{
							$bad[] = $k . '/' . $w . ': ' . $text($r);
							}
						}
					}

				$check('mark: 50 marks posted, one beside each line on each page, each 303', $bad === [], implode(' | ', array_slice($bad, 0, 3)));

				$wrong = [];
				$got   = [];

				foreach ($marks() as $m)
					{
					$got[(int) $m['enrollment'] . ':' . (int) $m['work']] = $m;
					}

				for ($k = 1; $k <= LO_KIDS; $k++)
					{
					foreach ([[$W1, $w1($k)], [$W2, $w2($k)]] as [$w, $pts])
						{
						$m = $got[$L($k) . ':' . $w] ?? null;

						if ($m === null || (int) $m['person_id'] !== (int) $U['k' . $k] || (int) $m['pupil'] !== (int) $U['k' . $k]
							|| (int) $m['added_by_id'] !== (int) $U['tess'] || (int) $m['course'] !== $P || $num($m['points']) !== $num($pts))
							{
							$wrong[] = [$k, $w, $m];
							}
						}
					}

				$check('mark: each mark the child\'s own (Kid 01\'s too, despite the crafted f_pupil), added by Tess, with its points, 50 in all',
					$wrong === [] && count($marks()) === 50, $show(array_slice($wrong, 0, 2)) . ' ' . count($marks()));

				$log   = $logs(LO_ID . '.mark.added');
				$fors  = array_map(static fn (array $l): int => (int) (json_decode((string) $l['details'], true)['for_person'] ?? 0), $log);
				$wantF = [];

				for ($k = 1; $k <= LO_KIDS; $k++)
					{
					$wantF[] = (int) $U['k' . $k];
					$wantF[] = (int) $U['k' . $k];
					}

				$check('mark: 50 ' . LO_ID . '.mark.added lines by Tess, each "for" its child', count($log) === 50 && $fors === $wantF
					&& array_filter($log, static fn (array $l): bool => (int) $l['actor_user_id'] !== (int) $U['tess']) === [], $show(array_slice($log, 0, 2)));

				$before = count($marks());
				$r      = $post('teach/work/' . $W1, 'add_mark', '1', ['f_points' => '5'], (int) $ctx['historyLine']);
				$check('mark: a post on Biology\'s Week 1 page beside Kid 01\'s History line (Tess may see it): 404, nothing written',
					$r['status'] === 404 && count($marks()) === $before, $text($r));

				// The page this process drew still has a form beside Kid 01's line; the server's `once` holds anyway.
				$r = $post('teach/work/' . $W1, 'add_mark', '1', ['f_points' => '1'], $L(1));
				$check('mark: a second mark beside Kid 01\'s line from the same (stale) page refused (' . $r['status'] . '), nothing written',
					in_array($r['status'], [404, 422], true) && count($marks()) === $before, $text($r));
				}
			elseif ($mode === 'grade')
				{
				foreach (['Week 1' => $W1, 'Week 2' => $W2] as $what => $w)
					{
					$r = $get('teach/work/' . $w);
					$n = preg_match_all('~<a class="change" href="\.\./mark/\d+">Change</a>~', $r['body']);
					$check('grade: ' . $what . '\'s page shows 25 marks with a Change link and no form', $r['status'] === 200 && $n === LO_KIDS
						&& $besides($r['body']) === [], $text($r));
					}

				$before = count($marks());
				$r      = $post('teach/work/' . $W2, 'add_mark', '1', ['f_points' => '3'], $L(2));
				$check('grade: a second mark beside Kid 02\'s line: 404 (no form drawn beside it), nothing written', $r['status'] === 404
					&& count($marks()) === $before, $text($r));

				$r   = $get('gradebook');
				$all = array_map($L, range(1, LO_KIDS));
				$check('grade: the gradebook draws a final-grade form beside each of the 25 lines', $r['status'] === 200 && $besides($r['body']) === $all,
					$show($besides($r['body'])));

				$bad = [];

				for ($k = 1; $k <= LO_KIDS; $k++)
					{
					$r = $post('gradebook', 'add_result', '1', ['f_grade' => $gradeOf($k), 'f_credits' => '1'], $L($k));

					if ($r['status'] !== 303)
						{
						$bad[] = $k . ': ' . $text($r);
						}
					}

				$res   = $results();
				$wrong = array_values(array_filter($res, static function (array $x) use ($U, $L, $gradeOf, $num): bool
					{
					for ($k = 1; $k <= LO_KIDS; $k++)
						{
						if ((int) $x['enrollment'] === $L($k))
							{
							return (int) $x['person_id'] !== (int) $U['k' . $k] || $x['grade'] !== $gradeOf($k) || $num($x['credits']) !== '1'
								|| (int) $x['added_by_id'] !== (int) $U['tess'];
							}
						}

					return true;
					}));
				$check('grade: 25 final grades posted (303 each), each the child\'s, added by Tess', $bad === [] && count($res) === LO_KIDS && $wrong === [],
					implode(' | ', array_slice($bad, 0, 2)) . ' ' . $show(array_slice($wrong, 0, 2)));

				$r = $post('gradebook', 'add_result', '1', ['f_grade' => 'A+'], $L(3));
				$check('grade: a second final grade beside Kid 03\'s line from the same (stale) page refused (' . $r['status'] . '), nothing written',
					in_array($r['status'], [404, 422], true) && count($results()) === LO_KIDS, $text($r));
				}
			elseif ($mode === 'grid')
				{
				$r       = $get('gradebook');
				$lessons = $grid($r['body'], 'lessons-grid');
				$work    = $grid($r['body'], 'work-grid');
				$wantL   = array_merge([$lessonHead], array_map($lessonRow, range(1, LO_KIDS)));
				$wantW   = array_merge([$workHead], array_map($workRow, range(1, LO_KIDS)));
				$diffL   = array_values(array_filter(array_keys($wantL), static fn (int $i): bool => ($lessons[$i] ?? null) !== $wantL[$i]));
				$diffW   = array_values(array_filter(array_keys($wantW), static fn (int $i): bool => ($work[$i] ?? null) !== $wantW[$i]));
				$check('grid: the lessons grid, all 25 rows cell by cell (finished, practice finished, not yet; lessons done)', $r['status'] === 200
					&& $diffL === [] && count($lessons) === LO_KIDS + 1, $show(array_map(static fn (int $i): array => [$lessons[$i] ?? null, $wantL[$i]],
					array_slice($diffL, 0, 2))) . ' ' . count($lessons));
				$check('grid: the graded work grid, all 25 rows cell by cell (each mark; points of 30 and the percent)', $diffW === []
					&& count($work) === LO_KIDS + 1, $show(array_map(static fn (int $i): array => [$work[$i] ?? null, $wantW[$i]],
					array_slice($diffW, 0, 2))) . ' ' . count($work));

				$fl   = $finals($r['body']);
				$want = [];

				for ($k = 1; $k <= LO_KIDS; $k++)
					{
					$want[$L($k)] = [$kidName($k), 'Final grade: ' . $gradeOf($k) . ' (credits: 1)'];
					}

				$check('grid: the 25 final grades, each on its line, and no form left', $fl === $want && $besides($r['body']) === [],
					$show(array_slice($fl, 0, 2, true)));

				foreach ([1, 13, 25] as $k)
					{
					$check('grid: ' . $kidName($k) . '\'s name links to her line\'s page in both grids and the list',
						substr_count($r['body'], '<a href="./gradebook/line/' . $L($k) . '">') === 3, $text($r));
					}
				}
			elseif ($mode === 'pupil')
				{
				$k       = 5;
				$r       = $get('gradebook');
				$lessons = $grid($r['body'], 'lessons-grid');
				$work    = $grid($r['body'], 'work-grid');
				$p       = $plain($r);
				$check('pupil: Kid 05\'s gradebook (200): her own row in the lessons grid and no other', $r['status'] === 200
					&& $lessons === [$lessonHead, $lessonRow($k)], $show($lessons));
				$check('pupil: ... and in the graded work grid, points possible the course\'s', $work === [$workHead, $workRow($k)], $show($work));
				$check('pupil: ... her own final grade and no other line', $finals($r['body']) === [$L($k) => [$kidName($k),
					'Final grade: ' . $gradeOf($k) . ' (credits: 1)']], $show($finals($r['body'])));
				$others = array_values(array_filter(array_map($kidName, range(1, LO_KIDS)), static fn (string $n): bool => $n !== 'Kid 05'
					&& str_contains($p, $n)));
				$check('pupil: no classmate\'s name anywhere on the page, no form and no button', $others === [] && $besides($r['body']) === []
					&& !str_contains($r['body'], 'name="' . ModuleForms::PART_FIELD . '"') && !str_contains($p, 'Not listed yet'), $show($others));

				$r = $get('gradebook/line/' . $L($k));
				$check('pupil: her line\'s page: both marks out of 10 and 20, her final grade, no teacher links', $r['status'] === 200
					&& str_contains($plain($r), 'Week 1 essay: ' . $num($w1($k)) . ' of 10') && str_contains($plain($r), 'Week 2 test: ' . $num($w2($k)) . ' of 20')
					&& str_contains($plain($r), 'Final grade: ' . $gradeOf($k) . ' (credits: 1)') && !str_contains($plain($r), 'Change the'), $text($r));

				$six     = (int) $U['k6'];
				$sixMark = 0;
				$sixRes  = 0;

				foreach ($marks() as $m)
					{
					$sixMark = $sixMark === 0 && (int) $m['pupil'] === $six ? (int) $m['id'] : $sixMark;
					}

				foreach ($results() as $x)
					{
					$sixRes = (int) $x['pupil'] === $six ? (int) $x['id'] : $sixRes;
					}

				$r = $get('gradebook/line/' . $L(6));
				$check('pupil: a classmate\'s (Kid 06\'s) line page is 404 for her', $r['status'] === 404, $text($r));

				foreach (['Kid 06\'s mark\'s page' => 'teach/mark/' . $sixMark, 'Kid 06\'s final grade\'s page' => 'teach/result/' . $sixRes,
					'Week 1\'s page' => 'teach/work/' . $W1] as $what => $path)
					{
					$r = $get($path);
					$check('pupil: ' . $what . ' is 403 for her (Teach)', $r['status'] === 403, $text($r));
					}

				$before = [count($marks()), $show($marks()), $show($results()), count($live())];
				$tries  = [
					'a mark beside her own line' => $post('teach/work/' . $W1, 'add_mark', '1', ['f_points' => '10'], $L($k)),
					'a change of Kid 06\'s mark' => $post('teach/mark/' . $sixMark, 'change_mark', '1', ['f_points' => '0', 'f_comment' => '']),
					'a press of the add-everyone button' => $press(),
					'taking Kid 06 off' => $post('gradebook/line/' . $L(6), 'take_off', '1', [ModuleForms::CONFIRM_FIELD => '1']),
					];

				foreach ($tries as $what => $r)
					{
					$check('pupil: a crafted post, ' . $what . ': refused (' . $r['status'] . ')', in_array($r['status'], [403, 404], true), $text($r));
					}

				$check('pupil: ... nothing written: every mark, grade and line as before', [count($marks()), $show($marks()), $show($results()),
					count($live())] === $before);
				}
			elseif ($mode === 'pam')
				{
				$r = $get('gradebook');
				$check('pam: Pam alone, in no course, is refused the gradebook (' . $r['status'] . ')', in_array($r['status'], [403, 404], true), $text($r));
				}
			elseif ($mode === 'pamfor01')
				{
				$r       = $get('gradebook');
				$lessons = $grid($r['body'], 'lessons-grid');
				$work    = $grid($r['body'], 'work-grid');
				$check('pamfor01: Pam acting for Kid 01 sees Kid 01\'s row in each grid and nobody else\'s', $r['status'] === 200
					&& $lessons === [$lessonHead, $lessonRow(1)] && $work === [$workHead, $workRow(1)], $show([$lessons, $work]) . ' ' . $text($r));
				$check('pamfor01: ... her final grade only, not her sister Kid 02\'s, and no form', $finals($r['body']) === [$L(1) => [$kidName(1),
					'Final grade: ' . $gradeOf(1) . ' (credits: 1)']] && !str_contains($plain($r), $kidName(2)) && $besides($r['body']) === [],
					$show($finals($r['body'])));

				$r = $get('gradebook/line/' . $L(1));
				$check('pamfor01: Kid 01\'s line page (200) with her marks', $r['status'] === 200 && str_contains($plain($r), 'Gradebook: Kid 01')
					&& str_contains($plain($r), 'Week 1 essay: ' . $num($w1(1)) . ' of 10'), $text($r));
				$r = $get('gradebook/line/' . $L(2));
				$check('pamfor01: Kid 02\'s line page 404 while acting for Kid 01', $r['status'] === 404, $text($r));

				$before = count($marks());
				$r      = $post('teach/work/' . $W1, 'add_mark', '1', ['f_points' => '10'], $L(1));
				$check('pamfor01: a crafted mark beside Kid 01\'s line: 403, nothing written', $r['status'] === 403 && count($marks()) === $before, $text($r));
				}
			elseif ($mode === 'leave')
				{
				$c->get(MembershipService::class)->remove($P, (int) $U['k24']);
				$check('leave: Kid 24 taken out of Biology through the members service', (int) $rows('SELECT COUNT(*) AS n FROM project_users'
					. " WHERE account_id = ? AND project_id = ? AND user_id = ? AND state = 'member'", [$a, $P, (int) $U['k24']])[0]['n'] === 0);
				$check('leave: ... her row kept there as "left" (P7-Q13 A)', array_column($rows('SELECT state FROM project_users'
					. ' WHERE account_id = ? AND project_id = ? AND user_id = ?', [$a, $P, (int) $U['k24']]), 'state') === ['left']);
				}
			elseif ($mode === 'left')
				{
				$r       = $get('gradebook');
				$lessons = $grid($r['body'], 'lessons-grid');
				$fl      = $finals($r['body']);
				$l24     = array_values(array_filter($lines(), static fn (array $l): bool => (int) $l['pupil'] === (int) $U['k24']));
				$check('left: nothing happens by itself: Kid 24\'s line is still on the gradebook, not in the bin (Q6)', count($lessons) === LO_KIDS + 1
					&& isset($fl[$L(24)]) && count($l24) === 1 && $l24[0]['deleted_at'] === null, $show($l24) . ' ' . count($lessons));
				$held('left: ... and still named, so the teacher can tell whose line to take off', ($fl[$L(24)][0] ?? null) === $kidName(24)
					&& ($lessons[24][0] ?? null) === $kidName(24), $show([$fl[$L(24)] ?? null, $lessons[24] ?? null]));

				require_once $basePath . '/core/pages/projects.php';
				$mr = $hit(static fn (): Response => project_members((new Request('GET', '/projects/' . $P . '/members', [], [],
					['REQUEST_METHOD' => 'GET'] + $server, [], $app))->withRouteParams(['id' => (string) $P]), $deps));
				$lt = [];
				preg_match('~<table class="table members-left">(.*?)</table>~s', $mr['body'], $lt);
				$check('left: Biology\'s members page lists Kid 24 under "Left" with "Add back", and only her', $mr['status'] === 200
					&& str_contains($mr['body'], '<h2>Left</h2>') && str_contains($lt[1] ?? '', $kidName(24))
					&& str_contains($lt[1] ?? '', '/projects/' . $P . '/members/' . (int) $U['k24'] . '/add-back')
					&& substr_count($lt[1] ?? '', '/add-back"') === 1, $text($mr));

				foreach ([23, 24] as $k)
					{
					$r = $post('gradebook/line/' . $L($k), 'take_off', '1', [ModuleForms::CONFIRM_FIELD => '1']);
					$check('left: ' . $kidName($k) . ' taken off (303 to the gradebook, the line in the bin)', $r['status'] === 303
						&& str_ends_with($r['location'], $base . 'gradebook?done=removed'), $text($r));
					}

				$check('left: ... 23 lines left, their marks and grades not in the bin themselves', count($live()) === LO_KIDS - 2
					&& array_filter($marks(), static fn (array $m): bool => $m['deleted_at'] !== null) === []
					&& array_filter($results(), static fn (array $x): bool => $x['deleted_at'] !== null) === [], (string) count($live()));
				}
			elseif ($mode === 'bin')
				{
				$r       = $get('gradebook');
				$lessons = $grid($r['body'], 'lessons-grid');
				$work    = $grid($r['body'], 'work-grid');
				$keep    = array_values(array_diff(range(1, LO_KIDS), [23, 24]));
				$check('bin: both grids hold the 23 other rows exactly as before', $lessons === array_merge([$lessonHead], array_map($lessonRow, $keep))
					&& $work === array_merge([$workHead], array_map($workRow, $keep)), count($lessons) . ' ' . count($work));
				$fl = $finals($r['body']);
				$check('bin: Kid 23\'s line, marks and final grade hidden with her line', !isset($fl[$L(23)]) && count($fl) === LO_KIDS - 2
					&& !str_contains((string) preg_replace('~<div class="module-add-members">.*~s', '', $r['body']), $kidName(23)), $show(array_keys($fl)));
				$check('bin: "Listed, but in the bin (1): Kid 23." (Kid 24, no longer in Biology, is not listed), no button',
					str_contains($plain($r), 'Listed, but in the bin (1): Kid 23.') && !str_contains($r['body'], 'name="' . ModuleForms::PART_FIELD . '"'),
					$text($r));
				$r = $press();
				$check('bin: a press 404: a line in the bin is not added again (`once`)', $r['status'] === 404 && count($lines()) === LO_KIDS, $text($r));

				$r = $get('teach/work/' . $W1);
				$check('bin: Week 1\'s page lists 23 lines; Kid 23\'s and her mark are hidden', $r['status'] === 200
					&& !str_contains($plain($r), $kidName(23)) && preg_match_all('~<li class="marking-line">~', $r['body']) === LO_KIDS - 2, $text($r));

				$restore = (new Request('POST', '/projects/' . $P . '/bin/' . LO_ID . '/enrollment/' . $L(23) . '/restore', [], [],
					['REQUEST_METHOD' => 'POST'] + $server, [], $app))->withRouteParams(['id' => (string) $P, 'module' => LO_ID,
					'table' => 'enrollment', 'row' => (string) $L(23)]);
				$r = $hit(static fn (): Response => module_row_restore($restore, $deps));
				$check('bin: Kid 23 restored from the course\'s Bin page (303 back to it)', $r['status'] === 303
					&& $r['location'] === '/projects/' . $P . '/bin?done=row-restored' && count($live()) === LO_KIDS - 1, $text($r));
				}
			elseif ($mode === 'restored')
				{
				$r       = $get('gradebook');
				$lessons = $grid($r['body'], 'lessons-grid');
				$work    = $grid($r['body'], 'work-grid');
				$keep    = array_values(array_diff(range(1, LO_KIDS), [24]));
				$check('restored: 24 rows, Kid 23\'s with her lessons and marks as before', $lessons === array_merge([$lessonHead], array_map($lessonRow, $keep))
					&& $work === array_merge([$workHead], array_map($workRow, $keep)), $show([$lessons[23] ?? null, $work[23] ?? null]));
				$check('restored: ... and her final grade back', ($finals($r['body'])[$L(23)] ?? null) === [$kidName(23), 'Final grade: '
					. $gradeOf(23) . ' (credits: 1)'], $show($finals($r['body'])[$L(23)] ?? null));
				}
			elseif ($mode === 'fam')
				{
				$r    = $get('gradebook');
				$p    = $plain($r);
				$at   = strpos($r['body'], '<div class="module-add-members">');
				$part = $at === false ? '' : html_entity_decode(strip_tags(substr($r['body'], $at, 3000)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
				$check('fam: Reading\'s gradebook (200), for Mia, lists her three children from the School year above',
					$r['status'] === 200 && str_contains($p, 'Not listed yet, each holding ' . $holds . ' here (3): Abe Home, Bea Home, Cy Home.'), $text($r));
				$check('fam: ... not Mia (the Owner, the year\'s lead)', $part !== '' && !str_contains($part, 'Mia Home'), $part);

				$r   = $press();
				$fam = $live();
				$who = array_map(static fn (array $l): array => [(int) $l['pupil'], (int) $l['person_id'], (int) $l['added_by_id']], $fam);
				$check('fam: one press: 303, three lines, each the child\'s, added by Mia', $r['status'] === 303 && $who === [
					[(int) $U['abe'], (int) $U['abe'], (int) $U['mia']], [(int) $U['bea'], (int) $U['bea'], (int) $U['mia']],
					[(int) $U['cy'], (int) $U['cy'], (int) $U['mia']]], $text($r) . ' ' . $show($who));
				}
			elseif ($mode === 'famforbea')
				{
				$r  = $get('gradebook');
				$fl = $finals($r['body']);
				$check('famforbea: Mia acting for Bea sees Bea\'s line only', $r['status'] === 200 && array_column($fl, 0) === ['Bea Home']
					&& !str_contains($plain($r), 'Abe Home') && !str_contains($plain($r), 'Cy Home'), $show($fl) . ' ' . $text($r));
				$r = $get('gradebook/line/' . $L(2));
				$check('famforbea: ... and Abe\'s line page is 404 while she acts for Bea', $r['status'] === 404, $text($r));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'LO-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-lo-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\ALO-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-learn-class.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqlo\\_%'")
		->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id = 'zqlo'");
		}

	$pdo->exec("DELETE FROM modules WHERE id = 'zqlo'");
	$pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'zqlo%'");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqlo.%'");
	$pdo->exec("UPDATE projects SET kind = NULL WHERE kind LIKE 'zqlo\\_%'");
	};

$accounts = [];

try
	{
	$clear();
	$copyAs($mods . DIRECTORY_SEPARATOR . LO_ID);

	$hash = PasswordHasher::hash(LO_PASSWORD);

	/** An account of its own for a setup, with the starting roles and the grants the module suggests. */
	$account = static function (string $name) use ($pdo, $ins, $q, &$accounts): array
		{
		$a = $ins('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (?, ?, ?, NOW())',
			[$name, 'selftest-' . bin2hex(random_bytes(4)), 'America/Chicago']);
		$accounts[] = $a;
		$keys = bfm_selftest_seed($pdo, $a);

		// The grants the module suggests (module.json `roles`), as "Add suggested roles" would add them.
		foreach (['lead' => ['teach', 'see_all'], 'full' => ['take', 'teach', 'see_all'], 'contributor' => ['take'], 'restricted' => ['take']]
			as $role => $perms)
			{
			foreach ($perms as $perm)
				{
				if (isset($keys[$role]))
					{
					$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], LO_ID . '.' . $perm]);
					}
				}
			}

		return [$a, $keys];
		};
	$person = static function (int $a, array $keys, string $login, string $name, bool $owner) use ($pdo, $hash): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name, 'h' => $hash,
			'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$project = static fn (int $a, ?int $parent, string $name, ?string $kind, int $by): int => $ins('INSERT INTO projects (account_id, parent_id,'
		. ' name, description, kind, created_by_id, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())', [$a, $parent, $name, '', $kind, $by]);
	$member = static fn (int $a, array $keys, int $p, int $u, string $role) => $q("INSERT INTO project_users (account_id, project_id, user_id,"
		. " state, role_id, via, added_by_id, created_at) VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $p, $u, $keys[$role]]);
	$link = static fn (int $a, int $parent, int $kid) => $q('INSERT INTO user_links (account_id, user_id, for_user_id, created_by_id, created_at,'
		. ' copy_notices) VALUES (?, ?, ?, NULL, NOW(), 0)', [$a, $parent, $kid]);
	$linesOf = static function (int $a, int $p) use ($q): array
		{
		$out = [];

		foreach ($q('SELECT id, pupil FROM m_zqlo_enrollment WHERE account_id = ? AND course = ? ORDER BY id', [$a, $p])->fetchAll(\PDO::FETCH_ASSOC) as $l)
			{
			$out[(int) $l['pupil']] = (int) $l['id'];
			}

		return $out;
		};

	// ------------------------------------------------------------- the co-op
	[$ca, $ck] = $account('M2 gradebook: a co-op');
	$U = ['cora' => $person($ca, $ck, 'cora@lo.local', 'Cora Coordinator', true), 'tess' => $person($ca, $ck, 'tess@lo.local', 'Tess Teacher', false),
		'lee' => $person($ca, $ck, 'lee@lo.local', 'Lee Lead', false), 'pam' => $person($ca, $ck, 'pam@lo.local', 'Pam Parent', false)];

	for ($k = 1; $k <= LO_KIDS; $k++)
		{
		$U['k' . $k] = $person($ca, $ck, sprintf('k%02d@lo.local', $k), $kidName($k), false);
		}

	$link($ca, $U['pam'], $U['k1']);
	$link($ca, $U['pam'], $U['k2']);

	// ------------------------------------------------------------- the family
	[$fa, $fk] = $account('M2 gradebook: a family');
	$F = ['mia' => $person($fa, $fk, 'mia@lo.local', 'Mia Home', true), 'abe' => $person($fa, $fk, 'abe@lo.local', 'Abe Home', false),
		'bea' => $person($fa, $fk, 'bea@lo.local', 'Bea Home', false), 'cy' => $person($fa, $fk, 'cy@lo.local', 'Cy Home', false)];

	foreach (['abe', 'bea', 'cy'] as $kid)
		{
		$link($fa, $F['mia'], $F[$kid]);
		}

	$base = ['mods' => $mods];

	if (!$child('accept', $base + ['run' => ['account' => $ca, 'user' => $U['cora'], 'setup' => 'co-op']]))
		{
		throw new \RuntimeException('the copy of modules-src/learn was not accepted and switched on, so its gradebook cannot be tried');
		}

	$child('on', $base + ['run' => ['account' => $fa, 'user' => $F['mia'], 'setup' => 'family']]);

	// The co-op's courses, people and content, as their pages would have made them.
	$bio = $project($ca, null, 'Biology', LO_ID . '_course', $U['cora']);
	$his = $project($ca, null, 'History', LO_ID . '_course', $U['cora']);
	// U1 Part 0b (M3 decision 3 (b)): a plain project, where `join` must not run (module.json `reactions`).
	$garden = $project($ca, null, 'Garden club', null, $U['cora']);
	$member($ca, $ck, $bio, $U['tess'], 'lead');
	$member($ca, $ck, $bio, $U['lee'], 'lead');
	$member($ca, $ck, $his, $U['tess'], 'lead');
	$member($ca, $ck, $garden, $U['tess'], 'lead');

	for ($k = 1; $k <= 24; $k++)
		{
		$member($ca, $ck, $bio, $U['k' . $k], 'contributor');
		}

	$member($ca, $ck, $his, $U['k1'], 'contributor');
	$member($ca, $ck, $his, $U['k25'], 'contributor');

	$unit   = $ins('INSERT INTO m_zqlo_unit (account_id, title, position, course, added_by_id, created_at, updated_at) VALUES (?, ?, 1, ?, ?, NOW(), NOW())',
		[$ca, 'Life', $bio, $U['tess']]);
	$lesson = static fn (string $title, int $pos): int => $ins('INSERT INTO m_zqlo_lesson (account_id, title, body, position, unit, opens_after,'
		. ' course, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, NULL, ?, ?, NOW(), NOW())',
		[$ca, $title, 'Text of ' . $title . '.', $pos, $unit, $bio, $U['tess']]);
	$cells  = $lesson('Cells', 1);
	$plants = $lesson('Plants', 2);
	$quiz   = $ins('INSERT INTO m_zqlo_quiz (account_id, lesson, title, course, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())',
		[$ca, $plants, 'Plants check', $bio, $U['tess']]);

	for ($k = 1; $k <= LO_KIDS; $k++)
		{
		$u = $U['k' . $k];

		foreach ([[$k % 2 === 1, $cells], [$k % 3 === 0, $plants]] as [$did, $l])
			{
			if ($did)
				{
				$ins('INSERT INTO m_zqlo_done (account_id, person_id, lesson, pupil, course, finished, added_by_id, created_at, updated_at)'
					. ' VALUES (?, ?, ?, ?, ?, 1, ?, NOW(), NOW())', [$ca, $u, $l, $u, $bio, $u]);
				}
			}

		if ($k % 5 === 0)
			{
			$ins('INSERT INTO m_zqlo_drill (account_id, person_id, quiz, lesson, pupil, course, finished, self_reported, added_by_id,'
				. ' created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, 1, 1, ?, NOW(), NOW())', [$ca, $u, $quiz, $plants, $u, $bio, $u]);
			}
		}

	$work = static fn (string $title, int $outOf, int $pos): int => $ins('INSERT INTO m_zqlo_work (account_id, title, out_of, position, course,'
		. ' added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())', [$ca, $title, $outOf, $pos, $bio, $U['tess']]);
	$works = ['w1' => $work('Week 1 essay', 10, 1), 'w2' => $work('Week 2 test', 20, 2)];

	// Kid 01's line in History, which Tess teaches too: a Biology page must refuse a form beside it.
	$historyLine = $ins('INSERT INTO m_zqlo_enrollment (account_id, pupil, course, person_id, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, ?, ?, ?, NOW(), NOW())', [$ca, $U['k1'], $his, $U['k1'], $U['tess']]);

	$coop = static function (string $stage, int $user, ?int $for = null) use ($child, $base, $ca, $bio, $garden, $U, $ck, $works, $historyLine, $linesOf): void
		{
		$lines = [];

		foreach ($linesOf($ca, $bio) as $pupil => $id)
			{
			$k = array_search($pupil, $U, true);

			if (is_string($k) && str_starts_with($k, 'k'))
				{
				$lines[substr($k, 1)] = $id;
				}
			}

		$child($stage, $base + ['run' => ['account' => $ca, 'user' => $user] + ($for === null ? [] : ['for' => $for]), 'course' => $bio,
			'users' => $U, 'lines' => $lines, 'works' => $works, 'historyLine' => $historyLine, 'contributor' => $ck['contributor'], 'garden' => $garden]);
		};

	foreach (['press', 'press2', 'press3', 'mark', 'grade', 'grid'] as $stage)
		{
		$coop($stage, $U['tess']);
		}

	$coop('pupil', $U['k5']);
	$coop('pam', $U['pam']);
	$coop('pamfor01', $U['pam'], $U['k1']);

	foreach (['leave', 'left', 'bin', 'restored'] as $stage)
		{
		$coop($stage, $U['tess']);
		}

	// ------------------------------------------------------------- the family's School year
	$year    = $project($fa, null, 'School year 2026-27', null, $F['mia']);
	$reading = $project($fa, $year, 'Reading', LO_ID . '_course', $F['mia']);
	$member($fa, $fk, $year, $F['mia'], 'lead');

	foreach (['abe', 'bea', 'cy'] as $kid)
		{
		$member($fa, $fk, $year, $F[$kid], 'contributor');
		}

	$fam = static function (string $stage, int $user, ?int $for = null) use ($child, $base, $fa, $reading, $F, $linesOf, $works): void
		{
		$ids   = $linesOf($fa, $reading);
		$lines = ['1' => $ids[$F['abe']] ?? 0, '2' => $ids[$F['abe']] ?? 0, '3' => $ids[$F['bea']] ?? 0, '4' => $ids[$F['cy']] ?? 0];
		// famforbea reads Abe's line as line 2 (the co-op's "a classmate"), so both 1 and 2 are Abe's.
		$child($stage, $base + ['run' => ['account' => $fa, 'user' => $user] + ($for === null ? [] : ['for' => $for]), 'course' => $reading,
			'users' => $F, 'lines' => $lines, 'works' => ['w1' => 0, 'w2' => 0]]);
		};
	$fam('fam', $F['mia']);
	$fam('famforbea', $F['mia'], $F['bea']);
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

		foreach ($accounts as $acct)
			{
			bfm_selftest_purge($pdo, (int) $acct);
			$pdo->prepare('DELETE FROM accounts WHERE id = ?')->execute([(int) $acct]);
			}
		}
	catch (\Throwable $e)
		{
		$check('cleaned up', false, get_class($e) . ': ' . $e->getMessage());
		}

	$rmTree($tmp);
	$check('nothing left: no zqlo table, module row, project of its kind, account or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqlo\\_%'") === 0 && (int) $one("SELECT COUNT(*) FROM modules WHERE id = 'zqlo'") === 0
		&& (int) $one("SELECT COUNT(*) FROM projects WHERE kind LIKE 'zqlo\\_%'") === 0 && !is_dir($tmp)
		&& ($accounts === [] || (int) $one('SELECT COUNT(*) FROM accounts WHERE id IN (' . implode(',', array_map('intval', $accounts)) . ')') === 0));
	}

echo 'LO ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
