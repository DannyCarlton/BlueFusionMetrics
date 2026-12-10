<?php
declare(strict_types=1);

/**
 * Tag pages (C5-BUILDPLAN.md section 6, Part 2). All inside RequireLogin.
 *
 *   GET  /projects/{id}/tags                     the Tags page (Q5 B)      tags_index
 *   POST /projects/{id}/tags                     new tag                   tag_create
 *   GET  /projects/{id}/tags/{tag}               a tag's page              tag_show
 *   GET  /projects/{id}/tags/{tag}/edit          rename, recolor           tag_edit_form
 *   POST /projects/{id}/tags/{tag}/edit                                    tag_update
 *   GET  /projects/{id}/tags/{tag}/delete        confirm, with the counts  tag_delete_form
 *   POST /projects/{id}/tags/{tag}/delete                                  tag_delete
 *   POST /projects/{id}/items/{item}/tags        an item's tags            item_tags_set
 *   POST /projects/{id}/discussions/{d}/tags     a discussion's            discussion_tags_set
 *   POST /projects/{id}/files/{file}/tags        a file's                  file_tags_set
 *
 * Also here, for the other pages: the badges on list lines
 * (tags_add_to_rows), the Tags section on a thing's page
 * (tags_thing_data, drawn by tags/thing), and the Tag filter on the items
 * list, the Discussions list and the Files page (tags_filter_data,
 * tags_filter_ids; ?tag=ID in the address, one tag at a time).
 *
 * Every check is made by TagService (Deps::tags()); what a tag is on is
 * checked by each thing's own service: the items list (ItemService::tree),
 * the Discussions list, FileService::seenAmong, and for a module's rows
 * (M1 Part 10b step 20d) ModulePages::shown(), the host's own read and the
 * row page's permission. Module rows are counted in one column on the Tags
 * page, listed under their module's name on a tag's page, and counted per
 * table on the delete page. So a count on the Tags
 * page is exactly what that reader would find on the tag's page, and
 * things in the bin, or that the reader may not see, are never counted.
 * A tag whose address names another project answers 404.
 *
 * tags.js (script) adds a filter box and "New tag" to the picker: it posts
 * tag_create with "Accept: application/json" and gets {ok: true, tag: {id,
 * name, color}} or {ok: false, message}. Without script the picker is a
 * list of tick boxes and new tags are made on the Tags page.
 */

use Bfm\Core\Deps;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\HttpException;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Projects\Presets;
use Bfm\Core\Tags\TagName;
use Bfm\Core\Tags\TagRefused;
use Bfm\Core\Tags\TagService;

require_once __DIR__ . '/projects.php';
require_once __DIR__ . '/discussions.php';
require_once __DIR__ . '/files-page.php';

// ======================================================= the Tags page

if (!function_exists('tags_index'))
	{
	function tags_index(Request $request, Deps $deps): Response
		{
		return tags_index_page($request, $deps, projects_id($request), null, [], ['name' => '', 'color' => '']);
		}
	}

if (!function_exists('tags_index_page'))
	{
	/**
	 * Every tag in the list, with its color and how many items,
	 * discussions and files the reader can see carry it; "New tag", and
	 * rename / recolor / delete for tag.manage holders.
	 *
	 * @param array<string,string> $fields
	 * @param array{name:string, color:string} $values the new-tag form's
	 */
	function tags_index_page(Request $request, Deps $deps, int $projectId, ?string $error, array $fields, array $values): Response
		{
		$tags  = $deps->tags();
		$list  = $tags->list($projectId);
		$links = $tags->links($projectId);
		$seen  = tags_visible($deps, $projectId, tags_link_ids($links));
		$n     = tags_counts($links, $seen);
		$mods  = tags_module_kinds($tags->kinds());
		$rows  = [];

		foreach ($list as $t)
			{
			$c      = $n[$t['id']] ?? [];
			$rows[] = $t + [
				'counts' => [
					'item'       => $c['item'] ?? 0,
					'discussion' => $c['discussion'] ?? 0,
					'file'       => $c['file'] ?? 0,
					// Step 20d: every module table's rows the reader sees, together.
					'module'     => array_sum(array_intersect_key($c, array_flip($mods))),
					],
				'total'  => array_sum($c),
				];
			}

		$deps->actingFor()->noteProject($projectId);

		return projects_render($deps, 'tags/index', [
			'head'    => $deps->projects()->head($projectId),
			'tab'     => 'tags',
			'notice'  => $error === null ? projects_notice($request, [
				'added'   => 'Tag added.',
				'saved'   => 'Tag saved.',
				'same'    => 'Nothing had changed.',
				'deleted' => 'Tag deleted, and taken off everything that carried it.',
				]) : null,
			'error'   => $error,
			'fields'  => $fields,
			'values'  => $values,
			'rows'    => $rows,
			'can'     => $tags->abilities($projectId),
			'sees'    => ['item' => $seen['item']['see'], 'discussion' => $seen['discussion']['see'], 'file' => $seen['file']['see'],
				'module' => $mods !== []],
			'colors'  => Presets::COLORS,
			'max'     => TagService::MAX_TAGS,
			'nameMax' => TagName::MAX,
			]);
		}
	}

