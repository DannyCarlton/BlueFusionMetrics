{{-- Set a new password from a reset link (default theme, B2 step 7). Data:
       $valid      false: the link is unknown, expired or used; the page says
                   so ($dead) and offers a new request instead of the form
       $dead       the words for that
       $token      the link's secret (it is this page's own address)
       $loginName  the login the link belongs to
       $errors     problems with the last attempt (list; empty on first view)
       $minimum    the shortest password allowed

     Opening this page never uses the link up (mail scanners open links);
     only a successful POST does. The hidden username field tells password
     managers which login the new password belongs to. No password is ever
     sent back into the form. --}}
@extends('layout')

@section('title', 'Set a new password')

@section('content')
<main class="boot auth">
	<h1>Set a new password</h1>

	@if (!$valid)
	<p class="alert alert-danger" role="alert">{{ $dead }}</p>
	<p class="auth-links"><a href="{{ $base }}/password/reset">Ask for a new reset link</a></p>
	@else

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

	<form method="post" action="{{ $base }}/password/reset/{{ $token }}">
		@csrf
		<input type="text" name="username" autocomplete="username" value="{{ $loginName }}" readonly hidden>

		<div class="mb-3">
			<label class="form-label" for="new_password">New password</label>
			<input class="form-control" id="new_password" name="new_password" type="password" autocomplete="new-password"
				minlength="{{ $minimum }}" maxlength="200" required data-password-toggle autofocus
				aria-describedby="new_password_hint">
			<p class="form-text" id="new_password_hint">At least {{ $minimum }} characters. Common passwords, and
				ones built from your name or login name, are refused.</p>
		</div>

		<div class="mb-3">
			<label class="form-label" for="new_password_confirm">New password again</label>
			<input class="form-control" id="new_password_confirm" name="new_password_confirm" type="password"
				autocomplete="new-password" maxlength="200" required data-password-toggle>
		</div>

		<p class="warning">Setting a new password logs you out on every device and browser, this one included.</p>

		<button type="submit" class="btn btn-primary">Set new password</button>
	</form>
	@endif
</main>
@endsection
