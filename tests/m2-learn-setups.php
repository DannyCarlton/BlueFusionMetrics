<?php
declare(strict_types=1);

/**
 * M2 self-test, section LE (M2 Part 3 step 3e): the three LMS setups as
 * people, the real files in modules-src/learn/ uploaded under the throwaway
 * id zqln (modules-src/learn.md), each setup an account of its own. Check
 * names start LE, then the setup (family, site, coop) and the reader.
 *
 *   family   a parent (the Owner) and three children: Reading for all three,
 *            Algebra for the eldest, Phonics for the youngest, each lesson
 *            after the first locked behind the one before. The eldest has
 *            finished Reading and comments on its last lesson, naming a
 *            sister; the parent puts a file on it. Each child's own progress
 *            on the tab and the home block, never a sibling's; the middle
 *            child's locked lesson refused by post (finish, comment) and at
 *            every address of its comments and its file (the row's own
 *            addresses, the file's download, ?original and page, the
 *            comment's versions), and kept out of search, the course's
 *            Activity and her notifications; she finishes the lesson before
 *            it through the real post, and the lesson opens with its comment
 *            and file; the parent acting for each child sees that child's
 *   site     a course site: an Owner, a teacher and 30 learners in one course
 *            of four chained lessons, learner k having finished k mod 5 of
 *            them. Five learners (0 to 4 finished) each see exactly their own
 *            line and their own locks; the last lesson's comment and file
 *            reach only those for whom it is open; the teacher's tab
 *   coop     a co-op of 25 people: a coordinator (the Owner), 8 parents (4
 *            teach a course each) and 16 children in Biology, History, Art and
 *            Music, two children to a parent. A child's own progress across
 *            two courses; a comment on a lesson locked for a classmate who
 *            follows the course kept out of her search, Activity and
 *            notifications; a file on a lesson locked for her refused; a
 *            teaching parent refused the courses she is not in, and seeing
 *            her own child's by acting for them; a parent who teaches nothing
 *            has no home block until acting for a child; a lesson and a file
 *            of the course site at a co-op course's address refused
 *
 * Since step 3g (P3-Q2 A): every teacher who does not take the course (the
 * family's parent, the site's teacher, a co-op teaching parent) reads a
 * lesson locked for her on its Teach page, with its comment and file, and
 * finds them by search; the pupil's page links her there, and draws no such
 * link for anyone the lesson is locked for.
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "LE <passed> <failed>". The engine draws for one reader a process
 * and reads a page's {data} once a request, so each reader is a child: this
 * file run again with the reader's name and a context file. Everything is
 * removed at the end, and anything a crashed run left is removed first.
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
use Bfm\Core\Files\UploadSource;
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
use Bfm\Core\Notify\NotificationService;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Projects\ProjectService;
use Bfm\Core\Search\SearchSweep;

const LE_PASSWORD = 'Right-pass-m2p3e';
const LE_ID       = 'zqln';

/**
 * Whether a locked lesson's comment and file are kept from its other places
 * (the file's own page, the course's Files tab, the comment's versions,
 * search, the Activity tab, notifications): M2-P3-QUESTIONS-PROPOSED.md,
 * P3-Q1. Built in step 3f (true); while false, a check of those places that
 * fails prints an OPEN line naming P3-Q1 instead of failing.
 */
const LE_LOCK_ELSEWHERE = true;

$mode = (string) ($argv[1] ?? 'main');

if (preg_match('/\A(main|accept|on|do|[a-z]+-[a-z0-9]+)\z/', $mode) !== 1)
	{
	echo "usage: m2-learn-setups.php [accept|on|do|<setup>-<reader> <context file>]\n";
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
	echo '  FAIL  LE ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
	};

