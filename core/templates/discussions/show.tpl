{{-- One discussion (C3 Q1 C, plan section 9; default theme): the title,
     the opening post, then the thread. Data:
       $head, $tab        for projects/head
       $notice, $error    after a change / a refusal, or null
       $d                 DiscussionService::show(): id, projectId, title,
                          authorName, closed, can (change, delete, close,
                          move)
       $post              the opening post as a thread row (byText,
                          createdText, editedText, html, ...)
       $thread            comments_thread_data(): the replies (the post is
                          not among them, and is never counted)
       $tagForm           tags_thing_data() (C5), or null without
                          tag.view; drawn by tags/thing, with tags.js
       $follow            NotificationService::followView() + action
                          (C6): drawn by notifications/follow
     The post has its own Quote (into the thread's form) when the person
     may comment. Buttons follow $d['can']; every action checks again on
     the server. --}}
@extends('layout')

@section('title', $d['title'])

{{-- comments.js does nothing on a page without [data-comments];
     mentions.js nothing without a textarea[data-mention-url]; files.js
     nothing without a comment form's file field (C4). files.js comes
     first: comments.js sends files through it. --}}
@section('scripts')
<script src="{{ bfm_asset($base, 'js/files.js') }}" defer></script>
<script src="{{ bfm_asset($base, 'js/comments.js') }}" defer></script>
<script src="{{ bfm_asset($base, 'js/mentions.js') }}" defer></script>
<script src="{{ bfm_asset($base, 'js/tags.js') }}" defer></script>
@endsection

@section('content')
<main class="boot account boxes">
	@include('projects/head')

	<nav class="item-path" aria-label="Where it is">
		<a href="{{ $base }}/projects/{{ $head['id'] }}">{{ $head['name'] }}</a>
		<span aria-hidden="true">›</span>
		<a href="{{ $base }}/projects/{{ $head['id'] }}/discussions">{{ bfm_label('discussion', true) }}</a>
	</nav>

	@if ($notice !== null)
	<p class="alert alert-success" role="status">{{ $notice }}</p>
	@endif
	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	@if (($arrangement ?? 'top') === 'side')
	<div class="box item-box">
	@endif
	<article class="discussion-post">
		<h2 class="item-title">{{ $d['title'] }}</h2>
		<p class="comment-head">
			<span class="comment-author">{{ $post['byText'] }}</span>
			@if ($post['authorGone'])
			<span class="badge text-bg-warning">no longer in this {{ bfm_label('project', false, true) }}</span>
			@endif
			<span class="pmeta">{{ $post['createdText'] }}</span>
			@if ($post['editedText'] !== null && $post['versions'] > 0)
			<span class="pmeta">(<a href="{{ $base }}/projects/{{ $head['id'] }}/comments/{{ $post['id'] }}/versions" title="{{ $post['editedWhen'] ?? '' }}: see earlier versions">{{ $post['editedText'] }}</a>)</span>
			@elseif ($post['editedText'] !== null)
			<span class="pmeta" title="{{ $post['editedWhen'] ?? '' }}">({{ $post['editedText'] }})</span>
			@endif
		</p>
		<div class="description">
			{!! $post['html'] !!} {{-- raw: built by Markdown::toHtml, every tag ours --}}
		</div>
		@if ($thread !== null && $thread['can']['add'])
		<p class="comment-actions">
			<a class="btn-link-plain" href="{{ $base }}{{ $thread['path'] }}?quote={{ $post['id'] }}#comment-form" data-comment-quote>Quote</a>
		</p>
		@endif
	</article>

	@include('notifications/follow')

	@if ($tagForm !== null)
	@include('tags/thing')
	@endif

	@if ($d['can']['change'] || $d['can']['move'] || $d['can']['delete'])
	<div class="button-row">
		@if ($d['can']['change'])
		<a class="btn btn-secondary btn-sm" href="{{ $base }}/projects/{{ $head['id'] }}/discussions/{{ $d['id'] }}/edit">@icon('pencil')Change…</a>
		@endif
		@if ($d['can']['move'])
		<a class="btn btn-secondary btn-sm" href="{{ $base }}/projects/{{ $head['id'] }}/discussions/{{ $d['id'] }}/move">@icon('folder-symlink')Move…</a>
		@endif
		@if ($d['can']['delete'])
		<a class="btn btn-secondary btn-sm" href="{{ $base }}/projects/{{ $head['id'] }}/discussions/{{ $d['id'] }}/delete">@icon('trash')Delete…</a>
		@endif
	</div>
	@endif
	@if (($arrangement ?? 'top') === 'side')
	</div>
	@endif

	@if ($thread !== null)
	@include('comments/thread')
	@endif

	<p class="auth-links"><a href="{{ $base }}/projects/{{ $head['id'] }}/discussions">All {{ bfm_label('discussion', true, true) }}</a></p>
</main>
@endsection
