{{-- Add a file kind: the second confirm (C4 step 15, plan section 3,
     F2; default theme). settings.manage only. Data:
       $tab      'file-kinds'
       $plan     FileSettingsService::planAdd(): state ('warning' or
                 'plain'), key, label, reason
       $warning  true for a warning-list kind
       $error    "Tick the box...", or null
     A warning-list kind: the danger in plain words, a tick box that must
     be ticked, and "Add it". A plain kind: one button. Nothing is added
     by opening this page. --}}
@extends('layout')

@section('title', 'Add ' . $plan['label'])

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2>Add {{ $plan['label'] }}</h2>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<form method="post" action="{{ $base }}/admin/settings/file-kinds/add" class="form-narrow">
		@csrf
		<input type="hidden" name="kind" value="{{ $plan['key'] }}">
		<input type="hidden" name="step" value="confirm">
		@if ($warning)
		<div class="warning" role="note">
			<p><strong>This kind of file can harm the people who open it.</strong></p> {{-- word: a computer file --}}
			<p>{{ $plan['reason'] }}</p>
			<p>Once added, anyone who may upload files can upload it, and anyone who may see it can download it. This site cannot tell a safe one from a harmful one.</p> {{-- word: computer files --}}
		</div>
		<label class="form-check">
			<input class="form-check-input" type="checkbox" name="confirm" value="1" required>
			<span>I have read this and want {{ $plan['label'] }} accepted on this site.</span>
		</label>
		@else
		<input type="hidden" name="confirm" value="1">
		<p>Files ending {{ $plan['label'] }} will be accepted. They are always downloaded, never shown on the page.</p> {{-- word: computer files by their ending --}}
		@endif
		<p class="form-actions">
			<button type="submit" class="btn {{ $warning ? 'btn-danger' : 'btn-primary' }}">@icon('plus-lg')Add it</button>
			<a class="btn-link-plain" href="{{ $base }}/admin/settings/file-kinds">Cancel</a>
		</p>
	</form>
	</div>
	</div>
</main>
@endsection
