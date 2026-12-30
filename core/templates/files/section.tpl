{{-- A thing's Files section (C4 plan section 9, step 8; default theme).
     Included by items/show with:
       $files   files_section_data(): kind, thingId, projectId, list
                (files_rows), can (view, add, reason, maxBytes, maxWords,
                maxPixels), action (the upload address, without the
                folder), max (files at once), limitText (the line under
                the field), results (one row per file after a plain-form
                upload with a refusal: name, ok, message, notices),
                savedCount, refusedCount, error, fields; on the Files
                page also folderId, and a result held for "new version
                or separate file?" (step 12) carries held, its token,
                drawn as three buttons posting to .../files/held/{token}
     The form is a plain multipart form and works without script.
     files.js ([data-file-form]) adds dropping files on the field, a list
     of what is chosen, a progress bar, and each file's outcome, then
     fetches the page and swaps this section in fresh. --}}
<section class="files box" id="files" data-files aria-labelledby="files-heading">
	<h2 id="files-heading">{{ bfm_label('file', true) }}</h2>

	<div class="alert alert-danger" data-files-error role="alert" hidden></div>
	<div class="file-results" data-files-results role="status" hidden></div>

	@if ($files['results'] !== [])
	<div class="alert {{ $files['refusedCount'] > 0 ? 'alert-danger' : 'alert-success' }} file-results" role="alert">
		<p>{{ $files['savedCount'] }} of {{ count($files['results']) }} uploaded.</p>
		<ul class="plain">
			@foreach ($files['results'] as $r)
			<li class="{{ $r['ok'] ? 'file-ok' : 'file-refused' }}">
				<strong>{{ $r['name'] }}</strong>: {{ $r['ok'] ? 'uploaded.' : $r['message'] }}
				@foreach ($r['notices'] as $n)
				<span class="file-notice">{{ $n }}</span>
				@endforeach
				@if (($r['held'] ?? null) !== null)
				<form method="post" action="{{ $base }}/projects/{{ $files['projectId'] }}/files/held/{{ $r['held'] }}" class="inline-form file-held">
					@csrf
					<input type="hidden" name="in" value="{{ $files['folderId'] ?? '' }}">
					<button type="submit" name="choice" value="version" class="btn btn-secondary btn-sm">@icon('plus-lg')New version</button>
					<button type="submit" name="choice" value="separate" class="btn btn-secondary btn-sm">Separate {{ bfm_label('file', false, true) }}</button>
					<button type="submit" name="choice" value="cancel" class="btn-link">Drop it</button>
				</form>
				@endif
			</li>
			@endforeach
		</ul>
	</div>
	@endif

	@if ($files['list'] === [])
	{{-- T1-Q21 A: the next step, or who can take it. --}}
	@if ($files['can']['add'])
	<p class="current-value" data-files-none>No {{ bfm_label('file', true, true) }} yet. Choose them in the box below, or drag them onto it.</p>
	@elseif ($files['can']['reason'] === null)
	<p class="current-value" data-files-none>No {{ bfm_label('file', true, true) }} yet. The Lead and Contributors can upload them (unless your site changed the roles).</p>
	@else
	<p class="current-value" data-files-none>No {{ bfm_label('file', true, true) }} yet.</p>
	@endif
	@else
	@include('files/list', ['fileList' => $files['list'], 'fileProject' => $files['projectId']])
	@endif

	@if ($files['can']['add'])
	<form method="post" action="{{ $base }}{{ $files['action'] }}" enctype="multipart/form-data" class="file-form" id="file-form" data-file-form data-max-files="{{ $files['max'] }}" data-max-bytes="{{ $files['can']['maxBytes'] }}" data-max-words="{{ $files['can']['maxWords'] }}">
		@csrf
		@if ($files['error'] !== null)
		<div class="alert alert-danger" role="alert"><p>{{ $files['error'] }}</p></div>
		@endif
		<div class="mb-3 file-drop" data-file-drop>
			<label class="form-label" for="file-input">Add {{ bfm_label('file', true, true) }}</label>
			{{-- word: ids and field names --}}<input class="form-control" type="file" id="file-input" name="files[]" multiple data-file-input aria-describedby="file-help{{ isset($files['fields']['files']) ? ' file-error' : '' }}">
			<p class="form-text" id="file-help">{{ $files['limitText'] }}</p>
			@if (isset($files['fields']['files']))
			<p class="field-error" id="file-error">{{ $files['fields']['files'] }}</p>
			@endif
		</div>
		<div class="button-row">
			<button type="submit" class="btn btn-secondary btn-sm">@icon('upload')Upload</button>
		</div>
	</form>
	@elseif ($files['can']['reason'] !== null)
	<p class="alert alert-warning">{{ $files['can']['reason'] }}</p>
	@endif
</section>
