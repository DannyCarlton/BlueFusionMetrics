{{-- A project's Activity tab (C5 section 8; default theme). Data:
       $head, $tab     for projects/head (tab 'activity')
       $p              ProjectService::show()
       $feed           FeedService::project() with times: lines (drawn by
                       feed/lines), older, newer, capped, scope
       $filters, $filterPath, $clearUrl   for feed/filters
       $hasSubs        sub-projects the reader sees are in scope (or the
                       "This project only" switch is on)
       $only           "This project only" is on
       $showAll        admin entries are shown (Q7 C)
       $mayShowAll     the reader holds log.view
       $onlyUrl, $allUrl   the same page with that switch flipped
       $olderUrl, $newerUrl   for feed/paging --}}
@extends('layout')

@section('title', 'Activity: ' . $p['name'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Activity</h2>
	@if ($hasSubs || $mayShowAll)
	<p class="feed-switches">
		@if ($hasSubs)
		<a href="{{ $base }}{{ $onlyUrl }}" aria-pressed="{{ $only ? 'true' : 'false' }}">{{ $only ? 'Include ' . bfm_label('project', true, true) . ' inside it' : 'This ' . bfm_label('project', false, true) . ' only' }}</a>
		@endif
		@if ($mayShowAll)
		<a href="{{ $base }}{{ $allUrl }}" aria-pressed="{{ $showAll ? 'true' : 'false' }}">{{ $showAll ? 'Work changes only' : 'Show everything' }}</a>
		@endif
	</p>
	@endif

	@include('feed/filters')

	@if ($feed['lines'] === [])
	<p class="current-value">{{ $filters['active'] ? 'Nothing matches these filters.' : 'No activity yet. What anyone does in this ' . bfm_label('project', false, true) . ' shows here, newest first.' }}</p>
	@else
	@include('feed/lines', ['feedLines' => $feed['lines']])
	@endif

	@include('feed/paging', ['pageFeed' => $feed])
</main>
@endsection
