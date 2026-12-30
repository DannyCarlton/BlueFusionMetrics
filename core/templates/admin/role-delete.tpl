{{-- Delete a role or Limit (B3 plan section 9, P-5; default theme). Data:
       $tab        'roles'
       $role       the row [id, scope, name, ...]
       $scopeWord  'site role', 'project role' or 'Limit'
       $holders    list of [userId, name, login, project (project roles
                   only, else null)]: who moves
       $targets    list of [id, name]: the other rows of the same scope
       $error      a refusal, or null
     In use: a row cannot be deleted without choosing where its holders
     move (P-5); each move is logged. Nobody holds it: a plain confirm. --}}
@extends('layout')

@section('title', 'Delete ' . $role['name'])

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2>Delete the {{ $scopeWord }} "{{ $role['name'] }}"</h2>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<form method="post" action="{{ $base }}/admin/roles/{{ $role['id'] }}/delete">
		@csrf
		@if ($holders === [])
		<p>Nobody holds it. Deleting it cannot be undone.</p>
		@else
		<p>{{ count($holders) }} {{ count($holders) === 1 ? 'holds' : 'hold' }} it. They move to the {{ $scopeWord }} you choose, then it is deleted. Each move is logged.</p>
		<div class="table-responsive">
			<table class="table">
				<thead>
					<tr>
						<th scope="col">Person</th>
						@if ($role['scope'] === 'project')
						<th scope="col">{{ bfm_label('project') }}</th>
						@endif
					</tr>
				</thead>
				<tbody>
				@foreach ($holders as $h)
					<tr>
						<td>{{ $h['name'] }} <span class="detail">{{ $h['login'] }}</span></td>
						@if ($role['scope'] === 'project')
						<td>{{ $h['project'] }}</td>
						@endif
					</tr>
				@endforeach
				</tbody>
			</table>
		</div>
		@if ($targets === [])
		<p class="warning">There is no other {{ $scopeWord }} for them to move to. Add one first.</p>
		@else
		<div class="mb-3 form-narrow">
			<label class="form-label" for="move-to">Move them to</label>
			<select class="form-select" id="move-to" name="move_to" required>
				<option value="">Choose…</option>
				@foreach ($targets as $t)
				<option value="{{ $t['id'] }}">{{ $t['name'] }}</option>
				@endforeach
			</select>
		</div>
		@endif
		@endif
		<p class="form-actions">
			<button type="submit" class="btn btn-primary">{{ $holders === [] ? 'Delete' : 'Move them and delete' }}</button>
			<a class="btn-link-plain" href="{{ $base }}/admin/roles">Cancel</a>
		</p>
	</form>
	</div>
	</div>
</main>
@endsection
