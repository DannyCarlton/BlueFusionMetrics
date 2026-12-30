{{-- What saving a role or Limit would change, before it is saved (B3 plan
     section 9; default theme). Data:
       $tab          'roles'
       $role         the row as it is now [id, scope, name, ...]
       $scopeWord    'site role', 'project role' or 'Limit'
       $plan         [name, description, nameFrom (null = same),
                     descriptionChanged, added, removed, ...]
       $added        labels of permissions it would gain
       $removed      labels of permissions it would lose
       $name, $description, $permissions   what was typed, sent again on
                     Save exactly as reviewed
     "Save" sends step=save; "Back" sends step=edit and shows the form with
     the same values. Nothing is saved until Save. --}}
@extends('layout')

@section('title', 'Review changes')

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2>Saving the {{ $scopeWord }} "{{ $role['name'] }}" will:</h2>
	<ul class="change-list">
		@if ($plan['nameFrom'] !== null)
		<li>rename it to "{{ $plan['name'] }}"</li>
		@endif
		@if ($plan['descriptionChanged'])
		<li>{{ $plan['description'] === null ? 'remove its description' : 'set its description to "' . $plan['description'] . '"' }}</li>
		@endif
		@foreach ($added as $label)
		<li>add: {{ $label }}</li>
		@endforeach
		@foreach ($removed as $label)
		<li>remove: {{ $label }}</li>
		@endforeach
	</ul>
	@if ($added !== [] || $removed !== [])
	<p class="sub">It applies to everyone who holds it from their next page load.</p>
	@endif

	<form method="post" action="{{ $base }}/admin/roles/{{ $role['id'] }}">
		@csrf
		<input type="hidden" name="name" value="{{ $name }}">
		<input type="hidden" name="description" value="{{ $description }}">
		@foreach ($permissions as $p)
		<input type="hidden" name="perms[]" value="{{ $p }}">
		@endforeach
		<p class="form-actions">
			<button type="submit" name="step" value="save" class="btn btn-primary">@icon('check-lg')Save</button>
			<button type="submit" name="step" value="edit" class="btn btn-secondary btn-sm">Back to editing</button>
		</p>
	</form>
	</div>
	</div>
</main>
@endsection
