{{-- Login page (default theme). Data:
       $loginName  what was typed last time ('' on first view)
       $error      message from the last attempt, or null
       $notice     after a completed password reset (B2), or null
       $return     where to go after logging in (already checked; "/" if none)
       $choices    login lengths: list of [value, label, note]
       $length     the choice to show selected
       $origins    the addresses the site takes forms from, its own first
     The password is never sent back into the form.

     The [data-site-address] line (Danny 12-30): site-address.js shows it when
     the browser has the site open at an address that is none of $origins
     (http:// for an https:// site), where the login would be refused. Only
     the browser knows: behind some hosts' proxies every request looks like
     http:// to the site.

     Passkey login (P-4 A): the empty, hidden [data-passkey-login] box is
     filled and shown by passkey.js only in a browser that can use passkeys,
     so no dead button ever appears. It reads this form's length choice,
     return path and form secret.

     "Forgot your password?" (B2 step 7) always shows; the reset page
     itself says when mail is not set up. --}}
@extends('layout')

@section('title', 'Log in')

@section('scripts')
<script src="{{ bfm_asset($base, 'js/site-address.js') }}" defer></script>
<script src="{{ bfm_asset($base, 'js/passkey.js') }}" defer></script>
@endsection

@section('content')
<main class="boot auth">
	<h1>Log in</h1>

	@if (($origins ?? []) !== [])
	<p class="alert alert-warning" role="alert" data-site-address="{{ implode(' ', $origins) }}" hidden>This site's address is {{ $origins[0] }}, and you have it open at another one. Logging in works only at its own address: <a href="{{ $origins[0] }}{{ $base }}/login">open {{ $origins[0] }}{{ $base }}/login</a>.</p>
	@endif

	@if ($error !== null)
	<p class="alert alert-danger" role="alert">{{ $error }}</p>
	@endif

	@if (($notice ?? null) !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif

	<form method="post" action="{{ $base }}/login" id="login-form">
		@csrf
		<input type="hidden" name="return" value="{{ $return }}">

		<div class="mb-3">
			<label class="form-label" for="login_name">Login name</label>
			<input class="form-control" id="login_name" name="login_name" type="text" inputmode="email"
				autocomplete="username" autocapitalize="none" spellcheck="false"
				maxlength="190" required value="{{ $loginName }}" {{ $loginName === '' ? 'autofocus' : '' }}>
		</div>

		<div class="mb-3">
			<label class="form-label" for="password">Password</label>
			<input class="form-control" id="password" name="password" type="password" autocomplete="current-password"
				required data-password-toggle {{ $loginName !== '' ? 'autofocus' : '' }}>
		</div>

		<fieldset class="mb-3">
			<legend class="form-label">Keep me logged in</legend>
			@foreach ($choices as $choice)
			<label class="form-check">
				<input class="form-check-input" type="radio" name="length" value="{{ $choice['value'] }}" {{ $choice['value'] === $length ? 'checked' : '' }}>
				<span>{{ $choice['label'] }}</span>
				@if ($choice['note'] !== '')
				<span class="form-text d-block">{{ $choice['note'] }}</span>
				@endif
			</label>
			@endforeach
		</fieldset>

		<button type="submit" class="btn btn-primary">Log in</button>
	</form>

	<p class="auth-links"><a href="{{ $base }}/password/reset">Forgot your password?</a></p>

	<div class="passkey-login" data-passkey-login data-form="login-form"
		data-options-url="{{ $base }}/login/passkey/options" data-login-url="{{ $base }}/login/passkey" hidden>
		<p class="alert alert-danger" role="alert" data-passkey-error hidden></p>
	</div>
</main>
@endsection
