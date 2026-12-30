{{-- A person's page (C8 Q6 A, plan section 6; default theme).
     users.manage only (PeopleService checks every button again). Data:
       $tab          'people'
       $notice       message after a change, or null
       $error        a refusal, or null; $fields box => its refusal
       $nameBox $loginBox  the Details boxes (what was typed, after a
                     refusal)
       $p            the person: id, login, name, active, owner, contact,
                     invited, removed, hasPassword
       $d            PeopleService::person(): state, details (verified,
                     pending, mustChange, ...), siteRoles, limit, projects
                     [id, name, role, inherited], hidden (projects not
                     named), responsibleFor / responsiblePeople [id, name,
                     copies], self, viewerOwner, mayChange, canRoles,
                     mailOn, email [rows [name, choice, security],
                     reachable, why, summaryHour]
       $stateWords $createdText $lastText $pwText $inviteText (or null)
       $logins       [device, ip, method, startedText, seenText]
       $passkeys     [id, label, addedText, usedText]
       $forChoices   people this person could be made responsible for
       $byChoices    people who could be made responsible for this person
       $zone         the reader's zone (every time here is in it)
       $canAct       the reader may change this person (the Q7 rule: an
                     Owner only by an Owner) and their details are not
                     removed
     Every button is a plain form. Hiding a button is a courtesy: the
     service refuses what the reader may not do. --}}
@extends('layout')

