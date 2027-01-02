<?php
declare(strict_types=1);

/**
 * Project pages (C1-BUILDPLAN.md sections 8-10). All inside RequireLogin,
 * except home_show (core/pages/home.php), which calls projects_index() for
 * a logged-in visitor.
 *
 *   GET  /projects                         the tree (Q10 C)              projects_index
 *   GET  /projects/archived                archived list                 projects_archived
 *   GET  /projects/bin                     the bin (plan section 7)      projects_bin
 *   GET  /projects/switcher                JSON for switcher.js (Q11 A)  projects_switcher
 *   GET  /projects/new?parent=             create form                   project_new_form
 *   POST /projects/new                                                   project_create
 *   GET  /projects/{id}                    overview; the bin view or     project_show
 *                                          the join view when those apply
 *   GET  /projects/{id}/edit               details form                  project_edit_form
 *   POST /projects/{id}/edit                                             project_update
 *   POST /projects/{id}/status                                           project_status
 *   GET  /projects/{id}/setup              level names, status labels,   project_setup_form
 *                                          the kind (M1 Part 13)
 *   POST /projects/{id}/setup              part=kind: the kind form      project_setup
 *   GET  /projects/{id}/complete|reopen|archive|unarchive|delete
 *                                          what will be affected (Q5 A)  project_<action>_form
 *   POST the same                                                        project_<action>
 *   POST /projects/{id}/restore                                          project_restore
 *   GET  /projects/{id}/purge              type the name (P-2 A)         project_purge_form
 *   POST /projects/{id}/purge                                            project_purge
 *   GET  /projects/{id}/move               where to                      project_move_form
 *   POST /projects/{id}/move/review        who gains, who loses (Q6 A)   project_move_review
 *   POST /projects/{id}/move                                             project_move
 *   GET  /projects/{id}/copy               the choices (C2 Q15 C)        project_copy_form
 *   POST /projects/{id}/copy                                             project_copy
 *   GET  /projects/{id}/members            members (replaces B3's page)  project_members
 *   POST /projects/{id}/members/add | add-login | {user}/role | remove | restore | lift | restore-limit
 *   POST /projects/{id}/visibility                                       project_visibility
 *   POST /projects/{id}/join               administrator join            project_join
 *
 * Every check is made by the service a page calls (Deps::projects(),
 * Deps::members()); pages ask Deps::permissions() only which controls to
 * show. A project the person may not see answers 404 everywhere, never
 * 403: the members POSTs ask requireProject('project.view') first, since
 * MembershipService on its own answers 403.
 *
 * A rule's refusal (ProjectRefused, RoleRefused) shows the page again with
 * the reason and, on forms, each field's own message. After a change each
 * POST redirects (303) with ?done=<code>; the code picks one of a fixed set
 * of messages; nothing from the address is printed.
 */

use Bfm\Core\Deps;
use Bfm\Core\Http\BadRequest;
use Bfm\Core\Http\Forbidden;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Permissions\RoleRefused;
use Bfm\Core\Projects\Presets;
use Bfm\Core\Projects\ProjectRefused;

// The project page draws its items with items_list_data() (C2 Part 2).
require_once __DIR__ . '/items.php';

// ================================================================= lists

if (!function_exists('projects_index'))
	{
	function projects_index(Request $request, Deps $deps): Response
		{
		$projects = $deps->projects();
		// M1 Part 13 step 23b (P13-Q7 A): ?kind=plain or a kind on here narrows
		// the tree; anything else (a kind whose module was switched off since
		// the link was made) shows every project.
		$kinds    = $projects->kinds();
		$raw      = (string) $request->query('kind', '');
		$filter   = $raw === 'plain' ? '' : (isset($kinds[$raw]) ? $raw : null);
		$tree     = $projects->tree($filter);
		$counts   = $deps->items()->projectCounts(array_column($tree, 'id'));
		$due      = projects_due_data($deps);

		return projects_render($deps, 'projects/index', [
			'notice'        => projects_notice($request, [
				'deleted' => 'Moved to the bin.',
				'purged'  => 'Deleted for good.',
				]),
			'rows'          => array_map(static fn (array $r): array => projects_row($r, $counts), $tree),
			'archivedCount' => count($projects->archivedList()),
			'binCount'      => count($projects->binList()),
			'canCreate'     => $deps->permissions()->can('projects.create'),
			// T1 Part 3b (T1-Q17 A): nothing here yet, for someone who may
			// start one: the large "Start your first ..." in the main column.
			'emptyStart'    => $tree === [] && $filter === null && $deps->permissions()->can('projects.create')
				? ($projects->archivedList() === [] ? 'first' : 'new') : null,
			// M1 Part 13 step 23b: a "New <kind>" button for each, and the Kind
			// filter while there is any (P13-Q3 A, Q7 A).
			'kinds'         => array_values($kinds),
			'kindFilter'    => $filter === null ? '' : ($filter === '' ? 'plain' : $filter),
			// C2 plan section 9: "due for me" above the tree. The home page
			// after login is this page (C1 Q10 C), so both show it.
			'due'           => $due,
			'numbers'       => projects_due_numbers($due),
			'dueActing'     => $deps->permissions()->actingFor() !== null,
			// C5 Q9 B: the latest activity across every project the person
			// sees, below the tree; /activity has the rest, with filters.
			'feed'          => projects_home_feed($deps),
			// T1 (Danny 12-12): the box offering the tour, until No thanks or
			// the tour's end; never while acting for someone; and only once the
			// tour can run (its script is there: T1 Part 3), so nobody lands on
			// the written steps expecting a tour.
			// UPD Part 2 (UPD-Q1 A): a newer version, for whoever may install it.
			'updateOffer'   => projects_update_offer($deps),
			// LOOK Part 6e (LOOK-Q11 A): the new look, offered to an Owner of a site that kept its old one.
			'lookOffer'     => projects_look_offer($deps),
			'tourOffer'     => $deps->help()->tourReady() && $deps->account()->tourOffered(),
			]);
		}
	}

if (!function_exists('projects_update_offer'))
	{
	/** The newer version's number, or null. The Projects page never fails over this: Access > Updates shows what is wrong. */
	function projects_update_offer(Deps $deps): ?string
		{
		try
			{
			return $deps->updates()->offer();
			}
		catch (\Throwable $e)
			{
			$deps->log()->log('warning', 'The box about a new version could not be drawn.', ['error' => $e->getMessage()]);

			return null;
			}
		}
	}

if (!function_exists('projects_look_offer'))
	{
	/**
	 * The new look to offer, or null. The Projects page never fails over this.
	 *
	 * @return array{title:string, picture:?string}|null
	 */
	function projects_look_offer(Deps $deps): ?array
		{
		try
			{
			return $deps->look()->offered();
			}
		catch (\Throwable $e)
			{
			$deps->log()->log('warning', 'The box about the new look could not be drawn.', ['error' => $e->getMessage()]);

			return null;
			}
		}
	}

if (!function_exists('projects_due_data'))
	{
	/**
	 * "Due for me" (C2 plan section 9) with words: each line's due date in
	 * the viewer's zone. Null when there is no person to show it for.
	 *
	 * @return array<string,mixed>|null
	 */
	function projects_due_data(Deps $deps): ?array
		{
		$due = $deps->items()->dueForMe();

		if ($due === null)
			{
			return null;
			}

		foreach ($due['sections'] as $s => $section)
			{
			foreach ($section['groups'] as $g => $group)
				{
				foreach ($group['items'] as $n => $i)
					{
					$due['sections'][$s]['groups'][$g]['items'][$n]['dueText'] = (string) items_due_text($i['due']);
					}
				}
			}

		return $due;
		}
	}

