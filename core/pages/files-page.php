<?php
declare(strict_types=1);

/**
 * The Files page and folders (C4-BUILDPLAN.md sections 5, 6, 9; step 11).
 * All inside RequireLogin. The addresses are listed in files.php; this file
 * holds their handlers, so files.php stays the place for uploading onto
 * things and sending.
 *
 * Every check is made by FileService (Deps::files()). A project, folder or
 * file the person may not see, or one in the bin, answers 404; an address
 * naming another project than the file's or folder's answers 404 (a GET of
 * a file's own page redirects to where it is now).
 *
 * Files and folders share their small forms: one handler pair per action,
 * with $what 'file' or 'folder'.
 */

use Bfm\Core\Deps;
use Bfm\Core\Files\FileRefused;
use Bfm\Core\Files\FileService;
use Bfm\Core\Files\UploadRefused;
use Bfm\Core\Files\UploadSource;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;

require_once __DIR__ . '/files.php';
require_once __DIR__ . '/comments.php';
// C5: the Tag filter and the file page's Tags section.
require_once __DIR__ . '/tags.php';

// ========================================================== the page

if (!function_exists('files_index'))
	{
	function files_index(Request $request, Deps $deps): Response
		{
		return files_place_page($request, $deps, projects_id($request), null, []);
		}
	}

if (!function_exists('files_folder'))
	{
	function files_folder(Request $request, Deps $deps): Response
		{
		return files_place_page($request, $deps, projects_id($request), (int) $request->route('folder', '0'), []);
		}
	}

if (!function_exists('files_place_page'))
	{
	/**
	 * The top of the Files page or one folder: its path, its folders, its
	 * files (with the upload form, files/section), a form for a new folder,
	 * and at the top "Attached elsewhere".
	 *
	 * C5 (Q5 B): ?tag=ID at the top shows instead one list of every file
	 * carrying that tag that the reader may see, free-standing in any folder
	 * or attached, each with where it is. A tag the reader does not see in
	 * this project is ignored.
	 *
	 * @param array{results?:list<array<string,mixed>>, error?:?string, fields?:array<string,string>, folderError?:?string, folderName?:string, pageError?:?string} $form
	 */
	function files_place_page(Request $request, Deps $deps, int $projectId, ?int $folderId, array $form): Response
		{
		$files = $deps->files();
		$sort  = (string) ($request->query('sort') ?? 'name');
		$sort  = in_array($sort, FileService::SORTS, true) ? $sort : 'name';
		$p     = $files->place($projectId, $folderId, $sort);

		$deps->actingFor()->noteProject($projectId);

		$results = $form['results'] ?? [];
		$here    = '/projects/' . $projectId . '/files' . ($folderId === null ? '' : '/folders/' . $folderId);
		$section = [
			'kind'         => 'project',
			'folderId'     => $folderId,
			'thingId'      => $projectId,
			'projectId'    => $projectId,
			'list'         => files_rows($deps, $p['files']),
			'can'          => ['view' => true, 'add' => $p['can']['add'], 'reason' => $p['locked']] + $p,
			'action'       => files_upload_path('project', $projectId, $projectId) . ($folderId === null ? '' : '?in=' . $folderId),
			'max'          => FileService::MAX_PER_UPLOAD,
			'limitText'    => files_limit_text($p),
			'results'      => $results,
			'savedCount'   => count(array_filter($results, static fn (array $r): bool => (bool) $r['ok'])),
			'refusedCount' => count(array_filter($results, static fn (array $r): bool => !$r['ok'])),
			'error'        => $form['error'] ?? null,
			'fields'       => $form['fields'] ?? [],
			];

		$tag    = $folderId === null ? tags_query_tag($request) : null;
		$tagged = $tag === null ? null : tags_filter_ids($deps, 'file', $tag, $projectId);
		$tag    = $tagged === null ? null : $tag;
		$filter = tags_filter_data($deps, $projectId, $tag, '/projects/' . $projectId . '/files', $sort === 'name' ? [] : ['sort' => $sort], 'files');
		$withTag = null;

		if ($tagged !== null)
			{
			$withTag = [];

			foreach (files_rows($deps, $files->seenAmong($projectId, array_keys($tagged))) as $f)
				{
				[$path, $title] = files_back_to($f['on'], (int) $f['id']);
				$withTag[]      = $f + ['wherePath' => $path, 'whereTitle' => $title];
				}
			}

		$elsewhere = [];

		if ($folderId === null && $withTag === null)
			{
			// One files_rows() call for the whole list: it reads tags (C5)
			// in one query per call, and this list holds up to 300.
			foreach (files_rows($deps, $files->elsewhere($projectId, $sort === 'name' ? 'date' : $sort)) as $f)
				{
				[$path, $title] = files_back_to($f['on'], (int) $f['id']);
				$elsewhere[] = $f + ['wherePath' => $path, 'whereTitle' => $title];
				}
			}

		return projects_render($deps, 'files/index', [
			'head'        => $deps->projects()->head($projectId),
			'tab'         => 'overview',
			'notice'      => projects_notice($request, files_notices()),
			'place'       => $p,
			'here'        => $here,
			'files'       => $section,
			'folders'     => array_map(static fn (array $f): array => $f + ['addedText' => (string) projects_when($deps, $f['createdAt'])], $p['folders']),
			'elsewhere'   => $elsewhere,
			'tagFilter'   => $filter,
			'tagName'     => tags_name_of($filter, $tag),
			'withTag'     => $withTag,
			'folderError' => $form['folderError'] ?? null,
			'folderName'  => $form['folderName'] ?? '',
			'sorts'       => ['name' => 'Name', 'date' => 'Date', 'kind' => 'Kind', 'uploader' => 'Uploaded by'],
			'folderCan'   => $folderId === null ? null : $files->folder($folderId)['can'],
			'pageError'   => $form['pageError'] ?? null,
			]);
		}
	}