@section('title', $p['name'])

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<p class="sub"><a href="{{ $base }}/admin/people">Back to People</a></p>
	<h2>{{ $p['name'] }}
		@if ($p['owner'])
		<span class="badge text-bg-success">Owner</span>
		@endif
		<span class="badge {{ $d['state'] === 'active' ? 'text-bg-success' : 'text-bg-secondary' }}">{{ $stateWords }}</span>
	</h2>

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif
	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif
	@if (!$d['mayChange'])
	<p class="warning">{{ $p['name'] }} is an Owner. Only an Owner can change an Owner.</p>
	@endif
	@if ($d['self'])
	<p class="hint">This is you. Your own password, contact address, logins and passkeys are on <a href="{{ $base }}/account">your account pages</a>.</p>
	@endif

	{{-- ========================================================= Details --}}
	<h3>Details</h3>
	<dl class="facts">
		<dt>Contact address</dt>
		<dd>
			@if ($p['contact'] === null)
			None.
			@else
			{{ $p['contact'] }} <span class="detail">{{ ($d['details']['verified'] ?? false) ? 'confirmed' : 'not confirmed' }}</span>
			@endif
			@if (($d['details']['pending'] ?? null) !== null)
			<br><span class="detail">Waiting for confirmation: {{ $d['details']['pending'] }}</span>
			@endif
			@if ($canAct && !$d['self'])
			<a href="{{ $base }}/admin/people/{{ $p['id'] }}/contact">Change</a>
			@endif
		</dd>
		<dt>Added</dt>
		<dd>{{ $createdText }}</dd>
		<dt>Last login</dt>
		<dd>{{ $lastText }}</dd>
	</dl>
	<p class="hint">Times are in {{ $zone }}.</p>

	@if ($canAct)
	<form method="post" action="{{ $base }}/admin/people/{{ $p['id'] }}/details" class="form-narrow">
		@csrf
		<div class="mb-3">
			<label class="form-label" for="pd-name">Name</label>
			<input class="form-control" id="pd-name" name="display_name" type="text" value="{{ $nameBox }}" maxlength="100" required>
			@isset ($fields['name'])
			<p class="field-error">{{ $fields['name'] }}</p>
			@endisset
		</div>
		<div class="mb-3">
			<label class="form-label" for="pd-login">Login name</label>
			<input class="form-control" id="pd-login" name="login_name" type="text" value="{{ $loginBox }}" maxlength="190" required {{ $d['self'] ? 'readonly' : '' }} aria-describedby="pd-login-help">
			@isset ($fields['login'])
			<p class="field-error">{{ $fields['login'] }}</p>
			@endisset
			<p class="form-text" id="pd-login-help">{{ $d['self'] ? 'You cannot change your own login name here.' : 'Changing it changes what they type to log in; tell them.' }}</p>
		</div>
		<p class="form-actions"><button type="submit" class="btn btn-secondary btn-sm">@icon('check-lg')Save name and login name</button></p>
	</form>

	@if (!$d['self'])
	<div class="form-actions">
		@if ($p['active'])
		<form method="post" action="{{ $base }}/admin/people/{{ $p['id'] }}/switch-off" class="inline">
			@csrf
			<button type="submit" class="btn btn-danger">Switch off</button>
		</form>
		<span class="hint">Ends every login of theirs at once and stops their mail. Nothing of theirs is deleted; Switch on undoes it.</span>
		@else
		<form method="post" action="{{ $base }}/admin/people/{{ $p['id'] }}/switch-on" class="inline">
			@csrf
			<button type="submit" class="btn btn-secondary btn-sm">Switch on</button>
		</form>
		@if (!$p['owner'])
		<a href="{{ $base }}/admin/people/{{ $p['id'] }}/remove" class="btn btn-danger">Remove personal details</a>
		<span class="hint">For someone who has left for good and asked to be forgotten. Their work stays, under "Former member {{ $p['id'] }}".</span> {{-- word: the stored name a forgotten person is given --}}
		@endif
		@endif
	</div>
	@endif
	@endif

	{{-- ===================================================== Logging in --}}
	<h3>Logging in</h3>
	@if ($d['state'] === 'invited')
	<p>Invited, not yet joined.
		{{ $inviteText !== null ? 'Their invitation link works until ' . $inviteText . '.' : ($d['inviteMade'] ? 'Their invitation link has run out.' : 'No invitation sent yet.') }}</p>
	@if ($canAct)
	<form method="post" action="{{ $base }}/admin/people/{{ $p['id'] }}/invite-again" class="inline">
		@csrf
		<button type="submit" class="btn btn-secondary btn-sm" {{ $d['mailOn'] && $p['contact'] !== null ? '' : 'disabled' }}>Send again</button>
	</form>
	<span class="hint">A new link; the old one stops working.{{ $d['mailOn'] ? '' : ' Mail is not set up on this site.' }}</span>
	@endif
	@else
	<dl class="facts">
		<dt>Password last changed</dt>
		<dd>{{ $pwText }}{{ ($d['details']['mustChange'] ?? false) ? ' (they will be asked to choose their own at their next login)' : '' }}</dd>
	</dl>
	@endif

	@if ($canAct && !$d['self'] && !$p['removed'])
	<div class="form-actions">
		<a class="btn btn-secondary btn-sm" href="{{ $base }}/admin/people/{{ $p['id'] }}/password">Set a password</a>
		@if ($p['hasPassword'])
		<form method="post" action="{{ $base }}/admin/people/{{ $p['id'] }}/reset-link" class="inline">
			@csrf
			<button type="submit" class="btn btn-secondary btn-sm" {{ $d['mailOn'] && ($d['details']['verified'] ?? false) ? '' : 'disabled' }}>Send a reset link</button>
		</form>
		@endif
	</div>
	@if ($p['hasPassword'] && !($d['mailOn'] && ($d['details']['verified'] ?? false)))
	<p class="hint">A reset link goes only to a confirmed contact address{{ $d['mailOn'] ? '' : ', and mail is not set up on this site' }}.</p>
	@endif
	@endif

	<h4>Their logins</h4>
	@if ($logins === [])
	<p class="current-value">None running.</p>
	@else
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">Device</th>
					<th scope="col">Address</th>
					<th scope="col">By</th>
					<th scope="col">Started</th>
					<th scope="col">Last seen</th>
				</tr>
			</thead>
			<tbody>
			@foreach ($logins as $l)
				<tr>
					<td>{{ $l['device'] }}</td>
					<td>{{ $l['ip'] }}</td>
					<td>{{ $l['method'] }}</td>
					<td>{{ $l['startedText'] }}</td>
					<td>{{ $l['seenText'] }}</td>
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>
	@if ($canAct && !$d['self'])
	<form method="post" action="{{ $base }}/admin/people/{{ $p['id'] }}/end-logins" class="inline">
		@csrf
		<button type="submit" class="btn btn-danger">End all logins</button>
	</form>
	<span class="hint">They are told, by their choice on "Email me about".</span>
	@endif
	@endif

	<h4>Their passkeys</h4>
	@if ($passkeys === [])
	<p class="current-value">None.</p>
	@else
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">Name</th>
					<th scope="col">Added</th>
					<th scope="col">Last used</th>
					<th scope="col"><span class="visually-hidden">Remove</span></th>
				</tr>
			</thead>
			<tbody>
			@foreach ($passkeys as $k)
				<tr>
					<td>{{ $k['label'] }}</td>
					<td>{{ $k['addedText'] }}</td>
					<td>{{ $k['usedText'] }}</td>
					<td class="actions">
						@if ($canAct && !$d['self'])
						<form method="post" action="{{ $base }}/admin/people/{{ $p['id'] }}/passkeys/{{ $k['id'] }}/remove" class="inline">
							@csrf
							<button type="submit" class="btn btn-secondary btn-sm">Remove</button>
						</form>
						@endif
					</td>
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>
	@endif

	{{-- =============================================== Roles and access --}}
	<h3>Roles and access</h3>
	<dl class="facts">
		<dt>Site roles</dt>
		<dd>{{ $d['siteRoles'] === [] ? 'None' : implode(', ', $d['siteRoles']) }}</dd>
		<dt>Limit</dt>
		<dd>{{ $p['owner'] ? 'None applies to an Owner' : ($d['limit'] ?? 'None set') }}</dd>
		<dt>Owner</dt>
		<dd>{{ $p['owner'] ? 'Yes' : 'No' }}
			@if ($d['viewerOwner'] && !$d['self'] && !$p['removed'])
			<a href="{{ $base }}/admin/people/{{ $p['id'] }}/owner">{{ $p['owner'] ? 'Remove as Owner' : 'Make Owner' }}</a>
			@endif
		</dd>
	</dl>
	<p><a href="{{ $base }}/admin/access?user={{ $p['id'] }}">What can this person do, and why</a>{{ $d['canRoles'] && !$p['owner'] ? ' (site roles and the Limit are changed there)' : '' }}</p>

	<h4>{{ bfm_label('project', true) }}</h4>
	@if ($d['projects'] === [] && $d['hidden'] === 0)
	<p class="current-value">Not in any {{ bfm_label('project', false, true) }}.</p>
	@else
	<ul class="plain">
		@foreach ($d['projects'] as $pr)
		<li><a href="{{ $base }}/projects/{{ $pr['id'] }}{{ $pr['open'] ? '/members' : '' }}">{{ $pr['name'] }}</a>: {{ $pr['role'] ?? 'no role' }}{{ $pr['inherited'] ? ' (from the ' . bfm_label('project', false, true) . ' above)' : '' }}</li>
		@endforeach
		@if ($d['hidden'] > 0)
		<li class="detail">and {{ $d['hidden'] }} {{ bfm_label('project', $d['hidden'] !== 1, true) }} you cannot see</li>
		@endif
	</ul>
	@endif

	{{-- ================================================ Responsible for --}}
	<h3>Responsible for</h3>
	<p class="sub">Someone responsible for another person may act for them, set their password and end their logins, and may get copies of their notifications.</p>

	<h4>{{ $p['name'] }} is responsible for</h4>
	@if ($d['responsibleFor'] === [])
	<p class="current-value">Nobody.</p>
	@else
	<ul class="plain">
		@foreach ($d['responsibleFor'] as $l)
		<li>
			<a href="{{ $base }}/admin/people/{{ $l['id'] }}">{{ $l['name'] }}</a>
			<span class="detail">copies of their notifications: {{ $l['copies'] ? 'on' : 'off' }}</span>
			@if ($canAct)
			<form method="post" action="{{ $base }}/admin/people/{{ $p['id'] }}/links" class="inline">
				@csrf
				<input type="hidden" name="action" value="copies">
				<input type="hidden" name="responsible" value="{{ $p['id'] }}">
				<input type="hidden" name="for" value="{{ $l['id'] }}">
				<input type="hidden" name="copies" value="{{ $l['copies'] ? '0' : '1' }}">
				<button type="submit" class="btn-link">{{ $l['copies'] ? 'Stop copies' : 'Send copies' }}</button>
			</form>
			<form method="post" action="{{ $base }}/admin/people/{{ $p['id'] }}/links" class="inline">
				@csrf
				<input type="hidden" name="action" value="remove">
				<input type="hidden" name="responsible" value="{{ $p['id'] }}">
				<input type="hidden" name="for" value="{{ $l['id'] }}">
				<button type="submit" class="btn-link">Remove</button>
			</form>
			@endif
		</li>
		@endforeach
	</ul>
	@endif
	@if ($canAct && $p['active'] && $forChoices !== [])
	<form method="post" action="{{ $base }}/admin/people/{{ $p['id'] }}/links" class="picker">
		@csrf
		<input type="hidden" name="action" value="for">
		<div class="mb-2">
			<label class="form-label" for="pl-for">Make {{ $p['name'] }} responsible for</label>
			<select class="form-select" id="pl-for" name="other">
				@foreach ($forChoices as $c)
				<option value="{{ $c['id'] }}">{{ $c['name'] }} ({{ $c['login'] }})</option>
				@endforeach
			</select>
		</div>
		<p class="form-actions"><button type="submit" class="btn btn-secondary btn-sm">@icon('plus-lg')Add</button></p>
	</form>
	@endif

	<h4>Responsible for {{ $p['name'] }}</h4>
	@if ($d['responsiblePeople'] === [])
	<p class="current-value">Nobody.</p>
	@else
	<ul class="plain">
		@foreach ($d['responsiblePeople'] as $l)
		<li>
			<a href="{{ $base }}/admin/people/{{ $l['id'] }}">{{ $l['name'] }}</a>
			<span class="detail">gets copies of {{ $p['name'] }}'s notifications: {{ $l['copies'] ? 'yes' : 'no' }}</span>
			<form method="post" action="{{ $base }}/admin/people/{{ $p['id'] }}/links" class="inline">
				@csrf
				<input type="hidden" name="action" value="copies">
				<input type="hidden" name="responsible" value="{{ $l['id'] }}">
				<input type="hidden" name="for" value="{{ $p['id'] }}">
				<input type="hidden" name="copies" value="{{ $l['copies'] ? '0' : '1' }}">
				<button type="submit" class="btn-link">{{ $l['copies'] ? 'Stop copies' : 'Send copies' }}</button>
			</form>
			<form method="post" action="{{ $base }}/admin/people/{{ $p['id'] }}/links" class="inline">
				@csrf
				<input type="hidden" name="action" value="remove">
				<input type="hidden" name="responsible" value="{{ $l['id'] }}">
				<input type="hidden" name="for" value="{{ $p['id'] }}">
				<button type="submit" class="btn-link">Remove</button>
			</form>
		</li>
		@endforeach
	</ul>
	@endif
	@if ($p['owner'])
	<p class="hint">Nobody can be responsible for an Owner.</p>
	@elseif ($byChoices !== [] && !$p['removed'])
	<form method="post" action="{{ $base }}/admin/people/{{ $p['id'] }}/links" class="picker">
		@csrf
		<input type="hidden" name="action" value="by">
		<div class="mb-2">
			<label class="form-label" for="pl-by">Make responsible for {{ $p['name'] }}</label>
			<select class="form-select" id="pl-by" name="other">
				@foreach ($byChoices as $c)
				<option value="{{ $c['id'] }}">{{ $c['name'] }} ({{ $c['login'] }})</option>
				@endforeach
			</select>
		</div>
		<p class="form-actions"><button type="submit" class="btn btn-secondary btn-sm">@icon('plus-lg')Add</button></p>
	</form>
	@endif

	{{-- ================================================== Email choices --}}
	<h3>Email choices</h3>
	@if ($d['email']['reachable'])
	<p class="sub">Mail can reach them. Their daily summary comes at {{ sprintf('%02d:00', $d['email']['summaryHour']) }} their time. Only they (or someone acting for them) can change these, on "Email me about".</p>
	@else
	<p class="warning">No mail reaches them: {{ $d['email']['why'] }} They still see every notification in the site.</p>
	@endif
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">Email me about</th>
					<th scope="col">Their choice</th>
				</tr>
			</thead>
			<tbody>
			@foreach ($d['email']['rows'] as $row)
				<tr>
					<td>{{ $row['name'] }}</td>
					<td>{{ $row['choice'] }}</td>
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>
	</div>
	</div>
</main>
@endsection
