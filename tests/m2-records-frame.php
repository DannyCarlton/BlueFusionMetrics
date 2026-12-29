<?php
declare(strict_types=1);

/**
 * M2 self-test, section RA (M2 Part 8 steps 8a and 8b; M2-P8-QUESTIONS-PROPOSED.md's
 * "Done either way" and Q5 A, Q6 A): Homeschool Records' frame and a day's
 * line, the real files in
 * modules-src/hsrecords/ (0.2.0) uploaded under the throwaway id zqrs, with
 * modules-src/learn/ (1.0.0), which it needs, under zqrl
 * (modules-src/hsrecords.md), through the Modules page's service and the real
 * pages, in a family's account of its own. Check names start RA, then the
 * stage.
 *
 * The family: Mia (the Owner, lead of the School year), Abe and Bea (her
 * children, contributors there), Ola (in the account, in no project). The
 * School year is a project of Records' kind; Garden a plain project Mia leads.
 *
 *   accept  (Mia) both copies accepted, Learning first, and switched on; the
 *           kind "School year" offered
 *   set     (Mia) the Records tab: no dates yet and the set form; the dates
 *           set (303, one row, logged)
 *   shown   (Mia) the dates shown, long form, with a link to the year's
 *           page, and no form; a second set 404, still one row; the tab on a
 *           plain project 404
 *   kid     (Abe) the Records tab shows the dates and no form; the year's
 *           page opens with no change form; a crafted set and a crafted
 *           change refused, nothing changed
 *   change  (Mia) the year's page with its change form; the last day
 *           changed (303, logged); a missing first day refused (422)
 *   out     (Ola, in no project) the Records tab 404
 *   press   (Mia) Abe and Bea listed as not on Records yet, not Mia; one
 *           press: two lines, each the child's (Q6 A)
 *   mark    (Mia) a day form beside each line and no name list; Abe's
 *           today, 3.5 hours, saved as his (a crafted f_pupil ignored),
 *           logged "for" him; the top bar's Help opens the keeper's topic
 *           (U1 Part 8a)
 *   kidday  (Abe) his own line only, with today's hours; his own day for
 *           another date beside his line, his; the same date again refused
 *           (`once pupil, on`); a crafted day beside Bea's line 404; This
 *           week and Days list his days only; on the Records tab and Days,
 *           the top bar's Help opens his own topic, Your school days (U1 Part
 *           8a: module.json `help` `pages` names both, the reader's own first)
 *   week    (Mia) This week lists each child's days of this week; a day's
 *           page with the change and bin forms; Bea's page 404 for Abe is
 *           checked in kidday
 *   hpress  (Mia, on Reading, a Course inside the year; step 8b2, P8-Q7 A to
 *           Q9 A) the Hours tab, a page on Learning's kind: 404 on the year
 *           and on Garden; Abe and Bea listed by the Course's own button
 *           (not the year's); one press, two hours lines
 *   hmark   (Mia) an hours form beside each line, no name list; Abe's 1.5
 *           hours today saved as his
 *   hkid    (Abe) his own line only, with his 1.5 hours; his own hours for
 *           another day saved; the same day again refused (422); a crafted
 *           post beside Bea's line 404
 *   htotal  (Mia) Abe's total, 2.5 hours in all; Bea's 0
 *   outside (Mia; step 8c) Bea's day on 2027-07-01, after the year's last
 *           day, saved (kept, not refused)
 *   totals  (Mia) the Records tab's "This school year so far": Abe 2 days,
 *           5.5 hours, Reading 2.5 hours; Bea 1 day (the one outside), 2
 *           hours, Reading 0 hours; the Days tab lists Bea's day apart,
 *           "outside this school year", and none of Abe's
 *   kidtot  (Abe) his own totals row only
 *   gpress  (Mia; steps 8d and 8e) Records' press on School year 2025-26
 *           (Abe's line); Learning's own presses on Reading and Math (in
 *           2026-27) and Art (in 2025-26)
 *   grade   (Mia) Abe's final grades through Learning's gradebook: Reading
 *           A (1 credit), Art B (0.5)
 *   summary (Abe) the Year summary tab: his days and hours, then Math (not
 *           graded yet) and Reading (2.5 hours, A, 1), by name; nothing of
 *           Bea's; a link to the Transcript
 *   psum    (Mia) the parent's view: each child's days and hours, no
 *           courses table, the way to act for a child
 *   forabe  (Mia acting for Abe) the Year summary and the Transcript are
 *           Abe's, exactly as he sees them
 *   trans   (Abe) the Transcript (a site page): his name; 2025-26 (no
 *           dates, 0 days, Art B 0.5) and 2026-27 (its dates, 2 days, 5.5
 *           hours, Math not graded yet, Reading A 1); credits in all 1.5
 *   regrade (Mia) Reading's final grade changed to A- on Learning's own
 *           page
 *   trans2  (Abe) the Transcript and the Year summary show A- at once
 *           (read when drawn, no copy); credits in all still 1.5
 *   sibling (Bea) her own Transcript and Year summary only: 2026-27, Math
 *           and Reading not graded yet, 1 day, credits 0; nothing of Abe's
 *           or of Art; a query naming Abe changes nothing; Abe's final
 *           grade's page 403, his day's page 404
 *   ola     (Ola, in no project) the Transcript opens with no year; the
 *           Year summary 404
 *
 * Run by bin/m2-selftest.php (part 4) in a process of its own; prints FAIL
 * lines and, last, "RA <passed> <failed>". One child is one stage. Everything
 * is removed at the end, and anything a crashed run left is removed first.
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

const RA_PASSWORD = 'Right-pass-m2p8a-ra';
const RA_LEARN    = 'zqrl';
const RA_ID       = 'zqrs';
const RA_BAD      = 'zqrb';
const RA_BADH     = 'zqrh';

$stages = ['accept', 'set', 'shown', 'kid', 'change', 'out', 'press', 'mark', 'kidday', 'week', 'hpress', 'hmark', 'hkid', 'htotal',
	'outside', 'totals', 'kidtot', 'gpress', 'grade', 'summary', 'psum', 'forabe', 'trans', 'regrade', 'trans2', 'sibling', 'ola'];
$mode   = (string) ($argv[1] ?? 'main');

if ($mode !== 'main' && !in_array($mode, $stages, true))
	{
	echo 'usage: m2-records-frame.php [' . implode('|', $stages) . " <context file>]\n";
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
	echo '  FAIL  RA ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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

/**
 * modules-src/<module>/ copied to $dir with its id rewritten, as section LA
 * copies Learning: `"<id>"`, `<id>.`, `<id>_` and `/<id>/` in module.json and
 * every .cbs. Records' `needs` names Learning by its id, so `"learn"` is
 * rewritten in its copy too.
 */
