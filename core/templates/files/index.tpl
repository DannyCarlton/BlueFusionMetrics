{{-- The Files page (C4 plan section 9, step 11; default theme): the top
     of a project's Files page, or one folder. Data:
       $head, $tab   for projects/head
       $notice       a ?done= message, or null
       $place        FileService::place(): projectId, folder (null at the
                     top), trail (folders from the top down), sort, locked,
                     can (add, addFolder, bin)
       $here         this page's address, without the install's folder
       $folders      the folders here: id, name, files, authorName,
                     addedText, can.change
       $files        files_section_data() shape for files/section (the
                     files here and the upload form, which posts to
                     .../files/upload?in={folder})
       $elsewhere    at the top only: files on items and comments the
                     person may see, each with wherePath and whereTitle
       $folderError, $folderName   the new-folder form's refusal and text
       $sorts        sort key => label
       $folderCan    in a folder: FileService::folder()['can'] (change,
                     move, moveOut); null at the top
       $pageError    a refusal for the whole page (an answer to "new
                     version or separate file?" that came too late), or
                     null
       $tagFilter    tags/filter's data, or null (C5 Q5 B); $tagName the
                     chosen tag
       $withTag      at the top with ?tag=: every file carrying the tag
                     that the person may see, free-standing in any folder
                     or attached, each with wherePath and whereTitle; it
                     takes the place of the folders, the files and
                     "Attached elsewhere". Null without a tag. --}}
@extends('layout')

@section('title', $place['folder'] === null ? bfm_label('file', true) : $place['folder']['name'])

{{-- files.js: dropping files, progress, each file's outcome, and the
     "new version or separate file?" buttons (step 12). --}}
@section('scripts')
<script src="{{ bfm_asset($base, 'js/files.js') }}" defer></script>
@endsection

@section('content')
<main class="boot account">
	@include('projects/head')

	@if ($notice !== null)
	<div class="alert alert-success" role="status"><p>{{ $notice }}</p></div>
	@endif
	@if ($pageError !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $pageError }}</p></div>
	@endif

	<nav class="file-trail" aria-label="{{ bfm_label('folder', true) }}">
		@if ($place['folder'] === null)
		<h2>{{ bfm_label('file', true) }}</h2>
		@else
		<a href="{{ $base }}/projects/{{ $place['projectId'] }}/files">{{ bfm_label('file', true) }}</a>
		@foreach ($place['trail'] as $f)
		<span aria-hidden="true">›</span>
		@if ($f['id'] === $place['folder']['id'])
		<h2 class="file-trail-here">{{ $f['name'] }}</h2>
		@else
		<a href="{{ $base }}/projects/{{ $place['projectId'] }}/files/folders/{{ $f['id'] }}">{{ $f['name'] }}</a>
		@endif
		@endforeach
		@endif
	</nav>

	@if ($folderCan !== null && $folderCan['change'])
	<p class="button-row">
		<a class="btn-link-plain" href="{{ $base }}{{ $here }}/rename">Rename</a>
		<a class="btn-link-plain" href="{{ $base }}{{ $here }}/move">Move</a>
		<a class="btn-link-plain" href="{{ $base }}{{ $here }}/delete">Delete</a>
	</p>
	@endif

	@if ($place['locked'] !== null)
	<p class="alert alert-warning">{{ $place['locked'] }}</p>
	@endif

	@include('tags/filter')

	@if ($withTag !== null)
	<section class="files-tagged" aria-labelledby="tagged-heading">
		<h3 id="tagged-heading">{{ bfm_label('file', true) }} tagged "{{ $tagName }}"</h3>
		<p class="pmeta"><a href="{{ $base }}/projects/{{ $place['projectId'] }}/files">Show the {{ bfm_label('folder', true, true) }} again</a></p>
		@if ($withTag === [])
		<p class="current-value">None that you can see.</p>
		@else
		<ul class="file-list">
			@foreach ($withTag as $f)
			<li class="file" id="file-{{ $f['id'] }}">
				@if (($arrangement ?? 'top') === 'side')
				<span class="row-icon">@icon('file-earmark')</span> {{-- icon: the title follows --}}
				@endif
				<a class="file-name" href="{{ $base }}/projects/{{ $place['projectId'] }}/files/{{ $f['id'] }}">{{ $f['name'] }}</a>
				<span class="file-meta pmeta"><span class="row-facts">{{ $f['kindText'] }}, {{ $f['sizeWords'] }} · {{ $f['byText'] }}</span><span class="row-word">, </span><span class="row-date">{{ $f['addedText'] }}</span><span class="row-where"><span class="row-gap"> · </span>in <a href="{{ $base }}{{ $f['wherePath'] }}">{{ $f['whereTitle'] }}</a></span></span>
				@include('tags/badges', ['tagList' => $f['tags'], 'tagProject' => $place['projectId']])
			</li>
			@endforeach
		</ul>
		@endif
	</section>
	@else
	<p class="file-sort pmeta">Sort by:
		@foreach ($sorts as $key => $label)
		@if ($key === $place['sort'])
		<strong>{{ $label }}</strong>
		@else
		<a href="{{ $base }}{{ $here }}?sort={{ $key }}">{{ $label }}</a>
		@endif
		@endforeach
	</p>

	<section class="folders" aria-labelledby="folders-heading">
		<h3 id="folders-heading" class="visually-hidden">{{ bfm_label('folder', true) }}</h3>
		@if ($folders !== [])
		<ul class="folder-list">
			@foreach ($folders as $f)
			<li class="folder" id="folder-{{ $f['id'] }}">
				@if (($arrangement ?? 'top') === 'side')
				<span class="row-icon">@icon('folder')</span> {{-- icon: the title follows --}}
				@endif
				<a class="folder-name" href="{{ $base }}/projects/{{ $place['projectId'] }}/files/folders/{{ $f['id'] }}">{{ $f['name'] }}</a>
				<span class="pmeta row-said"><span class="row-facts">{{ $f['files'] === 0 ? 'Empty' : $f['files'] . ' ' . bfm_label('file', $f['files'] !== 1, true) }} · {{ $f['authorName'] }}</span><span class="row-word">, </span><span class="row-date">{{ $f['addedText'] }}</span></span>
			</li>
			@endforeach
		</ul>
		@endif

		@if ($place['can']['addFolder'])
		<form method="post" action="{{ $base }}/projects/{{ $place['projectId'] }}/files/folders" class="folder-form">
			@csrf
			<input type="hidden" name="parent" value="{{ $place['folder'] === null ? '' : $place['folder']['id'] }}">
			<div class="mb-3">
				<label class="form-label" for="folder-name">New {{ bfm_label('folder', false, true) }}</label>
				{{-- word: ids --}}<input class="form-control" type="text" id="folder-name" name="name" maxlength="100" value="{{ $folderName }}"{{ $folderError !== null ? ' aria-describedby=folder-error' : '' }}>
				@if ($folderError !== null)
				<p class="field-error" id="folder-error">{{ $folderError }}</p>
				@endif
			</div>
			<div class="button-row">
				<button type="submit" class="btn btn-secondary btn-sm">Make {{ bfm_label('folder', false, true) }}</button>
			</div>
		</form>
		@endif
	</section>

	@include('files/section')

	@if ($place['folder'] === null && $elsewhere !== [])
	<section class="files-elsewhere" aria-labelledby="elsewhere-heading">
		<h3 id="elsewhere-heading">Attached elsewhere</h3>
		<ul class="file-list">
			@foreach ($elsewhere as $f)
			<li class="file" id="file-{{ $f['id'] }}">
				@if (($arrangement ?? 'top') === 'side')
				<span class="row-icon">@icon('file-earmark')</span> {{-- icon: the title follows --}}
				@endif
				<a class="file-name" href="{{ $base }}/projects/{{ $place['projectId'] }}/files/{{ $f['id'] }}">{{ $f['name'] }}</a>
				<span class="file-meta pmeta"><span class="row-facts">{{ $f['kindText'] }}, {{ $f['sizeWords'] }} · {{ $f['byText'] }}</span><span class="row-word">, </span><span class="row-date">{{ $f['addedText'] }}</span><span class="row-where"><span class="row-gap"> · </span>on <a href="{{ $base }}{{ $f['wherePath'] }}">{{ $f['whereTitle'] }}</a></span></span>
				@include('tags/badges', ['tagList' => $f['tags'], 'tagProject' => $place['projectId']])
			</li>
			@endforeach
		</ul>
	</section>
	@endif
	@endif

	@if ($place['can']['bin'])
	<p class="pmeta"><a href="{{ $base }}/projects/{{ $place['projectId'] }}/files/bin">{{ bfm_label('file', true) }} in the bin</a></p>
	@endif
</main>
@endsection
