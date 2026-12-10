<?php
declare(strict_types=1);

/**
 * M2 self-test, section LM (M2 Part 7 step 7b; P7-Q4 A, Q5 A, Q8 A, Q10 A):
 * graded work, marks and final grades, the real files in modules-src/learn/
 * (0.15.0) uploaded under the throwaway id zqlr (modules-src/learn.md), through
 * the real pages. The three pupils' gradebook lines are written by the parent
 * (section LL tries how lines are made). Check names start LM.
 *
 *   accept    (child) the copy accepted and switched on (`work`, `mark` and
 *             `result`; add_mark and add_result `beside enrollment`, `for
 *             pupil from enrollment`, `once`; the pages teach/work/#,
 *             teach/mark/# and teach/result/#)
 *   work      (child, Tess, the course's lead) the Teach tab says there is no
 *             graded work yet; "Week 1 essay" out of 10 added: 303 to its own
 *             page; "Week 2 quiz" out of 20; the Teach tab lists both
 *   mark      (child, Tess) Week 1's page: a mark form beside each pupil's
 *             line, no person list; beside Ann's: 303, the mark Ann's, added
 *             by Tess, for her line and this work, its log line "for" Ann;
 *             beside Bob's, 7.5; the page then shows both marks with a Change
 *             link and a form beside Cy's line only; a second post beside
 *             Ann's line 404 (no form drawn beside it now)
 *   grade     (child, Tess) the gradebook: a final-grade form beside each line;
 *             beside Ann's, "A" with 1 credit: 303, Ann's; the gradebook then
 *             shows "Final grade: A (credits: 1)" on Ann's line and forms on
 *             the other two
 *   pupil     (child, Ann) her gradebook: her line, her final grade, no form;
 *             her line's page: Week 1 "9 of 10" with the comment, Week 2 "not
 *             yet marked", her final grade, no teacher links; Bob's line's page
 *             404; Week 1's page, her mark's page and her grade's page 403; a
 *             crafted mark post beside her own line 403, nothing written
 *   change    (child, Tess) Ann's line's page links to her mark's and grade's
 *             pages; her mark's page names her and the work; changed to 10:
 *             303, still Ann's; her grade changed to "A-": 303; her mark put
 *             in the bin (the confirm page names "Ann Able"; 303 to the
 *             gradebook, "Removed."); Week 1's page draws a form beside Ann's
 *             line again, and its post is refused by `once` (422, the mark in
 *             the bin), nothing written
 *   takeoff   (child, Tess) Bob taken off the gradebook: Week 1's page lists
 *             Ann and Cy only; Bob's mark is hidden with his line (the mark
 *             itself is not in the bin)
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "LM <passed> <failed>". One child is one stage: the site's sheet
 * engine keeps the rows it read for the whole process. Everything is removed
 * at the end, and anything a crashed run left is removed first.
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

const LM_PASSWORD = 'Right-pass-m2p7s-lm';
const LM_ID       = 'zqlr';

$stages = ['accept', 'work', 'mark', 'grade', 'pupil', 'change', 'takeoff'];
$mode   = (string) ($argv[1] ?? 'main');

if ($mode !== 'main' && !in_array($mode, $stages, true))
	{
	echo 'usage: m2-learn-marks.php [' . implode('|', $stages) . " <context file>]\n";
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
	echo '  FAIL  LM ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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

/** modules-src/learn/ copied to $dir with the id rewritten to zqlr, as section LA copies it. */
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
			$text = str_replace(['"learn"', 'learn.', 'learn_', '/learn/', 'help:learn/'], ['"' . LM_ID . '"', LM_ID . '.', LM_ID . '_', '/' . LM_ID . '/', 'help:' . LM_ID . '/'], $text);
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
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-learn-marks');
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
		echo 'LM-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owen'], $mods), $a)->accept(LM_ID, LM_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts modules-src/learn 0.15.0 (as ' . LM_ID . ') with graded work, marks and final grades',
				($done['id'] ?? '') === LM_ID, $why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods), $a)->switchOn(LM_ID) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';

			$c    = $as($a, (int) $ctx[$mode === 'pupil' ? 'ann' : 'tess'], $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['course'];
			$base = '/projects/' . $P . '/' . LM_ID . '/';

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-learn-marks'];
			$req    = static function (string $method, string $path, array $post = []) use ($app, $server, $P, $base): Request
				{
				return (new Request($method, $base . $path, [], $post, ['REQUEST_METHOD' => $method] + $server, [], $app))
					->withRouteParams(['id' => (string) $P, 'module' => LM_ID, 'path' => $path]);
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
				=> $hit(static fn (): Response => module_post_project($req('POST', $path, [ModuleForms::ACTION_FIELD => $action,
				ModuleForms::OCCURRENCE_FIELD => $occ] + ($beside === null ? [] : [ModuleForms::BESIDE_FIELD => (string) $beside]) + $fields),
				$deps));
			$plain = static fn (array $r): string => trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($r['body']),
				ENT_QUOTES | ENT_HTML5, 'UTF-8')));
			$text  = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' ' . substr($plain($r), 0, 700);
			$rows  = static function (string $sql, array $p = []) use ($pdo): array
				{
				$s = $pdo->prepare($sql);
				$s->execute($p);

				return $s->fetchAll(\PDO::FETCH_ASSOC);
				};
			$works   = static fn (): array => $rows('SELECT id, title, out_of, position, course, deleted_at FROM m_zqlr_work WHERE account_id = ?'
				. ' ORDER BY id', [$a]);
			$marks   = static fn (): array => $rows('SELECT id, enrollment, work, pupil, points, comment, course, person_id, added_by_id, deleted_at'
				. ' FROM m_zqlr_mark WHERE account_id = ? ORDER BY id', [$a]);
			$results = static fn (): array => $rows('SELECT id, enrollment, pupil, grade, credits, course, person_id, added_by_id, deleted_at'
				. ' FROM m_zqlr_result WHERE account_id = ? ORDER BY id', [$a]);
			$logs    = static fn (string $action): array => $rows('SELECT actor_user_id, details FROM activity_log WHERE account_id = ?'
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
			$L      = static fn (string $who): int => (int) $ctx['lines'][$who];
			$workOf = static function (string $title) use ($works): int
				{
				foreach ($works() as $w)
					{
					if ($w['title'] === $title)
						{
						return (int) $w['id'];
						}
					}

				return 0;
				};
			$markOf = static function (string $who) use ($marks, $ctx): ?array
				{
				foreach ($marks() as $m)
					{
					if ((int) $m['enrollment'] === (int) $ctx['lines'][$who])
						{
						return $m;
						}
					}

				return null;
				};
			$num = static fn (mixed $v): string => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');

			if ($mode === 'work')
				{
				$r = $get('teach');
				$check('work: the Teach tab (200) says there is no graded work yet, with the form to add some', $r['status'] === 200
					&& str_contains($plain($r), 'No graded work yet.') && str_contains($r['body'], 'value="add_work"'), $text($r));

				$r  = $post('teach', 'add_work', '3', ['f_title' => 'Week 1 essay', 'f_out_of' => '10', 'f_position' => '1']);
				$w1 = $workOf('Week 1 essay');
				$check('work: "Week 1 essay" out of 10 added: 303 to its own page', $r['status'] === 303 && $w1 > 0
					&& str_contains($r['location'], $base . 'teach/work/' . $w1), $text($r) . ' ' . json_encode($works()));
				$row = $works()[0] ?? [];
				$check('work: ... out of 10, of this course', $num($row['out_of'] ?? null) === '10' && (int) ($row['course'] ?? 0) === $P,
					json_encode($row));

				$r = $post('teach', 'add_work', '3', ['f_title' => 'Week 2 quiz', 'f_out_of' => '20', 'f_position' => '2']);
				$check('work: "Week 2 quiz" out of 20 added (303)', $r['status'] === 303 && $workOf('Week 2 quiz') > 0, $text($r));
				}
			elseif ($mode === 'mark')
				{
				$w1 = $workOf('Week 1 essay');
				// Read in a new process: the site's sheet engine keeps the rows it read before a save.
				$r = $get('teach');
				$p = $plain($r);
				$check('mark: the Teach tab lists both pieces of work, linked to their pages', str_contains($p, 'Week 1 essay (out of 10)')
					&& str_contains($p, 'Week 2 quiz (out of 20)') && str_contains($r['body'], 'href="./teach/work/' . $w1 . '"'), $text($r));
				$r  = $get('teach/work/' . $w1);
				$check('mark: Week 1\'s page (200) draws a mark form beside each pupil\'s line, in order', $r['status'] === 200
					&& $besides($r['body']) === [$L('ann'), $L('bob'), $L('cy')], $text($r) . ' ' . json_encode($besides($r['body'])));
				// The page's own change_work form has a list (its Assignment); the mark forms have none.
				$check('mark: ... with no person list (no f_pupil anywhere)', !str_contains($r['body'], 'name="f_pupil"'), substr($r['body'], 0, 900));

				$r = $post('teach/work/' . $w1, 'add_mark', '1', ['f_points' => '9', 'f_comment' => 'Good start.'], $L('ann'));
				$m = $markOf('ann');
				$check('mark: beside Ann\'s line: 303', $r['status'] === 303 && $m !== null, $text($r) . ' ' . json_encode($marks()));
				$check('mark: ... the mark Ann\'s (person_id and pupil), added by Tess, for her line, Week 1 and this course, 9 points',
					$m !== null && (int) $m['person_id'] === (int) $ctx['ann'] && (int) $m['pupil'] === (int) $ctx['ann']
					&& (int) $m['added_by_id'] === (int) $ctx['tess'] && (int) $m['work'] === $w1 && (int) $m['course'] === $P
					&& $num($m['points']) === '9' && $m['comment'] === 'Good start.', json_encode($m));
				$log = $logs(LM_ID . '.mark.added');
				$d   = json_decode((string) ($log[0]['details'] ?? ''), true);
				$check('mark: ... its log line by Tess, "for" Ann', count($log) === 1 && (int) $log[0]['actor_user_id'] === (int) $ctx['tess']
					&& (int) ($d['for_person'] ?? 0) === (int) $ctx['ann'], json_encode($log));

				$r = $post('teach/work/' . $w1, 'add_mark', '1', ['f_points' => '7.5'], $L('bob'));
				$b = $markOf('bob');
				$check('mark: beside Bob\'s line, 7.5: 303, Bob\'s', $r['status'] === 303 && $b !== null && (int) $b['person_id'] === (int) $ctx['bob']
					&& $num($b['points']) === '7.5', $text($r) . ' ' . json_encode($b));
				}
			elseif ($mode === 'grade')
				{
				$w1 = $workOf('Week 1 essay');
				$r  = $get('teach/work/' . $w1);
				$p  = $plain($r);
				$check('grade: Week 1\'s page now shows both marks with a Change link, and a form beside Cy\'s line only', $r['status'] === 200
					&& $besides($r['body']) === [$L('cy')] && str_contains($p, 'Ann Able 9 Good start. Change') && str_contains($p, 'Bob Baker 7.5 Change')
					&& str_contains($r['body'], 'href="../mark/' . (int) ($markOf('ann')['id'] ?? 0) . '"'), $text($r));
				$before = count($marks());
				$r      = $post('teach/work/' . $w1, 'add_mark', '1', ['f_points' => '3'], $L('ann'));
				$check('grade: a second mark post beside Ann\'s line: 404 (no form beside it now), nothing written', $r['status'] === 404
					&& count($marks()) === $before, $text($r));

				$r = $get('gradebook');
				$check('grade: the gradebook draws a final-grade form beside each line', $r['status'] === 200
					&& $besides($r['body']) === [$L('ann'), $L('bob'), $L('cy')], $text($r) . ' ' . json_encode($besides($r['body'])));
				$r   = $post('gradebook', 'add_result', '1', ['f_grade' => 'A', 'f_credits' => '1'], $L('ann'));
				$res = $results();
				$check('grade: beside Ann\'s line, "A" with 1 credit: 303, Ann\'s, added by Tess', $r['status'] === 303 && count($res) === 1
					&& (int) $res[0]['person_id'] === (int) $ctx['ann'] && (int) $res[0]['pupil'] === (int) $ctx['ann']
					&& (int) $res[0]['enrollment'] === $L('ann') && $res[0]['grade'] === 'A' && $num($res[0]['credits']) === '1'
					&& (int) $res[0]['added_by_id'] === (int) $ctx['tess'], $text($r) . ' ' . json_encode($res));
				}
			elseif ($mode === 'pupil')
				{
				$r = $get('gradebook');
				$check('pupil: Ann\'s gradebook: her line with her final grade, no form, no one else', $r['status'] === 200
					&& str_contains($plain($r), 'Ann Able Final grade: A (credits: 1)') && $besides($r['body']) === []
					&& !str_contains($plain($r), 'Bob Baker'), $text($r));

				$r = $get('gradebook/line/' . $L('ann'));
				$p = $plain($r);
				$check('pupil: her line\'s page: Week 1 "9 of 10" with the comment, Week 2 not yet marked, her final grade', $r['status'] === 200
					&& str_contains($p, 'Week 1 essay: 9 of 10 Good start.') && str_contains($p, 'Week 2 quiz: not yet marked')
					&& str_contains($p, 'Final grade: A (credits: 1)'), $text($r));
				$check('pupil: ... and no teacher links', !str_contains($p, 'Change the mark') && !str_contains($p, 'Change the final grade'), $text($r));

				$r = $get('gradebook/line/' . $L('bob'));
				$check('pupil: Bob\'s line\'s page is 404 for her', $r['status'] === 404, $text($r));

				$mine = $markOf('ann');
				$res  = $results()[0] ?? [];

				foreach (['Week 1\'s page' => 'teach/work/' . $workOf('Week 1 essay'), 'her mark\'s page' => 'teach/mark/' . (int) ($mine['id'] ?? 0),
					'her final grade\'s page' => 'teach/result/' . (int) ($res['id'] ?? 0)] as $what => $path)
					{
					$r = $get($path);
					$check('pupil: ' . $what . ' is 403 for her (Teach)', $r['status'] === 403, $text($r));
					}

				$before = count($marks());
				$r      = $post('teach/work/' . $workOf('Week 2 quiz'), 'add_mark', '1', ['f_points' => '20'], $L('ann'));
				$check('pupil: a crafted mark post beside her own line: 403, nothing written', $r['status'] === 403 && count($marks()) === $before,
					$text($r));
				}
			elseif ($mode === 'change')
				{
				$mine = $markOf('ann');
				$mid  = (int) ($mine['id'] ?? 0);
				$rid  = (int) ($results()[0]['id'] ?? 0);
				// Read before any save in this process: the site's sheet engine keeps the rows it read.
				$r = $get('gradebook');
				$check('change: the gradebook shows "Final grade: A (credits: 1)" on Ann\'s line and forms on the other two',
					str_contains($plain($r), 'Ann Able Final grade: A (credits: 1)') && $besides($r['body']) === [$L('bob'), $L('cy')], $text($r));
				$r    = $get('gradebook/line/' . $L('ann'));
				$check('change: Ann\'s line\'s page, for Tess, links to her mark\'s and her final grade\'s pages', $r['status'] === 200
					&& str_contains($r['body'], 'href="../../teach/mark/' . $mid . '"') && str_contains($r['body'], 'href="../../teach/result/' . $rid . '"'),
					$text($r));

				$r = $get('teach/mark/' . $mid);
				$check('change: her mark\'s page names her and the work: "Mark: Ann Able, Week 1 essay", "9 out of 10"', $r['status'] === 200
					&& str_contains($plain($r), 'Mark: Ann Able, Week 1 essay') && str_contains($plain($r), '9 out of 10'), $text($r));

				$r = $post('teach/mark/' . $mid, 'change_mark', '1', ['f_points' => '10', 'f_comment' => 'Good start.']);
				$m = $markOf('ann');
				$check('change: changed to 10: 303, still Ann\'s', $r['status'] === 303 && $num($m['points'] ?? null) === '10'
					&& (int) ($m['person_id'] ?? 0) === (int) $ctx['ann'], $text($r) . ' ' . json_encode($m));

				$r = $post('teach/result/' . $rid, 'change_result', '1', ['f_grade' => 'A-', 'f_credits' => '1']);
				$check('change: her final grade changed to "A-": 303', $r['status'] === 303 && ($results()[0]['grade'] ?? '') === 'A-',
					$text($r) . ' ' . json_encode($results()));

				$r = $post('teach/mark/' . $mid, 'remove_mark', '2', []);
				$check('change: putting her mark in the bin asks first, naming it "Ann Able"', $r['status'] === 200
					&& str_contains($plain($r), 'Remove "Ann Able"?') && is_array($markOf('ann')) && $markOf('ann')['deleted_at'] === null, $text($r));
				$r = $post('teach/mark/' . $mid, 'remove_mark', '2', [ModuleForms::CONFIRM_FIELD => '1']);
				$check('change: with the confirm, 303 to the gradebook with "Removed.", the mark in the bin', $r['status'] === 303
					&& str_ends_with($r['location'], $base . 'gradebook?done=removed') && ($markOf('ann')['deleted_at'] ?? null) !== null, $text($r));

				$w1 = $workOf('Week 1 essay');
				$r  = $get('teach/work/' . $w1);
				$check('change: Week 1\'s page draws a form beside Ann\'s line again', $r['status'] === 200
					&& in_array($L('ann'), $besides($r['body']), true), $text($r) . ' ' . json_encode($besides($r['body'])));
				$before = count($marks());
				$r      = $post('teach/work/' . $w1, 'add_mark', '1', ['f_points' => '8'], $L('ann'));
				$check('change: ... and its post is refused by `once` (422, the mark in the bin), nothing written', $r['status'] === 422
					&& str_contains($plain($r), 'there is already one with this') && str_contains($plain($r), 'it may be in the bin')
					&& count($marks()) === $before, $text($r));
				}
			else
				{
				$bob = $L('bob');
				$r   = $post('gradebook/line/' . $bob, 'take_off', '1', [ModuleForms::CONFIRM_FIELD => '1']);
				$check('takeoff: Bob taken off the gradebook (303)', $r['status'] === 303, $text($r));

				$r = $get('teach/work/' . $workOf('Week 1 essay'));
				$p = $plain($r);
				$check('takeoff: Week 1\'s page lists Ann and Cy only; Bob\'s line and mark are hidden with it', $r['status'] === 200
					&& str_contains($p, 'Ann Able') && str_contains($p, 'Cy Cole') && !str_contains($p, 'Bob Baker') && !str_contains($p, '7.5'), $text($r));
				$check('takeoff: ... Bob\'s mark itself is not in the bin', is_array($markOf('bob')) && $markOf('bob')['deleted_at'] === null,
					json_encode($markOf('bob')));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'LM-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-lm-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\ALM-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-learn-marks.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqlr\\_%'")
		->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id = 'zqlr'");
		}

	$pdo->exec("DELETE FROM modules WHERE id = 'zqlr'");
	$pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'zqlr%'");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqlr.%'");
	$pdo->exec("UPDATE projects SET kind = NULL WHERE kind LIKE 'zqlr\\_%'");
	};