if (!function_exists('files_upload'))
	{
	/** Free-standing uploads: as item uploads (files.php), into the place in ?in=. */
	function files_upload(Request $request, Deps $deps): Response
		{
		$projectId = projects_id($request);
		$folderId  = files_folder_param((string) ($request->query('in') ?? ''));
		$json      = files_wants_json($request);

		try
			{
			$results = $deps->files()->addToProject($projectId, $folderId, files_uploads($request));
			}
		catch (FileRefused $e)
			{
			if ($json)
				{
				return Response::json(['ok' => false, 'message' => $e->fields['files'] ?? $e->getMessage()], 400);
				}

			return files_place_page($request, $deps, $projectId, $folderId, ['error' => $e->fields === [] ? $e->getMessage() : null, 'fields' => $e->fields]);
			}

		if ($json)
			{
			return Response::json(['ok' => true, 'results' => files_json_results($results, $request->basePath(), $projectId)]);
			}

		if (array_filter($results, static fn (array $r): bool => !$r['ok']) === [])
			{
			return Response::redirect(files_place_path($projectId, $folderId) . '?done=' . (count($results) === 1 ? 'file-added' : 'files-added') . '#files');
			}

		return files_place_page($request, $deps, $projectId, $folderId, ['results' => $results]);
		}
	}

if (!function_exists('folder_create'))
	{
	function folder_create(Request $request, Deps $deps): Response
		{
		$projectId = projects_id($request);
		$parentId  = files_folder_param((string) $request->post('parent', ''));
		$name      = (string) $request->post('name', '');

		try
			{
			$id = $deps->files()->makeFolder($projectId, $parentId, $name);
			}
		catch (FileRefused $e)
			{
			return files_place_page($request, $deps, $projectId, $parentId, ['folderError' => $e->fields['name'] ?? $e->getMessage(), 'folderName' => $name]);
			}

		return Response::redirect('/projects/' . $projectId . '/files/folders/' . $id . '?done=folder-added');
		}
	}