if (!function_exists('tag_create'))
	{
	function tag_create(Request $request, Deps $deps): Response
		{
		$projectId = projects_id($request);
		$values    = ['name' => (string) $request->post('name', ''), 'color' => (string) $request->post('color', '')];
		$json      = tags_wants_json($request);

		try
			{
			$id = $deps->tags()->create($projectId, $values['name'], $values['color'] === '' ? null : $values['color']);
			}
		catch (TagRefused $e)
			{
			if ($json)
				{
				return Response::json(['ok' => false, 'message' => $e->fields['name'] ?? $e->fields['color'] ?? $e->getMessage()], 400);
				}

			return tags_index_page($request, $deps, $projectId, $e->fields === [] ? $e->getMessage() : null, $e->fields, $values);
			}

		if ($json)
			{
			$t = $deps->tags()->find($id);

			return Response::json(['ok' => true, 'tag' => ['id' => $t['id'], 'name' => $t['name'], 'color' => $t['color']]]);
			}

		return Response::redirect('/projects/' . $projectId . '/tags?done=added');
		}
	}

// ======================================================== a tag's page

if (!function_exists('tag_show'))
	{
	/**
	 * Everything carrying the tag that the reader can see, grouped by kind:
	 * items in list order with their path, discussions, files (free-standing
	 * and attached, each with where it is).
	 */
	function tag_show(Request $request, Deps $deps): Response
		{
		[$projectId, $tagId] = tags_ids($request);

		$t     = tags_load($deps, $projectId, $tagId);
		$tags  = $deps->tags();
		$wants = [
			'item'       => $tags->idsWith('item', $tagId),
			'discussion' => $tags->idsWith('discussion', $tagId),
			'file'       => $tags->idsWith('file', $tagId),
			];

		foreach (tags_module_kinds($tags->kinds()) as $kind)
			{
			$wants[$kind] = $tags->idsWith($kind, $tagId);
			}

		$seen = tags_visible($deps, $projectId, $wants);

		$names = $deps->items()->abilities($projectId)['names'];
		$items = [];

		foreach ($seen['item']['rows'] as $r)
			{
			$items[] = [
				'id'        => (int) $r['id'],
				'title'     => (string) $r['title'],
				'pathText'  => implode(' › ', $r['path']),
				'levelName' => (string) ($names[$r['level']] ?? ''),
				'done'      => (bool) $r['done'],
				];
			}

		$discussions = array_map(static fn (array $d): array => discussions_row($deps, $d), array_values($seen['discussion']['rows']));
		$files       = [];

		foreach (files_rows($deps, array_values($seen['file']['rows'])) as $f)
			{
			[$path, $title] = files_back_to($f['on'], (int) $f['id']);
			$files[]        = $f + ['wherePath' => $path, 'whereTitle' => $title];
			}

		// Step 20d: module rows, one list per module table, under the module's
		// name, by `shows`, each to its row's page.
		$modules = [];

		foreach (tags_module_kinds(array_keys($seen)) as $kind)
			{
			$label = $deps->modulePages()->label($kind);

			if ($label === null || $seen[$kind]['rows'] === [])
				{
				continue;
				}

			$modules[] = $label + ['kind' => $kind, 'rows' => array_values(array_map(
				static fn (array $r): array => ['title' => $r['title'], 'url' => $r['url']],
				$seen[$kind]['rows'],
				))];
			}

		$deps->actingFor()->noteProject($projectId);

		return projects_render($deps, 'tags/show', [
			'head'        => $deps->projects()->head($projectId),
			'tab'         => 'tags',
			't'           => $t,
			'items'       => $items,
			'discussions' => $discussions,
			'files'       => $files,
			'modules'     => $modules,
			'sees'        => ['item' => $seen['item']['see'], 'discussion' => $seen['discussion']['see'], 'file' => $seen['file']['see']],
			'can'         => $tags->abilities($projectId),
			]);
		}
	}

