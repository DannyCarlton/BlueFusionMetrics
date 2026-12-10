<?php
declare(strict_types=1);

/**
 * M1 self-test, section BF (M1 Part 17 step 27f; P17-Q3 A, Q8 A, Q13 A,
 * Q14 A): "Remove from the site" and the backup it keeps, through the real
 * Modules pages.
 *
 *   setup     account A (the site's first, for this test), two Owners (each
 *             gets at most two wrong passwords); module zqxr (a setting, a
 *             permission, a kind, a table) and zqxs (it needs zqxr), each
 *             uploaded and confirmed; zqxr on here, a row in its table, a
 *             project of its kind, a delete of its data marked cut off, its
 *             setting, two role grants and a word for its kind
 *   27d       the removal page draws and lists every refusal at once (on
 *             here, a delete cut off, a row, a project of its kind, zqxs
 *             needing it); the post is refused with them (422) and nothing
 *             changes; each cause taken away, zqxs removed first; a wrong
 *             password (422); then a full removal: its tables dropped, its
 *             folder deleted (the site wrote it), its setting, grants and word
 *             gone, the row removed, module.removed logged, the backup listed
 *             under Removed modules
 *   27d2      one of the grants' roles deleted since; the backup's page draws
 *             what restoring puts back and names the grant it cannot; restore
 *             with a wrong password (422); download with a wrong password,
 *             then the zip (backup.json and the module's files); restore: the
 *             module back, Ready and off, its setting, the grant that can go
 *             back and its word, the skipped one counted; restoring again is
 *             refused while it is on the site; delete with a wrong password,
 *             then deleted
 *
 * Run by bin/m1-selftest.php in a process of its own; prints FAIL lines and,
 * last, "BF <passed> <failed>".
 */

$LIFE          = 'BF';
$LIFE_IDS      = ['zqxr', 'zqxs'];
$LIFE_SETTINGS = ['zqxr_greeting'];

require __DIR__ . '/m1-life-harness.php';

use Bfm\Core\Modules\ModuleBackups;

