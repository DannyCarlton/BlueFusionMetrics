{{-- A project's members (C1 plan section 8, replacing B3's temporary page;
     default theme). Data:
       $head, $tab   for projects/head (tab 'members')
       $notice       message after a change, or null
       $error        a refusal, or null
       $project      [id, name, parentId, parent, visibility]
       $canView      members.view here
       $canManage    members.manage here
       $canEdit      project.edit here (visibility)
       $canLift      roles.manage (lifting a Limit, B3 Q7 C)
       $list         MembershipService::members(): [userId, name, login,
                     state, roleId, role, lifted, via, inherited,
                     fromProjectId, fromProject]
       $left         MembershipService::left() (M2 P7-Q13 A): people who left
                     this project or one above and are no member here now
                     [userId, name, login, own, fromProjectId, fromProject];
                     "Add back" only for those who left this one
       $notices      administrator joins and acting-for entries [what, who,
                     for, at, atText], newest first
       $candidates   people the Add list offers (C1 Q8 C): those who share a
                     project with the person adding; everyone for
                     users.manage holders
       $roles        project roles [id, name]
     Anyone else is added by exact login name. Every control is checked
     again by MembershipService; hiding one is a courtesy. --}}
@extends('layout')

@section('title', $head['name'] . ': ' . bfm_label('member', true, true))

