<?php
declare(strict_types=1);

/**
 * C8 self-test, Part 3's sections, in a throwaway account removed at the
 * end. Included by bin/c8-selftest.php, which supplies $check(name, ok,
 * detail), $throws(fn, class) and $basePath.
 *
 * Mail: nothing here is sent. Mail rows this test makes itself are stored
 * 'failed' (the cross-account sweep never picks them up); the notices the
 * new-browser check queues go through a 'file' mailer and are marked
 * 'failed' as soon as they have been looked at.
 *
 *   RD  Remove personal details (step 10, Q10 A, P-1 A): who may (a Member
 *       403, while acting 403, an Admin on an Owner 403, an Owner on an
 *       Owner refused, yourself refused), only when switched off, the name
 *       typed exactly; what goes (the users row, every per-person table,
 *       links both ways, failed logins and reset requests under the old
 *       name, mail to their address: all of it when the address is theirs
 *       alone, only under their name when shared); the log (entries about
 *       them: the name and every name or address in the details; work
 *       entries: their name at their number's place only, a namesake kept;
 *       entries about someone else untouched); user.details_removed names
 *       no one; afterwards: never switched on, never again, no password;
 *       the page (what goes and stays, the form only when allowed, 422 on a
 *       wrong name, the button removes)
 *   NB  The new-browser warning (step 11, Q17 A): first login recorded with
 *       no warning, the cookie set (64 hex, HttpOnly, two years); the same
 *       browser quiet; a second browser warns (a line, a mail to the
 *       confirmed address); a browser not seen for 90 days warns again; a
 *       cookie that is not ours counts as none; a failed login records
 *       nothing; joining by an invitation records the browser with no
 *       warning; a passkey login's notice says passkey; the three login
 *       paths are wired to the check; a database fault is logged and the
 *       login goes on; the cleanup removes rows not seen for 90 days
 *   AC  every action written is declared
 */

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\CredentialStore;
use Bfm\Core\Auth\EmailTokens;
use Bfm\Core\Auth\KnownBrowsers;
use Bfm\Core\Auth\LoginService;
use Bfm\Core\Auth\LoginThrottle;
use Bfm\Core\Auth\NewBrowserCheck;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\ResetRequests;
use Bfm\Core\Auth\SecurityNotices;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Mail\MailConfig;
use Bfm\Core\Mail\Mailer;
use Bfm\Core\Mail\MailQueue;
use Bfm\Core\Mail\Message;
use Bfm\Core\Notify\NotificationStore;
use Bfm\Core\Notify\NotifyKinds;
use Bfm\Core\People\InvitationService;
use Bfm\Core\People\PeopleRefused;
use Bfm\Core\People\PeopleService;
use Bfm\Core\People\PeopleStore;
use Bfm\Core\Template\Engine;

require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';
require_once $basePath . '/core/pages/people.php';

