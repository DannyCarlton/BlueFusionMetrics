{{-- The help home (U1 Part 1c; U1-Q8 A, Q9 A; default theme). Data from
     core/pages/help.php:
       $groups   HelpService::groups(): mine (the reader's own groups, in
                 order: core's, then each module's) and others (the rest),
                 each {book, name, title, for, topics: [name, title, href]}
       $typed    what was searched for, or ''
       $results  null (no search) or a list of [title, href, group]
       $project  the project the words are for, or null
       $visitor  true when nobody is logged in: the public topics only
     Every title and address comes from HelpService; printed escaped. --}}
@extends('layout')

@section('title', 'Help')

@section('content')
<main class="boot account help-page">
	@include('title', ['titleIcon' => 'question-circle', 'titleWords' => 'Help'])

	@if (!$visitor)
	<form method="get" action="{{ $base }}/help" class="help-search" role="search">
		@if ($project !== null)
		<input type="hidden" name="p" value="{{ $project }}">
		@endif
		<label class="form-label" for="help-q">Search the help</label>
		<div class="quick-row">
			<input class="form-control" type="search" id="help-q" name="q" value="{{ $typed }}" maxlength="100">
			<button type="submit" class="btn btn-secondary">@icon('search')Search</button>
		</div>
	</form>

	@if ($results !== null)
	<section class="help-results">
		<h2>Topics with "{{ $typed }}"</h2>
		@if ($results === [])
		<p class="sub">No topic holds every word of that. Try fewer words, or look through the topics below.</p>
		@else
		<ul class="help-topics">
			@foreach ($results as $r)
			<li><a href="{{ $r['href'] }}">{{ $r['title'] }}</a> <span class="sub">{{ $r['group'] }}</span></li>
			@endforeach
		</ul>
		@endif
	</section>
	@endif
	@endif

	@if ($groups['mine'] === [] && $groups['others'] === [])
	<p class="sub">The help pages are not there on this site.</p>
	@endif

	@foreach ($groups['mine'] as $g)
	<section class="help-group">
		<h2>{{ $g['title'] }}</h2>
		<p class="sub">For: {{ $g['for'] }}</p>
		<ul class="help-topics">
			@foreach ($g['topics'] as $t)
			<li><a href="{{ $t['href'] }}">{{ $t['title'] }}</a></li>
			@endforeach
		</ul>
	</section>
	@endforeach

	@if ($groups['others'] !== [])
	<details class="help-others">
		<summary>Every other topic</summary>
		@foreach ($groups['others'] as $g)
		<section class="help-group">
			<h2>{{ $g['title'] }}</h2>
			<p class="sub">For: {{ $g['for'] }}</p>
			<ul class="help-topics">
				@foreach ($g['topics'] as $t)
				<li><a href="{{ $t['href'] }}">{{ $t['title'] }}</a></li>
				@endforeach
			</ul>
		</section>
		@endforeach
	</details>
	@endif

	@if ($visitor)
	<p class="sub">Every other topic opens once you <a href="{{ $base }}/login">log in</a>.</p>
	@endif
</main>
@endsection
