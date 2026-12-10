<?php
declare(strict_types=1);

/**
 * E1 self-test, section PF (E1-BUILDPLAN.md Part 1): the made-up ProjectPier
 * database itself. Builds both variants (tests/E1PpFixture.php) in the test
 * database and checks that every table, every row count and every fault the
 * later sections rely on is really there. Included by bin/e1-selftest.php,
 * which supplies $check(name, ok, detail), $pp (a PDO on the test database)
 * and $upload (an empty folder for the "fs" variant's files).
 *
 *   PF-T  every table of both variants, with ProjectPier's columns
 *   PF-N  the row counts
 *   PF-F  each fault in E1PpFixture::faults(), one check each, and no fault
 *         without a check
 *   PF-C  the file contents: "fs" found by name anywhere under the upload
 *         folder, "mysql" put together from file_repo's pieces in seq order
 */

require_once dirname(__DIR__) . '/tests/E1PpFixture.php';

$expected = [
	'users' => 7, 'contacts' => 8, 'companies' => 3, 'projects' => 4, 'project_users' => 14, 'project_milestones' => 4,
	'project_task_lists' => 9, 'project_tasks' => 13, 'project_messages' => 5, 'comments' => 13, 'project_folders' => 21,
	'project_files' => 9, 'project_file_revisions' => 10, 'attached_files' => 3, 'tags' => 30, 'project_tickets' => 4,
	'project_ticket_changes' => 3, 'wiki_pages' => 5, 'wiki_revisions' => 6, 'project_links' => 3, 'project_times' => 2,
	'reminders' => 1, 'project_forms' => 1, 'application_logs' => 5, 'permissions' => 20, 'plugins' => 8,
	];

$one = static function (string $sql, array $args = []) use ($pp): mixed
	{
	$st = $pp->prepare($sql);
	$st->execute($args);
	return $st->fetchColumn();
	};

$readAs = static function (string $names, callable $fn) use ($pp): mixed
	{
	$pp->exec('SET NAMES ' . $names);

	try
		{
		return $fn();
		}
	finally
		{
		$pp->exec('SET NAMES utf8mb4');
		}
	};

$findByName = static function (string $dir, string $name): ?string
	{
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));

	foreach ($it as $f)
		{
		if ($f->isFile() && $f->getFilename() === $name)
			{
			return $f->getPathname();
			}
		}

	return null;
	};

$tables = E1PpFixture::tables();
$check('PF there are 42 tables, 14 of them the plugins\'', count($tables) === 42
	&& count(array_intersect(E1PpFixture::PLUGIN_TABLES, array_keys($tables))) === 14);