// ===================================================== rename, recolor

if (!function_exists('tag_edit_form'))
	{
	function tag_edit_form(Request $request, Deps $deps): Response
		{
		[$projectId, $tagId] = tags_ids($request);

		$t      = tags_load($deps, $projectId, $tagId);
		$locked = tags_require_manage($deps, $projectId);

		if ($locked !== null)
			{
			return tags_index_page($request, $deps, $projectId, $locked, [], ['name' => '', 'color' => '']);
			}

		return tags_edit_page($deps, $t, ['name' => $t['name'], 'color' => (string) $t['color']], null, []);
		}
	}

if (!function_exists('tag_update'))
	{
	function tag_update(Request $request, Deps $deps): Response
		{
		[$projectId, $tagId] = tags_ids($request);

		$t      = tags_load($deps, $projectId, $tagId);
		$values = ['name' => (string) $request->post('name', ''), 'color' => (string) $request->post('color', '')];

		try
			{
			$changed = $deps->tags()->update($tagId, $values['name'], $values['color'] === '' ? null : $values['color']);
			}
		catch (TagRefused $e)
			{
			return tags_edit_page($deps, $t, $values, $e->fields === [] ? $e->getMessage() : null, $e->fields);
			}

		return Response::redirect('/projects/' . $projectId . '/tags?done=' . ($changed ? 'saved' : 'same'));
		}
	}

if (!function_exists('tags_edit_page'))
	{
	/**
	 * @param array{id:int, projectId:int, name:string, color:?string} $t
	 * @param array{name:string, color:string} $values
	 * @param array<string,string> $fields
	 */
	function tags_edit_page(Deps $deps, array $t, array $values, ?string $error, array $fields): Response
		{
		return projects_render($deps, 'tags/edit', [
			'head'    => $deps->projects()->head($t['projectId']),
			'tab'     => 'tags',
			't'       => $t,
			'values'  => $values,
			'error'   => $error,
			'fields'  => $fields,
			'colors'  => Presets::COLORS,
			'nameMax' => TagName::MAX,
			]);
		}
	}

// ============================================================== delete

if (!function_exists('tag_delete_form'))
	{
	function tag_delete_form(Request $request, Deps $deps): Response
		{
		[$projectId, $tagId] = tags_ids($request);

		tags_load($deps, $projectId, $tagId);
		$locked = tags_require_manage($deps, $projectId);

		if ($locked !== null)
			{
			return tags_index_page($request, $deps, $projectId, $locked, [], ['name' => '', 'color' => '']);
			}

		return tags_delete_page($deps, $tagId, null);
		}
	}

if (!function_exists('tag_delete'))
	{
	function tag_delete(Request $request, Deps $deps): Response
		{
		[$projectId, $tagId] = tags_ids($request);

		tags_load($deps, $projectId, $tagId);

		try
			{
			$deps->tags()->delete($tagId);
			}
		catch (TagRefused $e)
			{
			// The only refusal is "archived" or "in the bin", which the
			// confirm page itself would refuse too: say it on the Tags page.
			return tags_index_page($request, $deps, $projectId, $e->getMessage(), [], ['name' => '', 'color' => '']);
			}

		return Response::redirect('/projects/' . $projectId . '/tags?done=deleted');
		}
	}

if (!function_exists('tags_delete_page'))
	{
	/**
	 * Stated: no bin for tags, so the confirm page says how many items,
	 * discussions and files carry it (in the bin or not: all lose it).
	 */
	function tags_delete_page(Deps $deps, int $tagId, ?string $error): Response
		{
		$plan    = $deps->tags()->deletePlan($tagId);
		$modules = [];

		// Step 20d: module rows carrying it, per table (in the bin or not).
		foreach (tags_module_kinds(array_keys($plan['counts'])) as $kind)
			{
			$label = $deps->modulePages()->label($kind);

			if ($plan['counts'][$kind] > 0)
				{
				$modules[] = ($label ?? ['module' => $kind, 'noun' => $kind]) + ['count' => $plan['counts'][$kind]];
				}
			}

		return projects_render($deps, 'tags/delete', [
			'head'   => $deps->projects()->head($plan['tag']['projectId']),
			'tab'    => 'tags',
			't'      => $plan['tag'],
			'counts' => $plan['counts'],
			'modules' => $modules,
			'total'  => $plan['total'],
			'error'  => $error,
			]);
		}
	}

