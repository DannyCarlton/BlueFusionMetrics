<?php
declare(strict_types=1);

/**
 * M1 self-test, section BE (M1 Part 17 step 27f; P17-Q1 A to Q7 A): a
 * module's data, downloaded and deleted, through the real Modules pages.
 *
 *   setup     accounts A (the site's first, for this test) and B; module
 *             zqxd (a setting, a kind, a table) and zqxe (a table), each
 *             uploaded and confirmed; zqxd's table given the site's comment
 *             and file link tables; in A three rows of zqxd (a formula, a
 *             bare negative number, one in the bin), a comment and a file
 *             with its bytes on a row, a search entry, a notification, a log
 *             line, its setting, a project of its kind; in B a zqxd row, a
 *             comment on it, its setting and a log line; in A a zqxe row,
 *             setting and log line
 *   27b       the data page: 404 for a Member, the counts for the Owner; the
 *             download: a wrong password (422, no receipt, nothing logged);
 *             the zip streamed: README, every row of A's (none of B's), the
 *             formula guard, the comment, the attached file's bytes,
 *             files.csv, settings.csv, summary.csv; the receipt for this
 *             login, the Site-log line, the file name
 *   27c       refused while on here; in another login with no download; with
 *             a download over an hour old; the name typed wrong; a wrong
 *             password; then a delete cut off part way (Deleting: the list
 *             says Finish deleting, On is refused) finished through the page
 *             with only the password: every place it reaches in A emptied
 *             (rows, comments, files, link rows, search, notifications,
 *             settings, the project's kind, its log line blanked), and
 *             nothing of B's or of zqxe's touched
 *
 * Run by bin/m1-selftest.php in a process of its own; prints FAIL lines and,
 * last, "BE <passed> <failed>".
 */

$LIFE          = 'BE';
$LIFE_IDS      = ['zqxd', 'zqxe'];
$LIFE_SETTINGS = ['zqxd_greeting', 'zqxe_greeting'];

require __DIR__ . '/m1-life-harness.php';

use Bfm\Core\Log\LogRetention;
use Bfm\Core\Modules\ModuleDataDeleter;
use Bfm\Core\Modules\ModuleTables;

