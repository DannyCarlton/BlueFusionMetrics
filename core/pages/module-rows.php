<?php
declare(strict_types=1);

/**
 * Comments and files on a module's rows (M1 Part 10b step 20c; P10b-Q5 A,
 * P10b-Q6 A), tags and follows (step 20d). All inside RequireLogin. A module row that takes them has an
 * address of its own, beside its page, for what core's thread and Files
 * section post (comments_thing_path(), files_upload_path()):
 *
 *   GET  /projects/{id}/rows/{module}/{table}/{row}                 to the row's page   module_row_go
 *   POST .../comments                                               add                 module_row_comment_add
 *   GET  .../comments?before=                                       50 earlier          module_row_comments_earlier
 *   POST .../close-comments, .../open-comments                      Q9 B                module_row_comments_close, _open
 *   GET  .../comments/people                                        the @ list (JSON)   module_row_comments_people
 *   POST .../files                                                  upload              module_row_files_add
 *   POST .../tags                                                   its tags (20d)      module_row_tags_set
 *   POST .../follow                                                 Follow (20d)        module_row_follow
 *
 * A comment's own addresses (/projects/{id}/comments/{c}/...: change,
 * delete, restore, versions) and a file's (/projects/{id}/files/{f}/...:
 * download, rename, delete...) are core's, as for an item's; they reach the
 * row through CommentKinds and FileKinds, whose module kinds ModuleThing
 * resolves.
 *
 * Who may (P10b-Q6 A): core's own comment and file permissions in the row's
 * project, plus being able to open the row's own page (its permission there,
 * the module on for the account, the row one the reader may see: the host's
 * own read condition, so a row in the bin is a 404). Every check is made by
 * CommentService and FileService through ModuleThing (ModulePages::thing());
 * a row whose address names another project than its own answers 404, as an
 * item's does. Closing comments: ModuleThing::mayClose (a holder of the
 * `allow` of one of its table's change or remove actions there).
 *
 * The row's own page draws its {part comments} and {part files} from
 * module_thing_parts(), which works out core's thread and Files section for
 * it (comments_thread_data(), files_section_data()) and renders core's own
 * templates. Opening the page records the visit for "N new" (Q13 B), after
 * the thread was worked out, as an item's page does.
 *
 * Step 20d: {part tags} is core's Tags section (tags_thing_data(),
 * tags/thing), its picker posting to .../tags; tagging needs core's tag.view
 * and tag.manage in the row's project besides opening the row (Q6 A). A row
 * whose table has a follows table (ModuleThing facts 'follows': it takes
 * comments, tags or files, or feeds a `notify` kind) gets core's Follow
 * button, drawn by the frame above the sheet (no part to place), posting to
 * .../follow. Opening the row's page marks the opener's notifications about
 * it read, as an item's page does.
 */

use Bfm\Core\Deps;
use Bfm\Core\Files\FileRefused;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Tags\TagRefused;

require_once __DIR__ . '/comments.php';
require_once __DIR__ . '/files.php';
require_once __DIR__ . '/items.php';
require_once __DIR__ . '/module-pages.php';
require_once __DIR__ . '/tags.php';
require_once __DIR__ . '/notifications.php';

// ============================================================ the row

if (!function_exists('module_row_kind'))
	{
	/**
	 * The address's project, kind (`<id>_<table>`) and row. 404 for a kind
	 * longer than core's kind columns take (40), which no module table that
	 * takes comments or files can have (held at upload).
	 *
	 * @return array{0:int, 1:string, 2:int, 3:string, 4:string} project, kind, row, module, table
	 */
	function module_row_kind(Request $request): array
		{
		[$projectId, $module, $table, $rowId] = module_row_ids($request);
		$kind = $module . '_' . $table;

		if (comments_module_kind($kind) === null || $rowId < 1)
			{
			throw new NotFound();
			}

		return [$projectId, $kind, $rowId, $module, $table];
		}
	}

