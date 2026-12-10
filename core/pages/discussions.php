<?php
declare(strict_types=1);

/**
 * Discussion pages (C3-BUILDPLAN.md section 9; Q1 C). All inside
 * RequireLogin.
 *
 *   GET  /projects/{id}/discussions?tag=            the list            discussions_index
 *   GET  /projects/{id}/discussions/new             start one           discussion_new_form
 *   POST /projects/{id}/discussions/new                                 discussion_create
 *   GET  /projects/{id}/discussions/{d}             post and thread     discussion_show
 *   GET  /projects/{id}/discussions/{d}/edit        title and post      discussion_edit_form
 *   POST /projects/{id}/discussions/{d}/edit                            discussion_update
 *   GET  /projects/{id}/discussions/{d}/delete      confirm             discussion_delete_form
 *   POST /projects/{id}/discussions/{d}/delete      into the bin        discussion_delete
 *   POST /projects/{id}/discussions/{d}/restore     from the bin        discussion_restore
 *   GET  /projects/{id}/discussions/{d}/purge       type the title      discussion_purge_form
 *   POST /projects/{id}/discussions/{d}/purge                           discussion_purge
 *   GET  /projects/{id}/discussions/{d}/move        where to            discussion_move_form
 *   POST /projects/{id}/discussions/{d}/move/review who gains, loses    discussion_move_review
 *   POST /projects/{id}/discussions/{d}/move                            discussion_move
 *   POST /projects/{id}/discussions/{d}/comments    add a comment       discussion_comment_add
 *   GET  /projects/{id}/discussions/{d}/comments?before=  50 earlier    discussion_comments_earlier
 *   POST /projects/{id}/discussions/{d}/close-comments | open-comments  discussion_comments_close, _open
 *   GET  /projects/{id}/discussions/{d}/comments/people  the @ list     discussion_comments_people (JSON)
 *   GET  /projects/{id}/discussions/people          the @ list, new one discussions_new_people (JSON)
 *
 * Every check is made by DiscussionService (Deps::discussions()) and, for
 * the thread, CommentService. A discussion the person may not see, or one
 * whose address names another project, answers 404 (the discussion page
 * itself redirects to where it is now, after a move, as items).
 */

use Bfm\Core\Comments\CommentRefused;
use Bfm\Core\Deps;
use Bfm\Core\Discussions\DiscussionService;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Text\Markdown;

require_once __DIR__ . '/projects.php';
require_once __DIR__ . '/comments.php';
// C5: badges, the Tag filter, the discussion page's Tags section.
require_once __DIR__ . '/tags.php';

// ================================================================ lists

if (!function_exists('discussions_index'))
	{
	function discussions_index(Request $request, Deps $deps): Response
		{
		$projectId = projects_id($request);
		$ds        = $deps->discussions();
		$all       = $ds->list($projectId);

		// C5 (Q5 B): ?tag=ID keeps only discussions carrying it; a tag the
		// reader does not see in this project is ignored.
		$tag    = tags_query_tag($request);
		$tagged = $tag === null ? null : tags_filter_ids($deps, 'discussion', $tag, $projectId);
		$tag    = $tagged === null ? null : $tag;
		$shown  = $tagged === null ? $all : array_values(array_filter($all, static fn (array $d): bool => isset($tagged[(int) $d['id']])));
		$rows   = tags_add_to_rows($deps, 'discussion', array_map(static fn (array $d): array => discussions_row($deps, $d), $shown));
		$filter = tags_filter_data($deps, $projectId, $tag, '/projects/' . $projectId . '/discussions', [], 'discussions');

		$deps->actingFor()->noteProject($projectId);

		// The bin's link goes in the template, after the notice's words.
		return projects_render($deps, 'discussions/index', [
			'head'      => $deps->projects()->head($projectId),
			'tab'       => 'overview',
			'notice'    => projects_notice($request, [
				'deleted' => bfm_label('discussion') . ' moved to the bin, with its ' . bfm_label('comment', true, true) . '. It can be restored for ' . $deps->projects()->binDays() . ' days from',
				]),
			'binNotice' => $request->query('done') === 'deleted',
			'rows'      => $rows,
			'total'     => count($all),
			'tagFilter' => $filter,
			'tagName'   => tags_name_of($filter, $tag),
			'can'       => $ds->abilities($projectId),
			]);
		}
	}

