<?php
declare(strict_types=1);

/**
 * M2 self-test, section LB (M2 Part 3 step 3b): Learning's pages for
 * teachers, the real files in modules-src/learn/ uploaded under the throwaway
 * id zqln (modules-src/learn.md). Check names start LB.
 *
 *   accept  (child) the copy accepted and switched on
 *   add     (child, Tess, a Lead holding Teach) the Teach tab's add forms:
 *           two units and three lessons saved, each back to the tab; a unit
 *           with no title, a position over 1000, a lesson with no unit or
 *           another course's unit refused (422), nothing saved; the course
 *           comes from the page, never the form
 *   look    (child, Tess) the Teach tab on a Course: units in order, each
 *           unit's lessons in order under it, "opens after" named, a Change
 *           link on each unit and a link on each lesson; the forms' labels;
 *           the unit list holds only this course's units; a unit's page and
 *           a lesson's page (its unit, its lock, its text as Markdown, the
 *           change form filled); another course's lesson 404; on a plain
 *           project no tab and 404 (Courses only)
 *   change  (child, Tess) a unit and a lesson changed on their own pages,
 *           back to the page; another course's unit refused (422); a lesson
 *           set to open after itself, or after a lesson that opens after it,
 *           refused (422) naming the loop (step 3h, P3-Q3 A), unchanged
 *   pupil   (child, Pia, a Contributor holding Take courses only) no Teach
 *           tab; the tab, a unit's and a lesson's page 403; a post 403,
 *           nothing saved; the course's Activity shows her each unit and
 *           lesson added, and no change to one (step 3h, P3-Q5 A)
 *   log     (child, the Owner) the Site log's lines, in the course's word
 *
 * Each reader is a child of its own: the engine reads a page's {data} once a
 * process (M1's rule), so the pages are read after the saves, in another
 * process. Run by bin/m2-selftest.php in a process of its own; prints FAIL
 * lines and, last, "LB <passed> <failed>". Everything is removed at the end,
 * and anything a crashed run left is removed first.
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

const LB_PASSWORD = 'Right-pass-m2p3b';
const LB_ID       = 'zqln';

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'accept', 'add', 'look', 'change', 'pupil', 'log'], true))
	{
	echo "usage: m2-learn-teach.php [accept|add|look|change|pupil|log <context file>]\n";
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
	echo '  FAIL  LB ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 700) . ')' : '') . "\n";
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
			$text = str_replace(['"learn"', 'learn.', 'learn_', '/learn/', 'help:learn/'], ['"' . LB_ID . '"', LB_ID . '.', LB_ID . '_', '/' . LB_ID . '/', 'help:' . LB_ID . '/'], $text);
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
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-learn-teach');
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
		echo 'LB-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owen'], $mods), $a)->accept(LB_ID, LB_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts modules-src/learn (as ' . LB_ID . ') with its pages and actions', ($done['id'] ?? '') === LB_ID,
				$why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods), $a)->switchOn(LB_ID) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';
			require_once $basePath . '/core/pages/items.php';

			$who  = ['add' => 'tess', 'look' => 'tess', 'change' => 'tess', 'pupil' => 'pia', 'log' => 'owen'][$mode];
			$c    = $as($a, (int) $ctx[$who], $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['course'];

			$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
				{
				$s = $pdo->prepare($sql);
				$s->execute($p);
				return $s;
				};
			$one  = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();
			$rows = static fn (string $sql, array $p = []): array => $q($sql, $p)->fetchAll(\PDO::FETCH_ASSOC);
			$req  = static function (string $method, int $project, string $path, array $post = []) use ($app): Request
				{
				return (new Request($method, '/projects/' . $project . '/' . LB_ID . '/' . $path, [], $post, ['REQUEST_METHOD' => $method,
					'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-learn-teach'], [], $app))
					->withRouteParams(['id' => (string) $project, 'module' => LB_ID, 'path' => $path]);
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
			// Every form drawn counts toward an occurrence: since step 4a a lesson's Teach page draws "Add a quiz" first while it has none.
			$placed = ['add_unit' => 1, 'add_lesson' => 2, 'change_unit' => 1, 'change_lesson' => 2];
			$send   = static fn (string $path, string $action, array $fields): array => $hit(static fn (): Response => module_post_project($req('POST',
				$P, $path, [ModuleForms::ACTION_FIELD => $action, ModuleForms::OCCURRENCE_FIELD => (string) $placed[$action]] + $fields), $deps));
			$base   = '/projects/' . $P . '/' . LB_ID . '/';
			$text   = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' '
				. substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($r['body']))), 0, 400);
			$tabs   = static fn (int $project): array => array_column($c->get(ProjectService::class)->head($project)['tabs'] ?? [], 'label');
			$units  = static fn (): array => $rows('SELECT id, title, position, course, added_by_id FROM m_zqln_unit WHERE account_id = ? AND course = ?'
				. ' ORDER BY id', [$a, $P]);
			$lessons = static fn (): array => $rows('SELECT id, title, body, position, unit, opens_after, course FROM m_zqln_lesson'
				. ' WHERE account_id = ? AND course = ? ORDER BY id', [$a, $P]);

			if ($mode === 'add')
				{
				$r = $send('teach', 'add_unit', ['f_title' => 'Numbers', 'f_position' => '1']);
				$check('add: a unit saves, back to the Teach tab with "Saved."', $r['status'] === 303 && $r['location'] === $base . 'teach?done=saved',
					$text($r));
				$r = $send('teach', 'add_unit', ['f_title' => 'Fractions', 'f_position' => '2', 'f_course' => (string) (int) $ctx['other']]);
				$u = $units();
				$check('add: a second unit saves; both in this course (a course sent in the form is ignored), Tess as the one who added them',
					$r['status'] === 303 && array_column($u, 'title') === ['Numbers', 'Fractions'] && array_unique(array_map('intval',
					array_column($u, 'course'))) === [$P] && array_unique(array_map('intval', array_column($u, 'added_by_id'))) === [(int) $ctx['tess']],
					$text($r) . ' ' . json_encode($u));

				$r = $send('teach', 'add_unit', ['f_title' => '', 'f_position' => '3']);
				$check('add: a unit with no title is refused: 422, the message by its label, nothing saved', $r['status'] === 422
					&& str_contains($r['body'], 'Title') && count($units()) === 2, $text($r));
				$r = $send('teach', 'add_unit', ['f_title' => 'Too far', 'f_position' => '5000']);
				$check('add: a position over 1000 is refused: 422, nothing saved', $r['status'] === 422 && count($units()) === 2, $text($r));

				[$u1, $u2] = array_map(static fn (array $row): int => (int) $row['id'], $units());

				$r = $send('teach', 'add_lesson', ['f_title' => 'Counting', 'f_body' => "**Count** to ten.\n\n- one\n- two", 'f_position' => '1',
					'f_unit' => (string) $u1]);
				$check('add: a lesson saves into a unit, back to the Teach tab', $r['status'] === 303 && $r['location'] === $base . 'teach?done=saved',
					$text($r));
				$l1 = (int) ($lessons()[0]['id'] ?? 0);
				$r  = $send('teach', 'add_lesson', ['f_title' => 'Adding', 'f_body' => 'Two and two.', 'f_position' => '2', 'f_unit' => (string) $u1,
					'f_opens_after' => (string) $l1]);
				$r2 = $send('teach', 'add_lesson', ['f_title' => 'Halves', 'f_body' => 'One of two.', 'f_position' => '1', 'f_unit' => (string) $u2]);
				$l  = $lessons();
				$check('add: a lesson that opens after another, and one in the second unit, save', $r['status'] === 303 && $r2['status'] === 303
					&& count($l) === 3 && (int) $l[1]['opens_after'] === $l1 && (int) $l[1]['unit'] === $u1 && (int) $l[2]['unit'] === $u2
					&& $l[0]['opens_after'] === null && array_unique(array_map('intval', array_column($l, 'course'))) === [$P],
					$text($r) . ' | ' . $text($r2) . ' ' . json_encode($l));

				$r = $send('teach', 'add_lesson', ['f_title' => 'Stray', 'f_position' => '3']);
				$check('add: a lesson with no unit is refused: 422, nothing saved', $r['status'] === 422 && str_contains($r['body'], 'Unit')
					&& count($lessons()) === 3, $text($r));
				$r = $send('teach', 'add_lesson', ['f_title' => 'Stray', 'f_position' => '3', 'f_unit' => (string) (int) $ctx['otherUnit']]);
				$check('add: another course\'s unit is refused (only this course\'s are listed): 422, nothing saved', $r['status'] === 422
					&& count($lessons()) === 3 && (int) $one('SELECT COUNT(*) FROM m_zqln_lesson WHERE account_id = ? AND title = ?', [$a, 'Stray']) === 0,
					$text($r));
				$r = $send('teach', 'add_lesson', ['f_title' => 'Stray', 'f_position' => '3', 'f_unit' => (string) $u1,
					'f_opens_after' => (string) (int) $ctx['otherLesson']]);
				$check('add: opening after another course\'s lesson is refused: 422, nothing saved', $r['status'] === 422 && count($lessons()) === 3,
					$text($r));
				}
			elseif ($mode === 'look')
				{
				[$u1, $u2]      = array_map(static fn (array $row): int => (int) $row['id'], $units());
				[$l1, $l2, $l3] = array_map(static fn (array $row): int => (int) $row['id'], $lessons());

				$check('look: a Course shows Tess the Teach tab', in_array('Teach', $tabs($P), true), json_encode($tabs($P)));
				$check('look: a plain project shows no Teach tab (Courses only)', !in_array('Teach', $tabs((int) $ctx['plain']), true),
					json_encode($tabs((int) $ctx['plain'])));

				$r = $get('teach');
				$b = $r['body'];
				$check('look: the Teach tab draws', $r['status'] === 200 && str_contains($b, '<h2>Units and lessons</h2>'), $text($r));
				$pos = static fn (string $s): int => ($p = strpos($b, $s)) === false ? -1 : $p;
				$check('look: units in order, each unit\'s lessons in order under it', $pos('Numbers') > 0 && $pos('Numbers') < $pos('Counting')
					&& $pos('Counting') < $pos('Adding') && $pos('Adding') < $pos('Fractions') && $pos('Fractions') < $pos('Halves'),
					json_encode([$pos('Numbers'), $pos('Counting'), $pos('Adding'), $pos('Fractions'), $pos('Halves')]));
				$check('look: a Change link on each unit, a link to each lesson\'s teacher page', str_contains($b, 'href="./teach/unit/' . $u1 . '"')
					&& str_contains($b, 'href="./teach/unit/' . $u2 . '"') && str_contains($b, 'href="./teach/lesson/' . $l1 . '">Counting</a>')
					&& str_contains($b, 'href="./teach/lesson/' . $l3 . '">Halves</a>'), substr((string) strstr($b, '<ol class="units">'), 0, 900));
				$check('look: the lesson with a lock says what it opens after', str_contains($b, '(opens after Counting)')
					&& substr_count($b, 'opens after') === 1, substr((string) strstr($b, '<ol class="units">'), 0, 900));
				$check('look: both add forms are drawn for Tess', str_contains($b, 'value="add_unit"') && str_contains($b, 'value="add_lesson"'));
				$check('look: the forms\' labels and help are module.json\'s', str_contains($b, 'Lesson text') && str_contains($b, 'Opens after')
					&& str_contains($b, 'Units are listed from the lowest number up.'));

				preg_match('~<select[^>]*name="f_unit"[^>]*>(.*?)</select>~s', $b, $sel);
				$opts = (string) ($sel[1] ?? '');
				$check('look: the Unit list holds this course\'s units, not another course\'s', str_contains($opts, 'value="' . $u1 . '"')
					&& str_contains($opts, 'value="' . $u2 . '"') && !str_contains($opts, 'value="' . (int) $ctx['otherUnit'] . '"')
					&& !str_contains($opts, 'Elsewhere'), substr($opts, 0, 400));
				preg_match('~<select[^>]*name="f_opens_after"[^>]*>(.*?)</select>~s', $b, $sel);
				$opts = (string) ($sel[1] ?? '');
				$check('look: the Opens after list holds this course\'s lessons, and may be left empty', str_contains($opts, 'value="' . $l1 . '"')
					&& str_contains($opts, 'value=""') && !str_contains($opts, 'value="' . (int) $ctx['otherLesson'] . '"'), substr($opts, 0, 400));

				$r = $get('teach/unit/' . $u1);
				$b = $r['body'];
				$check('look: a unit\'s page: its title, its lessons (not another unit\'s), a link back', $r['status'] === 200
					&& str_contains($b, '<h2>Unit: Numbers</h2>') && str_contains($b, 'href="../lesson/' . $l1 . '">Counting</a>')
					&& str_contains($b, 'href="../lesson/' . $l2 . '">Adding</a>') && !str_contains($b, 'Halves')
					&& str_contains($b, 'href="../../teach"'), $text($r));
				$check('look: ... and its change form, filled with the unit as it is', str_contains($b, 'value="change_unit"')
					&& str_contains($b, 'value="Numbers"') && str_contains($b, 'Save changes'), $text($r));

				$r = $get('teach/lesson/' . $l1);
				$b = $r['body'];
				$check('look: a lesson\'s page: title, unit linked, its text as Markdown, no lock line for an open lesson', $r['status'] === 200
					&& str_contains($b, '<h2>Lesson: Counting</h2>') && str_contains($b, 'href="../unit/' . $u1 . '">Numbers</a>')
					&& str_contains($b, '<strong>Count</strong>') && preg_match('~<li>one\s*</li>~', $b) === 1 && !str_contains($b, 'class="lock"'),
					$r['thrown'] . ' ' . $r['status'] . ' ' . substr((string) strstr($b, '<h2>Lesson'), 0, 600));
				$check('look: ... and its change form, filled', str_contains($b, 'value="change_lesson"') && str_contains($b, 'value="Counting"'), $text($r));

				$r = $get('teach/lesson/' . $l2);
				$check('look: a locked lesson\'s page shows everything to Tess, and names the lesson it opens after', $r['status'] === 200
					&& str_contains($r['body'], 'after finishing <a href="./' . $l1 . '">Counting</a>') && str_contains($r['body'], 'Two and two.'),
					$text($r));

				$r = $get('teach/lesson/' . (int) $ctx['otherLesson']);
				$check('look: another course\'s lesson on this course\'s address is 404', $r['status'] === 404, $text($r));
				$r = $get('teach', (int) $ctx['plain']);
				$check('look: the Teach tab on a plain project is 404 (Courses only)', $r['status'] === 404, $text($r));
				}
			elseif ($mode === 'change')
				{
				[$u1]     = array_map(static fn (array $row): int => (int) $row['id'], $units());
				[$l1, $l2] = array_map(static fn (array $row): int => (int) $row['id'], $lessons());

				$r = $send('teach/unit/' . $u1, 'change_unit', ['f_title' => 'Whole numbers', 'f_position' => '1']);
				$check('change: a unit changed on its own page, back to it with "Saved."', $r['status'] === 303
					&& $r['location'] === $base . 'teach/unit/' . $u1 . '?done=saved' && ($units()[0]['title'] ?? '') === 'Whole numbers', $text($r));

				$r = $send('teach/lesson/' . $l2, 'change_lesson', ['f_title' => 'Adding up', 'f_body' => 'Two and two make four.', 'f_position' => '2',
					'f_unit' => (string) $u1, 'f_opens_after' => (string) $l1]);
				$l = $lessons();
				$check('change: a lesson changed on its own page, back to it', $r['status'] === 303
					&& $r['location'] === $base . 'teach/lesson/' . $l2 . '?done=saved' && ($l[1]['title'] ?? '') === 'Adding up'
					&& ($l[1]['body'] ?? '') === 'Two and two make four.' && (int) ($l[1]['opens_after'] ?? 0) === $l1, $text($r));

				$r = $send('teach/lesson/' . $l2, 'change_lesson', ['f_title' => 'Adding up', 'f_body' => 'Two and two make four.', 'f_position' => '2',
					'f_unit' => (string) (int) $ctx['otherUnit'], 'f_opens_after' => (string) $l1]);
				$check('change: moving a lesson to another course\'s unit is refused: 422, unchanged', $r['status'] === 422
					&& (int) ($lessons()[1]['unit'] ?? 0) === $u1, $text($r));

				// Step 3h (P3-Q3 A): no lesson that can never open.
				$said = static fn (array $r): string => html_entity_decode((string) preg_replace('/\s+/', ' ', strip_tags($r['body'])),
					ENT_QUOTES | ENT_HTML5, 'UTF-8');
				$r = $send('teach/lesson/' . $l2, 'change_lesson', ['f_title' => 'Adding up', 'f_body' => 'Two and two make four.', 'f_position' => '2',
					'f_unit' => (string) $u1, 'f_opens_after' => (string) $l2]);
				$check('change: a lesson set to open after itself is refused: 422, "Opens after would make a loop: Adding up, Adding up.", unchanged',
					$r['status'] === 422 && str_contains($said($r), 'Opens after would make a loop: Adding up, Adding up.')
					&& (int) ($lessons()[1]['opens_after'] ?? 0) === $l1, $text($r));
				$r = $send('teach/lesson/' . $l1, 'change_lesson', ['f_title' => 'Counting', 'f_unit' => (string) $u1, 'f_opens_after' => (string) $l2]);
				$check('change: Counting set to open after Adding up (which opens after Counting) is refused: 422, "Counting, Adding up,'
					. ' Counting", unchanged', $r['status'] === 422 && str_contains($said($r), 'Opens after would make a loop: Counting, Adding up, Counting.')
					&& ($lessons()[0]['opens_after'] ?? null) === null, $text($r));
				}
			elseif ($mode === 'pupil')
				{
				$l1 = (int) ($lessons()[0]['id'] ?? 0);
				$u1 = (int) ($units()[0]['id'] ?? 0);

				$check('pupil: Pia holds Take courses and not Teach', $c->get(Permissions::class)->can(LB_ID . '.take', $P)
					&& !$c->get(Permissions::class)->can(LB_ID . '.teach', $P));
				$check('pupil: no Teach tab for Pia', !in_array('Teach', $tabs($P), true), json_encode($tabs($P)));
				$check('pupil: the Teach tab, a unit\'s page and a lesson\'s teacher page are 403', $get('teach')['status'] === 403
					&& $get('teach/unit/' . $u1)['status'] === 403 && $get('teach/lesson/' . $l1)['status'] === 403);

				$before = count($units());
				$r      = $send('teach', 'add_unit', ['f_title' => 'Mine', 'f_position' => '9']);
				$check('pupil: posting the add form anyway is 403, nothing saved', $r['status'] === 403 && count($units()) === $before, $text($r));
				$r = $send('teach/lesson/' . $l1, 'change_lesson', ['f_title' => 'Mine', 'f_unit' => (string) $u1]);
				$check('pupil: posting a lesson\'s change form is 403, unchanged', $r['status'] === 403 && ($lessons()[0]['title'] ?? '') === 'Counting',
					$text($r));

				// Step 3h (P3-Q5 A): new units and lessons in the course's Activity, changes only in the Site log.
				$got  = $c->get(FeedService::class)->project($P, []);
				$feed = implode("\n", array_map(static fn (array $l): string => implode('', array_column((array) ($l['parts'] ?? []), 'text')),
					(array) ($got['lines'] ?? [])));
				$check('pupil: the course\'s Activity shows Pia "Tess Teacher added the lesson “Counting” to the course" and the unit "Numbers"',
					str_contains($feed, 'Tess Teacher added the lesson “Counting” to the course')
					&& str_contains($feed, 'Tess Teacher added the unit “Numbers” to the course'), substr($feed, 0, 900));
				$check('pupil: ... and no change to a lesson or a unit', !str_contains($feed, 'changed the lesson') && !str_contains($feed, 'changed the unit'),
					substr($feed, 0, 900));
				}
			else
				{
				$counts = [];

				foreach (['unit.added', 'unit.changed', 'lesson.added', 'lesson.changed'] as $line)
					{
					$counts[$line] = (int) $one('SELECT COUNT(*) FROM activity_log WHERE account_id = ? AND action = ?', [$a, LB_ID . '.' . $line]);
					}

				$check('log: one line a save: two units added, one changed, three lessons added, one changed', $counts === ['unit.added' => 2,
					'unit.changed' => 1, 'lesson.added' => 3, 'lesson.changed' => 1], json_encode($counts));

				$site = (string) json_encode($c->get(FeedService::class)->site(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
				$check('log: the Site log says "added the lesson “Counting” to the course" (the {project} word of a Course)',
					str_contains($site, 'Tess Teacher added the lesson “Counting” to the course') && str_contains($site, 'added the unit “Numbers” to the course'),
					substr($site, 0, 700));
				$check('log: ... and "changed the unit" and "changed the lesson"', str_contains($site, 'Tess Teacher changed the unit')
					&& str_contains($site, 'Tess Teacher changed the lesson'), substr($site, 0, 700));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'LB-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-lb-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\ALB-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-learn-teach.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

	$copied = $copyAs($mods . DIRECTORY_SEPARATOR . LB_ID);
	$check('the copy holds module.json, install.cbs, actions.cbs and the three pages', $copied >= 6
		&& is_file($mods . '/' . LB_ID . '/pages/teach-lesson.cbs'), $copied . ' files');

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Learning teach', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(LB_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@lb.local', 'Owen Owner', true);
	$tess = $person('tess@lb.local', 'Tess Teacher', false);
	$pia  = $person('pia@lb.local', 'Pia Pupil', false);
	$ctx  = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'tess' => $tess, 'pia' => $pia];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('the copy of modules-src/learn was not accepted and switched on, so its pages cannot be tried');
		}

	$project = static fn (string $name, string $kind): int => $ins('INSERT INTO projects (account_id, parent_id, name, description, kind,'
		. ' created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, ?, NOW())', [$a, $name, '', $kind === '' ? null : $kind, $owen]);
	$course = $project('Arithmetic', LB_ID . '_course');
	$other  = $project('Geometry', LB_ID . '_course');
	$plain  = $project('Garden', '');

	foreach ([$course, $other, $plain] as $p)
		{
		foreach ([$owen => 'lead', $tess => 'lead', $pia => 'contributor'] as $u => $role)
			{
			$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
				. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $p, $u, $keys[$role]]);
			}
		}

	// The grants the module suggests (module.json `roles`), as "Add suggested roles" would add them.
	foreach (['lead' => ['teach', 'see_all'], 'full' => ['take', 'teach', 'see_all'], 'contributor' => ['take']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], LB_ID . '.' . $perm]);
			}
		}

	// Another course's unit and lesson, written by hand: never listed on this course's forms.
	$otherUnit   = $ins('INSERT INTO m_zqln_unit (account_id, title, position, course, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, 1, ?, ?, NOW(), NOW())', [$a, 'Elsewhere', $other, $owen]);
	$otherLesson = $ins('INSERT INTO m_zqln_lesson (account_id, title, body, position, unit, course, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, ?, 1, ?, ?, ?, NOW(), NOW())', [$a, 'Angles', 'Corners.', $otherUnit, $other, $owen]);

	$ctx += ['course' => $course, 'other' => $other, 'plain' => $plain, 'otherUnit' => $otherUnit, 'otherLesson' => $otherLesson];

	if ($child('add', $ctx) || (int) $one('SELECT COUNT(*) FROM m_zqln_lesson WHERE account_id = ? AND course = ?', [$a, $course]) === 3)
		{
		$child('look', $ctx);
		$child('change', $ctx);
		$child('pupil', $ctx);
		$child('log', $ctx);
		}
	else
		{
		$check('the add forms saved the course\'s units and lessons, so the pages can be read', false);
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

echo 'LB ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
