<?php
declare(strict_types=1);

/**
 * File pages (C4-BUILDPLAN.md section 9). All inside RequireLogin.
 *
 * Step 8: uploading onto an item, and the Files section every page with
 * files draws (files_section_data, drawn by files/section; one list of
 * files is files/list, also used under each comment). Comments with files
 * go through comments_add() in comments.php, which hands them to
 * FileService::addComment().
 *
 *   POST /projects/{id}/items/{item}/files      upload, one or several   item_files_add
 *   GET  /projects/{id}/files/{file}/download   the file (step 9)        file_download
 *        ?v={n}         an earlier version (Q3 B)
 *        ?original=1    the untouched picture, or a photo kept as sent
 *   GET  /projects/{id}/files/{file}/thumb      a picture's thumbnail    file_thumb
 *   GET  /projects/{id}/files/{file}/links      its no-login links       file_links
 *   POST /projects/{id}/files/{file}/links      make one (shown once)    file_link_make
 *   POST .../files/{file}/links/{link}/withdraw stop one at once         file_link_withdraw
 *   GET  /f/{code}                              a no-login link; PUBLIC  file_link_open
 *
 * Step 11, the Files page (section 9):
 *
 *   GET  /projects/{id}/files                     the top of the Files page  files_index
 *   GET  /projects/{id}/files/folders/{folder}    one folder                 files_folder
 *        ?sort=name|date|kind|uploader on both
 *   POST /projects/{id}/files/upload?in={folder}  upload free-standing       files_upload
 *   POST /projects/{id}/files/folders             make a folder              folder_create
 *   GET  /projects/{id}/files/bin                 files and folders binned   files_bin
 *   GET  /projects/{id}/files/{file}              one file                   file_show
 *   GET|POST .../files/{file}/rename | move | delete | purge; POST restore,
 *        move/review, move/project                                   file_*
 *   GET|POST .../files/folders/{folder}/rename | move | delete | purge;
 *        POST restore, move/review, move/project                     folder_*
 *
 * Moving to another folder is one form; moving to another project goes
 * through the review (who gains and loses sight, fingerprint), as
 * discussions. Deleting asks first; restoring and purging start from the
 * Files bin page.
 *
 * Later steps add versions (12) and comments on files (13).
 *
 * No-login links (step 10, C4 §7, Q14 B): FileLinkService
 * (Deps::fileLinks()) decides everything. A new link's address is shown
 * once, on the page that answers the form (200, not a redirect: the code
 * is nowhere else to come back from). Reloading that page sends the form
 * again and makes a second link; the browser asks first. /f/{code} sends
 * the file as the download page does (FileResponse), plus "X-Robots-Tag:
 * noindex" so a link pasted somewhere public is not listed by search
 * engines. A request is a use when it starts at the first byte and is not
 * HEAD, so a video player asking for parts further on counts once.
 *
 * Sending (C4 §7): FileService decides what the person may have (404,
 * the originals rule 403, a file still being virus-checked 409);
 * Files\FileResponse builds the response (headers, one byte range, 304).
 * A file moved with its item or discussion is still found from an old
 * address: it redirects to the address in its project now, for whoever
 * may see it there.
 *
 * Every check is made by FileService (Deps::files()); an item the person
 * may not see answers 404, an upload without "Upload files" 403.
 *
 * Each file is its own change (step 7, decision 1): of three files one
 * refused does not cost the other two. So:
 *
 *   files.js     posts with "Accept: application/json" and gets
 *                {ok: true, results: [{name, ok, message, notices}]} or
 *                {ok: false, message} when nothing could be tried (archived,
 *                nothing chosen, too many). It shows each file's outcome
 *                and swaps the Files section in fresh.
 *   plain form   every file saved: 303 back to the item at #files. Any
 *                file refused: the item page again (200) listing what was
 *                saved and what was not, and why. A reload of that page
 *                would send the files again; the browser asks first.
 */