if (!function_exists('files_held'))
	{
	/**
	 * POST .../files/held/{token}: the answer to "new version or separate
	 * file?" (step 12, Q3 B). choice = version | separate | cancel.
	 */
	function files_held(Request $request, Deps $deps): Response
		{
		$projectId = projects_id($request);
		$choice    = (string) $request->post('choice', '');
		$choice    = in_array($choice, ['version', 'separate', 'cancel'], true) ? $choice : 'none';
		$back      = files_place_path($projectId, files_folder_param((string) $request->post('in', '')));

		try
			{
			$done = $deps->files()->resolveHeld($projectId, (string) $request->route('token', ''), $choice);
			}
		catch (NotFound)
			{
			return files_place_page($request, $deps, $projectId, null, ['pageError' => 'That upload is no longer waiting (an upload waits an hour for an answer). Upload it again.']);
			}
		catch (FileRefused | UploadRefused $e)
			{
			return files_place_page($request, $deps, $projectId, null, ['pageError' => $e->getMessage()]);
			}

		if ($done['fileId'] === null)
			{
			return Response::redirect($back . '?done=upload-dropped');
			}

		return Response::redirect('/projects/' . $projectId . '/files/' . $done['fileId'] . '?done=' . ($done['choice'] === 'version' ? 'version-added' : 'file-added'));
		}
	}

// ========================================================== one file

if (!function_exists('file_show'))
	{
	function file_show(Request $request, Deps $deps): Response
		{
		[$projectId, $fileId] = files_ids($request);

		return file_page($request, $deps, $projectId, $fileId, null, []);
		}
	}

if (!function_exists('file_version_add'))
	{
	/** POST .../files/{file}/versions: one file in the field "file". */
	function file_version_add(Request $request, Deps $deps): Response
		{
		[$projectId, $fileId] = files_ids($request);
		files_link_place($deps, $projectId, $fileId);

		// Who may, before what was sent: the Viewer gets 403 whatever the form held.
		$can = $deps->files()->versions($fileId);

		if (!$can['add'])
			{
			if ($can['reason'] === null)
				{
				throw new Forbidden('You do not have permission to do that here.');
				}

			return file_page($request, $deps, $projectId, $fileId, $can['reason'], []);
			}

		$uploads = UploadSource::fromFiles($request->files('file'));

		if (count($uploads) !== 1)
			{
			return file_page($request, $deps, $projectId, $fileId, null, ['file' => 'Choose one file.']); // word: a computer file to upload
			}

		try
			{
			$deps->files()->addVersion($fileId, $uploads[0]);
			}
		catch (FileRefused $e)
			{
			return file_page($request, $deps, $projectId, $fileId, $e->fields === [] ? $e->getMessage() : null, $e->fields);
			}
		catch (UploadRefused $e)
			{
			return file_page($request, $deps, $projectId, $fileId, null, ['file' => $e->getMessage()]);
			}

		return Response::redirect('/projects/' . $projectId . '/files/' . $fileId . '?done=version-added');
		}
	}

if (!function_exists('file_version_remove'))
	{
	/** POST .../files/{file}/versions/{n}/remove: at once (Change any file). */
	function file_version_remove(Request $request, Deps $deps): Response
		{
		[$projectId, $fileId] = files_ids($request);
		files_link_place($deps, $projectId, $fileId);

		try
			{
			$deps->files()->removeVersion($fileId, (int) $request->route('n', '0'));
			}
		catch (FileRefused $e)
			{
			return file_page($request, $deps, $projectId, $fileId, $e->getMessage(), []);
			}

		return Response::redirect('/projects/' . $projectId . '/files/' . $fileId . '?done=version-removed');
		}
	}

