<?php
declare(strict_types=1);

/**
 * B1 login/session self-test, against the real database.
 *
 * Works in a throwaway account (and user) that it creates at the start and
 * removes at the end, even on failure. Real accounts are never touched.
 * Expiry is tested by moving times in the database, never by sleeping, and
 * every "now" comes from the database (one-clock rule).
 *
 * Sections so far:
 *   AuthConfig       defaults, bad values refused
 *   SessionContext   state rules
 *   SessionStore     create / find / touch / end / purge, all three lengths,
 *                    disabled user, other account cannot see the login
 *   Middleware       (step 4) the real global list through a real Kernel,
 *                    one container per request: logged-in requests, the
 *                    last-seen update and cookie re-send per length, expired
 *                    cookie cleared, a page's own session cookie not
 *                    overwritten, CSRF with the session secret, RequireLogin,
 *                    the guest cookie issued only when a form asks for it
 *   Login            (step 5) the real /login and /logout routes, pages and
 *                    templates: messages, what is and is not recorded,
 *                    cookies, return path, lengths, hash upgrade, disabled
 *                    user, lockout and its end, layout logged in and out
 *   Account          (step 6) the real /account routes: logins list, end
 *                    one / all others / this one, another user's login
 *                    untouchable, password change (every refusal, the
 *                    shared lockout, success: others ended, this login
 *                    renewed with its hard limit kept), contact address
 *                    (B2 step 8: password needed, pending change, JSON
 *                    answers, confirm and undo pages, remove),
 *                    locked-out users (403 for non-admins, list, unlock),
 *                    bin/set-password.php run as a real process
 * The same flow through Apache with real cookies (step 8) is
 * devstatus/scripts/b1-live-check.php, run as a status-page script task.
 *
 * The logged-out side of the middleware (no account needed) is in
 * bin/http-selftest.php.
 *
 * Run:
 *   php -d opcache.enable_cli=0 bin\auth-selftest.php
 * or as a "bin" task on the dev status page. Exit 0 all pass, 1 any fail.
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("auth-selftest is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Auth\AuthCookies;
use Bfm\Core\Auth\CurrentUser;
use Bfm\Core\Auth\LoginThrottle;
use Bfm\Core\Auth\PasswordHasher;
use Bfm\Core\Auth\RequireLogin;
use Bfm\Core\Auth\SessionContext;
use Bfm\Core\Auth\SessionRecord;
use Bfm\Core\Auth\SessionStore;
use Bfm\Core\Auth\UserAgentLabel;
use Bfm\Core\Container;
use Bfm\Core\Db\TenantContext;
use Bfm\Core\Deps;
use Bfm\Core\Http\AllowedOrigins;
use Bfm\Core\Http\HttpException;
use Bfm\Core\Http\Kernel;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Http\Router;
use Bfm\Core\Error\Logger;
use Bfm\Core\Mail\MailConfig;
use Bfm\Core\Mail\MailQueue;
use Bfm\Core\Mail\MimeMessage;
use Bfm\Core\Mail\Transport;

date_default_timezone_set('UTC');

// Cookie names carry app.install_id (B2, P-7), as index.php sets them.
AuthCookies::configure(bfm_config());

/**
 * Test pages are handed only Deps, like real pages. The form-secret page
 * stands in for step 5's @csrf directive, which will reach SessionContext
 * through the engine; until then it reaches it through here.
 */
final class AuthSelftestPages
	{
	public static ?SessionContext $ctx = null;
	}

/**
 * B2 step 8: the contact pages send mail. The test's containers use this
 * instead of config.php's transport, so nothing leaves the machine; the
 * rendered mail is still stored in mail_queue, where the test reads links.
 */
final class AuthSelftestTransport implements Transport
	{
	public function send(MimeMessage $message): string
		{
		return 'smtp';
		}
	}

function bfm_authtest_who(Request $request, Deps $deps): Response
	{
	$u = $deps->user();
	return Response::text($u === null ? 'guest' : 'user:' . $u->id);
	}

function bfm_authtest_form(Request $request, Deps $deps): Response
	{
	return Response::text('secret:' . AuthSelftestPages::$ctx?->formSecret());
	}

/** Stands in for login / password change: the page sets the session cookie itself. */
function bfm_authtest_rotate(Request $request, Deps $deps): Response
	{
	return Response::text('rotated')->withCookie(
		AuthCookies::sessionName(true),
		'rotated-token',
		AuthCookies::options(true),
	);
	}

$fail = [];
$ok   = 0;

$check = static function (string $name, bool $cond) use (&$fail, &$ok): void
	{
	$cond ? $ok++ : $fail[] = $name;
	};

$throws = static function (callable $fn): bool
	{
	try
		{
		$fn();
		return false;
		}
	catch (\RuntimeException | \LogicException)
		{
		return true;
		}
	};

// ===========================================================================
// AuthConfig
// ===========================================================================
$d = AuthConfig::fromConfig([]);
$check('config: defaults', $d->browserIdleHours === 8 && $d->fixedDays === 7 && $d->idleDays === 7
	&& $d->allowIndefinite === true && $d->lockoutAttempts === 5
	&& $d->lockoutWindowMin === 15 && $d->lockoutMinutes === 15);
$check('config: override kept', AuthConfig::fromConfig(['auth' => ['fixed_days' => 30]])->fixedDays === 30);
$check('config: zero refused', $throws(static fn () => AuthConfig::fromConfig(['auth' => ['idle_days' => 0]])));
$check('config: string refused', $throws(static fn () => AuthConfig::fromConfig(['auth' => ['idle_days' => '7']])));
$check('config: too large refused', $throws(static fn () => AuthConfig::fromConfig(['auth' => ['fixed_days' => 99999]])));
$check('config: non-bool allow_indefinite refused',
	$throws(static fn () => AuthConfig::fromConfig(['auth' => ['allow_indefinite' => 'no']])));
$check('config: auth not array refused', $throws(static fn () => AuthConfig::fromConfig(['auth' => 5])));

// ===========================================================================
// The common-passwords list (E2 Part 3: SecLists' 10,000 commonest of 8 or more)
// ===========================================================================
$listPath = $basePath . '/core/Auth/common-passwords.txt';
$listText = (string) @file_get_contents($listPath);
$listWords = array_values(array_filter(array_map('trim', preg_split('/\R/', $listText) ?: []),
	static fn (string $l): bool => $l !== '' && $l[0] !== '#'));
$check('common list: 10,000 passwords', count($listWords) === 10000, (string) count($listWords));
$check('common list: each lowercase, plain ASCII, 8 to 200 characters',
	$listWords === array_values(array_filter($listWords, static fn (string $w): bool => $w === strtolower($w)
		&& preg_match('/\A[\x20-\x7E]{8,200}\z/', $w) === 1)));
$check('common list: no password twice', count(array_unique($listWords)) === count($listWords));
$check('common list: the header names SecLists and its MIT licence',
	str_contains($listText, 'danielmiessler/SecLists') && str_contains($listText, 'MIT License'));
$policy = new \Bfm\Core\Auth\PasswordPolicy();
$commonWords = 'This password appears on lists of commonly used passwords';
$isRefusedCommon = static fn (string $pw): bool => array_filter($policy->validate($pw),
	static fn (string $p): bool => str_starts_with($p, $commonWords)) !== [];
foreach (['baseball', 'TrustNo1', 'qwertyuiop', '19041994'] as $pw)
	{
	$check('common list: "' . $pw . '" refused as common', $isRefusedCommon($pw));
	}
$check('common list: an uncommon long phrase is accepted', $policy->validate('violet-lantern-orbit-57') === []);

// E2 security review, finding 6 (Danny's A, 12-08): on a server without Argon2id, bcrypt reads only the first 72 bytes and
// stops at a NUL, so a new password over 72 bytes or holding a NUL is refused there with its own message.
$bcrypt  = new \Bfm\Core\Auth\PasswordPolicy(bcryptOnly: true);
$argon   = new \Bfm\Core\Auth\PasswordPolicy(bcryptOnly: false);
$long72  = 'violet-lantern-orbit-57-' . str_repeat('q7Zx', 12);
$byteMsg = 'This server can use only the first 72 bytes of a password';
$check('bcrypt limit: the limit is 72 bytes', \Bfm\Core\Auth\PasswordPolicy::BCRYPT_BYTES === 72 && strlen($long72) === 72);
$check('bcrypt limit: 72 bytes accepted where bcrypt is the fallback', $bcrypt->validate($long72) === []);
$p73 = $bcrypt->validate($long72 . 'k');
$check('bcrypt limit: 73 bytes refused with its own message, naming the bytes',
	count($p73) === 1 && str_starts_with($p73[0], $byteMsg) && str_contains($p73[0], 'This one is 73 bytes.'), implode(' | ', $p73));
$accents = str_repeat('é', 37) . 'q';
$pAcc = $bcrypt->validate($accents);
$check('bcrypt limit: counted in bytes, not characters (38 characters, 75 bytes refused)',
	mb_strlen($accents) === 38 && count($pAcc) === 1 && str_contains($pAcc[0], 'This one is 75 bytes.'), implode(' | ', $pAcc));
$check('bcrypt limit: none with Argon2id (73 bytes and 150 characters accepted)',
	$argon->validate($long72 . 'k') === [] && $argon->validate($long72 . $long72 . 'violet') === []);
$pNul = $bcrypt->validate("violet\0lantern-orbit");
$check('bcrypt limit: a NUL refused where bcrypt is the fallback', count($pNul) === 1 && str_contains($pNul[0], 'NUL'), implode(' | ', $pNul));
$check('bcrypt limit: a NUL accepted with Argon2id', $argon->validate("violet\0lantern-orbit") === []);
$check('bcrypt limit: over 200 characters still says "Keep it under 200 characters." first',
	$bcrypt->validate(str_repeat('q7Zx', 51)) === ['Keep it under 200 characters.']);
$check('bcrypt limit: the default policy follows PasswordHasher (' . (\defined('PASSWORD_ARGON2ID') ? 'Argon2id' : 'bcrypt') . ' here)',
	(new \Bfm\Core\Auth\PasswordPolicy())->bcryptLimit() === (\Bfm\Core\Auth\PasswordHasher::algorithm() === PASSWORD_BCRYPT));

// ===========================================================================
// SessionContext
// ===========================================================================
$rec  = new SessionRecord(1, 10, 'browser', 'password', str_repeat('a', 64), null, false);
$usr  = new CurrentUser(10, 'x@y.local', 'X', false, null);
$usr2 = new CurrentUser(11, 'z@y.local', 'Z', false, null);

