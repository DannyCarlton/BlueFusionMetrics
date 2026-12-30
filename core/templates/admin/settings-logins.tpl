{{-- The Logins tab (C8 Q16 A, plan section 3; default theme).
     settings.manage only (SettingsService checks). Data:
       $tab        'logins'
       $notice     message after a change, or null
       $error      a refusal, or null (nothing was saved)
       $sections   [title, about, rows]: rows [key, type ('int' or
                   'bool'), label, help, value, min, max, default, id,
                   typed (what to show in the box), isOn (a 'bool' row's
                   box ticked), error (that box's refusal, or null)]
       $authBlock  true while config.php still has an 'auth' block
     Plain form; one Save. Nothing is saved unless every value passes. An
     on/off box sends "0" from the hidden field before it, "1" when
     ticked. --}}
@extends('layout')

@section('title', 'Login settings')

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2 class="said-above">Logins</h2>

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif
	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif
	@if ($authBlock)
	<p class="warning">config.php still has an 'auth' block. The site no longer reads it: these values are the ones in use. Delete the block so nobody edits it and wonders why nothing changes.</p>
	@endif

	<form method="post" action="{{ $base }}/admin/settings/logins" class="form-narrow">
		@csrf
		@foreach ($sections as $sec)
		<fieldset class="choices">
			<legend class="form-label">{{ $sec['title'] }}</legend>
			<p class="hint">{{ $sec['about'] }}</p>
			@foreach ($sec['rows'] as $s)
			<div class="mb-3">
				@if ($s['type'] === 'bool')
				<input type="hidden" name="settings[{{ $s['key'] }}]" value="0">
				<label class="form-check" for="{{ $s['id'] }}">
					<input class="form-check-input" type="checkbox" id="{{ $s['id'] }}" name="settings[{{ $s['key'] }}]" value="1" {{ $s['isOn'] ? 'checked' : '' }} aria-describedby="{{ $s['id'] }}-help">
					<span>{{ $s['label'] }}</span>
				</label>
				@else
				<label class="form-label" for="{{ $s['id'] }}">{{ $s['label'] }}</label>
				<input class="form-control" type="number" id="{{ $s['id'] }}" name="settings[{{ $s['key'] }}]" value="{{ $s['typed'] }}" min="{{ $s['min'] }}" max="{{ $s['max'] }}" step="1" required aria-describedby="{{ $s['id'] }}-help">
				@endif
				@if ($s['error'] !== null)
				<p class="field-error">{{ $s['error'] }}</p>
				@endif
				<p class="form-text" id="{{ $s['id'] }}-help">{{ $s['help'] }}
					@if ($s['type'] === 'bool')
					On to start.
					@else
					{{ $s['min'] }} to {{ $s['max'] }}. Default {{ $s['default'] }}.
					@endif
				</p>
			</div>
			@endforeach
		</fieldset>
		@endforeach
		<p class="form-actions">
			<button type="submit" class="btn btn-primary">@icon('check-lg')Save</button>
		</p>
	</form>
	</div>
	</div>
</main>
@endsection
