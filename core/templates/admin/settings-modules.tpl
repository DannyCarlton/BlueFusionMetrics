{{-- The Module settings tab (M1 Part 6 step 13, P6-Q2 A; default theme).
     settings.manage only (ModuleSettingsService checks). Not the Modules
     tab, which adds and switches modules (Owners of the first account).
     Data:
       $tab        'module-settings'
       $notice     message after a change, or null
       $error      a refusal, or null (nothing was saved)
       $modules    each module on for this account that has settings:
                   [id, name, rows]; rows [name, type ('int', 'bool',
                   'choice' or 'text'), label, help, id, typed (what to
                   show), isOn (a 'bool' row's box ticked), min, max,
                   choices, multiline (a long text box), hint (the line
                   under the box: module.json's help, then what it may
                   hold and how it starts), error (that box's refusal,
                   or null)]
     Plain form; one Save. Nothing is saved unless every value passes. An
     on/off box sends "0" from the hidden field before it, "1" when
     ticked. A module that is switched off keeps its values and is not
     listed. --}}
@extends('layout')

@section('title', 'Module settings')

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2 class="said-above">Module settings</h2>

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif
	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	@if ($modules === [])
	<p>No module that is switched on for this site has settings.</p>
	@else
	<p class="hint">Settings of the modules switched on for this site. A module that is switched off keeps its values and is not listed here.</p>

	<form method="post" action="{{ $base }}/admin/settings/modules" class="form-narrow">
		@csrf
		@foreach ($modules as $m)
		<fieldset class="choices">
			<legend class="form-label">{{ $m['name'] }}</legend>
			@foreach ($m['rows'] as $s)
			<div class="mb-3">
				@if ($s['type'] === 'bool')
				<input type="hidden" name="settings[{{ $s['name'] }}]" value="0">
				<label class="form-check" for="{{ $s['id'] }}">
					<input class="form-check-input" type="checkbox" id="{{ $s['id'] }}" name="settings[{{ $s['name'] }}]" value="1" {{ $s['isOn'] ? 'checked' : '' }} aria-describedby="{{ $s['id'] }}-help">
					<span>{{ $s['label'] }}</span>
				</label>
				@elseif ($s['type'] === 'int')
				<label class="form-label" for="{{ $s['id'] }}">{{ $s['label'] }}</label>
				<input class="form-control" type="number" id="{{ $s['id'] }}" name="settings[{{ $s['name'] }}]" value="{{ $s['typed'] }}" min="{{ $s['min'] }}" max="{{ $s['max'] }}" step="1" required aria-describedby="{{ $s['id'] }}-help">
				@elseif ($s['type'] === 'choice')
				<label class="form-label" for="{{ $s['id'] }}">{{ $s['label'] }}</label>
				<select class="form-select" id="{{ $s['id'] }}" name="settings[{{ $s['name'] }}]" aria-describedby="{{ $s['id'] }}-help">
					@foreach ($s['choices'] as $choice)
					<option value="{{ $choice }}" {{ $choice === $s['typed'] ? 'selected' : '' }}>{{ $choice }}</option>
					@endforeach
				</select>
				@elseif ($s['multiline'])
				<label class="form-label" for="{{ $s['id'] }}">{{ $s['label'] }}</label>
				<textarea class="form-control" id="{{ $s['id'] }}" name="settings[{{ $s['name'] }}]" rows="4" maxlength="{{ $s['max'] }}" aria-describedby="{{ $s['id'] }}-help">{{ $s['typed'] }}</textarea>
				@else
				<label class="form-label" for="{{ $s['id'] }}">{{ $s['label'] }}</label>
				<input class="form-control" type="text" id="{{ $s['id'] }}" name="settings[{{ $s['name'] }}]" value="{{ $s['typed'] }}" maxlength="{{ $s['max'] }}" aria-describedby="{{ $s['id'] }}-help">
				@endif
				@if ($s['error'] !== null)
				<p class="field-error">{{ $s['error'] }}</p>
				@endif
				<p class="form-text" id="{{ $s['id'] }}-help">{{ $s['hint'] }}</p>
			</div>
			@endforeach
		</fieldset>
		@endforeach
		<p class="form-actions">
			<button type="submit" class="btn btn-primary">@icon('check-lg')Save</button>
		</p>
	</form>
	@endif
	</div>
	</div>
</main>
@endsection
