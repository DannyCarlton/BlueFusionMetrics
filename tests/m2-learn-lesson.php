<?php
declare(strict_types=1);

/**
 * M2 self-test, section LC (M2 Part 3 step 3c): Learning's pages for pupils,
 * the real files in modules-src/learn/ uploaded under the throwaway id zqln
 * (modules-src/learn.md). Check names start LC.
 *
 *   accept    (child) the copy accepted and switched on
 *   pupil1    (child, Pia, a Contributor holding Take courses) the Lessons
 *             tab: units and lessons in order, the lock named; an open
 *             lesson's page: its text, "I've finished this lesson", its
 *             files and comments, no link to the Teach tab; a locked
 *             lesson's page: only "Opens after <lesson>"; the lock held at
 *             every address: finishing it, its comments posted or read, a
 *             file added, its tags set (each 404), nothing saved; another
 *             course's lesson 404; finishing with the button not pressed
 *             refused (422); finishing the open lesson saves one row, its
 *             lesson, pupil and course from the page, never the form
 *   pupil2    (child, Pia again: the engine reads {data} once a process) the
 *             finished lesson says so and offers no button; finishing it
 *             again 404, still one row; the next lesson open, a comment on
 *             it saved; the tab marks the first finished and drops the lock
 *   teacher   (child, Tess, a Lead holding Teach and not Take) both tabs; a
 *             lesson's text with no button; finishing refused, nothing saved;
 *             a locked lesson locked for her too on the pupil's page (she has
 *             finished nothing), with a link to its Teach page (step 3g),
 *             which shows it, Pia's comment on it and the comment form, and
 *             links to the pupil's page; her comment on it saved, the row's
 *             address sending her to the Teach page, its comments read there;
 *             the Lessons tab on a plain project 404
 *   outsider  (child, Otto, a member of another course only) the tab and a
 *             lesson's page refused
 *   log       (child, the Owner) the Site log's line for the finish
 *
 * The units and lessons are written by hand (section LB tries the forms).
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "LC <passed> <failed>". Everything is removed at the end, and anything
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
use Bfm\Core\Projects\ProjectService;

const LC_PASSWORD = 'Right-pass-m2p3c';
const LC_ID       = 'zqln';

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'accept', 'pupil1', 'pupil2', 'teacher', 'outsider', 'log'], true))
	{
	echo "usage: m2-learn-lesson.php [accept|pupil1|pupil2|teacher|outsider|log <context file>]\n";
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
	echo '  FAIL  LC ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 700) . ')' : '') . "\n";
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
			$text = str_replace(['"learn"', 'learn.', 'learn_', '/learn/', 'help:learn/'], ['"' . LC_ID . '"', LC_ID . '.', LC_ID . '_', '/' . LC_ID . '/', 'help:' . LC_ID . '/'], $text);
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
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-learn-lesson');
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
		echo 'LC-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owen'], $mods), $a)->accept(LC_ID, LC_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts modules-src/learn (as ' . LC_ID . ') with its pupil pages', ($done['id'] ?? '') === LC_ID,
				$why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods), $a)->switchOn(LC_ID) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';
			require_once $basePath . '/core/pages/module-rows.php';
			require_once $basePath . '/core/pages/items.php';

			$who  = ['pupil1' => 'pia', 'pupil2' => 'pia', 'teacher' => 'tess', 'outsider' => 'otto', 'log' => 'owen'][$mode];
			$c    = $as($a, (int) $ctx[$who], $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['course'];
			[$l1, $l2, $l3] = [(int) $ctx['l1'], (int) $ctx['l2'], (int) $ctx['l3']];

			$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
				{
				$s = $pdo->prepare($sql);
				$s->execute($p);
				return $s;
				};
			$one    = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();
			$rows   = static fn (string $sql, array $p = []): array => $q($sql, $p)->fetchAll(\PDO::FETCH_ASSOC);
			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-learn-lesson'];
			$req    = static function (string $method, int $project, string $path, array $post = []) use ($app, $server): Request
				{
				return (new Request($method, '/projects/' . $project . '/' . LC_ID . '/' . $path, [], $post, ['REQUEST_METHOD' => $method] + $server,
					[], $app))->withRouteParams(['id' => (string) $project, 'module' => LC_ID, 'path' => $path]);
				};
			$rowReq = static function (string $method, int $lesson, string $tail, array $post = []) use ($app, $server, $P): Request
				{
				return (new Request($method, '/projects/' . $P . '/rows/' . LC_ID . '/lesson/' . $lesson . $tail, [], $post,
					['REQUEST_METHOD' => $method] + $server, [], $app))
					->withRouteParams(['id' => (string) $P, 'module' => LC_ID, 'table' => 'lesson', 'row' => (string) $lesson]);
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
			$get    = static fn (string $path, int $project = 0): array => $hit(static fn (): Response => module_page_project($req('GET',
				$project ?: $P, $path), $deps));
			$finish = static fn (int $lesson, array $fields = ['f_finished' => '1']): array => $hit(static fn (): Response => module_post_project(
				$req('POST', $P, 'lesson/' . $lesson, [ModuleForms::ACTION_FIELD => 'finish', ModuleForms::OCCURRENCE_FIELD => '1'] + $fields), $deps));
			$base    = '/projects/' . $P . '/' . LC_ID . '/';
			$plain   = static fn (array $r): string => html_entity_decode(trim((string) preg_replace('/\s+/', ' ', strip_tags($r['body']))),
				ENT_QUOTES | ENT_HTML5, 'UTF-8');
			$text    = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' ' . substr($plain($r), 0, 500);
			$tabs    = static fn (int $project): array => array_column($c->get(ProjectService::class)->head($project)['tabs'] ?? [], 'label');
			$done    = static fn (): array => $rows('SELECT lesson, pupil, course, person_id, finished FROM m_zqln_done WHERE account_id = ? ORDER BY id',
				[$a]);
			$button  = "I've finished this lesson";
			$thread  = static fn (int $lesson): string => '/projects/' . $P . '/rows/' . LC_ID . '/lesson/' . $lesson . '/comments';
			$filesAt = static fn (int $lesson): string => '/projects/' . $P . '/rows/' . LC_ID . '/lesson/' . $lesson . '/files';

			if ($mode === 'pupil1')
				{
				$check('pupil1: a Course shows Pia the Lessons tab and not the Teach tab', in_array('Lessons', $tabs($P), true)
					&& !in_array('Teach', $tabs($P), true), json_encode($tabs($P)));

				$r   = $get('lessons');
				$b   = $r['body'];
				$pos = static fn (string $s): int => ($p = strpos($b, $s)) === false ? -1 : $p;
				$check('pupil1: the Lessons tab: units in order, each unit\'s lessons in order under it', $r['status'] === 200
					&& str_contains($b, '<h2>Lessons</h2>') && $pos('Numbers') > 0 && $pos('Numbers') < $pos('Counting') && $pos('Counting') < $pos('Adding')
					&& $pos('Adding') < $pos('Fractions') && $pos('Fractions') < $pos('Halves'), $text($r));
				$check('pupil1: ... each lesson linked to its page, the locked one naming what it opens after, nothing finished yet',
					str_contains($b, 'href="./lesson/' . $l1 . '">Counting</a>') && str_contains($b, 'href="./lesson/' . $l2 . '">Adding</a>')
					&& str_contains($b, '(opens after Counting)') && substr_count($b, 'opens after') === 1 && !str_contains($b, '(finished)')
					&& !str_contains($b, 'Elsewhere') && !str_contains($b, 'Angles'), substr((string) strstr($b, '<ol class="units">'), 0, 900));

				$r = $get('lesson/' . $l1);
				$b = $r['body'];
				$check('pupil1: an open lesson\'s page: its title, unit and text as Markdown', $r['status'] === 200 && str_contains($b, '<h2>Counting</h2>')
					&& str_contains($b, 'Unit: Numbers') && str_contains($b, '<strong>Count</strong>') && !str_contains($b, 'class="lock"'), $text($r));
				$check('pupil1: ... "I\'ve finished this lesson", one button', str_contains($b, 'value="finish"') && str_contains($plain($r), $button)
					&& substr_count($b, 'value="finish"') === 1, $text($r));
				$check('pupil1: ... its comments and files post to the row\'s own addresses (the parts are drawn)', str_contains($b, $thread($l1))
					&& str_contains($b, $filesAt($l1)), $text($r));
				$check('pupil1: ... a link back to every lesson, and none to the Teach tab (it would answer 403)', !str_contains($b, '/teach/lesson/')
					&& !str_contains($b, 'module-link') && str_contains($b, 'href="../lessons"'), $text($r));

				$r = $get('lesson/' . $l2);
				$b = $r['body'];
				$check('pupil1: a locked lesson\'s page: its title and only "Opens after Counting", linked', $r['status'] === 200
					&& str_contains($b, '<h2>Adding</h2>') && str_contains($b, 'Opens after <a href="./' . $l1 . '">Counting</a>.'), $text($r));
				$check('pupil1: ... no text, no button, no comments, files or tags', !str_contains($b, 'Two and two') && !str_contains($b, 'value="finish"')
					&& !str_contains($b, $thread($l2)) && !str_contains($b, $filesAt($l2)) && !str_contains($b, '/lesson/' . $l2 . '/tags'), $text($r));

				$r = $finish($l2);
				$check('pupil1: finishing the locked lesson by post anyway is 404, nothing saved', $r['status'] === 404 && $done() === [], $text($r));
				$r = $hit(static fn (): Response => module_row_comment_add($rowReq('POST', $l2, '/comments', ['body' => 'Is it four?']), $deps));
				$check('pupil1: a comment posted to the locked lesson\'s own address is 404', $r['status'] === 404, $text($r));
				$r = $hit(static fn (): Response => module_row_comments_earlier($rowReq('GET', $l2, '/comments'), $deps));
				$check('pupil1: its comments read at their own address are 404', $r['status'] === 404, $text($r));
				$r = $hit(static fn (): Response => module_row_files_add($rowReq('POST', $l2, '/files'), $deps));
				$check('pupil1: a file added at its own address is 404', $r['status'] === 404, $text($r));
				$r = $hit(static fn (): Response => module_row_tags_set($rowReq('POST', $l2, '/tags'), $deps));
				$check('pupil1: its tags set at their own address are 404', $r['status'] === 404, $text($r));

				$r = $get('lesson/' . (int) $ctx['otherLesson']);
				$check('pupil1: another course\'s lesson on this course\'s address is 404', $r['status'] === 404, $text($r));

				$r = $finish($l1, []);
				$check('pupil1: finishing with the button not pressed (no value sent) is refused: 422, nothing saved', $r['status'] === 422
					&& $done() === [], $text($r));
				$r = $finish($l1, ['f_finished' => '1', 'f_lesson' => (string) $l3, 'f_pupil' => (string) (int) $ctx['tess'],
					'f_course' => (string) (int) $ctx['other']]);
				$d = $done();
				$check('pupil1: "I\'ve finished this lesson" saves, back to the lesson with "Saved."', $r['status'] === 303
					&& $r['location'] === $base . 'lesson/' . $l1 . '?done=saved', $text($r));
				$check('pupil1: ... one row: this lesson, Pia, this course, Pia\'s own (lesson, pupil and course sent in the form ignored)', count($d) === 1
					&& (int) $d[0]['lesson'] === $l1 && (int) $d[0]['pupil'] === (int) $ctx['pia'] && (int) $d[0]['course'] === $P
					&& (int) $d[0]['person_id'] === (int) $ctx['pia'] && (int) $d[0]['finished'] === 1, json_encode($d));
				}
			elseif ($mode === 'pupil2')
				{
				$r = $get('lesson/' . $l1);
				$b = $r['body'];
				$check('pupil2: the finished lesson says so and offers no button', $r['status'] === 200
					&& str_contains($b, 'You have finished this lesson.') && !str_contains($b, 'value="finish"') && str_contains($b, '<strong>Count</strong>'),
					$text($r));
				$r = $finish($l1);
				$check('pupil2: finishing it again by post is 404 (the button is not drawn), still one row', $r['status'] === 404 && count($done()) === 1,
					$text($r));

				$r = $get('lesson/' . $l2);
				$b = $r['body'];
				$check('pupil2: the next lesson is open now: its text, its button, its comments', $r['status'] === 200 && str_contains($b, 'Two and two')
					&& str_contains($b, 'value="finish"') && str_contains($b, $thread($l2)) && !str_contains($b, 'class="lock"'), $text($r));

				$r = $hit(static fn (): Response => module_row_comment_add($rowReq('POST', $l2, '/comments', ['body' => 'Is it four?']), $deps));
				$check('pupil2: a comment on the opened lesson saves, back to its page', $r['status'] === 303
					&& str_contains($r['location'], 'lesson/' . $l2), $text($r));

				$r = $get('lessons');
				$b = $r['body'];
				$check('pupil2: the Lessons tab marks Counting finished and no longer locks Adding', $r['status'] === 200
					&& str_contains($b, 'Counting</a> <span class="finished">(finished)</span>') && !str_contains($b, 'opens after'),
					substr((string) strstr($b, '<ol class="units">'), 0, 900));
				}
			elseif ($mode === 'teacher')
				{
				$check('teacher: Tess holds Teach and not Take courses', $c->get(Permissions::class)->can(LC_ID . '.teach', $P)
					&& !$c->get(Permissions::class)->can(LC_ID . '.take', $P));
				$check('teacher: a Course shows Tess both tabs, Lessons first', array_values(array_intersect($tabs($P), ['Lessons', 'Teach']))
					=== ['Lessons', 'Teach'], json_encode($tabs($P)));

				$r = $get('lesson/' . $l1);
				$b = $r['body'];
				$check('teacher: an open lesson\'s page shows its text and comments, and no button (she does not take courses)', $r['status'] === 200
					&& str_contains($b, '<strong>Count</strong>') && str_contains($b, $thread($l1)) && !str_contains($b, 'value="finish"')
					&& !str_contains($plain($r), $button), $text($r));
				$before = count($done());
				$r      = $finish($l1);
				$check('teacher: finishing it by post anyway is refused (403), nothing saved', in_array($r['status'], [403, 404], true)
					&& count($done()) === $before, $text($r));

				$r = $get('lesson/' . $l2);
				$check('teacher: a locked lesson is locked for Tess on the pupil\'s page too (she has finished nothing), with the Teach tab link',
					$r['status'] === 200 && str_contains($r['body'], 'Opens after') && !str_contains($r['body'], 'Two and two')
					&& str_contains($r['body'], $base . 'teach/lesson/' . $l2 . '">This lesson on the Teach tab, whatever its lock</a>'), $text($r));
				$r = $get('teach/lesson/' . $l2);
				$check('teacher: ... while its Teach page shows it, linking to the pupil\'s page', $r['status'] === 200
					&& str_contains($r['body'], 'Two and two') && str_contains($r['body'], 'href="../../lesson/' . $l2 . '"'), $text($r));
				$check('teacher: ... and its comments (Pia\'s question), the comment form and the files section (step 3g)',
					str_contains($r['body'], 'Is it four?') && str_contains($r['body'], $thread($l2)) && str_contains($r['body'], $filesAt($l2)), $text($r));
				$r = $hit(static fn (): Response => module_row_comment_add($rowReq('POST', $l2, '/comments', ['body' => 'Yes, four.']), $deps));
				$check('teacher: her answer to the locked lesson\'s comment is saved (303)', $r['status'] === 303, $text($r));
				$r = $hit(static fn (): Response => module_row_go($rowReq('GET', $l2, ''), $deps));
				$check('teacher: ... and the lesson\'s own address sends her to its Teach page, where its comments show', $r['status'] === 303
					&& $r['location'] === $base . 'teach/lesson/' . $l2, $text($r));
				$r = $hit(static fn (): Response => module_row_comments_earlier($rowReq('GET', $l2, '/comments'), $deps));
				$check('teacher: its comments\' own address lets her through (303 to the thread, not 404)', $r['status'] === 303
					&& str_contains($r['location'], '/lesson/' . $l2 . '#comments'), $text($r));
				$r = $hit(static fn (): Response => module_row_go($rowReq('GET', $l1, ''), $deps));
				$check('teacher: an open lesson\'s own address sends her to its own page', $r['status'] === 303 && $r['location'] === $base . 'lesson/' . $l1,
					$text($r));

				$r = $get('lessons', (int) $ctx['plain']);
				$check('teacher: the Lessons tab on a plain project is 404 (Courses only), and not drawn there', $r['status'] === 404
					&& !in_array('Lessons', $tabs((int) $ctx['plain']), true), $text($r));
				}
			elseif ($mode === 'outsider')
				{
				$r  = $get('lessons');
				$r2 = $get('lesson/' . $l1);
				$check('outsider: Otto, in another course only, is refused the tab and a lesson\'s page', in_array($r['status'], [403, 404], true)
					&& in_array($r2['status'], [403, 404], true) && !str_contains($r['body'] . $r2['body'], 'Counting'), $text($r) . ' | ' . $text($r2));
				}
			else
				{
				$n = (int) $one('SELECT COUNT(*) FROM activity_log WHERE account_id = ? AND action = ?', [$a, LC_ID . '.lesson.finished']);
				$check('log: one line for the one finish', $n === 1, (string) $n);
				$site = (string) json_encode($c->get(FeedService::class)->site(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
				$check('log: the Site log says "Pia Pupil finished a lesson in the course"', str_contains($site, 'Pia Pupil finished a lesson in the course'),
					substr($site, 0, 700));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'LC-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-lc-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\ALC-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-learn-lesson.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

	$copied = $copyAs($mods . DIRECTORY_SEPARATOR . LC_ID);
	$check('the copy holds module.json, install.cbs, actions.cbs and the five pages', $copied >= 8
		&& is_file($mods . '/' . LC_ID . '/pages/lesson.cbs') && is_file($mods . '/' . LC_ID . '/pages/lessons.cbs'), $copied . ' files');

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Learning lesson', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(LC_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@lc.local', 'Owen Owner', true);
	$tess = $person('tess@lc.local', 'Tess Teacher', false);
	$pia  = $person('pia@lc.local', 'Pia Pupil', false);
	$otto = $person('otto@lc.local', 'Otto Outsider', false);
	$ctx  = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'tess' => $tess, 'pia' => $pia, 'otto' => $otto];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('the copy of modules-src/learn was not accepted and switched on, so its pages cannot be tried');
		}

	$project = static fn (string $name, string $kind): int => $ins('INSERT INTO projects (account_id, parent_id, name, description, kind,'
		. ' created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, ?, NOW())', [$a, $name, '', $kind === '' ? null : $kind, $owen]);
	$course = $project('Arithmetic', LC_ID . '_course');
	$other  = $project('Geometry', LC_ID . '_course');
	$plain  = $project('Garden', '');

	foreach ([$course, $other, $plain] as $p)
		{
		foreach ([$owen => 'lead', $tess => 'lead', $pia => 'contributor'] as $u => $role)
			{
			$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
				. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $p, $u, $keys[$role]]);
			}
		}

	// Otto is in the other course only.
	$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
		. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $other, $otto, $keys['contributor']]);

	// The grants the module suggests (module.json `roles`), as "Add suggested roles" would add them.
	foreach (['lead' => ['teach', 'see_all'], 'full' => ['take', 'teach', 'see_all'], 'contributor' => ['take']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], LC_ID . '.' . $perm]);
			}
		}

	// Another course's unit and lesson, written by hand: never listed on this course's forms.
	$otherUnit   = $ins('INSERT INTO m_zqln_unit (account_id, title, position, course, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, 1, ?, ?, NOW(), NOW())', [$a, 'Elsewhere', $other, $owen]);
	$otherLesson = $ins('INSERT INTO m_zqln_lesson (account_id, title, body, position, unit, course, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, ?, 1, ?, ?, ?, NOW(), NOW())', [$a, 'Angles', 'Corners.', $otherUnit, $other, $owen]);

	// This course's units and lessons, written by hand (section LB tries the forms): Counting is open, Adding opens after it,
	// Halves is in the second unit.
	$unit   = static fn (string $title, int $pos): int => $ins('INSERT INTO m_zqln_unit (account_id, title, position, course, added_by_id,'
		. ' created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())', [$a, $title, $pos, $course, $tess]);
	$lesson = static fn (string $title, string $body, int $pos, int $u, ?int $after): int => $ins('INSERT INTO m_zqln_lesson (account_id,'
		. ' title, body, position, unit, opens_after, course, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
		[$a, $title, $body, $pos, $u, $after, $course, $tess]);
	$u1 = $unit('Numbers', 1);
	$u2 = $unit('Fractions', 2);
	$l1 = $lesson('Counting', '**Count** to ten.', 1, $u1, null);
	$l2 = $lesson('Adding', 'Two and two make four.', 2, $u1, $l1);
	$l3 = $lesson('Halves', 'One of two.', 1, $u2, null);

	$ctx += ['course' => $course, 'other' => $other, 'plain' => $plain, 'otherUnit' => $otherUnit, 'otherLesson' => $otherLesson,
		'l1' => $l1, 'l2' => $l2, 'l3' => $l3];

	$child('pupil1', $ctx);
	$child('pupil2', $ctx);
	$child('teacher', $ctx);
	$child('outsider', $ctx);
	$child('log', $ctx);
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

echo 'LC ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
