<?php
declare(strict_types=1);

/**
 * Comment pages (C3-BUILDPLAN.md section 9). All inside RequireLogin.
 * There is no page for a comment on its own: each lives in its thing's
 * thread (the item page, the discussion page), drawn by the
 * comments/thread template from comments_thread_data().
 *
 *   POST /projects/{id}/items/{item}/comments           add            item_comment_add
 *   GET  /projects/{id}/items/{item}/comments?before=   50 earlier     item_comments_earlier
 *   POST /projects/{id}/items/{item}/close-comments     Q9 B           item_comments_close
 *   POST /projects/{id}/items/{item}/open-comments                     item_comments_open
 *   (the same four under /discussions/{d}: core/pages/discussions.php)
 *   GET  /projects/{id}/comments/{c}                    to its thread  comment_go
 *   GET  /projects/{id}/comments/{c}/edit               change         comment_edit_form
 *   POST /projects/{id}/comments/{c}/edit                              comment_update
 *   GET  /projects/{id}/comments/{c}/delete             confirm        comment_delete_form
 *   POST /projects/{id}/comments/{c}/delete             into the bin   comment_delete
 *   POST /projects/{id}/comments/{c}/restore            back in place  comment_restore
 *   GET  /projects/{id}/comments/{c}/versions           earlier text   comment_versions
 *   GET  /projects/{id}/comments/{c}/versions/{v}/remove confirm       comment_version_remove_form
 *   POST /projects/{id}/comments/{c}/versions/{v}/remove at once (P-4 A) comment_version_remove
 *   GET  /projects/{id}/items/{item}/comments/people    the @ list     item_comments_people (JSON)
 *
 * Every check is made by CommentService (Deps::comments()); pages name a
 * kind and an id, never a thing handle. A comment the person may not read
 * answers 404, and so does one whose address names another project
 * (except /comments/{c}, which only redirects, so it leads to the comment
 * wherever it is now).
 *
 * Script (comments.js) posts the same forms with "Accept:
 * application/json" and gets {ok: true} or {ok: false, message}, then
 * fetches the thing's page again and swaps the comments section in.
 * Without script every form posts normally and redirects (303) to the
 * thing's page at #comment-{c}.
 *
 * Quote (Q4 A): "Quote" is a link to the thing's page with ?quote={c},
 * which fills the form with the first 5 lines of that comment.
 *
 * "N new" (Q13 B): the thing's page works out which comments are new
 * first, then records that the person opened it (comments_mark_seen), so
 * the page that marks them seen still shows them as new.
 *
 * Mentions (Q12 B): mentions.js turns @ in any textarea carrying
 * data-mention-url into a list of names from that address (the
 * .../comments/people JSON); without script, @ and a login name is
 * turned into a mention on save.
 *
 * Files (C4 step 8, Q12 A): the form gets a file field when the person
 * may comment and holds "Upload files" there. A comment with files is
 * saved with them or not at all (FileService::addComment): a refused file
 * keeps the text in the form, with the reason under the file field, and
 * the files must be chosen again. A file field sent by someone without
 * "Upload files" is 403, nothing saved. comments.js sends a form with
 * files chosen as multipart (through files.js, for its progress bar).
 */

use Bfm\Core\Comments\CommentRefused;
use Bfm\Core\Comments\CommentService;
use Bfm\Core\Deps;
use Bfm\Core\Files\FileRefused;
use Bfm\Core\Files\UploadRefused;
use Bfm\Core\Http\BadRequest;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Text\Markdown;

require_once __DIR__ . '/projects.php';
require_once __DIR__ . '/discussions.php';
require_once __DIR__ . '/files.php';

// ============================================================ the thread

