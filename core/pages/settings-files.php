<?php
declare(strict_types=1);

/**
 * The Files settings pages (C4-BUILDPLAN.md section 9, build step 15),
 * tabs of the Access area beside the general Settings page. All inside
 * RequireLogin; settings.manage, checked by Deps::fileSettings() before
 * anything is read or changed (403).
 *
 *   GET  /admin/settings/files                    the four files.* settings,   settings_files
 *                                                 with what this server allows,
 *                                                 space in use, the scanner
 *   POST /admin/settings/files                    save (all checked first)     settings_files_save
 *
 *   GET  /admin/settings/file-kinds               starting kinds, added kinds, settings_file_kinds
 *                                                 the warning list, the refuse
 *                                                 list
 *   POST /admin/settings/file-kinds/starting      which starting kinds are on  settings_file_kinds_starting
 *   GET  /admin/settings/file-kinds/add?kind=     the warning and the second   settings_file_kind_add_form
 *                                                 confirm (or a plain confirm)
 *   POST /admin/settings/file-kinds/add           add: a warning-list kind     settings_file_kind_add
 *                                                 shows the warning first;
 *                                                 confirm=1 (the tick box)
 *                                                 adds it
 *   POST /admin/settings/file-kinds/remove        remove an added kind         settings_file_kind_remove
 *
 * After a change each POST redirects (303) with ?done=<code>; the code
 * picks one of a fixed set of messages; nothing from the address is
 * printed. A refusal shows the page again with what was typed.
 */

use Bfm\Core\Deps;
use Bfm\Core\Files\FileRefused;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;

// ================================================================ Files

if (!function_exists('settings_files'))
	{
	function settings_files(Request $request, Deps $deps): Response
		{
		return settings_files_page($request, $deps, null, [], []);
		}
	}

if (!function_exists('settings_files_page'))
	{
	/**
	 * @param array<string,string> $typed  setting key => what was typed, kept after a refusal
	 * @param array<string,string> $fields setting key => its refusal
	 */
	function settings_files_page(Request $request, Deps $deps, ?string $error, array $typed, array $fields): Response
		{
		// overview() checks settings.manage before anything is read (403).
		$o = $deps->fileSettings()->overview();

		$value = static fn (string $key): string => $typed[$key] ?? (string) $o['values'][$key];

		return Response::html($deps->view()->render('admin/settings-files', [
			'tab'      => 'files',
			'notice'   => $error === null ? settings_files_notice($request, [
				'saved' => 'Saved.',
				'same'  => 'Nothing had changed.',
				]) : null,
			'error'    => $error,
			'fields'   => $fields,
			'o'        => $o,
			'maxMb'    => $value('files.max_mb'),
			'totalMb'  => $value('files.site_total_mb'),
			'linksOn'  => $value('files.links_on') === '1',
			'linkDays' => $value('files.link_days'),
			]));
		}
	}

if (!function_exists('settings_files_save'))
	{
	function settings_files_save(Request $request, Deps $deps): Response
		{
		$posted = [];

		foreach (['files.max_mb' => 'max_mb', 'files.site_total_mb' => 'site_total_mb', 'files.links_on' => 'links_on', 'files.link_days' => 'link_days'] as $key => $field)
			{
			$v = $request->post($field);

			if (is_string($v))
				{
				$posted[$key] = $v;
				}
			}

		try
			{
			$changed = $deps->fileSettings()->save($posted);
			}
		catch (FileRefused $e)
			{
			return settings_files_page($request, $deps, $e->getMessage(), $posted, $e->fields);
			}

		return Response::redirect('/admin/settings/files?done=' . ($changed === [] ? 'same' : 'saved'));
		}
	}

// =========================================================== File kinds

if (!function_exists('settings_file_kinds'))
	{
	function settings_file_kinds(Request $request, Deps $deps): Response
		{
		return settings_file_kinds_page($request, $deps, null, '');
		}
	}

if (!function_exists('settings_file_kinds_page'))
	{
	function settings_file_kinds_page(Request $request, Deps $deps, ?string $error, string $typed): Response
		{
		// kinds() checks settings.manage before anything is read (403).
		$k = $deps->fileSettings()->kinds();

		return Response::html($deps->view()->render('admin/settings-file-kinds', [
			'tab'    => 'file-kinds',
			'notice' => $error === null ? settings_files_notice($request, [
				'switched' => 'Saved. Files already uploaded are not changed.', // word: computer files of a kind
				'same'     => 'Nothing had changed.',
				'added'    => 'Added. Files of that kind can be uploaded now.', // word: computer files of a kind
				'removed'  => 'Removed. Files of that kind can no longer be uploaded; those already uploaded stay.', // word: computer files of a kind
				]) : null,
			'error'  => $error,
			'typed'  => $typed,
			'k'      => $k,
			]));
		}
	}