foreach (E1PpFixture::variants() as $px => $v)
	{
	$counts = E1PpFixture::build($pp, $px, $v['storage'] === 'fs' ? $upload : null);
	$L      = $px === 'pp_' ? 'PF pp_' : 'PF old_';

	// ---------------------------------------------------------------- T
	$bad = [];

	foreach ($tables as $t => $cols)
		{
		$want = [];

		foreach ($cols as $c)
			{
			if (preg_match('/\A`([A-Za-z0-9_]+)` /', $c, $m) === 1)
				{
				$want[] = $m[1];
				}
			}

		try
			{
			$have = array_column($pp->query('SHOW COLUMNS FROM `' . $px . $t . '`')->fetchAll(PDO::FETCH_ASSOC), 'Field');
			}
		catch (\PDOException $e)
			{
			$have = [];
			}

		if ($have !== $want)
			{
			$bad[] = $t;
			}
		}

	$check($L . '-T every table with its columns, in order', $bad === [], implode(', ', $bad));
	$engines = $pp->query("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '"
		. str_replace('_', '\\_', $px) . "%'")->fetchAll(PDO::FETCH_ASSOC);
	$check($L . '-T 42 tables, all MyISAM', count($engines) === 42 && count(array_filter($engines, static fn ($r) => $r['ENGINE'] !== 'MyISAM')) === 0);

	// ---------------------------------------------------------------- N
	$off = [];

	foreach ($expected as $t => $n)
		{
		if (($counts[$t] ?? -1) !== $n)
			{
			$off[] = $t . ' ' . ($counts[$t] ?? '?') . ' not ' . $n;
			}
		}

	$check($L . '-N the row counts', $off === [], implode('; ', $off));
	$check($L . '-N the storage setting', $one('SELECT value FROM `' . $px . "config_options` WHERE name = 'file_storage_adapter'") === $v['storage']);

	// ---------------------------------------------------------------- F
	$has = static fn (string $f): bool => in_array($px, E1PpFixture::faults()[$f][1], true);
	$tested = [];
	$fault = static function (string $f, bool $ok) use ($check, $L, $has, &$tested): void
		{
		$tested[] = $f;

		if ($has($f))
			{
			$check($L . '-F ' . $f, $ok);
			}
		};

	$fault('zero_dates', (int) $one('SELECT COUNT(*) FROM `' . $px . "project_milestones` WHERE id = 2 AND CAST(due_date AS CHAR) = '0000-00-00 00:00:00'") === 1
		&& (int) $one('SELECT COUNT(*) FROM `' . $px . "project_tasks` WHERE id = 4 AND CAST(created_on AS CHAR) = '0000-00-00 00:00:00'") === 1
		&& (int) $one('SELECT COUNT(*) FROM `' . $px . "comments` WHERE id = 7 AND CAST(created_on AS CHAR) = '0000-00-00 00:00:00'") === 1);
	$fault('orphan_task', (int) $one('SELECT task_list_id FROM `' . $px . 'project_tasks` WHERE id = 90') === 999
		&& (int) $one('SELECT COUNT(*) FROM `' . $px . 'project_task_lists` WHERE id = 999') === 0);
	$fault('orphan_comment', (int) $one('SELECT rel_object_id FROM `' . $px . 'comments` WHERE id = 90') === 404
		&& (int) $one('SELECT COUNT(*) FROM `' . $px . 'project_messages` WHERE id = 404') === 0);
	$fault('unknown_manager', $one('SELECT rel_object_manager FROM `' . $px . 'comments` WHERE id = 91') === 'ProjectPolls'
		&& (int) $one('SELECT COUNT(*) FROM `' . $px . "attached_files` WHERE rel_object_manager = 'Widgets'") === 1);
	$fault('orphan_membership', (int) $one('SELECT COUNT(*) FROM `' . $px . 'project_users` pu LEFT JOIN `' . $px . 'projects` p ON p.id = pu.project_id WHERE p.id IS NULL') === 1
		&& (int) $one('SELECT COUNT(*) FROM `' . $px . 'project_users` pu LEFT JOIN `' . $px . 'users` u ON u.id = pu.user_id WHERE u.id IS NULL') === 1);
	$fault('user_no_email', $one('SELECT email FROM `' . $px . 'users` WHERE id = 4') === '');
	$fault('shared_email', (int) $one('SELECT COUNT(*) FROM `' . $px . "users` WHERE LOWER(email) = 'twin@pp.example'") === 2
		&& $one('SELECT email FROM `' . $px . 'users` WHERE id = 5') !== $one('SELECT email FROM `' . $px . 'users` WHERE id = 6'));
	$fault('login_taken', $one('SELECT username FROM `' . $px . 'users` WHERE id = 7') === 'anna');
	$fault('long_title', (int) $one('SELECT CHAR_LENGTH(text) FROM `' . $px . 'project_tasks` WHERE id = 30') === 294);
	$fault('anonymous_comment', $one('SELECT CONCAT(is_anonymous, "|", COALESCE(created_by_id, "none"), "|", author_name) FROM `' . $px . 'comments` WHERE id = 4') === '1|none|Visitor Vera');
	$fault('private_milestone', (int) $one('SELECT is_private FROM `' . $px . 'project_milestones` WHERE id = 3') === 1
		&& (int) $one('SELECT COUNT(*) FROM `' . $px . 'project_task_lists` WHERE milestone_id = 3 AND is_private = 0') === 1
		&& (int) $one('SELECT COUNT(*) FROM `' . $px . 'project_tasks` WHERE task_list_id = 4') === 1);
	$fault('private_list_open', $one('SELECT CONCAT(is_private, "|", milestone_id) FROM `' . $px . 'project_task_lists` WHERE id = 5') === '1|0');
	$fault('private_message', (int) $one('SELECT is_private FROM `' . $px . 'project_messages` WHERE id = 3') === 1
		&& (int) $one('SELECT COUNT(*) FROM `' . $px . "comments` WHERE rel_object_manager = 'ProjectMessages' AND rel_object_id = 3") === 1);
	$fault('private_comment_open', (int) $one('SELECT is_private FROM `' . $px . 'comments` WHERE id = 5') === 1
		&& (int) $one('SELECT is_private FROM `' . $px . 'project_messages` WHERE id = 1') === 0);
	$fault('private_file_open', (int) $one('SELECT f.is_private FROM `' . $px . 'project_files` f WHERE f.id = 4') === 1
		&& (int) $one('SELECT folder_id FROM `' . $px . 'project_files` WHERE id = 4') === 1);
	$fault('private_ticket', (int) $one('SELECT is_private FROM `' . $px . 'project_tickets` WHERE id = 3') === 1);

	$depth = 0;
	$at    = (int) $one('SELECT folder_id FROM `' . $px . 'project_files` WHERE id = 3');

	while ($at !== 0 && $depth < 50)
		{
		$depth++;
		$at = (int) $one('SELECT parent_id FROM `' . $px . 'project_folders` WHERE id = ?', [$at]);
		}

	$fault('deep_folders', $depth === 17);
	$fault('file_no_revision', (int) $one('SELECT COUNT(*) FROM `' . $px . 'project_file_revisions` WHERE file_id = 5') === 0);

	$rev6 = (string) $one('SELECT repository_id FROM `' . $px . 'project_file_revisions` WHERE id = 6');
	$fault('missing_file_content', $v['storage'] === 'fs' ? $findByName($upload, $rev6) === null
		: (int) $one('SELECT COUNT(*) FROM `' . $px . 'file_repo` WHERE id = ?', [$rev6]) === 0);

	$rev1 = (string) $one('SELECT repository_id FROM `' . $px . 'project_file_revisions` WHERE id = 1');
	$fault('repo_pieces_order', $v['storage'] === 'mysql'
		&& $one('SELECT CONCAT(COUNT(*), "|", MIN(seq), "|", MAX(seq)) FROM `' . $px . 'file_repo` WHERE id = ?', [$rev1]) === '4|0|3');

	$rev3 = (string) $one('SELECT repository_id FROM `' . $px . 'project_file_revisions` WHERE id = 3');
	$fault('flat_upload', $v['storage'] === 'fs' && is_file($upload . '/' . $rev3));
	$fault('refused_kind', $one('SELECT CONCAT(filename, "|", (SELECT COUNT(*) FROM `' . $px . 'project_file_revisions` WHERE file_id = 7)) FROM `' . $px . 'project_files` WHERE id = 7')
		=== 'script.php|1');
	$fault('other_kind_revision', $one('SELECT GROUP_CONCAT(id, ":", revision_number ORDER BY revision_number) FROM `' . $px . 'project_file_revisions` WHERE file_id = 8') === '8:1,10:2'
		&& str_starts_with((string) E1PpFixture::fileContents()[(string) $one('SELECT repository_id FROM `' . $px . 'project_file_revisions` WHERE id = 10')], "\x89PNG"));
	$fault('same_name_file', $one('SELECT GROUP_CONCAT(filename ORDER BY id) FROM `' . $px . 'project_files` WHERE folder_id = 1 AND LOWER(filename) = \'spec.txt\'') === 'spec.txt,Spec.txt'
		&& (int) $one('SELECT comments_enabled FROM `' . $px . 'project_files` WHERE id = 9') === 0);
	$fault('same_name_folder', $one('SELECT GROUP_CONCAT(name ORDER BY id) FROM `' . $px . 'project_folders` WHERE project_id = 1 AND parent_id = 0 AND LOWER(name) = \'docs\'') === 'Docs,DOCS');
	// Part 7: the plugins' faults.
	$fault('wiki_folder_name', $one('SELECT CONCAT(name, "|", parent_id) FROM `' . $px . 'project_folders` WHERE id = 32 AND project_id = 3') === 'wiki|0'
		&& (int) $one('SELECT COUNT(*) FROM `' . $px . 'wiki_pages` WHERE project_id = 3') === 1);
	$fault('same_name_wiki_page', $one('SELECT GROUP_CONCAT(r.name ORDER BY r.page_id) FROM `' . $px . 'wiki_revisions` r WHERE r.project_id = 1 AND LOWER(r.name) = \'home\''
		. ' AND r.revision = (SELECT MAX(x.revision) FROM `' . $px . 'wiki_revisions` x WHERE x.page_id = r.page_id)') === 'Home,home');
	$fault('empty_wiki_page', $one('SELECT CONCAT(COUNT(*), "|", MAX(CHAR_LENGTH(content))) FROM `' . $px . 'wiki_revisions` WHERE page_id = 5') === '1|0');
	$fault('unsafe_link', $one('SELECT url FROM `' . $px . 'project_links` WHERE id = 3') === 'javascript:alert(1)');
	$fault('ticket_gone_milestone', $one('SELECT CONCAT(project_id, "|", milestone_id) FROM `' . $px . 'project_tickets` WHERE id = 4') === '4|77'
		&& (int) $one('SELECT COUNT(*) FROM `' . $px . 'project_milestones` WHERE id = 77 OR project_id = 4') === 0);
	$fault('orphan_ticket_change', (int) $one('SELECT ticket_id FROM `' . $px . 'project_ticket_changes` WHERE id = 3') === 99
		&& (int) $one('SELECT COUNT(*) FROM `' . $px . 'project_tickets` WHERE id = 99') === 0);

	$fault('latin1_tables', count(array_filter($engines, static fn ($r) => !str_starts_with((string) $r['TABLE_COLLATION'], 'latin1'))) === 0
		&& $one('SELECT name FROM `' . $px . 'companies` WHERE id = 3') !== "Caf\u{00E9} M\u{00FC}ller GmbH"
		&& $readAs('latin1', fn () => $one('SELECT name FROM `' . $px . 'companies` WHERE id = 3')) === "Caf\u{00E9} M\u{00FC}ller GmbH");
	$fault('bad_utf8', !mb_check_encoding((string) $readAs('latin1', fn () => $one('SELECT text FROM `' . $px . 'comments` WHERE id = 8')), 'UTF-8'));
	$fault('no_milestones', (int) $one('SELECT COUNT(*) FROM `' . $px . 'project_milestones` WHERE project_id = 4') === 0
		&& (int) $one('SELECT COUNT(*) FROM `' . $px . 'project_task_lists` WHERE project_id = 4') === 2);
	$fault('list_without_milestone', $one('SELECT CONCAT(project_id, "|", milestone_id) FROM `' . $px . 'project_task_lists` WHERE id = 3') === '1|0');

	$fault('due_before_start', $one('SELECT CONCAT(CAST(start_date AS CHAR), "|", CAST(due_date AS CHAR)) FROM `' . $px . 'project_tasks` WHERE id = 3')
		=== '2010-03-01 00:00:00|2010-02-01 00:00:00');
	$fault('long_notes', (int) $one('SELECT CHAR_LENGTH(description) FROM `' . $px . 'project_milestones` WHERE id = 4') === 22100);
	$fault('message_author_gone', $one('SELECT CONCAT(project_id, "|", TRIM(title), "|", text, "|", comments_enabled, "|", created_by_id) FROM `' . $px . 'project_messages` WHERE id = 5') === '4|||0|99'
		&& (int) $one('SELECT COUNT(*) FROM `' . $px . 'users` WHERE id = 99') === 0);
	$fault('tag_twice', $one('SELECT CONCAT(t.tag, "|", m.is_important) FROM `' . $px . 'tags` t JOIN `' . $px . 'project_messages` m ON m.id = t.rel_object_id'
		. ' WHERE t.id = 7 AND t.rel_object_manager = \'ProjectMessages\'') === 'IMPORTANT|1');
	$fault('many_tags', (int) $one('SELECT COUNT(*) FROM `' . $px . "tags` WHERE rel_object_manager = 'ProjectMessages' AND rel_object_id = 2") === 22);
	$fault('windows_newlines', str_contains((string) $one('SELECT description FROM `' . $px . 'project_task_lists` WHERE id = 1'), "\r\n")
		&& str_contains((string) $one('SELECT text FROM `' . $px . 'comments` WHERE id = 6'), "\r\n"));
	$fault('assignee_not_member', (int) $one('SELECT assigned_to_user_id FROM `' . $px . 'project_tasks` WHERE id = 9') === 3
		&& (int) $one('SELECT COUNT(*) FROM `' . $px . 'project_users` WHERE project_id = 4 AND user_id = 3') === 0);

	$untested = array_diff(array_keys(E1PpFixture::faults()), $tested);
	$check($L . '-F every fault in the list has a check', $untested === [], implode(', ', $untested));

	if ($px === 'pp_')
		{
		$check($L . '-F the utf8 variant reads its text as written', $one('SELECT name FROM `' . $px . 'companies` WHERE id = 3') === "Caf\u{00E9} M\u{00FC}ller GmbH");
		}

	// ---------------------------------------------------------------- C
	$wrong = [];

	foreach (E1PpFixture::fileContents() as $rid => $bytes)
		{
		if ($v['storage'] === 'fs')
			{
			$path = $findByName($upload, $rid);
			$got  = $path === null ? null : file_get_contents($path);
			}
		else
			{
			$parts = $pp->prepare('SELECT content FROM `' . $px . 'file_repo` WHERE id = ? ORDER BY seq');
			$parts->execute([$rid]);
			$all = $parts->fetchAll(PDO::FETCH_COLUMN);
			$got = $all === [] ? null : implode('', $all);
			}

		if ($got !== $bytes)
			{
			$wrong[] = substr($rid, 0, 8);
			}
		}

	$check($L . '-C every file\'s bytes come back as stored', $wrong === [], implode(', ', $wrong));
	}

// Leave nothing behind but the tables the later sections rebuild anyway.
E1PpFixture::drop($pp, 'pp_');
E1PpFixture::drop($pp, 'old_');
$check('PF dropping leaves no fixture table', (int) $pp->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
	AND (TABLE_NAME LIKE 'pp\\_%' OR TABLE_NAME LIKE 'old\\_%')")->fetchColumn() === 0);
