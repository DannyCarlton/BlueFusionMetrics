<?php
declare(strict_types=1);

/**
 * M1 self-test, section BG (M1 Part 17 step 27f; P17-Q9 A to Q12 A):
 * bundles, through the real Modules pages.
 *
 *   refused   each bundle the site refuses, at the upload or on its review:
 *             not a zip; no bundle.json; no module; a theme folder; something
 *             else at the top; bundle.json's `content` not a list of
 *             content/ files or naming one the zip lacks (M2 Part 9), `themes`, an unknown
 *             field; a setting none of its modules has; a module the upload
 *             check refuses; a module needing one neither in the bundle nor on
 *             here; and applying a refused one (422)
 *   review    "Starter kit": zqxa (a setting, a permission it suggests to
 *             Contributor, a table) and zqxb (it needs zqxa, a table); a
 *             setting the account set itself ("replaces your value"), the
 *             account's word, the suggested grants (Full implied); the page
 *             draws a tick box per change, the theme it was made for, both
 *             modules to add
 *   apply     a wrong password (422, nothing changed); a plan drawn before
 *             something changed (409, drawn afresh); a table step that fails
 *             on the second module: refused naming the step, the first added
 *             and off, nothing on, nothing else changed; the cause gone, the
 *             re-apply carries on (the first now the site's own), with the
 *             word left unticked: both on, the setting and grants made, the
 *             word not, each logged, module.bundle_applied; the same bundle
 *             again: only the word is left, applied; and once more: nothing
 *             to change
 *
 * Run by bin/m1-selftest.php in a process of its own; prints FAIL lines and,
 * last, "BG <passed> <failed>".
 */

$LIFE          = 'BG';
$LIFE_IDS      = ['zqxa', 'zqxb', 'zqxc'];
$LIFE_SETTINGS = ['zqxa_greeting'];

require __DIR__ . '/m1-life-harness.php';

use Bfm\Core\Modules\ModuleBundle;

