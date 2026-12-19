<?php
declare(strict_types=1);

/**
 * B3 Part 2 pages (B3-BUILDPLAN.md sections 9-11). All inside RequireLogin.
 *
 *   GET  /admin                                     -> roles or access       admin_index
 *
 * Role editor (section 9), roles.manage throughout:
 *   GET  /admin/roles                               three lists              admin_roles
 *   GET  /admin/roles/new?scope=site|project|limit  empty form               admin_role_new
 *   POST /admin/roles/new                           create                   admin_role_create
 *   GET  /admin/roles/{id}                          form                     admin_role_edit
 *   POST /admin/roles/{id}                          step=review: what would  admin_role_update
 *                                                   change; step=save: save;
 *                                                   step=edit: back to form
 *   GET  /admin/roles/{id}/delete                   holders, where they move admin_role_delete_form
 *   POST /admin/roles/{id}/delete                   delete (P-5)             admin_role_delete
 *   GET  /admin/roles/suggested/{module}            what a module's          admin_roles_suggested
 *                                                   suggested roles would
 *                                                   add (M1 Part 13 step 23e)
 *   POST /admin/roles/suggested/{module}            add them all, as         admin_roles_suggested_add
 *                                                   reviewed (plan=<hash>)
 *        Both: the Modules page's check first (Owners of the first account;
 *        the module on here and Ready; else 404), then roles.manage.
 *
 * "What can this person do, and why" (section 10):
 *   GET  /admin/access?user=&project=               answers + steps          admin_access
 *        (M1 Part 13 step 23d: and the Modules section, owner-only tables
 *        by OwnerRule for that person, and "Not shown" lines)
 *   POST /admin/access/site-roles                   roles.manage             admin_access_site_roles
 *   POST /admin/access/limit                        roles.manage             admin_access_limit
 *
 * Projects list for administrators (B3 section 11; C1 moved the members
 * page to /projects/{id}/members, core/pages/projects.php):
 *   GET  /admin/projects                            every project you may    admin_projects
 *                                                   see, or join
 *
 * Site settings: the General tab (C1 P-2 B; C8 Q19 A), settings.manage:
 *   GET  /admin/settings                            form                     admin_settings
 *   POST /admin/settings                            save                     admin_settings_save
 *        (C5 P-3 B: lowering "Keep the log for" first shows how many
 *        entries would go, and saves only when that is confirmed)
 *        C8: the site's name and time zone (accounts row, through
 *        Deps::accountSettings()), the bin and log settings, and "Set on
 *        the server". The Logins tab is core/pages/settings-logins.php.
 *
 * Every check is made by the service the page calls (Deps::roles(),
 * Deps::members(), Deps::access()), never here: a page that forgot to ask
 * still cannot change anything. What the pages ask Deps::permissions() is
 * only which controls to show.
 *
 * A refusal by the rules (RoleRefused) shows the page again with the
 * reason. A missing permission is a 403 from the service. After a change
 * each POST redirects (303) with ?done=<code>; the code picks one of a
 * fixed set of messages; nothing from the address is printed.
 */

use Bfm\Core\Deps;
use Bfm\Core\Http\NotFound;
use Bfm\Core\Http\Request;
use Bfm\Core\Http\Response;
use Bfm\Core\Modules\ModuleSuggestedRoles;
use Bfm\Core\Permissions\RoleRefused;
use Bfm\Core\Settings\SettingNeedsConfirm;
use Bfm\Core\Settings\SettingsRefused;

if (!function_exists('admin_index'))
	{
	function admin_index(Request $request, Deps $deps): Response
		{
		// C8: People first, for those who manage people.
		$p = $deps->permissions();

		return Response::redirect($p->can('users.manage') ? '/admin/people' : ($p->can('roles.manage') ? '/admin/roles' : '/admin/access'));
		}
	}

// ============================================================ role editor

