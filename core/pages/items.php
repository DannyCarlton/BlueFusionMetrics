<?php
declare(strict_types=1);

/**
 * Item pages (C2-BUILDPLAN.md section 8). All inside RequireLogin. The
 * project page's item list is built here (items_list_data) and drawn by
 * projects/show through projects/items.
 *
 *   GET  /projects/{id}/items/new?parent=           add form            item_new_form
 *   POST /projects/{id}/items/new                                       item_create
 *   POST /projects/{id}/items/order                 drag order (script) items_order
 *   GET  /projects/{id}/items/{item}                the item page       item_show
 *   GET  /projects/{id}/items/{item}/edit           change              item_edit_form
 *   POST /projects/{id}/items/{item}/edit           details, or people  item_update
 *   GET  /projects/{id}/items/{item}/done|reopen    what follows (Q5 A) item_done_form, item_reopen_form
 *   POST /projects/{id}/items/{item}/done|reopen    one click when it   item_done, item_reopen
 *                                                   reaches nothing else
 *   GET  /projects/{id}/items/{item}/delete         what goes with it   item_delete_form
 *   POST /projects/{id}/items/{item}/delete                             item_delete
 *   POST /projects/{id}/items/{item}/restore        from the bin        item_restore
 *   GET  /projects/{id}/items/{item}/purge          type the title      item_purge_form
 *   POST /projects/{id}/items/{item}/purge                              item_purge
 *   POST /projects/{id}/items/{item}/up|down        order, no script    item_up, item_down
 *   GET  /projects/{id}/items/{item}/move           where to            item_move_form
 *   POST /projects/{id}/items/{item}/move/review    who gains, loses    item_move_review
 *   POST /projects/{id}/items/{item}/move                               item_move
 *   GET  /projects/{id}/bin                         the project's bin   project_item_bin
 *   GET  /projects/{id}/items/several?parent=       "Add several"       items_several_form
 *   POST /projects/{id}/items/several               preview, or save    items_several
 *
 * Every check is made by ItemService (Deps::items()); pages ask only which
 * controls to show. An item the person may not see answers 404, never 403,
 * and so does an item whose address names another project (except the
 * item page itself, which redirects to the item's current project after a
 * move, plan section 8).
 *
 * Script (items.js) posts the same forms with "Accept: application/json"
 * and gets {ok: true}, {ok: true, redirect} (a confirm page to open) or
 * {ok: false, message}; then it fetches the project page again and swaps
 * the list in. Without script every form posts normally and redirects
 * (303) back, keeping the list's view (filters, sort) through the "view"
 * field.
 */

use Bfm\Core\Deps;
use Bfm\Core\Http\BadRequest;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Items\ItemRefused;
use Bfm\Core\Items\ItemService;

require_once __DIR__ . '/projects.php';
// The item page carries its comment thread (C3 Part 2) and its files (C4).
require_once __DIR__ . '/comments.php';
require_once __DIR__ . '/files.php';
// C5: badges, the Tag filter and the item page's Tags section.
require_once __DIR__ . '/tags.php';

// ======================================================= the project list

if (!function_exists('items_list_data'))
	{
	/**
	 * The project page's item list, or null when the person may not see the
	 * project's items.
	 *
	 * Views (query): mine=1 assigned to me; lost=1 needs a new assignee
	 * (Q8 B); finished=1 show done; sort=due by due date (Q9 C); due=overdue
	 * or due=week (today and the seven days after) only what is open and due
	 * then, where the numbers beside the title lead (LOOK Part 5); levels=all
	 * unfold everything; tag=ID only items carrying that tag (C5 Q5 B; a tag
	 * the reader does not see in this project is ignored). With no filter
	 * and hand order it is the tree, folded beneath level 2; any filter or
	 * the due-date sort makes a flat list with each item's path. The stored
	 * order never changes.
	 *
	 * @return array<string,mixed>|null
	 */
	function items_list_data(Request $request, Deps $deps, int $projectId): ?array
		{
		$items = $deps->items();
		$can   = $items->abilities($projectId);

		if (!$can['view'])
			{
			return null;
			}

		$tree   = $items->tree($projectId);
		$view   = items_view(['mine' => $request->query('mine'), 'lost' => $request->query('lost'), 'finished' => $request->query('finished'), 'sort' => $request->query('sort'), 'levels' => $request->query('levels'), 'tag' => $request->query('tag'), 'due' => $request->query('due')]);
		$tagged = $view['tag'] === null ? null : tags_filter_ids($deps, 'item', $view['tag'], $projectId);

		if ($tagged === null)
			{
			$view['tag'] = null;
			}

		$flat  = $view['mine'] || $view['lost'] || $view['sort'] === 'due' || $view['tag'] !== null || $view['due'] !== null;
		$rows  = [];
		$tally = ['mine' => 0, 'lost' => 0, 'done' => 0];
		$order = 0;

		foreach ($tree['items'] as $r)
			{
			$order++;
			$tally['mine'] += ($r['mine'] && !$r['done']) ? 1 : 0;
			$tally['lost'] += $r['lost'] ? 1 : 0;
			$tally['done'] += $r['done'] ? 1 : 0;

			if ($flat)
				{
				if (($view['mine'] && !$r['mine']) || ($view['lost'] && !$r['lost']) || (!$view['finished'] && $r['done'])
					|| ($tagged !== null && !isset($tagged[(int) $r['id']]))
					|| ($view['due'] !== null && !in_array($r['when'], $view['due'] === 'week' ? ['today', 'week'] : ['overdue'], true)))
					{
					continue;
					}
				}
			elseif (!$view['finished'] && $r['done'] && !$r['openBeneath'])
				{
				continue;
				}

			$rows[] = $r + ['order' => $order];
			}

		$rows = array_map(static fn (array $r): array => items_row($r, $can, $r['order'], $flat, $view), $flat ? $rows : items_shown_ends($rows));

		if ($view['sort'] === 'due')
			{
			usort($rows, static function (array $a, array $b): int
				{
				if ($a['moment'] === null || $b['moment'] === null)
					{
					return ($a['moment'] === null) <=> ($b['moment'] === null) ?: $a['order'] <=> $b['order'];
					}

				return $a['moment'] <=> $b['moment'] ?: $a['order'] <=> $b['order'];
				});
			}

		$base   = '/projects/' . $projectId;
		$rows   = tags_add_to_rows($deps, 'item', items_with_comment_counts($deps, $rows));
		// A GET form keeps its action's #items (the query is replaced, the
		// fragment kept), so the page opens at the list.
		$filter = tags_filter_data($deps, $projectId, $view['tag'], $base . '#items', items_view_params(['tag' => null] + $view), 'items');

		return [
			'projectId' => $projectId,
			'rows'      => $rows,
			'total'     => count($tree['items']),
			'can'       => $can,
			'topName'   => $can['names'][1] ?? null,
			'topPlural' => $can['plurals'][1] ?? null,
			'view'      => $view,
			'viewQuery' => substr(items_view_query($view), 1),
			'flat'      => $flat,
			'folding'   => !$flat && $view['levels'] !== 'all' && array_filter($rows, static fn (array $r): bool => $r['folded']) !== [],
			'tally'     => $tally,
			// C5: the Tag select (null without tags to show) and the chosen
			// tag's name.
			'tagFilter' => $filter,
			'tagName'   => tags_name_of($filter, $view['tag']),
			'links'     => [
				'mine'     => $base . items_view_query(['mine' => !$view['mine']] + $view),
				'lost'     => $base . items_view_query(['lost' => !$view['lost']] + $view),
				'finished' => $base . items_view_query(['finished' => !$view['finished'], 'due' => null] + $view),
				'sort'     => $base . items_view_query(['sort' => $view['sort'] === 'due' ? 'hand' : 'due'] + $view),
				'levels'   => $base . items_view_query(['levels' => $view['levels'] === 'all' ? 'two' : 'all'] + $view),
				'clear'    => $base,
				],
			];
		}
	}

