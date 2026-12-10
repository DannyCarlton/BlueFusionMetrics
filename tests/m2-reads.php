<?php
declare(strict_types=1);

/**
 * M2 self-test, section RD (M2 Part 2 step 2c, closing Part 1's "Done when"):
 * a module reading a table of a module it needs (`{data ... from
 * zqra.rec}`), checked at upload and drawn for each kind of reader, through
 * the real Modules service and the real page functions, in a throwaway
 * account the Modules page is told is the site's first. Check names start RD.
 *
 *   upload   zqra (an owned table `rec` with a project column and a "see
 *            all", and its own page listing the rows) uploaded, confirmed and
 *            switched on; zqrb (needs zqra; a page whose {data} reads
 *            zqra.rec) reviewed with no fault, the review saying which table
 *            of which module it reads; confirmed and switched on
 *   refused  zqrc, which reads zqra.rec without needing zqra: refused at its
 *            file and line; a zqrb update whose {data} names a column zqra's
 *            table lacks: refused at its file and line
 *   readers  (a child each) the Owner, Tess holding "see all", Pat the parent
 *            of Anna, Anna a pupil, Otto in the project with no rows: zqrb's
 *            page lists exactly the rows zqra's own page lists for the same
 *            person (Tess all three, Pat and Anna Anna's two, Otto none; a row
 *            of another project never)
 *   off      zqra switched off refused while zqrb is on, naming zqrb; zqra off
 *            for the account anyway (written as a stray state would be):
 *            (child) zqrb is not drawn, its page 404, zqra's too
 *   update   zqra 1.1.0 dropping `detail` (read on zqrb's page), retyping
 *            `points` (read there) and `title` (its `order`), and dropping
 *            `extra` (read by nobody): refused, naming zqrb's file and line
 *            for the three it reads and nothing of zqrb's for `extra`; zqra
 *            stays 1.0.0
 *   bundle   a bundle carrying zqrd and zqre (zqre needs and reads zqrd),
 *            neither on the site: reviewed with no fault, zqre reading zqrd's
 *            table from the bundle's copy
 *
 * Run by bin/m2-selftest.php in a process of its own; prints FAIL lines and,
 * last, "RD <passed> <failed>". The parent starts the checking engine (the
 * life harness), and the engine holds one host a process, so each reader is
 * a child: this file run again with the child's name and a context file.
 */

$mode = (string) ($argv[1] ?? 'main');

if (!in_array($mode, ['main', 'look', 'off'], true))
	{
	echo "usage: m2-reads.php [look|off <context file>]\n";
	exit(2);
	}

