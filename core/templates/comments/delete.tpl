{{-- Delete a comment (C3 Q8 B; default theme), without script. It goes to
     the bin and a one-line mark stays in its place in the thread; it can
     be restored from there until the bin days run out, then it and the
     mark are removed for good (P-3 B). Data:
       $head, $tab     for projects/head
       $c              the comment (CommentService::show() plus byText,
                       createdText)
       $thingPath      its thing's page, without the folder
       $thingName      its thing's title
       $days           how long the bin keeps it
       $error          a refusal, or null --}}
@extends('layout')

@section('title', 'Delete this ' . bfm_label('comment', false, true))

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Delete this {{ bfm_label('comment', false, true) }}</h2>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<p>By {{ $c['byText'] }}, {{ $c['createdText'] }}, on <a href="{{ $base }}{{ $thingPath }}#comment-{{ $c['id'] }}">{{ $thingName }}</a>:</p>
	<blockquote class="comment-body description">
		{!! $c['html'] !!} {{-- raw: built by Markdown::toHtml, every tag ours --}}
	</blockquote>

	<p>It goes to the bin. Its place in the thread shows that this {{ bfm_label('comment', false, true) }} by {{ $c['authorName'] }} was deleted, and it can be restored from there for {{ $days }} {{ $days === 1 ? 'day' : 'days' }}. After that it is removed for good, with the mark.</p>

	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/comments/{{ $c['id'] }}/delete" class="button-row">
		@csrf
		<button type="submit" class="btn btn-danger">@icon('trash')Move to the bin</button>
		<a class="btn-link-plain" href="{{ $base }}{{ $thingPath }}#comment-{{ $c['id'] }}">Cancel</a>
	</form>
</main>
@endsection