if (!function_exists('comments_thread_data'))
	{
	/**
	 * What comments/thread draws for one thing, or null when the person
	 * may see the thing but not its comments (comment.view).
	 *
	 * $form carries a refused comment back into the form: body, error,
	 * fields. With no body, ?quote={c} fills it (Q4 A).
	 *
	 * @param array{body?:string, error?:?string, fields?:array<string,string>} $form
	 * @return array<string,mixed>|null
	 */
	function comments_thread_data(Request $request, Deps $deps, string $kind, int $thingId, array $form = [], ?int $before = null): ?array
		{
		$comments = $deps->comments();
		$can      = $comments->abilities($kind, $thingId);

		if (!$can['view'])
			{
			return null;
			}

		$t    = $comments->thread($kind, $thingId, $before);
		$path = comments_thing_path($kind, (int) $t['thing']['projectId'], $thingId);
		$rows = array_map(static fn (array $c): array => comments_row($deps, $c), $t['comments']);
		$body = $form['body'] ?? null;
		$new  = array_values(array_filter($rows, static fn (array $c): bool => $c['isNew']));

		if ($body === null && $can['add'])
			{
			$body = comments_quote_from($request, $deps, $kind, $thingId);
			}

		// C4 (Q12 A): files under each comment, and whether the form takes files.
		$fileService = $deps->files();
		$files       = array_map(static fn (array $list): array => files_rows($deps, $list), $fileService->forThread($kind, $thingId));
		$attach      = $can['add'] && $before === null ? $fileService->commentAbilities($kind, $thingId) : ['add' => false];

		return [
			'kind'      => $kind,
			'thingId'   => $thingId,
			'projectId' => (int) $t['thing']['projectId'],
			'title'     => (string) $t['thing']['title'],
			'path'      => $path,
			'can'       => $can,
			'comments'  => $rows,
			'earlier'   => (int) $t['earlier'],
			'firstId'   => $rows === [] ? null : (int) $rows[0]['id'],
			// Q13 B: the "New" line goes above the first new one shown.
			'firstNewId' => $new === [] ? null : (int) $new[0]['id'],
			'newCount'  => count($new),
			'body'      => (string) ($body ?? ''),
			'error'     => $form['error'] ?? null,
			'fields'    => $form['fields'] ?? [],
			'help'      => comments_help(),
			'max'       => Markdown::MAX_LENGTH,
			'showForm'  => $before === null,
			'page'      => CommentService::THREAD_PAGE,
			'mentionUrl' => $path . '/comments/people',
			'files'     => $files,
			'attach'    => $attach + ['limitText' => $attach['add'] ? files_limit_text($attach) : ''],
			];
		}
	}

if (!function_exists('comments_row'))
	{
	/**
	 * One comment as the thread shows it: CommentService's row plus words.
	 * byText is "Anna", or "Pat, for Anna" when Pat typed it acting for
	 * Anna (Q11 B). editedText is "edited", or "edited by Pat" when someone
	 * other than the author changed it (Q7 A).
	 *
	 * @param array<string,mixed> $c
	 * @return array<string,mixed>
	 */
	function comments_row(Deps $deps, array $c): array
		{
		$by = (string) $c['authorName'];

		if ($c['writtenById'] !== null && $c['writtenById'] !== $c['authorId'] && $c['writtenByName'] !== null)
			{
			$by = $c['writtenByName'] . ', for ' . $c['authorName'];
			}

		$edited = null;

		if ($c['editedAt'] !== null)
			{
			$edited = ($c['editedById'] !== null && $c['editedById'] !== $c['authorId'] && $c['editedByName'] !== null)
				? 'edited by ' . $c['editedByName']
				: 'edited';
			}

		return $c + [
			'byText'      => $by,
			'createdText' => (string) projects_when($deps, $c['createdAt']),
			'editedText'  => $edited,
			'editedWhen'  => projects_when($deps, $c['editedAt']),
			'deletedText' => projects_when($deps, $c['deletedAt']),
			];
		}
	}

if (!function_exists('comments_help'))
	{
	/** The hint under every comment box. */
	function comments_help(): string
		{
		return '**bold**, *italic*, > quote, - list, [link](https://...); @ and a name, or @ and a login name, to mention someone';
		}
	}

if (!function_exists('comments_mark_seen'))
	{
	/**
	 * Records that the person opened the thing (Q13 B), after its thread
	 * was worked out. Only when they could read its comments; never while
	 * acting for someone (CommentService decides).
	 *
	 * @param array<string,mixed>|null $thread comments_thread_data()
	 */
	function comments_mark_seen(Deps $deps, ?array $thread): void
		{
		if ($thread !== null)
			{
			$deps->comments()->markSeen((string) $thread['kind'], (int) $thread['thingId']);
			}
		}
	}