$copyAs = static function (string $module, string $id, string $dir) use ($basePath): int
	{
	$src  = $basePath . DIRECTORY_SEPARATOR . 'modules-src' . DIRECTORY_SEPARATOR . $module;
	$n    = 0;
	$from = ['"' . $module . '"', $module . '.', $module . '_', '/' . $module . '/', '"learn"', 'learn_', 'learn.', 'help:' . $module . '/', 'help:learn/'];
	$to   = ['"' . $id . '"', $id . '.', $id . '_', '/' . $id . '/', '"' . RA_LEARN . '"', RA_LEARN . '_', RA_LEARN . '.', 'help:' . $id . '/', 'help:' . RA_LEARN . '/'];
	$it   = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));

	foreach ($it as $f)
		{
		$rel  = substr($f->getPathname(), strlen($src) + 1);
		$out  = $dir . DIRECTORY_SEPARATOR . $rel;
		$text = (string) file_get_contents($f->getPathname());

		if (preg_match('/\.(json|cbs|md)\z/', $rel) === 1)
			{
			$text = str_replace($from, $to, $text);
			}

		if (!is_dir(dirname($out)))
			{
			mkdir(dirname($out), 0775, true);
			}

		file_put_contents($out, $text);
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
	$new      = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-records-frame');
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
		echo 'RA-' . $mode . " 0 1\n";
		exit(1);
		}

	$mods = (string) $ctx['mods'];
	$run  = (array) $ctx['run'];
	$a    = (int) $run['account'];

	try
		{
		if ($mode === 'accept')
			{
			foreach ([RA_LEARN => 'learn 1.0.0', RA_ID => 'hsrecords 1.0.0'] as $id => $what)
				{
				$why  = '';
				$done = null;
				$on   = false;

				try
					{
					$done = $admin($as($a, (int) $run['user'], $mods), $a)->accept($id, RA_PASSWORD, '192.0.2.10');
					$on   = $admin($as($a, (int) $run['user'], $mods), $a)->switchOn($id);
					}
				catch (\Throwable $e)
					{
					$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
					}

				$check('accept: the Modules page\'s service accepts modules-src/' . $what . ' (as ' . $id . ') and switches it on',
					($done['id'] ?? '') === $id && $on === true, $why !== '' ? $why : json_encode($done));
				}

			// Step 8e (8b2's open check): a page's `kinds` naming a kind the needed module does not bring.
			$why = '';

			try
				{
				$admin($as($a, (int) $run['user'], $mods), $a)->accept(RA_BAD, RA_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('accept: a copy whose Hours page names `' . RA_LEARN . '_nothing` refused at upload: Learning brings no such kind',
				str_contains($why, '`pages` `hours`: `kinds` names `' . RA_LEARN . '_nothing`, and `' . RA_LEARN . '` (a module this one needs) brings'
				. ' no such kind. It brings: ' . RA_LEARN . '_course.'), $why);

			$why = '';

			try
				{
				$admin($as($a, (int) $run['user'], $mods), $a)->accept(RA_BADH, RA_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				// ModuleRefused holds every fault in its `faults` property; the message is the first.
				$why = $e->getMessage() . ($e instanceof \Bfm\Core\Modules\ModuleRefused ? ' | ' . implode(' | ', $e->faults) : '');
				}

			$check('accept (U1 Part 6c): a copy whose help has a file in no group and a help: link to no topic refused at upload, naming both',
				str_contains($why, RA_BADH . '/help/stray.md is in no group of module.json\'s `help`.')
				&& str_contains($why, '[...](help:nothere) names no topic of the site\'s own help.'), $why);

			// U1 Part 6c: both modules' help as the help pages read it (HelpService::books(): drawn manifests, each help/ folder).
			$reg = $as($a, (int) $run['user'], $mods)->get(ModuleRegistry::class);
			$mf  = $reg->drawnManifests();
			$dirOf = [];

			foreach ($reg->drawn() as $m)
				{
				$dirOf[(string) $m['id']] = rtrim((string) $m['dir'], '/\\') . '/help';
				}

			foreach ([RA_LEARN => 13, RA_ID => 9] as $id => $want)
				{
				$topics = [];

				foreach ((array) ($mf[$id]['help']['groups'] ?? []) as $g)
					{
					array_push($topics, ...$g['topics']);
					}

				$missing = array_values(array_filter($topics, static fn (string $t): bool => !is_file(($dirOf[$id] ?? '') . '/' . $t . '.md')));
				$check('accept (U1 Part 6c): ' . $id . '\'s help has its ' . $want . ' topics, each file there, and a topic for every page',
					count($topics) === $want && $missing === [] && count($mf[$id]['help']['pages'] ?? []) === count($mf[$id]['pages'] ?? []),
					json_encode(['topics' => count($topics), 'missing' => $missing, 'help pages' => count($mf[$id]['help']['pages'] ?? []),
					'pages' => count($mf[$id]['pages'] ?? [])]));
				}

			$on = $as($a, (int) $run['user'], $mods)->get(ModuleKinds::class)->on();
			$check('accept: the kind "School year" (' . RA_ID . '_year, Records\') is on for the account, with its level "Task"',
				($on[RA_ID . '_year']['label'] ?? '') === 'School year' && ($on[RA_ID . '_year']['module'] ?? '') === RA_ID
				&& array_column($on[RA_ID . '_year']['levels'] ?? [], 'name') === ['Task'], json_encode($on[RA_ID . '_year'] ?? array_keys($on)));
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';

			$c    = $as($a, (int) $run['user'], $mods, isset($run['for']) ? (int) $run['for'] : null);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$Y    = (int) $ctx['year'];
			$G    = (int) $ctx['garden'];

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-records-frame'];
			$req    = static function (string $method, int $p, string $path, array $post = []) use ($app, $server): Request
				{
				return (new Request($method, '/projects/' . $p . '/' . RA_ID . '/' . $path, [], $post, ['REQUEST_METHOD' => $method] + $server, [], $app))
					->withRouteParams(['id' => (string) $p, 'module' => RA_ID, 'path' => $path]);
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
			$get   = static fn (string $path, ?int $p = null): array => $hit(static fn (): Response => module_page_project($req('GET', $p ?? $Y, $path), $deps));
			$post  = static fn (string $path, string $action, array $fields): array => $hit(static fn (): Response => module_post_project($req('POST', $Y,
				$path, [ModuleForms::ACTION_FIELD => $action, ModuleForms::OCCURRENCE_FIELD => '1'] + $fields), $deps));
			$plain = static fn (array $r): string => trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($r['body']),
				ENT_QUOTES | ENT_HTML5, 'UTF-8')));
			$text  = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' ' . substr($plain($r), 0, 700);
			$rows  = static function (string $sql, array $p = []) use ($pdo): array
				{
				$s = $pdo->prepare($sql);
				$s->execute($p);

				return $s->fetchAll(\PDO::FETCH_ASSOC);
				};
			$years = static fn (): array => $rows('SELECT id, first_day, last_day, school_year, added_by_id FROM m_' . RA_ID . '_year'
				. ' WHERE account_id = ? ORDER BY id', [$a]);
			$logs  = static fn (string $action): array => $rows('SELECT actor_user_id, project_id FROM activity_log WHERE account_id = ? AND action = ?'
				. ' ORDER BY id', [$a, $action]);
			/** The top bar's Help link, with the site's base taken off (U1 Part 8a), or null. */
			$helpOf = static function (array $r): ?string
				{
				if (preg_match('~class="nav-link site-help" href="([^"]+)"~', $r['body'], $m) !== 1)
					{
					return null;
					}

				$href = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
				$at   = strpos($href, '/help');

				return $at === false ? $href : substr($href, $at);
				};
			$form  = static fn (array $r, string $action): bool => str_contains($r['body'], 'name="' . ModuleForms::ACTION_FIELD . '" value="' . $action . '"');

			if ($mode === 'set')
				{
				$r = $get('records');
				$check('set: the Records tab (200) says the year has no dates yet, with the set form', $r['status'] === 200
					&& str_contains($plain($r), 'This school year has no first and last day yet.') && $form($r, 'set_year'), $text($r));

				$r = $post('records', 'set_year', ['f_first_day' => '2026-08-17', 'f_last_day' => '2027-05-28']);
				$y = $years();
				$check('set: the dates saved: 303, one row for this year, Mia\'s', $r['status'] === 303 && count($y) === 1
					&& (int) $y[0]['school_year'] === $Y && (string) $y[0]['first_day'] === '2026-08-17' && (string) $y[0]['last_day'] === '2027-05-28'
					&& (int) $y[0]['added_by_id'] === (int) $run['user'], $text($r) . ' ' . json_encode($y));
				$check('set: ... logged once, in the School year', count($logs(RA_ID . '.year.set')) === 1
					&& (int) ($logs(RA_ID . '.year.set')[0]['project_id'] ?? 0) === $Y, json_encode($logs(RA_ID . '.year.set')));
				}
			elseif ($mode === 'shown')
				{
				$y = $years();
				$r = $get('records');
				$p = $plain($r);
				$check('shown: the tab now shows them, long form, with a link to the year\'s page, and no set form', $r['status'] === 200
					&& str_contains($p, 'This school year runs from Monday, Aug 17, 2026 to Friday, May 28, 2027.')
					&& str_contains($r['body'], 'href="./records/year/' . (int) ($y[0]['id'] ?? 0) . '"') && !$form($r, 'set_year'), $text($r));

				$r = $post('records', 'set_year', ['f_first_day' => '2026-09-01', 'f_last_day' => '2027-06-01']);
				$check('shown: a second set 404 (no form drawn), still one row', $r['status'] === 404 && count($years()) === 1, $text($r));

				$r = $get('records', $G);
				$check('shown: the Records tab on a plain project 404', $r['status'] === 404, $text($r));
				}
			elseif ($mode === 'kid')
				{
				$Yr = (int) ($years()[0]['id'] ?? 0);
				$r  = $get('records');
				$check('kid: Abe sees the dates on the Records tab, and no form', $r['status'] === 200
					&& str_contains($plain($r), 'This school year runs from Monday, Aug 17, 2026') && !$form($r, 'set_year'), $text($r));
				$r = $get('records/year/' . $Yr);
				$check('kid: ... the year\'s page opens for him, with no change form', $r['status'] === 200
					&& str_contains($plain($r), 'From Monday, Aug 17, 2026 to Friday, May 28, 2027.') && !$form($r, 'change_year'), $text($r));
				$before = $years();
				$r1 = $post('records/year/' . $Yr, 'change_year', ['f_first_day' => '2026-01-01', 'f_last_day' => '2026-01-02']);
				$r2 = $post('records', 'set_year', ['f_first_day' => '2026-01-01', 'f_last_day' => '2026-01-02']);
				$check('kid: a crafted change 403 and a crafted set refused; nothing changed', $r1['status'] === 403
					&& in_array($r2['status'], [403, 404], true) && $years() === $before, $text($r1) . ' | ' . $text($r2));
				}
			elseif ($mode === 'change')
				{
				$Yr = (int) ($years()[0]['id'] ?? 0);
				$r  = $get('records/year/' . $Yr);
				$check('change: the year\'s page shows Mia its change form', $r['status'] === 200 && $form($r, 'change_year'), $text($r));
				$r = $post('records/year/' . $Yr, 'change_year', ['f_first_day' => '2026-08-17', 'f_last_day' => '2027-06-04']);
				$y = $years();
				$check('change: the last day changed (303), still one row, logged', $r['status'] === 303 && count($y) === 1
					&& (string) $y[0]['last_day'] === '2027-06-04' && count($logs(RA_ID . '.year.changed')) === 1, $text($r) . ' ' . json_encode($y));
				$r = $post('records/year/' . $Yr, 'change_year', ['f_first_day' => '', 'f_last_day' => '2027-06-05']);
				$check('change: a missing first day refused (422), nothing changed', $r['status'] === 422 && (string) $years()[0]['last_day'] === '2027-06-04',
					$text($r));
				}
			elseif ($mode === 'out')
				{
				$r = $get('records');
				$check('out: Ola, in no project, gets 404 for the Records tab', $r['status'] === 404, $text($r));
				}
			else
				{
				// Step 8b: a day's line per child (Q6 A), the week (Q5 A).
				$K       = (array) $ctx['kids'];
				$today   = \Bfm\Core\Modules\ModulePoints::today('America/Chicago');
				$other   = (new \DateTimeImmutable($today['day']))->modify('-1 day')->format('Y-m-d');
				$lines   = static fn (): array => $rows('SELECT id, pupil, person_id, added_by_id FROM m_' . RA_ID . '_student WHERE account_id = ?'
					. ' ORDER BY id', [$a]);
				$days    = static fn (): array => $rows('SELECT id, student, pupil, person_id, `on`, hours, note FROM m_' . RA_ID . '_day'
					. ' WHERE account_id = ? ORDER BY id', [$a]);
				$lineOf  = static function (int $kid) use ($lines): int
					{
					foreach ($lines() as $l)
						{
						if ((int) $l['pupil'] === $kid)
							{
							return (int) $l['id'];
							}
						}

					return 0;
					};
				$beside  = static fn (string $path, string $action, array $fields, int $line): array => $hit(static fn (): Response => module_post_project(
					$req('POST', $Y, $path, [ModuleForms::ACTION_FIELD => $action, ModuleForms::OCCURRENCE_FIELD => '1',
					ModuleForms::BESIDE_FIELD => (string) $line] + $fields), $deps));

				if ($mode === 'press')
					{
					$r = $get('records');
					$check('press: the Records tab says no child keeps records yet, and lists Abe and Bea, not Mia', $r['status'] === 200
						&& str_contains($plain($r), 'No child keeps records here yet.')
						&& str_contains($plain($r), "Not listed yet, each holding \u{201C}Write my own day\u{201D} here (2): Abe Home, Bea Home."), $text($r));
					$r = $hit(static fn (): Response => module_post_project($req('POST', $Y, 'records', [ModuleForms::PART_FIELD => 'add_members']), $deps));
					$l = $lines();
					$check('press: one press, 303; two lines, each the child\'s own', $r['status'] === 303 && count($l) === 2
						&& array_map(static fn (array $x): array => [(int) $x['pupil'], (int) $x['person_id']], $l)
						=== [[(int) $K['abe'], (int) $K['abe']], [(int) $K['bea'], (int) $K['bea']]], $text($r) . ' ' . json_encode($l));
					}
				elseif ($mode === 'mark')
					{
					$c->get(\Bfm\Core\Http\CurrentRoute::class)->set('module.project.path', ['id' => (string) $Y, 'module' => RA_ID, 'path' => 'records']);
					$r = $get('records');
					$check('mark: the Records tab\'s Help link opens the keeper\'s topic, ' . RA_ID . '/recording-days (U1 Part 8a)',
						$helpOf($r) === '/help/' . RA_ID . '/recording-days?p=' . $Y, (string) $helpOf($r));
					$check('mark: a day form beside each line, no name list, no own-day form for Mia', $r['status'] === 200
						&& substr_count($r['body'], 'value="add_day"') === 2 && !str_contains($r['body'], 'value="my_day"')
						&& !str_contains($r['body'], 'name="' . ModuleForms::FIELD_PREFIX . 'pupil"'), $text($r));
					$r = $beside('records', 'add_day', ['f_on' => $today['day'], 'f_hours' => '3.5', 'f_note' => 'Reading and sums',
						'f_pupil' => (string) $K['bea']], $lineOf((int) $K['abe']));
					$d = $days();
					$check('mark: Abe\'s today saved as his, 3.5 hours (a crafted f_pupil ignored)', $r['status'] === 303 && count($d) === 1
						&& (int) $d[0]['pupil'] === (int) $K['abe'] && (int) $d[0]['person_id'] === (int) $K['abe']
						&& (int) $d[0]['student'] === $lineOf((int) $K['abe']) && (string) $d[0]['on'] === $today['day'] && (float) $d[0]['hours'] === 3.5,
						$text($r) . ' ' . json_encode($d));
					$fl = $rows('SELECT actor_user_id, details FROM activity_log WHERE account_id = ? AND action = ?', [$a, RA_ID . '.day.added']);
					$check('mark: logged by Mia, "for" Abe', count($fl) === 1 && (int) $fl[0]['actor_user_id'] === (int) $run['user']
						&& (int) (json_decode((string) $fl[0]['details'], true)['for_person'] ?? 0) === (int) $K['abe'], json_encode($fl));
					}
				elseif ($mode === 'kidday')
					{
					$route = $c->get(\Bfm\Core\Http\CurrentRoute::class);
					$route->set('module.project.path', ['id' => (string) $Y, 'module' => RA_ID, 'path' => 'records']);
					$r = $get('records');
					$p = $plain($r);
					$check('kidday: the Records tab\'s Help link opens his own topic, ' . RA_ID . '/my-days (U1 Part 8a)',
						$helpOf($r) === '/help/' . RA_ID . '/my-days?p=' . $Y, (string) $helpOf($r));
					$check('kidday: Abe sees his own line only, with today\'s 3.5 hours, and his own-day form beside it, not the keeper\'s', $r['status'] === 200
						&& str_contains($p, 'Abe Home today: 3.5 hours.') && !str_contains($p, 'Bea Home') && !str_contains($r['body'], 'value="add_day"')
						&& substr_count($r['body'], 'value="my_day"') === 1, $text($r));
					$before = count($days());
					$r = $beside('records', 'my_day', ['f_on' => $other, 'f_hours' => '2', 'f_note' => ''], $lineOf((int) $K['abe']));
					$d = $days();
					$check('kidday: his own day for ' . $other . ' saved, his', $r['status'] === 303 && count($d) === $before + 1
						&& (int) end($d)['pupil'] === (int) $K['abe'] && (int) end($d)['person_id'] === (int) $K['abe'], $text($r) . ' ' . json_encode($d));
					$r = $beside('records', 'my_day', ['f_on' => $today['day'], 'f_hours' => '1', 'f_note' => ''], $lineOf((int) $K['abe']));
					$check('kidday: the same date again refused (422, `once pupil, on`), nothing added', $r['status'] === 422 && count($days()) === $before + 1,
						$text($r));
					$r = $beside('records', 'my_day', ['f_on' => '2026-10-01', 'f_hours' => '1', 'f_note' => ''], $lineOf((int) $K['bea']));
					$check('kidday: a crafted day beside Bea\'s line 404, nothing added', $r['status'] === 404 && count($days()) === $before + 1, $text($r));
					$own = (int) end($d)['id'];
					$route->set('module.project.path', ['id' => (string) $Y, 'module' => RA_ID, 'path' => 'records/day/' . $own]);
					$r = $get('records/day/' . $own);
					$check('kidday: his own day\'s page: his change form, and no bin heading or Remove (U1 decisions item 8)', $r['status'] === 200
						&& !str_contains($plain($r), 'Put it in the bin') && !str_contains($r['body'], 'value="remove_day"')
						&& str_contains($r['body'], 'value="change_my_day"'), $text($r));
					$check('kidday: ... and its Help link opens Your school days', $helpOf($r) === '/help/' . RA_ID . '/my-days?p=' . $Y, (string) $helpOf($r));
					$route->set('module.project.path', ['id' => (string) $Y, 'module' => RA_ID, 'path' => 'records/days']);
					$r = $get('records/days');
					$check('kidday: ... and so does Days\'s', $helpOf($r) === '/help/' . RA_ID . '/my-days?p=' . $Y, (string) $helpOf($r));
					$check('kidday: Days lists his two days, oldest first, and nothing of Bea\'s', $r['status'] === 200
						&& substr_count($r['body'], 'href="./day/') === 2 && !str_contains($plain($r), 'Bea Home')
						&& (int) strpos($r['body'], 'day/' . (int) end($d)['id'] . '"') < (int) strpos($r['body'], 'day/' . (int) $d[0]['id'] . '"'), $text($r));
					}
				elseif ($mode === 'week')
					{
					$r = $get('records/week');
					$p = $plain($r);
					$inWeek = $other >= $today['week_start'] ? 2 : 1;
					$check('week: This week names the week and lists Abe\'s ' . $inWeek . ' day(s) of it, under Abe; Bea has none', $r['status'] === 200
						&& str_contains($p, 'Monday ' . $today['week_start'] . ' to Sunday ' . $today['week_end'] . '.')
						&& substr_count($r['body'], 'href="./day/') === $inWeek && str_contains($p, 'Abe Home') && str_contains($p, 'Bea Home')
						&& str_contains($p, '3.5 hours. Reading and sums'), $text($r));
					$first = (int) ($days()[0]['id'] ?? 0);
					$r = $get('records/day/' . $first);
					$check('week: a day\'s page for Mia: the change and bin forms, not the child\'s', $r['status'] === 200
						&& $form($r, 'change_day') && !$form($r, 'change_my_day') && str_contains($plain($r), 'Abe Home'), $text($r));
					}
				elseif (in_array($mode, ['outside', 'totals', 'kidtot'], true))
					{
					// Step 8c: totals by year and by course; a day outside the year listed apart.
					$totals = static function (array $r): array
						{
						preg_match_all('~<tr><th>([^<]*)</th><td class="records-days-total">(.*?)</td><td class="records-hours-total">(.*?)</td>'
							. '<td class="records-by-course">(.*?)</td></tr>~s', $r['body'], $m, PREG_SET_ORDER);

						return array_map(static fn (array $x): string => trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(
							str_replace('</li>', '; ', $x[1] . '|' . $x[2] . '|' . $x[3] . '|' . $x[4])), ENT_QUOTES | ENT_HTML5, 'UTF-8'))), $m);
						};

					if ($mode === 'outside')
						{
						$before = count($days());
						$r = $beside('records', 'add_day', ['f_on' => '2027-07-01', 'f_hours' => '2', 'f_note' => 'Summer reading'], $lineOf((int) $K['bea']));
						$d = $days();
						$check('outside: Bea\'s day on 2027-07-01, after the year\'s last day, kept (303), hers', $r['status'] === 303
							&& count($d) === $before + 1 && (int) end($d)['pupil'] === (int) $K['bea'] && (string) end($d)['on'] === '2027-07-01',
							$text($r) . ' ' . json_encode($d));
						}
					elseif ($mode === 'totals')
						{
						$r = $get('records');
						$check('totals: "This school year so far": Abe 2 days, 5.5 hours, Reading 2.5; Bea 1 day, 2 hours, Reading 0', $r['status'] === 200
							&& str_contains($plain($r), 'This school year so far')
							&& $totals($r) === ['Abe Home|2|5.5|Reading: 2.5 hours;', 'Bea Home|1|2|Reading: 0 hours;'], json_encode($totals($r)) . ' ' . $text($r));
						$r = $get('records/days');
						preg_match_all('~<li class="records-outside-day">(.*?)</li>~s', $r['body'], $o);
						$abe = (string) strstr((string) strstr($r['body'], 'Abe Home'), 'Bea Home', true);
						$check('totals: Days lists Bea\'s day apart, outside this school year, and none of Abe\'s', $r['status'] === 200 && count($o[1]) === 1
							&& str_contains(strip_tags($o[1][0]), 'Thursday, Jul 1, 2027: 2 hours. Summer reading (outside this school year')
							&& !str_contains($abe, 'records-outside-day') && substr_count($r['body'], 'href="./day/') === 3, json_encode($o[1]) . ' ' . $text($r));

						// E2 decision 17 A (engine 1.13.0): each child's days are walked by its own key, days[s.id]; each list holds
						// that child's days only, in date order (the set's own order), and nothing is lost or shown twice.
						$bea = (string) strstr($r['body'], 'Bea Home');
						preg_match_all('~<a href="\./day/\d+">([^<]+)</a>~', $abe, $ad);
						$inOrder = array_map('strtotime', $ad[1]);
						$sorted  = $inOrder;
						sort($sorted);
						$check('totals: Days walks each child\'s own days (1.13.0): Abe 2 in date order, Bea 1, 3 in all', substr_count($abe, 'href="./day/') === 2
							&& substr_count($bea, 'href="./day/') === 1 && $inOrder === $sorted && !in_array(false, $inOrder, true), json_encode($ad[1]));

						// Step 8c2: the core print stylesheet, print.css since LOOK Part 2, which every page links (ThemeAssets::shared()).
						$css   = (string) file_get_contents($basePath . '/public/themes/default/css/print.css');
						$print = (string) substr($css, (int) strpos($css, '@media print'));
						$hide  = (string) strstr((string) strstr($print, '.site-bar,'), '}', true);
						$check('totals: print.css prints a page\'s content alone: the site bar, the acting banner, the tabs, forms, buttons and the one-press'
							. ' part hidden; tables bordered; linked by the layout', str_contains($css, '@media print')
							&& array_filter(['.site-bar', '.acting-banner', '.nav-underline', 'form', 'button', '.module-add-members', 'display: none'],
							static fn (string $s): bool => !str_contains($hide, $s)) === [] && str_contains($print, 'border: 1px solid #000')
							&& in_array('css/print.css', \Bfm\Core\Template\ThemeAssets::shared(\Bfm\Core\Template\ThemeManifest::load($basePath, 'default', bfm_core_version())['manifest'], 'top'), true),
							substr($hide, 0, 300));
						}
					else
						{
						$r = $get('records');
						$check('kidtot: Abe sees his own totals row only', $r['status'] === 200 && $totals($r) === ['Abe Home|2|5.5|Reading: 2.5 hours;'],
							json_encode($totals($r)) . ' ' . $text($r));
						}
					}
				elseif (in_array($mode, ['gpress', 'grade', 'summary', 'psum', 'forabe', 'trans', 'regrade', 'trans2', 'sibling', 'ola'], true))
					{
					// Steps 8d and 8e: the Year summary and the Transcript (P8-Q2 A, Q3 A, Q4 A, Q10 A).
					$C    = (int) $ctx['course'];
					$M    = (int) $ctx['math'];
					$Ar   = (int) $ctx['art'];
					$Y2   = (int) $ctx['year2'];
					$reqL = static function (string $method, int $p, string $path, array $post = []) use ($app, $server): Request
						{
						return (new Request($method, '/projects/' . $p . '/' . RA_LEARN . '/' . $path, [], $post, ['REQUEST_METHOD' => $method] + $server, [], $app))
							->withRouteParams(['id' => (string) $p, 'module' => RA_LEARN, 'path' => $path]);
						};
					$getL  = static fn (int $p, string $path): array => $hit(static fn (): Response => module_page_project($reqL('GET', $p, $path), $deps));
					$postL = static fn (int $p, string $path, array $fields): array => $hit(static fn (): Response => module_post_project($reqL('POST', $p,
						$path, $fields), $deps));
					$site  = static fn (array $query = []): array => $hit(static fn (): Response => module_page_site((new Request('GET', '/' . RA_ID
						. '/transcript', $query, [], ['REQUEST_METHOD' => 'GET'] + $server, [], $app))->withRouteParams(['module' => RA_ID,
						'path' => 'transcript']), $deps));
					$enr   = static fn (): array => $rows('SELECT id, pupil, course FROM m_' . RA_LEARN . '_enrollment WHERE account_id = ? ORDER BY id', [$a]);
					$res   = static fn (): array => $rows('SELECT id, enrollment, pupil, grade, credits, course FROM m_' . RA_LEARN . '_result'
						. ' WHERE account_id = ? ORDER BY id', [$a]);
					$enrOf = static function (int $kid, int $course) use ($enr): int
						{
						foreach ($enr() as $e)
							{
							if ((int) $e['pupil'] === $kid && (int) $e['course'] === $course)
								{
								return (int) $e['id'];
								}
							}

						return 0;
						};
					$flat  = static fn (string $s): string => trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5,
						'UTF-8')));
					// A table's body rows: the row's <th>, then each cell followed by |.
					$tbody = static function (string $html, string $class) use ($flat): array
						{
						$t = [];
						preg_match('~<table class="table ' . $class . '">.*?<tbody>(.*?)</tbody>~s', $html, $t);
						preg_match_all('~<tr><th>([^<]*)</th>(.*?)</tr>~s', $t[1] ?? '', $m, PREG_SET_ORDER);

						return array_map(static fn (array $x): string => $flat($x[1]) . '|' . $flat(str_replace('</td>', '|</td>', $x[2])), $m);
						};
					$cell  = static function (string $html, string $class) use ($flat): ?string
						{
						return preg_match('~class="' . $class . '">(.*?)<~s', $html, $m) === 1 ? $flat($m[1]) : null;
						};
					// The Transcript's school years: name / days / hours / dates or none / its courses.
					$years2 = static function (string $html) use ($flat, $tbody, $cell): array
						{
						preg_match_all('~<section class="transcript-year">(.*?)</section>~s', $html, $m);

						return array_map(static function (string $s) use ($flat, $tbody, $cell): string
							{
							preg_match('~<h2>(.*?)</h2>~s', $s, $h);

							return $flat($h[1] ?? '') . ' / ' . $cell($s, 'transcript-days') . ' / ' . $cell($s, 'transcript-hours') . ' / '
								. (str_contains($s, 'class="year-dates"') ? 'dates' : 'no dates') . ' / ' . implode('; ', $tbody($s, 'transcript-courses'));
							}, $m[1]);
						};
					$abeTrans = ['School year 2025-26 / 0 / 0 / no dates / Art|B|0.5|',
						'School year 2026-27 / 2 / 5.5 / dates / Math|not graded yet||; Reading|A|1|'];
					$abeSum   = ['Math||not graded yet||', 'Reading|2.5|A|1|'];

					if ($mode === 'gpress')
						{
						$r = $hit(static fn (): Response => module_post_project($req('POST', $Y2, 'records', [ModuleForms::PART_FIELD => 'add_members']), $deps));
						$s = $rows('SELECT pupil FROM m_' . RA_ID . '_student WHERE account_id = ? AND school_year = ?', [$a, $Y2]);
						$check('gpress: Records\' press on School year 2025-26: 303, one line, Abe\'s', $r['status'] === 303
							&& array_map('intval', array_column($s, 'pupil')) === [(int) $K['abe']], $text($r) . ' ' . json_encode($s));
						$st = [];

						foreach ([$C, $M, $Ar] as $p)
							{
							$st[] = $postL($p, 'gradebook', [ModuleForms::PART_FIELD => 'add_members'])['status'];
							}

						$per = array_count_values(array_map('intval', array_column($enr(), 'course')));
						$check('gpress: Learning\'s own presses (303 each): Reading 2 lines, Math 2, Art 1 (Abe\'s)', $st === [303, 303, 303]
							&& ($per[$C] ?? 0) === 2 && ($per[$M] ?? 0) === 2 && ($per[$Ar] ?? 0) === 1 && $enrOf((int) $K['abe'], $Ar) > 0,
							json_encode([$st, $per]));
						}
					elseif ($mode === 'grade')
						{
						$r1 = $postL($C, 'gradebook', [ModuleForms::ACTION_FIELD => 'add_result', ModuleForms::OCCURRENCE_FIELD => '1',
							ModuleForms::BESIDE_FIELD => (string) $enrOf((int) $K['abe'], $C), 'f_grade' => 'A', 'f_credits' => '1']);
						$r2 = $postL($Ar, 'gradebook', [ModuleForms::ACTION_FIELD => 'add_result', ModuleForms::OCCURRENCE_FIELD => '1',
							ModuleForms::BESIDE_FIELD => (string) $enrOf((int) $K['abe'], $Ar), 'f_grade' => 'B', 'f_credits' => '0.5']);
						$g = $res();
						$check('grade: Abe\'s final grades through Learning\'s gradebook: Reading A (1), Art B (0.5)', $r1['status'] === 303
							&& $r2['status'] === 303 && count($g) === 2 && array_map(static fn (array $x): string => $x['grade'] . '/' . (float) $x['credits'] . '/'
							. (int) $x['pupil'], $g) === ['A/1/' . $K['abe'], 'B/0.5/' . $K['abe']], $text($r1) . ' | ' . $text($r2) . ' ' . json_encode($g));
						}
					elseif ($mode === 'summary' || $mode === 'forabe' || $mode === 'trans2')
						{
						$want = $mode === 'trans2' ? ['Math||not graded yet||', 'Reading|2.5|A-|1|'] : $abeSum;
						$r    = $get('records/summary');
						$check($mode . ': the Year summary is Abe\'s: 2 days, 5.5 hours; Math and Reading by name' . ($mode === 'trans2' ? ', Reading now A-' : ''),
							$r['status'] === 200 && $cell($r['body'], 'summary-days') === '2' && $cell($r['body'], 'summary-hours') === '5.5'
							&& $tbody($r['body'], 'records-course-summary') === $want && !str_contains($plain($r), 'Bea Home')
							&& str_contains($r['body'], RA_ID . '/transcript"'), json_encode($tbody($r['body'], 'records-course-summary')) . ' ' . $text($r));

						if ($mode !== 'summary')
							{
							$wantT = $mode === 'trans2' ? [$abeTrans[0], str_replace('Reading|A|', 'Reading|A-|', $abeTrans[1])] : $abeTrans;
							$r     = $site();
							$check($mode . ': the Transcript is Abe\'s: both school years, credits in all 1.5', $r['status'] === 200
								&& $cell($r['body'], 'transcript-who') === 'Abe Home' && $years2($r['body']) === $wantT
								&& $cell($r['body'], 'transcript-credits-sum') === '1.5', json_encode($years2($r['body'])) . ' ' . $text($r));
							}
						}
					elseif ($mode === 'trans')
						{
						$r = $site();
						$check('trans: Abe\'s Transcript: his name; 2025-26 (no dates, 0 days, Art B 0.5) and 2026-27 (dates, 2 days, 5.5 hours, Math not'
							. ' graded yet, Reading A 1), by name; credits in all 1.5', $r['status'] === 200 && $cell($r['body'], 'transcript-who') === 'Abe Home'
							&& $years2($r['body']) === $abeTrans && $cell($r['body'], 'transcript-credits-sum') === '1.5' && !str_contains($plain($r), 'Bea Home')
							&& str_contains($r['body'], '<p class="records-note no-print">The browser'),
							json_encode($years2($r['body'])) . ' ' . $text($r));
						// U1 Part 0c (M3 decision 67): a line under each year's courses, inside the year's section.
						preg_match_all('~<section class="transcript-year">(.*?)</section>~s', $r['body'], $ym);
						$check('trans: ... under each year\'s courses, "Only Courses inside this school year are listed, ..." (Records 0.6.1)',
							count($ym[1]) === 2 && count(array_filter($ym[1], static fn (string $y): bool => str_contains($y,
							'<p class="records-note transcript-only-inside">Only Courses inside this school year are listed, each once you are on its gradebook.</p>'))) === 2,
							(string) count($ym[1]));
						}
					elseif ($mode === 'psum')
						{
						$r = $get('records/summary');
						$check('psum: the parent\'s view: each child\'s days and hours, no courses table, the way to act for a child', $r['status'] === 200
							&& $tbody($r['body'], 'records-totals') === ['Abe Home|2|5.5|', 'Bea Home|1|2|'] && !str_contains($r['body'], 'records-course-summary')
							&& str_contains($r['body'], '/account/acting-for"'), json_encode($tbody($r['body'], 'records-totals')) . ' ' . $text($r));
						}
					elseif ($mode === 'regrade')
						{
						$rid = 0;

						foreach ($res() as $x)
							{
							$rid = (int) $x['course'] === $C ? (int) $x['id'] : $rid;
							}

						$r = $getL($C, 'teach/result/' . $rid);
						$check('regrade: Learning\'s own final-grade page shows Mia its change form', $r['status'] === 200 && $form($r, 'change_result'), $text($r));
						$r = $postL($C, 'teach/result/' . $rid, [ModuleForms::ACTION_FIELD => 'change_result', ModuleForms::OCCURRENCE_FIELD => '1',
							'f_grade' => 'A-', 'f_credits' => '1']);
						$g = $rows('SELECT grade FROM m_' . RA_LEARN . '_result WHERE id = ?', [$rid]);
						$check('regrade: Reading\'s final grade changed to A- (303), in Learning\'s table only', $r['status'] === 303
							&& ($g[0]['grade'] ?? '') === 'A-', $text($r) . ' ' . json_encode($g));
						}
					elseif ($mode === 'sibling')
						{
						$want = ['School year 2026-27 / 1 / 2 / dates / Math|not graded yet||; Reading|not graded yet||'];
						$r    = $site();
						$check('sibling: Bea\'s Transcript is hers: 2026-27 only, nothing graded, 1 day, 2 hours, credits 0; nothing of Abe\'s or of Art',
							$r['status'] === 200 && $cell($r['body'], 'transcript-who') === 'Bea Home' && $years2($r['body']) === $want
							&& $cell($r['body'], 'transcript-credits-sum') === '0' && !str_contains($plain($r), 'Abe Home') && !str_contains($plain($r), 'Art')
							&& !str_contains($plain($r), 'A-'), json_encode($years2($r['body'])) . ' ' . $text($r));
						$q = $site(['pupil' => (string) $K['abe'], 'person' => (string) $K['abe']]);
						$check('sibling: a query naming Abe changes nothing', $q['status'] === 200 && $years2($q['body']) === $want
							&& !str_contains($plain($q), 'Abe Home'), $text($q));
						$r = $get('records/summary');
						$check('sibling: her Year summary: 1 day, 2 hours; Math and Reading not graded yet (Reading 0 hours); nothing of Abe\'s',
							$r['status'] === 200 && $cell($r['body'], 'summary-days') === '1' && $cell($r['body'], 'summary-hours') === '2'
							&& $tbody($r['body'], 'records-course-summary') === ['Math||not graded yet||', 'Reading|0|not graded yet||']
							&& !str_contains($plain($r), 'Abe Home'), json_encode($tbody($r['body'], 'records-course-summary')) . ' ' . $text($r));
						$rid = (int) ($res()[0]['id'] ?? 0);
						$abeDay = (int) ($rows('SELECT id FROM m_' . RA_ID . '_day WHERE account_id = ? AND pupil = ? ORDER BY id', [$a, (int) $K['abe']])[0]['id'] ?? 0);
						$g403 = $getL($C, 'teach/result/' . $rid);
						$d404 = $get('records/day/' . $abeDay);
						$check('sibling: Abe\'s final grade\'s page refused (Learning\'s, 403), his day\'s page 404', $g403['status'] === 403
							&& $d404['status'] === 404 && $rid > 0 && $abeDay > 0, $text($g403) . ' | ' . $text($d404));
						}
					else
						{
						$r = $site();
						$check('ola: the Transcript opens for Ola (in no project) with no year and no name of the family', $r['status'] === 200
							&& str_contains($plain($r), 'No school year has a records line for you.') && $years2($r['body']) === []
							&& !str_contains($plain($r), 'Abe Home') && !str_contains($plain($r), 'Bea Home'), $text($r));
						$check('ola: the Year summary 404', $get('records/summary')['status'] === 404);
						}
					}
				else
					{
					// Step 8b2: hours on a Course (P8-Q7 A, Q8 A, Q9 A).
					$C      = (int) $ctx['course'];
					$hlines = static fn (): array => $rows('SELECT id, pupil, person_id, course FROM m_' . RA_ID . '_course_line WHERE account_id = ?'
						. ' ORDER BY id', [$a]);
					$hours  = static fn (): array => $rows('SELECT id, course_line, pupil, person_id, `on`, hours, course FROM m_' . RA_ID . '_course_hours'
						. ' WHERE account_id = ? ORDER BY id', [$a]);
					$hline  = static function (int $kid) use ($hlines): int
						{
						foreach ($hlines() as $l)
							{
							if ((int) $l['pupil'] === $kid)
								{
								return (int) $l['id'];
								}
							}

						return 0;
						};
					$onC    = static fn (string $action, array $fields, int $line): array => $hit(static fn (): Response => module_post_project(
						$req('POST', $C, 'hours', [ModuleForms::ACTION_FIELD => $action, ModuleForms::OCCURRENCE_FIELD => '1',
						ModuleForms::BESIDE_FIELD => (string) $line] + $fields), $deps));

					if ($mode === 'hpress')
						{
						$check('hpress: the Hours tab opens only on a Course: 404 on the School year and on Garden', $get('hours')['status'] === 404
							&& $get('hours', $G)['status'] === 404);
						$r = $get('hours', $C);
						$check('hpress: on Reading, no line yet; the Course\'s own button lists Abe and Bea', $r['status'] === 200
							&& str_contains($plain($r), 'No child keeps hours here yet.')
							&& str_contains($plain($r), "Not listed yet, each holding \u{201C}Write my own day\u{201D} here (2): Abe Home, Bea Home.")
							&& str_contains($r['body'], 'Add every child who keeps hours here') && !str_contains($r['body'], 'Add every child who keeps records'),
							$text($r));
						$r = $hit(static fn (): Response => module_post_project($req('POST', $C, 'hours', [ModuleForms::PART_FIELD => 'add_members']), $deps));
						$l = $hlines();
						$check('hpress: one press, 303; two hours lines on Reading, each the child\'s', $r['status'] === 303 && count($l) === 2
							&& array_map(static fn (array $x): array => [(int) $x['pupil'], (int) $x['person_id'], (int) $x['course']], $l)
							=== [[(int) $K['abe'], (int) $K['abe'], $C], [(int) $K['bea'], (int) $K['bea'], $C]], $text($r) . ' ' . json_encode($l));
						}
					elseif ($mode === 'hmark')
						{
						$r = $get('hours', $C);
						$check('hmark: an hours form beside each line, no name list, no child\'s form for Mia', $r['status'] === 200
							&& substr_count($r['body'], 'value="add_hours"') === 2 && !str_contains($r['body'], 'value="my_hours"')
							&& !str_contains($r['body'], 'name="' . ModuleForms::FIELD_PREFIX . 'pupil"'), $text($r));
						$r = $onC('add_hours', ['f_on' => $today['day'], 'f_hours' => '1.5', 'f_pupil' => (string) $K['bea']], $hline((int) $K['abe']));
						$h = $hours();
						$check('hmark: Abe\'s 1.5 hours today saved as his, on Reading (a crafted f_pupil ignored)', $r['status'] === 303 && count($h) === 1
							&& (int) $h[0]['pupil'] === (int) $K['abe'] && (int) $h[0]['person_id'] === (int) $K['abe'] && (int) $h[0]['course'] === $C
							&& (float) $h[0]['hours'] === 1.5, $text($r) . ' ' . json_encode($h));
						}
					elseif ($mode === 'hkid')
						{
						$r = $get('hours', $C);
						$check('hkid: Abe sees his own hours line only, with his form', $r['status'] === 200 && str_contains($plain($r), 'Abe Home')
							&& !str_contains($plain($r), 'Bea Home') && substr_count($r['body'], 'value="my_hours"') === 1, $text($r));
						$r = $onC('my_hours', ['f_on' => $other, 'f_hours' => '1'], $hline((int) $K['abe']));
						$hh = $hours();
						$check('hkid: his own hours for ' . $other . ' saved, his', $r['status'] === 303 && count($hh) === 2
							&& (int) $hh[1]['person_id'] === (int) $K['abe'] && (string) $hh[1]['on'] === $other, $text($r));
						$r = $onC('my_hours', ['f_on' => $other, 'f_hours' => '2'], $hline((int) $K['abe']));
						$check('hkid: the same day again refused (422), nothing added', $r['status'] === 422 && count($hours()) === 2, $text($r));
						$r = $onC('my_hours', ['f_on' => '2026-10-01', 'f_hours' => '1'], $hline((int) $K['bea']));
						$check('hkid: a crafted post beside Bea\'s line 404, nothing added', $r['status'] === 404 && count($hours()) === 2, $text($r));
						}
					else
						{
						$r = $get('hours', $C);
						preg_match_all('~<span class="hours-total">(.*?)</span>~', $r['body'], $t);
						$check('htotal: Abe 2.5 hours in all, Bea 0', $r['status'] === 200 && $t[1] === ['2.5 hours in all', '0 hours in all'],
							json_encode($t[1]) . ' ' . $text($r));

						// E2 decision 17 A (engine 1.13.0): each line's hours walked by its own key, hours_of[l.id]: Abe's two days under
						// his line, in date order; none under Bea's.
						preg_match_all('~<li class="hours-line">(.*?)</ul>~s', $r['body'], $ln);
						preg_match_all('~<a href="\./hours/\d+">([^<]+)</a>~', (string) ($ln[1][0] ?? ''), $hd);
						$inOrder = array_map('strtotime', $hd[1]);
						$sorted  = $inOrder;
						sort($sorted);
						$check('htotal: Hours walks each line\'s own hours (1.13.0): Abe 2 in date order, Bea none', count($ln[1]) === 2
							&& count($hd[1]) === 2 && $inOrder === $sorted && !in_array(false, $inOrder, true)
							&& !str_contains((string) ($ln[1][1] ?? 'x'), 'href="./hours/'), json_encode($hd[1]));
						}
					}
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'RA-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-ra-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\ARA-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-records-frame.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

	foreach ([RA_ID, RA_LEARN, RA_BAD, RA_BADH] as $id)
		{
		foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_" . $id . "\\_%'")
			->fetchAll(\PDO::FETCH_COLUMN) as $t)
			{
			$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
			}
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

	foreach ([RA_ID, RA_LEARN, RA_BAD, RA_BADH] as $id)
		{
		foreach (['migrations', 'module_cursors', 'account_modules'] as $t)
			{
			$pdo->exec("DELETE FROM `{$t}` WHERE module_id = '{$id}'");
			}

		$pdo->exec("DELETE FROM modules WHERE id = '{$id}'");
		$pdo->exec("DELETE FROM settings WHERE setting_key LIKE '{$id}%'");
		$pdo->exec("DELETE FROM role_permissions WHERE permission LIKE '{$id}.%'");
		$pdo->exec("UPDATE projects SET kind = NULL WHERE kind LIKE '{$id}\\_%'");
		}
	};

