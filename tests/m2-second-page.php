<?php
declare(strict_types=1);

/**
 * M2 self-test, part 1, section SP (M2 Part 3 step 3g, P3-Q2 A): two general
 * site rules, tried with throwaway modules before Learning uses them, at
 * upload and through the real page functions and services. Check names start
 * with the rule's own code:
 *
 *   SQ  a table's second page (module.json `tables.<t>.second_page`): a page
 *       of the module, of the same row, where the row's comments, tags and
 *       files may also go. Refused at upload: a path that is no page, a page
 *       of another row, the row's own page again, a second page without
 *       `page`, a part placed on a third page; accepted: a second page placing
 *       some of the parts, or none. Drawn: a note shut on its own page (the
 *       parts inside {if n.state = "open"}) shows its files and comments to a
 *       teacher on the second page, and to nobody else; its file is sent to
 *       her and not to a pupil; a comment posted by her is saved, and the
 *       row's address sends her to the second page, a pupil to the row's own
 *       page; tags, which the second page does not place, stay shut to both;
 *       a refused upload draws the second page again for her
 *   LK  a link drawn only for readers its page lets in (module.json
 *       `pages[].link`, `{part link}`). Refused at upload: a link to no page,
 *       to the page itself, a numbered link from a page with no row or to a
 *       page of another row, a link not placed, placed twice, placed with no
 *       `link`, a link with no words; accepted: a link to a page with no
 *       number. Drawn: the note's page links to its Teach page for the
 *       teacher (its words escaped), and draws nothing for the pupil
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "SP <passed> <failed>". The engine draws for one reader a process,
 * so each reader is a child: this file run again with the child's name and a
 * context file. Module ids: zqgq (folders only) and zqgp (on the site).
 * Everything is removed at the end, and anything a crashed run left is
 * removed first.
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
use Bfm\Core\Files\FileStorage;
use Bfm\Core\Files\UploadSource;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Modules\ModuleAdminService;
use Bfm\Core\Modules\ModuleCheck;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Modules\ModuleThing;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;

const SP_MODULE   = 'zqgp';
const SP_PASSWORD = 'Right-pass-m2p3g';
const SP_SAYS     = 'This note on the Teach page <for teachers>';

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'accept', 'tess', 'pia'], true))
	{
	echo "usage: m2-second-page.php [accept|tess|pia <context file>]\n";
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
	echo '  FAIL  SP ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 700) . ')' : '') . "\n";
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

/** Write a module folder: path => text (module.json as an array). */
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

/** A container acting as $user in account $a, with the test's modules folder. */
$as = static function (int $a, int $user, string $mods) use ($services): Container
	{
	$c = $services();
	$c->value('modules.dir', $mods);
	$tenant = $c->get(TenantContext::class);
	$tenant->bind($a);
	$sessions  = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-second-page');
	[$rec, $u] = $sessions->find($new->token);
	$c->get(SessionContext::class)->bind($rec, $u);

	return $c;
	};

/**
 * The test module, as module $id: notes (title, state, the project) taking
 * comments, tags and files. Their own page, note/#, open to everyone in the
 * project, places the three parts only while the note's state is "open" and
 * links to the Teach page; their second page, teach/note/#, open to holders of
 * <id>.teach, places files and comments whatever the state. A memo table and
 * its page, and a page with no number, are there for the refusals.
 *
 * @return array<string, string|array<string,mixed>>
 */