// =========================================================== the children
if ($mode !== 'main')
	{
	if (PHP_SAPI !== 'cli')
		{
		http_response_code(403);
		exit("CLI only.\n");
		}

	$basePath = dirname(__DIR__);
	require $basePath . '/core/bootstrap.php';
	require_once $basePath . '/core/Template/helpers.php';
	require_once $basePath . '/core/pages/module-pages.php';

	$pass = 0;
	$fail = 0;
	$ctx  = json_decode((string) @file_get_contents((string) ($argv[2] ?? '')), true);
	$who  = is_array($ctx) ? (string) ($ctx['who'] ?? '?') : '?';

	$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail, $mode, $who): void
		{
		if ($ok)
			{
			$pass++;
			return;
			}

		$fail++;
		echo '  FAIL  RD ' . $mode . ' (' . $who . '): ' . $name . ($detail !== '' ? '  (' . substr($detail, 0, 900) . ')' : '') . "\n";
		};

	if (!is_array($ctx) || !isset($ctx['account'], $ctx['mods'], $ctx['user'], $ctx['project']))
		{
		echo 'RD-' . $mode . " 0 1\n";
		exit(1);
		}

	$cfg = bfm_config();
	$app = (string) ($cfg['app']['url'] ?? '');
	$A   = (int) $ctx['account'];
	$P   = (int) $ctx['project'];

	try
		{
		$c = new \Bfm\Core\Container();
		((require $basePath . '/core/services.php')($cfg))($c);
		$c->value('modules.dir', (string) $ctx['mods']);
		$tenant = $c->get(\Bfm\Core\Db\TenantContext::class);
		$tenant->bind($A);
		$sessions  = new \Bfm\Core\Auth\SessionStore($c->get(\PDO::class), $tenant, \Bfm\Core\Auth\AuthConfig::fromConfig([]));
		$new       = $sessions->create((int) $ctx['user'], 'browser', 'password', '192.0.2.9', 'm2-reads');
		[$rec, $u] = $sessions->find($new->token);
		$c->get(\Bfm\Core\Auth\SessionContext::class)->bind($rec, $u);
		$deps = $c->get(\Bfm\Core\Deps::class);

		/** One module page of the project, as the router hands it over: status, body, what it threw. */
		$get = static function (string $module, string $path) use ($deps, $app, $P): array
			{
			$req = (new \Bfm\Core\Http\Request('GET', '/projects/' . $P . '/' . $module . '/' . $path, [], [], ['REQUEST_METHOD' => 'GET',
				'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'm2-reads'], [], $app))
				->withRouteParams(['id' => (string) $P, 'module' => $module, 'path' => $path]);

			try
				{
				$r = module_page_project($req, $deps);

				return ['status' => $r->status, 'body' => $r->body(), 'thrown' => ''];
				}
			catch (\Bfm\Core\Http\NotFound)
				{
				return ['status' => 404, 'body' => '', 'thrown' => '404'];
				}
			catch (\Bfm\Core\Http\Forbidden)
				{
				return ['status' => 403, 'body' => '', 'thrown' => '403'];
				}
			catch (\Throwable $e)
				{
				return ['status' => 0, 'body' => '', 'thrown' => get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':'
					. $e->getLine()];
				}
			};

		/** The rows a page lists: "title|detail|points" each, in order. */
		$rows = static function (array $r): array
			{
			if (preg_match('~<ul class="rd">(.*?)</ul>~s', $r['body'], $m) !== 1)
				{
				return ['(no list)'];
				}

			preg_match_all('~<li>(.*?)</li>~s', $m[1], $li);

			return array_map(static fn (string $s): string => trim(html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8')), $li[1]);
			};

		if ($mode === 'look')
			{
			$own    = $get('zqra', 'mine');
			$reader = $get('zqrb', 'look');
			$mine   = $rows($own);
			$read   = $rows($reader);
			$say    = static fn (array $r): string => $r['thrown'] . ' ' . $r['status'] . ' ' . substr(trim((string) preg_replace('/\s+/', ' ',
				strip_tags($r['body']))), 0, 300);

			$check('zqra\'s own page draws', $own['status'] === 200, $say($own));
			$check('zqrb\'s page, reading zqra.rec, draws', $reader['status'] === 200, $say($reader));
			$check('zqrb\'s page lists exactly the rows zqra\'s own page lists for the same person', $read === $mine,
				json_encode(['zqrb' => $read, 'zqra' => $mine], JSON_UNESCAPED_UNICODE));

			if (is_array($ctx['expect'] ?? null))
				{
				$titles = array_map(static fn (string $s): string => (string) strstr($s . '|', '|', true), $read);
				$check('the rows are ' . ($ctx['expect'] === [] ? 'none' : implode(', ', $ctx['expect'])), $titles === $ctx['expect'],
					json_encode($read, JSON_UNESCAPED_UNICODE));
				}

			if ($read !== [] && $read !== ['(no list)'])
				{
				$check('a row reads its columns through the other module (title, detail, points)', preg_match('~\A[^|]+\|[^|]+\|\d+\z~', $read[0]) === 1,
					$read[0]);
				}

			$check('a row of another project is never listed', !in_array('Q Anna', array_map(static fn (string $s): string => (string) strstr($s . '|',
				'|', true), $read), true), json_encode($read));
			}
		else
			{
			$reg   = $c->get(\Bfm\Core\Modules\ModuleRegistry::class);
			$drawn = $reg->drawnManifests();

			$check('off: zqra is not drawn, and zqrb (which needs it) is not drawn either', !isset($drawn['zqra']) && !isset($drawn['zqrb']),
				json_encode(array_keys($drawn)));
			$check('off: the registry says why for zqrb: it needs zqra', str_contains(implode(' | ', $reg->faults()), '`zqrb`: it needs `zqra`'),
				implode(' | ', $reg->faults()));
			$check('off: zqrb\'s page is 404: its read of zqra.rec stops', $get('zqrb', 'look')['status'] === 404);
			$check('off: zqra\'s own page is 404', $get('zqra', 'mine')['status'] === 404);
			}
		}
	catch (\Throwable $e)
		{
		$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}

	echo 'RD-' . $mode . ' ' . $pass . ' ' . $fail . "\n";
	exit($fail === 0 ? 0 : 1);
	}

// ============================================================ the parent
$LIFE          = 'RD';
$LIFE_IDS      = ['zqra', 'zqrb', 'zqrc', 'zqrd', 'zqre'];
$LIFE_SETTINGS = [];

require __DIR__ . '/m1-life-harness.php';

/** Run this file again as a child: its checks are counted here. */
$child = static function (string $which, array $context) use ($tmp, $json, $check, &$pass, &$fail): bool
	{
	$file = $tmp . DIRECTORY_SEPARATOR . 'context-' . $which . '-' . bin2hex(random_bytes(3)) . '.json';
	file_put_contents($file, $json($context));

	$out  = [];
	$code = 0;
	exec('"' . PHP_BINARY . '" ' . escapeshellarg(__FILE__) . ' ' . $which . ' ' . escapeshellarg($file) . ' 2>&1', $out, $code);

	$last = (string) end($out);

	if (preg_match('/\ARD-' . $which . ' (\d+) (\d+)\z/', $last, $m) !== 1)
		{
		$check($which . ' (' . ($context['who'] ?? '') . ') ran', false, 'exit ' . $code . ': ' . implode(' | ', array_slice($out, -5)));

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

$core = bfm_core_version();

/** zqra, the owning module, at $version with install.cbs $install. */
$zqra = static fn (string $version, string $install): array => [
	'module.json' => $json(['id' => 'zqra', 'name' => 'Reads owner', 'version' => $version, 'core' => $core,
		'permissions' => [
			['name' => 'zqra.look', 'scope' => 'project', 'label' => 'See records', 'description' => 'Open the records page.'],
			['name' => 'zqra.see_all', 'scope' => 'project', 'label' => 'See every record', 'description' => 'See everyone\'s records.'],
			],
		'pages'  => [['path' => 'mine', 'sheet' => 'mine.cbs', 'kind' => 'project', 'permission' => 'zqra.look', 'title' => 'Records']],
		'tables' => ['rec' => ['see_all' => 'zqra.see_all', 'label' => 'Record', 'plural' => 'Records']]]),
	'install.cbs'    => $install,
	'pages/mine.cbs' => "{data recs\n    from   rec\n    where  course = \$project.id\n    order  title\n}\n\n{page project}\n"
		. "<ul class=\"rd\">{each r in recs}<li>{r.title}|{r.detail}|{r.points}</li>{/each}</ul>\n{/page}\n",
	];
$install10 = "{table rec\n    owned\n    title   text 100\n    detail  text 200\n    points  count\n    extra   text 50\n    course  project\n}\n";

/** A module reading zqra.rec (or $owner's) on its page; $needs its module.json `needs`; $look its page. */
$reader = static fn (string $id, string $version, array $needs, string $owner = 'zqra', ?string $look = null): array => [
	'module.json' => $json(['id' => $id, 'name' => 'Reads ' . $id, 'version' => $version, 'core' => $core] + ($needs === [] ? [] : ['needs' => $needs])
		+ ['permissions' => [['name' => $id . '.look', 'scope' => 'project', 'label' => 'See the other records', 'description' => 'Open the page.']],
		'pages' => [['path' => 'look', 'sheet' => 'look.cbs', 'kind' => 'project', 'permission' => $id . '.look', 'title' => 'Look']]]),
	'pages/look.cbs' => $look ?? "{data recs\n    from   " . $owner . ".rec\n    where  course = \$project.id\n    order  title\n}\n\n{page project}\n"
		. "<ul class=\"rd\">{each r in recs}<li>{r.title}|{r.detail}|{r.points}</li>{/each}</ul>\n{/page}\n",
	];

/** An upload reviewed (the review page's facts) and discarded: [faults with needs, the review]. */
$reviewed = static function (string $id, array $files) use ($svc, &$tok, &$A, $zipFile, $under): array
	{
	$t = $svc($tok, $A)->upload($zipFile($under($id, $files), $id . '-' . bin2hex(random_bytes(3))), $id . '.zip');
	$r = $svc($tok, $A)->review($t);
	$svc($tok, $A)->discard($t);

	return [array_merge($r['check']['faults'], $r['check']['needs']), $r['check']['review']];
	};

$tok = '';
$A   = 0;

try
	{
	[$A, $keys] = $newAccount('m2-reads A');
	$first      = $A;

	$person = static function (string $login, string $name, bool $owner) use ($addUser, &$A, &$keys, $q): int
		{
		$id = $addUser($A, $keys, $login, $name, $owner);

		if (!$owner)
			{
			$q('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (?, ?, ?, NOW())', [$A, $id, $keys['basic']]);
			}

		return $id;
		};
	$olive = $person('olive@rd.local', 'Olive Owner', true);
	$tess  = $person('tess@rd.local', 'Tess Teacher', false);
	$pat   = $person('pat@rd.local', 'Pat Parent', false);
	$anna  = $person('anna@rd.local', 'Anna Pupil', false);
	$bob   = $person('bob@rd.local', 'Bob Pupil', false);
	$otto  = $person('otto@rd.local', 'Otto Outsider', false);
	$tok   = $login($olive, $A);

	// ============================================================== upload
	$done = $upload($tok, $A, 'zqra', $zqra('1.0.0', $install10));
	$check('upload: zqra (an owned table with a "see all", its own page) added', ($done['version'] ?? '') === '1.0.0', json_encode($done));
	$check('upload: zqra on', $svc($tok, $A)->switchOn('zqra') === true);

	[$f, $review] = $reviewed('zqrb', $reader('zqrb', '1.0.0', ['zqra' => '1.0.0']));
	$check('upload: zqrb, which needs zqra and reads zqra.rec, has no fault', $f === [], implode(' | ', $f));
	$check('upload: ... and its review says which table of which module it reads, and where',
		($review['reads'] ?? null) === ['the table `rec` of `zqra` (pages/look.cbs line 1)'], json_encode($review['reads'] ?? null));
	[, $plain] = $reviewed('zqrc', ['module.json' => $json(['id' => 'zqrc', 'name' => 'Plain', 'version' => '1.0.0', 'core' => $core])]);
	$check('upload: a module reading no other module\'s table: its review lists none', ($plain['reads'] ?? null) === [],
		json_encode($plain['reads'] ?? null));

	$done = $upload($tok, $A, 'zqrb', $reader('zqrb', '1.0.0', ['zqra' => '1.0.0']));
	$check('upload: zqrb added and on', ($done['version'] ?? '') === '1.0.0' && $svc($tok, $A)->switchOn('zqrb') === true, json_encode($done));

	// ============================================================= refused
	[$f] = $reviewed('zqrc', $reader('zqrc', '1.0.0', []));
	$check('refused: zqrc reads zqra.rec without needing zqra: refused at its file and line', $has($f, 'zqrc/pages/look.cbs, line 1:')
		&& $has($f, '`zqra.rec`') && $has($f, 'does not let `zqrc`'), implode(' | ', $f));

	$bad = "{data recs\n    from   zqra.rec\n    where  colour = 1\n}\n\n{page project}\n<ul class=\"rd\">{each r in recs}<li>{r.title}</li>{/each}</ul>\n{/page}\n";
	[$f] = $reviewed('zqrb', $reader('zqrb', '1.0.1', ['zqra' => '1.0.0'], 'zqra', $bad));
	$check('refused: a zqrb update whose {data} names a column zqra.rec lacks: refused at its file and line, naming the column',
		$has($f, 'zqrb/pages/look.cbs, line ') && $has($f, 'colour'), implode(' | ', $f));

	// ======================================================== the readers
	$P = $addProject($A, 'Garden');
	$Q = $addProject($A, 'Orchard');

	foreach ([$P, $Q] as $p)
		{
		foreach ([$olive => 'contributor', $tess => 'lead', $pat => 'contributor', $anna => 'contributor', $bob => 'contributor',
			$otto => 'contributor'] as $u => $role)
			{
			$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at)"
				. " VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())", [$A, $p, $u, $keys[$role]]);
			}
		}

	// The roles' grants, and the people's Limit (Full) allowing them, as section LB grants them.
	foreach (['lead' => ['zqra.look', 'zqra.see_all', 'zqrb.look'], 'contributor' => ['zqra.look', 'zqrb.look'],
		'full' => ['zqra.look', 'zqra.see_all', 'zqrb.look']] as $role => $perms)
		{
		foreach ($perms as $perm)
			{
			$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$A, $keys[$role], $perm]);
			}
		}

	$q('INSERT INTO user_links (account_id, user_id, for_user_id, created_by_id, created_at, copy_notices) VALUES (?, ?, ?, NULL, NOW(), 0)',
		[$A, $pat, $anna]);

	foreach ([[$anna, 'A1 Anna', $P, 3], [$anna, 'A2 Anna', $P, 5], [$bob, 'B1 Bob', $P, 7], [$anna, 'Q Anna', $Q, 9]] as [$who, $title, $p, $n])
		{
		$fill('m_zqra_rec', ['account_id' => $A, 'person_id' => $who, 'title' => $title, 'detail' => 'about ' . $title, 'points' => $n,
			'extra' => 'x', 'course' => $p, 'added_by_id' => $who]);
		}

	$base = ['account' => $A, 'mods' => $mods, 'project' => $P];

	foreach ([
		['Owner (Olive)', $olive, null],
		['"see all" holder (Tess)', $tess, ['A1 Anna', 'A2 Anna', 'B1 Bob']],
		['parent (Pat, of Anna)', $pat, ['A1 Anna', 'A2 Anna']],
		['pupil (Anna)', $anna, ['A1 Anna', 'A2 Anna']],
		['outsider (Otto)', $otto, []],
		] as [$who, $user, $expect])
		{
		$child('look', $base + ['who' => $who, 'user' => $user, 'expect' => $expect]);
		}

	// ================================================================= off
	$f = $refusal(static fn () => $svc($tok, $A)->switchOff('zqra'));
	$check('off: switching zqra off while zqrb (which reads it) is on is refused, naming zqrb', $has($f, '`zqrb` needs `zqra`'), implode(' | ', $f));

	$q("UPDATE account_modules SET off_at = NOW() WHERE account_id = ? AND module_id = 'zqra'", [$A]);
	$child('off', $base + ['who' => 'Olive', 'user' => $olive]);
	$q("UPDATE account_modules SET off_at = NULL WHERE account_id = ? AND module_id = 'zqra'", [$A]);

	// ============================================================== update
	$install11 = "{table rec\n    owned\n    title   note\n    points  number\n    course  project\n}\n";
	[$f] = $reviewed('zqra', $zqra('1.1.0', $install11));
	$check('update: zqra 1.1.0 dropping `detail`, read on zqrb\'s page: refused naming zqrb\'s file and line',
		$has($f, '`zqra` 1.1.0 no longer has the column `rec.detail` (dropped or renamed), which the module `zqrb` (on in at least one account)'
		. ' reads at zqrb/pages/look.cbs line 8'), implode(' | ', $f));
	$check('update: ... retyping `points` (read on zqrb\'s page): refused naming the file and line',
		$has($f, 'changes the column `rec.points` from count to number, which the module `zqrb` (on in at least one account) reads at'
		. ' zqrb/pages/look.cbs line 8'), implode(' | ', $f));
	$check('update: ... retyping `title` (zqrb\'s {data} orders by it): refused at the {data}\'s line',
		$has($f, 'changes the column `rec.title` from text to note, which the module `zqrb` (on in at least one account) reads at'
		. ' zqrb/pages/look.cbs line 1 ({data recs})'), implode(' | ', $f));
	$check('update: ... dropping `extra`, which zqrb does not read: nothing of zqrb\'s said for it (the table rules still refuse it)',
		!$has($f, 'rec.extra') && $f !== [], implode(' | ', $f));

	$t = $svc($tok, $A)->upload($zipFile($under('zqra', $zqra('1.1.0', $install11)), 'zqra-11'), 'zqra.zip');
	$f = $refusal(static fn () => $svc($tok, $A)->confirm($t, PW, '192.0.2.10'));
	$check('update: confirming it anyway is refused; zqra stays 1.0.0', $has($f, 'zqrb/pages/look.cbs')
		&& (string) $one("SELECT version FROM modules WHERE id = 'zqra'") === '1.0.0', implode(' | ', $f));
	$svc($tok, $A)->discard($t);

	[$f] = $reviewed('zqra', $zqra('1.0.1', $install10));
	$check('update: zqra 1.0.1 keeping every column: no fault', $f === [], implode(' | ', $f));

	// ============================================================== bundle
	$kit = ['bundle' => 1, 'name' => 'Reads kit', 'version' => '1.0.0', 'description' => 'An owner and a reader.', 'theme' => 'default'];
	$zqrd = ['module.json' => $json(['id' => 'zqrd', 'name' => 'Kit owner', 'version' => '1.0.0', 'core' => $core,
		'tables' => ['rec' => ['label' => 'Record', 'plural' => 'Records']]]),
		'install.cbs' => "{table rec\n    title   text 100\n    detail  text 200\n    points  count\n    course  project\n}\n"];
	/** A bundle of zqrd and a zqre reading it, reviewed and discarded: [every fault, the modules by id]. */
	$kitReview = static function (array $zqre) use ($svc, &$tok, &$A, $json, $kit, $zqrd, $under, $zipFile): array
		{
		$entries = ['bundle.json' => $json($kit)] + $under('modules/zqrd', $zqrd) + $under('modules/zqre', $zqre);
		$bt      = $svc($tok, $A)->bundleUpload($zipFile($entries, 'kit-' . bin2hex(random_bytes(3))), 'reads-kit.zip');
		$plan    = $svc($tok, $A)->bundleReview($bt);
		$svc($tok, $A)->bundleDiscard($bt);

		return [array_merge($plan['faults'], ...array_map(static fn (array $m): array => $m['faults'], $plan['modules'])),
			array_column($plan['modules'], null, 'id')];
		};

	[$bf, $by] = $kitReview($reader('zqre', '1.0.0', ['zqrd' => '1.0.0'], 'zqrd'));
	$check('bundle: zqre reading zqrd.rec, both carried and neither on the site: no fault', $bf === [] && isset($by['zqrd'], $by['zqre']),
		implode(' | ', $bf));

	$orders = "{data recs\n    from   zqrd.rec\n    where  course = \$project.id\n    order  colour\n}\n\n{page project}\n<ul class=\"rd\">{each r in recs}<li>{r.title}</li>{/each}</ul>\n{/page}\n";
	[$bf] = $kitReview($reader('zqre', '1.0.0', ['zqrd' => '1.0.0'], 'zqrd', $orders));
	$check('bundle: ... a zqre ordering by a column the carried zqrd lacks: refused at its file and line (the bundle\'s copy is what is read)',
		$has($bf, 'zqre/pages/look.cbs, line ') && $has($bf, 'colour'), implode(' | ', $bf));
	}
catch (\Throwable $e)
	{
	$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}

$finish();