if (!function_exists('items_shown_ends'))
	{
	/**
	 * first and last among the siblings the list shows (tree() counts the
	 * finished ones it leaves out too): an arrow is drawn only where there is
	 * a row to move past.
	 *
	 * @param list<array<string,mixed>> $rows in reading order
	 * @return list<array<string,mixed>>
	 */
	function items_shown_ends(array $rows): array
		{
		$first = [];
		$last  = [];

		foreach ($rows as $n => $r)
			{
			$parent         = (int) $r['parentId'];
			$first[$parent] = $first[$parent] ?? $n;
			$last[$parent]  = $n;
			}

		foreach ($rows as $n => $r)
			{
			$rows[$n]['first'] = $first[(int) $r['parentId']] === $n;
			$rows[$n]['last']  = $last[(int) $r['parentId']] === $n;
			}

		return $rows;
		}
	}

if (!function_exists('items_row'))
	{
	/**
	 * One list row for a template: tree()'s row plus words.
	 *
	 * @param array<string,mixed> $r
	 * @param array<string,mixed> $can abilities()
	 * @param array<string,mixed> $view
	 * @return array<string,mixed>
	 */
	function items_row(array $r, array $can, int $order, bool $flat, array $view): array
		{
		return $r + [
			'levelName'  => $can['names'][$r['level']] ?? '',
			'order'      => $order,
			'dueText'    => items_due_text($r['due']),
			'overdue'    => $r['due'] !== null && $r['due']['overdue'] && !$r['done'],
			'moment'     => $r['due']['moment'] ?? null,
			'countText'  => $r['count'] === null ? null : $r['count']['done'] . ' of ' . $r['count']['total'],
			'pathText'   => implode(' › ', $r['path']),
			'folded'     => !$flat && $view['levels'] !== 'all' && $r['depth'] >= 2,
			'shownDepth' => $flat ? 0 : min((int) $r['depth'], 3),
			'canAdd'     => $can['add'] && isset($can['names'][$r['level'] + 1]),
			'childName'  => $can['names'][$r['level'] + 1] ?? null,
			'canDone'    => $can['workable'] && $r['can']['done'],
			'canStep'    => $can['workable'] && $r['can']['reorder'] && !$flat && !($r['first'] && $r['last']),
			'names'      => implode(', ', array_map(static fn (array $a): string => $a['name'] . ($a['lost'] ? ' (no longer in this ' . bfm_label('project', false, true) . ')' : ''), $r['assignees'])),
			];
		}
	}

if (!function_exists('items_with_comment_counts'))
	{
	/**
	 * Adds commentsText ("3 comments", or null) and newCount (Q13 B) to list
	 * rows: one grouped query for the whole list. Rows the person may not
	 * read comments on get null and 0 (CommentService::counts() leaves them
	 * out).
	 *
	 * @param list<array<string,mixed>> $rows
	 * @return list<array<string,mixed>>
	 */
	function items_with_comment_counts(Deps $deps, array $rows): array
		{
		if ($rows === [])
			{
			return $rows;
			}

		$counts = $deps->comments()->counts('item', array_map(static fn (array $r): int => (int) $r['id'], $rows));

		return array_map(static fn (array $r): array => $r + comments_count_words($counts[(int) $r['id']] ?? null), $rows);
		}
	}

if (!function_exists('items_view'))
	{
	/**
	 * The list's view from loose values (query or a posted "view" field):
	 * anything unknown falls back to the default.
	 *
	 * tag (C5): a tag id, as a whole number or its digits; anything else
	 * is no tag.
	 *
	 * @param array<string,mixed> $in
	 * @return array{mine:bool, lost:bool, finished:bool, sort:string, levels:string, tag:?int}
	 */
	function items_view(array $in): array
		{
		$on  = static fn (mixed $v): bool => $v === true || $v === '1';
		$tag = $in['tag'] ?? null;
		$due = in_array($in['due'] ?? null, ['overdue', 'week'], true) ? $in['due'] : null;

		return [
			'mine'     => $on($in['mine'] ?? null),
			'lost'     => $on($in['lost'] ?? null),
			// What is done is not overdue or due: with due, done ones never show.
			'finished' => $due === null && $on($in['finished'] ?? null),
			'due'      => $due,
			'sort'     => ($in['sort'] ?? null) === 'due' ? 'due' : 'hand',
			'levels'   => ($in['levels'] ?? null) === 'all' ? 'all' : 'two',
			'tag'      => match (true)
				{
				is_int($tag) && $tag > 0                                            => $tag,
				is_string($tag) && preg_match('/\A[1-9]\d{0,17}\z/', $tag) === 1 => (int) $tag,
				default                                                             => null,
				},
			];
		}
	}

if (!function_exists('items_view_query'))
	{
	/**
	 * "?mine=1&sort=due" for a view, or '' for the default one.
	 *
	 * @param array<string,mixed> $view
	 */
	function items_view_query(array $view): string
		{
		$q = items_view_params($view);

		return $q === [] ? '' : '?' . http_build_query($q);
		}
	}

if (!function_exists('items_view_params'))
	{
	/**
	 * A view's query values, without the defaults: what items_view_query()
	 * builds, and what the Tag filter's form keeps as hidden fields (C5).
	 *
	 * @param array<string,mixed> $view
	 * @return array<string,string>
	 */
	function items_view_params(array $view): array
		{
		$v = items_view($view + ['mine' => null]);
		$q = [];

		foreach (['mine', 'lost', 'finished'] as $k)
			{
			if ($v[$k])
				{
				$q[$k] = '1';
				}
			}

		if ($v['due'] !== null)
			{
			$q['due'] = $v['due'];
			}

		if ($v['sort'] === 'due')
			{
			$q['sort'] = 'due';
			}

		if ($v['levels'] === 'all')
			{
			$q['levels'] = 'all';
			}

		if ($v['tag'] !== null)
			{
			$q['tag'] = (string) $v['tag'];
			}

		return $q;
		}
	}

if (!function_exists('items_posted_view'))
	{
	/**
	 * The view sent back in a form's "view" field (the list's query string,
	 * without the "?"), cleaned by items_view().
	 *
	 * @return array{mine:bool, lost:bool, finished:bool, due:?string, sort:string, levels:string, tag:?int}
	 */
	function items_posted_view(Request $request, string $from = 'post'): array
		{
		$raw = (string) ($from === 'post' ? $request->post('view', '') : $request->query('view', ''));
		$in  = [];

		if (strlen($raw) <= 200)
			{
			parse_str($raw, $in);
			}

		return items_view(array_map(static fn (mixed $v): mixed => is_string($v) ? $v : null, $in));
		}
	}

