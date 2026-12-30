{{-- Delete for good, now (C1 P-2 A: settings.manage only; default theme).
     Only for a project that went to the bin itself; everything that went
     in with it goes too. The name must be typed exactly. Data:
       $bin            ProjectService::binnedView() [id, name, ...]
       $error, $fields a refusal and the name field's own message --}}
@extends('layout')

@section('title', 'Delete for good: ' . $bin['name'])

@section('content')
<main class="boot account">
	@include('title', ['titleIcon' => 'x-octagon', 'titleWords' => 'Delete "' . $bin['name'] . '" for good'])

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<p class="warning">This removes it now, with every {{ bfm_label('project', false, true) }} that went to the bin with it. It cannot be undone. The log keeps a line for each one removed.</p>

	<form method="post" action="{{ $base }}/projects/{{ $bin['id'] }}/purge" class="form-narrow">
		@csrf
		<div class="mb-3">
			<label class="form-label" for="confirm_name">Type its name to confirm</label>
			<input class="form-control" type="text" id="confirm_name" name="confirm_name" value="" autocomplete="off" required {{ isset($fields['confirm_name']) ? 'aria-invalid=true aria-describedby=confirm-error' : '' }}>
			@if (isset($fields['confirm_name']))
			<p class="field-error" id="confirm-error">{{ $fields['confirm_name'] }}</p>
			@endif
		</div>
		<p class="button-row">
			<button type="submit" class="btn btn-danger">@icon('x-octagon')Delete for good</button>
			<a class="btn-link-plain" href="{{ $base }}/projects/{{ $bin['id'] }}">Cancel</a>
		</p>
	</form>
</main>
@endsection
