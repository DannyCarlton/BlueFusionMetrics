{{-- Before marking done, reopening or deleting an item: what it reaches
     (C2 Q5 A, Q6 A; default theme). Done and reopen come here only when
     the click reaches more than the item itself. Data:
       $head, $tab      for projects/head
       $i               the item (ItemService::show())
       $title, $about, $button   heading, plain words, the button's words
       $route           done | reopen | delete (the address it posts to)
       $danger          true for delete (red button)
       $affected        [id, title, level, levelName]: the item first, then
                        those beneath it the click reaches
       $error           a refusal, or null
       $back, $viewQuery where to go afterwards (sent back with the form)
     The list comes from ItemService::affected(); the POST checks again. --}}
@extends('layout')

@section('title', $title . ': ' . $i['title'])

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
		<li>{{ $a['levelName'] !== '' ? $a['levelName'] . ': ' : '' }}{{ $a['title'] }}</li>
		@endforeach
	</ul>

	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/items/{{ $i['id'] }}/{{ $route }}" class="button-row">
		@csrf
		<input type="hidden" name="confirm" value="1">
		<input type="hidden" name="back" value="{{ $back }}">
		<input type="hidden" name="view" value="{{ $viewQuery }}">
		<button type="submit" class="btn {{ $danger ? 'btn-danger' : 'btn-primary' }}">{{ $button }}</button>
		<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/items/{{ $i['id'] }}">Cancel</a>
	</form>
</main>
@endsection
