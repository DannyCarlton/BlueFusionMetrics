{{-- The search page (C7 section 8; default theme). Data from
     core/pages/search.php:
       $typed       what was typed (shown back in the box, escaped)
       $r           SearchService::search(): empty, cut (more than 10
                    words typed), building (the list is still being
                    prepared), count, more (past 500, or past the phrase
                    check's 2,000), page, pages, dropped (results the last
                    check left off this page), results: each with kind,
                    projectId (its words: bfm_label(..., $res['projectId'])),
                    kindLabel, title, url, under, path, done, archived,
                    notMember, pieces, comments (url, author, at, atText,
                    pieces), moreComments
       $f           the filters in use: kind, project, only, person, tag,
                    hideDone, newest
       $scope       project (id, name) or null, hasSubs
       $kinds [key, label], $people [id, name], $tags [name, selected]
       $allUrl, $onlyUrl, $newestUrl, $clearUrl, $prevUrl, $nextUrl,
       $pages [n, url, current]   addresses without the install's folder
     A piece is a list of parts {text, bold}: every part is printed
     escaped; a bold part is wrapped in <strong>. The piece loop is kept
     on one line, with each closing directive at the start of the next
     line, so no space is printed between parts ("photo" + "graph").
     Works without script: search.js sends the form when a filter
     changes, leaving empty fields out of the address. --}}
@extends('layout')

@section('title', 'Search')

@section('scripts')
<script src="{{ bfm_asset($base, 'js/search.js') }}" defer></script>
@endsection

@section('content')
<main class="boot account search-page">
	@include('title', ['titleIcon' => 'search', 'titleWords' => 'Search'])

	<form method="get" action="{{ $base }}/search" class="search-form" role="search">
		<div class="mb-3 search-q">
			<label class="form-label" for="search-q">Search for</label>
			<input class="form-control" type="search" id="search-q" name="q" value="{{ $typed }}" maxlength="500">
		</div>
		@if ($scope['project'] !== null)
		<input type="hidden" name="project" value="{{ $scope['project']['id'] }}">
		@if ($f['only'])
		<input type="hidden" name="only" value="1">
		@endif
		@endif
		@if ($f['newest'])
		<input type="hidden" name="sort" value="new">
		@endif
		<div class="search-filters" data-search-filters>
			<div class="mb-0">
				<label class="form-label" for="search-kind">Kind</label>
				<select class="form-select" id="search-kind" name="kind">
					<option value="">Everything</option>
					@foreach ($kinds as $k)
					<option value="{{ $k['key'] }}" {{ $f['kind'] === $k['key'] ? 'selected' : '' }}>{{ $k['label'] }}</option>
					@endforeach
				</select>
			</div>
			<div class="mb-0">
				<label class="form-label" for="search-person">Person</label>
				<select class="form-select" id="search-person" name="person">
					<option value="">Anyone</option>
					@foreach ($people as $pp)
					<option value="{{ $pp['id'] }}" {{ $f['person'] === $pp['id'] ? 'selected' : '' }}>{{ $pp['name'] }}</option>
					@endforeach
				</select>
			</div>
			@if ($tags !== [])
			<div class="mb-0">
				<label class="form-label" for="search-tag">Tag</label>
				<select class="form-select" id="search-tag" name="tag">
					<option value="">Any</option>
					@foreach ($tags as $tg)
					<option value="{{ $tg['name'] }}" {{ $tg['selected'] ? 'selected' : '' }}>{{ $tg['name'] }}</option>
					@endforeach
				</select>
			</div>
			@endif
			<label class="form-check"><input class="form-check-input" type="checkbox" name="done" value="hide" {{ $f['hideDone'] ? 'checked' : '' }}> Hide done</label>
		</div>
		<p class="form-actions">
			<button type="submit" class="btn btn-primary">@icon('search')Search</button>
			@if ($active)
			<a class="btn-link-plain" href="{{ $base }}{{ $clearUrl }}">Clear filters</a>
			@endif
		</p>
	</form>

	@if ($scope['project'] !== null)
	<p class="search-scope">
		<span>Searched: {{ $scope['project']['name'] }}{{ !$f['only'] && $scope['hasSubs'] ? ' and its sub-' . bfm_label('project', true, true) : '' }}.</span>
		@if ($onlyUrl !== null)
		<a href="{{ $base }}{{ $onlyUrl }}">{{ $f['only'] ? 'Include its sub-' . bfm_label('project', true, true) : 'This ' . bfm_label('project', false, true) . ' only' }}</a>
		@endif
		<a href="{{ $base }}{{ $allUrl }}">Search all {{ bfm_label('project', true, true) }}</a>
	</p>
	@endif

	@if ($r['building'])
	<p class="alert alert-warning" role="status">Search is still being prepared; some results may be missing.</p>
	@endif

	@if ($r['empty'])
	<p class="current-value">{{ $typed === '' ? 'Type a word or two to search.' : 'Type letters or numbers to search.' }}</p>
	@else
	@if ($r['cut'])
	<p class="hint">Only the first 10 words were used.</p>
	@endif

	<div class="search-head">
		<p class="search-count" role="status">
		@if ($r['more'])
		More than {{ $r['count'] }} results: add a word or a filter.
		@elseif ($r['count'] === 0)
		Nothing matches “{{ $typed }}”{{ $scope['project'] !== null ? ' in ' . $scope['project']['name'] : '' }}{{ $active ? ' with these filters' : '' }}.
		@else
		{{ $r['count'] }} {{ $r['count'] === 1 ? 'result' : 'results' }}
		@endif
		</p>
		@if ($r['count'] === 0 && $scope['project'] !== null)
		<a href="{{ $base }}{{ $allUrl }}">Search all {{ bfm_label('project', true, true) }}</a>
		@elseif ($r['count'] > 1)
		<a href="{{ $base }}{{ $newestUrl }}" aria-pressed="{{ $f['newest'] ? 'true' : 'false' }}">{{ $f['newest'] ? 'Best matches first' : 'Newest first' }}</a>
		@endif
	</div>

	@if ($r['results'] !== [])
	<ol class="search-results">
		@foreach ($r['results'] as $res)
		<li class="search-result">
			<p class="search-title">
				<span class="search-kind">{{ $res['kindLabel'] }}</span>
				@if ($res['url'] !== null)
				<a href="{{ $base }}{{ $res['url'] }}">{{ $res['title'] }}</a>
				@else
				{{ $res['title'] }}
				@endif
				@if ($res['done'])
				<span class="search-mark">Done</span>
				@endif
				@if ($res['archived'])
				<span class="search-mark">Archived</span>
				@endif
				@if ($res['notMember'])
				<span class="search-mark">not joined</span>
				@endif
			</p>
			@if ($res['path'] !== null || $res['under'] !== null)
			<p class="search-where">{{ $res['path'] ?? '' }}{{ $res['path'] !== null && $res['under'] !== null ? ' · ' : '' }}{{ $res['under'] ?? '' }}</p>
			@endif
			@foreach ($res['pieces'] as $piece)
			<p class="search-piece">@foreach ($piece as $pt)@if ($pt['bold'])<strong>{{ $pt['text'] }}</strong>@else{{ $pt['text'] }}@endif