@section('content')
<main class="boot account">
	@include('projects/head')

	<p class="sub">
		{{ $project['visibility'] === 'open' ? 'Open: people allowed to see open ' . bfm_label('project', true, true) . ' can look without joining.' : bfm_label('member', true) . ' only.' }}
	</p>

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif
	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	@if (!$canView)
	<p class="current-value">You may not see this {{ bfm_label('project', false, true) }}'s {{ bfm_label('member', true, true) }}.</p>
	@else
	<h2>{{ bfm_label('member', true) }}</h2>
	@if ($list === [])
	<p class="current-value">Nobody yet.</p>
	@else
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">Person</th>
					<th scope="col">{{ bfm_label('project') }} role</th>
					@if ($canManage || $canLift)
					<th scope="col"><span class="visually-hidden">Actions</span></th>
					@endif
				</tr>
			</thead>
			<tbody>
			@foreach ($list as $m)
				<tr>
					<td>
						{{ $m['name'] }}
						<span class="detail">{{ $m['login'] }}</span>
						@if ($m['inherited'])
						<span class="detail">from "{{ $m['fromProject'] }}"</span>
						@endif
					</td>
					<td>
						@if ($m['state'] === 'removed')
						<span class="badge text-bg-warning">removed here</span>
						@else
						{{ $m['role'] ?? 'None' }}
						@endif
						@if ($m['via'] === 'admin_join')
						<span class="badge text-bg-warning">joined as administrator</span>
						@endif
						@if ($m['lifted'])
						<span class="badge text-bg-warning">Limit lifted{{ $m['inherited'] ? ' (from above)' : '' }}</span>
						@endif
					</td>
					@if ($canManage || $canLift)
					<td class="actions member-actions">
						@if ($canManage && $m['state'] === 'removed' && !$m['inherited'])
						<form method="post" action="{{ $base }}/projects/{{ $project['id'] }}/members/{{ $m['userId'] }}/restore" class="inline">
							@csrf
							<button type="submit" class="btn btn-secondary btn-sm">@icon('arrow-counterclockwise')Undo removal</button>
						</form>
						@endif
						@if ($canManage && $m['state'] === 'member')
						<form method="post" action="{{ $base }}/projects/{{ $project['id'] }}/members/{{ $m['userId'] }}/role" class="inline">
							@csrf
							<label class="visually-hidden" for="role-{{ $m['userId'] }}">{{ bfm_label('project') }} role for {{ $m['name'] }}</label>
							<select class="form-select" id="role-{{ $m['userId'] }}" name="role">
								@foreach ($roles as $r)
								<option value="{{ $r['id'] }}" {{ $r['id'] === $m['roleId'] ? 'selected' : '' }}>{{ $r['name'] }}</option>
								@endforeach
							</select>
							<button type="submit" class="btn btn-secondary btn-sm">{{ $m['inherited'] ? 'Set here' : 'Change' }}</button>
						</form>
						<form method="post" action="{{ $base }}/projects/{{ $project['id'] }}/members/{{ $m['userId'] }}/remove" class="inline">
							@csrf
							<button type="submit" class="btn btn-secondary btn-sm">Remove</button>
						</form>
						@endif
						@if ($canLift && $m['state'] === 'member' && $m['lifted'] && !$m['inherited'])
						<form method="post" action="{{ $base }}/projects/{{ $project['id'] }}/members/{{ $m['userId'] }}/restore-limit" class="inline">
							@csrf
							<button type="submit" class="btn btn-secondary btn-sm">Apply Limit again</button>
						</form>
						@endif
						@if ($canLift && $m['state'] === 'member' && !$m['lifted'])
						<details class="lift-box">
							<summary>Lift Limit…</summary>
							<form method="post" action="{{ $base }}/projects/{{ $project['id'] }}/members/{{ $m['userId'] }}/lift">
								@csrf
								<p class="warning">Lifting the Limit lets {{ $m['name'] }} do everything their {{ bfm_label('project', false, true) }} role allows here and in the {{ bfm_label('project', true, true) }} inside it, even what their Limit normally forbids. For a child or a client that can mean managing {{ bfm_label('member', true, true) }} or changing anyone's work. It is shown on their "why" page and logged.</p>
								<label class="form-check">
									<input class="form-check-input" type="checkbox" name="understood" value="1" required>
									<span>I have read this</span>
								</label>
								<button type="submit" class="btn btn-secondary btn-sm">Lift Limit here</button>
							</form>
						</details>
						@endif
					</td>
					@endif
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>
	@endif

	@if (($left ?? []) !== [])
	<h2>Left</h2>
	<div class="table-responsive">
		<table class="table members-left">
			<thead>
				<tr>
					<th scope="col">Person</th>
					@if ($canManage)
					<th scope="col"><span class="visually-hidden">Actions</span></th>
					@endif
				</tr>
			</thead>
			<tbody>
			@foreach ($left as $l)
				<tr>
					<td>
						{{ $l['name'] }}
						<span class="detail">{{ $l['login'] }}</span>
						@if (!$l['own'])
						<span class="detail">left "{{ $l['fromProject'] }}"</span>
						@endif
					</td>
					@if ($canManage)
					<td class="actions member-actions">
						@if ($l['own'])
						<form method="post" action="{{ $base }}/projects/{{ $project['id'] }}/members/{{ $l['userId'] }}/add-back" class="inline">
							@csrf
							<label class="visually-hidden" for="back-role-{{ $l['userId'] }}">{{ bfm_label('project') }} role for {{ $l['name'] }}</label>
							<select class="form-select" id="back-role-{{ $l['userId'] }}" name="role">
								@foreach ($roles as $r)
								<option value="{{ $r['id'] }}">{{ $r['name'] }}</option>
								@endforeach
							</select>
							<button type="submit" class="btn btn-secondary btn-sm">@icon('plus-lg')Add back</button>
						</form>
						@endif
					</td>
					@endif
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>
	<p class="hint">They hold nothing here. Their names stay on what they did in this {{ bfm_label('project', false, true) }}.</p>
	@endif

	@if ($canManage)
	<h2>Add someone</h2>
	@if ($candidates !== [])
	<form method="post" action="{{ $base }}/projects/{{ $project['id'] }}/members/add" class="inline-form">
		@csrf
		<label for="add-user" class="visually-hidden">Person</label>
		<select class="form-select" id="add-user" name="user">
			@foreach ($candidates as $c)
			<option value="{{ $c['id'] }}">{{ $c['name'] }} ({{ $c['login'] }})</option>
			@endforeach
		</select>
		<label for="add-role" class="visually-hidden">{{ bfm_label('project') }} role</label>
		<select class="form-select" id="add-role" name="role">
			@foreach ($roles as $r)
			<option value="{{ $r['id'] }}">{{ $r['name'] }}</option>
			@endforeach
		</select>
		<button type="submit" class="btn btn-primary">@icon('plus-lg')Add</button>
	</form>
	<p class="hint">The list shows people who share at least one {{ bfm_label('project', false, true) }} with you.</p>
	@endif
	<form method="post" action="{{ $base }}/projects/{{ $project['id'] }}/members/add-login" class="inline-form">
		@csrf
		<label class="form-label" for="add-login">Or add by login name</label>
		<input class="form-control" type="text" id="add-login" name="login_name" value="" autocomplete="off" spellcheck="false" maxlength="190" required>
		<label for="add-login-role" class="visually-hidden">{{ bfm_label('project') }} role</label>
		<select class="form-select" id="add-login-role" name="role">
			@foreach ($roles as $r)
			<option value="{{ $r['id'] }}">{{ $r['name'] }}</option>
			@endforeach
		</select>
		<button type="submit" class="btn btn-secondary btn-sm">@icon('plus-lg')Add</button>
	</form>
	<p class="hint">The exact login name, as they log in with it.</p>
	@endif

	@if ($canEdit && !$head['archived'])
	<h2>Who can see it</h2>
	<form method="post" action="{{ $base }}/projects/{{ $project['id'] }}/visibility" class="inline-form">
		@csrf
		<label for="visibility" class="visually-hidden">Visibility</label>
		<select class="form-select" id="visibility" name="visibility">
			<option value="members" {{ $project['visibility'] === 'members' ? 'selected' : '' }}>{{ bfm_label('member', true) }} only</option>
			<option value="open" {{ $project['visibility'] === 'open' ? 'selected' : '' }}>Open</option>
		</select>
		<button type="submit" class="btn btn-secondary btn-sm">@icon('check-lg')Save</button>
	</form>
	<p class="hint">An open {{ bfm_label('project', false, true) }} inside one open to {{ bfm_label('member', true, true) }} only stays hidden from everyone else.</p>
	@endif

	@if ($notices !== [])
	<h2>People who came in from outside</h2>
	<ul class="plain">
		@foreach ($notices as $n)
		<li>{{ $n['who'] }} {{ $n['what'] }}{{ $n['for'] !== null ? ' (' . $n['for'] . ')' : '' }}, {{ $n['atText'] }}</li>
		@endforeach
	</ul>
	@endif
	@endif
</main>
@endsection