// ===================================================== a thing's tags

if (!function_exists('item_tags_set'))
	{
	function item_tags_set(Request $request, Deps $deps): Response
		{
		[$projectId, $itemId] = items_ids($request);

		$i = $deps->items()->show($itemId);

		if ((int) $i['projectId'] !== $projectId)
			{
			throw new NotFound();
			}

		try
			{
			$r = $deps->tags()->set('item', $itemId, tags_posted($request));
			}
		catch (TagRefused $e)
			{
			return item_page($request, $deps, $i, $e->getMessage());
			}

		return Response::redirect('/projects/' . $projectId . '/items/' . $itemId . '?done=' . tags_done($r) . '#tags');
		}
	}

if (!function_exists('discussion_tags_set'))
	{
	function discussion_tags_set(Request $request, Deps $deps): Response
		{
		$d = discussions_load($request, $deps);

		try
			{
			$r = $deps->tags()->set('discussion', (int) $d['id'], tags_posted($request));
			}
		catch (TagRefused $e)
			{
			return discussion_page($request, $deps, $d, $e->getMessage());
			}

		return Response::redirect('/projects/' . $d['projectId'] . '/discussions/' . $d['id'] . '?done=' . tags_done($r) . '#tags');
		}
	}

if (!function_exists('file_tags_set'))
	{
	function file_tags_set(Request $request, Deps $deps): Response
		{
		[$projectId, $fileId] = files_ids($request);

		$f = $deps->files()->show($fileId);

		if ((int) $f['on']['projectId'] !== $projectId)
			{
			throw new NotFound();
			}

		try
			{
			$r = $deps->tags()->set('file', $fileId, tags_posted($request));
			}
		catch (TagRefused $e)
			{
			return file_page($request, $deps, $projectId, $fileId, $e->getMessage(), []);
			}

		return Response::redirect('/projects/' . $projectId . '/files/' . $fileId . '?done=' . tags_done($r) . '#tags');
		}
	}

if (!function_exists('tags_thing_data'))
	{
	/**
	 * What tags/thing draws on an item's, discussion's or file's page: its
	 * tags as badges, and for tag.manage holders the picker (every tag in
	 * the list, ticked when on). Null when the reader may not see tags
	 * here. The thing's own page has already loaded it (404 otherwise).
	 *
	 * @return array<string,mixed>|null
	 */
	function tags_thing_data(Deps $deps, string $kind, int $thingId, int $projectId, string $action, string $noun): ?array
		{
		$tags = $deps->tags();
		$can  = $tags->abilities($projectId);

		if (!$can['view'])
			{
			return null;
			}

		$on  = $tags->on($kind, $thingId);
		$all = [];

		if ($can['manage'])
			{
			$have = array_flip(array_column($on, 'id'));

			foreach ($tags->list($projectId) as $t)
				{
				$all[] = $t + ['on' => isset($have[$t['id']])];
				}
			}

		return [
			'projectId' => $projectId,
			'tags'      => $on,
			'all'       => $all,
			'can'       => $can,
			'action'    => $action,
			'noun'      => $noun,
			'max'       => TagService::MAX_PER_THING,
			'nameMax'   => TagName::MAX,
			];
		}
	}

if (!function_exists('tags_notices'))
	{
	/** @return array<string,string> */
	function tags_notices(): array
		{
		return [
			'tags-saved' => 'Tags saved.',
			'tags-same'  => 'The tags had not changed.',
			];
		}
	}

// ================================================ badges and filters

if (!function_exists('tags_add_to_rows'))
	{
	/**
	 * Adds 'tags' (by name, [] for none) to list rows of one kind: one
	 * query for the whole list. Rows in a project where the reader may not
	 * see tags get [].
	 *
	 * @param list<array<string,mixed>> $rows each with 'id'
	 * @return list<array<string,mixed>>
	 */
	function tags_add_to_rows(Deps $deps, string $kind, array $rows): array
		{
		if ($rows === [])
			{
			return $rows;
			}

		$on = $deps->tags()->tagsFor($kind, array_map(static fn (array $r): int => (int) $r['id'], $rows));

		return array_map(static fn (array $r): array => $r + ['tags' => $on[(int) $r['id']] ?? []], $rows);
		}
	}

if (!function_exists('tags_query_tag'))
	{
	/** ?tag=ID from the address: a positive whole number, or null. */
	function tags_query_tag(Request $request): ?int
		{
		$raw = $request->query('tag');

		return is_string($raw) && preg_match('/\A[1-9]\d{0,17}\z/', $raw) === 1 ? (int) $raw : null;
		}
	}