@endforeach
</p>
			@endforeach
			@if ($res['comments'] !== [])
			<ul class="search-comments">
				@foreach ($res['comments'] as $com)
				<li>
					<span class="pmeta">
						@if ($com['url'] !== null)
						<a href="{{ $base }}{{ $com['url'] }}">{{ bfm_label('comment', false, false, $res['projectId']) }} by {{ $com['author'] ?? 'someone' }}</a>,
						@else
						{{ bfm_label('comment', false, false, $res['projectId']) }} by {{ $com['author'] ?? 'someone' }},
						@endif
						<time datetime="{{ $com['at'] }}Z">{{ $com['atText'] }}</time>
					</span>
					@foreach ($com['pieces'] as $piece)
					<p class="search-piece">@foreach ($piece as $pt)@if ($pt['bold'])<strong>{{ $pt['text'] }}</strong>@else{{ $pt['text'] }}@endif
@endforeach
</p>
					@endforeach
				</li>
				@endforeach
			</ul>
			@endif
			@if ($res['moreComments'] > 0)
			<p class="search-more">
				@if ($res['url'] !== null)
				<a href="{{ $base }}{{ $res['url'] }}">and {{ $res['moreComments'] }} more {{ bfm_label('comment', $res['moreComments'] !== 1, true, $res['projectId']) }} {{ $res['moreComments'] === 1 ? 'matches' : 'match' }}</a>
				@else
				and {{ $res['moreComments'] }} more {{ bfm_label('comment', $res['moreComments'] !== 1, true, $res['projectId']) }} {{ $res['moreComments'] === 1 ? 'matches' : 'match' }}
				@endif
			</p>
			@endif
		</li>
		@endforeach
	</ol>
	@elseif ($r['count'] > 0)
	<p class="current-value">No more results on this page.</p>
	@endif

	@if ($r['dropped'] > 0)
	<p class="hint">{{ $r['dropped'] === 1 ? 'One result changed' : $r['dropped'] . ' results changed' }} a moment ago and {{ $r['dropped'] === 1 ? 'was' : 'were' }} left off this page.</p>
	@endif

	@if ($r['pages'] > 1)
	<nav class="search-paging" aria-label="Pages of results">
		<ul class="pagination flex-wrap">
			@if ($prevUrl !== null)
			<li class="page-item"><a class="page-link" href="{{ $base }}{{ $prevUrl }}" rel="prev">Previous</a></li>
			@endif
			@foreach ($pages as $pg)
			@if ($pg['current'])
			<li class="page-item active"><span class="page-link" aria-current="page">{{ $pg['n'] }}</span></li>
			@else
			<li class="page-item"><a class="page-link" href="{{ $base }}{{ $pg['url'] }}">{{ $pg['n'] }}</a></li>
			@endif
			@endforeach
			@if ($nextUrl !== null)
			<li class="page-item"><a class="page-link" href="{{ $base }}{{ $nextUrl }}" rel="next">Next</a></li>
			@endif
		</ul>
	</nav>
	@endif
	@endif
</main>
@endsection