if (!function_exists('discussions_block_data'))
	{
	/**
	 * The project page's Discussions block (section 9): the 5 with the
	 * latest activity, and how many there are. Null without comment.view.
	 *
	 * @return array{rows:list<array<string,mixed>>, total:int, can:array<string,bool>}|null
	 */
	function discussions_block_data(Deps $deps, int $projectId): ?array
		{
		$ds  = $deps->discussions();
		$can = $ds->abilities($projectId);

		if (!$can['view'])
			{
			return null;
			}

		$all = $ds->list($projectId);

		return [
			'rows'  => tags_add_to_rows($deps, 'discussion', array_map(static fn (array $d): array => discussions_row($deps, $d), array_slice($all, 0, 5))),
			'total' => count($all),
			'can'   => $can,
			];
		}
	}

if (!function_exists('discussions_row'))
	{
	/**
	 * @param array<string,mixed> $d DiscussionService::list() row
	 * @return array<string,mixed>
	 */
	function discussions_row(Deps $deps, array $d): array
		{
		return $d + [
			'lastText'     => (string) projects_when($deps, $d['lastActivityAt']),
			'commentsText' => $d['comments'] . ' ' . bfm_label('comment', $d['comments'] !== 1, true),
			// Q13 B: "M new", linked to the thread's "New" line.
			'newCount'     => (int) $d['new'],
			];
		}
	}

// ============================================================ start one

if (!function_exists('discussion_new_form'))
	{
	function discussion_new_form(Request $request, Deps $deps): Response
		{
		$projectId = projects_id($request);
		$can       = $deps->discussions()->abilities($projectId);

		if (!$can['view'])
			{
			throw new NotFound();
			}

		if (!$can['start'])
			{
			if (!$can['workable'])
				{
				return project_show_page($request, $deps, $projectId, 'This ' . bfm_label('project', false, true) . ' is archived. Unarchive it to start ' . bfm_label('discussion', true, true) . '.');
				}

			throw new Forbidden('You do not have permission to do that here.');
			}

		return discussions_form_page($deps, $projectId, null, ['title' => '', 'body' => ''], null, []);
		}
	}

if (!function_exists('discussion_create'))
	{
	function discussion_create(Request $request, Deps $deps): Response
		{
		$projectId = projects_id($request);
		$values    = ['title' => (string) $request->post('title', ''), 'body' => (string) $request->post('body', '')];

		try
			{
			$id = $deps->discussions()->start($projectId, $values['title'], $values['body']);
			}
		catch (CommentRefused $e)
			{
			return discussions_form_page($deps, $projectId, null, $values, $e->fields === [] ? $e->getMessage() : null, $e->fields);
			}

		return Response::redirect('/projects/' . $projectId . '/discussions/' . $id . '?done=started');
		}
	}

if (!function_exists('discussions_form_page'))
	{
	/**
	 * Start a discussion, or change one's title and opening post.
	 *
	 * @param array<string,mixed>|null $d      the discussion being changed (show()), or null when starting
	 * @param array{title:string, body:string} $values
	 * @param array<string,string> $fields
	 */
	function discussions_form_page(Deps $deps, int $projectId, ?array $d, array $values, ?string $error, array $fields): Response
		{
		return projects_render($deps, 'discussions/form', [
			'head'     => $deps->projects()->head($projectId),
			'tab'      => 'overview',
			'starting' => $d === null,
			'd'        => $d,
			'values'   => $values,
			'error'    => $error,
			'fields'   => $fields,
			'help'     => comments_help(),
			'max'      => Markdown::MAX_LENGTH,
			'titleMax' => DiscussionService::TITLE_MAX,
			'mentionUrl' => '/projects/' . $projectId . '/discussions/' . ($d === null ? 'people' : $d['id'] . '/comments/people'),
			]);
		}
	}

// ======================================================= the discussion

if (!function_exists('discussion_show'))
	{
	function discussion_show(Request $request, Deps $deps): Response
		{
		[$projectId, $discussionId] = discussions_ids($request);

		$d = $deps->discussions()->show($discussionId);

		// After a move the old address leads to where it is now.
		if ((int) $d['projectId'] !== $projectId)
			{
			return Response::redirect('/projects/' . $d['projectId'] . '/discussions/' . $discussionId);
			}

		return discussion_page($request, $deps, $d, null);
		}
	}