if (!function_exists('admin_roles'))
	{
	function admin_roles(Request $request, Deps $deps): Response
		{
		$roles  = $deps->roles();
		$counts = $roles->holderCounts();
		$lists  = ['site' => [], 'project' => [], 'limit' => []];

		foreach ($roles->roles() as $r)
			{
			$unused = array_values(array_filter($r['permissions'], static fn (string $p): bool => !$roles->isRegistered($p)));
			// M1 Part 6 step 13: of those, the grants of a module switched
			// off for this account, counted apart from the ones nothing on
			// the site provides any more.
			$off    = array_values(array_filter($unused, static fn (string $p): bool => $roles->offModule($p) !== null));

			$lists[$r['scope']][] = [
				'id'          => $r['id'],
				'name'        => $r['name'],
				'description' => $r['description'],
				'holders'     => $counts[$r['id']] ?? 0,
				'count'       => count($r['permissions']) - count($unused),
				'orphans'     => count($unused) - count($off),
				'off'         => count($off),
				];
			}

		return admin_render($deps, 'admin/roles', [
			'tab'      => 'roles',
			'notice'   => admin_notice($request, [
				'created' => 'Created.',
				'saved'   => 'Saved.',
				'same'    => 'Nothing had changed, so nothing was saved.',
				'deleted' => 'Deleted.',
				'moved'   => 'Deleted. Its holders were moved first; each move is in the log.',
				]),
			'sections' => admin_scope_sections($lists),
			]);
		}
	}

if (!function_exists('admin_role_new'))
	{
	function admin_role_new(Request $request, Deps $deps): Response
		{
		$scope = (string) $request->query('scope', 'site');

		if (!in_array($scope, ['site', 'project', 'limit'], true))
			{
			throw new NotFound();
			}

		return admin_role_form($deps, [
			'id'          => null,
			'scope'       => $scope,
			'name'        => '',
			'description' => '',
			'permissions' => [],
			'offGrants'   => [],
			'orphans'     => [],
			], null);
		}
	}

if (!function_exists('admin_role_create'))
	{
	function admin_role_create(Request $request, Deps $deps): Response
		{
		$scope = (string) $request->post('scope', '');
		$name  = (string) $request->post('name', '');
		$descr = (string) $request->post('description', '');
		$perms = admin_posted_permissions($request);

		try
			{
			$deps->roles()->createRole($scope, $name, $descr, $perms);
			}
		catch (RoleRefused $e)
			{
			if (!in_array($scope, ['site', 'project', 'limit'], true))
				{
				throw new NotFound();
				}

			return admin_role_form($deps, [
				'id'          => null,
				'scope'       => $scope,
				'name'        => $name,
				'description' => $descr,
				'permissions' => $perms,
				'offGrants'   => [],
				'orphans'     => [],
				], $e->getMessage());
			}

		return Response::redirect('/admin/roles?done=created');
		}
	}

if (!function_exists('admin_role_edit'))
	{
	function admin_role_edit(Request $request, Deps $deps): Response
		{
		$role = admin_find_role($deps, (int) $request->route('id', '0'));

		return admin_role_form($deps, admin_role_values($deps, $role), null);
		}
	}

if (!function_exists('admin_role_update'))
	{
	function admin_role_update(Request $request, Deps $deps): Response
		{
		$role  = admin_find_role($deps, (int) $request->route('id', '0'));
		$name  = (string) $request->post('name', '');
		$descr = (string) $request->post('description', '');
		$perms = admin_posted_permissions($request);
		$step  = (string) $request->post('step', 'review');

		$typed = [
			'id'          => $role['id'],
			'scope'       => $role['scope'],
			'name'        => $name,
			'description' => $descr,
			'permissions' => $perms,
			'offGrants'   => admin_role_values($deps, $role)['offGrants'],
			'orphans'     => admin_role_values($deps, $role)['orphans'],
			];

		if ($step === 'edit')
			{
			return admin_role_form($deps, $typed, null);
			}

		try
			{
			if ($step === 'save')
				{
				$changed = $deps->roles()->updateRole($role['id'], $name, $descr, $perms);
				$any     = $changed['renamed'] || $changed['added'] !== [] || $changed['removed'] !== [];

				return Response::redirect('/admin/roles?done=' . ($any ? 'saved' : 'same'));
				}

			$plan = $deps->roles()->planUpdate($role['id'], $name, $descr, $perms);
			}
		catch (RoleRefused $e)
			{
			return admin_role_form($deps, $typed, $e->getMessage());
			}

		if (!$plan['changed'])
			{
			return admin_role_form($deps, $typed, null, 'Nothing has changed yet.');
			}

		$roles = $deps->roles();

		return admin_render($deps, 'admin/role-review', [
			'tab'         => 'roles',
			'role'        => $role,
			'scopeWord'   => admin_scope_word($role['scope']),
			'plan'        => $plan,
			'added'       => array_map(static fn (string $p): string => $roles->label($p), $plan['added']),
			'removed'     => array_map(static fn (string $p): string => $roles->label($p), $plan['removed']),
			'name'        => $name,
			'description' => $descr,
			'permissions' => $perms,
			]);
		}
	}

