{{-- "Add several" (C2 plan section 10; Q13 B; default theme). One item per
     line; a line indented one step further than the line above (a tab, or
     two spaces) becomes its child. Preview first: nothing is saved until
     "Add them" is pressed with no line marked. Data:
       $head, $tab   for projects/head
       $parent       the item they go beneath (ItemService::show()), or null
                     for the project's top
       $level        the level an unindented line gets
       $steps        [indent, plural]: what each indent makes, from $level
                     to the deepest level the project names
       $text         the text as typed
       $checked      a preview has been made ($rows is it)
       $rows         [line, depth, shownDepth, level, levelName, title,
                     error (what is wrong, or null)]
       $errors       how many lines are wrong
       $error        a refusal, or null; $fields['text'] its words for the box
       $max          the most lines at once
     Works without script. The same form posts both buttons; the service
     reads the text afresh on save. --}}
@extends('layout')

@section('title', 'Add several: ' . $head['name'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Add several{{ $parent !== null ? ' beneath "' . $parent['title'] . '"' : '' }}</h2>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<p>One per line, up to {{ $max }}. Each line indented one step further than the line above goes beneath it: press the space bar twice for a step (a tab works too, when pasting). Only titles are added; set dates and who does them afterwards.</p>
	<ul class="plain">
		@foreach ($steps as $s)
		<li>{{ $s['indent'] === 0 ? 'Not indented' : ($s['indent'] === 1 ? 'Indented one step' : 'Indented ' . $s['indent'] . ' steps') }}: {{ $s['plural'] }}</li>
		@endforeach
	</ul>

	@if ($checked)
	<h3>{{ $errors === 0 ? 'This will be added' : 'Correct the marked lines' }}</h3>
	<ul class="several-preview">
		@foreach ($rows as $r)
		<li class="depth-{{ $r['shownDepth'] }}{{ $r['error'] !== null ? ' several-wrong' : '' }}">
			<span class="line-no">{{ $r['line'] }}</span>
			@if ($r['levelName'] !== '')
			<span class="pmeta">{{ $r['levelName'] }}</span>
			@endif
			{{ $r['title'] }}
			@if ($r['error'] !== null)
			<strong>{{ $r['error'] }}</strong>
			@endif
		</li>
		@endforeach
	</ul>
	@endif

	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/items/several">
		@csrf
		<input type="hidden" name="parent" value="{{ $parent['id'] ?? '' }}">
		<div class="mb-3">
			<label class="form-label" for="several-text">Lines</label>
			<textarea id="several-text" name="text" rows="14" class="several-text form-control" required {{ isset($fields['text']) ? 'aria-invalid=true aria-describedby=several-text-error' : '' }}>{{ $text }}</textarea>
			@if (isset($fields['text']))
			<p class="field-error" id="several-text-error">{{ $fields['text'] }}</p>
			@endif
		</div>
		<p class="form-actions">
			@if ($checked && $errors === 0)
			<button type="submit" name="action" value="save" class="btn btn-primary">@icon('plus-lg')Add {{ count($rows) === 1 ? 'it' : 'these ' . count($rows) }}</button>
			<button type="submit" name="action" value="preview" class="btn btn-secondary btn-sm">Check again</button>
			@else
			<button type="submit" name="action" value="preview" class="btn btn-primary">Preview</button>
			@endif
			<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}{{ $parent !== null ? '/items/' . $parent['id'] : '#items' }}">Cancel</a>
		</p>
	</form>
</main>
@endsection
