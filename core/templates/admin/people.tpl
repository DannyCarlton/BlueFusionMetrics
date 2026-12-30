{{-- The People list (C8 Q6 A, plan section 6; default theme).
     users.manage only (PeopleService checks). Data:
       $tab        'people'
       $rows       [id, name, login, contact, verified, active, owner,
                   siteRoles (names), limit (name or null), lastText,
                   state ('active', 'off', 'invited', 'removed'),
                   stateWords]
       $total      how many match; $page, $pages; $prevUrl, $nextUrl
                   (addresses without the base, or null)
       $state $q $roleId   the filters as set
       $siteRoles  [id, name] for the role filter
       $zone       the reader's zone (last-login times are in it)
     A plain GET form filters; 50 a page, by name. --}}
@extends('layout')

@section('title', 'People')

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2 class="said-above">People</h2>
	<p class="form-actions"><a class="btn btn-primary" href="{{ $base }}/admin/people/new" data-tour="add-person">@icon('plus-lg')Add a person</a></p>

	<form method="get" action="{{ $base }}/admin/people" class="picker">
		<div class="mb-2">
			<label class="form-label" for="people-q">Name or login name</label>
			<input class="form-control" type="search" id="people-q" name="q" value="{{ $q }}" maxlength="100">
		</div>
		<div class="mb-2">
			<label class="form-label" for="people-state">Show</label>
			<select class="form-select" id="people-state" name="state">
				<option value="" {{ $state === '' ? 'selected' : '' }}>Everyone</option>
				<option value="active" {{ $state === 'active' ? 'selected' : '' }}>Active</option>
				<option value="invited" {{ $state === 'invited' ? 'selected' : '' }}>Invited, not yet joined</option>
				<option value="off" {{ $state === 'off' ? 'selected' : '' }}>Switched off</option>
				<option value="removed" {{ $state === 'removed' ? 'selected' : '' }}>Details removed</option>
			</select>
		</div>
		<div class="mb-2">
			<label class="form-label" for="people-role">Site role</label>
			<select class="form-select" id="people-role" name="role">
				<option value="">Any</option>
				@foreach ($siteRoles as $r)
				<option value="{{ $r['id'] }}" {{ $roleId === $r['id'] ? 'selected' : '' }}>{{ $r['name'] }}</option>
				@endforeach
			</select>
		</div>
		<p class="form-actions"><button type="submit" class="btn btn-secondary btn-sm">Show</button></p>
	</form>

	<p class="sub">{{ number_format($total) }} {{ $total === 1 ? 'person' : 'people' }}{{ $pages > 1 ? ', page ' . $page . ' of ' . $pages : '' }}. Last logins are in {{ $zone }}.</p>

	@if ($rows === [])
	<p class="current-value">Nobody matches.</p>
	@else
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">Name</th>
					<th scope="col">Contact address</th>
					<th scope="col">Site roles</th>
					<th scope="col">Limit</th>
					<th scope="col">Last login</th>
					<th scope="col">State</th>
				</tr>
			</thead>
			<tbody>
			@foreach ($rows as $r)
				<tr>
					<td>
						<a href="{{ $base }}/admin/people/{{ $r['id'] }}">{{ $r['name'] }}</a>
						@if ($r['owner'])
						<span class="badge text-bg-success">Owner</span>
						@endif
						<span class="detail">{{ $r['login'] }}</span>
					</td>
					<td>
						@if ($r['contact'] === null)
						<span class="detail">None</span>
						@else
						{{ $r['contact'] }} <span class="detail">{{ $r['verified'] ? 'confirmed' : 'not confirmed' }}</span>
						@endif
					</td>
					<td>{{ $r['siteRoles'] === [] ? 'None' : implode(', ', $r['siteRoles']) }}</td>
					<td>{{ $r['owner'] ? 'None (Owner)' : ($r['limit'] ?? 'None set') }}</td>
					<td>{{ $r['lastText'] }}</td>
					<td class="people-state"><span class="badge {{ $r['state'] === 'active' ? 'text-bg-success' : 'text-bg-secondary' }}">{{ $r['stateWords'] }}</span></td>
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>
	@endif

	@if ($prevUrl !== null || $nextUrl !== null)
	<nav class="feed-paging" aria-label="More people">
		<ul class="pagination">
			@if ($prevUrl !== null)
			<li class="page-item"><a class="page-link" href="{{ $base }}{{ $prevUrl }}" rel="prev">Previous</a></li>
			@endif
			@if ($nextUrl !== null)
			<li class="page-item"><a class="page-link" href="{{ $base }}{{ $nextUrl }}" rel="next">Next</a></li>
			@endif
		</ul>
	</nav>
	@endif
	</div>
	</div>
</main>
@endsection
