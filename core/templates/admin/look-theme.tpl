{{-- One theme's card on the Look tab (LOOK Part 6e; out of
     admin/settings-look.tpl, whose header says what $t holds). Its picture is
     the theme's own (theme.json's "picture"); a theme that brings none shows
     the sample page drawn in it, small. --}}
<div class="card look-theme">
	@if ($t['picture'] !== null)
	<img class="look-theme-picture" src="{{ $base }}/{{ $t['picture'] }}" alt="A sample page in the {{ $t['title'] }} theme" width="560" height="350" loading="lazy">
	@elseif ($t['sound'])
	<div class="look-theme-picture"><iframe src="{{ $base }}/admin/settings/look/theme/{{ $t['name'] }}?look={{ $t['starts'] === 'dark' ? 'dark' : 'light' }}" title="A sample page in the {{ $t['title'] }} theme" width="1120" height="700" tabindex="-1" loading="lazy"></iframe></div>
	@endif
	<div class="card-body">
		<h4 class="h5 mb-1">{{ $t['title'] }}
			@if ($t['active'])
			<span class="badge text-bg-success">In use</span>
			@endif
			@if (!$t['sound'])
			<span class="badge text-bg-danger">Faulty</span>
			@endif
		</h4>
		@if ($t['sound'])
		<p class="mb-2">{{ $t['description'] }}</p>
		<p class="small text-muted mb-2">Version {{ $t['version'] }} · by {{ $t['author'] }} · {{ $t['licence'] }} · {{ $t['dark'] ? 'Light and dark' : 'Light only' }}</p>
			@if (!$t['active'])
		<form method="post" action="{{ $base }}/admin/settings/look">
			@csrf
			<input type="hidden" name="theme" value="{{ $t['name'] }}">
			<button type="submit" class="btn btn-primary" aria-label="Use this theme: {{ $t['title'] }}">@icon('palette')Use this theme</button>
		</form>
			@endif
		@else
		<p class="mb-1">This theme cannot be chosen. Whoever runs the server can fix its theme.json:</p>
		<ul class="mb-0">
			@foreach ($t['faults'] as $f)
			<li>{{ $f }}</li>
			@endforeach
		</ul>
		@endif
	</div>
</div>
