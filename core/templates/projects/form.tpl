{{-- New project, and a project's details (C1 Q1 C, Q12 B, P-1; default
     theme). Data:
       $creating       true for a new project
       $parent         the new project's parent [id, name, ...] or null
       $project, $head the project being edited (show()) and its header
                       data, or null when creating
       $tab            'edit'
       $values         name, description, start_on, due_on, priority,
                       color; when creating also visibility, level_preset,
                       status_preset, tag_preset (C5)
       $error, $fields a refusal and each field's own message
       $colors         the 12 color names (P-6 A)
       $priorities     1 => High, 2 => Normal, 3 => Low
       $help           the Markdown help line
     Creating only:
       $levelOptions, $statusOptions   [key, name] for the two pickers; a
                       sub-project's lists start with '' = same as parent
       $levelData, $statusData         key => rows, for preset-fill.js
       $levelRows      4 rows [name, plural]
       $statusRows     rows [label, tone]
       $tones          tone key => word
       $kindValue      (M1 Part 13 step 23b) the hidden `kind` field: a
                       kind's name, '' for a plain project, or null for
                       none (a sub-project then takes its parent's kind)
       $kind           the kind on here it will have ([label, ...]), or
                       null: "New Course" instead of "New project"; a
                       kind other than its parent's lists its own level
                       names first in $levelOptions
       $tagOptions     [key, name] for "Start tags from" (C5 P-2 A): a
                       sub-project's first choice is '' = a copy of its
                       parent's list (offered only when the person may see
                       those tags); each name lists the tags it brings
     Without script a chosen set is used unless the boxes are filled in;
     with script (preset-fill.js) picking a set fills the boxes. --}}
@extends('layout')

@section('title', $creating ? 'New ' . ($kind !== null ? $kind['label'] : bfm_label('project', false, true)) : $project['name'] . ': details')

{{-- preset-fill.js does nothing on a page without [data-preset-group]. --}}
@section('scripts')
<script src="{{ bfm_asset($base, 'js/preset-fill.js') }}" defer></script>
@endsection