if (!function_exists('projects_due_numbers'))
	{
	/**
	 * The numbers beside the Projects page's title (LOOK Part 5): how many of
	 * the person's own are overdue, and how many due today or in the next
	 * 7 days, counted from what "Due for you" lists; each leads to its heading
	 * there.
	 *
	 * @param array<string,mixed>|null $due projects_due_data()
	 * @return list<array{words:string, href:string, late:bool}>
	 */
	function projects_due_numbers(?array $due): array
		{
		$n = [];

		foreach ($due['sections'][0]['groups'] ?? [] as $g)
			{
			$n[$g['key']] = count($g['items']);
			}

		return bfm_title_numbers(
			['overdue' => $n['overdue'] ?? 0, 'week' => ($n['today'] ?? 0) + ($n['week'] ?? 0), 'done' => 0, 'total' => 0],
			null,
			isset($n['today']) ? '#due-today' : '#due-week',
		);
		}
	}

if (!function_exists('projects_archived'))
	{
	function projects_archived(Request $request, Deps $deps): Response
		{
		$rows = [];

		foreach ($deps->projects()->archivedList() as $a)
			{
			$rows[] = $a + ['archivedText' => projects_when($deps, $a['archivedAt'])];
			}

		return projects_render($deps, 'projects/archived', ['rows' => $rows]);
		}
	}

if (!function_exists('projects_bin'))
	{
	function projects_bin(Request $request, Deps $deps): Response
		{
		return projects_bin_page($request, $deps, null);
		}
	}

if (!function_exists('projects_bin_page'))
	{
	function projects_bin_page(Request $request, Deps $deps, ?string $error): Response
		{
		$projects = $deps->projects();
		$rows     = [];

		foreach ($projects->binList() as $b)
			{
			$rows[] = $b + [
				'deletedText' => projects_when($deps, $b['deletedAt']),
				'removedText' => projects_when($deps, $b['removedOn']),
				];
			}

		// Plan section 7: the site bin stays projects only, plus a line per
		// project with items in its own bin.
		$paths     = array_column($projects->switcher(), 'path', 'id');
		$itemLines = [];

		foreach ($deps->items()->binCounts(array_keys($paths)) as $pid => $n)
			{
			$itemLines[] = ['id' => $pid, 'path' => $paths[$pid], 'count' => $n];
			}

		return projects_render($deps, 'projects/bin', [
			'notice'   => $error === null ? projects_notice($request, [
				'deleted' => 'Moved to the bin. It can be restored from here until the date shown.',
				'purged'  => 'Deleted for good.',
				]) : null,
			'error'    => $error,
			'rows'     => $rows,
			'itemLines' => $itemLines,
			'days'     => $projects->binDays(),
			'canPurge' => $deps->permissions()->can('settings.manage'),
			]);
		}
	}

if (!function_exists('projects_switcher'))
	{
	/**
	 * The switcher's list (Q11 A), fetched by switcher.js the first time it
	 * opens. Only projects the person may see (while acting for someone,
	 * that person's), each with its path as the person may see it.
	 */
	function projects_switcher(Request $request, Deps $deps): Response
		{
		$out = [];

		foreach ($deps->projects()->switcher() as $p)
			{
			$out[] = [
				'id'     => $p['id'],
				'path'   => $p['path'],
				'color'  => $p['color'],
				'recent' => $p['recent'],
				];
			}

		return Response::json(['projects' => $out]);
		}
	}

// ======================================================= the project page

if (!function_exists('project_show'))
	{
	function project_show(Request $request, Deps $deps): Response
		{
		return project_show_page($request, $deps, projects_id($request), null);
		}
	}

if (!function_exists('project_show_page'))
	{
	function project_show_page(Request $request, Deps $deps, int $id, ?string $error): Response
		{
		$projects = $deps->projects();
		$perm     = $deps->permissions();

		try
			{
			$p = $projects->show($id);
			}
		catch (NotFound $e)
			{
			// In the bin: only someone who may restore it learns it exists.
			$bin = $projects->binnedView($id);

			if ($bin !== null)
				{
				return projects_binned_page($request, $deps, $bin, $error);
				}

			// An administrator who may join any project (B3 Q4 B).
			$join = $projects->joinView($id);

			if ($join !== null)
				{
				return projects_render($deps, 'projects/join', [
					'project' => $join,
					'error'   => $error,
					'roles'   => $deps->members()->projectRoles(),
					'acting'  => $perm->actingFor() !== null,
					]);
				}

			throw $e;
			}

		// Q19a A: opening a project while acting for someone, where I am not
		// a member myself, is recorded for its members to see.
		$deps->actingFor()->noteProject($id);

		$members  = $deps->members();
		$canView  = $p['can']['members.view'];
		$list     = $canView ? $members->members($id) : [];
		$current  = array_values(array_filter($list, static fn (array $m): bool => $m['state'] === 'member'));
		$counts   = $deps->items()->projectCounts(array_column($p['children'], 'id'));
		$children = array_map(static fn (array $r): array => projects_row($r, $counts), $p['children']);

		// C6: opening the project marks the opener's lines about the
		// project itself read (membership, "added N items"); Follow.
		$deps->notifications()->opened('project', $id);

		return projects_render($deps, 'projects/show', [
			'projectFollow' => $deps->notifications()->projectFollowView($id),
			'head'         => projects_head_from($p),
			'tab'          => 'overview',
			'notice'       => $error === null ? projects_notice($request, [
				'created'    => 'Created.',
				'saved'      => 'Saved.',
				'same'       => 'Nothing had changed.',
				'status'     => 'Status set.',
				'setup'      => 'Level names and status labels saved.',
				'kind'       => 'Kind changed.',
				'completed'  => 'Marked done.',
				'reopened'   => 'Reopened.',
				'archived'   => 'Archived. It can be seen but not changed until it is unarchived.',
				'unarchived' => 'Unarchived.',
				'restored'   => 'Restored from the bin, with everything that went in with it.',
				'moved'      => 'Moved.',
				'joined'     => 'You joined. Its ' . bfm_label('member', true, true) . ' are shown that you joined as an administrator.',
				'item-added'    => 'Added.',
				'item-several'  => 'Added, one for each person.',
				'items-added'   => 'Added. Dates and assignees can be set on each one.',
				'copied'        => 'Copied. This is the new copy.',
				'item-done'     => 'Marked done.',
				'item-reopened' => 'Reopened.',
				'item-deleted'  => 'Moved to this ' . bfm_label('project', false, true) . '\'s bin.',
				]) : null,
			'binNotice'    => $error === null && $request->query('done') === 'item-deleted',
			'items'        => items_list_data($request, $deps, $id),
			// C3 section 9: the 5 discussions with the latest activity, or null
			// without comment.view.
			'discussions'  => discussions_block_data($deps, $id),
			// C4 section 9: the 5 newest free-standing files, or null without
			// file.view.
			'filesBlock'   => projects_files_block($deps, $id),
			// C5 Q9 B: the latest 10 lines of the Activity tab.
			'recent'       => projects_recent_feed($deps, $id),
			'error'        => $error,
			'p'            => $p,
			'can'          => $p['can'],
			'priorityText' => projects_priority($p['priority']),
			'startText'    => projects_day($p['startOn']),
			'dueText'      => projects_day($p['dueOn']),
			'statusSetAt'  => $p['status'] === null ? null : projects_when($deps, $p['status']['setAt']),
			'completedAt'  => projects_when($deps, $p['completedAt']),
			'children'     => $children,
			'archived'     => $p['archivedIn'] !== null,
			'canJoin'      => $perm->can('projects.join_any') && !$members->isMember($id),
			'roles'        => $members->projectRoles(),
			'acting'       => $perm->actingFor() !== null,
			'memberCount'  => count($current),
			'memberNames'  => array_slice(array_column($current, 'name'), 0, 8),
			'notices'      => $canView ? projects_notice_times($deps, $members->notices($id, 5)) : [],
			'tones'        => Presets::TONE_LABELS,
			// C2 plan section 11: somewhere a copy may go (archived ones too).
			'canCopy'      => $projects->copyTargets($id) !== [],
			// M1 Part 13 step 23b: "Add a <kind> inside it" for each kind on here
			// other than its own (P13-Q2 A: the plain button keeps its kind).
			'kinds'        => array_values(array_filter($projects->kinds(),
				static fn (array $k): bool => $k['name'] !== (($p['kindInfo']['on'] ?? false) ? $p['kind'] : null))),
			]);
		}
	}

