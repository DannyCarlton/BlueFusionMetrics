{{-- Passkeys (default theme). Data:
       $tab       'passkeys'
       $notice    message after an action, or null
       $error     message when a rename was refused, or null
       $passkeys  list of [id, label, created, lastUsed], oldest first
       $timezone  the time zone the times are in

     Rename and Remove are plain POST forms. Adding needs a browser that can
     make passkeys, with script on: the "Add a passkey" form is hidden in the
     markup, and passkey.js shows it (and hides the "cannot add" note) only
     where it can work. Its action is the options call, which needs the
     current password (Q-P2 A); passkey.js then runs the device prompt and
     sends the result to data-add-url. The hidden username field tells
     password managers which login the password belongs to. --}}
@extends('layout')

@section('title', 'Your passkeys')

@section('scripts')
<script src="{{ bfm_asset($base, 'js/passkey.js') }}" defer></script>
@endsection

@section('content')
<main class="boot account">
	@include('title', ['titleIcon' => 'person-circle', 'titleWords' => 'Your account'])
	@include('account/nav')

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif

	@if ($error !== null)
	<p class="alert alert-danger" role="alert">{{ $error }}</p>
	@endif

	<h2>Passkeys</h2>
	<p class="sub">A passkey logs you in with your device's fingerprint, face or PIN instead of your
		password. Each one works only at the address it was made on. Times are in {{ $timezone }}.</p>

	@if ($passkeys === [])
	<p>You have no passkeys yet.</p>
	@else
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">Name</th>
					<th scope="col">Added</th>
					<th scope="col">Last used</th>
					<th scope="col"><span class="visually-hidden">Action</span></th>
				</tr>
			</thead>
			<tbody>
			@foreach ($passkeys as $passkey)
				<tr>
					<td>
						<form method="post" action="{{ $base }}/account/passkeys/{{ $passkey['id'] }}/rename" class="rename">
							@csrf
							<label class="visually-hidden" for="label-{{ $passkey['id'] }}">Name</label>
							<input class="form-control form-control-sm" id="label-{{ $passkey['id'] }}" name="label" type="text" maxlength="100"
								required value="{{ $passkey['label'] }}">
							<button type="submit" class="btn btn-secondary btn-sm">@icon('pencil')Rename</button>
						</form>
					</td>
					<td>{{ $passkey['created'] }}</td>
					<td>{{ $passkey['lastUsed'] }}</td>
					<td class="actions">
						<form method="post" action="{{ $base }}/account/passkeys/{{ $passkey['id'] }}/delete" class="inline">
							@csrf
							<button type="submit" class="btn btn-secondary btn-sm">Remove</button>
						</form>
					</td>
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>
	<p class="hint">Removing a passkey here stops it working on this site. Your device keeps its copy
		until you delete it there.</p>
	@endif

	<h2>Add a passkey</h2>
	<p class="alert alert-warning" data-passkey-unsupported>This browser cannot make passkeys, or JavaScript is
		switched off. Try a current browser on your phone or computer.</p>

	<form method="post" action="{{ $base }}/account/passkeys/options" class="form-narrow" data-passkey-add
		data-add-url="{{ $base }}/account/passkeys" hidden>
		@csrf
		<input type="text" name="username" autocomplete="username" value="{{ $currentUser->loginName }}" readonly hidden>
		<p class="alert alert-danger" role="alert" data-passkey-error hidden></p>

		<div class="mb-3">
			<label class="form-label" for="passkey_password">Current password</label>
			<input class="form-control" id="passkey_password" name="password" type="password"
				autocomplete="current-password" required data-password-toggle>
		</div>

		<div class="mb-3">
			<label class="form-label" for="passkey_label">Name for this passkey (optional)</label>
			<input class="form-control" id="passkey_label" name="label" type="text" maxlength="100"
				aria-describedby="passkey_label_hint">
			<p class="form-text" id="passkey_label_hint">For example "Phone" or "Work laptop". Left blank,
				the browser's name is used.</p>
		</div>

		<button type="submit" class="btn btn-primary">@icon('plus-lg')Add passkey</button>
	</form>
</main>
@endsection