if (!function_exists('file_page'))
	{
	/**
	 * One file's page: what it is, where, its versions and the form for a
	 * new one (step 12), and what may be done.
	 *
	 * Step 13 (Q4 B): a free-standing file's page carries its comments
	 * (comments/thread); $commentForm carries a refused comment back into
	 * the form.
	 *
	 * @param array<string,string> $fields
	 * @param array{body?:string, error?:?string, fields?:array<string,string>} $commentForm
	 */
	function file_page(Request $request, Deps $deps, int $projectId, int $fileId, ?string $error, array $fields, array $commentForm = []): Response
		{
		$f = $deps->files()->show($fileId);

		if ((int) $f['on']['projectId'] !== $projectId)
			{
			if ($request->isGet())
				{
				return Response::redirect('/projects/' . $f['on']['projectId'] . '/files/' . $fileId);
				}

			throw new NotFound();
			}

		[$backPath, $backName] = files_back_to($f['on'], $fileId);
		$deps->actingFor()->noteProject($projectId);

		// Which comments are new is worked out before the visit is recorded.
		$thread = null;

		if ($f['on']['kind'] === 'project')
			{
			$thread = comments_thread_data($request, $deps, 'file', $fileId, $commentForm);
			comments_mark_seen($deps, $thread);
			}

		$versions = $deps->files()->versions($fileId);
		$versions['list'] = array_map(static function (array $v) use ($deps): array
			{
			$by = $v['uploadedByName'];

			if ($v['writtenById'] !== null && $v['writtenById'] !== $v['uploadedById'] && $v['writtenByName'] !== null)
				{
				$by = $v['writtenByName'] . ', for ' . $by;
				}

			return $v + ['byText' => $by, 'addedText' => (string) projects_when($deps, $v['createdAt'])];
			}, $versions['list']);
		$trail = [];

		if ($f['on']['kind'] === 'project' && $f['folderId'] !== null)
			{
			$trail = $deps->files()->folder((int) $f['folderId'])['trail'];
			}

		// C5 (Q1 B): every file carries tags, attached ones too.
		$tagForm = tags_thing_data($deps, 'file', $fileId, $projectId, '/projects/' . $projectId . '/files/' . $fileId . '/tags', 'file');

		// C6: opening marks the opener's lines about it read; Follow.
		$deps->notifications()->opened('file', $fileId);

		return projects_render($deps, 'files/show', [
			'follow'   => $deps->notifications()->followView('file', $fileId)
				+ ['action' => '/projects/' . $projectId . '/files/' . $fileId . '/follow'],
			'head'     => $deps->projects()->head($projectId),
			'tab'      => 'overview',
			'notice'   => $error === null && $fields === [] ? projects_notice($request, files_notices() + comments_notices($deps) + tags_notices()) : null,
			'tagForm'  => $tagForm,
			'thread'   => $thread,
			'error'    => $error,
			'fields'   => $fields,
			'versions' => $versions,
			'limitText' => 'One file, at most ' . $versions['maxWords'] . ', of the same kind (.' . ($versions['list'][0]['ending'] ?? '') . ').', // word: a computer file to upload
			'file'     => files_rows($deps, [$f])[0],
			'on'       => $f['on'],
			'trail'    => $trail,
			'can'      => $deps->files()->fileAbilities($fileId),
			'backPath' => $backPath,
			'backName' => $backName,
			]);
		}
	}

// ===================================================== shared small forms

if (!function_exists('files_target'))
	{
	/**
	 * The file or folder in the address, with what the person may do; 404
	 * unless it is in the project the address names.
	 *
	 * @return array{what:string, id:int, projectId:int, name:string, row:array<string,mixed>, can:array<string,bool>, base:string}
	 */
	function files_target(Request $request, Deps $deps, string $what): array
		{
		$projectId = projects_id($request);

		if ($what === 'file')
			{
			$id  = (int) $request->route('file', '0');
			$row = $deps->files()->show($id);
			$pid = (int) $row['on']['projectId'];
			$can = $deps->files()->fileAbilities($id);
			}
		else
			{
			$id  = (int) $request->route('folder', '0');
			$row = $deps->files()->folder($id);
			$pid = (int) $row['projectId'];
			$can = $row['can'];
			}

		if ($pid !== $projectId)
			{
			throw new NotFound();
			}

		return [
			'what'      => $what,
			'id'        => $id,
			'projectId' => $pid,
			'name'      => (string) $row['name'],
			'row'       => $row,
			'can'       => $can,
			'base'      => '/projects/' . $pid . '/files/' . ($what === 'file' ? '' : 'folders/') . $id,
			];
		}
	}