if (!function_exists('comments_count_words'))
	{
	/**
	 * "3 comments" for a list row, or null for none; newCount separately
	 * (the list links it to the "New" line).
	 *
	 * @param array{total:int, new:int}|null $count CommentService::counts() for one thing
	 * @return array{commentsText:?string, newCount:int}
	 */
	function comments_count_words(?array $count): array
		{
		$total = (int) ($count['total'] ?? 0);

		return [
			'commentsText' => $total === 0 ? null : $total . ' ' . bfm_label('comment', $total !== 1, true),
			'newCount'     => (int) ($count['new'] ?? 0),
			];
		}
	}

if (!function_exists('comments_thing_path'))
	{
	/**
	 * The page a thing's thread is on, without the install's folder.
	 *
	 * A module row (M1 Part 10b step 20c, P10b-Q5 A): its own address,
	 * /projects/<p>/rows/<id>/<table>/<row> (module_row_go), which sends the
	 * browser on to the row's page and takes the thread's posts
	 * (.../comments, .../close-comments, .../comments/people). It is worked
	 * out from the kind alone, so a link made anywhere (the feed, a mail, the
	 * Bin page) needs no module's files.
	 */
	function comments_thing_path(string $kind, int $projectId, int $thingId): string
		{
		$row = comments_module_kind($kind);

		if ($row !== null)
			{
			return '/projects/' . $projectId . '/rows/' . $row[0] . '/' . $row[1] . '/' . $thingId;
			}

		return match ($kind)
			{
			'item'       => '/projects/' . $projectId . '/items/' . $thingId,
			'discussion' => '/projects/' . $projectId . '/discussions/' . $thingId,
			// C4 step 13: a free-standing file's own page.
			'file'       => '/projects/' . $projectId . '/files/' . $thingId,
			default      => '/projects/' . $projectId,
			};
		}
	}

if (!function_exists('comments_module_kind'))
	{
	/**
	 * A module row's kind (M1 Part 10b step 20c), `<id>_<table>` and at most
	 * 40 characters, as [module id, table]; null for core's kinds and anything
	 * else. The module id has no _, so the split is the first one.
	 *
	 * @return array{0:string, 1:string}|null
	 */
	function comments_module_kind(string $kind): ?array
		{
		if (strlen($kind) > 40 || preg_match('/\A([a-z][a-z0-9]{1,11})_([a-z][a-z0-9_]*)\z/', $kind, $m) !== 1)
			{
			return null;
			}

		return [$m[1], $m[2]];
		}
	}

if (!function_exists('comments_quote_from'))
	{
	/**
	 * The form's starting text for ?quote={c} (Q4 A): "> **Ben wrote:**"
	 * and Ben's first 5 lines, each quoted. Null when there is no quote, or
	 * the comment is not one the person may read in this same thread, or
	 * it is deleted.
	 */
	function comments_quote_from(Request $request, Deps $deps, string $kind, int $thingId): ?string
		{
		$raw = $request->query('quote');

		if (!is_string($raw) || preg_match('/\A[1-9]\d{0,17}\z/', $raw) !== 1)
			{
			return null;
			}

		try
			{
			$c = $deps->comments()->show((int) $raw);
			}
		catch (NotFound)
			{
			return null;
			}

		if ($c['thing']['kind'] !== $kind || $c['thing']['id'] !== $thingId || $c['body'] === null)
			{
			return null;
			}

		return comments_quote_text((string) $c['authorName'], (string) $c['body']);
		}
	}

if (!function_exists('comments_quote_text'))
	{
	/**
	 * The quoted block. The name loses the characters that would end the
	 * bold or start a link; blank lines inside the first 5 stay quoted, so
	 * the quote is one block.
	 */
	function comments_quote_text(string $name, string $body): string
		{
		$name  = trim(str_replace(['*', '_', '[', ']', '`', "\r", "\n"], ['', '', '(', ')', '', ' ', ' '], $name));
		$lines = array_slice(explode("\n", str_replace(["\r\n", "\r"], "\n", rtrim($body))), 0, 5);
		$out   = '> **' . ($name === '' ? 'Someone' : $name) . " wrote:**\n";

		foreach ($lines as $line)
			{
			$out .= rtrim('> ' . $line) . "\n";
			}

		return $out . "\n";
		}
	}