$ctx = new SessionContext();
$check('context: user() before resolve throws', $throws(static fn () => $ctx->user()));
$check('context: csrf null before anything', $ctx->csrfSecret() === null);

$ctx = new SessionContext();
$ctx->bind($rec, $usr);
$check('context: logged in', $ctx->isLoggedIn() && $ctx->user()?->id === 10);
$check('context: csrf is the session secret', $ctx->csrfSecret() === str_repeat('a', 64));
$check('context: bind twice throws', $throws(static fn () => $ctx->bind($rec, $usr)));
$check('context: guest csrf refused when logged in', $throws(static fn () => $ctx->bindGuestCsrf(str_repeat('b', 64))));

$ctx = new SessionContext();
$check('context: mismatched user refused', $throws(static fn () => $ctx->bind($rec, $usr2)));

$ctx = new SessionContext();
$ctx->bindGuest();
$check('context: guest not logged in', !$ctx->isLoggedIn() && $ctx->user() === null);
$ctx->bindGuestCsrf(str_repeat('c', 64));
$check('context: guest csrf used', $ctx->csrfSecret() === str_repeat('c', 64));
$check('context: guest csrf twice throws', $throws(static fn () => $ctx->bindGuestCsrf(str_repeat('d', 64))));
$ctx = new SessionContext();
$ctx->bindGuest();
$check('context: guest csrf bad format refused', $throws(static fn () => $ctx->bindGuestCsrf('short')));

// ===========================================================================
// SessionStore, against the real database
// ===========================================================================
$config = bfm_config();

$container = new Container();
((require $basePath . '/core/services.php')($config))($container);

$check('services: SessionStore registered', $container->has(SessionStore::class));
$check('services: SessionContext registered', $container->has(SessionContext::class));

try
	{
	$pdo = $container->get(\PDO::class);
	}
catch (\Throwable $e)
	{
	echo "auth-selftest: database unavailable, cannot run the store checks.\n";
	echo "auth-selftest: {$ok} passed, " . count($fail) . " failed\n";
	foreach ($fail as $f)
		{
		echo "  FAIL: {$f}\n";
		}
	exit(1);
	}

$slug      = 'selftest-' . bin2hex(random_bytes(4));
$accountId = 0;
$userId    = 0;

