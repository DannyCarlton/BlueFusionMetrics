{{-- The invitation link's page (C8 Q1 A, Q2 A; default theme). Public:
     the link is the proof. Data:
       $valid      false: the link is unknown, expired or used; the page says
                   so ($dead) and nothing else (nothing tells an expired link
                   from a wrong one)
       $dead       the words for that
       $token      the link's secret (it is this page's own address)
       $name       their name; $loginName the login name chosen for them
       $errors     problems with the last attempt (list; empty at first)
       $minimum    the shortest password allowed
     Opening this page changes nothing (mail scanners open links). Choosing
     a password joins them and logs them in for this browser session. The
     hidden username field tells password managers which login it is for.
     No password is ever sent back into the form. --}}
@extends('layout')

@section('title', 'Choose your password')

@section('content')
<main class="boot auth">
	<h1>Welcome to {{ $siteBarName }}</h1>

	@if (!$valid)
	<p class="alert alert-danger" role="alert">{{ $dead }}</p>
	<p class="auth-links"><a href="{{ $base }}/login">Log in</a></p>
	@else
	<p>Hello {{ $name }}. Your login name is <strong>{{ $loginName }}</strong>. Choose a password to join.</p>

	@if ($errors !== [])
	<div class="alert alert-danger" role="alert">
		<p>That password cannot be used:</p>
		<ul>
		@foreach ($errors as $problem)
			<li>{{ $problem }}</li>
		@endforeach
		</ul>
	</div>
	@endif

	<form method="post" action="{{ $base }}/invite/{{ $token }}">
		@csrf
		<input type="text" name="username" autocomplete="username" value="{{ $loginName }}" readonly hidden>

		<div class="mb-3">
			<label class="form-label" for="new_password">Your password</label>
			<input class="form-control" id="new_password" name="new_password" type="password" autocomplete="new-password"
				minlength="{{ $minimum }}" maxlength="200" required data-password-toggle autofocus
				aria-describedby="new_password_hint">
			<p class="form-text" id="new_password_hint">At least {{ $minimum }} characters. Common passwords, and
				ones built from your name or login name, are refused.</p>
		</div>

		<div class="mb-3">
			<label class="form-label" for="new_password_confirm">The same password again</label>
			<input class="form-control" id="new_password_confirm" name="new_password_confirm" type="password"
				autocomplete="new-password" maxlength="200" required data-password-toggle>
		</div>

		<button type="submit" class="btn btn-primary">Join and log in</button>
	</form>
	@endif
</main>
@endsection
