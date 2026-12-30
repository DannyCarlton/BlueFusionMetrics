{{-- "What can this person do, and why" (B3 plan section 10; default
     theme). Data:
       $tab          'access'
       $notice       message after a change, or null
       $error        a refusal, or null
       $self         true when the page is about the person looking
       $others       roles.manage: may pick anyone
       $people       the person picker [id, login, name, active, owner, ...]
       $projects     the project picker [id, name, depth, ...]
       $userId       who the page is about; $projectId the project or null
       $report       AccessReport::report(): person, siteRoles, limit,
                     responsibleFor, responsiblePeople, lifts, siteChoices,
                     limitChoices, ...
       $siteRows     site permissions [name, label, allowed, steps, stepsText]
       $projRows     the same for the chosen project ([] without one)
       $canChange    roles.manage and the person is not an Owner: show the
                     site-role and Limit controls (the only place to give
                     roles out before C8)
       $heldRoles    site role id => index, for the tick boxes
     M1 Part 13 step 23d (P13-Q8 A, Q9 A), in $report: modules (one line per
     owner-only table of each module on here, `text` written for the person
     the page is about, for the chosen project when there is one), notShown
     ("Not shown: ..." per module on the site not working here), modulesFault
     (true when the lines could not be worked out). The Modules section shows
     when any of the three has something to say.
     The answers come from the same code the checks use, so they cannot
     disagree. Anyone may see their own; anyone else's needs roles.manage. --}}
@extends('layout')

@section('title', $self ? 'What I can do' : 'Who can do what')

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif
	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<form method="get" action="{{ $base }}/admin/access" class="picker">
		@if ($others)
		<div class="mb-2">
			<label class="form-label" for="pick-user">Person</label>
			<select class="form-select" id="pick-user" name="user">
				@foreach ($people as $p)
				<option value="{{ $p['id'] }}" {{ $p['id'] === $userId ? 'selected' : '' }}>{{ $p['name'] }} ({{ $p['login'] }}){{ $p['active'] ? '' : ' — deactivated' }}</option>
				@endforeach
			</select>
		</div>
		@endif
		<div class="mb-2">
			<label class="form-label" for="pick-project">{{ bfm_label('project') }}</label>
			<select class="form-select" id="pick-project" name="project">
				<option value="">Site-wide only</option>
				@foreach ($projects as $pr)
				<option value="{{ $pr['id'] }}" {{ $pr['id'] === $projectId ? 'selected' : '' }}>{{ str_repeat('· ', $pr['depth']) }}{{ $pr['name'] }}</option>
				@endforeach
			</select>
		</div>
		<p class="form-actions"><button type="submit" class="btn btn-secondary btn-sm">Show</button></p>
	</form>

	<h2>{{ $report['person']['name'] }}</h2>
	<dl>
		<dt>Login name</dt>
		<dd>{{ $report['person']['login'] }}{{ $report['person']['active'] ? '' : ' (deactivated)' }}</dd>
		@if ($report['person']['owner'])
		<dt>Owner</dt>
		<dd>Yes. An Owner passes every site-wide check, and no Limit applies. Inside any {{ bfm_label('project', false, true) }} an Owner still needs to be one of its {{ bfm_label('member', true, true) }}.</dd>
		@endif
		<dt>Site roles</dt>
		<dd>{{ $report['siteRoles'] === [] ? 'None' : implode(', ', $report['siteRoles']) }}</dd>
		<dt>Limit</dt>
		<dd>{{ $report['limit'] ?? 'None set' }}</dd>
		@if ($report['responsibleFor'] !== [])
		<dt>Responsible for</dt>
		<dd>{{ implode(', ', $report['responsibleFor']) }}</dd>
		@endif
		@if ($report['responsiblePeople'] !== [])
		<dt>Responsible person</dt>
		<dd>{{ implode(', ', $report['responsiblePeople']) }}</dd>
		@endif
		<dt>Limit lifted on</dt>
		<dd>
			@if ($report['lifts'] === [])
			Nowhere
			@else
			<ul class="plain">
				@foreach ($report['lifts'] as $l)
				<li>"{{ $l['project'] }}", by {{ $l['by'] }}{{ $l['at'] !== null ? ', ' . $l['at'] . ' UTC' : '' }}</li>
				@endforeach
			</ul>
			@endif
		</dd>
	</dl>

	@if ($canChange)
	<details class="change-box">
		<summary>Change site roles or Limit</summary>
		<form method="post" action="{{ $base }}/admin/access/site-roles">
			@csrf
			<input type="hidden" name="user" value="{{ $userId }}">
			<fieldset class="choices">
				<legend class="form-label">Site roles (any number; their rights add together)</legend>
				@foreach ($report['siteChoices'] as $r)
				<label class="form-check">
					<input class="form-check-input" type="checkbox" name="site_roles[]" value="{{ $r['id'] }}" {{ isset($heldRoles[$r['id']]) ? 'checked' : '' }}>
					<span>{{ $r['name'] }}</span>
				</label>
				@endforeach
			</fieldset>
			<p class="form-actions"><button type="submit" class="btn btn-secondary btn-sm">@icon('check-lg')Save site roles</button></p>
		</form>
		<form method="post" action="{{ $base }}/admin/access/limit">
			@csrf
			<input type="hidden" name="user" value="{{ $userId }}">
			<div class="mb-3 form-narrow">
				<label class="form-label" for="set-limit">Limit (exactly one)</label>
				<select class="form-select" id="set-limit" name="limit">
					@foreach ($report['limitChoices'] as $l)
					<option value="{{ $l['id'] }}" {{ $l['id'] === $report['limitId'] ? 'selected' : '' }}>{{ $l['name'] }}</option>
					@endforeach
				</select>
			</div>
			<p class="form-actions"><button type="submit" class="btn btn-secondary btn-sm">@icon('check-lg')Save Limit</button></p>
		</form>
	</details>
	@endif

	<h2>Site-wide</h2>
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">Permission</th>
					<th scope="col">Answer</th>
					<th scope="col">Why</th>
				</tr>
			</thead>
			<tbody>
			@foreach ($siteRows as $row)
				<tr>
					<td>{{ $row['label'] }}</td>
					<td><span class="badge {{ $row['allowed'] ? 'text-bg-success' : 'text-bg-secondary' }}">{{ $row['allowed'] ? 'Yes' : 'No' }}</span></td>
					<td>{{ $row['stepsText'] }}</td>
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>

	@if ($report['project'] !== null)
	<h2>In "{{ $report['project']['name'] }}"</h2>
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">Permission</th>
					<th scope="col">Answer</th>
					<th scope="col">Why</th>
				</tr>
			</thead>
			<tbody>
			@foreach ($projRows as $row)
				<tr>
					<td>{{ $row['label'] }}</td>
					<td><span class="badge {{ $row['allowed'] ? 'text-bg-success' : 'text-bg-secondary' }}">{{ $row['allowed'] ? 'Yes' : 'No' }}</span></td>
					<td>{{ $row['stepsText'] }}</td>
				</tr>
			@endforeach
			</tbody>
		</table>
	</div>
	@else
	<p class="sub">Choose the {{ bfm_label('project', false, true) }} above to see what they may do inside it.</p>
	@endif

	@if ($report['modules'] !== [] || $report['notShown'] !== [] || $report['modulesFault'])
	<h2>Modules</h2>
	@if ($report['modules'] !== [])
	<p class="sub">Whose rows of each owner-only table they see{{ $report['project'] !== null ? ', in "' . $report['project']['name'] . '"' : '' }}.{{ $report['person']['active'] ? '' : ' They are deactivated, so they see nothing until they are active again; this is what the rule would give them.' }}</p>
	<ul class="plain module-why">
		@foreach ($report['modules'] as $m)
		<li>{{ $m['text'] }}</li>
		@endforeach
	</ul>
	@endif
	@if ($report['modulesFault'])
	<p class="alert alert-danger mt-3" role="alert">The module lines could not be worked out. The site's error log says why.</p>
	@endif
	@if ($report['notShown'] !== [])
	<ul class="plain sub module-not-shown">
		@foreach ($report['notShown'] as $n)
		<li>{{ $n['text'] }}</li>
		@endforeach
	</ul>
	@endif
	@endif
	</div>
	</div>
</main>
@endsection
