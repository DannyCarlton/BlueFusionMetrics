<?php
declare(strict_types=1);

/**
 * M1 self-test section AS, its database part (M1 Part 10b step 20d): who may
 * see a module row (ModuleRowWho), who is told about it (NotifyRules), how
 * its lines are drawn (NotifyLines), follows on it (NotificationStore), a
 * module table's project column in TagStore, and migration 0018. Included by
 * tests/m1-notify.php, which holds $check, $throws, $manifest and the
 * container $c. One throwaway account with its own roles and a permission
 * engine that knows the test module's permissions; module tables made by
 * ModuleTables (the site's own SQL); everything removed at the end, and
 * anything a crashed run left removed first.
 */

use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Log\Actions;
use Bfm\Core\Log\FeedLookup;
use Bfm\Core\Modules\ModuleRowWho;
use Bfm\Core\Modules\ModuleTables;
use Bfm\Core\Notify\NotificationStore;
use Bfm\Core\Notify\NotifyKinds;
use Bfm\Core\Notify\NotifyLines;
use Bfm\Core\Notify\NotifyRules;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\PermissionRegistry;
use Bfm\Core\Permissions\RoleStore;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Projects\MembershipStore;
use Bfm\Core\Projects\ProjectStore;
use Bfm\Core\Tags\TagStore;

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
$count = static fn (string $sql, array $p = []): int => (int) $q($sql, $p)->fetchColumn();

$a       = null;
$made    = [];
$dropAll = static function () use ($pdo, &$made): void
	{
	$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

	foreach (array_reverse($made) as $t)
		{
		$pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
		}

	$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
	};

