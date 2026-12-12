{{-- Add an item, or change one (C2 Q2 B, Q3 D, Q4 B; default theme). Data:
       $head, $tab      for projects/head (tab 'overview')
       $creating        true when adding
       $item            the item being changed (ItemService::show()), or
                        null when adding
       $parent          the new item's parent (show()), or null for the top
                        of the project
       $levelName       the level's name in this project ("Lesson"), for the
                        heading
       $values          title, notes, start_on, due_on, due_time, priority,
                        assignees (ids), one_each
       $chosen          assignee id => anything, for the boxes
       $error, $fields  a refusal and each field's own message
       $people          [id, name]: who may be assigned (can see this
                        project's items now). When changing, someone already
                        assigned who no longer can is listed from $item.
       $priorities      1 => High, 2 => Normal, 3 => Low
       $help            the Markdown help line
       $zone            the time zone a due time is typed in (section 6)
       $back, $viewQuery where to go afterwards: 'item' (the parent's page)
                        or the project page in that view
     Changing has two forms, each its own save: details, and who it is
     assigned to ("one each" only when adding: it makes one item per
     person, Q3 D). --}}
@extends('layout')

@section('title', $creating ? 'New ' . bfm_mid($levelName) : 'Change: ' . $item['title'])

@section('content')
<main class="boot account">
	@include('projects/head')

	@if ($creating)
	<h2>New {{ bfm_mid($levelName) }}</h2>
	@if ($parent !== null)
	<p class="sub">Beneath "{{ $parent['title'] }}".</p>
	@endif
	@else
	<h2>Change {{ bfm_mid($levelName) }}: {{ $item['title'] }}</h2>
	@endif

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/items/{{ $creating ? 'new' : $item['id'] . '/edit' }}">
		@csrf
		@if ($creating)
		<input type="hidden" name="parent" value="{{ $parent === null ? '' : $parent['id'] }}">
		<input type="hidden" name="back" value="{{ $back }}">
		<input type="hidden" name="view" value="{{ $viewQuery }}">
		@else
		<input type="hidden" name="part" value="details">
		@endif

		<div class="mb-3">
			<label class="form-label" for="title">Title</label>
			<input class="form-control" type="text" id="title" name="title" data-tour="item-title" value="{{ $values['title'] }}" maxlength="250" required {{ isset($fields['title']) ? 'aria-invalid=true aria-describedby=title-error' : '' }}>
			@if (isset($fields['title']))
			<p class="field-error" id="title-error">{{ $fields['title'] }}</p>
			@endif
		</div>

		<div class="mb-3">
			<label class="form-label" for="notes">Notes</label>
			<textarea class="form-control" id="notes" name="notes" rows="6" aria-describedby="notes-help{{ isset($fields['notes']) ? ' notes-error' : '' }}">{{ $values['notes'] }}</textarea>
			<p class="form-text" id="notes-help">{{ $help }}</p>
			@if (isset($fields['notes']))
			<p class="field-error" id="notes-error">{{ $fields['notes'] }}</p>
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
				<input class="form-control" type="date" id="due_on" name="due_on" data-tour="item-due" value="{{ $values['due_on'] }}" {{ isset($fields['due_on']) ? 'aria-invalid=true aria-describedby=due-error' : '' }}>
				@if (isset($fields['due_on']))
				<p class="field-error" id="due-error">{{ $fields['due_on'] }}</p>
				@endif
			</div>
			<div class="mb-3">
				<label class="form-label" for="due_time">Due time <span class="optional">(optional)</span></label>
				<input class="form-control" type="time" id="due_time" name="due_time" value="{{ $values['due_time'] }}" aria-describedby="due-time-help{{ isset($fields['due_time']) ? ' due-time-error' : '' }}" {{ isset($fields['due_time']) ? 'aria-invalid=true' : '' }}>
				<p class="form-text" id="due-time-help">In {{ $zone }}. Leave it empty for any time that day.</p>
				@if (isset($fields['due_time']))
				<p class="field-error" id="due-time-error">{{ $fields['due_time'] }}</p>
				@endif
			</div>
		</div>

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

		@if ($creating)
		<fieldset class="choices group">
			<legend class="form-label">Assigned to</legend>
			@if ($people === [])
			<p class="hint">Nobody can see this {{ bfm_label('project', false, true) }}'s {{ bfm_label('item', true, true) }} yet.</p>
			@else
			<div class="people-list">
				@foreach ($people as $person)
				<label class="form-check">
					<input class="form-check-input" type="checkbox" name="assignees[]" value="{{ $person['id'] }}" {{ isset($chosen[$person['id']]) ? 'checked' : '' }}>
					<span>{{ $person['name'] }}</span>
				</label>
				@endforeach
			</div>
			<label class="form-check one-each">
				<input class="form-check-input" type="checkbox" name="one_each" value="1" {{ $values['one_each'] ? 'checked' : '' }}>
				<span>One each: make one {{ bfm_mid($levelName) }} for each person ticked</span>
				<span class="choice-hint form-text d-block">Without this, one {{ bfm_mid($levelName) }} is shared and is done when any of them marks it done.</span>
			</label>
			@endif
			@if (isset($fields['assignees']))
			<p class="field-error">{{ $fields['assignees'] }}</p>
			@endif
		</fieldset>
		@endif

		<p class="form-actions">
			<button type="submit" class="btn btn-primary" data-tour="item-add">@icon('check-lg'){{ $creating ? 'Add' : 'Save details' }}</button>
			@if ($creating)
			<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}{{ $back === 'item' && $parent !== null ? '/items/' . $parent['id'] : ($viewQuery !== '' ? '?' . $viewQuery : '') . '#items' }}">Cancel</a>
			@else
			<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/items/{{ $item['id'] }}">Cancel</a>
			@endif
		</p>
	</form>

	@if (!$creating)
	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/items/{{ $item['id'] }}/edit">
		@csrf
		<input type="hidden" name="part" value="assignees">
		<fieldset class="choices group">
			<legend class="form-label">Assigned to</legend>
			<div class="people-list">
				@foreach ($people as $person)
				<label class="form-check">
					<input class="form-check-input" type="checkbox" name="assignees[]" value="{{ $person['id'] }}" {{ isset($chosen[$person['id']]) ? 'checked' : '' }}>
					<span>{{ $person['name'] }}</span>
				</label>
				@endforeach
				@foreach ($item['assignees'] as $a)
				@if ($a['lost'])
				<label class="form-check">
					<input class="form-check-input" type="checkbox" name="assignees[]" value="{{ $a['id'] }}" {{ isset($chosen[$a['id']]) ? 'checked' : '' }}>
					<span>{{ $a['name'] }}</span>
					<span class="badge text-bg-warning">no longer in this {{ bfm_label('project', false, true) }}</span>
				</label>
				@endif
				@endforeach
			</div>
			<p class="hint">Someone who can no longer see this {{ bfm_label('project', false, true) }}'s {{ bfm_label('item', true, true) }} stays assigned until unticked, and cannot be ticked again.</p>
			@if (isset($fields['assignees']))
			<p class="field-error">{{ $fields['assignees'] }}</p>
			@endif
		</fieldset>
		<p class="form-actions">
			<button type="submit" class="btn btn-secondary btn-sm">@icon('check-lg')Save who it is assigned to</button>
		</p>
	</form>
	@endif
</main>
@endsection
