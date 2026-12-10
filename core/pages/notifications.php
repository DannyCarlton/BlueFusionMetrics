<?php
declare(strict_types=1);

/**
 * Notifications (C6-BUILDPLAN.md section 6). All inside RequireLogin.
 *
 *   GET  /notifications                       the list            notifications_index
 *   GET  /notifications/count                 {count} (JSON)      notifications_count
 *   POST /notifications/read-all              Mark all read       notifications_read_all
 *   POST /projects/{id}/items/{item}/follow   Follow / Stop       item_follow
 *   POST /projects/{id}/discussions/{d}/follow                    discussion_follow
 *   POST /projects/{id}/files/{file}/follow                       file_follow
 *   POST /projects/{id}/follow                Follow this project project_follow
 *   GET  /account/notifications               "Email me about"    account_notifications
 *   POST /account/notifications               save it             account_notifications_save
 *
 * Public (Part 3, section 7), the signed link is the proof:
 *   GET  /mail/stop?u=&k=&s=                  one button          mail_stop_form
 *   POST /mail/stop?u=&k=&s=                  stop it             mail_stop
 *   POST /mail/stop/undo?u=&k=&s=             Undo                mail_stop_undo
 *
 * The work is NotificationService's (Deps::notifications()). Follow
 * forms send follow=1 or follow=0; without script they come back to the
 * page at #follow, and notifications.js asks for JSON ({ok, html}: the
 * block drawn again). Before a follow, the thing's own service is asked
 * for it (show()), so the same 404 as its page answers for a thing the
 * person may not see, and a file on an item needs sight of the item too.
 *
 * /notifications/count is asked every minute by notifications.js with
 * "X-BFM-Background: 1", so it never keeps a login alive
 * (SessionMiddleware).
 */

use Bfm\Core\Deps;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;

require_once __DIR__ . '/projects.php';

// =============================================================== the list

if (!function_exists('notifications_index'))
	{
	function notifications_index(Request $request, Deps $deps): Response
		{
		$q = [];

		foreach (['before', 'after'] as $k)
			{
			$v = (string) ($request->query($k) ?? '');

			if (preg_match('/\A\d{1,18}\z/', $v) === 1)
				{
				$q[$k] = (int) $v;
				}
			}

		$page = $deps->notifications()->page($q);

		foreach ($page['lines'] as $n => $l)
			{
			$page['lines'][$n]['atText'] = (string) projects_when($deps, $l['at']);

			foreach ($l['children'] as $c => $child)
				{
				$page['lines'][$n]['children'][$c]['atText'] = (string) projects_when($deps, $child['at']);
				}
			}

		return projects_render($deps, 'notifications/index', [
			'notice'   => projects_notice($request, [
				'all-read' => 'Everything is marked read.',
				'none'     => 'Nothing was unread.',
				]),
			'page'     => $page,
			'olderUrl' => $page['older'] === null ? null : '/notifications?before=' . $page['older'],
			'newerUrl' => $page['newer'] === null ? null : '/notifications?after=' . $page['newer'],
			]);
		}
	}

if (!function_exists('notifications_count'))
	{
	function notifications_count(Request $request, Deps $deps): Response
		{
		return Response::json(['count' => $deps->notifications()->unreadCount()]);
		}
	}

if (!function_exists('notifications_read_all'))
	{
	function notifications_read_all(Request $request, Deps $deps): Response
		{
		return Response::redirect('/notifications?done=' . ($deps->notifications()->markAllRead() > 0 ? 'all-read' : 'none'));
		}
	}

// ============================================================== following

if (!function_exists('item_follow'))
	{
	function item_follow(Request $request, Deps $deps): Response
		{
		$projectId = (int) $request->route('id', '0');
		$itemId    = (int) $request->route('item', '0');
		$i         = $deps->items()->show($itemId);

		return notifications_follow_answer($request, $deps, 'item', $itemId, '/projects/' . $i['projectId'] . '/items/' . $itemId, (int) $i['projectId'] === $projectId);
		}
	}

if (!function_exists('discussion_follow'))
	{
	function discussion_follow(Request $request, Deps $deps): Response
		{
		$projectId = (int) $request->route('id', '0');
		$id        = (int) $request->route('discussion', '0');
		$d         = $deps->discussions()->show($id);

		return notifications_follow_answer($request, $deps, 'discussion', $id, '/projects/' . $d['projectId'] . '/discussions/' . $id, (int) $d['projectId'] === $projectId);
		}
	}

if (!function_exists('file_follow'))
	{
	function file_follow(Request $request, Deps $deps): Response
		{
		$projectId = (int) $request->route('id', '0');
		$id        = (int) $request->route('file', '0');
		$f         = $deps->files()->show($id);
		$at        = (int) $f['on']['projectId'];

		return notifications_follow_answer($request, $deps, 'file', $id, '/projects/' . $at . '/files/' . $id, $at === $projectId);
		}
	}

if (!function_exists('notifications_follow_answer'))
	{
	/**
	 * Follows or stops, then answers: the block as JSON for
	 * notifications.js, else back to the page. An address naming another
	 * project than the thing's answers 404, as the thing pages do after a
	 * move (they redirect a GET; a form is never redirected into a POST).
	 */
	function notifications_follow_answer(Request $request, Deps $deps, string $type, int $id, string $path, bool $here): Response
		{
		if (!$here)
			{
			throw new \Bfm\Core\Http\NotFound();
			}

		$view = $deps->notifications()->setFollow($type, $id, $request->post('follow') === '1');

		if (str_contains((string) $request->header('Accept'), 'application/json'))
			{
			return Response::json([
				'ok'   => true,
				'html' => $deps->view()->render('notifications/follow', ['follow' => $view + ['action' => $path . '/follow']]),
				]);
			}

		return Response::redirect($path . '#follow');
		}
	}