if (!function_exists('module_row_require'))
	{
	/**
	 * The row as core's comments and files see it (ModulePages::thing): 404
	 * unless the reader may open it and it is in the project the address
	 * names.
	 *
	 * With $part ('comments', 'files' or 'tags'; M2 Part 3 step 3c), also 404
	 * unless the row's own page, drawn now for the reader, places that part:
	 * M2-Q6 A's rule for a row's files (step 2f) held for every address of
	 * its comments, files and tags, so a sheet's {if} that hides a part (a
	 * locked lesson) closes its addresses too, as it closes a form.
	 *
	 * @return array{kind:string, id:int, projectId:int, title:string, closedAt:?string, url:string, path:string, follows:bool}
	 */
	function module_row_require(Deps $deps, int $projectId, string $module, string $table, int $rowId, ?string $part = null): array
		{
		$r = $deps->modulePages()->thing($module, $table, $rowId);

		if ($r['projectId'] !== $projectId)
			{
			throw new NotFound();
			}

		if ($part !== null && !$deps->modulePages()->partDrawn($module, $table, $rowId, $part))
			{
			throw new NotFound();
			}

		return $r;
		}
	}

if (!function_exists('module_row_go'))
	{
	/**
	 * The row's own address: to its page, wherever it is now (a link from
	 * the feed, a mail or the Bin page; the thread's own redirects). Carries
	 * ?done= (a notice) and ?quote= (Quote, Q4 A) when they are plain.
	 *
	 * M2 Part 3 step 3g (P3-Q2 A): to its table's second page instead when
	 * that page shows the reader the row's comments, tags or files and its
	 * own page shows none (ModulePages::partsPath), so a teacher who posts a
	 * comment on a lesson locked for her comes back to the Teach page.
	 */
	function module_row_go(Request $request, Deps $deps): Response
		{
		[, , $rowId, $module, $table] = module_row_kind($request);

		$r     = $deps->modulePages()->thing($module, $table, $rowId);
		$path  = $deps->modulePages()->partsPath($module, $table, $rowId);
		$url   = $path === $r['path'] ? $r['url'] : '/projects/' . $r['projectId'] . '/' . $module . '/' . $path;
		$query = [];
		$done  = $request->query('done');
		$quote = $request->query('quote');

		if (is_string($done) && preg_match('/\A[a-z][a-z-]{0,39}\z/', $done) === 1)
			{
			$query[] = 'done=' . $done;
			}

		if (is_string($quote) && preg_match('/\A[1-9]\d{0,17}\z/', $quote) === 1)
			{
			$query[] = 'quote=' . $quote;
			}

		return Response::redirect($url . ($query === [] ? '' : '?' . implode('&', $query)));
		}
	}

if (!function_exists('module_row_page'))
	{
	/**
	 * The row's own page again, with a refusal: at the top ($error), in the
	 * comment form ($commentForm) or in the Files section ($fileForm). The
	 * page module_row_go() would send the reader to (step 3g: the second
	 * page, when only it shows them the row's parts).
	 *
	 * @param array{body?:string, error?:?string, fields?:array<string,string>} $commentForm
	 * @param array{results?:list<array<string,mixed>>, error?:?string, fields?:array<string,string>} $fileForm
	 */
	function module_row_page(Request $request, Deps $deps, string $kind, int $rowId, ?string $error, array $commentForm, array $fileForm): Response
		{
		$split = comments_module_kind($kind) ?? throw new NotFound();
		$r     = $deps->modulePages()->thing($split[0], $split[1], $rowId);
		$state = ['thread' => null];
		$path  = $deps->modulePages()->partsPath($split[0], $split[1], $rowId);
		$page  = $deps->modulePages()->project($r['projectId'], $split[0], $path,
			module_thing_parts($request, $deps, $commentForm, $fileForm, $state));

		comments_mark_seen($deps, $state['thread']);

		return module_page_render($deps, $page, null, $error, $state['scripts'] ?? false, $state['follow'] ?? null);
		}
	}

