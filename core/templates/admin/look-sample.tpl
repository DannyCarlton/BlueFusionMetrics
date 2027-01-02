{{-- The sample on the Look tab (LOOK Part 6c): a made-up page of the theme in
     use, in four colors that may not be saved yet, shown in a small frame
     (admin/look-colors.tpl). The frame around it is the site's own
     (frame-side.tpl, with the Owner's own menu, as on the page of all of it) and the parts below carry the
     class names the real pages do, so any theme draws it as it draws those.
     Nothing on it can be pressed (inert) and no script runs.
     Since LOOK Part 6e also any installed theme, in its own colors
     (/admin/settings/look/theme/<name>): the picture of a theme that brings
     none, and what the site's own themes' pictures are made from
     (devstatus/scripts/look-p6-tab/). One with its menu on top gets
     frame-top.tpl and the markup of that arrangement. Data:
       $four   the four colors' code, for the stylesheet they make, or null:
               the theme's own
       $dark   drawn dark
     data-look-try marks the stylesheet look-colors.js replaces as a color is
     picked. $themeStyles ends with the colors in use, if there are any: for
     the theme's own they are left out. --}}
<!doctype html>
<html lang="en" data-bs-theme="{{ $dark ? 'dark' : 'light' }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sample</title>
@foreach ($themeStyles as $href)
@if (!str_contains($href, '/look/colors/'))
<link rel="stylesheet" href="{{ $href }}">
@endif
@endforeach
@if ($four !== null)
<link rel="stylesheet" href="{{ $base }}/admin/settings/look/try/{{ $four }}" data-look-try>
@endif
</head>
@if (($arrangement ?? 'top') === 'side')
<body class="arranged-side has-menu look-sample-page" inert>
@include('frame-side', ['pageName' => 'projects'])
<div class="site-page" id="page">
@else
<body class="look-sample-page" inert>
@include('frame-top')
@endif
<main class="boot account has-side boxes">
	@if (($arrangement ?? 'top') === 'side')
	<header class="page-title">
		<div class="title-line">
			<h1><span class="title-tile">@icon('kanban')</span><span class="title-words">Spring fair</span></h1> {{-- icon: the title follows in its own span --}}
			<p class="title-numbers">
				<a class="title-number title-number-late" href="#page">1 overdue</a>
				<a class="title-number" href="#page">2 due this week</a>
			</p>
		</div>
	</header>
	@else
	<header class="project-head">
		<h1><span class="pcolor pcolor-teal" aria-hidden="true"></span> Spring fair</h1>
	</header>
	@endif
	<ul class="nav nav-underline">
		<li class="nav-item"><a class="nav-link active" href="#page">Overview</a></li>
		<li class="nav-item"><a class="nav-link" href="#page">Plans</a></li>
		<li class="nav-item"><a class="nav-link" href="#page">People</a></li>
	</ul>
	<div class="page-cols">
	<div class="page-main">
		<section class="due box" aria-labelledby="due-heading">
			<h2 id="due-heading">Due for you</h2>
			<h3 class="due-group due-overdue">Overdue <span class="pmeta">(1)</span></h3>
			<ul class="due-list">
				<li>
					<a class="ititle" href="#page">Book the hall</a>
					<span class="pmeta row-where">Spring fair</span>
					<span class="pmeta pmeta-overdue row-due"><span class="row-word">Was due </span><span class="row-date">Mon Mar 1</span></span>
				</li>
			</ul>
		</section>
		<section class="box">
			<h2>To do</h2>
			<ul class="ptree">
				<li class="depth-0">
					<a class="pname" href="#page"><span class="pcolor pcolor-teal" aria-hidden="true"></span> Print the posters</a>
					<span class="tone tone-good">On track</span>
					<span class="pmeta row-due"><span class="row-word">Due </span><span class="row-date">Mar 12</span></span>
					<span class="pmeta row-count">2 of 5 done</span>
				</li>
				<li class="depth-0">
					<a class="pname" href="#page"><span class="pcolor pcolor-orange" aria-hidden="true"></span> Ask for cakes</a>
					<span class="tone tone-watch">At risk</span>
					<span class="pmeta row-due"><span class="row-word">Due </span><span class="row-date">Mar 15</span></span>
					<span class="pmeta row-count">0 of 3 done</span>
				</li>
			</ul>
			<p class="button-row">
				<button type="button" class="btn btn-primary">Save</button>
				<button type="button" class="btn btn-secondary">Cancel</button>
				<a href="#page">A link</a>
			</p>
		</section>
	</div>
	<div class="page-side">
		<section class="box">
			<h2>About</h2>
			<p>Stalls, music and cakes on the green. <a href="#page">Read more</a></p>
		</section>
	</div>
	</div>
</main>
@if (($arrangement ?? 'top') === 'side')
</div>
@endif
</body>
</html>
