{{-- Move a project (C1 Q6 A; default theme): step 1, where to. Step 2
     (move-review) shows who gains and who loses access before anything is
     saved. Data:
       $head, $tab    for projects/head
       $targets       [id (null = top level), name, depth, current]: places
                      the person may move it to (where they may add
                      projects); never the project itself or anything inside
                      it, nothing archived or in the bin
       $anywhere      true when at least one target is not its current place
       $error         a refusal, or null --}}
@extends('layout')

@section('title', 'Move: ' . $head['name'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Move to</h2>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	@if (!$anywhere)
	<p class="current-value">There is nowhere you may move it to.</p>
	@else
	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/move/review">
		@csrf
		<fieldset class="choices">
			<legend class="visually-hidden">New place</legend>
			<ul class="move-targets">
				@foreach ($targets as $t)
				<li class="depth-{{ min($t['depth'], 6) }}">
					<label class="form-check">
						<input class="form-check-input" type="radio" name="parent" value="{{ $t['id'] === null ? 'top' : $t['id'] }}" {{ $t['current'] ? 'disabled' : '' }} required>
						<span>{{ $t['name'] }}{{ $t['current'] ? ' (here now)' : '' }}</span>
					</label>
				</li>
				@endforeach
			</ul>
		</fieldset>
		<p class="form-actions">
			<button type="submit" class="btn btn-primary">Check who this affects</button>
			<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}">Cancel</a>
		</p>
	</form>
	@endif
</main>
@endsection