// ===================================================== add, earlier, close

if (!function_exists('item_comment_add'))
	{
	function item_comment_add(Request $request, Deps $deps): Response
		{
		[$projectId, $itemId] = items_ids($request);
		items_require($deps, $projectId, $itemId);

		return comments_add($request, $deps, 'item', $itemId);
		}
	}

if (!function_exists('item_comments_earlier'))
	{
	function item_comments_earlier(Request $request, Deps $deps): Response
		{
		[$projectId, $itemId] = items_ids($request);
		items_require($deps, $projectId, $itemId);

		return comments_earlier_page($request, $deps, 'item', $itemId, $projectId);
		}
	}

if (!function_exists('item_comments_people'))
	{
	/** The @ list for an item's comments (JSON, for mentions.js). */
	function item_comments_people(Request $request, Deps $deps): Response
		{
		[$projectId, $itemId] = items_ids($request);
		items_require($deps, $projectId, $itemId);

		return comments_people_json($deps->comments()->mentionable('item', $itemId));
		}
	}

if (!function_exists('comments_people_json'))
	{
	/**
	 * @param list<array{id:int, name:string}> $people
	 */
	function comments_people_json(array $people): Response
		{
		return Response::json(['ok' => true, 'people' => $people]);
		}
	}

if (!function_exists('item_comments_close'))
	{
	function item_comments_close(Request $request, Deps $deps): Response
		{
		[$projectId, $itemId] = items_ids($request);
		items_require($deps, $projectId, $itemId);

		return comments_set_closed($request, $deps, 'item', $itemId, true);
		}
	}

if (!function_exists('item_comments_open'))
	{
	function item_comments_open(Request $request, Deps $deps): Response
		{
		[$projectId, $itemId] = items_ids($request);
		items_require($deps, $projectId, $itemId);

		return comments_set_closed($request, $deps, 'item', $itemId, false);
		}
	}

if (!function_exists('comments_add'))
	{
	/**
	 * A new comment on a thing whose address the caller has checked, with
	 * files when the form sent any (C4, Q12 A): saved together or not at
	 * all. JSON answers carry notices about the files (a photo that keeps
	 * the place it was taken, say).
	 */
	function comments_add(Request $request, Deps $deps, string $kind, int $thingId): Response
		{
		$body    = (string) $request->post('body', '');
		$json    = comments_wants_json($request);
		$uploads = files_uploads($request);
		$notices = [];

		try
			{
			if ($uploads === [])
				{
				$cid = $deps->comments()->add($kind, $thingId, $body);
				}
			else
				{
				$added   = $deps->files()->addComment($kind, $thingId, $body, $uploads);
				$cid     = $added['commentId'];
				$notices = $added['notices'];
				}
			}
		catch (UploadRefused | FileRefused $e)
			{
			$why = $e instanceof FileRefused ? ($e->fields['files'] ?? $e->getMessage()) : $e->getMessage();
			$msg = $why . ' Nothing was saved: your text is still here; choose the files again.'; // word: the computer files chosen in the form

			if ($json)
				{
				return Response::json(['ok' => false, 'message' => $why . ' Nothing was saved.'], 400);
				}

			return comments_thing_page($request, $deps, $kind, $thingId, null, [
				'body'   => $body,
				'fields' => ['files' => $msg],
				]);
			}
		catch (CommentRefused $e)
			{
			if ($json)
				{
				return Response::json(['ok' => false, 'message' => comments_refusal_words($e)], 400);
				}

			// A refusal about the text goes beside the box; any other (closed,
			// archived) at the top, since the form may not be shown at all now.
			return comments_thing_page($request, $deps, $kind, $thingId, $e->fields === [] ? $e->getMessage() : null, [
				'body'   => $body,
				'fields' => $e->fields,
				]);
			}

		if ($json)
			{
			return Response::json(['ok' => true, 'id' => $cid, 'notices' => array_values($notices)]);
			}

		$t = $deps->comments()->locate($cid);

		return Response::redirect(comments_thing_path($kind, $t['projectId'], $thingId) . '#comment-' . $cid);
		}
	}