use Bfm\Core\Deps;
use Bfm\Core\Files\FileRefused;
use Bfm\Core\Files\FileResponse;
use Bfm\Core\Files\FileSend;
use Bfm\Core\Files\FileService;
use Bfm\Core\Files\UploadSource;
use Bfm\Core\Http\BadRequest;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;

require_once __DIR__ . '/items.php';

// ========================================================== the section

if (!function_exists('files_section_data'))
	{
	/**
	 * What files/section draws for one thing ('item' for now), or null when
	 * the person sees the thing but not its files.
	 *
	 * $form carries an upload's outcome back to the page: results (one row
	 * per file, FileService's), error (nothing could be tried), fields.
	 *
	 * @param array{results?:list<array<string,mixed>>, error?:?string, fields?:array<string,string>} $form
	 * @return array<string,mixed>|null
	 */
	function files_section_data(Deps $deps, string $kind, int $thingId, int $projectId, array $form = []): ?array
		{
		$files = $deps->files();
		$can   = $files->abilities($kind, $thingId);

		if (!$can['view'])
			{
			return null;
			}

		$results = $form['results'] ?? [];

		return [
			'kind'         => $kind,
			'thingId'      => $thingId,
			'projectId'    => $projectId,
			'list'         => files_rows($deps, $files->forThing($kind, $thingId)),
			'can'          => $can,
			'action'       => files_upload_path($kind, $projectId, $thingId),
			'max'          => FileService::MAX_PER_UPLOAD,
			'limitText'    => files_limit_text($can),
			'results'      => $results,
			'savedCount'   => count(array_filter($results, static fn (array $r): bool => (bool) $r['ok'])),
			'refusedCount' => count(array_filter($results, static fn (array $r): bool => !$r['ok'])),
			'error'        => $form['error'] ?? null,
			'fields'       => $form['fields'] ?? [],
			];
		}
	}

if (!function_exists('files_rows'))
	{
	/**
	 * FileService's file rows plus words for a list: byText ("Anna", or
	 * "Pat, for Anna"), addedText, kindText ("PDF"), and for pictures the
	 * thumbnail's shown size (thumbW, thumbH: at most 160 on the long
	 * side; null when the picture's size is not known). C5: tags (by name,
	 * [] when none or the reader may not see tags there), one query for the
	 * whole list.
	 *
	 * @param list<array<string,mixed>> $rows
	 * @return list<array<string,mixed>>
	 */
	function files_rows(Deps $deps, array $rows): array
		{
		$tags = $rows === [] ? [] : $deps->tags()->tagsFor('file', array_map(static fn (array $f): int => (int) $f['id'], $rows));

		return array_map(static function (array $f) use ($deps, $tags): array
			{
			$by = (string) $f['authorName'];

			if ($f['writtenById'] !== null && $f['writtenById'] !== $f['authorId'] && $f['writtenByName'] !== null)
				{
				$by = $f['writtenByName'] . ', for ' . $by;
				}

			$w = (int) ($f['width'] ?? 0);
			$h = (int) ($f['height'] ?? 0);
			$s = 160;   // the longest side a thumbnail is shown at, in CSS pixels
			$k = $w > 0 && $h > 0 ? min(1.0, $s / max($w, $h)) : 0.0;

			return $f + [
				'byText'    => $by,
				'addedText' => (string) projects_when($deps, $f['createdAt']),
				'kindText'  => strtoupper((string) $f['ending']),
				'thumbW'    => $k > 0 ? max(1, (int) round($w * $k)) : null,
				'thumbH'    => $k > 0 ? max(1, (int) round($h * $k)) : null,
				'tags'      => $tags[(int) $f['id']] ?? [],
				];
			}, $rows);
		}
	}

