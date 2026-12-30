{{-- "Remove from the site" (M1 Part 17 step 27d; P17-Q3 A, Q8 A; default
     theme). Owners of the first account only (ModuleAdminService checks;
     404 for anyone else). Data:
       $tab      'modules'
       $r        ModuleAdminService::removePlan(): id, name, version, state,
                 cutOff (a removal stopped part way), and plan:
                   refused   why it cannot run now (list), or []
                   tables    name, link (a link table of the site's), rows
                   settings  stored values of its settings, every account
                   grants, roles  grants of its permissions, and in how
                             many roles, every account
                   folder    path, exists, deletes (the site deletes it),
                             why (it does not), or null
       $errors   why the removal was refused (list), or []
       $passwordWrong  the refusal was about the password
     The form posts the Owner's own password. --}}
@extends('layout')

@section('title', 'Remove ' . $r['name'] . ' from the site')

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2>Remove {{ $r['name'] }} from the site <span class="detail">{{ $r['id'] }} {{ $r['version'] }}</span></h2>

	@if ($r['cutOff'])
	<p class="alert alert-success" role="status">Removing it stopped part way. It cannot be switched on or accepted until removing is finished. Removing it again finishes it.</p>
	@endif

	@if ($errors !== [])
	<div class="alert alert-danger" role="alert">
		<ul>
			@foreach ($errors as $e)
			<li>{{ $e }}</li>
			@endforeach
		</ul>
	</div>
	@endif

	<p>This takes the module off the whole site, for every account, for good. Uploading it again later starts from nothing.</p>

	<p>What goes:</p>
	<ul>
		@if ($r['plan']['tables'] === [])
		<li>It has no tables on the site.</li>
		@else
		<li>its {{ count($r['plan']['tables']) }} {{ count($r['plan']['tables']) === 1 ? 'table' : 'tables' }}, dropped: <span class="detail">{{ implode(', ', array_column($r['plan']['tables'], 'name')) }}</span></li>
		@endif
		<li>{{ number_format($r['plan']['settings']) }} stored {{ $r['plan']['settings'] === 1 ? 'value' : 'values' }} of its settings, and {{ number_format($r['plan']['grants']) }} {{ $r['plan']['grants'] === 1 ? 'grant' : 'grants' }} of its permissions in {{ number_format($r['plan']['roles']) }} {{ $r['plan']['roles'] === 1 ? 'role' : 'roles' }}, in every account</li>
		<li>search entries, notifications and the account words for its kinds, in every account</li>
		@if ($r['plan']['folder']['deletes'])
		<li>its folder, {{ $r['plan']['folder']['path'] }}, which the site wrote and nothing has changed since, and its copied assets</li> {{-- word: the module's folder on the server --}}
		@elseif ($r['plan']['folder']['exists'])
		<li>its copied assets. Its folder, {{ $r['plan']['folder']['path'] }}, stays: {{ $r['plan']['folder']['why'] }}. Delete it by hand afterwards; until then the Modules page shows it as still on the server.</li> {{-- word: the module's folder on the server --}}
		@else
		<li>its copied assets (it has no folder on the server)</li> {{-- word: the module's folder on the server --}}
		@endif
	</ul>
	<p>Its lines in the Site log stay, but the values they recorded about its rows read "(deleted with the module's data)". If it is uploaded again, its old lines stay out of the activity feeds.</p>
	<p>A backup is kept first, under Removed modules on the Modules page: its files as they are now, and every account's settings, role grants and words for its kinds, so it can be restored as it was. No rows are in it.</p> {{-- word: the module's files on the server --}}

	@if ($r['plan']['refused'] !== [])
	<div class="alert alert-danger" role="alert">
		<p>It cannot be removed yet:</p>
		<ul>
			@foreach ($r['plan']['refused'] as $x)
			<li>{{ $x }}</li>
			@endforeach
		</ul>
	</div>
	<p><a href="{{ $base }}/admin/modules">Back to Modules</a></p>
	@else
	<form method="post" action="{{ $base }}/admin/modules/remove/{{ $r['id'] }}" class="form-narrow">
		@csrf
		<input type="text" name="username" autocomplete="username" value="{{ $currentUser->loginName }}" readonly hidden>
		<div class="mb-3">
			<label class="form-label" for="mrem-password">Your own current password</label>
			<input class="form-control" id="mrem-password" name="current_password" type="password" autocomplete="current-password" required data-password-toggle {{ $passwordWrong ? 'aria-invalid=true' : '' }} autofocus>
		</div>
		<p class="form-actions">
			<button type="submit" class="btn btn-danger">Remove from the site</button>
			<a class="btn-link-plain" href="{{ $base }}/admin/modules">Cancel</a>
		</p>
	</form>
	@endif
	</div>
	</div>
</main>
@endsection