if (!function_exists('admin_role_delete_form'))
	{
	function admin_role_delete_form(Request $request, Deps $deps): Response
		{
		$role = admin_find_role($deps, (int) $request->route('id', '0'));

		return admin_role_delete_page($deps, $role, null);
		}
	}

if (!function_exists('admin_role_delete'))
	{
	function admin_role_delete(Request $request, Deps $deps): Response
		{
		$role   = admin_find_role($deps, (int) $request->route('id', '0'));
		$moveTo = $request->postInt('move_to');

		try
			{
			$moved = $deps->roles()->deleteRole($role['id'], $moveTo !== null && $moveTo > 0 ? $moveTo : null);
			}
		catch (RoleRefused $e)
			{
			return admin_role_delete_page($deps, $role, $e->getMessage());
			}

		return Response::redirect('/admin/roles?done=' . ($moved > 0 ? 'moved' : 'deleted'));
		}
	}

if (!function_exists('admin_role_delete_page'))
	{
	/**
	 * @param array{id:int, scope:string, key:?string, name:string, description:?string, position:int, permissions:list<string>} $role
	 */
	function admin_role_delete_page(Deps $deps, array $role, ?string $error): Response
		{
		$targets = [];

		foreach ($deps->roles()->roles() as $r)
			{
			if ($r['scope'] === $role['scope'] && $r['id'] !== $role['id'])
				{
				$targets[] = ['id' => $r['id'], 'name' => $r['name']];
				}
			}

		return admin_render($deps, 'admin/role-delete', [
			'tab'       => 'roles',
			'role'      => $role,
			'scopeWord' => admin_scope_word($role['scope']),
			'holders'   => $deps->roles()->holderList($role['id']),
			'targets'   => $targets,
			'error'     => $error,
			]);
		}
	}

if (!function_exists('admin_role_form'))
	{
	/**
	 * The new/edit form. $values: id (null for new), scope, name,
	 * description, permissions (ticked), orphans (held but no longer
	 * provided).
	 *
	 * @param array{id:?int, scope:string, name:string, description:string, permissions:list<string>, orphans:list<string>} $values
	 */
	function admin_role_form(Deps $deps, array $values, ?string $error, ?string $notice = null): Response
		{
		$groups = [];

		foreach ($deps->roles()->catalog($values['scope']) as $group => $perms)
			{
			// M1 Part 6 step 13: a module's group is headed by its name.
			$groups[] = ['title' => $deps->roles()->groupTitle($group) ?? admin_group_title($group), 'perms' => $perms];
			}

		return admin_render($deps, 'admin/role-form', [
			'tab'       => 'roles',
			'values'    => $values,
			'ticked'    => array_flip($values['permissions']),
			'groups'    => $groups,
			'scopeWord' => admin_scope_word($values['scope']),
			'isLimit'   => $values['scope'] === 'limit',
			'error'     => $error,
			'notice'    => $notice,
			]);
		}
	}