if (!function_exists('projects_home_feed'))
	{
	/** The home page's feed lines (C5), drawn by feed/lines. */
	function projects_home_feed(Deps $deps): array
		{
		require_once __DIR__ . '/feed.php';

		return feed_home($deps);
		}
	}

if (!function_exists('projects_recent_feed'))
	{
	/** Recent activity on the project page (C5), drawn by feed/lines. */
	function projects_recent_feed(Deps $deps, int $id): array
		{
		require_once __DIR__ . '/feed.php';

		return feed_recent($deps, $id);
		}
	}

if (!function_exists('projects_files_block'))
	{
	/**
	 * The project page's Files block (C4 section 9): the 5 newest
	 * free-standing files as files/list draws them, and how many there are.
	 * Null when the person sees the project but not its files.
	 *
	 * @return array{files:list<array<string,mixed>>, total:int, add:bool, locked:bool}|null
	 */
	function projects_files_block(Deps $deps, int $id): ?array
		{
		require_once __DIR__ . '/files.php';

		$b = $deps->files()->latest($id);

		if ($b === null)
			{
			return null;
			}

		// T1 Part 3b (T1-Q21 A): the empty block says how to add one, or who
		// can; asked only while it is empty.
		$can = $b['files'] === [] ? $deps->files()->abilities(\Bfm\Core\Files\FileStore::FREE_STANDING, $id) : null;

		return [
			'files'  => files_rows($deps, $b['files']),
			'total'  => $b['total'],
			'add'    => $can['add'] ?? false,
			'locked' => ($can['reason'] ?? null) !== null,
			];
		}
	}

if (!function_exists('projects_binned_page'))
	{
	/**
	 * @param array{id:int, name:string, deletedAt:string, removedOn:string, withParent:bool, binnedInName:?string, blockedByName:?string, canRestore:bool, canPurge:bool} $bin
	 */
	function projects_binned_page(Request $request, Deps $deps, array $bin, ?string $error): Response
		{
		return projects_render($deps, 'projects/binned', [
			'bin'         => $bin,
			'error'       => $error,
			'deletedText' => projects_when($deps, $bin['deletedAt']),
			'removedText' => projects_when($deps, $bin['removedOn']),
			]);
		}
	}

if (!function_exists('project_status'))
	{
	function project_status(Request $request, Deps $deps): Response
		{
		$id  = projects_id($request);
		$raw = (string) $request->post('status_id', '');

		if ($raw !== '' && preg_match('/\A\d{1,18}\z/', $raw) !== 1)
			{
			throw new BadRequest('That is not a status.');
			}

		try
			{
			$changed = $deps->projects()->setStatus($id, $raw === '' ? null : (int) $raw);
			}
		catch (ProjectRefused $e)
			{
			return project_show_page($request, $deps, $id, $e->getMessage());
			}

		return Response::redirect('/projects/' . $id . '?done=' . ($changed ? 'status' : 'same'));
		}
	}

// ========================================================== create, edit

if (!function_exists('project_new_form'))
	{
	function project_new_form(Request $request, Deps $deps): Response
		{
		$parentId = projects_parent_query($request);
		$values   = projects_blank_values($parentId);

		// M1 Part 13 step 23b (P13-Q2 A, Q3 A): ?kind=<a kind on here> is "New
		// Course", starting from the kind's level names; ?kind=plain a plain
		// project inside one of a kind; without it a sub-project takes its
		// parent's kind. A kind not on here answers 404, as a module page does.
		$raw = $request->query('kind');

		if ($raw !== null)
			{
			if ($raw === 'plain')
				{
				$values['kind'] = '';
				}
			elseif (isset($deps->projects()->kinds()[$raw]))
				{
				$values['kind']         = $raw;
				$values['level_preset'] = \Bfm\Core\Projects\ProjectService::KIND_LEVELS . $raw;
				}
			else
				{
				throw new NotFound();
				}
			}

		return project_form_page($deps, $parentId, null, $values, null, []);
		}
	}

if (!function_exists('project_create'))
	{
	function project_create(Request $request, Deps $deps): Response
		{
		$raw      = (string) $request->post('parent', '');
		$parentId = $raw === '' ? null : projects_int($raw);
		$input    = projects_form_input($request, true);

		try
			{
			$id = $deps->projects()->create($input, $parentId);
			}
		catch (ProjectRefused $e)
			{
			return project_form_page($deps, $parentId, null, $input, $e->getMessage(), $e->fields);
			}

		return Response::redirect('/projects/' . $id . '?done=created');
		}
	}

if (!function_exists('project_edit_form'))
	{
	function project_edit_form(Request $request, Deps $deps): Response
		{
		$id = projects_id($request);
		$p  = $deps->projects()->show($id);

		if (!$p['can']['project.edit'])
			{
			throw new Forbidden('You do not have permission to do that here.');
			}

		if ($p['archivedIn'] !== null)
			{
			return project_show_page($request, $deps, $id, projects_archived_words($p));
			}

		return project_form_page($deps, null, $p, [
			'name'        => $p['name'],
			'description' => $p['description'],
			'start_on'    => (string) $p['startOn'],
			'due_on'      => (string) $p['dueOn'],
			'priority'    => (string) $p['priority'],
			'color'       => (string) $p['color'],
			], null, []);
		}
	}

if (!function_exists('project_update'))
	{
	function project_update(Request $request, Deps $deps): Response
		{
		$id    = projects_id($request);
		$input = projects_form_input($request, false);

		try
			{
			$changed = $deps->projects()->update($id, $input);
			}
		catch (ProjectRefused $e)
			{
			return project_form_page($deps, null, $deps->projects()->show($id), $input, $e->getMessage(), $e->fields);
			}

		return Response::redirect('/projects/' . $id . '?done=' . ($changed ? 'saved' : 'same'));
		}
	}

if (!function_exists('project_form_page'))
	{
	/**
	 * The create and edit forms. $project is the project being edited (from
	 * show()), or null when creating; $parentId the new project's parent.
	 *
	 * @param array<string,mixed>|null $project
	 * @param array<string,mixed>      $values typed or current values
	 * @param array<string,string>     $fields field => message
	 */
	function project_form_page(Deps $deps, ?int $parentId, ?array $project, array $values, ?string $error, array $fields): Response
		{
		$projects = $deps->projects();
		$creating = $project === null;
		$parent   = null;

		if ($creating)
			{
			if ($parentId === null)
				{
				$deps->permissions()->require('projects.create');
				}
			else
				{
				$parent = $projects->head($parentId);

				if (!$parent['can']['project.edit'])
					{
					throw new Forbidden('You do not have permission to do that here.');
					}
				}
			}

		$data = [
			'creating' => $creating,
			'parent'   => $parent,
			'project'  => $project,
			'head'     => $project === null ? null : projects_head_from($project),
			'tab'      => 'edit',
			'values'   => $values + projects_blank_values($parentId),
			'error'    => $error,
			'fields'   => $fields,
			'colors'   => Presets::COLORS,
			'priorities' => [1 => 'High', 2 => 'Normal', 3 => 'Low'],
			'help'     => '**bold**, *italic*, - list, 1. numbered list, [link](https://...)',
			];

		if ($creating)
			{
			// M1 Part 13 step 23b: the kind it is made with. kindValue is the
			// form's hidden field (null: none, so a sub-project takes its
			// parent's kind); kind is the kind on here it will have, for the
			// heading and the kind's own level names.
			$kinds              = $projects->kinds();
			$data['kindValue']  = array_key_exists('kind', $values) ? (string) $values['kind'] : null;
			$effective          = $data['kindValue'] ?? ($parent['kind'] ?? null);
			$data['kind']       = $effective !== null && isset($kinds[$effective]) ? $kinds[$effective] : null;
			$ownLevels          = $data['kind'] !== null && $data['kindValue'] !== null && $data['kindValue'] !== ($parent['kind'] ?? null)
				? $data['kind'] : null;

			$setup = $projects->startingSetup($parentId);
			$data += projects_preset_data($parentId === null ? null : (string) $parent['name'], $setup, $ownLevels);
			$data['levelRows']  = projects_pad($values['levels'] ?? [], 4, ['name' => '', 'plural' => '']);
			$data['statusRows'] = projects_pad($values['statuses'] ?? [], 8, ['id' => '', 'label' => '', 'tone' => 'good']);
			$data['tones']      = Presets::TONE_LABELS;
			$data['tagOptions'] = projects_tag_options($deps, $parentId === null ? null : $parent);
			}

		return projects_render($deps, 'projects/form', $data);
		}
	}