$accounts = [];

try
	{
	$clear();
	$copyAs('learn', RA_LEARN, $mods . DIRECTORY_SEPARATOR . RA_LEARN);
	$copyAs('hsrecords', RA_ID, $mods . DIRECTORY_SEPARATOR . RA_ID);
	$copyAs('hsrecords', RA_BAD, $mods . DIRECTORY_SEPARATOR . RA_BAD);
	$badJson = $mods . DIRECTORY_SEPARATOR . RA_BAD . DIRECTORY_SEPARATOR . 'module.json';
	file_put_contents($badJson, str_replace('"kinds": ["' . RA_LEARN . '_course"]', '"kinds": ["' . RA_LEARN . '_nothing"]',
		(string) file_get_contents($badJson)));
	// U1 Part 6c: a copy of its own (the upload stops at the kinds fault above before reading help) with a help file no
	// group names, and a help: link to no topic.
	$copyAs('hsrecords', RA_BADH, $mods . DIRECTORY_SEPARATOR . RA_BADH);
	$badHelp = $mods . DIRECTORY_SEPARATOR . RA_BADH . DIRECTORY_SEPARATOR . 'help' . DIRECTORY_SEPARATOR;
	file_put_contents($badHelp . 'stray.md', "# Stray\n\nNamed by no group.\n");
	file_put_contents($badHelp . 'week-days.md', (string) file_get_contents($badHelp . 'week-days.md') . "\nSee [nothing](help:nothere).\n");

	$hash = PasswordHasher::hash(RA_PASSWORD);

	$a = $ins('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (?, ?, ?, NOW())',
		['M2 records: a family', 'selftest-' . bin2hex(random_bytes(4)), 'America/Chicago']);
	$accounts[] = $a;
	$keys = bfm_selftest_seed($pdo, $a);

	// The grants Records and Learning suggest (module.json `roles`), as "Add suggested roles" would add them.
	foreach ([RA_ID => ['lead' => ['keep', 'see'], 'full' => ['keep', 'see', 'own'], 'contributor' => ['own'], 'restricted' => ['own'],
		'basic' => ['transcript'], 'member' => ['transcript']], RA_LEARN => ['lead' => ['teach', 'see_all'], 'full' => ['take', 'teach', 'see_all'],
		'contributor' => ['take'], 'restricted' => ['take']]] as $mod => $grants)
		{
		foreach ($grants as $role => $perms)
			{
			foreach ($perms as $perm)
				{
				if (isset($keys[$role]))
					{
					$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], $mod . '.' . $perm]);
					}
				}
			}
		}

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $hash, $a, $keys): int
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
	$U = ['mia' => $person('mia@ra.local', 'Mia Home', true), 'abe' => $person('abe@ra.local', 'Abe Home', false),
		'bea' => $person('bea@ra.local', 'Bea Home', false), 'ola' => $person('ola@ra.local', 'Ola Other', false)];

	foreach (['abe', 'bea'] as $kid)
		{
		$q('INSERT INTO user_links (account_id, user_id, for_user_id, created_by_id, created_at, copy_notices) VALUES (?, ?, ?, NULL, NOW(), 0)',
			[$a, $U['mia'], $U[$kid]]);
		}

	$base = ['mods' => $mods];

	if (!$child('accept', $base + ['run' => ['account' => $a, 'user' => $U['mia']]]))
		{
		throw new \RuntimeException('the copies of modules-src/learn and modules-src/hsrecords were not accepted and switched on');
		}

	$project = static fn (?int $parent, string $name, ?string $kind): int => $ins('INSERT INTO projects (account_id, parent_id, name, description, kind,'
		. ' created_by_id, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())', [$a, $parent, $name, '', $kind, $U['mia']]);
	$member  = static fn (int $p, int $u, string $role) => $q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via,"
		. " added_by_id, created_at) VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $p, $u, $keys[$role]]);

	$year   = $project(null, 'School year 2026-27', RA_ID . '_year');
	$garden = $project(null, 'Garden', null);
	$member($year, $U['mia'], 'lead');
	$member($year, $U['abe'], 'contributor');
	$member($year, $U['bea'], 'contributor');
	$member($garden, $U['mia'], 'lead');
	$reading = $project($year, 'Reading', RA_LEARN . '_course');
	$math    = $project($year, 'Math', RA_LEARN . '_course');
	$year2   = $project(null, 'School year 2025-26', RA_ID . '_year');
	$art     = $project($year2, 'Art', RA_LEARN . '_course');
	$member($year2, $U['mia'], 'lead');
	$member($year2, $U['abe'], 'contributor');

	$ctx = $base + ['year' => $year, 'garden' => $garden, 'course' => $reading, 'math' => $math, 'year2' => $year2, 'art' => $art,
		'kids' => ['abe' => $U['abe'], 'bea' => $U['bea']]];
	$child('set', $ctx + ['run' => ['account' => $a, 'user' => $U['mia']]]);
	$child('shown', $ctx + ['run' => ['account' => $a, 'user' => $U['mia']]]);
	$child('kid', $ctx + ['run' => ['account' => $a, 'user' => $U['abe']]]);
	$child('change', $ctx + ['run' => ['account' => $a, 'user' => $U['mia']]]);
	$child('out', $ctx + ['run' => ['account' => $a, 'user' => $U['ola']]]);
	$child('press', $ctx + ['run' => ['account' => $a, 'user' => $U['mia']]]);
	$child('mark', $ctx + ['run' => ['account' => $a, 'user' => $U['mia']]]);
	$child('kidday', $ctx + ['run' => ['account' => $a, 'user' => $U['abe']]]);
	$child('week', $ctx + ['run' => ['account' => $a, 'user' => $U['mia']]]);
	$child('hpress', $ctx + ['run' => ['account' => $a, 'user' => $U['mia']]]);
	$child('hmark', $ctx + ['run' => ['account' => $a, 'user' => $U['mia']]]);
	$child('hkid', $ctx + ['run' => ['account' => $a, 'user' => $U['abe']]]);
	$child('htotal', $ctx + ['run' => ['account' => $a, 'user' => $U['mia']]]);
	$child('outside', $ctx + ['run' => ['account' => $a, 'user' => $U['mia']]]);
	$child('totals', $ctx + ['run' => ['account' => $a, 'user' => $U['mia']]]);
	$child('kidtot', $ctx + ['run' => ['account' => $a, 'user' => $U['abe']]]);
	$child('gpress', $ctx + ['run' => ['account' => $a, 'user' => $U['mia']]]);
	$child('grade', $ctx + ['run' => ['account' => $a, 'user' => $U['mia']]]);
	$child('summary', $ctx + ['run' => ['account' => $a, 'user' => $U['abe']]]);
	$child('psum', $ctx + ['run' => ['account' => $a, 'user' => $U['mia']]]);
	$child('forabe', $ctx + ['run' => ['account' => $a, 'user' => $U['mia'], 'for' => $U['abe']]]);
	$child('trans', $ctx + ['run' => ['account' => $a, 'user' => $U['abe']]]);
	$child('regrade', $ctx + ['run' => ['account' => $a, 'user' => $U['mia']]]);
	$child('trans2', $ctx + ['run' => ['account' => $a, 'user' => $U['abe']]]);
	$child('sibling', $ctx + ['run' => ['account' => $a, 'user' => $U['bea']]]);
	$child('ola', $ctx + ['run' => ['account' => $a, 'user' => $U['ola']]]);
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
	$check('nothing left: no zqrs or zqrl table, module row, project of their kinds, account or folder', (int) $one("SELECT COUNT(*) FROM"
		. " information_schema.tables WHERE table_schema = DATABASE() AND (table_name LIKE 'm\\_zqrs\\_%' OR table_name LIKE 'm\\_zqrl\\_%')") === 0
		&& (int) $one("SELECT COUNT(*) FROM modules WHERE id IN ('zqrs', 'zqrl')") === 0
		&& (int) $one("SELECT COUNT(*) FROM projects WHERE kind LIKE 'zqrs\\_%' OR kind LIKE 'zqrl\\_%'") === 0 && !is_dir($tmp)
		&& ($accounts === [] || (int) $one('SELECT COUNT(*) FROM accounts WHERE id IN (' . implode(',', array_map('intval', $accounts)) . ')') === 0));
	}

echo 'RA ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