if (!function_exists('module_thing_parts'))
	{
	/**
	 * What ModulePages hands a row's own page for {part comments}, {part
	 * files} and {part tags}: given the row's kind, number, project and the
	 * parts its table takes, each part's markup, core's own templates
	 * (comments/thread, files/section, tags/thing) with core's own data. A
	 * part the reader may not see (comment.view, file.view, tag.view) is
	 * nothing. $state receives the thread worked out ('thread', for
	 * comments_mark_seen() after the draw), whether any part drew anything
	 * ('scripts': the page then loads comments.js, files.js, mentions.js and
	 * tags.js) and, when 'follow' is asked for (step 20d), the Follow
	 * button's data ('follow'). Asked at all, the row is one the reader may
	 * open: their notifications about it are marked read.
	 *
	 * @param array{body?:string, error?:?string, fields?:array<string,string>} $commentForm
	 * @param array{results?:list<array<string,mixed>>, error?:?string, fields?:array<string,string>} $fileForm
	 * @param array<string,mixed> $state
	 * @return \Closure(string, int, int, list<string>):array<string,string>
	 */
	function module_thing_parts(Request $request, Deps $deps, array $commentForm, array $fileForm, array &$state): \Closure
		{
		return static function (string $kind, int $rowId, int $projectId, array $parts) use ($request, $deps, $commentForm, $fileForm, &$state): array
			{
			$out = [];

			if (in_array('comments', $parts, true))
				{
				$thread          = comments_thread_data($request, $deps, $kind, $rowId, $commentForm);
				$state['thread'] = $thread;
				$out['comments'] = $thread === null ? '' : $deps->view()->render('comments/thread', ['thread' => $thread]);
				}

			if (in_array('files', $parts, true))
				{
				$files        = files_section_data($deps, $kind, $rowId, $projectId, $fileForm);
				$out['files'] = $files === null ? '' : $deps->view()->render('files/section', ['files' => $files]);
				}

			// Step 20d: core's Tags section, posting to the row's own address.
			if (in_array('tags', $parts, true))
				{
				$noun        = mb_strtolower((string) ($deps->modulePages()->label($kind)['noun'] ?? 'row'), 'UTF-8');
				$tagForm     = tags_thing_data($deps, $kind, $rowId, $projectId, comments_thing_path($kind, $projectId, $rowId) . '/tags', $noun);
				// 20e: tags/thing names the project word when the project has no tags yet.
				$out['tags'] = $tagForm === null ? '' : $deps->view()->render('tags/thing', ['tagForm' => $tagForm]);
				}

			if (in_array('follow', $parts, true))
				{
				$state['follow'] = $deps->notifications()->followView($kind, $rowId)
					+ ['action' => comments_thing_path($kind, $projectId, $rowId) . '/follow'];
				}

			$deps->notifications()->opened($kind, $rowId);

			if (($out['comments'] ?? '') !== '' || ($out['files'] ?? '') !== '' || ($out['tags'] ?? '') !== '')
				{
				$state['scripts'] = true;
				}

			return $out;
			};
		}
	}

// ============================================================ comments

if (!function_exists('module_row_comment_add'))
	{
	function module_row_comment_add(Request $request, Deps $deps): Response
		{
		[$projectId, $kind, $rowId, $module, $table] = module_row_kind($request);
		module_row_require($deps, $projectId, $module, $table, $rowId, 'comments');

		return comments_add($request, $deps, $kind, $rowId);
		}
	}

if (!function_exists('module_row_comments_earlier'))
	{
	function module_row_comments_earlier(Request $request, Deps $deps): Response
		{
		[$projectId, $kind, $rowId, $module, $table] = module_row_kind($request);
		module_row_require($deps, $projectId, $module, $table, $rowId, 'comments');

		return comments_earlier_page($request, $deps, $kind, $rowId, $projectId);
		}
	}

if (!function_exists('module_row_comments_people'))
	{
	/** The @ list for a module row's comments (JSON, for mentions.js). */
	function module_row_comments_people(Request $request, Deps $deps): Response
		{
		[$projectId, $kind, $rowId, $module, $table] = module_row_kind($request);
		module_row_require($deps, $projectId, $module, $table, $rowId, 'comments');

		return comments_people_json($deps->comments()->mentionable($kind, $rowId));
		}
	}