// ================================================================= setup

if (!function_exists('project_setup_form'))
	{
	function project_setup_form(Request $request, Deps $deps): Response
		{
		$id = projects_id($request);
		$p  = $deps->projects()->show($id);

		if (!$p['can']['project.edit'])
			{
			throw new Forbidden('You do not have permission to do that here.');
			}

		if ($p['archivedIn'] !== null)
			{
			return project_show_page($request, $deps, $id, projects_archived_words($p));
			}

		$levels = array_map(static fn (array $l): array => ['name' => $l['name'], 'plural' => $l['plural']], $p['levels']);
		$labels = array_map(static fn (array $s): array => ['id' => (string) $s['id'], 'label' => $s['label'], 'tone' => $s['tone']], $p['statuses']);

		return project_setup_page($deps, $p, $levels, $labels, null, []);
		}
	}

if (!function_exists('project_kind'))
	{
	/**
	 * The Setup page's kind form (M1 Part 13 step 23b; P13-Q3 A, Q4 A):
	 * kind = '' (plain) or a kind's name; use_levels = 1 to take the kind's
	 * level names too. The service checks everything.
	 */
	function project_kind(Request $request, Deps $deps): Response
		{
		$id = projects_id($request);

		try
			{
			$changed = $deps->projects()->setKind($id, (string) $request->post('kind', ''), $request->post('use_levels') === '1');
			}
		catch (ProjectRefused $e)
			{
			$p = $deps->projects()->show($id);

			return project_setup_page($deps, $p,
				array_map(static fn (array $l): array => ['name' => $l['name'], 'plural' => $l['plural']], $p['levels']),
				array_map(static fn (array $s): array => ['id' => (string) $s['id'], 'label' => $s['label'], 'tone' => $s['tone']], $p['statuses']),
				$e->getMessage(), $e->fields, (string) $request->post('kind', ''));
			}

		return Response::redirect('/projects/' . $id . '?done=' . ($changed ? 'kind' : 'same'));
		}
	}

if (!function_exists('project_setup'))
	{
	function project_setup(Request $request, Deps $deps): Response
		{
		// M1 Part 13 step 23b: the page's second form, its kind, posts here too.
		if ($request->post('part') === 'kind')
			{
			return project_kind($request, $deps);
			}

		$id     = projects_id($request);
		$levels = projects_rows($request->postArray('levels'), ['name', 'plural']);
		$labels = projects_rows($request->postArray('statuses'), ['id', 'label', 'tone']);

		try
			{
			$deps->projects()->setSetup($id, ['levels' => $levels, 'statuses' => $labels]);
			}
		catch (ProjectRefused $e)
			{
			return project_setup_page($deps, $deps->projects()->show($id), $levels, $labels, $e->getMessage(), $e->fields);
			}

		return Response::redirect('/projects/' . $id . '?done=setup');
		}
	}

if (!function_exists('project_setup_page'))
	{
	/**
	 * $chosen: the kind the kind form sent, shown again after a refusal
	 * (M1 Part 13 step 23b); null shows the project's own.
	 *
	 * @param array<string,mixed>                    $p from show()
	 * @param list<array<string,string>>             $levels
	 * @param list<array<string,string>>             $labels
	 * @param array<string,string>                   $fields
	 */
	function project_setup_page(Deps $deps, array $p, array $levels, array $labels, ?string $error, array $fields, ?string $chosen = null): Response
		{
		// M1 Part 13 step 23b (P13-Q3 A, Q4 A, Q6 A): the kinds on here plus
		// "Plain"; a kind of a module that is off is named and kept, never
		// offered. Shown only while there is a kind to choose or one to name.
		$kinds = $deps->projects()->kinds();
		$info  = $p['kindInfo'];
		$kind  = [
			'show'    => $kinds !== [] || $info !== null,
			'current' => $info,
			'chosen'  => $chosen ?? (string) ($p['kind'] ?? ''),
			'options' => array_values($kinds),
			];

		return projects_render($deps, 'projects/setup', [
			'kindForm'   => $kind,
			'head'       => projects_head_from($p),
			'tab'        => 'setup',
			'error'      => $error,
			'fields'     => $fields,
			'levelRows'  => projects_pad($levels, 4, ['name' => '', 'plural' => '']),
			'statusRows' => projects_pad($labels, min(12, max(count($labels) + 3, 6)), ['id' => '', 'label' => '', 'tone' => 'good']),
			'tones'      => Presets::TONE_LABELS,
			'current'    => $p['status']['label'] ?? null,
			]);
		}
	}

// ========================================== complete, archive, the bin
//
// Each action is two thin route functions over one confirm page and one
// POST handler: the router names a function, not a function and an
// argument.

if (!function_exists('project_complete_form'))
	{
	function project_complete_form(Request $request, Deps $deps): Response
		{
		return project_confirm_page($request, $deps, 'complete', null);
		}
	}

if (!function_exists('project_reopen_form'))
	{
	function project_reopen_form(Request $request, Deps $deps): Response
		{
		return project_confirm_page($request, $deps, 'reopen', null);
		}
	}

if (!function_exists('project_archive_form'))
	{
	function project_archive_form(Request $request, Deps $deps): Response
		{
		return project_confirm_page($request, $deps, 'archive', null);
		}
	}

if (!function_exists('project_unarchive_form'))
	{
	function project_unarchive_form(Request $request, Deps $deps): Response
		{
		return project_confirm_page($request, $deps, 'unarchive', null);
		}
	}

if (!function_exists('project_delete_form'))
	{
	function project_delete_form(Request $request, Deps $deps): Response
		{
		return project_confirm_page($request, $deps, 'delete', null);
		}
	}

if (!function_exists('project_complete'))
	{
	function project_complete(Request $request, Deps $deps): Response
		{
		return project_state_change($request, $deps, 'complete');
		}
	}

if (!function_exists('project_reopen'))
	{
	function project_reopen(Request $request, Deps $deps): Response
		{
		return project_state_change($request, $deps, 'reopen');
		}
	}

if (!function_exists('project_archive'))
	{
	function project_archive(Request $request, Deps $deps): Response
		{
		return project_state_change($request, $deps, 'archive');
		}
	}

if (!function_exists('project_unarchive'))
	{
	function project_unarchive(Request $request, Deps $deps): Response
		{
		return project_state_change($request, $deps, 'unarchive');
		}
	}

if (!function_exists('project_delete'))
	{
	function project_delete(Request $request, Deps $deps): Response
		{
		return project_state_change($request, $deps, 'delete');
		}
	}