/** A check of a locked lesson's other places (LE_LOCK_ELSEWHERE): until P3-Q1 is built, a failure is an OPEN line, not a failure. */
$held = static function (string $name, bool $ok, string $detail = '') use ($check, $mode): void
	{
	if ($ok || LE_LOCK_ELSEWHERE)
		{
		$check($name, $ok, $detail);
		return;
		}

	echo '  OPEN  LE ' . $mode . ': ' . $name . ' (waiting on P3-Q1)  (' . substr((string) preg_replace('/\s+/', ' ', $detail), 0, 300) . ")\n";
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

/** modules-src/learn/ copied to $dir with the id rewritten to zqln, as section LD copies it. */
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
			$text = str_replace(['"learn"', 'learn.', 'learn_', '/learn/', 'help:learn/'], ['"' . LE_ID . '"', LE_ID . '.', LE_ID . '_', '/' . LE_ID . '/', 'help:' . LE_ID . '/'], $text);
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
	$new      = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-learn-setups');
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

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['mods'], $ctx['run']['account'], $ctx['run']['user']))
		{
		echo 'LE-' . $mode . " 0 1\n";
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
					$done = $admin($as($a, (int) $run['user'], $mods), $a)->accept(LE_ID, LE_PASSWORD, '192.0.2.10');
					}
				catch (\Throwable $e)
					{
					$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
					}

				$check('the Modules page\'s service accepts modules-src/learn (as ' . LE_ID . ')', ($done['id'] ?? '') === LE_ID,
					$why !== '' ? $why : json_encode($done));
				}

			$on = false;

			try
				{
				$on = $admin($as($a, (int) $run['user'], $mods), $a)->switchOn(LE_ID);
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
			require_once $basePath . '/core/pages/module-rows.php';
			require_once $basePath . '/core/pages/items.php';
			require_once $basePath . '/core/pages/home.php';
			require_once $basePath . '/core/pages/files.php';
			require_once $basePath . '/core/pages/files-page.php';
			require_once $basePath . '/core/pages/comments.php';
			require_once $basePath . '/core/pages/search.php';

			$c    = $as($a, (int) $run['user'], $mods, isset($run['for']) ? (int) $run['for'] : null);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-learn-setups'];
			$req    = static function (string $method, int $project, string $path, array $post = []) use ($app, $server): Request
				{
				return (new Request($method, '/projects/' . $project . '/' . LE_ID . '/' . $path, [], $post, ['REQUEST_METHOD' => $method] + $server,
					[], $app))->withRouteParams(['id' => (string) $project, 'module' => LE_ID, 'path' => $path]);
				};
			$rowReq = static function (string $method, int $project, int $lesson, string $tail, array $post = []) use ($app, $server): Request
				{
				return (new Request($method, '/projects/' . $project . '/rows/' . LE_ID . '/lesson/' . $lesson . $tail, [], $post,
					['REQUEST_METHOD' => $method] + $server, [], $app))
					->withRouteParams(['id' => (string) $project, 'module' => LE_ID, 'table' => 'lesson', 'row' => (string) $lesson]);
				};
			$coreReq = static function (string $path, array $params, array $query = []) use ($app, $server): Request
				{
				return (new Request('GET', $path, $query, [], ['REQUEST_METHOD' => 'GET'] + $server, [], $app))->withRouteParams($params);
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
			$plain = static fn (array $r): string => html_entity_decode(trim((string) preg_replace('/\s+/', ' ', strip_tags($r['body']))),
				ENT_QUOTES | ENT_HTML5, 'UTF-8');
			$text  = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' ' . substr($plain($r), 0, 500);
			$no    = static fn (array $r): bool => in_array($r['status'], [403, 404], true);

			// ------------------------------------------------ the real pages and services
			$page   = static fn (int $project, string $path): array => $hit(static fn (): Response => module_page_project($req('GET', $project, $path),
				$deps));
			$finish = static fn (int $project, int $lesson): array => $hit(static fn (): Response => module_post_project($req('POST', $project,
				'lesson/' . $lesson, [ModuleForms::ACTION_FIELD => 'finish', ModuleForms::OCCURRENCE_FIELD => '1', 'f_finished' => '1']), $deps));
			$commentAdd = static fn (int $project, int $lesson, string $body): array => $hit(static fn (): Response
				=> module_row_comment_add($rowReq('POST', $project, $lesson, '/comments', ['body' => $body]), $deps));
			$commentsRead = static fn (int $project, int $lesson): array => $hit(static fn (): Response
				=> module_row_comments_earlier($rowReq('GET', $project, $lesson, '/comments'), $deps));
			$fileAdd = static fn (int $project, int $lesson): array => $hit(static fn (): Response
				=> module_row_files_add($rowReq('POST', $project, $lesson, '/files'), $deps));
			$download = static fn (int $project, int $file, bool $original = false): array => $hit(static fn (): Response
				=> file_download($coreReq('/projects/' . $project . '/files/' . $file . '/download', ['id' => (string) $project,
				'file' => (string) $file], $original ? ['original' => '1'] : []), $deps));
			$fileShow = static fn (int $project, int $file): array => $hit(static fn (): Response
				=> file_show($coreReq('/projects/' . $project . '/files/' . $file, ['id' => (string) $project, 'file' => (string) $file]), $deps));
			$versions = static fn (int $project, int $comment): array => $hit(static fn (): Response
				=> comment_versions($coreReq('/projects/' . $project . '/comments/' . $comment . '/versions', ['id' => (string) $project,
				'comment' => (string) $comment]), $deps));
			$home = static fn (): array => $hit(static fn (): Response => home_show(new Request('GET', '/', [], [], ['REQUEST_METHOD' => 'GET']
				+ $server, [], $app), $deps));

			/**
			 * What a search for $word lists: the results list only (the box
			 * repeats what was typed), '' for none; null when the search page
			 * did not draw, so a broken search never passes as "nothing found".
			 */
			$found = static function (string $word, bool $whole = false) use ($hit, $app, $server, $deps): ?string
				{
				$r = $hit(static fn (): Response => search_page(new Request('GET', '/search', ['q' => $word], [], ['REQUEST_METHOD' => 'GET'] + $server,
					[], $app), $deps));

				if ($r['status'] !== 200 || str_contains($r['body'], 'Search is still being prepared'))
					{
					return null;
					}

				if ($whole)
					{
					// The whole page's text (finding 22: its count and notes).
					return trim((string) preg_replace('~\s+~', ' ', strip_tags($r['body'])));
					}

				return preg_match('~<ol class="search-results">(.*?)</ol>~s', $r['body'], $m) === 1 ? $m[1] : '';
				};
			/**
			 * E2 6d finding 23: whether a tag's pages list the lesson as carrying
			 * a tag, for the reader logged in now. A throwaway tag in the
			 * lesson's project, linked to it, removed afterwards.
			 */
			$tagListed = static function (int $project, int $lesson) use ($pdo, $a, $deps, $basePath): bool
				{
				require_once $basePath . '/core/pages/tags.php';
				$owner = (int) $pdo->query('SELECT id FROM users WHERE account_id = ' . $a . ' ORDER BY id LIMIT 1')->fetchColumn();
				$name  = 'zq23' . bin2hex(random_bytes(3));
				$pdo->prepare('INSERT INTO tags (account_id, project_id, name, name_key, created_by_id, created_at) VALUES (:a, :p, :n, :n2, :u, NOW())')
					->execute(['a' => $a, 'p' => $project, 'n' => $name, 'n2' => $name, 'u' => $owner]);
				$tag = (int) $pdo->lastInsertId();
				$pdo->prepare('INSERT INTO m_' . LE_ID . '_lesson_tags (account_id, tag_id, row_id, project_id, added_by_id, added_at) VALUES (:a, :t, :r, :p, :u, NOW())')
					->execute(['a' => $a, 't' => $tag, 'r' => $lesson, 'p' => $project, 'u' => $owner]);

				try
					{
					return isset(tags_visible($deps, $project, [LE_ID . '_lesson' => [$lesson]])[LE_ID . '_lesson']['rows'][$lesson]);
					}
				finally
					{
					$pdo->exec('DELETE FROM m_' . LE_ID . '_lesson_tags WHERE tag_id = ' . $tag);
					$pdo->exec('DELETE FROM tags WHERE id = ' . $tag);
					}
				};
			$activity = static fn (int $project): string => (string) json_encode($c->get(FeedService::class)->project($project),
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
			$told     = static fn (): string => (string) json_encode($c->get(NotificationService::class)->page(), JSON_UNESCAPED_UNICODE
				| JSON_UNESCAPED_SLASHES);
			$doneRows = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM m_zqln_done WHERE account_id = ' . $a)->fetchColumn();

			/** The progress lines on a tab (one is right), and the home block's lines (null when not drawn). */
			$lines = static fn (array $r): array => preg_match_all('~<p class="progress">(.*?)</p>~s', $r['body'], $m) > 0 ? $m[1] : [];
			$block = static function (array $r): ?array
				{
				if (preg_match('~<div class="learn-progress">(.*?)</div>~s', $r['body'], $m) !== 1)
					{
					return null;
					}

				preg_match_all('~<li>(.*?)</li>~s', $m[1], $li);

				return $li[1];
				};
			$item = static fn (int $project, string $name, string $says): string => '<a href="./projects/' . $project . '/' . LE_ID . '/lessons">'
				. $name . '</a>: ' . $says;
			$tabs = static fn (int $project): array => array_column($c->get(ProjectService::class)->head($project)['tabs'] ?? [], 'label');

			/** One reader's tab: exactly one progress line, saying $says. */
			$tabSays = static function (string $who, int $project, string $course, string $says) use ($page, $lines, $check, $text): array
				{
				$r = $page($project, 'lessons');
				$l = $lines($r);
				$check($who . ': ' . $course . '\'s Lessons tab says "' . $says . '", one progress line and no one else\'s',
					$r['status'] === 200 && $l === [$says], json_encode($l) . ' ' . $text($r));

				return $r;
				};

			/** The home block: exactly these lines, in this order. */
			$blockIs = static function (string $who, array $want) use ($home, $block, $check, $text): void
				{
				$r = $home();
				$b = $block($r);
				$check($who . ': the home block lists exactly ' . ($want === [] ? 'nothing (not drawn)' : count($want) . ' line(s): '
					. implode('; ', array_map(static fn (string $s): string => strip_tags($s), $want))), $r['status'] === 200
					&& ($want === [] ? $b === null : $b === $want), json_encode($b) . ' ' . $text($r));
				};

			/**
			 * A locked lesson, tried at every address by someone for whom it is
			 * locked: the page shows only its lock; finishing and commenting by
			 * post refused with nothing saved; its comments read, a file added,
			 * its file fetched (download, ?original, its page) and its comment's
			 * versions, all refused; search, the course's Activity and the
			 * reader's notifications never show the comment or the file.
			 */
			$lockHolds = static function (string $who, int $project, int $lesson, string $after, int $fileProject, int $file, string $fileName,
				int $comment, string $word)
				use ($page, $finish, $commentAdd, $commentsRead, $fileAdd, $download, $fileShow, $versions, $found, $activity, $told, $doneRows,
					$check, $held, $text, $no, $pdo, $a, $deps, $tagListed): void
				{
				$r = $page($project, 'lesson/' . $lesson);
				$b = $r['body'];
				$check($who . ': the locked lesson\'s page shows only "Opens after ' . $after . '"', $r['status'] === 200
					&& str_contains($b, '<p class="lock">Opens after ') && str_contains($b, '>' . $after . '</a>.') && !str_contains($b, 'value="finish"')
					&& !str_contains($b, '<div class="body">'), $text($r));
				$check($who . ': ... with no comment, no file and no place to add either', !str_contains($b, $word) && !str_contains($b, $fileName)
					&& !str_contains($b, '/lesson/' . $lesson . '/comments') && !str_contains($b, '/lesson/' . $lesson . '/files'), $text($r));
				$check($who . ': ... and no link to the Teach tab (step 3g: drawn only for teachers)', !str_contains($b, '/teach/lesson/')
					&& !str_contains($b, 'module-link'), $text($r));

				$before   = $doneRows();
				$comments = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM comments WHERE account_id = ' . $a)->fetchColumn();
				$cBefore  = $comments();
				$r        = $finish($project, $lesson);
				$check($who . ': finishing it by post is 404, nothing saved', $r['status'] === 404 && $doneRows() === $before, $text($r));
				$r = $commentAdd($project, $lesson, 'Can I see it?');
				$check($who . ': a comment posted to it is 404, nothing saved', $r['status'] === 404 && $comments() === $cBefore, $text($r));
				$r = $commentsRead($project, $lesson);
				$check($who . ': its comments read at the row\'s address: 404', $r['status'] === 404, $text($r));
				$r = $fileAdd($project, $lesson);
				$check($who . ': a file added at the row\'s address: 404', $r['status'] === 404, $text($r));

				$r = $download($fileProject, $file);
				$check($who . ': its file by its download address: 404', $r['status'] === 404, $text($r));
				$r = $download($fileProject, $file, true);
				$check($who . ': ... with ?original=1: 404', $r['status'] === 404, $text($r));
				$r = $fileShow($fileProject, $file);
				$held($who . ': ... the file\'s own page: refused, its name not shown', $no($r) && !str_contains($r['body'], $fileName), $text($r));
				$e = (string) json_encode($deps->files()->elsewhere($fileProject), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
				$held($who . ': ... the course\'s Files tab does not list it among files attached elsewhere', !str_contains($e, $fileName), substr($e, 0, 500));
				$r = $versions($project, $comment);
				$held($who . ': the comment\'s versions page: refused, its words not shown', $no($r) && !str_contains($r['body'], $word), $text($r));

				$s = $found($word);
				$check($who . ': the search page draws', $s !== null);
				$held($who . ': search for a word of the comment lists nothing', $s === '', substr(strip_tags((string) $s), 0, 500));
				// E2 6d finding 22: nor counts it, nor says one was left off.
				$sp = (string) $found($word, true);
				$held($who . ': ... the count says nothing matches, and nothing was "left off" (finding 22)',
					str_contains($sp, 'Nothing matches') && !str_contains($sp, 'left off this page') && preg_match('~\b1 result\b~', $sp) !== 1,
					substr($sp, 0, 400));
				$s = $found(pathinfo($fileName, PATHINFO_FILENAME));
				$held($who . ': search for the file\'s name lists nothing', $s === '', substr(strip_tags((string) $s), 0, 500));
				$held($who . ': a tag\'s pages do not list the locked lesson as carrying it (finding 23)', !$tagListed($project, $lesson));
				$f = $activity($project);
				$held($who . ': the course\'s Activity never shows the comment\'s words', !str_contains($f, $word), substr($f, 0, 700));
				$n = $told();
				$held($who . ': her notifications never show the comment\'s words', !str_contains($n, $word), substr($n, 0, 700));
				};

			/** The same lesson open for $who: its comment and file shown, the file sent, search finding the comment. */
			$opens = static function (string $who, int $project, int $lesson, int $file, string $fileName, string $word)
				use ($page, $download, $found, $activity, $check, $text, $deps, $tagListed): void
				{
				$check($who . ': a tag\'s pages list the open lesson as carrying it (finding 23)', $tagListed($project, $lesson));
				$r = $page($project, 'lesson/' . $lesson);
				$check($who . ': the lesson is open: its text, its comment and its file', $r['status'] === 200 && str_contains($r['body'], '<div class="body">')
					&& str_contains($r['body'], $word) && str_contains($r['body'], $fileName) && !str_contains($r['body'], '<p class="lock">'), $text($r));
				$r = $download($project, $file);
				$check($who . ': its file is sent', $r['status'] === 200, $text($r));
				$s = $found($word);
				$check($who . ': search finds the comment', $s !== null && str_contains($s, $word), substr(strip_tags((string) $s), 0, 500));
				$s = $found(pathinfo($fileName, PATHINFO_FILENAME));
				$check($who . ': search finds the file by its name', $s !== null && str_contains($s, $fileName), substr(strip_tags((string) $s), 0, 500));
				$e = (string) json_encode($deps->files()->elsewhere($project), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
				$check($who . ': the course\'s Files tab lists it among files attached elsewhere', str_contains($e, $fileName), substr($e, 0, 500));
				$f = $activity($project);
				$check($who . ': the course\'s Activity shows the file\'s line', str_contains($f, $fileName), substr($f, 0, 500));
				};

			/**
			 * A teacher who does not take the course, on a lesson locked for her
			 * (step 3g, P3-Q2 A): the pupil's page shows the lock and links to the
			 * Teach page, which shows the lesson's comment and file; the comment
			 * read at the row's address, the file sent, search finding both. No
			 * file checks for $file 0.
			 */
			$teaches = static function (string $who, int $project, int $lesson, int $file, string $fileName, string $word)
				use ($page, $download, $found, $commentsRead, $check, $text): void
				{
				$r = $page($project, 'lesson/' . $lesson);
				$check($who . ': the lesson is locked for her on the pupil\'s page, with a link to its Teach page', $r['status'] === 200
					&& str_contains($r['body'], '<p class="lock">') && str_contains($r['body'], '/' . LE_ID . '/teach/lesson/' . $lesson . '">'), $text($r));
				$r = $page($project, 'teach/lesson/' . $lesson);
				$check($who . ': its Teach page shows its comment' . ($file > 0 ? ' and its file' : ''), $r['status'] === 200
					&& str_contains($r['body'], $word) && ($file === 0 || str_contains($r['body'], $fileName)), $text($r));
				$r = $commentsRead($project, $lesson);
				$check($who . ': its comments\' own address lets her through (303 to the thread, not 404)', $r['status'] === 303
					&& str_contains($r['location'], '/lesson/' . $lesson . '#comments'), $text($r));
				$s = $found($word);
				$check($who . ': search finds the comment', $s !== null && str_contains($s, $word), substr(strip_tags((string) $s), 0, 500));

				if ($file > 0)
					{
					$r = $download($project, $file);
					$check($who . ': its file is sent', $r['status'] === 200, $text($r));
					$s = $found(pathinfo($fileName, PATHINFO_FILENAME));
					$check($who . ': search finds the file by its name', $s !== null && str_contains($s, $fileName), substr(strip_tags((string) $s), 0, 500));
					}
				};

			$S = (array) ($ctx['setups'] ?? []);

			if ($mode === 'do')
				{
				// ---------------------------------------- setup steps through the real services
				$do  = (array) $ctx['do'];
				$out = [];

				if ($do['what'] === 'comment')
					{
					$r = $commentAdd((int) $do['project'], (int) $do['lesson'], (string) $do['body']);
					$id = (int) $pdo->query('SELECT MAX(id) FROM comments WHERE account_id = ' . $a)->fetchColumn();
					$check($do['label'] . ': the comment is posted through the lesson\'s own address (303)', $r['status'] === 303 && $id > 0, $text($r));
					$out['comment'] = $id;
					}
				elseif ($do['what'] === 'file')
					{
					$src = (string) $ctx['tmp'] . DIRECTORY_SEPARATOR . (string) $do['name'];
					file_put_contents($src, "Notes.\n");
					$got = $deps->files()->addToRow(LE_ID . '_lesson', (int) $do['lesson'], [UploadSource::local($src, (string) $do['name'])]);
					$check($do['label'] . ': the teacher puts the file on the lesson', ($got[0]['ok'] ?? false) === true && is_int($got[0]['fileId'] ?? null),
						json_encode($got));
					$out['file'] = (int) ($got[0]['fileId'] ?? 0);
					}
				else
					{
					$got = $c->get(NotificationService::class)->setProjectFollow((int) $do['project'], true);
					$check($do['label'] . ': she follows the course', is_array($got), json_encode($got));
					}

				file_put_contents((string) $ctx['out'], $json($out));
				}
			elseif (str_starts_with($mode, 'family-'))
				{
				$F = (array) $S['family'];
				[$R, $G, $H] = [(int) $F['reading'], (int) $F['algebra'], (int) $F['phonics']];
				$L = (array) $F['lessons'];
				$word = (string) $F['word'];
				$fileName = (string) $F['fileName'];
				$k3 = '3 of 3 lessons done, 100%';

				if ($mode === 'family-abe')
					{
					$tabSays('Abe', $R, 'Reading', $k3);
					$tabSays('Abe', $G, 'Algebra', '1 of 2 lessons done, 50%');
					$blockIs('Abe', [$item($R, 'Reading', $k3), $item($G, 'Algebra', '1 of 2 lessons done, 50%')]);
					$r = $page($H, 'lessons');
					$check('Abe: Phonics (his brother\'s) is refused him', $no($r), $text($r));
					$opens('Abe', $R, (int) $L['ant'], (int) $F['file'], $fileName, $word);
					}
				elseif ($mode === 'family-bea1')
					{
					$r = $tabSays('Bea', $R, 'Reading', '1 of 3 lessons done, 33%');
					$check('Bea: the tab shows her own locks: The Ant opens after The Crow, The Crow is open', str_contains($r['body'], '(opens after The Crow)')
						&& substr_count($r['body'], '(opens after') === 1 && str_contains($r['body'], '>The Fox</a> <span class="finished">(finished)</span>'),
						substr((string) strstr($r['body'], '<ol class="units">'), 0, 900));
					$blockIs('Bea', [$item($R, 'Reading', '1 of 3 lessons done, 33%')]);
					$r = $home();
					$check('Bea: nothing of her brother\'s on her home page (Algebra, 100%)', !str_contains($r['body'], 'Algebra')
						&& !str_contains($r['body'], '100%'), $text($r));
					$r = $page($G, 'lessons');
					$check('Bea: Algebra (her brother\'s) is refused her', $no($r), $text($r));

					$lockHolds('Bea', $R, (int) $L['ant'], 'The Crow', $R, (int) $F['file'], $fileName, (int) $F['comment'], $word);

					$r = $finish($R, (int) $L['crow']);
					$check('Bea: "I\'ve finished this lesson" on The Crow, through the real post', $r['status'] === 303, $text($r));
					}
				elseif ($mode === 'family-bea2')
					{
					$tabSays('Bea', $R, 'Reading', '2 of 3 lessons done, 67%');
					$opens('Bea', $R, (int) $L['ant'], (int) $F['file'], $fileName, $word);
					}
				elseif ($mode === 'family-cy')
					{
					$tabSays('Cy', $R, 'Reading', '0 of 3 lessons done, 0%');
					$tabSays('Cy', $H, 'Phonics', '1 of 2 lessons done, 50%');
					$blockIs('Cy', [$item($R, 'Reading', '0 of 3 lessons done, 0%'), $item($H, 'Phonics', '1 of 2 lessons done, 50%')]);
					$r = $page($R, 'lesson/' . (int) $L['crow']);
					$check('Cy: The Crow is locked for him, opening after The Fox', $r['status'] === 200
						&& str_contains($r['body'], '>The Fox</a>.') && str_contains($r['body'], '<p class="lock">'), $text($r));
					$r = $page($R, 'lesson/' . (int) $L['ant']);
					$check('Cy: The Ant names only the lesson it opens after (The Crow), not his whole way there', $r['status'] === 200
						&& str_contains($r['body'], '>The Crow</a>.') && !str_contains($r['body'], $word), $text($r));
					$r = $page($H, 'lesson/' . (int) $L['long']);
					$check('Cy: Long vowels is open (he finished Short vowels)', $r['status'] === 200 && str_contains($r['body'], 'value="finish"'),
						$text($r));
					}
				elseif ($mode === 'family-mom')
					{
					$check('Mom (the Owner, a Lead in each course) holds Teach and not Take', $c->get(Permissions::class)->can(LE_ID . '.teach', $R)
						&& !$c->get(Permissions::class)->can(LE_ID . '.take', $R));
					$tabSays('Mom', $R, 'Reading', '0 of 3 lessons done, 0%');
					$r = $page($R, 'teach');
					$check('Mom: the Teach tab lists the three lessons', $r['status'] === 200 && str_contains($r['body'], 'The Fox')
						&& str_contains($r['body'], 'The Crow') && str_contains($r['body'], 'The Ant'), $text($r));
					$r = $page($R, 'teach/lesson/' . (int) $L['ant']);
					$check('Mom: The Ant on the Teach tab, whatever its lock', $r['status'] === 200 && str_contains($r['body'], 'Ants are strong'), $text($r));
					$teaches('Mom', $R, (int) $L['ant'], (int) $F['file'], $fileName, $word);
					}
				elseif ($mode === 'family-momforbea')
					{
					$tabSays('Mom acting for Bea', $R, 'Reading', '1 of 3 lessons done, 33%');
					$blockIs('Mom acting for Bea', [$item($R, 'Reading', '1 of 3 lessons done, 33%')]);
					$r = $page($R, 'lesson/' . (int) $L['ant']);
					$check('Mom acting for Bea: The Ant is locked, as for Bea', $r['status'] === 200 && str_contains($r['body'], '<p class="lock">')
						&& !str_contains($r['body'], $word), $text($r));
					}
				elseif ($mode === 'family-momforcy')
					{
					$blockIs('Mom acting for Cy', [$item($R, 'Reading', '0 of 3 lessons done, 0%'), $item($H, 'Phonics', '1 of 2 lessons done, 50%')]);
					}
				else
					{
					$check('a reader this file knows', false, $mode);
					}
				}
			elseif (str_starts_with($mode, 'site-'))
				{
				$X = (array) $S['site'];
				$P = (int) $X['course'];
				$L = array_map('intval', (array) $X['lessons']);
				$titles = ['Statements', 'Negation', 'Conjunction', 'Implication'];
				$word = (string) $X['word'];
				$fileName = (string) $X['fileName'];

				if (preg_match('/\Asite-l(\d)\z/', $mode, $mm) === 1)
					{
					$k    = (int) $mm[1];
					$who  = 'a learner with ' . $k . ' finished';
					$says = $k . ' of 4 lessons done, ' . [0, 25, 50, 75, 100][$k] . '%';
					$r    = $tabSays($who, $P, 'Intro to Logic', $says);
					$want = max(0, 3 - $k);
					$check($who . ': the tab locks exactly ' . $want . ' lesson(s), his own', substr_count($r['body'], '(opens after') === $want
						&& substr_count($r['body'], '(finished)') === $k, substr((string) strstr($r['body'], '<ol class="units">'), 0, 900));
					$blockIs($who, [$item($P, 'Intro to Logic', $says)]);

					if ($k < 4)
						{
						$r = $page($P, 'lesson/' . $L[$k]);
						$check($who . ': ' . $titles[$k] . ', the next, is open with its button', $r['status'] === 200
							&& str_contains($r['body'], 'value="finish"'), $text($r));
						}

					if ($k < 3)
						{
						$lockHolds($who, $P, $L[3], 'Conjunction', $P, (int) $X['file'], $fileName, (int) $X['comment'], $word);
						}
					else
						{
						$opens($who, $P, $L[3], (int) $X['file'], $fileName, $word);
						}
					}
				elseif ($mode === 'site-tia')
					{
					$tabSays('Tia (the teacher)', $P, 'Intro to Logic', '0 of 4 lessons done, 0%');
					$r = $page($P, 'teach');
					$check('Tia: the Teach tab lists the four lessons in order', $r['status'] === 200
						&& strpos($r['body'], 'Statements') < strpos($r['body'], 'Negation') && strpos($r['body'], 'Conjunction')
						< strpos($r['body'], 'Implication'), $text($r));
					$teaches('Tia', $P, $L[3], (int) $X['file'], $fileName, $word);
					}
				else
					{
					$check('a reader this file knows', false, $mode);
					}
				}
			elseif (str_starts_with($mode, 'coop-'))
				{
				$X = (array) $S['coop'];
				[$B, $Y, $A, $M] = [(int) $X['biology'], (int) $X['history'], (int) $X['art'], (int) $X['music']];
				$L = array_map('intval', (array) $X['lessons']);
				$word = (string) $X['word'];
				$fileName = (string) $X['fileName'];

				if ($mode === 'coop-k06')
					{
					$tabSays('K06', $B, 'Biology', '0 of 2 lessons done, 0%');
					$blockIs('K06', [$item($B, 'Biology', '0 of 2 lessons done, 0%'), $item($Y, 'History', '0 of 2 lessons done, 0%')]);
					$r = $page($A, 'lessons');
					$check('K06: Art, a course she is not in, is refused', $no($r), $text($r));

					// The comment is on Plants, locked for her in Biology; the file is on Greece, locked for her in History.
					$lockHolds('K06', $B, $L['plants'], 'Cells', $Y, (int) $X['file'], $fileName, (int) $X['comment'], $word);
					$r = $page($Y, 'lesson/' . $L['greece']);
					$check('K06: Greece is locked for her, opening after Rome', $r['status'] === 200 && str_contains($r['body'], '>Rome</a>.')
						&& !str_contains($r['body'], $fileName), $text($r));

					$r = $page($B, 'lesson/' . (int) $X['siteLesson']);
					$check('K06: the course site\'s lesson at Biology\'s address: 404', $r['status'] === 404, $text($r));
					$r = $download($B, (int) $X['siteFile']);
					$check('K06: the course site\'s file at Biology\'s address: 404', $r['status'] === 404, $text($r));
					}
				elseif ($mode === 'coop-k05')
					{
					$tabSays('K05', $B, 'Biology', '2 of 2 lessons done, 100%');
					$tabSays('K05', $Y, 'History', '1 of 2 lessons done, 50%');
					$blockIs('K05', [$item($B, 'Biology', '2 of 2 lessons done, 100%'), $item($Y, 'History', '1 of 2 lessons done, 50%')]);
					$r = $page($B, 'lesson/' . $L['plants']);
					$check('K05: Plants shows her own comment', $r['status'] === 200 && str_contains($r['body'], $word), $text($r));
					$s = $found($word);
					$check('K05: search finds her comment', $s !== null && str_contains($s, $word), substr(strip_tags((string) $s), 0, 500));
					$r = $page($Y, 'lesson/' . $L['greece']);
					$check('K05: Greece is open for her (she finished Rome), its file listed', $r['status'] === 200 && str_contains($r['body'], $fileName),
						$text($r));
					$r = $download($Y, (int) $X['file']);
					$check('K05: Greece\'s file is sent', $r['status'] === 200, $text($r));
					}
				elseif ($mode === 'coop-p1')
					{
					$check('P1 teaches Biology', $c->get(Permissions::class)->can(LE_ID . '.teach', $B));
					$tabSays('P1', $B, 'Biology', '0 of 2 lessons done, 0%');
					$r = $page($B, 'teach');
					$check('P1: Biology\'s Teach tab', $r['status'] === 200 && str_contains($r['body'], 'Plants'), $text($r));
					$teaches('P1', $B, $L['plants'], 0, '', $word);
					$r  = $page($Y, 'lessons');
					$r2 = $page($M, 'lessons');
					$check('P1: History and Music (courses she does not teach or take) are refused, her children\'s Music too', $no($r) && $no($r2),
						$text($r) . ' | ' . $text($r2));
					$blockIs('P1', [$item($B, 'Biology', '0 of 2 lessons done, 0%')]);
					}
				elseif ($mode === 'coop-p1fork01')
					{
					$blockIs('P1 acting for K01', [$item($B, 'Biology', '1 of 2 lessons done, 50%'), $item($M, 'Music', '0 of 2 lessons done, 0%')]);
					$tabSays('P1 acting for K01', $M, 'Music', '0 of 2 lessons done, 0%');
					}
				elseif ($mode === 'coop-p1fork02')
					{
					$blockIs('P1 acting for K02', [$item($B, 'Biology', '0 of 2 lessons done, 0%'), $item($M, 'Music', '0 of 2 lessons done, 0%')]);
					}
				elseif ($mode === 'coop-p5')
					{
					$blockIs('P5 (teaches nothing)', []);
					$r = $page($Y, 'lessons');
					$check('P5: History, her children\'s course, is refused her alone', $no($r), $text($r));
					}
				elseif ($mode === 'coop-p5fork09')
					{
					$blockIs('P5 acting for K09', [$item($Y, 'History', '0 of 2 lessons done, 0%'), $item($A, 'Art', '0 of 1 lessons done, 0%')]);
					}
				else
					{
					$check('a reader this file knows', false, $mode);
					}
				}
			else
				{
				$check('a reader this file knows', false, $mode);
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'LE-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-le-' . bin2hex(random_bytes(4));
$mods = $tmp . DIRECTORY_SEPARATOR . 'modules';
mkdir($mods, 0775, true);

/** Run this file again as a child: its checks are counted here. */
$open  = 0;
$child = static function (string $which, array $context) use ($tmp, $json, $check, &$pass, &$fail, &$open): bool
	{
	$file = $tmp . DIRECTORY_SEPARATOR . 'context-' . $which . '-' . bin2hex(random_bytes(3)) . '.json';
	file_put_contents($file, $json($context));

	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg(__FILE__) . ' ' . $which . ' ' . escapeshellarg($file) . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\ALE-' . preg_quote($which, '/') . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-learn-setups.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

		return false;
		}

	foreach (array_slice($out, 0, -1) as $line)
		{
		$open += str_starts_with($line, '  OPEN  ') ? 1 : 0;
		echo $line . "\n";
		}

	$pass += (int) $m[1];
	$fail += (int) $m[2];

	return (int) $m[2] === 0;
	};

$c = $services();
// The search build and the notification job read the test's modules folder, where the copy is.
$c->value('modules.dir', $mods);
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

$accounts = [];

try
	{
	$clear();

	$copied = $copyAs($mods . DIRECTORY_SEPARATOR . LE_ID);
	$check('the copy holds module.json, install.cbs, actions.cbs, plugin.cbs and the five pages', $copied >= 9
		&& is_file($mods . '/' . LE_ID . '/plugin.cbs'), $copied . ' files');

	$hash = PasswordHasher::hash(LE_PASSWORD);

	/** An account of its own for a setup, with the starting roles and a notification cursor from its first line. */
	$account = static function (string $name) use ($pdo, $ins, $q, &$accounts): array
		{
		$a = $ins('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (?, ?, ?, NOW())',
			[$name, 'selftest-' . bin2hex(random_bytes(4)), 'America/Chicago']);
		$accounts[] = $a;
		$keys = bfm_selftest_seed($pdo, $a);
		$q('INSERT INTO notify_cursor (account_id, last_log_id, updated_at) VALUES (?, 0, NOW()) ON DUPLICATE KEY UPDATE last_log_id = 0', [$a]);

		// The grants the module suggests (module.json `roles`), as "Add suggested roles" would add them.
		foreach (['lead' => ['teach', 'see_all'], 'full' => ['take', 'teach', 'see_all'], 'contributor' => ['take'], 'restricted' => ['take']]
			as $role => $perms)
			{
			foreach ($perms as $perm)
				{
				if (isset($keys[$role]))
					{
					$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], LE_ID . '.' . $perm]);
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
	$course = static fn (int $a, string $name, int $by): int => $ins('INSERT INTO projects (account_id, parent_id, name, description, kind,'
		. ' created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, ?, NOW())', [$a, $name, '', LE_ID . '_course', $by]);
	$member = static fn (int $a, array $keys, int $p, int $u, string $role) => $q("INSERT INTO project_users (account_id, project_id, user_id,"
		. " state, role_id, via, added_by_id, created_at) VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $p, $u, $keys[$role]]);
	$link = static fn (int $a, int $parent, int $kid) => $q('INSERT INTO user_links (account_id, user_id, for_user_id, created_by_id, created_at,'
		. ' copy_notices) VALUES (?, ?, ?, NULL, NOW(), 0)', [$a, $parent, $kid]);
	$unit = static fn (int $a, int $p, string $title, int $by): int => $ins('INSERT INTO m_zqln_unit (account_id, title, position, course,'
		. ' added_by_id, created_at, updated_at) VALUES (?, ?, 1, ?, ?, NOW(), NOW())', [$a, $title, $p, $by]);
	$lesson = static fn (int $a, int $p, int $u, string $title, string $body, int $pos, ?int $after, int $by): int => $ins('INSERT INTO'
		. ' m_zqln_lesson (account_id, title, body, position, unit, opens_after, course, added_by_id, created_at, updated_at)'
		. ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())', [$a, $title, $body, $pos, $u, $after, $p, $by]);
	/** A finished lesson, written by hand as the finish action writes it. */
	$finished = static fn (int $a, int $pupil, int $p, int $l): int => $ins('INSERT INTO m_zqln_done (account_id, person_id, lesson, pupil, course,'
		. ' finished, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1, ?, NOW(), NOW())', [$a, $pupil, $l, $pupil, $p, $pupil]);
	$chain = static function (int $a, int $p, string $unitTitle, array $titles, int $by) use ($unit, $lesson): array
		{
		$u     = $unit($a, $p, $unitTitle, $by);
		$ids   = [];
		$after = null;

		foreach (array_values($titles) as $i => $t)
			{
			$after = $ids[] = $lesson($a, $p, $u, $t, $t . ': the lesson\'s text.', $i + 1, $after, $by);
			}

		return $ids;
		};

	// ------------------------------------------------------------- the people
	[$fa, $fk] = $account('M2 setups: a family');
	$mom = $person($fa, $fk, 'mom@lf.local', 'Mia Home', true);
	$abe = $person($fa, $fk, 'abe@lf.local', 'Abe Home', false);
	$bea = $person($fa, $fk, 'bea@lf.local', 'Bea Home', false);
	$cy  = $person($fa, $fk, 'cy@lf.local', 'Cy Home', false);

	[$sa, $sk] = $account('M2 setups: a course site');
	$olga     = $person($sa, $sk, 'olga@ls.local', 'Olga Owner', true);
	$tia      = $person($sa, $sk, 'tia@ls.local', 'Tia Teacher', false);
	$learners = [];

	for ($k = 1; $k <= 30; $k++)
		{
		$learners[$k] = $person($sa, $sk, sprintf('l%02d@ls.local', $k), sprintf('Learner %02d', $k), false);
		}

	[$ca, $ck] = $account('M2 setups: a co-op');
	$cora    = $person($ca, $ck, 'cora@lc.local', 'Cora Coordinator', true);
	$parents = [];
	$kids    = [];

	for ($i = 1; $i <= 8; $i++)
		{
		$parents[$i] = $person($ca, $ck, 'p' . $i . '@lc.local', 'Parent ' . $i, false);
		}

	for ($k = 1; $k <= 16; $k++)
		{
		$kids[$k] = $person($ca, $ck, sprintf('k%02d@lc.local', $k), sprintf('Kid %02d', $k), false);
		$link($ca, $parents[(int) ceil($k / 2)], $kids[$k]);
		}

	$check('the co-op is 25 people: a coordinator, 8 parents and 16 children', (int) $one('SELECT COUNT(*) FROM users WHERE account_id = ?'
		. ' AND is_active = 1', [$ca]) === 25);
	$check('the course site is an Owner, a teacher and 30 learners', (int) $one('SELECT COUNT(*) FROM users WHERE account_id = ?', [$sa]) === 32);

	foreach ([$abe, $bea, $cy] as $kid)
		{
		$link($fa, $mom, $kid);
		}

	$base = ['mods' => $mods, 'tmp' => $tmp];

	if (!$child('accept', $base + ['run' => ['account' => $fa, 'user' => $mom, 'setup' => 'family']]))
		{
		throw new \RuntimeException('the copy of modules-src/learn was not accepted and switched on, so its pages cannot be tried');
		}

	$child('on', $base + ['run' => ['account' => $sa, 'user' => $olga, 'setup' => 'course site']]);
	$child('on', $base + ['run' => ['account' => $ca, 'user' => $cora, 'setup' => 'co-op']]);

	// ------------------------------------------------------------- the family
	$reading = $course($fa, 'Reading', $mom);
	$algebra = $course($fa, 'Algebra', $mom);
	$phonics = $course($fa, 'Phonics', $mom);

	foreach ([$reading, $algebra, $phonics] as $p)
		{
		$member($fa, $fk, $p, $mom, 'lead');
		}

	foreach ([[$reading, $abe], [$reading, $bea], [$reading, $cy], [$algebra, $abe], [$phonics, $cy]] as [$p, $u])
		{
		$member($fa, $fk, $p, $u, 'contributor');
		}

	[$fox, $crow, $ant] = $chain($fa, $reading, 'Stories', ['The Fox', 'The Crow', 'The Ant'], $mom);
	[$vars]             = $chain($fa, $algebra, 'Basics', ['Variables', 'Equations'], $mom);
	[$short, $long]     = $chain($fa, $phonics, 'Vowels', ['Short vowels', 'Long vowels'], $mom);
	$q('UPDATE m_zqln_lesson SET body = ? WHERE id = ?', ['Ants are strong: they carry ten times their weight.', $ant]);

	foreach ([[$abe, $reading, $fox], [$abe, $reading, $crow], [$abe, $reading, $ant], [$abe, $algebra, $vars], [$bea, $reading, $fox],
		[$cy, $phonics, $short]] as [$u, $p, $l])
		{
		$finished($fa, $u, $p, $l);
		}

	// ------------------------------------------------------------- the course site
	$logic = $course($sa, 'Intro to Logic', $olga);
	$member($sa, $sk, $logic, $tia, 'lead');

	foreach ($learners as $u)
		{
		$member($sa, $sk, $logic, $u, 'contributor');
		}

	$logicLessons = $chain($sa, $logic, 'Propositions', ['Statements', 'Negation', 'Conjunction', 'Implication'], $tia);

	foreach ($learners as $k => $u)
		{
		for ($i = 0; $i < $k % 5; $i++)
			{
			$finished($sa, $u, $logic, $logicLessons[$i]);
			}
		}

	// ------------------------------------------------------------- the co-op
	$biology = $course($ca, 'Biology', $cora);
	$history = $course($ca, 'History', $cora);
	$art     = $course($ca, 'Art', $cora);
	$music   = $course($ca, 'Music', $cora);

	foreach ([[$biology, 1, range(1, 8)], [$history, 2, range(5, 12)], [$art, 3, range(9, 16)], [$music, 4, [1, 2, 3, 4, 13, 14, 15, 16]]]
		as [$p, $teacher, $in])
		{
		$member($ca, $ck, $p, $parents[$teacher], 'lead');

		foreach ($in as $k)
			{
			$member($ca, $ck, $p, $kids[$k], 'contributor');
			}
		}

	[$cells, $plants] = $chain($ca, $biology, 'Life', ['Cells', 'Plants'], $parents[1]);
	[$rome, $greece]  = $chain($ca, $history, 'Ancient', ['Rome', 'Greece'], $parents[2]);
	$chain($ca, $art, 'Colour', ['Color'], $parents[3]);
	$chain($ca, $music, 'Sound', ['Rhythm', 'Pitch'], $parents[4]);

	foreach ([[$kids[1], $biology, $cells], [$kids[5], $biology, $cells], [$kids[5], $biology, $plants], [$kids[5], $history, $rome]]
		as [$u, $p, $l])
		{
		$finished($ca, $u, $p, $l);
		}

	// --------------------------------------- comments, files and a follow, through the real services
	$doOut = static function (string $label, int $a, int $user, array $do) use ($child, $base, $tmp): array
		{
		$out = $tmp . DIRECTORY_SEPARATOR . 'out-' . bin2hex(random_bytes(3)) . '.json';
		$child('do', $base + ['run' => ['account' => $a, 'user' => $user], 'do' => $do + ['label' => $label], 'out' => $out]);

		return (array) json_decode((string) @file_get_contents($out), true);
		};

	$fWord = 'quokkaword';
	$fComment = (int) ($doOut('family: Abe', $fa, $abe, ['what' => 'comment', 'project' => $reading, 'lesson' => $ant,
		'body' => 'Ants are strong, ' . $fWord . '. Bea, look: @bea@lf.local'])['comment'] ?? 0);
	$fFile = (int) ($doOut('family: Mom', $fa, $mom, ['what' => 'file', 'lesson' => $ant, 'name' => 'ant-facts.txt'])['file'] ?? 0);

	$sWord = 'pangolinword';
	$sComment = (int) ($doOut('site: learner 4', $sa, $learners[4], ['what' => 'comment', 'project' => $logic, 'lesson' => $logicLessons[3],
		'body' => 'If it rains, the ground is wet: ' . $sWord . '.'])['comment'] ?? 0);
	$sFile = (int) ($doOut('site: Tia', $sa, $tia, ['what' => 'file', 'lesson' => $logicLessons[3], 'name' => 'truth-table.txt'])['file'] ?? 0);

	$cWord = 'okapiword';
	$doOut('co-op: K06', $ca, $kids[6], ['what' => 'follow', 'project' => $biology]);
	$cComment = (int) ($doOut('co-op: K05', $ca, $kids[5], ['what' => 'comment', 'project' => $biology, 'lesson' => $plants,
		'body' => 'Leaves turn to the sun, ' . $cWord . '. @k06@lc.local'])['comment'] ?? 0);
	$cFile = (int) ($doOut('co-op: P2', $ca, $parents[2], ['what' => 'file', 'lesson' => $greece, 'name' => 'greek-map.txt'])['file'] ?? 0);

	// Search and notifications as BFM Cron would build them: the whole search list for each account, every new line told.
	foreach ([$fa, $sa, $ca] as $acct)
		{
		$sweep = $c->get(SearchSweep::class);
		$sweep->startOver($acct);
		$built = $sweep->buildNow($acct);
		$check('search is built for account ' . $acct, $built !== null, json_encode($built));

		foreach ($c->get(JobRegistry::class)->all() as $job)
			{
			if ($job->name() === 'notify' && method_exists($job, 'runAccount'))
				{
				$job->runAccount($acct);
				}
			}
		}

	$check('the family\'s comment and file, the site\'s and the co-op\'s were all made', min($fComment, $fFile, $sComment, $sFile, $cComment, $cFile) > 0,
		json_encode([$fComment, $fFile, $sComment, $sFile, $cComment, $cFile]));

	$setups = [
		'family' => ['reading' => $reading, 'algebra' => $algebra, 'phonics' => $phonics,
			'lessons' => ['fox' => $fox, 'crow' => $crow, 'ant' => $ant, 'short' => $short, 'long' => $long],
			'word' => $fWord, 'comment' => $fComment, 'file' => $fFile, 'fileName' => 'ant-facts.txt'],
		'site'   => ['course' => $logic, 'lessons' => $logicLessons, 'word' => $sWord, 'comment' => $sComment, 'file' => $sFile,
			'fileName' => 'truth-table.txt'],
		'coop'   => ['biology' => $biology, 'history' => $history, 'art' => $art, 'music' => $music,
			'lessons' => ['cells' => $cells, 'plants' => $plants, 'rome' => $rome, 'greece' => $greece],
			'word' => $cWord, 'comment' => $cComment, 'file' => $cFile, 'fileName' => 'greek-map.txt',
			'siteLesson' => $logicLessons[0], 'siteFile' => $sFile],
		];

	$readers = [
		// The parent acting for Bea goes first: Bea finishes The Crow in her own first run.
		['family-momforbea', $fa, $mom, $bea],
		['family-abe', $fa, $abe, null],
		['family-bea1', $fa, $bea, null],
		['family-bea2', $fa, $bea, null],
		['family-cy', $fa, $cy, null],
		['family-mom', $fa, $mom, null],
		['family-momforcy', $fa, $mom, $cy],
		// Learner k has finished k mod 5 lessons: learner 5 none, learners 1 to 4 one to four. The reader's name says how many.
		['site-l0', $sa, $learners[5], null],
		['site-l1', $sa, $learners[1], null],
		['site-l2', $sa, $learners[2], null],
		['site-l3', $sa, $learners[3], null],
		['site-l4', $sa, $learners[4], null],
		['site-tia', $sa, $tia, null],
		['coop-k06', $ca, $kids[6], null],
		['coop-k05', $ca, $kids[5], null],
		['coop-p1', $ca, $parents[1], null],
		['coop-p1fork01', $ca, $parents[1], $kids[1]],
		['coop-p1fork02', $ca, $parents[1], $kids[2]],
		['coop-p5', $ca, $parents[5], null],
		['coop-p5fork09', $ca, $parents[5], $kids[9]],
		];

	foreach ($readers as [$which, $acct, $user, $for])
		{
		$child($which, $base + ['run' => ['account' => $acct, 'user' => $user] + ($for === null ? [] : ['for' => $for]), 'setups' => $setups]);
		}

	$counts = static fn (int $acct): int => (int) $one('SELECT COUNT(*) FROM m_zqln_done WHERE account_id = ?', [$acct]);
	$check('finished lessons at the end: the family 7 (Bea\'s one finish added), the site 60, the co-op 4; no reader\'s visit wrote any other',
		[$counts($fa), $counts($sa), $counts($ca)] === [7, 60, 4], json_encode([$counts($fa), $counts($sa), $counts($ca)]));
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
	$check('nothing left: no zqln table, module row, project of its kind, account or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqln\\_%'") === 0 && (int) $one("SELECT COUNT(*) FROM modules WHERE id = 'zqln'") === 0
		&& (int) $one("SELECT COUNT(*) FROM projects WHERE kind LIKE 'zqln\\_%'") === 0 && !is_dir($tmp)
		&& ($accounts === [] || (int) $one('SELECT COUNT(*) FROM accounts WHERE id IN (' . implode(',', array_map('intval', $accounts)) . ')') === 0));
	}

if ($open > 0)
	{
	echo '  LE: ' . $open . ' open, waiting on P3-Q1 (a locked lesson\'s comment and file in its other places)' . "\n";
	}

echo 'LE ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