if (!function_exists('discussion_page'))
	{
	/**
	 * @param array<string,mixed> $d DiscussionService::show()
	 * @param array{body?:string, error?:?string, fields?:array<string,string>} $commentForm
	 */
	function discussion_page(Request $request, Deps $deps, array $d, ?string $error, array $commentForm = []): Response
		{
		$projectId = (int) $d['projectId'];

		$deps->actingFor()->noteProject($projectId);

		// Which comments are new is worked out before the visit is recorded.
		$thread = comments_thread_data($request, $deps, 'discussion', (int) $d['id'], $commentForm);
		comments_mark_seen($deps, $thread);

		// C5: its tags, and the picker (null without tag.view).
		$tagForm = tags_thing_data($deps, 'discussion', (int) $d['id'], $projectId, '/projects/' . $projectId . '/discussions/' . $d['id'] . '/tags', 'discussion');

		// C6: opening marks the opener's lines about it read; Follow.
		$deps->notifications()->opened('discussion', (int) $d['id']);

		return projects_render($deps, 'discussions/show', [
			'follow' => $deps->notifications()->followView('discussion', (int) $d['id'])
				+ ['action' => '/projects/' . $projectId . '/discussions/' . $d['id'] . '/follow'],
			'head'   => $deps->projects()->head($projectId),
			'tab'    => 'overview',
			'notice' => $error === null ? projects_notice($request, [
				'started'  => bfm_label('discussion') . ' started.',
				'saved'    => 'Saved. The post\'s earlier text is kept.',
				'same'     => 'Nothing had changed.',
				'restored' => 'Restored from the bin, with its ' . bfm_label('comment', true, true) . '.',
				'moved'    => 'Moved, with its ' . bfm_label('comment', true, true) . '.',
				] + comments_notices($deps) + tags_notices()) : null,
			'error'  => $error,
			'tagForm' => $tagForm,
			'd'      => $d,
			'post'   => comments_row($deps, $d['post']),
			'thread' => $thread,
			]);
		}
	}

if (!function_exists('discussion_edit_form'))
	{
	function discussion_edit_form(Request $request, Deps $deps): Response
		{
		$d = discussions_load($request, $deps);
		discussions_require_change($d);

		return discussions_form_page($deps, (int) $d['projectId'], $d, ['title' => (string) $d['title'], 'body' => (string) ($d['post']['body'] ?? '')], null, []);
		}
	}

if (!function_exists('discussion_update'))
	{
	function discussion_update(Request $request, Deps $deps): Response
		{
		$d      = discussions_load($request, $deps);
		$values = ['title' => (string) $request->post('title', ''), 'body' => (string) $request->post('body', '')];

		try
			{
			$changed = $deps->discussions()->update((int) $d['id'], $values['title'], $values['body']);
			}
		catch (CommentRefused $e)
			{
			return discussions_form_page($deps, (int) $d['projectId'], $d, $values, $e->fields === [] ? $e->getMessage() : null, $e->fields);
			}

		return Response::redirect('/projects/' . $d['projectId'] . '/discussions/' . $d['id'] . '?done=' . ($changed ? 'saved' : 'same'));
		}
	}

if (!function_exists('discussions_require_change'))
	{
	/** @param array<string,mixed> $d */
	function discussions_require_change(array $d): void
		{
		if (!$d['can']['change'])
			{
			throw new Forbidden('You do not have permission to do that here.');
			}
		}
	}

// ======================================================= delete, restore

if (!function_exists('discussion_delete_form'))
	{
	function discussion_delete_form(Request $request, Deps $deps): Response
		{
		$d = discussions_load($request, $deps);

		if (!$d['can']['delete'])
			{
			throw new Forbidden('You do not have permission to do that here.');
			}

		return discussions_delete_page($deps, $d, null);
		}
	}

if (!function_exists('discussions_delete_page'))
	{
	/** @param array<string,mixed> $d */
	function discussions_delete_page(Deps $deps, array $d, ?string $error): Response
		{
		$count = $deps->comments()->counts('discussion', [(int) $d['id']])[(int) $d['id']]['total'] ?? 0;

		return projects_render($deps, 'discussions/delete', [
			'head'     => $deps->projects()->head((int) $d['projectId']),
			'tab'      => 'overview',
			'd'        => $d,
			'comments' => $count,
			'days'     => $deps->projects()->binDays(),
			'error'    => $error,
			]);
		}
	}

if (!function_exists('discussion_delete'))
	{
	function discussion_delete(Request $request, Deps $deps): Response
		{
		$d = discussions_load($request, $deps);

		try
			{
			$deps->discussions()->delete((int) $d['id']);
			}
		catch (CommentRefused $e)
			{
			return discussions_delete_page($deps, $d, $e->getMessage());
			}

		return Response::redirect('/projects/' . $d['projectId'] . '/discussions?done=deleted');
		}
	}