if (!function_exists('admin_role_values'))
	{
	/**
	 * @param array{id:int, scope:string, key:?string, name:string, description:?string, position:int, permissions:list<string>} $role
	 * offGrants: held permissions of a module switched off for this account,
	 * each "Label (Module)" (M1 Part 6 step 13); orphans: held permissions
	 * nothing on the site provides any more. Both are kept on save.
	 *
	 * @return array{id:int, scope:string, name:string, description:string, permissions:list<string>, offGrants:list<string>, orphans:list<string>}
	 */
	function admin_role_values(Deps $deps, array $role): array
		{
		$roles = $deps->roles();
		$off   = [];
		$gone  = [];

		foreach ($role['permissions'] as $p)
			{
			if ($roles->isRegistered($p))
				{
				continue;
				}

			$known = $roles->offModule($p);

			if ($known === null)
				{
				$gone[] = $p;
				}
			else
				{
				$off[] = $known['label'] . ' (' . $known['module'] . ')';
				}
			}

		return [
			'id'          => $role['id'],
			'scope'       => $role['scope'],
			'name'        => $role['name'],
			'description' => (string) $role['description'],
			'permissions' => array_values(array_filter($role['permissions'], static fn (string $p): bool => $roles->isRegistered($p))),
			'offGrants'   => $off,
			'orphans'     => $gone,
			];
		}
	}

if (!function_exists('admin_find_role'))
	{
	/**
	 * roles() checks roles.manage first, so a person without it gets a 403
	 * here, not a 404 that would confirm or deny an id.
	 *
	 * @return array{id:int, scope:string, key:?string, name:string, description:?string, position:int, permissions:list<string>}
	 */
	function admin_find_role(Deps $deps, int $id): array
		{
		$all = $deps->roles()->roles();

		if (!isset($all[$id]))
			{
			throw new NotFound();
			}

		return $all[$id];
		}
	}

if (!function_exists('admin_posted_permissions'))
	{
	/** @return list<string> the ticked names, as text; the service checks each */
	function admin_posted_permissions(Request $request): array
		{
		$out = [];

		foreach ($request->postArray('perms') as $p)
			{
			if (is_string($p))
				{
				$out[] = $p;
				}
			}

		return array_values(array_unique($out));
		}
	}

// ======================================================= suggested roles

if (!function_exists('admin_roles_suggested'))
	{
	function admin_roles_suggested(Request $request, Deps $deps): Response
		{
		return admin_roles_suggested_page($deps, (string) $request->route('module', ''), null);
		}
	}

if (!function_exists('admin_roles_suggested_add'))
	{
	/**
	 * P13-Q12 A: one confirm adds every grant the review showed, in one
	 * transaction (RoleService::addGrants). The form sends the plan's hash:
	 * if the roles changed since the review was drawn, the review is drawn
	 * again (409) and nothing is added until it is confirmed as it now stands.
	 */
	function admin_roles_suggested_add(Request $request, Deps $deps): Response
		{
		$id             = (string) $request->route('module', '');
		[$module, $plan] = admin_roles_suggested_plan($deps, $id);
		$posted         = $request->post('plan', '');

		if (!is_string($posted) || !hash_equals($plan['hash'], $posted))
			{
			return admin_roles_suggested_page($deps, $id, 'The roles changed since that page was drawn, so nothing was added. This is'
				. ' what adding them would do now.')->withStatus(409);
			}

		if ($plan['count'] === 0)
			{
			return Response::redirect('/admin/modules?done=roles-none');
			}

		try
			{
			$deps->roles()->addGrants(ModuleSuggestedRoles::grants($plan), $module['name']);
			}
		catch (RoleRefused $e)
			{
			return admin_roles_suggested_page($deps, $id, $e->getMessage())->withStatus(422);
			}

		return Response::redirect('/admin/modules?done=roles');
		}
	}

if (!function_exists('admin_roles_suggested_plan'))
	{
	/**
	 * The module (ModuleAdminService::suggestion: 404 unless the Modules page
	 * may be used and the module is on here and Ready) and what its suggested
	 * roles would add, against the account's roles as RoleService reads them
	 * (roles.manage, 403 without it).
	 *
	 * @return array{0:array{id:string,name:string,permissions:array<string,array<string,mixed>>},1:array<string,mixed>}
	 */
	function admin_roles_suggested_plan(Deps $deps, string $id): array
		{
		$module = $deps->modules()->suggestion($id);
		$roles  = $deps->roles();
		$plan   = ModuleSuggestedRoles::plan($module['permissions'], $roles->roles(),
			static fn (string $p): bool => $roles->isRegistered($p));

		return [$module, $plan];
		}
	}