if (!function_exists('settings_file_kinds_starting'))
	{
	function settings_file_kinds_starting(Request $request, Deps $deps): Response
		{
		$change = $deps->fileSettings()->setStarting($request->postArray('on'));

		return Response::redirect('/admin/settings/file-kinds?done=' . ($change['off'] === [] && $change['on'] === [] ? 'same' : 'switched'));
		}
	}

if (!function_exists('settings_file_kind_add_form'))
	{
	function settings_file_kind_add_form(Request $request, Deps $deps): Response
		{
		$typed = (string) $request->query('kind', '');
		$plan  = $deps->fileSettings()->planAdd($typed);

		if (!in_array($plan['state'], ['warning', 'plain'], true) || $plan['already'])
			{
			return settings_file_kinds_page($request, $deps, settings_file_kind_not_addable($plan), $typed);
			}

		return settings_file_kind_confirm($deps, $plan, null);
		}
	}

if (!function_exists('settings_file_kind_add'))
	{
	/**
	 * Without confirm=1, a warning-list kind shows the warning page; with
	 * it (the tick box), it is added. A plain kind is added at once.
	 */
	function settings_file_kind_add(Request $request, Deps $deps): Response
		{
		$typed     = (string) $request->post('kind', '');
		$confirmed = $request->post('confirm') === '1';
		$asked     = $request->post('step') === 'confirm';
		$settings  = $deps->fileSettings();
		$plan      = $settings->planAdd($typed);

		if (!in_array($plan['state'], ['warning', 'plain'], true) || $plan['already'])
			{
			return settings_file_kind_add_refused($request, $deps, settings_file_kind_not_addable($plan), $typed);
			}

		if ($plan['state'] === 'warning' && !$confirmed)
			{
			// First time: the warning. From the warning page without the
			// tick: the warning again, saying what is missing.
			return settings_file_kind_confirm($deps, $plan, $asked ? 'Tick the box to confirm you have read the warning, or cancel.' : null);
			}

		try
			{
			$settings->add($typed, $confirmed);
			}
		catch (FileRefused $e)
			{
			return settings_file_kind_add_refused($request, $deps, $e->getMessage(), $typed);
			}

		return Response::redirect('/admin/settings/file-kinds?done=added');
		}
	}

if (!function_exists('settings_file_kind_remove'))
	{
	function settings_file_kind_remove(Request $request, Deps $deps): Response
		{
		try
			{
			$deps->fileSettings()->remove((string) $request->post('kind', ''));
			}
		catch (FileRefused $e)
			{
			return settings_file_kind_add_refused($request, $deps, $e->getMessage(), '');
			}

		return Response::redirect('/admin/settings/file-kinds?done=removed');
		}
	}

if (!function_exists('settings_file_kind_confirm'))
	{
	/**
	 * @param array{state:string, key:string, label:string, reason:string, already:bool} $plan
	 */
	function settings_file_kind_confirm(Deps $deps, array $plan, ?string $error): Response
		{
		return Response::html($deps->view()->render('admin/settings-file-kind-add', [
			'tab'     => 'file-kinds',
			'plan'    => $plan,
			'warning' => $plan['state'] === 'warning',
			'error'   => $error,
			]));
		}
	}

if (!function_exists('settings_file_kind_add_refused'))
	{
	/** The File kinds page with a refusal, as a GET would show it. */
	function settings_file_kind_add_refused(Request $request, Deps $deps, string $error, string $typed): Response
		{
		$get = new Request('GET', '/admin/settings/file-kinds', [], [], [], [], '');

		return settings_file_kinds_page($get, $deps, $error, $typed)->withStatus(422);
		}
	}

if (!function_exists('settings_file_kind_not_addable'))
	{
	/**
	 * @param array{state:string, key:string, label:string, reason:string, already:bool} $plan
	 */
	function settings_file_kind_not_addable(array $plan): string
		{
		if ($plan['already'])
			{
			return $plan['label'] . ' is already added.';
			}

		return match ($plan['state'])
			{
			'starting' => $plan['label'] . ' is accepted from the start. Switch it on or off in the list on this page.',
			default    => $plan['reason'],
			};
		}
	}

// ================================================================ shared

if (!function_exists('settings_files_notice'))
	{
	/**
	 * The message for ?done=<code>, or null. Only codes in $messages count.
	 *
	 * @param array<string,string> $messages
	 */
	function settings_files_notice(Request $request, array $messages): ?string
		{
		$code = $request->query('done');

		return ($code !== null && isset($messages[$code])) ? $messages[$code] : null;
		}
	}
