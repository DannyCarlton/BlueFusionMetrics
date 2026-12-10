<?php
declare(strict_types=1);

/**
 * A module's own pages (M1 Part 6 step 14; P-6 A, P-7 A, P6-Q3 A, P6
 * corrections 6 to 8), and what their forms post (M1 Part 9 step 18c,
 * P9-Q1 A). Fallback routes inside RequireLogin (core/routes.php): they
 * match only when no core address does and only for a module drawn for this
 * account (index.php's acceptFallback).
 *
 *   GET  /<id>                         a site page, path ""          module_page_site
 *   GET  /<id>/<path>                  a site page                   module_page_site
 *   GET  /projects/<n>/<id>            a project page, path ""       module_page_project
 *   GET  /projects/<n>/<id>/<path>     a project page                module_page_project
 *   POST the same four                 a form the page drew          module_post_site, module_post_project
 *
 * Every check is Deps::modulePages()'s: the project the reader may see
 * (404), the module and the page in its module.json (404), the page's
 * permission (403), a `row` page's row (404); on a post, the rest in the
 * order ModulePages lists. A project page is drawn inside the project's
 * header and tabs. A page whose sheet cannot be drawn shows the frame and a
 * plain notice, status 500; the reason is in the site's log (ModulePoints).
 *
 * A post reads only _action, _occurrence and _confirm here; ModulePages asks
 * for the action's own input names (ModuleForms::inputNames) and nothing
 * else. A list sent where one value belongs is a 400 (Request::post), as on
 * every core form. A post that passes every check is saved (M1 Part 10 step
 * 19b) and answered with a redirect (303): back to the page, or to the page
 * `after_remove` names, with ?done= naming the notice the page then shows
 * (ModulePages::NOTICES), as core's pages carry theirs.
 *
 * Nothing from the address is printed: the title and the module's name
 * come from module.json, the markup from the page's sheet or the site.
 *
 * A post sent in the background (M1 Part 15 step 25f, P15-Q10 A):
 * behaviors.js sends a form for a `post` action as form-send.js sends (the
 * same address, the form secret as _csrf and X-CSRF-Token, "Accept:
 * application/json"). It goes through module_post() exactly as a page load
 * does, every check and the same save, and only the answer differs:
 *
 *   saved                       200 {ok: true, message: "Saved."} (or
 *                               "Nothing had changed.", "Removed."); an
 *                               add saying `opens` (M2 Part 2 step 2a) adds
 *                               opens: the new row's page, which the
 *                               script then loads
 *   refused (422)               422 {ok: false, messages: [...]}: the form's
 *                               message, then each field's; or the reasons
 *                               the site's words gave (at_least, ...)
 *   the sheet could not be read 500 {ok: false, messages: [the page's notice]}
 *   anything else               as for a page load: the remove confirm page
 *                               is HTML; a 404 or 403 is the site's own
 *                               page. The script sends the form the ordinary
 *                               way for any answer that is not {ok: ...}.
 *
 * A row's own page (M1 Part 10b step 20c, P10b-Q5 A): its {part comments}
 * and {part files} are core's thread and Files section, worked out here
 * (module_thing_parts(), core/pages/module-rows.php) and handed to
 * ModulePages; their forms post to the row's own address
 * (/projects/<p>/rows/...). Opening the page records the visit for "N new"
 * after the thread was worked out, and the page understands core's comment
 * and file notices (?done=comment-saved, file-added...).
 */

use Bfm\Core\Deps;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Modules\ModuleForms;
use Bfm\Core\Modules\ModulePages;

if (!function_exists('module_page_site'))
	{
	function module_page_site(Request $request, Deps $deps): Response
		{
		return module_page_render($deps, $deps->modulePages()->site(
			(string) $request->route('module', ''),
			(string) $request->route('path', ''),
			), ModulePages::notice($request->query('done')));
		}
	}

if (!function_exists('module_page_project'))
	{
	function module_page_project(Request $request, Deps $deps): Response
		{
		require_once __DIR__ . '/module-rows.php';

		$state = ['thread' => null];
		$page  = $deps->modulePages()->project(
			(int) $request->route('id', '0'),
			(string) $request->route('module', ''),
			(string) $request->route('path', ''),
			module_thing_parts($request, $deps, [], [], $state),
			);

		// Part 10b step 20c (Q13 B): the visit is recorded after the thread
		// worked out which comments are new.
		comments_mark_seen($deps, $state['thread']);

		return module_page_render($deps, $page, module_page_notice($request, $deps, ($state['scripts'] ?? false) === true),
			null, ($state['scripts'] ?? false) === true, $state['follow'] ?? null);
		}
	}

if (!function_exists('module_page_notice'))
	{
	/**
	 * The notice for ?done=: a module's save (ModulePages::NOTICES), and on a
	 * row's own page that drew comments or files, core's own comment and file
	 * notices (Part 10b step 20c).
	 */
	function module_page_notice(Request $request, Deps $deps, bool $things): ?string
		{
		$done = $request->query('done');
		$own  = ModulePages::notice($done);

		if ($own !== null || !$things || !is_string($done))
			{
			return $own;
			}

		$words = comments_notices($deps) + files_notices() + tags_notices();

		return $words[$done] ?? null;
		}
	}

if (!function_exists('module_post_site'))
	{
	function module_post_site(Request $request, Deps $deps): Response
		{
		return module_post_answer($deps, module_post($request, $deps, 'site', 0), false, null, module_wants_json($request));
		}
	}

