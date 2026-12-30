{{-- Every project, for administrators (B3 plan section 11; C1 links each to
     its project page; default theme). Data:
       $tab          'projects'
       $projects     list of [id, name, depth, visibility, visible]: every
                     project the person may see; for projects.join_any
                     holders, every other one too (visible = false), so an
                     administrator can find one to join. A project's page
                     offers Join to someone who may join but is not in it --}}
@extends('layout')

@section('title', 'All ' . bfm_label('project', true, true))

@section('content')
<main class="boot account">
	@include('admin/title')
	<div class="access-cols">
	@include('admin/nav')
	<div class="page-main access-main">

	<h2 class="said-above">All {{ bfm_label('project', true, true) }}</h2>

	@if ($projects === [])
	<p class="current-value">No {{ bfm_label('project', true, true) }} you can see yet.</p>
	@else
	<ul class="project-tree">
		@foreach ($projects as $p)
		<li class="depth-{{ min($p['depth'], 6) }}">
			<a href="{{ $base }}/projects/{{ $p['id'] }}">{{ $p['name'] }}</a>
			@if ($p['visibility'] === 'open')
			<span class="badge text-bg-secondary">open</span>
			@endif
			@if (!$p['visible'])
			<span class="badge text-bg-warning">not joined</span>
			@endif
		</li>
		@endforeach
	</ul>
	@endif
	</div>
	</div>
</main>
@endsection