if (!function_exists('project_follow'))
	{
	function project_follow(Request $request, Deps $deps): Response
		{
		$id   = projects_id($request);
		$view = $deps->notifications()->setProjectFollow($id, $request->post('follow') === '1');

		if (str_contains((string) $request->header('Accept'), 'application/json'))
			{
			return Response::json([
				'ok'   => true,
				'html' => $deps->view()->render('notifications/project-follow', ['projectFollow' => $view]),
				]);
			}

		return Response::redirect('/projects/' . $id . '#follow');
		}
	}

// ======================================================= "Email me about"

if (!function_exists('account_notifications'))
	{
	function account_notifications(Request $request, Deps $deps): Response
		{
		return projects_render($deps, 'account/notifications', [
			'tab'    => 'notify',
			'notice' => projects_notice($request, [
				'saved' => 'Saved.',
				'same'  => 'Nothing had changed.',
				]),
			'v'      => $deps->notifications()->prefsView(),
			]);
		}
	}

if (!function_exists('account_notifications_save'))
	{
	function account_notifications_save(Request $request, Deps $deps): Response
		{
		$kinds = [];

		foreach ($request->postArray('kind') as $k => $v)
			{
			if (is_string($k) && is_string($v))
				{
				$kinds[$k] = $v;
				}
			}

		$copies = [];

		foreach ($request->postArray('copies') as $v)
			{
			if (is_string($v) && preg_match('/\A[1-9]\d{0,18}\z/', $v) === 1)
				{
				$copies[] = (int) $v;
				}
			}

		$hour = $request->post('hour');
		$hour = $hour !== null && preg_match('/\A\d{1,2}\z/', $hour) === 1 ? (int) $hour : null;

		return Response::redirect('/account/notifications?done=' . $deps->notifications()->savePrefs($kinds, $hour, $copies));
		}
	}

// ================================================ "Stop these emails" (Part 3)

if (!function_exists('mail_stop_args'))
	{
	/**
	 * The link's three values, refused in shape before anything is asked:
	 * u a person number, k a kind name or "summary", s 43 base64url.
	 *
	 * @return array{0:int, 1:string, 2:string}
	 */
	function mail_stop_args(Request $request): array
		{
		$u = (string) ($request->query('u') ?? '');
		$k = (string) ($request->query('k') ?? '');
		$s = (string) ($request->query('s') ?? '');

		return [
			preg_match('/\A[1-9]\d{0,18}\z/', $u) === 1 ? (int) $u : 0,
			preg_match('/\A[a-z][a-z0-9_]{0,49}\z/', $k) === 1 ? $k : '',
			preg_match('/\A[A-Za-z0-9_-]{43}\z/', $s) === 1 ? $s : '',
			];
		}
	}

if (!function_exists('mail_stop_form'))
	{
	/** One button (P-6 A): opening the link changes nothing. */
	function mail_stop_form(Request $request, Deps $deps): Response
		{
		[$u, $k, $s] = mail_stop_args($request);
		$view        = $deps->notifications()->stopView($u, $k, $s);

		return mail_stop_page($request, $deps, $view === null ? 'dead' : ($view['already'] ? 'already' : 'ask'), $view, []);
		}
	}

if (!function_exists('mail_stop'))
	{
	/**
	 * Stops it: the page's button, or a mail program's Unsubscribe button
	 * (RFC 8058 sends List-Unsubscribe=One-Click and reads only the status).
	 */
	function mail_stop(Request $request, Deps $deps): Response
		{
		[$u, $k, $s] = mail_stop_args($request);
		$done        = $deps->notifications()->stop($u, $k, $s);

		if ($request->post('List-Unsubscribe') === 'One-Click')
			{
			return $done === null
				? Response::text("This link no longer works.\n", 404)
				: Response::text("These emails are stopped.\n");
			}

		return mail_stop_page($request, $deps, $done === null ? 'dead' : 'done', $done, $done['was'] ?? []);
		}
	}

if (!function_exists('mail_stop_undo'))
	{
	function mail_stop_undo(Request $request, Deps $deps): Response
		{
		[$u, $k, $s] = mail_stop_args($request);
		$was         = [];

		foreach ($request->postArray('was') as $kind => $choice)
			{
			if (is_string($kind) && is_string($choice))
				{
				$was[$kind] = $choice;
				}
			}

		$ok   = $deps->notifications()->undoStop($u, $k, $s, $was);
		$view = $ok ? $deps->notifications()->stopView($u, $k, $s) : null;

		return mail_stop_page($request, $deps, $ok ? 'undone' : 'dead', $view, []);
		}
	}

if (!function_exists('mail_stop_page'))
	{
	/**
	 * @param array{what:string, address:string}|null $view
	 * @param array<string,string> $was
	 */
	function mail_stop_page(Request $request, Deps $deps, string $state, ?array $view, array $was): Response
		{
		[$u, $k, $s] = mail_stop_args($request);

		return Response::html($deps->view()->render('notifications/stop', [
			'state'   => $state,
			'what'    => $view['what'] ?? '',
			'address' => $view['address'] ?? '',
			'was'     => $was,
			// The link's own values, checked in shape, for the forms.
			'qs'      => $state === 'dead' ? '' : http_build_query(['u' => $u, 'k' => $k, 's' => $s], '', '&', PHP_QUERY_RFC3986),
			]), $state === 'dead' ? 404 : 200);
		}
	}