try
	{
	$clear();
	$copyAs($mods . DIRECTORY_SEPARATOR . LM_ID);

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Learning marks', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(LM_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@lm.local', 'Owen Owner', true);
	$tess = $person('tess@lm.local', 'Tess Teacher', false);
	$ann  = $person('ann@lm.local', 'Ann Able', false);
	$bob  = $person('bob@lm.local', 'Bob Baker', false);
	$cy   = $person('cy@lm.local', 'Cy Cole', false);
	$ctx  = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'tess' => $tess, 'ann' => $ann, 'bob' => $bob, 'cy' => $cy];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('the copy of modules-src/learn was not accepted and switched on, so its marks cannot be tried');
		}

	$course = $ins('INSERT INTO projects (account_id, parent_id, name, description, kind, created_by_id, created_at)'
		. ' VALUES (?, NULL, ?, ?, ?, ?, NOW())', [$a, 'Arithmetic', '', LM_ID . '_course', $owen]);

	foreach ([[$tess, 'lead'], [$ann, 'contributor'], [$bob, 'contributor'], [$cy, 'contributor']] as [$u, $role])
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $course, $u, $keys[$role]]);
		}

	// The grants the module suggests (module.json `roles`), as "Add suggested roles" would add them.
	foreach (['lead' => ['teach', 'see_all'], 'full' => ['take', 'teach', 'see_all'], 'contributor' => ['take']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], LM_ID . '.' . $perm]);
			}
		}

	// Each pupil's gradebook line, theirs, added by Tess (section LL tries how lines are made).
	$lines = [];

	foreach (['ann' => $ann, 'bob' => $bob, 'cy' => $cy] as $who => $u)
		{
		$lines[$who] = $ins('INSERT INTO m_zqlr_enrollment (account_id, pupil, course, person_id, added_by_id, created_at, updated_at)'
			. ' VALUES (?, ?, ?, ?, ?, NOW(), NOW())', [$a, $u, $course, $u, $tess]);
		}

	$ctx += ['course' => $course, 'lines' => $lines];

	foreach (['work', 'mark', 'grade', 'pupil', 'change', 'takeoff'] as $stage)
		{
		$child($stage, $ctx);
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
	$check('nothing left: no zqlr table, module row, project of its kind or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqlr\\_%'") === 0 && (int) $one("SELECT COUNT(*) FROM modules WHERE id = 'zqlr'") === 0
		&& (int) $one("SELECT COUNT(*) FROM projects WHERE kind LIKE 'zqlr\\_%'") === 0 && !is_dir($tmp));
	}

echo 'LM ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
