{{-- Activity across every project the reader sees (C5 Q9 B; default
     theme): the full form of the home page's feed. Data:
       $feed           FeedService::home() with times (drawn by feed/lines;
                       each line names its project)
       $filters, $filterPath, $clearUrl   for feed/filters
       $olderUrl, $newerUrl   for feed/paging --}}
@extends('layout')

@section('title', 'Activity')

@section('content')
<main class="boot account">
	@include('title', ['titleIcon' => 'activity', 'titleWords' => 'Activity'])
	<p class="sub">Changes in every {{ bfm_label('project', false, true) }} you can see. <a href="{{ $base }}/">Back to {{ bfm_label('project', true, true) }}</a></p>

	@include('feed/filters')

	@if ($feed['lines'] === [])
	<p class="current-value">{{ $filters['active'] ? 'Nothing matches these filters.' : 'No activity yet. What people do in your ' . bfm_label('project', true, true) . ' shows here, newest first.' }}</p>
	@else
	@include('feed/lines', ['feedLines' => $feed['lines']])
	@endif

	@include('feed/paging', ['pageFeed' => $feed])
</main>
@endsection