if (!function_exists('project_state_change'))
	{
	function project_state_change(Request $request, Deps $deps, string $action): Response
		{
		$id       = projects_id($request);
		$projects = $deps->projects();

		try
			{
			match ($action)
				{
				'complete'  => $projects->complete($id),
				'reopen'    => $projects->reopen($id),
				'archive'   => $projects->archive($id),
				'unarchive' => $projects->unarchive($id),
				'delete'    => $projects->delete($id),
				};
			}
		catch (ProjectRefused $e)
			{
			return project_confirm_page($request, $deps, $action, $e->getMessage());
			}

		if ($action === 'delete')
			{
			return Response::redirect('/projects/bin?done=deleted');
			}

		$done = ['complete' => 'completed', 'reopen' => 'reopened', 'archive' => 'archived', 'unarchive' => 'unarchived'][$action];

		return Response::redirect('/projects/' . $id . '?done=' . $done);
		}
	}

if (!function_exists('project_confirm_page'))
	{
	/**
	 * "This will affect:" and the one button (Q5 A). The list comes from the
	 * service, which checks the permission the action needs (404 for a
	 * project the person may not see).
	 */
	function project_confirm_page(Request $request, Deps $deps, string $action, ?string $error): Response
		{
		$id       = projects_id($request);
		$projects = $deps->projects();
		$affected = $projects->affected($id, $action);
		$head     = $projects->head($id);
		$word     = bfm_label('project', false, true);

		$text = match ($action)
			{
			'complete'  => ['Mark done', 'These will be marked done. Reopening this ' . $word . ' later reopens exactly these; one marked done earlier on its own stays done.', 'Mark done'],
			'reopen'    => ['Reopen', 'These were marked done together and will be reopened together.', 'Reopen'],
			'archive'   => ['Archive', 'These will be archived: still visible, but nothing in them can be changed until this ' . $word . ' is unarchived.', 'Archive'],
			'unarchive' => ['Unarchive', 'These come back into use. One archived on its own earlier stays archived.', 'Unarchive'],
			'delete'    => ['Delete', 'These go to the bin. They can be restored together for ' . $projects->binDays() . ' days; after that they are removed for good.', 'Move to the bin'],
			default     => throw new NotFound(),
			};

		// C2 P-1 A: a project's items follow its Complete click; the page
		// says how many each action reaches.
		$n         = $projects->affectedItems($id, $action);
		$items     = $n . ' ' . bfm_label('item', $n !== 1, true);
		$itemWords = $n === 0 ? null : match ($action)
			{
			'complete'  => $items . ' still open in them will be marked done with them.',
			'reopen'    => $items . ' marked done by that click will be reopened with them.',
			'archive'   => $items . ' in them will be kept as they are, readable but not changeable.',
			'unarchive' => $items . ' in them come back into use with them.',
			'delete'    => $items . ' in them go to the bin with them, and come back with them.',
			default     => null,
			};

		return projects_render($deps, 'projects/confirm', [
			'head'      => $head,
			'tab'       => 'overview',
			'action'    => $action,
			'title'     => $text[0],
			'about'     => $text[1],
			'button'    => $text[2],
			'danger'    => $action === 'delete',
			'affected'  => $affected,
			'itemWords' => $itemWords,
			'error'     => $error,
			]);
		}
	}

if (!function_exists('project_restore'))
	{
	function project_restore(Request $request, Deps $deps): Response
		{
		$id       = projects_id($request);
		$projects = $deps->projects();

		try
			{
			$projects->restore($id);
			}
		catch (ProjectRefused $e)
			{
			$bin = $projects->binnedView($id);

			return $bin === null
				? projects_bin_page($request, $deps, $e->getMessage())
				: projects_binned_page($request, $deps, $bin, $e->getMessage());
			}

		return Response::redirect('/projects/' . $id . '?done=restored');
		}
	}

if (!function_exists('project_purge_form'))
	{
	function project_purge_form(Request $request, Deps $deps): Response
		{
		return project_purge_page($request, $deps, null, []);
		}
	}

if (!function_exists('project_purge'))
	{
	function project_purge(Request $request, Deps $deps): Response
		{
		$id = projects_id($request);

		try
			{
			$deps->projects()->purgeNow($id, (string) $request->post('confirm_name', ''));
			}
		catch (ProjectRefused $e)
			{
			return project_purge_page($request, $deps, $e->getMessage(), $e->fields);
			}

		return Response::redirect('/projects/bin?done=purged');
		}
	}

if (!function_exists('project_purge_page'))
	{
	/**
	 * Delete for good (P-2 A): settings.manage only, on a project binned
	 * itself; the name must be typed.
	 *
	 * @param array<string,string> $fields
	 */
	function project_purge_page(Request $request, Deps $deps, ?string $error, array $fields): Response
		{
		$id  = projects_id($request);
		$bin = $deps->projects()->binnedView($id);

		// 404 first: a project not in the bin, or one the person may not
		// even restore, answers as if it did not exist.
		if ($bin === null)
			{
			throw new NotFound();
			}

		$deps->permissions()->require('settings.manage');

		if (!$bin['canPurge'])
			{
			return projects_binned_page($request, $deps, $bin, 'Only the ' . bfm_label('project', false, true) . ' that went to the bin itself can be deleted for good.');
			}

		return projects_render($deps, 'projects/purge', [
			'bin'    => $bin,
			'error'  => $error,
			'fields' => $fields,
			]);
		}
	}

// ================================================================== move

if (!function_exists('project_move_form'))
	{
	function project_move_form(Request $request, Deps $deps): Response
		{
		return project_move_page($request, $deps, null);
		}
	}

if (!function_exists('project_move_page'))
	{
	function project_move_page(Request $request, Deps $deps, ?string $error): Response
		{
		$id       = projects_id($request);
		$projects = $deps->projects();
		$targets  = $projects->moveTargets($id);

		return projects_render($deps, 'projects/move', [
			'head'     => $projects->head($id),
			'tab'      => 'overview',
			'targets'  => $targets,
			'anywhere' => array_filter($targets, static fn (array $t): bool => !$t['current']) !== [],
			'error'    => $error,
			]);
		}
	}

if (!function_exists('project_move_review'))
	{
	function project_move_review(Request $request, Deps $deps): Response
		{
		$id     = projects_id($request);
		$target = projects_move_target($request);

		if ($target === false)
			{
			return project_move_page($request, $deps, 'Choose where to move it.');
			}

		try
			{
			$review = $deps->projects()->moveReview($id, $target);
			}
		catch (ProjectRefused $e)
			{
			return project_move_page($request, $deps, $e->getMessage());
			}

		return project_move_review_page($deps, $id, $target, $review, null);
		}
	}

if (!function_exists('project_move'))
	{
	function project_move(Request $request, Deps $deps): Response
		{
		$id          = projects_id($request);
		$target      = projects_move_target($request);
		$fingerprint = (string) $request->post('fingerprint', '');

		if ($target === false || preg_match('/\A[0-9a-f]{64}\z/', $fingerprint) !== 1)
			{
			return project_move_page($request, $deps, 'Choose where to move it, then check the review.');
			}

		$projects = $deps->projects();

		try
			{
			$projects->move($id, $target, $fingerprint);
			}
		catch (ProjectRefused $e)
			{
			try
				{
				// Show the review as it stands now, with the reason.
				return project_move_review_page($deps, $id, $target, $projects->moveReview($id, $target), $e->getMessage());
				}
			catch (ProjectRefused $again)
				{
				return project_move_page($request, $deps, $again->getMessage());
				}
			}

		return Response::redirect('/projects/' . $id . '?done=moved');
		}
	}

if (!function_exists('project_move_review_page'))
	{
	/**
	 * @param array{gains:list<array{person:string, projects:list<string>}>, losses:list<array{person:string, projects:list<string>}>, roles:list<array{person:string, from:?string, to:?string}>, fingerprint:string, from:string, to:string} $review
	 */
	function project_move_review_page(Deps $deps, int $id, ?int $target, array $review, ?string $error): Response
		{
		return projects_render($deps, 'projects/move-review', [
			'head'   => $deps->projects()->head($id),
			'tab'    => 'overview',
			'review' => $review,
			'target' => $target === null ? 'top' : (string) $target,
			'error'  => $error,
			]);
		}
	}

