{{-- Undo a contact-address change from the old address's emailed link
     (default theme, B2 step 8, I4 step 4, Q-S3 C). Data:
       $state      'form' the link is live: what Undo does + new password
                   'dead' unknown, expired or used ($dead)
                   'done' undone: the answer to the POST itself
       $dead       the words for 'dead'
       $token      the link's secret (it is this page's own address)
       $address    the address Undo puts back ('form' only)
       $loginName  the login it belongs to ('form' only)
       $errors     problems with the last attempt (list; empty on first view)
       $minimum    the shortest password allowed
       $passkeys   'done' only: list of [label, added], every passkey on the
                   login. Undo does not remove them (Q-S3 C), so they are
                   shown with the warning.

     Whoever made the change knew the password, so Undo replaces it: the
     form asks for a new one. Opening the page changes nothing; only the
     POST does. No password is ever sent back into the form. --}}
@extends('layout')

@section('title', 'Undo the contact-address change')

@section('content')
<main class="boot auth">
	<h1>Undo the change</h1>

	@if ($state === 'done')
	<p class="alert alert-success" role="status">Done. Your contact address has been put back, your new password
		is set, and every login on every device has ended.</p>

	@if ($passkeys === [])
	<p>Your login has no passkeys.</p>
	<p class="auth-links"><a href="{{ $base }}/login">Log in with your new password</a></p>
	@else
	<div class="alert alert-danger" role="alert">
		<p><strong>Check your passkeys.</strong> Undo does not remove them. Whoever changed your address
			knew your password, so they could have added a passkey, and a passkey logs in without the
			password. One you do not recognize still works until you remove it.</p>
	</div>
	<ul class="passkey-review">
		@foreach ($passkeys as $passkey)
		<li><strong>{{ $passkey['label'] }}</strong>, added {{ $passkey['added'] }}</li>
		@endforeach
	</ul>
	<p class="auth-links"><a href="{{ $base }}/login?return=%2Faccount%2Fpasskeys">Log in and review your passkeys</a></p>
	@endif

	@elseif ($state === 'dead')
	<p class="alert alert-danger" role="alert">{{ $dead }}</p>
	<p class="auth-links"><a href="{{ $base }}/login">Log in</a></p>
	@else

	@if ($errors !== [])
	<div class="alert alert-danger" role="alert">
		<p>Nothing was changed:</p>
		<ul>
		@foreach ($errors as $problem)
			<li>{{ $problem }}</li>
		@endforeach
		</ul>
	</div>
	@endif

	<p>This puts <strong>{{ $address }}</strong> back as the contact address for the login
		<strong>{{ $loginName }}</strong>.</p>
	<p class="warning">Whoever changed it knew your password, so you must choose a new one. Every
		login on every device and browser is ended, this one included. Passkeys are not removed:
		the next page lists them so you can check.</p>

	<form method="post" action="{{ $base }}/contact/undo/{{ $token }}">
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

		<button type="submit" class="btn btn-primary">@icon('arrow-counterclockwise')Undo the change and set this password</button>
	</form>
	@endif
</main>
@endsection
