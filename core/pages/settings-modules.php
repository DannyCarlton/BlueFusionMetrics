<?php
declare(strict_types=1);

/**
 * The Module settings tab (M1 Part 6 step 13, P6-Q2 A), beside General,
 * Logins, Files, File kinds, Mail and Search in the Access area. Inside
 * RequireLogin; settings.manage, checked by Deps::moduleSettings() before
 * anything is read or changed (403).
 *
 *   GET  /admin/settings/modules   each module on for this account, with   settings_modules
 *                                  its settings from module.json
 *   POST /admin/settings/modules   save: every value checked first; one    settings_modules_save
 *                                  refused saves nothing
 *
 * Not the Modules tab (/admin/modules): that one adds, accepts and switches
 * modules, for Owners of the first account (P5-Q5 A). This one is for
 * whoever runs this account's settings.
 *
 * After a change the POST redirects (303) with ?done=<code>, one of a fixed
 * set of messages. A refusal shows the page again with what was typed and
 * each box's reason (422). Only names of modules drawn for this account are
 * read from the form (ModuleSettingsService), so a made-up name is ignored.
 */

use Bfm\Core\Deps;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Settings\SettingsRefused;

if (!function_exists('settings_modules'))
	{
	function settings_modules(Request $request, Deps $deps): Response
		{
		return settings_modules_page($request, $deps, null, [], []);
		}
	}

if (!function_exists('settings_modules_page'))
	{
	/**
	 * @param array<string,string> $typed  setting name => what was typed, kept after a refusal
	 * @param array<string,string> $fields setting name => its refusal
	 */
	function settings_modules_page(Request $request, Deps $deps, ?string $error, array $typed, array $fields): Response
		{
		// sections() checks settings.manage before anything is read (403).
		$modules = [];

		foreach ($deps->moduleSettings()->sections() as $m)
			{
			$rows = [];

			foreach ($m['settings'] as $s)
				{
				$shown  = $typed[$s['name']] ?? (string) $s['value'];
				$rows[] = [
					'name'      => $s['name'],
					'type'      => $s['type'],
					'label'     => $s['label'],
					'help'      => $s['help'],
					'id'        => 'ms-' . str_replace('_', '-', $s['name']),
					'typed'     => $shown,
					'isOn'      => $shown === '1',
					'min'       => $s['min'] ?? null,
					'max'       => $s['max'] ?? null,
					'choices'   => $s['choices'] ?? [],
					'multiline' => $s['type'] === 'text' && (int) $s['max'] > 200,
					'hint'      => trim($s['help'] . ' ' . settings_modules_rule($s)),
					'error'     => $fields[$s['name']] ?? null,
					];
				}

			$modules[] = ['id' => $m['id'], 'name' => $m['name'], 'rows' => $rows];
			}

		$response = Response::html($deps->view()->render('admin/settings-modules', [
			'tab'     => 'module-settings',
			'notice'  => $error === null ? settings_modules_notice($request) : null,
			'error'   => $error,
			'modules' => $modules,
			]));

		return $error === null ? $response : $response->withStatus(422);
		}
	}

if (!function_exists('settings_modules_rule'))
	{
	/**
	 * The line under a box: what it may hold and how it starts.
	 *
	 * @param array<string,mixed> $s one setting, as module.json declares it
	 */
	function settings_modules_rule(array $s): string
		{
		return match ($s['type'])
			{
			'bool'   => $s['default'] ? 'On to start.' : 'Off to start.',
			'int'    => number_format((int) $s['min']) . ' to ' . number_format((int) $s['max']) . '. Starts as '
				. number_format((int) $s['default']) . '.',
			'choice' => 'Starts as "' . $s['default'] . '".',
			default  => 'At most ' . (int) $s['max'] . ' characters. '
				. ($s['default'] === '' ? 'Empty to start.' : 'Starts as "' . $s['default'] . '".'),
			};
		}
	}

if (!function_exists('settings_modules_save'))
	{
	/**
	 * An on/off box sends "0" from a hidden field before it, and "1" when
	 * ticked. Only string values are read; an array posted under a name is
	 * ignored.
	 */
	function settings_modules_save(Request $request, Deps $deps): Response
		{
		$typed = [];

		foreach ($request->postArray('settings') as $name => $value)
			{
			if (is_string($value))
				{
				$typed[(string) $name] = $value;
				}
			}

		try
			{
			$changed = $deps->moduleSettings()->save($typed);
			}
		catch (SettingsRefused $e)
			{
			return settings_modules_page($request, $deps, $e->getMessage(), $typed, $e->fields);
			}

		return Response::redirect('/admin/settings/modules?done=' . ($changed === [] ? 'same' : 'saved'));
		}
	}

if (!function_exists('settings_modules_notice'))
	{
	function settings_modules_notice(Request $request): ?string
		{
		return match ($request->query('done'))
			{
			'saved' => 'Saved. Pages use the new values from now on.',
			'same'  => 'Nothing had changed.',
			default => null,
			};
		}
	}
