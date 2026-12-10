{{-- One file's page (C4 plan section 9, step 11; default theme). Data:
       $head, $tab   for projects/head
       $notice       a ?done= message, or null
       $file         files_rows() row (as files/list)
       $on           where it is: kind ('project' free-standing, 'item',
                     'comment'), title, onKind, onId
       $trail        free-standing in a folder: its folders, top down
       $can          FileService::fileAbilities(): change, move, moveOut
       $backPath, $backName   where the file is shown
       $error, $fields        a refusal (top, or beside the new-version
                              field), or null and []
       $versions     FileService::versions(): list (newest first: id,
                     number, uploadedName, sizeWords, current, pending,
                     byText, addedText), add (may upload a new one),
                     remove (may remove one: Change any file), reason
                     (why not, in plain words, or null), maxBytes
       $limitText    the line under the new-version field
       $thread       comments_thread_data() for a free-standing file (step
                     13, Q4 B), or null: files on items and comments are
                     discussed where they are attached
       $tagForm      tags_thing_data() (C5), or null without tag.view:
                     every file carries tags, attached ones too (Q1 B).
                     Its badges are shown there, not on the file's line
       $follow       NotificationService::followView() + action (C6):
                     drawn by notifications/follow
     Versions (step 12, Q3 B): each downloads by ?v={n}; the current one
     is what the file's own address gives. --}}
@extends('layout')

@section('title', $file['name'])

{{-- As the discussion page: files.js first, comments.js sends files
     through it; mentions.js for @ in the comment box. --}}
@section('scripts')
<script src="{{ bfm_asset($base, 'js/files.js') }}" defer></script>
<script src="{{ bfm_asset($base, 'js/comments.js') }}" defer></script>
<script src="{{ bfm_asset($base, 'js/mentions.js') }}" defer></script>
<script src="{{ bfm_asset($base, 'js/tags.js') }}" defer></script>
@endsection

@section('content')
<main class="boot account">
	@include('projects/head')

	@if ($notice !== null)
	<div class="alert alert-success" role="status"><p>{{ $notice }}</p></div>
	@endif
	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	<nav class="file-trail" aria-label="Where this {{ bfm_label('file', false, true) }} is">
		@if ($on['kind'] === 'project')
		<a href="{{ $base }}/projects/{{ $head['id'] }}/files">{{ bfm_label('file', true) }}</a>
		@foreach ($trail as $f)
		<span aria-hidden="true">›</span>
		<a href="{{ $base }}/projects/{{ $head['id'] }}/files/folders/{{ $f['id'] }}">{{ $f['name'] }}</a>
		@endforeach
		@else
		On <a href="{{ $base }}{{ $backPath }}">{{ $backName }}</a>
		@endif
	</nav>

	<h2>{{ $file['name'] }}</h2>

	@include('notifications/follow')

	@include('files/list', ['fileList' => [['tags' => []] + $file], 'fileProject' => $head['id']])

	@if ($can['change'] || $can['moveOut'])
	<p class="button-row">
		@if ($can['change'])
		<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/files/{{ $file['id'] }}/rename">Rename</a>
		@endif
		@if ($can['move'] || $can['moveOut'])
		<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/files/{{ $file['id'] }}/move">Move</a>
		@endif
		@if ($can['change'])
		<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/files/{{ $file['id'] }}/delete">Delete</a>
		@endif
	</p>
	@endif

	@if ($tagForm !== null)
	@include('tags/thing')
	@endif

	<section class="file-versions" aria-labelledby="versions-heading">
		<h3 id="versions-heading">Versions</h3>
		<ol class="version-list" reversed>
			@foreach ($versions['list'] as $v)
			<li id="version-{{ $v['number'] }}">
				@if ($v['pending'])
				<span>Version {{ $v['number'] }}</span> <span class="badge text-bg-warning">Being checked</span>
				@else
				<a href="{{ $base }}/projects/{{ $head['id'] }}/files/{{ $file['id'] }}/download?v={{ $v['number'] }}">Version {{ $v['number'] }}</a>
				@endif
				@if ($v['current'])
				<span class="badge text-bg-success">Current</span>
				@endif
				<span class="pmeta">{{ $v['uploadedName'] }}, {{ $v['sizeWords'] }} · {{ $v['byText'] }}, {{ $v['addedText'] }}</span>
				@if ($versions['remove'] && !$v['current'])
				<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/files/{{ $file['id'] }}/versions/{{ $v['number'] }}/remove" class="inline-form">
					@csrf
					<button type="submit" class="btn-link">Remove</button>
				</form>
				@endif
			</li>
			@endforeach
		</ol>

		@if ($versions['add'])
		<form method="post" action="{{ $base }}/projects/{{ $head['id'] }}/files/{{ $file['id'] }}/versions" enctype="multipart/form-data">
			@csrf
			<div class="mb-3">
				<label class="form-label" for="version-file">Upload a new version</label>
				<input class="form-control" type="file" id="version-file" name="file" aria-describedby="version-help{{ isset($fields['file']) ? ' version-error' : '' }}">
				<p class="form-text" id="version-help">{{ $limitText }} Earlier versions are kept.</p>
				@if (isset($fields['file']))
				<p class="field-error" id="version-error">{{ $fields['file'] }}</p>
				@endif
			</div>
			<div class="button-row">
				<button type="submit" class="btn btn-secondary btn-sm">@icon('upload')Upload new version</button>
			</div>
		</form>
		@elseif ($versions['reason'] !== null)
		<p class="alert alert-warning">{{ $versions['reason'] }}</p>
		@endif
	</section>

	@if ($thread !== null)
	@include('comments/thread')
	@endif
</main>
@endsection
