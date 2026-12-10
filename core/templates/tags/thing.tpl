{{-- The Tags section on an item's, discussion's or file's page (C5 plan
     section 6; default theme). Included with $tagForm, tags_thing_data():
       projectId    for the addresses
       tags         the thing's tags, by name (badges)
       all          for "Manage tags" holders: every tag in the list, each
                    with on (ticked now); [] otherwise
       can          TagService::abilities(): view, manage, locked
       action       where the picker posts (.../items/{i}/tags), without
                    the install's folder
       noun         "item", "lesson", "discussion", "file": for the words
       max          most tags on one thing (20)
       nameMax      longest tag name (40)
     The picker is a plain form: every tick box is posted at once and the
     thing's tags become exactly those ticked (Q3 A; tagging is not tied to
     the right to change the thing). tags.js adds a filter box and "New
     tag" in place, both shipped hidden. A refusal shows at the top of the
     page. --}}
<section class="tags-section" id="tags" aria-labelledby="tags-heading">
	<h2 id="tags-heading">Tags</h2>

	@if ($tagForm['tags'] === [])
	<p class="current-value">None.</p>
	@else
	<p class="tag-line">
		@include('tags/badges', ['tagList' => $tagForm['tags'], 'tagProject' => $tagForm['projectId']])
	</p>
	@endif

	@if ($tagForm['can']['manage'])
	<details class="tag-picker">
		<summary>Change tags</summary>
		<form method="post" action="{{ $base }}{{ $tagForm['action'] }}" data-tag-form data-new-url="{{ $base }}/projects/{{ $tagForm['projectId'] }}/tags">
			@csrf
			<div class="mb-3" data-tag-filter-row hidden>
				<label class="form-label" for="tag-filter-box">Find a tag</label>
				<input class="form-control" type="search" id="tag-filter-box" autocomplete="off" data-tag-filter>
			</div>
			<fieldset class="tag-choices">
				<legend class="visually-hidden">Tags on this {{ $tagForm['noun'] }}</legend>
				@if ($tagForm['all'] === [])
				<p class="hint" data-tag-empty>This {{ bfm_label('project', false, true) }} has no tags yet. <a href="{{ $base }}/projects/{{ $tagForm['projectId'] }}/tags">Add some on its Tags page</a>.</p>
				@endif
				<div class="tag-boxes" data-tag-boxes>
					@foreach ($tagForm['all'] as $tg)
					<label class="choice-inline" data-tag-name="{{ $tg['name'] }}">
						<input class="form-check-input" type="checkbox" name="tags[]" value="{{ $tg['id'] }}" {{ $tg['on'] ? 'checked' : '' }}>
						@if ($tg['color'] !== null)
						<span class="pcolor pcolor-{{ $tg['color'] }}" aria-hidden="true"></span>
						@endif
						<span>{{ $tg['name'] }}</span>
					</label>
					@endforeach
				</div>
			</fieldset>
			<p class="hint">At most {{ $tagForm['max'] }} on one {{ $tagForm['noun'] }}.</p>

			<div class="mb-3 tag-new" data-tag-new hidden>
				<label class="form-label" for="tag-new-name">New tag</label>
				<div class="quick-row">
					<input class="form-control" type="text" id="tag-new-name" maxlength="{{ $tagForm['nameMax'] }}" autocomplete="off" aria-describedby="tag-new-error" data-tag-new-name>
					<button type="button" class="btn btn-secondary btn-sm" data-tag-new-add>@icon('plus-lg')Add to the list</button>
				</div>
				<p class="field-error" id="tag-new-error" role="alert" data-tag-new-error hidden></p>
			</div>

			<div class="button-row">
				<button type="submit" class="btn btn-primary">@icon('check-lg')Save tags</button>
				<a class="btn-link-plain" href="{{ $base }}/projects/{{ $tagForm['projectId'] }}/tags">Tags page</a>
			</div>
		</form>
	</details>
	@elseif ($tagForm['can']['locked'] !== null)
	<p class="hint">{{ $tagForm['can']['locked'] }}</p>
	@endif
</section>
