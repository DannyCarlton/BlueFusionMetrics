{{-- A file's or folder's small forms (C4 plan section 9, step 11; default
     theme): rename, move, delete, purge. Data:
       $head, $tab   for projects/head
       $t            files_target(): what ('file' or 'folder'), id, name,
                     row, can, base (its address, without the install's
                     folder)
       $mode         'rename', 'move', 'delete' or 'purge'
       $error        a refusal, or null; $fields refusals beside a field
       $value        the name field's text
       $folders      move: [id, path] folders it may move to
       $projects     move: [projectId, name] projects it may move to
                     (needs "Change any file" in both)
       $current      move: the folder it is in now (null: the top)
       $tally        delete a folder: all (files in it), others
       $days         days a binned thing is kept
       $verb         the heading's verb ("Rename", "Move"...) --}}
@extends('layout')

@section('title', $verb . ': ' . $t['name'])

@section('content')
<main class="boot account">
	@include('projects/head')

	<h2>{{ $verb }}: {{ $t['name'] }}</h2>

	@if ($error !== null)
	<div class="alert alert-danger" role="alert"><p>{{ $error }}</p></div>
	@endif

	@if ($mode === 'rename')
	<form method="post" action="{{ $base }}{{ $t['base'] }}/rename">
		@csrf
		<div class="mb-3">
			<label class="form-label" for="name">Name</label>
			<input class="form-control" type="text" id="name" name="name" value="{{ $value }}" maxlength="{{ $t['what'] === 'file' ? 255 : 100 }}" required>
			@if ($t['what'] === 'file')
			<p class="form-text">The name keeps its ending, so the {{ bfm_label('file', false, true) }} opens the same way when downloaded.</p>
			@endif
			@if (isset($fields['name']))
			<p class="field-error">{{ $fields['name'] }}</p>
			@endif
		</div>
		<div class="button-row">
			<button type="submit" class="btn btn-primary">@icon('pencil')Rename</button>
			<a class="btn-link-plain" href="{{ $base }}{{ $t['base'] }}">Cancel</a>
		</div>
	</form>
	@elseif ($mode === 'move')
	@if ($t['can']['move'])
	<form method="post" action="{{ $base }}{{ $t['base'] }}/move">
		@csrf
		<fieldset class="mb-3">
			<legend class="form-label">Move to one of this {{ bfm_label('project', false, true) }}'s {{ bfm_label('folder', true, true) }}</legend>
			<label class="form-check"><input class="form-check-input" type="radio" name="to" value="top"{{ $current === null ? ' checked' : '' }}> The top of {{ bfm_label('file', true) }}</label>
			@foreach ($folders as $f)
			<label class="form-check"><input class="form-check-input" type="radio" name="to" value="{{ $f['id'] }}"{{ $current === $f['id'] ? ' checked' : '' }}> {{ $f['path'] }}</label>
			@endforeach
		</fieldset>
		<div class="button-row">
			<button type="submit" class="btn btn-primary">@icon('folder-symlink')Move</button>
			<a class="btn-link-plain" href="{{ $base }}{{ $t['base'] }}">Cancel</a>
		</div>
	</form>
	@endif
	@if ($projects !== [])
	<form method="post" action="{{ $base }}{{ $t['base'] }}/move/review">
		@csrf
		<div class="mb-3">
			<label class="form-label" for="project">Or move to another {{ bfm_label('project', false, true) }}</label>
			<select class="form-select" id="project" name="project">
				<option value="">Choose the {{ bfm_label('project', false, true) }}</option>
				@foreach ($projects as $p)
				<option value="{{ $p['projectId'] }}">{{ $p['name'] }}</option>
				@endforeach
			</select>
			<p class="form-text">It goes to the top of that {{ bfm_label('project', false, true) }}'s {{ bfm_label('file', true) }}. The next page shows who gains and who loses sight of it.</p>
		</div>
		<div class="button-row">
			<button type="submit" class="btn btn-secondary btn-sm">Review the move</button>
		</div>
	</form>
	@endif
	@elseif ($mode === 'delete')
	<p>“{{ $t['name'] }}” goes to the bin{{ $tally !== null && $tally['all'] > 0 ? ', with the ' . ($tally['all'] === 1 ? '' : $tally['all'] . ' ') . bfm_label('file', $tally['all'] !== 1, true) . ' in it' : '' }}. It can be restored for {{ $days }} days.</p>
	<form method="post" action="{{ $base }}{{ $t['base'] }}/delete" class="button-row">
		@csrf
		<button type="submit" class="btn btn-danger">@icon('trash')Move to the bin</button>
		<a class="btn-link-plain" href="{{ $base }}{{ $t['base'] }}">Cancel</a>
	</form>
	@else
	<p>“{{ $t['name'] }}” will be removed for good{{ $t['what'] === 'folder' ? ', with everything in it' : '' }}. This cannot be undone.</p>
	<form method="post" action="{{ $base }}{{ $t['base'] }}/purge">
		@csrf
		<div class="mb-3">
			<label class="form-label" for="confirm_name">Type the name to confirm</label>
			<input class="form-control" type="text" id="confirm_name" name="confirm_name" value="" autocomplete="off" required>
			@if (isset($fields['confirm_name']))
			<p class="field-error">{{ $fields['confirm_name'] }}</p>
			@endif
		</div>
		<div class="button-row">
			<button type="submit" class="btn btn-danger">@icon('x-octagon')Delete for good</button>
			<a class="btn-link-plain" href="{{ $base }}/projects/{{ $head['id'] }}/files/bin">Cancel</a>
		</div>
	</form>
	@endif
</main>
@endsection
