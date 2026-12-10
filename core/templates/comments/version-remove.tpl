{{-- Remove one earlier version of a comment (C3 P-4 A; default theme):
     "Change any comment" only. It is deleted at once, with no bin, so this
     page asks once. The log keeps who removed it and when, never the
     text. Data:
       $head, $tab     for projects/head
       $c              the comment (CommentService::show() plus byText,
                       createdText)
       $v              the version (CommentService::versions() row: id,
                       html, writtenAt, ...)
       $writtenText    when that text was written
       $error          a refusal, or null --}}
@extends('layout')

@section('title', 'Remove a version')

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Remove a version</h2>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<p>This text was written {{ $writtenText }}, in the {{ bfm_label('comment', false, true) }} by {{ $c['byText'] }}:</p>
	<blockquote class="comment-body description">
		{!! $v['html'] !!} {{-- raw: built by Markdown::toHtml, every tag ours --}}
	</blockquote>

	<p>It is removed at once and cannot be restored. Nobody, you included, will be able to see it again. The {{ bfm_label('comment', false, true) }} itself and its other versions are not changed. The activity log records that you removed a version, and when, but not what it said.</p>

	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/comments/{{ $c['id'] }}/versions/{{ $v['id'] }}/remove" class="button-row">
		@csrf
		<button type="submit" class="btn btn-danger">@icon('x-octagon')Remove it for good</button>
		<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/comments/{{ $c['id'] }}/versions">Cancel</a>
	</form>
</main>
@endsection