if (!function_exists('tags_filter_ids'))
	{
	/**
	 * The things of one kind carrying a tag, as a set (id => true), for a
	 * list's Tag filter; null when the tag is not one the reader sees in
	 * this project (the filter is then ignored, as an unknown view is).
	 *
	 * @return array<int,true>|null
	 */
	function tags_filter_ids(Deps $deps, string $kind, int $tagId, int $projectId): ?array
		{
		try
			{
			if ($deps->tags()->find($tagId)['projectId'] !== $projectId)
				{
				return null;
				}

			return array_fill_keys($deps->tags()->idsWith($kind, $tagId), true);
			}
		catch (NotFound)
			{
			return null;
			}
		}
	}

if (!function_exists('tags_filter_data'))
	{
	/**
	 * What tags/filter draws above a list: a GET form with a Tag select
	 * (?tag=ID), the list's other choices kept as hidden fields. Null when
	 * the reader may not see tags here or the list has none.
	 *
	 * @param array<string,string> $keep the list's other query values
	 * @return array{id:string, action:string, options:list<array{id:int, name:string, color:?string}>, selected:?int, keep:array<string,string>}|null
	 */
	function tags_filter_data(Deps $deps, int $projectId, ?int $selected, string $action, array $keep, string $id): ?array
		{
		$tags = $deps->tags();

		if (!$tags->abilities($projectId)['view'])
			{
			return null;
			}

		$list = $tags->list($projectId);

		if ($list === [])
			{
			return null;
			}

		return ['id' => $id, 'action' => $action, 'options' => $list, 'selected' => $selected, 'keep' => $keep];
		}
	}

if (!function_exists('tags_name_of'))
	{
	/**
	 * @param array{options:list<array{id:int, name:string}>}|null $filter
	 */
	function tags_name_of(?array $filter, ?int $tagId): ?string
		{
		foreach ($filter['options'] ?? [] as $o)
			{
			if ($o['id'] === $tagId)
				{
				return $o['name'];
				}
			}

		return null;
		}
	}

// ===================================================== what is seen

if (!function_exists('tags_visible'))
	{
	/**
	 * Of these candidates, the things the reader sees in this project, each
	 * through its own service (the bin, permissions, Limits): items from the
	 * items list (in its order), discussions from the Discussions list, files
	 * from FileService::seenAmong. see: whether the reader sees that kind
	 * here at all.
	 *
	 * @param array<string, list<int>> $candidates kind => ids
	 * @return array<string, array{see:bool, rows:array<int, array<string,mixed>>}>
	 */
	function tags_visible(Deps $deps, int $projectId, array $candidates): array
		{
		$out = [];

		$want  = array_fill_keys($candidates['item'] ?? [], true);
		$items = $deps->items();
		$see   = $items->abilities($projectId)['view'];
		$rows  = [];

		if ($see && $want !== [])
			{
			foreach ($items->tree($projectId)['items'] as $r)
				{
				if (isset($want[(int) $r['id']]))
					{
					$rows[(int) $r['id']] = $r;
					}
				}
			}

		$out['item'] = ['see' => $see, 'rows' => $rows];

		$want = array_fill_keys($candidates['discussion'] ?? [], true);
		$ds   = $deps->discussions();
		$see  = $ds->abilities($projectId)['view'];
		$rows = [];

		if ($see && $want !== [])
			{
			foreach ($ds->list($projectId) as $d)
				{
				if (isset($want[(int) $d['id']]))
					{
					$rows[(int) $d['id']] = $d;
					}
				}
			}

		$out['discussion'] = ['see' => $see, 'rows' => $rows];

		$files = $deps->files();

		try
			{
			$see = $files->abilities('project', $projectId)['view'];
			}
		catch (HttpException)
			{
			$see = false;
			}

		$rows = [];

		if ($see)
			{
			foreach ($files->seenAmong($projectId, $candidates['file'] ?? []) as $f)
				{
				$rows[(int) $f['id']] = $f;
				}
			}

		$out['file'] = ['see' => $see, 'rows' => $rows];

		// Step 20d: a module table's rows, read as the reader through the
		// host and the row page's permission, kept to this project.
		foreach (tags_module_kinds(array_keys($candidates)) as $kind)
			{
			$rows = [];

			foreach ($deps->modulePages()->shown($kind, $candidates[$kind]) as $id => $r)
				{
				// E2 6d (finding 23): and only while the row's page shows
				// its tags to the reader (a locked lesson's do not).
				if ($r['projectId'] === $projectId && $deps->modulePages()->partShown($kind, (int) $id, 'tags'))
					{
					$rows[$id] = $r;
					}
				}

			$out[$kind] = ['see' => true, 'rows' => $rows];
			}

		return $out;
		}
	}