if (!function_exists('discussion_restore'))
	{
	function discussion_restore(Request $request, Deps $deps): Response
		{
		[$projectId, $discussionId] = discussions_ids($request);
		discussions_binned($deps, $projectId, $discussionId);

		try
			{
			$deps->discussions()->restore($discussionId);
			}
		catch (CommentRefused $e)
			{
			return items_bin_page($request, $deps, $projectId, $e->getMessage());
			}

		return Response::redirect('/projects/' . $projectId . '/discussions/' . $discussionId . '?done=restored');
		}
	}

if (!function_exists('discussion_purge_form'))
	{
	function discussion_purge_form(Request $request, Deps $deps): Response
		{
		[$projectId, $discussionId] = discussions_ids($request);

		return discussions_purge_page($deps, $projectId, discussions_binned($deps, $projectId, $discussionId), null, []);
		}
	}

if (!function_exists('discussion_purge'))
	{
	function discussion_purge(Request $request, Deps $deps): Response
		{
		[$projectId, $discussionId] = discussions_ids($request);
		$b = discussions_binned($deps, $projectId, $discussionId);

		try
			{
			$deps->discussions()->purgeNow($discussionId, (string) $request->post('confirm_title', ''));
			}
		catch (CommentRefused $e)
			{
			return discussions_purge_page($deps, $projectId, $b, $e->fields === [] ? $e->getMessage() : null, $e->fields);
			}

		return Response::redirect('/projects/' . $projectId . '/bin?done=purged');
		}
	}

if (!function_exists('discussions_purge_page'))
	{
	/**
	 * Delete for good (settings.manage, as items and projects).
	 *
	 * @param array<string,mixed>  $b DiscussionService::binList() row
	 * @param array<string,string> $fields
	 */
	function discussions_purge_page(Deps $deps, int $projectId, array $b, ?string $error, array $fields): Response
		{
		$deps->permissions()->require('settings.manage');

		return projects_render($deps, 'discussions/purge', [
			'head'   => $deps->projects()->head($projectId),
			'tab'    => 'bin',
			'b'      => $b,
			'error'  => $error,
			'fields' => $fields,
			]);
		}
	}

if (!function_exists('discussions_binned'))
	{
	/**
	 * A binned discussion in this project that the person could restore,
	 * from DiscussionService::binList(); 404 otherwise.
	 *
	 * @return array<string,mixed>
	 */
	function discussions_binned(Deps $deps, int $projectId, int $discussionId): array
		{
		foreach ($deps->discussions()->binList($projectId) as $b)
			{
			if ((int) $b['id'] === $discussionId)
				{
				return $b;
				}
			}

		throw new NotFound();
		}
	}

// ================================================================== move

if (!function_exists('discussion_move_form'))
	{
	function discussion_move_form(Request $request, Deps $deps): Response
		{
		return discussions_move_page($request, $deps, null);
		}
	}

if (!function_exists('discussions_move_page'))
	{
	/** Where to: projects where the person holds "Change any comment" (section 4). */
	function discussions_move_page(Request $request, Deps $deps, ?string $error): Response
		{
		$d = discussions_load($request, $deps);

		if (!$d['can']['move'])
			{
			throw new Forbidden('Moving this ' . bfm_label('discussion', false, true) . ' to another ' . bfm_label('project', false, true) . ' needs "Change any ' . bfm_label('comment', false, true, 0) . '" in both.');
			}

		return projects_render($deps, 'discussions/move', [
			'head'    => $deps->projects()->head((int) $d['projectId']),
			'tab'     => 'overview',
			'd'       => $d,
			'targets' => $deps->discussions()->moveTargets((int) $d['id']),
			'error'   => $error,
			]);
		}
	}

if (!function_exists('discussion_move_review'))
	{
	function discussion_move_review(Request $request, Deps $deps): Response
		{
		$d  = discussions_load($request, $deps);
		$to = discussions_move_target($request);

		if ($to === null)
			{
			return discussions_move_page($request, $deps, 'Choose where to move it.');
			}

		try
			{
			$review = $deps->discussions()->moveReview((int) $d['id'], $to);
			}
		catch (CommentRefused $e)
			{
			return discussions_move_page($request, $deps, $e->getMessage());
			}

		return discussions_move_review_page($deps, $d, $to, $review, null);
		}
	}

