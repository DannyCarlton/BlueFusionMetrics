{{-- Move a file or folder to another project (C4 plan section 5, step 11;
     default theme): who gains and who loses sight of it. Save checks
     again inside the transaction; if anything changed since this page was
     made, it is shown again with the reason. Data:
       $head, $tab   for projects/head
       $t            files_target()
       $review       FileService::moveReview(): from, to, name, files,
                     folders, gains, losses, tags (C5 Q6 B, drawn by
                     tags/move-review), fingerprint
       $target       the chosen project's id, sent back on Save
       $error        a refusal, or null --}}
@extends('layout')

@section('title', 'Move: ' . $t['name'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Check the move</h2>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<dl>
		<dt>{{ $t['what'] === 'file' ? bfm_label('file') : bfm_label('folder') }}</dt><dd>{{ $review['name'] }}</dd>
		<dt>From</dt><dd>{{ $review['from'] }}</dd>
		<dt>To</dt><dd>{{ $review['to'] }}, at the top of its {{ bfm_label('file', true) }}</dd>
		@if ($t['what'] === 'folder')
		<dt>With it</dt><dd>{{ $review['files'] . ' ' . bfm_label('file', $review['files'] !== 1, true) }} in {{ $review['folders'] . ' ' . bfm_label('folder', $review['folders'] !== 1, true) }}</dd>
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

	<form method="post" action="{{ $base }}{{ $t['base'] }}/move/project" class="button-row">
		@csrf
		<input type="hidden" name="project" value="{{ $target }}">
		<input type="hidden" name="fingerprint" value="{{ $review['fingerprint'] }}">
		<button type="submit" class="btn btn-primary">@icon('folder-symlink')Move it</button>
		<a class="btn-link-plain" href="{{ $base }}{{ $t['base'] }}/move">Choose another place</a>
	</form>
</main>
@endsection
