{{-- An administrator changes someone's contact address (C8 Q12 A;
     default theme). users.manage and the Q7 rule (PeopleService checks).
     Data:
       $tab        'people'
       $p          the person: id, name, login, contact
       $verified   the address in use is confirmed
       $pending    an address waiting for its confirmation link, or null
       $mailOn     mail is set up (the link way can be chosen)
       $error      a refusal, or null; $fields box => its refusal
       $typed      the address typed, kept after a refusal
       $how        'send' or 'confirmed', the choice to show chosen
       $confirmFor how long a confirmation link works ("24 hours")
     Two choices, as bin/set-contact.php: a confirmation link (the normal
     way: a confirmed address keeps working until the link is used), or
     "Mark it confirmed" with the tick box. "Remove the address" is a
     third button. A confirmed old address is told: with Undo when the new
     mailbox confirms a link (B2's way), without Undo when this page marks
     a new one confirmed or removes it (C8 decision 13 A). --}}
@extends('layout')

@section('title', 'Contact address of ' . $p['name'])

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2>Contact address of {{ $p['name'] }}</h2>
	<p class="sub">
		@if ($p['contact'] === null)
		They have none.
		@else
		Now: {{ $p['contact'] }} ({{ $verified ? 'confirmed' : 'not confirmed' }}).
		@endif
		@if ($pending !== null)
		Waiting for confirmation: {{ $pending }}.
		@endif
	</p>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<form method="post" action="{{ $base }}/admin/people/{{ $p['id'] }}/contact" class="form-narrow">
		@csrf
		<div class="mb-3">
			<label class="form-label" for="pc-address">New address</label>
			<input class="form-control" id="pc-address" name="contact_email" type="email" value="{{ $typed }}" maxlength="190" autocomplete="off" autofocus>
			@isset ($fields['contact'])
			<p class="field-error">{{ $fields['contact'] }}</p>
			@endisset
		</div>

		<fieldset class="choices">
			<legend class="form-label">How it is checked</legend>
			<label class="form-check">
				<input class="form-check-input" type="radio" name="how" value="send" {{ $how !== 'confirmed' ? 'checked' : '' }} {{ $mailOn ? '' : 'disabled' }}>
				<span>Send a confirmation link{{ $mailOn ? '' : ' (not available: mail is not set up on this site)' }}</span>
			</label>
			<p class="hint">The normal way. The link works for {{ $confirmFor }}. Until it is used, a confirmed address they have keeps working.</p>
			<label class="form-check">
				<input class="form-check-input" type="radio" name="how" value="confirmed" {{ $how === 'confirmed' ? 'checked' : '' }}>
				<span>Mark it confirmed</span>
			</label>
			<label class="form-check">
				<input class="form-check-input" type="checkbox" name="vouched" value="1">
				<span>I have checked this address belongs to them</span>
			</label>
			@isset ($fields['vouched'])
			<p class="field-error">{{ $fields['vouched'] }}</p>
			@endisset
			@isset ($fields['how'])
			<p class="field-error">{{ $fields['how'] }}</p>
			@endisset
		</fieldset>

		<p class="hint">A confirmed address they had is told of the change. Marking an address confirmed, or removing it, sends that notice without an Undo link, so whoever holds the old mailbox cannot reverse it.</p>

		<p class="form-actions">
			<button type="submit" class="btn btn-primary" name="action" value="change">@icon('check-lg')Save the address</button>
			@if ($p['contact'] !== null || $pending !== null)
			<button type="submit" class="btn btn-danger" name="action" value="remove" formnovalidate>Remove the address</button>
			@endif
			<a class="btn-link-plain" href="{{ $base }}/admin/people/{{ $p['id'] }}">Cancel</a>
		</p>
		@if ($p['contact'] !== null)
		<p class="hint">Without an address, reset links cannot reach them.</p>
		@endif
	</form>
	</div>
	</div>
</main>
@endsection