$moduleOf = static function (string $id): array
	{
	return [
		'module.json' => [
			'id' => $id, 'name' => 'Second page test', 'version' => '1.0.0', 'core' => '0.14.0',
			'permissions' => [
				['name' => $id . '.teach', 'scope' => 'project', 'label' => 'Teach', 'description' => 'Open every note whatever its state.'],
				],
			'pages' => [
				['path' => 'notes', 'sheet' => 'notes.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Notes'],
				['path' => 'note/#', 'sheet' => 'note.cbs', 'kind' => 'project', 'permission' => 'project.view', 'title' => 'Note',
					'row' => 'note', 'link' => ['to' => 'teach/note/#', 'says' => SP_SAYS]],
				['path' => 'teach/note/#', 'sheet' => 'teach-note.cbs', 'kind' => 'project', 'permission' => $id . '.teach',
					'title' => 'Note for teachers', 'row' => 'note'],
				['path' => 'teach/memo/#', 'sheet' => 'teach-memo.cbs', 'kind' => 'project', 'permission' => $id . '.teach',
					'title' => 'Memo', 'row' => 'memo'],
				],
			'tables' => [
				'note' => ['shows' => 'title', 'page' => 'note/#', 'second_page' => 'teach/note/#', 'comments' => true, 'tags' => true,
					'files' => true, 'label' => 'Note', 'plural' => 'Notes'],
				],
			],
		'install.cbs' => "{table note\n    title   text 100\n    state   text 10\n    course  project\n}\n\n"
			. "{table memo\n    title   text 100\n    course  project\n}\n",
		'pages/notes.cbs'      => "{page project}<h2>Notes</h2>{/page}\n",
		'pages/note.cbs'       => "{data this\n    from   note\n    where  id = \$at.id\n}\n\n"
			. "{page project}\n<h2>Note {\$at.id}</h2>\n"
			. "{each n in this}<p class=\"title\">{n.title}</p>{if n.state = \"open\"}<div class=\"opened\">{part files}{part tags}{part comments}</div>"
			. "{else}<p class=\"shut\">Shut.</p>{/if}{/each}\n{part link}\n{/page}\n",
		'pages/teach-note.cbs' => "{data this\n    from   note\n    where  id = \$at.id\n}\n\n"
			. "{page project}\n<h2>Note {\$at.id} for teachers</h2>\n"
			. "{each n in this}<p class=\"title\">{n.title}</p>{/each}\n<div class=\"teach\">{part files}{part comments}</div>\n{/page}\n",
		'pages/teach-memo.cbs' => "{page project}<h2>Memo</h2>{/page}\n",
		];
	};

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods']))
		{
		echo 'SP-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owen'], $mods))->accept(SP_MODULE, SP_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts zqgp (a second page, a link)', ($done['id'] ?? '') === SP_MODULE,
				$why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods))->switchOn(SP_MODULE) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';
			require_once $basePath . '/core/pages/module-rows.php';
			require_once $basePath . '/core/pages/items.php';

			$c    = $as($a, (int) $ctx[$mode], $mods);
			$deps = $c->get(Deps::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['project'];
			$S    = (int) $ctx['shut'];
			$O    = (int) $ctx['open'];

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-second-page'];
			$req    = static function (string $method, string $path, array $post = []) use ($app, $server, $P): Request
				{
				return (new Request($method, '/projects/' . $P . '/' . SP_MODULE . '/' . $path, [], $post, ['REQUEST_METHOD' => $method] + $server,
					[], $app))->withRouteParams(['id' => (string) $P, 'module' => SP_MODULE, 'path' => $path]);
				};
			$rowReq = static function (string $method, int $note, string $tail, array $post = []) use ($app, $server, $P): Request
				{
				return (new Request($method, '/projects/' . $P . '/rows/' . SP_MODULE . '/note/' . $note . $tail, [], $post,
					['REQUEST_METHOD' => $method] + $server, [], $app))
					->withRouteParams(['id' => (string) $P, 'module' => SP_MODULE, 'table' => 'note', 'row' => (string) $note]);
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
			$get     = static fn (string $path): array => $hit(static fn (): Response => module_page_project($req('GET', $path), $deps));
			$text    = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' '
				. substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($r['body']))), 0, 500);
			$thread  = static fn (int $note): string => '/projects/' . $P . '/rows/' . SP_MODULE . '/note/' . $note . '/comments';
			$filesAt = static fn (int $note): string => '/projects/' . $P . '/rows/' . SP_MODULE . '/note/' . $note . '/files';
			$teachAt = static fn (int $note): string => '/projects/' . $P . '/' . SP_MODULE . '/teach/note/' . $note;
			$mainAt  = static fn (int $note): string => '/projects/' . $P . '/' . SP_MODULE . '/note/' . $note;
			$link    = static fn (int $note): string => $teachAt($note) . '">' . htmlspecialchars(SP_SAYS, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</a>';
			$things  = $c->get(ModuleThing::class);
			$send    = static function (int $fileId) use ($deps): string
				{
				try
					{
					$f = $deps->files()->download($fileId);

					return is_file($f->path) ? 'sent ' . $f->name : 'sent, but no file at ' . $f->path;
					}
				catch (NotFound)
					{
					return '404';
					}
				catch (\Throwable $e)
					{
					return get_class($e) . ': ' . $e->getMessage();
					}
				};

			if ($mode === 'tess')
				{
				$check('tess: Tess holds Teach in the project', $c->get(Permissions::class)->can(SP_MODULE . '.teach', $P));

				// The files and the comment, put on through the services (the parts' addresses are tried below).
				$files = $deps->files();
				$src   = $ctx['tmp'] . DIRECTORY_SEPARATOR . 'shut.txt';
				file_put_contents($src, "Notes for a shut note.\n");
				$got = $files->addToRow(SP_MODULE . '_note', $S, [UploadSource::local($src, 'shut-notes.txt')]);
				$check('SQ tess: a file goes onto the shut note', ($got[0]['ok'] ?? false) === true && is_int($got[0]['fileId'] ?? null), json_encode($got));
				$fileId = (int) ($got[0]['fileId'] ?? 0);
				$cm     = $files->addComment(SP_MODULE . '_note', $S, 'For teachers only.', []);
				$check('SQ tess: a comment goes onto the shut note', ($cm['commentId'] ?? 0) > 0, json_encode($cm));
				file_put_contents((string) $ctx['out'], $json(['file' => $fileId]));

				// ------------------------------------------------ the row's own page, shut
				$r = $get('note/' . $S);
				$b = $r['body'];
				$check('SQ tess: the shut note\'s own page is shut for her too: no files, tags or comments', $r['status'] === 200
					&& str_contains($b, 'class="shut"') && !str_contains($b, $thread($S)) && !str_contains($b, $filesAt($S))
					&& !str_contains($b, 'shut-notes.txt'), $text($r));
				$check('LK tess: ... and links to the note\'s Teach page, the link\'s words escaped', str_contains($b, $link($S))
					&& substr_count($b, 'class="module-link"') === 1 && !str_contains($b, '<for teachers>'), $text($r) . ' | '
					. substr((string) strstr($b, 'module-link'), 0, 300));

				// ------------------------------------------------ the second page
				$r = $get('teach/note/' . $S);
				$b = $r['body'];
				$check('SQ tess: the Teach page shows the shut note\'s files and comments, posting to the row\'s own addresses', $r['status'] === 200
					&& str_contains($b, $thread($S)) && str_contains($b, $filesAt($S)) && str_contains($b, 'shut-notes.txt')
					&& str_contains($b, 'For teachers only.'), $text($r));
				$check('SQ tess: ... and no tags (the Teach page does not place them)', !str_contains($b, '/note/' . $S . '/tags'), $text($r));

				$check('SQ tess: the shut note\'s files and comments are shown to her (its Teach page places them), its tags not',
					$things->partShown(SP_MODULE . '_note', $S, 'files') && $things->partShown(SP_MODULE . '_note', $S, 'comments')
					&& !$things->partShown(SP_MODULE . '_note', $S, 'tags'));
				$got = $send($fileId);
				$check('SQ tess: the shut note\'s file is sent to her', str_starts_with($got, 'sent ') && str_contains($got, 'shut-notes.txt'), $got);

				// ------------------------------------------------ the row's addresses
				$r = $hit(static fn (): Response => module_row_comment_add($rowReq('POST', $S, '/comments', ['body' => 'Seen by a teacher.']), $deps));
				$check('SQ tess: a comment posted to the shut note\'s own address is saved (303)', $r['status'] === 303, $text($r));
				$r = $hit(static fn (): Response => module_row_go($rowReq('GET', $S, ''), $deps));
				$check('SQ tess: the shut note\'s own address sends her to its Teach page, where its comments show', $r['status'] === 303
					&& $r['location'] === $teachAt($S), $text($r));
				$r = $hit(static fn (): Response => module_row_comments_earlier($rowReq('GET', $S, '/comments'), $deps));
				$check('SQ tess: its comments\' own address lets her through (303 to the thread, not 404)', $r['status'] === 303
					&& str_contains($r['location'], '/rows/' . SP_MODULE . '/note/' . $S . '#comments'), $text($r));
				$r = $hit(static fn (): Response => module_row_files_add($rowReq('POST', $S, '/files'), $deps));
				$check('SQ tess: a post to its files address with no file is not 404: the Teach page comes back with the refusal', $r['status'] !== 404
					&& $r['status'] !== 0 && str_contains($r['body'], 'for teachers</h2>'), $text($r));
				$r = $hit(static fn (): Response => module_row_tags_set($rowReq('POST', $S, '/tags'), $deps));
				$check('SQ tess: its tags set at their own address are 404 (no page places them while it is shut)', $r['status'] === 404, $text($r));

				// ------------------------------------------------ the open note
				$r = $hit(static fn (): Response => module_row_go($rowReq('GET', $O, ''), $deps));
				$check('SQ tess: the open note\'s own address sends her to its own page', $r['status'] === 303 && $r['location'] === $mainAt($O),
					$text($r));
				$r = $get('note/' . $O);
				$check('SQ tess: the open note\'s own page shows its parts, and the link', $r['status'] === 200 && str_contains($r['body'], $thread($O))
					&& str_contains($r['body'], $link($O)), $text($r));
				}
			else
				{
				$fileId = (int) $ctx['file'];

				$r = $get('note/' . $S);
				$b = $r['body'];
				$check('SQ pia: the shut note\'s own page: shut, no parts', $r['status'] === 200 && str_contains($b, 'class="shut"')
					&& !str_contains($b, $thread($S)) && !str_contains($b, 'shut-notes.txt'), $text($r));
				$check('LK pia: ... and no link to the Teach page, nothing drawn for it', !str_contains($b, '/teach/note/')
					&& !str_contains($b, 'module-link') && !str_contains($b, 'Teach page'), $text($r));
				$r = $get('note/' . $O);
				$check('LK pia: the open note\'s page shows its parts and no link', $r['status'] === 200 && str_contains($r['body'], $thread($O))
					&& !str_contains($r['body'], '/teach/note/') && !str_contains($r['body'], 'module-link'), $text($r));
				$r = $get('teach/note/' . $S);
				$check('SQ pia: the Teach page is 403 for her', $r['status'] === 403, $text($r));

				$check('SQ pia: the shut note\'s files, comments and tags are shown to her nowhere',
					!$things->partShown(SP_MODULE . '_note', $S, 'files') && !$things->partShown(SP_MODULE . '_note', $S, 'comments')
					&& !$things->partShown(SP_MODULE . '_note', $S, 'tags'));
				$got = $send($fileId);
				$check('SQ pia: the shut note\'s file is not sent to her (404)', $got === '404', $got);
				$check('SQ pia: ... nor found as hers to see (FileService::held)', !$deps->files()->held($fileId));

				$r = $hit(static fn (): Response => module_row_comment_add($rowReq('POST', $S, '/comments', ['body' => 'Let me in.']), $deps));
				$check('SQ pia: a comment posted to the shut note\'s own address is 404', $r['status'] === 404, $text($r));
				$r = $hit(static fn (): Response => module_row_comments_earlier($rowReq('GET', $S, '/comments'), $deps));
				$check('SQ pia: its comments read at their own address are 404', $r['status'] === 404, $text($r));
				$r = $hit(static fn (): Response => module_row_go($rowReq('GET', $S, ''), $deps));
				$check('SQ pia: the shut note\'s own address sends her to its own page, never the Teach page', $r['status'] === 303
					&& $r['location'] === $mainAt($S), $text($r));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'SP-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-sp-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\ASP-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-second-page.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqg_\\_%'")
		->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
		{
		$pdo->exec("DELETE FROM `{$t}` WHERE module_id IN ('zqgp', 'zqgq')");
		}

	$pdo->exec("DELETE FROM modules WHERE id IN ('zqgp', 'zqgq')");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqgp.%'");
	$pdo->exec("DELETE FROM search_docs WHERE kind LIKE 'zqgp\\_%'");
	};

// ================================================================= upload
/** A change to the base: $json changes module.json, $sheets replaces page files. */
$change = static fn (?\Closure $json, array $sheets = []): \Closure => static function (array $m) use ($json, $sheets): array
	{
	if ($json !== null)
		{
		$m['module.json'] = $json($m['module.json']);
		}

	foreach ($sheets as $path => $text)
		{
		$m[$path] = $text;
		}

	return $m;
	};
/** The note table's $key set to $value; with $bare, the Teach page places no part (it is no longer the second page). */
$table = static fn (string $key, mixed $value, bool $bare = false): \Closure => $change(static function (array $j) use ($key, $value): array
	{
	$j['tables']['note'][$key] = $value;

	return $j;
	}, $bare ? ['pages/teach-note.cbs' => "{page project}<h2>Teach</h2>{/page}\n"] : []);
/** The note page's (n = 1) or the notes page's (n = 0) `link`; null removes it. */
$linkOf = static fn (int $n, ?array $link, array $sheets = []): \Closure => $change(static function (array $j) use ($n, $link): array
	{
	if ($link === null)
		{
		unset($j['pages'][$n]['link']);
		}
	else
		{
		$j['pages'][$n]['link'] = $link;
		}

	return $j;
	}, $sheets);
$noteSheet = static fn (string $tail): string => "{data this\n    from   note\n    where  id = \$at.id\n}\n\n{page project}\n<h2>Note</h2>\n"
	. "{each n in this}{if n.state = \"open\"}{part files}{part tags}{part comments}{/if}{/each}\n" . $tail . "{/page}\n";

// [name, change to the base, how many faults, words the fault list must hold]
$cases = [
	['SQ the base: a second page placing files and comments, a link placed once', $change(null), 0, []],
	['SQ a second page that places none of the parts', $change(null, ['pages/teach-note.cbs' => "{page project}<h2>Teach</h2>{/page}\n"]), 0, []],
	['SQ a second page that places all three', $change(null, ['pages/teach-note.cbs' => "{page project}{part files}{part tags}{part comments}{/page}\n"]),
		0, []],
	['SQ a second page that is no page', $table('second_page', 'teach/notes/#', true), 1, ['says `second_page` `teach/notes/#`, which is not a project page'
		. ' of this module']],
	['SQ a second page of another row', $table('second_page', 'teach/memo/#', true), 1, ['says `second_page` `teach/memo/#`, whose `row` is `memo`']],
	['SQ the row\'s own page again', $table('second_page', 'note/#'), 1, ['names `note/#` as both `page` and `second_page`']],
	['SQ a second page with no number', $table('second_page', 'notes'), 1, ['`second_page` must be the path of another page']],
	['SQ a second page without `page`', $change(static function (array $j): array
		{
		$j['tables']['memo'] = ['shows' => 'title', 'label' => 'Memo', 'plural' => 'Memos', 'second_page' => 'teach/memo/#'];

		return $j;
		}), 1, ['says `second_page` and no `page`']],
	['SQ a part on a third page', $change(null, ['pages/teach-memo.cbs' => "{page project}{part files}{/page}\n"]), 1,
		['places {part files}. It goes only on the row\'s own page']],
	['LK a link to a page with no number', $linkOf(1, ['to' => 'notes', 'says' => 'All notes']), 0, []],
	['LK a link to no page', $linkOf(1, ['to' => 'teach/notes/#', 'says' => 'Teach']), 1, ['links to `teach/notes/#`, which is not a project page'
		. ' of this module']],
	['LK a link to the page itself', $linkOf(1, ['to' => 'note/#', 'says' => 'Here']), 1, ['`link` goes to the page itself']],
	['LK a numbered link from a page with no row', $linkOf(0, ['to' => 'teach/note/#', 'says' => 'Teach'],
		['pages/notes.cbs' => "{page project}<h2>Notes</h2>{part link}{/page}\n"]), 1, ['this page has no `row`']],
	['LK a numbered link to a page of another row', $linkOf(1, ['to' => 'teach/memo/#', 'says' => 'Memo']), 1, ['links to `teach/memo/#`,'
		. ' whose `row` is `memo`']],
	['LK a link with no words', $linkOf(1, ['to' => 'teach/note/#', 'says' => '']), 1, ['`link` must be {"to":']],
	['LK a link with another key', $linkOf(1, ['to' => 'teach/note/#', 'says' => 'Teach', 'class' => 'x']), 1, ['`link` must be {"to":']],
	['LK a link not placed', $change(null, ['pages/note.cbs' => $noteSheet('')]), 1, ['says `link`, and places no {part link}']],
	['LK a link placed twice', $change(null, ['pages/note.cbs' => $noteSheet("{part link}\n{part link}\n")]), 1,
		['places {part link} 2 times; once is the most']],
	['LK {part link} with no `link`', $linkOf(1, null), 1, ['places {part link}, and says no `link`']],
	];

try
	{
	$clear();

	$registry = $c->get(ModuleRegistry::class);
	$options  = $c->get(Platform::class)->tableOptions();
	$n        = 0;

	foreach ($cases as [$name, $make, $count, $words])
		{
		$dir = $tmp . DIRECTORY_SEPARATOR . 'upload' . DIRECTORY_SEPARATOR . 'c' . (++$n) . DIRECTORY_SEPARATOR . 'zqgq';

		try
			{
			$writeModule($dir, $make($moduleOf('zqgq')));
			}
		catch (\Throwable $e)
			{
			$check('upload ' . $n . ': ' . $name . ': the case could be made', false, $e->getMessage());
			continue;
			}

		$out    = ModuleCheck::check($registry, $dir, 'zqgq', [], [], null, $options, [], []);
		$faults = (array) $out['faults'];
		$ok     = count($faults) === $count;

		foreach ($words as $w)
			{
			$ok = $ok && array_filter($faults, static fn (string $f): bool => str_contains($f, $w)) !== [];
			}

		$check(substr($name, 0, 2) . ' upload ' . $n . ': ' . substr($name, 3) . ': ' . $count . ' fault(s)', $ok, implode(' | ', $faults));
		}

	// ============================================================== the site
	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Second page', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(SP_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@sp.local', 'Owen Owner', true);
	$tess = $person('tess@sp.local', 'Tess Teacher', false);
	$pia  = $person('pia@sp.local', 'Pia Pupil', false);

	$P = $ins('INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, NOW())',
		[$a, 'Year 5 notes', '', $owen]);

	foreach ([[$owen, 'lead'], [$tess, 'lead'], [$pia, 'contributor']] as [$u, $role])
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $P, $u, $keys[$role]]);
		}

	foreach (['full', 'lead'] as $role)
		{
		$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], SP_MODULE . '.teach']);
		}

	$writeModule($mods . DIRECTORY_SEPARATOR . SP_MODULE, $moduleOf(SP_MODULE));

	if (!$child('accept', ['account' => $a, 'owen' => $owen, 'mods' => $mods]))
		{
		throw new \RuntimeException('zqgp was not accepted and switched on, so its pages cannot be tried');
		}

	$note = static fn (string $title, string $state): int => $ins('INSERT INTO m_zqgp_note (account_id, title, state, course, added_by_id,'
		. ' created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())', [$a, $title, $state, $P, $tess]);
	$open = $note('Halves', 'open');
	$shut = $note('Thirds', 'shut');

	$ctx = ['account' => $a, 'mods' => $mods, 'tmp' => $tmp, 'owen' => $owen, 'tess' => $tess, 'pia' => $pia, 'project' => $P,
		'open' => $open, 'shut' => $shut];

	$child('tess', $ctx + ['out' => $tmp . DIRECTORY_SEPARATOR . 'file.json']);
	$ids = json_decode((string) @file_get_contents($tmp . DIRECTORY_SEPARATOR . 'file.json'), true);

	if (!is_array($ids) || (int) ($ids['file'] ?? 0) < 1)
		{
		throw new \RuntimeException('the teacher child did not put the file on the shut note: ' . json_encode($ids));
		}

	$child('pia', $ctx + ['file' => (int) $ids['file']]);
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
			bfm_selftest_purge($pdo, $a);
			$pdo->prepare('DELETE FROM accounts WHERE id = ?')->execute([$a]);
			$rmTree($c->get(FileStorage::class)->root() . DIRECTORY_SEPARATOR . $a);
			}
		}
	catch (\Throwable $e)
		{
		$check('cleaned up', false, get_class($e) . ': ' . $e->getMessage());
		}

	$rmTree($tmp);
	$check('nothing left: no zqgp table, module row, stored file or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqg_\\_%'") === 0
		&& (int) $one("SELECT COUNT(*) FROM modules WHERE id IN ('zqgp', 'zqgq')") === 0 && !is_dir($tmp)
		&& (!isset($a) || !is_dir($c->get(FileStorage::class)->root() . DIRECTORY_SEPARATOR . $a)));
	}

echo 'SP ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
