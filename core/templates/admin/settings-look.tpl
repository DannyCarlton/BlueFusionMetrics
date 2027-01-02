{{-- The Look tab (M3 Part 6a, Q7 A; default theme), Access > Look.
     An Owner of this account only, not while acting for anyone
     (LookService checks; 403). Data:
       $tab         'look'
       $notice      message after a choice, or null
       $error       a refusal's message, or null (nothing was saved)
       $faults      a refusal's reasons, one sentence each
       $themes      the installed themes, the default first: [name, sound,
                    title, description, version, author, licence, dark,
                    starts ("device", "light" or "dark"), arrangement
                    ("top" or "side"), picture (an address under the
                    install, or null: a sample page is shown small),
                    faults (theme.json's, for one that is not sound),
                    active]
       $activeName  the theme in use
       $lost        a chosen theme no longer in use (taken off the server
                    or faulty since), or null
       $logo        the account's logo (M3 Part 6b): [src (an address under
                    the install), width, height, kind ('PNG', 'JPEG',
                    'WebP')], or null
       $logoMax     the largest logo upload, in words ("5 MB")
       $logoFitWidth, $logoFitHeight  a larger logo is made smaller to fit
                    (LogoPicture: 1200 by 400 pixels)
       $logoError   a refused logo's reason, or null (nothing was saved)
       $accent      the accent color (M3 Part 6c): [color (#rrggbb, or null:
                    the theme's own), light and dark (the link color it
                    makes in each; dark null for a light-only theme or a
                    color that cannot be read), faults (why it cannot be
                    read on the theme now in use: chosen before the theme),
                    themeColor (the theme's own accent)]
       $accentError, $accentFaults  a refused color: the message and each
                    reason, or null and [] (nothing was saved)
       $accentValue the color box's value (#rrggbb)
       $colors      the four colors (LOOK Part 6c), or null when the theme in
                    use has its menu on top (then the accent color is shown
                    instead): [four (#rrggbb each: header, menu, buttons,
                    highlight; or null: the theme's own), faults (why they
                    cannot be used on this theme), theme (its own four),
                    onPage (its header stands on the page itself), dark
                    (it has a dark look), ready (the ready-made sets: group
                    => name => four)]
       $try         what the sample and the color boxes show: [four, code
                    (for the sample's address; "own": the theme's own),
                    saved (they are what pages use now), moved (sentences:
                    what was made darker or lighter so it can be read)]
       $colorsError, $colorsFaults  four colors refused, as the accent's
       $elsewhere   the site's other pages are in another look than this one
     The page itself is always in the standard look (LOOK Part 6e;
     LookService::drawStandard()), so that no theme can hide the way back.
     Each theme is a card (admin/look-theme.tpl), the one in use first, the
     others by where their menu is.
     Each sound theme not in use has its own small form: choosing runs
     every check first (core/Template/ThemeCheck). The logo's form sends
     one file with do=logo (checked as every upload is: LookService);
     Remove sends do=logo-remove. The accent color's form sends one color
     with do=accent (a color box; checked on the theme in use:
     core/Template/AccentStyle); do=accent-remove goes back to the
     theme's own.
     The four colors (admin/look-colors.tpl) are shown in a sample before
     they are saved: a ready-made set is a link to this page with it in
     ?colors=, and Show it (do=colors-show) does the same with the color
     boxes. look-colors.js redraws the sample as a color is picked, with no
     page load; without it both still work. --}}
@extends('layout')

@section('title', 'Look')

@section('scripts')
@if ($colors !== null)
<script src="{{ bfm_asset($base, 'js/look-colors.js') }}" defer></script>
@endif
@endsection

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2 class="said-above">Look</h2>

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif
	@if ($error !== null)
	<div class="alert alert-danger" role="alert">
		<p>{{ $error }}</p>
		@if ($faults !== [])
		<ul class="mb-0">
			@foreach ($faults as $f)
			<li>{{ $f }}</li>
			@endforeach
		</ul>
		@endif
	</div>
	@endif
	@if ($lost !== null)
	<p class="alert alert-warning" role="status">The theme chosen here, {{ $lost }}, is missing or faulty on the server, so pages use the standard look. Choose a theme again, or ask whoever runs the server to put it right.</p>
	@endif

	@if ($elsewhere)
	<p class="alert alert-info" role="note">This page is always in the standard look, so that you can change the theme whatever happens. To see your site's own look, open the <a class="alert-link" href="{{ $base }}/projects">{{ bfm_label('project', true) }}</a> page.</p>
	@endif

	<p class="hint">The theme sets the colors and layout of every page of this site, for everyone. Each person still chooses Light, Dark or Same as my device on their own account. Themes are added on the server by whoever runs it; a theme is checked before it can be chosen.</p>

	@foreach ($themes as $t)
	@if ($t['active'])
	<section class="look-part look-now" aria-labelledby="look-now-h">
	<h3 id="look-now-h">The theme in use</h3>
	@include('admin/look-theme')
	</section>
	@endif
	@endforeach

	@foreach (['side' => 'Themes with the menu at the left', 'top' => 'Themes with the menu along the top', 'faulty' => 'Themes that cannot be chosen'] as $group => $words)
	@if (($those = array_filter($themes, fn($t) => !$t['active'] && ($t['sound'] ? $t['arrangement'] : 'faulty') === $group)) !== [])
	<section class="look-part" aria-labelledby="look-{{ $group }}-h">
	<h3 id="look-{{ $group }}-h">{{ $words }}</h3>
	<div class="look-themes">
		@foreach ($those as $t)
		@include('admin/look-theme')
		@endforeach
	</div>
	</section>
	@endif
	@endforeach

	<section class="look-part look-logo" aria-labelledby="look-logo-h">
	<h3 id="look-logo-h">Logo</h3>
	<p class="hint">Shown at the top of every page, before the site's name, and at the top of printed pages (a transcript, say). A PNG, JPEG or WebP picture, at most {{ $logoMax }}; a picture wider than {{ $logoFitWidth }} or higher than {{ $logoFitHeight }} pixels is made smaller. SVG is not accepted: it can carry a script. A logo drawn on a see-through background shows on a light patch there.</p>
	@if ($logoError !== null)
	<p class="alert alert-danger" role="alert">{{ $logoError }}</p>
	@endif
	@if ($logo !== null)
	<div class="card">
		<div class="card-body d-flex flex-column flex-sm-row gap-3 align-items-sm-center">
			<img class="look-logo-now img-fluid border rounded flex-shrink-0" src="{{ $base }}/{{ $logo['src'] }}" alt="The logo now in use" width="{{ $logo['width'] }}" height="{{ $logo['height'] }}">
			<div class="flex-grow-1">
				<p class="mb-2">In use: a {{ $logo['kind'] }} picture, {{ $logo['width'] }} by {{ $logo['height'] }} pixels.</p>
				<form method="post" action="{{ $base }}/admin/settings/look">
					@csrf
					<input type="hidden" name="do" value="logo-remove">
					<button type="submit" class="btn btn-secondary">@icon('trash')Remove the logo</button>
				</form>
			</div>
		</div>
	</div>
	@else
	<p>No logo yet: pages show the site's name alone.</p>
	@endif
	<form method="post" action="{{ $base }}/admin/settings/look" enctype="multipart/form-data">
		@csrf
		<input type="hidden" name="do" value="logo">
		<div class="mb-3">
			<label class="form-label" for="look-logo-file">{{ $logo !== null ? 'A new logo' : 'Logo' }}</label>
			<input class="form-control" type="file" id="look-logo-file" name="logo" accept=".png,.jpg,.jpeg,.webp,image/png,image/jpeg,image/webp" required>
		</div>
		<button type="submit" class="btn btn-primary">@icon('upload')Upload the logo</button>
	</form>
	</section>

	@if ($colors !== null)
	@include('admin/look-colors')
	@else
	<section class="look-part look-accent" aria-labelledby="look-accent-h">
	<h3 id="look-accent-h">Accent color</h3>
	<p class="hint">One color for the buttons, the links and the top bar of every page, for everyone. It must be dark enough to read as link text on this theme's pages, and words on a button of it must read too; a color that cannot be read is refused, with the reason. For people who use Dark, a lighter shade of the same color is used, and the top bar a darker one.</p>
	@if ($accentError !== null)
	<div class="alert alert-danger" role="alert">
		<p>{{ $accentError }}</p>
		@if ($accentFaults !== [])
		<ul class="mb-0">
			@foreach ($accentFaults as $f)
			<li>{{ $f }}</li>
			@endforeach
		</ul>
		@endif
	</div>
	@endif
	@if ($accent['color'] !== null && $accent['faults'] !== [])
	<div class="alert alert-warning" role="status">
		<p>The accent color {{ $accent['color'] }} cannot be read on the theme now in use, so pages use the theme's own colors. Choose another color, or use the theme's own:</p>
		<ul class="mb-0">
			@foreach ($accent['faults'] as $f)
			<li>{{ $f }}</li>
			@endforeach
		</ul>
	</div>
	@endif
	@if ($accent['color'] !== null)
	<div class="card">
		<div class="card-body d-flex flex-column flex-sm-row gap-3 align-items-sm-center">
			<svg class="look-swatch flex-shrink-0" viewBox="0 0 48 48" aria-hidden="true" focusable="false"><rect width="48" height="48" fill="{{ $accent['color'] }}"/></svg>
			<div class="flex-grow-1">
				@if ($accent['dark'] !== null)
				<p class="mb-2">In use: {{ $accent['color'] }} (links in Dark: {{ $accent['dark'] }}).</p>
				@else
				<p class="mb-2">In use: {{ $accent['color'] }}.</p>
				@endif
				<form method="post" action="{{ $base }}/admin/settings/look">
					@csrf
					<input type="hidden" name="do" value="accent-remove">
					<button type="submit" class="btn btn-secondary">@icon('arrow-counterclockwise')Use the theme's own colors</button>
				</form>
			</div>
		</div>
	</div>
	@else
	<p>No accent color chosen: pages use the theme's own ({{ $accent['themeColor'] }}).</p>
	@endif
	<form method="post" action="{{ $base }}/admin/settings/look">
		@csrf
		<input type="hidden" name="do" value="accent">
		<div class="mb-3">
			<label class="form-label" for="look-accent-color">{{ $accent['color'] !== null ? 'A new accent color' : 'Accent color' }}</label>
			<input class="form-control form-control-color" type="color" id="look-accent-color" name="accent" value="{{ $accentValue }}" required>
		</div>
		<button type="submit" class="btn btn-primary">@icon('palette')Save the accent color</button>
	</form>
	</section>
	@endif

	</div>
	</div>
</main>
@endsection
