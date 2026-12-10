{{-- Password reset request (default theme, B2 step 7). Data:
       $available    false when the site cannot send mail
       $unavailable  the words to show then
       $loginName    what was typed last time ('' on first view)
       $error        why the last request was refused, or null
       $result       what happened to an accepted request, or null; shown
                     in place of the form

     form-send.js (P-1 B*) sends the form in the background and puts the
     server's answer in [data-send-area]'s place, or its refusal in
     [data-send-error]. Without script the form posts normally and this page
     comes back with $result or $error filled in. --}}
@extends('layout')

@section('title', 'Reset your password')

@section('scripts')
<script src="{{ bfm_asset($base, 'js/form-send.js') }}" defer></script>
@endsection

@section('content')
<main class="boot auth">
	<h1>Reset your password</h1>

	@if (!$available)
	<p class="alert alert-danger" role="alert">{{ $unavailable }}</p>
	@elseif ($result !== null)
	<p class="alert alert-success" role="status">{{ $result }}</p>
	@else
	<div data-send-area>
		<p class="sub">Enter your login name. A link to set a new password will be sent to your
			confirmed contact address.</p>

		<p class="alert alert-danger" role="alert" data-send-error {{ $error === null ? 'hidden' : '' }}>{{ $error ?? '' }}</p>

		<form method="post" action="{{ $base }}/password/reset" data-send-form
			data-sending="Sending the reset link...">
			@csrf
			<div class="mb-3">
				<label class="form-label" for="login_name">Login name</label>
				<input class="form-control" id="login_name" name="login_name" type="text" inputmode="email"
					autocomplete="username" autocapitalize="none" spellcheck="false"
					maxlength="190" required value="{{ $loginName }}" autofocus>
			</div>

			<button type="submit" class="btn btn-primary">Send reset link</button>
		</form>
	</div>
	@endif

	<p class="auth-links"><a href="{{ $base }}/login">Back to log in</a></p>
</main>
@endsection
