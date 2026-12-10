<?php
declare(strict_types=1);

/**
 * E1 self-test, section RC (E1-BUILDPLAN.md Part 2): the reader and --check.
 * Included by bin/e1-selftest.php, which supplies $check, $pp (a PDO on the
 * test database), $ppDatabase, $upload and $basePath.
 *
 *   RC-S  Source: both variants open; every refusal (a wrong prefix, an "fs"
 *         site without its upload folder, a needed column missing, people's
 *         names nowhere); a 0.8.6-shaped database (names in users); text,
 *         stored files and the fingerprint
 *   RC-F  the plan: each fault in E1PpFixture::faults() handled as the
 *         answers say, one check each, and no fault without one
 *   RC-P  the plan's rules: people matched and made, roles, sub-projects'
 *         kept-out members, private marks ignored and listed, names with
 *         "::" made into parent projects (Danny 12-05), messages, tags,
 *         tickets, wiki, links, attachments; a renamed or deleted starting
 *         role stops the import
 *   RC-R  bin/projectpier-import.php --check as a separate process: its
 *         report, check.json, its exit codes; and nothing written to the site
 *         (the account's rows in every table but those BFM Cron writes for
 *         every account, and the counts of the tables an import adds to;
 *         the reader's code holds no writing statement at all)
 *
 * Makes a throwaway account (slug selftest-...) and removes it, and the
 * report folders it made, at the end.
 */

use Bfm\Core\Import\ProjectPier\Planner;
use Bfm\Core\Import\ProjectPier\SiteFacts;
use Bfm\Core\Import\ProjectPier\Source;
use Bfm\Core\Import\ProjectPier\SourceRefused;
use Bfm\Core\Auth\PasswordHasher;

require_once dirname(__DIR__) . '/tests/E1PpFixture.php';
require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';