if (!function_exists('module_post_project'))
	{
	function module_post_project(Request $request, Deps $deps): Response
		{
		require_once __DIR__ . '/module-rows.php';

		// Part 10b step 20c: a row page drawn again with messages shows its
		// comments and files as on a GET.
		$state = ['thread' => null];

		$page = module_post($request, $deps, 'project', (int) $request->route('id', '0'), module_thing_parts($request, $deps, [], [], $state));

		return module_post_answer($deps, $page, ($state['scripts'] ?? false) === true, $state['follow'] ?? null, module_wants_json($request));
		}
	}

if (!function_exists('module_post'))
	{
	/**
	 * @param (\Closure(string, int, int, list<string>):array<string,string>)|null $things a row page's comments and files
	 * @return array{module:string, name:string, title:string, html:?string, head:?array<string,mixed>, status:int, redirect?:string}
	 */
	function module_post(Request $request, Deps $deps, string $kind, int $projectId, ?\Closure $things = null): array
		{
		return $deps->modulePages()->post(
			$kind,
			$projectId,
			(string) $request->route('module', ''),
			(string) $request->route('path', ''),
			(string) $request->post(ModuleForms::ACTION_FIELD, ''),
			(string) $request->post(ModuleForms::OCCURRENCE_FIELD, ''),
			$request->post(ModuleForms::CONFIRM_FIELD) === '1',
			static fn (string $name): ?string => $request->post($name),
			$things,
			);
		}
	}

if (!function_exists('module_wants_json'))
	{
	/** True for behaviors.js's background posts (step 25f), which ask for a JSON answer. */
	function module_wants_json(Request $request): bool
		{
		return str_contains((string) $request->header('Accept'), 'application/json');
		}
	}

if (!function_exists('module_post_answer'))
	{
	/**
	 * A saved post: the redirect (Kernel adds the install's folder). Anything
	 * else: the page as drawn. With $json (step 25f, see the header): the
	 * same outcome as {ok: ...} where it has one.
	 *
	 * @param array{module:string, name:string, title:string, html:?string, head:?array<string,mixed>, status?:int, redirect?:string,
	 *        done?:string, messages?:list<string>} $page
	 */
	function module_post_answer(Deps $deps, array $page, bool $scripts = false, ?array $follow = null, bool $json = false): Response
		{
		if ($json)
			{
			if (isset($page['redirect']))
				{
				return Response::json(['ok' => true, 'message' => ModulePages::notice(is_string($page['done'] ?? null) ? $page['done'] : null)
					?? ModulePages::NOTICES['saved']] + (is_string($page['opens'] ?? null) ? ['opens' => $page['opens']] : []));
				}

			if ($page['html'] === null)
				{
				return Response::json(['ok' => false, 'messages' => [ModulePages::unshown((string) $page['name'])]], 500);
				}

			if (is_array($page['messages'] ?? null) && $page['messages'] !== [])
				{
				return Response::json(['ok' => false, 'messages' => array_values(array_map('strval', $page['messages']))],
					(int) ($page['status'] ?? 422));
				}
			}

		if (isset($page['redirect']))
			{
			return Response::redirect($page['redirect']);
			}

		return module_page_render($deps, $page, null, null, $scripts, $follow);
		}
	}

if (!function_exists('module_page_render'))
	{
	/**
	 * @param array{module:string, name:string, title:string, html:?string, head:?array<string,mixed>, status?:int, mark?:?string, tabKey?:?string, behaviors?:?string} $page
	 * @param ?string $notice after a save (?done=), above the page; null for none
	 * @param ?string $error  a refusal shown above the page (Part 10b step 20c: a comment on a row whose
	 *                        comments were closed meanwhile, say); null for none
	 * @param bool    $scripts the page drew comments, files or tags (Part 10b steps 20c, 20d): load core's scripts for them
	 * @param array<string,mixed>|null $follow a row's own page's Follow button (step 20d): followView() + action
	 */
	function module_page_render(Deps $deps, array $page, ?string $notice = null, ?string $error = null, bool $scripts = false,
		?array $follow = null): Response
		{
		$response = Response::html($deps->view()->render('module-page', [
			'title'       => $page['title'],
			'moduleName'  => $page['name'],
			'html'        => $page['html'],
			'head'        => $page['head'],
			'notice'      => $page['html'] === null ? null : $notice,
			'error'       => $error,
			'thingScripts' => $scripts && $page['html'] !== null,
			'follow'      => $follow,
			// M1 Part 12 step 22d (P12-Q8 A): the frame's own "self-reported" for a marked row.
			'mark'        => is_string($page['mark'] ?? null) && $page['html'] !== null ? $page['mark'] : null,
			// No core tab is current on a module's page; its own is, when it has one
			// (M1 Part 13 step 23c: 'module:<id>/<path>', the header's key).
			'tab'         => is_string($page['tabKey'] ?? null) ? 'module:' . $page['tabKey'] : 'module',
			// M1 Part 15 step 25e: the JSON behaviors.js reads (ModuleBehaviors), or null:
			// the template then neither wraps the content nor loads the script.
			'behaviors'   => is_string($page['behaviors'] ?? null) && $page['html'] !== null ? $page['behaviors'] : null,
			]));

		$status = $page['html'] === null ? 500 : (int) ($page['status'] ?? 200);

		return $status === 200 ? $response : $response->withStatus($status);
		}
	}
