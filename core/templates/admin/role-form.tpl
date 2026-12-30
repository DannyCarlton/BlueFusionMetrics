{{-- Add or edit a role or Limit (B3 plan section 9; default theme). Data:
       $tab        'roles'
       $values     [id (null = new), scope, name, description, permissions,
                   offGrants, orphans]; offGrants are held permissions of a
                   module switched off here ("Label (Module)", M1 Part 6
                   step 13); orphans are held permissions nothing provides
                   any more: both kept on save, shown so nobody is surprised
       $ticked     permission name => index, for the tick boxes
       $groups     list of [title, perms]; perms are [name, label,
                   description, nobody]; nobody = no role or Limit holds it
       $scopeWord  'site role', 'project role' or 'Limit'
       $isLimit    true for a Limit (one extra line of explanation)
       $error      a refusal (name taken, ...), or null
       $notice     "Nothing has changed yet.", or null
     Editing goes to a review page first (what would change), then Save.
     Adding saves at once. roles.manage only. --}}
@extends('layout')

@section('title', $values['id'] === null ? 'Add a ' . $scopeWord : 'Edit ' . $values['name'])

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2>{{ $values['id'] === null ? 'Add a ' . $scopeWord : 'Edit the ' . $scopeWord . ' "' . $values['name'] . '"' }}</h2>
	@if ($isLimit)
	<p class="sub">The most a person may ever do inside any {{ bfm_label('project', false, true) }}, whatever {{ bfm_label('project', false, true) }} role they are given.</p>
	@endif

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif
	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif

	<form method="post" action="{{ $base }}/admin/roles/{{ $values['id'] === null ? 'new' : $values['id'] }}">
		@csrf
		@if ($values['id'] === null)
		<input type="hidden" name="scope" value="{{ $values['scope'] }}">
		@else
		<input type="hidden" name="step" value="review">
		@endif
		<div class="mb-3 form-narrow">
			<label class="form-label" for="role-name">Name</label>
			<input class="form-control" type="text" id="role-name" name="name" value="{{ $values['name'] }}" maxlength="100" required>
		</div>
		<div class="mb-3">
			<label class="form-label" for="role-description">Description <span class="form-text d-block">(optional)</span></label>
			<input class="form-control" type="text" id="role-description" name="description" value="{{ $values['description'] }}" maxlength="255">
		</div>

		@foreach ($groups as $group)
		<fieldset class="choices perm-group">
			<legend class="form-label">{{ $group['title'] }}</legend>
			@foreach ($group['perms'] as $p)
			<label class="form-check">
				<input class="form-check-input" type="checkbox" name="perms[]" value="{{ $p['name'] }}" {{ isset($ticked[$p['name']]) ? 'checked' : '' }}>
				<span>{{ $p['label'] }}</span>
				@if ($p['nobody'])
				<span class="badge text-bg-warning">new, given to nobody yet</span>
				@endif
				<span class="form-text d-block choice-hint">{{ $p['description'] }}</span>
			</label>
			@endforeach
		</fieldset>
		@endforeach

		@if ($values['offGrants'] !== [])
		<div class="alert alert-warning">
			<p>Also held: permissions of modules switched off for this site. Kept as they are; they allow nothing until the module is switched on again:</p>
			<ul>
				@foreach ($values['offGrants'] as $o)
				<li>{{ $o }}</li>
				@endforeach
			</ul>
		</div>
		@endif

		@if ($values['orphans'] !== [])
		<div class="alert alert-warning">
			<p>Also held, but no longer provided by anything on this site (a removed module, say). Kept as they are; they allow nothing:</p>
			<ul>
				@foreach ($values['orphans'] as $o)
				<li>{{ $o }}</li>
				@endforeach
			</ul>
		</div>
		@endif

		<p class="form-actions">
			<button type="submit" class="btn btn-primary">{{ $values['id'] === null ? 'Add' : 'Review changes' }}</button>
			<a class="btn-link-plain" href="{{ $base }}/admin/roles">Cancel</a>
		</p>
	</form>
	</div>
	</div>
</main>
@endsection
