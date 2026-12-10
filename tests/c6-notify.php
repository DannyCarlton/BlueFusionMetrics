<?php
declare(strict_types=1);

/**
 * C6 self-test, sections DB, NJ, NF, NC, NP, NM, W: notifications against
 * the real database (C6-BUILDPLAN.md sections 2-5; build steps 1-3), in a
 * throwaway account removed at the end. Included by bin/c6-selftest.php,
 * which supplies $check(name, ok, detail), $throws(fn, class) and
 * $basePath.
 *
 * Every person is a fresh container from core/services.php, bound to the
 * account and to a login of theirs, so the changes are made by the code
 * the site runs. The notify job is the one registered with BFM Cron.
 *
 * The people (setups 1-3 of the questions file):
 *   Owner   makes the projects
 *   Pat     Lead of School (so of English beneath it): sets the work
 *   Anna    Contributor in English
 *   Ben     Contributor in English; follows the School project
 *   Dad     Contributor in English; responsible for Anna, copies on;
 *           acts for her
 *   Gran    Contributor in English; responsible for Dad, copies on (to
 *           show copies make no copies)
 *   Out     not a member, follows School too
 *
 *   DB migration 0012's shape
 *   NJ the job: the cursor, a new account starting at its newest entry,
 *      batches, once per person per change, entries about nothing
 *   NC who is told, per kind, and never the actor; the strongest reason;
 *      copies, and no copies of copies
 *   NF follows: who starts following, stopping holds, assigned / mentioned
 *      / commenting again re-follow, a thing gone before the job reads it
 *   NP permissions dropped, the person removed from a project, acting for
 *   NM how each line will be mailed: the starting choice, a changed one,
 *      the 10-minute wait
 *   W  wiring
 */

use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Comments\CommentService;
use Bfm\Core\Container;
use Bfm\Core\Cron\JobRegistry;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Discussions\DiscussionService;
use Bfm\Core\Items\ItemPurger;
use Bfm\Core\Items\ItemService;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Notify\NotifyJob;
use Bfm\Core\Notify\NotifyKinds;
use Bfm\Core\Projects\MembershipService;
use Bfm\Core\Projects\ProjectService;

require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';