if (!function_exists('files_limit_text'))
	{
	/**
	 * The line under every upload field (Q11 A, §4 step 7): how many, how
	 * large, and the largest picture this server can clean.
	 *
	 * @param array{maxWords:string, maxPixels:int} $can FileService abilities
	 */
	function files_limit_text(array $can): string
		{
		$text = 'Up to ' . FileService::MAX_PER_UPLOAD . ' files at once, each at most ' . $can['maxWords'] . '.'; // word: computer files to upload
		$mp   = $can['maxPixels'] / 1000000;

		if ($mp >= 1)
			{
			$words = $mp >= 10 ? (string) (int) floor($mp) : rtrim(rtrim(number_format(floor($mp * 10) / 10, 1, '.', ''), '0'), '.');
			$text .= ' Photos up to ' . $words . ' megapixels are cleaned of the place they were taken; larger ones are kept as sent, download only.';
			}

		return $text;
		}
	}

if (!function_exists('files_upload_path'))
	{
	/** Where a thing's upload form posts, without the install's folder. */
	function files_upload_path(string $kind, int $projectId, int $thingId): string
		{
		require_once __DIR__ . '/comments.php';

		// M1 Part 10b step 20c: a module row's own address takes its uploads.
		if (comments_module_kind($kind) !== null)
			{
			return comments_thing_path($kind, $projectId, $thingId) . '/files';
			}

		return match ($kind)
			{
			'item'    => '/projects/' . $projectId . '/items/' . $thingId . '/files',
			// $thingId is the project's; the folder rides in the query (Files page).
			'project' => '/projects/' . $projectId . '/files/upload',
			default   => throw new \LogicException('No upload address for kind ' . $kind),
			};
		}
	}

if (!function_exists('files_uploads'))
	{
	/**
	 * The files sent in the form's "files[]" field. A field sent as
	 * anything but PHP's upload shape gives none.
	 *
	 * @return list<UploadSource>
	 */
	function files_uploads(Request $request): array
		{
		return UploadSource::fromFiles($request->files('files'));
		}
	}

if (!function_exists('files_wants_json'))
	{
	/** files.js asks for JSON; a plain form does not. */
	function files_wants_json(Request $request): bool
		{
		return str_contains((string) $request->header('Accept'), 'application/json');
		}
	}

if (!function_exists('files_json_results'))
	{
	/**
	 * Outcomes for files.js: plain words only, no ids it does not need.
	 *
	 * Step 12: a file held for "new version or separate file?" carries
	 * choose: the address its answer posts to (with the install's folder,
	 * $basePath), so files.js can offer the two buttons.
	 *
	 * @param list<array<string,mixed>> $results
	 * @return list<array{name:string, ok:bool, message:string, notices:list<string>, choose?:string}>
	 */
	function files_json_results(array $results, string $basePath = '', int $projectId = 0): array
		{
		return array_map(static function (array $r) use ($basePath, $projectId): array
			{
			$out = [
				'name'    => (string) $r['name'],
				'ok'      => (bool) $r['ok'],
				'message' => (string) $r['message'],
				'notices' => array_values(array_map('strval', (array) $r['notices'])),
				];

			if (($r['held'] ?? null) !== null && $projectId > 0)
				{
				$out['choose'] = $basePath . files_held_path($projectId, (string) $r['held']);
				}

			return $out;
			}, $results);
		}
	}

if (!function_exists('files_held_path'))
	{
	/** Where the answer to "new version or separate file?" posts, without the install's folder. */
	function files_held_path(int $projectId, string $token): string
		{
		return '/projects/' . $projectId . '/files/held/' . $token;
		}
	}

// ========================================================= item uploads

