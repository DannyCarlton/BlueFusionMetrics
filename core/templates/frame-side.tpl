{{-- The frame of the "side" arrangement (LOOK Part 3, 2026-12-29): the header
     and the menu at the left. layout.tpl includes it in place of the top bar
     when the theme in use asks for "side" ($arrangement); css/arrange-side.css
     places it. Reads layout.tpl's shared data, and:
       $sideMenu   null for a visitor; else what side-menu.tpl reads, and
                     hidden  whether they hid the menu in this browser

     One markup for a computer and a phone, as the top bar has: everything
     after the site's name is in a <details>. From 992 pixels its content is
     drawn open (::details-content), the search box and the person's links in
     the header and the menu down the left of the window; narrower, its summary
     is the Menu button and all of it opens under the header. No script is
     needed for that. menu.js adds the Hide menu button's work (kept in a
     cookie, so the next page is drawn right at once; the button is not drawn
     where scripts are off) and the / key, which goes to the search box.

     The menu itself is side-menu.tpl (LOOK Part 6a). A narrow window shows
     Notifications and the person there only; a wide one in the header too.
     Class names shared with the top bar (site-bar, site-name,
     site-logo, site-menu, site-search, site-notify) are what print.css, tour.js
     and notifications.js know. --}}
@if ($currentUser !== null)
<a class="skip-link" href="#page">Skip the menu</a>
@endif
<header class="site-bar{{ $siteLogo !== null ? ' has-logo' : '' }}">
	@if ($siteLogo !== null)
	<a class="site-name" href="{{ $base }}/"><img class="site-logo" src="{{ $base }}/{{ $siteLogo['src'] }}" alt="" width="{{ $siteLogo['width'] }}" height="{{ $siteLogo['height'] }}"><span class="site-name-words">{{ $siteBarName }}</span></a>
	@else
	<a class="site-name" href="{{ $base }}/"><span class="site-name-words">{{ $siteBarName }}</span></a>
	@endif
	@if ($currentUser !== null)
	<button type="button" class="menu-switch" data-menu-switch data-cookie-path="{{ $base }}/" aria-controls="side-menu" aria-expanded="{{ ($sideMenu['hidden'] ?? false) ? 'false' : 'true' }}">{{ ($sideMenu['hidden'] ?? false) ? 'Show menu' : 'Hide menu' }}</button>
	<details class="site-menu">
		<summary>Menu<span class="notify-count" data-notify-count {{ $notifyCount === 0 ? 'hidden' : '' }}><span data-notify-n>{{ $notifyCount }}</span><span class="visually-hidden"> unread</span></span></summary>
		<div class="site-menu-body">
		@if ($searchBox !== null)
		<form class="site-search" method="get" action="{{ $base }}/search" role="search">
			@if ($searchBox['project'] !== null)
			<input type="hidden" name="project" value="{{ $searchBox['project']['id'] }}">
			@endif
			<label class="visually-hidden" for="site-search-q">{{ $searchBox['project'] !== null ? 'Search in ' . $searchBox['project']['name'] : 'Search' }}</label>
			<input type="search" id="site-search-q" name="q" maxlength="500" placeholder="{{ $searchBox['project'] !== null ? 'Search in ' . $searchBox['project']['name'] : 'Search' }}">
			<button type="submit">@icon('search')<span>Search</span></button> {{-- icon: its word follows in a span --}}
		</form>
		@endif
		<nav class="side-user" aria-label="You">
			<a class="site-notify" href="{{ $base }}/notifications">@icon('bell')Notifications<span class="notify-count" data-notify-count {{ $notifyCount === 0 ? 'hidden' : '' }}><span data-notify-n>{{ $notifyCount }}</span><span class="visually-hidden"> unread</span></span></a>
			<a class="site-user-name" href="{{ $base }}/account">@icon('person-circle')<span>{{ $currentUser->displayName }}</span></a> {{-- icon: the name follows in a span --}}
		</nav>
		@include('side-menu', ['onAccess' => str_starts_with($pageName ?? '', 'admin'), 'inProjects' => ($searchBox['project'] ?? null) !== null || preg_match('/\A(home|project)/', $pageName ?? '') === 1])
		</div>
	</details>
	@else
	<nav class="side-user" aria-label="Site">
		<a class="site-help" href="{{ $helpHref ?? ($base . '/help') }}">Help</a>
		<a href="{{ $base }}/login">Log in</a>
	</nav>
	@endif
</header>