if (!function_exists('items_due_text'))
	{
	/**
	 * "Fri Oct 9" or "Fri Oct 9, 11:59 PM", in the viewer's zone (the
	 * service has already turned a due moment into the viewer's day and
	 * time). The year only when it is not this year.
	 *
	 * @param array{day:string, time:?string, moment:int, overdue:bool}|null $due
	 */
	function items_due_text(?array $due): ?string
		{
		if ($due === null)
			{
			return null;
			}

		$d = \DateTimeImmutable::createFromFormat('!Y-m-d', $due['day'], new \DateTimeZone('UTC'));

		if ($d === false)
			{
			return $due['day'];
			}

		$text = $d->format($d->format('Y') === gmdate('Y') ? 'D M j' : 'D M j, Y');

		if ($due['time'] !== null)
			{
			$t     = \DateTimeImmutable::createFromFormat('!H:i', $due['time'], new \DateTimeZone('UTC'));
			$text .= ', ' . ($t === false ? $due['time'] : $t->format('g:i A'));
			}

		return $text;
		}
	}

// ============================================================ the item page

if (!function_exists('item_show'))
	{
	function item_show(Request $request, Deps $deps): Response
		{
		[$projectId, $itemId] = items_ids($request);

		$i = $deps->items()->show($itemId);

		// Plan section 8: after a move the old address leads to the item's
		// current project, for anyone who may see it there.
		if ($i['projectId'] !== $projectId)
			{
			return Response::redirect('/projects/' . $i['projectId'] . '/items/' . $itemId);
			}

		return item_page($request, $deps, $i, null);
		}
	}

if (!function_exists('item_page'))
	{
	/**
	 * @param array<string,mixed> $i ItemService::show()
	 * @param array{body?:string, error?:?string, fields?:array<string,string>} $commentForm
	 *        a refused comment, shown again in the thread's form (C3)
	 * @param array{results?:list<array<string,mixed>>, error?:?string, fields?:array<string,string>} $fileForm
	 *        an upload's outcome, shown in the Files section (C4)
	 */
	function item_page(Request $request, Deps $deps, array $i, ?string $error, array $commentForm = [], array $fileForm = []): Response
		{
		$items     = $deps->items();
		$projectId = (int) $i['projectId'];
		$can       = $items->abilities($projectId);
		$view      = items_view([]);
		$children  = [];
		$order     = 0;

		$deps->actingFor()->noteProject($projectId);

		foreach ($items->tree($projectId)['items'] as $r)
			{
			$order++;

			if ($r['parentId'] === $i['id'])
				{
				$children[] = items_row($r, $can, $order, true, $view);
				}
			}

		$people = array_map(static fn (array $a): array => $a + [
			'assignedText' => projects_when($deps, $a['assignedAt']),
			], $i['assignees']);

		$children = tags_add_to_rows($deps, 'item', items_with_comment_counts($deps, $children));

		// C3: the comments (null without comment.view). Which are new is
		// worked out before the visit is recorded (Q13 B).
		$thread = comments_thread_data($request, $deps, 'item', (int) $i['id'], $commentForm);
		comments_mark_seen($deps, $thread);

		// C4: the item's files (null without file.view).
		$files = files_section_data($deps, 'item', (int) $i['id'], $projectId, $fileForm);

		// C5: its tags, and the picker (null without tag.view).
		$tagForm = tags_thing_data($deps, 'item', (int) $i['id'], $projectId, '/projects/' . $projectId . '/items/' . $i['id'] . '/tags', bfm_mid((string) $i['levelName']) ?: bfm_label('item', false, true));

		// C6: opening the item marks the opener's lines about it read; the
		// Follow button.
		$deps->notifications()->opened('item', (int) $i['id']);
		$follow = $deps->notifications()->followView('item', (int) $i['id'])
			+ ['action' => '/projects/' . $projectId . '/items/' . $i['id'] . '/follow'];

		return projects_render($deps, 'items/show', [
			'follow'        => $follow,
			'head'          => $deps->projects()->head($projectId),
			'tab'           => 'overview',
			'notice'        => $error === null ? projects_notice($request, [
				'saved'    => 'Saved.',
				'same'     => 'Nothing had changed.',
				'assigned' => 'Assignees changed.',
				'added'    => 'Added.',
				'several'  => 'Added, one for each person.',
				'items-added' => 'Added. Dates and assignees can be set on each one.',
				'done'     => 'Marked done.',
				'reopened' => 'Reopened.',
				'restored' => 'Restored from the bin, with everything that went in with it.',
				'moved'    => 'Moved.',
				] + comments_notices($deps) + files_notices() + tags_notices()) : null,
			'error'         => $error,
			'i'             => $i,
			'thread'        => $thread,
			'files'         => $files,
			'tagForm'       => $tagForm,
			'can'           => $i['can'] + ['workable' => $can['workable']],
			'children'      => $children,
			'people'        => $people,
			'dueText'       => items_due_text($i['due']),
			'overdue'       => $i['due'] !== null && $i['due']['overdue'] && $i['completedAt'] === null,
			'startText'     => projects_day($i['startOn']),
			'priorityText'  => projects_priority((int) $i['priority']),
			'createdText'   => projects_when($deps, $i['createdAt']),
			'completedText' => projects_when($deps, $i['completedAt']),
			]);
		}
	}

// ============================================================ add, change

if (!function_exists('item_new_form'))
	{
	function item_new_form(Request $request, Deps $deps): Response
		{
		$projectId = projects_id($request);
		$raw       = (string) $request->query('parent', '');
		$parentId  = $raw === '' ? null : items_int($raw);

		return item_form_page($request, $deps, $projectId, $parentId, null, items_blank_values(), null, []);
		}
	}

if (!function_exists('item_create'))
	{
	function item_create(Request $request, Deps $deps): Response
		{
		$projectId = projects_id($request);
		$raw       = (string) $request->post('parent', '');
		$parentId  = $raw === '' ? null : items_int($raw);
		$input     = items_form_input($request);
		$people    = items_ids_from($request->postArray('assignees'));
		$oneEach   = $request->post('one_each') === '1';

		try
			{
			$made = $deps->items()->create($projectId, $parentId, $input, $people, $oneEach);
			}
		catch (ItemRefused $e)
			{
			if (items_wants_json($request))
				{
				return Response::json(['ok' => false, 'message' => items_refusal_words($e)], 400);
				}

			return item_form_page($request, $deps, $projectId, $parentId, null, $input + ['assignees' => $people, 'one_each' => $oneEach], $e->getMessage(), $e->fields);
			}

		if (items_wants_json($request))
			{
			return Response::json(['ok' => true]);
			}

		$code = count($made) > 1 ? 'several' : 'added';

		if ($request->post('back') === 'item' && $parentId !== null)
			{
			return Response::redirect('/projects/' . $projectId . '/items/' . $parentId . '?done=' . $code);
			}

		return items_list_redirect($request, $projectId, 'item-' . $code, $made[0] ?? null);
		}
	}

