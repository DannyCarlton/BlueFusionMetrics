{{-- The Access area's links in their three groups (out of admin/nav.tpl, LOOK
     Part 3): in the page's own menu in the "top" arrangement, in the site's
     menu at the left in "side". admin/nav.tpl's header says what it reads. --}}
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
