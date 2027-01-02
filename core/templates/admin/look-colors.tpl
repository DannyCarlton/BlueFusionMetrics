{{-- The four colors on the Look tab (LOOK Part 6c, LOOK-Q19 A, Q20 A), for a
     theme with the menu at the left; admin/settings-look.tpl includes it and
     says what $colors, $try, $colorsError and $colorsFaults hold.

     Shown before saved: two small frames, light and dark, each a sample page
     in this theme and these colors (/admin/settings/look/sample/...). Hooks
     for look-colors.js:
       data-look-colors       the section; data-sample and data-try are the
                              addresses the four colors' code is put after
       data-look-frame        a sample's frame
       data-colors            a ready-made set's code
       data-look-saved, data-look-unsaved  the two lines above the sample
       data-look-moved        the list of what was moved
       data-look-show         the button no script needs --}}
<section class="look-part look-colors" id="look-colors" aria-labelledby="look-colors-h" data-look-colors data-sample="{{ $base }}/admin/settings/look/sample/" data-try="{{ $base }}/admin/settings/look/try/" data-saved="{{ $try['saved'] ? $try['code'] : ($colors['four'] === null ? 'own' : implode('-', array_map(fn($c) => ltrim($c, '#'), $colors['four']))) }}">
	<h3 id="look-colors-h">Colors</h3>
	<p class="hint">Choose four colors for the whole site, for everyone: the site works out every other shade from them, light and dark, so that words can always be read. Two colors may still clash, so look at the sample before you save. They stay when you change to another theme that has its menu at the left.</p>
	@if ($colorsError !== null)
	<div class="alert alert-danger" role="alert">
		<p>{{ $colorsError }}</p>
		@if ($colorsFaults !== [])
		<ul class="mb-0">
			@foreach ($colorsFaults as $f)
			<li>{{ $f }}</li>
			@endforeach
		</ul>
		@endif
	</div>
	@endif
	@if ($colors['faults'] !== [])
	<div class="alert alert-warning" role="status">
		<p>Your four colors cannot be used on this theme, so pages use the theme's own. Choose others, or use the theme's own:</p>
		<ul class="mb-0">
			@foreach ($colors['faults'] as $f)
			<li>{{ $f }}</li>
			@endforeach
		</ul>
	</div>
	@endif

	<h4 class="h6">Start from a ready-made set</h4>
	@foreach ($colors['ready'] as $group => $sets)
	<ul class="look-sets" aria-label="{{ $group }} sets">
		@foreach ($sets as $name => $four)
		<li><a class="look-set" href="{{ $base }}/admin/settings/look?colors={{ implode('-', array_map(fn($c) => ltrim($c, '#'), $four)) }}#look-colors" data-colors="{{ implode('-', array_map(fn($c) => ltrim($c, '#'), $four)) }}" {{ $four === $try['four'] ? 'aria-current=true' : '' }}><svg class="look-set-colors" viewBox="0 0 48 12" aria-hidden="true" focusable="false">@foreach ($four as $i => $c)<rect x="{{ $i * 12 }}" width="12" height="12" fill="{{ $c }}"/>@endforeach</svg>{{ $name }}</a></li>
		@endforeach
	</ul>
	@endforeach

	<form method="post" action="{{ $base }}/admin/settings/look">
		@csrf
		<h4 class="h6">Or choose your own</h4>
		<div class="look-pick">
			@foreach ([['header', 'Header', $colors['onPage'] ? 'In this theme: the light on the page behind it' : 'The bar along the top'], ['menu', 'Menu', 'The menu at the left'], ['buttons', 'Buttons and links', 'Made darker or lighter where it is words'], ['highlight', 'Highlight', 'The page you are on, and counts']] as $i => $p)
			<div>
				<label class="form-label" for="look-color-{{ $p[0] }}">{{ $p[1] }}</label>
				<input class="form-control form-control-color" type="color" id="look-color-{{ $p[0] }}" name="{{ $p[0] }}" value="{{ $try['four'][$i] }}" aria-describedby="look-color-{{ $p[0] }}-what" autocomplete="off" required>
				<p class="hint" id="look-color-{{ $p[0] }}-what">{{ $p[2] }}</p>
			</div>
			@endforeach
		</div>

		<h4 class="h6">Sample</h4>
		<div role="status">
			<p data-look-saved {{ $try['saved'] ? '' : 'hidden' }}>{{ $colors['four'] === null ? 'The theme\'s own colors, in use now.' : 'Your colors, in use now.' }}</p>
			<p data-look-unsaved {{ $try['saved'] ? 'hidden' : '' }}><strong>Not saved yet.</strong> Only you see these colors, and only here.</p>
			<ul class="look-moved" data-look-moved {{ $try['moved'] === [] ? 'hidden' : '' }}>
				@foreach ($try['moved'] as $m)
				<li>{{ $m }}</li>
				@endforeach
			</ul>
		</div>
		<div class="look-samples">
			@foreach ($colors['dark'] ? ['light' => 'Light', 'dark' => 'Dark'] : ['light' => 'Light'] as $look => $words)
			<figure class="look-sample">
				<figcaption>{{ $words }}</figcaption>
				<div class="look-sample-window"><iframe src="{{ $base }}/admin/settings/look/sample/{{ $try['code'] }}?look={{ $look }}" title="A sample page in these colors, {{ $look }}" width="1120" height="700" tabindex="-1" loading="lazy" data-look-frame="{{ $look }}"></iframe></div>
			</figure>
			@endforeach
		</div>

		<p class="button-row">
			<button type="submit" class="btn btn-primary" name="do" value="colors">@icon('palette')Save these colors</button>
			<button type="submit" class="btn btn-secondary" name="do" value="colors-show" data-look-show>Show them in the sample</button>
			<a class="btn btn-secondary" href="{{ $base }}/admin/settings/look#look-colors" data-look-back {{ $try['saved'] ? 'hidden' : '' }}>@icon('arrow-counterclockwise')Back to the colors in use</a>
		</p>
	</form>
	@if ($colors['four'] !== null)
	<form method="post" action="{{ $base }}/admin/settings/look">
		@csrf
		<input type="hidden" name="do" value="colors-remove">
		<button type="submit" class="btn btn-secondary">@icon('arrow-counterclockwise')Use the theme's own colors</button>
	</form>
	@endif
</section>
