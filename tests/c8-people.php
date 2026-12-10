<?php
declare(strict_types=1);

/**
 * C8 self-test, database sections (Part 1), in a throwaway account removed
 * at the end. Included by bin/c8-selftest.php, which supplies
 * $check(name, ok, detail), $throws(fn, class) and $basePath.
 *
 *   M   migration 0015's shape
 *   L   logins keep the idle limit they started under (Q16 A): written at
 *       login, honored by find(), purgeExpired() and the cleanup; lowering
 *       the setting ends no running login; "indefinitely" switched off
 *   ST  the Logins tab's saving: all or nothing, one log row per change,
 *       settings.manage; AuthConfig reads what was saved
 *   G   the General tab: site name and time zone, refused and saved,
 *       logged; the top bar's name
 *   P   the people core: add with a typed password (Member and Full when
 *       the adder cannot give roles), change, switch off and on, the Q7
 *       rule, not while acting for someone, the last active Owner
 */

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\People\PeopleRefused;
use Bfm\Core\People\PeopleService;
use Bfm\Core\People\PeopleStore;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\RoleService;
use Bfm\Core\Permissions\RoleStore;
use Bfm\Core\Permissions\ToolAccess;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Settings\AccountSettingsService;
use Bfm\Core\Settings\Settings;
use Bfm\Core\Settings\SettingsRefused;
use Bfm\Core\Settings\SettingsService;
use Bfm\Core\Settings\SettingsStore;

require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';