if (!function_exists('discussion_move'))
	{
	function discussion_move(Request $request, Deps $deps): Response
		{
		$d           = discussions_load($request, $deps);
		$to          = discussions_move_target($request);
		$fingerprint = (string) $request->post('fingerprint', '');

		if ($to === null || preg_match('/\A[0-9a-f]{64}\z/', $fingerprint) !== 1)
			{
			return discussions_move_page($request, $deps, 'Choose where to move it, then check the review.');
			}

		$ds = $deps->discussions();

		try
			{
			$ds->move((int) $d['id'], $to, $fingerprint);
			}
		catch (CommentRefused $e)
			{
			try
				{
				return discussions_move_review_page($deps, $d, $to, $ds->moveReview((int) $d['id'], $to), $e->getMessage());
				}
			catch (CommentRefused $again)
				{
				return discussions_move_page($request, $deps, $again->getMessage());
				}
			}

		return Response::redirect('/projects/' . $to . '/discussions/' . $d['id'] . '?done=moved');
		}
	}

if (!function_exists('discussions_move_review_page'))
	{
	/**
	 * @param array<string,mixed> $d
	 * @param array{gains:list<string>, losses:list<string>, from:string, to:string, comments:int, fingerprint:string} $review
	 */
	function discussions_move_review_page(Deps $deps, array $d, int $to, array $review, ?string $error): Response
		{
		return projects_render($deps, 'discussions/move-review', [
			'head'   => $deps->projects()->head((int) $d['projectId']),
			'tab'    => 'overview',
			'd'      => $d,
			'review' => $review,
			'target' => $to,
			'error'  => $error,
			]);
		}
	}

if (!function_exists('discussions_move_target'))
	{
	/** The chosen project's id, or null when none (or nonsense) was chosen. */
	function discussions_move_target(Request $request): ?int
		{
		$raw = (string) $request->post('to', '');

		return preg_match('/\A[1-9]\d{0,17}\z/', $raw) === 1 ? (int) $raw : null;
		}
	}

// ======================================================== the thread

if (!function_exists('discussion_comment_add'))
	{
	function discussion_comment_add(Request $request, Deps $deps): Response
		{
		$d = discussions_load($request, $deps);

		return comments_add($request, $deps, 'discussion', (int) $d['id']);
		}
	}

if (!function_exists('discussion_comments_earlier'))
	{
	function discussion_comments_earlier(Request $request, Deps $deps): Response
		{
		$d = discussions_load($request, $deps);

		return comments_earlier_page($request, $deps, 'discussion', (int) $d['id'], (int) $d['projectId']);
		}
	}

if (!function_exists('discussion_comments_people'))
	{
	/** The @ list for a discussion (JSON, for mentions.js). */
	function discussion_comments_people(Request $request, Deps $deps): Response
		{
		$d = discussions_load($request, $deps);

		return comments_people_json($deps->comments()->mentionable('discussion', (int) $d['id']));
		}
	}

if (!function_exists('discussions_new_people'))
	{
	/** The @ list while starting a discussion (JSON): needs "Start discussions". */
	function discussions_new_people(Request $request, Deps $deps): Response
		{
		return comments_people_json($deps->comments()->mentionableForNew('discussion', projects_id($request)));
		}
	}

if (!function_exists('discussion_comments_close'))
	{
	function discussion_comments_close(Request $request, Deps $deps): Response
		{
		$d = discussions_load($request, $deps);

		return comments_set_closed($request, $deps, 'discussion', (int) $d['id'], true);
		}
	}

if (!function_exists('discussion_comments_open'))
	{
	function discussion_comments_open(Request $request, Deps $deps): Response
		{
		$d = discussions_load($request, $deps);

		return comments_set_closed($request, $deps, 'discussion', (int) $d['id'], false);
		}
	}

// ================================================================ shared

if (!function_exists('discussions_ids'))
	{
	/** @return array{0:int, 1:int} project id, discussion id from the address */
	function discussions_ids(Request $request): array
		{
		return [(int) $request->route('id', '0'), (int) $request->route('discussion', '0')];
		}
	}

if (!function_exists('discussions_load'))
	{
	/**
	 * DiscussionService::show() for the discussion in the address, 404
	 * unless it is in the project the address names.
	 *
	 * @return array<string,mixed>
	 */
	function discussions_load(Request $request, Deps $deps): array
		{
		[$projectId, $discussionId] = discussions_ids($request);

		$d = $deps->discussions()->show($discussionId);

		if ((int) $d['projectId'] !== $projectId)
			{
			throw new NotFound();
			}

		return $d;
		}
	}