if (!function_exists('comments_earlier_page'))
	{
	/**
	 * "Show N earlier" without script: the 50 comments before ?before={c},
	 * on a page of their own (the thing's page always shows the latest).
	 * comments.js fetches this page and takes the list from it.
	 */
	function comments_earlier_page(Request $request, Deps $deps, string $kind, int $thingId, int $projectId): Response
		{
		$raw = $request->query('before');

		if ($raw === null || $raw === '')
			{
			return Response::redirect(comments_thing_path($kind, $projectId, $thingId) . '#comments');
			}

		if (!is_string($raw) || preg_match('/\A[1-9]\d{0,17}\z/', $raw) !== 1)
			{
			throw new BadRequest('That is not a comment.'); // word: a forged post's reason
			}

		$thread = comments_thread_data($request, $deps, $kind, $thingId, [], (int) $raw);

		if ($thread === null)
			{
			throw new NotFound();
			}

		$deps->actingFor()->noteProject($projectId);

		return projects_render($deps, 'comments/earlier', [
			'head'   => $deps->projects()->head($projectId),
			'tab'    => 'overview',
			'thread' => $thread,
			]);
		}
	}

if (!function_exists('comments_set_closed'))
	{
	/** "Close comments" and its reopening (Q9 B), on a checked address. */
	function comments_set_closed(Request $request, Deps $deps, string $kind, int $thingId, bool $closed): Response
		{
		$json = comments_wants_json($request);

		try
			{
			$closed ? $deps->comments()->close($kind, $thingId) : $deps->comments()->reopen($kind, $thingId);
			}
		catch (CommentRefused $e)
			{
			return $json
				? Response::json(['ok' => false, 'message' => $e->getMessage()], 400)
				: comments_thing_page($request, $deps, $kind, $thingId, $e->getMessage(), []);
			}

		if ($json)
			{
			return Response::json(['ok' => true]);
			}

		return Response::redirect(comments_thing_here($deps, $kind, $thingId) . '?done=' . ($closed ? 'comments-closed' : 'comments-opened') . '#comments');
		}
	}

// ============================================================ one comment

if (!function_exists('comment_go'))
	{
	/**
	 * A link to one comment (C5's feed, C6's mail): its thing's page at
	 * #comment-{c}, wherever it is now. 404 unless the person may read it.
	 */
	function comment_go(Request $request, Deps $deps): Response
		{
		$commentId = comments_comment_id($request);
		$t         = $deps->comments()->locate($commentId);

		return Response::redirect(comments_thing_path($t['kind'], $t['projectId'], $t['thingId']) . '#comment-' . $commentId);
		}
	}

if (!function_exists('comment_edit_form'))
	{
	function comment_edit_form(Request $request, Deps $deps): Response
		{
		$c = comments_load($request, $deps);

		// A discussion's opening post is changed with its title.
		if ($c['opening'])
			{
			return Response::redirect(comments_thing_path('discussion', $c['thing']['projectId'], $c['thing']['id']) . '/edit');
			}

		if (!$c['can']['change'])
			{
			throw new Forbidden('You do not have permission to do that here.');
			}

		return comments_edit_page($deps, $c, (string) $c['body'], null, []);
		}
	}

if (!function_exists('comment_update'))
	{
	function comment_update(Request $request, Deps $deps): Response
		{
		$c    = comments_load($request, $deps);
		$body = (string) $request->post('body', '');
		$json = comments_wants_json($request);

		try
			{
			$changed = $deps->comments()->update((int) $c['id'], $body);
			}
		catch (CommentRefused $e)
			{
			if ($json)
				{
				return Response::json(['ok' => false, 'message' => comments_refusal_words($e)], 400);
				}

			return comments_edit_page($deps, $c, $body, $e->fields === [] ? $e->getMessage() : null, $e->fields);
			}

		if ($json)
			{
			return Response::json(['ok' => true]);
			}

		return comments_back_to($c, $changed ? 'comment-saved' : 'comment-same');
		}
	}