if (!function_exists('files_form_page'))
	{
	/**
	 * One small form: rename, move, delete, purge (files/form).
	 *
	 * @param array<string,mixed> $t files_target()
	 * @param array<string,string> $fields
	 * @param array<string,mixed> $extra
	 */
	function files_form_page(Deps $deps, array $t, string $mode, ?string $error, array $fields, array $extra = []): Response
		{
		return projects_render($deps, 'files/form', [
			'head'   => $deps->projects()->head($t['projectId']),
			'tab'    => $mode === 'purge' ? 'bin' : 'overview',
			't'      => $t,
			'mode'   => $mode,
			'error'  => $error,
			'fields' => $fields,
			'days'   => $deps->projects()->binDays(),
			'verb'   => ['rename' => 'Rename', 'move' => 'Move', 'delete' => 'Delete', 'purge' => 'Delete for good'][$mode],
			] + $extra + ['value' => $t['name'], 'folders' => [], 'projects' => [], 'tally' => null, 'current' => null]);
		}
	}

if (!function_exists('files_back_after'))
	{
	/** Where a file or folder is shown after a change, without the install's folder. */
	function files_back_after(Deps $deps, string $what, int $id): string
		{
		if ($what === 'file')
			{
			$f = $deps->files()->show($id);

			return '/projects/' . $f['on']['projectId'] . '/files/' . $id;
			}

		$f = $deps->files()->folder($id);

		return '/projects/' . $f['projectId'] . '/files/folders/' . $id;
		}
	}

// --------------------------------------------------------------- rename

if (!function_exists('files_rename_form'))
	{
	function files_rename_form(Request $request, Deps $deps, string $what): Response
		{
		$t = files_target($request, $deps, $what);

		if (!$t['can']['change'])
			{
			throw new Forbidden('You do not have permission to do that here.');
			}

		return files_form_page($deps, $t, 'rename', null, []);
		}
	}

if (!function_exists('files_rename'))
	{
	function files_rename(Request $request, Deps $deps, string $what): Response
		{
		$t    = files_target($request, $deps, $what);
		$name = (string) $request->post('name', '');

		try
			{
			$changed = $what === 'file' ? $deps->files()->renameFile($t['id'], $name) : $deps->files()->renameFolder($t['id'], $name);
			}
		catch (FileRefused $e)
			{
			return files_form_page($deps, $t, 'rename', $e->fields === [] ? $e->getMessage() : null, $e->fields, ['value' => $name]);
			}

		return Response::redirect($t['base'] . '?done=' . ($changed ? 'renamed' : 'same'));
		}
	}

// ----------------------------------------------------------------- move

if (!function_exists('files_move_form'))
	{
	function files_move_form(Request $request, Deps $deps, string $what, ?string $error = null): Response
		{
		$t = files_target($request, $deps, $what);

		if (!$t['can']['move'] && !$t['can']['moveOut'])
			{
			throw new Forbidden('You do not have permission to do that here.');
			}

		$files = $deps->files();

		return files_form_page($deps, $t, 'move', $error, [], [
			'folders'  => $t['can']['move'] ? $files->folderChoices($t['projectId'], $what === 'folder' ? $t['id'] : null) : [],
			'projects' => $t['can']['moveOut'] ? $files->projectChoices($t['projectId']) : [],
			'current'  => $what === 'file' ? $t['row']['folderId'] : $t['row']['parentId'],
			]);
		}
	}

if (!function_exists('files_move'))
	{
	/** Within the project: to="top" or a folder's id. */
	function files_move(Request $request, Deps $deps, string $what): Response
		{
		$t   = files_target($request, $deps, $what);
		$raw = (string) $request->post('to', '');

		if ($raw !== 'top' && files_folder_param($raw) === null)
			{
			return files_move_form($request, $deps, $what, 'Choose where to move it.');
			}

		$to = $raw === 'top' ? null : files_folder_param($raw);

		try
			{
			$moved = $what === 'file' ? $deps->files()->moveFile($t['id'], $to) : $deps->files()->moveFolder($t['id'], $to);
			}
		catch (FileRefused $e)
			{
			return files_move_form($request, $deps, $what, $e->getMessage());
			}

		return Response::redirect($t['base'] . '?done=' . ($moved ? 'moved' : 'same'));
		}
	}

