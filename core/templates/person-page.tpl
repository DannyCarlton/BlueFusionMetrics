{{-- A person's page, /people/{id} (C8 Q22 A, plan section 10; default
     theme). Anyone who shares a project with them, and users.manage
     (PersonPages decides; anyone else got 404). Data:
       $person  id, name, state ('active', 'off', 'removed'), projects
                ([id, name]: the ones the reader and they both belong to),
                adminHref (their People page, for users.manage, or null)
     Nothing else about them is shown: no login name, no contact address,
     no last login. @plugins('person.details') (M1 Part 6 step 14): what
     modules add about the person, with their id and name only. --}}
@extends('layout')

@section('title')
{{ $person['name'] }}
@endsection

@section('content')
<main class="boot">
	<h1>{{ $person['name'] }}</h1>
	@if ($person['state'] === 'off')
	<p class="sub">Switched off: this person cannot log in.</p>
	@endif
	@if ($person['state'] === 'removed')
	<p class="sub">This person's personal details were removed.</p>
	@endif

	<h2>{{ bfm_label('project', true) }} you both belong to</h2>
	@if ($person['projects'] === [])
	<p class="current-value">None.</p>
	@else
	<ul>
		@foreach ($person['projects'] as $pr)
		<li><a href="{{ $base }}/projects/{{ $pr['id'] }}">{{ $pr['name'] }}</a></li>
		@endforeach
	</ul>
	@endif

	@plugins('person.details', ['person' => bfm_point_person($person)])

	@if ($person['adminHref'] !== null)
	<p class="sub"><a href="{{ $base }}{{ $person['adminHref'] }}">Their People page</a></p>
	@endif
</main>
@endsection