if (!function_exists('admin_roles_suggested_page'))
	{
	/**
	 * The review (P13-Q10 A to Q12 A): every grant not yet present, by role
	 * or Limit under its current name, with the permissions' labels; a Limit's
	 * line says what people under it may then do; every suggestion skipped
	 * because the account no longer has that starting row. Full grants the
	 * site adds (P13-Q13 A: the module suggested a project role and not Full)
	 * get a line of their own, saying why.
	 */
	function admin_roles_suggested_page(Deps $deps, string $id, ?string $error): Response
		{
		[$module, $plan] = admin_roles_suggested_plan($deps, $id);

		$lines = [];

		foreach ($plan['groups'] as $g)
			{
			$asked   = array_column(array_filter($g['perms'], static fn (array $p): bool => !$p['implied']), 'label');
			$implied = array_column(array_filter($g['perms'], static fn (array $p): bool => $p['implied']), 'label');

			if ($asked !== [])
				{
				$lines[] = $g['scope'] === 'limit'
					? 'The Limit "' . $g['name'] . '": people under it may then ' . implode(', ', $asked)
					: 'The ' . admin_scope_word($g['scope']) . ' "' . $g['name'] . '" gains ' . implode(', ', $asked);
				}

			if ($implied !== [])
				{
				$lines[] = 'The Limit "' . $g['name'] . '": people under it may then ' . implode(', ', $implied)
					. ' (' . $g['name'] . ' lets through what the ' . bfm_label('project', false, true) . ' role gives)';
				}
			}

		$skipped = [];

		foreach ($plan['skipped'] as $s)
			{
			$skipped[] = 'Skipped: this account no longer has the starting ' . $s['name'] . ' ' . admin_scope_word($s['scope'])
				. ' (' . implode(', ', $s['perms']) . ')';
			}

		return admin_render($deps, 'admin/role-suggest', [
			'tab'     => 'roles',
			'module'  => $module,
			'lines'   => $lines,
			'skipped' => $skipped,
			'count'   => $plan['count'],
			'hash'    => $plan['hash'],
			'error'   => $error,
			]);
		}
	}

// ============================================================= "why" page

if (!function_exists('admin_access'))
	{
	function admin_access(Request $request, Deps $deps): Response
		{
		return admin_access_page($request, $deps, null);
		}
	}

if (!function_exists('admin_access_page'))
	{
	function admin_access_page(Request $request, Deps $deps, ?string $error): Response
		{
		$access    = $deps->access();
		$me        = $access->me();
		$userId    = $request->queryInt('user') ?? $me;
		$projectId = $request->queryInt('project');
		$projectId = $projectId !== null && $projectId > 0 ? $projectId : null;

		try
			{
			// M1 Part 14 step 24g: the module lines take their words from bfm_label() (ModuleWhy).
			$report = $access->report($userId, $projectId);
			}
		catch (RoleRefused $e)
			{
			throw new NotFound();
			}

		$group = static function (array $rows): array
			{
			return array_map(static fn (array $r): array => $r + ['stepsText' => implode(' ', $r['steps'])], $rows);
			};

		$canRoles = $deps->permissions()->can('roles.manage');

		return admin_render($deps, 'admin/access', [
			'tab'        => 'access',
			'notice'     => $error === null ? admin_notice($request, [
				'roles' => 'Site roles saved.',
				'limit' => 'Limit saved.',
				'same'  => 'Nothing had changed.',
				]) : null,
			'error'      => $error,
			'self'       => $userId === $me,
			'others'     => $access->mayViewOthers(),
			'people'     => $access->people(),
			'projects'   => $access->projects(),
			'userId'     => $userId,
			'projectId'  => $projectId,
			'report'     => $report,
			'siteRows'   => $group($report['site']),
			'projRows'   => $report['project'] === null ? [] : $group($report['project']['rows']),
			'canChange'  => $canRoles && !$report['person']['owner'],
			'heldRoles'  => array_flip($report['siteRoleIds']),
			]);
		}
	}

