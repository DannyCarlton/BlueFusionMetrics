{{-- Move a discussion (C3 section 4; default theme): step 2, who gains
     and who loses sight of it. Save checks again inside the transaction;
     if anything changed since this page was made, it is shown again with
     the reason. Data:
       $head, $tab   for projects/head
       $d            DiscussionService::show()
       $review       [from, to, gains, losses, comments, tags, fingerprint];
                     tags (C5 Q6 B) drawn by tags/move-review
       $target       the chosen project's id, sent back on Save
       $error        a refusal, or null --}}
@extends('layout')

@section('title', 'Move: ' . $d['title'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Check the move</h2>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<dl>
		<dt>{{ bfm_label('discussion') }}</dt><dd>{{ $d['title'] }}</dd>
		<dt>From</dt><dd>{{ $review['from'] }}</dd>
		<dt>To</dt><dd>{{ $review['to'] }}</dd>
		<dt>{{ bfm_label('comment', true) }}</dt><dd>{{ $review['comments'] === 0 ? 'None' : $review['comments'] . ' ' . bfm_label('comment', $review['comments'] !== 1, true) . ($review['comments'] === 1 ? ' goes' : ' go') . ' with it' }}</dd>
	</dl>

	@if ($review['gains'] === [] && $review['losses'] === [])
	<p>Nobody gains or loses sight of it.</p>
	@endif

	@if ($review['gains'] !== [])
	<h3>Will be able to see it</h3>
	<ul class="review-list">
		@foreach ($review['gains'] as $name)
		<li>{{ $name }}</li>
		@endforeach
	</ul>
	@endif

	@if ($review['losses'] !== [])
	<h3>Will no longer be able to see it</h3>
	<ul class="review-list">
		@foreach ($review['losses'] as $name)
		<li>{{ $name }}</li>
		@endforeach
	</ul>
	@endif

	@include('tags/move-review')

	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/discussions/{{ $d['id'] }}/move" class="button-row">
		@csrf
		<input type="hidden" name="to" value="{{ $target }}">
		<input type="hidden" name="fingerprint" value="{{ $review['fingerprint'] }}">
		<button type="submit" class="btn btn-primary">@icon('folder-symlink')Move it</button>
		<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/discussions/{{ $d['id'] }}/move">Choose another place</a>
	</form>
</main>
@endsection
