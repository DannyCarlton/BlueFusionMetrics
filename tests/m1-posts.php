<?php
declare(strict_types=1);

/**
 * M1 self-test, section AM (M1 Part 9 step 18d): what a module's form posts,
 * through the real services, routes, page functions and sheet engine, in
 * throwaway accounts, with a module accepted through the Modules page's own
 * service (its tables built by the site).
 *
 *   refusals  every refusal of ModulePages::post(), in its order: the module
 *             off (404); a project the reader cannot see (404); a page
 *             module.json does not name (404); the page's permission (403,
 *             site and project, before anything about the action); _action
 *             or _occurrence malformed (404) or the action not placed on
 *             this page (404); the action's `allow` (403, site and project,
 *             before the row); the page's `row` not seen (404, an add form
 *             on a row page included); a posted placement the page does not
 *             draw (404); a list where one value belongs (400); CSRF refusing
 *             a post without `_csrf` before any route is matched
 *   fields    every control's server check and message (ModuleActions):
 *             text, note, count, number, flag, day, when, choices, project,
 *             item, person, text that is not UTF-8; through real posts, and
 *             the stored values through ModuleActions::check() itself: a
 *             `when` across zones to UTC, only the action's input names
 *             read, `one_of` with a plan handed in (P9-Q11 A: engine 1.2.0
 *             refuses it at upload until Part 11)
 *   redraw    a refused post: 422, the form's message, every field's message,
 *             what was typed (escaped); nothing written
 *   save      (M1 Part 10 step 19b) a passing post: 303 back to the page with
 *             ?done=saved (or same, when nothing changed), the page's
 *             "Saved."; the row as stored (the account the site's, never the
 *             form's; a `when` in UTC); its log line (name, kind <id>_<table>,
 *             thing, project, details: an add's values, a change's from and
 *             to, a note only "changed"); a change that changes nothing writes
 *             nothing; a form the page does not draw now saves nothing (8,
 *             P10-Q1 A); remove: a row with a project to its bin (hidden from
 *             reads), one without removed at once, 303 to `after_remove` with
 *             "Removed."
 *   (25f)     the same posts sent as behaviors.js sends them ("Accept:
 *             application/json"): a refusal 422 {ok: false, messages} in
 *             field order, a save 200 {ok: true, message} with its row and
 *             line, "Nothing had changed.", a 404 still a 404, the remove
 *             confirm page still HTML; the one-press set form's flag button
 *   row page  a change and a set form's current values (a `when` in the
 *             reader's zone: Tokyo for the Owner, Chicago for a member); a
 *             post shows what was posted instead; the remove confirm page,
 *             its Cancel and `_confirm`; a `row` page's GET 404
 *   (19e)     a column named like a credential saved but left out of the
 *             line (`not_shown`, P10-Q11 A); the bin through real pages: a
 *             binned row listed on its project's Bin page under the module's
 *             name, restored (and every 404 and the archived project's
 *             refusal before that), binned again through its confirm page,
 *             deleted for good (a name typed wrong first), each with its
 *             line; a member without the remove permission or settings.manage
 *             sees none listed and is refused both; module lines in the
 *             feeds: a `feed` line in its project's feed and the home feed for
 *             a reader holding its `see`, never for one without it, never a
 *             line without `feed` ("Show everything" too), gone while the
 *             module is off; every line in the Site log; owned rows read
 *             through a real page by their owner, a responsible person, a
 *             holder of "see all" and a stranger, each in a process of their
 *             own, with `rows own` changes (the owner's saved, the others
 *             403 or 404) and an add whose person is the site's; nothing
 *             written by any refusal
 *
 * The engine allows one host a process, and a host is one reader, so this
 * file runs as several processes: this one (setup, the checks that end
 * before the engine is needed, then the Owner's), `accept` (the Modules
 * page's service accepts the module: checking registers the engine's
 * checking host), `member` (a member's, for `allow`, rows of a project they
 * cannot see, the bin and her own rows) and `owned` (one more reader's own
 * rows each: a responsible person, a stranger, "see all"). Run by
 * bin/m1-selftest.php in a process of its own. Prints FAIL lines and, last,
 * "AM <passed> <failed>".
 *
 * Module id: zqpp only. Everything it makes is removed at the end, and
 * anything a crashed run left is removed first.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';
require_once $basePath . '/tests/throwaway-accounts.php';
require_once $basePath . '/core/Template/helpers.php';
require_once $basePath . '/core/pages/module-pages.php';
require_once $basePath . '/core/pages/items.php';
require_once $basePath . '/core/pages/feed.php';

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\CredentialStore;
use Bfm\Core\Auth\CsrfMiddleware;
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
use Bfm\Core\Http\BasePath;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Items\ItemService;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Modules\ModuleActions;
use Bfm\Core\Modules\ModuleAdminService;
use Bfm\Core\Modules\ModuleForms;
use Bfm\Core\Modules\ModulePages;
use Bfm\Core\Modules\ModulePoints;
use Bfm\Core\Modules\ModuleRegistry;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\RoleService;
use Bfm\Core\Projects\MembershipService;
use Bfm\Core\Projects\ProjectService;

const AM_MODULE   = 'zqpp';
const AM_PASSWORD = 'Right-pass-77x';

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'accept', 'member', 'owned'], true))
	{
	echo "usage: m1-posts.php [accept|member|owned <context file>]\n";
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
	echo '  FAIL  AM ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 600) . ')' : '') . "\n";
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

$cfg    = bfm_config();
$appUrl = (string) ($cfg['app']['url'] ?? '');
$base   = BasePath::fromAppUrl($appUrl);

$services = static function () use ($basePath, $cfg): Container
	{
	$c = new Container();
	((require $basePath . '/core/services.php')($cfg))($c);

	return $c;
	};

/** What came back from a page function: its status and body, or the status of what it threw. */
$hit = static function (callable $fn): array
	{
	try
		{
		$r = $fn();

		return ['status' => $r->status, 'body' => $r->body(), 'thrown' => '', 'location' => (string) $r->header('Location')];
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

		return ['status' => $status, 'body' => '', 'thrown' => get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile())
			. ':' . $e->getLine(), 'location' => ''];
		}
	};

/** A request to one of the module's addresses (site page when $project is 0); $json: as behaviors.js sends (step 25f). */
$request = static function (string $method, int $project, string $path, array $post = [], array $query = [], bool $json = false)
	use ($appUrl): Request
	{
	$route = $project > 0 ? ['id' => (string) $project, 'module' => AM_MODULE] : ['module' => AM_MODULE];

	if ($path !== '')
		{
		$route['path'] = $path;
		}

	$url = ($project > 0 ? '/projects/' . $project : '') . '/' . AM_MODULE . ($path === '' ? '' : '/' . $path);

	return (new Request($method, $url, $query, $post, ['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '192.0.2.10',
		'HTTP_USER_AGENT' => 'm1-posts'] + ($json ? ['HTTP_ACCEPT' => 'application/json'] : []), [], $appUrl))->withRouteParams($route);
	};

$get = static function (Deps $deps, int $project, string $path, array $query = []) use ($hit, $request): array
	{
	$req = $request('GET', $project, $path, [], $query);

	return $hit(static fn (): Response => $project > 0 ? module_page_project($req, $deps) : module_page_site($req, $deps));
	};

/** A post of one form: its action, occurrence and fields (f_ and t_ names, or anything else to send). */
$post = static function (Deps $deps, int $project, string $path, string $action, array $fields = [], string $occurrence = '1')
	use ($hit, $request): array
	{
	$req = $request('POST', $project, $path, [ModuleForms::ACTION_FIELD => $action, ModuleForms::OCCURRENCE_FIELD => $occurrence] + $fields);

	return $hit(static fn (): Response => $project > 0 ? module_post_project($req, $deps) : module_post_site($req, $deps));
	};

/** The same post sent in the background (step 25f, P15-Q10 A): "Accept: application/json"; 'json' is the answer decoded. */
$postJson = static function (Deps $deps, int $project, string $path, string $action, array $fields = [], string $occurrence = '1')
	use ($hit, $request): array
	{
	$req = $request('POST', $project, $path, [ModuleForms::ACTION_FIELD => $action, ModuleForms::OCCURRENCE_FIELD => $occurrence] + $fields,
		[], true);
	$out = $hit(static function () use ($project, $req, $deps, &$type): Response
		{
		$r    = $project > 0 ? module_post_project($req, $deps) : module_post_site($req, $deps);
		$type = (string) $r->header('Content-Type');

		return $r;
		});

	return $out + ['type' => $type ?? '', 'json' => json_decode($out['body'], true)];
	};

/** The one <input>, <select> or <textarea> tag sending $name ('' when none). */
$tag = static function (string $html, string $name): string
	{
	return preg_match('~<(?:input|select|textarea)\b[^>]*\sname="' . preg_quote($name, '~') . '"[^>]*>~', $html, $m) === 1 ? $m[0] : '';
	};

/** A message as the page prints it. */
$said = static fn (string $html, string $text): bool => str_contains($html, htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5,
	'UTF-8'));

$fields = static fn (string $html): int => substr_count($html, 'class="field-error"');

/** A request to a module row's address in a project's bin (19d): /projects/{id}/bin/zqpp/{table}/{row}/{restore|purge}. */
$binReq = static function (string $method, int $project, string $table, int $row, string $tail, array $post = []) use ($appUrl): Request
	{
	return (new Request($method, '/projects/' . $project . '/bin/' . AM_MODULE . '/' . $table . '/' . $row . '/' . $tail, [], $post,
		['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm1-posts'], [], $appUrl))
		->withRouteParams(['id' => (string) $project, 'module' => AM_MODULE, 'table' => $table, 'row' => (string) $row]);
	};

/** A project's Bin page, as its route draws it. */
$binPage = static function (Deps $deps, int $project, array $query = []) use ($hit, $appUrl): array
	{
	$req = (new Request('GET', '/projects/' . $project . '/bin', $query, [], ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '192.0.2.10',
		'HTTP_USER_AGENT' => 'm1-posts'], [], $appUrl))->withRouteParams(['id' => (string) $project]);

	return $hit(static fn (): Response => items_bin_page($req, $deps, $project, null));
	};

/** The actions of a feed's (or the Site log's) lines, in order. */
$feedActs = static fn (array $page): array => array_column($page['lines'], 'action');

