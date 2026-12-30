{{-- The Site log (C5 Q8 B, section 9; default theme). log.view only
     (FeedService checks). Data:
       $tab, $canRoles, $canSettings, $canLog   for admin/nav
       $feed      FeedService::site(): lines [id, at, atText, actor, for,
                  action, text, project ([id, name, gone, seen] or null),
                  details (list of [key, value], or null when left out),
                  redacted, security], older, newer, capped
       $people, $projects   the Person and Project choices [id, name]
       $groups    the Kind choices: action group => label
       $f         chosen: person, kind, project, from, to
       $olderUrl, $newerUrl   for feed/paging
     P-4 B: for a project the reader cannot see, a line says who did what
     kind of change and when, with the project's name, but no thing names
     and no details; membership, role and project-level lines are full. --}}
@extends('layout')

@section('title', 'Site log')

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2 class="said-above">Site log</h2>
	<p class="sub">Every change on the site, newest first. Opening this page is not recorded. Lines about any {{ bfm_label('project', false, true) }} you have not joined leave out what was changed; join it to see more (its {{ bfm_label('member', true, true) }} are shown that you joined).</p>

	<form method="get" action="{{ $base }}/admin/log" class="feed-filters">
		<div class="mb-0">
			<label class="form-label" for="log-person">Person</label>
			<select class="form-select" id="log-person" name="person">
				<option value="">Anyone</option>
				@foreach ($people as $pp)
				<option value="{{ $pp['id'] }}" {{ $f['person'] === $pp['id'] ? 'selected' : '' }}>{{ $pp['name'] }}</option>
				@endforeach
			</select>
		</div>
		<div class="mb-0">
			<label class="form-label" for="log-project">{{ bfm_label('project') }}</label>
			<select class="form-select" id="log-project" name="project">
				<option value="">Any</option>
				@foreach ($projects as $pj)
				<option value="{{ $pj['id'] }}" {{ $f['project'] === $pj['id'] ? 'selected' : '' }}>{{ $pj['name'] }}</option>
				@endforeach
			</select>
		</div>
		<div class="mb-0">
			<label class="form-label" for="log-kind">Kind</label>
			<select class="form-select" id="log-kind" name="kind">
				<option value="">Everything</option>
				@foreach ($groups as $gk => $gl)
				<option value="{{ $gk }}" {{ $f['kind'] === $gk ? 'selected' : '' }}>{{ $gl }}</option>
				@endforeach
			</select>
		</div>
		<div class="mb-0">
			<label class="form-label" for="log-from">From</label>
			<input class="form-control" type="date" id="log-from" name="from" value="{{ $f['from'] }}">
		</div>
		<div class="mb-0">
			<label class="form-label" for="log-to">To</label>
			<input class="form-control" type="date" id="log-to" name="to" value="{{ $f['to'] }}">
		</div>
		<p class="form-actions">
			<button type="submit" class="btn btn-secondary btn-sm">Show</button>
			<a class="btn-link-plain" href="{{ $base }}/admin/log">Clear</a>
		</p>
	</form>

	@if ($feed['lines'] === [])
	<p class="current-value">Nothing matches.</p>
	@else
	<ol class="feed site-log">
		@foreach ($feed['lines'] as $l)
		<li class="feed-line">
			<span class="pmeta"><time datetime="{{ $l['at'] }}Z">{{ $l['atText'] }}</time></span>
			{{ $l['text'] }}
			@if ($l['project'] !== null)
			<span class="feed-where">in
				@if ($l['project']['seen'])
				<a href="{{ $base }}/projects/{{ $l['project']['id'] }}">{{ $l['project']['name'] }}</a>
				@else
				{{ $l['project']['name'] }}
				@endif
				@if ($l['project']['gone'])
				(removed for good)
				@endif
			</span>
			@endif
			<code class="log-action">{{ $l['action'] }}</code>
			@if ($l['security'])
			<span class="badge text-bg-secondary">Kept</span>
			@endif
			@if ($l['details'] !== null && $l['details'] !== [])
			<details class="log-details">
				<summary>Details</summary>
				<dl>
					@foreach ($l['details'] as $dd)
					<dt>{{ $dd['key'] }}</dt><dd>{{ $dd['value'] }}</dd>
					@endforeach
				</dl>
			</details>
			@elseif ($l['redacted'])
			<span class="pmeta">(not joined: what changed is left out)</span>
			@endif
		</li>
		@endforeach
	</ol>
	@endif

	@include('feed/paging', ['pageFeed' => $feed])
	</div>
	</div>
</main>
@endsection
