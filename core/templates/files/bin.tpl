{{-- A project's Files bin (C4 plan section 6, step 11; default theme):
     files deleted one by one and folders, each with the day it goes for
     good. Only what the person could restore is listed. Data:
       $head, $tab   for projects/head
       $notice       a ?done= message, or null; $error a refusal, or null
       $files        FileService::binList() files: id, name, kind,
                     onTitle (the item or comment's title; null for
                     free-standing), deletedText, deletedByName, removedOn
       $folders      binList() folders: id, name, files (in it),
                     deletedText, deletedByName, removedOn
       $days         how long the bin keeps things (projects.bin_days)
       $purge        "Delete for good" offered (settings.manage) --}}
@extends('layout')

@section('title', bfm_label('file', true) . ' in the bin')

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>{{ bfm_label('file', true) }} in the bin</h2>

	@if ($notice !== null)
	<div class="alert alert-success" role="status"><p>{{ $notice }}</p></div>
	@endif

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	@if ($files === [] && $folders === [])
	<p class="current-value">Nothing in the bin. Deleted {{ bfm_label('file', true, true) }} stay here for {{ $days }} {{ $days === 1 ? 'day' : 'days' }} and can be restored.</p>
	@endif

	@if ($folders !== [])
	<h3>{{ bfm_label('folder', true) }}</h3>
	<ul class="bin-list">
		@foreach ($folders as $f)
		<li>
			<strong>{{ $f['name'] }}</strong>
			<span class="pmeta">{{ $f['files'] . ' ' . bfm_label('file', $f['files'] !== 1, true) }} · deleted {{ $f['deletedText'] }}{{ $f['deletedByName'] !== null ? ' by ' . $f['deletedByName'] : '' }} · goes for good on {{ $f['removedOn'] }}</span>
			<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/files/folders/{{ $f['id'] }}/restore" class="inline-form">
				@csrf
				<button type="submit" class="btn-link">Restore</button>
			</form>
			@if ($purge)
			<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/files/folders/{{ $f['id'] }}/purge">Delete for good</a>
			@endif
		</li>
		@endforeach
	</ul>
	@endif

	@if ($files !== [])
	<h3>{{ bfm_label('file', true) }}</h3>
	<ul class="bin-list">
		@foreach ($files as $f)
		<li>
			<strong>{{ $f['name'] }}</strong>
			<span class="pmeta">{{ $f['onTitle'] !== null ? 'on ' . $f['onTitle'] . ' · ' : '' }}deleted {{ $f['deletedText'] }}{{ $f['deletedByName'] !== null ? ' by ' . $f['deletedByName'] : '' }} · goes for good on {{ $f['removedOn'] }}</span>
			<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/files/{{ $f['id'] }}/restore" class="inline-form">
				@csrf
				<button type="submit" class="btn-link">Restore</button>
			</form>
			@if ($purge)
			<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/files/{{ $f['id'] }}/purge">Delete for good</a>
			@endif
		</li>
		@endforeach
	</ul>
	@endif

	<p><a href="{{ $base }}/projects/{{ $head['id'] }}/files">Back to {{ bfm_label('file', true) }}</a></p>
</main>
@endsection
