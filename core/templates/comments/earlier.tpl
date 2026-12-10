{{-- Earlier comments on a thing (C3 Q5 A, plan section 9; default theme):
     the 50 before the first one its page showed, without script.
     comments.js fetches this page and takes the list from it. Data:
       $head, $tab   for projects/head
       $thread       comments_thread_data() with showForm false --}}
@extends('layout')

@section('title', 'Earlier ' . bfm_label('comment', true, true) . ': ' . $thread['title'])

@section('scripts')
<script src="{{ bfm_asset($base, 'js/comments.js') }}" defer></script>
@endsection

@section('content')
<main class="boot account">
	@include('projects/head')

	<p class="sub">Earlier {{ bfm_label('comment', true, true) }} on <a href="{{ $base }}{{ $thread['path'] }}">{{ $thread['title'] }}</a>, oldest first.</p>

	@include('comments/thread')

	<p class="auth-links"><a href="{{ $base }}{{ $thread['path'] }}#comments">Back to the latest {{ bfm_label('comment', true, true) }}</a></p>
</main>
@endsection
