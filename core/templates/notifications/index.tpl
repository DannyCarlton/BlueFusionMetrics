{{-- The Notifications page (C6 plan section 6, Q11 A; default theme).
     Data:
       $notice      after "Mark all read", or null
       $page        NotificationService::page() with times:
                      lines   newest first; each: id, unread, parts (the
                              sentence as [text, href]: href an address
                              inside the site, or null when the reader
                              can no longer see the thing), excerpt (a
                              comment's first 140 characters, plain, or
                              null), why (assigned, mentioned, following,
                              for Anna, ...), where (the project's name,
                              or null), atText, count, and for a group
                              (count > 1) children, each the same
                      unread  how many lines are unread, on every page
       $olderUrl, $newerUrl   addresses without the install's folder, or
                    null; they carry a line number, never a page number
     Opening a line goes to its thing, and opening the thing marks its
     lines read: no script, no separate "open" address. Every piece is
     printed escaped. A group opens with HTML's own details element. --}}
@extends('layout')

@section('title', 'Notifications')

@section('content')
<main class="boot account">
	@include('title', ['titleIcon' => 'bell', 'titleWords' => 'Notifications'])
	<p class="sub">What you were told about, newest first. Opening something marks it read.
		<a href="{{ $base }}/account/notifications">Email me about…</a></p>

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif

	@if ($page['unread'] > 0)
	<form method="post" action="{{ $base }}/notifications/read-all" class="form-actions">
		@csrf
		<button type="submit" class="btn btn-secondary btn-sm">Mark all read ({{ $page['unread'] }})</button>
	</form>
	@endif

	@if ($page['lines'] === [] && $newerUrl !== null)
	<p class="current-value">Nothing here on this page.</p>
	@elseif ($page['lines'] === [])
	<p class="current-value">Nothing here yet. You are told here when work is given to you, someone mentions your name, or something you follow changes. To follow any {{ bfm_label('item', false, true) }}, {{ bfm_label('discussion', false, true) }}, {{ bfm_label('file', false, true) }} or a whole {{ bfm_label('project', false, true) }}, click Follow on its page.</p>
	@else
	<ol class="feed notify-list">
		@foreach ($page['lines'] as $l)
		<li class="feed-line notify-line{{ $l['unread'] ? ' unread' : '' }}">
			@if ($l['unread'])
			<span class="notify-new">New</span>
			@endif
			@if ($l['count'] > 1)
			<details class="feed-groupbox">
				<summary>
					@icon(bfm_thing_icon($l['action'], $l['thing'])) {{-- icon: the line's sentence follows --}}
					@foreach ($l['parts'] as $pt)
					@if ($pt['href'] !== null)
					<a href="{{ $base }}{{ $pt['href'] }}">{{ $pt['text'] }}</a>
					@else
					{{ $pt['text'] }}
					@endif
					@endforeach
					@if ($l['where'] !== null)
					<span class="feed-where">in {{ $l['where'] }}</span>
					@endif
					<span class="pmeta"><time datetime="{{ $l['at'] }}Z">{{ $l['atText'] }}</time></span>
					<span class="notify-why">{{ $l['why'] }}</span>
				</summary>
				<ol class="feed-group">
					@foreach ($l['children'] as $c)
					<li class="{{ $c['unread'] ? 'unread' : '' }}">
						@foreach ($c['parts'] as $pt)
						@if ($pt['href'] !== null)
						<a href="{{ $base }}{{ $pt['href'] }}">{{ $pt['text'] }}</a>
						@else
						{{ $pt['text'] }}
						@endif
						@endforeach
						<span class="pmeta"><time datetime="{{ $c['at'] }}Z">{{ $c['atText'] }}</time></span>
						@if ($c['excerpt'] !== null && $c['excerpt'] !== '')
						<span class="feed-excerpt">{{ $c['excerpt'] }}</span>
						@endif
					</li>
					@endforeach
				</ol>
			</details>
			@else
			@icon(bfm_thing_icon($l['action'], $l['thing'])) {{-- icon: the line's sentence follows --}}
			@foreach ($l['parts'] as $pt)
			@if ($pt['href'] !== null)
			<a href="{{ $base }}{{ $pt['href'] }}">{{ $pt['text'] }}</a>
			@else
			{{ $pt['text'] }}
			@endif
			@endforeach
			@if ($l['where'] !== null)
			<span class="feed-where">in {{ $l['where'] }}</span>
			@endif
			<span class="pmeta"><time datetime="{{ $l['at'] }}Z">{{ $l['atText'] }}</time></span>
			<span class="notify-why">{{ $l['why'] }}</span>
			@if ($l['excerpt'] !== null && $l['excerpt'] !== '')
			<span class="feed-excerpt">{{ $l['excerpt'] }}</span>
			@endif
			@endif
		</li>
		@endforeach
	</ol>
	@endif

	@if ($newerUrl !== null || $olderUrl !== null)
	<nav class="feed-paging" aria-label="More notifications">
		<ul class="pagination">
			@if ($newerUrl !== null)
			<li class="page-item"><a class="page-link" href="{{ $base }}{{ $newerUrl }}" rel="prev">Newer</a></li>
			@endif
			@if ($olderUrl !== null)
			<li class="page-item"><a class="page-link" href="{{ $base }}{{ $olderUrl }}" rel="next">Older</a></li>
			@endif
		</ul>
	</nav>
	@endif
</main>
@endsection
