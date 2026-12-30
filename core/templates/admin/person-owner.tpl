{{-- Make Owner / Remove as Owner (C8 Q14 A; default theme). Owners
     only (PeopleService and RoleService check). Data:
       $tab    'people'
       $p      the person: id, name, login, owner
       $make   true: Make Owner; false: Remove as Owner
       $error  a refusal, or null
     The Owner's own current password is typed again; a wrong one counts
     toward the login lockout, as on the account pages. The last active
     Owner cannot be removed. --}}
@extends('layout')

@section('title', ($make ? 'Make Owner: ' : 'Remove as Owner: ') . $p['name'])

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2>{{ $make ? 'Make ' . $p['name'] . ' an Owner' : 'Remove ' . $p['name'] . ' as Owner' }}</h2>

	@if ($make)
	<p class="warning">An Owner can do everything on this site, including things no role gives: changing other Owners, every setting, every person. Only make someone an Owner whom you would hand the whole site.</p>
	@else
	<p class="sub">They keep their site roles and Limit; whatever those allow is what they may then do.</p>
	@endif

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<form method="post" action="{{ $base }}/admin/people/{{ $p['id'] }}/owner" class="form-narrow">
		@csrf
		<input type="hidden" name="owner" value="{{ $make ? '1' : '0' }}">
		<input type="text" name="username" autocomplete="username" value="{{ $currentUser->loginName }}" readonly hidden>
		<div class="mb-3">
			<label class="form-label" for="po-password">Your own current password</label>
			<input class="form-control" id="po-password" name="current_password" type="password" autocomplete="current-password" required data-password-toggle autofocus>
		</div>
		<p class="form-actions">
			<button type="submit" class="btn {{ $make ? 'btn-primary' : 'btn-danger' }}">{{ $make ? 'Make Owner' : 'Remove as Owner' }}</button>
			<a class="btn-link-plain" href="{{ $base }}/admin/people/{{ $p['id'] }}">Cancel</a>
		</p>
	</form>
	</div>
	</div>
</main>
@endsection