if (!function_exists('admin_access_site_roles'))
	{
	function admin_access_site_roles(Request $request, Deps $deps): Response
		{
		$userId = (int) $request->postInt('user', 0);
		$want   = [];

		foreach ($request->postArray('site_roles') as $id)
			{
			if (is_string($id) && preg_match('/\A\d{1,18}\z/', $id) === 1)
				{
				$want[(int) $id] = true;
				}
			}

		$roles   = $deps->roles();
		$changed = false;

		try
			{
			// roles() checks roles.manage before anything is read.
			$all  = $roles->roles();
			$held = array_flip($deps->access()->report($userId, null)['siteRoleIds']);

			foreach ($all as $r)
				{
				if ($r['scope'] !== 'site')
					{
					continue;
					}

				if (isset($want[$r['id']]) && !isset($held[$r['id']]))
					{
					$changed = $roles->giveSiteRole($userId, $r['id']) || $changed;
					}
				elseif (!isset($want[$r['id']]) && isset($held[$r['id']]))
					{
					$changed = $roles->takeSiteRole($userId, $r['id']) || $changed;
					}
				}
			}
		catch (RoleRefused $e)
			{
			return admin_access_page(admin_access_request($request, $userId), $deps, $e->getMessage());
			}

		return Response::redirect('/admin/access?user=' . $userId . '&done=' . ($changed ? 'roles' : 'same'));
		}
	}

if (!function_exists('admin_access_limit'))
	{
	function admin_access_limit(Request $request, Deps $deps): Response
		{
		$userId  = (int) $request->postInt('user', 0);
		$limitId = (int) $request->postInt('limit', 0);

		try
			{
			$changed = $deps->roles()->setLimit($userId, $limitId);
			}
		catch (RoleRefused $e)
			{
			return admin_access_page(admin_access_request($request, $userId), $deps, $e->getMessage());
			}

		return Response::redirect('/admin/access?user=' . $userId . '&done=' . ($changed ? 'limit' : 'same'));
		}
	}

if (!function_exists('admin_access_request'))
	{
	/** The access page's GET request for a person, to show a refusal on it. */
	function admin_access_request(Request $request, int $userId): Request
		{
		return new Request('GET', '/admin/access', ['user' => (string) $userId], [], [], [], '');
		}
	}

// ======================================================= projects list

if (!function_exists('admin_projects'))
	{
	function admin_projects(Request $request, Deps $deps): Response
		{
		return admin_render($deps, 'admin/projects', [
			'tab'         => 'projects',
			'projects'    => $deps->members()->projectList(),
			]);
		}
	}

// ========================================================= site settings

if (!function_exists('admin_settings'))
	{
	function admin_settings(Request $request, Deps $deps): Response
		{
		return admin_settings_page($request, $deps, null, []);
		}
	}

if (!function_exists('admin_settings_site_typed'))
	{
	/**
	 * The site name and zone as posted, or null where the form did not
	 * send them (a made-up form): those are then left as they are.
	 *
	 * @return array{name:?string, timezone:?string}
	 */
	function admin_settings_site_typed(Request $request): array
		{
		$n = $request->post('site_name');
		$z = $request->post('site_timezone');

		return ['name' => is_string($n) ? $n : null, 'timezone' => is_string($z) ? $z : null];
		}
	}

if (!function_exists('admin_settings_page'))
	{
	/**
	 * @param array<string,string> $typed setting key => what was typed, kept after a refusal;
	 *                                    'site.name' and 'site.timezone' for the accounts row (C8)
	 * @param ?array<string,mixed> $confirm what lowering "Keep the log for" would remove (C5 P-3 B)
	 * @param array<string,string> $fields box => its refusal (C8)
	 */
	function admin_settings_page(Request $request, Deps $deps, ?string $error, array $typed, ?array $confirm = null, array $fields = []): Response
		{
		// site() checks settings.manage before anything is read (403).
		$site = $deps->accountSettings()->site();

		// all() checks settings.manage before anything is read (403). The
		// files.* settings have their own tab (C4 step 15), with what the
		// server allows beside them, so they are not repeated here.
		$rows = [];

		foreach (admin_general_settings($deps) as $s)
			{
			$rows[] = $s + ['typed' => $typed[$s['key']] ?? (string) $s['value']];
			}

		$zone = $typed['site.timezone'] ?? $site['timezone'];

		return admin_render($deps, 'admin/settings', [
			'tab'      => 'settings',
			'notice'   => $error === null ? admin_notice($request, [
				'saved' => 'Saved.',
				'same'  => 'Nothing had changed.',
				]) : null,
			'error'    => $error,
			'fields'   => $fields,
			// Not 'siteName': the top bar's shared name must stay the saved one.
			'nameBox'  => $typed['site.name'] ?? $site['name'],
			'siteZone' => $zone,
			'zones'    => \Bfm\Core\Settings\AccountSettingsService::zoneGroups(),
			'facts'    => $deps->accountSettings()->serverFacts(),
			'settings' => $rows,
			'confirm'  => $confirm,
			]);
		}
	}

