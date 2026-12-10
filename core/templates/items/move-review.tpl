{{-- Move an item (C2 Q10 B; default theme): step 2, who gains and who
     loses sight of it. Within one project nobody does. Save checks again
     inside the transaction; if anything changed since this page was made,
     it is shown again with the reason. Assignees who cannot see the new
     project stay assigned and are flagged "no longer a member" (Q8 B).
     Data:
       $head, $tab      for projects/head
       $i               the item (ItemService::show())
       $review          [from, to, gains, losses, tags, fingerprint]: gains
                        and losses are people's names; tags (C5 Q6 B) is
                        null within one project, drawn by tags/move-review
       $target          the chosen place, sent back on Save
       $error           a refusal, or null
       $comments        how many comments go with it and what is beneath
                        it (C3 section 4) --}}
@extends('layout')

@section('title', 'Move: ' . $i['title'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Check the move</h2>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<dl>
		<dt>{{ bfm_label('item') }}</dt><dd>{{ $i['title'] }}</dd>
		<dt>From</dt><dd>{{ $review['from'] }}</dd>
		<dt>To</dt><dd>{{ $review['to'] }}</dd>
		@if ($comments > 0)
		<dt>{{ bfm_label('comment', true) }}</dt><dd>{{ $comments }} {{ bfm_label('comment', $comments !== 1, true) }} {{ $comments === 1 ? 'goes' : 'go' }} with it</dd>
		@endif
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

	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/items/{{ $i['id'] }}/move" class="button-row">
		@csrf
		<input type="hidden" name="to" value="{{ $target }}">
		<input type="hidden" name="fingerprint" value="{{ $review['fingerprint'] }}">
		<button type="submit" class="btn btn-primary">@icon('folder-symlink')Move it</button>
		<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/items/{{ $i['id'] }}/move">Choose another place</a>
	</form>
</main>
@endsection
