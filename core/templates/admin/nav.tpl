{{-- The Access area's side menu (M3 Part 5c, Q12 A; C8 decision 45). It
     was a tab bar (B3; C1 added Settings; C4 step 15 added Files and File
     kinds; C8 renamed Settings to General and added Logins, and People
     first; C8 Part 3 Mail and Search; M1 Words, Module settings, Modules).
     Three groups: People and access; Settings; Records and modules. Each
     page includes it as the first part of <div class="access-cols">, before
     its own <div class="page-main access-main">.

     From 992 pixels the menu is a column down the box's left side, drawn
     open (::details-content); narrower, its summary is a Menu button naming
     the current page, the groups opening under it. No script. A browser
     without ::details-content keeps the Menu button at every width.

     It sees the page's $tab ('people', 'roles', 'access', 'projects',
     'settings' (the General tab), 'logins', 'files', 'file-kinds', 'mail',
     'search', 'words' (M1 Part 14 step 24b), 'module-settings', 'modules',
     'log') and the shared $canPeople (users.manage), $canRoles
     (roles.manage), $canSettings (settings.manage), $canModuleSettings
     (settings.manage and a module on here has a setting, M1 Part 6 step 13),
     $canModules (an Owner of the first account, M1 Part 5 step 12),
     $canUpdates (the same people: Updates, UPD Part 2; 'updates'),
     $canLook (an Owner of this account, not acting for anyone: the Look
     tab, M3 Part 6a; 'look') and
     $canLog (log.view, C5), shared by the engine and decided by
     Permissions, never by the template. A link shows only to those who may
     use it; the pages themselves refuse anyone else. A group shows only when
     it holds a link.

     The groups themselves are admin/groups.tpl. In the "side" arrangement
     (LOOK Part 3) the page has no menu of its own: the groups go into the
     site's menu at the left (frame-side.tpl's "menu-rest"), in place of the
     {projects} opened last. --}}
@if (($arrangement ?? 'top') === 'side')
@section('menu-rest')
@include('admin/groups')
@endsection
@else
<nav class="access-menu" aria-label="Access">
<details class="access-menu-fold">
	<summary class="btn btn-secondary">Menu: <span class="access-menu-here">{{ bfm_access_tab($tab, $canRoles)['words'] }}</span></summary>
	<div class="access-menu-body">
	@include('admin/groups')
	</div>
</details>
</nav>
@endif
