{{-- Move a project (C1 Q6 A; default theme): step 2, who gains and who
     loses access, worked out from a copy of the tree with the new place
     (nothing saved yet). Save checks again; if anything changed since this
     page was made, it is shown again with the reason. Data:
       $head, $tab    for projects/head
       $review        [from, to, gains, losses, roles, fingerprint]:
                      gains / losses  [person, projects (paths)]
                      roles           [person, from, to]: the role they have
                                      in it changes
       $target        the chosen place ('top' or an id), sent back on Save
       $error         a refusal, or null --}}
@extends('layout')

@section('title', 'Move: ' . $head['name'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Check the move</h2>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<dl>
		<dt>From</dt><dd>{{ $review['from'] }}</dd>
		<dt>To</dt><dd>{{ $review['to'] }}</dd>
	</dl>

	@if ($review['gains'] === [] && $review['losses'] === [] && $review['roles'] === [])
	<p>Nobody gains or loses access, and nobody's role in it changes.</p>
	@endif

	@if ($review['gains'] !== [])
	<h3>Will be able to see it</h3>
	@foreach ($review['gains'] as $g)
	<p>{{ $g['person'] }}:</p>
	<ul class="review-list">
		@foreach ($g['projects'] as $path)
		<li>{{ $path }}</li>
		@endforeach
	</ul>
	@endforeach
	@endif

	@if ($review['losses'] !== [])
	<h3>Will no longer be able to see it</h3>
	@foreach ($review['losses'] as $l)
	<p>{{ $l['person'] }}:</p>
	<ul class="review-list">
		@foreach ($l['projects'] as $path)
		<li>{{ $path }}</li>
		@endforeach
	</ul>
	@endforeach
	@endif

	@if ($review['roles'] !== [])
	<h3>Role in it changes</h3>
	<ul class="review-list">
		@foreach ($review['roles'] as $r)
		<li>{{ $r['person'] }}: {{ $r['from'] ?? 'none' }} → {{ $r['to'] ?? 'none' }}</li>
		@endforeach
	</ul>
	@endif

	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/move" class="button-row">
		@csrf
		<input type="hidden" name="parent" value="{{ $target }}">
		<input type="hidden" name="fingerprint" value="{{ $review['fingerprint'] }}">
		<button type="submit" class="btn btn-primary">@icon('folder-symlink')Move it</button>
		<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/move">Choose another place</a>
	</form>
</main>
@endsection
