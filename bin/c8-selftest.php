<?php
declare(strict_types=1);

/**
 * C8 self-test (C8-BUILDPLAN.md section 11): settings and admin.
 *
 * Built up through the Parts; sections so far (Part 1):
 *   S  the settings without the database: every auth.* setting is on the
 *      Logins tab exactly once; on/off values take only 0 and 1; the
 *      ranges keep a lockout that locks; AuthConfig from settings with
 *      nothing stored is B1's defaults; the cleanup keeps failed-password
 *      rows as long as the longest lock allowed
 *   A  the people actions in the action list (security entries) and in
 *      search-actions.php
 *   M L ST G P  against the database in a throwaway account
 *      (tests/c8-people.php): migration 0015's shape; logins keep the idle
 *      limit they started under; the Logins tab's saving (all or nothing,
 *      logged, settings.manage); the General tab (site name and zone);
 *      the people core (add, change, switch off and on, the Q7 rule, not
 *      while acting for someone, the last Owner)
 *   Part 2 (tests/c8-people-2.php): IN invitations, JN joining, MC choose
 *      your own password, AP Add to projects, LI the list and a person's
 *      page, PW Set a password and End all logins (and the person
 *      responsible), RS reset link, CT contact address, OW Owners, LK
 *      Responsible for, PK passkeys, PG the pages render, AC actions
 *   Part 3 (tests/c8-people-3.php): RD Remove personal details (the log
 *      scrub included), NB the new-browser warning, AC actions;
 *      (tests/c8-tabs.php) MT the Mail tab, ST the Search tab;
 *      (tests/c8-person-page.php) PE a person's page, NL name links;
 *      (tests/c8-tools.php) TL the tools on PeopleService, RL the resend
 *      limit
 *   M3 Part 6d (tests/c8-look.php): LA LB two accounts choosing their
 *      looks differently (theme, accent color, logo), each reaching only
 *      its own pages
 *
 *   php bin\c8-selftest.php
 */

if (PHP_SAPI !== 'cli')
	{
	http_response_code(403);
	exit("c8-selftest is CLI only.\n");
	}

$basePath = dirname(__DIR__);
require $basePath . '/core/bootstrap.php';
require_once $basePath . '/core/pages/settings-logins.php';

// Cookie names (AuthCookies), as every self-test that logs in: Part 3's
// new-browser check reads the browser cookie at an invitation's login.
\Bfm\Core\Auth\AuthCookies::configure(bfm_config());

use Bfm\Core\Auth\AuthConfig;
use Bfm\Core\Cron\CleanupJob;
use Bfm\Core\Log\Actions;
use Bfm\Core\Settings\Settings;

$started = microtime(true);
$pass    = 0;
$fail    = 0;

$check = static function (string $name, bool $ok, string $detail = '') use (&$pass, &$fail): void
	{
	if ($ok)
		{
		$pass++;
		return;
		}

	$fail++;
	echo '  FAIL  ' . $name . ($detail !== '' ? "  ({$detail})" : '') . "\n";
	};

$throws = static function (callable $fn, string $class): bool
	{
	try
		{
		$fn();
		}
	catch (\Throwable $e)
		{
		return $e instanceof $class;
		}

	return false;
	};

// ------------------------------------------------------------------ S

$authKeys = array_values(array_filter(array_keys(Settings::DEFINITIONS), static fn (string $k): bool => str_starts_with($k, 'auth.')));
$onTab    = [];

foreach (settings_logins_groups() as $g)
	{
	foreach ($g['keys'] as $k)
		{
		$onTab[] = $k;
		}
	}

$check('S every auth.* setting is on the Logins tab', array_diff($authKeys, $onTab) === [], implode(',', array_diff($authKeys, $onTab)));
$check('S the Logins tab names only real settings, each once', array_diff($onTab, $authKeys) === [] && count($onTab) === count(array_unique($onTab)));
$check('S twelve login settings (eleven from config.php, invite_days new)', count($authKeys) === 12, (string) count($authKeys));

$check('S on/off: 0 and 1 only', Settings::check('auth.allow_indefinite', '1') === 1 && Settings::check('auth.allow_indefinite', '0') === 0
	&& Settings::check('auth.allow_indefinite', '2') === null && Settings::check('auth.allow_indefinite', 'yes') === null);