if (!function_exists('item_edit_form'))
	{
	function item_edit_form(Request $request, Deps $deps): Response
		{
		[$projectId, $itemId] = items_ids($request);

		$i = items_load($deps, $projectId, $itemId);

		if (!$i['can']['change'])
			{
			throw new Forbidden('You do not have permission to do that here.');
			}

		$can = $deps->items()->abilities($projectId);

		if (!$can['workable'])
			{
			return item_page($request, $deps, $i, 'This ' . bfm_label('project', false, true) . ' is archived. Unarchive it to change its ' . bfm_label('item', true, true) . '.');
			}

		return item_form_page($request, $deps, $projectId, null, $i, [
			'title'     => $i['title'],
			'notes'     => (string) ($i['notes'] ?? ''),
			'start_on'  => (string) $i['startOn'],
			'due_on'    => (string) $i['form']['due_on'],
			'due_time'  => (string) $i['form']['due_time'],
			'priority'  => (string) $i['priority'],
			'assignees' => array_column($i['assignees'], 'id'),
			'one_each'  => false,
			], null, []);
		}
	}

if (!function_exists('item_update'))
	{
	/**
	 * The change page has two forms: the details (part=details) and the
	 * people (part=assignees), each its own save, as the service keeps
	 * them (update() and assign(), one log row each).
	 */
	function item_update(Request $request, Deps $deps): Response
		{
		[$projectId, $itemId] = items_ids($request);
		items_require($deps, $projectId, $itemId);

		$items = $deps->items();

		if ($request->post('part') === 'assignees')
			{
			$people = items_ids_from($request->postArray('assignees'));

			try
				{
				$set = $items->assign($itemId, $people);
				}
			catch (ItemRefused $e)
				{
				$i = items_load($deps, $projectId, $itemId);

				return item_form_page($request, $deps, $projectId, null, $i, items_values_of($i) + ['assignees' => $people], $e->getMessage(), $e->fields);
				}

			$changed = $set['added'] !== [] || $set['removed'] !== [];

			return Response::redirect('/projects/' . $projectId . '/items/' . $itemId . '?done=' . ($changed ? 'assigned' : 'same'));
			}

		$input = items_form_input($request);

		try
			{
			$changed = $items->update($itemId, $input);
			}
		catch (ItemRefused $e)
			{
			$i = items_load($deps, $projectId, $itemId);

			return item_form_page($request, $deps, $projectId, null, $i, $input + ['assignees' => array_column($i['assignees'], 'id'), 'one_each' => false], $e->getMessage(), $e->fields);
			}

		return Response::redirect('/projects/' . $projectId . '/items/' . $itemId . '?done=' . ($changed ? 'saved' : 'same'));
		}
	}

if (!function_exists('item_form_page'))
	{
	/**
	 * The add and change forms. $item is the item being changed (show()),
	 * or null when adding; $parentId the new item's parent, or null for the
	 * top of the project.
	 *
	 * @param array<string,mixed>|null $item
	 * @param array<string,mixed>      $values
	 * @param array<string,string>     $fields field => message
	 */
	function item_form_page(Request $request, Deps $deps, int $projectId, ?int $parentId, ?array $item, array $values, ?string $error, array $fields): Response
		{
		$items    = $deps->items();
		$head     = $deps->projects()->head($projectId);
		$can      = $items->abilities($projectId);
		$creating = $item === null;
		$parent   = null;

		if (!$can['view'])
			{
			throw new NotFound();
			}

		if ($creating)
			{
			$level = 1;

			if ($parentId !== null)
				{
				$parent = items_load($deps, $projectId, $parentId);
				$level  = (int) $parent['level'] + 1;
				}

			if (!$can['add'])
				{
				if (!$can['workable'])
					{
					return project_show_page($request, $deps, $projectId, 'This ' . bfm_label('project', false, true) . ' is archived. Unarchive it to add ' . bfm_label('item', true, true) . '.');
					}

				throw new Forbidden('You do not have permission to do that here.');
				}

			if (!isset($can['names'][$level]))
				{
				return $parent === null
					? project_show_page($request, $deps, $projectId, 'This ' . bfm_label('project', false, true) . ' has no level names yet. Name its levels on its Setup page first.')
					: item_page($request, $deps, $parent, 'This ' . bfm_label('project', false, true) . ' names ' . $can['levels'] . ' ' . ($can['levels'] === 1 ? 'level' : 'levels') . ', so nothing can be added beneath this.');
				}

			$levelName = $can['names'][$level];
			}
		else
			{
			$levelName = (string) $item['levelName'];
			}

		$values += items_blank_values();

		return projects_render($deps, 'items/form', [
			'head'       => $head,
			'tab'        => 'overview',
			'creating'   => $creating,
			'item'       => $item,
			'parent'     => $parent,
			'levelName'  => $levelName,
			'values'     => $values,
			'chosen'     => array_flip(array_map('intval', (array) $values['assignees'])),
			'error'      => $error,
			'fields'     => $fields,
			'people'     => $items->assignable($projectId),
			'priorities' => [1 => 'High', 2 => 'Normal', 3 => 'Low'],
			'help'       => '**bold**, *italic*, - list, 1. numbered list, [link](https://...)',
			'zone'       => $can['zone'],
			'back'       => $request->post('back', (string) $request->query('back', '')) === 'item' ? 'item' : '', // word: a key
			'viewQuery'  => substr(items_view_query(items_posted_view($request, $request->isPost() ? 'post' : 'query')), 1),
			]);
		}
	}

// ========================================================= add several

if (!function_exists('items_several_form'))
	{
	function items_several_form(Request $request, Deps $deps): Response
		{
		$projectId = projects_id($request);
		$raw       = (string) $request->query('parent', '');

		return items_several_page($request, $deps, $projectId, $raw === '' ? null : items_int($raw), '', null, null, []);
		}
	}

if (!function_exists('items_several'))
	{
	/**
	 * "Add several" (plan section 10). action=preview (or nothing) shows the
	 * tree as it would be made, nothing saved; action=save posts the same
	 * text again and the service reads it afresh: saved only when no line is
	 * wrong, else the preview again with the lines marked.
	 */
	function items_several(Request $request, Deps $deps): Response
		{
		$projectId = projects_id($request);
		$raw       = (string) $request->post('parent', '');
		$parentId  = $raw === '' ? null : items_int($raw);
		$text      = (string) $request->post('text', '');
		$save      = $request->post('action') === 'save';

		try
			{
			$result = $deps->items()->addSeveral($projectId, $parentId, $text, $save);
			}
		catch (ItemRefused $e)
			{
			return items_several_page($request, $deps, $projectId, $parentId, $text, null, $e->getMessage(), $e->fields);
			}

		if ($result['made'] !== [])
			{
			return $parentId === null
				? Response::redirect('/projects/' . $projectId . '?done=items-added#items')
				: Response::redirect('/projects/' . $projectId . '/items/' . $parentId . '?done=items-added');
			}

		$error = $save ? 'Nothing was added: correct the marked lines first.' : null;

		return items_several_page($request, $deps, $projectId, $parentId, $text, $result, $error, []);
		}
	}