// =========================================================== the children
if ($mode !== 'main')
	{
	$ctx = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods']))
		{
		echo 'AM-' . $mode . " 0 1\n";
		exit(1);
		}

	$as = static function (int $user) use ($services, $ctx): Container
		{
		$c = $services();
		$c->value('modules.dir', (string) $ctx['mods']);
		$tenant = $c->get(TenantContext::class);
		$tenant->bind((int) $ctx['account']);
		$sessions = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
		$new      = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm1-posts');
		[$rec, $u] = $sessions->find($new->token);
		$c->get(SessionContext::class)->bind($rec, $u);

		return $c;
		};

	/**
	 * Owned rows (19e): what one reader sees of the `entry` table (owned, its
	 * "see all" a site permission) through the real entries page and row
	 * pages, and what their `rows own` changes and their add come to.
	 * $o: who, why, words (every entry text to look for), see (those listed),
	 * rows ([id, GET status, why]), posts ([id, words, status, why]),
	 * add ({words, person}: a person sent with the form, which the site must
	 * ignore). The engine caches the entries set for the request, so the
	 * list is read once, first; the parent checks what was written.
	 */
	$ownedChecks = static function (Deps $deps, array $o) use ($check, $get, $post): void
		{
		$who = (string) $o['who'];
		$r   = $get($deps, 0, 'entries');
		$b   = $r['body'];
		$check($who . ': the entries page opens (zqpp.see)', $r['status'] === 200, $r['thrown']);

		$seen = array_values(array_filter((array) $o['words'], static fn (string $w): bool => str_contains($b, '<li>' . $w . '</li>')));
		$want = array_values((array) $o['see']);
		sort($seen);
		sort($want);
		$check($who . ': the page lists exactly ' . $o['why'], $seen === $want, json_encode($seen));

		foreach ((array) ($o['rows'] ?? []) as [$id, $status, $why])
			{
			$r = $get($deps, 0, 'entry/' . $id);
			$check($who . ': an entry\'s own page is ' . $status . ' (' . $why . ')', $r['status'] === $status, $r['thrown'] . ' ' . $r['status']);
			}

		foreach ((array) ($o['posts'] ?? []) as [$id, $words, $status, $why])
			{
			$r  = $post($deps, 0, 'entry/' . $id, 'edit_entry', ['f_words' => $words]);
			$ok = $r['status'] === $status && ($status !== 303 || $r['location'] === '/zqpp/entry/' . $id . '?done=saved');
			$check($who . ': a change to an entry (`rows own`) is ' . $status . ' (' . $why . ')', $ok, $r['thrown'] . ' ' . $r['status'] . ' '
				. $r['location']);
			}

		if (isset($o['add']))
			{
			$person = (string) $o['add']['person'];
			$r      = $post($deps, 0, 'entries', 'add_entry', ['f_words' => (string) $o['add']['words'], 'f_person_id' => $person,
				'person_id' => $person]);
			$check($who . ': an add to the owned table, another person sent with it: 303 back to the page', $r['status'] === 303
				&& $r['location'] === '/zqpp/entries?done=saved', $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location']);
			}
		};

	try
		{
		if ($mode === 'accept')
			{
			$admin = static fn (Container $c): ModuleAdminService => new ModuleAdminService(
				$c->get(ModuleRegistry::class), static fn (): \PDO => $c->get(\PDO::class), $c->get(TenantContext::class),
				$c->get(Permissions::class), $c->get(PermissionEngine::class), $c->get(SessionContext::class), $c->get(LoginThrottle::class),
				$c->get(CredentialStore::class), $c->get(ActivityLog::class), $c->get(Logger::class), $c->get(Platform::class), $basePath,
				bfm_core_version(), static fn (): int => (int) $ctx['account'], null);

			$done = $admin($as((int) $ctx['owner']))->accept(AM_MODULE, AM_PASSWORD, '192.0.2.10');
			$check('accept: the Modules page\'s service accepts the module and builds its four tables', ($done['id'] ?? '') === AM_MODULE,
				json_encode($done));
			$check('accept: ... and switches it on', $admin($as((int) $ctx['owner']))->switchOn(AM_MODULE) === true);
			}
		elseif ($mode === 'owned')
			{
			// Pia (responsible for Mel), Stu (a stranger), Sam ("see all").
			$deps = $as((int) $ctx['user'])->get(Deps::class);
			$ownedChecks($deps, (array) $ctx['owned']);

			if (isset($ctx['feed']))
				{
				$f = $feedActs($deps->feed()->project((int) $ctx['feed']));
				$check((string) $ctx['owned']['who'] . ': P1\'s feed shows her core\'s work there (item.created), not the module\'s feed line,'
					. ' whose `see` (zqpp.board.see) she lacks there', in_array('item.created', $f, true) && !in_array('zqpp.note.added', $f, true),
					json_encode($f));
				}
			}
		else
			{
			// Mel: zqpp.see and zqpp.note.edit, not zqpp.note.add nor zqpp.note.drop;
			// in P1 zqpp.board.see, not zqpp.task.add; not in P2. No zone of
			// her own, so the account's (America/Chicago).
			$M    = $as((int) $ctx['mel']);
			$deps = $M->get(Deps::class);
			$p1   = (int) $ctx['p1'];
			$rowA = (int) $ctx['rowA'];
			$rowB = (int) $ctx['rowB'];
			$good = ['f_title' => 'Fine', 'f_opens' => '', 't_opens' => ''];

			$r = $get($deps, 0, 'notes');
			$check('the page opens for her (zqpp.see)', $r['status'] === 200, $r['thrown']);
			$r = $post($deps, 0, 'notes', 'add_note', $good);
			$check('`allow` (site): add_note without zqpp.note.add is 403', $r['status'] === 403, $r['thrown'] . ' ' . $r['status']);

			$r = $get($deps, $p1, 'board');
			$check('the project page opens for her (zqpp.board.see in P1)', $r['status'] === 200, $r['thrown']);
			$r = $post($deps, $p1, 'board', 'add_task', ['f_who' => (string) $ctx['mel']]);
			$check('`allow` (project): add_task without zqpp.task.add in P1 is 403', $r['status'] === 403, $r['thrown'] . ' ' . $r['status']);

			$r = $get($deps, 0, 'note/' . $rowB);
			$check('a `row` page: GET of a row whose project she cannot see is 404', $r['status'] === 404, $r['thrown'] . ' ' . $r['status']);
			$r = $get($deps, 0, 'note/' . $rowA);
			$b = $r['body'];
			$check('a `row` page: GET of a row she may see is 200', $r['status'] === 200, $r['thrown']);
			$check('current values: the `when` in her zone, America/Chicago (2026-11-02 00:30 UTC is 18:30 the day before, CST)',
				str_contains($tag($b, 'f_opens'), 'value="2026-11-01"') && str_contains($tag($b, 't_opens'), 'value="18:30"')
				&& str_contains($b, 'The time is in America/Chicago.'), $tag($b, 'f_opens') . ' ' . $tag($b, 't_opens'));

			$r = $post($deps, 0, 'note/' . $rowB, 'mark_note', [], '2');
			$check('the row: a set form posted for a row she cannot see is 404', $r['status'] === 404, $r['thrown'] . ' ' . $r['status']);
			$r = $post($deps, 0, 'note/' . $rowB, 'add_topic', ['f_name' => 'T'], '4');
			$check('the row: an add form on that row\'s page is 404 too (the page could not be drawn without it)', $r['status'] === 404,
				$r['thrown'] . ' ' . $r['status']);
			$r = $post($deps, 0, 'note/' . $rowA, 'mark_note', ['f_done' => '1'], '2');
			$check('the row: the same set form for a row she may see passes; ticked already, so 303 with ?done=same (nothing written)',
				$r['status'] === 303 && $r['location'] === '/zqpp/note/' . $rowA . '?done=same', $r['thrown'] . ' ' . $r['status'] . ' '
				. $r['location']);

			$r1 = $post($deps, 0, 'note/' . $rowB, 'drop_note', [], '3');
			$r2 = $post($deps, 0, 'note/999999999', 'drop_note', [], '3');
			$check('order: without the remove action\'s `allow`, 403 whether or not the row is one she may see (says nothing about the row)',
				$r1['status'] === 403 && $r2['status'] === 403, $r1['thrown'] . ' | ' . $r2['thrown']);

			// 19e: the feed and the bin as she sees them in P1.
			$f = $feedActs($deps->feed()->project($p1));
			$check('feed: the module\'s feed line in P1 reaches her (she holds its `see`, zqpp.board.see, there)',
				in_array('zqpp.note.added', $f, true), json_encode($f));
			$check('bin: she could restore no module row in P1 (no zqpp.note.drop), so none is listed for her',
				$deps->moduleBin()->list($p1) === []);
			$r = $binPage($deps, $p1);
			$check('bin: ... and P1\'s Bin page opens without it', $r['status'] === 200 && !str_contains($r['body'], 'Binned in P1'),
				$r['thrown']);
			$rowD = (int) $ctx['rowD'];
			$r    = $hit(static fn (): Response => module_row_restore($binReq('POST', $p1, 'note', $rowD, 'restore'), $deps));
			$check('bin: her restore of that row is 403 (none of its table\'s remove permissions)', $r['status'] === 403,
				$r['thrown'] . ' ' . $r['status']);
			$r1 = $hit(static fn (): Response => module_row_purge_form($binReq('GET', $p1, 'note', $rowD, 'purge'), $deps));
			$r2 = $hit(static fn (): Response => module_row_purge($binReq('POST', $p1, 'note', $rowD, 'purge',
				['confirm_title' => 'Binned in P1']), $deps));
			$check('bin: "Delete for good", its page and its post, is 403 without settings.manage', $r1['status'] === 403
				&& $r2['status'] === 403, $r1['thrown'] . ' | ' . $r2['thrown']);

			// 19e: her own rows.
			$ownedChecks($deps, (array) $ctx['owned']);
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'AM-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-am-' . bin2hex(random_bytes(4));
$mods = $tmp . DIRECTORY_SEPARATOR . 'modules';
mkdir($mods . DIRECTORY_SEPARATOR . AM_MODULE . DIRECTORY_SEPARATOR . 'pages', 0775, true);

/** Run this file again as a child: its checks are counted here. */
$child = static function (string $which, array $context) use ($tmp, $json, $check, &$pass, &$fail): bool
	{
	$file = $tmp . DIRECTORY_SEPARATOR . 'context-' . $which . '.json';
	file_put_contents($file, $json($context));

	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg(__FILE__) . ' ' . $which . ' ' . escapeshellarg($file) . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\AAM-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m1-posts.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

$boot = $services();
$pdo  = $boot->get(\PDO::class);

$clear = static function (\PDO $pdo): void
	{
	foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqpp\\_%'")
		->fetchAll(\PDO::FETCH_COLUMN) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec("DELETE FROM migrations WHERE module_id = 'zqpp'");
	$pdo->exec("DELETE FROM module_cursors WHERE module_id = 'zqpp'");
	$pdo->exec("DELETE FROM account_modules WHERE module_id = 'zqpp'");
	$pdo->exec("DELETE FROM modules WHERE id = 'zqpp'");
	$pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'zqpp%'");
	$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE 'zqpp.%'");
	};

$count = static function (string $sql, array $params = []) use ($pdo): int
	{
	$s = $pdo->prepare($sql);
	$s->execute($params);

	return (int) $s->fetchColumn();
	};

$accountIds = [];

try
	{
	$clear($pdo);

	$newAccount = static function (string $name) use ($pdo, &$accountIds): int
		{
		$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
			->execute(['n' => $name, 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);

		return $accountIds[] = (int) $pdo->lastInsertId();
		};

	$accountId = $newAccount('M1 Posts & Co');
	$otherId   = $newAccount('m1-posts-other');
	$keys      = bfm_selftest_seed($pdo, $accountId);
	bfm_selftest_seed($pdo, $otherId);

	$addUser = static function (string $login, string $name, bool $owner) use ($pdo, $accountId, $keys): int
		{
		$pdo->prepare(
			'INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())'
		)->execute(['a' => $accountId, 'l' => $login, 'd' => $name, 'h' => PasswordHasher::hash(AM_PASSWORD),
			'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $accountId, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};

	// Olive reads in Tokyo (UTC+9, no summer time); the others in the
	// account's zone, America/Chicago.
	$owner = $addUser('owner@am.local', 'Olive Owner', true);
	$mel   = $addUser('mel@am.local', 'Mel Member', false);
	$pia   = $addUser('pia@am.local', 'Pia Plain', false);
	$ole   = $addUser('ole@am.local', 'Ole Outside', false);
	// 19e, for owned rows: Sam holds the entry table's "see all"; Stu is a
	// stranger to everyone's entries but his own. Neither is in a project.
	$sam   = $addUser('sam@am.local', 'Sam Seeall', false);
	$stu   = $addUser('stu@am.local', 'Stu Stranger', false);
	$pdo->prepare('UPDATE users SET timezone = :z WHERE id = :u')->execute(['z' => 'Asia/Tokyo', 'u' => $owner]);

	/** One request: a fresh container, the account bound, $user logged in. */
	$as = static function (int $user) use ($services, $mods, $accountId): Container
		{
		$c = $services();
		$c->value('modules.dir', $mods);
		$tenant = $c->get(TenantContext::class);
		$tenant->bind($accountId);
		$sessions = new SessionStore($c->get(\PDO::class), $tenant, AuthConfig::fromConfig([]));
		$new      = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm1-posts');
		[$rec, $u] = $sessions->find($new->token);
		$c->get(SessionContext::class)->bind($rec, $u);

		return $c;
		};

	// ------------------------------------------------------- the module
	$dir = $mods . DIRECTORY_SEPARATOR . AM_MODULE;
	file_put_contents($dir . '/module.json', $json([
		'id' => AM_MODULE, 'name' => 'Module ZQPP', 'version' => '1.0.0', 'core' => '0.14.0',
		'permissions' => [
			['name' => 'zqpp.see', 'scope' => 'site', 'label' => 'See notes', 'description' => 'See the notes pages.'],
			['name' => 'zqpp.note.add', 'scope' => 'site', 'label' => 'Add notes', 'description' => 'Add notes.'],
			['name' => 'zqpp.note.edit', 'scope' => 'site', 'label' => 'Edit notes', 'description' => 'Change notes and add topics.'],
			['name' => 'zqpp.note.drop', 'scope' => 'site', 'label' => 'Remove notes', 'description' => 'Remove notes.'],
			['name' => 'zqpp.board.see', 'scope' => 'project', 'label' => 'See the board', 'description' => 'See the board.'],
			['name' => 'zqpp.task.add', 'scope' => 'project', 'label' => 'Add tasks', 'description' => 'Add tasks to the board.'],
			['name' => 'zqpp.entry.all', 'scope' => 'site', 'label' => 'See every entry', 'description' => 'See everyone\'s entries.'],
			],
		'pages' => [
			['path' => 'notes', 'sheet' => 'notes.cbs', 'kind' => 'site', 'permission' => 'zqpp.see', 'title' => 'Notes'],
			['path' => 'other', 'sheet' => 'other.cbs', 'kind' => 'site', 'permission' => 'zqpp.see', 'title' => 'Other'],
			['path' => 'note/#', 'sheet' => 'note.cbs', 'kind' => 'site', 'permission' => 'zqpp.see', 'title' => 'A note', 'row' => 'note',
				'after_remove' => 'notes'],
			['path' => 'board', 'sheet' => 'board.cbs', 'kind' => 'project', 'permission' => 'zqpp.board.see', 'title' => 'Board'],
			['path' => 'entries', 'sheet' => 'entries.cbs', 'kind' => 'site', 'permission' => 'zqpp.see', 'title' => 'Entries'],
			['path' => 'entry/#', 'sheet' => 'entry.cbs', 'kind' => 'site', 'permission' => 'zqpp.see', 'title' => 'An entry', 'row' => 'entry'],
			],
		// Part 10 step 19a: every action names a log line (P10-Q3 A). 19e: two
		// are feed lines, one held to the module's own project permission,
		// one to core's.
		'log' => [
			['name' => 'zqpp.note.added', 'says' => 'added the note {thing}', 'feed' => true, 'see' => 'zqpp.board.see'],
			['name' => 'zqpp.note.changed', 'says' => 'changed the note {thing}', 'feed' => true, 'see' => 'project.view'],
			['name' => 'zqpp.note.marked', 'says' => 'marked the note {thing}'],
			['name' => 'zqpp.note.removed', 'says' => 'removed the note {thing}'],
			['name' => 'zqpp.topic.added', 'says' => 'added the topic {thing}'],
			['name' => 'zqpp.task.added', 'says' => 'added a task'],
			['name' => 'zqpp.entry.added', 'says' => 'wrote an entry'],
			['name' => 'zqpp.entry.changed', 'says' => 'changed an entry'],
			],
		'tables' => [
			'note'  => ['shows' => 'title', 'fields' => [
				'title' => ['label' => 'Title & name', 'help' => 'A few words.'],
				'body'  => ['label' => 'Body'],
				'size'  => ['label' => 'Size'],
				'score' => ['label' => 'Score'],
				'done'  => ['label' => 'Done'],
				'due'   => ['label' => 'Due'],
				'opens' => ['label' => 'Opens'],
				'mood'  => ['label' => 'Mood'],
				'proj'  => ['label' => 'Project'],
				]],
			'task'  => ['fields' => ['about' => ['label' => 'About'], 'who' => ['label' => 'Who'], 'memo' => ['label' => 'Memo']]],
			'topic' => ['shows' => 'name', 'fields' => ['name' => ['label' => 'Name'], 'passage' => ['label' => 'Passage']]],
			'entry' => ['shows' => 'words', 'see_all' => 'zqpp.entry.all', 'label' => 'Entry', 'plural' => 'Entries', 'fields' => ['words' => ['label' => 'Words']]],
			],
		]));
	file_put_contents($dir . '/install.cbs', "{table note\n    title  text 100\n    body   note\n    size   count\n    score  number\n"
		. "    done   flag\n    due    day\n    opens  when\n    mood   text 20\n    proj   project\n}\n\n"
		. "{table task\n    about  item\n    who    person\n    memo   text 40\n}\n\n"
		. "{table topic\n    name   text 60\n    passage text 40\n}\n\n"
		. "{table entry\n    owned\n    words  text 60\n}\n");
	file_put_contents($dir . '/actions.cbs', "{action add_note\n    kind    add\n    table   note\n"
		. "    fields  title, body, size, score, done, due, opens, mood, proj\n    allow   zqpp.note.add\n    log     zqpp.note.added\n}\n\n"
		. "{action edit_note\n    kind    change\n    table   note\n    fields  title, score, opens, proj\n    allow   zqpp.note.edit\n"
		. "    rows    any\n    log     zqpp.note.changed\n}\n\n"
		. "{action mark_note kind set table note fields done allow zqpp.note.edit rows any log zqpp.note.marked}\n\n"
		. "{action drop_note kind remove table note allow zqpp.note.drop rows any log zqpp.note.removed}\n\n"
		. "{action add_topic kind add table topic fields name, passage allow zqpp.note.edit log zqpp.topic.added}\n\n"
		. "{action add_entry kind add table entry fields words allow zqpp.see log zqpp.entry.added}\n\n"
		. "{action edit_entry kind change table entry fields words allow zqpp.see rows own log zqpp.entry.changed}\n\n"
		. "{action add_task\n    kind    add\n    table   task\n    fields  about, who, memo\n    allow   zqpp.task.add\n    log     zqpp.task.added\n}\n\n"
		. "{field note.title\n    required\n    length  2 80\n}\n\n"
		. "{field note.size between 1 10}\n\n"
		. "{field note.score between 0 50}\n\n"
		. "{field note.mood choices \"good\" \"not bad\"}\n\n"
		. "{field task.who required}\n\n"
		. "{field topic.name required}\n\n"
		. "{field entry.words\n    required\n    length  2 60\n}\n");
	file_put_contents($dir . '/pages/notes.cbs', "{page site}<article class=\"zqpp-notes\"><h1>Notes</h1>{part form add_note}</article>{/page}\n");
	file_put_contents($dir . '/pages/other.cbs', "{page site}<article class=\"zqpp-other\"><h1>Other</h1></article>{/page}\n");
	file_put_contents($dir . '/pages/note.cbs', "{page site}<article class=\"zqpp-note\"><h1>Note {\$at.id}</h1>{part form edit_note}"
		. "{part form mark_note}{part form drop_note}{part form add_topic}</article>{/page}\n");
	file_put_contents($dir . '/pages/board.cbs', "{page project}<article class=\"zqpp-board\"><h2>Board</h2>{part form add_task}</article>"
		. "{/page}\n");
	file_put_contents($dir . '/pages/entries.cbs', "{data entries\n    from   entry\n    order  words\n    load   request\n}\n\n"
		. "{page site}<article class=\"zqpp-entries\"><h1>Entries</h1><ul>{each e in entries}<li>{e.words}</li>{/each}</ul>"
		. "{part form add_entry}</article>{/page}\n");
	file_put_contents($dir . '/pages/entry.cbs', "{page site}<article class=\"zqpp-entry\"><h1>Entry {\$at.id}</h1>{part form edit_entry}"
		. "</article>{/page}\n");

	$ctx = ['account' => $accountId, 'owner' => $owner, 'mods' => $mods];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('the module was not accepted, so nothing else can be checked');
		}

	$check('setup: the module is drawn for the account', in_array(AM_MODULE, array_column($as($owner)->get('modules.drawn'), 'id'), true));

	// ---------------------------------------------------- people and rows
	// Module project permissions reach nobody until a role is given them
	// (Lead and Full were filled from core's list when the account began),
	// so the Owner's Lead role and the Full limit are given them here, as
	// the role editor would.
	$roleOf = static fn (string $key): int => $count('SELECT id FROM roles WHERE account_id = :a AND role_key = :k',
		['a' => $accountId, 'k' => $key]);
	$grant  = $pdo->prepare('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (:a, :r, :p)');

	foreach (['lead', 'full'] as $key)
		{
		foreach (['zqpp.board.see', 'zqpp.task.add'] as $p)
			{
			$grant->execute(['a' => $accountId, 'r' => $roleOf($key), 'p' => $p]);
			}
		}

	$O     = $as($owner);
	$roles = $O->get(RoleService::class);
	$roles->giveSiteRole($mel, $roles->createRole('site', 'Note keepers', null, ['zqpp.see', 'zqpp.note.edit']));
	$readers = $roles->createRole('site', 'Entry readers', null, ['zqpp.see']);
	$roles->giveSiteRole($pia, $readers);
	$roles->giveSiteRole($stu, $readers);
	$roles->giveSiteRole($sam, $roles->createRole('site', 'Entry keepers', null, ['zqpp.see', 'zqpp.entry.all']));
	// Pia is responsible for Mel (as a parent for a child).
	$pdo->prepare('INSERT INTO user_links (account_id, user_id, for_user_id, created_at) VALUES (:a, :p, :c, NOW())')
		->execute(['a' => $accountId, 'p' => $pia, 'c' => $mel]);

	$s = $pdo->prepare('SELECT permission FROM role_permissions WHERE account_id = :a AND role_id = :r');
	$s->execute(['a' => $accountId, 'r' => $keys['contributor']]);
	$board = $roles->createRole('project', 'Board readers', null, array_merge($s->fetchAll(\PDO::FETCH_COLUMN), ['zqpp.board.see']));

	$levels = [['name' => 'Unit', 'plural' => 'Units'], ['name' => 'Lesson', 'plural' => 'Lessons']];
	$p1     = $O->get(ProjectService::class)->create(['name' => 'P1 & Co', 'levels' => $levels], null);
	$p2     = $O->get(ProjectService::class)->create(['name' => 'P2', 'levels' => $levels], null);
	$p3     = $O->get(ProjectService::class)->create(['name' => 'P3 archived', 'levels' => $levels], null);
	$O->get(MembershipService::class)->add($p1, $mel, $board);
	$O->get(MembershipService::class)->add($p1, $pia, $keys['contributor']);
	$item1 = $O->get(ItemService::class)->create($p1, null, ['title' => 'Essay <one>'], [])[0];
	$item2 = $O->get(ItemService::class)->create($p2, null, ['title' => 'Elsewhere'], [])[0];
	$as($owner)->get(ProjectService::class)->archive($p3);

	$note = $pdo->prepare('INSERT INTO m_zqpp_note (account_id, title, body, size, score, done, due, opens, mood, proj, created_at, updated_at)'
		. ' VALUES (:a, :t, NULL, 3, :s, :d, :due, :o, :m, :p, UTC_TIMESTAMP(), UTC_TIMESTAMP())');
	$note->execute(['a' => $accountId, 't' => 'Essay <one>', 's' => '2.5000', 'd' => 1, 'due' => '2026-11-02', 'o' => '2026-11-02 00:30:00',
		'm' => 'good', 'p' => $p1]);
	$rowA = (int) $pdo->lastInsertId();
	$note->execute(['a' => $accountId, 't' => 'Hidden', 's' => '1.0000', 'd' => 0, 'due' => null, 'o' => null, 'm' => null, 'p' => $p2]);
	$rowB = (int) $pdo->lastInsertId();
	$note->execute(['a' => $otherId, 't' => 'Theirs', 's' => '1.0000', 'd' => 0, 'due' => null, 'o' => null, 'm' => null, 'p' => null]);
	$rowX = (int) $pdo->lastInsertId();
	$note->execute(['a' => $accountId, 't' => 'Loose', 's' => '1.0000', 'd' => 0, 'due' => null, 'o' => null, 'm' => null, 'p' => null]);
	$rowC = (int) $pdo->lastInsertId();

	// 19e: D waits in P1's bin (Olive put it there); E is binned and deleted
	// for good through the pages; F is in the bin of the archived P3.
	$note->execute(['a' => $accountId, 't' => 'Binned in P1', 's' => '1.0000', 'd' => 0, 'due' => null, 'o' => null, 'm' => null, 'p' => $p1]);
	$rowD = (int) $pdo->lastInsertId();
	$note->execute(['a' => $accountId, 't' => 'Spare note', 's' => '1.0000', 'd' => 0, 'due' => null, 'o' => null, 'm' => null, 'p' => $p1]);
	$rowE = (int) $pdo->lastInsertId();
	$note->execute(['a' => $accountId, 't' => 'Binned in P3', 's' => '1.0000', 'd' => 0, 'due' => null, 'o' => null, 'm' => null, 'p' => $p3]);
	$rowF = (int) $pdo->lastInsertId();
	$pdo->prepare('UPDATE m_zqpp_note SET deleted_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR, deleted_by_id = :u WHERE id IN (:d, :f)')
		->execute(['u' => $owner, 'd' => $rowD, 'f' => $rowF]);

	// 19e: entries, one each; one in the other account.
	$entryIn = $pdo->prepare('INSERT INTO m_zqpp_entry (account_id, person_id, words, created_at, updated_at)'
		. ' VALUES (:a, :p, :w, UTC_TIMESTAMP(), UTC_TIMESTAMP())');
	$entry = static function (int $account, int $person, string $words) use ($entryIn, $pdo): int
		{
		$entryIn->execute(['a' => $account, 'p' => $person, 'w' => $words]);

		return (int) $pdo->lastInsertId();
		};
	$entMel   = $entry($accountId, $mel, 'Words of Mel');
	$entPia   = $entry($accountId, $pia, 'Words of Pia');
	$entStu   = $entry($accountId, $stu, 'Words of Stu');
	$entSam   = $entry($accountId, $sam, 'Words of Sam');
	$entOther = $entry($otherId, $owner, 'Words elsewhere');

	$topic = $pdo->prepare('INSERT INTO m_zqpp_topic (account_id, name, created_at, updated_at) VALUES (:a, :n, UTC_TIMESTAMP(), UTC_TIMESTAMP())');
	$topic->execute(['a' => $accountId, 'n' => 'Topic A']);
	$topicA = (int) $pdo->lastInsertId();
	$topic->execute(['a' => $otherId, 'n' => 'Topic X']);
	$topicX = (int) $pdo->lastInsertId();

	$rows   = static fn (): string => $count('SELECT COUNT(*) FROM m_zqpp_note') . '/' . $count('SELECT COUNT(*) FROM m_zqpp_task') . '/'
		. $count('SELECT COUNT(*) FROM m_zqpp_topic');
	$logged = static fn (): int => $count('SELECT COUNT(*) FROM activity_log WHERE account_id = :a', ['a' => $accountId]);

	/** The account's log lines after $after, oldest first, as stored. */
	$linesAfter = static function (int $after) use ($pdo, $accountId): array
		{
		$s = $pdo->prepare('SELECT actor_user_id, for_user_id, action, target_type, target_id, target_name, project_id, details'
			. ' FROM activity_log WHERE account_id = :a AND id > :i ORDER BY id');
		$s->execute(['a' => $accountId, 'i' => $after]);
		$out = [];

		foreach ($s->fetchAll(\PDO::FETCH_ASSOC) as $l)
			{
			$out[] = ['actor' => (int) $l['actor_user_id'], 'for' => $l['for_user_id'], 'action' => $l['action'], 'type' => $l['target_type'],
				'id' => (int) $l['target_id'], 'name' => $l['target_name'], 'project' => $l['project_id'] === null ? null : (int) $l['project_id'],
				'details' => $l['details'] === null ? null : json_decode((string) $l['details'], true)];
			}

		return $out;
		};
	$lastLog = static fn (): int => $count('SELECT COALESCE(MAX(id), 0) FROM activity_log WHERE account_id = :a', ['a' => $accountId]);

	/** One note row, as stored. */
	$noteRow = static function (int $id) use ($pdo): ?array
		{
		$s = $pdo->prepare('SELECT * FROM m_zqpp_note WHERE id = :i');
		$s->execute(['i' => $id]);
		$row = $s->fetch(\PDO::FETCH_ASSOC);

		return is_array($row) ? $row : null;
		};

	$addGood = ['f_title' => 'Hi "<there>"', 'f_body' => "Line one\r\nLine two  ", 'f_size' => '3', 'f_score' => '002.500', 'f_done' => '1',
		'f_due' => '2026-11-02', 'f_opens' => '2026-11-02', 't_opens' => '09:30', 'f_mood' => 'not bad', 'f_proj' => (string) $p1];

	// ================================ refusals that end before the engine
	// Each in a request of its own; none reaches ModulePoints::placed(), so
	// none takes the engine this process keeps for the Owner's request below.
	$dep = static fn (int $user): Deps => $as($user)->get(Deps::class);

	$pdo->prepare('UPDATE account_modules SET off_at = UTC_TIMESTAMP() WHERE account_id = :a AND module_id = :m')
		->execute(['a' => $accountId, 'm' => AM_MODULE]);
	$r1 = $post($dep($owner), 0, 'notes', 'add_note', $addGood);
	$r2 = $post($dep($owner), $p1, 'board', 'add_task');
	$check('1. module off: a post to its site or project page is 404', $r1['status'] === 404 && $r2['status'] === 404,
		$r1['thrown'] . ' | ' . $r2['thrown']);
	$pdo->prepare('UPDATE account_modules SET off_at = NULL WHERE account_id = :a AND module_id = :m')
		->execute(['a' => $accountId, 'm' => AM_MODULE]);

	$r1 = $post($dep($ole), $p1, 'board', 'add_task');
	$r2 = $post($dep($mel), $p2, 'board', 'add_task');
	$check('1. a project the reader cannot see: 404 (not a member; another project of the same account)', $r1['status'] === 404
		&& $r2['status'] === 404, $r1['thrown'] . ' | ' . $r2['thrown']);

	$r1 = $post($dep($owner), 0, 'nope', 'add_note');
	$r2 = $post($dep($owner), 0, 'note', 'edit_note');
	$r3 = $post($dep($owner), $p1, 'notes', 'add_note');
	$r4 = $post($dep($owner), 0, 'board', 'add_task');
	$r5 = $post($dep($owner), 0, 'note/040', 'edit_note');
	$check('1. a page module.json does not name: 404 (a word, a row page without its number, a site page as a project page and back,'
		. ' a leading zero)', $r1['status'] === 404 && $r2['status'] === 404 && $r3['status'] === 404 && $r4['status'] === 404
		&& $r5['status'] === 404, implode(' | ', array_column([$r1, $r2, $r3, $r4, $r5], 'thrown')));

	$r1 = $post($dep($ole), 0, 'notes', 'add_note', $addGood);
	$r2 = $post($dep($pia), $p1, 'board', 'add_task');
	$check('2. without the page\'s permission: 403 (site; project, where she is a member without zqpp.board.see)',
		$r1['status'] === 403 && $r2['status'] === 403, $r1['thrown'] . ' | ' . $r2['thrown']);
	$r1 = $post($dep($ole), 0, 'notes', 'Add-Note!', [], 'x');
	$check('order: the page\'s permission comes before the action: a malformed _action is still 403 for her', $r1['status'] === 403,
		$r1['thrown']);

	$bad = [];

	foreach (['', 'Add_note', 'add-note', '1add', 'add note', '_add', str_repeat('a', 30) . ' '] as $a)
		{
		$r = $post($dep($owner), 0, 'notes', $a, $addGood);

		if ($r['status'] !== 404)
			{
			$bad[] = json_encode($a) . ' ' . $r['status'] . ' ' . $r['thrown'];
			}
		}

	foreach (['', '0', '01', 'x', '-1', '1.0', '100000', ' 1'] as $o)
		{
		$r = $post($dep($owner), 0, 'notes', 'add_note', $addGood, $o);

		if ($r['status'] !== 404)
			{
			$bad[] = 'occurrence ' . json_encode($o) . ' ' . $r['status'] . ' ' . $r['thrown'];
			}
		}

	$check('3. _action not an action name, or _occurrence not 1 to 99999 with no leading zero: 404', $bad === [], implode(' | ', $bad));

	$req = $request('POST', 0, 'notes', [ModuleForms::ACTION_FIELD => ['add_note'], ModuleForms::OCCURRENCE_FIELD => '1']);
	$r   = $hit(static fn (): Response => module_post_site($req, $dep($owner)));
	$check('a list sent where _action belongs is 400 (Request::post, as on every core form)', $r['status'] === 400, $r['thrown']);

	// CSRF: global middleware, before any route is matched. Its cookie names
	// come from config.php, set once a process as public/index.php does.
	\Bfm\Core\Auth\AuthCookies::configure($cfg);
	$list = require $basePath . '/core/middleware.php';
	$check('CSRF: CsrfMiddleware is global middleware, so it runs before the router matches a module address',
		in_array(CsrfMiddleware::class, $list, true));
	$C       = $as($owner);
	$secret  = (string) $C->get(SessionContext::class)->csrfSecret();
	$reached = 0;
	$next    = static function (Request $r) use (&$reached): Response
		{
		$reached++;

		return Response::html('reached');
		};
	$csrf = static fn (array $postData, array $server = []): array => $hit(static fn (): Response => $C->get(CsrfMiddleware::class)->process(
		new Request('POST', '/zqpp/notes', [], $postData, $server + ['REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '192.0.2.10'], [], $appUrl),
		$next));
	$form = [ModuleForms::ACTION_FIELD => 'add_note', ModuleForms::OCCURRENCE_FIELD => '1'] + $addGood;
	$r1   = $csrf($form);
	$r2   = $csrf($form + [CsrfMiddleware::FIELD => str_repeat('0', strlen($secret))]);
	$r3   = $csrf($form + [CsrfMiddleware::FIELD => $secret], ['HTTP_ORIGIN' => 'https://evil.example']);
	$check('CSRF: a post to a module page without _csrf is 403, and the page is never reached', $r1['status'] === 403 && $reached === 0,
		$r1['thrown']);
	$check('CSRF: ... with the wrong secret, or from another website, 403', $r2['status'] === 403 && $r3['status'] === 403 && $reached === 0,
		$r2['thrown'] . ' | ' . $r3['thrown']);
	$r4 = $csrf($form + [CsrfMiddleware::FIELD => $secret]);
	$check('CSRF: with the session\'s secret it goes on', $r4['status'] === 200 && $reached === 1, $r4['thrown']);

	// ============================================ the Owner's request
	// One container, one engine host: every draw and post below is Olive's.
	$D    = $as($owner);
	$deps = $D->get(Deps::class);
	$pts  = $D->get(ModulePoints::class);

	// What the module's tables and the account's log hold before anything is
	// drawn or posted in this request (logging in wrote what it writes).
	$before = [$rows(), $logged()];

	// --------------------------------------------------------- drawing
	$r = $get($deps, 0, 'notes');
	$b = $r['body'];
	$check('draw: the notes page and its add form, posting to its own address', $r['status'] === 200
		&& str_contains($b, '<form method="post" action="' . $base . '/zqpp/notes" class="module-form" id="m-zqpp-add_note-1">'),
		$r['thrown'] . substr(strip_tags($b), 0, 300));
	$check('draw: the project list holds the open projects she may see, not the archived one', str_contains($b, '<option value="' . $p1 . '">')
		&& str_contains($b, '<option value="' . $p2 . '">') && !str_contains($b, '<option value="' . $p3 . '"'));

	// ---------------------------------------------- 3. not placed, not drawn
	$r1 = $post($deps, 0, 'notes', 'edit_note', ['f_title' => 'Changed']);
	$r2 = $post($deps, 0, 'notes', 'nope');
	$r3 = $post($deps, 0, 'other', 'add_note', $addGood);
	$check('3. an action declared but not placed on this page, one not declared, a page placing no form: 404', $r1['status'] === 404
		&& $r2['status'] === 404 && $r3['status'] === 404, implode(' | ', array_column([$r1, $r2, $r3], 'thrown')));

	$r1 = $post($deps, 0, 'notes', 'add_note', $addGood, '2');
	$r2 = $post($deps, 0, 'notes', 'add_note', ['f_title' => 'x'], '2');
	$check('8. a posted occurrence the page does not draw (add_note is placed once): 404, whether its fields pass or not',
		$r1['status'] === 404 && $r2['status'] === 404, $r1['thrown'] . ' | ' . $r2['thrown']);

	// ----------------------------------------------- 7. refused: 422
	$r = $post($deps, 0, 'notes', 'add_note', ['f_title' => 'x', 'f_body' => "a\x01b", 'f_size' => '11', 'f_score' => '1.23456',
		'f_done' => 'yes', 'f_due' => '2026-02-30', 'f_opens' => '2026-11-02', 't_opens' => '', 'f_mood' => 'bad', 'f_proj' => (string) $p3]);
	$b = $r['body'];
	$check('422: a refused post is drawn again with 422 and the form\'s own message', $r['status'] === 422
		&& str_contains($b, '<div class="alert alert-danger" role="alert"><p>' . ModulePages::REFUSED . '</p></div>'), $r['thrown']);
	$expect = [
		'title' => 'Title & name: at least 2 characters (this is 1).',
		'body'  => 'Body: no control characters other than line breaks and tabs.',
		'size'  => 'Size: a whole number from 1 to 10.',
		'score' => 'Score: a number with at most 8 digits before the point and 4 after it.',
		'done'  => 'Done: tick the box or leave it empty.',
		'due'   => 'Due: a date, such as 2026-11-02.',
		'opens' => 'Opens: give both the date and the time.',
		'mood'  => 'Mood: pick one of the listed choices.',
		'proj'  => 'Project: pick one of the listed projects.',
		];
	$missing = array_keys(array_filter($expect, static fn (string $m): bool => !$said($b, $m)));
	$check('422: every field\'s message at once, by its label, escaped (text length, note control character, count `between`, number'
		. ' digits, flag, day, `when` half given, choices, an archived project)', $missing === [] && $fields($b) === 9,
		'missing ' . implode(', ', $missing) . '; ' . $fields($b) . ' messages');
	$check('422: each message beside its field, the field marked invalid', str_contains($b, '<p class="field-error"'
		. ' id="m-zqpp-add_note-1-title-error">') && str_contains($tag($b, 'f_title'), 'aria-invalid="true"'));
	$check('422: what was typed is shown again', str_contains($tag($b, 'f_title'), 'value="x"') && str_contains($b, "a\x01b</textarea>")
		&& str_contains($tag($b, 'f_size'), 'value="11"') && str_contains($tag($b, 'f_score'), 'value="1.23456"')
		&& str_contains($tag($b, 'f_due'), 'value="2026-02-30"') && str_contains($tag($b, 'f_opens'), 'value="2026-11-02"')
		&& str_contains($tag($b, 't_opens'), 'value=""'), $tag($b, 'f_title') . ' ' . $tag($b, 'f_size'));

	$r = $post($deps, 0, 'notes', 'add_note', ['f_title' => str_repeat('é', 81), 'f_body' => "\xff", 'f_size' => 'abc', 'f_score' => '-1',
		'f_opens' => '2026-11-02', 't_opens' => '25:00', 'f_proj' => 'abc']);
	$b = $r['body'];
	$expect = [
		'Title & name: at most 80 characters (this is 81).',
		'Body: this could not be read as text. Type it again.',
		'Size: a whole number from 0 to 4,294,967,295.',
		'Score: a number from 0 to 50.',
		'Opens: a date and a time, such as 2026-11-02 and 09:30.',
		'Project: pick one of the listed projects.',
		];
	$missing = array_values(array_filter($expect, static fn (string $m): bool => !$said($b, $m)));
	$check('422: the other messages (characters counted, not bytes; not UTF-8; not a whole number; number `between`; a time that is not one;'
		. ' a project that is not a number), and nothing said of the fields left empty', $r['status'] === 422 && $missing === []
		&& $fields($b) === 6, implode(' | ', $missing) . '; ' . $fields($b) . ' messages ' . $r['thrown']);

	$r1 = $post($deps, 0, 'notes', 'add_note', ['f_title' => "a\tb"]);
	$r2 = $post($deps, 0, 'notes', 'add_note', []);
	$check('422: text with a control character; a required field left empty or not sent ("fill this in."), alone',
		$said($r1['body'], 'Title & name: one line, with no line breaks or control characters.') && $fields($r1['body']) === 1
		&& $r2['status'] === 422 && $said($r2['body'], 'Title & name: fill this in.') && $fields($r2['body']) === 1,
		$r1['thrown'] . ' ' . $r2['thrown']);

	$req = $request('POST', 0, 'notes', [ModuleForms::ACTION_FIELD => 'add_note', ModuleForms::OCCURRENCE_FIELD => '1', 'f_title' => ['a', 'b']]);
	$r   = $hit(static fn (): Response => module_post_site($req, $deps));
	$check('a list sent where a field belongs is 400', $r['status'] === 400, $r['thrown']);

	// ------------------------------------------------ 7. passed: the save
	$check('save: nothing was written by the refusals above', [$rows(), $logged()] === $before, json_encode([[$rows(), $logged()], $before]));
	$mark = $lastLog();
	$r    = $post($deps, 0, 'notes', 'add_note', $addGood + ['f_account_id' => (string) $otherId, 'account_id' => (string) $otherId]);
	$check('save (add): 303 back to the same page with ?done=saved, the address without the install\'s folder (Kernel adds it)',
		$r['status'] === 303 && $r['location'] === '/zqpp/notes?done=saved', $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location']);
	$newId = $count('SELECT COALESCE(MAX(id), 0) FROM m_zqpp_note WHERE account_id = :a', ['a' => $accountId]);
	$row   = $noteRow($newId) ?? [];
	$check('save (add): the row as stored: this account (not the one posted), trimmed text, \r\n as \n, the number, the `when` in UTC'
		. ' (Tokyo 09:30 is 00:30), the project; times set; not in the bin', $newId > $rowC && (int) ($row['account_id'] ?? 0) === $accountId
		&& $row['title'] === 'Hi "<there>"' && $row['body'] === "Line one\nLine two" && (int) $row['size'] === 3 && $row['score'] === '2.5000'
		&& (int) $row['done'] === 1 && $row['due'] === '2026-11-02' && $row['opens'] === '2026-11-02 00:30:00' && $row['mood'] === 'not bad'
		&& (int) $row['proj'] === $p1 && $row['created_at'] !== null && $row['updated_at'] !== null && $row['deleted_at'] === null,
		json_encode($row));
	$lines = $linesAfter($mark);
	$check('save (add): one log line: the action\'s `log` name, kind zqpp_note, the row, its `shows` value, its project, by Olive, the'
		. ' values given (the note only "changed")', count($lines) === 1 && $lines[0] === ['actor' => $owner, 'for' => null,
		'action' => 'zqpp.note.added', 'type' => 'zqpp_note', 'id' => $newId, 'name' => 'Hi "<there>"', 'project' => $p1,
		'details' => ['title' => 'Hi "<there>"', 'body' => ['changed' => true], 'size' => 3, 'score' => '2.5', 'done' => 1,
		'due' => '2026-11-02', 'opens' => '2026-11-02 00:30:00', 'mood' => 'not bad', 'proj' => $p1]], json_encode($lines));
	$r = $get($deps, 0, 'notes', ['done' => 'saved']);
	$check('save (add): the page it goes to says "Saved." above the page, and the add form is empty again', $r['status'] === 200
		&& str_contains($r['body'], '<p class="alert alert-success" role="status">Saved.</p>') && str_contains($tag($r['body'], 'f_title'), 'value=""'),
		$r['thrown'] . ' ' . $tag($r['body'], 'f_title'));
	$r = $get($deps, 0, 'notes', ['done' => 'nope']);
	$check('notice: an unknown ?done= shows none', $r['status'] === 200 && !str_contains($r['body'], 'alert-success'), $r['thrown']);

	// ------------------------- step 25f (P15-Q10 A): the same post, answered JSON
	$jsonBefore = [$rows(), $logged()];
	$r          = $postJson($deps, 0, 'notes', 'add_note', []);
	$check('json: a refused post answers 422 {ok: false, messages}: the form\'s message, then each field\'s; nothing written',
		$r['status'] === 422 && str_starts_with($r['type'], 'application/json') && $r['json'] === ['ok' => false, 'messages' => [
		ModulePages::REFUSED, 'Title & name: fill this in.']] && [$rows(), $logged()] === $jsonBefore, $r['thrown'] . ' ' . $r['body']);
	$r = $postJson($deps, 0, 'notes', 'add_note', ['f_title' => 'x', 'f_mood' => 'bad']);
	$check('json: every field\'s message, in field order', $r['status'] === 422 && ($r['json']['messages'] ?? null) === [ModulePages::REFUSED,
		'Title & name: at least 2 characters (this is 1).', 'Mood: pick one of the listed choices.'], $r['body']);
	$r = $postJson($deps, 0, 'notes', 'add_note', $addGood, '2');
	$check('json: a placement the page does not draw is still 404, as for a page load', $r['status'] === 404 && $r['body'] === ''
		&& [$rows(), $logged()] === $jsonBefore, $r['thrown']);
	$r = $postJson($deps, 0, 'other', 'add_note', $addGood);
	$check('json: a page that does not place the action is still 404', $r['status'] === 404, $r['thrown']);
	$mark = $lastLog();
	$r    = $postJson($deps, 0, 'notes', 'add_note', ['f_title' => 'Sent behind'] + array_diff_key($addGood, ['f_title' => 1]));
	$jsonId = $count('SELECT COALESCE(MAX(id), 0) FROM m_zqpp_note WHERE account_id = :a', ['a' => $accountId]);
	$check('json: a passing post answers 200 {ok: true, message: "Saved."}, no redirect; the row and its one line written as for a page load',
		$r['status'] === 200 && str_starts_with($r['type'], 'application/json') && $r['location'] === ''
		&& $r['json'] === ['ok' => true, 'message' => 'Saved.'] && ($noteRow($jsonId)['title'] ?? null) === 'Sent behind'
		&& count($linesAfter($mark)) === 1 && ($linesAfter($mark)[0]['action'] ?? null) === 'zqpp.note.added', $r['thrown'] . ' ' . $r['body']);
	$r = $postJson($deps, 0, 'note/' . $jsonId, 'mark_note', ['f_done' => '1'], '2');
	$check('json: a set that changes nothing says "Nothing had changed."', $r['status'] === 200
		&& $r['json'] === ['ok' => true, 'message' => 'Nothing had changed.'], $r['thrown'] . ' ' . $r['body']);
	$r = $postJson($deps, 0, 'note/' . $jsonId, 'mark_note', ['f_done' => ''], '2');
	$check('json: the one-press flag button that turns it off saves 0', $r['status'] === 200 && $r['json'] === ['ok' => true,
		'message' => 'Saved.'] && (int) ($noteRow($jsonId)['done'] ?? -1) === 0, $r['thrown'] . ' ' . $r['body']);
	$r = $postJson($deps, 0, 'note/' . $jsonId, 'drop_note', [], '3');
	$check('json: a remove without _confirm is the confirm page, as HTML (the script sends such a form the ordinary way)',
		$r['status'] === 200 && str_contains($r['type'], 'text/html') && str_contains($r['body'], 'Only the button below removes it.')
		&& array_key_exists('deleted_at', $noteRow($jsonId) ?? []) && $noteRow($jsonId)['deleted_at'] === null, $r['thrown'] . ' ' . $r['type']);

	// ---------------------------------------------------- the project page
	$assignable = $D->get(ModuleForms::class)->options('person', $p1);
	$check('setup: the people offered in P1 are Olive, Mel and Pia (item.view there), not Ole', array_column($assignable, 'id') === [$mel,
		$owner, $pia], json_encode($assignable));

	$r = $post($deps, $p1, 'board', 'add_task', ['f_about' => (string) $item2, 'f_who' => '', 'f_memo' => str_repeat('m', 41)]);
	$b = $r['body'];
	$check('422 (project): an item of another project, a required person left empty, text too long', $r['status'] === 422
		&& $said($b, 'About: pick one of the listed items.') && $said($b, 'Who: choose one.')
		&& $said($b, 'Memo: at most 40 characters (this is 41).') && $fields($b) === 3 && str_contains($b, 'class="project-head"'),
		$r['thrown'] . ' ' . substr(strip_tags($b), 0, 300));
	$r = $post($deps, $p1, 'board', 'add_task', ['f_about' => 'x', 'f_who' => (string) $ole]);
	$check('422 (project): an item that is not a number, a person not offered there', $r['status'] === 422
		&& $said($r['body'], 'About: pick one of the listed items.') && $said($r['body'], 'Who: pick one of the listed people.')
		&& $fields($r['body']) === 2, $r['thrown']);
	$mark = $lastLog();
	$r    = $post($deps, $p1, 'board', 'add_task', ['f_about' => (string) $item1, 'f_who' => (string) $mel, 'f_memo' => 'ok']);
	$check('save (project): 303 back to the project page with ?done=saved', $r['status'] === 303
		&& $r['location'] === '/projects/' . $p1 . '/zqpp/board?done=saved', $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location']);
	$s = $pdo->prepare('SELECT id, about, who, memo FROM m_zqpp_task WHERE account_id = :a ORDER BY id DESC LIMIT 1');
	$s->execute(['a' => $accountId]);
	$task  = (array) $s->fetch(\PDO::FETCH_ASSOC);
	$lines = $linesAfter($mark);
	$check('save (project): the row (the item and the person), and its line: a table with no `shows` is named #<id>; no `project`'
		. ' column, so no project', (int) ($task['about'] ?? 0) === $item1 && (int) $task['who'] === $mel && $task['memo'] === 'ok'
		&& count($lines) === 1 && $lines[0]['action'] === 'zqpp.task.added' && $lines[0]['type'] === 'zqpp_task'
		&& $lines[0]['name'] === '#' . $task['id'] && $lines[0]['project'] === null && $lines[0]['details'] === ['about' => $item1,
		'who' => $mel, 'memo' => 'ok'], json_encode([$task, $lines]));
	$r = $get($deps, $p1, 'board', ['done' => 'saved']);
	$check('save (project): "Saved." under the project\'s header', $r['status'] === 200 && preg_match('~class="project-head".*<p class="alert alert-success"'
		. ' role="status">Saved\.</p>~s', $r['body']) === 1, $r['thrown']);

	// --------------------------------------------------------- a row page
	$r = $get($deps, 0, 'note/' . $rowA);
	$b = $r['body'];
	$check('row page: GET of a row she may see is 200', $r['status'] === 200 && str_contains($b, '<h1>Note ' . $rowA . '</h1>'), $r['thrown']);
	$check('current: the change form shows the row (escaped; DECIMAL padding dropped; the project selected)',
		str_contains($tag($b, 'f_title'), 'value="Essay &lt;one&gt;"') && str_contains($tag($b, 'f_score'), 'value="2.5"')
		&& str_contains($b, '<option value="' . $p1 . '" selected>'), $tag($b, 'f_title') . ' ' . $tag($b, 'f_score'));
	$check('current: the `when` in her zone, Asia/Tokyo (2026-11-02 00:30 UTC is 09:30 there)', str_contains($tag($b, 'f_opens'),
		'value="2026-11-02"') && str_contains($tag($b, 't_opens'), 'value="09:30"') && str_contains($b, 'The time is in Asia/Tokyo.'),
		$tag($b, 'f_opens') . ' ' . $tag($b, 't_opens'));
	// Step 25f (P15-Q11 A): mark_note writes one flag, so it is one button, pressed while the flag is on.
	$check('current: the set form shows the flag as stored (its one button pressed, turning it off); the add form beside them stays empty',
		str_contains($b, 'name="f_done" value="" aria-pressed="true">Done</button>') && $tag($b, 'f_done') === ''
		&& str_contains($tag($b, 'f_name'), 'value=""'), $tag($b, 'f_done'));
	$check('current: one same conversion read in another zone gives that zone\'s day and time', ModuleForms::current(
		$D->get(ModuleRegistry::class)->actions(AM_MODULE, $D->get(ModuleRegistry::class)->dir(AM_MODULE))['plan']['edit_note'],
		['opens' => '2026-11-02 00:30:00'], 'America/Chicago') === ['f_title' => '', 'f_score' => '', 'f_opens' => '2026-11-01',
		't_opens' => '18:30', 'f_proj' => '']);

	$r1 = $get($deps, 0, 'note/' . $rowX);
	$r2 = $get($deps, 0, 'note/999999999');
	$check('row page: GET of another account\'s row, or one not there, is 404', $r1['status'] === 404 && $r2['status'] === 404,
		$r1['thrown'] . ' | ' . $r2['thrown']);

	$mark   = $lastLog();
	$change = ['f_title' => 'Changed <now>', 'f_score' => '7', 'f_opens' => '2026-11-03', 't_opens' => '10:00', 'f_proj' => (string) $p2];
	$r      = $post($deps, 0, 'note/' . $rowA, 'edit_note', $change);
	$check('save (change): 303 back to the row\'s page with ?done=saved', $r['status'] === 303
		&& $r['location'] === '/zqpp/note/' . $rowA . '?done=saved', $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location']);
	$row = $noteRow($rowA) ?? [];
	$check('save (change): only the action\'s fields written (the `when` to UTC: Tokyo 10:00 is 01:00); the rest of the row kept',
		$row['title'] === 'Changed <now>' && $row['score'] === '7.0000' && $row['opens'] === '2026-11-03 01:00:00' && (int) $row['proj'] === $p2
		&& (int) $row['done'] === 1 && $row['due'] === '2026-11-02' && $row['mood'] === 'good' && (int) $row['account_id'] === $accountId,
		json_encode($row));
	$lines = $linesAfter($mark);
	$check('save (change): one line, each changed column from and to (the number without padding), named by the new title, in the new'
		. ' project', count($lines) === 1 && $lines[0]['action'] === 'zqpp.note.changed' && $lines[0]['id'] === $rowA
		&& $lines[0]['name'] === 'Changed <now>' && $lines[0]['project'] === $p2 && $lines[0]['details'] === [
		'title' => ['from' => 'Essay <one>', 'to' => 'Changed <now>'], 'score' => ['from' => '2.5', 'to' => '7'],
		'opens' => ['from' => '2026-11-02 00:30:00', 'to' => '2026-11-03 01:00:00'], 'proj' => ['from' => $p1, 'to' => $p2]],
		json_encode($lines));
	$mark = $lastLog();
	$r    = $post($deps, 0, 'note/' . $rowA, 'edit_note', $change);
	$check('save (change): the same post again changes nothing: 303 with ?done=same, no log line', $r['status'] === 303
		&& $r['location'] === '/zqpp/note/' . $rowA . '?done=same' && $linesAfter($mark) === [], $r['thrown'] . ' ' . $r['location']);
	$r = $get($deps, 0, 'note/' . $rowA, ['done' => 'same']);
	$check('save (change): "Nothing had changed." (core\'s words), and the change form shows the row as saved',
		str_contains($r['body'], '<p class="alert alert-success" role="status">Nothing had changed.</p>')
		&& str_contains($tag($r['body'], 'f_title'), 'value="Changed &lt;now&gt;"'), $r['thrown']);
	$r = $post($deps, 0, 'note/' . $rowA, 'edit_note', ['f_title' => '', 'f_score' => '51']);
	$check('change: refused: 422 with its messages', $r['status'] === 422 && $said($r['body'], 'Title & name: fill this in.')
		&& $said($r['body'], 'Score: a number from 0 to 50.') && $fields($r['body']) === 2, $r['thrown']);
	$mark = $lastLog();
	$r    = $post($deps, 0, 'note/' . $rowA, 'mark_note', [], '2');
	$lines = $linesAfter($mark);
	$check('save (set): unticked (nothing sent) is saved as 0: 303, one line, done from 1 to 0', $r['status'] === 303
		&& (int) ($noteRow($rowA)['done'] ?? 9) === 0 && count($lines) === 1 && $lines[0]['action'] === 'zqpp.note.marked'
		&& $lines[0]['details'] === ['done' => ['from' => 1, 'to' => 0]], $r['thrown'] . ' ' . json_encode($lines));
	$mark = $lastLog();
	$r1 = $post($deps, 0, 'note/' . $rowA, 'mark_note', ['f_done' => '1'], '1');
	$r2 = $post($deps, 0, 'note/' . $rowA, 'edit_note', ['f_title' => 'Again'], '2');
	$check('8. an occurrence counts every form placed on the page (here edit_note 1, mark_note 2, drop_note 3, add_topic 4): mark_note'
		. ' posted as 1, or edit_note as 2, is 404', $r1['status'] === 404 && $r2['status'] === 404, $r1['thrown'] . ' | ' . $r2['thrown']);
	$check('8. ... and nothing was saved, though every field of both passed (the page is drawn before a save, P10-Q1 A)',
		($noteRow($rowA)['title'] ?? '') === 'Changed <now>' && (int) $noteRow($rowA)['done'] === 0 && $linesAfter($mark) === []);

	$r1 = $post($deps, 0, 'note/' . $rowX, 'edit_note', ['f_title' => 'Mine now']);
	$r2 = $post($deps, 0, 'note/999999999', 'mark_note', ['f_done' => '1'], '2');
	$r3 = $post($deps, 0, 'note/' . $rowX, 'add_topic', ['f_name' => 'T'], '4');
	$check('5. the row: a post for another account\'s row, or one not there, is 404; an add form on that page too', $r1['status'] === 404
		&& $r2['status'] === 404 && $r3['status'] === 404, implode(' | ', array_column([$r1, $r2, $r3], 'thrown')));
	$mark = $lastLog();
	$r    = $post($deps, 0, 'note/' . $rowA, 'add_topic', ['f_name' => 'T', 'f_passage' => 'open sesame'], '4');
	$lines = $linesAfter($mark);
	$check('5. an add form on a row page, for a row she may see, is saved: 303 back to the row\'s page, a new topic and its line',
		$r['status'] === 303 && $r['location'] === '/zqpp/note/' . $rowA . '?done=saved'
		&& $count('SELECT COUNT(*) FROM m_zqpp_topic WHERE account_id = :a AND name = :n', ['a' => $accountId, 'n' => 'T']) === 1
		&& count($lines) === 1 && $lines[0]['action'] === 'zqpp.topic.added' && $lines[0]['name'] === 'T' && $lines[0]['project'] === null,
		$r['thrown'] . ' ' . $r['location'] . ' ' . json_encode($lines));
	$check('P10-Q11 A: a column the log takes for a credential (`passage`) is saved, but left out of its line, counted as not_shown',
		$count('SELECT COUNT(*) FROM m_zqpp_topic WHERE account_id = :a AND name = :n AND passage = :p', ['a' => $accountId, 'n' => 'T',
		'p' => 'open sesame']) === 1 && ($lines[0]['details'] ?? null) === ['name' => 'T', 'not_shown' => 1]
		&& !str_contains((string) json_encode($lines), 'sesame'), json_encode($lines));

	// ---------------------------------------------------------- remove
	$r = $post($deps, 0, 'note/' . $rowA, 'drop_note', [], '3');
	$b = $r['body'];
	$url = $base . '/zqpp/note/' . $rowA;
	$check('remove: without _confirm, the confirm page, 200, inside the site\'s frame, titled "Remove: A note"', $r['status'] === 200
		&& str_contains($b, '</html>') && preg_match('~<title>[^<]*Remove: A note~', $b) === 1, $r['thrown'] . ' ' . substr(strip_tags($b), 0, 200));
	$check('remove: it names the row by its `shows` column, escaped, as a site page\'s h1', str_contains($b, '<article class="module-confirm">'
		. '<h1>Remove "Changed &lt;now&gt;"?</h1>'), substr($b, (int) strpos($b, 'module-confirm') - 20, 200));
	$check('remove: its Remove button posts the same action and occurrence with _confirm=1 and the request secret, to the page',
		str_contains($b, '<form method="post" action="' . $url . '" class="button-row" id="m-zqpp-drop_note-3-confirm">')
		&& str_contains($b, '<input type="hidden" name="_csrf" value="' . htmlspecialchars((string) $D->get(SessionContext::class)->csrfSecret(),
			ENT_QUOTES) . '">') && str_contains($b, '<input type="hidden" name="_action" value="drop_note">')
		&& str_contains($b, '<input type="hidden" name="_occurrence" value="3">') && str_contains($b, '<input type="hidden" name="_confirm" value="1">')
		&& str_contains($b, '<button type="submit" class="btn btn-danger">Remove</button>'));
	$check('remove: Cancel goes back to the page', str_contains($b, '<a class="btn-link-plain" href="' . $url . '">Cancel</a>'));
	$r = $get($deps, 0, 'note/' . $rowA);
	$check('remove: ... which draws as before (Cancel is a plain GET of it)', $r['status'] === 200 && str_contains($r['body'], '<h1>Note '
		. $rowA . '</h1>'), $r['thrown']);
	$r = $post($deps, 0, 'note/' . $rowA, 'drop_note', [ModuleForms::CONFIRM_FIELD => 'yes'], '3');
	$check('remove: _confirm other than 1 is no confirmation: the confirm page again', $r['status'] === 200
		&& str_contains($r['body'], '<article class="module-confirm">'), $r['thrown']);
	$r1 = $post($deps, 0, 'note/' . $rowX, 'drop_note', [], '3');
	$r2 = $post($deps, 0, 'note/' . $rowX, 'drop_note', [ModuleForms::CONFIRM_FIELD => '1'], '3');
	$check('remove: another account\'s row is 404, confirmed or not', $r1['status'] === 404 && $r2['status'] === 404,
		$r1['thrown'] . ' | ' . $r2['thrown']);
	$r1 = $post($deps, 0, 'note/' . $rowA, 'drop_note', [], '1');
	$r2 = $post($deps, 0, 'note/' . $rowA, 'drop_note', [ModuleForms::CONFIRM_FIELD => '1'], '1');
	$check('8. an occurrence the page does not draw: the confirm page is 404 too now (P10-Q1 A closes 18d\'s reading), and its'
		. ' confirmed post', $r1['status'] === 404 && $r2['status'] === 404 && $noteRow($rowA)['deleted_at'] === null,
		$r1['thrown'] . ' | ' . $r2['thrown']);

	$mark = $lastLog();
	$r    = $post($deps, 0, 'note/' . $rowA, 'drop_note', [ModuleForms::CONFIRM_FIELD => '1'], '3');
	$row  = $noteRow($rowA) ?? [];
	$lines = $linesAfter($mark);
	$check('save (remove): with _confirm=1, 303 to the page `after_remove` names, ?done=removed', $r['status'] === 303
		&& $r['location'] === '/zqpp/notes?done=removed', $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location']);
	$check('save (remove): a row with a project goes to the bin: kept, deleted when and by Olive', $row !== [] && $row['deleted_at'] !== null
		&& (int) $row['deleted_by_id'] === $owner, json_encode($row));
	$check('save (remove): one line, only the name (as it was), in its project', count($lines) === 1
		&& $lines[0]['action'] === 'zqpp.note.removed' && $lines[0]['id'] === $rowA && $lines[0]['name'] === 'Changed <now>'
		&& $lines[0]['project'] === $p2 && $lines[0]['details'] === null, json_encode($lines));
	$r1 = $get($deps, 0, 'note/' . $rowA);
	$r2 = $get($deps, 0, 'notes', ['done' => 'removed']);
	$check('save (remove): the binned row is hidden from every read (its page is 404); the page gone to says "Removed."',
		$r1['status'] === 404 && $r2['status'] === 200 && str_contains($r2['body'], '<p class="alert alert-success" role="status">Removed.</p>'),
		$r1['thrown'] . ' | ' . $r2['thrown']);
	$r = $post($deps, 0, 'note/' . $rowA, 'drop_note', [ModuleForms::CONFIRM_FIELD => '1'], '3');
	$check('save (remove): removing it again is 404 (not seen), nothing more written', $r['status'] === 404 && count($linesAfter($mark)) === 1,
		$r['thrown']);

	// ------------------------------------- 19e: the bin, through real pages
	$days    = $deps->projects()->binDays();
	$r       = $binPage($deps, $p2);
	$b       = $r['body'];
	$list    = $deps->moduleBin()->list($p2);
	$binned  = (string) ($noteRow($rowA)['deleted_at'] ?? '');
	$check('bin: the binned row is on P2\'s Bin page under the module\'s name, by its `shows` value, escaped', $r['status'] === 200
		&& str_contains($b, 'Module ZQPP') && str_contains($b, 'Changed &lt;now&gt;') && !str_contains($b, 'Changed <now>'),
		$r['thrown'] . ' ' . substr(strip_tags($b), 0, 300));
	$check('bin: ... with its Restore and "Delete for good" addresses', str_contains($b, '/projects/' . $p2 . '/bin/zqpp/note/' . $rowA
		. '/restore') && str_contains($b, '/projects/' . $p2 . '/bin/zqpp/note/' . $rowA . '/purge'));
	$check('bin: ModuleBin::list(): the module, its name, the row by `shows`, binned by Olive, and the day it goes (binned + the bin days)',
		count($list) === 1 && $list[0]['module'] === AM_MODULE && $list[0]['name'] === 'Module ZQPP' && count($list[0]['rows']) === 1
		&& $list[0]['rows'][0]['table'] === 'note' && $list[0]['rows'][0]['id'] === $rowA && $list[0]['rows'][0]['title'] === 'Changed <now>'
		&& $list[0]['rows'][0]['deletedByName'] === 'Olive Owner' && $binned !== '' && $list[0]['rows'][0]['removedOn']
		=== (new \DateTimeImmutable($binned, new \DateTimeZone('UTC')))->modify('+' . $days . ' days')->format('Y-m-d'), json_encode($list));
	$p1Bin = $deps->moduleBin()->list($p1);
	$check('bin: P1\'s lists only its own binned row (D); the archived P3\'s none, though F is in its bin (nobody could restore it there)',
		array_column($p1Bin[0]['rows'] ?? [], 'id') === [$rowD] && $deps->moduleBin()->list($p3) === [], json_encode($p1Bin));

	$restore = static fn (int $project, string $table, int $row): array => $hit(static fn (): Response => module_row_restore(
		$binReq('POST', $project, $table, $row, 'restore'), $deps));
	$mark = $lastLog();
	$r1   = $restore($p1, 'note', $rowA);
	$r2   = $restore($p2, 'nope', $rowA);
	$r3   = $restore($p2, 'topic', $rowA);
	$r4   = $restore($p2, 'note', $rowB);
	$r5   = $restore($p2, 'note', $rowX);
	$check('restore: 404 for the row through another project\'s bin, a table the module has not, a table with no bin, a live row, and'
		. ' another account\'s row', $r1['status'] === 404 && $r2['status'] === 404 && $r3['status'] === 404 && $r4['status'] === 404
		&& $r5['status'] === 404, implode(' | ', array_map(static fn (array $x): string => $x['status'] . ' ' . $x['thrown'], [$r1, $r2, $r3, $r4,
		$r5])));
	$r = $restore($p3, 'note', $rowF);
	$check('restore: in an archived project, the Bin page again with the reason; nothing restored', in_array($r['status'], [200, 422], true)
		&& $said($r['body'], 'This project is archived. Unarchive it to restore things in it.') && ($noteRow($rowF)['deleted_at'] ?? null) !== null,
		$r['thrown'] . ' ' . $r['status']);
	$check('restore: none of those wrote anything', $linesAfter($mark) === [], json_encode($linesAfter($mark)));

	$r     = $restore($p2, 'note', $rowA);
	$row   = $noteRow($rowA) ?? [];
	$lines = $linesAfter($mark);
	$check('restore: 303 back to P2\'s Bin page with ?done=row-restored', $r['status'] === 303
		&& $r['location'] === '/projects/' . $p2 . '/bin?done=row-restored', $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location']);
	$check('restore: out of the bin (both bin columns empty), the row otherwise as it was', $row !== [] && $row['deleted_at'] === null
		&& $row['deleted_by_id'] === null && $row['title'] === 'Changed <now>' && (int) $row['proj'] === $p2, json_encode($row));
	$check('restore: one line, core\'s module.row_restored: kind zqpp_note, the row, its project, its name, by Olive', count($lines) === 1
		&& $lines[0] === ['actor' => $owner, 'for' => null, 'action' => 'module.row_restored', 'type' => 'zqpp_note', 'id' => $rowA,
		'name' => 'Changed <now>', 'project' => $p2, 'details' => null], json_encode($lines));
	$r1 = $get($deps, 0, 'note/' . $rowA);
	$r2 = $binPage($deps, $p2, ['done' => 'row-restored']);
	$check('restore: its page opens again; the Bin page says "Restored." and lists it no more', $r1['status'] === 200
		&& $r2['status'] === 200 && str_contains($r2['body'], 'Restored.') && !str_contains($r2['body'], '/bin/zqpp/note/' . $rowA . '/')
		&& $deps->moduleBin()->list($p2) === [], $r1['thrown'] . ' | ' . $r2['thrown']);
	$mark = $lastLog();
	$r    = $restore($p2, 'note', $rowA);
	$check('restore: restoring it again is 404 (not in the bin), nothing written', $r['status'] === 404 && $linesAfter($mark) === [],
		$r['thrown']);

	// E: into P1's bin through its own page, then deleted for good.
	$r = $post($deps, 0, 'note/' . $rowE, 'drop_note', [], '3');
	$check('remove: the confirm page says where it goes: the project\'s bin, for the bin days', $r['status'] === 200
		&& str_contains($r['body'], 'bin for ' . $days . ' day'), $r['thrown'] . ' ' . substr(strip_tags($r['body']), 0, 300));
	$r = $post($deps, 0, 'note/' . $rowE, 'drop_note', [ModuleForms::CONFIRM_FIELD => '1'], '3');
	$check('remove: confirmed, 303 to `after_remove`; E is in P1\'s bin, listed first (latest first)', $r['status'] === 303
		&& ($noteRow($rowE)['deleted_at'] ?? null) !== null && array_column($deps->moduleBin()->list($p1)[0]['rows'] ?? [], 'id') === [$rowE,
		$rowD], $r['thrown'] . ' ' . $r['location']);

	$purge = static fn (string $method, int $project, int $row, array $postData = []): array => $hit(static fn (): Response => $method === 'GET'
		? module_row_purge_form($binReq('GET', $project, 'note', $row, 'purge'), $deps)
		: module_row_purge($binReq('POST', $project, 'note', $row, 'purge', $postData), $deps));
	$r = $purge('GET', $p1, $rowE);
	$check('purge: the "Delete for good" page (settings.manage) names the row', $r['status'] === 200 && str_contains($r['body'], 'Spare note'),
		$r['thrown']);
	$r1 = $purge('GET', $p1, $rowA);
	$r2 = $purge('GET', $p2, $rowD);
	$check('purge: a live row, or a row through another project\'s bin, is 404', $r1['status'] === 404 && $r2['status'] === 404,
		$r1['thrown'] . ' | ' . $r2['thrown']);
	$mark = $lastLog();
	$r    = $purge('POST', $p1, $rowE, ['confirm_title' => 'Spare']);
	$check('purge: a name typed wrong: the page again with the reason; nothing removed, nothing written', in_array($r['status'], [200, 422], true)
		&& $said($r['body'], 'Type its name exactly to confirm.') && $noteRow($rowE) !== null && $linesAfter($mark) === [],
		$r['thrown'] . ' ' . $r['status']);
	$r     = $purge('POST', $p1, $rowE, ['confirm_title' => '  Spare note ']);
	$lines = $linesAfter($mark);
	$check('purge: the name typed (spaces round it forgiven): 303 to the Bin page with ?done=purged, the row gone', $r['status'] === 303
		&& $r['location'] === '/projects/' . $p1 . '/bin?done=purged' && $noteRow($rowE) === null, $r['thrown'] . ' ' . $r['location']);
	$check('purge: one line, core\'s module.row_purged, named, in its project, by Olive', count($lines) === 1
		&& $lines[0] === ['actor' => $owner, 'for' => null, 'action' => 'module.row_purged', 'type' => 'zqpp_note', 'id' => $rowE,
		'name' => 'Spare note', 'project' => $p1, 'details' => ['how' => 'deleted for good']], json_encode($lines));
	$r = $binPage($deps, $p1, ['done' => 'purged']);
	$check('purge: the Bin page says "Deleted for good."; D is still listed', $r['status'] === 200 && str_contains($r['body'], 'Deleted for good.')
		&& array_column($deps->moduleBin()->list($p1)[0]['rows'] ?? [], 'id') === [$rowD], $r['thrown']);

	$mark = $lastLog();
	$r    = $post($deps, 0, 'note/' . $rowC, 'drop_note', [ModuleForms::CONFIRM_FIELD => '1'], '3');
	$lines = $linesAfter($mark);
	$check('save (remove): a row with no project is removed at once; its line has no project', $r['status'] === 303
		&& $noteRow($rowC) === null && count($lines) === 1 && $lines[0]['name'] === 'Loose' && $lines[0]['project'] === null,
		$r['thrown'] . ' ' . json_encode($lines));

	// ------------------------------------------ ModuleActions::check() itself
	$reg    = $D->get(ModuleRegistry::class);
	$got    = $reg->actions(AM_MODULE, $reg->dir(AM_MODULE));
	$plan   = $got['plan'];
	$words  = $got['words'];
	$acts   = $D->get(ModuleActions::class);
	$asked  = [];
	$listed = static fn (string $t, int $id): bool => is_array($pts->row(AM_MODULE, $t, $id, []));
	$run    = static function (array $action, array $in, string $zone = 'UTC', string $kind = 'site', ?int $project = null, ?array $w = null)
		use ($acts, $words, $listed, &$asked): array
		{
		return $acts->check($action, $w ?? $words, $kind, $project, $zone, static function (string $n) use ($in, &$asked): ?string
			{
			$asked[] = $n;

			return $in[$n] ?? null;
			}, $listed);
		};

	$out = $run($plan['add_note'], $addGood + ['f_account_id' => '9', 'account_id' => '9', 'f_created_at' => 'x'], 'Asia/Tokyo');
	$check('values: only the action\'s own input names are read; nothing else sent reaches a value', $asked === ['f_title', 'f_body', 'f_size',
		'f_score', 'f_done', 'f_due', 'f_opens', 't_opens', 'f_mood', 'f_proj'] && array_keys($out['values']) === ['title', 'body', 'size', 'score',
		'done', 'due', 'opens', 'mood', 'proj'], json_encode($asked));
	$check('values: as Part 10 will store them (trimmed, \r\n read as \n, a count a number, the number without padding, flag 1, the'
		. ' project a number)', $out['errors'] === [] && $out['values']['title'] === 'Hi "<there>"' && $out['values']['body'] === "Line one\nLine two"
		&& $out['values']['size'] === 3 && $out['values']['score'] === '2.5' && $out['values']['done'] === 1 && $out['values']['due'] === '2026-11-02'
		&& $out['values']['mood'] === 'not bad' && $out['values']['proj'] === $p1, json_encode($out));

	// E2 security review 6c (R-U4): on a project page, a `project` field naming a listed project where the reader lacks
	// the action's `allow` is refused (ModulePages passes the check as $mayActIn).
	$inGood  = static fn (string $n): ?string => ($addGood)[$n] ?? null;
	$refused = $acts->check($plan['add_note'], $words, 'site', null, 'UTC', $inGood, $listed, static fn (int $p): bool => $p !== $p1);
	$allowed = $acts->check($plan['add_note'], $words, 'site', null, 'UTC', $inGood, $listed, static fn (int $p): bool => $p === $p1);
	$check('project field: a project where the reader may not act is refused, with nothing stored',
		isset($refused['errors']['proj']) && str_contains($refused['errors']['proj'], 'you cannot do this in that one')
		&& !array_key_exists('proj', array_filter($refused['values'], static fn ($v): bool => $v !== null)), json_encode($refused));
	$check('project field: one where the reader may act is taken', $allowed['errors'] === [] && $allowed['values']['proj'] === $p1,
		json_encode($allowed));

	// E2 security review 6c (R-U5): an address still holding a number reference (written without its ';', which a browser
	// reads as the character) is refused by the host's check; the same addresses written plainly keep their answers.
	$hostR = (new \ReflectionClass(\Bfm\Core\Modules\SheetHostBfm::class))->newInstanceWithoutConstructor();
	$addrR = [];
	foreach (['&#47&#47evil.example/x.png' => 'src', 'https&#58//evil.example/x.png' => 'src', 'https&#x3a//evil.example/x.png' => 'src',
		'ftp&#58//evil.example/' => 'href'] as $u => $attr)
		{
		$addrR[] = $hostR->address($u, $attr);
		}
	$check('addresses: number references left undecoded are refused', $addrR === [null, null, null, null], json_encode($addrR));
	$check('addresses: plain ones keep their answers', $hostR->address('lesson/3', 'href') === 'lesson/3'
		&& $hostR->address('https://example.org/a?b=1&c=2', 'href') === 'https://example.org/a?b=1&c=2'
		&& $hostR->address('//evil.example/x.png', 'src') === null && $hostR->address('https://evil.example/x.png', 'src') === null);

	$when = static fn (string $day, string $time, string $zone): mixed => $run($plan['add_note'], ['f_title' => 'ok', 'f_opens' => $day,
		't_opens' => $time], $zone)['values']['opens'] ?? null;
	$check('when: the reader\'s day and time stored in UTC: Tokyo 08:00 is 23:00 the day before', $when('2026-11-02', '08:00', 'Asia/Tokyo')
		=== '2026-11-01 23:00:00');
	$check('when: Chicago in November (CST, -6) and in July (CDT, -5); UTC as given; seconds kept',
		$when('2026-11-02', '09:30', 'America/Chicago') === '2026-11-02 15:30:00'
		&& $when('2026-07-01', '09:30', 'America/Chicago') === '2026-07-01 14:30:00'
		&& $when('2026-11-02', '09:30:15', 'UTC') === '2026-11-02 09:30:15');
	$out = $run($plan['add_note'], ['f_title' => 'ok', 'f_opens' => '2026-02-30', 't_opens' => '09:30'], 'Asia/Tokyo');
	$check('when: a day that is not one is refused, not rolled over', ($out['errors']['opens'] ?? '')
		=== 'Opens: a date and a time, such as 2026-11-02 and 09:30.', json_encode($out['errors']));

	$out = $run($plan['add_note'], ['f_title' => 'ok']);
	$check('values: fields left empty store nothing (NULL), a flag 0', $out['errors'] === [] && $out['values'] === ['title' => 'ok', 'body' => null,
		'size' => null, 'score' => null, 'done' => 0, 'due' => null, 'opens' => null, 'mood' => null, 'proj' => null], json_encode($out['values']));
	$out = $run($plan['add_note'], ['f_title' => 'ok', 'f_score' => '-0', 'f_size' => '10']);
	$check('values: -0 is 0; a `between` edge passes', ($out['values']['score'] ?? null) === '0' && ($out['values']['size'] ?? null) === 10,
		json_encode($out));

	$flagged = $plan['mark_note'];
	$flagged['fields']['done']['rules'] = ['required' => true];
	$check('flag: a required tick box left empty: "tick this box."', ($run($flagged, [])['errors']['done'] ?? '') === 'Done: tick this box.');

	$task = $run($plan['add_task'], ['f_about' => (string) $item1, 'f_who' => (string) $pia], 'UTC', 'project', $p1);
	$check('item and person: stored as numbers when offered', $task['errors'] === [] && $task['values'] === ['about' => $item1, 'who' => $pia,
		'memo' => null], json_encode($task));
	$threw = '';

	try
		{
		$run($plan['add_task'], ['f_who' => (string) $pia], 'UTC', 'site', null);
		}
	catch (\LogicException $e)
		{
		$threw = $e->getMessage();
		}

	$check('item and person on a site page: the site\'s own wiring fault (refused at upload)', str_contains($threw, 'taken only on a project page'),
		$threw);

	// `one_of`, with a plan handed in (P9-Q11 A): engine 1.2.0 refuses it at
	// upload until Part 11, so the plan is add_note's with a `topic` column.
	$oneOf = $plan['add_note'];
	$oneOf['fields']['topic'] = ['type' => 'id', 'length' => null, 'number' => false, 'rules' => ['required' => true, 'one_of' => 'topic']];
	$w = $words;
	$w['note']['fields']['topic'] = ['label' => 'Topic', 'help' => ''];
	$pick = static fn (string $v): array => $run($oneOf, ['f_title' => 'ok', 'f_topic' => $v], 'UTC', 'site', null, $w);
	$check('one_of: a row of the table she may see is stored as its number', ($pick((string) $topicA)['values']['topic'] ?? null) === $topicA
		&& $pick((string) $topicA)['errors'] === []);
	$check('one_of: another account\'s row, one not there, or not a number: "pick one of the listed choices."',
		($pick((string) $topicX)['errors']['topic'] ?? '') === 'Topic: pick one of the listed choices.'
		&& ($pick('999999999')['errors']['topic'] ?? '') === 'Topic: pick one of the listed choices.'
		&& ($pick('x')['errors']['topic'] ?? '') === 'Topic: pick one of the listed choices.');
	$check('one_of: required and left empty: "choose one."', ($pick('')['errors']['topic'] ?? '') === 'Topic: choose one.');
	$noList = $oneOf;
	$noList['fields']['topic']['rules'] = ['required' => true];
	$threw = '';

	try
		{
		$run($noList, ['f_title' => 'ok', 'f_topic' => (string) $topicA], 'UTC', 'site', null, $w);
		}
	catch (\LogicException $e)
		{
		$threw = $e->getMessage();
		}

	$check('one_of: an id column with no `one_of` is refused (a person fills it only from a list)', str_contains($threw,
		'can fill it only from a list'), $threw);

	// ------------------------------------------------- 19e: the feeds
	// Lines so far: zqpp.note.added in P1 (feed, see zqpp.board.see);
	// zqpp.note.changed, .marked and .removed in P2 (only the first a feed
	// line, see project.view); the topic's, the task's and E's purge with no
	// project or in P1; core's module.row_restored in P2, .row_purged in P1.
	$f1 = $feedActs($deps->feed()->project($p1));
	$check('feed: P1\'s feed holds the `feed` line of the add in P1 (Olive holds its `see` there); not E\'s removal nor its purge', in_array(
		'zqpp.note.added', $f1, true) && !in_array('zqpp.note.removed', $f1, true) && !in_array('module.row_purged', $f1, true), json_encode($f1));
	$f2 = $feedActs($deps->feed()->project($p2));
	$check('feed: P2\'s holds the change (a feed line held to core\'s project.view); not the set, the remove, nor core\'s restore (Site log'
		. ' only)', in_array('zqpp.note.changed', $f2, true) && !in_array('zqpp.note.marked', $f2, true) && !in_array('zqpp.note.removed', $f2, true)
		&& !in_array('module.row_restored', $f2, true), json_encode($f2));
	$f2 = $feedActs($deps->feed()->project($p2, ['all' => true]));
	$check('feed: "Show everything" (log.view) still leaves out a module line without `feed`', in_array('zqpp.note.changed', $f2, true)
		&& !in_array('zqpp.note.marked', $f2, true) && !in_array('zqpp.note.removed', $f2, true), json_encode($f2));
	$h = $feedActs($deps->feed()->home());
	$check('feed: the home feed has both feed lines and no other module line', in_array('zqpp.note.added', $h, true)
		&& in_array('zqpp.note.changed', $h, true) && array_values(array_filter($h, static fn (string $a): bool => str_starts_with($a, 'zqpp.')
		&& !in_array($a, ['zqpp.note.added', 'zqpp.note.changed'], true))) === [], json_encode($h));
	$s = $feedActs($deps->feed()->site(['lines' => 200]));
	$check('Site log: every module line, and core\'s restore and purge lines, are there', array_diff(['zqpp.note.added', 'zqpp.note.changed',
		'zqpp.note.marked', 'zqpp.note.removed', 'zqpp.topic.added', 'zqpp.task.added', 'module.row_restored', 'module.row_purged'], $s) === [],
		json_encode($s));
	$req = (new Request('GET', '/projects/' . $p1 . '/activity', [], [], ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '192.0.2.10',
		'HTTP_USER_AGENT' => 'm1-posts'], [], $appUrl))->withRouteParams(['id' => (string) $p1]);
	$r = $hit(static fn (): Response => feed_project($req, $deps));
	$check('feed: P1\'s Activity page reads the module\'s words ("added the note"), the thing\'s name escaped', $r['status'] === 200
		&& str_contains($r['body'], 'added the note') && str_contains($r['body'], '&lt;there&gt;') && !str_contains($r['body'], '<there>'),
		$r['thrown']);

	// ------------------------------------------------------------- after
	[$n0, $t0, $c0] = array_map('intval', explode('/', $before[0]));
	$check('written in all: two notes added (one in the background, step 25f), one removed at once, one deleted for good (A binned and'
		. ' restored), one task, one topic; twelve log lines (add, add, change, set, add, two removes, restore, a remove to the bin, a'
		. ' delete for good, and the background add and set; the changes that changed nothing, and every refusal, wrote none)',
		$rows() === $n0 . '/' . ($t0 + 1) . '/' . ($c0 + 1) && $logged() === $before[1] + 12, json_encode([[$rows(), $logged()], $before]));
	$check('no fault was counted while drawing', $pts->faults() === [], implode(' | ', $pts->faults()));

	// ---------------------------------- 19e: off, then on again (new requests)
	$switch = $pdo->prepare('UPDATE account_modules SET off_at = :o WHERE account_id = :a AND module_id = :m');
	$switch->execute(['o' => gmdate('Y-m-d H:i:s'), 'a' => $accountId, 'm' => AM_MODULE]);
	$Off = $as($owner)->get(Deps::class);
	$check('off: the module\'s feed line leaves P1\'s feed', !in_array('zqpp.note.added', $feedActs($Off->feed()->project($p1)), true));
	$check('off: its binned rows leave the Bin page, and stay in the bin (nothing is deleted)', $Off->moduleBin()->list($p1) === []
		&& ($noteRow($rowD)['deleted_at'] ?? null) !== null);
	$switch->execute(['o' => null, 'a' => $accountId, 'm' => AM_MODULE]);
	$check('on again: the line is back', in_array('zqpp.note.added', $feedActs($as($owner)->get(Deps::class)->feed()->project($p1)), true));

	// Mel's checks read the row as it was set up.
	$pdo->prepare('UPDATE m_zqpp_note SET title = :t, score = :s, done = 1, opens = :o, proj = :p, deleted_at = NULL, deleted_by_id = NULL'
		. ' WHERE id = :i')->execute(['t' => 'Essay <one>', 's' => '2.5000', 'o' => '2026-11-02 00:30:00', 'p' => $p1, 'i' => $rowA]);

	// ================================== the children (one reader each)
	$kids  = $lastLog();
	$words = ['Words of Mel', 'Mel changed', 'Added by Mel', 'Words of Pia', 'Words of Stu', 'Words of Sam', 'Words elsewhere'];
	$child('member', ['account' => $accountId, 'mods' => $mods, 'mel' => $mel, 'p1' => $p1, 'rowA' => $rowA, 'rowB' => $rowB,
		'rowD' => $rowD, 'owned' => ['who' => 'Mel (her own rows)', 'why' => 'her own entry', 'words' => $words, 'see' => ['Words of Mel'],
		'rows' => [[$entMel, 200, 'hers'], [$entPia, 404, 'Pia\'s: Mel is responsible for nobody']],
		'posts' => [[$entMel, 'Mel changed', 303, 'her own row']],
		'add' => ['words' => 'Added by Mel', 'person' => $sam]]]);
	$child('owned', ['account' => $accountId, 'mods' => $mods, 'user' => $pia, 'feed' => $p1, 'owned' => ['who' => 'Pia (responsible for Mel)',
		'why' => 'her own entry and both of Mel\'s', 'words' => $words, 'see' => ['Mel changed', 'Added by Mel', 'Words of Pia'],
		'rows' => [[$entMel, 200, 'Mel\'s: she is responsible for Mel'], [$entStu, 404, 'Stu\'s']],
		'posts' => [[$entMel, 'Pia was here', 403, 'Mel\'s row, which she sees: `rows own` is the owner\'s alone']]]]);
	$child('owned', ['account' => $accountId, 'mods' => $mods, 'user' => $stu, 'owned' => ['who' => 'Stu (a stranger)',
		'why' => 'his own entry', 'words' => $words, 'see' => ['Words of Stu'],
		'rows' => [[$entStu, 200, 'his'], [$entMel, 404, 'Mel\'s: not his, nor anyone\'s he is responsible for']],
		'posts' => [[$entMel, 'Stu was here', 404, 'a row he may not see']]]]);
	$child('owned', ['account' => $accountId, 'mods' => $mods, 'user' => $sam, 'owned' => ['who' => 'Sam (see all)',
		'why' => 'every entry of this account', 'words' => $words, 'see' => ['Mel changed', 'Added by Mel', 'Words of Pia', 'Words of Stu',
		'Words of Sam'], 'rows' => [[$entStu, 200, 'Stu\'s: see all'], [$entOther, 404, 'another account\'s']],
		'posts' => [[$entStu, 'Sam was here', 403, 'Stu\'s row, which he sees: `rows own` is the owner\'s alone']]]]);

	// What the children wrote: Mel's change and her add, nothing else.
	$entryRow = static function (string $where, array $params) use ($pdo): ?array
		{
		$s = $pdo->prepare('SELECT id, person_id, words FROM m_zqpp_entry WHERE ' . $where);
		$s->execute($params);
		$row = $s->fetch(\PDO::FETCH_ASSOC);

		return is_array($row) ? $row : null;
		};
	$added = $entryRow('account_id = :a AND words = :w', ['a' => $accountId, 'w' => 'Added by Mel']);
	$check('owned (add): Mel\'s new entry is hers, though the form sent Sam as its person (the site sets person_id)', $added !== null
		&& (int) $added['person_id'] === $mel, json_encode($added));
	$now = array_map(static fn (int $id): string => (string) ($entryRow('id = :i', ['i' => $id])['words'] ?? ''), [$entMel, $entPia, $entStu,
		$entSam]);
	$check('owned: Mel\'s change was saved; Pia\'s, Stu\'s and Sam\'s refused changes left every row as it was', $now === ['Mel changed',
		'Words of Pia', 'Words of Stu', 'Words of Sam'], json_encode($now));
	$wrote = array_values(array_filter($linesAfter($kids), static fn (array $l): bool => str_starts_with((string) $l['action'], 'zqpp.')
		|| str_starts_with((string) $l['action'], 'module.')));
	$check('owned: the children wrote two lines, both Mel\'s: the change (from, to; no project, an owned table has none here) and the add'
		. ' (its words), each named by `shows`; no refusal (the bin\'s 403s included) wrote any', count($wrote) === 2
		&& $wrote[0] === ['actor' => $mel, 'for' => null, 'action' => 'zqpp.entry.changed', 'type' => 'zqpp_entry', 'id' => $entMel,
		'name' => 'Mel changed', 'project' => null, 'details' => ['words' => ['from' => 'Words of Mel', 'to' => 'Mel changed']]]
		&& $wrote[1]['action'] === 'zqpp.entry.added' && $wrote[1]['actor'] === $mel && $wrote[1]['id'] === (int) ($added['id'] ?? 0)
		&& $wrote[1]['name'] === 'Added by Mel' && $wrote[1]['details'] === ['words' => 'Added by Mel'], json_encode($wrote));
	$check('bin: the row Mel could not restore or delete is still in P1\'s bin', ($noteRow($rowD)['deleted_at'] ?? null) !== null);
	}
catch (\Throwable $e)
	{
	$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}
finally
	{
	$clear($pdo);

	foreach ($accountIds as $id)
		{
		bfm_selftest_purge($pdo, $id);
		$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $id]);
		}

	@unlink($basePath . '/storage/cache/modules/' . AM_MODULE . '.json');
	$rmTree($basePath . '/storage/cache/sheets/' . AM_MODULE);
	$rmTree($basePath . '/public/modules/' . AM_MODULE);
	$rmTree($tmp);
	}

echo 'AM ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
