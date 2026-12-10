{{-- Change a comment (C3 Q7 A, P-1 B; default theme). The text it replaces
     is kept as an earlier version. comments.js loads this page's form into
     the thread in place of the comment. Data:
       $head, $tab        for projects/head
       $c                 the comment (CommentService::show() plus byText,
                          createdText, editedText)
       $thingPath         its thing's page, without the folder
       $thingName         its thing's title
       $body              the text in the box
       $error, $fields    a refusal and the box's own message
       $help, $max        the Markdown help line, the length limit
       $mentionUrl        the @ list's address (mentions.js) --}}
@extends('layout')

@section('title', 'Change this ' . bfm_label('comment', false, true))

@section('scripts')
<script src="{{ bfm_asset($base, 'js/mentions.js') }}" defer></script>
@endsection

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>Change this {{ bfm_label('comment', false, true) }}</h2>
	<p class="sub">By {{ $c['byText'] }}, {{ $c['createdText'] }}, on <a href="{{ $base }}{{ $thingPath }}#comment-{{ $c['id'] }}">{{ $thingName }}</a>. The text it replaces is kept and can be seen by anyone who can see the {{ bfm_label('comment', false, true) }}.</p>

	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/comments/{{ $c['id'] }}/edit" class="comment-form" data-comment-edit-form>
		@csrf
		@if ($error !== null)
		<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
		@endif
		<div class="mb-3">
			<label class="form-label" for="comment-edit-{{ $c['id'] }}">{{ bfm_label('comment') }}</label>
			{{-- word: ids --}}<textarea class="form-control" id="comment-edit-{{ $c['id'] }}" name="body" rows="6" maxlength="{{ $max }}" required data-mention-url="{{ $base }}{{ $mentionUrl }}" aria-describedby="comment-edit-help-{{ $c['id'] }}{{ isset($fields['body']) ? ' comment-edit-error-' . $c['id'] : '' }}" {{ isset($fields['body']) ? 'aria-invalid=true' : '' }}>{{ $body }}</textarea>
			<p class="form-text" id="comment-edit-help-{{ $c['id'] }}">{{ $help }}</p>
			@if (isset($fields['body']))
			<p class="field-error" id="comment-edit-error-{{ $c['id'] }}">{{ $fields['body'] }}</p>
			@endif
		</div>
		<div class="button-row">
			<button type="submit" class="btn btn-primary">@icon('check-lg')Save</button>
			<a class="btn-link-plain" href="{{ $base }}{{ $thingPath }}#comment-{{ $c['id'] }}" data-comment-cancel>Cancel</a>
		</div>
	</form>
</main>
@endsection
