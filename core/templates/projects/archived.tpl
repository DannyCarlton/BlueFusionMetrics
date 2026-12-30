{{-- Archived projects the person may see (C1 Q3 B; default theme): the
     ones archived themselves, not everything inside them. Data:
       $rows          [id, name, path, archivedAt, archivedText] --}}
@extends('layout')

@section('title', 'Archived ' . bfm_label('project', true, true))

@section('content')
<main class="boot account">
	@include('title', ['titleIcon' => 'archive', 'titleWords' => 'Archived ' . bfm_label('project', true, true)])
	<p class="sub">Archived {{ bfm_label('project', true, true) }} can be seen but not changed. Open one to unarchive it.</p>

	@if ($rows === [])
	<p class="current-value">Nothing archived.</p>
	@else
	<ul class="ptree">
		@foreach ($rows as $r)
		<li>
			<a class="pname" href="{{ $base }}/projects/{{ $r['id'] }}">{{ $r['path'] }}</a>
			<span class="pmeta row-due"><span class="row-word">Archived<span class="row-gap"> </span></span><span class="row-date">{{ $r['archivedText'] }}</span></span>
		</li>
		@endforeach
	</ul>
	@endif

	<p class="auth-links"><a href="{{ $base }}/projects">All {{ bfm_label('project', true, true) }}</a></p>
</main>
@endsection