if (!function_exists('items_several_page'))
	{
	/**
	 * The "Add several" page: the text box, and after Preview the tree as it
	 * would be made. $result is addSeveral()'s answer, or null before the
	 * first preview.
	 *
	 * @param array{rows:list<array<string,mixed>>, errors:int, made:list<int>}|null $result
	 * @param array<string,string> $fields
	 */
	function items_several_page(Request $request, Deps $deps, int $projectId, ?int $parentId, string $text, ?array $result, ?string $error, array $fields): Response
		{
		$items  = $deps->items();
		$head   = $deps->projects()->head($projectId);
		$can    = $items->abilities($projectId);
		$parent = null;

		if (!$can['view'])
			{
			throw new NotFound();
			}

		if ($parentId !== null)
			{
			$parent = items_load($deps, $projectId, $parentId);
			}

		if (!$can['add'])
			{
			if (!$can['workable'])
				{
				return project_show_page($request, $deps, $projectId, 'This ' . bfm_label('project', false, true) . ' is archived. Unarchive it to add ' . bfm_label('item', true, true) . '.');
				}

			throw new Forbidden('You do not have permission to do that here.');
			}

		$level = $parent === null ? 1 : (int) $parent['level'] + 1;

		if (!isset($can['names'][$level]))
			{
			return $parent === null
				? project_show_page($request, $deps, $projectId, 'This ' . bfm_label('project', false, true) . ' has no level names yet. Name its levels on its Setup page first.')
				: item_page($request, $deps, $parent, 'This ' . bfm_label('project', false, true) . ' names ' . $can['levels'] . ' ' . ($can['levels'] === 1 ? 'level' : 'levels') . ', so nothing can be added beneath this.');
			}

		// What each indent makes: "Lessons", then one step in "Assignments".
		$steps = [];

		for ($l = $level; $l <= $can['levels']; $l++)
			{
			$steps[] = ['indent' => $l - $level, 'plural' => (string) ($can['plurals'][$l] ?? $can['names'][$l])];
			}

		$rows = [];

		foreach ($result['rows'] ?? [] as $r)
			{
			$rows[] = $r + ['shownDepth' => min((int) $r['depth'], 3)];
			}

		return projects_render($deps, 'items/several', [
			'head'    => $head,
			'tab'     => 'overview',
			'parent'  => $parent,
			'level'   => $level,
			'steps'   => $steps,
			'text'    => $text,
			'rows'    => $rows,
			'checked' => $result !== null,
			'errors'  => $result['errors'] ?? 0,
			'error'   => $error,
			'fields'  => $fields,
			'max'     => ItemService::SEVERAL_MAX,
			]);
		}
	}

// ===================================================== done, reopen, delete

if (!function_exists('item_done_form'))
	{
	function item_done_form(Request $request, Deps $deps): Response
		{
		return item_confirm_page($request, $deps, 'complete', null);
		}
	}

if (!function_exists('item_reopen_form'))
	{
	function item_reopen_form(Request $request, Deps $deps): Response
		{
		return item_confirm_page($request, $deps, 'reopen', null);
		}
	}

if (!function_exists('item_delete_form'))
	{
	function item_delete_form(Request $request, Deps $deps): Response
		{
		return item_confirm_page($request, $deps, 'delete', null);
		}
	}

if (!function_exists('item_done'))
	{
	function item_done(Request $request, Deps $deps): Response
		{
		return item_state_change($request, $deps, 'complete');
		}
	}

if (!function_exists('item_reopen'))
	{
	function item_reopen(Request $request, Deps $deps): Response
		{
		return item_state_change($request, $deps, 'reopen');
		}
	}

if (!function_exists('item_delete'))
	{
	function item_delete(Request $request, Deps $deps): Response
		{
		return item_state_change($request, $deps, 'delete');
		}
	}

if (!function_exists('item_state_change'))
	{
	/**
	 * Done, reopen, delete. Done and reopen are one click (no page) when
	 * they reach nothing but the item; when they would reach items beneath,
	 * a post without confirm=1 is sent to the page listing them first
	 * (plan section 8). Delete always comes from its page.
	 */
	function item_state_change(Request $request, Deps $deps, string $action): Response
		{
		[$projectId, $itemId] = items_ids($request);
		items_require($deps, $projectId, $itemId);

		$items = $deps->items();
		$json  = items_wants_json($request);

		try
			{
			if ($action !== 'delete' && $request->post('confirm') !== '1' && count($items->affected($itemId, $action)) > 1)
				{
				$to = '/projects/' . $projectId . '/items/' . $itemId . '/' . ($action === 'complete' ? 'done' : 'reopen') . items_back_query($request);

				return $json ? Response::json(['ok' => true, 'redirect' => $to]) : Response::redirect($to);
				}

			match ($action)
				{
				'complete' => $items->complete($itemId),
				'reopen'   => $items->reopen($itemId),
				'delete'   => $items->delete($itemId),
				};
			}
		catch (ItemRefused $e)
			{
			if ($json)
				{
				return Response::json(['ok' => false, 'message' => $e->getMessage()], 400);
				}

			return $request->post('confirm') === '1' || $action === 'delete'
				? item_confirm_page($request, $deps, $action, $e->getMessage())
				: items_back_page($request, $deps, $projectId, $itemId, $e->getMessage());
			}

		if ($json)
			{
			return Response::json(['ok' => true]);
			}

		if ($action === 'delete')
			{
			return items_list_redirect($request, $projectId, 'item-deleted', null);
			}

		$code = $action === 'complete' ? 'done' : 'reopened';

		return $request->post('back') === 'item'
			? Response::redirect('/projects/' . $projectId . '/items/' . $itemId . '?done=' . $code)
			: items_list_redirect($request, $projectId, 'item-' . $code, $itemId);
		}
	}

if (!function_exists('item_confirm_page'))
	{
	/**
	 * "This will reach:" and the one button (Q5 A), for done, reopen and
	 * delete. The list comes from ItemService::affected() (404 for an item
	 * the person may not see).
	 */
	function item_confirm_page(Request $request, Deps $deps, string $action, ?string $error): Response
		{
		[$projectId, $itemId] = items_ids($request);

		$i     = items_load($deps, $projectId, $itemId);
		$items = $deps->items();
		$can   = $items->abilities($projectId);

		if ($action === 'delete' && !$i['can']['change'])
			{
			throw new Forbidden('You do not have permission to do that here.');
			}

		if ($action !== 'delete' && !$i['can']['done'])
			{
			throw new Forbidden('You do not have permission to do that here.');
			}

		if ($error === null && (($action === 'complete' && $i['completedAt'] !== null) || ($action === 'reopen' && $i['completedAt'] === null)))
			{
			return Response::redirect('/projects/' . $projectId . '/items/' . $itemId);
			}

		$affected = array_map(static fn (array $a): array => $a + ['levelName' => $can['names'][$a['level']] ?? ''], $items->affected($itemId, $action));

		$text = match ($action)
			{
			'complete' => ['Mark done', 'These will be marked done. Reopening "' . $i['title'] . '" later reopens exactly these; one marked done earlier on its own stays done.', 'Mark done', 'done'],
			'reopen'   => ['Reopen', 'These were marked done together and will be reopened together.', 'Reopen', 'reopen'],
			'delete'   => ['Delete', 'These go to this ' . bfm_label('project', false, true) . '\'s bin. They can be restored together for ' . $deps->projects()->binDays() . ' days; after that they are removed for good.', 'Move to the bin', 'delete'],
			default    => throw new NotFound(),
			};

		$back = (string) ($request->isPost() ? $request->post('back', '') : $request->query('back', ''));

		return projects_render($deps, 'items/confirm', [
			'head'      => $deps->projects()->head($projectId),
			'tab'       => 'overview',
			'i'         => $i,
			'title'     => $text[0],
			'about'     => $text[1],
			'button'    => $text[2],
			'route'     => $text[3],
			'danger'    => $action === 'delete',
			'affected'  => $affected,
			'error'     => $error,
			'back'      => $back === 'item' ? 'item' : '', // word: a key
			'viewQuery' => substr(items_view_query(items_posted_view($request, $request->isPost() ? 'post' : 'query')), 1),
			]);
		}
	}

