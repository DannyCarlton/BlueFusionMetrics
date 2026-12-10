{{-- A comment's earlier versions (C3 P-1 B; default theme): every text it
     has had, oldest first, then its text now. Open to anyone who can see
     the comment. With "Change any comment" each earlier version can be
     removed (P-4 A: at once, no bin, after a confirm page). Data:
       $head, $tab        for projects/head
       $notice, $error    after a removal / a refusal, or null
       $c                 the comment (CommentService::show() plus byText,
                          createdText)
       $thingPath         its thing's page, without the folder
       $thingName         its thing's title
       $versions          CommentService::versions() rows [id (null for
                          now), html (built by Markdown::toHtml, every tag
                          its own), writtenAt, replacedAt, replacedByName,
                          current] plus label ("Version 1"... "Now"),
                          writtenText, replacedText
       $earlier           how many earlier versions are kept
       $canRemove         may remove an earlier version --}}
@extends('layout')

@section('title', 'Earlier versions of this ' . bfm_label('comment', false, true))

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Earlier versions</h2>
	<p class="sub">Of the {{ bfm_label('comment', false, true) }} by {{ $c['byText'] }}, {{ $c['createdText'] }}, on <a href="{{ $base }}{{ $thingPath }}#comment-{{ $c['id'] }}">{{ $thingName }}</a>. Oldest first. Anyone who can see the {{ bfm_label('comment', false, true) }} can see these.</p>

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif
	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	@if ($earlier === 0)
	<p class="current-value">No earlier versions are kept.</p>
	@endif

	<ol class="version-list">
		@foreach ($versions as $v)
		<li class="version{{ $v['current'] ? ' version-current' : '' }}" id="{{ $v['current'] ? 'version-now' : 'version-' . $v['id'] }}">
			<p class="comment-head">
				<span class="comment-author">{{ $v['label'] }}</span>
				<span class="pmeta">written {{ $v['writtenText'] }}</span>
				@if (!$v['current'] && $v['replacedText'] !== null)
				<span class="pmeta">replaced {{ $v['replacedText'] }}{{ $v['replacedByName'] !== null ? ' by ' . $v['replacedByName'] : '' }}</span>
				@endif
			</p>
			<div class="comment-body description">
				{!! $v['html'] !!} {{-- raw: built by Markdown::toHtml, every tag ours --}}
			</div>
			@if ($canRemove && !$v['current'])
			<p class="comment-actions">
				<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/comments/{{ $c['id'] }}/versions/{{ $v['id'] }}/remove">Remove this version…</a>
			</p>
			@endif
		</li>
		@endforeach
	</ol>

	<p class="auth-links"><a href="{{ $base }}{{ $thingPath }}#comment-{{ $c['id'] }}">Back to the {{ bfm_label('comment', false, true) }}</a></p>
</main>
@endsection
