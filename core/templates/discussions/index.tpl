{{-- A project's discussions (C3 Q1 C, plan section 9; default theme),
     latest activity first. Data:
       $head, $tab   for projects/head
       $notice       after a change, or null
       $rows         DiscussionService::list() rows [id, title, authorName,
                     lastActivityAt, createdAt, closed, comments, new] plus
                     lastText, commentsText, newCount (Q13 B: links to the
                     discussion's "New" line)
       $can          DiscussionService::abilities(): view, start, workable
       $binNotice    a discussion just went to the bin: the notice ends
                     with a link to it
       $total        how many discussions there are, before the Tag filter
       $tagFilter    tags/filter's data, or null; $tagName the chosen tag
                     (C5 Q5 B); each row also has tags (badges)
     The bin link is always shown: binned discussions and comments
     deleted one by one are restored from there. --}}
@extends('layout')

@section('title', bfm_label('discussion', true) . ': ' . $head['name'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>{{ bfm_label('discussion', true) }}</h2>

	@if ($notice !== null)
	<p class="alert alert-success" role="status">
		{{ $notice }}
		@if ($binNotice)
		<a href="{{ $base }}/projects/{{ $head['id'] }}/bin">the bin</a>.
		@endif
	</p>
	@endif

	<p class="button-row">
		@if ($can['start'])
		<a class="btn btn-primary" href="{{ $base }}/projects/{{ $head['id'] }}/discussions/new">@icon('plus-lg')New {{ bfm_label('discussion', false, true) }}</a>
		@endif
		<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/bin">Bin</a>
	</p>

	@include('tags/filter')

	@if ($tagName !== null)
	<p class="items-note">Only {{ bfm_label('discussion', true, true) }} tagged "{{ $tagName }}". <a href="{{ $base }}/projects/{{ $head['id'] }}/discussions">Show all</a></p>
	@endif

	@if ($total === 0)
	<p class="current-value">No {{ bfm_label('discussion', true, true) }} yet.</p>
	@elseif ($rows === [])
	<p class="current-value">None carry this tag.</p>
	@else
	<ul class="discussion-list">
		@foreach ($rows as $d)
		<li>
			<a class="dtitle" href="{{ $base }}/projects/{{ $head['id'] }}/discussions/{{ $d['id'] }}">{{ $d['title'] }}</a>
			@if ($d['closed'])
			<span class="badge text-bg-secondary">{{ bfm_label('comment', true, true) }} closed</span>
			@endif
			<span class="pmeta">{{ $d['authorName'] ?? 'Unknown' }}, {{ $d['commentsText'] }}, last activity {{ $d['lastText'] }}</span>
			@if ($d['newCount'] > 0)
			<a class="new-count" href="{{ $base }}/projects/{{ $head['id'] }}/discussions/{{ $d['id'] }}#comments-new">{{ $d['newCount'] }} new</a>
			@endif
			@include('tags/badges', ['tagList' => $d['tags'] ?? [], 'tagProject' => $head['id']])
		</li>
		@endforeach
	</ul>
	@endif

	<p class="auth-links"><a href="{{ $base }}/projects/{{ $head['id'] }}">Back to {{ $head['name'] }}</a></p>
</main>
@endsection
