{{-- A module folder already in modules/ made ready (M1 Part 5 step 12,
     P5-Q2 A; default theme): a folder copied by FTP (make its tables),
     files changed since they were checked (accept them), or a table step
     that failed (try again). Owners of the first account only. Data:
       $tab     'modules'
       $m       the module's line from the list: id, name, version, words,
                faults, needs, action (this page's button)
       $errors  why it was refused (list), or []
       $passwordWrong  the refusal was the password
     The folder is checked again when the button is pressed. --}}
@extends('layout')

@section('title', $m['action'] ?? 'Module')

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2>{{ $m['name'] }} <span class="detail">{{ $m['id'] }} {{ $m['version'] }}</span></h2>
	<p class="sub">{{ $m['words'] }}.</p>

	@if ($errors !== [])
	<div class="alert alert-danger" role="alert">
		<ul>
			@foreach ($errors as $e)
			<li>{{ $e }}</li>
			@endforeach
		</ul>
	</div>
	@endif

	@if ($m['faults'] !== [] && $errors === [])
	<ul class="detail">
		@foreach ($m['faults'] as $f)
		<li>{{ $f }}</li>
		@endforeach
	</ul>
	@endif

	@if ($m['action'] !== null)
	<p>The module's files are checked again, its tables are made or added to as its install.cbs says, and it becomes ready. Whether it is on or off for the site does not change.</p> {{-- word: the module's own files on the server --}}
	<form method="post" action="{{ $base }}/admin/modules/accept/{{ $m['id'] }}" class="form-narrow">
		@csrf
		<input type="text" name="username" autocomplete="username" value="{{ $currentUser->loginName }}" readonly hidden>
		<div class="mb-3">
			<label class="form-label" for="ma-password">Your own current password</label>
			<input class="form-control" id="ma-password" name="current_password" type="password" autocomplete="current-password" required data-password-toggle {{ $passwordWrong ? 'aria-invalid=true' : '' }} autofocus>
		</div>
		<p class="form-actions">
			<button type="submit" class="btn btn-primary">{{ $m['action'] }}</button>
			<a class="btn-link-plain" href="{{ $base }}/admin/modules">Cancel</a>
		</p>
	</form>
	@else
	<p><a href="{{ $base }}/admin/modules">Back to Modules</a></p>
	@endif
	</div>
	</div>
</main>
@endsection