// ================================================================== copy

if (!function_exists('project_copy_form'))
	{
	function project_copy_form(Request $request, Deps $deps): Response
		{
		$id      = projects_id($request);
		$options = $deps->projects()->copyOptions($id);
		$current = array_values(array_filter($options['targets'], static fn (array $t): bool => $t['current']));
		$first   = $current[0] ?? $options['targets'][0] ?? null;

		return project_copy_page($deps, $id, $options, [
			'name'        => mb_substr($options['name'] . ' (copy)', 0, 150, 'UTF-8'),
			'parent'      => $first === null ? '' : ($first['id'] === null ? 'top' : (string) $first['id']),
			'subprojects' => true,
			'items'       => true,
			// C4 (Q5 B): on by default.
			'files'       => true,
			'members'     => false,
			'dates'       => 'shift',
			'new_start'   => '',
			], null, []);
		}
	}

if (!function_exists('project_copy'))
	{
	function project_copy(Request $request, Deps $deps): Response
		{
		$id     = projects_id($request);
		$values = [
			'name'        => (string) $request->post('name', ''),
			'parent'      => (string) $request->post('parent', ''),
			'subprojects' => $request->post('subprojects') === '1',
			'items'       => $request->post('items') === '1',
			'files'       => $request->post('files') === '1',
			'members'     => $request->post('members') === '1',
			'dates'       => (string) $request->post('dates', 'shift'),
			'new_start'   => (string) $request->post('new_start', ''),
			];
		$target   = projects_move_target($request);
		$projects = $deps->projects();

		if ($target === false)
			{
			return project_copy_page($deps, $id, $projects->copyOptions($id), $values, 'Choose where the copy goes.', ['parent' => 'Choose where the copy goes.']);
			}

		try
			{
			$new = $projects->copy($id, $target, $values);
			}
		catch (ProjectRefused $e)
			{
			return project_copy_page($deps, $id, $projects->copyOptions($id), $values, $e->getMessage(), $e->fields);
			}

		return Response::redirect('/projects/' . $new . '?done=copied');
		}
	}

if (!function_exists('project_copy_page'))
	{
	/**
	 * The Copy page (C2 plan section 11).
	 *
	 * @param array<string,mixed>  $options ProjectService::copyOptions()
	 * @param array<string,mixed>  $values  what is chosen or typed
	 * @param array<string,string> $fields  field => message
	 */
	function project_copy_page(Deps $deps, int $id, array $options, array $values, ?string $error, array $fields): Response
		{
		$anchor = $options['anchor'];
		$day    = $anchor === null ? false : \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $anchor, new \DateTimeZone('UTC'));

		return projects_render($deps, 'projects/copy', [
			'head'       => $deps->projects()->head($id),
			'tab'        => 'overview',
			'o'          => $options,
			'values'     => $values,
			'error'      => $error,
			'fields'     => $fields,
			'anchorText' => $day === false ? null : $day->format('l, M j, Y'),
			]);
		}
	}

// =============================================================== members

if (!function_exists('project_members'))
	{
	function project_members(Request $request, Deps $deps): Response
		{
		return project_members_page($request, $deps, projects_id($request), null);
		}
	}

if (!function_exists('project_members_page'))
	{
	function project_members_page(Request $request, Deps $deps, int $id, ?string $error): Response
		{
		// 404 for a project the person may not see (an administrator who may
		// join sees the join view at /projects/{id} instead).
		$head    = $deps->projects()->head($id);
		$members = $deps->members();
		$perm    = $deps->permissions();

		$deps->actingFor()->noteProject($id);

		$canView   = $head['can']['members.view'];
		$canManage = $head['can']['members.manage'];
		$project   = $members->summary($id);

		// Finding 20: "Removed." and where they stay, from the database.
		$kept = null;

		if ($error === null && $request->query('done') === 'removed-kept' && $canManage)
			{
			$k = $members->keptBelow($id, max(0, (int) $request->query('user', '0')));

			if ($k['names'] !== [] || $k['others'] > 0)
				{
				$where = $k['names'] === [] ? '' : ': ' . implode(', ', $k['names']);
				$more  = $k['others'] > 0 ? ($k['names'] === [] ? ' ' : ', and ') . $k['others'] . ' more you cannot open' : '';
				$kept  = 'Removed. They stay in the ' . bfm_label('project', true, true) . ' inside it where they were added directly'
					. $where . $more . '. Remove them there too if they should leave those.';
				}
			}

		return projects_render($deps, 'projects/members', [
			'head'        => $head,
			'tab'         => 'members',
			'notice'      => $error === null ? ($kept ?? projects_notice($request, [
				'added'      => 'Added.',
				'back'       => 'Added back.',
				'role'       => 'Role changed.',
				'removed'    => 'Removed.',
				'removed-kept' => 'Removed.',
				'restored'   => 'They take their place from the ' . bfm_label('project', false, true) . ' above again.',
				'lifted'     => 'Their Limit is lifted on this ' . bfm_label('project', false, true) . ' and the ' . bfm_label('project', true, true) . ' inside it.',
				'unlifted'   => 'Their Limit applies again.',
				'visibility' => 'Visibility changed.',
				'same'       => 'Nothing had changed.',
				])) : null,
			'error'       => $error,
			'project'     => $project,
			'canView'     => $canView,
			'canManage'   => $canManage,
			'canEdit'     => $head['can']['project.edit'],
			'canLift'     => $perm->can('roles.manage'),
			'list'        => $canView ? $members->members($id) : [],
			'left'        => $canView ? $members->left($id) : [],
			'notices'     => $canView ? projects_notice_times($deps, $members->notices($id)) : [],
			'candidates'  => $canManage ? $members->candidates($id) : [],
			'roles'       => $members->projectRoles(),
			]);
		}
	}

if (!function_exists('project_member_change'))
	{
	/**
	 * Runs one members-page change: 404 first for a project the person may
	 * not see; a refusal shows the page with the reason; success redirects.
	 *
	 * @param callable(): mixed $work returns false for "nothing changed"
	 */
	function project_member_change(Request $request, Deps $deps, callable $work, string $done): Response
		{
		$id = projects_id($request);
		$deps->permissions()->requireProject('project.view', $id);

		try
			{
			$result = $work();
			}
		catch (RoleRefused $e)
			{
			return project_members_page($request, $deps, $id, $e->getMessage());
			}

		// A $work may name its own done code (remove's 'removed-kept&user=N').
		$code = $result === false ? 'same' : (is_string($result) ? $result : $done);

		return Response::redirect('/projects/' . $id . '/members?done=' . $code);
		}
	}

if (!function_exists('project_member_add'))
	{
	function project_member_add(Request $request, Deps $deps): Response
		{
		return project_member_change($request, $deps, static fn () => $deps->members()->add(
			projects_id($request),
			(int) $request->postInt('user', 0),
			(int) $request->postInt('role', 0),
		), 'added');
		}
	}

if (!function_exists('project_member_add_login'))
	{
	function project_member_add_login(Request $request, Deps $deps): Response
		{
		return project_member_change($request, $deps, static fn () => $deps->members()->addByLogin(
			projects_id($request),
			(string) $request->post('login_name', ''),
			(int) $request->postInt('role', 0),
		), 'added');
		}
	}

if (!function_exists('project_member_role'))
	{
	function project_member_role(Request $request, Deps $deps): Response
		{
		return project_member_change($request, $deps, static fn () => $deps->members()->setRole(
			projects_id($request),
			(int) $request->route('user', '0'),
			(int) $request->postInt('role', 0),
		), 'role');
		}
	}