// ========================================================== the item bin

if (!function_exists('project_item_bin'))
	{
	function project_item_bin(Request $request, Deps $deps): Response
		{
		return items_bin_page($request, $deps, projects_id($request), null);
		}
	}

if (!function_exists('items_bin_page'))
	{
	/**
	 * The project's bin (plan section 7): items clicked into the bin that
	 * the person could restore, each with the date it is removed for good.
	 */
	function items_bin_page(Request $request, Deps $deps, int $projectId, ?string $error): Response
		{
		$head  = $deps->projects()->head($projectId);
		$items = $deps->items();
		$can   = $items->abilities($projectId);
		$rows  = [];

		foreach ($items->binList($projectId) as $b)
			{
			$rows[] = $b + [
				'levelName'   => $can['names'][$b['level']] ?? '',
				'deletedText' => projects_when($deps, $b['deletedAt']),
				'removedText' => projects_day($b['removedOn']),
				];
			}

		// C3 section 6: binned discussions, and comments deleted one by one.
		$discussions = [];
		$comments    = [];

		if ($deps->discussions()->abilities($projectId)['view'])
			{
			foreach ($deps->discussions()->binList($projectId) as $b)
				{
				$discussions[] = $b + [
					'deletedText' => projects_when($deps, $b['deletedAt']),
					'removedText' => projects_day($b['removedOn']),
					];
				}

			foreach ($deps->comments()->binList($projectId) as $b)
				{
				$comments[] = $b + [
					'thingPath'   => comments_thing_path($b['kind'], $projectId, $b['thingId']),
					'deletedText' => projects_when($deps, $b['deletedAt']),
					'removedText' => projects_day($b['removedOn']),
					];
				}
			}

		// M1 Part 10 step 19d (P10-Q6 A): module rows in this project's bin
		// the person could restore, under each module's name.
		$modules = [];

		foreach (items_module_bin($deps, $projectId) as $section)
			{
			foreach ($section['rows'] as $n => $b)
				{
				$section['rows'][$n] = $b + [
					'deletedText' => projects_when($deps, $b['deletedAt']),
					'removedText' => projects_day($b['removedOn']),
					];
				}

			$modules[] = $section;
			}

		return projects_render($deps, 'projects/item-bin', [
			'head'     => $head,
			'tab'      => 'bin',
			'notice'   => $error === null ? projects_notice($request, [
				'deleted'          => 'Moved to the bin. It can be restored from here until the date shown.',
				'purged'           => 'Deleted for good.',
				'comment-restored' => bfm_label('comment') . ' restored, in its place in the thread.',
				'row-restored'     => 'Restored.',
				]) : null,
			'error'    => $error,
			'rows'     => $rows,
			'discussions' => $discussions,
			'comments'    => $comments,
			'modules'     => $modules,
			'days'     => $deps->projects()->binDays(),
			'canPurge' => $can['purge'],
			'workable' => $can['workable'],
			]);
		}
	}

if (!function_exists('items_module_bin'))
	{
	/**
	 * The project's binned module rows the person could restore
	 * (ModuleBin::list), or none when this Deps has no module bin (one built
	 * by hand).
	 *
	 * @return list<array{module:string, name:string, rows:list<array<string,mixed>>}>
	 */
	function items_module_bin(Deps $deps, int $projectId): array
		{
		try
			{
			$bin = $deps->moduleBin();
			}
		catch (\LogicException)
			{
			return [];
			}

		return $bin->list($projectId);
		}
	}

// ============================================ module rows in the bin (M1 19d)

if (!function_exists('module_row_ids'))
	{
	/**
	 * The address's project, module, table and row
	 * (/projects/{id}/bin/{module}/{table}/{row}/...).
	 *
	 * @return array{0:int, 1:string, 2:string, 3:int}
	 */
	function module_row_ids(Request $request): array
		{
		return [
			(int) $request->route('id', '0'),
			(string) $request->route('module', ''),
			(string) $request->route('table', ''),
			(int) $request->route('row', '0'),
			];
		}
	}

if (!function_exists('module_row_restore'))
	{
	/**
	 * Restore a module row from the project's bin (P10-Q6 A): a holder of
	 * one of its table's remove permissions there. Back to the Bin page.
	 */
	function module_row_restore(Request $request, Deps $deps): Response
		{
		[$projectId, $module, $table, $rowId] = module_row_ids($request);
		$deps->projects()->head($projectId);

		try
			{
			$deps->moduleBin()->restore($projectId, $module, $table, $rowId);
			}
		catch (\Bfm\Core\Modules\ModuleRefused $e)
			{
			return items_bin_page($request, $deps, $projectId, $e->getMessage());
			}

		return Response::redirect('/projects/' . $projectId . '/bin?done=row-restored');
		}
	}

if (!function_exists('module_row_purge_form'))
	{
	function module_row_purge_form(Request $request, Deps $deps): Response
		{
		return module_row_purge_page($request, $deps, null, []);
		}
	}

if (!function_exists('module_row_purge'))
	{
	function module_row_purge(Request $request, Deps $deps): Response
		{
		[$projectId, $module, $table, $rowId] = module_row_ids($request);
		$deps->projects()->head($projectId);

		try
			{
			$deps->moduleBin()->purgeNow($projectId, $module, $table, $rowId, (string) $request->post('confirm_title', ''));
			}
		catch (\Bfm\Core\Modules\ModuleRefused $e)
			{
			return module_row_purge_page($request, $deps, $e->getMessage(),
				$e->field === null ? [] : [$e->field => 'The name does not match.']);
			}

		return Response::redirect('/projects/' . $projectId . '/bin?done=purged');
		}
	}

if (!function_exists('module_row_purge_page'))
	{
	/**
	 * Delete a module row for good (settings.manage, the name typed exactly,
	 * as items). 404 first for a row not in this project's bin.
	 *
	 * @param array<string,string> $fields
	 */
	function module_row_purge_page(Request $request, Deps $deps, ?string $error, array $fields): Response
		{
		[$projectId, $module, $table, $rowId] = module_row_ids($request);
		$head = $deps->projects()->head($projectId);

		return projects_render($deps, 'projects/module-purge', [
			'head'   => $head,
			'tab'    => 'bin',
			'b'      => $deps->moduleBin()->purgeRow($projectId, $module, $table, $rowId),
			'error'  => $error,
			'fields' => $fields,
			]);
		}
	}

if (!function_exists('item_restore'))
	{
	function item_restore(Request $request, Deps $deps): Response
		{
		[$projectId, $itemId] = items_ids($request);
		items_require($deps, $projectId, $itemId, true);

		try
			{
			$deps->items()->restore($itemId);
			}
		catch (ItemRefused $e)
			{
			return items_bin_page($request, $deps, $projectId, $e->getMessage());
			}

		return Response::redirect('/projects/' . $projectId . '/items/' . $itemId . '?done=restored');
		}
	}

