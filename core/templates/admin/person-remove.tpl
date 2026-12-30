{{-- Remove personal details (C8 Q10 A, plan section 7; default theme).
     users.manage, the Q7 rule; PeopleService::removeDetails() checks it
     all again. Data:
       $tab          'people'
       $p            the person: id, login, name, active, owner, contact,
                     invited, removed, hasPassword
       $why          why it cannot be done now (no button), or null
       $error        a refusal after posting, or null; $fields['confirm']
       $newName      what they will be called ("Former member 12")
     A plain form; the name must be typed exactly. Cannot be undone. --}}
@extends('layout')

@section('title', 'Remove personal details')

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<p class="sub"><a href="{{ $base }}/admin/people/{{ $p['id'] }}">Back to {{ $p['name'] }}</a></p>
	<h2>Remove the personal details of {{ $p['name'] }}</h2>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<p class="warning">This cannot be undone. Afterwards this person can never log in or be switched on again.</p>

	<h3>What goes</h3>
	<ul>
		<li>Their name: everywhere it is shown, including the site log, they become <strong>{{ $newName }}</strong>.</li>
		<li>Their login name, password, passkeys, contact address and own time zone.</li>
		<li>Their logins, emailed links, known browsers, email choices, notifications and follows.</li>
		<li>"Responsible for" links, both ways; their site roles; their {{ bfm_label('project', false, true) }} memberships.</li>
		<li>Mail waiting to be sent to them, and the record of failed logins and reset requests under their login name.</li>
	</ul>

	<h3>What stays</h3>
	<ul>
		<li>Everything they made: {{ bfm_label('item', true, true) }}, {{ bfm_label('comment', true, true) }}, {{ bfm_label('discussion', true, true) }}, {{ bfm_label('file', true, true) }} and their versions, shown under {{ $newName }}.</li>
		<li>{{ bfm_label('item', true) }} assigned to them stay assigned to {{ $newName }} until someone changes them.</li>
		<li>The log's record of who did what, by number.</li>
		<li><strong>Text other people wrote is not changed.</strong> Any {{ bfm_label('comment', false, true) }} that says "@{{ $p['name'] }}, see page 4" keeps those words; the mention is no longer a link to them.</li>
	</ul>

	@if ($why !== null)
	<p class="alert alert-success" role="status">{{ $why }}</p>
	@else
	<form method="post" action="{{ $base }}/admin/people/{{ $p['id'] }}/remove" class="form-narrow">
		@csrf
		<div class="mb-3">
			<label class="form-label" for="pr-name">Type their name, <strong>{{ $p['name'] }}</strong>, to confirm</label>
			<input class="form-control" id="pr-name" name="confirm_name" type="text" value="" maxlength="100" required autocomplete="off" spellcheck="false">
			@isset ($fields['confirm'])
			<p class="field-error">{{ $fields['confirm'] }}</p>
			@endisset
		</div>
		<p class="form-actions">
			<button type="submit" class="btn btn-danger">Remove personal details</button>
			<a href="{{ $base }}/admin/people/{{ $p['id'] }}">Cancel</a>
		</p>
	</form>
	@endif
	</div>
	</div>
</main>
@endsection
