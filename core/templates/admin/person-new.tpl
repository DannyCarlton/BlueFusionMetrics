{{-- Add a person (C8 Q1 A, Q3 A, Q4 A, P-3 A, P-5 A; plan section 5;
     default theme). users.manage only (PeopleService checks). Data:
       $tab          'people'
       $error        a refusal, or null (nothing was saved)
       $fields       box => its refusal: name, login, contact, how,
                     password, site_roles, limit, projects
       $typed        what was typed: name, login, contact, how ('invite' or
                     'typed'), must (the Q3 box), roles, limit, projects
                     (project id => role id)
       $mailOn       mail is set up: the invitation way can be chosen
       $giveRoles    roles.manage: site roles and the Limit are shown
       $siteRoles    [id, name, key]; $tickedRoles id => true
       $limits       [id, name, key]; $limitId the one chosen
       $projects     [id, name, depth]: where the adder may manage members
       $projectRoles [id, name]; $defaultRole the first (shown chosen)
       $minimum      the shortest password allowed
       $inviteFor    how long an invitation works ("7 days")

     Works without script. people-new.js fills the login name from the
     contact address while the login box has not been typed in (P-5 A: the
     administrator chooses it; the address is only the starting value),
     and hides the password box while "Send them an invitation" is chosen.
     The password is never sent back into the form. --}}
@extends('layout')

@section('title', 'Add a person')

