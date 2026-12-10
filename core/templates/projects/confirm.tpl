{{-- Before complete, reopen, archive, unarchive or delete: what it will
     reach (C1 Q5 A; default theme). Data:
       $head, $tab     for projects/head
       $action         complete | reopen | archive | unarchive | delete
       $title          heading
       $about          what happens, in plain words
       $button         the button's words
       $danger         true for delete (red button)
       $affected       [id, name, path, note]: the project first, then those
                       beneath it the action reaches; note says why one is
                       treated differently ("already done", "archived on its
                       own", "in the bin on its own")
       $itemWords      how many items the action takes with it, in words
                       (C2 P-1 A), or null when none
       $error          a refusal, or null
     The list comes from ProjectService::affected(), which checks the
     permission the action needs. --}}
@extends('layout')

@section('title', $title . ': ' . $head['name'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>{{ $title }}</h2>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<p>{{ $about }}</p>

	<ul class="affected">
		@foreach ($affected as $a)
		<li>
			{{ $a['path'] }}
			@if ($a['note'] !== '')
			<span class="note-inline">({{ $a['note'] }})</span>
			@endif
		</li>
		@endforeach
	</ul>

	@if ($itemWords !== null)
	<p>{{ $itemWords }}</p>
	@endif

	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/{{ $action }}" class="button-row">
		@csrf
		<button type="submit" class="btn {{ $danger ? 'btn-danger' : 'btn-primary' }}">{{ $button }}</button>
		<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}">Cancel</a>
	</form>
</main>
@endsection
