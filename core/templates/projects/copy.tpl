{{-- Copy a project (C2 plan section 11; C1 Q13 B, Q15 C; default theme).
     Works on any project the person may see, archived ones included (as a
     template). Data:
       $head, $tab    for projects/head
       $o             ProjectService::copyOptions(): name, archived, targets
                      [id (null = top level), name, depth, current (where
                      the original is)], subprojects (how many come along
                      with everything ticked), items (likewise), files
                      (likewise; null: no Files box, C4 step 14), canMembers
                      (members.view on the original), anchor (the day a
                      shift starts from, or null when nothing is dated),
                      anchorFrom ('start' = the project's start date,
                      'earliest' = the earliest date in what is copied),
                      max (items at most)
       $values        name, parent ('top' or an id), subprojects, items,
                      files, members (bools), dates (shift, clear, keep),
                      new_start
       $error, $fields  a refusal and each field's own message
       $anchorText    the anchor as words, or null
     Always copied: level names and status labels. Files (C4 Q5 B), when
     ticked: free-standing ones with their folders, and those on copied
     items; each shares the stored file, current version only. Never: done
     marks, the status chosen, comments and their files, the bin, the
     log. --}}
@extends('layout')

@section('title', 'Copy: ' . $head['name'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Copy this {{ bfm_label('project', false, true) }}</h2>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	@if ($o['targets'] === [])
	<p class="current-value">There is nowhere you may put a copy: that needs permission to start {{ bfm_label('project', true, true) }}, or to add them inside one.</p>
	@else
	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/copy">
		@csrf

		<div class="mb-3">
			<label class="form-label" for="copy-name">Name of the copy</label>
			<input class="form-control" type="text" id="copy-name" name="name" value="{{ $values['name'] }}" maxlength="150" required {{ isset($fields['name']) ? 'aria-invalid=true aria-describedby=copy-name-error' : '' }}>
			@if (isset($fields['name']))
			<p class="field-error" id="copy-name-error">{{ $fields['name'] }}</p>
			@endif
		</div>

		<fieldset class="choices">
			<legend class="form-label">Where it goes</legend>
			@if (isset($fields['parent']))
			<p class="field-error">{{ $fields['parent'] }}</p>
			@endif
			<ul class="move-targets">
				@foreach ($o['targets'] as $t)
				<li class="depth-{{ min($t['depth'], 6) }}">
					<label class="form-check">
						<input class="form-check-input" type="radio" name="parent" value="{{ $t['id'] === null ? 'top' : $t['id'] }}" {{ $values['parent'] === ($t['id'] === null ? 'top' : (string) $t['id']) ? 'checked' : '' }} required>
						<span>{{ $t['name'] }}{{ $t['current'] ? ' (where the original is)' : '' }}</span>
					</label>
				</li>
				@endforeach
			</ul>
		</fieldset>

		<fieldset class="choices copy-what">
			<legend class="form-label">What comes along</legend>
			<label class="form-check">
				<input class="form-check-input" type="checkbox" name="subprojects" value="1" {{ $values['subprojects'] ? 'checked' : '' }}>
				<span>{{ bfm_label('project', true) }} inside it ({{ $o['subprojects'] }} you can see)</span>
			</label>
			<label class="form-check">
				<input class="form-check-input" type="checkbox" name="items" value="1" {{ $values['items'] ? 'checked' : '' }}>
				<span>{{ bfm_label('item', true) }} ({{ $o['items'] }}, not done; at most {{ number_format($o['max']) }})</span>
			</label>
			@if ($o['files'] !== null)
			<label class="form-check">
				<input class="form-check-input" type="checkbox" name="files" value="1" {{ $values['files'] ? 'checked' : '' }}>
				<span>{{ bfm_label('file', true) }} ({{ $o['files'] }}): the {{ bfm_label('file', true) }} page with its {{ bfm_label('folder', true, true) }}, and {{ bfm_label('file', true, true) }} on the {{ bfm_label('item', true, true) }} copied; the latest version of each</span>
			</label>
			@endif
			@if ($o['canMembers'])
			<label class="form-check">
				<input class="form-check-input" type="checkbox" name="members" value="1" {{ $values['members'] ? 'checked' : '' }}>
				<span>{{ bfm_label('member', true) }}, with their roles</span>
			</label>
			@endif
			@if (isset($fields['members']))
			<p class="field-error">{{ $fields['members'] }}</p>
			@endif
			<p class="hint">Level names and status labels always come along. Done marks, the status chosen, {{ bfm_label('comment', true, true) }}, {{ bfm_label('file', true, true) }} on {{ bfm_label('comment', true, true) }}, and anything in the bin do not. Someone assigned stays assigned only if they can see the copy's {{ bfm_label('item', true, true) }}{{ $o['canMembers'] ? ': without ' . bfm_label('member', true, true) . ', at the top level that is only you' : '' }}.</p>
		</fieldset>

		<fieldset class="choices copy-dates">
			<legend class="form-label">Dates</legend>
			@if ($o['anchor'] === null)
			<p class="hint">Nothing in it has a date, so this choice changes nothing.</p>
			@endif
			<label class="form-check">
				<input class="form-check-input" type="radio" name="dates" value="shift" {{ $values['dates'] === 'shift' ? 'checked' : '' }}>
				<span>Move every date by the same number of days</span>
			</label>
			@if ($o['anchor'] !== null)
			<div class="mb-3">
				<label class="form-label" for="new-start">New start date</label>
				<input class="form-control" type="date" id="new-start" name="new_start" value="{{ $values['new_start'] }}" {{ isset($fields['new_start']) ? 'aria-invalid=true aria-describedby=new-start-error' : 'aria-describedby=new-start-help' }}>
				@if (isset($fields['new_start']))
				<p class="field-error" id="new-start-error">{{ $fields['new_start'] }}</p>
				@endif
				<p class="form-text" id="new-start-help">
					{{ $o['anchorFrom'] === 'start' ? 'The ' . bfm_label('project', false, true) . ' starts on ' . $anchorText . '.' : 'The earliest date in it is ' . $anchorText . ' (with everything ticked).' }}
					That day moves to the new start, and every other date moves by the same number of days. Dates stay on the same weekday only when they move by a whole number of weeks.
				</p>
			</div>
			@endif
			<label class="form-check">
				<input class="form-check-input" type="radio" name="dates" value="clear" {{ $values['dates'] === 'clear' ? 'checked' : '' }}>
				<span>Clear every date</span>
			</label>
			<label class="form-check">
				<input class="form-check-input" type="radio" name="dates" value="keep" {{ $values['dates'] === 'keep' ? 'checked' : '' }}>
				<span>Keep the dates as they are</span>
			</label>
			@if (isset($fields['dates']))
			<p class="field-error">{{ $fields['dates'] }}</p>
			@endif
		</fieldset>

		<p class="form-actions">
			<button type="submit" class="btn btn-primary">@icon('copy')Make the copy</button>
			<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}">Cancel</a>
		</p>
	</form>
	@endif
</main>
@endsection
