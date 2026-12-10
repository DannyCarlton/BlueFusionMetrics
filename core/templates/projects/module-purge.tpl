{{-- Delete a binned module row for good (M1 Part 10 step 19d, P10-Q6 A;
     default theme): settings.manage, its name typed exactly, as items and
     discussions. Data:
       $head, $tab      for projects/head (tab 'bin')
       $b               ModuleBin::purgeRow(): module, name (the module's),
                        table, id, title (the row's name), deletedAt,
                        deletedByName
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

	<p>"{{ $b['title'] }}" ({{ $b['name'] }}) is removed now and cannot be restored.</p>

	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/bin/{{ $b['module'] }}/{{ $b['table'] }}/{{ $b['id'] }}/purge">
		@csrf
		<div class="mb-3">
			<label class="form-label" for="confirm_title">Type its name to confirm</label>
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