if (!function_exists('files_move_review'))
	{
	function files_move_review(Request $request, Deps $deps, string $what): Response
		{
		$t  = files_target($request, $deps, $what);
		$to = files_folder_param((string) $request->post('project', ''));

		if ($to === null)
			{
			return files_move_form($request, $deps, $what, 'Choose the ' . bfm_label('project', false, true) . ' to move it to.');
			}

		try
			{
			$review = $deps->files()->moveReview($what, $t['id'], $to);
			}
		catch (FileRefused $e)
			{
			return files_move_form($request, $deps, $what, $e->getMessage());
			}

		return files_review_page($deps, $t, $to, $review, null);
		}
	}

if (!function_exists('files_move_project'))
	{
	function files_move_project(Request $request, Deps $deps, string $what): Response
		{
		$t           = files_target($request, $deps, $what);
		$to          = files_folder_param((string) $request->post('project', ''));
		$fingerprint = (string) $request->post('fingerprint', '');

		if ($to === null || preg_match('/\A[0-9a-f]{64}\z/', $fingerprint) !== 1)
			{
			return files_move_form($request, $deps, $what, 'Choose the ' . bfm_label('project', false, true) . ', then check the review.');
			}

		$files = $deps->files();

		try
			{
			$files->moveToProject($what, $t['id'], $to, $fingerprint);
			}
		catch (FileRefused $e)
			{
			try
				{
				return files_review_page($deps, $t, $to, $files->moveReview($what, $t['id'], $to), $e->getMessage());
				}
			catch (FileRefused $again)
				{
				return files_move_form($request, $deps, $what, $again->getMessage());
				}
			}

		return Response::redirect('/projects/' . $to . '/files/' . ($what === 'file' ? '' : 'folders/') . $t['id'] . '?done=moved');
		}
	}

if (!function_exists('files_review_page'))
	{
	/**
	 * @param array<string,mixed> $t
	 * @param array<string,mixed> $review FileService::moveReview()
	 */
	function files_review_page(Deps $deps, array $t, int $to, array $review, ?string $error): Response
		{
		return projects_render($deps, 'files/move-review', [
			'head'   => $deps->projects()->head($t['projectId']),
			'tab'    => 'overview',
			't'      => $t,
			'review' => $review,
			'target' => $to,
			'error'  => $error,
			]);
		}
	}

// ----------------------------------------------------- delete, restore

if (!function_exists('files_delete_form'))
	{
	function files_delete_form(Request $request, Deps $deps, string $what): Response
		{
		$t = files_target($request, $deps, $what);

		if (!$t['can']['change'])
			{
			throw new Forbidden('You do not have permission to do that here.');
			}

		return files_form_page($deps, $t, 'delete', null, [], ['tally' => $what === 'folder' ? $t['row']['tally'] : null]);
		}
	}

if (!function_exists('files_delete'))
	{
	function files_delete(Request $request, Deps $deps, string $what): Response
		{
		$t = files_target($request, $deps, $what);

		try
			{
			if ($what === 'file')
				{
				$deps->files()->deleteFile($t['id']);
				}
			else
				{
				$deps->files()->deleteFolder($t['id']);
				}
			}
		catch (FileRefused $e)
			{
			return files_form_page($deps, $t, 'delete', $e->getMessage(), [], ['tally' => $what === 'folder' ? $t['row']['tally'] : null]);
			}

		// Back to where it was, which no longer shows it.
		if ($what === 'file' && $t['row']['on']['kind'] !== 'project')
			{
			[$path] = files_back_to($t['row']['on'], $t['id']);

			return Response::redirect(preg_replace('/#.*\z/', '', $path) . '?done=file-deleted');
			}

		$parent = $what === 'file' ? $t['row']['folderId'] : $t['row']['parentId'];

		return Response::redirect(files_place_path($t['projectId'], $parent === null ? null : (int) $parent) . '?done=' . $what . '-deleted');
		}
	}

