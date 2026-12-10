<?php
declare(strict_types=1);

/**
 * M2 self-test, section CK (M2 Part 10 step 10b): the Modules list's kept
 * check (ModuleAdminService::cachedCheck) and a module that reads a needed
 * module's tables. Found by m2-pages-check on 11-25: with both folders copied
 * in and the needed one accepted first, the reading one stayed Faulty with no
 * Accept, because its check was kept from before the needed one was ready and
 * nothing in the key moved. The key now also holds the site's module rows and
 * the modules on anywhere. Check names start CK.
 *
 * One account, Olive its Owner, the Modules page answering for it. zqka (an
 * owned table `rec` and its page) and zqkb (needs zqka; a page whose {data}
 * reads zqka.rec) are written straight into the modules folder, as a person
 * copies folders in, never uploaded.
 *
 *   before  the list, zqka not accepted: zqkb is not offered Accept, and its
 *           check is kept (the cache file is written)
 *   kept    a second list with nothing changed answers from the kept check
 *           (a mark written into the cache file is what the list shows)
 *   ready   zqka accepted with Olive's password and switched on: the list no
 *           longer uses the kept check (the mark is gone), and zqkb is "Not
 *           yet accepted" with "Accept it"
 *   accept  zqkb accepted and switched on
 *
 * Run by bin/m2-selftest.php (part 4) in a process of its own; prints FAIL
 * lines and, last, "CK <passed> <failed>". Everything is removed at the end.
 */

$LIFE          = 'CK';
$LIFE_IDS      = ['zqka', 'zqkb'];
$LIFE_SETTINGS = [];

require __DIR__ . '/m1-life-harness.php';

$core = bfm_core_version();

$zqka = [
	'module.json'    => $json(['id' => 'zqka', 'name' => 'Kept owner', 'version' => '1.0.0', 'core' => $core,
		'permissions' => [
			['name' => 'zqka.look', 'scope' => 'project', 'label' => 'See records', 'description' => 'Open the records page.'],
			['name' => 'zqka.see_all', 'scope' => 'project', 'label' => 'See every record', 'description' => 'See everyone\'s records.'],
			],
		'pages'  => [['path' => 'mine', 'sheet' => 'mine.cbs', 'kind' => 'project', 'permission' => 'zqka.look', 'title' => 'Records']],
		'tables' => ['rec' => ['see_all' => 'zqka.see_all', 'label' => 'Record', 'plural' => 'Records']]]),
	'install.cbs'    => "{table rec\n    owned\n    title   text 100\n    points  count\n    course  project\n}\n",
	'pages/mine.cbs' => "{data recs\n    from   rec\n    where  course = \$project.id\n    order  title\n}\n\n{page project}\n"
		. "<ul class=\"ck\">{each r in recs}<li>{r.title}|{r.points}</li>{/each}</ul>\n{/page}\n",
	];

$zqkb = [
	'module.json'    => $json(['id' => 'zqkb', 'name' => 'Kept reader', 'version' => '1.0.0', 'core' => $core, 'needs' => ['zqka' => '1.0.0'],
		'permissions' => [['name' => 'zqkb.look', 'scope' => 'project', 'label' => 'See the other records', 'description' => 'Open the page.']],
		'pages' => [['path' => 'look', 'sheet' => 'look.cbs', 'kind' => 'project', 'permission' => 'zqkb.look', 'title' => 'Look']]]),
	'pages/look.cbs' => "{data recs\n    from   zqka.rec\n    where  course = \$project.id\n    order  title\n}\n\n{page project}\n"
		. "<ul class=\"ck\">{each r in recs}<li>{r.title}|{r.points}</li>{/each}</ul>\n{/page}\n",
	];

/** The list's line for $id: [state, words, action, name]. */
$line = static function (string $token, int $account, string $id) use ($svc): array
	{
	foreach ($svc($token, $account)->overview()['rows'] as $r)
		{
		if (($r['id'] ?? null) === $id)
			{
			return [(string) ($r['state'] ?? ''), (string) ($r['words'] ?? ''), (string) ($r['action'] ?? ''), (string) ($r['name'] ?? '')];
			}
		}

	return ['(no line)', '', '', ''];
	};

$kept = $base . '/storage/cache/modules/zqkb.json';

try
	{
	[$A, $keys] = $newAccount('m2-check-cache A');
	$first      = $A;
	$olive      = $addUser($A, $keys, 'olive@ck.local', 'Olive Owner', true);
	$tok        = $login($olive, $A);

	// Both folders copied in, as a person does (not uploaded).
	foreach ($under('zqka', $zqka) + $under('zqkb', $zqkb) as $path => $text)
		{
		$file = $mods . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
		@mkdir(dirname($file), 0775, true);
		file_put_contents($file, $text);
		}

	// ============================================================== before
	$a = $line($tok, $A, 'zqka');
	$b = $line($tok, $A, 'zqkb');
	$check('before: zqka is offered Accept', $a[2] === 'Accept it' || $a[2] === 'Make its tables', json_encode($a));
	$check('before: zqkb (needs zqka, which is not accepted) is not offered Accept', $b[0] !== 'new' && $b[2] !== 'Accept it', json_encode($b));
	clearstatcache(true, $kept);
	$saved = is_file($kept) ? json_decode((string) file_get_contents($kept), true) : null;
	$check('before: zqkb\'s check is kept (its cache file written, with its key)', is_array($saved) && is_string($saved['key'] ?? null)
		&& is_array($saved['check'] ?? null), $kept);

	// ================================================================ kept
	if (is_array($saved) && is_array($saved['check'] ?? null))
		{
		$saved['check']['name'] = 'CK kept mark';
		file_put_contents($kept, json_encode($saved));
		}

	$b = $line($tok, $A, 'zqkb');
	$check('kept: a second list with nothing changed answers from the kept check', $b[3] === 'CK kept mark', json_encode($b));

	// =============================================================== ready
	$done = $svc($tok, $A)->accept('zqka', PW, '192.0.2.10');
	$check('ready: zqka accepted with Olive\'s password (its tables made)', (int) $one("SELECT COUNT(*) FROM modules WHERE id = 'zqka' AND state = 'ready'") === 1,
		json_encode($done));
	$check('ready: zqka switched on', $svc($tok, $A)->switchOn('zqka') === true);

	$b = $line($tok, $A, 'zqkb');
	$check('ready: the kept check is not used once zqka is ready and on (the mark is gone)', $b[3] !== 'CK kept mark', json_encode($b));
	$check('ready: zqkb is "Not yet accepted", offered "Accept it"', $b[0] === 'new' && $b[1] === 'Not yet accepted' && $b[2] === 'Accept it',
		json_encode($b));

	// ============================================================== accept
	$svc($tok, $A)->accept('zqkb', PW, '192.0.2.10');
	$check('accept: zqkb accepted and switched on', (int) $one("SELECT COUNT(*) FROM modules WHERE id = 'zqkb' AND state = 'ready'") === 1
		&& $svc($tok, $A)->switchOn('zqkb') === true);
	$b = $line($tok, $A, 'zqkb');
	$check('accept: its line is Ready now', $b[0] !== 'faulty' && $b[0] !== 'new' && $b[0] !== 'needs', json_encode($b));
	}
catch (\Throwable $e)
	{
	$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}

$finish();
