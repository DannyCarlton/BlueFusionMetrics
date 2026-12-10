{{-- Delete a tag (stated: no bin; the confirm page shows a count; P-3 is
     about the log, not this). Default theme. Data:
       $head, $tab   for projects/head (tab 'tags')
       $t            the tag: id, name, color
       $counts       kind => how many carry it, in the bin or not (every
                     one of them loses it, whoever can see them)
       $total        their sum
       $modules      (M1 Part 10b step 20d) module tables whose rows carry
                     it: module (its name), noun (the row page's title),
                     count
       $error        a refusal, or null --}}
@extends('layout')

@section('title', 'Delete tag: ' . $t['name'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Delete the tag "{{ $t['name'] }}"?</h2>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	@if ($total === 0)
	<p>Nothing carries it.</p>
	@else
	<p>It is taken off everything that carries it:</p>
	<ul class="review-list">
		@if ($counts['item'] > 0)
		<li>{{ $counts['item'] . ' ' . bfm_label('item', $counts['item'] !== 1, true) }}</li>
		@endif
		@if ($counts['discussion'] > 0)
		<li>{{ $counts['discussion'] . ' ' . bfm_label('discussion', $counts['discussion'] !== 1, true) }}</li>
		@endif
		@if ($counts['file'] > 0)
		<li>{{ $counts['file'] . ' ' . bfm_label('file', $counts['file'] !== 1, true) }}</li>
		@endif
		@foreach ($modules as $m)
		<li>{{ $m['count'] }} {{ $m['noun'] }} {{ $m['count'] === 1 ? 'row' : 'rows' }} ({{ $m['module'] }})</li>
		@endforeach
	</ul>
	<p class="hint">These counts include things in the bin and things you may not be able to see.</p>
	@endif
	<p>A deleted tag cannot be restored. The things themselves are not changed.</p>

	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/tags/{{ $t['id'] }}/delete" class="button-row">
		@csrf
		<button type="submit" class="btn btn-danger">@icon('trash')Delete the tag</button>
		<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/tags">Cancel</a>
	</form>
</main>
@endsection
