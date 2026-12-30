{{-- Contact address (default theme, B2 step 8). Data:
       $tab       'contact'
       $notice    message after an action (?done=), or null
       $error     why the last action was refused, or null
       $email     the address in use, or null
       $verified  whether it is confirmed
       $pending   a requested new address waiting for its link, or null
       $mailOn    false when the site cannot send mail
       $notSetUp  the words for that
       $value     what the new-address field shows: the refused value, else ''

     Changing or removing the address needs the current password. With a
     confirmed address, a new one is used only once its link is clicked;
     until then mail keeps going to the confirmed one.

     form-send.js (P-1 B*) sends the change and Resend forms in the
     background; the server sends the mail in that request and answers with
     where to go next, or a refusal for [data-send-error]. Without script the
     forms post normally. Everything below the heading sits in one
     [data-send-area] so every form shares the one error box. --}}
@extends('layout')

@section('title', 'Contact address')

@section('scripts')
<script src="{{ bfm_asset($base, 'js/form-send.js') }}" defer></script>
@endsection

@section('content')
<main class="boot account">
	@include('title', ['titleIcon' => 'person-circle', 'titleWords' => 'Your account'])
	@include('account/nav')

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif

	<h2>Contact address</h2>
	<p class="sub">Where this site sends you email, such as password-reset links. Your login
		name is never used for email.</p>

	<div data-send-area>
	<p class="alert alert-danger" role="alert" data-send-error {{ $error === null ? 'hidden' : '' }}>{{ $error ?? '' }}</p>

	@if ($email !== null)
	<p class="current-value">
		<span>{{ $email }}</span>
		@if ($verified)
		<span class="badge text-bg-success">Confirmed</span>
		@else
		<span class="badge text-bg-warning">Not confirmed</span>
		@endif
	</p>
	@if (!$verified && $pending === null)
	@if ($mailOn)
	<p class="hint">Password reset by email works only with a confirmed address.</p>
	<form method="post" action="{{ $base }}/account/contact/resend" class="form-actions" data-send-form
		data-sending="Sending the confirmation link...">
		@csrf
		<button type="submit" class="btn btn-secondary btn-sm">Send confirmation link</button>
	</form>
	@else
	<p class="hint">{{ $notSetUp }}</p>
	@endif
	@endif
	@else
	<p class="current-value">No contact address is set.</p>
	@endif

	@if ($pending !== null)
	<div class="alert alert-warning pending-contact">
		<p>Waiting for confirmation: <strong>{{ $pending }}</strong> (link sent). Until it is
			confirmed, mail keeps going to {{ $email }}.</p>
		<div class="pending-actions">
			<form method="post" action="{{ $base }}/account/contact/resend" class="inline" data-send-form
				data-sending="Sending the confirmation link...">
				@csrf
				<button type="submit" class="btn btn-secondary btn-sm">Resend</button>
			</form>
			<form method="post" action="{{ $base }}/account/contact/cancel" class="inline">
				@csrf
				<button type="submit" class="btn btn-secondary btn-sm">Cancel the change</button>
			</form>
		</div>
	</div>
	@endif

	<form method="post" action="{{ $base }}/account/contact" class="form-narrow" data-send-form
		data-sending="Saving and sending the confirmation link...">
		@csrf
		<input type="hidden" name="action" value="save">
		<input type="text" name="username" autocomplete="username" value="{{ $currentUser->loginName }}" readonly hidden>

		<div class="mb-3">
			<label class="form-label" for="contact_email">{{ $email === null ? 'Contact address' : 'Change it to' }}</label>
			<input class="form-control" id="contact_email" name="contact_email" type="email" autocomplete="email"
				maxlength="190" required value="{{ $value }}">
			@if ($email !== null && $verified)
			<p class="form-text">The new address is used only after you click the link sent to it.</p>
			@endif
		</div>

		<div class="mb-3">
			<label class="form-label" for="current_password">Current password</label>
			<input class="form-control" id="current_password" name="current_password" type="password"
				autocomplete="current-password" required data-password-toggle aria-describedby="current_password_hint">
			<p class="form-text" id="current_password_hint">Needed because this address is where password-reset links go.</p>
		</div>

		<button type="submit" class="btn btn-primary">@icon('check-lg')Save</button>
	</form>

	@if ($email !== null)
	<details class="remove-contact">
		<summary>Remove the contact address</summary>
		<form method="post" action="{{ $base }}/account/contact" class="form-narrow">
			@csrf
			<input type="hidden" name="action" value="clear">
			<input type="text" name="username" autocomplete="username" value="{{ $currentUser->loginName }}" readonly hidden>

			<div class="mb-3">
				<label class="form-label" for="remove_password">Current password</label>
				<input class="form-control" id="remove_password" name="current_password" type="password"
					autocomplete="current-password" required data-password-toggle>
			</div>

			<p class="warning">Without a contact address, password reset by email stops working for this login.</p>

			<button type="submit" class="btn btn-secondary btn-sm">Remove the contact address</button>
		</form>
	</details>
	@endif
	</div>
</main>
@endsection
