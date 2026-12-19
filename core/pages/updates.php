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
 *   POST /admin/updates/check   Check now                                    updates_check
 *   POST /admin/updates/switch  look once a day, or not                      updates_switch
 *
 * After a change each POST redirects (303) with ?done=<code>, one of a fixed
 * set of messages.
 */

use Bfm\Core\Deps;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Text\Markdown;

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
	function updates_index(Request $request, Deps $deps): Response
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
				'on'     => 'Saved. The site looks for a new version once a day.',
				'off'    => 'Saved. The site no longer looks by itself. Check now still works.',
				'same'   => 'Nothing had changed.',
				default  => null,
				},
			'version' => $u['version'],
			'newest'  => $u['newest'],
			'new'     => $new,
			'isOn'    => $u['on'],
			'looked'  => updates_time($u['at'], $u['zone']),
			'good'    => updates_time($u['good'], $u['zone']),
			'problem' => $u['problem'],
			]));
		}
	}

if (!function_exists('updates_check'))
	{
	function updates_check(Request $request, Deps $deps): Response
		{
		// A look that failed needs no message of its own: the page shows why.
		return Response::redirect('/admin/updates' . ($deps->updates()->checkNow() ? '?done=looked' : ''));
		}
	}

if (!function_exists('updates_switch'))
	{
	function updates_switch(Request $request, Deps $deps): Response
		{
		$on = $request->post('check') === '1';

		return Response::redirect('/admin/updates?done=' . ($deps->updates()->setOn($on) ? ($on ? 'on' : 'off') : 'same'));
		}
	}
