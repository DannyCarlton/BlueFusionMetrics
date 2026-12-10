{{-- Delete a binned discussion for good (C3 section 6; default theme):
     settings.manage, the title typed exactly, as items and projects. Its
     post and every comment go with it. Data:
       $head, $tab      for projects/head (tab 'bin')
       $b               DiscussionService::binList() row: id, title,
                        deletedAt, deletedByName, removedOn
       $error, $fields  a refusal and the box's own message --}}
@extends('layout')

@section('title', 'Delete for good: ' . $b['title'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Delete for good</h2>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<p>"{{ $b['title'] }}", its post and every {{ bfm_label('comment', false, true) }} in it are removed now and cannot be restored.</p>

	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/discussions/{{ $b['id'] }}/purge">
		@csrf
		<div class="mb-3">
			<label class="form-label" for="confirm_title">Type the {{ bfm_label('discussion', false, true) }}'s title to confirm</label>
			<input class="form-control" type="text" id="confirm_title" name="confirm_title" value="" autocomplete="off" required {{ isset($fields['confirm_title']) ? 'aria-invalid=true aria-describedby=confirm-error' : '' }}>
			@if (isset($fields['confirm_title']))
			<p class="field-error" id="confirm-error">{{ $fields['confirm_title'] }}</p>
			@endif
		</div>
		<div class="button-row">
			<button type="submit" class="btn btn-danger">@icon('x-octagon')Delete for good</button>
			<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/bin">Cancel</a>
		</div>
	</form>
</main>
@endsection
