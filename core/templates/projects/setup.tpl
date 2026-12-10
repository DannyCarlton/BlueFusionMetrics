{{-- A project's level names and status labels (C1 Q12 B, P-1, P-1a; plan
     section 6; default theme). Data:
       $head, $tab     for projects/head (tab 'setup')
       $error, $fields a refusal and its message per part (levels, statuses)
       $levelRows      4 rows [name, plural]
       $statusRows     rows [id, label, tone]: this project's labels (id
                       kept, so a renamed label keeps the status that uses
                       it), then empty rows to add more (up to 12)
       $tones          tone key => word
       $current        the label in use as this project's status, or null
       $kindForm       (M1 Part 13 step 23b; P13-Q3 A, Q4 A, Q6 A) the kind
                       form, its own POST (part=kind): show (any kind on
                       here, or one stored), current (show()'s kindInfo, or
                       null for plain), chosen (the selected value), options
                       (the kinds on here). A kind of a module that is off
                       is named, kept selected and never offered
     Clearing a label's box removes the label; if it is the one in use, the
     project's status is cleared. Renaming keeps it. --}}
@extends('layout')

@section('title', $head['name'] . ': setup')

@section('content')
<main class="boot account">
	@include('projects/head')

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	@if ($kindForm['show'])
	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/setup">
		@csrf
		<input type="hidden" name="part" value="kind">

		<fieldset class="group">
			<legend>Kind</legend>
			@if ($kindForm['current'] !== null && !$kindForm['current']['on'])
			<p class="current-value">{{ $kindForm['current']['label'] }}: {{ $kindForm['current']['moduleName'] }} is off for this account, so this {{ bfm_label('project', false, true) }} acts as a plain one for now. Its kind stays {{ $kindForm['current']['label'] }}: switching the module on again brings its pages back.</p>
			@endif
			<p class="hint">A module's kind of {{ bfm_label('project', false, true) }} brings that module's pages here. A kind can be left only while nothing of its module is in this {{ bfm_label('project', false, true) }}, the bin included.</p>
			@if (isset($fields['kind']))
			<p class="field-error" id="kind-error">{{ $fields['kind'] }}</p>
			@endif
			<div class="mb-3">
				<label class="form-label" for="kind">Kind</label>
				<select class="form-select" id="kind" name="kind" {{ isset($fields['kind']) ? 'aria-invalid=true aria-describedby=kind-error' : '' }}>
					@if ($kindForm['current'] !== null && !$kindForm['current']['on'])
					<option value="{{ $kindForm['current']['name'] }}" {{ $kindForm['chosen'] === $kindForm['current']['name'] ? 'selected' : '' }}>{{ $kindForm['current']['label'] }} (its module is off)</option>
					@endif
					<option value="" {{ $kindForm['chosen'] === '' ? 'selected' : '' }}>Plain {{ bfm_label('project', false, true, 0) }}</option>
					@foreach ($kindForm['options'] as $k)
					<option value="{{ $k['name'] }}" {{ $kindForm['chosen'] === $k['name'] ? 'selected' : '' }}>{{ $k['label'] }} ({{ $k['moduleName'] }}; levels {{ implode(', ', array_column($k['levels'], 'name')) }})</option>
					@endforeach
				</select>
			</div>
			@if ($kindForm['options'] !== [])
			<label class="form-check">
				<input class="form-check-input" type="checkbox" name="use_levels" value="1">
				@if (count($kindForm['options']) === 1)
				<span>Also use {{ $kindForm['options'][0]['label'] }}'s level names ({{ implode(', ', array_column($kindForm['options'][0]['levels'], 'name')) }})</span>
				@else
				<span>Also use the chosen kind's level names (shown beside each kind)</span>
				@endif
			</label>
			@endif
		</fieldset>

		<p class="form-actions">
			<button type="submit" class="btn btn-secondary btn-sm">Change the kind</button>
		</p>
	</form>
	@endif

	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/setup">
		@csrf

		<fieldset class="group">
			<legend>Level names</legend>
			<p class="hint">What the levels inside this {{ bfm_label('project', false, true) }} are called, top level first. Leave the deeper ones empty to not use them. Changing a name here does not change {{ bfm_label('project', true, true) }} inside this one: each has its own.</p>
			@if (isset($fields['levels']))
			<p class="field-error">{{ $fields['levels'] }}</p>
			@endif
			<div class="setup-grid">
				<span class="head" aria-hidden="true">One</span>
				<span class="head" aria-hidden="true">Several</span>
				@foreach ($levelRows as $i => $l)
				<input class="form-control" type="text" name="levels[{{ $i }}][name]" value="{{ $l['name'] }}" maxlength="50" aria-label="Level {{ $i + 1 }} name">
				<input class="form-control" type="text" name="levels[{{ $i }}][plural]" value="{{ $l['plural'] }}" maxlength="50" aria-label="Level {{ $i + 1 }}, several">
				@endforeach
			</div>
		</fieldset>

		<fieldset class="group">
			<legend>Status labels</legend>
			<p class="hint">Rename a label freely: the status stays. Clear a label's box to remove it.
			@if ($current !== null)
			"{{ $current }}" is this {{ bfm_label('project', false, true) }}'s status now: removing it clears the status.
			@endif
			</p>
			@if (isset($fields['statuses']))
			<p class="field-error">{{ $fields['statuses'] }}</p>
			@endif
			<div class="setup-grid labels">
				<span class="head" aria-hidden="true">Label</span>
				<span class="head" aria-hidden="true">Tone</span>
				@foreach ($statusRows as $i => $s)
				<input type="hidden" name="statuses[{{ $i }}][id]" value="{{ $s['id'] }}">
				<input class="form-control" type="text" name="statuses[{{ $i }}][label]" value="{{ $s['label'] }}" maxlength="50" aria-label="Status label {{ $i + 1 }}">
				<select class="form-select" name="statuses[{{ $i }}][tone]" aria-label="Tone of status label {{ $i + 1 }}">
					@foreach ($tones as $key => $word)
					<option value="{{ $key }}" {{ $key === $s['tone'] ? 'selected' : '' }}>{{ $word }}</option>
					@endforeach
				</select>
				@endforeach
			</div>
		</fieldset>

		<p class="form-actions">
			<button type="submit" class="btn btn-primary">@icon('check-lg')Save</button>
			<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}">Cancel</a>
		</p>
	</form>
</main>
@endsection