(static function () use ($check, $throws, $basePath): void
	{
	$cfg  = bfm_config();
	$boot = new Container();
	((require $basePath . '/core/services.php')($cfg))($boot);
	$pdo = $boot->get(\PDO::class);

	$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
		{
		$s = $pdo->prepare($sql);
		$s->execute($p);
		return $s;
		};
	$one = static fn (string $sql, array $p = []): mixed => $q($sql, $p)->fetchColumn();

	// ============================================================== M
	$col = static fn (string $t, string $c): bool => (int) $one(
		'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
		['t' => $t, 'c' => $c]
	) === 1;

	foreach ([['users', 'invited_at'], ['users', 'must_change_password'], ['users', 'details_removed_at'], ['sessions', 'idle_minutes'], ['mail_queue', 'from_name']] as [$t, $c])
		{
		$check("M {$t}.{$c} exists", $col($t, $c));
		}

	foreach (['known_browsers', 'resend_marks'] as $t)
		{
		$check("M table {$t} exists", (int) $one('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t', ['t' => $t]) === 1);
		}

	$enum = (string) $one("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'email_tokens' AND COLUMN_NAME = 'purpose'");
	$check('M email_tokens.purpose takes invite', str_contains($enum, "'invite'"), $enum);
	$check('M no running browser or indefinite login is left without its limit',
		(int) $one("SELECT COUNT(*) FROM sessions WHERE length_kind IN ('browser', 'idle') AND idle_minutes IS NULL AND created_at < NOW() - INTERVAL 1 DAY") === 0);

	$accountId = null;

	try
		{
		$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
			->execute(['n' => 'c8-people', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
		$accountId = (int) $pdo->lastInsertId();
		$keys      = bfm_selftest_seed($pdo, $accountId);

		$tenant = new TenantContext();
		$tenant->bind($accountId);
		$logger   = $boot->get(\Bfm\Core\Error\Logger::class);
		$settings = static fn (): Settings => new Settings(new SettingsStore($pdo, $tenant), $logger);

		$mkUser = static function (string $login, string $name, bool $owner, ?int $siteRole) use ($pdo, $accountId, $keys, $q): int
			{
			$pdo->prepare(
				'INSERT INTO users (account_id, login_name, display_name, password_hash, limit_id, is_owner, is_active, created_at)'
				. ' VALUES (:a, :l, :d, :h, :lim, :o, 1, NOW())'
			)->execute(['a' => $accountId, 'l' => $login, 'd' => $name, 'h' => PasswordHasher::hash('Unused-pass-9x'), 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
			$id = (int) $pdo->lastInsertId();

			if ($siteRole !== null)
				{
				$q('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())', ['a' => $accountId, 'u' => $id, 'r' => $siteRole]);
				}

			return $id;
			};

		$owner = $mkUser('owner@c8.local', 'Olive Owner', true, null);
		$admin = $mkUser('admin@c8.local', 'Adam Admin', false, $keys['admin']);
		$pat   = $mkUser('pat@c8.local', 'Pat Parent', false, $keys['member']);
		$anna  = $mkUser('anna@c8.local', 'Anna', false, $keys['basic']);
		$mem   = $mkUser('mem@c8.local', 'Mel Member', false, $keys['member']);

		$auth0    = AuthConfig::fromSettings($settings());
		$sessions = new SessionStore($pdo, $tenant, $auth0);

		/** @return array{0: Container, 1: string} the person's services, and the login's cookie value */
		$as = static function (int $uid, ?int $actingFor = null) use ($basePath, $cfg, $accountId, $sessions, $q): array
			{
			$c = new Container();
			((require $basePath . '/core/services.php')($cfg))($c);
			$c->get(TenantContext::class)->bind($accountId);
			$new = $sessions->create($uid, 'browser', 'password', '192.0.2.8', 'c8-selftest');

			if ($actingFor !== null)
				{
				$q('UPDATE sessions SET acting_for_user_id = :f WHERE id = :s', ['f' => $actingFor, 's' => $new->record->id]);
				}

			[$rec, $user] = $sessions->find($new->token);
			$c->get(SessionContext::class)->bind($rec, $user);

			return [$c, $new->token];
			};

		$lastLog = static fn (): int => (int) $one('SELECT COALESCE(MAX(id), 0) FROM activity_log WHERE account_id = :a', ['a' => $accountId]);
		$logged  = static fn (int $after): array => $q('SELECT action, actor_user_id, target_id, details FROM activity_log WHERE account_id = :a AND id > :b ORDER BY id', ['a' => $accountId, 'b' => $after])->fetchAll(\PDO::FETCH_ASSOC);

		// ============================================================== L
		$check('L nothing stored: AuthConfig from settings is B1\'s', $auth0 == AuthConfig::fromConfig([]), json_encode((array) $auth0));

		$short = AuthConfig::fromConfig(['auth' => ['browser_idle_hours' => 2, 'idle_days' => 3]]);
		$long  = AuthConfig::fromConfig(['auth' => ['browser_idle_hours' => 10]]);
		$sShort = new SessionStore($pdo, $tenant, $short);
		$sLong  = new SessionStore($pdo, $tenant, $long);

		$b2 = $sShort->create($mem, 'browser', 'password', null, 'L');
		$i3 = $sShort->create($mem, 'idle', 'password', null, 'L');
		$f7 = $sShort->create($mem, 'fixed', 'password', null, 'L');
		$b10 = $sLong->create($mem, 'browser', 'password', null, 'L');
		$idle = static fn (int $sid): mixed => $one('SELECT idle_minutes FROM sessions WHERE id = :s', ['s' => $sid]);

		$check('L a browser login stores its idle limit (2 hours)', (int) $idle($b2->record->id) === 120);
		$check('L an indefinite login stores its idle limit (3 days)', (int) $idle($i3->record->id) === 4320);
		$check('L a fixed login stores none (it has an end date)', $idle($f7->record->id) === null);
		$check('L an indefinite login\'s cookie lasts its own limit', $i3->record->cookieExpires !== null && abs($i3->record->cookieExpires - time() - 4320 * 60) < 120);

		$q('UPDATE sessions SET last_seen_at = NOW() - INTERVAL 3 HOUR WHERE id IN (:a, :b)', ['a' => $b2->record->id, 'b' => $b10->record->id]);
		$check('L idle 3 hours: the 2-hour login has ended', $sShort->find($b2->token) === null);
		$check('L idle 3 hours: the 10-hour login carries on, read by a store whose setting now says 2', $sShort->find($b10->token) !== null);

		$b10b = $sLong->create($mem, 'browser', 'password', null, 'L');
		$q('UPDATE sessions SET last_seen_at = NOW() - INTERVAL 11 HOUR WHERE id = :a', ['a' => $b10b->record->id]);
		$sShort->purgeExpired();
		$check('L purgeExpired keeps a login inside its own limit and ends one past it',
			(int) $one('SELECT COUNT(*) FROM sessions WHERE id = :s', ['s' => $b10->record->id]) === 1
			&& (int) $one('SELECT COUNT(*) FROM sessions WHERE id = :s', ['s' => $b10b->record->id]) === 0);

		$q("INSERT INTO sessions (account_id, user_id, token_hash, csrf_secret, length_kind, last_seen_at, created_at) VALUES (:a, :u, :h, 'x', 'browser', NOW() - INTERVAL 9 HOUR, NOW())", ['a' => $accountId, 'u' => $mem, 'h' => bin2hex(random_bytes(32))]);
		$q("INSERT INTO sessions (account_id, user_id, token_hash, csrf_secret, length_kind, last_seen_at, created_at) VALUES (:a, :u, :h, 'x', 'browser', NOW() - INTERVAL 7 HOUR, NOW())", ['a' => $accountId, 'u' => $mem, 'h' => bin2hex(random_bytes(32))]);
		$sShort->purgeExpired();
		$check('L a row with no limit uses 8 hours: 9 idle ends, 7 idle stays',
			(int) $one("SELECT COUNT(*) FROM sessions WHERE account_id = :a AND idle_minutes IS NULL AND length_kind = 'browser'", ['a' => $accountId]) === 1);

		$off = new SessionStore($pdo, $tenant, AuthConfig::fromConfig(['auth' => ['allow_indefinite' => false]]));
		$check('L "indefinitely" switched off: refused for a new login', $throws(static fn () => $off->create($mem, 'idle', 'password', null, 'L'), \InvalidArgumentException::class));
		$check('L "indefinitely" switched off: an existing one carries on', $off->find($i3->token) !== null);
		$q('DELETE FROM sessions WHERE account_id = :a', ['a' => $accountId]);

		// ============================================================== ST
		[$O, $oToken] = $as($owner);
		[$A]          = $as($admin);
		[$M]          = $as($mem);
		$sO = $O->get(SettingsService::class);

		$before = $lastLog();
		$check('ST a Member may not save login settings (403)', $throws(static fn () => $M->get(SettingsService::class)->setMany(['auth.fixed_days' => '5']), Forbidden::class));

		$e = null;

		try
			{
			$sO->setMany(['auth.fixed_days' => '5', 'auth.lockout_attempts' => '1', 'auth.allow_indefinite' => '2']);
			}
		catch (SettingsRefused $ex)
			{
			$e = $ex;
			}

		$check('ST two bad values: refused together, each named', $e !== null && array_keys($e->fields) === ['auth.lockout_attempts', 'auth.allow_indefinite'], $e === null ? 'none' : json_encode($e->fields));
		$check('ST refused: nothing saved, not even the good one', $settings()->int('auth.fixed_days') === 7 && $lastLog() === $before);

		$changed = $sO->setMany(['auth.fixed_days' => '5', 'auth.lockout_attempts' => '5', 'auth.allow_indefinite' => '0', 'auth.invite_days' => '3']);
		$check('ST saved: only what changed is reported', $changed === ['auth.fixed_days', 'auth.allow_indefinite', 'auth.invite_days'], json_encode($changed));
		$rows = $logged($before);
		$check('ST one setting.changed row per change, by the Owner', count($rows) === 3 && array_unique(array_column($rows, 'action')) === ['setting.changed'] && (int) $rows[0]['actor_user_id'] === $owner);
		$check('ST the row says from and to', json_decode((string) $rows[1]['details'], true) === ['setting' => 'auth.allow_indefinite', 'from' => 1, 'to' => 0], (string) $rows[1]['details']);

		$a1 = AuthConfig::fromSettings($settings());
		$check('ST AuthConfig reads what was saved', $a1->fixedDays === 5 && !$a1->allowIndefinite && $a1->inviteDays === 3);
		$check('ST a request\'s own AuthConfig is the account\'s', $A->get(AuthConfig::class)->fixedDays === 5);
		$check('ST setMany will not take the log\'s keep setting (it may need confirming)', $throws(static fn () => $sO->setMany(['log.keep_days' => '30']), \LogicException::class));
		$check('ST an unknown setting is a coding error', $throws(static fn () => $sO->setMany(['auth.nothing' => '1']), \LogicException::class));

		$q("INSERT INTO settings (account_id, setting_key, setting_value, updated_at) VALUES (:a, 'auth.idle_days', '999', NOW()) ON DUPLICATE KEY UPDATE setting_value = '999'", ['a' => $accountId]);
		$check('ST a stored value past its range reads as the default', AuthConfig::fromSettings($settings())->idleDays === 7);
		$q("DELETE FROM settings WHERE account_id = :a AND setting_key LIKE 'auth.%'", ['a' => $accountId]);

		// =============================================================== G
		$acc = $O->get(AccountSettingsService::class);
		$check('G a Member may not open the General tab (403)', $throws(static fn () => $M->get(AccountSettingsService::class)->site(), Forbidden::class));
		$check('G the site as the installer left it', $acc->site() === ['name' => 'c8-people', 'timezone' => 'America/Chicago'], json_encode($acc->site()));

		$e = null;

		try
			{
			$acc->save('   ', 'Mars/Olympus');
			}
		catch (SettingsRefused $ex)
			{
			$e = $ex;
			}

		$check('G an empty name and an unknown zone: both named, nothing saved',
			$e !== null && array_keys($e->fields) === ['site.name', 'site.timezone'] && $acc->site()['name'] === 'c8-people');
		$check('G a name over 100 characters is refused', $throws(static fn () => $acc->check(str_repeat('x', 101), 'UTC'), SettingsRefused::class));

		$before  = $lastLog();
		$changed = $acc->save("  The   Carlton\tSchool ", 'Europe/London');
		$check('G saved: the name tidied to one line, the zone', $changed === ['site.name', 'site.timezone'] && $acc->site() === ['name' => 'The Carlton School', 'timezone' => 'Europe/London'], json_encode($acc->site()));
		$check('G two setting.changed rows with from and to', array_map(static fn (array $r): array => json_decode((string) $r['details'], true), $logged($before)) === [
			['setting' => 'site.name', 'from' => 'c8-people', 'to' => 'The Carlton School'],
			['setting' => 'site.timezone', 'from' => 'America/Chicago', 'to' => 'Europe/London'],
			]);
		$check('G the top bar\'s name follows', $acc->siteName() === 'The Carlton School');
		$check('G anyone without a zone of their own follows the site\'s', $O->get(UserAccessStore::class)->timezone($mem) === 'Europe/London');
		$check('G saving the same again changes nothing', $acc->save('The Carlton School', 'Europe/London') === []);
		$secret = (string) ($cfg['app']['secret_key'] ?? '');
		$check('G "Set on the server" never shows the secret key', $secret === '' || !str_contains((string) json_encode($acc->serverFacts()), $secret));
		$check('G the zone list is every zone PHP knows', array_sum(array_map('count', AccountSettingsService::zoneGroups())) === count(\DateTimeZone::listIdentifiers()));

		// =============================================================== P
		$pA = $A->get(PeopleService::class);
		$pO = $O->get(PeopleService::class);
		$pM = $M->get(PeopleService::class);

		$check('P a Member may not add people (403)', $throws(static fn () => $pM->add('X', 'x@c8.local', null, 'Long-enough-pass-1', true), Forbidden::class));

		$e = null;

		try
			{
			$pA->add('', 'not a login', 'nope', '123', true);
			}
		catch (PeopleRefused $ex)
			{
			$e = $ex;
			}

		$check('P bad name, login, address and password: each named', $e !== null && array_keys($e->fields) === ['name', 'login', 'contact', 'password'], $e === null ? 'none' : json_encode($e->fields));
		$check('P a login name already used is refused', $throws(static fn () => $pA->add('Second Mel', 'MEM@c8.local', null, 'Long-enough-pass-1', true), PeopleRefused::class));

		$before = $lastLog();
		$ben    = $pA->add('Ben', 'Ben@C8.local', 'Ben.Parent@Example.com', 'Correct-horse-battery-9', true);
		$benRow = $q('SELECT * FROM users WHERE id = :u', ['u' => $ben])->fetch(\PDO::FETCH_ASSOC);
		$check('P added: login name normalized, active, must change, address unconfirmed',
			$benRow['login_name'] === 'ben@c8.local' && (int) $benRow['is_active'] === 1 && (int) $benRow['must_change_password'] === 1
			&& $benRow['contact_email'] === 'ben.parent@example.com' && $benRow['contact_verified_at'] === null, json_encode($benRow));
		$check('P added: the password works', password_verify('Correct-horse-battery-9', (string) $benRow['password_hash']));
		$check('P added with no roles given: Member and Full (P-3 A)', $O->get(UserAccessStore::class)->siteRoleIds($ben) === [$keys['member']] && (int) $benRow['limit_id'] === $keys['full']);
		$rows = $logged($before);
		$det  = json_decode((string) ($rows[0]['details'] ?? 'null'), true);
		$check('P one user.created row by the Admin, roles in words, no password',
			count($rows) === 1 && $rows[0]['action'] === 'user.created' && (int) $rows[0]['actor_user_id'] === $admin
			&& $det['site_roles'] === ['Member'] && $det['limit'] === 'Full' && $det['how'] === 'typed' && !str_contains((string) $rows[0]['details'], 'Correct-horse'), (string) ($rows[0]['details'] ?? ''));

		// A person's page: an Admin who has not joined a project of theirs sees it named, linked to the project's own page
		// (which offers Join), not to its Members page, which answers 404 to someone who may not view it (E2 Part 8b).
		$pdo->prepare('INSERT INTO projects (account_id, parent_id, name, description, kind, created_by_id, created_at) VALUES (?, NULL, ?, ?, NULL, ?, NOW())')
			->execute([$accountId, 'Pe Joined', '', $owner]);
		$pe = (int) $pdo->lastInsertId();
		$q("INSERT INTO project_users (account_id, project_id, user_id, state, role_id, via, added_by_id, created_at) VALUES (?, ?, ?, 'member', ?, 'added', NULL, NOW()), (?, ?, ?, 'member', ?, 'added', NULL, NOW())",
			[$accountId, $pe, $ben, $keys['contributor'], $accountId, $pe, $owner, $keys['lead']]);
		[$A2] = $as($admin);
		[$O2] = $as($owner);
		$peA  = $A2->get(PeopleService::class)->person($ben);
		$peO  = $O2->get(PeopleService::class)->person($ben);
		$check('P person page: an Admin not in the project sees it named, not opened (no Members link)', array_column($peA['projects'], 'id') === [$pe]
			&& $peA['projects'][0]['open'] === false && $peA['hidden'] === 0, json_encode([$peA['projects'], $peA['hidden']]));
		$check('P person page: a member of the project opens it (its Members page)', array_column($peO['projects'], 'id') === [$pe] && $peO['projects'][0]['open'] === true,
			json_encode($peO['projects']));
		$q('DELETE FROM project_users WHERE account_id = ? AND project_id = ?', [$accountId, $pe]);
		$q('DELETE FROM projects WHERE account_id = ? AND id = ?', [$accountId, $pe]);

		// Someone with "Manage people" but not "Manage roles".
		$rs = new RoleService(new ToolAccess('c8-selftest'), new RoleStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), new \Bfm\Core\Permissions\UserLinkStore($pdo, $tenant), $O->get(PermissionEngine::class), $O->get(\Bfm\Core\Permissions\PermissionRegistry::class), (new ActivityLog($pdo, $tenant, null))->withLabel('c8-selftest'), new Transaction($pdo), null);
		$peopleOnly = $rs->createRole('site', 'People only', null, ['users.manage']);
		$rs->giveSiteRole($pat, $peopleOnly);
		[$P]  = $as($pat);
		$pP   = $P->get(PeopleService::class);
		$check('P without "Manage roles": giving roles is refused (403)', $throws(static fn () => $pP->add('C', 'c@c8.local', null, 'Long-enough-pass-1', false, [$keys['admin']]), Forbidden::class));
		$cid = $pP->add('Cara', 'cara@c8.local', null, 'Long-enough-pass-1', false);
		$check('P without "Manage roles": Member and Full', $O->get(UserAccessStore::class)->siteRoleIds($cid) === [$keys['member']]);
		$check('P with "Manage roles": the roles chosen', $O->get(UserAccessStore::class)->siteRoleIds($pA->add('Dee', 'dee@c8.local', null, 'Long-enough-pass-1', false, [$keys['basic']], $keys['restricted'])) === [$keys['basic']]);
		$check('P a role from the wrong list is refused', $throws(static fn () => $pA->add('E', 'e@c8.local', null, 'Long-enough-pass-1', false, [$keys['lead']]), PeopleRefused::class));
		// E2 6d finding 19 (Danny's A): "Manage people" without the Admin's site powers cannot take over an Admin's login.
		$check('P Q7 (19): without the Admin\'s site powers, no change to an Admin\'s login (403)',
			$throws(static fn () => $pP->setPassword($admin, 'Admins-new-pass-c8-19', false), Forbidden::class)
			&& $throws(static fn () => $pP->change($admin, 'Adam', 'adam19@c8.local'), Forbidden::class)
			&& $throws(static fn () => $pP->switchOff($admin), Forbidden::class)
			&& password_verify('Long-enough-pass-1', (string) $one('SELECT password_hash FROM users WHERE id = :u', ['u' => $cid])));
		$check('P Q7 (19): ...but a Member\'s login, yes', $pP->setPassword($cid, 'Willow-gate-19-c8x', false) >= 0);

		// -- change
		$before = $lastLog();
		$check('P change: name and login', $pA->change($mem, 'Mel M. Member', 'mel@c8.local') === true
			&& (string) $one('SELECT login_name FROM users WHERE id = :u', ['u' => $mem]) === 'mel@c8.local');
		$det = json_decode((string) ($logged($before)[0]['details'] ?? 'null'), true);
		$check('P change: logged with from and to', $det === ['name' => ['from' => 'Mel Member', 'to' => 'Mel M. Member'], 'login' => ['from' => 'mem@c8.local', 'to' => 'mel@c8.local']], json_encode($det));
		$check('P change: nothing new is no change and no row', $pA->change($mem, 'Mel M. Member', 'mel@c8.local') === false && count($logged($before)) === 1);
		$check('P change: a taken login name is refused', $throws(static fn () => $pA->change($mem, 'Mel', 'anna@c8.local'), PeopleRefused::class));
		$check('P Q7: an Admin may not change an Owner (403)', $throws(static fn () => $pA->change($owner, 'Olive', 'owner@c8.local'), Forbidden::class));
		$check('P Q7: an Owner may change an Admin', $pO->change($admin, 'Adam A. Admin', 'admin@c8.local') === true);
		$check('P Q7: nobody changes their own login name here', $throws(static fn () => $pA->change($admin, 'Adam', 'adam@c8.local'), PeopleRefused::class));
		$check('P Q7: their own display name is allowed', $pA->change($admin, 'Adam Admin', 'admin@c8.local') === true);
		$check('P no such person', $throws(static fn () => $pA->change(999999999, 'X', 'x@c8.local'), PeopleRefused::class));

		// -- switch off
		$s1 = $sessions->create($mem, 'browser', 'password', null, 'P');
		$s2 = $sessions->create($mem, 'fixed', 'password', null, 'P');
		$q("INSERT INTO email_tokens (account_id, user_id, purpose, token_hash, expires_at, created_at) VALUES (:a, :u, 'reset', :h, NOW() + INTERVAL 1 HOUR, NOW())", ['a' => $accountId, 'u' => $mem, 'h' => bin2hex(random_bytes(32))]);
		$q('INSERT INTO user_links (account_id, user_id, for_user_id, created_at) VALUES (:a, :p, :m, NOW())', ['a' => $accountId, 'p' => $anna, 'm' => $mem]);
		$actingTok = $sessions->create($anna, 'browser', 'password', null, 'P');
		$q('UPDATE sessions SET acting_for_user_id = :m WHERE id = :s', ['m' => $mem, 's' => $actingTok->record->id]);
		$check('P (setup) Anna is acting for Mel', ($sessions->find($actingTok->token)[0]->actingForUserId ?? null) === $mem);

		$check('P Q7: nobody switches themselves off', $throws(static fn () => $pA->switchOff($admin), PeopleRefused::class));
		$check('P Q7: an Admin may not switch off an Owner (403)', $throws(static fn () => $pA->switchOff($owner), Forbidden::class));

		$melLogins = (int) $one('SELECT COUNT(*) FROM sessions WHERE user_id = :u', ['u' => $mem]);
		$before    = $lastLog();
		$check('P switch off', $pA->switchOff($mem) === true && (int) $one('SELECT is_active FROM users WHERE id = :u', ['u' => $mem]) === 0);
		$check('P switch off: every login ended', $sessions->find($s1->token) === null && $sessions->find($s2->token) === null
			&& (int) $one('SELECT COUNT(*) FROM sessions WHERE user_id = :u', ['u' => $mem]) === 0);
		$check('P switch off: emailed links deleted', (int) $one('SELECT COUNT(*) FROM email_tokens WHERE user_id = :u', ['u' => $mem]) === 0);
		$annaNow = $sessions->find($actingTok->token);
		$check('P switch off: acting for them stops at once (Anna stays logged in)', $annaNow !== null && $annaNow[0]->actingForUserId === null);
		$check('P switch off: kept in lists, links and roles', (int) $one('SELECT COUNT(*) FROM user_links WHERE for_user_id = :u', ['u' => $mem]) === 1
			&& $O->get(UserAccessStore::class)->siteRoleIds($mem) === [$keys['member']]);
		$check('P switch off: the permission engine answers no for them (no notifications, no mail)', !(new PermissionEngine(
			$O->get(\Bfm\Core\Permissions\PermissionRegistry::class), new RoleStore($pdo, $tenant), new UserAccessStore($pdo, $tenant),
			new \Bfm\Core\Projects\ProjectStore($pdo, $tenant), new \Bfm\Core\Projects\MembershipStore($pdo, $tenant), $logger,
			))->allows($mem, 'projects.create'));
		$det = json_decode((string) ($logged($before)[0]['details'] ?? 'null'), true);
		$check('P switch off: logged with what ended', ($logged($before)[0]['action'] ?? '') === 'user.switched_off' && $det === ['logins_ended' => $melLogins, 'links_deleted' => 1] && $melLogins >= 2, json_encode($det));
		$check('P switch off twice: nothing more', $pA->switchOff($mem) === false && count($logged($before)) === 1);

		// -- switch on
		$check('P switch on', $pA->switchOn($mem) === true && (int) $one('SELECT is_active FROM users WHERE id = :u', ['u' => $mem]) === 1);
		$check('P switch on: ended logins stay ended', $sessions->find($s1->token) === null);
		$check('P switch on: logged', ($logged($before)[1]['action'] ?? '') === 'user.switched_on');
		$q('UPDATE users SET is_active = 0, details_removed_at = NOW() WHERE id = :u', ['u' => $cid]);
		$check('P switch on after Remove personal details is refused', $throws(static fn () => $pA->switchOn($cid), PeopleRefused::class));
		$check('P a removed person gets no new name', $throws(static fn () => $pA->change($cid, 'Cara', 'cara@c8.local'), PeopleRefused::class));

		// -- the last active Owner, by a tool (trusted, still bound by it)
		$toolLog = (new ActivityLog($pdo, $tenant, null))->withLabel('c8-selftest');
		$tool    = new PeopleService(
			new ToolAccess('c8-selftest'), new PeopleStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), new RoleStore($pdo, $tenant),
			$sessions, $O->get(PermissionEngine::class), $toolLog, new Transaction($pdo),
			new \Bfm\Core\Auth\PasswordPolicy(), 'c8.local',
			$rs,
			new \Bfm\Core\Projects\MembershipService(new ToolAccess('c8-selftest'), new \Bfm\Core\Projects\MembershipStore($pdo, $tenant), new \Bfm\Core\Projects\ProjectStore($pdo, $tenant), new RoleStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), $O->get(PermissionEngine::class), $toolLog, new Transaction($pdo), null),
			new \Bfm\Core\Permissions\UserLinkStore($pdo, $tenant),
			$O->get(\Bfm\Core\Auth\CredentialStore::class), $O->get(\Bfm\Core\Auth\EmailTokens::class), $O->get(\Bfm\Core\Auth\ContactMail::class),
			$O->get(\Bfm\Core\Auth\ResetRequests::class), $O->get(\Bfm\Core\Auth\LoginThrottle::class), $O->get(\Bfm\Core\Auth\Passkey\PasskeyStore::class),
			$O->get(\Bfm\Core\Auth\SecurityNotices::class), new \Bfm\Core\Notify\NotificationStore($pdo, $tenant), new \Bfm\Core\Notify\NotifyKinds(),
			$O->get(\Bfm\Core\Mail\Mailer::class), $O->get(AuthConfig::class), $logger,
			);
		$check('P the last active Owner cannot be switched off, even by a tool', $throws(static fn () => $tool->switchOff($owner), PeopleRefused::class)
			&& (int) $one('SELECT is_active FROM users WHERE id = :u', ['u' => $owner]) === 1);
		$q('UPDATE users SET is_owner = 1 WHERE id = :u', ['u' => $pat]);
		$check('P with a second Owner, an Owner may switch the other off', $pO->switchOff($pat) === true);
		$q('UPDATE users SET is_owner = 0, is_active = 1 WHERE id = :u', ['u' => $pat]);
		$check('P a tool may switch someone off and on', $tool->switchOff($pat) === true && $tool->switchOn($pat) === true);
		$check('P a tool\'s change is logged under its name', (string) $one("SELECT actor_label FROM activity_log WHERE account_id = :a AND action = 'user.switched_on' ORDER BY id DESC LIMIT 1", ['a' => $accountId]) === 'c8-selftest');

		// -- not while acting for someone (decision 1)
		$q('INSERT INTO user_links (account_id, user_id, for_user_id, created_at) VALUES (:a, :p, :m, NOW())', ['a' => $accountId, 'p' => $admin, 'm' => $anna]);
		[$AA] = $as($admin, $anna);
		$check('P while acting for someone, people cannot be managed (403)', $throws(static fn () => $AA->get(PeopleService::class)->switchOff($mem), Forbidden::class)
			&& (int) $one('SELECT is_active FROM users WHERE id = :u', ['u' => $mem]) === 1);

		// -- the people actions are all declared (C5's rule, here for C8's)
		$declared = require $basePath . '/core/Log/action-list.php';
		$written  = $q('SELECT DISTINCT action FROM activity_log WHERE account_id = :a', ['a' => $accountId])->fetchAll(\PDO::FETCH_COLUMN);
		$check('P every action this test wrote is in the action list', array_diff($written, array_keys($declared)) === [], implode(',', array_diff($written, array_keys($declared))));
		}
	finally
		{
		if ($accountId !== null)
			{
			bfm_selftest_purge($pdo, $accountId);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $accountId]);
			}
		}
	})();