if (!function_exists('comments_edit_page'))
	{
	/**
	 * @param array<string,mixed>  $c      CommentService::show()
	 * @param array<string,string> $fields
	 */
	function comments_edit_page(Deps $deps, array $c, string $body, ?string $error, array $fields): Response
		{
		$projectId = (int) $c['thing']['projectId'];

		return projects_render($deps, 'comments/edit', [
			'head'      => $deps->projects()->head($projectId),
			'tab'       => 'overview',
			'c'         => comments_row($deps, $c),
			'thingPath' => comments_thing_path($c['thing']['kind'], $projectId, (int) $c['thing']['id']),
			'thingName' => (string) $c['thing']['title'],
			'body'      => $body,
			'error'     => $error,
			'fields'    => $fields,
			'help'      => comments_help(),
			'max'       => Markdown::MAX_LENGTH,
			'mentionUrl' => comments_thing_path($c['thing']['kind'], $projectId, (int) $c['thing']['id']) . '/comments/people',
			]);
		}
	}

if (!function_exists('comment_delete_form'))
	{
	function comment_delete_form(Request $request, Deps $deps): Response
		{
		$c = comments_load($request, $deps);

		if ($c['opening'])
			{
			return Response::redirect(comments_thing_path('discussion', $c['thing']['projectId'], $c['thing']['id']) . '/delete');
			}

		if ($c['deleted'])
			{
			return comments_back_to($c, null);
			}

		if (!$c['can']['delete'])
			{
			throw new Forbidden('You do not have permission to do that here.');
			}

		return comments_delete_page($deps, $c, null);
		}
	}

if (!function_exists('comments_delete_page'))
	{
	/** @param array<string,mixed> $c CommentService::show() */
	function comments_delete_page(Deps $deps, array $c, ?string $error): Response
		{
		$projectId = (int) $c['thing']['projectId'];

		return projects_render($deps, 'comments/delete', [
			'head'      => $deps->projects()->head($projectId),
			'tab'       => 'overview',
			'c'         => comments_row($deps, $c),
			'thingPath' => comments_thing_path($c['thing']['kind'], $projectId, (int) $c['thing']['id']),
			'thingName' => (string) $c['thing']['title'],
			'days'      => $deps->projects()->binDays(),
			'error'     => $error,
			]);
		}
	}

if (!function_exists('comment_delete'))
	{
	function comment_delete(Request $request, Deps $deps): Response
		{
		$c    = comments_load($request, $deps);
		$json = comments_wants_json($request);

		try
			{
			$deps->comments()->delete((int) $c['id']);
			}
		catch (CommentRefused $e)
			{
			return $json
				? Response::json(['ok' => false, 'message' => $e->getMessage()], 400)
				: comments_delete_page($deps, $c, $e->getMessage());
			}

		return $json ? Response::json(['ok' => true]) : comments_back_to($c, 'comment-deleted');
		}
	}

if (!function_exists('comment_restore'))
	{
	/**
	 * From its mark in the thread, or from the project's bin
	 * (back=bin returns there).
	 */
	function comment_restore(Request $request, Deps $deps): Response
		{
		$c       = comments_load($request, $deps);
		$json    = comments_wants_json($request);
		$fromBin = $request->post('back') === 'bin';

		try
			{
			$deps->comments()->restore((int) $c['id']);
			}
		catch (CommentRefused $e)
			{
			if ($json)
				{
				return Response::json(['ok' => false, 'message' => $e->getMessage()], 400);
				}

			return $fromBin
				? items_bin_page($request, $deps, (int) $c['thing']['projectId'], $e->getMessage())
				: comments_thing_page($request, $deps, $c['thing']['kind'], (int) $c['thing']['id'], $e->getMessage(), []);
			}

		if ($json)
			{
			return Response::json(['ok' => true]);
			}

		return $fromBin
			? Response::redirect('/projects/' . $c['thing']['projectId'] . '/bin?done=comment-restored')
			: comments_back_to($c, 'comment-restored');
		}
	}

// ============================================================== versions

if (!function_exists('comment_versions'))
	{
	/**
	 * A comment's earlier versions (P-1 B), oldest first, then its text now:
	 * for anyone who may read it. Not for a deleted one (404).
	 */
	function comment_versions(Request $request, Deps $deps): Response
		{
		$c = comments_load($request, $deps);

		return comments_versions_page($request, $deps, $c, null);
		}
	}

