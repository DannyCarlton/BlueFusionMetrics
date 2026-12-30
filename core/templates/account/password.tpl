{{-- Change password (default theme). Data:
       $tab        'password'
       $notice     message after a change, or null
       $errors     problems with the last attempt (list; empty on first view)
       $changedAt  when the password was last changed, formatted, or null
       $timezone   the time zone $changedAt is in
       $minimum    the shortest password allowed
       $forced     C8 (Q3 A, P-4 A): someone else set this password and asked
                   them to choose their own; every other page brings them
                   here until they do
     No password is ever sent back into the form. The hidden username field
     tells password managers which login the new password belongs to. --}}
@extends('layout')

@section('title', 'Change password')

@section('content')
<main class="boot account">
	@include('title', ['titleIcon' => 'person-circle', 'titleWords' => 'Your account'])
	@include('account/nav')

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif

	@if ($forced)
	<p class="warning" role="status">Choose your own password to go on. The one you have was set by someone else, so they know it. Type it as your current password, then choose a new one.</p>
	@endif

	@if ($errors !== [])
	<div class="alert alert-danger" role="alert">
		<p>The password was not changed:</p>
		<ul>
		@foreach ($errors as $problem)
			<li>{{ $problem }}</li>
		@endforeach
		</ul>
	</div>
	@endif

	<h2>Change password</h2>
	@if ($changedAt !== null)
	<p class="sub">Last changed {{ $changedAt }} ({{ $timezone }}).</p>
	@else
	<p class="sub">No change has been recorded yet.</p>
	@endif

	<form method="post" action="{{ $base }}/account/password" class="form-narrow">
		@csrf
		<input type="text" name="username" autocomplete="username" value="{{ $currentUser->loginName }}" readonly hidden>

		<div class="mb-3">
			<label class="form-label" for="current_password">Current password</label>
			<input class="form-control" id="current_password" name="current_password" type="password"
				autocomplete="current-password" required data-password-toggle>
		</div>

		<div class="mb-3">
			<label class="form-label" for="new_password">New password</label>
			<input class="form-control" id="new_password" name="new_password" type="password" autocomplete="new-password"
				minlength="{{ $minimum }}" maxlength="200" required data-password-toggle
				aria-describedby="new_password_hint">
			<p class="form-text" id="new_password_hint">At least {{ $minimum }} characters. Common passwords, and
				ones built from your name or login name, are refused.</p>
		</div>

		<div class="mb-3">
			<label class="form-label" for="new_password_confirm">New password again</label>
			<input class="form-control" id="new_password_confirm" name="new_password_confirm" type="password"
				autocomplete="new-password" maxlength="200" required data-password-toggle>
		</div>

		<p class="warning">Changing your password logs you out on every other device and browser.</p>

		<button type="submit" class="btn btn-primary">Change password</button>
	</form>
</main>
@endsection
