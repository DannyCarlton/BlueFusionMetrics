<?php
declare(strict_types=1);

/**
 * C6 self-test, sections PL, PF, PP, PR, PS, PW: Part 2's pages (C6-BUILDPLAN.md
 * section 6; build steps 5-7), against the real database in a throwaway
 * account removed at the end. Included by bin/c6-selftest.php, which
 * supplies $check(name, ok, detail), $throws(fn, class) and $basePath.
 *
 * Every person is a fresh container from core/services.php, bound to the
 * account and to a login of theirs; lines come from the notify job BFM
 * Cron runs.
 *
 * The people:
 *   Owner   makes the projects
 *   Pat     Lead of School (so of English beneath it)
 *   Anna    Contributor in English
 *   Ben     Contributor in English
 *   Dad     Contributor in English; responsible for Anna (copies off to
 *           start); acts for her
 *   Out     not a member
 *
 *   PL the list: the count, sentences, links, why, grouping, opening a
 *      thing marks it read, Mark all read, a thing no longer seen, copies,
 *      paging by line number
 *   PF Follow buttons: the view, stop, follow again, refused for a thing
 *      not seen or in the bin, acting for, projects and those above
 *   PP "Email me about": the view, saving only changes, back to the
 *      starting choice, nothing changed, refused values, the hour, copies,
 *      acting for (logged "Dad, for Anna"), greyed without an address
 *   PR the pages render: the list, the count, Email me about, an item with
 *      its Follow button, Follow answered as JSON
 *   PS the count is a background request: it never keeps a login alive
 *   PW wiring
 */

