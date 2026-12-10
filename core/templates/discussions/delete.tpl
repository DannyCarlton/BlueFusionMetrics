{{-- Delete a discussion (C3 sections 4 and 6; default theme): into the
     project's bin with every comment in it. Your own, with "Start
     discussions", only while nobody else has replied; with "Change any
     comment", any. Data:
       $head, $tab     for projects/head
       $d              DiscussionService::show()
       $comments       how many comments go with it
       $days           how long the bin keeps it
       $error          a refusal, or null --}}
@extends('layout')

@section('title', 'Delete: ' . $d['title'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Delete the {{ bfm_label('discussion', false, true) }}</h2>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<dl>
		<dt>{{ bfm_label('discussion') }}</dt><dd>{{ $d['title'] }}</dd>
		<dt>{{ bfm_label('comment', true) }}</dt><dd>{{ $comments === 0 ? 'None' : $comments }}</dd>
	</dl>

	<p>It goes to this {{ bfm_label('project', false, true) }}'s bin with its post and every {{ bfm_label('comment', false, true) }}, and can be restored from there for {{ $days }} {{ $days === 1 ? 'day' : 'days' }}. After that it is removed for good.</p>

	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/discussions/{{ $d['id'] }}/delete" class="button-row">
		@csrf
		<button type="submit" class="btn btn-danger">@icon('trash')Move to the bin</button>
		<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/discussions/{{ $d['id'] }}">Cancel</a>
	</form>
</main>
@endsection