if (!function_exists('files_restore'))
	{
	function files_restore(Request $request, Deps $deps, string $what): Response
		{
		$projectId = projects_id($request);
		$id        = (int) $request->route($what, '0');

		try
			{
			if ($what === 'file')
				{
				$deps->files()->restoreFile($id);
				}
			else
				{
				$deps->files()->restoreFolder($id);
				}
			}
		catch (FileRefused $e)
			{
			return files_bin_page($request, $deps, $projectId, $e->getMessage());
			}

		$path = files_back_after($deps, $what, $id);

		if (!str_starts_with($path, '/projects/' . $projectId . '/'))
			{
			throw new NotFound();
			}

		return Response::redirect($path . '?done=restored');
		}
	}

// ------------------------------------------------------------- the bin

if (!function_exists('files_bin'))
	{
	function files_bin(Request $request, Deps $deps): Response
		{
		return files_bin_page($request, $deps, projects_id($request), null);
		}
	}

if (!function_exists('files_bin_page'))
	{
	function files_bin_page(Request $request, Deps $deps, int $projectId, ?string $error): Response
		{
		$bin = $deps->files()->binList($projectId);

		return projects_render($deps, 'files/bin', [
			'head'    => $deps->projects()->head($projectId),
			'tab'     => 'overview',
			'notice'  => $error === null ? projects_notice($request, files_notices()) : null,
			'error'   => $error,
			'files'   => array_map(static fn (array $f): array => $f + ['deletedText' => (string) projects_when($deps, $f['deletedAt'])], $bin['files']),
			'folders' => array_map(static fn (array $f): array => $f + ['deletedText' => (string) projects_when($deps, $f['deletedAt'])], $bin['folders']),
			'days'    => $deps->projects()->binDays(),
			'purge'   => files_may_purge($deps),
			]);
		}
	}

if (!function_exists('files_may_purge'))
	{
	/** "Delete for good" is offered with settings.manage (as items). */
	function files_may_purge(Deps $deps): bool
		{
		try
			{
			$deps->permissions()->require('settings.manage');

			return true;
			}
		catch (Forbidden)
			{
			return false;
			}
		}
	}

if (!function_exists('files_purge_form'))
	{
	function files_purge_form(Request $request, Deps $deps, string $what): Response
		{
		// What is named first (404 for a project, file or folder the person
		// may not see, or one not in the bin), then the permission (403), as
		// every other address does (c4-live-check, 2026-10-10).
		$t = files_binned_target($request, $deps, $what);
		$deps->permissions()->require('settings.manage');

		return files_form_page($deps, $t, 'purge', null, []);
		}
	}

if (!function_exists('files_purge'))
	{
	function files_purge(Request $request, Deps $deps, string $what): Response
		{
		$t = files_binned_target($request, $deps, $what);

		try
			{
			$deps->files()->purgeNow($what, $t['id'], (string) $request->post('confirm_name', ''));
			}
		catch (FileRefused $e)
			{
			return files_form_page($deps, $t, 'purge', $e->fields === [] ? $e->getMessage() : null, $e->fields, ['value' => '']);
			}

		return Response::redirect('/projects/' . $t['projectId'] . '/files/bin?done=purged');
		}
	}

if (!function_exists('files_binned_target'))
	{
	/**
	 * A binned file or folder in this project that the person could
	 * restore (FileService::binList()), shaped as files_target(); 404
	 * otherwise.
	 *
	 * @return array<string,mixed>
	 */
	function files_binned_target(Request $request, Deps $deps, string $what): array
		{
		$projectId = projects_id($request);
		$id        = (int) $request->route($what, '0');

		foreach ($deps->files()->binList($projectId)[$what === 'file' ? 'files' : 'folders'] as $row) // word: keys
			{
			if ((int) $row['id'] === $id)
				{
				return [
					'what'      => $what,
					'id'        => $id,
					'projectId' => $projectId,
					'name'      => (string) $row['name'],
					'row'       => $row,
					'can'       => ['change' => false, 'move' => false, 'moveOut' => false],
					'base'      => '/projects/' . $projectId . '/files/' . ($what === 'file' ? '' : 'folders/') . $id,
					];
				}
			}

		throw new NotFound();
		}
	}