if (!function_exists('item_files_add'))
	{
	function item_files_add(Request $request, Deps $deps): Response
		{
		[$projectId, $itemId] = items_ids($request);
		items_require($deps, $projectId, $itemId);

		$json    = files_wants_json($request);
		$uploads = files_uploads($request);

		try
			{
			$results = $deps->files()->addToItem($itemId, $uploads);
			}
		catch (FileRefused $e)
			{
			if ($json)
				{
				return Response::json(['ok' => false, 'message' => $e->fields['files'] ?? $e->getMessage()], 400);
				}

			return item_page($request, $deps, items_load($deps, $projectId, $itemId), null, [], [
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

			return Response::redirect('/projects/' . $projectId . '/items/' . $itemId . '?done=' . $code . '#files');
			}

		return item_page($request, $deps, items_load($deps, $projectId, $itemId), null, [], ['results' => $results]);
		}
	}

// ============================================================ sending

if (!function_exists('file_download'))
	{
	function file_download(Request $request, Deps $deps): Response
		{
		[$projectId, $fileId] = files_ids($request);

		$number   = files_version_number($request);
		$original = $request->query('original') === '1';
		$send     = $deps->files()->download($fileId, $number, $original);

		return files_send($request, $send, $projectId, $fileId, 'download');
		}
	}

if (!function_exists('file_thumb'))
	{
	function file_thumb(Request $request, Deps $deps): Response
		{
		[$projectId, $fileId] = files_ids($request);

		return files_send($request, $deps->files()->thumb($fileId), $projectId, $fileId, 'thumb');
		}
	}

if (!function_exists('files_send'))
	{
	/**
	 * The response for a checked file, or a redirect when the address names
	 * a project the file is no longer in (it moved with its item). The
	 * person may see it where it is now: FileService has checked.
	 */
	function files_send(Request $request, FileSend $send, int $projectId, int $fileId, string $what): Response
		{
		if ($send->projectId !== $projectId)
			{
			$query = $request->queryString();

			return Response::redirect('/projects/' . $send->projectId . '/files/' . $fileId . '/' . $what
				. (preg_match('/\A[A-Za-z0-9=&_]{1,100}\z/', $query) === 1 ? '?' . $query : ''));
			}

		return FileResponse::make($send, $request->header('Range'), $request->header('If-Range'), $request->header('If-None-Match'));
		}
	}

if (!function_exists('files_ids'))
	{
	/** @return array{0:int, 1:int} project id, file id from the address */
	function files_ids(Request $request): array
		{
		return [(int) $request->route('id', '0'), (int) $request->route('file', '0')];
		}
	}

if (!function_exists('files_version_number'))
	{
	/** ?v={n}: a version number 1 or more, or null for the current one; anything else is a 400. */
	function files_version_number(Request $request): ?int
		{
		$raw = $request->query('v');

		if ($raw === null || $raw === '')
			{
			return null;
			}

		if (preg_match('/\A[1-9]\d{0,8}\z/', $raw) !== 1)
			{
			throw new BadRequest('That is not a version number.');
			}

		return (int) $raw;
		}
	}

// ======================================================= no-login links

if (!function_exists('file_links'))
	{
	/** A file's links, and the form to make one. */
	function file_links(Request $request, Deps $deps): Response
		{
		[$projectId, $fileId] = files_ids($request);

		return files_links_page($request, $deps, $projectId, $fileId, null, null, []);
		}
	}

if (!function_exists('file_link_make'))
	{
	/**
	 * Makes a link and answers with the links page showing it, once. A
	 * refusal (days out of range, a photo kept as sent, archived) shows the
	 * page again with the reason.
	 */
	function file_link_make(Request $request, Deps $deps): Response
		{
		[$projectId, $fileId] = files_ids($request);
		files_link_place($deps, $projectId, $fileId);

		$raw  = trim((string) $request->post('days', ''));
		$days = preg_match('/\A\d{1,4}\z/', $raw) === 1 ? (int) $raw : 0;

		try
			{
			$made = $deps->fileLinks()->make($fileId, $days);
			}
		catch (FileRefused $e)
			{
			return files_links_page($request, $deps, $projectId, $fileId, null, $e->fields === [] ? $e->getMessage() : null, $e->fields, $raw);
			}

		return files_links_page($request, $deps, $projectId, $fileId, $made, null, []);
		}
	}

if (!function_exists('file_link_withdraw'))
	{
	function file_link_withdraw(Request $request, Deps $deps): Response
		{
		[$projectId, $fileId] = files_ids($request);
		files_link_place($deps, $projectId, $fileId);

		try
			{
			$deps->fileLinks()->withdraw($fileId, (int) $request->route('link', '0'));
			}
		catch (FileRefused $e)
			{
			return files_links_page($request, $deps, $projectId, $fileId, null, $e->getMessage(), []);
			}

		return Response::redirect('/projects/' . $projectId . '/files/' . $fileId . '/links?done=link-withdrawn');
		}
	}

if (!function_exists('file_link_open'))
	{
	/**
	 * GET /f/{code}: the file a no-login link gives. Public: nobody need be
	 * logged in, and being logged in changes nothing.
	 */
	function file_link_open(Request $request, Deps $deps): Response
		{
		$range = $request->header('Range');
		$count = $request->method !== 'HEAD' && ($range === null || preg_match('/\A\s*bytes\s*=\s*0+\s*-/i', $range) === 1);
		$send  = $deps->fileLinks()->open((string) $request->route('code', ''), $request->clientIp(), $count);

		return FileResponse::make($send, $range, $request->header('If-Range'), $request->header('If-None-Match'))
			->withHeader('X-Robots-Tag', 'noindex, nofollow');
		}
	}

if (!function_exists('files_link_place'))
	{
	/**
	 * Before a change: 404 unless the person may see the file and it is in
	 * the project the address names (a link to change something is never
	 * redirected).
	 */
	function files_link_place(Deps $deps, int $projectId, int $fileId): void
		{
		if ((int) $deps->files()->show($fileId)['on']['projectId'] !== $projectId)
			{
			throw new NotFound();
			}
		}
	}

if (!function_exists('files_links_page'))
	{
	/**
	 * The links page. $made is a link just made (shown once), $error a
	 * refusal, $fields refusals beside the form, $days what the form held.
	 * Opened from an address naming another project (the file moved with
	 * its item), it redirects to the file's own.
	 *
	 * @param array{id:int, url:string, version:int, expiresAt:string}|null $made
	 * @param array<string,string> $fields
	 */
	function files_links_page(Request $request, Deps $deps, int $projectId, int $fileId, ?array $made, ?string $error, array $fields, ?string $days = null): Response
		{
		$service = $deps->fileLinks();
		$locked  = null;

		try
			{
			$data = $service->forFile($fileId);
			}
		catch (FileRefused $e)
			{
			// Archived: still readable, nothing can be shared.
			$locked = $e->getMessage();
			$data   = ['file' => $deps->files()->show($fileId), 'links' => [], 'maxDays' => $service->maxDays(), 'shareable' => false, 'whyNot' => null];
			}

		$f  = $data['file'];
		$on = $f['on'];

		if ((int) $on['projectId'] !== $projectId)
			{
			if ($request->isGet())
				{
				return Response::redirect('/projects/' . $on['projectId'] . '/files/' . $fileId . '/links');
				}

			throw new NotFound();
			}

		$links = array_map(static function (array $l) use ($deps): array
			{
			$expires = (string) projects_when($deps, $l['expiresAt']);
			$state   = match ($l['state'])
				{
				'live'      => 'Works until ' . $expires,
				'withdrawn' => 'Withdrawn ' . projects_when($deps, $l['withdrawnAt']) . ($l['withdrawnByName'] !== null ? ' by ' . $l['withdrawnByName'] : ''),
				default     => 'Expired ' . $expires,
				};
			$uses = $l['useCount'] === 0
				? 'Not opened yet.'
				: 'Opened ' . ($l['useCount'] === 1 ? 'once' : $l['useCount'] . ' times') . ', last ' . projects_when($deps, $l['lastUsedAt']) . '.';

			return $l + [
				'stateText' => $state,
				'madeText'  => (string) projects_when($deps, $l['createdAt']),
				'usesText'  => $uses,
				];
			}, $data['links']);

		[$backPath, $backName] = files_back_to($on, (int) $f['id']);

		return projects_render($deps, 'files/links', [
			'head'      => $deps->projects()->head($projectId),
			'tab'       => 'overview',
			'notice'    => $error === null && $made === null ? projects_notice($request, files_notices()) : null,
			'error'     => $error,
			'fields'    => $fields,
			'file'      => files_rows($deps, [$f])[0],
			'locked'    => $locked,
			'shareable' => (bool) $data['shareable'],
			// P10b-Q12 A: why no link can be made (a module row's file, a
			// photo kept as sent).
			'whyNot'    => $data['whyNot'] ?? null,
			'links'     => $links,
			'maxDays'   => (int) $data['maxDays'],
			'days'      => $days ?? (string) $data['maxDays'],
			'made'      => $made === null ? null : $made + ['expiresText' => (string) projects_when($deps, $made['expiresAt'])],
			'backPath'  => $backPath,
			'backName'  => $backName,
			]);
		}
	}

if (!function_exists('files_back_to'))
	{
	/**
	 * Where a file is shown, without the install's folder, and what to call
	 * it: its item, its comment's item or discussion, or (free-standing) its
	 * project until the Files page exists (step 11).
	 *
	 * @param array<string,mixed> $on FileService::show()['on']
	 * @return array{0:string, 1:string}
	 */
	function files_back_to(array $on, int $fileId): array
		{
		$pid = (int) $on['projectId'];

		require_once __DIR__ . '/comments.php';

		// M1 Part 10b step 20c: a file on a module row, or on a comment on one,
		// is shown on the row's page (through its own address).
		if (comments_module_kind((string) $on['kind']) !== null)
			{
			return [comments_thing_path((string) $on['kind'], $pid, (int) $on['id']) . '#file-' . $fileId, (string) $on['title']];
			}

		if ((string) $on['kind'] === 'comment' && comments_module_kind((string) $on['onKind']) !== null)
			{
			return [comments_thing_path((string) $on['onKind'], $pid, (int) $on['onId']) . '#file-' . $fileId, (string) $on['title']];
			}

		return match ((string) $on['kind'])
			{
			'item'    => ['/projects/' . $pid . '/items/' . $on['id'] . '#file-' . $fileId, (string) $on['title']],
			'comment' => [match ((string) $on['onKind'])
				{
				'item'       => '/projects/' . $pid . '/items/' . $on['onId'],
				'discussion' => '/projects/' . $pid . '/discussions/' . $on['onId'],
				// Step 13: a comment on a free-standing file.
				'file'       => '/projects/' . $pid . '/files/' . $on['onId'],
				default      => '/projects/' . $pid,
				} . '#file-' . $fileId, (string) $on['title']],
			// Free-standing (step 11): its own page on the Files page.
			default   => ['/projects/' . $pid . '/files/' . $fileId, bfm_label('file', true)],
			};
		}
	}

if (!function_exists('files_notices'))
	{
	/**
	 * The ?done= messages every page with a Files section understands.
	 *
	 * @return array<string,string>
	 */
	function files_notices(): array
		{
		return [
			'file-added'     => bfm_label('file') . ' uploaded.',
			'files-added'    => bfm_label('file', true) . ' uploaded.',
			'link-withdrawn' => 'Link withdrawn. It stopped working at once.',
			'folder-added'   => bfm_label('folder') . ' made.',
			'renamed'        => 'Renamed.',
			'same'           => 'Nothing had changed.',
			'moved'          => 'Moved.',
			'restored'       => 'Restored from the bin.',
			'purged'         => 'Deleted for good.',
			'file-deleted'   => bfm_label('file') . ' moved to the bin. It can be restored from the ' . bfm_label('file', true) . ' bin.',
			'folder-deleted' => bfm_label('folder') . ' moved to the bin, with everything in it. It can be restored from the ' . bfm_label('file', true) . ' bin.',
			'version-added'  => 'New version uploaded. Earlier versions are kept below.',
			'version-removed' => 'Version removed.',
			'upload-dropped' => 'Upload dropped. Nothing was saved.',
			];
		}
	}