try
	{
	[$A, $keys] = $newAccount('m1-remove A');
	$first      = $A;

	$owner = $addUser($A, $keys, 'owner@bf.local', 'Olive Owner', true);
	$other = $addUser($A, $keys, 'otto@bf.local', 'Otto Owner', true);
	$tok   = $login($owner, $A);
	$tok2  = $login($other, $A);
	$pA    = $addProject($A, 'Harbor');

	$install = "{table note\n    title  text 200\n    proj   project\n}\n";
	$zqxr    = ['module.json' => $json(['id' => 'zqxr', 'name' => 'Remove Probe', 'version' => '1.2.0', 'core' => bfm_core_version(),
		'settings' => [['name' => 'zqxr_greeting', 'type' => 'text', 'label' => 'Greeting', 'max' => 40, 'default' => 'Hi']],
		'permissions' => [['name' => 'zqxr.note.view', 'scope' => 'project', 'label' => 'See notes', 'description' => 'See the notes.']],
		'kinds' => [['name' => 'zqxr_course', 'label' => 'Course', 'plural' => 'Courses', 'levels' => [['name' => 'Unit', 'plural' => 'Units']]]],
		]), 'install.cbs' => $install, 'data/readme.tsv' => "kept\tbyte for byte\n"];

	$done = $upload($tok, $A, 'zqxr', $zqxr);
	$check('setup: zqxr uploaded and confirmed', ($done['ran'] ?? []) === ['note'], json_encode($done));
	$done = $upload($tok, $A, 'zqxs', ['module.json' => $json(['id' => 'zqxs', 'name' => 'Needs Probe', 'version' => '1.0.0',
		'core' => bfm_core_version(), 'needs' => ['zqxr' => '1.0.0']])]);
	$check('setup: zqxs (needs zqxr) uploaded and confirmed', is_array($done) && array_key_exists('update', $done) && $done['update'] === null
		&& ($done['id'] ?? '') === 'zqxs', json_encode($done));
	$check('setup: zqxr on here', $svc($tok, $A)->switchOn('zqxr'));

	$q('INSERT INTO m_zqxr_note (account_id, title, proj, created_at, updated_at) VALUES (?, \'A row\', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
		[$A, $pA]);
	$q('UPDATE projects SET kind = \'zqxr_course\' WHERE id = ?', [$pA]);
	$q('UPDATE account_modules SET deleting_at = NOW() WHERE account_id = ? AND module_id = \'zqxr\'', [$A]);
	$q('INSERT INTO settings (account_id, setting_key, setting_value, updated_by_id, updated_at) VALUES (?, \'zqxr_greeting\', \'Kept\', NULL, NOW())',
		[$A]);
	$q('INSERT INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, \'zqxr.note.view\'), (?, ?, \'zqxr.note.view\')',
		[$A, $keys['contributor'], $A, $keys['commenter']]);
	$q('INSERT INTO account_words (account_id, kind, word_key, singular, plural, updated_by_id, created_at, updated_at)'
		. ' VALUES (?, \'zqxr_course\', \'member\', \'Pupil\', \'Pupils\', NULL, NOW(), NOW())', [$A]);

	// Site-log lines removal blanks (27d reading 1 A, 27c reading 2): the
	// module's own, and core's file line about a file on its row; core's file
	// line on an item is the control.
	$line = static function (string $action, string $type, string $name, array $details) use ($q, $A): int
		{
		$q('INSERT INTO activity_log (account_id, actor_label, action, target_type, target_id, target_name, project_id, details, created_at)'
			. ' VALUES (?, \'m1-remove-pages\', ?, ?, 1, ?, NULL, ?, NOW())',
			[$A, $action, $type, $name, json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);

		return (int) $q('SELECT LAST_INSERT_ID()')->fetchColumn();
		};
	$ownLine  = $line('zqxr.note_added', 'zqxr_note', 'A secret row', ['title' => 'A secret row']);
	$fileLine = $line('file.added', 'file', 'secret.txt', ['on' => 'zqxr_note', 'thing' => 1, 'title' => 'A secret row', 'name' => 'secret.txt',
		'ending' => 'txt', 'bytes' => 3]);
	$itemLine = $line('file.added', 'file', 'item.txt', ['on' => 'item', 'thing' => 1, 'title' => 'An item', 'name' => 'item.txt',
		'ending' => 'txt', 'bytes' => 3]);

	$dirR   = $mods . DIRECTORY_SEPARATOR . 'zqxr';
	$form   = static fn (string $token, string $id): array => $hit(static fn () => modules_remove_form($req('GET', '/admin/modules/remove/'
		. $id, ['id' => $id]), $deps($token, $A)));
	$remove = static fn (string $token, string $id, string $password, string $ip = '192.0.2.10'): array => $hit(static fn ()
		=> modules_remove($req('POST', '/admin/modules/remove/' . $id, ['id' => $id], ['current_password' => $password], [], $ip),
		$deps($token, $A)));
	$state  = static fn (string $id): ?string => ($v = $one('SELECT state FROM modules WHERE id = ?', [$id])) === false ? null : (string) $v;
	$tables = static fn (): int => (int) $one("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()"
		. " AND table_name LIKE 'm\\_zqxr\\_%'");

	// ================================================================ 27d
	$refused = $svc($tok, $A)->removePlan('zqxr')['plan']['refused'];
	$p       = $form($tok, 'zqxr');
	$check('27d: the removal page draws', $p['status'] === 200 && str_contains($p['body'], 'Remove Probe'), $p['thrown']);

	foreach ([
		'on here'                => 'It is on for an account',
		'a delete cut off'       => 'Deleting its data was cut off part way',
		'a row in its table'     => 'Its tables still hold 1 row',
		'a project of its kind'  => 'of its kind `zqxr_course`',
		'another module needs it' => '`zqxs` needs it',
		] as $what => $words)
		{
		$check('27d: refused: ' . $what, $has($refused, $words), json_encode($refused));
		}

	$check('27d: ... every refusal at once, five', count($refused) === 5, json_encode($refused));

	$p = $remove($tok, 'zqxr', PW);
	$check('27d: the post with the right password is refused with them (422); nothing changed', $p['status'] === 422
		&& str_contains($p['body'], 'needs it') && $state('zqxr') === 'ready' && $tables() === 1 && is_dir($dirR), $p['thrown'] . ' ' . $p['status']);

	// Each cause taken away.
	$check('27d: switched off', $svc($tok, $A)->switchOff('zqxr'));
	$q('UPDATE account_modules SET deleting_at = NULL WHERE account_id = ? AND module_id = \'zqxr\'', [$A]);
	$q('DELETE FROM m_zqxr_note WHERE account_id = ?', [$A]);
	$q('UPDATE projects SET kind = NULL WHERE id = ?', [$pA]);
	$check('27d: four causes gone, the module that needs it remains', $svc($tok, $A)->removePlan('zqxr')['plan']['refused'] !== []
		&& count($svc($tok, $A)->removePlan('zqxr')['plan']['refused']) === 1, json_encode($svc($tok, $A)->removePlan('zqxr')['plan']['refused']));

	$p = $remove($tok, 'zqxs', PW);
	$check('27d: zqxs removed first: back to the list, its folder deleted', $p['status'] === 303 && $p['location'] === '/admin/modules?done=removed'
		&& $state('zqxs') === 'removed' && !is_dir($mods . '/zqxs'), $p['thrown'] . ' ' . $p['status'] . ' ' . json_encode($p['location']));
	$check('27d: nothing refuses zqxr now', $svc($tok, $A)->removePlan('zqxr')['plan']['refused'] === []);

	$p = $remove($tok2, 'zqxr', 'Wrong-pass-3', '192.0.2.33');
	$check('27d: a wrong password: the page again (422); nothing changed', $p['status'] === 422 && $state('zqxr') === 'ready' && $tables() === 1,
		$p['thrown'] . ' ' . $p['status']);

	$p = $remove($tok, 'zqxr', PW);
	$check('27d: the removal: back to the list', $p['status'] === 303 && $p['location'] === '/admin/modules?done=removed',
		$p['thrown'] . ' ' . $p['status'] . ' ' . json_encode($p['location']));
	$check('27d: ... its tables dropped, its folder deleted (the site wrote it)', $tables() === 0 && !is_dir($dirR));
	$check('27d: ... its setting, both grants and its word gone', (int) $one('SELECT COUNT(*) FROM settings WHERE setting_key = \'zqxr_greeting\'') === 0
		&& (int) $one('SELECT COUNT(*) FROM role_permissions WHERE permission = \'zqxr.note.view\'') === 0
		&& (int) $one('SELECT COUNT(*) FROM account_words WHERE kind = \'zqxr_course\'') === 0);
	$gone = \Bfm\Core\Log\LogRetention::MODULE_DATA_GONE;
	$fd   = (array) json_decode((string) $one('SELECT details FROM activity_log WHERE id = ?', [$fileLine]), true);
	$check('27d: ... its own Site-log line blanked', $one('SELECT target_name FROM activity_log WHERE id = ?', [$ownLine]) === $gone);
	$check('27d: ... core\'s file.added line on its row: file name and row title blanked, kind and size kept',
		$one('SELECT target_name FROM activity_log WHERE id = ?', [$fileLine]) === $gone && ($fd['name'] ?? '') === $gone
		&& ($fd['title'] ?? '') === $gone && ($fd['on'] ?? '') === 'zqxr_note' && (int) ($fd['bytes'] ?? 0) === 3, json_encode($fd));
	$check('27d: ... core\'s file line on an item untouched', $one('SELECT target_name FROM activity_log WHERE id = ?', [$itemLine]) === 'item.txt');
	$check('27d: ... the row removed, its steps forgotten, module.removed logged', $state('zqxr') === 'removed'
		&& (int) $one('SELECT COUNT(*) FROM migrations WHERE module_id = \'zqxr\'') === 0 && $logged($A, 'module.removed') === 2);

	$removed = array_values(array_filter($svc($tok, $A)->overview()['removed'], static fn (array $b): bool
		=> str_starts_with((string) ($b['backup'] ?? ''), 'zqxr-')));
	$backup  = (string) ($removed[0]['backup'] ?? '');
	$check('27d: ... the backup is listed under Removed modules, finished', count($removed) === 1
		&& preg_match(ModuleBackups::NAME, $backup) === 1 && ($removed[0]['removedAt'] ?? null) !== null
		&& ($removed[0]['settings'] ?? 0) === 1 && ($removed[0]['grants'] ?? 0) === 2 && ($removed[0]['words'] ?? 0) === 1, json_encode($removed));
	$p = $hit(static fn () => modules_index($req('GET', '/admin/modules'), $deps($tok, $A)));
	$check('27d: ... and on the Modules page, linked', $p['status'] === 200 && str_contains($p['body'], '/admin/modules/removed/' . $backup),
		$p['thrown'] . substr(strip_tags($p['body']), 0, 600));

	// =============================================================== 27d2
	// The Commenter role deleted since: its grant has nowhere to go back to.
	$q('DELETE FROM role_permissions WHERE role_id = ?', [$keys['commenter']]);
	$q('DELETE FROM roles WHERE id = ?', [$keys['commenter']]);

	$route   = ['backup' => $backup];
	$page    = static fn (string $token): array => $hit(static fn () => modules_backup($req('GET', '/admin/modules/removed/' . $backup, $route),
		$deps($token, $A)));
	$restore = static fn (string $token, string $password, string $ip = '192.0.2.10'): array => $hit(static fn ()
		=> modules_backup_restore($req('POST', '/admin/modules/removed/' . $backup . '/restore', $route, ['current_password' => $password], [],
		$ip), $deps($token, $A)));
	$down    = static fn (string $token, string $password, string $ip = '192.0.2.10'): array => $hit(static fn ()
		=> modules_backup_download($req('POST', '/admin/modules/removed/' . $backup . '/download', $route, ['current_password' => $password],
		[], $ip), $deps($token, $A)));
	$delete  = static fn (string $token, string $password, string $ip = '192.0.2.10'): array => $hit(static fn ()
		=> modules_backup_delete($req('POST', '/admin/modules/removed/' . $backup . '/delete', $route, ['current_password' => $password], [],
		$ip), $deps($token, $A)));

	$plan = $svc($tok, $A)->restorePlan($backup);
	$p    = $page($tok);
	$check('27d2: the backup\'s page draws, nothing refusing', $p['status'] === 200 && str_contains($p['body'], 'Remove Probe')
		&& $plan['faults'] === [], $p['thrown'] . json_encode($plan['faults']));
	$check('27d2: ... what restoring puts back: the setting and the word', count($plan['settings']) === 1 && $plan['settings'][0]['ok']
		&& count($plan['words']) === 1 && $plan['words'][0]['ok'], json_encode([$plan['settings'], $plan['words']]));
	$okGrants = array_values(array_filter($plan['grants'], static fn (array $g): bool => $g['ok']));
	$noGrants = array_values(array_filter($plan['grants'], static fn (array $g): bool => !$g['ok']));
	$check('27d2: ... one grant, and the one whose role was deleted since named with why', count($okGrants) === 1 && count($noGrants) === 1
		&& str_contains((string) $noGrants[0]['why'], 'was deleted since') && str_contains($p['body'], 'was deleted since'),
		json_encode($plan['grants']));

	$p = $restore($tok2, 'Wrong-pass-4', '192.0.2.34');
	$check('27d2: restore with a wrong password: the page again (422); nothing restored', $p['status'] === 422 && $state('zqxr') === 'removed'
		&& !is_dir($dirR), $p['thrown'] . ' ' . $p['status']);

	$p = $down($tok, 'Wrong-pass-5', '192.0.2.35');
	$check('27d2: download with a wrong password: the page again (422), no zip, nothing logged', $p['status'] === 422
		&& $p['response'] !== null && !$p['response']->isStreamed() && $logged($A, 'module.backup_downloaded') === 0, $p['thrown'] . ' ' . $p['status']);

	$p   = $down($tok, PW);
	$zip = $streamed($p['response']);

	try
		{
		$entries = $readZip($zip);
		}
	catch (\Throwable $e)
		{
		$entries = [];
		$check('27d2: the backup zip reads back', false, get_class($e) . ': ' . $e->getMessage());
		}

	$check('27d2: download: an attachment named by the backup, holding backup.json and the module\'s files',
		$p['status'] === 200 && (string) $p['response']?->header('Content-Disposition') === 'attachment; filename="' . $backup . '.zip"'
		&& isset($entries['backup.json'], $entries['files/zqxr/module.json'], $entries['files/zqxr/install.cbs'], $entries['files/zqxr/data/readme.tsv'])
		&& $entries['files/zqxr/data/readme.tsv'] === "kept\tbyte for byte\n" && $entries['files/zqxr/install.cbs'] === $install,
		$p['thrown'] . ' ' . json_encode(array_keys($entries)));
	$about = json_decode((string) ($entries['backup.json'] ?? ''), true);
	$check('27d2: ... backup.json says what it holds', is_array($about) && ($about['id'] ?? '') === 'zqxr' && ($about['version'] ?? '') === '1.2.0'
		&& count($about['grants'] ?? []) === 2, json_encode($about));
	$check('27d2: ... module.backup_downloaded logged', $logged($A, 'module.backup_downloaded') === 1);

	$p = $restore($tok, PW);
	$check('27d2: restore: back to the list, saying some could not be put back', $p['status'] === 303
		&& $p['location'] === '/admin/modules?done=restored-skipped', $p['thrown'] . ' ' . $p['status'] . ' ' . json_encode($p['location']));
	$check('27d2: ... the module back, Ready at its version, its folder and table again', $state('zqxr') === 'ready'
		&& $one('SELECT version FROM modules WHERE id = \'zqxr\'') === '1.2.0' && is_file($dirR . '/data/readme.tsv') && $tables() === 1);
	$check('27d2: ... off in every account', (int) $one('SELECT COUNT(*) FROM account_modules WHERE module_id = \'zqxr\' AND on_at IS NOT NULL'
		. ' AND off_at IS NULL') === 0);
	$check('27d2: ... its setting and word back, the grant that could go back', $one('SELECT setting_value FROM settings WHERE account_id = ?'
		. ' AND setting_key = \'zqxr_greeting\'', [$A]) === 'Kept'
		&& $one('SELECT singular FROM account_words WHERE account_id = ? AND kind = \'zqxr_course\' AND word_key = \'member\'', [$A]) === 'Pupil'
		&& (int) $one('SELECT COUNT(*) FROM role_permissions WHERE account_id = ? AND role_id = ? AND permission = \'zqxr.note.view\'',
			[$A, $keys['contributor']]) === 1
		&& (int) $one('SELECT COUNT(*) FROM role_permissions WHERE permission = \'zqxr.note.view\'') === 1);
	$line = $q("SELECT details FROM activity_log WHERE account_id = ? AND action = 'module.restored' ORDER BY id DESC LIMIT 1", [$A])->fetchColumn();
	$d    = json_decode((string) $line, true);
	$check('27d2: ... module.restored logged with what went back and what was skipped', is_array($d) && ($d['settings'] ?? null) === 1
		&& ($d['grants'] ?? null) === 1 && ($d['words'] ?? null) === 1 && ($d['skipped'] ?? null) === 1, (string) $line);

	$p = $restore($tok, PW);
	$check('27d2: restoring again while it is on the site: refused (422), naming why', $p['status'] === 422
		&& str_contains($p['body'], 'is on the site'), $p['thrown'] . ' ' . $p['status']);

	$p = $delete($tok, 'Wrong-pass-6', '192.0.2.36');
	$check('27d2: delete with a wrong password: the page again (422); the backup kept', $p['status'] === 422
		&& is_dir($base . '/storage/modules-removed/' . $backup), $p['thrown'] . ' ' . $p['status']);

	$p = $delete($tok2, PW);
	$check('27d2: delete: back to the list, the backup gone, module.backup_deleted logged', $p['status'] === 303
		&& $p['location'] === '/admin/modules?done=backup-deleted' && !is_dir($base . '/storage/modules-removed/' . $backup)
		&& $logged($A, 'module.backup_deleted') === 1, $p['thrown'] . ' ' . $p['status'] . ' ' . json_encode($p['location']));
	$check('27d2: ... and no longer listed', array_filter($svc($tok, $A)->overview()['removed'], static fn (array $b): bool => ($b['backup'] ?? '')
		=== $backup) === []);
	$check('27d2: ... its page is 404', $page($tok)['thrown'] === \Bfm\Core\Http\NotFound::class);
	}
catch (\Throwable $e)
	{
	$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}

$finish();
