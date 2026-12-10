{{-- Move a discussion to another project (C3 section 4; default theme):
     step 1, where to. Only projects where the person holds "Change any
     comment", not archived. Data:
       $head, $tab   for projects/head
       $d            DiscussionService::show()
       $targets      [projectId, name] (name is the path the person may
                     see)
       $error        a refusal, or null --}}
@extends('layout')

@section('title', 'Move: ' . $d['title'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Move the {{ bfm_label('discussion', false, true) }}</h2>
	<p class="sub">"{{ $d['title'] }}" moves with its post and every {{ bfm_label('comment', false, true) }}. The next step shows who gains or loses sight of it.</p>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	@if ($targets === [])
	<p class="current-value">There is nowhere to move it: no other {{ bfm_label('project', false, true) }} where you can change any {{ bfm_label('comment', false, true) }}.</p>
	@else
	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/discussions/{{ $d['id'] }}/move/review">
		@csrf
		<fieldset>
			<legend>Move it to</legend>
			@foreach ($targets as $t)
			<label class="form-check"><input class="form-check-input" type="radio" name="to" value="{{ $t['projectId'] }}" required> {{ $t['name'] }}</label>
			@endforeach
		</fieldset>
		<div class="button-row">
			<button type="submit" class="btn btn-primary">Next: check who can see it</button>
			<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/discussions/{{ $d['id'] }}">Cancel</a>
		</div>
	</form>
	@endif
</main>
@endsection