try
	{
	[$A, $keys] = $newAccount('m1-bundle A');
	$first      = $A;

	$owner = $addUser($A, $keys, 'owner@bg.local', 'Olive Owner', true);
	$tok   = $login($owner, $A);

	$zqxa = ['module.json' => $json(['id' => 'zqxa', 'name' => 'Kit Notes', 'version' => '1.0.0', 'core' => bfm_core_version(),
		'settings' => [['name' => 'zqxa_greeting', 'type' => 'text', 'label' => 'Greeting', 'max' => 40, 'default' => 'Hi']],
		'permissions' => [['name' => 'zqxa.note.view', 'scope' => 'project', 'label' => 'See notes', 'description' => 'See the notes.',
			'roles' => ['contributor']]]]),
		'install.cbs' => "{table note\n    title  text 100\n}\n"];
	$zqxb = ['module.json' => $json(['id' => 'zqxb', 'name' => 'Kit Items', 'version' => '1.0.0', 'core' => bfm_core_version(),
		'needs' => ['zqxa' => '1.0.0']]),
		'install.cbs' => "{table item\n    title  text 100\n}\n"];
	$kit  = ['bundle' => 1, 'name' => 'Starter kit', 'version' => '1.0.0', 'description' => 'Two modules that go together.',
		'theme' => 'default', 'settings' => ['zqxa_greeting' => 'Hello'],
		'words' => ['project' => ['singular' => 'Course', 'plural' => 'Courses']], 'roles' => true];

	/** A bundle's zip entries: bundle.json and modules/<id>/... */
	$bundle = static function (?array $about, array $modules, array $more = []) use ($json, $under): array
		{
		$entries = $about === null ? [] : ['bundle.json' => $json($about)];

		foreach ($modules as $id => $files)
			{
			$entries += $under('modules/' . $id, $files);
			}

		return $entries + $more;
		};

	/** The faults a bundle is refused with, at its upload or on its review; its upload discarded. */
	$faultsOf = static function (array $entries, string $name) use ($svc, $tok, $A, $zipFile): array
		{
		$file = $zipFile($entries, $name);

		try
			{
			$token = $svc($tok, $A)->bundleUpload($file, $name . '.zip');
			}
		catch (\Bfm\Core\Modules\ModuleRefused $e)
			{
			return $e->faults;
			}

		$r = $svc($tok, $A)->bundleReview($token);
		$svc($tok, $A)->bundleDiscard($token);

		return array_merge($r['faults'], ...array_map(static fn (array $m): array => $m['faults'], $r['modules']));
		};

	// ============================================================ refused
	$notZip = $zipFile([], 'empty');
	file_put_contents($notZip, 'not a zip at all');
	$f = $refusal(static fn () => $svc($tok, $A)->bundleUpload($notZip, 'x.zip'));
	$check('refused: not a zip', $has($f, 'not a zip the site can read'), json_encode($f));

	foreach ([
		'no bundle.json'              => [$bundle(null, ['zqxa' => $zqxa]), 'There is no bundle.json at the top of the zip.'],
		'no module'                   => [$bundle($kit, [], ['modules/' => '']), 'The bundle carries no module'],
		'a theme folder'              => [$bundle($kit, ['zqxa' => $zqxa], ['themes/x/layout.tpl' => 'x']), 'a bundle carries no theme'],
		'something else at the top'   => [$bundle($kit, ['zqxa' => $zqxa], ['README.txt' => 'x']), 'holds bundle.json and a modules/ folder'],
		// M2 Part 9 step 9a: `content` is read now; refused only when it is not a list of content/ files (was "not yet").
		'`content` not a list'        => [$bundle($kit + ['content' => 'x.json'], ['zqxa' => $zqxa]), 'bundle.json: `content` must be a list'],
		'`content` naming a file the zip lacks' => [$bundle($kit + ['content' => ['x.json']], ['zqxa' => $zqxa]),
			'names x.json, which is not in the zip'],
		'`themes`'                    => [$bundle($kit + ['themes' => ['default']], ['zqxa' => $zqxa]), '`themes`: a bundle carries no theme'],
		'an unknown field'            => [$bundle($kit + ['colour' => 'blue'], ['zqxa' => $zqxa]), '`colour` is not a field a bundle has'],
		'a setting none of its modules has' => [$bundle(['settings' => ['zqxz_x' => 1]] + $kit, ['zqxa' => $zqxa]),
			'names `zqxz_x`, which none of the modules it carries has'],
		'a module the upload check refuses' => [$bundle($kit, ['zqxa' => $zqxa + ['assets/x.svg' => '<svg/>']]), 'SVG can carry script'],
		'a module needing one neither in it nor on here' => [$bundle($kit, ['zqxa' => $zqxa, 'zqxc' => ['module.json' => $json(['id' => 'zqxc',
			'name' => 'Kit Lone', 'version' => '1.0.0', 'core' => bfm_core_version(), 'needs' => ['zqxz' => '1.0.0']])]]), 'zqxz'],
		] as $what => [$entries, $words])
		{
		$f = $faultsOf($entries, 'r' . substr(md5($what), 0, 8));
		$check('refused: ' . $what, $has($f, $words), json_encode($f));
		}

	$t = $svc($tok, $A)->bundleUpload($zipFile($bundle(['settings' => ['zqxz_x' => 1]] + $kit, ['zqxa' => $zqxa]), 'refusedapply'), 'r.zip');
	$p = $hit(static fn () => modules_bundle_apply($req('POST', '/admin/modules/bundle/' . $t, ['token' => $t], ['apply' => [],
		'plan' => $svc($tok, $A)->bundleReview($t)['hash'], 'current_password' => PW]), $deps($tok, $A)));
	$check('refused: applying a refused bundle: the review again (422), nothing added', $p['status'] === 422
		&& (int) $one("SELECT COUNT(*) FROM modules WHERE id LIKE 'zqx%'") === 0, $p['thrown'] . ' ' . $p['status']);
	$svc($tok, $A)->bundleDiscard($t);
	$check('refused: none of those reached the site', (int) $one("SELECT COUNT(*) FROM modules WHERE id LIKE 'zqx%'") === 0
		&& !is_dir($mods . '/zqxa') && !is_dir($mods . '/zqxc'));

	// ============================================================= review
	$q('INSERT INTO settings (account_id, setting_key, setting_value, updated_by_id, updated_at) VALUES (?, \'zqxa_greeting\', \'Own value\','
		. ' NULL, NOW())', [$A]);

	$kitZip = static fn (string $name): string => $zipFile($bundle($kit, ['zqxa' => $zqxa, 'zqxb' => $zqxb]), $name);
	$token  = $svc($tok, $A)->bundleUpload($kitZip('kit1'), 'starter-kit.zip');
	$route  = ['token' => $token];
	$review = static fn (string $t): array => $svc($tok, $A)->bundleReview($t);
	$apply  = static fn (string $t, array $ticked, string $hash, string $password, string $ip = '192.0.2.10'): array => $hit(static fn ()
		=> modules_bundle_apply($req('POST', '/admin/modules/bundle/' . $t, ['token' => $t], ['apply' => $ticked, 'plan' => $hash,
		'current_password' => $password], [], $ip), $deps($tok, $A)));
	$state  = static fn (string $id): ?string => ($v = $one('SELECT state FROM modules WHERE id = ?', [$id])) === false ? null : (string) $v;
	$onHere = static fn (string $id): bool => (int) $one('SELECT COUNT(*) FROM account_modules WHERE account_id = ? AND module_id = ?'
		. ' AND on_at IS NOT NULL AND off_at IS NULL', [$A, $id]) === 1;
	$greet  = static fn (): string => (string) $one('SELECT setting_value FROM settings WHERE account_id = ? AND setting_key = \'zqxa_greeting\'', [$A]);
	$word   = static fn (): ?string => ($v = $one('SELECT singular FROM account_words WHERE account_id = ? AND (kind = \'\' OR kind IS NULL) AND word_key = \'project\'',
		[$A])) === false ? null : (string) $v;
	$grants = static fn (): int => (int) $one('SELECT COUNT(*) FROM role_permissions WHERE account_id = ? AND permission = \'zqxa.note.view\'', [$A]);

	$r      = $review($token);
	$keysOf = array_column($r['changes'], 'key');
	$check('review: it reads, both modules to add, zqxa first (zqxb needs it)', $r['ok'] && $r['faults'] === []
		&& array_column($r['modules'], 'id') === ['zqxa', 'zqxb'] && array_column($r['modules'], 'action') === ['add', 'add'],
		json_encode([$r['faults'], $r['modules']]));
	$check('review: the setting, the word and the suggested grants, Full implied', in_array('setting:zqxa_greeting', $keysOf, true)
		&& in_array('word::project', $keysOf, true) && in_array('grant:' . $keys['contributor'] . ':zqxa.note.view', $keysOf, true)
		&& in_array('grant:' . $keys['full'] . ':zqxa.note.view', $keysOf, true) && count($keysOf) === 4, json_encode($keysOf));
	$set = array_values(array_filter($r['changes'], static fn (array $c): bool => $c['key'] === 'setting:zqxa_greeting'))[0] ?? [];
	$check('review: the setting replaces the account\'s own value', ($set['from'] ?? null) === 'Own value' && ($set['to'] ?? null) === 'Hello',
		json_encode($set));
	$check('review: the theme it was made for, and the one here (in use: nothing offered, M3 Part 8b)', ($r['theme']['wanted'] ?? null) === 'default'
		&& ($r['theme']['here'] ?? null) === 'default' && ($r['theme']['state'] ?? null) === 'here' && (array_key_exists('key', (array) ($r['theme'] ?? [])) && $r['theme']['key'] === null),
		json_encode($r['theme']));

	$p = $hit(static fn () => modules_bundle($req('GET', '/admin/modules/bundle/' . $token, $route), $deps($tok, $A)));
	$check('review: the page draws: its name, a tick box per change, the value it replaces, the password form', $p['status'] === 200
		&& str_contains($p['body'], 'Starter kit') && substr_count($p['body'], 'name="apply[]"') === 4
		&& str_contains($p['body'], 'setting:zqxa_greeting') && str_contains($p['body'], 'Own value')
		&& str_contains($p['body'], 'name="current_password"') && str_contains($p['body'], $r['hash']),
		$p['thrown'] . substr(strip_tags($p['body']), 0, 800));

	$withoutWord = array_values(array_diff($keysOf, ['word::project']));

	// ============================================================== apply
	$p = $apply($token, $withoutWord, $r['hash'], 'Wrong-pass-7', '192.0.2.37');
	$check('apply: a wrong password: the review again (422), the ticks as they were; nothing changed', $p['status'] === 422
		&& $state('zqxa') === null && $greet() === 'Own value' && substr_count($p['body'], 'checked') >= 3, $p['thrown'] . ' ' . $p['status']);

	$p = $apply($token, $withoutWord, str_repeat('0', 40), PW);
	$check('apply: a plan that changed since: drawn afresh (409); nothing changed', $p['status'] === 409 && $state('zqxa') === null
		&& str_contains($p['body'], 'has changed since the page was drawn'), $p['thrown'] . ' ' . $p['status']);

	// zqxb's table step fails: its table is already there.
	$pdo->exec('CREATE TABLE `m_zqxb_item` (`id` INT NOT NULL PRIMARY KEY)');
	$p = $apply($token, $withoutWord, $review($token)['hash'], PW);
	$check('apply: a step that fails: refused (422), naming the step', $p['status'] === 422 && str_contains($p['body'], 'Step 2 of 2')
		&& str_contains($p['body'], 'zqxb') && str_contains($p['body'], 'carries on from this step'), $p['thrown'] . ' ' . $p['status']
		. substr(strip_tags($p['body']), 0, 800));
	$check('apply: ... the first module added and off, the second not added, nothing on, nothing else changed',
		$state('zqxa') === 'ready' && $state('zqxb') === null && !$onHere('zqxa') && $greet() === 'Own value' && $grants() === 0
		&& $logged($A, 'module.bundle_applied') === 0);
	$pdo->exec('DROP TABLE `m_zqxb_item`');

	$r = $review($token);
	$check('apply: the re-apply\'s review: zqxa now the site\'s own, zqxb still to add', array_column($r['modules'], 'action') === ['use', 'add']
		&& $r['ok'], json_encode($r['modules']));
	$p = $apply($token, $withoutWord, $r['hash'], PW);
	$check('apply: the re-apply carries on: back to the list', $p['status'] === 303 && $p['location'] === '/admin/modules?done=bundle-applied',
		$p['thrown'] . ' ' . $p['status'] . ' ' . json_encode($p['location']) . substr(strip_tags($p['body']), 0, 600));
	$check('apply: ... both Ready and on here', $state('zqxa') === 'ready' && $state('zqxb') === 'ready' && $onHere('zqxa') && $onHere('zqxb'));
	$check('apply: ... the ticked setting and grants made, the unticked word not', $greet() === 'Hello' && $grants() === 2 && $word() === null);
	$named = (int) $one('SELECT COUNT(*) FROM activity_log WHERE account_id = ? AND action <> \'module.bundle_applied\' AND details LIKE ?',
		[$A, '%Starter kit 1.0.0%']);
	$check('apply: ... each change logged as its own tab logs it, naming the bundle (two added, two on, the setting, two roles), and'
		. ' module.bundle_applied once', $named >= 6 && $logged($A, 'role.updated') >= 1 && $logged($A, 'module.bundle_applied') === 1,
		(string) $named);
	$check('apply: ... the upload is gone', $hit(static fn () => modules_bundle($req('GET', '/admin/modules/bundle/' . $token, $route),
		$deps($tok, $A)))['thrown'] === \Bfm\Core\Http\NotFound::class);

	// The same bundle again: only the word is left.
	$token = $svc($tok, $A)->bundleUpload($kitZip('kit2'), 'starter-kit.zip');
	$route = ['token' => $token];
	$r     = $review($token);
	$check('again: both kept as the site\'s own, on; only the word to change', array_column($r['modules'], 'action') === ['use', 'use']
		&& array_column($r['changes'], 'key') === ['word::project'] && !$r['nothing'], json_encode([$r['modules'], $r['changes']]));
	$p = $apply($token, ['word::project'], $r['hash'], PW);
	$check('again: applied, the word made', $p['status'] === 303 && $word() === 'Course' && $logged($A, 'module.bundle_applied') === 2,
		$p['thrown'] . ' ' . $p['status']);

	// And once more: nothing to change.
	$token = $svc($tok, $A)->bundleUpload($kitZip('kit3'), 'starter-kit.zip');
	$route = ['token' => $token];
	$r     = $review($token);
	$check('once more: nothing to change', $r['nothing'] && $r['changes'] === [], json_encode($r));
	$p = $hit(static fn () => modules_bundle($req('GET', '/admin/modules/bundle/' . $token, $route), $deps($tok, $A)));
	$check('once more: the page draws, with no tick box', $p['status'] === 200 && !str_contains($p['body'], 'name="apply[]"'), $p['thrown']);
	$p = $apply($token, [], $r['hash'], PW);
	$check('once more: applying it changes nothing and still says so', $p['status'] === 303 && $greet() === 'Hello' && $grants() === 2
		&& $word() === 'Course' && $logged($A, 'module.bundle_applied') === 3, $p['thrown'] . ' ' . $p['status']);
	$line = $q("SELECT details FROM activity_log WHERE account_id = ? AND action = 'module.bundle_applied' ORDER BY id DESC LIMIT 1", [$A])
		->fetchColumn();
	$d    = json_decode((string) $line, true);
	$check('once more: ... its line: nothing added, updated or switched on', is_array($d) && ($d['added'] ?? null) === []
		&& ($d['updated'] ?? null) === [] && ($d['on'] ?? null) === [] && ($d['settings'] ?? null) === 0, (string) $line);
	}
catch (\Throwable $e)
	{
	$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}

$finish();