if (!function_exists('tags_module_kinds'))
	{
	/**
	 * Of these kinds, the modules' (M1 Part 10b step 20d): every one that is
	 * not core's item, discussion or file.
	 *
	 * @param list<string> $kinds
	 * @return list<string>
	 */
	function tags_module_kinds(array $kinds): array
		{
		return array_values(array_filter(array_map('strval', $kinds), static fn (string $k): bool => !\Bfm\Core\Tags\TagKinds::isCore($k)));
		}
	}

if (!function_exists('tags_link_ids'))
	{
	/**
	 * @param array<string, list<array{thingId:int, tagId:int}>> $links
	 * @return array<string, list<int>>
	 */
	function tags_link_ids(array $links): array
		{
		return array_map(static fn (array $rows): array => array_values(array_unique(array_column($rows, 'thingId'))), $links);
		}
	}

if (!function_exists('tags_counts'))
	{
	/**
	 * tag id => kind => how many things the reader sees carry it.
	 *
	 * @param array<string, list<array{thingId:int, tagId:int}>> $links
	 * @param array<string, array{see:bool, rows:array<int, mixed>}> $seen
	 * @return array<int, array<string,int>>
	 */
	function tags_counts(array $links, array $seen): array
		{
		$out = [];

		foreach ($links as $kind => $rows)
			{
			foreach ($rows as $l)
				{
				if (isset($seen[$kind]['rows'][$l['thingId']]))
					{
					$out[$l['tagId']][$kind] = ($out[$l['tagId']][$kind] ?? 0) + 1;
					}
				}
			}

		return $out;
		}
	}

// ============================================================== shared

if (!function_exists('tags_ids'))
	{
	/** @return array{0:int, 1:int} project id, tag id from the address */
	function tags_ids(Request $request): array
		{
		return [(int) $request->route('id', '0'), (int) $request->route('tag', '0')];
		}
	}

if (!function_exists('tags_load'))
	{
	/**
	 * TagService::find() for the tag in the address; 404 unless it is in
	 * the project the address names.
	 *
	 * @return array{id:int, projectId:int, name:string, color:?string}
	 */
	function tags_load(Deps $deps, int $projectId, int $tagId): array
		{
		$t = $deps->tags()->find($tagId);

		if ($t['projectId'] !== $projectId)
			{
			throw new NotFound();
			}

		return $t;
		}
	}

if (!function_exists('tags_require_manage'))
	{
	/**
	 * Before showing a form that changes tags: returns why not when the
	 * project is archived or in the bin (the caller shows it on the Tags
	 * page), null when the form may be shown; 403 without tag.manage. The
	 * POST checks again.
	 */
	function tags_require_manage(Deps $deps, int $projectId): ?string
		{
		$can = $deps->tags()->abilities($projectId);

		if ($can['manage'])
			{
			return null;
			}

		if ($can['locked'] !== null)
			{
			return $can['locked'];
			}

		throw new Forbidden('Changing tags needs "Manage tags" in this ' . bfm_label('project', false, true) . '.');
		}
	}

if (!function_exists('tags_posted'))
	{
	/**
	 * The ticked boxes (tags[]): whole numbers only, anything else dropped.
	 * At most 200 read (the service refuses more than 20 on one thing).
	 *
	 * @return list<int>
	 */
	function tags_posted(Request $request): array
		{
		$out = [];

		foreach (array_slice($request->postArray('tags'), 0, TagService::MAX_TAGS) as $v)
			{
			if (is_string($v) && preg_match('/\A[1-9]\d{0,17}\z/', $v) === 1)
				{
				$out[] = (int) $v;
				}
			}

		return $out;
		}
	}

if (!function_exists('tags_done'))
	{
	/** @param array{added:list<string>, removed:list<string>} $r */
	function tags_done(array $r): string
		{
		return $r['added'] === [] && $r['removed'] === [] ? 'tags-same' : 'tags-saved';
		}
	}

if (!function_exists('tags_wants_json'))
	{
	/** tags.js asks for JSON; a plain form does not. */
	function tags_wants_json(Request $request): bool
		{
		return str_contains((string) $request->header('Accept'), 'application/json');
		}
	}