if (!function_exists('item_purge_form'))
	{
	function item_purge_form(Request $request, Deps $deps): Response
		{
		return item_purge_page($request, $deps, null, []);
		}
	}

if (!function_exists('item_purge'))
	{
	function item_purge(Request $request, Deps $deps): Response
		{
		[$projectId, $itemId] = items_ids($request);
		items_require($deps, $projectId, $itemId, true);

		try
			{
			$deps->items()->purgeNow($itemId, (string) $request->post('confirm_title', ''));
			}
		catch (ItemRefused $e)
			{
			return item_purge_page($request, $deps, $e->getMessage(), $e->fields);
			}

		return Response::redirect('/projects/' . $projectId . '/bin?done=purged');
		}
	}

if (!function_exists('item_purge_page'))
	{
	/**
	 * Delete for good (settings.manage, as projects): only an item that was
	 * clicked into the bin; everything that went in with it goes too. 404
	 * first for an item not in this project's bin.
	 *
	 * @param array<string,string> $fields
	 */
	function item_purge_page(Request $request, Deps $deps, ?string $error, array $fields): Response
		{
		[$projectId, $itemId] = items_ids($request);
		items_require($deps, $projectId, $itemId, true);

		$deps->permissions()->require('settings.manage');

		$b = $deps->items()->binnedItem($itemId);

		if (!$b['clicked'])
			{
			return items_bin_page($request, $deps, $projectId, 'That went into the bin with another ' . bfm_label('item', false, true) . '. Delete that one for good instead.');
			}

		return projects_render($deps, 'items/purge', [
			'head'   => $deps->projects()->head($projectId),
			'tab'    => 'bin',
			'b'      => $b,
			'error'  => $error,
			'fields' => $fields,
			]);
		}
	}

// ================================================================= order

if (!function_exists('item_up'))
	{
	function item_up(Request $request, Deps $deps): Response
		{
		return item_step_change($request, $deps, -1);
		}
	}

if (!function_exists('item_down'))
	{
	function item_down(Request $request, Deps $deps): Response
		{
		return item_step_change($request, $deps, 1);
		}
	}

if (!function_exists('item_step_change'))
	{
	function item_step_change(Request $request, Deps $deps, int $direction): Response
		{
		[$projectId, $itemId] = items_ids($request);
		items_require($deps, $projectId, $itemId);

		try
			{
			$deps->items()->step($itemId, $direction, items_posted_view($request)['finished']);
			}
		catch (ItemRefused $e)
			{
			return items_wants_json($request)
				? Response::json(['ok' => false, 'message' => $e->getMessage()], 400)
				: items_back_page($request, $deps, $projectId, $itemId, $e->getMessage());
			}

		if (items_wants_json($request))
			{
			return Response::json(['ok' => true]);
			}

		return $request->post('back') === 'item'
			? Response::redirect('/projects/' . $projectId . '/items/' . $itemId)
			: items_list_redirect($request, $projectId, null, $itemId);
		}
	}

if (!function_exists('items_order'))
	{
	/**
	 * Drag to reorder (items.js): the whole order of one set of siblings.
	 * The page sends the ones it shows; reorder() puts back the finished ones
	 * it left out and refuses a list out of date.
	 */
	function items_order(Request $request, Deps $deps): Response
		{
		$projectId = projects_id($request);
		$raw       = (string) $request->post('parent', '');
		$parentId  = $raw === '' ? null : items_int($raw);
		$ids       = items_ids_from($request->postArray('ids'));

		try
			{
			$deps->items()->reorder($projectId, $parentId, $ids);
			}
		catch (ItemRefused $e)
			{
			return items_wants_json($request)
				? Response::json(['ok' => false, 'message' => $e->getMessage()], 400)
				: project_show_page($request, $deps, $projectId, $e->getMessage());
			}

		return items_wants_json($request)
			? Response::json(['ok' => true])
			: items_list_redirect($request, $projectId, null, null);
		}
	}

// ================================================================== move

if (!function_exists('item_move_form'))
	{
	function item_move_form(Request $request, Deps $deps): Response
		{
		return item_move_page($request, $deps, null);
		}
	}

if (!function_exists('item_move_page'))
	{
	/**
	 * Where to (Q10 B with Q1 A): the places one level above the item, or
	 * the top of a project for a level-1 item, grouped by project.
	 */
	function item_move_page(Request $request, Deps $deps, ?string $error): Response
		{
		[$projectId, $itemId] = items_ids($request);

		$i      = items_load($deps, $projectId, $itemId);
		$groups = [];
		$others = false;

		foreach ($deps->items()->moveTargets($itemId) as $t)
			{
			$groups[$t['projectId']] ??= ['name' => $t['projectName'], 'here' => $t['projectId'] === $projectId, 'places' => []];
			$groups[$t['projectId']]['places'][] = [
				'value'   => $t['projectId'] . '-' . ($t['parentId'] ?? 'top'),
				'title'   => $t['title'],
				'current' => $t['current'],
				];
			$others = $others || !$t['current'];
			}

		return projects_render($deps, 'items/move', [
			'head'     => $deps->projects()->head($projectId),
			'tab'      => 'overview',
			'i'        => $i,
			'groups'   => array_values($groups),
			'anywhere' => $others,
			'error'    => $error,
			]);
		}
	}

if (!function_exists('item_move_review'))
	{
	function item_move_review(Request $request, Deps $deps): Response
		{
		[$projectId, $itemId] = items_ids($request);
		items_require($deps, $projectId, $itemId);

		$to = items_move_target($request);

		if ($to === null)
			{
			return item_move_page($request, $deps, 'Choose where to move it.');
			}

		try
			{
			$review = $deps->items()->moveReview($itemId, $to[0], $to[1]);
			}
		catch (ItemRefused $e)
			{
			return item_move_page($request, $deps, $e->getMessage());
			}

		return item_move_review_page($request, $deps, $to, $review, null);
		}
	}

if (!function_exists('item_move'))
	{
	function item_move(Request $request, Deps $deps): Response
		{
		[$projectId, $itemId] = items_ids($request);
		items_require($deps, $projectId, $itemId);

		$to          = items_move_target($request);
		$fingerprint = (string) $request->post('fingerprint', '');

		if ($to === null || preg_match('/\A[0-9a-f]{64}\z/', $fingerprint) !== 1)
			{
			return item_move_page($request, $deps, 'Choose where to move it, then check the review.');
			}

		$items = $deps->items();

		try
			{
			$items->move($itemId, $to[0], $to[1], $fingerprint);
			}
		catch (ItemRefused $e)
			{
			try
				{
				// Show the review as it stands now, with the reason.
				return item_move_review_page($request, $deps, $to, $items->moveReview($itemId, $to[0], $to[1]), $e->getMessage());
				}
			catch (ItemRefused $again)
				{
				return item_move_page($request, $deps, $again->getMessage());
				}
			}

		return Response::redirect('/projects/' . $to[0] . '/items/' . $itemId . '?done=moved');
		}
	}