if (!function_exists('project_member_remove'))
	{
	function project_member_remove(Request $request, Deps $deps): Response
		{
		// Finding 20: when they stay in a {project} inside it (added there on
		// purpose), the page names those, read again from the database.
		$user = (int) $request->route('user', '0');

		return project_member_change($request, $deps, static fn () => $deps->members()->remove(
			projects_id($request),
			$user,
		) > 0 ? 'removed-kept&user=' . $user : 'removed', 'removed');
		}
	}

if (!function_exists('project_member_add_back'))
	{
	/** "Add back" on the members page's Left list (M2 P7-Q13 A). */
	function project_member_add_back(Request $request, Deps $deps): Response
		{
		return project_member_change($request, $deps, static fn () => $deps->members()->addBack(
			projects_id($request),
			(int) $request->route('user', '0'),
			(int) $request->postInt('role', 0),
		), 'back');
		}
	}

if (!function_exists('project_member_restore'))
	{
	function project_member_restore(Request $request, Deps $deps): Response
		{
		return project_member_change($request, $deps, static fn () => $deps->members()->restore(
			projects_id($request),
			(int) $request->route('user', '0'),
		), 'restored');
		}
	}

if (!function_exists('project_member_lift'))
	{
	function project_member_lift(Request $request, Deps $deps): Response
		{
		return project_member_change($request, $deps, static function () use ($request, $deps)
			{
			// Q7 C: lifted only with the warning read and ticked.
			if ($request->post('understood') !== '1')
				{
				throw new RoleRefused('Tick the box to say you have read the warning, then lift the Limit.');
				}

			$deps->members()->liftLimit(projects_id($request), (int) $request->route('user', '0'));

			return true;
			}, 'lifted');
		}
	}

if (!function_exists('project_member_restore_limit'))
	{
	function project_member_restore_limit(Request $request, Deps $deps): Response
		{
		return project_member_change($request, $deps, static fn () => $deps->members()->restoreLimit(
			projects_id($request),
			(int) $request->route('user', '0'),
		), 'unlifted');
		}
	}

if (!function_exists('project_visibility'))
	{
	function project_visibility(Request $request, Deps $deps): Response
		{
		return project_member_change($request, $deps, static fn () => $deps->members()->setVisibility(
			projects_id($request),
			(string) $request->post('visibility', ''),
		), 'visibility');
		}
	}

if (!function_exists('project_join'))
	{
	/**
	 * An administrator joins (B3 Q4 B). 404 unless the person may join any
	 * project and it is not in the bin, so trying addresses tells nothing.
	 */
	function project_join(Request $request, Deps $deps): Response
		{
		$id = projects_id($request);

		if ($deps->projects()->joinView($id) === null)
			{
			throw new NotFound();
			}

		try
			{
			$deps->members()->join($id, (int) $request->postInt('role', 0));
			}
		catch (RoleRefused $e)
			{
			return project_show_page($request, $deps, $id, $e->getMessage());
			}

		return Response::redirect('/projects/' . $id . '?done=joined');
		}
	}

// ================================================================ shared

if (!function_exists('projects_render'))
	{
	/** @param array<string,mixed> $data */
	function projects_render(Deps $deps, string $template, array $data): Response
		{
		return Response::html($deps->view()->render($template, $data + [
			]));
		}
	}

if (!function_exists('projects_notice'))
	{
	/**
	 * The message for ?done=<code>, or null. Only codes in $messages count.
	 *
	 * @param array<string,string> $messages
	 */
	function projects_notice(Request $request, array $messages): ?string
		{
		$code = $request->query('done');

		return ($code !== null && isset($messages[$code])) ? $messages[$code] : null;
		}
	}

if (!function_exists('projects_id'))
	{
	function projects_id(Request $request): int
		{
		return (int) $request->route('id', '0');
		}
	}

if (!function_exists('projects_int'))
	{
	/** A positive whole number from a form field, or a 400. */
	function projects_int(string $raw): int
		{
		if (preg_match('/\A[1-9]\d{0,17}\z/', $raw) !== 1)
			{
			throw new BadRequest('That is not a project.'); // word: a forged post's reason
			}

		return (int) $raw;
		}
	}

if (!function_exists('projects_parent_query'))
	{
	function projects_parent_query(Request $request): ?int
		{
		$raw = (string) $request->query('parent', '');

		return $raw === '' ? null : projects_int($raw);
		}
	}

if (!function_exists('projects_move_target'))
	{
	/** The chosen place: null for the top level, an id, or false when none was chosen. */
	function projects_move_target(Request $request): int|null|false
		{
		$raw = (string) $request->post('parent', '');

		if ($raw === 'top')
			{
			return null;
			}

		return preg_match('/\A[1-9]\d{0,17}\z/', $raw) === 1 ? (int) $raw : false;
		}
	}

if (!function_exists('projects_rows'))
	{
	/**
	 * Rows from a form list (levels[0][name], statuses[2][tone]): only the
	 * named keys, only text. Anything else (a nested list) is dropped, so
	 * the service never sees a non-string.
	 *
	 * @param array<array-key,mixed> $posted
	 * @param list<string>           $keys
	 * @return list<array<string,string>>
	 */
	function projects_rows(array $posted, array $keys): array
		{
		$out = [];

		foreach ($posted as $row)
			{
			if (!is_array($row))
				{
				continue;
				}

			$clean = [];

			foreach ($keys as $k)
				{
				$clean[$k] = isset($row[$k]) && is_string($row[$k]) ? $row[$k] : '';
				}

			$out[] = $clean;

			if (count($out) >= 20)
				{
				break;
				}
			}

		return $out;
		}
	}

if (!function_exists('projects_form_input'))
	{
	/**
	 * The create or edit form's fields, as the service takes them.
	 *
	 * @return array<string,mixed>
	 */
	function projects_form_input(Request $request, bool $creating): array
		{
		$input = [];

		foreach (['name', 'description', 'start_on', 'due_on', 'priority', 'color'] as $k)
			{
			$input[$k] = (string) $request->post($k, '');
			}

		if ($creating)
			{
			$input['visibility']    = (string) $request->post('visibility', 'members');
			$input['level_preset']  = (string) $request->post('level_preset', '');
			$input['status_preset'] = (string) $request->post('status_preset', '');
			$input['tag_preset']    = (string) $request->post('tag_preset', '');
			$input['levels']        = projects_rows($request->postArray('levels'), ['name', 'plural']);
			$input['statuses']      = projects_rows($request->postArray('statuses'), ['label', 'tone']);

			// M1 Part 13 step 23b: sent only by a form made for a kind (or
			// for a plain one); without it a sub-project takes its parent's.
			if ($request->post('kind') !== null)
				{
				$input['kind'] = (string) $request->post('kind');
				}
			}

		return $input;
		}
	}

if (!function_exists('projects_blank_values'))
	{
	/** @return array<string,mixed> */
	function projects_blank_values(?int $parentId): array
		{
		return [
			'name'          => '',
			'description'   => '',
			'start_on'      => '',
			'due_on'        => '',
			'priority'      => '2',
			'color'         => '',
			'visibility'    => 'members',
			// A sub-project starts from its parent's own names (''); a
			// top-level one from the default sets.
			'level_preset'  => $parentId === null ? Presets::DEFAULT_LEVELS : '',
			'status_preset' => $parentId === null ? Presets::DEFAULT_STATUSES : '',
			// C5 (P-2 A): a sub-project starts with a copy of its parent's tag
			// list (''); a top-level one with none unless a set is chosen.
			'tag_preset'    => $parentId === null ? Presets::NO_TAGS : '',
			'levels'        => [],
			'statuses'      => [],
			];
		}
	}

