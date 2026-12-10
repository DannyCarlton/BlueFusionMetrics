<?php
declare(strict_types=1);

/**
 * C8 self-test, Part 2's sections, in a throwaway account removed at the
 * end. Included by bin/c8-selftest.php, which supplies $check(name, ok,
 * detail), $throws(fn, class) and $basePath.
 *
 * Mail goes through a 'file' transport (storage/mail, the files this test
 * writes are deleted at the end), so nothing leaves the server whatever
 * config.php says. A second service with mail switched off checks the
 * refusals that need mail.
 *
 *   IN  invitations: made, logged, the link stored as a hash with the
 *       address; Send again stops the old link; refused without mail or an
 *       address; the login page and the reset page answer "not set up yet"
 *       without counting a failure
 *   JN  joining: a dead link, a bad password (the link stays), joining
 *       (password set, invitation over, address confirmed, logged as them,
 *       a login made), the link used up
 *   MC  choose your own password: the mark reaches the login, RequireLogin
 *       sends every page but the password page there (JSON: 403), the
 *       person's own change clears it
 *   AP  Add to projects: added with the role chosen; a project the adder
 *       may not manage refuses the whole add
 *   LI  the People list and a person's page
 *   PW  Set a password and End all logins: the People page and the person
 *       responsible (Q8 A); refused for an Owner, someone not linked, while
 *       acting for someone, yourself
 *   RS  Send a reset link
 *   CT  contact address: confirmation link, Mark it confirmed (the tick),
 *       Remove; the old confirmed address told
 *   OW  Make / Remove Owner: Owners only, own password, the lockout, the
 *       last Owner
 *   LK  Responsible for: add, copies, remove; nobody for an Owner
 *   PK  removing someone's passkey
 *   PG  the pages render (list, add form, person, password, contact,
 *       owner, invitation, acting-for with the two buttons); an invited
 *       person's page: a live link, one run out, none ever made (12-07)
 *   AC  every action written is declared
 */

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\ContactMail;
use Bfm\Core\Auth\CredentialStore;
use Bfm\Core\Auth\EmailTokens;
use Bfm\Core\Auth\LoginService;
use Bfm\Core\Auth\LoginThrottle;
use Bfm\Core\Auth\Passkey\PasskeyStore;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\PasswordPolicy;
use Bfm\Core\Auth\RequireLogin;
use Bfm\Core\Auth\ResetRequests;
use Bfm\Core\Auth\SecurityNotices;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Db\Transaction;
use Bfm\Core\Deps;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Log\ActivityLog;
use Bfm\Core\Mail\MailConfig;
use Bfm\Core\Mail\Mailer;
use Bfm\Core\Mail\MailQueue;
use Bfm\Core\Notify\NotificationStore;
use Bfm\Core\Notify\NotifyKinds;
use Bfm\Core\People\InvitationService;
use Bfm\Core\People\PeopleRefused;
use Bfm\Core\People\PeopleService;
use Bfm\Core\People\PeopleStore;
use Bfm\Core\Permissions\PermissionEngine;
use Bfm\Core\Permissions\Permissions;
use Bfm\Core\Permissions\RoleService;
use Bfm\Core\Permissions\RoleStore;
use Bfm\Core\Permissions\ToolAccess;
use Bfm\Core\Permissions\UserAccessStore;
use Bfm\Core\Permissions\UserLinkStore;
use Bfm\Core\Projects\MembershipService;
use Bfm\Core\Template\Engine;

