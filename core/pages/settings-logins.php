<?php
declare(strict_types=1);

/**
 * The Logins tab (C8-BUILDPLAN.md section 3, Q16 A), beside General, Files
 * and File kinds in the Access area. Inside RequireLogin; settings.manage,
 * checked by Deps::settings() before anything is read or changed (403).
 *
 *   GET  /admin/settings/logins     how long logins last, the lockout,   settings_logins
 *                                   how long emailed links work
 *   POST /admin/settings/logins     save: every value checked first;     settings_logins_save
 *                                   one refused saves nothing
 *
 * A login keeps the idle limit it started under (sessions.idle_minutes),
 * so lowering a number here ends no login already running; the page says
 * so. After a change the POST redirects (303) with ?done=<code>, one of a
 * fixed set of messages. A refusal shows the page again with what was
 * typed and each box's reason (422).
 */

use Bfm\Core\Deps;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Settings\SettingsRefused;

if (!function_exists('settings_logins_groups'))
	{
	/**
	 * The tab's boxes, in order, by section. Every auth.* setting is in
	 * exactly one; c8-selftest checks none is left out.
	 *
	 * @return array<string, array{about:string, keys:list<string>}>
	 */
	function settings_logins_groups(): array
		{
		return [
			'How long a login lasts' => [
				'about' => 'The login form offers three lengths. A login keeps the limits it started with: lowering a number here ends no login already running.',
				'keys'  => ['auth.browser_idle_hours', 'auth.fixed_days', 'auth.allow_indefinite', 'auth.idle_days'],
				],
			'Wrong passwords' => [
				'about' => 'Locks one login name, not a computer: someone guessing cannot lock out everyone. An administrator can unlock a name on the Locked-out users page.',
				'keys'  => ['auth.lockout_attempts', 'auth.lockout_window_min', 'auth.lockout_minutes'],
				],
			'Links sent by mail' => [
				'about' => 'Each link works once. A shorter life is safer if a mailbox is read by someone else.',
				'keys'  => ['auth.reset_link_minutes', 'auth.reset_requests_per_day', 'auth.contact_confirm_hours', 'auth.contact_undo_days', 'auth.invite_days'],
				],
			];
		}
	}

if (!function_exists('settings_logins'))
	{
	function settings_logins(Request $request, Deps $deps): Response
		{
		return settings_logins_page($request, $deps, null, [], []);
		}
	}

if (!function_exists('settings_logins_page'))
	{
	/**
	 * @param array<string,string> $typed  setting key => what was typed, kept after a refusal
	 * @param array<string,string> $fields setting key => its refusal
	 */
	function settings_logins_page(Request $request, Deps $deps, ?string $error, array $typed, array $fields): Response
		{
		// all() checks settings.manage before anything is read (403).
		$byKey = [];

		foreach ($deps->settings()->all() as $s)
			{
			$byKey[$s['key']] = $s;
			}

		$sections = [];

		foreach (settings_logins_groups() as $title => $g)
			{
			$rows = [];

			foreach ($g['keys'] as $key)
				{
				$s      = $byKey[$key];
				$rows[] = $s + [
					'id'    => 'set-' . str_replace(['.', '_'], '-', $key),
					'typed' => $typed[$key] ?? (string) $s['value'],
					'error' => $fields[$key] ?? null,
					'isOn'  => ($typed[$key] ?? (string) $s['value']) === '1',
					];
				}

			$sections[] = ['title' => $title, 'about' => $g['about'], 'rows' => $rows];
			}

		$authBlock = false;

		foreach ($deps->accountSettings()->serverFacts() as $f)
			{
			$authBlock = $authBlock || $f['key'] === "'auth'";
			}

		$response = Response::html($deps->view()->render('admin/settings-logins', [
			'tab'       => 'logins',
			'notice'    => $error === null ? settings_logins_notice($request) : null,
			'error'     => $error,
			'sections'  => $sections,
			'authBlock' => $authBlock,
			]));

		return $error === null ? $response : $response->withStatus(422);
		}
	}

if (!function_exists('settings_logins_save'))
	{
	/**
	 * Only keys the tab lists are read from the form, so a made-up key is
	 * ignored, not an error. An on/off box sends "0" from a hidden field
	 * before it, and "1" when ticked.
	 */
	function settings_logins_save(Request $request, Deps $deps): Response
		{
		$posted = $request->postArray('settings');
		$typed  = [];

		foreach (settings_logins_groups() as $g)
			{
			foreach ($g['keys'] as $key)
				{
				if (is_string($posted[$key] ?? null))
					{
					$typed[$key] = $posted[$key];
					}
				}
			}

		try
			{
			$changed = $deps->settings()->setMany($typed);
			}
		catch (SettingsRefused $e)
			{
			return settings_logins_page($request, $deps, $e->getMessage(), $typed, $e->fields);
			}

		return Response::redirect('/admin/settings/logins?done=' . ($changed === [] ? 'same' : 'saved'));
		}
	}

if (!function_exists('settings_logins_notice'))
	{
	function settings_logins_notice(Request $request): ?string
		{
		return match ($request->query('done'))
			{
			'saved' => 'Saved. New logins use these values; logins already running keep theirs.',
			'same'  => 'Nothing had changed.',
			default => null,
			};
		}
	}