try
	{
	// --- throwaway account and user ----------------------------------------
	$pdo->prepare('INSERT INTO accounts (name, slug, created_at) VALUES (:n, :s, NOW())')
		->execute(['n' => 'auth-selftest', 's' => $slug]);
	$accountId = (int) $pdo->lastInsertId();

	// B3: the account's starting roles and Limits; every user needs a Limit.
	require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';
	$roleIds = bfm_selftest_seed($pdo, $accountId);

	$pdo->prepare(
		'INSERT INTO users (account_id, login_name, display_name, limit_id, created_at)'
		. ' VALUES (:a, :l, :d, :lim, NOW())'
	)->execute(['a' => $accountId, 'l' => 'tester@selftest.local', 'd' => 'Tester', 'lim' => $roleIds['full']]);
	$userId = (int) $pdo->lastInsertId();

	// This process's tenant is the throwaway account. A fresh TenantContext
	// rather than the container's, so nothing else in the process is affected.
	$tenant = new TenantContext();
	$tenant->bind($accountId);

	$auth  = AuthConfig::fromConfig([]);   // known defaults, whatever config.php says
	$store = new SessionStore($pdo, $tenant, $auth);

	$q = static function (string $sql, array $p = []) use ($pdo): \PDOStatement
		{
		$s = $pdo->prepare($sql);
		$s->execute($p);
		return $s;
		};

	$rowCount = static fn (int $id): int
		=> (int) $q('SELECT COUNT(*) FROM sessions WHERE id = :id', ['id' => $id])->fetchColumn();

	// --- browser -----------------------------------------------------------
	$new = $store->create($userId, 'browser', 'password', '203.0.113.9', 'TestAgent/1.0');
	$check('create: token is 64 hex', (bool) preg_match('/\A[0-9a-f]{64}\z/', $new->token));
	$check('create: csrf is 64 hex, differs from token',
		(bool) preg_match('/\A[0-9a-f]{64}\z/', $new->record->csrfSecret) && $new->record->csrfSecret !== $new->token);
	$check('create: browser cookie has no expiry', $new->record->cookieExpires === null);

	$stored = $q('SELECT * FROM sessions WHERE id = :id', ['id' => $new->record->id])->fetch();
	$check('create: row stores SHA-256, not the token',
		$stored['token_hash'] === hash('sha256', $new->token) && $stored['token_hash'] !== $new->token);
	$check('create: row in the right account', (int) $stored['account_id'] === $accountId);
	$check('create: browser has a hard limit 7 days after start (finding 15)',
		(int) $q('SELECT TIMESTAMPDIFF(HOUR, created_at, expires_at) FROM sessions WHERE id = :id', ['id' => $new->record->id])->fetchColumn() === 7 * 24);
	$check('create: ip and agent kept', $stored['ip_address'] === '203.0.113.9' && $stored['user_agent'] === 'TestAgent/1.0');

	$found = $store->find($new->token);
	$check('find: valid login found', $found !== null && $found[0]->id === $new->record->id);
	$check('find: user filled', $found !== null && $found[1]->id === $userId
		&& $found[1]->loginName === 'tester@selftest.local' && $found[1]->displayName === 'Tester');
	$check('find: csrf matches', $found !== null && $found[0]->csrfSecret === $new->record->csrfSecret);
	$check('find: fresh login not due a touch', $found !== null && $found[0]->touchDue === false);

	$check('find: malformed token -> null, no query', $store->find('not-a-token') === null);
	$check('find: uppercase hex refused', $store->find(strtoupper($new->token)) === null);
	$check('find: unknown token -> null', $store->find(bin2hex(random_bytes(32))) === null);

	// Touch rule: 6 minutes idle -> due; after touch -> not due.
	$q('UPDATE sessions SET last_seen_at = DATE_SUB(NOW(), INTERVAL 6 MINUTE) WHERE id = :id', ['id' => $new->record->id]);
	$found = $store->find($new->token);
	$check('touch: due after 6 minutes', $found !== null && $found[0]->touchDue === true);
	$store->touch($new->record->id);
	$found = $store->find($new->token);
	$check('touch: not due after touch', $found !== null && $found[0]->touchDue === false);

	// Browser idle limit: 8 h - 1 min valid, 8 h + 1 min ended and deleted.
	$q('UPDATE sessions SET last_seen_at = DATE_SUB(NOW(), INTERVAL 479 MINUTE) WHERE id = :id', ['id' => $new->record->id]);
	$check('browser: 7h59m idle still valid', $store->find($new->token) !== null);
	$q('UPDATE sessions SET last_seen_at = DATE_SUB(NOW(), INTERVAL 481 MINUTE) WHERE id = :id', ['id' => $new->record->id]);
	$check('browser: 8h01m idle ended', $store->find($new->token) === null);
	$check('browser: ended row deleted', $rowCount($new->record->id) === 0);
	// E2 6d finding 15: used every few hours, it still ends at the hard limit.
	$bx = $store->create($userId, 'browser', 'password', null, null);
	$q('UPDATE sessions SET created_at = DATE_SUB(NOW(), INTERVAL 7 DAY), expires_at = DATE_SUB(NOW(), INTERVAL 1 SECOND), last_seen_at = NOW() WHERE id = :id', ['id' => $bx->record->id]);
	$check('browser: in use but past its 7 days, ended (finding 15)', $store->find($bx->token) === null && $rowCount($bx->record->id) === 0);
	$bx = $store->create($userId, 'browser', 'password', null, null);
	$check('browser: a row from before 6d (no hard limit) still works until idle',
		$q('UPDATE sessions SET expires_at = NULL WHERE id = :id', ['id' => $bx->record->id])->rowCount() === 1 && $store->find($bx->token) !== null
		&& $store->find($bx->token)[0]->cookieExpires === null);
	$q('DELETE FROM sessions WHERE id = :id', ['id' => $bx->record->id]);

	// --- fixed -------------------------------------------------------------
	$fx = $store->create($userId, 'fixed', 'password', null, null);
	$dbExp = (int) $q('SELECT UNIX_TIMESTAMP(expires_at) FROM sessions WHERE id = :id', ['id' => $fx->record->id])->fetchColumn();
	$dbDays = (int) $q('SELECT TIMESTAMPDIFF(HOUR, created_at, expires_at) FROM sessions WHERE id = :id', ['id' => $fx->record->id])->fetchColumn();
	$check('fixed: hard limit 7 days after start', $dbDays === 7 * 24);
	$check('fixed: cookie expiry equals the hard limit', $fx->record->cookieExpires === $dbExp);
	// Long idle does not end a fixed login ...
	$q('UPDATE sessions SET last_seen_at = DATE_SUB(NOW(), INTERVAL 6 DAY) WHERE id = :id', ['id' => $fx->record->id]);
	$f = $store->find($fx->token);
	$check('fixed: 6 days idle still valid', $f !== null);
	$check('fixed: found cookie expiry equals the hard limit', $f !== null && $f[0]->cookieExpires === $dbExp);
	// ... reaching the hard limit does.
	$q('UPDATE sessions SET expires_at = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE id = :id', ['id' => $fx->record->id]);
	$check('fixed: past hard limit ended', $store->find($fx->token) === null);
	$check('fixed: ended row deleted', $rowCount($fx->record->id) === 0);

	// --- idle ("indefinitely") ----------------------------------------------
	$id = $store->create($userId, 'idle', 'passkey', null, null);
	$check('idle: no hard limit stored',
		$q('SELECT expires_at FROM sessions WHERE id = :id', ['id' => $id->record->id])->fetchColumn() === null);
	$nowUnix = (int) $q('SELECT UNIX_TIMESTAMP()')->fetchColumn();
	$check('idle: cookie expiry about now + 7 days',
		$id->record->cookieExpires !== null && abs($id->record->cookieExpires - ($nowUnix + 7 * 86400)) <= 5);
	$q('UPDATE sessions SET last_seen_at = DATE_SUB(NOW(), INTERVAL 6 DAY) WHERE id = :id', ['id' => $id->record->id]);
	$f = $store->find($id->token);
	$check('idle: 6 days idle still valid', $f !== null && $f[0]->loginMethod === 'passkey');
	$q('UPDATE sessions SET last_seen_at = DATE_SUB(DATE_SUB(NOW(), INTERVAL 7 DAY), INTERVAL 1 MINUTE) WHERE id = :id',
		['id' => $id->record->id]);
	$check('idle: 7 days + 1 min idle ended', $store->find($id->token) === null);
	$check('idle: ended row deleted', $rowCount($id->record->id) === 0);

	$noIndef = new SessionStore($pdo, $tenant, AuthConfig::fromConfig(['auth' => ['allow_indefinite' => false]]));
	$check('idle: refused when switched off', $throws(static fn () => $noIndef->create($userId, 'idle', 'password', null, null)));
	$check('create: unknown kind refused', $throws(static fn () => $store->create($userId, 'forever', 'password', null, null)));
	$check('create: unknown method refused', $throws(static fn () => $store->create($userId, 'browser', 'magic', null, null)));

	// --- input cleaning -----------------------------------------------------
	$long = "Bad\xC3\x28Agent\x01" . str_repeat('x', 400);
	$cl = $store->create($userId, 'browser', 'password', 'not-an-ip', $long);
	$row = $q('SELECT ip_address, user_agent FROM sessions WHERE id = :id', ['id' => $cl->record->id])->fetch();
	$check('clean: bad IP stored as NULL', $row['ip_address'] === null);
	$check('clean: agent valid UTF-8, no control chars, <= 255 chars',
		mb_check_encoding((string) $row['user_agent'], 'UTF-8')
		&& !preg_match('/[\x00-\x1F]/', (string) $row['user_agent'])
		&& mb_strlen((string) $row['user_agent']) <= 255);

	// --- disabled user -------------------------------------------------------
	$q('UPDATE users SET is_active = 0 WHERE id = :id', ['id' => $userId]);
	$check('disabled user: login refused', $store->find($cl->token) === null);
	$check('disabled user: row deleted', $rowCount($cl->record->id) === 0);
	$q('UPDATE users SET is_active = 1 WHERE id = :id', ['id' => $userId]);

	// --- another account cannot see this login -------------------------------
	$other = $store->create($userId, 'browser', 'password', null, null);
	$otherTenant = new TenantContext();
	$otherTenant->bind($accountId + 1000000);   // an account id that does not exist
	$foreign = new SessionStore($pdo, $otherTenant, $auth);
	$check('tenant: other account finds nothing', $foreign->find($other->token) === null);
	$foreign->end($other->record->id);
	$check('tenant: other account cannot end it', $rowCount($other->record->id) === 1);

	// --- end -------------------------------------------------------------------
	$store->end($other->record->id);
	$check('end: row deleted', $rowCount($other->record->id) === 0);

	// --- purgeExpired ----------------------------------------------------------
	$keep = $store->create($userId, 'browser', 'password', null, null);
	$e1 = $store->create($userId, 'browser', 'password', null, null);
	$e2 = $store->create($userId, 'fixed', 'password', null, null);
	$e3 = $store->create($userId, 'idle', 'password', null, null);
	$q('UPDATE sessions SET last_seen_at = DATE_SUB(NOW(), INTERVAL 9 HOUR) WHERE id = :id', ['id' => $e1->record->id]);
	$q('UPDATE sessions SET expires_at = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = :id', ['id' => $e2->record->id]);
	$q('UPDATE sessions SET last_seen_at = DATE_SUB(NOW(), INTERVAL 8 DAY) WHERE id = :id', ['id' => $e3->record->id]);
	$purged = $store->purgeExpired();
	$check('purge: three expired removed', $purged === 3);
	$check('purge: valid login kept', $rowCount($keep->record->id) === 1);

	// =======================================================================
	// Middleware (step 4): real global list, real Kernel, test routes.
	// Requests use https://bfm.test, so the cookies carry __Host- names.
	// =======================================================================
	$globalMiddleware = require $basePath . '/core/middleware.php';
	$origins = AllowedOrigins::fromConfig(['app' => ['url' => 'https://bfm.test']]);

	$tr = new Router('https://bfm.test');
	$tr->get('/t/who', 'bfm_authtest_who', 't.who');
	$tr->get('/t/form', 'bfm_authtest_form', 't.form');
	$tr->post('/t/post', 'bfm_authtest_who', 't.post');
	$tr->get('/t/rotate', 'bfm_authtest_rotate', 't.rotate');
	$tr->group(['middleware' => [RequireLogin::class]], static function (Router $r): void
		{
		$r->get('/t/private', 'bfm_authtest_who', 't.private');
		});

	// One container per request, as in real use; the throwaway account, the
	// default auth settings and the test origin are put in before anything
	// is built from them.
	$run = static function (Request $request, ?Router $router = null, ?AuthConfig $authCfg = null) use (
		$config, $basePath, $accountId, $auth, $origins, $tr, $globalMiddleware
	): Response
		{
		$c = new Container();
		((require $basePath . '/core/services.php')($config))($c);

		$t = new TenantContext();
		$t->bind($accountId);
		$c->value(TenantContext::class, $t);
		$c->value(AuthConfig::class, $authCfg ?? $auth);
		$c->value(AllowedOrigins::class, $origins);
		$c->value(MailQueue::class, new MailQueue(
			$c->get(\PDO::class),
			$t,
			new AuthSelftestTransport(),
			$c->get(MailConfig::class)->builder(),
			$c->get(Logger::class),
		));

		AuthSelftestPages::$ctx = $c->get(SessionContext::class);

		return (new Kernel($c, $router ?? $tr, $globalMiddleware, $basePath . '/core/pages'))->handle($request);
		};

	$outcome = static function (callable $fn): string
		{
		try
			{
			$r = $fn();
			return 'status:' . $r->status . ':' . $r->body();
			}
		catch (HttpException $e)
			{
			return 'http:' . $e->statusCode();
			}
		};

	$sn = AuthCookies::sessionName(true);
	$gn = AuthCookies::guestName(true);

	/**
	 * @param array<string,string> $post
	 * @param array<string,string> $server
	 * @param array<string,string> $cookies
	 */
	$mk = static fn (
		string $method,
		string $path,
		array $post = [],
		array $server = [],
		array $cookies = [],
	): Request => new Request($method, $path, [], $post, $server, $cookies, 'https://bfm.test');

	$dbNow = static fn (): int => (int) $q('SELECT UNIX_TIMESTAMP()')->fetchColumn();
	$idleFor = static fn (int $sid): int
		=> (int) $q('SELECT TIMESTAMPDIFF(SECOND, last_seen_at, NOW()) FROM sessions WHERE id = :id', ['id' => $sid])
			->fetchColumn();
	$age = static fn (int $sid, int $minutes) => $q(
		'UPDATE sessions SET last_seen_at = DATE_SUB(NOW(), INTERVAL :m MINUTE) WHERE id = :id',
		['m' => $minutes, 'id' => $sid],
	);

	// --- logged in, fresh ----------------------------------------------------
	$mb = $store->create($userId, 'browser', 'password', null, null);
	$r  = $run($mk('GET', '/t/who', [], [], [$sn => $mb->token]));
	$check('mw: logged-in request sees the user', $r->body() === 'user:' . $userId);
	$check('mw: fresh login -> no cookie sent', $r->cookies() === []);

	// --- touch due: browser updates last seen, never re-sends ------------------
	$age($mb->record->id, 6);
	$r = $run($mk('GET', '/t/who', [], [], [$sn => $mb->token]));
	$check('mw: browser, due -> last seen updated', $idleFor($mb->record->id) < 60);
	$check('mw: browser, due -> cookie not re-sent (it has no expiry)', $r->cookie($sn) === null);

	// --- touch due: idle re-sends with a fresh expiry ---------------------------
	$mi = $store->create($userId, 'idle', 'password', null, null);
	$age($mi->record->id, 6);
	$r = $run($mk('GET', '/t/who', [], [], [$sn => $mi->token]));
	$c = $r->cookie($sn);
	$check('mw: idle, due -> last seen updated', $idleFor($mi->record->id) < 60);
	$check('mw: idle, due -> same token re-sent', ($c['value'] ?? '') === $mi->token);
	$check('mw: idle, due -> expiry about now + 7 days',
		$c !== null && abs($c['expires'] - ($dbNow() + 7 * 86400)) <= 60);
	$check('mw: idle, re-sent cookie Secure + HttpOnly + Lax + path /',
		$c !== null && $c['secure'] === true && $c['httponly'] === true
		&& $c['samesite'] === 'Lax' && $c['path'] === '/');

	$r = $run($mk('GET', '/t/who', [], [], [$sn => $mi->token]));
	$check('mw: idle, not due -> no cookie', $r->cookie($sn) === null);

	// --- touch due: fixed re-sends its unchanged hard limit ----------------------
	$mf = $store->create($userId, 'fixed', 'password', null, null);
	$age($mf->record->id, 6);
	$r = $run($mk('GET', '/t/who', [], [], [$sn => $mf->token]));
	$hard = (int) $q('SELECT UNIX_TIMESTAMP(expires_at) FROM sessions WHERE id = :id', ['id' => $mf->record->id])
		->fetchColumn();
	$check('mw: fixed, due -> cookie expiry is the hard limit', ($r->cookie($sn)['expires'] ?? 0) === $hard);

	// --- a page's own session cookie wins --------------------------------------
	$age($mi->record->id, 6);
	$r = $run($mk('GET', '/t/rotate', [], [], [$sn => $mi->token]));
	$check('mw: page-set session cookie not overwritten', ($r->cookie($sn)['value'] ?? '') === 'rotated-token');

	// --- expired login -----------------------------------------------------------
	$mx = $store->create($userId, 'browser', 'password', null, null);
	$age($mx->record->id, 9 * 60);
	$r = $run($mk('GET', '/t/who', [], [], [$sn => $mx->token]));
	$check('mw: expired login -> visitor', $r->body() === 'guest');
	$check('mw: expired login -> cookie cleared', ($r->cookie($sn)['expires'] ?? 0) === 1);
	$check('mw: expired login -> row deleted', $rowCount($mx->record->id) === 0);

	// --- CSRF, logged in ------------------------------------------------------------
	$cs  = $mb->record->csrfSecret;
	$ck  = [$sn => $mb->token];
	$who = 'status:200:user:' . $userId;

	$check('csrf: session secret in _csrf passes',
		$outcome(static fn () => $run($mk('POST', '/t/post', ['_csrf' => $cs], [], $ck))) === $who);
	$check('csrf: session secret in X-CSRF-Token passes',
		$outcome(static fn () => $run($mk('POST', '/t/post', [], ['HTTP_X_CSRF_TOKEN' => $cs], $ck))) === $who);
	$check('csrf: own Origin passes',
		$outcome(static fn () => $run($mk('POST', '/t/post', ['_csrf' => $cs], ['HTTP_ORIGIN' => 'https://bfm.test'], $ck)))
		=== $who);
	$check('csrf: logged in, no secret -> 403',
		$outcome(static fn () => $run($mk('POST', '/t/post', [], [], $ck))) === 'http:403');
	$check('csrf: logged in, foreign Origin -> 403',
		$outcome(static fn () => $run($mk('POST', '/t/post', ['_csrf' => $cs], ['HTTP_ORIGIN' => 'https://evil.example'], $ck)))
		=== 'http:403');
	// The same site opened at an address that is not its own (12-30): refused all the same, in words that say what to do.
	$said = static function (array $server) use ($run, $mk, $cs, $ck): array
		{
		try
			{
			$run($mk('POST', '/t/post', ['_csrf' => $cs], $server, $ck));

			return ['passed', null];
			}
		catch (\Bfm\Core\Http\HttpException $e)
			{
			return [$e->statusCode() . ' ' . $e->publicMessage(), $e instanceof \Bfm\Core\Http\WrongAddress ? $e->address() : null];
			}
		};
	$bad = [];
	foreach (['http://bfm.test' => 'bfm.test', 'http://www.bfm.test' => 'bfm.test', 'https://bfm.test:8443' => 'inner.host', 'http://192.0.2.7' => '192.0.2.7',
		'http://192.0.2.7:8080' => '192.0.2.7:8080'] as $from => $host)
		{
		[$text, $to] = $said(['HTTP_ORIGIN' => $from, 'HTTP_HOST' => $host]);

		if ($to !== 'https://bfm.test/' || !str_starts_with($text, '403 You opened this site at ' . $from . ', but its own address is https://bfm.test/ '))
			{
			$bad[] = [$from, $text, $to];
			}
		}
	$check('csrf: this site opened at another address -> 403 naming both, and the right one offered', $bad === [], json_encode($bad));
	$bad = [];
	foreach (['https://evil.example' => 'bfm.test', 'https://bfm.test.evil.example' => 'bfm.test', 'https://sub.bfm.test' => 'bfm.test', 'null' => 'bfm.test',
		'https://evil.example ' => 'evil.example', 'http://bfm.test/x' => 'bfm.test'] as $from => $host)
		{
		[$text, $to] = $said(['HTTP_ORIGIN' => $from, 'HTTP_HOST' => $host]);

		if ($to !== null || $text !== '403 This form was sent from another website, so it was refused.')
			{
			$bad[] = [$from, $text, $to];
			}
		}
	$check('csrf: a real other website is still called one, with no address offered', $bad === [], json_encode($bad));
	$check('csrf: another login\'s secret -> 403',
		$outcome(static fn () => $run($mk('POST', '/t/post', ['_csrf' => $mi->record->csrfSecret], [], $ck)))
		=== 'http:403');

	$gs = bin2hex(random_bytes(32));
	$check('csrf: logged in, guest cookie secret ignored -> 403',
		$outcome(static fn () => $run($mk('POST', '/t/post', ['_csrf' => $gs], [], $ck + [$gn => $gs])))
		=== 'http:403');

	// --- RequireLogin, logged in -----------------------------------------------------
	$check('require login: logged-in user reaches the page',
		$outcome(static fn () => $run($mk('GET', '/t/private', [], [], $ck))) === $who);

	// --- guest form secret: issued only when a form asks ---------------------------------
	$r = $run($mk('GET', '/t/who'));
	$check('guest: page without a form -> no cookie', $r->cookies() === []);

	$r      = $run($mk('GET', '/t/form'));
	$issued = substr($r->body(), strlen('secret:'));
	$gc     = $r->cookie($gn);
	$check('guest: form page -> 64-hex secret', (bool) preg_match('/\A[0-9a-f]{64}\z/', $issued));
	$check('guest: form page -> cookie carries that secret', ($gc['value'] ?? '') === $issued);
	$check('guest: cookie is browser-session, Secure, HttpOnly, Lax',
		$gc !== null && $gc['expires'] === 0 && $gc['secure'] === true
		&& $gc['httponly'] === true && $gc['samesite'] === 'Lax');

	$r = $run($mk('GET', '/t/form', [], [], [$gn => $issued]));
	$check('guest: existing cookie reused, not re-sent',
		$r->body() === 'secret:' . $issued && $r->cookie($gn) === null);

	$check('guest: post with the issued secret passes',
		$outcome(static fn () => $run($mk('POST', '/t/post', ['_csrf' => $issued], [], [$gn => $issued])))
		=== 'status:200:guest');

	$r = $run($mk('GET', '/t/form', [], [], $ck));
	$check('logged in: form secret is the session secret, no guest cookie',
		$r->body() === 'secret:' . $cs && $r->cookie($gn) === null);

	// =======================================================================
	// Login and logout (step 5): the real routes, pages and templates.
	// =======================================================================
	$real = new Router('https://bfm.test');
	((require $basePath . '/core/routes.php')())($real);

	$pw    = 'correct horse battery staple';
	$tname = 'tester@selftest.local';
	$q('UPDATE users SET password_hash = :h, is_active = 1 WHERE id = :id',
		['h' => PasswordHasher::hash($pw), 'id' => $userId]);

	$storedHash = static fn (): string
		=> (string) $q('SELECT password_hash FROM users WHERE id = :id', ['id' => $userId])->fetchColumn();

	$check('hasher: right password verifies, wrong and null do not',
		PasswordHasher::verify($pw, $storedHash())
		&& !PasswordHasher::verify('wrong', $storedHash())
		&& !PasswordHasher::verify($pw, null));

	$attempts = static fn (string $name): int => (int) $q(
		'SELECT COUNT(*) FROM login_attempts WHERE account_id = :a AND login_name = :n',
		['a' => $accountId, 'n' => $name],
	)->fetchColumn();

	// --- the form ---------------------------------------------------------------
	$r    = $run($mk('GET', '/login'), $real);
	$body = $r->body();
	$check('login form: 200', $r->status === 200);
	$fs = preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $body, $fm) === 1 ? $fm[1] : '';
	$check('login form: has the _csrf field', $fs !== '');
	$check('login form: guest cookie carries that secret', ($r->cookie($gn)['value'] ?? '') === $fs);
	$check('login form: csrf-token meta has it too',
		$fs !== '' && str_contains($body, '<meta name="csrf-token" content="' . $fs . '">'));
	$check('login form: three length choices', substr_count($body, 'name="length"') === 3
		&& str_contains($body, 'Indefinitely') && str_contains($body, 'Only on a computer that is yours'));
	$check('login form: "This session only" selected by default',
		preg_match('/value="browser"\s+checked/', $body) === 1);
	$check('login form: password field has the reveal hook', str_contains($body, 'data-password-toggle'));
	// M3 Part 4b: the bar is Bootstrap's navbar; logged out it has no Menu.
	$check('login form: layout site bar with a "Log in" link, no Menu',
		str_contains($body, 'class="site-bar navbar navbar-expand-md"') && str_contains($body, 'href="/login"')
		&& !str_contains($body, 'class="site-menu"'));

	$withReturn = static fn (string $ret): string => $run(
		new Request('GET', '/login', ['return' => $ret], [], [], [], 'https://bfm.test'),
		$real,
	)->body();
	$check('login form: return kept', str_contains($withReturn('/projects/7?tab=x'), 'name="return" value="/projects/7?tab=x"'));
	$check('login form: return //evil.com -> /', str_contains($withReturn('//evil.com'), 'name="return" value="/"'));
	$check('login form: return /\\evil.com -> /', str_contains($withReturn('/\\evil.com'), 'name="return" value="/"'));
	$check('login form: return to /login -> /', str_contains($withReturn('/login?x=1'), 'name="return" value="/"'));

	// --- posting it -------------------------------------------------------------
	$login = static fn (string $name, string $password, string $length = 'browser', string $ret = '/', ?AuthConfig $cfg = null): Response
		=> $run($mk('POST', '/login', [
			'_csrf'      => $fs,
			'login_name' => $name,
			'password'   => $password,
			'length'     => $length,
			'return'     => $ret,
		], [], [$gn => $fs]), $real, $cfg);

	$check('login: POST without the form secret -> 403',
		$outcome(static fn () => $run($mk('POST', '/login', ['login_name' => $tname, 'password' => $pw]), $real))
		=== 'http:403');

	$r = $login('not an email', $pw);
	$check('login: wrongly shaped name -> message, nothing recorded',
		$r->status === 200 && str_contains($r->body(), 'Enter your login name') && $attempts('not an email') === 0);

	$r = $login($tname, '');
	$check('login: blank password -> message, nothing recorded',
		str_contains($r->body(), 'Enter your password.') && $attempts($tname) === 0);

	$r = $login(' Nobody@Selftest.local ', 'x');
	$check('login: unknown name -> "No account uses that login name."',
		str_contains($r->body(), 'No account uses that login name.'));
	$check('login: unknown name recorded, normalized', $attempts('nobody@selftest.local') === 1);
	$check('login: typed name shown again, trimmed', str_contains($r->body(), 'value="Nobody@Selftest.local"'));

	$r = $login($tname, 'wrong password');
	$check('login: wrong password -> "Wrong password."', str_contains($r->body(), 'Wrong password.'));
	$check('login: wrong password recorded', $attempts($tname) === 1);
	$check('login: wrong password -> no session cookie', $r->cookie($sn) === null);
	$check('login: password never sent back', !str_contains($r->body(), 'wrong password'));

	$r = $login($tname, str_repeat('a', 201));
	$check('login: over-long password -> wrong, recorded', str_contains($r->body(), 'Wrong password.') && $attempts($tname) === 2);

	// --- success ---------------------------------------------------------------
	$r  = $login('  Tester@SELFTEST.local ', $pw, 'browser', '/projects/7');
	$sc = $r->cookie($sn);
	$check('login: right password -> 303 to the return path',
		$r->status === 303 && $r->header('Location') === '/projects/7');
	$check('login: session cookie 64 hex, browser-session, Secure, HttpOnly, Lax',
		$sc !== null && preg_match('/\A[0-9a-f]{64}\z/', $sc['value']) === 1 && $sc['expires'] === 0
		&& $sc['secure'] === true && $sc['httponly'] === true && $sc['samesite'] === 'Lax');
	$check('login: guest cookie cleared', ($r->cookie($gn)['expires'] ?? 0) === 1);
	$check('login: failures for the name cleared', $attempts($tname) === 0);
	$check('login: last_login_at stamped',
		$q('SELECT last_login_at FROM users WHERE id = :id', ['id' => $userId])->fetchColumn() !== null);

	$tok = $sc['value'] ?? '';
	$row = $q('SELECT length_kind, login_method, csrf_secret FROM sessions WHERE token_hash = :h',
		['h' => hash('sha256', $tok)])->fetch();
	$check('login: session row is browser / password', $row !== false
		&& $row['length_kind'] === 'browser' && $row['login_method'] === 'password');
	$ss = $row === false ? '' : (string) $row['csrf_secret'];
	$check('login: new session secret differs from the guest one', $ss !== '' && $ss !== $fs);

	// --- logged in ---------------------------------------------------------------
	$r = $run($mk('GET', '/login', [], [], [$sn => $tok]), $real);
	$check('logged in: GET /login -> 303 /', $r->status === 303 && $r->header('Location') === '/');

	$r    = $run($mk('GET', '/', [], [], [$sn => $tok]), $real);
	$body = $r->body();
	$check('layout: logged in shows the name', str_contains($body, 'Tester'));
	$check('layout: logout form with the session secret',
		str_contains($body, 'action="/logout"') && str_contains($body, 'name="_csrf" value="' . $ss . '"'));
	$check('layout: csrf-token meta is the session secret',
		str_contains($body, '<meta name="csrf-token" content="' . $ss . '">'));
	$check('layout: logged in, no guest cookie', $r->cookie($gn) === null);

	$r    = $run($mk('GET', '/'), $real);
	$body = $r->body();
	$check('layout: visitor sees "Log in", gets no cookie, no csrf meta',
		str_contains($body, 'href="/login"') && $r->cookies() === [] && !str_contains($body, 'csrf-token'));

	// --- logout -----------------------------------------------------------------
	$check('logout: without the form secret -> 403',
		$outcome(static fn () => $run($mk('POST', '/logout', [], [], [$sn => $tok]), $real)) === 'http:403');

	$r = $run($mk('POST', '/logout', ['_csrf' => $ss], [], [$sn => $tok]), $real);
	$check('logout: 303 to /', $r->status === 303 && $r->header('Location') === '/');
	$check('logout: cookie cleared', ($r->cookie($sn)['expires'] ?? 0) === 1);
	$check('logout: session row deleted',
		(int) $q('SELECT COUNT(*) FROM sessions WHERE token_hash = :h', ['h' => hash('sha256', $tok)])->fetchColumn() === 0);
	$check('logout: old token now a visitor',
		$run($mk('GET', '/t/who', [], [], [$sn => $tok]))->body() === 'guest');

	// --- login lengths ------------------------------------------------------------
	$now7 = $dbNow() + 7 * 86400;
	$r = $login($tname, $pw, 'fixed');
	$check('length: fixed -> cookie expires in 7 days', abs(($r->cookie($sn)['expires'] ?? 0) - $now7) <= 60);
	$r = $login($tname, $pw, 'idle');
	$check('length: idle -> cookie expires in 7 days, row is idle',
		abs(($r->cookie($sn)['expires'] ?? 0) - $now7) <= 60
		&& $q('SELECT length_kind FROM sessions WHERE token_hash = :h',
			['h' => hash('sha256', $r->cookie($sn)['value'] ?? '')])->fetchColumn() === 'idle');
	$check('length: forged value -> 400', $outcome(static fn () => $login($tname, $pw, 'forever')) === 'http:400');

	$noIdle = AuthConfig::fromConfig(['auth' => ['allow_indefinite' => false]]);
	$r = $run($mk('GET', '/login'), $real, $noIdle);
	$check('length: "Indefinitely" switched off -> not offered',
		substr_count($r->body(), 'name="length"') === 2 && !str_contains($r->body(), 'Indefinitely'));
	$check('length: "Indefinitely" switched off -> posting it is 400',
		$outcome(static fn () => $login($tname, $pw, 'idle', '/', $noIdle)) === 'http:400');

	// --- hash upgrade ---------------------------------------------------------------
	if (\defined('PASSWORD_ARGON2ID'))
		{
		$q('UPDATE users SET password_hash = :h WHERE id = :id',
			['h' => password_hash($pw, PASSWORD_BCRYPT), 'id' => $userId]);
		$r = $login($tname, $pw);
		$check('rehash: bcrypt hash upgraded to Argon2id on login',
			$r->status === 303 && str_starts_with($storedHash(), '$argon2id$') && PasswordHasher::verify($pw, $storedHash()));
		}

	// --- disabled user ----------------------------------------------------------------
	$q('UPDATE users SET is_active = 0 WHERE id = :id', ['id' => $userId]);
	$r = $login($tname, $pw);
	$check('disabled: "This account is disabled.", not recorded, no cookie',
		str_contains($r->body(), 'This account is disabled.') && $attempts($tname) === 0 && $r->cookie($sn) === null);
	$q('UPDATE users SET is_active = 1 WHERE id = :id', ['id' => $userId]);

	// --- lockout: 5 failures in 15 minutes lock for 15 minutes -----------------------
	for ($i = 1; $i <= 4; $i++)
		{
		$r = $login($tname, 'bad ' . $i);
		}
	$check('lockout: fourth failure still "Wrong password."', str_contains($r->body(), 'Wrong password.'));

	$r = $login($tname, 'bad 5');
	$check('lockout: fifth failure says locked, about 15 minutes',
		str_contains($r->body(), 'Too many failed attempts. Try again in about 15 minutes.'));

	$r = $login($tname, $pw);
	$check('lockout: right password refused while locked',
		str_contains($r->body(), 'Too many failed attempts') && $r->cookie($sn) === null);
	$check('lockout: attempts while locked are not recorded', $attempts($tname) === 5);

	$r = $login('someone.else@selftest.local', 'x');
	$check('lockout: other names unaffected', str_contains($r->body(), 'No account uses that login name.'));

	$q('UPDATE login_attempts SET created_at = DATE_SUB(created_at, INTERVAL 16 MINUTE)'
		. ' WHERE account_id = :a AND login_name = :n', ['a' => $accountId, 'n' => $tname]);
	$r = $login($tname, $pw);
	$check('lockout: ends after 15 minutes (moved in the database)', $r->status === 303 && $attempts($tname) === 0);

	// Spread out: 5 failures, but not within one 15-minute window -> no lock.
	for ($i = 1; $i <= 3; $i++)
		{
		$login($tname, 'spread ' . $i);
		}
	$q('UPDATE login_attempts SET created_at = DATE_SUB(created_at, INTERVAL 20 MINUTE)'
		. ' WHERE account_id = :a AND login_name = :n', ['a' => $accountId, 'n' => $tname]);
	$login($tname, 'spread 4');
	$r = $login($tname, 'spread 5');
	$check('lockout: 5 failures spread over more than 15 minutes do not lock',
		str_contains($r->body(), 'Wrong password.'));

	// =======================================================================
	// Account pages (step 6): the real routes, pages and templates.
	// =======================================================================
	$winChrome = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko)'
		. ' Chrome/140.0.0.0 Safari/537.36';
	$iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15'
		. ' (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';

	$check('agent: Chrome on Windows', UserAgentLabel::describe($winChrome) === 'Chrome on Windows');
	$check('agent: Safari on iPhone', UserAgentLabel::describe($iphone) === 'Safari on iPhone');
	$check('agent: Edge before Chrome', UserAgentLabel::describe($winChrome . ' Edg/140.0.0.0') === 'Edge on Windows');
	$check('agent: Android before Linux', UserAgentLabel::describe(
		'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Mobile Safari/537.36'
	) === 'Chrome on Android');
	$check('agent: none -> Unknown device', UserAgentLabel::describe(null) === 'Unknown device');

	$q('DELETE FROM sessions WHERE account_id = :a', ['a' => $accountId]);
	$q('DELETE FROM login_attempts WHERE account_id = :a', ['a' => $accountId]);
	$q('UPDATE users SET contact_email = NULL, contact_verified_at = NULL WHERE id = :id',
		['id' => $userId]);
	$q('DELETE FROM user_site_roles WHERE user_id = :id', ['id' => $userId]);   // B3: no site roles, so not an admin

	// A second user in the same account: their logins must be untouchable.
	$q('INSERT INTO users (account_id, login_name, display_name, limit_id, created_at) VALUES (:a, :l, :d, :lim, NOW())',
		['a' => $accountId, 'l' => 'other@selftest.local', 'd' => 'Other', 'lim' => $roleIds['full']]);
	$user2 = (int) $pdo->lastInsertId();

	$sidOf = static fn (string $tok): int
		=> (int) $q('SELECT id FROM sessions WHERE token_hash = :h', ['h' => hash('sha256', $tok)])->fetchColumn();
	$secretOf = static fn (string $tok): string
		=> (string) $q('SELECT csrf_secret FROM sessions WHERE token_hash = :h', ['h' => hash('sha256', $tok)])->fetchColumn();
	$loginsOf = static fn (int $uid): int
		=> (int) $q('SELECT COUNT(*) FROM sessions WHERE user_id = :u', ['u' => $uid])->fetchColumn();

	/** Logs the test user in through /login; returns [token, form secret]. */
	$fresh = static function (string $password, string $length = 'browser') use ($login, $tname, $sn, $secretOf): array
		{
		$tok = (string) ($login($tname, $password, $length)->cookie($sn)['value'] ?? '');
		return [$tok, $secretOf($tok)];
		};

	$get = static fn (string $path, array $cookies, array $query = []): Response
		=> $run(new Request('GET', $path, $query, [], [], $cookies, 'https://bfm.test'), $real);
	$post = static fn (string $path, array $form, array $cookies): Response
		=> $run($mk('POST', $path, $form, [], $cookies), $real);

	[$at, $as] = $fresh($pw);
	$ack   = [$sn => $at];
	$o1    = $store->create($userId, 'fixed', 'password', '198.51.100.7', $winChrome);
	$o2    = $store->create($userId, 'idle', 'passkey', null, $iphone);
	$theirs = $store->create($user2, 'browser', 'password', null, null);

	// --- logins list -----------------------------------------------------------
	$r = $get('/account', $ack);
	$check('account: /account -> 303 /account/sessions',
		$r->status === 303 && $r->header('Location') === '/account/sessions');

	$r = $get('/account/sessions', []);
	$check('account: visitor -> 303 to login with return',
		$r->status === 303 && $r->header('Location') === '/login?return=%2Faccount%2Fsessions');

	$r    = $get('/account/sessions', $ack);
	$body = $r->body();
	$check('logins: 200', $r->status === 200);
	$check('logins: devices named', str_contains($body, 'Chrome on Windows') && str_contains($body, 'Safari on iPhone'));
	$check('logins: current marked', substr_count($body, 'This browser') === 1 && str_contains($body, 'Log out here'));
	$check('logins: method, length, address shown', str_contains($body, 'Passkey') && str_contains($body, 'Indefinitely')
		&& str_contains($body, '7 days') && str_contains($body, '198.51.100.7'));
	$check('logins: three rows, not the other user\'s',
		preg_match_all('#action="/account/sessions/\d+/end"#', $body) === 3
		&& !str_contains($body, 'action="/account/sessions/' . $theirs->record->id . '/end"'));
	$check('logins: "Log out all others" offered', str_contains($body, 'Log out all others'));
	$check('logins: times in UTC (account default)', str_contains($body, 'Times are in UTC.'));
	$check('nav: non-admin has no lockouts tab',
		str_contains($body, 'href="/account/password"') && !str_contains($body, 'href="/account/lockouts"'));
	$check('layout: name links to /account', str_contains($body, 'class="site-user-name nav-link" href="/account"'));
	// M3 Part 4b: logged in, the rest of the bar is behind a Menu button on a phone,
	// and the unread count is printed on it and beside Notifications.
	$check('layout: a Menu (details) holds the bar, the count printed twice',
		str_contains($body, '<details class="site-menu">') && str_contains($body, '<summary class="navbar-toggler">Menu')
		&& substr_count($body, 'data-notify-count') === 2);

	// --- end one, end again, someone else's ---------------------------------------
	$check('end: without form secret -> 403',
		$outcome(static fn () => $post('/account/sessions/' . $o1->record->id . '/end', [], $ack)) === 'http:403');

	$r = $post('/account/sessions/' . $o1->record->id . '/end', ['_csrf' => $as], $ack);
	$check('end: other login -> 303 done=ended, row gone',
		$r->header('Location') === '/account/sessions?done=ended' && $rowCount($o1->record->id) === 0);
	$check('end: ending another login leaves this cookie alone', $r->cookie($sn) === null);

	$r = $post('/account/sessions/' . $o1->record->id . '/end', ['_csrf' => $as], $ack);
	$check('end: already ended -> done=gone', $r->header('Location') === '/account/sessions?done=gone');

	$r = $post('/account/sessions/' . $theirs->record->id . '/end', ['_csrf' => $as], $ack);
	$check('end: another user\'s login untouched',
		$r->header('Location') === '/account/sessions?done=gone' && $rowCount($theirs->record->id) === 1);

	$check('notice: ?done=ended shown',
		str_contains($get('/account/sessions', $ack, ['done' => 'ended'])->body(), 'That login has been ended.'));
	$check('notice: unknown code ignored',
		!str_contains($get('/account/sessions', $ack, ['done' => '<b>x'])->body(), 'alert-success'));

	// --- end all others ------------------------------------------------------------
	$store->create($userId, 'browser', 'password', null, null);
	$r = $post('/account/sessions/end-others', ['_csrf' => $as], $ack);
	$check('end others: 303 done=others', $r->header('Location') === '/account/sessions?done=others');
	$check('end others: only this login left', $loginsOf($userId) === 1 && $sidOf($at) > 0);
	$check('end others: other user untouched', $rowCount($theirs->record->id) === 1);
	$check('end others: button gone with one login', !str_contains($get('/account/sessions', $ack)->body(), 'Log out all others'));

	// --- end this one = log out ------------------------------------------------------
	$r = $post('/account/sessions/' . $sidOf($at) . '/end', ['_csrf' => $as], $ack);
	$check('end current: logs out (303 /, cookie cleared, row gone)',
		$r->header('Location') === '/' && ($r->cookie($sn)['expires'] ?? 0) === 1 && $loginsOf($userId) === 0);

	// --- password: the form ------------------------------------------------------------
	[$pt, $ps] = $fresh($pw, 'fixed');
	$pck = [$sn => $pt];
	$r   = $get('/account/password', $pck);
	$body = $r->body();
	$check('password form: 200 with warning and reveal hooks', $r->status === 200
		&& str_contains($body, 'logs you out on every other device and browser')
		&& substr_count($body, 'data-password-toggle') === 3);
	$check('password form: hidden username for password managers',
		str_contains($body, 'name="username" autocomplete="username" value="tester@selftest.local"'));

	$change = static fn (string $cur, string $new, string $again): Response
		=> $post('/account/password', [
			'_csrf'                => $ps,
			'current_password'     => $cur,
			'new_password'         => $new,
			'new_password_confirm' => $again,
		], $pck);

	$newPw = 'Violet-Quarry-2931x';

	$r = $change('', $newPw, $newPw);
	$check('password: blank current -> message, not recorded',
		str_contains($r->body(), 'Enter your current password.') && $attempts($tname) === 0);

	$r = $change('not it', $newPw, $newPw);
	$check('password: wrong current -> message, recorded (Q1 A)',
		str_contains($r->body(), 'Your current password is wrong.') && $attempts($tname) === 1);
	$check('password: nothing sent back', !str_contains($r->body(), $newPw) && !str_contains($r->body(), 'not it'));

	$r = $change($pw, 'short1', 'short1');
	$check('password: policy (too short)', str_contains($r->body(), 'Use at least 8 characters'));
	$r = $change($pw, 'tester-lives-here', 'tester-lives-here');
	$check('password: policy (built from the name)', str_contains($r->body(), 'contains &quot;tester&quot;'));
	$r = $change($pw, $newPw, $newPw . 'x');
	$check('password: mismatch', str_contains($r->body(), 'The two new passwords do not match.'));
	$r = $change($pw, $pw, $pw);
	$check('password: same as current', str_contains($r->body(), 'The new password is the same as the current one.'));
	$check('password: refusals changed nothing, recorded nothing more',
		PasswordHasher::verify($pw, $storedHash()) && $attempts($tname) === 1);

	// Shared lockout (Q1 A): four more wrong -> the fifth failure locks.
	for ($i = 1; $i <= 3; $i++)
		{
		$change('wrong ' . $i, $newPw, $newPw);
		}
	$r = $change('wrong 4', $newPw, $newPw);
	$check('password: fifth wrong current locks the name',
		str_contains($r->body(), 'Too many failed attempts. Try again in about 15 minutes.'));
	$r = $change($pw, $newPw, $newPw);
	$check('password: right current refused while locked',
		str_contains($r->body(), 'Too many failed attempts') && PasswordHasher::verify($pw, $storedHash()));
	$check('password: the lock applies to the login page too',
		str_contains($login($tname, $pw)->body(), 'Too many failed attempts'));
	$q('DELETE FROM login_attempts WHERE account_id = :a', ['a' => $accountId]);

	// --- password: success ------------------------------------------------------------
	$other  = $store->create($userId, 'browser', 'password', null, null);
	$pid    = $sidOf($pt);
	$hardBefore = (int) $q('SELECT UNIX_TIMESTAMP(expires_at) FROM sessions WHERE id = :id', ['id' => $pid])->fetchColumn();
	$login($tname, 'one wrong');   // a failure, to see it cleared

	$r  = $change($pw, $newPw, $newPw);
	$nc = $r->cookie($sn);
	$nt = (string) ($nc['value'] ?? '');
	$check('password: changed -> 303 done=changed',
		$r->status === 303 && $r->header('Location') === '/account/password?done=changed');
	$check('password: new hash stored, old one gone',
		PasswordHasher::verify($newPw, $storedHash()) && !PasswordHasher::verify($pw, $storedHash()));
	$check('password: password_changed_at stamped now', (int) $q(
		'SELECT TIMESTAMPDIFF(SECOND, password_changed_at, NOW()) FROM users WHERE id = :id', ['id' => $userId]
	)->fetchColumn() < 60);
	$check('password: other logins ended, other user untouched',
		$rowCount($other->record->id) === 0 && $rowCount($theirs->record->id) === 1 && $loginsOf($userId) === 1);
	$check('password: this login renewed (same row, new token, new secret)',
		preg_match('/\A[0-9a-f]{64}\z/', $nt) === 1 && $nt !== $pt && $sidOf($nt) === $pid && $secretOf($nt) !== $ps);
	$check('password: renewal keeps the 7-day hard limit',
		(int) $q('SELECT UNIX_TIMESTAMP(expires_at) FROM sessions WHERE id = :id', ['id' => $pid])->fetchColumn() === $hardBefore
		&& ($nc['expires'] ?? 0) === $hardBefore);
	$check('password: old cookie now a visitor, new one logged in',
		$run($mk('GET', '/t/who', [], [], [$sn => $pt]))->body() === 'guest'
		&& $run($mk('GET', '/t/who', [], [], [$sn => $nt]))->body() === 'user:' . $userId);
	$check('password: failures for the name cleared', $attempts($tname) === 0);
	$check('password: old password no longer logs in, new one does',
		str_contains($login($tname, $pw)->body(), 'Wrong password.') && $login($tname, $newPw)->status === 303);
	$check('password: notice after change', str_contains(
		$get('/account/password', [$sn => $nt], ['done' => 'changed'])->body(), 'Your password has been changed.'));
	$q('DELETE FROM login_attempts WHERE account_id = :a', ['a' => $accountId]);
	$pw = $newPw;

	$ns  = $secretOf($nt);
	$nck = [$sn => $nt];

	// --- contact address (B2 step 8) ------------------------------------------------------
	// The real routes, pages and templates; mail goes to AuthSelftestTransport.
	// The rules themselves are tested in bin/b2-selftest.php; Undo end to end
	// through Apache is in devstatus/scripts/b2-live-check.php.
	$contactDb = static fn (): array
		=> $q('SELECT contact_email, contact_verified_at, pending_contact_email FROM users WHERE id = :id', ['id' => $userId])->fetch();
	$setContact = static fn (string $value, string $password, string $action = 'save', array $server = []): Response
		=> $run($mk('POST', '/account/contact', ['_csrf' => $ns, 'action' => $action, 'contact_email' => $value, 'current_password' => $password], $server, $nck), $real);
	$lastLink = static fn (string $kind, string $path): string
		=> preg_match('~/' . $path . '/([A-Za-z0-9_-]{43})~', (string) $q(
			'SELECT body_html FROM mail_queue WHERE account_id = :a AND kind = :k ORDER BY id DESC LIMIT 1', ['a' => $accountId, 'k' => $kind]
		)->fetchColumn(), $lm) === 1 ? $lm[1] : '';
	$jsonOf = static fn (Response $r): array => (array) json_decode($r->body(), true);
	$asJson = ['HTTP_ACCEPT' => 'application/json'];
	$q('DELETE FROM login_attempts WHERE account_id = :a', ['a' => $accountId]);

	$page = $get('/account/contact', $nck)->body();
	$check('contact: none set', str_contains($page, 'No contact address is set.'));
	$check('contact: the form asks for the current password, and loads form-send.js',
		str_contains($page, 'name="current_password"') && str_contains($page, 'form-send.js') && str_contains($page, 'data-send-form'));

	$r = $setContact('not-an-email', $pw);
	$check('contact: invalid refused, typed value shown again',
		str_contains($r->body(), 'That is not a valid email address.') && str_contains($r->body(), 'value="not-an-email"')
		&& $contactDb()['contact_email'] === null);
	$r = $setContact(str_repeat('a', 190) . '@example.org', $pw);
	$check('contact: over 190 characters refused', str_contains($r->body(), 'too long'));
	$r = $setContact('me@example.org', '');
	$check('contact: no password -> refused', str_contains($r->body(), 'Enter your current password.') && $contactDb()['contact_email'] === null);
	$r = $setContact('me@example.org', 'not the password');
	$check('contact: wrong password -> refused, counted as a failed login',
		str_contains($r->body(), 'Your current password is wrong.') && $attempts($tname) === 1 && $contactDb()['contact_email'] === null);
	$check('contact: no password sent back into the page', !str_contains($r->body(), 'not the password'));

	$r = $setContact('  Me@Example.org ', $pw);
	$check('contact: nothing confirmed yet -> used at once, unconfirmed, link sent (303 done=sent)',
		$r->header('Location') === '/account/contact?done=sent' && $contactDb()['contact_email'] === 'Me@Example.org'
		&& $contactDb()['contact_verified_at'] === null && $attempts($tname) === 0);
	$page = $get('/account/contact', $nck, ['done' => 'sent'])->body();
	$check('contact: the page says where the link went, partly hidden',
		str_contains($page, 'A confirmation link has been sent to M•••@Example.org. It works for 24 hours.'));
	$check('contact: shown as not confirmed, with "Send confirmation link"',
		str_contains($page, 'Not confirmed') && str_contains($page, 'action="/account/contact/resend"'));

	// As form-send.js sends it.
	$r = $setContact('json@example.org', $pw, 'save', $asJson);
	$check('contact, JSON: 200 {ok, redirect}', $r->status === 200
		&& ($jsonOf($r)['ok'] ?? null) === true && ($jsonOf($r)['redirect'] ?? '') === '/account/contact?done=sent', $r->body());
	$r = $setContact('json2@example.org', 'wrong again', 'save', $asJson);
	$check('contact, JSON: refusal is 400 {ok: false, message}', $r->status === 400
		&& ($jsonOf($r)['ok'] ?? null) === false && ($jsonOf($r)['message'] ?? '') === 'Your current password is wrong.');
	$q('DELETE FROM login_attempts WHERE account_id = :a', ['a' => $accountId]);

	// Confirming, as a visitor (the link is the proof).
	$tokJ = $lastLink('contact_confirm', 'contact/confirm');
	$r    = $run($mk('GET', '/contact/confirm/' . $tokJ), $real);
	$gsec = (string) ($r->cookie($gn)['value'] ?? '');
	$check('confirm page: 200, names the address, a button, not yet confirmed',
		$r->status === 200 && str_contains($r->body(), 'json@example.org') && str_contains($r->body(), 'Confirm this address')
		&& $contactDb()['contact_verified_at'] === null && $gsec !== '');
	$r = $run($mk('POST', '/contact/confirm/' . $tokJ, ['_csrf' => $gsec], [], [$gn => $gsec]), $real);
	$check('confirm: 303 /contact/confirmed, now confirmed',
		$r->status === 303 && $r->header('Location') === '/contact/confirmed' && $contactDb()['contact_verified_at'] !== null);
	$check('confirmed page: fixed words', str_contains($run($mk('GET', '/contact/confirmed'), $real)->body(), 'Your contact address is confirmed.'));
	$r = $run($mk('GET', '/contact/confirm/' . $tokJ), $real);
	$check('confirm page: a used link says so', $r->status === 200 && str_contains($r->body(), 'has already been used') && !str_contains($r->body(), 'Confirm this address'));
	$check('confirm page: a wrong-shaped link is a 404',
		$outcome(static fn () => $run($mk('GET', '/contact/confirm/short'), $real)) === 'http:404');

	// A confirmed address: the new one waits.
	$r = $setContact('new@example.org', $pw);
	$check('contact: confirmed -> the new address waits (303 done=sent), the old one still confirmed',
		$r->header('Location') === '/account/contact?done=sent' && $contactDb()['contact_email'] === 'json@example.org'
		&& $contactDb()['contact_verified_at'] !== null && $contactDb()['pending_contact_email'] === 'new@example.org');
	$page = $get('/account/contact', $nck)->body();
	$check('contact: the page shows the waiting address with Resend and Cancel',
		str_contains($page, 'Waiting for confirmation') && str_contains($page, 'new@example.org') && str_contains($page, 'Cancel the change'));
	$r = $run($mk('POST', '/account/contact/resend', ['_csrf' => $ns], [], $nck), $real);
	$check('contact: Resend -> 303 done=sent', $r->header('Location') === '/account/contact?done=sent');
	$r = $run($mk('POST', '/account/contact/cancel', ['_csrf' => $ns], [], $nck), $real);
	$check('contact: Cancel -> 303 done=canceled, nothing waiting',
		$r->header('Location') === '/account/contact?done=canceled' && $contactDb()['pending_contact_email'] === null);
	$check('contact: Cancel needs the form secret',
		$outcome(static fn () => $run($mk('POST', '/account/contact/cancel', [], [], $nck), $real)) === 'http:403');

	$setContact('new2@example.org', $pw);
	$tokN = $lastLink('contact_confirm', 'contact/confirm');
	$r    = $run($mk('GET', '/contact/confirm/' . $tokN), $real);
	$gsec = (string) ($r->cookie($gn)['value'] ?? '');
	$run($mk('POST', '/contact/confirm/' . $tokN, ['_csrf' => $gsec], [], [$gn => $gsec]), $real);
	$check('contact: the change confirmed from its link', $contactDb()['contact_email'] === 'new2@example.org' && $contactDb()['contact_verified_at'] !== null);
	$toOld = (string) $q("SELECT to_address FROM mail_queue WHERE account_id = :a AND kind = 'contact_changed' ORDER BY id DESC LIMIT 1", ['a' => $accountId])->fetchColumn();
	$check('contact: the old address is told', $toOld === 'json@example.org');
	$undoTok = $lastLink('contact_changed', 'contact/undo');
	$r = $run($mk('GET', '/contact/undo/' . $undoTok), $real);
	$check('undo page: 200, names the address to put back, asks for a new password, changes nothing',
		$r->status === 200 && str_contains($r->body(), 'json@example.org') && str_contains($r->body(), 'name="new_password"')
		&& $contactDb()['contact_email'] === 'new2@example.org');
	$r = $run($mk('GET', '/contact/undo/' . str_repeat('Q', 43)), $real);
	$check('undo page: an unknown link says so', $r->status === 200 && str_contains($r->body(), 'has expired or has already been used') && !str_contains($r->body(), 'name="new_password"'));

	// Remove.
	$r = $setContact('', '', 'clear');
	$check('contact: remove without the password -> refused', str_contains($r->body(), 'Enter your current password.') && $contactDb()['contact_email'] === 'new2@example.org');
	$r = $setContact('', $pw, 'clear');
	$check('contact: removed (303 done=cleared)', $r->header('Location') === '/account/contact?done=cleared'
		&& $contactDb()['contact_email'] === null && $contactDb()['contact_verified_at'] === null);
	$check('contact: the removed confirmed address is told', (string) $q(
		"SELECT to_address FROM mail_queue WHERE account_id = :a AND kind = 'contact_changed' ORDER BY id DESC LIMIT 1", ['a' => $accountId]
	)->fetchColumn() === 'new2@example.org');
	$check('contact: the page after removal', str_contains($get('/account/contact', $nck, ['done' => 'cleared'])->body(), 'Contact address removed.'));

	// --- light or dark (M3 Part 3 step 3d, Q4 A) ------------------------------------------
	$lookDb = static fn (int $uid): ?string
		=> (($v = $q('SELECT look FROM users WHERE id = :id', ['id' => $uid])->fetchColumn()) === false || $v === null) ? null : (string) $v;
	$htmlTag = static fn (string $body): string => preg_match('~<html[^>]*>~', $body, $hm) === 1 ? $hm[0] : '';
	$setLook = static fn (mixed $value): Response
		=> $post('/account/look', ['_csrf' => $ns] + ($value === null ? [] : ['look' => $value]), $nck);

	$r    = $get('/account/look', $nck);
	$body = $r->body();
	// LOOK Part 6b: until someone chooses, their pages start as the theme in use does (Blue Fusion: dark; the rest: the device's).
	$start     = $container->get(\Bfm\Core\Template\ThemeAssets::class)->startLook();
	$plainHtml = '<html lang="en">';
	$startHtml = $start === null ? $plainHtml : '<html lang="en" data-bs-theme="' . $start . '">';
	$check('look: 200, the three choices, how the theme starts ticked, and a line saying nothing is chosen yet',
		$r->status === 200 && $lookDb($userId) === null
		&& preg_match('~value="' . ($start ?? 'device') . '"\s+checked~', $body) === 1 && str_contains($body, 'You have not chosen yet, so your pages ')
		&& str_contains($body, 'value="light"') && str_contains($body, 'value="dark"'));
	$check('look: the tab in the account nav, marked current',
		str_contains($body, 'href="/account/look" aria-current=page'));
	$check('look: not chosen -> <html> as the theme starts', $htmlTag($body) === $startHtml, $htmlTag($body));
	$check('look: visitor -> 303 to login', $get('/account/look', [])->status === 303);
	$check('look: without form secret -> 403',
		$outcome(static fn () => $post('/account/look', ['look' => 'dark'], $nck)) === 'http:403');

	$r = $setLook('dark');
	$check('look: Dark -> 303 done=saved, stored', $r->status === 303
		&& $r->header('Location') === '/account/look?done=saved' && $lookDb($userId) === 'dark');
	$body = $get('/account/look', $nck, ['done' => 'saved'])->body();
	$check('look: Dark -> <html data-bs-theme="dark">, Dark ticked, "Saved."',
		$htmlTag($body) === '<html lang="en" data-bs-theme="dark">'
		&& preg_match('~value="dark"\s+checked~', $body) === 1 && str_contains($body, 'Saved.') && !str_contains($body, 'not chosen yet'));
	$check('look: on every page, not only this one',
		$htmlTag($get('/account/sessions', $nck)->body()) === '<html lang="en" data-bs-theme="dark">');
	$check('look: logged as look.changed on the person, none to dark', json_decode((string) $q(
		"SELECT details FROM activity_log WHERE account_id = :a AND action = 'look.changed' AND target_type = 'user' AND target_id = :u ORDER BY id DESC LIMIT 1",
		['a' => $accountId, 'u' => $userId]
	)->fetchColumn(), true) === ['from' => 'none', 'to' => 'dark']);

	$r = $setLook('dark');
	$check('look: the same again -> done=same, nothing logged',
		$r->header('Location') === '/account/look?done=same'
		&& (int) $q("SELECT COUNT(*) FROM activity_log WHERE account_id = :a AND action = 'look.changed'", ['a' => $accountId])->fetchColumn() === 1);

	$r = $setLook('light');
	$check('look: Light -> stored, <html data-bs-theme="light">', $lookDb($userId) === 'light'
		&& $htmlTag($get('/account/look', $nck)->body()) === '<html lang="en" data-bs-theme="light">');

	foreach (['Dark' => 'Dark', 'purple' => 'another word', '' => 'empty', 'light ' => 'a trailing space'] as $bad => $why)
		{
		$r = $setLook($bad);
		$check('look refused: ' . $why . ' -> 422, the message, nothing saved',
			$r->status === 422 && str_contains($r->body(), 'Choose Light, Dark or Same as my device.') && $lookDb($userId) === 'light');
		}
	$r = $setLook(null);
	$check('look refused: none sent -> 422, nothing saved', $r->status === 422 && $lookDb($userId) === 'light');
	$check('look refused: a list -> 400 (Request refuses it), nothing saved',
		$outcome(static fn () => $post('/account/look', ['_csrf' => $ns, 'look' => ['dark']], $nck)) === 'http:400'
		&& $lookDb($userId) === 'light');
	$check('look refused: the value is not printed back', !str_contains($setLook('<b>x')->body(), '&lt;b&gt;x'));

	$r = $setLook('device');
	$body = $get('/account/look', $nck)->body();
	$check('look: Same as my device -> stored as a choice, no attribute whatever the theme starts with', $lookDb($userId) === 'device'
		&& $htmlTag($body) === $plainHtml && preg_match('~value="device"\s+checked~', $body) === 1 && !str_contains($body, 'not chosen yet'));
	$check('look: the other person untouched throughout', $lookDb($user2) === null);
	$check('look: a visitor\'s page is as the theme starts', $htmlTag($get('/login', [])->body()) === $startHtml);

	// --- locked-out users (admins only) ---------------------------------------------------
	$check('lockouts: non-admin page -> 403',
		$outcome(static fn () => $get('/account/lockouts', $nck)) === 'http:403');
	$check('lockouts: non-admin unlock -> 403',
		$outcome(static fn () => $post('/account/lockouts/unlock', ['_csrf' => $ns, 'login_name' => 'x@y.local'], $nck))
		=== 'http:403');

	// B3: an admin is someone holding the Admin site role (security.manage).
	$q('INSERT INTO user_site_roles (account_id, user_id, role_id, created_at) VALUES (:a, :u, :r, NOW())',
		['a' => $accountId, 'u' => $userId, 'r' => $roleIds['admin']]);
	$check('lockouts: none locked', str_contains($get('/account/lockouts', $nck)->body(), 'No login names are locked right now.'));
	$check('lockouts: the reset limits named, one place and all together (finding 12)',
		(bool) preg_match('~may be sent 5 password-reset\s+links in 24 hours when asked from one place, and\s+20 when asked from many places together~', $get('/account/lockouts', $nck)->body()));
	$check('nav: admin sees the lockouts tab', str_contains($get('/account/sessions', $nck)->body(), 'href="/account/lockouts"'));

	for ($i = 1; $i <= 5; $i++)
		{
		$login('nobody.x@selftest.local', 'x');
		$login('other@selftest.local', 'x');
		}
	$login('almost@selftest.local', 'x');

	$body = $get('/account/lockouts', $nck)->body();
	$check('lockouts: both locked names listed, a single failure not',
		str_contains($body, 'nobody.x@selftest.local') && str_contains($body, 'other@selftest.local')
		&& !str_contains($body, 'almost@selftest.local'));
	$check('lockouts: unknown name marked, real user not', substr_count($body, 'No such user') === 1);
	$check('lockouts: time left and Unlock shown', str_contains($body, 'about 15 minutes')
		&& substr_count($body, '>Unlock</button>') === 2);

	$thr = new LoginThrottle($pdo, $tenant, $auth);
	$ln  = $thr->lockedNames();
	$check('lockouts: list agrees with the login check',
		count($ln) === 2 && $ln[0]['name'] === 'nobody.x@selftest.local' && $ln[0]['failures'] === 5
		&& abs($ln[0]['seconds'] - $thr->lockedForSeconds('nobody.x@selftest.local')) <= 1);

	$r = $post('/account/lockouts/unlock', ['_csrf' => $ns, 'login_name' => ' Other@Selftest.local '], $nck);
	$check('unlock: 303 done=unlocked, failures gone',
		$r->header('Location') === '/account/lockouts?done=unlocked' && $attempts('other@selftest.local') === 0);
	$check('unlock: that name may try again', str_contains($login('other@selftest.local', 'x')->body(), 'Wrong password.'));
	$r = $post('/account/lockouts/unlock', ['_csrf' => $ns, 'login_name' => 'almost-not@selftest.local'], $nck);
	$check('unlock: name not locked -> done=none', $r->header('Location') === '/account/lockouts?done=none');
	$check('unlock: other locks untouched', $thr->lockedForSeconds('nobody.x@selftest.local') > 0);

	// --- E2 security review 6c (R-A1): a check holds its name, so tries sent at once are looked at one by one ---
	$c2 = new Container();
	((require $basePath . '/core/services.php')($config))($c2);
	$pdo2   = $c2->get(\PDO::class);
	$held   = 'held.x@selftest.local';
	$isFree = static fn (): bool => (int) $pdo2->query('SELECT IS_FREE_LOCK(' . $pdo2->quote($thr->holdKey($held)) . ')')
		->fetchColumn() === 1;
	$check('hold: the lock name fits (64 characters at most) and names the account',
		strlen($thr->holdKey($held)) <= 64 && str_contains($thr->holdKey($held), '-' . $accountId . '-'));
	$check('hold: a check of an unlocked name answers 0 and holds it', $thr->checkAndHold($held) === 0 && !$isFree());
	$thr->recordFailure($held, '192.0.2.9');
	$check('hold: recording the failure lets it go', $isFree() && $attempts($held) === 1);
	$thr->checkAndHold($held);
	$thr->clear($held);
	$check('hold: clearing lets it go', $isFree() && $attempts($held) === 0);
	$pdo2->query('SELECT GET_LOCK(' . $pdo2->quote($thr->holdKey($held)) . ', 0)')->fetchColumn();
	$t0 = microtime(true);
	$busy = $thr->checkAndHold($held, 1);
	$check('hold: a second check waits, then answers locked for a minute without a record',
		$busy === 60 && microtime(true) - $t0 >= 0.9 && $attempts($held) === 0, (string) $busy);
	$pdo2->query('SELECT RELEASE_LOCK(' . $pdo2->quote($thr->holdKey($held)) . ')')->fetchColumn();
	$check('hold: once the other lets go, the check holds it', $thr->checkAndHold($held, 1) === 0 && !$isFree());
	$thr->clear($held);
	$check('hold: a wrong login through the page leaves the name free', str_contains($login($held, 'x')->body(), 'No account uses')
		&& $isFree() && $attempts($held) === 1);
	$thr->clear($held);
	unset($pdo2, $c2);

	// --- bin/set-password.php, as a real process --------------------------------------------
	$cli = static function (array $args, string $stdin) use ($basePath): array
		{
		$proc = proc_open(
			[PHP_BINARY, '-d', 'opcache.enable_cli=0', $basePath . '/bin/set-password.php', ...$args],
			[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
		);

		if (!is_resource($proc))
			{
			return [-1, '', 'proc_open failed'];
			}

		fwrite($pipes[0], $stdin);
		fclose($pipes[0]);
		$out = (string) stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		$err = (string) stream_get_contents($pipes[2]);
		fclose($pipes[2]);

		return [proc_close($proc), $out, $err];
		};

	$acct = '--account=' . $slug;

	[$code, , $err] = $cli([$tname, $acct], "short\n");
	$check('set-password: policy refusal (exit 1)', $code === 1 && str_contains($err, 'Password refused'));
	[$code, , $err] = $cli(['ghost@selftest.local', $acct], "Whatever-Long-771q\n");
	$check('set-password: unknown user (exit 1)', $code === 1 && str_contains($err, 'No user has the login name'));
	[$code] = $cli([$tname, '--account=no-such-slug-' . bin2hex(random_bytes(3))], "x\n");
	$check('set-password: unknown account (exit 2)', $code === 2);
	$check('set-password: refusals changed nothing', PasswordHasher::verify($pw, $storedHash()));

	$login($tname, 'wrong once');
	$cliPw = 'Copper-Lantern-5518k';
	[$code, $out] = $cli(['  ' . strtoupper($tname) . ' ', $acct], $cliPw . "\r\n");
	$check('set-password: set (exit 0)', $code === 0 && str_contains($out, 'Password set for ' . $tname));
	$check('set-password: stored, CR/LF stripped', PasswordHasher::verify($cliPw, $storedHash()));
	$check('set-password: every login ended, lockout cleared',
		$loginsOf($userId) === 0 && $attempts($tname) === 0 && $rowCount($theirs->record->id) === 1);
	$check('set-password: new password logs in', $login($tname, $cliPw)->status === 303);
	}
