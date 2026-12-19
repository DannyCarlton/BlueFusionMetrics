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
     it holds a link. --}}
<nav class="access-menu" aria-label="Access">
<details class="access-menu-fold">
	<summary class="btn btn-secondary">Menu: <span class="access-menu-here">{{ ['people' => 'People', 'roles' => 'Roles and Limits', 'access' => ($canRoles ? 'Who can do what' : 'What I can do'), 'projects' => 'All ' . bfm_label('project', true, true), 'settings' => 'General', 'look' => 'Look', 'logins' => 'Logins', 'files' => bfm_label('file', true), 'file-kinds' => 'File kinds', 'mail' => 'Mail', 'search' => 'Search', 'words' => 'Words', 'module-settings' => 'Module settings', 'modules' => 'Modules', 'updates' => 'Updates', 'log' => 'Site log'][$tab] ?? 'Access' }}</span></summary> {{-- word: kinds of computer file --}}
	<div class="access-menu-body">
	<p class="access-group-name" id="access-group-people">People and access</p>
	<ul class="nav flex-column access-group" aria-labelledby="access-group-people">
		@if ($canPeople)
		<li><a class="nav-link{{ $tab === 'people' ? ' active' : '' }}" data-tour="access-people" href="{{ $base }}/admin/people" {{ $tab === 'people' ? 'aria-current=page' : '' }}>@icon('people')People</a></li>
		@endif
		@if ($canRoles)
		<li><a class="nav-link{{ $tab === 'roles' ? ' active' : '' }}" href="{{ $base }}/admin/roles" {{ $tab === 'roles' ? 'aria-current=page' : '' }}>@icon('person-gear')Roles and Limits</a></li>
		@endif
		<li><a class="nav-link{{ $tab === 'access' ? ' active' : '' }}" href="{{ $base }}/admin/access" {{ $tab === 'access' ? 'aria-current=page' : '' }}>@icon('question-circle'){{ $canRoles ? 'Who can do what' : 'What I can do' }}</a></li>
		<li><a class="nav-link{{ $tab === 'projects' ? ' active' : '' }}" href="{{ $base }}/admin/projects" {{ $tab === 'projects' ? 'aria-current=page' : '' }}>@icon('kanban')All {{ bfm_label('project', true, true) }}</a></li>
	</ul>
	@if ($canSettings || $canLook)
	<p class="access-group-name" id="access-group-settings">Settings</p>
	<ul class="nav flex-column access-group" aria-labelledby="access-group-settings">
		@if ($canSettings)
		<li><a class="nav-link{{ $tab === 'settings' ? ' active' : '' }}" href="{{ $base }}/admin/settings" {{ $tab === 'settings' ? 'aria-current=page' : '' }}>@icon('gear')General</a></li>
		@endif
		@if ($canLook)
		<li><a class="nav-link{{ $tab === 'look' ? ' active' : '' }}" href="{{ $base }}/admin/settings/look" {{ $tab === 'look' ? 'aria-current=page' : '' }}>@icon('palette')Look</a></li>
		@endif
		@if ($canSettings)
		<li><a class="nav-link{{ $tab === 'logins' ? ' active' : '' }}" href="{{ $base }}/admin/settings/logins" {{ $tab === 'logins' ? 'aria-current=page' : '' }}>@icon('laptop')Logins</a></li>
		<li><a class="nav-link{{ $tab === 'files' ? ' active' : '' }}" href="{{ $base }}/admin/settings/files" {{ $tab === 'files' ? 'aria-current=page' : '' }}>@icon('file-earmark'){{ bfm_label('file', true) }}</a></li>
		<li><a class="nav-link{{ $tab === 'file-kinds' ? ' active' : '' }}" href="{{ $base }}/admin/settings/file-kinds" {{ $tab === 'file-kinds' ? 'aria-current=page' : '' }}>@icon('files')File kinds</a></li> {{-- word: kinds of computer file --}}
		<li><a class="nav-link{{ $tab === 'mail' ? ' active' : '' }}" href="{{ $base }}/admin/settings/mail" {{ $tab === 'mail' ? 'aria-current=page' : '' }}>@icon('envelope')Mail</a></li>
		<li><a class="nav-link{{ $tab === 'search' ? ' active' : '' }}" href="{{ $base }}/admin/settings/search" {{ $tab === 'search' ? 'aria-current=page' : '' }}>@icon('search')Search</a></li>
		<li><a class="nav-link{{ $tab === 'words' ? ' active' : '' }}" href="{{ $base }}/admin/settings/words" {{ $tab === 'words' ? 'aria-current=page' : '' }}>@icon('fonts')Words</a></li>
		@endif
	</ul>
	@endif
	@if ($canModules || $canModuleSettings || $canUpdates || $canLog)
	<p class="access-group-name" id="access-group-records">Records and modules</p>
	<ul class="nav flex-column access-group" aria-labelledby="access-group-records">
		@if ($canModules)
		<li><a class="nav-link{{ $tab === 'modules' ? ' active' : '' }}" href="{{ $base }}/admin/modules" {{ $tab === 'modules' ? 'aria-current=page' : '' }}>@icon('puzzle')Modules</a></li>
		@endif
		@if ($canModuleSettings)
		<li><a class="nav-link{{ $tab === 'module-settings' ? ' active' : '' }}" href="{{ $base }}/admin/settings/modules" {{ $tab === 'module-settings' ? 'aria-current=page' : '' }}>@icon('sliders')Module settings</a></li>
		@endif
		@if ($canUpdates)
		<li><a class="nav-link{{ $tab === 'updates' ? ' active' : '' }}" href="{{ $base }}/admin/updates" {{ $tab === 'updates' ? 'aria-current=page' : '' }}>@icon('arrow-repeat')Updates</a></li>
		@endif
		@if ($canLog)
		<li><a class="nav-link{{ $tab === 'log' ? ' active' : '' }}" href="{{ $base }}/admin/log" {{ $tab === 'log' ? 'aria-current=page' : '' }}>@icon('journal-text')Site log</a></li>
		@endif
	</ul>
	@endif
	</div>
</details>
</nav>
