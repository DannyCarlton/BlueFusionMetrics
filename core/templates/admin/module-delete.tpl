{{-- "Delete its data" (M1 Part 17 step 27c; P17-Q1 A, Q2 A, Q3 A, Q5 A,
     Q7 A; default theme). Owners of the first account only
     (ModuleAdminService checks; 404 for anyone else). Data:
       $tab      'modules'
       $d        ModuleAdminService::deletePlan(): dataPlan()'s id, name,
                 version, on, plan and receipt, and
                 deleting  a delete cut off part way: at (UTC), by, progress;
                           or null
                 reaches   projects (id, name, kind: become plain), lines (log
                           lines about its rows, blanked), search, notices
                 refused   why it cannot run now (list), or []
       $size     the attached files' bytes, as a person reads them
       $errors   why the delete was refused (list), or []
       $passwordWrong, $nameWrong  which field the refusal was about
       $partial  true just after a run that stopped before the end
     The form posts the module's name (not asked when finishing) and the
     Owner's own password. --}}
@extends('layout')

@section('title', 'Delete the data of ' . $d['name'])

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2>Delete the data of {{ $d['name'] }} <span class="detail">{{ $d['id'] }} {{ $d['version'] }}</span></h2>

	@if ($partial)
	<p class="alert alert-success" role="status">Deleting has not finished: the server stops a page after a short time, and there was more to remove than fits. What is left is below. Finish deleting carries on where it stopped.</p>
	@elseif ($d['deleting'] !== null)
	<p class="alert alert-success" role="status">Deleting its data started at {{ $d['deleting']['at'] }} UTC and stopped before the end. What is left is below. It cannot be switched on until deleting is finished.</p>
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

	@if ($d['deleting'] === null)
	<p>This removes everything the module holds for this account, for good. The module itself stays on the site, off, and can be switched on again later with nothing in it.</p>
	@endif

	@if ($d['plan']['tables'] === [])
	<p>It has no tables, so it holds no rows.</p>
	@else
	<div class="table-responsive">
		<table class="table">
			<thead>
				<tr>
					<th scope="col">Table</th>
					<th scope="col">Rows</th>
					<th scope="col">In the bin</th>
					<th scope="col">{{ bfm_label('comment', true) }}</th>
					<th scope="col">{{ bfm_label('file', true) }}</th>
				</tr>
			</thead>
			<tbody>
				@foreach ($d['plan']['tables'] as $name => $t)
				<tr>
					<td>{{ $name }}</td>
					<td>{{ number_format($t['rows']) }}</td>
					<td>{{ number_format($t['binned']) }}</td>
					<td>{{ number_format($t['comments']) }}</td>
					<td>{{ number_format($t['files']) }}</td>
				</tr>
				@endforeach
			</tbody>
		</table>
	</div>
	@endif

	<p>Also removed:</p>
	<ul>
		<li>every row above, the bin's included, with the {{ bfm_label('comment', true, true, 0) }} and {{ bfm_label('file', true, true, 0) }} on them ({{ $size }}), their tags, follows and "new" marks</li>
		<li>{{ number_format($d['reaches']['search']) }} search {{ $d['reaches']['search'] === 1 ? 'entry' : 'entries' }} and {{ number_format($d['reaches']['notices']) }} {{ $d['reaches']['notices'] === 1 ? 'notification' : 'notifications' }} about its rows</li>
		<li>{{ $d['plan']['settings'] }} of its settings {{ $d['plan']['settings'] === 1 ? 'has' : 'have' }} a value of this account's own; {{ $d['plan']['settings'] === 1 ? 'it goes back' : 'they go back' }} to the module's default</li>
		<li>in the Site log, {{ number_format($d['reaches']['lines']) }} {{ $d['reaches']['lines'] === 1 ? 'line' : 'lines' }} about its rows keep who, when and what kind of change, and lose the values saved and each row's name: they read "(deleted with the module's data)". If it is switched on again, its lines from before this delete stay out of the activity feeds.</li>
		@if ($d['reaches']['projects'] !== [])
		<li>{{ count($d['reaches']['projects']) === 1 ? 'This ' . bfm_label('project', false, true, 0) . ' becomes a plain one' : 'These ' . bfm_label('project', true, true, 0) . ' become plain ones' }}, and the account's words for its kinds go:
			<ul>
				@foreach ($d['reaches']['projects'] as $p)
				<li>{{ $p['name'] }}</li>
				@endforeach
			</ul>
		</li>
		@endif
	</ul>
	<p>Which roles hold its permissions stays as it is.</p>

	@if ($d['deleting'] === null && $d['receipt'] !== null)
	<p class="detail">Your download in this login: {{ $d['receipt']['made_at'] }} UTC, {{ number_format($d['receipt']['row_count']) }} rows and {{ number_format($d['receipt']['file_count']) }} {{ bfm_label('file', $d['receipt']['file_count'] !== 1, true, 0) }}.</p>
	@endif

	@if ($d['refused'] !== [])
	<div class="alert alert-danger" role="alert">
		<ul>
			@foreach ($d['refused'] as $r)
			<li>{{ $r }}</li>
			@endforeach
		</ul>
	</div>
	<p>
		@if (!$d['on'])
		<a href="{{ $base }}/admin/modules/data/{{ $d['id'] }}">Download its data</a> ·
		@endif
		<a href="{{ $base }}/admin/modules">Back to Modules</a>
	</p>
	@else
	<form method="post" action="{{ $base }}/admin/modules/delete/{{ $d['id'] }}" class="form-narrow">
		@csrf
		<input type="text" name="username" autocomplete="username" value="{{ $currentUser->loginName }}" readonly hidden>
		@if ($d['deleting'] === null)
		<div class="mb-3">
			<label class="form-label" for="mdel-name">Type its name, {{ $d['name'] }}, to confirm</label>
			<input class="form-control" id="mdel-name" name="confirm_name" type="text" autocomplete="off" required {{ $nameWrong ? 'aria-invalid=true' : '' }} autofocus>
		</div>
		@endif
		<div class="mb-3">
			<label class="form-label" for="mdel-password">Your own current password</label>
			<input class="form-control" id="mdel-password" name="current_password" type="password" autocomplete="current-password" required data-password-toggle {{ $passwordWrong ? 'aria-invalid=true' : '' }} {{ $d['deleting'] !== null ? 'autofocus' : '' }}>
		</div>
		<p class="form-actions">
			<button type="submit" class="btn btn-danger">{{ $d['deleting'] === null ? 'Delete its data' : 'Finish deleting' }}</button>
			<a class="btn-link-plain" href="{{ $base }}/admin/modules">Cancel</a>
		</p>
	</form>
	@endif
	</div>
	</div>
</main>
@endsection