require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';
require_once $basePath . '/core/pages/people.php';
require_once $basePath . '/core/pages/account.php';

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
	$accountId  = null;

	try
		{
		$pdo->prepare('INSERT INTO accounts (name, slug, timezone, created_at) VALUES (:n, :s, :z, NOW())')
			->execute(['n' => 'The C8 School', 's' => 'selftest-' . bin2hex(random_bytes(4)), 'z' => 'America/Chicago']);
		$accountId = (int) $pdo->lastInsertId();
		$keys      = bfm_selftest_seed($pdo, $accountId);

		$tenant = new TenantContext();
		$tenant->bind($accountId);
		$sessions = new SessionStore($pdo, $tenant, AuthConfig::fromConfig([]));

		$mkUser = static function (string $login, string $name, bool $owner, ?int $siteRole, ?string $contact = null, bool $confirmed = false) use ($pdo, $accountId, $keys, $q): int
			{
			$pdo->prepare(
				'INSERT INTO users (account_id, login_name, display_name, password_hash, contact_email, contact_verified_at, limit_id, is_owner, is_active, created_at)'
				. ' VALUES (:a, :l, :d, :h, :c, ' . ($confirmed ? 'NOW()' : 'NULL') . ', :lim, :o, 1, NOW())'
			)->execute(['a' => $accountId, 'l' => $login, 'd' => $name, 'h' => PasswordHasher::hash('Owner-pass-c8-77'), 'c' => $contact, 'lim' => $keys['full'], 'o' => $owner ? 1 : 0]);
			$id = (int) $pdo->lastInsertId();

			if ($siteRole !== null)
				{
				$q('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())', ['a' => $accountId, 'u' => $id, 'r' => $siteRole]);
				}

			return $id;
			};

		$owner = $mkUser('owner@c8b.local', 'Olive Owner', true, null);
		$admin = $mkUser('admin@c8b.local', 'Adam Admin', false, $keys['admin']);
		$pat   = $mkUser('pat@c8b.local', 'Pat Parent', false, $keys['member']);
		$anna  = $mkUser('anna@c8b.local', 'Anna', false, $keys['basic'], 'anna.mail@example.com', true);
		$mel   = $mkUser('mel@c8b.local', 'Mel Member', false, $keys['member'], 'mel.mail@example.com', true);
		$q('INSERT INTO user_links (account_id, user_id, for_user_id, created_at) VALUES (:a, :p, :c, NOW())', ['a' => $accountId, 'p' => $pat, 'c' => $anna]);

		// Mail: saved to files, or switched off.
		$fileCfg = MailConfig::fromConfig(['app' => $cfg['app'] ?? [], 'mail' => ['transport' => 'file']]);
		$noneCfg = MailConfig::fromConfig(['app' => $cfg['app'] ?? [], 'mail' => ['transport' => 'none']]);
		$mailerFor = static function (MailConfig $mc, Container $c) use ($pdo, $tenant, $basePath, $logger, $appUrl): Mailer
			{
			return new Mailer($c->get(Engine::class), new MailQueue($pdo, $tenant, $mc->makeTransport($basePath . '/storage', $logger), $mc->builder(), $logger), $mc, $appUrl);
			};

		/** The People service a logged-in person's request would get, with the mail given. */
		$svc = static function (Container $c, MailConfig $mc) use ($pdo, $tenant, $logger, $mailerFor): PeopleService
			{
			$mailer = $mailerFor($mc, $c);

			return new PeopleService(
				$c->get(Permissions::class), $c->get(PeopleStore::class), $c->get(UserAccessStore::class), $c->get(RoleStore::class),
				$c->get(SessionStore::class), $c->get(PermissionEngine::class), $c->get(ActivityLog::class), $c->get(Transaction::class),
				new PasswordPolicy(), 'c8b.local',
				$c->get(RoleService::class), $c->get(MembershipService::class), $c->get(UserLinkStore::class), $c->get(CredentialStore::class),
				$c->get(EmailTokens::class), new ContactMail($c->get(EmailTokens::class), $mailer, $c->get(AuthConfig::class), $logger),
				$c->get(ResetRequests::class), $c->get(LoginThrottle::class), $c->get(PasskeyStore::class),
				new SecurityNotices($c->get(CredentialStore::class), $mailer, $logger, $c->get(NotifyKinds::class), new NotificationStore($pdo, $tenant), null, ''),
				new NotificationStore($pdo, $tenant), $c->get(NotifyKinds::class), $mailer, $c->get(AuthConfig::class), $logger,
				);
			};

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

		$lastLog = static fn (): int => (int) $one('SELECT COALESCE(MAX(id), 0) FROM activity_log WHERE account_id = :a', ['a' => $accountId]);
		$actions = static fn (int $after): array => array_column($q('SELECT action FROM activity_log WHERE account_id = :a AND id > :b ORDER BY id', ['a' => $accountId, 'b' => $after])->fetchAll(\PDO::FETCH_ASSOC), 'action');
		$req     = static function (string $method, string $path, array $route = [], array $query = [], array $post = [], array $server = []) use ($appUrl): Request
			{
			return (new Request($method, $path, $query, $post, ['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'c8-selftest'] + $server, [], $appUrl))->withRouteParams($route);
			};

		$O  = $as($owner);
		$A  = $as($admin);
		$P  = $as($pat);
		$M  = $as($mel);
		$pO = $svc($O, $fileCfg);
		$pA = $svc($A, $fileCfg);
		$pN = $svc($A, $noneCfg);
		$pP = $svc($P, $fileCfg);
		$pM = $svc($M, $fileCfg);

		// ============================================================== IN
		$check('IN a Member may not invite (403)', $throws(static fn () => $pM->invite('X', 'x@c8b.local', 'x@example.com'), Forbidden::class));
		$check('IN no address: refused', $throws(static fn () => $pA->invite('X', 'x@c8b.local', ''), PeopleRefused::class));

		$e = null;

		try
			{
			$pN->invite('X', 'x@c8b.local', 'x@example.com');
			}
		catch (PeopleRefused $ex)
			{
			$e = $ex;
			}

		$check('IN without mail: refused on the how box', $e !== null && isset($e->fields['how']));

		$before = $lastLog();
		$inv    = $pA->invite('Ben', 'ben@c8b.local', 'Ben.Mail@Example.com');
		$ben    = $inv['id'];
		$row    = $q('SELECT password_hash, invited_at, is_active, contact_email, contact_verified_at, must_change_password FROM users WHERE id = :u', ['u' => $ben])->fetch(\PDO::FETCH_ASSOC);
		$check('IN invited: no password, invited_at set, active, address stored unconfirmed',
			$row['password_hash'] === null && $row['invited_at'] !== null && (int) $row['is_active'] === 1
			&& $row['contact_email'] === 'ben.mail@example.com' && $row['contact_verified_at'] === null && (int) $row['must_change_password'] === 0, json_encode($row));
		$check('IN the mail went (file transport)', $inv['mail'] === PeopleService::MAIL_SENT, $inv['mail']);
		$tok = $q("SELECT id, address, TIMESTAMPDIFF(HOUR, NOW(), expires_at) AS h FROM email_tokens WHERE account_id = :a AND user_id = :u AND purpose = 'invite'", ['a' => $accountId, 'u' => $ben])->fetchAll(\PDO::FETCH_ASSOC);
		$check('IN one invite link, with the address, for 7 days', count($tok) === 1 && $tok[0]['address'] === 'ben.mail@example.com' && (int) $tok[0]['h'] >= 167 && (int) $tok[0]['h'] <= 168, json_encode($tok));
		$check('IN logged: user.created (how invite), user.invited', $actions($before) === ['user.created', 'user.invited'], implode(',', $actions($before)));

		$check('IN the login page: "not set up yet", and no failure counted', ($A->get(LoginService::class)->attempt('ben@c8b.local', 'Anything-at-all-9', 'browser', $req('POST', '/login'))->message ?? '') === LoginService::notJoinedMessage()
			&& (int) $one("SELECT COUNT(*) FROM login_attempts WHERE account_id = :a AND login_name = 'ben@c8b.local'", ['a' => $accountId]) === 0);

		$firstTok = (int) $tok[0]['id'];
		$check('IN Send again', $pA->resendInvite($ben) === PeopleService::MAIL_SENT);
		$tok2 = $q("SELECT id FROM email_tokens WHERE account_id = :a AND user_id = :u AND purpose = 'invite'", ['a' => $accountId, 'u' => $ben])->fetchAll(\PDO::FETCH_COLUMN);
		$check('IN Send again: the old link is gone, one new one', count($tok2) === 1 && (int) $tok2[0] !== $firstTok);
		$check('IN Send again for someone who has joined is refused', $throws(static fn () => $pA->resendInvite($mel), PeopleRefused::class));

		// ============================================================== JN
		$inviteSvc = $boot->get(InvitationService::class);
		$boot->get(TenantContext::class)->bind($accountId);
		$tokens = new EmailTokens($pdo, $tenant);
		$link   = $tokens->issue($ben, 'invite', 'ben.mail@example.com', 3600);   // the test's own copy of a link, made the same way

		$check('JN a wrong link is dead', $inviteSvc->check(str_repeat('A', 43)) === null);
		$check('JN the link is live and names the login', $inviteSvc->check($link) === ['name' => 'Ben', 'loginName' => 'ben@c8b.local']);
		$out = $inviteSvc->accept($link, 'short', 'short', $req('POST', '/invite/x'));
		$check('JN a password the rules refuse: errors, the link stays', !$out['dead'] && $out['errors'] !== [] && $out['login'] === null && $inviteSvc->check($link) !== null);
		$out = $inviteSvc->accept($link, 'Bens-own-pass-2026', 'Bens-own-pass-2027', $req('POST', '/invite/x'));
		$check('JN two different passwords: refused', $out['errors'] !== [] && $inviteSvc->check($link) !== null);

		$before = $lastLog();
		$out    = $inviteSvc->accept($link, 'Bens-own-pass-2026', 'Bens-own-pass-2026', $req('POST', '/invite/x'));
		$row    = $q('SELECT password_hash, invited_at, contact_verified_at, must_change_password FROM users WHERE id = :u', ['u' => $ben])->fetch(\PDO::FETCH_ASSOC);
		$check('JN joined: a login made', $out['login'] !== null && $out['login']->ok);
		$check('JN joined: password set, invitation over, address confirmed', password_verify('Bens-own-pass-2026', (string) $row['password_hash'])
			&& $row['invited_at'] === null && $row['contact_verified_at'] !== null && (int) $row['must_change_password'] === 0, json_encode(array_keys(array_filter($row))));
		$check('JN every invite link of theirs is gone', (int) $one("SELECT COUNT(*) FROM email_tokens WHERE account_id = :a AND user_id = :u AND purpose = 'invite'", ['a' => $accountId, 'u' => $ben]) === 0);
		$check('JN logged as them: user.joined', $actions($before) === ['user.joined']
			&& (int) $one("SELECT actor_user_id FROM activity_log WHERE account_id = :a AND action = 'user.joined'", ['a' => $accountId]) === $ben);
		$check('JN the used link is dead', $inviteSvc->check($link) === null && $inviteSvc->accept($link, 'Bens-own-pass-2026', 'Bens-own-pass-2026', $req('POST', '/invite/x'))['dead']);
		$check('JN they can log in now', $A->get(LoginService::class)->attempt('ben@c8b.local', 'Bens-own-pass-2026', 'browser', $req('POST', '/login'))->ok);

		// A link whose address was changed since: joins, address not confirmed.
		$cara  = $pA->invite('Cara', 'cara@c8b.local', 'cara.one@example.com')['id'];
		$link2 = $tokens->issue($cara, 'invite', 'cara.one@example.com', 3600);
		$q("UPDATE users SET contact_email = 'cara.two@example.com' WHERE id = :u", ['u' => $cara]);
		$out2 = $inviteSvc->accept($link2, 'Violet-river-stone-26', 'Violet-river-stone-26', $req('POST', '/invite/x'));
		$check('JN (setup) Cara joined', $out2['login'] !== null, json_encode($out2['errors']));
		$check('JN the address changed since the link: joined, the new address not confirmed',
			$one('SELECT contact_verified_at FROM users WHERE id = :u', ['u' => $cara]) === null && $one('SELECT invited_at FROM users WHERE id = :u', ['u' => $cara]) === null);

		$dee   = $pA->invite('Dee', 'dee@c8b.local', 'dee@example.com')['id'];
		$link3 = $tokens->issue($dee, 'invite', 'dee@example.com', 3600);
		$pA->switchOff($dee);
		$check('JN switched off: every link of theirs is dead', $inviteSvc->check($link3) === null);
		$pA->switchOn($dee);

		// ============================================================== MC
		$eve = $pA->add('Eve', 'eve@c8b.local', null, 'Starting-pass-c8-1', true);
		[$C]  = [$as($eve)];
		$me   = $C->get(SessionContext::class)->user();
		$check('MC the mark reaches the login', $me !== null && $me->mustChangePassword);
		$rl   = new RequireLogin($C->get(SessionContext::class));
		$next = static fn (Request $r): Response => Response::html('next');
		$r1   = $rl->process($req('GET', '/projects'), $next);
		$check('MC any page: 303 to the password page', $r1->status === 303 && str_contains((string) $r1->header('Location'), '/account/password?first=1'));
		$r2   = $rl->process($req('GET', '/notifications', [], [], [], ['HTTP_ACCEPT' => 'application/json']), $next);
		$check('MC a script request: 403 JSON', $r2->status === 403 && (json_decode($r2->body(), true)['error'] ?? '') === 'password_change_required');
		$check('MC the password page and the count go through', $rl->process($req('GET', '/account/password'), $next)->body() === 'next'
			&& $rl->process($req('POST', '/account/password'), $next)->body() === 'next' && $rl->process($req('GET', '/notifications/count'), $next)->body() === 'next');
		$check('MC someone without the mark goes through', (new RequireLogin($A->get(SessionContext::class)))->process($req('GET', '/projects'), $next)->body() === 'next');
		// E2 security review 6c (R-P9): "/" is outside RequireLogin's group, so home_show asks the mark itself.
		require_once dirname(__DIR__) . '/core/pages/home.php';
		$rh = home_show($req('GET', '/'), $C->get(\Bfm\Core\Deps::class));
		$check('MC the home page: 303 to the password page', $rh->status === 303 && str_contains((string) $rh->header('Location'), '/account/password?first=1'));
		$C->get(\Bfm\Core\Auth\AccountService::class)->changePassword('Starting-pass-c8-1', 'Quiet-harbor-2026', 'Quiet-harbor-2026', $req('POST', '/account/password'));
		$check('MC their own change clears the mark', (int) $one('SELECT must_change_password FROM users WHERE id = :u', ['u' => $eve]) === 0);

		// ============================================================== AP
		$tool = new MembershipService(new ToolAccess('c8-selftest'), $O->get(\Bfm\Core\Projects\MembershipStore::class), $O->get(\Bfm\Core\Projects\ProjectStore::class),
			new RoleStore($pdo, $tenant), new UserAccessStore($pdo, $tenant), $O->get(PermissionEngine::class), (new ActivityLog($pdo, $tenant, null))->withLabel('c8-selftest'), new Transaction($pdo), null);
		$school  = $tool->create('School', null, $owner);
		$english = $tool->create('English', $school, $owner);
		$projMember = $keys['contributor'];
		$check('AP the role shown chosen at the start is Contributor', $svc($O, $fileCfg)->addChoices()['member'] === $projMember);
		$check('AP the add form lists projects where the adder manages members', in_array($school, array_column($svc($O, $fileCfg)->addChoices()['projects'], 'id'), true));
		$fay = $pO->add('Fay', 'fay@c8b.local', null, 'Fays-start-pass-1', false, null, null, [$english => (int) $projMember]);
		$m   = $O->get(PermissionEngine::class)->membership($fay, $english);
		$check('AP added to the project with the role chosen', $m !== null && $m['row']['state'] === 'member' && $m['row']['roleId'] === $projMember);
		// E2 Part 5 (12-07): a project and its sub-project ticked together, parent listed first
		// (the add form lists parents first); was refused "No such active person on this site."
		$gil = $pO->add('Gil', 'gil@c8b.local', null, 'Gils-start-pass-1', false, null, null, [$school => (int) $projMember, $english => $keys['lead']]);
		$mS  = $O->get(PermissionEngine::class)->membership($gil, $school);
		$mE  = $O->get(PermissionEngine::class)->membership($gil, $english);
		$check('AP a project and its sub-project together: each with the role chosen', $mS !== null && $mS['row']['state'] === 'member'
			&& $mS['row']['roleId'] === $projMember && $mE !== null && $mE['row']['state'] === 'member' && $mE['row']['roleId'] === $keys['lead']
			&& !$mE['inherited'], json_encode([$mS['row'] ?? null, $mE['row'] ?? null, $mE['inherited'] ?? null]));
		$check('AP a project role that is not one refuses the whole add', $throws(static fn () => $pO->add('Gus', 'gus@c8b.local', null, 'Guss-start-pass-1', false, null, null, [$english => $keys['admin']]), PeopleRefused::class)
			&& (int) $one("SELECT COUNT(*) FROM users WHERE account_id = :a AND login_name = 'gus@c8b.local'", ['a' => $accountId]) === 0);

		// ============================================================== LI
		$all = $pA->list([]);
		$check('LI everyone, by name', $all['total'] >= 9 && $all['rows'][0]['name'] === 'Adam Admin', $all['rows'][0]['name'] ?? '');
		$check('LI filter: invited', array_column($pA->list(['state' => 'invited'])['rows'], 'name') === ['Dee']);
		$check('LI filter: a name piece', array_column($pA->list(['text' => 'ann'])['rows'], 'name') === ['Anna']);
		$check('LI filter: a LIKE wildcard is a plain character', $pA->list(['text' => '%'])['total'] === 0);
		$check('LI filter: site role', array_column($pA->list(['role' => $keys['basic']])['rows'], 'name') === ['Anna']);
		$check('LI the list says Owner and roles', ($all['rows'][array_search('Olive Owner', array_column($all['rows'], 'name'), true)]['owner'] ?? false) === true);
		$check('LI a Member may not see it (403)', $throws(static fn () => $pM->list([]), Forbidden::class));
		$pd = $pA->person($anna);
		$check('LI a person\'s page: state, roles, links, email choices', $pd['state'] === 'active' && $pd['siteRoles'] === ['Basic']
			&& array_column($pd['responsiblePeople'], 'name') === ['Pat Parent'] && $pd['email']['reachable'] === true && count($pd['email']['rows']) === count((new NotifyKinds())->all()), json_encode($pd['siteRoles']));
		$check('LI no such person', $throws(static fn () => $pA->person(999999999), PeopleRefused::class));

		// ============================================================== PW
		$s1 = $sessions->create($anna, 'browser', 'password', null, 'PW');
		$before = $lastLog();
		$ended  = $pA->setPassword($anna, 'Copper-kettle-2026', true);
		$row    = $q('SELECT password_hash, must_change_password FROM users WHERE id = :u', ['u' => $anna])->fetch(\PDO::FETCH_ASSOC);
		$check('PW People page: set, logins ended, the mark set', $ended >= 1 && password_verify('Copper-kettle-2026', (string) $row['password_hash']) && (int) $row['must_change_password'] === 1 && $sessions->find($s1->token) === null);
		$check('PW logged user.password_set, by page', $actions($before) === ['user.password_set']
			&& json_decode((string) $one("SELECT details FROM activity_log WHERE account_id = :a AND action = 'user.password_set' ORDER BY id DESC LIMIT 1", ['a' => $accountId]), true)['by'] === 'page');
		$check('PW the policy applies', $throws(static fn () => $pA->setPassword($anna, 'anna', false), PeopleRefused::class));
		$check('PW nobody sets their own here', $throws(static fn () => $pA->setPassword($admin, 'Adams-new-pass-2026', false), PeopleRefused::class));
		$check('PW an Admin may not for an Owner (403)', $throws(static fn () => $pA->setPassword($owner, 'Olives-new-pass-26', false), Forbidden::class));

		$check('PW the person responsible may (Q8 A)', $pP->setPassword($anna, 'Maple-lantern-2026', false) >= 0
			&& password_verify('Maple-lantern-2026', (string) $one('SELECT password_hash FROM users WHERE id = :u', ['u' => $anna])));
		$check('PW ...logged by parent', json_decode((string) $one("SELECT details FROM activity_log WHERE account_id = :a AND action = 'user.password_set' ORDER BY id DESC LIMIT 1", ['a' => $accountId]), true)['by'] === 'parent');
		// E2 6d finding 19: a link never lets the person responsible take over a login wider than their own.
		$q('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())', ['a' => $accountId, 'u' => $anna, 'r' => $keys['admin']]);
		$check('PW not for someone given a wider site role since (403, finding 19)',
			$throws(static fn () => $svc($as($pat), $fileCfg)->setPassword($anna, 'Wider-role-pass-19', false), Forbidden::class));
		$q('DELETE FROM user_site_roles WHERE account_id = :a AND user_id = :u AND role_id = :r', ['a' => $accountId, 'u' => $anna, 'r' => $keys['admin']]);
		$check('PW ...and may end their logins', $pP->endLogins($anna) >= 0);
		// E2 6d finding 13: a password set by an admin ends a waiting contact change and its link.
		$q("UPDATE users SET pending_contact_email = 'pw-thief@elsewhere.example' WHERE account_id = :a AND id = :u", ['a' => $accountId, 'u' => $anna]);
		$pwF13 = (new \Bfm\Core\Auth\EmailTokens($pdo, $tenant))->issue($anna, 'contact_confirm', 'pw-thief@elsewhere.example', 3600);
		$before = $lastLog();
		$pA->setPassword($anna, 'Willow-basket-2026', false);
		$check('PW a waiting contact change ends with its link, logged (finding 13)',
			$one('SELECT pending_contact_email FROM users WHERE id = :u', ['u' => $anna]) === null
			&& (new \Bfm\Core\Auth\EmailTokens($pdo, $tenant))->find($pwF13, 'contact_confirm') === null
			&& $actions($before) === ['user.password_set', 'contact.change_canceled']
			&& json_decode((string) $one("SELECT details FROM activity_log WHERE account_id = :a AND action = 'contact.change_canceled' ORDER BY id DESC LIMIT 1", ['a' => $accountId]), true)['by'] === 'user.password_set',
			json_encode($actions($before)));
		$before = $lastLog();
		$pA->setPassword($anna, 'Cedar-lantern-2026', false);
		$check('PW ...and nothing to cancel logs nothing more', $actions($before) === ['user.password_set']);
		$check('PW someone not responsible may not (403)', $throws(static fn () => $pP->setPassword($mel, 'Mels-pass-from-pat', false), Forbidden::class)
			&& $throws(static fn () => $pM->endLogins($anna), Forbidden::class));
		$check('PW the person responsible may do nothing else (403)', $throws(static fn () => $pP->switchOff($anna), Forbidden::class)
			&& $throws(static fn () => $pP->sendReset($anna), Forbidden::class));
		$PA = $as($pat, $anna);
		$check('PW not while acting for someone (403)', $throws(static fn () => $svc($PA, $fileCfg)->setPassword($anna, 'Annas-pass-acting', false), Forbidden::class));
		$check('PW helpTarget names the person and the way', $pP->helpTarget($anna) === ['id' => $anna, 'name' => 'Anna', 'login' => 'anna@c8b.local', 'how' => 'parent']);

		$s2 = $sessions->create($mel, 'browser', 'password', null, 'PW');
		$s3 = $sessions->create($mel, 'fixed', 'password', null, 'PW');
		$before = $lastLog();
		$check('PW End all logins: every one ended', $pA->endLogins($mel) >= 2 && $sessions->find($s2->token) === null && $sessions->find($s3->token) === null
			&& (int) $one('SELECT COUNT(*) FROM sessions WHERE user_id = :u', ['u' => $mel]) === 0);
		$check('PW ...logged', $actions($before) === ['user.logins_ended']);
		$check('PW nobody ends their own here', $throws(static fn () => $pA->endLogins($admin), PeopleRefused::class));

		// ============================================================== RS
		$before = $lastLog();
		$check('RS a reset link to a confirmed address', $pA->sendReset($mel) === PeopleService::MAIL_SENT);
		$check('RS ...one live reset link, counted toward the day, logged', (int) $one("SELECT COUNT(*) FROM email_tokens WHERE account_id = :a AND user_id = :u AND purpose = 'reset'", ['a' => $accountId, 'u' => $mel]) === 1
			&& (int) $one("SELECT COUNT(*) FROM reset_requests WHERE account_id = :a AND login_name = 'mel@c8b.local'", ['a' => $accountId]) === 1
			&& $actions($before) === ['user.reset_sent']);
		$check('RS no confirmed address: refused', $throws(static fn () => $pA->sendReset($eve), PeopleRefused::class));
		$check('RS mail off: refused', $throws(static fn () => $pN->sendReset($mel), PeopleRefused::class));

		// ============================================================== CT
		$before = $lastLog();
		$check('CT Mark it confirmed needs the tick', $throws(static fn () => $pA->setContact($eve, 'eve@example.com', 'confirmed', false), PeopleRefused::class));
		$check('CT Mark it confirmed', $pA->setContact($eve, 'Eve@Example.com', 'confirmed', true) === 'confirmed'
			&& $one('SELECT contact_email FROM users WHERE id = :u', ['u' => $eve]) === 'eve@example.com' && $one('SELECT contact_verified_at FROM users WHERE id = :u', ['u' => $eve]) !== null);
		$check('CT a confirmation link to a new address: the confirmed one waits', $pA->setContact($eve, 'eve.two@example.com', 'send') === PeopleService::MAIL_SENT
			&& $one('SELECT contact_email FROM users WHERE id = :u', ['u' => $eve]) === 'eve@example.com'
			&& $one('SELECT pending_contact_email FROM users WHERE id = :u', ['u' => $eve]) === 'eve.two@example.com');
		$undoCount  = static fn (): int => (int) $one("SELECT COUNT(*) FROM email_tokens WHERE account_id = :a AND user_id = :u AND purpose = 'contact_undo'", ['a' => $accountId, 'u' => $eve]);
		$adminMails = static fn (string $to): int => (int) $one("SELECT COUNT(*) FROM mail_queue WHERE account_id = :a AND kind = 'contact_changed_admin' AND to_address = :t", ['a' => $accountId, 't' => $to]);
		$undoBefore = $undoCount();
		$check('CT Mark a new one confirmed: the old confirmed address is told, with no Undo link (decision 13 A)', $pA->setContact($eve, 'eve.three@example.com', 'confirmed', true) === 'confirmed'
			&& $undoCount() === $undoBefore && $adminMails('eve@example.com') === 1
			&& $one('SELECT pending_contact_email FROM users WHERE id = :u', ['u' => $eve]) === null);
		$check('CT Remove: told without Undo', $pA->setContact($eve, null, 'remove') === 'removed' && $one('SELECT contact_email FROM users WHERE id = :u', ['u' => $eve]) === null
			&& $undoCount() === $undoBefore && $adminMails('eve.three@example.com') === 1);
		$check('CT Remove again: unchanged', $pA->setContact($eve, null, 'remove') === 'unchanged');
		$check('CT a link without mail: refused', $throws(static fn () => $pN->setContact($eve, 'eve@example.com', 'send'), PeopleRefused::class));
		$check('CT a bad address', $throws(static fn () => $pA->setContact($eve, 'not an address', 'confirmed', true), PeopleRefused::class));
		$check('CT nobody changes their own here', $throws(static fn () => $pA->setContact($admin, 'adam@example.com', 'confirmed', true), PeopleRefused::class));
		$check('CT every change logged as user.contact_set', array_unique($actions($before)) === ['user.contact_set'], implode(',', array_unique($actions($before))));

		// ============================================================== OW
		$check('OW an Admin may not (403)', $throws(static fn () => $pA->setOwner($mel, true, 'Owner-pass-c8-77'), Forbidden::class));
		$fails = (int) $one("SELECT COUNT(*) FROM login_attempts WHERE account_id = :a AND login_name = 'owner@c8b.local'", ['a' => $accountId]);
		$check('OW a wrong password: refused, counted toward the lockout', $throws(static fn () => $pO->setOwner($mel, true, 'wrong-password'), PeopleRefused::class)
			&& (int) $one("SELECT COUNT(*) FROM login_attempts WHERE account_id = :a AND login_name = 'owner@c8b.local'", ['a' => $accountId]) === $fails + 1);
		$check('OW an invited person cannot be made Owner', $throws(static fn () => $pO->setOwner($dee, true, 'Owner-pass-c8-77'), PeopleRefused::class));
		$before = $lastLog();
		$check('OW made', $pO->setOwner($mel, true, 'Owner-pass-c8-77') === true && (int) $one('SELECT is_owner FROM users WHERE id = :u', ['u' => $mel]) === 1);
		$check('OW ...logged owner.set', $actions($before) === ['owner.set']);
		$check('OW removed', $pO->setOwner($mel, false, 'Owner-pass-c8-77') === true && (int) $one('SELECT is_owner FROM users WHERE id = :u', ['u' => $mel]) === 0);
		$check('OW the last active Owner stays', $throws(static fn () => $pO->setOwner($owner, false, 'Owner-pass-c8-77'), PeopleRefused::class));

		// ============================================================== LK
		$check('LK add: Pat responsible for Fay', $pA->addLink($pat, $fay) === true && (new UserLinkStore($pdo, $tenant))->exists($pat, $fay));
		$check('LK nobody for an Owner', $throws(static fn () => $pA->addLink($pat, $owner), PeopleRefused::class));
		$check('LK nobody for themselves', $throws(static fn () => $pA->addLink($fay, $fay), PeopleRefused::class));
		$check('LK copies on', $pA->setCopies($pat, $fay, true) === true && (new NotificationStore($pdo, $tenant))->copies($pat)[$fay] === true);
		$check('LK copies on again: nothing', $pA->setCopies($pat, $fay, true) === false);
		$check('LK copies on a link that is not there', $throws(static fn () => $pA->setCopies($mel, $fay, true), PeopleRefused::class));
		$check('LK remove', $pA->removeLink($pat, $fay) === true && !(new UserLinkStore($pdo, $tenant))->exists($pat, $fay));
		$check('LK a Member may not (403)', $throws(static fn () => $pM->addLink($mel, $fay), Forbidden::class));

		// ============================================================== PK
		$q("INSERT INTO passkeys (account_id, user_id, credential_id, public_key, algorithm, sign_count, label, created_at) VALUES (:a, :u, :c, 'x', -7, 0, 'Phone', NOW())",
			['a' => $accountId, 'u' => $mel, 'c' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')]);
		$pk = (int) $pdo->lastInsertId();
		$pkS = $sessions->create($mel, 'browser', 'passkey', null, 'PK', $pk);
		$pwS = $sessions->create($mel, 'browser', 'password', null, 'PK');
		$before = $lastLog();
		$check('PK removed', $pA->removePasskey($mel, $pk) === true && (int) $one('SELECT COUNT(*) FROM passkeys WHERE id = :i', ['i' => $pk]) === 0);
		$check('PK ...its logins ended, a password login kept (finding 16)', $sessions->find($pkS->token) === null && $sessions->find($pwS->token) !== null);
		$check('PK ...logged passkey.removed', $actions($before) === ['passkey.removed']);
		$check('PK gone: false', $pA->removePasskey($mel, $pk) === false);

		// ============================================================== PG
		$DA = $A->get(Deps::class);
		$b  = people_index($req('GET', '/admin/people'), $DA);
		$check('PG the list renders, People tab current', $b->status === 200 && preg_match('~aria-current=page>(?:<svg class="bi"[^>]*><use[^>]*></use></svg>)?People~', $b->body()) === 1 && str_contains($b->body(), '/admin/people/' . $anna));
		$b = people_new_form($req('GET', '/admin/people/new'), $DA);
		$check('PG the add form renders, both ways', $b->status === 200 && str_contains($b->body(), 'name="how" value="invite"') && str_contains($b->body(), 'name="how" value="typed"'));
		$b = person_show($req('GET', '/admin/people/' . $anna, ['id' => (string) $anna], ['done' => 'password']), $DA);
		$check('PG a person renders, with the notice', $b->status === 200 && str_contains($b->body(), 'Password set.') && str_contains($b->body(), 'Responsible for Anna'));
		$b = person_password_form($req('GET', '/admin/people/' . $anna . '/password', ['id' => (string) $anna]), $DA);
		$check('PG Set a password renders', $b->status === 200 && str_contains($b->body(), 'name="new_password"'));
		$b = person_contact_form($req('GET', '/admin/people/' . $anna . '/contact', ['id' => (string) $anna]), $DA);
		$check('PG the contact form renders', $b->status === 200 && str_contains($b->body(), 'name="vouched"'));
		$check('PG the Owner form: an Admin gets 403', $throws(static fn () => person_owner_form($req('GET', '/admin/people/' . $anna . '/owner', ['id' => (string) $anna]), $DA), Forbidden::class));
		$b = person_owner_form($req('GET', '/admin/people/' . $anna . '/owner', ['id' => (string) $anna]), $O->get(Deps::class));
		$check('PG the Owner form renders for an Owner', $b->status === 200 && str_contains($b->body(), 'name="current_password"'));
		$b = people_create($req('POST', '/admin/people/new', [], [], ['display_name' => '', 'login_name' => 'x', 'how' => 'typed', 'password' => '']), $DA);
		$check('PG a refused add: 422 with the reasons', $b->status === 422 && str_contains($b->body(), 'field-error'));
		$check('PG no such person: 404', $throws(static fn () => person_show($req('GET', '/admin/people/999999999', ['id' => '999999999']), $DA), \Bfm\Core\Http\NotFound::class));
		$PD = $P->get(Deps::class);
		$b  = account_acting_for($req('GET', '/account/acting-for'), $PD);
		$check('PG acting-for shows the two buttons', $b->status === 200 && str_contains($b->body(), '/account/acting-for/' . $anna . '/password')
			&& str_contains($b->body(), '/account/acting-for/' . $anna . '/end-logins'));
		$b = child_password_form($req('GET', '/account/acting-for/' . $anna . '/password', ['user' => (string) $anna]), $PD);
		$check('PG the person responsible: Set a password renders', $b->status === 200 && str_contains($b->body(), 'Set a password for Anna'));
		$check('PG ...for someone not theirs: 403', $throws(static fn () => child_password_form($req('GET', '/account/acting-for/' . $mel . '/password', ['user' => (string) $mel]), $PD), Forbidden::class));
		// E1 decisions item 2 A (Danny 12-07): someone made invited with no link ever made (as the
		// ProjectPier import makes people) is told apart from someone whose link ran out.
		$pdo->prepare('INSERT INTO users (account_id, login_name, display_name, password_hash, invited_at, limit_id, is_owner, is_active, created_at)'
			. ' VALUES (:a, :l, :d, NULL, NOW(), :lim, 0, 1, NOW())')->execute(['a' => $accountId, 'l' => 'ivy@c8b.local', 'd' => 'Ivy Imported', 'lim' => $keys['full']]);
		$ivy = (int) $pdo->lastInsertId();
		$b   = person_show($req('GET', '/admin/people/' . $ivy, ['id' => (string) $ivy]), $DA);
		$check('PG invited, no link ever made: "No invitation sent yet.", Send again offered', $b->status === 200 && str_contains($b->body(), 'No invitation sent yet.')
			&& !str_contains($b->body(), 'has run out') && str_contains($b->body(), '/admin/people/' . $ivy . '/invite-again'));
		$ida = $pA->invite('Ida', 'ida@c8b.local', 'ida@example.com')['id'];
		$b   = person_show($req('GET', '/admin/people/' . $ida, ['id' => (string) $ida]), $DA);
		$check('PG invited with a live link: "works until"', $b->status === 200 && str_contains($b->body(), 'Their invitation link works until'));
		$q("UPDATE email_tokens SET expires_at = NOW() - INTERVAL 1 DAY WHERE account_id = :a AND user_id = :u AND purpose = 'invite'", ['a' => $accountId, 'u' => $ida]);
		$b = person_show($req('GET', '/admin/people/' . $ida, ['id' => (string) $ida]), $DA);
		$check('PG ...its link run out: "has run out"', $b->status === 200 && str_contains($b->body(), 'Their invitation link has run out.') && !str_contains($b->body(), 'No invitation sent yet.'));
		$q("DELETE FROM email_tokens WHERE account_id = :a AND user_id = :u AND purpose = 'invite'", ['a' => $accountId, 'u' => $ida]);
		$b = person_show($req('GET', '/admin/people/' . $ida, ['id' => (string) $ida]), $DA);
		$check('PG ...and after the clean-up job removes the dead link: still "has run out" (the log remembers)', $b->status === 200 && str_contains($b->body(), 'has run out'));

		$b = invite_form($req('GET', '/invite/' . str_repeat('B', 43), ['token' => str_repeat('B', 43)]), $DA);
		$check('PG a dead invitation link: the one plain answer', $b->status === 200 && str_contains($b->body(), InvitationService::deadMessage()) && !str_contains($b->body(), 'name="new_password"'));
		}
	catch (\Throwable $e)
		{
		$check('c8-people-2 ran to the end', false, get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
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
			$check('AC every action this test wrote is in the action list', array_diff($written, array_keys($declared)) === [], implode(',', array_diff($written, array_keys($declared))));

			bfm_selftest_purge($pdo, $accountId);
			$pdo->prepare('DELETE FROM accounts WHERE id = :a')->execute(['a' => $accountId]);
			}

		foreach (array_diff(is_dir($mailDir) ? (glob($mailDir . '/*.eml') ?: []) : [], $mailBefore) as $f)
			{
			@unlink($f);
			}
		}
	})();
