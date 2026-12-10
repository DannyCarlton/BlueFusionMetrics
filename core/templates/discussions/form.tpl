{{-- Start a discussion, or change one's title and opening post (C3 Q1 C,
     P-1 B; default theme). The post is a comment: changing it keeps its
     earlier text. Data:
       $head, $tab       for projects/head
       $starting         true when starting
       $d                the discussion being changed (DiscussionService::
                         show()), or null when starting
       $values           title, body
       $error, $fields   a refusal and each field's own message
       $help, $max       Markdown help line, the post's length limit
       $titleMax         the title's length limit
       $mentionUrl       the @ list's address (mentions.js) --}}
@extends('layout')

@section('title', $starting ? 'New ' . bfm_label('discussion', false, true) : 'Change: ' . $d['title'])

@section('scripts')
<script src="{{ bfm_asset($base, 'js/mentions.js') }}" defer></script>
@endsection

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>{{ ($starting ? 'New ' : 'Change the ') . bfm_label('discussion', false, true) }}</h2>
	@if (!$starting)
	<p class="sub">The post's earlier text is kept and can be seen by anyone who can see the {{ bfm_label('discussion', false, true) }}.</p>
	@endif

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/discussions/{{ $starting ? 'new' : $d['id'] . '/edit' }}">
		@csrf
		<div class="mb-3">
			<label class="form-label" for="title">Title</label>
			<input class="form-control" type="text" id="title" name="title" value="{{ $values['title'] }}" maxlength="{{ $titleMax }}" required {{ isset($fields['title']) ? 'aria-invalid=true aria-describedby=title-error' : '' }}>
			@if (isset($fields['title']))
			<p class="field-error" id="title-error">{{ $fields['title'] }}</p>
			@endif
		</div>

		<div class="mb-3">
			<label class="form-label" for="body">Post</label>
			<textarea class="form-control" id="body" name="body" rows="10" maxlength="{{ $max }}" required data-mention-url="{{ $base }}{{ $mentionUrl }}" aria-describedby="body-help{{ isset($fields['body']) ? ' body-error' : '' }}" {{ isset($fields['body']) ? 'aria-invalid=true' : '' }}>{{ $values['body'] }}</textarea>
			<p class="form-text" id="body-help">{{ $help }}</p>
			@if (isset($fields['body']))
			<p class="field-error" id="body-error">{{ $fields['body'] }}</p>
			@endif
		</div>

		<div class="button-row">
			<button type="submit" class="btn btn-primary">{{ $starting ? 'Start the ' . bfm_label('discussion', false, true) : 'Save' }}</button>
			<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/discussions{{ $starting ? '' : '/' . $d['id'] }}">Cancel</a>
		</div>
	</form>
</main>
@endsection