catch (\Throwable $e)
	{
	$fail[] = 'unexpected ' . get_class($e) . ': ' . $e->getMessage()
		. ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
	}
finally
	{
	// Remove everything the test made, children first (the tenant foreign
	// keys have no ON DELETE).
	if ($accountId > 0)
		{
		foreach (['passkey_challenges', 'passkeys', 'login_attempts', 'sessions', 'email_tokens', 'reset_requests', 'mail_queue', 'users'] as $t)
			{
			$pdo->prepare("DELETE FROM `{$t}` WHERE account_id = :a")->execute(['a' => $accountId]);
			}
		require_once dirname(__DIR__) . '/tests/throwaway-accounts.php';
		bfm_selftest_purge($pdo, $accountId);
		$pdo->prepare('DELETE FROM accounts WHERE id = :a AND slug = :s')->execute(['a' => $accountId, 's' => $slug]);

		$left = (int) $pdo->query("SELECT COUNT(*) FROM accounts WHERE slug LIKE 'selftest-%'")->fetchColumn();
		$check('cleanup: no throwaway accounts left', $left === 0);
		}
	}

// ===========================================================================
// Report
// ===========================================================================
echo "auth-selftest: {$ok} passed, " . count($fail) . " failed\n";
foreach ($fail as $f)
	{
	echo "  FAIL: {$f}\n";
	}

exit($fail === [] ? 0 : 1);