if (!function_exists('projects_preset_data'))
	{
	/**
	 * The preset pickers, and the sets preset-fill.js copies into the boxes
	 * (key => rows). A sub-project's form adds '' = "Same as <parent>".
	 * $kind (M1 Part 13 step 23b): a kind the project is made as, other than
	 * its parent's; its own level names come first, as 'kind:<name>'.
	 *
	 * @param array{levels:list<array{name:string, plural:string}>, statuses:list<array{id:?int, label:string, tone:string}>} $setup
	 * @param array{name:string, label:string, levels:list<array{name:string, plural:string}>}|null $kind
	 * @return array<string,mixed>
	 */
	function projects_preset_data(?string $parentName, array $setup, ?array $kind = null): array
		{
		$levelOptions  = [];
		$statusOptions = [];
		$levelData     = [];
		$statusData    = [];

		if ($kind !== null)
			{
			$key             = \Bfm\Core\Projects\ProjectService::KIND_LEVELS . $kind['name'];
			$levelOptions[]  = ['key' => $key, 'name' => $kind['label'] . '\'s own (' . implode(', ', array_column($kind['levels'], 'name')) . ')'];
			$levelData[$key] = $kind['levels'];
			}

		if ($parentName !== null)
			{
			$levelOptions[]  = ['key' => '', 'name' => 'Same as "' . $parentName . '"'];
			$statusOptions[] = ['key' => '', 'name' => 'Same as "' . $parentName . '"'];
			$levelData['']   = $setup['levels'];
			$statusData['']  = array_map(static fn (array $s): array => ['label' => $s['label'], 'tone' => $s['tone']], $setup['statuses']);
			}

		foreach (Presets::levelSets() as $key => [$name])
			{
			$levelOptions[]  = ['key' => $key, 'name' => $name];
			$levelData[$key] = Presets::levels($key);
			}

		foreach (Presets::statusSets() as $key => [$name])
			{
			$statusOptions[]  = ['key' => $key, 'name' => $name];
			$statusData[$key] = Presets::statuses($key);
			}

		return [
			'levelOptions'  => $levelOptions,
			'statusOptions' => $statusOptions,
			'levelData'     => $levelData,
			'statusData'    => $statusData,
			];
		}
	}

if (!function_exists('projects_tag_options'))
	{
	/**
	 * "Start tags from" on the new-project form (C5 Q2 C, P-2 A): for a
	 * sub-project first "Same as <parent>" with the parent's tags named
	 * (only when the person may see them; otherwise the choice is left out
	 * and its list starts empty), then None, then each ready-made set with
	 * its tags named, so the choice reads without script.
	 *
	 * @param array{id:int, name:string}|null $parent
	 * @return list<array{key:string, name:string}>
	 */
	function projects_tag_options(Deps $deps, ?array $parent): array
		{
		$out   = [];
		$named = static function (string $name, array $tags): string
			{
			if ($tags === [])
				{
				return $name . ' (no tags)';
				}

			$shown = array_slice($tags, 0, 8);

			return $name . ': ' . implode(', ', $shown) . (count($tags) > 8 ? ', and ' . (count($tags) - 8) . ' more' : '');
			};

		if ($parent !== null && $deps->tags()->abilities((int) $parent['id'])['view'])
			{
			$out[] = ['key' => '', 'name' => $named('Same as "' . $parent['name'] . '"', array_column($deps->tags()->list((int) $parent['id']), 'name'))];
			}

		$out[] = ['key' => Presets::NO_TAGS, 'name' => 'None'];

		foreach (Presets::tagSets() as $key => [$name, $tags])
			{
			$out[] = ['key' => (string) $key, 'name' => $named($name, array_column($tags, 0))];
			}

		return $out;
		}
	}

if (!function_exists('projects_pad'))
	{
	/**
	 * $rows padded with $blank up to $count (never cut).
	 *
	 * @param list<array<string,mixed>> $rows
	 * @param array<string,string>      $blank
	 * @return list<array<string,mixed>>
	 */
	function projects_pad(array $rows, int $count, array $blank): array
		{
		$rows = array_values(array_map(static fn (array $r): array => $r + $blank, $rows));

		while (count($rows) < $count)
			{
			$rows[] = $blank;
			}

		return $rows;
		}
	}

if (!function_exists('projects_archived_words'))
	{
	/**
	 * Why a form is not offered while archived (rule 9).
	 *
	 * @param array<string,mixed> $p from show()
	 */
	function projects_archived_words(array $p): string
		{
		return $p['archivedIn'] === $p['id']
			? 'This ' . bfm_label('project', false, true) . ' is archived. Unarchive it to change it.'
			: 'This ' . bfm_label('project', false, true) . ' is archived with "' . $p['archivedInName'] . '". Unarchive that to change it.';
		}
	}

if (!function_exists('projects_head_from'))
	{
	/**
	 * The page header's facts from show()'s answer.
	 *
	 * @param array<string,mixed> $p
	 * kind only while its module is on here (M1 Part 13 step 23b, P13-Q6 A),
	 * as ProjectService::head() gives it; tabs, the module pages drawn as tabs
	 * (step 23c), as show() worked them out.
	 *
	 * @return array{id:int, name:string, path:string, color:?string, archived:bool, kind:?string, kindLabel:?string, can:array<string,bool>, tabs:list<array{label:string, href:string, key:string}>}
	 */
	function projects_head_from(array $p): array
		{
		$on = ($p['kindInfo']['on'] ?? false) === true;

		// M1 Part 14 step 24b: as ProjectService::head(), the page's project.
		\Bfm\Core\Words\Words::active()?->setPage((int) $p['id'], $on ? $p['kind'] : null);

		return [
			'id'        => $p['id'],
			'name'      => $p['name'],
			'path'      => $p['path'],
			'color'     => $p['color'],
			'archived'  => $p['archivedIn'] !== null,
			'kind'      => $on ? $p['kind'] : null,
			'kindLabel' => $on ? $p['kindInfo']['label'] : null,
			'can'       => $p['can'],
			'tabs'      => (array) ($p['tabs'] ?? []),
			];
		}
	}

if (!function_exists('projects_row'))
	{
	/**
	 * A tree row for a template: what tree() gives, plus words, and the
	 * done / total count of its items (C2 Q11 B) when $counts has one.
	 *
	 * @param array<string,mixed> $r
	 * @param array<int, array{done:int, total:int}> $counts
	 * @return array<string,mixed>
	 */
	function projects_row(array $r, array $counts = []): array
		{
		$c = $counts[$r['id']] ?? null;

		return $r + [
			'dueText'      => projects_day($r['dueOn']),
			'priorityText' => projects_priority((int) $r['priority']),
			'countText'    => $c === null ? null : $c['done'] . ' of ' . $c['total'] . ' done',
			];
		}
	}

if (!function_exists('projects_priority'))
	{
	function projects_priority(int $p): string
		{
		return [1 => 'High', 2 => 'Normal', 3 => 'Low'][$p] ?? 'Normal';
		}
	}

if (!function_exists('projects_day'))
	{
	/** "Oct 3, 2026" from a stored date. A due date is a day, not a moment: no time zone. */
	function projects_day(?string $ymd): ?string
		{
		if ($ymd === null || $ymd === '')
			{
			return null;
			}

		$d = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd, new \DateTimeZone('UTC'));

		return $d === false ? $ymd : $d->format('M j, Y');
		}
	}

if (!function_exists('projects_notice_times'))
	{
	/**
	 * @param list<array{what:string, who:string, for:?string, at:string}> $notices
	 * @return list<array{what:string, who:string, for:?string, at:string, atText:string}>
	 */
	function projects_notice_times(Deps $deps, array $notices): array
		{
		return array_map(static fn (array $n): array => $n + ['atText' => (string) projects_when($deps, $n['at'])], $notices);
		}
	}

if (!function_exists('projects_when'))
	{
	/** A stored UTC time in the person's time zone, as the account pages show times. */
	function projects_when(Deps $deps, ?string $utc): ?string
		{
		if ($utc === null || $utc === '')
			{
			return null;
			}

		$t = strtotime($utc . ' UTC');

		return $t === false ? $utc : $deps->account()->formatTime($t);
		}
	}
