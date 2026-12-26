<?php
declare(strict_types=1);

/**
 * Access > Updates (UPD Part 2; UPD-QUESTIONS-PROPOSED.md, Answers). Inside
 * RequireLogin; for an Owner of the site's first account, checked by
 * Deps::updates() before anything is read or changed (404 to anyone else).
 *
 *   GET  /admin/updates         the version in use, the newer one if there   updates_index
 *                               is one, what changed, whether this site
 *                               can take it, and the switch
 *   POST /admin/updates/check   Check now; sent by form-send.js, which      updates_check
 *                               asks for JSON and shows that it waits
 *   POST /admin/updates/install the Owner's password: begins the update      updates_install
 *                               (UPD Part 4); from then on every request
 *                               goes to UpdateScreen until it is done
 *   POST /admin/updates/back    the Owner's password: puts back the backup  updates_back
 *                               the last update made (UPD Part 5)
 *   POST /admin/updates/switch  look once a day, or not; install small      updates_switch
 *                               fixes by themselves, or not (Part 6)
 *
 * After a change each POST redirects (303) with ?done=<code>, one of a fixed
 * set of messages.
 */

use Bfm\Core\Deps;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Text\Markdown;
use Bfm\Core\Update\UpdateRefused;
use Bfm\Core\Update\UpdateScreen;

if (!function_exists('updates_time'))
	{
	function updates_time(?int $unix, string $zone): ?string
		{
		if ($unix === null)
			{
			return null;
			}

		try
			{
			$tz = new \DateTimeZone($zone);
			}
		catch (\Exception)
			{
			$tz = new \DateTimeZone('UTC');
			}

		return (new \DateTimeImmutable('@' . $unix))->setTimezone($tz)->format('M j, Y g:i A');
		}
	}

if (!function_exists('updates_index'))
	{
	/** @param ?array{message:string, password:bool, back:bool} $refused why Install, or going back, was refused */
	function updates_index(Request $request, Deps $deps, ?array $refused = null): Response
		{
		$u   = $deps->updates()->page();
		$new = $u['new'];

		if ($new !== null)
			{
			$new['notesHtml'] = Markdown::toHtml($new['notes']);
			$new['day']       = (new \DateTimeImmutable($new['released'] . ' 00:00:00', new \DateTimeZone('UTC')))->format('M j, Y');
			}

		return Response::html($deps->view()->render('admin/updates', [
			'tab'     => 'updates',
			'notice'  => match ($request->query('done'))
				{
				'looked' => $new !== null ? 'Looked just now: there is a newer version.' : ($u['newest'] ? 'Looked just now: this is the newest version.' : null),
				'on'       => 'Saved. The site looks for a new version once a day.',
				'off'      => 'Saved. The site no longer looks by itself. Check now still works.',
				'auto-on'  => 'Saved. Small fixes are installed by themselves at night, and the Owners get an email each time.',
				'auto-off' => 'Saved. Every new version waits for an Owner to install it.',
				'saved'    => 'Saved.',
				'same'     => 'Nothing had changed.',
				default  => null,
				},
			'version' => $u['version'],
			'newest'  => $u['newest'],
			'new'     => $new,
			'isOn'    => $u['on'],
			'isAuto'  => $u['auto'],
			'looked'  => updates_time($u['at'], $u['zone']),
			'good'    => updates_time($u['good'], $u['zone']),
			'problem' => $u['problem'],
			'last'    => updates_last($u['last'], $u['zone']),
			'refused' => $refused,
			'back'    => $u['back'] === null ? null : $u['back'] + ['day' => updates_time($u['back']['when'], $u['zone'])],
			]), $refused === null ? 200 : 422);
		}
	}

if (!function_exists('updates_last'))
	{
	/** How the last update ended: a failure until the next one, a success for a week. */
	function updates_last(?array $last, string $zone): ?array
		{
		if ($last === null || ($last['ok'] && $last['ended'] < time() - 604800))
			{
			return null;
			}

		return $last + ['when' => updates_time($last['ended'], $zone)];
		}
	}

if (!function_exists('updates_install'))
	{
	function updates_install(Request $request, Deps $deps): Response
		{
		try
			{
			$token = $deps->updates()->install((string) $request->post('version'), (string) $request->post('current_password'), $request->clientIp());
			}
		catch (UpdateRefused $e)
			{
			return updates_index($request, $deps, ['message' => $e->getMessage(), 'password' => $e->getCode() === 1, 'back' => false]);
			}

		return updates_closed($request, $token);
		}
	}

if (!function_exists('updates_back'))
	{
	function updates_back(Request $request, Deps $deps): Response
		{
		try
			{
			$token = $deps->updates()->goBack((string) $request->post('version'), (string) $request->post('current_password'), $request->clientIp());
			}
		catch (UpdateRefused $e)
			{
			return updates_index($request, $deps, ['message' => $e->getMessage(), 'password' => $e->getCode() === 1, 'back' => true]);
			}

		return updates_closed($request, $token);
		}
	}

if (!function_exists('updates_closed'))
	{
	function updates_closed(Request $request, string $token): Response
		{
		// Every request is UpdateScreen's now; the cookie tells it who may see the steps.
		return Response::redirect('/admin/updates')->withCookie(UpdateScreen::COOKIE, $token, [
			'path'     => $request->basePath() . '/',
			'secure'   => $request->isSecure(),
			'httponly' => true,
			'samesite' => 'Strict',
			]);
		}
	}

if (!function_exists('updates_check'))
	{
	function updates_check(Request $request, Deps $deps): Response
		{
		// A slow look takes UpdateChecker::SECONDS, and on Windows PHP counts the waiting too. Where there is no limit, none is set.
		if ((int) ini_get('max_execution_time') > 0)
			{
			@set_time_limit(60);
			}

		// A look that failed needs no message of its own: the page shows why.
		$to = '/admin/updates' . ($deps->updates()->checkNow() ? '?done=looked' : '');

		return str_contains((string) $request->header('Accept'), 'application/json')
			? Response::json(['ok' => true, 'redirect' => $to])
			: Response::redirect($to);
		}
	}

if (!function_exists('updates_switch'))
	{
	function updates_switch(Request $request, Deps $deps): Response
		{
		$on      = $request->post('check') === '1';
		$auto    = $request->post('auto') === '1';
		$changed = $deps->updates()->setSwitches($on, $auto);

		return Response::redirect('/admin/updates?done=' . match ($changed)
			{
			[]                 => 'same',
			['updates.check']  => $on ? 'on' : 'off',
			['updates.auto']   => $auto ? 'auto-on' : 'auto-off',
			default            => 'saved',
			});
		}
	}
