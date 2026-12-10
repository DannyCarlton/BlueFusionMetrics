<?php
declare(strict_types=1);

/**
 * The Mail and Search tabs (C8-BUILDPLAN.md section 9, Q20 A, Q21 A), beside
 * General, Logins, Files and File kinds in the Access area. Inside
 * RequireLogin; settings.manage, checked by Deps::siteAdmin() before
 * anything is read or changed (403).
 *
 *   GET  /admin/settings/mail                 the account's mail, failed     settings_mail
 *                                             first, then newest; 50 a page
 *   POST /admin/settings/mail/{id}/resend     Send again (a failed one)      settings_mail_resend
 *   GET  /admin/settings/search               the search list's state        settings_search
 *   POST /admin/settings/search/rebuild       Rebuild (the background        settings_search_rebuild
 *                                             build does the work)
 *
 * After a change each POST redirects (303) with ?done=<code>, one of a fixed
 * set of messages.
 */

use Bfm\Core\Deps;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;

if (!function_exists('settings_mail_time'))
	{
	/** Unix seconds in the reader's zone, as the People pages show times. */
	function settings_mail_time(int $unix, string $zone): string
		{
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

if (!function_exists('settings_mail'))
	{
	function settings_mail(Request $request, Deps $deps): Response
		{
		$data = $deps->siteAdmin()->mailPage((int) ($request->queryInt('page') ?? 1));
		$zone = $data['zone'];
		$view = static fn (array $r): array => $r + [
			'when'     => settings_mail_time($r['created'], $zone),
			'sentWhen' => $r['sent'] === null ? null : settings_mail_time($r['sent'], $zone),
			];

		return Response::html($deps->view()->render('admin/settings-mail', [
			'tab'      => 'mail',
			'notice'   => match ($request->query('done'))
				{
				'resent' => 'Put back in the queue. It goes out within a minute or so.',
				'gone'   => 'That mail can no longer be sent again: it is not a failed mail any more, or its text is no longer kept.',
				default  => null,
				},
			'failed'   => array_map($view, $data['failed']),
			'rows'     => array_map($view, $data['rows']),
			'total'    => $data['total'],
			'page'     => $data['page'],
			'pages'    => $data['pages'],
			'prevUrl'  => $data['page'] > 1 ? '/admin/settings/mail?page=' . ($data['page'] - 1) : null,
			'nextUrl'  => $data['page'] < $data['pages'] ? '/admin/settings/mail?page=' . ($data['page'] + 1) : null,
			'counts'   => $data['counts'],
			'keptDays' => $data['keptDays'],
			'mailOn'   => $data['mailOn'],
			'zone'     => $zone,
			]));
		}
	}

if (!function_exists('settings_mail_resend'))
	{
	function settings_mail_resend(Request $request, Deps $deps): Response
		{
		$ok = $deps->siteAdmin()->resend((int) $request->route('id', '0'));

		return Response::redirect('/admin/settings/mail?done=' . ($ok ? 'resent' : 'gone'));
		}
	}

if (!function_exists('settings_search'))
	{
	function settings_search(Request $request, Deps $deps): Response
		{
		$s = $deps->siteAdmin()->searchView();

		return Response::html($deps->view()->render('admin/settings-search', [
			'tab'    => 'search',
			'notice' => match ($request->query('done'))
				{
				'rebuild' => 'Asked for. The background build starts over within a minute and works through the site a little each minute. Search keeps working meanwhile, from the list as it is.',
				'busy'    => 'The background build is working on the search list right now. Try again in a minute.',
				default   => null,
				},
			's'      => $s,
			]));
		}
	}

if (!function_exists('settings_search_rebuild'))
	{
	function settings_search_rebuild(Request $request, Deps $deps): Response
		{
		return Response::redirect('/admin/settings/search?done=' . ($deps->siteAdmin()->rebuild() ? 'rebuild' : 'busy'));
		}
	}
