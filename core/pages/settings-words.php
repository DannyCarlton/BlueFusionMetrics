<?php
declare(strict_types=1);

/**
 * The Words tab (M1 Part 14 steps 24b and 24c; P14-Q6 A, P14-Q7 A), beside
 * General, Logins, Files, File kinds, Mail and Search in the Access area.
 * Inside RequireLogin; settings.manage, checked by Deps::words() before
 * anything is read or changed (403).
 *
 *   GET  /admin/settings/words    the account's word for each of the        settings_words
 *                                 seven, singular and plural, core's in
 *                                 grey where the boxes are empty, and a
 *                                 sample line beside each; then a section
 *                                 per kind of project of each module on
 *                                 here, its label and plural and the other
 *                                 six, the module's word in grey (where it
 *                                 gives none, the account's)
 *   POST /admin/settings/words    save: every word checked first; one       settings_words_save
 *                                 refused saves nothing
 *
 * After a change the POST redirects (303) with ?done=<code>, one of a fixed
 * set of messages. A refusal shows the page again with what was typed and
 * each box's reason (422). The sample line is drawn here and redrawn by
 * words-sample.js as the boxes change, by the same rule (Words::mid).
 */

use Bfm\Core\Deps;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Settings\SettingsRefused;
use Bfm\Core\Words\Words;

if (!function_exists('settings_words'))
	{
	function settings_words(Request $request, Deps $deps): Response
		{
		return settings_words_page($request, $deps, null, [], [], []);
		}
	}

if (!function_exists('settings_words_page'))
	{
	/**
	 * @param array<string, array{singular:string, plural:string}>                $typed  key => what was typed, kept after a refusal
	 * @param array<string, array<string, array{singular:string, plural:string}>> $kinds  kind => key => what was typed
	 * @param array<string,string> $fields "<key>.<box>" or "<kind>.<key>.<box>" => its refusal
	 */
	function settings_words_page(Request $request, Deps $deps, ?string $error, array $typed, array $kinds, array $fields): Response
		{
		// tab() checks settings.manage before anything is read (403).
		$rows = [];

		foreach ($deps->words()->tab() as $w)
			{
			$rows[] = settings_words_row($w['key'], 'words[' . $w['key'] . ']', 'word-' . $w['key'], $w['core'],
				$w['core'], $w['stored'], $typed[$w['key']] ?? null, $fields, $w['key']);
			}

		$sections = [];

		foreach ($deps->words()->kindsTab() as $kind => $k)
			{
			$krows = [];

			foreach ($k['words'] as $key => $w)
				{
				$krows[] = settings_words_row($key, 'kinds[' . $kind . '][' . $key . ']', 'word-' . $kind . '-' . $key,
					Words::CORE[$key], $w['applies'], $w['stored'], $kinds[$kind][$key] ?? null, $fields, $kind . '.' . $key)
					+ ['fromModule' => $w['module'] !== null];
				}

			$sections[] = [
				'kind'       => $kind,
				'label'      => $k['label'],
				'moduleName' => $k['moduleName'],
				'id'         => 'kind-' . $kind,
				'rows'       => $krows,
				];
			}

		$response = Response::html($deps->view()->render('admin/settings-words', [
			'tab'      => 'words',
			'notice'   => $error === null ? settings_words_notice($request) : null,
			'error'    => $error,
			'rows'     => $rows,
			'sections' => $sections,
			'max'      => Words::MAX,
			]));

		return $error === null ? $response : $response->withStatus(422);
		}
	}

if (!function_exists('settings_words_row'))
	{
	/**
	 * One row of the tab: what its two boxes show and are named.
	 *
	 * @param array{0:string,1:string}       $core    core's word: the row's legend
	 * @param array{0:string,1:string}       $grey    what an empty box means, shown in grey
	 * @param array{0:string,1:string}|null  $stored  the saved pair, or null
	 * @param array{singular:string,plural:string}|null $typed what was typed, after a refusal
	 * @param array<string,string>           $fields
	 * @return array<string,mixed>
	 */
	function settings_words_row(string $key, string $name, string $id, array $core, array $grey, ?array $stored, ?array $typed,
		array $fields, string $at): array
		{
		$s = $typed['singular'] ?? ($stored[0] ?? '');
		$p = $typed['plural'] ?? ($stored[1] ?? '');

		return [
			'key'      => $key,
			'name'     => $name,
			'id'       => $id,
			'coreS'    => $core[0],
			'greyS'    => $grey[0],
			'greyP'    => $grey[1],
			'singular' => $s,
			'plural'   => $p,
			'errorS'   => $fields[$at . '.singular'] ?? null,
			'errorP'   => $fields[$at . '.plural'] ?? null,
			'sample'   => settings_words_sample($s !== '' ? $s : $grey[0], $p !== '' ? $p : $grey[1]),
			];
		}
	}

if (!function_exists('settings_words_sample'))
	{
	/**
	 * The line beside a row: the word as a heading, and twice mid-sentence,
	 * plural and singular. words-sample.js writes the same line.
	 */
	function settings_words_sample(string $singular, string $plural): string
		{
		return $plural . ' · 3 ' . Words::mid($plural) . ' in the bin · open this ' . Words::mid($singular);
		}
	}

if (!function_exists('settings_words_save'))
	{
	/**
	 * words[<key>][singular] and words[<key>][plural]; kinds[<kind>][<key>][singular]
	 * and [plural]. Only string values are read; anything else posted is
	 * ignored. Unknown keys and kinds not on here are ignored by the service.
	 */
	function settings_words_save(Request $request, Deps $deps): Response
		{
		$typed = settings_words_pairs($request->postArray('words'));
		$kinds = [];

		foreach ($request->postArray('kinds') as $kind => $byKey)
			{
			if (is_array($byKey))
				{
				$kinds[(string) $kind] = settings_words_pairs($byKey);
				}
			}

		try
			{
			$changed = $deps->words()->save($typed, $kinds);
			}
		catch (SettingsRefused $e)
			{
			return settings_words_page($request, $deps, $e->getMessage(), $typed, $kinds, $e->fields);
			}

		return Response::redirect('/admin/settings/words?done=' . ($changed === [] ? 'same' : 'saved'));
		}
	}

if (!function_exists('settings_words_pairs'))
	{
	/**
	 * key => [singular, plural] from a posted array, strings only.
	 *
	 * @param array<mixed> $posted
	 * @return array<string, array{singular:string, plural:string}>
	 */
	function settings_words_pairs(array $posted): array
		{
		$out = [];

		foreach ($posted as $key => $pair)
			{
			if (!is_array($pair))
				{
				continue;
				}

			$out[(string) $key] = [
				'singular' => is_string($pair['singular'] ?? null) ? $pair['singular'] : '',
				'plural'   => is_string($pair['plural'] ?? null) ? $pair['plural'] : '',
				];
			}

		return $out;
		}
	}

if (!function_exists('settings_words_notice'))
	{
	function settings_words_notice(Request $request): ?string
		{
		return match ($request->query('done'))
			{
			'saved' => 'Saved. Every page uses the new words from now on, older log lines and notifications included.',
			'same'  => 'Nothing had changed.',
			default => null,
			};
		}
	}
