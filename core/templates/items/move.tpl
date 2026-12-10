{{-- Move an item (C2 Q10 B with Q1 A; default theme): step 1, where to.
     It keeps its level, so it can go only beneath an item one level above
     it (or to the top of a project, for a top-level item), in this project
     or another where the person may change any item, and only where the
     project names enough levels for everything beneath it. Step 2
     (move-review) shows who gains and who loses sight of it before anything
     is saved. Data:
       $head, $tab      for projects/head
       $i               the item (ItemService::show())
       $groups          [name, here, places [value, title, current]]: one per
                        project; value is "projectId-parentId" or
                        "projectId-top"
       $anywhere        at least one place is not where it is now
       $error           a refusal, or null --}}
@extends('layout')

@section('title', 'Move: ' . $i['title'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Move "{{ $i['title'] }}"</h2>
	<p class="sub">It keeps its level ({{ $i['levelName'] }}) and takes everything beneath it along.</p>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	@if (!$anywhere)
	<p class="current-value">There is nowhere you may move it to.</p>
	@else
	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/items/{{ $i['id'] }}/move/review">
		@csrf
		@foreach ($groups as $g)
		<fieldset class="choices group">
			<legend class="form-label">{{ $g['name'] }}{{ $g['here'] ? ' (this ' . bfm_label('project', false, true) . ')' : '' }}</legend>
			<ul class="move-targets">
				@foreach ($g['places'] as $t)
				<li>
					<label class="form-check">
						<input class="form-check-input" type="radio" name="to" value="{{ $t['value'] }}" {{ $t['current'] ? 'disabled' : '' }} required>
						<span>{{ $t['title'] }}{{ $t['current'] ? ' (here now)' : '' }}</span>
					</label>
				</li>
				@endforeach
			</ul>
		</fieldset>
		@endforeach
		<p class="form-actions">
			<button type="submit" class="btn btn-primary">Check who this affects</button>
			<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/items/{{ $i['id'] }}">Cancel</a>
		</p>
	</form>
	@endif
</main>
@endsection