// ============================================================== helpers

if (!function_exists('files_folder_param'))
	{
	/** A folder's (or project's) id from a form or query, or null for none or nonsense. */
	function files_folder_param(string $raw): ?int
		{
		return preg_match('/\A[1-9]\d{0,17}\z/', $raw) === 1 ? (int) $raw : null;
		}
	}

if (!function_exists('files_place_path'))
	{
	function files_place_path(int $projectId, ?int $folderId): string
		{
		return '/projects/' . $projectId . '/files' . ($folderId === null ? '' : '/folders/' . $folderId);
		}
	}

// ===================================== route handlers (one per address)

// ============================================== comments on a file (13)

if (!function_exists('file_comment_add'))
	{
	/** POST .../files/{file}/comments: as an item's (comments_add), kind 'file'. */
	function file_comment_add(Request $request, Deps $deps): Response
		{
		[$projectId, $fileId] = files_ids($request);
		files_link_place($deps, $projectId, $fileId);

		return comments_add($request, $deps, 'file', $fileId);
		}

	function file_comments_earlier(Request $request, Deps $deps): Response
		{
		[$projectId, $fileId] = files_ids($request);
		files_link_place($deps, $projectId, $fileId);

		return comments_earlier_page($request, $deps, 'file', $fileId, $projectId);
		}

	function file_comments_close(Request $request, Deps $deps): Response
		{
		[$projectId, $fileId] = files_ids($request);
		files_link_place($deps, $projectId, $fileId);

		return comments_set_closed($request, $deps, 'file', $fileId, true);
		}

	function file_comments_open(Request $request, Deps $deps): Response
		{
		[$projectId, $fileId] = files_ids($request);
		files_link_place($deps, $projectId, $fileId);

		return comments_set_closed($request, $deps, 'file', $fileId, false);
		}

	/** The @ list for a file's comments (JSON, for mentions.js). */
	function file_comments_people(Request $request, Deps $deps): Response
		{
		[$projectId, $fileId] = files_ids($request);
		files_link_place($deps, $projectId, $fileId);

		return comments_people_json($deps->comments()->mentionable('file', $fileId));
		}
	}

/*
 * Each route names one of these; a folder's address holds {folder}, a
 * file's does not, so the handler knows which it is from the address.
 */

if (!function_exists('files_what'))
	{
	function files_what(Request $request): string
		{
		return (string) $request->route('folder', '') !== '' ? 'folder' : 'file'; // word: keys
		}
	}

if (!function_exists('fileish_rename_form'))
	{
	function fileish_rename_form(Request $request, Deps $deps): Response
		{
		return files_rename_form($request, $deps, files_what($request));
		}

	function fileish_rename(Request $request, Deps $deps): Response
		{
		return files_rename($request, $deps, files_what($request));
		}

	function fileish_move_form(Request $request, Deps $deps): Response
		{
		return files_move_form($request, $deps, files_what($request));
		}

	function fileish_move(Request $request, Deps $deps): Response
		{
		return files_move($request, $deps, files_what($request));
		}

	function fileish_move_review(Request $request, Deps $deps): Response
		{
		return files_move_review($request, $deps, files_what($request));
		}

	function fileish_move_project(Request $request, Deps $deps): Response
		{
		return files_move_project($request, $deps, files_what($request));
		}

	function fileish_delete_form(Request $request, Deps $deps): Response
		{
		return files_delete_form($request, $deps, files_what($request));
		}

	function fileish_delete(Request $request, Deps $deps): Response
		{
		return files_delete($request, $deps, files_what($request));
		}

	function fileish_restore(Request $request, Deps $deps): Response
		{
		return files_restore($request, $deps, files_what($request));
		}

	function fileish_purge_form(Request $request, Deps $deps): Response
		{
		return files_purge_form($request, $deps, files_what($request));
		}

	function fileish_purge(Request $request, Deps $deps): Response
		{
		return files_purge($request, $deps, files_what($request));
		}
	}