(static function () use ($check, $throws, $basePath): void
	{
	$boot = new Container();
	((require $basePath . '/core/services.php')(bfm_config()))($boot);
	$pdo = $boot->get(\PDO::class);

	$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
		{
		$s = $pdo->prepare($sql);
		$s->execute($p);
		return $s;
		};
	$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();

	$accountId = null;

	try
		{
		// ===================================================================
		// DB  Migration 0012
		// ===================================================================
		$hasTable = static fn (string $t): bool => (int) $one(
			'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t', ['t' => $t]) === 1;
		$keyCols = static fn (string $t, string $k): string => (string) $one(
			'SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :k',
			['t' => $t, 'k' => $k]);
		$colDefault = static fn (string $t, string $c): ?string => ($v = $one(
			'SELECT COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c', ['t' => $t, 'c' => $c])) === false || $v === null
				? null : trim((string) $v, "'");
		$hasCol = static fn (string $t, string $c): bool => (int) $one(
			'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c', ['t' => $t, 'c' => $c]) === 1;
		$fkDelete = static fn (string $t, string $name): string => (string) $one(
			'SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = :t AND CONSTRAINT_NAME = :n',
			['t' => $t, 'n' => $name]);

		foreach (['item_follows', 'discussion_follows', 'file_follows', 'project_follows', 'notifications', 'notify_prefs', 'notify_cursor', 'item_due_notices'] as $t)
			{
			$check("DB table {$t} exists", $hasTable($t));
			}

		$check('DB item_follows: one row per thing and person', $keyCols('item_follows', 'PRIMARY') === 'item_id,user_id');
		$check('DB follows: a person\'s list by account', $keyCols('file_follows', 'idx_file_follows_account_id_user_id') === 'account_id,user_id');
		$check('DB follows go with the thing and the person', $fkDelete('discussion_follows', 'fk_discussion_follows_discussion_id') === 'CASCADE'
			&& $fkDelete('item_follows', 'fk_item_follows_user_id') === 'CASCADE');
		$check('DB project_follows: one row per project and person', $keyCols('project_follows', 'PRIMARY') === 'project_id,user_id');
		$check('DB notifications: once per person per change', $keyCols('notifications', 'uq_notifications_once') === 'user_id,log_id');
		$check('DB notifications: the list and count index', $keyCols('notifications', 'idx_notifications_list') === 'account_id,user_id,read_at,id');
		$check('DB notifications: the mail job\'s index', $keyCols('notifications', 'idx_notifications_mail') === 'mail_state,mail_due_at');
		$check('DB notifications: the cleanup\'s index', $keyCols('notifications', 'idx_notifications_age') === 'account_id,created_at');
		$check('DB notifications: no key to the log, the project or the thing (they outlive them)',
			(int) $one("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications'
			   AND REFERENCED_TABLE_NAME IS NOT NULL AND COLUMN_NAME IN ('log_id', 'project_id', 'thing_id', 'comment_id')") === 0);
		$check('DB notifications go with the person', $fkDelete('notifications', 'fk_notifications_user_id') === 'CASCADE');
		$check('DB notify_prefs: one row per person and kind', $keyCols('notify_prefs', 'PRIMARY') === 'user_id,kind');
		$check('DB the cursor goes with its account', $fkDelete('notify_cursor', 'fk_notify_cursor_account_id') === 'CASCADE');
		$check('DB item_due_notices: once per item, person and which', $keyCols('item_due_notices', 'PRIMARY') === 'item_id,user_id,which');
		$check('DB users.summary_hour, 7 to start', $colDefault('users', 'summary_hour') === '7');
		$check('DB users.last_summary_on', $hasCol('users', 'last_summary_on'));
		$check('DB user_links.copy_notices, off to start', $colDefault('user_links', 'copy_notices') === '0');
		$check('DB mail_queue.headers', $hasCol('mail_queue', 'headers'));
		// Only accounts that existed when migration 0012 ran: a later one (every
		// account of a fresh install) gets its cursor from NotifyJob's first run
		// (hasNew()), so it has none until cron has run once (E2 Part 4, found on
		// a fresh Linux install, 12-07).
		$check('DB every account from before C6 has a cursor', (int) $one(
			"SELECT COUNT(*) FROM accounts a WHERE a.slug NOT LIKE 'selftest-%'
			   AND a.created_at < (SELECT m.ran_at FROM migrations m WHERE m.module_id = 'core' AND m.migration = '0012_notifications_c6')
			   AND NOT EXISTS (SELECT 1 FROM notify_cursor c WHERE c.account_id = a.id)") === 0);

		// ===================================================================
		// Setup
		// ===================================================================
		$pdo->prepare('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())')
			->execute(['n' => 'c6-notify', 's' => 'selftest-' . bin2hex(random_bytes(4))]);
		$accountId = (int) $pdo->lastInsertId();
		$keys      = bfm_selftest_seed($pdo, $accountId);

		$tenant = new TenantContext();
		$tenant->bind($accountId);
		$sessions = new SessionStore($pdo, $tenant, \Bfm\Core\Auth\AuthConfig::fromConfig([]));
		$cfg      = bfm_config();

		/** A logged-in person's container (acting for $for when given). */
		$as = static function (int $uid, ?int $for = null) use ($basePath, $cfg, $accountId, $sessions): Container
			{
			$c = new Container();
			((require $basePath . '/core/services.php')($cfg))($c);
			$c->get(TenantContext::class)->bind($accountId);

			$new   = $sessions->create($uid, 'browser', 'password', '192.0.2.6', 'c6-selftest');
			[$rec] = $sessions->find($new->token);

			if ($for !== null)
				{
				$sessions->setActingFor($rec->id, $uid, $for);
				}

			[$rec, $user] = $sessions->find($new->token);
			$c->get(SessionContext::class)->bind($rec, $user);

			return $c;
			};

		$mkUser = static function (string $login, string $name, array $siteRoles, bool $owner = false) use ($pdo, $accountId, $keys): int
			{
			$pdo->prepare(
				'INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
				. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())'
			)->execute(['a' => $accountId, 'l' => $login, 'd' => $name, 'h' => PasswordHasher::hash('Unused-pass-9x'), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
			$id = (int) $pdo->lastInsertId();

			foreach ($siteRoles as $r)
				{
				$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
					->execute(['a' => $accountId, 'u' => $id, 'r' => $keys[$r]]);
				}

			return $id;
			};

		$owner = $mkUser('owner@c6.local', 'Owner', ['admin'], true);
		$pat   = $mkUser('pat@c6.local', 'Pat', ['admin']);
		$anna  = $mkUser('anna@c6.local', 'Anna', ['basic']);
		$ben   = $mkUser('ben@c6.local', 'Ben', ['basic']);
		$dad   = $mkUser('dad@c6.local', 'Dad', ['basic']);
		$gran  = $mkUser('gran@c6.local', 'Gran', ['basic']);
		$out   = $mkUser('out@c6.local', 'Out', ['basic']);

		$O      = $as($owner);
		$course = [['name' => 'Unit', 'plural' => 'Units'], ['name' => 'Lesson', 'plural' => 'Lessons']];
		$school  = $O->get(ProjectService::class)->create(['name' => 'School', 'levels' => $course], null);
		$english = $O->get(ProjectService::class)->create(['name' => 'English', 'levels' => $course], $school);

		$members = $O->get(MembershipService::class);
		$members->add($school, $pat, $keys['lead']);

		foreach ([$anna, $ben, $dad, $gran] as $u)
			{
			$members->add($english, $u, $keys['contributor']);
			}

		$link = $pdo->prepare('INSERT INTO user_links (account_id, user_id, for_user_id, created_by_id, created_at, copy_notices) VALUES (:a, :u, :f, NULL, NOW(), 1)');
		$link->execute(['a' => $accountId, 'u' => $dad, 'f' => $anna]);
		$link->execute(['a' => $accountId, 'u' => $gran, 'f' => $dad]);

		$followProject = static fn (int $uid, int $pid) => $q(
			'INSERT INTO project_follows (account_id, project_id, user_id, created_at) VALUES (:a, :p, :u, NOW())', ['a' => $accountId, 'p' => $pid, 'u' => $uid]);
		$followProject($ben, $school);
		$followProject($out, $school);

		$job = null;

		foreach ($boot->get(JobRegistry::class)->all() as $j)
			{
			if ($j->name() === 'notify')
				{
				$job = $j;
				}
			}

		$lastLog = static fn (): int => (new ActivityLog($pdo, $tenant, null))->lastId();
		$cursor  = static fn (): ?int => ($v = $one('SELECT last_log_id FROM notify_cursor WHERE account_id = :a', ['a' => $accountId])) === false ? null : (int) $v;
		$setCursor = static fn (int $to) => $q(
			'INSERT INTO notify_cursor (account_id, last_log_id, updated_at) VALUES (:a, :l, NOW()) ON DUPLICATE KEY UPDATE last_log_id = :l2',
			['a' => $accountId, 'l' => $to, 'l2' => $to]);
		$run = static fn (): array => $job->runAccount($accountId);

		/**
		 * The lines written for changes after $mark: user id => row (one
		 * per person per change; the latest change wins when several).
		 */
		$lines = static function (int $mark) use ($q, $accountId): array
			{
			$out = [];

			foreach ($q('SELECT * FROM notifications WHERE account_id = :a AND log_id > :m ORDER BY id', ['a' => $accountId, 'm' => $mark])->fetchAll() as $r)
				{
				$r['details'] = $r['details'] === null ? [] : json_decode((string) $r['details'], true);
				$out[(int) $r['user_id']] = $r;
				}

			return $out;
			};
		$count = static fn (int $mark): int => (int) $one('SELECT COUNT(*) FROM notifications WHERE account_id = :a AND log_id > :m', ['a' => $accountId, 'm' => $mark]);
		$follow = static fn (string $table, string $col, int $thing, int $uid): ?array => ($r = $q(
			"SELECT state, reason FROM `{$table}` WHERE account_id = :a AND `{$col}` = :t AND user_id = :u", ['a' => $accountId, 't' => $thing, 'u' => $uid])->fetch()) === false
				? null : ['state' => (string) $r['state'], 'reason' => (string) $r['reason']];
		$stop = static fn (int $item, int $uid) => $q(
			"UPDATE item_follows SET state = 'stopped', changed_at = NOW() WHERE account_id = :a AND item_id = :i AND user_id = :u", ['a' => $accountId, 'i' => $item, 'u' => $uid]);
		$is = static fn (array $lines, int $uid, string $kind, string $why): bool => isset($lines[$uid]) && $lines[$uid]['kind'] === $kind && $lines[$uid]['why'] === $why;

		$check('W the notify job is registered', $job instanceof NotifyJob);

		// ===================================================================
		// NJ  The job and its cursor
		// ===================================================================
		$q('DELETE FROM notify_cursor WHERE account_id = :a', ['a' => $accountId]);
		$r = $run();
		$check('NJ an account without a cursor starts at its newest entry', $cursor() === $lastLog() && $r['entries'] === 0);
		$check('NJ nobody is told about what happened before (the setup)', $count(0) === 0);
		$check('NJ nothing new: nothing read', $run()['entries'] === 0);

		$I = $as($pat)->get(ItemService::class);

		// ===================================================================
		// NC  Who is told: assigned (setup 1), copies (setup 2)
		// ===================================================================
		$m     = $lastLog();
		$essay = $I->create($english, null, ['title' => 'Essay'], [$anna])[0];
		$r     = $run();
		$L     = $lines($m);
		$check('NC the job read the new entries and moved the cursor', $r['entries'] >= 1 && $cursor() === $lastLog());
		$check('NC assigned at creation: Anna, "Assigned"', $is($L, $anna, 'assigned', 'assigned') && ($L[$anna]['details']['change'] ?? '') === 'added', json_encode($L[$anna] ?? null));
		$check('NC never the actor (Pat)', !isset($L[$pat]));
		$check('NC Dad gets a copy of Anna\'s (responsible, copies on)', $is($L, $dad, 'assigned', 'copy') && (int) $L[$dad]['copy_of_user_id'] === $anna);
		$check('NC Gran gets no copy of Dad\'s copy', !isset($L[$gran]));
		$check('NC the line names the thing and the project', ($L[$anna]['thing_type'] ?? '') === 'item' && (int) $L[$anna]['thing_id'] === $essay
			&& $L[$anna]['thing_name'] === 'Essay' && (int) $L[$anna]['project_id'] === $english);
		$check('NC Ben (following School) is told of a new item in English beneath it (P-3 A, P-4 A)', $is($L, $ben, 'project_new', 'project'));
		$check('NC Out follows School but cannot see English: not told', !isset($L[$out]));

		$check('NF who added it follows it (Pat, "added")', $follow('item_follows', 'item_id', $essay, $pat) === ['state' => 'following', 'reason' => 'added']);
		$check('NF the assignee follows it (Anna, "assigned")', $follow('item_follows', 'item_id', $essay, $anna) === ['state' => 'following', 'reason' => 'assigned']);

		// --------------------------------------------------- comments, mentions
		$C  = static fn (int $uid, ?int $for = null): CommentService => $as($uid, $for)->get(CommentService::class);
		$m  = $lastLog();
		$c1 = $C($ben)->add('item', $essay, "Is this done? @[Pat](u:{$pat})");
		$run();
		$L  = $lines($m);
		$check('NC mentioned: Pat, "Mentioned" (stronger than following)', $is($L, $pat, 'mentioned', 'mentioned'));
		$check('NC a comment: Anna, involved, "New comments"', $is($L, $anna, 'comment', 'involved'));
		$check('NC Dad: a copy of Anna\'s', $is($L, $dad, 'comment', 'copy'));
		$check('NC the comment is kept on the line', (int) ($L[$anna]['comment_id'] ?? 0) === $c1);
		$check('NC Ben wrote it: not told', !isset($L[$ben]));
		$check('NF commenting starts following (Ben, "commented")', $follow('item_follows', 'item_id', $essay, $ben) === ['state' => 'following', 'reason' => 'commented']);
		$check('NC one line per person per change', $count($m) === count($L));

		// ---------------------------------------------- edits tell the newly mentioned only
		$m = $lastLog();
		$C($ben)->update($c1, "Is this done? @[Pat](u:{$pat}) @[Gran](u:{$gran})");
		$run();
		$L = $lines($m);
		$check('NC an edit tells only the newly mentioned (Gran)', array_keys($L) === [$gran] && $is($L, $gran, 'mentioned', 'mentioned'), json_encode(array_keys($L)));
		$m = $lastLog();
		$C($ben)->update($c1, "Is this finished? @[Pat](u:{$pat}) @[Gran](u:{$gran})");
		$run();
		$check('NC an edit with no new mention tells nobody', $count($m) === 0);

		// ---------------------------------------------------- stopping holds
		$stop($essay, $anna);
		$m = $lastLog();
		$C($pat)->add('item', $essay, 'Reminder: due Friday.');
		$run();
		$L = $lines($m);
		$check('NF Anna stopped following: not told of a comment', !isset($L[$anna]));
		$check('NF and so Dad gets no copy', !isset($L[$dad]));
		$check('NC Ben (commented) is', $is($L, $ben, 'comment', 'involved'));

		$m = $lastLog();
		$I->assign($essay, [$ben]);
		$run();
		$L = $lines($m);
		$check('NC taken off: Anna told, though she stopped following', $is($L, $anna, 'assigned', 'assigned') && ($L[$anna]['details']['change'] ?? '') === 'removed');
		$check('NC assigned: Ben told', $is($L, $ben, 'assigned', 'assigned') && ($L[$ben]['details']['change'] ?? '') === 'added');
		$check('NF being taken off does not restart a stop', $follow('item_follows', 'item_id', $essay, $anna)['state'] === 'stopped');

		$m = $lastLog();
		$I->assign($essay, [$ben, $anna]);
		$run();
		$check('NF assigned again: following again, "assigned" (Q2 A)', $follow('item_follows', 'item_id', $essay, $anna) === ['state' => 'following', 'reason' => 'assigned']);
		$check('NC and told', $is($lines($m), $anna, 'assigned', 'assigned'));

		$stop($essay, $anna);
		$m = $lastLog();
		$C($ben)->add('item', $essay, "@[Anna](u:{$anna}) can you look?");
		$run();
		$check('NF mentioned again: following again, "mentioned"', $follow('item_follows', 'item_id', $essay, $anna) === ['state' => 'following', 'reason' => 'mentioned']);
		$check('NC and told as mentioned', $is($lines($m), $anna, 'mentioned', 'mentioned'));

		$stop($essay, $anna);
		$C($anna)->add('item', $essay, 'Looking now.');
		$run();
		$check('NF commenting again: following again (P-2 A)', $follow('item_follows', 'item_id', $essay, $anna) === ['state' => 'following', 'reason' => 'commented']);

		// ------------------------------------------------------ done, due date
		$m = $lastLog();
		$I->complete($essay);
		$run();
		$L = $lines($m);
		$check('NC done: Anna and Ben (involved), "Done or reopened"', $is($L, $anna, 'done', 'involved') && $is($L, $ben, 'done', 'involved')
			&& ($L[$anna]['details']['change'] ?? '') === 'done');
		$check('NC done: Dad a copy; Pat (actor) nothing', $is($L, $dad, 'done', 'copy') && !isset($L[$pat]));

		$poem = $I->create($english, null, ['title' => 'Poem'], [$anna])[0];
		$m    = $lastLog();
		$I->update($poem, ['due_on' => '2026-11-20']);
		$run();
		$L = $lines($m);
		$check('NC due date changed: the assignee, "Due date changed"', $is($L, $anna, 'due_changed', 'assigned')
			&& ($L[$anna]['details']['due_on']['to'] ?? '') === '2026-11-20', json_encode($L[$anna] ?? null));
		$check('NC due date changed: assignees only (not Ben, who follows the project)', !isset($L[$ben]));
		$m = $lastLog();
		$I->update($poem, ['title' => 'A poem']);
		$run();
		$check('NC a wording change tells nobody (Q6 A)', $count($m) === 0);

		// --------------------------------------------- acting for (setup 3)
		$m = $lastLog();
		$C($dad, $anna)->add('item', $poem, 'Anna will finish this tonight.');
		$run();
		$L = $lines($m);
		$check('NP acting for: Anna told, "Changes made for you" (Q4 A)', $is($L, $anna, 'for_you', 'for_you'), json_encode(array_map(static fn ($r) => [$r['kind'], $r['why']], $L)));
		$check('NP the one acting (Dad) is the actor: no line, no copy', !isset($L[$dad]));
		$check('NF the work is Anna\'s: Dad does not start following', $follow('item_follows', 'item_id', $poem, $dad) === null);

		// --------------------------------------------------------- discussion
		$m    = $lastLog();
		$talk = $as($pat)->get(DiscussionService::class)->start($english, 'Book list', "Ideas welcome, @[Anna](u:{$anna}).");
		$run();
		$L = $lines($m);
		$check('NC a new discussion: Anna mentioned in its opening post', $is($L, $anna, 'mentioned', 'mentioned') && (int) $L[$anna]['thing_id'] === $talk
			&& $L[$anna]['thing_type'] === 'discussion');
		$check('NC Ben: "New in a project you follow"', $is($L, $ben, 'project_new', 'project'));
		$check('NF who started it follows it; the mentioned too', $follow('discussion_follows', 'discussion_id', $talk, $pat)['reason'] === 'added'
			&& $follow('discussion_follows', 'discussion_id', $talk, $anna)['reason'] === 'mentioned');

		// ------------------------------------------------------------ members
		$m = $lastLog();
		$as($pat)->get(MembershipService::class)->add($english, $out, $keys['contributor']);
		$run();
		$check('NC added to a project: Out, "Added to or removed from a project"', $is($lines($m), $out, 'members', 'member'));

		$m = $lastLog();
		$as($pat)->get(MembershipService::class)->remove($english, $ben);
		$run();
		$L = $lines($m);
		$check('NP removed: Ben told, though he can no longer see it', $is($L, $ben, 'members', 'member') && ($L[$ben]['details']['change'] ?? '') === 'removed');

		$m = $lastLog();
		$C($pat)->add('item', $essay, 'Thanks, everyone.');
		$I->create($english, null, ['title' => 'Play']);
		$run();
		$L = $lines($m);
		$check('NP permission dropped: Ben, still following the item, is not told', !isset($L[$ben]));
		$check('NP Out, now a member and following School, is told of the new item', $is($L, $out, 'project_new', 'project'));

		// ------------------------------------------------ strongest reason, once
		$followProject($anna, $school);
		$m = $lastLog();
		$as($pat)->get(DiscussionService::class)->start($english, 'Reading', "Start here, @[Anna](u:{$anna}).");
		$run();
		$L = $lines($m);
		$check('NC mentioned and following the project: one line, "Mentioned"', $count($m) === count($L) && $is($L, $anna, 'mentioned', 'mentioned'));

		// ===================================================================
		// NM  How each line will be mailed
		// ===================================================================
		$m = $lastLog();
		$C($dad)->add('item', $poem, 'Proud of you.');
		$run();
		$L = $lines($m);
		$check('NM "New comments" starts in the daily summary', ($L[$anna]['mail_state'] ?? '') === 'summary' && $L[$anna]['mail_due_at'] === null);

		$q('INSERT INTO notify_prefs (account_id, user_id, kind, delivery, updated_at) VALUES (:a, :u, :k, :d, NOW())',
			['a' => $accountId, 'u' => $anna, 'k' => 'comment', 'd' => 'now']);
		$m = $lastLog();
		$C($dad)->add('item', $poem, 'Dinner at six.');
		$run();
		$L    = $lines($m);
		$wait = (int) $one('SELECT TIMESTAMPDIFF(MINUTE, created_at, mail_due_at) FROM notifications WHERE id = :i', ['i' => $L[$anna]['id'] ?? 0]);
		$check('NM a changed choice wins: Right away waits 10 minutes (Q9 A)', ($L[$anna]['mail_state'] ?? '') === 'waiting' && $wait === NotifyJob::WAIT_MINUTES);

		$q("UPDATE notify_prefs SET delivery = 'off' WHERE user_id = :u AND kind = 'comment'", ['u' => $anna]);
		$m = $lastLog();
		$C($dad)->add('item', $poem, 'Or seven.');
		$run();
		$L = $lines($m);
		$check('NM Don\'t email: still in the list, no mail', isset($L[$anna]) && $L[$anna]['mail_state'] === 'none');

		$m = $lastLog();
		$I->assign($poem, [$anna, $gran]);
		$run();
		$check('NM "Assigned" starts Right away', ($lines($m)[$gran]['mail_state'] ?? '') === 'waiting');

		// ===================================================================
		// NJ  Batches, once only, old entries, entries about nothing
		// ===================================================================
		$m = $lastLog();
		$C($pat)->add('item', $poem, 'One.');
		$C($pat)->add('item', $poem, 'Two.');
		$C($pat)->add('item', $poem, 'Three.');

		$engineFor = (new \ReflectionProperty(NotifyJob::class, 'engineFor'))->getValue($job);
		$small     = new NotifyJob($pdo, $engineFor, new NotifyKinds(), $boot->get(\Bfm\Core\Log\Actions::class), $boot->get(\Bfm\Core\Error\Logger::class), 2);
		$setCursor($m);
		$r = $small->runAccount($accountId, 1);
		$check('NJ one batch of 2 reads 2 entries and says more are waiting', $r['entries'] === 2 && $r['more'] === true, json_encode($r));
		$check('NJ the cursor moved exactly 2 entries', $cursor() === (int) $one('SELECT id FROM activity_log WHERE account_id = :a AND id > :m ORDER BY id LIMIT 1 OFFSET 1', ['a' => $accountId, 'm' => $m]));
		$r = $small->runAccount($accountId);
		$check('NJ the rest in the next batches', $r['more'] === false && $cursor() === $lastLog());
		$before = $count($m);
		$setCursor($m);
		$r = $run();
		$check('NJ read again (as after a crash): nobody told twice', $count($m) === $before && $r['told'] === 0 && $r['entries'] === 3, json_encode($r));

		// An entry written before C6 (no mention_ids): the comment's stored mentions.
		$m = $lastLog();
		$q('INSERT INTO activity_log (account_id, actor_user_id, action, target_type, target_id, target_name, project_id, details, created_at)
		    VALUES (:a, :ben, \'comment.added\', \'comment\', :c, \'Essay\', :p, :d, NOW())',
			['a' => $accountId, 'ben' => $ben, 'c' => $c1, 'p' => $english, 'd' => json_encode(['on' => 'item', 'thing' => $essay, 'title' => 'Essay'])]);
		$run();
		$L = $lines($m);
		$check('NJ an entry from before C6: the comment\'s stored mentions are told', $is($L, $pat, 'mentioned', 'mentioned') && $is($L, $gran, 'mentioned', 'mentioned'));

		$m = $lastLog();
		$q('INSERT INTO activity_log (account_id, actor_user_id, action, target_type, target_id, project_id, details, created_at)
		    VALUES (:a, :p1, \'comment.added\', \'comment\', 999999999, :p, :d, NOW())',
			['a' => $accountId, 'p1' => $pat, 'p' => $english, 'd' => '{"on":"item","thing":"nine"}']);
		$r = $run();
		$check('NJ an entry about nothing readable tells nobody and is stepped over', $count($m) === 0 && $cursor() === $lastLog());

		// A thing removed for good before the job reads its entry.
		$gone = $I->create($english, null, ['title' => 'Draft'], [$anna])[0];
		$pdo->beginTransaction();
		(new ItemPurger($pdo))->purgeTree($accountId, $gone);
		$pdo->commit();
		$ran = true;

		try
			{
			$run();
			}
		catch (\Throwable)
			{
			$ran = false;
			}

		$check('NF a thing gone before the job reads it: no error, read past', $ran && $cursor() === $lastLog());
		$check('NF and no follow row for it', (int) $one('SELECT COUNT(*) FROM item_follows WHERE item_id = :i', ['i' => $gone]) === 0);

		// Admin actions tell nobody.
		$m = $lastLog();
		$as($pat)->get(MembershipService::class)->setRole($english, $anna, $keys['lead']);
		$run();
		$check('NC an admin change (a role) tells nobody', $count($m) === 0);

		// ===================================================================
		// W  Wiring
		// ===================================================================
		$check('W the notify job runs first in BFM Cron, every minute', $boot->get(JobRegistry::class)->all()[0]->name() === 'notify' && $job->everySeconds() === 60);
		$check('W the kinds are registered', $boot->get(NotifyKinds::class) instanceof NotifyKinds);
		$check('W nothing notify is on Deps (machinery)', !method_exists(Deps::class, 'notifyJob') && !method_exists(Deps::class, 'notifyRules'));
		}
	catch (\Throwable $e)
		{
		$where = [];

		foreach ($e->getTrace() as $f)
			{
			if (isset($f['file']) && (str_contains($f['file'], 'c6-notify') || str_contains($f['file'], 'Notify') || str_contains($f['file'], 'Service')))
				{
				$where[] = basename($f['file']) . ':' . $f['line'];
				}
			}

		$check('c6-notify ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine()
			. ' via ' . implode(' < ', array_slice($where, 0, 6)));
		}
	finally
		{
		if ($accountId !== null)
			{
			if ($pdo->inTransaction())
				{
				$pdo->rollBack();
				}

			bfm_selftest_purge($pdo, $accountId);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $accountId]);
			}
		}
	})();
