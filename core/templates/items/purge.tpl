{{-- Delete an item for good, now (C2 plan section 7, as projects:
     settings.manage only; default theme). Only an item that was clicked into
     the bin; everything that went in with it goes too. The title must be
     typed exactly. Data:
       $head, $tab      for projects/head
       $b               ItemService::binnedItem() [id, projectId, title,
                        clicked, deletedAt, removedOn, count]
       $error, $fields  a refusal and the title field's own message --}}
@extends('layout')

@section('title', 'Delete for good: ' . $b['title'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Delete "{{ $b['title'] }}" for good</h2>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<p class="warning">This removes it now{{ $b['count'] > 1 ? ', with the ' . ($b['count'] - 1) . ' ' . bfm_label('item', $b['count'] !== 2, true) . ' that went to the bin with it' : '' }}. It cannot be undone. The log keeps a line for each one removed.</p>

	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/items/{{ $b['id'] }}/purge" class="form-narrow">
		@csrf
		<div class="mb-3">
			<label class="form-label" for="confirm_title">Type its title to confirm</label>
			<input class="form-control" type="text" id="confirm_title" name="confirm_title" value="" autocomplete="off" required {{ isset($fields['confirm_title']) ? 'aria-invalid=true aria-describedby=confirm-error' : '' }}>
			@if (isset($fields['confirm_title']))
			<p class="field-error" id="confirm-error">{{ $fields['confirm_title'] }}</p>
			@endif
		</div>
		<p class="button-row">
			<button type="submit" class="btn btn-danger">@icon('x-octagon')Delete for good</button>
			<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/bin">Cancel</a>
		</p>
	</form>
</main>
@endsection
