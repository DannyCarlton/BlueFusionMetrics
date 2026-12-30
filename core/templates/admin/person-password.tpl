{{-- Set a password for someone (C8 Q11 A, Q3 A; Q8 A for the person
     responsible; default theme). Two places use it:
       $area 'admin'    the People page (users.manage, the Q7 rule)
       $area 'account'  /account/acting-for, for someone I am responsible for
     Data:
       $tab      'people' or 'acting'
       $who      [id, name, login, how]
       $action   where the form posts (without the base); $back where Cancel goes
       $error    a refusal, or null
       $must     the "choose their own" box ticked
       $minimum  the shortest password allowed
     Typed once, with the show/hide toggle (password-field.js). Their
     logins end and they are told. The password is never sent back into
     the form. --}}
@extends('layout')

@section('title', 'Set a password for ' . $who['name'])

@section('content')
<main class="boot account">
	@if ($area === 'account')
	@include('title', ['titleIcon' => 'person-circle', 'titleWords' => 'Your account'])
	@include('account/nav')
	@else
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">
	@endif

	<h2>Set a password for {{ $who['name'] }}</h2>
	<p class="sub">Login name {{ $who['login'] }}.</p>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<form method="post" action="{{ $base }}{{ $action }}" class="form-narrow">
		@csrf
		<input type="text" name="username" autocomplete="off" value="{{ $who['login'] }}" readonly hidden>

		<div class="mb-3">
			<label class="form-label" for="sp-password">New password</label>
			<input class="form-control" id="sp-password" name="new_password" type="password" autocomplete="new-password"
				minlength="{{ $minimum }}" maxlength="200" required data-password-toggle autofocus
				aria-describedby="sp-password-hint">
			<p class="form-text" id="sp-password-hint">At least {{ $minimum }} characters. Common passwords, and ones built from their name or login name, are refused. Use the eye button to check what you typed.</p>
		</div>

		<input type="hidden" name="must_change" value="0">
		<label class="form-check">
			<input class="form-check-input" type="checkbox" name="must_change" value="1" {{ $must ? 'checked' : '' }}>
			<span>Ask them to choose their own password when they next log in</span>
		</label>
		<p class="hint">Untick it to keep knowing the password (a young child's, say).</p>

		<p class="warning">Every login of {{ $who['name'] }} ends now, and they are told by mail where mail can reach them.</p>

		<p class="form-actions">
			<button type="submit" class="btn btn-primary">Set the password</button>
			<a class="btn-link-plain" href="{{ $base }}{{ $back }}">Cancel</a>
		</p>
	</form>
	@if ($area !== 'account')
	</div>
	</div>
	@endif
</main>
@endsection