$cfg    = bfm_config();
$dbc    = (array) ($cfg['db'] ?? []);
$appUrl = (string) ($cfg['app']['url'] ?? 'http://localhost');
$host   = strtolower((string) parse_url($appUrl, PHP_URL_HOST));
$site   = new PDO('mysql:host=' . ($dbc['host'] ?? '127.0.0.1') . ';port=' . (int) ($dbc['port'] ?? 3306) . ';dbname=' . ($dbc['database'] ?? '') . ';charset=utf8mb4',
	(string) ($dbc['username'] ?? ''), (string) ($dbc['password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

$settings = static fn (string $px, ?string $up = 'same'): array => ['host' => (string) ($dbc['host'] ?? '127.0.0.1'), 'port' => (int) ($dbc['port'] ?? 3306),
	'database' => $ppDatabase, 'user' => (string) ($dbc['username'] ?? ''), 'password' => (string) ($dbc['password'] ?? ''), 'prefix' => $px,
	'upload' => $up === 'same' ? $upload : $up];

$refused = static function (callable $fn): string
	{
	try
		{
		$fn();
		}
	catch (SourceRefused $e)
		{
		return $e->getMessage();
		}

	return '';
	};

$imports = $basePath . '/storage/imports';
$hadReports = is_dir($imports) ? glob($imports . '/projectpier-*', GLOB_ONLYDIR) : [];
$account = 0;

$rmTree = static function (string $dir) use (&$rmTree): void
	{
	foreach (scandir($dir) ?: [] as $f)
		{
		if ($f !== '.' && $f !== '..')
			{
			is_dir($dir . '/' . $f) ? $rmTree($dir . '/' . $f) : unlink($dir . '/' . $f);
			}
		}

	rmdir($dir);
	};

try
	{
	// ------------------------------------------------- the throwaway account
	$site->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
		->execute(['n' => 'E1 check test', 's' => 'selftest-e1rc-' . bin2hex(random_bytes(3)), 'z' => 'America/Chicago']);
	$account = (int) $site->lastInsertId();
	$roles   = bfm_selftest_seed($site, $account);
	$addUser = static function (string $login, string $name, ?string $contact, bool $owner) use ($site, $account, $roles): int
		{
		$site->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, contact_email, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :c, :lim, :o, 1, NOW())')->execute(['a' => $account, 'l' => $login, 'd' => $name,
			'h' => PasswordHasher::hash('a long test password for e1'), 'c' => $contact, 'lim' => $roles['full'], 'o' => $owner ? 1 : 0]);

		return (int) $site->lastInsertId();
		};

	$ownerId = $addUser('owner@' . $host, 'Test Owner', 'owner@' . $host, true);
	$annaId  = $addUser('anna@' . $host, 'Anna Here', null, false);
	$oliveId = $addUser('olive.here@' . $host, 'Olive Here', 'olive@pp.example', false);

	$facts = static fn (): SiteFacts => SiteFacts::read($site, (string) $account, $appUrl);
	$planOf = static fn (Source $s): \Bfm\Core\Import\ProjectPier\Plan => (new Planner($s, $facts(), gmdate('Y-m-d H:i:s'), \Bfm\Core\Import\ProjectPier\FileMaker::forAccount($site, $facts()->account['id'])))->build();

	// What the site holds, to show nothing is written: the rows of every
	// table naming this account, and the whole of the tables an import
	// would add to. (Not tables BFM Cron writes for every account.)
	$snapshot = static function () use ($site, $account): array
		{
		$out = [];

		foreach ($site->query("SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'account_id'")
			->fetchAll(PDO::FETCH_COLUMN) as $t)
			{
			if (!in_array($t, ['settings', 'search_docs', 'search_state', 'search_words', 'module_cursors', 'notify_cursor', 'notifications',
				'item_due_notices', 'mail_queue', 'activity_log'], true))
				{
				$st = $site->prepare('SELECT COUNT(*) FROM `' . $t . '` WHERE account_id = ?');
				$st->execute([$account]);
				$out[$t] = (int) $st->fetchColumn();
				}
			}

		foreach (['accounts', 'users', 'projects', 'items', 'discussions', 'comments', 'files', 'folders', 'tags', 'roles'] as $t)
			{
			$out['all ' . $t] = $site->query('SELECT CONCAT(COUNT(*), "/", COALESCE(MAX(id), 0)) FROM `' . $t . '`')->fetchColumn();
			}

		// The account's own people, roles and account row, every column.
		foreach (['users' => 'account_id', 'roles' => 'account_id', 'role_permissions' => 'account_id', 'accounts' => 'id'] as $t => $col)
			{
			$st = $site->prepare('SELECT * FROM `' . $t . '` WHERE `' . $col . '` = ? ORDER BY 1, 2, 3');
			$st->execute([$account]);
			$out['rows ' . $t] = md5((string) json_encode($st->fetchAll(PDO::FETCH_ASSOC)));
			}

		$st = $site->prepare('SELECT COUNT(*) FROM activity_log WHERE account_id = ?');
		$st->execute([$account]);
		$out['log'] = (int) $st->fetchColumn();

		return $out;
		};

	foreach (E1PpFixture::variants() as $px => $v)
		{
		E1PpFixture::build($pp, $px, $v['storage'] === 'fs' ? $upload : null);
		}

	$siteBefore = $snapshot();

	// ------------------------------------------------------------- S: source
	$src = Source::open($settings('pp_'));
	$old = Source::open($settings('old_', null));
	$check('RC-S pp_ opens: 0.8.8, files on disk, 42 tables in utf8', $src->version() === '0.8.8' && $src->storage() === 'fs' && count($src->tables()) === 42
		&& array_unique(array_values($src->tableCharsets())) === [array_values($src->tableCharsets())[0]] && str_starts_with(array_values($src->tableCharsets())[0], 'utf8'));
	$check('RC-S old_ opens: files in the database, 42 tables in latin1', $old->storage() === 'mysql' && count($old->tables()) === 42
		&& array_unique(array_values($old->tableCharsets())) === ['latin1']);
	$check('RC-S the plugins\' tables are found', count(array_intersect(Source::PLUGIN_TABLES, $src->tables())) === 14);

	$msg = $refused(static fn () => Source::open($settings('zz_')));
	$check('RC-S a wrong prefix is refused, naming the prefixes there', str_contains($msg, 'No ProjectPier tables with the prefix "zz_"')
		&& str_contains($msg, '"pp_"') && str_contains($msg, '"old_"'), $msg);
	$msg = $refused(static fn () => Source::open($settings('pp_', null)));
	$check('RC-S an "fs" site without its upload folder is refused', str_contains($msg, 'give a copy of its upload folder'), $msg);
	$msg = $refused(static fn () => Source::open($settings('pp_', $upload . '/not-there')));
	$check('RC-S an upload folder that is not there is refused', str_contains($msg, 'is not there or cannot be read'), $msg);
	$msg = $refused(static fn () => Source::open(['database' => ''] + $settings('pp_')));
	$check('RC-S no database named is refused', $msg !== '' && str_contains($msg, 'No ProjectPier database named'), $msg);
	$msg = $refused(static fn () => Source::open($settings('p-p')));
	$check('RC-S a prefix with other characters is refused', str_contains($msg, 'only letters, digits and _'), $msg);
	$msg = $refused(static fn () => Source::open(['password' => 'not the password'] + $settings('pp_')));
	$check('RC-S a connection that fails is refused plainly', str_contains($msg, 'Cannot connect to the ProjectPier database'), $msg);

	$pp->exec('ALTER TABLE `pp_project_tasks` DROP COLUMN `text`');
	$msg = $refused(static fn () => Source::open($settings('pp_')));
	$check('RC-S a needed column missing is refused, naming it', str_contains($msg, 'pp_project_tasks.text') && str_contains($msg, '0.8.6 to 0.9.0-dev'), $msg);
	$pp->exec('ALTER TABLE `pp_project_milestones` DROP COLUMN `goal`');
	$pp->exec('ALTER TABLE `pp_project_tasks` ADD COLUMN `text` text AFTER `task_list_id`');
	$check('RC-S an optional column missing reads as empty, and is listed', in_array('project_milestones.goal', Source::open($settings('pp_'))->missingColumns(), true));
	E1PpFixture::build($pp, 'pp_', $upload);

	// A 0.8.6 shape: names, companies and time zones in users, no contacts,
	// no sub-projects (projects.parent_id came with 0.8.8).
	$pp->exec('ALTER TABLE `pp_users` ADD COLUMN `company_id` int(10) unsigned NOT NULL default 0, ADD COLUMN `display_name` varchar(50) default NULL,'
		. " ADD COLUMN `timezone` float(4,2) NOT NULL default '0.0'");
	$pp->exec('UPDATE `pp_users` u JOIN `pp_contacts` c ON c.user_id = u.id SET u.company_id = c.company_id, u.display_name = c.display_name, u.timezone = c.timezone');
	$pp->exec('DROP TABLE `pp_contacts`');
	$pp->exec('ALTER TABLE `pp_projects` DROP COLUMN `parent_id`');
	$s86  = Source::open($settings('pp_'));
	$p86  = $planOf($s86);
	$check('RC-S a 0.8.6 database (names in users) is read: its people as in 0.8.8', $s86->version() === '0.8.6' && $p86->people[5]['name'] === "J\u{00FC}rgen Twin"
		&& $p86->people[3]['company'] === 'Acme Homeschool' && $p86->people[4]['pp_timezone'] === 5.5, $s86->version());
	$check('RC-S ... with no parent_id, every project at the top, the column listed', in_array('projects.parent_id', $s86->missingColumns(), true)
		&& $p86->projects['project:2']['parent'] === null);
	$pp->exec('ALTER TABLE `pp_users` DROP COLUMN `display_name`');
	$msg = $refused(static fn () => Source::open($settings('pp_')));
	$check('RC-S people\'s names in neither contacts nor users is refused', str_contains($msg, 'in neither pp_contacts nor pp_users'), $msg);
	E1PpFixture::build($pp, 'pp_', $upload);
	$src = Source::open($settings('pp_'));

	$wrong = [];

	foreach (E1PpFixture::fileContents() as $rid => $bytes)
		{
		foreach (['pp_' => $src, 'old_' => $old] as $px => $s)
			{
			if ($s->content($rid) !== $bytes)
				{
				$wrong[] = $px . substr($rid, 0, 6);
				}
			}
		}

	$check('RC-S every stored file\'s bytes are read back as stored (both storages)', $wrong === [], implode(', ', $wrong));
	// 0.8.6 keeps each file whole in one file_repo row: id (the key), content, order (no seq; a real 0.8.6
	// database, 12-05). Made from old_'s pieces, read back, then old_ built again.
	$pp->exec('SET SESSION group_concat_max_len = 1073741824');
	$pp->exec('CREATE TABLE `old_file_repo86` (`id` varchar(40) NOT NULL default \'\', `content` longblob NOT NULL, `order` int(10) unsigned NOT NULL default 0,'
		. ' PRIMARY KEY (`id`)) ENGINE=MyISAM');
	$pp->exec("INSERT INTO `old_file_repo86` (`id`, `content`) SELECT `id`, GROUP_CONCAT(`content` ORDER BY `seq` SEPARATOR '') FROM `old_file_repo` GROUP BY `id`");
	$pp->exec('DROP TABLE `old_file_repo`');
	$pp->exec('RENAME TABLE `old_file_repo86` TO `old_file_repo`');
	$o86   = Source::open($settings('old_', null));
	$wrong = [];

	foreach (E1PpFixture::fileContents() as $rid => $bytes)
		{
		if ($bytes !== null && $o86->content($rid) !== $bytes)
			{
			$wrong[] = substr($rid, 0, 6);
			}
		}

	$check('RC-S a 0.8.6 file_repo (each file whole in one row, no seq) is read back as stored', $wrong === []
		&& $o86->storedFiles()[sha1('rev1')]['pieces'] === 1 && $o86->storedFiles()[sha1('rev1')]['gaps'] === false, implode(', ', $wrong));
	E1PpFixture::build($pp, 'old_', null);
	$old = Source::open($settings('old_', null));

	$stored = $old->storedFiles();
	$check('RC-S file_repo\'s pieces are counted and found whole', $stored[sha1('rev1')]['pieces'] === 4 && $stored[sha1('rev1')]['gaps'] === false
		&& $stored[sha1('rev1')]['bytes'] === strlen((string) E1PpFixture::fileContents()[sha1('rev1')]));
	$fp = $src->fingerprint();
	$check('RC-S the fingerprint holds every table\'s rows and highest id', count($fp) === 42 && $fp['users'] === [7, '7'] && $fp['tags'] === [30, '30']);

	$check('RC-S text is read through the connection the source sets up, not as the site reads it', (string) $src->rows('companies')[2]['name'] === "Caf\u{00E9} M\u{00FC}ller GmbH");

	// ------------------------------------------------------------ the plans
	$plans = ['pp_' => $planOf($src), 'old_' => $planOf($old)];

	foreach ($plans as $px => $plan)
		{
		$L      = 'RC-F ' . $px;
		$T      = $plan->things;
		$tested = [];
		$has    = static fn (string $f): bool => in_array($px, E1PpFixture::faults()[$f][1], true);
		$fault  = static function (string $f, bool $ok, string $detail = '') use ($check, $L, $has, &$tested): void
			{
			$tested[] = $f;

			if ($has($f))
				{
				$check($L . ' ' . $f, $ok, $detail);
				}
			};
		$in   = static fn (array $list, string $table, string $id): bool => count(array_filter($list, static fn (array $r): bool => $r['table'] === $table && $r['id'] === $id)) === 1;
		$text = $old->textNotes();

		$fault('zero_dates', $T['milestone:2']['due'] === null && $in($plan->badDates, 'project_tasks', '4') && $in($plan->badDates, 'comments', '7')
			&& $T['task:4']['created_on'] === $T['tasklist:3']['created_on'] && !$in($plan->badDates, 'project_milestones', '2'));
		$fault('orphan_task', $in($plan->orphans, 'project_tasks', '90') && !isset($T['task:90']));
		$fault('orphan_comment', $in($plan->orphans, 'comments', '90') && !isset($T['comment:90']));
		$fault('unknown_manager', $in($plan->leftOut, 'comments', '91') && $in($plan->leftOut, 'attached_files', 'Widgets/1/1'));
		$fault('orphan_membership', $in($plan->orphans, 'project_users', '77/2') && $in($plan->orphans, 'project_users', '3/99'));
		$fault('user_no_email', $plan->people[4]['action'] === 'make' && $plan->people[4]['contact'] === null
			&& count(array_filter($plan->attention, static fn (string $a): bool => str_contains($a, 'nomail'))) === 1);
		$fault('shared_email', $plan->people[5]['contact'] === 'twin@pp.example' && $plan->people[6]['contact'] === null
			&& str_contains(implode(' ', $plan->people[6]['notes']), 'shares the email'));
		$fault('login_taken', $plan->people[7]['login'] === 'anna2@' . $host && str_contains(implode(' ', $plan->people[7]['notes']), 'numbered'), $plan->people[7]['login']);
		$fault('long_title', mb_strlen($T['task:30']['title'], 'UTF-8') <= Planner::TITLE_MAX && mb_strlen($T['task:30']['notes'], 'UTF-8') === 294
			&& $in($plan->shortened, 'project_tasks', '30'));
		$fault('anonymous_comment', $T['comment:4']['created_by'] === 'user:' . $ownerId && $T['comment:4']['anonymous'] === true
			&& str_starts_with($T['comment:4']['body'], "From Visitor Vera (anonymous in ProjectPier):\n\nLovely project!")
			&& !str_contains($T['comment:4']['body'], 'vera@') && !str_contains($T['comment:4']['body'], 'http'));
		// Danny 12-05: private marks are ignored; each thing is imported in its own project and listed in private.csv.
		$fault('private_milestone', $T['milestone:3']['project'] === 'project:1' && $T['tasklist:4']['project'] === 'project:1'
			&& $T['task:5']['project'] === 'project:1' && $T['tasklist:4']['parent'] === 'milestone:3' && $in($plan->private, 'project_milestones', '3'));
		$fault('private_list_open', $T['tasklist:5']['project'] === 'project:1' && $T['tasklist:5']['parent'] === 'nomilestone:project:1'
			&& $T['task:6']['level'] === 3 && $in($plan->private, 'project_task_lists', '5'));
		$fault('private_message', $T['message:3']['project'] === 'project:1' && $T['comment:9']['project'] === 'project:1' && $in($plan->private, 'project_messages', '3'));
		$fault('private_comment_open', ($T['comment:5']['parent'] ?? '') === 'message:1' && $in($plan->private, 'comments', '5'));
		$fault('private_file_open', isset($T['file:4'], $T['revision:5']) && $in($plan->private, 'project_files', '4'));
		$fault('private_ticket', $T['ticket:3']['project'] === 'project:1' && $T['ticket:3']['parent'] === 'tickets:project:1' && $in($plan->private, 'project_tickets', '3'));
		$fault('deep_folders', $T['folder:18']['title'] === 'Level 15 / Level 16 / Level 17' && $T['folder:18']['parent'] === 'folder:15'
			&& $T['folder:18']['depth'] === 15 && $T['folder:16']['title'] === 'Level 15' && $T['file:3']['parent'] === 'folder:18'
			&& max(array_column($plan->ofKind('folder'), 'depth')) === Planner::FOLDER_DEPTH_MAX);
		$fault('file_no_revision', !isset($T['file:5']) && $in($plan->leftOut, 'project_files', '5'));
		$fault('missing_file_content', !isset($T['file:6']) && $in($plan->leftOut, 'project_file_revisions', '6') && $in($plan->leftOut, 'project_files', '6'));
		$fault('repo_pieces_order', $T['revision:1']['bytes'] === strlen((string) E1PpFixture::fileContents()[sha1('rev1')]) && $T['revision:2']['number'] === 2);
		$fault('flat_upload', isset($T['revision:3']) && $T['revision:3']['bytes'] === strlen((string) E1PpFixture::fileContents()[sha1('rev3')]));
		// Part 6: the site's upload checks judge every version in the plan; names are unique in a place.
		$fault('refused_kind', !isset($T['file:7'], $T['revision:7']) && $in($plan->leftOut, 'project_file_revisions', '7') && $in($plan->leftOut, 'project_files', '7')
			&& count($plan->refused) === 3 && $plan->refused[0]['id'] === '7' && str_contains($plan->refused[0]['why'], '.php'), json_encode($plan->refused));
		$fault('other_kind_revision', isset($T['file:8'], $T['revision:8']) && !isset($T['revision:10']) && $in($plan->leftOut, 'project_file_revisions', '10')
			&& ($plan->refused[1]['id'] ?? '') === '10' && $T['revision:8']['number'] === 1);
		$fault('same_name_file', $T['file:1']['title'] === 'spec.txt' && $T['file:9']['title'] === 'Spec (2).txt' && $T['file:9']['parent'] === 'folder:1'
			&& str_contains($T['file:9']['note'], 'another file there') && $T['file:9']['closed'] === true && $T['file:1']['closed'] === false
			&& $T['revision:9']['uploaded'] === 'Spec.txt');
		$fault('same_name_folder', $T['folder:1']['title'] === 'Docs' && $T['folder:31']['title'] === 'DOCS (2)' && $T['folder:31']['parent'] === null);
		// Part 7: the plugins.
		$fault('wiki_folder_name', $T['folder:32']['title'] === 'wiki' && $T['wiki:project:3']['title'] === 'Wiki (2)' && $T['wiki:project:3']['parent'] === null
			&& str_contains($T['wiki:project:3']['note'], 'another folder there is named "Wiki"') && $T['wiki:project:1']['title'] === 'Wiki'
			&& $T['wikipage:3']['parent'] === 'wiki:project:3' && $T['wikipage:3']['title'] === 'Archive notes.md');
		$fault('same_name_wiki_page', $T['wikipage:1']['title'] === 'Home.md' && $T['wikipage:4']['title'] === 'home (2).md' && $T['wikipage:4']['parent'] === 'wiki:project:1'
			&& str_contains($T['wikipage:4']['note'], 'another wiki page there') && $T['wikirevision:5']['uploaded'] === 'home (2).md');
		$fault('empty_wiki_page', !isset($T['wikipage:5'], $T['wikirevision:6']) && $in($plan->leftOut, 'wiki_revisions', '6') && $in($plan->leftOut, 'wiki_pages', '5')
			&& count(array_filter($plan->refused, static fn (array $r): bool => $r['table'] === 'wiki_revisions' && $r['id'] === '6' && $r['repository'] === 'wiki:6'
			&& $r['file'] === 'wiki-page-5' && $r['bytes'] === 0)) === 1, json_encode($plan->refused));
		$fault('unsafe_link', $T['link:3']['parent'] === 'links:project:1' && $T['link:3']['body'] === 'Click me: javascript:alert(1)'
			&& $T['link:1']['body'] === "[Staging site](http://staging.acme.example/)\n\nWhere we test.", json_encode([$T['link:3']['body'], $T['link:1']['body']]));
		$fault('ticket_gone_milestone', $T['ticket:4']['project'] === 'project:4' && $T['ticket:4']['parent'] === 'tickets:project:4' && $T['tickets:project:4']['level'] === 1
			&& $T['ticket:4']['level'] === 2 && !str_contains($T['ticket:4']['notes'], 'Milestone') && $in($plan->orphans, 'project_tickets', '4')
			&& str_contains($T['ticket:1']['notes'], 'Milestone: Launch'), json_encode($T['ticket:4']));
		$fault('orphan_ticket_change', !isset($T['ticketchange:3']) && $in($plan->orphans, 'project_ticket_changes', '3') && $T['ticketchange:1']['parent'] === 'ticket:1');
		$fault('latin1_tables', array_column($plan->reportOnly['companies'], 'name')[2] === "Caf\u{00E9} M\u{00FC}ller GmbH"
			&& $T['message:4']['title'] === "Archiv f\u{00FC}r J\u{00FC}rgen");
		$fault('bad_utf8', count(array_filter($text, static fn (array $n): bool => $n['table'] === 'comments' && $n['id'] === '8')) === 1
			&& $T['comment:8']['body'] === "Bad bytes: \u{00C3}( end." && mb_check_encoding($T['comment:8']['body'], 'UTF-8'));
		$fault('no_milestones', $plan->projects['project:4']['levels'][0] === 'Task list' && $T['tasklist:6']['level'] === 1 && $T['task:7']['level'] === 2
			&& $T['tasklist:6']['parent'] === null);
		$fault('list_without_milestone', $T['tasklist:3']['parent'] === 'nomilestone:project:1' && $T['tasklist:3']['level'] === 2
			&& $T['nomilestone:project:1']['title'] === 'Without a milestone');

		$fault('due_before_start', $T['task:3']['start'] === null && $T['task:3']['due'] === '2010-02-01 00:00:00'
			&& count(array_filter($plan->badDates, static fn (array $r): bool => $r['table'] === 'project_tasks' && $r['id'] === '3' && $r['column'] === 'start_date'
			&& str_contains($r['done'], 'the start left empty'))) === 1);
		$fault('long_notes', mb_strlen($T['milestone:4']['notes'], 'UTF-8') === Planner::TEXT_MAX && str_ends_with($T['milestone:4']['notes'], '...')
			&& count(array_filter($plan->shortened, static fn (array $r): bool => $r['table'] === 'project_milestones' && $r['id'] === '4' && $r['column'] === 'notes'
			&& $r['was'] > Planner::TEXT_MAX)) === 1);
		$fault('windows_newlines', $T['tasklist:1']['notes'] === "Look and feel.\nColours too.\n\nPriority: 2\n\nScore: 5"
			&& $T['comment:6']['body'] === "Launch went well.\nThanks, all.", json_encode([$T['tasklist:1']['notes'], $T['comment:6']['body']]));
		$fault('assignee_not_member', $T['task:9']['assignee'] === 'new:3' && !empty($T['task:9']['assignee_outside']) && empty($T['task:2']['assignee_outside'])
			&& count(array_filter($plan->attention, static fn (string $a): bool => str_starts_with($a, '1 item is for someone who was not a member')
			&& str_contains($a, 'Needs a new assignee'))) === 1);

		$fault('message_author_gone', $T['message:5']['title'] === 'Message 5' && $T['message:5']['project'] === 'project:4'
			&& $T['message:5']['body'] === "From ProjectPier user 99 (no longer there):\n\n(no text)" && $T['message:5']['created_by'] === 'user:' . $ownerId
			&& $T['message:5']['closed'] === true, json_encode($T['message:5'] ?? null));
		$fault('tag_twice', isset($T['tagging:tag:project:1:important>message:1']) && $T['tag:project:1:important']['title'] === 'Important'
			&& $T['tag:project:1:important']['created_on'] === '2010-01-05 10:00:00' && $in($plan->leftOut, 'tags', '7')
			&& str_contains(array_values(array_filter($plan->leftOut, static fn (array $r): bool => $r['table'] === 'tags' && $r['id'] === '7'))[0]['why'] ?? '', 'already on that message'));
		$many = array_filter($T, static fn (array $t): bool => $t['kind'] === 'tagging' && $t['on'] === 'message:2');
		$fault('many_tags', count($many) === 20 && isset($T['tagging:tag:project:1:label 20>message:2']) && !isset($T['tagging:tag:project:1:label 21>message:2'])
			&& !isset($T['tag:project:1:label 21']) && !isset($T['tag:project:1:label 22']) && $in($plan->leftOut, 'tags', '28') && $in($plan->leftOut, 'tags', '29'),
			(string) count($many));

		$untested = array_diff(array_keys(E1PpFixture::faults()), $tested);
		$check($L . ' every fault in the list has a check', $untested === [], implode(', ', $untested));

		// ---------------------------------------------------- P: the rules
		$L = 'RC-P ' . $px;
		$check($L . ' nothing stops the import', $plan->stops === []);
		$check($L . ' Olive is matched by email to the person here; the rest are made', $plan->people[2]['action'] === 'join' && $plan->people[2]['site_id'] === $oliveId
			&& count(array_filter($plan->people, static fn (array $p): bool => $p['action'] === 'make')) === 6);
		$check($L . ' made people log in as name@site, their email the contact', $plan->people[3]['login'] === 'carl@' . $host && $plan->people[3]['contact'] === 'carl@pp.example');
		$check($L . ' a ProjectPier administrator becomes Admin, the rest Member', $plan->people[1]['site_role'] === 'admin' && $plan->people[3]['site_role'] === 'member');
		$check($L . ' a time zone unlike the account\'s is listed to set', str_starts_with($plan->people[4]['zone'], 'set their own') && $plan->people[1]['zone'] === 'the account\'s');

		$m1 = $plan->projects['project:1']['members'];
		$check($L . ' roles from permissions: Lead, Contributor, Commenter (project 1)', ($m1['new:1'] ?? '') === 'lead' && ($m1['user:' . $oliveId] ?? '') === 'lead'
			&& ($m1['new:3'] ?? '') === 'contributor' && ($m1['new:7'] ?? '') === 'commenter', json_encode($m1));
		$m3 = $plan->projects['project:3']['members'];
		$check($L . ' no permissions at all: Viewer; files only: Contributor (project 3)', ($m3['new:4'] ?? '') === 'viewer' && ($m3['new:5'] ?? '') === 'contributor'
			&& ($m3['new:1'] ?? '') === 'lead', json_encode($m3));
		$check($L . ' no "Private" sub-project: the four ProjectPier projects only (Danny 12-05)', array_keys($plan->projects) === ['project:1', 'project:2', 'project:3', 'project:4']);
		$check($L . ' a sub-project keeps out the parent\'s members who were not in it', $plan->projects['project:2']['kept_out'] === ['new:3', 'new:7']
			&& $plan->projects['project:1']['kept_out'] === [], json_encode($plan->projects['project:2']['kept_out']));
		$check($L . ' a sub-project keeps its parent; a done project its date', $plan->projects['project:2']['parent'] === 'project:1'
			&& $plan->projects['project:3']['done_on'] === '2009-12-31 17:00:00');

		$check($L . ' a message: its additional text and milestone line, the Important tag', str_contains($T['message:1']['body'], "\n\nAdditional text\n\nAgenda")
			&& str_ends_with($T['message:1']['body'], 'Milestone: Launch') && isset($T['tagging:tag:project:1:important>message:1']));
		$check($L . ' a message with comments off is closed', $T['message:2']['closed'] === true && $T['message:1']['closed'] === false);
		$check($L . ' tags: one per name in a project, whatever the case', isset($T['tag:project:1:design']) && !isset($T['tag:project:1:Design'])
			&& isset($T['tagging:tag:project:1:design>task:1']) && isset($T['tagging:tag:project:1:design>task:2']) && isset($T['tagging:tag:project:1:money>milestone:3']));
		$check($L . ' a ticket: done when closed, its changes as comments', $T['ticket:1']['done_on'] === '2010-03-02 10:00:00'
			&& str_contains($T['ticket:1']['notes'], 'Category: Bugs') && $T['ticketchange:2']['parent'] === 'ticket:1'
			&& $T['ticketchange:2']['body'] === 'Changed the status from "opened" to "fixed".');
		$check($L . ' wiki pages: Markdown files in a Wiki folder, each revision a version', $T['wikipage:1']['title'] === 'Home.md' && $T['wikipage:1']['parent'] === 'wiki:project:1'
			&& $T['wikirevision:2']['number'] === 2 && $T['wikirevision:2']['parent'] === 'wikipage:1' && $T['wikipage:2']['title'] === 'How we work.md');
		$check($L . ' links: one discussion, a comment each', $T['links:project:1']['kind'] === 'discussion' && $T['link:1']['parent'] === 'links:project:1'
			&& $T['link:1']['body'] === "[Staging site](http://staging.acme.example/)\n\nWhere we test.");
		$check($L . ' attachments: a line on the message and on the task', $T['attach:ProjectMessages/1/1']['parent'] === 'message:1'
			&& $T['attach:ProjectTasks/1/2']['file'] === 'file:2');
		$check($L . ' a comment on a file and on a milestone go on them', $T['comment:11']['parent'] === 'file:1' && $T['comment:6']['parent'] === 'milestone:1');
		$check($L . ' every made thing\'s parent is made before it, in the same project', (static function () use ($plan): bool
			{
			$seen = [];

			foreach ($plan->things as $k => $t)
				{
				if ($t['parent'] !== null && (!isset($seen[$t['parent']]) || ($plan->things[$t['parent']]['project'] !== $t['project'] && $t['kind'] !== 'tagging')))
					{
					return false;
					}

				$seen[$k] = true;
				}

			return true;
			})());
		$check($L . ' every item is level 1 to 3, one below its parent', (static function () use ($plan): bool
			{
			foreach ($plan->ofKind('item') as $t)
				{
				$want = $t['parent'] === null ? 1 : $plan->things[$t['parent']]['level'] + 1;

				if ($t['level'] !== $want || $t['level'] > 3)
					{
					return false;
					}
				}

			return true;
			})());
		$check($L . ' every thing marked private is imported in its own project and listed', (static function () use ($plan): bool
			{
			foreach (['milestone:3', 'tasklist:4', 'tasklist:5', 'task:5', 'task:6', 'message:3', 'comment:9', 'ticket:3', 'comment:5', 'file:4'] as $k)
				{
				if (($plan->things[$k]['project'] ?? '') !== 'project:1')
					{
					return false;
					}
				}

			return count($plan->private) >= 7;
			})());
		}

	// Danny 12-05: a name with "::" is a path of parent projects, made once each, under the ProjectPier parent if any.
	$pp->exec("UPDATE `pp_projects` SET `name` = CASE `id` WHEN 1 THEN 'Clients::Acme::Website Redesign' WHEN 3 THEN 'clients :: Old Archive'"
		. " WHEN 2 THEN 'Phases::Phase 2' WHEN 4 THEN 'Quick Lists::' ELSE `name` END");
	$g  = $planOf($src);
	$gp = $g->projects;
	$check('RC-P "::" names: Clients > Acme > Website Redesign; Old Archive under the same Clients (any case)', $gp['project:1']['name'] === 'Website Redesign'
		&& $gp['project:1']['parent'] === 'group:>clients::acme' && $gp['group:>clients::acme']['parent'] === 'group:>clients' && $gp['group:>clients']['parent'] === null
		&& $gp['group:>clients']['name'] === 'Clients' && $gp['project:3']['parent'] === 'group:>clients' && $gp['project:3']['name'] === 'Old Archive', json_encode(array_keys($gp)));
	$check('RC-P ... a sub-project\'s "::" parents go under its ProjectPier parent; a name ending in "::" keeps its one part', $gp['project:2']['name'] === 'Phase 2'
		&& $gp['project:2']['parent'] === 'group:project:1>phases' && $gp['group:project:1>phases']['parent'] === 'project:1' && $gp['project:4']['name'] === 'Quick Lists'
		&& $gp['project:4']['parent'] === null);
	$check('RC-P ... parent projects come before their projects, with no members, and are counted apart', (static function () use ($gp): bool
		{
		$seen = [];

		foreach ($gp as $k => $p)
			{
			if (($p['parent'] !== null && !isset($seen[$p['parent']])) || (str_starts_with($k, 'group:') && ($p['members'] !== [] || empty($p['group']))))
				{
				return false;
				}

			$seen[$k] = true;
			}

		return true;
		})() && $g->madeCounts()['group project'] === 3);
	$check('RC-P ... the Phases parent keeps out Website Redesign\'s members; Phase 2 then keeps out no one', $gp['group:project:1>phases']['kept_out'] !== []
		&& $gp['project:2']['kept_out'] === []);
	$pp->exec("UPDATE `pp_projects` SET `name` = CASE `id` WHEN 1 THEN 'Website Redesign' WHEN 2 THEN 'Website Redesign: Phase 2' WHEN 3 THEN 'Old Archive'"
		. " WHEN 4 THEN 'Quick Lists' ELSE `name` END");

	// A starting role renamed or deleted stops the import (Q5 A).
	$site->prepare('UPDATE roles SET name = ? WHERE account_id = ? AND role_key = ?')->execute(['Talker', $account, 'commenter']);
	$p = $planOf($src);
	$check('RC-P a renamed starting role stops the import, naming it', count($p->stops) === 1 && str_contains($p->stops[0], 'Commenter has been renamed "Talker"'), implode(' | ', $p->stops));
	$site->prepare('UPDATE roles SET name = ? WHERE account_id = ? AND role_key = ?')->execute(['Commenter', $account, 'commenter']);
	$site->prepare('UPDATE roles SET role_key = ? WHERE account_id = ? AND role_key = ?')->execute(['viewer-gone', $account, 'viewer']);
	$p = $planOf($src);
	$check('RC-P a deleted starting role stops the import', count($p->stops) === 1 && str_contains($p->stops[0], 'Viewer has been deleted'), implode(' | ', $p->stops));

	// ------------------------------------------------- R: the command itself
	$php = PHP_BINARY;
	$ini = $upload . '-settings.ini';
	file_put_contents($ini, "host = " . ($dbc['host'] ?? '127.0.0.1') . "\nport = " . (int) ($dbc['port'] ?? 3306) . "\ndatabase = {$ppDatabase}\nuser = "
		. ($dbc['username'] ?? '') . "\npassword = \"" . ($dbc['password'] ?? '') . "\"\nprefix = pp_\nupload = {$upload}\n");
	$run = static function (array $args) use ($php, $basePath): array
		{
		$cmd = escapeshellarg($php) . ' ' . escapeshellarg($basePath . '/bin/projectpier-import.php');

		foreach ($args as $a)
			{
			$cmd .= ' ' . escapeshellarg($a);
			}

		exec($cmd . ' 2>&1', $out, $code);

		return [$code, implode("\n", $out)];
		};

	[$code, $out] = $run(['--check', '--account=' . $account, '--settings=' . $ini]);
	$check('RC-R the check with a viewer deleted exits 1 and says why', $code === 1 && str_contains($out, 'STOPS THE IMPORT') && str_contains($out, 'The report:'), $code . ': ' . $out);
	$site->prepare('UPDATE roles SET role_key = ? WHERE account_id = ? AND role_key = ?')->execute(['viewer', $account, 'viewer-gone']);

	[$code, $out] = $run(['--check', '--account=' . $account, '--settings=' . $ini]);
	$check('RC-R --check exits 0 and names its report', $code === 0 && preg_match('~The report: (.+)/report\.md~', $out, $m) === 1, $code . ': ' . $out);
	$dir = $m[1] ?? '';
	$csv = static function (string $f) use ($dir): array
		{
		$lines = is_file($dir . '/' . $f) ? file($dir . '/' . $f, FILE_IGNORE_NEW_LINES) : [];

		return array_values(array_filter($lines, static fn (string $l): bool => $l !== ''));
		};
	$md = is_file($dir . '/report.md') ? (string) file_get_contents($dir . '/report.md') : '';
	$check('RC-R the report folder holds report.md, check.json and every CSV', $dir !== '' && is_file($dir . '/check.json')
		&& count(glob($dir . '/*.csv') ?: []) === count(\Bfm\Core\Import\ProjectPier\Report::FILES));
	$check('RC-R report.md says nothing was written and nothing stops the import', str_contains($md, 'Nothing was written to the site')
		&& str_contains($md, 'Yes. Nothing stops it.') && str_contains($md, '| projects | 3 |') && str_contains($md, 'private marks are not kept') && !str_contains($md, '`'));
	$check('RC-R report.md names the account and the Owner acting', str_contains($md, 'Into: account ' . $account . ', **E1 check test**')
		&& str_contains($md, 'acts as its Owner Test Owner'));
	$cj = json_decode((string) @file_get_contents($dir . '/check.json'), true);
	$check('RC-R check.json names the database, the account and its fingerprint', is_array($cj) && $cj['account'] === $account && $cj['source']['prefix'] === 'pp_'
		&& $cj['source']['database'] === $ppDatabase && $cj['fingerprint']['users'] === [7, '7'] && $cj['stops'] === []);
	$check('RC-R people.csv: a BOM, a header and a line per ProjectPier user', count($csv('people.csv')) === 8 && str_starts_with($csv('people.csv')[0], "\xEF\xBB\xBFProjectPier id,"));
	$check('RC-R made.csv: a line per project and thing', count($csv('made.csv')) === 1 + count($plans['pp_']->projects) + count($plans['pp_']->things));
	$check('RC-R log.csv: ProjectPier\'s log, by name', count($csv('log.csv')) === 6 && str_contains(implode("\n", $csv('log.csv')), 'Website Redesign,Kickoff,ProjectMessages'));
	$check('RC-R private.csv lists what was marked private, without its text', str_contains(implode("\n", $csv('private.csv')), 'comments,5,Website Redesign,"a comment on')
		&& !str_contains(implode("\n", $csv('private.csv')), 'Between us: the budget is tight.'));

	[$code, $out] = $run(['--check', '--account=' . $account, '--settings=' . $ini, '--prefix=zz_']);
	$check('RC-R a refused database exits 1 with the reason; a command-line value wins over the file', $code === 1 && str_contains($out, 'prefix "zz_"') && str_contains($out, 'Nothing was written'), $out);
	[$code, $out] = $run(['--check', '--import']);
	$check('RC-R --check and --import together: usage (exit 2)', $code === 2);
	[$code, $out] = $run(['--check', '--account=' . $account, '--colour=red']);
	$check('RC-R an unknown option: usage (exit 2)', $code === 2 && str_contains($out, 'Unknown option --colour'));
	[$code, $out] = $run(['--check', '--account=' . $account, '--database=' . (string) ($dbc['database'] ?? '')]);
	$check('RC-R the site\'s own database with no prefix is refused', $code === 1 && str_contains($out, 'this site\'s own database'), $out);
	[$code, $out] = $run(['--check', '--account=999999999', '--settings=' . $ini]);
	$check('RC-R an account that is not there is refused, listing the accounts', $code === 1 && str_contains($out, 'No account 999999999'), $out);

	$check('RC-R nothing was written to the site by any check', $snapshot() === $siteBefore, json_encode(array_diff_assoc($snapshot(), $siteBefore)));

	$writes = [];

	// The reader's files (Part 2). The import's own writers (Part 3 on:
	// Writer, Importer, ImportRecord, CheckRecord) are not --check's.
	foreach (['Source', 'SourceRefused', 'SiteFacts', 'Plan', 'Planner', 'Report'] as $f)
		{
		$f = $basePath . '/core/Import/ProjectPier/' . $f . '.php';

		if (preg_match_all('/\b(INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|CREATE|TRUNCATE)\b/', (string) file_get_contents($f), $mm) > 0)
			{
			$writes[] = basename($f) . ': ' . implode(' ', array_unique($mm[1]));
			}
		}

	$check('RC-R the reader\'s code holds no statement that writes', $writes === [], implode('; ', $writes));
	}
finally
	{
	if ($account > 0)
		{
		bfm_selftest_purge($site, $account);
		$e1DropBytes((int) $account);
		$site->prepare('DELETE FROM accounts WHERE id = ?')->execute([$account]);
		}

	E1PpFixture::drop($pp, 'pp_');
	E1PpFixture::drop($pp, 'old_');

	if (isset($ini) && is_file($ini))
		{
		unlink($ini);
		}

	foreach (is_dir($imports) ? (glob($imports . '/projectpier-*', GLOB_ONLYDIR) ?: []) : [] as $d)
		{
		if (!in_array($d, $hadReports, true))
			{
			$rmTree($d);
			}
		}
	}
