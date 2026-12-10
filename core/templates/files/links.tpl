{{-- A file's no-login links (C4 plan sections 7 and 9, step 10; default
     theme). Reached from "Share link" beside a file. Data:
       $head, $tab        for projects/head (tab 'overview')
       $notice, $error    after a withdrawal / a refusal, or null
       $fields            refusals beside the form (days)
       $file              the file, as files_rows() gives it (name,
                          kindText, sizeWords, version, ...)
       $locked            why nothing can be shared here (archived), or null
       $shareable         false for a photo kept as it was sent, or a file
                          on a module row (P10b-Q12 A)
       $whyNot            why not, in plain words, when $shareable is false
       $links             FileLinkService::forFile() rows newest first, plus
                          stateText ("Works until ..."), madeText, usesText;
                          state 'live', 'withdrawn' or 'expired'
       $maxDays, $days    the longest a link may work; the form's value
       $made              a link just made, or null: url (shown only now),
                          version, expiresText
       $backPath, $backName  where the file is shown
     The new link's address is shown once, here, in a read-only field.
     copy-link.js shows the "Copy the link" button; without script the
     field's text can be selected and copied by hand. --}}
@extends('layout')

@section('title', 'Links for ' . $file['name'])

@section('scripts')
<script src="{{ bfm_asset($base, 'js/copy-link.js') }}" defer></script>
@endsection

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Links for people without a login</h2>
	<p class="sub">For <strong>{{ $file['name'] }}</strong> ({{ $file['kindText'] }}, {{ $file['sizeWords'] }}), on <a href="{{ $base }}{{ $backPath }}">{{ $backName }}</a>. Anyone who has a link can open the {{ bfm_label('file', false, true) }} without logging in until it expires or is withdrawn. Each opening is recorded.</p>

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif
	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	@if ($made !== null)
	<div class="alert alert-success link-made" role="status">
		<p><strong>Link made.</strong> Copy it now: it is shown only this once. It gives version {{ $made['version'] }} of the {{ bfm_label('file', false, true) }} and works until {{ $made['expiresText'] }}.</p>
		<div class="mb-3">
			<label class="form-label" for="link-url">The link</label>
			<input type="text" id="link-url" class="link-url form-control" value="{{ $made['url'] }}" readonly spellcheck="false">
		</div>
		<p class="button-row">
			<button type="button" class="btn btn-secondary btn-sm" data-copy="link-url" hidden>Copy the link</button>
			<span class="pmeta" data-copy-done hidden>Copied.</span>
		</p>
	</div>
	@endif

	@if ($locked !== null)
	<p class="alert alert-warning">{{ $locked }}</p>
	@elseif (!$shareable)
	<p class="alert alert-warning">{{ $whyNot ?? 'This ' . bfm_label('file', false, true) . ' cannot be shared by link.' }}</p>
	@else
	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/files/{{ $file['id'] }}/links">
		@csrf
		<div class="mb-3">
			<label class="form-label" for="link-days">Works for (days)</label>
			<input class="form-control" type="number" id="link-days" name="days" min="1" max="{{ $maxDays }}" step="1" value="{{ $days }}" required aria-describedby="link-days-help{{ isset($fields['days']) ? ' link-days-error' : '' }}">
			<p class="form-text" id="link-days-help">1 to {{ $maxDays }}. The link gives version {{ $file['version'] }}, the {{ bfm_label('file', false, true) }} as it is now; a later version needs a new link.</p>
			@if (isset($fields['days']))
			<p class="field-error" id="link-days-error">{{ $fields['days'] }}</p>
			@endif
		</div>
		<div class="button-row">
			<button type="submit" class="btn btn-primary">Make a link</button>
		</div>
	</form>
	@endif

	<h3>Links made</h3>
	@if ($links === [])
	<p class="current-value">No links yet.</p>
	@else
	<ul class="plain link-list">
		@foreach ($links as $l)
		<li class="link link-{{ $l['state'] }}" id="link-{{ $l['id'] }}">
			<span class="link-state">{{ $l['stateText'] }}</span>
			<span class="pmeta">Made by {{ $l['createdByName'] }}, {{ $l['madeText'] }}; gives version {{ $l['version'] ?? '?' }}. {{ $l['usesText'] }}</span>
			@if ($l['state'] === 'live')
			<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/files/{{ $file['id'] }}/links/{{ $l['id'] }}/withdraw" class="inline">
				@csrf
				<button type="submit" class="btn-link">Withdraw</button>
			</form>
			@endif
		</li>
		@endforeach
	</ul>
	@endif

	<p class="auth-links"><a href="{{ $base }}{{ $backPath }}">Back to {{ $backName }}</a></p>
</main>
@endsection
