<?php
declare(strict_types=1);

/**
 * M2 self-test, section LL (M2 Part 7 step 7a; P7-Q1 A, Q3 A, Q5 A, Q6 A,
 * Q10 A): who is on a course's gradebook, the real files in modules-src/learn/
 * (0.14.0) uploaded under the throwaway id zqln (modules-src/learn.md), through
 * the real pages. Check names start LL.
 *
 *   accept    (child) the copy accepted and switched on (`enrollment`,
 *             `enroll`, `join` run by {on core.member.added}, `take_off`,
 *             `add_members`, the pages gradebook and gradebook/line/#)
 *   press     (child, Tess, the course's lead) the gradebook says nobody is
 *             on it and lists "(3): Ann Able, Bob Baker, Cy Cole" (Cy a child
 *             of the School year above), not Tess or Lee (leads); one press:
 *             303 "Saved.", a line each, theirs, added by Tess, three Site
 *             log lines
 *   lines     (child, Tess) the three lines by name, in the order added, each
 *             linking to its line's page; "Everyone holding ... is listed.";
 *             the top bar's Help opens the teacher's Gradebook topic (U1 Part 8a)
 *   join      (child, Tess) Dan (a contributor) and Lee (a lead) added to the
 *             course through the members service, by its lead; the sweep runs `join` for
 *             Dan, as Dan (his own line, its log line the module's for Dan),
 *             and passes over Lee quietly (no "Take courses": Learning 1.0.0's
 *             "unheld": "skip"; no refusal line, nothing counted),
 *             nothing written for Lee; a second sweep hears nothing new
 *   pupil     (child, Ann) her gradebook lists only her own line, with no
 *             members list or button; her line's page has her name and no
 *             "take off" form; Bob's line's page is 404 for her; on both, the top
 *             bar's Help opens her own topic, Your gradebook line (U1 Part 8a:
 *             module.json `help` `pages` names both, the reader's own first)
 *   takeoff   (child, Tess) Bob's line's page has his name and the form; the
 *             post asks first, naming the line "Bob Baker" (P7-Q10 A); with
 *             the confirm, 303 to the gradebook "Removed.", the line in the
 *             bin, one learn.enrollment.removed line naming it #<id>
 *   bin       (child, Tess) the gradebook lists Ann, Cy and Dan, and Bob apart
 *             ("Listed, but in the bin (1): Bob Baker."), with no button; the
 *             course's Bin page lists the line as "Bob Baker"; restored from
 *             it (303), out of the bin
 *   after     (child, Tess) Ann, Bob, Cy and Dan listed again, in that order
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "LL <passed> <failed>". One child is one stage: the site's sheet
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

const LL_PASSWORD = 'Right-pass-m2p7-ll';
const LL_ID       = 'zqln';

$stages = ['accept', 'press', 'lines', 'join', 'pupil', 'takeoff', 'bin', 'after'];
$mode   = (string) ($argv[1] ?? 'main');

if ($mode !== 'main' && !in_array($mode, $stages, true))
	{
	echo 'usage: m2-learn-gradebook.php [' . implode('|', $stages) . " <context file>]\n";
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
	echo '  FAIL  LL ' . ($mode === 'main' ? '' : $mode . ': ') . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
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
			$text = str_replace(['"learn"', 'learn.', 'learn_', '/learn/', 'help:learn/'], ['"' . LL_ID . '"', LL_ID . '.', LL_ID . '_', '/' . LL_ID . '/', 'help:' . LL_ID . '/'], $text);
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
	$new       = $sessions->create($user, 'browser', 'password', '192.0.2.9', 'm2-learn-gradebook');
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
		echo 'LL-' . $mode . " 0 1\n";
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
				$done = $admin($as($a, (int) $ctx['owen'], $mods), $a)->accept(LL_ID, LL_PASSWORD, '192.0.2.10');
				}
			catch (\Throwable $e)
				{
				$why = get_class($e) . ': ' . $e->getMessage() . (method_exists($e, 'faults') ? ' | ' . implode(' | ', (array) $e->faults()) : '');
				}

			$check('the Modules page\'s service accepts modules-src/learn 0.14.0 (as ' . LL_ID . ') with its gradebook',
				($done['id'] ?? '') === LL_ID, $why !== '' ? $why : json_encode($done));
			$check('... and switches it on', $admin($as($a, (int) $ctx['owen'], $mods), $a)->switchOn(LL_ID) === true);
			}
		else
			{
			require_once $basePath . '/core/Template/helpers.php';
			require_once $basePath . '/core/pages/module-pages.php';

			$who  = ['press' => 'tess', 'lines' => 'tess', 'join' => 'tess', 'pupil' => 'ann', 'takeoff' => 'tess', 'bin' => 'tess',
				'after' => 'tess'][$mode];
			$c    = $as($a, (int) $ctx[$who], $mods);
			$deps = $c->get(Deps::class);
			$pdo  = $c->get(\PDO::class);
			$app  = (string) ($cfg['app']['url'] ?? '');
			$P    = (int) $ctx['course'];

			$server = ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-learn-gradebook'];
			$req    = static function (string $method, string $path, array $post = []) use ($app, $server, $P): Request
				{
				return (new Request($method, '/projects/' . $P . '/' . LL_ID . '/' . $path, [], $post, ['REQUEST_METHOD' => $method] + $server,
					[], $app))->withRouteParams(['id' => (string) $P, 'module' => LL_ID, 'path' => $path]);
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
			$post  = static fn (string $path, array $fields): array => $hit(static fn (): Response => module_post_project($req('POST', $path,
				$fields), $deps));
			$plain = static fn (array $r): string => trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($r['body']),
				ENT_QUOTES | ENT_HTML5, 'UTF-8')));
			$text  = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . $r['location'] . ' ' . substr($plain($r), 0, 700);
			$rows  = static function (string $sql, array $p = []) use ($pdo): array
				{
				$s = $pdo->prepare($sql);
				$s->execute($p);

				return $s->fetchAll(\PDO::FETCH_ASSOC);
				};
			$lines = static fn (): array => $rows('SELECT id, pupil, course, person_id, added_by_id, deleted_at FROM m_zqln_enrollment'
				. ' WHERE account_id = ? ORDER BY id', [$a]);
			$live  = static fn (): array => array_values(array_filter($lines(), static fn (array $l): bool => $l['deleted_at'] === null));
			$lineOf = static function (string $whose) use ($lines, $ctx): int
				{
				foreach ($lines() as $l)
					{
					if ((int) $l['pupil'] === (int) $ctx[$whose])
						{
						return (int) $l['id'];
						}
					}

				return 0;
				};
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
			/** The gradebook's lines: [line id => the name printed]. */
			$listed = static function (array $r): array
				{
				// 0.15.0 (M2 Part 7 step 7b): a line's final grade, or a teacher's form for one, follows the name inside the line.
				preg_match_all('~<li class="gradebook-line"><a href="\./gradebook/line/(\d+)">(.*?)</a>~s', $r['body'], $m, PREG_SET_ORDER);
				$out = [];

				foreach ($m as $one)
					{
					$out[(int) $one[1]] = html_entity_decode($one[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
					}

				return $out;
				};
			$logs  = static fn (string $action): array => $rows('SELECT actor_user_id, for_user_id, target_id, details FROM activity_log'
				. ' WHERE account_id = ? AND action = ? ORDER BY id', [$a, $action]);
			$holds = "\u{201C}" . 'Take courses' . "\u{201D}";

			if ($mode === 'press')
				{
				$r = $get('gradebook');
				$p = $plain($r);
				$check('press: Tess\'s gradebook (200) says nobody is on it yet', $r['status'] === 200
					&& str_contains($p, 'Nobody is on this gradebook yet.') && $listed($r) === [], $text($r));
				$check('press: ... and lists the three who can take the course, Cy from the School year above',
					str_contains($p, 'Not listed yet, each holding ' . $holds . ' here (3): Ann Able, Bob Baker, Cy Cole.')
					&& str_contains($p, 'Add everyone who can take this course'), $text($r));

				$at   = strpos($r['body'], '<div class="module-add-members">');
				$part = $at === false ? '' : html_entity_decode(strip_tags(substr($r['body'], $at, 3000)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
				$check('press: ... and not Tess or Lee, who teach it', $part !== '' && !str_contains($part, 'Tess Teacher')
					&& !str_contains($part, 'Lee Lead'), $part);

				$r = $post('gradebook', [ModuleForms::PART_FIELD => 'add_members']);
				$check('press: one press answers 303 back to the gradebook with "Saved."', $r['status'] === 303
					&& str_ends_with($r['location'], '/projects/' . $P . '/' . LL_ID . '/gradebook?done=saved'), $text($r));

				$by = [];

				foreach ($live() as $l)
					{
					$by[(int) $l['pupil']][] = $l;
					}

				foreach (['ann', 'bob', 'cy'] as $p)
					{
					$mine = $by[(int) $ctx[$p]] ?? [];
					$check('press: one line for ' . $p . ', theirs, added by Tess, of this course', count($mine) === 1
						&& (int) $mine[0]['person_id'] === (int) $ctx[$p] && (int) $mine[0]['added_by_id'] === (int) $ctx['tess']
						&& (int) $mine[0]['course'] === $P, json_encode($mine));
					}

				$check('press: ... and no other line', count($live()) === 3, json_encode($lines()));
				$check('press: three ' . LL_ID . '.enrollment.added lines in the Site log, by Tess', count($logs(LL_ID . '.enrollment.added')) === 3
					&& array_filter($logs(LL_ID . '.enrollment.added'), static fn (array $l): bool => (int) $l['actor_user_id'] !== (int) $ctx['tess'])
					=== [], json_encode($logs(LL_ID . '.enrollment.added')));
				}
			elseif ($mode === 'lines')
				{
				$r    = $get('gradebook');
				$want = [$lineOf('ann') => 'Ann Able', $lineOf('bob') => 'Bob Baker', $lineOf('cy') => 'Cy Cole'];
				$check('lines: the gradebook lists the three by name, in the order they were added, each linking to its line',
					$r['status'] === 200 && $listed($r) === $want, json_encode($listed($r)) . ' ' . $text($r));
				$check('lines: ... "Everyone holding ' . $holds . ' here is listed.", no button', str_contains($plain($r),
					'Everyone holding ' . $holds . ' here is listed.') && !str_contains($r['body'], 'name="_part"'), $text($r));
				$c->get(\Bfm\Core\Http\CurrentRoute::class)->set('module.project.path', ['id' => (string) $P, 'module' => LL_ID, 'path' => 'gradebook']);
				$r = $get('gradebook');
				$check('lines: ... its Help link opens the teacher\'s topic, ' . LL_ID . '/gradebook, for this course (U1 Part 8a)',
					$helpOf($r) === '/help/' . LL_ID . '/gradebook?p=' . $P, (string) $helpOf($r));
				}
			elseif ($mode === 'join')
				{
				$members = $c->get(MembershipService::class);
				$members->add($P, (int) $ctx['dan'], (int) $ctx['contributor']);
				$members->add($P, (int) $ctx['lee'], (int) $ctx['lead']);

				$sweep = static function () use ($c, $a): array
					{
					foreach ($c->get(JobRegistry::class)->all() as $job)
						{
						if ($job->name() === 'modules.reactions')
							{
							return $job->runAccount($a);
							}
						}

					return ['ran' => -1];
					};

				$out = $sweep();
				$check('join: the sweep runs `join` once (Dan) and passes over Lee quietly (no "Take courses"; module.json "unheld": "skip",'
					. ' U1 decisions item 10)', ($out['ran'] ?? null) === 1 && ($out['refused'] ?? null) === 0 && ($out['skipped'] ?? 0) >= 1,
					json_encode($out));
				$check('join: ... no module.reaction_refused line for Lee', count($logs('module.reaction_refused')) === 0,
					json_encode($logs('module.reaction_refused')));

				$dans = array_values(array_filter($live(), static fn (array $l): bool => (int) $l['pupil'] === (int) $ctx['dan']));
				$check('join: ... Dan\'s line, his own, added by Dan, of this course', count($dans) === 1
					&& (int) $dans[0]['person_id'] === (int) $ctx['dan'] && (int) $dans[0]['added_by_id'] === (int) $ctx['dan']
					&& (int) $dans[0]['course'] === $P, json_encode($dans));
				$check('join: ... nothing for Lee, and four lines in all', array_filter($lines(), static fn (array $l): bool
					=> (int) $l['pupil'] === (int) $ctx['lee']) === [] && count($live()) === 4, json_encode($lines()));
				// A reaction's line is the module's own (actor_label "module zqln"), for the person it ran as.
				$check('join: ... one ' . LL_ID . '.enrollment.joined line, by the module, for Dan', count($logs(LL_ID . '.enrollment.joined')) === 1
					&& array_key_exists('actor_user_id', $logs(LL_ID . '.enrollment.joined')[0] ?? [])
					&& $logs(LL_ID . '.enrollment.joined')[0]['actor_user_id'] === null
					&& (int) ($logs(LL_ID . '.enrollment.joined')[0]['for_user_id'] ?? 0) === (int) $ctx['dan'],
					json_encode($logs(LL_ID . '.enrollment.joined')));

				$out = $sweep();
				$check('join: a second sweep hears nothing new', ($out['ran'] ?? null) === 0 && count($live()) === 4, json_encode($out));
				}
			elseif ($mode === 'pupil')
				{
				$r = $get('gradebook');
				$check('pupil: Ann\'s gradebook lists only her own line', $r['status'] === 200
					&& $listed($r) === [$lineOf('ann') => 'Ann Able'], json_encode($listed($r)) . ' ' . $text($r));
				$check('pupil: ... with no members list and no button', !str_contains($plain($r), 'Not listed yet')
					&& !str_contains($plain($r), 'Everyone holding') && !str_contains($r['body'], 'name="_part"'), $text($r));

				$route = $c->get(\Bfm\Core\Http\CurrentRoute::class);
				$route->set('module.project.path', ['id' => (string) $P, 'module' => LL_ID, 'path' => 'gradebook']);
				$r = $get('gradebook');
				$check('pupil: ... and its Help link opens her own topic, ' . LL_ID . '/my-gradebook (U1 Part 8a)',
					$helpOf($r) === '/help/' . LL_ID . '/my-gradebook?p=' . $P, (string) $helpOf($r));

				$route->set('module.project.path', ['id' => (string) $P, 'module' => LL_ID, 'path' => 'gradebook/line/' . $lineOf('ann')]);
				$r = $get('gradebook/line/' . $lineOf('ann'));
				$check('pupil: her line\'s page has her name and no "take off" form', $r['status'] === 200
					&& str_contains($plain($r), 'Gradebook: Ann Able') && !str_contains($r['body'], 'value="take_off"'), $text($r));
				$check('pupil: ... and its Help link opens her own topic too', $helpOf($r) === '/help/' . LL_ID . '/my-gradebook?p=' . $P,
					(string) $helpOf($r));

				$r = $get('gradebook/line/' . $lineOf('bob'));
				$check('pupil: Bob\'s line\'s page is 404 for her (the owner rule, at its address)', $r['status'] === 404, $text($r));
				}
			elseif ($mode === 'takeoff')
				{
				$bob = $lineOf('bob');
				$r   = $get('gradebook/line/' . $bob);
				$check('takeoff: Bob\'s line\'s page, for Tess, has his name and the "take off" form', $r['status'] === 200
					&& str_contains($plain($r), 'Gradebook: Bob Baker') && str_contains($r['body'], 'value="take_off"'), $text($r));

				$send = [ModuleForms::ACTION_FIELD => 'take_off', ModuleForms::OCCURRENCE_FIELD => '1'];
				$r    = $post('gradebook/line/' . $bob, $send);
				$check('takeoff: the post asks first, naming the line by its pupil, "Bob Baker" (P7-Q10 A), nothing binned yet',
					$r['status'] === 200 && str_contains($plain($r), 'Bob Baker') && count($live()) === 4, $text($r));

				$r = $post('gradebook/line/' . $bob, $send + [ModuleForms::CONFIRM_FIELD => '1']);
				$check('takeoff: with the confirm, 303 to the gradebook with "Removed.", the line in the bin', $r['status'] === 303
					&& str_ends_with($r['location'], '/projects/' . $P . '/' . LL_ID . '/gradebook?done=removed') && count($live()) === 3
					&& array_filter($live(), static fn (array $l): bool => (int) $l['id'] === $bob) === [], $text($r));

				$off = $logs(LL_ID . '.enrollment.removed');
				$d   = json_decode((string) ($off[0]['details'] ?? '{}'), true);
				$check('takeoff: one ' . LL_ID . '.enrollment.removed line, by Tess, naming the line #' . $bob . ', not the pupil',
					count($off) === 1 && (int) $off[0]['actor_user_id'] === (int) $ctx['tess'] && !str_contains((string) ($off[0]['details'] ?? ''),
					'Bob'), json_encode($off) . ' ' . json_encode($d));
				}
			elseif ($mode === 'bin')
				{
				$r    = $get('gradebook');
				$want = [$lineOf('ann') => 'Ann Able', $lineOf('cy') => 'Cy Cole', $lineOf('dan') => 'Dan Dunn'];
				$check('bin: the gradebook lists Ann, Cy and Dan', $r['status'] === 200 && $listed($r) === $want, json_encode($listed($r)));
				$check('bin: ... and Bob apart, his line in the bin, with no button', str_contains($plain($r),
					'Listed, but in the bin (1): Bob Baker.') && !str_contains($r['body'], 'name="_part"'), $text($r));

				$bob   = $lineOf('bob');
				$found = [];

				foreach ($deps->moduleBin()->list($P) as $section)
					{
					foreach ($section['rows'] as $row)
						{
						$found[$row['table'] . ':' . $row['id']] = $row['title'];
						}
					}

				$check('bin: the course\'s Bin page lists the line as "Bob Baker"', $found === ['enrollment:' . $bob => 'Bob Baker'], json_encode($found));

				$restore = (new Request('POST', '/projects/' . $P . '/bin/' . LL_ID . '/enrollment/' . $bob . '/restore', [], [],
					['REQUEST_METHOD' => 'POST'] + $server, [], $app))->withRouteParams(['id' => (string) $P, 'module' => LL_ID,
					'table' => 'enrollment', 'row' => (string) $bob]);
				$r = $hit(static fn (): Response => module_row_restore($restore, $deps));
				$check('bin: restored from the Bin page (303 back to it), out of the bin', $r['status'] === 303
					&& $r['location'] === '/projects/' . $P . '/bin?done=row-restored' && count($live()) === 4, $text($r));
				}
			else
				{
				$r    = $get('gradebook');
				$want = [$lineOf('ann') => 'Ann Able', $lineOf('bob') => 'Bob Baker', $lineOf('cy') => 'Cy Cole', $lineOf('dan') => 'Dan Dunn'];
				$check('after: Ann, Bob, Cy and Dan listed again, in the order they were added', $r['status'] === 200 && $listed($r) === $want,
					json_encode($listed($r)) . ' ' . $text($r));
				}
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'LL-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$tmp  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-ll-' . bin2hex(random_bytes(4));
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

	if (preg_match('/\ALL-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' ran (tests/m2-learn-gradebook.php ' . $which . ')', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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
	$copyAs($mods . DIRECTORY_SEPARATOR . LL_ID);

	$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'M2 Learning gradebook', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
	$a    = (int) $pdo->lastInsertId();
	$keys = bfm_selftest_seed($pdo, $a);

	$person = static function (string $login, string $name, bool $owner) use ($pdo, $a, $keys): int
		{
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())')->execute(['a' => $a, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash(LL_PASSWORD), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
		$id = (int) $pdo->lastInsertId();

		if (!$owner)
			{
			$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
				->execute(['a' => $a, 'u' => $id, 'r' => $keys['basic']]);
			}

		return $id;
		};
	$owen = $person('owen@ll.local', 'Owen Owner', true);
	$tess = $person('tess@ll.local', 'Tess Teacher', false);
	$lee  = $person('lee@ll.local', 'Lee Lead', false);
	$ann  = $person('ann@ll.local', 'Ann Able', false);
	$bob  = $person('bob@ll.local', 'Bob Baker', false);
	$cy   = $person('cy@ll.local', 'Cy Cole', false);
	$dan  = $person('dan@ll.local', 'Dan Dunn', false);
	$ctx  = ['account' => $a, 'mods' => $mods, 'owen' => $owen, 'tess' => $tess, 'lee' => $lee, 'ann' => $ann, 'bob' => $bob, 'cy' => $cy,
		'dan' => $dan, 'contributor' => $keys['contributor'], 'lead' => $keys['lead']];

	if (!$child('accept', $ctx))
		{
		throw new \RuntimeException('the copy of modules-src/learn was not accepted and switched on, so its gradebook cannot be tried');
		}

	$year   = $ins('INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, NOW())',
		[$a, 'School year', '', $owen]);
	$course = $ins('INSERT INTO projects (account_id, parent_id, name, description, kind, created_by_id, created_at)'
		. ' VALUES (?, ?, ?, ?, ?, ?, NOW())', [$a, $year, 'Arithmetic', '', LL_ID . '_course', $owen]);

	// A club Tess shares with Dan and Lee: a lead's Add control lists only people they already share a project with.
	$club   = $ins('INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, NULL, ?, ?, ?, NOW())',
		[$a, 'Club', '', $owen]);

	foreach ([[$course, $tess, 'lead'], [$course, $ann, 'contributor'], [$course, $bob, 'contributor'], [$year, $cy, 'contributor'],
		[$club, $tess, 'contributor'], [$club, $dan, 'contributor'], [$club, $lee, 'contributor']] as [$p, $u, $role])
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
			. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$a, $p, $u, $keys[$role]]);
		}

	// The grants the module suggests (module.json `roles`), as "Add suggested roles" would add them.
	foreach (['lead' => ['teach', 'see_all'], 'full' => ['take', 'teach', 'see_all'], 'contributor' => ['take']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys[$role], LL_ID . '.' . $perm]);
			}
		}

	$ctx += ['course' => $course, 'year' => $year];

	foreach (['press', 'lines', 'join', 'pupil', 'takeoff', 'bin', 'after'] as $stage)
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
	$check('nothing left: no zqln table, module row, project of its kind or folder', (int) $one("SELECT COUNT(*) FROM information_schema.tables"
		. " WHERE table_schema = DATABASE() AND table_name LIKE 'm\\_zqln\\_%'") === 0 && (int) $one("SELECT COUNT(*) FROM modules WHERE id = 'zqln'") === 0
		&& (int) $one("SELECT COUNT(*) FROM projects WHERE kind LIKE 'zqln\\_%'") === 0 && !is_dir($tmp));
	}

echo 'LL ' . $pass . ' ' . $fail . "\n";
exit($fail === 0 ? 0 : 1);