$check('S on/off: a type the definitions name', Settings::DEFINITIONS['auth.allow_indefinite'][0] === 'bool');
$check('S whole numbers: inside the range only', Settings::check('auth.lockout_attempts', '3') === 3 && Settings::check('auth.lockout_attempts', '2') === null
	&& Settings::check('auth.lockout_attempts', '21') === null && Settings::check('auth.fixed_days', '91') === null);
$check('S a lockout that locks: at most 20 wrong tries, at least 3 minutes locked',
	Settings::DEFINITIONS['auth.lockout_attempts'][2] === 20 && Settings::DEFINITIONS['auth.lockout_minutes'][1] === 3);
$check('S the cleanup keeps failed passwords as long as the longest lock allowed',
	CleanupJob::ATTEMPTS_KEPT_MINUTES >= Settings::DEFINITIONS['auth.lockout_window_min'][2] + Settings::DEFINITIONS['auth.lockout_minutes'][2]);

$defaults = [];

foreach (['browser_idle_hours', 'fixed_days', 'idle_days', 'lockout_attempts', 'lockout_window_min', 'lockout_minutes',
	'reset_link_minutes', 'reset_requests_per_day', 'contact_confirm_hours', 'contact_undo_days', 'invite_days', 'allow_indefinite'] as $k)
	{
	$defaults[$k] = Settings::DEFINITIONS['auth.' . $k][3];
	}

$c0 = AuthConfig::fromConfig([]);
$check('S the settings start where B1 and B2 did', $defaults === [
	'browser_idle_hours' => $c0->browserIdleHours, 'fixed_days' => $c0->fixedDays, 'idle_days' => $c0->idleDays,
	'lockout_attempts' => $c0->lockoutAttempts, 'lockout_window_min' => $c0->lockoutWindowMin, 'lockout_minutes' => $c0->lockoutMinutes,
	'reset_link_minutes' => $c0->resetLinkMinutes, 'reset_requests_per_day' => $c0->resetRequestsPerDay,
	'contact_confirm_hours' => $c0->contactConfirmHours, 'contact_undo_days' => $c0->contactUndoDays, 'invite_days' => 7,
	'allow_indefinite' => $c0->allowIndefinite ? 1 : 0,
	], json_encode($defaults));

$unbound = new \Bfm\Core\Container();
((require $basePath . '/core/services.php')(bfm_config()))($unbound);
$check('S no account bound (a test, the logged-out middleware): the built-in values, no refusal',
	$unbound->get(AuthConfig::class) == AuthConfig::fromConfig([]));
$check('S AuthConfig is made fresh each time (a value from before binding is never reused)',
	$unbound->get(AuthConfig::class) !== $unbound->get(AuthConfig::class));

$check('S a config.php auth block is noticed only when it holds something',
	!AuthConfig::configBlockPresent([]) && !AuthConfig::configBlockPresent(['auth' => []]) && AuthConfig::configBlockPresent(['auth' => ['fixed_days' => 7]]));

// ------------------------------------------------------------------ A

$actions = new Actions();
$list    = require $basePath . '/core/Log/action-list.php';
$search  = require $basePath . '/core/Search/search-actions.php';

foreach (['user.created', 'user.changed', 'user.switched_off', 'user.switched_on', 'user.invited', 'user.invite_resent', 'user.joined',
	'user.password_set', 'user.reset_sent', 'user.logins_ended', 'user.contact_set', 'user_link.copies_set', 'user.details_removed', 'mail.resent', 'search.rebuild_asked'] as $a)
	{
	$check("A {$a}: declared, admin, a security entry", isset($list[$a]) && $list[$a][1] === false && $list[$a][2] === true);
	$check("A {$a}: named in search-actions.php", ($search[$a] ?? null) === 'none');
	}

$check('A setting.changed is a security entry (the Logins and General tabs log it)', ($list['setting.changed'][2] ?? false) === true);

// ------------------------------------------------------------------ DB

require $basePath . '/tests/c8-people.php';
require $basePath . '/tests/c8-people-2.php';
require $basePath . '/tests/c8-people-3.php';
require $basePath . '/tests/c8-tabs.php';
require $basePath . '/tests/c8-person-page.php';
require $basePath . '/tests/c8-tools.php';
require $basePath . '/tests/c8-look.php';

$secs = round(microtime(true) - $started, 1);
echo 'c8-selftest (PHP ' . PHP_VERSION . "): {$pass} passed, {$fail} failed, {$secs} s\n";
exit($fail === 0 ? 0 : 1);
