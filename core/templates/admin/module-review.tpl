{{-- An uploaded module, before anything on the site changes (M1 Part 5
     step 12, P5-Q2 A; default theme). Owners of the first account only.
     Data:
       $tab       'modules'
       $token     the upload's token (32 hex characters)
       $id        the module's id
       $update    the version on the site this replaces, or null (new)
       $fileName  the zip's name as uploaded (shown as text only)
       $faults    every reason it cannot be added (list), or []
       $needs     modules it needs that the site lacks (list), or []
       $r         what it brings: name, version, core, needs, tables
                  (name, columns, new, adds), settings (name, label, type,
                  default), permissions (name, label, scope, description;
                  Part 6 step 13; suggested, the starting roles it
                  suggests, by name, Part 13 step 23e), suggests (any
                  permission suggests a role), points, kinds (label, plural, name,
                  levels; Part 13 step 23b), pages, mail, actions (one line
                  each: what it changes, its permission, where its form is;
                  Part 9), reads (one line a table of another module its
                  sheets read, and where; M2 Part 2 step 2c), files, size;
                  [] when its module.json does not read
       $pending   the table steps confirming will run
       $ok        true when it can be confirmed
       $errors    why the confirm was refused (list), or []
       $passwordWrong  the refusal was the password
     Confirm asks for the Owner's own password; a wrong one counts toward
     the login lockout. --}}
@extends('layout')

