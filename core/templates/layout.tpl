{{-- The page shell for the default theme. Pages @extends('layout') and fill
     "title" and "content". Styles come from the theme's CSS files: the strict
     CSP from A1 refuses inline <style> and <script>. Bootstrap 5.3's CSS
     loads first (M3 Part 4a), then the settings and app.css.

     Themes' files (M3 Part 1, Q6 A): $themeStyles and $themeScripts are the
     default theme's stylesheets and scripts, then the active theme's, in each
     theme.json's order, and between them the arrangement the active theme asks
     for and print.css (LOOK Part 2; core/Template/ThemeAssets). No layout names a theme's
     folder by address (template-check rule 11): a colors-only theme is a
     theme.json and a stylesheet, loaded after the default's. bfm_asset()
     gives core's own scripts (switcher.js, notifications.js, cron.js),
     loaded here on conditions. Every one of these addresses ends in a
     version mark (?v=..., U1 Part 0a), so a changed file is fetched at once.

     Shared data (every page, from the engine): $siteBarName (C8: the site's
     name from the General tab, in the top bar), $siteLogo (M3 Part 6b, Q8 A:
     the logo chosen on Access > Look, or null: ['src', 'width', 'height'];
     drawn before the name, which stays, so the picture is decoration to a
     screen reader, alt=""; the bar carries "has-logo" so print.css prints the
     logo and the name at the top of a printed page), $currentUser, the logged-in
     user or null. Logged in: name and a "Log out" button (a POST form, so a
     link on another site cannot log anyone out). Logged out: a "Log in" link.

     @csrfmeta prints the form secret for script requests only when one
     already exists, so a visitor on a page without a form gets no cookie.

     @yield('scripts'): a page's own deferred scripts (passkey.js). Placed
     before password-field.js on purpose: deferred scripts run in document
     order, and passkey.js un-hides forms that password-field.js then
     measures.

     cron.js (B2, P-2*): BFM Cron's trigger. Loaded only while $cronPoll is
     true (cron mode 'bfm'). Every page layout must keep it: without it,
     queued mail is never sent. bin/template-check.php reports a layout
     without it.

     Addresses (Q-S2 A): the site may be installed in a folder
     (example.com/pm). Every address here starts with {{ $base }}, the
     install's folder ('' at a host's root), shared with every template.
     bin/template-check.php fails a bare "/..." address. The bfm-base meta
     tag hands the same value to scripts (passkey.js); every page layout
     must keep it.

     Acting for someone (B3 step 13, P-3 A): while $actingFor is set, every
     page shows "Acting for <name> — Stop" under the site bar. Every page
     layout must keep it, so nobody acts for someone without seeing it.
     "Access" leads to the B3 pages (roles, the "why" page, members).

     Projects (C1 Q11 A): a plain link to the project tree. switcher.js,
     loaded only for a logged-in person, turns it into a button that opens
     a type-to-filter list, fetched from data-switcher-url the first time
     it opens. Without script the link still works.

     Help (U1 Part 1d, U1-Q7 A): after Access, and beside "Log in" for a
     visitor (no icon there, as "Log in" has none: an engine made outside
     services.php may draw this branch with no sprite); $helpHref (core/services.php) is the page's own topic, from
     the route it matched (Help\HelpService::linkFor), else the help home.
     An engine made outside services.php gets the help home.

     The tour (T1 Part 3): tour.js, for a logged-in person who is not acting
     for someone, finds [data-tour-start] (the Projects page's box, Start the
     tour on its help topic) and runs the tour on the pages' data-tour marks.
     data-page is the route the page answers ($pageName), so a step knows its
     page; the steps come from data-steps-url. Its look is css/tour.css.
     Only while $tourOn (HelpService::tourReady(): the tour's switch is on
     and the script is there; on since T1 Part 5, 12-18).

     Notifications (C6 Q11 A): a link with the unread count ($notifyCount,
     shared: one indexed count per page; the badge is hidden at 0).
     notifications.js, loaded only for a logged-in person, asks
     data-count-url for the count every minute while the tab is shown,
     marked as a background request so it never keeps a login alive, and
     sends Follow buttons in place. Without script the count is as of the
     page load.

     Search (C7 Q11 A): a box in the top bar for a logged-in person
     ($searchBox, shared; null for a visitor). On a project's pages
     $searchBox['project'] is that project (when the person may see it),
     sent as a hidden field, so the box searches it and its sub-projects;
     elsewhere it searches everything. A plain GET form to /search: no
     script.

     Light or dark (M3 Part 3 step 3d, Q4 A): a logged-in person who chose
     Light or Dark on the account page gets data-bs-theme on <html>, which
     tokens.css's blocks and Bootstrap 5.3 read; Same as my device gets
     none, and tokens.css follows the device. A visitor, and anyone who has
     not chosen ($currentUser->look null), gets how the theme starts
     ($startLook, theme.json's "starts"; LOOK Part 6b), or none. Always the
     logged-in person's own choice, also while acting for someone. Every
     page layout must keep it (template-check rule 14).

     The top bar (M3 Part 4b, Q1 A, Q3 A): Bootstrap's navbar, without
     Bootstrap's script. Logged in, everything after the site's name sits
     in a <details>: below 768 pixels its summary is a Menu button that
     opens the rest as a panel under the bar (no script needed); from 768
     up the summary is hidden and arrange-top.css draws the details' content open
     (::details-content), so the bar reads in one row as before. The
     unread count is printed twice: on the Menu button, for a phone, and
     beside Notifications; notifications.js keeps both. Logged out, the
     bar holds the name and "Log in" only, with no Menu.

     Two frames (LOOK Part 3): the theme in use names its arrangement
     ($arrangement, ThemeAssets). "top" draws the bar below; "side" draws
     frame-side.tpl's header and menu at the left instead, and puts the page
     in <div id="page"> (where Skip the menu leads). Everything else here
     (the head, the "Acting for" banner, the page) is the same for both.
     An engine made outside services.php draws "top". switcher.js works the
     bar's {Projects} button and the side menu's "Find {projects}" line;
     menu.js is the side menu's own. --}}
<!doctype html>
@if ($currentUser !== null && in_array($currentUser->look, ['light', 'dark'], true))
<html lang="en" data-bs-theme="{{ $currentUser->look }}">
@elseif (($startLook ?? null) !== null && ($currentUser === null || $currentUser->look === null))
<html lang="en" data-bs-theme="{{ $startLook }}">
@else
<html lang="en">
@endif
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="bfm-base" content="{{ $base }}">
<title>@yield('title', 'BlueFusionMetrics')</title>
@csrfmeta
@foreach ($themeStyles as $href)
<link rel="stylesheet" href="{{ $href }}">
@endforeach
@yield('scripts')
@foreach ($themeScripts as $src)
<script src="{{ $src }}" defer></script>
@endforeach
@if ($currentUser !== null)
@if (($arrangement ?? 'top') === 'side')
<script src="{{ bfm_asset($base, 'js/menu.js') }}" defer></script>
@endif
<script src="{{ bfm_asset($base, 'js/switcher.js') }}" defer></script>
<script src="{{ bfm_asset($base, 'js/notifications.js') }}" data-count-url="{{ $base }}/notifications/count" defer></script>
@if ($actingFor === null && ($tourOn ?? false))
<script src="{{ bfm_asset($base, 'js/tour.js') }}" data-steps-url="{{ $base }}/tour/steps" data-close-url="{{ $base }}/tour/close" data-page="{{ $pageName ?? '' }}" defer></script>
@endif
@endif
@if ($cronPoll)
<script src="{{ bfm_asset($base, 'js/cron.js') }}" data-url="{{ $base }}/cron/run" defer></script>
@endif
</head>
@if (($arrangement ?? 'top') === 'side')
<body class="arranged-side{{ $currentUser !== null ? ' has-menu' : '' }}{{ ($sideMenu['hidden'] ?? false) ? ' menu-hidden' : '' }}">
@include('frame-side')
<div class="site-page" id="page" tabindex="-1">
@else
<body>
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
@endif
@if ($actingFor !== null)
<div class="acting-banner" role="status">
	<span>Acting for <strong>{{ $actingFor['name'] }}</strong></span>
	<form method="post" action="{{ $base }}/account/acting-for/stop" class="inline">
		@csrf
		<button type="submit" class="btn-link">Stop</button>
	</form>
</div>
@endif
@yield('content')
@if (($arrangement ?? 'top') === 'side')
</div>
@endif
</body>
</html>
