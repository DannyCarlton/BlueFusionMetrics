{{-- A backup "Remove from the site" kept (M1 Part 17 step 27d2; P17-Q13 A,
     Q14 A; default theme). Owners of the first account only
     (ModuleAdminService checks; 404 for anyone else). Data:
       $tab     'modules'
       $b       ModuleAdminService::restorePlan(): backup, id, name, version,
                state ('done', or 'writing' while a removal is unfinished),
                removedAt, by, faults (why it cannot be restored now, list),
                and settings, grants, words: each with account_id, ok and
                why (null when it can go back); a setting has key and
                value, a grant role (as it was), roleNow and permission, a
                word kind, word_key, singular and plural
       $size    the backup's size in words
       $errors  why the last step was refused (list), or []
       $wrong   which form's password was wrong: restore, download, delete,
                or null
     Three plain forms, each with the Owner's own password; the page works
     without script. --}}
@extends('layout')

@section('title', 'Backup of ' . $b['name'])

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2>Backup of {{ $b['name'] }} <span class="detail">{{ $b['id'] }} {{ $b['version'] }}</span></h2>
	<p class="sub">
		@if ($b['removedAt'] !== null)
		Kept when it was removed from the site, {{ substr((string) $b['removedAt'], 0, 16) }} UTC{{ $b['by'] !== '' ? ', by ' . $b['by'] : '' }}.
		@else
		Kept for a removal that has not finished.
		@endif
		{{ $size }}. It holds the module's files and every account's settings, role grants and words for its kinds; no rows. {{-- word: the module's files in the backup --}}
	</p>

	@if ($errors !== [])
	<div class="alert alert-danger" role="alert">
		<ul>
			@foreach ($errors as $e)
			<li>{{ $e }}</li>
			@endforeach
		</ul>
	</div>
	@endif

	<h3 id="restore">Restore</h3>
	<p>Restoring adds the module back through the same checks as an upload, then puts back what is listed below. It comes back off in every account. Nothing set since it was removed is replaced.</p>

	@if ($b['faults'] !== [])
	<div class="alert alert-danger" role="alert">
		<p>It cannot be restored now:</p>
		<ul>
			@foreach ($b['faults'] as $f)
			<li>{{ $f }}</li>
			@endforeach
		</ul>
	</div>
	@endif

	<h4>Settings</h4>
	@if ($b['settings'] === [])
	<p class="current-value">None stored.</p>
	@else
	<ul>
		@foreach ($b['settings'] as $s)
		<li><code>{{ $s['key'] }}</code> = {{ $s['value'] }} <span class="detail">account {{ $s['account_id'] }}</span>@if (!$s['ok']) <span class="badge text-bg-secondary text-wrap text-start">Not put back: {{ $s['why'] }}</span>@endif</li>
		@endforeach
	</ul>
	@endif

	<h4>Role grants</h4>
	@if ($b['grants'] === [])
	<p class="current-value">None.</p>
	@else
	<ul>
		@foreach ($b['grants'] as $g)
		<li><code>{{ $g['permission'] }}</code> to {{ $g['role'] !== '' ? $g['role'] : 'role ' . $g['role_id'] }} <span class="detail">account {{ $g['account_id'] }}</span>@if (!$g['ok']) <span class="badge text-bg-secondary text-wrap text-start">Not put back: {{ $g['why'] }}</span>@endif</li>
		@endforeach
	</ul>
	@endif

	<h4>Words for its kinds</h4>
	@if ($b['words'] === [])
	<p class="current-value">None.</p>
	@else
	<ul>
		@foreach ($b['words'] as $w)
		<li><code>{{ $w['kind'] }}</code> {{ $w['word_key'] }}: {{ $w['singular'] }} / {{ $w['plural'] }} <span class="detail">account {{ $w['account_id'] }}</span>@if (!$w['ok']) <span class="badge text-bg-secondary text-wrap text-start">Not put back: {{ $w['why'] }}</span>@endif</li> {{-- word: the account's word list, shown as stored --}}
		@endforeach
	</ul>
	@endif

	@if ($b['faults'] === [])
	<form method="post" action="{{ $base }}/admin/modules/removed/{{ $b['backup'] }}/restore" class="form-narrow">
		@csrf
		<input type="text" name="username" autocomplete="username" value="{{ $currentUser->loginName }}" readonly hidden>
		<div class="mb-3">
			<label class="form-label" for="mbk-restore-password">Your own current password</label>
			<input class="form-control" id="mbk-restore-password" name="current_password" type="password" autocomplete="current-password" required data-password-toggle {{ $wrong === 'restore' ? 'aria-invalid=true' : '' }}>
		</div>
		<p class="form-actions"><button type="submit" class="btn btn-primary">@icon('arrow-counterclockwise')Restore the module</button></p>
	</form>
	@endif

	<h3 id="download">Download</h3>
	<p>One zip: backup.json and the module's files, for a copy off the server.</p> {{-- word: the module's files in the backup --}}
	<form method="post" action="{{ $base }}/admin/modules/removed/{{ $b['backup'] }}/download" class="form-narrow">
		@csrf
		<input type="text" name="username" autocomplete="username" value="{{ $currentUser->loginName }}" readonly hidden>
		<div class="mb-3">
			<label class="form-label" for="mbk-download-password">Your own current password</label>
			<input class="form-control" id="mbk-download-password" name="current_password" type="password" autocomplete="current-password" required data-password-toggle {{ $wrong === 'download' ? 'aria-invalid=true' : '' }}>
		</div>
		<p class="form-actions"><button type="submit" class="btn btn-secondary btn-sm">Download the backup</button></p>
	</form>

	<h3 id="delete">Delete</h3>
	<p>Deletes the backup from the server for good. The module stays as it is.</p>
	<form method="post" action="{{ $base }}/admin/modules/removed/{{ $b['backup'] }}/delete" class="form-narrow">
		@csrf
		<input type="text" name="username" autocomplete="username" value="{{ $currentUser->loginName }}" readonly hidden>
		<div class="mb-3">
			<label class="form-label" for="mbk-delete-password">Your own current password</label>
			<input class="form-control" id="mbk-delete-password" name="current_password" type="password" autocomplete="current-password" required data-password-toggle {{ $wrong === 'delete' ? 'aria-invalid=true' : '' }}>
		</div>
		<p class="form-actions">
			<button type="submit" class="btn btn-danger">@icon('trash')Delete the backup</button>
			<a class="btn-link-plain" href="{{ $base }}/admin/modules">Back to Modules</a>
		</p>
	</form>
	</div>
	</div>
</main>
@endsection
