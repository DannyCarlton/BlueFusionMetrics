{{-- The menu of the "side" arrangement (LOOK Part 6a, 2026-12-31, LOOK-Q25 A;
     out of frame-side.tpl, which includes it). Every theme with the menu at
     the left has it; css/arrange-side.css draws it plainly and a theme may
     draw it its own way. Top to bottom:
       Find {projects}   switcher.js turns the line into a list to type in,
                         opened under it; without a script it leads to the
                         {projects} page (Danny 12-30)
       Work              {Projects}, which folds out the ten opened last, and
                         Notifications
       Site              Access, which folds out its own pages
                         (admin/groups.tpl), and Help
       at its foot       the person's next item due, if there is one, and the
                         person, with Log out
     Each part and each of the two lists is a <details>, so all of it folds
     without a script. menu.js keeps what the person folded or opened in a
     cookie (bfm_fold), so the next page is drawn right at once. On an Access
     page Access starts open and {Projects} shut; on every other page the
     other way round. data-fold-start is how a list starts on this page:
     menu.js keeps only what differs from it.

     Reads layout.tpl's shared data, the page's $tab on an Access page, and
       $onAccess     this is one of the Access area's pages
       $inProjects   this is the {projects} page or a page of one {project}
       $sideMenu     opened    the {projects} the person opened last, newest
                               first, at most ten: [id, name, color]
                     projects  how many {projects} they may see, archived ones
                               left out
                     next      their next item due (ItemService::nextDue()):
                               [id, projectId, title, projectName, due,
                               today], or null
                     folds     what the cookie says: [work, site, projects,
                               access => open or not], each only if kept --}}
<nav class="side-menu" id="side-menu" aria-label="Site">
	<div class="side-find">
		<div class="switcher"><a href="{{ $base }}/projects" data-switcher-url="{{ $base }}/projects/switcher" data-switcher-all="All {{ bfm_label('project', true, true) }}" data-switcher-find="Find {{ bfm_label('project', true, true) }} by name">@icon('search')Find {{ bfm_label('project', true, true) }}</a></div>
	</div>
	<div class="side-scroll">
		<details class="side-part" data-fold="work" data-fold-start="open" {{ ($sideMenu['folds']['work'] ?? true) ? 'open' : '' }}>
			<summary><span class="side-part-name">Work</span><span class="side-part-count" aria-hidden="true">2</span></summary>
			<ul class="side-list">
				<li class="side-item{{ $inProjects ? ' side-on' : '' }}">
					<a href="{{ $base }}/projects" {{ in_array($pageName ?? '', ['home', 'projects'], true) ? 'aria-current=page' : '' }}><span class="side-tile">@icon('kanban')</span><span class="side-words">{{ bfm_label('project', true) }}</span></a> {{-- icon: its words follow in a span --}}
					@if (($sideMenu['projects'] ?? 0) > 0)
					<span class="side-count">{{ $sideMenu['projects'] }}<span class="visually-hidden"> in all</span></span>
					@endif
					@if (($sideMenu['opened'] ?? []) !== [])
					<details class="side-fold" data-fold="projects" data-fold-start="{{ $onAccess ? 'shut' : 'open' }}" {{ ($sideMenu['folds']['projects'] ?? !$onAccess) ? 'open' : '' }}>
						<summary><span class="visually-hidden">Opened last</span></summary>
						<ul class="side-sub" aria-label="Opened last">
							@foreach ($sideMenu['opened'] as $o)
							<li><a href="{{ $base }}/projects/{{ $o['id'] }}" {{ ($searchBox['project']['id'] ?? null) === $o['id'] ? (($pageName ?? '') === 'project' ? 'aria-current=page' : 'aria-current=true') : '' }}><span class="pcolor{{ $o['color'] !== null ? ' pcolor-' . $o['color'] : '' }}" aria-hidden="true"></span><span class="side-words">{{ $o['name'] }}</span></a></li>
							@endforeach
						</ul>
					</details>
					@endif
				</li>
				<li class="side-item{{ ($pageName ?? '') === 'notifications' ? ' side-on' : '' }}">
					<a href="{{ $base }}/notifications" {{ ($pageName ?? '') === 'notifications' ? 'aria-current=page' : '' }}><span class="side-tile">@icon('bell')</span><span class="side-words">Notifications</span></a> {{-- icon: its word follows in a span --}}
					<span class="side-count notify-count" data-notify-count {{ $notifyCount === 0 ? 'hidden' : '' }}><span data-notify-n>{{ $notifyCount }}</span><span class="visually-hidden"> unread</span></span>
				</li>
			</ul>
		</details>
		<details class="side-part" data-fold="site" data-fold-start="open" {{ ($sideMenu['folds']['site'] ?? true) ? 'open' : '' }}>
			<summary><span class="side-part-name">Site</span><span class="side-part-count" aria-hidden="true">2</span></summary>
			<ul class="side-list">
				<li class="side-item{{ $onAccess ? ' side-on' : '' }}">
					<a href="{{ $base }}/admin" data-tour="top-access" {{ $onAccess ? 'aria-current=true' : '' }}><span class="side-tile">@icon('shield-lock')</span><span class="side-words">Access</span></a> {{-- icon: its word follows in a span --}}
					<span class="side-count">{{ bfm_access_count($canPeople, $canRoles, $canSettings, $canLook, $canModules, $canModuleSettings, $canUpdates, $canLog) }}<span class="visually-hidden"> pages</span></span>
					<details class="side-fold" data-fold="access" data-fold-start="{{ $onAccess ? 'open' : 'shut' }}" {{ ($sideMenu['folds']['access'] ?? $onAccess) ? 'open' : '' }}>
						<summary><span class="visually-hidden">Access pages</span></summary>
						<div class="side-sub">
						@include('admin/groups', ['tab' => $onAccess ? ($tab ?? '') : ''])
						</div>
					</details>
				</li>
				<li class="side-item{{ str_starts_with($pageName ?? '', 'help') ? ' side-on' : '' }}">
					<a class="site-help" href="{{ $helpHref ?? ($base . '/help') }}" data-tour="help-link" {{ str_starts_with($pageName ?? '', 'help') ? 'aria-current=page' : '' }}><span class="side-tile">@icon('question-circle')</span><span class="side-words">Help</span></a> {{-- icon: its word follows in a span --}}
				</li>
			</ul>
		</details>
	</div>
	<div class="side-foot">
		@if (($sideMenu['next'] ?? null) !== null)
		<div class="side-next">
			<p class="side-next-when">Next due{{ $actingFor !== null ? ' for ' . $actingFor['name'] : '' }}: {{ bfm_due_soon($sideMenu['next']['due'], $sideMenu['next']['today']) }}</p>
			<a class="side-next-title" href="{{ $base }}/projects/{{ $sideMenu['next']['projectId'] }}/items/{{ $sideMenu['next']['id'] }}">{{ $sideMenu['next']['title'] }}</a>
			<p class="side-next-where">{{ $sideMenu['next']['projectName'] }}</p>
		</div>
		@endif
		<div class="side-me">
			<span class="side-initials" aria-hidden="true">{{ bfm_initials($currentUser->displayName) }}</span>
			<a href="{{ $base }}/account"><span class="side-me-name">{{ $currentUser->displayName }}</span><span class="side-me-what">Your account</span></a>
			<form method="post" action="{{ $base }}/logout" class="site-logout">
				@csrf
				<button type="submit">Log out</button>
			</form>
		</div>
	</div>
</nav>