@section('scripts')
<script src="{{ bfm_asset($base, 'js/people-new.js') }}" defer></script>
@endsection

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2>Add a person</h2>
	<p class="sub"><a href="{{ $base }}/admin/people">Back to People</a></p>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<form method="post" action="{{ $base }}/admin/people/new" class="form-narrow" data-people-new>
		@csrf
		<div class="mb-3">
			<label class="form-label" for="pn-name">Name</label>
			<input class="form-control" id="pn-name" name="display_name" type="text" value="{{ $typed['name'] }}" maxlength="100" required autofocus>
			@isset ($fields['name'])
			<p class="field-error">{{ $fields['name'] }}</p>
			@endisset
		</div>

		<div class="mb-3">
			<label class="form-label" for="pn-contact">Contact address</label>
			<input class="form-control" id="pn-contact" name="contact_email" type="email" value="{{ $typed['contact'] }}" maxlength="190" autocomplete="off" aria-describedby="pn-contact-help" data-contact>
			@isset ($fields['contact'])
			<p class="field-error">{{ $fields['contact'] }}</p>
			@endisset
			<p class="form-text" id="pn-contact-help">Where invitations, reset links and notices go. Leave it empty for someone with no mail (a young child, say).</p>
		</div>

		<div class="mb-3">
			<label class="form-label" for="pn-login">Login name</label>
			<input class="form-control" id="pn-login" name="login_name" type="text" value="{{ $typed['login'] }}" maxlength="190" required autocomplete="off" aria-describedby="pn-login-help" data-login>
			@isset ($fields['login'])
			<p class="field-error">{{ $fields['login'] }}</p>
			@endisset
			<p class="form-text" id="pn-login-help">What they type to log in. It looks like an email address but need not be a real mailbox (anna@carlton.home). Starts as the contact address; change it if you like.</p>
		</div>

		<fieldset class="choices">
			<legend class="form-label">How they log in</legend>
			<label class="form-check">
				<input class="form-check-input" type="radio" name="how" value="invite" {{ $typed['how'] === 'invite' ? 'checked' : '' }} {{ $mailOn ? '' : 'disabled' }} data-how>
				<span>Send them an invitation{{ $mailOn ? '' : ' (not available: mail is not set up on this site)' }}</span>
			</label>
			<p class="hint">They choose their own password from a link sent to their contact address. The link works for {{ $inviteFor }}.</p>
			<label class="form-check">
				<input class="form-check-input" type="radio" name="how" value="typed" {{ $typed['how'] === 'typed' ? 'checked' : '' }} data-how>
				<span>Type a starting password</span>
			</label>
			@isset ($fields['how'])
			<p class="field-error">{{ $fields['how'] }}</p>
			@endisset

			{{-- The tick box sits outside .field so it lays out like every other
			     .choice in the fieldset (C8 Part 4 browser check). --}}
			<div data-typed-only>
				<div class="mb-3">
					<label class="form-label" for="pn-password">Starting password</label>
					<input class="form-control" id="pn-password" name="password" type="password" autocomplete="new-password" minlength="{{ $minimum }}" maxlength="200" data-password-toggle aria-describedby="pn-password-help">
					@isset ($fields['password'])
					<p class="field-error">{{ $fields['password'] }}</p>
					@endisset
					<p class="form-text" id="pn-password-help">At least {{ $minimum }} characters. Not built from their name or login name. Used only with "Type a starting password".</p>
				</div>
				<input type="hidden" name="must_change" value="0">
				<label class="form-check">
					<input class="form-check-input" type="checkbox" name="must_change" value="1" {{ $typed['must'] ? 'checked' : '' }}>
					<span>Ask them to choose their own password when they first log in</span>
				</label>
				<p class="hint">Untick it for a child whose parent keeps the password.</p>
			</div>
		</fieldset>

		@if ($giveRoles)
		<fieldset class="choices">
			<legend class="form-label">Site roles (any number; their rights add together)</legend>
			<input type="hidden" name="roles_shown" value="1">
			@foreach ($siteRoles as $r)
			<label class="form-check">
				<input class="form-check-input" type="checkbox" name="site_roles[]" value="{{ $r['id'] }}" {{ isset($tickedRoles[$r['id']]) ? 'checked' : '' }}>
				<span>{{ $r['name'] }}</span>
			</label>
			@endforeach
			@isset ($fields['site_roles'])
			<p class="field-error">{{ $fields['site_roles'] }}</p>
			@endisset
		</fieldset>
		<div class="mb-3">
			<label class="form-label" for="pn-limit">Limit (the most they may ever do inside any {{ bfm_label('project', false, true) }})</label>
			<select class="form-select" id="pn-limit" name="limit">
				@foreach ($limits as $l)
				<option value="{{ $l['id'] }}" {{ $l['id'] === $limitId ? 'selected' : '' }}>{{ $l['name'] }}</option>
				@endforeach
			</select>
			@isset ($fields['limit'])
			<p class="field-error">{{ $fields['limit'] }}</p>
			@endisset
		</div>
		@else
		<p class="hint">They start with site role Member and Limit Full. Someone who can manage roles can change this.</p> {{-- word: the site role's name --}}
		@isset ($fields['limit'])
		<p class="field-error">{{ $fields['limit'] }}</p>
		@endisset
		@endif

		<fieldset class="choices">
			<legend class="form-label">Add to {{ bfm_label('project', true, true) }}</legend>
			@if ($projects === [])
			<p class="hint">There are no {{ bfm_label('project', true, true) }} where you can add {{ bfm_label('member', true, true) }}. You can add them later from the {{ bfm_label('member', true) }} tab of each {{ bfm_label('project', false, true) }}.</p>
			@else
			<p class="hint">Optional. Tick each {{ bfm_label('project', false, true) }} and choose their role there.</p>
			@foreach ($projects as $pr)
			<div class="mb-3 project-pick">
				<label class="form-check">
					<input class="form-check-input" type="checkbox" name="add_project[]" value="{{ $pr['id'] }}" {{ isset($typed['projects'][$pr['id']]) ? 'checked' : '' }}>
					<span>{{ str_repeat('· ', $pr['depth']) }}{{ $pr['name'] }}</span>
				</label>
				<label class="visually-hidden" for="pn-role-{{ $pr['id'] }}">Role in {{ $pr['name'] }}</label>
				<select class="form-select" id="pn-role-{{ $pr['id'] }}" name="project_role[{{ $pr['id'] }}]">
					@foreach ($projectRoles as $pro)
					<option value="{{ $pro['id'] }}" {{ ($typed['projects'][$pr['id']] ?? $defaultRole) === $pro['id'] ? 'selected' : '' }}>{{ $pro['name'] }}</option>
					@endforeach
				</select>
			</div>
			@endforeach
			@endif
			@isset ($fields['projects'])
			<p class="field-error">{{ $fields['projects'] }}</p>
			@endisset
		</fieldset>

		<p class="form-actions">
			<button type="submit" class="btn btn-primary" data-tour="person-add">@icon('plus-lg')Add</button>
			<a class="btn-link-plain" href="{{ $base }}/admin/people">Cancel</a>
		</p>
	</form>
	</div>
	</div>
</main>
@endsection
