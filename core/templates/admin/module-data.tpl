{{-- What a module holds for this account, and its download (M1 Part 17
     step 27b; P17-Q4 A, Q5 A, Q6 A; default theme). Owners of the first
     account only (ModuleAdminService checks; 404 for anyone else). Data:
       $tab     'modules'
       $d       ModuleAdminService::dataPlan(): id, name, version, on,
                plan (tables => name => rows, binned, comments, files,
                bytes; and rows, binned, comments, files, bytes, settings
                in all; fault: why one download cannot carry it, or null),
                receipt (made_at UTC, row_count, file_count, zip_bytes,
                fresh) or null
       $size    the attached files' bytes, as a person reads them
       $errors  why the download was refused (list), or []
       $passwordWrong  the refusal was the password
     The form posts the Owner's password; the answer is the zip itself,
     made while it is sent, so the page stays as it is. --}}
@extends('layout')

@section('title', 'Data of ' . $d['name'])

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2>{{ $d['name'] }} <span class="detail">{{ $d['id'] }} {{ $d['version'] }}</span></h2>
	<p class="sub">What this module holds for this account. It is {{ $d['on'] ? 'on' : 'off' }} here.</p>

	@if ($errors !== [])
	<div class="alert alert-danger" role="alert">
		<ul>
			@foreach ($errors as $e)
			<li>{{ $e }}</li>
			@endforeach
		</ul>
	</div>
	@endif

	@if ($d['plan']['tables'] === [])
	<p>It has no tables, so it holds nothing.</p>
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
	<p>In all: {{ number_format($d['plan']['rows']) }} {{ $d['plan']['rows'] === 1 ? 'row' : 'rows' }}, {{ number_format($d['plan']['comments']) }} {{ bfm_label('comment', $d['plan']['comments'] !== 1, true, 0) }} and {{ number_format($d['plan']['files']) }} {{ bfm_label('file', $d['plan']['files'] !== 1, true, 0) }} ({{ $size }}). {{ $d['plan']['settings'] }} of its settings {{ $d['plan']['settings'] === 1 ? 'has' : 'have' }} a value of this account's own.</p>
	@endif

	@if ($d['receipt'] !== null)
	<p class="alert alert-success" role="status">You downloaded it in this login at {{ $d['receipt']['made_at'] }} UTC: {{ number_format($d['receipt']['row_count']) }} rows and {{ number_format($d['receipt']['file_count']) }} {{ bfm_label('file', $d['receipt']['file_count'] !== 1, true, 0) }}. {{ $d['receipt']['fresh'] ? 'Until an hour after that, this download lets you delete its data.' : 'That was more than an hour ago, so deleting its data needs a new download.' }}</p>
	@endif

	@if ($d['plan']['fault'] !== null)
	<p class="warning">{{ $d['plan']['fault'] }}</p>
	<p><a href="{{ $base }}/admin/modules">Back to Modules</a></p>
	@else
	<p>The download is one zip: a CSV per table with every row, the bin's included, a CSV of the {{ bfm_label('comment', true, true, 0) }} on them, the attached {{ bfm_label('file', true, true, 0) }} themselves, its settings, and a README.txt saying what each part is. Dates and times are UTC. A spreadsheet would run a cell starting with =, +, -, or @ as a formula, so such a cell gets a ' in front unless it is a plain number; nothing else is changed.</p>
	<p>It holds everyone's rows, including rows only their owner sees on the site, so it asks for your password again. Nothing is kept on the server, and the Site log records the download.</p>
	<form method="post" action="{{ $base }}/admin/modules/data/{{ $d['id'] }}" class="form-narrow">
		@csrf
		<input type="text" name="username" autocomplete="username" value="{{ $currentUser->loginName }}" readonly hidden>
		<div class="mb-3">
			<label class="form-label" for="md-password">Your own current password</label>
			<input class="form-control" id="md-password" name="current_password" type="password" autocomplete="current-password" required data-password-toggle {{ $passwordWrong ? 'aria-invalid=true' : '' }} autofocus>
		</div>
		<p class="form-actions">
			<button type="submit" class="btn btn-primary">Download its data</button>
			<a class="btn-link-plain" href="{{ $base }}/admin/modules">Cancel</a>
		</p>
	</form>
	@endif
	</div>
	</div>
</main>
@endsection