if (!function_exists('admin_settings_save'))
	{
	/**
	 * Saves each listed setting that was sent. Only keys the service lists
	 * are read from the form, so a made-up key is ignored, not an error.
	 *
	 * C5 P-3 B: "Keep the log for" is tried first. When lowering it would
	 * remove entries, nothing is saved and the page shows how many, with a
	 * "Remove them and save" button that posts the same values plus
	 * confirm[log.keep_days]=<value>. A confirmation counts only for the
	 * value it names: change the number and it asks again.
	 */
	function admin_settings_save(Request $request, Deps $deps): Response
		{
		$settings  = $deps->settings();
		$posted    = $request->postArray('settings');
		$typed     = [];
		$confirmed = [];
		$changed   = false;

		foreach ($request->postArray('confirm') as $k => $v)
			{
			if (is_string($k) && is_string($v) && preg_match('/\A\d{1,9}\z/', $v) === 1)
				{
				$confirmed[$k] = (int) $v;
				}
			}

		$list = admin_general_settings($deps);

		foreach ($list as $s)
			{
			if (is_string($posted[$s['key']] ?? null))
				{
				$typed[$s['key']] = $posted[$s['key']];
				}
			}

		// C8: the site's name and zone are checked before anything is saved,
		// so a bad one never leaves the other settings half saved.
		$account = $deps->accountSettings();
		$site    = admin_settings_site_typed($request);
		$now     = $account->site();
		$name    = $site['name'] ?? $now['name'];
		$zone    = $site['timezone'] ?? $now['timezone'];
		$typed['site.name']     = $name;
		$typed['site.timezone'] = $zone;

		try
			{
			$account->check($name, $zone);
			}
		catch (SettingsRefused $e)
			{
			return admin_settings_page($request, $deps, $e->getMessage(), $typed, null, $e->fields)->withStatus(422);
			}

		// The one that may ask goes first, so nothing is saved before it does.
		usort($list, static fn (array $a, array $b): int => ($a['key'] === 'log.keep_days' ? 0 : 1) <=> ($b['key'] === 'log.keep_days' ? 0 : 1));

		try
			{
			foreach ($list as $s)
				{
				if (!isset($typed[$s['key']]))
					{
					continue;
					}

				$changed = $settings->set($s['key'], $typed[$s['key']], $confirmed[$s['key']] ?? null) || $changed;
				}

			$changed = $account->save($name, $zone) !== [] || $changed;
			}
		catch (RoleRefused $e)
			{
			return admin_settings_page($request, $deps, $e->getMessage(), $typed);
			}
		catch (SettingsRefused $e)
			{
			return admin_settings_page($request, $deps, $e->getMessage(), $typed, null, $e->fields)->withStatus(422);
			}
		catch (SettingNeedsConfirm $e)
			{
			return admin_settings_page($request, $deps, null, $typed, [
				'key'       => $e->key,
				'value'     => $e->value,
				'countText' => number_format($e->count) . ' ' . ($e->count === 1 ? 'entry' : 'entries'),
				'oldest'    => admin_local_date($deps, $e->oldest),
				'newest'    => admin_local_date($deps, $e->newest),
				]);
			}

		return Response::redirect('/admin/settings?done=' . ($changed ? 'saved' : 'same'));
		}
	}