if (!function_exists('comments_versions_page'))
	{
	/** @param array<string,mixed> $c CommentService::show() */
	function comments_versions_page(Request $request, Deps $deps, array $c, ?string $error): Response
		{
		$service   = $deps->comments();
		$projectId = (int) $c['thing']['projectId'];
		$list      = $service->versions((int) $c['id']);
		$n         = 0;
		$rows      = [];

		foreach ($list as $v)
			{
			$n++;
			$rows[] = $v + [
				'label'        => $v['current'] ? 'Now' : 'Version ' . $n,
				'writtenText'  => (string) projects_when($deps, $v['writtenAt']),
				'replacedText' => projects_when($deps, $v['replacedAt']),
				];
			}

		return projects_render($deps, 'comments/versions', [
			'head'      => $deps->projects()->head($projectId),
			'tab'       => 'overview',
			'notice'    => $error === null ? projects_notice($request, [
				'version-removed' => 'That version was removed. Nobody can see it now.',
				]) : null,
			'error'     => $error,
			'c'         => comments_row($deps, $c),
			'thingPath' => comments_thing_path($c['thing']['kind'], $projectId, (int) $c['thing']['id']),
			'thingName' => (string) $c['thing']['title'],
			'versions'  => $rows,
			'earlier'   => count($rows) - 1,
			'canRemove' => $service->mayRemoveVersions((int) $c['id']),
			]);
		}
	}

if (!function_exists('comments_version_load'))
	{
	/**
	 * The comment in the address and its earlier version {version}: 404
	 * unless the version belongs to that comment and the person may read it.
	 *
	 * @return array{0:array<string,mixed>, 1:array<string,mixed>} the comment (show()), the version (versions() row)
	 */
	function comments_version_load(Request $request, Deps $deps): array
		{
		$c   = comments_load($request, $deps);
		$vid = (int) $request->route('version', '0');

		foreach ($deps->comments()->versions((int) $c['id']) as $v)
			{
			if (!$v['current'] && $v['id'] === $vid)
				{
				return [$c, $v];
				}
			}

		throw new NotFound();
		}
	}

if (!function_exists('comment_version_remove_form'))
	{
	/**
	 * Asks once before removing a version: it cannot be undone (P-4 A, no
	 * bin). "Change any comment" only.
	 */
	function comment_version_remove_form(Request $request, Deps $deps): Response
		{
		[$c, $v] = comments_version_load($request, $deps);

		if (!$deps->comments()->mayRemoveVersions((int) $c['id']))
			{
			throw new Forbidden('Removing a version needs "Change any ' . bfm_label('comment', false, true, 0) . '".');
			}

		return comments_version_remove_page($deps, $c, $v, null);
		}
	}

if (!function_exists('comments_version_remove_page'))
	{
	/**
	 * @param array<string,mixed> $c
	 * @param array<string,mixed> $v
	 */
	function comments_version_remove_page(Deps $deps, array $c, array $v, ?string $error): Response
		{
		$projectId = (int) $c['thing']['projectId'];

		return projects_render($deps, 'comments/version-remove', [
			'head'        => $deps->projects()->head($projectId),
			'tab'         => 'overview',
			'c'           => comments_row($deps, $c),
			'v'           => $v,
			'writtenText' => (string) projects_when($deps, $v['writtenAt']),
			'error'       => $error,
			]);
		}
	}

if (!function_exists('comment_version_remove'))
	{
	function comment_version_remove(Request $request, Deps $deps): Response
		{
		[$c, $v] = comments_version_load($request, $deps);

		try
			{
			$deps->comments()->removeVersion((int) $v['id']);
			}
		catch (CommentRefused $e)
			{
			return comments_version_remove_page($deps, $c, $v, $e->getMessage());
			}

		return Response::redirect('/projects/' . $c['thing']['projectId'] . '/comments/' . $c['id'] . '/versions?done=version-removed');
		}
	}

// ================================================================ shared

if (!function_exists('comments_comment_id'))
	{
	function comments_comment_id(Request $request): int
		{
		return (int) $request->route('comment', '0');
		}
	}

if (!function_exists('comments_load'))
	{
	/**
	 * CommentService::show() for the comment in the address, 404 unless the
	 * person may read it and it is in the project the address names.
	 *
	 * @return array<string,mixed>
	 */
	function comments_load(Request $request, Deps $deps): array
		{
		$c = $deps->comments()->show(comments_comment_id($request));

		if ((int) $c['thing']['projectId'] !== projects_id($request))
			{
			throw new NotFound();
			}

		return $c;
		}
	}

