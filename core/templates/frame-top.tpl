{{-- The frame of the "top" arrangement: the bar along the top of every page
     (M3 Part 4b; out of layout.tpl in LOOK Part 6e, 2027-01-01, unchanged, so
     that the Look tab's sample page can draw it too). layout.tpl includes it
     when the theme in use asks for "top" ($arrangement), and its header says
     how the bar works; css/arrange-top.css places it. Reads layout.tpl's
     shared data only. --}}
<header class="site-bar navbar navbar-expand-md{{ $siteLogo !== null ? ' has-logo' : '' }}">
	@if ($siteLogo !== null)
	<a class="site-name navbar-brand" href="{{ $base }}/"><img class="site-logo" src="{{ $base }}/{{ $siteLogo['src'] }}" alt="" width="{{ $siteLogo['width'] }}" height="{{ $siteLogo['height'] }}">{{ $siteBarName }}</a>
	@else
	<a class="site-name navbar-brand" href="{{ $base }}/">{{ $siteBarName }}</a>
	@endif
	@if ($currentUser !== null)
	<details class="site-menu">
		<summary class="navbar-toggler">Menu<span class="notify-count" data-notify-count {{ $notifyCount === 0 ? 'hidden' : '' }}><span data-notify-n>{{ $notifyCount }}</span><span class="visually-hidden"> unread</span></span></summary>
		<div class="site-menu-body navbar-collapse">
		@if ($searchBox !== null)
		<form class="site-search" method="get" action="{{ $base }}/search" role="search">
			@if ($searchBox['project'] !== null)
			<input type="hidden" name="project" value="{{ $searchBox['project']['id'] }}">
			@endif
			<label class="visually-hidden" for="site-search-q">{{ $searchBox['project'] !== null ? 'Search in ' . $searchBox['project']['name'] : 'Search' }}</label>
			<input type="search" id="site-search-q" name="q" maxlength="500" placeholder="{{ $searchBox['project'] !== null ? 'Search in ' . $searchBox['project']['name'] : 'Search' }}">
			<button type="submit" class="btn-secondary">@icon('search')Search</button>
		</form>
		@endif
		<nav class="site-user navbar-nav" aria-label="Site">
			<span class="switcher"><a class="nav-link" href="{{ $base }}/projects" data-switcher-url="{{ $base }}/projects/switcher">@icon('kanban'){{ bfm_label('project', true) }}</a></span>
			<a class="site-notify nav-link" href="{{ $base }}/notifications">@icon('bell')Notifications<span class="notify-count" data-notify-count {{ $notifyCount === 0 ? 'hidden' : '' }}><span data-notify-n>{{ $notifyCount }}</span><span class="visually-hidden"> unread</span></span></a>
			<a class="nav-link" href="{{ $base }}/admin" data-tour="top-access">@icon('shield-lock')Access</a>
			<a class="nav-link site-help" href="{{ $helpHref ?? ($base . '/help') }}" data-tour="help-link">@icon('question-circle')Help</a>
			<a class="site-user-name nav-link" href="{{ $base }}/account">@icon('person-circle'){{ $currentUser->displayName }}</a>
			<form method="post" action="{{ $base }}/logout" class="site-logout">
				@csrf
				<button type="submit" class="btn-link nav-link">@icon('box-arrow-right')Log out</button>
			</form>
		</nav>
		</div>
	</details>
	@else
	<nav class="site-user navbar-nav" aria-label="Site">
		<a class="nav-link site-help" href="{{ $helpHref ?? ($base . '/help') }}">Help</a>
		<a class="nav-link" href="{{ $base }}/login">Log in</a>
	</nav>
	@endif
</header>