@section('title', 'Check module: ' . $id)

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2>{{ $update === null ? 'Add the module' : 'Update the module' }} {{ $r !== [] ? $r['name'] : $id }}</h2>
	<p class="sub">From {{ $fileName !== '' ? $fileName : 'the uploaded zip' }}. Nothing on the site has changed yet.</p>

	@if ($errors !== [])
	<div class="alert alert-danger" role="alert">
		<ul>
			@foreach ($errors as $e)
			<li>{{ $e }}</li>
			@endforeach
		</ul>
	</div>
	@endif

	@if ($faults !== [])
	<div class="alert alert-danger" role="alert">
		<p>{{ count($faults) === 1 ? 'It cannot be added as it is:' : 'It cannot be added as it is, for these reasons:' }}</p>
		<ul>
			@foreach ($faults as $f)
			<li>{{ $f }}</li>
			@endforeach
		</ul>
	</div>
	@endif

	@if ($needs !== [])
	<div class="warning">
		<p>It needs other modules first:</p>
		<ul>
			@foreach ($needs as $n)
			<li>{{ $n }}</li>
			@endforeach
		</ul>
	</div>
	@endif

	@if ($r !== [])
	<dl class="facts">
		<dt>Module</dt>
		<dd>{{ $r['name'] }} <span class="detail">{{ $id }}</span></dd>
		<dt>Version</dt>
		<dd>{{ $r['version'] }}{{ $update !== null ? ' (the site has ' . $update . ')' : '' }}</dd>
		<dt>Runs on</dt>
		<dd>BlueFusionMetrics {{ $r['core'] }} or later</dd>
		<dt>Needs</dt>
		<dd>{{ $r['needs'] === [] ? 'No other module' : implode(', ', $r['needs']) }}</dd>
		<dt>Reads</dt> {{-- M2 Part 2 step 2c: the tables of other modules its sheets read --}}
		<dd>{{ ($r['reads'] ?? []) === [] ? 'No table of another module' : implode('; ', $r['reads']) }}</dd>
		<dt>Files</dt> {{-- word: the module's own files --}}
		<dd>{{ $r['files'] }}, {{ $r['size'] }}</dd>
		<dt>Adds to</dt>
		<dd>{{ $r['points'] === [] ? 'No named point' : implode(', ', $r['points']) }}</dd>
		<dt>Kinds of {{ bfm_label('project', false, true) }}</dt>
		@if (($r['kinds'] ?? []) === [])
		<dd>None</dd>
		@else
		<dd>
			<ul>
				@foreach ($r['kinds'] as $k)
				<li>{{ $k['label'] }} ({{ $k['plural'] }}; {{ $k['name'] }}): a "New {{ $k['label'] }}" button beside "New {{ bfm_label('project', false, true) }}" while the module is on; starts with the levels {{ $k['levels'] }}</li>
				@endforeach
			</ul>
		</dd>
		@endif
		<dt>Pages</dt>
		<dd>{{ $r['pages'] === [] ? 'None' : implode(', ', $r['pages']) }}</dd>
		<dt>Mail</dt>
		<dd>{{ $r['mail'] === [] ? 'None' : implode(', ', $r['mail']) }}</dd>
		<dt>Actions</dt>
		@if (($r['actions'] ?? []) === [])
		<dd>None: it changes no data through a form</dd>
		@else
		<dd>
			<ul>
			@foreach ($r['actions'] as $a)
				<li>{{ $a }}</li>
			@endforeach
			</ul>
		</dd>
		@endif
	</dl>

	<h3>Tables</h3>
	@if ($r['tables'] === [])
	<p>It keeps no data of its own.</p>
	@else
	<p class="sub">{{ $pending === [] ? 'Every table is already as the module needs it.' : 'Confirming makes or changes the tables marked below. Tables are only added to, never emptied.' }}</p>
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">Table</th>
					<th scope="col">Columns</th>
					<th scope="col">On confirming</th>
				</tr>
			</thead>
			<tbody>
				@foreach ($r['tables'] as $t)
				<tr>
					<td>{{ $t['name'] }}</td>
					<td>{{ implode(', ', $t['columns']) }}</td>
					<td>{{ $t['new'] ? 'Made' : ($t['adds'] !== [] ? 'Gains ' . implode(', ', $t['adds']) : 'No change') }}</td>
				</tr>
				@endforeach
			</tbody>
		</table>
	</div>
	@endif

	<h3>Settings</h3>
	@if ($r['settings'] === [])
	<p>None.</p>
	@else
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">Setting</th>
					<th scope="col">Kind</th>
					<th scope="col">Starts as</th>
				</tr>
			</thead>
			<tbody>
				@foreach ($r['settings'] as $s)
				<tr>
					<td>{{ $s['label'] }} <span class="detail">{{ $s['name'] }}</span></td>
					<td>{{ $s['type'] }}</td>
					<td>{{ $s['default'] }}</td>
				</tr>
				@endforeach
			</tbody>
		</table>
	</div>
	@endif

	<h3>Permissions</h3>
	@if ($r['permissions'] === [])
	<p>None.</p>
	@else
	<p>They go to no role or Limit. Tick them on Roles and Limits for the people who should have them{{ ($r['suggests'] ?? false) ? ', or, once the module is on, use "Add suggested roles" on the Modules page to review and add what the module suggests' : '' }}.</p>
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">Permission</th>
					<th scope="col">Where</th>
					<th scope="col">What it allows</th>
					<th scope="col">Suggested for</th>
				</tr>
			</thead>
			<tbody>
				@foreach ($r['permissions'] as $p)
				<tr>
					<td>{{ $p['label'] }} <span class="detail">{{ $p['name'] }}</span></td>
					<td>{{ $p['scope'] }}</td>
					<td>{{ $p['description'] }}</td>
					<td>{{ ($p['suggested'] ?? []) === [] ? 'No role' : implode(', ', $p['suggested']) }}</td>
				</tr>
				@endforeach
			</tbody>
		</table>
	</div>
	@endif
	@endif

	@if ($ok)
	<h3>{{ $update === null ? 'Add it' : 'Update it' }}</h3>
	<p>{{ $update === null ? 'It is added switched off. Switch it on from the Modules list when you want it to show.' : 'The copy on the site keeps working until the tables are done; then the new files take its place.' }}</p> {{-- word: the module's own files --}}
	<form method="post" action="{{ $base }}/admin/modules/review/{{ $token }}" class="form-narrow">
		@csrf
		<input type="text" name="username" autocomplete="username" value="{{ $currentUser->loginName }}" readonly hidden>
		<div class="mb-3">
			<label class="form-label" for="mr-password">Your own current password</label>
			<input class="form-control" id="mr-password" name="current_password" type="password" autocomplete="current-password" required data-password-toggle {{ $passwordWrong ? 'aria-invalid=true' : '' }} autofocus>
		</div>
		<p class="form-actions">
			<button type="submit" class="btn btn-primary">{{ $update === null ? 'Add the module' : 'Update the module' }}</button>
		</p>
	</form>
	@endif

	<form method="post" action="{{ $base }}/admin/modules/review/{{ $token }}/discard" class="inline-form">
		@csrf
		<button type="submit" class="btn btn-secondary btn-sm">@icon('trash')Delete this upload</button>
		<a class="btn-link-plain" href="{{ $base }}/admin/modules">Back to Modules</a>
	</form>
	</div>
	</div>
</main>
@endsection