if (!function_exists('comments_back_to'))
	{
	/**
	 * Back to the comment's place in its thread, with ?done=<code>.
	 *
	 * @param array<string,mixed> $c CommentService::show()
	 */
	function comments_back_to(array $c, ?string $code): Response
		{
		$path = comments_thing_path($c['thing']['kind'], (int) $c['thing']['projectId'], (int) $c['thing']['id']);

		return Response::redirect($path . ($code === null ? '' : '?done=' . $code) . '#comment-' . $c['id']);
		}
	}

if (!function_exists('comments_thing_here'))
	{
	/** A thing's page, from where it is now. */
	function comments_thing_here(Deps $deps, string $kind, int $thingId): string
		{
		$projectId = match (true)
			{
			$kind === 'item'       => (int) $deps->items()->show($thingId)['projectId'],
			$kind === 'discussion' => (int) $deps->discussions()->show($thingId)['projectId'],
			$kind === 'file'       => (int) $deps->files()->show($thingId)['on']['projectId'],
			// M1 Part 10b step 20c: a module row, where it is now.
			comments_module_kind($kind) !== null => (int) $deps->comments()->place($kind, $thingId)['projectId'],
			default                => throw new NotFound(),
			};

		return comments_thing_path($kind, $projectId, $thingId);
		}
	}

if (!function_exists('comments_thing_page'))
	{
	/**
	 * The thing's own page again, with a refusal at the top ($error) or in
	 * the comment form ($form).
	 *
	 * @param array{body?:string, error?:?string, fields?:array<string,string>} $form
	 */
	function comments_thing_page(Request $request, Deps $deps, string $kind, int $thingId, ?string $error, array $form): Response
		{
		if (comments_module_kind($kind) !== null)
			{
			// M1 Part 10b step 20c: the module row's own page again.
			require_once __DIR__ . '/module-rows.php';

			return module_row_page($request, $deps, $kind, $thingId, $error, $form, []);
			}

		return match ($kind)
			{
			'item'       => item_page($request, $deps, $deps->items()->show($thingId), $error, $form),
			'discussion' => discussion_page($request, $deps, $deps->discussions()->show($thingId), $error, $form),
			'file'       => comments_file_page($request, $deps, $thingId, $error, $form),
			default      => throw new NotFound(),
			};
		}
	}

if (!function_exists('comments_file_page'))
	{
	/**
	 * A free-standing file's page again (C4 step 13), with a refusal.
	 *
	 * @param array{body?:string, error?:?string, fields?:array<string,string>} $form
	 */
	function comments_file_page(Request $request, Deps $deps, int $fileId, ?string $error, array $form): Response
		{
		require_once __DIR__ . '/files-page.php';

		return file_page($request, $deps, (int) $deps->files()->show($fileId)['on']['projectId'], $fileId, $error, [], $form);
		}
	}

if (!function_exists('comments_notices'))
	{
	/**
	 * The ?done= messages every page with a thread understands.
	 *
	 * @return array<string,string>
	 */
	function comments_notices(Deps $deps): array
		{
		return [
			'comment-saved'    => bfm_label('comment') . ' saved. Its earlier text is kept.',
			'comment-same'     => 'Nothing had changed.',
			'comment-deleted'  => bfm_label('comment') . ' moved to the bin. It can be restored from its place in the thread for ' . $deps->projects()->binDays() . ' days.',
			'comment-restored' => bfm_label('comment') . ' restored.',
			'comments-closed'  => bfm_label('comment', true) . ' closed. Existing ' . bfm_label('comment', true, true) . ' stay.',
			'comments-opened'  => bfm_label('comment', true) . ' reopened.',
			];
		}
	}

if (!function_exists('comments_wants_json'))
	{
	/** comments.js asks for JSON; a plain form does not. */
	function comments_wants_json(Request $request): bool
		{
		return str_contains((string) $request->header('Accept'), 'application/json');
		}
	}

if (!function_exists('comments_refusal_words'))
	{
	/** A refusal's message, with the field messages when there are any (for script). */
	function comments_refusal_words(CommentRefused $e): string
		{
		return $e->fields === [] ? $e->getMessage() : implode(' ', array_values($e->fields));
		}
	}