if (!function_exists('module_row_comments_close'))
	{
	function module_row_comments_close(Request $request, Deps $deps): Response
		{
		[$projectId, $kind, $rowId, $module, $table] = module_row_kind($request);
		module_row_require($deps, $projectId, $module, $table, $rowId, 'comments');

		return comments_set_closed($request, $deps, $kind, $rowId, true);
		}
	}

if (!function_exists('module_row_comments_open'))
	{
	function module_row_comments_open(Request $request, Deps $deps): Response
		{
		[$projectId, $kind, $rowId, $module, $table] = module_row_kind($request);
		module_row_require($deps, $projectId, $module, $table, $rowId, 'comments');

		return comments_set_closed($request, $deps, $kind, $rowId, false);
		}
	}

// ============================================================== files

if (!function_exists('module_row_files_add'))
	{
	/**
	 * Files onto a module row: one or several (files[]), each its own change,
	 * every check of core's upload made (FileService::addToRow). As an item's
	 * upload: JSON for files.js; a plain form 303 back to the row's page at
	 * #files when all were saved, else the page again listing what was not
	 * and why.
	 */
	function module_row_files_add(Request $request, Deps $deps): Response
		{
		[$projectId, $kind, $rowId, $module, $table] = module_row_kind($request);
		module_row_require($deps, $projectId, $module, $table, $rowId, 'files');

		$json    = files_wants_json($request);
		$uploads = files_uploads($request);

		try
			{
			$results = $deps->files()->addToRow($kind, $rowId, $uploads);
			}
		catch (FileRefused $e)
			{
			if ($json)
				{
				return Response::json(['ok' => false, 'message' => $e->fields['files'] ?? $e->getMessage()], 400);
				}

			return module_row_page($request, $deps, $kind, $rowId, null, [], [
				'error'  => $e->fields === [] ? $e->getMessage() : null,
				'fields' => $e->fields,
				]);
			}

		if ($json)
			{
			return Response::json(['ok' => true, 'results' => files_json_results($results)]);
			}

		$refused = array_filter($results, static fn (array $r): bool => !$r['ok']);

		if ($refused === [])
			{
			$code = count($results) === 1 ? 'file-added' : 'files-added';

			return Response::redirect(comments_thing_path($kind, $projectId, $rowId) . '?done=' . $code . '#files');
			}

		return module_row_page($request, $deps, $kind, $rowId, null, [], ['results' => $results]);
		}
	}

// =============================================================== tags

if (!function_exists('module_row_tags_set'))
	{
	/**
	 * A module row's tags (step 20d): every tick box at once, as an item's
	 * (TagService::set: tag.manage in the row's project, the row seen, not
	 * archived). Back to the row's page at #tags; a refusal shows above it.
	 */
	function module_row_tags_set(Request $request, Deps $deps): Response
		{
		[$projectId, $kind, $rowId, $module, $table] = module_row_kind($request);
		module_row_require($deps, $projectId, $module, $table, $rowId, 'tags');

		try
			{
			$r = $deps->tags()->set($kind, $rowId, tags_posted($request));
			}
		catch (TagRefused $e)
			{
			return module_row_page($request, $deps, $kind, $rowId, $e->getMessage(), [], []);
			}

		return Response::redirect(comments_thing_path($kind, $projectId, $rowId) . '?done=' . tags_done($r) . '#tags');
		}
	}

// ============================================================= follow

if (!function_exists('module_row_follow'))
	{
	/**
	 * Follow or stop following a module row (step 20d, C6 Q2 A): follow=1 or
	 * 0, for the person whose rights apply. Its table must have a follows
	 * table (404 otherwise); NotificationService checks sight of the row
	 * again and writes the follow. JSON for notifications.js, else back to
	 * the row's page at #follow.
	 */
	function module_row_follow(Request $request, Deps $deps): Response
		{
		[$projectId, $kind, $rowId, $module, $table] = module_row_kind($request);
		$r = module_row_require($deps, $projectId, $module, $table, $rowId);

		if (!$r['follows'])
			{
			throw new NotFound();
			}

		return notifications_follow_answer($request, $deps, $kind, $rowId, comments_thing_path($kind, $projectId, $rowId), true);
		}
	}