if (!function_exists('admin_local_date'))
	{
	/** A UTC 'Y-m-d H:i:s' from the database as a date in the person's time zone ("3 Jan 2026"). */
	function admin_local_date(Deps $deps, ?string $utc): string
		{
		if ($utc === null || $utc === '')
			{
			return '';
			}

		try
			{
			$zone = new \DateTimeZone($deps->user()?->timezone ?: 'UTC');
			}
		catch (\Exception)
			{
			$zone = new \DateTimeZone('UTC');
			}

		$d = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $utc, new \DateTimeZone('UTC'));

		return $d === false ? $utc : $d->setTimezone($zone)->format('j M Y');
		}
	}

if (!function_exists('admin_general_settings'))
	{
	/**
	 * The settings on the General tab: all but files.* (the Files tab,
	 * core/pages/settings-files.php) and auth.* (the Logins tab, C8,
	 * core/pages/settings-logins.php).
	 *
	 * @return list<array{key:string, type:string, label:string, help:string, value:int, min:int, max:int, default:int}>
	 */
	function admin_general_settings(Deps $deps): array
		{
		return array_values(array_filter(
			$deps->settings()->all(),
			static fn (array $s): bool => !str_starts_with($s['key'], 'files.') && !str_starts_with($s['key'], 'auth.')
				&& !str_starts_with($s['key'], 'updates.'),
			));
		}
	}

// ================================================================ shared

if (!function_exists('admin_render'))
	{
	/** @param array<string,mixed> $data must include 'tab' */
	function admin_render(Deps $deps, string $template, array $data): Response
		{
		return Response::html($deps->view()->render($template, $data));
		}
	}

if (!function_exists('admin_notice'))
	{
	/**
	 * The message for ?done=<code>, or null. Only codes in $messages count.
	 *
	 * @param array<string,string> $messages
	 */
	function admin_notice(Request $request, array $messages): ?string
		{
		$code = $request->query('done');

		return ($code !== null && isset($messages[$code])) ? $messages[$code] : null;
		}
	}

if (!function_exists('admin_scope_word'))
	{
	function admin_scope_word(string $scope): string
		{
		return match ($scope)
			{
			'site'    => 'site role',
			'project' => bfm_label('project', false, true) . ' role',
			default   => 'Limit',
			};
		}
	}

if (!function_exists('admin_scope_sections'))
	{
	/**
	 * @param array<string, list<array<string,mixed>>> $lists
	 * @return list<array{scope:string, title:string, about:string, rows:list<array<string,mixed>>, addLabel:string}>
	 */
	function admin_scope_sections(array $lists): array
		{
		$project = bfm_label('project');

		return [
			[
				'scope'    => 'site',
				'title'    => 'Site roles',
				'about'    => 'What a person may do across the site. A person may hold several; their rights add together.',
				'rows'     => $lists['site'],
				'addLabel' => 'Add a site role',
			],
			[
				'scope'    => 'project',
				'title'    => $project . ' roles',
				'about'    => 'What each ' . bfm_label('member', false, true) . ' may do inside one ' . bfm_label('project', false, true) . ', given when they are added to it.',
				'rows'     => $lists['project'],
				'addLabel' => 'New ' . bfm_label('project', false, true) . ' role',
			],
			[
				'scope'    => 'limit',
				'title'    => 'Limits',
				'about'    => 'The most a person may ever do inside any ' . bfm_label('project', false, true) . ', whatever ' . bfm_label('project', false, true) . ' role they are given.',
				'rows'     => $lists['limit'],
				'addLabel' => 'Add a Limit',
			],
		];
		}
	}

if (!function_exists('admin_group_title'))
	{
	function admin_group_title(string $group): string
		{
		return match ($group)
			{
			'people'     => 'People',
			'site'       => 'Site',
			'projects'   => bfm_label('project', true),
			'project'    => 'The ' . bfm_label('project', false, true),
			'members'    => bfm_label('member', true),
			'items'      => bfm_label('item', true),
			'comments'   => bfm_label('comment', true),
			'files'      => bfm_label('file', true),
			'tags'       => 'Tags',
			default      => ucfirst(str_replace('_', ' ', $group)),
			};
		}
	}