@section('content')
<main class="boot account">
	@if ($creating)
	@include('title', ['titleIcon' => 'plus-lg', 'titleWords' => 'New ' . ($kind !== null ? $kind['label'] : bfm_label('project', false, true))])
	@if ($parent !== null)
	<p class="sub">Inside "{{ $parent['path'] }}".</p>
	@endif
	@else
	@include('projects/head')
	@endif

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<form method="post" action="{{ $base }}{{ $creating ? '/projects/new' : '/projects/' . $project['id'] . '/edit' }}">
		@csrf
		@if ($creating)
		<input type="hidden" name="parent" value="{{ $parent === null ? '' : $parent['id'] }}">
		@if ($kindValue !== null)
		<input type="hidden" name="kind" value="{{ $kindValue }}">
		@endif
		@endif

		<div class="mb-3">
			<label class="form-label" for="name">Name</label>
			<input class="form-control" type="text" id="name" name="name" data-tour="project-name" value="{{ $values['name'] }}" maxlength="150" required {{ isset($fields['name']) ? 'aria-invalid=true aria-describedby=name-error' : '' }}>
			@if (isset($fields['name']))
			<p class="field-error" id="name-error">{{ $fields['name'] }}</p>
			@endif
		</div>

		<div class="mb-3">
			<label class="form-label" for="description">Description</label>
			<textarea class="form-control" id="description" name="description" rows="8" aria-describedby="description-help{{ isset($fields['description']) ? ' description-error' : '' }}">{{ $values['description'] }}</textarea>
			<p class="form-text" id="description-help">{{ $help }}</p>
			@if (isset($fields['description']))
			<p class="field-error" id="description-error">{{ $fields['description'] }}</p>
			@endif
		</div>

		<div class="field-row">
			<div class="mb-3">
				<label class="form-label" for="start_on">Starts</label>
				<input class="form-control" type="date" id="start_on" name="start_on" value="{{ $values['start_on'] }}" {{ isset($fields['start_on']) ? 'aria-invalid=true aria-describedby=start-error' : '' }}>
				@if (isset($fields['start_on']))
				<p class="field-error" id="start-error">{{ $fields['start_on'] }}</p>
				@endif
			</div>
			<div class="mb-3">
				<label class="form-label" for="due_on">Due</label>
				<input class="form-control" type="date" id="due_on" name="due_on" value="{{ $values['due_on'] }}" {{ isset($fields['due_on']) ? 'aria-invalid=true aria-describedby=due-error' : '' }}>
				@if (isset($fields['due_on']))
				<p class="field-error" id="due-error">{{ $fields['due_on'] }}</p>
				@endif
			</div>
		</div>

		<div class="field-row">
			<div class="mb-3">
				<label class="form-label" for="priority">Priority</label>
				<select class="form-select" id="priority" name="priority">
					@foreach ($priorities as $n => $word)
					<option value="{{ $n }}" {{ (string) $n === (string) $values['priority'] ? 'selected' : '' }}>{{ $word }}</option>
					@endforeach
				</select>
				@if (isset($fields['priority']))
				<p class="field-error">{{ $fields['priority'] }}</p>
				@endif
			</div>
			<div class="mb-3">
				<label class="form-label" for="color">Color</label>
				<select class="form-select" id="color" name="color">
					<option value="">No color</option>
					@foreach ($colors as $c)
					<option value="{{ $c }}" {{ $c === $values['color'] ? 'selected' : '' }}>{{ ucfirst($c) }}</option>
					@endforeach
				</select>
				@if (isset($fields['color']))
				<p class="field-error">{{ $fields['color'] }}</p>
				@endif
			</div>
		</div>

		@if ($creating)
		<fieldset class="choices group">
			<legend class="form-label">Who can see it</legend>
			<label class="form-check">
				<input class="form-check-input" type="radio" name="visibility" value="members" {{ $values['visibility'] !== 'open' ? 'checked' : '' }}>
				<span>{{ bfm_label('member', true) }} only</span>
			</label>
			<label class="form-check">
				<input class="form-check-input" type="radio" name="visibility" value="open" {{ $values['visibility'] === 'open' ? 'checked' : '' }}>
				<span>Open: people allowed to see open {{ bfm_label('project', true, true) }} can look without joining</span>
			</label>
		</fieldset>

		<fieldset class="group" data-preset-group="levels" data-preset-sets="{{ bfm_json($levelData) }}">
			<legend>Level names</legend>
			<p class="hint">What the levels inside this {{ bfm_label('project', false, true) }} are called, top level first. Up to four; leave the deeper ones empty to not use them. Changeable later on its Setup page.</p>
			<div class="mb-3">
				<label class="form-label" for="level_preset">Start from</label>
				<select class="form-select" id="level_preset" name="level_preset" data-preset-picker>
					@foreach ($levelOptions as $o)
					<option value="{{ $o['key'] }}" {{ $o['key'] === $values['level_preset'] ? 'selected' : '' }}>{{ $o['name'] }}</option>
					@endforeach
				</select>
				<p class="form-text">Leave the boxes below empty to use this set, or type your own names: what you type is used.</p>
			</div>
			@if (isset($fields['levels']) || isset($fields['level_preset']))
			<p class="field-error">{{ $fields['levels'] ?? $fields['level_preset'] }}</p>
			@endif
			<div class="setup-grid">
				<span class="head" aria-hidden="true">One</span>
				<span class="head" aria-hidden="true">Several</span>
				@foreach ($levelRows as $i => $l)
				<input class="form-control" type="text" name="levels[{{ $i }}][name]" value="{{ $l['name'] }}" maxlength="50" aria-label="Level {{ $i + 1 }} name" data-preset-field="{{ $i }}.name"{{ $i === 0 ? ' data-tour=level-1-name' : '' }}>
				<input class="form-control" type="text" name="levels[{{ $i }}][plural]" value="{{ $l['plural'] }}" maxlength="50" aria-label="Level {{ $i + 1 }}, several" data-preset-field="{{ $i }}.plural"{{ $i === 0 ? ' data-tour=level-1-plural' : '' }}>
				@endforeach
			</div>
		</fieldset>

		<fieldset class="group" data-preset-group="statuses" data-preset-sets="{{ bfm_json($statusData) }}">
			<legend>Status labels</legend>
			<p class="hint">The statuses this {{ bfm_label('project', false, true) }} can be given. Each has a tone, so lists across {{ bfm_label('project', true, true) }} can show what needs attention whatever the words. Changeable later on its Setup page.</p>
			<div class="mb-3">
				<label class="form-label" for="status_preset">Start from</label>
				<select class="form-select" id="status_preset" name="status_preset" data-preset-picker>
					@foreach ($statusOptions as $o)
					<option value="{{ $o['key'] }}" {{ $o['key'] === $values['status_preset'] ? 'selected' : '' }}>{{ $o['name'] }}</option>
					@endforeach
				</select>
				<p class="form-text">Leave the boxes below empty to use this set, or type your own labels: what you type is used.</p>
			</div>
			@if (isset($fields['statuses']) || isset($fields['status_preset']))
			<p class="field-error">{{ $fields['statuses'] ?? $fields['status_preset'] }}</p>
			@endif
			<div class="setup-grid labels">
				<span class="head" aria-hidden="true">Label</span>
				<span class="head" aria-hidden="true">Tone</span>
				@foreach ($statusRows as $i => $s)
				<input class="form-control" type="text" name="statuses[{{ $i }}][label]" value="{{ $s['label'] }}" maxlength="50" aria-label="Status label {{ $i + 1 }}" data-preset-field="{{ $i }}.label">
				<select class="form-select" name="statuses[{{ $i }}][tone]" aria-label="Tone of status label {{ $i + 1 }}" data-preset-field="{{ $i }}.tone">
					@foreach ($tones as $key => $word)
					<option value="{{ $key }}" {{ $key === $s['tone'] ? 'selected' : '' }}>{{ $word }}</option>
					@endforeach
				</select>
				@endforeach
			</div>
		</fieldset>

		<fieldset class="group">
			<legend>Tags</legend>
			<div class="mb-3">
				<label class="form-label" for="tag_preset">Start tags from</label>
				<select class="form-select" id="tag_preset" name="tag_preset" {{ isset($fields['tag_preset']) ? 'aria-invalid=true aria-describedby=tag-preset-error' : '' }}>
					@foreach ($tagOptions as $o)
					<option value="{{ $o['key'] }}" {{ $o['key'] === $values['tag_preset'] ? 'selected' : '' }}>{{ $o['name'] }}</option>
					@endforeach
				</select>
				<p class="form-text">Labels for its {{ bfm_label('item', true, true) }}, {{ bfm_label('discussion', true, true) }} and {{ bfm_label('file', true, true) }}. Tags can be added, renamed and deleted later on its Tags page.</p>
				@if (isset($fields['tag_preset']))
				<p class="field-error" id="tag-preset-error">{{ $fields['tag_preset'] }}</p>
				@endif
			</div>
		</fieldset>
		@endif

		<p class="form-actions">
			<button type="submit" class="btn btn-primary" data-tour="project-create">@icon('check-lg'){{ $creating ? 'Create' : 'Save' }}</button>
			<a class="btn-link-plain" href="{{ $base }}{{ $creating ? ($parent === null ? '/projects' : '/projects/' . $parent['id']) : '/projects/' . $project['id'] }}">Cancel</a>
		</p>
	</form>
</main>
@endsection