if (!function_exists('item_move_review_page'))
	{
	/**
	 * @param array{0:int, 1:?int} $to
	 * @param array{gains:list<string>, losses:list<string>, from:string, to:string, fingerprint:string} $review
	 */
	function item_move_review_page(Request $request, Deps $deps, array $to, array $review, ?string $error): Response
		{
		[$projectId, $itemId] = items_ids($request);

		// C3 section 4: comments go with the item and everything beneath it.
		$ids      = array_values(array_filter(array_map(static fn (array $a): int => (int) ($a['id'] ?? 0), $deps->items()->affected($itemId, 'delete'))));
		$comments = 0;

		foreach ($deps->comments()->counts('item', $ids) as $n)
			{
			$comments += $n['total'];
			}

		return projects_render($deps, 'items/move-review', [
			'head'     => $deps->projects()->head($projectId),
			'tab'      => 'overview',
			'i'        => items_load($deps, $projectId, $itemId),
			'review'   => $review,
			'target'   => $to[0] . '-' . ($to[1] ?? 'top'),
			'error'    => $error,
			'comments' => $comments,
			]);
		}
	}

// ================================================================ shared

if (!function_exists('items_ids'))
	{
	/** @return array{0:int, 1:int} project id, item id from the address */
	function items_ids(Request $request): array
		{
		return [(int) $request->route('id', '0'), (int) $request->route('item', '0')];
		}
	}

if (!function_exists('items_require'))
	{
	/**
	 * 404 unless the item is one the person may see, in the project the
	 * address names (in the bin, with $binned).
	 */
	function items_require(Deps $deps, int $projectId, int $itemId, bool $binned = false): void
		{
		if ($deps->items()->projectOf($itemId, $binned) !== $projectId)
			{
			throw new NotFound();
			}
		}
	}

if (!function_exists('items_load'))
	{
	/**
	 * ItemService::show() for an item in the project the address names.
	 *
	 * @return array<string,mixed>
	 */
	function items_load(Deps $deps, int $projectId, int $itemId): array
		{
		$i = $deps->items()->show($itemId);

		if ($i['projectId'] !== $projectId)
			{
			throw new NotFound();
			}

		return $i;
		}
	}

if (!function_exists('items_int'))
	{
	/** A positive whole number from a form field or the address, or a 400. */
	function items_int(string $raw): int
		{
		if (preg_match('/\A[1-9]\d{0,17}\z/', $raw) !== 1)
			{
			throw new BadRequest('That is not an item.'); // word: a forged post's reason
			}

		return (int) $raw;
		}
	}

if (!function_exists('items_ids_from'))
	{
	/**
	 * Ids from a posted list (assignees[], ids[]): positive whole numbers
	 * only, each once, at most 1000. Anything else is a 400.
	 *
	 * @param array<array-key,mixed> $posted
	 * @return list<int>
	 */
	function items_ids_from(array $posted): array
		{
		if (count($posted) > 1000)
			{
			throw new BadRequest('Too many entries.');
			}

		$out = [];

		foreach ($posted as $v)
			{
			if (!is_string($v))
				{
				throw new BadRequest('A list entry was not a single value.');
				}

			$out[] = items_int($v);
			}

		return array_values(array_unique($out));
		}
	}

if (!function_exists('items_form_input'))
	{
	/**
	 * The add and change forms' detail fields, as the service takes them:
	 * only those posted. A field left out takes the service's default when
	 * adding (the quick-add form sends a title only) and stays as it is
	 * when changing.
	 *
	 * @return array<string,string>
	 */
	function items_form_input(Request $request): array
		{
		$input = [];

		foreach (['title', 'notes', 'start_on', 'due_on', 'due_time', 'priority'] as $k)
			{
			$v = $request->post($k);

			if ($v !== null)
				{
				$input[$k] = $v;
				}
			}

		return $input;
		}
	}

if (!function_exists('items_blank_values'))
	{
	/** @return array<string,mixed> */
	function items_blank_values(): array
		{
		return [
			'title'     => '',
			'notes'     => '',
			'start_on'  => '',
			'due_on'    => '',
			'due_time'  => '',
			'priority'  => '2',
			'assignees' => [],
			'one_each'  => false,
			];
		}
	}

if (!function_exists('items_values_of'))
	{
	/**
	 * The change form's values from show().
	 *
	 * @param array<string,mixed> $i
	 * @return array<string,mixed>
	 */
	function items_values_of(array $i): array
		{
		return [
			'title'    => (string) $i['title'],
			'notes'    => (string) ($i['notes'] ?? ''),
			'start_on' => (string) $i['startOn'],
			'due_on'   => (string) $i['form']['due_on'],
			'due_time' => (string) $i['form']['due_time'],
			'priority' => (string) $i['priority'],
			'one_each' => false,
			];
		}
	}

if (!function_exists('items_move_target'))
	{
	/**
	 * The chosen place, "projectId-parentId" or "projectId-top", as
	 * [project id, parent id or null], or null when none was chosen.
	 *
	 * @return array{0:int, 1:?int}|null
	 */
	function items_move_target(Request $request): ?array
		{
		$raw = (string) $request->post('to', '');

		if (preg_match('/\A([1-9]\d{0,17})-(top|[1-9]\d{0,17})\z/', $raw, $m) !== 1)
			{
			return null;
			}

		return [(int) $m[1], $m[2] === 'top' ? null : (int) $m[2]];
		}
	}

if (!function_exists('items_wants_json'))
	{
	/** items.js asks for JSON; a plain form does not. */
	function items_wants_json(Request $request): bool
		{
		return str_contains((string) $request->header('Accept'), 'application/json');
		}
	}

if (!function_exists('items_refusal_words'))
	{
	/** A refusal's message, with the field messages when there are any (for script). */
	function items_refusal_words(ItemRefused $e): string
		{
		return $e->fields === [] ? $e->getMessage() : implode(' ', array_values($e->fields));
		}
	}

if (!function_exists('items_back_query'))
	{
	/** "?back=item" or "?view=..." for a confirm page, so its form returns to where the click came from. */
	function items_back_query(Request $request): string
		{
		if ($request->post('back') === 'item')
			{
			return '?back=item';
			}

		$view = substr(items_view_query(items_posted_view($request)), 1);

		return $view === '' ? '' : '?' . http_build_query(['view' => $view]);
		}
	}

if (!function_exists('items_list_redirect'))
	{
	/** Back to the project page, in the view the form came from, with ?done= and the row in view. */
	function items_list_redirect(Request $request, int $projectId, ?string $code, ?int $itemId): Response
		{
		$view  = items_view_query(items_posted_view($request));
		$query = $view;

		if ($code !== null)
			{
			$query .= ($query === '' ? '?' : '&') . 'done=' . $code;
			}

		return Response::redirect('/projects/' . $projectId . $query . ($itemId === null ? '#items' : '#item-' . $itemId));
		}
	}

if (!function_exists('items_back_page'))
	{
	/** A refusal shown where the click came from: the item page or the project page. */
	function items_back_page(Request $request, Deps $deps, int $projectId, int $itemId, string $error): Response
		{
		return $request->post('back') === 'item'
			? item_page($request, $deps, items_load($deps, $projectId, $itemId), $error)
			: project_show_page($request, $deps, $projectId, $error);
		}
	}