try
	{
	[$A, $keysA] = $newAccount('m1-data A');
	[$B, $keysB] = $newAccount('m1-data B');
	$first       = $A;

	$owner  = $addUser($A, $keysA, 'owner@be.local', 'Olive Owner', true);
	$member = $addUser($A, $keysA, 'member@be.local', 'Mel Member', false);
	$bob    = $addUser($B, $keysB, 'bob@be.local', 'Bob Other', true);
	$tok    = $login($owner, $A);
	$pA     = $addProject($A, 'Harbor');
	$pB     = $addProject($B, 'Elsewhere');

	$install = "{table note\n    title  text 200\n    proj   project\n}\n";
	$manifest = static fn (string $id, string $name, bool $kind): string => $json(['id' => $id, 'name' => $name, 'version' => '1.0.0',
		'core' => bfm_core_version(),
		'settings' => [['name' => $id . '_greeting', 'type' => 'text', 'label' => 'Greeting', 'max' => 40, 'default' => 'Hi']]]
		+ ($kind ? ['kinds' => [['name' => $id . '_course', 'label' => 'Course', 'plural' => 'Courses',
			'levels' => [['name' => 'Unit', 'plural' => 'Units']]]]] : []));

	$done = $upload($tok, $A, 'zqxd', ['module.json' => $manifest('zqxd', 'Data Probe', true), 'install.cbs' => $install]);
	$check('setup: zqxd uploaded and confirmed', ($done['ran'] ?? []) === ['note'], json_encode($done));
	$done = $upload($tok, $A, 'zqxe', ['module.json' => $manifest('zqxe', 'Other Probe', false), 'install.cbs' => $install]);
	$check('setup: zqxe uploaded and confirmed', ($done['ran'] ?? []) === ['note'], json_encode($done));
	$check('setup: zqxd switched on here', $svc($tok, $A)->switchOn('zqxd'));

	// The site's comment and file link tables beside zqxd's table, as a
	// table taking comments and files gets them (ModuleTables, the site's SQL).
	$blocks = \CodeBaseEngine\SheetParser::parse($install, 'zqxd/install.cbs');
	$steps  = ModuleTables::steps($blocks, ['note' => ['comments' => true, 'files' => true]]);
	$sql    = ModuleTables::sql('zqxd', $steps, $boot->get(\Bfm\Core\Db\Platform::class)->tableOptions());
	$links  = 0;

	foreach (['note+comments', 'note+seen', 'note+files'] as $step)
		{
		if (isset($sql[$step]))
			{
			$pdo->exec($sql[$step]);
			$links++;
			}
		}

	$check('setup: the comment, "new" and file link tables made', $links === 3, implode(',', array_keys($sql)));

	$row = static function (string $table, int $account, string $title, ?int $project, ?string $binned = null) use ($pdo, $owner): int
		{
		$pdo->prepare('INSERT INTO `' . $table . '` (account_id, title, proj, added_by_id, deleted_at, created_at, updated_at)'
			. ' VALUES (:a, :t, :p, :b, :d, UTC_TIMESTAMP(), UTC_TIMESTAMP())')
			->execute(['a' => $account, 't' => $title, 'p' => $project, 'b' => $account === $GLOBALS['A'] ? $owner : null, 'd' => $binned]);

		return (int) $pdo->lastInsertId();
		};

	$r1 = $row('m_zqxd_note', $A, '=HYPERLINK("http://example.invalid/?"&A1)', $pA);
	$r2 = $row('m_zqxd_note', $A, '-5', $pA);
	$r3 = $row('m_zqxd_note', $A, 'In the bin', $pA, gmdate('Y-m-d H:i:s'));
	$rB = $row('m_zqxd_note', $B, 'OTHER ACCOUNT ROW', $pB);
	$rE = $row('m_zqxe_note', $A, 'OTHER MODULE ROW', $pA);

	$comment = static function (int $account, int $project, int $rowId, string $body, int $author) use ($pdo, $q): int
		{
		$pdo->prepare('INSERT INTO comments (account_id, kind, project_id, body, author_id, created_at) VALUES (?, ?, ?, ?, ?, NOW())')
			->execute([$account, 'zqxd_note', $project, $body, $author]);
		$cid = (int) $pdo->lastInsertId();
		$q('INSERT INTO m_zqxd_note_comments (account_id, comment_id, kind, row_id) VALUES (?, ?, ?, ?)', [$account, $cid, 'zqxd_note', $rowId]);

		return $cid;
		};

	$cA = $comment($A, $pA, $r1, 'A comment on the formula row', $owner);
	$cB = $comment($B, $pB, $rB, 'OTHER ACCOUNT COMMENT', $bob);

	// A file on r1, as the site stores one: stored bytes, a version, the file, the link.
	$storage = bin2hex(random_bytes(16));
	$bytes   = "hello file\n";
	@mkdir($store . DIRECTORY_SEPARATOR . $A, 0775, true);
	file_put_contents($store . DIRECTORY_SEPARATOR . $A . DIRECTORY_SEPARATOR . $storage, $bytes);
	$sfid = $fill('stored_files', ['account_id' => $A, 'storage_name' => $storage, 'size' => strlen($bytes),
		'sha256' => hash('sha256', $bytes, true), 'created_at' => gmdate('Y-m-d H:i:s')]);
	$pdo->prepare('INSERT INTO files (account_id, kind, project_id, folder_id, name, author_id, created_at) VALUES (?, ?, ?, NULL, ?, ?, NOW())')
		->execute([$A, 'zqxd_note', $pA, 'sheet.txt', $owner]);
	$fid = (int) $pdo->lastInsertId();
	$vid = $fill('file_versions', ['account_id' => $A, 'file_id' => $fid, 'number' => 1, 'stored_file_id' => $sfid,
		'uploaded_name' => 'sheet.txt', 'uploaded_by_id' => $owner, 'created_at' => gmdate('Y-m-d H:i:s')]);
	$q('UPDATE files SET current_version_id = ? WHERE id = ?', [$vid, $fid]);
	$q('INSERT INTO m_zqxd_note_files (account_id, file_id, kind, row_id) VALUES (?, ?, ?, ?)', [$A, $fid, 'zqxd_note', $r1]);

	$setting = static fn (int $account, string $key, string $value) => $q('INSERT INTO settings (account_id, setting_key, setting_value,'
		. ' updated_by_id, updated_at) VALUES (?, ?, ?, NULL, NOW())', [$account, $key, $value]);
	$setting($A, 'zqxd_greeting', 'Howdy');
	$setting($B, 'zqxd_greeting', 'B keeps this');
	$setting($A, 'zqxe_greeting', 'zqxe keeps this');

	$q('INSERT INTO search_docs (account_id, kind, thing_id, group_kind, group_id, project_id, needs, author_id, title, body, done, in_bin,'
		. ' changed_at, rules, words_hash) VALUES (?, \'zqxd_note\', ?, \'zqxd_note\', ?, ?, \'\', NULL, \'Secret\', \'Secret answer\', 0, 0,'
		. ' NOW(), 1, ?)', [$A, $r2, $r2, $pA, random_bytes(32)]);
	$q('INSERT INTO notifications (account_id, user_id, log_id, action, kind, why, project_id, thing_type, thing_id, thing_name, details,'
		. ' created_at, mail_state) VALUES (?, ?, NULL, \'zqxd.note_added\', \'zqxd_new\', \'owner\', NULL, \'zqxd_note\', ?, \'Secret\','
		. ' NULL, NOW(), \'none\')', [$A, $owner, $r2]);

	$logLine = static function (int $account, string $type, int $target, string $name) use ($pdo): int
		{
		$pdo->prepare('INSERT INTO activity_log (account_id, actor_label, action, target_type, target_id, target_name, project_id, details,'
			. ' created_at) VALUES (?, \'m1-data-pages\', ?, ?, ?, ?, NULL, ?, NOW())')
			->execute([$account, str_replace('_', '.', $type) . '_added', $type, $target, $name, json_encode(['title' => $name])]);

		return (int) $pdo->lastInsertId();
		};

	$lA = $logLine($A, 'zqxd_note', $r2, 'A secret title');
	$lB = $logLine($B, 'zqxd_note', $rB, 'OTHER ACCOUNT LINE');
	$lE = $logLine($A, 'zqxe_note', $rE, 'OTHER MODULE LINE');

	// Core's own lines about a comment and a file ON a module row, written as
	// FileService and CommentService write them (27c reading 2).
	$coreLine = static function (int $account, string $action, string $type, int $target, ?string $name, array $details) use ($pdo): int
		{
		$pdo->prepare('INSERT INTO activity_log (account_id, actor_label, action, target_type, target_id, target_name, project_id, details,'
			. ' created_at) VALUES (?, \'m1-data-pages\', ?, ?, ?, ?, NULL, ?, NOW())')
			->execute([$account, $action, $type, $target, $name, json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);

		return (int) $pdo->lastInsertId();
		};

	$fileLineA = $coreLine($A, 'file.added', 'file', $fid, 'sheet.txt', ['on' => 'zqxd_note', 'thing' => $r1, 'title' => 'A secret row title',
		'name' => 'sheet.txt', 'ending' => 'txt', 'bytes' => strlen($bytes)]);
	$renameA   = $coreLine($A, 'file.renamed', 'file', $fid, null, ['from' => 'old secret.txt', 'to' => 'sheet.txt', 'on' => 'zqxd_note']);
	$filesA    = $coreLine($A, 'files.added', 'comment', $cA, 'A secret row title', ['on' => 'zqxd_note', 'thing' => $r1,
		'title' => 'A secret row title', 'files' => ['secret one.txt', 'secret two.txt'], 'bytes' => 9]);
	$commentA  = $coreLine($A, 'comment.added', 'comment', $cA, 'A secret row title', ['on' => 'zqxd_note', 'thing' => $r1,
		'title' => 'A secret row title', 'length' => 28, 'mentions' => ['Olive Owner'], 'mention_ids' => [$owner]]);
	$fileLineB = $coreLine($B, 'file.added', 'file', 1, 'b-sheet.txt', ['on' => 'zqxd_note', 'thing' => $rB, 'title' => 'OTHER ACCOUNT ROW',
		'name' => 'b-sheet.txt', 'ending' => 'txt', 'bytes' => 1]);
	$fileLineE = $coreLine($A, 'file.added', 'file', 1, 'e-sheet.txt', ['on' => 'zqxe_note', 'thing' => $rE, 'title' => 'OTHER MODULE ROW',
		'name' => 'e-sheet.txt', 'ending' => 'txt', 'bytes' => 1]);
	$fileLineI = $coreLine($A, 'file.added', 'file', 1, 'item-sheet.txt', ['on' => 'item', 'thing' => 1, 'title' => 'An item',
		'name' => 'item-sheet.txt', 'ending' => 'txt', 'bytes' => 1]);
	$q('UPDATE projects SET kind = \'zqxd_course\' WHERE id = ?', [$pA]);

	// ================================================================ 27b
	$p = $hit(static fn () => modules_data($req('GET', '/admin/modules/data/zqxd', ['id' => 'zqxd']), $deps($login($member, $A), $A)));
	$check('27b: the data page is 404 for a Member', $p['thrown'] === \Bfm\Core\Http\NotFound::class, $p['thrown']);

	$plan = $svc($tok, $A)->dataPlan('zqxd');
	$check('27b: what it holds here: 3 rows (1 binned), 1 comment, 1 file, 1 setting',
		$plan['plan']['rows'] === 3 && $plan['plan']['binned'] === 1 && $plan['plan']['comments'] === 1 && $plan['plan']['files'] === 1
		&& $plan['plan']['settings'] === 1 && $plan['plan']['fault'] === null && $plan['receipt'] === null, json_encode($plan));

	$p = $hit(static fn () => modules_data($req('GET', '/admin/modules/data/zqxd', ['id' => 'zqxd']), $deps($tok, $A)));
	$check('27b: the data page draws for the Owner, with the password form', $p['status'] === 200 && str_contains($p['body'], 'Data Probe')
		&& str_contains($p['body'], 'name="current_password"'), $p['thrown'] . substr(strip_tags($p['body']), 0, 400));

	$receipts = static fn (): int => (int) $one('SELECT COUNT(*) FROM module_data_downloads WHERE account_id = ? AND module_id = \'zqxd\'', [$A]);

	$p = $hit(static fn () => modules_data_download($req('POST', '/admin/modules/data/zqxd', ['id' => 'zqxd'],
		['current_password' => 'Wrong-pass-1'], [], '192.0.2.31'), $deps($tok, $A)));
	$check('27b: a wrong password: the page again (422), no zip, no receipt, nothing logged', $p['status'] === 422 && $p['response'] !== null
		&& !$p['response']->isStreamed() && $receipts() === 0 && $logged($A, 'module.data_downloaded') === 0, $p['thrown'] . ' ' . $p['status']);

	$p   = $hit(static fn () => modules_data_download($req('POST', '/admin/modules/data/zqxd', ['id' => 'zqxd'], ['current_password' => PW]),
		$deps($tok, $A)));
	$zip = $streamed($p['response']);
	$check('27b: the right password streams a zip, as an attachment named by the id and the time',
		$p['status'] === 200 && $p['response'] !== null && $p['response']->isStreamed()
		&& preg_match('/\Aattachment; filename="zqxd-data-\d{8}-\d{6}\.zip"\z/', (string) $p['response']->header('Content-Disposition')) === 1
		&& $p['response']->header('Content-Type') === 'application/zip' && str_starts_with($zip, 'PK'),
		$p['thrown'] . ' ' . json_encode($p['response']?->header('Content-Disposition')));

	try
		{
		$entries = $readZip($zip);
		}
	catch (\Throwable $e)
		{
		$entries = [];
		$check('27b: the zip reads back', false, get_class($e) . ': ' . $e->getMessage());
		}

	$names  = array_keys($entries);
	$folder = (string) preg_replace('~/.*\z~s', '/', (string) ($names[0] ?? ''));
	$get    = static fn (string $name): string => (string) ($entries[$folder . $name] ?? '');
	$inZip  = 'files/note/' . $r1 . '/' . $fid . '-sheet.txt';

	$check('27b: one folder holding README, the table, its comments, the file, files.csv, settings.csv, summary.csv',
		preg_match('~\Azqxd-data-\d{8}-\d{6}/\z~', $folder) === 1 && $names === [$folder . 'README.txt', $folder . 'tables/note.csv',
		$folder . 'comments/note.csv', $folder . $inZip, $folder . 'files.csv', $folder . 'settings.csv', $folder . 'summary.csv'],
		json_encode($names));

	$note = $get('tables/note.csv');
	$check('27b: the table: UTF-8 with the byte-order mark, every row of A\'s, the binned one included',
		str_starts_with($note, "\xEF\xBB\xBF") && substr_count($note, "\r\n") === 4 && str_contains($note, 'In the bin'));
	$check('27b: the formula guard: a cell starting = gets a \' in front', str_contains($note, "\"'=HYPERLINK(\"\"http://example.invalid/?\"\"&A1)\""),
		$note);
	$check('27b: ... and a plain negative number is left as it is', str_contains($note, ',-5,'), $note);
	$check('27b: ... the person who added each row by name, no account_id column', str_contains($note, 'Olive Owner')
		&& !str_contains(strtok($note, "\r") ?: '', 'account_id'), strtok($note, "\r") ?: '');
	$check('27b: nothing of account B\'s, nothing of the other module\'s', !str_contains($zip, 'OTHER ACCOUNT') && !str_contains($zip, 'OTHER MODULE'));
	$check('27b: the comment on its row', str_contains($get('comments/note.csv'), 'A comment on the formula row')
		&& str_contains($get('comments/note.csv'), ',' . $r1 . ','), $get('comments/note.csv'));
	$check('27b: the attached file, byte for byte, where files.csv says', $get($inZip) === $bytes && str_contains($get('files.csv'), $inZip),
		$get('files.csv'));
	$check('27b: settings.csv: the stored value and the default', str_contains($get('settings.csv'), "zqxd_greeting,Howdy,Hi\r\n"),
		$get('settings.csv'));
	$check('27b: summary.csv: rows, binned, comments, files, bytes', str_contains($get('summary.csv'), "note,3,1,1,1," . strlen($bytes) . "\r\n"),
		$get('summary.csv'));
	$check('27b: README says what the guard does and that times are UTC', str_contains($get('README.txt'), 'not a plain number')
		&& str_contains($get('README.txt'), 'UTC'));

	$receipt = $svc($tok, $A)->dataPlan('zqxd')['receipt'];
	$check('27b: the receipt, for this login, fresh, with what the zip held', is_array($receipt) && $receipt['fresh']
		&& $receipt['row_count'] === 3 && $receipt['file_count'] === 1 && $receipt['zip_bytes'] === strlen($zip), json_encode($receipt));
	$check('27b: one Site-log line, module.data_downloaded', $logged($A, 'module.data_downloaded') === 1);

	// ================================================================ 27c
	$form = static fn (string $token): array => $hit(static fn () => modules_delete_form($req('GET', '/admin/modules/delete/zqxd',
		['id' => 'zqxd']), $deps($token, $A)));
	$post = static fn (string $token, string $name, string $password, string $ip = '192.0.2.10'): array => $hit(static fn ()
		=> modules_delete($req('POST', '/admin/modules/delete/zqxd', ['id' => 'zqxd'], ['confirm_name' => $name,
		'current_password' => $password], [], $ip), $deps($token, $A)));
	$rowsA = static fn (): int => (int) $one('SELECT COUNT(*) FROM m_zqxd_note WHERE account_id = ?', [$A]);

	$plan = $svc($tok, $A)->deletePlan('zqxd');
	$p    = $form($tok);
	$check('27c: on here: the page draws and says why it cannot run', $p['status'] === 200 && $has($plan['refused'], 'is on for this site')
		&& count($plan['reaches']['projects'] ?? []) === 1, $p['thrown'] . json_encode($plan['refused']));
	$p = $post($tok, 'Data Probe', PW);
	$check('27c: ... and the post is refused (422), nothing deleted', $p['status'] === 422 && $rowsA() === 3, $p['thrown'] . ' ' . $p['status']);

	$check('27c: switched off', $svc($tok, $A)->switchOff('zqxd'));

	$other = $login($owner, $A);
	$check('27c: in another login, with no download there: refused', $has($svc($other, $A)->deletePlan('zqxd')['refused'],
		'Download its data first, in this login'), json_encode($svc($other, $A)->deletePlan('zqxd')['refused']));

	$q('UPDATE module_data_downloads SET made_at = NOW() - INTERVAL 2 HOUR WHERE account_id = ? AND module_id = \'zqxd\'', [$A]);
	$check('27c: a download over an hour old: refused', $has($svc($tok, $A)->deletePlan('zqxd')['refused'], 'more than an hour ago'),
		json_encode($svc($tok, $A)->deletePlan('zqxd')['refused']));
	$q('UPDATE module_data_downloads SET made_at = NOW() WHERE account_id = ? AND module_id = \'zqxd\'', [$A]);
	$check('27c: with a fresh download in this login nothing refuses', $svc($tok, $A)->deletePlan('zqxd')['refused'] === []);

	$p = $post($tok, 'Data probe', PW);
	$check('27c: the name typed wrong (its case): the page again (422), asking for it exactly, nothing deleted', $p['status'] === 422
		&& str_contains($p['body'], 'Type the module') && $rowsA() === 3, $p['thrown'] . ' ' . $p['status']);
	$p = $post($tok, 'Data Probe', 'Wrong-pass-2', '192.0.2.32');
	$check('27c: a wrong password: the page again (422), nothing deleted', $p['status'] === 422 && $rowsA() === 3, $p['thrown'] . ' ' . $p['status']);

	// A delete cut off part way: the deleter's own time already up.
	$c   = $as($tok, $A);
	$cut = $c->get(ModuleDataDeleter::class)->run('zqxd', 'Data Probe', $owner, microtime(true) - 1);
	$check('27c: a delete cut off part way leaves it Deleting, nothing removed yet', !$cut['done']
		&& $c->get(ModuleDataDeleter::class)->underWay('zqxd') !== null && $rowsA() === 3, json_encode($cut));

	$line = array_values(array_filter($svc($tok, $A)->overview()['rows'], static fn (array $m): bool => $m['id'] === 'zqxd'))[0] ?? [];
	$check('27c: ... its line: Deleting, no Switch on', ($line['deleting'] ?? false) === true && ($line['switch'] ?? true) === false,
		json_encode($line));
	$p = $hit(static fn () => modules_index($req('GET', '/admin/modules'), $deps($tok, $A)));
	$check('27c: ... the Modules page offers Finish deleting', $p['status'] === 200 && str_contains($p['body'], 'Finish deleting'),
		$p['thrown'] . substr(strip_tags($p['body']), 0, 600));
	$check('27c: ... and On is refused', $has($refusal(static fn () => $svc($tok, $A)->switchOn('zqxd')), 'cut off part way'));

	$p = $form($tok);
	$check('27c: ... its page draws, with the delete under way', $p['status'] === 200 && $svc($tok, $A)->deletePlan('zqxd')['deleting'] !== null,
		$p['thrown']);

	$p = $post($other, '', PW);
	$check('27c: Finish deleting: only the password, in any login; back to the list, done', $p['status'] === 303
		&& $p['location'] === '/admin/modules?done=data-deleted', $p['thrown'] . ' ' . $p['status'] . ' ' . json_encode($p['location']));

	// Every place it reaches, in A.
	$count = static fn (string $sql, array $args): int => (int) $one($sql, $args);
	$check('27c: A\'s rows gone, the binned one too', $rowsA() === 0);
	$check('27c: ... the comment on its row, and the link', $count('SELECT COUNT(*) FROM comments WHERE id = ?', [$cA]) === 0
		&& $count('SELECT COUNT(*) FROM m_zqxd_note_comments WHERE account_id = ?', [$A]) === 0);
	$check('27c: ... the file on its row, and the link', $count('SELECT COUNT(*) FROM files WHERE id = ?', [$fid]) === 0
		&& $count('SELECT COUNT(*) FROM m_zqxd_note_files WHERE account_id = ?', [$A]) === 0);
	$check('27c: ... its search entry and its notification', $count('SELECT COUNT(*) FROM search_docs WHERE account_id = ? AND kind = \'zqxd_note\'',
		[$A]) === 0 && $count('SELECT COUNT(*) FROM notifications WHERE account_id = ? AND thing_type = \'zqxd_note\'', [$A]) === 0);
	$check('27c: ... its setting here', $count('SELECT COUNT(*) FROM settings WHERE account_id = ? AND setting_key = \'zqxd_greeting\'', [$A]) === 0);
	$check('27c: ... the project of its kind made plain', $one('SELECT kind FROM projects WHERE id = ?', [$pA]) === null);
	$gone = LogRetention::MODULE_DATA_GONE;
	$check('27c: ... its Site-log line blanked, who and when kept', $one('SELECT target_name FROM activity_log WHERE id = ?', [$lA]) === $gone
		&& (int) $one('SELECT target_id FROM activity_log WHERE id = ?', [$lA]) === $r2);
	$det = static fn (int $line): array => (array) json_decode((string) $one('SELECT details FROM activity_log WHERE id = ?', [$line]), true);
	$d   = $det($fileLineA);
	$check('27c: ... core\'s file.added line on its row: the file\'s name and the row\'s title blanked; kind, row, ending and size kept',
		$one('SELECT target_name FROM activity_log WHERE id = ?', [$fileLineA]) === $gone && ($d['name'] ?? '') === $gone
		&& ($d['title'] ?? '') === $gone && ($d['on'] ?? '') === 'zqxd_note' && (int) ($d['thing'] ?? 0) === $r1
		&& ($d['ending'] ?? '') === 'txt' && (int) ($d['bytes'] ?? 0) === strlen($bytes)
		&& (int) $one('SELECT target_id FROM activity_log WHERE id = ?', [$fileLineA]) === $fid, json_encode($d));
	$d = $det($renameA);
	$check('27c: ... its file.renamed line: both names blanked', ($d['from'] ?? '') === $gone && ($d['to'] ?? '') === $gone, json_encode($d));
	$d = $det($filesA);
	$check('27c: ... a files.added line (a comment with files): every file name and the title blanked',
		($d['files'] ?? null) === [$gone, $gone] && ($d['title'] ?? '') === $gone
		&& $one('SELECT target_name FROM activity_log WHERE id = ?', [$filesA]) === $gone, json_encode($d));
	$d = $det($commentA);
	$check('27c: ... a comment.added line: the title blanked, the people named in it kept',
		($d['title'] ?? '') === $gone && ($d['mentions'] ?? null) === ['Olive Owner'] && ($d['mention_ids'] ?? null) === [$owner]
		&& (int) ($d['length'] ?? 0) === 28, json_encode($d));
	$check('27c: ... core\'s file lines of B, of the other module and of an item untouched',
		$one('SELECT target_name FROM activity_log WHERE id = ?', [$fileLineB]) === 'b-sheet.txt'
		&& $one('SELECT target_name FROM activity_log WHERE id = ?', [$fileLineE]) === 'e-sheet.txt'
		&& ($det($fileLineE)['title'] ?? '') === 'OTHER MODULE ROW'
		&& $one('SELECT target_name FROM activity_log WHERE id = ?', [$fileLineI]) === 'item-sheet.txt');
	$dd = (array) json_decode((string) $one('SELECT details FROM activity_log WHERE account_id = ? AND action = \'module.data_deleted\''
		. ' ORDER BY id DESC LIMIT 1', [$A]), true);
	$check('27c: ... module.data_deleted counts the four core lines', (int) ($dd['comment_and_file_lines_blanked'] ?? -1) === 4, json_encode($dd));
	$check('27c: ... one module.data_deleted line, no longer Deleting', $logged($A, 'module.data_deleted') === 1
		&& $as($tok, $A)->get(ModuleDataDeleter::class)->underWay('zqxd') === null);

	// Nothing of another account's or another module's.
	$check('27c: B\'s row, its comment and its setting untouched', $count('SELECT COUNT(*) FROM m_zqxd_note WHERE id = ?', [$rB]) === 1
		&& $count('SELECT COUNT(*) FROM comments WHERE id = ?', [$cB]) === 1
		&& $one('SELECT setting_value FROM settings WHERE account_id = ? AND setting_key = \'zqxd_greeting\'', [$B]) === 'B keeps this');
	$check('27c: ... and B\'s log line', $one('SELECT target_name FROM activity_log WHERE id = ?', [$lB]) === 'OTHER ACCOUNT LINE');
	$check('27c: the other module\'s row, setting and log line in A untouched', $count('SELECT COUNT(*) FROM m_zqxe_note WHERE id = ?', [$rE]) === 1
		&& $one('SELECT setting_value FROM settings WHERE account_id = ? AND setting_key = \'zqxe_greeting\'', [$A]) === 'zqxe keeps this'
		&& $one('SELECT target_name FROM activity_log WHERE id = ?', [$lE]) === 'OTHER MODULE LINE');
	$check('27c: the module stays on the site, off here, its tables kept', $one('SELECT state FROM modules WHERE id = \'zqxd\'') === 'ready'
		&& $count('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', ['m_zqxd_note']) === 1);
	}
catch (\Throwable $e)
	{
	$check('ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
	}

$finish();