(static function () use ($check, $throws, $basePath): void
	{
	$cfg  = bfm_config();
	$boot = new Container();
	((require $basePath . '/core/services.php')($cfg))($boot);
	$pdo    = $boot->get(\PDO::class);
	$logger = $boot->get(\Bfm\Core\Error\Logger::class);
	$appUrl = (string) ($cfg['app']['url'] ?? '');

	$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
		{
		$s = $pdo->prepare($sql);
		$s->execute($p);
		return $s;
		};
	$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();

	$mailDir    = $basePath . '/storage/mail';
	$mailBefore = is_dir($mailDir) ? (glob($mailDir . '/*.eml') ?: []) : [];
	$tmpLogs    = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bfm-c8p3-' . bin2hex(random_bytes(4));
	@mkdir($tmpLogs, 0700, true);
	$accountId  = null;

	try
		{
		$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
			->execute(['n' => 'The C8 School 3', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
		$accountId = (int) $pdo->lastInsertId();
		$keys      = bfm_selftest_seed($pdo, $accountId);

		$tenant = new TenantContext();
		$tenant->bind($accountId);
		$sessions = new SessionStore($pdo, $tenant, AuthConfig::fromConfig([]));

		$mkUser = static function (string $login, string $name, bool $owner, ?int $siteRole, ?string $contact = null, bool $confirmed = false, ?string $password = 'Owner-pass-c8-77') use ($pdo, $accountId, $keys, $q): int
			{
			$pdo->prepare(
				'INSERT INTO users (account_id, login_name, display_name, password_hash, contact_email, contact_verified_at, limit_id, is_owner, is_active, created_at)'
				. ' VALUES (:a, :l, :d, :h, :c, ' . ($confirmed ? 'NOW()' : 'NULL') . ', :lim, :o, 1, NOW())'
			)->execute(['a' => $accountId, 'l' => $login, 'd' => $name, 'h' => $password === null ? null : PasswordHasher::hash($password), 'c' => $contact, 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
			$id = (int) $pdo->lastInsertId();

			if ($siteRole !== null)
				{
				$q('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())', ['a' => $accountId, 'u' => $id, 'r' => $siteRole]);
				}

			return $id;
			};

		$owner = $mkUser('owner@c8c.local', 'Olive Owner', true, null);
		$opal  = $mkUser('opal@c8c.local', 'Opal Owner', true, null);
		$admin = $mkUser('admin@c8c.local', 'Adam Admin', false, $keys['admin']);
		$mel   = $mkUser('mel@c8c.local', 'Mel Member', false, $keys['member']);
		$pat   = $mkUser('pat@c8c.local', 'Pat Parent', false, $keys['member']);
		$anna  = $mkUser('anna@c8c.local', 'Anna', false, $keys['basic'], 'family@example.org', true, 'Anna-walks-c8-91x');
		$ben   = $mkUser('ben@c8c.local', 'Ben Bright', false, $keys['member'], 'ben.bright@example.com', true);
		$twin  = $mkUser('ben2@c8c.local', 'Ben Bright', false, $keys['member']);
		$q('UPDATE users SET is_active = 0 WHERE id = :u', ['u' => $opal]);
		$q('UPDATE users SET pending_contact_email = :p WHERE id = :u', ['p' => 'family@example.org', 'u' => $ben]);
		$q('INSERT INTO user_links (account_id, user_id, for_user_id, created_at) VALUES (:a, :p, :c, NOW())', ['a' => $accountId, 'p' => $pat, 'c' => $ben]);
		$q('INSERT INTO user_links (account_id, user_id, for_user_id, created_at) VALUES (:a, :p, :c, NOW())', ['a' => $accountId, 'p' => $ben, 'c' => $anna]);
		// Acting for someone needs a link (B3 re-checks it on every request).
		$q('INSERT INTO user_links (account_id, user_id, for_user_id, created_at) VALUES (:a, :p, :c, NOW())', ['a' => $accountId, 'p' => $admin, 'c' => $anna]);

		/** @return Container a logged-in person's container */
		$as = static function (int $uid, ?int $for = null) use ($basePath, $cfg, $accountId, $sessions, $q): Container
			{
			$c = new Container();
			((require $basePath . '/core/services.php')($cfg))($c);
			$c->get(TenantContext::class)->bind($accountId);
			$new = $sessions->create($uid, 'browser', 'password', '192.0.2.9', 'c8-selftest');

			if ($for !== null)
				{
				$q('UPDATE sessions SET acting_for_user_id = :f WHERE id = :s', ['f' => $for, 's' => $new->record->id]);
				}

			[$rec, $user] = $sessions->find($new->token);
			$c->get(SessionContext::class)->bind($rec, $user);

			return $c;
			};

		/** @return Container nobody logged in, the account bound (the login page's) */
		$anon = static function () use ($basePath, $cfg, $accountId): Container
			{
			$c = new Container();
			((require $basePath . '/core/services.php')($cfg))($c);
			$c->get(TenantContext::class)->bind($accountId);
			$c->get(SessionContext::class)->bindGuest();

			return $c;
			};

		$lastLog = static fn (): int => (int) $one('SELECT COALESCE(MAX(id), 0) FROM activity_log WHERE account_id = :a', ['a' => $accountId]);
		$req     = static function (string $method, string $path, array $route = [], array $post = [], array $cookies = [], string $ua = 'c8-selftest') use ($appUrl): Request
			{
			return (new Request($method, $path, [], $post, ['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => $ua], $cookies, $appUrl))->withRouteParams($route);
			};

		$O = $as($owner);
		$A = $as($admin);
		$M = $as($mel);
		$pO = $O->get(PeopleService::class);
		$pA = $A->get(PeopleService::class);
		$pM = $M->get(PeopleService::class);

		// ============================================================== RD
		$check('RD a Member may not (403)', $throws(static fn () => $pM->removeDetails($ben, 'Ben Bright'), Forbidden::class));
		$check('RD while acting for someone (403)', $throws(static fn () => $as($admin, $anna)->get(PeopleService::class)->removeDetails($ben, 'Ben Bright'), Forbidden::class));
		$check('RD an Admin on an Owner (403)', $throws(static fn () => $pA->removeDetails($opal, 'Opal Owner'), Forbidden::class));
		$check('RD an Owner on a switched-off Owner: refused', $throws(static fn () => $pO->removeDetails($opal, 'Opal Owner'), PeopleRefused::class));
		$check('RD yourself: refused', $throws(static fn () => $pO->removeDetails($owner, 'Olive Owner'), PeopleRefused::class));
		$check('RD while switched on: refused', $throws(static fn () => $pA->removeDetails($ben, 'Ben Bright'), PeopleRefused::class));

		$DA = $A->get(Deps::class);
		$r  = person_remove_form($req('GET', '/admin/people/' . $ben . '/remove', ['id' => (string) $ben]), $DA);
		$check('RD page, switched on: what goes and stays, no form', $r->status === 200 && str_contains($r->body(), 'Former member ' . $ben)
			&& str_contains($r->body(), 'Text other people wrote is not changed') && !str_contains($r->body(), 'name="confirm_name"'));

		$check('RD switched off first', $pA->switchOff($ben) === true);

		// What Remove personal details must clear, made after switching off
		// (switching off already ends logins and links).
		$sessions->create($ben, 'browser', 'password', '192.0.2.9', 'c8-selftest');
		$A->get(EmailTokens::class)->issue($ben, 'reset', null, 3600);
		$A->get(KnownBrowsers::class)->seenAtLogin($ben, KnownBrowsers::newValue());
		$A->get(LoginThrottle::class)->recordFailure('ben@c8c.local', '192.0.2.11');
		$A->get(ResetRequests::class)->record('ben@c8c.local', '192.0.2.11');
		(new NotificationStore($pdo, $tenant))->addSecurityLine($ben, 'sec_logins_ended', 'none', ['count' => 1]);

		$fileCfg = MailConfig::fromConfig(['app' => $cfg['app'] ?? [], 'mail' => ['transport' => 'file']]);
		$rawQ    = new MailQueue($pdo, $tenant, null, $fileCfg->builder(), $logger);
		$mail    = static function (string $to, ?string $name) use ($rawQ, $q): int
			{
			$id = $rawQ->queue(new Message('test', $to, 'Held for the test', '<p>Hi</p>', 'Hi', (string) $name));
			// Failed: the cross-account sweep never sends it.
			$q("UPDATE mail_queue SET state = 'failed', attempts = 3, to_name = :n WHERE id = :id", ['n' => $name, 'id' => $id]);
			return $id;
			};
		$m1 = $mail('ben.bright@example.com', 'Ben Bright');
		$m2 = $mail('ben.bright@example.com', null);
		$m3 = $mail('ben.bright@example.com', 'Ben Old Name');
		$m4 = $mail('family@example.org', 'Ben Bright');
		$m5 = $mail('family@example.org', 'Anna');

		$logA = $A->get(ActivityLog::class);
		$logA->record('user.changed', 'user', $ben, null, ['name' => ['from' => 'Ben Old Name', 'to' => 'Ben Bright'], 'login' => ['from' => 'benold@c8c.local', 'to' => 'ben@c8c.local']], 'Ben Bright');
		$logA->record('user.reset_sent', 'user', $ben, null, ['to' => 'b***@example.com'], 'Ben Bright');
		$lAssign  = $lastLog() + 1;
		$logA->record('item.assigned', 'item', 7, null, ['added' => ['Ben Bright', 'Ben Bright'], 'added_ids' => [$ben, $twin], 'removed' => ['Ben Bright'], 'removed_ids' => [$twin]], 'Essay');
		$lMention = $lastLog() + 1;
		$logA->record('comment.added', 'comment', 8, null, ['mentions' => ['Anna', 'Ben Bright'], 'mention_ids' => [$anna, $ben]], 'Essay');
		$lAnna    = $lastLog() + 1;
		$logA->record('user.changed', 'user', $anna, null, ['note' => 'Ben Bright'], 'Anna');
		$lTwin    = $lastLog() + 1;
		$logA->record('user.changed', 'user', $twin, null, ['name' => ['from' => 'B. Bright', 'to' => 'Ben Bright']], 'Ben Bright');
		$detailsOf = static fn (int $id): array => (array) json_decode((string) $one('SELECT details FROM activity_log WHERE account_id = :a AND id = :i', ['a' => $accountId, 'i' => $id]), true);

		$check('RD set up: the rows to clear are there', (int) $one('SELECT COUNT(*) FROM sessions WHERE user_id = :u', ['u' => $ben]) === 1
			&& (int) $one('SELECT COUNT(*) FROM known_browsers WHERE user_id = :u', ['u' => $ben]) === 1
			&& (int) $one('SELECT COUNT(*) FROM notifications WHERE user_id = :u', ['u' => $ben]) >= 1
			&& $detailsOf($lAssign)['added_ids'] === [$ben, $twin]);

		$e = null;

		try
			{
			$pA->removeDetails($ben, 'ben bright');
			}
		catch (PeopleRefused $ex)
			{
			$e = $ex;
			}

		$check('RD the name not typed exactly: refused on the confirm box', $e !== null && isset($e->fields['confirm']));

		$r = person_remove_form($req('GET', '/admin/people/' . $ben . '/remove', ['id' => (string) $ben]), $DA);
		$check('RD page, switched off: the form', $r->status === 200 && str_contains($r->body(), 'name="confirm_name"') && str_contains($r->body(), 'Former member ' . $ben));
		$r = person_remove($req('POST', '/admin/people/' . $ben . '/remove', ['id' => (string) $ben], ['confirm_name' => 'Ben']), $DA);
		$check('RD page, a wrong name: 422 with the reason', $r->status === 422 && str_contains($r->body(), 'field-error'));
		$check('RD ...nothing changed', $one('SELECT display_name FROM users WHERE id = :u', ['u' => $ben]) === 'Ben Bright');

		$before = $lastLog();
		$r      = person_remove($req('POST', '/admin/people/' . $ben . '/remove', ['id' => (string) $ben], ['confirm_name' => '  Ben   Bright ']), $DA);
		$check('RD page: the button removes (spaces around and between do not matter)', in_array($r->status, [302, 303], true), (string) $r->status);

		$u = $q('SELECT display_name, login_name, password_hash, contact_email, pending_contact_email, contact_verified_at, timezone, is_active, is_owner, details_removed_at FROM users WHERE id = :u', ['u' => $ben])->fetch(\PDO::FETCH_ASSOC);
		$check('RD the users row: Former member, a login that cannot be typed, nothing personal',
			$u['display_name'] === 'Former member ' . $ben && $u['login_name'] === 'removed-' . $ben . '@removed.invalid'
			&& $u['password_hash'] === null && $u['contact_email'] === null && $u['pending_contact_email'] === null
			&& $u['contact_verified_at'] === null && $u['timezone'] === null && (int) $u['is_active'] === 0 && $u['details_removed_at'] !== null, json_encode($u));

		$left = [];

		foreach (PeopleStore::REMOVED_WITH_DETAILS as $t)
			{
			$n = (int) $one("SELECT COUNT(*) FROM `{$t}` WHERE account_id = :a AND user_id = :u", ['a' => $accountId, 'u' => $ben]);

			if ($n > 0)
				{
				$left[] = "{$t} {$n}";
				}
			}

		$check('RD every per-person table emptied', $left === [], implode(', ', $left));
		$check('RD Responsible for links, both ways, gone', (int) $one('SELECT COUNT(*) FROM user_links WHERE account_id = :a AND (user_id = :u OR for_user_id = :u2)', ['a' => $accountId, 'u' => $ben, 'u2' => $ben]) === 0);
		$check('RD failed logins and reset requests under the old login name gone',
			(int) $one("SELECT COUNT(*) FROM login_attempts WHERE account_id = :a AND login_name = 'ben@c8c.local'", ['a' => $accountId]) === 0
			&& (int) $one("SELECT COUNT(*) FROM reset_requests WHERE account_id = :a AND login_name = 'ben@c8c.local'", ['a' => $accountId]) === 0);
		$alive = static fn (int $id): bool => (int) $one('SELECT COUNT(*) FROM mail_queue WHERE id = :i', ['i' => $id]) === 1;
		$check('RD mail to an address of their own: all of it, whatever name it carries', !$alive($m1) && !$alive($m2) && !$alive($m3));
		$check('RD mail to a shared address: theirs gone, the other person\'s kept', !$alive($m4) && $alive($m5));

		$about = $q("SELECT action, target_name, details FROM activity_log WHERE account_id = :a AND target_type = 'user' AND target_id = :u AND action <> 'user.details_removed'", ['a' => $accountId, 'u' => $ben])->fetchAll(\PDO::FETCH_ASSOC);
		$leaks = array_filter($about, static fn (array $r): bool => $r['target_name'] !== 'Former member ' . $ben
			|| preg_match('/Ben Bright|Ben Old Name|benold@|ben@c8c|b\*\*\*@|ben\.bright@|family@/', (string) $r['details']) === 1);
		$check('RD entries about them: the name and every name or address replaced', count($about) >= 3 && $leaks === [], json_encode(array_values($leaks)));
		$d = $detailsOf($lAssign);
		$check('RD a work entry: their name at their number\'s place; the namesake kept',
			$d['added'] === ['Former member ' . $ben, 'Ben Bright'] && $d['removed'] === ['Ben Bright'] && $d['added_ids'] === [$ben, $twin], json_encode($d));
		$d = $detailsOf($lMention);
		$check('RD a mention entry: their name only', $d['mentions'] === ['Anna', 'Former member ' . $ben], json_encode($d));
		$check('RD entries about someone else untouched', $detailsOf($lAnna) === ['note' => 'Ben Bright'] && ($detailsOf($lTwin)['name']['to'] ?? '') === 'Ben Bright'
			&& $one('SELECT target_name FROM activity_log WHERE id = :i', ['i' => $lTwin]) === 'Ben Bright');

		$rows = $q('SELECT action, target_name, details FROM activity_log WHERE account_id = :a AND id > :b ORDER BY id', ['a' => $accountId, 'b' => $before])->fetchAll(\PDO::FETCH_ASSOC);
		$last = end($rows) ?: [];
		$check('RD logged: user.details_removed, under the new name, naming no one',
			($last['action'] ?? '') === 'user.details_removed' && $last['target_name'] === 'Former member ' . $ben
			&& !str_contains((string) $last['details'], 'Ben') && (int) (json_decode((string) $last['details'], true)['log_entries_changed'] ?? 0) >= 5, json_encode($last));

		$check('RD afterwards: never switched on', $throws(static fn () => $pA->switchOn($ben), PeopleRefused::class));
		$check('RD afterwards: not again', $throws(static fn () => $pA->removeDetails($ben, 'Former member ' . $ben), PeopleRefused::class));
		$check('RD afterwards: no password can be set', $throws(static fn () => $pA->setPassword($ben, 'A-new-pass-c8-55x', false), PeopleRefused::class));
		$r = person_show($req('GET', '/admin/people/' . $ben, ['id' => (string) $ben]), $DA);
		$check('RD the person\'s page shows Former member', $r->status === 200 && str_contains($r->body(), 'Former member ' . $ben) && !str_contains($r->body(), 'ben.bright@example.com'));
		$check('RD the namesake is untouched', $one('SELECT display_name FROM users WHERE id = :u', ['u' => $twin]) === 'Ben Bright');

		// ============================================================== NB
		$secure  = (new Request('GET', '/', [], [], [], [], $appUrl))->isSecure();
		$cname   = KnownBrowsers::cookieName($secure);
		$stopRef = new \ReflectionProperty(SecurityNotices::class, 'stop');

		/** A login page's LoginService, its notices mailed to files. */
		$loginSvc = static function () use ($anon, $fileCfg, $pdo, $basePath, $logger, $appUrl, $stopRef): LoginService
			{
			$c      = $anon();
			$t      = $c->get(TenantContext::class);
			$mailer = new Mailer($c->get(Engine::class), new MailQueue($pdo, $t, $fileCfg->makeTransport($basePath . '/storage', $logger), $fileCfg->builder(), $logger), $fileCfg, $appUrl);
			$notes  = new SecurityNotices($c->get(CredentialStore::class), $mailer, $logger, $c->get(NotifyKinds::class), new NotificationStore($pdo, $t), $stopRef->getValue($c->get(SecurityNotices::class)), $appUrl);

			return new LoginService($c->get(CredentialStore::class), $c->get(LoginThrottle::class), $c->get(SessionStore::class), $c->get(SessionContext::class),
				$c->get(AuthConfig::class), new NewBrowserCheck(new KnownBrowsers($pdo, $t), $notes, $logger));
			};
		$login = static function (string $password, array $cookies = []) use ($loginSvc, $req, $cname, $secure): array
			{
			$out = $loginSvc()->attempt('anna@c8c.local', $password, 'browser', $req('POST', '/login', [], [], $cookies, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130.0'));

			if (!$out->ok)
				{
				return ['ok' => false, 'cookie' => null];
				}

			return ['ok' => true, 'cookie' => $out->applyCookies(Response::text(''), $secure)->cookie($cname)];
			};
		$rowsOf  = static fn (int $u): int => (int) $one('SELECT COUNT(*) FROM known_browsers WHERE account_id = :a AND user_id = :u', ['a' => $accountId, 'u' => $u]);
		$lines   = static fn (int $u): array => $q("SELECT details, mail_state FROM notifications WHERE account_id = :a AND user_id = :u AND kind = 'sec_new_browser' ORDER BY id", ['a' => $accountId, 'u' => $u])->fetchAll(\PDO::FETCH_ASSOC);
		$mails   = static function (int $u) use ($q, $accountId): int
			{
			$n = (int) $q("SELECT COUNT(*) FROM mail_queue WHERE account_id = :a AND kind = 'notify.security' AND to_address = 'family@example.org'", ['a' => $accountId])->fetchColumn();
			// Held: never sent by the sweep.
			$q("UPDATE mail_queue SET state = 'failed' WHERE account_id = :a AND state = 'waiting'", ['a' => $accountId]);
			return $n;
			};
		$hex = '/\A[0-9a-f]{64}\z/';

		$check('NB Anna starts with no browsers', $rowsOf($anna) === 0);
		$first = $login('Anna-walks-c8-91x');
		$c1    = $first['cookie']['value'] ?? '';
		$check('NB first login: the cookie set, 64 hex, HttpOnly, for about two years', $first['ok'] && preg_match($hex, $c1) === 1
			&& ($first['cookie']['httponly'] ?? false) === true && abs(($first['cookie']['expires'] ?? 0) - (time() + 730 * 86400)) < 120, json_encode($first['cookie']));
		$check('NB first login: recorded, as a hash, no warning', $rowsOf($anna) === 1 && $lines($anna) === [] && $mails($anna) === 0
			&& $one('SELECT browser_hash FROM known_browsers WHERE user_id = :u', ['u' => $anna]) === hash('sha256', $c1));

		$q('UPDATE known_browsers SET last_seen_at = NOW() - INTERVAL 10 DAY WHERE user_id = :u', ['u' => $anna]);
		$again = $login('Anna-walks-c8-91x', [$cname => $c1]);
		$check('NB the same browser: quiet, stamped, the same cookie again', $again['ok'] && ($again['cookie']['value'] ?? '') === $c1 && $rowsOf($anna) === 1 && $lines($anna) === []
			&& (int) $one('SELECT TIMESTAMPDIFF(MINUTE, last_seen_at, NOW()) FROM known_browsers WHERE user_id = :u', ['u' => $anna]) < 2);

		$second = $login('Anna-walks-c8-91x');
		$c2     = $second['cookie']['value'] ?? '';
		$l      = $lines($anna);
		$check('NB a second browser: a new cookie, recorded', $second['ok'] && preg_match($hex, $c2) === 1 && $c2 !== $c1 && $rowsOf($anna) === 2);
		$check('NB ...warned: a line in her list with the browser and the way in', count($l) === 1 && str_contains((string) $l[0]['details'], 'Chrome') && str_contains((string) $l[0]['details'], 'password'), json_encode($l));
		$check('NB ...and a mail to her confirmed address (Right away to start)', $mails($anna) === 1 && ($l[0]['mail_state'] ?? '') === 'sent');

		$q('UPDATE known_browsers SET last_seen_at = NOW() - INTERVAL 91 DAY WHERE user_id = :u AND browser_hash = :h', ['u' => $anna, 'h' => hash('sha256', $c1)]);
		$stale = $login('Anna-walks-c8-91x', [$cname => $c1]);
		$check('NB a browser not seen for 90 days: warned again, brought back', $stale['ok'] && count($lines($anna)) === 2 && $rowsOf($anna) === 2
			&& (int) $one('SELECT TIMESTAMPDIFF(MINUTE, last_seen_at, NOW()) FROM known_browsers WHERE user_id = :u AND browser_hash = :h', ['u' => $anna, 'h' => hash('sha256', $c1)]) < 2);
		$mails($anna);

		$odd = $login('Anna-walks-c8-91x', [$cname => 'not-one-of-ours']);
		$check('NB a cookie that is not ours counts as none: a new one, a warning', $odd['ok'] && preg_match($hex, $odd['cookie']['value'] ?? '') === 1 && $rowsOf($anna) === 3 && count($lines($anna)) === 3);
		$mails($anna);

		$bad = $login('wrong-password-here');
		$check('NB a failed login: nothing recorded, no cookie', !$bad['ok'] && $rowsOf($anna) === 3 && count($lines($anna)) === 3);
		$q('DELETE FROM login_attempts WHERE account_id = :a', ['a' => $accountId]);

		// A passkey login goes through the same check with 'passkey'.
		$cP  = $anon();
		$tP  = $cP->get(TenantContext::class);
		$nbP = new NewBrowserCheck(new KnownBrowsers($pdo, $tP), new SecurityNotices($cP->get(CredentialStore::class),
			new Mailer($cP->get(Engine::class), new MailQueue($pdo, $tP, $fileCfg->makeTransport($basePath . '/storage', $logger), $fileCfg->builder(), $logger), $fileCfg, $appUrl),
			$logger, $cP->get(NotifyKinds::class), new NotificationStore($pdo, $tP), $stopRef->getValue($cP->get(SecurityNotices::class)), $appUrl), $logger);
		$v = $nbP->atLogin($anna, $req('POST', '/login/passkey', [], [], [], 'Mozilla/5.0 (Macintosh) Safari/605.1'), 'passkey');
		$l = $lines($anna);
		$check('NB a passkey login: the notice says passkey', preg_match($hex, $v) === 1 && count($l) === 4 && str_contains((string) $l[3]['details'], 'passkey'), json_encode($l[3] ?? null));
		$mails($anna);

		// Wiring: every way of logging in holds the check.
		$cW    = $anon();
		$wired = static function (object $o) : bool
			{
			$p = new \ReflectionProperty($o, 'browsers');
			return $p->getValue($o) instanceof NewBrowserCheck;
			};
		$check('NB wired: the password login, the passkey login, joining by invitation',
			$wired($cW->get(LoginService::class)) && $wired($cW->get(\Bfm\Core\Auth\Passkey\PasskeyService::class)) && $wired($cW->get(InvitationService::class)));

		// Joining by an invitation: recorded, never a warning (a first login).
		$kim = $mkUser('kim@c8c.local', 'Kimberly Invited', false, $keys['member'], 'kim.mail@example.com', false, null);
		$q('UPDATE users SET invited_at = NOW() WHERE id = :u', ['u' => $kim]);
		$tok = $cW->get(EmailTokens::class)->issue($kim, 'invite', 'kim.mail@example.com', 3600);
		$res = $cW->get(InvitationService::class)->accept($tok, 'Sunny-joins-c8-73q', 'Sunny-joins-c8-73q', $req('POST', '/invite/' . $tok));
		$kc  = $res['login']?->applyCookies(Response::text(''), $secure)->cookie($cname);
		$check('NB joining: recorded, the cookie set, no warning', ($res['dead'] ?? true) === false && $res['errors'] === [] && preg_match($hex, $kc['value'] ?? '') === 1
			&& $rowsOf($kim) === 1 && $lines($kim) === [], json_encode($res['errors'] ?? null));

		// A database fault: logged, and the login goes on.
		$broken = new \PDO('mysql:host=' . $cfg['db']['host'] . ';port=' . (int) ($cfg['db']['port'] ?? 3306) . ';dbname=information_schema;charset=utf8mb4',
			(string) $cfg['db']['username'], (string) $cfg['db']['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
		$tLog   = new \Bfm\Core\Error\Logger($tmpLogs);
		$nbX    = new NewBrowserCheck(new KnownBrowsers($broken, $tenant), new SecurityNotices($boot->get(CredentialStore::class), $boot->get(Mailer::class), $tLog), $tLog);
		$okX    = true;

		try
			{
			$vX = $nbX->atLogin($anna, $req('POST', '/login'), 'password');
			}
		catch (\Throwable)
			{
			$okX = false;
			$vX  = '';
			}

		$logged = implode('', array_map('file_get_contents', (array) glob($tmpLogs . DIRECTORY_SEPARATOR . '*.log')));
		$check('NB a database fault: no exception, a cookie value, logged', $okX && preg_match($hex, $vX) === 1 && str_contains($logged, 'the login went on'));

		// The cleanup: rows not seen for 90 days go.
		$q('UPDATE known_browsers SET last_seen_at = NOW() - INTERVAL 91 DAY WHERE user_id = :u AND browser_hash = :h', ['u' => $anna, 'h' => hash('sha256', $c2)]);
		$q('UPDATE known_browsers SET last_seen_at = NOW() - INTERVAL 89 DAY WHERE user_id = :u AND browser_hash = :h', ['u' => $anna, 'h' => hash('sha256', $c1)]);
		KnownBrowsers::purgeStale($pdo);
		$check('NB the cleanup: 91 days gone, 89 kept',
			(int) $one('SELECT COUNT(*) FROM known_browsers WHERE user_id = :u AND browser_hash = :h', ['u' => $anna, 'h' => hash('sha256', $c2)]) === 0
			&& (int) $one('SELECT COUNT(*) FROM known_browsers WHERE user_id = :u AND browser_hash = :h', ['u' => $anna, 'h' => hash('sha256', $c1)]) === 1);
		$check('NB the notice kind: Right away to start, never in a summary', $boot->get(NotifyKinds::class)->delivery('sec_new_browser', null) === NotifyKinds::NOW
			&& $boot->get(NotifyKinds::class)->isSecurity('sec_new_browser'));
		}
	catch (\Throwable $e)
		{
		$check('c8-people-3 ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
		}
	finally
		{
		if ($accountId !== null)
			{
			if ($pdo->inTransaction())
				{
				$pdo->rollBack();
				}

			// AC: every action this test wrote is declared.
			$declared = require $basePath . '/core/Log/action-list.php';
			$written  = $q('SELECT DISTINCT action FROM activity_log WHERE account_id = :a', ['a' => $accountId])->fetchAll(\PDO::FETCH_COLUMN);
			$check('AC (part 3) every action this test wrote is in the action list', array_diff($written, array_keys($declared)) === [], implode(',', array_diff($written, array_keys($declared))));

			bfm_selftest_purge($pdo, $accountId);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $accountId]);
			}

		foreach (array_diff(is_dir($mailDir) ? (glob($mailDir . '/*.eml') ?: []) : [], $mailBefore) as $f)
			{
			@unlink($f);
			}

		foreach ((array) glob($tmpLogs . DIRECTORY_SEPARATOR . '*') as $f)
			{
			@unlink((string) $f);
			}

		@rmdir($tmpLogs);
		}
	})();