try
	{
	// A run stopped part-way may have left its tables and its module row: gone first.
	$made = ['m_zqnt_lesson', 'm_zqnt_lesson_comments', 'm_zqnt_lesson_seen', 'm_zqnt_lesson_tags', 'm_zqnt_lesson_follows', 'm_zqnt_work',
		'm_zqnt_work_follows'];
	$dropAll();
	$made = [];
	$pdo->exec("DELETE FROM account_modules WHERE module_id = 'zqnt'");
	$pdo->exec("DELETE FROM modules WHERE id = 'zqnt'");

	$check('db: migration 0018 widened notifications.thing_type to 40', $count("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS"
		. " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications' AND COLUMN_NAME = 'thing_type'") === 40);
	$check('db: ...and kept it NOT NULL', $count("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
		. " AND TABLE_NAME = 'notifications' AND COLUMN_NAME = 'thing_type' AND IS_NULLABLE = 'NO'") === 1);
	// 20e (found in the browser check): the reasons a module's own kind gives
	// must be storable, or the notify job's whole batch is refused.
	$whyType = (string) $q("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
		. " AND TABLE_NAME = 'notifications' AND COLUMN_NAME = 'why'")->fetchColumn();
	$check('db: migration 0019 gave notifications.why the module reasons owner, responsible and see_all, core\'s eight kept',
		str_contains($whyType, "'owner'") && str_contains($whyType, "'responsible'") && str_contains($whyType, "'see_all'")
		&& str_starts_with($whyType, "enum('assigned','mentioned','member','involved','following','project','for_you','copy'"), $whyType);

	$a      = $ins('INSERT INTO accounts (name, slug, created_at) VALUES (?, ?, NOW())', ['m1-notify', 'selftest-' . bin2hex(random_bytes(4))]);
	$keys   = bfm_selftest_seed($pdo, $a);
	$tenant = new TenantContext();
	$tenant->bind($a);

	$person = static fn (string $name): int => $ins('INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner,'
		. ' is_active, created_at) VALUES (?, ?, ?, ?, ?, 0, 1, NOW())',
		[$a, strtolower($name) . '@m1notify.local', $name, PasswordHasher::hash('Unused-pass-9x'), $keys['full']]);
	$ann = $person('Ann');
	$ben = $person('Ben');
	$cat = $person('Cat');
	$dee = $person('Dee');
	$kid = $person('Kid');
	$par = $person('Par');
	$tea = $person('Tea');
	$out = $person('Out');

	$pid = $ins('INSERT INTO projects (account_id, parent_id, name, description, created_by_id, created_at) VALUES (?, NULL, ?, ?, NULL, NOW())',
		[$a, 'English', '']);
	$item = static fn (string $title, ?string $binned) => $ins('INSERT INTO items (account_id, project_id, parent_id, level, title, notes, position,'
		. ' created_by_id, created_at, deleted_at) VALUES (?, ?, NULL, 1, ?, NULL, 1, ?, NOW(), ?)', [$a, $pid, $title, $ann, $binned]);
	$liveItem   = $item('Unit 1', null);
	$binnedItem = $item('Old unit', '2026-10-01 00:00:00');

	// Roles: the module's permissions reach nobody until a role (and the
	// Full limit) is given them, as the role editor would.
	$role = static function (string $name, array $perms) use ($ins, $q, $a): int
		{
		$id = $ins("INSERT INTO roles (account_id, scope, role_key, name, description, position, created_at) VALUES (?, 'project', NULL, ?, '', 600, NOW())",
			[$a, $name]);

		foreach ($perms as $p)
			{
			$q('INSERT INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $id, $p]);
			}

		return $id;
		};
	$readers = $role('Readers', ['project.view', 'item.view', 'comment.view', 'comment.add', 'tag.view', 'tag.manage', 'zqnt.lesson.see', 'zqnt.work.see']);
	$plain   = $role('Plain', ['project.view', 'item.view', 'comment.view']);
	$teacher = $role('Teacher', ['project.view', 'item.view', 'comment.view', 'zqnt.lesson.see', 'zqnt.work.see', 'zqnt.work.all']);

	foreach (['zqnt.lesson.see', 'zqnt.work.see', 'zqnt.work.all'] as $p)
		{
		$q('INSERT IGNORE INTO role_permissions (account_id, role_id, permission) VALUES (?, ?, ?)', [$a, $keys['full'], $p]);
		}

	foreach ([$ann => $readers, $ben => $readers, $cat => $plain, $dee => $readers, $kid => $readers, $par => $readers, $tea => $teacher] as $u => $r)
		{
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at) VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW())",
			[$a, $pid, $u, $r]);
		}

	$q('INSERT INTO user_links (account_id, user_id, for_user_id, created_by_id, created_at, copy_notices) VALUES (?, ?, ?, NULL, NOW(), 0)', [$a, $par, $kid]);

	$reg = PermissionRegistry::core();
	$reg->registerModule('zqnt', 'Notes test', [
		'zqnt.lesson.see' => ['scope' => 'project', 'group' => '', 'label' => 'See lessons', 'description' => ''],
		'zqnt.work.see'   => ['scope' => 'project', 'group' => '', 'label' => 'See work', 'description' => ''],
		'zqnt.work.all'   => ['scope' => 'project', 'group' => '', 'label' => 'See everyone\'s work', 'description' => ''],
		]);
	$engine = new PermissionEngine($reg, new RoleStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), new ProjectStore($pdo, $tenant),
		new MembershipStore($pdo, $tenant), $c->get(\Bfm\Core\Error\Logger::class));

	// ------------------------------------------------------ the module and its tables
	$q("INSERT INTO modules (id, version, state, fingerprint, created_at) VALUES ('zqnt', '1.0.0', 'ready', 'zqnt-test', UTC_TIMESTAMP())");
	$q("INSERT INTO account_modules (account_id, module_id, on_at, off_at) VALUES (?, 'zqnt', UTC_TIMESTAMP(), NULL)", [$a]);

	$blocks = [
		['kind' => 'table', 'name' => 'lesson', 'version' => null, 'owned' => false, 'columns' => [
			['name' => 'title', 'type' => 'text', 'size' => 200], ['name' => 'course', 'type' => 'project'], ['name' => 'topic', 'type' => 'item'],
			]],
		['kind' => 'table', 'name' => 'work', 'version' => null, 'owned' => true, 'columns' => [
			['name' => 'title', 'type' => 'text', 'size' => 200], ['name' => 'course', 'type' => 'project'],
			]],
		];
	$steps = ModuleTables::steps($blocks, [
		'lesson' => ['comments' => true, 'tags' => true, 'files' => false, 'follows' => true],
		'work'   => ['comments' => false, 'tags' => false, 'files' => false, 'follows' => true],
		]);
	$sql = ModuleTables::sql('zqnt', $steps, $c->get(\Bfm\Core\Db\Platform::class)->tableOptions());

	foreach ($steps as $step)
		{
		if (($step['site'] ?? null) !== null && isset(ModuleTables::EVERY_TABLE[$step['site']]))
			{
			continue;
			}

		$name = 'm_zqnt_' . $step['table'] . (isset(ModuleTables::LINKS[$step['site'] ?? '']) ? ModuleTables::LINKS[$step['site']] : '');

		if (!in_array($name, $made, true))
			{
			$made[] = $name;
			}

		$pdo->exec($sql[$step['name']]);
		}

	$check('db: the tables and their link tables are made', count(array_intersect(['m_zqnt_lesson', 'm_zqnt_lesson_tags', 'm_zqnt_lesson_follows',
		'm_zqnt_work', 'm_zqnt_work_follows'], $made)) === 5, json_encode($made));

	$lesson = static fn (string $title, ?int $course, ?int $topic = null, ?string $binned = null): int => $ins(
		'INSERT INTO m_zqnt_lesson (account_id, title, course, topic, added_by_id, deleted_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())',
		[$a, $title, $course, $topic, $ann, $binned]);
	$l1 = $lesson('Volcanoes', $pid);
	$l2 = $lesson('Binned', $pid, null, '2026-10-30 00:00:00');
	$l3 = $lesson('No project', null);
	$l4 = $lesson('On an old unit', $pid, $binnedItem);
	$l5 = $lesson('On unit 1', $pid, $liveItem);
	$w1 = $ins('INSERT INTO m_zqnt_work (account_id, title, course, person_id, added_by_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())',
		[$a, 'Kid essay', $pid, $kid, $kid]);

	// ------------------------------------------------------ ModuleRowWho
	$who = new ModuleRowWho($pdo, $a, $engine, static fn (): array => ['zqnt' => $manifest]);

	$fl = $who->facts('zqnt_lesson');
	$check('who: a table\'s facts from module.json and the database', $fl !== null && $fl['project'] === 'course' && $fl['items'] === ['topic']
		&& !$fl['owned'] && $fl['follows'] === 'm_zqnt_lesson_follows' && $fl['pageKind'] === 'project' && $fl['permission'] === 'zqnt.lesson.see'
		&& $fl['noun'] === 'Lesson' && $fl['shows'] === 'title', json_encode($fl));
	$fw = $who->facts('zqnt_work');
	$check('who: an owned table: person_id, see_all, its follows table', $fw !== null && $fw['owned'] && $fw['seeAll'] === 'zqnt.work.all'
		&& $fw['follows'] === 'm_zqnt_work_follows' && $fw['items'] === [], json_encode($fw));
	$check('who: a kind of no table, or of core, is none', $who->facts('zqnt_plain') === null && $who->facts('item') === null
		&& $who->facts('zqxx_lesson') === null);

	$check('who: a reader holding the page\'s permission sees a row', $who->sees($ben, 'zqnt_lesson', $l1));
	$check('who: a member without it does not', !$who->sees($cat, 'zqnt_lesson', $l1));
	$check('who: nor someone outside the project', !$who->sees($out, 'zqnt_lesson', $l1));
	$check('who: nobody sees a row in the bin', !$who->sees($ben, 'zqnt_lesson', $l2) && !$who->sees($tea, 'zqnt_lesson', $l2));
	$check('who: nobody sees a row with no project (its page is a project page)', !$who->sees($ben, 'zqnt_lesson', $l3));
	$check('who: nor one whose item is in the bin', !$who->sees($ben, 'zqnt_lesson', $l4));
	$check('who: one on a live item is seen', $who->sees($ben, 'zqnt_lesson', $l5));
	$check('who: a row that is not there is not seen', !$who->sees($ben, 'zqnt_lesson', 999999));

	$st = $who->shownTo($ben, 'zqnt_lesson', [$l5, $l2, $l1]);
	$check('who: shownTo() keeps the order, with project, title and page', array_keys($st) === [$l5, $l1]
		&& $st[$l1] === ['projectId' => $pid, 'title' => 'Volcanoes', 'url' => '/projects/' . $pid . '/zqnt/lesson/' . $l1], json_encode($st));

	$check('who: an owned row: its person sees it', $who->sees($kid, 'zqnt_work', $w1));
	$check('who: ...the person responsible for them', $who->sees($par, 'zqnt_work', $w1));
	$check('who: ...a holder of see_all there', $who->sees($tea, 'zqnt_work', $w1));
	$check('who: ...and no other reader holding the page\'s permission', !$who->sees($ben, 'zqnt_work', $w1) && !$who->sees($out, 'zqnt_work', $w1));
	$check('who: responsibleFor()', $who->responsibleFor($kid) === [$par] && $who->responsibleFor($ben) === []);
	$check('who: seeAllHolders() where the row is', $who->seeAllHolders('zqnt_work', $pid) === [$tea] && $who->seeAllHolders('zqnt_lesson', $pid) === []);
	$check('who: row() for the rules', $who->row('zqnt_work', $w1) === ['project' => $pid, 'person' => $kid, 'addedBy' => $kid, 'title' => 'Kid essay']
		&& $who->row('zqnt_lesson', $l2) === null);

	// ------------------------------------------------------ NotifyRules
	$actions = new Actions();
	$actions->addModule('zqnt', 'zqnt.work.finished', 'finished {thing}', false, null);
	$actions->addModule('zqnt', 'zqnt.lesson.changed', 'changed {thing}', true, 'zqnt.lesson.see');
	$kinds = new NotifyKinds();
	$kinds->addModule('zqnt', 'zqnt_finished', 'A pupil finished', 'now', ['zqnt.work.finished'], ['owner', 'responsible', 'see_all', 'followers']);
	$rules = new NotifyRules($pdo, $a, $engine, $kinds, $actions, $who);

	$e = static fn (array $over): array => array_merge(['id' => 1, 'actor' => null, 'for' => null, 'action' => '', 'targetType' => '', 'targetId' => null,
		'name' => null, 'projectId' => $pid, 'details' => [], 'at' => '2026-11-02 12:00:00'], $over);
	$told = static function (array $out): array
		{
		$t = [];

		foreach ($out as $n)
			{
			$t[$n['user']] = $n['kind'] . '/' . $n['why'];
			}

		ksort($t);

		return $t;
		};
	$follow = static fn (string $table, int $row, int $user): ?array => ($r = $q('SELECT state, reason FROM `' . $table
		. '` WHERE account_id = ? AND row_id = ? AND user_id = ?', [$a, $row, $user])->fetch(\PDO::FETCH_ASSOC)) === false ? null : $r;

	$finished = $e(['action' => 'zqnt.work.finished', 'actor' => $kid, 'targetType' => 'zqnt_work', 'targetId' => $w1]);
	$o1       = $rules->entry($finished);
	$check('rules: a pupil finishing tells the responsible and see_all, never the actor', $told($o1) === [$par => 'zqnt_finished/responsible',
		$tea => 'zqnt_finished/see_all'], json_encode($told($o1)));
	$check('rules: the line names the row, its kind and title', $o1 !== [] && $o1[0]['thingType'] === 'zqnt_work' && $o1[0]['thingId'] === $w1
		&& $o1[0]['thingName'] === 'Kid essay' && $o1[0]['commentId'] === null, json_encode($o1[0] ?? null));
	$check('rules: a responsible line says whose', ($o1[0]['details']['person'] ?? null) === $kid || ($o1[1]['details']['person'] ?? null) === $kid);
	$check('rules: whoever added the row now follows it', $follow('m_zqnt_work_follows', $w1, $kid) === ['state' => 'following', 'reason' => 'added']);

	$o2 = $rules->entry($e(['action' => 'zqnt.work.finished', 'actor' => $tea, 'for' => $kid, 'targetType' => 'zqnt_work', 'targetId' => $w1]));
	$check('rules: done for the pupil: they hear "for you", the actor nothing', $told($o2) === [$kid => 'for_you/for_you',
		$par => 'zqnt_finished/responsible'], json_encode($told($o2)));

	$o3 = $rules->entry($e(['action' => 'zqnt.work.finished', 'actor' => $par, 'targetType' => 'zqnt_work', 'targetId' => $w1]));
	$check('rules: owner first: the pupil as owner (not as a follower), see_all too', $told($o3) === [$kid => 'zqnt_finished/owner',
		$tea => 'zqnt_finished/see_all'], json_encode($told($o3)));

	$q('INSERT INTO m_zqnt_work_follows (account_id, row_id, user_id, state, reason, changed_at) VALUES (?, ?, ?, ?, ?, NOW())',
		[$a, $w1, $ben, 'following', 'chose']);
	$o4 = $rules->entry($finished);
	$check('rules: a follower who may not see the row is not told', !isset($told($o4)[$ben]), json_encode($told($o4)));

	$o5 = $rules->entry($e(['action' => 'zqnt.lesson.changed', 'actor' => $ann, 'for' => $ben, 'targetType' => 'zqnt_lesson', 'targetId' => $l1]));
	$check('rules: a line feeding no kind tells only the for-person', $told($o5) === [$ben => 'for_you/for_you'], json_encode($told($o5)));
	$check('rules: ...and its row\'s adder follows it', $follow('m_zqnt_lesson_follows', $l1, $ann) === ['state' => 'following', 'reason' => 'added']);

	$o6 = $rules->entry($e(['action' => 'zqnt.lesson.changed', 'actor' => $ann, 'for' => $ben, 'targetType' => 'zqnt_lesson', 'targetId' => $l2]));
	$check('rules: a row in the bin tells nobody', $o6 === [], json_encode($told($o6)));

	$comment = $e(['action' => 'comment.added', 'actor' => $ben, 'targetType' => 'comment', 'targetId' => 900001, 'name' => 'Volcanoes',
		'details' => ['on' => 'zqnt_lesson', 'thing' => $l1, 'mention_ids' => [$dee, $cat]]]);
	$o7 = $rules->entry($comment);
	$check('rules: a comment on a row: the mentioned who may see it, and its adder as New comments', $told($o7) === [$ann => 'comment/involved',
		$dee => 'mentioned/mentioned'], json_encode($told($o7)));
	$check('rules: ...the line is about the row, with the comment', $o7 !== [] && $o7[0]['thingType'] === 'zqnt_lesson' && $o7[0]['thingId'] === $l1
		&& $o7[0]['commentId'] === 900001, json_encode($o7[0] ?? null));
	$check('rules: ...the commenter and the mentioned now follow it', $follow('m_zqnt_lesson_follows', $l1, $ben)['reason'] === 'commented'
		&& $follow('m_zqnt_lesson_follows', $l1, $dee)['reason'] === 'mentioned' && $follow('m_zqnt_lesson_follows', $l1, $cat)['reason'] === 'mentioned');

	$q("UPDATE m_zqnt_lesson_follows SET state = 'stopped' WHERE account_id = ? AND row_id = ? AND user_id = ?", [$a, $l1, $ann]);
	$o8 = $rules->entry($e(['action' => 'comment.added', 'actor' => $dee, 'targetType' => 'comment', 'targetId' => 900002,
		'details' => ['on' => 'zqnt_lesson', 'thing' => $l1, 'mention_ids' => []]]));
	$check('rules: an adder who stopped stays stopped, and is not told', !isset($told($o8)[$ann])
		&& $follow('m_zqnt_lesson_follows', $l1, $ann)['state'] === 'stopped' && ($told($o8)[$ben] ?? '') === 'comment/involved', json_encode($told($o8)));

	// ------------------------------------------------------ NotifyLines
	$lines = new NotifyLines($engine, new FeedLookup($pdo, $tenant), $kinds, $actions, new UserAccessStore($pdo, $tenant), $who);
	$stored = ['id' => 1, 'action' => 'zqnt.work.finished', 'kind' => 'zqnt_finished', 'why' => 'responsible', 'copyOf' => null, 'actor' => $kid,
		'for' => null, 'projectId' => $pid, 'thingType' => 'zqnt_work', 'thingId' => $w1, 'commentId' => null, 'thingName' => 'Kid essay',
		'details' => ['person' => $kid], 'at' => '2026-11-02 12:00:00', 'read' => false];
	$dp = $lines->render($par, [[$stored]])[0];
	$check('lines: drawn for someone who may see it: the row\'s page, the module line\'s words', $dp['seen'] && !$dp['hidden']
		&& NotifyLines::href($dp) === '/projects/' . $pid . '/zqnt/work/' . $w1 && NotifyLines::text($dp) === 'Kid finished “Kid essay”'
		&& $dp['where'] === 'English' && $dp['why'] === 'for Kid', json_encode($dp));
	$check('lines: the mail says why', $lines->mailReason($stored, 'Kid essay') === 'You are responsible for Kid.');
	$db = $lines->render($ben, [[$stored]])[0];
	$check('lines: for someone who may not: no link, not seen', !$db['seen'] && NotifyLines::href($db) === null, json_encode($db));

	// ------------------------------------------------------ follows (NotificationStore)
	$ns = new NotificationStore($pdo, $tenant);
	$ns->setFollow('zqnt_lesson', $l5, $cat, true);
	$check('store: Follow on a module row', $ns->follow('zqnt_lesson', $l5, $cat) === ['state' => 'following', 'reason' => 'chose']);
	$ns->setFollow('zqnt_lesson', $l5, $cat, false);
	$check('store: Stop following sticks', $ns->follow('zqnt_lesson', $l5, $cat) === ['state' => 'stopped', 'reason' => 'chose']);
	$check('store: a type that is no kind is refused', $throws(static fn () => $ns->follow('Not a kind', 1, $cat), \InvalidArgumentException::class));

	// ------------------------------------------------------ tags
	$check('tags: TagStore::projectsOf() reads a module table\'s project column', ((new TagStore($pdo, $tenant))->projectsOf('m_zqnt_lesson', [$l1],
		'course')[$l1] ?? null) === $pid);

	// ------------------------------------------------------ the module off
	$q("UPDATE account_modules SET off_at = UTC_TIMESTAMP() WHERE account_id = ? AND module_id = 'zqnt'", [$a]);
	$whoOff   = new ModuleRowWho($pdo, $a, $engine, static fn (): array => ['zqnt' => $manifest]);
	$rulesOff = new NotifyRules($pdo, $a, $engine, $kinds, $actions, $whoOff);
	$check('off: no kind, no row seen', !$whoOff->isOn('zqnt_lesson') && $whoOff->facts('zqnt_lesson') === null && !$whoOff->sees($ben, 'zqnt_lesson', $l1));
	$check('off: a module line tells nobody', $rulesOff->entry($finished) === []);
	$check('off: nor a comment on its row', $rulesOff->entry($comment) === []);
	$lo = (new NotifyLines($engine, new FeedLookup($pdo, $tenant), $kinds, $actions, new UserAccessStore($pdo, $tenant), $whoOff))
		->render($par, [[$stored]])[0];
	$check('off: an earlier line is hidden (and not seen, so not mailed)', $lo['hidden'] && !$lo['seen'], json_encode($lo));
	$check('off: onlyFor() leaves its kind off "Email me about"', !in_array('zqnt_finished', $kinds->onlyFor($whoOff->onModules()), true)
		&& in_array('zqnt_finished', $kinds->onlyFor($who->onModules()), true));
	}
catch (\Throwable $e)
	{
	$check('db: ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());

	if ($pdo->inTransaction())
		{
		$pdo->rollBack();
		}
	}
finally
	{
	try
		{
		$dropAll();

		if ($a !== null)
			{
			bfm_selftest_purge($pdo, $a);
			$q('DELETE FROM accounts WHERE id = ?', [$a]);
			}

		$pdo->exec("DELETE FROM modules WHERE id = 'zqnt'");
		}
	catch (\Throwable $e)
		{
		$check('db: everything made is removed', false, get_class($e) . ': ' . $e->getMessage());
		}
	}