use Bfm\Core\Auth\AuthCookies;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionMiddleware;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Comments\CommentService;
use Bfm\Core\Container;
use Bfm\Core\Cron\JobRegistry;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Items\ItemService;
use Bfm\Core\Log\Actions;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Notify\NotificationService;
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
		// Setup
		// ===================================================================
		$pdo->prepare('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())')
			->execute(['n' => 'c6-pages', 's' => 'selftest-' . bin2hex(random_bytes(4))]);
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

			$new   = $sessions->create($uid, 'browser', 'password', '192.0.2.7', 'c6-selftest');
			[$rec] = $sessions->find($new->token);

			if ($for !== null)
				{
				$sessions->setActingFor($rec->id, $uid, $for);
				}

			[$rec, $user] = $sessions->find($new->token);
			$c->get(SessionContext::class)->bind($rec, $user);

			return $c;
			};

		$mkUser = static function (string $login, string $name, array $siteRoles) use ($pdo, $accountId, $keys): int
			{
			$pdo->prepare(
				'INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
				. ' VALUES (:a, :l, :d, :h, :lim, 0, 1, NOW())'
			)->execute(['a' => $accountId, 'l' => $login, 'd' => $name, 'h' => PasswordHasher::hash('Unused-pass-9x'), 'lim' => $keys['full']]);
			$id = (int) $pdo->lastInsertId();

			foreach ($siteRoles as $r)
				{
				$pdo->prepare('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())')
					->execute(['a' => $accountId, 'u' => $id, 'r' => $keys[$r]]);
				}

			return $id;
			};

		$pdo->prepare(
			'INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, :h, :lim, 1, 1, NOW())'
		)->execute(['a' => $accountId, 'l' => 'owner@c6p.local', 'd' => 'Owner', 'h' => PasswordHasher::hash('Unused-pass-9x'), 'lim' => $keys['full']]);
		$owner = (int) $pdo->lastInsertId();
		$pat   = $mkUser('pat@c6p.local', 'Pat', ['admin']);
		$anna  = $mkUser('anna@c6p.local', 'Anna', ['basic']);
		$ben   = $mkUser('ben@c6p.local', 'Ben', ['basic']);
		$dad   = $mkUser('dad@c6p.local', 'Dad', ['basic']);
		$out   = $mkUser('out@c6p.local', 'Out', ['basic']);

		$O      = $as($owner);
		$course = [['name' => 'Unit', 'plural' => 'Units'], ['name' => 'Lesson', 'plural' => 'Lessons']];
		$school  = $O->get(ProjectService::class)->create(['name' => 'School', 'levels' => $course], null);
		$english = $O->get(ProjectService::class)->create(['name' => 'English', 'levels' => $course], $school);
		$hidden  = $O->get(ProjectService::class)->create(['name' => 'Staff room', 'levels' => $course], null);

		$members = $O->get(MembershipService::class);
		$members->add($school, $pat, $keys['lead']);

		foreach ([$anna, $ben, $dad] as $u)
			{
			$members->add($english, $u, $keys['contributor']);
			}

		$q('INSERT INTO user_links (account_id, user_id, for_user_id, created_by_id, created_at, copy_notices) VALUES (:a, :u, :f, NULL, NOW(), 0)',
			['a' => $accountId, 'u' => $dad, 'f' => $anna]);

		$job = null;

		foreach ($boot->get(JobRegistry::class)->all() as $j)
			{
			if ($j->name() === 'notify')
				{
				$job = $j;
				}
			}

		$run     = static fn (): array => $job->runAccount($accountId);
		$lastLog = static fn (): int => (new ActivityLog($pdo, $tenant, null))->lastId();
		$run(); // the cursor, at the setup's last entry

		$N = static fn (int $uid, ?int $for = null): NotificationService => $as($uid, $for)->get(NotificationService::class);
		$C = static fn (int $uid, ?int $for = null): CommentService => $as($uid, $for)->get(CommentService::class);
		$I = $as($pat)->get(ItemService::class);

		$text = static function (array $line): string
			{
			return implode('', array_map(static fn (array $p): string => $p['text'], $line['parts']));
			};
		$href = static function (array $line): ?string
			{
			foreach ($line['parts'] as $p)
				{
				if ($p['href'] !== null)
					{
					return $p['href'];
					}
				}

			return null;
			};
		$unread = static fn (int $uid): int => (int) $one('SELECT COUNT(*) FROM notifications WHERE account_id = :a AND user_id = :u AND read_at IS NULL', ['a' => $accountId, 'u' => $uid]);

		// ===================================================================
		// PL  The list
		// ===================================================================
		$essay = $I->create($english, null, ['title' => 'Essay'], [$anna])[0];
		$run();

		$NA = $N($anna);
		$check('PL the count: Anna has one unread line', $NA->unreadCount() === 1 && $unread($anna) === 1);
		$page = $NA->page();
		$l    = $page['lines'][0] ?? null;
		$check('PL the sentence: "Pat added “Essay” and assigned you"', $l !== null && $text($l) === 'Pat added “Essay” and assigned you', $l === null ? 'no line' : $text($l));
		$check('PL the thing links to the item', $l !== null && $href($l) === '/projects/' . $english . '/items/' . $essay);
		$check('PL why: assigned; where: English; unread', $l !== null && $l['why'] === 'assigned' && $l['where'] === 'English' && $l['unread'] === true);
		$check('PL the page says how many are unread', $page['unread'] === 1);
		$check('PL no paging for one line', $page['older'] === null && $page['newer'] === null);

		$C($ben)->add('item', $essay, 'First.');
		$C($ben)->add('item', $essay, 'Second.');
		$C($ben)->add('item', $essay, 'Third.');
		$run();
		$page = $NA->page();
		$g    = $page['lines'][0] ?? null;
		$check('PL three comments by one person on one thing within 30 minutes: one line',
			$g !== null && $g['count'] === 3 && count($page['lines']) === 2, json_encode(array_map($text, $page['lines'])));
		$check('PL the group says "Ben commented 3 times on “Essay”"', $g !== null && $text($g) === 'Ben commented 3 times on “Essay”', $g === null ? '' : $text($g));
		$check('PL each comment in the group links to the comment, with its excerpt', $g !== null
			&& str_contains((string) $href($g['children'][0]), '/comments/') && $g['children'][0]['excerpt'] === 'Third.');
		$check('PL why: "you’re assigned" (Anna was assigned, so follows it; Q-B A)', $g !== null && $g['why'] === 'you’re assigned', $g === null ? '' : (string) $g['why']);
		$check('PL grouping is pure: different things are separate lines', count(NotificationService::group([
			['actor' => 1, 'for' => null, 'action' => 'comment.added', 'kind' => 'comment', 'thingType' => 'item', 'thingId' => 1, 'copyOf' => null, 'why' => 'involved', 'at' => '2026-10-14 10:00:00'],
			['actor' => 1, 'for' => null, 'action' => 'comment.added', 'kind' => 'comment', 'thingType' => 'item', 'thingId' => 2, 'copyOf' => null, 'why' => 'involved', 'at' => '2026-10-14 10:01:00'],
			])) === 2);
		$check('PL grouping: more than 30 minutes apart are separate lines', count(NotificationService::group([
			['actor' => 1, 'for' => null, 'action' => 'comment.added', 'kind' => 'comment', 'thingType' => 'item', 'thingId' => 1, 'copyOf' => null, 'why' => 'involved', 'at' => '2026-10-14 10:00:00'],
			['actor' => 1, 'for' => null, 'action' => 'comment.added', 'kind' => 'comment', 'thingType' => 'item', 'thingId' => 1, 'copyOf' => null, 'why' => 'involved', 'at' => '2026-10-14 10:31:00'],
			])) === 2);

		$check('PL the count: 4 unread', $NA->unreadCount() === 4);
		$N($ben)->opened('item', $essay);
		$check('PL opening a thing marks only the opener\'s lines', $NA->unreadCount() === 4);
		$NA->opened('item', $essay);
		$check('PL opening the item marks Anna\'s lines about it read', $NA->unreadCount() === 0 && $unread($anna) === 0);
		$check('PL read lines stay in the list, no longer marked', ($NA->page()['lines'][0]['unread'] ?? true) === false);

		// Copies (Q5 A), and a thing no longer seen.
		$q('UPDATE user_links SET copy_notices = 1 WHERE account_id = :a AND user_id = :d', ['a' => $accountId, 'd' => $dad]);
		$poem = $I->create($english, null, ['title' => 'Poem'], [$anna])[0];
		$run();
		$dl = $N($dad)->page()['lines'][0] ?? null;
		$check('PL a copy: "Pat added “Poem” and assigned Anna", why "for Anna"', $dl !== null && $text($dl) === 'Pat added “Poem” and assigned Anna' && $dl['why'] === 'for Anna',
			$dl === null ? 'no line' : $text($dl) . ' / ' . $dl['why']);

		$q('UPDATE items SET deleted_at = NOW() WHERE account_id = :a AND id = :i', ['a' => $accountId, 'i' => $poem]);
		$al = $NA->page()['lines'][0] ?? null;
		$check('PL a thing in the bin: its recorded name, no link', $al !== null && $href($al) === null && str_contains($text($al), '“Poem”') && $al['where'] === null);
		$q('UPDATE items SET deleted_at = NULL WHERE account_id = :a AND id = :i', ['a' => $accountId, 'i' => $poem]);

		$as($pat)->get(MembershipService::class)->remove($english, $ben);
		$run();
		$bl = $N($ben)->page()['lines'];
		$check('PL removed from a project: told by the project\'s name, no link', ($bl[0]['parts'] ?? null) !== null
			&& $text($bl[0]) === 'Pat removed you from “English”' && $href($bl[0]) === null, $bl === [] ? 'none' : $text($bl[0]));
		$check('PL removed: lines about things he no longer sees lose their links', array_filter(array_slice($bl, 1), static fn (array $x): bool => $href($x) !== null) === []);
		$as($pat)->get(MembershipService::class)->add($english, $ben, $keys['contributor']);
		$run();
		$check('PL (setup) Ben is a member of English again', $N($ben)->projectFollowView($english)['projectId'] === $english);

		// Mark all read; paging by line number.
		$check('PL Mark all read: every unread line', $N($ben)->markAllRead() >= 1 && $unread($ben) === 0);
		$check('PL Mark all read with nothing unread: 0', $N($ben)->markAllRead() === 0);

		$ins = $pdo->prepare(
			"INSERT INTO notifications (account_id, user_id, log_id, action, kind, why, actor_user_id, project_id, thing_type, thing_id, thing_name, created_at, mail_state)
			 VALUES (:a, :u, NULL, 'item.completed', 'done', 'involved', :p, :pid, 'item', :t, :n, DATE_SUB(NOW(), INTERVAL :m MINUTE), 'none')"
		);

		for ($i = 1; $i <= 60; $i++)
			{
			$ins->execute(['a' => $accountId, 'u' => $out, 'p' => $pat, 'pid' => $english, 't' => 900000 + $i, 'n' => 'Old ' . $i, 'm' => 1000 - $i]);
			}

		$NO = $N($out);
		$p1 = $NO->page();
		$check('PL a page holds 50 lines; Older carries a line number', count($p1['lines']) === 50 && $p1['older'] !== null && $p1['newer'] === null);
		$check('PL newest first', str_contains($text($p1['lines'][0]), 'Old 60') && str_contains($text($p1['lines'][49]), 'Old 11'));
		$check('PL a line for something never seen is not linked', $href($p1['lines'][0]) === null);
		$p2 = $NO->page(['before' => $p1['older']]);
		$check('PL Older: the other 10, and a Newer link', count($p2['lines']) === 10 && $p2['older'] === null && $p2['newer'] !== null
			&& str_contains($text($p2['lines'][0]), 'Old 10'));
		$p3 = $NO->page(['after' => $p2['newer']]);
		$check('PL Newer from there: back to the newest', count($p3['lines']) === 50 && str_contains($text($p3['lines'][0]), 'Old 60') && $p3['newer'] === null);
		$check('PL a visitor has no count', $boot->get(NotificationService::class)->unreadCount() === 0);

		// ===================================================================
		// PF  Follow buttons
		// ===================================================================
		$NB = $N($ben);
		$v  = $NB->followView('item', $essay);
		$check('PF Ben commented: following, "You commented on this."', $v['following'] && $v['why'] === 'You commented on this.' && $v['who'] === null, json_encode($v));
		$v = $NB->setFollow('item', $essay, false);
		$check('PF Stop following: stopped, and it says how it starts again', !$v['following'] && $v['stopped'] && str_contains($v['why'], 'stopped following'));
		$check('PF the row says stopped (so it sticks)', $one('SELECT state FROM item_follows WHERE item_id = :i AND user_id = :u', ['i' => $essay, 'u' => $ben]) === 'stopped');
		$v = $NB->setFollow('item', $essay, true);
		$check('PF Follow again: by choice', $v['following'] && $one('SELECT reason FROM item_follows WHERE item_id = :i AND user_id = :u', ['i' => $essay, 'u' => $ben]) === 'chose');
		$v = $NB->setFollow('item', $essay, true);
		$check('PF Follow twice: still one row', (int) $one('SELECT COUNT(*) FROM item_follows WHERE item_id = :i AND user_id = :u', ['i' => $essay, 'u' => $ben]) === 1);

		$fresh = $I->create($english, null, ['title' => 'Notes'])[0];
		$v     = $NB->followView('item', $fresh);
		$check('PF never followed: a Follow button and a line on what it does', !$v['following'] && !$v['stopped'] && str_starts_with($v['why'], 'Follow to hear'));
		$check('PF a thing the person may not see: 404', $throws(static fn () => $N($out)->followView('item', $essay), NotFound::class)
			&& $throws(static fn () => $N($out)->setFollow('item', $essay, true), NotFound::class));
		$check('PF ... and no row was written', (int) $one('SELECT COUNT(*) FROM item_follows WHERE item_id = :i AND user_id = :u', ['i' => $essay, 'u' => $out]) === 0);
		$q('UPDATE items SET deleted_at = NOW() WHERE account_id = :a AND id = :i', ['a' => $accountId, 'i' => $fresh]);
		$check('PF a thing in the bin: 404', $throws(static fn () => $NB->setFollow('item', $fresh, true), NotFound::class));
		$check('PF an unknown kind: 404', $throws(static fn () => $NB->followView('osh_lesson', 1), NotFound::class));

		$ND = $N($dad, $anna);
		$v  = $ND->followView('item', $poem);
		$check('PF acting for Anna: her follow, named', $v['who'] === 'Anna' && $v['following'] && $v['why'] === 'Anna was assigned to this.', json_encode($v));
		$ND->setFollow('item', $poem, false);
		$check('PF acting for Anna: Stop writes Anna\'s row, not Dad\'s', $one('SELECT state FROM item_follows WHERE item_id = :i AND user_id = :u', ['i' => $poem, 'u' => $anna]) === 'stopped'
			&& $one('SELECT state FROM item_follows WHERE item_id = :i AND user_id = :u', ['i' => $poem, 'u' => $dad]) === false);

		$pv = $NB->projectFollowView($english);
		$check('PF a project: not followed to start, nothing above', !$pv['following'] && $pv['above'] === []);
		$pv = $N($pat)->setProjectFollow($school, true);
		$check('PF Follow this project: a row', $pv['following'] && (int) $one('SELECT COUNT(*) FROM project_follows WHERE project_id = :p AND user_id = :u', ['p' => $school, 'u' => $pat]) === 1);
		$pv = $N($pat)->projectFollowView($english);
		$check('PF a sub-project names the followed project above it (P-3 A)', !$pv['following'] && count($pv['above']) === 1 && $pv['above'][0]['name'] === 'School');
		$N($pat)->setProjectFollow($school, false);
		$check('PF Stop following a project: the row goes', (int) $one('SELECT COUNT(*) FROM project_follows WHERE project_id = :p AND user_id = :u', ['p' => $school, 'u' => $pat]) === 0);
		$check('PF a project the person may not see: 404', $throws(static fn () => $NB->setProjectFollow($hidden, true), NotFound::class));

		// ===================================================================
		// PP  "Email me about"
		// ===================================================================
		$q('UPDATE users SET contact_email = :e, contact_verified_at = NOW() WHERE account_id = :a AND id IN (:x, :y)',
			['e' => 'family@example.org', 'a' => $accountId, 'x' => $anna, 'y' => $dad]);

		$NA  = $N($anna);
		$pv  = $NA->prefsView();
		$mailOn = $pv['mailOn'];
		// C8 Part 3 added the fourth security kind: sec_new_browser (Q17 A).
		$check('PP every work kind is a row; the security kinds apart', count($pv['kinds']) === 10 && count($pv['security']) === 4
			&& in_array('sec_new_browser', array_column($pv['security'], 'kind'), true));
		$check('PP each row shows the starting choice', array_filter($pv['kinds'], static fn (array $k): bool => $k['current'] !== $k['start']) === []);
		$check('PP three choices, in order, with words', array_column($pv['kinds'][0]['choices'], 'label') === ['Right away', 'In my daily summary', 'Don\'t email']);
		$check('PP security: Right away or Don\'t email', array_column($pv['security'][0]['choices'], 'value') === ['now', 'off']);
		$check('PP the hour: 7 AM to start, 24 choices', $pv['hour'] === 7 && count($pv['hours']) === 24 && $pv['hours'][7]['label'] === '7 AM'
			&& $pv['hours'][0]['label'] === '12 AM' && $pv['hours'][12]['label'] === '12 PM');
		$check('PP greyed only when mail cannot reach them', $pv['greyed'] === !$mailOn);
		// Part 3 added the fifth: set-password.php's notice (Q15 A).
		$check('PP the always-sent notices are listed', count($pv['alwaysSent']) === 5);

		if ($mailOn)
			{
			$mark = $lastLog();
			$r    = $NA->savePrefs(['comment' => 'now', 'assigned' => 'summary', 'sec_locked_out' => 'summary', 'nothing' => 'now', 'done' => 'weekly'], 9, []);
			$prefs = $q('SELECT kind, delivery FROM notify_prefs WHERE account_id = :a AND user_id = :u ORDER BY kind', ['a' => $accountId, 'u' => $anna])->fetchAll(\PDO::FETCH_KEY_PAIR);
			$check('PP saved: only the changes are stored', $r === 'saved' && $prefs === ['assigned' => 'summary', 'comment' => 'now'], json_encode($prefs));
			$check('PP refused: a summary for a security kind, an unknown kind, an unknown choice', !isset($prefs['sec_locked_out'], $prefs['nothing'], $prefs['done']));
			$check('PP the hour saved', (int) $one('SELECT summary_hour FROM users WHERE id = :u', ['u' => $anna]) === 9);
			$log = (new ActivityLog($pdo, $tenant, null))->since($mark);
			$check('PP logged once, as Anna\'s, about Anna', count($log) === 1 && $log[0]['action'] === 'notify.prefs_changed' && $log[0]['actor'] === $anna
				&& $log[0]['for'] === null && $log[0]['targetId'] === $anna, json_encode($log));
			$check('PP the log says what changed (kind names as values)', ($log[0]['details']['summary_hour'] ?? null) === ['from' => 7, 'to' => 9]
				&& count($log[0]['details']['kinds'] ?? []) === 2);
			$check('PP the view shows the new choices', array_column($NA->prefsView()['kinds'], 'current', 'kind')['comment'] === 'now');

			$mark = $lastLog();
			$check('PP the same again: nothing changed, nothing logged', $NA->savePrefs(['comment' => 'now'], 9, []) === 'same' && (new ActivityLog($pdo, $tenant, null))->since($mark) === []);

			$NA->savePrefs(['comment' => 'summary'], null, []);
			$check('PP back to the starting choice: the row goes', $one('SELECT 1 FROM notify_prefs WHERE user_id = :u AND kind = :k', ['u' => $anna, 'k' => 'comment']) === false);

			$mark = $lastLog();
			$r    = $N($dad, $anna)->savePrefs(['done' => 'off'], null, []);
			$log  = (new ActivityLog($pdo, $tenant, null))->since($mark);
			$check('PP acting for Anna: her choice changes, logged "Dad, for Anna" (Q16 A)', $r === 'saved'
				&& $one('SELECT delivery FROM notify_prefs WHERE user_id = :u AND kind = :k', ['u' => $anna, 'k' => 'done']) === 'off'
				&& $one('SELECT 1 FROM notify_prefs WHERE user_id = :u', ['u' => $dad]) === false
				&& count($log) === 1 && $log[0]['actor'] === $dad && $log[0]['for'] === $anna);
			$check('PP acting for Anna: the page is hers, and says so', $N($dad, $anna)->prefsView()['who'] === 'Anna' && $NA->prefsView()['who'] === null);
			}
		else
			{
			$check('PP mail is set up on this machine (needed for the save checks)', false, 'mail transport is none');
			}

		// Copies (Q5 A): Dad is responsible for Anna.
		$ND = $N($dad);
		$cv = $ND->prefsView()['copies'];
		$check('PP copies: a tick box per person Dad is responsible for', count($cv) === 1 && $cv[0]['name'] === 'Anna' && $cv[0]['on'] === true);
		$check('PP copies: untick saves off', $ND->savePrefs([], null, []) === 'saved'
			&& (int) $one('SELECT copy_notices FROM user_links WHERE user_id = :u AND for_user_id = :f', ['u' => $dad, 'f' => $anna]) === 0);
		$check('PP copies: a person Dad is not responsible for is ignored', $ND->savePrefs([], null, [$ben]) === 'same'
			&& $one('SELECT 1 FROM user_links WHERE user_id = :u AND for_user_id = :f', ['u' => $dad, 'f' => $ben]) === false);
		$check('PP copies: tick saves on', $ND->savePrefs([], null, [$anna]) === 'saved'
			&& (int) $one('SELECT copy_notices FROM user_links WHERE user_id = :u AND for_user_id = :f', ['u' => $dad, 'f' => $anna]) === 1);
		$check('PP copies: nobody to copy, no tick boxes', $N($ben)->prefsView()['copies'] === []);

		// No confirmed address (Q17 A): greyed, mail choices kept.
		$q('UPDATE users SET contact_verified_at = NULL WHERE id = :u', ['u' => $anna]);
		$gv = $N($anna)->prefsView();
		$check('PP no confirmed address: greyed', $gv['greyed'] && !$gv['confirmed']);
		$before = $q('SELECT kind, delivery FROM notify_prefs WHERE user_id = :u ORDER BY kind', ['u' => $anna])->fetchAll(\PDO::FETCH_KEY_PAIR);
		$check('PP greyed: mail choices and the hour are kept as they are', $N($anna)->savePrefs(['mentioned' => 'off'], 3, []) === 'same'
			&& $q('SELECT kind, delivery FROM notify_prefs WHERE user_id = :u ORDER BY kind', ['u' => $anna])->fetchAll(\PDO::FETCH_KEY_PAIR) === $before);
		$q('UPDATE users SET contact_verified_at = NOW() WHERE id = :u', ['u' => $anna]);

		// ===================================================================
		// PR  The pages render
		// ===================================================================
		foreach (['notifications.php', 'items.php', 'projects.php', 'discussions.php', 'files-page.php'] as $f)
			{
			require_once $basePath . '/core/pages/' . $f;
			}

		$appUrl = (string) ($cfg['app']['url'] ?? '');
		$req = static function (string $method, string $path, array $route = [], array $query = [], array $post = [], array $server = []) use ($appUrl): Request
			{
			return (new Request($method, $path, $query, $post, ['REQUEST_METHOD' => $method] + $server, [], $appUrl))->withRouteParams($route);
			};

		$DA = $as($anna)->get(Deps::class);
		$N($anna)->markAllRead();
		$C($ben)->add('item', $essay, 'Fourth.');
		$run();

		$r = notifications_index($req('GET', '/notifications'), $DA);
		$b = $r->body();
		$check('PR /notifications: 200, the list, Mark all read, the count in the top bar', $r->status === 200 && str_contains($b, '<h1>Notifications</h1>')
			&& str_contains($b, '/notifications/read-all') && str_contains($b, 'data-notify-n>1<') && str_contains($b, 'notifications.js'));
		$check('PR the line links into the site (the comment)', str_contains($b, 'Ben commented on') && str_contains($b, '/comments/'));

		$r = notifications_count($req('GET', '/notifications/count'), $DA);
		$check('PR /notifications/count: JSON {count}', $r->status === 200 && json_decode($r->body(), true) === ['count' => 1]);

		$r = account_notifications($req('GET', '/account/notifications'), $DA);
		$b = $r->body();
		$check('PR Email me about: the tab, a row per kind, the hour, Always sent', $r->status === 200 && preg_match('~aria-current=page>(?:<svg class="bi"[^>]*><use[^>]*></use></svg>)?Email me about~', $b) === 1
			&& substr_count($b, 'name="kind[') === 10 * 3 + 4 * 2 && str_contains($b, 'name="kind[sec_new_browser]"') && str_contains($b, 'name="hour"') && str_contains($b, 'Always sent'), (string) substr_count($b, 'name="kind['));

		$r = item_show($req('GET', '/projects/' . $english . '/items/' . $essay, ['id' => (string) $english, 'item' => (string) $essay]), $DA);
		$b = $r->body();
		$check('PR the item page has its Follow button (Anna: Following)', $r->status === 200 && str_contains($b, 'data-follow-form')
			&& str_contains($b, '/items/' . $essay . '/follow') && str_contains($b, 'Stop following'));
		$check('PR opening the item page marked Anna\'s line read', $unread($anna) === 0);

		$r = item_follow($req('POST', '/projects/' . $english . '/items/' . $essay . '/follow', ['id' => (string) $english, 'item' => (string) $essay], [], ['follow' => '0'], ['HTTP_ACCEPT' => 'application/json']), $DA);
		$j = json_decode($r->body(), true);
		$check('PR Follow sent by script: JSON with the block drawn again', $r->status === 200 && ($j['ok'] ?? false) === true
			&& str_contains((string) ($j['html'] ?? ''), 'data-follow-box') && str_contains((string) $j['html'], '>Follow<'));
		$r = item_follow($req('POST', '/projects/' . $english . '/items/' . $essay . '/follow', ['id' => (string) $english, 'item' => (string) $essay], [], ['follow' => '1']), $DA);
		$check('PR Follow without script: back to the item at #follow', $r->status === 303 && str_ends_with((string) $r->header('Location'), '/items/' . $essay . '#follow'));
		$check('PR Follow with another project in the address: 404', $throws(static fn () => item_follow(
			$req('POST', '/projects/' . $school . '/items/' . $essay . '/follow', ['id' => (string) $school, 'item' => (string) $essay], [], ['follow' => '1']), $DA), NotFound::class));

		$r = project_show($req('GET', '/projects/' . $english, ['id' => (string) $english]), $DA);
		$check('PR the project page has "Follow this project"', $r->status === 200 && str_contains($r->body(), '/projects/' . $english . '/follow'));

		// ===================================================================
		// PS  The count never keeps a login alive
		// ===================================================================
		$new   = $sessions->create($anna, 'browser', 'password', '192.0.2.8', 'c6-selftest');
		[$sr]  = $sessions->find($new->token);
		$age = static function () use ($q, $sr, $accountId): void
			{
			$q('UPDATE sessions SET last_seen_at = DATE_SUB(NOW(), INTERVAL 10 MINUTE) WHERE account_id = :a AND id = :i', ['a' => $accountId, 'i' => $sr->id]);
			};
		$seen = static fn (): int => (int) $one('SELECT TIMESTAMPDIFF(SECOND, last_seen_at, NOW()) FROM sessions WHERE account_id = :a AND id = :i',
			['a' => $accountId, 'i' => $sr->id]);
		// Cookie names carry app.install_id (B2, P-7), as index.php sets them.
		AuthCookies::configure($cfg);
		$secure = str_starts_with($appUrl, 'https://');
		$mw     = static function (array $server) use ($sessions, $new, $secure, $appUrl): Response
			{
			$r = new Request('GET', '/notifications/count', [], [], ['REQUEST_METHOD' => 'GET'] + $server, [AuthCookies::sessionName($secure) => $new->token], $appUrl);

			return (new SessionMiddleware($sessions, new SessionContext()))->process($r, static fn (Request $r): Response => Response::json(['count' => 0]));
			};

		$age();
		$mw(['HTTP_X_BFM_BACKGROUND' => '1']);
		$check('PS a background request does not update last seen', $seen() >= 590);
		$age();
		$mw([]);
		$check('PS a person\'s request does', $seen() < 60);

		// ===================================================================
		// PW  Wiring
		// ===================================================================
		$check('PW Deps::notifications() is the service', $DA->notifications() instanceof NotificationService);
		$check('PW notify.prefs_changed is a declared admin action (Site log only)', (new Actions())->known('notify.prefs_changed') && !(new Actions())->isWork('notify.prefs_changed'));
		$check('PW the store is machinery: not on Deps', !method_exists(Deps::class, 'notificationStore'));
		}
	catch (\Throwable $e)
		{
		$where = [];

		foreach ($e->getTrace() as $f)
			{
			if (isset($f['file']) && (str_contains($f['file'], 'c6-pages') || str_contains($f['file'], 'Notif') || str_contains($f['file'], 'pages')))
				{
				$where[] = basename($f['file']) . ':' . $f['line'];
				}
			}

		$check('c6-pages ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine()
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
